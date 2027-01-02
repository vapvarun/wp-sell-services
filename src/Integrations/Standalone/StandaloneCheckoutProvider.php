<?php
/**
 * Standalone Checkout Provider
 *
 * @package WPSellServices\Integrations\Standalone
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Integrations\Standalone;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Checkout\CheckoutIntentService;
use WPSellServices\Integrations\Contracts\CheckoutProviderInterface;
use WPSellServices\Models\ServiceOrder;

/**
 * Checkout provider for standalone mode.
 *
 * @since 1.0.0
 */
class StandaloneCheckoutProvider implements CheckoutProviderInterface {

	/**
	 * User meta key for cart data.
	 */
	private const CART_META_KEY = '_wpss_cart';

	/**
	 * Add service-specific data to cart item.
	 *
	 * @param array $cart_item_data Existing cart item data.
	 * @param int   $product_id     Product/Service ID.
	 * @param int   $variation_id   Variation ID (not used).
	 * @return array
	 */
	public function add_cart_item_data( array $cart_item_data, int $product_id, int $variation_id ): array {
		return $cart_item_data;
	}

	/**
	 * Validate service can be added to cart.
	 *
	 * @param int $product_id Service ID.
	 * @param int $quantity   Quantity.
	 * @return bool
	 */
	public function validate_add_to_cart( int $product_id, int $quantity ): bool {
		$service = wpss_get_service( $product_id );

		if ( ! $service || ! $service->is_active() ) {
			return false;
		}

		// Services are quantity 1 only.
		if ( $quantity > 1 ) {
			return false;
		}

		// Check vendor availability.
		$vendor = $service->get_vendor();
		if ( $vendor && ! $vendor->can_accept_orders() ) {
			return false;
		}

		return true;
	}

	/**
	 * Get checkout URL for a service.
	 *
	 * @param int   $service_id Service ID.
	 * @param array $args       Additional arguments.
	 * @return string
	 */
	public function get_checkout_url( int $service_id, array $args = [] ): string {
		$checkout_id = (int) wpss_get_page_id( 'checkout' );
		$url         = ( $checkout_id && ! get_option( 'permalink_structure' ) )
			? add_query_arg( 'wpss_service_id', $service_id, get_permalink( $checkout_id ) )
			: wpss_route_url(
				StandaloneAdapter::get_checkout_slug() . '/' . $service_id . '/',
				array(
					'wpss_checkout'   => 1,
					'wpss_service_id' => $service_id,
				)
			);

		// Index 0 is a real package, so the arg must survive it.
		if ( isset( $args['package_id'] ) && '' !== $args['package_id'] ) {
			$url = add_query_arg( 'package', (int) $args['package_id'], $url );
		}

		if ( ! empty( $args['addons'] ) ) {
			$url = add_query_arg( 'addons', implode( ',', $args['addons'] ), $url );
		}

		return $url;
	}

	/**
	 * Check if cart contains service items.
	 *
	 * @return bool
	 */
	public function cart_has_sellable_items(): bool {
		$cart = $this->get_cart();
		return ! empty( $cart );
	}

	/**
	 * Get service items in cart.
	 *
	 * @return array
	 */
	public function get_cart_sellable_items(): array {
		return $this->get_cart();
	}

	/**
	 * Process checkout for services.
	 *
	 * @param int   $order_id   Order ID.
	 * @param array $order_data Order data.
	 * @return void
	 */
	public function process_checkout( int $order_id, array $order_data ): void {
		// Remove only the purchased service from cart, keeping other items.
		$service_id = (int) ( $order_data['service_id'] ?? 0 );
		if ( $service_id ) {
			$this->remove_from_cart( $service_id );
		} else {
			$this->clear_cart();
		}

		/**
		 * Fires after standalone checkout processing.
		 *
		 * @param int   $order_id   Order ID.
		 * @param array $order_data Order data.
		 */
		do_action( 'wpss_standalone_checkout_processed', $order_id, $order_data );
	}

	/**
	 * Redirect after successful checkout.
	 *
	 * @param int $order_id Order ID.
	 * @return string|null
	 */
	public function get_thankyou_redirect( int $order_id ): ?string {
		return wpss_get_order_requirements_url( $order_id );
	}

	/**
	 * Enforce quantity limits for services.
	 *
	 * @param int $max_qty    Current max quantity.
	 * @param int $product_id Product ID.
	 * @return int
	 */
	public function filter_quantity_max( int $max_qty, int $product_id ): int {
		return 1;
	}

	/**
	 * Render the outcome for a buyer returning from off-site authentication.
	 *
	 * Display only — fulfilment stays with the webhook, which is what Stripe
	 * prescribes because a buyer may close the tab before ever getting back
	 * here. The gateway reconciles idempotently, so this page reports what
	 * happened rather than deciding it.
	 *
	 * Every branch avoids offering a second payment for a charge that already
	 * succeeded. "Processing" deliberately does not, either: the money moved,
	 * and the honest instruction is to wait, not to pay again.
	 *
	 * @since 1.4.0
	 *
	 * @since 2.0.0 Any gateway that supports redirect_return, named by wpss_return=<id>.
	 *
	 * @param string                $gateway_id Gateway the buyer returns from.
	 * @param array<string, string> $query      The return URL's query arguments.
	 * @return string
	 */
	private function render_payment_return( string $gateway_id, array $query ): string {
		$gateway = wpss()->get_payment_gateways()[ $gateway_id ] ?? null;

		// An off gateway still settles a return: the buyer has already paid on the provider's page.
		if ( ! $gateway || ! wpss_gateway_supports( $gateway, 'redirect_return' ) ) {
			return '<div class="wpss-checkout-return wpss-notice wpss-notice--info"><p>'
				. esc_html__( 'We are confirming your payment. Please check your orders in a moment — do not pay again.', 'wp-sell-services' )
				. '</p></div>';
		}

		$result   = $gateway->reconcile_redirect_return( $query );
		$orders   = wpss_get_page_url( 'dashboard' );
		$continue = '';

		ob_start();

		if ( 'paid' === $result['status'] ) {
			$order_url = $result['order_id'] > 0 ? wpss_get_order_url( (int) $result['order_id'] ) : $orders;
			?>
			<div class="wpss-checkout-return wpss-checkout-return--paid">
				<h2><?php esc_html_e( 'Payment received', 'wp-sell-services' ); ?></h2>
				<p><?php esc_html_e( 'Thank you. Your payment is confirmed and your order is on its way to the vendor.', 'wp-sell-services' ); ?></p>
				<p><a class="wpss-btn wpss-btn--primary" href="<?php echo esc_url( $order_url ); ?>"><?php esc_html_e( 'View your order', 'wp-sell-services' ); ?></a></p>
			</div>
			<?php
		} elseif ( 'processing' === $result['status'] ) {
			// Refresh rather than ask for another payment. The webhook usually
			// settles within a second or two.
			?>
			<div class="wpss-checkout-return wpss-checkout-return--processing" data-wpss-return-poll="1">
				<h2><?php esc_html_e( 'Confirming your payment', 'wp-sell-services' ); ?></h2>
				<p><?php echo esc_html( $result['message'] ); ?></p>
				<p><strong><?php esc_html_e( 'Please do not pay again.', 'wp-sell-services' ); ?></strong></p>
				<p><a class="wpss-btn wpss-btn--primary" href="<?php echo esc_url( $orders ); ?>"><?php esc_html_e( 'Go to your orders', 'wp-sell-services' ); ?></a></p>
			</div>
			<?php
			// checkout.js reloads a [data-wpss-return-poll] page every 5 seconds.
			$this->enqueue_checkout_script();
		} else {
			// Genuinely not paid — this is the ONE branch where offering to pay
			// again is correct.
			$continue = wpss_get_checkout_base_url();
			?>
			<div class="wpss-checkout-return wpss-checkout-return--failed">
				<h2><?php esc_html_e( 'Payment not completed', 'wp-sell-services' ); ?></h2>
				<p><?php echo esc_html( $result['message'] ); ?></p>
				<?php if ( $continue ) : ?>
					<p><a class="wpss-btn wpss-btn--primary" href="<?php echo esc_url( $continue ); ?>"><?php esc_html_e( 'Try another payment method', 'wp-sell-services' ); ?></a></p>
				<?php endif; ?>
			</div>
			<?php
		}

		return (string) ob_get_clean();
	}

	/**
	 * Render checkout shortcode.
	 *
	 * Handles both regular service purchase and pay_order flow (from proposal acceptance).
	 * Both flows render through the same render_checkout_form() template.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_checkout_shortcode( array $atts ): string {
		// The page's own heading on every checkout state (form, pay-order,
		// payment return, empty, sign-in): the shared page header the cart and
		// dashboard use (ShellHeader), so the
		// theme's page title is suppressed here (ShellHeader) and the page does
		// not open on a 64px "Service Checkout" (Basecamp 10337204220).
		return \WPSellServices\Frontend\ShellHeader::render(
			array(
				'title' => __( 'Checkout', 'wp-sell-services' ),
				'echo'  => false,
			)
		) . $this->render_checkout_body( $atts );
	}

	/**
	 * The checkout body for the current request.
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @return string
	 */
	private function render_checkout_body( array $atts ): string {
		return $this->gateway_return_notice() . $this->render_checkout_inner( $atts );
	}

