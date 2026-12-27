<?php
/**
 * A personal data erasure keeps the owner's decision to suspend or reject a seller, and nothing else of the profile.
 *
 * Run: wp eval-file tests/test-erasure-keeps-suspension.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

use WPSellServices\Database\Repositories\VendorProfileRepository;
use WPSellServices\Privacy\PersonalData;
use WPSellServices\Services\VendorService;

global $wpdb;
$fails = 0;
$check = static function ( string $label, bool $ok, $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - ' . wp_json_encode( $got ) ) . "\n";
	$fails += $ok ? 0 : 1;
};
$vendors = new VendorService();
$users   = array();
$open    = static fn( $value ) => array( 'vendor_registration' => 'open' ) + (array) $value;
add_filter( 'option_wpss_vendor', $open );
add_filter( 'pre_wp_mail', '__return_true' );

try {
	foreach ( array( 'suspended', 'rejected', 'active' ) as $status ) {
		$name    = 'erase-' . $status . '-' . wp_generate_password( 6, false );
		$id      = wp_insert_user( array( 'user_login' => $name, 'user_email' => "{$name}@example.test", 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
		$users[] = $id;
		( new VendorProfileRepository() )->upsert( $id, array( 'status' => 'active', 'display_name' => 'Private Name', 'bio' => 'Private bio', 'country' => 'CA' ) );
		$vendors->grant_vendor_access( $id );
		$vendors->set_status( $id, $status );
		$before = $vendors->registration_block( $id );

		// Twice: the second run must not lose what the first one kept.
		( new PersonalData() )->erase( "{$name}@example.test" );
		$said = implode( ' ', ( new PersonalData() )->erase( "{$name}@example.test" )['messages'] );
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpss_vendor_profiles WHERE user_id = %d", $id ) ); // phpcs:ignore WordPress.DB
		$user = new WP_User( $id );
		$check( "{$status}: no longer a seller, the account stays", $user->exists() && ! in_array( VendorService::ROLE, $user->roles, true ) && ! $user->has_cap( 'wpss_vendor' ) && in_array( 'subscriber', $user->roles, true ), $user->roles );

		if ( 'active' === $status ) {
			$check( 'active: nothing kept, and they may apply again', ! $row && null === $vendors->registration_block( $id ) && $vendors->register( $id ), $row );
			continue;
		}
		$after = $vendors->registration_block( $id );
		$check( "{$status}: applying is refused with the same message", $before && $after && $before->get_error_message() === $after->get_error_message(), $after );
		$check( "{$status}: only the decision is kept, and the eraser says so", $row && $status === $row->status && empty( $row->display_name ) && empty( $row->bio ) && empty( $row->country ) && str_contains( $said, 'suspended or rejected' ), array( $row, $said ) );
	}
} finally {
	array_map( 'wp_delete_user', $users );
}
$check( 'deleting the account removes the row', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_vendor_profiles WHERE user_id IN (" . implode( ',', array_map( 'intval', $users ) ) . ')' ) ); // phpcs:ignore WordPress.DB

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
exit( $fails ? 1 : 0 );
