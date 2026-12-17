<?php
/**
 * Template: Vendor Profile content
 *
 * The body of a vendor's public profile, with no page chrome. The profile route prints it inside
 * vendor/profile.php (header and footer); the [wpss_vendor_profile] shortcode returns it inside the
 * page it is placed on, so it never prints a second document.
 *
 * Override this template by copying to:
 * yourtheme/wp-sell-services/vendor/profile-content.php
 *
 * Available Hooks:
 *
 * - wpss_before_vendor_profile (action)
 *   Fires before the vendor profile wrapper.
 *   @param int $vendor_id Vendor user ID.
 *
 * - wpss_vendor_profile_header (action)
 *   Cover image and avatar area.
 *   @param int $vendor_id Vendor user ID.
 *
 * - wpss_vendor_profile_bio (action)
 *   About/description area.
 *   @param int $vendor_id Vendor user ID.
 *
 * - wpss_vendor_profile_stats (action)
 *   Statistics display area.
 *   @param int $vendor_id Vendor user ID.
 *
 * - wpss_vendor_profile_services (action)
 *   Services grid area.
 *   @param int $vendor_id Vendor user ID.
 *
 * - wpss_vendor_profile_reviews (action)
 *   Reviews section area.
 *   @param int $vendor_id Vendor user ID.
 *
 * - wpss_vendor_profile_sidebar (action)
 *   Profile sidebar area - stats, skills, languages.
 *   @param int $vendor_id Vendor user ID.
 *
 * - wpss_after_vendor_profile (action)
 *   Fires after the vendor profile wrapper.
 *   @param int $vendor_id Vendor user ID.
 *
 * @package WPSellServices\Templates
 * @since   2.1.0
 * @version 2.1.0
 *
 * @var int $vendor_id Vendor user ID.
 */

defined( 'ABSPATH' ) || exit;

use WPSellServices\Services\VendorService;
use WPSellServices\Models\VendorProfile;

// Get vendor ID from global (set by TemplateLoader) or query var.
if ( empty( $vendor_id ) ) {
	global $wpss_vendor_id;
	$vendor_id = $wpss_vendor_id ?: get_query_var( 'wpss_vendor' );
}

if ( ! $vendor_id ) {
	return;
}

$vendor = get_userdata( $vendor_id );

// Use VendorService to check vendor status and get profile from database.
$vendor_service = new VendorService();

if ( ! $vendor || ! $vendor_service->is_vendor( $vendor_id ) ) {
	echo '<div class="wpss-notice wpss-notice-error">' . esc_html__( 'Vendor not found.', 'wp-sell-services' ) . '</div>';
	return;
}

// Get vendor profile from database (not user meta).
$profile = $vendor_service->get_profile( $vendor_id );

// Get vendor data from profile object (database) with fallbacks.
$tagline       = $profile->tagline ?? '';
$bio           = wpss_get_vendor_bio( (int) $vendor_id );
$skills        = ! empty( $profile->skills ) ? json_decode( $profile->skills, true ) : [];
$languages     = ! empty( $profile->languages ) ? json_decode( $profile->languages, true ) : [];
$response_time = $vendor_service->get_response_time( $vendor_id );
// Shared resolver: renders a stored code as its country name, and leaves
// legacy free-text values readable rather than blanking them.
$country       = wpss_get_country_name( (string) ( $profile->country ?? '' ) );
// The profile row's created_at, the date admin shows (the user meta this read
// was never written, so it fell back to the account's registration date).
$member_since  = ! empty( $profile->created_at ) ? $profile->created_at : $vendor->user_registered;
$is_verified   = ( $profile->verification_tier ?? '' ) === VendorProfile::TIER_PRO;
$social_links  = ! empty( $profile->social_links ) ? json_decode( $profile->social_links, true ) : [];

// Stats from profile (cached in database).
// avg_rating / total_reviews are the columns ReviewService keeps current;
// rating_avg / rating_count do not exist, so the header never showed a rating.
$rating_avg       = (float) ( $profile->avg_rating ?? 0 );
$rating_count     = (int) ( $profile->total_reviews ?? 0 );
$completed_orders = (int) ( $profile->completed_orders ?? 0 );

