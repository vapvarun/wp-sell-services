<?php
/**
 * Order Workflow Manager
 *
 * Handles automated order status transitions, cron jobs, and workflow rules.
 *
 * @package WPSellServices\Services
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Database\Repositories\OrderRepository;
use WPSellServices\Models\ServiceOrder;
use WPSellServices\Models\VendorProfile;

/**
 * Manages order workflow automation.
 *
 * @since 1.0.0
 */
class OrderWorkflowManager {

	/**
	 * Order service instance.
	 *
	 * @var OrderService
	 */
	private OrderService $order_service;

	/**
	 * Notification service instance.
	 *
	 * @var NotificationService
	 */
	private NotificationService $notification_service;

	/**
	 * Order meta key holding the amount an admin still has to send by hand.
	 *
	 * Written when a gateway that cannot move money (offline, test) is asked
	 * to refund; cleared by "Mark refund sent" on the admin order view.
	 *
	 * @since 1.7.1
	 */
	public const REFUND_PENDING_META = '_wpss_refund_pending';

	/**
	 * Order meta key holding a refund the gateway refused.
	 *
	 * Written by OrderService::refund() (and the cancel path) when the gateway
	 * could not move the money; the order keeps its status and the admin order
	 * view offers Retry. Cleared when a refund is recorded. Shape: amount,
	 * status, origin, dispute_id, resolution, error, attempts, first_at, last_at.
	 *
	 * @since 1.8.0
	 */
	public const REFUND_FAILED_META = '_wpss_refund_failed';

	/**
	 * Rows a cron sweep handles per run; the next tick takes the rest.
	 *
	 * @since 1.7.1
	 */
	public const SWEEP_BATCH = 200;

	/**
	 * Order meta: the delivery id the buyer was last reminded about before auto-complete.
	 *
	 * @var string
	 */
	public const AUTO_COMPLETE_REMINDED_META = '_wpss_auto_complete_reminded';

	/**
	 * Gateway outcome of the last refund attempted per order, this request.
	 *
	 * The bool from apply_refund_status() stays for compatibility, so the caller
	 * that moved the status reads the real gateway result from here.
	 *
	 * @since 1.7.1
	 * @var array<int, array<string, mixed>>
	 */
	private static array $refund_results = array();

	/**
	 * Gateway result of the refund attempted on an order during this request.
	 *
	 * @since 1.7.1
	 *
	 * @param int $order_id Order ID.
	 * @return array<string, mixed>|null Seam-3 result array, or null when no gateway call was attempted.
	 */
	public static function get_last_refund_result( int $order_id ): ?array {
		return self::$refund_results[ $order_id ] ?? null;
	}

	/**
	 * Record on the order that the gateway refused a refund.
	 *
	 * The one writer of REFUND_FAILED_META. Repeated failures of the same
	 * refund keep the first timestamp and count the attempts.
	 *
	 * @since 1.8.0
	 *
	 * @param int                  $order_id Order ID.
	 * @param float                $amount   Amount that did not go back.
	 * @param string               $error    Gateway message.
	 * @param array<string, mixed> $intent   What to replay on retry: status, origin, dispute_id, resolution.
	 * @return void
	 */
	public static function flag_refund_failed( int $order_id, float $amount, string $error, array $intent ): void {
		$provider = wpss_get_order_provider();
		$previous = $provider->get_item_meta( $order_id, self::REFUND_FAILED_META );
		$previous = is_array( $previous ) ? $previous : array();
		$now      = current_time( 'mysql', true );

		$provider->update_item_meta(
			$order_id,
			self::REFUND_FAILED_META,
			array(
				'amount'     => $amount,
				'status'     => (string) ( $intent['status'] ?? ServiceOrder::STATUS_REFUNDED ),
				'origin'     => (string) ( $intent['origin'] ?? 'admin' ),
				'dispute_id' => (int) ( $intent['dispute_id'] ?? 0 ),
				'resolution' => (string) ( $intent['resolution'] ?? '' ),
				'error'      => $error,
				'attempts'   => (int) ( $previous['attempts'] ?? 0 ) + 1,
				'first_at'   => (string) ( $previous['first_at'] ?? $now ),
				'last_at'    => $now,
			)
		);
	}

	/**
	 * The refund the gateway refused on this order, or null.
	 *
	 * @since 1.8.0
	 *
	 * @param int $order_id Order ID.
	 * @return array<string, mixed>|null
	 */
	public static function get_failed_refund( int $order_id ): ?array {
		$flag = wpss_get_order_provider()->get_item_meta( $order_id, self::REFUND_FAILED_META );

		return is_array( $flag ) && ! empty( $flag['amount'] ) ? $flag : null;
	}

	/**
	 * Clear the failed-refund flag once a refund is recorded.
	 *
	 * @since 1.8.0
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function clear_failed_refund( int $order_id ): void {
		if ( null !== self::get_failed_refund( $order_id ) ) {
			wpss_get_order_provider()->update_item_meta( $order_id, self::REFUND_FAILED_META, '' );
		}
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->order_service        = new OrderService();
		$this->notification_service = new NotificationService();
	}

	/**
	 * Initialize workflow hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		// Cron interval registration kept for third-party code that may still
		// reference these names via wp_schedule_event(). The plugin itself no
		// longer uses them — all our recurring work runs on Action Scheduler
		// (see Activator::schedule_cron_events() and Services\Scheduler).
		add_filter( 'cron_schedules', [ $this, 'add_cron_schedules' ] );

		// Cron handlers. Scheduling lives in Activator::schedule_cron_events()
		// (Action Scheduler recurring under the `wpss` group). AS fires these
		// hooks via do_action(), so the same callbacks handle them.
		add_action( 'wpss_check_late_orders', [ $this, 'check_late_orders' ] );
		add_action( 'wpss_auto_complete_orders', [ $this, 'auto_complete_orders' ] );
		add_action( 'wpss_send_deadline_reminders', [ $this, 'send_deadline_reminders' ] );
		add_action( 'wpss_send_requirements_reminders', [ $this, 'send_requirements_reminders' ] );
		add_action( 'wpss_check_requirements_timeout', [ $this, 'check_requirements_timeout' ] );
		add_action( 'wpss_recalculate_seller_levels', [ $this, 'recalculate_seller_levels' ] );
		add_action( 'wpss_process_cancellation_timeouts', [ $this, 'process_cancellation_timeouts' ] );
		add_action( 'wpss_process_offline_auto_cancel', [ $this, 'process_offline_auto_cancel' ] );
		add_action( 'wpss_cleanup_expired_requests', [ $this, 'cleanup_expired_requests' ] );
		add_action( 'wpss_update_vendor_stats', [ $this, 'update_vendor_stats' ] );
		add_action( 'wpss_repair_contracts', [ new MilestoneService(), 'repair_contracts' ] );

		// Status change hooks.
		add_action( 'wpss_order_status_changed', [ $this, 'handle_status_change' ], 10, 3 );
		add_action( 'wpss_order_status_completed', [ $this, 'handle_order_completed' ], 10, 2 );
		add_action( 'wpss_order_status_cancelled', [ $this, 'handle_order_cancelled' ], 10, 2 );
		add_action( 'wpss_order_status_refunded', [ $this, 'handle_order_refunded' ], 10, 2 );
		add_action( 'wpss_order_status_cancellation_requested', [ $this, 'handle_cancellation_requested' ], 10, 2 );

		// Log status changes to conversation system messages AND audit log.
		// This catches changes made via ServiceOrder::update() (REST API path)
		// that bypass OrderService::update_status(). The action signature is
		// ($order_id, $new_status, $old_status), but log_status_change() takes
		// ($order_id, $old_status, $new_status, ...) — a closure normalizes the
		// order so the static dedup key inside log_status_change() matches the
		// direct call site and we don't double-log.
		add_action(
			'wpss_order_status_changed',
			function ( int $order_id, string $new_status, string $old_status ): void {
				$this->order_service->log_status_change( $order_id, $old_status, $new_status );
			},
			5,
			3
		);

		// Payment hooks.
		add_action( 'wpss_order_paid', [ $this, 'handle_payment_complete' ], 10, 2 );

		// Set delivery deadline when requirements are submitted (real clock start).
		add_action( 'wpss_requirements_submitted', [ $this->order_service, 'set_deadline_on_requirements' ], 10, 3 );
	}

	/**
	 * Add custom cron schedules.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public function add_cron_schedules( array $schedules ): array {
		$schedules['wpss_hourly'] = [
			'interval' => HOUR_IN_SECONDS,
			'display'  => 'Every Hour (WPSS)',
		];

		$schedules['wpss_twice_daily'] = [
			'interval' => 12 * HOUR_IN_SECONDS,
			'display'  => 'Twice Daily (WPSS)',
		];

		$schedules['wpss_weekly'] = [
			'interval' => WEEK_IN_SECONDS,
			'display'  => 'Once Weekly (WPSS)',
		];

		$schedules['weekly'] = [
			'interval' => WEEK_IN_SECONDS,
			'display'  => 'Weekly',
		];

		$schedules['biweekly'] = [
			'interval' => 14 * DAY_IN_SECONDS,
			'display'  => 'Every 14 Days (Bi-weekly)',
		];

		$schedules['monthly'] = [
			'interval' => 30 * DAY_IN_SECONDS,
			'display'  => 'Monthly',
		];

		return $schedules;
	}

	/**
	 * Deprecated: scheduling moved to Activator::schedule_cron_events().
	 *
	 * Kept as a no-op so external code calling this method doesn't fatal.
	 * The plugin's own init path no longer invokes it.
	 *
	 * @deprecated 1.1.0 Use Activator::schedule_cron_events() instead.
	 * @return void
	 */
	public function schedule_cron_events(): void {
		// No-op. Action Scheduler now owns all recurring scheduling.
	}

