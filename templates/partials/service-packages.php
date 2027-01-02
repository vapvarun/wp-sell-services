<?php
/**
 * Template Partial: Service Packages Widget
 *
 * Displays the pricing packages/tiers for a service.
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/partials/service-packages.php
 *
 * @package WPSellServices\Templates
 * @since   1.0.0
 * @version 2.1.0
 *
 * @var WPSellServices\Models\Service $service Service object.
 * @var int                            $service_id Service post ID.
 * @var array                          $packages Service packages array.
 * @var array|null                     $wpss_vacation Vendor vacation state
 *                                                    (message/return_date_display)
 *                                                    assembled in SingleServiceView,
 *                                                    or null when not on vacation.
 */

defined( 'ABSPATH' ) || exit;

$service_id = get_the_ID();
$packages   = get_post_meta( $service_id, '_wpss_packages', true ) ?: [];

// Vendor vacation state is resolved in the view (no DB queries in templates).
$wpss_vacation    = ( isset( $wpss_vacation ) && is_array( $wpss_vacation ) ) ? $wpss_vacation : null;
$wpss_on_vacation = null !== $wpss_vacation;

// Service-level paused status (distinct from vendor vacation). Resolved in the
// view; falls back to a status read so a directly-included template is safe.
$wpss_paused = isset( $wpss_paused )
	? (bool) $wpss_paused
	: ( 'paused' === wpss_get_service_status( $service_id ) );

// Off the market for a reason other than vacation (handled above): the seller is suspended or unlisted by the owner.
$wpss_closed = isset( $wpss_closed ) ? (bool) $wpss_closed : wpss_service_is_off_market( (int) $service_id );

// Quote-first type: packages are a price guide and the CTA asks for a quote instead of selling one.
$wpss_by_quote = ! wpss_service_type_supports( $service_id, 'purchasable' );
// A digital product is delivered the moment it is paid: no delivery time or revisions to show.
$wpss_instant     = ! wpss_service_type_supports( $service_id, 'delivery' );
$wpss_request_url = $wpss_by_quote ? wpss_append_dashboard_section( wpss_get_page_url( 'dashboard' ), 'create-request' ) : '';
// A buyer who already owns this product gets its download first, the same file the Downloads screen links.
$wpss_owned = $wpss_instant ? ( wpss_get_buyer_downloads( get_current_user_id(), $service_id, 1 )[0] ?? null ) : null;
$wpss_owned = $wpss_owned ? wpss_buyer_download_for_client( $wpss_owned ) : null;

// If no packages, show single price (omit description to avoid duplicating "About This Service").
if ( empty( $packages ) ) {
	$price         = (float) get_post_meta( $service_id, '_wpss_starting_price', true );
	$delivery_time = wpss_get_service_delivery_days( $service_id );

	$packages = [
		[
			'name'          => __( 'Standard', 'wp-sell-services' ),
			'description'   => '',
			'price'         => $price,
			'delivery_time' => $delivery_time,
			'revisions'     => wpss_get_service_revisions( $service_id ) ?: 1,
			'features'      => [],
		],
	];
}

$first_package_key = array_key_first( $packages );
$wpss_tax_note     = $wpss_by_quote ? '' : wpss_price_tax_note( (int) $service_id );

/**
 * Fires before the service packages widget.
 *
 * @since 1.0.0
 *
 * @param int $service_id Service post ID.
 */
do_action( 'wpss_before_service_packages', $service_id );
?>

