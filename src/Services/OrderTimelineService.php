<?php
/**
 * Order activity timeline.
 *
 * @package WPSellServices
 * @since   1.4.0
 */

namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the "what happened on this order" event log.
 *
 * The order page renders a four-step progress tracker (placed, started,
 * delivered, completed). That is a *status* indicator, not a history: it shows
 * where an order is, never what was done to it, and it is hardcoded in the
 * template. This class answers the other question - the ordered list of things
 * that actually happened - so an order detail screen has an Activity tab that
 * agrees with the record rather than being reconstructed from notifications.
 *
 * Everything is derived from stored rows. There is no new table and nothing to
 * backfill, so orders created before 1.4.0 have the same history as new ones.
 *
 * @since 1.4.0
 */
class OrderTimelineService {

	/**
	 * The order's buyer and vendor: the only people it names to each other.
	 *
	 * @since 2.1.1
	 *
	 * @var int[]
	 */
	private array $people = array();

	/**
	 * Build the timeline for an order, oldest event first.
	 *
	 * @since 1.4.0
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, array<string, mixed>> Timeline events.
	 */
	public function get_timeline( int $order_id ): array {
		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return array();
		}

		$this->people = array( (int) $order->customer_id, (int) $order->vendor_id );
		$changes      = $this->recorded_changes( $order_id );
		$refunds      = $this->refund_events( $order, $changes );

		$events = array_merge(
			$this->lifecycle_events( $order, $changes ),
			$this->requirement_events( $order_id ),
			$this->delivery_events( $order_id ),
			$this->sub_order_events( $order_id ),
			$this->status_events( $changes, (bool) $refunds ),
			$refunds,
			// Owner rule: a chargeback is the site owner's alone; the buyer and the vendor are not told (Basecamp 10553225092).
			current_user_can( 'manage_options' ) ? $this->chargeback_events( $order ) : array()
		);

		// Oldest first: an activity log reads top-down in the order things
		// happened. Ties keep insertion order, which puts "order placed"
		// before a status change stamped the same second.
		usort(
			$events,
			static function ( array $a, array $b ): int {
				return strtotime( (string) $a['created_at'] ) <=> strtotime( (string) $b['created_at'] );
			}
		);

