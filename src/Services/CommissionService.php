<?php
/**
 * Commission Service
 *
 * Handles commission calculation and distribution for vendor earnings.
 *
 * @package WPSellServices\Services
 * @since   1.3.0
 */

declare(strict_types=1);


namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Models\ServiceOrder;

/**
 * Manages platform commission calculation and tracking.
 *
 * @since 1.3.0
 */
class CommissionService {

	/**
	 * Calculate commission for an order.
	 *
	 * @param int $order_id Order ID.
	 * @return array{
	 *     order_total: float,
	 *     commission_rate: float,
	 *     platform_fee: float,
	 *     vendor_earnings: float
	 * }|null Commission breakdown or null if order not found.
	 */
	public function calculate( int $order_id ): ?array {
		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return null;
		}

		// The order's price without tax, whether the tax was added on top or
		// included in the price.
		$commission_base = wpss_order_commission_base( $order );

		// Commission is LOCKED when the order is created / paid. A row that
		// already carries its rate and split keeps them: a rate change in
		// Settings, a new tiered rule or a vendor override between payment and
		// completion must not rewrite an order whose Stripe Connect fee was
		// already taken at the old rate (Basecamp F10). Only the kept share is
		// applied, exactly as compute_breakdown() does for a fresh row, so a
		// partial refund before completion still credits the netted figure.
		// Rows from before 1.2.2 have no rate and are computed as before.
		if ( null !== $order->commission_rate && null !== $order->vendor_earnings ) {
			return self::net_locked_breakdown( $order );
		}

