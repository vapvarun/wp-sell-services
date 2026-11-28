# WP Sell Services: the audit (Free and Pro)

**State as of 2.0.0, 28 November 2026.** This is the only audit document. It is
rewritten at every release, never added to: what we have, what is still open,
and what waits on the owner. Older audits, plans and QA hand-offs live in git
history only (`git log -- audit/ docs/`). Pro keeps no audit of its own.

## 1. What we have

A service marketplace in three pillars: services (fixed price or custom quote),
digital products (versioned downloads), and private one-to-one offers. Free is a
complete marketplace with its own checkout; Pro adds the shop rails, more
gateways and payout rails, and business features. The full inventory is
generated, not written here:

| Question | Source of truth |
|---|---|
| What exists (routes, hooks, tables, blocks, shortcodes, CLI) | `audit/manifest.json` (Free), `wp-sell-services-pro/audit/manifest.json` |
| What belongs in the product, what is frozen, what was decided no | `docs/PRODUCT-SCOPE.md` |
| What a buyer or owner can and cannot do | `CAPABILITIES.md` (Free and Pro) |
| Roles and capabilities | `audit/CAPABILITIES.md`, `audit/ROLE_MATRIX.md` |
| Every feature area, its journey and its guards | `docs/qa/FEATURE-CATALOG.md` |
| How money moves | `docs/architecture/MONEY-FLOW.md`, `docs/architecture/SUB_ORDER_PATTERN.md` |
| What the app reaches | `APP-COVERAGE.md`, `docs/api/openapi.json` |
| Where code goes, house rules | `CLAUDE.md`, `docs/standards/` |
| Security review of the release | `audit/security/<version>.md` (latest only) |

Measured at 2.0.0: 220 PHP files in Free `src/`, 163 `register_rest_route`
calls, 22 tables in Free and 7 in Pro (all locked in `audit/tables.lock`),
542 distinct `wpss_` hooks, 40 email templates.

### The 2.0.0 UX unification (shipped)

Every member page, public page and admin screen was put on one skeleton at
desktop, then phone and iPad. Each batch fixed a class at its shared source and
was verified in the browser by QA: one status badge; one admin page shell; one
date formatter and admin order card; one list layout for every dashboard list;
one archive header for Services, Requests and Vendors; flows that ended wrong
(owned products, rejected applicants, finished orders, email colour); sentence
case everywhere; and a phone and iPad pass (Replay tour beside Menu, compact
message header, a 40px tap floor on any touch screen). Before and after shots
are in the plan artifact.

## 2. What to improve

Each row was checked against the code at 2.0.0. Sizes: S is one file or hook,
M is a few files.

### Buyer

| Gap | Size | Where |
|---|---|---|
| Buyers have no list of their private offers | M | `templates/dashboard/sections/requests.php` lists requests only |
| An offer expires without telling anyone, and nobody gets a one-day-left notice | S | `wpss_private_offer_expired` has no listener (`BuyerRequestService.php`) |
| A new version of a bought product is never announced | S | `wpss_product_file_added` has no listener (`functions/downloads.php`) |
| Blocks cannot filter by service type, tag or vendor; Featured Services prints "Starting at" from raw meta | S | `Blocks/ServiceGrid.php`, `Blocks/FeaturedServices.php` |
| No blocks for the vendors directory, become-a-vendor or post-a-request | M | `Blocks/BlocksManager.php` |
| The default offline payment text promises an email nobody sends | S | `Core/Activator.php` seed text |

### Vendor

| Gap | Size | Where |
|---|---|---|
| No Withdraw on a sent offer card | S | `templates/partials/offer-card.php` |
| A review is asked for once, in the completion email | M | no order-row badge, no reminder job |
| Disputes have no "respond by" column | S | `templates/dashboard/sections/disputes.php` |
| A product row shows no download count or version list | S | `Admin/Metaboxes/ServiceMetabox.php`, vendor services list |
| Product files share the chat-attachment size limit, and the setting does not show the server cap | S | `functions/order-files.php`, `Admin/Settings.php` |
| App: vendor sign-up ignores the application-fields setting; no email-preferences route | S | `API/VendorsController.php` |

### Site owner

| Gap | Size | Where |
|---|---|---|
| Open chargebacks have no Dashboard queue row or Orders filter | M | `Admin/Admin.php` queue |
| Held reviews have no Dashboard row and no bulk approve | M | `Admin/Pages/ReviewModerationPage.php` |
| Owner emails go to `admin_email` with no setting for another address | S | `NotificationService`, `ModerationService`, `EmailService` |
| Finish setting up does not check a payout method | S | `Admin::get_setup_health_problems()` |
| Audit Log has no CSV export | S | `Admin/Pages/AuditLogPage.php` |
| Admin lists are fixed at 20 rows (only Service Moderation has Screen Options) | S | each list table |
| All Requests cannot tell an offer from a request | S | `Admin/RequestListScreen.php` |
| Five vendor-detail tabs use plain tables that do not stack on phones | S | `Admin/Pages/VendorsPage.php` |
| No admin list of vendor subscriptions; PayPal Payouts status sync has no button; an EDD refund does not reach the order | M | Pro, see `FEATURE-CATALOG.md` |
| No "pay with wallet credit" gateway | M | Pro wallet |

### Code health

| Gap | Where |
|---|---|
| 21 inline `<script>` and 9 inline `<style>` blocks in Free templates and classes, 1 each in Pro. They work, but belong in enqueued files | `templates/order/*`, `templates/dashboard/sections/*`, `StandaloneCheckoutProvider`, `OfflineGateway`, Pro `DataExporter` |
| Raw hex colours in four admin stylesheets | `admin.css`, `admin-settings.css`, `admin-upgrade.css` |
| The delivery-days backfill runs on every filtered archive request | `Frontend/ServiceArchiveView.php` |
| 103 hooks have no contract test; push notifications have no automated test | `tests/` |
| No `bin/build-release.sh` or one local-CI script; the release runs through `grunt release` and `bin/run-guards.sh` | `bin/` |

Scanner rows that are safe by design and are not work: external HTTP in the
payment gateways, realtime and storage test (the request needs the answer);
interpolated table names in SQL (prefixed constants, never input); the five
logged-out AJAX handlers (reviews, services grid, add to cart, sign-up,
checkout account), each reviewed in `audit/security/`.

### Not yet walked in a browser

Dark mode, a real right-to-left language, and a block theme at phone width.
The 2.0.0 walks covered Reign at 1440, 1024, 820 and 390.

## 3. Waiting on the owner

- Recurring services: frozen (`PRODUCT-SCOPE.md`), but Pro still shows a "Coming soon" row. Hide it or keep the teaser?
- Email branding: no logo, colour or footer setting in Free; Pro White Label has a brand colour only. Build it in Free, in Pro, or leave it?
- Three Suggestion cards on the board (Import Reviews SUG-001, SUG-002, FR-001).

## How to keep this file

At each release: re-check every row above against the code, delete what is
fixed, add what the release walks found, and update the date. A row that
cannot be traced to a file is removed, not kept "to be safe".
