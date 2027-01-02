<?php
/**
 * Featured Services Block
 *
 * Displays featured services in a carousel or grid.
 *
 * @package WPSellServices\Blocks
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * FeaturedServices class.
 *
 * @since 1.0.0
 */
class FeaturedServices extends AbstractBlock {

	/**
	 * Get block name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'featured-services';
	}

	/**
	 * Get block title.
	 *
	 * @return string
	 */
	public function get_title(): string {
		return __( 'Featured services', 'wp-sell-services' );
	}

	/**
	 * Get block description.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Display featured services in a carousel or grid.', 'wp-sell-services' );
	}

	/**
	 * Get block icon.
	 *
	 * @return string
	 */
	public function get_icon(): string {
		return 'star-filled';
	}

	/**
	 * Get block keywords.
	 *
	 * @return array
	 */
	public function get_keywords(): array {
		return array( 'featured', 'popular', 'carousel', 'slider', 'top' );
	}

	/**
	 * Get block attributes.
	 *
	 * @return array
	 */
	public function get_attributes(): array {
		return array(
			'layout'     => array(
				'type'    => 'string',
				'default' => 'carousel',
			),
			'columns'    => array(
				'type'    => 'integer',
				'default' => 4,
			),
			'limit'      => array(
				'type'    => 'integer',
				'default' => 8,
			),
			// Off by default: motion that starts by itself needs the owner's opt-in (WCAG 2.2.2).
			'autoplay'   => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'interval'   => array(
				'type'    => 'integer',
				'default' => 5000,
			),
			'showDots'   => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'showArrows' => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'showRating' => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'showPrice'  => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'title'      => array(
				'type'    => 'string',
				'default' => '',
			),
		);
	}

	/**
	 * Render the block.
	 *
	 * @param array  $attributes Block attributes.
	 * @param string $content    Block content.
	 * @return string
	 */
	public function render( array $attributes, string $content = '' ): string {
		wpss_enqueue_frontend_assets();

		$this->start_render();

		$defaults = array(
			'layout'     => 'carousel',
			'columns'    => 4,
			'limit'      => 8,
			'autoplay'   => false,
			'interval'   => 5000,
			'showDots'   => true,
			'showArrows' => true,
			'showRating' => true,
			'showPrice'  => true,
			'title'      => __( 'Featured services', 'wp-sell-services' ),
		);

		$attributes = wp_parse_args( $attributes, $defaults );

		// Featured services, best rated first, through the one sort every
		// listing uses (it keeps a service with no rating yet, sorted last) and
		// with the one catalog rule: a vendor on vacation is not listed.
		$args = wpss_apply_service_sort(
			array(
				'post_type'      => 'wpss_service',
				'post_status'    => 'publish',
				'posts_per_page' => $attributes['limit'],
				'meta_query'     => array(
					array(
						'key'   => '_wpss_featured',
						'value' => '1',
					),
				),
				'author__not_in' => wpss_get_unlisted_seller_ids(),
			),
			'rating'
		);

		$query = new \WP_Query( $args );

		if ( ! $query->have_posts() ) {
			?>
			<div <?php echo $this->get_wrapper_attributes( $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() returns safe markup. ?>>
				<p class="wpss-no-featured"><?php esc_html_e( 'No featured services found.', 'wp-sell-services' ); ?></p>
			</div>
			<?php
			return $this->end_render();
		}

		$wrapper_classes = array(
			'wpss-featured-' . $attributes['layout'],
			'wpss-grid-cols-' . $attributes['columns'],
		);

		$carousel_data = '';
		if ( 'carousel' === $attributes['layout'] ) {
			$carousel_data = sprintf(
				'data-autoplay="%s" data-interval="%d" data-dots="%s" data-arrows="%s"',
				$attributes['autoplay'] ? 'true' : 'false',
				$attributes['interval'],
				$attributes['showDots'] ? 'true' : 'false',
				$attributes['showArrows'] ? 'true' : 'false'
			);
		}
		?>
		<div <?php echo $this->get_wrapper_attributes( $attributes, $wrapper_classes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() returns safe markup. ?> <?php echo $carousel_data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $carousel_data is built with sprintf using hardcoded attribute names and sanitized values. ?>>
			<?php if ( ! empty( $attributes['title'] ) ) : ?>
				<h2 class="wpss-featured-title"><?php echo esc_html( $attributes['title'] ); ?></h2>
			<?php endif; ?>

			<div class="wpss-featured-container">
				<?php if ( 'carousel' === $attributes['layout'] && $attributes['showArrows'] ) : ?>
					<button type="button" class="wpss-carousel-arrow wpss-carousel-prev" aria-label="<?php esc_attr_e( 'Previous', 'wp-sell-services' ); ?>">
						<i data-lucide="chevron-left" class="wpss-icon" aria-hidden="true"></i>
					</button>
				<?php endif; ?>

				<div class="wpss-featured-track">
					<div class="wpss-featured-slides">
						<?php
						// The shared card, so its theme override, wpss_service_card_* hooks, favourites and the one
						// rating source apply here too; this block drew its own copy (Basecamp 10545807826).
						wpss_prime_service_card_caches( $query->posts );
						$card_args = wpss_service_card_display( $attributes ) + array( 'wpss_featured_badge' => true );
						while ( $query->have_posts() ) :
							$query->the_post();
							echo '<div class="wpss-featured-slide">';
							wpss_get_template_part( 'content', 'service-card', $card_args );
							echo '</div>';
						endwhile;
						?>
					</div>
				</div>

				<?php if ( 'carousel' === $attributes['layout'] && $attributes['showArrows'] ) : ?>
					<button type="button" class="wpss-carousel-arrow wpss-carousel-next" aria-label="<?php esc_attr_e( 'Next', 'wp-sell-services' ); ?>">
						<i data-lucide="chevron-right" class="wpss-icon" aria-hidden="true"></i>
					</button>
				<?php endif; ?>
			</div>

			<?php if ( 'carousel' === $attributes['layout'] && $attributes['showDots'] ) : ?>
				<div class="wpss-carousel-dots"></div>
			<?php endif; ?>
		</div>
		<?php

		wp_reset_postdata();

		return $this->end_render();
	}
}
