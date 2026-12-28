<?php
/**
 * Email Service
 *
 * Standalone email system with branded templates.
 * Works independently of WooCommerce while integrating with it when available.
 *
 * @package WPSellServices\Services
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Models\ServiceOrder;

/**
 * Handles all email sending with branded templates.
 *
 * @since 1.0.0
 */
class EmailService {

	/**
	 * Email types.
	 */
	public const TYPE_NEW_ORDER              = 'new_order';
	public const TYPE_REQUIREMENTS_SUBMITTED = 'requirements_submitted';
	public const TYPE_ORDER_IN_PROGRESS      = 'order_in_progress';
	public const TYPE_DELIVERY_READY         = 'delivery_ready';
	public const TYPE_ORDER_COMPLETED        = 'order_completed';
	public const TYPE_REVISION_REQUESTED     = 'revision_requested';
	public const TYPE_NEW_MESSAGE            = 'new_message';
	public const TYPE_ORDER_CANCELLED        = 'order_cancelled';
	public const TYPE_DISPUTE_OPENED         = 'dispute_opened';
	public const TYPE_REQUIREMENTS_REMINDER  = 'requirements_reminder';
	public const TYPE_SELLER_LEVEL_PROMOTION = 'seller_level_promotion';
	public const TYPE_CANCELLATION_REQUESTED = 'cancellation_requested';
	public const TYPE_WITHDRAWAL_REQUESTED   = 'withdrawal_requested';
	public const TYPE_WITHDRAWAL_AUTO        = 'withdrawal_auto';
	public const TYPE_VENDOR_CONTACT         = 'vendor_contact';
	public const TYPE_WITHDRAWAL_APPROVED    = 'withdrawal_approved';
	public const TYPE_WITHDRAWAL_COMPLETED   = 'withdrawal_completed';
	public const TYPE_WITHDRAWAL_REJECTED    = 'withdrawal_rejected';
	public const TYPE_PROPOSAL_SUBMITTED     = 'proposal_submitted';
	public const TYPE_PROPOSAL_ACCEPTED      = 'proposal_accepted';
	public const TYPE_PROPOSAL_REJECTED      = 'proposal_rejected';
	public const TYPE_DISPUTE_ESCALATED      = 'dispute_escalated';
	public const TYPE_ADMIN_FILING           = 'admin_filing';
	public const TYPE_MODERATION_APPROVED    = 'moderation_approved';
	public const TYPE_MODERATION_REJECTED    = 'moderation_rejected';
	public const TYPE_MODERATION_PENDING     = 'moderation_pending';
	public const TYPE_MODERATION_RESPONSE    = 'moderation_response';
	public const TYPE_TIP_RECEIVED           = 'tip_received';
	public const TYPE_REVIEW_RECEIVED        = 'review_received';
	public const TYPE_MILESTONE_PROPOSED     = 'milestone_proposed';
	public const TYPE_MILESTONE_PAID         = 'milestone_paid';
	public const TYPE_CONTRACT_PHASES        = 'contract_phases_proposed';
	public const TYPE_MILESTONE_SUBMITTED    = 'milestone_submitted';
	public const TYPE_MILESTONE_APPROVED     = 'milestone_approved';
	public const TYPE_MILESTONE_REVISION     = 'milestone_revision_requested';
	public const TYPE_EXTENSION_PROPOSED     = 'extension_proposed';
	public const TYPE_EXTENSION_APPROVED     = 'extension_approved';
	public const TYPE_EXTENSION_DECLINED     = 'extension_declined';
	public const TYPE_TEST_EMAIL             = 'test_email';

	/**
	 * Offline payment proof: submitted, verified, rejected.
	 *
	 * @since 1.6.0
	 * @var string
	 */
	public const TYPE_RECEIPT_SUBMITTED     = 'receipt_submitted';
	public const TYPE_CHARGEBACK_OPENED     = 'chargeback_opened';
	public const TYPE_RECEIPT_VERIFIED      = 'receipt_verified';
	public const TYPE_RECEIPT_REJECTED      = 'receipt_rejected';
	public const TYPE_CANCELLATION_DECLINED = 'cancellation_declined';

	/**
	 * A bank-transfer order was placed and is waiting for the money.
	 *
	 * @since 1.9.2
	 * @var string
	 */
	public const TYPE_OFFLINE_ORDER_PLACED = 'offline_order_placed';

	/**
	 * Vendor account decisions: approved, rejected, suspended.
	 *
	 * @since 1.7.1
	 * @var string
	 */
	public const TYPE_VENDOR_APPROVED  = 'vendor_approved';
	public const TYPE_VENDOR_REJECTED  = 'vendor_rejected';
	public const TYPE_VENDOR_SUSPENDED = 'vendor_suspended';

	/**
	 * Types that may be throttled to one mail per recipient per five minutes.
	 *
	 * Only conversational mail belongs here. The cooldown used to apply to
	 * every type and silently dropped the second New Order, the second
	 * withdrawal request and the second moderation decision inside the
	 * window (Basecamp #10264287886). Transactional mail is never throttled.
	 *
	 * @since 1.7.1
	 * @var string[]
	 */
	private const COOLDOWN_TYPES = array( self::TYPE_NEW_MESSAGE, self::TYPE_VENDOR_CONTACT );

	/**
	 * Hook a failed send is retried on, once, ten minutes later.
	 *
	 * @since 1.7.1
	 * @var string
	 */
	public const RETRY_HOOK = 'wpss_email_retry';

	/**
	 * Transient prefix for a scheduled job's mail payload.
	 *
	 * Action Scheduler drops (logs and returns 0 for) any action whose args
	 * encode to more than 8000 characters, so a job that carried the mail
	 * body itself was silently never queued for a long message.
	 */
	private const PAYLOAD_PREFIX = 'wpss_mail_job_';

	/**
	 * Type of the mail currently inside wp_mail(), for the failure listener.
	 *
	 * @var string
	 */
	private static string $sending_type = '';

	/**
	 * True while a scheduled retry is inside wp_mail(), so a second failure
	 * is logged but not re-queued.
	 *
	 * @var bool
	 */
	private static bool $retrying = false;

	/**
	 * This plugin's mail sent while a database transaction was open, held until it commits.
	 *
	 * @var array<int, array{email: array<string, mixed>, type: string}>
	 */
	private static array $held_mail = array();

	/**
	 * True between START TRANSACTION and its COMMIT or ROLLBACK.
	 *
	 * @var bool
	 */
	private static bool $in_transaction = false;

	/**
	 * True once a COMMIT was issued; the held mail goes out after it has run.
	 *
	 * @var bool
	 */
	private static bool $release_due = false;

	/**
	 * Orders whose vendor got the "Requirements Submitted" mail in this request.
	 *
	 * Submitting requirements starts the order, so the In Progress mail would
	 * reach the vendor a second time for the same event; it is skipped for them.
	 *
	 * @var array<int, true>
	 */
	private static array $requirements_mailed = array();


