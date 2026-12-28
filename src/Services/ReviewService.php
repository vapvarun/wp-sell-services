<?php
/**
 * Review Service
 *
 * @package WPSellServices\Services
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Database\Repositories\ReviewRepository;
use WPSellServices\Models\Review;
use WPSellServices\Models\ServiceOrder;

/**
 * Handles review business logic.
 *
 * @since 1.0.0
 */
class ReviewService {

	/**
	 * Create review for order.
	 *
	 * @param int   $order_id    Order ID.
	 * @param int   $reviewer_id Reviewer user ID.
	 * @param array $data        Review data.
	 * @return Review|\WP_Error|null The review, WP_Error with a reason the buyer can act on, or null when refused.
	 */
	public function create( int $order_id, int $reviewer_id, array $data ): Review|\WP_Error|null {
		// One eligibility rule for every door (REST, AJAX, direct calls): can_review().
		if ( ! $this->can_review( $order_id, $reviewer_id )['can_review'] ) {
			return null;
		}

		$order = wpss_get_order( $order_id );

		// Validate rating.
		$rating = (int) ( $data['rating'] ?? 0 );
		if ( $rating < 1 || $rating > 5 ) {
			return null;
		}

		/**
		 * Filters review data before database insertion.
		 *
		 * Allows modification of review data before the review is created.
		 *
		 * @since 1.4.0
		 *
		 * @param array $data     Review data including rating, content, sub-ratings.
		 * @param int   $order_id Order ID the review belongs to.
		 */
		$data = apply_filters( 'wpss_pre_create_review', $data, $order_id );

		// A review says something: blank or whitespace-only text is refused with a reason
		// (owner decision: no character minimum). Checked after the filter, which may fill it.
		if ( '' === trim( wp_strip_all_tags( (string) ( $data['content'] ?? '' ) ) ) ) {
			return new \WP_Error( 'wpss_review_empty', __( 'Please write a few words about your experience.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_reviews';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$table,
			array(
				'order_id'             => $order_id,
				'service_id'           => $order->service_id,
				'reviewer_id'          => $reviewer_id,
				'reviewee_id'          => $order->vendor_id,
				'customer_id'          => $reviewer_id,
				'vendor_id'            => $order->vendor_id,
				'rating'               => $rating,
				'communication_rating' => self::sub_rating( $data['rating_communication'] ?? null ),
				'quality_rating'       => self::sub_rating( $data['rating_quality'] ?? null ),
				'delivery_rating'      => self::sub_rating( $data['rating_value'] ?? null ),
				'review'               => wp_kses_post( $data['content'] ?? '' ),
				'status'               => $this->requires_moderation() ? Review::STATUS_PENDING : Review::STATUS_APPROVED,
				'created_at'           => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		$review_id = (int) $wpdb->insert_id;

		if ( ! $review_id ) {
			// UNIQUE (order_id, review_type) since 1.7.1: a double submit that
			// slipped past has_review() is refused by the database, and the
			// review the buyer wanted already exists.
			return false !== stripos( (string) $wpdb->last_error, 'Duplicate entry' ) ? $this->get_by_order( $order_id ) : null;
		}

		// Update service and vendor ratings.
		$this->update_service_rating( $order->service_id );
		$this->update_vendor_rating( $order->vendor_id );

		// Note: Vendor notification is handled by the wpss_review_created hook
		// in Plugin.php which calls NotificationService::notify_review_received().
		// Do NOT create a notification here to avoid duplicate emails.

		/**
		 * Fires when review is created.
		 *
		 * @param int $review_id Review ID.
		 * @param int $order_id  Order ID.
		 */
		do_action( 'wpss_review_created', $review_id, $order_id );

		return $this->get( $review_id );
	}

	/**
	 * Add a review an admin brings in for a vendor: no order behind it.
	 *
	 * The one door for imported reviews (admin form, CSV and REST all call it).
	 * It skips what create() enforces for a real purchase - completed order,
	 * buyer identity, review window - because there is no order, and it does not
	 * fire wpss_review_created, so nobody is emailed about a review that was
	 * typed in by the site owner. order_id stays NULL, which the unique key
	 * allows many times; the ratings are recounted exactly as create() does.
	 *
	 * @since 1.9.1
	 *
	 * @param int                  $vendor_id  Vendor user ID.
	 * @param int                  $service_id Service the review is about; must be the vendor's.
	 * @param array<string, mixed> $data       reviewer_name, rating (1-5), content, date (optional, Y-m-d in the site timezone, not in the future).
	 * @param bool                 $dry_run    Run every check and save nothing.
	 * @return Review|true|\WP_Error The review, true for a dry run that would succeed, or why not.
	 */
	public function create_imported( int $vendor_id, int $service_id, array $data, bool $dry_run = false ) {
		$service = get_post( $service_id );

		if ( ! $service || 'wpss_service' !== $service->post_type || (int) $service->post_author !== $vendor_id || ! wpss_is_vendor( $vendor_id ) ) {
			return new \WP_Error( 'wpss_import_review_service', __( 'Pick a service that belongs to this vendor.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$name   = sanitize_text_field( (string) ( $data['reviewer_name'] ?? '' ) );
		$rating = (int) ( $data['rating'] ?? 0 );

		if ( '' === $name || $rating < 1 || $rating > 5 ) {
			return new \WP_Error( 'wpss_import_review_data', __( 'A reviewer name and a rating from 1 to 5 are required.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		// A CSV date has no zone: it is the site's local day, stored in UTC.
		$date = trim( (string) ( $data['date'] ?? '' ) );
		$when = wpss_datetime_input_to_utc( $date );
		$now  = current_time( 'mysql', true );

		// Only year-month-day: 12/05/2026 is May in one country and December in another, and a guess would be stored for good.
		if ( '' !== $date && ( null === $when || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?!\d)/', $date, $part ) || ! checkdate( (int) $part[2], (int) $part[3], (int) $part[1] ) ) ) {
			return new \WP_Error( 'wpss_import_review_date', __( 'This date cannot be read. Write it as year-month-day, for example 2026-05-12, or leave it empty for today.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}
		if ( null !== $when && $when > $now ) {
			return new \WP_Error( 'wpss_import_review_date', __( 'This date is in the future. Write the day the review was given as year-month-day, for example 2026-05-12, or leave it empty for today.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$content = wp_kses_post( (string) ( $data['content'] ?? '' ) );
		$repo    = new ReviewRepository();

		if ( $repo->imported_exists( $vendor_id, $service_id, $name, $content ) ) {
			return new \WP_Error( 'wpss_import_review_duplicate', __( 'This review is already imported for this service.', 'wp-sell-services' ), array( 'status' => 409 ) );
		}

		if ( $dry_run ) {
			return true;
		}

		$review_id = $repo->insert(
			array(
				'service_id'    => $service_id,
				'reviewer_id'   => 0,
				'reviewer_name' => $name,
				'reviewee_id'   => $vendor_id,
				'customer_id'   => 0,
				'vendor_id'     => $vendor_id,
				'rating'        => $rating,
				'review'        => $content,
				'status'        => Review::STATUS_APPROVED,
				'created_at'    => $when ?? $now,
			)
		);

		if ( ! $review_id ) {
			return new \WP_Error( 'wpss_import_review_failed', __( 'The review could not be saved.', 'wp-sell-services' ), array( 'status' => 500 ) );
		}

		$this->update_service_rating( $service_id );
		$this->update_vendor_rating( $vendor_id );

		/**
		 * Fires after a review is imported (no order behind it).
		 *
		 * @since 1.9.2
		 *
		 * @param int $review_id  Review ID.
		 * @param int $vendor_id  Vendor reviewed.
		 * @param int $service_id Service reviewed.
		 * @param int $rating     Stars.
		 */
		do_action( 'wpss_review_imported', (int) $review_id, $vendor_id, $service_id, $rating );

		return $this->get( $review_id );
	}

	/**
	 * Moderate a review. The one writer of reviews.status for admin decisions.
	 *
	 * @since 1.7.1
	 *
	 * @param int    $review_id  Review ID.
	 * @param string $new_status Review::STATUS_APPROVED, STATUS_REJECTED or STATUS_PENDING.
	 * @return bool True when the row was updated.
	 */
	public function moderate( int $review_id, string $new_status ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_reviews';

		if ( ! in_array( $new_status, array_keys( Review::get_statuses() ), true ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT status, service_id, vendor_id FROM {$table} WHERE id = %d", $review_id ) );

		if ( ! $row ) {
			return false;
		}

		$old = $row->status;

		// Nothing to change: no audit row, no hook.
		if ( $old === $new_status ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update( $table, array( 'status' => $new_status ), array( 'id' => $review_id ), array( '%s' ), array( '%d' ) );

		if ( false === $updated ) {
			return false;
		}

		// The star averages count approved rows only, so every status change refreshes them here
		// - the one writer - rather than in a listener that only loads on admin screens.
		\WPSellServices\API\ReviewsController::update_rating_cache( (int) $row->service_id, (int) $row->vendor_id );

		/**
		 * Fires after an admin moderates a review from the queue.
		 *
		 * @since 1.2.0
		 *
		 * @param int    $review_id  Moderated review ID.
		 * @param string $new_status New review status.
		 * @param string $old_status Status before (since 1.9.2).
		 */
		do_action( 'wpss_review_moderated', $review_id, $new_status, (string) $old );

		return true;
	}

	/**
	 * Get review by ID.
	 *
	 * @param int $review_id Review ID.
	 * @return Review|null
	 */
	public function get( int $review_id ): ?Review {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_reviews';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE id = %d",
				$review_id
			)
		);

		return $row ? Review::from_db( $row ) : null;
	}

	/**
	 * The buyer's review of an order.
	 *
	 * A vendor's review of the buyer on the same order is another row (unique key: order_id + review_type).
	 *
	 * @param int $order_id Order ID.
	 * @return Review|null
	 */
	public function get_by_order( int $order_id ): ?Review {
		$row = ( new ReviewRepository() )->get_by_order( $order_id );

		return $row ? Review::from_db( $row ) : null;
	}

	/**
	 * Has the buyer reviewed this order?
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public function has_review( int $order_id ): bool {
		return ( new ReviewRepository() )->order_has_review( $order_id );
	}

	/**
	 * Get reviews for service.
	 *
	 * @param int   $service_id Service ID.
	 * @param array $args       Query args.
	 * @return Review[]
	 */
	public function get_service_reviews( int $service_id, array $args = array() ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_reviews';

		$defaults = array(
			'status' => Review::STATUS_APPROVED,
			'limit'  => 10,
			'offset' => 0,
		);

		$args = wp_parse_args( $args, $defaults );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				WHERE service_id = %d AND status = %s
				ORDER BY created_at DESC, id DESC
				LIMIT %d OFFSET %d",
				$service_id,
				$args['status'],
				$args['limit'],
				$args['offset']
			)
		);

		return array_map( fn( $row ) => Review::from_db( $row ), $rows );
	}

	/**
	 * Get reviews for vendor.
	 *
	 * @param int   $vendor_id Vendor user ID.
	 * @param array $args      Query args.
	 * @return Review[]
	 */
	public function get_vendor_reviews( int $vendor_id, array $args = array() ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_reviews';

		$defaults = array(
			'status' => Review::STATUS_APPROVED,
			'limit'  => 10,
			'offset' => 0,
		);

		$args = wp_parse_args( $args, $defaults );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				WHERE vendor_id = %d AND status = %s
				ORDER BY created_at DESC, id DESC
				LIMIT %d OFFSET %d",
				$vendor_id,
				$args['status'],
				$args['limit'],
				$args['offset']
			)
		);

		return array_map( fn( $row ) => Review::from_db( $row ), $rows );
	}

	/**
	 * Count a vendor's reviews, for the dashboard paginator.
	 *
	 * @since 1.7.1
	 *
	 * @param int    $vendor_id Vendor user ID.
	 * @param string $status    Review status to count.
	 * @return int
	 */
	public function count_vendor_reviews( int $vendor_id, string $status = Review::STATUS_APPROVED ): int {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_reviews';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE vendor_id = %d AND status = %s", $vendor_id, $status )
		);
	}

	/**
	 * Add vendor response to review.
	 *
	 * @param int    $review_id Review ID.
	 * @param int    $vendor_id Vendor user ID.
	 * @param string $response  Response content.
	 * @return bool
	 */
	public function add_response( int $review_id, int $vendor_id, string $response ): bool {
		$review = $this->get( $review_id );

		if ( ! $review || $review->reviewed_id !== $vendor_id ) {
			return false;
		}

		if ( $review->has_response() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_reviews';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->update(
			$table,
			array(
				'vendor_reply'    => wp_kses_post( $response ),
				'vendor_reply_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $review_id )
		);
	}

	/**
	 * Update service rating.
	 *
	 * @param int $service_id Service ID.
	 * @return void
	 */
	private function update_service_rating( int $service_id ): void {
		wpss_recount_service_rating( $service_id );
	}

	/**
	 * Update vendor rating.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return void
	 */
	private function update_vendor_rating( int $vendor_id ): void {
		global $wpdb;

		$vendors_table = $wpdb->prefix . 'wpss_vendor_profiles';
		$stats         = ( new ReviewRepository() )->rating_stats( 'vendor_id', $vendor_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$vendors_table,
			array(
				'avg_rating'    => round( $stats['average'], 2 ),
				'total_reviews' => $stats['count'],
			),
			array( 'user_id' => $vendor_id )
		);
	}

	/**
	 * Check if reviews require moderation.
	 *
	 * @return bool
	 */
	private function requires_moderation(): bool {
		// Stored in the wpss_vendor settings array beside the service
		// moderation toggle - the old standalone wpss_moderate_reviews
		// option never had a writer (Basecamp #9985174862).
		$moderate = (bool) wpss_get_option( 'vendor', 'moderate_reviews' );

		// One rule for the website form and REST: the filter used to be read by REST only.
		return ! apply_filters( 'wpss_auto_approve_reviews', ! $moderate );
	}

	/**
	 * Optional Communication / Quality / Value rating: 1-5, or null when left blank.
	 *
	 * @param mixed $value Raw submitted value.
	 */
	public static function sub_rating( $value ): ?int {
		$value = (int) $value;
		return $value >= 1 && $value <= 5 ? $value : null;
	}

	/**
	 * Check if order is within the review time window.
	 *
	 * Reviews can only be submitted within a configurable number of days
	 * after the order is completed.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return bool True if within window, false if expired.
	 */
	public function is_within_review_window( ServiceOrder $order ): bool {
		// If no completion date, check is invalid.
		if ( ! $order->completed_at ) {
			return false;
		}

		// 0 or negative means unlimited time to review.
		if ( $this->get_review_window_days() <= 0 ) {
			return true;
		}

		$deadline = $this->get_review_deadline( $order );

		if ( ! $deadline instanceof \DateTimeImmutable ) {
			return false;
		}

		return new \DateTimeImmutable() <= $deadline;
	}

	/**
	 * The moment the review window closes for an order.
	 *
	 * One deadline, computed once. The permission gate and the "N days left"
	 * notice used to work it out separately, which is how they came to
	 * disagree: the gate compared timestamps while the notice compared whole
	 * days, so with a one-day window a buyer was told "0 days left" for the
	 * first 22 hours of the 24 they actually had.
	 *
	 * The string branch below is belt-and-braces: ServiceOrder::$completed_at
	 * is typed ?DateTimeImmutable, so it cannot currently arrive as a string.
	 * It is kept because the gate already carried it and it costs nothing.
	 *
	 * @since 1.7.1
	 *
	 * @param ServiceOrder $order Order object.
	 * @return \DateTimeImmutable|null Null when the order has no usable
	 *                                 completion date, or the window is
	 *                                 unlimited.
	 */
	public function get_review_deadline( ServiceOrder $order ): ?\DateTimeImmutable {
		if ( ! $order->completed_at ) {
			return null;
		}

		$window_days = $this->get_review_window_days();

		if ( $window_days <= 0 ) {
			return null;
		}

		$completed_at = $order->completed_at;

		if ( is_string( $completed_at ) ) {
			try {
				$completed_at = new \DateTimeImmutable( $completed_at );
			} catch ( \Exception $e ) {
				return null;
			}
		}

		if ( ! $completed_at instanceof \DateTimeImmutable ) {
			return null;
		}

		return $completed_at->modify( "+{$window_days} days" );
	}

	/**
	 * Get the review time window in days.
	 *
	 * @return int Number of days. 0 = unlimited.
	 */
	public function get_review_window_days(): int {
		$days = (int) wpss_get_option( 'orders', 'review_window_days' );

		/**
		 * Filter the review time window in days.
		 *
		 * @param int $days Number of days. 0 = unlimited.
		 */
		return (int) apply_filters( 'wpss_review_window_days', $days );
	}

	/**
	 * Get remaining days to review an order.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return int|null Days remaining, 0 if expired, null if unlimited.
	 */
	public function get_remaining_review_days( ServiceOrder $order ): ?int {
		if ( ! $order->completed_at ) {
			return 0;
		}

		// 0 means unlimited.
		if ( $this->get_review_window_days() <= 0 ) {
			return null;
		}

		$deadline = $this->get_review_deadline( $order );

		if ( ! $deadline instanceof \DateTimeImmutable ) {
			return 0;
		}

		$now = new \DateTimeImmutable();

		if ( $now > $deadline ) {
			return 0;
		}

		// Round the part-day UP. This number is only ever shown while the
		// window is still open, so 0 is the one answer it must never give -
		// and it did, for every buyer with less than a full day to go.
		$remaining = $deadline->getTimestamp() - $now->getTimestamp();

		return max( 1, (int) ceil( $remaining / DAY_IN_SECONDS ) );
	}

	/**
	 * Check if customer can review an order.
	 *
	 * Verifies all conditions: order completed, no existing review, within time window.
	 *
	 * @param int $order_id    Order ID.
	 * @param int $reviewer_id Reviewer user ID.
	 * @return array{can_review: bool, reason: string}
	 */
	public function can_review( int $order_id, int $reviewer_id ): array {
		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return array(
				'can_review' => false,
				'reason'     => __( 'Order not found.', 'wp-sell-services' ),
			);
		}

		// A tip, extension or milestone phase belongs to its main order, which takes the one review.
		if ( in_array( (string) $order->platform, wpss_get_sub_order_platforms(), true ) ) {
			return array(
				'can_review' => false,
				'reason'     => __( 'Reviews are left on the main order, not on its tips, extensions or milestone phases.', 'wp-sell-services' ),
			);
		}

		if ( ServiceOrder::STATUS_COMPLETED !== $order->status ) {
			return array(
				'can_review' => false,
				'reason'     => __( 'Order must be completed before leaving a review.', 'wp-sell-services' ),
			);
		}

		if ( $order->customer_id !== $reviewer_id ) {
			return array(
				'can_review' => false,
				'reason'     => __( 'Only the buyer can review this order.', 'wp-sell-services' ),
			);
		}

		// A suspended or closed member leaves no new review; say so instead of "try again".
		$standing = wpss_account_status_block( $reviewer_id );
		if ( $standing ) {
			return array(
				'can_review' => false,
				'reason'     => $standing->get_error_message(),
			);
		}

		if ( $this->has_review( $order_id ) ) {
			return array(
				'can_review' => false,
				'reason'     => __( 'You have already reviewed this order.', 'wp-sell-services' ),
			);
		}

		if ( ! $this->is_within_review_window( $order ) ) {
			$window_days = $this->get_review_window_days();
			return array(
				'can_review' => false,
				'reason'     => sprintf(
					/* translators: %d: number of days */
					__( 'The review period has expired. Reviews must be submitted within %d days of order completion.', 'wp-sell-services' ),
					$window_days
				),
			);
		}

		return array(
			'can_review' => true,
			'reason'     => '',
		);
	}
}
