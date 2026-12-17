<?php
/**
 * The Featured Services block draws the shared service card (content-service-card.php): its hooks,
 * favourites, theme override and toggles apply there as in the Service Grid (Basecamp 10545807826).
 *
 * Run: wp eval-file wp-content/plugins/wp-sell-services/tests/test-featured-block-shared-card.php
 *
 * @package WPSellServices
 */

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ): void {
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  {$label}" . ( $ok || '' === $detail ? '' : " ({$detail})" ) . "\n";
	if ( ! $ok ) {
		++$fails;
	}
};

$marker = static function ( $id ): void {
	echo '<i class="qa-card-hook" data-id="' . (int) $id . '"></i>';
};
add_action( 'wpss_service_card_header', $marker );

$featured = do_blocks( '<!-- wp:wpss/featured-services {"layout":"grid","columns":3,"count":4} /-->' );
$cards    = preg_match_all( '/<article [^>]*class="[^"]*\bwpss-service-card\b/', $featured );
$check( 'featured block renders cards', $cards >= 1, (string) $cards );
$check( '  through the shared card template', 0 === substr_count( $featured, 'wpss-featured-card' ) );
$check( '  each card fires wpss_service_card_header', $cards >= 1 && $cards === substr_count( $featured, 'qa-card-hook' ), substr_count( $featured, 'qa-card-hook' ) . " of {$cards}" );
$check( '  each card carries the Featured label', $cards === substr_count( $featured, 'wpss-service-card__badge--featured' ) );
// The label and the category share one wrapping row, so they never sit on one spot (QA, 10545807826).
$check( '  the label sits in the chip row with the category', $cards === preg_match_all( '#<div class="wpss-service-card__chips">\s*<span class="wpss-service-card__badge wpss-service-card__badge--featured">#', $featured ) );
$check( '  each card sits in a carousel slide', $cards === substr_count( $featured, 'class="wpss-featured-slide"' ) );

$no_rating = do_blocks( '<!-- wp:wpss/featured-services {"layout":"grid","showRating":false,"showPrice":false} /-->' );
$check( 'Show rating / Show price off hide them on the shared card', ! str_contains( $no_rating, 'wpss-service-card__rating' ) && ! str_contains( $no_rating, 'wpss-service-card__price' ) );

$grid = do_blocks( '<!-- wp:wpss/service-grid {"perPage":4} /-->' );
$check( 'the Service Grid shows no Featured label', ! str_contains( $grid, 'wpss-service-card__badge--featured' ) );

remove_action( 'wpss_service_card_header', $marker );
echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
