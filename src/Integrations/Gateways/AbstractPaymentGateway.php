<?php
/**
 * Abstract Payment Gateway
 *
 * Defaults for the parts of PaymentGatewayInterface most gateways do not customise, so a
 * third-party gateway overrides only what it needs. Extend this instead of implementing the
 * interface directly.
 *
 * @package WPSellServices\Integrations\Gateways
 * @since   1.9.0
 */

declare(strict_types=1);

namespace WPSellServices\Integrations\Gateways;

use WPSellServices\Checkout\CheckoutIntent;
use WPSellServices\Integrations\Contracts\PaymentGatewayInterface;
use WP_Error;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for payment gateways.
 *
 * @since 1.9.0
 */
abstract class AbstractPaymentGateway implements PaymentGatewayInterface {

	/**
	 * Does this gateway take sandbox payments (test keys)? Gateways answer through their own public
	 * is_test_mode(); the base class declares none, because an add-on built before 2.1.0 may declare it
	 * private and a public parent method would fatal that add-on on load.
	 *
	 * @since 2.1.0
	 *
	 * @param object $gateway Gateway instance.
	 * @return bool
	 */
	public static function gateway_in_test_mode( object $gateway ): bool {
		return is_callable( array( $gateway, 'is_test_mode' ) ) && (bool) $gateway->is_test_mode();
	}

	/**
	 * Features this gateway has, read through supports().
	 *
	 * - manual_confirmation: the money arrives outside the site and the owner confirms it (Mark as paid,
	 *   buyer proof of payment). Unpaid sub-orders on it are never swept as abandoned.
	 * - redirect_return: the buyer may come back from the provider's page, handled by
	 *   reconcile_redirect_return() when the return URL carries wpss_return=<id>.
	 * - verified_confirmation: confirm and return legs ask the provider whether the money was taken,
	 *   so they may finish a payment after the gateway is switched off.
	 *
	 * @since 2.0.0
	 *
	 * @var string[]
	 */
	protected array $supports = array();

	/**
	 * Whether this gateway has a feature. Callers ask the feature, never the gateway's name.
	 *
	 * @since 2.0.0
	 *
	 * @param string $feature Feature name, see $supports.
	 * @return bool
	 */
	public function supports( string $feature ): bool {
		return in_array( $feature, $this->supports, true );
	}

