<?php
/**
 * A buyer who owes no tax does not pay the tax inside a price (Wbcom Tax Standard section 15).
 *
 * With "prices include tax" on, a 69.00 service at 19% cost an exempt buyer, a reverse charge and a buyer in a
 * 0% country 69.00. They pay 57.98: the price without the tax a private buyer in the seller's country pays.
 *
 * Run: wp eval-file tests/test-tax-not-charged.php
 *
 * @package WPSellServices
 */

use WPSellServices\Checkout\CheckoutIntentService;
use WPSellServices\Integrations\Standalone\StandaloneCheckoutProvider;
use WPSellServices\Integrations\Standalone\StandaloneOrderProvider;
use WPSellServices\Services\CommissionService;

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );

$fails = 0;
$check = static function ( string $label, bool $ok, $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - ' . wp_json_encode( $got ) ) . "\n";
	$fails += $ok ? 0 : 1;
};

// A WooCommerce that was here before leaves its store country behind; the seller country is set per case below.
add_filter( 'pre_option_woocommerce_default_country', '__return_empty_string' );

$f    = wpss_test_fixtures();
$sid  = ( $f->service )( 'publish' );
$keep = array();
foreach ( array( 'wpss_tax', 'wbcom_tax_rules', 'wbcom_business_details' ) as $name ) {
	$keep[ $name ] = get_option( $name, null );
}
register_shutdown_function(
	static function () use ( $keep, $f ) {
		foreach ( $keep as $name => $value ) {
			null === $value ? delete_option( $name ) : update_option( $name, $value );
		}
		foreach ( array( 'billing_country', 'billing_tax_exempt', 'billing_gst' ) as $key ) {
			delete_user_meta( $f->buyer, $key );
		}
	}
);

$rules = static function ( bool $inclusive, float $rate = 19.0, string $seller = 'DE' ): void {
	$rule = static fn( string $country, float $percent ) => array( 'country' => $country, 'state' => '', 'label' => 'VAT', 'components' => array( array( 'name' => 'VAT', 'rate' => $percent, 'compound' => false ) ) );
	update_option( 'wbcom_tax_rules', array( 'version' => 1, 'enabled' => true, 'inclusive' => $inclusive, 'default_rate' => $rate, 'default_label' => 'VAT', 'rules' => array( $rule( 'US', 0 ), $rule( 'DE', 19 ), $rule( 'HU', 27 ) ) ) );
	update_option( 'wpss_tax', array( 'enable_tax' => true, 'tax_included' => $inclusive, 'tax_rate' => $rate, 'tax_label' => 'VAT', 'own_rates' => 0 ) );
	update_option( 'wbcom_business_details', array( 'version' => 1, 'country' => $seller ) );
};
$buyer = static function ( string $country, bool $exempt = false, string $vat = '' ) use ( $f ): void {
	update_user_meta( $f->buyer, 'billing_country', $country );
	update_user_meta( $f->buyer, 'billing_tax_exempt', $exempt ? 1 : '' );
	update_user_meta( $f->buyer, 'billing_gst', $vat );
};
$price = static fn( float $amount = 69.0, ?bool $inclusive = null ): array => CheckoutIntentService::price_line( $sid, $amount, 0.0, $f->vendor, $f->buyer, $inclusive );
$is    = static fn( array $line, float $total, float $tax, float $off ): bool => abs( $line['total'] - $total ) < 0.0001 && abs( $line['tax'] - $tax ) < 0.0001 && abs( ( $line['not_charged'] ?? 0 ) - $off ) < 0.0001;

