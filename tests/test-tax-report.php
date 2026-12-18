<?php
/**
 * The tax report (Wbcom Tax Standard section 11): per currency, place and tax; refunds in the period they
 * were made; reverse charge and exempt sales apart; test, sample and shop sales left out.
 *
 * Its orders are paid in 2031 so no real order falls in the period. Touches no setting.
 *
 * Run: wp eval-file tests/test-tax-report.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\TaxReportService;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$f    = wpss_test_fixtures();
$bc   = array(
	'tax_rate'       => 12,
	'tax_amount'     => 5.88,
	'tax_label'      => 'GST + PST',
	'tax_treatment'  => 'taxed',
	'tax_country'    => 'CA',
	'tax_state'      => 'BC',
	'tax_components' => array(
		array( 'name' => 'GST', 'rate' => 5, 'compound' => false, 'tax' => 2.45 ),
		array( 'name' => 'PST', 'rate' => 7, 'compound' => false, 'tax' => 3.43 ),
	),
);
$sale = static function ( string $paid_at, array $meta, array $more = array() ) use ( $f ): int {
	return ( $f->order )(
		$more + array(
			'status'         => 'completed',
			'payment_status' => 'paid',
			'payment_method' => 'offline',
			'paid_at'        => $paid_at,
			'currency'       => 'USD',
			'subtotal'       => 49.00,
			'total'          => 54.88,
			'meta'           => wp_json_encode( $meta ),
		)
	);
};

// In the period (Q1 2031): two BC sales, one refunded in part inside the period and once after it.
$a = $sale( '2031-01-10 10:00:00', $bc, array( 'billing_address' => wp_json_encode( array( 'billing_gst' => '123456789RT0001' ) ) ) );
$b = $sale(
	'2031-02-10 10:00:00',
	$bc + array(
		'refund_events' => array(
			array( 'at' => '2031-03-01 10:00:00', 'amount' => 10.00, 'tax' => 1.07, 'parts' => array( 0.45, 0.62 ) ),
			array( 'at' => '2031-04-02 10:00:00', 'amount' => 5.00, 'tax' => 0.54, 'parts' => array( 0.23, 0.31 ) ),
		),
	),
	array( 'refunded_amount' => 15.00, 'payment_status' => 'partially_refunded' )
);
// A reverse-charged sale, a sale in another currency, and what must not count.
$sale( '2031-02-11 10:00:00', array( 'tax_treatment' => 'untaxed', 'tax_exemption' => 'reverse_charge', 'tax_number' => 'DE123456789', 'tax_country' => 'DE' ), array( 'total' => 45.00, 'subtotal' => 45.00 ) );
$sale( '2031-02-12 10:00:00', array( 'tax_rate' => 19, 'tax_amount' => 7.98, 'tax_label' => 'VAT', 'tax_treatment' => 'taxed', 'tax_country' => 'DE', 'tax_components' => array( array( 'name' => 'VAT', 'rate' => 19, 'tax' => 7.98 ) ) ), array( 'currency' => 'EUR', 'total' => 49.98, 'subtotal' => 42.00 ) );
$sale( '2031-02-13 10:00:00', $bc, array( 'payment_method' => 'test' ) );
$sale( '2031-02-13 11:00:00', $bc + array( 'test_mode' => true ) );
$sale( '2031-02-13 12:00:00', $bc, array( 'transaction_id' => 'demo_txn_9' ) );
$sale( '2031-02-13 13:00:00', $bc, array( 'platform' => 'woocommerce' ) );
$sale( '2031-04-05 10:00:00', $bc ); // After the period.

// A refund made before 2.1.0 (no refund_events): counted on the order's last change, with the tax it recorded.
$sale(
	'2030-11-10 10:00:00',
	$bc + array( 'tax_refunded' => 5.88, 'tax_refunded_components' => array( 2.45, 3.43 ) ),
	array( 'refunded_amount' => 54.88, 'payment_status' => 'refunded', 'updated_at' => '2031-03-15 10:00:00' )
);

$r   = TaxReportService::report( '2031-01-01 00:00:00', '2031-04-01 00:00:00' );
$usd = $r['USD'] ?? array();
$gst = $usd['rows']['CA|BC|GST|5'] ?? array();
$pst = $usd['rows']['CA|BC|PST|7'] ?? array();
$check( 'two BC sales: GST 4.90 and PST 6.86 collected, one row per tax', 2 === ( $gst['count'] ?? 0 ) && 490 === ( $gst['tax'] ?? 0 ) && 686 === ( $pst['tax'] ?? 0 ), wp_json_encode( $usd['rows'] ?? array() ) );
$check( '  refunds in the period net each tax (0.45 + 2.45 GST, 0.62 + 3.43 PST, one from before 2.1.0); the one after it does not', 290 === ( $gst['refunded'] ?? 0 ) && 405 === ( $pst['refunded'] ?? 0 ) );
$check( '  taxable: 98.00 sold less 8.93 and 49.00 refunded net = 40.07', 4007 === ( $gst['taxable'] ?? 0 ), (string) ( $gst['taxable'] ?? '' ) );
$check( 'totals: 3 sales, 2 refunds, tax 11.76 - 1.07 - 5.88 = 4.81', 3 === ( $usd['totals']['sales'] ?? 0 ) && 2 === ( $usd['totals']['refunds'] ?? 0 ) && 481 === ( $usd['totals']['tax'] ?? 0 ) && 695 === ( $usd['totals']['refunded_tax'] ?? 0 ), wp_json_encode( $usd['totals'] ?? array() ) );
$check( 'the reverse-charged sale is listed apart with its net, no tax', 1 === ( $usd['untaxed']['reverse_charge']['count'] ?? 0 ) && 4500 === ( $usd['untaxed']['reverse_charge']['net'] ?? 0 ) );
$check( 'another currency has its own totals (EUR VAT 7.98), never added to USD', 798 === ( $r['EUR']['rows']['DE||VAT|19']['tax'] ?? 0 ) && 1 === ( $r['EUR']['totals']['sales'] ?? 0 ) );
$check( 'test, sandbox, sample and shop sales, and a sale after the period, are left out', 3 === ( $usd['totals']['sales'] ?? 0 ) );

// The CSV lines: one per sale and per refund, refunds negative.
$lines = array();
TaxReportService::each_line( '2031-01-01 00:00:00', '2031-04-01 00:00:00', static function ( array $l ) use ( &$lines ): void {
	$lines[] = $l;
} );
$refund = array_values( array_filter( $lines, static fn( $l ) => 'refund' === $l['type'] ) );
$check( 'a taxed sale shows the buyer\'s tax number from their billing details, as the invoice does', in_array( '123456789RT0001', array_column( $lines, 'tax_number' ), true ) );
$check( 'lines: 4 sales and 2 refunds, a refund negative (-1.07 tax, -8.93 net)', 6 === count( $lines ) && 2 === count( $refund ) && in_array( -107, array_column( $refund, 'tax' ), true ) && in_array( -893, array_column( $refund, 'net' ), true ), (string) count( $lines ) );

// A real refund records its event with the date and each tax's part.
$o      = $sale( '2031-01-20 10:00:00', $bc );
$result = ( new \WPSellServices\Services\OrderService() )->refund( $o, 10.00, 'partially_refunded', array( 'settled_at_rail' => true ) );
$events = wpss_get_order( $o )->meta['refund_events'] ?? array();
$check( 'a refund records its date, amount and each tax\'s part', 1 === count( $events ) && 10.0 === (float) $events[0]['amount'] && array( 0.45, 0.62 ) === array_map( 'floatval', $events[0]['parts'] ) && '' !== $events[0]['at'], wp_json_encode( $result ) . ' ' . wp_json_encode( $events ) );

// REST: the same numbers, owner only; a bad period is refused.
$rest = static function ( int $user, array $q ) {
	wp_set_current_user( $user );
	$req = new WP_REST_Request( 'GET', '/wpss/v1/orders/tax-report' );
	$req->set_query_params( $q );
	return rest_do_request( $req );
};
$admin = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 1 );
$res   = $rest( $admin, array( 'first' => '2031-01-01', 'last' => '2031-03-31' ) );
$usd_r = array_values( array_filter( (array) ( $res->get_data()['currencies'] ?? array() ), static fn( $c ) => 'USD' === $c['currency'] ) )[0] ?? array();
$same  = TaxReportService::report( ...TaxReportService::period( '2031-01-01', '2031-03-31' ) )['USD'];
$check( 'REST: the owner gets the same numbers as the page', 200 === $res->get_status() && wpss_amount_from_minor_units( $same['totals']['tax'], 'USD' ) === (float) ( $usd_r['totals']['tax'] ?? -1 ) && $same['totals']['tax'] === ( $usd_r['totals']['tax_minor'] ?? -1 ) && count( $same['rows'] ) === count( (array) ( $usd_r['taxes'] ?? array() ) ), wp_json_encode( $res->get_data() ) );
$check( 'REST: a buyer is refused', in_array( $rest( $f->buyer, array( 'first' => '2031-01-01', 'last' => '2031-03-31' ) )->get_status(), array( 401, 403 ), true ) );
$check( 'REST: a last day before the first is refused', 400 === $rest( $admin, array( 'first' => '2031-03-31', 'last' => '2031-01-01' ) )->get_status() );
wp_set_current_user( 0 );

// A full refund from before 2.1.0 stored as NULL (no amount, no tax refunded): it is still a refund, read
// through the one refund reader, and gave all the order's tax back. Its own period (Q1 2032) keeps the counts above.
$sale( '2031-12-01 10:00:00', $bc, array( 'status' => 'refunded', 'payment_status' => 'refunded', 'updated_at' => '2032-02-01 10:00:00' ) );
$null_lines = array();
TaxReportService::each_line( '2032-01-01 00:00:00', '2032-04-01 00:00:00', static function ( array $l ) use ( &$null_lines ): void {
	$null_lines[] = $l;
} );
$null_refund = array_values( array_filter( $null_lines, static fn( $l ) => 'refund' === $l['type'] ) );
$check( 'a full refund stored with no amount is reported, with all 5.88 of its tax', 1 === count( $null_refund ) && -588 === ( $null_refund[0]['tax'] ?? 0 ), wp_json_encode( $null_refund ) );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
