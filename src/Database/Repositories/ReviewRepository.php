<?php
/**
 * Review Repository
 *
 * Database operations for reviews.
 *
 * @package WPSellServices\Database\Repositories
 * @since   1.0.0
 */

namespace WPSellServices\Database\Repositories;

defined( 'ABSPATH' ) || exit;

/**
 * ReviewRepository class.
 *
 * @since 1.0.0
 */
class ReviewRepository extends AbstractRepository {

	/**
	 * Allowed columns for ordering and filtering.
	 *
	 * @var array<string>
	 */
	protected array $allowed_columns = array(
		'id',
		'order_id',
		'service_id',
		'reviewer_id',
		'vendor_id',
		'rating',
		'status',
		'review_type',
		'helpful_count',
		'created_at',
		'updated_at',
	);

	/**
	 * Get the table name.
	 *
	 * @return string Table name.
	 */
	protected function get_table_name(): string {
		return $this->table_name( 'reviews' );
	}

	/**
	 * Whether an admin-imported review with this reviewer and text already exists.
	 *
	 * Imported reviews have no order, so the unique key cannot stop a repeat;
	 * this is the one check every import path shares.
	 *
	 * @since 1.9.1
	 *
	 * @param int    $vendor_id     Vendor user ID.
	 * @param int    $service_id    Service post ID.
	 * @param string $reviewer_name Reviewer name.
	 * @param string $content       Review text.
	 * @return bool
	 */
	public function imported_exists( int $vendor_id, int $service_id, string $reviewer_name, string $content ): bool {
		return (bool) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT id FROM {$this->table} WHERE order_id IS NULL AND vendor_id = %d AND service_id = %d AND reviewer_name = %s AND review = %s LIMIT 1",
				$vendor_id,
				$service_id,
				$reviewer_name,
				$content
			)
		);
	}

	/**
	 * Average rating and count of the approved buyer reviews for a vendor or service.
	 *
	 * The one query behind every stored and displayed rating, so the vendor card,
	 * the REST stats, seller levels and the profile row cannot disagree on which
	 * reviews count.
	 *
	 * @param string $column 'vendor_id' or 'service_id'.
	 * @param int    $id     Vendor user ID or service post ID.
	 * @return array{average: float, count: int}
	 */
	public function rating_stats( string $column, int $id ): array {
		$column = 'service_id' === $column ? 'service_id' : 'vendor_id';

		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT AVG(rating) AS average, COUNT(*) AS total FROM {$this->table} WHERE {$column} = %d AND status = 'approved' AND review_type = 'customer_to_vendor'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column is whitelisted above.
				$id
			)
		);

		return array(
			'average' => (float) ( $row->average ?? 0 ),
			'count'   => (int) ( $row->total ?? 0 ),
		);
	}

	/**
	 * How many of the reviews rating_stats() counts gave each star: the one per-star split, so the bars always
	 * add up to the count beside them.
	 *
	 * @since 2.1.0
	 *
	 * @param string $column 'service_id' or 'vendor_id'.
	 * @param int    $id     Service or vendor ID.
	 * @return array<int, int> Star (5 down to 1) => reviews.
	 */
	public function rating_breakdown( string $column, int $id ): array {
		$column = 'service_id' === $column ? 'service_id' : 'vendor_id';
		$rows   = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT rating, COUNT(*) AS total FROM {$this->table} WHERE {$column} = %d AND status = 'approved' AND review_type = 'customer_to_vendor' GROUP BY rating", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column is whitelisted above.
				$id
			)
		);
		$stars  = array_fill_keys( array( 5, 4, 3, 2, 1 ), 0 );
		foreach ( (array) $rows as $row ) {
			if ( isset( $stars[ (int) $row->rating ] ) ) {
				$stars[ (int) $row->rating ] = (int) $row->total;
			}
		}

		return $stars;
	}

	/**
	 * Get reviews for a service.
	 *
	 * @param int                  $service_id Service post ID.
	 * @param array<string, mixed> $args       Query arguments.
	 * @return array<object> Array of reviews.
	 */
	public function get_by_service( int $service_id, array $args = array() ): array {
		$defaults = array(
			'status'  => 'approved',
			'orderby' => 'created_at',
			'order'   => 'DESC',
			'limit'   => 10,
			'offset'  => 0,
		);

		$args = wp_parse_args( $args, $defaults );

		// Validate ORDER BY and ORDER against whitelist.
		$orderby = $this->validate_orderby( $args['orderby'] );
		$order   = $this->validate_order( $args['order'] );

		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table}
				WHERE service_id = %d AND status = %s AND review_type = 'customer_to_vendor'
				ORDER BY {$orderby} {$order}, id {$order}
				LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$service_id,
				$args['status'],
				$args['limit'],
				$args['offset']
			)
		);
	}

	/**
	 * Get reviews for a vendor.
	 *
	 * @param int                  $vendor_id Vendor user ID.
	 * @param array<string, mixed> $args      Query arguments.
	 * @return array<object> Array of reviews.
	 */
	public function get_by_vendor( int $vendor_id, array $args = array() ): array {
		$defaults = array(
			'status'  => 'approved',
			'orderby' => 'created_at',
			'order'   => 'DESC',
			'limit'   => 10,
			'offset'  => 0,
		);

		$args = wp_parse_args( $args, $defaults );

		// Validate ORDER BY and ORDER against whitelist.
		$orderby = $this->validate_orderby( $args['orderby'] );
		$order   = $this->validate_order( $args['order'] );

		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table}
				WHERE vendor_id = %d AND status = %s AND review_type = 'customer_to_vendor'
				ORDER BY {$orderby} {$order}, id {$order}
				LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$vendor_id,
				$args['status'],
				$args['limit'],
				$args['offset']
			)
		);
	}

	/**
	 * Get review by order ID.
	 *
	 * @param int    $order_id    Order ID.
	 * @param string $review_type Review type.
	 * @return object|null Review object or null.
	 */
	public function get_by_order( int $order_id, string $review_type = 'customer_to_vendor' ): ?object {
		$result = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table}
				WHERE order_id = %d AND review_type = %s",
				$order_id,
				$review_type
			)
		);

		return $result ?: null;
	}

	/**
	 * Check if order has been reviewed.
	 *
	 * @param int    $order_id    Order ID.
	 * @param string $review_type Review type.
	 * @return bool True if reviewed.
	 */
	public function order_has_review( int $order_id, string $review_type = 'customer_to_vendor' ): bool {
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table}
				WHERE order_id = %d AND review_type = %s",
				$order_id,
				$review_type
			)
		);

		return (int) $count > 0;
	}

	/**
	 * Get rating summary for a vendor.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return array<string, mixed> Rating summary.
	 */
	public function get_vendor_rating_summary( int $vendor_id ): array {
		$cache_key = 'wpss_vendor_rating_' . $vendor_id;
		$result    = get_transient( $cache_key );

		if ( false !== $result ) {
			return $result;
		}

		$summary = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT
					COUNT(*) as total_reviews,
					AVG(rating) as average_rating,
					AVG(communication_rating) as avg_communication,
					AVG(quality_rating) as avg_quality,
					AVG(delivery_rating) as avg_delivery
				FROM {$this->table}
				WHERE vendor_id = %d AND status = 'approved' AND review_type = 'customer_to_vendor'",
				$vendor_id
			),
			ARRAY_A
		);

		$result = array(
			'total_reviews'     => (int) ( $summary['total_reviews'] ?? 0 ),
			'average_rating'    => round( (float) ( $summary['average_rating'] ?? 0 ), 1 ),
			'avg_communication' => round( (float) ( $summary['avg_communication'] ?? 0 ), 1 ),
			'avg_quality'       => round( (float) ( $summary['avg_quality'] ?? 0 ), 1 ),
			'avg_delivery'      => round( (float) ( $summary['avg_delivery'] ?? 0 ), 1 ),
		);

		set_transient( $cache_key, $result, HOUR_IN_SECONDS );

		return $result;
	}

	/**
	 * Get reviews pending moderation.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<object> Array of reviews.
	 */
	public function get_pending_moderation( array $args = array() ): array {
		$defaults = array(
			'limit'  => 20,
			'offset' => 0,
		);

		$args = wp_parse_args( $args, $defaults );

		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table}
				WHERE status = 'pending'
				ORDER BY created_at ASC
				LIMIT %d OFFSET %d",
				$args['limit'],
				$args['offset']
			)
		);
	}


	/**
	 * Clear rating summary cache for a service and/or vendor.
	 *
	 * @param int|null $service_id Service ID to clear cache for.
	 * @param int|null $vendor_id  Vendor ID to clear cache for.
	 * @return void
	 */
	public function clear_rating_cache( ?int $service_id = null, ?int $vendor_id = null ): void {
		if ( null !== $service_id ) {
			delete_transient( 'wpss_service_rating_' . $service_id );
		}
		if ( null !== $vendor_id ) {
			delete_transient( 'wpss_vendor_rating_' . $vendor_id );
		}
	}

	/**
	 * Insert a review and clear related caches.
	 *
	 * @param array<string, mixed> $data   Review data.
	 * @param array<string>        $format Optional format array for wpdb->insert.
	 * @return int|false Inserted ID or false on failure.
	 */
	public function insert( array $data, array $format = array() ): int|false {
		$result = parent::insert( $data, $format );

		if ( $result ) {
			// Clear caches after successful insert.
			$this->clear_rating_cache(
				$data['service_id'] ?? null,
				$data['vendor_id'] ?? null
			);
		}

		return $result;
	}
}
