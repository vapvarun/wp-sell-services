<?php
/**
 * Payments: the active adapter, order provider and gateway/checkout configuration.
 *
 * Split out of src/functions.php, which had grown to 6,187 lines and 148
 * global functions in a single file. This is a positional move only - no
 * function was renamed, resignatured or changed, so every call site is
 * untouched. src/functions.php now just requires these files.
 *
 * @package WPSellServices
 * @since   1.5.1
 */

defined( 'ABSPATH' ) || exit;

/**
 * Get active e-commerce adapter.
 *
 * @return \WPSellServices\Integrations\Contracts\EcommerceAdapterInterface|null
 */
function wpss_get_active_adapter(): ?\WPSellServices\Integrations\Contracts\EcommerceAdapterInterface {
	return wpss()->get_integration_manager()->get_active_adapter();
}

/**
 * Whether NEW payments are taken through the plugin's own gateways.
 *
 * ONE rule, decided in one place: our gateways take payment only on the
 * standalone rail. The cart integrations are optional - a site turns one on
 * when it wants that plugin to take the money. The moment it does, WooCommerce
 * (or EDD, FluentCart, SureCart) processes ALL new payment and ours stop
 * offering a second way to pay.
 *
 * Not filterable, on purpose. Giving a buyer the choice between "pay with
 * WooCommerce" and "pay with our Stripe" on one site is confusing for them and
 * leaves the two systems disagreeing about whether the order was paid: our
 * gateway would charge on our keys with no order in the store, so no store
 * receipt, refund or report would ever know about it.
 *
 * This governs STARTING a payment, not history. Switching rails never rewrites
 * past orders: an order paid through our Stripe keeps its reference and its
 * webhooks keep being handled, and an order that went through Woo keeps its WC
 * order link, whichever rail the site later runs. Only the next order is
 * affected by the switch.
 *
 * Sub-order payments (tips, milestones, extensions) do not consult this: they
 * resolve through the pay-order seam (wpss_get_pay_order_url() to read,
 * wpss_ensure_pay_order() to pay), which hands off to whichever rail is active.
 *
 * @since 1.4.0
 *
 * @return bool True when new payments are taken through our own gateways.
 */
function wpss_uses_standalone_payments(): bool {
	$adapter = wpss_get_ecommerce_adapter();

	return ! $adapter || 'standalone' === $adapter->get_id();
}

/**
 * This site's mark on the payments it starts at a gateway.
 *
 * A gateway account is often shared: a live site, its staging copy, a second
 * store. The gateway sends every event on the account to each of them, so a
 * payment has to say which site made it before a webhook may act on it
 * (Basecamp 10375174172). The stored home option, not home_url(): a
 * multilingual plugin filters the latter per request and a webhook carries no
 * language.
 *
 * @since 1.8.0
 *
 * @return string
 */
function wpss_payment_site_mark(): string {
	return (string) get_option( 'home' );
}

/**
 * Whether a site address written on a payment is this site's.
 *
 * Scheme, case, a leading www and a trailing slash are ignored, and so is a
 * language folder this site serves (WPML or Polylang, /fr): payments started on 1.6.0-1.7.2 were stamped
 * with home_url(), which a multilingual plugin filters per request
 * (Basecamp 10415810962). Any other path stays significant, because another
 * install on the same host sharing the gateway account is not this site.
 * An empty address is not ours. Sites whose address differs in some other way
 * (domain mapping, a CDN host) can answer through the filter.
 *
 * @since 1.8.0
 *
 * @param string $site_url Address read back from the gateway.
 * @return bool
 */
function wpss_is_own_payment_site( string $site_url ): bool {
	// Only the language folders this site really serves (WPML, Polylang) are ignored. A generic
	// two-letter folder could be another install on the same host sharing the gateway account.
	$languages = array_filter(
		array_map(
			'strtolower',
			array_merge(
				array_keys( (array) apply_filters( 'wpml_active_languages', null ) ),
				function_exists( 'pll_languages_list' ) ? (array) pll_languages_list() : array()
			)
		)
	);

	$bare = static function ( string $url ) use ( $languages ): string {
		$url = untrailingslashit( strtolower( (string) preg_replace( '#^https?://(www\.)?#i', '', trim( $url ) ) ) );

		foreach ( $languages as $code ) {
			if ( preg_match( '#^([^/]+)/' . preg_quote( (string) $code, '#' ) . '$#', $url, $m ) ) {
				return $m[1];
			}
		}

		return $url;
	};

	$own = '' !== $bare( $site_url ) && $bare( $site_url ) === $bare( wpss_payment_site_mark() );

	/**
	 * Filters whether a payment's site address is this site's.
	 *
	 * @since 1.9.0
	 *
	 * @param bool   $own      Whether the address matched.
	 * @param string $site_url Address read back from the gateway.
	 */
	return (bool) apply_filters( 'wpss_is_own_payment_site', $own, $site_url );
}

