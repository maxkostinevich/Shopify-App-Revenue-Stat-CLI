<?php

namespace App\Commands;

use Illuminate\Console\Scheduling\Schedule;
use LaravelZero\Framework\Commands\Command;
use function Termwind\render;

class Run extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:run';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate revenue statistics for Shopify apps';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        // 1) Discover CSV files in the uploads directory
        $uploadsDir = base_path('uploads');

        if (! is_dir($uploadsDir)) {
            $this->error("Uploads directory not found: {$uploadsDir}");
            return self::FAILURE;
        }

        $files = glob($uploadsDir . '/*.csv') ?: [];

        if (empty($files)) {
            $this->warn('No CSV files found in the uploads directory.');
            $this->line("Please add one or more .csv files to: {$uploadsDir}");
            return self::FAILURE;
        }

        // 2) Build a friendly list of options (basenames) for the prompt
        $choices = array_map(static fn($path) => basename($path), $files);

        // 3) Ask the user to choose a file (auto-select if only one)
        if (count($choices) === 1) {
            $selected = $choices[0];
        } else {
            $selected = $this->choice('Select a CSV file to process', $choices);
        }

        // 4) Resolve the full path of the selection
        $selectedPath = $uploadsDir . DIRECTORY_SEPARATOR . $selected;

        $this->info("generating stats for {$selected}");

        // 5) Parse the CSV and aggregate revenue by [year-month]
        if (! is_readable($selectedPath)) {
            $this->error("Cannot read file: {$selectedPath}");
            return self::FAILURE;
        }

        $handle = fopen($selectedPath, 'r');
        if ($handle === false) {
            $this->error("Failed to open file: {$selectedPath}");
            return self::FAILURE;
        }

        // Read header row and build index map
        $header = fgetcsv($handle);
        if ($header === false || count($header) === 0) {
            fclose($handle);
            $this->error('CSV appears to be empty or missing a header row.');
            return self::FAILURE;
        }

        // Trim UTF-8 BOM from the first header cell if present
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $index = [];
        foreach ($header as $i => $name) {
            $index[trim((string) $name)] = $i;
        }

        $requiredCols = ['Charge Creation Time', 'Partner Share', 'Category', 'App Title', 'Charge Type'];
        foreach ($requiredCols as $col) {
            if (! array_key_exists($col, $index)) {
                fclose($handle);
                $this->error("Missing required column in CSV: {$col}");
                return self::FAILURE;
            }
        }

        $iChargeTime = $index['Charge Creation Time'];
        $iPartnerShare = $index['Partner Share'];
        $iCategory = $index['Category'];
        $iAppTitle = $index['App Title'];
        $iChargeType = $index['Charge Type'];

        $buckets = []; // 'YYYY-MM' => float sum
        $monthlyApps = []; // 'YYYY-MM' => ['App Title' => float sum]
        $yearlyBuckets = []; // 'YYYY-MM' => float sum of yearly subscription revenue
        $appBreakdown = []; // 'YYYY-MM' => ['App Title' => ['monthly' => [...], 'yearly' => [...], 'refund' => [...]]]

        while (($row = fgetcsv($handle)) !== false) {
            if (! is_array($row) || count($row) <= max($iChargeTime, $iPartnerShare, $iCategory)) {
                continue; // skip malformed/short rows
            }

            $dateStr = trim((string) $row[$iChargeTime]);
            $shareStr = trim((string) $row[$iPartnerShare]);
            $categoryStr = trim((string) ($row[$iCategory] ?? ''));
            $appTitle = trim((string) ($row[$iAppTitle] ?? ''));
            $chargeType = trim((string) ($row[$iChargeType] ?? ''));

            if ($dateStr === '' || $shareStr === '') {
                continue; // skip incomplete rows
            }

            // Only include App revenue category
            if (strcasecmp($categoryStr, 'App revenue') !== 0) {
                continue;
            }

            // Parse date, handle trailing " UTC"
            $ts = strtotime($dateStr);
            if ($ts === false) {
                $ts = strtotime(str_replace(' UTC', '', $dateStr));
            }
            if ($ts === false) {
                // unparseable date, skip row
                continue;
            }

            $key = gmdate('Y-m', $ts); // year-month in UTC

            // Normalize partner share as float
            $share = (float) str_replace([',', ' '], ['', ''], $shareStr);

            if (! isset($buckets[$key])) {
                $buckets[$key] = 0.0;
            }
            $buckets[$key] += $share;

            // Track per-app totals per month for bestseller calculation
            if (! isset($monthlyApps[$key])) {
                $monthlyApps[$key] = [];
            }
            if (! isset($monthlyApps[$key][$appTitle])) {
                $monthlyApps[$key][$appTitle] = 0.0;
            }
            $monthlyApps[$key][$appTitle] += $share;

            // Yearly subscription totals per month (normalize dash variants)
            $normalizedType = str_replace(["–", "—"], "-", strtolower($chargeType));
            if ($normalizedType === 'app sale - yearly subscription') {
                if (! isset($yearlyBuckets[$key])) {
                    $yearlyBuckets[$key] = 0.0;
                }
                $yearlyBuckets[$key] += $share;
            }

            $breakdownBucket = null;
            if ($normalizedType === 'app sale - 30-day subscription') {
                $breakdownBucket = 'monthly';
            } elseif ($normalizedType === 'app sale - yearly subscription') {
                $breakdownBucket = 'yearly';
            } elseif ($normalizedType === 'app downgrade') {
                $breakdownBucket = 'refund';
            }

            if ($breakdownBucket !== null) {
                if (! isset($appBreakdown[$key][$appTitle])) {
                    $appBreakdown[$key][$appTitle] = [
                        'monthly' => ['count' => 0, 'sum' => 0.0],
                        'yearly'  => ['count' => 0, 'sum' => 0.0],
                        'refund'  => ['count' => 0, 'sum' => 0.0],
                    ];
                }
                $appBreakdown[$key][$appTitle][$breakdownBucket]['count']++;
                $appBreakdown[$key][$appTitle][$breakdownBucket]['sum'] += $share;
            }
        }

        fclose($handle);

        if (empty($buckets)) {
            $this->warn('No valid rows found to aggregate.');
            return self::SUCCESS;
        }

        // Sort chronologically by YYYY-MM
        ksort($buckets, SORT_STRING);

        // 6) Output ASCII chart per month: [date] [chart] [revenue]
        // Chart rules: total length 30 chars including surrounding brackets, inner width 28.
        $maxRevenue = max($buckets);
        $totalWidth = 30;
        $innerWidth = $totalWidth - 2; // exclude '[' and ']'

        $rows = [];
        $prev = null; // track previous month's revenue
        foreach ($buckets as $ym => $sum) {
            $ratio = $maxRevenue > 0 ? ($sum / $maxRevenue) : 0.0;
            $filled = (int) floor($ratio * $innerWidth);
            if ($filled < 0) {
                $filled = 0;
            }
            if ($filled > $innerWidth) {
                $filled = $innerWidth;
            }

            $bar = '['
                . str_repeat("█", $filled)
                . str_repeat("░", $innerWidth - $filled)
                . ']';

            // Format revenue with $ prefix
            $revenueStr = '$' . number_format($sum, 2, '.', '');

            // Delta versus previous period
            $colorClass = 'text-gray-500';
            $percentStr = 'N/A';
            $valueStr = '+$0.00';

            if ($prev !== null) {
                $diff = $sum - $prev;
                $sign = $diff < 0 ? '-' : '+';
                $valueStr = $sign . '$' . number_format(abs($diff), 2, '.', '');

                if ($prev != 0.0) {
                    $percent = ($diff / $prev) * 100.0;
                    $percentStr = sprintf('%+.2f%%', $percent);
                } else {
                    // Undefined growth from zero previous; keep N/A
                    $percentStr = 'N/A';
                }

                if ($diff > 0) {
                    $colorClass = 'text-green-500';
                } elseif ($diff < 0) {
                    $colorClass = 'text-red-500';
                }
            }

            $deltaHtml = sprintf('<span class="%s">%s (%s)</span>', $colorClass, $percentStr, $valueStr);

            // Yearly revenue for this month (value only, shown as its own table column)
            $yearlySum = $yearlyBuckets[$ym] ?? 0.0;
            $yearlyStr = '$' . number_format($yearlySum, 2, '.', '');

            // Compute bestseller for this month
            $bestTitle = '—';
            $bestAmount = 0.0;
            if (! empty($monthlyApps[$ym])) {
                foreach ($monthlyApps[$ym] as $title => $amt) {
                    if ($amt > $bestAmount) {
                        $bestAmount = $amt;
                        $bestTitle = $title !== '' ? $title : '—';
                    }
                }
            }
            $bestTitleEsc = htmlspecialchars($bestTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $bestPct = ($sum > 0) ? (($bestAmount / $sum) * 100.0) : 0.0;
            $bestPctStr = number_format($bestPct, 2, '.', '') . '%';
            $bestShareStr = '$' . number_format($bestAmount, 2, '.', '') . ' / ' . $bestPctStr;

            // Collect row for table
            $rows[] = [
                'month' => $ym,
                'bar' => $bar,
                'revenue' => $revenueStr,
                'deltaHtml' => $deltaHtml,
                'yearly' => $yearlyStr,
                'bestsellerTitle' => $bestTitleEsc,
                'bestsellerShare' => $bestShareStr,
            ];

            $prev = $sum;
        }

        // Render a table with the collected rows
        $html = '<table class="mt-1">
            <thead>
                <tr>
                    <th class="pr-2">Month</th>
                    <th class="pr-2">Chart</th>
                    <th class="pr-2">Total</th>
                    <th class="pr-2">Δ vs prev</th>
                    <th class="pr-2">Yearly sales</th>
                    <th class="pr-2">Bestseller</th>
                    <th class="pr-2">Bestseller Share</th>
                </tr>
            </thead>
            <tbody>';

        foreach ($rows as $r) {
            $html .= '<tr>'
                . '<td class="pr-2">' . htmlspecialchars($r['month'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td>'
                . '<td class="pr-2">' . $r['bar'] . '</td>'
                . '<td class="pr-2">' . htmlspecialchars($r['revenue'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td>'
                . '<td class="pr-2">' . $r['deltaHtml'] . '</td>'
                . '<td class="pr-2">' . htmlspecialchars($r['yearly'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td>'
                . '<td class="pr-2">' . $r['bestsellerTitle'] . '</td>'
                . '<td class="pr-2">' . htmlspecialchars($r['bestsellerShare'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td>'
                . '</tr>';
        }

        $html .= '</tbody></table>';

        render($html);

        // Per-app transaction breakdown table
        if (! empty($appBreakdown)) {
            ksort($appBreakdown, SORT_STRING);

            $breakdownHtml = '<table class="mt-1">
                <thead>
                    <tr>
                        <th class="pr-2">Month</th>
                        <th class="pr-2">App</th>
                        <th class="pr-2">Monthly subs</th>
                        <th class="pr-2">Yearly subs</th>
                        <th class="pr-2">Refunds</th>
                    </tr>
                </thead>
                <tbody>';

            foreach ($appBreakdown as $ym => $apps) {
                $sortedApps = [];
                foreach ($apps as $title => $data) {
                    $sortedApps[] = ['title' => $title, 'data' => $data];
                }
                usort($sortedApps, function ($a, $b) {
                    $totalA = $a['data']['monthly']['sum'] + $a['data']['yearly']['sum'] + $a['data']['refund']['sum'];
                    $totalB = $b['data']['monthly']['sum'] + $b['data']['yearly']['sum'] + $b['data']['refund']['sum'];
                    if ($totalB !== $totalA) {
                        return $totalB <=> $totalA;
                    }
                    return strcasecmp($a['title'], $b['title']);
                });

                $firstRow = true;
                foreach ($sortedApps as $entry) {
                    $title = $entry['title'];
                    $data = $entry['data'];
                    $titleEsc = htmlspecialchars($title !== '' ? $title : '—', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $monthCell = $firstRow ? htmlspecialchars($ym, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';

                    $mc = $data['monthly']['count'];
                    $ms = $data['monthly']['sum'];
                    $monthlyCell = $mc > 0
                        ? sprintf('%d ($%s)', $mc, number_format($ms, 2, '.', ''))
                        : '0 ($0.00)';

                    $yc = $data['yearly']['count'];
                    $ys = $data['yearly']['sum'];
                    $yearlyCell = $yc > 0
                        ? sprintf('%d ($%s)', $yc, number_format($ys, 2, '.', ''))
                        : '0 ($0.00)';

                    $rc = $data['refund']['count'];
                    $rs = $data['refund']['sum'];
                    $refundCell = $rc > 0
                        ? sprintf('%d (-$%s)', $rc, number_format(abs($rs), 2, '.', ''))
                        : '0 ($0.00)';

                    $breakdownHtml .= '<tr>'
                        . '<td class="pr-2">' . $monthCell . '</td>'
                        . '<td class="pr-2">' . $titleEsc . '</td>'
                        . '<td class="pr-2">' . $monthlyCell . '</td>'
                        . '<td class="pr-2">' . $yearlyCell . '</td>'
                        . '<td class="pr-2">' . $refundCell . '</td>'
                        . '</tr>';

                    $firstRow = false;
                }
            }

            $breakdownHtml .= '</tbody></table>';
            render($breakdownHtml);
        }

        // TTM summary table — exclude the current (incomplete) month
        $completedBuckets = array_slice($buckets, 0, -1, true);
        if (count($completedBuckets) >= 12) {
            $last12 = array_slice($completedBuckets, -12, 12, true);
            $currentTtm = array_sum($last12);

            $windowSize = count($completedBuckets) >= 13 ? 13 : 12;
            $window = array_slice($completedBuckets, -$windowSize, $windowSize, true);
            $values = array_values($window);
            $rates = [];
            for ($i = 1; $i < count($values); $i++) {
                if ($values[$i - 1] != 0.0) {
                    $rates[] = ($values[$i] - $values[$i - 1]) / $values[$i - 1];
                }
            }
            $avgMoM = count($rates) > 0 ? array_sum($rates) / count($rates) : 0.0;

            $annualGrowth = pow(1 + $avgMoM, 12) - 1;
            $projectedTtm = $currentTtm * (1 + $annualGrowth);

            $summaryColor = $annualGrowth > 0 ? 'text-green-500' : ($annualGrowth < 0 ? 'text-red-500' : 'text-gray-500');
            $growthStr = sprintf('%+.2f%% (avg MoM %+.2f%%)', $annualGrowth * 100, $avgMoM * 100);

            $summaryHtml = '<table class="mt-1">
                <thead>
                    <tr>
                        <th class="pr-2">TTM</th>
                        <th class="pr-2">Value</th>
                        <th class="pr-2">Projected growth</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td class="pr-2">Current TTM Revenue</td>
                        <td class="pr-2">$' . number_format($currentTtm, 2, '.', '') . '</td>
                        <td class="pr-2">—</td>
                    </tr>
                    <tr>
                        <td class="pr-2">Projected TTM Revenue</td>
                        <td class="pr-2">$' . number_format($projectedTtm, 2, '.', '') . '</td>
                        <td class="pr-2"><span class="' . $summaryColor . '">' . $growthStr . '</span></td>
                    </tr>
                </tbody>
            </table>';

            render($summaryHtml);
        }

        return self::SUCCESS;
    }

    /**
     * Define the command's schedule.
     */
    public function schedule(Schedule $schedule): void
    {
        // $schedule->command(static::class)->everyMinute();
    }
}
