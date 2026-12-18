<?php
/**
 * Deleting a member's account ends that member's sessions, never the caller's.
 *
 * AccountDeletionService::delete() called wp_destroy_all_sessions(), which acts on the CURRENT
 * user: an admin running the privacy eraser or WP-CLI was logged out everywhere, and the deleted
 * member's own sessions went with the user row only by accident.
 *
 * Run: wp eval-file tests/test-account-deletion-keeps-caller-logged-in.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\AccountDeletionService;

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$admin  = wp_insert_user( array( 'user_login' => 'qa_del_admin_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
$member = wp_insert_user( array( 'user_login' => 'qa_del_member_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );

try {
	$admin_sessions = WP_Session_Tokens::get_instance( $admin );
	$admin_sessions->create( time() + HOUR_IN_SECONDS );
	$member_sessions = WP_Session_Tokens::get_instance( $member );
	$member_sessions->create( time() + HOUR_IN_SECONDS );

	// The admin runs the deletion, as the privacy eraser or WP-CLI does.
	wp_set_current_user( $admin );
	$destroyed = array();
	add_action( 'deleted_user_meta', static function ( $ids, $user_id, $key ) use ( &$destroyed ) {
		if ( 'session_tokens' === $key ) {
			$destroyed[] = (int) $user_id;
		}
	}, 10, 3 );
	add_action( 'updated_user_meta', static function ( $id, $user_id, $key, $value ) use ( &$destroyed ) {
		if ( 'session_tokens' === $key && empty( $value ) ) {
			$destroyed[] = (int) $user_id;
		}
	}, 10, 4 );

	$result = ( new AccountDeletionService() )->delete( $member );
	$check( 'the member account is deleted', true === $result && ! get_userdata( $member ), is_wp_error( $result ) ? $result->get_error_message() : '' );
	$check( 'the admin who ran it keeps their session', count( WP_Session_Tokens::get_instance( $admin )->get_all() ) > 0 );
	$check( 'the member\'s own sessions were the ones ended', in_array( $member, $destroyed, true ) && ! in_array( $admin, $destroyed, true ), wp_json_encode( $destroyed ) );
} finally {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_set_current_user( 0 );
	foreach ( array( $admin, $member ) as $id ) {
		if ( get_userdata( $id ) ) {
			wp_delete_user( $id );
		}
	}
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
