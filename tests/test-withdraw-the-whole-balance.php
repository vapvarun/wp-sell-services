<?php
/**
 * A vendor can withdraw exactly what is available. The available balance is a float difference
 * (ledger less pending less clearing), so 0.30 less a pending 0.10 is 0.19999999999999998, and a
 * float compare refused the 0.20 the dashboard showed (money uniformity audit, MR3, 2.1.0).
 *
 * Run: wp eval-file tests/test-withdraw-the-whole-balance.php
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

global $wpdb;
$f           = wpss_test_fixtures();
$withdrawals = $wpdb->prefix . 'wpss_withdrawals';
$ledger      = $wpdb->prefix . 'wpss_wallet_transactions';
$vendor      = $f->vendor;
$service     = new EarningsService();

$settings = static fn( $value ) => array(
	'min_withdrawal'          => 0.1,
	'auto_withdrawal_enabled' => 0,
	'clearance_days'          => 7,
) + (array) $value;
add_filter( 'option_wpss_payouts', $settings );
add_filter( 'default_option_wpss_payouts', $settings );
add_filter( 'pre_wp_mail', '__return_true' );

try {
	// 0.20 earned a month ago, 0.10 earned today and still clearing: 0.30 on the ledger, 0.20 available.
	wpss_insert_ledger_row( array( 'user_id' => $vendor, 'type' => 'credit', 'amount' => 0.20, 'description' => 'QA whole balance', 'reference_type' => 'qa_whole_balance', 'reference_id' => $vendor, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
	wpss_insert_ledger_row( array( 'user_id' => $vendor, 'type' => 'credit', 'amount' => 0.10, 'description' => 'QA whole balance', 'reference_type' => 'qa_whole_balance_2', 'reference_id' => $vendor ) );

	$methods = array_keys( EarningsService::get_withdrawal_methods() );
	$method  = in_array( 'paypal', $methods, true ) ? 'paypal' : (string) reset( $methods );
	$details = array();
	foreach ( EarningsService::get_payout_fields( $method ) as $key => $field ) {
		$details[ $key ] = 'email' === $field['type'] ? 'qa-payout@example.test' : 'QA';
	}
	EarningsService::save_payout_profile( $vendor, $method, $details );

	$left = (float) $service->get_summary( $vendor )['available_balance'];
	$check( 'the dashboard shows 0.20 available', '0.20' === number_format( $left, 2 ), (string) $left );

	$second = $service->request_withdrawal( $vendor, 0.20, $method, $details );
	$check( 'and the vendor can withdraw that 0.20', ! empty( $second['success'] ), ( $second['code'] ?? '' ) . ' ' . ( $second['message'] ?? '' ) );

	$wpdb->delete( $withdrawals, array( 'vendor_id' => $vendor ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$third = $service->request_withdrawal( $vendor, 0.21, $method, $details );
	$check( 'a cent more is refused', empty( $third['success'] ) && 'insufficient_balance' === ( $third['code'] ?? '' ), (string) ( $third['code'] ?? '' ) );
} finally {
	remove_filter( 'option_wpss_payouts', $settings );
	remove_filter( 'default_option_wpss_payouts', $settings );
	$wpdb->delete( $withdrawals, array( 'vendor_id' => $vendor ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->delete( $ledger, array( 'user_id' => $vendor ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