		return array_values( array_filter( $events, static fn( array $e ): bool => '' !== (string) $e['created_at'] ) );
	}

	/**
	 * Events derived from the order's own timestamp columns.
	 *
	 * @since 1.4.0
	 *
	 * @param object             $order   Order row.
	 * @param array<int, object> $changes Recorded changes, oldest first.
	 * @return array<int, array<string, mixed>>
	 */
	private function lifecycle_events( object $order, array $changes ): array {
		$customer = (int) ( $order->customer_id ?? 0 );
		$vendor   = (int) ( $order->vendor_id ?? 0 );

		$events = array();

		$events[] = $this->event( 'order_placed', $this->datetime( $order->created_at ?? null ), $customer, __( 'Order placed', 'wp-sell-services' ) );

		// A project paid in phases took no money itself; each phase is an event of its own.
		if ( ! empty( $order->paid_at ) && ( (float) ( $order->total ?? 0 ) > 0 || 'request' !== ( $order->platform ?? '' ) ) ) {
			$events[] = $this->event(
				'payment_received',
				$this->datetime( $order->paid_at ),
				0,
				sprintf(
					/* translators: %s: formatted order total. */
					__( 'Payment received (%s).', 'wp-sell-services' ),
					wpss_format_price( (float) ( $order->total ?? 0 ), (string) ( $order->currency ?? '' ) )
				)
			);
		}

		if ( ! empty( $order->started_at ) ) {
			$events[] = $this->event( 'work_started', $this->datetime( $order->started_at ), $vendor, __( 'Work started', 'wp-sell-services' ) );
		}

		$request = $order->get_cancellation_request();
		if ( ! empty( $request['requested_at'] ) ) {
			$reason   = wpss_get_cancellation_reason_label( (string) ( $request['reason'] ?? '' ) );
			$events[] = $this->event(
				'cancellation_requested',
				(string) $request['requested_at'],
				(int) ( $request['requested_by'] ?? 0 ),
				/* translators: %s: cancellation reason */
				'' !== $reason ? sprintf( __( 'Cancellation requested: %s', 'wp-sell-services' ), $reason ) : __( 'Cancellation requested', 'wp-sell-services' ),
				array( 'details' => (string) ( $request['note'] ?? '' ) )
			);
		}

		if ( ! empty( $order->completed_at ) ) {
			// The buyer, the owner or the waiting period can complete an order; with no record of who, name nobody.
			$completed = array_filter( $changes, static fn( object $c ): bool => 'completed' === $c->to_value );
			$events[]  = $this->event( 'order_completed', $this->datetime( $order->completed_at ), (int) ( end( $completed )->actor_id ?? 0 ), __( 'Order completed', 'wp-sell-services' ) );
		}

		return $events;
	}

	/**
	 * Requirement submissions.
	 *
	 * @since 1.4.0
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function requirement_events( int $order_id ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'wpss_order_requirements';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT submitted_at FROM {$table} WHERE order_id = %d", $order_id ) );

		$order    = wpss_get_order( $order_id );
		$customer = (int) ( $order->customer_id ?? 0 );

		$events = array();

		// The brief copied from a buyer request is not the buyer's answer until they confirm it.
		if ( $order && $order->is_request_order() && 'pending_requirements' === $order->status ) {
			return $events;
		}

		foreach ( $rows ?: array() as $row ) {
			$events[] = $this->event( 'requirements_submitted', (string) $row->submitted_at, $customer, __( 'Requirements submitted', 'wp-sell-services' ) );
		}

		return $events;
	}

	/**
	 * Deliveries and the buyer's response to them.
	 *
	 * @since 1.4.0
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function delivery_events( int $order_id ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'wpss_deliveries';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT vendor_id, version, status, responded_at, created_at FROM {$table} WHERE order_id = %d",
				$order_id
			)
		);

		$order    = wpss_get_order( $order_id );
		$customer = (int) ( $order->customer_id ?? 0 );

		$events = array();

		foreach ( $rows ?: array() as $row ) {
			$events[] = $this->event(
				'delivery_submitted',
				(string) $row->created_at,
				(int) $row->vendor_id,
				sprintf(
					/* translators: %d: delivery version number. */
					__( 'Delivery #%d submitted.', 'wp-sell-services' ),
					(int) $row->version
				)
			);

			if ( empty( $row->responded_at ) ) {
				continue;
			}

			// The buyer answered a delivery: accepted it, or sent it back.
			$accepted = in_array( (string) $row->status, array( 'accepted', 'approved' ), true );

			$events[] = $this->event(
				$accepted ? 'delivery_accepted' : 'revision_requested',
				(string) $row->responded_at,
				$customer,
				$accepted
					? __( 'Delivery accepted', 'wp-sell-services' )
					: __( 'Revision requested', 'wp-sell-services' )
			);
		}

		return $events;
	}

	/**
	 * Tips, extras and other sub-orders raised against this order.
	 *
	 * @since 1.4.0
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function sub_order_events( int $order_id ): array {
		global $wpdb;

		$table     = $wpdb->prefix . 'wpss_orders';
		$platforms = wpss_get_sub_order_platforms();

		if ( empty( $platforms ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $platforms ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT id, customer_id, platform, total, currency, payment_status, created_at
				FROM {$table}
				WHERE platform_order_id = %d AND platform IN ({$placeholders})",
				array_merge( array( $order_id ), $platforms )
			)
		);

		$events = array();

		foreach ( $rows ?: array() as $row ) {
			$events[] = $this->event(
				'sub_order_' . (string) $row->platform,
				(string) $row->created_at,
				(int) $row->customer_id,
				sprintf(
					/* translators: 1: sub-order type (tip, extra), 2: formatted amount. */
					__( '%1$s added (%2$s).', 'wp-sell-services' ),
					ucfirst( (string) $row->platform ),
					wpss_format_price( (float) $row->total, (string) $row->currency )
				)
			);
		}

		return $events;
	}

	/**
	 * What the audit log holds on this order's status and refunds, oldest first.
	 *
	 * @since 2.1.1
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, object>
	 */
	private function recorded_changes( int $order_id ): array {
		// shortcut: the newest 100 rows, far more than one order collects; page through them if that ever changes.
		$rows = ( new AuditLogService() )->query(
			array(
				'object_type' => 'order',
				'object_id'   => $order_id,
				'per_page'    => 100,
			)
		)['rows'];

		return array_reverse( array_filter( $rows, static fn( object $row ): bool => in_array( $row->event_type, array( 'order.status_change', 'order.refund', 'order.refund_pending' ), true ) ) );
	}

	/**
	 * Status changes, with who made them.
	 *
	 * Statuses already described by a richer event above are skipped, so the
	 * log does not say "Delivery #1 submitted" and "Status changed to
	 * delivered" one line apart for the same act.
	 *
	 * @since 1.4.0
	 *
	 * @param array<int, object> $changes     Recorded changes, oldest first.
	 * @param bool               $has_refunds Whether the refunds are listed with their amounts.
	 * @return array<int, array<string, mixed>>
	 */
	private function status_events( array $changes, bool $has_refunds ): array {
		$covered = array( 'pending_payment', 'pending_requirements', 'requirements_submitted', 'in_progress', 'delivered', 'pending_approval', 'revision_requested', 'cancellation_requested', 'completed' );

		if ( $has_refunds ) {
			array_push( $covered, 'refunded', 'partially_refunded' );
		}

		$events = array();

		foreach ( $changes as $change ) {
			$status = (string) $change->to_value;

			if ( 'order.status_change' !== $change->event_type || in_array( $status, $covered, true ) ) {
				continue;
			}

			$events[] = $this->event(
				'status_changed',
				(string) $change->created_at,
				(int) $change->actor_id,
				sprintf(
					/* translators: %s: human-readable order status. */
					__( 'Status changed to %s.', 'wp-sell-services' ),
					wpss_get_order_status_label( $status )
				),
				array( 'status' => $status )
			);
		}

		return $events;
	}

	/**
	 * Every refund on the order, each with its amount.
	 *
	 * The audit log has the refunds made here, with who made them, a cancellation's and "Mark refund sent"
	 * included. A refund made in WooCommerce or at Stripe is only on the order itself.
	 *
	 * @since 2.1.1
	 *
	 * @param object             $order   Order.
	 * @param array<int, object> $changes Recorded changes, oldest first.
	 * @return array<int, array<string, mixed>>
	 */
	private function refund_events( object $order, array $changes ): array {
		$events  = array();
		$logged  = array();
		$refunds = array();

		foreach ( $changes as $change ) {
			if ( 'order.status_change' !== $change->event_type ) {
				$amount    = (float) ( json_decode( (string) $change->context, true )['amount'] ?? 0 );
				$logged[]  = strtotime( $change->created_at );
				$refunds[] = array( (string) $change->created_at, (int) $change->actor_id, $amount, 'order.refund_pending' === $change->event_type );
			}
		}

		foreach ( (array) ( $order->meta['refund_events'] ?? array() ) as $refund ) {
			$at = (string) ( $refund['at'] ?? '' );

			// Both records of one refund are written in the same request, moments apart.
			if ( ! array_filter( $logged, static fn( int $time ): bool => abs( $time - (int) strtotime( $at ) ) <= 5 ) ) {
				$refunds[] = array( $at, 0, (float) ( $refund['amount'] ?? 0 ), false );
			}
		}

		foreach ( $refunds as list( $at, $by, $amount, $waiting ) ) {
			$events[] = $this->event(
				$waiting ? 'refund_pending' : 'refunded',
				$at,
				$by,
				sprintf(
					/* translators: %s: refunded amount. */
					$waiting ? __( 'Refund of %s on its way.', 'wp-sell-services' ) : __( 'Refund of %s sent.', 'wp-sell-services' ),
					wpss_format_price( $amount, (string) $order->currency )
				),
				array( 'amount' => $amount )
			);
		}

		return $events;
	}

	/**
	 * Bank chargebacks on the order: when each opened and how it closed.
	 *
	 * @since 2.0.0
	 *
	 * @param object $order Order.
	 * @return array<int, array<string, mixed>>
	 */
	private function chargeback_events( object $order ): array {
		$gateways = wpss()->get_payment_gateways();
		$events   = array();

		foreach ( ChargebackService::for_order( $order ) as $dispute_id => $c ) {
			$gateway = (string) ( $c['gateway'] ?? '' );
			$label   = isset( $gateways[ $gateway ] ) ? $gateways[ $gateway ]->get_name() : ucfirst( $gateway );
			$data    = array(
				'dispute_id' => (string) $dispute_id,
				'gateway'    => $gateway,
			);

			$events[] = $this->event(
				'chargeback_opened',
				(string) ( $c['opened_at'] ?? '' ),
				0,
				empty( $c['due_by'] )
					/* translators: %s: payment provider, e.g. Stripe */
					? sprintf( __( 'Chargeback opened at %s.', 'wp-sell-services' ), $label )
					/* translators: 1: payment provider, 2: date */
					: sprintf( __( 'Chargeback opened at %1$s. Evidence due %2$s.', 'wp-sell-services' ), $label, wpss_date_label( (string) $c['due_by'] ) ),
				$data
			);

			if ( ! empty( $c['closed_at'] ) ) {
				$messages = array(
					'won'  => __( 'Chargeback won. Nothing was taken back.', 'wp-sell-services' ),
					'lost' => __( 'Chargeback lost. The amount is recorded as a refund.', 'wp-sell-services' ),
				);
				$events[] = $this->event(
					'chargeback_closed',
					(string) $c['closed_at'],
					0,
					$messages[ $c['status'] ?? '' ] ?? __( 'Chargeback closed.', 'wp-sell-services' ),
					$data + array( 'outcome' => (string) ( $c['status'] ?? '' ) )
				);
			}
		}

		return $events;
	}

	/**
	 * Shape one timeline event.
	 *
	 * Every event carries the same keys whatever its type, so a client can
	 * render an unknown future type instead of breaking on it.
	 *
	 * @since 1.4.0
	 *
	 * @param string               $type       Event type slug.
	 * @param string               $created_at MySQL datetime.
	 * @param int                  $actor_id   User who acted, 0 for the system.
	 * @param string               $message    Plain-text description.
	 * @param array<string, mixed> $data       Optional type-specific payload.
	 * @return array<string, mixed>
	 */
	private function event( string $type, string $created_at, int $actor_id, string $message, array $data = array() ): array {
		return array(
			'type'       => $type,
			// ISO-8601 like every other date on the wire. The callers below all
			// hand over raw MySQL columns, so converting once here covers every
			// event type rather than each producer remembering to.
			'created_at' => wpss_rest_date( $created_at ),
			'actor'      => $this->actor( $actor_id ),
			'message'    => $message,
			'data'       => $data,
		);
	}

	/**
	 * Normalise a stored timestamp to a MySQL datetime string.
	 *
	 * The order model hydrates its date columns into DateTimeImmutable objects,
	 * while the sibling tables are read as raw rows and hand back strings. Both
	 * feed this timeline, so both are accepted here rather than each caller
	 * remembering which is which.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $value DateTimeInterface, MySQL datetime string, or null.
	 * @return string MySQL datetime, or '' when there is no usable value.
	 */
	private function datetime( $value ): string {
		if ( $value instanceof \DateTimeInterface ) {
			return $value->format( 'Y-m-d H:i:s' );
		}

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Describe the user behind an event.
	 *
	 * Delegates to the shared actor shape, so a timeline actor is the same
	 * object as a person named anywhere else in the API. A system event has
	 * no actor and returns null rather than a fake "System" user. The buyer and the
	 * vendor are not told which member of the site's team acted.
	 *
	 * @since 1.4.0
	 *
	 * @param int $user_id User ID, 0 for system-generated events.
	 * @return array<string, mixed>|null Null when the system did it.
	 */
	private function actor( int $user_id ): ?array {
		return in_array( $user_id, $this->people, true ) || current_user_can( 'manage_options' ) || current_user_can( 'wpss_manage_orders' ) ? wpss_rest_user( $user_id ) : null;
	}
}
