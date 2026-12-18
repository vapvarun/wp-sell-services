# Abilities API

WP Sell Services registers **60 abilities** through the WordPress Abilities API,
and Pro adds **4 more**. They give AI agents, MCP clients, and any Abilities-aware
tool a described, permission-checked way to work with your marketplace -- browse
services, place and manage orders, message, review, and read earnings -- without
that client needing to learn the REST surface.

Every ability is registered with an input schema, an output schema, an execute
callback, and its own permission check.

**They are a facade over the REST API, not a second implementation.** Each
execute callback builds a `WP_REST_Request` against the plugin's own
`wpss/v1` routes and dispatches it internally. That has three consequences worth
knowing:

- Behaviour cannot drift between an ability and its REST route -- there is one code path.
- The route's own permission callback still runs, on top of the ability's. An ability whose permission check passes can still be refused by the endpoint.
- Any filter you have added to a REST route applies to the ability too, for free.

## Requirements

The Abilities API is part of **WordPress 6.9 and later**, which is also the
minimum WP Sell Services requires, so the abilities are there on every supported site.

To check on a given site:

```bash
wp eval 'var_dump( function_exists( "wp_register_ability" ) );'
wp eval 'print_r( array_keys( wp_get_abilities() ) );'
```

## The category

All abilities live under one category:

| Slug | Label |
|------|-------|
| `wpss-marketplace` | Service Marketplace |

Registered on `wp_abilities_api_categories_init`; the abilities themselves on
`wp_abilities_api_init`.

## Free abilities

All are exposed to REST (`show_in_rest`).

**No ability moves money.** There is no ability for checkout, paying an order or a milestone,
tipping, refunds or approving a payout. An agent can read what is due (`wpss/get-order`,
`wpss/list-milestones`, `wpss/list-extensions`) and the member pays it themselves.

### One outcome per ability

Each of these is exactly one REST route, shown below with its `wpss/v1` path. Ids in the path are
inputs; an input marked `*` is required. **Read** abilities are annotated `readonly` and idempotent,
**Destructive** ones `destructive`, so a client knows when to confirm with a human first. The route's
own permission check still runs: `wpss/get-order` for an order you are not part of answers `403`.
A cancellation `reason` is one of the reason keys (`changed_mind`, `scope_changed`, `other` and the rest)
or your own words, shown as written; `note` adds detail.

