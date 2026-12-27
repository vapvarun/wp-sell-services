# CLAUDE.md — WP Sell Services

> **READ FIRST:** [`audit/manifest.json`](audit/manifest.json) is the canonical inventory (routes, hooks, tables, blocks, shortcodes, CLI). Use it before grepping; it carries its own counts and refresh date. See also [`audit/ROLE_MATRIX.md`](audit/ROLE_MATRIX.md), [`audit/journeys/`](audit/journeys/) (browser walks; run these before handing anything to QA) and [`docs/qa/README.md`](docs/qa/README.md). **manifest_refresh: agent-enumeration-only**: REST is registered through a controller-array wrapper (`src/API/API.php`), so the deterministic generator (`write-manifest.mjs`) undercounts REST and will clobber this manifest. Refresh categories by agent enumeration only. The current audit (what we have, what to improve) is [`audit/AUDIT.md`](audit/AUDIT.md); older audits live in git history only.

> **SCOPE FIRST:** [`docs/PRODUCT-SCOPE.md`](docs/PRODUCT-SCOPE.md) decides what belongs in this plugin: the core flows, what is frozen, the approved roadmap, what core/themes/other plugins own, what was decided no, and the gate every new feature, setting or card must pass. Read it before adding anything.

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

**WP Sell Services** is a Fiverr-style service marketplace platform for WordPress with optional Upwork-style milestone contracts on buyer-request projects.

- **Free Version**: Full standalone marketplace with built-in checkout, offline payments, milestone contracts, paid extensions, tipping, and vendor intro videos.
- **Pro Version**: WooCommerce, EDD and FluentCart adapters; Razorpay gateway; Stripe Connect and PayPal batch payouts; tiered commission; vendor subscription plans; wallet providers (TeraWallet, MyCred); white label; display currency; push notifications; analytics with admin CSV export. It **raises exactly four wizard limits** - gallery, add-ons, FAQs, requirements - and not packages or videos.
  - Not shipping despite being present: **recurring services** (switched off, no setting enables it). **Cloud storage now ships**: `DeliveryService::process_file()` routes through `wpss_store_order_file()`, which uploads to the active provider, deletes the local copy on success and keeps it on failure - verified end to end against a stub provider registered via `wpss_storage_providers`. SureCart was removed in 1.6.0.

## Traps this codebase has already paid for

Per-release history lives in `readme.txt` and `git log`; these are the lessons that outlived their release.

- `rest_do_request()` skips `rest_post_dispatch`, so `_fields` and app-password auth behave differently under `wp eval-file` than over HTTP. Prove REST behaviour over HTTP.
- WP 6.8 stores app passwords with fast hashes: `wp_check_password()` returns false for a valid token, so a guard built on it fails open.
- `get_post( 0 )` returns the global `$post`; resolve ids before calling it.
- A store with a reader and no writer (or the reverse) is the commonest bug shape here; grep both directions before adding a key.
- One flow, one implementation (below). Nearly every 1.x bug sweep traced back to a flow written twice that drifted.
- A gate that reports nothing looks exactly like a gate that passes. Prove a new gate fails on the thing it guards.
- Test through the filter, not the class: `wpss_vendor_can_create_service` has two gates.
- Demo data is test coverage: a surface with no seeded row (child category, live subscription) ships untested.

## Dependency & Release Rule — Ship Everything, Never Require `composer install`

**Everything required to USE the product ships in BOTH the git repo and the distributed zip.** No developer and no customer should ever have to run `composer install` to make the plugin work. QA testers and customers must never get stuck on a missing autoloader or missing class.

- **Runtime `vendor/` is committed and shipped.** Only true dev-only tooling (phpunit, phpstan, wpcs, polyfills) may be excluded — and excluding it must NEVER delete `vendor/autoload.php` or any class loaded at runtime.
- **Verify before any release/commit that touches `vendor/`, `.distignore`, or autoloading:** a fresh clone AND the dist zip must both load with zero `composer install`. (Regression to avoid: an "untrack dev vendor files" change once removed the autoloader and white-screened the site until `composer install` was re-run.)
- **Pro reuses Free's libraries.** Free is a hard dependency of Pro, so any library already shipped in Free is reused by Pro via Free's autoloader — Pro must not bundle or load its own second copy. See `wp-sell-services-pro/CLAUDE.md`.

