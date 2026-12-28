<?php
/**
 * A buyer request stays open through its last day, invents no delivery time, and its order asks to confirm the brief.
 *
 * Run: wp eval-file tests/test-request-form-says-what-it-means.php
 *
 * @package WPSellServices
 */

use WPSellServices\Models\ServiceOrder;
use WPSellServices\Services\BuyerRequestService;
use WPSellServices\Services\EmailService;
use WPSellServices\Services\NotificationService;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

$check = static function ( string $label, bool $ok, string $got = '' ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $got ? '' : " - got {$got}" ) . "\n";
};
$f     = wpss_test_fixtures();
$mails = array();
add_filter( 'pre_option_timezone_string', static fn() => 'Asia/Tokyo' );
add_filter(
	'pre_wp_mail',
	static function ( $done, array $mail ) use ( &$mails ) {
		$mails[] = $mail['subject'] . html_entity_decode( $mail['message'] );
		return true;
	},
	10,
	2
);
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', static fn() => static function () { throw new Exception( 'died' ); } );
wp_set_current_user( $f->buyer );
$last = wpss_date_label( time() + 3 * DAY_IN_SECONDS, '', 'Y-m-d' );
$end  = wpss_datetime_input_to_utc( $last . ' 23:59:59' );

// The dashboard form.
$_POST    = array( 'title' => 'QA open until', 'description' => 'QA', 'deadline' => $last, 'wpss_request_nonce' => wp_create_nonce( 'wpss_post_request' ) );
$_REQUEST = $_POST;
ob_start();
try {
	( new ReflectionClass( \WPSellServices\Frontend\AjaxHandlers::class ) )->newInstanceWithoutConstructor()->post_request();
} catch ( Exception $e ) {
	unset( $e );
}
$id = (int) ( json_decode( (string) ob_get_clean(), true )['data']['request_id'] ?? 0 );
$f->posts[] = $id;
$check( 'the form keeps the request open through the chosen day', get_post_meta( $id, '_wpss_expires_at', true ) === $end, (string) get_post_meta( $id, '_wpss_expires_at', true ) );
$check( 'the form stores no delivery time the buyer never gave', 0 === (int) get_post_meta( $id, '_wpss_delivery_days', true ), (string) get_post_meta( $id, '_wpss_delivery_days', true ) );
$check( 'the edit form gets the same day back', substr( wpss_datetime_local_input( BuyerRequestService::get_expires_at( $id ) ), 0, 10 ) === $last );

// REST: a date is a whole day, a time stays that time.
$api = new WP_REST_Request( 'POST', '/wpss/v1/buyer-requests' );
$api->set_body_params( array( 'title' => 'QA', 'description' => 'QA', 'deadline' => $last ) );
$made       = (int) ( rest_do_request( $api )->get_data()['data']['id'] ?? 0 );
$f->posts[] = $made;
$check( 'REST: a date alone means the whole day', $made && BuyerRequestService::get_expires_at( $made ) === $end );
$api->set_param( 'deadline', $last . 'T10:00:00+00:00' );
$made       = (int) ( rest_do_request( $api )->get_data()['data']['id'] ?? 0 );
$f->posts[] = $made;
$check( 'REST: an exact time is kept', $made && BuyerRequestService::get_expires_at( $made ) === $last . ' 10:00:00' );

// The order that comes from a request.
$brief = array( 'platform' => 'request', 'status' => 'pending_requirements' );
$order = ServiceOrder::find( ( $f->order )( $brief ) );
( new EmailService() )->send_requirements_reminder( $order->id, 1, '' );
$check( 'the reminder asks to confirm the brief', str_contains( (string) end( $mails ), 'Confirm your brief' ) && ! str_contains( (string) end( $mails ), 'ubmit your requirements' ) );
$mails = array();
$line  = 'Your request is the brief for this order.';
( new EmailService() )->send_requirements_reminder( $order->id, 1, $line );
$check( '  once, with no sentence about missing requirements', 1 === substr_count( (string) end( $mails ), $line ) && ! str_contains( (string) end( $mails ), 'project requirements' ) );
( new EmailService() )->send_requirements_submitted( $order->id, array(), array() );
$check( 'the seller reads that the brief is confirmed', str_contains( (string) end( $mails ), 'has confirmed the brief' ) && ! preg_match( '/submitted their|View requirements|Requirements received/', (string) end( $mails ) ) );
$mails = array();
( new NotificationService() )->notify_order_created( $order->id );
( new EmailService() )->send_new_order( $order );
$all = implode( '', $mails );
$check( 'the new-order mail says confirm, not submit', str_contains( $all, 'Confirm your brief' ) && ! preg_match( '/submit (your|their) requirements|Submit requirements/', $all ) );
$plain = ServiceOrder::find( ( $f->order )( array( 'status' => 'pending_requirements' ) ) );
$check( 'an order for a service still asks for the requirements', 'Submit requirements' === wpss_brief_action_label( $plain ) );

// "Posted ... ago" is right away from UTC too.
$zone = array( get_option( 'timezone_string' ), get_option( 'gmt_offset' ) );
update_option( 'timezone_string', 'America/New_York' );
$new        = wp_insert_post( array( 'post_type' => 'wpss_request', 'post_status' => 'publish', 'post_title' => 'QA just posted', 'post_author' => $f->buyer ) );
$f->posts[] = $new;
$GLOBALS['post'] = get_post( $new );
setup_postdata( $GLOBALS['post'] );
ob_start();
wpss_get_template_part( 'content', 'request-card' );
$card = (string) ob_get_clean();
wp_reset_postdata();
update_option( 'timezone_string', $zone[0] );
update_option( 'gmt_offset', $zone[1] );
$check( 'a new request says seconds, not hours', (bool) preg_match( '/Posted \d+ (second|minute)s? ago/', $card ), (string) preg_replace( '/.*(Posted[^<]*).*/s', '$1', $card ) );
echo "done\n";
