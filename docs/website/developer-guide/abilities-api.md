# Abilities API

WP Sell Services registers its owner tasks with the WordPress Abilities API: **41 abilities** in Free, and up to
**4 more** in Pro. An AI assistant, an MCP client or any tool that knows abilities can set up the marketplace, change its
settings, add or remove demo content, and run the day-to-day work: orders, disputes, moderation, vendors and reports.

**They are for administrators only.** Every ability asks for `manage_options`. Members and visitors use the dashboard,
the site and the [REST API](rest-api-controllers.md).

**No ability moves money.** There is none for checkout, paying, tipping, refunds or paying a vendor. An assistant can
read what is due; a person pays it.

## Requirements

The Abilities API is part of **WordPress 6.9 and later**, which is also the minimum WP Sell Services requires.

```bash
wp eval 'print_r( array_keys( wp_get_abilities() ) );'
```

All abilities are in one category, `wpss`, and Pro adds to the same one.

## How an assistant should work

1. Call `wpss/describe` first. It says what the plugin is, which version, whether Pro is active, what the demo can hold and
   which settings sections exist.
2. Look before changing: `wpss/get-setup-state`, `wpss/get-settings`, `wpss/get-site-overview`.
3. Send `dry_run: true` with any change to check it without making it.
4. If a change cannot be undone, the ability answers `wpss_confirm_required`. Ask the owner, then send `confirm: true`.

**Kind** in the tables below is what the ability says about itself: **Read** changes nothing, **Write** changes something,
**Destructive** cannot simply be undone. **Confirm** means it needs `confirm: true`. An input marked `*` is required. Every
Write and Destructive ability also takes `dry_run`.

## Set up and run the site

| Ability | Kind | Confirm | Input |
|---------|------|---------|-------|
| `wpss/describe` | Read | No | none |
| `wpss/get-settings` | Read | No | `search`, `section` |
| `wpss/update-settings` | Destructive | Yes | `settings`* |
| `wpss/get-setup-state` | Read | No | none |
| `wpss/run-setup` | Write | No | `platform_name`, `currency`, `commission_rate`, `vendor_registration`, `require_service_moderation`, `categories` |
| `wpss/get-site-overview` | Read | No | none |
| `wpss/get-demo-state` | Read | No | none |
| `wpss/seed-demo` | Write | No | `kinds`, `profile`, `people`, `start_date`, `step` |
| `wpss/remove-demo` | Destructive | Yes | none |

**Settings.** `wpss/get-settings` finds settings by plain words ("minimum withdrawal") or by section, and returns each
one's value, default and allowed choices. Secret keys are masked. `wpss/update-settings` takes `{"setting id": value}`, checks
every value the way the settings screen does, saves all or none, and returns the old values so the change can be put back.
Payment, payout, commission and tax settings, a secret key, the shop platform, the currency and "delete data on uninstall" need `confirm: true`.

**Setup.** `wpss/run-setup` creates the pages that are missing and applies the choices you send. It never replaces
something the owner already chose.

**Demo.** `wpss/seed-demo` works in short steps so it does not time out: call it again with `step` set to the
`next_step` it returned, until that is `null`. No email is sent. `people` takes user IDs to use instead of demo accounts;
their accounts are not changed or removed. `wpss/remove-demo` takes away only what the demo added, and keeps a demo service that
a real buyer ordered.

## Marketplace work

Each of these is one route of the plugin's own REST API, so the rules are the same as on screen. Ids in the path are inputs.