/**
 * The same mark, short enough for a gateway field with a tight limit.
 *
 * PayPal's custom_id holds 127 characters and already carries the order's
 * details as JSON, so the address itself does not fit.
 *
 * @since 1.8.0
 *
 * @return string Ten hex characters.
 */
function wpss_payment_site_hash(): string {
	return substr( md5( untrailingslashit( strtolower( (string) preg_replace( '#^https?://#i', '', trim( wpss_payment_site_mark() ) ) ) ) ), 0, 10 );
}

/**
 * Whether the active rail can take a payment for ONE existing order.
 *
 * Tips, milestones, extensions and accepted proposals all need this. Standalone
 * pays them on its own checkout; a store rail has to implement the pay-order
 * seam - `wpss_ensure_pay_order` to create its store order on click and,
 * optionally, `wpss_pay_order_url_lookup` to hand back a URL it already knows
 * (WooCommerce and FluentCart do both in Pro). A rail that does neither has
 * nowhere to send the buyer, so every Pay button and link checks here before
 * rendering instead of pointing at a page the rail ignores.
 *
 * Asked as "has anyone implemented the seam?" rather than by naming rails, so
 * an integration turns the capability on by implementing it.
 *
 * @since 1.7.1
 *
 * @return bool
 */
function wpss_can_pay_single_order(): bool {
	return wpss_uses_standalone_payments()
		|| has_filter( 'wpss_ensure_pay_order' )
		|| has_filter( 'wpss_pay_order_url_lookup' );
}

/**
 * Default checkout reassurance badges.
 *
 * ONE definition, used by the settings screen (as placeholders) and by the
 * checkout (as fallbacks), so what an owner sees while editing is exactly what
 * a buyer gets when a row is left blank.
 *
 * Every default is a statement of fact the plugin can back up. Nothing here
 * promises a refund, a guarantee or an outcome - the checkout used to say
 * "On-time Delivery / Or your money back", which no code in this plugin
 * honours and no owner agreed to. An owner who genuinely offers that can type
 * it in; we will not say it on their behalf.
 *
 * `delivery` and `revisions` carry no default sub-text because theirs comes
 * from the package being bought - see wpss_get_checkout_badges().
 *
 * @since 1.4.0
 *
 * @return array<string, array<string, string>> Keyed by badge id.
 */
function wpss_get_checkout_badge_defaults(): array {
	return array(
		'delivery'      => array(
			'label' => __( 'Delivery time', 'wp-sell-services' ),
			'title' => __( 'Delivery time', 'wp-sell-services' ),
			'note'  => '',
		),
		'communication' => array(
			'label' => __( 'Communication', 'wp-sell-services' ),
			'title' => __( 'Direct communication', 'wp-sell-services' ),
			'note'  => __( 'Message your vendor on the order', 'wp-sell-services' ),
		),
		'revisions'     => array(
			'label' => __( 'Revisions', 'wp-sell-services' ),
			'title' => __( 'Revisions', 'wp-sell-services' ),
			'note'  => '',
		),
	);
}

/**
 * Build the checkout reassurance badges for a purchase.
 *
 * Owner text wins; where they have left a row blank we fall back to the real
 * numbers on the package being bought, so the badge can never contradict the
 * order it sits next to.
 *
 * @since 1.4.0
 *
 * @param array<string, mixed> $package Package being purchased.
 * @return array<int, array<string, string>> Renderable badges.
 */
function wpss_get_checkout_badges( array $package ): array {
	if ( ! wpss_get_option( 'general', 'checkout_badges_enabled' ) ) {
		return array();
	}

	$owner    = wpss_get_option( 'general', 'checkout_badges' );
	$owner    = is_array( $owner ) ? $owner : array();
	$defaults = wpss_get_checkout_badge_defaults();

	$days      = isset( $package['delivery_days'] ) ? (int) $package['delivery_days'] : 0;
	$revisions = isset( $package['revisions'] ) ? (int) $package['revisions'] : null;

	// Facts about THIS purchase, used when the owner has not written their own.
	$fallback_notes = array(
		'delivery'  => $days > 0
			/* translators: %d: number of days. */
			? sprintf( _n( '%d day from requirements', '%d days from requirements', $days, 'wp-sell-services' ), $days )
			: '',
		// No revisions (a digital product, or a package without them) is not a reassurance.
		'revisions' => null === $revisions || 0 === $revisions
			? ''
			: ( -1 === $revisions
				? __( 'Unlimited revisions included', 'wp-sell-services' )
				/* translators: %d: number of revisions. */
				: sprintf( _n( '%d revision included', '%d revisions included', $revisions, 'wp-sell-services' ), $revisions ) ),
	);

	// Lucide icon names; the checkout renders them as icons, not emoji.
	$icons = array(
		'delivery'      => 'timer',
		'communication' => 'message-circle',
		'revisions'     => 'circle-check',
	);

	$badges = array();

	foreach ( $defaults as $key => $default ) {
		$title = trim( (string) ( $owner[ $key ]['title'] ?? '' ) );
		$note  = trim( (string) ( $owner[ $key ]['note'] ?? '' ) );

		$title = '' !== $title ? $title : $default['title'];
		$note  = '' !== $note ? $note : ( $fallback_notes[ $key ] ?? $default['note'] );

		// Nothing true to say about this one for this package - say nothing.
		if ( '' === $note ) {
			continue;
		}

		$badges[] = array(
			'icon'  => $icons[ $key ] ?? '',
			'title' => $title,
			'note'  => $note,
		);
	}

	/**
	 * Filter the checkout reassurance badges.
	 *
	 * @since 1.4.0
	 *
	 * @param array $badges  Each entry: icon (Lucide name, or text), title, note.
	 * @param array $package Package being purchased.
	 */
	return (array) apply_filters( 'wpss_checkout_badges', $badges, $package );
}

