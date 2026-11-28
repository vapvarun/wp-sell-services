<?php
/**
 * A Razorpay order.paid webhook builds the order when the browser never confirmed.
 *
 * Run: wp eval-file tests/pro/test-razorpay-webhook-settles-new-checkout.php
 *
 * The webhook settled only when the notes named an existing order, so a buyer
 * who closed the tab after paying was charged and got no order (Basecamp
 * 10554246915). It now settles a new checkout through settle_from_metadata(),
 * the same path verify uses. Makes its own buyer, seller and service; the
 * orders it creates are deleted at the end. Razorpay's API is stubbed.
 *
 * @package WPSellServices
 */

if ( ! defined( 'WPSS_PRO_VERSION' ) ) {
	echo "SKIP  Pro is not active\n";
	return;
}

use WPSellServicesPro\Integrations\Razorpay\RazorpayGateway;

require_once dirname( __DIR__ ) . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;

require_once dirname( __DIR__ ) . '/Factories/UserFactory.php';
require_once dirname( __DIR__ ) . '/Factories/ServiceFactory.php';
$suffix     = wp_generate_password( 6, false, false );
$buyer      = \WPSellServices\Tests\Factories\UserFactory::customer( array( 'user_login' => 'wpss_rzp_buyer_' . $suffix, 'user_email' => 'wpss_rzp_buyer_' . $suffix . '@example.test' ) );
$seller     = \WPSellServices\Tests\Factories\UserFactory::vendor( array( 'user_login' => 'wpss_rzp_seller_' . $suffix, 'user_email' => 'wpss_rzp_seller_' . $suffix . '@example.test' ) );
$made_svc   = \WPSellServices\Tests\Factories\ServiceFactory::single_plan( array( 'vendor_id' => $seller->ID ) );
$service_id = is_object( $made_svc ) ? (int) $made_svc->id : 0;
register_shutdown_function( array( \WPSellServices\Tests\Factories\ServiceFactory::class, 'cleanup' ) );

if ( $service_id && 'publish' !== get_post_status( $service_id ) ) {
	wp_set_current_user( 1 );
	( new \WPSellServices\Services\ModerationService() )->approve( $service_id );
	wp_set_current_user( 0 );
	clean_post_cache( $service_id );
}

if ( ! $service_id || 'publish' !== get_post_status( $service_id ) ) {
	echo "FAIL  could not create a published fixture service\n";
	\WPSellServices\Tests\Factories\ServiceFactory::cleanup();
	\WPSellServices\Tests\Factories\UserFactory::cleanup();
	exit( 1 );
}

add_filter( 'pre_wp_mail', '__return_true' );

$package  = (array) ( get_post_meta( $service_id, '_wpss_packages', true )[0] ?? array() );
$line     = \WPSellServices\Checkout\CheckoutIntentService::price_service_line( $service_id, (int) ( $package['id'] ?? 0 ), 1, array() );
$charged  = (float) $line['total'];
$currency = wpss_get_currency();
$GLOBALS['wpss_rzp_cur'] = $currency;
$table    = $wpdb->prefix . 'wpss_orders';
$base     = 'pay_test_rzp_' . wp_generate_password( 10, false );
$made     = array();

// order.paid as Razorpay sends it: the order's notes are what create_payment() stored.
$event = static function ( string $pay_id, float $amount, array $notes = array() ) use ( $buyer, $package, $service_id, $currency ) {
	return array(
		'event'   => 'order.paid',
		'payload' => array(
			'payment' => array( 'entity' => array( 'id' => $pay_id, 'amount' => (int) round( $amount * 100 ), 'currency' => $currency ) ),
			'order'   => array(
				'entity' => array(
					'id'          => 'order_' . $pay_id,
					'amount_paid' => (int) round( $amount * 100 ),
					'currency'    => $currency,
					'notes'       => $notes + array(
						'service_id'  => $service_id,
						'package_id'  => (int) ( $package['id'] ?? 0 ),
						'quantity'    => 1,
						'customer_id' => $buyer->ID,
						'site_url'    => wpss_payment_site_mark(),
						'platform'    => 'wp-sell-services',
					),
				),
			),
		),
	);
};

$refund_calls = 0;
$stub         = static function ( $pre, $args, $url ) use ( &$refund_calls ) {
	if ( false === strpos( (string) $url, 'api.razorpay.com' ) ) {
		return $pre;
	}
	$refund_calls += false !== strpos( (string) $url, '/refund' ) ? 1 : 0;

	return array(
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'body'     => wp_json_encode( array( 'id' => 'rfnd_stub', 'status' => 'processed', 'amount' => 100, 'currency' => $GLOBALS['wpss_rzp_cur'] ) ),
		'headers'  => array(),
		'cookies'  => array(),
	);
};
add_filter( 'pre_http_request', $stub, 10, 3 );

$orders_for = static function ( string $id ) use ( $wpdb, $table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return $wpdb->get_results( $wpdb->prepare( "SELECT id, customer_id, total, payment_status FROM {$table} WHERE transaction_id = %s", $id ) );
};

try {
	$gateway = new RazorpayGateway();

	$first = $gateway->handle_webhook( $event( $base, $charged ) );
	$rows  = $orders_for( $base );
	$made  = array_merge( $made, wp_list_pluck( $rows, 'id' ) );
	$check( 'order.paid with no order yet creates the order', 1 === count( $rows ) && ! empty( $first['success'] ) );
	$check( '  for the member who paid', isset( $rows[0] ) && (int) $rows[0]->customer_id === (int) $buyer->ID );
	$check( '  at the price charged, and paid', isset( $rows[0] ) && wpss_amounts_match( (float) $rows[0]->total, $charged, $currency ) && 'paid' === $rows[0]->payment_status );

	$again = $gateway->handle_webhook( $event( $base, $charged ) );
	$check( 'a second delivery adds no order', 1 === count( $orders_for( $base ) ) && ! empty( $again['success'] ) && empty( $again['retry'] ) );

	$short = $gateway->handle_webhook( $event( $base . '_short', $charged - 5 ) );
	$made  = array_merge( $made, wp_list_pluck( $orders_for( $base . '_short' ), 'id' ) );
	$check( 'a payment that does not match the price creates no order', 0 === count( $orders_for( $base . '_short' ) ) );
	$check( '  and is given back once, not retried', 1 === $refund_calls && empty( $short['retry'] ) );

	$refund_calls = 0;
	$other        = $gateway->handle_webhook( $event( $base . '_other', $charged, array( 'site_url' => 'https://another-store.example' ) ) );
	$check( 'another site\'s payment on the account is left alone', 0 === count( $orders_for( $base . '_other' ) ) && 0 === $refund_calls && ! empty( $other['success'] ) );
} finally {
	remove_filter( 'pre_http_request', $stub, 10 );
	foreach ( $made as $id ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, array( 'id' => (int) $id ) );
	}
	\WPSellServices\Tests\Factories\ServiceFactory::cleanup();
	\WPSellServices\Tests\Factories\UserFactory::cleanup();
}

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
exit( $fails ? 1 : 0 );
