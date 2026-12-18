<?php
/**
 * REST dashboard counts use the plugin's status groups (Basecamp 10615695376).
 *
 * GET /wpss/v1/dashboard counted active orders from its own lists (buyer: pending, accepted,
 * in_progress, delivered; vendor: in_progress only), so a pending_approval, revision or late order
 * was not active. GET /vendors/{id}/stats did the same. Both now read the Active group the web
 * dashboards read, through OrderRepository.
 *
 * Seeds one order per Active status plus one awaiting payment, inside a transaction rolled back at the end.
 *
 * Run: wp eval-file tests/test-rest-dashboard-counts-use-status-groups.php
 *
 * @package WPSellServices
 */

use WPSellServices\Database\Repositories\OrderRepository;

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;
$orders = $wpdb->prefix . 'wpss_orders';
$active = wpss_resolve_order_status_group( 'active' );

$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
try {
	$buyer  = wp_insert_user( array( 'user_login' => 'qa_rdc_b_' . wp_generate_password( 5, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	$vendor = wp_insert_user( array( 'user_login' => 'qa_rdc_v_' . wp_generate_password( 5, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	// A vendor for this run only; the profile row is not what is under test.
	$as_vendor = static fn( $is, $uid ) => (int) $uid === (int) $vendor ? true : $is;
	add_filter( 'wpss_is_vendor', $as_vendor, 10, 2 );

	foreach ( array_merge( $active, array( 'pending_payment' ) ) as $status ) {
		$wpdb->insert( $orders, array( 'order_number' => 'QA-RDC-' . wp_generate_password( 6, false ), 'customer_id' => $buyer, 'vendor_id' => $vendor, 'service_id' => 0, 'status' => $status, 'total' => 10, 'currency' => wpss_get_currency(), 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	$want = count( $active );

	wp_set_current_user( $buyer );
	$data = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/dashboard' ) )->get_data();
	$check( "buyer: active_orders counts every Active status ({$want})", $want === (int) ( $data['as_customer']['active_orders'] ?? -1 ), (string) ( $data['as_customer']['active_orders'] ?? 'missing' ) );
	$web = ( new OrderRepository() )->get_customer_stats( $buyer );
	$check( 'buyer: REST equals the web dashboard count', (int) $web['active_orders'] === (int) ( $data['as_customer']['active_orders'] ?? -1 ) );

	wp_set_current_user( $vendor );
	$data = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/dashboard' ) )->get_data();
	$check( "vendor: active_orders counts every Active status ({$want})", $want === (int) ( $data['as_vendor']['active_orders'] ?? -1 ), wp_json_encode( $data['as_vendor'] ?? $data ) );
	$web = ( new OrderRepository() )->get_vendor_stats( $vendor );
	$check( 'vendor: REST equals the web dashboard count', (int) $web['active_orders'] === (int) ( $data['as_vendor']['active_orders'] ?? -1 ) );
	$check( 'vendor: pending_orders is the Awaiting payment order (1), and it is listed', 1 === (int) ( $data['as_vendor']['pending_orders'] ?? -1 ) && 1 === count( $data['pending_orders'] ?? array() ) );

	$stats = rest_do_request( new WP_REST_Request( 'GET', "/wpss/v1/vendors/{$vendor}/stats" ) )->get_data();
	$check( "vendor stats endpoint: active_orders counts every Active status ({$want})", $want === (int) ( $stats['active_orders'] ?? -1 ), (string) ( $stats['active_orders'] ?? wp_json_encode( $stats ) ) );
} finally {
	$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	wp_set_current_user( 0 );
	remove_filter( 'wpss_is_vendor', $as_vendor, 10 );
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