> The `composer install` below is a **developer convenience for the dev toolchain only** — it is NOT a prerequisite for the plugin to run.

## Build & Development Commands

```bash
# Install PHP dependencies
composer install

# Install JS dependencies
npm install

# Run WPCS linting
composer phpcs

# Fix WPCS issues automatically
composer phpcbf

# Watch for CSS/JS changes during development
npm run dev

# Build assets for production
npm run build

# Run all linters
npm run lint
```

## Cutting a Release

**`grunt release`, never `grunt dist`.** `dist` is the quick dev rebuild: it
skips `composer:nodev` and `verify:dist-autoloader`, so the zip it produces
carries an autoloader referencing PHPUnit and PHPStan and fatals on activation.
`release` is the only task that cuts a shippable archive.

```bash
./node_modules/.bin/grunt release     # both plugins; smoke-gated, autoloader-gated
```

**After any release build, restore the tracked autoloader.** `release` ends with
`composer:dev` to give you your tools back, which regenerates
`vendor/composer/` *with* dev packages — and that directory is committed,
because the runtime vendor ships in the repo. Committing it fatals a fresh
clone. Both plugins have a pre-commit hook that blocks this; the fix is
`composer dump-autoload --no-dev`, stage, then `composer dump-autoload` to get
your tools back.

### The gates, and why each exists

| Gate | Command | Guards against |
|---|---|---|
| Lint + PHPStan | `php vendor/bin/phpstan analyse` | type and namespace bugs; found a real fatal in 1.7.0 |
| Contract audit | `contract-audit.php --pair=…` | key/hook contract drift between Free and Pro |
| Browser smoke | `wp-plugin-smoke` skill | rendered behaviour; writes `.qa-results/last-smoke-pass.json` (untracked) |
| Docs truth | `bin/docs-audit.py` | docs contradicting the code being shipped |
| REST | `tests/audit/rest-reachability.php` | an unguarded or fataling endpoint anywhere |
| Catalogue | `bin/gen-openapi.php` | the published API spec going stale |
| Preflight | `wp wpss preflight` | install health |
| Pristine install | Docker, from the built zip | packaging faults no dev-tree gate can see |
| Screen catalog | `grunt verify:qa-catalog` (`strict since=<last tag>`) | a screen changed since the last release that QA has not re-verified |

A new REST route, admin page or screen ships with its `audit/qa/screens.json` entry in the same commit (`bin/qa-catalog-check.php` fails CI otherwise). Screens untouched since the last tag and never verified stay a WARN; QA stamps them over time.

**PHPStan needs a dev autoload shim.** The shipped `vendor/autoload.php` is
generated `--no-dev`, so `szepeviktor/phpstan-wordpress` is present on disk but
unmapped and PHPStan aborts. Pass `--autoload-file` with a shim registering that
namespace. Pro carries no phpstan of its own by design — run it with Free's
binary and a config whose include points at Free's `extension.neon`.

**Never publish a zip you have not installed fresh**, and if you rebuild after
testing, test again — the artifact that ships must be the artifact that was
installed. Verify by downloading the release asset back and comparing sha256.

### What this codebase teaches about gates

Five gates were found broken during the 1.7.0 release, every one of them
looking installed and checking nothing: PHPStan aborting on a stale baseline,
`npm run lint` with no config file, `wp wpss preflight` red by construction,
Gate E with no tooling, Gate C with no runbook.

**A gate that reports nothing is indistinguishable from a gate that passes.**
So when you add or change one, prove it *fails* on the thing it exists to
catch — asserting that it passes proves nothing. Two versions of the Pro
pre-commit hook silently approved the exact condition they were written to
block, and only a deliberate red test found it.

## Architecture

### Namespace Structure
```php
WPSellServices\               # Root namespace
WPSellServices\Core\          # Plugin bootstrap, activation
WPSellServices\Models\        # Data models (Service, Order, etc.)
WPSellServices\Services\      # Business logic services
WPSellServices\Integrations\  # E-commerce adapters
WPSellServices\Admin\         # Admin functionality
WPSellServices\Frontend\      # Frontend functionality
WPSellServices\API\           # REST API endpoints
```

### Where does X go

