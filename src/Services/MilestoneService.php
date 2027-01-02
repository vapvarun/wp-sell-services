<?php
/**
 * Milestone Service
 *
 * Paid-milestone sub-order flow. Vendor breaks an active order into named
 * phases, each priced independently; the buyer pays each phase up front
 * via the same pay_order checkout tips and extensions use; vendor then
 * delivers and buyer approves the delivery.
 *
 * Pattern reuse:
 *   - Storage: each milestone IS a row on wpss_orders with platform='milestone'
 *     and platform_order_id pointing at the parent service order. Title,
 *     description, deliverables, and sort_order live in the sub-order's
 *     `meta` JSON — same place tip and extension already store their
 *     feature-specific fields. No separate milestone table or post meta.
 *   - Status: the sub-order's own `status` column drives the milestone
 *     lifecycle, so there is a single source of truth. No parallel status
 *     enum that can drift.
 *       pending_payment   = vendor proposed, buyer has not paid yet
 *       in_progress       = buyer paid, vendor working
 *       pending_approval  = vendor submitted delivery, awaiting buyer
 *       completed         = buyer approved
 *       cancelled         = declined before payment / abandoned / parent cancelled
 *   - Payment: commission is applied at payment time (wpss_order_paid),
 *     same as tips and extensions, so the vendor's wallet sees the money
 *     the moment the gateway confirms. Approval is purely a delivery
 *     confirmation — no money moves at approval.
 *   - Revisions: the buyer uses Request changes on the phase page, which
 *     also stops the automatic approval; a chat message does not. The
 *     vendor re-submits and the milestone flips back to pending_approval.
 *
 * @package WPSellServices\Services
 * @since   1.1.0
 */

declare(strict_types=1);


namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Models\Message;
use WPSellServices\Models\ServiceOrder;

/**
 * Manages paid milestone sub-orders.
 *
 * @since 1.1.0
 */
class MilestoneService {

	/**
	 * Platform marker stamped on wpss_orders rows for milestone sub-orders.
	 *
	 * Checked by checkout, stats filters, notification gating, sales/orders
	 * list routing, and email gating to treat milestone sub-orders as
	 * phases of a parent service order rather than standalone orders.
	 *
	 * Aliases the canonical sub-order type on the ServiceOrder model so the
	 * value has a single source of truth.
	 */
	public const ORDER_TYPE = ServiceOrder::SUB_ORDER_TYPE_MILESTONE;

	/**
	 * Wallet-transaction type for milestone earnings.
	 *
	 * Stored alongside 'tip', 'extension', and 'order_earning' so the
	 * LedgerExporter and analytics surfaces can distinguish phase
	 * payments from base-order earnings.
	 */
	public const TYPE_MILESTONE = 'milestone';

	/**
	 * Cron hook that sweeps abandoned pending-payment milestone sub-orders.
	 */
	public const CLEANUP_HOOK = 'wpss_cleanup_abandoned_milestones';

	/**
	 * Hours after which an unpaid milestone is marked cancelled. Mirrors
	 * the tip / extension contract so an unpaid proposal never permanently
	 * blocks the vendor's planning surface.
	 */
	public const ABANDON_AFTER_HOURS = 48;

	/**
	 * Statuses in which a phase asks nothing more of anyone, so the next one opens.
	 *
	 * @since 2.1.1
	 * @var string[]
	 */
	private const FINISHED_STATUSES = array( ServiceOrder::STATUS_COMPLETED, ServiceOrder::STATUS_CANCELLED, ServiceOrder::STATUS_REFUNDED );

	/**
	 * Projects repair_contracts() handles in one background run.
	 *
	 * @since 2.1.1
	 * @var int
	 */
	public const REPAIR_BATCH = 50;

	/**
	 * Register hooks. Called from the plugin bootstrap.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wpss_order_paid', array( $this, 'handle_order_paid' ), 20, 1 );
		add_action( 'wpss_order_status_completed', array( $this, 'close_unpaid_phases' ), 20, 1 );
		add_action( 'wpss_order_status_refunded', array( $this, 'close_unpaid_phases' ), 20, 1 );
		// Cleanup returns the count of cancelled rows for logging/tests; the
		// action discards it.
		add_action(
			self::CLEANUP_HOOK,
			function (): void {
				$this->cleanup_abandoned_milestones();
			}
		);
	}

	/**
	 * Gate wpss_order_paid to our platform marker.
	 *
	 * @param int $order_id Order ID that just transitioned to paid.
	 * @return void
	 */
	public function handle_order_paid( int $order_id ): void {
		$order = wpss_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( self::ORDER_TYPE !== ( $order->platform ?? '' ) ) {
			return;
		}
		$this->start_paid_phase( $order_id );
	}