	/**
	 * Check for late orders and update their status.
	 *
	 * @return void
	 */
	public function check_late_orders(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// Find orders past deadline that are still in progress. A phased project carries no money: its paid phase is late, not both.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$late_orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, vendor_id, customer_id, status FROM {$table}
				WHERE status IN (%s, %s)
				AND delivery_deadline < %s
				AND NOT ( COALESCE( platform, '' ) = 'request' AND total <= 0 )
				ORDER BY delivery_deadline ASC
				LIMIT %d",
				ServiceOrder::STATUS_IN_PROGRESS,
				// A revision has its own deadline (DeliveryService::request_revision()).
				ServiceOrder::STATUS_REVISION_REQUESTED,
				current_time( 'mysql', true ),
				self::SWEEP_BATCH
			)
		);

		foreach ( $late_orders as $order ) {
			// Each sweep passes the status it selected: by the time a row is
			// reached it may have been delivered, disputed or cancelled, and
			// acting on the stale read would move the wrong order.
			if ( ! $this->order_service->update_status(
				(int) $order->id,
				ServiceOrder::STATUS_LATE,
				__( 'Order marked as late - deadline exceeded', 'wp-sell-services' ),
				(string) $order->status
			) ) {
				continue;
			}
			// update_status() fires wpss_order_status_changed; NotificationService writes the overdue rows.
		}
	}

	/**
	 * Auto-complete orders after configured days.
	 *
	 * @return void
	 */
	public function auto_complete_orders(): void {
		$auto_complete_days = (int) wpss_get_option( 'orders', 'auto_complete_days' );

		if ( $auto_complete_days <= 0 ) {
			return;
		}

		global $wpdb;
		$table            = $wpdb->prefix . 'wpss_orders';
		$deliveries_table = $wpdb->prefix . 'wpss_deliveries';
		$started_at       = wpss_review_started_at_sql( "( SELECT MAX( d.created_at ) FROM {$deliveries_table} d WHERE d.order_id = o.id )" );

		// Orders awaiting approval whose LATEST delivery is older than X days.
		// Any old pending row used to qualify, so an order re-delivered after a
		// revision completed on the next run (Basecamp 10336731604).
		// A phase of a disputed project waits for the ruling.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$orders_to_complete = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.id, o.customer_id, o.vendor_id, o.status, o.platform
				FROM {$table} o
				WHERE o.status IN (%s, %s)
				AND NOT ( COALESCE( o.platform, '' ) = 'request' AND o.total <= 0 )
				AND NOT ( COALESCE( o.platform, '' ) = %s AND EXISTS ( SELECT 1 FROM {$table} p WHERE p.id = o.platform_order_id AND p.status = %s ) )
				AND {$started_at} < DATE_SUB(%s, INTERVAL %d DAY)
				ORDER BY o.id ASC
				LIMIT %d",
				ServiceOrder::STATUS_PENDING_APPROVAL,
				ServiceOrder::STATUS_DELIVERED,
				MilestoneService::ORDER_TYPE,
				ServiceOrder::STATUS_DISPUTED,
				current_time( 'mysql', true ),
				$auto_complete_days,
				self::SWEEP_BATCH
			)
		);

		foreach ( $orders_to_complete as $order ) {
			// Read again: a dispute opened, or opened and closed, while this batch ran gives the buyer more time.
			$completes_at = wpss_get_auto_complete_at( $order );
			if ( null === $completes_at || $completes_at > current_time( 'mysql', true ) ) {
				continue;
			}

			// A phase is approved the way its buyer would: that credits it, opens the next phase and closes the project.
			if ( MilestoneService::ORDER_TYPE === $order->platform ) {
				if ( ( new MilestoneService() )->approve( (int) $order->id, (int) $order->customer_id )['success'] ) {
					$this->notification_service->create(
						(int) $order->customer_id,
						'order_auto_completed',
						__( 'Phase approved automatically', 'wp-sell-services' ),
						sprintf(
							/* translators: %d: number of days */
							_n( 'A phase of your project was approved automatically after %d day without an answer.', 'A phase of your project was approved automatically after %d days without an answer.', $auto_complete_days, 'wp-sell-services' ),
							$auto_complete_days
						),
						[ 'order_id' => $order->id ]
					);
				}
				continue;
			}

			// A buyer who disputed or asked for a revision since the select
			// must not be completed and paid out from under them.
			if ( ! $this->order_service->update_status(
				(int) $order->id,
				ServiceOrder::STATUS_COMPLETED,
				sprintf(
					/* translators: %d: number of days */
					__( 'Order auto-completed after %d days without response', 'wp-sell-services' ),
					$auto_complete_days
				),
				(string) $order->status
			) ) {
				continue;
			}

			// Notify customer.
			$this->notification_service->create(
				(int) $order->customer_id,
				'order_auto_completed',
				__( 'Order auto-completed', 'wp-sell-services' ),
				sprintf(
					/* translators: %d: number of days */
					__( 'Your order has been automatically completed after %d days. You can still leave a review.', 'wp-sell-services' ),
					$auto_complete_days
				),
				[ 'order_id' => $order->id ]
			);
		}

		$this->send_auto_complete_reminders();
	}

	/**
	 * Remind the buyer the day before a delivered order completes on its own (Basecamp 10550887837).
	 *
	 * Runs with the auto-complete sweep (every 12 hours), so every order whose auto-complete time
	 * falls in the next 24 hours is caught once. Sent once per delivery: the latest delivery id is
	 * kept in the order's meta, so a revision delivery re-arms it. Nothing when auto-complete is off.
	 *
	 * @since 1.9.4
	 *
	 * @return void
	 */
	public function send_auto_complete_reminders(): void {
		$days = (int) wpss_get_option( 'orders', 'auto_complete_days' );

		if ( $days <= 0 ) {
			return;
		}

		global $wpdb;
		$orders     = $wpdb->prefix . 'wpss_orders';
		$deliveries = $wpdb->prefix . 'wpss_deliveries';
		$now        = current_time( 'mysql', true );
		// What was delivered (a delivery row, or a phase's own delivery time) and when.
		// A review time that started later than the delivery is reminded again.
		$delivered_at = wpss_review_started_at_sql( 'd.created_at' );
		$delivery_key = "CASE WHEN {$delivered_at} = d.created_at THEN CAST( d.id AS CHAR ) ELSE CAST( {$delivered_at} AS CHAR ) END";

		// Orders already reminded for their latest delivery are left out here, not after the LIMIT, so
		// a busy day cannot fill the batch with them. The meta table exists once anything was written.
		$not_reminded = '1.0' === get_option( 'wpss_order_meta_table_version' )
			? $wpdb->prepare( "AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}wpss_order_meta m WHERE m.order_id = o.id AND m.meta_key = %s AND m.meta_value = {$delivery_key} )", self::AUTO_COMPLETE_REMINDED_META )
			: '';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $not_reminded is prepared above; the delivery expressions are fixed SQL.
		$due = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.id, o.order_number, o.customer_id, o.status, o.platform, {$delivery_key} AS delivery_key
				FROM {$orders} o
				LEFT JOIN {$deliveries} d ON d.id = ( SELECT d2.id FROM {$deliveries} d2 WHERE d2.order_id = o.id ORDER BY d2.created_at DESC, d2.id DESC LIMIT 1 )
				WHERE o.status IN (%s, %s)
				AND {$delivered_at} > DATE_SUB(%s, INTERVAL %d DAY)
				AND {$delivered_at} <= DATE_SUB(DATE_ADD(%s, INTERVAL 1 DAY), INTERVAL %d DAY)
				{$not_reminded}
				ORDER BY o.id ASC
				LIMIT %d",
				ServiceOrder::STATUS_PENDING_APPROVAL,
				ServiceOrder::STATUS_DELIVERED,
				$now,
				$days,
				$now,
				$days,
				self::SWEEP_BATCH
			)
		);
		// phpcs:enable

		foreach ( $due as $order ) {
			$completes_at = wpss_get_auto_complete_at( $order );

			if ( ! $completes_at ) {
				continue;
			}

			$when  = wpss_datetime_label( $completes_at, '', (int) $order->customer_id );
			$title = __( 'Your order completes within 24 hours', 'wp-sell-services' );
			$text  = sprintf(
				/* translators: 1: order number, 2: date and time */
				__( 'Order #%1$s completes automatically on %2$s. Accept the delivery or ask for a revision before then.', 'wp-sell-services' ),
				$order->order_number,
				$when
			);

			// The buyer knows a phase by its name, not by its own order number.
			if ( MilestoneService::ORDER_TYPE === $order->platform ) {
				$phase   = wpss_get_order( (int) $order->id );
				$project = $phase ? wpss_get_order( (int) $phase->platform_order_id ) : null;
				$title   = __( 'A project phase is approved within 24 hours', 'wp-sell-services' );
				$text    = sprintf(
					/* translators: 1: phase name, 2: project name, 3: date and time */
					__( 'The phase "%1$s" of "%2$s" is approved automatically on %3$s. Approve it or use Request changes before then.', 'wp-sell-services' ),
					(string) ( $phase->meta['title'] ?? $order->order_number ),
					$project ? wpss_get_order_title( $project ) : '',
					$when
				);
			}

			$sent = $this->notification_service->create(
				(int) $order->customer_id,
				'auto_complete_reminder',
				$title,
				$text,
				[ 'order_id' => (int) $order->id ]
			);

			if ( $sent ) {
				wpss_get_order_provider()->update_item_meta( (int) $order->id, self::AUTO_COMPLETE_REMINDED_META, (string) $order->delivery_key );
			}
		}
	}

	/**
	 * Send deadline reminders to vendors.
	 *
	 * @return void
	 */
	public function send_deadline_reminders(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// Find orders due within 24 hours.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$upcoming_orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, vendor_id, delivery_deadline FROM {$table}
				WHERE status = %s
				AND delivery_deadline BETWEEN %s AND DATE_ADD(%s, INTERVAL 24 HOUR)
				AND NOT ( COALESCE( platform, '' ) = 'request' AND total <= 0 )",
				ServiceOrder::STATUS_IN_PROGRESS,
				current_time( 'mysql', true ),
				current_time( 'mysql', true )
			)
		);

		foreach ( $upcoming_orders as $order ) {
			$deadline   = new \DateTime( $order->delivery_deadline );
			$hours_left = max( 0, ( $deadline->getTimestamp() - time() ) / 3600 );

			$this->notification_service->create(
				(int) $order->vendor_id,
				'deadline_reminder',
				__( 'Deadline approaching', 'wp-sell-services' ),
				sprintf(
					/* translators: %d: hours remaining */
					__( 'Your order deadline is in %d hours. Please ensure timely delivery.', 'wp-sell-services' ),
					(int) $hours_left
				),
				[ 'order_id' => $order->id ]
			);
		}
	}

	/**
	 * Send reminders to buyers who haven't submitted requirements.
	 *
	 * Sends reminders at day 1, 3, and 5 after purchase.
	 *
	 * @return void
	 */
	public function send_requirements_reminders(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// Orders waiting on requirements, counted from payment: an offline
		// order paid days after it was placed must not get its day-5 reminder
		// the hour it is paid (Basecamp 10336731914).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$pending_orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, customer_id, vendor_id, platform, COALESCE( paid_at, created_at ) AS created_at FROM {$table}
				WHERE status = %s
				AND COALESCE( paid_at, created_at ) < DATE_SUB(%s, INTERVAL 1 DAY)",
				ServiceOrder::STATUS_PENDING_REQUIREMENTS,
				current_time( 'mysql', true )
			)
		);

		foreach ( $pending_orders as $order ) {
			$days_since_order = (int) floor( ( time() - strtotime( $order->created_at ) ) / DAY_IN_SECONDS ); // not-money: a time count
			$reminder_key     = 'wpss_requirements_reminder_' . $order->id;
			$reminders_sent   = (int) get_option( $reminder_key, 0 );

			// Determine which reminder to send based on days elapsed.
			$should_send = false;
			$message     = '';
			$subject     = '';

			if ( $days_since_order >= 1 && $reminders_sent < 1 ) {
				$should_send = true;
				$subject     = __( 'Submit your requirements', 'wp-sell-services' );
				$message     = __( 'Your vendor is waiting for your project requirements. Please submit them so work can begin.', 'wp-sell-services' );
			} elseif ( $days_since_order >= 3 && $reminders_sent < 2 ) {
				$should_send = true;
				$subject     = __( 'Reminder: Requirements needed', 'wp-sell-services' );
				$message     = __( 'Your vendor is still waiting for requirements. Please submit them to avoid delays.', 'wp-sell-services' );
			} elseif ( $days_since_order >= 5 && $reminders_sent < 3 ) {
				$should_send = true;
				$subject     = __( 'Final reminder: Action required', 'wp-sell-services' );
				$message     = __( 'This is your final reminder. Please submit your requirements or contact the vendor if you need assistance.', 'wp-sell-services' );
			}

			if ( $should_send && 'request' === ( $order->platform ?? '' ) ) {
				$subject = __( 'Confirm your brief', 'wp-sell-services' );
				$message = __( 'Your request is the brief for this order. Please check it and confirm it, so the vendor can start working.', 'wp-sell-services' );
			}

			if ( $should_send ) {
				$reminder_num = $reminders_sent + 1;

				// Send notification to buyer.
				$this->notification_service->create(
					(int) $order->customer_id,
					'requirements_reminder',
					$subject,
					$message,
					[ 'order_id' => $order->id ]
				);

				// Trigger email via EmailService.
				do_action( 'wpss_send_requirements_reminder_email', (int) $order->id, $reminder_num, $message );

				// Update reminder count.
				update_option( $reminder_key, $reminders_sent + 1, false );

				// Also notify vendor on first reminder.
				if ( 0 === $reminders_sent ) {
					$this->notification_service->create(
						(int) $order->vendor_id,
						'requirements_pending',
						'request' === ( $order->platform ?? '' ) ? __( 'Brief not confirmed yet', 'wp-sell-services' ) : __( 'Buyer requirements pending', 'wp-sell-services' ),
						'request' === ( $order->platform ?? '' ) ? __( 'The buyer has not confirmed the brief yet. We have sent them a reminder.', 'wp-sell-services' ) : __( 'The buyer has not yet submitted requirements. We have sent them a reminder.', 'wp-sell-services' ),
						[ 'order_id' => $order->id ]
					);
				}
			}
		}
	}

	/**
	 * Auto-start orders when requirements timeout is reached.
	 *
	 * If enabled, orders stuck in pending_requirements beyond the configured
	 * timeout will be automatically transitioned to in_progress.
	 *
	 * @return void
	 */
	public function check_requirements_timeout(): void {
		$timeout_days = (int) wpss_get_option( 'orders', 'requirements_timeout_days' );

		if ( $timeout_days <= 0 ) {
			return;
		}

		$auto_start = (bool) wpss_get_option( 'orders', 'auto_start_on_timeout' );

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// Orders past the timeout, counted from payment - not creation, which
		// auto-started a late-paid offline order the hour it was marked paid,
		// before the buyer could send requirements (Basecamp 10336731914).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$timed_out_orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, customer_id, vendor_id FROM {$table}
				WHERE status = %s
				AND COALESCE( paid_at, created_at ) < DATE_SUB(%s, INTERVAL %d DAY)",
				ServiceOrder::STATUS_PENDING_REQUIREMENTS,
				current_time( 'mysql', true ),
				$timeout_days
			)
		);

		foreach ( $timed_out_orders as $order ) {
			$order_id = (int) $order->id;

			if ( $auto_start ) {
				// Auto-start the order without requirements.
				if ( ! $this->order_service->update_status(
					$order_id,
					ServiceOrder::STATUS_IN_PROGRESS,
					sprintf(
						/* translators: %d: number of days */
						__( 'Order auto-started after %d days without requirements submission', 'wp-sell-services' ),
						$timeout_days
					),
					ServiceOrder::STATUS_PENDING_REQUIREMENTS
				) ) {
					continue;
				}

				$this->notification_service->create(
					(int) $order->vendor_id,
					'requirements_timeout',
					__( 'Order auto-started', 'wp-sell-services' ),
					sprintf(
						/* translators: %d: number of days */
						__( 'The buyer did not submit requirements within %d days. The order has been auto-started. You may contact the buyer for details.', 'wp-sell-services' ),
						$timeout_days
					),
					[ 'order_id' => $order_id ]
				);

				$this->notification_service->create(
					(int) $order->customer_id,
					'requirements_timeout',
					__( 'Order started without requirements', 'wp-sell-services' ),
					sprintf(
						/* translators: %d: number of days */
						__( 'You did not submit requirements within %d days. The order has been started. Please contact the vendor with your project details.', 'wp-sell-services' ),
						$timeout_days
					),
					[ 'order_id' => $order_id ]
				);
			} else {
				// Cancel the order instead.
				// The buyer may have sent requirements since the select; cancelling
				// (and refunding) a started order would be wrong.
				if ( ! $this->order_service->update_status(
					$order_id,
					ServiceOrder::STATUS_CANCELLED,
					sprintf(
						/* translators: %d: number of days */
						__( 'Order cancelled - requirements not submitted within %d days', 'wp-sell-services' ),
						$timeout_days
					),
					ServiceOrder::STATUS_PENDING_REQUIREMENTS
				) ) {
					continue;
				}

				$this->notification_service->create(
					(int) $order->customer_id,
					'requirements_timeout_cancelled',
					__( 'Order cancelled', 'wp-sell-services' ),
					sprintf(
						/* translators: %d: number of days */
						__( 'Your order was cancelled because requirements were not submitted within %d days.', 'wp-sell-services' ),
						$timeout_days
					),
					[ 'order_id' => $order_id ]
				);

				$this->notification_service->create(
					(int) $order->vendor_id,
					'requirements_timeout_cancelled',
					__( 'Order cancelled', 'wp-sell-services' ),
					sprintf(
						/* translators: %d: number of days */
						__( 'An order was cancelled because the buyer did not submit requirements within %d days.', 'wp-sell-services' ),
						$timeout_days
					),
					[ 'order_id' => $order_id ]
				);
			}

			/**
			 * Fires when a requirements timeout action is taken.
			 *
			 * @param int  $order_id   Order ID.
			 * @param bool $auto_start Whether the order was auto-started (true) or cancelled (false).
			 */
			do_action( 'wpss_requirements_timeout', $order_id, $auto_start );
		}
	}

	/**
	 * Recalculate seller levels for all vendors.
	 *
	 * Runs weekly to check if vendors qualify for level promotions.
	 *
	 * @return void
	 */
	public function recalculate_seller_levels(): void {
		( new SellerLevelService() )->recalculate_all_levels();
	}

	/**
	 * Handle status change notifications.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @return void
	 */
	public function handle_status_change( int $order_id, string $new_status, string $old_status ): void {
		// Note: In-app notifications are handled by Plugin.php's define_notification_hooks()
		// via NotificationService::notify_order_status(). This method only handles
		// non-notification side effects.
		//
		// Admin dispute email is handled by EmailService::send_dispute_opened() which sends
		// branded emails to buyer, vendor, AND admin. No duplicate plain email needed here.

		/**
		 * Fires after status change processing.
		 *
		 * @param int    $order_id   Order ID.
		 * @param string $new_status New status.
		 * @param string $old_status Old status.
		 */
		do_action( 'wpss_after_status_change_notification', $order_id, $new_status, $old_status );
	}

	/**
	 * Handle order completion.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $old_status Old status.
	 * @return void
	 */
	public function handle_order_completed( int $order_id, string $old_status ): void {
		// A dispute closed without a ruling hands a completed order back to
		// completed. Its commission was recorded and wpss_order_completed fired
		// the first time; running them again would credit the vendor twice.
		if ( DisputeWorkflowManager::is_restoring_order( $order_id ) ) {
			return;
		}

		$order = $this->order_service->get( $order_id );

		if ( ! $order ) {
			return;
		}

		// Calculate and record commission.
		$commission_service = new CommissionService();
		$commission_service->record( $order_id );

		// Update vendor stats (basic counts only - earnings handled by CommissionService).
		$this->update_single_vendor_stats( $order->vendor_id );

		// Note: Notifications handled by Plugin.php → NotificationService::notify_order_status().

		/**
		 * Fires when order is completed.
		 *
		 * @param int          $order_id Order ID.
		 * @param ServiceOrder $order    Order object.
		 */
		do_action( 'wpss_order_completed', $order_id, $order );
	}

	/**
	 * Handle order cancellation.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $old_status Old status.
	 * @return void
	 */
	public function handle_order_cancelled( int $order_id, string $old_status ): void {
		$order = $this->order_service->get( $order_id );

		if ( ! $order ) {
			return;
		}

		// The cancellation audit row listens on wpss_order_status_cancelled itself (AuditLogService).

		// Reverse earnings if commission was already recorded for this order.
		if ( null !== $order->vendor_earnings && '' !== $order->vendor_earnings ) {
			$reversed = $this->reverse_order_earnings( $order_id, $order );
			if ( ! $reversed ) {
				wpss_log(
					sprintf(
						'Order %d cancelled but earnings reversal failed — vendor profile and wallet may be out of sync. Manual adjustment required.',
						$order_id
					),
					'error'
				);
				/**
				 * Fires when a cancelled order's earnings could not be reversed.
				 *
				 * @since 1.9.2
				 *
				 * @param int   $order_id  Order ID.
				 * @param int   $vendor_id Vendor who still holds the earnings.
				 * @param float $amount    Earnings that were not reversed.
				 */
				do_action( 'wpss_order_earnings_reversal_failed', $order_id, (int) $order->vendor_id, (float) $order->vendor_earnings );
			}
		}

		// Auto-refund the buyer's original payment via the payment gateway. The
		// cancellation stands either way; a refusal is flagged on the order so
		// the admin sees Retry instead of an order that looks settled.
		$refund = $this->attempt_payment_refund( $order );

		if ( is_array( $refund ) && empty( $refund['success'] ) && empty( $refund['manual'] ) && empty( $refund['rail_owned'] ) ) {
			self::flag_refund_failed(
				$order_id,
				max( 0.0, (float) $order->total - wpss_get_order_refunded_amount( $order ) ),
				(string) ( $refund['message'] ?? '' ),
				array(
					'status' => ServiceOrder::STATUS_REFUNDED,
					'origin' => 'cancel',
				)
			);
		}

		// The buyer's money is back, so a dispute on this order has nothing left to decide. A refund
		// the gateway refused leaves it open: the retry closes it through refund().
		if ( is_array( $refund ) && ( ! empty( $refund['success'] ) || ! empty( $refund['manual'] ) ) ) {
			( new DisputeService() )->close_for_refund( $order_id, 'cancel' );
		}

		// Cancelling a paid order gives the buyer their money back, so its paid
		// extensions and tips go back too, as on a full refund (Basecamp
		// 10336467671). A cancel that started at the rail is left to the review
		// list, as refunds from the rail are.
		if ( 'paid' === (string) $order->payment_status && ! OrderService::is_settled_at_rail( $order_id ) ) {
			$this->order_service->refund_paid_children( $order_id );
		}

		// Note: Notifications handled by Plugin.php → NotificationService::notify_order_status().

		/**
		 * Fires when order is cancelled.
		 *
		 * @param int          $order_id Order ID.
		 * @param ServiceOrder $order    Order object.
		 */
		do_action( 'wpss_order_cancelled', $order_id, $order );
	}

	/**
	 * Handle order refund status.
	 *
	 * Fired on `wpss_order_status_refunded` (admin Process Refund button,
	 * status dropdown, dispute resolved in buyer's favor). Attempts to refund
	 * the buyer's original payment through the gateway — same auto-refund used
	 * by the cancellation path. attempt_payment_refund() is idempotent: it
	 * skips orders whose payment is already refunded or was never captured.
	 *
	 * @since 1.2.0
	 * @param int    $order_id   Order ID.
	 * @param string $old_status Old status.
	 * @return void
	 */
	public function handle_order_refunded( int $order_id, string $old_status ): void {
		$order = $this->order_service->get( $order_id );

		if ( ! $order ) {
			return;
		}

		$this->settle_refund( $order_id, $order );

		// Note: Notifications handled by Plugin.php → NotificationService::notify_order_status().

		/**
		 * Fires when an order is refunded.
		 *
		 * @since 1.2.0
		 * @param int          $order_id Order ID.
		 * @param ServiceOrder $order    Order object.
		 */
		do_action( 'wpss_order_refunded', $order_id, $order );
	}

	/**
	 * Handle a partially refunded order.
	 *
	 * Same settlement as a full refund — the amount on the order decides how
	 * much comes back. Until 1.2.3 this status had NO handler at all, so a
	 * dispute resolved as a partial refund told the buyer they were partially
	 * refunded and then did nothing: no gateway refund, no vendor reversal.
	 *
	 * @since 1.2.3
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $old_status Previous status.
	 * @return void
	 */
	public function handle_order_partially_refunded( int $order_id, string $old_status ): void {
		$order = $this->order_service->get( $order_id );

		if ( ! $order ) {
			return;
		}

		$this->settle_refund( $order_id, $order );

		/**
		 * Fires when an order is partially refunded.
		 *
		 * @since 1.2.3
		 * @param int          $order_id Order ID.
		 * @param ServiceOrder $order    Order object.
		 */
		do_action( 'wpss_order_partially_refunded', $order_id, $order );
	}

	/**
	 * Record a refund that already happened at the payment rail.
	 *
	 * THE one listener for `wpss_gateway_refund_received`. A gateway or a shop platform reports a
	 * refund it made and this decides which gig it belongs to; no rail touches orders itself.
	 *
	 * What a rail reports is described by its context:
	 * - `order_id`: the gig the refund was for, when the rail knows.
	 * - `full_charge`: the rail says the whole charge, made up of these gigs only, was refunded.
	 * - `order_ids`: the gigs the refund could be for, when the rail knows only that much (a shop
	 *   order with other lines, or an amount-only refund). It waits for an admin like an unnamed one.
	 * - `cumulative`: `$amount` is the running total refunded for that gig (or, with no `order_id`,
	 *   for the whole transaction) rather than this event's amount. What this event adds is the
	 *   difference from what we already recorded.
	 *
	 * Which gig it lands on:
	 * - A named gig, or the only gig on the transaction: that gig.
	 * - Several gigs on the transaction and no name: we cannot know which one was meant, and
	 *   splitting by price would reverse the wrong vendor's earnings. The refund is parked in
	 *   PendingRefundService until an admin assigns it.
	 *
	 * Idempotent: a total already recorded adds nothing, a refund id seen before is skipped, and a
	 * refund this plugin is sending at the moment is ours, not the rail's.
	 *
	 * @since 1.7.1
	 * @since 1.9.0 No split by price; unnamed refunds on a multi-gig payment wait for an admin.
	 *
	 * @param string               $gateway        Rail slug (for example 'stripe' or 'woocommerce').
	 * @param string               $transaction_id The transaction / intent / capture / payment id the orders were paid with.
	 * @param float                $amount         Amount refunded, in major units of the order currency.
	 * @param array<string, mixed> $context        Optional: order_id (int), order_ids (int[]), full_charge (bool), cumulative (bool), refund_id (string),
	 *                                             charge_id (string), currency (string).
	 * @return void
	 */
	public function handle_gateway_refund( string $gateway, string $transaction_id, float $amount, array $context = array() ): void {
		$orders    = array();
		$named     = ! empty( $context['order_id'] ) ? ServiceOrder::find( (int) $context['order_id'] ) : null;
		$ambiguous = ! $named && ! empty( $context['order_ids'] );

		if ( $named ) {
			$orders[ (int) $named->id ] = $named;
		} elseif ( $ambiguous ) {
			foreach ( (array) $context['order_ids'] as $oid ) {
				$found = ServiceOrder::find( (int) $oid );

				if ( $found ) {
					$orders[ (int) $found->id ] = $found;
				}
			}
		} else {
			$rows = ( new OrderRepository() )->get_by_transaction_ids( array( $transaction_id, (string) ( $context['charge_id'] ?? '' ) ) );

			foreach ( $rows as $row ) {
				$orders[ (int) $row->id ] = ServiceOrder::from_db( $row );
			}
		}

		// A shop plugin's order is reported by that shop. Our own gateway seeing the same charge
		// (WooCommerce Stripe and ours on one Stripe account) would record the refund twice.
		if ( isset( wpss()->get_payment_gateways()[ $gateway ] ) ) {
			foreach ( $orders as $oid => $candidate ) {
				if ( '' !== wpss_order_money_rail( $candidate ) ) {
					unset( $orders[ $oid ] );
					wpss_log( sprintf( 'Order %d: "%s" refund %s skipped; the shop that took the payment reports its refunds.', $oid, $gateway, $transaction_id ), 'info' );
				}
			}
		}

		if ( empty( $orders ) || $amount <= 0 ) {
			wpss_log( sprintf( 'Gateway refund from "%s" for %s (%s) did not match a service order; nothing applied.', $gateway, $transaction_id, (string) $amount ), 'warning' );
			return;
		}

		ksort( $orders );

		$first     = reset( $orders );
		$currency  = (string) ( $context['currency'] ?? $first->currency ?? '' );
		$decimals  = wpss_get_currency_decimals( $currency );
		$refund_id = (string) ( $context['refund_id'] ?? '' );

		// A refund this plugin is sending right now comes back as the rail's own event, but so could a
		// different refund on a sibling gig. Neither is dropped: the event is run again once the lock
		// has gone, when what we recorded makes our own echo add nothing and anything else still counts.
		$deferred = (int) ( $context['deferred'] ?? 0 );

		// Hold every gig's refund lock while this event is measured and written, so two events for one
		// charge on two workers cannot both read the same "already recorded" (Basecamp 10551462962).
		$held = array();

		foreach ( array_keys( $orders ) as $oid ) {
			if ( OrderService::acquire_refund_lock( (int) $oid ) ) {
				$held[] = (int) $oid;
				continue;
			}

			array_map( array( OrderService::class, 'release_refund_lock' ), $held );
			$held = array();

			if ( $deferred < 3 ) {
				Scheduler::schedule_single(
					'wpss_gateway_refund_received',
					time() + MINUTE_IN_SECONDS + 15,
					array( $gateway, $transaction_id, $amount, array_merge( $context, array( 'deferred' => $deferred + 1 ) ) )
				);
				wpss_log( sprintf( 'Order %d: a refund is being sent from here; "%s" refund %s will be checked again shortly.', $oid, $gateway, $refund_id ), 'info' );
				return;
			}

			break; // The lock never cleared: go on, what is already recorded still prevents a double.
		}

		try {
			$this->record_gateway_refund( $gateway, $transaction_id, $amount, $context, $orders, $named, $ambiguous, $currency, $decimals, $refund_id );
		} finally {
			array_map( array( OrderService::class, 'release_refund_lock' ), $held );
		}
	}

	/**
	 * Record one rail-reported refund on the orders it covers, under their refund locks.
	 *
	 * @param string                   $gateway        Rail slug.
	 * @param string                   $transaction_id Transaction the orders were paid with.
	 * @param float                    $amount         Amount refunded (see handle_gateway_refund()).
	 * @param array<string, mixed>     $context        Context (see handle_gateway_refund()).
	 * @param array<int, ServiceOrder> $orders         Orders the refund covers, by id.
	 * @param ServiceOrder|null        $named          The gig the rail named, if any.
	 * @param bool                     $ambiguous      The rail listed candidate gigs but named none.
	 * @param string                   $currency       Currency code.
	 * @param int                      $decimals       Currency decimals.
	 * @param string                   $refund_id      Rail refund id, '' when unknown.
	 * @return void
	 */
	private function record_gateway_refund( string $gateway, string $transaction_id, float $amount, array $context, array $orders, ?ServiceOrder $named, bool $ambiguous, string $currency, int $decimals, string $refund_id ): void {
		$first = reset( $orders );

		// A refund this site already recorded (one it sent, or an event the rail repeats) adds nothing,
		// whichever gig of the charge it was recorded on. A rail that reports each refund on its own,
		// not as a running total, has no other way to tell its echo of our refund from new money.
		if ( '' !== $refund_id ) {
			foreach ( array_keys( $orders ) as $oid ) {
				if ( in_array( $refund_id, (array) wpss_get_order_provider()->get_item_meta( (int) $oid, '_wpss_gateway_refund_ids' ), true ) ) {
					wpss_log( sprintf( '"%s" refund %s is already recorded on order %d; nothing to add.', $gateway, $refund_id, (int) $oid ), 'info' );
					return;
				}
			}
		}

		// What this event adds. A running total is measured against what is already recorded on the
		// orders it covers, plus anything already parked for them.
		$recorded = array_sum( array_map( static fn( ServiceOrder $o ): float => wpss_get_order_refunded_amount( $o ), $orders ) );
		$parked   = $named ? 0.0 : PendingRefundService::outstanding( array_keys( $orders ) );
		// Added and subtracted in minor units, so the running total is exact.
		$amount_m = wpss_amount_to_minor_units( $amount, $currency );
		$delta    = wpss_amount_from_minor_units( ! empty( $context['cumulative'] ) ? $amount_m - wpss_amount_to_minor_units( $recorded, $currency ) - wpss_amount_to_minor_units( $parked, $currency ) : $amount_m, $currency );

		if ( $delta <= 0 ) {
			wpss_log( sprintf( '"%s" refund %s on %s is already recorded (%s of it); nothing to add.', $gateway, $refund_id, $transaction_id, (string) $recorded ), 'info' );
			return;
		}

		if ( count( $orders ) > 1 || $ambiguous ) {
			// Everything left on the charge came back: each gig is refunded in full, no choice to make.
			// Only when the charge is known to hold gigs and nothing else: a transaction we paid
			// ourselves, or a rail that says so (`full_charge`). An amount that merely matches could be
			// a refund of something else on the order.
			$room = array_sum( array_map( static fn( ServiceOrder $o ): float => max( 0.0, (float) $o->total - wpss_get_order_refunded_amount( $o ) ), $orders ) );

			if ( ! empty( $context['full_charge'] ) || ( ! $ambiguous && wpss_amounts_match( $delta, $room, $currency ) ) ) {
				$this->refund_all_on_charge( $orders, $gateway, $refund_id );
				return;
			}

			PendingRefundService::record(
				array_keys( $orders ),
				$gateway,
				$transaction_id,
				$delta,
				$currency,
				md5( $gateway . '|' . $transaction_id . '|' . ( '' !== $refund_id ? $refund_id : (string) $amount ) )
			);
			return;
		}

		$oid   = (int) array_key_first( $orders );
		$order = $first;
		$seen  = '' !== $refund_id ? (array) wpss_get_order_provider()->get_item_meta( $oid, '_wpss_gateway_refund_ids' ) : array();
		$total = (float) $order->total;
		$new   = wpss_amount_from_minor_units( wpss_amount_to_minor_units( $recorded, $currency ) + wpss_amount_to_minor_units( $delta, $currency ), $currency );

		if ( ServiceOrder::STATUS_REFUNDED === $order->status || in_array( $refund_id, $seen, true ) ) {
			wpss_log( sprintf( 'Order %d: "%s" refund %s already recorded (%s of %s refunded); skipped.', $oid, $gateway, $refund_id, (string) $recorded, (string) $total ), 'info' );
			return;
		}

		$status = wpss_amount_to_minor_units( $new, $currency ) >= wpss_amount_to_minor_units( $total, $currency )
			? ServiceOrder::STATUS_REFUNDED
			: ServiceOrder::STATUS_PARTIALLY_REFUNDED;

		// refund() takes this event's slice, reverses that share of the vendor's earnings and skips
		// the gateway call, which already happened. The origin names the rail in a dispute's closing
		// note; a full refund closes the dispute itself.
		$moved = ( new OrderService() )->refund(
			$oid,
			$delta,
			$status,
			array(
				'settled_at_rail' => true,
				'origin'          => $gateway,
			)
		)['ok'];

		if ( $moved ) {
			self::remember_gateway_refund( $oid, $refund_id );
		}

		wpss_log(
			sprintf(
				'Order %d: "%s" refund of %s recorded from the rail (%s of %s now refunded, status %s%s).',
				$oid,
				$gateway,
				(string) $delta,
				(string) $new,
				(string) $total,
				$status,
				$moved ? '' : ' REFUSED'
			),
			$moved ? 'info' : 'error'
		);
	}

	/**
	 * Refund every gig on a charge in full because the rail refunded the whole charge.
	 *
	 * @param array<int, ServiceOrder> $orders    Orders paid with the charge.
	 * @param string                   $gateway   Rail slug.
	 * @param string                   $refund_id Rail refund id, '' when unknown.
	 * @return void
	 */
	private function refund_all_on_charge( array $orders, string $gateway, string $refund_id ): void {
		$service  = new OrderService();
		$provider = wpss_get_order_provider();

		foreach ( $orders as $oid => $order ) {
			$seen = '' !== $refund_id ? (array) $provider->get_item_meta( $oid, '_wpss_gateway_refund_ids' ) : array();

			if ( ServiceOrder::STATUS_REFUNDED === $order->status || in_array( $refund_id, $seen, true ) ) {
				continue;
			}

			$moved = $service->refund(
				$oid,
				null,
				ServiceOrder::STATUS_REFUNDED,
				array(
					'settled_at_rail' => true,
					'origin'          => $gateway,
				)
			)['ok'];

			if ( $moved ) {
				self::remember_gateway_refund( $oid, $refund_id );
			}

			wpss_log( sprintf( 'Order %d: "%s" refunded the whole charge; order refunded in full%s.', $oid, $gateway, $moved ? '' : ' REFUSED' ), $moved ? 'info' : 'error' );
		}
	}

	/**
	 * Record a gateway refund id as applied to an order.
	 *
	 * The webhook path, handle_gateway_refund(), skips ids it has seen. A refund made from
	 * wp-admin records its id here too, so the gateway's own webhook for that
	 * refund is not added a second time (Basecamp 10375174271).
	 *
	 * @since 1.8.0
	 *
	 * @param int    $order_id  Order ID.
	 * @param string $refund_id Gateway refund ID; empty is ignored.
	 * @return void
	 */
	public static function remember_gateway_refund( int $order_id, string $refund_id ): void {
		if ( '' === $refund_id ) {
			return;
		}

		$provider = wpss_get_order_provider();
		$seen     = (array) $provider->get_item_meta( $order_id, '_wpss_gateway_refund_ids' );

		if ( ! in_array( $refund_id, $seen, true ) ) {
			$seen[] = $refund_id;
			$provider->update_item_meta( $order_id, '_wpss_gateway_refund_ids', $seen );
		}
	}

	/**
	 * Settle a refund: money back to the buyer, earnings back off the vendor.
	 *
	 * THE shared refund path. Both handle_order_refunded() and
	 * handle_order_partially_refunded() route through here so the two can never
	 * drift — which is exactly how this bug class started, with the reversal
	 * living in the cancelled handler and nowhere else.
	 *
	 * How much comes back is read from `refunded_amount` on the order, persisted
	 * before the status change by whoever triggered the refund (admin screen,
	 * dispute resolution, or a payment rail's webhook). NULL means the whole
	 * order.
	 *
	 * @since 1.2.3
	 *
	 * @param int          $order_id Order ID.
	 * @param ServiceOrder $order    Order object.
	 * @return void
	 */
	private function settle_refund( int $order_id, ServiceOrder $order ): void {
		// This event's slice. Refunds accumulate, so `refunded_amount` on the
		// row is the running total; apply_refund_status() registers the slice
		// for the duration of the transition. A hook that fired outside it
		// (legacy direct status writes) falls back to the row as before.
		$refunded = OrderService::get_refund_delta( $order_id )
			?? ( null === $order->refunded_amount ? null : (float) $order->refunded_amount );

		// 1. Buyer's money back, for the refunded amount only.
		$this->attempt_payment_refund( $order, $refunded );

		// 2. Vendor's earnings back off the wallet. This step was missing
		// entirely before 1.2.3 — only the cancelled handler had it — so a
		// refund returned the buyer's money while the vendor kept the credit
		// and could withdraw it. Gateway idempotency could never catch that:
		// the two payouts run through different systems, weeks apart.
		$this->reverse_earnings_for_refund( $order_id, $order, $refunded );
	}

	/**
	 * Reverse vendor earnings for a refunded order.
	 *
	 * Shared by the full-refund and partial-refund handlers so there is exactly
	 * one place that decides how much comes back. Reads `refunded_amount` off
	 * the order — persisted before the status change by whoever triggered the
	 * refund (admin screen, dispute resolution, or a payment rail's webhook).
	 *
	 * @since 1.2.3
	 *
	 * @param int          $order_id Order ID.
	 * @param ServiceOrder $order    Order object.
	 * @param float|null   $refunded Amount refunded to the buyer, or NULL for all.
	 * @return void
	 */
	private function reverse_earnings_for_refund( int $order_id, ServiceOrder $order, ?float $refunded = null ): void {
		// Nothing to reverse if commission was never recorded.
		if ( null === $order->vendor_earnings ) {
			return;
		}

		if ( ! $this->reverse_order_earnings( $order_id, $order, $refunded ) ) {
			wpss_log(
				sprintf(
					'Order %d refunded but earnings reversal failed — vendor profile and wallet may be out of sync. Manual adjustment required.',
					$order_id
				),
				'error'
			);
		}
	}

	/**
	 * Reverse earnings for a cancelled order.
	 *
	 * Subtracts the vendor earnings from the vendor profile totals and creates
	 * a reversal wallet transaction. All writes are wrapped in a DB transaction
	 * and rolled back on any failure so partial state cannot be committed.
	 *
	 * @param int          $order_id       Order ID.
	 * @param ServiceOrder $order          Order object.
	 * @param float|null   $refund_amount  Amount refunded to the buyer. NULL (or
	 *                                     the full total) reverses everything;
	 *                                     a smaller value reverses the vendor's
	 *                                     proportional share.
	 * @return bool True on success, false on failure (rolled back).
	 * @throws \RuntimeException When DB writes fail (caught internally — the
	 *                            transaction is rolled back and false is
	 *                            returned to the caller).
	 */
	private function reverse_order_earnings( int $order_id, ServiceOrder $order, ?float $refund_amount = null ): bool {
		global $wpdb;

		$vendor_id    = $order->vendor_id;
		$order_total  = (float) $order->total;
		$platform_fee = (float) ( $order->platform_fee ?? 0 );
		$currency     = $order->currency ? $order->currency : wpss_get_currency();
		$decimals     = wpss_get_currency_decimals( (string) $currency );

		// A refund claws back the same proportion of what the vendor STILL
		// holds as the buyer gets back of what they still had paid. Refunds
		// accumulate, so the row's refunded_amount already includes this
		// event; what was refunded before it is the difference. NULL means
		// "reverse everything left", which is also what a full refund resolves
		// to - one formula, no separate partial path.
		$full_earnings = (float) $order->vendor_earnings;
		$previous      = null === $refund_amount ? 0.0 : max( 0.0, (float) ( $order->refunded_amount ?? 0 ) - (float) $refund_amount );
		$remaining     = $order_total - $previous;
		$is_partial    = null !== $refund_amount && wpss_amount_to_minor_units( $refund_amount, (string) $currency ) < wpss_amount_to_minor_units( $remaining, (string) $currency );

		$vendor_earnings = $is_partial
			? wpss_get_refund_vendor_share( $order, (float) $refund_amount, $previous )
			: $full_earnings;

		// Reverse the platform's cut in the same proportion, so platform revenue
		// reporting stays honest on partial refunds.
		if ( $is_partial && $remaining > 0 ) {
			$platform_fee = round( $platform_fee * ( (float) $refund_amount / $remaining ), $decimals );
		}

		// Skip zero-amount reversals.
		if ( $vendor_earnings <= 0 && $order_total <= 0 ) {
			return true;
		}

		/**
		 * Filters whether the vendor's wallet earnings should be reversed.
		 *
		 * Free always reverses: it pays vendors manually, so the wallet credit
		 * is real money owed and a refund must take it back.
		 *
		 * A payout rail that settled the vendor OUTSIDE this wallet returns
		 * false — Pro's Stripe Connect does, because with a split payment the
		 * vendor was paid directly at charge time and the wallet already nets
		 * to zero for that order. Reversing anyway would debit them a second
		 * time and invent a debt; the real clawback happens on the rail.
		 *
		 * @since 1.2.3
		 *
		 * @param bool         $should_reverse Whether to reverse the ledger.
		 * @param ServiceOrder $order          The order being unwound.
		 */
		// A Stripe Connect split is offset in the wallet by Free (CommissionService::offset_connect_split), so the
		// order nets to zero there. When this refund's own result shows Stripe pulled the share back, reversing too
		// would debit the vendor twice, Pro loaded or not (Basecamp 10615768108). An unobserved outcome still
		// reverses: Pro's rule, a visible debt over a silently lost share.
		$should_reverse = true === ( self::$refund_results[ $order_id ]['transfer_reversed'] ?? null )
			&& (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_wallet_transactions WHERE reference_type = 'connect_transfer' AND reference_id = %d", $order_id ) ) > 0 // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			? false
			: true;

		if ( ! apply_filters( 'wpss_should_reverse_vendor_earnings', $should_reverse, $order ) ) {
			wpss_log(
				sprintf(
					'Order %d: ledger reversal skipped — the vendor was settled outside the wallet by a payout rail.',
					$order_id
				)
			);
			return true;
		}

		$transactions_table = $wpdb->prefix . 'wpss_wallet_transactions';
		$orders_table       = $wpdb->prefix . 'wpss_orders';

		// Never debit a vendor for money they were never credited. The order may
		// carry vendor_earnings while its wallet credit was never written —
		// CommissionService::record() sets the order fields in a write that
		// commits BEFORE its own create_earnings_transaction() transaction, so
		// a rolled-back credit leaves exactly this "paid but uncredited" state,
		// and a paid order refunded before completion has no credit at all.
		// Inserting a reversal against a credit that never existed would invent
		// a negative balance. The ledger is the authority: if it holds no
		// completed credit for this order, there is nothing to claw back — skip
		// the reversal (the row's vendor_earnings stays, and the credit at
		// completion nets the refund via CommissionService::calculate()).
		// Connect orders, settled outside the wallet, are already
		// short-circuited above by the wpss_should_reverse_vendor_earnings
		// filter and never reach here.
		$debit_types_sql = wpss_get_ledger_debit_types_sql();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; debit types are sanitize_key()'d; order_id is prepared.
		$credited = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$transactions_table}
				WHERE reference_type = 'order' AND reference_id = %d
				AND status = 'completed' AND amount > 0
				AND type NOT IN ({$debit_types_sql})",
				$order_id
			)
		);

		// One reversal row per refund EVENT. The ledger is UNIQUE on
		// (reference_type, reference_id, type), so the event ordinal rides on
		// reference_type: the first reversal keeps 'order' (every existing row
		// and reader), later ones are 'order_refund_2', 'order_refund_3'.
		// reference_id stays the order id on all of them, so a ledger row
		// always resolves to its order.
		$event = 1 + (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$transactions_table} WHERE reference_id = %d AND type = 'order_reversal'",
				$order_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( 0 === $credited ) {
			wpss_log(
				sprintf(
					'Order %d refund: no completed wallet credit found for the vendor, so the earnings reversal is skipped — a reversal here would debit money never credited. The credit written at completion is netted by the refunded amount instead.',
					$order_id
				),
				'warning'
			);
			return true;
		}

		// All operations in a single transaction.
		$wpdb->query( 'START TRANSACTION' );

		try {
			// 1. Look up current wallet balance for the reversal transaction row.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$current_balance = (float) wpss_get_ledger_balance( (int) $vendor_id, true );

			// Not clamped: if the vendor already withdrew this money the running
			// balance genuinely goes negative, and the statement should say so.
			$new_balance = $current_balance - $vendor_earnings;

			// 2. Create the reversal wallet transaction. The vendor profile's
			// cached totals are recomputed from the ledger by the insert helper.
			$inserted = wpss_insert_ledger_row(
				array(
					'user_id'        => $vendor_id,
					'type'           => 'order_reversal',
					'amount'         => -$vendor_earnings,
					'balance_after'  => $new_balance,
					'currency'       => $currency,
					'description'    => sprintf(
						/* translators: 1: order number, 2: amount refunded to the buyer in this event */
						__( 'Earnings reversed for order #%1$s (%2$s refunded)', 'wp-sell-services' ),
						(string) $order->order_number ?: (string) $order_id,
						wpss_format_price( null === $refund_amount ? $remaining : (float) $refund_amount, (string) $currency )
					),
					'reference_type' => 1 === $event ? 'order' : "order_refund_{$event}",
					'reference_id'   => $order_id,
					'status'         => 'completed',
					'created_at'     => current_time( 'mysql', true ),
				)
			);

			if ( ! $inserted ) {
				throw new \RuntimeException(
					sprintf( 'INSERT wallet_transactions failed: %s', $wpdb->last_error )
				);
			}

			// 3. Settle the order's commission fields.
			//
			// Full reversal clears them, which also prevents a double-reversal.
			// A PARTIAL refund must NOT clear them: the vendor genuinely kept
			// the un-refunded share and the platform kept its proportional fee,
			// so the remainders are written back instead. Nulling them here
			// would erase real earnings from every report.
			$commission_fields = $is_partial
				? array(
					'vendor_earnings' => wpss_amount_from_minor_units( wpss_amount_to_minor_units( $full_earnings, (string) $currency ) - wpss_amount_to_minor_units( $vendor_earnings, (string) $currency ), (string) $currency ),
					'platform_fee'    => wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) ( $order->platform_fee ?? 0 ), (string) $currency ) - wpss_amount_to_minor_units( $platform_fee, (string) $currency ), (string) $currency ),
				)
				: array(
					'vendor_earnings' => null,
					'platform_fee'    => null,
					'commission_rate' => null,
				);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$update_result = $wpdb->update(
				$orders_table,
				$commission_fields,
				array( 'id' => $order_id )
			);

			if ( false === $update_result ) {
				throw new \RuntimeException(
					sprintf( 'UPDATE orders commission fields failed: %s', $wpdb->last_error )
				);
			}

			$wpdb->query( 'COMMIT' );
			return true;
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			wpss_log(
				sprintf(
					'Earnings reversal failed for order %d, transaction rolled back: %s',
					$order_id,
					$e->getMessage()
				),
				'error'
			);
			return false;
		}
	}

	/**
	 * Attempt to refund the buyer's original payment via the payment gateway.
	 *
	 * Runs the `wpss_pre_process_gateway_refund` filter first so an extension
	 * can settle the refund itself; otherwise resolves the order's gateway and calls its
	 * process_refund(). Every result is the seam-3 shape
	 * {success, transaction_id, message, manual}. A `manual` result means the
	 * gateway cannot move money (offline, test): the order is flagged with
	 * REFUND_PENDING_META so the admin sends it by hand, and nothing is logged
	 * as successful — until 1.7.1 a cancelled offline order logged
	 * "Auto-refund successful" while no money moved.
	 *
	 * The result is kept per order (see get_last_refund_result()) so the
	 * caller that moved the status can report the real outcome.
	 *
	 * @param ServiceOrder $order  Order object.
	 * @param float|null   $amount Amount to refund. NULL refunds the full order
	 *                             total. Every gateway already accepts a partial
	 *                             amount via PaymentGatewayInterface, so no
	 *                             gateway needed changing for partial refunds.
	 * @return array<string, mixed>|null Seam-3 result, or null when no refund was attempted.
	 */
	private function attempt_payment_refund( ServiceOrder $order, ?float $amount = null ): ?array {
		// OrderService::refund() asks the gateway BEFORE it moves the status,
		// so by the time this runs inside the status hook the money question is
		// already answered. Asking again would refund the buyer twice.
		if ( OrderService::has_gateway_result( (int) $order->id ) ) {
			$result = OrderService::get_gateway_result( (int) $order->id );

			if ( null !== $result ) {
				self::$refund_results[ (int) $order->id ] = $result;
			}

			return $result;
		}

		// The refund started AT the rail: a refund made in the gateway's dashboard
		// or in a shop platform. That money is already back with the buyer;
		// calling the gateway now pays them twice (a $5.00 dashboard refund once
		// echoed into a second $5.00 refund, $10.00 out on a $12.50 charge).
		//
		// Only this step is skipped. settle_refund() still reverses the vendor's
		// earnings afterwards, because the rail knows nothing about our wallet.
		if ( OrderService::is_settled_at_rail( $order->id ) ) {
			wpss_log(
				sprintf(
					'Order %d: refund already settled at the "%s" rail; skipping the gateway call so the buyer is not refunded twice.',
					$order->id,
					$order->payment_method
				),
				'info'
			);
			return null;
		}

		// Size against what the buyer still has paid, not the order total: a
		// refund after an earlier partial returns the remainder. "Partial"
		// means the order is not fully refunded once this event lands, which
		// is what decides whether the payment closes below.
		// In minor units (the money rule). With no amount (the cancel path) the refund is what is still paid,
		// never the whole total again after an earlier partial refund. With an amount, the event already counts
		// it in the cumulative refunded, so what was paid before it is total minus the rest.
		$currency     = (string) $order->currency;
		$total_m      = wpss_amount_to_minor_units( (float) $order->total, $currency );
		$cumulative_m = wpss_amount_to_minor_units( wpss_get_order_refunded_amount( $order ), $currency );
		$amount_m     = null === $amount ? 0 : wpss_amount_to_minor_units( $amount, $currency );
		$remaining_m  = max( 0, null === $amount ? $total_m - $cumulative_m : $total_m - max( 0, $cumulative_m - $amount_m ) );
		$refund_m     = ( $amount_m <= 0 || $amount_m > $remaining_m ) ? $remaining_m : $amount_m;
		$is_partial   = null !== $amount && $cumulative_m < $total_m;

		if ( 0 === $refund_m ) {
			return null; // Nothing left to refund.
		}

		return $this->refund_at_gateway( $order, wpss_amount_from_minor_units( $refund_m, $currency ), $is_partial );
	}

	/**
	 * A cancelled order is live again: take back what the cancellation put on the list to send by hand.
	 *
	 * That was everything not refunded before it. An earlier partial refund still waiting stays on the list.
	 *
	 * @since 2.1.1
	 *
	 * @param ServiceOrder $order Order, as it was while cancelled.
	 * @return void
	 */
	public static function unqueue_cancel_refund( ServiceOrder $order ): void {
		$provider = wpss_get_order_provider();
		$currency = (string) $order->currency;
		$unsent_m = wpss_amount_to_minor_units( (float) $provider->get_item_meta( (int) $order->id, self::REFUND_PENDING_META ), $currency );
		$queued_m = wpss_amount_to_minor_units( (float) $order->total, $currency ) - wpss_amount_to_minor_units( wpss_get_order_refunded_amount( $order ), $currency );

		if ( $queued_m > 0 && $unsent_m >= $queued_m ) {
			$provider->update_item_meta( (int) $order->id, self::REFUND_PENDING_META, wpss_amount_from_minor_units( $unsent_m - $queued_m, $currency ) );
		}
	}

	/**
	 * Ask the order's gateway (or the rail that owns the money) to refund.
	 *
	 * The money step on its own, sized by the caller. OrderService::refund()
	 * runs it before the order moves; attempt_payment_refund() runs it for the
	 * cancel path and for status changes made outside refund().
	 *
	 * @since 1.8.0
	 *
	 * @param ServiceOrder $order         Order object.
	 * @param float        $refund_amount Amount to send back in this event.
	 * @param bool         $is_partial    Whether the order is not fully refunded once this lands.
	 * @return array<string, mixed>|null Seam-3 result, or null when nothing was captured to refund.
	 */
	public function refund_at_gateway( ServiceOrder $order, float $refund_amount, bool $is_partial ): ?array {
		// Nothing to send back: never paid, already refunded, or a zero amount.
		if ( in_array( $order->payment_status, array( 'refunded', 'pending' ), true ) || $refund_amount <= 0 ) {
			return null;
		}

		$order_total = (float) $order->total;

		// A shop platform that collected the money refunds it. A cancel reaches this point too, and
		// the cancellation stands; the refund is recorded when the platform reports it.
		$rail = wpss_order_money_rail( $order );

		if ( '' !== $rail ) {
			return array(
				'success'        => false,
				'manual'         => false,
				'rail_owned'     => true,
				'transaction_id' => '',
				'message'        => sprintf(
					/* translators: %s: platform name, for example WooCommerce. */
					__( 'This order was paid through %s. Refund it there; the refund is recorded here when it is made.', 'wp-sell-services' ),
					$rail
				),
			);
		}

		/**
		 * Short-circuit the gateway refund.
		 *
		 * Return a seam-3 array {success, transaction_id, message, manual} to
		 * settle the refund yourself (a payout or escrow extension that holds
		 * the money); return null to let the order's registered gateway handle
		 * it. Shop platforms that collected the money are not refunded here:
		 * see wpss_order_money_rail().
		 *
		 * @since 1.7.1
		 *
		 * @param array<string, mixed>|null $handled    null to continue.
		 * @param ServiceOrder              $order      Order being refunded.
		 * @param float                     $amount     Amount to refund.
		 * @param bool                      $is_partial Whether this is less than the order total.
		 */
		$refund_result = apply_filters( 'wpss_pre_process_gateway_refund', null, $order, $refund_amount, $is_partial );

		if ( ! is_array( $refund_result ) ) {
			// Ask the plugin for its registered gateways, NOT the filter with an
			// empty array. Free registers stripe/paypal/offline into
			// Plugin::$payment_gateways and applies the filter to THAT array once
			// at init; re-running the filter from scratch returns only what Pro or
			// a third party adds. So this resolved 'stripe' to null and every
			// auto-refund on a Stripe, PayPal or offline order was silently
			// skipped — the buyer's money never went back.
			$gateways = function_exists( 'wpss' )
				? wpss()->get_payment_gateways()
				: apply_filters( 'wpss_payment_gateways', [] );

			$gateway = $gateways[ (string) $order->payment_method ] ?? null;

			if ( '' === (string) $order->transaction_id || ! $gateway ) {
				// Paid outside a gateway - cash, a bank transfer, a payment an
				// admin recorded by hand - or with no charge a gateway could
				// find. No money can move from here, so the admin sends it back:
				// the manual result below flags the amount and raises the
				// "send manually" notice. Returning null here recorded the order
				// as refunded with no reminder (Basecamp 10340506160).
				$refund_result = array(
					'success' => true,
					'manual'  => true,
					'status'  => 'manual_refund',
					'message' => __( 'This payment was not taken through a gateway, so it must be refunded to the buyer by hand.', 'wp-sell-services' ),
				);
			} elseif ( method_exists( $gateway, 'process_refund' ) ) {
				$refund_result = (array) $gateway->process_refund( $order->transaction_id, $refund_amount );
			} else {
				$refund_result = array(
					'success' => false,
					'error'   => sprintf( "gateway '%s' is missing process_refund()", $order->payment_method ),
				);
			}
		}

		$refund_result += array(
			'success'        => false,
			'transaction_id' => (string) ( $refund_result['refund_id'] ?? '' ),
			'message'        => (string) ( $refund_result['error'] ?? '' ),
			'manual'         => false,
		);

		self::$refund_results[ (int) $order->id ] = $refund_result;

		/**
		 * Fires after the gateway has processed a refund, with its raw result.
		 *
		 * Lets a payout rail react to how the refund actually went before the
		 * ledger is settled. Pro's Stripe Connect uses it to see whether the
		 * clawback from the vendor's connected account succeeded: when it did
		 * not, the vendor still holds the money and the reversal must fall
		 * through to the wallet instead of being skipped.
		 *
		 * Fires on failure too, so a rail can tell "refund failed" from
		 * "refund succeeded but the clawback did not".
		 *
		 * @since 1.2.3
		 *
		 * @param int          $order_id      Order ID.
		 * @param array        $refund_result Gateway result. Rails should read
		 *                                    their own keys defensively.
		 * @param ServiceOrder $order         Order object.
		 */
		do_action( 'wpss_order_refund_processed', (int) $order->id, $refund_result, $order );

		$context = array(
			'gateway'        => (string) $order->payment_method,
			'transaction_id' => (string) $order->transaction_id,
			'amount'         => (float) $refund_amount,
			'result'         => array_intersect_key( $refund_result, array_flip( array( 'success', 'transaction_id', 'status', 'message', 'manual', 'transfer_reversed' ) ) ),
		);

		if ( ! empty( $refund_result['manual'] ) ) {
			// No money moved. Flag the amount for the admin to send by hand;
			// the admin notice and the order view read this meta, and "Mark
			// refund sent" clears it. One not sent yet is added to, never replaced.
			$provider = wpss_get_order_provider();
			$unsent_m = wpss_amount_to_minor_units( (float) $provider->get_item_meta( (int) $order->id, self::REFUND_PENDING_META ), (string) $order->currency );
			$unsent_m = min( wpss_amount_to_minor_units( $order_total, (string) $order->currency ), $unsent_m + wpss_amount_to_minor_units( $refund_amount, (string) $order->currency ) );
			$provider->update_item_meta( (int) $order->id, self::REFUND_PENDING_META, wpss_amount_from_minor_units( $unsent_m, (string) $order->currency ) );

			wpss_log( "Manual refund required for order {$order->id}: send {$refund_amount} {$order->currency} to the buyer via '{$order->payment_method}'. The buyer has NOT been refunded yet.", 'warning' );

			/** This action is documented below, where a refund succeeds. */
			do_action( 'wpss_order_refund_recorded', (int) $order->id, 'pending', $context, $order, false );

			$this->notification_service->notify_admins(
				'refund_pending',
				__( 'Manual refund required', 'wp-sell-services' ),
				sprintf(
					/* translators: 1: order ID, 2: amount, 3: payment method */
					__( 'Order #%1$d was paid via %3$s, which cannot refund automatically. Send %2$s to the buyer and mark the refund as sent on the order.', 'wp-sell-services' ),
					$order->id,
					wpss_format_price( $refund_amount, (string) $order->currency ),
					// "paid via , which" when no method was recorded (Basecamp 10337159668).
					wpss_get_payment_method_label( (string) $order->payment_method, $order ) ?: __( 'a payment method', 'wp-sell-services' )
				),
				array( 'order_id' => $order->id )
			);

			return $refund_result;
		}

		if ( ! empty( $refund_result['success'] ) ) {
			// A partial refund leaves the rest of the payment in place, so the
			// payment stays 'paid' and the remainder can still be refunded.
			if ( ! $is_partial ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$wpdb->prefix . 'wpss_orders',
					array( 'payment_status' => 'refunded' ),
					array( 'id' => $order->id )
				);
			}

			wpss_log( "Auto-refund successful for order {$order->id}: {$refund_amount} of {$order_total} via '{$order->payment_method}', transaction {$order->transaction_id}, refund {$refund_result['transaction_id']}." );

			/**
			 * Fires once a gateway refund attempt has an outcome, for the permanent record.
			 *
			 * @since 1.9.2
			 *
			 * @param int                  $order_id   Order ID.
			 * @param string               $outcome    pending (send by hand), refunded or failed.
			 * @param array<string, mixed> $context    Gateway, transaction, amount and result.
			 * @param ServiceOrder         $order      Order as it was before the refund.
			 * @param bool                 $is_partial Whether part of the payment remains.
			 */
			do_action( 'wpss_order_refund_recorded', (int) $order->id, 'refunded', $context, $order, $is_partial );

			/**
			 * Fires when an auto-refund is processed successfully.
			 *
			 * @since 1.2.0
			 *
			 * @param int          $order_id Order ID.
			 * @param ServiceOrder $order    Order object.
			 * @param array        $result   Refund result from gateway.
			 */
			do_action( 'wpss_order_auto_refunded', $order->id, $order, $refund_result );

			return $refund_result;
		}

		$error_msg = '' !== $refund_result['message'] ? $refund_result['message'] : __( 'Unknown error', 'wp-sell-services' );
		// error, not warning: a refund that never reaches the gateway means
		// the buyer's money did not go back. The standard requires a
		// skipped money step to shout, not shrug (§6.5).
		wpss_log( "Auto-refund FAILED for order {$order->id}: {$error_msg}. The buyer has NOT been refunded.", 'error' );

		$context['error'] = (string) $error_msg;
		/** This action is documented above, where a refund succeeds. */
		do_action( 'wpss_order_refund_recorded', (int) $order->id, 'failed', $context, $order, false );

		// Tell every administrator so someone processes it by hand.
		$this->notification_service->notify_admins(
			'refund_failed',
			__( 'Auto-refund failed', 'wp-sell-services' ),
			sprintf(
				/* translators: 1: order ID, 2: error message */
				__( 'Automatic refund failed for order #%1$d. Error: %2$s. Please process the refund manually via the payment gateway dashboard.', 'wp-sell-services' ),
				$order->id,
				// Gateway messages end in their own full stop; the sentence adds one.
				rtrim( (string) $error_msg, '. ' )
			),
			array( 'order_id' => $order->id )
		);

		return $refund_result;
	}

	/**
	 * Handle cancellation requested status.
	 *
	 * Notifies vendor and buyer when a cancellation request is submitted.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $old_status Old status.
	 * @return void
	 */
	public function handle_cancellation_requested( int $order_id, string $old_status ): void {
		// Note: Notifications handled by Plugin.php → NotificationService::notify_order_status().
		// EmailService also sends branded emails for this status via handle_status_change().

		// Note: wpss_cancellation_requested hook is fired by OrderService::request_cancellation()
		// with full context (order_id, user_id, reason, note). Not re-fired here to avoid duplication.
	}

	/**
	 * Process cancellation request timeouts.
	 *
	 * Auto-cancels orders that have been in cancellation_requested status for 48+ hours.
	 *
	 * @return void
	 */
	public function process_cancellation_timeouts(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// Find all orders in cancellation_requested status.
		// requested_at comes from the request stored in the order's meta.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$pending_orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, customer_id, vendor_id, meta, updated_at FROM {$table}
				WHERE status = %s",
				ServiceOrder::STATUS_CANCELLATION_REQUESTED
			)
		);

		// Both requested_at and updated_at are stored in UTC (10351460106),
		// compared against time().
		$now              = time();
		$timed_out_orders = array();

		foreach ( $pending_orders as $order ) {
			$order_meta   = json_decode( (string) ( $order->meta ?? '' ), true );
			$cancel_data  = is_array( $order_meta ) ? ( $order_meta['cancellation_request'] ?? array() ) : array();
			$requested_at = ! empty( $cancel_data['requested_at'] )
				? strtotime( $cancel_data['requested_at'] . ' UTC' )
				: 0;

			// A seller's request has no timer: the buyer decides, and a silent buyer must not lose the order.
			if ( ! empty( $cancel_data['requested_by'] ) && (int) $cancel_data['requested_by'] === (int) $order->vendor_id ) {
				continue;
			}

			// Fall back to updated_at if the stored request is missing.
			if ( $requested_at <= 0 && ! empty( $order->updated_at ) ) {
				$requested_at = strtotime( $order->updated_at . ' UTC' );
			}

			if ( $requested_at > 0 && ( $now - $requested_at ) >= 48 * HOUR_IN_SECONDS ) {
				$timed_out_orders[] = $order;
			}
		}

		foreach ( $timed_out_orders as $order ) {
			$order_id = (int) $order->id;

			$updated = $this->order_service->update_status(
				$order_id,
				ServiceOrder::STATUS_CANCELLED,
				__( 'Order auto-cancelled - vendor did not respond to cancellation request within 48 hours', 'wp-sell-services' ),
				ServiceOrder::STATUS_CANCELLATION_REQUESTED
			);

			if ( ! $updated ) {
				continue;
			}

			// Notify vendor.
			$this->notification_service->create(
				(int) $order->vendor_id,
				'cancellation_auto_approved',
				__( 'Order auto-cancelled', 'wp-sell-services' ),
				__( 'The cancellation request was automatically approved because you did not respond within 48 hours.', 'wp-sell-services' ),
				[ 'order_id' => $order_id ]
			);

			// Notify buyer.
			$this->notification_service->create(
				(int) $order->customer_id,
				'cancellation_auto_approved',
				__( 'Cancellation approved', 'wp-sell-services' ),
				__( 'Your cancellation request has been automatically approved. The vendor did not respond within 48 hours.', 'wp-sell-services' ),
				[ 'order_id' => $order_id ]
			);
		}
	}

	/**
	 * Auto-cancel unpaid offline payment orders.
	 *
	 * Cron handler for wpss_process_offline_auto_cancel.
	 * Checks the Offline Gateway's auto_hold_hours setting and cancels orders
	 * that have been in pending_payment status longer than the configured threshold.
	 *
	 * @return void
	 */
	public function process_offline_auto_cancel(): void {
		$offline_settings = get_option( 'wpss_offline_settings', [] );
		$auto_hold_hours  = (int) ( $offline_settings['auto_hold_hours'] ?? 0 );

		// Disabled if set to 0.
		if ( $auto_hold_hours <= 0 ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// Find offline orders stuck in pending_payment beyond the threshold. Phases, tips and extensions are left
		// alone: the contract they belong to is still running, and the owner settles or cancels them by hand.
		$real_orders = wpss_order_rows_sql();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$pending_orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, customer_id, vendor_id, created_at FROM {$table}
				WHERE status = %s
				AND payment_method = %s
				AND {$real_orders}
				AND created_at <= %s",
				ServiceOrder::STATUS_PENDING_PAYMENT,
				'offline',
				gmdate( 'Y-m-d H:i:s', time() - ( $auto_hold_hours * HOUR_IN_SECONDS ) )
			)
		);

		$receipts = new \WPSellServices\Database\Repositories\PaymentReceiptRepository();

		foreach ( $pending_orders as $order ) {
			$order_id = (int) $order->id;

			// Proof already sent: the owner is checking it, so the order is waiting
			// on them, not on the buyer.
			if ( null !== $receipts->get_pending_for_order( $order_id ) ) {
				continue;
			}

			$updated = $this->order_service->update_status(
				$order_id,
				ServiceOrder::STATUS_CANCELLED,
				sprintf(
					/* translators: %d: number of hours */
					__( 'Order auto-cancelled - offline payment not received within %d hours', 'wp-sell-services' ),
					$auto_hold_hours
				),
				ServiceOrder::STATUS_PENDING_PAYMENT
			);

			if ( ! $updated ) {
				continue;
			}

			// Notify buyer.
			$this->notification_service->create(
				(int) $order->customer_id,
				'order_cancelled',
				__( 'Order cancelled - Payment not received', 'wp-sell-services' ),
				sprintf(
					/* translators: %d: number of hours */
					__( 'Your order was automatically cancelled because offline payment was not received within %d hours.', 'wp-sell-services' ),
					$auto_hold_hours
				),
				[ 'order_id' => $order_id ]
			);

			// Notify vendor.
			if ( ! empty( $order->vendor_id ) ) {
				$this->notification_service->create(
					(int) $order->vendor_id,
					'order_cancelled',
					__( 'Order cancelled - Payment not received', 'wp-sell-services' ),
					sprintf(
						/* translators: %d: number of hours */
						__( 'An order was automatically cancelled because the buyer did not complete offline payment within %d hours.', 'wp-sell-services' ),
						$auto_hold_hours
					),
					[ 'order_id' => $order_id ]
				);
			}
		}
	}

	/**
	 * Clean up expired buyer requests.
	 *
	 * Cron handler for wpss_cleanup_expired_requests.
	 *
	 * @return void
	 */
	public function cleanup_expired_requests(): void {
		$service = new \WPSellServices\Services\BuyerRequestService();
		$service->expire_old_requests();
	}

	/**
	 * Update all vendor statistics.
	 *
	 * Cron handler for wpss_update_vendor_stats.
	 *
	 * @return void
	 */
	public function update_vendor_stats(): void {
		$vendor_service = new \WPSellServices\Services\VendorService();
		$offset         = 0;

		// Every ACTIVE vendor, not the `_wpss_is_vendor` meta: the wizard, the
		// admin screen, role assignment and the seeder all create vendors
		// without that meta, so a meta-keyed sweep left most sellers on stale
		// or zero order counts, completion rate and response stats forever.
		// ponytail: pages the whole list in one run (SWEEP_BATCH ids in memory at
		// a time) rather than one batch per tick - a stats refresh has to reach
		// every vendor, and a per-tick batch would starve the tail. Move to a
		// stored cursor if a run ever outgrows the cron window.
		do {
			$vendor_ids = wpss_get_active_vendor_ids( self::SWEEP_BATCH, $offset );
			$page_size  = count( $vendor_ids );

			foreach ( $vendor_ids as $vendor_id ) {
				$vendor_service->update_stats( $vendor_id );
			}

			$offset += self::SWEEP_BATCH;
		} while ( self::SWEEP_BATCH === $page_size );
	}

	/**
	 * Handle payment completion.
	 *
	 * @param int    $order_id       Order ID.
	 * @param string $transaction_id Transaction ID.
	 * @return void
	 */
	public function handle_payment_complete( int $order_id, string $transaction_id = '' ): void {
		$order = $this->order_service->get( $order_id );

		if ( ! $order ) {
			return;
		}

		// A tip, extension or milestone phase owns its lifecycle through its own
		// wpss_order_paid handler; moving it here first only flickers its status
		// and writes extra history rows (mark_as_paid skips the same step).
		if ( in_array( (string) $order->platform, wpss_get_sub_order_platforms(), true ) ) {
			return;
		}

		// Transition to pending requirements, or straight to in progress when the service asks for none.
		// This fires wpss_order_status_changed → Plugin.php handles notifications.
		$this->order_service->update_status(
			$order_id,
			wpss_order_needs_requirements( $order ) ? ServiceOrder::STATUS_PENDING_REQUIREMENTS : ServiceOrder::STATUS_IN_PROGRESS,
			__( 'Payment received', 'wp-sell-services' )
		);
	}

	/**
	 * Update vendor statistics (order counts only).
	 *
	 * Note: Earnings are handled by CommissionService::record() which properly
	 * calculates vendor_earnings after platform commission deduction.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return void
	 */
	private function update_single_vendor_stats( int $vendor_id ): void {
		global $wpdb;
		$orders_table   = $wpdb->prefix . 'wpss_orders';
		$profiles_table = $wpdb->prefix . 'wpss_vendor_profiles';

		// Get completed orders count.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$completed_orders = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$orders_table}
				WHERE vendor_id = %d AND status = %s AND " . wpss_order_rows_sql(),
				$vendor_id,
				ServiceOrder::STATUS_COMPLETED
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total_orders = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$orders_table} WHERE vendor_id = %d AND " . wpss_order_rows_sql(),
				$vendor_id
			)
		);

		// Update vendor profile order counts only (earnings updated by CommissionService).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$profiles_table,
			[
				'total_orders'     => $total_orders,
				'completed_orders' => $completed_orders,
				'updated_at'       => current_time( 'mysql', true ),
			],
			[ 'user_id' => $vendor_id ]
		);
	}

	/**
	 * Deprecated: cleanup moved to Deactivator::clear_cron_events() which
	 * sweeps the whole `wpss` Action Scheduler group in a single call.
	 *
	 * @deprecated 1.1.0 Use Deactivator::clear_cron_events() instead.
	 * @return void
	 */
	public static function clear_scheduled_events(): void {
		// No-op.
	}
}
