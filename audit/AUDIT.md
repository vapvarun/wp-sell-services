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
calls, 20 tables in Free and 7 in Pro (all locked in `audit/tables.lock`),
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

## 2. What to improve (2.1.0 plan)

The rule for 2.1.0: people must be able to start using the product. A vendor joins and lists, a buyer
finds and pays, the owner sets up and gets paid, on whatever theme they already run. Work that fixes a
dead end or a broken promise on that path is in. New features nobody has asked for are not.

### In 2.1.0: dead ends and broken promises on the first-use path

| Gap | Who hits it | Size | Where |
|---|---|---|---|
| The default offline payment text promises an email nobody sends. Fix the words; do not build the email | buyer at checkout | S | `Core/Activator.php` seed text |
| Finish setting up does not check a payout method, so vendors can sell before anyone can be paid | owner, first hour | S | `Admin::get_setup_health_problems()` |
| A product file over the size limit fails with no clear reason; the setting does not show the server cap | vendor listing a digital product | S | `functions/order-files.php`, `Admin/Settings.php` |
| A sent offer cannot be withdrawn, so a wrong price stays live | vendor | S | `templates/partials/offer-card.php` |
| An offer expires silently; tell both people once, from the existing hook | buyer and vendor | S | `wpss_private_offer_expired` (`BuyerRequestService.php`) |
| All Requests cannot tell an offer from a request | owner | S | `Admin/RequestListScreen.php` |
| Hide the Pro "Coming soon" recurring row; do not advertise what is frozen | owner | S | Pro settings |

Before writing any of these, walk the first hour on a fresh install as owner, vendor and buyer on
Twenty Twenty-Five at 390, then in a right-to-left language and dark mode. Those walks have not been done,
and anything they find on the first-use path outranks this table.

### Not now: wait until real sites ask

Each row works today without it, or affects a site only after it is busy.

| Gap | Why it waits |
|---|---|
| Buyer list of private offers | Offers live in the conversation they were sent in |
| One-day-left offer reminder, review reminders, new-version announcements | Growth features; nobody has asked |
| Disputes "respond by", chargeback queue, held-review queue and bulk approve | Rare until a site has volume |
| Separate address for owner emails | WordPress sends to the admin email; mail plugins already redirect it |
| Audit Log CSV export, Screen Options on admin lists, product download counts and version list | Admin conveniences |
| Vendor-detail tabs stacking on phones | Owners run admin on desktop |
| Block filters (type, tag, vendor) and new blocks for vendors, sign-up and requests | The pages and shortcodes exist |
| App: application fields at vendor sign-up, email-preferences route | App comes after the web product has users |
| Pro: vendor subscriptions admin list, PayPal Payouts sync button, EDD refund to order, wallet-credit gateway | Only sites using those rails; build when one asks |
| Email branding settings | Emails already use the brand colour |

### Code health: when the file is touched, never as its own project

| Gap | Where |
|---|---|
| 21 inline `<script>` and 9 inline `<style>` blocks in Free, 1 each in Pro | `templates/order/*`, `templates/dashboard/sections/*`, `StandaloneCheckoutProvider`, `OfflineGateway`, Pro `DataExporter` |
| Raw hex colours in four admin stylesheets | `admin.css`, `admin-settings.css`, `admin-upgrade.css` |
| The delivery-days backfill runs on every filtered archive request | `Frontend/ServiceArchiveView.php` |
| 103 hooks have no contract test; push notifications have no automated test | `tests/` |

Scanner rows that are safe by design and are not work: external HTTP in the payment gateways, realtime and
storage test (the request needs the answer); interpolated table names in SQL (prefixed constants, never
input); the five logged-out AJAX handlers (reviews, services grid, add to cart, sign-up, checkout account),
each reviewed in `audit/security/`.

## 3. Waiting on the owner

- Three Suggestion cards on the board (Import Reviews SUG-001, SUG-002, FR-001). Proposed: Not now, same rule as above.

## How to keep this file

At each release: re-check every row above against the code, delete what is
fixed, add what the release walks found, and update the date. A row that
cannot be traced to a file is removed, not kept "to be safe".
