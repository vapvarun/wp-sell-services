<?php
/**
 * Stripe Payment Gateway
 *
 * @package WPSellServices\Integrations\Stripe
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Integrations\Stripe;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Integrations\Gateways\AbstractPaymentGateway;
use WPSellServices\Assets\ScriptRegistry;
use WP_Error;
use WP_REST_Response;

/**
 * Stripe payment gateway implementation.
 *
 * @since 1.0.0
 */
class StripeGateway extends AbstractPaymentGateway {

	/**
	 * Features, read through supports().
	 *
	 * @var string[]
	 */
	protected array $supports = array( 'redirect_return', 'verified_confirmation' );

	/**
	 * Gateway ID.
	 */
	private const GATEWAY_ID = 'stripe';

	/**
	 * Settings option name.
	 */
	private const OPTION_NAME = 'wpss_stripe_settings';

	/**
	 * Where the last verified webhook receipt is recorded.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	private const HEALTH_OPTION = 'wpss_stripe_webhook_health';

	/**
	 * Gateway settings.
	 *
	 * @var array
	 */
	private array $settings;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->settings = $this->get_settings();
	}

	/**
	 * Get the unique gateway identifier.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return self::GATEWAY_ID;
	}

	/**
	 * Get the gateway display name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Stripe', 'wp-sell-services' );
	}

	/**
	 * Get gateway description.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Pay securely using your credit or debit card via Stripe.', 'wp-sell-services' );
	}

	/**
	 * Check if gateway is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return ! empty( $this->settings['enabled'] ) && $this->has_required_keys() && ! $this->keys_rejected( $this->settings );
	}

	/**
	 * Check if gateway supports the given currency.
	 *
	 * @param string $currency Currency code.
	 * @return bool
	 */
	public function supports_currency( string $currency ): bool {
		// Stripe charges in almost every currency; these are the ones it refuses (docs.stripe.com/currencies).
		// shortcut: a denylist from Stripe's published list, re-check it there when Stripe adds a currency.
		$unsupported = array( 'BTN', 'CUP', 'ERN', 'HRK', 'IQD', 'IRR', 'KPW', 'LYD', 'SDG', 'SSP', 'SVC', 'SYP', 'TMT', 'VES', 'ZWL' );
		$currency    = strtoupper( $currency );

		return 3 === strlen( $currency ) && ! in_array( $currency, $unsupported, true );
	}

	/**
	 * Initialize the gateway.
	 *
	 * @return void
	 */
	public function init(): void {
		// Register settings.
		add_action( 'admin_init', array( $this, 'register_settings' ) );

		// Hook into consolidated Gateways tab (via Pro.php).
		add_action( 'wpss_gateway_settings_stripe', array( $this, 'render_settings_fields' ) );

		// Handle webhook.
		add_action( 'wpss_payment_callback_stripe', array( $this, 'handle_webhook_callback' ) );

		// Enqueue scripts.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

		// AJAX handlers.
		add_action( 'wp_ajax_wpss_stripe_create_payment_intent', array( $this, 'ajax_create_payment_intent' ) );
		add_action( 'wp_ajax_wpss_stripe_confirm_payment', array( $this, 'ajax_confirm_payment' ) );

		// The standalone checkout form submits to the generic gateway contract
		// `wpss_{gateway}_process_payment` (see StandaloneCheckoutProvider). Only
		// the Offline and Test gateways implemented that name, so clicking "Pay"
		// with Stripe posted to an unregistered action and admin-ajax returned a
		// bare `0` — checkout could never complete. Map the contract onto the
		// existing confirm handler rather than duplicating the finalize logic.
		add_action( 'wp_ajax_wpss_stripe_process_payment', array( $this, 'ajax_confirm_payment' ) );
	}

	/**
	 * Build Stripe shipping details for a buyer.
	 *
	 * Uses the shared billing identity stored on the user - WooCommerce's
	 * billing_* meta keys - so the address a buyer has already given any Wbcom
	 * product is reused rather than asked for again.
	 *
	 * Returns an empty array when there is no usable address; a partial
	 * shipping object is worse than none, because Stripe rejects it outright.
	 *
	 * @since 1.4.0
	 *
	 * @param int $user_id Buyer user ID.
	 * @return array<string, mixed> Stripe shipping payload, or empty.
	 */
	private function get_customer_shipping( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$user = get_userdata( $user_id );

		if ( ! $user ) {
			return array();
		}

		$name = trim( get_user_meta( $user_id, 'billing_first_name', true ) . ' ' . get_user_meta( $user_id, 'billing_last_name', true ) );
		$name = '' !== $name ? $name : $user->display_name;

		$line1   = (string) get_user_meta( $user_id, 'billing_address_1', true );
		$city    = (string) get_user_meta( $user_id, 'billing_city', true );
		$country = (string) get_user_meta( $user_id, 'billing_country', true );

		// Stripe needs at least line1, city and country for the address to be
		// accepted. Anything less is rejected, so send nothing and let the
		// gateway surface its own error rather than a malformed request.
		if ( '' === $line1 || '' === $city || '' === $country ) {
			return array();
		}

		$shipping = array(
			'name'    => $name,
			'address' => array(
				'line1'       => $line1,
				'city'        => $city,
				'country'     => $country,
				'line2'       => (string) get_user_meta( $user_id, 'billing_address_2', true ),
				'state'       => (string) get_user_meta( $user_id, 'billing_state', true ),
				'postal_code' => (string) get_user_meta( $user_id, 'billing_postcode', true ),
			),
		);

		/**
		 * Filter the buyer shipping details sent to Stripe.
		 *
		 * @since 1.4.0
		 *
		 * @param array $shipping Stripe shipping payload.
		 * @param int   $user_id  Buyer user ID.
		 */
		return (array) apply_filters( 'wpss_stripe_customer_shipping', $shipping, $user_id );
	}

	/**
	 * Create a payment intent.
	 *
	 * @param float  $amount   Amount to charge.
	 * @param string $currency Currency code.
	 * @param array  $metadata Additional metadata.
	 * @return array Payment intent data.
	 */
	public function create_payment( float $amount, string $currency, array $metadata = array() ): array {
		$order_id  = (int) ( $metadata['order_id'] ?? 0 );
		$vendor_id = (int) ( $metadata['vendor_id'] ?? 0 );

		// A description is REQUIRED by Stripe for export transactions on Indian
		// accounts (and is good practice everywhere — it shows on the customer's
		// statement/receipt). Without it confirmPayment() fails outright with
		// "As per Indian regulations, export transactions require a description".
		$description = trim( (string) ( $metadata['description'] ?? '' ) );
		if ( '' === $description ) {
			$description = __( 'Payment', 'wp-sell-services' );
		}
		if ( $order_id ) {
			$description .= ' (#' . $order_id . ')';
		}

		$params = array(
			'amount'                    => $this->format_amount( $amount, $currency ),
			'currency'                  => strtolower( $currency ),
			'automatic_payment_methods' => array( 'enabled' => 'true' ),
			/**
			 * Filter the Stripe PaymentIntent description.
			 *
			 * @since 1.2.2
			 *
			 * @param string $description Statement/receipt description.
			 * @param int    $order_id    Order ID (0 if not yet created).
			 * @param array  $metadata    Payment metadata.
			 */
			'description'               => apply_filters( 'wpss_stripe_payment_description', $description, $order_id, $metadata ),
			'metadata'                  => array_merge(
				$metadata,
				// Last, so nothing passed in can overwrite the marks
				// is_own_intent() reads back.
				array(
					'site_url' => wpss_payment_site_mark(),
					'platform' => 'wp-sell-services',
				)
			),
		);

		// Buyer name and address on the intent.
		//
		// Not cosmetic: an India-based Stripe account cannot process an export
		// (non-INR) charge without them. Stripe rejects the confirmation with
		// "As per Indian regulations, export transactions require a customer
		// name and address", so on a plugin that sent neither, EVERY USD charge
		// from an Indian merchant failed - and the buyer only found out at the
		// moment they tried to pay. Verified against a live sandbox: identical
		// intent fails without these and passes with them.
		//
		// Read from the shared billing identity on the user (WooCommerce's
		// billing_* meta), so one address serves every Wbcom product rather
		// than each collecting its own.
		$shipping = $this->get_customer_shipping( (int) ( $metadata['customer_id'] ?? get_current_user_id() ) );

		if ( ! empty( $shipping ) ) {
			$params['shipping'] = $shipping;
		}

		/**
		 * Filter Stripe PaymentIntent parameters before creation.
		 *
		 * Pro uses this to add transfer_data for Stripe Connect splits.
		 *
		 * @since 1.1.0
		 *
		 * @param array $params    PaymentIntent parameters.
		 * @param int   $order_id  Order ID (0 if not yet created).
		 * @param int   $vendor_id Vendor user ID (0 if unknown).
		 */
		$params = apply_filters( 'wpss_stripe_payment_intent_args', $params, $order_id, $vendor_id );

		$response = $this->api_request( 'payment_intents', $params );

		if ( isset( $response['error'] ) ) {
			return array(
				'success' => false,
				'error'   => $response['error']['message'] ?? __( 'Failed to create payment intent.', 'wp-sell-services' ),
			);
		}

		return array(
			'success'       => true,
			'id'            => $response['id'],
			'client_secret' => $response['client_secret'],
			'status'        => $response['status'],
		);
	}

	/**
	 * Process a payment.
	 *
	 * @param string $payment_id Payment intent ID.
	 * @return array Payment result.
	 */
	public function process_payment( string $payment_id ): array {
		if ( ! preg_match( '/^pi_[a-zA-Z0-9_]+$/', $payment_id ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Invalid payment ID format.', 'wp-sell-services' ),
			);
		}

		$response = $this->api_request( "payment_intents/{$payment_id}", array(), 'GET' );

		if ( isset( $response['error'] ) ) {
			return array(
				'success' => false,
				'error'   => $response['error']['message'] ?? __( 'Failed to process payment.', 'wp-sell-services' ),
			);
		}

		$status = $response['status'] ?? '';

		if ( 'succeeded' === $status ) {
			// A real, paid intent on this Stripe account that another site or
			// plugin created. Confirming it here would hand out an order for
			// someone else's sale, or refund it when the price does not match.
			if ( ! $this->is_own_intent( (array) ( $response['metadata'] ?? array() ) ) ) {
				return array(
					'success' => false,
					'error'   => __( 'This payment was not made on this site.', 'wp-sell-services' ),
				);
			}

			return array(
				'success'        => true,
				'transaction_id' => $response['id'],
				'status'         => 'completed',
				'amount'         => $this->parse_amount( (int) ( $response['amount'] ?? 0 ), (string) ( $response['currency'] ?? wpss_get_currency() ) ),
				'currency'       => strtoupper( $response['currency'] ),
				// Set by resolve() on this server when the intent was created;
				// lets a return leg re-price exactly what was charged.
				'metadata'       => (array) ( $response['metadata'] ?? array() ),
			);
		}

		// A declined card and an unfinished 3DS are both "not paid yet", but they
		// need OPPOSITE instructions: use a different card, versus finish the
		// step you already started. These three statuses used to collapse into
		// one "requires additional action" message, so a buyer whose card was
		// declined was told to complete an action that does not exist and had no
		// way to learn the real reason. Verified against a live sandbox decline
		// (card_declined / generic_decline) on 2026-08-01.
		//
		// requires_payment_method means "declined" only once an attempt has been
		// made; on a fresh intent it just means nothing was submitted yet.
		// last_payment_error is what distinguishes the two.
		$last_error = $response['last_payment_error'] ?? array();

		if ( 'requires_payment_method' === $status && ! empty( $last_error ) ) {
			// Stripe's own message is written for the cardholder, is already
			// localized by Stripe, and names the actual reason (insufficient
			// funds, expired card) far more precisely than we could infer from
			// a decline code.
			$declined_message = ! empty( $last_error['message'] )
				? (string) $last_error['message']
				: __( 'Your card was declined. Please try a different payment method.', 'wp-sell-services' );

			/**
			 * Filters the message shown to a buyer whose card was declined.
			 *
			 * The default is Stripe's own cardholder-facing message. Site owners
			 * who want their own wording — or who must not surface a bank's
			 * reason verbatim — can replace it here without overriding a
			 * template.
			 *
			 * @since 1.4.0
			 *
			 * @param string $declined_message Message shown to the buyer.
			 * @param array  $last_error       Stripe's last_payment_error payload.
			 * @param array  $response         The full PaymentIntent.
			 */
			$declined_message = (string) apply_filters( 'wpss_payment_declined_message', $declined_message, $last_error, $response );

			return array(
				'success'      => false,
				'status'       => 'failed',
				'error'        => $declined_message,
				'decline_code' => (string) ( $last_error['decline_code'] ?? $last_error['code'] ?? '' ),
			);
		}

		if ( in_array( $status, array( 'requires_payment_method', 'requires_confirmation', 'requires_action' ), true ) ) {
			$action_message = __( 'Payment requires additional action.', 'wp-sell-services' );

			/**
			 * Filters the message shown when a payment still needs a buyer step
			 * (typically 3D Secure authentication).
			 *
			 * @since 1.4.0
			 *
			 * @param string $action_message Message shown to the buyer.
			 * @param string $status         PaymentIntent status.
			 * @param array  $response       The full PaymentIntent.
			 */
			$action_message = (string) apply_filters( 'wpss_payment_action_required_message', $action_message, $status, $response );

			return array(
				'success' => false,
				'status'  => 'pending',
				'error'   => $action_message,
			);
		}

		return array(
			'success' => false,
			'status'  => 'failed',
			'error'   => __( 'Payment failed.', 'wp-sell-services' ),
		);
	}

	/**
	 * Retrieve a PaymentIntent from Stripe.
	 *
	 * Narrow public accessor over the private api_request(). Exists so Pro can
	 * inspect an intent (e.g. StripeConnect reading transfer_data to detect a
	 * direct vendor settlement) without duplicating the API key handling,
	 * endpoint and error conventions that live in this class.
	 *
	 * @since 1.2.3
	 *
	 * @param string $payment_intent_id Stripe PaymentIntent id.
	 * @return array<string, mixed> Intent data, or an empty array when it cannot be retrieved.
	 */
	public function get_payment_intent( string $payment_intent_id ): array {
		if ( '' === $payment_intent_id ) {
			return array();
		}

		$intent = $this->api_request( "payment_intents/{$payment_intent_id}", array(), 'GET' );

		if ( isset( $intent['error'] ) ) {
			wpss_log( "Stripe: could not retrieve PaymentIntent {$payment_intent_id}.", 'warning' );
			return array();
		}

		return $intent;
	}

	/**
	 * Process a refund.
	 *
	 * @param string     $transaction_id Original transaction ID.
	 * @param float|null $amount         Refund amount (null for full refund).
	 * @param string     $reason         Refund reason.
	 * @return array Refund result.
	 */
	public function process_refund( string $transaction_id, ?float $amount = null, string $reason = '' ): array {
		// Retrieve the original PaymentIntent: needed to resolve the currency
		// for partial refunds AND to detect Stripe Connect split payments
		// (transfer_data) so the refund carries explicit Connect flags.
		$payment_intent = $this->api_request( "payment_intents/{$transaction_id}", array(), 'GET' );

		if ( isset( $payment_intent['error'] ) ) {
			wpss_log( "Stripe refund: could not retrieve PaymentIntent {$transaction_id} before refunding; proceeding without Connect detection.", 'warning' );
			$payment_intent = array();
		}

		$data = $this->build_refund_args( $transaction_id, $amount, $reason, $payment_intent );

		$response = $this->api_request( 'refunds', $data );

		// Did this refund pull funds back out of a connected account? Reported
		// so callers can tell a settled clawback from a failed one. Split
		// payments send the vendor's share directly at charge time, and
		// reverse_transfer fails routinely once they have paid out to their
		// bank — in which case the money must be recovered some other way, and
		// silently assuming success is how a platform eats the loss.
		//
		// null = not a split payment, so there was nothing to reverse.
		$expected_reversal = ! empty( $data['reverse_transfer'] );
		$transfer_reversed = $expected_reversal
			? ! empty( $response['transfer_reversal'] )
			: null;

		if ( isset( $response['error'] ) ) {
			return array(
				'success'           => false,
				'error'             => $response['error']['message'] ?? __( 'Refund failed', 'wp-sell-services' ),
				'code'              => (string) ( $response['error']['code'] ?? '' ),
				'transfer_reversed' => $expected_reversal ? false : null,
			);
		}

		if ( $expected_reversal && ! $transfer_reversed ) {
			wpss_log(
				sprintf(
					'Stripe refund %1$s succeeded but the transfer reversal did NOT settle — the vendor still holds their share.',
					$response['id'] ?? $transaction_id
				),
				'warning'
			);
		}

		return array(
			'success'           => true,
			'manual'            => false,
			'refund_id'         => $response['id'],
			'transaction_id'    => (string) $response['id'],
			'status'            => $response['status'],
			'message'           => '',
			'amount'            => $this->parse_amount( (int) ( $response['amount'] ?? 0 ), (string) ( $response['currency'] ?? wpss_get_currency() ) ),
			'transfer_reversed' => $transfer_reversed,
		);
	}

	/**
	 * Give back part of the platform's application fee on a refunded Connect charge.
	 *
	 * A Connect refund reverses the vendor's transfer, so the vendor funds the whole refund while the
	 * platform's fee holds the order's tax. The platform keeps its commission but returns the tax share
	 * of each refund (owner, 2026-12-17). The caller decides the amount; this only moves it.
	 *
	 * @since 2.1.0
	 *
	 * @param string $refund_id Stripe refund id (re_...).
	 * @param float  $amount    Amount to give back, in major units.
	 * @param string $currency  Currency code.
	 * @return array{success: bool, fee_refund_id?: string, error?: string}
	 */
	public function refund_application_fee_share( string $refund_id, float $amount, string $currency ): array {
		$refund = $this->api_request( 'refunds/' . rawurlencode( $refund_id ) . '?expand[]=charge', array(), 'GET' );
		$fee    = $refund['charge']['application_fee'] ?? '';
		$fee    = is_array( $fee ) ? (string) ( $fee['id'] ?? '' ) : (string) $fee;
		if ( isset( $refund['error'] ) || '' === $fee ) {
			return array(
				'success' => false,
				'error'   => (string) ( $refund['error']['message'] ?? __( 'The charge has no application fee.', 'wp-sell-services' ) ),
			);
		}

		$response = $this->api_request(
			'application_fees/' . rawurlencode( $fee ) . '/refunds',
			array(
				'amount'   => $this->format_amount( $amount, $currency ),
				'metadata' => array( 'wpss_refund_id' => $refund_id ),
			),
			'POST',
			'wpss-fee-tax-' . $refund_id
		);
		if ( isset( $response['error'] ) ) {
			return array(
				'success' => false,
				'error'   => (string) ( $response['error']['message'] ?? __( 'The fee refund failed.', 'wp-sell-services' ) ),
			);
		}

		return array(
			'success'       => true,
			'fee_refund_id' => (string) ( $response['id'] ?? '' ),
		);
	}

	/**
	 * Build the argument array for a POST /v1/refunds request.
	 *
	 * Stripe Connect semantics for destination charges (PaymentIntents created
	 * with `transfer_data` + `application_fee_amount`):
	 *
	 * - `reverse_transfer` — when true, Stripe reverses the transfer to the
	 *   CONNECTED (vendor) account so the buyer's refund is funded from the
	 *   vendor's balance. Stripe's API default is FALSE, which leaves the
	 *   platform out of pocket, so this gateway defaults it to TRUE for
	 *   Connect split payments. On partial refunds Stripe reverses the
	 *   transfer proportionally — only the flag needs to be passed.
	 * - `refund_application_fee` — when true, the platform's application fee
	 *   is also refunded. Stripe's API default is FALSE; this gateway keeps
	 *   FALSE so the platform retains its commission (common marketplace
	 *   policy). Override per refund via the `wpss_stripe_refund_args` filter.
	 *
	 * Both flags are sent only when the original PaymentIntent was a Connect
	 * split (detected via `transfer_data.destination` on the retrieved
	 * PaymentIntent). Non-Connect refunds send the same request as before:
	 * `payment_intent` plus optional `amount`/`reason` — no new parameters.
	 *
	 * Public (rather than private) so the request shape can be inspected in
	 * tests without performing live Stripe calls.
	 *
	 * @since 1.2.0
	 *
	 * @param string               $transaction_id PaymentIntent ID being refunded.
	 * @param float|null           $amount         Refund amount (null for full refund).
	 * @param string               $reason         Refund reason.
	 * @param array<string, mixed> $payment_intent Retrieved PaymentIntent data (empty array if retrieval failed).
	 * @return array<string, mixed> Refund request arguments.
	 */
	public function build_refund_args( string $transaction_id, ?float $amount, string $reason, array $payment_intent ): array {
		$args = array(
			'payment_intent' => $transaction_id,
		);

		if ( null !== $amount ) {
			$currency       = $payment_intent['currency'] ?? wpss_get_currency();
			$args['amount'] = $this->format_amount( $amount, $currency );
		}

		if ( $reason ) {
			$args['reason']   = 'requested_by_customer';
			$args['metadata'] = array( 'reason_detail' => $reason );
		}

		// Connect split payment: the intent was created with transfer_data
		// (injected by Pro via the wpss_stripe_payment_intent_args filter).
		if ( ! empty( $payment_intent['transfer_data']['destination'] ) ) {
			$args['reverse_transfer']       = true;
			$args['refund_application_fee'] = false;
		}

		/**
		 * Filter the Stripe refund request arguments.
		 *
		 * Lets platforms (and Pro) override the Connect refund flags per
		 * refund — e.g. set `refund_application_fee` to true to return the
		 * platform commission to the customer, or `reverse_transfer` to
		 * false to fund the refund from the platform balance instead of the
		 * connected vendor account.
		 *
		 * @since 1.2.0
		 *
		 * @param array      $args           Refund arguments sent to POST /v1/refunds.
		 * @param string     $transaction_id PaymentIntent ID being refunded.
		 * @param array      $payment_intent Retrieved PaymentIntent data (empty array if retrieval failed).
		 * @param float|null $amount         Requested refund amount (null for full refund).
		 * @param string     $reason         Refund reason supplied by the caller.
		 */
		$args = apply_filters( 'wpss_stripe_refund_args', $args, $transaction_id, $payment_intent, $amount, $reason );

		// Stripe's form-encoded API requires literal "true"/"false" strings:
		// build_request_body() casts values with (string), and PHP false
		// would encode as an empty string, which Stripe rejects.
		foreach ( array( 'reverse_transfer', 'refund_application_fee' ) as $flag ) {
			if ( array_key_exists( $flag, $args ) ) {
				$args[ $flag ] = filter_var( $args[ $flag ], FILTER_VALIDATE_BOOLEAN ) ? 'true' : 'false';
			}
		}

		return $args;
	}

	/**
	 * Handle webhook callback.
	 *
	 * @param array $payload Webhook payload.
	 * @return array Processing result.
	 */
	public function handle_webhook( array $payload ): array {
		$event_type = $payload['type'] ?? '';
		$data       = $payload['data']['object'] ?? array();

		// Record that a SIGNATURE-VERIFIED event arrived. This is the only
		// honest evidence the owner's webhook is actually wired up: they follow
		// the setup guide, paste a secret, and otherwise have no way to know it
		// worked until a real buyer's order fails to appear.
		//
		// Recorded here rather than in handle_webhook_callback() so an
		// unsigned or replayed request cannot make the indicator claim health.
		update_option(
			self::HEALTH_OPTION,
			array(
				'last_event_at'   => time(),
				'last_event_type' => (string) $event_type,
				'mode'            => $this->is_test_mode() ? 'test' : 'live',
			),
			false
		);

		/**
		 * Fires when a Stripe webhook event is received.
		 *
		 * Pro uses this for Connect account updates, subscription billing, and recurring service events.
		 *
		 * @since 1.1.0
		 *
		 * @param string $event_type Stripe event type (e.g. 'payment_intent.succeeded').
		 * @param array  $data       Event data object.
		 * @param array  $payload    Full webhook payload.
		 */
		do_action( 'wpss_stripe_webhook_received', $event_type, $data, $payload );

		switch ( $event_type ) {
			case 'payment_intent.succeeded':
				return $this->handle_payment_succeeded( $data );

			case 'payment_intent.payment_failed':
				return $this->handle_payment_failed( $data );

			case 'charge.refunded':
				return $this->handle_refund( $data );

			// Opened: the owner is told and the order marked; no money moves.
			case 'charge.dispute.created':
				return $this->report_opened_dispute(
					(string) ( $data['payment_intent'] ?? '' ),
					wpss_amount_from_minor_units( (int) ( $data['amount'] ?? 0 ), strtoupper( (string) ( $data['currency'] ?? '' ) ) ),
					(string) ( $data['currency'] ?? '' ),
					(string) ( $data['id'] ?? '' ),
					(int) ( $data['evidence_details']['due_by'] ?? 0 )
				);

			// Closed: the mark clears. A lost one is also a refund on the ledger; won or warning moves nothing.
			case 'charge.dispute.closed':
				$this->report_closed_dispute( (string) ( $data['payment_intent'] ?? '' ), (string) ( $data['id'] ?? '' ), (string) ( $data['status'] ?? '' ) );

				return 'lost' === ( $data['status'] ?? '' )
					? $this->report_lost_dispute(
						(string) ( $data['payment_intent'] ?? '' ),
						wpss_amount_from_minor_units( (int) ( $data['amount'] ?? 0 ), strtoupper( (string) ( $data['currency'] ?? '' ) ) ),
						(string) ( $data['currency'] ?? '' ),
						(string) ( $data['id'] ?? '' )
					)
					: array(
						'success' => true,
						'message' => 'Dispute not lost; nothing to record.',
					);

			default:
				return array(
					'success' => true,
					'message' => 'Event type not handled.',
				);
		}
	}

	/**
	 * Give back a Stripe charge that could not become an order (the base's hook for webhooks).
	 *
	 * @since 1.9.4
	 *
	 * @param string $transaction_id Stripe PaymentIntent ID.
	 * @return bool Whether it is given back, or there was nothing to give back.
	 */
	protected function give_back_unsettled( string $transaction_id ): bool {
		return $this->refund_unsettled_charge( $transaction_id );
	}

	/**
	 * Refund a successful charge that could not be turned into an order.
	 *
	 * The one path for browser confirm, AJAX confirm and webhook recovery.
	 *
	 * @since 1.8.0
	 *
	 * @param string $payment_intent_id Stripe PaymentIntent ID.
	 * @return bool Whether Stripe accepted the refund, or there was nothing to refund.
	 */
	private function refund_unsettled_charge( string $payment_intent_id ): bool {
		$refund = array();
		$asked  = ( new \WPSellServices\Checkout\CheckoutIntentService() )->refund_unsettled(
			'stripe',
			$payment_intent_id,
			function () use ( $payment_intent_id, &$refund ): bool {
				$refund = $this->process_refund( $payment_intent_id );

				return ! empty( $refund['success'] ) || 'charge_already_refunded' === ( $refund['code'] ?? '' );
			}
		);

		// The charge has already paid an order: there is nothing to give back.
		if ( ! $asked ) {
			return true;
		}

		// The buyer already has the money back (browser and webhook both tried):
		// done, not a failure to retry for days.
		if ( 'charge_already_refunded' === ( $refund['code'] ?? '' ) ) {
			return true;
		}

		if ( empty( $refund['success'] ) ) {
			wpss_log( "CRITICAL: Stripe charge {$payment_intent_id} succeeded but order creation AND refund both failed. Manual intervention required.", 'error' );
			return false;
		}

		return true;
	}

	/**
	 * Whether this site created a PaymentIntent.
	 *
	 * Stripe sends every payment_intent.succeeded on the account to this
	 * endpoint, so a second site, a staging copy or another plugin sharing the
	 * account all arrive here. Acting on those refunded good sales that were
	 * never ours (Basecamp 10375174172).
	 *
	 * @since 1.8.0
	 *
	 * @param array<string, mixed> $metadata The intent's metadata.
	 * @return bool
	 */
	private function is_own_intent( array $metadata ): bool {
		return 'wp-sell-services' === ( $metadata['platform'] ?? '' ) && wpss_is_own_payment_site( (string) ( $metadata['site_url'] ?? '' ) );
	}

	/**
	 * Handle webhook callback via URL.
	 *
	 * @return void
	 */
	public function handle_webhook_callback(): void {
		$payload    = file_get_contents( 'php://input' );
		$sig_header = isset( $_SERVER['HTTP_STRIPE_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_STRIPE_SIGNATURE'] ) ) : '';

		// Verify webhook signature.
		$endpoint_secret = $this->settings['webhook_secret'] ?? '';

		if ( ! $endpoint_secret ) {
			status_header( 500 );
			echo wp_json_encode( array( 'error' => 'Webhook secret not configured' ) );
			exit;
		}

		$verified = $this->verify_webhook_signature( $payload, $sig_header, $endpoint_secret );

		if ( ! $verified ) {
			status_header( 400 );
			echo wp_json_encode( array( 'error' => 'Invalid signature' ) );
			exit;
		}

		$event    = json_decode( $payload, true );
		$event_id = $event['id'] ?? '';

		// Prevent webhook replay attacks.
		if ( $event_id && get_transient( 'wpss_stripe_event_' . $event_id ) ) {
			status_header( 200 );
			echo wp_json_encode( array( 'message' => 'Already processed' ) );
			exit;
		}

		// A charge we could neither settle nor refund answers 500 and stays unmarked, so Stripe sends it again.
		$this->respond_to_webhook( $this->handle_webhook( $event ), $event_id ? 'wpss_stripe_event_' . $event_id : '' );
	}

	/**
	 * Verify webhook signature.
	 *
	 * @param string $payload    Raw payload.
	 * @param string $sig_header Signature header.
	 * @param string $secret     Webhook secret.
	 * @return bool
	 */
	private function verify_webhook_signature( string $payload, string $sig_header, string $secret ): bool {
		$elements   = explode( ',', $sig_header );
		$timestamp  = null;
		$signatures = array();

		foreach ( $elements as $element ) {
			$parts = explode( '=', $element, 2 );
			if ( 2 === count( $parts ) ) {
				if ( 't' === $parts[0] ) {
					$timestamp = $parts[1];
				} elseif ( 'v1' === $parts[0] ) {
					$signatures[] = $parts[1];
				}
			}
		}

		if ( null === $timestamp || empty( $signatures ) ) {
			return false;
		}

		// Check timestamp is within 5 minutes.
		if ( abs( time() - (int) $timestamp ) > 300 ) {
			return false;
		}

		$signed_payload = "{$timestamp}.{$payload}";
		$expected_sig   = hash_hmac( 'sha256', $signed_payload, $secret );

		foreach ( $signatures as $sig ) {
			if ( hash_equals( $expected_sig, $sig ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get gateway settings fields.
	 *
	 * @return array Settings fields configuration.
	 */
	public function get_settings_fields(): array {
		return array(
			'enabled'              => array(
				'type'        => 'checkbox',
				'label'       => __( 'Enable Stripe', 'wp-sell-services' ),
				'description' => __( 'Enable Stripe payment gateway.', 'wp-sell-services' ),
			),
			'test_mode'            => array(
				'type'        => 'checkbox',
				'label'       => __( 'Test mode', 'wp-sell-services' ),
				'description' => __( 'Use Stripe test environment.', 'wp-sell-services' ),
			),
			'test_secret_key'      => array(
				'type'        => 'password',
				'label'       => __( 'Test secret key', 'wp-sell-services' ),
				'description' => __( 'Your Stripe test secret key (starts with sk_test_).', 'wp-sell-services' ),
			),
			'test_publishable_key' => array(
				'type'        => 'text',
				'label'       => __( 'Test publishable key', 'wp-sell-services' ),
				'description' => __( 'Your Stripe test publishable key (starts with pk_test_).', 'wp-sell-services' ),
			),
			'live_secret_key'      => array(
				'type'        => 'password',
				'label'       => __( 'Live secret key', 'wp-sell-services' ),
				'description' => __( 'Your Stripe live secret key (starts with sk_live_).', 'wp-sell-services' ),
			),
			'live_publishable_key' => array(
				'type'        => 'text',
				'label'       => __( 'Live publishable key', 'wp-sell-services' ),
				'description' => __( 'Your Stripe live publishable key (starts with pk_live_).', 'wp-sell-services' ),
			),
			'webhook_secret'       => array(
				'type'        => 'password',
				'label'       => __( 'Webhook secret', 'wp-sell-services' ),
				'description' => __( 'Webhook signing secret for verifying events.', 'wp-sell-services' ),
			),
			'pass_fees_to_buyer'   => array(
				'type'        => 'checkbox',
				'label'       => __( 'Pass gateway fees to buyer', 'wp-sell-services' ),
				'description' => __( 'Add gateway processing fees to the buyer\'s total instead of deducting from vendor earnings.', 'wp-sell-services' ),
			),
			'gateway_fee_percent'  => array(
				'type'        => 'number',
				'label'       => __( 'Gateway fee (%)', 'wp-sell-services' ),
				'description' => __( 'Percentage fee charged by Stripe (default: 2.9% for US cards).', 'wp-sell-services' ),
				'default'     => '2.9',
				'step'        => '0.01',
				'min'         => '0',
				'max'         => '10',
			),
			'gateway_fee_fixed'    => array(
				'type'        => 'number',
				'label'       => __( 'Gateway fee (fixed)', 'wp-sell-services' ),
				'description' => __( 'Fixed fee per transaction in your currency (default: $0.30 for US).', 'wp-sell-services' ),
				'default'     => '0.30',
				'step'        => '0.01',
				'min'         => '0',
				'max'         => '5',
			),
		);
	}

	/**
	 * Render payment form/button.
	 *
	 * @param float  $amount   Amount to pay.
	 * @param string $currency Currency code.
	 * @param int    $order_id Order ID (0 if not yet created).
	 * @return string HTML output.
	 */
	public function render_payment_form( float $amount, string $currency, int $order_id ): string {
		if ( ! $this->is_enabled() ) {
			return '';
		}

		$publishable_key = $this->get_publishable_key();

		ob_start();
		?>
		<?php
		// `data-wpss-own-submit` tells the generic checkout submit handler to
		// stand down for this gateway: Stripe must confirm the card with the PSP
		// (stripe.js -> confirmPayment) BEFORE any order is created. Without it
		// the generic handler raced stripe.js and posted the still-unconfirmed
		// PaymentIntent, so the card was never charged.
		?>
		<div class="wpss-stripe-payment" data-wpss-own-submit="1" data-publishable-key="<?php echo esc_attr( $publishable_key ); ?>">
			<div id="wpss-stripe-payment-element"></div>
			<?php
			// NOTE: no address element here. Billing details are OUR OWN block,
			// rendered above the payment section from
			// templates/partials/billing-fields.php, because the address is
			// account data rather than card data.
			//
			// Stripe's Address Element used to be mounted here and was wrong on
			// three counts: it rendered the address INSIDE the card iframe, it
			// only existed when Stripe was the gateway (so PayPal/Razorpay/Woo
			// buyers had no address at all), and it has no company or tax-number
			// field — which made the GST an invoice needs impossible to collect.
			//
			// Stripe still RECEIVES the values as billing_details at confirm
			// time; it consumes them, it does not own them.
			?>
			<div id="wpss-stripe-error" class="wpss-payment-error" style="display: none;"></div>
			<input type="hidden" name="stripe_payment_intent_id" id="wpss-stripe-payment-intent-id">
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Enqueue frontend scripts.
	 *
	 * @return void
	 */
	public function enqueue_scripts(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		if ( ! wpss_is_payment_page() ) {
			return;
		}

		wp_enqueue_script(
			'stripe-js',
			'https://js.stripe.com/v3/',
			array(),
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
			true
		);

		ScriptRegistry::enqueue(
			'wpss-stripe',
			'assets/js/stripe.js',
			array( 'stripe-js', 'jquery' )
		);

		wp_localize_script(
			'wpss-stripe',
			'wpssStripe',
			array(
				'publishableKey' => $this->get_publishable_key(),
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'wpss_stripe' ),
				// A logged-out buyer (account-at-checkout sites) gets the card
				// field without an intent; the intent is made once the account
				// exists, on Pay (stripe.js, deferred mode).
				'isGuest'        => ! is_user_logged_in(),
				'decimals'       => wpss_get_currency_decimals(),
				'returnUrl'      => add_query_arg(
					array(
						'step'        => 'complete',
						'wpss_return' => 'stripe',
					),
					wpss_get_page_url( 'checkout' )
				),
				// Prefill the Address Element from the buyer's saved profile so
				// a returning customer enters card details and nothing else.
				// Guest checkout is not allowed on a services marketplace (the
				// buyer has to talk to the vendor), so every checkout has a
				// profile to read from.
				'billing'        => $this->get_billing_defaults(),
				'i18n'           => array(
					'processing'      => __( 'Processing...', 'wp-sell-services' ),
					'error'           => __( 'An error occurred. Please try again.', 'wp-sell-services' ),
					'addressRequired' => __( 'Please complete your billing name and address.', 'wp-sell-services' ),
					'editAddress'     => __( 'Edit billing address', 'wp-sell-services' ),
					'billedTo'        => __( 'Billed to', 'wp-sell-services' ),
					'invalidAmount'   => __( 'Invalid payment amount.', 'wp-sell-services' ),
					'initFailed'      => __( 'Failed to initialize payment.', 'wp-sell-services' ),
					'notInitialized'  => __( 'Payment not initialized. Please refresh and try again.', 'wp-sell-services' ),
					'orderFailed'     => __( 'Failed to create order.', 'wp-sell-services' ),
				),
			)
		);
	}

	/**
	 * REST: Create payment intent (called by PaymentController).
	 *
	 * @param array $params Validated request params (amount, currency, service_id, package_id).
	 * @return array Result array.
	 */
	public function create_payment_intent( array $params ): array {
		$amount   = (float) ( $params['amount'] ?? 0 );
		$currency = sanitize_text_field( $params['currency'] ?? wpss_get_currency() );

		if ( $amount <= 0 ) {
			return array(
				'success' => false,
				'error'   => __( 'Invalid amount.', 'wp-sell-services' ),
			);
		}

		$service_id = (int) ( $params['service_id'] ?? 0 );
		$order_id   = (int) ( $params['order_id'] ?? 0 );

		// The vendor the charge is for, the same way CheckoutIntentService
		// names it on the AJAX path: the order's vendor when paying an existing
		// order, else the service author. A split rail (Pro Connect) reads it
		// from wpss_stripe_payment_intent_args.
		$vendor_id = $order_id
			? (int) ( wpss_get_order( $order_id )->vendor_id ?? 0 )
			: (int) get_post_field( 'post_author', $service_id );

		return $this->create_payment(
			$amount,
			$currency,
			array(
				'service_id'  => $service_id,
				'package_id'  => (int) ( $params['package_id'] ?? 0 ),
				// Carried through to the intent's metadata so a succeeded
				// payment can be matched back to the order it paid. Dropping it
				// here is how a charged card left an order at pending_payment.
				'order_id'    => $order_id,
				'customer_id' => (int) ( $params['customer_id'] ?? get_current_user_id() ),
				'vendor_id'   => $vendor_id,
			)
		);
	}

	/**
	 * REST: Confirm payment and create order (called by PaymentController).
	 *
	 * @param array $params Validated request params (payment_intent_id). What it buys is read from the intent itself.
	 * @return array Result array.
	 */
	public function confirm_payment( array $params ): array {
		$payment_intent_id = sanitize_text_field( $params['payment_intent_id'] ?? '' );

		if ( ! $payment_intent_id ) {
			return array(
				'success' => false,
				'error'   => __( 'Invalid payment.', 'wp-sell-services' ),
			);
		}

		$payment = $this->process_payment( $payment_intent_id );

		if ( ! $payment['success'] ) {
			return array(
				'success' => false,
				'error'   => $payment['error'] ?? __( 'Payment verification failed.', 'wp-sell-services' ),
			);
		}

		/*
		 * Settle through the shared, guarded seam - do not build the order here.
		 *
		 * This branch took service_id / package_id straight from the request
		 * body and created the order with subtotal = $payment['amount'], while
		 * process_payment() verifies only that the intent reached 'succeeded'
		 * and never reads the intent's own metadata. So a client could create
		 * an intent for a cheap service, confirm it, then call this naming an
		 * EXPENSIVE one: the order was recorded at the small amount and the
		 * vendor was asked to deliver premium work against it
		 * (Basecamp 10321653352).
		 *
		 * settle_from_metadata() prices the intent on the server from what this
		 * site stored on the charge, and settle() refuses unless the charge
		 * matches it and belongs to the caller - so
		 * the mismatch is caught by the same guard that closed the AJAX rail,
		 * rather than by a second copy of the check written here. settle() also
		 * carries the one-charge-one-order dedupe (Basecamp 10321653385).
		 */
		$settle = ( new \WPSellServices\Checkout\CheckoutIntentService() )->settle_from_metadata(
			'stripe',
			$payment_intent_id,
			(float) $payment['amount'],
			(string) $payment['currency'],
			(array) ( $payment['metadata'] ?? array() ),
			get_current_user_id()
		);

		if ( empty( $settle['success'] ) ) {
			// Another member's payment is refused, never given back by this caller.
			if ( \WPSellServices\Checkout\CheckoutIntentService::PAYMENT_NOT_YOURS !== ( $settle['code'] ?? '' ) ) {
				$this->refund_unsettled_charge( $payment_intent_id );
			}

			return array(
				'success' => false,
				'code'    => $settle['code'] ?? '',
				'error'   => $settle['error'] ?? __( 'Failed to create order.', 'wp-sell-services' ),
			);
		}

		// Clear cart after successful order creation.
		delete_user_meta( get_current_user_id(), '_wpss_cart' );

		return $settle;
	}

	/**
	 * AJAX: Create payment intent.
	 *
	 * @return void
	 */
	public function ajax_create_payment_intent(): void {
		// The Stripe nonce, or the checkout nonce the account-at-checkout step
		// hands back once it has signed a new buyer in - the page's Stripe nonce
		// was issued to the logged-out visitor and no longer verifies
		// (Basecamp 10341174356). Same rule as ajax_confirm_payment().
		if ( ! wpss_verify_gateway_nonce( array( 'wpss_stripe' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'wp-sell-services' ) ) );
			return;
		}

		// A disabled gateway does not start new money. Refunds and webhooks
		// stay registered for historical orders; this does not.
		wpss_gateway_require_enabled( $this );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please sign in to continue.', 'wp-sell-services' ) ) );
			return; // Explicit return for defensive coding.
		}

		// The address the buyer typed decides the tax, so it is saved before the intent is priced, as every
		// other rail does; priced from the old address, the charge and the confirm (which saves it) disagreed.
		wpss_save_billing_from_request( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.

		// Pricing + routing (single / multi-cart / pay-order) is resolved once,
		// server-side, by the gateway-agnostic CheckoutIntentService — the client
		// amount is never trusted. See docs/architecture/MONEY-FLOW.md.
		$request = \WPSellServices\Checkout\CheckoutIntentService::request_from_post( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.

		$intent = ( new \WPSellServices\Checkout\CheckoutIntentService() )->resolve( $request );
		if ( is_wp_error( $intent ) ) {
			wp_send_json_error( array( 'message' => $intent->get_error_message() ) );
			return;
		}

		$result = $this->create_payment( $intent->amount, $intent->currency, $intent->metadata );
		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( array( 'message' => $result['error'] ) );
		}
	}

	/**
	 * AJAX: Confirm payment and create order.
	 *
	 * @return void
	 */
	public function ajax_confirm_payment(): void {
		// Accept the Stripe nonce (stripe.js flow) OR the checkout nonce (the
		// standalone checkout form, which posts wpss_stripe_process_payment and
		// carries wpss_checkout_nonce). Mirrors OfflineGateway::ajax_create_order.
		if ( ! wpss_verify_gateway_nonce( array( 'wpss_stripe' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'wp-sell-services' ) ) );
			return;
		}

		// No enabled check: the buyer has already paid, so finishing must work even if the
		// owner switched the gateway off mid-payment (Basecamp 10550988413).

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please sign in to continue.', 'wp-sell-services' ) ) );
			return; // Explicit return for defensive coding.
		}

		// stripe.js sends `payment_intent_id`; the checkout form sends
		// `stripe_payment_intent_id`. Accept both.
		$payment_intent_id = sanitize_text_field( wp_unslash( $_POST['payment_intent_id'] ?? $_POST['stripe_payment_intent_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- wpss_verify_gateway_nonce() above.

		if ( ! $payment_intent_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid payment.', 'wp-sell-services' ) ) );
			return;
		}

		// Verify payment succeeded.
		$payment = $this->process_payment( $payment_intent_id );

		if ( ! $payment['success'] ) {
			wp_send_json_error( array( 'message' => $payment['error'] ?? __( 'Payment verification failed.', 'wp-sell-services' ) ) );
			return;
		}

		// Remember any billing details the buyer corrected at checkout, BEFORE
		// the order is created. mark_as_paid() snapshots the address from the
		// profile, so saving after that point would stamp the order with the
		// stale address and silently discard the correction.
		//
		// Nonce was verified at the top of this handler.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		wpss_save_billing_from_request( $_POST );

		// Re-priced from what this site stored on the charge, for the member
		// who started it - the posted service, package and add-ons are not read.
		$settle = ( new \WPSellServices\Checkout\CheckoutIntentService() )->settle_from_metadata(
			'stripe',
			$payment_intent_id,
			(float) $payment['amount'],
			(string) $payment['currency'],
			(array) ( $payment['metadata'] ?? array() ),
			get_current_user_id()
		);

		if ( empty( $settle['success'] ) ) {
			if ( \WPSellServices\Checkout\CheckoutIntentService::PAYMENT_NOT_YOURS !== ( $settle['code'] ?? '' ) ) {
				$this->refund_unsettled_charge( $payment_intent_id );
			}
			wp_send_json_error( array( 'message' => $settle['error'] ?? __( 'Failed to create order.', 'wp-sell-services' ) ) );
			return;
		}

		// Stamp order id(s) on the PaymentIntent so webhooks can recover.
		if ( ! empty( $settle['order_ids'] ) ) {
			$this->api_request( "payment_intents/{$payment_intent_id}", array( 'metadata' => array( 'order_ids' => implode( ',', $settle['order_ids'] ) ) ) );
		} elseif ( ! empty( $settle['order_id'] ) ) {
			$this->api_request( "payment_intents/{$payment_intent_id}", array( 'metadata' => array( 'order_id' => $settle['order_id'] ) ) );
		}

		wp_send_json_success( $settle );
	}

	/**
	 * Report whether the owner's webhook is actually wired up.
	 *
	 * Stripe is the authority for fulfilment, so a Stripe install with no
	 * working webhook is a site where a buyer can be charged and never get an
	 * order. That state was completely silent — this makes it reportable.
	 *
	 * @since 1.4.0
	 *
	 * @return array{state: string, message: string, last_event_at: int}
	 */
	public function get_webhook_health(): array {
		$health   = (array) get_option( self::HEALTH_OPTION, array() );
		$last     = (int) ( $health['last_event_at'] ?? 0 );
		$has_key  = ! empty( $this->settings['webhook_secret'] );
		$mode     = $this->is_test_mode() ? 'test' : 'live';
		$same_env = ( $health['mode'] ?? $mode ) === $mode;

		if ( ! $has_key ) {
			return array(
				'state'         => 'missing',
				'message'       => __( 'No signing secret saved yet. Until the webhook is set up, a buyer who is redirected to their bank can be charged without an order being created.', 'wp-sell-services' ),
				'last_event_at' => $last,
			);
		}

		if ( $last <= 0 || ! $same_env ) {
			return array(
				'state'         => 'untested',
				'message'       => __( 'A signing secret is saved, but no verified event has arrived yet in this mode. Send a test event from your Stripe dashboard to confirm the endpoint is reachable.', 'wp-sell-services' ),
				'last_event_at' => $last,
			);
		}

		return array(
			'state'         => 'healthy',
			'message'       => sprintf(
				/* translators: %s: human-readable time difference, e.g. "5 mins". */
				__( 'Last verified event received %s ago.', 'wp-sell-services' ),
				human_time_diff( $last, time() )
			),
			'last_event_at' => $last,
		);
	}

	/**
	 * Reconcile a buyer who came back from an off-site authentication.
	 *
	 * A redirect-based 3D Secure (or any redirect payment method) sends the
	 * buyer away and Stripe returns them to our checkout URL with its own
	 * `payment_intent` parameter. Nothing consumed it, so the buyer landed on a
	 * fresh checkout form with a live Pay button over a charge that had already
	 * gone through — an invitation to pay twice.
	 *
	 * The webhook remains the authority for fulfilment, exactly as Stripe
	 * prescribes, because a buyer may close the tab and never come back. This
	 * runs the SAME settle path so the two are interchangeable and idempotent:
	 * whichever arrives first creates the order, the other finds it and stops.
	 * An order is looked up by transaction id before anything is created, so a
	 * webhook that already landed cannot be duplicated by the return leg.
	 *
	 * @since 1.4.0
	 *
	 * @since 2.0.0 Takes the return URL's query; Stripe adds payment_intent to it.
	 *
	 * @param array<string, string> $query The return URL's query arguments.
	 * @return array{status: string, order_id: int, message: string}
	 */
	public function reconcile_redirect_return( array $query ): array {
		$payment_intent_id = (string) ( $query['payment_intent'] ?? '' );

		$fail = static function ( string $status, string $message, int $order_id = 0 ): array {
			return array(
				'status'   => $status,
				'order_id' => $order_id,
				'message'  => $message,
			);
		};

		if ( ! preg_match( '/^pi_[a-zA-Z0-9_]+$/', $payment_intent_id ) ) {
			return $fail( 'failed', __( 'That payment reference is not valid.', 'wp-sell-services' ) );
		}

		$intent = $this->api_request( "payment_intents/{$payment_intent_id}", array(), 'GET' );

		if ( isset( $intent['error'] ) ) {
			// Stripe telling us the intent does not exist is a definite answer —
			// a stale or tampered URL. Anything else (timeout, outage, bad key)
			// is NOT: the charge may well have succeeded, so the buyer waits for
			// the webhook rather than being told their payment failed.
			//
			// Without this split a bogus id sat on "confirming" and reloaded
			// every few seconds forever.
			$error_code = (string) ( $intent['error']['code'] ?? '' );
			$error_type = (string) ( $intent['error']['type'] ?? '' );

			if ( 'resource_missing' === $error_code || 'invalid_request_error' === $error_type ) {
				return $fail( 'failed', __( 'We could not find that payment. If you were charged, contact the site owner before paying again.', 'wp-sell-services' ) );
			}

			return $fail( 'processing', __( 'We could not confirm your payment just yet. It is safe to wait here; do not pay again.', 'wp-sell-services' ) );
		}

		$status = (string) ( $intent['status'] ?? '' );

		if ( 'succeeded' !== $status ) {
			// process_payment() already separates a decline from an unfinished
			// authentication and carries the buyer-facing reason.
			$checked = $this->process_payment( $payment_intent_id );

			return $fail(
				'processing' === $status ? 'processing' : 'failed',
				(string) ( $checked['error'] ?? __( 'Your payment was not completed.', 'wp-sell-services' ) )
			);
		}

		// Already settled — by the webhook, or by an earlier visit to this URL.
		$existing = $this->find_order_by_transaction( $payment_intent_id );

		if ( $existing > 0 ) {
			return array(
				'status'   => 'paid',
				'order_id' => $existing,
				'message'  => '',
			);
		}

		// Not settled yet: run the same handler the webhook runs.
		$this->handle_payment_succeeded( $intent );

		$order_id = $this->find_order_by_transaction( $payment_intent_id );

		if ( $order_id > 0 ) {
			return array(
				'status'   => 'paid',
				'order_id' => $order_id,
				'message'  => '',
			);
		}

		// Charged, but no order yet. Never tell the buyer to pay again.
		wpss_log( "Stripe return: {$payment_intent_id} succeeded but no order resolved yet; leaving it to the webhook.", 'warning' );

		return $fail( 'processing', __( 'Your payment went through and we are preparing your order.', 'wp-sell-services' ) );
	}

	/**
	 * Find an order already settled against a transaction id.
	 *
	 * @since 1.4.0
	 *
	 * @param string $transaction_id Gateway transaction id (PaymentIntent id).
	 * @param string $charge_id      Optional charge id; matched too, so an order
	 *                               stamped either way is found.
	 * @return int Oldest matching order ID, or 0.
	 */
	private function find_order_by_transaction( string $transaction_id, string $charge_id = '' ): int {
		$rows = ( new \WPSellServices\Database\Repositories\OrderRepository() )->get_by_transaction_ids( array( $transaction_id, $charge_id ) );

		return empty( $rows ) ? 0 : (int) $rows[0]->id;
	}

	/**
	 * Handle payment succeeded webhook.
	 *
	 * @param array $payment_intent Payment intent data.
	 * @return array
	 */
	private function handle_payment_succeeded( array $payment_intent ): array {
		$metadata = $payment_intent['metadata'] ?? array();

		// Not ours unless it carries this site's mark or already paid one of
		// our orders. Checked before either path: Path 1 would mark a local
		// order paid from a foreign order_id, Path 2 would refund the charge.
		if ( ! $this->is_own_intent( (array) $metadata ) && 0 === $this->find_order_by_transaction( (string) $payment_intent['id'], (string) ( $payment_intent['latest_charge'] ?? '' ) ) ) {
			return array(
				'success' => true,
				'message' => 'Not a payment this site created; ignored.',
			);
		}

		// The browser confirm stamps order_id on the intent only AFTER settle,
		// so a webhook that races it carries no order_id yet while the order
		// already exists. Looking the intent (and its charge) up first keeps
		// that race on Path 1; without it Path 2 created a second order for
		// the same charge.
		if ( empty( $metadata['order_id'] ) ) {
			$existing = $this->find_order_by_transaction( (string) $payment_intent['id'], (string) ( $payment_intent['latest_charge'] ?? '' ) );

			if ( $existing > 0 ) {
				$metadata['order_id'] = $existing;
			}
		}

		// Path 1: Order already created via AJAX — just confirm payment.
		if ( ! empty( $metadata['order_id'] ) ) {
			// A wrong amount is given back, as browser confirm does; a write that failed is sent again.
			return $this->settle_webhook_payment(
				(int) $metadata['order_id'],
				(string) $payment_intent['id'],
				$this->parse_amount( (int) ( $payment_intent['amount_received'] ?? $payment_intent['amount'] ?? 0 ), (string) ( $payment_intent['currency'] ?? wpss_get_order( (int) $metadata['order_id'] )->currency ?? wpss_get_currency() ) ),
				(string) ( $payment_intent['currency'] ?? '' )
			);
		}

		// Path 2: no order yet - the webhook beat the browser, or the browser
		// never came back. Build it exactly as checkout does: priced on the
		// server from the intent's own metadata, refused unless the charge
		// matches, one order per charge. This used to create the order itself
		// from the charged amount, which already includes tax, so the tax was
		// added twice and add-ons and Express were lost - whenever the webhook
		// won the race with the browser.
		if ( ! empty( $metadata['customer_id'] ) ) {
			$settle = ( new \WPSellServices\Checkout\CheckoutIntentService() )->settle_from_metadata(
				'stripe',
				(string) $payment_intent['id'],
				$this->parse_amount( (int) ( $payment_intent['amount_received'] ?? $payment_intent['amount'] ), $payment_intent['currency'] ?? wpss_get_currency() ),
				strtoupper( $payment_intent['currency'] ?? wpss_get_currency() ),
				(array) $metadata,
				(int) $metadata['customer_id']
			);

			if ( ! empty( $settle['success'] ) ) {
				$ids = ! empty( $settle['order_ids'] ) ? array_map( 'intval', (array) $settle['order_ids'] ) : array( (int) ( $settle['order_id'] ?? 0 ) );

				// Store the order id(s) back on the intent for later deliveries.
				$this->api_request(
					"payment_intents/{$payment_intent['id']}",
					array( 'metadata' => count( $ids ) > 1 ? array( 'order_ids' => implode( ',', $ids ) ) : array( 'order_id' => $ids[0] ) )
				);

				wpss_log( 'Webhook recovery: settled order(s) ' . implode( ',', $ids ) . " for Stripe payment {$payment_intent['id']}.", 'info' );

				return array(
					'success' => true,
					'message' => 'Order recovered via webhook.',
				);
			}

			wpss_log( "Webhook recovery FAILED for Stripe payment {$payment_intent['id']}: " . ( $settle['error'] ?? 'unknown' ), 'error' );

			// Same as the browser path: a charge that cannot become an order is
			// given back. Only if the refund fails too is the event left
			// unprocessed, so Stripe retries it (Basecamp 10375174172).
			$refunded = $this->refund_unsettled_charge( (string) $payment_intent['id'] );

			return array(
				'success' => false,
				'message' => $refunded ? 'Order creation failed in webhook recovery; the charge was refunded.' : 'Order creation and refund both failed in webhook recovery.',
				'retry'   => ! $refunded,
			);
		}

		// No metadata to work with — log and move on.
		wpss_log( "Stripe webhook: payment_intent.succeeded with no actionable metadata. PI: {$payment_intent['id']}", 'warning' );

		return array(
			'success' => true,
			'message' => 'Payment noted, no order action taken.',
		);
	}

	/**
	 * Handle payment failed webhook.
	 *
	 * @param array $payment_intent Payment intent data.
	 * @return array
	 */
	private function handle_payment_failed( array $payment_intent ): array {
		// Log failure for debugging.
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'Stripe payment failed: ' . wp_json_encode( $payment_intent ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		return array(
			'success' => true,
			'message' => 'Payment failure logged.',
		);
	}

	/**
	 * Handle refund webhook.
	 *
	 * @param array $charge Charge data.
	 * @return array
	 */
	private function handle_refund( array $charge ): array {
		$payment_intent_id = (string) ( $charge['payment_intent'] ?? '' );

		if ( '' === $payment_intent_id ) {
			return array(
				'success' => true,
				'message' => 'Refund had no payment intent to resolve.',
			);
		}

		// Stripe reports refunds in minor units, so convert with the currency's
		// real precision rather than dividing by 100 - wrong for JPY and KWD.
		// amount_refunded is the RUNNING total on the charge, hence cumulative.
		$currency = strtoupper( (string) ( $charge['currency'] ?? '' ) );
		$refunded = wpss_amount_from_minor_units( (int) ( $charge['amount_refunded'] ?? 0 ), $currency );

		if ( $refunded <= 0 ) {
			return array(
				'success' => true,
				'message' => 'Refund amount was zero.',
			);
		}

		$refunds   = (array) ( $charge['refunds']['data'] ?? array() );
		$refund_id = (string) ( $refunds[0]['id'] ?? '' );

		// Through the ONE listener that owns rail-side refunds. A charge event names no gig, so the
		// listener books the new money only where it is unambiguous and otherwise parks it for an
		// admin; a refund this plugin sent is already recorded and adds nothing.
		do_action(
			'wpss_gateway_refund_received',
			'stripe',
			$payment_intent_id,
			$refunded,
			array(
				'cumulative' => true,
				'charge_id'  => (string) ( $charge['id'] ?? '' ),
				'refund_id'  => $refund_id,
				'currency'   => $currency,
			)
		);

		/**
		 * Fires when a Stripe refund is processed.
		 *
		 * @param string $payment_intent_id Payment intent ID.
		 * @param array  $charge            Charge data.
		 */
		do_action( 'wpss_stripe_refund_processed', $payment_intent_id, $charge );

		return array(
			'success' => true,
			'message' => 'Refund handed to the order workflow.',
		);
	}

	/**
	 * Register settings.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			'wpss_stripe_settings',
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Sanitize the settings array before persisting.
	 *
	 * Type-driven: checkbox→'1'/'', text/password/email/url/textarea→
	 * sanitize_text_field, number→clamp to min/max, select→whitelist
	 * against options. Unknown keys dropped to defeat hidden-field
	 * tampering.
	 *
	 * @param mixed $value Raw input from the options form.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( $value ): array {
		$value = is_array( $value ) ? $value : array();
		$out   = array();

		foreach ( $this->get_settings_fields() as $key => $field ) {
			$raw = $value[ $key ] ?? '';
			switch ( $field['type'] ?? 'text' ) {
				case 'checkbox':
					$out[ $key ] = '1' === (string) $raw ? '1' : '';
					break;
				case 'select':
					$opts        = is_array( $field['options'] ?? null ) ? array_keys( $field['options'] ) : array();
					$raw         = sanitize_text_field( wp_unslash( (string) $raw ) );
					$out[ $key ] = $opts && ! in_array( $raw, $opts, true ) ? ( $field['default'] ?? '' ) : $raw;
					break;
				case 'textarea':
					$out[ $key ] = sanitize_textarea_field( wp_unslash( (string) $raw ) );
					break;
				case 'email':
					$out[ $key ] = sanitize_email( wp_unslash( (string) $raw ) );
					break;
				case 'url':
					$out[ $key ] = esc_url_raw( wp_unslash( (string) $raw ) );
					break;
				case 'number':
					$num = '' === $raw ? 0.0 : (float) $raw;
					if ( isset( $field['min'] ) && $num < (float) $field['min'] ) {
						$num = (float) $field['min'];
					}
					if ( isset( $field['max'] ) && $num > (float) $field['max'] ) {
						$num = (float) $field['max'];
					}
					$out[ $key ] = (string) $num;
					break;
				case 'password':
					$raw = sanitize_text_field( wp_unslash( (string) $raw ) );
					// Masked secret fields submit empty to mean "keep the
					// saved value" (Basecamp #9985175367).
					if ( '' === $raw ) {
						$saved       = get_option( self::OPTION_NAME, array() );
						$out[ $key ] = (string) ( is_array( $saved ) ? ( $saved[ $key ] ?? '' ) : '' );
					} else {
						$out[ $key ] = $raw;
					}
					break;
				case 'text':
				default:
					$out[ $key ] = sanitize_text_field( wp_unslash( (string) $raw ) );
			}
		}

		return $this->check_keys(
			$out,
			(array) get_option( self::OPTION_NAME, array() ),
			array(
				'test' => array( 'test_secret_key', 'test_publishable_key' ),
				'live' => array( 'live_secret_key', 'live_publishable_key' ),
			),
			static fn( array $s, string $mode ): ?bool => self::probe_keys(
				'https://api.stripe.com/v1/balance',
				array(
					'method'  => 'GET',
					'headers' => array( 'Authorization' => 'Bearer ' . $s[ $mode . '_secret_key' ] ),
				)
			)
		);
	}

	/**
	 * Render settings fields for the consolidated Gateways tab.
	 *
	 * Called via wpss_gateway_settings_stripe action from Pro.php.
	 *
	 * @return void
	 */
	public function render_settings_fields(): void {
		$fields = $this->get_settings_fields();
		?>
		<table class="form-table">
			<?php foreach ( $fields as $key => $field ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $field['label'] ); ?></th>
					<td>
						<?php $this->render_field( $key, $field ); ?>
						<?php if ( ! empty( $field['description'] ) ) : ?>
							<p class="description"><?php echo esc_html( $field['description'] ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</table>
		<?php $this->render_key_status( $this->settings ); ?>

		<div class="wpss-gateway-setup-guide" style="margin-top: 20px; padding: 15px; background: #f0f6fc; border: 1px solid #c8d8e6; border-radius: 4px;">
			<h3 style="margin-top: 0;"><?php esc_html_e( 'Stripe setup guide', 'wp-sell-services' ); ?></h3>

			<p><strong><?php esc_html_e( 'Step 1: Get your API keys', 'wp-sell-services' ); ?></strong></p>
			<ol style="margin-left: 20px;">
				<li><?php esc_html_e( 'Go to your Stripe Dashboard → Developers → API keys', 'wp-sell-services' ); ?></li>
				<li><?php esc_html_e( 'Copy your publishable key and secret key', 'wp-sell-services' ); ?></li>
				<li><?php esc_html_e( 'For testing, use the Test mode keys (starting with pk_test_ and sk_test_)', 'wp-sell-services' ); ?></li>
			</ol>

			<p><strong><?php esc_html_e( 'Step 2: Configure webhook', 'wp-sell-services' ); ?></strong></p>
			<ol style="margin-left: 20px;">
				<li><?php esc_html_e( 'Go to your Stripe Dashboard → Developers → Webhooks', 'wp-sell-services' ); ?></li>
				<li><?php esc_html_e( 'Click "Add endpoint" and enter this URL:', 'wp-sell-services' ); ?>
					<br><code style="display: inline-block; margin: 5px 0; padding: 4px 8px; background: #fff;"><?php echo esc_html( wpss_get_payment_callback_url( 'stripe' ) ); ?></code>
				</li>
				<li><?php esc_html_e( 'Select the following events to listen for:', 'wp-sell-services' ); ?>
					<ul style="margin: 5px 0 5px 20px; list-style: disc;">
						<li><code>payment_intent.succeeded</code></li>
						<li><code>payment_intent.payment_failed</code></li>
						<li><code>charge.refunded</code></li>
						<li><code>charge.dispute.created</code></li>
						<li><code>charge.dispute.closed</code></li>
					</ul>
				</li>
				<li><?php esc_html_e( 'After creating the endpoint, copy the "Signing secret" (starts with whsec_) and paste it in the Webhook Secret field above.', 'wp-sell-services' ); ?></li>
			</ol>

			<?php
			// Tell the owner whether the steps above actually worked. Following
			// them correctly and following them incorrectly looked identical
			// until a real buyer's order failed to appear.
			$wpss_health = $this->get_webhook_health();
			$wpss_colors = array(
				'healthy'  => array( '#eef7ee', '#46b450' ),
				'untested' => array( '#fff8e5', '#dba617' ),
				'missing'  => array( '#fcf0f1', '#d63638' ),
			);
			$wpss_style  = $wpss_colors[ $wpss_health['state'] ] ?? $wpss_colors['missing'];
			$wpss_labels = array(
				'healthy'  => __( 'Webhook is receiving events', 'wp-sell-services' ),
				'untested' => __( 'Webhook not confirmed yet', 'wp-sell-services' ),
				'missing'  => __( 'Webhook not set up', 'wp-sell-services' ),
			);
			?>
			<p style="margin: 10px 0 0; padding: 10px 12px; background: <?php echo esc_attr( $wpss_style[0] ); ?>; border-left: 4px solid <?php echo esc_attr( $wpss_style[1] ); ?>;">
				<strong><?php echo esc_html( $wpss_labels[ $wpss_health['state'] ] ?? '' ); ?></strong><br>
				<?php echo esc_html( $wpss_health['message'] ); ?>
			</p>

			<p><strong><?php esc_html_e( 'Step 3: Required permissions (for restricted API keys)', 'wp-sell-services' ); ?></strong></p>
			<p style="margin-left: 20px; margin-bottom: 5px;">
				<?php esc_html_e( 'If you use a restricted API key instead of a standard (unrestricted) key, enable these Core resource permissions in your Stripe Dashboard:', 'wp-sell-services' ); ?>
			</p>
			<table style="margin: 5px 0 0 20px; border-collapse: collapse; width: auto;">
				<thead>
					<tr>
						<th style="text-align: left; padding: 6px 12px; border: 1px solid #ddd; background: #f6f7f7;"><?php esc_html_e( 'Resource', 'wp-sell-services' ); ?></th>
						<th style="text-align: center; padding: 6px 12px; border: 1px solid #ddd; background: #f6f7f7;"><?php esc_html_e( 'Read', 'wp-sell-services' ); ?></th>
						<th style="text-align: center; padding: 6px 12px; border: 1px solid #ddd; background: #f6f7f7;"><?php esc_html_e( 'Write', 'wp-sell-services' ); ?></th>
						<th style="text-align: left; padding: 6px 12px; border: 1px solid #ddd; background: #f6f7f7;"><?php esc_html_e( 'Used for', 'wp-sell-services' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><strong><?php esc_html_e( 'Payment Intents', 'wp-sell-services' ); ?></strong></td>
						<td style="padding: 6px 12px; border: 1px solid #ddd; text-align: center;">&#10003;</td>
						<td style="padding: 6px 12px; border: 1px solid #ddd; text-align: center;">&#10003;</td>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><?php esc_html_e( 'Create and retrieve payment intents', 'wp-sell-services' ); ?></td>
					</tr>
					<tr>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><strong><?php esc_html_e( 'Charges and refunds', 'wp-sell-services' ); ?></strong></td>
						<td style="padding: 6px 12px; border: 1px solid #ddd; text-align: center;">&#10003;</td>
						<td style="padding: 6px 12px; border: 1px solid #ddd; text-align: center;">&#10003;</td>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><?php esc_html_e( 'Process charge webhooks and create refunds', 'wp-sell-services' ); ?></td>
					</tr>
					<tr>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><strong><?php esc_html_e( 'Payment methods', 'wp-sell-services' ); ?></strong></td>
						<td style="padding: 6px 12px; border: 1px solid #ddd; text-align: center;">&#10003;</td>
						<td style="padding: 6px 12px; border: 1px solid #ddd; text-align: center;"></td>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><?php esc_html_e( 'Required by automatic payment methods', 'wp-sell-services' ); ?></td>
					</tr>
				</tbody>
			</table>
			<p style="margin: 10px 0 0 20px; color: #646970;">
				<?php esc_html_e( 'Standard (unrestricted) API keys include all permissions by default. Webhook signature verification uses the Signing Secret — no additional API key permission is needed.', 'wp-sell-services' ); ?>
			</p>
			<p style="margin: 5px 0 0 20px;">
				<a href="https://docs.stripe.com/keys#limit-access" target="_blank" rel="noopener"><?php esc_html_e( 'Stripe documentation: Restricted keys &rarr;', 'wp-sell-services' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Render a settings field.
	 *
	 * @param string $key   Field key.
	 * @param array  $field Field config.
	 * @return void
	 */
	private function render_field( string $key, array $field ): void {
		$value   = $this->settings[ $key ] ?? ( $field['default'] ?? '' );
		$name    = self::OPTION_NAME . "[{$key}]";
		$step    = $field['step'] ?? '1';
		$min_val = $field['min'] ?? '';
		$max_val = $field['max'] ?? '';

		switch ( $field['type'] ) {
			case 'checkbox':
				?>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $value, '1' ); ?>>
					<?php echo esc_html( $field['label'] ); ?>
				</label>
				<?php
				break;

			case 'password':
				// Masked secret field — never echoes the stored value into
				// HTML; empty submission means "keep saved" (Basecamp
				// #9985175367). Rendered by Settings::render_secret_field().
				do_action(
					'wpss_render_secret_field',
					array(
						'option_name' => self::OPTION_NAME,
						'field'       => $key,
						'label'       => $field['label'],
					)
				);
				break;

			case 'number':
				?>
				<input type="number" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" step="<?php echo esc_attr( $step ); ?>" <?php echo '' !== $min_val ? 'min="' . esc_attr( $min_val ) . '"' : ''; ?> <?php echo '' !== $max_val ? 'max="' . esc_attr( $max_val ) . '"' : ''; ?>>
				<?php
				break;

			default:
				?>
				<input type="text" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text">
				<?php
		}
	}

	/**
	 * Get gateway settings.
	 *
	 * @return array
	 */
	private function get_settings(): array {
		$settings = get_option( self::OPTION_NAME, array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Check if required keys are configured.
	 *
	 * @return bool
	 */
	private function has_required_keys(): bool {
		if ( $this->is_test_mode() ) {
			return ! empty( $this->settings['test_secret_key'] ) && ! empty( $this->settings['test_publishable_key'] );
		}

		return ! empty( $this->settings['live_secret_key'] ) && ! empty( $this->settings['live_publishable_key'] );
	}

	/**
	 * Check if test mode is enabled.
	 *
	 * @return bool
	 */
	public function is_test_mode(): bool {
		return ! empty( $this->settings['test_mode'] );
	}

	/**
	 * Get secret key.
	 *
	 * @return string
	 */
	private function get_secret_key(): string {
		return $this->is_test_mode()
			? ( $this->settings['test_secret_key'] ?? '' )
			: ( $this->settings['live_secret_key'] ?? '' );
	}

	/**
	 * Billing defaults for the Stripe Address Element, from the saved profile.
	 *
	 * Shaped for Stripe's `defaultValues`, so a returning buyer sees their
	 * address already filled and only has to enter card details. `complete`
	 * tells the client whether the address block can start collapsed.
	 *
	 * Reads WooCommerce-compatible user meta, so on a Woo site — or any other
	 * Wbcom product that captured an address — this is already populated and
	 * the buyer never types it twice.
	 *
	 * @since 1.2.3
	 *
	 * @return array{complete:bool, name:string, address:array<string,string>}
	 */
	private function get_billing_defaults(): array {
		$empty = array(
			'complete' => false,
			'name'     => '',
			'address'  => array(),
		);

		if ( ! is_user_logged_in() ) {
			return $empty;
		}

		$billing = wpss_get_billing_address( get_current_user_id() );

		if ( empty( $billing ) ) {
			return $empty;
		}

		$name = trim( ( $billing['billing_first_name'] ?? '' ) . ' ' . ( $billing['billing_last_name'] ?? '' ) );

		return array(
			'complete' => wpss_is_billing_address_complete( $billing ),
			'name'     => $name,
			'address'  => array(
				'line1'       => $billing['billing_address_1'] ?? '',
				'line2'       => $billing['billing_address_2'] ?? '',
				'city'        => $billing['billing_city'] ?? '',
				'state'       => $billing['billing_state'] ?? '',
				'postal_code' => $billing['billing_postcode'] ?? '',
				'country'     => $billing['billing_country'] ?? '',
			),
		);
	}

	/**
	 * Get publishable key.
	 *
	 * @return string
	 */
	private function get_publishable_key(): string {
		return $this->is_test_mode()
			? ( $this->settings['test_publishable_key'] ?? '' )
			: ( $this->settings['live_publishable_key'] ?? '' );
	}

	/**
	 * Make Stripe API request.
	 *
	 * @param string $endpoint        API endpoint.
	 * @param array  $data            Request data.
	 * @param string $method          HTTP method.
	 * @param string $idempotency_key Optional Idempotency-Key, so a retried POST cannot move money twice.
	 * @return array
	 */
	private function api_request( string $endpoint, array $data = array(), string $method = 'POST', string $idempotency_key = '' ): array {
		$url = 'https://api.stripe.com/v1/' . $endpoint;

		$args = array(
			'method'  => $method,
			'headers' => array(
				'Authorization'  => 'Bearer ' . $this->get_secret_key(),
				'Stripe-Version' => wpss_stripe_api_version(),
				'Content-Type'   => 'application/x-www-form-urlencoded',
			),
			'timeout' => 30,
		);

		if ( '' !== $idempotency_key ) {
			$args['headers']['Idempotency-Key'] = $idempotency_key;
		}

		if ( 'POST' === $method && ! empty( $data ) ) {
			$args['body'] = $this->build_request_body( $data );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return array(
				'error' => array(
					'message' => $response->get_error_message(),
				),
			);
		}

		$body        = json_decode( wp_remote_retrieve_body( $response ), true );
		$status_code = (int) wp_remote_retrieve_response_code( $response );

		if ( is_array( $body ) && ! empty( $body ) ) {
			// Stripe returned a JSON response — if it contains an error key the
			// callers already handle it, so return as-is regardless of status code.
			return $body;
		}

		// Non-2xx with no parseable JSON body — surface the HTTP error.
		if ( $status_code < 200 || $status_code >= 300 ) {
			$response_message = wp_remote_retrieve_response_message( $response );

			return array(
				'error' => array(
					'message' => sprintf(
						/* translators: 1: HTTP status code, 2: HTTP status message. */
						__( 'Stripe API request failed (HTTP %1$d: %2$s).', 'wp-sell-services' ),
						$status_code,
						$response_message ? $response_message : __( 'Unknown error', 'wp-sell-services' )
					),
				),
			);
		}

		// 2xx but empty/invalid body — should not happen, treat as error.
		return array(
			'error' => array(
				'message' => __( 'Stripe returned an empty or invalid response.', 'wp-sell-services' ),
			),
		);
	}

	/**
	 * Build request body for Stripe API.
	 *
	 * @param array  $data   Data to encode.
	 * @param string $prefix Key prefix.
	 * @return string
	 */
	private function build_request_body( array $data, string $prefix = '' ): string {
		$result = array();

		foreach ( $data as $key => $value ) {
			$full_key = $prefix ? "{$prefix}[{$key}]" : $key;

			if ( is_array( $value ) ) {
				$result[] = $this->build_request_body( $value, $full_key );
			} else {
				$result[] = rawurlencode( $full_key ) . '=' . rawurlencode( (string) $value );
			}
		}

		return implode( '&', array_filter( $result ) );
	}

	/**
	 * Format amount for Stripe (convert to smallest currency unit).
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return int
	 */
	private function format_amount( float $amount, string $currency ): int {
		// Delegates to the canonical converter. This used to carry its own copy of
		// the zero-decimal list and assume two decimals for everything else, so
		// three-decimal currencies (BHD/KWD/TND) were charged 10x wrong.
		return wpss_amount_to_minor_units( $amount, $currency );
	}

	/**
	 * Parse amount from Stripe (convert from smallest currency unit).
	 *
	 * @param int    $amount   Amount in smallest unit.
	 * @param string $currency Currency code.
	 * @return float
	 */
	private function parse_amount( int $amount, string $currency ): float {
		// Inverse of format_amount(); same canonical, currency-aware conversion.
		return wpss_amount_from_minor_units( $amount, $currency );
	}

	/**
	 * {@inheritdoc}
	 *
	 * Creates a Stripe PaymentIntent and returns its client secret.
	 */
	public function rest_create_intent( \WPSellServices\Checkout\CheckoutIntent $intent, array $request ) {
		// The resolved intent's metadata carries what the confirm leg needs to
		// re-price the same purchase - service, package, quantity, add-ons -
		// and the order it pays, so a succeeded charge can be matched back.
		$result = $this->create_payment( (float) $intent->amount, (string) $intent->currency, (array) $intent->metadata );

		if ( empty( $result['success'] ) ) {
			return new WP_Error( 'stripe_error', $result['error'] ?? __( 'Failed to create payment intent.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		return new WP_REST_Response(
			array(
				'gateway'           => 'stripe',
				'client_secret'     => $result['client_secret'],
				'payment_intent_id' => $result['id'],
			),
			201
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * Verifies the PaymentIntent and settles the order it pays, or creates the order for a new purchase.
	 */
	public function rest_confirm_payment( array $params ) {
		$payment_id = (string) ( $params['payment_id'] ?? '' );
		$pay_order  = (int) ( $params['pay_order'] ?? 0 );

		// For existing orders (pay_order), verify the payment without creating a new
		// WPSS order. confirm_payment() creates an order internally, so we use
		// process_payment() for the verify-only path.
		if ( $pay_order ) {
			$order = wpss_get_order( $pay_order );

			// Who may pay is PaymentController::confirm_payment()'s one rule; here only the
			// order's own checks: it exists, is unpaid, and the payment's metadata names it.
			if ( ! $order ) {
				return new WP_Error( 'rest_order_not_found', __( 'Order not found.', 'wp-sell-services' ), array( 'status' => 404 ) );
			}

			// Idempotency: never re-process an order that is already paid.
			if ( 'paid' === (string) ( $order->payment_status ?? '' ) ) {
				return new WP_REST_Response(
					array(
						'gateway'      => 'stripe',
						'order_id'     => $pay_order,
						'order_number' => $order->order_number,
						'status'       => 'paid',
					)
				);
			}

			$payment = $this->process_payment( $payment_id );

			if ( empty( $payment['success'] ) ) {
				return new WP_Error( 'stripe_confirm_error', $payment['error'] ?? __( 'Payment confirmation failed.', 'wp-sell-services' ), array( 'status' => 400 ) );
			}

			// The payment names the member who started it and the order it was
			// started for. Amount and reuse alone let a member confirm someone
			// else's paid, not yet settled payment of the same price against
			// their own order.
			$meta = (array) ( $payment['metadata'] ?? array() );

			if ( (int) ( $meta['customer_id'] ?? 0 ) !== (int) $order->customer_id || (int) ( $meta['order_id'] ?? 0 ) !== $pay_order ) {
				return new WP_Error( 'wpss_payment_not_for_order', __( 'This payment was not made for this order.', 'wp-sell-services' ), array( 'status' => 409 ) );
			}

			$settled = $this->settle_pay_order( $order, 'stripe', $payment_id, (float) ( $payment['amount'] ?? 0 ), (string) ( $payment['currency'] ?? '' ), (int) ( $meta['customer_id'] ?? 0 ) );

			// The charge is captured and cannot pay this order (cancelled or repriced since
			// the intent, phase locked, spent elsewhere): give it back. The payment was
			// proved to be this member's for this order above, so it is theirs to refund;
			// a charge that already paid an order is left alone by refund_unsettled().
			if ( is_wp_error( $settled ) ) {
				if ( \WPSellServices\Checkout\CheckoutIntentService::PAYMENT_NOT_YOURS !== $settled->get_error_code() ) {
					$this->refund_unsettled_charge( $payment_id );
				}

				return $settled;
			}

			$order = wpss_get_order( $pay_order );

			return new WP_REST_Response(
				array(
					'gateway'      => 'stripe',
					'order_id'     => $pay_order,
					'order_number' => $order ? $order->order_number : '',
					'status'       => 'paid',
				)
			);
		}

		// New order: verify + create order via gateway.
		$result = $this->confirm_payment(
			array(
				'payment_intent_id' => $payment_id,
			)
		);

		if ( empty( $result['success'] ) ) {
			$not_yours = \WPSellServices\Checkout\CheckoutIntentService::PAYMENT_NOT_YOURS === ( $result['code'] ?? '' );

			return new WP_Error( $not_yours ? $result['code'] : 'stripe_confirm_error', $result['error'] ?? __( 'Payment confirmation failed.', 'wp-sell-services' ), array( 'status' => $not_yours ? 403 : 400 ) );
		}

		return new WP_REST_Response(
			array(
				'gateway'      => 'stripe',
				'order_id'     => (int) $result['order_id'],
				'order_number' => $result['order_number'] ?? '',
				'status'       => 'paid',
			)
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_settings_card(): ?array {
		return array(
			'title'        => __( 'Stripe', 'wp-sell-services' ),
			'description'  => __( 'Accept credit card payments via Stripe.', 'wp-sell-services' ),
			'option_group' => 'wpss_stripe_settings',
			'order'        => 10,
			'test_mode'    => $this->is_test_mode(),
		);
	}
}
