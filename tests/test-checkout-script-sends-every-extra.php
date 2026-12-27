<?php
/**
 * Whatever add-on field the checkout page writes, the checkout script sends back. A plain extra was left out, so
 * choosing a country re-priced the order without it and the order was refused (Basecamp 10637232530).
 *
 * Run: wp eval-file tests/test-checkout-script-sends-every-extra.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

use WPSellServices\Checkout\CheckoutIntentService;

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

$written = array_keys( CheckoutIntentService::selection_metadata( array( array( 'id' => 0 ), array( 'id' => 1, 'quantity' => 2 ) ) ) );
foreach ( array( 'checkout.js', 'checkout.min.js' ) as $file ) {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/js/' . $file );
	preg_match( '/wpssCheckoutSelection\s*=\s*function\(\)\s*\{.*?\[([^\]]+)\]\.forEach/s', $js, $m );
	foreach ( $written as $field ) {
		$check( "{$file} sends {$field}", (bool) preg_match( '/["\']' . $field . '["\']/', $m[1] ?? '' ) );
	}
}
foreach ( array( '0' => array( 0 ), '1' => array( 1 ), '0,1' => array( 0, 1 ) ) as $csv => $ids ) {
	$check( "The server reads extras \"{$csv}\" from it", array_map( 'intval', array_column( CheckoutIntentService::request_selection( array( 'addon_ids' => (string) $csv ) ), 'id' ) ) === $ids );
}

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
