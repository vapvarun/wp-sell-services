# Hooks and Filters Reference

WP Sell Services and WP Sell Services Pro fire **454** actions and filters between them.

This page covers the **behavioural** surface -- services, orders, delivery, money, disputes, REST, and the Pro seams -- each with its parameters and the source file that fires it.

**Template hooks are on their own page.** The ~110 `wpss_before_*` / `wpss_after_*` markup slots, the dashboard section hooks, and the display filters are documented next to the templates that fire them, in [Template Overrides](../marketplace-display/template-overrides.md). Use that page when you want to inject markup rather than change behaviour.

Between the two, **377 of the 454** hooks are documented. The rest are internal and may change without notice -- if you need one, open a support request and we will promote it rather than have you bind to a moving target.

> **Verify before you ship.** Hook names and signatures on this page are checked against the 1.3.0 source. Some names in pre-1.3.0 documentation were never fired at all -- if a callback of yours has silently stopped running, search this page for the hook name before assuming a regression.

## Using Hooks

```php
// Actions execute code at specific points
add_action( 'wpss_order_status_changed', 'my_func', 10, 3 );
function my_func( $order_id, $new_status, $old_status ) {
    // Your code here
}

// Filters modify data before it is used
add_filter( 'wpss_review_window_days', fn( $days ) => 14 );
```

## Plugin Lifecycle Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_loaded` | `Plugin $plugin` | `src/Core/Plugin.php:316` |
| `wpss_adapter_initialized` | `EcommerceAdapterInterface $adapter` | `src/Integrations/IntegrationManager.php:136` |

**`wpss_loaded`** is the primary extension hook. All Pro features register here:

```php
add_action( 'wpss_loaded', function( $plugin ) {
    // Plugin is ready - register extensions
}, 10, 1 );
```

## Service Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_service_created` | `int $post_id, array $data` | `src/Services/ServiceManager.php:188` |
| `wpss_service_updated` | `int $service_id, array $data` | `src/Services/ServiceManager.php:305` |

### Service Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_service_types` | `array $types` (id => `label`, `description`, `purchasable`, `steps`, `addons`) | `src/functions/services.php` |
| `wpss_pre_create_service` | `array $data` | `ServiceManager.php` |
| `wpss_pre_update_service` | `array $data, int $service_id` | `ServiceManager.php` |
| `wpss_service_meta_saved` | `int $post_id, WP_Post $post` | `src/Admin/Metaboxes/ServiceMetabox.php:915` |
| `wpss_rest_service_created` | `int $service_id, WP_REST_Request $request` | `src/API/ServicesController.php:811` |
| `wpss_rest_service_updated` | `int $service_id, WP_REST_Request $request` | `src/API/ServicesController.php:1037` |
| `wpss_rest_service_deleted` | `int $service_id, bool $force` | `src/API/ServicesController.php:1102` |

## Moderation Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_service_approved` | `int $service_id, string $notes` | `src/Services/ModerationService.php:231` |
| `wpss_service_rejected` | `int $service_id, string $reason` | `src/Services/ModerationService.php:288` |
| `wpss_service_pending_moderation` | `int $service_id` | `src/Services/ModerationService.php:394` |

## Order Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_order_status_changed` | `int $order_id, string $new_status, string $old_status` | `src/Admin/Pages/ManualOrderPage.php:747` |
| `wpss_order_status_{status}` | `int $order_id, string $old_status` | `OrderService.php:197` |
| `wpss_order_created` | `int $order_id, string $status` | `src/functions/orders.php:879` |

### Order Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_pre_create_order` | `array $order_data` | `StandaloneOrderProvider.php` |
| `wpss_pre_order_status_change` | `bool $allow, int $order_id, string $new_status, string $old_status` | `OrderService.php` |
| `wpss_order_started` | `int $order_id` | `src/API/OrdersController.php:1237` |
| `wpss_order_completed` | `int $order_id, object $order` | `src/Services/OrderWorkflowManager.php:848` |
| `wpss_order_cancelled` | `int $order_id, int $user_id, string $reason` | `src/Services/OrderWorkflowManager.php:930` |
| `wpss_order_disputed` | `int $order_id, int $opened_by, string $reason` | `src/API/OrdersController.php:1502` |
| `wpss_order_message_created` | `int $message_id, int $order_id, int $user_id` | `src/API/OrdersController.php:931` |
| `wpss_requirement_field_label` | `string $label, string $key` | `src/functions/requirements.php:40` |
| `wpss_after_status_change_notification` | `int $order_id, string $new_status, string $old_status` | `src/Services/OrderWorkflowManager.php:809` |
| `wpss_send_requirements_reminder_email` | `int $order_id, int $reminder_num, string $message` | `src/Services/OrderWorkflowManager.php:628` |
| `wpss_requirements_timeout` | `int $order_id, bool $auto_start` | `src/Services/OrderWorkflowManager.php:771` |

> **Removed in 1.4.0: `wpss_order_accepted`, `wpss_order_rejected`,
> `wpss_order_delivered`.** The first two went when the dead `accept` / `reject`
> order verbs were removed -- they never had a real transition behind them.
> `wpss_order_delivered` went when `deliver` was routed through
> `DeliveryService`, which already fires its own, better-shaped hooks.
>
> Rebind as follows:
>
> | Was | Use instead |
> |---|---|
> | `wpss_order_accepted` | `wpss_order_paid`, or `wpss_order_status_changed` -- an order is accepted by being paid |
> | `wpss_order_rejected` | `wpss_order_cancelled` |
> | `wpss_order_delivered` | `wpss_delivery_submitted` (`$delivery_id, $order_id`) or `wpss_delivery_accepted` (`$order_id`) |
>
> All three are gone from the source, so a callback still bound to them runs
> never -- silently. Grep your integrations.

## Delivery Actions

### Delivery Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_pre_submit_delivery` | `array $delivery_data, int $order_id` | `DeliveryService.php` |

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_delivery_submitted` | `int $delivery_id, int $order_id` | `src/Services/DeliveryService.php:234` |
| `wpss_delivery_accepted` | `int $order_id` | `src/Services/DeliveryService.php:288` |
| `wpss_revision_requested` | `int $order_id, string $reason` | `src/Services/DeliveryService.php:359` |
| `wpss_requirements_submitted` | `int $order_id, array $field_data, array $attachments` | `src/Services/RequirementsService.php:562` |
| `wpss_cancellation_requested` | `int $order_id, int $user_id, string $reason, string $note` | `src/Services/OrderService.php:1665` |
| `wpss_order_auto_refunded` | `int $order_id, object $order, mixed $refund_result` | `src/Services/OrderWorkflowManager.php:1894` |
| `wpss_new_order_message` | `int $order_id, int $sender_id, string $content, int $conversation_id` (order ID 0 in a "Contact me" conversation; chat only; not deliveries or revision requests) | `src/Services/ConversationService.php:455` |

## Payment and Gateway Actions

These hooks fire during payment processing, gateway interactions, and checkout flow.

### Standalone Adapter

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_standalone_adapter_init` | `StandaloneAdapter $adapter` | `src/Integrations/Standalone/StandaloneAdapter.php:156` |
| `wpss_standalone_checkout_processed` | `int $order_id, array $order_data` | `StandaloneCheckoutProvider.php:143` |
| `wpss_standalone_order_complete` | `object $order` | `src/Integrations/Standalone/StandaloneOrderProvider.php:813` |
| `wpss_order_paid` | `int $order_id, string $transaction_id` | `src/Integrations/Standalone/StandaloneOrderProvider.php:509` |
| `wpss_order_status_pending_requirements` | `int $order_id, string $old_status` | `src/Integrations/Standalone/StandaloneOrderProvider.php:499` |
| `wpss_payment_callback` | `string $gateway_id` | `src/Core/Plugin.php:1336` |

### Offline Gateway

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_offline_multi_orders_created` | `array $order_ids, int $customer_id` | `src/Integrations/Gateways/OfflineGateway.php:775` |
| `wpss_offline_order_created` | `int $order_id, object $order` | `src/Integrations/Gateways/OfflineGateway.php:813` |
| `wpss_offline_order_paid` | `int $order_id, string $transaction_id, string $payment_method` | `src/Services/ManualPaymentService.php:90` |

### Stripe Gateway

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_stripe_webhook_received` | `string $event_type, object $data, string $payload` | `src/Integrations/Stripe/StripeGateway.php:686` |
| `wpss_stripe_refund_processed` | `string $payment_intent_id, object $charge` | `src/Integrations/Stripe/StripeGateway.php:1618` |

