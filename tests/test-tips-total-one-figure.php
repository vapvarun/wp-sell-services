<?php
/**
 * A vendor's tips total is one figure: completed tips less the tips that were refunded, the same from the
 * service and from REST (money uniformity audit #13, 2.1.0).
 *
 * Run: wp eval-file tests/test-tips-total-one-figure.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\TippingService;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

global $wpdb;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$f      = wpss_test_fixtures();
$ledger = $wpdb->prefix . 'wpss_wallet_transactions';
$row    = static function ( string $type, float $amount, int $ref, string $status = 'completed' ) use ( $wpdb, $ledger, $f ): void {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->insert(
		$ledger,
		array(
			'user_id'        => $f->vendor,
			'type'           => $type,
			'amount'         => $amount,
			'balance_after'  => 0,
			'currency'       => wpss_get_currency(),
			'description'    => 'qa tips',
			'reference_type' => 'order',
			'reference_id'   => $ref,
			'status'         => $status,
			'created_at'     => current_time( 'mysql', true ),
		)
	);
};

try {
	$row( 'tip', 10.00, 990001 );
	$row( 'tip', 5.00, 990002 );
	$row( 'order_reversal', -5.00, 990002 ); // The 5.00 tip was refunded.
	$row( 'tip', 3.00, 990003, 'pending' );  // Not completed.
	$row( 'order_reversal', -40.00, 990004 ); // A reversal of a service order, not a tip.

	$service = ( new TippingService() )->get_vendor_tips_total( $f->vendor );
	$check( 'the service total is 10.00 (refunded and pending tips left out, a service reversal untouched)', wpss_amounts_match( $service, 10.0 ), (string) $service );

	// Tipping is off unless an extension (Pro) turns it on, and its routes register only then: turn it on and
	// rebuild the REST server so this runs on a Free-only install too.
	add_filter( 'wpss_tipping_enabled', '__return_true' );
	$GLOBALS['wp_rest_server'] = null;
	wp_set_current_user( $f->vendor );
	$req = new WP_REST_Request( 'GET', '/wpss/v1/vendors/' . $f->vendor . '/tips/total' );
	$res = rest_do_request( $req );
	remove_filter( 'wpss_tipping_enabled', '__return_true' );
	$api = $res->get_data();
	$check( 'REST reports the same 10.00', 200 === $res->get_status() && wpss_amounts_match( (float) ( $api['total_amount'] ?? -1 ), $service ), $res->get_status() . ' ' . wp_json_encode( $api ) );
	wp_set_current_user( 0 );
} finally {
	$wpdb->delete( $ledger, array( 'user_id' => $f->vendor, 'description' => 'qa tips' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
