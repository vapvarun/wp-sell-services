<?php
/**
 * The account's billing details are shared with the site's other Wbcom plugins (Wbcom Tax Standard
 * section 12; tax step 8).
 *
 * 1. Users > Edit user draws one "Billing details" section: a second plugin's hook (or a second call)
 *    draws nothing once `wbcom-billing-details` has fired.
 * 2. Saving it needs the shared nonce, writes every field (not only those checkout asks for), and
 *    runs once per request.
 * 3. The exporter and eraser are registered under the shared id `wbcom-billing-profile`; the export
 *    lists the account's billing details and the eraser removes them.
 *
 * Fails on 2.0.0: there is no section, and no shared exporter or eraser.
 *
 * Run: wp eval-file tests/test-billing-profile-shared.php
 *
 * @package WPSellServices
 */

use WPSellServices\Admin\BillingDetailsSection;
use WPSellServices\Privacy\PersonalData;

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$user_id = wp_insert_user(
	array(
		'user_login' => 'qa_billing_' . wp_generate_password( 6, false ),
		'user_email' => 'qa-billing-' . wp_generate_password( 6, false ) . '@example.test',
		'user_pass'  => wp_generate_password(),
	)
);
if ( is_wp_error( $user_id ) ) {
	echo 'SKIP  could not create a user: ' . esc_html( $user_id->get_error_message() ) . "\n";
	return;
}

try {
	wp_set_current_user( 1 );
	$user = get_userdata( $user_id );

	// 1. One section.
	ob_start();
	BillingDetailsSection::render( $user );
	$first = (string) ob_get_clean();
	ob_start();
	BillingDetailsSection::render( $user );
	$second = (string) ob_get_clean();
	$check( 'the section draws once, with the shared nonce', 1 === substr_count( $first, 'Billing details' ) && false !== strpos( $first, '_wbcom_billing_nonce' ) && '' === $second );
	$check( 'it offers the tax number and, without WooCommerce, the address', false !== strpos( $first, 'name="billing_gst"' ) && ( class_exists( 'WooCommerce' ) || false !== strpos( $first, 'name="billing_city"' ) ) );

	// 2. Save: refused without the nonce, then saved once.
	$_POST = array( 'billing_gst' => 'NO-NONCE' );
	BillingDetailsSection::save( $user_id );
	$check( 'without the nonce nothing is saved', '' === get_user_meta( $user_id, 'billing_gst', true ) );
	$_POST = array(
		BillingDetailsSection::NONCE_FIELD => wp_create_nonce( BillingDetailsSection::SHARED_SECTION ),
		'billing_gst'                       => 'DE123456789',
		'billing_company'                   => 'QA GmbH',
		'billing_country'                   => 'de',
		'billing_city'                      => 'Berlin',
	);
	BillingDetailsSection::save( $user_id );
	$_POST['billing_gst'] = 'SECOND-SAVE';
	BillingDetailsSection::save( $user_id );
	$check( 'saved with the nonce, every field, country upper-cased', 'DE123456789' === get_user_meta( $user_id, 'billing_gst', true ) && 'DE' === get_user_meta( $user_id, 'billing_country', true ) && ( class_exists( 'WooCommerce' ) || 'Berlin' === get_user_meta( $user_id, 'billing_city', true ) ) );
	$check( 'a second save in the same request (another plugin\'s hook) does nothing', 'DE123456789' === get_user_meta( $user_id, 'billing_gst', true ) );

	// 3. Shared exporter and eraser.
	$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
	$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
	$check( 'exporter and eraser are registered under wbcom-billing-profile', isset( $exporters[ PersonalData::SHARED_BILLING_ID ], $erasers[ PersonalData::SHARED_BILLING_ID ] ) );
	$privacy = new PersonalData();
	$export  = $privacy->export_billing_profile( $user->user_email );
	$values  = wp_list_pluck( $export['data'][0]['data'] ?? array(), 'value' );
	$check( 'the export lists the account\'s billing details', in_array( 'DE123456789', $values, true ) && in_array( 'QA GmbH', $values, true ), wp_json_encode( $values ) );
	$erase = $privacy->erase_billing_profile( $user->user_email );
	$check( 'the eraser removes them', $erase['items_removed'] && '' === get_user_meta( $user_id, 'billing_gst', true ) && '' === get_user_meta( $user_id, 'billing_company', true ) );

	// A state left from another country is dropped on save (it would pick the wrong tax rule); a real one is kept.
	wpss_save_billing_address( $user_id, array( 'billing_country' => 'CA', 'billing_state' => 'BC' ), true );
	$kept = get_user_meta( $user_id, 'billing_state', true );
	wpss_save_billing_address( $user_id, array( 'billing_country' => 'US', 'billing_state' => 'BC' ), true );
	$check( 'state: CA/BC kept; BC with the country changed to US is dropped', 'BC' === $kept && '' === get_user_meta( $user_id, 'billing_state', true ), $kept . '|' . get_user_meta( $user_id, 'billing_state', true ) );
	wpss_save_billing_address( $user_id, array( 'billing_country' => 'FR', 'billing_state' => 'Normandie' ), true );
	$check( 'state: free text kept for a country with no known states', 'Normandie' === get_user_meta( $user_id, 'billing_state', true ) );
} finally {
	$_POST = array();
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $user_id );
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
