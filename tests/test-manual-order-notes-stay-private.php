<?php
/**
 * "Admin notes" of a manual order stay with administrators. They were posted in the order conversation.
 *
 * Run: wp eval-file tests/test-manual-order-notes-stay-private.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

global $wpdb;
$check = static function ( string $label, bool $ok ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
};
$f       = wpss_test_fixtures();
$service = ( $f->service )( 'publish' );
$sample  = \WPSellServices\Models\ServiceOrder::find( ( $f->order )( array( 'service_id' => $service ) ) );
$secret  = 'qa private remark ' . wp_rand( 1000, 99999 );

add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', static fn() => static function () { throw new RuntimeException( 'done' ); } );
wp_set_current_user( 1 );
$_POST    = array( 'nonce' => wp_create_nonce( 'wpss_create_manual_order' ), 'service_id' => $service, 'customer_id' => $sample->customer_id, 'subtotal' => '40', 'status' => 'in_progress', 'payment_status' => 'paid', 'notes' => $secret );
$_REQUEST = $_POST;
ob_start();
try {
	( new WPSellServices\Admin\Pages\ManualOrderPage() )->handle_create_order();
} catch ( RuntimeException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
}
$id = (int) ( json_decode( (string) ob_get_clean(), true )['data']['order_id'] ?? 0 );
$check( 'the order is created', $id > 0 );

$order = \WPSellServices\Models\ServiceOrder::find( $id );
$check( 'the note is kept on the order for administrators', $secret === ( $order->get_admin_notes()[0]['content'] ?? '' ) );
$seen = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_messages WHERE content LIKE %s", '%' . $wpdb->esc_like( $secret ) . '%' ) );
$check( 'nobody reads it in the conversation', 0 === $seen );
foreach ( array( (int) $order->customer_id, (int) $order->vendor_id ) as $member ) {
	wp_set_current_user( $member );
	$check( 'the app does not send it to user ' . $member, ! str_contains( (string) wp_json_encode( rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/orders/' . $id ) )->get_data() ), $secret ) );
}

$wpdb->query( $wpdb->prepare( "DELETE m FROM {$wpdb->prefix}wpss_messages m JOIN {$wpdb->prefix}wpss_conversations c ON c.id = m.conversation_id WHERE c.order_id = %d", $id ) );
$wpdb->delete( $wpdb->prefix . 'wpss_conversations', array( 'order_id' => $id ) );
$wpdb->delete( $wpdb->prefix . 'wpss_orders', array( 'id' => $id ) );
echo "done\n";
