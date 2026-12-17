<?php
/**
 * Sample-data orders never make a store "live" (Basecamp 10560538394).
 *
 * wpss_store_is_live() counted any order not paid with the Test gateway. Sample data made before
 * 2.0.0 recorded 'standalone', so on update the store looked live, demo payments latched off for
 * good and checkout offered no payment method. Orders on services marked _wpss_demo_content no
 * longer count; a real order still does.
 *
 * Runs inside a transaction that is rolled back; every order and service it makes is undone.
 *
 * Run: wp eval-file tests/test-demo-orders-do-not-latch-demo-payments.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$orders = $wpdb->prefix . 'wpss_orders';
$order  = static function ( int $service_id, string $method ) use ( $wpdb, $orders ): void {
	$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$orders,
		array(
			'order_number'   => 'QA-DEMO-' . wp_generate_password( 6, false ),
			'customer_id'    => 1,
			'vendor_id'      => 1,
			'service_id'     => $service_id,
			'total'          => 10,
			'subtotal'       => 10,
			'currency'       => wpss_get_currency(),
			'status'         => 'completed',
			'payment_method' => $method,
			'created_at'     => current_time( 'mysql', true ),
		)
	);
};

$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
try {
	// Only this test's rows are visible to the question: hide every existing order inside the transaction.
	$wpdb->query( "DELETE FROM {$orders}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$demo = wp_insert_post( array( 'post_type' => 'wpss_service', 'post_title' => 'QA demo service', 'post_status' => 'publish' ) );
	update_post_meta( $demo, '_wpss_demo_content', 1 );
	$real = wp_insert_post( array( 'post_type' => 'wpss_service', 'post_title' => 'QA real service', 'post_status' => 'publish' ) );

	$order( $demo, 'standalone' ); // 1.9.x sample data.
	$order( $demo, 'stripe' );     // Sample data tagged with a real gateway.
	$order( $demo, 'test' );
	$check( 'sample-data orders (standalone, stripe, test) do not make the store live', ! wpss_store_has_real_order() );

	$order( $real, 'offline' );
	$check( 'one real order on a real service does', wpss_store_has_real_order() );
} finally {
	$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
