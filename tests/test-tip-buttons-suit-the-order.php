<?php
/**
 * The tip buttons are round amounts that fit the order, in any currency (Basecamp 10638955704).
 *
 * Run: wp eval-file tests/test-tip-buttons-suit-the-order.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$tips = new WPSellServices\Services\TippingService();
foreach ( array( '0' => 5, '3' => 5, '60' => 5, '999.99' => 5, '1000' => 50, '15000' => 500, '1500000' => 50000 ) as $total => $first ) {
	$got = $tips->get_quick_amounts( (object) array( 'id' => 0, 'platform' => 'standalone', 'total' => (string) $total ) );
	$ok  = array( $first, $first * 2, $first * 4, $first * 10 ) == $got; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . "an order of {$total} starts at {$first}" . ( $ok ? '' : ' - got ' . wp_json_encode( $got ) ) . "\n";
}
