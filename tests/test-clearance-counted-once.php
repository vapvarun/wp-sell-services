<?php
/**
 * Money credited but still in its clearance period is in "Total earned so far" and in in_clearance,
 * never also in "Clearing from open orders" (Basecamp 10636920945).
 *
 * Run: wp eval-file tests/test-clearance-counted-once.php
 *
 * The clearance days are set in memory. Every row made here is deleted.
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

global $wpdb;
$check = static function ( string $label, bool $ok, $got = null ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - got ' . wp_json_encode( $got ) ) . "\n";
};

$days = 14;
add_filter( 'option_wpss_payouts', static function ( $value ) use ( &$days ) { return array( 'clearance_days' => $days ) + (array) $value; }, 99 );
add_filter( 'default_option_wpss_payouts', static function () use ( &$days ) { return array( 'clearance_days' => $days ); }, 99 );

$f    = wpss_test_fixtures();
$paid = array( 'payment_status' => 'paid', 'paid_at' => current_time( 'mysql', true ), 'subtotal' => 45, 'total' => 45, 'platform_fee' => 4.5, 'vendor_earnings' => 40.5 );
$done = ( $f->order )( $paid + array( 'status' => 'completed' ) );
( $f->order )( array( 'vendor_earnings' => 20, 'platform_fee' => 25 ) + $paid + array( 'status' => 'in_progress' ) );
$wpdb->insert( $wpdb->prefix . 'wpss_wallet_transactions', array( 'user_id' => $f->vendor, 'type' => 'order_earning', 'amount' => 40.5, 'balance_after' => 40.5, 'currency' => wpss_get_currency(), 'description' => 'QA', 'reference_type' => 'order', 'reference_id' => $done, 'status' => 'completed', 'created_at' => current_time( 'mysql', true ) ) );
register_shutdown_function( static fn() => $wpdb->delete( $wpdb->prefix . 'wpss_wallet_transactions', array( 'user_id' => $f->vendor ) ) );

$read = static function () use ( $f ): array {
	wp_set_current_user( $f->vendor );
	$s = ( new WPSellServices\Services\EarningsService() )->get_summary( $f->vendor );
	$r = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/earnings/summary' ) )->get_data();
	return array( 'earned' => $s['total_earned'], 'open' => $s['pending_clearance'], 'held' => $s['in_clearance'], 'free' => $s['available_balance'], 'rest_open' => $r['pending_clearance'] ?? null, 'rest_held' => $r['in_clearance'] ?? null );
};

$got = $read();
$check( 'earned is the completed order, 40.50', 40.5 === (float) $got['earned'], $got );
$check( 'clearing from open orders is only the open order, 20', 20.0 === (float) $got['open'] && 20.0 === (float) $got['rest_open'], $got );
$check( 'the 40.50 is held for clearance and cannot be withdrawn yet', 40.5 === (float) $got['held'] && 40.5 === (float) $got['rest_held'] && 0.0 === (float) $got['free'], $got );

$days = 0;
$got  = $read();
$check( 'with no clearance days nothing is held and 40.50 is available', 0.0 === (float) $got['held'] && 40.5 === (float) $got['free'] && 20.0 === (float) $got['open'], $got );
