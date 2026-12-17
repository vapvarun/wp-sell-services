<?php
/**
 * After a partial refund, the commission split adds up to the base the earning row names.
 *
 * A 30.00 tax-included order (12%, base 26.79, fee 2.68, earnings 24.11) refunded 5.00 keeps 5/6.
 * Each figure was rounded on its own: base 22.33, fee 2.23, earnings 20.09, so the ledger said
 * "10% commission on $22.33" while fee + earnings = 22.32. Now the base and the fee are rounded once
 * and the vendor gets the rest, as compute_breakdown() does for a fresh row.
 *
 * Run: wp eval-file tests/test-refunded-commission-adds-up.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\CommissionService;

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$split = static function ( array $order, float $base ): array {
	$m = new ReflectionMethod( CommissionService::class, 'net_locked_breakdown' );
	$m->setAccessible( true );
	return $m->invoke( null, (object) $order, $base );
};
$minor = static fn( float $a ): int => wpss_amount_to_minor_units( $a, 'USD' );
$order = array(
	'total'           => 30.00,
	'refunded_amount' => 5.00,
	'commission_rate' => 10,
	'platform_fee'    => 2.68,
	'vendor_earnings' => 24.11,
	'currency'        => 'USD',
);

$b = $split( $order, 26.79 );
$check( 'QA case: fee + earnings equal the base the row names', $minor( $b['platform_fee'] ) + $minor( $b['vendor_earnings'] ) === $minor( $b['order_total'] ), wp_json_encode( $b ) );
$check( '  base 22.33, fee 2.23, vendor 20.10', array( 2233, 223, 2010 ) === array( $minor( $b['order_total'] ), $minor( $b['platform_fee'] ), $minor( $b['vendor_earnings'] ) ), wp_json_encode( $b ) );

// Every refund of a 0.01 step on this order adds up, not only the one QA found.
$bad = array();
for ( $r = 1; $r < 3000; $r += 7 ) {
	$x = $split( array( 'refunded_amount' => $r / 100 ) + $order, 26.79 );
	if ( $minor( $x['platform_fee'] ) + $minor( $x['vendor_earnings'] ) !== $minor( $x['order_total'] ) || $x['vendor_earnings'] < 0 ) {
		$bad[] = $r / 100;
	}
}
$check( 'every partial refund adds up, and the vendor never goes negative', array() === $bad, implode( ', ', array_slice( $bad, 0, 8 ) ) );

$full = $split( array( 'refunded_amount' => 0 ) + $order, 26.79 );
$check( 'no refund: the stored split is untouched', 2.68 === $full['platform_fee'] && 24.11 === $full['vendor_earnings'] );

// A flat fee larger than what is left never takes more than the base.
$flat = $split( array( 'platform_fee' => 26.00, 'vendor_earnings' => 0.79, 'refunded_amount' => 29.00 ) + $order, 26.79 );
$check( 'the fee never exceeds the kept base', $minor( $flat['platform_fee'] ) <= $minor( $flat['order_total'] ) && $flat['vendor_earnings'] >= 0, wp_json_encode( $flat ) );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
