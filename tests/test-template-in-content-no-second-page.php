<?php
/**
 * A page template included from post content prints no second page (QA, TT5 console errors).
 *
 * [wpss_vendor_profile] includes templates/vendor/profile.php, which calls wpss_get_header() and
 * wpss_get_footer(). On a block theme those printed a whole document and wp_footer()'s scripts into
 * the post content, where the content filters turned && into &#038;&#038;: "Uncaught SyntaxError".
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

$html = (string) apply_filters( 'the_content', '[wpss_vendor_profile id="' . $vendor . '"]' );

$check( 'the profile renders', str_contains( $html, 'wpss-vendor-profile' ) );
$check( 'no second document in the content', ! preg_match( '/<!DOCTYPE|<\/body>|<\/html>/i', $html ) );
$check( 'no footer scripts in the content', ! str_contains( $html, 'wp-emoji' ) && ! str_contains( $html, 'jquery.min.js' ) );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