/**
 * Whether the plugin is running payments in demo mode.
 *
 * A fresh install is meant to work end to end from the first minute. Until
 * this existed it could not: Stripe and PayPal ship without credentials and
 * the Test gateway was hidden behind WP_DEBUG, which is off on every
 * production site - so a new owner set up a marketplace, walked a buyer to
 * checkout and hit an empty gateway list, with nothing on screen to say a
 * step was missing.
 *
 * Demo mode fills that gap and then gets out of the way. It is ON only while
 * ALL of these hold:
 *
 *   - this site takes payment through our own gateways (standalone rail)
 *   - no real gateway has been configured yet
 *   - the owner has not turned it off
 *
 * So it disables itself the moment real credentials are saved. And once the
 * store has been live (wpss_store_is_live()) it latches off for good: an owner
 * who turns Stripe off to rotate keys must not get a free "pay" button at
 * checkout. The owner can still turn it back on by deleting the option.
 *
 * @since 1.4.0
 * @since 1.9.4 Latches off once the store is live (Basecamp 10551463173).
 *
 * @return bool
 */
function wpss_demo_payments_enabled(): bool {
	if ( ! wpss_uses_standalone_payments() ) {
		return false;
	}

	// An explicit opt-out always wins, so an owner can run a live standalone
	// store with no gateway yet configured without a demo checkout appearing.
	if ( 'no' === get_option( 'wpss_demo_payments', '' ) ) {
		return false;
	}

	// 'live' (not the owner's 'no') so a later release can tell the automatic latch from the owner's choice.
	if ( 'live' === get_option( 'wpss_demo_payments', '' ) ) {
		return false;
	}

	if ( wpss_store_is_live() ) {
		update_option( 'wpss_demo_payments', 'live' );
		return false;
	}

	return ! wpss_has_live_gateway();
}

/**
 * Whether this store has taken, or can take, real money.
 *
 * A gateway other than Test and Offline is enabled with its keys, or an order
 * exists that was not made with the Test gateway. Offline alone is not enough:
 * it is on from activation, so it says nothing about a store being live.
 *
 * @since 1.9.4
 *
 * @return bool
 */
function wpss_store_is_live(): bool {
	foreach ( wpss()->get_payment_gateways() as $id => $gateway ) {
		if ( 'test' !== $id && ! wpss_gateway_supports( $gateway, 'manual_confirmation' ) && $gateway->is_enabled() ) {
			return true;
		}
	}

	return wpss_store_has_real_order();
}

/**
 * Whether an order exists that was paid some other way than the Test gateway and is not sample data.
 *
 * @since 2.1.0
 *
 * @return bool
 */
function wpss_store_has_real_order(): bool {
	global $wpdb;

	// An order with no payment method yet (demo-seeded or an unpaid checkout) proves nothing: only one paid some other way than Test does.
	// Sample orders do not count, whatever method they carry. Sample data made before 2.0.0 recorded 'standalone', so a
	// site updated with sample orders looked live, latched demo payments off and checkout offered nothing (Basecamp
	// 10560538394). A sample order is marked on the order itself: our sample data pays with a demo_txn_ transaction id
	// (since 1.2.0) and the Wbcom Demo Installer with demo-<id>. No gateway issues ids like these, so an order a real
	// gateway took always counts.
	// shortcut: unindexed on payment_method, but LIMIT 1 stops at the first real order and the answer latches; index it if demo stores grow huge.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return (bool) $wpdb->get_var(
		"SELECT 1 FROM {$wpdb->prefix}wpss_orders
		WHERE payment_method <> 'test' AND " . wpss_not_sample_order_sql() . '
		LIMIT 1'
	);
}

/**
 * SQL predicate that is true for an order that is not sample data, by its transaction id.
 *
 * @since 2.1.0
 *
 * @return string Predicate to AND into a WHERE clause on wpss_orders.
 */
function wpss_not_sample_order_sql(): string {
	return "( transaction_id IS NULL OR ( transaction_id NOT LIKE 'demo\\_txn\\_%' AND transaction_id NOT LIKE 'demo-%' ) )";
}

/**
 * Whether sample orders exist that 2.0.0 counted as real money (any method but 'test').
 *
 * These are the rows that made 2.0.0 latch demo payments off; the 2.1.0 upgrade repair runs only where they exist.
 *
 * @since 2.1.0
 *
 * @return bool
 */