Class, helper, CSS and JS placement is one table in `docs/standards/skeleton.md`; `php bin/check-skeleton.php` enforces the helper rules. New third-party integrations follow `docs/standards/integration-seams.md` (base class + filter registry, no core edit). Any AI feature goes through the WordPress 7.0 core AI client only, and abilities are for administrators only (setup, settings, demo, owner work), each through its REST route or the shared service: `docs/standards/ai-integration.md`, `docs/standards/abilities.md`, `docs/standards/central-command.md`.

### Directory Structure
```
wp-sell-services/
├── src/                    # PHP source (PSR-4 autoloaded)
│   ├── Core/               # Plugin core classes
│   ├── Models/             # Data models
│   ├── Services/           # Business logic
│   ├── Integrations/       # E-commerce adapters
│   │   ├── Standalone/     # Built-in standalone checkout (free)
│   │   └── Gateways/       # Payment gateways (OfflineGateway)
│   ├── Admin/              # Admin classes
│   ├── Frontend/           # Frontend classes
│   ├── API/                # REST API
│   ├── CLI/                # WP-CLI commands
│   └── Blocks/             # Gutenberg blocks
├── assets/                 # CSS, JS, images
├── templates/              # PHP templates (overridable)
├── languages/              # Translation files
└── docs/                   # Documentation
```

## Browser audits / QA browser walks

**Always use the Sonnet model for browser-driven audits and persona-based QA walks** (feature × persona matrices, ad-hoc dashboard regression sweeps, any task that involves driving Playwright through many flows in sequence).

Why: browser-walk work is high-volume, highly parallel, and rarely needs deep reasoning per step. Sonnet is the right cost/throughput trade-off for this kind of repetitive UI verification.

When to override (use Opus): if an audit step turns into a deep debugging session (e.g. tracing a money-flow bug through multiple services), escalate that specific subtask to Opus, then return to Sonnet for the rest of the matrix.

## Coding Standards

This project follows **WordPress Coding Standards (WPCS)** strictly.

### Key Rules
- PHP 8.1+ features allowed (typed properties, enums, etc.)
- PSR-4 autoloading with namespaces
- WordPress hooks and filters for extensibility
- All strings must use `wp-sell-services` text domain
- Global functions/classes prefixed with `wpss_` or `WPSellServices`

### WPCS Exceptions
- Short array syntax `[]` allowed (not `array()`)
- PSR-4 file naming for classes (not hyphenated-lowercase)

## Key Hooks for Pro Extension

```php
// Main plugin loaded - extend here
do_action('wpss_loaded', $plugin);

// Register additional e-commerce adapters
apply_filters('wpss_ecommerce_adapters', $adapters);

// Register payment gateways (standalone mode)
apply_filters('wpss_payment_gateways', $gateways);

// Register storage providers
apply_filters('wpss_storage_providers', $providers);

// Extend analytics dashboard
apply_filters('wpss_analytics_widgets', $widgets);
```

## Database Tables

| Table | Purpose |
|-------|---------|
| `{prefix}wpss_orders` | Service orders |
| `{prefix}wpss_conversations` | Order messages |
| `{prefix}wpss_deliveries` | Final deliveries |
| `{prefix}wpss_reviews` | Ratings & reviews |
| `{prefix}wpss_disputes` | Dispute cases |
| `{prefix}wpss_service_packages` | Service pricing tiers |

## Custom Post Types

| CPT | Slug | Purpose |
|-----|------|---------|
| Service | `wpss_service` | Service offerings |
| Buyer Request | `wpss_request` | Buyer job posts |

## Important Patterns

### ONE FLOW, ONE IMPLEMENTATION (non-negotiable)

The single biggest source of customer-facing bugs in this plugin has been the
**same flow implemented in more than one place**, with the copies drifting apart.
Real cases found and fixed in 1.2.2:

| Flow | Copies | What customers hit |
|---|---|---|
| Stripe checkout | 2 (`assets/js/stripe.js` + inline JS in `StandaloneCheckoutProvider`) | **Checkout could not complete at all** — both bound to the same form, the inline one won the race and posted an unconfirmed PaymentIntent, so the card was never charged |
| Commission fee math | 6 sites | Wallet ledger and Stripe Connect split paid **different numbers** |
| Notifications surface | 3 (dashboard / standalone account / myaccount) | Two rendered nothing or had no mark-read |
| Featured services | 2 meta keys (`_wpss_featured` vs `_wpss_is_featured`) | Shortcode returned **no** featured services |
| Archive search params | 2 conventions (`wpss_search` vs `search`) | Search + category filters silently did nothing |