// VIES answers "valid".
add_filter( 'pre_http_request', static fn( $pre, $args, $url ) => str_contains( (string) $url, 'vies' ) ? array( 'headers' => array(), 'body' => wp_json_encode( array( 'valid' => true, 'isValid' => true, 'userError' => 'VALID' ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() ) : $pre, 5, 3 );

// 1. Who pays what, prices including 19%.
$rules( true );
$buyer( 'DE' );
$check( 'private buyer at home pays 69.00', $is( $price(), 69.0, 11.02, 0.0 ), $price() );
$buyer( 'FR' );
$check( 'private buyer abroad pays 69.00', $is( $price(), 69.0, 11.02, 0.0 ), $price() );
$buyer( 'DE', true );
$check( 'an exempt buyer pays 57.98', $is( $price(), 57.98, 0.0, 11.02 ), $price() );
$buyer( 'US' );
$check( 'a buyer in a 0% country pays 57.98', $is( $price(), 57.98, 0.0, 11.02 ), $price() );
$buyer( 'HU', false, 'HU12345678' );
$check( 'a reverse charge takes out the seller country 19%, not the buyer 27%', 'reverse_charge' === $price()['tax_exemption'] && $is( $price(), 57.98, 0.0, 11.02 ), $price() );
$rules( true, 0.0 );
$buyer( '' );
$check( 'a buyer whose country is not known yet sees the full price', $is( $price(), 69.0, 0.0, 0.0 ), $price() );
$rules( true, 19.0, '' );
$buyer( 'US' );
$check( 'no seller country: the site rate is inside', $is( $price(), 57.98, 0.0, 11.02 ), $price() );

// 2. The address being typed at checkout does not leak into what the price contains.
$rules( true );
wp_set_current_user( 0 );
wpss_tax_quote_address( array( 'billing_country' => 'US' ) );
$guest = wpss_tax_quote( 69.0, '', array( 'user_id' => 0, 'vendor_id' => $f->vendor, 'item_type' => 'service', 'item_id' => $sid ) );
wpss_tax_quote_address( false );
$check( 'a guest typing a 0% country is quoted 57.98', abs( $guest['gross'] - 57.98 ) < 0.0001, $guest );

// 3. Not touched: tax on top, an exact total, an item nobody is taxed on.
$buyer( 'US' );
$check( 'an exact total an admin typed stays', $is( $price( 69.0, true ), 69.0, 0.0, 0.0 ), $price( 69.0, true ) );
add_filter( 'wpss_tax_rate', '__return_zero', 99 );
$check( 'an item a filter untaxes for everyone stays 69.00', $is( $price(), 69.0, 0.0, 0.0 ), $price() );
remove_filter( 'wpss_tax_rate', '__return_zero', 99 );
$rules( false );
$check( 'tax on top: an untaxed buyer pays the price', $is( $price(), 69.0, 0.0, 0.0 ), $price() );
$buyer( 'DE' );
$check( 'tax on top: a private buyer pays 82.11', $is( $price(), 82.11, 13.11, 0.0 ), $price() );
// A shop that runs the checkout works out the tax itself, so these two are about our own checkout only.
$own = wpss_uses_standalone_payments();
$own || print( "SKIP  the package note and the order box: a shop runs the checkout here\n" );
$own && $check( 'tax on top: the package says so', 'Plus tax, calculated at checkout.' === wpss_price_tax_note( $sid ) );
$rules( true );
$check( 'tax included: no such note', '' === wpss_price_tax_note( $sid ) );

// 4. Currencies without cents and with three decimals.
$buyer( 'US' );
$context = array( 'user_id' => $f->buyer, 'item_type' => 'service', 'item_id' => $sid );
$check( 'JPY: 6900 is 5798', 5798.0 === wpss_tax_quote( 6900, 'JPY', $context )['gross'], wpss_tax_quote( 6900, 'JPY', $context ) );
$kwd = wpss_tax_quote( 12.340, 'KWD', $context );
$check( 'KWD: net and the tax not charged add up', abs( $kwd['gross'] + $kwd['not_charged'] - 12.340 ) < 0.00001 && 0 === (int) round( $kwd['gross'] * 1000 ) % 10, $kwd );

// 5. One number everywhere: quote, order, seller's share, rows.
$meta = $price();
$row  = array( 'platform' => 'standalone', 'subtotal' => 69, 'addons_total' => 0, 'total' => $meta['total'], 'meta' => wp_json_encode( wpss_order_tax_meta( $meta['tax_rate'], $meta['tax'], $meta['tax_included'], $meta['tax_label'], $meta ) ) );
$id   = ( $f->order )( $row );
$order = wpss_get_order( $id );
$rows  = wpss_order_tax_rows( $order );
$check( 'the order says "Tax not charged" -11.02', 1 === count( $rows ) && 'Tax not charged' === $rows[0]['label'] && abs( $rows[0]['amount'] + 11.02 ) < 0.0001, $rows );
$check( '  with no Discount row', 0.0 === $order->get_price_adjustment(), $order->get_price_adjustment() );
$check( '  and the commission is taken on 57.98', abs( wpss_order_commission_base( $order ) - 57.98 ) < 0.0001, wpss_order_commission_base( $order ) );
$summary = StandaloneCheckoutProvider::tax_summary( array( $price() ) );
$check( 'the checkout shows the same row', 'Tax not charged' === ( $summary['line']['label'] ?? '' ) && abs( $summary['line']['amount'] + 11.02 ) < 0.0001 && abs( $summary['total'] - 57.98 ) < 0.0001, $summary );
foreach ( array( 'order/line-items.php', 'order/invoice.php' ) as $template ) {
	ob_start();
	wpss_get_template( $template, array( 'wpss_order' => $order ) );
	$html = (string) ob_get_clean();
	$check( "{$template} prints -11.02 and 57.98, no discount", str_contains( $html, 'Tax not charged' ) && str_contains( $html, '-$11.02' ) && str_contains( $html, '57.98' ) && ! str_contains( $html, 'Discount' ), substr( wp_strip_all_tags( $html ), 0, 300 ) );
}
ob_start();
wpss_get_template( 'emails/tax-rows.php', array( 'wpss_order' => $order ) );
$html = (string) ob_get_clean();
$check( 'the emails print 69.00, then -11.02', str_contains( $html, '69.00' ) && str_contains( $html, '-$11.02' ) && ! str_contains( $html, 'Discount' ), wp_strip_all_tags( $html ) );

// 6. A phase or extension on that order, and a tip.
$phase = CheckoutIntentService::price_sub_order( 'milestone', 69.0, $sid, $f->vendor, $order );
$sub   = (object) array( 'subtotal' => $phase['subtotal'], 'addons_total' => 0, 'total' => $phase['total'], 'currency' => $order->currency, 'meta' => wp_json_encode( $phase['tax_meta'] ) );
$check( 'a phase is 57.98 too', abs( $phase['total'] - 57.98 ) < 0.0001, $phase['total'] );
$check( '  says so, and its commission follows', 'Tax not charged' === ( wpss_order_tax_rows( $sub )[0]['label'] ?? '' ) && abs( wpss_order_commission_base( $sub ) - 57.98 ) < 0.0001, wpss_order_tax_rows( $sub ) );
$check( 'a tip stays what the buyer typed', 10.0 === CheckoutIntentService::price_sub_order( 'tip', 10.0, $sid, $f->vendor, $order )['total'] );

// The order box on the service page: the same price, and asked as the signed-in buyer, never as a guest.
update_post_meta( $sid, '_wpss_packages', array( array( 'name' => 'Basic', 'description' => 'Basic', 'price' => 69, 'delivery_days' => 3, 'revisions' => 1 ) ) );
wp_set_current_user( $f->buyer );
$quote = rest_do_request( new WP_REST_Request( 'GET', "/wpss/v1/services/{$sid}/quote" ) )->get_data();
$own && $check( 'the order box quotes 57.98 and -11.02', 57.98 === (float) ( $quote['total'] ?? 0 ) && '-$11.02' === ( $quote['formatted']['tax_not_charged'] ?? '' ), $quote );
$check( '  and sends the login with it', 1 === preg_match( "#/quote\\?'.{0,700}X-WP-Nonce#s", (string) file_get_contents( dirname( __DIR__ ) . '/assets/js/single-service.js' ) ) );

// 7. Past sales keep their amounts and words.
$old = (object) array( 'subtotal' => 69, 'addons_total' => 0, 'total' => 69, 'currency' => 'USD', 'meta' => wp_json_encode( array( 'tax_rate' => 0, 'tax_amount' => 0, 'tax_included' => true, 'tax_treatment' => 'untaxed', 'tax_exemption' => 'exempt' ) ) );
$check( 'an exempt order from 2.1.0 still reads Tax 0.00 on 69.00', 'Tax' === wpss_order_tax_rows( $old )[0]['label'] && 69.0 === wpss_order_commission_base( $old ), wpss_order_tax_rows( $old ) );
$coupon = (object) array( 'subtotal' => 69, 'addons_total' => 0, 'total' => 59, 'currency' => 'USD', 'meta' => wp_json_encode( array( 'discount' => 10, 'tax_amount' => 0 ) ) );
$check( 'a coupon is not read as tax', array() === wpss_order_tax_rows( $coupon ) && 69.0 === wpss_order_commission_base( $coupon ) );

exit( $fails ? 1 : 0 );
