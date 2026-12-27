<?php
/**
 * Audit Log Service
 *
 * Cross-cutting audit trail for sensitive state changes. Callers hand over
 * an event type, object reference, and payload; the service captures the
 * current actor (user, role, IP, user agent) and persists everything to
 * the {@see wpss_audit_log} table for forensic and compliance review.
 *
 * Write failures are logged but never throw — audit logging must not break
 * the user-facing flow that triggered it.
 *
 * @package WPSellServices\Services
 * @since   1.1.0
 */

declare(strict_types=1);


namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

/**
 * AuditLogService class.
 *
 * @since 1.1.0
 */
class AuditLogService {

	/**
	 * Option name holding the retention period in days.
	 *
	 * A value of 0 means "never delete". Any positive integer activates the
	 * daily cleanup cron which deletes rows older than N days.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	public const RETENTION_OPTION = 'wpss_audit_log_retention_days';

	/**
	 * Retention applied when the option was never saved: one year.
	 *
	 * @since 1.7.1
	 * @var int
	 */
	public const RETENTION_DEFAULT = 365;

	/**
	 * What each event means, in the owner's words (Basecamp 10337159668).
	 *
	 * The Audit Log showed the raw keys. A key missing here reads as words
	 * built from the key, never as the key itself.
	 *
	 * @since 1.8.0
	 *
	 * @return array<string, string> Event key => label.
	 */
	public static function get_event_labels(): array {
		return array(
			'order.status_change'            => __( 'Order status changed', 'wp-sell-services' ),
			'order.paid'                     => __( 'Order paid', 'wp-sell-services' ),
			'order.billing_revised'          => __( 'Invoice billing details revised', 'wp-sell-services' ),
			'order.cancel'                   => __( 'Order cancelled', 'wp-sell-services' ),
			'order.refund'                   => __( 'Order refunded', 'wp-sell-services' ),
			'order.refund_pending'           => __( 'Refund to send by hand', 'wp-sell-services' ),
			'order.refund_failed'            => __( 'Refund refused by the gateway', 'wp-sell-services' ),
			'order.earnings_reversal_failed' => __( 'Vendor earnings not taken back', 'wp-sell-services' ),
			'withdrawal.requested'           => __( 'Withdrawal requested', 'wp-sell-services' ),
			'withdrawal.approved'            => __( 'Withdrawal approved', 'wp-sell-services' ),
			'withdrawal.rejected'            => __( 'Withdrawal rejected', 'wp-sell-services' ),
			'withdrawal.paid'                => __( 'Withdrawal paid', 'wp-sell-services' ),
			'dispute.transition'             => __( 'Dispute status changed', 'wp-sell-services' ),
			'vendor.approved'                => __( 'Vendor approved', 'wp-sell-services' ),
			'vendor.rejected'                => __( 'Vendor rejected', 'wp-sell-services' ),
			'vendor.suspended'               => __( 'Vendor suspended', 'wp-sell-services' ),
			'vendor.pending'                 => __( 'Vendor set to pending', 'wp-sell-services' ),
			'vendor.migrated'                => __( 'Vendor access kept in the update', 'wp-sell-services' ),
			'vendor.role_removed'            => __( 'Vendor role removed', 'wp-sell-services' ),
			'vendor.role_restored'           => __( 'Vendor role restored', 'wp-sell-services' ),
			'commission.rate_changed'        => __( 'Commission rate changed', 'wp-sell-services' ),
			'service.approved'               => __( 'Service approved', 'wp-sell-services' ),
			'service.rejected'               => __( 'Service rejected', 'wp-sell-services' ),
			'review.approved'                => __( 'Review approved', 'wp-sell-services' ),
			'review.rejected'                => __( 'Review rejected', 'wp-sell-services' ),
			'ledger.insert'                  => __( 'Wallet entry', 'wp-sell-services' ),
			'ledger.duplicate_removed'       => __( 'Duplicate wallet entry removed', 'wp-sell-services' ),
			'review.duplicate_removed'       => __( 'Duplicate review removed', 'wp-sell-services' ),
			'email.failed'                   => __( 'Email not sent', 'wp-sell-services' ),
			'dispute.opened'                 => __( 'Dispute opened', 'wp-sell-services' ),
			'product.downloaded'             => __( 'Product file downloaded', 'wp-sell-services' ),
			'vendor.level_changed'           => __( 'Seller level changed', 'wp-sell-services' ),
			'review.deleted'                 => __( 'Review deleted', 'wp-sell-services' ),
			'review.imported'                => __( 'Review imported', 'wp-sell-services' ),
			'payout.batch_created'           => __( 'PayPal payout batch sent', 'wp-sell-services' ),
			'settings.stripe_connect'        => __( 'Stripe Connect setting changed', 'wp-sell-services' ),
			'review.edited'                  => __( 'Review edited', 'wp-sell-services' ),
			'commission.rule_created'        => __( 'Commission rule created', 'wp-sell-services' ),
			'commission.rule_updated'        => __( 'Commission rule changed', 'wp-sell-services' ),
			'commission.rule_deleted'        => __( 'Commission rule deleted', 'wp-sell-services' ),
			'dispute.assign'                 => __( 'Dispute assigned', 'wp-sell-services' ),
			'report.resolve'                 => __( 'Report resolved', 'wp-sell-services' ),
			'member.account_status'          => __( 'Member standing changed', 'wp-sell-services' ),
			'order.repair'                   => __( 'Order repaired', 'wp-sell-services' ),
			'order.refund_unrecorded'        => __( 'Refund not recorded', 'wp-sell-services' ),
			'order.pending_refund_assigned'  => __( 'Pending refund assigned', 'wp-sell-services' ),
			'subscription.cancel_failed'     => __( 'Plan not cancelled at Stripe', 'wp-sell-services' ),
		);
	}

