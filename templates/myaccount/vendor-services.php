<?php
/**
 * Vendor Services - My Account Template
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/myaccount/vendor-services.php
 *
 * @package WPSellServices\Templates
 * @since   1.0.0
 * @version 2.1.1
 *
 * @var array $services       WordPress posts.
 * @var int   $services_pages Number of pages, when the list is paginated.
 * @var int   $services_current Current page, when the list is paginated (defaults to the paged query var).
 * @var int   $user_id  Current user ID.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fires before the vendor services content.
 *
 * @since 1.1.0
 *
 * @param int $user_id Current user ID.
 */
do_action( 'wpss_vendor_services_before', $user_id );
?>

<div class="wpss-vendor-services">
	<div class="wpss-services-header">
		<h2><?php esc_html_e( 'My services', 'wp-sell-services' ); ?></h2>
		<a href="<?php echo esc_url( wpss_get_service_editor_url() ); ?>" class="wpss-btn wpss-btn--primary">
			<?php esc_html_e( 'Add new service', 'wp-sell-services' ); ?>
		</a>
	</div>

	<?php if ( empty( $services ) ) : ?>
		<div class="wpss-no-services">
			<p><?php esc_html_e( 'You haven\'t created any services yet.', 'wp-sell-services' ); ?></p>
			<a href="<?php echo esc_url( wpss_get_service_editor_url() ); ?>" class="wpss-btn wpss-btn--primary">
				<?php esc_html_e( 'Create your first service', 'wp-sell-services' ); ?>
			</a>
		</div>
	<?php else : ?>
		<div class="wpss-services-grid">
			<?php foreach ( $services as $service_post ) : ?>
				<?php
				$service = \WPSellServices\Models\Service::from_post( $service_post );
				?>
				<div class="wpss-service-card">
					<div class="wpss-service-image">
						<?php if ( $service->thumbnail_id ) : ?>
							<img src="<?php echo esc_url( $service->get_thumbnail_url( 'medium' ) ); ?>" alt="">
						<?php else : ?>
							<div class="wpss-no-image"><?php esc_html_e( 'No image', 'wp-sell-services' ); ?></div>
						<?php endif; ?>
						<span class="wpss-service-status wpss-status-<?php echo esc_attr( $service->status ); ?>">
							<?php echo esc_html( get_post_status_object( $service->status )->label ); ?>
						</span>
					</div>
					<div class="wpss-service-info">
						<h3 class="wpss-service-title">
							<a href="<?php echo esc_url( wpss_get_service_editor_url( (int) $service->id ) ); ?>">
								<?php echo esc_html( $service->title ); ?>
							</a>
						</h3>
						<div class="wpss-service-meta">
							<span class="wpss-service-price">
								<?php
								$price = $service->get_starting_price();
								if ( $price > 0 ) {
									/* translators: %s: price */
									printf( esc_html__( 'From %s', 'wp-sell-services' ), wp_kses_post( wpss_format_price( $price ) ) );
								} else {
									esc_html_e( 'Price not set', 'wp-sell-services' );
								}
								?>
							</span>
							<span class="wpss-service-stats">
								<?php if ( $service->rating > 0 ) : ?>
									<span class="wpss-rating"><i data-lucide="star" class="wpss-icon wpss-star filled" aria-hidden="true"></i> <?php echo esc_html( number_format_i18n( $service->rating, 1 ) ); // not-money: a star rating ?></span>
									<span class="wpss-reviews">(<?php echo esc_html( $service->review_count ); ?>)</span>
								<?php endif; ?>
								<span class="wpss-orders"><?php echo esc_html( $service->orders_completed ); ?> <?php esc_html_e( 'orders', 'wp-sell-services' ); ?></span>
							</span>
						</div>
						<div class="wpss-service-actions">
							<a href="<?php echo esc_url( wpss_get_service_editor_url( (int) $service->id ) ); ?>" class="wpss-btn wpss-btn--sm wpss-btn--secondary">
								<?php esc_html_e( 'Edit', 'wp-sell-services' ); ?>
							</a>
							<a href="<?php echo esc_url( $service->get_permalink() ); ?>" class="wpss-btn wpss-btn--sm wpss-btn--secondary" target="_blank">
								<?php esc_html_e( 'View', 'wp-sell-services' ); ?>
							</a>
						</div>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php if ( ! empty( $services_pages ) && $services_pages > 1 ) : ?>
			<nav class="wpss-pagination" aria-label="<?php esc_attr_e( 'Services pages', 'wp-sell-services' ); ?>">
				<?php
				echo wp_kses_post(
					paginate_links(
						array(
							'total'   => (int) $services_pages,
							'current' => $services_current ?? max( 1, (int) get_query_var( 'paged' ) ),
						)
					)
				);
				?>
			</nav>
		<?php endif; ?>
	<?php endif; ?>
</div>

<?php
/**
 * Fires after the vendor services content.
 *
 * @since 1.1.0
 *
 * @param int $user_id Current user ID.
 */
do_action( 'wpss_vendor_services_after', $user_id );
?>