function wpss_has_legacy_demo_orders(): bool {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return (bool) $wpdb->get_var(
		"SELECT 1 FROM {$wpdb->prefix}wpss_orders
		WHERE payment_method <> 'test' AND NOT " . wpss_not_sample_order_sql() . '
		LIMIT 1'
	);
}

/**
 * Whether any real payment gateway is configured and usable.
 *
 * "Configured" means enabled AND carrying the credentials it needs - an
 * enabled gateway with empty keys cannot take money, so it does not count.
 *
 * @since 1.4.0
 *
 * @return bool
 */
function wpss_has_live_gateway(): bool {
	$gateways = wpss()->get_payment_gateways();

	foreach ( $gateways as $id => $gateway ) {
		if ( 'test' === $id ) {
			continue;
		}

		// Activation turns Offline on, which is not an owner's choice: it counts once they saved its settings (only that
		// writes a description) or it took a real order. Saved, it must count, or a bank transfer store would
		// offer buyers a free test payment.
		if ( 'offline' === $id && ! isset( get_option( 'wpss_offline_settings', array() )['description'] ) && ! wpss_store_has_real_order() ) {
			continue;
		}

		// is_enabled() is the interface method, and Stripe/PayPal implement it
		// as "enabled AND has the keys it needs" - which is exactly the
		// question here. An enabled gateway with blank credentials cannot take
		// money, so it must not count as live.
		if ( $gateway instanceof \WPSellServices\Integrations\Contracts\PaymentGatewayInterface && $gateway->is_enabled() ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether the missing-Terms-page notice is due.
 *
 * The Offline gateway is on from activation, so "a live gateway exists" is true
 * on a brand-new site with nothing to warn about. The notice waits until money
 * can really move: wpss_store_is_live() (a gateway with keys, or a first real order).
 *
 * @since 1.9.3
 *
 * @return bool
 */
function wpss_terms_notice_due(): bool {
	return wpss_has_live_gateway() && wpss_store_is_live();
}

/**
 * Get the active e-commerce adapter or a specific adapter by ID.
 *
 * @since 1.1.0
 *
 * @param string|null $adapter_id Specific adapter ID or null for active adapter.
 * @return \WPSellServices\Integrations\Contracts\EcommerceAdapterInterface|null Adapter instance or null.
 */
function wpss_get_ecommerce_adapter( ?string $adapter_id = null ): ?\WPSellServices\Integrations\Contracts\EcommerceAdapterInterface {
	$integration_mgr = wpss()->get_integration_manager();

	if ( ! $integration_mgr ) {
		return null;
	}

	// Return specific adapter if ID provided.
	if ( null !== $adapter_id ) {
		return $integration_mgr->get_adapter( $adapter_id );
	}

	// Return active adapter.
	return $integration_mgr->get_active_adapter();
}

/**
 * The one marketplace order provider, whichever rail takes the payment.
 *
 * @since 1.2.0
 *
 * @return \WPSellServices\Integrations\Standalone\StandaloneOrderProvider The marketplace order provider.
 */
function wpss_get_order_provider(): \WPSellServices\Integrations\Standalone\StandaloneOrderProvider {
	// ONE order authority, always.
	//
	// Orders live in wpss_orders and belong to the marketplace. A third-party
	// plugin (WooCommerce, EDD, FluentCart, SureCart) is a payment PROCESSOR: it
	// collects the money and reports a status back. It never owns the order.
	//
	// This used to hand back `$adapter->get_order_provider()`, so the object
	// changed with whichever adapter happened to be active. Two consequences,
	// both real:
	// 1. Only StandaloneOrderProvider implements create_order() /
	// create_orders_from_cart() / mark_as_paid(). On a licensed site with
	// WooCommerce active this resolved to WCOrderProvider, which implements
	// none of them - so a late Stripe/PayPal webhook for a legacy order hit
	// "Call to undefined method WCOrderProvider::mark_as_paid()". Gateways
	// stay registered on every rail BY DESIGN (see Plugin.php) precisely so
	// those webhooks keep working, so this was reachable from an
	// unauthenticated request.
	// 2. Each adapter's provider filtered reads to its own `platform`, so a
	// buyer saw only the orders taken by today's rail.
	//
	// One provider removes both. `platform` still records the processor per order.
	return new \WPSellServices\Integrations\Standalone\StandaloneOrderProvider();
}

/**
 * Check if WooCommerce integration is enabled.
 *
 * Returns true if WooCommerce is the active e-commerce adapter (requires Pro).
 *
 * @since 1.1.0
 *
 * @return bool True if WooCommerce integration is active.
 */
function wpss_is_woocommerce_enabled(): bool {
	$adapter = wpss_get_active_adapter();
	if ( ! $adapter ) {
		return false;
	}

	return 'woocommerce' === $adapter->get_id();
}

/**
 * Record the payment method a buyer chose on an order that is not yet settled.
 *
 * Most gateways write `payment_method` as a side effect of `mark_as_paid()`,
 * because they settle in the same request. Out-of-band rails do not: with
 * offline payment the money arrives later and only an admin confirmation
 * credits the seller, so the order has to remember which rail it is waiting on
 * while it sits in `pending_payment`.
 *
 * Nothing here writes money. `payment_status`, `paid_at`, the ledger and the
 * order status are all left alone - settlement stays the single responsibility
 * of `mark_as_paid()`.
 *
 * The UPDATE is guarded rather than unconditional so it can never overwrite a
 * settlement that landed in between - a buyer double-tapping Pay while an admin
 * approves, or a webhook arriving first, simply matches no row. Re-running
 * against an order already on the same method reports success.
 *
 * @since 1.6.0
 *
 * @param int    $order_id Order ID.
 * @param string $method   Gateway ID (e.g. 'offline', 'test').
 * @return bool True when the order carries $method afterwards.
 */
function wpss_record_pending_payment_method( int $order_id, string $method ): bool {
	global $wpdb;

	if ( $order_id <= 0 || '' === $method ) {
		return false;
	}

	$table = $wpdb->prefix . 'wpss_orders';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$updated = $wpdb->query(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name built from $wpdb->prefix, not input.
			"UPDATE {$table}
			 SET payment_method = %s
			 WHERE id = %d
			   AND status = %s
			   AND ( payment_method IS NULL OR payment_method = '' OR payment_method = %s )",
			$method,
			$order_id,
			\WPSellServices\Models\ServiceOrder::STATUS_PENDING_PAYMENT,
			$method
		)
	);

	if ( $updated ) {
		return true;
	}

	// No row changed: either it already read $method (a re-submit, which is
	// fine) or the guard refused because the order has moved on.
	$order = wpss_get_order( $order_id );

	return $order && $method === (string) ( $order->payment_method ?? '' );
}

/**
 * Whether the current page can take a payment: the mapped checkout page, the
 * /service-checkout/ route, or a service page (its order modal).
 *
 * The one rule for loading a gateway's script. PayPal and Razorpay tested
 * "! is_page() && ! checkout", which is true on every page, so PayPal's SDK
 * loaded site-wide (Basecamp 10372723578).
 *
 * @since 1.8.0
 *
 * @return bool
 */
function wpss_is_payment_page(): bool {
	$checkout_page_id = wpss_get_page_id( 'checkout' );

	return ( $checkout_page_id && is_page( $checkout_page_id ) )
		|| (bool) get_query_var( 'wpss_checkout' )
		|| is_singular( 'wpss_service' );
}

/**
 * Verify the nonce on a gateway's checkout AJAX call.
 *
 * Accepts the gateway's own nonce, or the checkout nonce. The account-at-checkout
 * step signs a new buyer in and hands back a fresh checkout nonce; the gateway
 * nonce printed on the page belonged to the logged-out visitor and no longer
 * verifies, so guests could not pay (Basecamp 10341174356, 10375174373). One
 * rule for every gateway: Stripe, PayPal, Razorpay.
 *
 * @since 1.8.0
 *
 * @param array<int,string> $actions The gateway's own nonce actions.
 * @return bool
 */
function wpss_verify_gateway_nonce( array $actions ): bool {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- this IS the nonce check.
	$posted   = sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ?? '' ) );
	$checkout = sanitize_text_field( wp_unslash( $_REQUEST['wpss_checkout_nonce'] ?? '' ) );
	// phpcs:enable

	foreach ( array_merge( $actions, array( 'wpss_checkout' ) ) as $action ) {
		if ( wp_verify_nonce( $posted, $action ) ) {
			return true;
		}
	}

	return (bool) wp_verify_nonce( $checkout, 'wpss_checkout' );
}

