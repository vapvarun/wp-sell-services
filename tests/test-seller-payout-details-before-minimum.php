<?php
/**
 * A seller below the minimum withdrawal can save where the money goes, and sees no advert for Pro.
 *
 * Run: wp eval-file tests/test-seller-payout-details-before-minimum.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\EarningsService;

require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
$check = static function ( string $label, bool $ok ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
};
add_filter( 'pre_wp_mail', '__return_true' );

$name   = 'dev_min_vendor_' . wp_rand( 1000, 99999 );
$vendor = (int) wp_insert_user( array( 'user_login' => $name, 'user_pass' => wp_generate_password(), 'user_email' => $name . '@example.test', 'role' => 'wpss_vendor' ) );
$wpdb->insert( $wpdb->prefix . 'wpss_vendor_profiles', array( 'user_id' => $vendor, 'display_name' => $name, 'status' => 'active' ) );
$earn = static function ( float $amount ) use ( $vendor ) {
	wpss_insert_ledger_row( array( 'user_id' => $vendor, 'type' => 'order_earning', 'amount' => $amount, 'balance_after' => $amount, 'currency' => wpss_get_currency(), 'description' => 'seed', 'reference_type' => 'dev_min_seed', 'reference_id' => wp_rand( 1, 9999999 ), 'status' => 'completed', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS ) ) );
};
$render = static function () use ( $vendor ): string {
	$user_id = $vendor;
	ob_start();
	require WPSS_PLUGIN_DIR . 'templates/dashboard/sections/earnings.php';
	return (string) ob_get_clean();
};
register_shutdown_function(
	static function () use ( $wpdb, $vendor ) {
		$wpdb->delete( $wpdb->prefix . 'wpss_vendor_profiles', array( 'user_id' => $vendor ) );
		$wpdb->delete( $wpdb->prefix . 'wpss_wallet_transactions', array( 'user_id' => $vendor ) );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $vendor );
	}
);
wp_set_current_user( $vendor );

$min = (float) EarningsService::get_min_withdrawal_amount();
$earn( $min - 1 );
$html = $render();
$check( 'below the minimum there is a payout form', str_contains( $html, 'id="wpss-payout-form"' ) );
$check( '"Set up payouts" leads to it', str_contains( $html, 'href="#wpss-payout-form"' ) );
$check( 'the withdrawal request stays closed', ! str_contains( $html, 'id="wpss-withdrawal-form"' ) );

$request = new WP_REST_Request( 'PUT', '/wpss/v1/withdrawals/profile' );
$request->set_param( 'method', 'paypal' );
$request->set_param( 'details', array( 'email' => 'pay@example.test' ) );
$check( 'the details are saved', 200 === rest_do_request( $request )->get_status() );

$earn( 5 );
$html = $render();
$check( 'at the minimum the request form opens, once', str_contains( $html, 'id="wpss-withdrawal-form"' ) && ! str_contains( $html, 'id="wpss-payout-form"' ) && 1 === substr_count( $html, 'id="withdrawal_method"' ) );
$check( 'with the saved method and address filled in', (bool) preg_match( '/value="paypal"\s+selected/', $html ) && str_contains( $html, 'pay@example.test' ) );

$advert = static function (): string {
	$teaser = ( new ReflectionClass( \WPSellServices\Admin\ProTeaser::class ) )->newInstanceWithoutConstructor();
	ob_start();
	$teaser->render_section_teasers( 'create', get_current_user_id() );
	return (string) ob_get_clean();
};
$check( 'a seller sees no advert', '' === $advert() );
wp_set_current_user( 1 );
$check( 'an administrator still does', str_contains( $advert(), 'wpss-pro-teaser' ) );

echo "done\n";
