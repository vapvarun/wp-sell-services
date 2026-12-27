<?php
/**
 * Small promises the screens make: no setting that does nothing, the payment method the buyer chose,
 * no protection claim for offline money, and the same application questions wherever a member applies.
 *
 * Run: wp eval-file tests/test-settings-and-wording-2-1-1.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $got ? '' : " (got {$got})" ) . "\n";
	$fails += $ok ? 0 : 1;
};
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'send_auth_cookies', '__return_false' );
global $wpdb;
$f = wpss_test_fixtures();

foreach ( wpss()->get_payment_gateways() as $id => $gateway ) {
	$check( "{$id} has no fee setting", ! array_intersect( array( 'pass_fees_to_buyer', 'gateway_fee_percent', 'gateway_fee_fixed' ), array_keys( $gateway->get_settings_fields() ) ) );
}

// The buyer chose Bank Transfer.
$id   = ( $f->order )( array( 'payment_method' => 'offline', 'payment_status' => 'pending', 'status' => 'pending_payment', 'meta' => wp_json_encode( array( 'offline_method' => array( 'id' => 'bank', 'label' => 'Bank Transfer' ) ) ) ) );
$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpss_orders WHERE id = %d", $id ) );
$check( 'an order names the method the buyer chose', 'Bank Transfer' === wpss_get_payment_method_label( 'offline', wpss_get_order( $id ) ) );
$check( 'so does a list row', str_contains( wpss_get_payment_status_label( 'pending', false, 'offline', $row ), 'Bank Transfer' ) );
$check( 'an old order without one keeps the group name', wpss_get_payment_method_label( 'offline' ) === wpss_get_payment_method_label( 'offline', (object) array( 'meta' => null ) ) );
ob_start();
wpss_get_template_part( 'order/payment', '', array( 'wpss_order' => wpss_get_order( $id ) ) );
$check( 'the order page shows it', str_contains( (string) ob_get_clean(), 'Bank Transfer' ) );

foreach ( array( true, false ) as $manual ) {
	ob_start();
	wpss_get_template( 'checkout/summary.php', array( 'wpss_lines' => array(), 'wpss_total' => 10.0, 'wpss_manual' => $manual ) );
	$check( $manual ? 'offline first: no protection claim' : 'paid here: the claim shows', $manual === str_contains( (string) ob_get_clean(), 'class="wpss-co-trust" hidden' ) );
}

// The seller opens the checkout of their own service.
$service = ( $f->service )();
update_post_meta( $service, '_wpss_packages', array( array( 'name' => 'Basic', 'price' => 50, 'delivery_days' => 3, 'revisions' => 1 ) ) );
$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $service ) ); // Past the publish checks, which are not under test.
clean_post_cache( $service );
$form = new ReflectionMethod( \WPSellServices\Integrations\Standalone\StandaloneCheckoutProvider::class, 'render_checkout_form' );
$page = static function ( int $user ) use ( $form, $service ): string {
	wp_set_current_user( $user );
	ob_start();
	$form->invoke( ( new ReflectionClass( \WPSellServices\Integrations\Standalone\StandaloneCheckoutProvider::class ) )->newInstanceWithoutConstructor(), wpss_get_service( $service ) );
	return (string) ob_get_clean();
};
$html = $page( $f->vendor );
$check( 'a seller is told on arrival', str_contains( $html, 'You cannot purchase your own service.' ) && ! str_contains( $html, '<form' ) );
$html = $page( $f->buyer );
$check( 'a buyer still gets the form', str_contains( $html, '<form' ), substr( trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) ), 0, 300 ) );

// Application questions.
$ask = true;
add_filter( 'option_wpss_vendor', static function ( $value ) use ( &$ask ) { return array_merge( (array) $value, array( 'application_fields' => $ask, 'vendor_registration' => 'approval', 'verify_email_for_vendors' => false ) ); } );
$public = static function ( int $user ): string { wp_set_current_user( $user ); return do_shortcode( '[wpss_vendor_registration]' ); };
$check( 'the public page asks a member', str_contains( $public( $f->buyer ), 'name="tagline"' ) );
$check( 'and a visitor signing up', str_contains( $public( 0 ), 'name="tagline"' ) );
$sent = array( 'tagline' => 'Logos', 'bio' => 'Ten years of <b>logos</b>' );
$check( 'the answers are kept, cleaned', array( 'tagline' => 'Logos', 'bio' => 'Ten years of logos' ) === wpss_vendor_application( $sent ) );
$check( 'the app is told to ask', true === ( rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/config' ) )->get_data()['vendor_application_fields'] ?? null ) || true === ( rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/settings' ) )->get_data()['vendor_application_fields'] ?? null ) );

$user = \WPSellServices\Frontend\PublicSignup::create_account( array( 'email' => $f->tag . '-applicant@example.test', 'password' => wp_generate_password(), 'display_name' => 'QA applicant', 'intent' => 'vendor', 'application' => wpss_vendor_application( $sent ) ) );
$f->users[] = is_wp_error( $user ) ? 0 : $user;
$profile = $wpdb->get_row( $wpdb->prepare( "SELECT tagline, bio FROM {$wpdb->prefix}wpss_vendor_profiles WHERE user_id = %d", is_wp_error( $user ) ? 0 : $user ), ARRAY_A );
$check( 'the owner sees them on the application', 'Logos' === ( $profile['tagline'] ?? '' ) && 'Ten years of logos' === ( $profile['bio'] ?? '' ), wp_json_encode( $profile ) );

$ask = false;
$check( 'switched off: nobody is asked', ! str_contains( $public( $f->buyer ), 'name="tagline"' ) && array() === wpss_vendor_application( $sent ) );
wp_set_current_user( 0 );

exit( $fails ? 1 : 0 );
