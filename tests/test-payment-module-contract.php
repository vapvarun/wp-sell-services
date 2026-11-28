<?php
/**
 * Payment-module contract: every registered gateway meets the same rules (Basecamp 10551488242).
 *
 * Callers ask a gateway what it can do (supports()), never its name. A gateway that is off is
 * hidden from new checkouts and still serves its existing orders. Checked here, per gateway:
 * the registry key is its id; the checkout list (form, cart, app) is enabled + takes the currency
 * + in the owner's order; a confirm leg on an off gateway is served only when it asks the provider;
 * manual methods (Offline, or a slug no gateway registers) are never swept as abandoned, take Mark
 * as paid and refuse a gateway slug; every rail writes orders through the shared path.
 *
 * Run: wp eval-file tests/test-payment-module-contract.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

use WPSellServices\Integrations\Gateways\AbstractPaymentGateway;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;
$orders   = $wpdb->prefix . 'wpss_orders';
$made     = array();

// The registry depends on the site: Test registers only under WP_DEBUG or demo payments, and the
// Free gateways only on our own checkout route. Run against a known registry, put back at the end.
$registry  = new ReflectionProperty( wpss(), 'payment_gateways' );
$real      = $registry->getValue( wpss() );
$free      = array(
	'stripe'  => \WPSellServices\Integrations\Stripe\StripeGateway::class,
	'paypal'  => \WPSellServices\Integrations\PayPal\PayPalGateway::class,
	'offline' => \WPSellServices\Integrations\Gateways\OfflineGateway::class,
	'test'    => \WPSellServices\Integrations\Gateways\TestGateway::class,
);
$gateways = $real;
// The sample third-party gateway (docs/examples), installed as a plugin or not: the template new gateways follow.
if ( ! class_exists( \WPSSSampleBankTransfer\Gateway::class ) ) {
	require_once WPSS_PLUGIN_DIR . 'docs/examples/wpss-sample-bank-transfer/class-gateway.php';
}
$free['sample_bank_transfer'] = \WPSSSampleBankTransfer\Gateway::class;
foreach ( $free as $id => $class ) {
	$gateways[ $id ] = $gateways[ $id ] ?? new $class();
}
// Test and Stripe with a switch the test controls, whatever WP_DEBUG, demo payments or saved keys say.
$gateways['test']   = new class() extends \WPSellServices\Integrations\Gateways\TestGateway {
	/** @var bool */
	public $on = false;
	public function is_enabled(): bool {
		return $this->on;
	}
};
$gateways['stripe'] = new class() extends \WPSellServices\Integrations\Stripe\StripeGateway {
	/** @var bool */
	public $on = false;
	public function is_enabled(): bool {
		return $this->on;
	}
};
$registry->setValue( wpss(), $gateways );

// 1. Registry: every gateway on the base, keyed by its own id; a mis-keyed entry is refused.
foreach ( $gateways as $key => $gateway ) {
	$check( "{$key}: on the base class, keyed by its own get_id()", $gateway instanceof AbstractPaymentGateway && $gateway->get_id() === $key );
}
$wrong = new class() extends \WPSellServices\Integrations\Gateways\OfflineGateway {};
add_filter( 'doing_it_wrong_trigger_error', '__return_false' );
$kept = wpss_validate_registry( array( 'bank' => $wrong ), \WPSellServices\Integrations\Contracts\PaymentGatewayInterface::class, 'wpss_payment_gateways' );
remove_filter( 'doing_it_wrong_trigger_error', '__return_false' );
$check( 'a gateway registered under another id is refused', array() === $kept );

// 2. Features are declared, not inferred from names.
$expect = array(
	'offline'  => array( 'manual_confirmation' ),
	'stripe'   => array( 'redirect_return', 'verified_confirmation' ),
	'paypal'   => array( 'verified_confirmation' ),
	'razorpay' => array( 'verified_confirmation' ),
	'test'     => array(),
	'sample_bank_transfer' => array( 'manual_confirmation' ),
);
foreach ( $expect as $id => $features ) {
	if ( ! isset( $gateways[ $id ] ) ) {
		echo "SKIP  {$id} is not registered here\n";
		continue;
	}
	$have = array_values( array_filter( array( 'manual_confirmation', 'redirect_return', 'verified_confirmation' ), static fn( $f ) => wpss_gateway_supports( $gateways[ $id ], $f ) ) );
	$check( "{$id} supports exactly " . ( $features ? implode( ', ', $features ) : 'nothing' ), $features === $have, implode( ',', $have ) );
}