| Ability | Permission | Kind | Route | Input |
|---------|-----------|------|-------|-------|
| `wpss/list-orders` | Logged in | Read | `GET orders` | `role`, `status`, `page`, `per_page` |
| `wpss/get-order` | Logged in | Read | `GET orders/{order_id}` | `order_id`* |
| `wpss/start-order` | Logged in | Write | `POST orders/{order_id}/start` | `order_id`* |
| `wpss/deliver-order` | Logged in | Write | `POST orders/{order_id}/deliver` | `message`*, `order_id`* |
| `wpss/complete-order` | Logged in | Write | `POST orders/{order_id}/complete` | `order_id`* |
| `wpss/request-order-revision` | Logged in | Write | `POST orders/{order_id}/revision` | `reason`*, `order_id`* |
| `wpss/cancel-order` | Logged in | Destructive | `POST orders/{order_id}/cancel` | `reason`*, `note`, `order_id`* |
| `wpss/accept-order-cancellation` | Logged in | Destructive | `POST orders/{order_id}/accept-cancellation` | `order_id`* |
| `wpss/decline-order-cancellation` | Logged in | Write | `POST orders/{order_id}/reject-cancellation` | `reason`*, `order_id`* |
| `wpss/get-order-requirements` | Logged in | Read | `GET orders/{order_id}/requirements` | `order_id`* |
| `wpss/submit-order-requirements` | Logged in | Write | `POST orders/{order_id}/requirements` | `requirements`*, `order_id`* |
| `wpss/open-dispute` | Logged in | Write | `POST orders/{order_id}/dispute` | `reason`*, `description`*, `order_id`* |
| `wpss/list-extensions` | Logged in | Read | `GET orders/{order_id}/extensions` | `order_id`* |
| `wpss/request-extension` | Logged in | Write | `POST orders/{order_id}/extensions` | `amount`*, `extra_days`*, `reason`*, `order_id`* |
| `wpss/decline-extension` | Logged in | Write | `POST extensions/{extension_id}/decline` | `note`, `extension_id`* |
| `wpss/list-milestones` | Logged in | Read | `GET orders/{order_id}/milestones` | `order_id`* |
| `wpss/propose-milestone` | Logged in | Write | `POST orders/{order_id}/milestones` | `title`*, `description`, `amount`*, `days`, `deliverables`, `order_id`* |
| `wpss/submit-milestone` | Logged in | Write | `POST milestones/{milestone_id}/submit` | `note`, `milestone_id`* |
| `wpss/approve-milestone` | Logged in | Write | `POST milestones/{milestone_id}/approve` | `milestone_id`* |
| `wpss/request-milestone-revision` | Logged in | Write | `POST milestones/{milestone_id}/request-revision` | `reason`, `milestone_id`* |
| `wpss/decline-milestone` | Logged in | Destructive | `POST milestones/{milestone_id}/decline` | `milestone_id`* |
| `wpss/list-disputes` | Logged in | Read | `GET disputes` | `status`, `page`, `per_page` |
| `wpss/get-dispute` | Logged in | Read | `GET disputes/{dispute_id}` | `dispute_id`* |
| `wpss/respond-to-dispute` | Logged in | Write | `POST disputes/{dispute_id}/respond` | `response`*, `dispute_id`* |
| `wpss/cancel-dispute` | Logged in | Write | `POST disputes/{dispute_id}/cancel` | `reason`, `dispute_id`* |
| `wpss/list-buyer-requests` | Logged in | Read | `GET buyer-requests` | `search`, `category`, `budget_min`, `budget_max`, `page`, `per_page` |
| `wpss/list-my-buyer-requests` | Logged in | Read | `GET buyer-requests/mine` | `page`, `per_page` |
| `wpss/get-buyer-request` | Logged in | Read | `GET buyer-requests/{request_id}` | `request_id`* |
| `wpss/close-buyer-request` | Logged in | Write | `PUT buyer-requests/{request_id}` | `request_id`* |
| `wpss/list-request-proposals` | Logged in | Read | `GET buyer-requests/{request_id}/proposals` | `page`, `per_page`, `request_id`* |
| `wpss/accept-proposal` | Logged in | Write | `POST buyer-requests/{request_id}/proposals/{proposal_id}/accept` | `request_id`*, `proposal_id`* |
| `wpss/reject-proposal` | Logged in | Write | `POST buyer-requests/{request_id}/proposals/{proposal_id}/reject` | `reason`, `request_id`*, `proposal_id`* |
| `wpss/list-my-proposals` | Logged in | Read | `GET proposals` | `status`, `page`, `per_page` |
| `wpss/list-conversations` | Logged in | Read | `GET conversations` | `page`, `per_page` |
| `wpss/list-conversation-messages` | Logged in | Read | `GET conversations/{conversation_id}/messages` | `page`, `per_page`, `conversation_id`* |
| `wpss/reply-to-conversation` | Logged in | Write | `POST conversations/{conversation_id}/messages` | `content`*, `conversation_id`* |
| `wpss/mark-notification-read` | Logged in | Write | `POST notifications/{notification_id}/read` | `notification_id`* |
| `wpss/mark-all-notifications-read` | Logged in | Write | `POST notifications/read-all` | none |
| `wpss/list-earnings-history` | Logged in | Read | `GET earnings/history` | `period`, `page`, `per_page` |
| `wpss/list-withdrawals` | Logged in | Read | `GET withdrawals` | `status`, `page`, `per_page` |
| `wpss/get-vendor-profile` | Logged in | Read | `GET vendors/me` | none |
| `wpss/get-seller-level` | Logged in | Read | `GET vendors/me/level` | none |
| `wpss/set-vacation-mode` | Logged in | Write | `POST vendors/me/vacation` | `enabled`*, `message`, `return_date` |
| `wpss/list-pending-services` | `manage_options` | Read | `GET moderation/pending` | `page`, `per_page` |
| `wpss/approve-service` | `manage_options` | Write | `POST moderation/{service_id}/approve` | `notes`, `service_id`* |
| `wpss/reject-service` | `manage_options` | Write | `POST moderation/{service_id}/reject` | `reason`*, `service_id`* |
| `wpss/get-tax-report` | `manage_options` | Read | `GET orders/tax-report` | `first`*, `last`* |

### Other abilities

| Ability | Permission | Read-only | Input |
|---------|-----------|-----------|-------|
| `wpss/browse-services` | Public | Yes | `search`, `category`, `min_price`, `max_price`, `sort_by`, `page`, `per_page` |
| `wpss/view-service` | Public | Yes | `id` |
| `wpss/create-service` | `wpss_manage_services` | No | `title`, `description`, `category`, `packages[]` |
| `wpss/send-message` | Logged in | No | `order_id`, `message` |
| `wpss/view-earnings` | `wpss_manage_services` | Yes | none (all-time summary) |
| `wpss/request-withdrawal` | `wpss_manage_services` | No | `amount`, `method` (both required) |
| `wpss/post-buyer-request` | Logged in | No | `title`, `description`, `budget`, `category`, `deadline` |
| `wpss/submit-proposal` | `wpss_respond_to_requests` | No | `request_id`, `price`, `delivery_days`, `cover_letter` |
| `wpss/leave-review` | Logged in | No | `order_id`, `rating`, `comment` (all required) |
| `wpss/view-notifications` | Logged in | Yes | `unread_only`, `page`, `per_page` |
| `wpss/list-favorites` | Logged in | Yes | `page`, `per_page` |
| `wpss/add-favorite` | Logged in | No | `service_id`* |
| `wpss/remove-favorite` | Logged in | No | `service_id`* |

