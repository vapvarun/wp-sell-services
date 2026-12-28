<?php
/**
 * The on-time rate looks at the day the seller delivered, and every screen reads the same number.
 *
 * It compared the due date with the day the buyer accepted, so work delivered in time and accepted later lowered the
 * seller level, and three copies of the rule counted different orders.
 *
 * Run: wp eval-file tests/test-on-time-rate-counts-the-delivery.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
$fails = 0;
$check = static function ( string $label, bool $ok, string $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : "FAIL  ({$got}) " ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

$f     = wpss_test_fixtures();
$day   = static fn( int $n ) => gmdate( 'Y-m-d H:i:s', time() + $n * DAY_IN_SECONDS );
$order = static fn( array $more ) => ( $f->order )( $more + array( 'status' => 'completed', 'completed_at' => $day( -1 ), 'delivery_deadline' => $day( -3 ) ) );
$sent  = static fn( int $id, int $n ) => $wpdb->insert( $wpdb->prefix . 'wpss_deliveries', array( 'order_id' => $id, 'vendor_id' => $f->vendor, 'message' => 'x', 'created_at' => $day( $n ) ) );
$rates = static function () use ( $f, $wpdb ): array {
	$repo = new \WPSellServices\Database\Repositories\VendorProfileRepository();
	$repo->update_stats( $f->vendor );
	wp_set_current_user( $f->vendor );
	return array(
		'page'  => round( (float) $wpdb->get_var( $wpdb->prepare( "SELECT on_time_delivery_rate FROM {$wpdb->prefix}wpss_vendor_profiles WHERE user_id = %d", $f->vendor ) ), 1 ),
		'level' => round( (float) ( new \WPSellServices\Services\SellerLevelService() )->get_vendor_stats( $f->vendor )->delivery_rate, 1 ),
		'rest'  => round( (float) ( rest_do_request( new WP_REST_Request( 'GET', "/wpss/v1/vendors/{$f->vendor}/stats" ) )->get_data()['on_time_rate'] ?? -1 ), 1 ),
	);
};
$all = static fn( float $want, string $label ) => $check( $label, array( 'page' => $want, 'level' => $want, 'rest' => $want ) === $rates(), wp_json_encode( $rates() ) );

$ids = array();
$all( 0.0, 'nothing completed yet: 0' );

$ids[] = $order( array( 'delivery_deadline' => null ) );
$all( 100.0, 'an order without a due date is not counted as late' );

$ids[] = $a = $order( array() );
$sent( $a, -4 );
$all( 100.0, 'delivered in time, accepted after the due date: on time' );

$ids[] = $b = $order( array() );
$sent( $b, -5 );
$sent( $b, -2 );
$all( 50.0, 'after a change request the last delivery counts: late here' );

$project = $order( array( 'platform' => 'request', 'total' => 0, 'delivery_deadline' => $day( -20 ) ) );
$order( array( 'platform' => 'milestone', 'platform_order_id' => $project, 'meta' => wp_json_encode( array( 'submitted_at' => $day( -4 ) ) ) ) );
$order( array( 'platform' => 'milestone', 'platform_order_id' => $project, 'meta' => wp_json_encode( array( 'submitted_at' => $day( -4 ) ) ) ) );
$order( array( 'platform' => 'tip', 'platform_order_id' => $a, 'delivery_deadline' => $day( -20 ) ) );
$all( 75.0, 'phases count by their own delivery; the project itself and a tip do not' );

foreach ( $ids as $id ) {
	$wpdb->delete( $wpdb->prefix . 'wpss_deliveries', array( 'order_id' => $id ) );
}

exit( $fails ? 1 : 0 );