**Rules — apply to every change:**

1. **Before writing a flow, grep for an existing one.** If any code already does
   this job (a service, repository, template partial, or JS module), extend or
   call it. Never fork a second copy "just for this surface."
2. **Money math lives in exactly one place.** All fee/earnings computation goes
   through `CommissionService::compute_breakdown()`. Gateways are execution
   adapters: they move the amount we already persisted, they never re-derive it.
   Tax, tip commission and refund amounts have one owner each (tax: `src/functions/tax.php`,
   `wpss_tax_settings()` the one reader and `wpss_tax_quote()` the one formula, per `docs/standards/tax.md`;
   `TippingService`, `OrderService::refund()` with `OrderWorkflowManager::handle_gateway_refund()`);
   `tests/test-money-rules-gateway-independent.php` fails if a gateway or a refund owner holds
   those rules or names a provider.
   **The rail that collected the money refunds it.** `wpss_order_money_rail( $order )` is empty
   for orders we collected and names the shop platform otherwise; our refund screens step aside for
   those and only record what the platform reports through `wpss_gateway_refund_received`. A
   refund names its gig (`order_id`) or waits for an admin (`PendingRefundService`); never split
   an amount by price. Who may refund is `wpss_can_refund_order` (admin by default).
3. **A shared UI surface is a shared partial.** If two locations show the same
   thing (notifications, service cards, order rows), extract
   `templates/partials/*.php` and have both `require` it — see
   `templates/partials/notifications-list.php`.
4. **One writer, one reader, one key.** A meta/option/query-arg key must be
   written and read by the same name everywhere. Grep for near-identical
   siblings (`_wpss_featured` vs `_wpss_is_featured`) before inventing a key.
5. **Only one JS handler per form/element.** If a gateway or component owns
   submission, it declares `data-wpss-own-submit` and generic handlers stand
   down — never let two listeners race on the same submit.
6. **Editing `assets/js/*.js`? Rebuild the `.min`.** `Assets.php` rewrites asset
   URLs to `.min` when present, so source edits are **inert** until rebuilt.
   `npm run build:min` needs node_modules; otherwise:
   `npx terser assets/js/FILE.js -c -m -o assets/js/FILE.min.js`

7. **One rating query, one review renderer.** An average and a count of reviews come only from
   `ReviewRepository::rating_stats()` (approved, buyer-to-vendor); never write another `AVG(rating)`.
   A review is drawn only by `templates/partials/review-body.php`, on page one and on every
   load-more page (`wpss_load_reviews` renders server-side); never build review markup in JS or in
   a second template. Imported reviews (no order) are created only by `ReviewService::create_imported()`.

8. **A schema change bumps `SchemaManager::DB_VERSION`.** The upgrade runs only when the stored
   version is older, so a column change under an unchanged version never reaches a site already on it.

9. **The audit log is written by listeners only.** A writer fires a documented domain action (add a
   trailing arg to an existing hook before inventing one); `AuditLogService::init()` (Pro:
   `Services\AuditListeners`) turns it into a row. Never call `log()` from the code that made the change;
   `tests/test-audit-listener-pattern.php` fails if you do.
10. **Mail waits for the transaction.** Send through `EmailService::send()`, never `wp_mail()` directly:
    while a `START TRANSACTION` is open it holds the mail, releases it after `COMMIT` and drops it on
    `ROLLBACK` (`EmailService::track_transaction()` on the `query` filter). So move or announce inside the
    transaction freely; `tests/test-mail-waits-for-commit.php` covers it.

Before any major release, sweep for flows written twice (money and UI) and record what is left in
`audit/AUDIT.md`.

### Adding a New Integration
1. Create class in `src/Integrations/{Platform}/`
2. Implement `EcommerceAdapterInterface`
3. Register via `wpss_ecommerce_adapters` filter

### Adding a Service
Use the `WPSellServices\Services\ServiceManager` class, not direct DB queries.

### Template Override
Templates can be overridden in theme: `theme/wp-sell-services/{template}.php`

## REST API Development Rules

**Every new feature MUST include REST API endpoints.** This plugin is mobile-app ready.