	/**
	 * Daily cron hook name used for the retention cleanup job.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	public const CLEANUP_HOOK = 'wpss_audit_log_cleanup';

	/**
	 * Whether the listeners are registered for this request.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Fully qualified database table name (with site prefix).
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'wpss_audit_log';
	}

	/**
	 * Bind the retention-cleanup handler to its cron event and subscribe to
	 * the domain actions that are the single seam for their decision.
	 *
	 * Called from the plugin bootstrap. Activator::schedule_cron_events()
	 * schedules {@see self::CLEANUP_HOOK}; without this binding the event
	 * fired with no handler and the audit table grew unbounded.
	 *
	 * Every audit row is written by a listener registered here, never by the
	 * code that made the change: the writer fires a documented action and
	 * this class decides what is recorded. tests/test-audit-listener-pattern.php
	 * fails if a direct log() call appears anywhere else. Safe to call more
	 * than once (install runs before the plugin boots, and on activation).
	 *
	 * @since 1.2.2
	 *
	 * @return void
	 */
	public function init(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action(
			self::CLEANUP_HOOK,
			function (): void {
				$this->cleanup_expired();
			}
		);

		// One row per download of a digital product's file: the seller's proof the buyer received it.
		add_action(
			'wpss_file_downloaded',
			function ( string $scope, int $scope_id, array $record ): void {
				if ( 'service' !== $scope ) {
					return;
				}

				$this->log(
					'product.downloaded',
					'service',
					$scope_id,
					array(
						'action'   => 'download',
						'to_value' => (string) ( $record['name'] ?? '' ),
						'context'  => array( 'file_id' => (string) ( $record['id'] ?? '' ) ),
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_dispute_opened',
			function ( int $dispute_id, int $order_id, int $opened_by ): void {
				$this->log(
					'dispute.opened',
					'dispute',
					$dispute_id,
					array(
						'action'   => 'open',
						'to_value' => 'open',
						'context'  => array(
							'order_id'  => $order_id,
							'opened_by' => $opened_by,
						),
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_vendor_level_updated',
			function ( int $user_id, string $level ): void {
				$this->log(
					'vendor.level_changed',
					'vendor',
					$user_id,
					array(
						'action'   => 'level',
						'to_value' => $level,
					)
				);
			},
			10,
			2
		);

		add_action(
			'wpss_withdrawal_requested',
			function ( int $withdrawal_id, int $vendor_id, float $amount ): void {
				$this->log(
					'withdrawal.requested',
					'withdrawal',
					$withdrawal_id,
					array(
						'action'   => 'request',
						'to_value' => 'pending',
						'context'  => array(
							'vendor_id' => $vendor_id,
							'amount'    => $amount,
						),
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_withdrawal_processed',
			function ( int $withdrawal_id, string $status, object $withdrawal ): void {
				$events = array(
					'approved'  => 'withdrawal.approved',
					'rejected'  => 'withdrawal.rejected',
					'completed' => 'withdrawal.paid',
				);
				if ( ! isset( $events[ $status ] ) ) {
					return;
				}
				$this->log(
					$events[ $status ],
					'withdrawal',
					$withdrawal_id,
					array(
						'action'     => 'completed' === $status ? 'pay' : $status,
						'from_value' => (string) ( $withdrawal->previous_status ?? $withdrawal->status ?? '' ),
						'to_value'   => $status,
						'context'    => array(
							'vendor_id' => (int) ( $withdrawal->vendor_id ?? 0 ),
							'amount'    => (float) ( $withdrawal->amount ?? 0 ),
							'method'    => (string) ( $withdrawal->method ?? '' ),
						),
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_order_billing_revised',
			function ( int $order_id, array $before, array $after ): void {
				$changed = array_keys( array_diff_assoc( $after, $before ) + array_diff_assoc( $before, $after ) );
				$this->log(
					'order.billing_revised',
					'order',
					$order_id,
					array(
						// The fields only, never their values: the log outlives the buyer's personal data.
						'action'  => 'revise',
						'context' => array( 'fields' => $changed ),
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_order_paid',
			function ( int $order_id, string $transaction_id ): void {
				// No order, nothing to audit: test runs fired this with 0 and
				// left "order" rows with no ID behind (Basecamp 10337159668).
				if ( $order_id <= 0 ) {
					return;
				}

				$order = wpss_get_order( $order_id );
				$this->log(
					'order.paid',
					'order',
					$order_id,
					array(
						'action'     => 'pay',
						'from_value' => 'pending',
						'to_value'   => 'paid',
						'context'    => array(
							'gateway'        => (string) ( $order->payment_method ?? '' ),
							'transaction_id' => $transaction_id,
							'amount'         => (float) ( $order->total ?? 0 ),
							'currency'       => (string) ( $order->currency ?? '' ),
						),
					)
				);
			},
			10,
			2
		);

		add_action(
			'wpss_service_approved',
			function ( int $service_id, string $notes = '' ): void {
				$this->log(
					'service.approved',
					'service',
					$service_id,
					array(
						'action'   => 'approve',
						'to_value' => 'approved',
						'context'  => array( 'notes' => $notes ),
					)
				);
			},
			10,
			2
		);

		add_action(
			'wpss_service_rejected',
			function ( int $service_id, string $reason = '' ): void {
				$this->log(
					'service.rejected',
					'service',
					$service_id,
					array(
						'action'   => 'reject',
						'to_value' => 'rejected',
						'context'  => array( 'reason' => $reason ),
					)
				);
			},
			10,
			2
		);

		add_action(
			'update_option_wpss_commission',
			function ( $old_value, $new_value ): void {
				$from = (string) ( is_array( $old_value ) ? ( $old_value['commission_rate'] ?? '' ) : '' );
				$to   = (string) ( is_array( $new_value ) ? ( $new_value['commission_rate'] ?? '' ) : '' );
				if ( $from !== $to ) {
					$this->log(
						'commission.rate_changed',
						'settings',
						0,
						array(
							'action'     => 'update',
							'from_value' => $from,
							'to_value'   => $to,
							'context'    => array( 'scope' => 'global' ),
						)
					);
				}
			},
			10,
			2
		);

		$this->listen_orders();
		$this->listen_marketplace();
	}

	/**
	 * Order, refund, ledger and email events.
	 *
	 * @return void
	 */
	private function listen_orders(): void {
		add_action(
			'wpss_order_status_recorded',
			function ( int $order_id, string $old_status, string $new_status, string $note, int $actor_id, bool $is_forced ): void {
				$this->log(
					'order.status_change',
					'order',
					$order_id,
					array(
						'action'     => $is_forced ? 'force' : 'update',
						'from_value' => $old_status,
						'to_value'   => $new_status,
						'is_forced'  => $is_forced,
						'context'    => array( 'note' => $note ),
					)
				);
			},
			10,
			6
		);

		// The buyer's approval writes the phase's status itself, so it is recorded here.
		add_action(
			'wpss_milestone_approved',
			function ( int $milestone_id ): void {
				$this->log(
					'order.status_change',
					'order',
					$milestone_id,
					array(
						'action'     => 'update',
						'from_value' => 'pending_approval',
						'to_value'   => 'completed',
					)
				);
			}
		);

		// Priority 5: before OrderWorkflowManager reverses the earnings, so the row keeps what was unwound.
		add_action(
			'wpss_order_status_cancelled',
			function ( int $order_id, string $old_status = '' ): void {
				$order = wpss_get_order( $order_id );
				if ( ! $order ) {
					return;
				}
				$this->log(
					'order.cancel',
					'order',
					$order_id,
					array(
						'action'     => 'cancel',
						'from_value' => $old_status,
						'to_value'   => 'cancelled',
						'context'    => array(
							'vendor_id'       => (int) $order->vendor_id,
							'customer_id'     => (int) $order->customer_id,
							'vendor_earnings' => null === $order->vendor_earnings ? null : (float) $order->vendor_earnings,
							'order_total'     => (float) $order->total,
							'payment_status'  => (string) $order->payment_status,
						),
					)
				);
			},
			5,
			2
		);

		add_action(
			'wpss_order_earnings_reversal_failed',
			function ( int $order_id, int $vendor_id, float $amount ): void {
				$this->log(
					'order.earnings_reversal_failed',
					'order',
					$order_id,
					array(
						'action'  => 'rollback',
						'context' => array(
							'vendor_id' => $vendor_id,
							'amount'    => $amount,
						),
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_order_refund_recorded',
			function ( int $order_id, string $outcome, array $context, $order, bool $is_partial ): void {
				$data = array(
					'action'  => 'refund',
					'context' => $context,
				);
				if ( 'refunded' === $outcome ) {
					$data['from_value'] = (string) ( $order->payment_status ?? '' );
					$data['to_value']   = $is_partial ? 'paid' : 'refunded';
				}
				$events = array(
					'pending'  => 'order.refund_pending',
					'refunded' => 'order.refund',
					'failed'   => 'order.refund_failed',
				);
				if ( isset( $events[ $outcome ] ) ) {
					$this->log( $events[ $outcome ], 'order', $order_id, $data );
				}
			},
			10,
			5
		);

		add_action(
			'wpss_order_refund_marked_sent',
			function ( int $order_id, float $amount, $order ): void {
				$this->log(
					'order.refund',
					'order',
					$order_id,
					array(
						'action'  => 'refund',
						'context' => array(
							'gateway' => (string) ( $order->payment_method ?? '' ),
							'amount'  => $amount,
							'result'  => array(
								'success' => true,
								'manual'  => true,
								'message' => __( 'Marked as sent by admin.', 'wp-sell-services' ),
							),
						),
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_order_refund_unrecorded',
			function ( int $order_id, float $amount, string $status ): void {
				$this->log(
					'order.refund_unrecorded',
					'order',
					$order_id,
					array(
						'action'  => 'refund',
						'context' => array(
							'amount' => $amount,
							'status' => $status,
						),
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_pending_refund_assigned',
			function ( int $order_id, string $key, float $amount ): void {
				$this->log(
					'order.pending_refund_assigned',
					'order',
					$order_id,
					array(
						'action'  => 'refund',
						'context' => array(
							'key'    => $key,
							'amount' => $amount,
						),
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_order_repaired',
			function ( int $order_id, string $repair, string $from_total, string $to_total, array $details ): void {
				$this->log(
					'order.repair',
					'order',
					$order_id,
					array(
						'from_value' => $from_total,
						'to_value'   => $to_total,
						'context'    => array( 'repair' => $repair ) + $details,
					)
				);
			},
			10,
			5
		);

		add_action(
			'wpss_ledger_row_inserted',
			function ( int $row_id, int $user_id, float $amount, array $row ): void {
				$this->log(
					'ledger.insert',
					'ledger',
					$row_id,
					array(
						'action'   => (string) ( $row['type'] ?? '' ),
						'to_value' => (string) $amount,
						'context'  => array(
							'user_id'        => $user_id,
							'type'           => (string) ( $row['type'] ?? '' ),
							'amount'         => $amount,
							'reference_type' => (string) ( $row['reference_type'] ?? '' ),
							'reference_id'   => (int) ( $row['reference_id'] ?? 0 ),
							'description'    => (string) ( $row['description'] ?? '' ),
						),
					)
				);
			},
			10,
			4
		);

		add_action(
			'wpss_email_failed',
			function ( $error, string $type, bool $is_retry ): void {
				$data = $error instanceof \WP_Error ? (array) $error->get_error_data() : array();
				$this->log(
					'email.failed',
					'email',
					0,
					array(
						'action'  => $is_retry ? 'retry' : 'send',
						'context' => array(
							'recipient' => implode( ', ', (array) ( $data['to'] ?? array() ) ),
							'type'      => $type,
							'subject'   => (string) ( $data['subject'] ?? '' ),
							'error'     => $error instanceof \WP_Error ? $error->get_error_message() : '',
						),
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_duplicate_row_removed',
			function ( string $object_type, int $row_id, int $kept_id, array $row ): void {
				$events = array(
					'wallet_transaction' => 'ledger.duplicate_removed',
					'review'             => 'review.duplicate_removed',
				);
				$this->log(
					$events[ $object_type ] ?? $object_type . '.duplicate_removed',
					$object_type,
					$row_id,
					array(
						'action'  => 'delete',
						'context' => array( 'kept_id' => $kept_id ) + $row,
					)
				);
			},
			10,
			4
		);
	}

	/**
	 * Dispute, review, vendor, member and report events.
	 *
	 * @return void
	 */
	private function listen_marketplace(): void {
		add_action(
			'wpss_dispute_status_changed',
			function ( int $dispute_id, string $to, string $from, array $details = array() ): void {
				$this->log(
					'dispute.transition',
					'dispute',
					$dispute_id,
					array(
						'action'     => $to,
						'from_value' => $from,
						'to_value'   => $to,
						'context'    => $details,
					)
				);
			},
			10,
			4
		);

		add_action(
			'wpss_dispute_assigned',
			function ( int $dispute_id, int $admin_id, int $previous, int $order_id ): void {
				$this->log(
					'dispute.assign',
					'dispute',
					$dispute_id,
					array(
						'action'     => 'assign',
						'from_value' => $previous,
						'to_value'   => $admin_id,
						'context'    => array( 'order_id' => $order_id ),
					)
				);
			},
			10,
			4
		);

		add_action(
			'wpss_review_moderated',
			function ( int $review_id, string $new_status, string $old_status = '' ): void {
				$actions = array(
					'approved' => 'approve',
					'rejected' => 'reject',
				);
				$this->log(
					'review.' . $new_status,
					'review',
					$review_id,
					array(
						'action'     => $actions[ $new_status ] ?? 'unapprove',
						'from_value' => $old_status,
						'to_value'   => $new_status,
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_review_imported',
			function ( int $review_id, int $vendor_id, int $service_id, int $rating ): void {
				$this->log(
					'review.imported',
					'review',
					$review_id,
					array(
						'action'  => 'import',
						'context' => array(
							'vendor_id'  => $vendor_id,
							'service_id' => $service_id,
							'rating'     => $rating,
						),
					)
				);
			},
			10,
			4
		);

		add_action(
			'wpss_review_edited',
			function ( int $review_id, string $field, string $before, string $after ): void {
				$this->log(
					'review.edited',
					'review',
					$review_id,
					array(
						'action'     => 'edit',
						'from_value' => $before,
						'to_value'   => $after,
						'context'    => array( 'field' => $field ),
					)
				);
			},
			10,
			4
		);

		add_action(
			'wpss_review_deleted',
			function ( int $review_id, $review ): void {
				$this->log(
					'review.deleted',
					'review',
					$review_id,
					array(
						'action'  => 'delete',
						'context' => array(
							'vendor_id'   => (int) ( $review->vendor_id ?? 0 ),
							'customer_id' => (int) ( $review->customer_id ?? 0 ),
							'order_id'    => (int) ( $review->order_id ?? 0 ),
							'rating'      => (int) ( $review->rating ?? 0 ),
						),
					)
				);
			},
			10,
			2
		);

		add_action(
			'wpss_vendor_status_updated',
			function ( int $user_id, string $status, ?string $from = null, string $reason = '' ): void {
				if ( ! isset( VendorService::STATUS_EVENTS[ $status ] ) ) {
					return;
				}
				$this->log(
					VendorService::STATUS_EVENTS[ $status ],
					'vendor',
					$user_id,
					array(
						'action'     => $status,
						'from_value' => (string) $from,
						'to_value'   => $status,
						'context'    => '' !== $reason ? array( 'note' => $reason ) : array(),
					)
				);
			},
			10,
			4
		);

		add_action(
			'wpss_vendor_commission_rate_changed',
			function ( int $vendor_id, $old, $rate ): void {
				$this->log(
					'commission.rate_changed',
					'vendor',
					$vendor_id,
					array(
						'action'     => 'update',
						'from_value' => null === $old ? 'global' : (string) $old,
						'to_value'   => null === $rate ? 'global' : (string) $rate,
						'context'    => array( 'scope' => 'vendor' ),
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_vendor_migrated',
			function ( int $user_id ): void {
				$this->log(
					'vendor.migrated',
					'vendor',
					$user_id,
					array(
						'action'   => 'migrated',
						'to_value' => 'active',
					)
				);
			}
		);

		add_action(
			'wpss_vendor_role_removed',
			function ( int $user_id, array $roles ): void {
				$this->log(
					'vendor.role_removed',
					'user',
					$user_id,
					array(
						'from_value' => VendorService::ROLE,
						'to_value'   => implode( ',', $roles ),
					)
				);
			},
			10,
			2
		);

		add_action(
			'wpss_vendor_role_restored',
			function ( int $user_id, array $roles ): void {
				$this->log( 'vendor.role_restored', 'user', $user_id, array( 'to_value' => implode( ',', $roles ) ) );
			},
			10,
			2
		);

		add_action(
			'wpss_account_status_changed',
			function ( int $user_id, string $status, string $from = '' ): void {
				$this->log(
					'member.account_status',
					'user',
					$user_id,
					array(
						'action'     => $status,
						'from_value' => $from,
						'to_value'   => $status,
					)
				);
			},
			10,
			3
		);

		add_action(
			'wpss_report_resolved',
			function ( int $report_id, string $resolution ): void {
				$this->log(
					'report.resolve',
					'report',
					$report_id,
					array(
						'action'     => $resolution,
						'from_value' => 'open',
						'to_value'   => $resolution,
					)
				);
			},
			10,
			2
		);
	}

	/**
	 * Record an audit event.
	 *
	 * Captures `actor_id` / `actor_role` from the current WordPress user and
	 * request metadata (IP, user agent) from `$_SERVER`. The caller only
	 * needs to describe the event and object; everything else is derived.
	 *
	 * Soft-coupled to the caller: a DB failure is logged via `wpss_log()`
	 * but never thrown or returned as an error, so the triggering business
	 * operation (order status change, refund, etc.) is never blocked by an
	 * audit write failure.
	 *
	 * @since 1.1.0
	 *
	 * @param string               $event_type  Dot-separated identifier, e.g. `order.status_change`.
	 * @param string               $object_type Object slug, e.g. `order`, `proposal`, `dispute`.
	 * @param int                  $object_id   Primary key of the subject object.
	 * @param array<string, mixed> $data        {
	 *     Optional. Event-specific payload.
	 *
	 *     @type string              $action     Verb describing the event, e.g. `update`, `force`, `cancel`.
	 *     @type string|int|float    $from_value Previous value (cast to string on persist).
	 *     @type string|int|float    $to_value   New value (cast to string on persist).
	 *     @type bool                $is_forced  Whether the change bypassed the natural rules (e.g. admin override).
	 *     @type array<string, mixed> $context    Additional structured context persisted as JSON.
	 * }
	 * @return int The new audit row ID, or 0 on failure.
	 */
	public function log( string $event_type, string $object_type, int $object_id, array $data = array() ): int {
		global $wpdb;

		$actor_id   = (int) get_current_user_id();
		$actor_role = '';

		if ( $actor_id > 0 ) {
			$user = get_userdata( $actor_id );
			if ( $user instanceof \WP_User && ! empty( $user->roles ) ) {
				$actor_role = (string) reset( $user->roles );
			}
		}

		$context = isset( $data['context'] ) && is_array( $data['context'] )
			? $data['context']
			: array();

		// Merge in request metadata unless the caller supplied their own.
		if ( ! isset( $context['ip'] ) ) {
			$context['ip'] = wpss_client_ip();
		}
		if ( ! isset( $context['user_agent'] ) ) {
			$context['user_agent'] = $this->get_request_user_agent();
		}

		$row = array(
			'actor_id'    => $actor_id,
			'actor_role'  => $actor_role ?: null,
			'event_type'  => $event_type,
			'object_type' => $object_type,
			'object_id'   => $object_id,
			'action'      => isset( $data['action'] ) ? (string) $data['action'] : null,
			'from_value'  => isset( $data['from_value'] ) ? (string) $data['from_value'] : null,
			'to_value'    => isset( $data['to_value'] ) ? (string) $data['to_value'] : null,
			'is_forced'   => ! empty( $data['is_forced'] ) ? 1 : 0,
			'context'     => wp_json_encode( $context ),
			'created_at'  => current_time( 'mysql', true ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->insert(
			$this->table,
			$row,
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( false === $inserted ) {
			wpss_log(
				sprintf(
					'AuditLogService::log failed for %s/%d (%s): %s',
					$object_type,
					$object_id,
					$event_type,
					$wpdb->last_error
				),
				'error'
			);
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Query audit log rows with optional filters and pagination.
	 *
	 * Used by the REST controller and administrative views. All filter
	 * arguments are optional and prepared against the allowlist, never
	 * interpolated raw.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed> $args {
	 *     Optional. Query filters.
	 *
	 *     @type string $object_type Filter by object type.
	 *     @type int    $object_id   Filter by object ID (pair with object_type; IDs repeat across types).
	 *     @type int    $actor_id    Filter by actor ID.
	 *     @type string $event_type  Filter by event type.
	 *     @type bool   $is_forced   Return only forced (bypass) events if true.
	 *     @type string $from_date   ISO date/datetime lower bound (inclusive).
	 *     @type string $to_date     ISO date/datetime upper bound (inclusive).
	 *     @type int    $page        1-based page number (default 1).
	 *     @type int    $per_page    Rows per page, max 100 (default 20).
	 * }
	 * @return array{rows: array<int, object>, total: int, page: int, per_page: int}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page = min( 100, max( 1, (int) ( $args['per_page'] ?? 20 ) ) );
		$offset   = ( $page - 1 ) * $per_page;

		$where  = array( '1=1' );
		$values = array();

		if ( ! empty( $args['object_type'] ) ) {
			$where[]  = 'object_type = %s';
			$values[] = (string) $args['object_type'];
		}

		// Applied on its own: dropping it without object_type returned the whole log to a caller who asked for one object.
		if ( ! empty( $args['object_id'] ) ) {
			$where[]  = 'object_id = %d';
			$values[] = (int) $args['object_id'];
		}

		if ( ! empty( $args['actor_id'] ) ) {
			$where[]  = 'actor_id = %d';
			$values[] = (int) $args['actor_id'];
		}

		if ( ! empty( $args['event_type'] ) ) {
			$where[]  = 'event_type = %s';
			$values[] = (string) $args['event_type'];
		}

		if ( ! empty( $args['is_forced'] ) ) {
			$where[] = 'is_forced = 1';
		}

		// Bounds are the owner's calendar (site time); a bare date means the
		// whole day. created_at is UTC. A date-only to_date used to stop at
		// that day's midnight and drop the day itself.
		if ( ! empty( $args['from_date'] ) ) {
			$from     = (string) $args['from_date'];
			$where[]  = 'created_at >= %s';
			$values[] = (string) wpss_datetime_input_to_utc( 10 === strlen( $from ) ? $from . ' 00:00:00' : $from );
		}

		if ( ! empty( $args['to_date'] ) ) {
			$to       = (string) $args['to_date'];
			$where[]  = 'created_at <= %s';
			$values[] = (string) wpss_datetime_input_to_utc( 10 === strlen( $to ) ? $to . ' 23:59:59' : $to );
		}

		$where_sql = implode( ' AND ', $where );

		// Total count — separate query so pagination is accurate.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var(
			$values
				? $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table} WHERE {$where_sql}", $values )
				: "SELECT COUNT(*) FROM {$this->table} WHERE {$where_sql}"
		);

		$query_values   = $values;
		$query_values[] = $per_page;
		$query_values[] = $offset;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE {$where_sql} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
				$query_values
			)
		);

		return array(
			'rows'     => is_array( $rows ) ? $rows : array(),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Delete audit rows older than the configured retention period.
	 *
	 * Invoked by the `wpss_audit_log_cleanup` daily cron. A saved value of 0
	 * means "never delete" and is a no-op; an unsaved option keeps one year.
	 *
	 * @since 1.1.0
	 *
	 * @return int Number of rows deleted.
	 */
	public function cleanup_expired(): int {
		global $wpdb;

		$retention_days = (int) get_option( self::RETENTION_OPTION, self::RETENTION_DEFAULT );

		if ( $retention_days <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$this->table} WHERE created_at < %s",
				gmdate( 'Y-m-d H:i:s', time() - $retention_days * DAY_IN_SECONDS )
			)
		);

		return (int) $deleted;
	}


	/**
	 * Best-effort request user-agent extraction.
	 *
	 * Truncated to 255 characters so a pathological user agent cannot bloat
	 * the audit row.
	 *
	 * @return string
	 */
	private function get_request_user_agent(): string {
		if ( empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
			return '';
		}

		$ua = sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) );
		return substr( $ua, 0, 255 );
	}
}
