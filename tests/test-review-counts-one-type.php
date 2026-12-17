<?php
/**
 * Star bars, review lists and REST review stats count the same reviews as the rating beside them: approved
 * buyer-to-vendor only (ReviewRepository::rating_stats / rating_breakdown). Also: both start-work doors share
 * one status list, and "Accept & pay %s" is one msgid.
 *
 * Run: wp eval-file tests/test-review-counts-one-type.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;
$table   = $wpdb->prefix . 'wpss_reviews';
$service = (int) $wpdb->get_var( "SELECT r.service_id FROM {$table} r JOIN {$wpdb->posts} p ON p.ID = r.service_id AND p.post_status = 'publish' WHERE r.status = 'approved' AND r.review_type = 'customer_to_vendor' LIMIT 1" );
if ( ! $service ) {
	echo "SKIP  no approved review on this site\n";
	return;
}
$vendor = (int) get_post_field( 'post_author', $service );
$repo   = new \WPSellServices\Database\Repositories\ReviewRepository();

$read = static function () use ( $repo, $service, $vendor ): array {
	$rest = static function ( string $route ): array {
		$response = rest_do_request( new WP_REST_Request( 'GET', $route ) );
		return 200 === $response->get_status() ? (array) $response->get_data() : array( 'error' => $response->get_status() );
	};
	ob_start();
	$GLOBALS['post'] = get_post( $service ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the partial reads get_the_ID().
	setup_postdata( $GLOBALS['post'] );
	require wpss_locate_template( 'partials/service-reviews.php' );
	$html = (string) ob_get_clean();
	wp_reset_postdata();
	preg_match_all( '/class="wpss-review"/', $html, $m );

	return array(
		'bars'        => $repo->rating_breakdown( 'service_id', $service ),
		'list'        => count( $m[0] ),
		'rest_svc'    => wp_array_slice_assoc( $rest( "/wpss/v1/services/{$service}/reviews/summary" ), array( 'total_reviews', 'breakdown' ) ),
		'rest_vendor' => wp_array_slice_assoc( $rest( "/wpss/v1/vendors/{$vendor}/reviews/summary" ), array( 'total_reviews', 'breakdown' ) ),
		'by_service'  => count( $repo->get_by_service( $service, array( 'limit' => 100 ) ) ),
	);
};

$before = $read();
$check( 'both REST summaries answer 200', ! isset( $before['rest_svc']['error'] ) && ! isset( $before['rest_vendor']['error'] ), wp_json_encode( $before ) );
$check( 'bars add up to the headline count', array_sum( $before['bars'] ) === $repo->rating_stats( 'service_id', $service )['count'] );

// A vendor-to-buyer review: no code writes one today, but the counts must not move when one exists.
$wpdb->insert(
	$table,
	array(
		'order_id'    => null,
		'service_id'  => $service,
		'vendor_id'   => $vendor,
		'customer_id' => $vendor,
		'reviewer_id' => $vendor,
		'rating'      => 1,
		'review'      => 'qa other-type row',
		'review_type' => 'vendor_to_customer',
		'status'      => 'approved',
		'created_at'  => gmdate( 'Y-m-d H:i:s' ),
	)
);
$row = (int) $wpdb->insert_id;
try {
	$check( 'other-type row inserted', $row > 0, $wpdb->last_error );
	$after = $read();
	foreach ( $before as $key => $value ) {
		$check( "{$key} unchanged by a vendor-to-buyer review", $value === $after[ $key ], wp_json_encode( array( $value, $after[ $key ] ) ) );
	}
	// The checkout "About the vendor" card reads the one vendor-review reader, which skips this newer row.
	$latest = $repo->get_by_vendor( $vendor, array( 'limit' => 1 ) )[0] ?? null;
	$check( 'the latest review OF the vendor is not the vendor\'s review of a buyer', $latest && 'customer_to_vendor' === $latest->review_type && (int) $latest->id !== $row );
	$co = file_get_contents( dirname( __DIR__ ) . '/src/Integrations/Standalone/StandaloneCheckoutProvider.php' );
	$check( '  and checkout uses that reader, with no review SQL of its own', false !== strpos( $co, '->get_by_vendor( (int) $vendor_id_for_stats' ) && false === strpos( $co, 'wpss_reviews' ) );
} finally {
	$wpdb->delete( $table, array( 'id' => $row ) );
}

// The vendor reviewing the buyer must not use up the buyer's own review of the order.
require_once __DIR__ . '/fixtures.php';
$fx    = wpss_test_fixtures();
$order = ( $fx->order )( array( 'status' => 'completed', 'completed_at' => gmdate( 'Y-m-d H:i:s' ) ) );
$wpdb->insert( $table, array( 'order_id' => $order, 'service_id' => 0, 'vendor_id' => $fx->vendor, 'customer_id' => $fx->buyer, 'reviewer_id' => $fx->vendor, 'rating' => 1, 'review' => 'qa vendor-to-buyer', 'review_type' => 'vendor_to_customer', 'status' => 'approved', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
$prior = get_current_user_id();
wp_set_current_user( $fx->buyer );
$req = new WP_REST_Request( 'POST', "/wpss/v1/orders/{$order}/review" );
$req->set_body_params( array( 'rating' => 5, 'review' => 'qa buyer review after the vendor reviewed me' ) );
$res = rest_do_request( $req );
wp_set_current_user( $prior );
$code = $res->is_error() ? (string) $res->as_error()->get_error_code() : 'ok';
$check( 'the buyer can still review an order the vendor has reviewed', 'ok' === $code, $code . ' ' . wp_json_encode( $res->get_data() ) );
$wpdb->delete( $table, array( 'order_id' => $order ) );
$wpdb->delete( $wpdb->prefix . 'wpss_orders', array( 'id' => $order ) );

// One status list for both start-work doors.
$src = file_get_contents( dirname( __DIR__ ) . '/src/Frontend/AjaxHandlers.php' ) . file_get_contents( dirname( __DIR__ ) . '/src/API/OrdersController.php' );
$check( 'AJAX and REST start-work read OrderService::STARTABLE_STATUSES', 2 === substr_count( $src, 'OrderService::STARTABLE_STATUSES' ) && 2 === substr_count( $src, "do_action( 'wpss_order_started'" ) );

// One msgid.
$out = shell_exec( 'grep -rn "Accept &amp; pay" ' . escapeshellarg( dirname( __DIR__ ) . '/templates' ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/src' ) );
$check( 'no "Accept &amp; pay" msgid left', '' === trim( (string) $out ), (string) $out );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