	/**
	 * Words on the checkout button. "Pay $X" for a gateway that takes the money now.
	 *
	 * @since 2.0.0
	 *
	 * @param float  $total    Payable total.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public function get_checkout_button_label( float $total, string $currency ): string {
		/* translators: %s: formatted total */
		return sprintf( __( 'Pay %s', 'wp-sell-services' ), wp_strip_all_tags( wpss_format_price( $total, $currency ) ) );
	}

	/**
	 * Settle a buyer's return from the provider's page. Gateways that support redirect_return override it.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, string> $query The return URL's query arguments.
	 * @return array{status: string, order_id: int, message: string}
	 */
	public function reconcile_redirect_return( array $query ): array {
		return array(
			'status'   => 'processing',
			'order_id' => 0,
			'message'  => __( 'We are confirming your payment. Please check your orders in a moment, and do not pay again.', 'wp-sell-services' ),
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * Falls back to the `wpss_rest_create_payment_intent` filter, which is how a gateway added
	 * before 1.9.0 handled REST payments.
	 */
	public function rest_create_intent( CheckoutIntent $intent, array $request ) {
		/** This filter is documented in docs/website/developer-guide/hooks-filters.md. */
		$result = apply_filters(
			'wpss_rest_create_payment_intent',
			null,
			$this,
			(float) $intent->amount,
			(string) $intent->currency,
			(int) ( $request['service_id'] ?? 0 ),
			(int) ( $request['package_id'] ?? 0 ),
			(int) ( $request['pay_order'] ?? 0 )
		);

		if ( null !== $result ) {
			return $result;
		}

		return new \WP_Error( 'unsupported_gateway', __( 'This gateway is not supported for REST payments.', 'wp-sell-services' ), array( 'status' => 400 ) );
	}

	/**
	 * {@inheritdoc}
	 *
	 * Falls back to the `wpss_rest_confirm_payment` filter, like rest_create_intent().
	 */
	public function rest_confirm_payment( array $params ) {
		/** This filter is documented in docs/website/developer-guide/hooks-filters.md. */
		$result = apply_filters(
			'wpss_rest_confirm_payment',
			null,
			$this,
			(string) ( $params['payment_id'] ?? '' ),
			(int) ( $params['service_id'] ?? 0 ),
			(int) ( $params['package_id'] ?? 0 ),
			(int) ( $params['pay_order'] ?? 0 )
		);

		if ( null !== $result ) {
			return $result;
		}

		return new \WP_Error( 'unsupported_gateway', __( 'This gateway does not support REST confirmation.', 'wp-sell-services' ), array( 'status' => 400 ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_settings_card(): ?array {
		return array(
			'title'        => $this->get_name(),
			'description'  => $this->get_description(),
			'option_group' => 'wpss_' . $this->get_id() . '_settings',
			'order'        => 50,
		);
	}

	/**
	 * Mark an existing order paid from a verified gateway payment.
	 *
	 * Through the same settle() the website checkout uses, not a second copy of
	 * its checks: it compares amount and currency, and holds the per-payment
	 * lock while asking whether this payment has already paid an order. The
	 * copy that lived here checked the amount and nothing else, so one payment
	 * confirmed every equal-priced order the buyer had (Basecamp 10375173905).
	 *
	 * @since 1.8.0
	 *
	 * @param object $order          The order to pay; its owner is already checked.
	 * @param string $gateway_id     Gateway slug.
	 * @param string $transaction_id Verified gateway payment id.
	 * @param float  $amount         Verified paid amount.
	 * @param string $currency       Verified paid currency.
	 * @param int    $charged_buyer  Member the gateway's stored metadata says started the payment.
	 * @return true|\WP_Error
	 */
	protected function settle_pay_order( object $order, string $gateway_id, string $transaction_id, float $amount, string $currency, int $charged_buyer ) {
		$checkout = new \WPSellServices\Checkout\CheckoutIntentService();
		$intent   = $checkout->resolve( array( 'pay_order' => (int) $order->id ), (int) $order->customer_id );

		if ( is_wp_error( $intent ) ) {
			return new \WP_Error( $intent->get_error_code(), $intent->get_error_message(), array( 'status' => 400 ) );
		}

		$settle = $checkout->settle( $intent, $gateway_id, $transaction_id, $amount, $currency, $charged_buyer );

		if ( \WPSellServices\Checkout\CheckoutIntentService::PAYMENT_NOT_YOURS === ( $settle['code'] ?? '' ) ) {
			return new \WP_Error( $settle['code'], $settle['error'], array( 'status' => 403 ) );
		}

		if ( empty( $settle['success'] ) ) {
			return new \WP_Error( 'rest_amount_mismatch', $settle['error'] ?? __( 'The paid amount does not match the order total.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		// settle() answers a payment it has seen before with the order(s) that
		// payment already paid. If this order is not one of them, the payment is spent.
		if ( ! in_array( (int) $order->id, array_map( 'intval', (array) ( $settle['order_ids'] ?? array( $settle['order_id'] ?? 0 ) ) ), true ) ) {
			return new \WP_Error( 'wpss_payment_already_used', __( 'This payment has already been used for another order.', 'wp-sell-services' ), array( 'status' => 409 ) );
		}

		return true;
	}

	/**
	 * Open the order a manual payment will settle: the buyer's existing order (pay_order), put on this
	 * rail, or a new pending-payment order for one service.
	 *
	 * The one pending-order writer for the checkout form and the app (Basecamp 10551488242). Out-of-band
	 * rails settle later, so the order remembers which one it waits on: the admin confirmation box and
	 * the buyer's proof upload key off payment_method (Basecamp 10208094640).
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, mixed> $request Checkout request: pay_order, or service_id, package_id, quantity, add-ons.
	 * @return object|WP_Error The order.
	 */
	public function open_pending_order( array $request ) {
		$pay_order = absint( $request['pay_order'] ?? 0 );

		$changed = $this->price_changed( $request );
		if ( $changed ) {
			return $changed;
		}

		if ( ! $pay_order ) {
			return $this->create_service_order(
				absint( $request['service_id'] ?? 0 ),
				absint( $request['package_id'] ?? 0 ),
				max( 1, absint( $request['quantity'] ?? 1 ) ),
				\WPSellServices\Checkout\CheckoutIntentService::request_selection( $request ),
				$this->get_id()
			);
		}

		$order = wpss_get_order( $pay_order );

		if ( ! $order || (int) $order->customer_id !== get_current_user_id() ) {
			return new WP_Error( 'wpss_invalid_order', __( 'Invalid order.', 'wp-sell-services' ), array( 'status' => 403 ) );
		}

		$refusal = wpss_get_order_payment_refusal( $order );
		if ( '' !== $refusal ) {
			return new WP_Error( 'wpss_order_not_payable', $refusal, array( 'status' => 409 ) );
		}

		if ( ! wpss_record_pending_payment_method( $pay_order, $this->get_id() ) ) {
			return new WP_Error( 'wpss_payment_method_not_recorded', __( 'Could not record the payment method on this order.', 'wp-sell-services' ), array( 'status' => 500 ) );
		}

		return wpss_get_order( $pay_order );
	}

	/**
	 * The page showed a total the server no longer prices (a rate changed behind an open checkout): the
	 * refusal, so a pay-later order is never placed at a total the buyer did not see. Null when it matches
	 * or the page sent none. The same check as the paid-now rails (CheckoutIntentService::resolve()).
	 *
	 * @since 2.1.0
	 *
	 * @param array<string, mixed> $request Checkout request with expected_total.
	 * @return WP_Error|null
	 */
	private function price_changed( array $request ): ?WP_Error {
		if ( null === ( $request['expected_total'] ?? null ) ) {
			return null;
		}
		$intent = ( new \WPSellServices\Checkout\CheckoutIntentService() )->resolve( $request + array( 'pay_order' => 0 ), get_current_user_id() );

		return is_wp_error( $intent ) && 'wpss_price_changed' === $intent->get_error_code() ? $intent : null;
	}

	/**
	 * Open one pending-payment order per line of the buyer's cart, on this rail, and empty the cart.
	 *
	 * The cart checkout's writer for every rail that is paid later (Offline, a third-party bank
	 * transfer): the same standing rule, cart reader and order limits as a single purchase, with the
	 * limit applied to the basket as a whole, the number the buyer was shown.
	 *
	 * @since 2.0.0 Lifted from OfflineGateway so every pay-later gateway has it.
	 *
	 * @param int        $customer_id    Buyer.
	 * @param float|null $expected_total The total the page showed; null = not checked.
	 * @return int[]|WP_Error Created order ids.
	 */
	public function open_pending_cart_orders( int $customer_id, ?float $expected_total = null ) {
		return wpss_with_buyer_lock( $customer_id, fn() => $this->write_pending_cart_orders( $customer_id, $expected_total ) );
	}

	/**
	 * Body of open_pending_cart_orders(), run while holding the buyer's lock.
	 *
	 * @since 2.1.1
	 *
	 * @param int        $customer_id    Buyer.
	 * @param float|null $expected_total The total the page showed; null = not checked.
	 * @return int[]|WP_Error Order ids.
	 */
	private function write_pending_cart_orders( int $customer_id, ?float $expected_total ) {
		$standing = wpss_account_status_block( $customer_id );
		if ( $standing ) {
			return $standing;
		}

		$changed = $this->price_changed(
			array(
				'is_multi_checkout' => true,
				'expected_total'    => $expected_total,
			)
		);
		if ( $changed ) {
			return $changed;
		}

		// The one cart reader: it drops services the seller paused or deleted.
		$cart = wpss_get_user_cart( $customer_id );

		if ( empty( $cart ) ) {
			$made = wpss_just_ordered( $customer_id, 'cart' );

			return $made ? $made : new WP_Error( 'wpss_empty_cart', __( 'Your cart is empty.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		// A maximum limits one transaction, so three $9 rows under a $10 cap are refused like one $11 order.
		// Priced now, tax included, like resolve(): the cart keeps the total from when the line was added.
		$total = 0.0;
		foreach ( $cart as $row ) {
			$line   = \WPSellServices\Checkout\CheckoutIntentService::price_service_line( (int) ( $row['service_id'] ?? 0 ), (int) ( $row['package_id'] ?? 0 ), max( 1, (int) ( $row['quantity'] ?? 1 ) ), $row['addons'] ?? array(), $customer_id );
			$total += (float) ( is_wp_error( $line ) ? ( $row['total'] ?? 0 ) : $line['total'] );
		}

		$limit_error = wpss_check_order_limits( $total, $this->get_id() . '_cart' );

		if ( null !== $limit_error ) {
			return $limit_error;
		}

		// No payment reference exists yet; the placeholder is one every reader knows is not a real one.
		$order_ids = wpss_get_order_provider()->create_orders_from_cart( $cart, $this->get_id(), OfflineGateway::GENERATED_MULTI_PREFIX . wp_generate_uuid4(), $customer_id );

		if ( empty( $order_ids ) ) {
			return new WP_Error( 'wpss_order_failed', __( 'Failed to create orders. Please try again.', 'wp-sell-services' ), array( 'status' => 500 ) );
		}

		delete_user_meta( $customer_id, '_wpss_cart' );

		return wpss_just_ordered( $customer_id, 'cart', array_map( 'intval', $order_ids ) );
	}

	/**
	 * Create a pending-payment order for one service, priced by the one pricer.
	 *
	 * Shared by the checkout form (AJAX) and the app (POST
	 * /payments/create-intent), so both refuse a self-purchase, price the
	 * package, quantity and add-ons the same way, and apply the owner's order
	 * limits. The REST copy created the order with its own flat package price
	 * (Basecamp 10336467402).
	 *
	 * @since 1.8.0
	 * @since 2.0.0 Moved from OfflineGateway to the base, the one pending-order writer.
	 *
	 * @param int                              $service_id Service ID.
	 * @param int                              $package_id Stable package id or legacy index.
	 * @param int                              $quantity   Quantity.
	 * @param array<int, array<string, mixed>> $selection  Add-on selection.
	 * @param string                           $gateway_id Rail that will collect the money.
	 * @return object|\WP_Error The order.
	 */
	public function create_service_order( int $service_id, int $package_id, int $quantity, array $selection, string $gateway_id ) {
		$service_post = get_post( $service_id );

		if ( ! $service_post || ! wpss_get_service( $service_id ) ) {
			return new \WP_Error( 'wpss_invalid_service', __( 'Service not found.', 'wp-sell-services' ), array( 'status' => 404 ) );
		}

		if ( (int) $service_post->post_author === get_current_user_id() ) {
			return new \WP_Error( 'wpss_own_service', __( 'You cannot purchase your own service.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		// A new purchase on every offline door (checkout form, REST create-intent,
		// Pro /payments/offline/submit): the standing rule resolve() applies.
		$standing = wpss_account_status_block( get_current_user_id() );
		if ( $standing ) {
			return $standing;
		}

		// Priced by the one line pricer, from ids alone - package (stable id or
		// index), quantity and the add-ons as the vendor set them.
		$line = \WPSellServices\Checkout\CheckoutIntentService::price_service_line( $service_id, $package_id, max( 1, $quantity ), $selection );

		if ( is_wp_error( $line ) ) {
			return $line;
		}

		// The owner's min/max order amount, the same rule Stripe and PayPal
		// get from CheckoutIntentService::resolve() (Basecamp 10304350394).
		$limit_error = wpss_check_order_limits( (float) $line['total'], $gateway_id );

		if ( null !== $limit_error ) {
			return $limit_error;
		}

		// subtotal = package price only; addons_total is separate - StandaloneOrderProvider sums them.
		$data = array(
			'service_id'     => $service_id,
			'package_id'     => (int) $line['package_id'],
			'quantity'       => (int) $line['quantity'],
			'customer_id'    => get_current_user_id(),
			'subtotal'       => (float) $line['subtotal'],
			'addons'         => $line['addons'],
			'addons_total'   => (float) $line['addons_total'],
			'currency'       => wpss_get_currency(),
			'payment_method' => $gateway_id,
		);

		return wpss_with_buyer_lock(
			$data['customer_id'],
			static function () use ( $data ) {
				$purchase = md5( (string) wp_json_encode( $data ) );
				$made     = wpss_just_ordered( $data['customer_id'], $purchase );

				if ( $made ) {
					return wpss_get_order( $made[0] );
				}

				$order = wpss_get_order_provider()->create_order( $data );

				if ( ! $order ) {
					return new \WP_Error( 'wpss_order_failed', __( 'Failed to create order.', 'wp-sell-services' ), array( 'status' => 500 ) );
				}

				wpss_just_ordered( $data['customer_id'], $purchase, array( (int) $order->id ) );

				return $order;
			}
		);
	}

	/**
	 * Create order directly for offline/test gateways.
	 *
	 * @param array<string, mixed> $checkout_request Resolve() request.
	 * @return WP_REST_Response|WP_Error
	 */
	protected function create_offline_rest_order( array $checkout_request ) {
		$pay_order = (int) $checkout_request['pay_order'];
		$order     = $this->open_pending_order( $checkout_request );

		if ( is_wp_error( $order ) ) {
			return $order;
		}

		if ( $pay_order ) {
			return new WP_REST_Response(
				array(
					'gateway'      => $this->get_id(),
					'order_id'     => (int) $order->id,
					'order_number' => $order->order_number,
					'status'       => 'pending_payment',
					'message'      => __( 'Please complete your payment using the offline instructions. Your order will be activated once payment is confirmed.', 'wp-sell-services' ),
				),
				201
			);
		}

		/**
		 * Fires when an offline order is created via REST API.
		 *
		 * @param int    $order_id   Order ID.
		 * @param object $order      Order object.
		 * @param string $gateway_id Gateway ID.
		 */
		do_action( 'wpss_rest_offline_order_created', $order->id, $order, $this->get_id() );

		return new WP_REST_Response(
			array(
				'gateway'      => $this->get_id(),
				'order_id'     => (int) $order->id,
				'order_number' => $order->order_number,
				'status'       => 'pending_payment',
			),
			201
		);
	}

	/**
	 * Answer a provider's webhook and remember it as handled, unless it should come again.
	 *
	 * A result with `retry` (a settle or refund that failed part-way) answers 500 and is not
	 * remembered, so the provider delivers the event again. Anything else answers 200 and is
	 * remembered for 48 hours, so a repeat delivery is not applied twice.
	 *
	 * @since 1.9.4 Lifted from StripeGateway so every gateway has it (Basecamp 10550988500).
	 *
	 * @param array<string, mixed> $result    What the gateway's handler returned.
	 * @param string               $dedup_key Transient key for this event, '' when it has no id.
	 * @return void Sends the response and exits.
	 */
	protected function respond_to_webhook( array $result, string $dedup_key ): void {
		if ( ! empty( $result['retry'] ) ) {
			wpss_log( sprintf( '%s webhook not handled (%s); answering 500 so it is sent again.', $this->get_id(), (string) ( $result['message'] ?? '' ) ), 'warning' );
			status_header( 500 );
			echo wp_json_encode( $result );
			exit;
		}

		if ( '' !== $dedup_key ) {
			set_transient( $dedup_key, true, 48 * HOUR_IN_SECONDS );
		}

		status_header( 200 );
		echo wp_json_encode( $result );
		exit;
	}

	/**
	 * Mark the order a webhook names as paid, and say what the provider should do next.
	 *
	 * A payment for the wrong amount is given back. One already spent elsewhere, already
	 * given back, or for an order that is gone or closed is final. A write that failed is
	 * a `retry`, so the provider sends the event again.
	 *
	 * @since 1.9.4
	 *
	 * @param int    $order_id       Order the webhook names.
	 * @param string $transaction_id Provider payment id.
	 * @param float  $amount         Amount the provider reports, in major units.
	 * @param string $currency       Currency the provider reports.
	 * @return array{success: bool, message: string, retry?: bool}
	 */
	protected function settle_webhook_payment( int $order_id, string $transaction_id, float $amount, string $currency ): array {
		$refusal = '';

		if ( ( new \WPSellServices\Checkout\CheckoutIntentService() )->settle_webhook_order( $order_id, $this->get_id(), $transaction_id, $amount, $currency, $refusal ) ) {
			return array(
				'success' => true,
				'message' => 'Order paid.',
			);
		}

		if ( 'mismatch' === $refusal ) {
			$given_back = $this->give_back_unsettled( $transaction_id );

			return array(
				'success' => $given_back,
				'message' => $given_back ? 'Payment does not match the order; given back.' : 'Payment does not match the order and could not be given back.',
				'retry'   => ! $given_back,
			);
		}

		return array(
			'success' => '' !== $refusal,
			'message' => '' !== $refusal ? "Not marked paid ({$refusal})." : 'Marking the order paid failed.',
			'retry'   => '' === $refusal,
		);
	}

	/**
	 * Give back a payment that could not become an order.
	 *
	 * @since 1.9.4
	 *
	 * @param string $transaction_id Provider payment id.
	 * @return bool Whether it is given back, or there was nothing to give back.
	 */
	protected function give_back_unsettled( string $transaction_id ): bool {
		$refunded = false;
		$asked    = ( new \WPSellServices\Checkout\CheckoutIntentService() )->refund_unsettled(
			$this->get_id(),
			$transaction_id,
			function () use ( $transaction_id, &$refunded ): bool {
				$refunded = ! empty( $this->process_refund( $transaction_id )['success'] );

				return $refunded;
			}
		);

		return ! $asked || $refunded;
	}

	/**
	 * Record a lost card dispute (chargeback) as a refund of the disputed amount.
	 *
	 * Owner rule: a lost dispute is a refund on the ledger, a won one changes nothing. It enters the
	 * one refund seam (handle_gateway_refund()), which reverses the vendor's share, lets their balance
	 * go negative when they already withdrew, and notifies as any refund does. The amount is this
	 * dispute's own, not a running total, and the dispute id is the refund id, so a resend adds nothing.
	 *
	 * @since 1.9.4 (Basecamp 10550988459)
	 *
	 * @param string $transaction_id Payment id the order was paid with.
	 * @param float  $amount         Disputed amount the platform lost, major units.
	 * @param string $currency       Currency code.
	 * @param string $dispute_id     Provider dispute id.
	 * @param int    $order_id       The order, when the provider names it.
	 * @return array{success: bool, message: string}
	 */
	protected function report_lost_dispute( string $transaction_id, float $amount, string $currency, string $dispute_id, int $order_id = 0 ): array {
		if ( '' === $transaction_id || $amount <= 0 ) {
			return array(
				'success' => true,
				'message' => 'Lost dispute had no payment or amount to record.',
			);
		}

		wpss_log( sprintf( '%s chargeback lost: dispute %s took %s %s from payment %s; recording it as a refund.', $this->get_id(), $dispute_id, (string) $amount, $currency, $transaction_id ), 'warning' );

		do_action(
			'wpss_gateway_refund_received',
			$this->get_id(),
			$transaction_id,
			$amount,
			array_filter(
				array(
					'refund_id' => $dispute_id,
					'currency'  => strtoupper( $currency ),
					'order_id'  => $order_id,
				)
			)
		);

		return array(
			'success' => true,
			'message' => 'Lost dispute recorded as a refund.',
		);
	}

	/**
	 * Record a bank chargeback that has just been opened on a payment.
	 *
	 * Owner rule (Basecamp 10553225092): the site owner is emailed and the order shows "Chargeback open";
	 * the vendor is not told and no money moves until it is lost. A resent event adds nothing, and an
	 * event for a payment we never took is acknowledged and ignored.
	 *
	 * @since 2.0.0
	 *
	 * @param string $transaction_id Payment id the order was paid with.
	 * @param float  $amount         Disputed amount, major units.
	 * @param string $currency       Currency code.
	 * @param string $dispute_id     Provider dispute id.
	 * @param int    $due_by         When evidence is due, Unix time, or 0.
	 * @return array{success: bool, message: string}
	 */
	protected function report_opened_dispute( string $transaction_id, float $amount, string $currency, string $dispute_id, int $due_by = 0 ): array {
		$marked = ( new \WPSellServices\Services\ChargebackService() )->opened(
			$this->get_id(),
			$transaction_id,
			$dispute_id,
			$amount,
			$currency,
			$due_by > 0 ? gmdate( 'Y-m-d H:i:s', $due_by ) : ''
		);

		if ( $marked ) {
			wpss_log( sprintf( '%s chargeback opened: dispute %s on payment %s (orders %s).', $this->get_id(), $dispute_id, $transaction_id, implode( ', ', $marked ) ), 'warning' );
		}

		return array(
			'success' => true,
			'message' => $marked ? 'Chargeback recorded on the order.' : 'Chargeback already recorded, or no order for this payment.',
		);
	}

	/**
	 * Clear the "Chargeback open" mark when the provider closes the dispute.
	 *
	 * Moves no money: a lost dispute is settled by report_lost_dispute() (or the provider's own
	 * reversal event), a won one changes nothing.
	 *
	 * @since 2.0.0
	 *
	 * @param string $transaction_id Payment id the order was paid with.
	 * @param string $dispute_id     Provider dispute id.
	 * @param string $outcome        won, lost or closed.
	 * @return array{success: bool, message: string}
	 */
	protected function report_closed_dispute( string $transaction_id, string $dispute_id, string $outcome ): array {
		$closed = ( new \WPSellServices\Services\ChargebackService() )->closed( $transaction_id, $dispute_id, $outcome );

		return array(
			'success' => true,
			'message' => $closed ? 'Chargeback closed on the order.' : 'No open chargeback for this dispute.',
		);
	}

	/**
	 * Keep each mode's "keys verified" flag in the gateway's own option (owner, 2026-12-17).
	 *
	 * On save, a mode whose keys changed is checked once with the processor (Save is the test): accepted
	 * writes verified_<mode> = '1', a refusal '0', and no answer 'unchecked'. Only '1' is offered at checkout
	 * (Tax Standard section 13: new keys stay hidden until they pass); saving again retries. Unchanged keys
	 * keep their flag, and an install from before 2.1.0 has none and stays offered.
	 *
	 * @since 2.1.0
	 *
	 * @param array<string, mixed>                          $out   Sanitized settings about to be saved.
	 * @param array<string, mixed>                          $saved Settings saved before this submit.
	 * @param array<string, string[]>                       $keys  Mode ('test', 'live') => the setting keys that hold its credentials.
	 * @param callable(array<string, mixed>, string): ?bool $probe Asks the processor: true accepted, false refused, null no answer.
	 * @return array<string, mixed> $out with the flags.
	 */
	protected function check_keys( array $out, array $saved, array $keys, callable $probe ): array {
		foreach ( $keys as $mode => $fields ) {
			$flag = 'verified_' . $mode;
			$now  = array_map( static fn( $k ) => (string) ( $out[ $k ] ?? '' ), $fields );
			if ( in_array( '', $now, true ) ) {
				continue; // Not set up: no flag.
			}
			if ( array_map( static fn( $k ) => (string) ( $saved[ $k ] ?? '' ), $fields ) === $now && isset( $saved[ $flag ] ) ) {
				$out[ $flag ]         = $saved[ $flag ];
				$out[ $flag . '_at' ] = $saved[ $flag . '_at' ] ?? '';
				continue;
			}
			$answer               = $probe( $out, (string) $mode );
			$out[ $flag ]         = null === $answer ? 'unchecked' : ( $answer ? '1' : '0' );
			$out[ $flag . '_at' ] = gmdate( 'Y-m-d H:i:s' );
			if ( true !== $answer ) {
				$this->tell_keys_failed( (string) $mode, null === $answer );
			}
		}

		return $out;
	}

	/**
	 * Say on the save itself that the keys did not pass, not only inside the gateway's panel.
	 *
	 * @since 2.1.0
	 *
	 * @param string $mode      'test' or 'live'.
	 * @param bool   $no_answer The processor did not answer (else it refused).
	 * @return void
	 */
	private function tell_keys_failed( string $mode, bool $no_answer ): void {
		$code = 'wpss_keys_' . $this->get_id() . '_' . $mode;
		// options.php can run a sanitizer twice on a first save: one notice per key set.
		if ( wp_list_filter( get_settings_errors(), array( 'code' => $code ) ) ) {
			return;
		}
		$text = $no_answer
			/* translators: 1: gateway name, 2: "test" or "live" */
			? __( 'Settings saved, but your %2$s keys could not be checked with %1$s, so buyers do not see it at checkout yet. Save again to retry.', 'wp-sell-services' )
			/* translators: 1: gateway name, 2: "test" or "live" */
			: __( 'Settings saved, but %1$s refused your %2$s keys, so buyers do not see it at checkout. Paste the keys again from your %1$s dashboard and save.', 'wp-sell-services' );
		add_settings_error( 'wpss_' . $this->get_id() . '_settings', $code, sprintf( $text, $this->get_name(), 'live' === $mode ? __( 'live', 'wp-sell-services' ) : __( 'test', 'wp-sell-services' ) ), 'error' );
	}

	/**
	 * Ask a processor whether it accepts a set of keys, with one light request.
	 *
	 * @since 2.1.0
	 *
	 * @param string               $url  The endpoint.
	 * @param array<string, mixed> $args wp_remote_request() arguments (method, headers, body).
	 * @return bool|null True accepted (2xx), false refused (401 or 403), null no answer.
	 */
	protected static function probe_keys( string $url, array $args ): ?bool {
		$response = wp_remote_request( $url, $args + array( 'timeout' => 10 ) );
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		return $code >= 200 && $code < 300 ? true : ( in_array( $code, array( 401, 403 ), true ) ? false : null );
	}

	/**
	 * Whether the keys of the mode in use are kept from checkout: refused, or new and not yet confirmed. Keys
	 * saved before 2.1.0 carry no flag and stay offered.
	 *
	 * @since 2.1.0
	 *
	 * @param array<string, mixed> $settings The gateway's settings.
	 * @return bool
	 */
	protected function keys_rejected( array $settings ): bool {
		return in_array( (string) ( $settings[ 'verified_' . ( self::gateway_in_test_mode( $this ) ? 'test' : 'live' ) ] ?? '' ), array( '0', 'unchecked' ), true );
	}

	/**
	 * The settings line under a gateway's keys: when the keys in use were checked, or that they were refused.
	 *
	 * @since 2.1.0
	 *
	 * @param array<string, mixed> $settings The gateway's settings.
	 * @return void
	 */
	protected function render_key_status( array $settings ): void {
		$mode = self::gateway_in_test_mode( $this ) ? 'test' : 'live';
		$flag = (string) ( $settings[ 'verified_' . $mode ] ?? '' );
		if ( '' === $flag ) {
			return;
		}
		$when = wpss_datetime_label( (string) ( $settings[ 'verified_' . $mode . '_at' ] ?? '' ) );
		if ( '1' === $flag ) {
			/* translators: 1: gateway name, 2: date and time */
			echo '<p class="wpss-gateway-keys wpss-gateway-keys--ok">' . esc_html( sprintf( __( '%1$s accepted these keys on %2$s.', 'wp-sell-services' ), $this->get_name(), $when ) ) . '</p>';
			return;
		}
		$text = 'unchecked' === $flag
			/* translators: 1: gateway name, 2: date and time */
			? __( 'These keys could not be checked with %1$s on %2$s, so buyers do not see it at checkout yet. Save again to retry.', 'wp-sell-services' )
			/* translators: 1: gateway name, 2: date and time */
			: __( '%1$s refused these keys on %2$s, so buyers do not see it at checkout. Paste the keys again from your %1$s dashboard and save.', 'wp-sell-services' );
		echo '<p class="wpss-gateway-keys wpss-gateway-keys--refused notice notice-error inline">' . esc_html( sprintf( $text, $this->get_name(), $when ) ) . '</p>';
	}

	/**
	 * A gateway's settings rows: each row title labels its control.
	 *
	 * The one renderer for every gateway's settings table. Five gateways kept their own copy of the field
	 * switch, and none tied the row title to its input, so screen readers read the keys, fees and titles
	 * with no name (Basecamp 10617818834). The control id is "{option}-{key}", the id the secret field
	 * renderer already uses.
	 *
	 * @since 2.1.0
	 *
	 * @param string                              $option_name The gateway's option.
	 * @param array<string, mixed>                $settings    Its saved settings.
	 * @param array<string, array<string, mixed>> $fields Field definitions: label, type (text, number, textarea,
	 *                                          checkbox, password), description, default, step, min, max.
	 * @return void
	 */
	protected function render_settings_rows( string $option_name, array $settings, array $fields ): void {
		foreach ( $fields as $key => $field ) {
			$id    = sanitize_html_class( $option_name . '-' . $key );
			$type  = (string) ( $field['type'] ?? 'text' );
			$label = (string) ( $field['label'] ?? '' );
			echo '<tr><th scope="row">';
			// A checkbox is named by the label wrapped around it.
			echo 'checkbox' === $type ? esc_html( $label ) : '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
			echo '</th><td>';
			$this->render_settings_control( $option_name, $id, (string) $key, $field, $settings[ $key ] ?? ( $field['default'] ?? '' ) );
			if ( ! empty( $field['description'] ) ) {
				echo '<p class="description">' . esc_html( $field['description'] ) . '</p>';
			}
			echo '</td></tr>';
		}
	}

	/**
	 * One gateway settings control.
	 *
	 * @param string               $option_name The gateway's option.
	 * @param string               $id          Control id.
	 * @param string               $key         Field key.
	 * @param array<string, mixed> $field Field definition.
	 * @param mixed                $value       Saved value.
	 * @return void
	 */
	private function render_settings_control( string $option_name, string $id, string $key, array $field, $value ): void {
		$name = $option_name . "[{$key}]";

		switch ( $field['type'] ?? 'text' ) {
			case 'checkbox':
				printf(
					'<label><input type="checkbox" id="%1$s" name="%2$s" value="1" %3$s> %4$s</label>',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( $value, '1', false ),
					esc_html( (string) ( $field['label'] ?? '' ) )
				);
				break;

			case 'password':
				// Masked: the stored secret is never printed; an empty submit keeps it (Basecamp 9985175367).
				do_action(
					'wpss_render_secret_field',
					array(
						'option_name' => $option_name,
						'field'       => $key,
						'label'       => $field['label'] ?? '',
					)
				);
				break;

			case 'textarea':
				printf( '<textarea id="%1$s" name="%2$s" rows="3" class="large-text">%3$s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( (string) $value ) );
				break;

			case 'number':
				printf(
					'<input type="number" id="%1$s" name="%2$s" value="%3$s" class="small-text" step="%4$s"%5$s%6$s>',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value ),
					esc_attr( (string) ( $field['step'] ?? '1' ) ),
					isset( $field['min'] ) && '' !== $field['min'] ? ' min="' . esc_attr( (string) $field['min'] ) . '"' : '',
					isset( $field['max'] ) && '' !== $field['max'] ? ' max="' . esc_attr( (string) $field['max'] ) . '"' : ''
				);
				break;

			default:
				printf( '<input type="text" id="%1$s" name="%2$s" value="%3$s" class="regular-text">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
		}
	}
}