### Checklist for New Features
1. Service class method created
2. REST API controller endpoint added in `src/API/`
3. Permission callback defined (use base class methods)
4. Request validation/sanitization in route args
5. Controller registered in `API.php` controllers array

### Pattern to Follow
- Create controller in `src/API/` extending `RestController`
- Register routes in `register_routes()` method
- Use `check_permissions()`, `check_admin_permissions()` from base
- Use `paginated_response()` for list endpoints
- Use `get_pagination_args()` for page/per_page handling

### No New AJAX Endpoints
All new features must be REST-first. Existing AJAX handlers remain for backward compatibility but new features should NOT add `wp_ajax_*` handlers.

### Batch Endpoint
`POST /wpss/v1/batch` supports up to 25 sub-requests in a single HTTP call for mobile efficiency.

### REST API Controllers

| Controller | Base | Endpoints |
|-----------|------|-----------|
| ServicesController | /services | CRUD, search, featured |
| OrdersController | /orders | CRUD, status transitions |
| ReviewsController | /reviews | CRUD, vendor reviews |
| VendorsController | /vendors | List, profile, stats |
| ConversationsController | /conversations | Messages, attachments |
| DisputesController | /disputes | Create, respond, resolve |
| BuyerRequestsController | /buyer-requests | CRUD, proposals |
| ProposalsController | /proposals | CRUD, accept/reject |
| NotificationsController | /notifications | List, read, delete |
| PortfolioController | /portfolio | CRUD, reorder |
| EarningsController | /earnings | Summary, history, withdrawals |
| ExtensionRequestsController | /extensions | Create, approve, reject |
| MilestonesController | /milestones | CRUD, submit, approve |
| TippingController | /tips | Send, list |
| SellerLevelsController | /seller-levels | Definitions, progress |
| ModerationController | /moderation | Approve, reject, history |
| FavoritesController | /favorites | Add, remove, list |
| MediaController | /media | Upload, info, delete |
| CartController | /cart | Add, get, remove, checkout |
| AuthController | /auth | Login, register, logout, devices |
| PaymentController | /payment | Gateways, process, status, webhook |

### Generic Endpoints (in API.php)
- `GET /categories` - Service categories
- `GET /tags` - Service tags
- `GET /settings` - Public settings
- `GET /me` - Current user info
- `GET /dashboard` - Dashboard stats
- `GET /search` - Search services/vendors
- `POST /batch` - Batch sub-requests

## Testing

```bash
# Run PHPUnit tests
composer test

# Run specific test
./vendor/bin/phpunit --filter TestClassName
```

## Pro Plugin Integration

The Pro plugin (`wp-sell-services-pro`) extends this plugin via hooks.
Pro features are gated by EDD Software Licensing.

```php
// In Pro plugin
add_action('wpss_loaded', function($plugin) {
    if (!WPSS_Pro\License::is_valid()) {
        return;
    }
    // Register pro features
});
```

### CRITICAL: Check Both Plugins Before Coding

**ALWAYS check both free and pro plugins before implementing ANY feature.**

| Free Plugin Owns | Pro Plugin Owns |
|------------------|-----------------|
| Core marketplace, CPTs, database | WooCommerce adapter |
| Standalone adapter + Offline gateway | EDD/FluentCart adapters |
| Stripe + PayPal gateways, Gateways tab | Razorpay gateway |
| Base admin settings UI | Cloud storage (S3, GCS) |
| Frontend dashboard framework | Advanced analytics, Wallet integrations |
| Order workflow, conversations | |

**Rules:**
1. Free plugin provides hooks - Pro extends via those hooks
2. Never duplicate functionality between plugins
3. Each gateway/adapter class owns its own settings - don't duplicate in Pro.php
4. If adding a hook in Free, check if Pro already uses a similar hook

See `wp-sell-services-pro/CLAUDE.md` for detailed Pro guidelines.

## Documentation Website

**Short ID**: `wpss`
**Docs Location**: `docs/website/`
**MCP Tool**: `wbcom-docs` (mandatory for publishing)

### Publish Workflow

```javascript
// Publish docs (local first, then live)
mcp__wbcom-docs__publish_product_docs({
  product_slug: "wp-sell-services",
  product_path: "/path/to/wp-sell-services",
  product_type: "plugin",
  sync_to_live: false  // verify LOCAL first, then true for LIVE
})
```

