# Data Export **[PRO]**

Export your marketplace data for accounting, reporting, and analysis. Download order histories, revenue reports, and vendor performance data in formats you can use with spreadsheets and other tools.

---

## What You Can Export

### Orders

Export your complete order history with all the details: order number, date, buyer, vendor, service, amount, commission, and status. Filter by date range, status, or vendor before exporting.

### Revenue Reports

Download revenue summaries broken down by period, showing gross sales, commission earned, vendor payouts, and net platform income. Perfect for monthly accounting.

### Vendor Performance

Export vendor metrics including total orders, completion rate, average rating, and earnings. Useful for identifying top performers and managing your vendor base.

---

## Export Formats

- **CSV** -- Opens in Excel, Google Sheets, or any spreadsheet tool
- **PDF** -- Formatted reports ready for printing or sharing

---

## Custom Date Ranges

Filter your export to any date range: last 7 days, last 30 days, a specific month, a custom start and end date, or all time. Only the data matching your filters is included in the download.

---

## Current Alternatives (Free Version)

The free version has one built-in export: **Export CSV** on the Withdrawals admin screen. For anything else:

### Database Tools

If you have access to phpMyAdmin or a similar database tool through your hosting panel, you can run queries directly against the marketplace tables and export results as CSV.

### Third-Party Plugins

Plugins like **WP All Export Pro** can export custom post types and custom tables. They require some configuration to work with WP Sell Services data, but offer powerful filtering and scheduling features.

---

## GDPR and subject-access requests

Marketplace data is part of the WordPress privacy tools:

- **Tools > Export Personal Data** adds the member's billing details, orders, payment receipts (reference and file names), deliveries and requirement answers with their file names, messages, reviews, earnings ledger and vendor profile to the export.
- **Tools > Erase Personal Data** deletes the member's billing details, vendor profile, portfolio, saved items and notifications, and the files the member uploaded as proof of an offline payment. Orders, deliveries and their files, payment receipts, messages, disputes, reviews, proposals, earnings and withdrawals are kept with the member's name removed and their addresses, payment references, payout details and notes blanked, because they belong to the other party too and you need them for accounting and tax records. If you suspended or rejected the member as a seller, that decision is kept too, so they cannot apply again without you. The erase result lists what was removed and what was kept.
- WordPress's own **Privacy** screen (under the WordPress Settings menu), on its **Policy guide** tab, has a **WP Sell Services** section with suggested text for your privacy policy. It covers what the marketplace stores, the VAT number check sent to the EU's VIES service, the hand-off to payment providers, and what erasure keeps. Copy it into your policy and adjust it to your site.

---

## Related Guides

- [Admin Analytics](admin-analytics.md) -- View your analytics dashboard
- [Vendor Analytics](vendor-analytics.md) -- Vendor performance data