`wpss/browse-services` and `wpss/view-service` are the only two with a permission
callback that returns `true` unconditionally -- they expose the same public
catalog a visitor can already see. Everything else requires at least a logged-in
user.

Every ability sends its route exactly the fields that route declares; `tests/test-abilities-reach-real-routes.php`
checks this for each one, and `tests/test-abilities-run-over-http.php` runs them over HTTP as a buyer, an
unrelated member and a guest.

These are route abilities too: a few rename their input on the way (`sort_by` becomes `orderby` and `order`,
one `category` becomes `categories`, `budget` becomes `budget_min` and `budget_max`, `comment` becomes `review`).
`category` on `wpss/browse-services` is an ID or a slug, as a string.

Removed in 2.1.0: `wpss/manage-orders` (use the order abilities above, such as `wpss/start-order` and
`wpss/cancel-order`) and `wpss/manage-favorites` (use `wpss/list-favorites`, `wpss/add-favorite` and
`wpss/remove-favorite`).

## Pro abilities **[PRO]**

Registered whenever Pro is active. The license does not affect them.

| Ability | Permission | Read-only | Input |
|---------|-----------|-----------|-------|
| `wpss/analytics-overview` | `manage_options` or `wpss_view_analytics` | Yes | `period`, `metrics[]` (`revenue`, `orders`, `services`, `vendors`; omit for all) |

These three are one route each, read only:

| Ability | Permission | Kind | Route | Input |
|---------|-----------|------|-------|-------|
| `wpss/get-stripe-connect-status` | `manage_options` | Read | `GET stripe-connect/settings` | none |
| `wpss/list-plans` | Logged in | Read | `GET subscription-plans` | none |
| `wpss/get-plan` | Logged in | Read | `GET subscription-plans/{plan_id}` | `plan_id`* |

`wpss/list-plans` and `wpss/get-plan` are registered only while the Vendor subscriptions module is on.
`wpss/get-stripe-connect-status` returns the site-wide state: `enabled`, `auto_payouts`, `mode`
(`test` or `live`), `fee` and `connected_vendors`. In 2.1.0 it replaced `wpss/configure-stripe-connect`,
and the plan abilities replaced `wpss/manage-vendor-subscriptions`.

## Consuming them

### REST

Abilities are discoverable and runnable under the core namespace:

```
/wp-json/wp-abilities/v1/abilities
/wp-json/wp-abilities/v1/abilities/wpss/browse-services
```

Note this is **`wp-abilities/v1`**, WordPress's namespace -- not the plugin's
`wpss/v1`. The two are separate surfaces over the same services.

A client sees only the abilities whose permission callback passes for the
authenticated user, so an anonymous request lists the two public ones and a
vendor's token lists considerably more.

### JavaScript

Use `@wordpress/abilities` rather than hand-rolling fetches, so permission
filtering and schema validation come for free:

```js
import { store as abilitiesStore } from '@wordpress/abilities';
```

## Choosing abilities or REST

They are complementary, not alternatives:

- **Abilities** are self-describing. A client can enumerate what exists, read the input schema, and call it without prior knowledge of your API. That is what makes them useful to an AI agent.
- **REST** is finer-grained and complete. Every route in [REST API Controllers](rest-api-controllers.md) is available; abilities cover the member and owner outcomes that move no money.

Build a normal integration on REST. Reach for abilities when the caller is an
agent, an MCP server, or anything that has to discover capability at runtime.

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
        'category'            => 'wpss-marketplace',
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
            return current_user_can( 'wpss_manage_orders' );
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

- **Gate on a real capability.** Your permission callback is the only thing standing between an agent and the action. Reuse the plugin's capabilities -- see [Capabilities & Roles](capabilities.md).
- **Annotate honestly.** `readonly` and `destructive` are how a client decides whether to confirm with a human first. Marking a write as read-only invites an agent to call it unattended.

## Troubleshooting

| Symptom | Cause |
|---------|-------|
| No `wpss/*` abilities at all | WordPress below 6.9, so registration self-skips |
| Pro abilities missing | Pro inactive or its license invalid |
| Ability listed but a client cannot call it | Either the ability's permission callback, or the underlying REST route's, returned false for that user |
| Yours does not appear | Registered on the wrong hook, or `show_in_rest` not set |
| Changes not reflected | Object cache -- flush and retry |

## Related

- [Capabilities & Roles](capabilities.md)
- [REST API Controllers](rest-api-controllers.md)
- [Building Custom Integrations](custom-integrations.md)
- [Database Schema](database-schema.md)
