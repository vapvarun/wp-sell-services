<?php
/**
 * Single Service View Controller
 *
 * @package WPSellServices\Frontend
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Frontend;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Models\Service;
use WPSellServices\Assets\ScriptRegistry;

/**
 * Handles the single service page display.
 *
 * @since 1.0.0
 */
class SingleServiceView {

	/**
	 * Service model.
	 *
	 * @var Service|null
	 */
	private ?Service $service = null;

	/**
	 * Initialize the single service view.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->register_hooks();
	}

	/**
	 * Register template hooks.
	 *
	 * @return void
	 */
	private function register_hooks(): void {
		// Header hooks.
		add_action( 'wpss_single_service_header', array( $this, 'render_breadcrumb' ), 5 );
		add_action( 'wpss_single_service_header', array( $this, 'render_title' ), 10 );
		add_action( 'wpss_single_service_header', array( $this, 'render_meta' ), 15 );

		// Gallery.
		add_action( 'wpss_single_service_gallery', array( $this, 'render_gallery' ), 10 );

		// Content. Vacation notice paints first (priority 1) so buyers see it
		// before the service description when the seller is away.
		add_action( 'wpss_single_service_content', array( $this, 'render_vacation_notice' ), 1 );
		add_action( 'wpss_single_service_content', array( $this, 'render_description' ), 10 );
		add_action( 'wpss_single_service_content', array( $this, 'render_about_vendor' ), 20 );

		// FAQs.
		add_action( 'wpss_single_service_faqs', array( $this, 'render_faqs' ), 10 );

		// Reviews.
		add_action( 'wpss_single_service_reviews', array( $this, 'render_reviews' ), 10 );

		// Sidebar (vendor card omitted — shown in main content via render_about_vendor).
		add_action( 'wpss_single_service_sidebar', array( $this, 'render_packages' ), 10 );

		// Portfolio.
		add_action( 'wpss_single_service_portfolio', array( $this, 'render_portfolio' ), 10 );

		// Related services.
		add_action( 'wpss_single_service_related', array( $this, 'render_related_services' ), 10 );

		// Footer.
		add_action( 'wpss_after_single_service', array( $this, 'render_order_modal' ), 10 );
		add_action( 'wpss_after_single_service', array( $this, 'render_contact_modal' ), 20 );

		// Enqueue scripts.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// Track views.
		add_action( 'wp_head', array( $this, 'track_view' ) );
	}