/**
 * Refuse an AJAX action on a gateway the owner has switched off.
 *
 * A gateway's init() registers its hooks unconditionally, and deliberately so:
 * an order paid through Stripe last month must still be refundable after the
 * owner disables Stripe, and a webhook for it must still land. Refunds and
 * callbacks therefore stay registered for the life of the install.
 *
 * Starting NEW money is the opposite case, and it was not gated anywhere. Every
 * gateway already asks is_enabled() before enqueuing its scripts - so the
 * visible half was guarded and the reachable half was not, and a logged-in
 * caller could invoke create-payment on a gateway with no credentials at all.
 *
 * One helper rather than eight copies of the same three lines: this is the
 * boundary that decides whether a gateway can take money, and it should read
 * identically in all of them.
 *
 * Also refused while WooCommerce, EDD or FluentCart takes payment (@since 1.9.4).
 *
 * Start legs only (create intent, create order). Never call it on a leg that
 * finishes a payment the buyer already made (confirm, verify, capture, return):
 * a gateway switched off mid-payment would leave a charge with no order.
 *
 * @since 1.7.0
 *
 * @param \WPSellServices\Integrations\Contracts\PaymentGatewayInterface $gateway Gateway exposing is_enabled() and get_name().
 * @return void Sends a JSON error and exits when the gateway is off.
 */