	/**
	 * Propose a milestone — vendor creates the phase record (as a
	 * pending_payment sub-order) and the buyer gets a notification to
	 * Accept & Pay. Does not credit the vendor or start work — payment
	 * has to clear first.
	 *
	 * @param int    $parent_order_id Active parent service order being phased.
	 * @param int    $vendor_id       Vendor proposing (must own parent).
	 * @param string $title           Short name for the phase.
	 * @param string $description     What the buyer is paying for (shown on the card + receipt).
	 * @param float  $amount          Phase price in parent's currency.
	 * @param int    $days_to_deliver Delivery window in days (0 allowed; stored on due_date).
	 * @param string $deliverables    Optional itemised deliverables list (text).
	 * @param bool   $is_contract     True when this milestone is part of a predefined contract
	 *                                (Upwork-style proposal acceptance). Stored in meta so the
	 *                                abandon-cleanup cron knows to leave it alone.
	 * @param bool   $fire_hooks      When false, suppresses the `wpss_milestone_proposed`
	 *                                action so the caller can defer dispatch until after a
	 *                                surrounding DB transaction commits — avoids phantom
	 *                                emails landing in the buyer's inbox if the enclosing
	 *                                transaction rolls back.
	 * @return array{success: bool, milestone_id: int|null, checkout_url: string|null, message: string}
	 */
	public function propose( int $parent_order_id, int $vendor_id, string $title, string $description, float $amount, int $days_to_deliver, string $deliverables = '', bool $is_contract = false, bool $fire_hooks = true ): array {
		global $wpdb;

		$fail = static function ( string $message ): array {
			return array(
				'success'      => false,
				'milestone_id' => null,
				'checkout_url' => null,
				'message'      => $message,
			);
		};

		$title = sanitize_text_field( $title );
		if ( '' === $title ) {
			return $fail( __( 'Phase title is required.', 'wp-sell-services' ) );
		}

		if ( $amount <= 0 ) {
			return $fail( __( 'Phase amount must be greater than zero.', 'wp-sell-services' ) );
		}

		if ( $days_to_deliver < 0 ) {
			$days_to_deliver = 0;
		}

		$description  = sanitize_textarea_field( $description );
		$deliverables = sanitize_textarea_field( $deliverables );

		$parent = wpss_get_order( $parent_order_id );
		if ( ! $parent ) {
			return $fail( __( 'Parent order not found.', 'wp-sell-services' ) );
		}

		if ( $vendor_id !== (int) $parent->vendor_id ) {
			return $fail( __( 'Only the vendor can propose milestones on this order.', 'wp-sell-services' ) );
		}

		// A phase is new paid work for both sides, so both must be in good
		// standing, whichever door (AJAX, REST, contract acceptance) calls this.
		$standing = wpss_vendor_status_block( $vendor_id );
		if ( $standing ) {
			return $fail( $standing->get_error_message() );
		}

		if ( wpss_account_status_block( (int) $parent->customer_id ) ) {
			return $fail( __( 'This buyer cannot take on new purchases right now, so a phase cannot be proposed.', 'wp-sell-services' ) );
		}

		// Milestones are the payment model for custom, buyer-posted projects
		// (platform='request'). Fixed-price catalog orders top up via
		// Extensions instead, so there is one payment story per order and
		// the seller never has to choose between two overlapping tools.
		if ( 'request' !== ( $parent->platform ?? '' ) ) {
			return $fail( __( 'Milestones are available on custom-project orders only. For fixed-price service orders, use Extensions for extra work.', 'wp-sell-services' ) );
		}

		// Allowed while the parent is still being planned or actively
		// worked on. Cancelled or disputed parents cannot take new phases.
		$allowed_parent_statuses = array(
			ServiceOrder::STATUS_PENDING_REQUIREMENTS,
			ServiceOrder::STATUS_IN_PROGRESS,
			ServiceOrder::STATUS_LATE,
			ServiceOrder::STATUS_REVISION_REQUESTED,
			ServiceOrder::STATUS_PENDING_APPROVAL,
		);
		if ( ! in_array( $parent->status, $allowed_parent_statuses, true ) ) {
			return $fail( __( 'Milestones can only be proposed on active orders.', 'wp-sell-services' ) );
		}

		$orders_table = $wpdb->prefix . 'wpss_orders';
		$sort_order   = count( $this->get_for_parent( $parent_order_id ) ) + 1;
		$order_number = 'MS-' . strtoupper( wp_generate_password( 8, false, false ) );
		$currency     = ( $parent->currency ?: wpss_get_currency() );

		$due_date = null;
		if ( $days_to_deliver > 0 ) {
			$due_date = gmdate( 'Y-m-d H:i:s', time() + ( $days_to_deliver * DAY_IN_SECONDS ) );
		}

		// A phase of an accepted contract was agreed already, so only a new one is checked.
		$priced = $is_contract
			? \WPSellServices\Checkout\CheckoutIntentService::price_sub_order( 'milestone', $amount, (int) $parent->service_id, (int) $parent->vendor_id, $parent )
			: \WPSellServices\Checkout\CheckoutIntentService::price_proposed( 'milestone', $amount, $parent );
		if ( is_wp_error( $priced ) ) {
			return $fail( $priced->get_error_message() );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->insert(
			$orders_table,
			array(
				'order_number'      => $order_number,
				'customer_id'       => (int) $parent->customer_id,
				'vendor_id'         => (int) $parent->vendor_id,
				'service_id'        => (int) $parent->service_id,
				'platform'          => self::ORDER_TYPE,
				'platform_order_id' => $parent_order_id,
				'subtotal'          => $priced['subtotal'],
				'total'             => $priced['total'],
				'currency'          => $currency,
				'status'            => 'pending_payment',
				'payment_status'    => 'pending',
				'delivery_deadline' => $due_date,
				'vendor_notes'      => $description,
				'meta'              => wp_json_encode(
					array_merge(
						$priced['tax_meta'],
						array(
							'milestone'             => true,
							'parent_order_id'       => $parent_order_id,
							'title'                 => $title,
							'description'           => $description,
							'deliverables'          => $deliverables,
							'sort_order'            => $sort_order,
							'is_contract_milestone' => $is_contract,
						)
					)
				),
				'created_at'        => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%d', '%d', '%s', '%d', '%f', '%f', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			return $fail( __( 'Could not create phase. Please try again.', 'wp-sell-services' ) );
		}

		$milestone_id = (int) $wpdb->insert_id;
		$checkout_url = wpss_ensure_pay_order( $milestone_id );

		/**
		 * Fires when a milestone sub-order has been created and is awaiting
		 * the buyer's payment.
		 *
		 * @since 1.1.0
		 *
		 * @param int $milestone_id    Sub-order ID.
		 * @param int $parent_order_id Parent service order ID.
		 * @param int $vendor_id       Vendor who proposed it.
		 */
		if ( $fire_hooks ) {
			do_action( 'wpss_milestone_proposed', $milestone_id, $parent_order_id, $vendor_id );
		}

		return array(
			'success'      => true,
			'milestone_id' => $milestone_id,
			'checkout_url' => $checkout_url,
			'message'      => __( 'Phase sent to buyer.', 'wp-sell-services' ),
		);
	}

	/**
	 * A phase was paid: record its fee breakdown and start the work.
	 *
	 * The vendor is NOT credited here. A phase is earned when the buyer
	 * approves it, the same as an order on completion (owner decision,
	 * Basecamp 10336732073); until then the earnings show as clearing. It used
	 * to credit on payment, with nothing to stop the vendor withdrawing money
	 * for work nobody had seen.
	 *
	 * Idempotent on started_at, so a gateway webhook retry does nothing.
	 *
	 * @since 1.8.0
	 *
	 * @param int $milestone_id Sub-order ID.
	 * @return bool True if started, false if skipped.
	 */
	public function start_paid_phase( int $milestone_id ): bool {
		global $wpdb;

		$sub = wpss_get_order( $milestone_id );

		if ( ! $sub || self::ORDER_TYPE !== ( $sub->platform ?? '' ) ) {
			return false;
		}

		if ( 'paid' !== ( $sub->payment_status ?? '' ) && empty( $sub->paid_at ) ) {
			return false;
		}

		// An admin completed this phase before its payment was confirmed: credit
		// it now (credit_phase() is idempotent) instead of reopening it.
		if ( ServiceOrder::STATUS_COMPLETED === $sub->status ) {
			return $this->credit_phase( $milestone_id );
		}

		// Started once: a webhook retry finds started_at already set.
		if ( ! empty( $sub->started_at ) || (float) $sub->total <= 0 ) {
			return false;
		}

		$commission      = ( new CommissionService() )->calculate( $milestone_id );
		$vendor_earnings = (float) ( $commission['vendor_earnings'] ?? $sub->total );
		// The agreed days count from the payment, not from the day the phase was planned.
		$deadline = $this->deadline_from_now( $sub );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'wpss_orders',
			array(
				'status'            => ServiceOrder::STATUS_IN_PROGRESS,
				'started_at'        => current_time( 'mysql', true ),
				'updated_at'        => current_time( 'mysql', true ),
				'delivery_deadline' => $deadline,
				'original_deadline' => $deadline,
				'commission_rate'   => $commission['commission_rate'] ?? 0.0,
				'platform_fee'      => $commission['platform_fee'] ?? 0.0,
				'vendor_earnings'   => $vendor_earnings,
			),
			array( 'id' => $milestone_id )
		);
		$this->sync_contract( (int) $sub->platform_order_id );

		/**
		 * Fires after a milestone phase has been paid. The phase is now
		 * in_progress; the vendor is credited when the buyer approves it.
		 *
		 * @since 1.1.0
		 * @since 1.8.0 No longer means the vendor has been credited.
		 *
		 * @param int   $milestone_id    Sub-order ID.
		 * @param int   $parent_order_id Parent service order ID.
		 * @param int   $vendor_id       Vendor user ID.
		 * @param int   $customer_id     Buyer user ID.
		 * @param float $net_amount      What the vendor earns on approval.
		 */
		do_action(
			'wpss_milestone_paid',
			$milestone_id,
			(int) $sub->platform_order_id,
			(int) $sub->vendor_id,
			(int) $sub->customer_id,
			$vendor_earnings
		);

		return true;
	}

	/**
	 * Credit the vendor for a completed phase.
	 *
	 * The one writer of a phase's earnings: approve() calls it, and
	 * CommissionService::record() hands phases here when one is completed
	 * another way (a dispute ruling, an admin), so a phase is credited once
	 * whichever path finishes it. Idempotent on the ledger row, which also
	 * covers phases credited on payment before 1.8.0.
	 *
	 * @since 1.8.0
	 *
	 * @param int $milestone_id Sub-order ID.
	 * @return bool True when the phase is credited (now or before).
	 */
	public function credit_phase( int $milestone_id ): bool {
		global $wpdb;

		$sub = wpss_get_order( $milestone_id );

		if ( ! $sub || self::ORDER_TYPE !== ( $sub->platform ?? '' ) || ServiceOrder::STATUS_COMPLETED !== $sub->status ) {
			return false;
		}

		// An admin may complete an unpaid phase (phases are optional), but money
		// is never credited for payment that was not received.
		if ( 'paid' !== ( $sub->payment_status ?? '' ) && empty( $sub->paid_at ) ) {
			return false;
		}

		$txn_table = $wpdb->prefix . 'wpss_wallet_transactions';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$txn_table} WHERE type = %s AND reference_type = %s AND reference_id = %d LIMIT 1",
				self::TYPE_MILESTONE,
				'order',
				$milestone_id
			)
		);
		if ( $existing ) {
			return true;
		}

		// The locked split less anything refunded before this credit, or a fresh one when the phase was completed
		// before it was paid. A refund takes back what the order says the vendor earned, so both are saved together.
		$split = array_intersect_key(
			(array) ( new CommissionService() )->calculate( $milestone_id ),
			array_flip( array( 'commission_rate', 'platform_fee', 'vendor_earnings' ) )
		);

		$wpdb->query( 'START TRANSACTION' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! $split || false === $wpdb->update( $wpdb->prefix . 'wpss_orders', $split, array( 'id' => $milestone_id ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		$vendor_earnings = $split['vendor_earnings'];

		if ( $vendor_earnings <= 0 ) {
			$wpdb->query( 'COMMIT' );
			return false;
		}

		$meta     = $this->decode_meta( $sub );
		$inserted = wpss_insert_ledger_row(
			array(
				'user_id'        => (int) $sub->vendor_id,
				'type'           => self::TYPE_MILESTONE,
				'amount'         => $vendor_earnings,
				'balance_after'  => (float) wpss_get_ledger_balance( (int) $sub->vendor_id, true ) + $vendor_earnings,
				'currency'       => ( $sub->currency ?: wpss_get_currency() ),
				'description'    => sprintf(
					/* translators: 1: milestone title, 2: sub-order number */
					__( 'Milestone payment: %1$s (%2$s)', 'wp-sell-services' ),
					(string) ( $meta['title'] ?? $sub->order_number ),
					$sub->order_number
				),
				'reference_type' => 'order',
				'reference_id'   => $milestone_id,
				'status'         => 'completed',
				'created_at'     => current_time( 'mysql', true ),
			)
		);

		if ( ! $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		$wpdb->query( 'COMMIT' );

		do_action(
			'wpss_commission_recorded',
			$milestone_id,
			array(
				'order_total' => (float) $sub->total,
			) + $split,
			(int) $sub->vendor_id
		);

		return true;
	}

	/**
	 * Kept for callers from before 1.8.0.
	 *
	 * @deprecated 1.8.0 A phase is credited on approval (credit_phase()); payment only starts it.
	 *
	 * @param int $milestone_id Sub-order ID.
	 * @return bool
	 */
	public function credit_milestone_on_payment_complete( int $milestone_id ): bool {
		return $this->start_paid_phase( $milestone_id );
	}

	/**
	 * Vendor marks a milestone as delivered. Flips the sub-order to
	 * pending_approval so the buyer sees the approve button.
	 *
	 * Allowed from in_progress (normal submission) and pending_approval
	 * (re-submission after a chat revision). No separate 'rejected' state
	 * — revisions live in the conversation per product decision.
	 *
	 * @param int    $milestone_id Sub-order ID.
	 * @param int    $vendor_id    Vendor submitting (must own parent).
	 * @param string $note         Optional message shown to buyer with the delivery.
	 * @return array{success: bool, message: string}
	 */
	public function submit( int $milestone_id, int $vendor_id, string $note = '' ): array {
		global $wpdb;

		$sub = wpss_get_order( $milestone_id );
		if ( ! $sub || self::ORDER_TYPE !== ( $sub->platform ?? '' ) ) {
			return array(
				'success' => false,
				'message' => __( 'Phase not found.', 'wp-sell-services' ),
			);
		}

		if ( $vendor_id !== (int) $sub->vendor_id ) {
			return array(
				'success' => false,
				'message' => __( 'Only the vendor can submit this phase.', 'wp-sell-services' ),
			);
		}

		// Already waiting on the buyer: a repeat submit changes nothing and re-sends nothing.
		if ( ServiceOrder::STATUS_PENDING_APPROVAL === $sub->status ) {
			return array(
				'success' => true,
				'message' => __( 'Phase delivery submitted. Buyer has been notified.', 'wp-sell-services' ),
			);
		}

		// Late work is still work: the buyer has paid and waits for it.
		$allowed_submit_from = array(
			ServiceOrder::STATUS_IN_PROGRESS,
			ServiceOrder::STATUS_LATE,
			ServiceOrder::STATUS_REVISION_REQUESTED,
		);
		if ( ! in_array( $sub->status, $allowed_submit_from, true ) ) {
			return array(
				'success' => false,
				'message' => __( 'This phase cannot be submitted in its current state.', 'wp-sell-services' ),
			);
		}

		// Persist the note on the sub-order's meta so the buyer's receipt
		// view and the milestone-view template can surface it.
		$meta                 = $this->decode_meta( $sub );
		$meta['submit_note']  = sanitize_textarea_field( $note );
		$meta['submitted_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'wpss_orders',
			array(
				'status'     => ServiceOrder::STATUS_PENDING_APPROVAL,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $milestone_id )
		);
		OrderService::write_meta_keys( $milestone_id, array_intersect_key( $meta, array_flip( array( 'submit_note', 'submitted_at' ) ) ) + array( 'review_from' => null ) );

		$this->sync_contract( (int) $sub->platform_order_id );

		do_action( 'wpss_milestone_submitted', $milestone_id, (int) $sub->platform_order_id, $vendor_id, (int) $sub->customer_id );

		return array(
			'success' => true,
			'message' => __( 'Phase delivery submitted. Buyer has been notified.', 'wp-sell-services' ),
		);
	}

	/**
	 * Buyer approves the submitted delivery. Flips the sub-order to
	 * completed. No money moves — commission already settled at payment
	 * time. Approval is purely the delivery sign-off.
	 *
	 * @param int $milestone_id Sub-order ID.
	 * @param int $customer_id  Buyer user ID (must own parent).
	 * @return array{success: bool, message: string}
	 */
	public function approve( int $milestone_id, int $customer_id ): array {
		global $wpdb;

		$sub = wpss_get_order( $milestone_id );
		if ( ! $sub || self::ORDER_TYPE !== ( $sub->platform ?? '' ) ) {
			return array(
				'success' => false,
				'message' => __( 'Phase not found.', 'wp-sell-services' ),
			);
		}

		if ( $customer_id !== (int) $sub->customer_id ) {
			return array(
				'success' => false,
				'message' => __( 'Only the buyer can approve this phase.', 'wp-sell-services' ),
			);
		}

		if ( ServiceOrder::STATUS_PENDING_APPROVAL !== $sub->status ) {
			return array(
				'success' => false,
				'message' => __( 'Only submitted phases can be approved.', 'wp-sell-services' ),
			);
		}

		// The status is checked again in the write: the buyer and the daily sweep can answer at the same moment.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$approved = $wpdb->update(
			$wpdb->prefix . 'wpss_orders',
			array(
				'status'       => ServiceOrder::STATUS_COMPLETED,
				'completed_at' => current_time( 'mysql', true ),
				'updated_at'   => current_time( 'mysql', true ),
			),
			array(
				'id'     => $milestone_id,
				'status' => ServiceOrder::STATUS_PENDING_APPROVAL,
			)
		);

		if ( ! $approved ) {
			return array(
				'success' => false,
				'message' => __( 'Only submitted phases can be approved.', 'wp-sell-services' ),
			);
		}

		// Earned now: the phase is approved.
		$this->credit_phase( $milestone_id );

		do_action( 'wpss_milestone_approved', $milestone_id, (int) $sub->platform_order_id, (int) $sub->vendor_id, $customer_id );

		return array(
			'success' => true,
			'message' => __( 'Phase approved', 'wp-sell-services' ),
		);
	}

	/**
	 * Buyer asks for changes on a submitted phase.
	 *
	 * The mirror of approve(). Flips the phase back to revision_requested so
	 * the seller can work on it again - a state submit() has ALWAYS accepted
	 * as a valid from-state, which is the tell: the workflow was built to be
	 * entered and nothing ever entered it, so the buyer's only route was a
	 * link into the parent chat (Basecamp 10254720173).
	 *
	 * The reason goes into the PARENT conversation, because a phase has no
	 * thread of its own - that is where the seller is already reading, and it
	 * keeps one conversation per contract rather than one per phase.
	 *
	 * No revision counter: a phase carries no revisions_included, so counting
	 * down would invent a limit the buyer was never sold. Catalog orders keep
	 * theirs.
	 *
	 * @since 1.7.0
	 *
	 * @param int    $milestone_id Sub-order ID.
	 * @param int    $customer_id  Buyer user ID (must own the phase).
	 * @param string $reason       What the buyer wants changed.
	 * @return array{success: bool, message: string}
	 */
	public function request_revision( int $milestone_id, int $customer_id, string $reason = '' ): array {
		global $wpdb;

		$sub = wpss_get_order( $milestone_id );
		if ( ! $sub || self::ORDER_TYPE !== ( $sub->platform ?? '' ) ) {
			return array(
				'success' => false,
				'message' => __( 'Phase not found.', 'wp-sell-services' ),
			);
		}

		if ( $customer_id !== (int) $sub->customer_id ) {
			return array(
				'success' => false,
				'message' => __( 'Only the buyer can ask for changes on this phase.', 'wp-sell-services' ),
			);
		}

		if ( ServiceOrder::STATUS_PENDING_APPROVAL !== $sub->status ) {
			return array(
				'success' => false,
				'message' => __( 'Only a submitted phase can be sent back for changes.', 'wp-sell-services' ),
			);
		}

		$reason = sanitize_textarea_field( $reason );

		$meta                          = $this->decode_meta( $sub );
		$meta['revision_reason']       = $reason;
		$meta['revision_requested_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$wpdb->prefix . 'wpss_orders',
			array(
				'status'            => ServiceOrder::STATUS_REVISION_REQUESTED,
				// A revision gets the phase's own time again, as on any order (Basecamp 10336731826).
				'delivery_deadline' => $this->deadline_from_now( $sub ),
				'updated_at'        => current_time( 'mysql', true ),
			),
			array(
				'id'     => $milestone_id,
				'status' => ServiceOrder::STATUS_PENDING_APPROVAL,
			)
		);

		if ( 0 === $updated ) { // Approved in the meantime.
			return array(
				'success' => false,
				'message' => __( 'Only a submitted phase can be sent back for changes.', 'wp-sell-services' ),
			);
		}

		$this->sync_contract( (int) $sub->platform_order_id );
		if ( false !== $updated && ! OrderService::write_meta_keys( $milestone_id, array_intersect_key( $meta, array_flip( array( 'revision_reason', 'revision_requested_at' ) ) ) ) ) {
			$updated = false;
		}

		if ( false === $updated ) {
			wpss_log( "Milestone revision request failed: could not update phase {$milestone_id}.", 'error' );
			return array(
				'success' => false,
				'message' => __( 'Could not send this phase back. Please try again.', 'wp-sell-services' ),
			);
		}

		$parent_id = (int) $sub->platform_order_id;

		// Post into the parent thread so the seller reads it where they
		// already are. Labelled with the phase, because one thread now
		// carries messages about several of them.
		if ( '' !== $reason && $parent_id > 0 ) {
			$conversations = new ConversationService();
			$conversation  = $conversations->get_by_order( $parent_id );

			if ( $conversation ) {
				$phase_title = (string) ( $meta['title'] ?? '' );
				$body        = $phase_title
					/* translators: 1: phase title, 2: what the buyer wants changed */
					? sprintf( __( 'Changes requested on %1$s: %2$s', 'wp-sell-services' ), $phase_title, $reason )
					: $reason;

				$conversations->send_message(
					$conversation->id,
					$customer_id,
					$body,
					array(),
					Message::TYPE_REVISION
				);
			}
		}

		/**
		 * Fires when a buyer sends a milestone phase back for changes.
		 *
		 * @since 1.7.0
		 *
		 * @param int    $milestone_id Phase sub-order ID.
		 * @param int    $parent_id    Parent contract order ID.
		 * @param int    $vendor_id    Seller who must act.
		 * @param int    $customer_id  Buyer who asked.
		 * @param string $reason       What the buyer wants changed.
		 */
		do_action( 'wpss_milestone_revision_requested', $milestone_id, $parent_id, (int) $sub->vendor_id, $customer_id, $reason );

		return array(
			'success' => true,
			'message' => __( 'Sent back to the vendor with your notes.', 'wp-sell-services' ),
		);
	}

	/**
	 * Buyer declines an unpaid milestone. Cancels the sub-order so the
	 * vendor can propose a revised one. After payment, cancellation has
	 * to go through the dispute flow — money has already moved.
	 *
	 * @param int $milestone_id Sub-order ID.
	 * @param int $customer_id  Buyer user ID (must own parent).
	 * @return array{success: bool, message: string}
	 */
	public function decline( int $milestone_id, int $customer_id ): array {
		global $wpdb;

		$sub = wpss_get_order( $milestone_id );
		if ( ! $sub || self::ORDER_TYPE !== ( $sub->platform ?? '' ) ) {
			return array(
				'success' => false,
				'message' => __( 'Phase not found.', 'wp-sell-services' ),
			);
		}

		if ( $customer_id !== (int) $sub->customer_id ) {
			return array(
				'success' => false,
				'message' => __( 'Only the buyer can decline this phase.', 'wp-sell-services' ),
			);
		}

		if ( ServiceOrder::STATUS_CANCELLED === $sub->status ) {
			return array(
				'success' => false,
				'message' => __( 'This phase has already been declined.', 'wp-sell-services' ),
			);
		}

		if ( 'pending_payment' !== $sub->status ) {
			return array(
				'success' => false,
				'message' => __( 'This phase has already been paid and cannot be declined here. Open a dispute if there is a problem.', 'wp-sell-services' ),
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'wpss_orders',
			array(
				'status'     => 'cancelled',
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'id'     => $milestone_id,
				'status' => 'pending_payment',
			)
		);

		do_action( 'wpss_milestone_declined', $milestone_id, (int) $sub->platform_order_id, $customer_id );
		/** This action is documented in src/Services/TippingService.php */
		do_action( 'wpss_unpaid_sub_order_closed', $milestone_id );

		return array(
			'success' => true,
			'message' => __( 'Phase declined.', 'wp-sell-services' ),
		);
	}

	/**
	 * Vendor deletes a milestone they proposed but the buyer has not paid.
	 * After payment, deletion is not allowed — the money has moved.
	 *
	 * @param int $milestone_id Sub-order ID.
	 * @param int $vendor_id    Vendor user ID.
	 * @return array{success: bool, message: string}
	 */
	public function delete_unpaid( int $milestone_id, int $vendor_id ): array {
		global $wpdb;

		$sub = wpss_get_order( $milestone_id );
		if ( ! $sub || self::ORDER_TYPE !== ( $sub->platform ?? '' ) ) {
			return array(
				'success' => false,
				'message' => __( 'Phase not found.', 'wp-sell-services' ),
			);
		}

		if ( $vendor_id !== (int) $sub->vendor_id ) {
			return array(
				'success' => false,
				'message' => __( 'Only the vendor can cancel this phase.', 'wp-sell-services' ),
			);
		}

		if ( 'pending_payment' !== $sub->status ) {
			return array(
				'success' => false,
				'message' => __( 'Only unpaid phases can be cancelled.', 'wp-sell-services' ),
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'wpss_orders',
			array(
				'status'     => 'cancelled',
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'id'     => $milestone_id,
				'status' => 'pending_payment',
			)
		);

		/**
		 * Fires when a milestone phase is cancelled rather than settled.
		 *
		 * Approving and declining a phase have always announced themselves, and
		 * the parent order's auto-complete check listens to both. Cancelling one
		 * announced nothing, so a project whose LAST open phase was cancelled
		 * was never re-checked and sat In Progress forever even though every
		 * phase was settled.
		 *
		 * @since 1.7.2
		 *
		 * @param int $milestone_id    Cancelled phase sub-order ID.
		 * @param int $parent_order_id Parent order ID.
		 */
		do_action( 'wpss_milestone_cancelled', $milestone_id, (int) $sub->platform_order_id );
		/** This action is documented in src/Services/TippingService.php */
		do_action( 'wpss_unpaid_sub_order_closed', $milestone_id );

		return array(
			'success' => true,
			'message' => __( 'Phase proposal cancelled.', 'wp-sell-services' ),
		);
	}

	/**
	 * Sweep abandoned pending-payment milestone sub-orders older than the
	 * abandon horizon. Matches the tip / extension cleanup contract.
	 *
	 * @return int Number of sub-orders cancelled.
	 */
	public function cleanup_abandoned_milestones(): int {
		global $wpdb;
		// Manual payments wait for the owner, so they are never abandoned. phpcs:ignore below: built from esc_sql()'d ids.
		$manual = wpss_manual_payment_sql();

		$orders_table = $wpdb->prefix . 'wpss_orders';
		$threshold    = gmdate( 'Y-m-d H:i:s', time() - ( self::ABANDON_AFTER_HOURS * HOUR_IN_SECONDS ) );

		// An offline payment (bank transfer) takes days, so it is never swept here:
		// the owner's Auto-Cancel setting on the offline gateway governs it, and
		// proof of payment already received exempts it (process_offline_auto_cancel).

		// Contract milestones (predefined at proposal acceptance) are NOT
		// auto-cancelled — long projects may legitimately sit between
		// phases for weeks while the vendor produces deliverables. Only
		// ad-hoc milestones the vendor proposed mid-flight without buyer
		// commitment go to the abandon-cron. The marker is stored in the
		// sub-order's meta JSON; we read that key (wpss_order_meta_sql) so the
		// cleanup stays a single SQL statement.

		/*
		 * Read the rows before updating them. The sweep is still one UPDATE,
		 * but the parents have to be known afterwards so each can be re-checked
		 * for completion - cancelling a project's last open phase from cron
		 * left it In Progress forever, exactly as cancelling it by hand did.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$doomed = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, platform_order_id
				FROM {$orders_table}
				WHERE platform = %s
				AND status = %s
				AND created_at < %s
				AND NOT {$manual}
				AND COALESCE( " . wpss_order_meta_sql( 'is_contract_milestone' ) . ", '' ) NOT IN ( %s, '1' )",
				self::ORDER_TYPE,
				'pending_payment',
				$threshold,
				'true'
			)
		);

		if ( ! $doomed ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$orders_table}
				SET status = 'cancelled', updated_at = %s
				WHERE platform = %s
				AND status = %s
				AND created_at < %s
				AND NOT {$manual}
				AND COALESCE( " . wpss_order_meta_sql( 'is_contract_milestone' ) . ", '' ) NOT IN ( %s, '1' )",
				current_time( 'mysql', true ),
				self::ORDER_TYPE,
				'pending_payment',
				$threshold,
				'true'
			)
		);

		foreach ( $doomed as $row ) {
			/** This action is documented in src/Services/MilestoneService.php */
			do_action( 'wpss_milestone_cancelled', (int) $row->id, (int) $row->platform_order_id );
			/** This action is documented in src/Services/TippingService.php */
			do_action( 'wpss_unpaid_sub_order_closed', (int) $row->id );
		}

		return $count;
	}

	/**
	 * What a milestone contract was agreed at and what has actually been paid.
	 *
	 * The parent carries total = 0 (the money lives on the phases), so every
	 * screen that shows the contract - the buyer's order page and the admin
	 * Financial Summary - reads it from here. A phase withdrawn from the contract
	 * (cancelled or declined) is left out; one is paid only when payment was
	 * received, whatever status an admin has since given it.
	 *
	 * @since 1.9.1
	 *
	 * @param int $parent_order_id Parent service order ID.
	 * @return array{total: float, paid: float, commission: float, earnings: float, count: int, paid_count: int}
	 */
	public function get_contract_totals( int $parent_order_id ): array {
		return $this->sum_contracts( array( $parent_order_id ) )[ $parent_order_id ];
	}

	/**
	 * The same totals for a page of orders, in one query: only the milestone contracts among them, by order ID.
	 *
	 * @since 2.1.1
	 *
	 * @param object[] $orders Order rows or models.
	 * @return array<int, array{total: float, paid: float, commission: float, earnings: float, count: int, paid_count: int}>
	 */
	public function get_contract_totals_for( array $orders ): array {
		// A contract's parent is a request order that carries no money itself.
		$parents = array_filter( $orders, static fn( $order ): bool => 'request' === ( $order->platform ?? '' ) && (float) $order->total <= 0 );

		return array_filter( $this->sum_contracts( array_map( 'intval', array_column( $parents, 'id' ) ) ), static fn( array $totals ): bool => $totals['count'] > 0 );
	}

	/**
	 * Add up the phases of each contract.
	 *
	 * @since 2.1.1
	 *
	 * @param int[] $parent_ids Parent order IDs.
	 * @return array<int, array{total: float, paid: float, commission: float, earnings: float, count: int, paid_count: int}>
	 */
	private function sum_contracts( array $parent_ids ): array {
		global $wpdb;

		if ( ! $parent_ids ) {
			return array();
		}

		$contracts = array_fill_keys(
			$parent_ids,
			array(
				'total'      => 0.0,
				'paid'       => 0.0,
				'commission' => 0.0,
				'earnings'   => 0.0,
				'count'      => 0,
				'paid_count' => 0,
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$phases = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, platform_order_id, status, payment_status, paid_at, total, refunded_amount, platform_fee, vendor_earnings
				FROM {$wpdb->prefix}wpss_orders
				WHERE platform = %s AND platform_order_id IN (" . implode( ',', array_fill( 0, count( $parent_ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- placeholders only.
				self::ORDER_TYPE,
				...$parent_ids
			)
		);
		wpss_get_credited_order_ids( array_map( 'intval', array_column( $phases, 'id' ) ) ); // One query for the reader below.

		foreach ( $phases as $phase ) {
			$status = (string) $phase->status;

			if ( in_array( $status, array( 'cancelled', 'rejected' ), true ) ) {
				continue;
			}

			$totals = &$contracts[ (int) $phase->platform_order_id ];

			++$totals['count'];
			$totals['total'] += (float) $phase->total;

			// Refunded was paid and came back, so it is contracted but no longer paid. What a phase paid, and its
			// commission and earnings, come from the one revenue reader, so a partly refunded phase counts its net.
			if ( 'paid' === $phase->payment_status && 'refunded' !== $status ) {
				$phase->id              = (int) $phase->id;
				$phase->refunded_amount = wpss_get_order_refunded_amount( $phase );
				$phase->platform_fee    = $phase->platform_fee ?? 0;
				$phase->vendor_earnings = $phase->vendor_earnings ?? 0;

				$money           = wpss_get_order_revenue( $phase );
				$totals['paid'] += $money->revenue;
				++$totals['paid_count'];
				$totals['commission'] += $money->commission;
				$totals['earnings']   += $money->vendor_earnings;
			}

			unset( $totals );
		}

		return $contracts;
	}

	/**
	 * Fetch all milestones on a parent order, ordered by the
	 * sort_order stored in each sub-order's meta JSON (fallback to
	 * created_at when sort_order is missing).
	 *
	 * Returns decorated rows with the meta fields already decoded so
	 * templates do not have to deal with the JSON shape.
	 *
	 * @param int $parent_order_id Parent service order ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_for_parent( int $parent_order_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wpss_orders
				WHERE platform = %s AND platform_order_id = %d
				ORDER BY created_at ASC, id ASC",
				self::ORDER_TYPE,
				$parent_order_id
			)
		);

		if ( empty( $rows ) ) {
			return array();
		}

		$decorated = array();
		foreach ( $rows as $row ) {
			// `meta` is a nullable column. The old guard tested `$row->meta ??
			// ''` for is_string but then compared the RAW value to '', so a
			// NULL meta passed both halves and fatalled in json_decode( null ).
			$meta_raw = is_string( $row->meta ?? null ) ? $row->meta : '';
			$decoded  = '' !== $meta_raw ? json_decode( $meta_raw, true ) : null;
			$meta     = is_array( $decoded ) ? $decoded : array();

			// This shape is what GET /milestones returns verbatim, so it
			// carries the minor units too. One currency for the whole row, so
			// they go in beside the floats rather than through
			// wpss_rest_money(), which would repeat 'currency' three times.
			$row_currency    = (string) $row->currency;
			$vendor_earnings = isset( $row->vendor_earnings ) ? (float) $row->vendor_earnings : null;
			$platform_fee    = isset( $row->platform_fee ) ? (float) $row->platform_fee : null;

			$decorated[] = array(
				'id'                    => (int) $row->id,
				'order_number'          => (string) $row->order_number,
				'status'                => (string) $row->status,
				'payment_status'        => (string) $row->payment_status,
				'amount'                => (float) $row->total,
				'amount_minor'          => wpss_amount_to_minor_units( (float) $row->total, $row_currency ),
				'refunded_amount'       => wpss_get_order_refunded_amount( $row ),
				'paid_at'               => $row->paid_at ?? null,
				'vendor_earnings'       => $vendor_earnings,
				'vendor_earnings_minor' => null !== $vendor_earnings ? wpss_amount_to_minor_units( $vendor_earnings, $row_currency ) : null,
				'platform_fee'          => $platform_fee,
				'platform_fee_minor'    => null !== $platform_fee ? wpss_amount_to_minor_units( $platform_fee, $row_currency ) : null,
				'currency'              => $row_currency,
				'title'                 => (string) ( $meta['title'] ?? '' ),
				'description'           => (string) ( $meta['description'] ?? ( $row->vendor_notes ?? '' ) ),
				'deliverables'          => (string) ( $meta['deliverables'] ?? '' ),
				'sort_order'            => (int) ( $meta['sort_order'] ?? 0 ),
				'submit_note'           => (string) ( $meta['submit_note'] ?? '' ),
				'submitted_at'          => $meta['submitted_at'] ?? null,
				'is_contract_milestone' => ! empty( $meta['is_contract_milestone'] ),
				'delivery_deadline'     => $row->delivery_deadline ?? null,
				'created_at'            => (string) $row->created_at,
				'completed_at'          => $row->completed_at ?? null,
				'is_locked'             => false, // overwritten in the lock-step pass below.
			);
		}

		usort(
			$decorated,
			static function ( array $a, array $b ): int {
				if ( $a['sort_order'] === $b['sort_order'] ) {
					return strcmp( $a['created_at'], $b['created_at'] );
				}
				return $a['sort_order'] <=> $b['sort_order'];
			}
		);

		// Lock-step gating: a pending_payment milestone is "locked" when any
		// earlier milestone (by sort_order) is still active. Buyer must close
		// out the prior phase (pay it, complete it, or cancel it) before the
		// next one becomes payable. Server-side guard in the checkout handler
		// enforces the same rule against URL tampering.
		$earlier_blocking = false;
		foreach ( $decorated as &$ms ) {
			if ( 'pending_payment' === $ms['status'] && $earlier_blocking ) {
				$ms['is_locked'] = true;
			}
			if ( ! in_array( $ms['status'], self::FINISHED_STATUSES, true ) ) {
				$earlier_blocking = true;
			}
		}
		unset( $ms );

		return $decorated;
	}

	/**
	 * Whether an order is a phased project: it carries no money and no delivery itself, its phases do.
	 *
	 * A fixed-price project with an extra phase is not one: it is paid and delivered like any order.
	 *
	 * @since 2.1.1
	 *
	 * @param object $order Order model or row.
	 * @return bool
	 */
	public function is_contract( object $order ): bool {
		return 'request' === ( $order->platform ?? '' ) && (float) $order->total <= 0 && array() !== $this->get_for_parent( (int) $order->id );
	}

	/**
	 * The phase a project is at: the first one that is not finished, with its number.
	 *
	 * @since 2.1.1
	 *
	 * @param int $parent_order_id Parent service order ID.
	 * @return array<string, mixed>|null A get_for_parent() row plus `number`; null when every phase is finished.
	 */
	public function get_current_phase( int $parent_order_id ): ?array {
		foreach ( $this->get_for_parent( $parent_order_id ) as $index => $phase ) {
			if ( ! in_array( $phase['status'], self::FINISHED_STATUSES, true ) ) {
				return $phase + array( 'number' => $index + 1 );
			}
		}

		return null;
	}

	/**
	 * Bring a phased project in line with its phases: completed when they all are, else due when the paid one is.
	 *
	 * While no phase is being worked on, the project waits for the buyer (payment or approval), so it has no due date
	 * and cannot be late. At least one phase must have been approved: a project whose phases were all cancelled stays open for a new proposal.
	 * A disputed project waits for its ruling.
	 *
	 * @since 2.1.1
	 *
	 * @param int $parent_order_id Parent service order ID.
	 * @return void
	 */
	public function sync_contract( int $parent_order_id ): void {
		global $wpdb;

		$parent = wpss_get_order( $parent_order_id );
		if ( ! $parent || in_array( $parent->status, array( ServiceOrder::STATUS_DISPUTED, ...self::FINISHED_STATUSES ), true ) || ! $this->is_contract( $parent ) ) {
			return;
		}

		$phase = $this->get_current_phase( $parent_order_id );

		if ( null === $phase ) {
			if ( in_array( ServiceOrder::STATUS_COMPLETED, array_column( $this->get_for_parent( $parent_order_id ), 'status' ), true ) ) {
				( new OrderService() )->update_status( $parent_order_id, ServiceOrder::STATUS_COMPLETED, __( 'All milestones on this custom-project order are complete.', 'wp-sell-services' ) );
			}
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'wpss_orders',
			array( 'delivery_deadline' => in_array( $phase['status'], array( ServiceOrder::STATUS_IN_PROGRESS, ServiceOrder::STATUS_LATE, ServiceOrder::STATUS_REVISION_REQUESTED ), true ) ? $phase['delivery_deadline'] : null ),
			array( 'id' => $parent_order_id )
		);
	}

	/**
	 * Cancel what is still unpaid when a phased project is closed early (a dispute ruling, an admin), so the
	 * buyer is not asked to pay for work on a finished project. A paid phase goes on as before.
	 *
	 * @since 2.1.1
	 *
	 * @param int $parent_order_id Parent service order ID.
	 * @return void
	 */
	public function close_unpaid_phases( int $parent_order_id ): void {
		$parent = wpss_get_order( $parent_order_id );
		if ( ! $parent || ! $this->is_contract( $parent ) ) {
			return;
		}

		foreach ( $this->get_for_parent( $parent_order_id ) as $phase ) {
			// A bank transfer may be on its way: the owner confirms or cancels that one.
			if ( 'pending_payment' === $phase['status'] && ! wpss_order_awaits_payment_confirmation( (int) $phase['id'] ) ) {
				$this->delete_unpaid( (int) $phase['id'], (int) $parent->vendor_id );
			}
		}
	}

	/**
	 * Set phased projects from before 2.1.1 free: marked late or delivered as a whole, they could not go on.
	 *
	 * Runs in the background, one batch at a time: a large site has thousands.
	 *
	 * @since 2.1.1
	 *
	 * @param int $after Last order ID of the batch before.
	 * @return void
	 */
	public function repair_contracts( int $after = 0 ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$parents = $wpdb->get_results( $wpdb->prepare( "SELECT id, status, platform, total FROM {$wpdb->prefix}wpss_orders WHERE id > %d AND platform = 'request' AND total <= 0 AND status IN ( 'in_progress', 'late', 'pending_approval', 'delivered', 'revision_requested' ) ORDER BY id ASC LIMIT %d", $after, self::REPAIR_BATCH ) );

		foreach ( $parents as $parent ) {
			if ( ! $this->is_contract( $parent ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $wpdb->prefix . 'wpss_orders', array( 'status' => ServiceOrder::STATUS_IN_PROGRESS ), array( 'id' => (int) $parent->id ) );
			$this->sync_contract( (int) $parent->id );
		}

		if ( self::REPAIR_BATCH === count( $parents ) ) {
			Scheduler::schedule_single( 'wpss_repair_contracts', time(), array( (int) end( $parents )->id ) );
		}
	}

	/**
	 * Start the review time of every phase already waiting for its buyer, now that phases auto-complete.
	 *
	 * Without this the first sweep after the update would approve old deliveries at once, with no reminder.
	 * The same goes for the sweep after the project's dispute ends.
	 *
	 * @since 2.1.1
	 *
	 * @param int $project_id Only the phases of this project; 0 for all.
	 * @return void
	 */
	public function restart_waiting_reviews( int $project_id = 0 ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wpss_orders SET meta = JSON_SET( meta, '$.review_from', %s ), updated_at = updated_at WHERE platform = %s AND status = %s AND JSON_VALID( meta ) AND ( 0 = %d OR platform_order_id = %d )", current_time( 'mysql', true ), self::ORDER_TYPE, ServiceOrder::STATUS_PENDING_APPROVAL, $project_id, $project_id ) );
	}

	/**
	 * A phase's due date when its agreed days start now.
	 *
	 * The days are read back from the dates the phase already has: planned to due, or started to first due.
	 *
	 * @since 2.1.1
	 *
	 * @param ServiceOrder $sub Phase sub-order.
	 * @return string|null UTC datetime; null for a phase without a delivery time.
	 */
	private function deadline_from_now( ServiceOrder $sub ): ?string {
		$from = $sub->original_deadline ? $sub->started_at : $sub->created_at;
		$due  = $sub->original_deadline ?? $sub->delivery_deadline;

		if ( ! $from || ! $due ) {
			return null;
		}

		$days = max( 1, (int) round( ( $due->getTimestamp() - $from->getTimestamp() ) / DAY_IN_SECONDS ) ); // not-money: days

		return gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );
	}

	/**
	 * Whether a specific milestone is currently locked from buyer payment by
	 * an earlier milestone in the same parent's lock-step sequence.
	 *
	 * Used by the checkout handler to reject `?pay_order=` URLs against
	 * out-of-order milestones — the visible UI hides those Pay buttons but
	 * a buyer could craft the URL by hand without a server-side check.
	 *
	 * @param int $milestone_id Sub-order ID.
	 * @return bool True if locked, false if either terminal or eligible to pay.
	 */
	public function is_locked( int $milestone_id ): bool {
		$sub = wpss_get_order( $milestone_id );
		if ( ! $sub || self::ORDER_TYPE !== ( $sub->platform ?? '' ) ) {
			return false;
		}
		$parent_id = (int) ( $sub->platform_order_id ?? 0 );
		if ( ! $parent_id ) {
			return false;
		}
		foreach ( $this->get_for_parent( $parent_id ) as $row ) {
			if ( (int) $row['id'] === $milestone_id ) {
				return (bool) $row['is_locked'];
			}
		}
		return false;
	}

	/**
	 * Small helper to decode a sub-order's meta JSON safely. Returns an
	 * empty array when the column is null, an empty string, or invalid
	 * JSON, so callers can merge into it unconditionally.
	 *
	 * @param ServiceOrder|object $sub Sub-order row.
	 * @return array<string, mixed>
	 */
	private function decode_meta( object $sub ): array {
		$raw = $sub->meta ?? '';
		if ( is_array( $raw ) ) {
			return $raw;
		}
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}
}
