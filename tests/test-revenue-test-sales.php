<?php
/**
 * Test sales (Test gateway, a gateway's test mode) stay out of every revenue report, as they stay out of invoices
 * and the tax report; vendor earnings still count them (owner, 2026-12-17). Sample data stays in the reports, so a
 * demo store's analytics are not empty, but never gets an invoice.
 *
 * Its orders are paid in 2033 so no real order falls in the period. Touches no setting.
 *
 * Run: wp eval-file tests/test-revenue-test-sales.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$f    = wpss_test_fixtures();
$sale = static function ( array $more ) use ( $f ): int {
	return ( $f->order )(
		$more + array(
			'status'         => 'completed',
			'payment_status' => 'paid',
			'payment_method' => 'offline',
			'paid_at'        => '2033-02-10 10:00:00',
			'currency'       => 'USD',
			'total'          => 50.40,
			'meta'           => wp_json_encode( array( 'tax_amount' => 5.40 ) ),
		)
	);
};
$ids = array(
	'live'      => $sale( array( 'transaction_id' => 'qa_live_1' ) ),
	'gateway'   => $sale( array( 'payment_method' => 'test', 'transaction_id' => 'test_1' ) ),
	'test_mode' => $sale( array( 'payment_method' => 'stripe', 'transaction_id' => 'pi_qa', 'meta' => wp_json_encode( array( 'tax_amount' => 5.40, 'test_mode' => true ) ) ) ),
	'sample'    => $sale( array( 'transaction_id' => 'demo_txn_42' ) ),
	'sample2'   => $sale( array( 'transaction_id' => 'demo-7' ) ),
);

// One definition: the PHP check and the SQL predicate agree on every kind of order.
global $wpdb;
foreach ( $ids as $kind => $id ) {
	$php = wpss_is_test_sale( wpss_get_order( $id ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$sql = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT " . wpss_test_sale_sql() . " FROM {$wpdb->prefix}wpss_orders WHERE id = %d", $id ) );
	$check( "{$kind}: PHP and SQL agree (" . ( $php ? 'test' : 'not a test sale' ) . ')', $php === $sql && in_array( $kind, array( 'gateway', 'test_mode' ), true ) === $php );
}

$range = array(
	'from' => '2033-02-01 00:00:00',
	'to'   => '2033-02-28 23:59:59',
);
$rev   = wpss_get_revenue( $range )[0];
$check( 'revenue counts the live sale and the two sample orders, not the two test sales (3 orders, 151.20, tax 16.20)', 3 === $rev->orders && 151.20 === round( (float) $rev->gross, 2 ) && 16.20 === round( (float) $rev->tax, 2 ), wp_json_encode( $rev ) );
$all = wpss_get_revenue( $range + array( 'include_test' => true ) )[0];
$check( 'include_test (vendor earnings) counts all five', 5 === $all->orders, wp_json_encode( $all ) );
$series = wpss_get_revenue_series( '2033-02-01', '2033-02-28' );
$check( 'the revenue chart leaves the test sales out too (151.20)', 151.20 === round( (float) array_sum( $series['revenue'] ), 2 ), wp_json_encode( array_sum( $series['revenue'] ) ) );
$has = array_map( static fn( $id ) => \WPSellServices\Services\InvoiceService::has_invoice( wpss_get_order( $id ) ), $ids );
$check( 'only the live sale gets an invoice (no test sale, no sample order)', array( 'live' => true, 'gateway' => false, 'test_mode' => false, 'sample' => false, 'sample2' => false ) === $has, wp_json_encode( $has ) );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