function wpss_gateway_require_enabled( \WPSellServices\Integrations\Contracts\PaymentGatewayInterface $gateway ): void {
	// A shop plugin taking payment owns new payments too, so our gateways start none there.
	if ( wpss_uses_standalone_payments() && $gateway->is_enabled() ) {
		return;
	}

	wpss_log(
		sprintf( 'Refused to start a payment on "%s": it is disabled or a shop plugin takes payment.', $gateway->get_name() ),
		'warning'
	);

	wp_send_json_error(
		array(
			'code'    => 'wpss_gateway_disabled',
			'message' => __( 'This payment method is not available. Choose another at checkout.', 'wp-sell-services' ),
		),
		403
	);
}

/**
 * The Stripe API version every request pins.
 *
 * ONE place. This was a private constant repeated in four classes across both
 * plugins - StripeGateway, Pro's StripeClient, StripeCheckoutSession and
 * StripeRecurringBilling - all carrying the same literal, which is the shape
 * that lets two of them drift a release apart without anyone noticing.
 *
 * Pinning is deliberate: an unpinned request follows the Stripe account's own
 * default, so the payload shape could change under a live site the day the
 * owner clicks Upgrade in their dashboard. Pinning means WE choose when the
 * contract moves.
 *
 * Note the version string carries the release name ("2026-08-26.dahlia").
 * Stripe rejects the bare date with `Invalid Stripe API version` - verified
 * against the live test API, not assumed.
 *
 * @since 1.7.1
 *
 * @return string Stripe API version string.
 */
function wpss_stripe_api_version(): string {
	/**
	 * Filter the Stripe API version used for every request.
	 *
	 * Override only with a version you have tested the whole payment path
	 * against; the response shape is part of the contract this plugin reads.
	 *
	 * @since 1.7.1
	 *
	 * @param string $version Stripe API version string.
	 */
	return (string) apply_filters( 'wpss_stripe_api_version', '2026-08-26.dahlia' );
}

/**
 * The checkout button's words for a gateway.
 *
 * "Pay $X" is right when the gateway takes the money now. It is wrong for a
 * pay-later method - an offline order charges nothing at checkout, and a
 * buyer told "Pay $280.00" expects a charge that never comes (Basecamp
 * 10336467932). A gateway supplies its own label with
 * get_checkout_button_label(); the Offline gateway says "Place order".
 *
 * @since 1.8.0
 *
 * @param \WPSellServices\Integrations\Contracts\PaymentGatewayInterface $gateway  Payment gateway.
 * @param float                                                          $total    Payable total.
 * @param string                                                         $currency Currency code.
 * @return string
 */
function wpss_checkout_button_label( \WPSellServices\Integrations\Contracts\PaymentGatewayInterface $gateway, float $total, string $currency ): string {
	$label = $gateway instanceof \WPSellServices\Integrations\Gateways\AbstractPaymentGateway
		? $gateway->get_checkout_button_label( $total, $currency )
		/* translators: %s: formatted total */
		: sprintf( __( 'Pay %s', 'wp-sell-services' ), wp_strip_all_tags( wpss_format_price( $total, $currency ) ) );

	/**
	 * Filter the checkout button label for a gateway.
	 *
	 * @since 1.8.0
	 *
	 * @param string $label    Button label.
	 * @param string $gateway  Gateway id.
	 * @param float  $total    Payable total.
	 * @param string $currency Currency code.
	 */
	return (string) apply_filters( 'wpss_gateway_checkout_button_label', $label, $gateway->get_id(), $total, $currency );
}

/**
 * Offline payments the owner still has to confirm: orders whose buyer chose the offline
 * gateway and that wait in pending_payment for Mark as paid (Basecamp 10550842399).
 *
 * One count for the Dashboard's Action items card and the Orders menu bubble. COUNT(*) on
 * idx_status, then a filter on the few pending rows.
 *
 * @since 1.9.4
 *
 * @return int
 */
function wpss_count_payments_to_confirm(): int {
	global $wpdb;

	$manual = wpss_manual_payment_sql();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $manual is built from esc_sql()'d gateway ids.
	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}wpss_orders WHERE status = %s AND {$manual}",
			\WPSellServices\Models\ServiceOrder::STATUS_PENDING_PAYMENT
		)
	);
}

/**
 * Whether a gateway has a feature (AbstractPaymentGateway::supports()). A gateway written against
 * the bare interface has none.
 *
 * @since 2.0.0
 *
 * @param \WPSellServices\Integrations\Contracts\PaymentGatewayInterface $gateway Gateway.
 * @param string                                                         $feature Feature name.
 * @return bool
 */
function wpss_gateway_supports( \WPSellServices\Integrations\Contracts\PaymentGatewayInterface $gateway, string $feature ): bool {
	return $gateway instanceof \WPSellServices\Integrations\Gateways\AbstractPaymentGateway && $gateway->supports( $feature );
}

