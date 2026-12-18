<?php
/**
 * Template Partial: Portfolio project dialog
 *
 * One project in a native <dialog>: every image, the description, tags and the external link.
 * Opened by any [data-wpss-portfolio-open="wpss-portfolio-dialog-{id}"] control through
 * assets/js/portfolio-dialog.js, which the caller enqueues.
 *
 * The buyer's view on the vendor profile and the vendor's own preview in the dashboard both
 * print this, so the vendor previews exactly what buyers see. The dashboard used to have its own
 * lightbox that showed only the first image of each project (Basecamp 10585860681).
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/partials/portfolio-dialog.php
 *
 * @package WPSellServices\Templates
 * @since   2.1.0
 * @version 2.1.0
 *
 * @var array $item Portfolio item: id, title, description, media, tags, external_url.
 */

defined( 'ABSPATH' ) || exit;

$wpss_pd_id       = absint( $item['id'] ?? 0 );
$wpss_pd_title    = (string) ( $item['title'] ?? '' );
$wpss_pd_desc     = (string) ( $item['description'] ?? '' );
$wpss_pd_media    = (array) ( $item['media'] ?? array() );
$wpss_pd_tags     = (array) ( $item['tags'] ?? array() );
$wpss_pd_external = (string) ( $item['external_url'] ?? '' );
?>
<dialog class="wpss-portfolio-public__dialog" id="wpss-portfolio-dialog-<?php echo esc_attr( (string) $wpss_pd_id ); ?>" aria-label="<?php echo esc_attr( $wpss_pd_title ); ?>">
	<button type="button" class="button wpss-portfolio-public__dialog-close" data-wpss-portfolio-close aria-label="<?php esc_attr_e( 'Close', 'wp-sell-services' ); ?>">&times;</button>
	<h3><?php echo esc_html( $wpss_pd_title ); ?></h3>
	<?php if ( $wpss_pd_media ) : ?>
		<div class="wpss-portfolio-public__dialog-images">
			<?php foreach ( $wpss_pd_media as $wpss_pd_entry ) : ?>
				<?php $wpss_pd_url = $wpss_pd_entry['large'] ?? $wpss_pd_entry['url'] ?? ''; ?>
				<?php if ( $wpss_pd_url ) : ?>
					<img src="<?php echo esc_url( $wpss_pd_url ); ?>" alt="<?php echo esc_attr( $wpss_pd_title ); ?>" loading="lazy">
				<?php endif; ?>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
	<?php if ( '' !== $wpss_pd_desc ) : ?>
		<p class="wpss-portfolio-public__dialog-text"><?php echo esc_html( $wpss_pd_desc ); ?></p>
	<?php endif; ?>
	<?php if ( $wpss_pd_tags ) : ?>
		<div class="wpss-portfolio-public__tags">
			<?php foreach ( $wpss_pd_tags as $wpss_pd_tag ) : ?>
				<span class="wpss-portfolio-public__tag"><?php echo esc_html( $wpss_pd_tag ); ?></span>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
	<?php if ( '' !== $wpss_pd_external ) : ?>
		<a href="<?php echo esc_url( $wpss_pd_external ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View project', 'wp-sell-services' ); ?></a>
	<?php endif; ?>
</dialog>
