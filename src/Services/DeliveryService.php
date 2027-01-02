<?php
/**
 * Delivery Service
 *
 * @package WPSellServices\Services
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Models\ServiceOrder;
use WPSellServices\Models\Message;

/**
 * Handles delivery business logic.
 *
 * @since 1.0.0
 */
class DeliveryService {

	/**
	 * Why the last submit() returned false, in words the seller can act on. Empty when
	 * the refusal was about the order, not the files.
	 *
	 * @var string
	 */
	private string $last_error = '';

	/**
	 * The reason the last submit() refused, or '' when it gave none.
	 *
	 * @return string
	 */
	public function get_last_error(): string {
		return $this->last_error;
	}

	/**
	 * Submit delivery for order.
	 *
	 * A file the site refuses (type, size) stops the whole delivery. It used to be logged and
	 * dropped, so the buyer received a delivery without the file the seller meant to send.
	 *
	 * @param int    $order_id    Order ID.
	 * @param string $message     Delivery message.
	 * @param array  $files       Delivery files.
	 * @return bool
	 */
	public function submit( int $order_id, string $message, array $files = array() ): bool {
		global $wpdb;

		$this->last_error = '';

		// A delivery with no words and no files tells the buyer nothing and, once accepted, releases the money.
		if ( '' === trim( wp_strip_all_tags( $message ) ) && empty( $files ) ) {
			$this->last_error = __( 'Add a message or a file to deliver.', 'wp-sell-services' );
			return false;
		}

		// One delivery per order at a time: a double click passed the status check twice and wrote
		// two rows with the same version. The named lock is released when the request ends.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', wpss_lock_name( 'wpss_delivery_' . $order_id ) ) ) ) {
			$this->last_error = __( 'This order is already being delivered. Please wait a moment.', 'wp-sell-services' );
			return false;
		}

