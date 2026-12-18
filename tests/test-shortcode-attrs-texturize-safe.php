<?php
/**
 * No shortcode prints a raw < or > inside an attribute value (Basecamp 10618363608).
 *
 * Shortcode output passes through the_content, where wptexturize treats a '>' inside an attribute as
 * the end of the tag and curls the quotes of what follows. Whether it does depends on the theme, so
 * TT5 broke the wizard's Alpine attributes (7 SyntaxErrors) while Reign did not. The only safe rule
 * is none at all; keep comparisons in the Alpine component.
 *
 * Run: wp eval-file wp-content/plugins/wp-sell-services/tests/test-shortcode-attrs-texturize-safe.php
 */

global $shortcode_tags;

$fails  = 0;
$vendor = (int) ( get_users( array( 'role__in' => array( 'wpss_vendor' ), 'number' => 1, 'fields' => 'ID' ) )[0] ?? 1 );

foreach ( array( 0, $vendor ) as $user ) {
	wp_set_current_user( $user );
	foreach ( array_keys( $shortcode_tags ) as $tag ) {
		if ( 0 !== strpos( $tag, 'wpss_' ) ) {
			continue;
		}
		$html = (string) do_shortcode( "[$tag]" );
		preg_match_all( '/\s([\w:@.\-]+)="([^"]*[<>][^"]*)"/', $html, $m, PREG_SET_ORDER );
		foreach ( $m as $hit ) {
			echo 'FAIL  [' . $tag . '] as user ' . $user . ': ' . $hit[1] . '="' . substr( $hit[2], 0, 90 ) . "\"\n";
			++$fails;
		}
	}
	// Blocks pass through the same filter.
	foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
		if ( 0 !== strpos( $name, 'wpss/' ) || ! $type->is_dynamic() ) {
			continue;
		}
		$html = (string) render_block( array( 'blockName' => $name, 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
		preg_match_all( '/\s([\w:@.\-]+)="([^"]*[<>][^"]*)"/', $html, $m, PREG_SET_ORDER );
		foreach ( $m as $hit ) {
			echo 'FAIL  ' . $name . ' as user ' . $user . ': ' . $hit[1] . '="' . substr( $hit[2], 0, 90 ) . "\"\n";
			++$fails;
		}
	}
}
wp_set_current_user( 0 );

echo $fails ? "\n{$fails} attribute(s) with a raw < or >\n" : "PASS  no wpss_ shortcode or wpss/ block prints a raw < or > in an attribute\n\nAll passed\n";
