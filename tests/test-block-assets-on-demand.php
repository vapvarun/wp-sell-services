<?php
/**
 * Block CSS and JS load only where a block renders: through the block, or a shortcode that draws
 * block markup; never on a page without one (Basecamp 10545808637). Over HTTP, guest.
 *
 * Run: wp eval-file wp-content/plugins/wp-sell-services/tests/test-block-assets-on-demand.php
 *
 * @package WPSellServices
 */

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ): void {
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  {$label}\n";
	if ( ! $ok ) {
		++$fails;
	}
};

$pages = array(
	'plain'     => '<!-- wp:paragraph --><p>Nothing from the marketplace here.</p><!-- /wp:paragraph -->',
	'block'     => '<!-- wp:wpss/service-grid {"perPage":2} /-->',
	'shortcode' => '[wpss_service_categories]',
);
$ids = array();
foreach ( $pages as $key => $content ) {
	$ids[ $key ] = (int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'QA block assets ' . $key,
			'post_content' => $content,
		)
	);
}

$fetch = static fn( int $id ): string => (string) wp_remote_retrieve_body( wp_remote_get( get_permalink( $id ), array( 'timeout' => 30 ) ) );
$css   = static fn( string $html ): bool => (bool) preg_match( '#assets/css/blocks(-rtl)?(\.min)?\.css#', $html );
$js    = static fn( string $html ): bool => (bool) preg_match( '#assets/js/blocks-frontend(\.min)?\.js#', $html );
$head  = static fn( string $html ): bool => (bool) preg_match( '#<head.*assets/css/blocks(-rtl)?(\.min)?\.css.*</head>#s', $html );

try {
	$html = $fetch( $ids['plain'] );
	$check( 'a page without blocks loads no block stylesheet', '' !== $html && ! $css( $html ) );
	$check( '  and no block script', '' !== $html && ! $js( $html ) );

	$html = $fetch( $ids['block'] );
	$check( 'a page with a block loads the stylesheet in the head', $head( $html ) );
	$check( '  and the script', $js( $html ) );

	$html = $fetch( $ids['shortcode'] );
	$check( 'the categories shortcode, styled by the block stylesheet, loads it', $css( $html ) );
} finally {
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