/**
 * Ids of the registered gateways whose money arrives outside the site (supports manual_confirmation).
 *
 * @since 2.0.0
 *
 * @return string[]
 */
function wpss_manual_gateway_ids(): array {
	return array_keys( array_filter( wpss()->get_payment_gateways(), static fn( $g ) => wpss_gateway_supports( $g, 'manual_confirmation' ) ) );
}

/**
 * Payment methods the admin can record on a manual order (Sell Services > Manual Order).
 *
 * @since 2.0.0
 *
 * @return array<string, string> Slug => label.
 */
function wpss_manual_order_payment_methods(): array {
	/**
	 * Filter the payment methods a manual order can record. Each counts as manual: Mark as paid,
	 * the to-confirm queue, and never swept as abandoned.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, string> $methods Slug => label.
	 */
	return (array) apply_filters(
		'wpss_manual_order_payment_methods',
		array(
			'manual'        => __( 'Manual', 'wp-sell-services' ),
			'bank_transfer' => __( 'Bank transfer', 'wp-sell-services' ),
			'cash'          => __( 'Cash', 'wp-sell-services' ),
			'other'         => __( 'Other', 'wp-sell-services' ),
		)
	);
}

/**
 * Every payment method confirmed by hand: registered gateways that support manual_confirmation,
 * plus the manual-order methods. An unknown slug is NOT manual: a gateway whose plugin is off
 * (Razorpay with Pro deactivated, Test with demo payments off) still took or takes money itself.
 *
 * @since 2.0.0
 *
 * @return string[]
 */
function wpss_manual_payment_methods(): array {
	return array_values( array_unique( array_merge( wpss_manual_gateway_ids(), array_map( 'strval', array_keys( wpss_manual_order_payment_methods() ) ) ) ) );
}

/**
 * Whether an order's payment method is confirmed by hand (wpss_manual_payment_methods()).
 *
 * @since 2.0.0
 *
 * @param string $method Order payment_method.
 * @return bool
 */
function wpss_is_manual_payment_method( string $method ): bool {
	return '' !== $method && in_array( $method, wpss_manual_payment_methods(), true );
}

/**
 * SQL condition: the order's payment method is manual. Negate it with NOT ( ... ) for "no method
 * yet, or one that confirms itself".
 *
 * @since 2.0.0
 *
 * @param string $column Column holding the method.
 * @return string
 */
function wpss_manual_payment_sql( string $column = 'payment_method' ): string {
	return "( {$column} IS NOT NULL AND {$column} IN ('" . implode( "','", array_map( 'esc_sql', wpss_manual_payment_methods() ) ) . "') )";
}

/**
 * The payment methods a new checkout offers, in the owner's order: enabled, able to take the
 * currency, sorted by wpss_general['payment_methods']. The first is the default.
 *
 * The one list for the checkout form, the cart checkout, GET /payments/methods and setup health,
 * so the web and the app always agree. A method that is off still serves its existing orders
 * (refunds, webhooks, receipts); it is only left out here.
 *
 * @since 2.0.0
 *
 * @param string $currency Currency the checkout charges; the store currency when empty.
 * @return array<string, \WPSellServices\Integrations\Contracts\PaymentGatewayInterface>
 */
function wpss_get_checkout_gateways( string $currency = '' ): array {
	$currency = '' !== $currency ? $currency : wpss_get_currency();
	$gateways = array_filter(
		wpss_sort_payment_methods( wpss()->get_payment_gateways() ),
		static fn( $g ) => $g->is_enabled() && $g->supports_currency( $currency )
	);

	/**
	 * Filter the payment methods a new checkout offers.
	 *
	 * @since 2.0.0
	 *
	 * @param array  $gateways Gateways keyed by id, in display order.
	 * @param string $currency Currency of the checkout.
	 */
	return (array) apply_filters( 'wpss_checkout_gateways', $gateways, $currency );
}

/**
 * Put gateways in the owner's order (wpss_general['payment_methods']). A method the owner has
 * not placed keeps its registration order after the placed ones. Shared by the checkout and the
 * Payment methods table, so the two always agree.
 *
 * @since 2.0.0
 *
 * @param array<string, mixed> $gateways Gateways keyed by id.
 * @return array<string, mixed>
 */
function wpss_sort_payment_methods( array $gateways ): array {
	$rank = array_flip( array_map( 'strval', array_values( (array) ( get_option( 'wpss_general', array() )['payment_methods'] ?? array() ) ) ) );
	$keys = array_keys( $gateways );
	$pos  = array_flip( $keys );

	usort( $keys, static fn( $a, $b ) => ( $rank[ $a ] ?? PHP_INT_MAX ) <=> ( $rank[ $b ] ?? PHP_INT_MAX ) ?: $pos[ $a ] <=> $pos[ $b ] );

	return array_combine( $keys, array_map( static fn( $k ) => $gateways[ $k ], $keys ) ) ?: array();
}

