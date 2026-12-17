<?php
/**
 * PayPal Payment Gateway
 *
 * @package WPSellServices\Integrations\PayPal
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Integrations\PayPal;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Integrations\Gateways\AbstractPaymentGateway;
use WPSellServices\Assets\ScriptRegistry;
use WP_Error;
use WP_REST_Response;

/**
 * PayPal payment gateway implementation using PayPal REST API.
 *
 * @since 1.0.0
 */
class PayPalGateway extends AbstractPaymentGateway {

	/**
	 * Features, read through supports().
	 *
	 * @var string[]
	 */
	protected array $supports = array( 'verified_confirmation' );

	/**
	 * Gateway ID.
	 */
	private const GATEWAY_ID = 'paypal';

	/**
	 * Settings option name.
	 */
	private const OPTION_NAME = 'wpss_paypal_settings';

	/**
	 * API endpoints.
	 */
	private const SANDBOX_API_URL = 'https://api-m.sandbox.paypal.com';
	private const LIVE_API_URL    = 'https://api-m.paypal.com';

	/**
	 * Gateway settings.
	 *
	 * @var array
	 */
	private array $settings;

	/**
	 * Access token.
	 *
	 * @var string|null
	 */
	private ?string $access_token = null;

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
		return __( 'PayPal', 'wp-sell-services' );
	}

	/**
	 * Get gateway description.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Pay securely using PayPal or credit/debit card.', 'wp-sell-services' );
	}

	/**
	 * Check if gateway is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return ! empty( $this->settings['enabled'] ) && $this->has_required_credentials() && ! $this->keys_rejected( $this->settings );
	}

	/**
	 * Check if gateway supports the given currency.
	 *
	 * @param string $currency Currency code.
	 * @return bool
	 */
	public function supports_currency( string $currency ): bool {
		$supported = array(
			'AUD',
			'BRL',
			'CAD',
			'CNY',
			'CZK',
			'DKK',
			'EUR',
			'HKD',
			'HUF',
			'ILS',
			'JPY',
			'MYR',
			'MXN',
			'TWD',
			'NZD',
			'NOK',
			'PHP',
			'PLN',
			'GBP',
			'RUB',
			'SGD',
			'SEK',
			'CHF',
			'THB',
			'USD',
		);

		return in_array( strtoupper( $currency ), $supported, true );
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
		add_action( 'wpss_gateway_settings_paypal', array( $this, 'render_settings_fields' ) );

		// Handle webhook.
		add_action( 'wpss_payment_callback_paypal', array( $this, 'handle_webhook_callback' ) );

		// Handle return from PayPal.
		add_action( 'wp_ajax_wpss_paypal_capture', array( $this, 'ajax_capture_order' ) );

		// AJAX handlers.
		add_action( 'wp_ajax_wpss_paypal_create_order', array( $this, 'ajax_create_order' ) );

		// Enqueue scripts.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
	}

	/**
	 * Create a PayPal order.
	 *
	 * @param float  $amount   Amount to charge.
	 * @param string $currency Currency code.
	 * @param array  $metadata Additional metadata.
	 * @return array Order data.
	 */
	public function create_payment( float $amount, string $currency, array $metadata = array() ): array {
		$value = $this->amount_value( $amount, $currency );
		if ( null === $value ) {
			return array(
				'success' => false,
				'error'   => $this->whole_amount_error( $currency ),
			);
		}

		$order_data = array(
			'intent'         => 'CAPTURE',
			'purchase_units' => array(
				array(
					'amount'      => array(
						'currency_code' => strtoupper( $currency ),
						'value'         => $value,
					),
					'description' => $metadata['description'] ?? __( 'Service purchase', 'wp-sell-services' ),
					// custom_id is capped at 127 chars by PayPal; the description
					// has its own field and would push a cart or add-on list over.
					'custom_id'   => wp_json_encode( array_diff_key( $metadata, array( 'description' => 1 ) ) ),
					// This site's mark, read back by is_own_order(). In the
					// invoice number because custom_id is full: it holds 127
					// characters and already carries the order's details.
					// PayPal wants the number unique per payment.
					'invoice_id'  => $this->invoice_prefix() . strtoupper( wp_generate_password( 12, false, false ) ),
				),
			),
			'payment_source' => array(
				'paypal' => array(
					'experience_context' => array(
						'payment_method_preference' => 'IMMEDIATE_PAYMENT_REQUIRED',
						'brand_name'                => wpss_get_platform_name(),
						'locale'                    => str_replace( '_', '-', get_locale() ),
						'landing_page'              => 'LOGIN',
						'user_action'               => 'PAY_NOW',
						'return_url'                => add_query_arg(
							array(
								'action' => 'wpss_paypal_capture',
								'nonce'  => wp_create_nonce( 'wpss_paypal_capture' ),
							),
							admin_url( 'admin-ajax.php' )
						),
						'cancel_url'                => add_query_arg( 'step', 'cancelled', wpss_get_page_url( 'checkout' ) ),
					),
				),
			),
		);

		$response = $this->api_request( 'v2/checkout/orders', $order_data );

		if ( isset( $response['error'] ) ) {
			return array(
				'success' => false,
				'error'   => $response['error']['message'] ?? __( 'Failed to create PayPal order.', 'wp-sell-services' ),
			);
		}

		// Find approval URL.
		$approval_url = '';
		foreach ( $response['links'] ?? array() as $link ) {
			if ( 'payer-action' === $link['rel'] ) {
				$approval_url = $link['href'];
				break;
			}
		}

		return array(
			'success'      => true,
			'id'           => $response['id'],
			'status'       => $response['status'],
			'approval_url' => $approval_url,
		);
	}

	/**
	 * An amount as PayPal's API wants it: the currency's own decimals, and none at
	 * all for the currencies PayPal takes only in whole units (JPY, HUF, TWD),
	 * which PayPal refuses with DECIMAL_PRECISION when sent "1000.00".
	 *
	 * @param float  $amount   Amount in major units.
	 * @param string $currency Currency code.
	 * @return string|null The value, or null when the amount has a fraction PayPal cannot take.
	 */
	private function amount_value( float $amount, string $currency ): ?string {
		$currency = strtoupper( $currency );
		$decimals = in_array( $currency, array( 'HUF', 'JPY', 'TWD' ), true ) ? 0 : wpss_get_currency_decimals( $currency );

		// Rounding a HUF 1234.50 total to 1235 would charge a figure the order does not hold.
		if ( 0 === $decimals && ! wpss_amounts_match( round( $amount ), $amount, $currency ) ) { // not-money: checks a 0-decimal amount is whole, changes nothing
			return null;
		}

		return number_format( $amount, $decimals, '.', '' );
	}

	/**
	 * Why an amount with a fraction cannot go to PayPal in a whole-unit currency.
	 *
	 * @param string $currency Currency code.
	 * @return string
	 */
	private function whole_amount_error( string $currency ): string {
		/* translators: %s: currency code, e.g. HUF */
		return sprintf( __( 'PayPal takes only whole amounts in %s, and this amount has a fraction.', 'wp-sell-services' ), strtoupper( $currency ) );
	}

	/**
	 * Process (capture) a payment.
	 *
	 * @param string $payment_id PayPal order ID.
	 * @return array Payment result.
	 */
	public function process_payment( string $payment_id ): array {
		// Ours, or not captured. Here, in the capture itself, so every caller
		// gets it - the website return, the webhook-less REST confirm, the
		// pay-order confirm - and before any money moves. The check used to
		// live in one caller, and the REST pay-order route captured a payment
		// another site had started (Basecamp 10379479185).
		$order = $this->api_request( "v2/checkout/orders/{$payment_id}", array(), 'GET' );

		if ( isset( $order['error'] ) || ! $this->is_own_order( (string) ( $order['purchase_units'][0]['invoice_id'] ?? '' ) ) ) {
			return array(
				'success' => false,
				'error'   => __( 'This payment was not made on this site.', 'wp-sell-services' ),
			);
		}

		$response = $this->api_request( "v2/checkout/orders/{$payment_id}/capture", array() );

		if ( isset( $response['error'] ) ) {
			// PayPal's own text ("semantically incorrect, or failed business
			// validation") is for the owner's log, not the buyer's screen.
			$issue = (string) ( $response['error']['details']['details'][0]['issue'] ?? '' );
			wpss_log( sprintf( 'PayPal capture of %s refused (%s): %s', $payment_id, '' !== $issue ? $issue : 'no issue code', (string) ( $response['error']['message'] ?? 'unknown' ) ), 'warning' );

			// Already captured (a retry, a double click, the webhook first): the
			// money was taken, so carry on with the captured order instead of
			// telling the buyer they were not charged. settle() returns the
			// existing order if one was already made.
			if ( 'ORDER_ALREADY_CAPTURED' === $issue ) {
				$response = $this->api_request( "v2/checkout/orders/{$payment_id}", array(), 'GET' );
			}

			if ( isset( $response['error'] ) ) {
				// Only a refusal PayPal names moved no money. A timeout or an
				// unknown error may have captured, so do not say "not charged"
				// (Basecamp 10375174837).
				$declined = in_array( $issue, array( 'INSTRUMENT_DECLINED', 'PAYER_ACTION_REQUIRED', 'PAYER_CANNOT_PAY', 'TRANSACTION_REFUSED', 'PAYEE_NOT_ENABLED_FOR_CARD_PROCESSING' ), true );

				return array(
					'success' => false,
					'error'   => $declined
						? __( 'PayPal could not complete this payment and you have not been charged. Please try again or choose another payment method.', 'wp-sell-services' )
						: __( 'We could not confirm this PayPal payment. Check My Orders before paying again; if nothing is there, try again or choose another payment method.', 'wp-sell-services' ),
				);
			}
		}

		$status = $response['status'] ?? '';

		if ( 'COMPLETED' === $status ) {
			$capture = $response['purchase_units'][0]['payments']['captures'][0] ?? array();

			return array(
				'success'        => true,
				'transaction_id' => $capture['id'] ?? $response['id'],
				'status'         => 'completed',
				'amount'         => (float) ( $capture['amount']['value'] ?? 0 ),
				'currency'       => $capture['amount']['currency_code'] ?? wpss_get_currency(),
				'payer_email'    => $response['payer']['email_address'] ?? '',
			);
		}

		return array(
			'success' => false,
			'status'  => strtolower( $status ),
			'error'   => __( 'Payment was not completed.', 'wp-sell-services' ),
		);
	}

	/**
	 * Process a refund.
	 *
	 * @param string     $transaction_id Original capture/transaction ID.
	 * @param float|null $amount         Refund amount (null for full refund).
	 * @param string     $reason         Refund reason.
	 * @return array Refund result.
	 */
	public function process_refund( string $transaction_id, ?float $amount = null, string $reason = '' ): array {
		$data = array();

		if ( null !== $amount ) {
			// Get original transaction to determine currency.
			$capture  = $this->api_request( "v2/payments/captures/{$transaction_id}", array(), 'GET' );
			$currency = $capture['amount']['currency_code'] ?? wpss_get_currency();
			$value    = $this->amount_value( $amount, $currency );
			if ( null === $value ) {
				return array(
					'success' => false,
					'error'   => $this->whole_amount_error( $currency ),
				);
			}

			$data['amount'] = array(
				'value'         => $value,
				'currency_code' => $currency,
			);
		}

		if ( $reason ) {
			$data['note_to_payer'] = substr( $reason, 0, 255 );
		}

		$response = $this->api_request( "v2/payments/captures/{$transaction_id}/refund", $data );

		if ( isset( $response['error'] ) ) {
			return array(
				'success' => false,
				'error'   => $response['error']['message'] ?? __( 'Refund failed', 'wp-sell-services' ),
			);
		}

		return array(
			'success'        => true,
			'manual'         => false,
			'refund_id'      => $response['id'],
			'transaction_id' => (string) $response['id'],
			'status'         => strtolower( $response['status'] ?? 'completed' ),
			'message'        => '',
			'amount'         => (float) ( $response['amount']['value'] ?? $amount ),
		);
	}

	/**
	 * Handle webhook callback.
	 *
	 * @param array $payload Webhook payload.
	 * @return array Processing result.
	 */
	public function handle_webhook( array $payload ): array {
		$event_type = $payload['event_type'] ?? '';
		$resource   = $payload['resource'] ?? array();

		switch ( $event_type ) {
			case 'CHECKOUT.ORDER.APPROVED':
				return $this->handle_order_approved( $resource );

			case 'PAYMENT.CAPTURE.COMPLETED':
				return $this->handle_capture_completed( $resource );

			case 'PAYMENT.CAPTURE.REFUNDED':
				return $this->handle_refund_completed( $resource );

			// A lost dispute: PayPal sends it as a refund resource pointing at the capture, with its own id.
			case 'PAYMENT.CAPTURE.REVERSED':
				wpss_log( sprintf( 'paypal chargeback lost: reversal %s on a capture; recording it as a refund.', (string) ( $resource['id'] ?? '' ) ), 'warning' );

				return $this->handle_refund_completed( $resource );

			// A dispute (a bank chargeback or a PayPal claim) opened on a capture: tell the owner, mark the order.
			case 'CUSTOMER.DISPUTE.CREATED':
				return $this->report_opened_dispute(
					(string) ( $resource['disputed_transactions'][0]['seller_transaction_id'] ?? '' ),
					(float) ( $resource['dispute_amount']['value'] ?? 0 ),
					(string) ( $resource['dispute_amount']['currency_code'] ?? '' ),
					(string) ( $resource['dispute_id'] ?? '' ),
					(int) strtotime( (string) ( $resource['seller_response_due_date'] ?? '' ) )
				);

			// Resolved: the mark clears. A loss arrives separately as PAYMENT.CAPTURE.REVERSED (above).
			case 'CUSTOMER.DISPUTE.RESOLVED':
				$outcomes = array(
					'RESOLVED_SELLER_FAVOUR' => 'won',
					'RESOLVED_BUYER_FAVOUR'  => 'lost',
				);

				return $this->report_closed_dispute(
					(string) ( $resource['disputed_transactions'][0]['seller_transaction_id'] ?? '' ),
					(string) ( $resource['dispute_id'] ?? '' ),
					$outcomes[ (string) ( $resource['dispute_outcome']['outcome_code'] ?? '' ) ] ?? 'closed'
				);

			default:
				return array(
					'success' => true,
					'message' => 'Event type not handled.',
				);
		}
	}

	/**
	 * Handle webhook callback via URL.
	 *
	 * @return void
	 */
	public function handle_webhook_callback(): void {
		$payload = file_get_contents( 'php://input' );

		// Verify webhook signature if configured.
		$webhook_id = $this->settings['webhook_id'] ?? '';

		if ( ! $webhook_id ) {
			status_header( 500 );
			echo wp_json_encode( array( 'error' => 'Webhook ID not configured' ) );
			exit;
		}

		$verified = $this->verify_webhook_signature( $payload );

		if ( ! $verified ) {
			status_header( 401 );
			echo wp_json_encode( array( 'error' => 'Invalid signature' ) );
			exit;
		}

		$event    = json_decode( $payload, true );
		$event_id = $event['id'] ?? '';

		// Prevent webhook replay attacks.
		if ( $event_id && get_transient( 'wpss_paypal_event_' . $event_id ) ) {
			status_header( 200 );
			echo wp_json_encode( array( 'message' => 'Already processed' ) );
			exit;
		}

		// A capture that could not be applied answers 500 and stays unmarked, so PayPal sends it again.
		$this->respond_to_webhook( $this->handle_webhook( $event ), $event_id ? 'wpss_paypal_event_' . $event_id : '' );
	}

	/**
	 * Verify webhook signature.
	 *
	 * @param string $payload Raw payload.
	 * @return bool
	 */
	private function verify_webhook_signature( string $payload ): bool {
		$webhook_id = $this->settings['webhook_id'] ?? '';

		if ( ! $webhook_id ) {
			return false;
		}

		// Required PayPal signature headers — reject if any are missing.
		$auth_algo         = isset( $_SERVER['HTTP_PAYPAL_AUTH_ALGO'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_PAYPAL_AUTH_ALGO'] ) ) : '';
		$cert_url          = isset( $_SERVER['HTTP_PAYPAL_CERT_URL'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_PAYPAL_CERT_URL'] ) ) : '';
		$transmission_id   = isset( $_SERVER['HTTP_PAYPAL_TRANSMISSION_ID'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_PAYPAL_TRANSMISSION_ID'] ) ) : '';
		$transmission_sig  = isset( $_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG'] ) ) : '';
		$transmission_time = isset( $_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME'] ) ) : '';

		if ( ! $auth_algo || ! $cert_url || ! $transmission_id || ! $transmission_sig || ! $transmission_time ) {
			return false;
		}

		$verification_data = array(
			'auth_algo'         => $auth_algo,
			'cert_url'          => $cert_url,
			'transmission_id'   => $transmission_id,
			'transmission_sig'  => $transmission_sig,
			'transmission_time' => $transmission_time,
			'webhook_id'        => $webhook_id,
			'webhook_event'     => json_decode( $payload, true ),
		);

		$response = $this->api_request( 'v1/notifications/verify-webhook-signature', $verification_data );

		return 'SUCCESS' === ( $response['verification_status'] ?? '' );
	}

	/**
	 * Get gateway settings fields.
	 *
	 * @return array Settings fields configuration.
	 */
	public function get_settings_fields(): array {
		return array(
			'enabled'               => array(
				'type'        => 'checkbox',
				'label'       => __( 'Enable PayPal', 'wp-sell-services' ),
				'description' => __( 'Enable PayPal payment gateway.', 'wp-sell-services' ),
			),
			'sandbox_mode'          => array(
				'type'        => 'checkbox',
				'label'       => __( 'Sandbox mode', 'wp-sell-services' ),
				'description' => __( 'Use PayPal sandbox for testing.', 'wp-sell-services' ),
			),
			'sandbox_client_id'     => array(
				'type'        => 'text',
				'label'       => __( 'Sandbox client ID', 'wp-sell-services' ),
				'description' => __( 'PayPal sandbox app client ID.', 'wp-sell-services' ),
			),
			'sandbox_client_secret' => array(
				'type'        => 'password',
				'label'       => __( 'Sandbox client secret', 'wp-sell-services' ),
				'description' => __( 'PayPal sandbox app client secret.', 'wp-sell-services' ),
			),
			'live_client_id'        => array(
				'type'        => 'text',
				'label'       => __( 'Live client ID', 'wp-sell-services' ),
				'description' => __( 'PayPal live app client ID.', 'wp-sell-services' ),
			),
			'live_client_secret'    => array(
				'type'        => 'password',
				'label'       => __( 'Live client secret', 'wp-sell-services' ),
				'description' => __( 'PayPal live app client secret.', 'wp-sell-services' ),
			),
			'webhook_id'            => array(
				'type'        => 'text',
				'label'       => __( 'Webhook ID', 'wp-sell-services' ),
				'description' => __( 'PayPal webhook ID for signature verification.', 'wp-sell-services' ),
			),
			'pass_fees_to_buyer'    => array(
				'type'        => 'checkbox',
				'label'       => __( 'Pass gateway fees to buyer', 'wp-sell-services' ),
				'description' => __( 'Add gateway processing fees to the buyer\'s total instead of deducting from vendor earnings.', 'wp-sell-services' ),
			),
			'gateway_fee_percent'   => array(
				'type'        => 'number',
				'label'       => __( 'Gateway fee (%)', 'wp-sell-services' ),
				'description' => __( 'Percentage fee charged by PayPal (default: 2.9% for US domestic).', 'wp-sell-services' ),
				'default'     => '2.9',
				'step'        => '0.01',
				'min'         => '0',
				'max'         => '10',
			),
			'gateway_fee_fixed'     => array(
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

		$client_id = $this->get_client_id();

		ob_start();
		?>
		<div class="wpss-paypal-payment" data-gateway="paypal" data-wpss-own-submit="1" data-client-id="<?php echo esc_attr( $client_id ); ?>">
			<div id="wpss-paypal-button-container"></div>
			<div id="wpss-paypal-error" class="wpss-payment-error" style="display: none;"></div>
			<input type="hidden" name="paypal_order_id" id="wpss-paypal-order-id">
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

		$client_id = $this->get_client_id();
		// The SDK charges one currency per page load: a pay-order page pays the order in its own.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only lookup of the page's order.
		$pay_order = isset( $_GET['pay_order'] ) ? wpss_get_order( absint( $_GET['pay_order'] ) ) : null;
		$currency  = strtoupper( (string) ( $pay_order->currency ?? '' ) ) ?: wpss_get_currency();

		wp_enqueue_script(
			'paypal-sdk',
			add_query_arg(
				array(
					'client-id' => $client_id,
					'currency'  => $currency,
					'intent'    => 'capture',
				),
				'https://www.paypal.com/sdk/js'
			),
			array(),
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
			true
		);

		ScriptRegistry::enqueue(
			'wpss-paypal',
			'assets/js/paypal.js',
			array( 'paypal-sdk', 'jquery' )
		);

		wp_localize_script(
			'wpss-paypal',
			'wpssPayPal',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wpss_paypal' ),
				'i18n'    => array(
					'processing'    => __( 'Processing...', 'wp-sell-services' ),
					'error'         => __( 'An error occurred. Please try again.', 'wp-sell-services' ),
					'invalidAmount' => __( 'Invalid payment amount.', 'wp-sell-services' ),
					'createFailed'  => __( 'Failed to create PayPal order.', 'wp-sell-services' ),
					'captureFailed' => __( 'Payment capture failed.', 'wp-sell-services' ),
					'cancelled'     => __( 'Payment cancelled.', 'wp-sell-services' ),
				),
			)
		);
	}

	/**
	 * REST: Create PayPal order (called by PaymentController).
	 *
	 * The amount comes from CheckoutIntentService, never from $params.
	 *
	 * @param array $params Validated request params (service_id, package_id, pay_order).
	 * @return array Result array.
	 */
	public function create_order( array $params ): array {
		$intent = ( new \WPSellServices\Checkout\CheckoutIntentService() )->resolve( $params );

		if ( is_wp_error( $intent ) ) {
			return array(
				'success' => false,
				'error'   => $intent->get_error_message(),
			);
		}

		$metadata = $this->paypal_metadata( $intent );

		// custom_id holds at most 127 characters, too few for add-on quantities,
		// options and text. The full selection waits in a transient keyed by the
		// PayPal order for capture; if it is gone by then, capture re-prices from
		// the compact addon_ids and settle() refuses a charge that no longer
		// matches, so nothing is ever charged for what was not bought.
		$selection = (string) ( $metadata['addon_sel'] ?? '' );
		unset( $metadata['addon_sel'] );

		$result = $this->create_payment( $intent->amount, $intent->currency, $metadata );

		if ( '' !== $selection && ! empty( $result['id'] ) ) {
			set_transient( 'wpss_pp_sel_' . sanitize_key( (string) $result['id'] ), $selection, DAY_IN_SECONDS );
		}

		return $result;
	}

	/**
	 * REST: Capture PayPal order and create service order (called by PaymentController).
	 *
	 * @param array $params Validated request params (paypal_order_id).
	 * @return array Result array.
	 */
	public function capture_order( array $params ): array {
		return $this->capture_and_settle( sanitize_text_field( $params['paypal_order_id'] ?? '' ) );
	}

	/**
	 * Metadata for a PayPal order: the intent's own plus what capture needs to
	 * re-resolve the same intent on the return leg, where the checkout form is
	 * gone and the PayPal token is all that comes back.
	 *
	 * @since 1.7.1
	 *
	 * @param \WPSellServices\Checkout\CheckoutIntent $intent Resolved intent.
	 * @return array<string,mixed>
	 */
	private function paypal_metadata( \WPSellServices\Checkout\CheckoutIntent $intent ): array {
		$metadata = $intent->metadata;

		// addon_ids / addon_sel come from the intent's own metadata
		// (CheckoutIntentService::selection_metadata()).

		// The intent names its own receipt line; the gateway never looks the product up.
		$metadata['description'] = $metadata['description'] ?? __( 'Payment', 'wp-sell-services' );

		return $metadata;
	}

	/**
	 * Resolve the intent a PayPal order was created for, capture it, verify the
	 * captured amount is the intent's amount, and settle.
	 *
	 * One path for the AJAX return leg and the REST confirm. The intent is
	 * resolved BEFORE capture so a stale cart, a paid order or a foreign buyer
	 * refuses with nothing to refund; a captured amount that is not the
	 * intent's is refunded and logged. Before this the capture leg rebuilt the
	 * order from the gateway figure (subtotal = amount - addons) with no tax
	 * and no amount check (Basecamp 10264284228).
	 *
	 * @since 1.7.1
	 *
	 * @param string $paypal_order_id PayPal order (token) ID.
	 * @return array<string,mixed> settle() result, or { success:false, error:string }.
	 */
	private function capture_and_settle( string $paypal_order_id ): array {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{5,64}$/', $paypal_order_id ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Invalid PayPal order.', 'wp-sell-services' ),
			);
		}

		$order_details = $this->api_request( "v2/checkout/orders/{$paypal_order_id}", array(), 'GET' );
		$metadata      = json_decode( (string) ( $order_details['purchase_units'][0]['custom_id'] ?? '' ), true ) ?: array();
		$buyer_id      = (int) ( $metadata['customer_id'] ?? 0 );

		// A signed-in buyer settling someone else's PayPal order gets the shared refusal and log line.
		$refusal = \WPSellServices\Checkout\CheckoutIntentService::foreign_charge( $buyer_id, get_current_user_id(), self::GATEWAY_ID, $paypal_order_id );
		if ( $refusal ) {
			return $refusal;
		}

		$checkout = new \WPSellServices\Checkout\CheckoutIntentService();
		$intent   = $checkout->resolve(
			array(
				'pay_order'         => (int) ( $metadata['order_id'] ?? 0 ),
				'is_multi_checkout' => ! empty( $metadata['is_multi_checkout'] ),
				'service_id'        => (int) ( $metadata['service_id'] ?? 0 ),
				'package_id'        => (int) ( $metadata['package_id'] ?? 0 ),
				'quantity'          => max( 1, (int) ( $metadata['quantity'] ?? 1 ) ),
				'addon_sel'         => (string) get_transient( 'wpss_pp_sel_' . sanitize_key( $paypal_order_id ) ),
				'addon_ids'         => (string) ( $metadata['addon_ids'] ?? '' ),
			),
			$buyer_id
		);

		if ( is_wp_error( $intent ) ) {
			return array(
				'success' => false,
				'error'   => $intent->get_error_message(),
			);
		}

		$payment = $this->process_payment( $paypal_order_id );

		if ( empty( $payment['success'] ) ) {
			return array(
				'success' => false,
				'error'   => $payment['error'] ?? __( 'Payment capture failed.', 'wp-sell-services' ),
			);
		}

		$txn = (string) $payment['transaction_id'];

		if ( strtoupper( (string) $payment['currency'] ) !== strtoupper( $intent->currency )
			|| ! wpss_amounts_match( (float) $payment['amount'], $intent->amount, $intent->currency ) ) {
			wpss_log( sprintf( 'PayPal capture %s took %s %s but the checkout intent is %s %s. Refunding.', $txn, $payment['currency'], $payment['amount'], $intent->currency, $intent->amount ), 'error' );
			$checkout->refund_unsettled( 'paypal', $txn, fn(): bool => ! empty( $this->process_refund( $txn )['success'] ) );

			return array(
				'success' => false,
				'error'   => __( 'The paid amount does not match the order total.', 'wp-sell-services' ),
			);
		}

		$settle = $checkout->settle( $intent, 'paypal', $txn, (float) $payment['amount'], (string) $payment['currency'], $buyer_id );

		if ( empty( $settle['success'] ) ) {
			$refunded = false;
			$asked    = $checkout->refund_unsettled(
				'paypal',
				$txn,
				function () use ( $txn, &$refunded ): bool {
					$refunded = ! empty( $this->process_refund( $txn )['success'] );

					return $refunded;
				}
			);

			if ( $asked && ! $refunded ) {
				wpss_log( "CRITICAL: PayPal capture {$txn} succeeded but order creation AND refund both failed. Manual intervention required.", 'error' );
			}
		}

		return $settle;
	}

	/**
	 * AJAX: Create PayPal order.
	 *
	 * @return void
	 */
	public function ajax_create_order(): void {
		// The PayPal nonce, or the fresh checkout nonce after the guest account step.
		if ( ! wpss_verify_gateway_nonce( array( 'wpss_paypal' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'wp-sell-services' ) ), 403 );
		}

		// A disabled gateway does not start new money. Refunds and webhooks
		// stay registered for historical orders; this does not.
		wpss_gateway_require_enabled( $this );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please sign in to continue.', 'wp-sell-services' ) ) );
			return; // Explicit return for defensive coding.
		}

		// Remember any billing the buyer entered or corrected at checkout, so
		// their NEXT checkout prefills and collapses to a one-line summary
		// instead of asking for the same address again. The billing block is
		// ours, not the gateway's, so every gateway completing a checkout has
		// to persist it — Stripe did, PayPal and offline did not, so only
		// Stripe buyers ever built up a saved address.
		//
		// Saved HERE and not in ajax_capture_order(): capture runs on the
		// return leg from PayPal, which is a GET carrying only the PayPal
		// token, so the billing fields are long gone by then. This handler is
		// the one that receives the submitted checkout form.
		//
		// Deliberately after the nonce check, rather than from one shared
		// pre-dispatch hook across the checkout actions: running before each
		// gateway verifies its own nonce would let a forged cross-site POST
		// overwrite a logged-in buyer's saved address.
		//
		// Nonce was verified by check_ajax_referer() above.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		wpss_save_billing_from_request( $_POST );

		// Pricing + routing (single / multi-cart / pay-order) is resolved once,
		// server-side, by CheckoutIntentService - the same call Stripe makes,
		// so the two rails charge the same number for the same checkout.
		$result = $this->create_order( \WPSellServices\Checkout\CheckoutIntentService::request_from_post( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.

		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( array( 'message' => $result['error'] ) );
		}
	}

	/**
	 * AJAX: Capture PayPal order.
	 *
	 * @return void
	 */
	public function ajax_capture_order(): void {
		// Handle both GET (return URL) and POST (AJAX).
		$paypal_order_id = sanitize_text_field( wp_unslash( $_REQUEST['token'] ?? $_REQUEST['paypal_order_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// No enabled check: the buyer has already paid, so finishing must work even if the
		// owner switched the gateway off mid-payment (Basecamp 10550988413).

		if ( ! wpss_verify_gateway_nonce( array( 'wpss_paypal_capture', 'wpss_paypal' ) ) ) {
			$this->capture_fail( __( 'Invalid request.', 'wp-sell-services' ) );
		}

		$settle = $this->capture_and_settle( $paypal_order_id );

		if ( empty( $settle['success'] ) ) {
			$this->capture_fail( $settle['error'] ?? __( 'Failed to create order.', 'wp-sell-services' ) );
		}

		if ( ! $this->is_return_leg() ) {
			wp_send_json_success( $settle );
		}

		wp_safe_redirect( $settle['redirect_url'] );
		exit;
	}

	/**
	 * Whether this capture is PayPal sending the buyer's browser back (GET
	 * with ?token=), rather than the checkout script's AJAX call.
	 *
	 * Both arrive on admin-ajax.php, where wp_doing_ajax() is always true, so
	 * it cannot tell them apart: the return leg printed raw JSON at the buyer
	 * instead of redirecting them to their order.
	 *
	 * @since 1.8.0
	 *
	 * @return bool
	 */
	private function is_return_leg(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		return 'get' === $method && isset( $_GET['token'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only; the caller verifies the nonce.
	}

	/**
	 * Fail the capture leg: a JSON error for AJAX, the checkout error step for
	 * the PayPal return redirect.
	 *
	 * @since 1.7.1
	 *
	 * @param string $message Error message.
	 * @return void
	 */
	private function capture_fail( string $message ): void {
		if ( ! $this->is_return_leg() ) {
			wp_send_json_error( array( 'message' => $message ) );
		}

		wp_safe_redirect( add_query_arg( 'step', 'error', wpss_get_page_url( 'checkout' ) ) );
		exit;
	}

	/**
	 * Handle order approved webhook.
	 *
	 * @param array<string, mixed> $resource_data Order resource from the webhook payload.
	 * @return array{success: bool, message: string}
	 */
	private function handle_order_approved( array $resource_data ): array {
		// Order approved, ready to capture - usually handled client-side.
		return array(
			'success' => true,
			'message' => 'Order approved.',
		);
	}

	/**
	 * The start of every invoice number this site gives PayPal.
	 *
	 * @since 1.8.0
	 *
	 * @return string
	 */
	private function invoice_prefix(): string {
		return 'WPSS-' . wpss_payment_site_hash() . '-';
	}

	/**
	 * Whether this site started a PayPal order or capture.
	 *
	 * PayPal sends an account's events to every site that listens on it: a
	 * live site, a staging copy, a second store. Only a payment carrying this
	 * site's invoice prefix is ours. One with another prefix, or with none, is
	 * not acted on. A payment started on 1.7.x and still unfinished at the
	 * moment of updating has none, and the buyer is asked to pay again; the
	 * check runs before the capture, so nothing is charged.
	 *
	 * @since 1.8.0
	 *
	 * @param string $invoice_id invoice_id from the PayPal order, capture or refund.
	 * @return bool
	 */
	private function is_own_order( string $invoice_id ): bool {
		return 0 === strpos( $invoice_id, $this->invoice_prefix() );
	}

	/**
	 * Handle capture completed webhook.
	 *
	 * @param array<string, mixed> $resource_data Capture resource from the webhook payload.
	 * @return array{success: bool, message: string}
	 */
	private function handle_capture_completed( array $resource_data ): array {
		$custom_id = $resource_data['custom_id'] ?? '';
		$metadata  = json_decode( $custom_id, true ) ?: array();

		if ( ! empty( $metadata['order_id'] ) && $this->is_own_order( (string) ( $resource_data['invoice_id'] ?? '' ) ) ) {
			return $this->settle_webhook_payment(
				(int) $metadata['order_id'],
				(string) $resource_data['id'],
				(float) ( $resource_data['amount']['value'] ?? 0 ),
				(string) ( $resource_data['amount']['currency_code'] ?? '' )
			);
		}

		return array(
			'success' => true,
			'message' => 'Capture processed.',
		);
	}

	/**
	 * Handle refund completed webhook.
	 *
	 * @param array<string, mixed> $resource_data Refund resource from the webhook payload.
	 * @return array{success: bool, message: string}
	 */
	private function handle_refund_completed( array $resource_data ): array {
		// The refund resource points back at the capture it reverses through
		// its "up" link; orders were marked paid with that capture id.
		$capture_id = '';

		foreach ( (array) ( $resource_data['links'] ?? array() ) as $link ) {
			if ( 'up' === ( $link['rel'] ?? '' ) && preg_match( '#/captures/([A-Za-z0-9]+)#', (string) ( $link['href'] ?? '' ), $m ) ) {
				$capture_id = $m[1];
				break;
			}
		}

		$metadata = json_decode( (string) ( $resource_data['custom_id'] ?? '' ), true ) ?: array();
		$amount   = (float) ( $resource_data['amount']['value'] ?? 0 );

		// Another site's refund must not name one of our orders by id. Its
		// capture id matches nothing here, so it then resolves to no order.
		if ( ! $this->is_own_order( (string) ( $resource_data['invoice_id'] ?? '' ) ) ) {
			$metadata = array();
		}

		if ( '' === $capture_id && empty( $metadata['order_id'] ) ) {
			return array(
				'success' => true,
				'message' => 'Refund had no capture to resolve.',
			);
		}

		/**
		 * Fires when a refund happened at the payment rail.
		 *
		 * Handled by OrderWorkflowManager::handle_gateway_refund(), which
		 * records it on the order(s) and reverses the vendor's share.
		 *
		 * @since 1.7.1
		 *
		 * @param string $gateway        Gateway slug.
		 * @param string $transaction_id Capture id the order was paid with.
		 * @param float  $amount         Amount of this refund, major units.
		 * @param array  $context        refund_id, currency, order_id.
		 */
		do_action(
			'wpss_gateway_refund_received',
			'paypal',
			$capture_id,
			$amount,
			array(
				'refund_id' => (string) ( $resource_data['id'] ?? '' ),
				'currency'  => (string) ( $resource_data['amount']['currency_code'] ?? '' ),
				'order_id'  => (int) ( $metadata['order_id'] ?? 0 ),
			)
		);

		/**
		 * Fires when a PayPal refund is processed.
		 *
		 * @param string $capture_id Capture ID.
		 * @param array  $resource_data Refund resource.
		 */
		do_action( 'wpss_paypal_refund_processed', $capture_id, $resource_data );

		return array(
			'success' => true,
			'message' => 'Refund processed.',
		);
	}

	/**
	 * Register settings.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			'wpss_paypal_settings',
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
				'test' => array( 'sandbox_client_id', 'sandbox_client_secret' ),
				'live' => array( 'live_client_id', 'live_client_secret' ),
			),
			static function ( array $s, string $mode ): ?bool {
				$pre = 'test' === $mode ? 'sandbox' : 'live';
				return self::probe_keys(
					( 'test' === $mode ? self::SANDBOX_API_URL : self::LIVE_API_URL ) . '/v1/oauth2/token',
					array(
						'method'  => 'POST',
						// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth.
						'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $s[ $pre . '_client_id' ] . ':' . $s[ $pre . '_client_secret' ] ) ),
						'body'    => array( 'grant_type' => 'client_credentials' ),
					)
				);
			}
		);
	}

	/**
	 * Render settings fields for the consolidated Gateways tab.
	 *
	 * Called via wpss_gateway_settings_paypal action from Pro.php.
	 *
	 * @return void
	 */
	public function render_settings_fields(): void {
		$fields = $this->get_settings_fields();
		?>
		<?php $this->render_key_status( $this->settings ); ?>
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

		<div class="wpss-gateway-setup-guide" style="margin-top: 20px; padding: 15px; background: #f0f6fc; border: 1px solid #c8d8e6; border-radius: 4px;">
			<h3 style="margin-top: 0;"><?php esc_html_e( 'PayPal setup guide', 'wp-sell-services' ); ?></h3>

			<p><strong><?php esc_html_e( 'Step 1: Create a REST API app', 'wp-sell-services' ); ?></strong></p>
			<ol style="margin-left: 20px;">
				<li><?php esc_html_e( 'Go to PayPal Developer Dashboard → My Apps & Credentials', 'wp-sell-services' ); ?></li>
				<li><?php esc_html_e( 'Click "Create App" under REST API apps', 'wp-sell-services' ); ?></li>
				<li><?php esc_html_e( 'Copy the client ID and secret from the app details', 'wp-sell-services' ); ?></li>
				<li><?php esc_html_e( 'For testing, switch to "Sandbox" mode to get sandbox credentials', 'wp-sell-services' ); ?></li>
			</ol>

			<p><strong><?php esc_html_e( 'Step 2: Configure webhook', 'wp-sell-services' ); ?></strong></p>
			<ol style="margin-left: 20px;">
				<li><?php esc_html_e( 'In your REST API app, scroll to "Webhooks" and click "Add Webhook"', 'wp-sell-services' ); ?></li>
				<li><?php esc_html_e( 'Enter this URL:', 'wp-sell-services' ); ?>
					<br><code style="display: inline-block; margin: 5px 0; padding: 4px 8px; background: #fff;"><?php echo esc_html( wpss_get_payment_callback_url( 'paypal' ) ); ?></code>
				</li>
				<li><?php esc_html_e( 'Select the following events to subscribe:', 'wp-sell-services' ); ?>
					<ul style="margin: 5px 0 5px 20px; list-style: disc;">
						<li><code>CHECKOUT.ORDER.APPROVED</code></li>
						<li><code>PAYMENT.CAPTURE.COMPLETED</code></li>
						<li><code>PAYMENT.CAPTURE.REFUNDED</code></li>
						<li><code>PAYMENT.CAPTURE.REVERSED</code></li>
						<li><code>CUSTOMER.DISPUTE.CREATED</code></li>
						<li><code>CUSTOMER.DISPUTE.RESOLVED</code></li>
					</ul>
				</li>
				<li><?php esc_html_e( 'After creating the webhook, copy the "Webhook ID" and paste it in the Webhook ID field above.', 'wp-sell-services' ); ?></li>
			</ol>

			<p><strong><?php esc_html_e( 'Step 3: Required API scopes', 'wp-sell-services' ); ?></strong></p>
			<p style="margin-bottom: 5px; margin-left: 20px;">
				<?php esc_html_e( 'Your REST API app needs these scopes enabled. Configure them in the PayPal Developer Dashboard under your app settings:', 'wp-sell-services' ); ?>
			</p>
			<table style="margin: 5px 0 0 20px; border-collapse: collapse; width: auto;">
				<thead>
					<tr>
						<th style="text-align: left; padding: 6px 12px; border: 1px solid #ddd; background: #f6f7f7;"><?php esc_html_e( 'Scope', 'wp-sell-services' ); ?></th>
						<th style="text-align: left; padding: 6px 12px; border: 1px solid #ddd; background: #f6f7f7;"><?php esc_html_e( 'Used for', 'wp-sell-services' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><code style="font-size: 12px;">payments/payment</code></td>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><?php esc_html_e( 'Create checkout orders (orders v2 API)', 'wp-sell-services' ); ?></td>
					</tr>
					<tr>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><code style="font-size: 12px;">payments/payment/authcapture</code></td>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><?php esc_html_e( 'Capture approved payments', 'wp-sell-services' ); ?></td>
					</tr>
					<tr>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><code style="font-size: 12px;">payments/refund</code></td>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><?php esc_html_e( 'Issue full or partial refunds', 'wp-sell-services' ); ?></td>
					</tr>
					<tr>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><code style="font-size: 12px;">payments</code></td>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><?php esc_html_e( 'Read capture details for refund calculations', 'wp-sell-services' ); ?></td>
					</tr>
					<tr>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><code style="font-size: 12px;">webhooks</code></td>
						<td style="padding: 6px 12px; border: 1px solid #ddd;"><?php esc_html_e( 'Verify webhook signatures', 'wp-sell-services' ); ?></td>
					</tr>
				</tbody>
			</table>
			<p style="margin: 10px 0 0 20px; color: #646970;">
				<?php esc_html_e( 'Full scope URIs are prefixed with https://uri.paypal.com/services/. Most scopes are enabled by default for new apps.', 'wp-sell-services' ); ?>
			</p>
			<p style="margin: 5px 0 0 20px;">
				<a href="https://docs.paypal.ai/developer/how-to/apps-scopes-credentials" target="_blank" rel="noopener"><?php esc_html_e( 'PayPal documentation: Apps & scopes &rarr;', 'wp-sell-services' ); ?></a>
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
	 * Check if required credentials are configured.
	 *
	 * @return bool
	 */
	private function has_required_credentials(): bool {
		if ( $this->is_sandbox_mode() ) {
			return ! empty( $this->settings['sandbox_client_id'] ) && ! empty( $this->settings['sandbox_client_secret'] );
		}

		return ! empty( $this->settings['live_client_id'] ) && ! empty( $this->settings['live_client_secret'] );
	}

	/**
	 * Check if sandbox mode is enabled.
	 *
	 * @return bool
	 */
	private function is_sandbox_mode(): bool {
		return ! empty( $this->settings['sandbox_mode'] );
	}

	/**
	 * Sandbox payments are test payments.
	 *
	 * @return bool
	 */
	public function is_test_mode(): bool {
		return $this->is_sandbox_mode();
	}

	/**
	 * Get API base URL.
	 *
	 * @return string
	 */
	private function get_api_url(): string {
		return $this->is_sandbox_mode() ? self::SANDBOX_API_URL : self::LIVE_API_URL;
	}

	/**
	 * Get client ID.
	 *
	 * @return string
	 */
	private function get_client_id(): string {
		return $this->is_sandbox_mode()
			? ( $this->settings['sandbox_client_id'] ?? '' )
			: ( $this->settings['live_client_id'] ?? '' );
	}

	/**
	 * Get client secret.
	 *
	 * @return string
	 */
	private function get_client_secret(): string {
		return $this->is_sandbox_mode()
			? ( $this->settings['sandbox_client_secret'] ?? '' )
			: ( $this->settings['live_client_secret'] ?? '' );
	}

	/**
	 * Get access token.
	 *
	 * @return string|null
	 */
	private function get_access_token(): ?string {
		if ( $this->access_token ) {
			return $this->access_token;
		}

		// Check cached token.
		$cached = get_transient( $this->token_cache_key() );

		if ( $cached ) {
			$this->access_token = $cached;
			return $cached;
		}

		// Request new token.
		$client_id     = $this->get_client_id();
		$client_secret = $this->get_client_secret();

		$response = wp_remote_post(
			$this->get_api_url() . '/v1/oauth2/token',
			array(
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( "{$client_id}:{$client_secret}" ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'    => 'grant_type=client_credentials',
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! empty( $body['access_token'] ) ) {
			$this->access_token = $body['access_token'];
			$expires_in         = (int) ( $body['expires_in'] ?? 3600 ) - 60; // Buffer of 60 seconds.

			set_transient( $this->token_cache_key(), $this->access_token, $expires_in );

			return $this->access_token;
		}

		return null;
	}

	/**
	 * Cache name of the access token for the credentials in use.
	 *
	 * Keyed by mode and client id, so a token minted for other keys (sandbox before live, rotated
	 * or replaced keys) is never sent with these ones.
	 *
	 * @return string
	 */
	private function token_cache_key(): string {
		return 'wpss_paypal_token_' . substr( md5( ( $this->is_sandbox_mode() ? 'sandbox|' : 'live|' ) . $this->get_client_id() ), 0, 12 );
	}

	/**
	 * Make PayPal API request.
	 *
	 * @param string $endpoint API endpoint.
	 * @param array  $data     Request data.
	 * @param string $method   HTTP method.
	 * @param bool   $retried  Whether this is the repeat after a refused token.
	 * @return array
	 */
	private function api_request( string $endpoint, array $data = array(), string $method = 'POST', bool $retried = false ): array {
		$access_token = $this->get_access_token();

		if ( ! $access_token ) {
			return array(
				'error' => array(
					'message' => __( 'Failed to authenticate with PayPal.', 'wp-sell-services' ),
				),
			);
		}

		$url = $this->get_api_url() . '/' . ltrim( $endpoint, '/' );

		$args = array(
			'method'  => $method,
			'headers' => array(
				'Authorization' => 'Bearer ' . $access_token,
				'Content-Type'  => 'application/json',
			),
			'timeout' => 30,
		);

		if ( 'POST' === $method && ! empty( $data ) ) {
			$args['body'] = wp_json_encode( $data );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return array(
				'error' => array(
					'message' => $response->get_error_message(),
				),
			);
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true ) ?: array();
		$code = wp_remote_retrieve_response_code( $response );

		// A token PayPal no longer accepts (revoked, or minted for other keys) is dropped and the
		// call made once more with a fresh one, instead of failing until the cache runs out.
		if ( 401 === $code && ! $retried ) {
			delete_transient( $this->token_cache_key() );
			$this->access_token = null;

			return $this->api_request( $endpoint, $data, $method, true );
		}

		if ( $code >= 400 ) {
			return array(
				'error' => array(
					'message' => $body['message'] ?? $body['details'][0]['description'] ?? $body['error_description'] ?? __( 'PayPal API error.', 'wp-sell-services' ),
					'details' => $body,
				),
			);
		}

		return $body;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Creates a PayPal order and returns its approval URL.
	 */
	public function rest_create_intent( \WPSellServices\Checkout\CheckoutIntent $intent, array $request ) {
		$checkout_request = $request;

		// PayPalGateway::create_order() resolves the request itself and keeps
		// the add-on selection for its capture leg.
		$result = $this->create_order( $checkout_request );

		if ( empty( $result['success'] ) ) {
			return new WP_Error( 'paypal_error', $result['error'] ?? __( 'Failed to create PayPal order.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		return new WP_REST_Response(
			array(
				'gateway'         => 'paypal',
				'paypal_order_id' => $result['id'],
				'approval_url'    => $result['approval_url'],
			),
			201
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * Captures the PayPal payment for a new purchase or an existing order.
	 */
	public function rest_confirm_payment( array $params ) {
		$payment_id = (string) ( $params['payment_id'] ?? '' );
		$service_id = (int) ( $params['service_id'] ?? 0 );
		$package_id = (int) ( $params['package_id'] ?? 0 );
		$pay_order  = (int) ( $params['pay_order'] ?? 0 );

		// Paying an existing order: answer the plain refusals before PayPal is
		// asked for anything.
		if ( $pay_order ) {
			$order = wpss_get_order( $pay_order );

			// Who may pay is PaymentController::confirm_payment()'s one rule.
			if ( ! $order ) {
				return new WP_Error( 'rest_order_not_found', __( 'Order not found.', 'wp-sell-services' ), array( 'status' => 404 ) );
			}

			// Idempotency: never re-process an order that is already paid.
			if ( 'paid' === (string) ( $order->payment_status ?? '' ) ) {
				return new WP_REST_Response(
					array(
						'gateway'      => 'paypal',
						'order_id'     => $pay_order,
						'order_number' => $order->order_number,
						'status'       => 'paid',
					)
				);
			}
		}

		// One capture path for a new purchase and an existing order, the one the
		// website uses. It reads the buyer and the order from the PayPal payment
		// itself, so a payment pays what it was started for and only for the
		// member who started it. This route used to capture whatever PayPal
		// payment it was handed and mark the named order paid.
		$result = $this->capture_order(
			array(
				'paypal_order_id' => $payment_id,
				'service_id'      => $service_id,
				'package_id'      => $package_id,
			)
		);

		// Another member's payment answers 403 with the shared code, as Stripe's confirm does.
		if ( \WPSellServices\Checkout\CheckoutIntentService::PAYMENT_NOT_YOURS === ( $result['code'] ?? '' ) ) {
			return new WP_Error( $result['code'], $result['error'], array( 'status' => 403 ) );
		}

		if ( empty( $result['success'] ) ) {
			return new WP_Error( 'paypal_confirm_error', $result['error'] ?? __( 'Payment capture failed.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		return new WP_REST_Response(
			array(
				'gateway'      => 'paypal',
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
			'title'        => __( 'PayPal', 'wp-sell-services' ),
			'description'  => __( 'Accept payments via PayPal.', 'wp-sell-services' ),
			'option_group' => 'wpss_paypal_settings',
			'order'        => 20,
			'test_mode'    => $this->is_sandbox_mode(),
		);
	}
}