		return self::compute_breakdown( $commission_base, $order );
	}

	/**
	 * The persisted commission split, scaled to the share the buyer kept.
	 *
	 * @since 1.7.1
	 *
	 * The base is the stored fee + earnings, not a fresh pre-tax base: a site that filters
	 * wpss_commission_base_amount locked a different base at payment (Basecamp 10618431846).
	 *
	 * @param object $order Order exposing commission_rate, platform_fee,
	 *                      vendor_earnings, total, refunded_amount, currency.
	 * @return array{order_total: float, commission_rate: float, platform_fee: float, vendor_earnings: float}
	 */
	private static function net_locked_breakdown( object $order ): array {
		$decimals = wpss_get_currency_decimals( (string) ( $order->currency ?? '' ) );
		$total    = (float) ( $order->total ?? 0 );
		$refunded = (float) ( $order->refunded_amount ?? 0 );
		$kept     = ( $refunded > 0 && $total > 0 ) ? 1 - ( min( $refunded, $total ) / $total ) : 1.0;
		$base     = (float) ( $order->platform_fee ?? 0 ) + (float) $order->vendor_earnings;

		if ( $kept >= 1.0 ) {
			return array(
				'order_total'     => round( $base, $decimals ),
				'commission_rate' => (float) $order->commission_rate,
				'platform_fee'    => round( (float) ( $order->platform_fee ?? 0 ), $decimals ),
				'vendor_earnings' => round( (float) $order->vendor_earnings, $decimals ),
			);
		}

		// After a refund, round the kept base and the fee once and give the vendor the rest, as
		// compute_breakdown() does, so fee + earnings is exactly the base the row names.
		$currency = (string) ( $order->currency ?? '' );
		$base_m   = wpss_amount_to_minor_units( $base * $kept, $currency );
		$fee_m    = min( $base_m, wpss_amount_to_minor_units( (float) ( $order->platform_fee ?? 0 ) * $kept, $currency ) );

		return array(
			'order_total'     => wpss_amount_from_minor_units( $base_m, $currency ),
			'commission_rate' => (float) $order->commission_rate,
			'platform_fee'    => wpss_amount_from_minor_units( $fee_m, $currency ),
			'vendor_earnings' => wpss_amount_from_minor_units( $base_m - $fee_m, $currency ),
		);
	}

	/**
	 * Compute the definitive commission breakdown for an order context.
	 *
	 * THE single source of truth for platform fee + vendor earnings. Every
	 * surface that needs a breakdown — order creation (standalone checkout,
	 * WooCommerce, manual admin orders), completion recording, and demo
	 * seeding — calls this rather than re-deriving `round( base * rate / 100 )`
	 * on its own. Payment gateways then consume the PERSISTED result (they
	 * never recompute), so the wallet ledger and the Stripe Connect split
	 * always agree on one number.
	 *
	 * Resolution order (each step overridable): base filter → rate (per-vendor,
	 * tiered rules, and subscription-plan override via `wpss_commission_rate`)
	 * → percentage-derived default fee → amount seam (`wpss_commission_fee`,
	 * for flat fees / absolute overrides) → clamp to [0, base].
	 *
	 * @since 1.2.2
	 *
	 * @param float  $base  Pre-tax base amount (subtotal + addons) the fee applies to.
	 * @param object $order Order (or order-like) object exposing at least id,
	 *                      vendor_id and service_id. `id` is 0 at creation time,
	 *                      before the order row exists.
	 * @return array{
	 *     order_total: float,
	 *     commission_rate: float,
	 *     platform_fee: float,
	 *     vendor_earnings: float
	 * }
	 */
	public static function compute_breakdown( float $base, object $order ): array {
		$order_id  = (int) ( $order->id ?? 0 );
		$vendor_id = (int) ( $order->vendor_id ?? 0 );

		// Round money to the ORDER's currency precision, not a hardcoded 2dp.
		// A 0-decimal currency (JPY) must not carry phantom decimals, and a
		// 3-decimal currency (KWD/BHD) must keep its third minor digit or ~0.005
		// silently shifts to the platform. wpss_get_currency_decimals() falls back
		// to the store currency when the order has none (e.g. at creation time).
		$decimals = wpss_get_currency_decimals( (string) ( $order->currency ?? '' ) );

		// The platform can only pay a vendor out of money the buyer actually
		// kept paying. A partial refund shrinks that pot, so the fee and the
		// earning are derived from the NET base — the same fraction of the base
		// that the buyer did not get back.
		//
		// This is the seam because refunded_amount is CUMULATIVE and
		// authoritative: netting here is idempotent no matter how many partial
		// refunds arrive, and it self-corrects an order whose stored
		// vendor_earnings was set before the refund. Reducing the stored figure
		// on each refund instead would compound — the second refund would size
		// its share against an already-reduced base and under-pay the vendor.
		//
		// Scaled rather than subtracted: $base is pre-tax (subtotal + addons)
		// while refunded_amount is against the gross total, so a straight
		// subtraction would over-deduct on any taxed order.
		//
		// Before this, a partial refund BEFORE completion left the credit
		// untouched: order #111 refunded $20.00 of $75.00 still credited the
		// vendor the full $67.50 while the buyer had net-paid $55.00, and the
		// platform silently absorbed the difference.
		$order_total = (float) ( $order->total ?? 0 );
		$refunded    = (float) ( $order->refunded_amount ?? 0 );

		if ( $refunded > 0 && $order_total > 0 ) {
			$kept_share = 1 - ( min( $refunded, $order_total ) / $order_total );
			$base       = round( $base * $kept_share, $decimals );
		}

		/**
		 * Filters the base amount used for commission calculation.
		 *
		 * Allows adjusting the amount before the commission percentage is applied.
		 *
		 * @since 1.4.0
		 *
		 * @param float $base      Base amount (subtotal + addons, pre-tax).
		 * @param int   $order_id  Order ID (0 during order creation).
		 * @param int   $vendor_id Vendor user ID.
		 */
		$base = (float) apply_filters( 'wpss_commission_base_amount', $base, $order_id, $vendor_id );

		$commission_rate = self::resolve_commission_rate( $order );

		// Percentage remains the default fee model. The amount-based seam below
		// lets extensions express fees a percentage cannot — a FLAT fee, or an
		// absolute per-plan override — so every consumer (wallet, Stripe Connect
		// split, PayPal payout) reads ONE authoritative fee instead of each
		// re-deriving its own. Percentage-only sites (no hook) are unaffected.
		$default_fee = round( $base * ( $commission_rate / 100 ), $decimals );

		/**
		 * Filters the platform fee AMOUNT for an order.
		 *
		 * This is the single source of truth for the platform fee. Return an
		 * absolute amount (in the store currency) to override the default
		 * percentage-derived fee — e.g. a flat fee or a subscription-plan
		 * override. Payment gateways must consume this value, never recompute.
		 *
		 * @since 1.2.2
		 *
		 * @param float  $default_fee Percentage-derived fee (base * rate / 100).
		 * @param object $order       Order object.
		 * @param float  $base        Base amount the fee applies to.
		 * @param float  $commission_rate Resolved percentage rate.
		 */
		$platform_fee = (float) apply_filters( 'wpss_commission_fee', $default_fee, $order, $base, $commission_rate );

		// The fee can never be negative or exceed the base.
		$fee_overridden  = abs( $platform_fee - $default_fee ) > 0.0001;
		$platform_fee    = round( max( 0.0, min( $platform_fee, $base ) ), $decimals );
		$vendor_earnings = round( $base - $platform_fee, $decimals );

		// Preserve the exact resolved rate for percentage fees (BC); report the
		// effective rate only when an amount override changed the fee.
		$effective_rate = ( $fee_overridden && $base > 0 )
			? round( ( $platform_fee / $base ) * 100, 4 )
			: (float) $commission_rate;

		return array(
			'order_total'     => $base,
			'commission_rate' => $effective_rate,
			'platform_fee'    => $platform_fee,
			'vendor_earnings' => $vendor_earnings,
		);
	}

	/**
	 * Record commission for a completed order.
	 *
	 * Should be called when order transitions to 'completed' status.
	 *
	 * @param int $order_id Order ID.
	 * @param int $attempt  Retry number after a failed credit (scheduled by this method).
	 * @return bool True on success, false on failure.
	 */
	public function record( int $order_id, int $attempt = 0 ): bool {
		global $wpdb;

		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		// A retry fires minutes later: credit only an order still standing as completed (a partial refund
		// is netted by calculate()). Refunded, cancelled or disputed meanwhile: drop it.
		if ( $attempt > 0 && ! in_array( (string) $order->status, array( ServiceOrder::STATUS_COMPLETED, ServiceOrder::STATUS_PARTIALLY_REFUNDED ), true ) ) {
			wpss_log( sprintf( 'Order %d: commission retry dropped; the order is now %s.', $order_id, (string) $order->status ), 'warning' );

			return false;
		}

		// A milestone phase has its own ledger row type; it is credited by
		// MilestoneService::credit_phase() so a phase completed by approval, a
		// dispute ruling or an admin is credited once (Basecamp 10336732073).
		if ( MilestoneService::ORDER_TYPE === ( $order->platform ?? '' ) ) {
			return ( new MilestoneService() )->credit_phase( $order_id );
		}

		// Tips and extensions are credited when their payment completes. An admin
		// completing an unpaid one must not credit the wallet for money not received.
		if ( in_array( $order->platform ?? '', array( ServiceOrder::SUB_ORDER_TYPE_TIP, ServiceOrder::SUB_ORDER_TYPE_EXTENSION ), true )
			&& 'paid' !== ( $order->payment_status ?? '' ) && empty( $order->paid_at ) ) {
			return false;
		}

		// A sample order can be played with, but a real member is never owed money for it.
		if ( str_starts_with( (string) $order->transaction_id, 'demo_txn_' ) && ! get_user_meta( (int) $order->vendor_id, '_wpss_demo_content', true ) ) {
			return false;
		}

		// Skip if commission already recorded (check for existing wallet transaction).
		$transactions_table = $wpdb->prefix . 'wpss_wallet_transactions';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT amount FROM {$transactions_table} WHERE reference_id = %d AND reference_type = 'order' AND type = 'order_earning'",
				$order_id
			)
		);

		if ( null !== $existing ) {
			// Already credited: make sure a split order is offset too, so an offset whose write failed heals here.
			self::offset_connect_split( $order_id, array( 'vendor_earnings' => (float) $existing ), (int) $order->vendor_id );

			return true;
		}

		$commission = $this->calculate( $order_id );

		if ( ! $commission ) {
			return false;
		}

		$orders_table = $wpdb->prefix . 'wpss_orders';

		// Update order with commission breakdown.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$orders_table,
			array(
				'commission_rate' => $commission['commission_rate'],
				'platform_fee'    => $commission['platform_fee'],
				'vendor_earnings' => $commission['vendor_earnings'],
			),
			array( 'id' => $order_id ),
			array( '%f', '%f', '%f' ),
			array( '%d' )
		);

		if ( false === $result ) {
			return false;
		}

		// Create wallet transaction for vendor earnings. The vendor profile's
		// cached totals are recomputed from the ledger by the insert helper.
		// A credit that did not land is not "recorded": the hook would let Pro's Connect debit a
		// credit that never existed and push the vendor negative (Basecamp 10551463043).
		// Nothing earned, no line: a phased project's money is on its phases, and its own line read +$0.00.
		if ( 0 !== wpss_amount_to_minor_units( (float) $commission['vendor_earnings'], (string) ( $order->currency ?? '' ) ) && ! $this->create_earnings_transaction( $order_id, (int) $order->vendor_id, $commission, (string) ( $order->currency ?? '' ) ) ) {
			// Put the split back: the columns hold the netted figure only once the vendor is credited (readers
			// scale an uncredited row by the share kept), so a netted split on an uncredited row was netted twice.
			$wpdb->update(
				$orders_table,
				array(
					'commission_rate' => $order->commission_rate,
					'platform_fee'    => $order->platform_fee,
					'vendor_earnings' => $order->vendor_earnings,
				),
				array( 'id' => $order_id )
			);

			// A deadlock or a dropped connection passes; try again shortly, three times at most.
			if ( $attempt < 3 ) {
				Scheduler::schedule_single( 'wpss_retry_commission', time() + 5 * MINUTE_IN_SECONDS, array( $order_id, $attempt + 1 ) );
			}

			wpss_log( sprintf( 'Order %d: vendor %d was NOT credited %s (the ledger write failed, attempt %d). %s', $order_id, (int) $order->vendor_id, (string) $commission['vendor_earnings'], $attempt + 1, $attempt < 3 ? 'Retrying in 5 minutes.' : 'Giving up; credit it by hand.' ), 'error' );

			return false;
		}

		/**
		 * Fires when commission is recorded for an order.
		 *
		 * Extension point for payout rails that settle the vendor outside this
		 * wallet. Stripe Connect's offset listens here in Free itself
		 * (offset_connect_split()), so it holds whether or not Pro is loaded.
		 *
		 * @param int   $order_id   Order ID.
		 * @param array $commission Commission breakdown.
		 * @param int   $vendor_id  Vendor user ID.
		 */
		do_action( 'wpss_commission_recorded', $order_id, $commission, $order->vendor_id );

		return true;
	}

	/**
	 * Offset the wallet credit of an order Stripe already split to the vendor.
	 *
	 * With a Stripe Connect split the vendor's share reached their Stripe account at charge time, recorded in
	 * the order's connect_transfer_id (written by Pro from the PaymentIntent itself). The credit above would pay
	 * them a second time, so a matching connect_transfer debit nets the order to zero. Free writes it, not Pro:
	 * the column outlives Pro, and with Pro off or failing the credit stood alone and the vendor could withdraw
	 * the share twice (Basecamp 10615768108). The ledger's unique (reference_type, reference_id, type) index
	 * makes a replay a no-op and matches the rows Pro wrote before 2.1.0.
	 *
	 * Listens on wpss_commission_recorded (Plugin.php), which every credit path fires: the service order, a
	 * tip, an extension and a milestone phase. Stripe splits those too, so offsetting only the service order
	 * paid a split tip twice.
	 *
	 * @since 2.1.0
	 *
	 * @param int                  $order_id   Order (or sub-order) ID.
	 * @param array<string, mixed> $commission Commission breakdown; vendor_earnings is what was credited.
	 * @param int                  $vendor_id  Vendor credited.
	 * @return void
	 */
	public static function offset_connect_split( int $order_id, array $commission, int $vendor_id ): void {
		global $wpdb;

		$destination = wpss_order_connect_destination( $order_id );
		$amount      = (float) ( $commission['vendor_earnings'] ?? 0 );
		$order       = '' !== $destination && $amount > 0 ? wpss_get_order( $order_id ) : null;

		if ( ! $order || $vendor_id <= 0 ) {
			return;
		}

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$balance  = (float) wpss_get_ledger_balance( $vendor_id, true );
		$inserted = wpss_insert_ledger_row(
			array(
				'user_id'        => $vendor_id,
				'type'           => 'connect_transfer',
				'amount'         => $amount,
				'balance_after'  => $balance - $amount,
				'currency'       => (string) ( $order->currency ?? wpss_get_currency() ),
				'description'    => sprintf(
					/* translators: 1: order number, 2: Stripe connected account ID */
					__( 'Paid directly to your Stripe account for order #%1$s (%2$s)', 'wp-sell-services' ),
					(string) ( $order->order_number ?? '' ) ?: (string) $order->id,
					$destination
				),
				'reference_type' => 'connect_transfer',
				'reference_id'   => (int) $order->id,
			)
		);

		if ( ! $inserted ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			wpss_log( sprintf( 'Connect: failed to offset order %d; vendor %d may be credited twice.', (int) $order->id, $vendor_id ), 'error' );
			return;
		}

		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Resolve the percentage commission rate for an order context.
	 *
	 * Checks for a vendor-specific rate first (when enabled), then falls back to
	 * the global platform fee, and finally runs the `wpss_commission_rate`
	 * filter — the seam Pro's tiered rules and subscription-plan override hook.
	 * Static so every creation-time surface resolves the rate identically to
	 * completion-time recording.
	 *
	 * @since 1.2.2 Made static; shared by compute_breakdown() and all callers.
	 *
	 * @param object $order Order (or order-like) object exposing vendor_id and service_id.
	 * @return float Commission rate percentage.
	 */
	private static function resolve_commission_rate( object $order ): float {
		global $wpdb;

		$rate      = null;
		$vendor_id = (int) ( $order->vendor_id ?? 0 );

		// Check if per-vendor rates are enabled in commission settings.
		$commission_settings = get_option( 'wpss_commission', array() );
		$enable_vendor_rates = ! empty( $commission_settings['enable_vendor_rates'] );

		if ( $enable_vendor_rates && $vendor_id > 0 ) {
			// Check for vendor-specific commission rate.
			$profiles_table = $wpdb->prefix . 'wpss_vendor_profiles';

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$vendor_rate = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT custom_commission_rate FROM {$profiles_table} WHERE user_id = %d",
					$vendor_id
				)
			);

			// Use vendor rate if set.
			if ( null !== $vendor_rate && '' !== $vendor_rate ) {
				$rate = (float) $vendor_rate;
			}
		}

		// Fall back to global commission rate if no vendor rate was applied.
		if ( null === $rate ) {
			$rate = self::get_global_commission_rate();
		}

		/**
		 * Filter the commission rate for a specific order.
		 *
		 * Allows for per-vendor or per-service commission overrides. Pro's
		 * TieredCommission (percentage rules) and subscription-plan override
		 * hook this filter; flat tiered fees use `wpss_commission_fee` instead.
		 *
		 * @param float  $rate       Commission rate percentage.
		 * @param object $order      Order object.
		 * @param int    $vendor_id  Vendor user ID.
		 * @param int    $service_id Service post ID.
		 */
		return (float) apply_filters(
			'wpss_commission_rate',
			$rate,
			$order,
			$vendor_id,
			(int) ( $order->service_id ?? 0 )
		);
	}

	/**
	 * Create wallet transaction for vendor earnings.
	 *
	 * @param int    $order_id   Order ID.
	 * @param int    $vendor_id  Vendor user ID.
	 * @param array  $commission Commission breakdown.
	 * @param string $currency   The order's currency; the store's when the order has none.
	 * @return bool Whether the credit is on the ledger.
	 */
	private function create_earnings_transaction( int $order_id, int $vendor_id, array $commission, string $currency = '' ): bool {
		global $wpdb;

		// An order keeps the currency it was placed in, as tips and Connect already book it.
		$currency = '' !== $currency ? strtoupper( $currency ) : wpss_get_currency();

		// Lock the vendor's wallet transactions to prevent balance race conditions.
		$wpdb->query( 'START TRANSACTION' );

		// Get current balance with row lock.
		$current_balance = (float) wpss_get_ledger_balance( (int) $vendor_id, true );

		$inserted = wpss_insert_ledger_row(
			array(
				'user_id'        => $vendor_id,
				'type'           => 'order_earning',
				'amount'         => $commission['vendor_earnings'],
				'balance_after'  => $current_balance + $commission['vendor_earnings'],
				'currency'       => $currency,
				'description'    => sprintf(
					/* translators: 1: order number, 2: amount the commission was taken from (before tax, after refunds), 3: commission rate */
					__( 'Earning from order #%1$s (%3$s%% commission on %2$s)', 'wp-sell-services' ),
					(string) ( wpss_get_order( $order_id )->order_number ?? '' ) ?: (string) $order_id,
					wpss_format_price( $commission['order_total'], $currency ),
					$commission['commission_rate']
				),
				'reference_type' => 'order',
				'reference_id'   => $order_id,
				'status'         => 'completed',
				// Same stamp the order's completed_at gets, so imported history lands in its own period.
				'created_at'     => wpss_order_timestamp( 'completed_at', $order_id ),
			)
		);

		if ( ! $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		return false !== $wpdb->query( 'COMMIT' );
	}

	/**
	 * Get order commission details.
	 *
	 * @param int $order_id Order ID.
	 * @return array|null Commission details or null if not found/calculated.
	 */
	public function get_order_commission( int $order_id ): ?array {
		$order = wpss_get_order( $order_id );

		if ( ! $order || empty( $order->vendor_earnings ) ) {
			return null;
		}

		return array(
			'order_total'     => wpss_order_commission_base( $order ),
			'commission_rate' => (float) $order->commission_rate,
			'platform_fee'    => (float) $order->platform_fee,
			'vendor_earnings' => (float) $order->vendor_earnings,
		);
	}

	/**
	 * Get vendor commission summary.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return array{
	 *     total_orders: int,
	 *     total_revenue: float,
	 *     total_commission: float,
	 *     net_earnings: float,
	 *     avg_commission_rate: float
	 * }
	 */
	public function get_vendor_summary( int $vendor_id ): array {
		// The one revenue definition: paid orders net of refunds, commission
		// and earnings scaled by what was not refunded (wpss_get_revenue()).
		// Test sales included, as in the vendor's earnings (EarningsService) this summary must agree with.
		$revenue = wpss_get_revenue(
			array(
				'vendor_id'    => $vendor_id,
				'include_test' => true,
			)
		)[0] ?? null;

		return array(
			'total_orders'        => (int) ( $revenue->orders ?? 0 ),
			'total_revenue'       => (float) ( $revenue->revenue ?? 0 ),
			'total_commission'    => (float) ( $revenue->commission ?? 0 ),
			'net_earnings'        => (float) ( $revenue->vendor_earnings ?? 0 ),
			// Commission over the base it was taken on (fee + earnings, pre-tax): revenue includes tax, so dividing
			// by it understated the rate (19.05% on a 20% order with 5% tax). A rate, not money: two decimals.
			'avg_commission_rate' => ( (float) ( $revenue->commission ?? 0 ) + (float) ( $revenue->vendor_earnings ?? 0 ) ) > 0 ? round( $revenue->commission / ( $revenue->commission + $revenue->vendor_earnings ) * 100, 2 ) : 0.0, // not-money: a percentage.
		);
	}

	/**
	 * Get vendor's custom commission rate.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return float|null Custom commission rate or null if not set.
	 */
	public function get_vendor_commission_rate( int $vendor_id ): ?float {
		global $wpdb;

		$profiles_table = $wpdb->prefix . 'wpss_vendor_profiles';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rate = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT custom_commission_rate FROM {$profiles_table} WHERE user_id = %d",
				$vendor_id
			)
		);

		if ( null === $rate || '' === $rate ) {
			return null;
		}

		return (float) $rate;
	}

	/**
	 * Set vendor's custom commission rate.
	 *
	 * @param int        $vendor_id Vendor user ID.
	 * @param float|null $rate      Commission rate percentage (0-100), or null to use global rate.
	 * @return bool True on success, false on failure.
	 */
	public function set_vendor_commission_rate( int $vendor_id, ?float $rate ): bool {
		global $wpdb;

		$profiles_table = $wpdb->prefix . 'wpss_vendor_profiles';

		// Validate rate if provided.
		if ( null !== $rate && ( $rate < 0 || $rate > 100 ) ) {
			return false;
		}

		$old = $this->get_vendor_commission_rate( $vendor_id );

		if ( null === $rate ) {
			// Reset to global: set column to SQL NULL.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$profiles_table} SET custom_commission_rate = NULL, updated_at = %s WHERE user_id = %d",
					current_time( 'mysql', true ),
					$vendor_id
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->update(
				$profiles_table,
				array(
					'custom_commission_rate' => $rate,
					'updated_at'             => current_time( 'mysql', true ),
				),
				array( 'user_id' => $vendor_id ),
				array( '%f', '%s' ),
				array( '%d' )
			);
		}

		if ( false !== $result && $old !== $rate ) {
			/**
			 * Fires when a vendor's own commission rate changes.
			 *
			 * @since 1.9.2
			 *
			 * @param int        $vendor_id Vendor user ID.
			 * @param float|null $old       Previous rate; null means the global rate.
			 * @param float|null $rate      New rate; null means the global rate.
			 */
			do_action( 'wpss_vendor_commission_rate_changed', $vendor_id, $old, $rate );
		}

		return false !== $result;
	}

	/**
	 * Get effective commission rate for a vendor.
	 *
	 * Returns the vendor's custom rate if set, otherwise returns the global platform fee.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return array{rate: float, is_custom: bool} Rate and whether it's a custom rate.
	 */
	public function get_effective_vendor_rate( int $vendor_id ): array {
		$custom_rate = $this->get_vendor_commission_rate( $vendor_id );

		if ( null !== $custom_rate ) {
			return array(
				'rate'      => $custom_rate,
				'is_custom' => true,
			);
		}

		return array(
			'rate'      => self::get_global_commission_rate(),
			'is_custom' => false,
		);
	}

	/**
	 * Get the global commission rate from settings.
	 *
	 * Reads from wpss_commission (new) with fallback to wpss_general (old)
	 * for backward compatibility.
	 *
	 * @return float Commission rate percentage.
	 */
	public static function get_global_commission_rate(): float {
		// Primary location: wpss_commission (new structure).
		$commission_settings = get_option( 'wpss_commission', array() );
		if ( isset( $commission_settings['commission_rate'] ) ) {
			return (float) $commission_settings['commission_rate'];
		}

		// Fallback: wpss_general (old structure for backward compatibility).
		$general_settings = get_option( 'wpss_general', array() );
		if ( isset( $general_settings['platform_fee_percentage'] ) ) {
			return (float) $general_settings['platform_fee_percentage'];
		}

		// Default.
		return 10.0;
	}

	/**
	 * Backfill commission for existing completed orders.
	 *
	 * Use this for migration when commission tracking is added to existing installation.
	 *
	 * @param int $batch_size Number of orders to process per batch.
	 * @return array{processed: int, remaining: int}
	 */
	public function backfill_commissions( int $batch_size = 50 ): array {
		global $wpdb;

		$orders_table = $wpdb->prefix . 'wpss_orders';

		// Get orders without commission calculated.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$orders = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$orders_table}
				WHERE status = %s
					AND vendor_earnings IS NULL
				LIMIT %d",
				ServiceOrder::STATUS_COMPLETED,
				$batch_size
			)
		);

		$processed = 0;
		foreach ( $orders as $order_id ) {
			if ( $this->record( (int) $order_id ) ) {
				++$processed;
			}
		}

		// Count remaining.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$remaining = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$orders_table}
				WHERE status = %s AND vendor_earnings IS NULL",
				ServiceOrder::STATUS_COMPLETED
			)
		);

		return array(
			'processed' => $processed,
			'remaining' => $remaining,
		);
	}
}
