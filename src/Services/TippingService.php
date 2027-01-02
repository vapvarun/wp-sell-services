<?php
/**
 * Tipping Service
 *
 * Handles tips from customers to vendors after order completion.
 *
 * @package WPSellServices\Services
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Models\ServiceOrder;

/**
 * Manages order tipping functionality.
 *
 * Tips are real money: a tip creates a pending_payment order of
 * {@see self::ORDER_TYPE}, goes through the same payment gateway stack
 * used for service orders, and only credits the vendor's wallet once
 * payment is confirmed. The wallet_transaction row serves as the
 * post-payment record — it is NOT written before the gateway charge
 * clears, so no value is ever created from nothing.
 *
 * Flow:
 *   1. Buyer clicks "Send a Tip" on a completed order.
 *   2. {@see self::create_pending_tip_order()} writes a pending_payment row
 *      on {$wpdb->prefix}wpss_orders with platform='tip' and
 *      platform_order_id pointing at the original service order (same
 *      discriminator pattern the plugin uses for buyer-request orders).
 *   3. Frontend redirects buyer to /checkout?pay_order=<tip_order_id>;
 *      the existing standalone checkout charges the buyer's card.
 *   4. On the `wpss_order_paid` action, {@see self::credit_tip_on_payment_complete()}
 *      runs, applies the admin-configured tip commission rate (or the
 *      main commission rate as default), credits vendor_earnings to the
 *      wallet, completes the tip order, and fires {@see wpss_tip_sent}.
 *
 * @since 1.0.0
 */
class TippingService {

	/**
	 * Transaction type for tips.
	 */
	public const TYPE_TIP = 'tip';

	/**
	 * Platform discriminator used on the orders table for tip-type orders.
	 *
	 * Mirrors how buyer-request conversions use `platform='request'` — the
	 * orders table stays schema-stable and the checkout flow routes on the
	 * platform column instead of a new order_type field.
	 *
	 * Aliases the canonical sub-order type on the ServiceOrder model so the
	 * value has a single source of truth.
	 */
	public const ORDER_TYPE = ServiceOrder::SUB_ORDER_TYPE_TIP;

	/**
	 * Tip status constants.
	 */
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_PENDING   = 'pending';
	public const STATUS_REFUNDED  = 'refunded';

	/**
	 * Cron hook name for the abandoned-tip cleanup job.
	 */
	public const CLEANUP_HOOK = 'wpss_cleanup_abandoned_tips';

	/**
	 * Hours a pending-payment tip order may sit before being auto-cancelled.
	 *
	 * Long enough that a buyer pausing checkout for a day has no chance of
	 * racing the cancellation, short enough that abandoned rows do not
	 * permanently block future tips on the same parent order.
	 */
	public const ABANDON_AFTER_HOURS = 48;

