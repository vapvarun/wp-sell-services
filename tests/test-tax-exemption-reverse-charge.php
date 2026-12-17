<?php
/**
 * Tax-exempt buyers and the EU reverse charge (Wbcom Tax Standard 11.6; tax step 7).
 *
 * 1. VAT number format, offline: prefix of the buyer's country (Greece EL), then its pattern.
 * 2. VIES answers (simulated through pre_http_request): valid, invalid, outage = not verified, network
 *    error = not verified; deny by default.
 * 3. The decision: reverse charge only for an EU seller and an EU buyer in different countries with a
 *    number that is not invalid; invalid is taxed and says why; a non-EU seller never reverse-charges.
 * 4. An owner-marked exempt buyer pays no tax; a member cannot mark themselves.
 * 5. The order records why, with the number and the check; its milestones stay untaxed and say why.
 * 6. The checkout quote prices the typed number and shows the reason.
 * 7. The public quote limits fresh VIES lookups per user or IP (10 per 10 minutes).
 *
 * Fails on 2.0.0: none of these functions exist and every buyer is taxed.
 *
 * Run: wp eval-file tests/test-tax-exemption-reverse-charge.php
 *
 * @package WPSellServices
 */

use WPSellServices\Admin\BillingDetailsSection;
use WPSellServices\Checkout\CheckoutIntentService;

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

// A service a buyer can order now: not quote-first, paused or waiting on a file (the seed makes all of those).
$service = null;
foreach ( get_posts( array( 'post_type' => 'wpss_service', 'post_status' => 'publish', 'numberposts' => 50 ) ) as $wpss_candidate ) {
	if ( '' === wpss_service_unavailable_reason( (int) $wpss_candidate->ID ) ) {
		$service = $wpss_candidate;
		break;
	}
}
$buyer   = wp_insert_user(
	array(
		'user_login' => 'qa_vat_' . wp_generate_password( 6, false ),
		'user_email' => 'qa-vat-' . wp_generate_password( 6, false ) . '@example.test',
		'user_pass'  => wp_generate_password(),
	)
);
if ( ! $service || is_wp_error( $buyer ) ) {
	echo "SKIP  needs a published service and a new user\n";
	return;
}

$options = array();
foreach ( array( 'wpss_tax', 'wbcom_tax_rules', 'wbcom_business_details' ) as $name ) {
	$options[ $name ] = get_option( $name, null );
}

// VIES, simulated: the answer for the next call.
$vies   = array( 'valid' => true );
$calls  = 0;
$answer = static function ( $pre, $args, $url ) use ( &$vies, &$calls ) {
	if ( false === strpos( (string) $url, 'vies' ) ) {
		return $pre;
	}
	++$calls;
	if ( $vies instanceof WP_Error ) {
		return $vies;
	}
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( $vies ),
		'response' => array( 'code' => 200 ),
		'cookies'  => array(),
	);
};
add_filter( 'pre_http_request', $answer, 10, 3 );
$fresh = static function ( string $number ) {
	delete_transient( 'wpss_vies_' . md5( $number ) );
};