// 3. Manual methods: Offline and unregistered slugs; never a gateway that takes money itself.
$check( 'offline and bank_transfer are manual, stripe / test / none are not', wpss_is_manual_payment_method( 'offline' ) && wpss_is_manual_payment_method( 'bank_transfer' ) && ! wpss_is_manual_payment_method( 'stripe' ) && ! wpss_is_manual_payment_method( 'test' ) && ! wpss_is_manual_payment_method( '' ) );

// A gateway whose plugin is off (Razorpay with Pro deactivated, Test with demo payments off) is not manual.
$registry->setValue( wpss(), array_diff_key( $gateways, array( 'razorpay' => 1, 'test' => 1 ) ) );
$check( 'with Razorpay and Test unregistered, neither becomes manual', ! wpss_is_manual_payment_method( 'razorpay' ) && ! wpss_is_manual_payment_method( 'test' ) && false === strpos( wpss_manual_payment_sql(), "'razorpay'" ) );
$check( 'an unknown slug (flutterwave) is not manual either', ! wpss_is_manual_payment_method( 'flutterwave' ) );
$registry->setValue( wpss(), $gateways );

// 4. Checkout list: enabled + takes the currency, owner's order first, the same list for web and app.
$on = static fn() => array( 'enabled' => '1' );
add_filter( 'pre_option_wpss_offline_settings', $on );
$gateways['test']->on = true;
$general = (array) get_option( 'wpss_general', array() );
add_filter( 'pre_option_wpss_general', static fn() => array_merge( $general, array( 'payment_methods' => array( 'test', 'offline' ) ) ) );
$list = array_keys( wpss_get_checkout_gateways( 'USD' ) );
$check( 'the owner\'s order wins: test before offline', array_slice( $list, 0, 2 ) === array( 'test', 'offline' ), implode( ',', $list ) );
$check( 'every listed method is on and takes the currency', array() === array_filter( $list, static fn( $id ) => ! $gateways[ $id ]->is_enabled() || ! $gateways[ $id ]->supports_currency( 'USD' ) ) );
$check( 'a method that cannot take the currency is left out', ! in_array( 'paypal', array_keys( wpss_get_checkout_gateways( 'INR' ) ), true ) );
$check( 'Stripe takes ZAR and KWD now, not IRR', $gateways['stripe']->supports_currency( 'ZAR' ) && $gateways['stripe']->supports_currency( 'kwd' ) && ! $gateways['stripe']->supports_currency( 'IRR' ) );
wp_set_current_user( 1 );
$rest = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/payments/methods' ) );
$check( 'GET /payments/methods returns the same list', ! $rest->is_error() && array_column( (array) ( $rest->get_data()['methods'] ?? array() ), 'id' ) === array_keys( wpss_get_checkout_gateways() ), wp_json_encode( $rest->get_data() ) );

// 5. A confirm leg on an off gateway: served only when it asks the provider.
$gateways['test']->on = false;
$get = new ReflectionMethod( \WPSellServices\API\PaymentController::class, 'get_gateway' );
$pc  = new \WPSellServices\API\PaymentController();
$check( 'Test switched off cannot confirm (it settles on the caller\'s word)', ! $gateways['test']->is_enabled() && null === $get->invoke( $pc, 'test', false ) );
$check( 'Stripe switched off still finishes a taken payment', ! $gateways['stripe']->is_enabled() && null !== $get->invoke( $pc, 'stripe', false ) );
$check( 'Stripe switched off cannot start one', null === $get->invoke( $pc, 'stripe', true ) );

// 6. Return from a provider page: generic, by capability.
$ret = new ReflectionMethod( \WPSellServices\Integrations\Standalone\StandaloneCheckoutProvider::class, 'render_payment_return' );
$out = (string) $ret->invoke( new \WPSellServices\Integrations\Standalone\StandaloneCheckoutProvider(), 'test', array() );
$check( 'a gateway without redirect_return gets the "we are confirming" notice', str_contains( $out, 'wpss-notice--info' ) );

