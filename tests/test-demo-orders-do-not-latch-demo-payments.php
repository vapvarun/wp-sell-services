<?php
/**
 * Sample-data orders never make a store "live" (Basecamp 10560538394).
 *
 * wpss_store_is_live() counted any order not paid with the Test gateway. Sample data made before
 * 2.0.0 recorded 'standalone', so on update the store looked live, demo payments latched off for
 * good and checkout offered no payment method. Sample orders are marked on the order by their
 * transaction id (demo_txn_ from our sample data, demo- from the Demo Installer) and no longer
 * count; any order a real gateway took still does.
 *
 * The two real functions are asked about this test's own rows only (a query filter adds an id list), so
 * no existing order is touched or hidden; the rows it makes are deleted by id afterwards.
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
$mine   = array();
$order  = static function ( string $method, ?string $txn ) use ( $wpdb, $orders, &$mine ): void {
	$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$orders,
		array(
			'order_number'   => 'QA-DEMO-' . wp_generate_password( 6, false ),
			'customer_id'    => 1,
			'vendor_id'      => 1,
			'transaction_id' => $txn,
			'total'          => 10,
			'subtotal'       => 10,
			'currency'       => wpss_get_currency(),
			'status'         => 'completed',
			'payment_method' => $method,
			'created_at'     => current_time( 'mysql', true ),
		)
	);
	$mine[] = (int) $wpdb->insert_id;
};
$asked = array();
$scope = static function ( string $sql ) use ( $orders, &$asked ): string {
	if ( $asked && 0 === strpos( ltrim( $sql ), "SELECT 1 FROM {$orders}" ) ) {
		$sql = preg_replace( '/LIMIT 1\s*$/', 'AND id IN ( ' . implode( ',', array_map( 'intval', $asked ) ) . ' ) LIMIT 1', $sql );
	}
	return $sql;
};
add_filter( 'query', $scope );

try {
	$order( 'standalone', 'demo_txn_' . wp_generate_password( 12, false ) ); // Our sample data before 2.0.0.
	$order( 'manual', 'demo-123' );                                          // Demo Installer.
	$order( 'test', 'demo_txn_' . wp_generate_password( 12, false ) );       // Our sample data since 2.0.0.
	$asked = $mine;
	$check( 'sample orders (standalone, installer manual, test) do not make the store live', ! wpss_store_has_real_order() );
	$check( '  and are found as the sample rows 2.0.0 counted, which the upgrade repairs', wpss_has_legacy_demo_orders() );

	$order( 'stripe', 'pi_' . wp_generate_password( 12, false ) );
	$asked = $mine;
	$check( 'a payment a real gateway took counts', wpss_store_has_real_order() );

	$order( 'offline', 'offline_manual_1' );
	$asked = array( end( $mine ) );
	$check( 'a real offline payment counts', wpss_store_has_real_order() );
	$check( '  and is not taken for a sample row', ! wpss_has_legacy_demo_orders() );

	$order( 'offline', null );
	$asked = array( end( $mine ) );
	$check( 'a real order with no transaction id yet counts (as on 2.0.0)', wpss_store_has_real_order() );
} finally {
	remove_filter( 'query', $scope );
	foreach ( $mine as $id ) {
		$wpdb->delete( $orders, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