### Chargebacks

Fired by every gateway through one door on the base gateway. An opened chargeback moves no money; a lost one is settled through the refund seam (`wpss_gateway_refund_received`).

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_chargeback_opened` | `string $dispute_id, int[] $order_ids, array $record` | `src/Services/ChargebackService.php:93` |
| `wpss_chargeback_closed` | `string $dispute_id, int[] $order_ids, string $outcome` | `src/Services/ChargebackService.php:137` |

### PayPal Gateway

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_paypal_refund_processed` | `string $url, array $resource` | `src/Integrations/PayPal/PayPalGateway.php:1098` |

### Payment REST API

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_rest_offline_order_created` | `int $order_id, object $order, string $gateway_id` | `src/Integrations/Gateways/AbstractPaymentGateway.php:478` |

### Payment Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_stripe_payment_intent_args` | `array $params, int $order_id, int $vendor_id` | `src/Integrations/Stripe/StripeGateway.php:298` |
| `wpss_rest_create_payment_intent` | `null, object $gateway, float $amount, string $currency, int $service_id, int $package_id, object $pay_order` | `src/Integrations/Gateways/AbstractPaymentGateway.php:111` |
| `wpss_rest_confirm_payment` | `null, object $gateway, string $payment_id, int $service_id, int $package_id, object $pay_order` | `src/Integrations/Gateways/AbstractPaymentGateway.php:136` |
| `wpss_tax_rate` | `float $rate, array $context` | `src/functions/tax.php` |
| `wpss_tax_components` | `array $components, array $context` | `src/functions/tax.php` |
| `wpss_price_tax_note` | `string $note, int $service_id` | `src/functions/tax.php` |

**`wpss_stripe_payment_intent_args`** lets you modify Stripe PaymentIntent parameters before creation:

```php
add_filter( 'wpss_stripe_payment_intent_args', function( $params, $order_id, $vendor_id ) {
    $params['metadata']['custom_field'] = 'value';
    return $params;
}, 10, 3 );
```

**`wpss_tax_rate`** is for tax rules the Tax settings cannot express, such as a tax-exempt buyer or a different rate for some services. Country and state rates belong in the settings. It runs last, once per order, and only while tax is on: with tax off nothing adds tax, this filter included.

