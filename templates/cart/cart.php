<?php
/**
 * Template: Cart Page
 *
 * Displays the standalone cart with all items, totals, and checkout CTA.
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/cart/cart.php
 *
 * @package WPSellServices\Templates
 * @since   1.6.0
 * @version 2.1.0
 *
 * @var array $cart_items Cart items from _wpss_cart user meta.
 * @var bool  $wpss_guest Whether the visitor is logged out (the cart needs an account).
 */

defined( 'ABSPATH' ) || exit;
?>
<?php
wpss_register_design_system();
wpss_enqueue_style( 'wpss-cart', 'assets/css/cart.css' );
?>

<div class="wpss-cart-page">
	<?php
	// The shared page header (ShellHeader), the same band as checkout and the
	// dashboard - and the same one the cart's logged-out branch prints.
	\WPSellServices\Frontend\ShellHeader::render( array( 'title' => __( 'Your cart', 'wp-sell-services' ) ) );
	?>

	<?php if ( ! empty( $wpss_guest ) ) : ?>
		<div class="wpss-cart-empty">
			<div class="wpss-cart-empty__icon">
				<i data-lucide="user" class="wpss-icon wpss-icon--lg" aria-hidden="true"></i>
			</div>
			<h2 class="wpss-cart-empty__title"><?php esc_html_e( 'Sign in to use your cart', 'wp-sell-services' ); ?></h2>
			<p class="wpss-cart-empty__text"><?php esc_html_e( 'Your cart is saved to your account. You can also buy any service straight from its page.', 'wp-sell-services' ); ?></p>
			<div class="wpss-cart-empty__actions">
				<a href="<?php echo esc_url( wp_login_url( wpss_get_cart_url() ) ); ?>" class="wpss-btn wpss-btn--primary"><?php esc_html_e( 'Sign in', 'wp-sell-services' ); ?></a>
				<?php if ( get_option( 'users_can_register' ) ) : ?>
					<a href="<?php echo esc_url( wpss_registration_url( wpss_get_cart_url() ) ); ?>" class="wpss-btn wpss-btn--outline"><?php esc_html_e( 'Create account', 'wp-sell-services' ); ?></a>
				<?php endif; ?>
			</div>
		</div>
	<?php elseif ( empty( $cart_items ) ) : ?>
		<div class="wpss-cart-empty">
			<div class="wpss-cart-empty__icon">
				<i data-lucide="shopping-cart" class="wpss-icon wpss-icon--lg" aria-hidden="true"></i>
			</div>
			<h2 class="wpss-cart-empty__title"><?php esc_html_e( 'Your cart is empty.', 'wp-sell-services' ); ?></h2>
			<p class="wpss-cart-empty__text"><?php esc_html_e( 'Browse our services and find the perfect match for your needs.', 'wp-sell-services' ); ?></p>
			<a href="<?php echo esc_url( wpss_get_page_url( 'services_page' ) ?: home_url( '/' ) ); ?>" class="wpss-btn wpss-btn--primary">
				<?php esc_html_e( 'Browse services', 'wp-sell-services' ); ?>
			</a>
		</div>
	<?php else : ?>
		<div class="wpss-cart-page__layout">

			<!-- Cart Items -->
			<div class="wpss-cart-items">
				<?php
				$subtotal    = 0.0;
				$tax_total   = 0.0;
				$not_charged = 0.0;
				$grand_total = 0.0;
				$tax_label   = '';
				$tax_incl    = false;
				$tax_rates   = array();

				foreach ( $cart_items as $item_key => $item ) :
					$service_id = absint( $item['service_id'] ?? 0 );

					// Priced now, the way checkout will charge it - a cart stores
					// the buyer's choices, never prices (wpss_price_cart_item()).
					$line = wpss_price_cart_item( $item );
					if ( is_wp_error( $line ) ) {
						$item['unavailable']        = true;
						$item['unavailable_reason'] = $item['unavailable_reason'] ?? $line->get_error_message();
						// Written back: the checkout button below counts what is buyable.
						$cart_items[ $item_key ] = $item;
						// Shown struck through, at what it costs - not $0.00 - and
						// kept out of the totals below.
						$wpss_resolved = wpss_resolve_service_package( $service_id, (int) ( $item['package_id'] ?? 0 ) );
						$line          = array(
							'package'      => $wpss_resolved['package'] ?? ( is_array( $item['package'] ?? null ) ? $item['package'] : array() ),
							'addons'       => array(),
							'subtotal'     => (float) ( $wpss_resolved['package']['price'] ?? 0 ) * max( 1, (int) ( $item['quantity'] ?? 1 ) ),
							'addons_total' => 0.0,
							'tax'          => 0.0,
							'total'        => 0.0,
						);
					}

					$package    = (array) $line['package'];
					$addons     = (array) $line['addons'];
					$item_total = (float) $line['subtotal'] + (float) $line['addons_total'];
					$item_qty   = max( 1, (int) ( $item['quantity'] ?? 1 ) );

					/*
					 * An item whose service has been paused stays visible so the
					 * buyer is told why, rather than watching their cart quietly
					 * empty itself - but it is not money they can spend, so it is
					 * kept out of the subtotal and out of checkout.
					 */
					$unavailable = ! empty( $item['unavailable'] );

					if ( ! $unavailable ) {
						$subtotal    += $item_total;
						$tax_total   += (float) $line['tax'];
						$not_charged += (float) ( $line['not_charged'] ?? 0 );
						$grand_total += (float) $line['total'];
						$tax_label    = (string) ( $line['tax_label'] ?? $tax_label );
						if ( (float) $line['tax'] > 0 ) {
							$tax_rates[] = (float) ( $line['tax_rate'] ?? 0 );
						}
						$tax_incl = ! empty( $line['tax_included'] );
					}

					$service_title = $service_id ? get_the_title( $service_id ) : __( 'Service', 'wp-sell-services' );
					$service_url   = $service_id ? get_permalink( $service_id ) : '';

					// Vendor name.
					$vendor_name = '';
					if ( $service_id ) {
						$vendor_id   = (int) get_post_field( 'post_author', $service_id );
						$vendor_user = $vendor_id ? get_userdata( $vendor_id ) : false;
						$vendor_name = $vendor_user ? $vendor_user->display_name : '';
					}

					// Thumbnail.
					$thumb_id  = $service_id ? get_post_thumbnail_id( $service_id ) : 0;
					$thumb_url = $thumb_id ? wp_get_attachment_image_url( $thumb_id, 'thumbnail' ) : '';
					$thumb_alt = $thumb_id ? get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ) : '';
					?>
					<div class="wpss-cart-item<?php echo $unavailable ? ' wpss-cart-item--unavailable' : ''; ?>" data-item-key="<?php echo esc_attr( $item_key ); ?>">


						<!-- Thumbnail -->
						<div class="wpss-cart-item__image">
							<?php if ( $thumb_url ) : ?>
								<img
									src="<?php echo esc_url( $thumb_url ); ?>"
									alt="<?php echo esc_attr( $thumb_alt ?: $service_title ); ?>"
									loading="lazy"
								>
							<?php else : ?>
								<div class="wpss-cart-item__placeholder">
									<i data-lucide="image" class="wpss-icon wpss-icon--lg" aria-hidden="true"></i>
								</div>
							<?php endif; ?>
						</div>

						<!-- Body -->
						<div class="wpss-cart-item__body">
							<h3 class="wpss-cart-item__title">
								<?php if ( $service_url ) : ?>
									<a href="<?php echo esc_url( $service_url ); ?>">
										<?php echo esc_html( $service_title ); ?>
									</a>
								<?php else : ?>
									<?php echo esc_html( $service_title ); ?>
								<?php endif; ?>
							</h3>

							<?php if ( $vendor_name ) : ?>
								<p class="wpss-cart-item__vendor">
									<?php
									printf(
										/* translators: %s: vendor or user display name */
										esc_html__( 'by %s', 'wp-sell-services' ),
										esc_html( $vendor_name )
									);
									?>
								</p>
							<?php endif; ?>

							<?php
							// Under the title: as the item's first child it took the
							// thumbnail column (QA, Basecamp 10337190248).
							if ( $unavailable ) :
								?>
								<p class="wpss-cart-item__unavailable" role="status">
									<?php
									echo esc_html(
										(string) ( $item['unavailable_reason'] ?? __( 'This service is not currently available.', 'wp-sell-services' ) )
									);
									?>
								</p>
							<?php endif; ?>

							<div class="wpss-cart-item__meta">
								<?php if ( ! empty( $package['name'] ) ) : ?>
									<span class="wpss-cart-item__package">
										<?php echo esc_html( $package['name'] . ( $item_qty > 1 ? " \u{00D7} {$item_qty}" : '' ) ); ?>
									</span>
								<?php endif; ?>
								<span class="wpss-cart-item__price">
									<?php echo wp_kses_post( wpss_catalog_price_html( (float) $line['subtotal'], 'cart-item' ) ); ?>
								</span>
							</div>

							<?php if ( ! empty( $addons ) ) : ?>
								<div class="wpss-cart-item__addons">
									<div class="wpss-cart-item__addons-label">
										<?php esc_html_e( 'Add-ons', 'wp-sell-services' ); ?>
									</div>
									<?php foreach ( $addons as $addon ) : ?>
										<?php
										$addon_title = (string) ( $addon['title'] ?? '' );
										$addon_price = (float) ( $addon['price'] ?? 0 );
										$addon_note  = (int) ( $addon['quantity'] ?? 1 ) > 1 ? "\u{00D7} " . (int) $addon['quantity'] : (string) ( $addon['option'] ?? '' );
										?>
										<div class="wpss-cart-item__addon">
											<span><?php echo esc_html( trim( $addon_title . ' ' . $addon_note ) ); ?></span>
											<span class="wpss-cart-item__addon-price">
												+<?php echo wp_kses_post( wpss_catalog_price_html( $addon_price, 'cart-addon' ) ); ?>
											</span>
										</div>
									<?php endforeach; ?>
									<div class="wpss-cart-item__addon wpss-cart-item__line-total">
										<span><?php esc_html_e( 'Item total', 'wp-sell-services' ); ?></span>
										<span><?php echo wp_kses_post( wpss_catalog_price_html( (float) $item_total, 'cart-item-total' ) ); ?></span>
									</div>
								</div>
							<?php endif; ?>
						</div>

						<!-- Remove -->
						<div class="wpss-cart-item__remove">
							<button
								type="button"
								class="wpss-cart-item__remove-btn wpss-remove-cart-item"
								data-item-key="<?php echo esc_attr( $item_key ); ?>"
								aria-label="<?php esc_attr_e( 'Remove item', 'wp-sell-services' ); ?>"
							>
								<i data-lucide="x" class="wpss-icon" aria-hidden="true"></i>
							</button>
						</div>
					</div>
				<?php endforeach; ?>
			</div>

			<!-- Totals Sidebar -->
			<div class="wpss-cart-summary">
				<h2 class="wpss-cart-summary__heading"><?php esc_html_e( 'Order summary', 'wp-sell-services' ); ?></h2>

				<div class="wpss-cart-summary__line">
					<span>
						<?php
						// The lines that can be bought: the total beside it leaves
						// an unavailable service out, so the count does too.
						$wpss_buyable = count( array_filter( (array) $cart_items, static fn( $wpss_line ) => empty( $wpss_line['unavailable'] ) ) );
						printf(
							/* translators: %d: number of items */
							esc_html( _n( '%d item', '%d items', $wpss_buyable, 'wp-sell-services' ) ),
							(int) $wpss_buyable
						);
						?>
					</span>
					<span><?php echo wp_kses_post( wpss_catalog_price_html( (float) $subtotal, 'cart-subtotal' ) ); ?></span>
				</div>

				<?php if ( $tax_total > 0 ) : ?>
					<div class="wpss-cart-summary__line">
						<span>
							<?php
							// One rate across the cart reads "VAT (20%)", as checkout does; mixed rates name the tax only.
							$cart_tax_name = $tax_label ? $tax_label : __( 'Tax', 'wp-sell-services' );
							$cart_tax_rate = 1 === count( array_unique( $tax_rates ) ) && $tax_rates[0] > 0 ? $tax_rates[0] : null;
							if ( null !== $cart_tax_rate ) {
								$cart_tax_name = $tax_incl
									/* translators: 1: tax label, e.g. VAT. 2: tax rate in percent. */
									? sprintf( __( '%1$s (%2$s%%, included)', 'wp-sell-services' ), $cart_tax_name, $cart_tax_rate )
									: sprintf( '%s (%s%%)', $cart_tax_name, $cart_tax_rate );
							} elseif ( $tax_incl ) {
								/* translators: %s: tax label, e.g. VAT. */
								$cart_tax_name = sprintf( __( '%s (included)', 'wp-sell-services' ), $cart_tax_name );
							}
							echo esc_html( $cart_tax_name );
							?>
						</span>
						<span><?php echo wp_kses_post( wpss_catalog_price_html( (float) $tax_total, 'cart-tax' ) ); ?></span>
					</div>
				<?php elseif ( $not_charged > 0 ) : ?>
					<div class="wpss-cart-summary__line">
						<span><?php esc_html_e( 'Tax not charged', 'wp-sell-services' ); ?></span>
						<span><?php echo esc_html( wpss_format_price( -$not_charged ) ); ?></span>
					</div>
				<?php endif; ?>

				<div class="wpss-cart-summary__total">
					<span><?php esc_html_e( 'Total', 'wp-sell-services' ); ?></span>
					<span><?php echo wp_kses_post( wpss_catalog_price_html( (float) $grand_total, 'cart-total' ) ); ?></span>
				</div>

				<?php
				/**
				 * Fires after a payable total is displayed, before its pay/continue CTA.
				 *
				 * ONE hook for every surface that shows an amount the shopper is about to
				 * pay — this cart summary and the standalone checkout. Deliberately not a
				 * cart-specific name: the buy flow goes straight from the order modal to
				 * /service-checkout/ without touching this template at all, so a hook that
				 * only fired here would decorate a page many shoppers never see.
				 *
				 * The total is passed in the store BASE currency, which is what is
				 * charged. Consumers must state it, never replace it.
				 *
				 * @since 1.5.1
				 *
				 * @param float  $total   Payable total in the store base currency.
				 * @param string $context Surface identifier ('cart', 'checkout').
				 */
				do_action( 'wpss_payable_total_after', (float) $grand_total, 'cart' );
				?>

				<?php
				/*
				 * Count what is actually buyable.
				 *
				 * A cart holding nothing but paused services must not offer a
				 * checkout button that can only fail - the buyer would press it,
				 * land on an empty checkout and have no idea why.
				 */
				$wpss_buyable = 0;
				foreach ( $cart_items as $wpss_item ) {
					if ( empty( $wpss_item['unavailable'] ) ) {
						++$wpss_buyable;
					}
				}
				?>

				<div class="wpss-cart-summary__cta">
					<?php if ( 0 === $wpss_buyable ) : ?>
						<p class="wpss-cart-summary__blocked" role="status">
							<?php esc_html_e( 'Nothing in your cart is available to buy right now. Remove the unavailable items, or check back when the vendors are taking orders again.', 'wp-sell-services' ); ?>
						</p>
					<?php else : ?>
					<a href="<?php echo esc_url( wpss_get_checkout_base_url() ); ?>" class="wpss-btn wpss-btn--primary">
						<?php esc_html_e( 'Proceed to checkout', 'wp-sell-services' ); ?>
					</a>
					<?php endif; ?>
				</div>
			</div>
		</div>
	<?php endif; ?>
</div>

