<?php
/**
 * A page template included from post content prints no second page (QA, TT5 console errors).
 *
 * [wpss_vendor_profile] included templates/vendor/profile.php, which calls wpss_get_header() and
 * wpss_get_footer(). On a block theme those printed a whole document and wp_footer()'s scripts into
 * the post content, where the content filters turned && into &#038;&#038;: "Uncaught SyntaxError".
 * The shortcode now includes the body alone (vendor/profile-content.php), so it holds however it is
 * rendered: the_content, a builder's do_shortcode() or a block template's do_blocks().
 *
 * Run: wp eval-file wp-content/plugins/wp-sell-services/tests/test-template-in-content-no-second-page.php
 */

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

$vendor = get_users( array( 'role__in' => array( 'wpss_vendor' ), 'number' => 1, 'fields' => 'ID' ) );
$vendor = (int) ( $vendor[0] ?? 0 );
if ( ! $vendor ) {
	echo "SKIP  no vendor on this site\n";
	return;
}

$shortcode = '[wpss_vendor_profile id="' . $vendor . '"]';
$renders   = array(
	'the_content'                     => static fn(): string => (string) apply_filters( 'the_content', $shortcode ),
	"a builder's do_shortcode()"      => static fn(): string => do_shortcode( $shortcode ),
	// As core's get_the_block_template_html() renders a template: do_blocks(), then do_shortcode().
	'a block template'                => static fn(): string => do_shortcode( do_blocks( '<!-- wp:shortcode -->' . $shortcode . '<!-- /wp:shortcode -->' ) ),
);

foreach ( $renders as $how => $render ) {
	ob_start();
	$html  = $render();
	$html .= (string) ob_get_clean(); // Anything echoed instead of returned lands on the page too.

	$check( "{$how}: the profile renders", str_contains( $html, 'wpss-vendor-profile' ) );
	$check( "{$how}: no second document", ! preg_match( '/<!DOCTYPE|<\/body>|<\/html>/i', $html ) );
	$check( "{$how}: no footer scripts", ! str_contains( $html, 'wp-emoji' ) && ! str_contains( $html, 'jquery.min.js' ) );
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
