<?php
/**
 * An order shows its tax the same way on its page, its emails and the API (Wbcom Tax Standard section 9):
 * one row per tax, or a zero row saying why none was charged; the vendor's emails never count tax as fee.
 *
 * Touches no tax setting: each order carries its own frozen terms.
 *
 * Run: wp eval-file tests/test-order-tax-display.php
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

$f      = wpss_test_fixtures();
$text   = static fn( string $html ): string => trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( html_entity_decode( $html ) ) ) );
$render = static function ( string $part, array $args ) use ( $text ): string {
	ob_start();
	wpss_get_template_part( $part, '', $args );
	return $text( (string) ob_get_clean() );
};
$taxed  = ( $f->order )(
	array(
		'status'   => 'completed',
		'currency' => 'USD',
		'subtotal' => 49.00,
		'total'    => 54.88,
		'meta'     => wp_json_encode(
			array(
				'tax_rate'       => 12,
				'tax_amount'     => 5.88,
				'tax_label'      => 'GST',
				'tax_treatment'  => 'taxed',
				'tax_country'    => 'CA',
				'tax_state'      => 'BC',
				'tax_components' => array(
					array( 'name' => 'GST', 'rate' => 5, 'compound' => false, 'tax' => 2.45 ),
					array( 'name' => 'PST', 'rate' => 7, 'compound' => false, 'tax' => 3.43 ),
				),
			)
		),
	)
);
$rc     = ( $f->order )(
	array(
		'status'   => 'completed',
		'currency' => 'USD',
		'subtotal' => 45.00,
		'total'    => 45.00,
		'meta'     => wp_json_encode(
			array(
				'tax_rate'       => 0,
				'tax_amount'     => 0,
				'tax_treatment'  => 'untaxed',
				'tax_exemption'  => 'reverse_charge',
				'tax_number'     => 'DE123456789',
				'vat_status'     => 'valid',
				'vat_checked_at' => '2026-12-17 10:00:00',
			)
		),
	)
);

// 1. The order page (buyer, vendor and admin share it).
wp_set_current_user( $f->buyer );
$page = $render( 'order/line-items', array( 'wpss_order' => wpss_get_order( $taxed ) ) );
$check( 'order page: one row per tax, GST (5%) 2.45 and PST (7%) 3.43', false !== strpos( $page, 'GST (5%) $2.45' ) && false !== strpos( $page, 'PST (7%) $3.43' ), $page );
$page = $render( 'order/line-items', array( 'wpss_order' => wpss_get_order( $rc ) ) );
$check( 'order page: a reverse-charged sale says why, with the number', false !== strpos( $page, 'Reverse charge: the customer accounts for the VAT. Customer tax number: DE123456789' ) && false === strpos( $page, 'VIES' ), $page );
wp_set_current_user( 1 );
$page = $render( 'order/line-items', array( 'wpss_order' => wpss_get_order( $rc ) ) );
$check( '  an admin also sees the VIES answer', false !== strpos( $page, 'VAT number DE123456789: valid (EU VIES' ), $page );

// 2. The order emails.
$mail = $render( 'emails/new-order', array( 'order' => wpss_get_order( $taxed ), 'recipient' => get_userdata( $f->vendor ), 'email_heading' => 'x' ) );
$check( 'new-order email: GST (5%) and PST (7%) before the total', false !== strpos( $mail, 'GST (5%) $2.45' ) && false !== strpos( $mail, 'PST (7%) $3.43' ) && strpos( $mail, 'PST (7%)' ) < strpos( $mail, 'Total' ), $mail );
$mail = $render( 'emails/order-completed', array( 'order' => wpss_get_order( $rc ), 'recipient' => get_userdata( $f->buyer ), 'email_heading' => 'x', 'is_customer' => true ) );
$check( 'order-completed email: the reverse-charge note', false !== strpos( $mail, 'Reverse charge' ), $mail );

// 3. The vendor's phase email: the tax is not counted as platform fee.
$mail = $render(
	'emails/milestone-paid',
	array(
		'milestone'    => wpss_get_order( $taxed ),
		'recipient'    => get_userdata( $f->vendor ),
		'vendor_name'  => 'V',
		'buyer_name'   => 'B',
		'phase_title'  => 'P',
		'description'  => '',
		'gross_amount' => 54.88,
		'net_amount'   => 44.10,
		'currency'     => 'USD',
	)
);
$check( 'milestone-paid email: tax 5.88 on its own, platform fee 4.90 (not 10.78)', false !== strpos( $mail, 'GST + PST: −$5.88' ) && false !== strpos( $mail, 'Platform fee: −$4.90' ), $mail );

// 4. The API.
wp_set_current_user( $f->buyer );
$api  = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/orders/' . $taxed ) )->get_data();
$tax  = $api['tax'] ?? array();
$check( 'API: the same rows with minor units, the place, and the label "GST + PST"', 2 === count( $tax['lines'] ?? array() ) && 'GST (5%)' === ( $tax['lines'][0]['label'] ?? '' ) && 343 === ( $tax['lines'][1]['amount_minor'] ?? 0 ) && 'BC' === ( $tax['state'] ?? '' ) && 'GST + PST' === ( $tax['label'] ?? '' ), wp_json_encode( $tax ) );
$api = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/orders/' . $rc ) )->get_data();
$check( 'API: reverse charge for the buyer, without the VIES answer (admins only)', 'reverse_charge' === ( $api['tax']['exemption'] ?? '' ) && 'DE123456789' === ( $api['tax']['tax_number'] ?? '' ) && ! isset( $api['tax']['vat_status'] ), wp_json_encode( $api['tax'] ?? null ) );
wp_set_current_user( 1 );
$api = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/orders/' . $rc ) )->get_data();
$check( '  an admin gets vat_status valid', 'valid' === ( $api['tax']['vat_status'] ?? '' ), wp_json_encode( $api['tax'] ?? null ) );

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
