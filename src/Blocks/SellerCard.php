<?php
/**
 * Seller Card Block
 *
 * Displays seller profile information in a card format.
 *
 * @package WPSellServices\Blocks
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * SellerCard class.
 *
 * @since 1.0.0
 */
class SellerCard extends AbstractBlock {

	/**
	 * Get block name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'seller-card';
	}

	/**
	 * Get block title.
	 *
	 * @return string
	 */
	public function get_title(): string {
		return __( 'Vendor Card', 'wp-sell-services' );
	}

	/**
	 * Get block description.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Display a vendor profile card with stats.', 'wp-sell-services' );
	}

	/**
	 * Get block icon.
	 *
	 * @return string
	 */
	public function get_icon(): string {
		return 'businessman';
	}

	/**
	 * Get block keywords.
	 *
	 * @return array
	 */
	public function get_keywords(): array {
		return array( 'seller', 'vendor', 'profile', 'freelancer', 'user' );
	}

	/**
	 * Get block attributes.
	 *
	 * @return array
	 */
	public function get_attributes(): array {
		return array(
			'userId'       => array(
				'type'    => 'integer',
				'default' => 0,
			),
			'showBio'      => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'showStats'    => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'showRating'   => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'showServices' => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'showButton'   => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'layout'       => array(
				'type'    => 'string',
				'default' => 'vertical',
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

		$defaults = array(
			'userId'       => 0,
			'showBio'      => true,
			'showStats'    => true,
			'showRating'   => true,
			'showServices' => true,
			'showButton'   => true,
			'layout'       => 'vertical',
		);

		$attributes = wp_parse_args( $attributes, $defaults );

		// Get user ID - use current user if not specified.
		$user_id = $attributes['userId'] ?: get_current_user_id();

		if ( ! $user_id ) {
			return '';
		}

		$user = get_userdata( $user_id );

		if ( ! $user ) {
			return '';
		}

		// Buffer only once there is a card to render: the early returns above left a buffer open, swallowing the rest of the page.
		$this->start_render();

		// Canonical vendor data lives in the wpss_vendor_profiles table (1.2.0
		// migration) — the old wpss_seller_title / wpss_avg_response_time /
		// wpss_last_active user-meta keys were never written.
		$profile = wpss_get_vendor( $user_id );

		// Get seller stats.
		$stats = $this->get_seller_stats( $user_id, $profile );

		$wrapper_classes = array( 'wpss-seller-layout-' . $attributes['layout'] );
		?>
		<div <?php echo $this->get_wrapper_attributes( $attributes, $wrapper_classes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() returns safe markup. ?>>
			<div class="wpss-seller-card-inner">
				<div class="wpss-seller-header">
					<div class="wpss-seller-avatar">
						<?php echo get_avatar( $user_id, 80 ); ?>
						<?php if ( $stats['is_online'] ) : ?>
							<span class="wpss-online-status" title="<?php esc_attr_e( 'Online', 'wp-sell-services' ); ?>"></span>
						<?php endif; ?>
					</div>

					<div class="wpss-seller-info">
						<h3 class="wpss-seller-name"><?php echo esc_html( $user->display_name ); ?></h3>

						<?php
						$title = $profile ? $profile->title : '';
						if ( $title ) :
							?>
							<p class="wpss-seller-title"><?php echo esc_html( $title ); ?></p>
						<?php endif; ?>

						<?php if ( $attributes['showRating'] && $stats['rating'] ) : ?>
							<div class="wpss-seller-rating">
								<i data-lucide="star" class="wpss-icon wpss-star filled" aria-hidden="true"></i>
								<span class="wpss-rating-value"><?php echo esc_html( number_format_i18n( $stats['rating'], 1 ) ); // not-money: a star rating ?></span>
								<span class="wpss-review-count">(<?php echo esc_html( $stats['reviews'] ); ?>)</span>
							</div>
						<?php endif; ?>
					</div>
				</div>

				<?php if ( $attributes['showBio'] ) : ?>
					<?php
					$bio = wpss_get_vendor_bio( (int) $user_id );
					if ( $bio ) :
						?>
						<div class="wpss-seller-bio">
							<?php echo wp_kses_post( wpautop( $bio ) ); ?>
						</div>
					<?php endif; ?>
				<?php endif; ?>

				<?php if ( $attributes['showStats'] ) : ?>
					<div class="wpss-seller-stats">
						<div class="wpss-seller-stat">
							<span class="stat-value"><?php echo esc_html( $stats['services'] ); ?></span>
							<span class="stat-label"><?php esc_html_e( 'Services', 'wp-sell-services' ); ?></span>
						</div>
						<div class="wpss-seller-stat">
							<span class="stat-value"><?php echo esc_html( $stats['orders_completed'] ); ?></span>
							<span class="stat-label"><?php esc_html_e( 'Completed', 'wp-sell-services' ); ?></span>
						</div>
						<div class="wpss-seller-stat">
							<span class="stat-value"><?php echo esc_html( $stats['response_time'] ); ?></span>
							<span class="stat-label"><?php esc_html_e( 'Response', 'wp-sell-services' ); ?></span>
						</div>
					</div>
				<?php endif; ?>

				<?php if ( $attributes['showServices'] ) : ?>
					<?php $this->render_seller_services( $user_id ); ?>
				<?php endif; ?>

				<?php if ( $attributes['showButton'] ) : ?>
					<div class="wpss-seller-actions">
						<a href="<?php echo esc_url( wpss_get_vendor_url( $user_id ) ); ?>" class="wpss-btn wpss-btn--primary">
							<?php esc_html_e( 'View profile', 'wp-sell-services' ); ?>
						</a>
						<?php if ( get_current_user_id() !== (int) $user_id && ! wpss_vendor_status_block( (int) $user_id ) ) : ?>
							<a href="<?php echo esc_url( add_query_arg( 'contact', $user_id, wpss_get_vendor_url( $user_id ) ) ); ?>" class="wpss-btn wpss-btn--secondary">
								<?php esc_html_e( 'Contact', 'wp-sell-services' ); ?>
							</a>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php

		return $this->end_render();
	}

	/**
	 * Get seller statistics.
	 *
	 * @param int                                       $user_id User ID.
	 * @param \WPSellServices\Models\VendorProfile|null $profile Vendor profile (canonical wpss_vendor_profiles row).
	 * @return array
	 */
	private function get_seller_stats( int $user_id, ?\WPSellServices\Models\VendorProfile $profile = null ): array {
		global $wpdb;

		// Count services.
		$services = count_user_posts( $user_id, 'wpss_service', true );

		// Count completed orders.
		$is_order         = wpss_order_rows_sql();
		$orders_completed = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wpss_orders
				WHERE vendor_id = %d AND status = 'completed' AND {$is_order}",
				$user_id
			)
		);

		// Calculate average rating. Match the canonical vendor-rating query used
		// everywhere else (VendorProfileRepository, ReviewRepository,
		// VendorsController): only APPROVED customer-to-vendor reviews count.
		// Without these filters the card averaged in pending/rejected reviews
		// and vendor->customer reviews, so its stars diverged from the profile.
		// One scan, not two. The average and the count had identical WHERE
		// clauses and were run as separate queries, so every seller card scanned
		// wpss_reviews twice for the same rows. Aggregating both in one pass also
		// removes the chance of the two disagreeing if a review is approved
		// between them.
		$review_stats = ( new \WPSellServices\Database\Repositories\ReviewRepository() )->rating_stats( 'vendor_id', $user_id );

		$rating  = $review_stats['average'];
		$reviews = $review_stats['count'];

		// Response time comes from the response_time_hours column on the
		// canonical wpss_vendor_profiles table.
		$response_time = $profile && $profile->response_time > 0
			? $profile->get_response_time_label()
			: __( 'N/A', 'wp-sell-services' );

		// Check if online (active in last 15 minutes). _wpss_last_active is
		// the canonical presence key (VendorService::update_last_active()),
		// also used by templates/partials/vendor-card.php.
		$last_active = get_user_meta( $user_id, '_wpss_last_active', true );
		$is_online   = $last_active && ( time() - strtotime( $last_active ) ) < 900;

		return array(
			'services'         => $services,
			'orders_completed' => $orders_completed,
			'rating'           => $rating,
			'reviews'          => $reviews,
			'response_time'    => $response_time,
			'is_online'        => $is_online,
		);
	}

	/**
	 * Render seller's services.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	private function render_seller_services( int $user_id ): void {
		// The shared sort keeps a service that has no rating yet; ordering by
		// meta_key left a new seller's card with no services at all.
		$services = get_posts(
			wpss_apply_service_sort(
				array(
					'post_type'        => 'wpss_service',
					'post_status'      => 'publish',
					'author'           => $user_id,
					'posts_per_page'   => 3,
					'suppress_filters' => false, // The sort is a posts_clauses filter.
				),
				'rating'
			)
		);

		if ( empty( $services ) ) {
			return;
		}
		?>
		<div class="wpss-seller-services">
			<h4 class="wpss-seller-services-title"><?php esc_html_e( 'Popular services', 'wp-sell-services' ); ?></h4>
			<ul class="wpss-seller-services-list">
				<?php foreach ( $services as $service ) : ?>
					<li>
						<a href="<?php echo esc_url( get_permalink( $service ) ); ?>">
							<?php if ( has_post_thumbnail( $service ) ) : ?>
								<?php echo get_the_post_thumbnail( $service, 'thumbnail' ); ?>
							<?php endif; ?>
							<span><?php echo esc_html( get_the_title( $service ) ); ?></span>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}
}
