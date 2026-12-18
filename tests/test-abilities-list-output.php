<?php
/**
 * Every list ability answers a JSON list, empty or not (QA 10618432637).
 *
 * Core's run endpoint prepares the result against the output schema, so an ability that declared
 * 'object' sent an empty list as {}. List abilities (paged input, or 'list' => true) declare 'array'.
 * Each GET ability without an id is run over the abilities REST route as a vendor and as the admin.
 *
 * Run: wp eval-file wp-content/plugins/wp-sell-services/tests/test-abilities-list-output.php
 *
 * @package WPSellServices\Tests
 */

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

$vendor = get_user_by( 'login', 'wpss_vendor_maya' );
if ( ! $vendor || ! function_exists( 'wp_get_abilities' ) ) {
	echo "SKIP no demo vendor or no Abilities API\n";
	return;
}

foreach ( array( (int) $vendor->ID, 1 ) as $user_id ) {
	wp_set_current_user( $user_id );
	foreach ( wp_get_abilities() as $ability ) {
		$route = (string) ( $ability->get_meta()['wpss_route'] ?? '' );
		if ( 0 !== strpos( $ability->get_name(), 'wpss/' ) || 0 !== strpos( $route, 'GET ' ) || false !== strpos( $route, '{' ) ) {
			continue;
		}
		// What the REST route itself answers decides: a list there must stay a list here.
		$direct  = \WPSellServices\Core\AbilitiesRegistrar::dispatch_route( $route, array() );
		$is_list = is_array( $direct ) && array_is_list( $direct );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $ability->get_name() . '/run' ) );
		if ( $response->is_error() ) {
			continue; // Admin-only or needs input: covered by the abilities walk, not this shape check.
		}
		$json  = wp_json_encode( $response->get_data() );
		$label = $ability->get_name() . ' as user ' . $user_id;
		if ( $is_list ) {
			$check( $label . ' is a JSON list' . ( $direct ? '' : ' (empty)' ), '[' === $json[0] );
		} else {
			$check( $label . ' is a JSON object', '{' === $json[0] );
		}
	}
}

wp_set_current_user( 0 );
echo $fails ? "FAILED: {$fails}\n" : "ALL PASS\n";
