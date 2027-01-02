<?php
/**
 * Order Service
 *
 * @package WPSellServices\Services
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Models\ServiceOrder;
use WPSellServices\Models\Service;
use WPSellServices\Models\Message;

/**
 * Handles service order business logic.
 *
 * @since 1.0.0
 */
class OrderService {

	/**
	 * Statuses of a paid order that is not finished: a partial refund does not end it.
	 */
	public const OPEN_ORDER_STATUSES = array(
		ServiceOrder::STATUS_PENDING_REQUIREMENTS,
		ServiceOrder::STATUS_REQUIREMENTS_SUBMITTED,
		ServiceOrder::STATUS_ACCEPTED,
		ServiceOrder::STATUS_IN_PROGRESS,
		ServiceOrder::STATUS_PENDING_APPROVAL,
		ServiceOrder::STATUS_DELIVERED,
		ServiceOrder::STATUS_REVISION_REQUESTED,
		ServiceOrder::STATUS_LATE,
		ServiceOrder::STATUS_ON_HOLD,
		ServiceOrder::STATUS_CANCELLATION_REQUESTED,
	);

	/**
	 * Statuses the vendor may start work from, for every door (REST start action, the legacy AJAX wrapper).
	 *
	 * @since 2.1.0
	 */
	public const STARTABLE_STATUSES = array( 'accepted', 'requirements_submitted', 'pending_requirements' );

	/**
	 * Orders whose refund was already settled AT the payment rail.
	 *
	 * Keyed by order id, held only for the duration of the status change.
	 *
	 * A refund can start in two places, and they need opposite handling:
	 *
	 * - WE initiate it (admin metabox, dispute resolution, buyer cancel). The
	 *   money has NOT moved yet, so the refund handler must call the gateway.
	 * - THE RAIL initiates it (a refund made in a gateway's dashboard and
	 *   reported by its webhook, or a refund made in a shop platform). The money
	 *   has ALREADY moved; calling the gateway again refunds the buyer a second
	 *   time.
	 *
	 * Without this distinction the second case is a money-loss bug: a $5.00
	 * dashboard refund once produced a second $5.00 refund four seconds later,
	 * $10.00 out the door on a $12.50 charge, from a single click.
	 *
	 * Only the gateway call is suppressed. The vendor-earnings reversal must
	 * still run either way, because the rail knows nothing about our wallet.
	 *
	 * @since 1.4.0
	 * @var array<int, true>
	 */
	private static array $settled_at_rail = array();

	/**
	 * Mark a refund as already settled at the payment rail.
	 *
	 * For rails that do not route through apply_refund_status() and persist
	 * the amount themselves before moving the status. Always pair with clear_settled_at_rail() in a finally block.
	 *
	 * @since 1.4.0
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function mark_settled_at_rail( int $order_id ): void {
		self::$settled_at_rail[ $order_id ] = true;
	}

	/**
	 * Clear the rail-settled marker for an order.
	 *
	 * @since 1.4.0
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function clear_settled_at_rail( int $order_id ): void {
		unset( self::$settled_at_rail[ $order_id ] );
	}

	/**
	 * Whether this order's in-flight refund already moved money at the rail.
	 *
	 * Read by OrderWorkflowManager::attempt_payment_refund() to decide whether
	 * the buyer still needs paying back.
	 *
	 * @since 1.4.0
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public static function is_settled_at_rail( int $order_id ): bool {
		return isset( self::$settled_at_rail[ $order_id ] );
	}

	/**
	 * Amount going back to the buyer in the refund event currently being applied.
	 *
	 * Refunds accumulate (1.7.1): `refunded_amount` on the order is the running
	 * total, and the handlers on the status hooks need THIS event's slice of it
	 * to size the gateway call and the vendor reversal. Set by
	 * apply_refund_status() for the duration of the transition, like
	 * $settled_at_rail.
	 *
	 * @since 1.7.1
	 * @var array<int, float>
	 */
	private static array $refund_deltas = array();

	/**
	 * This event's refund amount for an order mid-transition, or null when the
	 * status hook fired outside apply_refund_status().
	 *
	 * @since 1.7.1
	 *
	 * @param int $order_id Order ID.
	 * @return float|null
	 */
	public static function get_refund_delta( int $order_id ): ?float {
		return self::$refund_deltas[ $order_id ] ?? null;
	}

	/**
	 * Statuses a person may set directly on an order.
	 *
	 * Every real status except the ones that only mean something when their own
	 * flow writes them - refunded and partially refunded (refund()), disputed
	 * (DisputeService::open(), which creates the dispute) - and the three left
	 * over from a vendor-acceptance step the product no longer has (pending,
	 * accepted, rejected: nothing writes them, readers only honour old rows).
	 * The admin status form, the admin order screen and REST PATCH read this.
	 *
	 * @since 1.8.0
	 *
	 * @return array<string, string> Status => label.
	 */
	public static function get_settable_statuses(): array {
		return array_diff_key(
			ServiceOrder::get_statuses(),
			array_flip(
				array(
					ServiceOrder::STATUS_REFUNDED,
					ServiceOrder::STATUS_PARTIALLY_REFUNDED,
					ServiceOrder::STATUS_DISPUTED,
					ServiceOrder::STATUS_PENDING,
					ServiceOrder::STATUS_ACCEPTED,
					ServiceOrder::STATUS_REJECTED,
				)
			)
		);
	}

	/**
	 * Gateway answers refund() already obtained, for the event in flight.
	 *
	 * The refund() method asks the gateway before it moves the status; the hook
	 * then reads the answer from here instead of asking a second time. A null
	 * entry means "asked, nothing was captured to refund".
	 *
	 * @since 1.8.0
	 * @var array<int, array<string, mixed>|null>
	 */
	private static array $gateway_results = array();

	/**
	 * Whether refund() already ran the gateway step for this order's event.
	 *
	 * @since 1.8.0
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public static function has_gateway_result( int $order_id ): bool {
		return array_key_exists( $order_id, self::$gateway_results );
	}

	/**
	 * The gateway answer refund() obtained for this order's event.
	 *
	 * @since 1.8.0
	 *
	 * @param int $order_id Order ID.
	 * @return array<string, mixed>|null
	 */
	public static function get_gateway_result( int $order_id ): ?array {
		return self::$gateway_results[ $order_id ] ?? null;
	}

	/**
	 * Get order by ID.
	 *
	 * @param int $order_id Order ID.
	 * @return ServiceOrder|null
	 */
	public function get( int $order_id ): ?ServiceOrder {
		return wpss_get_order( $order_id );
	}