// 7. Abandoned sweeps leave manual sub-orders alone, close the rest.
$row = static function ( ?string $method ) use ( $wpdb, $orders, &$made ): int {
	$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$orders,
		array(
			'order_number'   => 'QA-PMC-' . wp_generate_password( 6, false ),
			'customer_id'    => 1,
			'vendor_id'      => 1,
			'service_id'     => 0,
			'platform'       => \WPSellServices\Models\ServiceOrder::SUB_ORDER_TYPE_TIP,
			'status'         => 'pending_payment',
			'payment_method' => $method,
			'total'          => 5,
			'currency'       => 'USD',
			'created_at'     => gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ),
		)
	);
	$made[] = (int) $wpdb->insert_id;
	return (int) $wpdb->insert_id;
};
$bank  = $row( 'bank_transfer' );
$off   = $row( 'offline' );
$card  = $row( 'stripe' );
$none  = $row( null );
( new \WPSellServices\Services\TippingService() )->cleanup_abandoned_tips();
$st = static fn( int $id ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$orders} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$check( 'sweep keeps the offline and bank_transfer tips waiting', 'pending_payment' === $st( $off ) && 'pending_payment' === $st( $bank ), $st( $off ) . '/' . $st( $bank ) );
$check( 'sweep closes the unpaid card and no-method tips', 'pending_payment' !== $st( $card ) && 'pending_payment' !== $st( $none ), $st( $card ) . '/' . $st( $none ) );
$check( 'the to-confirm count includes the bank_transfer order', wpss_count_payments_to_confirm() >= 2 );

// 8. Mark as paid: any manual method, refuses a gateway slug, keeps the order's own method.
$manual = new \WPSellServices\Services\ManualPaymentService();
$refuse = $manual->settle( $bank, 'qa-ref', 'stripe' );
$check( 'Mark as paid refuses a gateway that records its own charges', is_wp_error( $refuse ) && 'wpss_method_is_a_gateway' === $refuse->get_error_code() );
$check( 'an unpaid bank_transfer tip is a Mark as paid door', $manual->is_unpaid_sub_order( wpss_get_order( $bank ) ) );
$manual->settle( $bank, 'qa-ref' );
$paid = wpss_get_order( $bank );
$ext = $row( null );
$res = $manual->settle( $ext, 'FLW-1', 'flutterwave' );
$check( 'Mark as paid (REST door) still records a provider slug the plugin does not run', ! is_wp_error( $res ) && 'flutterwave' === ( wpss_get_order( $ext )->payment_method ?? '' ), is_wp_error( $res ) ? $res->get_error_message() : (string) ( wpss_get_order( $ext )->payment_method ?? '' ) );
$check( 'settled as bank_transfer, not rewritten to offline', 'paid' === ( $paid->payment_status ?? '' ) && 'bank_transfer' === ( $paid->payment_method ?? '' ), ( $paid->payment_status ?? '' ) . '/' . ( $paid->payment_method ?? '' ) );