| Ability | Kind | Confirm | Route | Input |
|---------|------|---------|-------|-------|
| `wpss/list-orders` | Read | No | `GET orders` | `status`, `page`, `per_page` |
| `wpss/get-order` | Read | No | `GET orders/{order_id}` | `order_id`* |
| `wpss/start-order` | Write | No | `POST orders/{order_id}/start` | `order_id`* |
| `wpss/deliver-order` | Write | No | `POST orders/{order_id}/deliver` | `message`*, `order_id`* |
| `wpss/complete-order` | Destructive | Yes | `POST orders/{order_id}/complete` | `order_id`* |
| `wpss/request-order-revision` | Write | No | `POST orders/{order_id}/revision` | `reason`*, `order_id`* |
| `wpss/cancel-order` | Destructive | Yes | `POST orders/{order_id}/cancel` | `reason`*, `note`, `order_id`* |
| `wpss/accept-order-cancellation` | Destructive | Yes | `POST orders/{order_id}/accept-cancellation` | `order_id`* |
| `wpss/decline-order-cancellation` | Write | No | `POST orders/{order_id}/reject-cancellation` | `reason`*, `order_id`* |
| `wpss/get-order-requirements` | Read | No | `GET orders/{order_id}/requirements` | `order_id`* |
| `wpss/submit-order-requirements` | Write | No | `POST orders/{order_id}/requirements` | `requirements`*, `order_id`* |
| `wpss/list-extensions` | Read | No | `GET orders/{order_id}/extensions` | `order_id`* |
| `wpss/list-milestones` | Read | No | `GET orders/{order_id}/milestones` | `order_id`* |
| `wpss/list-disputes` | Read | No | `GET disputes` | `status`, `page`, `per_page` |
| `wpss/get-dispute` | Read | No | `GET disputes/{dispute_id}` | `dispute_id`* |
| `wpss/respond-to-dispute` | Write | No | `POST disputes/{dispute_id}/respond` | `response`*, `dispute_id`* |
| `wpss/cancel-dispute` | Destructive | Yes | `POST disputes/{dispute_id}/cancel` | `reason`, `dispute_id`* |
| `wpss/list-buyer-requests` | Read | No | `GET buyer-requests` | `search`, `category`, `budget_min`, `budget_max`, `page`, `per_page` |
| `wpss/get-buyer-request` | Read | No | `GET buyer-requests/{request_id}` | `request_id`* |
| `wpss/close-buyer-request` | Write | No | `PUT buyer-requests/{request_id}` | `request_id`* |
| `wpss/list-request-proposals` | Read | No | `GET buyer-requests/{request_id}/proposals` | `page`, `per_page`, `request_id`* |
| `wpss/list-vendors` | Read | No | `GET vendors` | `search`, `page`, `per_page` |
| `wpss/get-vendor` | Read | No | `GET vendors/{vendor_id}` | `vendor_id`* |
| `wpss/list-payout-balances` | Read | No | `GET withdrawals/balances` | `page`, `per_page` |
| `wpss/list-withdrawals` | Read | No | `GET withdrawals` | `status`, `page`, `per_page` |
| `wpss/list-pending-services` | Read | No | `GET moderation/pending` | `page`, `per_page` |
| `wpss/approve-service` | Write | No | `POST moderation/{service_id}/approve` | `notes`, `service_id`* |
| `wpss/reject-service` | Write | No | `POST moderation/{service_id}/reject` | `reason`*, `service_id`* |
| `wpss/get-tax-report` | Read | No | `GET orders/tax-report` | `first`*, `last`* |
| `wpss/browse-services` | Read | No | `GET services` | `search`, `category`, `min_price`, `max_price`, `sort_by`, `page`, `per_page` |
| `wpss/view-service` | Read | No | `GET services/{id}` | `id`* |
| `wpss/create-service` | Write | No | `POST services` | `title`*, `description`*, `category`*, `packages`*, `tags` |

A cancellation `reason` is one of the reason keys (`changed_mind`, `scope_changed`, `other` and the rest) or your own words.
`category` on `wpss/browse-services` is an ID or a slug.

## Pro abilities **[PRO]**

Registered whenever Pro is active. The license does not affect them.

| Ability | Kind | Confirm | Route | Input |
|---------|------|---------|-------|-------|
| `wpss/analytics-overview` | Read | No | - | `period`, `metrics` |
| `wpss/get-stripe-connect-status` | Read | No | `GET stripe-connect/settings` | none |
| `wpss/list-plans` | Read | No | `GET subscription-plans` | none |
| `wpss/get-plan` | Read | No | `GET subscription-plans/{plan_id}` | `plan_id`* |

The two plan abilities exist only while the Vendor subscriptions module is on. `metrics` is any of `revenue`, `orders`,
`services` and `vendors`; leave it out for all. Pro also adds its own settings to `wpss/get-settings` and `wpss/update-settings`.