// Get services (limited for display grid).
$services = get_posts(
	[
		'post_type'      => 'wpss_service',
		'post_status'    => 'publish',
		'author'         => $vendor_id,
		'posts_per_page' => 6,
	]
);

// Total published service count (for sidebar stats and "View all" link).
$total_services = wpss_count_vendor_services( (int) $vendor_id );

// Get reviews.
// Show the first 10 to match the load-more JS, which requests page 2 at
// per_page 10 (offset 10). Rendering only 5 here meant "View all reviews"
// jumped straight to offset 10 and permanently skipped reviews #6-10.
$reviews = array_map(
	array( \WPSellServices\Models\Review::class, 'from_db' ),
	( new \WPSellServices\Database\Repositories\ReviewRepository() )->get_by_vendor( (int) $vendor_id, array( 'limit' => 10 ) )
);


/**
 * Hook: wpss_before_vendor_profile
 *
 * @param int $vendor_id Vendor user ID.
 */
do_action( 'wpss_before_vendor_profile', $vendor_id );
?>

<div class="wpss-vendor-profile">
	<div class="wpss-container">
		<?php
		// Home > Vendors > this vendor; with no directory page the Vendors crumb is dropped.
		$vendors_page = wpss_get_vendors_page_id();
		$crumbs       = $vendors_page ? array( array( (string) get_post_field( 'post_title', $vendors_page ), (string) get_permalink( $vendors_page ) ) ) : array();
		$crumbs[]     = array( $vendor->display_name, '' );
		wpss_render_breadcrumb( $crumbs );
		?>
		<?php
		/*
		 * Availability first, before anything the buyer might act on.
		 *
		 * This page had no vacation notice at all - a vendor could switch
		 * Availability on in their dashboard and a buyer browsing their profile
		 * saw nothing, ordered, and found out afterwards (Basecamp 10304941561).
		 * Same renderer the single-service page uses, so the two cannot drift.
		 */
		wpss_render_vendor_vacation_notice( (int) $vendor_id );
		?>

		<!-- Profile Header -->
		<div class="wpss-profile-header">
			<?php
			/**
			 * Hook: wpss_vendor_profile_header
			 *
			 * Fires in the vendor profile header area (cover/avatar).
			 * Use this to add custom header content or badges.
			 *
			 * @since 1.0.0
			 *
			 * @param int $vendor_id Vendor user ID.
			 */
			do_action( 'wpss_vendor_profile_header', $vendor_id );
			?>

			<div class="wpss-profile-cover">
				<?php
				// Get cover image from profile database record.
				$cover_image = $profile->cover_image_id ?? 0;
				if ( $cover_image ) :
					?>
					<img src="<?php echo esc_url( wp_get_attachment_url( $cover_image ) ); ?>" alt="">
				<?php endif; ?>
			</div>

			<div class="wpss-profile-info">
				<div class="wpss-profile-avatar">
					<img src="<?php echo esc_url( get_avatar_url( $vendor_id, [ 'size' => 150 ] ) ); ?>"
						 alt="<?php echo esc_attr( $vendor->display_name ); ?>">
					<?php if ( $is_verified ) : ?>
						<span class="wpss-verified-badge" title="<?php esc_attr_e( 'Verified vendor', 'wp-sell-services' ); ?>">
							<i data-lucide="badge-check" class="wpss-icon wpss-icon--lg" aria-hidden="true"></i>
						</span>
					<?php endif; ?>
				</div>

				<div class="wpss-profile-details">
					<h1 class="wpss-profile-name">
						<?php echo esc_html( $vendor->display_name ); ?>
						<?php
						$vendor_profile_obj = VendorProfile::get_by_user_id( $vendor_id );
						if ( $vendor_profile_obj ) :
							$wpss_badge_profile = $vendor_profile_obj;
							$wpss_badge_size    = 'lg';
							$wpss_badge_full    = true;
							include wpss_locate_template( 'partials/vendor-level-badge.php' );
						endif;
						?>
					</h1>

					<?php if ( $tagline ) : ?>
						<p class="wpss-profile-tagline"><?php echo esc_html( $tagline ); ?></p>
					<?php endif; ?>

					<div class="wpss-profile-meta">
						<?php if ( $rating_count > 0 ) : ?>
							<span class="wpss-meta-item wpss-rating">
								<i data-lucide="star" class="wpss-icon wpss-star filled" aria-hidden="true"></i>
								<?php echo esc_html( number_format_i18n( $rating_avg, 1 ) ); // not-money: a star rating ?>
								<span class="wpss-rating-count">
									<?php
									printf(
										/* translators: %d: review count */
										esc_html( _n( '(%d review)', '(%d reviews)', $rating_count, 'wp-sell-services' ) ),
										absint( $rating_count )
									);
									?>
								</span>
							</span>
						<?php endif; ?>

						<?php if ( $completed_orders > 0 ) : ?>
							<span class="wpss-meta-item wpss-orders">
								<?php
								printf(
									/* translators: %d: number of completed orders */
									esc_html( _n( '%d order completed', '%d orders completed', $completed_orders, 'wp-sell-services' ) ),
									absint( $completed_orders )
								);
								?>
							</span>
						<?php endif; ?>

						<?php if ( $country ) : ?>
							<span class="wpss-meta-item wpss-location">
								<span class="wpss-icon-location"></span>
								<?php echo esc_html( $country ); ?>
							</span>
						<?php endif; ?>

						<span class="wpss-meta-item wpss-member-since">
							<?php
							printf(
								/* translators: %s: date */
								esc_html__( 'Member since %s', 'wp-sell-services' ),
								esc_html( wpss_date_label( $member_since, '—', 'F Y' ) )
							);
							?>
						</span>
					</div>
				</div>

				<div class="wpss-profile-actions">
					<?php // A vendor the server refuses messages to (suspended, banned, rejected) offers no Contact me. ?>
					<?php $wpss_takes_messages = ! wpss_vendor_status_block( (int) $vendor_id ); ?>
					<?php if ( $wpss_takes_messages && is_user_logged_in() && get_current_user_id() !== $vendor_id ) : ?>
						<button type="button" class="wpss-btn wpss-btn--primary wpss-contact-btn"
							data-vendor="<?php echo esc_attr( $vendor_id ); ?>">
							<?php esc_html_e( 'Contact me', 'wp-sell-services' ); ?>
						</button>
					<?php elseif ( $wpss_takes_messages && ! is_user_logged_in() ) : ?>
						<a href="<?php echo esc_url( wp_login_url( wpss_get_vendor_url( $vendor_id ) ) ); ?>" class="wpss-btn wpss-btn--primary">
							<?php esc_html_e( 'Contact me', 'wp-sell-services' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>
		</div>

		<div class="wpss-profile-layout">
			<main class="wpss-profile-main">
				<?php
				$intro_video_embed = isset( $profile->intro_video_url ) && '' !== $profile->intro_video_url
					? wpss_render_video_embed( $profile->intro_video_url, sprintf( /* translators: %s: vendor display name */ __( 'Intro video from %s', 'wp-sell-services' ), $profile->display_name ) )
					: '';
				?>
				<?php if ( '' !== $intro_video_embed ) : ?>
					<section class="wpss-profile-section wpss-profile-section--video">
						<h2><?php esc_html_e( 'Video introduction', 'wp-sell-services' ); ?></h2>
						<?php echo $intro_video_embed; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Helper returns an HTML fragment with escaped attributes. ?>
					</section>
				<?php endif; ?>

				<!-- About -->
				<?php if ( $bio ) : ?>
					<section class="wpss-profile-section">
						<h2><?php esc_html_e( 'About', 'wp-sell-services' ); ?></h2>
						<div class="wpss-profile-bio">
							<?php echo wp_kses_post( wpautop( $bio ) ); ?>
						</div>

						<?php
						/**
						 * Hook: wpss_vendor_profile_bio
						 *
						 * Fires after the vendor bio/description area.
						 * Use this to add additional profile information.
						 *
						 * @since 1.0.0
						 *
						 * @param int $vendor_id Vendor user ID.
						 */
						do_action( 'wpss_vendor_profile_bio', $vendor_id );
						?>
					</section>
				<?php endif; ?>

				<!-- Services -->
				<section class="wpss-profile-section">
					<h2><?php esc_html_e( 'Services', 'wp-sell-services' ); ?></h2>

					<?php
					/**
					 * Hook: wpss_vendor_profile_services
					 *
					 * Fires before the services grid display.
					 * Use this to add custom service filters or sorting.
					 *
					 * @since 1.0.0
					 *
					 * @param int $vendor_id Vendor user ID.
					 */
					do_action( 'wpss_vendor_profile_services', $vendor_id );
					?>

					<?php if ( ! empty( $services ) ) : ?>
						<div class="wpss-services-grid wpss-services-grid--3">
							<?php foreach ( $services as $service_post ) : ?>
								<?php
								global $post;
								$post = $service_post;
								setup_postdata( $post );
								wpss_get_template_part( 'content', 'service-card' );
								?>
							<?php endforeach; ?>
							<?php wp_reset_postdata(); ?>
						</div>

						<?php if ( $total_services > 6 ) : ?>
							<p class="wpss-view-all">
								<a href="<?php echo esc_url( add_query_arg( 'vendor', $vendor_id, get_post_type_archive_link( 'wpss_service' ) ) ); ?>">
									<?php
									printf(
										/* translators: %d: number of services */
										esc_html__( 'View all %d services', 'wp-sell-services' ),
										absint( $total_services )
									);
									?>
									&rarr;
								</a>
							</p>
						<?php endif; ?>
					<?php else : ?>
						<div class="wpss-empty-state">
							<div class="wpss-empty-state__icon">
								<?php echo \WPSellServices\Services\Icon::render( 'briefcase', array( 'width' => '48', 'height' => '48' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</div>
							<h3 class="wpss-empty-state__title"><?php esc_html_e( 'No services yet', 'wp-sell-services' ); ?></h3>
							<p class="wpss-empty-state__body"><?php esc_html_e( 'This vendor hasn\'t published any services. Check back soon or browse other vendors.', 'wp-sell-services' ); ?></p>
							<a href="<?php echo esc_url( wpss_get_page_url( 'services_page' ) ); ?>" class="wpss-btn wpss-btn--primary"><?php esc_html_e( 'Browse services', 'wp-sell-services' ); ?></a>
						</div>
					<?php endif; ?>
				</section>

				<?php
				// Portfolio section.
				$portfolio_service = new \WPSellServices\Services\PortfolioService();
				// Every item the vendor added, featured ones pinned first (get_by_vendor orders by is_featured DESC).
				/**
				 * Filters how many portfolio items the public vendor profile shows.
				 *
				 * @since 1.9.3
				 *
				 * @param int $limit     Items to show, 24 by default.
				 * @param int $vendor_id Vendor user ID.
				 */
				$portfolio_items   = $portfolio_service->get_by_vendor( $vendor_id, array( 'limit' => (int) apply_filters( 'wpss_profile_portfolio_limit', 24, $vendor_id ) ) );

				if ( ! empty( $portfolio_items ) ) :
				?>
				<div class="wpss-profile-section wpss-profile-portfolio">
					<h2 class="wpss-profile-section__title">
						<?php esc_html_e( 'Portfolio', 'wp-sell-services' ); ?>
					</h2>
					<?php
					wpss_get_template(
						'partials/vendor-portfolio.php',
						array(
							'portfolio_items' => $portfolio_items,
							'vendor_id'       => $vendor_id,
						)
					);
					?>
				</div>
				<?php endif; ?>

				<!-- Reviews -->
				<section class="wpss-profile-section">
					<h2>
						<?php esc_html_e( 'Reviews', 'wp-sell-services' ); ?>
						<?php if ( $rating_count > 0 ) : ?>
							<span class="wpss-section-meta">
								<?php echo esc_html( number_format_i18n( $rating_avg, 1 ) ); // not-money: a star rating ?>
								<i data-lucide="star" class="wpss-icon wpss-star filled" aria-hidden="true"></i>
								(<?php echo esc_html( $rating_count ); ?>)
							</span>
						<?php endif; ?>
					</h2>

					<?php
					/**
					 * Hook: wpss_vendor_profile_reviews
					 *
					 * Fires before the reviews list display.
					 * Use this to add review filters or sorting options.
					 *
					 * @since 1.0.0
					 *
					 * @param int $vendor_id Vendor user ID.
					 */
					do_action( 'wpss_vendor_profile_reviews', $vendor_id );
					?>

					<?php if ( ! empty( $reviews ) ) : ?>
						<div class="wpss-reviews-list">
							<?php foreach ( $reviews as $wpss_review ) : ?>
								<div class="wpss-review">
									<?php
									$wpss_review_show_service = true;
									require wpss_locate_template( 'partials/review-body.php' );
									?>
								</div>
							<?php endforeach; ?>
						</div>

						<?php if ( $rating_count > 10 ) : ?>
							<p class="wpss-view-all">
								<button type="button" class="wpss-load-more-reviews" data-vendor="<?php echo esc_attr( $vendor_id ); ?>">
									<?php esc_html_e( 'View all reviews', 'wp-sell-services' ); ?> &rarr;
								</button>
							</p>
						<?php endif; ?>
					<?php else : ?>
						<div class="wpss-empty-state">
							<div class="wpss-empty-state__icon">
								<?php echo \WPSellServices\Services\Icon::render( 'star', array( 'width' => '48', 'height' => '48' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</div>
							<h3 class="wpss-empty-state__title"><?php esc_html_e( 'No reviews yet', 'wp-sell-services' ); ?></h3>
							<p class="wpss-empty-state__body"><?php esc_html_e( 'Be the first to buy and review this vendor\'s work.', 'wp-sell-services' ); ?></p>
						</div>
					<?php endif; ?>
				</section>
			</main>

			<aside class="wpss-profile-sidebar">
				<?php
				/**
				 * Hook: wpss_vendor_profile_stats
				 *
				 * Fires at the start of the vendor stats area.
				 * Use this to add custom statistics or badges.
				 *
				 * @since 1.0.0
				 *
				 * @param int $vendor_id Vendor user ID.
				 */
				do_action( 'wpss_vendor_profile_stats', $vendor_id );
				?>

				<!-- Quick Stats -->
				<div class="wpss-sidebar-card">
					<ul class="wpss-quick-stats">
						<?php if ( $response_time ) : ?>
							<li>
								<span class="wpss-stat-label"><?php esc_html_e( 'Avg. response time', 'wp-sell-services' ); ?></span>
								<span class="wpss-stat-value"><?php echo esc_html( $response_time ); ?></span>
							</li>
						<?php endif; ?>
						<li>
							<span class="wpss-stat-label"><?php esc_html_e( 'Active services', 'wp-sell-services' ); ?></span>
							<span class="wpss-stat-value"><?php echo esc_html( $total_services ); ?></span>
						</li>
						<li>
							<span class="wpss-stat-label"><?php esc_html_e( 'Orders completed', 'wp-sell-services' ); ?></span>
							<span class="wpss-stat-value"><?php echo esc_html( $completed_orders ); ?></span>
						</li>
					</ul>
				</div>

				<!-- Skills -->
				<?php if ( ! empty( $skills ) ) : ?>
					<div class="wpss-sidebar-card">
						<h4><?php esc_html_e( 'Skills', 'wp-sell-services' ); ?></h4>
						<div class="wpss-tags">
							<?php foreach ( $skills as $skill ) : ?>
								<span class="wpss-tag"><?php echo esc_html( $skill ); ?></span>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>

				<!-- Languages -->
				<?php if ( ! empty( $languages ) ) : ?>
					<div class="wpss-sidebar-card">
						<h4><?php esc_html_e( 'Languages', 'wp-sell-services' ); ?></h4>
						<ul class="wpss-languages-list">
							<?php foreach ( $languages as $language ) : ?>
								<li><?php echo esc_html( $language ); ?></li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>

				<!-- Social Links -->
				<?php
				// The icon spans this rendered (wpss-icon-twitter, ...) had no styles
				// anywhere, so buyers saw blank circles. The bundled Lucide carries no
				// brand logos, so each link is a generic icon plus the platform's
				// name, which is also its accessible name. Empty URLs are dropped
				// first so an all-empty set hides the whole card.
				$social_names = array(
					'twitter'   => 'X (Twitter)',
					'x'         => 'X',
					'linkedin'  => 'LinkedIn',
					'facebook'  => 'Facebook',
					'instagram' => 'Instagram',
					'github'    => 'GitHub',
					'youtube'   => 'YouTube',
					'dribbble'  => 'Dribbble',
					'behance'   => 'Behance',
					'website'   => __( 'Website', 'wp-sell-services' ),
				);
				$social_links = is_array( $social_links ) ? $social_links : array();
				// The Website field on the dashboard form is a profile column, not a social link.
				if ( ! empty( $profile->website ) && empty( $social_links['website'] ) ) {
					$social_links['website'] = $profile->website;
				}
				$social_links = array_filter( $social_links );
				?>
				<?php if ( ! empty( $social_links ) ) : ?>
					<div class="wpss-sidebar-card">
						<h4><?php esc_html_e( 'Connect', 'wp-sell-services' ); ?></h4>
						<ul class="wpss-social-links">
							<?php foreach ( $social_links as $platform => $url ) : ?>
								<li>
									<a href="<?php echo esc_url( $url ); ?>" class="wpss-social-link" target="_blank" rel="noopener noreferrer me">
										<i data-lucide="<?php echo esc_attr( 'website' === $platform ? 'globe' : 'external-link' ); ?>" class="wpss-icon wpss-icon--sm" aria-hidden="true"></i>
										<span><?php echo esc_html( $social_names[ $platform ] ?? ucfirst( (string) $platform ) ); ?></span>
									</a>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>

				<?php
				/**
				 * Filter additional vendor profile fields.
				 *
				 * Pro uses this to add PayPal payout email and other vendor fields.
				 *
				 * @since 1.1.0
				 *
				 * @param array $fields    Array of field HTML strings to render.
				 * @param int   $vendor_id Vendor user ID.
				 */
				$extra_profile_fields = apply_filters( 'wpss_vendor_profile_fields', array(), $vendor_id );

				if ( ! empty( $extra_profile_fields ) ) :
					ob_start();

					foreach ( $extra_profile_fields as $field ) {
						if ( is_array( $field ) ) {
							// Structured field definition (e.g. from Pro plugin).
							$label = trim( (string) ( $field['label'] ?? '' ) );
							$value = trim( (string) ( $field['value'] ?? '' ) );

							if ( '' !== $label && '' !== $value ) {
								printf(
									'<div class="wpss-profile-field"><dt>%s</dt><dd>%s</dd></div>',
									esc_html( $label ),
									esc_html( $value )
								);
							}
						} else {
							$sanitized_field = trim( wp_kses_post( (string) $field ) );

							if ( '' !== wp_strip_all_tags( $sanitized_field ) ) {
								echo $sanitized_field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							}
						}
					}

					$rendered_extra_profile_fields = trim( ob_get_clean() );

					if ( '' !== $rendered_extra_profile_fields ) :
						?>
						<div class="wpss-sidebar-card">
							<?php echo $rendered_extra_profile_fields; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</div>
						<?php
					endif;
				endif;
				?>

				<?php
				/**
				 * Hook: wpss_vendor_profile_sidebar
				 *
				 * Fires at the end of the vendor profile sidebar.
				 * Use this to add custom sidebar widgets or cards.
				 *
				 * @since 1.0.0
				 *
				 * @param int $vendor_id Vendor user ID.
				 */
				do_action( 'wpss_vendor_profile_sidebar', $vendor_id );
				?>
			</aside>
		</div>
	</div>
</div>

<?php
// Render contact modal for logged-in users who are not the vendor.
if ( is_user_logged_in() && get_current_user_id() !== $vendor_id ) :
	$response_time_display = $vendor_service->get_response_time( $vendor_id );
	?>
	<div id="wpss-contact-modal" class="wpss-modal" hidden role="dialog" aria-modal="true" aria-labelledby="wpss-contact-modal-title">
		<div class="wpss-modal__backdrop"></div>
		<div class="wpss-modal__dialog">
			<div class="wpss-modal__header">
				<h3 id="wpss-contact-modal-title" class="wpss-modal__title"><?php esc_html_e( 'Contact vendor', 'wp-sell-services' ); ?></h3>
				<button type="button" class="wpss-modal__close" aria-label="<?php esc_attr_e( 'Close', 'wp-sell-services' ); ?>">&times;</button>
			</div>

			<div class="wpss-modal__body">
				<div class="wpss-contact-vendor-info">
					<img src="<?php echo esc_url( get_avatar_url( $vendor_id, array( 'size' => 50 ) ) ); ?>"
						alt="<?php echo esc_attr( $vendor->display_name ); ?>"
						class="wpss-vendor-avatar">
					<div class="wpss-vendor-details">
						<strong><?php echo esc_html( $vendor->display_name ); ?></strong>
						<?php if ( $response_time_display ) : ?>
							<span class="wpss-response-time">
								<?php
								printf(
									/* translators: %s: response time */
									esc_html__( 'Usually responds in %s', 'wp-sell-services' ),
									esc_html( $response_time_display )
								);
								?>
							</span>
						<?php endif; ?>
					</div>
				</div>

				<form id="wpss-contact-form" class="wpss-contact-form">
					<input type="hidden" name="vendor_id" value="<?php echo esc_attr( $vendor_id ); ?>">
					<input type="hidden" name="service_id" value="0">

					<div class="wpss-form-field">
						<label for="wpss-contact-message"><?php esc_html_e( 'Your message', 'wp-sell-services' ); ?></label>
						<textarea id="wpss-contact-message"
									name="message"
									rows="5"
									placeholder="<?php esc_attr_e( 'Tell the vendor what you need...', 'wp-sell-services' ); ?>"
									required></textarea>
						<p class="wpss-field-hint">
							<?php esc_html_e( 'Be specific about your requirements for better assistance.', 'wp-sell-services' ); ?>
						</p>
					</div>

					<div class="wpss-form-field">
						<label for="wpss-contact-attachment"><?php esc_html_e( 'Attach files (optional)', 'wp-sell-services' ); ?></label>
						<input type="file"
								id="wpss-contact-attachment"
								name="attachments[]"
								multiple
								accept="<?php echo esc_attr( wpss_upload_accept( 'message' ) ); ?>">
						<p class="wpss-field-hint">
							<?php /* translators: %s: allowed file extensions, e.g. .jpg,.pdf */ echo esc_html( sprintf( __( 'Max 5 files. Allowed: %s', 'wp-sell-services' ), ( ( $wpss_types = explode( ',', wpss_upload_accept( 'message' ) ) ) && count( $wpss_types ) > 8 ? implode( ', ', array_slice( $wpss_types, 0, 8 ) ) . ', …' : implode( ', ', $wpss_types ) ) ) ); ?>
						</p>
					</div>

					<div class="wpss-form-actions">
						<button type="submit" class="wpss-btn wpss-btn--primary">
							<?php esc_html_e( 'Send message', 'wp-sell-services' ); ?>
						</button>
						<button type="button" class="wpss-btn wpss-btn--secondary wpss-modal__close-btn">							
							&times;
						</button>
					</div>
				</form>
			</div>
		</div>
	</div>
	<?php
endif;

/**
 * Hook: wpss_after_vendor_profile
 *
 * @param int $vendor_id Vendor user ID.
 */
do_action( 'wpss_after_vendor_profile', $vendor_id );

