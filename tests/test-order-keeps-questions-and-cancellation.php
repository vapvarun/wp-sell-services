<?php
/**
 * An order keeps the questions the buyer answered, and the API says why a cancellation was asked for.
 *
 * Run: wp eval-file tests/test-order-keeps-questions-and-cancellation.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\OrderService;
use WPSellServices\Services\RequirementsService;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $got ? '' : " (got {$got})" ) . "\n";
	$fails += $ok ? 0 : 1;
};
add_filter( 'pre_wp_mail', '__return_true' );

$f       = wpss_test_fixtures();
$service = ( $f->service )();
$ask     = static fn( string ...$labels ) => wpss_save_service_requirements( $service, array_map( static fn( $l, $i ) => array( 'id' => "q{$i}", 'label' => $l, 'type' => 'text', 'required' => true ), $labels, array_keys( $labels ) ) );
$get     = static function ( int $user, string $path ) {
	wp_set_current_user( $user );
	return rest_do_request( new WP_REST_Request( 'GET', "/wpss/v1/{$path}" ) )->get_data();
};
$page = static function ( int $order_id ): string {
	ob_start();
	wpss_get_template_part( 'order/requirements', '', array( 'wpss_order' => wpss_get_order( $order_id ), 'wpss_viewer' => 'admin' ) );
	return (string) ob_get_clean();
};

$ask( 'Is it a translation?', 'What is the deadline?' );
$paid = array( 'service_id' => $service, 'status' => 'pending_requirements', 'payment_status' => 'paid', 'paid_at' => current_time( 'mysql', true ) );
$id   = ( $f->order )( $paid );
$old  = ( $f->order )( $paid );
$res  = ( new RequirementsService() )->submit( $id, array( 'q0' => 'Yes', 'q1' => 'Friday' ) );
$check( 'the buyer answers and the order starts', $res['success'] && 'in_progress' === wpss_get_order( $id )->status, wp_json_encode( $res ) );

// The seller rewords the first question and removes the second.
$ask( 'Which language is it?' );
$html = $page( $id );
$check( 'the order still shows the question that was answered', str_contains( $html, 'Is it a translation?' ) && ! str_contains( $html, 'Which language is it?' ) );
$check( 'a removed question keeps its wording and answer', str_contains( $html, 'What is the deadline?' ) && str_contains( $html, 'Friday' ) );
$labels = wp_list_pluck( $get( $f->vendor, "orders/{$id}/requirements" )['template'], 'label' );
$check( 'the API gives the same questions', array( 'Is it a translation?', 'What is the deadline?' ) === $labels, wp_json_encode( $labels ) );
$labels = wp_list_pluck( $get( $f->buyer, "orders/{$old}/requirements" )['template'], 'label' );
$check( 'an order not answered yet asks the new question', array( 'Which language is it?' ) === $labels, wp_json_encode( $labels ) );

$check( 'no cancellation asked for is null', array_key_exists( 'cancellation_request', $get( $f->vendor, "orders/{$id}" ) ) && null === $get( $f->vendor, "orders/{$id}" )['cancellation_request'] );
$res = ( new OrderService() )->request_cancellation( $id, $f->buyer, 'other', 'I changed the plan' );
$check( 'the buyer asks to cancel', $res['success'], wp_json_encode( $res ) );
foreach ( array( 'vendor', 'buyer' ) as $who ) {
	$got = $get( $f->$who, "orders/{$id}" )['cancellation_request'] ?? array();
	$check( "the {$who} reads the reason and details in the API", 'other' === ( $got['reason'] ?? '' ) && 'Other' === ( $got['reason_label'] ?? '' ) && 'I changed the plan' === ( $got['details'] ?? '' ) && $f->buyer === ( $got['requested_by'] ?? 0 ) && ! empty( $got['requested_at'] ), wp_json_encode( $got ) );
}
$timeline = $get( $f->vendor, "orders/{$id}/timeline" );
$check( 'the timeline has the request and its reason', str_contains( (string) wp_json_encode( $timeline ), 'Cancellation requested: Other' ), substr( (string) wp_json_encode( $timeline ), 0, 300 ) );
$check( 'the questions survive the status changes', 2 === count( wpss_get_order( $id )->meta['requirement_questions'] ?? array() ) );
wp_set_current_user( 0 );

exit( $fails ? 1 : 0 );
