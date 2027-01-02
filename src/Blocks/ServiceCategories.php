<?php
/**
 * Service Categories Block
 *
 * Displays service categories in various layouts.
 *
 * @package WPSellServices\Blocks
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * ServiceCategories class.
 *
 * @since 1.0.0
 */
class ServiceCategories extends AbstractBlock {

	/**
	 * Get block name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'service-categories';
	}

	/**
	 * Get block title.
	 *
	 * @return string
	 */
	public function get_title(): string {
		return __( 'Service categories', 'wp-sell-services' );
	}

	/**
	 * Get block description.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Display service categories in a grid or list.', 'wp-sell-services' );
	}

	/**
	 * Get block icon.
	 *
	 * @return string
	 */
	public function get_icon(): string {
		return 'category';
	}

	/**
	 * Get block keywords.
	 *
	 * @return array
	 */
	public function get_keywords(): array {
		return [ 'categories', 'taxonomy', 'navigation', 'browse' ];
	}

	/**
	 * Get block attributes.
	 *
	 * @return array
	 */
	public function get_attributes(): array {
		return [
			'layout'     => [
				'type'    => 'string',
				'default' => 'grid',
			],
			'columns'    => [
				'type'    => 'integer',
				'default' => 4,
			],
			'showCount'  => [
				'type'    => 'boolean',
				'default' => true,
			],
			'showIcon'   => [
				'type'    => 'boolean',
				'default' => true,
			],
			'showImage'  => [
				'type'    => 'boolean',
				'default' => false,
			],

			/*
			 * true, matching assets/js/blocks.js.
			 *
			 * Gutenberg omits an attribute equal to its default from the saved
			 * markup. The editor defaulted this to true and previewed empty
			 * categories hidden; PHP defaulted to false, so the frontend fell
			 * back to false and showed them - the toggle visibly ON while doing
			 * the opposite (Basecamp 10308602331). The editor's behaviour is the
			 * one owners have been seeing and expecting, so PHP moves to match.
			 */
			'hideEmpty'  => [
				'type'    => 'boolean',
				'default' => true,
			],
			'parentOnly' => [
				'type'    => 'boolean',
				'default' => false,
			],
			'maxItems'   => [
				'type'    => 'integer',
				'default' => 8,
			],
			'orderBy'    => [
				'type'    => 'string',
				'default' => 'name',
			],
			'order'      => [
				'type'    => 'string',
				'default' => 'ASC',
			],
		];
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

		$defaults = [
			'layout'     => 'grid',
			'columns'    => 4,
			'showCount'  => true,
			'showIcon'   => true,
			'showImage'  => false,
			// Second copy of the same default; both must agree with blocks.js.
			'hideEmpty'  => true,
			'parentOnly' => false,
			'maxItems'   => 8,
			'orderBy'    => 'name',
			'order'      => 'ASC',
		];

		$attributes = wp_parse_args( $attributes, $defaults );

		$args = [
			'taxonomy'   => 'wpss_service_category',
			'hide_empty' => $attributes['hideEmpty'],
			'number'     => $attributes['maxItems'],
			'orderby'    => $attributes['orderBy'],
			'order'      => $attributes['order'],
		];

		if ( $attributes['parentOnly'] ) {
			$args['parent'] = 0;
		}

		$categories = get_terms( $args );

		if ( is_wp_error( $categories ) || empty( $categories ) ) {
			?>
			<div <?php echo $this->get_wrapper_attributes( $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() returns safe markup. ?>>
				<p class="wpss-no-categories"><?php esc_html_e( 'No categories found.', 'wp-sell-services' ); ?></p>
			</div>
			<?php
			return $this->end_render();
		}

		// One query for the whole grid (see the card partial for why the term's
		// own count cannot be used).
		$service_counts = wpss_get_category_service_counts( wp_list_pluck( $categories, 'term_id' ) );

		$wrapper_classes = [
			'wpss-categories-' . $attributes['layout'],
			'wpss-grid-cols-' . $attributes['columns'],
		];
		?>
		<div <?php echo $this->get_wrapper_attributes( $attributes, $wrapper_classes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() returns safe markup. ?>>
			<div class="wpss-categories-list">
				<?php
				foreach ( $categories as $category ) :
					// ONE category card, the theme-overridable partial - the same one
					// [wpss_service_categories] renders. This block owned a private
					// render_category_card() and the shortcode owned different inline
					// markup, so a theme override applied to neither and the two drifted
					// in heading level, icon markup and image handling.
					wpss_get_template_part(
						'partials/category-card',
						'',
						[
							'category'       => $category,
							'show_count'     => (bool) $attributes['showCount'],
							'show_icon'      => (bool) $attributes['showIcon'],
							'show_image'     => (bool) $attributes['showImage'],
							'service_counts' => $service_counts,
						]
					);
				endforeach;
				?>
			</div>
		</div>
		<?php

		return $this->end_render();
	}
}
