<?php
/**
 * AI tools add demo content in steps, and remove every trace of it, real members included.
 *
 * No step runs twice, a second run adds nothing, no real member gets mail, a notification or demo money,
 * and after removal every count is what it was. It adds and deletes demo content, so it refuses a site that has any.
 *
 * Run: wp eval-file tests/test-demo-abilities.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

if ( wpss_has_demo_content() || get_transient( 'wpss_demo_build' ) || array_filter( \WPSellServices\Demo\DemoService::state()['counts'] ) || get_user_by( 'login', 'wpss_vendor_maya' ) ) {
	echo "SKIP  this site has demo content; the test deletes demo content. Run it on a site without any.\n";
	return;
}

$fails = 0;
$check = static function ( string $label, bool $ok, $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $got ? '' : ' - ' . ( is_wp_error( $got ) ? $got->get_error_message() : wp_json_encode( $got ) ) ) . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;
$f    = wpss_test_fixtures();
$run  = static fn( string $name, array $input = array() ) => wp_get_ability( "wpss/{$name}" )->execute( $input );
$mail = 0;
add_filter( 'pre_wp_mail', static function ( $sent ) use ( &$mail ) {
	$mail += null === $sent ? 1 : 0;
	return true;
}, 100 );
$tables = array( 'posts', 'users', 'usermeta', 'wpss_orders', 'wpss_reviews', 'wpss_conversations', 'wpss_messages', 'wpss_disputes', 'wpss_dispute_messages', 'wpss_proposals', 'wpss_portfolio_items', 'wpss_order_requirements', 'wpss_wallet_transactions', 'wpss_withdrawals', 'wpss_notifications', 'wpss_vendor_profiles' );
$rows   = static function () use ( $wpdb, $tables ): array {
	$out = array();
	foreach ( $tables as $table ) {
		$out[ $table ] = (int) $wpdb->get_var( 'users' === $table || 'usermeta' === $table ? 'SELECT COUNT(*) FROM ' . $wpdb->$table : "SELECT COUNT(*) FROM {$wpdb->prefix}{$table}" );
	}
	return $out;
};
wp_set_current_user( $f->admin );
wp_get_current_user()->add_cap( 'manage_options' );

// With a message delay the notice is queued and would go out after the seeding.
add_filter( 'pre_as_schedule_single_action', static function ( $pre, $timestamp, $hook ) use ( &$mail ) {
	$mail += 'wpss_send_delayed_message_email' === $hook ? 1 : 0;
	return $pre;
}, 10, 3 );
add_filter( 'wpss_message_email_delay_minutes', static fn() => 15 );

$build = static function ( array $input ) use ( $run, $check ): array {
	$created = array();
	$steps   = 0;
	$slowest = 0;
	do {
		$start   = microtime( true );
		$got     = $run( 'seed-demo', $input );
		$slowest = max( $slowest, microtime( true ) - $start );
		if ( is_wp_error( $got ) ) {
			$check( 'a step runs', false, $got );
			break;
		}
		foreach ( $got['created'] as $kind => $ids ) {
			$created[ $kind ] = array_merge( $created[ $kind ] ?? array(), $ids );
		}
		$used  = $input['step'] ?? '';
		$input = array( 'step' => (string) $got['next_step'] );
		if ( 3 === ++$steps ) {
			$again = $run( 'seed-demo', array( 'step' => $used ) );
			$check( 'a step cannot run twice', is_wp_error( $again ) && 'wpss_demo_step' === $again->get_error_code(), $again );
			$check( 'an unfinished build is continued, not started again', $got['next_step'] === $run( 'get-demo-state' )['next_step'] && $got['next_step'] === $run( 'seed-demo' )['next_step'] );
		}
	} while ( null !== $got['next_step'] && $steps < 100 );
	$check( sprintf( 'the build finishes: %d steps, the slowest %.1fs', $steps, $slowest ), ! is_wp_error( $got ) && null === $got['next_step'] && $slowest < 20 );
	return $created;
};

$before = $rows();
$check( 'nothing there yet', false === $run( 'get-demo-state' )['present'] );
$got = $run( 'seed-demo', array( 'dry_run' => true ) );
$check( 'a dry run adds nothing', ! is_wp_error( $got ) && true === $got['dry_run'] && null === $got['next_step'] && $before === $rows() && ! get_transient( 'wpss_demo_build' ), $got );
$code = static fn( $answer ): string => is_wp_error( $answer ) ? (string) $answer->get_error_code() : '';
$check( 'a start date in the future is refused', 'wpss_demo_date' === $code( $run( 'seed-demo', array( 'start_date' => '2999-01-01' ) ) ) );
$check( 'a user who does not exist is refused', 'wpss_demo_people' === $code( $run( 'seed-demo', array( 'people' => array( 99999999 ) ) ) ) );

// 1. With its own accounts.
$start   = gmdate( 'Y-m-d', time() - 40 * DAY_IN_SECONDS );
$created = $build( array( 'kinds' => array( 'services' => 7, 'orders' => 30, 'requests' => 2 ), 'start_date' => $start ) );
$state   = $run( 'get-demo-state' );
$check( 'as many as asked for', array( 7, 30, 2 ) === array( $state['counts']['services'], $state['counts']['orders'], $state['counts']['requests'] ) && array( 7, 30, 2 ) === array_map( 'count', array( $created['services'], $created['orders'], $created['requests'] ) ), $state );
$oldest = (string) $wpdb->get_var( "SELECT MIN(created_at) FROM {$wpdb->prefix}wpss_orders WHERE meta LIKE '%Seeded demo order.%'" );
$check( 'the oldest order is on the start date', str_starts_with( $oldest, $start ), $oldest );
$bare = array_filter( $created['services'], static fn( int $id ): bool => 'publish' !== get_post_status( $id ) || ! has_post_thumbnail( $id ) );
$check( 'every service is live and has a photo', ! $bare, $bare );
$bare = array_filter( array_merge( $created['vendors'], $created['buyers'] ), static fn( int $id ): bool => ! get_user_meta( $id, '_wpss_avatar_id', true ) );
$check( 'every person has a picture', ! $bare, $bare );
$check( 'one service takes quotes', 1 === count( array_filter( $created['services'], static fn( int $id ): bool => 'custom' === wpss_get_service_type( $id ) ) ) );
$check( 'no mail was sent', 0 === $mail, $mail );
$got = $run( 'seed-demo' );
$check( 'a second run adds nothing', array() === (array) $got['created'] && null === $got['next_step'] && str_contains( $got['notes'][0], 'Already seeded' ), $got );
$check( 'removal asks first', 'wpss_confirm_required' === $code( $run( 'remove-demo' ) ) && 7 === $run( 'get-demo-state' )['counts']['services'] );
$check( 'a removal dry run removes nothing', 7 === $run( 'remove-demo', array( 'dry_run' => true ) )['removed']['services'] && 7 === $run( 'get-demo-state' )['counts']['services'] );
$other = new mysqli( explode( ':', DB_HOST )[0], DB_USER, DB_PASSWORD, DB_NAME, (int) ( explode( ':', DB_HOST )[1] ?? 3306 ) );
$other->query( "SELECT GET_LOCK( '" . wpss_lock_name( 'wpss_demo_build' ) . "', 0 )" );
$check( 'removal waits while a step is running', 'wpss_demo_busy' === $code( $run( 'remove-demo', array( 'confirm' => true ) ) ) && 7 === $run( 'get-demo-state' )['counts']['services'] );
$other->close();
$got = $run( 'remove-demo', array( 'confirm' => true ) );
$check( 'removal says what went', 7 === ( $got['removed']['services'] ?? 0 ) && 30 === ( $got['removed']['orders'] ?? 0 ), $got );
$check( 'every count is what it was', $before === $rows() && ! $run( 'get-demo-state' )['present'], array_diff_assoc( $rows(), $before ) );

// 2. A member who has the name of a demo account is left as they are.
$named      = wp_insert_user( array( 'user_login' => 'wpss_buyer_noah', 'user_pass' => wp_generate_password(), 'user_email' => 'noah@example.org', 'role' => 'author' ) );
$f->users[] = $named;
$meta       = static fn(): array => array_column( $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key != %s", $named, \WPSellServices\Services\FavoritesService::META_KEY ), ARRAY_A ), 'meta_value', 'meta_key' );
$was        = $meta();
$build( array( 'kinds' => array( 'services' => 2, 'orders' => 22, 'requests' => 0 ) ) );
$run( 'remove-demo', array( 'confirm' => true ) );
$check( 'a member with a demo name is not changed or removed', get_userdata( $named ) && $was === $meta(), array( array_diff_assoc( $was, $meta() ), array_diff_assoc( $meta(), $was ) ) );

// 3. With real members.
$own = ( $f->service )( 'publish' );
update_user_meta( $f->buyer, \WPSellServices\Services\FavoritesService::META_KEY, array( $own ) );
$profile = static fn(): array => array_diff_key( (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpss_vendor_profiles WHERE user_id = %d", $f->vendor ), ARRAY_A ), array( 'updated_at' => 1 ) );
( new \WPSellServices\Services\VendorService() )->update_stats( $f->vendor );
$before  = $rows();
$stats   = $profile();
$created = $build( array( 'kinds' => array( 'services' => 3, 'orders' => 22, 'requests' => 1 ), 'people' => array( $f->vendor, $f->buyer ) ) );
$check( 'no demo account is made', empty( $created['vendors'] ) && empty( $created['buyers'] ) && $before['users'] === $rows()['users'] );
$check( 'the vendor sells and the buyer orders', 3 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_author = %d AND ID IN (" . implode( ',', array_map( 'intval', $created['services'] ) ) . ')', $f->vendor ) ) && 22 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_orders WHERE vendor_id = %d AND customer_id = %d AND meta LIKE %s", $f->vendor, $f->buyer, '%Seeded demo order.%' ) ) );
$check( 'they get no demo money, mail or notification', $before['wpss_wallet_transactions'] === $rows()['wpss_wallet_transactions'] && $before['wpss_withdrawals'] === $rows()['wpss_withdrawals'] && 0 === $mail && $before['wpss_notifications'] === $rows()['wpss_notifications'], $rows() );
$check( 'the buyer keeps their own favorite', in_array( $own, \WPSellServices\Services\FavoritesService::get_ids( $f->buyer ), true ) );
$got = $run( 'remove-demo', array( 'confirm' => true ) );
$now = $rows();
$check( 'only the buyer\'s own favorite is left', array( $own ) === \WPSellServices\Services\FavoritesService::get_ids( $f->buyer ) );
$check( 'every row goes, both accounts stay', array_diff_key( $before, array( 'usermeta' => 1 ) ) === array_diff_key( $now, array( 'usermeta' => 1 ) ) && get_userdata( $f->vendor ) && get_userdata( $f->buyer ), array_diff_assoc( $now, $before ) );
$check( 'the vendor\'s counters are what they were', $stats === $profile(), array_diff_assoc( $profile(), $stats ) );

exit( $fails ? 1 : 0 );