try {
	update_option(
		'wpss_tax',
		array(
			'own_rates'    => 1,
			'enable_tax'   => true,
			'tax_rate'     => 20,
			'tax_label'    => 'VAT',
			'tax_included' => false,
			'tax_tips'     => false,
			'rules'        => array(),
		)
	);
	update_option( 'wbcom_business_details', array( 'name' => 'QA SARL', 'country' => 'FR', 'tax_number' => 'FR12345678901' ) );

	// 1. Format.
	$check( 'format: DE123456789 for Germany, spaces and dots allowed', wpss_vat_number_format_ok( 'DE123456789', 'DE' ) && wpss_vat_number_format_ok( 'de 123.456-789', 'DE' ) );
	$check( 'format: too short, another country\'s prefix and junk are refused', ! wpss_vat_number_format_ok( 'DE12345', 'DE' ) && ! wpss_vat_number_format_ok( 'FR12345678901', 'DE' ) && ! wpss_vat_number_format_ok( 'hello', 'DE' ) );
	$check( 'format: Greece uses EL', wpss_vat_number_format_ok( 'EL123456789', 'GR' ) && ! wpss_vat_number_format_ok( 'GR123456789', 'GR' ) );

	// 2. VIES answers.
	$fresh( 'DE123456789' );
	$vies = array( 'valid' => true );
	$ok   = wpss_vat_number_check( 'DE123456789', 'DE' );
	$fresh( 'DE111111111' );
	$vies = array(
		'valid'     => false,
		'userError' => 'INVALID',
	);
	$bad  = wpss_vat_number_check( 'DE111111111', 'DE' );
	$fresh( 'DE222222222' );
	$vies = array(
		'valid'     => false,
		'userError' => 'MS_UNAVAILABLE',
	);
	$down = wpss_vat_number_check( 'DE222222222', 'DE' );
	$fresh( 'DE333333333' );
	$vies = new WP_Error( 'http_request_failed', 'timeout' );
	$gone = wpss_vat_number_check( 'DE333333333', 'DE' );
	$check( 'VIES: valid / invalid / outage = not verified / no answer = not verified', 'valid' === $ok['status'] && 'invalid' === $bad['status'] && 'not_verified' === $down['status'] && 'not_verified' === $gone['status'], wp_json_encode( array( $ok, $bad, $down, $gone ) ) );
	$before = $calls;
	wpss_vat_number_check( 'DE123456789', 'DE' );
	$check( 'VIES: an answer is reused, not asked again', $before === $calls );
	$before = $calls;
	wpss_vat_number_check( 'DE12', 'DE' );
	$check( 'VIES: a number that fails the format is not sent', $before === $calls );

	// 3. The decision, priced through the one quote.
	update_user_meta( $buyer, 'billing_country', 'DE' );
	update_user_meta( $buyer, 'billing_gst', 'DE123456789' );
	$quote = static fn() => wpss_tax_quote(
		100.0,
		'',
		array(
			'user_id'   => $buyer,
			'item_type' => 'service',
		)
	);
	$q     = $quote();
	$check( 'reverse charge: FR seller, DE buyer, valid number = no tax, recorded', 0.0 === (float) $q['tax'] && 'reverse_charge' === $q['exemption'] && 'valid' === $q['vat_status'] && 'DE123456789' === $q['tax_number'], wp_json_encode( $q ) );
	$check( 'reverse charge: the note names the number', false !== strpos( wpss_tax_exemption_note( $q['exemption'], $q['tax_number'], $q['vat_status'] ), 'DE123456789' ) );

	update_user_meta( $buyer, 'billing_gst', 'DE111111111' );
	$q = $quote();
	$check( 'invalid number: taxed 20%, and says why', 20.0 === (float) $q['tax'] && '' === $q['exemption'] && 'invalid' === $q['vat_status'] && '' !== wpss_tax_exemption_note( '', '', $q['vat_status'] ), wp_json_encode( $q ) );

	update_user_meta( $buyer, 'billing_gst', 'DE222222222' );
	$q = $quote();
	$check( 'VIES down: reverse charge goes through, recorded not verified', 0.0 === (float) $q['tax'] && 'reverse_charge' === $q['exemption'] && 'not_verified' === $q['vat_status'] && false !== strpos( wpss_tax_exemption_note( $q['exemption'], $q['tax_number'], $q['vat_status'] ), 'could not be verified' ) );

	update_user_meta( $buyer, 'billing_gst', 'DE123456789' );
	update_user_meta( $buyer, 'billing_country', 'FR' );
	$q = $quote();
	$check( 'same country as the seller: taxed', 20.0 === (float) $q['tax'] && '' === $q['exemption'] );
	update_user_meta( $buyer, 'billing_country', 'DE' );
	update_option( 'wbcom_business_details', array( 'name' => 'QA Ltd', 'country' => 'GB' ) );
	$q = $quote();
	$check( 'seller outside the EU: no reverse charge, taxed', 20.0 === (float) $q['tax'] && '' === $q['exemption'] );
	update_option( 'wbcom_business_details', array( 'name' => 'QA SARL', 'country' => 'FR', 'tax_number' => 'FR12345678901' ) );

	// 4. Exempt buyers: the owner sets it, a member cannot.
	update_user_meta( $buyer, 'billing_gst', '' );
	wp_set_current_user( $buyer );
	$_POST = array(
		BillingDetailsSection::NONCE_FIELD    => wp_create_nonce( BillingDetailsSection::SHARED_SECTION ),
		BillingDetailsSection::TAX_EXEMPT_KEY => '1',
	);
	BillingDetailsSection::save( $buyer );
	$check( 'a member cannot mark themselves tax exempt', '' === get_user_meta( $buyer, 'billing_tax_exempt', true ) );
	$_POST = array();
	update_user_meta( $buyer, 'billing_tax_exempt', '1' );
	$q = $quote();
	$check( 'an exempt buyer pays no tax, "Tax exempt."', 0.0 === (float) $q['tax'] && 'exempt' === $q['exemption'] && 0 === strpos( wpss_tax_exemption_note( $q['exemption'] ), 'Tax exempt.' ) );
	delete_user_meta( $buyer, 'billing_tax_exempt' );

	// 5. The order records why; its milestone stays untaxed and says why. (The profile save above posted
	// an empty address, as the form would have, so the country is set again.)
	update_user_meta( $buyer, 'billing_country', 'DE' );
	update_user_meta( $buyer, 'billing_gst', 'DE123456789' );
	$line  = CheckoutIntentService::price_line( (int) $service->ID, 100.0, 0.0, 0, $buyer );
	$meta  = wpss_order_tax_meta( (float) $line['tax_rate'], (float) $line['tax'], (bool) $line['tax_included'], (string) $line['tax_label'], $line );
	$terms = wpss_get_order_tax( (object) array( 'meta' => $meta ) );
	$check( 'order: records reverse charge, the number, the VIES result and time', 'reverse_charge' === $terms['exemption'] && 'DE123456789' === $terms['tax_number'] && 'valid' === $terms['vat_status'] && '' !== $terms['vat_checked_at'] && 'untaxed' === $terms['treatment'], wp_json_encode( $terms ) );
	$milestone = CheckoutIntentService::price_sub_order(
		'milestone',
		50.0,
		(int) $service->ID,
		(int) $service->post_author,
		(object) array(
			'meta'        => $meta,
			'customer_id' => $buyer,
			'currency'    => 'USD',
		)
	);
	$check( 'milestone: untaxed, and records the same reverse charge', 50.0 === (float) $milestone['total'] && 'reverse_charge' === ( $milestone['tax_meta']['tax_exemption'] ?? '' ) );

	// 6. The quote prices the typed number and shows why.
	wp_set_current_user( $buyer );
	update_user_meta( $buyer, 'billing_gst', '' );
	$req = new WP_REST_Request( 'POST', '/wpss/v1/payments/quote' );
	$req->set_body_params(
		array(
			'service_id'      => (int) $service->ID,
			'billing_country' => 'DE',
			'billing_gst'     => 'DE123456789',
		)
	);
	$res = rest_do_request( $req )->get_data();
	$check( 'quote: typed VAT number reverse-charges, the line says why, nothing saved', 0.0 === (float) ( $res['tax'] ?? -1 ) && false !== strpos( (string) ( $res['tax_line']['note'] ?? '' ), 'Reverse charge' ) && '' === get_user_meta( $buyer, 'billing_gst', true ), wp_json_encode( $res ) );

	// 7. The public quote cannot be used to make VIES calls without end: new numbers are limited per user.
	$vies     = array( 'valid' => true );
	$statuses = array();
	$before   = $calls;
	for ( $i = 10; $i < 22; $i++ ) {
		$fresh( 'DE1000000' . $i );
		$req = new WP_REST_Request( 'POST', '/wpss/v1/payments/quote' );
		$req->set_body_params(
			array(
				'service_id'      => (int) $service->ID,
				'billing_country' => 'DE',
				'billing_gst'     => 'DE1000000' . $i,
			)
		);
		$statuses[] = rest_do_request( $req )->get_status();
	}
	$check( 'quote: 10 new VAT numbers are checked, the 11th is refused (429) without a VIES call', 10 === count( array_filter( $statuses, static fn( $st ) => 200 === $st ) ) && 429 === end( $statuses ) && 10 === $calls - $before, wp_json_encode( $statuses ) . ' calls ' . ( $calls - $before ) );
	\WPSellServices\Core\RateLimiter::clear( 'vat_check', $buyer );
	$check( 'quote: a number that never reaches VIES is not counted (same country as the seller)', ! wpss_vat_number_needs_lookup( wpss_seller_country() . '123456789', wpss_seller_country() ) && wpss_vat_number_needs_lookup( 'DE100000099', 'DE' ) );
	for ( $i = 10; $i < 22; $i++ ) {
		$fresh( 'DE1000000' . $i );
	}
} finally {
	remove_filter( 'pre_http_request', $answer, 10 );
	foreach ( array( 'DE123456789', 'DE111111111', 'DE222222222', 'DE333333333' ) as $number ) {
		$fresh( $number );
	}
	foreach ( $options as $name => $value ) {
		null === $value ? delete_option( $name ) : update_option( $name, $value );
	}
	$_POST = array();
	wp_set_current_user( 1 );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $buyer );
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
