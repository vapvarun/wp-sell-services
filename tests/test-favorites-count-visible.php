<?php
/**
 * The favorites count is what the list shows: published services only (Basecamp 10618249818).
 *
 * The add and remove replies used count() of the stored ids, which can still name a draft or a
 * deleted service; the dashboard wrote that number into its "N saved services" header.
 *
 * Run: wp eval-file wp-content/plugins/wp-sell-services/tests/test-favorites-count-visible.php
 */

use WPSellServices\Services\FavoritesService;

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

$user  = wp_insert_user( array( 'user_login' => 'dev_fav_count_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$made  = array();
$made[] = $live  = wp_insert_post( array( 'post_type' => 'wpss_service', 'post_status' => 'publish', 'post_title' => 'fav live', 'post_author' => 1 ) );
$made[] = $live2 = wp_insert_post( array( 'post_type' => 'wpss_service', 'post_status' => 'publish', 'post_title' => 'fav live 2', 'post_author' => 1 ) );
$made[] = $draft = wp_insert_post( array( 'post_type' => 'wpss_service', 'post_status' => 'pending', 'post_title' => 'fav pending', 'post_author' => 1 ) );
$gone   = 999999999;

try {
	// Stored list: one live, one pending, one deleted id.
	update_user_meta( $user, FavoritesService::META_KEY, array( $live, $draft, $gone ) );
	wp_set_current_user( $user );

	$check( 'count() counts only the published one', 1 === FavoritesService::count( $user ) );

	$add = rest_do_request( new WP_REST_Request( 'POST', "/wpss/v1/favorites/{$live2}" ) )->get_data();
	$check( 'POST /favorites/{id} replies count 2, not 4', 2 === ( $add['count'] ?? null ) );

	$del = rest_do_request( new WP_REST_Request( 'DELETE', "/wpss/v1/favorites/{$live}" ) )->get_data();
	$check( 'DELETE /favorites/{id} replies count 1, not 3', 1 === ( $del['count'] ?? null ) );

	$list = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/favorites' ) );
	$check( 'the list total agrees with the count', FavoritesService::count( $user ) === (int) ( $list->get_headers()['X-WP-Total'] ?? $list->get_data()['total'] ?? -1 ) );
} finally {
	wp_set_current_user( 0 );
	foreach ( $made as $id ) {
		wp_delete_post( $id, true );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $user );
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
