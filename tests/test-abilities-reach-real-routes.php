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

// Abilities whose input the route names differently ('map'): the translation must reach the route's args.
// Run as an admin so each ability's permission passes; the request still stops before the callback.
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
$cases = array(
	'browse-services (price range)' => array( 'wpss/browse-services', array( 'min_price' => 5, 'max_price' => 50, 'sort_by' => 'price_low' ) ),
	'create-service (one category)' => array( 'wpss/create-service', array( 'title' => 'QA', 'description' => 'QA', 'category' => 1, 'packages' => array() ) ),
	'post-buyer-request (budget)'   => array( 'wpss/post-buyer-request', array( 'title' => 'QA', 'description' => 'QA', 'budget' => 100, 'category' => 1 ) ),
	'leave-review (comment)'        => array( 'wpss/leave-review', array( 'order_id' => 1, 'rating' => 5, 'comment' => 'Great' ) ),
);
foreach ( $cases as $label => list( $name, $input ) ) {
	$seen   = null;
	$result = wp_get_ability( $name )->execute( $input );
	if ( null === $seen ) {
		$check( $label, false, 'no route matched: ' . ( is_wp_error( $result ) ? $result->get_error_code() : 'no request' ) );
		continue;
	}
	$check( $label, array() === $seen['problems'], implode( '; ', $seen['problems'] ) );
}
$seen = null;
wp_get_ability( 'wpss/browse-services' )->execute( array( 'sort_by' => 'price_low' ) );
$check( 'browse-services sends price_low as orderby=price, order=ASC', 'price' === ( $seen['params']['orderby'] ?? '' ) && 'ASC' === ( $seen['params']['order'] ?? '' ) && ! isset( $seen['params']['sort_by'] ) );

$seen = null;
wp_get_ability( 'wpss/view-notifications' )->execute( array( 'unread_only' => true ) );
$check( 'unread_only asks the route for unread rows', array_key_exists( 'is_read', (array) ( $seen['params'] ?? array() ) ) && ! $seen['params']['is_read'] );
wp_set_current_user( 0 );

// One-outcome abilities (Free and Pro, from meta wpss_route): sample input built from each ability's own
// schema, run through core as an admin, so the schema, the ability's permission and the route's args are
// all exercised; the request still stops before the route's callback.
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
$sample = static function ( array $prop ) {
	switch ( $prop['type'] ?? 'string' ) {
		case 'integer':
			return max( 1, (int) ( $prop['minimum'] ?? 1 ) );
		case 'number':
			return 10;
		case 'boolean':
			return true;
		case 'object':
			return array( '1' => 'QA' );
		case 'array':
			return array();
		default:
			return $prop['enum'][0] ?? 'QA';
	}
};
$routed = 0;
foreach ( wp_get_abilities() as $ability ) {
	$route = (string) ( $ability->get_meta()['wpss_route'] ?? '' );
	if ( '' === $route ) {
		continue;
	}
	++$routed;
	$name   = $ability->get_name();
	$schema = $ability->get_input_schema();
	$input  = array();
	foreach ( (array) ( $schema['properties'] ?? array() ) as $key => $prop ) {
		$input[ $key ] = $sample( $prop );
	}
	$seen   = null;
	$result = $ability->execute( $input ?: null );
	list( $verb, $path ) = explode( ' ', $route, 2 );
	$expect = '/wpss/v1/' . preg_replace( '/\{\w+\}/', '1', $path );
	if ( null === $seen ) {
		$check( "{$name}: reaches its route", false, is_wp_error( $result ) ? $result->get_error_code() . ' ' . $result->get_error_message() : 'no request' );
		continue;
	}
	$check( "{$name}: {$verb} {$expect}, params match the route", $expect === $seen['route'] && array() === $seen['problems'], $seen['route'] . ' ' . implode( '; ', $seen['problems'] ) );
	$notes = (array) ( $ability->get_meta()['annotations'] ?? array() );
	$check( "{$name}: annotations are honest", ( 'GET' === $verb ) === ! empty( $notes['readonly'] ) && ! ( ! empty( $notes['readonly'] ) && ! empty( $notes['destructive'] ) ) );
}
$check( 'one-outcome abilities are registered', $routed >= 40, "{$routed} found" );
$check( 'wpss/manage-orders is gone', null === wp_get_ability( 'wpss/manage-orders' ) );
$check( 'wpss/manage-favorites is split into list/add/remove', null === wp_get_ability( 'wpss/manage-favorites' ) && wp_get_ability( 'wpss/add-favorite' ) && wp_get_ability( 'wpss/remove-favorite' ) && wp_get_ability( 'wpss/list-favorites' ) );
$check( 'every Free ability is a route row (one dispatcher)', array() === array_filter( wp_get_abilities(), static fn( $a ) => str_starts_with( $a->get_name(), 'wpss/' ) && 'wpss/analytics-overview' !== $a->get_name() && '' === (string) ( $a->get_meta()['wpss_route'] ?? '' ) ) );

// No ability moves money: none reaches a payment, checkout, tip, refund or payout-approval route.
foreach ( wp_get_abilities() as $ability ) {
	$route = (string) ( $ability->get_meta()['wpss_route'] ?? '' );
	$check( $ability->get_name() . ': moves no money', ! preg_match( '#(^|/)(pay|cart|checkout|tip|mark-paid|refund|retry-refund|assign-refund|resolve|payments)(/|$)#', explode( ' ', $route . ' ' )[1] ) );
}
wp_set_current_user( 0 );

// Called through core with no input at all: an ability whose input is all optional must accept it
// (core validates the schema default, else null against type object). Admin, so permission passes.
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
