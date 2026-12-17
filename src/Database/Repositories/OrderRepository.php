<?php
/**
 * Order Repository
 *
 * Database operations for orders.
 *
 * @package WPSellServices\Database\Repositories
 * @since   1.0.0
 */

namespace WPSellServices\Database\Repositories;

defined( 'ABSPATH' ) || exit;

/**
 * OrderRepository class.
 *
 * @since 1.0.0
 */
class OrderRepository extends AbstractRepository {

	/**
	 * Allowed columns for ordering and filtering.
	 *
	 * @var array<string>
	 */
	protected array $allowed_columns = array(
		'id',
		'order_number',
		'service_id',
		'package_id',
		'customer_id',
		'vendor_id',
		'status',
		'total',
		'created_at',
		'updated_at',
		'delivery_deadline',
		'completed_at',
	);

	/**
	 * Get the table name.
	 *
	 * @return string Table name.
	 */
	protected function get_table_name(): string {
		return $this->table_name( 'orders' );
	}

	/**
	 * Insert an order, keeping platform_order_ref in step with platform_order_id.
	 *
	 * The ref must mirror platform_order_id on every numeric rail, and that
	 * invariant is the whole reason a single lookup can serve both numeric
	 * and string rails. Deriving it here rather than at the call sites is
	 * deliberate: there are eight places that insert an order with a platform id
	 * (four rails plus tips, milestones, extensions and buyer-request conversion),
	 * every one of them would have to remember, and the failure mode of forgetting
	 * is invisible — the order inserts fine and simply never resolves by ref
	 * later, which surfaces as a duplicate order on webhook replay rather than as
	 * an error anyone would notice.
	 *
	 * A caller that supplies its own ref keeps it: that is how SureCart stores
	 * 'ord_a1b2c3' with no numeric id at all.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $data   Column data.
	 * @param array<string>        $format Optional explicit formats.
	 * @return int|false Inserted ID or false.
	 */
	public function insert( array $data, array $format = array() ): int|false {
		// Only when formats are inferred. An explicit $format array is positional
		// against $data, so appending a key here would shift every format by one
		// and quietly write the wrong types.
		// isset() already excludes null, so no separate null check is needed.
		if ( empty( $format )
			&& ! isset( $data['platform_order_ref'] )
			&& isset( $data['platform_order_id'] ) ) {
			$data['platform_order_ref'] = (string) $data['platform_order_id'];
		}

		// What was bought, product-neutrally. 'service' is the only type today, so the
		// product is the service. Same inferred-formats condition as above.
		if ( empty( $format ) && ! isset( $data['product_id'] ) && isset( $data['service_id'] ) ) {
			$data['product_id'] = (int) $data['service_id'];
		}

		return parent::insert( $data, $format );
	}

	/**
	 * Generate a unique order number.
	 *
	 * @return string Order number.
	 */
	public function generate_order_number(): string {
		$prefix = apply_filters( 'wpss_order_number_prefix', 'WPSS-' );
		$number = $prefix . strtoupper( wp_generate_password( 8, false ) );

		// Ensure uniqueness.
		while ( $this->find_by_order_number( $number ) ) {
			$number = $prefix . strtoupper( wp_generate_password( 8, false ) );
		}

		return $number;
	}

	/**
	 * Find order by order number.
	 *
	 * @param string $order_number Order number.
	 * @return object|null Order object or null.
	 */
	public function find_by_order_number( string $order_number ): ?object {
		return $this->find_one_by( 'order_number', $order_number );
	}