<div class="wpss-packages-widget">
	<?php if ( count( $packages ) > 1 ) : ?>
		<div class="wpss-packages-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Packages', 'wp-sell-services' ); ?>">
			<?php foreach ( $packages as $index => $package ) : ?>
				<button type="button"
						role="tab"
						id="wpss-package-tab-<?php echo esc_attr( $index ); ?>"
						aria-controls="wpss-package-<?php echo esc_attr( $index ); ?>"
						aria-selected="<?php echo $first_package_key === $index ? 'true' : 'false'; ?>"
						tabindex="<?php echo $first_package_key === $index ? '0' : '-1'; ?>"
						class="wpss-package-tab <?php echo $first_package_key === $index ? 'active' : ''; ?>"
						data-package="<?php echo esc_attr( $index ); ?>">
					<?php echo esc_html( $package['name'] ?? __( 'Package', 'wp-sell-services' ) ); ?>
				</button>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>

	<div class="wpss-packages-content">
		<?php foreach ( $packages as $index => $package ) : ?>
			<?php
			/**
			 * Fires before a single package tab.
			 *
			 * @since 1.0.0
			 *
			 * @param int    $service_id   Service post ID.
			 * @param string $package_type Package index/type.
			 * @param array  $package      Package data.
			 */
			do_action( 'wpss_before_package_tab', $service_id, $index, $package );
			?>

			<div class="wpss-package <?php echo $first_package_key === $index ? 'active' : ''; ?>"
				<?php if ( count( $packages ) > 1 ) : ?>
					role="tabpanel" id="wpss-package-<?php echo esc_attr( $index ); ?>" aria-labelledby="wpss-package-tab-<?php echo esc_attr( $index ); ?>"
				<?php endif; ?>
				data-package="<?php echo esc_attr( $index ); ?>">

				<div class="wpss-package-header">
					<h3 class="wpss-package-name"><?php echo esc_html( $package['name'] ?? '' ); ?></h3>
					<div class="wpss-package-price">
						<?php
						$price_html = wpss_catalog_price_html( (float) ( $package['price'] ?? 0 ), 'package' );

						/**
						 * Filters the package price HTML.
						 *
						 * @since 1.0.0
						 *
						 * @param string $price_html Price HTML output.
						 * @param array  $package    Package data.
						 * @param int    $service_id Service post ID.
						 */
						$price_html = apply_filters( 'wpss_package_price_html', $price_html, $package, $service_id );

						echo wp_kses_post( $price_html );
						?>
					</div>
				</div>
				<?php if ( '' !== $wpss_tax_note ) : ?>
					<p class="wpss-caption wpss-package-tax-note"><?php echo esc_html( $wpss_tax_note ); ?></p>
				<?php endif; ?>

				<?php if ( ! empty( $package['description'] ) ) : ?>
					<p class="wpss-package-description">
						<?php echo esc_html( $package['description'] ); ?>
					</p>
				<?php endif; ?>

				<ul class="wpss-package-details">
					<?php
					// Support both 'delivery_days' (saved by wizard) and 'delivery_time' (legacy).
					$delivery_days_value = $package['delivery_days'] ?? ( $package['delivery_time'] ?? 0 );
					?>
					<?php if ( $wpss_instant ) : ?>
						<li>
							<span class="wpss-detail-icon wpss-icon-clock">
								<i data-lucide="download" class="wpss-icon" aria-hidden="true"></i>
							</span>
							<span class="wpss-detail-label"><?php esc_html_e( 'Delivery', 'wp-sell-services' ); ?></span>
							<span class="wpss-detail-value"><?php esc_html_e( 'Instant download', 'wp-sell-services' ); ?></span>
						</li>
					<?php elseif ( ! empty( $delivery_days_value ) ) : ?>
						<li>
							<span class="wpss-detail-icon wpss-icon-clock">
								<i data-lucide="clock" class="wpss-icon" aria-hidden="true"></i>
							</span>
							<span class="wpss-detail-label"><?php esc_html_e( 'Delivery time', 'wp-sell-services' ); ?></span>
							<span class="wpss-detail-value">
								<?php
								$days = (int) $delivery_days_value;
								printf(
									/* translators: %d: number of days */
									esc_html( _n( '%d day', '%d days', $days, 'wp-sell-services' ) ),
									absint( $days )
								);
								?>
							</span>
						</li>
					<?php endif; ?>

					<?php if ( isset( $package['revisions'] ) && ! $wpss_instant ) : ?>
						<li>
							<span class="wpss-detail-icon wpss-icon-revision">
								<i data-lucide="refresh-cw" class="wpss-icon" aria-hidden="true"></i>
							</span>
							<span class="wpss-detail-label"><?php esc_html_e( 'Revisions', 'wp-sell-services' ); ?></span>
							<span class="wpss-detail-value">
								<?php
								$revisions = $package['revisions'];
								if ( -1 === (int) $revisions || 'unlimited' === $revisions ) {
									esc_html_e( 'Unlimited', 'wp-sell-services' );
								} else {
									echo esc_html( $revisions );
								}
								?>
							</span>
						</li>
					<?php endif; ?>
				</ul>

				<?php if ( ! empty( $package['features'] ) ) : ?>
					<ul class="wpss-package-features">
						<?php foreach ( $package['features'] as $feature ) : ?>
							<?php
							// Features saved as plain strings are always included.
							// Features saved as arrays use the 'included' key.
							$is_included = is_string( $feature ) || ! empty( $feature['included'] );
							?>
							<li class="<?php echo $is_included ? 'included' : 'not-included'; ?>">
								<span class="wpss-feature-icon"></span>
								<?php echo esc_html( is_string( $feature ) ? $feature : ( $feature['text'] ?? '' ) ); ?>
							</li>
						<?php endforeach; ?>

						<?php
						/**
						 * Fires inside the package features list.
						 *
						 * @since 1.0.0
						 *
						 * @param int    $service_id   Service post ID.
						 * @param string $package_type Package index/type.
						 * @param array  $package      Package data.
						 */
						do_action( 'wpss_package_features', $service_id, $index, $package );
						?>
					</ul>
				<?php endif; ?>

				<div class="wpss-package-action">
					<?php
					$vendor_id      = (int) get_post_field( 'post_author', $service_id );
					$is_own_service = get_current_user_id() === $vendor_id;
					?>

					<?php if ( $is_own_service ) : ?>
						<?php
						$dashboard_edit_url = wpss_get_page_url( 'dashboard' );
						if ( $dashboard_edit_url ) {
							$dashboard_edit_url = add_query_arg(
								array(
									'section' => 'create',
									'id'      => $service_id,
								),
								$dashboard_edit_url
							);
						} else {
							$dashboard_edit_url = admin_url( 'post.php?post=' . $service_id . '&action=edit' );
						}
						?>
						<a href="<?php echo esc_url( $dashboard_edit_url ); ?>"
							class="wpss-btn wpss-btn--secondary wpss-btn--block">
							<?php esc_html_e( 'Edit service', 'wp-sell-services' ); ?>
						</a>
					<?php else : ?>
						<?php
						$button_text = __( 'Continue', 'wp-sell-services' );

						/**
						 * Filters the package button text.
						 *
						 * @since 1.0.0
						 *
						 * @param string $button_text  Button text.
						 * @param string $package_type Package index/type.
						 */
						$button_text = apply_filters( 'wpss_package_button_text', $button_text, $index );
						?>

						<?php if ( $wpss_on_vacation ) : ?>
							<?php
							// Seller on vacation: render the CTA visually disabled and
							// non-interactive. Crucially this button does NOT carry the
							// `wpss-order-btn` class, so the single-service JS click
							// handler never matches it and the order modal cannot open.
							$wpss_vacation_label_id = 'wpss-vacation-cta-note-' . esc_attr( $index );
							?>
							<button type="button"
									class="wpss-btn wpss-btn--primary wpss-btn--block wpss-order-btn--disabled"
									disabled
									aria-disabled="true"
									aria-describedby="<?php echo esc_attr( $wpss_vacation_label_id ); ?>">
								<?php echo esc_html( $button_text ); ?>
								<span class="wpss-btn-price">(<?php echo esc_html( wpss_format_price( (float) ( $package['price'] ?? 0 ) ) ); ?>)</span>
							</button>
							<p id="<?php echo esc_attr( $wpss_vacation_label_id ); ?>" class="wpss-package-vacation-note">
								<?php
								if ( ! empty( $wpss_vacation['return_date_display'] ) ) {
									printf(
										/* translators: %s: formatted return date */
										esc_html__( 'Vendor is on vacation. Orders resume on %s.', 'wp-sell-services' ),
										esc_html( $wpss_vacation['return_date_display'] )
									);
								} else {
									esc_html_e( 'Vendor is on vacation and not accepting new orders right now.', 'wp-sell-services' );
								}
								?>
							</p>
						<?php elseif ( $wpss_paused || $wpss_closed ) : ?>
							<?php
							// Service paused by the vendor/admin: render the CTA visually
							// disabled and non-interactive. Like the vacation branch, this
							// button omits the `wpss-order-btn` class so the single-service
							// JS click handler never matches it and the modal cannot open.
							$wpss_paused_note_id = 'wpss-paused-cta-note-' . esc_attr( $index );
							?>
							<button type="button"
									class="wpss-btn wpss-btn--primary wpss-btn--block wpss-order-btn--disabled"
									disabled
									aria-disabled="true"
									aria-describedby="<?php echo esc_attr( $wpss_paused_note_id ); ?>">
								<?php echo esc_html( $button_text ); ?>
								<span class="wpss-btn-price">(<?php echo esc_html( wpss_format_price( (float) ( $package['price'] ?? 0 ) ) ); ?>)</span>
							</button>
							<p id="<?php echo esc_attr( $wpss_paused_note_id ); ?>" class="wpss-package-vacation-note">
								<?php
								if ( $wpss_paused ) {
									esc_html_e( 'This service is paused and not accepting new orders right now.', 'wp-sell-services' );
								} else {
									esc_html_e( 'This vendor is not taking new orders right now.', 'wp-sell-services' );
								}
								?>
							</p>
						<?php elseif ( $wpss_by_quote ) : ?>
							<?php $wpss_quote_note_id = 'wpss-quote-cta-note-' . esc_attr( $index ); ?>
							<button type="button"
									class="wpss-btn wpss-btn--primary wpss-btn--block wpss-contact-btn"
									data-vendor="<?php echo esc_attr( $vendor_id ); ?>"
									aria-describedby="<?php echo esc_attr( $wpss_quote_note_id ); ?>">
								<?php esc_html_e( 'Ask for a quote', 'wp-sell-services' ); ?>
							</button>
							<?php if ( $wpss_request_url ) : ?>
								<a href="<?php echo esc_url( $wpss_request_url ); ?>" class="wpss-btn wpss-btn--secondary wpss-btn--block wpss-request-quote-link">
									<?php esc_html_e( 'Post a request', 'wp-sell-services' ); ?>
								</a>
							<?php endif; ?>
							<p id="<?php echo esc_attr( $wpss_quote_note_id ); ?>" class="wpss-package-quote-note">
								<?php esc_html_e( 'Priced by quote. The package shows a typical price; the seller sends you an exact one.', 'wp-sell-services' ); ?>
							</p>
						<?php elseif ( (float) ( $package['price'] ?? 0 ) <= 0 ) : ?>
							<?php
							// A package with no price is not a real, purchasable package
							// (e.g. an admin published a service before configuring it).
							// Render the CTA disabled WITHOUT the `wpss-order-btn` class so
							// the order modal can never open — nothing is buyable at $0.
							$wpss_price_note_id = 'wpss-price-cta-note-' . esc_attr( $index );
							?>
							<button type="button"
									class="wpss-btn wpss-btn--primary wpss-btn--block wpss-order-btn--disabled"
									disabled
									aria-disabled="true"
									aria-describedby="<?php echo esc_attr( $wpss_price_note_id ); ?>">
								<?php esc_html_e( 'Not available', 'wp-sell-services' ); ?>
							</button>
							<p id="<?php echo esc_attr( $wpss_price_note_id ); ?>" class="wpss-package-vacation-note">
								<?php esc_html_e( 'This package is not available for purchase yet.', 'wp-sell-services' ); ?>
							</p>
						<?php else : ?>
							<?php if ( $wpss_owned ) : ?>
								<p class="wpss-package-owned"><?php esc_html_e( 'You own this', 'wp-sell-services' ); ?></p>
								<?php if ( $wpss_owned['file'] ) : ?>
									<a class="wpss-btn wpss-btn--primary wpss-btn--block" href="<?php echo esc_url( $wpss_owned['file']['url'] ); ?>">
										<i data-lucide="download" class="wpss-icon" aria-hidden="true"></i>
										<?php esc_html_e( 'Download', 'wp-sell-services' ); ?>
									</a>
								<?php else : ?>
									<a class="wpss-btn wpss-btn--primary wpss-btn--block" href="<?php echo esc_url( $wpss_owned['order_url'] ); ?>"><?php esc_html_e( 'View your order', 'wp-sell-services' ); ?></a>
								<?php endif; ?>
							<?php endif; ?>
							<button type="button"
									class="wpss-btn <?php echo $wpss_owned ? 'wpss-btn--secondary' : 'wpss-btn--primary'; ?> wpss-btn--block wpss-order-btn"
									data-service="<?php echo esc_attr( $service_id ); ?>"
									data-package="<?php echo esc_attr( $index ); ?>"
									data-price="<?php echo esc_attr( $package['price'] ?? 0 ); ?>">
								<?php echo esc_html( $wpss_owned ? __( 'Buy again', 'wp-sell-services' ) : $button_text ); ?>
								<span class="wpss-btn-price">(<?php echo esc_html( wpss_format_price( (float) ( $package['price'] ?? 0 ) ) ); ?>)</span>
							</button>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</div>

			<?php
			/**
			 * Fires after a single package tab.
			 *
			 * @since 1.0.0
			 *
			 * @param int    $service_id   Service post ID.
			 * @param string $package_type Package index/type.
			 * @param array  $package      Package data.
			 */
			do_action( 'wpss_after_package_tab', $service_id, $index, $package );
			?>
		<?php endforeach; ?>
	</div>

	<?php
	if ( ! $is_own_service ) :
		// Per-service favourite toggle, in the order sidebar next to the CTA
		// (moved here from the main column). Same classes/attributes as every
		// other favourite toggle so frontend.js drives it and the state stays in
		// sync with the archive card and the buyer dashboard.
		$wpss_pkg_logged_in = is_user_logged_in();
		$wpss_pkg_favorited = false;
		if ( $wpss_pkg_logged_in ) {
			$wpss_pkg_favs      = \WPSellServices\Services\FavoritesService::get_ids( get_current_user_id() );
			$wpss_pkg_favorited = is_array( $wpss_pkg_favs ) && in_array( (int) $service_id, array_map( 'intval', $wpss_pkg_favs ), true );
		}
		$wpss_pkg_fav_label = $wpss_pkg_favorited
			? __( 'Saved to favorites', 'wp-sell-services' )
			: __( 'Save to favorites', 'wp-sell-services' );
		?>
		<?php
		// Add-ons render only inside the order modal, one click past the point
		// where a browsing buyer decides whether this service does what they
		// need - so extras existed and nobody knew (Basecamp 10236358463). This
		// says they are there; the modal still does the choosing.
		$wpss_pkg_extras = wpss_get_service_extras( $service_id );

		if ( $wpss_pkg_extras ) :
			// "From" is a money amount, so a percentage add-on (10% is not $10)
			// is left out of it; a per-unit price is the least it can cost.
			$wpss_pkg_extra_prices = array_filter(
				array_map(
					static function ( $wpss_extra ) {
						return 'percentage' === ( $wpss_extra['price_type'] ?? 'flat' ) ? 0.0 : (float) ( $wpss_extra['price'] ?? 0 );
					},
					$wpss_pkg_extras
				)
			);
			?>
			<p class="wpss-package-extras-note">
				<i data-lucide="plus-circle" class="wpss-icon wpss-icon--sm" aria-hidden="true"></i>
				<?php
				if ( $wpss_pkg_extra_prices ) {
					printf(
						/* translators: 1: number of add-ons, 2: formatted lowest add-on price. */
						esc_html( _n( '%1$d add-on available from %2$s', '%1$d add-ons available from %2$s', count( $wpss_pkg_extras ), 'wp-sell-services' ) ),
						count( $wpss_pkg_extras ),
						esc_html( wpss_format_price( min( $wpss_pkg_extra_prices ) ) )
					);
				} else {
					printf(
						/* translators: %d: number of add-ons. */
						esc_html( _n( '%d add-on available', '%d add-ons available', count( $wpss_pkg_extras ), 'wp-sell-services' ) ),
						count( $wpss_pkg_extras )
					);
				}
				?>
			</p>
		<?php endif; ?>

		<div class="wpss-package-actions">
			<button
				type="button"
				class="wpss-btn wpss-btn--ghost wpss-btn--block wpss-fav-toggle wpss-fav-toggle--inline wpss-package-fav<?php echo $wpss_pkg_favorited ? ' is-favorited' : ''; ?>"
				data-service-id="<?php echo esc_attr( (string) $service_id ); ?>"
				data-logged-in="<?php echo $wpss_pkg_logged_in ? '1' : '0'; ?>"
				aria-pressed="<?php echo $wpss_pkg_favorited ? 'true' : 'false'; ?>"
			>
				<i data-lucide="heart" class="wpss-icon wpss-icon--sm wpss-fav-toggle__icon" aria-hidden="true"></i>
				<span class="wpss-fav-toggle__label"><?php echo esc_html( $wpss_pkg_fav_label ); ?></span>
			</button>
			<?php // The same Contact Me button as the seller block and the vendor profile; it opens the contact modal. ?>
			<?php if ( ! wpss_vendor_status_block( (int) $vendor_id ) ) : ?>
			<button type="button" class="wpss-btn wpss-btn--outline wpss-btn--block wpss-contact-btn" data-vendor="<?php echo esc_attr( $vendor_id ); ?>">
				<?php esc_html_e( 'Contact me', 'wp-sell-services' ); ?>
			</button>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</div>

<?php
/**
 * Fires after the service packages widget.
 *
 * @since 1.0.0
 *
 * @param int $service_id Service post ID.
 */
do_action( 'wpss_after_service_packages', $service_id );
?>
