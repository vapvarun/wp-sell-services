<?php
/**
 * REST /earnings/summary carries the dashboard's "Clearing from open orders" figure
 * (pending_clearance) from the same EarningsService::get_summary() (Basecamp 10618432898).
 *
 * Run: wp eval-file wp-content/plugins/wp-sell-services/tests/test-earnings-rest-pending-clearance.php
 *
 * @package WPSellServices\Tests
 */

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

$vendor = get_user_by( 'login', 'wpss_vendor_maya' );
if ( ! $vendor ) {
	echo "SKIP no demo vendor\n";
	return;
}
wp_set_current_user( $vendor->ID );

$summary  = ( new \WPSellServices\Services\EarningsService() )->get_summary( $vendor->ID );
$currency = wpss_get_currency();
$data     = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/earnings/summary' ) )->get_data();

$check( 'REST summary has pending_clearance', array_key_exists( 'pending_clearance', $data ) );
$check( 'REST summary has pending_clearance_minor', array_key_exists( 'pending_clearance_minor', $data ) );
$check(
	'pending_clearance_minor equals the dashboard figure',
	( $data['pending_clearance_minor'] ?? null ) === wpss_amount_to_minor_units( (float) $summary['pending_clearance'], $currency )
);
$check( 'pending_clearance is the minor value in major units', abs( (float) ( $data['pending_clearance'] ?? -1 ) - wpss_amount_from_minor_units( (int) ( $data['pending_clearance_minor'] ?? 0 ), $currency ) ) < 0.0001 );

wp_set_current_user( 0 );
echo $fails ? "FAILED: {$fails}\n" : "ALL PASS\n";
