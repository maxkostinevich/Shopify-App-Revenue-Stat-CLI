![Image](https://github.com/user-attachments/assets/eb5bb896-f22f-4070-bdb1-29090f53c5ea)

---

# Shopify App Stat Revenue CLI

CLI tool which calculates Shopify Apps revenue metrics based on Payouts CSV file.

The app is based on [Laravel Zero](https://laravel-zero.com/).

## Usage

Download CSV with your apps payouts from your Shopify Partner Dashboard and put it to `/uploads/` folder. Then run `php shopify-app-revenue-stat-cli app:run`

## Notes

-   Reverse transactions (refunds) are not handled yet.
-   It uses Partner Share instead of Partner Sale to calculate revenue
-   When the CSV spans 12+ months, the CLI prints a TTM summary: Current TTM Revenue and Projected TTM Revenue (average MoM growth annualized)

---

**MIT LICENSE**

(c) [maxico.dev](https://maxico.dev/) - All rights reserved
