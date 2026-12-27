<?php
/**
 * A vendor reads what really happened to their proposal: declined by the buyer, or another vendor was hired.
 *
 * Run: wp eval-file tests/test-proposal-declined-or-not-selected.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\ProposalService;

require_once __DIR__ . '/exit-on-fail.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;
$fails = 0;
$check = static function ( string $label, bool $ok, string $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - ' . $got ) . "\n";
	$fails += $ok ? 0 : 1;
};
add_filter( 'pre_wp_mail', '__return_true' );

$tag     = wp_generate_password( 6, false );
$make    = static fn( string $who ): int => (int) wp_insert_user( array( 'user_login' => "qa_{$who}_{$tag}", 'user_pass' => wp_generate_password(), 'user_email' => "qa_{$who}_{$tag}@example.test" ) );
$users   = array( $make( 'buyer' ), $make( 'declined' ), $make( 'lost' ), $make( 'hired' ) );
$request = (int) wp_insert_post( array( 'post_type' => 'wpss_request', 'post_status' => 'publish', 'post_title' => 'QA bakery logo', 'post_author' => $users[0] ) );
$table   = $wpdb->prefix . 'wpss_proposals';
$ids     = array();
foreach ( array( 1, 2, 3 ) as $n ) {
	$wpdb->insert( $table, array( 'request_id' => $request, 'vendor_id' => $users[ $n ], 'status' => 'pending', 'created_at' => current_time( 'mysql', true ) ) );
	$ids[ $n ] = (int) $wpdb->insert_id;
}
$note = static fn( int $user ): string => implode( ' | ', (array) $wpdb->get_row( $wpdb->prepare( "SELECT title, message FROM {$wpdb->prefix}wpss_notifications WHERE user_id = %d ORDER BY id DESC LIMIT 1", $user ), ARRAY_N ) );

try {
	$service = new ProposalService();
	$service->reject( $ids[1], $users[0], 'Too dear for us' );
	$got = $note( $users[1] );
	$check( 'declined: says so, with the note', str_contains( $got, 'declined your proposal' ) && str_contains( $got, 'Too dear for us' ) && ! str_contains( $got, 'another vendor' ), $got );

	$service->reject_other_proposals( $request, $ids[3] );
	$got = $note( $users[2] );
	$check( 'another was hired: says that', str_contains( $got, 'went with another vendor' ) && ! str_contains( $got, 'declined' ), $got );
} finally {
	$wpdb->delete( $table, array( 'request_id' => $request ) );
	wp_delete_post( $request, true );
	array_map( 'wp_delete_user', $users );
}

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
exit( $fails ? 1 : 0 );
