<?php
/**
 * The dashboard blanks the theme's own page heading, never its name in a page list (the site menu of a site with no
 * menu assigned). And a success message never takes the theme's main colour, which can be red.
 *
 * Run: wp eval-file tests/test-page-list-keeps-titles.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - ' . $got ) . "\n";
	$fails += $ok ? 0 : 1;
};

$page = (int) wpss_get_page_id( 'dashboard' );
if ( ! $page ) {
	echo "SKIP  no dashboard page on this site\n";
	return;
}

global $wp_query, $wp_the_query, $post;
$kept         = array( $wp_query, $wp_the_query, $post );
$wp_query     = new WP_Query( array( 'page_id' => $page ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
$wp_the_query = $wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
add_filter( 'wpss_suppress_theme_title', '__return_true', 99 );
\WPSellServices\Frontend\ShellHeader::init();

$name = get_post_field( 'post_title', $page );
$list = wp_list_pages( array( 'include' => array( $page ), 'title_li' => '', 'echo' => false ) );
$check( 'the page list names the dashboard page', str_contains( wp_strip_all_tags( (string) $list ), $name ), (string) $list );
$check( '  and the theme heading is still blank afterwards', '' === get_the_title( $page ), get_the_title( $page ) );

remove_filter( 'wpss_suppress_theme_title', '__return_true', 99 );
list( $wp_query, $wp_the_query, $post ) = $kept; // phpcs:ignore WordPress.WP.GlobalVariablesOverride

foreach ( array( 'frontend.css', 'frontend.min.css', 'design-system.css' ) as $file ) {
	preg_match_all( '/\.wpss-notice--success\b[^{}]*\{([^}]*)\}/', (string) file_get_contents( WPSS_PLUGIN_DIR . 'assets/css/' . $file ), $rules ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	$check( "{$file}: success messages use the success colors", $rules[1] && ! str_contains( implode( $rules[1] ), '--wpss-primary' ), implode( ' | ', $rules[1] ) );
}

exit( $fails ? 1 : 0 );