	/**
	 * Register the order-paid hook so a confirmed tip order credits the
	 * vendor, and bind the abandoned-tip cleanup job so the cron event
	 * scheduled on activation has somewhere to fire.
	 *
	 * Called from the plugin bootstrap. Hooks into {@see wpss_order_paid} and,
	 * when the paid order carries the {@see self::ORDER_TYPE} platform marker,
	 * runs {@see self::credit_tip_on_payment_complete()} against that order.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wpss_order_paid', array( $this, 'handle_order_paid' ), 20, 2 );
		// Cleanup returns the count of cancelled rows for logging/tests; the
		// action discards it.
		add_action(
			self::CLEANUP_HOOK,
			function (): void {
				$this->cleanup_abandoned_tips();
			}
		);
	}

	/**
	 * Cancel tip sub-orders that have been sitting pending_payment longer
	 * than {@see self::ABANDON_AFTER_HOURS}. Buyers who opened a checkout
	 * and never returned would otherwise be permanently locked out of
	 * re-tipping the same parent order because {@see self::has_tipped()}
	 * treats a non-cancelled tip row as an in-flight tip.
	 *
	 * Idempotent: rows already cancelled or completed are untouched.
	 *
	 * @return int Number of tip orders cancelled in this run.
	 */
	public function cleanup_abandoned_tips(): int {
		global $wpdb;
		// Manual payments wait for the owner, so they are never abandoned. phpcs:ignore below: built from esc_sql()'d ids.
		$manual = wpss_manual_payment_sql();

		$orders = $wpdb->prefix . 'wpss_orders';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$orders}
				WHERE platform = %s
				AND status = 'pending_payment'
				AND NOT {$manual}
				AND created_at < %s",
				self::ORDER_TYPE,
				gmdate( 'Y-m-d H:i:s', time() - ( self::ABANDON_AFTER_HOURS * HOUR_IN_SECONDS ) )
			)
		);

		$count = 0;
		foreach ( $ids as $id ) {
			$affected = $wpdb->update(
				$orders,
				array(
					'status'     => 'cancelled',
					'updated_at' => current_time( 'mysql', true ),
				),
				array(
					'id'     => (int) $id,
					'status' => 'pending_payment',
				)
			);

			if ( $affected ) {
				/**
				 * Fires when an unpaid sub-order (tip, extension or milestone phase) is closed.
				 *
				 * A rail that minted a store order for it listens here and cancels
				 * that order, so an old pay link cannot take money for something
				 * that no longer exists: a buyer paying it was charged and nobody
				 * credited, because a closed order refuses payment.
				 *
				 * @since 1.9.2
				 *
				 * @param int $sub_order_id Closed sub-order ID.
				 */
				do_action( 'wpss_unpaid_sub_order_closed', (int) $id );
				++$count;
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $count;
	}

	/**
	 * Handler for the `wpss_order_paid` action.
	 *
	 * Skips orders whose platform is not a tip so the normal service-order
	 * flow is untouched. On a matching tip order, credits the vendor's
	 * wallet exactly once.
	 *
	 * @param int    $order_id       Paid order ID.
	 * @param string $transaction_id Gateway transaction reference.
	 * @return void
	 */
	public function handle_order_paid( int $order_id, string $transaction_id = '' ): void {
		unset( $transaction_id );
		$order = $this->get_order( $order_id );
		if ( ! $order || self::ORDER_TYPE !== ( $order->platform ?? '' ) ) {
			return;
		}
		$this->credit_tip_on_payment_complete( $order_id );
	}

	/**
	 * Create a pending-payment tip order that the buyer pays via the
	 * configured gateway. Does NOT credit the vendor — that happens after
	 * the gateway confirms payment via {@see self::credit_tip_on_payment_complete()}.
	 *
	 * @param int    $parent_order_id The completed service order being tipped against.
	 * @param float  $amount          Tip amount in the order's currency.
	 * @param int    $customer_id     Buyer user ID (must own parent order).
	 * @param string $message         Optional thank-you note from buyer.
	 * @return array{success: bool, tip_order_id: int|null, checkout_url: string|null, message: string}
	 */
	public function create_pending_tip_order( int $parent_order_id, float $amount, int $customer_id, string $message = '' ): array {
		global $wpdb;

		// The route is not registered while tipping is off, but this is the
		// only place a tip is created, so it refuses too - whatever calls it.
		if ( ! wpss_tipping_enabled() ) {
			return array(
				'success'      => false,
				'tip_order_id' => null,
				'checkout_url' => null,
				'message'      => __( 'Tipping is not available on this site.', 'wp-sell-services' ),
			);
		}

		// A suspended or closed member starts no new payment, a tip included.
		$standing = wpss_account_status_block( $customer_id );

		if ( $standing ) {
			return array(
				'success'      => false,
				'tip_order_id' => null,
				'checkout_url' => null,
				'message'      => $standing->get_error_message(),
			);
		}

		if ( $amount <= 0 ) {
			return array(
				'success'      => false,
				'tip_order_id' => null,
				'checkout_url' => null,
				'message'      => __( 'Tip amount must be greater than zero.', 'wp-sell-services' ),
			);
		}

		$parent = $this->get_order( $parent_order_id );
		if ( ! $parent ) {
			return array(
				'success'      => false,
				'tip_order_id' => null,
				'checkout_url' => null,
				'message'      => __( 'Order not found.', 'wp-sell-services' ),
			);
		}

		if ( ServiceOrder::STATUS_COMPLETED !== $parent->status ) {
			return array(
				'success'      => false,
				'tip_order_id' => null,
				'checkout_url' => null,
				'message'      => __( 'Tips can only be sent for completed orders.', 'wp-sell-services' ),
			);
		}

		if ( $customer_id !== (int) $parent->customer_id ) {
			return array(
				'success'      => false,
				'tip_order_id' => null,
				'checkout_url' => null,
				'message'      => __( 'You can only tip on your own orders.', 'wp-sell-services' ),
			);
		}

		// The seller's standing too: a suspended or banned vendor takes no new money.
		if ( wpss_vendor_status_block( (int) $parent->vendor_id ) ) {
			return array(
				'success'      => false,
				'tip_order_id' => null,
				'checkout_url' => null,
				'message'      => __( 'This seller cannot receive tips right now.', 'wp-sell-services' ),
			);
		}

		if ( $this->has_tipped( $parent_order_id, $customer_id ) ) {
			return array(
				'success'      => false,
				'tip_order_id' => null,
				'checkout_url' => null,
				'message'      => __( 'You have already tipped on this order.', 'wp-sell-services' ),
			);
		}

		$orders_table = $wpdb->prefix . 'wpss_orders';
		$order_number = 'TIP-' . strtoupper( wp_generate_password( 8, false, false ) );
		$currency     = ( $parent->currency ?: wpss_get_currency() );
		$tip_message  = sanitize_textarea_field( $message );

		$priced = \WPSellServices\Checkout\CheckoutIntentService::price_proposed( 'tip', $amount, $parent );
		if ( is_wp_error( $priced ) ) {
			return array(
				'success'      => false,
				'tip_order_id' => null,
				'checkout_url' => null,
				'message'      => $priced->get_error_message(),
			);
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->insert(
			$orders_table,
			array(
				'order_number'      => $order_number,
				'customer_id'       => $customer_id,
				'vendor_id'         => (int) $parent->vendor_id,
				'service_id'        => (int) $parent->service_id,
				'platform'          => self::ORDER_TYPE, // 'tip' — routes checkout like 'request' does.
				'platform_order_id' => $parent_order_id,
				'subtotal'          => $priced['subtotal'],
				'total'             => $priced['total'],
				'currency'          => $currency,
				'status'            => 'pending_payment',
				'payment_status'    => 'pending',
				'vendor_notes'      => $tip_message,
				'meta'              => wp_json_encode(
					array_merge(
						$priced['tax_meta'],
						array(
							'tip'             => true,
							'parent_order_id' => $parent_order_id,
							'buyer_note'      => $tip_message,
						)
					)
				),
				'created_at'        => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%d', '%d', '%s', '%d', '%f', '%f', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $inserted ) {
			return array(
				'success'      => false,
				'tip_order_id' => null,
				'checkout_url' => null,
				'message'      => __( 'Could not create tip order. Please try again.', 'wp-sell-services' ),
			);
		}

		$tip_order_id = (int) $wpdb->insert_id;
		$base_url     = wpss_get_checkout_base_url();
		// Resolve through the shared seam so a cart-based rail (WooCommerce)
		// can hand back its own order-pay URL instead of a query arg only the
		// standalone checkout understands.
		$checkout_url = wpss_ensure_pay_order( $tip_order_id );

		/**
		 * Fires when a pending-payment tip order is created and awaits the buyer's gateway charge.
		 *
		 * @since 1.1.0
		 *
		 * @param int   $tip_order_id    Newly created tip order ID.
		 * @param int   $parent_order_id Original service order being tipped.
		 * @param int   $customer_id     Buyer user ID.
		 * @param float $amount          Tip amount.
		 */
		do_action( 'wpss_tip_order_created', $tip_order_id, $parent_order_id, $customer_id, $amount );

		return array(
			'success'      => true,
			'tip_order_id' => $tip_order_id,
			'checkout_url' => $checkout_url,
			'message'      => __( 'Tip order created. Continue to payment.', 'wp-sell-services' ),
		);
	}

	/**
	 * Credit the vendor's wallet after a tip order has been paid by the gateway.
	 *
	 * Called from an order-status hook, not directly from user input — the tip
	 * order must already be in a paid state before this runs, otherwise the
	 * method no-ops. This is the single place where tip money actually flows to
	 * the vendor.
	 *
	 * @param int $tip_order_id Tip order ID (must have order_type='tip' and a paid status).
	 * @return bool True if credited, false if skipped (wrong type, not paid, already credited, etc.).
	 */
	public function credit_tip_on_payment_complete( int $tip_order_id ): bool {
		global $wpdb;

		$tip_order = $this->get_order( $tip_order_id );
		if ( ! $tip_order ) {
			return false;
		}

		if ( self::ORDER_TYPE !== ( $tip_order->platform ?? '' ) ) {
			return false;
		}

		if ( 'paid' !== ( $tip_order->payment_status ?? '' ) && empty( $tip_order->paid_at ) ) {
			return false;
		}

		$txn_table       = $wpdb->prefix . 'wpss_wallet_transactions';
		$parent_order_id = (int) ( $tip_order->platform_order_id ?? 0 );

		// Idempotency: bail if we already credited THIS tip sub-order.
		// Keyed on the tip sub-order id (not the parent) so the convention
		// matches milestone + extension — each sub-order is its own unique
		// wallet reference. Using parent_order_id here would have broken
		// any future feature where the same parent can receive multiple
		// tips (gift tips, team tips, repeat thank-you payments) because
		// the second would be silently skipped.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$txn_table} WHERE type = %s AND reference_type = %s AND reference_id = %d LIMIT 1",
				self::TYPE_TIP,
				'order',
				$tip_order_id
			)
		);
		if ( $existing ) {
			return false;
		}

		$amount = (float) $tip_order->total;
		if ( $amount <= 0 ) {
			return false;
		}

		// Tips use the same commission model as service orders — the platform
		// takes its configured cut and only the vendor-earnings portion hits
		// the wallet. Admins can override the cut via wpss_commission →
		// tip_commission_rate: empty falls back to the regular rate, 0 gives
		// the vendor 100%, any positive value sets a custom tip-only rate.
		$commission      = ( new CommissionService() )->calculate( $tip_order_id );
		$commission_rate = $commission['commission_rate'] ?? 0.0;
		$platform_fee    = $commission['platform_fee'] ?? 0.0;
		$vendor_earnings = $commission['vendor_earnings'] ?? $amount;

		$commission_settings = get_option( 'wpss_commission', array() );
		$tip_rate_override   = $commission_settings['tip_commission_rate'] ?? '';
		$tip_rate_override   = is_string( $tip_rate_override ) && '' === $tip_rate_override ? null : (float) $tip_rate_override;

		/**
		 * Filter the commission rate applied to a tip.
		 *
		 * Default: matches the rate computed for regular orders on the same
		 * vendor/service. Returning null keeps that default; any numeric value
		 * replaces the rate for this tip.
		 *
		 * @since 1.1.0
		 *
		 * @param float|null $tip_rate_override Override percentage, or null to keep default.
		 * @param object     $tip_order         Tip order row.
		 * @param float      $default_rate      Rate that would be used without override.
		 */
		$tip_rate_override = apply_filters( 'wpss_tip_commission_rate', $tip_rate_override, $tip_order, $commission_rate );

		if ( null !== $tip_rate_override && is_numeric( $tip_rate_override ) ) {
			// Tax is the platform's pass-through to the tax authority, never
			// earnings: the cut is taken on the same net base the default path uses.
			$base            = wpss_order_commission_base( $tip_order );
			$base            = $base > 0 ? $base : $amount;
			$decimals        = wpss_get_currency_decimals( (string) ( $tip_order->currency ?? '' ) );
			$commission_rate = min( 100.0, max( 0.0, (float) $tip_rate_override ) );
			$platform_fee    = round( $base * ( $commission_rate / 100 ), $decimals );
			$vendor_earnings = round( $base - $platform_fee, $decimals );
		}

		if ( $vendor_earnings <= 0 ) {
			// A 100% tip rate is the owner's choice, but a credit that comes to nothing should be visible.
			wpss_log( sprintf( 'Tip order %d: no vendor credit, the platform fee took the whole tip (rate %s).', (int) $tip_order_id, (string) $commission_rate ), 'warning' );
			return false;
		}

		$wpdb->query( 'START TRANSACTION' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$current_balance = (float) wpss_get_ledger_balance( (int) $tip_order->vendor_id, true );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$new_balance = $current_balance + $vendor_earnings;
		$description = sprintf(
			/* translators: %s: tip order number */
			__( 'Tip received for order %s', 'wp-sell-services' ),
			$tip_order->order_number
		);
		if ( ! empty( $tip_order->vendor_notes ) ) {
			$description .= ': ' . $tip_order->vendor_notes;
		}

		$inserted = wpss_insert_ledger_row(
			array(
				'user_id'        => (int) $tip_order->vendor_id,
				'type'           => self::TYPE_TIP,
				'amount'         => $vendor_earnings,
				'balance_after'  => $new_balance,
				'currency'       => ( $tip_order->currency ?: wpss_get_currency() ),
				'description'    => $description,
				'reference_type' => 'order',
				// Reference the tip sub-order id (not parent) so the wallet
				// row can be matched back to the exact payment that created
				// it — matches milestone + extension idempotency convention.
				'reference_id'   => $tip_order_id,
				'status'         => self::STATUS_COMPLETED,
				'created_at'     => current_time( 'mysql', true ),
			),
		);

		if ( ! $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		$wpdb->query( 'COMMIT' );

		// Mirror the regular-order contract: fire `wpss_commission_recorded`
		// so downstream bookkeeping (Pro wallet-balance meta sync, future
		// analytics listeners) sees tips and service orders the same way
		// and does not need a separate tip-specific hook.
		do_action(
			'wpss_commission_recorded',
			$tip_order_id,
			array(
				'order_total'     => $amount,
				'commission_rate' => $commission_rate,
				'platform_fee'    => $platform_fee,
				'vendor_earnings' => $vendor_earnings,
			),
			(int) $tip_order->vendor_id
		);

		// Tip orders have no requirements / delivery phase — flip straight
		// to completed once credited so the record does not sit in
		// pending_requirements (the standalone provider's default post-paid
		// status) with no UI surface to clear it. Also persist the commission
		// breakdown on the order row so admin reporting matches the split.
		$orders_table = $wpdb->prefix . 'wpss_orders';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$orders_table,
			array(
				'status'          => 'completed',
				'completed_at'    => current_time( 'mysql', true ),
				'updated_at'      => current_time( 'mysql', true ),
				'commission_rate' => $commission_rate,
				'platform_fee'    => $platform_fee,
				'vendor_earnings' => $vendor_earnings,
			),
			array( 'id' => $tip_order_id )
		);

		/**
		 * Fires after a paid tip has been credited to the vendor's wallet.
		 *
		 * The amount passed is the NET (vendor_earnings) since this event
		 * represents money moving into the vendor's balance — that is the
		 * figure any receipt / notification should feature. Downstream
		 * handlers that also need the gross can read it from the tip order
		 * row via the parent id.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $tip_id          Wallet-transaction row ID.
		 * @param int    $parent_order_id Parent service order ID that was tipped against.
		 * @param int    $vendor_id       Vendor user ID.
		 * @param int    $customer_id     Buyer user ID.
		 * @param float  $net_amount      Amount credited to vendor wallet (after platform commission).
		 * @param string $message         Tip note (from vendor_notes).
		 */
		do_action(
			'wpss_tip_sent',
			(int) $wpdb->insert_id,
			$parent_order_id,
			(int) $tip_order->vendor_id,
			(int) $tip_order->customer_id,
			$vendor_earnings,
			$tip_order->vendor_notes ?? ''
		);

		return true;
	}

	/**
	 * Check if the given buyer has an outstanding or completed tip on a parent order.
	 *
	 * Returns true when either a pending-payment tip order exists on
	 * wpss_orders for this buyer/parent pair, or when the wallet transaction
	 * recording a paid tip exists. The pending-order branch prevents a buyer
	 * from starting a second tip while a gateway redirect is in flight.
	 *
	 * @param int $order_id    Parent service order ID.
	 * @param int $customer_id Buyer user ID (used to scope pending tip orders).
	 * @return bool
	 */
	public function has_tipped( int $order_id, int $customer_id ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_wallet_transactions';

		$order = $this->get_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		// Pending tip in flight? Block re-entry.
		$orders_table = $wpdb->prefix . 'wpss_orders';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$pending = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$orders_table}
				WHERE platform = %s
				AND platform_order_id = %d
				AND customer_id = %d
				AND status != 'cancelled'
				LIMIT 1",
				self::ORDER_TYPE,
				$order_id,
				$customer_id
			)
		);
		if ( $pending ) {
			return true;
		}

		// Check for a completed tip sub-order on this parent. Post-idempotency
		// refactor, wallet rows now reference the tip sub-order id directly,
		// so the cheapest check is "does a completed tip sub-order exist
		// for this parent + this buyer?"
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$orders_table}
				WHERE platform = %s
				AND platform_order_id = %d
				AND customer_id = %d
				AND status = 'completed'
				LIMIT 1",
				self::ORDER_TYPE,
				$order_id,
				$customer_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (bool) $exists;
	}

	/**
	 * Suggested tips for an order: 5, 10, 20 and 50, with zeros added as the order gets bigger,
	 * so they suit a 15,000 yen order as well as a 60 dollar one.
	 *
	 * @since 2.1.1
	 *
	 * @param object $order Order row or model.
	 * @return array<int, int|float>
	 */
	public function get_quick_amounts( object $order ): array {
		$contract = ( new MilestoneService() )->get_contract_totals_for( array( $order ) );
		$total    = $contract ? reset( $contract )['total'] : (float) $order->total;
		$scale    = 10 ** (int) max( 0, floor( log10( max( 1, $total ) / 100 ) ) ); // not-money: a power of ten

		/**
		 * Filter the tip buttons on the order page.
		 *
		 * @param array  $amounts Amounts in the order's currency.
		 * @param object $order   Order being tipped.
		 */
		return (array) apply_filters( 'wpss_tip_quick_amounts', array( 5 * $scale, 10 * $scale, 20 * $scale, 50 * $scale ), $order );
	}

	/**
	 * The buyer's tip sub-order for a parent order: the whole row, as the refund and payment wording read it.
	 *
	 * @param int $order_id    Parent service order ID.
	 * @param int $customer_id Buyer user ID.
	 * @return object|null The order row, or null when this buyer has not tipped.
	 */
	public function get_buyer_tip_order( int $order_id, int $customer_id ): ?object {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wpss_orders
				WHERE platform = %s AND platform_order_id = %d AND customer_id = %d
				ORDER BY id DESC LIMIT 1",
				self::ORDER_TYPE,
				$order_id,
				$customer_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row ?: null;
	}

	/**
	 * Get tips received by a vendor.
	 *
	 * @param int   $vendor_id Vendor user ID.
	 * @param array $args      Query arguments.
	 * @return array Array of tip records.
	 */
	public function get_vendor_tips( int $vendor_id, array $args = array() ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_wallet_transactions';

		$defaults = array(
			'limit'  => 20,
			'offset' => 0,
		);
		$args     = wp_parse_args( $args, $defaults );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				WHERE user_id = %d AND type = %s
				ORDER BY created_at DESC
				LIMIT %d OFFSET %d",
				$vendor_id,
				self::TYPE_TIP,
				$args['limit'],
				$args['offset']
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $results;
	}

	/**
	 * Get tip for a specific order.
	 *
	 * @param int $order_id Order ID.
	 * @return object|null Tip record or null.
	 */
	public function get_order_tip( int $order_id ): ?object {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_wallet_transactions';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tip = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				WHERE type = %s AND reference_type = 'order' AND reference_id = %d
				LIMIT 1",
				self::TYPE_TIP,
				$order_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $tip ? $tip : null;
	}

	/**
	 * Get total tips received by a vendor.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return float Total tips amount.
	 */
	public function get_vendor_tips_total( int $vendor_id ): float {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_wallet_transactions';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// A refunded tip writes an order_reversal against the tip's order; it comes off here, as it comes off
		// the vendor's balance and the revenue figures. ABS(), as the balance reader applies the sign.
		$total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( CASE WHEN type = 'order_reversal' THEN -ABS( amount ) ELSE amount END ), 0 ) FROM {$table}
				WHERE user_id = %d AND status = %s
				AND ( type = %s OR ( type = 'order_reversal' AND reference_type = 'order' AND reference_id IN (
					SELECT reference_id FROM ( SELECT reference_id FROM {$table} WHERE user_id = %d AND type = %s AND reference_type = 'order' ) AS tips
				) ) )",
				$vendor_id,
				self::STATUS_COMPLETED,
				self::TYPE_TIP,
				$vendor_id,
				self::TYPE_TIP
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (float) $total;
	}

	/**
	 * Get order by ID.
	 *
	 * @param int $order_id Order ID.
	 * @return object|null Order row or null.
	 */
	private function get_order( int $order_id ): ?object {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$order = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE id = %d",
				$order_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $order ? $order : null;
	}
}