		try {
			return $this->submit_locked( $order_id, $message, $files );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', wpss_lock_name( 'wpss_delivery_' . $order_id ) ) );
		}
	}

	/**
	 * The delivery itself, run while submit() holds the order's lock.
	 *
	 * @param int                      $order_id Order ID.
	 * @param string                   $message  Delivery message.
	 * @param array<int|string, mixed> $files Delivery files.
	 * @return bool
	 */
	private function submit_locked( int $order_id, string $message, array $files ): bool {
		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		// Validate order status allows delivery.
		if ( ! in_array( $order->status, array( ServiceOrder::STATUS_IN_PROGRESS, ServiceOrder::STATUS_REVISION_REQUESTED, ServiceOrder::STATUS_LATE ), true ) ) {
			$this->last_error = ServiceOrder::STATUS_PENDING_APPROVAL === $order->status
				? __( 'This order has already been delivered and is waiting for the buyer.', 'wp-sell-services' )
				: __( 'This order cannot receive a delivery in its current status.', 'wp-sell-services' );
			return false;
		}

		// A phased project is paid and delivered phase by phase: delivering it as a whole completed it with nothing paid.
		if ( ( new MilestoneService() )->is_contract( $order ) ) {
			$this->last_error = __( 'This project is delivered phase by phase. Open the paid phase and deliver it there.', 'wp-sell-services' );
			return false;
		}

		// Check every file before anything is stored, so a refusal leaves no half delivery.
		foreach ( $files as $file ) {
			$refused = wpss_check_upload( $file, 'delivery' );
			if ( null !== $refused ) {
				$this->last_error = sprintf( '%s: %s', sanitize_file_name( (string) ( $file['name'] ?? '' ) ), $refused->get_error_message() );
				return false;
			}
		}

		global $wpdb;
		$deliveries_table = $wpdb->prefix . 'wpss_deliveries';

		// Get version number.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$version_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$deliveries_table} WHERE order_id = %d",
				$order_id
			)
		);

		$version = $version_count + 1;

		// Process uploaded files.
		$processed_files = array();
		$failed_files    = array();

		foreach ( $files as $file ) {
			$processed = $this->process_file( $file, $order_id );
			if ( $processed ) {
				$processed_files[] = $processed;
			} else {
				$failed_files[] = $file['name'] ?? 'unknown';
				wpss_log( "Failed to process delivery file for order {$order_id}: " . ( $file['name'] ?? 'unknown' ), 'error' );
			}
		}

		if ( ! empty( $failed_files ) ) {
			wpss_log(
				sprintf( 'Order %d delivery: %d of %d files failed to process', $order_id, count( $failed_files ), count( $files ) ),
				'warning'
			);
			/* translators: %s: file names */
			$this->last_error = sprintf( __( 'These files could not be saved: %s. Nothing was delivered.', 'wp-sell-services' ), implode( ', ', $failed_files ) );
			$this->discard_files( $processed_files, $order_id );
			return false;
		}

		$delivery_data = array(
			'order_id'    => $order_id,
			'vendor_id'   => $order->vendor_id,
			'version'     => $version,
			'message'     => $message,
			'attachments' => $processed_files,
			'status'      => 'pending',
			'created_at'  => current_time( 'mysql', true ),
		);

		/**
		 * Filter delivery data before saving to the database.
		 *
		 * Allows modification of the delivery message, files, and other data
		 * before the delivery record is inserted.
		 *
		 * @since 1.1.0
		 * @param array $delivery_data Delivery data including message and attachments.
		 * @param int   $order_id      Order ID.
		 */
		$delivery_data = apply_filters( 'wpss_pre_submit_delivery', $delivery_data, $order_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$deliveries_table,
			array(
				'order_id'    => $delivery_data['order_id'],
				'vendor_id'   => $delivery_data['vendor_id'],
				'version'     => $delivery_data['version'],
				'message'     => $delivery_data['message'],
				'attachments' => wp_json_encode( $delivery_data['attachments'] ),
				'status'      => $delivery_data['status'],
				'created_at'  => $delivery_data['created_at'],
			),
			array( '%d', '%d', '%d', '%s', '%s', '%s', '%s' )
		);

		$delivery_id = (int) $wpdb->insert_id;

		if ( ! $delivery_id ) {
			$this->discard_files( $processed_files, $order_id );
			return false;
		}

		// Add delivery message to conversation.
		$conversation_service = new ConversationService();
		$conversation         = $conversation_service->get_by_order( $order_id );

		if ( $conversation ) {
			$conversation_service->send_message(
				$conversation->id,
				$order->vendor_id,
				$message,
				$processed_files,
				Message::TYPE_DELIVERY
			);
		}

		// Update order status - must succeed for delivery to be valid.
		$order_service  = new OrderService();
		$status_updated = $order_service->update_status( $order_id, ServiceOrder::STATUS_PENDING_APPROVAL );

		if ( ! $status_updated ) {
			// Roll the row back so a retry does not leave two deliveries with one version.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $deliveries_table, array( 'id' => $delivery_id ), array( '%d' ) );
			$this->discard_files( $processed_files, $order_id );
			wpss_log( "Delivery {$delivery_id} rolled back: status update to pending_approval failed for order {$order_id}.", 'error' );
			return false;
		}

		/**
		 * Fires when a delivery is submitted.
		 *
		 * @param int $delivery_id Delivery ID.
		 * @param int $order_id    Order ID.
		 */
		do_action( 'wpss_delivery_submitted', $delivery_id, $order_id );

		return $status_updated;
	}

	/**
	 * Accept delivery.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public function accept( int $order_id ): bool {
		$order = wpss_get_order( $order_id );

		if ( ! $order || ServiceOrder::STATUS_PENDING_APPROVAL !== $order->status || ( new MilestoneService() )->is_contract( $order ) ) {
			return false;
		}

		global $wpdb;
		$deliveries_table = $wpdb->prefix . 'wpss_deliveries';

		// Nothing delivered, nothing to accept: the buyer would be approving
		// blind and releasing the money (owner decision 2026-09-25, Basecamp
		// 10337217098). The order view hides Accept in this state too.
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$deliveries_table} WHERE order_id = %d LIMIT 1", $order_id ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return false;
		}

		// Mark latest delivery as accepted.

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$deliveries_table}
				SET status = 'accepted'
				WHERE order_id = %d AND status = 'pending'",
				$order_id
			)
		);

		// Complete order.
		$order_service  = new OrderService();
		$status_updated = $order_service->update_status( $order_id, ServiceOrder::STATUS_COMPLETED );

		if ( ! $status_updated ) {
			wpss_log( "Delivery accepted but status update to completed failed for order {$order_id}.", 'error' );
			return false;
		}

		/**
		 * Fires when delivery is accepted.
		 *
		 * @param int $order_id Order ID.
		 */
		do_action( 'wpss_delivery_accepted', $order_id );

		return true;
	}

	/**
	 * Request revision.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $reason   Revision reason.
	 * @return bool
	 */
	public function request_revision( int $order_id, string $reason ): bool {
		$order = wpss_get_order( $order_id );

		if ( ! $order || ! $order->can_request_revision() || ( new MilestoneService() )->is_contract( $order ) ) {
			return false;
		}

		if ( ! in_array( $order->status, array( ServiceOrder::STATUS_PENDING_APPROVAL, ServiceOrder::STATUS_DELIVERED ), true ) ) {
			return false;
		}

		// Retire the open delivery. This is the one revision path (dashboard
		// and REST): the REST action used to skip it, so the old delivery
		// stayed 'pending' and let the auto-complete sweep finish a re-delivered
		// order at once (Basecamp 10336731604).
		global $wpdb;
		$deliveries_table = $wpdb->prefix . 'wpss_deliveries';

		// responded_at is what the order timeline dates "Revision requested" by;
		// without it the event was dropped (Basecamp 10351458776).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$deliveries_table}
				SET status = 'revision_requested', responded_at = %s, response_message = %s
				WHERE order_id = %d AND status = 'pending'",
				current_time( 'mysql', true ),
				sanitize_textarea_field( $reason ),
				$order_id
			)
		);

		// Update order status - must succeed for revision to be valid. It also
		// records the reason on the conversation.
		$order_service  = new OrderService();
		$status_updated = $order_service->request_revision( $order_id, $reason );

		if ( ! $status_updated ) {
			wpss_log( "Revision request failed: status update for order {$order_id} did not succeed.", 'error' );
			return false;
		}

		// The revision gets its own deadline - the order's delivery time from
		// now - so it can be marked late like any delivery. The original
		// deadline has usually passed by the time a buyer reviews, so without
		// this every revision would read late at once (owner decision,
		// Basecamp 10336731826). original_deadline keeps the first one.
		$wpdb->update(
			$wpdb->prefix . 'wpss_orders',
			array( 'delivery_deadline' => gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql', true ) ) + $order_service->get_delivery_days( $order ) * DAY_IN_SECONDS ) ),
			array( 'id' => $order_id )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		/**
		 * Fires when revision is requested.
		 *
		 * @param int    $order_id Order ID.
		 * @param string $reason   Revision reason.
		 */
		do_action( 'wpss_revision_requested', $order_id, $reason );

		return true;
	}

	/**
	 * Get deliveries for order.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function get_order_deliveries( int $order_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_deliveries';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE order_id = %d ORDER BY created_at DESC",
				$order_id
			)
		);
	}

	/**
	 * Remove files already stored for a delivery that did not save.
	 *
	 * @since 2.0.0
	 *
	 * @param array<int,array<string,mixed>> $records  Records from process_file().
	 * @param int                            $order_id Order ID.
	 * @return void
	 */
	private function discard_files( array $records, int $order_id ): void {
		foreach ( $records as $record ) {
			wpss_discard_order_file( $record, $order_id );
		}
	}

	/**
	 * Process uploaded file.
	 *
	 * @param array $file     File data from $_FILES.
	 * @param int   $order_id Order ID for organization.
	 * @return array|null Processed file data.
	 */
	private function process_file( array $file, int $order_id ): ?array {
		// Everything this used to do by hand - type check, wp_handle_upload(),
		// an attachment post, a stored public URL - now lives in
		// wpss_store_order_file(), which also pushes to the configured cloud
		// provider and keeps the file out of the web root. Deliveries were the
		// reason cloud storage existed and never received a single file
		// (Basecamp 10239805812).

		/*
		 * The owner's Settings > Advanced rule. This checked a private 31-type
		 * allowlist and no size at all, so Max File Upload Size was ignored on
		 * the one surface where a vendor uploads the largest files (Basecamp
		 * 10304977538). svg/html/css/js stay out via the shipped default, which
		 * is the union of the old lists minus those carriers.
		 */
		if ( null !== wpss_check_upload( $file, 'delivery' ) ) {
			return null;
		}

		return wpss_store_order_file( $file, $order_id, 'delivery' );
	}
}