// 9. One writer: no rail builds or prices its own order rows.
$src = static fn( string $f ) => (string) file_get_contents( WPSS_PLUGIN_DIR . $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$check( 'Offline checkout writes through open_pending_order()', str_contains( $src( 'src/Integrations/Gateways/OfflineGateway.php' ), '$this->open_pending_order(' ) && ! str_contains( $src( 'src/Integrations/Gateways/OfflineGateway.php' ), 'price_service_line(' ) );
$check( 'Test settles through resolve + settle, never mark_as_paid or create_order', str_contains( $src( 'src/Integrations/Gateways/TestGateway.php' ), '$checkout->settle(' ) && ! preg_match( '/mark_as_paid\(|create_order\(/', $src( 'src/Integrations/Gateways/TestGateway.php' ) ) );
$check( 'Mark as paid lives on the order screen, not a gateway', str_contains( $src( 'src/Admin/OrderScreen.php' ), 'wp_ajax_wpss_admin_mark_order_paid' ) && ! str_contains( $src( 'src/Integrations/Gateways/OfflineGateway.php' ), 'wpss_admin_mark_order_paid' ) );

// 10. Every registered gateway, ours or a third party's, meets the same contract.
$known = array( 'manual_confirmation', 'redirect_return', 'verified_confirmation' );
// No provider is called: every request answers 500 with a non-JSON body, and a gateway must fail cleanly.
$offline_http = static fn() => array( 'headers' => array(), 'body' => 'Bad gateway', 'response' => array( 'code' => 500, 'message' => 'Bad gateway' ), 'cookies' => array() );
add_filter( 'pre_http_request', $offline_http );
foreach ( $gateways as $id => $gateway ) {
	$card   = $gateway->get_settings_card();
	$refund = $gateway->process_refund( 'qa-contract-ref', 1.0, 'contract' );
	$hook   = $gateway->handle_webhook( array() );
	// No card is allowed (Test without WP_DEBUG); a card must name its own option group.
	$check( "{$id}: no settings card, or one with its own option group", null === $card || ( is_array( $card ) && '' !== (string) ( $card['option_group'] ?? '' ) && '' !== (string) ( $card['title'] ?? '' ) ) );
	$check( "{$id}: declares only known features", array() === array_diff( (array) ( new ReflectionProperty( $gateway, 'supports' ) )->getValue( $gateway ), $known ) );
	$check( "{$id}: a refund answers with success, and a manual one says so", is_array( $refund ) && array_key_exists( 'success', $refund ) && ( ! wpss_gateway_supports( $gateway, 'manual_confirmation' ) || ! empty( $refund['manual'] ) ), wp_json_encode( $refund ) );
	$check( "{$id}: a webhook answers with success", is_array( $hook ) && array_key_exists( 'success', $hook ) );
	$check( "{$id}: manual exactly when it declares manual_confirmation", wpss_is_manual_payment_method( $id ) === wpss_gateway_supports( $gateway, 'manual_confirmation' ) );
	if ( ! wpss_gateway_supports( $gateway, 'manual_confirmation' ) && 'test' !== $id ) {
		$check( "{$id}: a provider that fails is a failed refund, not a success", empty( $refund['success'] ), wp_json_encode( $refund ) );
	}
}
remove_filter( 'pre_http_request', $offline_http );

// 11. The sample pay-later gateway, end to end through its own checkout handler.
$sample  = $gateways['sample_bank_transfer'];
if ( false === has_action( 'wpss_order_view_details', array( $sample, 'show_account_details' ) ) ) {
	$sample->init(); // Not installed as a plugin here: hook it as its plugin file would.
}
$opt     = \WPSSSampleBankTransfer\Gateway::OPTION;
$was_opt = get_option( $opt, null );
delete_option( $opt ); // Start from a fresh install's state, whatever this site saved.
$check( 'sample: off by default, so no checkout offers it', ! isset( wpss_get_checkout_gateways( 'USD' )['sample_bank_transfer'] ) );
( new \WPSSSampleBankTransfer\Gateway() )->register_settings(); // admin_init has not run under eval-file.
update_option( $opt, array( 'account' => "Acme Bank\nIBAN QA00 1234" ) );
$saved = wpss_save_payment_methods( array(), array( 'sample_bank_transfer' => true ) );
$rows  = array_column( wpss_payment_method_rows(), 'status', 'id' );
$check( 'sample: the Payment methods switch turns it on and keeps the account', true === $saved && 'live' === ( $rows['sample_bank_transfer'] ?? '' ) && str_contains( (string) ( get_option( $opt )['account'] ?? '' ), 'IBAN' ), wp_json_encode( $rows ) );
$check( 'sample: now offered at checkout, with "Place order"', isset( wpss_get_checkout_gateways( 'USD' )['sample_bank_transfer'] ) && 'Place order' === wpss_checkout_button_label( $sample, 10.0, 'USD' ) );

$buyer   = wpss_test_fixture_user( 'buyer' ); // A seeded buyer by role, never a fixed id: earlier suites shift ids.
$service = get_posts( array( 'post_type' => 'wpss_service', 'post_status' => 'publish', 'author__not_in' => array( $buyer ), 'numberposts' => 20, 'fields' => 'ids' ) );
$service = current( array_filter( $service, static fn( $sid ) => '' === wpss_service_unavailable_reason( (int) $sid ) && 'fixed' === wpss_get_service_type( (int) $sid ) ) );
$line    = $service ? \WPSellServices\Checkout\CheckoutIntentService::price_service_line( (int) $service, 0, 1, array() ) : null;
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', static fn() => static function () {
	throw new RuntimeException( 'done' );
} );
$place = static function ( array $post ) use ( $sample ): array {
	$_POST = $_REQUEST = array_merge( array( 'nonce' => wp_create_nonce( 'wpss_checkout' ) ), $post ); // phpcs:ignore
	ob_start();
	try {
		$sample->ajax_place_order();
	} catch ( RuntimeException $e ) {
		unset( $e );
	}
	return (array) json_decode( (string) ob_get_clean(), true );
};
wp_set_current_user( $buyer );
$was_cart = get_user_meta( $buyer, '_wpss_cart', true );