`$context` carries `user_id` (the buyer, 0 for a guest), `vendor_id`, `item_type` (`service`, `milestone`, `extension`, `tip`, `offer` or `request`), `item_id` (the service), `amount`, `currency`, `billing_country`, `billing_state`, `billing_postcode`, `billing_company`, `billing_gst` (the buyer's tax number) and `mode`. Billing values are empty strings when not given.

```php
// A school buying through the marketplace pays no tax.
add_filter( 'wpss_tax_rate', function( $rate, $context ) {
    if ( $context['user_id'] && get_user_meta( $context['user_id'], 'is_school', true ) ) {
        return 0.0;
    }
    return $rate;
}, 10, 2 );
```

**`wpss_tax_components`** replaces the list of taxes a sale is charged, for example a county and a city rate from an outside tax service. Each entry is `array( 'name' => 'County', 'rate' => 1.5, 'compound' => false )`; a compound tax is charged on the price plus the taxes before it. Return an empty list to charge no tax.

**`wpss_price_tax_note`** changes the words under a package's price ("Plus tax, calculated at checkout."), or hides them with `''`. Display only: it changes no amount. New in 2.1.1.

`wpss_checkout_tax_rate( $rate, $vendor_id, $service_id )` is deprecated since 2.1.0. It still applies, before `wpss_tax_rate`, but only while tax is on.

## Data Cascade Actions

These hooks fire when services, requests, or users are deleted and related data is cleaned up. Use them for custom cleanup logic.

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_before_cascade_delete_service` | `int $service_id` | `src/Services/DataCascadeHandler.php:117` |
| `wpss_after_cascade_delete_service` | `int $service_id` | `src/Services/DataCascadeHandler.php:152` |
| `wpss_before_cascade_delete_request` | `int $request_id` | `src/Services/DataCascadeHandler.php:168` |
| `wpss_after_cascade_delete_request` | `int $request_id` | `src/Services/DataCascadeHandler.php:179` |
| `wpss_before_cascade_delete_user` | `int $user_id` | `src/Services/DataCascadeHandler.php:278` |
| `wpss_after_cascade_delete_user` | `int $user_id` | `src/Services/DataCascadeHandler.php:346` |

```php
// Clean up custom data when a service is deleted
add_action( 'wpss_before_cascade_delete_service', function( $service_id ) {
    global $wpdb;
    $wpdb->delete( $wpdb->prefix . 'my_custom_table', [ 'service_id' => $service_id ] );
} );
```

## Vendor Actions

### Vendor Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_pre_vendor_register` | `array $profile_data, int $user_id` | `VendorService.php` |
| `wpss_vendor_profile_allowed_fields` | `array $allowed_fields` | `VendorService.php` |
| `wpss_vendor_pitch_stats` | `array $stats` | `src/functions/vendors.php:1023` |
| `wpss_vendor_pitch_steps` | `array $steps` | `src/Frontend/Shortcodes.php:1393` |

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_vendor_registered` | `int $user_id, array $profile_data` | `src/Services/VendorService.php:207` |
| `wpss_vendor_profile_updated` | `int $user_id, array $filtered_data` | `src/Services/VendorService.php:668` |
| `wpss_vendor_vacation_mode_changed` | `int $user_id, bool $enabled, string $message` | `src/Services/VendorService.php:719` |
| `wpss_vendor_tier_changed` | `int $user_id, string $tier` | `src/Services/VendorService.php:760` |
| `wpss_vendor_level_promoted` | `int $user_id, string $new_level, string $current_level` | `src/Services/SellerLevelService.php:368` |
| `wpss_vendor_level_updated` | `int $user_id, string $level` | `src/Services/SellerLevelService.php:265` |
| `wpss_vendor_status_updated` | `int $vendor_id, string $status` | `src/Services/VendorService.php:483` |
| `wpss_vendor_commission_updated` | `int $vendor_id, float $rate` | `src/Admin/Pages/VendorsPage.php:1480` |
| `wpss_vendor_contacted` | `int $vendor_id, int $user_id, int $service_id, string $message, array $attachments` | `src/Frontend/AjaxHandlers.php:2029` |
| `wpss_vendor_access_granted` | `int $user_id` | `src/Services/VendorService.php:549` |
| `wpss_vendor_access_revoked` | `int $user_id` | `src/Services/VendorService.php:601` |

## Financial Actions

### Financial Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_commission_base_amount` | `float $base_amount, int $order_id, int $vendor_id` | `CommissionService.php` |

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_commission_recorded` | `int $order_id, array $commission, int $vendor_id` | `src/Services/CommissionService.php:359` |
| `wpss_withdrawal_requested` | `int $withdrawal_id, int $vendor_id, float $amount` | `src/Services/EarningsService.php:844` |
| `wpss_withdrawal_processed` | `int $withdrawal_id, string $status, object $withdrawal` | `src/Services/EarningsService.php:1464` |
| `wpss_auto_withdrawal_created` | `int $withdrawal_id, int $vendor_id, float $amount` | `src/Services/EarningsService.php:2142` |
| `wpss_tip_order_created` | `int $tip_order_id, int $parent_order_id, int $customer_id, float $amount` | `src/Services/TippingService.php:360` |
| `wpss_tip_sent` | `int $tip_txn_id, int $parent_order_id, int $vendor_id, int $customer_id, float $vendor_earnings, string $vendor_notes` | `src/Services/TippingService.php:567` |

`wpss_tip_order_created` fires when the tip checkout is started; `wpss_tip_sent`
fires only once the tip is actually paid and credited. The first argument of
`wpss_tip_sent` is the **wallet transaction id**, not the tip order id, and the
amount passed is the vendor's net earnings after commission -- not the gross
tip. Tips are excluded from commission by default, so the two usually match.

## Dispute Actions

### Dispute Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_pre_open_dispute` | `array $dispute_data, int $order_id` | `DisputeService.php` |

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_dispute_opened` | `int $dispute_id, int $order_id, int $opened_by, array $data` | `src/Services/DisputeService.php:406` |
| `wpss_dispute_evidence_added` | `int $dispute_id, int $user_id` | `src/Services/DisputeService.php:561` |
| `wpss_dispute_status_changed` | `int $dispute_id, string $status, string $old_status` | `src/Services/DisputeService.php:874` |
| `wpss_dispute_resolved` | `int $dispute_id, string $resolution, object $dispute, float $refund_amount` | `src/Services/DisputeService.php:1093` |
| `wpss_dispute_response_submitted` | `int $message_id, int $dispute_id, int $user_id` | `src/Services/DisputeWorkflowManager.php:208` |
| `wpss_dispute_escalated` | `int $dispute_id, string $reason, int $escalated_by` | `src/Services/DisputeWorkflowManager.php:303` |
| `wpss_dispute_cancelled` | `int $dispute_id, int $user_id, string $reason` | `src/Services/DisputeWorkflowManager.php:504` |

## Review, Request, and Proposal Actions

### Review Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_pre_create_review` | `array $review_data, int $order_id` | `ReviewService.php` |

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_review_created` | `int $review_id, int $order_id` | `src/Services/ReviewService.php:113` |
| `wpss_review_reply_created` | `int $review_id` | `src/API/ReviewsController.php:655` |
| `wpss_buyer_request_created` | `int $post_id, array $data` | `src/Services/BuyerRequestService.php:134` |
| `wpss_buyer_request_updated` | `int $request_id, array $data` | `src/Services/BuyerRequestService.php:226` |
| `wpss_buyer_request_status_changed` | `int $request_id, string $status, string $old_status` | `src/Services/BuyerRequestService.php:736` |
| `wpss_request_converted_to_order` | `int $order_id, int $request_id, int $proposal_id, object $request, object $proposal` | `src/Services/BuyerRequestService.php:1372` |
| `wpss_proposal_submitted` | `int $proposal_id, int $request_id, int $vendor_id, array $proposal_data` | `src/Services/ProposalService.php:209` |
| `wpss_proposal_updated` | `int $proposal_id, array $update_data` | `src/Services/ProposalService.php:472` |
| `wpss_proposal_accepted` | `int $proposal_id, object $proposal, object $request` | `src/Services/BuyerRequestService.php:1314` |
| `wpss_proposal_rejected` | `int $proposal_id, object $proposal, string $reason` | `src/Services/ProposalService.php:569` |
| `wpss_proposal_withdrawn` | `int $proposal_id, object $proposal` | `src/Services/ProposalService.php:614` |
| `wpss_proposal_deleted` | `int $proposal_id, object $proposal` | `src/Services/ProposalService.php:1069` |
| `wpss_proposal_status_updated` | `int $proposal_id, string $status` | `src/Services/BuyerRequestService.php:1294` |
| `wpss_buyer_request_deleted` | `int $request_id` | `src/Services/BuyerRequestService.php:1607` |
| `wpss_buyer_request_meta_saved` | `int $post_id, WP_Post $post` | `src/Admin/Metaboxes/BuyerRequestMetabox.php:357` |

## Milestone and Extension Actions

A milestone is a **sub-order** of the parent order, so every hook passes both
ids: `$milestone_id` is the sub-order, `$order_id` is the parent. See
[Sub-Order Pattern](https://github.com/vapvarun/wp-sell-services/blob/main/docs/architecture/SUB_ORDER_PATTERN.md).

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_milestone_proposed` | `int $milestone_id, int $order_id, int $vendor_id` | `src/Services/BuyerRequestService.php:1272` |
| `wpss_milestone_paid` | `int $milestone_id, int $order_id, int $vendor_id, int $customer_id, float $vendor_earnings` | `src/Services/MilestoneService.php:387` |
| `wpss_milestone_submitted` | `int $milestone_id, int $order_id, int $vendor_id, int $customer_id` | `src/Services/MilestoneService.php:587` |
| `wpss_milestone_approved` | `int $milestone_id, int $order_id, int $vendor_id, int $customer_id` | `src/Services/MilestoneService.php:654` |
| `wpss_milestone_declined` | `int $milestone_id, int $order_id, int $customer_id` | `src/Services/MilestoneService.php:851` |
| `wpss_milestone_revision_requested` | `int $milestone_id, int $parent_id, int $vendor_id, int $customer_id, string $reason` | `src/Services/MilestoneService.php:789` |
| `wpss_extension_request_created` | `int $request_id, int $pay_order_id, int $parent_order_id, int $vendor_id` | A vendor offered an extension and the buyer has not paid yet. `ExtensionOrderService.php` |
| `wpss_extension_rejected` | `int $request_id, int $order_id, int $customer_id, string $note` | The buyer declined the offer. `ExtensionOrderService.php` |
| `wpss_extension_approved` | `int $pay_order_id, int $parent_order_id, int $vendor_id, int $customer_id, float $vendor_earnings, int $extra_days, int $request_id` | Paid extension approved and the vendor credited. NET earnings, not gross. `ExtensionOrderService.php` |

> **Renamed in 1.3.0.** The milestone lifecycle uses *proposed* and *declined*,
> not *created* and *rejected* -- see [Milestone terminology](https://github.com/vapvarun/wp-sell-services/blob/main/docs/decisions/milestone-terminology.md).
> `wpss_milestone_created`, `wpss_milestone_rejected`,
> `wpss_extension_requested`, `wpss_extension_request_approved` and
> `wpss_extension_request_rejected` were listed in earlier docs but are **not fired by
> the plugin**. Callbacks bound to those names never run.
>
> `wpss_extension_approved` is a different case: it **does** fire, with seven
> arguments, when a paid extension is approved and the vendor is credited. It
> was wrongly grouped with the three above. See the extensions table. Note also that
> `wpss_milestone_approved` passes `$vendor_id` as its third argument, not an
> amount -- if you need the money, read it from the sub-order or hook
> `wpss_milestone_paid`.

## Admin and Settings Actions

These hooks fire in the WordPress admin area for order management, service meta, and settings pages.

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_admin_order_actions` | `object $order, string $status` | `src/Admin/Admin.php:3370` |
| `wpss_gateway_cards` | `Settings $settings` | `src/Admin/Settings.php:2310` |

### Admin Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_service_meta_fields` | `array $fields, int $post_id` | `src/Admin/Metaboxes/ServiceMetabox.php:210` |
| `wpss_pro_upgrade_url` | `string $url` (default `https://wbcomdesigns.com/downloads/wp-sell-services-pro/`) | `src/functions/urls.php:1356` |
| `wpss_docs_url` | `string $url` (default `https://wbcomdesigns.com/docs/wp-sell-services/`) | `src/functions/urls.php:1366` |

_`wpss_pro_upgrade_url` (added 1.3.0) controls where every "Upgrade to Pro" call-to-action points - the admin upgrade screen and the in-wizard prompts. Point it at your own landing page or an in-site URL:_

```php
add_filter( 'wpss_pro_upgrade_url', function( $url ) {
    return home_url( '/go-pro/' );
} );
```

### File Downloads

Every customer file (order files, buyer-request files, pre-sale contact files) is streamed by one response builder. By default PHP reads the file out. On a server that can send files itself, switch that on:

```php
// Apache with mod_xsendfile, or lighttpd.
add_filter( 'wpss_file_download_method', fn() => 'xsendfile' );

// nginx: map the disk path to an `internal` location.
add_filter( 'wpss_file_download_method', fn() => 'xaccel' );
add_filter( 'wpss_file_xaccel_path', fn( $location, $path ) => '/protected-files/' . basename( dirname( $path ) ) . '/' . basename( $path ), 10, 2 );
```

Who may read a file is `wpss_can_read_file( $scope, $scope_id )`, with scope `order`, `conversation` or `request`. Build a link with `wpss_file_link( $scope, $scope_id, $file_id )`.

### Feature Modules

Every switchable feature registers on one filter and is switched on **Settings > Features** (`GET|POST /wpss/v1/modules`). Read the state with `wpss_module_enabled( $id )`; change it with `wpss_set_modules( array( $id => true ) )`, which refuses a module whose requirements are off and turns dependants off with it.

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_modules` (filter) | `array $modules` keyed by id: `name`, `description`, `group`, `tier`, `default`, `requires`, `boot`, `seed`, `settings_url`, `available`, `unavailable_reason` | `src/functions/modules.php:53` |
| `wpss_modules_changed` (action) | `array $changed` id => bool, dependants included | `src/functions/modules.php:203` |

`boot` runs once at `init` priority 0 whether the module is on or off, so existing orders, webhooks and refunds keep working; the module gates new use on `wpss_module_enabled()`. `seed` returns the feature's old on/off value (or null) the first time a site meets the module, so an upgrade keeps what was running.

```php
add_filter( 'wpss_modules', function ( array $modules ): array {
    $modules['my_feature'] = array(
        'name'        => __( 'My feature', 'my-plugin' ),
        'description' => __( 'What it does for the owner.', 'my-plugin' ),
        'group'       => 'engagement',
        'default'     => false,
        'boot'        => 'my_feature_boot',
    );
    return $modules;
} );
```

## Dashboard Menu Visibility Filters

_Added in 1.3.0._ Role-based menu visibility lets you show or hide dashboard sections per user role. Gate a section programmatically with:

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_can_access_dashboard_section` | `bool $can_access, string $section, int $user_id` | `MenuVisibility.php` |

```php
// Hide the "Earnings" section from a custom role
add_filter( 'wpss_can_access_dashboard_section', function( $can, $section, $user_id ) {
    if ( 'earnings' === $section && user_can( $user_id, 'my_limited_role' ) ) {
        return false;
    }
    return $can;
}, 10, 3 );
```

## Currency Display Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_catalog_price_html` | `string $html, float $amount, string $context` | `src/functions/money.php:385` |

_`wpss_catalog_price_html` (added 1.3.0) is the single seam for catalog price display. Base currency is authoritative for all stored amounts; this filter is where an add-on (such as the Pro display-currency hint) injects a converted, visitor-facing price without changing the stored value._

```php
// Add custom fields to the service meta box in wp-admin
add_filter( 'wpss_service_meta_fields', function( $fields, $post_id ) {
    $fields['custom_field'] = [
        'label' => 'Custom Field',
        'type'  => 'text',
        'value' => get_post_meta( $post_id, '_wpss_custom_field', true ),
    ];
    return $fields;
}, 10, 2 );
```

## Service Wizard Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_service_wizard_saved` | `int $service_id, array $sanitized_data` | `src/Frontend/ServiceWizard.php:2043` |
| `wpss_wizard_pricing_after` | `WP_Post\|null $service` | `ServiceWizard.php` |
| `wpss_wizard_save_service_meta` | `int $service_id, array $data` | `ServiceWizard.php` |

### Service Wizard Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_vendor_can_create_service` | `bool $can_create, int $user_id` | `src/API/ServicesController.php:1531` |
| `wpss_services_per_page` | `int $per_page` (default 12) | `src/Frontend/ServiceArchiveView.php:661` |
| `wpss_wizard_service_data` | `array $data, int $service_id` | `ServiceWizard.php` |
| `wpss_wizard_sanitize_service_data` | `array $sanitized, array $raw` | `ServiceWizard.php` |

```php
// Prevent unverified vendors from creating services
add_filter( 'wpss_vendor_can_create_service', function( $allowed, $user_id ) {
    if ( ! get_user_meta( $user_id, '_wpss_identity_verified', true ) ) {
        return false;
    }
    return $allowed;
}, 10, 2 );
```

### Wizard Extension Surface (Add-on Integration - 1.2.0)

These four hooks form the contract that lets add-ons (such as Pro's recurring billing) inject fields into the frontend Create/Edit Service wizard without patching core files.

**`wpss_wizard_service_data`** - seed extra keys into the wizard's edit-form data model so they pre-fill when a vendor edits an existing service:

```php
add_filter( 'wpss_wizard_service_data', function( $data, $service_id ) {
    $data['my_billing_cycle'] = get_post_meta( $service_id, '_wpss_billing_cycle', true ) ?: 'one_time';
    return $data;
}, 10, 2 );
```

**`wpss_wizard_pricing_after`** - render extra fields after the Pricing step. Markup runs inside the wizard's Alpine.js scope; bind inputs with `x-model="data.your_key"`:

```php
add_action( 'wpss_wizard_pricing_after', function( $service ) {
    ?>
    <div class="wpss-field-group">
        <label><?php esc_html_e( 'Billing cycle', 'my-addon' ); ?></label>
        <select x-model="data.my_billing_cycle">
            <option value="one_time"><?php esc_html_e( 'One-time', 'my-addon' ); ?></option>
            <option value="monthly"><?php esc_html_e( 'Monthly', 'my-addon' ); ?></option>
        </select>
    </div>
    <?php
} );
```

**`wpss_wizard_sanitize_service_data`** - sanitize your injected keys from the untrusted client JSON payload before save:

```php
add_filter( 'wpss_wizard_sanitize_service_data', function( $sanitized, $raw ) {
    $allowed = [ 'one_time', 'monthly', 'yearly' ];
    $sanitized['my_billing_cycle'] = in_array( $raw['my_billing_cycle'] ?? '', $allowed, true )
        ? $raw['my_billing_cycle']
        : 'one_time';
    return $sanitized;
}, 10, 2 );
```

**`wpss_wizard_save_service_meta`** - persist your custom meta. Fires on **both** save-draft and publish (unlike `wpss_service_wizard_saved`, which fires on publish only):

```php
add_action( 'wpss_wizard_save_service_meta', function( $service_id, $data ) {
    if ( isset( $data['my_billing_cycle'] ) ) {
        update_post_meta( $service_id, '_wpss_billing_cycle', $data['my_billing_cycle'] );
    }
}, 10, 2 );
```

## Dashboard Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_dashboard_section_before_content` | `string $section, int $user_id` | `src/Frontend/UnifiedDashboard.php:1103` |

### Dashboard Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_dashboard_default_section` | `string $section, int $user_id` | `UnifiedDashboard.php` |

```php
// Add a notice at the top of the earnings dashboard section
add_action( 'wpss_dashboard_section_before_content', function( $section, $user_id ) {
    if ( 'earnings' === $section ) {
        echo '<div class="wpss-notice">Minimum withdrawal is $50.</div>';
    }
}, 10, 2 );
```

**`wpss_dashboard_default_section`** - the landing section when no section is in the URL. Defaults to `sales` for active vendors and `orders` for buyers:

```php
// Always land on the messages section regardless of role
add_filter( 'wpss_dashboard_default_section', function( $section, $user_id ) {
    return 'messages';
}, 10, 2 );
```

## Cart and Checkout Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_add_service_to_cart` | `bool $added, array $cart_item, object $adapter` | `src/Checkout/ServiceCart.php:164` |
| `wpss_pay_order_url_lookup` | `string $url, int $order_id, ?object $order` | `src/functions/urls.php` |
| `wpss_ensure_pay_order` | `string $url, int $order_id` | `src/functions/urls.php` |

### The pay-order seam: `wpss_pay_order_url_lookup` + `wpss_ensure_pay_order`

This is the one seam for **"send the buyer somewhere they can pay THIS
order."** Every tip, milestone phase, paid extension and accepted proposal
resolves its pay link through it -- on the order page, in the dashboard, in the
REST `checkout_url` field, and in the emails the plugin sends.

Never rebuild that URL inline. Code that does is correct on the standalone rail
and broken on every other one.

```php
// Read: where the buyer will pay. Safe once per row on any list or page.
$url = wpss_get_pay_order_url( $order_id );            // src/functions/urls.php
// Write: the buyer is paying now. The rail creates its store order here.
$url = wpss_ensure_pay_order( $order_id );              // src/functions/urls.php
```

**Default (unfiltered):** `/<checkout page>/pay/{id}/` on the standalone rail
(`?pay_order={id}` without pretty permalinks). On a store rail the read helper
returns `<WPSS checkout page>?pay_order={id}`, a dormant page that resolves
through `wpss_ensure_pay_order()` on `template_redirect` - so the store order
is created when the buyer clicks, not when a list is rendered.

**Why it needs a filter at all:** a cart-based rail has no concept of "pay this
existing order." Appending `?pay_order=N` to a WooCommerce checkout URL lands
the buyer on an **empty cart with no way to pay and no error message** -- which
is exactly what every tip, milestone and extension link did in Woo mode before
1.4.0.

#### Pay-order support by rail

**This table is the single source of truth for which rails can pay one
existing order.** Every other page links here rather than restating it -- the
copies that used to live in the REST, WooCommerce and coverage pages each
drifted separately, and three of them were still saying FluentCart had no
pay-order rail after it gained one.

| Rail | Can pay one existing order? | Resolver | Caveats |
|---|---|---|---|
| Standalone | **Yes**, natively | none needed -- `/pay/N/` on the plugin's own checkout | Lock-step milestone order is enforced here |
| WooCommerce | **Yes** | `WCPayOrderResolver` **[PRO]** | Creates or reuses a `wc-pending` WC order; lock-step is *not* enforced on the WC order-pay URL |
| FluentCart | **Yes** | `FluentCartPayOrderResolver` **[PRO]** | Beta rail, off until `wpss_pro_beta_rails` returns true; mints a FluentCart order carrying one fee line; lock-step is *not* enforced on its checkout URL |
| EDD | **No** | none | No Pay button at all -- `wpss_can_pay_single_order()` is false, so tips, phases and extensions cannot be charged on this rail |

Both Pro resolvers hook the read and the write half: `wpss_pay_order_url_lookup`
rebuilds a URL from what the WPSS row already knows, `wpss_ensure_pay_order`
creates the store order when the buyer clicks.

**Two things to know before you hook it:**

1. **The read filter must not write.** `wpss_get_pay_order_url()` runs once
   per unpaid row on every order list, order page, REST shape and email.
   `wpss_pay_order_url_lookup` may only return a URL the rail already knows
   (Pro stores the WC order id and key on the WPSS row when it creates the
   order). Creating the store order belongs in `wpss_ensure_pay_order`, which
   runs on click and on the writes that create a tip, phase or extension.
   Make it idempotent, as `WCPayOrderResolver` is.
2. **It is not a security gate.** The milestone lock-step guard lives on the
   *checkout* side, not here. `wpss_can_pay_single_order()` is true when a
   rail hooks either filter.

```php
// Point a custom rail at its own pay page.
add_filter( 'wpss_pay_order_url_lookup', function ( string $url, int $order_id, ?object $order ): string {
    $known = $order->meta['my_gateway_invoice'] ?? '';
    return $known ? my_gateway_pay_page_url( $known ) : $url;   // read only
}, 10, 3 );

add_filter( 'wpss_ensure_pay_order', function ( string $url, int $order_id ): string {
    $order = wpss_get_order( $order_id );
    if ( ! $order || 'paid' === ( $order->payment_status ?? '' ) ) {
        return $url;
    }
    return my_gateway_create_or_reuse_invoice( $order );         // the write
}, 10, 2 );
```

See [WooCommerce Checkout](../payments-checkout/woocommerce-checkout.md#paying-a-milestone-tip-or-extension)
for the full WC implementation.

## Email Filters

These filters let you customize outgoing email content without modifying templates.

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_email_from_name` | `string $from_name` | `src/Services/EmailService.php:2676` |
| `wpss_email_header_vars` | `array $template_vars, string $type` | `src/Services/EmailService.php:2652` |
| `wpss_vendor_pending_email_content` | `string $content, object $user, string $platform_name` | `src/Services/NotificationService.php:1962` |
| `wpss_create_notification` | `bool $notify, int $user_id, string $type` | `src/Services/NotificationService.php:81` |

```php
// Change the "From" name on all marketplace emails
add_filter( 'wpss_email_from_name', function( $name ) {
    return 'DesignHub Marketplace';
} );

// Customize the "vendor application received" email content
add_filter( 'wpss_vendor_pending_email_content', function( $content, $user, $platform ) {
    $content .= '<p>We review applications within two business days.</p>';
    return $content;
}, 10, 3 );
```

## Other Actions

### Other Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_pre_send_message` | `array $message_data, int $conversation_id` | `ConversationService.php` |
| `wpss_validate_add_to_cart` | `bool $valid, int $service_id, int $package_id, int $user_id` | `CartController.php` |
| `wpss_cart_item_data` | `array $cart_item, int $service_id, int $package_id` | `CartController.php` |
| `wpss_email_subject` | `string $subject, string $type, string $to` | `EmailService.php` |
| `wpss_template_args` | `array $args, string $template_name` | `functions.php` |

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_message_sent` | `object $message, object $conversation` | `src/Services/ConversationService.php:437` |
| `wpss_notification_created` | `int $notification_id, int $user_id, string $type, array $data` | `src/Services/NotificationService.php:136` |
| `wpss_portfolio_item_created` | `int $item_id, int $vendor_id, array $data` | `src/Services/PortfolioService.php:199` |
| `wpss_portfolio_item_updated` | `int $item_id, array $data` | `src/Services/PortfolioService.php:302` |
| `wpss_portfolio_item_deleted` | `int $item_id, object $item` | `src/Services/PortfolioService.php:352` |
| `wpss_settings_tab_{tab}` | *(none)* | `Settings.php:985` |
| `wpss_advanced_settings_sections` | *(none)* | `src/Admin/Settings.php:2558` |

## Filters

### Provider Registration

| Filter | File | Default |
|--------|------|---------|
| `wpss_ecommerce_adapters` | `IntegrationManager.php:67` | Standalone only (Pro adds WooCommerce, EDD, FluentCart) |
| `wpss_payment_gateways` | `Plugin.php:813` | Test gateway (debug) |
| `wpss_product_types` | `Plugin.php:2770` | `service` (ServiceProductType) |
| `wpss_wallet_providers` **[PRO]** | `Plugin.php:825` | Empty |
| `wpss_storage_providers` **[PRO]** | `Plugin.php:837` | Empty |
| `wpss_analytics_widgets` **[PRO]** | `Plugin.php:861` | Empty |

### Service Wizard Limits

| Filter | File | Free Default |
|--------|------|-------------|
| `wpss_service_max_packages` | `ServiceWizard.php:116` | 3 |
| `wpss_service_max_gallery` | `ServiceWizard.php:126` | 4 |
| `wpss_service_max_videos` | `ServiceWizard.php:136` | 1 |
| `wpss_service_max_extras` | `ServiceWizard.php:146` | 3 |
| `wpss_service_max_faq` | `ServiceWizard.php:156` | 5 |
| `wpss_service_max_requirements` | `ServiceWizard.php:166` | 5 |

### Data Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_format_price` | `$formatted, $price, $currency` | `src/functions/money.php:55` |
| `wpss_currency` | `$currency` | `src/functions/money.php:917` |
| `wpss_platform_name` | `$platform_name` | `src/functions/core.php:34` |
| `wpss_is_vendor` | `$is_vendor, $user_id` | `src/functions/vendors.php:232` |
| `wpss_order_number_prefix` | `$prefix` (default `'WPSS-'`) | `src/Database/Repositories/OrderRepository.php:98` |
| `wpss_currency_symbols` | `$symbols` | `src/functions/money.php:953` |
| `wpss_currency_format` | `$format, $symbol, $currency` | `src/functions/money.php:980` |
| `wpss_currencies` | `$currencies` | `src/functions/money.php:1775` |
| `wpss_order_statuses` | `$statuses` | `src/functions/order-status.php:85` |
| `wpss_max_upload_size` | `$upload_max` | `src/functions/files.php:685` |
| `wpss_allow_late_requirements_submission` | `$allow_late` | `src/functions/requirements.php:479` |
| `wpss_wallet_manager` | `null` | `src/functions/ledger.php:879` |

### Currency System Filters (1.2.1)

As of 1.2.1, currencies are driven by a single canonical registry (code → name, symbol, decimals). Every currency surface - price formatting, the settings dropdown, manual orders, decimal handling - reads from it, so overriding one filter updates all of them consistently.

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_currency_registry` | `array<string, array{name:string, symbol:string, decimals:int}> $registry` | `src/functions/money.php:1754` |
| `wpss_currency_decimals` | `int $decimals, string $currency` | `src/functions/money.php:428` |
| `wpss_zero_decimal_currencies` | `string[] $codes` | `src/functions/money.php:879` |
| `wpss_settings_currencies` | `array $currencies` | `src/Admin/Settings.php:5076` |
| `wpss_decimal_places` | `int $places, string $currency` | `src/functions/money.php:186` |
| `wpss_currency_position` | `string $position` | `src/functions/money.php:88` |
| `wpss_price_separators` | `array{thousand:string, decimal:string} $separators` | `src/functions/money.php:143` |
| `wpss_currency_locked` | `bool $locked` | `src/functions/money.php:242` |
| `wpss_currency_owner` | `string $owner` | `src/functions/money.php:320` |

**`wpss_currency_registry`** is the preferred, single-place override - add, remove, or adjust a currency (name / symbol / decimals) and every currency surface updates. Prefer it over the older per-surface currency filters (`wpss_currency_symbols`, `wpss_currency_format`, `wpss_currencies`):

```php
// Register a custom currency and change USD's symbol
add_filter( 'wpss_currency_registry', function( $registry ) {
    $registry['XCD'] = [
        'name'     => 'East Caribbean Dollar',
        'symbol'   => 'EC$',
        'decimals' => 2,
    ];
    $registry['USD']['symbol'] = 'US$';
    return $registry;
} );
```

**`wpss_currency_decimals`** is the currency's minor-unit count, which gateways use to convert amounts (a 2 here means Stripe is sent cents). Change it only to correct the registry. To change how prices are **shown**, use **`wpss_decimal_places`**, which is display only:

```php
// Show USD prices without cents; charges are unaffected.
add_filter( 'wpss_decimal_places', function( $places, $currency ) {
    return 'USD' === $currency ? 0 : $places;
}, 10, 2 );
```

**`wpss_currency_position`** and **`wpss_price_separators`** feed `wpss_format_price()` and the browser's `wpssMoney.format()` alike. A shop route sets them, with the currency and `wpss_currency_owner`, through one call, `wpss_follow_shop_currency( $owner, $callback )`.

**`wpss_currency_locked`** is true once any order exists, which greys out the Currency field and makes Settings and the setup wizard refuse a change. Return `false` for a deliberate change; nothing is converted.

**`wpss_zero_decimal_currencies`** returns the codes rendered without minor units. It is derived from the registry (`decimals === 0`); filter it only when you need to force a currency into or out of zero-decimal formatting independently of its registry entry.

**`wpss_settings_currencies`** narrows (or extends) the currency choices offered in the admin settings dropdown - useful for restricting a store to a subset of the registry. Manual orders always use the store currency:

```php
// Only allow USD and EUR to be selected in settings
add_filter( 'wpss_settings_currencies', function( $currencies ) {
    return array_intersect_key( $currencies, array_flip( [ 'USD', 'EUR' ] ) );
} );
```

### Template Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_get_template_part` | `$template, $slug, $name` | `src/functions/templates.php:149` |
| `wpss_get_template` | `$template, $template_name, $args` | `src/functions/templates.php:186` |
| `wpss_locate_template` | `$template, $template_name, $template_path` | `src/Frontend/TemplateLoader.php:555` |
| `wpss_dashboard_section_template` | `$template_path, $section` | `src/functions/urls.php:427` |

### URL and Taxonomy Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_vendor_slug` | `$slug` (default `'provider'`) | `Plugin.php`, `functions.php` |
| `wpss_service_order_slug` | `$slug` (default `'service-order'`) | `Plugin.php`, `functions.php` |
| `wpss_checkout_slug` | `$slug` (default `'service-checkout'`) | `StandaloneAdapter.php` |
| `wpss_service_slug` | `$slug` (default `'service'`) | `src/PostTypes/ServicePostType.php:438` |
| `wpss_buyer_request_slug` | `$slug` (default `'buyer-request'`) | `src/PostTypes/BuyerRequestPostType.php:117` |
| `wpss_service_post_type_args` | `$args` | `src/PostTypes/ServicePostType.php:360` |
| `wpss_service_tag_args` | `$args` | `src/PostTypes/ServicePostType.php:422` |
| `wpss_service_category_taxonomy_args` | `$args` | `ServiceCategoryTaxonomy.php:118` |
| `wpss_service_tag_taxonomy_args` | `$args` | `ServiceTagTaxonomy.php:103` |
| `wpss_buyer_request_post_type_args` | `$args` | `src/PostTypes/BuyerRequestPostType.php:101` |

### Order, Commission, and API Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_order_status_transitions` | `$transitions, $from, $to` | `src/Services/OrderService.php:1285` |
| `wpss_commission_rate` | `$rate, $order, $vendor_id, $service_id` | `src/Services/CommissionService.php:486` |
| `wpss_proposal_order_revisions` | `$revisions, $proposal, $request` | `src/Services/BuyerRequestService.php:1184` |
| `wpss_max_order_quantity` | `$max` | `src/Checkout/CheckoutIntentService.php:303` |
| `wpss_api_controllers` | `$controllers` | `src/API/API.php:211` |
| `wpss_api_public_settings` | `$settings` | `src/API/API.php:732` |
| `wpss_batch_max_requests` | `$max` (default 25) | `src/API/API.php:1424` |
| `wpss_api_cors_origins` | `$origins` | `src/API/API.php:1497` |
| `wpss_settings_tabs` | `$tabs` | `src/Admin/Settings.php:135` |
| `wpss_blocks` | `$blocks` | `src/Blocks/BlocksManager.php:96` |
| `wpss_rate_limits` | `$limits, $action` | `src/Core/RateLimiter.php:290` |

### Miscellaneous Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_realtime_settings` | `array $settings` | `RealtimeService.php` |
| `wpss_review_window_days` | `$days` | `src/Services/ReviewService.php:584` |
| `wpss_auto_approve_reviews` | `$auto_approve` (default true) | `src/Services/ReviewService.php:481` |
| `wpss_vendor_registration_open` | `$open` (default true) | `src/API/VendorsController.php:712` |
| `wpss_auto_approve_vendors` | `$auto_approve` (default true) | `src/Services/VendorService.php:134` |
| `wpss_delivery_allowed_file_types` | `$allowed` | `src/functions/files.php:445` |
| `wpss_requirements_allowed_file_types` | `$allowed` | `src/functions/files.php:455` |
| `wpss_payout_method_registry` | `$methods` (id => label + fields; optional `render` callable( $user_id ) draws the method's card in the vendor's Payout Methods, `withdrawal` => false keeps a connect-only rail out of the withdrawal choices) | `src/Services/EarningsService.php:1618` |
| `wpss_order_needs_requirements` | `$needs, $order`: whether a paid order waits in pending_requirements (Pro answers false for a recurring renewal) | `src/functions/requirements.php:305` |
| `wpss_vendor_reserved_payouts` | `$reserved` (default 0), `$vendor_id`: money a payout rail has committed but not yet debited; counted as a withdrawal in progress | `src/Services/EarningsService.php:175` |
| `wpss_related_services_args` | `$args, $service` | `src/Frontend/SingleServiceView.php:765` |
| `wpss_cart_checkout` | `$result, $cart, $user_id, $payment_method` | `src/API/CartController.php:453` |
| `wpss_seller_levels` | `$levels` | `src/API/SellerLevelsController.php:265` |
| `wpss_rest_service_data` | `$data, $service, $request` | `src/API/ServicesController.php:1647` |
| `wpss_rest_order_data` | `$data, $order, $request` | `OrdersController.php` |
| `wpss_rest_review_data` | `$data, $review, $request` | `ReviewsController.php` |
| `wpss_rest_vendor_data` | `$data, $vendor, $request` | `VendorsController.php` |
| `wpss_can_access_dashboard_section` | `$allowed, $section, $user_id` | `src/Frontend/UnifiedDashboard.php:538` |
| `wpss_dashboard_sections` | `$sections, $user_id, $is_vendor` | `src/Frontend/UnifiedDashboard.php:669` |
| `wpss_dashboard_section_titles` | `$titles` | `src/Frontend/UnifiedDashboard.php:1041` |

**`wpss_realtime_settings`** - filter the resolved real-time/WebSocket connection settings before they are used. The `$settings` array includes: `enabled`, `app_id`, `key`, `secret`, `host`, `cluster`, `port`, `use_tls`. The `secret` field is server-only; it is never sent to the browser:

```php
add_filter( 'wpss_realtime_settings', function( $settings ) {
    // Force a specific cluster at runtime
    $settings['cluster'] = 'eu';
    return $settings;
} );
```

### Full-width Plugin Pages Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_use_fullwidth_template` | `bool $use` | `src/Frontend/TemplateLoader.php:260` (and `:332`) |
| `wpss_fullwidth_page_keys` | `string[] $page_keys` | `src/Frontend/TemplateLoader.php:306` |
| `wpss_reign_hide_left_panel` | `bool $hide, int $page_id` | `src/Frontend/TemplateLoader.php:379` |

**`wpss_use_fullwidth_template`** - return `false` to keep the active theme's normal page template (with sidebar) on the plugin's pages instead of the sidebar-free full-width layout:

```php
add_filter( 'wpss_use_fullwidth_template', '__return_false' );
```

**`wpss_fullwidth_page_keys`** - control which mapped plugin pages render full-width. Default: `['dashboard', 'cart', 'checkout', 'become_vendor', 'registration', 'login', 'vendors_page']`:

```php
// Remove the cart page from full-width treatment
add_filter( 'wpss_fullwidth_page_keys', function( $keys ) {
    return array_diff( $keys, [ 'cart' ] );
} );
```

**`wpss_reign_hide_left_panel`** - Reign only. On these pages the plugin hides Reign's Left Panel rail when the page's "Hide Left Panel Menu" setting is left at Default, so the dashboard's own navigation is the only one. A page set to show the panel still shows it. Return `false` to keep the panel on every plugin page:

```php
add_filter( 'wpss_reign_hide_left_panel', '__return_false' );
```

### SEO and Email Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_output_service_schema` | `bool $show, int $service_id` | `src/SEO/SchemaMarkup.php:56` |
| `wpss_service_schema` | `$schema, $service_id` | `src/SEO/SchemaMarkup.php:217` |
| `wpss_service_list_schema` | `$schema` | `src/SEO/SchemaMarkup.php:257` |
| `wpss_category_schema` | `$schema, $term` | `src/SEO/SchemaMarkup.php:316` |
| `wpss_person_schema` | `$schema, $user_id` | `src/SEO/SchemaMarkup.php:367` |
| `wpss_vendor_page_schema` | `$schema, $user_id` | `src/SEO/SchemaMarkup.php:414` |
| `wpss_organization_schema` | `$schema` | `src/SEO/SchemaMarkup.php:445` |
| `wpss_seo_integrations` | `array<string, SeoIntegrationInterface> $integrations` | `src/SEO/SEO.php:54` |
| `wpss_open_graph_data` | `$data, $service_id` | `src/SEO/SEO.php:376` |
| `wpss_sitemap_post_types` | `$post_types` | `src/SEO/SEO.php:438` |
| `wpss_breadcrumbs` | `$breadcrumbs, $service_id` | `src/SEO/SEO.php:512` |
| `wpss_notification_email_content` | `$content, $subject, $user_id, $data` | `src/Services/NotificationService.php:2507` |
| `wpss_vendor_welcome_email_content` | `$content, $user, $platform_name` | `src/Services/NotificationService.php:1913` |
| `wpss_admin_vendor_notification_content` | `$content, $user` | `src/Services/NotificationService.php:2068` |

## Pro Plugin Actions **[PRO]**

These hooks are fired exclusively by the Pro plugin and require an active Pro license.

### WooCommerce Integration Actions

Unlike the EDD and FluentCart adapters, the WooCommerce adapter does
not fire its own namespaced lifecycle hooks. It reuses the **core order hooks**
instead, so code written against `wpss_order_created` /
`wpss_order_status_changed` works identically whether the sale came through
WooCommerce or standalone checkout.

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_order_created` | `int $order_id, string $status` | `WCOrderProvider.php` |
| `wpss_order_status_changed` | `int $order_id, string $new_status, string $old_status` | `WCOrderProvider.php` |
| `wpss_max_order_quantity` | `int $max, int $service_id` | `WCCheckoutProvider.php` |

> Earlier documentation listed `wpss_woocommerce_adapter_init`,
> `wpss_service_synced_to_wc_product`, `wpss_after_checkout_process` and
> `wpss_service_to_wc_status_map`. **None of these are fired** -- use the core
> order hooks above. To react to product sync, hook `wpss_service_updated`.

### EDD Integration Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_edd_adapter_init` | `EDDAdapter $adapter` | `src/Integrations/EDD/EDDAdapter.php:211` |
| `wpss_edd_service_purchased` | `ServiceItem $item, int $order_id` | `src/Integrations/EDD/EDDOrderProvider.php:120` |
| `wpss_edd_services_processed` | `int $order_id, ServiceItem[] $items` | `src/Integrations/EDD/EDDOrderProvider.php:150` |
| `wpss_edd_order_record_created` | `int $record_id, ServiceItem $item, int $order_id` | `src/Integrations/EDD/EDDOrderProvider.php:497` |
| `wpss_edd_service_meta_saved` | `int $product_id` | `src/Integrations/EDD/EDDProductProvider.php:253` |
| `wpss_edd_service_checkout_processed` | `int $order_id, int $download_id, array $service_data, int $index` | `src/Integrations/EDD/EDDCheckoutProvider.php:320` |

### FluentCart Integration Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_fluentcart_adapter_init` | `FluentCartAdapter $adapter` | `src/Integrations/FluentCart/FluentCartAdapter.php:270` |
| `wpss_fluentcart_order_created` | `int $order_id, int $external_order_id, array $order_data` | `src/Integrations/FluentCart/FluentCartOrderProvider.php:116` |
| `wpss_fluentcart_order_detail` | `object $order` | `src/Integrations/FluentCart/FluentCartAccountProvider.php:361` |

> `wpss_fluentcart_product_created` was removed in 1.6.1. FluentCart is a
> payment rail, not a catalogue: the plugin no longer creates FluentCart
> products, so there is no creation event to fire. A service is linked to an
> existing FluentCart product instead.

> **SureCart integration removed in 1.6.0.** Its four namespaced hooks
> (`wpss_surecart_adapter_init`, `wpss_surecart_order_created`,
> `wpss_surecart_product_created`, `wpss_surecart_order_detail`) no longer
> exist. SureCart keeps products and prices as objects in its own cloud and
> settles through webhooks, so it cannot act as a payment rail the way
> WooCommerce, EDD and FluentCart do -- charging an arbitrary amount would mean
> creating a remote price object per order.

### Wallet Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_terawallet_recharged` | `int $transaction_id, float $amount` | `TeraWalletProvider.php:203` |
| `wpss_mycred_balance_changed` | `int $user_id, float $amount, string $reference` | `MyCredProvider.php:253` |

### Razorpay Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_razorpay_refund_processed` | `string $payment_id, array $refund` | `src/Integrations/Razorpay/RazorpayGateway.php:924` |

### Stripe Connect Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_pro_connect_payout_paid` | `string $payout_id, string $account_id, float $amount, string $currency` | `src/StripeConnect/ConnectWebhookHandler.php:254` |
| `wpss_pro_connect_payout_failed` | `string $payout_id, string $account_id, string $failure_code, string $failure_message` | `src/StripeConnect/ConnectWebhookHandler.php:295` |
| `wpss_pro_connect_transfer_created` | `string $transfer_id, string $account_id, float $amount, string $currency` | `src/StripeConnect/ConnectWebhookHandler.php:336` |

### Recurring Services Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_recurring_renewal_order_created` | `int $new_order_id, int $subscription_id, object $subscription` | `src/RecurringServices/RecurringOrderFactory.php:164` |
| `wpss_recurring_payment_failed` | `int $subscription_id, object $subscription` | `src/RecurringServices/RecurringWebhookHandler.php:192` |
| `wpss_recurring_subscription_cancelled` | `int $subscription_id, object $subscription` | `src/RecurringServices/RecurringWebhookHandler.php:230` |

### Analytics Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_analytics_init` | `AnalyticsManager $manager` | `src/Analytics/AnalyticsManager.php:103` |

### Gateway Settings Actions

| Hook | Parameters | File |
|------|-----------|------|
| `wpss_gateway_settings_{$gateway_id}` | *(none)* | `Pro.php:1057` |

## Pro Plugin Filters **[PRO]**

### EDD Filters

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_edd_cart_item_data` | `$cart_item_data, $product_id, $variation_id` | `EDDCheckoutProvider.php:56` |
| `wpss_edd_validate_add_to_cart` | `$valid, $product_id, $quantity` | `src/Integrations/EDD/EDDCheckoutProvider.php:102` |
| `wpss_edd_thankyou_redirect` | `$redirect, $order_id` | `src/Integrations/EDD/EDDCheckoutProvider.php:349` |
| `wpss_edd_can_access_vendor_dashboard` | `$can_access, $user_id` | `src/Integrations/EDD/EDDAccountProvider.php:276` |

### WooCommerce Filters

| Filter | Parameters | File |
|--------|-----------|------|

## Related Documentation

- [REST API Reference](rest-api-overview.md) - API endpoints and authentication
- [Custom Integrations](custom-integrations.md) - Building custom adapters and gateways
- [Theme Integration](theme-integration.md) - Template overrides and styling

---

## Paying for a single order (sub-orders)

Tips, milestone phases and extension quotes are **sub-orders**: a real WPSS
order of their own, created against a parent order, that the buyer pays
separately. They are the one deliberate exception to the one-rail catalog rule
- the catalog checkout belongs entirely to the active platform, but a sub-order
has no cart and cannot go through it.

### `wpss_get_pay_order_url( int $order_id ): string`

**The single source for "pay THIS order."** Every surface that links a buyer to
a payment - dashboard timeline, order view, emails, notifications - must call
it. Never build a `?pay_order=` link by hand; it is correct only on one rail.

```php
$url = wpss_get_pay_order_url( $order_id );
```

### `wpss_pay_order_url_lookup` and `wpss_ensure_pay_order` (filters)

```php
apply_filters( 'wpss_pay_order_url_lookup', string $url, int $order_id, ?object $order ); // read
apply_filters( 'wpss_ensure_pay_order', string $url, int $order_id );                     // write
```

A cart-based rail replaces the URL entirely. Pro's WooCommerce implementation
(`WCPayOrderResolver`) creates - or reuses - a real WooCommerce order for the
sub-order in `wpss_ensure_pay_order` and returns its native order-pay URL, so
the link works from an email days later with no cart session. Its
`wpss_pay_order_url_lookup` rebuilds that URL from the id and key stored on
the WPSS row, so lists and pages never load or create a WooCommerce order.

### Supported rails

See [Pay-order support by rail](#pay-order-support-by-rail) above -- the one
table, kept beside the filters it describes.

A platform that has not implemented `wpss_ensure_pay_order` gets no Pay button
at all (`wpss_can_pay_single_order()` is false) - so implement the filters for
any new platform the way `WCPayOrderResolver` does. Do **not** solve it by
re-enabling WPSS gateways alongside the platform's own, which would break the
one-rail contract.

### Why `wpss_get_checkout_base_url()` is not the answer

It returns the **active rail's** checkout - WooCommerce's under Woo. Sending a
buyer there for a sub-order lands them on an empty cart, because a sub-order was
never added to one. That is the trap the filter above exists to avoid, and the
reason browser Pay never reaches `StandaloneCheckoutProvider::render_pay_order_checkout()`
on a cart rail.

## Mobile Session and Selling Limits (1.6.0)

### Token lifetime

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_app_token_lifetime` | `array{idle:int, absolute:int} $lifetime` | `functions/security.php` |
| `wpss_token_recovery_routes` | `array<int,string> $routes` | `API/AppTokenGuard.php` |

App tokens expire 30 days after last use or 90 days after issue, whichever comes
first. Returning `0` for either key disables that limit; disabling both restores
the pre-1.6.0 behaviour of tokens that never expire, which is what that release
was filed to end.

```php
// A 7-day idle window for a high-security marketplace.
add_filter( 'wpss_app_token_lifetime', function ( array $lifetime ): array {
    $lifetime['idle'] = 7 * DAY_IN_SECONDS;
    return $lifetime;
} );
```

`wpss_token_recovery_routes` lists the routes reachable with an **expired** token
in the Authorization header - by default `/auth/login`, `/auth/register` and
`/auth/forgot-password`.

Do not add a route that reads the current user. WordPress 401s the whole request
on a failed application password, so without this carve-out an app that attaches
its stored token to every request could never reach the login route to replace
it. These three take their credentials from the request body and grant nothing
on their own, which is what makes them safe to open.

### Sign-in lockout (removed in 1.9.3)

| Filter | Parameters | File |
|--------|-----------|------|

The plugin no longer locks accounts after wrong passwords, so this filter does
nothing. It stays as a deprecated no-op: a site that still hooks it gets a
deprecation notice under `WP_DEBUG`. Remove the `add_filter` call.

### Selling limits

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_member_bypasses_limits` | `bool $bypasses, int $user_id` | `functions/vendors.php` |
| `wpss_vendor_can_create_service` | `bool $can_create, int $vendor_id` | two gates, see below |

Administrators bypass vendor selling limits by default, so a site owner seeding
demo content or building services for a client does not meet their own paywall.

```php
// Meter administrators too.
add_filter( 'wpss_member_bypasses_limits', '__return_false' );
```

**`wpss_vendor_can_create_service` has TWO gates on it**, and this catches
people out: this plugin enforces a per-profile maximum at priority 10, and Pro's
plan enforcer runs at priority 20. If you are testing whether a member may
create a service, run the **filter** - calling either class directly can return
`true` while the filter answers `false`.

## Presence and Messaging (1.6.0)

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_skip_message_email_when_online` | `bool $skip, int $recipient_id, bool $enabled` | `functions/notifications.php` |
| `wpss_presence_window` | `int $seconds` | `functions/notifications.php` |
| `wpss_messages_per_page` | `int $per_page` | `templates/dashboard/sections/messages.php` |

The presence behaviour is on by default. Site owners switch it off under **Settings > Emails > Message Email Delivery > Skip when they are already here**; the filters above adjust it in code.

## Gallery and Layout (1.6.0)

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_video_thumbnail_cache_ttl` | `int $ttl, string $video_url` | `functions/services.php` |
| `wpss_gallery_image_size` | `string $size, int $service_id` | `partials/service-gallery.php` |
| `wpss_gallery_video_first` | `bool $video_first, int $service_id` | `partials/service-gallery.php` |
| `wpss_sticky_top_offset` | `int $offset` | `Frontend/Frontend.php` |

A video thumb uses the embed provider's own poster frame, fetched through oEmbed
and cached for a week. That call is an HTTP request to the provider, so if you
shorten the TTL, shorten it deliberately - an uncached lookup puts a third-party
round trip in front of every visitor.

Use `wpss_sticky_top_offset` when a theme has its own sticky header that the
plugin's measurement cannot see.

Every sticky surface pins at the CSS variable `--wpss-sticky-top`: the services
and buyer-request filter columns, the single service order box, the order
sidebar and the dashboard menu. The plugin measures the admin bar plus any fixed
or sticky theme header (Reign, BuddyX and most other themes) and writes the total
to `body`, plus the filter's value. A theme stylesheet can also set
`--wpss-sticky-top` on `body` directly; the measurement treats that value as a
floor and never pins higher than it.

## Categories (1.6.0)

| Filter | Parameters | File |
|--------|-----------|------|
| `wpss_category_terms_limit` | `int $limit` | `functions/services.php` |

Category choosers cap at 200 terms. The helper `wpss_group_category_terms()`
turns a flat term list into parents each carrying their children, and is what
every single-dropdown chooser in the plugin uses - reuse it rather than grouping
by hand, or the two will drift as they did before 1.6.0.

Orphans - a child whose parent is missing because `hide_empty` dropped it - are
promoted to top level rather than discarded, so a category with services in it
always stays reachable.
