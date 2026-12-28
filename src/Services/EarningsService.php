<?php
/**
 * Earnings Service
 *
 * Handles vendor earnings, withdrawals, and payout tracking.
 *
 * @package WPSellServices\Services
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Models\ServiceOrder;

/**
 * Manages vendor earnings and payouts.
 *
 * @since 1.0.0
 */
class EarningsService {

	/**
	 * Withdrawal statuses.
	 */
	public const WITHDRAWAL_PENDING   = 'pending';
	public const WITHDRAWAL_APPROVED  = 'approved';
	public const WITHDRAWAL_COMPLETED = 'completed';
	public const WITHDRAWAL_REJECTED  = 'rejected';
	public const WITHDRAWAL_CANCELLED = 'cancelled';

	/** Marks that the auto-withdrawal schedule is the single-action chain, not a recurring action. */
	private const AUTO_WITHDRAWAL_CHAIN = 'single';

	/**
	 * Earnings grouping periods (consumed by get_by_period() and the REST
	 * `period` filter). Canonical source for both.
	 */
	public const PERIOD_DAY   = 'day';
	public const PERIOD_WEEK  = 'week';
	public const PERIOD_MONTH = 'month';
	public const PERIOD_YEAR  = 'year';

	/**
	 * Get vendor earnings summary.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return array Earnings summary.
	 */
	public function get_summary( int $vendor_id ): array {
		global $wpdb;
		$orders_table      = $wpdb->prefix . 'wpss_orders';
		$withdrawals_table = $wpdb->prefix . 'wpss_withdrawals';

		// Earnings credited less than clearance_days ago are not yet available
		// for withdrawal. One authority for the value (see get_clearance_days).
		$clearance_days = self::get_clearance_days();

		// THE WALLET LEDGER IS THE AUTHORITY FOR EARNED MONEY.
		//
		// This used to derive earnings from wpss_orders (SUM of vendor_earnings
		// over completed orders) while the wallet UI derived them from
		// wpss_wallet_transactions. The two could not agree: any ledger entry
		// with no matching order row — a manual adjustment, a tip credit, an
		// order reversal — moved one number and not the other, so a vendor was
		// shown one balance and gated on a different one.
		//
		// wpss_get_ledger_balance() is now the single formula (see the free
		// manifest's money_authorities section). It is net of withdrawals:
		// completed withdrawals are debited into the ledger by
		// record_withdrawal_debit(), so they must NOT be subtracted again below.
		$ledger_balance = wpss_get_ledger_balance( $vendor_id );

		// Order count is presentational only — it labels the earnings card and
		// never feeds the balance, so it may still come from the orders table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$completed = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) as order_count
				FROM {$orders_table}
				WHERE vendor_id = %d AND status = %s AND " . wpss_order_rows_sql(),
				$vendor_id,
				ServiceOrder::STATUS_COMPLETED
			)
		);

		// Lifetime credits net of reversals, for display: the same SUM the
		// vendor profile row caches, so the two cannot disagree.
		$txn_table    = $wpdb->prefix . 'wpss_wallet_transactions';
		$debit_types  = wpss_get_ledger_not_earned_types_sql();
		$total_earned = wpss_get_ledger_total_earned( $vendor_id );

		// Credits still inside the clearance window are not withdrawable yet.
		// Derived from the ledger (not from orders' completed_at) so that tips,
		// milestones and extension credits observe clearance too — the
		// orders-derived version silently exempted all three.
		//
		// `amount > 0` is essential, not decorative. Reversal rows
		// ('order_reversal') are NOT in the debit-types list — they carry a
		// NEGATIVE amount instead — so without this guard a reversal landing
		// inside the clearance window would be summed as a clearance "credit",
		// and available = ledger - in_clearance would ADD the debt straight
		// back. A vendor refunded on already-withdrawn money would read $0.00
		// owed instead of -$90.00.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$in_clearance = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount), 0) FROM {$txn_table}
				WHERE user_id = %d AND status = 'completed'
				AND type NOT IN ({$debit_types})
				AND amount > 0
				AND created_at > %s",
				$vendor_id,
				gmdate( 'Y-m-d H:i:s', time() - $clearance_days * DAY_IN_SECONDS )
			)
		);

		// Clearing: the vendor's share of paid orders not credited yet, by the
		// one revenue definition - so Total earned + Clearing equals the Sales
		// earnings figure. It listed three statuses by hand and read $0 for
		// delivered, awaiting-requirements, late and disputed work (Basecamp
		// 10336467813).
		$pending = (float) ( wpss_get_revenue(
			array(
				'vendor_id'    => $vendor_id,
				'uncredited'   => true,
				'include_test' => true, // Earnings count test sales, so a test checkout walks to a payout.
			)
		)[0]->vendor_earnings ?? 0 );

		// Get withdrawn amount.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$withdrawn = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount), 0) FROM {$withdrawals_table}
				WHERE vendor_id = %d AND status = %s",
				$vendor_id,
				self::WITHDRAWAL_COMPLETED
			)
		);

		// Get pending withdrawals.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$pending_withdrawal = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount), 0) FROM {$withdrawals_table}
				WHERE vendor_id = %d AND status IN (%s, %s)",
				$vendor_id,
				self::WITHDRAWAL_PENDING,
				self::WITHDRAWAL_APPROVED
			)
		);

		$withdrawn = (float) $withdrawn;

		/**
		 * Money a payout rail has sent or committed but not yet debited to the ledger.
		 *
		 * A PayPal batch item in flight is a withdrawal in progress: counted here, a
		 * vendor cannot ask for the same money again by hand or through the auto run.
		 *
		 * shortcut: a payout rail reserves under its own lock, not the withdrawal
		 * writer's, so a batch and a request in the same instant can both read the full
		 * balance; the paid debit then shows as a negative balance. Share one lock if
		 * rails ever pay without an admin starting the batch.
		 *
		 * @since 1.9.2
		 *
		 * @param float $reserved  Amount reserved so far.
		 * @param int   $vendor_id Vendor user ID.
		 */
		$reserved           = max( 0.0, (float) apply_filters( 'wpss_vendor_reserved_payouts', 0.0, $vendor_id ) );
		$pending_withdrawal = (float) $pending_withdrawal + $reserved;

		// $ledger_balance is ALREADY net of completed withdrawals — subtracting
		// $withdrawn here would debit them twice. Only still-open requests
		// (pending / approved, plus payout-rail reservations) need reserving,
		// because those have not reached the ledger yet.
		// NOT clamped to zero. A refund reverses the vendor's earnings, and if
		// they had already withdrawn that money the balance goes NEGATIVE —
		// which is the correct record of a debt to the platform. Because the
		// balance is a SUM over the ledger, future earnings pay it down
		// automatically with no separate collection machinery.
		//
		// Clamping hid the debt and let the vendor start earning again as if
		// nothing had happened, so the platform silently ate every refund on
		// already-withdrawn money.
		//
		// Money in clearance pays a debt first, so only what is left of it is held back: a seller
		// $59.50 short with $40.50 clearing owes $59.50, not $100 (Basecamp 10638518547).
		$net       = $ledger_balance - $pending_withdrawal;
		$available = $net - min( $in_clearance, max( 0.0, $net ) );

		return array(
			'total_earned'       => $total_earned,
			'ledger_balance'     => $ledger_balance,
			'available_balance'  => $available,
			// Paid work not credited yet. Credited money still in clearance is in total_earned, so it is not added here.
			'pending_clearance'  => $pending,
			'in_clearance'       => $in_clearance,
			'withdrawn'          => $withdrawn,
			'pending_withdrawal' => $pending_withdrawal,
			'completed_orders'   => (int) $completed->order_count,
		);
	}

	/**
	 * Classify a vendor's balance so every surface renders the same states.
	 *
	 * Three templates need to answer "is this vendor in debt?" — the earnings
	 * card, the withdrawal form and the admin vendors list. Deriving it in each
	 * of them is how they drift apart, so it is derived once here.
	 *
	 * @since 1.2.3
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return string One of 'positive', 'zero' or 'negative'.
	 */
	public function get_balance_state( int $vendor_id ): string {
		return self::classify_balance( $this->get_summary( $vendor_id )['available_balance'] );
	}

	/**
	 * Classify an already-known balance figure.
	 *
	 * Same rule as {@see get_balance_state()} without the extra query, for
	 * callers that already hold a summary.
	 *
	 * @since 1.2.3
	 *
	 * @param float $available Available balance.
	 * @return string One of 'positive', 'zero' or 'negative'.
	 */
	public static function classify_balance( float $available ): string {
		// Sub-unit noise is not a debt: counted in the store currency's minor units, so a -0.004 float
		// never renders as "You owe $0.00" (and a three-decimal currency keeps its last digit).
		$available_m = wpss_amount_to_minor_units( $available );

		if ( $available_m < 0 ) {
			return 'negative';
		}

		return $available_m > 0 ? 'positive' : 'zero';
	}

	/**
	 * Backfill ledger debits for withdrawals completed before 1.2.3.
	 *
	 * The balance is now derived from the wallet ledger. On installs where
	 * nothing ever wrote a withdrawal debit (any free-only site — the debit
	 * used to live in Pro), every past payout is missing from the ledger, so
	 * each vendor's balance reads high by the total they have already been
	 * paid. Left unreconciled they could withdraw that money a second time.
	 *
	 * Idempotent, so it is safe to run repeatedly and safe on paired installs
	 * where Pro already wrote the rows: record_withdrawal_debit() matches on
	 * (reference_type, reference_id) and skips anything already present.
	 *
	 * @return array{scanned:int, written:int} Reconciliation counts.
	 */
	public function backfill_withdrawal_debits(): array {
		global $wpdb;

		$table = $wpdb->prefix . 'wpss_withdrawals';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$withdrawals = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s ORDER BY id ASC",
				self::WITHDRAWAL_COMPLETED
			)
		);

		$written = 0;

		foreach ( $withdrawals as $withdrawal ) {
			if ( $this->record_withdrawal_debit( (int) $withdrawal->id, self::WITHDRAWAL_COMPLETED, $withdrawal ) ) {
				++$written;
			}
		}

		if ( $written > 0 ) {
			wpss_log(
				sprintf(
					'Wallet ledger reconciliation: wrote %1$d missing withdrawal debit(s) across %2$d completed withdrawal(s).',
					$written,
					count( $withdrawals )
				)
			);
		}

		return array(
			'scanned' => count( $withdrawals ),
			'written' => $written,
		);
	}

	/**
	 * Debit the wallet ledger when a withdrawal completes.
	 *
	 * The ledger is the authority for the vendor balance, so a payout that
	 * never reaches it leaves the vendor's balance permanently inflated. This
	 * lives in FREE deliberately: it used to exist only in Pro
	 * (Integrations\Wallets\WalletManager), which meant a free-only site paid
	 * vendors out without ever debiting them, and the same install grew a
	 * different balance depending on whether Pro happened to be active.
	 *
	 * Idempotent on (reference_type, reference_id) rather than on transaction
	 * type, so the debit rows Pro already wrote as type 'debit' on existing
	 * installs are recognised and never doubled.
	 *
	 * @param int                         $withdrawal_id Withdrawal record ID.
	 * @param string                      $status        New withdrawal status.
	 * @param object|array<string, mixed> $withdrawal    Withdrawal row.
	 * @return bool True when a debit row was written.
	 */
	public function record_withdrawal_debit( int $withdrawal_id, string $status, $withdrawal ): bool {
		global $wpdb;

		if ( self::WITHDRAWAL_COMPLETED !== $status ) {
			return false;
		}

		$wpdb->query( 'START TRANSACTION' );

		$result = $this->insert_withdrawal_debit( $withdrawal_id, (object) $withdrawal );

		if ( 'failed' === $result ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		$wpdb->query( 'COMMIT' );

		return 'written' === $result;
	}

	/**
	 * Write the ledger debit row for a completed withdrawal — transactionless core.
	 *
	 * The caller MUST hold an open transaction: the idempotency check and the
	 * balance read (FOR UPDATE) are only race-safe under one. mark_paid() runs
	 * this inside the same transaction as the status flip, so a completed
	 * withdrawal without its debit can never be persisted;
	 * record_withdrawal_debit() wraps it for the hook/backfill callers.
	 *
	 * @param int    $withdrawal_id Withdrawal record ID.
	 * @param object $withdrawal    Withdrawal row.
	 * @return string 'written' when the debit row was inserted, 'skipped' when it
	 *                already exists (or the row is invalid), 'failed' on DB error
	 *                — the caller must roll back on 'failed'.
	 */
	private function insert_withdrawal_debit( int $withdrawal_id, object $withdrawal ): string {
		global $wpdb;

		$vendor_id = (int) ( $withdrawal->vendor_id ?? 0 );
		$amount    = (float) ( $withdrawal->amount ?? 0 );

		if ( $vendor_id <= 0 || $amount <= 0 ) {
			return 'skipped';
		}

		$txn_table = $wpdb->prefix . 'wpss_wallet_transactions';

		// Re-check under the row lock taken by wpss_get_ledger_balance(), so two
		// concurrent "mark paid" clicks cannot both write a debit.
		$current_balance = (float) wpss_get_ledger_balance( $vendor_id, true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$already = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$txn_table}
				WHERE user_id = %d AND reference_type = 'withdrawal' AND reference_id = %d",
				$vendor_id,
				$withdrawal_id
			)
		);

		if ( $already > 0 ) {
			return 'skipped';
		}

		// Amount is stored POSITIVE; the sign is applied on read by
		// wpss_get_ledger_balance(), which treats 'withdrawal' as a debit.
		$inserted = wpss_insert_ledger_row(
			array(
				'user_id'        => $vendor_id,
				'type'           => 'withdrawal',
				// abs() enforces the convention the comment above states rather
				// than trusting the caller. A negative withdrawal row is not a
				// smaller withdrawal, it is a credit.
				'amount'         => abs( $amount ),
				'balance_after'  => $current_balance - $amount,
				'currency'       => $withdrawal->currency ?? wpss_get_currency(),
				'description'    => sprintf(
					/* translators: %d: withdrawal ID */
					__( 'Withdrawal #%d paid', 'wp-sell-services' ),
					$withdrawal_id
				),
				'reference_type' => 'withdrawal',
				'reference_id'   => $withdrawal_id,
				'status'         => 'completed',
				'created_at'     => current_time( 'mysql', true ),
			),
		);

		if ( false === $inserted ) {
			return 'failed';
		}

		return 'written';
	}

	/**
	 * Write off a vendor's negative balance (admin decision).
	 *
	 * A negative balance is carried by default: nothing is deducted, the vendor
	 * cannot withdraw, and new earnings clear it. When the owner decides the debt
	 * will not be recovered, this posts ONE credit row that brings the balance
	 * back to exactly zero. The row type is not an earning
	 * (wpss_get_ledger_non_earning_types()), so Total earned does not move.
	 *
	 * Idempotent by state: the balance is re-read under the ledger lock, and a
	 * balance already at or above zero writes nothing, so a double click or a
	 * second admin cannot credit twice.
	 *
	 * @since 1.9.0
	 *
	 * @param int    $vendor_id Vendor user ID.
	 * @param string $reason    Why the debt is written off (required, kept in the ledger description).
	 * @param int    $admin_id  Admin user ID doing it.
	 * @return array{success: bool, code?: string, message: string, amount?: float}
	 */
	public function write_off_negative_balance( int $vendor_id, string $reason, int $admin_id ): array {
		global $wpdb;

		$reason = trim( sanitize_text_field( $reason ) );

		if ( $vendor_id <= 0 || ! get_userdata( $vendor_id ) ) {
			return array(
				'success' => false,
				'code'    => 'invalid_vendor',
				'message' => __( 'Vendor not found.', 'wp-sell-services' ),
			);
		}

		if ( '' === $reason ) {
			return array(
				'success' => false,
				'code'    => 'reason_required',
				'message' => __( 'A reason is required to write off a balance.', 'wp-sell-services' ),
			);
		}

		$wpdb->query( 'START TRANSACTION' );

		$balance = wpss_get_ledger_balance( $vendor_id, true );

		if ( wpss_amount_to_minor_units( $balance ) >= 0 ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'code'    => 'not_negative',
				'message' => __( 'This vendor does not have a negative balance.', 'wp-sell-services' ),
			);
		}

		// In the store currency's minor units, so a three-decimal currency writes off its last digit too.
		$amount    = wpss_amount_from_minor_units( abs( wpss_amount_to_minor_units( $balance ) ) );
		$ref_type  = 'write_off_' . $vendor_id;
		$txn_table = $wpdb->prefix . 'wpss_wallet_transactions';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$prior = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$txn_table} WHERE reference_type = %s", $ref_type )
		);

		$written = wpss_insert_ledger_row(
			array(
				'user_id'        => $vendor_id,
				'type'           => 'balance_write_off',
				'amount'         => $amount,
				'balance_after'  => 0.0,
				'description'    => sprintf(
					/* translators: %s: the admin's reason */
					__( 'Negative balance written off: %s', 'wp-sell-services' ),
					$reason
				),
				'reference_type' => $ref_type,
				'reference_id'   => $prior + 1,
			)
		);

		if ( ! $written ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'code'    => 'write_failed',
				'message' => __( 'The write-off could not be recorded.', 'wp-sell-services' ),
			);
		}

		$wpdb->query( 'COMMIT' );

		wpss_log( sprintf( 'Admin %d wrote off %s of vendor %d negative balance: %s', $admin_id, (string) $amount, $vendor_id, $reason ), 'info' );

		/**
		 * Fires after an admin writes off a vendor's negative balance.
		 *
		 * @since 1.9.0
		 *
		 * @param int    $vendor_id Vendor user ID.
		 * @param float  $amount    Amount written off (positive).
		 * @param string $reason    Admin's reason.
		 * @param int    $admin_id  Admin user ID.
		 */
		do_action( 'wpss_balance_written_off', $vendor_id, $amount, $reason, $admin_id );

		return array(
			'success' => true,
			'message' => __( 'Negative balance written off.', 'wp-sell-services' ),
			'amount'  => $amount,
		);
	}

	/**
	 * What a vendor can be paid now: the wallet, less what a payout rail has in flight.
	 *
	 * @since 2.1.1
	 *
	 * @param int  $vendor_id Vendor user ID.
	 * @param bool $lock      Lock the wallet rows (inside a transaction).
	 * @return float
	 */
	public static function payable_balance( int $vendor_id, bool $lock = false ): float {
		return wpss_get_ledger_balance( $vendor_id, $lock ) - max( 0.0, (float) apply_filters( 'wpss_vendor_reserved_payouts', 0.0, $vendor_id ) );
	}

	/**
	 * Mark a withdrawal as paid — THE terminal step of every payout rail.
	 *
	 * Manual admin clicks, bulk actions, the REST controller and (later) the
	 * Stripe/PayPal rails all finish a payout here, so no rail keeps its own
	 * bookkeeping (MONEY-FLOW.md rule 2.3). The status flip and the ledger
	 * debit commit in ONE transaction: a completed withdrawal without its
	 * debit can never be observed or persisted.
	 *
	 * Idempotent: the row lock serialises concurrent calls, and the loser
	 * re-reads a completed row and is refused — marking twice debits once.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $withdrawal_id Withdrawal record ID.
	 * @param string $note          Optional admin note.
	 * @return array{success: bool, message: string, code?: string} Result.
	 */
	public function mark_paid( int $withdrawal_id, string $note = '' ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_withdrawals';

		$wpdb->query( 'START TRANSACTION' );

		// Row lock FIRST: two admins will click "Mark paid" at the same time.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$withdrawal = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d FOR UPDATE", $withdrawal_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( ! $withdrawal ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => __( 'Withdrawal not found.', 'wp-sell-services' ),
				'code'    => 'not_found',
			);
		}

		// Only an approved request can be paid: approve first (the review
		// step), pay offline, then mark paid. A pending request is refused so
		// nobody pays out a request that was never looked at.
		if ( self::WITHDRAWAL_PENDING === $withdrawal->status ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => __( 'Approve this withdrawal before marking it paid.', 'wp-sell-services' ),
				'code'    => 'not_approved',
			);
		}

		if ( self::WITHDRAWAL_APPROVED !== $withdrawal->status ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => __( 'This withdrawal has already been finalised and can no longer be changed.', 'wp-sell-services' ),
				'code'    => 'already_finalised',
			);
		}

		// Solvency, re-checked at the moment the money moves.
		//
		// request_withdrawal() checks the balance when the vendor asks, and that
		// was the only check anywhere: neither approve nor this method looked
		// again. A request is legitimate when it is made and can stop being
		// legitimate before it is paid - a dispute refund or a chargeback lands
		// between the two and claws the earnings back. Reproduced: a vendor at
		// -134.04 had a 75.00 request approved and marked paid, ledger debit
		// written, ending at -209.04. The platform paid out money the vendor did
		// not have.
		//
		// Read under the row lock this transaction already holds, so two admins
		// paying two withdrawals at once cannot both see the same balance and
		// both pass. Compared against the ledger rather than available_balance:
		// available already subtracts this very withdrawal, so testing it here
		// would count the amount twice and refuse a vendor who can afford it.
		// Less what a payout rail has in flight (a PayPal batch not yet debited), the same filter
		// available_balance reads, or the same money is paid twice (Basecamp 10551463105).
		$ledger_balance = self::payable_balance( (int) $withdrawal->vendor_id, true );

		if ( wpss_amount_to_minor_units( $ledger_balance ) < wpss_amount_to_minor_units( (float) $withdrawal->amount ) ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: 1: withdrawal amount, 2: vendor's current wallet balance. */
					__( 'This withdrawal is %1$s but the vendor\'s balance is only %2$s, so paying it would put them in debt. Their balance may have changed since they asked - a refund or dispute can claw earnings back. Reject this request, or wait until they have earned enough to cover it.', 'wp-sell-services' ),
					wpss_format_price( (float) $withdrawal->amount ),
					wpss_format_price( $ledger_balance )
				),
				'code'    => 'insufficient_balance',
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$table,
			array(
				'status'       => self::WITHDRAWAL_COMPLETED,
				'admin_note'   => sanitize_textarea_field( $note ),
				'processed_at' => current_time( 'mysql', true ),
				'processed_by' => get_current_user_id(),
			),
			array( 'id' => $withdrawal_id ),
			array( '%s', '%s', '%s', '%d' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => __( 'Failed to update withdrawal.', 'wp-sell-services' ),
				'code'    => 'update_failed',
			);
		}

		$debit = $this->insert_withdrawal_debit( $withdrawal_id, $withdrawal );

		if ( 'failed' === $debit ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => __( 'The wallet ledger debit could not be written, so the withdrawal was left unchanged.', 'wp-sell-services' ),
				'code'    => 'debit_failed',
			);
		}

		$wpdb->query( 'COMMIT' );

		// Side effects only after commit — the money record is already safe.
		// The wpss_withdrawal_processed listener re-runs record_withdrawal_debit,
		// which finds the row we just wrote and skips (idempotent by design).
		$withdrawal = $this->as_processed( $withdrawal, self::WITHDRAWAL_COMPLETED, $note );

		$this->notify_withdrawal_processed( $withdrawal_id, self::WITHDRAWAL_COMPLETED, $withdrawal );

		/** This action is documented in process_withdrawal(). */
		do_action( 'wpss_withdrawal_processed', $withdrawal_id, self::WITHDRAWAL_COMPLETED, $withdrawal );

		return array(
			'success' => true,
			'message' => __( 'Withdrawal marked as paid.', 'wp-sell-services' ),
		);
	}

	/**
	 * Notify the vendor that their withdrawal changed state.
	 *
	 * Shared by mark_paid() and process_withdrawal() so the message and the
	 * notification type stay identical across every path.
	 *
	 * @param int    $withdrawal_id Withdrawal record ID.
	 * @param string $status        New withdrawal status.
	 * @param object $withdrawal    Withdrawal row (pre-transition).
	 * @return void
	 */
	private function notify_withdrawal_processed( int $withdrawal_id, string $status, object $withdrawal ): void {
		$notification_service = new NotificationService();
		$status_labels        = self::get_withdrawal_statuses();

		$notification_service->create(
			(int) $withdrawal->vendor_id,
			'withdrawal_' . $status,
			// One title per outcome, so the list and the type filter read apart: "approved" and "paid" are different news.
			match ( $status ) {
				self::WITHDRAWAL_COMPLETED => __( 'Withdrawal paid', 'wp-sell-services' ),
				self::WITHDRAWAL_APPROVED  => __( 'Withdrawal approved', 'wp-sell-services' ),
				self::WITHDRAWAL_REJECTED  => __( 'Withdrawal rejected', 'wp-sell-services' ),
				default                    => __( 'Withdrawal update', 'wp-sell-services' ),
			},
			// The owner can pay without being asked, so "paid" never says "your request".
			self::WITHDRAWAL_COMPLETED === $status
				/* translators: %s: amount */
				? sprintf( __( 'You have been paid %s.', 'wp-sell-services' ), wpss_format_price( (float) $withdrawal->amount ) )
				: sprintf(
					/* translators: 1: amount, 2: status */
					__( 'Your withdrawal request for %1$s has been %2$s.', 'wp-sell-services' ),
					wpss_format_price( (float) $withdrawal->amount ),
					strtolower( $status_labels[ $status ] ?? $status )
				),
			array( 'withdrawal_id' => $withdrawal_id )
		);
	}

	/**
	 * Get earnings history.
	 *
	 * @param int   $vendor_id Vendor user ID.
	 * @param array $args      Query arguments.
	 * @return array Earnings records.
	 */
	public function get_history( int $vendor_id, array $args = array() ): array {
		global $wpdb;
		$orders_table = $wpdb->prefix . 'wpss_orders';

		$defaults = array(
			'limit'      => 20,
			'offset'     => 0,
			'start_date' => '',
			'end_date'   => '',
			'status'     => ServiceOrder::STATUS_COMPLETED,
		);

		$args = wp_parse_args( $args, $defaults );

		$where  = array( 'vendor_id = %d' );
		$params = array( $vendor_id );

		if ( $args['status'] ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}

		// Site-time bounds against the UTC column.
		if ( $args['start_date'] ) {
			$where[]  = 'completed_at >= %s';
			$params[] = (string) wpss_datetime_input_to_utc( (string) $args['start_date'] );
		}

		if ( $args['end_date'] ) {
			$where[]  = 'completed_at <= %s';
			$params[] = (string) wpss_datetime_input_to_utc( (string) $args['end_date'] );
		}

		$where_clause = implode( ' AND ', $where );
		$params[]     = $args['limit'];
		$params[]     = $args['offset'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, order_number, service_id, product_type, total, vendor_earnings, commission_rate, platform_fee, status, completed_at, created_at
				FROM {$orders_table}
				WHERE {$where_clause}
				ORDER BY completed_at DESC
				LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);

		return array_map(
			function ( $order ) {
				$type  = wpss()->get_product_type( (string) ( $order->product_type ?: 'service' ) );
				$title = $type ? $type->get_title( (int) $order->service_id ) : '';
				// Use vendor_earnings when available (commission calculated), fall back to total for older orders.
				$amount = null !== $order->vendor_earnings ? (float) $order->vendor_earnings : (float) $order->total;
				return array(
					'id'              => (int) $order->id,
					'order_number'    => $order->order_number,
					'service_name'    => '' !== $title ? $title : __( 'Deleted service', 'wp-sell-services' ),
					'amount'          => $amount,
					'order_total'     => (float) $order->total,
					'commission_rate' => null !== $order->commission_rate ? (float) $order->commission_rate : null,
					'platform_fee'    => null !== $order->platform_fee ? (float) $order->platform_fee : null,
					'status'          => $order->status,
					'date'            => $order->completed_at ?: $order->created_at,
				);
			},
			$orders
		);
	}


	/**
	 * Request withdrawal.
	 *
	 * @param int    $vendor_id Vendor user ID.
	 * @param float  $amount    Amount to withdraw.
	 * @param string $method    Withdrawal method.
	 * @param array  $details   Method details (account info).
	 * @return array Result with success status.
	 */
	public function request_withdrawal( int $vendor_id, float $amount, string $method, array $details = array() ): array {
		$written = $this->write_withdrawal( $vendor_id, $amount, $method, $details, false );

		if ( empty( $written['success'] ) ) {
			return $written;
		}

		$withdrawal_id = (int) $written['withdrawal_id'];
		$amount        = (float) $written['amount']; // What was stored, in whole minor units.

		// Notify admin (respects email settings) and give the vendor a row.
		( new EmailService() )->send_withdrawal_notification( $vendor_id, $amount, $withdrawal_id );
		( new NotificationService() )->send(
			$vendor_id,
			'withdrawal_requested',
			array(
				'withdrawal_id' => $withdrawal_id,
				'amount'        => $amount,
				'action_url'    => wpss_get_dashboard_url( 'earnings' ),
			)
		);

		/**
		 * Fires when withdrawal is requested.
		 *
		 * @param int   $withdrawal_id Withdrawal ID.
		 * @param int   $vendor_id     Vendor user ID.
		 * @param float $amount        Amount.
		 */
		do_action( 'wpss_withdrawal_requested', $withdrawal_id, $vendor_id, $amount );

		return array(
			'success'       => true,
			'message'       => __( 'Withdrawal request submitted successfully.', 'wp-sell-services' ),
			'withdrawal_id' => $withdrawal_id,
			'amount'        => $amount,
		);
	}

	/**
	 * Record money the site owner has already sent to a vendor (PayPal, bank, anything),
	 * without waiting for the vendor to ask. Nothing is sent from the site.
	 *
	 * The same writer and the same mark_paid() as every other payout, so the lock, the balance
	 * and clearance check, the ledger debit, the email and the history are the same.
	 *
	 * @since 2.1.1
	 *
	 * @param int    $vendor_id Vendor user ID.
	 * @param float  $amount    Amount sent, up to the available balance.
	 * @param string $method    One of get_manual_methods().
	 * @param string $note      Payment reference; the vendor sees it.
	 * @return array{success: bool, message: string, code?: string, withdrawal_id?: int, amount?: float}
	 */
	public function record_payment( int $vendor_id, float $amount, string $method, string $note = '' ): array {
		if ( ! is_finite( $amount ) || wpss_amount_to_minor_units( $amount ) <= 0 ) {
			return array(
				'success' => false,
				'code'    => 'invalid_amount',
				'message' => __( 'Enter the amount you sent.', 'wp-sell-services' ),
			);
		}

		if ( ! isset( self::get_manual_methods()[ $method ] ) ) {
			return array(
				'success' => false,
				'code'    => 'invalid_method',
				'message' => __( 'Choose how you paid.', 'wp-sell-services' ),
			);
		}

		$written = $this->write_withdrawal( $vendor_id, $amount, $method, array(), false, true );

		if ( empty( $written['success'] ) ) {
			return $written;
		}

		$withdrawal_id = (int) $written['withdrawal_id'];
		$paid          = $this->mark_paid( $withdrawal_id, $note );

		if ( empty( $paid['success'] ) ) {
			// Nothing was debited, so the row must not stay behind as an open request.
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->prefix . 'wpss_withdrawals',
				array( 'status' => self::WITHDRAWAL_CANCELLED ),
				array(
					'id'     => $withdrawal_id,
					'status' => self::WITHDRAWAL_APPROVED,
				)
			);

			return $paid;
		}

		return array(
			'success'       => true,
			'message'       => $paid['message'],
			'withdrawal_id' => $withdrawal_id,
			'amount'        => (float) $written['amount'],
		);
	}

	/**
	 * What each vendor can be paid now, one row per vendor with a wallet.
	 *
	 * The same figures as get_summary(), read for a page of vendors in one query.
	 *
	 * shortcut: money inside a payout rail's batch (wpss_vendor_reserved_payouts) is taken off each
	 * row shown, not in the filter or its counts; move it into the query if batches ever stay open long.
	 *
	 * @since 2.1.1
	 *
	 * @param array{view?: string, search?: string, orderby?: string, order?: string, limit?: int, offset?: int} $args View is 'ready', 'hold', 'owes' or '' for all.
	 * @return array{items: array<int, array<string, mixed>>, counts: array<string, int>, total: int}
	 */
	public function get_balances( array $args = array() ): array {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'view'    => '',
				'search'  => '',
				'orderby' => 'available',
				'order'   => 'DESC',
				'limit'   => 20,
				'offset'  => 0,
			)
		);

		$clearance  = self::get_clearance_days() * DAY_IN_SECONDS;
		$debits     = wpss_get_ledger_debit_types_sql();
		$not_earned = wpss_get_ledger_not_earned_types_sql();
		$clearing   = "type NOT IN ({$not_earned}) AND amount > 0 AND created_at > %s";
		$cutoff     = gmdate( 'Y-m-d H:i:s', time() - $clearance );

		$from   = "(
			SELECT l.*, COALESCE( w.requested, 0 ) AS requested, COALESCE( w.paid, 0 ) AS paid, COALESCE( w.open_id, 0 ) AS open_id,
				l.ledger - l.on_hold - COALESCE( w.requested, 0 ) AS available, u.display_name, u.user_email
			FROM (
				SELECT user_id AS vendor_id,
					SUM( CASE WHEN type IN ( {$debits} ) THEN -ABS( amount ) ELSE amount END ) AS ledger,
					SUM( CASE WHEN {$clearing} THEN amount ELSE 0 END ) AS on_hold,
					MIN( CASE WHEN {$clearing} THEN created_at END ) AS first_hold
				FROM {$wpdb->prefix}wpss_wallet_transactions WHERE status = 'completed' AND user_id > 0 GROUP BY user_id
			) l
			LEFT JOIN (
				SELECT vendor_id,
					SUM( CASE WHEN status IN ( 'pending', 'approved' ) THEN amount ELSE 0 END ) AS requested,
					SUM( CASE WHEN status = 'completed' THEN amount ELSE 0 END ) AS paid,
					MAX( CASE WHEN status IN ( 'pending', 'approved' ) THEN id END ) AS open_id
				FROM {$wpdb->prefix}wpss_withdrawals GROUP BY vendor_id
			) w ON w.vendor_id = l.vendor_id
			LEFT JOIN {$wpdb->users} u ON u.ID = l.vendor_id
		) b";
		$where  = '1=1';
		$values = array( $cutoff, $cutoff );

		if ( '' !== $args['search'] ) {
			$like   = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where  = '( display_name LIKE %s OR user_email LIKE %s )';
			$values = array_merge( $values, array( $like, $like ) );
		}

		$views   = array(
			'ready' => 'available > 0 AND open_id = 0',
			'hold'  => 'available <= 0 AND open_id = 0 AND ledger >= 0 AND on_hold > 0',
			'owes'  => 'ledger < 0',
		);
		$columns = array(
			'available' => 'available',
			'on_hold'   => 'on_hold',
			'requested' => 'requested',
			'paid'      => 'paid',
			'vendor'    => 'display_name',
		);
		$orderby = $columns[ $args['orderby'] ] ?? 'available';
		$order   = 'ASC' === $args['order'] ? 'ASC' : 'DESC';
		$view    = isset( $views[ $args['view'] ] ) ? $args['view'] : '';
		$filter  = $view ? $views[ $view ] : '1=1';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- fragments are hardcoded or whitelisted; every value is bound.
		$counts = (array) $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS `all`, COALESCE( SUM( {$views['ready']} ), 0 ) AS ready, COALESCE( SUM( {$views['hold']} ), 0 ) AS hold, COALESCE( SUM( {$views['owes']} ), 0 ) AS owes FROM {$from} WHERE {$where}",
				$values
			),
			ARRAY_A
		);
		$rows   = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$from} WHERE {$where} AND {$filter} ORDER BY {$orderby} {$order}, vendor_id ASC LIMIT %d OFFSET %d",
				array_merge( $values, array( max( 1, (int) $args['limit'] ), max( 0, (int) $args['offset'] ) ) )
			)
		);
		// phpcs:enable

		$counts = array_map( 'intval', $counts );
		cache_users( array_map( static fn( $row ) => (int) $row->vendor_id, $rows ) ); // The payout profile is user meta.

		$items = array();
		foreach ( $rows as $row ) {
			$vendor_id = (int) $row->vendor_id;
			$profile   = self::get_payout_profile( $vendor_id );
			$reserved  = max( 0.0, (float) apply_filters( 'wpss_vendor_reserved_payouts', 0.0, $vendor_id ) );

			$items[] = array(
				'vendor_id'     => $vendor_id,
				'vendor_name'   => wpss_get_member_display_name( $vendor_id, __( 'Deleted user', 'wp-sell-services' ) ),
				'vendor_email'  => (string) $row->user_email,
				'ledger'        => (float) $row->ledger,
				'available'     => max( 0.0, wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) $row->available - $reserved ) ) ),
				'on_hold'       => (float) $row->on_hold,
				'hold_until'    => $row->first_hold ? gmdate( 'Y-m-d H:i:s', strtotime( $row->first_hold . ' UTC' ) + $clearance ) : null,
				'requested'     => (float) $row->requested + $reserved,
				'open_request'  => (int) $row->open_id,
				'paid'          => (float) $row->paid,
				'payout_method' => $profile['method'],
				'details'       => $profile['details'],
			);
		}

		return array(
			'items'  => $items,
			'counts' => $counts,
			'total'  => $counts[ $view ? $view : 'all' ] ?? 0,
		);
	}

	/**
	 * The one withdrawal writer: payout destination, minimum, one open request
	 * and balance, all checked inside the same lock as the insert.
	 *
	 * Manual requests and the auto-withdrawal run both write through here. The
	 * auto run used to insert on its own and skipped every one of these rules:
	 * no lock, an amount read before its loop, no minimum, unvalidated details,
	 * and a "one open request" rule that ignored manual requests.
	 *
	 * @param int                  $vendor_id Vendor user ID.
	 * @param float                $amount    Amount; ignored for an auto run, which takes the balance read under the lock.
	 * @param string               $method    Withdrawal method ('' = the saved profile's).
	 * @param array<string, mixed> $details Method details; empty = the saved profile's.
	 * @param bool                 $is_auto   Whether the auto-withdrawal run is asking.
	 * @param bool                 $by_owner  The site owner is recording money already sent: no minimum, no saved
	 *                                        destination needed, and the row starts approved.
	 * @return array{success: bool, message?: string, code?: string, withdrawal_id?: int, amount?: float}
	 */
	private function write_withdrawal( int $vendor_id, float $amount, string $method, array $details, bool $is_auto, bool $by_owner = false ): array {
		// Where the money goes. Details sent with the request are checked and
		// become the payout profile; otherwise the saved profile is used. A
		// request with neither is refused, so the admin is never handed a
		// payout with no destination (Basecamp 10336467884).
		if ( $by_owner ) {
			$profile = self::get_payout_profile( $vendor_id );
			$details = $profile['method'] === $method ? $profile['details'] : array();
		} elseif ( $details ) {
			$details = self::save_payout_profile( $vendor_id, $method, $details );
		} else {
			$profile = self::get_payout_profile( $vendor_id );
			$method  = '' !== $method ? $method : $profile['method'];
			$details = $profile['method'] === $method
				? self::validate_payout_details( $method, $profile['details'] )
				: self::validate_payout_details( $method, array() );
		}

		if ( is_wp_error( $details ) ) {
			return array(
				'success' => false,
				'code'    => $details->get_error_code(),
				'message' => $details->get_error_message(),
			);
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_withdrawals';

		// Lock vendor's pending withdrawals to prevent double-withdrawal race conditions.
		$wpdb->query( 'START TRANSACTION' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount), 0) FROM {$table} WHERE vendor_id = %d AND status IN (%s, %s) FOR UPDATE",
				$vendor_id,
				self::WITHDRAWAL_PENDING,
				self::WITHDRAWAL_APPROVED
			)
		);

		/*
		 * One open request at a time - checked INSIDE the lock taken above.
		 *
		 * This rule lived in EarningsController, not here, so when Pro's
		 * /wallet/withdraw was consolidated onto this service it inherited the
		 * balance lock and not the queue rule: five concurrent requests from one
		 * vendor left two pending rows through Pro and would have left one
		 * through Free (Basecamp 10322374689). No overdraw - the balance lock
		 * held - but the owner's payout queue behaved differently depending on
		 * which client the vendor used.
		 *
		 * It is the same shape that made the original overdraw possible: a rule
		 * living in a caller rather than in the shared writer. Inside the
		 * transaction it is race-safe rather than advisory, which the
		 * controller's copy was not.
		 *
		 * Open means pending OR approved-but-unpaid: the same two statuses
		 * get_summary() reserves as "withdrawal in progress".
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$open = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE vendor_id = %d AND status IN (%s, %s)",
				$vendor_id,
				self::WITHDRAWAL_PENDING,
				self::WITHDRAWAL_APPROVED
			)
		);

		if ( $open > 0 ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'code'    => 'pending_exists',
				'message' => $by_owner
					? __( 'This vendor has an open withdrawal request. Pay that request instead, so the same money is not paid twice.', 'wp-sell-services' )
					: __( 'You already have a withdrawal in progress. You can request another once it is paid.', 'wp-sell-services' ),
			);
		}

		$summary = $this->get_summary( $vendor_id );

		// The auto run withdraws what is available now, not what it read before
		// its loop began.
		if ( $is_auto ) {
			$amount = (float) $summary['available_balance'];

			// The owner's threshold, read under the lock: the balance may have dropped since the run listed this vendor.
			if ( wpss_amount_to_minor_units( $amount ) < wpss_amount_to_minor_units( self::get_auto_withdrawal_threshold() ) ) {
				$wpdb->query( 'ROLLBACK' );
				return array(
					'success' => false,
					'code'    => 'below_threshold',
					'message' => __( 'The available balance is below the auto-withdrawal threshold.', 'wp-sell-services' ),
				);
			}
		}

		// Store what is checked: the amount in whole minor units, so 28050.904 against 28050.90 is
		// 28050.90, never a fraction the ledger can go below zero by (Basecamp 10618431846).
		$amount = wpss_amount_from_minor_units( wpss_amount_to_minor_units( $amount ) );

		$min_withdrawal = self::get_min_withdrawal_amount();
		// In minor units: the balance is a float difference (0.30 less 0.10 is 0.19999999999999998).
		if ( ! $by_owner && wpss_amount_to_minor_units( $amount ) < wpss_amount_to_minor_units( $min_withdrawal ) ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'code'    => 'below_minimum',
				'message' => sprintf(
					/* translators: %s: minimum withdrawal amount */
					__( 'Minimum withdrawal amount is %s.', 'wp-sell-services' ),
					wpss_format_price( $min_withdrawal )
				),
			);
		}

		// Check available balance.
		if ( wpss_amount_to_minor_units( $amount ) > wpss_amount_to_minor_units( (float) $summary['available_balance'] ) ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'code'    => 'insufficient_balance',
				'message' => $by_owner
					/* translators: %s: amount available to pay out */
					? sprintf( __( 'Only %s is available to pay out now. The balance may have changed since you opened this page.', 'wp-sell-services' ), wpss_format_price( max( 0.0, (float) $summary['available_balance'] ) ) )
					: __( 'Insufficient balance for this withdrawal.', 'wp-sell-services' ),
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$result = $wpdb->insert(
			$table,
			array(
				'vendor_id'  => $vendor_id,
				'amount'     => $amount,
				'method'     => sanitize_key( $method ),
				'details'    => wpss_encrypt_secret( (string) wp_json_encode( $details ) ),
				'status'     => $by_owner ? self::WITHDRAWAL_APPROVED : self::WITHDRAWAL_PENDING,
				'is_auto'    => $is_auto ? 1 : 0,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%f', '%s', '%s', '%s', '%d', '%s' )
		);

		if ( ! $result ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => __( 'Failed to create withdrawal request.', 'wp-sell-services' ),
			);
		}

		$wpdb->query( 'COMMIT' );

		return array(
			'success'       => true,
			'withdrawal_id' => (int) $wpdb->insert_id,
			'amount'        => $amount,
		);
	}

	/**
	 * One withdrawal row by id, as stored.
	 *
	 * @since 2.1.0
	 *
	 * @param int $withdrawal_id Withdrawal ID.
	 * @return array<string, mixed> Empty when there is no such row.
	 */
	public function get_withdrawal( int $withdrawal_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpss_withdrawals WHERE id = %d", $withdrawal_id ), ARRAY_A );
	}

	/**
	 * Count withdrawals that are still moving.
	 *
	 * Pending and approved are the two states where a payout has been asked for
	 * and not yet settled. Account deletion asks this question: a vendor whose
	 * money is mid-transfer must not be deleted out from under it, because the
	 * owner still has to pay someone who would no longer exist.
	 *
	 * Deliberately a COUNT rather than counting get_withdrawals(), which pages
	 * at 20 and would report "no open withdrawals" for a vendor with 30.
	 *
	 * @since 1.5.2
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return int Number of pending or approved withdrawals.
	 */
	public function count_open_withdrawals( int $vendor_id ): int {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_withdrawals';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is internal.
				"SELECT COUNT(*) FROM {$table} WHERE vendor_id = %d AND status IN ( %s, %s )",
				$vendor_id,
				self::WITHDRAWAL_PENDING,
				self::WITHDRAWAL_APPROVED
			)
		);
	}

	/**
	 * Count a vendor's withdrawals (for paging the history), optionally by status.
	 *
	 * @since 1.9.3
	 *
	 * @param int    $vendor_id Vendor user ID.
	 * @param string $status    Optional status.
	 * @return int
	 */
	public function count_withdrawals( int $vendor_id, string $status = '' ): int {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_withdrawals';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( '' !== $status ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE vendor_id = %d AND status = %s", $vendor_id, $status ) );
		}

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE vendor_id = %d", $vendor_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Get vendor withdrawals.
	 *
	 * @param int   $vendor_id Vendor user ID.
	 * @param array $args      Query arguments.
	 * @return array Withdrawals.
	 */
	public function get_withdrawals( int $vendor_id, array $args = array() ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_withdrawals';

		$defaults = array(
			'limit'  => 20,
			'offset' => 0,
			'status' => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$where  = array( 'vendor_id = %d' );
		$params = array( $vendor_id );

		if ( $args['status'] ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}

		$where_clause = implode( ' AND ', $where );
		$params[]     = $args['limit'];
		$params[]     = $args['offset'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$withdrawals = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				WHERE {$where_clause}
				ORDER BY created_at DESC
				LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);

		return array_map(
			function ( $row ) {
				return array(
					'id'           => (int) $row->id,
					'amount'       => (float) $row->amount,
					'method'       => $row->method,
					'is_auto'      => ! empty( $row->is_auto ),
					// Cast: the column is nullable, and under strict_types a NULL here
					// is a TypeError that fatals the whole earnings page.
					'details'      => json_decode( wpss_decrypt_secret( (string) ( $row->details ?? '' ) ), true ) ?: array(),
					'status'       => $row->status,
					'admin_note'   => $row->admin_note ?? '',
					'processed_at' => $row->processed_at,
					'created_at'   => $row->created_at,
				);
			},
			$withdrawals
		);
	}

	/**
	 * Process withdrawal (admin).
	 *
	 * @param int    $withdrawal_id Withdrawal ID.
	 * @param string $status        New status.
	 * @param string $note          Admin note.
	 * @return array Result.
	 */
	public function process_withdrawal( int $withdrawal_id, string $status, string $note = '' ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_withdrawals';

		$valid_statuses = array( self::WITHDRAWAL_APPROVED, self::WITHDRAWAL_COMPLETED, self::WITHDRAWAL_REJECTED );
		if ( ! in_array( $status, $valid_statuses, true ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid status.', 'wp-sell-services' ),
				'code'    => 'invalid_status',
			);
		}

		// Completing IS paying — every payout terminates in mark_paid(), which
		// flips the status and writes the ledger debit in one transaction.
		if ( self::WITHDRAWAL_COMPLETED === $status ) {
			return $this->mark_paid( $withdrawal_id, $note );
		}

		$wpdb->query( 'START TRANSACTION' );

		// Row lock: two admins acting on the same request at once serialise
		// here, and the loser is refused by the terminal guard below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$withdrawal = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d FOR UPDATE", $withdrawal_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( ! $withdrawal ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => __( 'Withdrawal not found.', 'wp-sell-services' ),
				'code'    => 'not_found',
			);
		}

		// Terminal-state guard. Only a still-open request (pending/approved) may
		// be moved. Once a withdrawal is completed or rejected its amount is
		// already reconciled in the balance calculation; re-processing it (e.g.
		// rejecting a completed payout) would re-inflate available_balance and
		// pay the vendor twice.
		if ( self::WITHDRAWAL_PENDING !== $withdrawal->status && self::WITHDRAWAL_APPROVED !== $withdrawal->status ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => __( 'This withdrawal has already been finalised and can no longer be changed.', 'wp-sell-services' ),
				'code'    => 'already_finalised',
			);
		}

		// Same decision again (double click, two admins, bulk replay): nothing
		// to change, so no second mail, notification or audit row.
		if ( $withdrawal->status === $status ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => true,
				'message' => __( 'This withdrawal already has that status.', 'wp-sell-services' ),
				'code'    => 'unchanged',
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$table,
			array(
				'status'       => $status,
				'admin_note'   => sanitize_textarea_field( $note ),
				'processed_at' => current_time( 'mysql', true ),
				'processed_by' => get_current_user_id(),
			),
			array( 'id' => $withdrawal_id ),
			array( '%s', '%s', '%s', '%d' ),
			array( '%d' )
		);

		if ( false === $result ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => __( 'Failed to update withdrawal.', 'wp-sell-services' ),
				'code'    => 'update_failed',
			);
		}

		$wpdb->query( 'COMMIT' );

		$withdrawal = $this->as_processed( $withdrawal, $status, $note );

		$this->notify_withdrawal_processed( $withdrawal_id, $status, $withdrawal );

		/**
		 * Fires when withdrawal is processed.
		 *
		 * @param int    $withdrawal_id Withdrawal ID.
		 * @param string $status        New status.
		 * @param object $withdrawal    Withdrawal data.
		 */
		do_action( 'wpss_withdrawal_processed', $withdrawal_id, $status, $withdrawal );

		return array(
			'success' => true,
			'message' => __( 'Withdrawal updated successfully.', 'wp-sell-services' ),
		);
	}

	/**
	 * The withdrawal row as it now stands. The row was read before the update, so a listener
	 * handed it saw the old status and no admin note: the rejection email left out the reason.
	 *
	 * `previous_status` keeps the state it moved from, for the audit log.
	 *
	 * @param object $withdrawal Row read before the update.
	 * @param string $status     Status just written.
	 * @param string $note       Admin note just written.
	 * @return object
	 */
	private function as_processed( object $withdrawal, string $status, string $note ): object {
		$processed                  = clone $withdrawal;
		$processed->previous_status = (string) ( $withdrawal->status ?? '' );
		$processed->status          = $status;
		$processed->admin_note      = sanitize_textarea_field( $note );
		$processed->processed_at    = current_time( 'mysql', true );
		$processed->processed_by    = get_current_user_id();

		return $processed;
	}

	/**
	 * Get all pending withdrawals (admin).
	 *
	 * @param array $args Query arguments.
	 * @return array Withdrawals.
	 */
	public function get_all_withdrawals( array $args = array() ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_withdrawals';

		$defaults = array(
			'limit'  => 20,
			'offset' => 0,
			'status' => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$where  = array( '1=1' );
		$params = array();

		if ( $args['status'] ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}

		$where_clause = implode( ' AND ', $where );
		$params[]     = $args['limit'];
		$params[]     = $args['offset'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$withdrawals = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT w.*, u.display_name as vendor_name
				FROM {$table} w
				LEFT JOIN {$wpdb->users} u ON w.vendor_id = u.ID
				WHERE {$where_clause}
				ORDER BY w.created_at DESC
				LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);

		return array_map(
			function ( $row ) {
				return array(
					'id'           => (int) $row->id,
					'vendor_id'    => (int) $row->vendor_id,
					'vendor_name'  => $row->vendor_name,
					'amount'       => (float) $row->amount,
					'method'       => $row->method,
					// Cast: the column is nullable, and under strict_types a NULL here
					// is a TypeError that fatals the whole earnings page.
					'details'      => json_decode( wpss_decrypt_secret( (string) ( $row->details ?? '' ) ), true ) ?: array(),
					'status'       => $row->status,
					'admin_note'   => $row->admin_note ?? '',
					'processed_at' => $row->processed_at,
					'created_at'   => $row->created_at,
				);
			},
			$withdrawals
		);
	}

	/**
	 * The payout methods a vendor can withdraw by, keyed by method id.
	 *
	 * One registry: each method names itself and the details it collects, so a
	 * new method (a regional bank rail, a wallet) is added with one filter entry
	 * and no core edit. Two optional keys, from 2.0.0: `render`, a callable( int $user_id )
	 * that draws the method's setup card in the vendor's Payout Methods block, and
	 * `withdrawal` => false for a rail the vendor connects but never picks for a
	 * withdrawal (Stripe Connect pays at charge time).
	 *
	 * @since 1.9.0
	 *
	 * @return array<string, array{label: string, fields: array<string, array{label: string, type: string, required: bool}>, render?: callable, withdrawal?: bool}>
	 */
	public static function get_payout_methods(): array {
		$methods = array(
			'paypal'        => array(
				'label'  => __( 'PayPal', 'wp-sell-services' ),
				'fields' => array(
					'email' => array(
						'label'    => __( 'PayPal email', 'wp-sell-services' ),
						'type'     => 'email',
						'required' => true,
					),
				),
			),
			'bank_transfer' => array(
				'label'  => __( 'Bank transfer', 'wp-sell-services' ),
				'fields' => array(
					'account_name'   => array(
						'label'    => __( 'Account holder name', 'wp-sell-services' ),
						'type'     => 'text',
						'required' => true,
					),
					'bank_name'      => array(
						'label'    => __( 'Bank name', 'wp-sell-services' ),
						'type'     => 'text',
						'required' => true,
					),
					'account_number' => array(
						'label'    => __( 'Account number or IBAN', 'wp-sell-services' ),
						'type'     => 'text',
						'required' => true,
					),
					'routing_number' => array(
						'label'    => __( 'Routing, SWIFT or IFSC code', 'wp-sell-services' ),
						'type'     => 'text',
						'required' => false,
					),
				),
			),
		);

		/**
		 * Filter the payout methods. Replaces wpss_withdrawal_methods and wpss_payout_fields.
		 *
		 * @since 1.9.0
		 *
		 * @param array $methods id => { label: string, fields: key => { label, type, required }, render?: callable, withdrawal?: bool }.
		 */
		$filtered = (array) apply_filters( 'wpss_payout_method_registry', $methods );
		$valid    = array();

		foreach ( $filtered as $id => $method ) {
			if ( is_string( $id ) && '' !== $id && is_array( $method ) && ! empty( $method['label'] ) ) {
				// A method that names no fields gets one free-text field.
				$method['fields'] = ! empty( $method['fields'] ) && is_array( $method['fields'] ) ? $method['fields'] : array(
					'details' => array(
						'label'    => __( 'Payout details', 'wp-sell-services' ),
						'type'     => 'textarea',
						'required' => true,
					),
				);
				$valid[ $id ]     = $method;
			} else {
				_doing_it_wrong( 'wpss_payout_method_registry', esc_html__( 'A payout method needs a string id and a label.', 'wp-sell-services' ), '1.9.0' );
			}
		}

		return $valid;
	}

	/**
	 * Withdrawal methods as id => label.
	 *
	 * @return array<string, string>
	 */
	public static function get_withdrawal_methods(): array {
		return wp_list_pluck( array_filter( self::get_payout_methods(), static fn( $m ) => false !== ( $m['withdrawal'] ?? true ) ), 'label' );
	}

	/**
	 * How the owner can say they paid: the withdrawal methods, plus Other. Vendors are not offered Other.
	 *
	 * @since 2.1.1
	 *
	 * @return array<string, string> id => label.
	 */
	public static function get_manual_methods(): array {
		return self::get_withdrawal_methods() + array( 'other' => __( 'Other', 'wp-sell-services' ) );
	}

	/**
	 * Payout methods that draw a setup card for the vendor, as id => callable( int $user_id ).
	 *
	 * @since 2.0.0
	 *
	 * @return array<string, callable>
	 */
	public static function get_payout_rails(): array {
		return array_filter( array_map( static fn( $m ) => $m['render'] ?? null, self::get_payout_methods() ), 'is_callable' );
	}

	/**
	 * The fields a payout method needs, keyed by detail name.
	 *
	 * @since 1.8.0
	 *
	 * @param string $method Withdrawal method key.
	 * @return array<string, array{label: string, type: string, required: bool}>
	 */
	public static function get_payout_fields( string $method ): array {
		return self::get_payout_methods()[ $method ]['fields'] ?? array();
	}

	/**
	 * Clean payout details to the method's fields and check they are complete.
	 *
	 * @since 1.8.0
	 *
	 * @param string               $method  Withdrawal method key.
	 * @param array<string, mixed> $details Submitted details.
	 * @return array<string, string>|\WP_Error The clean details, or what is missing.
	 */
	public static function validate_payout_details( string $method, array $details ) {
		if ( ! isset( self::get_withdrawal_methods()[ $method ] ) ) {
			return new \WP_Error( 'wpss_invalid_payout_method', __( 'Choose a payout method this marketplace offers.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$clean = array();

		foreach ( self::get_payout_fields( $method ) as $key => $field ) {
			$value = is_scalar( $details[ $key ] ?? null ) ? (string) $details[ $key ] : '';
			$value = 'textarea' === $field['type'] ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );

			if ( 'email' === $field['type'] && '' !== $value && ! is_email( $value ) ) {
				/* translators: %s: field label */
				return new \WP_Error( 'wpss_invalid_payout_details', sprintf( __( '%s is not a valid email address.', 'wp-sell-services' ), $field['label'] ), array( 'status' => 400 ) );
			}

			if ( ! empty( $field['required'] ) && '' === $value ) {
				/* translators: %s: field label */
				return new \WP_Error( 'wpss_payout_details_missing', sprintf( __( 'Add your %s to receive payouts.', 'wp-sell-services' ), $field['label'] ), array( 'status' => 400 ) );
			}

			if ( '' !== $value ) {
				$clean[ $key ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * The vendor's payout profile: where their money goes.
	 *
	 * One store for every rail - the withdrawal form, REST, automatic
	 * withdrawals and Pro's PayPal payouts (owner decision, Basecamp
	 * 10336467884). Details are encrypted at rest; rows saved as a plain
	 * array before 1.8.0 are still read.
	 *
	 * @since 1.8.0
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return array{method: string, details: array<string, string>}
	 */
	public static function get_payout_profile( int $vendor_id ): array {
		$stored  = get_user_meta( $vendor_id, 'wpss_payout_details', true );
		$details = is_array( $stored ) ? $stored : ( json_decode( wpss_decrypt_secret( (string) $stored ), true ) ?: array() );

		return array(
			'method'  => (string) get_user_meta( $vendor_id, 'wpss_payout_method', true ),
			'details' => array_map( 'strval', array_filter( (array) $details, 'is_scalar' ) ),
		);
	}

	/**
	 * Save the vendor's payout profile after checking it is complete.
	 *
	 * @since 1.8.0
	 *
	 * @param int                  $vendor_id Vendor user ID.
	 * @param string               $method    Withdrawal method key.
	 * @param array<string, mixed> $details   Details for that method.
	 * @return array<string, string>|\WP_Error The saved details.
	 */
	public static function save_payout_profile( int $vendor_id, string $method, array $details ) {
		$clean = self::validate_payout_details( $method, $details );

		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		update_user_meta( $vendor_id, 'wpss_payout_method', $method );
		update_user_meta( $vendor_id, 'wpss_payout_details', wpss_encrypt_secret( (string) wp_json_encode( $clean ) ) );

		/**
		 * Fires after a vendor's payout profile is saved.
		 *
		 * @since 1.8.0
		 *
		 * @param int                   $vendor_id Vendor user ID.
		 * @param string                $method    Withdrawal method key.
		 * @param array<string, string> $clean     Saved details.
		 */
		do_action( 'wpss_payout_profile_saved', $vendor_id, $method, $clean );

		return $clean;
	}

	/**
	 * Where a payout goes, in one line.
	 *
	 * @since 1.8.0
	 *
	 * @param string               $method  Withdrawal method key.
	 * @param array<string, mixed> $details Details.
	 * @param bool                 $mask    Show only the last 4 of an account number (vendor-facing).
	 * @return string
	 */
	public static function format_payout_destination( string $method, array $details, bool $mask = true ): string {
		$parts = array( self::get_withdrawal_methods()[ $method ] ?? $method );

		foreach ( $details as $key => $value ) {
			if ( '' === (string) $value || ! is_scalar( $value ) ) {
				continue;
			}
			$parts[] = $mask && 'account_number' === $key ? '***' . substr( (string) $value, -4 ) : (string) $value;
		}

		return implode( ' · ', $parts );
	}

	/**
	 * Get withdrawal statuses.
	 *
	 * @return array Status labels.
	 */
	public static function get_withdrawal_statuses(): array {
		return array(
			self::WITHDRAWAL_PENDING   => __( 'Pending', 'wp-sell-services' ),
			self::WITHDRAWAL_APPROVED  => __( 'Approved', 'wp-sell-services' ),
			self::WITHDRAWAL_COMPLETED => __( 'Paid', 'wp-sell-services' ),
			self::WITHDRAWAL_REJECTED  => __( 'Rejected', 'wp-sell-services' ),
			self::WITHDRAWAL_CANCELLED => __( 'Cancelled', 'wp-sell-services' ),
		);
	}

	/**
	 * A vendor withdraws their own pending request.
	 *
	 * Nothing to put back: the available balance is the ledger minus open
	 * requests, so leaving 'pending' releases the amount by itself. The old
	 * AJAX handler wrote columns that do not exist, changed nothing and
	 * reported "Balance restored" (Basecamp 10336467746). One conditional
	 * UPDATE, so a double click or an admin approving at the same moment
	 * cannot both win.
	 *
	 * @since 1.8.0
	 *
	 * @param int $withdrawal_id Withdrawal ID.
	 * @param int $vendor_id     Vendor who must own it.
	 * @return true|\WP_Error
	 */
	public function cancel_withdrawal( int $withdrawal_id, int $vendor_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_withdrawals';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s WHERE id = %d AND vendor_id = %d AND status = %s AND is_auto = 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::WITHDRAWAL_CANCELLED,
				$withdrawal_id,
				$vendor_id,
				self::WITHDRAWAL_PENDING
			)
		);

		if ( 1 === $changed ) {
			/**
			 * Fires after a vendor cancels their pending withdrawal.
			 *
			 * @since 1.8.0
			 *
			 * @param int $withdrawal_id Withdrawal ID.
			 * @param int $vendor_id     Vendor user ID.
			 */
			do_action( 'wpss_withdrawal_cancelled', $withdrawal_id, $vendor_id );
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT status, is_auto FROM {$table} WHERE id = %d AND vendor_id = %d", $withdrawal_id, $vendor_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $row ) {
			return new \WP_Error( 'wpss_withdrawal_not_found', __( 'Withdrawal not found.', 'wp-sell-services' ), array( 'status' => 404 ) );
		}

		if ( ! empty( $row->is_auto ) ) {
			return new \WP_Error( 'wpss_withdrawal_auto', __( 'Automatic withdrawals cannot be cancelled.', 'wp-sell-services' ), array( 'status' => 409 ) );
		}

		return new \WP_Error( 'wpss_withdrawal_not_pending', __( 'Only a pending withdrawal can be cancelled. This one has already been processed.', 'wp-sell-services' ), array( 'status' => 409 ) );
	}

	/**
	 * Terminal/processed states an admin may transition a withdrawal into.
	 *
	 * Excludes the initial `pending` state (a request can never be moved back
	 * to pending). Canonical source for the REST process-withdrawal `status`
	 * action enum.
	 *
	 * @return array<int, string> Status keys.
	 */
	public static function get_processable_withdrawal_statuses(): array {
		return array(
			self::WITHDRAWAL_APPROVED,
			self::WITHDRAWAL_REJECTED,
			self::WITHDRAWAL_COMPLETED,
		);
	}

	/**
	 * Earnings grouping periods, keyed by period slug.
	 *
	 * Canonical source for the REST `period` filter and get_by_period().
	 *
	 * @return array<string, string> Period labels.
	 */
	public static function get_periods(): array {
		return array(
			self::PERIOD_DAY   => __( 'Day', 'wp-sell-services' ),
			self::PERIOD_WEEK  => __( 'Week', 'wp-sell-services' ),
			self::PERIOD_MONTH => __( 'Month', 'wp-sell-services' ),
			self::PERIOD_YEAR  => __( 'Year', 'wp-sell-services' ),
		);
	}

	/**
	 * Get minimum withdrawal amount from settings.
	 *
	 * Centralized helper to get the min withdrawal amount from the correct option.
	 *
	 * @return float Minimum withdrawal amount.
	 */
	public static function get_min_withdrawal_amount(): float {
		return (float) wpss_get_option( 'payouts', 'min_withdrawal' );
	}

	/**
	 * Get the clearance period in days — THE authority for the payout hold.
	 *
	 * How long a vendor's credited earnings are held before they can be
	 * withdrawn. **Defaults to 0: no hold.** How long to sit on someone else's
	 * money is a business-policy call for the site owner, not a rail the plugin
	 * imposes — plenty of marketplaces pay out the moment an order completes.
	 *
	 * Zero is safe in this plugin specifically because the wallet ledger is the
	 * balance authority and {@see get_summary()} deliberately does NOT clamp the
	 * balance at zero: a refund landing after a payout drives the vendor
	 * negative, which is an honest record of a debt that future earnings pay
	 * down on their own. Owners who would rather never have that conversation
	 * set a refund window (7 / 14 / 30) in Settings → Payouts.
	 *
	 * Read through this helper rather than the raw option so the default can
	 * never disagree between the settings field, the activator and runtime —
	 * that drift is how "saved but not applied" bugs start.
	 *
	 * @since 1.3.0
	 *
	 * @return int Days to hold earnings. 0 means no hold.
	 */
	public static function get_clearance_days(): int {
		return max( 0, (int) wpss_get_option( 'payouts', 'clearance_days' ) );
	}

	/**
	 * Check if auto withdrawal is enabled.
	 *
	 * @return bool True if auto withdrawal is enabled.
	 */
	public static function is_auto_withdrawal_enabled(): bool {
		return (bool) wpss_get_option( 'payouts', 'auto_withdrawal_enabled' );
	}

	/**
	 * Get auto withdrawal threshold.
	 *
	 * @return float Threshold amount.
	 */
	public static function get_auto_withdrawal_threshold(): float {
		return (float) wpss_get_option( 'payouts', 'auto_withdrawal_threshold' );
	}

	/**
	 * Get auto withdrawal schedule.
	 *
	 * @return string Schedule (weekly, biweekly, or monthly).
	 */
	public static function get_auto_withdrawal_schedule(): string {
		$schedule = wpss_get_option( 'payouts', 'auto_withdrawal_schedule' );
		return in_array( $schedule, array( 'weekly', 'biweekly', 'monthly' ), true ) ? $schedule : 'monthly';
	}

	/**
	 * Get vendors eligible for auto withdrawal.
	 *
	 * Returns vendors whose available balance exceeds the threshold.
	 *
	 * @return array Array of vendor data with id and balance.
	 */
	public function get_eligible_vendors_for_auto_withdrawal(): array {
		global $wpdb;
		$orders_table      = $wpdb->prefix . 'wpss_orders';
		$withdrawals_table = $wpdb->prefix . 'wpss_withdrawals';

		$threshold = self::get_auto_withdrawal_threshold();

		// Get all vendors with completed orders.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$vendors = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT vendor_id FROM {$orders_table} WHERE status = %s",
				ServiceOrder::STATUS_COMPLETED
			)
		);

		$eligible = array();

		foreach ( $vendors as $vendor_id ) {
			$summary = $this->get_summary( (int) $vendor_id );

			if ( wpss_amount_to_minor_units( (float) $summary['available_balance'] ) >= wpss_amount_to_minor_units( (float) $threshold ) ) {
				// Check if vendor has payout method configured.
				$profile        = self::get_payout_profile( (int) $vendor_id );
				$payout_method  = $profile['method'];
				$payout_details = $profile['details'];

				if ( $payout_method && $payout_details ) {
					$eligible[] = array(
						'vendor_id'         => (int) $vendor_id,
						'available_balance' => $summary['available_balance'],
						'payout_method'     => $payout_method,
						'payout_details'    => is_array( $payout_details ) ? $payout_details : array(),
					);
				}
			}
		}

		return $eligible;
	}

	/**
	 * Process automatic withdrawals.
	 *
	 * Creates withdrawal requests for eligible vendors.
	 *
	 * @return array Processing results.
	 */
	public function process_auto_withdrawals(): array {
		if ( ! self::is_auto_withdrawal_enabled() ) {
			return array(
				'success'   => false,
				'message'   => __( 'Auto withdrawal is not enabled.', 'wp-sell-services' ),
				'processed' => 0,
			);
		}

		$eligible = $this->get_eligible_vendors_for_auto_withdrawal();

		if ( empty( $eligible ) ) {
			return array(
				'success'   => true,
				'message'   => __( 'No vendors eligible for auto withdrawal.', 'wp-sell-services' ),
				'processed' => 0,
			);
		}

		$processed = 0;
		$failed    = 0;
		$results   = array();

		foreach ( $eligible as $vendor ) {
			// Create automatic withdrawal request.
			$result = $this->create_auto_withdrawal( $vendor['vendor_id'] );

			if ( $result['success'] ) {
				++$processed;
			} else {
				++$failed;
			}

			$results[] = array(
				'vendor_id' => $vendor['vendor_id'],
				'amount'    => $result['amount'] ?? $vendor['available_balance'],
				'success'   => $result['success'],
				'message'   => $result['message'],
			);
		}

		// Log the auto withdrawal run.
		update_option(
			'wpss_last_auto_withdrawal_run',
			array(
				'timestamp' => current_time( 'mysql', true ),
				'processed' => $processed,
				'failed'    => $failed,
			)
		);

		return array(
			'success'   => true,
			'message'   => sprintf(
				/* translators: 1: processed count, 2: failed count */
				__( 'Auto withdrawal completed. Processed: %1$d, Failed: %2$d.', 'wp-sell-services' ),
				$processed,
				$failed
			),
			'processed' => $processed,
			'failed'    => $failed,
			'details'   => $results,
		);
	}

	/**
	 * Create automatic withdrawal request.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return array Result with success status.
	 */
	private function create_auto_withdrawal( int $vendor_id ): array {
		// A suspended or banned vendor's balance waits for the owner, not the schedule.
		$blocked = wpss_vendor_status_block( $vendor_id );
		if ( $blocked ) {
			return array(
				'success' => false,
				'message' => $blocked->get_error_message(),
			);
		}

		$written = $this->write_withdrawal( $vendor_id, 0.0, '', array(), true );

		if ( empty( $written['success'] ) ) {
			return $written;
		}

		$withdrawal_id = (int) $written['withdrawal_id'];
		$amount        = (float) $written['amount'];

		// Notify vendor.
		$notification_service = new NotificationService();
		$notification_service->create(
			$vendor_id,
			'auto_withdrawal_created',
			__( 'Auto withdrawal created', 'wp-sell-services' ),
			sprintf(
				/* translators: %s: amount */
				__( 'An automatic withdrawal of %s has been scheduled based on your payout settings.', 'wp-sell-services' ),
				wpss_format_price( $amount )
			),
			array( 'withdrawal_id' => $withdrawal_id )
		);

		// Notify admin (respects email settings).
		( new EmailService() )->send_withdrawal_notification( $vendor_id, $amount, $withdrawal_id, true );

		/**
		 * Fires when auto withdrawal is created.
		 *
		 * @param int   $withdrawal_id Withdrawal ID.
		 * @param int   $vendor_id     Vendor user ID.
		 * @param float $amount        Amount.
		 */
		do_action( 'wpss_auto_withdrawal_created', $withdrawal_id, $vendor_id, $amount );

		return array(
			'success'       => true,
			'message'       => __( 'Auto withdrawal request created successfully.', 'wp-sell-services' ),
			'withdrawal_id' => $withdrawal_id,
			'amount'        => $amount,
		);
	}

	/**
	 * Register custom cron schedules for auto withdrawals.
	 *
	 * Must be called before wp_schedule_event() uses 'biweekly'.
	 *
	 * @param array $schedules Existing cron schedules.
	 * @return array Modified schedules.
	 */
	public static function add_cron_schedules( array $schedules ): array {
		$schedules['biweekly'] = array(
			'interval' => 14 * DAY_IN_SECONDS,
			'display'  => __( 'Every 14 days (bi-weekly)', 'wp-sell-services' ),
		);
		return $schedules;
	}

	/**
	 * Arm the next auto-withdrawal run.
	 *
	 * One single action at the next calendar anchor (Monday, the 1st/15th, the
	 * 1st), re-armed by run_scheduled_auto_withdrawals() after each run. A
	 * recurring action with a 14/30 day interval drifts off the date the settings
	 * screen promises: Action Scheduler adds N seconds to the last run, so a
	 * "1st of month" payout slid to the 31st, the 30th, and on (Basecamp 10403479953).
	 *
	 * @return void
	 */
	public static function schedule_auto_withdrawal_cron(): void {
		$hook = 'wpss_process_auto_withdrawals';

		if ( ! self::is_auto_withdrawal_enabled() ) {
			Scheduler::unschedule_all( $hook );
			return;
		}

		$schedule = self::get_auto_withdrawal_schedule();

		// Pending, on this schedule, and a single action (not a pre-1.9.0 recurring one): nothing to do.
		if ( (string) get_option( 'wpss_auto_withdrawal_schedule_type', '' ) === $schedule
			&& self::AUTO_WITHDRAWAL_CHAIN === get_option( 'wpss_auto_withdrawal_chain', '' )
			&& Scheduler::has_pending( $hook ) ) {
			return;
		}

		Scheduler::unschedule_all( $hook );
		Scheduler::schedule_single( $hook, self::get_next_schedule_time( $schedule ) );
		update_option( 'wpss_auto_withdrawal_schedule_type', $schedule, false );
		update_option( 'wpss_auto_withdrawal_chain', self::AUTO_WITHDRAWAL_CHAIN, false );
	}

	/**
	 * Action Scheduler callback: run the payouts, then arm the next date.
	 *
	 * The re-arm sits in a finally so a failed run cannot end the chain.
	 *
	 * @return void
	 */
	public static function run_scheduled_auto_withdrawals(): void {
		try {
			( new self() )->process_auto_withdrawals();
		} finally {
			self::schedule_auto_withdrawal_cron();
		}
	}

	/**
	 * Get next schedule time for auto withdrawal.
	 *
	 * @param string                  $schedule Schedule type (weekly, biweekly, or monthly).
	 * @param \DateTimeInterface|null $from     Moment to count from; now when omitted.
	 * @return int Unix timestamp for next run.
	 */
	private static function get_next_schedule_time( string $schedule, ?\DateTimeInterface $from = null ): int {
		$timezone = wp_timezone();
		$now      = $from ? \DateTime::createFromInterface( $from )->setTimezone( $timezone ) : new \DateTime( 'now', $timezone );
		$next     = clone $now;

		if ( 'monthly' === $schedule ) {
			// First day of next month at 2 AM.
			$next->modify( 'first day of next month' )->setTime( 2, 0 );
		} elseif ( 'biweekly' === $schedule ) {
			// Next 1st or 15th of the month at 2 AM.
			if ( (int) $now->format( 'j' ) < 15 ) {
				$next->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), 15 )->setTime( 2, 0 );
			} else {
				$next->modify( 'first day of next month' )->setTime( 2, 0 );
			}
		} else {
			// Next Monday at 2 AM.
			$next->modify( 'next monday' )->setTime( 2, 0 );
		}

		return $next->getTimestamp();
	}

	/**
	 * Unschedule auto withdrawal cron job.
	 *
	 * @return void
	 */
	public static function unschedule_auto_withdrawal_cron(): void {
		Scheduler::unschedule_all( 'wpss_process_auto_withdrawals' );
		delete_option( 'wpss_auto_withdrawal_schedule_type' );
		delete_option( 'wpss_auto_withdrawal_chain' );
		// Also clear any WP-Cron residue from pre-1.1.0.
		wp_clear_scheduled_hook( 'wpss_process_auto_withdrawals' );
	}
}
