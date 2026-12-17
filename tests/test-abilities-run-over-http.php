<?php
/**
 * The one-outcome abilities run for real over HTTP, through core's wp-abilities/v1 run endpoint.
 *
 * Read-only abilities only, so nothing is written. A buyer lists their own orders and opens one; an
 * unrelated member is refused that order by the route; a guest is refused; a member is refused the
 * admin-only tax report. Proves the ability reaches the route and the route's own permission still holds.
 *
 * Run: wp eval-file tests/test-abilities-run-over-http.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/Factories/SessionCookies.php';

use WPSellServices\Tests\Factories\SessionCookies;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

if ( ! function_exists( 'wp_register_ability' ) ) {
	echo "SKIP  no Abilities API on this WordPress\n";
	return;
}

global $wpdb;
$order = $wpdb->get_row( "SELECT id, customer_id, vendor_id FROM {$wpdb->prefix}wpss_orders WHERE customer_id > 0 AND vendor_id > 0 ORDER BY id DESC LIMIT 1" );
$check( 'an order exists to read', (bool) $order );
$outsider = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID NOT IN (%d, %d) AND ID NOT IN (SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s) ORDER BY ID DESC LIMIT 1", $order->customer_id, $order->vendor_id, $wpdb->prefix . 'capabilities', '%administrator%' ) );

// Runs an ability as a user (0 = guest). Read-only abilities run with GET and input in the query.
$run = static function ( int $user_id, string $ability, array $input = array() ): array {
	$cookies = SessionCookies::for_user( $user_id );
	$headers = array();
	if ( $user_id ) {
		// The REST nonce is tied to the session in the logged-in cookie.
		$_COOKIE[ LOGGED_IN_COOKIE ] = $cookies[1]->value;
		wp_set_current_user( $user_id );
		$headers['X-WP-Nonce'] = wp_create_nonce( 'wp_rest' );
		wp_set_current_user( 0 );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	}
	$url      = add_query_arg( $input ? array( 'input' => $input ) : array(), rest_url( 'wp-abilities/v1/abilities/' . $ability . '/run' ) );
	$response = wp_remote_get( $url, array( 'cookies' => $cookies, 'headers' => $headers, 'timeout' => 30 ) );
	SessionCookies::end( $user_id );
	return array( (int) wp_remote_retrieve_response_code( $response ), json_decode( (string) wp_remote_retrieve_body( $response ), true ) );
};

list( $code, $body ) = $run( (int) $order->customer_id, 'wpss/list-orders', array( 'role' => 'customer' ) );
$ids = array_map( 'intval', array_column( is_array( $body ) ? $body : array(), 'id' ) );
$check( 'the buyer lists their orders', 200 === $code && in_array( (int) $order->id, $ids, true ), "{$code}" );

list( $code, $body ) = $run( (int) $order->customer_id, 'wpss/get-order', array( 'order_id' => (int) $order->id ) );
$check( 'the buyer opens the order', 200 === $code && (int) ( $body['id'] ?? 0 ) === (int) $order->id, "{$code}" );

list( $code ) = $run( $outsider, 'wpss/get-order', array( 'order_id' => (int) $order->id ) );
$check( 'an unrelated member is refused that order', 403 === $code, "user {$outsider}: {$code}" );

list( $code ) = $run( 0, 'wpss/list-orders' );
$check( 'a guest is refused', 401 === $code, "{$code}" );

list( $code ) = $run( (int) $order->customer_id, 'wpss/get-tax-report', array( 'first' => '2026-01-01', 'last' => '2026-12-31' ) );
$check( 'a member is refused the admin-only tax report', 403 === $code, "{$code}" );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
