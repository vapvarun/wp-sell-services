<?php
/**
 * Two tabs placing the same order at the same moment make one set of orders (Basecamp 10620317934).
 *
 * Run: wp eval-file tests/test-two-tabs-one-order.php
 *
 * Two real processes start together and pause inside order creation, so both would read the cart before either
 * empties it. Doors: the cart checkout paid later, the app's cart route, one service paid later, and a paid cart.
 *
 * @package WPSellServices
 */

use WPSellServices\Checkout\CheckoutIntentService;
use WPSellServices\Integrations\Gateways\OfflineGateway;

require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
$cart = static fn( int $service ): array => array(
	'qa_line' => array( 'service_id' => $service, 'package_id' => 0, 'quantity' => 1, 'addons' => array() ),
);

// The child: one tab. args: door, buyer, service, start time.
if ( isset( $args[3] ) ) {
	list( $door, $buyer, $service, $start ) = $args;
	wp_set_current_user( (int) $buyer );
	add_filter( 'pre_wp_mail', '__return_true' );
	add_filter( 'wpss_check_order_limits', '__return_null' );
	add_filter( 'wpss_pre_create_order', static function ( $data ) {
		usleep( 1200000 );
		return $data;
	} );
	$checkout = new CheckoutIntentService();
	$intent   = 'paid' === $door ? $checkout->resolve( array( 'is_multi_checkout' => true, 'pay_order' => 0 ), (int) $buyer ) : null;
	usleep( (int) max( 0, ( (float) $start - microtime( true ) ) * 1000000 ) );

	if ( 'cart' === $door ) {
		$r = ( new OfflineGateway() )->open_pending_cart_orders( (int) $buyer );
	} elseif ( 'app' === $door ) {
		$r = ( new \WPSellServices\API\CartController() )->checkout( new WP_REST_Request( 'POST' ) );
		$r = is_wp_error( $r ) ? $r : array_column( $r->get_data()['orders'], 'order_id' );
	} elseif ( 'single' === $door ) {
		$r = ( new OfflineGateway() )->create_service_order( (int) $service, 0, 1, array(), 'offline' );
		$r = is_wp_error( $r ) ? $r : array( (int) $r->id );
	} else {
		$r = is_wp_error( $intent ) ? $intent : $checkout->settle( $intent, 'test', 'test_qa_' . wp_generate_uuid4(), $intent->amount, $intent->currency, (int) $buyer );
		$r = is_wp_error( $r ) ? $r : ( empty( $r['success'] ) ? new WP_Error( 'refused', $r['error'] ) : $r['order_ids'] );
	}
	echo 'RESULT ' . wp_json_encode( is_wp_error( $r ) ? $r->get_error_code() : array_map( 'intval', $r ) ) . "\n";
	return;
}

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

require_once ABSPATH . 'wp-admin/includes/user.php';
$tag    = 'qa_tabs_' . strtolower( wp_generate_password( 5, false, false ) );
$vendor = (int) wp_insert_user( array( 'user_login' => $tag . '_v', 'user_pass' => wp_generate_password(), 'user_email' => $tag . '_v@example.test' ) );
$post   = (int) wp_insert_post( array( 'post_type' => 'wpss_service', 'post_title' => $tag, 'post_status' => 'publish', 'post_author' => $vendor ) );
$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $post ) );
update_post_meta( $post, '_wpss_moderation_status', 'approved' );
update_post_meta( $post, '_wpss_packages', array( array( 'name' => 'Basic', 'price' => 50, 'delivery_days' => 3 ) ) );
$doors  = array( 'cart', 'app', 'single', 'paid' );
$buyers = array();
$tabs   = array();
$start  = microtime( true ) + 9;

try {
	foreach ( $doors as $door ) {
		$buyers[ $door ] = (int) wp_insert_user( array( 'user_login' => "{$tag}_{$door}", 'user_pass' => wp_generate_password(), 'user_email' => "{$tag}_{$door}@example.test" ) );
		update_user_meta( $buyers[ $door ], '_wpss_cart', $cart( $post ) );
		foreach ( array( 1, 2 ) as $n ) {
			$pipes = array();
			$proc  = proc_open( array( 'wp', 'eval-file', __FILE__, $door, (string) $buyers[ $door ], (string) $post, (string) $start, '--path=' . ABSPATH ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ), $pipes );
			$tabs[ $door ][ $n ] = array( $proc, $pipes[1] );
		}
	}
	foreach ( $doors as $door ) {
		$got = array();
		foreach ( $tabs[ $door ] as $tab ) {
			$got[] = preg_match( '/^RESULT (.*)$/m', (string) stream_get_contents( $tab[1] ), $m ) ? json_decode( $m[1], true ) : 'no answer';
			proc_close( $tab[0] );
		}
		$rows = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}wpss_orders WHERE customer_id = %d", $buyers[ $door ] ) ) );
		$say  = wp_json_encode( $got ) . ' rows ' . wp_json_encode( $rows );
		$check( "{$door}: two tabs, one order", 1 === count( $rows ), $say );
		if ( 'paid' === $door ) {
			$check( '  the second payment is refused, so the gateway gives it back', in_array( 'refused', $got, true ) && in_array( $rows, $got, true ), $say );
		} else {
			$check( '  and both tabs get that order', array( $rows, $rows ) === $got, $say );
		}
	}
} finally {
	foreach ( $buyers as $buyer ) {
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}wpss_orders WHERE customer_id = %d", $buyer ) ) as $id ) {
			$wpdb->delete( $wpdb->prefix . 'wpss_audit_log', array( 'object_id' => $id, 'object_type' => 'order' ) );
			$wpdb->delete( $wpdb->prefix . 'wpss_order_meta', array( 'order_id' => $id ) );
			$wpdb->delete( $wpdb->prefix . 'wpss_conversations', array( 'order_id' => $id ) );
			$wpdb->delete( $wpdb->prefix . 'wpss_orders', array( 'id' => $id ) );
		}
		$wpdb->delete( $wpdb->prefix . 'wpss_notifications', array( 'user_id' => $buyer ) );
		// The child processes made the shop orders, so they are found by the buyer, before the account goes.
		foreach ( function_exists( 'wc_get_orders' ) ? wc_get_orders( array( 'customer_id' => $buyer, 'limit' => -1 ) ) : array() as $shop_order ) {
			$shop_order->delete( true );
		}
		wp_delete_user( $buyer );
	}
	$wpdb->delete( $wpdb->prefix . 'wpss_notifications', array( 'user_id' => $vendor ) );
	wp_delete_post( $post, true );
	wp_delete_user( $vendor );
}

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
