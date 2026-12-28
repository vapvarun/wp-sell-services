<?php
/**
 * A demo service imported by the setup wizard gets several sample reviews, each on an order of its
 * own: every review at order 0 collided on uniq_order_review and only one ever landed
 * (Basecamp 10380420186).
 *
 * Run: wp eval-file tests/test-demo-service-reviews.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

if ( ! class_exists( 'WP_CLI_Command' ) ) {
	require_once WPSS_PLUGIN_DIR . 'src/CLI/wp-cli-stubs.php';
}
require_once WPSS_PLUGIN_DIR . 'src/CLI/ServiceCommands.php';

global $wpdb;
wp_set_current_user( 1 );
$commands  = new \WPSellServices\CLI\ServiceCommands();
$class     = new ReflectionClass( $commands );
$templates = $class->getProperty( 'service_templates' )->getValue( $commands );
$template  = null;
foreach ( $templates as $candidate ) {
	if ( ! empty( $candidate['stats']['reviews'] ) ) {
		$template = $candidate;
		break;
	}
}
$template['title'] .= ' QA reviews probe';

$before = array_map( 'intval', get_users( array( 'fields' => 'ID' ) ) );
$id     = $class->getMethod( 'create_service' )->invoke( $commands, $template );
$check( 'demo service created', is_int( $id ) && $id > 0 );

$reviews = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_reviews WHERE service_id = %d", $id ) );
$orders  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT order_id) FROM {$wpdb->prefix}wpss_reviews WHERE service_id = %d AND order_id > 0", $id ) );
$check( 'several sample reviews landed', $reviews >= 3 );
$check( 'each review sits on its own order', $reviews === $orders );
$authors = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT customer_id FROM {$wpdb->prefix}wpss_reviews WHERE service_id = %d UNION SELECT DISTINCT customer_id FROM {$wpdb->prefix}wpss_orders WHERE service_id = %d", $id, $id ) ) );
$check( 'at least three people signed them', count( $authors ) >= 3 );
$check( 'every one is a sample member, never a real account', array() === array_filter( $authors, static fn( int $u ): bool => ! get_user_meta( $u, '_wpss_demo_content', true ) ) );
$check( 'the service shows a rating', (float) get_post_meta( $id, '_wpss_rating_average', true ) > 0 );
$marked = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_orders WHERE service_id = %d AND meta LIKE %s", $id, '%Seeded demo order.%' ) );
$check( 'the orders carry the importer marker, so demo delete tells them from real sales', $marked === $orders );

wp_delete_attachment( (int) get_post_thumbnail_id( $id ), true );
$tags = wp_get_object_terms( $id, 'wpss_service_tag' );
wp_delete_post( $id, true );
foreach ( $tags as $tag ) {
	if ( get_term_meta( $tag->term_id, '_wpss_demo_content', true ) && ! get_objects_in_term( $tag->term_id, 'wpss_service_tag' ) ) {
		wp_delete_term( $tag->term_id, 'wpss_service_tag' );
	}
}
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( array_diff( $authors, $before ) as $sample ) {
	wp_delete_user( $sample );
}
$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_orders WHERE service_id = %d", $id ) )
	+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_reviews WHERE service_id = %d", $id ) );
$check( 'deleting the service removes its orders and reviews', 0 === $left );
if ( $left ) {
	$wpdb->delete( $wpdb->prefix . 'wpss_reviews', array( 'service_id' => $id ) );
	$wpdb->delete( $wpdb->prefix . 'wpss_orders', array( 'service_id' => $id ) );
}

exit( $fails ? 1 : 0 );