	/**
	 * Notice for a buyer sent back from a gateway's own page.
	 *
	 * PayPal returns a cancelled approval to ?step=cancelled and a failed
	 * capture to ?step=error; nothing read the parameter, so the buyer landed
	 * on a silent checkout (Basecamp 10346279564).
	 *
	 * @return string Notice HTML, or '' when there is nothing to say.
	 */
	private function gateway_return_notice(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag.
		$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '';

		$messages = array(
			'cancelled' => __( 'Payment was cancelled. You have not been charged. You can try again below.', 'wp-sell-services' ),
			'error'     => __( 'We could not confirm your payment. Check My Orders before paying again; if nothing is there, try again below.', 'wp-sell-services' ),
		);

		if ( ! isset( $messages[ $step ] ) ) {
			return '';
		}

		return '<div class="wpss-notice wpss-notice--' . ( 'error' === $step ? 'error' : 'warning' ) . '" role="alert">' . esc_html( $messages[ $step ] ) . '</div>';
	}

	/**
	 * The checkout body itself, without the gateway return notice.
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @return string
	 */
	private function render_checkout_inner( array $atts ): string {
		// Enqueue frontend assets for proper styling and functionality.
		wpss_enqueue_frontend_assets();

		// A buyer coming back from an off-site authentication (redirect-based 3D
		// Secure, or any redirect payment method) lands here with the gateway's
		// own parameters on the URL. Show them the OUTCOME — never the checkout
		// form again. The charge has already happened, so re-rendering a live
		// Pay button over it is an invitation to pay twice.
		// A Stripe return URL from before 2.0.0 carries payment_intent but no wpss_return.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$query     = array_map( 'sanitize_text_field', wp_unslash( array_filter( $_GET, 'is_string' ) ) );
		$return_id = sanitize_key( $query['wpss_return'] ?? ( isset( $query['payment_intent'] ) ? 'stripe' : '' ) );

		if ( '' !== $return_id ) {
			return $this->render_payment_return( $return_id, $query );
		}

		// Check if paying for an existing order (from proposal acceptance).
		$pay_order_id = (int) get_query_var( 'wpss_pay_order', 0 );
		if ( ! $pay_order_id ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$pay_order_id = isset( $_GET['pay_order'] ) ? absint( wp_unslash( $_GET['pay_order'] ) ) : 0;
		}

		if ( $pay_order_id ) {
			return $this->render_pay_order_checkout( $pay_order_id );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$service_id = isset( $_GET['service_id'] ) ? absint( wp_unslash( $_GET['service_id'] ) ) : 0;
		// Fallback: frontend.js WPSS.checkout() sends 'service' param.
		if ( ! $service_id ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$service_id = isset( $_GET['service'] ) ? absint( wp_unslash( $_GET['service'] ) ) : absint( get_query_var( 'wpss_service_id' ) );
		}

		/*
		 * Nothing unsellable gets a Pay button - from the cart or from a link.
		 *
		 * Checked here, before any of the render paths below, because there are
		 * several of them (single service, multi-cart, package preselected) and
		 * a guard inside one is a guard the other two do not have. Paying for
		 * an existing order and returning from a gateway have already been
		 * handled above and are deliberately not affected: that money has moved.
		 */
		$blocked = $this->blocked_checkout_notice( $service_id );

		if ( '' !== $blocked ) {
			return $blocked;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$package_id = isset( $_GET['package'] ) ? absint( wp_unslash( $_GET['package'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$quantity = isset( $_GET['quantity'] ) ? absint( wp_unslash( $_GET['quantity'] ) ) : 1;
		$quantity = max( 1, $quantity ); // The pricer applies the service's ceiling (wpss_max_order_quantity).

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$addon_ids_raw = isset( $_GET['addons'] ) ? sanitize_text_field( wp_unslash( $_GET['addons'] ) ) : '';
		// The full selection (quantity, option, text) when the order modal sent
		// one; ids alone otherwise. Normalised by the pricer, never a price.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalised by wpss_normalize_addon_selection().
		$addon_sel = isset( $_GET['addon_sel'] ) ? wp_unslash( $_GET['addon_sel'] ) : '';
		if ( is_string( $addon_sel ) && '' !== $addon_sel ) {
			$addon_ids_raw = $addon_sel;
		}

		// If no service_id in URL, try to load from user's cart.
		if ( ! $service_id ) {
			$cart = $this->get_cart();

			if ( count( $cart ) > 1 ) {
				// Multi-service checkout: render all cart items together.
				return $this->render_multi_checkout_form( $cart );
			}

			if ( ! empty( $cart ) ) {
				// Use the most recently added cart item.
				$cart_item  = end( $cart );
				$service_id = (int) ( $cart_item['service_id'] ?? 0 );
				$package_id = $package_id ?: (int) ( $cart_item['package_id'] ?? 0 );
				$quantity   = max( 1, (int) ( $cart_item['quantity'] ?? 1 ) );

				// Restore addons from cart item if not provided via URL.
				// '' means the URL carried none; "0" means it carried the FIRST
				// add-on, and a truthiness test here discarded that selection in
				// favour of the cart's - see the comment at the resolve site below.
				if ( '' === $addon_ids_raw && ! empty( $cart_item['addons'] ) ) {
					$addon_ids_raw = $cart_item['addons'];
				}
			}
		}

		if ( ! $service_id ) {
			/*
			 * Last line of defence for the pay-one-order route.
			 *
			 * A buyer following /{checkout}/pay/{id}/ is answered by
			 * render_pay_order_checkout() above, which has no path to the empty
			 * state below - every failure it has returns a specific message. But
			 * that depends on the rewrite rule resolving, and if the rule is
			 * missing or stale the request lands here instead, where the buyer
			 * is told their cart is empty while they are trying to pay a
			 * specific invoice (Basecamp 10240017271).
			 *
			 * The rule self-heals in StandaloneAdapter and I could not reproduce
			 * the report on current code, so this should be unreachable. It is
			 * cheap, and "your cart is empty" in front of someone holding a bill
			 * is the kind of thing that costs a sale rather than a bug report.
			 */
			$pay_path_id = 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			if ( $request_uri && preg_match( '#/pay/([0-9]+)/?(?:\?|$)#', $request_uri, $m ) ) {
				$pay_path_id = (int) $m[1];
			}

			if ( $pay_path_id > 0 ) {
				return $this->render_pay_order_checkout( $pay_path_id );
			}

			// Reaching checkout with an empty cart is an ordinary state, not a
			// failure: a red "No service selected." error alert blamed the buyer
			// for something that had not gone wrong and offered no way forward.
			// Mirror the cart page's empty state — same icon/title/text/CTA
			// shape — so the dead end becomes a route back to browsing.
			ob_start();
			?>
			<div class="wpss-cart-empty">
				<div class="wpss-cart-empty__icon">
					<i data-lucide="shopping-cart" class="wpss-icon wpss-icon--lg" aria-hidden="true"></i>
				</div>
				<h2 class="wpss-cart-empty__title"><?php esc_html_e( 'Your cart is empty.', 'wp-sell-services' ); ?></h2>
				<p class="wpss-cart-empty__text"><?php esc_html_e( 'Choose a service and a package to check out.', 'wp-sell-services' ); ?></p>
				<a href="<?php echo esc_url( wpss_get_page_url( 'services_page' ) ? wpss_get_page_url( 'services_page' ) : home_url( '/' ) ); ?>" class="wpss-btn wpss-btn--primary">
					<?php esc_html_e( 'Browse services', 'wp-sell-services' ); ?>
				</a>
			</div>
			<?php
			return (string) ob_get_clean();
		}

		$service = wpss_get_service( $service_id );

		if ( ! $service ) {
			return '<p>' . esc_html__( 'Service not found.', 'wp-sell-services' ) . '</p>';
		}

		ob_start();
		$this->render_checkout_form( $service, $package_id, $quantity, null, $addon_ids_raw );
		return ob_get_clean();
	}

	/**
	 * Where "Back to order" goes from a pay page.
	 *
	 * A sub-order (tip, extension, milestone phase) goes back to the order it
	 * hangs off; any other order goes to itself. A proposal order's
	 * platform_order_id is the buyer request, not an order, so reading it as
	 * the parent left the refusal page's link empty.
	 *
	 * @since 1.9.4
	 *
	 * @param object $order Order being paid.
	 * @return string
	 */
	private static function back_to_order_url( object $order ): string {
		$parent = in_array( (string) ( $order->platform ?? '' ), wpss_get_sub_order_platforms(), true ) ? (int) ( $order->platform_order_id ?? 0 ) : 0;

		return wpss_get_order_url( $parent > 0 ? $parent : (int) $order->id );
	}

	/**
	 * Load and validate pay_order, then render the same checkout form.
	 *
	 * @param int $order_id Order ID to pay.
	 * @return string HTML content.
	 */
	private function render_pay_order_checkout( int $order_id ): string {
		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return '<p class="wpss-alert wpss-alert-error">' . esc_html__( 'Order not found.', 'wp-sell-services' ) . '</p>';
		}

		// A logged-out buyer following a pay link is asked to sign in and comes back here, not told they have no permission.
		if ( ! is_user_logged_in() ) {
			return sprintf(
				'<p class="wpss-alert wpss-alert-info">%s</p><p><a class="wpss-btn wpss-btn--primary" href="%s">%s</a></p>',
				esc_html__( 'Please sign in to pay for this order.', 'wp-sell-services' ),
				esc_url( wp_login_url( wpss_get_pay_order_url( $order_id, $order ) ) ),
				esc_html__( 'Sign in', 'wp-sell-services' )
			);
		}

		// Only the customer who owns this order can pay.
		if ( (int) $order->customer_id !== get_current_user_id() ) {
			return '<p class="wpss-alert wpss-alert-error">' . esc_html__( 'You do not have permission to pay for this order.', 'wp-sell-services' ) . '</p>';
		}

		$refusal = wpss_get_order_payment_refusal( $order );
		if ( '' !== $refusal ) {
			return sprintf(
				'<p class="wpss-alert wpss-alert-info">%s</p><p><a class="wpss-btn wpss-btn--secondary" href="%s">%s</a></p>',
				esc_html( $refusal ),
				esc_url( self::back_to_order_url( $order ) ),
				esc_html__( 'Back to order', 'wp-sell-services' )
			);
		}

		// Sub-orders (tip, extension, milestone) are one-shot credits or
		// top-ups on an existing project. They don't have the "Requirements
		// → Seller Works → Review → Complete" lifecycle, so the general
		// 5-step "What happens next?" stepper misleads buyers. Detect once
		// here and the template block below swaps in a 2-step flow.
		$sub_order_platforms = array(
			\WPSellServices\Services\TippingService::ORDER_TYPE,
			\WPSellServices\Services\ExtensionOrderService::ORDER_TYPE,
			\WPSellServices\Services\MilestoneService::ORDER_TYPE,
		);
		$is_sub_order        = in_array( (string) ( $order->platform ?? '' ), $sub_order_platforms, true );

		$service = $order->get_service();

		// For proposal-based orders, service_id may be 0. Build a placeholder service
		// from the order/proposal metadata so the checkout form can still render.
		if ( ! $service ) {
			$service = $this->build_proposal_service_placeholder( $order );
		}

		if ( ! $service ) {
			return '<p class="wpss-alert wpss-alert-error">' . esc_html__( 'Service not found.', 'wp-sell-services' ) . '</p>';
		}

		ob_start();
		$this->render_checkout_form( $service, 0, 1, $order );
		return ob_get_clean();
	}

	/**
	 * Build a lightweight Service-like placeholder for proposal-based orders.
	 *
	 * When a buyer request is converted to an order the service_id is typically 0
	 * because the order originated from a proposal, not a service listing. This method
	 * extracts the request title from the order meta snapshot so the checkout template
	 * has something meaningful to display.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return \WPSellServices\Models\Service|null Placeholder service or null.
	 */
	private function build_proposal_service_placeholder( ServiceOrder $order ): ?\WPSellServices\Models\Service {
		$title = wpss_get_order_title( $order );

		if ( ! $title ) {
			/* translators: %s: order number */
			$title = sprintf( __( 'Order %s', 'wp-sell-services' ), $order->order_number );
		}

		// Create a minimal WP_Post to pass to Service::from_post().
		$now              = current_time( 'mysql', true );
		$placeholder_post = new \WP_Post(
			(object) array(
				'ID'                => 0,
				'post_title'        => $title,
				'post_status'       => 'publish',
				'post_type'         => 'wpss_service',
				'post_content'      => '',
				'post_excerpt'      => '',
				'post_author'       => $order->vendor_id,
				'post_date_gmt'     => $now,
				'post_modified_gmt' => $now,
			)
		);

		return \WPSellServices\Models\Service::from_post( $placeholder_post );
	}

	/**
	 * Render checkout form.
	 *
	 * Used for both regular checkout and pay_order flow. When $pay_order is provided,
	 * the order total is used directly (skipping package price and tax calculation).
	 *
	 * @param \WPSellServices\Models\Service           $service    Service.
	 * @param int                                      $package_id Selected package ID (ignored when $pay_order is set).
	 * @param int                                      $quantity   Quantity (ignored when $pay_order is set).
	 * @param \WPSellServices\Models\ServiceOrder|null $pay_order       Existing order to pay (from proposal acceptance).
	 * @param mixed                                    $selection       Add-on selection (see wpss_normalize_addon_selection()).
	 * @return void
	 */
	private function render_checkout_form( $service, int $package_id = 0, int $quantity = 1, ?ServiceOrder $pay_order = null, $selection = array() ): void {
		$is_pay_order = null !== $pay_order;

		// Sub-orders (tip, extension, milestone) skip the 5-step "Pay →
		// Requirements → Seller Works → Review → Complete" stepper — those
		// lifecycle steps don't apply to a one-shot credit or top-up.
		$is_sub_order = false;
		if ( $is_pay_order ) {
			$sub_order_platforms = array(
				\WPSellServices\Services\TippingService::ORDER_TYPE,
				\WPSellServices\Services\ExtensionOrderService::ORDER_TYPE,
				\WPSellServices\Services\MilestoneService::ORDER_TYPE,
			);
			$is_sub_order        = in_array( (string) ( $pay_order->platform ?? '' ), $sub_order_platforms, true );
		}

		if ( $is_pay_order ) {
			// Pay-order flow: use the order total directly (tax already included).
			$total    = (float) $pay_order->total;
			$currency = $pay_order->currency ?: wpss_get_currency();
			// The tax the order was priced with, so the page shows the VAT line the total already carries.
			$pay_tax      = wpss_get_order_tax( $pay_order );
			$tax_amount   = $pay_tax['amount'];
			$tax_rate     = $pay_tax['rate'];
			$tax_label    = $pay_tax['label'];
			$tax_included = $pay_tax['included'];
			$price        = $total;

			$selected_package = null;
			$vendor           = get_user_by( 'id', $pay_order->vendor_id );
			$vendor_name      = $vendor ? $vendor->display_name : '';
		} else {
			// Said on arrival; the gateways refuse it anyway once the form is filled in.
			if ( get_current_user_id() && (int) $service->vendor_id === get_current_user_id() ) {
				echo '<p class="wpss-alert wpss-alert-error">' . esc_html__( 'You cannot purchase your own service.', 'wp-sell-services' ) . '</p>';
				return;
			}

			// Regular checkout flow: priced by the one pricer the gateways charge through.
			$line = CheckoutIntentService::price_service_line( (int) $service->id, $package_id, $quantity, $selection );

			if ( is_wp_error( $line ) ) {
				echo '<p class="wpss-alert wpss-alert-error">' . esc_html( $line->get_error_message() ) . '</p>';
				return;
			}

			// Show the quantity the pricer used, not the one asked for.
			$quantity         = (int) $line['quantity'];
			$selected_package = $line['package'];
			$package_id       = (int) $line['package_id'];
			$addon_lines      = $line['addons'];
			$addons_total     = (float) $line['addons_total'];
			$price            = (float) $line['subtotal'] + $addons_total;
			$currency         = wpss_get_currency();
			$tax_rate         = (float) $line['tax_rate'];
			$tax_amount       = (float) $line['tax'];
			$tax_label        = (string) $line['tax_label'];
			$tax_included     = ! empty( $line['tax_included'] );
			$total            = (float) $line['total'];
			$vendor_name      = '';
		}

		// The methods this checkout offers, in the owner's order (pay-order: the order's own currency).
		$enabled_gateways = wpss_get_checkout_gateways( $is_pay_order ? (string) $pay_order->currency : '' );

		// Vendor data for regular checkout.
		if ( ! $is_pay_order ) {
			$vendor            = get_userdata( $service->vendor_id );
			$vendor_name       = $vendor ? $vendor->display_name : '';
			$vendor_avatar_url = get_avatar_url( $service->vendor_id, array( 'size' => 48 ) );
		} else {
			$vendor_avatar_url = get_avatar_url( $pay_order->vendor_id, array( 'size' => 48 ) );
		}

		// Delivery as the order will count it - Express and add-on days
		// included - so Service Details and the reassurance row promise the day
		// the deadline will say (Basecamp 10337201764).
		$delivery_days = $is_pay_order ? (int) ( $selected_package['delivery_days'] ?? 0 ) : (int) $line['delivery_days'];
		// A digital product is downloaded on payment: no delivery time to promise.
		if ( ! wpss_service_type_supports( $is_pay_order ? (int) $pay_order->service_id : (int) $service->id, 'delivery' ) ) {
			$delivery_days = 0;
		}
		$revisions = $selected_package['revisions'] ?? 0;

		$rating       = wpss_get_service_rating( (int) $service->id );
		$review_count = $rating['count'];
		$review_avg   = $rating['average'];

		// Summary lines for templates/checkout/summary.php.
		$summary_lines = array();
		if ( $is_pay_order ) {
			if ( $tax_amount > 0 || $pay_tax['not_charged'] > 0 ) {
				$summary_lines[] = array(
					'label'  => __( 'Subtotal', 'wp-sell-services' ),
					'amount' => $tax_included ? $total + $pay_tax['not_charged'] : $total - $tax_amount,
				);
			}
			if ( $tax_amount > 0 ) {
				$summary_lines[] = self::tax_summary_line( $tax_label, $tax_rate, $tax_amount, $tax_included );
			} else {
				foreach ( wpss_order_tax_rows( $pay_order ) as $tax_row ) {
					$summary_lines[] = $tax_row + array( 'type' => 'tax' );
				}
			}
			$summary_lines[] = array(
				'label'  => __( 'Order total', 'wp-sell-services' ),
				'amount' => $total,
				'strong' => true,
			);
		} else {
			if ( $selected_package ) {
				$summary_lines[] = array(
					'label'  => (string) ( $selected_package['name'] ?? '' ),
					'note'   => $quantity > 1 ? "\u{00D7} " . $quantity : '',
					'amount' => $price - $addons_total,
				);
			}
			foreach ( $addon_lines as $addon_item ) {
				$summary_lines[] = array(
					'label'  => $addon_item['title'],
					'note'   => $addon_item['quantity'] > 1 ? "\u{00D7} " . $addon_item['quantity'] : (string) $addon_item['option'],
					'amount' => $addon_item['price'],
					'type'   => 'addon',
				);
			}
			$tax_row = self::tax_summary( array( $line ) )['line'];
			if ( $tax_row ) {
				$summary_lines[] = $tax_row;
			}
		}

		$this->enqueue_checkout_script();
		?>

		<?php
		wpss_register_design_system();
		wpss_enqueue_style( 'wpss-checkout', 'assets/css/checkout.css' );
		?>

		<div class="wpss-checkout-page">
			<!-- Header bar -->
			<div class="wpss-co-header">
				<?php // A proposal order has no service page to go back to: its way back is the order. ?>
				<?php $back_to_order_view = $is_pay_order && ( $service->id <= 0 || $is_sub_order ); ?>
				<a href="<?php echo esc_url( $back_to_order_view ? self::back_to_order_url( $pay_order ) : ( $service->id > 0 ? get_permalink( $service->id ) : home_url( '/' ) ) ); ?>" class="wpss-co-header__back">
					<span aria-hidden="true">&larr;</span>
					<?php echo $back_to_order_view ? esc_html__( 'Back to order', 'wp-sell-services' ) : esc_html__( 'Back to service', 'wp-sell-services' ); ?>
				</a>
				<span class="wpss-co-header__secure">
					<i data-lucide="lock" class="wpss-icon wpss-icon--sm" aria-hidden="true"></i>
					<?php esc_html_e( 'Secure checkout', 'wp-sell-services' ); ?>
				</span>
			</div>

			<?php
			/*
			 * The sign-in wall, shown only when the owner has NOT enabled
			 * account-at-checkout. With it enabled the form renders normally for a
			 * logged-out buyer: the billing block already collects first name, last
			 * name and email — the three locked billing fields — and the checkout
			 * script creates the account from them before paying, so `customer_id`
			 * is a real user from the first moment. See
			 * wpss_checkout_creates_accounts().
			 */
			?>
			<?php if ( ! is_user_logged_in() && ! wpss_checkout_creates_accounts() ) : ?>
				<!-- Login required -->
				<div class="wpss-card wpss-co-login">
					<div class="wpss-empty__icon"><i data-lucide="user" class="wpss-icon wpss-icon--lg" aria-hidden="true"></i></div>
					<h3 class="wpss-heading-3"><?php esc_html_e( 'Sign in to continue', 'wp-sell-services' ); ?></h3>
					<p class="wpss-caption" style="margin-top:var(--wpss-space-2);">
						<?php esc_html_e( 'Please sign in or create an account to complete your purchase.', 'wp-sell-services' ); ?>
					</p>
					<div class="wpss-co-login__actions">
						<a href="<?php echo esc_url( wp_login_url( $this->get_checkout_url( $service->id, array( 'package_id' => $package_id ) ) ) ); ?>" class="wpss-btn wpss-btn--primary">
							<?php esc_html_e( 'Sign in', 'wp-sell-services' ); ?>
						</a>
						<a href="<?php echo esc_url( wpss_registration_url( $this->get_checkout_url( $service->id, array( 'package_id' => $package_id ) ) ) ); ?>" class="wpss-btn wpss-btn--outline">
							<?php esc_html_e( 'Register', 'wp-sell-services' ); ?>
						</a>
					</div>
				</div>

			<?php elseif ( empty( $enabled_gateways ) ) : ?>
				<!-- No gateways -->
				<div class="wpss-notice wpss-notice--error">
					<?php esc_html_e( 'No payment methods available. Please contact support.', 'wp-sell-services' ); ?>
				</div>

			<?php else : ?>
				<?php
				// Multi-cart safeguard: warn if other items remain in cart.
				if ( ! $is_pay_order ) :
					$remaining_cart  = $this->get_cart();
					$remaining_count = 0;
					foreach ( $remaining_cart as $cart_item ) {
						if ( (int) ( $cart_item['service_id'] ?? 0 ) !== $service->id ) {
							++$remaining_count;
						}
					}
					if ( $remaining_count > 0 ) :
						?>
						<div class="wpss-notice wpss-notice--info" role="status">
							<span>
								<?php
								printf(
									esc_html(
										/* translators: 1: number of remaining items, 2: current service title */
										_n(
											'You have %1$d more item in your cart. This checkout is for %2$s only. Your other item will remain in your cart for separate checkout.',
											'You have %1$d more items in your cart. This checkout is for %2$s only. Your other items will remain in your cart for separate checkout.',
											$remaining_count,
											'wp-sell-services'
										)
									),
									absint( $remaining_count ),
									'<strong>' . esc_html( $service->title ) . '</strong>'
								);
								?>
							</span>
						</div>
						<?php
					endif;
				endif;
				?>

				<!-- Notice area -->
				<div id="wpss-checkout-notice" class="wpss-notice wpss-notice--error" style="display:none;" role="alert"></div>

				<form method="post" class="wpss-checkout-form" id="wpss-checkout-form" data-wpss-checkout-notice="wpss-checkout-notice">
					<?php wp_nonce_field( 'wpss_checkout', 'wpss_checkout_nonce' ); ?>
					<input type="hidden" name="service_id" value="<?php echo esc_attr( $service->id ); ?>">
					<?php if ( $is_pay_order ) : ?>
						<input type="hidden" name="pay_order" value="<?php echo esc_attr( $pay_order->id ); ?>">
					<?php else : ?>
						<input type="hidden" name="package_id" value="<?php echo esc_attr( $package_id ); ?>">
						<input type="hidden" name="quantity" value="<?php echo esc_attr( $quantity ); ?>">
						<input type="hidden" name="tax_amount" value="<?php echo esc_attr( (string) wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) $tax_amount, $currency ), $currency ) ); ?>">
						<?php if ( ! empty( $addon_lines ) ) : ?>
							<?php foreach ( CheckoutIntentService::selection_metadata( $addon_lines ) as $sel_key => $sel_value ) : ?>
								<input type="hidden" name="<?php echo esc_attr( $sel_key ); ?>" value="<?php echo esc_attr( $sel_value ); ?>">
							<?php endforeach; ?>
							<input type="hidden" name="addons_total" value="<?php echo esc_attr( (string) wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) $addons_total, $currency ), $currency ) ); ?>">
						<?php endif; ?>
					<?php endif; ?>
					<input type="hidden" name="amount" value="<?php echo esc_attr( $total ); ?>">
					<input type="hidden" name="currency" value="<?php echo esc_attr( $currency ); ?>">

					<!-- Two-column layout -->
					<div class="wpss-layout wpss-layout--sidebar-right">

						<!-- LEFT COLUMN: Service info + payment methods -->
						<div class="wpss-stack wpss-stack--lg">

							<!-- Service info card -->
							<div class="wpss-card">
								<div class="wpss-card__header">
									<h3 class="wpss-card__title">
										<?php echo $is_pay_order ? esc_html__( 'Order details', 'wp-sell-services' ) : esc_html__( 'Service details', 'wp-sell-services' ); ?>
									</h3>
								</div>
								<div class="wpss-card__body">
									<div class="wpss-co-service">
										<?php if ( $service->thumbnail_id ) : ?>
											<img class="wpss-co-service__thumb" src="<?php echo esc_url( $service->get_thumbnail_url( 'medium' ) ); ?>" alt="<?php echo esc_attr( $service->title ); ?>">
										<?php endif; ?>

										<div class="wpss-co-service__details">
											<h4 class="wpss-co-service__title"><?php echo esc_html( $is_sub_order ? ( wpss_get_order_title( $pay_order ) ?: $service->title ) : $service->title ); ?></h4>
											<?php $wpss_project = $is_sub_order ? wpss_get_order( (int) $pay_order->platform_order_id ) : null; ?>
											<?php if ( $wpss_project && \WPSellServices\Services\MilestoneService::ORDER_TYPE === $pay_order->platform ) : ?>
												<?php $wpss_phase_number = array_search( (int) $pay_order->id, array_map( 'intval', array_column( ( new \WPSellServices\Services\MilestoneService() )->get_for_parent( (int) $wpss_project->id ), 'id' ) ), true ); ?>
												<p class="wpss-caption">
													<?php
													/* translators: 1: phase number, 2: project name */
													echo esc_html( sprintf( __( 'Phase %1$d of the project "%2$s"', 'wp-sell-services' ), (int) $wpss_phase_number + 1, wpss_get_order_title( $wpss_project ) ?: $wpss_project->order_number ) );
													?>
												</p>
											<?php endif; ?>

											<?php if ( $vendor_name ) : ?>
												<div class="wpss-co-vendor">
													<?php if ( $vendor_avatar_url ) : ?>
														<img class="wpss-co-vendor__avatar" src="<?php echo esc_url( $vendor_avatar_url ); ?>" alt="<?php echo esc_attr( $vendor_name ); ?>">
													<?php endif; ?>
													<span class="wpss-co-vendor__name"><?php echo esc_html( $vendor_name ); ?></span>
												</div>
											<?php endif; ?>

											<div class="wpss-co-meta">
												<?php if ( $review_count > 0 ) : ?>
													<span class="wpss-co-meta__item">
														<i data-lucide="star" class="wpss-icon wpss-icon--sm wpss-co-stars" aria-hidden="true"></i>
														<strong><?php echo esc_html( number_format_i18n( $review_avg, 1 ) ); // not-money: a star rating ?></strong>
														<span>(<?php echo esc_html( $review_count ); ?>)</span>
													</span>
												<?php endif; ?>

												<?php if ( $is_pay_order ) : ?>
													<span class="wpss-co-meta__item">
														<?php echo esc_html( $pay_order->order_number ); ?>
													</span>
												<?php else : ?>
													<?php if ( $delivery_days > 0 ) : ?>
														<span class="wpss-co-meta__item">
															<i data-lucide="clock" class="wpss-icon wpss-icon--sm" aria-hidden="true"></i>
															<?php
															/* translators: %d: number of days */
															printf( esc_html__( '%d-day delivery', 'wp-sell-services' ), (int) $delivery_days );
															?>
														</span>
													<?php endif; ?>

													<?php if ( $revisions > 0 ) : ?>
														<span class="wpss-co-meta__item">
															<i data-lucide="refresh-cw" class="wpss-icon wpss-icon--sm" aria-hidden="true"></i>
															<?php
															/* translators: %d: number of revisions */
															printf( esc_html( _n( '%d revision', '%d revisions', (int) $revisions, 'wp-sell-services' ) ), (int) $revisions );
															?>
														</span>
													<?php endif; ?>
												<?php endif; ?>
											</div>
										</div>
									</div>
								</div>
							</div>

							<?php
							// Billing details — OUR block, above the payment
							// block, identical on every gateway. Prefilled from
							// the buyer's profile and collapsed to a summary
							// when complete, so a returning customer only has
							// to enter card details.
							//
							// Deliberately not a gateway element: an address
							// rendered by Stripe would not exist for PayPal,
							// Razorpay or Woo buyers, and carries no company or
							// GST field for the invoice.
							//
							// A logged-out buyer is told what is about to happen
							// before the fields, not after. An account appearing
							// without warning is worse than a sign-up step.
							if ( ! is_user_logged_in() && wpss_checkout_creates_accounts() ) :
								?>
								<div class="wpss-notice wpss-notice--info wpss-co-account-note">
									<?php esc_html_e( 'We will create your account from the name and email below, so you can send the vendor your requirements and follow your order. You will get an email to choose a password.', 'wp-sell-services' ); ?>
								</div>
								<?php
							endif;

							wpss_get_template_part( 'partials/billing', 'fields' );
							?>


							<?php
							wpss_get_template(
								'checkout/payment-methods.php',
								array(
									'wpss_gateways' => $enabled_gateways,
									'wpss_amount'   => $total,
									'wpss_currency' => $currency,
									'wpss_order_id' => $is_pay_order ? (int) $pay_order->id : 0,
								)
							);
							?>

						</div><!-- /left column -->

						<!-- RIGHT COLUMN: the whole aside sticks as one column. -->
						<div class="wpss-co-aside">
							<?php
							wpss_get_template(
								'checkout/summary.php',
								array(
									'wpss_title'        => $is_pay_order ? __( 'Order payment', 'wp-sell-services' ) : __( 'Order summary', 'wp-sell-services' ),
									'wpss_lines'        => $summary_lines,
									'wpss_total'        => $total,
									'wpss_currency'     => $currency,
									'wpss_button_label' => $enabled_gateways ? wpss_checkout_button_label( reset( $enabled_gateways ), (float) $total, (string) $currency ) : '',
									'wpss_manual'       => wpss_is_manual_payment_method( (string) array_key_first( $enabled_gateways ) ),
								)
							);
							?>
							<?php
							// Seller stats card.
							$vendor_id_for_stats = $is_pay_order ? $pay_order->vendor_id : ( $service->vendor_id ?? 0 );
							if ( $vendor_id_for_stats ) :
								global $wpdb;
								$orders_table      = $wpdb->prefix . 'wpss_orders';
								$vendor_orders     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$orders_table} WHERE vendor_id = %d AND status = 'completed' AND " . wpss_order_rows_sql(), $vendor_id_for_stats ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
								$vendor_member_obj = get_userdata( $vendor_id_for_stats );
								// The profile row's date, the one the vendor profile and card show.
								$vendor_joined = $vendor_member_obj ? wpss_date_label( ( new \WPSellServices\Services\VendorService() )->get_profile( (int) $vendor_id_for_stats )->created_at ?? $vendor_member_obj->user_registered, '—', 'M Y' ) : '';

								// Latest review OF this vendor, from the one reader: a vendor's review of a buyer is not one.
								$latest_review = ( new \WPSellServices\Database\Repositories\ReviewRepository() )->get_by_vendor( (int) $vendor_id_for_stats, array( 'limit' => 1 ) )[0] ?? null;
								?>
							<div class="wpss-card" style="margin-top: var(--wpss-space-4);">
								<div class="wpss-card__header">
									<h3 class="wpss-card__title"><?php esc_html_e( 'About the vendor', 'wp-sell-services' ); ?></h3>
								</div>
								<div class="wpss-card__body">
									<div class="wpss-co-seller-stats">
										<div class="wpss-co-seller-stat">
											<span class="wpss-co-seller-stat__value"><?php echo esc_html( $vendor_orders ); ?></span>
											<span class="wpss-co-seller-stat__label"><?php esc_html_e( 'Orders completed', 'wp-sell-services' ); ?></span>
										</div>
										<?php if ( $review_count > 0 ) : ?>
										<div class="wpss-co-seller-stat">
											<span class="wpss-co-seller-stat__value">
												<i data-lucide="star" class="wpss-icon wpss-star filled" aria-hidden="true"></i>
												<?php echo esc_html( number_format_i18n( $review_avg, 1 ) ); // not-money: a star rating ?>
											</span>
											<span class="wpss-co-seller-stat__label">
												<?php
												/* translators: %d: number of reviews */
												printf( esc_html( _n( '%d review', '%d reviews', $review_count, 'wp-sell-services' ) ), absint( $review_count ) );
												?>
											</span>
										</div>
										<?php endif; ?>
										<?php if ( $vendor_joined ) : ?>
										<div class="wpss-co-seller-stat">
											<span class="wpss-co-seller-stat__value"><?php echo esc_html( $vendor_joined ); ?></span>
											<span class="wpss-co-seller-stat__label"><?php esc_html_e( 'Member since', 'wp-sell-services' ); ?></span>
										</div>
										<?php endif; ?>
									</div>

									<?php if ( $latest_review ) : ?>
									<div class="wpss-co-testimonial">
										<p class="wpss-co-testimonial__text">&ldquo;<?php echo esc_html( wp_trim_words( (string) $latest_review->review, 30 ) ); ?>&rdquo;</p>
										<span class="wpss-co-testimonial__author">&mdash; <?php echo esc_html( \WPSellServices\Models\Review::from_db( $latest_review )->get_reviewer_name() ); ?></span>
									</div>
									<?php endif; ?>
								</div>
							</div>
							<?php endif; ?>


							<?php
							/*
							 * Reassurance belongs where the decision is made. This block used
							 * to render after the form closed, last on the page - 2063px down a
							 * 2302px checkout, below the payment method - so the only buyers who
							 * ever read what happens after paying were the ones who had already
							 * decided to pay. In the right column under the order summary it is
							 * visible without scrolling, while the payment form keeps the main
							 * column and nothing is pushed further down.
							 * See Basecamp 10289700826.
							 */
							?>
				<!-- What happens next -->
				<div class="wpss-co-steps">
					<div class="wpss-card">
						<div class="wpss-card__header">
							<h3 class="wpss-card__title"><?php esc_html_e( 'What happens next?', 'wp-sell-services' ); ?></h3>
						</div>
						<div class="wpss-card__body">
							<?php if ( $is_sub_order ) : ?>
								<div class="wpss-co-steps__track">
									<div class="wpss-co-step">
										<span class="wpss-co-step__dot">1</span>
										<span class="wpss-co-step__label"><?php esc_html_e( 'Pay', 'wp-sell-services' ); ?></span>
									</div>
									<div class="wpss-co-step">
										<span class="wpss-co-step__dot">2</span>
										<span class="wpss-co-step__label">
											<?php
											switch ( (string) ( $pay_order->platform ?? '' ) ) {
												case \WPSellServices\Services\TippingService::ORDER_TYPE:
													esc_html_e( 'Vendor credited', 'wp-sell-services' );
													break;
												case \WPSellServices\Services\ExtensionOrderService::ORDER_TYPE:
													esc_html_e( 'Work continues on extended scope', 'wp-sell-services' );
													break;
												case \WPSellServices\Services\MilestoneService::ORDER_TYPE:
													esc_html_e( 'Vendor works on this phase', 'wp-sell-services' );
													break;
												default:
													esc_html_e( 'Vendor credited', 'wp-sell-services' );
													break;
											}
											?>
										</span>
									</div>
								</div>
							<?php else : ?>
								<?php
								// A digital product has no brief and no work: it is downloaded on payment.
								$wpss_steps = wpss_service_type_supports( (int) $service->id, 'delivery' )
									? array( __( 'Pay', 'wp-sell-services' ), __( 'Requirements', 'wp-sell-services' ), __( 'Vendor works', 'wp-sell-services' ), __( 'Review', 'wp-sell-services' ), __( 'Complete', 'wp-sell-services' ) )
									: array( __( 'Pay', 'wp-sell-services' ), __( 'Download', 'wp-sell-services' ), __( 'Complete', 'wp-sell-services' ) );
								?>
								<div class="wpss-co-steps__track">
									<?php foreach ( $wpss_steps as $wpss_i => $wpss_label ) : ?>
										<div class="wpss-co-step">
											<span class="wpss-co-step__dot"><?php echo (int) $wpss_i + 1; ?></span>
											<span class="wpss-co-step__label"><?php echo esc_html( $wpss_label ); ?></span>
										</div>
									<?php endforeach; ?>
								</div>
							<?php endif; ?>
						</div>
					</div>
				</div>

						</div><!-- /right column -->

					</div><!-- /layout -->
				</form>

				<?php
				/*
				 * Reassurance badges are the SITE OWNER'S words, edited under
				 * Settings > General > Checkout Reassurance. This is a public page a
				 * buyer reads while paying, so the plugin must not put claims in the
				 * owner's mouth - it previously printed "On-time Delivery / Or your
				 * money back", a refund promise nothing in the code honours, and
				 * "Unlimited revisions" on packages that include two.
				 *
				 * Where the owner has left a row blank we fall back to facts about
				 * the package being bought, so a badge can never contradict the order
				 * beside it.
				 */
				$badges = wpss_get_checkout_badges( array( 'delivery_days' => $delivery_days ) + ( is_array( $selected_package ) ? $selected_package : array() ) );
				?>
				<?php if ( ! empty( $badges ) ) : ?>
				<div class="wpss-co-guarantees-bar">
					<?php foreach ( $badges as $badge ) : ?>
						<div class="wpss-co-guarantee">
							<?php // A filter may still pass text (an emoji) rather than a Lucide name. ?>
							<?php if ( preg_match( '/^[a-z0-9-]+$/', (string) $badge['icon'] ) ) : ?>
								<span aria-hidden="true"><i data-lucide="<?php echo esc_attr( $badge['icon'] ); ?>" class="wpss-icon"></i></span>
							<?php else : ?>
								<span aria-hidden="true"><?php echo esc_html( $badge['icon'] ); ?></span>
							<?php endif; ?>
							<div>
								<strong><?php echo esc_html( $badge['title'] ); ?></strong>
								<span><?php echo esc_html( $badge['note'] ); ?></span>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
				<?php endif; ?>


			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render a checkout form for multiple cart items.
	 *
	 * All items are paid in a single gateway transaction. After payment succeeds each
	 * cart item gets its own independent service order sharing the same transaction_id.
	 *
	 * @param array $cart_items Cart items from user meta.
	 * @return string HTML output.
	 */
	private function render_multi_checkout_form( array $cart_items ): string {
		$currency         = wpss_get_currency();
		$enabled_gateways = wpss_get_checkout_gateways( $currency );

		// Build enriched item list with service/package data and calculate totals.
		$enriched_items = array();
		$grand_total    = 0.0;

		// Tax comes from the priced lines (the amount charged), never re-read from the option:
		// a wpss_checkout_tax_rate filter changes the rate per line.
		$priced_lines = array();

		foreach ( $cart_items as $key => $item ) {
			$service_id = (int) ( $item['service_id'] ?? 0 );
			$package_id = (int) ( $item['package_id'] ?? 0 );
			$quantity   = max( 1, (int) ( $item['quantity'] ?? 1 ) );

			$service = wpss_get_service( $service_id );
			if ( ! $service ) {
				continue;
			}

			// The same pricer resolve_cart() charges through, so the page and the charge agree.
			$line = CheckoutIntentService::price_service_line( $service_id, $package_id, $quantity, $item['addons'] ?? array() );
			if ( is_wp_error( $line ) ) {
				continue;
			}

			$quantity         = (int) $line['quantity'];
			$selected_package = $line['package'];
			$unit_price       = (float) ( $selected_package['price'] ?? 0 );
			$line_price       = (float) $line['subtotal'];
			$addon_lines      = $line['addons'];
			$addons_total     = (float) $line['addons_total'];
			$line_total       = (float) $line['total'];
			$priced_lines[]   = $line;

			$vendor        = get_userdata( $service->vendor_id );
			$vendor_name   = $vendor ? $vendor->display_name : '';
			$vendor_avatar = get_avatar_url( $service->vendor_id, array( 'size' => 40 ) );

			$enriched_items[ $key ] = array(
				'cart_key'      => $key,
				'service_id'    => $service_id,
				'package_id'    => $package_id,
				'quantity'      => $quantity,
				'service'       => $service,
				'package'       => $selected_package,
				'unit_price'    => $unit_price,
				'line_price'    => $line_price,
				'addons'        => $addon_lines,
				'addons_total'  => $addons_total,
				// Before tax, as the cart page shows it: tax is its own
				// summary line, so a tax-inclusive line counted it twice
				// on screen (the total was always right).
				'line_subtotal' => $line_price + $addons_total,
				'line_total'    => $line_total,
				'vendor_name'   => $vendor_name,
				'vendor_avatar' => $vendor_avatar,
			);

			$grand_total += $line_total;
		}

		if ( empty( $enriched_items ) ) {
			return '<p class="wpss-alert wpss-alert-error">' . esc_html__( 'Your cart contains no valid services.', 'wp-sell-services' ) . '</p>';
		}

		// Summary lines for templates/checkout/summary.php: one per cart item.
		$summary_lines = array();
		foreach ( $enriched_items as $ei ) {
			$summary_lines[] = array(
				'label'  => wp_trim_words( $ei['service']->title, 6 ),
				'amount' => $ei['line_subtotal'],
			);
		}
		$tax_summary = self::tax_summary( $priced_lines );
		$tax_amount  = $tax_summary['tax'];
		if ( $tax_summary['line'] ) {
			$summary_lines[] = $tax_summary['line'];
		}

		$this->enqueue_checkout_script();

		wpss_register_design_system();
		wpss_enqueue_style( 'wpss-checkout', 'assets/css/checkout.css' );

		ob_start();
		?>

		<div class="wpss-checkout-page">
			<!-- Header bar -->
			<div class="wpss-co-header">
				<a href="<?php echo esc_url( wpss_get_page_url( 'dashboard' ) ); ?>" class="wpss-co-header__back">
					<span aria-hidden="true">&larr;</span>
					<?php esc_html_e( 'Back to cart', 'wp-sell-services' ); ?>
				</a>
				<span class="wpss-co-header__secure">
					<i data-lucide="lock" class="wpss-icon wpss-icon--sm" aria-hidden="true"></i>
					<?php esc_html_e( 'Secure checkout', 'wp-sell-services' ); ?>
				</span>
			</div>

			<?php
			/*
			 * Deliberately NOT gated on wpss_checkout_creates_accounts().
			 *
			 * This is the multi-item cart checkout, and a logged-out visitor cannot
			 * have a cart: `_wpss_cart` is user meta and add-to-cart requires login.
			 * So there is nothing here for them to buy, and offering the
			 * account-at-checkout form would be a route to an empty purchase. The
			 * single-service checkout is the one a logged-out buyer can reach, and
			 * that is where the flow lives.
			 */
			?>
			<?php if ( ! is_user_logged_in() ) : ?>
				<div class="wpss-card wpss-co-login" style="text-align:center;padding:var(--wpss-space-10) var(--wpss-space-6);">
					<div class="wpss-empty__icon"><i data-lucide="user" class="wpss-icon wpss-icon--lg" aria-hidden="true"></i></div>
					<h3 class="wpss-heading-3"><?php esc_html_e( 'Sign in to continue', 'wp-sell-services' ); ?></h3>
					<p class="wpss-caption" style="margin-top:var(--wpss-space-2);">
						<?php esc_html_e( 'Please sign in or create an account to complete your purchase.', 'wp-sell-services' ); ?>
					</p>
					<div style="display:flex;gap:var(--wpss-space-3);justify-content:center;margin-top:var(--wpss-space-5);">
						<a href="<?php echo esc_url( wp_login_url( wpss_get_page_url( 'checkout' ) ) ); ?>" class="wpss-btn wpss-btn--primary">
							<?php esc_html_e( 'Sign in', 'wp-sell-services' ); ?>
						</a>
						<a href="<?php echo esc_url( wpss_registration_url( (string) wpss_get_page_url( 'checkout' ) ) ); ?>" class="wpss-btn wpss-btn--outline">
							<?php esc_html_e( 'Register', 'wp-sell-services' ); ?>
						</a>
					</div>
				</div>

			<?php elseif ( empty( $enabled_gateways ) ) : ?>
				<div class="wpss-notice wpss-notice--error">
					<?php esc_html_e( 'No payment methods available. Please contact support.', 'wp-sell-services' ); ?>
				</div>

			<?php else : ?>
				<!-- Notice area -->
				<div id="wpss-multi-checkout-notice" class="wpss-notice wpss-notice--error" style="display:none;" role="alert"></div>

				<form method="post" class="wpss-checkout-form" id="wpss-multi-checkout-form" data-wpss-checkout-notice="wpss-multi-checkout-notice">
					<?php wp_nonce_field( 'wpss_checkout', 'wpss_checkout_nonce' ); ?>
					<input type="hidden" name="is_multi_checkout" value="1">
					<input type="hidden" name="amount" value="<?php echo esc_attr( (string) wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) $grand_total, $currency ), $currency ) ); ?>">
					<input type="hidden" name="currency" value="<?php echo esc_attr( $currency ); ?>">

					<?php foreach ( $enriched_items as $key => $ei ) : ?>
						<input type="hidden" name="cart_items[<?php echo esc_attr( $key ); ?>][service_id]" value="<?php echo esc_attr( (string) $ei['service_id'] ); ?>">
						<input type="hidden" name="cart_items[<?php echo esc_attr( $key ); ?>][package_id]" value="<?php echo esc_attr( (string) $ei['package_id'] ); ?>">
						<input type="hidden" name="cart_items[<?php echo esc_attr( $key ); ?>][quantity]" value="<?php echo esc_attr( (string) $ei['quantity'] ); ?>">
					<?php endforeach; ?>

					<!-- Two-column layout -->
					<div class="wpss-layout wpss-layout--sidebar-right">

						<!-- LEFT COLUMN: Items + payment methods -->
						<div class="wpss-stack wpss-stack--lg">

							<!-- Cart items card -->
							<div class="wpss-card">
								<div class="wpss-card__header">
									<h3 class="wpss-card__title">
										<?php
										printf(
											/* translators: %d: number of items */
											esc_html( _n( 'Your order (%d service)', 'Your order (%d services)', count( $enriched_items ), 'wp-sell-services' ) ),
											absint( count( $enriched_items ) )
										);
										?>
									</h3>
								</div>
								<div class="wpss-card__body">
									<?php foreach ( $enriched_items as $ei ) : ?>
										<div class="wpss-co-multi-item">
											<?php if ( $ei['service']->thumbnail_id ) : ?>
												<img class="wpss-co-multi-item__thumb"
													src="<?php echo esc_url( $ei['service']->get_thumbnail_url( 'thumbnail' ) ); ?>"
													alt="<?php echo esc_attr( $ei['service']->title ); ?>">
											<?php else : ?>
												<div class="wpss-co-multi-item__placeholder"><i data-lucide="package" class="wpss-icon" aria-hidden="true"></i></div>
											<?php endif; ?>

											<div class="wpss-co-multi-item__details">
												<h4 class="wpss-co-multi-item__title"><?php echo esc_html( $ei['service']->title ); ?></h4>
												<?php if ( $ei['vendor_name'] ) : ?>
													<div class="wpss-co-multi-item__vendor">
														<?php if ( $ei['vendor_avatar'] ) : ?>
															<img src="<?php echo esc_url( $ei['vendor_avatar'] ); ?>" alt="<?php echo esc_attr( $ei['vendor_name'] ); ?>">
														<?php endif; ?>
														<span><?php echo esc_html( $ei['vendor_name'] ); ?></span>
													</div>
												<?php endif; ?>
												<div class="wpss-co-multi-item__package">
													<?php echo esc_html( $ei['package']['name'] ?? '' ); ?>
													<?php if ( $ei['quantity'] > 1 ) : ?>
														<span>&times; <?php echo esc_html( $ei['quantity'] ); ?></span>
													<?php endif; ?>
													<?php if ( ! empty( $ei['addons'] ) ) : ?>
														<span> +
														<?php
														/* translators: %s: number of add-ons */
														echo esc_html( sprintf( _n( '%s add-on', '%s add-ons', count( $ei['addons'] ), 'wp-sell-services' ), number_format_i18n( count( $ei['addons'] ) ) ) );
														?>
														</span>
													<?php endif; ?>
												</div>
											</div>

											<div class="wpss-co-multi-item__price">
												<?php echo esc_html( wpss_format_price( $ei['line_subtotal'], $currency ) ); ?>
											</div>
										</div>
									<?php endforeach; ?>
								</div>
							</div>

							<?php
							// Billing details — OUR block, above the payment
							// block, identical on every gateway. Prefilled from
							// the buyer's profile and collapsed to a summary
							// when complete, so a returning customer only has
							// to enter card details.
							//
							// Deliberately not a gateway element: an address
							// rendered by Stripe would not exist for PayPal,
							// Razorpay or Woo buyers, and carries no company or
							// GST field for the invoice.
							wpss_get_template_part( 'partials/billing', 'fields' );
							?>


							<?php
							wpss_get_template(
								'checkout/payment-methods.php',
								array(
									'wpss_gateways' => $enabled_gateways,
									'wpss_amount'   => $grand_total,
									'wpss_currency' => $currency,
									'wpss_order_id' => 0,
								)
							);
							?>

						</div><!-- /left column -->

						<!-- RIGHT COLUMN: Order summary -->
						<div class="wpss-co-aside">
							<?php
							wpss_get_template(
								'checkout/summary.php',
								array(
									'wpss_lines'        => $summary_lines,
									'wpss_total'        => $grand_total,
									'wpss_currency'     => $currency,
									'wpss_button_label' => $enabled_gateways ? wpss_checkout_button_label( reset( $enabled_gateways ), (float) $grand_total, (string) $currency ) : '',
									'wpss_manual'       => wpss_is_manual_payment_method( (string) array_key_first( $enabled_gateways ) ),
								)
							);
							?>
						</div><!-- /right column -->

					</div><!-- /layout -->
				</form>

			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * The tax line and total of priced lines, for the checkout summary and the live quote (POST /payment/quote),
	 * so the page and its refresh print the same thing.
	 *
	 * @since 2.1.0
	 *
	 * @param array<int, array<string, mixed>> $lines Lines from CheckoutIntentService::price_service_line().
	 * @return array{tax: float, total: float, line: array<string, mixed>|null}
	 */
	public static function tax_summary( array $lines ): array {
		$tax   = 0.0;
		$total = 0.0;
		$saved = 0.0;
		$rates = array();
		$label = '';
		$incl  = false;
		$why   = '';
		foreach ( $lines as $line ) {
			$tax   += (float) $line['tax'];
			$total += (float) $line['total'];
			$saved += (float) ( $line['not_charged'] ?? 0 );
			if ( (float) $line['tax'] > 0 ) {
				$rates[] = (float) $line['tax_rate'];
				$incl    = ! empty( $line['tax_included'] );
				$label   = (string) $line['tax_label'];
			}
			// One buyer, one decision: every line carries the same exemption and VAT check.
			$why = '' !== $why ? $why : wpss_tax_exemption_note( (string) ( $line['tax_exemption'] ?? '' ), (string) ( $line['tax_number'] ?? '' ), (string) ( $line['vat_status'] ?? '' ) );
		}

		// One rate shows as "(20%)"; lines taxed at different rates show the label alone.
		$row = $tax > 0 ? self::tax_summary_line( $label, 1 === count( array_unique( $rates ) ) ? $rates[0] : null, $tax, $incl ) : null;
		if ( ! $row && $saved > 0 ) {
			$row = self::tax_summary_line( __( 'Tax not charged', 'wp-sell-services' ), null, 0.0 - $saved );
		}
		if ( '' !== $why ) {
			// Exempt or reverse-charged: a zero tax line that says why. A VAT number that is not valid: why it is taxed.
			$row         = $row ?? array(
				'label'  => __( 'Tax', 'wp-sell-services' ),
				'amount' => 0.0,
				'type'   => 'tax',
			);
			$row['note'] = $why;
		}

		return array(
			'tax'   => $tax,
			'total' => $total,
			'line'  => $row,
		);
	}

	/**
	 * Build the tax line for templates/checkout/summary.php.
	 *
	 * Prices that already include tax show it as "(18%, included)", as the cart
	 * does: listed as a plain line it read as an extra charge, and the lines no
	 * longer added up to the total (Basecamp 10346279564).
	 *
	 * @param string     $label    Tax label.
	 * @param float|null $rate  Tax rate in percent; null when the lines carry different rates.
	 * @param float      $amount   Tax amount.
	 * @param bool       $included Whether the prices above already include it.
	 * @return array
	 */
	public static function tax_summary_line( string $label, ?float $rate, float $amount, bool $included = false ): array {
		return array(
			'label'  => wpss_tax_line_label( $label, $rate, $included ),
			'amount' => $amount,
			'type'   => 'tax',
		);
	}

	/**
	 * Enqueue the one checkout script shared by both checkout forms.
	 *
	 * Called from each renderer rather than on wp_enqueue_scripts, so it only
	 * loads where a checkout actually renders; enqueued mid-content it prints
	 * in the footer, after the form markup it binds to.
	 *
	 * @return void
	 */
	private function enqueue_checkout_script(): void {
		\WPSellServices\Assets\ScriptRegistry::enqueue( 'wpss-checkout', 'assets/js/checkout.js' );

		wp_localize_script(
			'wpss-checkout',
			'wpssCheckout',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				// Server decides, never the client: true only when the visitor
				// is logged out AND the owner enabled account-at-checkout.
				'needsAccount' => ! is_user_logged_in() && wpss_checkout_creates_accounts(),
				// The tax follows the billing address: POST /payments/quote re-prices on a country or state change.
				'quoteUrl'     => rest_url( 'wpss/v1/payments/quote' ),
				'restNonce'    => wp_create_nonce( 'wp_rest' ),
				'i18n'         => array(
					'selectMethod'  => __( 'Please select a payment method.', 'wp-sell-services' ),
					'processing'    => __( 'Processing...', 'wp-sell-services' ),
					'paymentFailed' => __( 'Payment failed. Please try again.', 'wp-sell-services' ),
					'genericError'  => __( 'An error occurred. Please try again.', 'wp-sell-services' ),
					'selectState'   => __( 'Select one', 'wp-sell-services' ),
					'logIn'         => __( 'Sign in', 'wp-sell-services' ),
					'accountFailed' => __( 'We could not create your account. Please check your details.', 'wp-sell-services' ),
				),
			)
		);
	}

	/**
	 * Get cart data from user meta.
	 *
	 * @return array
	 */
	private function get_cart(): array {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return array();
		}

		/*
		 * The ONE cart reader, not a second copy of it.
		 *
		 * This read the meta row directly, so every availability rule added to
		 * wpss_get_user_cart() reached the cart screen and stopped there. A
		 * cart holding one live service and one the seller had paused rendered
		 * BOTH at checkout, priced, under a live Pay button - the cart page
		 * said one of them could not be bought and the very next screen
		 * charged for it. Same shape as the two cart bugs already fixed this
		 * cycle: the flow implemented twice, and the second copy never got the
		 * fix.
		 *
		 * wpss_get_user_cart() without keep_paused returns only what can
		 * actually be sold, which is the right answer for every caller here -
		 * the checkout form, the totals, the remaining-items notice, and order
		 * creation downstream. The buyer is not left wondering where the line
		 * went: render_checkout_shortcode() refuses to show a Pay button at
		 * all while an unsellable line is still in the cart, and says so.
		 */
		return wpss_get_user_cart( $user_id );
	}

	/**
	 * Lines in the cart that cannot be sold, with the reason for each.
	 *
	 * Read from the RAW meta rather than get_cart(), which by design no longer
	 * returns them - the point here is to notice that they exist.
	 *
	 * @return array<int, array{title: string, reason: string}> Keyed by service id.
	 */
	private function unsellable_cart_lines(): array {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return array();
		}

		$raw   = get_user_meta( $user_id, self::CART_META_KEY, true );
		$stuck = array();

		foreach ( ( is_array( $raw ) ? $raw : array() ) as $item ) {
			$service_id = (int) ( $item['service_id'] ?? 0 );
			$reason     = wpss_service_unavailable_reason( $service_id );

			if ( '' !== $reason ) {
				$stuck[ $service_id ] = array(
					'title'  => (string) get_the_title( $service_id ),
					'reason' => $reason,
				);
			}
		}

		return $stuck;
	}

	/**
	 * Refuse checkout while the cart holds something that cannot be sold.
	 *
	 * Returns '' when checkout may proceed, or the notice to render instead of
	 * the form. A buyer who is told on the cart screen that a line is no longer
	 * available must not then be shown a Pay button that charges for it.
	 *
	 * @param int $url_service_id Service id taken from the URL, if any.
	 * @return string
	 */
	private function blocked_checkout_notice( int $url_service_id = 0 ): string {
		$stuck = $this->unsellable_cart_lines();

		// A direct link to a paused or deleted service skips the cart entirely.
		if ( $url_service_id > 0 && ! isset( $stuck[ $url_service_id ] ) ) {
			$reason = wpss_service_unavailable_reason( $url_service_id );

			if ( '' !== $reason ) {
				$stuck[ $url_service_id ] = array(
					'title'  => (string) get_the_title( $url_service_id ),
					'reason' => $reason,
				);
			}
		}

		if ( ! $stuck ) {
			return '';
		}

		ob_start();
		?>
		<div class="wpss-checkout-blocked wpss-notice wpss-notice--warning">
			<p>
				<?php esc_html_e( 'Checkout is on hold because something in your cart is no longer for sale.', 'wp-sell-services' ); ?>
			</p>
			<ul class="wpss-checkout-blocked__list">
				<?php foreach ( $stuck as $line ) : ?>
					<li>
						<?php
						$title = '' !== $line['title'] ? $line['title'] : __( 'A service that has since been removed', 'wp-sell-services' );
						printf(
							/* translators: 1: service name, 2: the reason it cannot be bought. */
							esc_html__( '%1$s - %2$s', 'wp-sell-services' ),
							esc_html( $title ),
							esc_html( $line['reason'] )
						);
						?>
					</li>
				<?php endforeach; ?>
			</ul>
			<p>
				<a class="wpss-btn wpss-btn--primary" href="<?php echo esc_url( wpss_get_cart_url() ); ?>">
					<?php esc_html_e( 'Go to your cart to remove it', 'wp-sell-services' ); ?>
				</a>
			</p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Clear entire cart from user meta.
	 *
	 * @return void
	 */
	private function clear_cart(): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}

		delete_user_meta( $user_id, self::CART_META_KEY );
	}

	/**
	 * Remove a specific service from the cart, keeping other items.
	 *
	 * If the cart becomes empty after removal, deletes the meta entirely.
	 * Falls back to clearing the entire cart if the service is not found.
	 *
	 * @param int $service_id Service ID to remove.
	 * @return void
	 */
	private function remove_from_cart( int $service_id ): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}

		$cart    = $this->get_cart();
		$updated = array();

		foreach ( $cart as $key => $item ) {
			if ( (int) ( $item['service_id'] ?? 0 ) !== $service_id ) {
				$updated[ $key ] = $item;
			}
		}

		if ( empty( $updated ) ) {
			delete_user_meta( $user_id, self::CART_META_KEY );
		} else {
			update_user_meta( $user_id, self::CART_META_KEY, $updated );
		}
	}
}