	/**
	 * Get order by order number.
	 *
	 * @param string $order_number Order number.
	 * @return ServiceOrder|null
	 */
	public function get_by_number( string $order_number ): ?ServiceOrder {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE order_number = %s",
				$order_number
			)
		);

		return $row ? ServiceOrder::from_db( $row ) : null;
	}

	/**
	 * Get orders for customer.
	 *
	 * @param int   $customer_id Customer user ID.
	 * @param array $args        Query args.
	 * @return ServiceOrder[]
	 */
	public function get_customer_orders( int $customer_id, array $args = array() ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		$defaults = array(
			'status'   => '',
			'limit'    => 20,
			'offset'   => 0,
			'order_by' => 'created_at',
			'order'    => 'DESC',
		);

		$args = wp_parse_args( $args, $defaults );

		$where  = array( 'customer_id = %d' );
		$params = array( $customer_id );

		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}

		// Tip orders are payment-only side transactions that belong to the
		// parent service order's context. They must not show up as standalone
		// entries in the buyer's order list.
		$where[]  = 'platform != %s';
		$params[] = \WPSellServices\Services\TippingService::ORDER_TYPE;

		$where_clause = implode( ' AND ', $where );
		$order_by     = sanitize_sql_orderby( $args['order_by'] . ' ' . $args['order'] ) ?: 'created_at DESC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where_clause} ORDER BY {$order_by} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $params, array( $args['limit'], $args['offset'] ) )
			)
		);

		return array_map( fn( $row ) => ServiceOrder::from_db( $row ), $rows );
	}

	/**
	 * Get orders for vendor.
	 *
	 * @param int   $vendor_id Vendor user ID.
	 * @param array $args      Query args.
	 * @return ServiceOrder[]
	 */
	public function get_vendor_orders( int $vendor_id, array $args = array() ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		$defaults = array(
			'status'   => '',
			'limit'    => 20,
			'offset'   => 0,
			'order_by' => 'created_at',
			'order'    => 'DESC',
		);

		$args = wp_parse_args( $args, $defaults );

		$where  = array( 'vendor_id = %d' );
		$params = array( $vendor_id );

		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}

		$where_clause = implode( ' AND ', $where );
		$order_by     = sanitize_sql_orderby( $args['order_by'] . ' ' . $args['order'] ) ?: 'created_at DESC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where_clause} ORDER BY {$order_by} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $params, array( $args['limit'], $args['offset'] ) )
			)
		);

		return array_map( fn( $row ) => ServiceOrder::from_db( $row ), $rows );
	}

	/**
	 * Refund an order: ask the gateway first, record only what actually moved.
	 *
	 * The gateway is asked FIRST, since 1.8.0. The status used to move before
	 * the money did: the order read "refunded", the buyer's email went out and
	 * the vendor was debited, and only then did the status hook ask the
	 * gateway - which could say no (Basecamp 10331363649). Now a refusal
	 * records nothing: the order keeps its status, the vendor keeps the credit,
	 * and the order carries OrderWorkflowManager::REFUND_FAILED_META so the
	 * admin can retry.
	 *
	 * Once the money has moved, the amount is written BEFORE the status moves,
	 * because the reversal handler on the status hook reads `refunded_amount`
	 * off the row to size the vendor's share. If the transition is then refused
	 * the write is undone, so the order never reads "$50.00 refunded" when
	 * nothing was. Every caller that sets refunded_amount goes through here;
	 * none may write the column and call update_status() themselves.
	 *
	 * @since 1.8.0
	 *
	 * @param int                  $order_id Order ID.
	 * @param float|null           $amount   Amount refunded to the buyer. NULL, zero, or
	 *                                       anything at or above the order total means the
	 *                                       whole order.
	 * @param string               $status   Target status.
	 * @param array<string, mixed> $ctx      Optional: settled_at_rail (bool - the money
	 *                                       already went back at the rail, a webhook;
	 *                                       the gateway is not asked), origin (admin,
	 *                                       vendor, dispute, webhook, retry),
	 *                                       dispute_id (int), resolution (string).
	 * @return array{ok: bool, outcome: string, amount: float, status_after: string, gateway: array<string, mixed>|null, message: string, retryable: bool}
	 *         outcome: moved (gateway refunded), manual (admin must send it),
	 *         settled_at_rail, recorded (nothing was captured to refund),
	 *         failed (gateway refused - nothing recorded), refused (not refundable).
	 */
	public function refund( int $order_id, ?float $amount, string $status, array $ctx = array() ): array {
		// One refund per order at a time, on every path: admin, vendor, dispute and a refund the rail
		// reports. A MySQL named lock, because a get-then-set transient let two requests both pass
		// (Basecamp 10551462962). OrderWorkflowManager::handle_gateway_refund() already holds it for a
		// rail refund; the lock is re-entrant within one connection, so this call takes it again.
		if ( ! self::acquire_refund_lock( $order_id ) ) {
			return array(
				'ok'           => false,
				'outcome'      => 'refused',
				'amount'       => 0.0,
				'status_after' => '',
				'gateway'      => null,
				'message'      => __( 'A refund for this order is already being processed. Reload it in a moment.', 'wp-sell-services' ),
				'retryable'    => true,
				'children'     => array(),
			);
		}

		try {
			return $this->apply_refund( $order_id, $amount, $status, $ctx );
		} finally {
			self::release_refund_lock( $order_id );
		}
	}

	/**
	 * Take the per-order refund lock, without waiting.
	 *
	 * Shortcut: re-entrant GET_LOCK needs MySQL 5.7+ or MariaDB 10.0.2+; on MySQL 5.6 a second lock frees the first. Upgrade if 5.6 support is ever required.
	 *
	 * @since 1.9.4
	 *
	 * @param int $order_id Order ID.
	 * @return bool False when another request holds it.
	 */
	public static function acquire_refund_lock( int $order_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', self::refund_lock_name( $order_id ) ) );
	}

	/**
	 * Release one hold of the per-order refund lock.
	 *
	 * @since 1.9.4
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function release_refund_lock( int $order_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::refund_lock_name( $order_id ) ) );
	}

	/**
	 * Whether another request holds the refund lock for this order.
	 *
	 * @since 1.9.0
	 * @since 1.9.4 A MySQL named lock, held by a different connection.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public static function is_refund_locked( int $order_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$holder = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK( %s )', self::refund_lock_name( $order_id ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $holder && (string) $holder !== (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
	}

	/**
	 * Name of the per-order refund lock.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	private static function refund_lock_name( int $order_id ): string {
		return wpss_lock_name( 'wpss_refund_' . $order_id );
	}

	/**
	 * Write some of an order's meta keys in place (JSON_SET; null removes a key), leaving the rest of its meta
	 * alone, so two writers of different keys never overwrite each other (refund tax, invoice number, buyer).
	 *
	 * @since 2.1.0
	 *
	 * @param int                  $order_id Order ID.
	 * @param array<string, mixed> $keys     Key => value; keys are plain snake_case names.
	 * @return bool Whether the write ran.
	 */
	public static function write_meta_keys( int $order_id, array $keys ): bool {
		global $wpdb;

		foreach ( array_keys( $keys ) as $key ) {
			if ( ! preg_match( '/^[a-z_]+$/', (string) $key ) ) {
				return false; // The names are written into the SQL path.
			}
		}

		$set    = array();
		$remove = array();
		$args   = array();
		foreach ( $keys as $key => $value ) {
			if ( null === $value ) {
				$remove[] = "'$." . $key . "'";
				continue;
			}
			// JSON_EXTRACT, not CAST(... AS JSON): MariaDB has no JSON cast.
			$set[]  = "'$." . $key . "', JSON_EXTRACT( %s, '$' )";
			$args[] = (string) wp_json_encode( $value );
		}
		$expr   = "CASE WHEN meta IS NULL OR meta IN ('', '[]') THEN '{}' ELSE meta END";
		$expr   = $set ? 'JSON_SET( ' . $expr . ', ' . implode( ', ', $set ) . ' )' : $expr;
		$expr   = $remove ? 'JSON_REMOVE( ' . $expr . ', ' . implode( ', ', $remove ) . ' )' : $expr;
		$args[] = $order_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- keys are the fixed names above.
		return false !== $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wpss_orders SET meta = {$expr} WHERE id = %d", $args ) );
	}

	/**
	 * Apply a refund to one order: move the money, then record the outcome.
	 *
	 * @param int                  $order_id Order ID.
	 * @param float|null           $amount   Amount to refund; null for the full refundable amount.
	 * @param string               $status   Order status after the refund.
	 * @param array<string, mixed> $ctx Caller context (settled_at_rail and the like).
	 * @return array<string, mixed> Outcome: ok, outcome, amount, status_after, gateway, message, retryable.
	 */
	private function apply_refund( int $order_id, ?float $amount, string $status, array $ctx ): array {
		global $wpdb;

		$settled_at_rail = ! empty( $ctx['settled_at_rail'] );
		$result          = static function ( bool $ok, string $outcome, float $delta, string $status_after, ?array $gateway = null, string $message = '' ): array {
			return array(
				'ok'           => $ok,
				'outcome'      => $outcome,
				'amount'       => $delta,
				'status_after' => $status_after,
				'gateway'      => $gateway,
				'message'      => $message,
				'retryable'    => 'failed' === $outcome,
				'children'     => array(),
			);
		};

		$order = $this->get( $order_id );

		if ( ! $order ) {
			return $result( false, 'refused', 0.0, '', null, __( 'Order not found.', 'wp-sell-services' ) );
		}

		if ( ! $settled_at_rail && ( new MilestoneService() )->is_contract( $order ) ) {
			return $this->refund_phases( $order, $status, $ctx, $result );
		}

		// The platform that took the money refunds it. We only record what it reports.
		$rail = $settled_at_rail ? '' : wpss_order_money_rail( $order );

		if ( '' !== $rail ) {
			return $result(
				false,
				'refused',
				0.0,
				(string) $order->status,
				null,
				sprintf(
					/* translators: %s: platform name, for example WooCommerce. */
					__( 'This order was paid through %s. Refund it there; the refund is recorded here when it is made.', 'wp-sell-services' ),
					$rail
				)
			);
		}

		if ( ! $settled_at_rail && wpss_cancel_refund_is_waiting( $order ) ) {
			return $result( false, 'refused', 0.0, (string) $order->status, null, __( 'The refund for this cancelled order is already waiting to be sent. Send it to the buyer, then mark it as sent.', 'wp-sell-services' ) );
		}

		$table    = $wpdb->prefix . 'wpss_orders';
		$total    = (float) $order->total;
		$currency = (string) ( $order->currency ?? '' );

		// Refunds ACCUMULATE. `refunded_amount` is the running total; this call
		// adds one event to it. What is left is what can still go back. Read through
		// the one refund reader and counted in minor units (the money rule).
		$total_m     = wpss_amount_to_minor_units( $total, $currency );
		$previous_m  = ServiceOrder::STATUS_REFUNDED === $order->status ? $total_m : wpss_amount_to_minor_units( wpss_get_order_refunded_amount( $order ), $currency );
		$remaining_m = $total_m - $previous_m;
		$amount_m    = null === $amount ? 0 : wpss_amount_to_minor_units( $amount, $currency );

		if ( $remaining_m <= 0 ) {
			wpss_log( sprintf( 'Refused a refund on order %d: the full total %s is already refunded.', $order_id, (string) $total ), 'error' );
			return $result( false, 'refused', 0.0, (string) $order->status, null, __( 'This order has already been refunded in full.', 'wp-sell-services' ) );
		}

		// A partial refund with no usable amount is refused, not promoted.
		//
		// null/0 is how callers say "the total", which is right for a FULL
		// refund. For a partial it was catastrophic: the dispute screen never
		// collected an amount, passed 0.0, and every Partial Refund returned the
		// buyer 100% of the order (Basecamp 10240143362). Refusing here rather
		// than only fixing the dispute form is deliberate: this is the one place
		// every refund path routes through. A partial of nothing is never a real
		// instruction, and one for the whole total is a full refund - the caller
		// should say so, rather than leave a row that claims both.
		if ( ServiceOrder::STATUS_PARTIALLY_REFUNDED === $status
			&& ( $amount_m <= 0 || $amount_m >= $total_m ) ) {
			wpss_log(
				sprintf(
					'Refused a partial refund on order %d: amount %s is not between 0 and the order total %s.',
					$order_id,
					null === $amount ? 'null' : (string) $amount,
					(string) $total
				),
				'error'
			);

			return $result( false, 'refused', 0.0, (string) $order->status, null, __( 'A partial refund needs an amount greater than zero and less than the order total.', 'wp-sell-services' ) );
		}

		// A partial that covers exactly what is left completes the refund and
		// is recorded as one; a larger amount is clamped to what is left rather
		// than trusted - it would otherwise claw back more from the vendor than
		// they ever earned. NULL / 0 for a full refund means "the remainder".
		$delta_m = ( $amount_m <= 0 || $amount_m >= $remaining_m ) ? $remaining_m : $amount_m;
		$closes  = $delta_m >= $remaining_m;

		if ( $closes ) {
			$status = ServiceOrder::STATUS_REFUNDED;
		}

		$delta      = wpss_amount_from_minor_units( $delta_m, $currency );
		$cumulative = wpss_amount_from_minor_units( $previous_m + $delta_m, $currency );

		// Refuse before any money moves if the order may not take this status.
		// Asking afterwards is how a refunded buyer ended up on an order that
		// still read "in progress".
		if ( $order->status !== $status && ! $this->can_transition( (string) $order->status, $status ) ) {
			wpss_log( sprintf( 'Refused a refund on order %d: "%s" cannot move to "%s".', $order_id, (string) $order->status, $status ), 'warning' );
			return $result( false, 'refused', 0.0, (string) $order->status, null, __( 'This order cannot be refunded from its current status.', 'wp-sell-services' ) );
		}

		$gateway = null;

		$provider = wpss_get_order_provider();
		$unsent   = (float) $provider->get_item_meta( $order_id, OrderWorkflowManager::REFUND_PENDING_META );

		if ( ! $settled_at_rail ) {
			$gateway = ( new OrderWorkflowManager() )->refund_at_gateway( $order, $delta, ! $closes );

			if ( is_array( $gateway ) && empty( $gateway['success'] ) && empty( $gateway['manual'] ) ) {
				$message = (string) ( $gateway['message'] ?? '' );

				OrderWorkflowManager::flag_refund_failed(
					$order_id,
					$delta,
					$message,
					array(
						'status'     => $status,
						'origin'     => (string) ( $ctx['origin'] ?? 'admin' ),
						'dispute_id' => (int) ( $ctx['dispute_id'] ?? 0 ),
						'resolution' => (string) ( $ctx['resolution'] ?? '' ),
					)
				);

				return $result( false, 'failed', $delta, (string) $order->status, $gateway, '' !== $message ? $message : __( 'The payment gateway refused the refund.', 'wp-sell-services' ) );
			}

			self::$gateway_results[ $order_id ] = $gateway;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $table, array( 'refunded_amount' => $cumulative ), array( 'id' => $order_id ), array( '%f' ), array( '%d' ) );

		// The refund's tax, tax by tax (wpss_refund_tax_share()). Only these keys are written, in place: the
		// gateway call above took time, and a copy of the whole meta read before it would undo other writers.
		$tax_share = wpss_refund_tax_share( $order, $delta, $closes );
		// Each refund is kept with its date, so the tax report puts it in the period it happened in, not the sale's
		// (a refund next quarter must not rewrite a period already filed). Under the per-order refund lock.
		$events   = is_array( $order->meta['refund_events'] ?? null ) ? $order->meta['refund_events'] : array();
		$events[] = array(
			'at'     => gmdate( 'Y-m-d H:i:s' ),
			'amount' => $delta,
			'tax'    => $tax_share['share'],
			'parts'  => $tax_share['parts'],
			'ref'    => (string) ( $gateway['refund_id'] ?? $ctx['refund_id'] ?? '' ),
		);
		self::write_meta_keys( $order_id, $tax_share['meta'] + array( 'refund_events' => $events ) );

		self::$refund_deltas[ $order_id ] = $delta;

		if ( $settled_at_rail ) {
			self::mark_settled_at_rail( $order_id );
		}

		try {
			if ( $order->status === $status ) {
				// A second partial on an already partially refunded order is
				// not a transition, so update_status() would (rightly) do
				// nothing. The money still moved: run the same handlers a
				// transition would, once, with the new amount on the row.
				do_action( "wpss_order_status_{$status}", $order_id, $order->status );
				// Both sides hear of this refund too; the notice hangs on a transition, and this is none.
				( new NotificationService() )->notify_order_status( $order_id, $status, $order->status );
				$moved = true;
			} else {
				$moved = $this->update_status( $order_id, $status, '', $order->status );
			}
		} finally {
			unset( self::$refund_deltas[ $order_id ], self::$gateway_results[ $order_id ] );

			if ( $settled_at_rail ) {
				self::clear_settled_at_rail( $order_id );
			}
		}

		if ( ! $moved ) {
			// Put the column back exactly as it was - including NULL, which is
			// itself meaningful. Leaving the attempted amount behind would
			// misreport a refund that never happened.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array( 'refunded_amount' => $order->refunded_amount ),
				array( 'id' => $order_id ),
				array( '%f' ),
				array( '%d' )
			);
			// Back to the refund tax and refund list the order had before this refund (none: the keys go).
			$written = $tax_share['meta'] + array( 'refund_events' => true );
			self::write_meta_keys( $order_id, array_intersect_key( $order->meta, $written ) + array_fill_keys( array_keys( $written ), null ) );

			if ( ! empty( $gateway['manual'] ) ) {
				$provider->update_item_meta( $order_id, OrderWorkflowManager::REFUND_PENDING_META, $unsent );
			}

			wpss_log(
				sprintf( 'Order %d: refund to "%s" was refused; refunded_amount restored.', $order_id, $status ),
				'warning'
			);

			// ponytail: the transition was checked before the gateway call, so
			// this only happens when the order changed underneath us in between.
			// Money that moved is shouted about rather than reversed; a row lock
			// around the whole event is the upgrade if this ever shows up in logs.
			if ( is_array( $gateway ) && ! empty( $gateway['success'] ) && empty( $gateway['manual'] ) ) {
				wpss_log( sprintf( 'Order %d: the gateway refunded %s but the order could not be moved to "%s". Record the refund by hand.', $order_id, (string) $delta, $status ), 'error' );
				/**
				 * Fires when a gateway refunded money but the order could not record it.
				 *
				 * @since 1.9.2
				 *
				 * @param int    $order_id Order ID.
				 * @param float  $amount   Amount the gateway refunded.
				 * @param string $status   Status the order could not move to.
				 */
				do_action( 'wpss_order_refund_unrecorded', $order_id, (float) $delta, $status );
			}

			return $result( false, 'refused', 0.0, (string) $order->status, $gateway, __( 'The order changed while the refund was being recorded. Reload it and check its status.', 'wp-sell-services' ) );
		}

		OrderWorkflowManager::clear_failed_refund( $order_id );

		if ( is_array( $gateway ) && ! empty( $gateway['success'] ) ) {
			OrderWorkflowManager::remember_gateway_refund( $order_id, (string) ( $gateway['refund_id'] ?? '' ) );
		}

		// A full refund returns everything the buyer paid for this order,
		// including the extensions and tips they paid for separately. The seam
		// used to stop at the parent, so the extension stayed completed and
		// credited - the buyer never got it back and the vendor kept it
		// (Basecamp 10336467671). A refund that started at the rail is left
		// alone: those children were separate charges the rail did not touch,
		// so they are listed for the owner instead of refunded blind.
		$children = array();

		if ( ServiceOrder::STATUS_REFUNDED === $status && ! $settled_at_rail && 'cascade' !== ( $ctx['origin'] ?? '' ) ) {
			$children = $this->refund_paid_children( $order_id );
		}

		if ( $settled_at_rail ) {
			$outcome = 'settled_at_rail';

			// The money is already back, so a full refund closes the payment
			// here. The admin path closes it after its own gateway call; a
			// refund made at the rail used to leave the order refunded with
			// its payment still "paid".
			if ( ServiceOrder::STATUS_REFUNDED === $status ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $table, array( 'payment_status' => 'refunded' ), array( 'id' => $order_id ), array( '%s' ), array( '%d' ) );
			}
		} elseif ( null === $gateway ) {
			$outcome = 'recorded';
		} else {
			$outcome = empty( $gateway['manual'] ) ? 'moved' : 'manual';
		}

		if ( ServiceOrder::STATUS_PARTIALLY_REFUNDED === $status ) {
			$status = $this->resume_after_partial_refund( $order_id, (string) $order->status, 'dispute' === ( $ctx['origin'] ?? '' ) );
		}

		$recorded             = $result( true, $outcome, $delta, $status, $gateway );
		$recorded['children'] = $children;

		// A dispute ruling resolves its own dispute; every other full refund
		// leaves nothing to dispute (Basecamp 10372723332).
		if ( ServiceOrder::STATUS_REFUNDED === $status && 'dispute' !== ( $ctx['origin'] ?? '' ) ) {
			( new DisputeService() )->close_for_refund( $order_id, (string) ( $ctx['origin'] ?? 'admin' ) );
		}

		return $recorded;
	}

	/**
	 * Refund a project paid in phases: every paid phase in full, each on its own charge, then the project itself.
	 *
	 * The project carries no money, so its own total says "nothing left to refund". When a gateway refuses a phase,
	 * the phases before it stay refunded and the project stays as it is; asking again refunds only what is left.
	 *
	 * @since 2.1.1
	 *
	 * @param ServiceOrder         $project Project order.
	 * @param string               $status  Requested status; a part of a project is refunded on its phase instead.
	 * @param array<string, mixed> $ctx     Caller context.
	 * @param callable             $result  Builds the outcome array.
	 * @return array<string, mixed> Same shape as apply_refund().
	 */
	private function refund_phases( ServiceOrder $project, string $status, array $ctx, callable $result ): array {
		$project_id = (int) $project->id;
		$current    = (string) $project->status;
		$refuse     = static fn( string $message ): array => $result( false, 'refused', 0.0, $current, null, $message );

		if ( ServiceOrder::STATUS_REFUNDED !== $status ) {
			return $refuse( __( 'This project is paid in phases. To return a part, refund the phase it belongs to on its own order page, then close the dispute.', 'wp-sell-services' ) );
		}

		if ( ServiceOrder::STATUS_REFUNDED === $current ) {
			return $refuse( __( 'This order has already been refunded in full.', 'wp-sell-services' ) );
		}

		if ( ! $this->can_transition( $current, $status ) ) {
			return $refuse( __( 'This order cannot be refunded from its current status.', 'wp-sell-services' ) );
		}

		$phases = ( new MilestoneService() )->get_for_parent( $project_id );
		$paid   = array_filter( $phases, static fn( array $phase ): bool => 'paid' === $phase['payment_status'] && ! in_array( $phase['status'], array( ServiceOrder::STATUS_REFUNDED, ServiceOrder::STATUS_CANCELLED ), true ) );

		if ( ! $paid && ! in_array( ServiceOrder::STATUS_REFUNDED, array_column( $phases, 'status' ), true ) ) {
			return $refuse( __( 'Nothing has been paid on this project, so there is nothing to refund. Close the dispute or cancel the project instead.', 'wp-sell-services' ) );
		}

		// Before any money moves: a phase paid through a shop can only be refunded there.
		foreach ( $paid as $phase ) {
			$rail = wpss_order_money_rail( $this->get( $phase['id'] ) );

			if ( '' !== $rail ) {
				return $refuse(
					sprintf(
						/* translators: 1: phase title, 2: platform name, for example WooCommerce. */
						__( 'The phase "%1$s" was paid through %2$s. Refund it there first; the refund is recorded here when it is made.', 'wp-sell-services' ),
						$phase['title'],
						$rail
					)
				);
			}
		}

		$currency = (string) $project->currency;
		$sent_m   = 0;
		$outcome  = 'recorded';
		$children = array();

		foreach ( $paid as $phase ) {
			$refund = $this->refund( $phase['id'], null, $status, $ctx );

			if ( ! $refund['ok'] ) {
				$message = sprintf(
					/* translators: 1: phase title, 2: why its refund failed, 3: amount already refunded on the other phases. */
					__( 'Phase "%1$s": %2$s Already sent back on the other phases: %3$s.', 'wp-sell-services' ),
					$phase['title'],
					$refund['message'],
					wpss_format_price( wpss_amount_from_minor_units( $sent_m, $currency ), $currency )
				);
				return $result( false, $refund['outcome'], wpss_amount_from_minor_units( $sent_m, $currency ), $current, $refund['gateway'], $message );
			}

			$sent_m                  += wpss_amount_to_minor_units( $refund['amount'], $currency );
			$outcome                  = 'manual' === $outcome ? $outcome : $refund['outcome'];
			$children[ $phase['id'] ] = $refund['outcome'];
			( new DisputeService() )->close_for_refund( $phase['id'], (string) ( $ctx['origin'] ?? 'admin' ) );
		}

		// The money went back on the phases: the project's own step moves none.
		self::$refund_deltas[ $project_id ]   = 0.0;
		self::$gateway_results[ $project_id ] = null;

		try {
			$moved = $this->update_status( $project_id, $status, '', $current );
		} finally {
			unset( self::$refund_deltas[ $project_id ], self::$gateway_results[ $project_id ] );
		}

		if ( ! $moved ) {
			return $refuse( __( 'The order changed while the refund was being recorded. Reload it and check its status.', 'wp-sell-services' ) );
		}

		$done             = $result( true, $outcome, wpss_amount_from_minor_units( $sent_m, $currency ), $status );
		$done['children'] = $children + $this->refund_paid_children( $project_id );

		return $done;
	}

	/**
	 * Put an order that was still open back to the status it had before a partial refund.
	 *
	 * The buyer got part of the money back; the work goes on. Left on "partially refunded" the order had no
	 * Deliver or Accept button and the vendor was never paid for the rest (Basecamp 10641612456). The refund
	 * itself stays on the order (refunded_amount), and completing it pays the vendor their share of the rest.
	 * An open dispute stays open: only its ruling, or closing it, lets the order go on.
	 *
	 * @since 2.1.1
	 *
	 * @param int    $order_id Order ID.
	 * @param string $before   Status the order had when the refund was made.
	 * @param bool   $ruling   Whether a dispute ruling made the refund.
	 * @return string Status the order has now.
	 */
	private function resume_after_partial_refund( int $order_id, string $before, bool $ruling ): string {
		if ( $ruling && ServiceOrder::STATUS_DISPUTED === $before ) {
			$before = DisputeWorkflowManager::status_before_dispute( $order_id );
		}

		$disputed = ServiceOrder::STATUS_DISPUTED === $before;
		$note     = $disputed
			? __( 'Part of the payment was refunded; the dispute is still open.', 'wp-sell-services' )
			: __( 'Part of the payment was refunded; the work goes on.', 'wp-sell-services' );

		return ( $disputed || in_array( $before, self::OPEN_ORDER_STATUSES, true ) ) && DisputeWorkflowManager::hand_back_order( $order_id, $before, $note )
			? $before
			: ServiceOrder::STATUS_PARTIALLY_REFUNDED;
	}

	/**
	 * Refund the paid extensions and tips hanging off an order.
	 *
	 * Each child goes through refund() on its own - its own gateway charge, its
	 * own vendor reversal, its own failed flag if the gateway refuses. A child
	 * that fails does not undo the parent: the buyer got that money back.
	 * Milestone phases are not included; they are paid and settled as their
	 * own orders.
	 *
	 * @since 1.8.0
	 *
	 * @param int $parent_id Parent order ID.
	 * @return array<int, string> Child order ID => refund outcome.
	 */
	public function refund_paid_children( int $parent_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed lookup (idx_platform) per full refund.
		$child_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}wpss_orders
				WHERE platform IN (%s, %s) AND platform_order_id = %d
				AND payment_status = 'paid' AND status <> %s
				ORDER BY id ASC",
				ServiceOrder::SUB_ORDER_TYPE_EXTENSION,
				ServiceOrder::SUB_ORDER_TYPE_TIP,
				$parent_id,
				ServiceOrder::STATUS_REFUNDED
			)
		);

		$outcomes = array();

		foreach ( array_map( 'intval', $child_ids ) as $child_id ) {
			$child_result          = $this->refund( $child_id, null, ServiceOrder::STATUS_REFUNDED, array( 'origin' => 'cascade' ) );
			$outcomes[ $child_id ] = $child_result['outcome'];
		}

		return $outcomes;
	}

	/**
	 * Apply a refund and report only whether the order moved.
	 *
	 * Kept for callers written before refund() returned the outcome. A refund
	 * the gateway refused now returns false here - the order did not move.
	 *
	 * @since 1.2.3
	 *
	 * @param int        $order_id        Order ID.
	 * @param float|null $amount          Amount refunded to the buyer; NULL means the remainder.
	 * @param string     $status          Target status.
	 * @param bool       $settled_at_rail Whether the money already went back at the rail.
	 * @return bool True when the order actually moved.
	 */
	public function apply_refund_status( int $order_id, ?float $amount, string $status, bool $settled_at_rail = false ): bool {
		return $this->refund( $order_id, $amount, $status, array( 'settled_at_rail' => $settled_at_rail ) )['ok'];
	}

	/**
	 * Try again a refund the gateway refused.
	 *
	 * Replays what OrderWorkflowManager::REFUND_FAILED_META recorded. A refund
	 * that came from a dispute ruling is replayed through the dispute, so the
	 * dispute closes when the money finally moves.
	 *
	 * @since 1.8.0
	 *
	 * @param int $order_id Order ID.
	 * @return array Same shape as refund().
	 */
	public function retry_refund( int $order_id ): array {
		$failed = OrderWorkflowManager::get_failed_refund( $order_id );

		if ( null === $failed ) {
			return array(
				'ok'           => false,
				'outcome'      => 'refused',
				'amount'       => 0.0,
				'status_after' => '',
				'gateway'      => null,
				'message'      => __( 'There is no failed refund to retry on this order.', 'wp-sell-services' ),
				'retryable'    => false,
			);
		}

		// ponytail: no gateway idempotency key. Stripe caches a failed request
		// under its key for 24h, so a keyed retry after the admin fixes the
		// cause would replay the old failure. The timeout case (the first
		// attempt really went through) heals itself: the rail's refund webhook
		// records it via handle_gateway_refund(), which clears this flag and
		// the Retry box with it. Upgrade path if webhooks are missing: look up
		// existing refunds on the charge before retrying.
		$status = (string) $failed['status'];
		$amount = ServiceOrder::STATUS_PARTIALLY_REFUNDED === $status ? (float) $failed['amount'] : null;

		if ( 'dispute' === $failed['origin'] && ! empty( $failed['dispute_id'] ) ) {
			$disputes = new DisputeService();
			$ok       = $disputes->resolve( (int) $failed['dispute_id'], (string) $failed['resolution'], __( 'Refund retried after the gateway refused it.', 'wp-sell-services' ), get_current_user_id(), (float) ( $amount ?? 0.0 ) );

			return array(
				'ok'           => $ok,
				'outcome'      => $ok ? 'moved' : 'failed',
				'amount'       => (float) $failed['amount'],
				'status_after' => $ok ? $status : '',
				'gateway'      => null,
				'message'      => $ok ? '' : $disputes->last_error(),
				'retryable'    => ! $ok,
			);
		}

		return $this->refund( $order_id, $amount, $status, array( 'origin' => 'retry' ) );
	}

	/**
	 * Update order status.
	 *
	 * @param int    $order_id      Order ID.
	 * @param string $new_status    New status.
	 * @param string $note          Optional status note.
	 * @param string $expected_from Optional. The status the caller believes the
	 *                              order is in. The UPDATE is conditioned on it
	 *                              (defaults to the status read here), so two
	 *                              concurrent writers cannot both succeed: the
	 *                              second finds 0 rows and returns false.
	 * @return bool
	 */
	public function update_status( int $order_id, string $new_status, string $note = '', string $expected_from = '' ): bool {
		$order = $this->get( $order_id );

		if ( ! $order ) {
			return false;
		}

		$old_status = $order->status;

		// Refunded and partially refunded are money facts, written only by
		// refund(), which sizes the amount and asks the gateway first. A bare
		// status change to either used to fire the refund handlers with nothing
		// sized and nothing asked.
		if ( in_array( $new_status, array( ServiceOrder::STATUS_REFUNDED, ServiceOrder::STATUS_PARTIALLY_REFUNDED ), true )
			&& ! isset( self::$refund_deltas[ $order_id ] ) ) {
			wpss_log( sprintf( 'Order %d: "%s" can only be reached through OrderService::refund(); not applied.', $order_id, $new_status ), 'warning' );
			return false;
		}

		if ( '' !== $expected_from && $expected_from !== $old_status ) {
			wpss_log( sprintf( 'Order %d: expected status "%s" but found "%s"; "%s" not applied.', $order_id, $expected_from, $old_status, $new_status ), 'warning' );
			return false;
		}

		// Skip if already in the target status (prevents duplicate system messages from cron re-runs).
		if ( $old_status === $new_status ) {
			return true;
		}

		// Validate status transition.
		// A partial refund during a dispute puts the order straight back to disputed (resume_after_partial_refund()).
		$back_to_dispute = ServiceOrder::STATUS_DISPUTED === $new_status && DisputeWorkflowManager::is_restoring_order( $order_id );

		if ( ! $back_to_dispute && ! $this->can_transition( $old_status, $new_status ) ) {
			return false;
		}

		/**
		 * Filter whether an order status change should proceed.
		 *
		 * Return false to prevent the status change, or a WP_Error to prevent
		 * and provide an error reason.
		 *
		 * @since 1.1.0
		 * @param bool|WP_Error $allow      Whether to allow the status change. Default true.
		 * @param int           $order_id   Order ID.
		 * @param string        $new_status New status being set.
		 * @param string        $old_status Current order status.
		 */
		$allow = apply_filters( 'wpss_pre_order_status_change', true, $order_id, $new_status, $old_status );

		if ( false === $allow || is_wp_error( $allow ) ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		$data = array(
			'status'     => $new_status,
			'updated_at' => wpss_order_timestamp( 'updated_at', $order_id ),
		);

		// Set timestamps based on status.
		if ( ServiceOrder::STATUS_IN_PROGRESS === $new_status && ! $order->started_at ) {
			$data['started_at'] = wpss_order_timestamp( 'started_at', $order_id );
		}

		// A dispute handing a completed order back keeps its original completion
		// time, so the review window and earnings periods do not restart.
		if ( ServiceOrder::STATUS_COMPLETED === $new_status
			&& ! ( $order->completed_at && DisputeWorkflowManager::is_restoring_order( $order_id ) ) ) {
			$data['completed_at'] = wpss_order_timestamp( 'completed_at', $order_id );
		}

		// An order that leaves its dispute gives the buyer the full review time again. Before the
		// UPDATE, so the auto-complete sweep never sees the order handed back with its old time.
		if ( ServiceOrder::STATUS_DISPUTED === $old_status ) {
			self::write_meta_keys( $order_id, array( 'review_from' => current_time( 'mysql', true ) ) );
			( new MilestoneService() )->restart_waiting_reviews( $order_id );
		}

		// Conditioned on the status just read: a concurrent writer that moved
		// the order first leaves this UPDATE with 0 rows, and the hooks below
		// must not fire for a transition that did not happen.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$table,
			$data,
			array(
				'id'     => $order_id,
				'status' => $old_status,
			)
		);

		if ( ! $result ) {
			if ( 0 === $result ) {
				wpss_log( sprintf( 'Order %d: status changed under us while moving "%s" to "%s"; not applied.', $order_id, $old_status, $new_status ), 'warning' );
			}
			return false;
		}

		// Determine whether the transition bypassed the natural state machine.
		// can_transition() above already approved it, so false from
		// can_transition_naturally() here means the admin/manage_orders cap
		// short-circuit at L237 accepted something the map would have rejected.
		$is_forced = ! $back_to_dispute && ! $this->can_transition_naturally( $old_status, $new_status );
		$actor_id  = (int) get_current_user_id();

		// Log status change to the conversation system message trail.
		$this->log_status_change( $order_id, $old_status, $new_status, $note, $actor_id, $is_forced );

		if ( ServiceOrder::STATUS_CANCELLED === $old_status ) {
			OrderWorkflowManager::unqueue_cancel_refund( $order );
		}

		/**
		 * Fires when order status changes.
		 *
		 * @param int    $order_id   Order ID.
		 * @param string $new_status New status.
		 * @param string $old_status Old status.
		 */
		do_action( 'wpss_order_status_changed', $order_id, $new_status, $old_status );
		do_action( "wpss_order_status_{$new_status}", $order_id, $old_status );

		return true;
	}

	/**
	 * Check if status transition is valid.
	 *
	 * @param string $from Current status.
	 * @param string $to   Target status.
	 * @return bool
	 */
	public function can_transition( string $from, string $to ): bool {
		// A status that does not exist is refused for everyone, admins
		// included. The capability bypass below used to accept any string, so
		// "banana" was stored and the order lost every action it had
		// (Basecamp 10336370527).
		if ( ! isset( ServiceOrder::get_statuses()[ $to ] ) ) {
			return false;
		}

		// Only site staff (wpss_manage_orders is admin-side; vendors hold
		// wpss_vendor_orders, which never reaches here) can force a status
		// transition. The forcing is audited downstream via
		// can_transition_naturally() → log_status_change()/AuditLogService so
		// forensics can tell a natural transition from a cap-bypass.
		if ( current_user_can( 'manage_options' ) || current_user_can( 'wpss_manage_orders' ) ) {
			return true;
		}

		return $this->can_transition_naturally( $from, $to );
	}

	/**
	 * Check whether a transition is permitted by the natural state machine,
	 * without honoring the admin/manage_orders capability bypass.
	 *
	 * Public so callers (update_status, audit log) can distinguish between a
	 * transition that the workflow rules actually allow and a transition that
	 * only succeeded because an admin was on the request.
	 *
	 * @since 1.1.0
	 *
	 * @param string $from Current status.
	 * @param string $to   Target status.
	 * @return bool True if the transition is in the rule map.
	 */
	public function can_transition_naturally( string $from, string $to ): bool {
		$transitions = $this->get_natural_transitions( $from, $to );

		return isset( $transitions[ $from ] ) && in_array( $to, $transitions[ $from ], true );
	}

	/**
	 * Get the natural order-status transition map.
	 *
	 * @since 1.1.0
	 *
	 * @param string $from Current status (passed to the filter for context).
	 * @param string $to   Target status (passed to the filter for context).
	 * @return array<string, array<int, string>>
	 */
	private function get_natural_transitions( string $from = '', string $to = '' ): array {
		$transitions = array(
			// Standard workflow statuses.
			ServiceOrder::STATUS_PENDING_PAYMENT        => array(
				ServiceOrder::STATUS_PENDING_REQUIREMENTS,
				ServiceOrder::STATUS_CANCELLED,
				ServiceOrder::STATUS_PENDING,
			),
			ServiceOrder::STATUS_PENDING_REQUIREMENTS   => array(
				ServiceOrder::STATUS_IN_PROGRESS,
				ServiceOrder::STATUS_CANCELLED,
				ServiceOrder::STATUS_ON_HOLD,
				ServiceOrder::STATUS_REQUIREMENTS_SUBMITTED,
			),
			ServiceOrder::STATUS_IN_PROGRESS            => array(
				ServiceOrder::STATUS_PENDING_APPROVAL,
				ServiceOrder::STATUS_ON_HOLD,
				ServiceOrder::STATUS_CANCELLED,
				ServiceOrder::STATUS_LATE,
				ServiceOrder::STATUS_CANCELLATION_REQUESTED,
				ServiceOrder::STATUS_DELIVERED,
				// Milestone-contract parents skip pending_approval because every
				// phase has its own submit + approve cycle; when the last phase
				// closes, the parent auto-flips straight from in_progress to
				// completed via the `wpss_milestone_approved` handler.
				ServiceOrder::STATUS_COMPLETED,
			),
			ServiceOrder::STATUS_PENDING_APPROVAL       => array(
				ServiceOrder::STATUS_COMPLETED,
				ServiceOrder::STATUS_REVISION_REQUESTED,
				ServiceOrder::STATUS_CANCELLED,
			),
			ServiceOrder::STATUS_REVISION_REQUESTED     => array(
				ServiceOrder::STATUS_IN_PROGRESS,
				ServiceOrder::STATUS_PENDING_APPROVAL,
				ServiceOrder::STATUS_CANCELLED,
				// Past the revision's own deadline (check_late_orders()).
				ServiceOrder::STATUS_LATE,
				// The seller may ask the buyer to cancel (request_seller_cancellation()).
				ServiceOrder::STATUS_CANCELLATION_REQUESTED,
			),
			ServiceOrder::STATUS_LATE                   => array(
				ServiceOrder::STATUS_IN_PROGRESS,
				ServiceOrder::STATUS_PENDING_APPROVAL,
				ServiceOrder::STATUS_CANCELLED,
				ServiceOrder::STATUS_DELIVERED,
				// The seller may ask the buyer to cancel (request_seller_cancellation()).
				ServiceOrder::STATUS_CANCELLATION_REQUESTED,
				// A phased project closes with its last phase, late or not (MilestoneService::sync_contract()).
				ServiceOrder::STATUS_COMPLETED,
			),
			ServiceOrder::STATUS_ON_HOLD                => array(
				ServiceOrder::STATUS_IN_PROGRESS,
				ServiceOrder::STATUS_CANCELLED,
			),
			// A declined seller request restores the status the order had (late, revision requested).
			ServiceOrder::STATUS_CANCELLATION_REQUESTED => array(
				ServiceOrder::STATUS_CANCELLED,
				ServiceOrder::STATUS_IN_PROGRESS,
				ServiceOrder::STATUS_LATE,
				ServiceOrder::STATUS_REVISION_REQUESTED,
			),
			// The four rulings, plus every status a dispute can be opened from:
			// a dispute closed without a ruling hands the order back to where
			// it was (DisputeWorkflowManager::cancel()), and the opener may do
			// that without admin rights.
			ServiceOrder::STATUS_DISPUTED               => array_merge(
				array(
					ServiceOrder::STATUS_COMPLETED,
					ServiceOrder::STATUS_CANCELLED,
					ServiceOrder::STATUS_REFUNDED,
					ServiceOrder::STATUS_PARTIALLY_REFUNDED,
				),
				DisputeService::DISPUTABLE_ORDER_STATUSES
			),
			// A PARTIAL refund is a money fact, not the end of the job: the
			// buyer got some of it back and the vendor is still owed the rest.
			// This status was previously a destination only — never a key — so
			// the order froze the moment a partial refund landed. It could never
			// reach completed, which meant the vendor was never credited for the
			// share the buyer kept paying, and the only escape was an admin
			// force-transition.
			//
			// The work therefore continues: refund() puts an open order straight back to
			// the status it had (resume_after_partial_refund()), and the two money endings (settle in full, or escalate
			// to a full refund) both stay reachable. Full `refunded` remains
			// terminal — that one really is the end.
			ServiceOrder::STATUS_PARTIALLY_REFUNDED     => array_merge(
				self::OPEN_ORDER_STATUSES,
				array(
					ServiceOrder::STATUS_COMPLETED,
					ServiceOrder::STATUS_CANCELLED,
					ServiceOrder::STATUS_REFUNDED,
				)
			),
			// REST API workflow statuses.
			ServiceOrder::STATUS_PENDING                => array(
				ServiceOrder::STATUS_ACCEPTED,
				ServiceOrder::STATUS_REJECTED,
				ServiceOrder::STATUS_CANCELLED,
			),
			ServiceOrder::STATUS_ACCEPTED               => array(
				ServiceOrder::STATUS_IN_PROGRESS,
				ServiceOrder::STATUS_REQUIREMENTS_SUBMITTED,
				ServiceOrder::STATUS_CANCELLED,
			),
			ServiceOrder::STATUS_REQUIREMENTS_SUBMITTED => array(
				ServiceOrder::STATUS_IN_PROGRESS,
				ServiceOrder::STATUS_CANCELLED,
			),
			ServiceOrder::STATUS_DELIVERED              => array(
				ServiceOrder::STATUS_COMPLETED,
				ServiceOrder::STATUS_REVISION_REQUESTED,
			),
		);

		// Every -> disputed edge comes from the one list DisputeService opens
		// from. They were written out by hand here and missed completed, so a
		// buyer inside the dispute window saw the button and every submit
		// failed (Basecamp 10336467327). The window itself is open_guard()'s.
		foreach ( DisputeService::dispute_source_statuses() as $dispute_source ) {
			$transitions[ $dispute_source ][] = ServiceOrder::STATUS_DISPUTED;
		}

		// Refund is a money action, not a workflow step: policy is that any PAID
		// order is refundable at any stage (quality problems surface after
		// delivery). So refunded / partially_refunded are reachable targets from
		// every post-payment status, making the state machine agree with
		// wpss_order_is_refundable() instead of only permitting disputed →
		// refunded. Whether the order was actually PAID is enforced at the refund
		// gates by wpss_order_is_refundable(); the map only says the transition is
		// structurally legal. Unpaid stages (pending_payment) are intentionally
		// excluded — there is nothing to refund before capture.
		$refund_targets      = array(
			ServiceOrder::STATUS_REFUNDED,
			ServiceOrder::STATUS_PARTIALLY_REFUNDED,
		);
		$paid_stage_statuses = array(
			ServiceOrder::STATUS_PENDING_REQUIREMENTS,
			ServiceOrder::STATUS_REQUIREMENTS_SUBMITTED,
			ServiceOrder::STATUS_ACCEPTED,
			ServiceOrder::STATUS_IN_PROGRESS,
			ServiceOrder::STATUS_PENDING_APPROVAL,
			ServiceOrder::STATUS_DELIVERED,
			ServiceOrder::STATUS_REVISION_REQUESTED,
			ServiceOrder::STATUS_LATE,
			ServiceOrder::STATUS_ON_HOLD,
			ServiceOrder::STATUS_CANCELLATION_REQUESTED,
			ServiceOrder::STATUS_COMPLETED,
			ServiceOrder::STATUS_CANCELLED,
			ServiceOrder::STATUS_DISPUTED,
			ServiceOrder::STATUS_PARTIALLY_REFUNDED,
		);
		foreach ( $paid_stage_statuses as $paid_status ) {
			$existing                    = $transitions[ $paid_status ] ?? array();
			$transitions[ $paid_status ] = array_values( array_unique( array_merge( $existing, $refund_targets ) ) );
		}

		/**
		 * Filter allowed status transitions.
		 *
		 * @param array  $transitions Allowed transitions map.
		 * @param string $from        Current status.
		 * @param string $to          Target status.
		 */
		return apply_filters( 'wpss_order_status_transitions', $transitions, $from, $to );
	}

	/**
	 * Start order work.
	 *
	 * The delivery deadline is NOT reset here — it was already set when
	 * requirements were submitted (the real clock start). This method
	 * only transitions the status to in_progress and records started_at.
	 *
	 * The status transition is the source of truth: `started_at` is only
	 * written when the transition to in_progress actually succeeds, so a
	 * rejected transition never leaves an order with a started_at timestamp
	 * but a stale status. Returning the transition result lets callers
	 * surface a silent stuck order instead of reporting false success.
	 *
	 * @param int $order_id Order ID.
	 * @return bool True when the order is in_progress after this call.
	 */
	public function start_work( int $order_id ): bool {
		$order = $this->get( $order_id );

		if ( ! $order ) {
			return false;
		}

		// Already in progress — idempotent success (e.g. late requirements
		// submission, or a duplicate AJAX/REST request). Nothing to transition.
		if ( ServiceOrder::STATUS_IN_PROGRESS === $order->status ) {
			return true;
		}

		// Perform the status transition first. update_status() validates the
		// transition and records started_at itself (only when it is empty), so
		// a rejected transition leaves the order untouched.
		$transitioned = $this->update_status( $order_id, ServiceOrder::STATUS_IN_PROGRESS );

		if ( ! $transitioned ) {
			return false;
		}

		// Backfill started_at for the rare case where update_status() did not
		// set it (e.g. the order already carried a started_at from an earlier
		// state). The transition above is what makes the order "started".
		if ( ! $order->started_at ) {
			global $wpdb;
			$table = $wpdb->prefix . 'wpss_orders';

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array( 'started_at' => wpss_order_timestamp( 'started_at', (int) $order_id ) ),
				array( 'id' => $order_id )
			);
		}

		return true;
	}

	/**
	 * How many days the vendor has to deliver this order: the package's
	 * delivery time plus any add-on days (at least 1).
	 *
	 * Shared by the first deadline (requirements submitted) and a revision's
	 * deadline (DeliveryService::request_revision()), so both count the same.
	 *
	 * @since 1.8.0
	 *
	 * @param ServiceOrder $order Order.
	 * @return int Days.
	 */
	public function get_delivery_days( ServiceOrder $order ): int {
		// The package the buyer paid for (frozen snapshot, proposal, or the
		// live package by stable id) and the add-ons on the order, Express
		// included. Indexing _wpss_packages by package_id missed every order
		// carrying a stable id (1000+) and fell to 7 days.
		// An order with no package (a service sold without packages, or one
		// since deleted) has no snapshot; it takes the default days rather
		// than fataling the payment or requirements step.
		return wpss_line_delivery_days( $order->get_package_snapshot() ?? array(), is_array( $order->addons ) ? $order->addons : array() );
	}

	/**
	 * Set the delivery deadline when requirements are submitted.
	 *
	 * This is where the real delivery clock starts — vendors cannot begin
	 * work until they have requirements, so the deadline runs from here.
	 * The deadline set at mark_as_paid() is only a placeholder.
	 *
	 * @param int   $order_id   Order ID.
	 * @param array $field_data Submitted requirements data.
	 * @param array $attachments Uploaded attachments.
	 * @return void
	 */
	public function set_deadline_on_requirements( int $order_id, array $field_data, array $attachments ): void {
		$order = $this->get( $order_id );

		if ( ! $order ) {
			return;
		}

		$delivery_days = $this->get_delivery_days( $order );

		// Counted from when work started, so an imported or backdated order does not get a due date in the future.
		$start    = $order->started_at instanceof \DateTimeImmutable ? $order->started_at : new \DateTimeImmutable( 'now' );
		$deadline = $start->modify( '+' . $delivery_days . ' days' );

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array(
				'delivery_deadline' => $deadline->format( 'Y-m-d H:i:s' ),
				'original_deadline' => $deadline->format( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $order_id )
		);
	}

	/**
	 * Request revision.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $reason   Revision reason.
	 * @return bool
	 */
	public function request_revision( int $order_id, string $reason = '' ): bool {
		$order = $this->get( $order_id );

		if ( ! $order || ! $order->can_request_revision() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// Increment revision count.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET revisions_used = revisions_used + 1, updated_at = %s WHERE id = %d",
				current_time( 'mysql', true ),
				$order_id
			)
		);

		// The reason is a revision message on the order conversation: the one
		// store both order views, the vendor email and the REST order read from
		// (ServiceOrder::get_revision_reason()). Written here so the REST
		// action and the dashboard AJAX record it alike. Conversations are
		// created lazily, so a first revision on an order nobody had messaged
		// on used to drop the note on the floor.
		if ( '' !== $reason ) {
			$conversation_service = new ConversationService();
			$conversation         = $conversation_service->get_by_order( $order_id ) ?: $conversation_service->create_for_order( $order_id );
			if ( $conversation ) {
				$conversation_service->send_message( $conversation->id, $order->customer_id, $reason, array(), Message::TYPE_REVISION );
			}
		}

		return $this->update_status( $order_id, ServiceOrder::STATUS_REVISION_REQUESTED, $reason );
	}

	/**
	 * Cancel an order.
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $user_id  User ID requesting cancellation.
	 * @param string $reason   Cancellation reason.
	 * @param string $note     Optional details the person typed; kept with the reason.
	 * @return array{success: bool, message?: string}
	 */
	public function cancel( int $order_id, int $user_id, string $reason = '', string $note = '' ): array {
		$needs_note = self::other_needs_note( $reason, $note );
		if ( $needs_note ) {
			return $needs_note;
		}

		$order = $this->get( $order_id );

		if ( ! $order ) {
			return array(
				'success' => false,
				'message' => __( 'Order not found.', 'wp-sell-services' ),
			);
		}

		// Check if cancellation is allowed from current status.
		if ( ! $this->can_transition( $order->status, ServiceOrder::STATUS_CANCELLED ) ) {
			return array(
				'success' => false,
				'message' => __( 'This order cannot be cancelled in its current status.', 'wp-sell-services' ),
			);
		}

		// The reason and details typed with an immediate cancel go where a
		// cancellation REQUEST keeps them - the order's own cancellation record,
		// which both order screens and the admin screen read. They used to reach
		// only the audit row, as a raw key, and were shown nowhere (Basecamp
		// 10351457462). While the order is waiting on a cancellation request,
		// the record is that request being accepted and is kept. A record left
		// by a request that was turned down earlier is replaced: it used to
		// win, so a later cancel showed the old reason.
		global $wpdb;
		$note     = sanitize_textarea_field( $note );
		$reason   = sanitize_text_field( $reason );
		$old_meta = '';
		$stored   = false;

		if ( ( '' !== $reason || '' !== $note ) && ( ServiceOrder::STATUS_CANCELLATION_REQUESTED !== $order->status || null === $order->get_cancellation_request() ) ) {
			$old_meta = $this->store_cancellation( $order_id, $reason, $note, $user_id );
			$stored   = null !== $old_meta;
		}

		$label   = wpss_get_cancellation_reason_label( $reason );
		$updated = $this->update_status( $order_id, ServiceOrder::STATUS_CANCELLED, '' !== $note ? trim( $label . ' - ' . $note, ' -' ) : $label );

		if ( ! $updated ) {
			if ( $stored ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $wpdb->prefix . 'wpss_orders', array( 'meta' => '' === $old_meta ? null : $old_meta ), array( 'id' => $order_id ) );
			}

			return array(
				'success' => false,
				'message' => __( 'Failed to cancel order.', 'wp-sell-services' ),
			);
		}

		return array( 'success' => true );
	}

	/**
	 * Write an order's cancellation record: who, why, the details, when.
	 *
	 * The one writer, for a cancellation request and for an immediate cancel.
	 *
	 * @since 1.8.0
	 *
	 * @param int    $order_id Order ID.
	 * @param string $reason   Reason key, or free text.
	 * @param string $note     Details typed with it.
	 * @param int    $user_id  Who is cancelling.
	 * @return string|null The meta JSON as it was, to put back if the status
	 *                     change is refused; null when the write failed.
	 */
	private function store_cancellation( int $order_id, string $reason, string $note, int $user_id, string $from_status = '' ): ?string {
		global $wpdb;

		$table    = $wpdb->prefix . 'wpss_orders';
		$old_meta = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta FROM {$table} WHERE id = %d", $order_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$meta     = json_decode( $old_meta, true );
		$meta     = is_array( $meta ) ? $meta : array();

		$meta['cancellation_request'] = array(
			'reason'       => $reason,
			'note'         => sanitize_textarea_field( $note ),
			'requested_by' => $user_id,
			'requested_at' => current_time( 'mysql', true ),
		);

		// Where the order was, so a declined request puts it back there.
		if ( '' !== $from_status ) {
			$meta['cancellation_request']['from_status'] = $from_status;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// Only this key: a whole-meta write from this copy could undo another writer's key (an invoice number).
		return self::write_meta_keys( $order_id, array( 'cancellation_request' => $meta['cancellation_request'] ) ) ? $old_meta : null;
	}

	/**
	 * Request cancellation for an in-progress order.
	 *
	 * Buyer can request cancellation within 24h of work starting and before any delivery.
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $user_id  User ID requesting cancellation.
	 * @param string $reason   Cancellation reason key.
	 * @param string $note     Optional additional note.
	 * @return array{success: bool, message?: string}
	 */
	public function request_cancellation( int $order_id, int $user_id, string $reason, string $note = '' ): array {
		$needs_note = self::other_needs_note( $reason, $note );
		if ( $needs_note ) {
			return $needs_note;
		}

		$order = $this->get( $order_id );

		if ( ! $order ) {
			return array(
				'success' => false,
				'message' => __( 'Order not found.', 'wp-sell-services' ),
			);
		}

		if ( ServiceOrder::STATUS_IN_PROGRESS !== $order->status ) {
			return array(
				'success' => false,
				'message' => __( 'Order is not in progress.', 'wp-sell-services' ),
			);
		}

		// Check 24h window from started_at.
		if ( ! $order->started_at ) {
			return array(
				'success' => false,
				'message' => __( 'Order has not been started yet.', 'wp-sell-services' ),
			);
		}

		$now         = new \DateTimeImmutable( 'now', $order->started_at->getTimezone() );
		$hours_since = ( $now->getTimestamp() - $order->started_at->getTimestamp() ) / 3600;

		if ( $hours_since > wpss_cancel_window_hours() ) {
			return array(
				'success' => false,
				'message' => wpss_cancel_window_rule(),
			);
		}

		// Check no delivery exists.
		$delivery_service = new DeliveryService();
		$deliveries       = $delivery_service->get_order_deliveries( $order_id );

		if ( ! empty( $deliveries ) ) {
			return array(
				'success' => false,
				'message' => __( 'Cannot request cancellation after a delivery has been submitted.', 'wp-sell-services' ),
			);
		}

		// Stored in the order's meta, not vendor_notes, before the status
		// moves, so the status hooks (notification, email) can read it. The
		// 48-hour auto-cancel timer reads requested_at from here, which is
		// exactly why it must not live in a field anyone else can write
		// (Basecamp 10336370631).
		global $wpdb;
		$table    = $wpdb->prefix . 'wpss_orders';
		$old_meta = $this->store_cancellation( $order_id, sanitize_text_field( $reason ), $note, $user_id );

		if ( null === $old_meta ) {
			return array(
				'success' => false,
				'message' => __( 'Failed to save cancellation details.', 'wp-sell-services' ),
			);
		}

		$updated = $this->update_status(
			$order_id,
			ServiceOrder::STATUS_CANCELLATION_REQUESTED,
			$reason
		);

		if ( ! $updated ) {
			// Put meta back exactly as it was when the transition is refused.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array( 'meta' => '' === $old_meta ? null : $old_meta ),
				array( 'id' => $order_id )
			);

			return array(
				'success' => false,
				'message' => __( 'Failed to request cancellation.', 'wp-sell-services' ),
			);
		}

		/**
		 * Fires when a buyer requests order cancellation.
		 *
		 * @param int    $order_id Order ID.
		 * @param int    $user_id  User who requested.
		 * @param string $reason   Cancellation reason key.
		 * @param string $note     Additional note.
		 */
		do_action( 'wpss_cancellation_requested', $order_id, $user_id, $reason, $note );

		return array( 'success' => true );
	}

	/**
	 * Statuses in which a seller may ask the buyer to cancel an order.
	 *
	 * Paid work in flight only: pre-work orders the seller can still cancel
	 * outright, and a delivered order has its own accept / revise / dispute path.
	 *
	 * @since 1.9.3
	 *
	 * @return string[]
	 */
	public static function seller_cancellation_statuses(): array {
		return array(
			ServiceOrder::STATUS_IN_PROGRESS,
			ServiceOrder::STATUS_LATE,
			ServiceOrder::STATUS_REVISION_REQUESTED,
		);
	}

	/**
	 * "Other" says nothing on its own: the other side and the admin need the details (QA 10618432637).
	 *
	 * One rule for cancel(), request_cancellation() and request_seller_cancellation(), so AJAX, REST and
	 * the cancel-order ability refuse the same thing the modal does.
	 *
	 * @param string $reason Reason key.
	 * @param string $note   Details typed with it.
	 * @return array{success: false, code: string, message: string}|null Null when the request may go on.
	 */
	private static function other_needs_note( string $reason, string $note ): ?array {
		if ( 'other' !== $reason || '' !== trim( $note ) ) {
			return null;
		}

		return array(
			'success' => false,
			'code'    => 'wpss_cancel_details_required',
			'message' => __( 'Please describe the reason in the details.', 'wp-sell-services' ),
		);
	}

	/**
	 * A seller asks the buyer to cancel an order they cannot complete.
	 *
	 * The mirror of request_cancellation(): the buyer accepts (cancel and refund)
	 * or declines (back to work). There is no timer. A silent buyer does not
	 * lose the order; the owner can step in or the seller can open a dispute.
	 *
	 * @since 1.9.3
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $user_id  The vendor asking.
	 * @param string $reason   Cancellation reason key.
	 * @param string $note     Optional details.
	 * @return array{success: bool, message?: string}
	 */
	public function request_seller_cancellation( int $order_id, int $user_id, string $reason, string $note = '' ): array {
		$needs_note = self::other_needs_note( $reason, $note );
		if ( $needs_note ) {
			return $needs_note;
		}

		$order = $this->get( $order_id );

		if ( ! $order || (int) $order->vendor_id !== $user_id ) {
			return array(
				'success' => false,
				'message' => __( 'Order not found.', 'wp-sell-services' ),
			);
		}

		if ( ! in_array( $order->status, self::seller_cancellation_statuses(), true ) ) {
			return array(
				'success' => false,
				'message' => __( 'You cannot ask to cancel this order in its current status.', 'wp-sell-services' ),
			);
		}

		global $wpdb;
		// A key or free text, as cancel() keeps it: the label shows a key's words and text as written (sanitize_key
		// turned "The brief changed" into "thebriefchanged", Basecamp 10565224024).
		$old_meta = $this->store_cancellation( $order_id, sanitize_text_field( $reason ), $note, $user_id, (string) $order->status );

		if ( null === $old_meta ) {
			return array(
				'success' => false,
				'message' => __( 'Failed to save cancellation details.', 'wp-sell-services' ),
			);
		}

		if ( ! $this->update_status( $order_id, ServiceOrder::STATUS_CANCELLATION_REQUESTED, $reason ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $wpdb->prefix . 'wpss_orders', array( 'meta' => '' === $old_meta ? null : $old_meta ), array( 'id' => $order_id ) );

			return array(
				'success' => false,
				'message' => __( 'Failed to request cancellation.', 'wp-sell-services' ),
			);
		}

		/** This action is documented in OrderService::request_cancellation(). */
		do_action( 'wpss_cancellation_requested', $order_id, $user_id, $reason, $note );

		return array( 'success' => true );
	}

	/**
	 * Orders being resumed by a declined seller cancellation request, so the generic status notices stay quiet.
	 *
	 * @var array<int,true>
	 */
	private static array $declining_cancellation = array();

	/**
	 * Whether the order is being resumed by a declined seller cancellation request.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public static function is_declining_cancellation( int $order_id ): bool {
		return isset( self::$declining_cancellation[ $order_id ] );
	}

	/**
	 * The vendor turns down the buyer's cancellation request: the order goes to a dispute.
	 *
	 * The one implementation for the dashboard (AJAX) and REST, which had drifted (only REST fired
	 * wpss_order_disputed). The description carries the buyer's reason and details, so the admin sees
	 * both sides without opening the order (QA 10618432637). The caller checks who may respond.
	 *
	 * @since 2.1.0
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $user_id  The vendor.
	 * @param string $note     What the vendor wrote, if anything.
	 * @return array{success: bool, dispute_id?: int, message?: string}
	 */
	public function dispute_cancellation( int $order_id, int $user_id, string $note = '' ): array {
		$order   = $this->get( $order_id );
		$request = $order ? ( $order->get_cancellation_request() ?? array() ) : array();
		$lines   = array( '' !== trim( $note ) ? sanitize_textarea_field( $note ) : __( 'Vendor disputed the buyer cancellation request.', 'wp-sell-services' ) );

		if ( ! empty( $request['reason'] ) ) {
			/* translators: %s: the buyer's cancellation reason */
			$lines[] = sprintf( __( 'Buyer\'s reason: %s', 'wp-sell-services' ), wpss_get_cancellation_reason_label( (string) $request['reason'] ) );
		}
		if ( ! empty( $request['note'] ) ) {
			/* translators: %s: the buyer's cancellation details */
			$lines[] = sprintf( __( 'Buyer\'s details: %s', 'wp-sell-services' ), (string) $request['note'] );
		}

		$description = implode( "\n", $lines );
		$disputes    = new DisputeService();
		// A reason KEY in the reason column; the sentence is the description.
		$dispute_id = $disputes->open( $order_id, $user_id, \WPSellServices\Models\Dispute::REASON_OTHER, $description );

		if ( ! $dispute_id ) {
			return array(
				'success' => false,
				'message' => $disputes->last_error() ?: __( 'Failed to open dispute. A dispute may already exist for this order.', 'wp-sell-services' ),
			);
		}

		do_action( 'wpss_order_disputed', $order_id, 'vendor', $description );

		return array(
			'success'    => true,
			'dispute_id' => (int) $dispute_id,
		);
	}

	/**
	 * The buyer declines the seller's cancellation request; work resumes.
	 *
	 * @since 1.9.3
	 *
	 * @param int $order_id Order ID.
	 * @param int $user_id  The buyer (or an admin) declining.
	 * @return array{success: bool, message?: string}
	 */
	public function decline_seller_cancellation( int $order_id, int $user_id ): array {
		$order = $this->get( $order_id );

		if ( ! $order || ServiceOrder::STATUS_CANCELLATION_REQUESTED !== $order->status || ! $order->is_cancellation_requested_by_vendor() ) {
			return array(
				'success' => false,
				'message' => __( 'This order has no seller cancellation request to decline.', 'wp-sell-services' ),
			);
		}

		// Back to where the order was (a revision request or a late order must not vanish), else in progress.
		$request = $order->get_cancellation_request() ?? array();
		$back_to = (string) ( $request['from_status'] ?? '' );
		if ( ! in_array( $back_to, self::seller_cancellation_statuses(), true ) ) {
			$back_to = ServiceOrder::STATUS_IN_PROGRESS;
		}

		// The generic "started working" mails would tell both sides a new start; the decline notice below says what happened.
		self::$declining_cancellation[ $order_id ] = true;
		try {
			$updated = $this->update_status( $order_id, $back_to, __( 'Buyer declined the seller cancellation request.', 'wp-sell-services' ), ServiceOrder::STATUS_CANCELLATION_REQUESTED );
		} finally {
			unset( self::$declining_cancellation[ $order_id ] );
		}

		if ( $updated ) {
			/**
			 * Fires after a buyer declines the seller's cancellation request and the order resumes.
			 *
			 * @since 1.9.4
			 *
			 * @param int $order_id Order ID.
			 */
			do_action( 'wpss_seller_cancellation_declined', $order_id );
		}

		return $updated
			? array( 'success' => true )
			: array(
				'success' => false,
				'message' => __( 'Failed to resume the order.', 'wp-sell-services' ),
			);
	}

	/**
	 * Extend deadline.
	 *
	 * @param int $order_id   Order ID.
	 * @param int $extra_days Extra days to add.
	 * @return bool
	 */
	public function extend_deadline( int $order_id, int $extra_days ): bool {
		$order = $this->get( $order_id );

		if ( ! $order || ! $order->delivery_deadline ) {
			return false;
		}

		$new_deadline = $order->delivery_deadline->modify( "+{$extra_days} days" );

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->update(
			$table,
			array(
				'delivery_deadline' => $new_deadline->format( 'Y-m-d H:i:s' ),
				'updated_at'        => current_time( 'mysql', true ),
			),
			array( 'id' => $order_id )
		);
	}

	/**
	 * Log status change.
	 *
	 * Tracks which status transitions have already been logged during this request
	 * to prevent duplicate system messages when both OrderService::update_status()
	 * and ServiceOrder::update() fire for the same order in the same request.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $old_status Old status.
	 * @param string $new_status New status.
	 * @param string $note       Optional note.
	 * @param int    $actor_id   Optional actor user ID. Falls back to current user when 0.
	 * @param bool   $is_forced  Optional. Whether this transition bypassed the natural state machine.
	 * @return void
	 */
	public function log_status_change( int $order_id, string $old_status, string $new_status, string $note = '', int $actor_id = 0, bool $is_forced = false ): void {
		// Deduplicate within the same request (static) AND across requests (transient).
		// Prevents duplicate system messages from race conditions (concurrent cron + AJAX).
		static $logged = array();
		$key           = $order_id . ':' . $old_status . ':' . $new_status;
		if ( isset( $logged[ $key ] ) ) {
			return;
		}
		$logged[ $key ] = true;

		// Cross-request deduplication via transient (30-second window).
		$transient_key = 'wpss_status_log_' . md5( $key );
		if ( get_transient( $transient_key ) ) {
			return;
		}
		set_transient( $transient_key, 1, 30 );

		if ( 0 === $actor_id ) {
			$actor_id = (int) get_current_user_id();
		}

		/**
		 * Fires once per order status change, after de-duplication, for the permanent record.
		 *
		 * @since 1.9.2
		 *
		 * @param int    $order_id   Order ID.
		 * @param string $old_status Previous status.
		 * @param string $new_status New status.
		 * @param string $note       Note recorded with the change.
		 * @param int    $actor_id   Who made the change.
		 * @param bool   $is_forced  Whether an admin forced it past the normal rules.
		 */
		do_action( 'wpss_order_status_recorded', $order_id, $old_status, $new_status, $note, $actor_id, $is_forced );

		// Create system message in conversation (user-facing history).
		$conversation_service = new ConversationService();
		$conversation         = $conversation_service->get_by_order( $order_id );

		if ( $conversation ) {
			$statuses  = ServiceOrder::get_statuses();
			$old_label = $statuses[ $old_status ] ?? $old_status;
			$new_label = $statuses[ $new_status ] ?? $new_status;

			$message = sprintf(
				/* translators: 1: old status, 2: new status */
				__( 'Order status changed from %1$s to %2$s', 'wp-sell-services' ),
				$old_label,
				$new_label
			);

			if ( $is_forced ) {
				$message .= ' ' . __( '(admin override)', 'wp-sell-services' );
			}

			if ( $note ) {
				$message .= ': ' . $note;
			}

			$conversation_service->add_system_message(
				$conversation->id,
				$message,
				array(
					'event'     => 'status_change',
					'actor_id'  => $actor_id,
					'old'       => $old_status,
					'new'       => $new_status,
					'is_forced' => $is_forced,
				)
			);
		}
	}
}