	/**
	 * Every order settled against any of the given gateway transaction ids.
	 *
	 * A multi-item cart stamps ONE transaction id on every order it creates,
	 * so a gateway refund can map to several orders. Callers that only ever
	 * took the first row applied the whole charge's refund to one order.
	 *
	 * @since 1.7.1
	 *
	 * @param array<int, string> $transaction_ids Gateway transaction / intent / charge ids.
	 * @return array<int, object> Matching order rows, oldest first.
	 */
	public function get_by_transaction_ids( array $transaction_ids ): array {
		$transaction_ids = array_values( array_filter( array_map( 'strval', $transaction_ids ) ) );

		if ( empty( $transaction_ids ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $transaction_ids ), '%s' ) );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE transaction_id IN ({$placeholders}) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$transaction_ids
			)
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Get orders by customer ID.
	 *
	 * @param int                  $customer_id Customer user ID.
	 * @param array<string, mixed> $args        Query arguments.
	 * @return array<object> Array of orders.
	 */
	public function get_by_customer( int $customer_id, array $args = array() ): array {
		$defaults = array(
			'status'           => '',
			// A group of statuses, for the dashboard filter chips. Single
			// 'status' stays for every existing caller.
			'status__in'       => array(),
			'search'           => '', // Order-number contains match (dashboard search box).
			'platform'         => '',
			'orderby'          => 'created_at',
			'order'            => 'DESC',
			// Sort the buyer's own list so the orders waiting on THEM come
			// first, instead of newest-wins burying an unpaid invoice under a
			// year of cancellations. Nothing is hidden - only reordered.
			'actionable_first' => false,
			'limit'            => 20,
			'offset'           => 0,
		);

		$args = wp_parse_args( $args, $defaults );

		// Validate ORDER BY and ORDER against whitelist.
		$orderby = $this->validate_orderby( $args['orderby'] );
		$order   = $this->validate_order( $args['order'] );

		$sql    = "SELECT * FROM {$this->table} WHERE customer_id = %d";
		$params = array( $customer_id );

		$sql = $this->filter_sql( $sql, $params, $args );

		if ( ! empty( $args['actionable_first'] ) ) {
			// FIELD() returns the 1-based position of status in the list and 0
			// for anything absent, so ordering by it ascending would put the
			// unlisted statuses FIRST. Sorting descending on the negated value
			// keeps unknown statuses last without a CASE.
			$priority = array_values( array_filter( array_map( 'sanitize_key', wpss_get_order_status_priority() ) ) );

			if ( $priority ) {
				$sql   .= ' ORDER BY FIELD( status, ' . implode( ', ', array_fill( 0, count( $priority ), '%s' ) ) . ' ) = 0, FIELD( status, ' . implode( ', ', array_fill( 0, count( $priority ), '%s' ) ) . ' ) ASC, created_at DESC';
				$params = array_merge( $params, $priority, $priority );
			} else {
				$sql .= " ORDER BY {$orderby} {$order}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		} else {
			$sql .= " ORDER BY {$orderby} {$order}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		if ( $args['limit'] > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$params[] = $args['limit'];
			$params[] = $args['offset'];
		}

		return $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, ...$params ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	/**
	 * Get orders by vendor ID.
	 *
	 * @param int                  $vendor_id Vendor user ID.
	 * @param array<string, mixed> $args      Query arguments.
	 * @return array<object> Array of orders.
	 */
	public function get_by_vendor( int $vendor_id, array $args = array() ): array {
		$defaults = array(
			'status'     => '',
			'status__in' => array(),
			'search'     => '',
			'platform'   => '',
			'date_from'  => '', // Y-m-d H:i:s site time - orders created at or after (VS10 from the 1.1 order-flow audit).
			'orderby'    => 'created_at',
			'order'      => 'DESC',
			'limit'      => 20,
			'offset'     => 0,
		);

		$args = wp_parse_args( $args, $defaults );

		// Validate ORDER BY and ORDER against whitelist.
		$orderby = $this->validate_orderby( $args['orderby'] );
		$order   = $this->validate_order( $args['order'] );

		$sql    = "SELECT * FROM {$this->table} WHERE vendor_id = %d";
		$params = array( $vendor_id );

		$sql = $this->filter_sql( $sql, $params, $args );

		$sql .= " ORDER BY {$orderby} {$order}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $args['limit'] > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$params[] = $args['limit'];
			$params[] = $args['offset'];
		}

		return $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, ...$params ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	/**
	 * Append the shared list filters to a buyer or vendor query.
	 *
	 * One definition for the list, count and grouped-count paths on both sides
	 * of the trade, so a filter the dashboard offers to buyers (status chips,
	 * order-number search) is the same query for sellers.
	 *
	 * @since 1.7.1
	 *
	 * @param string               $sql    SQL built so far.
	 * @param array<int, mixed>    $params Prepare params, appended in place.
	 * @param array<string, mixed> $args   status, status__in, platform, date_from, search, include_sub_orders.
	 * @return string SQL with the filters applied.
	 */
	private function filter_sql( string $sql, array &$params, array $args ): string {
		if ( ! empty( $args['status'] ) ) {
			$sql     .= ' AND status = %s';
			$params[] = $args['status'];
		}

		if ( ! empty( $args['status__in'] ) ) {
			$in_statuses = array_values( array_filter( array_map( 'sanitize_key', (array) $args['status__in'] ) ) );

			if ( $in_statuses ) {
				$sql   .= ' AND status IN ( ' . implode( ', ', array_fill( 0, count( $in_statuses ), '%s' ) ) . ' )';
				$params = array_merge( $params, $in_statuses );
			}
		}

		if ( ! empty( $args['platform'] ) ) {
			$sql     .= ' AND platform = %s';
			$params[] = $args['platform'];
		}

		if ( ! empty( $args['date_from'] ) ) {
			$sql     .= ' AND created_at >= %s';
			$params[] = (string) wpss_datetime_input_to_utc( (string) $args['date_from'] ); // Display time in, UTC column.
		}

		if ( ! empty( $args['search'] ) ) {
			list( $search_sql, $search_params ) = wpss_order_number_search_sql( (string) $args['search'] );
			if ( '' !== $search_sql ) {
				$sql   .= ' AND ' . $search_sql;
				$params = array_merge( $params, $search_params );
			}
		}

		return $this->exclude_sub_orders( $sql, $params, $args );
	}

	/**
	 * Exclude sub-order rows from a list or count query.
	 *
	 * Tips, milestones and extensions live in this table as their own rows but
	 * they are not orders anyone placed — they hang off a parent order. Listing
	 * them alongside real orders is what made the seller dashboard show a
	 * "Total Orders" stat that disagreed with its own list, and put
	 * "Milestone: Phase 2" in the buyer's My Orders as if it were a purchase.
	 *
	 * get_vendor_stats() has always excluded them; this is the same rule for
	 * the list and count paths, from one shared definition.
	 *
	 * Callers that genuinely want sub-orders pass include_sub_orders => true,
	 * or ask for a specific platform.
	 *
	 * @since 1.4.0
	 *
	 * @param string               $sql    SQL built so far.
	 * @param array<int, mixed>    $params Prepare params, appended in place.
	 * @param array<string, mixed> $args   Query args.
	 * @return string SQL with the exclusion applied.
	 */
	private function exclude_sub_orders( string $sql, array &$params, array $args ): string {
		if ( ! empty( $args['include_sub_orders'] ) || ! empty( $args['platform'] ) ) {
			return $sql;
		}

		$sub_platforms = wpss_get_sub_order_platforms();

		if ( empty( $sub_platforms ) ) {
			return $sql;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $sub_platforms ), '%s' ) );
		$sql         .= " AND ( platform IS NULL OR platform NOT IN ( {$placeholders} ) )";

		foreach ( $sub_platforms as $platform ) {
			$params[] = $platform;
		}

		return $sql;
	}

	/**
	 * Count orders for a customer matching optional filters.
	 *
	 * Counterpart to get_by_customer() — used by the paginated buyer "My Orders"
	 * dashboard view to compute the total page count without re-running the full
	 * SELECT.
	 *
	 * @since 1.2.2
	 *
	 * @param int                  $customer_id Customer user ID.
	 * @param array<string, mixed> $args        Filter arguments (status, platform).
	 * @return int Total matching row count.
	 */
	public function count_by_customer( int $customer_id, array $args = array() ): int {
		$defaults = array(
			'status'     => '',
			'status__in' => array(),
			'search'     => '',
			'platform'   => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$sql    = "SELECT COUNT(*) FROM {$this->table} WHERE customer_id = %d";
		$params = array( $customer_id );

		$sql = $this->filter_sql( $sql, $params, $args );

		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare( $sql, ...$params ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	/**
	 * Count a customer's orders per status, in ONE query.
	 *
	 * The filter chips each need a count. Asking count_by_customer() once per
	 * chip is six queries that grow with the chip row; this is one GROUP BY
	 * that the caller buckets in PHP.
	 *
	 * @since 1.7.0
	 *
	 * @param int                  $customer_id Customer user ID.
	 * @param array<string, mixed> $args        Query arguments (platform, include_sub_orders).
	 * @return array<string, int> Status => count.
	 */
	public function count_by_customer_grouped( int $customer_id, array $args = array() ): array {
		return $this->count_grouped( 'customer_id', $customer_id, $args );
	}

	/**
	 * Count a vendor's orders per status, in ONE query.
	 *
	 * Vendor-side twin of count_by_customer_grouped() for the sales filter chips.
	 *
	 * @since 1.7.1
	 *
	 * @param int                  $vendor_id Vendor user ID.
	 * @param array<string, mixed> $args      Query arguments (platform, include_sub_orders).
	 * @return array<string, int> Status => count.
	 */
	public function count_by_vendor_grouped( int $vendor_id, array $args = array() ): array {
		return $this->count_grouped( 'vendor_id', $vendor_id, $args );
	}

	/**
	 * Per-status count for one side of the trade.
	 *
	 * @param string               $owner_column `customer_id` or `vendor_id`.
	 * @param int                  $user_id      User ID.
	 * @param array<string, mixed> $args         Query arguments (platform, include_sub_orders).
	 * @return array<string, int> Status => count.
	 */
	private function count_grouped( string $owner_column, int $user_id, array $args ): array {
		$args = wp_parse_args( $args, array( 'platform' => '' ) );

		$sql    = "SELECT status, COUNT(*) AS c FROM {$this->table} WHERE {$owner_column} = %d";
		$params = array( $user_id );

		$sql = $this->filter_sql( $sql, $params, $args );

		$sql .= ' GROUP BY status';

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, ...$params ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row->status ] = (int) $row->c;
		}

		return $out;
	}

	/**
	 * Count orders for a vendor matching optional filters.
	 *
	 * Counterpart to get_by_vendor() — used by paginated dashboard views to
	 * compute total page count without re-running the SELECT for full rows.
	 *
	 * @since 1.1.0
	 *
	 * @param int                  $vendor_id Vendor user ID.
	 * @param array<string, mixed> $args      Filter arguments (status, status__in, search, platform, date_from).
	 * @return int Total matching row count.
	 */
	public function count_by_vendor( int $vendor_id, array $args = array() ): int {
		$defaults = array(
			'status'     => '',
			'status__in' => array(),
			'search'     => '',
			'platform'   => '',
			'date_from'  => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$sql    = "SELECT COUNT(*) FROM {$this->table} WHERE vendor_id = %d";
		$params = array( $vendor_id );

		$sql = $this->filter_sql( $sql, $params, $args );

		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare( $sql, ...$params ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	/**
	 * Get orders by service ID.
	 *
	 * @param int $service_id Service post ID.
	 * @return array<object> Array of orders.
	 */
	public function get_by_service( int $service_id ): array {
		return $this->find_by( 'service_id', $service_id );
	}

	/**
	 * Get orders by status.
	 *
	 * @param string               $status Order status.
	 * @param array<string, mixed> $args   Query arguments.
	 * @return array<object> Array of orders.
	 */
	public function get_by_status( string $status, array $args = array() ): array {
		$defaults = array(
			'orderby' => 'created_at',
			'order'   => 'DESC',
			'limit'   => 20,
			'offset'  => 0,
		);

		$args = wp_parse_args( $args, $defaults );

		// Validate ORDER BY and ORDER against whitelist.
		$orderby = $this->validate_orderby( $args['orderby'] );
		$order   = $this->validate_order( $args['order'] );

		$sql = $this->wpdb->prepare(
			"SELECT * FROM {$this->table} WHERE status = %s ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$status,
			$args['limit'],
			$args['offset']
		);

		return $this->wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Get orders pending auto-completion.
	 *
	 * @param int $days Days after delivery to auto-complete.
	 * @return array<object> Array of orders.
	 */
	public function get_pending_auto_complete( int $days = 3 ): array {
		$deadline = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table}
				WHERE status = 'pending_approval'
				AND updated_at <= %s",
				$deadline
			)
		);
	}

	/**
	 * Get overdue orders.
	 *
	 * @return array<object> Array of overdue orders.
	 */
	public function get_overdue(): array {
		$now = current_time( 'mysql', true );

		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table}
				WHERE status IN ('in_progress', 'revision_requested')
				AND delivery_deadline < %s",
				$now
			)
		);
	}

	/**
	 * Get vendor order statistics.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return array<string, mixed> Statistics.
	 */
	public function get_vendor_stats( int $vendor_id ): array {
		/*
		 * The status lists come from wpss_get_order_status_groups(), the same
		 * definition the sales filter chips read - so the Active card and the
		 * Active chip beside it cannot say different things.
		 *
		 * They had drifted: this counted 'in_progress, pending_approval' as
		 * Active while the chip selected nine statuses, so a vendor with a
		 * delivered order read "1 Active" next to an Active chip showing 2,
		 * and clicking the chip listed 2 rows (Basecamp 10268055975). This is
		 * the seller half of what get_customer_stats() fixed for buyers in
		 * Basecamp 10240019463.
		 *
		 * Sub-order platforms are counted differently from the row they
		 * represent:
		 * * Tips never count towards service stats - they live in
		 * get_vendor_tip_stats() so analytics can surface them separately.
		 * * Extensions are NOT separate orders (they top up an existing
		 * service order) but the extra money the vendor earned IS real
		 * revenue, so they are excluded from the counts but summed into
		 * total_earnings.
		 * Revenue uses vendor_earnings (NET, post-commission) so the number
		 * the seller sees matches what they can actually withdraw. Falls back
		 * to total for legacy rows written before CommissionService populated
		 * vendor_earnings.
		 */
		$groups = wpss_get_order_status_groups();

		$active_statuses    = $groups['active']['statuses'] ?? array( 'in_progress', 'pending_approval' );
		$completed_statuses = $groups['completed']['statuses'] ?? array( 'completed' );

		$active_sql    = $this->status_in_placeholders( $active_statuses );
		$completed_sql = $this->status_in_placeholders( $completed_statuses );

		// Which rows are orders, from the same list exclude_sub_orders() gives
		// the chips - not a second one written here. COALESCE because in SQL
		// `NULL NOT IN (...)` is NULL, which dropped every catalog order with
		// no platform set out of the stats while the chips still counted it.
		$sub_platforms = wpss_get_sub_order_platforms();
		$sub_sql       = $this->status_in_placeholders( $sub_platforms );
		$is_order      = "COALESCE(platform, '') NOT IN {$sub_sql}";

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated parts are %s placeholder lists built from fixed status/platform maps.
		$sql = "SELECT
					SUM(CASE WHEN {$is_order} THEN 1 ELSE 0 END) as total_orders,
					SUM(CASE WHEN {$is_order} AND status IN {$completed_sql} THEN 1 ELSE 0 END) as completed_orders,
					SUM(CASE WHEN {$is_order} AND status IN {$active_sql} THEN 1 ELSE 0 END) as active_orders,
					AVG(CASE WHEN {$is_order} AND status IN {$completed_sql} THEN TIMESTAMPDIFF(HOUR, started_at, completed_at) END) as avg_completion_hours
				FROM {$this->table}
				WHERE vendor_id = %d";

		$params = array_merge(
			$sub_platforms,
			$sub_platforms,
			$completed_statuses,
			$sub_platforms,
			$active_statuses,
			$sub_platforms,
			$completed_statuses,
			array( $vendor_id )
		);

		$stats = $this->wpdb->get_row(
			$this->wpdb->prepare(
				$sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				...$params
			),
			ARRAY_A
		);

		if ( ! $stats ) {
			return array(
				'total_orders'         => 0,
				'completed_orders'     => 0,
				'active_orders'        => 0,
				'total_earnings'       => 0.0,
				'avg_completion_hours' => 0.0,
			);
		}

		// Cast the aggregates before returning.
		//
		// $wpdb hands back SUM()/AVG() as strings (and NULL when no rows match).
		// Consumers run under strict_types and pass these straight into typed
		// helpers - wpss_format_price( float $price ) threw "must be of type
		// float, string given" and fataled the [wpss_account] vendor dashboard.
		// Cast once here so every consumer gets real numbers.
		return array(
			'total_orders'         => (int) ( $stats['total_orders'] ?? 0 ),
			'completed_orders'     => (int) ( $stats['completed_orders'] ?? 0 ),
			'active_orders'        => (int) ( $stats['active_orders'] ?? 0 ),
			// What the vendor has earned, from the ledger: the same figure the Earnings
			// page and the vendor profile show. Summing order rows counted disputed
			// orders and ran 159.00 above the ledger on the demo seller.
			'total_earnings'       => wpss_get_ledger_total_earned( $vendor_id ),
			'avg_completion_hours' => (float) ( $stats['avg_completion_hours'] ?? 0 ),
		);
	}

	/**
	 * Get a vendor's tip-only statistics.
	 *
	 * Separate from {@see self::get_vendor_stats()} so analytics surfaces
	 * can report tip revenue as its own metric without conflating it with
	 * service-order revenue. Values are based on completed tip sub-orders
	 * (platform='tip' AND status='completed').
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return array<string, mixed> Keys: tips_received, tips_total_gross, tips_total_net.
	 */
	public function get_vendor_tip_stats( int $vendor_id ): array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT
					COUNT(*) as tips_received,
					COALESCE(SUM(total), 0) as tips_total_gross,
					COALESCE(SUM(COALESCE(vendor_earnings, total)), 0) as tips_total_net
				FROM {$this->table}
				WHERE vendor_id = %d AND platform = %s AND status = 'completed'",
				$vendor_id,
				\WPSellServices\Services\TippingService::ORDER_TYPE
			),
			ARRAY_A
		);

		return $row ?: array(
			'tips_received'    => 0,
			'tips_total_gross' => 0,
			'tips_total_net'   => 0,
		);
	}

	/**
	 * Get the datetime of a vendor's most recent completed order.
	 *
	 * Backs the "Last Delivery" display on the single-service page and the
	 * vendor card partial. Tip sub-orders are excluded because a tip is a
	 * payment receipt, not delivered work; extension and milestone sub-orders
	 * count because completing them means the vendor delivered something.
	 *
	 * @since 1.2.0
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return string|null MySQL datetime of the last completed order, or null.
	 */
	public function get_last_completed_date( int $vendor_id ): ?string {
		if ( array_key_exists( $vendor_id, self::$last_completed_memo ) ) {
			return self::$last_completed_memo[ $vendor_id ];
		}

		$date = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT MAX(completed_at)
				FROM {$this->table}
				WHERE vendor_id = %d AND status = 'completed' AND platform != %s",
				$vendor_id,
				\WPSellServices\Services\TippingService::ORDER_TYPE
			)
		);

		self::$last_completed_memo[ $vendor_id ] = $date ? (string) $date : null;

		return self::$last_completed_memo[ $vendor_id ];
	}

	/**
	 * Request-scoped memo of last-completed dates, keyed by vendor ID.
	 *
	 * @var array<int, string|null>
	 */
	private static array $last_completed_memo = array();

	/**
	 * Resolve the last completed delivery for many vendors in one query.
	 *
	 * Every vendor card calls get_last_completed_date(), so a grid of 8 vendors
	 * fired 8 separate MAX(completed_at) scans. This answers all of them with a
	 * single GROUP BY and fills the memo the single-vendor method reads.
	 *
	 * Vendors with no completed order are memoised as null, so they do not fall
	 * through to a query of their own afterwards.
	 *
	 * The memo is request-scoped on purpose. This is display-only data ("last
	 * delivery 3 days ago"); the worst case is that an order completing DURING
	 * the same request is not reflected until the next one, which is not worth
	 * the invalidation surface a persistent cache would need.
	 *
	 * @since 1.5.1
	 *
	 * @param int[] $vendor_ids Vendor user IDs about to be rendered.
	 * @return void
	 */
	public function prime_last_completed_dates( array $vendor_ids ): void {
		$vendor_ids = array_values( array_unique( array_filter( array_map( 'intval', $vendor_ids ) ) ) );

		$missing = array_values(
			array_filter(
				$vendor_ids,
				static fn ( int $id ): bool => ! array_key_exists( $id, self::$last_completed_memo )
			)
		);

		if ( empty( $missing ) ) {
			return;
		}

		$tip_platform = \WPSellServices\Services\TippingService::ORDER_TYPE;
		$placeholders = implode( ', ', array_fill( 0, count( $missing ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders are generated from the ID count; every value is bound.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT vendor_id, MAX(completed_at) AS last_completed
				FROM {$this->table}
				WHERE vendor_id IN ({$placeholders}) AND status = 'completed' AND platform != %s
				GROUP BY vendor_id",
				array_merge( $missing, array( $tip_platform ) )
			)
		);

		foreach ( $missing as $id ) {
			self::$last_completed_memo[ $id ] = null;
		}

		foreach ( (array) $rows as $row ) {
			self::$last_completed_memo[ (int) $row->vendor_id ] = $row->last_completed ? (string) $row->last_completed : null;
		}
	}

	/**
	 * Build a parenthesised %s placeholder list for an IN clause.
	 *
	 * Never returns an empty (), which is a MySQL syntax error - an empty
	 * status list becomes a condition that matches nothing instead.
	 *
	 * Also used for the sub-order platform list, which is sanitised the same
	 * way and needs the same empty-list guard.
	 *
	 * @since 1.7.0
	 *
	 * @param string[] $statuses Statuses (or platforms), by reference so an empty list is normalised.
	 * @return string Placeholder list, e.g. "( %s, %s )".
	 */
	private function status_in_placeholders( array &$statuses ): string {
		$statuses = array_values( array_filter( array_map( 'sanitize_key', $statuses ) ) );

		if ( ! $statuses ) {
			$statuses = array( '__wpss_no_status__' );
		}

		return '( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )';
	}

	/**
	 * Get customer order statistics.
	 *
	 * @param int $customer_id Customer user ID.
	 * @return array<string, mixed> Statistics.
	 */
	public function get_customer_stats( int $customer_id ): array {
		/*
		 * The status lists come from wpss_get_order_status_groups(), the same
		 * definition the dashboard filter chips use.
		 *
		 * They used to be written out here by hand, and they had drifted: the
		 * stat counted 'in_progress, pending_approval, pending_requirements' as
		 * Active while the list showed nine statuses as active work, so a buyer
		 * read "0 Active" above three visibly active orders. That is the second
		 * half of Basecamp 10240019463 - the stats disagreeing with the rows
		 * underneath them - and it can only be fixed for good by the card and
		 * the chip reading one definition.
		 *
		 * awaiting_payment and disputed stay broken out because they are the
		 * two states that need the BUYER to act.
		 */
		$groups = wpss_get_order_status_groups();

		$active_statuses    = $groups['active']['statuses'] ?? array( 'in_progress', 'pending_approval', 'pending_requirements' );
		$awaiting_statuses  = $groups['awaiting']['statuses'] ?? array( 'pending_payment' );
		$attention_statuses = $groups['disputed']['statuses'] ?? array( 'disputed' );
		$completed_statuses = $groups['completed']['statuses'] ?? array( 'completed' );

		$active_sql    = $this->status_in_placeholders( $active_statuses );
		$awaiting_sql  = $this->status_in_placeholders( $awaiting_statuses );
		$attention_sql = $this->status_in_placeholders( $attention_statuses );
		$completed_sql = $this->status_in_placeholders( $completed_statuses );

		$params = array_merge(
			$completed_statuses,
			$active_statuses,
			$awaiting_statuses,
			$attention_statuses,
			array( $customer_id )
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated parts are %s placeholder lists built from a fixed status map.
		$sql = "SELECT
					COUNT(*) as total_orders,
					SUM(CASE WHEN status IN {$completed_sql} THEN 1 ELSE 0 END) as completed_orders,
					SUM(CASE WHEN status IN {$active_sql} THEN 1 ELSE 0 END) as active_orders,
					SUM(CASE WHEN status IN {$awaiting_sql} THEN 1 ELSE 0 END) as awaiting_payment_orders,
					SUM(CASE WHEN status IN {$attention_sql} THEN 1 ELSE 0 END) as disputed_orders,
					SUM(total) as total_spent
				FROM {$this->table}
				WHERE customer_id = %d";

		/*
		 * The SAME exclusion the chips use, not a second one written here.
		 *
		 * This read `platform != 'tip'`, which was wrong twice over. It let
		 * milestone phases and paid extensions count as orders the buyer
		 * placed, while count_by_customer_grouped() excluded all three - so
		 * the Completed card read 9 above a Completed chip showing 4. And in
		 * SQL `NULL != 'tip'` is NULL, so every catalog order with no platform
		 * set was dropped from the stats entirely.
		 *
		 * Unifying the status lists (Basecamp 10240019463) was only half the
		 * job: the two numbers also have to agree on WHICH ROWS are orders.
		 */
		$sql = $this->exclude_sub_orders( $sql, $params, array() );

		$stats = $this->wpdb->get_row(
			$this->wpdb->prepare(
				$sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				...$params
			),
			ARRAY_A
		);

		return $stats ?: array(
			'total_orders'            => 0,
			'completed_orders'        => 0,
			'active_orders'           => 0,
			'awaiting_payment_orders' => 0,
			'disputed_orders'         => 0,
			'total_spent'             => 0,
		);
	}

	/**
	 * Search orders.
	 *
	 * @param string               $search Search term.
	 * @param array<string, mixed> $args   Query arguments.
	 * @return array<object> Array of orders.
	 */
	public function search( string $search, array $args = array() ): array {
		$defaults = array(
			'limit'  => 20,
			'offset' => 0,
		);

		$args = wp_parse_args( $args, $defaults );

		list( $search_sql, $params ) = wpss_order_number_search_sql( $search );
		if ( '' === $search_sql ) {
			return array();
		}
		$params[] = (int) $args['limit'];
		$params[] = (int) $args['offset'];

		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table}
				WHERE {$search_sql}
				ORDER BY created_at DESC
				LIMIT %d OFFSET %d",
				$params
			)
		);
	}

	/**
	 * Get orders for a date range.
	 *
	 * @param string $start_date Start date (Y-m-d).
	 * @param string $end_date   End date (Y-m-d).
	 * @return array<object> Array of orders.
	 */
	public function get_by_date_range( string $start_date, string $end_date ): array {
		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table}
				WHERE created_at BETWEEN %s AND %s
				ORDER BY created_at DESC",
				(string) wpss_datetime_input_to_utc( $start_date . ' 00:00:00' ),
				(string) wpss_datetime_input_to_utc( $end_date . ' 23:59:59' )
			)
		);
	}

	/**
	 * Paid tips and extensions on an order.
	 *
	 * They are orders of their own, so the parent's Financial Summary never
	 * listed them and the owner could not see an order's full money from the
	 * order page (Basecamp 10337161480). Milestone phases are not included -
	 * they are the contract itself and have their own view.
	 *
	 * @since 1.8.0
	 *
	 * @param int $parent_id Parent order ID.
	 * @return object[] Rows (id, order_number, platform, total, currency, status), oldest first.
	 */
	public function get_paid_extras( int $parent_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, order_number, platform, total, currency, status FROM {$this->table} WHERE platform IN (%s, %s) AND platform_order_id = %d AND payment_status = 'paid' ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				\WPSellServices\Models\ServiceOrder::SUB_ORDER_TYPE_EXTENSION,
				\WPSellServices\Models\ServiceOrder::SUB_ORDER_TYPE_TIP,
				$parent_id
			)
		);
	}

	/**
	 * Find order by external platform order ID.
	 *
	 * @param int    $platform_order_id External platform order ID.
	 * @param string $platform          Platform identifier.
	 * @return object|null Order object or null.
	 */
	public function get_by_external_order( int $platform_order_id, string $platform ): ?object {
		return $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE platform_order_id = %d AND platform = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$platform_order_id,
				$platform
			)
		);
	}

	/**
	 * Find orders by the external order reference, as the rail spells it.
	 *
	 * The string counterpart to {@see get_by_external_order()}, for rails whose
	 * order ids are not numbers — SureCart's 'ord_a1b2c3' and anything else that
	 * hands out opaque ids. Numeric rails write their id here too (as a string),
	 * so a caller that has a reference never has to ask which kind of rail it
	 * came from.
	 *
	 * Returns ALL matching orders, not one: a single cart order can carry several
	 * service line items, and each becomes its own WPSS order. Every caller so far
	 * has wanted all of them (marking a payment paid has to cover every order on
	 * the receipt), and a LIMIT 1 here is how you silently credit one vendor out
	 * of three.
	 *
	 * @since 1.6.0
	 *
	 * @param string $platform_order_ref External order reference.
	 * @param string $platform           Platform identifier.
	 * @return array<int, object> Matching order rows, oldest first.
	 */
	public function get_all_by_external_ref( string $platform_order_ref, string $platform ): array {
		if ( '' === $platform_order_ref ) {
			return array();
		}

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE platform_order_ref = %s AND platform = %s ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$platform_order_ref,
				$platform
			)
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Marketplace-wide order aggregates for the admin dashboard, in one scan.
	 *
	 * Cached by wpss_get_order_aggregates(); call that, not this, from UI code.
	 *
	 * @since 1.7.1
	 *
	 * @return object{total:int,in_progress:int,completed:int,pending:int,revenue:float,commission:float}
	 */
	public function get_aggregates(): object {
		$row = $this->wpdb->get_row(
			"SELECT
				COUNT(*) AS total,
				SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress,
				SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed,
				SUM(CASE WHEN status IN ('pending_payment', 'pending_requirements') THEN 1 ELSE 0 END) AS pending
			FROM {$this->table}
			WHERE " . wpss_order_rows_sql()
		);

		$revenue = $this->get_revenue()[0] ?? null;

		return (object) array(
			'total'       => (int) ( $row->total ?? 0 ),
			'in_progress' => (int) ( $row->in_progress ?? 0 ),
			'completed'   => (int) ( $row->completed ?? 0 ),
			'pending'     => (int) ( $row->pending ?? 0 ),
			'revenue'     => $revenue->revenue ?? 0.0,
			'commission'  => $revenue->commission ?? 0.0,
		);
	}

	/**
	 * Revenue: what buyers paid, net of refunds - the one definition.
	 *
	 * Owner decision (Basecamp 10337156274): revenue is paid GMV minus
	 * refunds; unpaid, cancelled and pending-payment orders never count, and
	 * platform commission is a second figure. Every revenue figure a person
	 * sees - admin Dashboard and Analytics, the CSV, vendor Sales and
	 * Analytics, the REST analytics routes - is this query; call it through
	 * wpss_get_revenue().
	 *
	 * An order counts once it is paid (paid_at, or a paid payment_status on
	 * rows older than paid_at) and is not cancelled or rejected. Refunds come
	 * off at their recorded amount, or in full on legacy rows marked refunded
	 * without one. Commission and vendor earnings are scaled by the share of
	 * the order that was not refunded. The date is when the money was paid.
	 * Sub-orders (tips, extensions, milestone phases) are real money and
	 * count; a milestone parent carries a total of 0, so nothing counts twice.
	 *
	 * @since 1.8.0
	 *
	 * @param array<string, mixed> $args {
	 *     Filters.
	 *
	 *     @type string $from      Paid on or after (site time, Y-m-d H:i:s; compared in UTC). Optional.
	 *     @type string $to        Paid on or before. Optional.
	 *     @type int    $vendor_id One vendor. Optional.
	 *     @type string $platform  Only this order platform (e.g. 'tip', 'milestone'). Optional.
	 *     @type bool   $uncredited Only orders the vendor has not been credited for yet (no
	 *                              ledger credit): the vendor's Clearing. Optional.
	 *     @type bool   $include_test Count test sales (wpss_is_test_sale()) too. For vendor earnings only; every
	 *                                report leaves them out (owner, 2026-12-17). Optional.
	 *     @type string $group_by  '' (one row), 'day', 'vendor', 'service' or 'currency'.
	 *     @type int    $limit     Rows to return when grouped, largest revenue first. 0 = all.
	 * }
	 * @return array<int, object{key:string,orders:int,gross:float,refunded:float,revenue:float,commission:float,vendor_earnings:float,tax:float}>
	 */
	public function get_revenue( array $args = array() ): array {
		$args = wp_parse_args(
			$args,
			array(
				'from'       => '',
				'to'         => '',
				'vendor_id'  => 0,
				'platform'   => '',
				'uncredited' => false,
				'include_test' => false,
				'group_by'   => '',
				'limit'      => 0,
			)
		);

		$refund   = "LEAST( total, COALESCE( refunded_amount, CASE WHEN status = 'refunded' OR ( payment_status = 'refunded' AND status <> 'partially_refunded' ) THEN total ELSE 0 END ) )";
		$credited = "EXISTS ( SELECT 1 FROM {$this->wpdb->prefix}wpss_wallet_transactions t WHERE t.reference_type = 'order' AND t.reference_id = {$this->table}.id AND t.amount > 0 )";
		// Once the vendor has been credited, a refund's reversal writes the
		// net back into vendor_earnings and platform_fee, so those are scaled
		// only while nothing was credited. Scaling a reversed row again took
		// the refund off twice (a $22.50 share with $10 of $29.50 refunded
		// read $9.83 instead of $14.87).
		$share = "CASE WHEN {$credited} THEN 1 WHEN total > 0 THEN ( total - {$refund} ) / total ELSE 0 END";
		// The tax inside revenue: what each order froze (meta.tax_amount) less the tax its refunds gave back.
		$tax_key = static fn( string $key ): string => "COALESCE( CAST( JSON_UNQUOTE( JSON_EXTRACT( meta, '$.{$key}' ) ) AS DECIMAL( 20, 6 ) ), 0 )";
		$tax     = $tax_key( 'tax_amount' ) . ' - ' . $tax_key( 'tax_refunded' );

		$where  = array(
			"status NOT IN ( 'pending_payment', 'pending', 'cancelled', 'rejected' )",
			"( paid_at IS NOT NULL OR payment_status IN ( 'paid', 'completed', 'refunded' ) )",
		);
		$values = array();

		// Written as an OR over the two indexed columns rather than a
		// COALESCE, so a period stays an index range at 100k orders. The
		// bounds arrive in site time and the columns are UTC (10351460106).
		if ( '' !== (string) $args['from'] ) {
			$from     = (string) wpss_datetime_input_to_utc( (string) $args['from'] );
			$where[]  = '( paid_at >= %s OR ( paid_at IS NULL AND created_at >= %s ) )';
			$values[] = $from;
			$values[] = $from;
		}

		if ( '' !== (string) $args['to'] ) {
			$to       = (string) wpss_datetime_input_to_utc( (string) $args['to'] );
			$where[]  = '( paid_at <= %s OR ( paid_at IS NULL AND created_at <= %s ) )';
			$values[] = $to;
			$values[] = $to;
		}

		if ( (int) $args['vendor_id'] > 0 ) {
			$where[]  = 'vendor_id = %d';
			$values[] = (int) $args['vendor_id'];
		}

		if ( '' !== (string) $args['platform'] ) {
			$where[]  = "COALESCE( platform, '' ) = %s";
			$values[] = (string) $args['platform'];
		}

		// Earned but not yet in the wallet: no credit row for the order. On
		// the ledger's (reference_type, reference_id, type) unique index.
		if ( ! empty( $args['uncredited'] ) ) {
			$where[] = "NOT {$credited}";
		}

		if ( empty( $args['include_test'] ) ) {
			$where[] = 'NOT ' . wpss_test_sale_sql();
		}

		$groups = array(
			''         => "''",
			'day'      => wpss_site_day_sql( 'COALESCE( paid_at, created_at )' ),
			'vendor'   => 'vendor_id',
			'service'  => 'service_id',
			'currency' => 'currency',
		);
		$key    = $groups[ (string) $args['group_by'] ] ?? "''";

		// Revenue sums every paid row, tips and extensions included: that money
		// was taken. The order count counts orders, not their sub-orders.
		$sql = "SELECT {$key} AS group_key,
				SUM( CASE WHEN " . wpss_order_rows_sql() . " THEN 1 ELSE 0 END ) AS orders,
				COALESCE( SUM( total ), 0 ) AS gross,
				COALESCE( SUM( {$refund} ), 0 ) AS refunded,
				COALESCE( SUM( total - {$refund} ), 0 ) AS revenue,
				COALESCE( SUM( COALESCE( platform_fee, 0 ) * {$share} ), 0 ) AS commission,
				COALESCE( SUM( COALESCE( vendor_earnings, 0 ) * {$share} ), 0 ) AS vendor_earnings,
				COALESCE( SUM( {$tax} ), 0 ) AS tax
			FROM {$this->table}
			WHERE " . implode( ' AND ', $where );

		if ( "''" !== $key ) {
			$sql .= ' GROUP BY group_key ORDER BY ' . ( 'day' === $args['group_by'] ? 'group_key ASC' : 'revenue DESC' );
		}

		if ( (int) $args['limit'] > 0 ) {
			$sql     .= ' LIMIT %d';
			$values[] = (int) $args['limit'];
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is assembled from fixed fragments; values are bound here.
		$rows = $this->wpdb->get_results( $values ? $this->wpdb->prepare( $sql, ...$values ) : $sql );

		$decimals = wpss_get_currency_decimals();

		return array_map(
			static function ( $row ) use ( $decimals ): object {
				return (object) array(
					'key'             => (string) $row->group_key,
					'orders'          => (int) $row->orders,
					'gross'           => round( (float) $row->gross, $decimals ),
					'refunded'        => round( (float) $row->refunded, $decimals ),
					'revenue'         => round( (float) $row->revenue, $decimals ),
					'commission'      => round( (float) $row->commission, $decimals ),
					'vendor_earnings' => round( (float) $row->vendor_earnings, $decimals ),
					'tax'             => round( (float) $row->tax, $decimals ),
				);
			},
			(array) $rows
		);
	}

	/**
	 * Whether the store has taken any order at all.
	 *
	 * One indexed probe, so it is safe on every admin screen of a big store.
	 *
	 * @since 1.9.3
	 *
	 * @return bool
	 */
	public function has_any(): bool {
		return (bool) $this->wpdb->get_var( "SELECT 1 FROM {$this->table} LIMIT 1" );
	}

	/**
	 * Count orders by status.
	 *
	 * @return array<string, int> Status counts.
	 */
	public function count_by_status(): array {
		$results = $this->wpdb->get_results(
			"SELECT status, COUNT(*) as count FROM {$this->table} GROUP BY status",
			ARRAY_A
		);

		$counts = array();
		foreach ( $results as $row ) {
			$counts[ $row['status'] ] = (int) $row['count'];
		}

		return $counts;
	}
}
