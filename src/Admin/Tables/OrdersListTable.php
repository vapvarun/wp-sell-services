<?php
/**
 * Orders List Table
 *
 * @package WPSellServices\Admin\Tables
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Admin\Tables;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Models\ServiceOrder;

// Load WP_List_Table if not loaded.
if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Orders list table for admin.
 *
 * @since 1.0.0
 */
class OrdersListTable extends \WP_List_Table {

	/**
	 * Totals of the phased projects on this page, by order ID.
	 *
	 * @var array<int, array<string, float|int>>
	 */
	private array $contracts = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			[
				'singular' => 'order',
				'plural'   => 'orders',
				'ajax'     => false,
			]
		);
	}

	/**
	 * Get columns.
	 *
	 * @return array
	 */
	public function get_columns(): array {
		return [
			'cb'           => '<input type="checkbox" />',
			'order_number' => __( 'Order', 'wp-sell-services' ),
			'service'      => __( 'Service', 'wp-sell-services' ),
			'customer'     => __( 'Buyer', 'wp-sell-services' ),
			'vendor'       => __( 'Vendor', 'wp-sell-services' ),
			'total'        => __( 'Total', 'wp-sell-services' ),
			'status'       => __( 'Status', 'wp-sell-services' ),
			'date'         => __( 'Date', 'wp-sell-services' ),
		];
	}

	/**
	 * Get sortable columns.
	 *
	 * @return array
	 */
	public function get_sortable_columns(): array {
		return [
			'order_number' => [ 'order_number', false ],
			'total'        => [ 'total', false ],
			'status'       => [ 'status', false ],
			'date'         => [ 'created_at', true ],
		];
	}

	/**
	 * Column default.
	 *
	 * @param object $item        Item.
	 * @param string $column_name Column name.
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		return isset( $item->$column_name ) ? esc_html( $item->$column_name ) : '';
	}

	/**
	 * Checkbox column.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_cb( $item ): string {
		return sprintf(
			'<label class="screen-reader-text" for="cb-select-%1$d">%2$s</label><input type="checkbox" id="cb-select-%1$d" name="order_ids[]" value="%1$d" />',
			$item->id,
			/* translators: %s: order number */
			esc_html( sprintf( __( 'Select order #%s', 'wp-sell-services' ), $item->order_number ) )
		);
	}

	/**
	 * Order number column.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_order_number( $item ): string {
		$view_url = add_query_arg(
			[
				'page'     => 'wpss-orders',
				'action'   => 'view',
				'order_id' => $item->id,
			],
			admin_url( 'admin.php' )
		);

		$actions = [
			'view' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( $view_url ),
				__( 'View', 'wp-sell-services' )
			),
		];

		// Sub-orders (tip / extension / milestone) carry their parent order id
		// in `platform_order_id`; surface a quick "view parent" affordance so an
		// admin can jump from a sub-order row to the order it belongs to. The
		// `?? 0` defensive reads keep stdClass access PHPStan-clean at level 6
		// regardless of which columns a given row actually populated.
		$platform  = (string) ( $item->platform ?? 'standalone' );
		$parent_id = (int) ( $item->platform_order_id ?? 0 );

		if ( array_key_exists( $platform, ServiceOrder::get_sub_order_types() ) && $parent_id > 0 ) {
			$parent_url = add_query_arg(
				[
					'page'     => 'wpss-orders',
					'action'   => 'view',
					'order_id' => $parent_id,
				],
				admin_url( 'admin.php' )
			);

			$actions['parent_order'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( $parent_url ),
				esc_html(
					sprintf(
						/* translators: %d: parent order ID */
						__( 'View parent #%d', 'wp-sell-services' ),
						$parent_id
					)
				)
			);
		}

		// Quick contact affordance for the customer on this order.
		$customer = get_userdata( (int) ( $item->customer_id ?? 0 ) );
		if ( $customer && is_email( $customer->user_email ) ) {
			$actions['email_customer'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( 'mailto:' . $customer->user_email ),
				esc_html__( 'Email buyer', 'wp-sell-services' )
			);
		}

		// On a phone core shows only this column until the row is expanded, so
		// the status and total ride along here (hidden above 782px by admin.css).
		$mobile = sprintf(
			'<span class="wpss-order-row-mobile">%s %s</span>',
			$this->column_status( $item ),
			$this->column_total( $item )
		);

		return sprintf(
			'<strong><a href="%s">#%s</a></strong>%s%s',
			esc_url( $view_url ),
			esc_html( $item->order_number ),
			$mobile,
			$this->row_actions( $actions )
		);
	}

	/**
	 * Service column.
	 *
	 * Delegates to wpss_get_order_subject(), the single resolver for "what is
	 * this order for" - sub-orders describe their parent, request orders name the
	 * buyer request, and only a genuinely removed service post reads "Deleted".
	 * This column used to own that logic alone while three other surfaces got it
	 * wrong (Basecamp 10208199238).
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_service( $item ): string {
		$subject = wpss_get_order_subject( $item, 'admin' );

		if ( $subject['is_service'] ) {
			return sprintf(
				'<a href="%s" target="_blank">%s</a>',
				esc_url( $subject['url'] ),
				esc_html( $subject['label'] )
			);
		}

		// Sub-orders link to their parent order in this admin, so it opens in place.
		if ( '' !== $subject['url'] ) {
			return sprintf(
				'<a href="%s">%s</a>',
				esc_url( $subject['url'] ),
				esc_html( $subject['label'] )
			);
		}

		return '<em>' . esc_html( $subject['label'] ) . '</em>';
	}

	/**
	 * Customer column.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_customer( $item ): string {
		$user = get_userdata( $item->customer_id );

		if ( ! $user ) {
			return '<em>' . esc_html( wpss_get_member_display_name( (int) $item->customer_id ) ) . '</em>';
		}

		// Name only: the email sat under it on every row and broke a character
		// per line at 820px. It is on hover, and "Email customer" mails it.
		return sprintf(
			'<a href="%s" title="%s">%s</a>',
			esc_url( get_edit_user_link( $user->ID ) ),
			esc_attr( $user->user_email ),
			esc_html( $user->display_name )
		);
	}

	/**
	 * Vendor column.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_vendor( $item ): string {
		$user = get_userdata( $item->vendor_id );

		if ( ! $user ) {
			return '<em>' . esc_html( wpss_get_member_display_name( (int) $item->vendor_id ) ) . '</em>';
		}

		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( get_edit_user_link( $user->ID ) ),
			esc_html( $user->display_name )
		);
	}

	/**
	 * Total column.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_total( $item ): string {
		$payment  = wpss_get_payment_status_label( (string) ( $item->payment_status ?? '' ), ! empty( $item->paid_at ), (string) ( $item->payment_method ?? '' ), $item );
		$contract = $this->contracts[ (int) $item->id ] ?? null;

		// A phased project's own row is marked paid from the start; its money is on the phases.
		if ( $contract && ! wpss_amounts_match( $contract['paid'], $contract['total'], (string) $item->currency ) ) {
			/* translators: %s: amount paid so far on a project with phases */
			$payment = sprintf( __( '%s paid so far', 'wp-sell-services' ), wpss_format_price( $contract['paid'], $item->currency ) );
		}

		return sprintf(
			'%s<small class="wpss-order-row-sub">%s</small>',
			esc_html( wpss_format_price( $contract['total'] ?? (float) $item->total, $item->currency ) ),
			esc_html( $payment )
		);
	}

	/**
	 * Status column.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_status( $item ): string {
		$statuses = ServiceOrder::get_statuses();
		$label    = $statuses[ $item->status ] ?? $item->status;

		// One authority for status→class (wpss_status_class). The hand-map that
		// used to live here was missing refunded / delivered / accepted, so
		// those fell through to a "pending" default and rendered amber.
		$html = sprintf(
			'<span class="%s">%s</span>',
			esc_attr( wpss_status_class( (string) $item->status ) ),
			esc_html( $label )
		);

		// The due date matters only while the seller is working; late says so.
		$working = in_array( $item->status, array( 'in_progress', 'revision_requested', 'late', 'on_hold' ), true );
		if ( $working && ! empty( $item->delivery_deadline ) ) {
			$late  = wpss_is_order_late( $item );
			$html .= sprintf(
				'<small class="wpss-order-row-sub%s" title="%s">%s</small>',
				$late ? ' wpss-order-row-sub--late' : '',
				esc_attr( wpss_deadline_label( $item->delivery_deadline ) ),
				esc_html(
					sprintf(
						/* translators: %s: due date. */
						$late ? __( 'Was due %s', 'wp-sell-services' ) : __( 'Due %s', 'wp-sell-services' ),
						wpss_date_label( $item->delivery_deadline, '—' ) // Stored in UTC (10351460106).
					)
				)
			);
		}

		return $html;
	}

	/**
	 * Date column.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_date( $item ): string {
		$date = strtotime( $item->created_at );

		return sprintf(
			'<time datetime="%s" title="%s">%s</time>',
			esc_attr( gmdate( 'c', $date ) ),
			esc_attr( wpss_datetime_label( $date ) ),
			esc_html( wpss_date_label( $date, '—' ) )
		);
	}

	/**
	 * Status tabs: the owner's triage groups, not 15 raw statuses.
	 *
	 * The groups are wpss_get_order_filter_groups() - the same buckets as the
	 * buyer and seller dashboard chips, plus an Other tab for any status no
	 * group claims, so the tabs always add up to All. The exact status stays
	 * available in the Status filter (Basecamp 10337161480).
	 *
	 * @return array
	 */
	protected function get_views(): array {
		$counts  = $this->get_status_counts();
		$current = $this->get_current_group();
		$base    = $this->type_base_url(); // Tabs keep the type their counts describe.
		$views   = array();

		foreach ( wpss_get_order_filter_groups( $counts ) as $key => $group ) {
			$count = 'all' === $key ? array_sum( $counts ) : array_sum( array_intersect_key( $counts, array_flip( $group['statuses'] ) ) );

			if ( 'all' !== $key && $count < 1 ) {
				continue;
			}

			$views[ $key ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( 'all' === $key ? $base : add_query_arg( 'group', $key, $base ) ),
				$current === $key ? ' class="current" aria-current="page"' : '',
				esc_html( $group['label'] ),
				esc_html( number_format_i18n( $count ) )
			);
		}

		return $views;
	}

	/**
	 * Tabs, plus the same choice as a select for a phone, where eight tabs
	 * took eight lines (admin.css shows one or the other).
	 *
	 * @return void
	 */
	public function views(): void {
		parent::views();

		$counts  = $this->get_status_counts();
		$current = $this->get_current_group();
		$base    = $this->type_base_url(); // Tabs keep the type their counts describe.
		?>
		<label class="screen-reader-text" for="wpss-orders-group-select"><?php esc_html_e( 'Show orders', 'wp-sell-services' ); ?></label>
		<select id="wpss-orders-group-select" class="wpss-orders-group-select" data-wpss-nav>
			<?php
			foreach ( wpss_get_order_filter_groups( $counts ) as $key => $group ) :
				$count = 'all' === $key ? array_sum( $counts ) : array_sum( array_intersect_key( $counts, array_flip( $group['statuses'] ) ) );
				if ( 'all' !== $key && $count < 1 ) {
					continue;
				}
				?>
				<option value="<?php echo esc_url( 'all' === $key ? $base : add_query_arg( 'group', $key, $base ) ); ?>" <?php selected( $current, $key ); ?>>
					<?php echo esc_html( sprintf( '%1$s (%2$s)', $group['label'], number_format_i18n( $count ) ) ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Order count per status in the current scope, memoised for the request.
	 *
	 * @return array<string, int>
	 */
	private function get_status_counts(): array {
		static $counts = null;

		if ( null === $counts ) {
			global $wpdb;
			$table = $wpdb->prefix . 'wpss_orders';

			// Vendor filter for non-admin vendors.
			$vendor_where = ' WHERE 1=1';
			if ( ! current_user_can( 'manage_options' ) && wpss_is_vendor() ) {
				$vendor_where = $wpdb->prepare( ' WHERE vendor_id = %d', get_current_user_id() );
			}
			// The tab counts describe the rows the type filter shows.
			$vendor_where .= $this->order_type_sql();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: $vendor_where is built with prepare() above.
			$rows   = $wpdb->get_results( "SELECT status, COUNT(*) AS count FROM {$table}{$vendor_where} GROUP BY status" );
			$counts = array();
			foreach ( (array) $rows as $row ) {
				$counts[ (string) $row->status ] = (int) $row->count;
			}
		}

		return $counts;
	}

	/**
	 * The status group in the request; 'all' when none or unknown.
	 *
	 * @return string
	 */
	private function get_current_group(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$group = isset( $_GET['group'] ) ? sanitize_key( wp_unslash( $_GET['group'] ) ) : 'all';

		return array_key_exists( $group, wpss_get_order_filter_groups( $this->get_status_counts() ) ) ? $group : 'all';
	}

	/**
	 * WHERE clause and bound values for the current list filters.
	 *
	 * One definition for the table rows and the CSV export, so the file always
	 * holds exactly what the owner was looking at.
	 *
	 * @return array{0: string, 1: array<int, mixed>} Where fragment and its parameters.
	 */
	public function get_filter_sql(): array {
		// Build query.
		$where  = '1=1';
		$params = [];

		// Vendor filter — non-admin vendors only see their own orders.
		if ( ! current_user_can( 'manage_options' ) && wpss_is_vendor() ) {
			$where   .= ' AND vendor_id = %d';
			$params[] = get_current_user_id();
		}

		// Status filter: the exact status when chosen, else the tab's group.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['status'] ) ) {
			$where .= ' AND status = %s';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$params[] = sanitize_key( $_GET['status'] );
		} else {
			$group_statuses = wpss_get_order_filter_groups( $this->get_status_counts() )[ $this->get_current_group() ]['statuses'];
			if ( $group_statuses ) {
				$where .= ' AND status IN (' . implode( ', ', array_fill( 0, count( $group_statuses ), '%s' ) ) . ')';
				$params = array_merge( $params, $group_statuses );
			}
		}

		// Payments to confirm (Dashboard card, Orders bubble): every method confirmed by hand, the same rows
		// wpss_count_payments_to_confirm() counts - Offline, Manual Order's bank transfer/cash/other, add-on gateways.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['to_confirm'] ) ) {
			$where .= ' AND ' . wpss_manual_payment_sql();
		}

		// Payment method: one exact method.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['payment_method'] ) ) {
			$where .= ' AND payment_method = %s';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$params[] = sanitize_key( wp_unslash( $_GET['payment_method'] ) );
		}

		// Vendor and buyer filters (admins only; a vendor is already scoped above).
		if ( current_user_can( 'manage_options' ) ) {
			foreach ( array( 'vendor_id', 'customer_id' ) as $party ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$party_id = isset( $_GET[ $party ] ) ? absint( $_GET[ $party ] ) : 0;
				if ( $party_id ) {
					$where   .= " AND {$party} = %d";
					$params[] = $party_id;
				}
			}
		}

		// Month filter.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['m'] ) ) {
			$where .= ' AND DATE_FORMAT(' . wpss_site_day_sql( 'created_at' ) . ', "%%Y-%%m") = %s';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$params[] = sanitize_text_field( wp_unslash( $_GET['m'] ) );
		}

		$where .= $this->order_type_sql();

		// Search.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['s'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			list( $search_sql, $search_params ) = wpss_order_number_search_sql( sanitize_text_field( wp_unslash( $_GET['s'] ) ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$search_id = absint( ltrim( sanitize_text_field( wp_unslash( $_GET['s'] ) ), '#' ) );
			$where    .= ' AND (' . ( '' !== $search_sql ? $search_sql . ' OR ' : '' ) . 'id = %d)';
			$params    = array_merge( $params, $search_params, array( $search_id ) );
		}

		return [ $where, $params ];
	}

	/**
	 * Get bulk actions.
	 *
	 * @return array
	 */
	protected function get_bulk_actions(): array {
		return [
			'mark_completed' => __( 'Mark as completed', 'wp-sell-services' ),
			'mark_cancelled' => __( 'Mark as cancelled', 'wp-sell-services' ),
		];
	}

	/**
	 * Extra table nav (filters).
	 *
	 * @param string $which Top or bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		?>
		<div class="alignleft actions">
			<?php
			if ( 'all' !== $this->get_current_group() ) {
				// Filtering inside a tab stays inside that tab.
				printf( '<input type="hidden" name="group" value="%s">', esc_attr( $this->get_current_group() ) );
			}

			// Date filter.
			$months = $this->get_order_months();

			if ( ! empty( $months ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$selected_month = isset( $_GET['m'] ) ? sanitize_text_field( wp_unslash( $_GET['m'] ) ) : '';
				?>
				<label class="screen-reader-text" for="filter-by-date"><?php esc_html_e( 'Filter by date', 'wp-sell-services' ); ?></label>
				<select name="m" id="filter-by-date">
					<option value=""><?php esc_html_e( 'All dates', 'wp-sell-services' ); ?></option>
					<?php foreach ( $months as $month ) : ?>
						<option value="<?php echo esc_attr( $month->month ); ?>" <?php selected( $selected_month, $month->month ); ?>>
							<?php echo esc_html( wpss_calendar_date_label( $month->month . '-01', '', 'F Y' ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<?php
			}

			// Sub-order type filter. Lets admins isolate the shared sub-order
			// rows (tips, extensions, milestones) that otherwise read as
			// ambiguous entries in a single flat order list. Only rendered when
			// the current scope actually contains sub-orders, so a plain catalog
			// store never sees an empty dropdown.
			$sub_order_types  = ServiceOrder::get_sub_order_types();
			$present_subtypes = $this->get_present_sub_order_types();

			if ( ! empty( $present_subtypes ) ) {
				$selected_type = $this->selected_type();
				?>
				<label for="wpss-orders-suborder-filter" class="screen-reader-text"><?php esc_html_e( 'Filter by sub-order type', 'wp-sell-services' ); ?></label>
				<select name="suborder_type" id="wpss-orders-suborder-filter">
					<option value="main" <?php selected( $selected_type, 'main' ); ?>><?php esc_html_e( 'Service orders', 'wp-sell-services' ); ?></option>
					<option value="all" <?php selected( $selected_type, 'all' ); ?>><?php esc_html_e( 'All order types', 'wp-sell-services' ); ?></option>
					<?php foreach ( $present_subtypes as $type ) : ?>
						<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $selected_type, $type ); ?>>
							<?php echo esc_html( $sub_order_types[ $type ] ?? ucfirst( $type ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<?php
			}

			// The exact status, for when a group is too broad.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$selected_status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
			?>
			<label for="wpss-orders-status-filter" class="screen-reader-text"><?php esc_html_e( 'Filter by status', 'wp-sell-services' ); ?></label>
			<select name="status" id="wpss-orders-status-filter">
				<option value=""><?php esc_html_e( 'All statuses', 'wp-sell-services' ); ?></option>
				<?php foreach ( ServiceOrder::get_statuses() as $status_key => $status_label ) : ?>
					<option value="<?php echo esc_attr( $status_key ); ?>" <?php selected( $selected_status, $status_key ); ?>><?php echo esc_html( $status_label ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php
			if ( current_user_can( 'manage_options' ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$vendor_filter = isset( $_GET['vendor_id'] ) ? absint( $_GET['vendor_id'] ) : 0;
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$customer_filter = isset( $_GET['customer_id'] ) ? absint( $_GET['customer_id'] ) : 0;

				wpss_admin_search_select(
					array(
						'type'           => 'seller',
						'name'           => 'vendor_id',
						'id'             => 'wpss-orders-vendor-filter',
						'placeholder'    => __( 'All vendors', 'wp-sell-services' ),
						'search_label'   => __( 'Search vendors', 'wp-sell-services' ),
						'selected'       => $vendor_filter,
						'selected_label' => $vendor_filter ? wpss_get_member_display_name( $vendor_filter ) : '',
					)
				);
				wpss_admin_search_select(
					array(
						'type'           => 'user',
						'name'           => 'customer_id',
						'id'             => 'wpss-orders-customer-filter',
						'placeholder'    => __( 'All buyers', 'wp-sell-services' ),
						'search_label'   => __( 'Search buyers', 'wp-sell-services' ),
						'selected'       => $customer_filter,
						'selected_label' => $customer_filter ? wpss_get_member_display_name( $customer_filter ) : '',
					)
				);
			}

			submit_button( __( 'Filter', 'wp-sell-services' ), '', 'filter_action', false );
			?>
		</div>
		<?php
	}

	/**
	 * SQL for the order-type filter, shared by the rows and the tab counts.
	 *
	 * @return string ' AND …' fragment, or '' for all types.
	 */
	private function order_type_sql(): string {
		global $wpdb;

		$type = $this->selected_type();

		if ( 'main' === $type ) {
			// A search for an order number finds it whatever its type: a TIP-… number found nothing (Basecamp 10589163896).
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
			if ( ! empty( $_GET['s'] ) ) {
				return '';
			}

			// Service orders, plus any tip, extension or milestone still awaiting payment: an offline one waits on
			// the admin to mark it paid, and the default list was the only place it could be found.
			$awaiting = wpss_resolve_order_status_group( 'awaiting' );

			return $wpdb->prepare( ' AND ( ' . wpss_order_rows_sql() . ' OR status IN ( ' . implode( ', ', array_fill( 0, count( $awaiting ), '%s' ) ) . ' ) )', ...$awaiting ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		// Restricted to canonical sub-order types so an arbitrary platform value is never injected.
		if ( array_key_exists( $type, ServiceOrder::get_sub_order_types() ) ) {
			return $wpdb->prepare( ' AND platform = %s', $type );
		}

		return '';
	}

	/**
	 * The order type in the request. With none chosen the list shows service
	 * orders, the rows the Dashboard's Total orders counts; 'all' adds tips,
	 * milestones and extensions (owner decision 2026-11-28).
	 *
	 * @return string 'main', 'all' or a sub-order type slug.
	 */
	private function selected_type(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$type = isset( $_GET['suborder_type'] ) ? sanitize_key( wp_unslash( $_GET['suborder_type'] ) ) : '';

		return '' === $type ? 'main' : $type;
	}

	/**
	 * The list URL that keeps the chosen order type.
	 *
	 * @return string
	 */
	private function type_base_url(): string {
		$type = $this->selected_type();

		return admin_url( 'admin.php?page=wpss-orders' . ( 'main' === $type ? '' : '&suborder_type=' . $type ) );
	}

	/**
	 * Get the sub-order type slugs actually present in the current scope.
	 *
	 * Intersects the distinct `platform` values stored on the table with the
	 * canonical sub-order type list so the filter only offers types the admin
	 * really has. Scoped to the current vendor for non-admin vendors.
	 *
	 * @return string[] Sub-order type slugs (subset of ServiceOrder::get_sub_order_types() keys).
	 */
	private function get_present_sub_order_types(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// Vendor filter for non-admin vendors.
		$vendor_where = '';
		if ( ! current_user_can( 'manage_options' ) && wpss_is_vendor() ) {
			$vendor_where = $wpdb->prepare( ' AND vendor_id = %d', get_current_user_id() );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_col(
			"SELECT DISTINCT platform FROM {$table} WHERE platform IS NOT NULL AND platform != ''{$vendor_where} ORDER BY platform ASC"
		);

		$present = array_values( array_filter( array_map( 'strval', (array) $rows ) ) );
		$known   = array_keys( ServiceOrder::get_sub_order_types() );

		return array_values( array_intersect( $present, $known ) );
	}

	/**
	 * Get order months for filter.
	 *
	 * @return array
	 */
	private function get_order_months(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// Vendor filter for non-admin vendors.
		$vendor_where = '';
		if ( ! current_user_can( 'manage_options' ) && wpss_is_vendor() ) {
			$vendor_where = $wpdb->prepare( ' WHERE vendor_id = %d', get_current_user_id() );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results(
			'SELECT DISTINCT DATE_FORMAT(' . wpss_site_day_sql( 'created_at' ) . ", '%Y-%m') as month
			FROM {$table}{$vendor_where}
			ORDER BY month DESC
			LIMIT 24"
		);
	}

	/**
	 * Prepare items.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		$per_page = 20;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_page = $this->get_pagenum();

		[ $where, $params ] = $this->get_filter_sql();

		// Count total.
		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total_items = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) );
		} else {
			// No bound values, but $where may still carry a filter (Service orders only).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: no params means $where holds only constant or prepared fragments from get_filter_sql().
			$total_items = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
		}

		// Sorting.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) ? sanitize_sql_orderby( sanitize_text_field( wp_unslash( $_GET['orderby'] ) ) . ' ASC' ) : 'created_at';
		$orderby = $orderby ? explode( ' ', $orderby )[0] : 'created_at';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order = isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_text_field( wp_unslash( $_GET['order'] ) ) ) ? 'ASC' : 'DESC';

		$allowed_orderby = [ 'id', 'order_number', 'total', 'status', 'created_at' ];
		if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
			$orderby = 'created_at';
		}

		// Get items.
		$offset       = ( $current_page - 1 ) * $per_page;
		$query_params = array_merge( $params, [ $per_page, $offset ] );

		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->items = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE {$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
					$query_params
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->items = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE {$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
					$per_page,
					$offset
				)
			);
		}

		$this->contracts = ( new \WPSellServices\Services\MilestoneService() )->get_contract_totals_for( $this->items );

		// Set pagination.
		$this->set_pagination_args(
			[
				'total_items' => (int) $total_items,
				'per_page'    => $per_page,
				'total_pages' => ceil( (int) $total_items / $per_page ), // not-money: a page count
			]
		);

		// Set column headers.
		$this->_column_headers = [
			$this->get_columns(),
			[],
			$this->get_sortable_columns(),
		];
	}

	/**
	 * Display when no items.
	 *
	 * @return void
	 */
	public function no_items(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		if ( array_filter( array_intersect_key( $_GET, array_flip( array( 'group', 'status', 'm', 'suborder_type', 's', 'vendor_id', 'customer_id' ) ) ) ) ) {
			printf(
				'%s <a href="%s">%s</a>',
				esc_html__( 'No orders match these filters.', 'wp-sell-services' ),
				esc_url( admin_url( 'admin.php?page=wpss-orders' ) ),
				esc_html__( 'Show all orders', 'wp-sell-services' )
			);
			return;
		}
		?>
		<div class="wpss-empty-state">
			<div class="wpss-empty-state__icon">
				<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Icon::render() returns hand-built SVG markup; attribute values are escaped inside the renderer.
				echo \WPSellServices\Services\Icon::render(
					'shopping-bag',
					array(
						'width'  => '48',
						'height' => '48',
					)
				);
				?>
			</div>
			<h2 class="wpss-empty-state__title"><?php esc_html_e( 'No orders yet', 'wp-sell-services' ); ?></h2>
			<p class="wpss-empty-state__body"><?php esc_html_e( 'When buyers purchase services, their orders appear here with full lifecycle tracking.', 'wp-sell-services' ); ?></p>
			<p class="wpss-empty-state__actions">
				<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=wpss_service' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Manage services', 'wp-sell-services' ); ?></a>
				<a href="https://wbcomdesigns.com/docs/wp-sell-services/order-workflow-wpss" class="button button-link" target="_blank" rel="noopener"><?php esc_html_e( 'Learn more', 'wp-sell-services' ); ?></a>
			</p>
		</div>
		<?php
	}
}
