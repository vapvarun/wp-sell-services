<?php
/**
 * Every block previews in the editor, styled as on the page.
 *
 * The editor asks the server for a preview with whole numbers that arrive as floats: the Seller Card then crashed
 * for the seller the owner had just chosen (Basecamp 10650804423). And the canvas got no page stylesheet, so every
 * block was bare and Columns seemed to do nothing (10650804422).
 *
 * Run: wp eval-file tests/test-block-editor-previews.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - ' . wp_json_encode( $got ) ) . "\n";
	$fails += $ok ? 0 : 1;
};

$f = wpss_test_fixtures();
( $f->service )( 'publish' );
wp_set_current_user( $f->admin );

$preview = static function ( string $block, array $attributes ): array {
	$request = new WP_REST_Request( 'GET', '/wp/v2/block-renderer/' . $block );
	$request->set_query_params( array( 'context' => 'edit', 'attributes' => $attributes ) );
	try {
		$response = rest_do_request( $request );
		return array( $response->get_status(), (string) ( $response->get_data()['rendered'] ?? wp_json_encode( $response->get_data() ) ) );
	} catch ( Throwable $e ) {
		return array( 500, $e->getMessage() );
	}
};

// Query values are strings, as the editor sends them.
$numbers = array( 'userId' => (string) $f->vendor, 'columns' => '3', 'perPage' => '2', 'limit' => '2', 'interval' => '4000', 'maxItems' => '4', 'category' => '0', 'budgetMin' => '10', 'budgetMax' => '20.5' );
$blocks  = array_filter( WP_Block_Type_Registry::get_instance()->get_all_registered(), static fn( $type ) => str_starts_with( $type->name, 'wpss/' ) );
$check( 'the blocks are registered', count( $blocks ) >= 6, array_keys( $blocks ) );
foreach ( $blocks as $name => $type ) {
	list( $status, $html ) = $preview( $name, array_intersect_key( $numbers, $type->attributes ) );
	$check( "{$name} previews", 200 === $status && '' !== trim( $html ), array( $status, substr( $html, 0, 200 ) ) );
	$check( '  and loads the page stylesheets in the editor', array( 'wpss-frontend', 'wpss-blocks' ) === $type->editor_style_handles, $type->editor_style_handles );
}
list( , $html ) = $preview( 'wpss/seller-card', array( 'userId' => (string) $f->vendor ) );
$check( 'the Seller Card shows the chosen seller', str_contains( $html, get_userdata( $f->vendor )->display_name ), substr( wp_strip_all_tags( $html ), 0, 200 ) );

// The editor looks the sheets up by handle, so they are registered before it asks.
wp_deregister_style( 'wpss-frontend' );
set_current_screen( 'post' );
\WPSellServices\Blocks\BlocksManager::instance()->register_block_assets();
$check( 'wp-admin knows both stylesheets', wp_style_is( 'wpss-frontend', 'registered' ) && wp_style_is( 'wpss-blocks', 'registered' ) );

$css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/css/blocks.css' );
$check( 'the horizontal Seller Card uses the full width', 1 === preg_match( '/\.wpss-seller-layout-horizontal \{[^}]*max-width: none;/', $css ) );
$check( 'the category list text is not squeezed by padding', 1 === preg_match( '/\.wpss-search-fields \.wpss-category-select \{[^}]*padding: 0 /', $css ) );

exit( $fails ? 1 : 0 );
