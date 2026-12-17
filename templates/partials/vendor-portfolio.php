<?php
/**
 * Template Partial: Vendor Portfolio
 *
 * Displays a responsive grid of portfolio cards for a vendor.
 *
 * Override this template by copying to:
 * yourtheme/wp-sell-services/partials/vendor-portfolio.php
 *
 * @package WPSellServices\Templates
 * @since   1.1.0
 * @version 2.1.0
 *
 * @var array $portfolio_items Array of portfolio item arrays.
 * @var int   $vendor_id       Vendor user ID.
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $portfolio_items ) ) {
	return;
}

/**
 * Fires before the vendor portfolio grid.
 *
 * @since 1.1.0
 *
 * @param int $vendor_id Vendor user ID.
 */
do_action( 'wpss_before_vendor_portfolio', $vendor_id );
?>

<?php
wpss_register_design_system();
wpss_enqueue_style( 'wpss-vendor-portfolio', 'assets/css/vendor-portfolio.css' );
?>

<div class="wpss-portfolio-public<?php echo count( $portfolio_items ) < 3 ? ' wpss-portfolio-public--list' : ''; ?>">
	<div class="wpss-portfolio-public__grid">
	<?php foreach ( $portfolio_items as $item ) : ?>
			<?php
			$item_id     = absint( $item['id'] );
			$title       = $item['title'] ?? '';
			$description = $item['description'] ?? '';
			$media       = $item['media'] ?? [];
			$external    = $item['external_url'] ?? '';
			$tags        = $item['tags'] ?? [];
			$is_featured = ! empty( $item['is_featured'] );

			// Resolve the display image (large → url → nothing).
			$image_url = '';
			if ( ! empty( $media ) ) {
				$first     = $media[0];
				$image_url = $first['large'] ?? $first['url'] ?? '';
			}

			// Trim description for overlay.
			$desc_excerpt = $description ? wp_trim_words( $description, 20 ) : '';
			// Fewer than three items render as rows with no hover, so they show the whole text.
			$is_list = count( $portfolio_items ) < 3;
			if ( $is_list ) {
				$desc_excerpt = (string) $description;
			}
			?>
			<?php
			// The card is a display container, not a control — it must NOT be a
			// tab stop. Previously tabindex=0 + role=article trapped keyboard users
			// on a non-interactive div whose only action (the "View Project" link)
			// was tabindex=-1 inside an aria-hidden overlay. Now the link is the
			// reachable focus target and :focus-within reveals the overlay.
			?>
			<div class="wpss-portfolio-public__card"
				role="figure"
				aria-label="<?php echo esc_attr( $title ); ?>"
				data-item-id="<?php echo esc_attr( $item_id ); ?>"
			>
				<?php if ( $image_url ) : ?>
					<img
						class="wpss-portfolio-public__image"
						src="<?php echo esc_url( $image_url ); ?>"
						alt="<?php echo esc_attr( $title ); ?>"
						loading="lazy"
					>
				<?php else : ?>
					<div class="wpss-portfolio-public__placeholder" aria-hidden="true">
						<i data-lucide="image" class="wpss-icon wpss-icon--lg" aria-hidden="true"></i>
					</div>
				<?php endif; ?>

				<button type="button" class="wpss-portfolio-public__open" data-wpss-portfolio-open="wpss-portfolio-dialog-<?php echo esc_attr( (string) $item_id ); ?>" aria-haspopup="dialog">
					<span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: portfolio project title */ __( 'View project: %s', 'wp-sell-services' ), $title ) ); ?></span>
				</button>

				<?php if ( $is_featured ) : ?>
					<span class="wpss-portfolio-public__featured">
						<?php esc_html_e( 'Featured', 'wp-sell-services' ); ?>
					</span>
				<?php endif; ?>

				<!-- Always-visible title bar at bottom of image -->
				<div class="wpss-portfolio-public__title-bar">
					<p class="wpss-portfolio-public__title"><?php echo esc_html( $title ); ?></p>
				</div>

				<!-- Hover overlay: description, tags, external link -->
				<div class="wpss-portfolio-public__overlay">
					<p class="wpss-portfolio-public__overlay-title"><?php echo esc_html( $title ); ?></p>

					<?php if ( $desc_excerpt ) : ?>
						<p class="wpss-portfolio-public__desc"><?php echo esc_html( $desc_excerpt ); ?></p>
					<?php endif; ?>

					<?php if ( ! empty( $tags ) ) : ?>
						<div class="wpss-portfolio-public__tags">
							<?php foreach ( $tags as $tag ) : ?>
								<span class="wpss-portfolio-public__tag"><?php echo esc_html( $tag ); ?></span>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>

					<?php if ( $external ) : ?>
						<a
							href="<?php echo esc_url( $external ); ?>"
							class="wpss-portfolio-public__ext-link"
							target="_blank"
							rel="noopener noreferrer"
						>
							<i data-lucide="external-link" class="wpss-icon wpss-icon--sm" aria-hidden="true"></i>
							<?php esc_html_e( 'View project', 'wp-sell-services' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>
			<?php include wpss_locate_template( 'partials/portfolio-dialog.php' ); ?>
		<?php endforeach; ?>
	</div>
</div>
<?php \WPSellServices\Assets\ScriptRegistry::enqueue( 'wpss-portfolio-dialog', 'assets/js/portfolio-dialog.js' ); ?>

<?php
/**
 * Fires after the vendor portfolio grid.
 *
 * @since 1.1.0
 *
 * @param int $vendor_id Vendor user ID.
 */
do_action( 'wpss_after_vendor_portfolio', $vendor_id );

