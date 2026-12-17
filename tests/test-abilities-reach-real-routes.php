<?php
/**
 * Every Free ability, given sample input, sends its route what the route declares.
 *
 * Abilities run through rest_do_request(), so the route's own permission check applies. Several sent
 * a request their route refuses or ignores: manage-orders "accept" and request-withdrawal named routes
 * that do not exist; send-message sent content (route: message); leave-review sent comment (route:
 * review); browse-services sent '' for number filters; create-service and post-buyer-request sent
 * category and budget where the route reads categories and budget_min/max; view-notifications sent
 * unread_only (route: is_read). Each request is stopped after it matches a route and before its
 * callback runs, so nothing is written, and its params are checked against the matched route's args:
 * every required arg present, no key the route does not declare, and each value valid for its arg.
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

$seen = null;
$stop = static function ( $response, $handler, WP_REST_Request $request ) use ( &$seen ) {
	$problems = array();
	$args     = (array) ( $handler['args'] ?? array() );
	$sent     = array_merge( $request->get_query_params(), $request->get_body_params() );
	foreach ( $args as $key => $arg ) {
		if ( ! empty( $arg['required'] ) && null === $request->get_param( $key ) ) {
			$problems[] = "missing required {$key}";
		}
	}
	foreach ( $sent as $key => $value ) {
		if ( ! array_key_exists( $key, $args ) ) {
			$problems[] = "route ignores {$key}";
		} elseif ( true !== rest_validate_request_arg( $value, $request, $key ) ) {
			$problems[] = "invalid {$key}";
		}
	}
	$seen = array( 'route' => $request->get_route(), 'params' => $sent, 'problems' => $problems );
	return new WP_Error( 'qa_stopped', 'stopped before the callback' );
};
add_filter( 'rest_request_before_callbacks', $stop, 10, 3 );

$abilities = new AbilitiesRegistrar();
$cases     = array(
	'browse-services (no filters)'  => array( 'execute_browse_services', array() ),
	'browse-services (price range)' => array( 'execute_browse_services', array( 'min_price' => 5, 'max_price' => 50, 'sort_by' => 'price_low' ) ),
	'view-service'                  => array( 'execute_view_service', array( 'id' => 1 ) ),
	'create-service'                => array( 'execute_create_service', array( 'title' => 'QA', 'description' => 'QA', 'category' => 1, 'packages' => array() ) ),
	'manage-orders list'            => array( 'execute_manage_orders', array( 'action' => 'list' ) ),
	'manage-orders view'            => array( 'execute_manage_orders', array( 'action' => 'view', 'order_id' => 1 ) ),
	'manage-orders accept'          => array( 'execute_manage_orders', array( 'action' => 'accept', 'order_id' => 1 ) ),
	'manage-orders deliver'         => array( 'execute_manage_orders', array( 'action' => 'deliver', 'order_id' => 1, 'message' => 'Done' ) ),
	'manage-orders complete'        => array( 'execute_manage_orders', array( 'action' => 'complete', 'order_id' => 1 ) ),
	'manage-orders cancel'          => array( 'execute_manage_orders', array( 'action' => 'cancel', 'order_id' => 1, 'reason' => 'Buyer asked' ) ),
	'send-message'                  => array( 'execute_send_message', array( 'order_id' => 1, 'message' => 'Hi' ) ),
	'view-earnings'                 => array( 'execute_view_earnings', array() ),
	'request-withdrawal'            => array( 'execute_request_withdrawal', array( 'amount' => 10, 'method' => 'paypal' ) ),
	'post-buyer-request'            => array( 'execute_post_buyer_request', array( 'title' => 'QA', 'description' => 'QA', 'budget' => 100, 'category' => 1 ) ),
	'submit-proposal'               => array( 'execute_submit_proposal', array( 'request_id' => 1, 'price' => 50, 'delivery_days' => 3, 'cover_letter' => 'QA' ) ),
	'leave-review'                  => array( 'execute_leave_review', array( 'order_id' => 1, 'rating' => 5, 'comment' => 'Great' ) ),
	'view-notifications (unread)'   => array( 'execute_view_notifications', array( 'unread_only' => true ) ),
	'manage-favorites list'         => array( 'execute_manage_favorites', array( 'action' => 'list' ) ),
	'manage-favorites add'          => array( 'execute_manage_favorites', array( 'action' => 'add', 'service_id' => 1 ) ),
);

foreach ( $cases as $label => list( $method, $input ) ) {
	$seen   = null;
	$result = $abilities->$method( $input );
	if ( null === $seen ) {
		$check( $label, false, 'no route matched: ' . ( is_wp_error( $result ) ? $result->get_error_code() : 'no request' ) );
		continue;
	}
	$check( $label, array() === $seen['problems'], implode( '; ', $seen['problems'] ) );
}

$seen = null;
$abilities->execute_manage_orders( array( 'action' => 'accept', 'order_id' => 1 ) );
$check( 'accept is the start route', null !== $seen && str_ends_with( $seen['route'], '/orders/1/start' ) );
$seen = null;
$abilities->execute_manage_orders( array( 'action' => 'cancel', 'order_id' => 1, 'reason' => 'Buyer asked' ) );
$check( 'cancel carries the reason', 'Buyer asked' === ( $seen['params']['reason'] ?? '' ) );
$seen = null;
$abilities->execute_manage_orders( array( 'action' => 'deliver', 'order_id' => 1, 'message' => 'Files attached' ) );
$check( 'deliver carries the delivery note', 'Files attached' === ( $seen['params']['message'] ?? '' ) );
$seen = null;
$abilities->execute_view_notifications( array( 'unread_only' => true ) );
$check( 'unread_only asks the route for unread rows', array_key_exists( 'is_read', (array) ( $seen['params'] ?? array() ) ) && ! $seen['params']['is_read'] );

// Called through core with no input at all: an ability whose input is all optional must accept it
// (core validates the schema default, else null against type object). Admin, so permission passes.
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
foreach ( wp_get_abilities() as $ability ) {
	$name   = $ability->get_name();
	$schema = $ability->get_input_schema();
	if ( 0 !== strpos( $name, 'wpss/' ) || ! empty( $schema['required'] ) ) {
		continue;
	}
	$result = $ability->execute();
	$check( "{$name} runs with no input", ! ( is_wp_error( $result ) && 'ability_invalid_input' === $result->get_error_code() ), is_wp_error( $result ) ? $result->get_error_message() : '' );
}
wp_set_current_user( 0 );

remove_filter( 'rest_request_before_callbacks', $stop, 10 );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