### Structure (16 categories, 67 docs)

```
docs/website/
├── docs_config.json          # All categories, docs, slugs (-wpss suffix)
├── images/                   # Screenshots
├── getting-started/          # 4 docs (intro, install, setup, free-vs-pro)
├── service-creation/         # 6 docs (wizard, packages, addons, media, requirements, publishing)
├── buyer-requests/           # 3 docs (posting, proposals, managing)
├── order-management/         # 7 docs (lifecycle, requirements, messaging, deliveries, milestones, tipping, settings)
├── vendor-system/            # 6 docs (registration, dashboard, profile, levels, vacation, settings)
├── reviews-ratings/          # 2 docs (review system, reputation/moderation)
├── disputes-resolution/      # 3 docs (opening, process, admin mediation)
├── payments-checkout/        # 6 docs (woocommerce, EDD/FC/SC, standalone, stripe, paypal/razorpay, currency/tax)
├── earnings-wallet/          # 5 docs (commission, dashboard, withdrawals, wallet, auto-payouts)
├── analytics-reporting/      # 3 docs (vendor analytics, admin analytics, export)
├── notifications-emails/     # 3 docs (11 email types, in-app, configuration)
├── cloud-storage/            # 2 docs (overview, setup S3/GCS/DO)
├── marketplace-display/      # 5 docs (shortcodes, blocks, search, templates, SEO)
├── admin-tools/              # 4 docs (moderation, vendor mgmt, withdrawals, manual orders)
├── platform-settings/        # 3 docs (general, pages, advanced)
├── developer-guide/          # 4 docs (REST API, hooks, integrations, theme)
└── faq/                      # 1 doc
```

### Image Naming Conventions

- `admin-*` - Admin panel screenshots
- `frontend-*` - Frontend/public-facing screenshots
- `settings-*` - Settings page screenshots
- `pro-*` - Pro-only feature screenshots
- `wizard-*` - Service creation wizard screenshots

### Rules

1. **ALL docs (free + pro) live in the FREE plugin only** - never in pro plugin
2. Pro features marked with `**[PRO]**` badge inline
3. All slugs suffixed with `-wpss` (e.g., `intro-wpss`, `order-workflow-wpss`)
4. Images referenced as `../images/filename.png`
5. Cross-doc links use relative paths (e.g., `../category/filename.md`)

---

## Basecamp Project Tracking

**Project**: WP Sell Services
**Project ID**: `45156734`

### Card Table Columns

Verified against the live board on 2026-08-13. The board has 11 columns; these
are the ones this workflow touches.

| Column | ID | Purpose |
|--------|-----|---------|
| Triage | `9381845573` | Unsorted inbox |
| Not now | `9381845574` | Parked |
| Scope | `9381845723` | Product spec + feature definitions (not bugs) |
| Suggestion | `9381846474` | Feature requests + API/UX suggestions |
| Bugs | `9381846253` | Active bugs to fix |
| UI Issues | `9542411037` | Visual/layout defects |
| Ready For Development | `9381845980` | Specced, not started |
| **Ready for Testing** | **`9381846126`** | **Fixed, awaiting QA — this is the move-to target** |
| In Testing | `9381846060` | QA actively verifying |
| In Development | `9381845879` | In progress |
| Done | `9381845577` | Verified |

> **Corrected 2026-08-13:** this table previously listed `9381846060` as "Ready
> for Testing". That ID is **In Testing**. A fixed card moved with the old ID
> skipped the QA queue and landed in the column QA uses for work already picked
> up, so it would sit there unclaimed. Use `9381846126`.

### Workflow
1. Pick bug card from **Bugs** column
2. Fix the issue and commit with descriptive message
3. Add comment to card with:
   - Root cause
   - Fix applied
   - Files changed
   - Testing steps
4. Move card to **Ready for Testing** column
5. QA team verifies fix and moves to Done

### Comment Format (HTML)
```html
<strong>✅ Fixed</strong><br><br>
<strong>Root Cause:</strong><br>Description<br><br>
<strong>Fix Applied:</strong><br>What was changed<br><br>
<strong>Files Changed:</strong><br>• file1.php<br>• file2.php<br><br>
<strong>Testing Steps:</strong><br>1. Step one<br>2. Step two
```
