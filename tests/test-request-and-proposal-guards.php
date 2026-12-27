<?php
/**
 * Buyer requests and proposals refuse what neither side agreed to.
 *
 * Run: wp eval-file tests/test-request-and-proposal-guards.php
 *
 * - A price changed after the buyer saw it is a 409 with the new price, not an order at that price.
 * - A budget below zero or upside down is a 400. No maximum stays allowed.
 * - An expired request opens again with a later date, and only then. A hired one never does.
 * - An unknown contract type is a 400 naming the valid ones, never a silent fixed price.
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

use WPSellServices\Services\BuyerRequestService;
use WPSellServices\Services\ProposalService;

$check = static function ( string $label, bool $ok, string $detail = '' ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
};

global $wpdb;
$buyer  = wpss_test_fixture_user( 'buyer' );
$seller = wpss_test_fixture_user( 'vendor' );
if ( ! $buyer || ! $seller ) {
	echo "SKIP  no seeded buyer and vendor on this site\n";
	return;
}

add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'wpss_rate_limits', static fn( $limits ) => array( 'requests' => 1000 ) + $limits ); // The subject is the guards; a second run within a minute must not hit the limit.
$orders   = $wpdb->prefix . 'wpss_orders';
$mark     = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$orders}" ); // phpcs:ignore WordPress.DB
$requests = new BuyerRequestService();
$made     = array();

$call = static function ( int $user, string $method, string $path, array $body = array() ) {
	wp_set_current_user( $user );
	$req = new WP_REST_Request( $method, '/wpss/v1/' . $path );
	$req->set_body_params( $body );
	return rest_do_request( $req );
};
$post = static function ( array $over = array() ) use ( $call, $buyer, &$made ) {
	$res = $call( $buyer, 'POST', 'buyer-requests', $over + array( 'title' => 'QA guards', 'description' => 'QA guards text' ) );
	$id  = (int) ( $res->get_data()['data']['id'] ?? 0 );
	if ( $id ) {
		$made[] = $id;
	}
	return array( $res->get_status(), $id );
};
$state = static fn( int $id ) => (string) get_post_meta( $id, '_wpss_status', true );

try {
	// Budget.
	$check( 'budget below zero is refused', 400 === $post( array( 'budget_min' => -50, 'budget_max' => -10 ) )[0] );
	$check( 'minimum above maximum is refused', 400 === $post( array( 'budget_min' => 500, 'budget_max' => 100 ) )[0] );
	$check( 'a minimum with no maximum is allowed', 201 === $post( array( 'budget_min' => 100, 'budget_max' => 0 ) )[0] );
	list( $code, $id ) = $post( array( 'budget_min' => 100, 'budget_max' => 200 ) );
	$check( 'a normal budget is allowed', 201 === $code );
	$check( 'an edit of one side is checked against the other', 400 === $call( $buyer, 'PUT', "buyer-requests/{$id}", array( 'budget_min' => 300 ) )->get_status() && 100.0 === (float) get_post_meta( $id, '_wpss_budget_min', true ) );

	// Expired and hired.
	update_post_meta( $id, '_wpss_status', 'expired' );
	update_post_meta( $id, '_wpss_expires_at', '2020-01-01 00:00:00' );
	$later = gmdate( 'Y-m-d', time() + 10 * DAY_IN_SECONDS );
	$check( 'expired, edited without a new date: still expired', 200 === $call( $buyer, 'PUT', "buyer-requests/{$id}", array( 'title' => 'QA guards 2' ) )->get_status() && 'expired' === $state( $id ) );
	$check( 'expired, set to open without a new date: refused', 409 === $call( $buyer, 'PUT', "buyer-requests/{$id}", array( 'status' => 'open' ) )->get_status() && 'expired' === $state( $id ) );
	update_post_meta( $id, '_wpss_status', 'expired' );
	$call( $buyer, 'PUT', "buyer-requests/{$id}", array( 'deadline' => $later ) );
	$listed = get_posts( array( 'post_type' => 'wpss_request', 'fields' => 'ids', 'post__in' => array( $id ), 'meta_query' => BuyerRequestService::open_meta_query() ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
	$check( 'expired, with a later date: open and listed', 'open' === $state( $id ) && array( $id ) === array_map( 'intval', $listed ), $state( $id ) );

	update_post_meta( $id, '_wpss_status', 'expired' );
	wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
	$call( $buyer, 'PUT', "buyer-requests/{$id}", array( 'deadline' => $later ) );
	$check( 'expired and closed by the buyer: a later date leaves it closed, so Reopen works', 'closed' === $state( $id ), $state( $id ) );

	wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
	update_post_meta( $id, '_wpss_status', 'hired' );
	$call( $buyer, 'PUT', "buyer-requests/{$id}", array( 'deadline' => $later ) );
	$check( 'hired never reopens, by date or by status', 409 === $call( $buyer, 'PUT', "buyer-requests/{$id}", array( 'status' => 'open' ) )->get_status() && 'hired' === $state( $id ), $state( $id ) );

	// Contract type.
	$phases = array( array( 'title' => 'One', 'amount' => 100, 'days' => 2 ), array( 'title' => 'Two', 'amount' => 200, 'days' => 3 ) );
	$bid    = array( 'cover_letter' => 'QA bid', 'price' => 300, 'delivery_days' => 5 );
	$id     = $post()[1];
	foreach ( array( "buyer-requests/{$id}/proposals" => array(), 'proposals' => array( 'request_id' => $id ) ) as $route => $extra ) {
		$res = $call( $seller, 'POST', $route, $bid + $extra + array( 'contract_type' => 'milestones', 'milestones' => $phases ) );
		$check( "POST {$route}: an unknown contract type is refused by name", 400 === $res->get_status() && str_contains( wp_json_encode( $res->get_data() ), 'milestone' ), (string) $res->get_status() );
	}
	$bad = ( new ProposalService() )->submit( $id, $seller, array( 'description' => 'QA bid', 'price' => 300, 'contract_type' => 'milestones' ) );
	$check( 'the page form is refused too', is_wp_error( $bad ) && 'wpss_invalid_contract_type' === $bad->get_error_code() );
	$res  = $call( $seller, 'POST', "buyer-requests/{$id}/proposals", $bid + array( 'milestones' => $phases ) );
	$kept = ( new ProposalService() )->get( (int) ( $res->get_data()['proposal_id'] ?? 0 ) );
	$check( 'phases without a type stay a phased contract', $kept && 'milestone' === $kept->contract_type && 2 === count( $kept->milestones ) );

	// Price changed after the buyer saw it.
	$id  = $post()[1];
	$res = $call( $seller, 'POST', "buyer-requests/{$id}/proposals", array( 'price' => 100 ) + $bid );
	$pid = (int) ( $res->get_data()['proposal_id'] ?? 0 );
	$check( 'the seller can still change the price', 200 === $call( $seller, 'PUT', "proposals/{$pid}", array( 'price' => 1000 ) )->get_status() );
	$res = $call( $buyer, 'POST', "buyer-requests/{$id}/proposals/{$pid}/accept", array( 'expected_price' => 100 ) );
	$check( 'accepting at the old price is 409 with the new one', 409 === $res->get_status() && 1000.0 === (float) ( $res->get_data()['data']['price'] ?? 0 ), wp_json_encode( $res->get_data() ) );
	$check( 'and nothing was ordered', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$orders} WHERE id > %d", $mark ) ) && 'open' === $state( $id ) ); // phpcs:ignore WordPress.DB
	// Same price, other terms.
	$seen = $call( $seller, 'GET', "proposals/{$pid}" )->get_data();
	$seen = (string) ( $seen['terms_version'] ?? $seen['data']['terms_version'] ?? '' );
	$call( $seller, 'PUT', "proposals/{$pid}", array( 'delivery_days' => 30 ) );
	$res = $call( $buyer, 'POST', "buyer-requests/{$id}/proposals/{$pid}/accept", array( 'expected_price' => 1000, 'expected_terms' => $seen ) );
	$check( 'same price but other terms is 409 too', '' !== $seen && 409 === $res->get_status(), wp_json_encode( $res->get_data() ) );
	$terms = ProposalService::terms_version( ( new ProposalService() )->get( $pid ) );
	$check( 'the list the buyer sees carries the same mark', str_contains( wp_json_encode( $call( $buyer, 'GET', "buyer-requests/{$id}/proposals" )->get_data() ), $terms ) );
	$res = $call( $buyer, 'POST', "buyer-requests/{$id}/proposals/{$pid}/accept", array( 'expected_price' => 1000, 'expected_terms' => $terms ) );
	$check( 'accepting at the shown price works', 200 === $res->get_status() && ! empty( $res->get_data()['order_id'] ), wp_json_encode( $res->get_data() ) );
} finally {
	wp_set_current_user( 1 );
	foreach ( $made as $id ) {
		$wpdb->delete( $wpdb->prefix . 'wpss_proposals', array( 'request_id' => $id ) ); // phpcs:ignore WordPress.DB
		wp_delete_post( $id, true );
	}
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$orders} WHERE id > %d AND customer_id = %d", $mark, $buyer ) ); // phpcs:ignore WordPress.DB
}
