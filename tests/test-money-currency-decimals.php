<?php
/**
 * Money is counted to the currency's own decimals on every surface, never a fixed two (money uniformity
 * audit #9, 2.1.0).
 *
 * Run: wp eval-file tests/test-money-currency-decimals.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\EarningsService;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$f = wpss_test_fixtures();

// 1. The order page and the invoice show the same "Price adjustment" row on a KWD order 0.004 above its lines.
$order = ( $f->order )(
	array(
		'status'         => 'completed',
		'payment_status' => 'paid',
		'currency'       => 'KWD',
		'subtotal'       => 12.345,
		'total'          => 12.349,
	)
);
$model = wpss_get_order( $order );
ob_start();
wpss_get_template_part( 'order/line-items', '', array( 'wpss_order' => $model ) );
$page = (string) ob_get_clean();
$check( 'KWD order 0.004 above its lines: the order page shows the Price adjustment row, as the invoice does', str_contains( $page, 'Price adjustment' ) && str_contains( $page, wpss_format_price( 0.004, 'KWD' ) ), wp_strip_all_tags( $page ) );

// 2. A JPY order whose lines match its total shows no adjustment row.
$jpy = wpss_get_order(
	( $f->order )(
		array(
			'status'         => 'completed',
			'payment_status' => 'paid',
			'currency'       => 'JPY',
			'subtotal'       => 5000,
			'total'          => 5000,
		)
	)
);
ob_start();
wpss_get_template_part( 'order/line-items', '', array( 'wpss_order' => $jpy ) );
$check( 'JPY order whose lines match: no adjustment row', ! str_contains( (string) ob_get_clean(), 'Price adjustment' ) );

// 2b. The order emails show the same Discount row as the order page and the invoice.
$coupon = wpss_get_order(
	( $f->order )(
		array(
			'status'         => 'in_progress',
			'payment_status' => 'paid',
			'currency'       => 'USD',
			'subtotal'       => 100,
			'total'          => 90,
		)
	)
);
ob_start();
wpss_get_template_part( 'emails/tax-rows', '', array( 'wpss_order' => $coupon ) );
$mail = (string) ob_get_clean();
ob_start();
wpss_get_template_part( 'order/line-items', '', array( 'wpss_order' => $coupon ) );
$page = (string) ob_get_clean();
$check( 'a 100.00 order sold for 90.00: the email shows the Discount of 10.00 the order page shows', str_contains( $mail, 'Discount' ) && str_contains( $mail, wpss_format_price( 10, 'USD' ) ) && str_contains( $page, 'Discount' ), wp_strip_all_tags( $mail ) );

// 3. A balance is negative only by a whole minor unit of the store currency.
$check( 'a -0.004 float on a 2-decimal store is not a debt', 'zero' === EarningsService::classify_balance( -0.004 ) || 3 === wpss_get_currency_decimals() );
$check( 'a -0.01 balance on a 2-decimal store is a debt', 'negative' === EarningsService::classify_balance( -0.01 ) || 2 !== wpss_get_currency_decimals() );

// 4. The vendor's average commission rate is taken over the base the fee was taken on, not over revenue with tax.
( $f->order )(
	array(
		'status'          => 'completed',
		'payment_status'  => 'paid',
		'paid_at'         => current_time( 'mysql', true ),
		'currency'        => wpss_get_currency(),
		'subtotal'        => 100.00,
		'total'           => 105.00,
		'commission_rate' => 20,
		'platform_fee'    => 20.00,
		'vendor_earnings' => 80.00,
		'meta'            => wp_json_encode( array( 'tax_amount' => 5.00 ) ),
	)
);
$rate = ( new \WPSellServices\Services\CommissionService() )->get_vendor_summary( $f->vendor )['avg_commission_rate'];
$check( 'a 20% order with 5.00 tax reports a 20% average commission rate, not 19.05%', 20.0 === (float) $rate, (string) $rate );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