if ( ! $buyer || ! $service || is_wp_error( $line ) ) {
	echo "SKIP  sample checkout: no seeded buyer, or no published fixed-price service a member can buy\n";
} else {
	$res   = $place( array( 'service_id' => $service, 'package_id' => (int) $line['package_id'] ) );
	$order = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$orders} WHERE customer_id = %d AND payment_method = %s ORDER BY id DESC LIMIT 1", $buyer, 'sample_bank_transfer' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$made[] = (int) ( $order->id ?? 0 );
	$check( 'sample: checkout opens a pending order on the method, priced by Free', ! empty( $res['success'] ) && $order && 'pending_payment' === $order->status && abs( (float) $order->total - (float) $line['subtotal'] ) < 0.01, wp_json_encode( $res ) );
	$check( 'sample: the buyer is sent to the order', $order && ! empty( $res['data']['redirect_url'] ) );
	ob_start();
	do_action( 'wpss_order_view_details', wpss_get_order( (int) $order->id ) );
	$page = (string) ob_get_clean();
	$check( 'sample: the order page shows the account and the waiting notice', str_contains( $page, 'IBAN QA00 1234' ) && str_contains( $page, 'wpss-offline-awaiting' ) );
	$check( 'sample: the order waits for the owner, and counts as to confirm', wpss_order_awaits_payment_confirmation( $order ) && wpss_count_payments_to_confirm() >= 1 );
	// The owner's Payment Actions box names the order's own method (Basecamp 10553802439).
	ob_start();
	( new \WPSellServices\Admin\OrderScreen() )->render_admin_order_actions( wpss_get_order( (int) $order->id ), 'pending_payment' );
	$box = (string) ob_get_clean();
	$check( 'sample: the admin box says "Bank transfer - Awaiting confirmation", not Offline', str_contains( $box, 'Bank transfer - Awaiting confirmation' ) && ! str_contains( $box, 'Offline' ), wp_strip_all_tags( substr( $box, 0, 400 ) ) );

	// An existing order (a tip) paid through /checkout/pay/{id}/ goes on the method too, and the sweep leaves it.
	$tip = $row( null );
	$wpdb->update( $orders, array( 'customer_id' => $buyer ), array( 'id' => $tip ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	$res = $place( array( 'pay_order' => $tip ) );
	( new \WPSellServices\Services\TippingService() )->cleanup_abandoned_tips();
	$check( 'sample: a tip paid on it waits, the abandoned sweep leaves it', ! empty( $res['success'] ) && 'sample_bank_transfer' === ( wpss_get_order( $tip )->payment_method ?? '' ) && 'pending_payment' === $st( $tip ), wp_json_encode( $res ) );

	// The cart: one order per line through the shared writer, cart emptied.
	update_user_meta( $buyer, '_wpss_cart', array() );
	\WPSellServices\Checkout\ServiceCart::add( $buyer, (int) $service, $line );
	$before = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$orders}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$res    = $place( array( 'is_multi_checkout' => 1 ) );
	$cart   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$orders} WHERE id > %d AND customer_id = %d AND payment_method = %s", $before, $buyer, 'sample_bank_transfer' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$made   = array_merge( $made, array_map( 'intval', $cart ) );
	$check( 'sample: the cart checkout opens one order per line and empties the cart', ! empty( $res['success'] ) && 1 === count( $cart ) && empty( get_user_meta( $buyer, '_wpss_cart', true ) ), wp_json_encode( $res ) );

	// Switched off: existing orders stay payable by Mark as paid, new checkouts are refused.
	wpss_save_payment_methods( array(), array( 'sample_bank_transfer' => false ) );
	$check( 'sample: switched off, a new checkout through it is refused', empty( $place( array( 'service_id' => $service, 'package_id' => (int) $line['package_id'] ) )['success'] ) );
	wp_set_current_user( 1 );
	$settled = $manual->settle( (int) $order->id, 'BANK-REF-1' );
	$paid    = wpss_get_order( (int) $order->id );
	$check( 'sample: Mark as paid settles it and keeps the method', ! is_wp_error( $settled ) && 'paid' === ( $paid->payment_status ?? '' ) && 'sample_bank_transfer' === ( $paid->payment_method ?? '' ), is_wp_error( $settled ) ? $settled->get_error_message() : '' );
}
remove_all_filters( 'wp_doing_ajax' );
remove_all_filters( 'wp_die_ajax_handler' );
null === $was_opt ? delete_option( $opt ) : update_option( $opt, $was_opt );
$was_cart ? update_user_meta( $buyer, '_wpss_cart', $was_cart ) : delete_user_meta( $buyer, '_wpss_cart' );
wp_set_current_user( 1 );

// Cleanup.
$registry->setValue( wpss(), $real );
foreach ( $made as $id ) {
	$wpdb->delete( $orders, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	$wpdb->delete( $wpdb->prefix . 'wpss_wallet_transactions', array( 'reference_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	$wpdb->delete( $wpdb->prefix . 'wpss_conversations', array( 'order_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
}

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
