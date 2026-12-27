<?php
/**
 * Demo content detection and removal.
 *
 * @package WPSellServices
 * @since   1.9.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether demo content is on the site: any post or member carrying the marker.
 *
 * Asked of the content itself, not of a flag. The wizard refused to import
 * because an option still said "imported" after the CLI had deleted
 * everything (Basecamp 10378021873).
 *
 * @since 1.8.0
 *
 * @return bool
 */
function wpss_has_demo_content(): bool {
	$marker = array(
		'meta_key'   => '_wpss_demo_content', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		'fields'     => 'ids',
	);

	return (bool) get_posts(
		$marker + array(
			'post_type'      => array( 'wpss_service', 'wpss_request', 'attachment' ),
			'post_status'    => 'any',
			'posts_per_page' => 1,
		)
	) || (bool) get_users( $marker + array( 'number' => 1 ) );
}

/**
 * Delete demo content: marked services, requests and media, demo members with
 * their sample records, and the categories and tags the demo created that
 * nothing uses any more.
 *
 * The one routine behind Settings > Delete Demo Content and `wp wpss demo
 * delete`. They were two: the admin one removed services and vendors, the CLI
 * one removed posts and left the vendors and the "imported" flag.
 *
 * Categories and tags: only one the demo created (marked at creation) and only when no
 * post of any status is in it and it has no child. The admin routine used to
 * delete every category whose published count was zero, demo or not - an
 * owner's own unused categories, and parents whose services sat in children.
 *
 * A demo service a real buyer has ordered is kept, with its seller and its
 * image: deleting a service deletes its orders, and "delete the samples" must
 * never erase a sale (Basecamp 10379596258). Orders the demo importer made
 * itself do not count. 'kept' says how many services stayed.
 *
 * @since 1.8.0
 *
 * @return array{posts:int,services:int,vendors:int,categories:int,kept:int} What was deleted, and what was kept.
 */
function wpss_delete_demo_content(): array {
	global $wpdb;

	$marker  = array(
		'meta_key'   => '_wpss_demo_content', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		'fields'     => 'ids',
	);
	$deleted = array(
		'posts'      => 0,
		'services'   => 0,
		'vendors'    => 0,
		'categories' => 0,
		'kept'       => 0,
	);

	$posts = get_posts(
		$marker + array(
			'post_type'      => array( 'wpss_service', 'wpss_request', 'attachment' ),
			'post_status'    => 'any',
			'posts_per_page' => -1,
		)
	);

	// Demo services with an order the importer did not make.
	$ordered = array();

	if ( $posts ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ids are integers from get_posts().
		$ordered = array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT service_id FROM {$wpdb->prefix}wpss_orders WHERE service_id IN (" . implode( ',', array_map( 'intval', $posts ) ) . ") AND ( meta IS NULL OR meta NOT LIKE '%Seeded demo order.%' )" ) );
	}

	// Sellers and buyers the importer borrowed: their accounts stay, so their demo rows and counters are put right below.
	$borrowed = array();
	if ( $posts ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers.
		$borrowed = array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_type = 'wpss_service' AND ID IN (" . implode( ',', array_map( 'intval', $posts ) ) . ')' ) );
	}

	$keep_users = array();
	$keep_media = array();

	foreach ( $ordered as $service_id ) {
		$keep_users[] = (int) get_post_field( 'post_author', $service_id );
		$keep_media[] = (int) get_post_thumbnail_id( $service_id );
	}

	$deleted['kept'] = count( $ordered );
	$demo_users      = array_map( 'intval', get_users( $marker ) );

	// A demo member in a real order, on either side, stays with it.
	if ( $demo_users ) {
		$ids = implode( ',', $demo_users );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers.
		foreach ( $wpdb->get_results( "SELECT DISTINCT customer_id, vendor_id FROM {$wpdb->prefix}wpss_orders WHERE ( customer_id IN ({$ids}) OR vendor_id IN ({$ids}) ) AND ( meta IS NULL OR meta NOT LIKE '%Seeded demo order.%' )" ) as $row ) {
			array_push( $keep_users, (int) $row->customer_id, (int) $row->vendor_id );
		}
	}

	foreach ( $posts as $post_id ) {
		// ponytail: keeps the featured image and attached files of a kept
		// service; a gallery image stored only by ID in meta is not traced.
		if ( in_array( (int) $post_id, $ordered, true ) || in_array( (int) $post_id, $keep_media, true ) || in_array( (int) get_post_field( 'post_parent', $post_id ), $ordered, true ) ) {
			continue;
		}

		$is_service = 'wpss_service' === get_post_type( $post_id );

		if ( wp_delete_post( (int) $post_id, true ) ) {
			++$deleted['posts'];
			$deleted['services'] += $is_service ? 1 : 0;
		}
	}

	// Favorites of the services that went, on members who stay.
	$gone = array_diff( array_map( 'intval', $posts ), $ordered );
	if ( $gone ) {
		$like = implode( ' OR ', array_map( static fn( int $id ): string => "meta_value LIKE '%i:{$id};%'", $gone ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integers.
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", \WPSellServices\Services\FavoritesService::META_KEY ) . " AND ( {$like} )" ) as $user_id ) {
			update_user_meta( (int) $user_id, \WPSellServices\Services\FavoritesService::META_KEY, array_values( array_diff( \WPSellServices\Services\FavoritesService::get_ids( (int) $user_id ), $gone ) ) );
		}
	}

	require_once ABSPATH . 'wp-admin/includes/user.php';

	// Sample earnings, withdrawals and orders go with the member; kept, they would sit in the owner's totals.
	add_filter( 'wpss_cascade_preserve_shared_records', '__return_false', 99 );

	foreach ( array_diff( $demo_users, $keep_users ) as $user_id ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'wpss_vendor_profiles', array( 'user_id' => (int) $user_id ), array( '%d' ) );

		if ( wp_delete_user( (int) $user_id ) ) {
			++$deleted['vendors'];
		}
	}

	remove_filter( 'wpss_cascade_preserve_shared_records', '__return_false', 99 );

	$demo_terms = get_terms(
		array(
			'taxonomy'   => array( 'wpss_service_category', 'wpss_service_tag' ),
			'hide_empty' => false,
			'meta_key'   => '_wpss_demo_content', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'orderby'    => 'term_id',
			'order'      => 'DESC', // Children were created after their parents.
		)
	);

	foreach ( is_array( $demo_terms ) ? $demo_terms : array() as $term ) {
		$in_use = get_objects_in_term( $term->term_id, $term->taxonomy );
		$kids   = get_term_children( $term->term_id, $term->taxonomy );

		if ( empty( $in_use ) && empty( $kids ) && true === wp_delete_term( $term->term_id, $term->taxonomy ) ) {
			$deleted['categories'] += 'wpss_service_category' === $term->taxonomy ? 1 : 0;
		}
	}

	// Written by 1.7.x and earlier; nothing reads it any more.
	// Seeded order briefs point at demo media deleted above; a brief left
	// behind would link to a file that is gone.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( "DELETE r FROM {$wpdb->prefix}wpss_order_requirements r INNER JOIN {$wpdb->prefix}wpss_orders o ON o.id = r.order_id WHERE o.meta LIKE '%Seeded demo order.%'" );

	delete_option( 'wpss_demo_content_imported' );
	delete_transient( \WPSellServices\Demo\DemoService::BUILD );

	foreach ( array_diff( $borrowed, $demo_users ) as $user_id ) {
		get_userdata( $user_id ) && ( new \WPSellServices\Services\VendorService() )->update_stats( $user_id );
	}

	return $deleted;
}
