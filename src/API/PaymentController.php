<?php
/**
 * Payment REST Controller
 *
 * Provides REST endpoints for payment operations needed by mobile apps.
 * Mirrors the existing AJAX payment flows from StripeGateway and PayPalGateway
 * as proper REST endpoints.
 *
 * @package WPSellServices\API
 * @since   1.1.0
 */

declare(strict_types=1);


namespace WPSellServices\API;

defined( 'ABSPATH' ) || exit;

use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * REST controller for payments.
 *
 * @since 1.1.0
 */
class PaymentController extends RestController {

	/**
	 * Resource type.
	 *
	 * @var string
	 */
	protected $rest_base = 'payments';

	/**
	 * Register routes.
	 *
	 * The start legs (methods, create-intent) exist only when this site pays
	 * through our gateways; if WooCommerce, EDD or FluentCart takes payment,
	 * they are not registered. Confirm finishes a payment the buyer already
	 * made, so it is registered on every route: switching the route mid-payment
	 * must not strand a charge (1.9.4).
	 *
	 * The buyer's pay URL on those rails comes back with the order itself, from
	 * wpss_get_pay_order_url().
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// POST /payments/quote - The checkout total for the billing address being typed (tax follows it).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/quote',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'quote' ),
					// Guests check out too (the account is made at Pay); a quote reads public prices and saves nothing.
					'permission_callback' => '__return_true',
					'args'                => array(
						'billing_country' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'billing_state'   => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// POST /payments/confirm - Confirm payment and create/update order.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/confirm',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'confirm_payment' ),
					'permission_callback' => array( $this, 'check_permissions' ),
					'args'                => array(
						'gateway'           => array(
							'description' => __( 'Payment gateway ID.', 'wp-sell-services' ),
							'type'        => 'string',
							'required'    => true,
						),
						'payment_id'        => array(
							'description' => __( 'Gateway payment/order ID.', 'wp-sell-services' ),
							'type'        => 'string',
							'required'    => true,
						),
						'service_id'        => array(
							'description' => __( 'Service ID. Same as product_id for the service type.', 'wp-sell-services' ),
							'type'        => 'integer',
							'default'     => 0,
						),
						'product_id'        => array(
							'description' => __( 'ID of the product being bought.', 'wp-sell-services' ),
							'type'        => 'integer',
							'default'     => 0,
						),
						'product_type'      => array(
							'description' => __( 'Product type; "service" is the only type registered.', 'wp-sell-services' ),
							'type'        => 'string',
							'default'     => 'service',
						),
						'package_id'        => array(
							'description' => __( 'Package index.', 'wp-sell-services' ),
							'type'        => 'integer',
							'default'     => 0,
						),
						'pay_order'         => array(
							'description' => __( 'Existing order ID to pay for.', 'wp-sell-services' ),
							'type'        => 'integer',
							'default'     => 0,
						),
						'provider_order_id' => array(
							'description' => __( "The provider's own order id, for gateways that verify against it (Razorpay).", 'wp-sell-services' ),
							'type'        => 'string',
							'default'     => '',
						),
						'signature'         => array(
							'description' => __( 'Payment signature, for gateways that sign the result (Razorpay).', 'wp-sell-services' ),
							'type'        => 'string',
							'default'     => '',
						),
					),
				),
			)
		);

		// Starting a new payment is for the route that takes payment; the legs above finish one
		// already made and stay on every route (Basecamp 10550988413).
		if ( ! wpss_uses_standalone_payments() ) {
			return;
		}

		// GET /payments/methods - Available payment gateways.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/methods',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_methods' ),
					'permission_callback' => array( $this, 'check_permissions' ),
				),
			)
		);

		// GET|POST /payments/settings - The owner's Payment methods table: order and on/off.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn() => new WP_REST_Response( array( 'methods' => wpss_payment_method_rows() ) ),
					'permission_callback' => array( $this, 'check_admin_permissions' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => array( $this, 'check_admin_permissions' ),
					'args'                => array(
						'order'   => array(
							'description' => __( 'Payment method ids in the order buyers see them; the first is the default.', 'wp-sell-services' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
						),
						'enabled' => array(
							'description' => __( 'Payment method id => on (true) or off (false).', 'wp-sell-services' ),
							'type'        => 'object',
						),
					),
				),
			)
		);

		// POST /payments/create-intent - Create payment intent (Stripe) or order (PayPal).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/create-intent',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_intent' ),
					'permission_callback' => array( $this, 'check_permissions' ),
					'args'                => array(
						'service_id'   => array(
							'description' => __( 'Service ID. Same as product_id for the service type.', 'wp-sell-services' ),
							'type'        => 'integer',
							'default'     => 0,
						),
						'product_id'   => array(
							'description' => __( 'ID of the product being bought.', 'wp-sell-services' ),
							'type'        => 'integer',
							'default'     => 0,
						),
						'product_type' => array(
							'description' => __( 'Product type; "service" is the only type registered.', 'wp-sell-services' ),
							'type'        => 'string',
							'default'     => 'service',
						),
						'package_id'   => array(
							'description' => __( 'Package: stable id or legacy index.', 'wp-sell-services' ),
							'type'        => 'integer',
							'default'     => 0,
						),
						'quantity'     => array(
							'description' => __( 'How many of the package.', 'wp-sell-services' ),
							'type'        => 'integer',
							'default'     => 1,
							'minimum'     => 1,
						),
						'addons'       => array(
							'description' => __( 'Add-on selection: ids, or {id, quantity, option, text} objects. Prices are never read.', 'wp-sell-services' ),
							'type'        => array( 'array', 'string' ),
							'default'     => array(),
						),
						'gateway'      => array(
							'description' => __( 'Payment gateway ID.', 'wp-sell-services' ),
							'type'        => 'string',
							'required'    => true,
						),
						'pay_order'    => array(
							'description' => __( 'Existing order ID to pay for (from proposal).', 'wp-sell-services' ),
							'type'        => 'integer',
							'default'     => 0,
						),
					),
				),
			)
		);
	}

	/**
	 * POST /payments/quote: the checkout total for the address the buyer is typing.
	 *
	 * Checkout calls it when the billing country or state changes, so the tax line and the total follow the
	 * address before Pay (Wbcom Tax Standard section 4). Prices through the same line pricer the charge uses,
	 * for the posted address, and saves nothing. An existing order (pay_order) kept the tax it was agreed at,
	 * so it is not re-quoted.
	 *
	 * @since 2.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function quote( WP_REST_Request $request ) {
		$country = strtoupper( (string) $request->get_param( 'billing_country' ) );
		if ( '' !== $country && ! isset( wpss_get_countries()[ $country ] ) ) {
			return new WP_Error( 'wpss_invalid_country', __( 'Choose a country from the list.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}
		$address = array(
			'billing_country' => $country,
			'billing_state'   => strtoupper( (string) $request->get_param( 'billing_state' ) ),
		);
		// The tax number decides an EU reverse charge, so the typed one is priced when the form has the field.
		foreach ( array( 'billing_postcode', 'billing_company', 'billing_gst' ) as $key ) {
			$typed           = $request->get_param( $key );
			$address[ $key ] = null !== $typed ? sanitize_text_field( (string) $typed ) : ( get_current_user_id() ? (string) get_user_meta( get_current_user_id(), $key, true ) : '' );
		}

		// The route is public and a new VAT number costs a call to VIES (up to 10 s), so those are limited per
		// user or IP. Refused, not priced as unverified: an unverified number would be reverse-charged.
		if ( '' !== $address['billing_gst'] && wpss_vat_number_needs_lookup( $address['billing_gst'], $country ) && \WPSellServices\Core\RateLimiter::check_and_track( 'vat_check', get_current_user_id() ?: null ) ) {
			return new WP_Error( 'wpss_rate_limited', __( 'Too many VAT number checks. Please wait a few minutes and try again.', 'wp-sell-services' ), array( 'status' => 429 ) );
		}

		$params = \WPSellServices\Checkout\CheckoutIntentService::request_from_post( wp_slash( $request->get_params() ) );
		$lines  = array();
		wpss_tax_quote_address( $address );
		try {
			if ( $params['is_multi_checkout'] ) {
				foreach ( wpss_get_user_cart( get_current_user_id() ) as $item ) {
					$line = \WPSellServices\Checkout\CheckoutIntentService::price_service_line( (int) ( $item['service_id'] ?? 0 ), (int) ( $item['package_id'] ?? 0 ), max( 1, (int) ( $item['quantity'] ?? 1 ) ), $item['addons'] ?? array() );
					if ( ! is_wp_error( $line ) ) {
						$lines[] = $line;
					}
				}
			} else {
				$line = \WPSellServices\Checkout\CheckoutIntentService::price_service_line( $params['service_id'], $params['package_id'], $params['quantity'], \WPSellServices\Checkout\CheckoutIntentService::request_selection( $params ) );
				if ( is_wp_error( $line ) ) {
					return $line;
				}
				$lines[] = $line;
			}
		} finally {
			wpss_tax_quote_address( false );
		}

		if ( ! $lines ) {
			return new WP_Error( 'wpss_empty_cart', __( 'Your cart is empty.', 'wp-sell-services' ), array( 'status' => 404 ) );
		}

		$currency = wpss_get_currency();
		$summary  = \WPSellServices\Integrations\Standalone\StandaloneCheckoutProvider::tax_summary( $lines );
		$labels   = array();
		foreach ( wpss_get_checkout_gateways( $currency ) as $id => $gateway ) {
			$labels[ $id ] = wpss_checkout_button_label( $gateway, $summary['total'], $currency );
		}

		return new WP_REST_Response(
			array(
				'total'           => $summary['total'],
				'total_formatted' => wp_strip_all_tags( wpss_format_price( $summary['total'], $currency ) ),
				'tax'             => $summary['tax'],
				'tax_line'        => $summary['line'] ? array(
					'label'  => (string) $summary['line']['label'],
					'note'   => (string) ( $summary['line']['note'] ?? '' ),
					'amount' => wp_strip_all_tags( wpss_format_price( (float) $summary['line']['amount'], $currency ) ),
				) : null,
				'button_labels'   => $labels,
				// The state list for the country, so the form offers a choice where states are known.
				'states'          => (object) wpss_get_country_states( $country ),
				// A tax rule names a state for this country, so the state decides the tax and is required.
				'state_required'  => in_array( $country, wpss_tax_state_rule_countries(), true ),
			)
		);
	}

	/**
	 * Get available payment methods.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_methods( WP_REST_Request $request ): WP_REST_Response {
		$currency = wpss_get_currency();
		$methods  = array();

		// The same list the checkout form offers, in the same order.
		foreach ( wpss_get_checkout_gateways( $currency ) as $gateway ) {
			$methods[] = array(
				'id'                => $gateway->get_id(),
				'name'              => $gateway->get_name(),
				'description'       => $gateway->get_description(),
				'supports_currency' => $gateway->supports_currency( $currency ),
			);
		}

		return new WP_REST_Response(
			array(
				'methods'  => $methods,
				'currency' => $currency,
			)
		);
	}

	/**
	 * Save the Payment methods order and on/off switches.
	 *
	 * Answers with the saved order and switches only. Gateways read their settings once per
	 * request, so the status column is fetched fresh with GET.
	 *
	 * @since 2.0.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function save_settings( WP_REST_Request $request ) {
		$enabled = array_map( 'rest_sanitize_boolean', (array) $request->get_param( 'enabled' ) );
		$saved   = wpss_save_payment_methods( (array) $request->get_param( 'order' ), $enabled );

		return is_wp_error( $saved ) ? $saved : new WP_REST_Response( array( 'saved' => true ) );
	}

	/**
	 * Create payment intent or order for a gateway.
	 *
	 * For Stripe: creates a PaymentIntent, returns client_secret.
	 * For PayPal: creates a PayPal order, returns approval_url.
	 * For Offline/Test: creates the service order directly.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_intent( WP_REST_Request $request ) {
		$service_id = $this->product_id( $request );
		if ( is_wp_error( $service_id ) ) {
			return $service_id;
		}
		$package_id = (int) $request->get_param( 'package_id' );
		$gateway_id = sanitize_text_field( $request->get_param( 'gateway' ) );
		$pay_order  = (int) $request->get_param( 'pay_order' );

		// Priced once, on the server, by the checkout's own resolver: package
		// (stable id or index), quantity, add-ons and tax, or the stored order
		// total. This route priced new purchases from the raw package price -
		// no tax, no add-ons - and 404'd on a stable package id (Basecamp
		// 10336467402), so the app was charged differently from the web.
		$checkout_request = array(
			'pay_order'  => $pay_order,
			'service_id' => $service_id,
			'package_id' => $package_id,
			'quantity'   => max( 1, (int) $request->get_param( 'quantity' ) ),
			'addons'     => $request->get_param( 'addons' ),
		);

		if ( ! $pay_order ) {
			$service = get_post( $service_id );
			if ( ! $service || 'wpss_service' !== $service->post_type || 'publish' !== $service->post_status ) {
				return new WP_Error( 'invalid_service', __( 'Service not found or not available.', 'wp-sell-services' ), array( 'status' => 404 ) );
			}
		}

		// resolve() also refuses a self-purchase and applies the order limits.
		$intent = ( new \WPSellServices\Checkout\CheckoutIntentService() )->resolve( $checkout_request );

		if ( is_wp_error( $intent ) ) {
			$intent->add_data( array( 'status' => 400 ) );
			return $intent;
		}

		// Find the gateway.
		$gateway = $this->get_gateway( $gateway_id );

		if ( ! $gateway ) {
			return new WP_Error( 'invalid_gateway', __( 'Payment gateway not found or not enabled.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		return $gateway->rest_create_intent( $intent, $checkout_request );
	}

	/**
	 * Confirm payment and create/update the service order.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function confirm_payment( WP_REST_Request $request ) {
		$gateway_id = sanitize_text_field( $request->get_param( 'gateway' ) );
		$payment_id = sanitize_text_field( $request->get_param( 'payment_id' ) );
		// Not required: every gateway settles from the metadata it stored when the payment
		// started, and Razorpay's old /verify never sent a product (QA bounce of 10551488326).
		$service_id = $this->product_id( $request, false );
		if ( is_wp_error( $service_id ) ) {
			return $service_id;
		}
		$package_id = (int) $request->get_param( 'package_id' );
		$pay_order  = (int) $request->get_param( 'pay_order' );

		// The buyer already paid: a gateway switched off since then still finishes it, if it asks the provider.
		$gateway = $this->get_gateway( $gateway_id, false );

		if ( ! $gateway ) {
			return new WP_Error( 'invalid_gateway', __( 'Payment gateway not found or not enabled.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		// One rule for every gateway, the web checkout's: only the order's buyer pays it.
		// Stripe used to let an admin through and PayPal did not (Basecamp 10551488326).
		if ( $pay_order ) {
			$order = wpss_get_order( $pay_order );

			if ( ! $order ) {
				return new WP_Error( 'rest_order_not_found', __( 'Order not found.', 'wp-sell-services' ), array( 'status' => 404 ) );
			}

			if ( get_current_user_id() !== (int) $order->customer_id ) {
				return new WP_Error( 'wpss_not_owner', __( 'You can only pay for your own order.', 'wp-sell-services' ), array( 'status' => 403 ) );
			}
		}

		return $gateway->rest_confirm_payment(
			array(
				'payment_id'        => $payment_id,
				'service_id'        => $service_id,
				'package_id'        => $package_id,
				'pay_order'         => $pay_order,
				'provider_order_id' => sanitize_text_field( (string) $request->get_param( 'provider_order_id' ) ),
				'signature'         => sanitize_text_field( (string) $request->get_param( 'signature' ) ),
			)
		);
	}

	/**
	 * The id of the product being bought, from product_id or its service alias.
	 *
	 * "service" is the only registered product type, so another type is refused
	 * here rather than priced as a service.
	 *
	 * @param WP_REST_Request $request  Request object.
	 * @param bool            $required Refuse a request naming no product and no pay_order.
	 * @return int|WP_Error
	 */
	private function product_id( WP_REST_Request $request, bool $required = true ) {
		$type = (string) $request->get_param( 'product_type' );
		// A registered type other than "service" is known but cannot be bought until
		// the checkout intent is item-based, so it is refused with the same error.
		if ( '' !== $type && ( 'service' !== $type || null === wpss()->get_product_type( $type ) ) ) {
			return new WP_Error( 'wpss_unsupported_product_type', __( 'This product type is not supported.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$id = (int) $request->get_param( 'product_id' ) ?: (int) $request->get_param( 'service_id' );
		if ( $required && ! $id && ! (int) $request->get_param( 'pay_order' ) ) {
			return new WP_Error( 'rest_missing_callback_param', __( 'Missing parameter(s): product_id', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		return $id;
	}

	/**
	 * Get a gateway instance by ID.
	 *
	 * "Enabled" gates starting a payment only. Confirming one the buyer already made never
	 * checks it, or a gateway switched off mid-payment leaves a charge with no order.
	 *
	 * @param string $gateway_id      Gateway ID.
	 * @param bool   $require_enabled False for legs that finish a payment already taken: an off gateway is
	 *                                then served only if it supports verified_confirmation (asks the provider),
	 *                                never one that settles on the caller's word, such as Test.
	 * @return object|null Gateway instance or null if not found/enabled.
	 */
	private function get_gateway( string $gateway_id, bool $require_enabled = true ): ?object {
		$gateway = wpss()->get_payment_gateways()[ $gateway_id ] ?? null;

		if ( ! $gateway ) {
			return null;
		}

		return $gateway->is_enabled() || ( ! $require_enabled && wpss_gateway_supports( $gateway, 'verified_confirmation' ) ) ? $gateway : null;
	}
}
