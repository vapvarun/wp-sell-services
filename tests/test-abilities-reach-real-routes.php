<?php
/**
 * Every Free ability action reaches a REST route that exists.
 *
 * Abilities run through rest_do_request(), so the route's own permission check applies. Two
 * actions named routes that were never registered and always answered rest_no_route:
 * manage-orders "accept" (the route calls it start) and request-withdrawal (/earnings/withdrawals,
 * the route is /withdrawals). manage-orders "cancel" also dropped the reason the route requires.
 *
 * Each request is stopped after it matches a route and before its callback runs: nothing is written.
 *
 * Run: wp eval-file tests/test-abilities-reach-real-routes.php
 *
 * @package WPSellServices
 */

use WPSellServices\Core\AbilitiesRegistrar;

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$seen = array();
$stop = static function ( $response, $handler, WP_REST_Request $request ) use ( &$seen ) {
	$seen[] = array( 'route' => $request->get_route(), 'params' => $request->get_body_params() );
	return new WP_Error( 'qa_stopped', 'stopped before the callback' );
};
add_filter( 'rest_request_before_callbacks', $stop, 10, 3 );

$abilities = new AbilitiesRegistrar();
$run       = static function ( string $method, array $input ) use ( $abilities, &$seen ): array {
	$seen   = array();
	$result = $abilities->$method( $input );
	return array( $result, $seen[0] ?? null );
};

foreach ( array( 'accept', 'deliver', 'complete', 'cancel' ) as $action ) {
	list( $result, $hit ) = $run( 'execute_manage_orders', array( 'action' => $action, 'order_id' => 1, 'reason' => 'QA' ) );
	$check( "manage-orders {$action} reaches a registered route", null !== $hit, is_wp_error( $result ) ? $result->get_error_code() : '' );
}
list( , $hit ) = $run( 'execute_manage_orders', array( 'action' => 'accept', 'order_id' => 1 ) );
$check( '  accept is the start route', null !== $hit && str_ends_with( $hit['route'], '/orders/1/start' ), (string) ( $hit['route'] ?? '' ) );
list( , $hit ) = $run( 'execute_manage_orders', array( 'action' => 'cancel', 'order_id' => 1, 'reason' => 'Buyer asked' ) );
$check( '  cancel carries the reason', 'Buyer asked' === ( $hit['params']['reason'] ?? '' ) );

list( $result, $hit ) = $run( 'execute_request_withdrawal', array( 'amount' => 10 ) );
$check( 'request-withdrawal reaches a registered route', null !== $hit, is_wp_error( $result ) ? $result->get_error_code() : '' );

remove_filter( 'rest_request_before_callbacks', $stop, 10 );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