/**
 * Every registered payment method as the owner's Payment methods table shows it, in the owner's
 * order: on/off as saved, and a status saying whether buyers can use it.
 *
 * Read by the Settings table and GET /payments/settings, so the screen and the app show the same.
 *
 * @since 2.0.0
 *
 * @return array<int, array{id: string, name: string, enabled: bool, status: string, status_label: string, option_group: string}>
 */
function wpss_payment_method_rows(): array {
	$currency = wpss_get_currency();
	$labels   = array(
		'off'            => __( 'Off', 'wp-sell-services' ),
		'needs_setup'    => __( 'Needs setup', 'wp-sell-services' ),
		'keys_refused'   => __( 'Keys refused', 'wp-sell-services' ),
		'keys_unchecked' => __( 'Keys not checked, save again', 'wp-sell-services' ),
		/* translators: %s: currency code */
		'currency'       => sprintf( __( 'Does not take %s', 'wp-sell-services' ), $currency ),
		'test'           => __( 'Test mode', 'wp-sell-services' ),
		'live'           => __( 'Ready', 'wp-sell-services' ),
	);
	$rows     = array();

	foreach ( wpss_sort_payment_methods( wpss()->get_payment_gateways() ) as $id => $gateway ) {
		$card = $gateway->get_settings_card();
		if ( ! $card ) {
			continue;
		}

		// The saved switch, not is_enabled(): Stripe and PayPal also need their keys to count as on.
		$saved  = (array) get_option( $card['option_group'], array() );
		$on     = ! empty( $saved['enabled'] );
		$keys   = (string) ( $saved[ 'verified_' . ( empty( $card['test_mode'] ) ? 'live' : 'test' ) ] ?? '' ); // Flag written by the gateway's key check.
		$status = match ( true ) {
			! $on                                      => 'off',
			'0' === $keys                              => 'keys_refused',
			'unchecked' === $keys                      => 'keys_unchecked',
			! $gateway->is_enabled()                   => 'needs_setup',
			! $gateway->supports_currency( $currency ) => 'currency',
			! empty( $card['test_mode'] )              => 'test',
			default                                    => 'live',
		};

		$rows[] = array(
			'id'           => (string) $id,
			'name'         => (string) $card['title'],
			'enabled'      => $on,
			'status'       => $status,
			'status_label' => $labels[ $status ],
			'option_group' => (string) $card['option_group'],
		);
	}

	return $rows;
}

/**
 * Save the owner's payment method order and on/off switches.
 *
 * The switch is merged into the gateway's own option: its sanitizer rebuilds the whole array, so a
 * write carrying only 'enabled' would wipe the keys. Unknown ids are refused before anything is saved.
 *
 * @since 2.0.0
 *
 * @param string[]            $order   Gateway ids, first = default. Empty leaves the order as it is.
 * @param array<string, bool> $enabled Gateway id => on.
 * @return true|\WP_Error
 */
function wpss_save_payment_methods( array $order, array $enabled = array() ) {
	$gateways = wpss()->get_payment_gateways();
	$order    = array_values( array_unique( array_map( static fn( $id ) => sanitize_key( (string) $id ), $order ) ) );
	$unknown  = array_diff( array_merge( $order, array_map( 'strval', array_keys( $enabled ) ) ), array_map( 'strval', array_keys( $gateways ) ) );

	if ( $unknown ) {
		/* translators: %s: comma-separated gateway ids */
		return new \WP_Error( 'wpss_unknown_payment_method', sprintf( __( 'Unknown payment method: %s.', 'wp-sell-services' ), implode( ', ', $unknown ) ), array( 'status' => 400 ) );
	}

	if ( $order ) {
		$general                    = (array) get_option( 'wpss_general', array() );
		$general['payment_methods'] = $order;
		update_option( 'wpss_general', $general );
	}

	foreach ( $enabled as $id => $on ) {
		$card = $gateways[ $id ]->get_settings_card();
		if ( ! $card ) {
			continue;
		}

		$stored            = (array) get_option( $card['option_group'], array() );
		$stored['enabled'] = $on ? '1' : '';
		if ( 'offline' === $id ) {
			$stored += array( 'description' => '' ); // The owner's choice now, not the activation default (wpss_has_live_gateway()).
		}
		update_option( $card['option_group'], $stored );
	}

	return true;
}

/**
 * The Stripe connected account an order's charge was split to, or '' when it was not.
 *
 * With a Stripe Connect split the vendor's share reaches their Stripe account at charge time. Pro writes the
 * destination to connect_transfer_id from the PaymentIntent; the ServiceOrder model does not carry that column, so
 * this reads the raw row. SELECT * also works on a site that never ran Pro. The one reader for the wallet offset
 * and the vendor wording (Basecamp 10615768108).
 *
 * @since 2.1.0
 *
 * @param int $order_id Order ID.
 * @return string Connected account id, or ''.
 */
function wpss_order_connect_destination( int $order_id ): string {
	global $wpdb;

	if ( $order_id <= 0 ) {
		return '';
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpss_orders WHERE id = %d", $order_id ) );

	return (string) ( $row->connect_transfer_id ?? '' );
}
