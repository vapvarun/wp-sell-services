<?php
/**
 * A refund hands back its share of each tax, and an order refunded in parts returns exactly the tax it collected.
 *
 * Wbcom Tax Standard section 7, the same figures as Learnomy: 10.00 off a 54.88 sale (GST 2.45 + PST 3.43)
 * gives back 1.07 (0.45 / 0.62); the remaining 44.88 gives back 4.81 (2.00 / 2.81).
 *
 * Touches no tax setting: the order carries its own frozen terms.
 *
 * Run: wp eval-file tests/test-refund-tax-netting.php
 *
 * @package WPSellServices
 */

use WPSellServices\Models\ServiceOrder;
use WPSellServices\Services\OrderService;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

global $wpdb;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$f     = wpss_test_fixtures();
$terms = array(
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
$sale  = static fn(): int => ( $f->order )(
	array(
		'status'          => 'completed',
		'payment_method'  => 'offline',
		'currency'        => 'USD',
		'subtotal'        => 49.00,
		'total'           => 54.88,
		'vendor_earnings' => 44.10,
		'platform_fee'    => 4.90,
		'meta'            => wp_json_encode( $terms ),
	)
);
$tax   = static fn( int $id ): array => wpss_get_order_tax( wpss_get_order( $id ) );
$ids   = static fn( array $t ): string => wp_json_encode( array( $t['refunded'], array_column( $t['components'], 'refunded' ) ) );

// 1. In parts: 10.00, then the rest.
$a = $sale();
( new OrderService() )->refund( $a, 10.0, ServiceOrder::STATUS_PARTIALLY_REFUNDED );
wp_cache_flush();
$t = $tax( $a );
$check( '10.00 off 54.88 gives back 1.07 of tax (GST 0.45, PST 0.62)', 1.07 === $t['refunded'] && array( 0.45, 0.62 ) === array_column( $t['components'], 'refunded' ), $ids( $t ) );
$check( '  the frozen terms are kept (the meta was merged, not replaced)', 'CA' === $t['country'] && 5.88 === $t['amount'] && 2 === count( $t['components'] ), wp_json_encode( $t ) );

( new OrderService() )->refund( $a, null, ServiceOrder::STATUS_REFUNDED );
wp_cache_flush();
$t = $tax( $a );
$check( 'the remaining 44.88 gives back the rest: 5.88 in all, each tax exactly what it collected', 5.88 === $t['refunded'] && array( 2.45, 3.43 ) === array_column( $t['components'], 'refunded' ), $ids( $t ) );

// 2. In one refund.
$b = $sale();
( new OrderService() )->refund( $b, null, ServiceOrder::STATUS_REFUNDED );
wp_cache_flush();
$t = $tax( $b );
$check( 'a full refund gives back all 5.88', 5.88 === $t['refunded'] && array( 2.45, 3.43 ) === array_column( $t['components'], 'refunded' ), $ids( $t ) );

// 3. Many small parts still add up exactly.
$c = $sale();
for ( $i = 0; $i < 5; $i++ ) {
	( new OrderService() )->refund( $c, 3.33, ServiceOrder::STATUS_PARTIALLY_REFUNDED );
}
( new OrderService() )->refund( $c, null, ServiceOrder::STATUS_REFUNDED );
wp_cache_flush();
$t = $tax( $c );
$check( 'five refunds of 3.33 and the rest: still exactly 2.45 + 3.43', 5.88 === $t['refunded'] && array( 2.45, 3.43 ) === array_column( $t['components'], 'refunded' ), $ids( $t ) );

// 4. An untaxed order records no tax refund.
$d = ( $f->order )( array( 'status' => 'completed', 'payment_method' => 'offline', 'total' => 40, 'vendor_earnings' => 36, 'platform_fee' => 4 ) );
( new OrderService() )->refund( $d, 10.0, ServiceOrder::STATUS_PARTIALLY_REFUNDED );
wp_cache_flush();
$m = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta FROM {$f->orders_t} WHERE id = %d", $d ) ), true ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$check( 'an untaxed order: no tax_refunded written', ! isset( $m['tax_refunded'] ), wp_json_encode( $m ) );

// 5. Three-decimal currency: on the 10-fils step.
$k = wpss_refund_tax_share(
	(object) array(
		'total'    => 12.950,
		'currency' => 'KWD',
		'meta'     => array( 'tax_rate' => 5, 'tax_amount' => 0.620, 'tax_components' => array( array( 'name' => 'VAT', 'rate' => 5, 'tax' => 0.620 ) ) ),
	),
	3.3,
	false
);
$check( 'KWD: 3.300 off 12.950 gives back 0.160 (on the 10-fils step)', 0.16 === $k['share'], wp_json_encode( $k ) );

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
