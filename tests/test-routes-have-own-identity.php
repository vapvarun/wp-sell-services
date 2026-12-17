<?php
/**
 * Pages with no post of their own read as their host page, and say who they are.
 *
 * Vendor profiles and the one-service standalone checkout are not posts. Before: the Vendors page
 * printed canonical=/vendors-2/ for every vendor, /provider/{user}/ had no queried object (themes and
 * builders could not classify it) and no canonical, and the checkout of one service was an unclassified
 * page. Now each rewrite rule names its host page (page_id + query var); a vendor gets its own canonical and title in core and in
 * Yoast / Rank Math / AIOSEO, and a checkout is noindex (Basecamp 10584751929, 10617650511).
 *
 * The head is read over HTTP (what a crawler gets); the SEO plugins' filters are checked in process,
 * since none is installed here. Reads only; writes nothing.
 *
 * Run: wp eval-file tests/test-routes-have-own-identity.php
 *
 * @package WPSellServices
 */

use WPSellServices\SEO\SEO;

require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$vendor_id = (int) $wpdb->get_var( "SELECT user_id FROM {$wpdb->prefix}wpss_vendor_profiles WHERE status = 'active' ORDER BY user_id LIMIT 1" ); // phpcs:ignore WordPress.DB
$slug      = (string) get_userdata( $vendor_id )->user_nicename;
$own_url   = wpss_get_vendor_url( $vendor_id );
$name      = wpss_get_member_display_name( $vendor_id );
$directory = wpss_get_vendors_page_id();
$service   = (int) get_posts( array( 'post_type' => 'wpss_service', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids' ) )[0];
$checkout  = (int) wpss_get_page_id( 'checkout' );
$ck_path   = trim( (string) wp_make_link_relative( get_permalink( $checkout ) ), '/' );

$head = static function ( string $path ): array {
	$html = (string) wp_remote_retrieve_body( wp_remote_get( home_url( $path ), array( 'timeout' => 30 ) ) );
	preg_match( '/<link rel="canonical" href="([^"]*)"/', $html, $canonical );
	preg_match( '/<title>([^<]*)</', $html, $title );
	preg_match( '/<body class="([^"]*)"/', $html, $body );
	return array(
		'canonical' => html_entity_decode( $canonical[1] ?? '' ),
		'title'     => html_entity_decode( $title[1] ?? '' ),
		'body'      => $body[1] ?? '',
		'noindex'   => (bool) preg_match( '/<meta name=.robots. content=.[^"\']*noindex/', $html ),
	);
};

// 1. The vendor URL the plugin links to: the Vendors page with ?vendor=.
$h = $head( wp_make_link_relative( $own_url ) );
$check( 'Vendors page profile: canonical is the vendor\'s own URL, not the Vendors page', $own_url === $h['canonical'], $h['canonical'] );
$check( '  and the title is the vendor', str_starts_with( $h['title'], $name ), $h['title'] );

// 2. /provider/{user}/: reads as the Vendors page for themes and builders, says it is the vendor.
$h = $head( 'provider/' . $slug . '/' );
$check( '/provider/{user}/ reads as the Vendors page (page-id class)', str_contains( $h['body'], 'page-id-' . $directory ), substr( $h['body'], 0, 120 ) );
$check( '  with the vendor\'s own canonical', $own_url === $h['canonical'], $h['canonical'] );
$check( '  and the vendor\'s title', str_starts_with( $h['title'], $name ), $h['title'] );

// 3. /{checkout}/{service}/: the checkout page's identity, kept out of search.
$h = $head( $ck_path . '/' . $service . '/' );
$check( 'one-service checkout reads as the checkout page', str_contains( $h['body'], 'page-id-' . $checkout ), substr( $h['body'], 0, 120 ) );
$check( '  noindex', $h['noindex'], wp_json_encode( $h ) );
$check( '  and no blog post leaks into the head', ! str_contains( $h['title'], 'Hello world' ), $h['title'] );

// 4. An unknown vendor slug stays a 404 (nothing borrowed).
$code = (int) wp_remote_retrieve_response_code( wp_remote_get( home_url( 'provider/qa-no-such-vendor-' . wp_generate_password( 6, false ) . '/' ) ) );
$check( 'an unknown /provider/ slug is still a 404', 404 === $code, (string) $code );

// 5. Yoast, Rank Math and AIOSEO are handed the same values (in process).
$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
set_query_var( 'wpss_vendor', $slug );
if ( method_exists( SEO::class, 'align_route_identity' ) ) {
	( new SEO() )->align_route_identity();
}
$ok = true;
foreach ( array( 'wpseo_canonical', 'wpseo_opengraph_url', 'rank_math/frontend/canonical', 'rank_math/opengraph/url', 'aioseo_canonical_url' ) as $hook ) {
	$ok = $ok && $own_url === apply_filters( $hook, home_url( '/vendors/' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
}
$check( 'SEO plugins get the vendor\'s canonical and og:url', $ok );
$check( '  and the vendor\'s title', str_starts_with( (string) apply_filters( 'wpseo_title', 'Vendors' ), $name ) && str_starts_with( (string) apply_filters( 'rank_math/frontend/title', 'Vendors' ), $name ) );
// The route IS the Vendors page: its rewrite rule names the page (page_id + query var), nothing rewrites the query later.
$rules = (array) get_option( 'rewrite_rules' );
$check( '  and /provider/ and /{checkout}/{id}/ rules name their host page', str_contains( (string) ( $rules[ '^provider/([^/]+)/?$' ] ?? '' ), 'page_id=' . $directory . '&' ) && str_contains( (string) ( $rules[ '^' . \WPSellServices\Integrations\Standalone\StandaloneAdapter::get_checkout_slug() . '/([0-9]+)/?$' ] ?? '' ), 'page_id=' . $checkout . '&' ) );

// 5b. A dashboard section is named for the section in core and in Yoast / Rank Math / AIOSEO, with no canonical
// change (Basecamp 10618644975). In process, as a signed-in vendor on the Favorites section.
$dash_page = (int) wpss_get_page_id( 'dashboard' );
$member    = (int) ( get_user_by( 'login', 'wpss_vendor_maya' )->ID ?? $vendor_id );
foreach ( array( 'wpseo_title', 'rank_math/frontend/title', 'aioseo_title', 'document_title_parts', 'wpseo_canonical' ) as $hook ) {
	remove_all_filters( $hook, 30 ); // The vendor case above left its own.
}
wp_set_current_user( $member );
$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $dash_page, 'wpss_section' => 'favorites' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$GLOBALS['post']         = get_post( $dash_page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
( new SEO() )->align_route_identity();
$parts = apply_filters( 'document_title_parts', array( 'title' => 'Dashboard' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
$check( 'dashboard section: core title names the section', 'Favorites' === ( $parts['title'] ?? '' ), (string) ( $parts['title'] ?? '' ) );
$check( '  and so do Yoast, Rank Math and AIOSEO', str_starts_with( (string) apply_filters( 'wpseo_title', 'Dashboard' ), 'Favorites' ) && str_starts_with( (string) apply_filters( 'rank_math/frontend/title', 'Dashboard' ), 'Favorites' ) && str_starts_with( (string) apply_filters( 'aioseo_title', 'Dashboard' ), 'Favorites' ), (string) apply_filters( 'wpseo_title', 'Dashboard' ) );
$check( '  and the canonical is left to the page', 'http://x/dashboard/' === apply_filters( 'wpseo_canonical', 'http://x/dashboard/' ) );
// A page with [wpss_post_request] borrows the dashboard's CSS but keeps its own title (10618706824).
$request_page = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'QA-RFT Post a request', 'post_content' => '[wpss_post_request]' ) );
$GLOBALS['post'] = get_post( $request_page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$check( '  a Post a request page is not given a dashboard section title', '' === ( new \WPSellServices\Frontend\UnifiedDashboard() )->current_section_title() );
wp_delete_post( $request_page, true );
wp_set_current_user( 0 );
unset( $GLOBALS['post'] );

// 6. A host page that is also the front page keeps its routes: core sends ?page_id=<front page> to /
// (wp-includes/canonical.php), which would drop the vendor or the dashboard section. In process, options untouched.
$show = static fn() => 'page';
add_filter( 'pre_option_show_on_front', $show );
$dashboard = (int) wpss_get_page_id( 'dashboard' );
$cases     = array(
	'vendor profile'    => array( array( 'page_id' => $directory, 'wpss_vendor' => $slug ), home_url( '/provider/' . $slug . '/' ), $directory ),
	'dashboard section' => array( array( 'page_id' => $dashboard, 'wpss_section' => 'orders' ), get_permalink( $dashboard ) . 'orders/', $dashboard ),
);
foreach ( $cases as $label => list( $vars, $requested, $page ) ) {
	$front = static fn() => (string) $page;
	add_filter( 'pre_option_page_on_front', $front, 11 );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query( $vars ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$kept = null === redirect_canonical( $requested, false );
	$all  = isset( $GLOBALS['wp_filter']['redirect_canonical'] ) ? clone $GLOBALS['wp_filter']['redirect_canonical'] : null; // remove_all_filters() empties the hook object itself.
	remove_all_filters( 'redirect_canonical' );
	$core = redirect_canonical( $requested, false ); // What core alone would do: proves the case is real.
	if ( $all ) {
		$GLOBALS['wp_filter']['redirect_canonical'] = $all; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}
	remove_filter( 'pre_option_page_on_front', $front, 11 );
	$check( "front-page host: the {$label} is not redirected to the home page", $kept && is_string( $core ) && trailingslashit( $core ) === home_url( '/' ), (string) $core );
}
remove_filter( 'pre_option_show_on_front', $show );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