	/**
	 * Enqueue assets for single service page.
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		if ( ! is_singular( 'wpss_service' ) ) {
			return;
		}

		// Single service CSS.
		wp_enqueue_style(
			'wpss-single-service',
			\WPSS_PLUGIN_URL . 'assets/css/single-service.css',
			array( 'wpss-frontend' ),
			\WPSS_VERSION
		);
		wp_style_add_data( 'wpss-single-service', 'rtl', 'replace' );

		// Single service JS.
		ScriptRegistry::enqueue(
			'wpss-single-service',
			'assets/js/single-service.js',
			array( 'jquery', 'wpss-frontend', ScriptRegistry::HANDLE_UI )
		);

		$checkout_url = wpss_get_service_checkout_url( get_the_ID() );
		$cart_url     = wpss_get_cart_url();

		wp_localize_script(
			'wpss-single-service',
			'wpssService',
			array(
				'serviceId'   => get_the_ID(),
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'wpss_service_nonce' ),
				'apiUrl'      => esc_url_raw( rest_url( 'wpss/v1' ) ),
				'restNonce'   => wp_create_nonce( 'wp_rest' ),
				'checkoutUrl' => $checkout_url,
				'cartUrl'     => $cart_url,
				'isLoggedIn'  => is_user_logged_in(),
				'loginUrl'    => wp_login_url( get_permalink() ),
				'i18n'        => array(
					'addingToCart'       => __( 'Adding to cart...', 'wp-sell-services' ),
					'added'              => __( 'Added to cart!', 'wp-sell-services' ),
					'viewCart'           => __( 'View cart', 'wp-sell-services' ),
					'checkout'           => __( 'Checkout', 'wp-sell-services' ),
					'error'              => __( 'Could not add to cart. Please try again.', 'wp-sell-services' ),
					'selectExtra'        => __( 'Select extras', 'wp-sell-services' ),
					'total'              => __( 'Total', 'wp-sell-services' ),
					'loading'            => __( 'Loading...', 'wp-sell-services' ),
					'loadMoreReviews'    => __( 'Load more reviews', 'wp-sell-services' ),
					'sellerResponse'     => __( 'Vendor response:', 'wp-sell-services' ),
					'anonymous'          => __( 'Anonymous', 'wp-sell-services' ),
					'day'                => __( 'Day', 'wp-sell-services' ),
					'days'               => __( 'Days', 'wp-sell-services' ),
					'sending'            => __( 'Sending…', 'wp-sell-services' ),
					'sendMessage'        => __( 'Send message', 'wp-sell-services' ),
					'contactFailed'      => __( 'Failed to send message. Please try again.', 'wp-sell-services' ),
					'comparePackages'    => __( 'Compare packages', 'wp-sell-services' ),
					'close'              => __( 'Close', 'wp-sell-services' ),
					'price'              => __( 'Price', 'wp-sell-services' ),
					'delivery'           => __( 'Delivery', 'wp-sell-services' ),
					'revisions'          => __( 'Revisions', 'wp-sell-services' ),
					'copied'             => __( 'Copied!', 'wp-sell-services' ),
					'continueToCheckout' => __( 'Continue to checkout', 'wp-sell-services' ),
					/* translators: %s: tax name, for example VAT */
					'taxIncluded'        => __( 'Includes %s', 'wp-sell-services' ),
					/* translators: 1: tax name, for example VAT, 2: tax rate number. %% prints a percent sign. */
					'taxRateLabel'       => __( '%1$s (%2$s%%):', 'wp-sell-services' ),
					'errorGeneric'       => __( 'An error occurred.', 'wp-sell-services' ),
				),
			)
		);

		// Note: Lightbox functionality uses built-in fallback in single-service.js.
		// No external library required.
	}

	/**
	 * Track service view.
	 *
	 * Uses JavaScript to set the cookie client-side, avoiding the
	 * "headers already sent" PHP warning that occurred when setcookie()
	 * was called during wp_head (after output had already started).
	 *
	 * @return void
	 */
	public function track_view(): void {
		if ( ! is_singular( 'wpss_service' ) ) {
			return;
		}

		// Don't track own views.
		$service_id = get_the_ID();
		$vendor_id  = (int) get_post_field( 'post_author', $service_id );

		if ( is_user_logged_in() && get_current_user_id() === $vendor_id ) {
			return;
		}

		// Check if already tracked in this session.
		$viewed_key = 'wpss_viewed_' . $service_id;
		if ( isset( $_COOKIE[ $viewed_key ] ) ) {
			return;
		}

		// Increment view count.
		$views = (int) get_post_meta( $service_id, '_wpss_views', true );
		update_post_meta( $service_id, '_wpss_views', $views + 1 );

		// Set cookie via JavaScript to avoid "headers already sent" warning.
		// The wp_head hook fires after output has started, so PHP setcookie() cannot be used here.
		$cookie_path   = defined( 'COOKIEPATH' ) ? COOKIEPATH : '/';
		$cookie_domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';
		$expires       = gmdate( 'D, d M Y H:i:s T', time() + DAY_IN_SECONDS );
		printf(
			'<script>document.cookie=%s;</script>',
			wp_json_encode(
				esc_js( $viewed_key ) . '=1; expires=' . $expires . '; path=' . $cookie_path . ( $cookie_domain ? '; domain=' . $cookie_domain : '' )
			)
		);
	}

	/**
	 * Render breadcrumb navigation.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_breadcrumb( Service $service ): void {
		$service_id = $service->id;
		$categories = get_the_terms( $service_id, 'wpss_service_category' );
		$crumbs     = array( array( __( 'Services', 'wp-sell-services' ), (string) get_post_type_archive_link( 'wpss_service' ) ) );

		if ( $categories && ! is_wp_error( $categories ) ) {
			$category = $categories[0];
			$parent   = $category->parent;

			// Parent hierarchy, nearest last.
			$parents = array();
			while ( $parent > 0 ) {
				$parent_term = get_term( $parent, 'wpss_service_category' );
				if ( ! $parent_term || is_wp_error( $parent_term ) ) {
					break;
				}
				$parents[] = $parent_term;
				$parent    = $parent_term->parent;
			}

			foreach ( array_reverse( $parents ) as $parent_term ) {
				$crumbs[] = array( $parent_term->name, (string) get_term_link( $parent_term ) );
			}
			$crumbs[] = array( $category->name, (string) get_term_link( $category ) );
		}

		// Raw title: `the_title` is blanked for the queried object on shell surfaces, which left this crumb visibly empty.
		$crumbs[] = array( (string) get_post_field( 'post_title', $service_id ), '' );

		wpss_render_breadcrumb( $crumbs );
	}

	/**
	 * Render service title.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_title( Service $service ): void {
		?>
		<h1 class="wpss-service-title"><?php echo esc_html( $service->title ); ?></h1>
		<?php
	}

	/**
	 * Render service meta (rating, orders, views).
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_meta( Service $service ): void {
		$service_id   = $service->id;
		$vendor_id    = $service->vendor_id;
		$vendor       = get_userdata( $vendor_id );
		$rating       = wpss_get_service_rating( $service_id );
		$rating_count = $rating['count'];
		$rating_avg   = $rating['average'];
		$order_count  = (int) get_post_meta( $service_id, '_wpss_order_count', true );
		?>
		<div class="wpss-service-meta">
			<?php if ( $rating_count > 0 ) : ?>
				<div class="wpss-meta-item wpss-meta-rating">
					<a href="#reviews" class="wpss-rating-link">
						<i data-lucide="star" class="wpss-icon wpss-star filled" aria-hidden="true"></i>
						<span class="wpss-rating-value"><?php echo esc_html( number_format_i18n( $rating_avg, 1 ) ); // not-money: a star rating ?></span>
						<span class="wpss-rating-count">(<?php echo esc_html( $rating_count ); ?>)</span>
					</a>
				</div>
			<?php endif; ?>

			<?php if ( $order_count > 0 ) : ?>
				<div class="wpss-meta-item wpss-meta-orders">
					<span class="wpss-orders-icon">
						<?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Icon::render() returns hand-built SVG with internally-escaped attributes.
						echo \WPSellServices\Services\Icon::render( 'package', array( 'class' => 'wpss-icon--sm' ) );
						?>
					</span>
					<span class="wpss-orders-count">
						<?php
						printf(
							/* translators: %d: number of this service's completed orders */
							esc_html( _n( '%d completed', '%d completed', $order_count, 'wp-sell-services' ) ),
							absint( $order_count )
						);
						?>
					</span>
				</div>
			<?php endif; ?>

			<div class="wpss-meta-item wpss-meta-queue">
				<?php
				// A queue is a wait for work; a digital product is downloaded at once.
				$queue_count = wpss_service_type_supports( $service_id, 'delivery' ) ? $this->get_queue_count( $vendor_id ) : 0;
				if ( $queue_count > 0 ) :
					?>
					<span class="wpss-queue-indicator">
						<?php
						printf(
							/* translators: %d: number of orders in queue */
							esc_html( _n( '%d order in queue', '%d orders in queue', $queue_count, 'wp-sell-services' ) ),
							absint( $queue_count )
						);
						?>
					</span>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render service gallery.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_gallery( Service $service ): void {
		wpss_get_template_part( 'partials/service', 'gallery', array( 'service' => $service ) );
	}

	/**
	 * Render service description.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_description( Service $service ): void {
		?>
		<div class="wpss-service-description">
			<h2>
				<?php
				// A digital product has no delivery; it reads as a product, not a service.
				wpss_service_type_supports( $service->id, 'delivery' ) ? esc_html_e( 'About this service', 'wp-sell-services' ) : esc_html_e( 'About this product', 'wp-sell-services' );
				?>
			</h2>
			<div class="wpss-description-content">
				<?php echo wp_kses_post( apply_filters( 'the_content', $service->description ) ); ?>
			</div>

			<?php $this->render_requirements( $service ); ?>
		</div>
		<?php
	}

	/**
	 * Render service requirements.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	private function render_requirements( Service $service ): void {
		$requirements = wpss_get_service_requirements( $service->id );

		if ( empty( $requirements ) ) {
			return;
		}
		?>
		<div class="wpss-service-requirements">
			<h3><?php esc_html_e( 'Requirements', 'wp-sell-services' ); ?></h3>
			<p class="wpss-requirements-intro">
				<?php esc_html_e( 'To get started, the vendor needs:', 'wp-sell-services' ); ?>
			</p>
			<div class="wpss-requirements-content">
				<?php
				echo '<ul class="wpss-requirements-list">';
				foreach ( $requirements as $req ) {
					echo '<li>' . esc_html( $req['label'] ) . '</li>';
				}
				echo '</ul>';
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render about vendor section.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_about_vendor( Service $service ): void {
		$vendor_id = $service->vendor_id;
		$vendor    = get_userdata( $vendor_id );

		if ( ! $vendor ) {
			return;
		}

		// Read vendor profile data from the wpss_vendor_profiles DB table (canonical source).
		$vendor_service = new \WPSellServices\Services\VendorService();
		$profile        = $vendor_service->get_profile( $vendor_id );

		$bio       = wpss_get_vendor_bio( (int) $vendor_id );
		$languages = ! empty( $profile->languages ) ? json_decode( $profile->languages, true ) : get_user_meta( $vendor_id, '_wpss_vendor_languages', true );
		$skills    = ! empty( $profile->skills ) ? json_decode( $profile->skills, true ) : get_user_meta( $vendor_id, '_wpss_vendor_skills', true );
		// completed_orders lives in the wpss_vendor_profiles table; the
		// _wpss_completed_orders user meta was never written, so there is no
		// meta fallback to read.
		$completed_orders = (int) ( $profile->completed_orders ?? 0 );
		?>
		<div class="wpss-about-vendor">
			<h2><?php esc_html_e( 'About the vendor', 'wp-sell-services' ); ?></h2>

			<div class="wpss-vendor-profile">
				<div class="wpss-vendor-header">
					<img src="<?php echo esc_url( get_avatar_url( $vendor_id, array( 'size' => 100 ) ) ); ?>"
						alt="<?php echo esc_attr( $vendor->display_name ); ?>"
						class="wpss-vendor-avatar">
					<div class="wpss-vendor-info">
						<h3 class="wpss-vendor-name">
							<a href="<?php echo esc_url( wpss_get_vendor_url( $vendor_id ) ); ?>">
								<?php echo esc_html( $vendor->display_name ); ?>
							</a>
						</h3>
						<?php
						$tagline = $profile->tagline ?? '';
						if ( $tagline ) :
							?>
							<p class="wpss-vendor-tagline"><?php echo esc_html( $tagline ); ?></p>
						<?php endif; ?>

						<div class="wpss-vendor-quick-stats">
							<?php
							$rating_avg   = (float) ( $profile->avg_rating ?? 0 );
							$rating_count = (int) ( $profile->total_reviews ?? 0 );
							if ( $rating_count > 0 ) :
								?>
								<?php
								// This is the SELLER's overall rating (across all their
								// services). Label it so it doesn't read as this one
								// service's rating and contradict the service-scoped
								// "No reviews yet" in the Reviews section below.
								?>
								<span class="wpss-quick-stat" title="<?php esc_attr_e( 'Overall vendor rating across all their services', 'wp-sell-services' ); ?>">
									<i data-lucide="star" class="wpss-icon wpss-star filled" aria-hidden="true"></i>
									<?php echo esc_html( number_format_i18n( $rating_avg, 1 ) ); // not-money: a star rating ?>
									(<?php echo esc_html( $rating_count ); ?>)
									<span class="wpss-quick-stat__note"><?php esc_html_e( 'vendor rating', 'wp-sell-services' ); ?></span>
								</span>
							<?php endif; ?>

							<?php if ( $completed_orders > 0 ) : ?>
								<span class="wpss-quick-stat">
									<?php
									printf(
										/* translators: %d: number of completed orders */
										esc_html( _n( '%d order completed', '%d orders completed', $completed_orders, 'wp-sell-services' ) ),
										absint( $completed_orders )
									);
									?>
								</span>
							<?php endif; ?>
						</div>
					</div>

					<?php // Opens a modal, it does not navigate - so a button, not an anchor with href="#" (Basecamp 10240020534). ?>
					<?php // Never on the vendor's own service, as on their profile and the package sidebar (Basecamp 10585121293). ?>
					<?php // Not for a vendor the server would refuse a message to (suspended, banned, rejected). ?>
					<?php if ( get_current_user_id() !== (int) $vendor_id && ! wpss_vendor_status_block( (int) $vendor_id ) ) : ?>
						<button type="button" class="wpss-btn wpss-btn--outline wpss-contact-btn"
							data-vendor="<?php echo esc_attr( $vendor_id ); ?>">
							<?php esc_html_e( 'Contact me', 'wp-sell-services' ); ?>
						</button>
					<?php endif; ?>
				</div>

				<?php if ( $bio ) : ?>
					<div class="wpss-vendor-bio">
						<?php echo wp_kses_post( wpautop( $bio ) ); ?>
					</div>
				<?php endif; ?>

				<?php
				// Vendor intro video — only shown when a valid YouTube/Vimeo URL
				// was saved on the profile. The helper returns '' for anything
				// else so this block drops out silently.
				$intro_video = isset( $profile->intro_video_url ) ? (string) $profile->intro_video_url : '';
				if ( '' !== $intro_video ) :
					$intro_embed = wpss_render_video_embed( $intro_video, sprintf( /* translators: %s: vendor display name */ __( 'Intro video from %s', 'wp-sell-services' ), $vendor->display_name ) );
					if ( '' !== $intro_embed ) :
						?>
						<div class="wpss-vendor-intro-video">
							<?php echo $intro_embed; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Helper output uses esc_url/esc_attr internally. ?>
						</div>
						<?php
					endif;
				endif;
				?>

				<div class="wpss-vendor-meta-grid">
					<?php
					$country = $profile->country ?? '';
					if ( $country ) :
						?>
						<div class="wpss-vendor-meta-item">
							<span class="wpss-meta-label"><?php esc_html_e( 'From', 'wp-sell-services' ); ?></span>
							<span class="wpss-meta-value"><?php echo esc_html( wpss_get_country_name( (string) $country ) ); ?></span>
						</div>
					<?php endif; ?>

					<div class="wpss-vendor-meta-item">
						<span class="wpss-meta-label"><?php esc_html_e( 'Member since', 'wp-sell-services' ); ?></span>
						<span class="wpss-meta-value"><?php echo esc_html( wpss_date_label( $profile->created_at ?? $vendor->user_registered, '—', 'M Y' ) ); ?></span>
					</div>

					<?php
					$response_time = $profile->response_time ?? get_user_meta( $vendor_id, '_wpss_vendor_response_time', true );
					if ( $response_time ) :
						?>
						<div class="wpss-vendor-meta-item">
							<span class="wpss-meta-label"><?php esc_html_e( 'Avg. response time', 'wp-sell-services' ); ?></span>
							<span class="wpss-meta-value"><?php echo esc_html( $response_time ); ?></span>
						</div>
					<?php endif; ?>

					<?php
					// Real source: most recent completed order for this vendor
					// (the _wpss_last_delivery user-meta key was never written).
					$last_delivery = wpss_get_vendor_last_delivery( $vendor_id );
					if ( $last_delivery ) :
						?>
						<div class="wpss-vendor-meta-item">
							<span class="wpss-meta-label"><?php esc_html_e( 'Last delivery', 'wp-sell-services' ); ?></span>
							<span class="wpss-meta-value"><?php echo esc_html( wpss_time_ago( $last_delivery ) ); ?></span>
						</div>
					<?php endif; ?>
				</div>

				<?php if ( $languages && is_array( $languages ) ) : ?>
					<div class="wpss-vendor-languages">
						<h4><?php esc_html_e( 'Languages', 'wp-sell-services' ); ?></h4>
						<ul class="wpss-languages-list">
							<?php foreach ( $languages as $language ) : ?>
								<li>
									<?php echo esc_html( $language['name'] ?? $language ); ?>
									<?php if ( ! empty( $language['level'] ) ) : ?>
										<span class="wpss-language-level">(<?php echo esc_html( $language['level'] ); ?>)</span>
									<?php endif; ?>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>

				<?php if ( $skills && is_array( $skills ) ) : ?>
					<div class="wpss-vendor-skills">
						<h4><?php esc_html_e( 'Skills', 'wp-sell-services' ); ?></h4>
						<div class="wpss-skills-list">
							<?php foreach ( $skills as $skill ) : ?>
								<span class="wpss-skill-tag"><?php echo esc_html( $skill ); ?></span>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render service FAQs.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_faqs( Service $service ): void {
		wpss_get_template_part( 'partials/service', 'faqs', array( 'service' => $service ) );
	}

	/**
	 * Render service reviews.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_reviews( Service $service ): void {
		wpss_get_template_part( 'partials/service', 'reviews', array( 'service' => $service ) );
	}

	/**
	 * Resolve the vendor's buyer-facing vacation state for a service.
	 *
	 * Assembled here (in the view) so templates never hit the DB. Returns null
	 * when the seller is not on vacation, or when the current user is the seller
	 * themselves (the owner is never blocked from their own service page).
	 *
	 * @since 1.2.0
	 *
	 * @param Service $service Service object.
	 * @return array{message:string,return_date:?string,return_date_display:string}|null
	 */
	private function get_vendor_vacation( Service $service ): ?array {
		$vendor_id = (int) $service->vendor_id;

		// Never block the seller on their own service page.
		if ( is_user_logged_in() && get_current_user_id() === $vendor_id ) {
			return null;
		}

		$profile = \WPSellServices\Models\VendorProfile::get_by_user_id( $vendor_id );

		if ( ! $profile || ! $profile->is_on_vacation() ) {
			return null;
		}

		$message = trim( $profile->vacation_message );
		if ( '' === $message ) {
			$message = __( 'This vendor is currently on vacation.', 'wp-sell-services' );
		}

		$return_date         = $profile->vacation_return_date ?? null;
		$return_date_display = wpss_calendar_date_label( $return_date, '' );

		return array(
			'message'             => $message,
			'return_date'         => $return_date,
			'return_date_display' => $return_date_display,
		);
	}

	/**
	 * Render the vacation notice banner above the service content.
	 *
	 * @since 1.2.0
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_vacation_notice( Service $service ): void {
		// One renderer, shared with the public vendor profile, which had no
		// notice of its own at all (Basecamp 10304941561).
		wpss_render_vendor_vacation_notice( (int) $service->vendor_id );
	}

	/**
	 * Render packages widget.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_packages( Service $service ): void {
		// Resolve vacation state in the view so the template stays DB-free; the
		// partial uses it to disable the order CTA when the seller is away.
		wpss_get_template_part(
			'partials/service',
			'packages',
			array(
				'service'       => $service,
				'wpss_vacation' => $this->get_vendor_vacation( $service ),
				'wpss_paused'   => 'paused' === wpss_get_service_status( $service->id ),
				'wpss_closed'   => wpss_service_is_off_market( (int) $service->id ),
			)
		);
	}

	/**
	 * Render vendor card.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_vendor_card( Service $service ): void {
		$vendor_id = $service->vendor_id;
		wpss_get_template_part( 'partials/vendor', 'card', array( 'vendor_id' => $vendor_id ) );
	}

	/**
	 * Render vendor portfolio items related to this service.
	 *
	 * Shows items linked to the service first; falls back to the vendor's
	 * portfolio items (featured first) when no service-specific items exist.
	 *
	 * @since 1.1.0
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_portfolio( Service $service ): void {
		$portfolio_service = new \WPSellServices\Services\PortfolioService();

		// First try items linked to this service, then fall back to the vendor's items, featured first.
		$items = $portfolio_service->get_by_service( $service->id, 6 );

		if ( empty( $items ) ) {
			$items = $portfolio_service->get_by_vendor( $service->vendor_id, array( 'limit' => 6 ) );
		}

		if ( empty( $items ) ) {
			return;
		}
		?>
		<div class="wpss-service-portfolio">
			<h2><?php esc_html_e( 'Portfolio', 'wp-sell-services' ); ?></h2>
			<?php
			wpss_get_template(
				'partials/vendor-portfolio.php',
				array(
					'portfolio_items' => $items,
					'vendor_id'       => $service->vendor_id,
				)
			);
			?>
		</div>
		<?php
	}

	/**
	 * Render related services.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_related_services( Service $service ): void {
		$service_id = $service->id;

		// Get related services based on category and tags.
		$categories = get_the_terms( $service_id, 'wpss_service_category' );
		$tags       = get_the_terms( $service_id, 'wpss_service_tag' );

		$tax_query = array( 'relation' => 'OR' );

		if ( $categories && ! is_wp_error( $categories ) ) {
			$tax_query[] = array(
				'taxonomy' => 'wpss_service_category',
				'field'    => 'term_id',
				'terms'    => wp_list_pluck( $categories, 'term_id' ),
			);
		}

		if ( $tags && ! is_wp_error( $tags ) ) {
			$tax_query[] = array(
				'taxonomy' => 'wpss_service_tag',
				'field'    => 'term_id',
				'terms'    => wp_list_pluck( $tags, 'term_id' ),
			);
		}

		$related_args = array(
			'post_type'      => 'wpss_service',
			'post_status'    => 'publish',
			'posts_per_page' => 4,
			'post__not_in'   => array( $service_id ),
			// Same rule as the catalog: a seller who is away is not offered.
			'author__not_in' => wpss_get_unlisted_seller_ids(),
			'orderby'        => 'rand',
			'tax_query'      => $tax_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		);

		/**
		 * Filter related services query args.
		 *
		 * @param array   $related_args Query arguments.
		 * @param Service $service      Current service.
		 */
		$related_args = apply_filters( 'wpss_related_services_args', $related_args, $service );

		$related_services = new \WP_Query( $related_args );

		if ( ! $related_services->have_posts() ) {
			wp_reset_postdata();
			return;
		}
		?>
		<div class="wpss-related-services">
			<h2><?php esc_html_e( 'Related services', 'wp-sell-services' ); ?></h2>

			<div class="wpss-services-grid wpss-services-grid--4">
				<?php
				while ( $related_services->have_posts() ) :
					$related_services->the_post();
					wpss_get_template_part( 'content', 'service-card' );
				endwhile;
				?>
			</div>
		</div>
		<?php
		wp_reset_postdata();
	}

	/**
	 * Render order modal.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_order_modal( Service $service ): void {
		$service_id = $service->id;
		$extras     = wpss_get_service_extras( $service_id );

		// Don't show modal for own services.
		$vendor_id = (int) get_post_field( 'post_author', $service_id );
		if ( get_current_user_id() === $vendor_id ) {
			return;
		}

		// Seller on vacation: don't render the order modal at all, so there is no
		// path to checkout even if a client tried to open it programmatically.
		if ( null !== $this->get_vendor_vacation( $service ) ) {
			return;
		}

		// Paused service: same treatment — no modal, so there is no path to
		// checkout for a service the vendor has paused.
		if ( 'paused' === wpss_get_service_status( $service->id ) ) {
			return;
		}

		/**
		 * Filters the maximum order quantity for a service.
		 *
		 * Services default to quantity 1. The quantity UI is only shown when a
		 * filter allows more than 1. (The legacy _wpss_max_quantity post meta had
		 * no write surface, so the filter is the only supported extension point.)
		 *
		 * @since 1.0.0
		 *
		 * @param int $max_quantity Maximum quantity (default 1).
		 * @param int $service_id   Service post ID.
		 */
		$max_quantity = (int) apply_filters( 'wpss_max_order_quantity', 1, $service_id );

		$has_express = false;
		foreach ( wpss_get_service_packages( $service_id ) as $package ) {
			if ( wpss_get_package_express( (array) $package ) ) {
				$has_express = true;
				break;
			}
		}

		/**
		 * Whether Continue goes straight to checkout, skipping the Order Options dialog.
		 *
		 * True when the buyer has nothing to choose: no add-ons, no express delivery
		 * and a quantity fixed at 1. A plugin that injects its own fields into the
		 * dialog returns false to keep it.
		 *
		 * @since 1.9.3
		 *
		 * @param bool $direct     Whether to skip the dialog.
		 * @param int  $service_id Service ID.
		 */
		$direct = (bool) apply_filters( 'wpss_order_modal_skip', empty( $extras ) && ! $has_express && $max_quantity <= 1, $service_id );
		?>
		<div id="wpss-order-modal" class="wpss-modal" hidden<?php echo $direct ? ' data-direct="1"' : ''; ?> role="dialog" aria-modal="true" aria-labelledby="wpss-order-modal-title">
			<div class="wpss-modal__backdrop"></div>
			<div class="wpss-modal__dialog">
				<div class="wpss-modal__header">
					<h3 id="wpss-order-modal-title" class="wpss-modal__title"><?php esc_html_e( 'Order options', 'wp-sell-services' ); ?></h3>
					<button type="button" class="wpss-modal__close" aria-label="<?php esc_attr_e( 'Close', 'wp-sell-services' ); ?>">&times;</button>
				</div>

				<div class="wpss-modal__body">
					<form id="wpss-order-form" class="wpss-order-form">
						<input type="hidden" name="service_id" value="<?php echo esc_attr( $service_id ); ?>">
						<input type="hidden" name="package_index" value="0">

						<?php
						// Express delivery per package (Basecamp 10337201764), keyed by the
						// same package index the package buttons carry. single-service.js
						// shows the row for the chosen package only.
						$express = array();
						foreach ( wpss_get_service_packages( $service_id ) as $package_index => $package ) {
							$offer = wpss_get_package_express( (array) $package );
							if ( $offer ) {
								$express[ $package_index ] = array(
									'price' => wpss_format_price( $offer['price'] ),
									/* translators: %d: number of days */
									'days'  => sprintf( _n( 'Delivered in %d day', 'Delivered in %d days', $offer['days'], 'wp-sell-services' ), $offer['days'] ),
								);
							}
						}
						?>
						<?php if ( $express ) : ?>
							<div class="wpss-order-extras wpss-order-express" data-express="<?php echo esc_attr( (string) wp_json_encode( $express ) ); ?>" hidden>
								<h4><?php esc_html_e( 'Delivery', 'wp-sell-services' ); ?></h4>
								<div class="wpss-extra-option" data-addon-id="<?php echo esc_attr( (string) WPSS_EXPRESS_ADDON_ID ); ?>" data-field-type="checkbox">
									<input type="checkbox" id="wpss-extra-express" class="wpss-extra-pick">
									<label class="wpss-extra-info" for="wpss-extra-express">
										<span class="wpss-extra-title"><?php esc_html_e( 'Express delivery', 'wp-sell-services' ); ?></span>
										<span class="wpss-extra-desc wpss-express-days"></span>
									</label>
									<span class="wpss-extra-price wpss-express-price"></span>
								</div>
							</div>
						<?php endif; ?>

						<?php if ( ! empty( $extras ) ) : ?>
							<div class="wpss-order-extras">
								<h4><?php esc_html_e( 'Add extras', 'wp-sell-services' ); ?></h4>
								<?php
								foreach ( $extras as $index => $extra ) :
									$field_type = (string) ( $extra['field_type'] ?? 'checkbox' );
									$required   = ! empty( $extra['is_required'] );
									$input_id   = 'wpss-extra-' . (int) $index;
									$options    = array_filter( array_map( 'trim', explode( ',', (string) ( $extra['options'] ?? '' ) ) ), 'strlen' );
									?>
									<div class="wpss-extra-option" data-addon-id="<?php echo esc_attr( $index ); ?>" data-field-type="<?php echo esc_attr( $field_type ); ?>">
										<?php if ( in_array( $field_type, array( 'checkbox', 'quantity' ), true ) ) : ?>
											<input type="checkbox" id="<?php echo esc_attr( $input_id ); ?>" class="wpss-extra-pick" <?php checked( $required ); ?> <?php disabled( $required ); ?>>
										<?php endif; ?>
										<label class="wpss-extra-info" for="<?php echo esc_attr( $input_id ); ?>">
											<span class="wpss-extra-title">
												<?php echo esc_html( $extra['title'] ?? '' ); ?>
												<?php if ( $required ) : ?>
													<span class="wpss-extra-required"><?php esc_html_e( '(required)', 'wp-sell-services' ); ?></span>
												<?php endif; ?>
											</span>
											<?php if ( ! empty( $extra['description'] ) ) : ?>
												<span class="wpss-extra-desc"><?php echo esc_html( $extra['description'] ); ?></span>
											<?php endif; ?>
										</label>
										<span class="wpss-extra-price">
											<?php echo esc_html( wpss_addon_price_label( $extra ) ); ?>
											<?php if ( ! empty( $extra['delivery_days_extra'] ) ) : ?>
												<span class="wpss-extra-time">
													<?php
													/* translators: %d: extra delivery days */
													echo esc_html( sprintf( _n( '(+%d day)', '(+%d days)', (int) $extra['delivery_days_extra'], 'wp-sell-services' ), (int) $extra['delivery_days_extra'] ) );
													?>
												</span>
											<?php endif; ?>
										</span>
										<?php if ( 'quantity' === $field_type ) : ?>
											<input type="number" class="wpss-extra-qty" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: add-on name */ __( 'How many: %s', 'wp-sell-services' ), $extra['title'] ?? '' ) ); ?>" value="<?php echo esc_attr( (int) ( $extra['min_quantity'] ?? 1 ) ); ?>" min="<?php echo esc_attr( (int) ( $extra['min_quantity'] ?? 1 ) ); ?>" max="<?php echo esc_attr( (int) ( $extra['max_quantity'] ?? 10 ) ); ?>" step="1">
										<?php elseif ( 'dropdown' === $field_type ) : ?>
											<select id="<?php echo esc_attr( $input_id ); ?>" class="wpss-extra-select">
												<option value=""><?php echo esc_html( $required ? __( 'Choose one', 'wp-sell-services' ) : __( 'None', 'wp-sell-services' ) ); ?></option>
												<?php foreach ( $options as $option ) : ?>
													<option value="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $option ); ?></option>
												<?php endforeach; ?>
											</select>
										<?php elseif ( 'text' === $field_type ) : ?>
											<textarea id="<?php echo esc_attr( $input_id ); ?>" class="wpss-extra-text" rows="2" maxlength="1000" placeholder="<?php esc_attr_e( 'Tell the vendor what you need', 'wp-sell-services' ); ?>"></textarea>
										<?php endif; ?>
									</div>
								<?php endforeach; ?>
							</div>
						<?php endif; ?>

						<?php
						if ( $max_quantity > 1 ) :
							?>
						<div class="wpss-order-quantity">
							<label for="wpss-quantity"><?php esc_html_e( 'Quantity', 'wp-sell-services' ); ?></label>
							<div class="wpss-quantity-input">
								<button type="button" class="wpss-quantity-btn wpss-quantity-minus">-</button>
								<input type="number"
										id="wpss-quantity"
										name="quantity"
										value="1"
										min="1"
										max="<?php echo esc_attr( $max_quantity ); ?>">
								<button type="button" class="wpss-quantity-btn wpss-quantity-plus">+</button>
							</div>
						</div>
						<?php else : ?>
						<input type="hidden" name="quantity" value="1">
						<?php endif; ?>
					</form>
				</div>

				<div class="wpss-modal__footer wpss-modal__footer--stack">
					<div class="wpss-order-summary">
						<div class="wpss-summary-row wpss-summary-package">
							<span class="wpss-summary-label"><?php esc_html_e( 'Package:', 'wp-sell-services' ); ?></span>
							<span class="wpss-summary-value wpss-package-name"></span>
						</div>
						<div class="wpss-summary-row wpss-summary-delivery">
							<span class="wpss-summary-label"><?php esc_html_e( 'Delivery:', 'wp-sell-services' ); ?></span>
							<span class="wpss-summary-value wpss-delivery-time"></span>
						</div>
						<div class="wpss-summary-row wpss-summary-tax" hidden>
							<span class="wpss-summary-label"></span>
							<span class="wpss-summary-value"></span>
						</div>
						<div class="wpss-summary-row wpss-summary-total">
							<span class="wpss-summary-label"><?php esc_html_e( 'Total:', 'wp-sell-services' ); ?></span>
							<span class="wpss-summary-value wpss-total-price"></span>
						</div>
					</div>

					<button type="button" class="wpss-btn wpss-btn--primary wpss-btn--block wpss-add-to-cart-btn">
						<?php esc_html_e( 'Continue to checkout', 'wp-sell-services' ); ?>
					</button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render contact modal.
	 *
	 * @param Service $service Service object.
	 * @return void
	 */
	public function render_contact_modal( Service $service ): void {
		$vendor_id = $service->vendor_id;

		// Don't show for own services.
		if ( get_current_user_id() === $vendor_id ) {
			return;
		}

		$vendor = get_userdata( $vendor_id );
		if ( ! $vendor ) {
			return;
		}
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
							<?php
							$response_time = get_user_meta( $vendor_id, '_wpss_vendor_response_time', true );
							if ( $response_time ) :
								?>
								<span class="wpss-response-time">
									<?php
									printf(
										/* translators: %s: response time */
										esc_html__( 'Usually responds in %s', 'wp-sell-services' ),
										esc_html( $response_time )
									);
									?>
								</span>
							<?php endif; ?>
						</div>
					</div>

					<?php if ( ! is_user_logged_in() ) : ?>
						<div class="wpss-login-notice">
							<p>
								<?php
								printf(
									wp_kses(
										/* translators: 1: login URL, 2: register URL */
										__( 'Please <a href="%1$s">sign in</a> or <a href="%2$s">register</a> to contact this vendor.', 'wp-sell-services' ),
										array( 'a' => array( 'href' => array() ) )
									),
									esc_url( wp_login_url( get_permalink() ) ),
									esc_url( wp_registration_url() )
								);
								?>
							</p>
						</div>
					<?php else : ?>
						<form id="wpss-contact-form" class="wpss-contact-form">
							<input type="hidden" name="vendor_id" value="<?php echo esc_attr( $vendor_id ); ?>">
							<input type="hidden" name="service_id" value="<?php echo esc_attr( (string) $service->id ); ?>">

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
									<?php
									$wpss_types = explode( ',', wpss_upload_accept( 'message' ) );
									/* translators: %s: allowed file extensions, e.g. .jpg,.pdf */
									echo esc_html( sprintf( __( 'Max 5 files. Allowed: %s', 'wp-sell-services' ), count( $wpss_types ) > 8 ? implode( ', ', array_slice( $wpss_types, 0, 8 ) ) . ', …' : implode( ', ', $wpss_types ) ) );
									?>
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
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Get vendor's current queue count.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return int Queue count.
	 */
	private function get_queue_count( int $vendor_id ): int {
		// The vendor's Active orders, the count their dashboard shows. The old own list counted unpaid
		// 'pending' orders and missed revisions, late and requirements work (Basecamp 10615695376).
		// One COUNT on the Active group, not the vendor's whole stats (a ledger sum) on every page view.
		return ( new \WPSellServices\Database\Repositories\OrderRepository() )->count_by_vendor( $vendor_id, array( 'status__in' => wpss_get_order_status_groups()['active']['statuses'] ?? array() ) );
	}
}
