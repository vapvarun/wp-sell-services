<?php
/**
 * An update never publishes a page (Basecamp 10578215758).
 *
 * The upgrade routine ran Activator::create_pages(), which treated a mapped page as present only
 * when published. An owner who kept the marketplace hidden by setting its pages to Draft got new
 * published copies on every update, remapped in their place. Now a mapped page in any status but
 * the bin is kept on update, and a page the update has to add is created as a Draft.
 *
 * Run: wp eval-file tests/test-upgrade-keeps-unpublished-pages.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

use WPSellServices\Core\Activator;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$saved_option = get_option( 'wpss_pages', array() );
$defs         = wpss_get_page_definitions();
$made         = array();
$before_ids   = get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1 ) );

// Two ordinary pages: one the owner keeps as a Draft, one the update has to add.
$keys = array_values( array_filter( array_keys( $defs ), static fn( $k ) => empty( $defs[ $k ]['takes_over'] ) ) );
$kept = $keys[0];
$gone = $keys[1];

try {
	$draft  = wp_insert_post( array( 'post_title' => 'QA hidden ' . $kept, 'post_content' => $defs[ $kept ]['shortcode'], 'post_status' => 'draft', 'post_type' => 'page' ) );
	$made[] = $draft;
	$map            = $saved_option;
	$map[ $kept ]   = $draft;
	unset( $map[ $gone ] );
	update_option( 'wpss_pages', $map );

	// Nothing published may carry the missing page's shortcode, or the routine adopts it instead.
	$published_with_code = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 's' => $defs[ $gone ]['shortcode'], 'fields' => 'ids' ) );
	foreach ( $published_with_code as $pid ) {
		wp_update_post( array( 'ID' => $pid, 'post_status' => 'private' ) );
	}

	Activator::create_pages( false ); // An update.

	$after = get_option( 'wpss_pages', array() );
	$check( "update keeps the owner's Draft mapping for {$kept}", (int) ( $after[ $kept ] ?? 0 ) === $draft, wp_json_encode( $after[ $kept ] ?? null ) );
	$check( '  and leaves that page a Draft', 'draft' === get_post_status( $draft ), (string) get_post_status( $draft ) );

	$added = (int) ( $after[ $gone ] ?? 0 );
	$made[] = $added;
	$check( "update adds the missing {$gone} page", $added > 0 );
	$check( '  as a Draft, never published', $added && 'draft' === get_post_status( $added ), (string) get_post_status( $added ) );

	$new_published = array_diff( get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => -1 ) ), $before_ids );
	$check( '  the update published no page at all', ! $new_published, wp_json_encode( array_values( $new_published ) ) );

	foreach ( $published_with_code as $pid ) {
		wp_update_post( array( 'ID' => $pid, 'post_status' => 'publish' ) );
	}
} finally {
	update_option( 'wpss_pages', $saved_option );
	$all_now = get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1 ) );
	foreach ( array_diff( $all_now, $before_ids ) as $pid ) {
		wp_delete_post( (int) $pid, true );
	}
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
