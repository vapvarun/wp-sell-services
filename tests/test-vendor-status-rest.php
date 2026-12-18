<?php
/**
 * An admin can approve, reject, suspend and reactivate a vendor over REST.
 *
 * Vendor status changes existed only as the Vendors screen's admin AJAX, so a mobile or external
 * admin client had no way to approve a vendor (Basecamp 10504204854). POST /vendors/{id}/status
 * goes through VendorService::set_status(), the screen's writer, so the same email, in-app notice
 * and audit row follow. Checked: the change and its side effects, the reason travelling with it, a
 * repeated decision staying silent, 404 for a user with no profile, 400 for an unknown status, and
 * 401/403 over HTTP for a guest and for the vendor themselves.
 *
 * Run: wp eval-file tests/test-vendor-status-rest.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/Factories/UserFactory.php';
require_once __DIR__ . '/Factories/SessionCookies.php';

use WPSellServices\Tests\Factories\SessionCookies;
use WPSellServices\Tests\Factories\UserFactory;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;
$suffix = wp_rand( 10000, 99999 );
$vendor = UserFactory::vendor( array( 'user_login' => 'wpss_vs_' . $suffix, 'user_email' => 'wpss_vs_' . $suffix . '@example.test' ) );
$buyer  = UserFactory::customer( array( 'user_login' => 'wpss_vsb_' . $suffix, 'user_email' => 'wpss_vsb_' . $suffix . '@example.test' ) );
$route  = '/wpss/v1/vendors/' . $vendor->ID . '/status';

$mails = array();
$trap  = static function ( $short, $atts ) use ( &$mails ) {
	$mails[] = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $trap, 10, 2 );

$events = array();
$listen = static function ( $id, $status, $from, $reason ) use ( &$events ) {
	$events[] = compact( 'id', 'status', 'from', 'reason' );
};
add_action( 'wpss_vendor_status_updated', $listen, 10, 4 );

$post = static function ( array $body ) use ( $route ) {
	$request = new WP_REST_Request( 'POST', $route );
	$request->set_body_params( $body );
	return rest_do_request( $request );
};

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admins[0] );

$response = $post( array( 'status' => 'suspended', 'reason' => 'Late deliveries' ) );
$check( 'suspend answers 200 with the new and previous status', 200 === $response->get_status() && 'suspended' === ( $response->get_data()['status'] ?? '' ) && 'active' === ( $response->get_data()['previous'] ?? '' ), wp_json_encode( $response->get_data() ) );
$check( '  the vendor is no longer active', ! wpss_is_vendor( $vendor->ID ) );
$check( '  the screen\'s event fires with the reason', 1 === count( $events ) && 'Late deliveries' === $events[0]['reason'] && 'active' === $events[0]['from'] );
$check( '  the vendor is emailed', (bool) array_filter( $mails, static fn( $m ) => str_contains( (string) ( is_array( $m['to'] ) ? implode( ',', $m['to'] ) : $m['to'] ), $vendor->user_email ) ) );
$check( '  an audit row records it', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_audit_log WHERE object_id = %d AND to_value = 'suspended'", $vendor->ID ) ) > 0 );

$events   = array();
$response = $post( array( 'status' => 'suspended' ) );
$check( 'the same decision again changes nothing and fires nothing', 200 === $response->get_status() && array() === $events );

$response = $post( array( 'status' => 'active' ) );
$check( 'reactivate restores vendor access', 200 === $response->get_status() && wpss_is_vendor( $vendor->ID ) );

$response = $post( array( 'status' => 'banished' ) );
$check( 'an unknown status is 400', 400 === $response->get_status() );

$request = new WP_REST_Request( 'POST', '/wpss/v1/vendors/' . $buyer->ID . '/status' );
$request->set_body_params( array( 'status' => 'active' ) );
$check( 'a user with no vendor profile is 404, and is not made a vendor', 404 === rest_do_request( $request )->get_status() && ! wpss_is_vendor( $buyer->ID ) );
wp_set_current_user( 0 );

remove_filter( 'pre_wp_mail', $trap, 10 );
remove_action( 'wpss_vendor_status_updated', $listen, 10 );

// Over HTTP: who may call it.
$http = static function ( int $user ) use ( $route ): int {
	$args = array( 'body' => array( 'status' => 'rejected' ), 'timeout' => 30 );
	if ( $user ) {
		$args['cookies'] = SessionCookies::for_user( $user );
		$nonce_page      = wp_remote_get( admin_url( 'admin-ajax.php?action=rest-nonce' ), array( 'cookies' => $args['cookies'] ) );
		$args['headers'] = array( 'X-WP-Nonce' => trim( (string) wp_remote_retrieve_body( $nonce_page ) ) );
	}
	$code = (int) wp_remote_retrieve_response_code( wp_remote_post( rest_url( ltrim( $route, '/' ) ), $args ) );
	SessionCookies::end( $user );
	return $code;
};
$check( 'a guest is 401', 401 === $http( 0 ) );
$check( 'the vendor themselves is 403', 403 === $http( $vendor->ID ) );
$check( '  and is still active', wpss_is_vendor( $vendor->ID ) );

UserFactory::cleanup();

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