	/**
	 * Default email settings. Lazily initialized to avoid early __() calls.
	 *
	 * @var array|null
	 */
	private ?array $settings = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		// Settings are lazy-loaded to avoid calling __() before 'init'.
	}

	/**
	 * Get settings, initializing lazily.
	 *
	 * @return array
	 */
	private function settings(): array {
		if ( null === $this->settings ) {
			$this->settings = $this->get_email_settings();
		}

		return $this->settings;
	}

	/**
	 * Get email settings.
	 *
	 * @return array
	 */
	private function get_email_settings(): array {
		// The marketplace's own sender by default. A store that runs on WooCommerce
		// already set a sender in WooCommerce > Emails, so only that rail borrows
		// it; WooCommerce merely being installed beside a standalone marketplace
		// must not change who these mails come from.
		$from_name  = wpss_get_platform_name();
		$from_email = get_option( 'admin_email' );
		$base_color = '#4f46e5';
		$adapter    = wpss_get_active_adapter();

		if ( $adapter && 'woocommerce' === $adapter->get_id() && function_exists( 'WC' ) && WC()->mailer() ) {
			$from_name  = WC()->mailer()->get_from_name();
			$from_email = WC()->mailer()->get_from_address();
			$base_color = sanitize_hex_color( (string) get_option( 'woocommerce_email_base_color' ) ) ?: $base_color;
		}

		return array(
			'from_name'    => $from_name,
			'from_email'   => $from_email,
			'header_image' => '',
			'footer_text'  => sprintf(
				/* translators: %1$s: year, %2$s: platform name */
				__( '© %1$s %2$s. All rights reserved.', 'wp-sell-services' ),
				gmdate( 'Y' ),
				wpss_get_platform_name()
			),
			'base_color'   => $base_color,
			'bg_color'     => '#f7f7f7',
			'body_color'   => '#ffffff',
			'text_color'   => '#3c3c3c',
		);
	}

	/**
	 * Handle order status changes.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @return void
	 */
	public function handle_status_change( int $order_id, string $new_status, string $old_status ): void {

		$order = wpss_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// Sub-order platforms use dedicated email flows (tip_received,
		// extension_approved, milestone_*). Running the generic service-
		// order status emails here would tell both parties "Your order is
		// complete" when the buyer just paid an extension, a milestone,
		// or a tip — the message no longer matches what happened.
		$platform = $order->platform ?? '';
		if (
			\WPSellServices\Services\TippingService::ORDER_TYPE === $platform
			|| \WPSellServices\Services\ExtensionOrderService::ORDER_TYPE === $platform
			|| \WPSellServices\Services\MilestoneService::ORDER_TYPE === $platform
		) {
			return;
		}

		// A dispute handing the order back (ruling or withdrawal) is announced by
		// the dispute emails; the status emails would repeat an old event.
		if ( DisputeWorkflowManager::is_restoring_order( $order_id ) || OrderService::is_declining_cancellation( $order_id ) ) {
			return;
		}

		switch ( $new_status ) {
			case ServiceOrder::STATUS_PENDING_REQUIREMENTS:
				// Only payment makes this the new-order event; an admin moving a started order back is not one.
				if ( in_array( $old_status, array( ServiceOrder::STATUS_PENDING_PAYMENT, '' ), true ) ) {
					$this->send_new_order( $order );
				}
				break;

			case ServiceOrder::STATUS_IN_PROGRESS:
				// Paid straight into work (a digital product, or a service with no requirements to collect): this is
				// the new sale, so the buyer gets the receipt with its taxes and invoice and the vendor the new order.
				if ( in_array( $old_status, array( ServiceOrder::STATUS_PENDING_PAYMENT, '' ), true ) ) {
					$this->send_new_order( $order );
					break;
				}
				$this->send_order_in_progress( $order );
				break;

			case ServiceOrder::STATUS_COMPLETED:
				// A ruling for the vendor completes the order; "Dispute resolved" already says so.
				if ( ! DisputeWorkflowManager::is_resolving_order( $order_id ) ) {
					$this->send_order_completed( $order );
				}
				break;

			case ServiceOrder::STATUS_REVISION_REQUESTED:
				$this->send_revision_requested( $order );
				break;

			case ServiceOrder::STATUS_CANCELLATION_REQUESTED:
				$this->send_cancellation_requested( $order );
				break;

			// STATUS_CANCELLED is sent from handle_order_cancelled(), after the
			// refund has been attempted, so the email can say where the money is.

			case ServiceOrder::STATUS_DISPUTED:
				$this->send_dispute_opened( $order );
				break;
		}
	}

	// WooCommerce email deferral removed — WPSS always sends its own emails
	// regardless of WooCommerce state. This is a marketplace plugin with its
	// own email system; WC emails are for WC products, not for services.

	/**
	 * Send new order emails to vendor and buyer.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return bool
	 */
	public function send_new_order( ServiceOrder $order ): bool {
		$vendor   = get_user_by( 'id', $order->vendor_id );
		$customer = get_user_by( 'id', $order->customer_id );

		$service_title = wpss_get_order_title( $order );
		$is_digital    = wpss_order_delivers_instantly( $order );

		// Send to vendor.
		if ( $vendor ) {
			$subject = sprintf(
				$is_digital
					/* translators: %1$s: site name, %2$s: order number */
					? __( '[%1$s] New sale #%2$s', 'wp-sell-services' )
					/* translators: %1$s: site name, %2$s: order number */
					: __( '[%1$s] New service order #%2$s', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$order->order_number
			);

			$this->send(
				$vendor->user_email,
				$subject,
				self::TYPE_NEW_ORDER,
				array(
					'order'          => $order,
					'recipient'      => $vendor,
					'email_heading'  => $is_digital ? __( 'New sale!', 'wp-sell-services' ) : __( 'New order received!', 'wp-sell-services' ),
					'service_title'  => $service_title,
					'customer_name'  => $this->get_customer_name( $order->customer_id ),
					'is_customer'    => false,
					'is_digital'     => $is_digital,
					'reply_to_email' => $customer ? $customer->user_email : '',
					'reply_to_name'  => $customer ? $customer->display_name : '',
				)
			);
		}

		// Send order confirmation to buyer.
		if ( $customer ) {
			$subject = sprintf(
				/* translators: %1$s: site name, %2$s: order number */
				__( '[%1$s] Order confirmed #%2$s', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$order->order_number
			);

			$this->send(
				$customer->user_email,
				$subject,
				self::TYPE_NEW_ORDER,
				array(
					'order'          => $order,
					'recipient'      => $customer,
					'email_heading'  => $is_digital ? __( 'Your download is ready', 'wp-sell-services' ) : __( 'Order confirmed!', 'wp-sell-services' ),
					'service_title'  => $service_title,
					'vendor_name'    => $this->get_vendor_name( $order->vendor_id ),
					'is_customer'    => true,
					'is_digital'     => $is_digital,
					'reply_to_email' => $vendor ? $vendor->user_email : '',
					'reply_to_name'  => $vendor ? $vendor->display_name : '',
				)
			);
		}

		return true;
	}

	/**
	 * Tell everyone a bank-transfer order was placed and is waiting for payment.
	 *
	 * The buyer gets the instructions for the method they chose (the same block the checkout screen shows), the admin
	 * gets the order to watch for, and the seller hears it exists but is not asked to start: work begins once the
	 * payment is confirmed, which sends the usual new-order email.
	 *
	 * @since 1.9.2
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public function send_offline_order_placed( int $order_id ): bool {
		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		// Once per order: the pay-an-existing-order request can be repeated, and each repeat would mail three people.
		// One conditional UPDATE claims the send, so two requests at once mail once, and it sets
		// only this key, so it never writes back a stale copy of the rest of the order's meta.
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}wpss_orders
				SET meta = JSON_SET( CASE WHEN meta IS NULL OR meta IN ('', '[]') THEN '{}' ELSE meta END, '$.offline_placed_emailed', true )
				WHERE id = %d
				AND ( meta IS NULL OR meta IN ('', '[]') OR JSON_EXTRACT( meta, '$.offline_placed_emailed' ) IS NULL )",
				$order_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// 0 rows: already sent. A query error (unreadable meta) still sends: the buyer needs the payment details.
		if ( 0 === $claimed ) {
			return false;
		}

		$buyer  = get_user_by( 'id', $order->customer_id );
		$vendor = get_user_by( 'id', $order->vendor_id );
		$admin  = (string) apply_filters( 'wpss_admin_notification_email', get_option( 'admin_email' ) );
		$title  = wpss_get_order_title( $order );
		$total  = wpss_format_price( (float) $order->total, (string) $order->currency );
		$sent   = false;
		// A tip pays for work already done: nothing "starts" when it is paid (Basecamp 10589158634).
		$is_tip = \WPSellServices\Models\ServiceOrder::SUB_ORDER_TYPE_TIP === (string) ( $order->platform ?? '' );

		$offline    = new \WPSellServices\Integrations\Gateways\OfflineGateway();
		$how_to_pay = $offline->has_instructions( $order );

		if ( $buyer ) {
			$sent = $this->send(
				$buyer->user_email,
				sprintf(
					$how_to_pay
						/* translators: 1: site name, 2: order number */
						? __( '[%1$s] Order #%2$s: how to pay', 'wp-sell-services' )
						/* translators: 1: site name, 2: order number */
						: __( '[%1$s] Order #%2$s is waiting for payment', 'wp-sell-services' ),
					wpss_get_platform_name(),
					$order->order_number
				),
				self::TYPE_OFFLINE_ORDER_PLACED,
				array(
					'recipient'     => $buyer,
					'email_heading' => $is_tip ? __( 'Your tip is waiting for payment', 'wp-sell-services' ) : __( 'Your order is waiting for payment', 'wp-sell-services' ),
					'content'       => sprintf(
						$is_tip
							/* translators: 1: total, 2: service title */
							? __( 'Your tip of %2$s on %1$s is waiting for your payment. The vendor is credited once it is confirmed.', 'wp-sell-services' )
							/* translators: 1: service title, 2: total */
							: __( 'We have your order for %1$s (%2$s). It starts as soon as your payment is confirmed.', 'wp-sell-services' ),
						esc_html( $title ),
						esc_html( $total )
					) . ( $how_to_pay ? ' ' . esc_html__( 'Pay using the details below.', 'wp-sell-services' ) : '' ) . $offline->render_buyer_instructions( $order_id ),
					'button_url'    => wpss_get_order_url( $order_id ),
					'button_text'   => __( 'View your order', 'wp-sell-services' ),
					'order'         => $order,
				)
			);
		}

		$note = sprintf(
			$is_tip
				/* translators: 1: order number, 2: service title, 3: total */
				? __( 'Tip #%1$s on %2$s (%3$s) was sent with offline payment and is waiting for payment. The vendor is credited once the payment is marked as received.', 'wp-sell-services' )
				/* translators: 1: order number, 2: service title, 3: total */
				: __( 'Order #%1$s for %2$s (%3$s) was placed with offline payment and is waiting for payment. It starts once the payment is marked as received.', 'wp-sell-services' ),
			esc_html( $order->order_number ),
			esc_html( $title ),
			esc_html( $total )
		);

		$sent = $this->send(
			$admin,
			sprintf(
				/* translators: 1: site name, 2: order number */
				__( '[%1$s] Order #%2$s is waiting for payment', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$order->order_number
			),
			self::TYPE_OFFLINE_ORDER_PLACED,
			array(
				'recipient'     => get_user_by( 'email', $admin ) ?: null,
				'email_heading' => $is_tip ? __( 'An offline-payment tip is waiting for payment', 'wp-sell-services' ) : __( 'An offline-payment order is waiting for payment', 'wp-sell-services' ),
				'content'       => $note . ( $how_to_pay ? '' : '<p><strong>' . $offline::owner_must_write_text() . '</strong></p>' ),
				'button_url'    => admin_url( 'admin.php?page=wpss-orders&action=view&order_id=' . $order_id ),
				'button_text'   => __( 'Open the order', 'wp-sell-services' ),
				'order'         => $order,
			)
		) || $sent;

		// A solo owner is both the admin and the seller: the admin email above already told them.
		if ( $vendor && 0 !== strcasecmp( (string) $vendor->user_email, $admin ) ) {
			$sent = $this->send(
				$vendor->user_email,
				sprintf(
					/* translators: 1: site name, 2: order number */
					__( '[%1$s] Order #%2$s is waiting for the buyer\'s payment', 'wp-sell-services' ),
					wpss_get_platform_name(),
					$order->order_number
				),
				self::TYPE_OFFLINE_ORDER_PLACED,
				array(
					'recipient'     => $vendor,
					'email_heading' => $is_tip ? __( 'A tip is waiting for payment', 'wp-sell-services' ) : __( 'A new order is waiting for payment', 'wp-sell-services' ),
					'content'       => $is_tip
						? sprintf(
							/* translators: 1: order number, 2: service title, 3: total */
							__( 'Tip #%1$s on %2$s (%3$s) was sent with offline payment and is waiting for payment. You do not need to do anything; we will email you when it is credited to you.', 'wp-sell-services' ),
							esc_html( $order->order_number ),
							esc_html( $title ),
							esc_html( $total )
						)
						: $note . ' ' . __( 'You do not need to do anything yet; we will email you when work can start.', 'wp-sell-services' ),
					'button_url'    => wpss_get_order_url( $order_id ),
					'button_text'   => __( 'View order', 'wp-sell-services' ),
					'order'         => $order,
				)
			) || $sent;
		}

		return $sent;
	}

	/**
	 * Send requirements submitted email to vendor.
	 *
	 * @param int   $order_id    Order ID.
	 * @param array $field_data  Field data.
	 * @param array $attachments Attachments.
	 * @return bool
	 */
	public function send_requirements_submitted( int $order_id, array $field_data, array $attachments ): bool {
		$order = wpss_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		$vendor = get_user_by( 'id', $order->vendor_id );
		if ( ! $vendor ) {
			return false;
		}

		$subject = sprintf(
			$order->is_request_order()
				/* translators: %1$s: site name, %2$s: order number */
				? __( '[%1$s] Brief confirmed - Order #%2$s', 'wp-sell-services' )
				/* translators: %1$s: site name, %2$s: order number */
				: __( '[%1$s] Requirements submitted - Order #%2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$order->order_number
		);

		$customer = get_user_by( 'id', $order->customer_id );

		$template_vars = array(
			'order'           => $order,
			'recipient'       => $vendor,
			'email_heading'   => $order->is_request_order() ? __( 'Brief confirmed', 'wp-sell-services' ) : __( 'Requirements received', 'wp-sell-services' ),
			'field_data'      => $field_data,
			'has_attachments' => ! empty( $attachments ),
			'reply_to_email'  => $customer ? $customer->user_email : '',
			'reply_to_name'   => $customer ? $customer->display_name : '',
		);

		$sent = $this->send( $vendor->user_email, $subject, self::TYPE_REQUIREMENTS_SUBMITTED, $template_vars );

		if ( $sent ) {
			self::$requirements_mailed[ $order_id ] = true;
		}

		return $sent;
	}

	/**
	 * Send order in progress emails to customer and vendor.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return bool
	 */
	public function send_order_in_progress( ServiceOrder $order ): bool {
		$customer = get_user_by( 'id', $order->customer_id );
		$vendor   = get_user_by( 'id', $order->vendor_id );

		$subject = sprintf(
			/* translators: %1$s: site name, %2$s: order number */
			__( '[%1$s] Order #%2$s is Now In Progress', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$order->order_number
		);

		// Send to customer.
		if ( $customer ) {
			$this->send(
				$customer->user_email,
				$subject,
				self::TYPE_ORDER_IN_PROGRESS,
				array(
					'order'          => $order,
					'recipient'      => $customer,
					'email_heading'  => __( 'Your order is in progress', 'wp-sell-services' ),
					'vendor_name'    => $this->get_vendor_name( $order->vendor_id ),
					'is_customer'    => true,
					'customer_name'  => $this->get_customer_name( $order->customer_id ),
					'reply_to_email' => $vendor ? $vendor->user_email : '',
					'reply_to_name'  => $vendor ? $vendor->display_name : '',
				)
			);
		}

		// Send to vendor (requirements received, start working), unless the
		// Requirements Submitted mail already told them in this request.
		if ( $vendor && empty( self::$requirements_mailed[ (int) $order->id ] ) ) {
			$this->send(
				$vendor->user_email,
				$subject,
				self::TYPE_ORDER_IN_PROGRESS,
				array(
					'order'         => $order,
					'recipient'     => $vendor,
					'email_heading' => wpss_order_needs_requirements( $order )
						? ( $order->is_request_order() ? __( 'Brief confirmed - Start working', 'wp-sell-services' ) : __( 'Requirements received - Start working', 'wp-sell-services' ) )
						: __( 'New order - Start working', 'wp-sell-services' ),
					'customer_name' => $this->get_customer_name( $order->customer_id ),
					'is_customer'   => false,
				)
			);
		}

		return true;
	}

	/**
	 * Send delivery ready email to customer.
	 *
	 * @param int $delivery_id Delivery ID.
	 * @param int $order_id    Order ID.
	 * @return bool
	 */
	public function send_delivery_ready( int $delivery_id, int $order_id ): bool {
		// The automatic hand-over of a digital product: the receipt already said the download is ready.
		if ( wpss_is_instant_delivery( $order_id ) ) {
			return true;
		}

		$order = wpss_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		$customer = get_user_by( 'id', $order->customer_id );
		if ( ! $customer ) {
			return false;
		}

		$subject = sprintf(
			/* translators: %1$s: site name, %2$s: order number */
			__( '[%1$s] Delivery ready - Order #%2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$order->order_number
		);

		$vendor = get_user_by( 'id', $order->vendor_id );

		$template_vars = array(
			'order'          => $order,
			'recipient'      => $customer,
			'email_heading'  => __( 'Your delivery is ready!', 'wp-sell-services' ),
			'vendor_name'    => $this->get_vendor_name( $order->vendor_id ),
			'reply_to_email' => $vendor ? $vendor->user_email : '',
			'reply_to_name'  => $vendor ? $vendor->display_name : '',
		);

		return $this->send( $customer->user_email, $subject, self::TYPE_DELIVERY_READY, $template_vars );
	}

	/**
	 * Send a tip-received notification to the vendor.
	 *
	 * Called from NotificationService on the `wpss_tip_sent` action once a
	 * tip order has been paid and the vendor wallet has been credited.
	 * Renders the `tip-received.php` email template and delivers via the
	 * shared {@see self::send()} rate-limit / template pipeline.
	 *
	 * @param ServiceOrder $tip_order   The tip sub-order row (platform='tip').
	 * @param float        $gross       Amount the buyer paid.
	 * @param float        $net_vendor  Amount credited to the vendor after platform commission.
	 * @param string       $note        Optional buyer message (tip note).
	 * @return bool Whether the mail was handed off to WordPress.
	 */
	/**
	 * Send a "You received a review" email to the vendor.
	 *
	 * Fired by Plugin.php on the wpss_review_created action. Surfaces the
	 * star rating, written review, and a deep link to the public review on
	 * the service page so the vendor can read + reply.
	 *
	 * CB4 from the 1.1 order-flow audit.
	 *
	 * @since 1.1.0
	 * @param int    $review_id Review row id from wp_wpss_reviews.
	 * @param int    $vendor_id Vendor user id (recipient).
	 * @param int    $rating    Star rating 1-5.
	 * @param string $comment   Buyer's written review (may be empty).
	 * @param string $buyer_name Buyer's display name.
	 * @param int    $service_id Linked service post id (for deep link).
	 * @return bool
	 */
	public function send_review_received( int $review_id, int $vendor_id, int $rating, string $comment, string $buyer_name, int $service_id ): bool {
		unset( $review_id ); // currently unused but kept in signature for future deep-link routing.
		$vendor = get_user_by( 'id', $vendor_id );
		if ( ! $vendor ) {
			return false;
		}

		$service       = $service_id ? get_post( $service_id ) : null;
		$service_title = $service ? $service->post_title : __( 'your service', 'wp-sell-services' );
		$service_url   = $service ? get_permalink( $service ) : '';

		$subject = sprintf(
			/* translators: 1: site name, 2: stars, 3: buyer name */
			__( '[%1$s] %2$s review from %3$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			str_repeat( '★', max( 1, min( 5, $rating ) ) ),
			$buyer_name
		);

		return $this->send(
			$vendor->user_email,
			$subject,
			self::TYPE_REVIEW_RECEIVED,
			array(
				'recipient'     => $vendor,
				'email_heading' => __( 'You received a new review', 'wp-sell-services' ),
				'vendor_name'   => $vendor->display_name,
				'buyer_name'    => $buyer_name,
				'rating'        => $rating,
				'comment'       => $comment,
				'service_title' => $service_title,
				'service_url'   => $service_url,
			)
		);
	}

	/**
	 * Notify the vendor that a tip sub-order has been paid.
	 *
	 * Sends a single email summarising the gross amount paid by the buyer,
	 * the net amount credited to the vendor wallet (after platform fee), and
	 * the optional buyer note. Used by the tipping flow once `wpss_order_paid`
	 * fires for a `tip` platform sub-order.
	 *
	 * @param ServiceOrder $tip_order  The paid tip sub-order.
	 * @param float        $gross      Amount the buyer paid (display).
	 * @param float        $net_vendor Amount credited to the vendor wallet.
	 * @param string       $note       Optional buyer note shown to the vendor.
	 * @return bool True if the email was queued, false on missing vendor.
	 */
	public function send_tip_received( ServiceOrder $tip_order, float $gross, float $net_vendor, string $note = '' ): bool {
		$vendor = get_user_by( 'id', $tip_order->vendor_id );
		if ( ! $vendor ) {
			return false;
		}

		$customer     = get_user_by( 'id', $tip_order->customer_id );
		$buyer_name   = wpss_get_member_display_name( (int) ( $customer->ID ?? 0 ), __( 'A buyer', 'wp-sell-services' ) );
		$parent_id    = (int) ( $tip_order->platform_order_id ?? 0 );
		$parent_order = $parent_id ? wpss_get_order( $parent_id ) : null;

		$subject = sprintf(
			/* translators: 1: site name, 2: buyer name */
			__( '[%1$s] You received a tip from %2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$buyer_name
		);

		return $this->send(
			$vendor->user_email,
			$subject,
			self::TYPE_TIP_RECEIVED,
			array(
				'tip_order'      => $tip_order,
				'parent_order'   => $parent_order,
				'recipient'      => $vendor,
				'email_heading'  => __( 'You received a tip!', 'wp-sell-services' ),
				'vendor_name'    => $vendor->display_name,
				'customer_name'  => $buyer_name,
				'gross_amount'   => $gross,
				'net_amount'     => $net_vendor,
				'currency'       => $tip_order->currency ?? wpss_get_currency(),
				'tip_note'       => $note,
				'reply_to_email' => $customer ? $customer->user_email : '',
				'reply_to_name'  => $customer ? $customer->display_name : '',
			)
		);
	}

	/**
	 * Tell the site owner a buyer has sent proof of an offline payment.
	 *
	 * Goes to the admin notification address, not the vendor: releasing an
	 * offline payment is the marketplace's decision, and a vendor cannot verify
	 * money that lands in someone else's bank account.
	 *
	 * @since 1.6.0
	 *
	 * @param int $receipt_id Receipt ID.
	 * @param int $order_id   Order ID.
	 * @return bool
	 */
	public function send_receipt_submitted( int $receipt_id, int $order_id ): bool {
		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		$to = (string) apply_filters( 'wpss_admin_notification_email', get_option( 'admin_email' ) );

		return $this->send(
			$to,
			sprintf(
				/* translators: 1: site name, 2: order number */
				__( '[%1$s] Payment proof submitted for order #%2$s', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$order->order_number
			),
			self::TYPE_RECEIPT_SUBMITTED,
			array(
				'recipient'     => get_user_by( 'email', $to ) ?: null,
				'email_heading' => __( 'Payment proof is waiting for review', 'wp-sell-services' ),
				'content'       => sprintf(
					/* translators: %s: order number */
					__( 'A buyer has uploaded proof of payment for order #%s. Review it and approve or reject the payment.', 'wp-sell-services' ),
					$order->order_number
				),
				'button_url'    => admin_url( 'admin.php?page=wpss-orders&action=view&order_id=' . $order_id ),
				'button_text'   => __( 'Review the receipt', 'wp-sell-services' ),
				'receipt_id'    => $receipt_id,
				'order'         => $order,
			)
		);
	}

	/**
	 * Tell the site owner a bank chargeback was opened on a payment.
	 *
	 * Goes to the dispute contact (the site admin when none is set), never the vendor: the owner
	 * answers the bank from the gateway dashboard, and the vendor hears only if it is lost, through the
	 * refund (Basecamp 10553225092). Switched by the "Dispute opened" email setting.
	 *
	 * @since 2.0.0
	 *
	 * @param string               $dispute_id Provider dispute id.
	 * @param int[]                $order_ids  Orders the disputed payment paid for.
	 * @param array<string, mixed> $record gateway, amount, currency, due_by (UTC).
	 * @return bool
	 */
	public function send_chargeback_opened( string $dispute_id, array $order_ids, array $record ): bool {
		$orders = array_values( array_filter( array_map( 'wpss_get_order', array_map( 'intval', $order_ids ) ) ) );

		if ( ! $orders ) {
			return false;
		}

		$to = (string) apply_filters(
			'wpss_admin_filing_recipient',
			get_option( 'wpss_dispute_admin_email' ) ?: get_option( 'admin_email' ),
			'chargeback',
			(int) $orders[0]->id
		);

		if ( ! is_email( $to ) ) {
			return false;
		}

		$recipient = get_user_by( 'email', $to ) ?: null;
		$gateways  = wpss()->get_payment_gateways();
		$gateway   = (string) ( $record['gateway'] ?? '' );
		$label     = isset( $gateways[ $gateway ] ) ? $gateways[ $gateway ]->get_name() : ucfirst( $gateway );
		$numbers   = implode( ', ', array_map( static fn( $o ): string => '#' . $o->order_number, $orders ) );
		$content   = sprintf(
			/* translators: 1: payment provider, e.g. Stripe, 2: amount with currency, 3: order numbers */
			__( 'A buyer\'s bank has opened a chargeback at %1$s for %2$s on order %3$s. Nothing has moved yet: the order and the vendor\'s earnings stay as they are while the dispute is open. Answer it with your evidence from your %1$s dashboard.', 'wp-sell-services' ),
			$label,
			wpss_format_price( (float) ( $record['amount'] ?? 0 ), (string) ( $record['currency'] ?? '' ) ),
			$numbers
		);

		if ( ! empty( $record['due_by'] ) ) {
			$content .= ' ' . sprintf(
				/* translators: %s: date */
				__( 'Evidence is due by %s.', 'wp-sell-services' ),
				wpss_date_label( (string) $record['due_by'], '—', null, $recipient ? (int) $recipient->ID : 0 )
			);
		}

		return $this->send(
			$to,
			sprintf(
				/* translators: 1: site name, 2: order numbers */
				__( '[%1$s] Chargeback opened on order %2$s', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$numbers
			),
			self::TYPE_CHARGEBACK_OPENED,
			array(
				'recipient'     => $recipient,
				'email_heading' => __( 'A chargeback was opened', 'wp-sell-services' ),
				'content'       => $content,
				'button_url'    => admin_url( 'admin.php?page=wpss-orders&action=view&order_id=' . (int) $orders[0]->id ),
				'button_text'   => __( 'View the order', 'wp-sell-services' ),
				'order'         => $orders[0],
				'dispute_id'    => $dispute_id,
			)
		);
	}

	/**
	 * Tell the buyer their payment was accepted.
	 *
	 * @since 1.6.0
	 *
	 * @param int $receipt_id Receipt ID.
	 * @param int $order_id   Order ID.
	 * @return bool
	 */
	public function send_receipt_verified( int $receipt_id, int $order_id ): bool {
		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		$buyer = get_user_by( 'id', (int) $order->customer_id );

		if ( ! $buyer ) {
			return false;
		}

		return $this->send(
			$buyer->user_email,
			sprintf(
				/* translators: 1: site name, 2: order number */
				__( '[%1$s] Payment confirmed for order #%2$s', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$order->order_number
			),
			self::TYPE_RECEIPT_VERIFIED,
			array(
				'recipient'     => $buyer,
				'email_heading' => __( 'Your payment has been confirmed', 'wp-sell-services' ),
				'content'       => sprintf(
					/* translators: %s: order number */
					__( 'We have checked your receipt and confirmed payment for order #%s. Your order is now underway.', 'wp-sell-services' ),
					$order->order_number
				),
				'button_url'    => wpss_get_order_url( $order_id ),
				'button_text'   => __( 'View your order', 'wp-sell-services' ),
				'receipt_id'    => $receipt_id,
				'order'         => $order,
			)
		);
	}

	/**
	 * Tell the buyer their proof was not accepted, and why.
	 *
	 * The reason is the whole point of this email - without it the buyer sends
	 * back the same unreadable screenshot.
	 *
	 * @since 1.6.0
	 *
	 * @param int    $receipt_id Receipt ID.
	 * @param int    $order_id   Order ID.
	 * @param string $reason     Admin note.
	 * @return bool
	 */
	public function send_receipt_rejected( int $receipt_id, int $order_id, string $reason = '' ): bool {
		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		$buyer = get_user_by( 'id', (int) $order->customer_id );

		if ( ! $buyer ) {
			return false;
		}

		$content = sprintf(
			/* translators: %s: order number */
			__( 'We could not confirm your payment for order #%s from the receipt you sent.', 'wp-sell-services' ),
			$order->order_number
		);

		if ( '' !== $reason ) {
			$content .= '</p><p>' . esc_html( $reason );
		}

		$content .= '</p><p>' . esc_html__( 'Please upload a clearer copy from your order page.', 'wp-sell-services' );

		return $this->send(
			$buyer->user_email,
			sprintf(
				/* translators: 1: site name, 2: order number */
				__( '[%1$s] We need a clearer receipt for order #%2$s', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$order->order_number
			),
			self::TYPE_RECEIPT_REJECTED,
			array(
				'recipient'     => $buyer,
				'email_heading' => __( 'We could not confirm your payment', 'wp-sell-services' ),
				'content'       => $content,
				'button_url'    => wpss_get_order_url( $order_id ),
				'button_text'   => __( 'Upload a new receipt', 'wp-sell-services' ),
				'receipt_id'    => $receipt_id,
				'order'         => $order,
			)
		);
	}

	/**
	 * Send a milestone-proposed email to the buyer.
	 *
	 * Called from {@see \WPSellServices\Core\Plugin::define_notification_hooks()}
	 * on `wpss_milestone_proposed`. Includes the phase title + deliverables
	 * + an Accept & Pay deep link so the buyer can move forward in one click.
	 *
	 * @param ServiceOrder $milestone Milestone sub-order row.
	 * @return bool
	 */
	public function send_milestone_proposed( ServiceOrder $milestone ): bool {
		$buyer = get_user_by( 'id', $milestone->customer_id );
		if ( ! $buyer ) {
			return false;
		}

		$vendor       = get_user_by( 'id', $milestone->vendor_id );
		$vendor_name  = wpss_get_member_display_name( (int) ( $vendor->ID ?? 0 ), __( 'Your vendor', 'wp-sell-services' ) );
		$parent_id    = (int) ( $milestone->platform_order_id ?? 0 );
		$parent_order = $parent_id ? wpss_get_order( $parent_id ) : null;
		$meta         = $this->decode_order_meta( $milestone );

		$pay_url = wpss_ensure_pay_order( (int) $milestone->id );

		$subject = sprintf(
			/* translators: 1: site name, 2: phase title */
			__( '[%1$s] Milestone proposed: %2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			(string) ( $meta['title'] ?? __( 'New phase', 'wp-sell-services' ) )
		);

		return $this->send(
			$buyer->user_email,
			$subject,
			self::TYPE_MILESTONE_PROPOSED,
			array(
				'milestone'     => $milestone,
				'parent_order'  => $parent_order,
				'recipient'     => $buyer,
				'email_heading' => __( 'Milestone proposed', 'wp-sell-services' ),
				'buyer_name'    => $buyer->display_name,
				'vendor_name'   => $vendor_name,
				'phase_title'   => (string) ( $meta['title'] ?? '' ),
				'description'   => (string) ( $meta['description'] ?? ( $milestone->vendor_notes ?? '' ) ),
				'deliverables'  => (string) ( $meta['deliverables'] ?? '' ),
				'amount'        => (float) $milestone->total,
				'currency'      => $milestone->currency ?? wpss_get_currency(),
				'pay_url'       => $pay_url,
			)
		);
	}

	/**
	 * Tell the buyer an accepted phased proposal is set up: every phase, the total, and where to pay first.
	 *
	 * One email for the contract, however many phases it has. A phase the seller proposes later on its own still
	 * goes through send_milestone_proposed().
	 *
	 * @since 1.9.2
	 *
	 * @param int   $order_id      Parent order ID.
	 * @param int[] $milestone_ids Phase order IDs, in plan order.
	 * @return bool
	 */
	public function send_contract_phases_proposed( int $order_id, array $milestone_ids ): bool {
		$parent = wpss_get_order( $order_id );
		$buyer  = $parent ? get_user_by( 'id', (int) $parent->customer_id ) : false;

		if ( ! $buyer || empty( $milestone_ids ) ) {
			return false;
		}

		$vendor   = get_user_by( 'id', (int) $parent->vendor_id );
		$currency = (string) ( $parent->currency ?: wpss_get_currency() );
		$rows     = '';
		$total    = 0.0;

		foreach ( $milestone_ids as $index => $milestone_id ) {
			$phase = wpss_get_order( (int) $milestone_id );
			if ( ! $phase ) {
				continue;
			}
			$total += (float) $phase->total;
			$rows  .= sprintf(
				'<tr><td style="padding:8px 12px;border-bottom:1px solid #e5e5e5;">%1$d. %2$s</td><td style="padding:8px 12px;border-bottom:1px solid #e5e5e5;text-align:right;">%3$s</td></tr>',
				$index + 1,
				esc_html( (string) ( ( (array) $phase->meta )['title'] ?? __( 'Phase', 'wp-sell-services' ) ) ),
				esc_html( wpss_format_price( (float) $phase->total, $currency ) )
			);
		}

		$content = sprintf(
			/* translators: 1: vendor name, 2: number of phases, 3: contract total */
			_n( 'Your project with %1$s has %2$d phase, %3$s in total.', 'Your project with %1$s has %2$d phases, %3$s in total. You pay one phase at a time, in this order.', count( $milestone_ids ), 'wp-sell-services' ),
			esc_html( wpss_get_member_display_name( (int) ( $vendor->ID ?? 0 ), __( 'Your vendor', 'wp-sell-services' ) ) ),
			count( $milestone_ids ),
			esc_html( wpss_format_price( $total, $currency ) )
		) . '</p><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;background:#f9f9f9;border-radius:4px;font-size:16px;color:#3c3c3c;">' . $rows . '</table><p style="margin:16px 0 0 0;font-size:16px;color:#3c3c3c;line-height:1.6;">'
			. __( 'Pay the first phase to start the work.', 'wp-sell-services' );

		return $this->send(
			$buyer->user_email,
			sprintf(
				/* translators: 1: site name, 2: order number */
				__( '[%1$s] Your project plan for order #%2$s', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$parent->order_number
			),
			self::TYPE_CONTRACT_PHASES,
			array(
				'recipient'     => $buyer,
				'email_heading' => __( 'Your project is planned', 'wp-sell-services' ),
				'content'       => $content,
				'button_url'    => wpss_ensure_pay_order( (int) $milestone_ids[0] ),
				'button_text'   => __( 'Pay the first phase', 'wp-sell-services' ),
				'order'         => $parent,
			)
		);
	}

	/**
	 * Send a milestone-paid email to the vendor.
	 *
	 * Fired once the buyer's payment has cleared. Tells the vendor the
	 * milestone is in their wallet (net of commission) and that they can
	 * now start work and submit the delivery.
	 *
	 * @param ServiceOrder $milestone Milestone sub-order row.
	 * @param float        $gross     Amount the buyer paid.
	 * @param float        $net       Amount credited to vendor (post-commission).
	 * @return bool
	 */
	public function send_milestone_paid( ServiceOrder $milestone, float $gross, float $net ): bool {
		$vendor = get_user_by( 'id', $milestone->vendor_id );
		if ( ! $vendor ) {
			return false;
		}

		$buyer      = get_user_by( 'id', $milestone->customer_id );
		$buyer_name = wpss_get_member_display_name( (int) ( $buyer->ID ?? 0 ), __( 'The buyer', 'wp-sell-services' ) );
		$meta       = $this->decode_order_meta( $milestone );

		$subject = sprintf(
			/* translators: 1: site name, 2: phase title */
			__( '[%1$s] Milestone paid — start work: %2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			(string) ( $meta['title'] ?? __( 'your phase', 'wp-sell-services' ) )
		);

		return $this->send(
			$vendor->user_email,
			$subject,
			self::TYPE_MILESTONE_PAID,
			array(
				'milestone'     => $milestone,
				'recipient'     => $vendor,
				'email_heading' => __( 'Milestone paid', 'wp-sell-services' ),
				'vendor_name'   => $vendor->display_name,
				'buyer_name'    => $buyer_name,
				'phase_title'   => (string) ( $meta['title'] ?? '' ),
				'description'   => (string) ( $meta['description'] ?? '' ),
				'gross_amount'  => $gross,
				'net_amount'    => $net,
				'currency'      => $milestone->currency ?? wpss_get_currency(),
			)
		);
	}

	/**
	 * Send a milestone-submitted email to the buyer.
	 *
	 * Vendor has marked the phase as delivered. Buyer should review and
	 * approve, or reply in chat to request revisions.
	 *
	 * @param ServiceOrder $milestone Milestone sub-order row.
	 * @return bool
	 */
	public function send_milestone_submitted( ServiceOrder $milestone ): bool {
		$buyer = get_user_by( 'id', $milestone->customer_id );
		if ( ! $buyer ) {
			return false;
		}

		$vendor      = get_user_by( 'id', $milestone->vendor_id );
		$vendor_name = wpss_get_member_display_name( (int) ( $vendor->ID ?? 0 ), __( 'Your vendor', 'wp-sell-services' ) );
		$meta        = $this->decode_order_meta( $milestone );

		$parent_id     = (int) ( $milestone->platform_order_id ?? 0 );
		$dashboard_url = wpss_get_dashboard_url() ?: wpss_get_page_url( 'dashboard' );
		$review_url    = add_query_arg(
			array(
				'section'  => $parent_id ? 'orders' : 'orders',
				'order_id' => (int) $milestone->id,
			),
			$dashboard_url
		);

		$subject = sprintf(
			/* translators: 1: site name, 2: phase title */
			__( '[%1$s] Milestone delivered: %2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			(string) ( $meta['title'] ?? __( 'your phase', 'wp-sell-services' ) )
		);

		return $this->send(
			$buyer->user_email,
			$subject,
			self::TYPE_MILESTONE_SUBMITTED,
			array(
				'milestone'     => $milestone,
				'recipient'     => $buyer,
				'email_heading' => __( 'Milestone delivered', 'wp-sell-services' ),
				'buyer_name'    => $buyer->display_name,
				'vendor_name'   => $vendor_name,
				'phase_title'   => (string) ( $meta['title'] ?? '' ),
				'description'   => (string) ( $meta['description'] ?? '' ),
				'submit_note'   => (string) ( $meta['submit_note'] ?? '' ),
				'review_url'    => $review_url,
			)
		);
	}

	/**
	 * Send a milestone-approved email to the vendor.
	 *
	 * Terminal state for a phase — buyer has signed off. No money moves
	 * (commission settled at payment), this is the delivery confirmation.
	 *
	 * @param ServiceOrder $milestone Milestone sub-order row.
	 * @return bool
	 */
	public function send_milestone_approved( ServiceOrder $milestone ): bool {
		$vendor = get_user_by( 'id', $milestone->vendor_id );
		if ( ! $vendor ) {
			return false;
		}

		$buyer      = get_user_by( 'id', $milestone->customer_id );
		$buyer_name = wpss_get_member_display_name( (int) ( $buyer->ID ?? 0 ), __( 'The buyer', 'wp-sell-services' ) );
		$meta       = $this->decode_order_meta( $milestone );

		$subject = sprintf(
			/* translators: 1: site name, 2: phase title */
			__( '[%1$s] Milestone approved: %2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			(string) ( $meta['title'] ?? __( 'your phase', 'wp-sell-services' ) )
		);

		return $this->send(
			$vendor->user_email,
			$subject,
			self::TYPE_MILESTONE_APPROVED,
			array(
				'milestone'     => $milestone,
				'recipient'     => $vendor,
				'email_heading' => __( 'Milestone approved', 'wp-sell-services' ),
				'vendor_name'   => $vendor->display_name,
				'buyer_name'    => $buyer_name,
				'phase_title'   => (string) ( $meta['title'] ?? '' ),
				'net_amount'    => (float) ( $milestone->vendor_earnings ?? $milestone->total ),
				'currency'      => $milestone->currency ?? wpss_get_currency(),
			)
		);
	}

	/**
	 * Tell the seller the buyer sent a milestone phase back for changes.
	 *
	 * @param ServiceOrder $milestone Milestone sub-order row.
	 * @param string       $reason    What the buyer wants changed.
	 * @return bool
	 */
	public function send_milestone_revision_requested( ServiceOrder $milestone, string $reason ): bool {
		$vendor = get_user_by( 'id', $milestone->vendor_id );
		if ( ! $vendor ) {
			return false;
		}

		$buyer = get_user_by( 'id', $milestone->customer_id );
		$meta  = $this->decode_order_meta( $milestone );

		$subject = sprintf(
			/* translators: 1: site name, 2: phase title */
			__( '[%1$s] Revision requested: %2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			(string) ( $meta['title'] ?? __( 'your phase', 'wp-sell-services' ) )
		);

		return $this->send(
			$vendor->user_email,
			$subject,
			self::TYPE_MILESTONE_REVISION,
			array(
				'milestone'     => $milestone,
				'recipient'     => $vendor,
				'email_heading' => __( 'Revision requested', 'wp-sell-services' ),
				'vendor_name'   => $vendor->display_name,
				'buyer_name'    => wpss_get_member_display_name( (int) ( $buyer->ID ?? 0 ), __( 'The buyer', 'wp-sell-services' ) ),
				'phase_title'   => (string) ( $meta['title'] ?? '' ),
				'reason'        => $reason,
				'order_url'     => add_query_arg(
					array(
						'section'  => 'sales',
						'order_id' => (int) $milestone->id,
					),
					wpss_get_dashboard_url() ?: wpss_get_page_url( 'dashboard' )
				),
			)
		);
	}

	/**
	 * Send an extension-proposed email to the buyer.
	 *
	 * Vendor quoted extra work on a fixed-price order; buyer can Accept &
	 * Pay from the link in the email.
	 *
	 * @param ServiceOrder $extension Extension sub-order row.
	 * @param int          $extra_days Days the quote would push the deadline.
	 * @return bool
	 */
	public function send_extension_proposed( ServiceOrder $extension, int $extra_days ): bool {
		$buyer = get_user_by( 'id', $extension->customer_id );
		if ( ! $buyer ) {
			return false;
		}

		$vendor      = get_user_by( 'id', $extension->vendor_id );
		$vendor_name = wpss_get_member_display_name( (int) ( $vendor->ID ?? 0 ), __( 'Your vendor', 'wp-sell-services' ) );
		$reason      = (string) ( $extension->vendor_notes ?? '' );

		$pay_url = wpss_ensure_pay_order( (int) $extension->id );

		$subject = sprintf(
			/* translators: %s: site name */
			__( '[%s] Quote for extra work from your vendor', 'wp-sell-services' ),
			wpss_get_platform_name()
		);

		return $this->send(
			$buyer->user_email,
			$subject,
			self::TYPE_EXTENSION_PROPOSED,
			array(
				'extension'     => $extension,
				'recipient'     => $buyer,
				'email_heading' => __( 'Quote for extra work', 'wp-sell-services' ),
				'buyer_name'    => $buyer->display_name,
				'vendor_name'   => $vendor_name,
				'reason'        => $reason,
				'amount'        => (float) $extension->total,
				'extra_days'    => $extra_days,
				'currency'      => $extension->currency ?? wpss_get_currency(),
				'pay_url'       => $pay_url,
			)
		);
	}

	/**
	 * Send an extension-approved email to the vendor.
	 *
	 * Buyer paid the quote; the parent order's deadline has been pushed
	 * by the days included in the quote and the NET amount is in the
	 * vendor's wallet.
	 *
	 * @param ServiceOrder $extension   Extension sub-order row.
	 * @param float        $net         Amount credited (post-commission).
	 * @param int          $extra_days  Days added to the parent deadline.
	 * @return bool
	 */
	public function send_extension_approved( ServiceOrder $extension, float $net, int $extra_days, ?string $new_deadline = null ): bool {
		$vendor = get_user_by( 'id', $extension->vendor_id );
		if ( ! $vendor ) {
			return false;
		}

		$buyer      = get_user_by( 'id', $extension->customer_id );
		$buyer_name = wpss_get_member_display_name( (int) ( $buyer->ID ?? 0 ), __( 'The buyer', 'wp-sell-services' ) );

		$subject = sprintf(
			/* translators: %s: site name */
			__( '[%s] Extra work paid — continue working', 'wp-sell-services' ),
			wpss_get_platform_name()
		);

		// VS5 (the 1.1 order-flow audit): vendor needs to see both old and new
		// deadlines side-by-side. Derive old from new - extra_days when caller
		// supplies the new deadline; otherwise leave both empty so the template
		// gracefully falls back to the pre-1.1.0-rc3 layout.
		$old_deadline = '';
		if ( $new_deadline && $extra_days > 0 ) {
			$old_ts       = strtotime( $new_deadline ) - ( $extra_days * DAY_IN_SECONDS );
			$old_deadline = $old_ts ? gmdate( 'Y-m-d H:i:s', $old_ts ) : '';
		}

		return $this->send(
			$vendor->user_email,
			$subject,
			self::TYPE_EXTENSION_APPROVED,
			array(
				'extension'     => $extension,
				'recipient'     => $vendor,
				'email_heading' => __( 'Extra work paid', 'wp-sell-services' ),
				'vendor_name'   => $vendor->display_name,
				'buyer_name'    => $buyer_name,
				'gross_amount'  => (float) $extension->total,
				'net_amount'    => $net,
				'extra_days'    => $extra_days,
				'old_deadline'  => $old_deadline,
				'new_deadline'  => $new_deadline ?? '',
				'currency'      => $extension->currency ?? wpss_get_currency(),
			)
		);
	}

	/**
	 * Send an extension-declined email to the vendor.
	 *
	 * Buyer rejected the quote. Vendor may send a revised one; the email
	 * surfaces the buyer's note (if any) so the vendor knows what to
	 * change.
	 *
	 * @param ServiceOrder $extension Extension sub-order row.
	 * @param string       $note      Buyer's decline note, if provided.
	 * @return bool
	 */
	public function send_extension_declined( ServiceOrder $extension, string $note = '' ): bool {
		$vendor = get_user_by( 'id', $extension->vendor_id );
		if ( ! $vendor ) {
			return false;
		}

		$buyer      = get_user_by( 'id', $extension->customer_id );
		$buyer_name = wpss_get_member_display_name( (int) ( $buyer->ID ?? 0 ), __( 'The buyer', 'wp-sell-services' ) );

		$subject = sprintf(
			/* translators: %s: site name */
			__( '[%s] Extension declined', 'wp-sell-services' ),
			wpss_get_platform_name()
		);

		return $this->send(
			$vendor->user_email,
			$subject,
			self::TYPE_EXTENSION_DECLINED,
			array(
				'extension'     => $extension,
				'recipient'     => $vendor,
				'email_heading' => __( 'Quote declined', 'wp-sell-services' ),
				'vendor_name'   => $vendor->display_name,
				'buyer_name'    => $buyer_name,
				'note'          => $note,
				'amount'        => (float) $extension->total,
				'currency'      => $extension->currency ?? wpss_get_currency(),
			)
		);
	}

	/**
	 * Send order completed email to both parties.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return bool
	 */
	public function send_order_completed( ServiceOrder $order ): bool {
		$customer = get_user_by( 'id', $order->customer_id );
		$vendor   = get_user_by( 'id', $order->vendor_id );

		$subject = sprintf(
			/* translators: %1$s: site name, %2$s: order number */
			__( '[%1$s] Order #%2$s completed', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$order->order_number
		);

		// Send to customer.
		if ( $customer ) {
			$this->send(
				$customer->user_email,
				$subject,
				self::TYPE_ORDER_COMPLETED,
				array(
					'order'          => $order,
					'recipient'      => $customer,
					'email_heading'  => __( 'Order completed!', 'wp-sell-services' ),
					'is_customer'    => true,
					'vendor_name'    => $this->get_vendor_name( $order->vendor_id ),
					'customer_name'  => $this->get_customer_name( $order->customer_id ),
					'reply_to_email' => $vendor ? $vendor->user_email : '',
					'reply_to_name'  => $vendor ? $vendor->display_name : '',
				)
			);
		}

		// Send to vendor.
		if ( $vendor ) {
			$this->send(
				$vendor->user_email,
				$subject,
				self::TYPE_ORDER_COMPLETED,
				array(
					'order'          => $order,
					'recipient'      => $vendor,
					'email_heading'  => __( 'Order completed!', 'wp-sell-services' ),
					'is_customer'    => false,
					'vendor_name'    => $this->get_vendor_name( $order->vendor_id ),
					'customer_name'  => $this->get_customer_name( $order->customer_id ),
					'reply_to_email' => $customer ? $customer->user_email : '',
					'reply_to_name'  => $customer ? $customer->display_name : '',
				)
			);
		}

		return true;
	}

	/**
	 * Send revision requested email to vendor.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return bool
	 */
	public function send_revision_requested( ServiceOrder $order ): bool {
		$vendor = get_user_by( 'id', $order->vendor_id );
		if ( ! $vendor ) {
			return false;
		}

		$subject = sprintf(
			/* translators: %1$s: site name, %2$s: order number */
			__( '[%1$s] Revision requested - Order #%2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$order->order_number
		);

		$customer = get_user_by( 'id', $order->customer_id );

		$template_vars = array(
			'order'              => $order,
			'recipient'          => $vendor,
			'email_heading'      => __( 'Revision requested', 'wp-sell-services' ),
			'revisions_used'     => $order->revisions_used ?? 0,
			'revisions_included' => $order->revisions_included ?? 0,
			'reply_to_email'     => $customer ? $customer->user_email : '',
			'reply_to_name'      => $customer ? $customer->display_name : '',
		);

		return $this->send( $vendor->user_email, $subject, self::TYPE_REVISION_REQUESTED, $template_vars );
	}

	/**
	 * Send new message email.
	 *
	 * @param int    $order_id  Order ID.
	 * @param int    $sender_id Sender user ID.
	 * @param string $message   Message content.
	 * @return bool
	 */
	/**
	 * True while running the deferred send, so it does not re-schedule itself.
	 *
	 * @var bool
	 */
	private bool $is_deferred_message_send = false;

	/**
	 * How long to hold a message email, in minutes. 0 disables the delay.
	 *
	 * @since 1.7.0
	 *
	 * @return int
	 */
	public static function message_email_delay_minutes(): int {
		$settings = get_option( 'wpss_notification_settings', array() );
		$minutes  = (int) ( $settings['message_email_delay_minutes'] ?? 0 );

		/**
		 * Filter the message-email delay.
		 *
		 * @since 1.7.0
		 *
		 * @param int $minutes Minutes to hold the email. 0 sends immediately.
		 */
		return max( 0, (int) apply_filters( 'wpss_message_email_delay_minutes', $minutes ) );
	}

	/**
	 * Send a held message email, if it is still wanted.
	 *
	 * Asks two questions the immediate path cannot: has the recipient read the
	 * conversation since, and are they online now. Either one means the email
	 * has been overtaken by events.
	 *
	 * @since 1.7.0
	 *
	 * @param int    $order_id    Order ID.
	 * @param int    $sender_id   Sender user ID.
	 * @param string $message     Message body, on a job queued before 1.9.2.
	 * @param string $payload_key Key of the stashed message body.
	 * @return void
	 */
	public function send_delayed_message_email( int $order_id, int $sender_id, string $message, string $payload_key = '' ): void {
		if ( '' !== $payload_key ) {
			$payload = self::take_payload( $payload_key );

			// Already sent (the job ran twice) or the cache lost it: never mail an empty message.
			if ( null === $payload ) {
				return;
			}

			$message = (string) ( $payload[0] ?? '' );
		}

		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		$recipient_id = ( (int) $sender_id === (int) $order->vendor_id )
			? (int) $order->customer_id
			: (int) $order->vendor_id;

		// Read it already? Then the email would be telling them something they
		// know. This is the whole point of the delay.
		$conversation = \WPSellServices\Models\Conversation::get_by_order( $order_id );

		if ( $conversation && 0 === $conversation->get_unread_count( $recipient_id ) ) {
			return;
		}

		$this->is_deferred_message_send = true;
		$this->send_new_message( $order_id, $sender_id, $message );
		$this->is_deferred_message_send = false;
	}

	/**
	 * Send the new-message notification email for an order conversation.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $order_id  Order ID.
	 * @param int    $sender_id Sender user ID.
	 * @param string $message   Message body.
	 * @return bool True when the mail was handed to wp_mail().
	 */
	public function send_new_message( int $order_id, int $sender_id, string $message ): bool {

		$order = wpss_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		// Determine recipient (opposite of sender).
		$recipient_id = ( $sender_id === $order->vendor_id ) ? $order->customer_id : $order->vendor_id;
		$recipient    = get_user_by( 'id', $recipient_id );
		$sender       = get_user_by( 'id', $sender_id );

		if ( ! $recipient || ! $sender ) {
			return false;
		}

		// Hold the email for a bit, if the owner asked for that.
		//
		// Part 2 of #10159633576. Part 1 skips the email when the recipient is
		// online right now; this covers the person who closed the tab a minute
		// ago, gets the mail, and opens the app to find they had already seen
		// it. The email is scheduled instead of sent, and at fire time we ask
		// again whether it is still needed.
		//
		// NOTHING CANCELS THE JOB. Reading the conversation does not have to
		// find and unschedule anything - the job re-checks and quietly does
		// nothing. That is what keeps this small: no cancellation bookkeeping,
		// no stale-job cleanup, and no way for the two to disagree.
		$delay = self::message_email_delay_minutes();

		if ( $delay > 0 && ! $this->is_deferred_message_send ) {
			\WPSellServices\Services\Scheduler::schedule_single(
				'wpss_send_delayed_message_email',
				time() + ( $delay * MINUTE_IN_SECONDS ),
				array( $order_id, $sender_id, '', self::stash_payload( array( $message ) ) )
			);

			return true;
		}

		// Do not email someone who is reading the message on screen.
		//
		// This is the most frequent email the plugin sends - one per message on
		// every active order - and the existing 5-minute cooldown only thins it
		// out, it does not recognise that the recipient is already here
		// (Basecamp #10159633576).
		//
		// Off unless the owner switches it on: presence depends on
		// _wpss_last_active being written as people browse, and on a site where
		// that is sparse this would silently swallow mail people expect.
		if ( wpss_should_skip_message_email( $recipient_id ) ) {
			return false;
		}

		$subject = sprintf(
			/* translators: %1$s: site name, %2$s: order number */
			__( '[%1$s] New message - Order #%2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$order->order_number
		);

		$template_vars = array(
			'order'           => $order,
			'recipient'       => $recipient,
			'sender'          => $sender,
			'email_heading'   => __( 'New message received', 'wp-sell-services' ),
			'message_content' => $message,
			'sender_name'     => $sender->display_name,
			'sender_email'    => $sender->user_email,
			'reply_to_email'  => $sender->user_email,
			'reply_to_name'   => $sender->display_name,
		);

		return $this->send( $recipient->user_email, $subject, self::TYPE_NEW_MESSAGE, $template_vars );
	}

	/**
	 * Tell the seller the buyer declined their cancellation request, and confirm it to the buyer.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public function send_seller_cancellation_declined( int $order_id ): bool {
		$order = wpss_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		$url  = wpss_get_order_url( $order_id );
		$site = wpss_get_platform_name();
		$sent = false;

		$vendor = get_user_by( 'id', $order->vendor_id );
		if ( $vendor ) {
			$sent = $this->send(
				$vendor->user_email,
				/* translators: 1: site name, 2: order number */
				sprintf( __( '[%1$s] Cancellation request declined - Order #%2$s', 'wp-sell-services' ), $site, $order->order_number ),
				self::TYPE_CANCELLATION_DECLINED,
				array(
					'recipient'     => $vendor,
					'order'         => $order,
					'email_heading' => __( 'Cancellation request declined', 'wp-sell-services' ),
					/* translators: %s: order number */
					'content'       => esc_html( sprintf( __( 'The buyer declined your request to cancel Order #%s. The order continues, so please carry on with the work.', 'wp-sell-services' ), $order->order_number ) ),
					'button_url'    => $url,
					'button_text'   => __( 'View order', 'wp-sell-services' ),
				)
			);
		}

		$customer = get_user_by( 'id', $order->customer_id );
		if ( $customer ) {
			$sent = $this->send(
				$customer->user_email,
				/* translators: 1: site name, 2: order number */
				sprintf( __( '[%1$s] You declined the cancellation - Order #%2$s', 'wp-sell-services' ), $site, $order->order_number ),
				self::TYPE_CANCELLATION_DECLINED,
				array(
					'recipient'     => $customer,
					'order'         => $order,
					'email_heading' => __( 'You declined the cancellation', 'wp-sell-services' ),
					/* translators: %s: order number */
					'content'       => esc_html( sprintf( __( 'You declined the seller\'s request to cancel Order #%s. The order continues as before.', 'wp-sell-services' ), $order->order_number ) ),
					'button_url'    => $url,
					'button_text'   => __( 'View order', 'wp-sell-services' ),
				)
			) || $sent;
		}

		return $sent;
	}

	/**
	 * Send cancellation requested emails to vendor and buyer.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return bool
	 */
	public function send_cancellation_requested( ServiceOrder $order ): bool {
		$vendor   = get_user_by( 'id', $order->vendor_id );
		$customer = get_user_by( 'id', $order->customer_id );

		$cancel_data = $order->get_cancellation_request() ?? array();
		$reason_key  = $cancel_data['reason'] ?? '';
		$note        = $cancel_data['note'] ?? '';

		$reason_label = wpss_get_cancellation_reason_label( (string) $reason_key );

		// Use the stored requested_at time for deadline, not current time.
		try {
			$requested_at = ! empty( $cancel_data['requested_at'] )
				? new \DateTimeImmutable( $cancel_data['requested_at'] )
				: new \DateTimeImmutable();
		} catch ( \Exception $e ) {
			$requested_at = new \DateTimeImmutable();
		}
		$deadline    = $requested_at->modify( '+48 hours' );
		$deadline_ts = $deadline->getTimestamp();

		// A seller's request goes to the buyer, who decides; there is no deadline.
		if ( $order->is_cancellation_requested_by_vendor() ) {
			$site = wpss_get_platform_name();

			if ( $customer ) {
				$this->send(
					$customer->user_email,
					/* translators: 1: site name, 2: order number */
					sprintf( __( '[%1$s] The seller asked to cancel - Order #%2$s', 'wp-sell-services' ), $site, $order->order_number ),
					self::TYPE_CANCELLATION_REQUESTED,
					array(
						'order'               => $order,
						'recipient'           => $customer,
						'email_heading'       => __( 'The seller asked to cancel', 'wp-sell-services' ),
						'buyer_name'          => $this->get_customer_name( $order->customer_id ),
						'vendor_name'         => $this->get_vendor_name( $order->vendor_id ),
						'reason'              => $reason_label,
						'note'                => $note,
						'deadline'            => '',
						'is_customer'         => true,
						'requested_by_vendor' => true,
						'reply_to_email'      => $vendor ? $vendor->user_email : '',
						'reply_to_name'       => $vendor ? $vendor->display_name : '',
					)
				);
			}

			if ( $vendor ) {
				$this->send(
					$vendor->user_email,
					/* translators: 1: site name, 2: order number */
					sprintf( __( '[%1$s] Cancellation request sent - Order #%2$s', 'wp-sell-services' ), $site, $order->order_number ),
					self::TYPE_CANCELLATION_REQUESTED,
					array(
						'order'               => $order,
						'recipient'           => $vendor,
						'email_heading'       => __( 'Cancellation request sent', 'wp-sell-services' ),
						'buyer_name'          => $this->get_customer_name( $order->customer_id ),
						'reason'              => $reason_label,
						'note'                => $note,
						'deadline'            => '',
						'is_customer'         => false,
						'requested_by_vendor' => true,
						'reply_to_email'      => $customer ? $customer->user_email : '',
						'reply_to_name'       => $customer ? $customer->display_name : '',
					)
				);
			}

			return true;
		}

		// Send to vendor.
		if ( $vendor ) {
			$subject = sprintf(
				/* translators: %1$s: site name, %2$s: order number */
				__( '[%1$s] Cancellation requested - Order #%2$s', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$order->order_number
			);

			$this->send(
				$vendor->user_email,
				$subject,
				self::TYPE_CANCELLATION_REQUESTED,
				array(
					'order'          => $order,
					'recipient'      => $vendor,
					'email_heading'  => __( 'Cancellation requested', 'wp-sell-services' ),
					'buyer_name'     => $this->get_customer_name( $order->customer_id ),
					'reason'         => $reason_label,
					'note'           => $note,
					'deadline'       => wpss_deadline_label( $deadline_ts, '—', (int) $vendor->ID ),
					'is_customer'    => false,
					'reply_to_email' => $customer ? $customer->user_email : '',
					'reply_to_name'  => $customer ? $customer->display_name : '',
				)
			);
		}

		// Send confirmation to buyer.
		if ( $customer ) {
			$subject = sprintf(
				/* translators: %1$s: site name, %2$s: order number */
				__( '[%1$s] Cancellation Request Submitted - Order #%2$s', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$order->order_number
			);

			$this->send(
				$customer->user_email,
				$subject,
				self::TYPE_CANCELLATION_REQUESTED,
				array(
					'order'          => $order,
					'recipient'      => $customer,
					'email_heading'  => __( 'Cancellation request submitted', 'wp-sell-services' ),
					'buyer_name'     => $this->get_customer_name( $order->customer_id ),
					'vendor_name'    => $this->get_vendor_name( $order->vendor_id ),
					'reason'         => $reason_label,
					'note'           => $note,
					'deadline'       => wpss_deadline_label( $deadline_ts, '—', (int) $customer->ID ),
					'is_customer'    => true,
					'reply_to_email' => $vendor ? $vendor->user_email : '',
					'reply_to_name'  => $vendor ? $vendor->display_name : '',
				)
			);
		}

		return true;
	}

	/**
	 * Send the cancellation email once the cancellation has been processed.
	 *
	 * Hooked to wpss_order_cancelled, which fires after the refund attempt:
	 * on wpss_order_status_changed the refund had not run yet, so the email
	 * could not tell the buyer whether or how their money was coming back
	 * (Basecamp 10336731713).
	 *
	 * @since 1.8.0
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function handle_order_cancelled( int $order_id ): void {
		$order = wpss_get_order( $order_id );

		// Sub-orders (tips, extensions, milestone phases) have their own flows.
		if ( ! $order || in_array(
			$order->platform ?? '',
			array(
				\WPSellServices\Services\TippingService::ORDER_TYPE,
				\WPSellServices\Services\ExtensionOrderService::ORDER_TYPE,
				\WPSellServices\Services\MilestoneService::ORDER_TYPE,
			),
			true
		) ) {
			return;
		}

		$this->send_order_cancelled( $order );
	}

	/**
	 * Send order cancelled email.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return bool
	 */
	public function send_order_cancelled( ServiceOrder $order ): bool {
		$customer = get_user_by( 'id', $order->customer_id );
		$vendor   = get_user_by( 'id', $order->vendor_id );

		$subject = sprintf(
			/* translators: %1$s: site name, %2$s: order number */
			__( '[%1$s] Order #%2$s cancelled', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$order->order_number
		);

		// Why it was cancelled, read fresh from the order's cancellation record:
		// the template has always had a Reason block and nothing ever filled it,
		// so the seller had to open the order to learn why.
		$cancellation = (array) ( ServiceOrder::find( (int) $order->id )?->get_cancellation_request() ?? array() );
		$label        = wpss_get_cancellation_reason_label( (string) ( $cancellation['reason'] ?? '' ) );
		$note         = (string) ( $cancellation['note'] ?? '' );

		$template_vars = array(
			'order'         => $order,
			'email_heading' => __( 'Order cancelled', 'wp-sell-services' ),
			'reason'        => '' !== $note ? trim( $label . ' - ' . $note, ' -' ) : $label,
		);

		// Send to both parties.
		if ( $customer ) {
			$template_vars['recipient'] = $customer;
			$this->send( $customer->user_email, $subject, self::TYPE_ORDER_CANCELLED, $template_vars );
		}

		if ( $vendor ) {
			$template_vars['recipient'] = $vendor;
			$this->send( $vendor->user_email, $subject, self::TYPE_ORDER_CANCELLED, $template_vars );
		}

		return true;
	}

	/**
	 * Send dispute opened email.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return bool
	 */
	public function send_dispute_opened( ServiceOrder $order ): bool {
		$customer = get_user_by( 'id', $order->customer_id );
		$vendor   = get_user_by( 'id', $order->vendor_id );

		$subject = sprintf(
			/* translators: %1$s: site name, %2$s: order number */
			__( '[%1$s] Dispute opened - Order #%2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$order->order_number
		);

		// Load the dispute so every copy of the email can show the buyer's
		// reason. Previously no variant passed `dispute_reason`, so the template's
		// reason block (gated on ! empty( $dispute_reason )) never rendered and
		// the recipient — including admin — saw a dispute with no stated cause.
		$dispute        = ( new DisputeService() )->get_by_order( (int) $order->id );
		$dispute_reason = '';
		if ( $dispute ) {
			// The reason column holds a key; show its label, never the raw slug.
			$reason_labels  = wpss_get_dispute_reasons();
			$reason_key     = (string) ( $dispute->reason ?? '' );
			$dispute_reason = ! empty( $dispute->description )
				? (string) $dispute->description
				: (string) ( $reason_labels[ $reason_key ] ?? $reason_key );
		}

		// Who actually opened it. This email is sent from the order's move to
		// DISPUTED, which carries no opener, so every copy used to assume the
		// buyer had filed - the vendor who opened a dispute was told "a dispute
		// has been opened on your order by [buyer]" (Basecamp 10312799060).
		// The dispute row has always recorded the truth in initiated_by.
		// The model names it initiator_id; initiated_by is the column.
		$opener_id = $dispute ? (int) $dispute->initiator_id : 0;
		if ( ! in_array( $opener_id, array( (int) $order->customer_id, (int) $order->vendor_id ), true ) ) {
			// No dispute row, or an opener who is neither party: keep the old
			// assumption rather than guess something new.
			$opener_id = (int) $order->customer_id;
		}
		$opened_by_vendor = (int) $order->vendor_id === $opener_id;
		$opener_name      = $opened_by_vendor
			? $this->get_vendor_name( $order->vendor_id )
			: $this->get_customer_name( $order->customer_id );

		$base_vars = array(
			'order'            => $order,
			'email_heading'    => __( 'Dispute opened', 'wp-sell-services' ),
			'dispute_reason'   => $dispute_reason,
			'dispute_id'       => $dispute ? (int) $dispute->id : 0,
			'opened_by_vendor' => $opened_by_vendor,
			'opener_name'      => $opener_name,
		);

		// Send to customer with customer-specific context.
		if ( $customer ) {
			$this->send(
				$customer->user_email,
				$subject,
				self::TYPE_DISPUTE_OPENED,
				array_merge(
					$base_vars,
					array(
						'recipient'   => $customer,
						'is_customer' => true,
						'is_opener'   => ! $opened_by_vendor,
						'vendor_name' => $this->get_vendor_name( $order->vendor_id ),
					)
				)
			);
		}

		// Send to vendor with vendor-specific context.
		if ( $vendor ) {
			$this->send(
				$vendor->user_email,
				$subject,
				self::TYPE_DISPUTE_OPENED,
				array_merge(
					$base_vars,
					array(
						'recipient'     => $vendor,
						'is_customer'   => false,
						'is_opener'     => $opened_by_vendor,
						'customer_name' => $this->get_customer_name( $order->customer_id ),
					)
				)
			);
		}

		/**
		 * Tell the site owner a member filed a report or a dispute.
		 *
		 * The owner's one copy of a new dispute, with full details. Same recipient
		 * as the report alert: the dispute admin email replaces the site admin
		 * email when set.
		 */
		$admin_email = (string) apply_filters(
			'wpss_admin_filing_recipient',
			get_option( 'wpss_dispute_admin_email' ) ?: get_option( 'admin_email' ),
			'dispute',
			$dispute ? (int) $dispute->id : 0
		);
		if ( is_email( $admin_email ) ) {
			$this->send(
				$admin_email,
				$subject,
				self::TYPE_DISPUTE_OPENED,
				array_merge(
					$base_vars,
					array(
						'recipient' => get_user_by( 'email', $admin_email ) ?: $customer,
						'is_admin'  => true,
					)
				)
			);
		}

		return true;
	}

	/**
	 * Send requirements reminder email to buyer.
	 *
	 * @param int    $order_id      Order ID.
	 * @param int    $reminder_num  Reminder number (1, 2, or 3).
	 * @param string $message       Reminder message.
	 * @return bool
	 */
	public function send_requirements_reminder( int $order_id, int $reminder_num, string $message ): bool {
		$order = wpss_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		$customer = get_user_by( 'id', $order->customer_id );
		if ( ! $customer ) {
			return false;
		}

		$subjects = array(
			/* translators: 1: site name, 2: order number. */
			1 => __( '[%1$s] Submit Your Requirements - Order #%2$s', 'wp-sell-services' ),
			/* translators: 1: site name, 2: order number. */
			2 => __( '[%1$s] Reminder: Requirements Needed - Order #%2$s', 'wp-sell-services' ),
			/* translators: 1: site name, 2: order number. */
			3 => __( '[%1$s] Final Reminder: Action Required - Order #%2$s', 'wp-sell-services' ),
		);

		$headings = array(
			1 => __( 'Submit your requirements', 'wp-sell-services' ),
			2 => __( 'Reminder: Requirements needed', 'wp-sell-services' ),
			3 => __( 'Final reminder: Action required', 'wp-sell-services' ),
		);

		if ( $order->is_request_order() ) {
			/* translators: 1: site name, 2: order number. */
			$subjects[1] = __( '[%1$s] Confirm your brief - Order #%2$s', 'wp-sell-services' );
			/* translators: 1: site name, 2: order number. */
			$subjects[2] = __( '[%1$s] Reminder: Confirm your brief - Order #%2$s', 'wp-sell-services' );
			$headings[1] = __( 'Confirm your brief', 'wp-sell-services' );
			$headings[2] = __( 'Reminder: Confirm your brief', 'wp-sell-services' );
		}

		$subject = sprintf(
			$subjects[ $reminder_num ] ?? $subjects[1],
			wpss_get_platform_name(),
			$order->order_number
		);

		$template_vars = array(
			'order'         => $order,
			'recipient'     => $customer,
			'email_heading' => $headings[ $reminder_num ] ?? $headings[1],
			'reminder_num'  => $reminder_num,
			'message'       => $message,
			'vendor_name'   => $this->get_vendor_name( $order->vendor_id ),
			'service_title' => wpss_get_order_title( $order ),
		);

		return $this->send( $customer->user_email, $subject, self::TYPE_REQUIREMENTS_REMINDER, $template_vars );
	}

	/**
	 * Send seller level promotion email.
	 *
	 * @param int    $user_id       Vendor user ID.
	 * @param string $new_level     New level.
	 * @param string $current_level Previous level.
	 * @return bool
	 */
	public function send_level_promotion( int $user_id, string $new_level, string $current_level ): bool {
		$vendor = get_user_by( 'id', $user_id );
		if ( ! $vendor ) {
			return false;
		}

		$level_label = SellerLevelService::get_level_label( $new_level );

		$subject = sprintf(
			/* translators: %1$s: site name, %2$s: new level */
			__( '[%1$s] Congratulations! You\'ve been promoted to %2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$level_label
		);

		$template_vars = array(
			'recipient'       => $vendor,
			'email_heading'   => __( 'Congratulations! Level up!', 'wp-sell-services' ),
			'new_level'       => $new_level,
			'new_level_label' => $level_label,
			'old_level'       => $current_level,
			'old_level_label' => SellerLevelService::get_level_label( $current_level ),
		);

		return $this->send( $vendor->user_email, $subject, self::TYPE_SELLER_LEVEL_PROMOTION, $template_vars );
	}

	/**
	 * Send withdrawal request notification to admin.
	 *
	 * @param int   $vendor_id     Vendor user ID.
	 * @param float $amount        Requested amount.
	 * @param int   $withdrawal_id Withdrawal record ID.
	 * @param bool  $is_auto       Whether this is an auto-withdrawal.
	 * @return bool
	 */
	public function send_withdrawal_notification( int $vendor_id, float $amount, int $withdrawal_id, bool $is_auto = false ): bool {
		$vendor      = get_user_by( 'id', $vendor_id );
		$admin_email = get_option( 'admin_email' );
		$type        = $is_auto ? self::TYPE_WITHDRAWAL_AUTO : self::TYPE_WITHDRAWAL_REQUESTED;

		if ( $is_auto ) {
			$subject = sprintf(
				/* translators: %s: platform name */
				__( '[%s] Auto withdrawal request', 'wp-sell-services' ),
				wpss_get_platform_name()
			);
			$email_heading = __( 'Auto withdrawal request', 'wp-sell-services' );
		} else {
			$subject = sprintf(
				/* translators: %s: platform name */
				__( '[%s] New withdrawal request', 'wp-sell-services' ),
				wpss_get_platform_name()
			);
			$email_heading = __( 'New withdrawal request', 'wp-sell-services' );
		}

		$template_vars = array(
			'recipient'       => get_user_by( 'email', $admin_email ),
			'email_heading'   => $email_heading,
			'vendor'          => $vendor,
			'amount'          => $amount,
			'withdrawal_id'   => $withdrawal_id,
			'is_auto'         => $is_auto,
			'admin_panel_url' => admin_url( 'admin.php?page=wpss-withdrawals' ),
		);

		return $this->send( $admin_email, $subject, $type, $template_vars );
	}

	/**
	 * Send vendor contact email.
	 *
	 * Sent when a customer uses the "Contact Me" button on a vendor profile.
	 *
	 * @param \WP_User $vendor        Vendor user object.
	 * @param \WP_User $sender        Sender (customer) user object.
	 * @param string   $message       Message content.
	 * @param string   $service_title Service title (optional).
	 * @param array    $attachments   Attachment data (optional).
	 * @return bool
	 */
	public function send_vendor_contact( \WP_User $vendor, \WP_User $sender, string $message, string $service_title = '', array $attachments = array() ): bool {
		$subject = $service_title
			? sprintf(
				/* translators: 1: platform name, 2: sender name, 3: service title */
				__( '[%1$s] New message from %2$s about "%3$s"', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$sender->display_name,
				$service_title
			)
			: sprintf(
				/* translators: 1: platform name, 2: sender name */
				__( '[%1$s] New message from %2$s', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$sender->display_name
			);

		$dashboard_url = wpss_get_dashboard_url( 'messages' );

		$template_vars = array(
			'recipient'      => $vendor,
			'email_heading'  => __( 'New message received', 'wp-sell-services' ),
			'sender'         => $sender,
			'sender_name'    => $sender->display_name,
			'sender_email'   => $sender->user_email,
			'message'        => $message,
			'service_title'  => $service_title,
			'attachments'    => $attachments,
			'dashboard_url'  => $dashboard_url,
			'reply_to_email' => $sender->user_email,
			'reply_to_name'  => $sender->display_name,
		);

		return $this->send( $vendor->user_email, $subject, self::TYPE_VENDOR_CONTACT, $template_vars );
	}

	/**
	 * Send withdrawal status email to vendor.
	 *
	 * @param int    $withdrawal_id Withdrawal ID.
	 * @param string $status        New status (approved, completed, rejected).
	 * @param object $withdrawal    Withdrawal DB row.
	 * @return bool
	 */
	public function send_withdrawal_status( int $withdrawal_id, string $status, object $withdrawal ): bool {
		$vendor = get_user_by( 'id', $withdrawal->vendor_id );

		if ( ! $vendor ) {
			return false;
		}

		$amount = wpss_format_price( (float) $withdrawal->amount );

		if ( 'rejected' === $status ) {
			$type    = self::TYPE_WITHDRAWAL_REJECTED;
			$heading = __( 'Withdrawal rejected', 'wp-sell-services' );
			/* translators: 1: platform name, 2: amount */
			$subject = __( '[%1$s] Withdrawal request for %2$s rejected', 'wp-sell-services' );
		} elseif ( 'completed' === $status ) {
			$type    = self::TYPE_WITHDRAWAL_COMPLETED;
			$heading = __( 'Withdrawal paid', 'wp-sell-services' );
			/* translators: 1: platform name, 2: amount */
			$subject = __( '[%1$s] Withdrawal of %2$s paid', 'wp-sell-services' );
		} else {
			$type    = self::TYPE_WITHDRAWAL_APPROVED;
			$heading = __( 'Withdrawal approved', 'wp-sell-services' );
			/* translators: 1: platform name, 2: amount */
			$subject = __( '[%1$s] Withdrawal of %2$s approved', 'wp-sell-services' );
		}

		$subject = sprintf( $subject, wpss_get_platform_name(), $amount );

		$template_vars = array(
			'recipient'     => $vendor,
			'email_heading' => $heading,
			'amount'        => $amount,
			'withdrawal_id' => $withdrawal_id,
			'status'        => $status,
			'method_label'  => EarningsService::get_manual_methods()[ $withdrawal->method ?? '' ] ?? '',
			'admin_note'    => $withdrawal->admin_note ?? '',
			'dashboard_url' => wpss_get_dashboard_url( 'earnings' ),
		);

		return $this->send( $vendor->user_email, $subject, $type, $template_vars );
	}

	/**
	 * Send proposal submitted email to the request owner (buyer).
	 *
	 * @param int   $proposal_id Proposal ID.
	 * @param int   $request_id  Buyer request ID.
	 * @param int   $vendor_id   Vendor who submitted.
	 * @param array $data        Proposal data.
	 * @return bool
	 */
	public function send_proposal_submitted( int $proposal_id, int $request_id, int $vendor_id, array $data ): bool {
		$request = get_post( $request_id );

		if ( ! $request ) {
			return false;
		}

		$buyer  = get_user_by( 'id', $request->post_author );
		$vendor = get_user_by( 'id', $vendor_id );

		if ( ! $buyer || ! $vendor ) {
			return false;
		}

		$subject = sprintf(
			/* translators: 1: platform name, 2: vendor name */
			__( '[%1$s] New proposal from %2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$vendor->display_name
		);

		// A private offer is a proposal the buyer never asked for: say what it is and send them to the conversation.
		if ( wpss_is_private_offer( $request_id ) ) {
			$subject = sprintf(
				/* translators: 1: platform name, 2: vendor name */
				__( '[%1$s] %2$s sent you a private offer', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$vendor->display_name
			);

			return $this->send(
				$buyer->user_email,
				$subject,
				self::TYPE_PROPOSAL_SUBMITTED,
				array(
					'recipient'      => $buyer,
					'email_heading'  => __( 'You have a private offer', 'wp-sell-services' ),
					'content'        => sprintf(
						/* translators: 1: vendor name, 2: offer title, 3: price, 4: days */
						__( '%1$s sent you a private offer: "%2$s" for %3$s, delivered in %4$d days. Accept it to pay and start the order, or decline it.', 'wp-sell-services' ),
						$vendor->display_name,
						$request->post_title,
						wp_strip_all_tags( wpss_format_price( (float) ( $data['proposed_price'] ?? 0 ) ) ),
						(int) ( $data['proposed_days'] ?? 0 )
					),
					'button_url'     => wpss_private_offer_url( $request_id ),
					'button_text'    => __( 'View offer', 'wp-sell-services' ),
					'reply_to_email' => $vendor->user_email,
					'reply_to_name'  => $vendor->display_name,
				)
			);
		}

		$template_vars = array(
			'recipient'      => $buyer,
			'email_heading'  => __( 'New proposal received', 'wp-sell-services' ),
			'content'        => sprintf(
				/* translators: 1: vendor name, 2: request title */
				__( '%1$s has submitted a proposal for your request "%2$s". Review it and accept if it meets your needs.', 'wp-sell-services' ),
				$vendor->display_name,
				$request->post_title
			),
			'button_url'     => get_permalink( $request_id ),
			'button_text'    => __( 'View proposals', 'wp-sell-services' ),
			'reply_to_email' => $vendor->user_email,
			'reply_to_name'  => $vendor->display_name,
		);

		return $this->send( $buyer->user_email, $subject, self::TYPE_PROPOSAL_SUBMITTED, $template_vars );
	}

	/**
	 * Send proposal accepted email to the vendor.
	 *
	 * @param int    $proposal_id Proposal ID.
	 * @param object $proposal    Proposal data.
	 * @param object $request     Request data (WP_Post or similar).
	 * @return bool
	 */
	public function send_proposal_accepted( int $proposal_id, object $proposal, object $request ): bool {
		$vendor = get_user_by( 'id', $proposal->vendor_id ?? 0 );
		$buyer  = get_user_by( 'id', $request->post_author ?? 0 );

		if ( ! $vendor || ! $buyer ) {
			return false;
		}

		$order_id = (int) ( ( new ProposalService() )->get( $proposal_id )->order_id ?? 0 );
		$is_offer = wpss_is_private_offer( (int) ( $request->ID ?? 0 ) );
		$subject  = sprintf(
			/* translators: 1: platform name, 2: request title */
			$is_offer ? __( '[%1$s] Your private offer was accepted - %2$s', 'wp-sell-services' ) : __( '[%1$s] Your Proposal Was Accepted - %2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$request->post_title
		);

		$template_vars = array(
			'recipient'      => $vendor,
			'email_heading'  => $is_offer ? __( 'Private offer accepted', 'wp-sell-services' ) : __( 'Proposal accepted!', 'wp-sell-services' ),
			'content'        => sprintf(
				ProposalService::CONTRACT_TYPE_MILESTONE === ( $proposal->contract_type ?? '' )
					/* translators: 1: buyer name, 2: request title */
					? __( 'Congratulations! %1$s has accepted your proposal for "%2$s". Wait for the payment of the first phase before you start: we tell you when it is paid.', 'wp-sell-services' )
					/* translators: 1: buyer name, 2: request title */
					: __( 'Congratulations! %1$s has accepted your proposal for "%2$s". Wait for the payment before you start: we tell you when it is paid.', 'wp-sell-services' ),
				$buyer->display_name,
				$request->post_title
			),
			'button_url'     => $order_id ? wpss_get_order_url( $order_id ) : wpss_get_dashboard_url( 'sales' ),
			'button_text'    => $order_id ? __( 'View the order', 'wp-sell-services' ) : __( 'View orders', 'wp-sell-services' ),
			'reply_to_email' => $buyer->user_email,
			'reply_to_name'  => $buyer->display_name,
		);

		return $this->send( $vendor->user_email, $subject, self::TYPE_PROPOSAL_ACCEPTED, $template_vars );
	}

	/**
	 * Send proposal rejected email to the vendor.
	 *
	 * @param int    $proposal_id Proposal ID.
	 * @param object $proposal    Proposal data.
	 * @param string $reason      Rejection reason.
	 * @return bool
	 */
	public function send_proposal_rejected( int $proposal_id, object $proposal, string $reason = '' ): bool {
		/*
		 * Losing because someone else was hired does not send an email.
		 *
		 * Until 1.6.0 nothing told losing sellers at all — reject_other_proposals()
		 * bulk-UPDATEd their rows and fired no event, so they found out by
		 * re-reading the request. That is fixed, but it means hiring on a request
		 * with 200 proposals now produces 199 notifications AND 199 emails inside
		 * the buyer's single click: enough to time the request out and enough to
		 * trip a host's mail limit.
		 *
		 * Owner decision (2026-08-17): in-app only for this case. The in-app
		 * notification still fires for every losing seller — they are told — it
		 * simply is not 199 emails.
		 *
		 * An EXPLICIT rejection, where the buyer chose that seller and usually
		 * wrote a reason, still emails: it is a deliberate, personal act and it is
		 * one message, not a burst.
		 */
		if ( ! empty( $proposal->wpss_not_selected ) ) {
			return false;
		}

		$vendor = get_user_by( 'id', $proposal->vendor_id ?? 0 );

		if ( ! $vendor ) {
			return false;
		}

		// Fetch the buyer request to get the title and buyer info.
		$request_service = new BuyerRequestService();
		$request         = $request_service->get( (int) $proposal->request_id );

		if ( ! $request ) {
			return false;
		}

		$buyer = get_user_by( 'id', $request->author_id ?? 0 );

		$request_title = $request->title ?? __( 'Buyer request', 'wp-sell-services' );

		$subject = sprintf(
			/* translators: 1: platform name, 2: request title */
			__( '[%1$s] Your Proposal Was Not Accepted - %2$s', 'wp-sell-services' ),
			wpss_get_platform_name(),
			$request_title
		);

		$is_offer = wpss_is_private_offer( (int) $proposal->request_id );

		if ( $is_offer ) {
			$subject = sprintf(
				/* translators: 1: platform name, 2: offer title */
				__( '[%1$s] Your private offer was declined - %2$s', 'wp-sell-services' ),
				wpss_get_platform_name(),
				$request_title
			);
		}

		$content = sprintf(
			/* translators: %s: request title */
			$is_offer ? __( 'The buyer declined your private offer "%s".', 'wp-sell-services' ) : __( 'Unfortunately, your proposal for "%s" was not accepted by the buyer.', 'wp-sell-services' ),
			$request_title
		);

		if ( ! empty( $reason ) ) {
			$content .= ' ' . sprintf(
				/* translators: %s: rejection reason */
				__( 'Reason: %s', 'wp-sell-services' ),
				$reason
			);
		}

		$content .= ' ' . ( $is_offer
			? __( 'You can send a new offer from the same conversation.', 'wp-sell-services' )
			: __( 'Don\'t worry — keep submitting proposals to find the right match!', 'wp-sell-services' ) );

		$template_vars = array(
			'recipient'     => $vendor,
			'email_heading' => $is_offer ? __( 'Private offer declined', 'wp-sell-services' ) : __( 'Proposal not accepted', 'wp-sell-services' ),
			'content'       => $content,
			// There is no "proposals" dashboard section — this used to link at
			// `?section=proposals`, which rendered a dead "Section Not
			// Available" card. Send the seller where more work actually is:
			// the buyer-request archive they bid from.
			'button_url'    => $is_offer ? wpss_private_offer_url( (int) $proposal->request_id ) : (string) get_post_type_archive_link( 'wpss_request' ),
			'button_text'   => $is_offer ? __( 'Open the conversation', 'wp-sell-services' ) : __( 'Browse requests', 'wp-sell-services' ),
		);

		if ( $buyer ) {
			$template_vars['reply_to_email'] = $buyer->user_email;
			$template_vars['reply_to_name']  = $buyer->display_name;
		}

		return $this->send( $vendor->user_email, $subject, self::TYPE_PROPOSAL_REJECTED, $template_vars );
	}

	/**
	 * Send an email using the template system.
	 *
	 * @param string $to            Recipient email.
	 * @param string $subject       Email subject.
	 * @param string $type          Email type.
	 * @param array  $template_vars Template variables.
	 * @return bool
	 */
	public function send( string $to, string $subject, string $type, array $template_vars = array() ): bool {
		// Check if this email type is disabled in admin notification settings.
		if ( ! $this->is_email_type_enabled( $type ) ) {
			return false;
		}

		// VS11 (the 1.1 order-flow audit): per-vendor mute. If the recipient
		// has explicitly opted out of this category in their dashboard, skip
		// the send. Admin-level setting still wins above (a globally-disabled
		// type can't be re-enabled by the recipient).
		if ( $this->recipient_muted_type( $to, $type ) ) {
			return false;
		}

		// Rate limit, conversational mail only (see COOLDOWN_TYPES).
		if ( in_array( $type, self::COOLDOWN_TYPES, true ) ) {
			$cooldown_key = 'wpss_email_cooldown_' . md5( $to . '|' . $type );
			if ( get_transient( $cooldown_key ) ) {
				return false;
			}
			set_transient( $cooldown_key, 1, 5 * MINUTE_IN_SECONDS );
		}

		/**
		 * Filters the email subject line before sending.
		 *
		 * @since 1.4.0
		 *
		 * @param string $subject Email subject line.
		 * @param string $type    Email type constant (e.g. 'new_order', 'delivery_ready').
		 * @param string $to      Recipient email address.
		 */
		$subject = apply_filters( 'wpss_email_subject', $subject, $type, $to );

		// Merge settings into template vars.
		$template_vars              = array_merge( $this->settings(), $template_vars );
		$template_vars['site_url']  = home_url();
		$template_vars['site_name'] = wpss_get_platform_name();

		/**
		 * Filter email header/template variables for white-labelling.
		 *
		 * @since 1.1.0
		 *
		 * @param array  $template_vars Template variables including site_name, site_url, header_image, etc.
		 * @param string $type          Email type constant.
		 */
		$template_vars = apply_filters( 'wpss_email_header_vars', $template_vars, $type );

		// Get email content.
		$content = $this->get_email_content( $type, $template_vars );

		if ( empty( $content ) ) {
			return false;
		}

		/**
		 * Filter the email "from" name for white-labelling.
		 *
		 * @since 1.1.0
		 *
		 * @param string $from_name The sender name.
		 */

		/*
		 * sanitize_text_field() on both display names before they are
		 * interpolated into a header. PHPMailer strips CR/LF and wp_mail's
		 * greedy regex keeps the real address, so header injection does not
		 * land today - this is so the defence does not rest on two other
		 * components continuing to behave that way (Basecamp 10321653509).
		 */
		$from_name = sanitize_text_field( (string) apply_filters( 'wpss_email_from_name', $this->settings()['from_name'] ) );

		/**
		 * Filter the email "from" address, for a plugin-specific sender.
		 *
		 * Use an address on the site's own domain (and one the mail host allows):
		 * a sender from another domain is often rejected as spoofed.
		 *
		 * @since 1.9.3
		 *
		 * @param string $from_email The sender address.
		 */
		$from_email = sanitize_email( (string) apply_filters( 'wpss_email_from_address', $this->settings()['from_email'] ) );
		if ( ! is_email( $from_email ) ) {
			$from_email = (string) get_option( 'admin_email' );
		}

		// Set headers.
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', $from_name, $from_email ),
		);

		// Add Reply-To header when reply_to_email is provided by the sending method.
		if ( ! empty( $template_vars['reply_to_email'] ) ) {
			$reply_name = sanitize_text_field( (string) ( $template_vars['reply_to_name'] ?? '' ) );
			$headers[]  = sprintf( 'Reply-To: %s <%s>', $reply_name, $template_vars['reply_to_email'] );
		}

		/**
		 * Filter email before sending.
		 *
		 * @param array $email Email data.
		 * @param string $type Email type.
		 */
		$email = apply_filters(
			'wpss_email_before_send',
			array(
				'to'      => $to,
				'subject' => $subject,
				'content' => $content,
				'headers' => $headers,
			),
			$type
		);

		if ( self::$release_due ) {
			self::release_held_mail();
		}

		// Inside a database transaction the change this mail announces can still roll back: hold it for the COMMIT.
		if ( self::$in_transaction ) {
			self::$held_mail[] = array(
				'email' => $email,
				'type'  => $type,
			);
			return true;
		}

		return self::deliver( $email, $type );
	}

	/**
	 * Hand one prepared email to wp_mail().
	 *
	 * @param array<string, mixed> $email Email after wpss_email_before_send: to, subject, content, headers.
	 * @param string               $type  Email type, for the failure listener.
	 * @return bool
	 */
	private static function deliver( array $email, string $type ): bool {
		self::$sending_type = $type;
		$sent               = wp_mail( $email['to'], $email['subject'], $email['content'], $email['headers'] );
		self::$sending_type = '';

		if ( ! $sent ) {
			wpss_log( sprintf( 'Email "%s" (%s) to %s was not sent.', $email['subject'], $type, implode( ', ', (array) $email['to'] ) ), 'error' );
		}

		return $sent;
	}

	/**
	 * Follow the database transaction state from the SQL itself.
	 *
	 * Bound to the `query` filter, so every transaction on the site is seen
	 * without each START TRANSACTION site having to opt in. A COMMIT releases
	 * the held mail once it has run (at the next query, mail or shutdown); a
	 * ROLLBACK drops it, because the change the mail announces never happened.
	 *
	 * @since 1.9.2
	 *
	 * @param string $query SQL about to run.
	 * @return string The same SQL.
	 */
	public static function track_transaction( $query ) {
		if ( self::$release_due ) {
			self::release_held_mail();
		}

		if ( ! is_string( $query ) || strlen( $query ) > 40 ) {
			return $query;
		}

		$sql = strtoupper( trim( $query, " \t\n\r;" ) );

		if ( 'START TRANSACTION' === $sql || 'BEGIN' === $sql ) {
			// A START inside an open transaction commits it implicitly in MySQL.
			self::$release_due    = self::$in_transaction && self::$held_mail;
			self::$in_transaction = true;
		} elseif ( 'COMMIT' === $sql ) {
			self::$in_transaction = false;
			self::$release_due    = (bool) self::$held_mail;
		} elseif ( 'ROLLBACK' === $sql ) {
			self::$in_transaction = false;
			self::$held_mail      = array();
		}

		return $query;
	}


	/**
	 * Is a transaction open on this request? A second START TRANSACTION would commit it implicitly, so a
	 * writer that needs one joins it instead (InvoiceService::assign()).
	 *
	 * @since 2.1.0
	 *
	 * @return bool
	 */
	public static function in_transaction(): bool {
		return self::$in_transaction;
	}

	/**
	 * Send the mail held for a committed transaction.
	 *
	 * Also bound to `shutdown`. Mail still held there, never released by a COMMIT, belongs to a transaction
	 * that never committed, which MySQL rolls back, so it is not sent.
	 *
	 * @since 1.9.2
	 *
	 * @return void
	 */
	public static function release_held_mail(): void {
		if ( ! self::$release_due ) {
			return;
		}

		$held              = self::$held_mail;
		self::$held_mail   = array();
		self::$release_due = false;

		foreach ( $held as $mail ) {
			self::deliver( $mail['email'], $mail['type'] );
		}
	}

	/**
	 * Record a failed send and queue one retry.
	 *
	 * Bound to `wp_mail_failed`. Every send in the plugin goes through
	 * wp_mail(), so this sees the plugin's own mail and anything else on the
	 * site; the audit row says which type it was when it was ours.
	 *
	 * @since 1.7.1
	 *
	 * @param \WP_Error $error Error raised by wp_mail().
	 * @return void
	 */
	public static function on_mail_failed( \WP_Error $error ): void {
		$data = (array) $error->get_error_data();
		$to   = implode( ', ', (array) ( $data['to'] ?? array() ) );

		/**
		 * Fires when wp_mail() fails, with which of our email types it was.
		 *
		 * @since 1.9.2
		 *
		 * @param \WP_Error $error    Error raised by wp_mail().
		 * @param string    $type     Our email type, or '' for mail that was not ours.
		 * @param bool      $is_retry Whether this was the scheduled retry.
		 */
		do_action( 'wpss_email_failed', $error, self::$sending_type, self::$retrying );

		// Only our own mail is retried. Another plugin's mail (a password
		// reset, a shop receipt) is that plugin's to retry, and queuing it
		// copied its contents into the actions table.
		if ( self::$retrying || '' === $to || '' === self::$sending_type ) {
			return;
		}

		Scheduler::schedule_single(
			self::RETRY_HOOK,
			time() + 10 * MINUTE_IN_SECONDS,
			array(
				self::stash_payload(
					array(
						$data['to'] ?? '',
						(string) ( $data['subject'] ?? '' ),
						(string) ( $data['message'] ?? '' ),
						$data['headers'] ?? array(),
					)
				),
			)
		);
	}

	/**
	 * Keep a scheduled job's payload out of its args.
	 *
	 * Stored as a transient (shortcut: a persistent object cache that evicts
	 * it loses that one job; move to a table if retries ever need a guarantee).
	 *
	 * @param array<int, mixed> $payload Job payload (positional).
	 * @return string Key to pass as the job's argument.
	 */
	private static function stash_payload( array $payload ): string {
		$key = wp_generate_uuid4();
		set_transient( self::PAYLOAD_PREFIX . $key, $payload, DAY_IN_SECONDS );

		return $key;
	}

	/**
	 * Take a stashed payload, once.
	 *
	 * @param string $key Key from stash_payload().
	 * @return array<int, mixed>|null Payload, or null when it is gone.
	 */
	private static function take_payload( string $key ): ?array {
		$payload = get_transient( self::PAYLOAD_PREFIX . $key );
		delete_transient( self::PAYLOAD_PREFIX . $key );

		return is_array( $payload ) ? $payload : null;
	}

	/**
	 * Resend a mail that failed. Runs once from Action Scheduler.
	 *
	 * @since 1.7.1
	 *
	 * Queued with one argument, the payload key. Jobs queued before 1.9.2
	 * carry the four mail arguments themselves.
	 *
	 * @param string|string[] $to      Payload key, or recipient(s) on a pre-1.9.2 job.
	 * @param string          $subject Subject (pre-1.9.2 job).
	 * @param string          $message Body (pre-1.9.2 job).
	 * @param string|string[] $headers Headers (pre-1.9.2 job).
	 * @return void
	 */
	public static function retry( $to, string $subject = '', string $message = '', $headers = array() ): void {
		if ( 1 === func_num_args() ) {
			$payload = self::take_payload( (string) $to );

			if ( null === $payload ) {
				return;
			}

			list( $to, $subject, $message, $headers ) = $payload;
		}

		self::$retrying = true;
		wp_mail( $to, $subject, $message, $headers );
		self::$retrying = false;
	}

	/**
	 * Get email content from template.
	 *
	 * @param string $type          Email type.
	 * @param array  $template_vars Template variables.
	 * @return string
	 */
	private function get_email_content( string $type, array $template_vars ): string {
		// A caller may name a template explicitly (NotificationService sends
		// every in-app row's mail through generic.php while keeping its own
		// type for the subject / header / toggle filters).
		$template_file = $this->get_template_file( (string) ( $template_vars['template'] ?? $type ) );

		if ( ! $template_file ) {
			return '';
		}

		// Get header.
		$header = $this->get_template_part( 'header', $template_vars );

		// Get body content.
		ob_start();
		extract( $template_vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		include $template_file;
		$body = ob_get_clean();

		// Get footer.
		$footer = $this->get_template_part( 'footer', $template_vars );

		return $header . $body . $footer;
	}

	/**
	 * Get template file path.
	 *
	 * Resolved by wpss_locate_template(), so the theme override and the wpss_get_template filter apply.
	 *
	 * @param string $type Email type.
	 * @return string|null
	 */
	private function get_template_file( string $type ): ?string {
		$template_name = $this->get_template_name( $type );

		$template = wpss_locate_template( 'emails/' . $template_name );

		return file_exists( $template ) ? $template : null;
	}

	/**
	 * Get template part (header/footer).
	 *
	 * @param string $part          Part name.
	 * @param array  $template_vars Template variables.
	 * @return string
	 */
	private function get_template_part( string $part, array $template_vars ): string {
		$template_name = "email-{$part}.php";

		$template_file = wpss_locate_template( 'emails/' . $template_name );

		if ( ! file_exists( $template_file ) ) {
			return '';
		}

		ob_start();
		extract( $template_vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		include $template_file;
		return ob_get_clean();
	}

	/**
	 * Get template file name for email type.
	 *
	 * @param string $type Email type.
	 * @return string
	 */
	private function get_template_name( string $type ): string {
		$templates = array(
			self::TYPE_NEW_ORDER              => 'new-order.php',
			self::TYPE_REQUIREMENTS_SUBMITTED => 'requirements-submitted.php',
			self::TYPE_ORDER_IN_PROGRESS      => 'order-in-progress.php',
			self::TYPE_DELIVERY_READY         => 'delivery-ready.php',
			self::TYPE_ORDER_COMPLETED        => 'order-completed.php',
			self::TYPE_REVISION_REQUESTED     => 'revision-requested.php',
			self::TYPE_NEW_MESSAGE            => 'new-message.php',
			self::TYPE_ORDER_CANCELLED        => 'order-cancelled.php',
			self::TYPE_DISPUTE_OPENED         => 'dispute-opened.php',
			self::TYPE_REQUIREMENTS_REMINDER  => 'requirements-reminder.php',
			self::TYPE_SELLER_LEVEL_PROMOTION => 'seller-level-promotion.php',
			self::TYPE_CANCELLATION_REQUESTED => 'cancellation-requested.php',
			self::TYPE_WITHDRAWAL_REQUESTED   => 'withdrawal-requested.php',
			self::TYPE_WITHDRAWAL_AUTO        => 'withdrawal-auto.php',
			self::TYPE_VENDOR_CONTACT         => 'vendor-contact.php',
			self::TYPE_WITHDRAWAL_APPROVED    => 'withdrawal-approved.php',
			self::TYPE_WITHDRAWAL_COMPLETED   => 'withdrawal-completed.php',
			self::TYPE_WITHDRAWAL_REJECTED    => 'withdrawal-rejected.php',
			self::TYPE_PROPOSAL_SUBMITTED     => 'generic.php',
			self::TYPE_PROPOSAL_ACCEPTED      => 'generic.php',
			self::TYPE_DISPUTE_ESCALATED      => 'dispute-escalated.php',
			self::TYPE_ADMIN_FILING           => 'generic.php',
			self::TYPE_MODERATION_APPROVED    => 'moderation-approved.php',
			self::TYPE_MODERATION_REJECTED    => 'moderation-rejected.php',
			self::TYPE_MODERATION_PENDING     => 'moderation-pending.php',
			self::TYPE_MODERATION_RESPONSE    => 'moderation-response.php',
			self::TYPE_TIP_RECEIVED           => 'tip-received.php',
			self::TYPE_REVIEW_RECEIVED        => 'review-received.php',
			self::TYPE_MILESTONE_PROPOSED     => 'milestone-proposed.php',
			self::TYPE_MILESTONE_PAID         => 'milestone-paid.php',
			self::TYPE_MILESTONE_SUBMITTED    => 'milestone-submitted.php',
			self::TYPE_MILESTONE_APPROVED     => 'milestone-approved.php',
			self::TYPE_MILESTONE_REVISION     => 'milestone-revision-requested.php',
			self::TYPE_EXTENSION_PROPOSED     => 'extension-proposed.php',
			self::TYPE_EXTENSION_APPROVED     => 'extension-approved.php',
			self::TYPE_EXTENSION_DECLINED     => 'extension-declined.php',
			self::TYPE_TEST_EMAIL             => 'test-email.php',
			self::TYPE_RECEIPT_SUBMITTED      => 'generic.php',
			self::TYPE_CHARGEBACK_OPENED      => 'generic.php',
			self::TYPE_RECEIPT_VERIFIED       => 'generic.php',
			self::TYPE_RECEIPT_REJECTED       => 'generic.php',
			self::TYPE_CANCELLATION_DECLINED  => 'generic.php',
			self::TYPE_VENDOR_APPROVED        => 'vendor-approved.php',
			self::TYPE_VENDOR_REJECTED        => 'vendor-rejected.php',
			self::TYPE_VENDOR_SUSPENDED       => 'vendor-suspended.php',
		);

		return $templates[ $type ] ?? 'generic.php';
	}

	/**
	 * Decode a sub-order's meta column safely.
	 *
	 * The {@see ServiceOrder} model already casts the `meta` column to an
	 * array on load, but raw rows pulled directly via wpdb hold the JSON
	 * string. This helper handles both shapes so callers (especially the
	 * send_milestone_* / send_extension_* dispatchers) get a consistent
	 * associative array regardless of which loader the order came through.
	 *
	 * @param object $order Order object (model or raw row).
	 * @return array<string, mixed>
	 */
	private function decode_order_meta( object $order ): array {
		$raw = $order->meta ?? null;
		if ( is_array( $raw ) ) {
			return $raw;
		}
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Get customer display name.
	 *
	 * @param int $customer_id Customer user ID.
	 * @return string
	 */
	private function get_customer_name( int $customer_id ): string {
		return wpss_get_member_display_name( $customer_id, __( 'Buyer', 'wp-sell-services' ) );
	}

	/**
	 * Get vendor display name.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return string
	 */
	private function get_vendor_name( int $vendor_id ): string {
		return wpss_get_member_display_name( $vendor_id, __( 'Vendor', 'wp-sell-services' ) );
	}

	/**
	 * Check if a given email type is enabled (static accessor).
	 *
	 * Allows external callers (EarningsService, ModerationService, etc.) to
	 * check the admin notification settings before sending direct wp_mail().
	 *
	 * @since 1.2.2
	 * @param string $type Email type or setting key.
	 * @return bool
	 */
	public static function is_type_enabled( string $type ): bool {
		return ( new self() )->is_email_type_enabled( $type );
	}

	/**
	 * Check if a given email type is enabled in admin notification settings.
	 *
	 * Reads the `wpss_notifications` option and maps email types to their
	 * corresponding setting keys. Returns false if the type is explicitly
	 * disabled, true otherwise (including when the setting doesn't exist,
	 * which preserves the default-enabled behavior).
	 *
	 * @since 1.2.1
	 * @param string $type Email type constant.
	 * @return bool True if the email type is enabled or has no setting, false if disabled.
	 */
	/**
	 * Map EmailService type constants to per-vendor preference category keys.
	 *
	 * VS11 (the 1.1 order-flow audit): vendors set high-level categories in
	 * their dashboard (orders / messages / completion / cancellation / disputes
	 * / tips / withdrawals / proposals). This array fans out each category to
	 * the underlying email types so a single "Mute new orders" toggle silences
	 * new_order + requirements_submitted + order_in_progress at once.
	 *
	 * Returns null if the type isn't owned by any user-controllable category
	 * (e.g. seller-level promotion is always sent).
	 *
	 * @since 1.1.0
	 * @param string $type EmailService type constant.
	 * @return string|null Preference category key, or null if not user-controllable.
	 */
	private function get_user_pref_category( string $type ): ?string {
		$type_to_category = array(
			self::TYPE_NEW_ORDER              => 'orders',
			self::TYPE_REQUIREMENTS_SUBMITTED => 'orders',
			self::TYPE_ORDER_IN_PROGRESS      => 'orders',
			self::TYPE_REQUIREMENTS_REMINDER  => 'orders',
			self::TYPE_DELIVERY_READY         => 'orders',
			self::TYPE_NEW_MESSAGE            => 'messages',
			self::TYPE_ORDER_COMPLETED        => 'completion',
			self::TYPE_REVISION_REQUESTED     => 'completion',
			self::TYPE_MILESTONE_REVISION     => 'completion',
			self::TYPE_ORDER_CANCELLED        => 'cancellation',
			self::TYPE_CANCELLATION_REQUESTED => 'cancellation',
			self::TYPE_DISPUTE_OPENED         => 'disputes',
			self::TYPE_TIP_RECEIVED           => 'tips',
			self::TYPE_REVIEW_RECEIVED        => 'completion',
			self::TYPE_WITHDRAWAL_REQUESTED   => 'withdrawals',
			self::TYPE_WITHDRAWAL_AUTO        => 'withdrawals',
			self::TYPE_WITHDRAWAL_APPROVED    => 'withdrawals',
			self::TYPE_WITHDRAWAL_COMPLETED   => 'withdrawals',
			self::TYPE_WITHDRAWAL_REJECTED    => 'withdrawals',
			// Proposal, milestone and extension emails are deliberately absent:
			// they carry a payment or a deadline, so they always send (the
			// preferences screen says so).
			// A receipt decision is news about the buyer's own order, so it
			// belongs to the category they already control for order updates -
			// not a new switch nobody knows to look for.
			self::TYPE_RECEIPT_SUBMITTED      => 'orders',
			self::TYPE_CHARGEBACK_OPENED      => 'disputes',
			self::TYPE_RECEIPT_VERIFIED       => 'orders',
			self::TYPE_RECEIPT_REJECTED       => 'orders',
			self::TYPE_CANCELLATION_DECLINED  => 'orders',
			self::TYPE_OFFLINE_ORDER_PLACED   => 'orders',
			// Plain (generic-template) types NotificationService sends.
			'review_reply'                    => 'completion',
			'dispute_escalated'               => 'disputes',
			'dispute_cancelled'               => 'disputes',
		);
		return $type_to_category[ $type ] ?? null;
	}

	/**
	 * Check whether a specific user has muted a category in their preferences.
	 *
	 * Returns true if the user has explicitly set the category to false.
	 * Returns false if the user hasn't saved prefs yet OR the category is enabled.
	 *
	 * Used by send() to skip email sending when the recipient has opted out.
	 *
	 * @since 1.1.0
	 * @param string $recipient_email Recipient's email address.
	 * @param string $type            EmailService type constant.
	 * @return bool True if the user opted out, false otherwise.
	 */
	private function recipient_muted_type( string $recipient_email, string $type ): bool {
		$category = $this->get_user_pref_category( $type );
		if ( null === $category ) {
			return false; // Not a user-controllable type — admin global setting still wins.
		}

		$user = get_user_by( 'email', $recipient_email );
		if ( ! $user ) {
			return false; // Anonymous recipient — no preferences to check.
		}

		$prefs = get_user_meta( $user->ID, 'wpss_email_preferences', true );
		if ( ! is_array( $prefs ) || ! array_key_exists( $category, $prefs ) ) {
			return false; // Default = enabled.
		}

		return false === $prefs[ $category ] || 0 === $prefs[ $category ] || '' === $prefs[ $category ];
	}

	/**
	 * Check whether an email type is enabled in the global `wpss_notifications`
	 * admin setting.
	 *
	 * The type => setting map lives in wpss_notification_type_settings(), shared
	 * with NotificationService. It used to be duplicated here, and the copies
	 * disagreed: `cancellation_requested` was gated on
	 * `notify_cancellation_requested` here and on `notify_order_cancelled` there,
	 * so one event answered to two checkboxes and each checkbox silenced half of
	 * it (Basecamp #10268056021). Unknown types stay enabled, so a newly-added
	 * email ships live until an owner is given a control for it.
	 *
	 * @param string $type One of the EmailService::TYPE_* constants.
	 * @return bool True when the type is enabled, false when disabled.
	 */
	private function is_email_type_enabled( string $type ): bool {
		return wpss_notification_type_allowed( $type );
	}
}
