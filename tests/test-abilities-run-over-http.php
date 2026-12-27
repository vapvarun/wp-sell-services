<?php
/**
 * Every ability run for real over HTTP, through core's wp-abilities/v1 run endpoint, as an administrator.
 *
 * Abilities are for administrators only (docs/standards/abilities.md): a subscriber, an author, an
 * editor and a vendor are refused on every one. Each change is run first as a dry run, which must
 * change nothing, then without confirm when it needs it, then for real, on throwaway rows. Core checks
 * each answer against the ability's own output schema, so a wrong description fails here too.
 *
 * Run: wp eval-file tests/test-abilities-run-over-http.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/Factories/SessionCookies.php';

use WPSellServices\Services\BuyerRequestService;
use WPSellServices\Services\DisputeService;
use WPSellServices\Services\ProposalService;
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
add_filter( 'pre_wp_mail', '__return_true' );

global $wpdb;
$f    = wpss_test_fixtures();
$ours = array_filter( wp_get_abilities(), static fn( $a ): bool => str_starts_with( $a->get_name(), 'wpss/' ) );

// Who may run them.
foreach ( array( 'subscriber', 'author', 'editor' ) as $role ) {
	$id           = wp_insert_user( array( 'user_login' => "{$f->tag}_{$role}", 'user_pass' => wp_generate_password(), 'user_email' => "{$f->tag}_{$role}@example.test", 'role' => $role ) );
	$f->users[]   = $id;
	$people[ $role ] = $id;
}
$people['vendor'] = $f->vendor;
foreach ( $people as $role => $id ) {
	wp_set_current_user( $id );
	$open = array_filter( $ours, static fn( $a ): bool => true === $a->check_permissions( array() ) );
	$check( "{$role}: refused on all " . count( $ours ) . ' abilities', ! $open, implode( ', ', array_keys( $open ) ) );
}
wp_set_current_user( 0 );

// One session for the administrator.
$session = static function ( int $user_id ): array {
	$cookies                     = SessionCookies::for_user( $user_id );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookies[1]->value;
	wp_set_current_user( $user_id );
	$nonce = wp_create_nonce( 'wp_rest' );
	wp_set_current_user( 0 );
	unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	return array( 'cookies' => $cookies, 'headers' => array( 'X-WP-Nonce' => $nonce ), 'timeout' => 60 );
};
$as_admin = $session( $f->admin );
$run      = static function ( string $name, array $input = array(), ?array $as = null ) use ( $as_admin ): array {
	$url  = rest_url( "wp-abilities/v1/abilities/{$name}/run" );
	$args = $as ?? $as_admin;
	if ( ! empty( wp_get_ability( $name )->get_meta()['annotations']['readonly'] ) ) {
		$response = wp_remote_get( add_query_arg( $input ? array( 'input' => $input ) : array(), $url ), $args );
	} else {
		$args['headers']['Content-Type'] = 'application/json';
		$response                        = wp_remote_post( $url, $args + array( 'body' => wp_json_encode( array( 'input' => $input ? $input : new stdClass() ) ) ) );
	}
	wp_cache_flush(); // The request changed rows behind this process's cache.
	return array( (int) wp_remote_retrieve_response_code( $response ), json_decode( (string) wp_remote_retrieve_body( $response ), true ) );
};
$check( 'over HTTP: a guest gets 401', 401 === $run( 'wpss/list-orders', array(), array( 'timeout' => 30 ) )[0] );
$check( 'over HTTP: an editor gets 403', 403 === $run( 'wpss/list-orders', array(), $session( $people['editor'] ) )[0] );

// Rows to work on. Shape of an order: its status and what it needs.
$image      = wpss_test_image( $f->vendor );
$f->posts[] = $image;
$category   = (int) get_terms( array( 'taxonomy' => 'wpss_service_category', 'number' => 1, 'fields' => 'ids', 'hide_empty' => false ) )[0];
$service    = ( $f->service )( 'pending' );
$second     = ( $f->service )( 'pending' );
foreach ( array( $service, $second ) as $id ) {
	update_post_meta( $id, '_wpss_moderation_status', 'pending' );
	set_post_thumbnail( $id, $image );
	wp_set_object_terms( $id, $category, 'wpss_service_category' );
	update_post_meta( $id, '_wpss_packages', array( array( 'name' => 'Basic', 'description' => 'QA', 'price' => 20, 'delivery_days' => 3, 'revisions' => 1 ) ) );
	wpss_save_service_requirements( $id, array( array( 'id' => 'q0', 'label' => 'Colour?', 'type' => 'text', 'required' => true ) ) );
}
$order    = static fn( array $o = array() ): int => ( $f->order )( $o + array( 'service_id' => $service ) );
$paid     = array( 'payment_status' => 'paid', 'paid_at' => current_time( 'mysql', true ) );
$asked    = static function ( int $by ) use ( $order ): int {
	$id = $order( array( 'started_at' => current_time( 'mysql', true ) ) );
	( new \WPSellServices\Services\OrderService() )->request_cancellation( $id, $by, 'other', 'QA' );
	return $id;
};
$quits    = static function () use ( $order, $f ): int {
	$id = $order( array( 'started_at' => current_time( 'mysql', true ) ) );
	( new \WPSellServices\Services\OrderService() )->request_seller_cancellation( $id, $f->vendor, 'scope_changed', 'QA' );
	return $id;
};
$handed   = static function ( array $o = array() ) use ( $order ): int {
	$id = $order( $o );
	( new \WPSellServices\Services\DeliveryService() )->submit( $id, 'QA delivery' );
	return $id;
};
$dispute  = static function () use ( $order, $f ): int {
	return (int) ( new DisputeService() )->open( $order(), $f->buyer, 'QA', 'QA dispute' );
};
$request  = static function () use ( $f ): array {
	wp_set_current_user( $f->buyer );
	$id         = (int) ( new BuyerRequestService() )->create( array( 'title' => 'QA request', 'description' => 'QA request description', 'budget_min' => 50, 'budget_max' => 90 ) );
	$f->posts[] = $id;
	wp_set_current_user( $f->vendor );
	$proposal = ( new ProposalService() )->submit( $id, $f->vendor, array( 'description' => str_repeat( 'QA cover letter. ', 6 ), 'price' => 60, 'delivery_days' => 5 ) );
	wp_set_current_user( 0 );
	return array( 'request_id' => $id, 'proposal_id' => is_wp_error( $proposal ) ? 0 : (int) $proposal );
};
$status = static fn( int $id ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$f->orders_t} WHERE id = %d", $id ) );

$last = $order();
$own  = $request();
$dis  = $dispute();
$need = $order( array( 'status' => 'pending_requirements' ) + $paid );

// Ability => input, and the row whose status must change (or null).
$cases = array(
	'start-order'                => array( array( 'order_id' => $a = $order( array( 'status' => 'accepted' ) ) ), $a ),
	'deliver-order'              => array( array( 'order_id' => $a = $order(), 'message' => 'QA' ), $a ),
	'complete-order'             => array( array( 'order_id' => $a = $handed() ), $a ),
	'request-order-revision'     => array( array( 'order_id' => $a = $handed( array( 'revisions_included' => 2 ) ), 'reason' => 'QA' ), $a ),
	'cancel-order'               => array( array( 'order_id' => $a = $order( array( 'status' => 'on_hold' ) ), 'reason' => 'other', 'note' => 'QA' ), $a ),
	'accept-order-cancellation'  => array( array( 'order_id' => $a = $asked( $f->buyer ) ), $a ),
	'decline-order-cancellation' => array( array( 'order_id' => $a = $quits(), 'reason' => 'QA' ), $a ),
	'submit-order-requirements'  => array( array( 'order_id' => $need, 'requirements' => array( 'q0' => 'Blue' ) ), $need ),
	'respond-to-dispute'         => array( array( 'dispute_id' => $dis, 'response' => 'QA' ), null ),
	'cancel-dispute'             => array( array( 'dispute_id' => $dispute(), 'reason' => 'QA' ), null ),
	'close-buyer-request'        => array( array( 'request_id' => $own['request_id'] ), null ),
	'approve-service'            => array( array( 'service_id' => $service ), null ),
	'reject-service'             => array( array( 'service_id' => $second, 'reason' => 'QA' ), null ),
	'create-service'             => array( array( 'title' => 'QA made by an ability ' . $f->tag, 'description' => str_repeat( 'QA description. ', 12 ), 'category' => $category, 'packages' => array( array( 'name' => 'Basic', 'description' => 'QA', 'price' => 20, 'delivery_days' => 3, 'revisions' => 1 ) ) ), null ),
	'run-setup'                  => array( array( 'platform_name' => 'QA never saved', 'categories' => array() ), null ),
	'update-settings'            => array( array( 'settings' => array( 'orders.auto_complete_days' => 6 ) ), null ),
	// Reads that need an ID.
	'get-order'                  => array( array( 'order_id' => $last ), null ),
	'get-order-requirements'     => array( array( 'order_id' => $last ), null ),
	'list-extensions'            => array( array( 'order_id' => $last ), null ),
	'list-milestones'            => array( array( 'order_id' => $last ), null ),
	'get-dispute'                => array( array( 'dispute_id' => $dis ), null ),
	'get-buyer-request'          => array( array( 'request_id' => $own['request_id'] ), null ),
	'list-request-proposals'     => array( array( 'request_id' => $own['request_id'] ), null ),
	'get-vendor'                 => array( array( 'vendor_id' => $f->vendor ), null ),
	'view-service'               => array( array( 'id' => (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'wpss_service' AND post_status = 'publish' LIMIT 1" ) ), null ),
	'get-tax-report'             => array( array( 'first' => '2026-01-01', 'last' => '2026-12-31' ), null ),
	'get-plan'                   => array( array( 'plan_id' => (int) $wpdb->get_var( "SELECT MIN(id) FROM {$wpdb->prefix}wpss_subscription_plans" ) ), null ),
);
$option = array( get_option( 'wpss_general' ), get_option( 'wpss_orders' ), get_option( 'wpss_setup_wizard_completed' ) );
$log    = WP_CONTENT_DIR . '/debug.log';
$size   = is_file( $log ) ? filesize( $log ) : 0;

foreach ( $ours as $ability ) {
	$name = $ability->get_name();
	if ( in_array( $name, array( 'wpss/seed-demo', 'wpss/remove-demo' ), true ) ) {
		continue; // They would add or take this site's demo content: test-demo-abilities.php, on a site without any.
	}
	list( $input, $row ) = $cases[ substr( $name, 5 ) ] ?? array( array(), null );
	$meta                 = $ability->get_meta();
	if ( ! empty( $ability->get_input_schema()['required'] ) && ! $input ) {
		$check( "{$name}: has a case here", false );
		continue;
	}
	$check( "{$name}: says all four things about itself", 4 === count( array_filter( array_intersect_key( $meta['annotations'], array_flip( array( 'readonly', 'destructive', 'idempotent', 'open_world' ) ) ), 'is_bool' ) ) );

	if ( empty( $meta['annotations']['readonly'] ) ) {
		$before              = $row ? $status( $row ) : '';
		list( $code, $body ) = $run( $name, $input + array( 'dry_run' => true ) );
		$check( "{$name}: a dry run is accepted and changes nothing", 200 === $code && true === ( $body['dry_run'] ?? null ) && ( ! $row || $before === $status( $row ) ), $code . ' ' . wp_json_encode( $body ) );
		if ( isset( $ability->get_input_schema()['properties']['confirm'] ) && 'wpss/update-settings' !== $name ) {
			list( $code, $body ) = $run( $name, $input );
			$check( "{$name}: refused without confirm", 400 === $code && 'wpss_confirm_required' === ( $body['code'] ?? '' ) && ( ! $row || $before === $status( $row ) ), $code . ' ' . wp_json_encode( $body ) );
			$input['confirm'] = true;
		}
	}
	list( $code, $body ) = $run( $name, $input );
	$check( "{$name}: runs", 200 === $code && ( ! $row || $before !== $status( $row ) ), $code . ' ' . substr( (string) wp_json_encode( $body ), 0, 300 ) . ( $row ? " {$before} -> " . $status( $row ) : '' ) );
	if ( getenv( 'WPSS_SHAPES' ) ) {
		echo '      ' . substr( (string) wp_json_encode( $body ), 0, 400 ) . "\n";
	}
	if ( 'wpss/list-withdrawals' === $name || 'wpss/list-payout-balances' === $name ) {
		$check( "{$name}: no bank or PayPal details", ! array_filter( (array) $body, static fn( $r ): bool => isset( $r['details'] ) ) );
	}
}

// What the changes left behind.
$check( 'the owner\'s platform name was kept', get_option( 'wpss_general' ) === $option[0] );
$check( 'the setting was saved', 6 === (int) get_option( 'wpss_orders' )['auto_complete_days'] );
list( $code ) = $run( 'wpss/update-settings', array( 'settings' => array( 'orders.auto_complete_days' => 7, 'orders.dispute_window_days' => 9999 ) ) );
$check( 'one bad value: 400 and nothing saved', 400 === $code && 6 === (int) get_option( 'wpss_orders' )['auto_complete_days'], (string) $code );
$check( 'an unknown order is a plain 404', 404 === $run( 'wpss/get-order', array( 'order_id' => 99999999 ) )[0] );

$new = is_file( $log ) ? (string) file_get_contents( $log, false, null, $size ) : '';
$new = array_filter( explode( "\n", $new ), static fn( string $line ): bool => str_contains( $line, 'PHP ' ) && ! str_contains( $line, 'wp-cli' ) );
$check( 'debug.log stayed empty', ! $new, implode( ' | ', array_slice( $new, 0, 3 ) ) );

// Put back.
update_option( 'wpss_orders', $option[1] );
false === $option[2] ? delete_option( 'wpss_setup_wizard_completed' ) : update_option( 'wpss_setup_wizard_completed', $option[2] );
$f->posts  = array_merge( $f->posts, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $wpdb->esc_like( $f->tag ) . '%' ) ) ) );
$f->orders = array_merge( $f->orders, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$f->orders_t} WHERE vendor_id = %d", $f->vendor ) ) ) );
foreach ( array( 'wpss_disputes' => 'order_id', 'wpss_conversations' => 'order_id', 'wpss_deliveries' => 'order_id', 'wpss_order_requirements' => 'order_id' ) as $table => $column ) {
	$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE {$column} IN (" . implode( ',', $f->orders ) . ')' );
}
$wpdb->delete( "{$wpdb->prefix}wpss_proposals", array( 'vendor_id' => $f->vendor ) );
SessionCookies::end( $f->admin );

exit( $fails ? 1 : 0 );