## Calling them over HTTP

Abilities live in WordPress's own namespace, `wp-abilities/v1`, not in `wpss/v1`:

```
GET    /wp-json/wp-abilities/v1/abilities
GET    /wp-json/wp-abilities/v1/abilities/wpss/get-settings/run?input[search]=currency
POST   /wp-json/wp-abilities/v1/abilities/wpss/run-setup/run      {"input": {"dry_run": true}}
```

A Read ability is a `GET`, a Write one a `POST`. WordPress wants a `DELETE` for one that is both destructive and safe to repeat, and answers with
the right method if you use the wrong one. Sign in as an administrator, for example with an Application Password.

## Filters

| Filter | What it does |
|--------|--------------|
| `wpss_ability_public` | `( bool $public, string $name )`. Return `false` to hide an ability from AI tools and REST. |
| `wpss_ability_settings` | `( array $rows )`. Add settings of your own, each built with `AbilitySettings::row()`. |
| `wpss_ability_describe` | `( array $about )`. Change what `wpss/describe` says. |
| `wbcom_demo_content` | `( array $text, string $product, array $profile )`. Rewrite the demo's titles for a business. `$product` is `wp-sell-services`. |

## What changed in 2.1.1

- The category is `wpss`; it was `wpss-marketplace`.
- Every ability needs an administrator. Abilities that only made sense for a buyer or a vendor are gone: favorites,
  notifications, conversations and messages, reviews, posting a request, proposals, a vendor's own earnings, level, profile, vacation and
  withdrawal request, opening a dispute, and proposing, submitting or answering milestones and extensions. All of these are still in the REST API.
- New: the setup, settings, demo and overview abilities, vendors and payout balances.

## Adding your own

Register on the same hook and reuse the existing category so your ability appears
alongside the marketplace's:

```php
add_action( 'wp_abilities_api_init', function () {
    if ( ! function_exists( 'wp_register_ability' ) ) {
        return; // WordPress < 6.9.
    }

    wp_register_ability( 'my-plugin/export-orders', array(
        'label'               => __( 'Export Orders', 'my-plugin' ),
        'description'         => __( 'Export marketplace orders as CSV for a date range.', 'my-plugin' ),
        'category'            => 'wpss',
        'input_schema'        => array(
            'type'       => 'object',
            'properties' => array(
                'from' => array( 'type' => 'string', 'format' => 'date' ),
                'to'   => array( 'type' => 'string', 'format' => 'date' ),
            ),
        ),
        'output_schema'       => array( 'type' => 'object' ),
        'execute_callback'    => 'my_plugin_export_orders',
        'permission_callback' => static function (): bool {
            return current_user_can( 'manage_options' );
        },
        'meta'                => array(
            'annotations' => array(
                'readonly'    => true,
                'destructive' => false,
            ),
            'show_in_rest' => true,
        ),
    ) );
} );
```

Two things to get right:

- **Gate on a real capability.** Your permission callback is the only thing standing between an agent and the action. The marketplace's own abilities all ask for `manage_options`.
- **Annotate honestly.** `readonly` and `destructive` are how a client decides whether to confirm with a human first. Marking a write as read-only invites an agent to call it unattended.

## Troubleshooting

| Symptom | Cause |
|---------|-------|
| No `wpss/*` abilities at all | WordPress below 6.9, so registration self-skips |
| Pro abilities missing | Pro is not active |
| `403` on every ability | The user is not an administrator |
| `wpss_confirm_required` | The change cannot be undone; ask the owner, then send `confirm: true` |
| An ability from 2.1.0 is gone | It belonged to members; see [What changed in 2.1.1](#what-changed-in-211) |
| Ability listed but a client cannot call it | Either the ability's permission callback, or the underlying REST route's, returned false for that user |
| Yours does not appear | Registered on the wrong hook, or `show_in_rest` not set |
| Changes not reflected | Object cache -- flush and retry |

## Related

- [Capabilities & Roles](capabilities.md)
- [REST API Controllers](rest-api-controllers.md)
- [Building Custom Integrations](custom-integrations.md)
- [Database Schema](database-schema.md)
