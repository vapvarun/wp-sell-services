<?php
/**
 * Withdrawals Management Page
 *
 * Admin page for managing vendor withdrawal requests.
 *
 * @package WPSellServices\Admin\Pages
 * @since   1.0.0
 */

declare(strict_types=1);

namespace WPSellServices\Admin\Pages;

use WPSellServices\Services\EarningsService;

defined( 'ABSPATH' ) || exit;

/**
 * Withdrawals Page Class.
 *
 * @since 1.0.0
 */
class WithdrawalsPage {

	/**
	 * Earnings service instance.
	 *
	 * @var EarningsService
	 */
	private EarningsService $earnings_service;

	/**
	 * Admin page hook suffix returned by add_submenu_page().
	 *
	 * Stored so enqueue_scripts() matches the REAL hook — the previous
	 * hardcoded 'wp-sell-services_page_wpss-withdrawals' never matched the
	 * actual 'sell-services_page_wpss-withdrawals' suffix WordPress derives
	 * from the parent menu title, so the page-specific enqueue was dead code.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->earnings_service = new EarningsService();
	}

	/**
	 * Initialize the page.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ), 20 );
		// Priority 20 ensures this runs after Admin::enqueue_scripts registers wpss-admin.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ), 20 );
		add_action( 'wp_ajax_wpss_process_withdrawal', array( $this, 'ajax_process_withdrawal' ) );
		add_action( 'wp_ajax_wpss_bulk_process_withdrawals', array( $this, 'ajax_bulk_process_withdrawals' ) );
		add_action( 'admin_post_wpss_export_withdrawals', array( $this, 'export_csv' ) );
	}

	/**
	 * Add submenu page.
	 *
	 * @return void
	 */
	public function add_menu_page(): void {
		$hook = add_submenu_page(
			'wp-sell-services',
			__( 'Withdrawals', 'wp-sell-services' ),
			wpss_admin_menu_title( __( 'Withdrawals', 'wp-sell-services' ), wpss_count_withdrawals_to_approve() ),
			'manage_options',
			'wpss-withdrawals',
			array( $this, 'render_page' )
		);

		if ( $hook ) {
			$this->hook_suffix = $hook;
			add_action( 'load-' . $hook, array( $this, 'add_help_tabs' ) );
		}
	}

	/**
	 * Register screen help tabs.
	 *
	 * @return void
	 */
	public function add_help_tabs(): void {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$screen->add_help_tab(
			array(
				'id'      => 'wpss-overview',
				'title'   => __( 'Overview', 'wp-sell-services' ),
				'content' => '<p>' . esc_html__( 'Withdrawals are vendor payout requests submitted from their dashboard. Each request carries an amount, a payout method (PayPal, bank transfer, or custom), and a status — pending, approved, completed, rejected, or cancelled by the vendor. Use the filter bar to focus on one status at a time and reconcile against your external payout system.', 'wp-sell-services' ) . '</p>',
			)
		);

		$screen->add_help_tab(
			array(
				'id'      => 'wpss-actions',
				'title'   => __( 'Available actions', 'wp-sell-services' ),
				'content' => '<p>' . esc_html__( 'From each row you can approve, reject, or mark a withdrawal as completed after the external transfer clears. Configure the minimum withdrawal threshold, supported payout methods, and hold period in Settings > Payouts. Rejected and completed rows stay in the history for audit.', 'wp-sell-services' ) . '</p>',
			)
		);

		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'For more information:', 'wp-sell-services' ) . '</strong></p>' .
			'<p><a href="https://wbcomdesigns.com/docs/wp-sell-services/" target="_blank" rel="noopener">' . esc_html__( 'Plugin docs', 'wp-sell-services' ) . '</a></p>' .
			'<p><a href="https://wbcomdesigns.com/docs/wp-sell-services/withdrawals-wpss" target="_blank" rel="noopener">' . esc_html__( 'Withdrawals guide', 'wp-sell-services' ) . '</a></p>'
		);
	}

	/**
	 * Enqueue page scripts.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_scripts( string $hook ): void {
		if ( '' === $this->hook_suffix || $this->hook_suffix !== $hook ) {
			return;
		}

		wp_enqueue_style( 'wpss-admin' );

		// Register wpss-admin if not already registered (e.g. Admin::enqueue_scripts did not run).
		if ( ! wp_script_is( 'wpss-admin', 'registered' ) ) {
			wp_register_script(
				'wpss-admin',
				\WPSS_PLUGIN_URL . 'assets/js/admin.js',
				array( 'jquery', 'jquery-ui-sortable', 'wp-util' ),
				\WPSS_VERSION,
				true
			);
			wp_set_script_translations( 'wpss-admin', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );
		}

		wp_enqueue_script( 'wpss-admin' );

		// Page behaviour: modal actions, bulk apply (wpssConfirm), toasts.
		wp_enqueue_script(
			'wpss-admin-withdrawals',
			\WPSS_PLUGIN_URL . 'assets/js/admin-withdrawals.js',
			array( 'jquery', 'wpss-ui', 'wp-api-fetch' ),
			\WPSS_VERSION,
			true
		);
		wp_set_script_translations( 'wpss-admin-withdrawals', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

		wp_localize_script(
			'wpss-admin-withdrawals',
			'wpssWithdrawals',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'wpss_withdrawals_admin' ),
				'bulkNonce' => wp_create_nonce( 'wpss_withdrawals_bulk' ),
				// Currency parts for the settlement total shown in the bulk
				// mark-paid confirmation. Same pair Admin::enqueue_scripts
				// localizes; wpss_format_price() always prefixes the symbol.
				'i18n'      => array(
					'error'        => __( 'An error occurred. Please try again.', 'wp-sell-services' ),
					'payment'      => array(
						/* translators: %vendor%: vendor name. Replaced in JS. */
						'title'       => __( 'Mark %vendor% as paid', 'wp-sell-services' ),
						'message'     => __( 'Send the money first. This only records the payment and takes it off their balance. No money is sent from this site.', 'wp-sell-services' ),
						/* translators: %amount%: amount. Replaced in JS. */
						'confirm'     => __( 'Mark %amount% as paid', 'wp-sell-services' ),
						/* translators: %amount%: amount that can be paid. Replaced in JS. */
						'available'   => __( 'Available: %amount%', 'wp-sell-services' ),
						/* translators: %destination%: payout method and details. Replaced in JS. */
						'destination' => __( 'Saved by the vendor: %destination%', 'wp-sell-services' ),
						'noDetails'   => __( 'The vendor has not saved any payout details.', 'wp-sell-services' ),
						'amount'      => __( 'Enter the amount you sent.', 'wp-sell-services' ),
						/* translators: %amount%: amount that can be paid. Replaced in JS. */
						'tooMuch'     => __( 'You can record up to %amount%.', 'wp-sell-services' ),
					),
					'selectFirst'  => __( 'Select at least one withdrawal first.', 'wp-sell-services' ),
					/* translators: %action%: bulk action label, %count%: number of selected withdrawals. Placeholders are replaced in JS. */
					'bulkConfirm'  => __( '%action%: %count% selected. This applies to every selected row.', 'wp-sell-services' ),
					// Second confirmation, shown ONLY for bulk mark-as-paid. The
					// plugin records the payout; it never sends the money on the
					// manual rail, and saying so is the whole point of this step.
					'settleTitle'  => __( 'Confirm you have already paid these vendors', 'wp-sell-services' ),
					/* translators: %total%: formatted settlement total, %vendors%: number of distinct vendors, %count%: number of withdrawals, %methods%: payout-method breakdown such as "PayPal x3, Bank Transfer x2". Placeholders are replaced in JS. */
					'settleBody'   => __( 'This settles %total%. Withdrawals: %count%. Vendors: %vendors%. Methods: %methods%. It marks the outstanding amount paid and debits each vendor wallet, but it does NOT send any money. Paying each vendor by their own method is your manual step, outside this site.', 'wp-sell-services' ),
					'settleAction' => __( 'Yes, mark as paid', 'wp-sell-services' ),
					'bulkLabels'   => array(
						'approve'  => __( 'Approve', 'wp-sell-services' ),
						'complete' => __( 'Mark as paid', 'wp-sell-services' ),
						'reject'   => __( 'Reject', 'wp-sell-services' ),
					),
					'noteLabels'   => array(
						'approve'  => __( 'Message to the vendor (optional)', 'wp-sell-services' ),
						'complete' => __( 'Message to the vendor, such as a payment reference (optional)', 'wp-sell-services' ),
						'reject'   => __( 'Reason (the vendor will see this)', 'wp-sell-services' ),
					),
					'titles'       => array(
						'approve'  => __( 'Approve withdrawal', 'wp-sell-services' ),
						'complete' => __( 'Mark as paid', 'wp-sell-services' ),
						'reject'   => __( 'Reject withdrawal', 'wp-sell-services' ),
						'fallback' => __( 'Process withdrawal', 'wp-sell-services' ),
					),
					'descriptions' => array(
						/* translators: %amount% / %vendor% placeholders are replaced in JS. */
						'approve'  => __( 'Approve this withdrawal request for %amount% from %vendor%? This does not send any money. Pay the vendor, then press Mark paid.', 'wp-sell-services' ),
						/* translators: %vendor% placeholder is replaced in JS. */
						'complete' => __( 'Mark this withdrawal as paid. Confirm only after the %amount% payment has actually been sent to %vendor% — this debits their wallet balance.', 'wp-sell-services' ),
						/* translators: %vendor% placeholder is replaced in JS. */
						'reject'   => __( 'Reject this withdrawal request from %vendor%? The funds will be returned to their available balance.', 'wp-sell-services' ),
					),
				),
			)
		);
	}

	/**
	 * Get withdrawals with pagination.
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	private function get_withdrawals( array $args = array() ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_withdrawals';

		$args = wp_parse_args(
			$args,
			array(
				'per_page' => 20,
				'page'     => 1,
				'status'   => '',
				'method'   => '',
				'search'   => '',
				'orderby'  => 'created_at',
				'order'    => 'DESC',
			)
		);

		$where  = array( '1=1' );
		$values = array();

		if ( $args['status'] ) {
			$where[]  = 'w.status = %s';
			$values[] = $args['status'];
		}

		if ( $args['method'] ) {
			$where[]  = 'w.method = %s';
			$values[] = $args['method'];
		}

		// Vendor search: name, email or login - or the withdrawal's own number,
		// which is how the Audit Log links to one.
		if ( '' !== $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '( u.display_name LIKE %s OR u.user_email LIKE %s OR u.user_login LIKE %s OR w.id = %d )';
			$values[] = $like;
			$values[] = $like;
			$values[] = $like;
			$values[] = absint( $args['search'] );
		}

		// Whitelisted: the orderby value is interpolated.
		$columns = array(
			'id'         => 'w.id',
			'amount'     => 'w.amount',
			'status'     => 'w.status',
			'created_at' => 'w.created_at',
		);
		$orderby = $columns[ $args['orderby'] ] ?? 'w.created_at';
		$order   = 'ASC' === $args['order'] ? 'ASC' : 'DESC';

		$where_clause = implode( ' AND ', $where );
		$from         = "{$table} w LEFT JOIN {$wpdb->users} u ON w.vendor_id = u.ID";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fragments are hardcoded or whitelisted; values go through prepare().
		$count_sql = "SELECT COUNT(*) FROM {$from} WHERE {$where_clause}";
		$total     = (int) $wpdb->get_var( $values ? $wpdb->prepare( $count_sql, ...$values ) : $count_sql );

		$withdrawals = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT w.*, u.display_name as vendor_name, u.user_email as vendor_email
				FROM {$from}
				WHERE {$where_clause}
				ORDER BY {$orderby} {$order}, w.id DESC
				LIMIT %d OFFSET %d",
				...array_merge( $values, array( (int) $args['per_page'], ( (int) $args['page'] - 1 ) * (int) $args['per_page'] ) )
			)
		);
		// phpcs:enable

		$this->note_low_balances( $withdrawals );

		return array(
			'withdrawals' => $withdrawals,
			'total'       => $total,
			'pages'       => (int) ceil( $total / $args['per_page'] ), // not-money: a page count
		);
	}

	/**
	 * Say on each open request when the vendor's balance no longer covers it (a refund or a dispute since they
	 * asked), so the owner reads it before sending money, not after. Sets balance_note and cannot_pay.
	 *
	 * @param object[] $withdrawals Rows of one page.
	 * @return void
	 */
	private function note_low_balances( array $withdrawals ): void {
		global $wpdb;

		$open = array_filter( $withdrawals, static fn( $row ) => in_array( $row->status, array( 'pending', 'approved' ), true ) );
		if ( ! $open ) {
			return;
		}

		$vendors  = array_values( array_unique( array_map( static fn( $row ) => (int) $row->vendor_id, $open ) ) );
		$approved = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT vendor_id, SUM(amount) AS amount FROM {$wpdb->prefix}wpss_withdrawals WHERE status = 'approved' AND vendor_id IN (" . implode( ',', array_fill( 0, count( $vendors ), '%d' ) ) . ') GROUP BY vendor_id', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- only %d placeholders are added.
				...$vendors
			),
			OBJECT_K
		);
		// One indexed sum per vendor on the page (20 at most), through the reader that Mark paid checks.
		$balances = array_combine( $vendors, array_map( array( EarningsService::class, 'payable_balance' ), $vendors ) );

		foreach ( $open as $row ) {
			$balance = $balances[ (int) $row->vendor_id ];
			$owed    = (float) ( $approved[ $row->vendor_id ]->amount ?? 0 ) + ( 'pending' === $row->status ? (float) $row->amount : 0.0 );

			if ( wpss_amount_to_minor_units( $balance ) < wpss_amount_to_minor_units( (float) $row->amount ) ) {
				$row->cannot_pay = true;
				/* translators: %s: the vendor's balance. */
				$row->balance_note = sprintf( __( 'Do not send this payment. The vendor\'s balance is now %s, less than this request. Reject it, or wait until they have earned enough.', 'wp-sell-services' ), wpss_format_price( $balance ) );
			} elseif ( wpss_amount_to_minor_units( $balance ) < wpss_amount_to_minor_units( $owed ) ) {
				/* translators: 1: the vendor's balance, 2: total of their approved requests and this one. */
				$row->balance_note = sprintf( __( 'The vendor\'s balance is now %1$s, but their approved requests and this one come to %2$s. Do not pay them all.', 'wp-sell-services' ), wpss_format_price( $balance ), wpss_format_price( $owed ) );
			}
		}
	}

	/**
	 * Get withdrawal statistics.
	 *
	 * @return array
	 */
	private function get_stats(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_withdrawals';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stats = $wpdb->get_row(
			"SELECT
				COUNT(*) as total,
				SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
				SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved,
				SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
				SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected,
				SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
				SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END) as pending_amount,
				SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END) as approved_amount,
				SUM(CASE WHEN status = 'completed' THEN amount ELSE 0 END) as completed_amount
			FROM {$table}"
		);

		return array(
			'total'            => (int) ( $stats->total ?? 0 ),
			'pending'          => (int) ( $stats->pending ?? 0 ),
			'approved'         => (int) ( $stats->approved ?? 0 ),
			'completed'        => (int) ( $stats->completed ?? 0 ),
			'rejected'         => (int) ( $stats->rejected ?? 0 ),
			'cancelled'        => (int) ( $stats->cancelled ?? 0 ),
			'pending_amount'   => (float) ( $stats->pending_amount ?? 0 ),
			'approved_amount'  => (float) ( $stats->approved_amount ?? 0 ),
			'completed_amount' => (float) ( $stats->completed_amount ?? 0 ),
		);
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab.
		if ( 'balances' === sanitize_key( $_GET['tab'] ?? '' ) ) {
			$this->render_balances();
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_page = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$method = isset( $_GET['method'] ) ? sanitize_key( $_GET['method'] ) : '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list controls.
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : 'created_at';
		$order   = isset( $_GET['order'] ) && 'ASC' === strtoupper( sanitize_key( $_GET['order'] ) ) ? 'ASC' : 'DESC';
		// phpcs:enable

		$statuses = EarningsService::get_withdrawal_statuses();
		$methods  = EarningsService::get_manual_methods();

		// Only filter on known values — an unknown slug silently matches nothing.
		if ( $method && ! isset( $methods[ $method ] ) ) {
			$method = '';
		}

		$result      = $this->get_withdrawals(
			array(
				'page'    => $current_page,
				'status'  => $status,
				'method'  => $method,
				'search'  => $search,
				'orderby' => $orderby,
				'order'   => $order,
			)
		);
		$withdrawals = $result['withdrawals'];
		$total       = $result['total'];
		$total_pages = $result['pages'];
		$stats       = $this->get_stats();

		// Status filter links keep the method filter, and vice versa.
		$base_url = admin_url( 'admin.php?page=wpss-withdrawals' );
		if ( $method ) {
			$base_url = add_query_arg( 'method', $method, $base_url );
		}
		?>
		<div class="wrap wpss-listing-page wpss-withdrawals-page">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Withdrawals', 'wp-sell-services' ); ?></h1>
			<hr class="wp-header-end">
			<?php
			// Surface the last bulk-action report (incl. per-row failures) that
			// the post-action reload would otherwise have thrown away.
			$bulk_report_key = 'wpss_bulk_withdrawal_report_' . get_current_user_id();
			$bulk_report     = get_transient( $bulk_report_key );
			if ( $bulk_report ) {
				delete_transient( $bulk_report_key );
				printf(
					'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
					esc_html( (string) $bulk_report )
				);
			}
			?>
			<?php $this->render_tabs( 'requests' ); ?>

			<!-- Stats Cards -->
			<div class="wpss-stats-grid wpss-withdrawal-stats">
				<div class="wpss-stat-card">
					<span class="wpss-stat-card__value"><?php echo esc_html( number_format_i18n( $stats['pending'] ) ); ?></span>
					<span class="wpss-stat-card__label"><?php esc_html_e( 'Pending', 'wp-sell-services' ); ?></span>
					<span class="wpss-stat-card__meta"><?php echo esc_html( wpss_format_price( $stats['pending_amount'] ) ); ?></span>
				</div>
				<div class="wpss-stat-card">
					<span class="wpss-stat-card__value"><?php echo esc_html( number_format_i18n( $stats['approved'] ) ); ?></span>
					<span class="wpss-stat-card__label"><?php esc_html_e( 'Approved, not yet paid', 'wp-sell-services' ); ?></span>
					<span class="wpss-stat-card__meta"><?php echo esc_html( wpss_format_price( $stats['approved_amount'] ) ); ?></span>
				</div>
				<div class="wpss-stat-card">
					<span class="wpss-stat-card__value"><?php echo esc_html( number_format_i18n( $stats['completed'] ) ); ?></span>
					<span class="wpss-stat-card__label"><?php esc_html_e( 'Completed', 'wp-sell-services' ); ?></span>
					<span class="wpss-stat-card__meta"><?php echo esc_html( wpss_format_price( $stats['completed_amount'] ) ); ?></span>
				</div>
				<div class="wpss-stat-card">
					<span class="wpss-stat-card__value"><?php echo esc_html( number_format_i18n( $stats['rejected'] ) ); ?></span>
					<span class="wpss-stat-card__label"><?php esc_html_e( 'Rejected', 'wp-sell-services' ); ?></span>
				</div>
			</div>

			<!-- Filter + content unified card -->
			<div class="wpss-list-card">
				<div class="wpss-list-card__filters wpss-withdrawals-filters">
					<ul class="subsubsub">
						<?php
						$status_links = array(
							''          => array( __( 'All', 'wp-sell-services' ), $stats['total'] ),
							'pending'   => array( __( 'Pending', 'wp-sell-services' ), $stats['pending'] ),
							'approved'  => array( __( 'Approved', 'wp-sell-services' ), $stats['approved'] ),
							'completed' => array( __( 'Completed', 'wp-sell-services' ), $stats['completed'] ),
							'rejected'  => array( __( 'Rejected', 'wp-sell-services' ), $stats['rejected'] ),
							'cancelled' => array( __( 'Cancelled', 'wp-sell-services' ), $stats['cancelled'] ),
						);
						$last_key     = array_key_last( $status_links );
						foreach ( $status_links as $status_key => $link ) :
							$link_url = $status_key ? add_query_arg( 'status', $status_key, $base_url ) : $base_url;
							?>
						<li>
							<a href="<?php echo esc_url( $link_url ); ?>"
								class="<?php echo $status === $status_key ? 'current' : ''; ?>">
								<?php echo esc_html( $link[0] ); ?>
								<span class="count">(<?php echo esc_html( number_format_i18n( $link[1] ) ); ?>)</span>
							</a><?php echo $status_key === $last_key ? '' : ' |'; ?>
						</li>
						<?php endforeach; ?>
					</ul>

					<form method="get" class="wpss-withdrawals-method-filter">
						<input type="hidden" name="page" value="wpss-withdrawals">
						<?php if ( $status ) : ?>
							<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>">
						<?php endif; ?>
						<label for="wpss-filter-method" class="screen-reader-text"><?php esc_html_e( 'Filter by payout method', 'wp-sell-services' ); ?></label>
						<select name="method" id="wpss-filter-method">
							<option value=""><?php esc_html_e( 'All methods', 'wp-sell-services' ); ?></option>
							<?php foreach ( $methods as $method_key => $method_label ) : ?>
								<option value="<?php echo esc_attr( $method_key ); ?>" <?php selected( $method, $method_key ); ?>>
									<?php echo esc_html( $method_label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<label for="wpss-withdrawals-search" class="screen-reader-text"><?php esc_html_e( 'Search vendors', 'wp-sell-services' ); ?></label>
						<input type="search" id="wpss-withdrawals-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Vendor name or email', 'wp-sell-services' ); ?>">
						<button type="submit" class="button"><?php esc_html_e( 'Filter', 'wp-sell-services' ); ?></button>
					</form>

					<?php
					// Export the CURRENT filter. Export never changes a row's
					// status (MONEY-FLOW.md rule 2.4): pay offline first, then
					// come back and Mark paid as a separate deliberate act.
					$export_url = wp_nonce_url(
						add_query_arg(
							array(
								'action' => 'wpss_export_withdrawals',
								'status' => $status,
								'method' => $method,
							),
							admin_url( 'admin-post.php' )
						),
						'wpss_export_withdrawals'
					);
					?>
					<a href="<?php echo esc_url( $export_url ); ?>" class="button wpss-withdrawals-export"><?php esc_html_e( 'Export CSV', 'wp-sell-services' ); ?></a>
				</div>

				<div class="wpss-list-card__body">
			<?php if ( empty( $withdrawals ) ) : ?>
				<div class="wpss-empty-state">
					<div class="wpss-empty-state__icon">
						<?php echo \WPSellServices\Services\Icon::render( 'banknote' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
					<?php if ( $status || $method ) : ?>
						<h2 class="wpss-empty-state__title"><?php esc_html_e( 'No withdrawals match this filter', 'wp-sell-services' ); ?></h2>
						<p class="wpss-empty-state__body"><?php esc_html_e( 'Try a different status or payout method, or clear the filter to see every withdrawal.', 'wp-sell-services' ); ?></p>
						<p class="wpss-empty-state__actions">
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-withdrawals' ) ); ?>" class="wpss-btn wpss-btn--primary"><?php esc_html_e( 'Clear filter', 'wp-sell-services' ); ?></a>
						</p>
					<?php else : ?>
						<h2 class="wpss-empty-state__title"><?php esc_html_e( 'No withdrawals yet', 'wp-sell-services' ); ?></h2>
						<p class="wpss-empty-state__body"><?php esc_html_e( 'When vendors request a payout, their withdrawal requests appear here for approval.', 'wp-sell-services' ); ?></p>
						<p class="wpss-empty-state__actions">
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-settings#payouts' ) ); ?>" class="wpss-btn wpss-btn--primary"><?php esc_html_e( 'Payout settings', 'wp-sell-services' ); ?></a>
							<a href="https://wbcomdesigns.com/docs/wp-sell-services/withdrawals-wpss" class="wpss-empty-state__learn" target="_blank" rel="noopener"><?php esc_html_e( 'Learn more', 'wp-sell-services' ); ?></a>
						</p>
					<?php endif; ?>
				</div>
			<?php else : ?>
			<!-- Bulk actions row (mirrors the Service Moderation pattern). -->
			<div class="tablenav top">
				<div class="alignleft actions bulkactions">
					<label for="bulk-action-selector-top" class="screen-reader-text"><?php esc_html_e( 'Select bulk action', 'wp-sell-services' ); ?></label>
					<select name="bulk_action" id="bulk-action-selector-top" class="wpss-withdrawals-bulk-select">
						<option value=""><?php esc_html_e( 'Bulk actions', 'wp-sell-services' ); ?></option>
						<option value="approve"><?php esc_html_e( 'Approve', 'wp-sell-services' ); ?></option>
						<option value="complete"><?php esc_html_e( 'Mark as paid', 'wp-sell-services' ); ?></option>
						<option value="reject"><?php esc_html_e( 'Reject', 'wp-sell-services' ); ?></option>
					</select>
					<button type="button" class="button wpss-withdrawals-bulk-apply"><?php esc_html_e( 'Apply', 'wp-sell-services' ); ?></button>
				</div>
			</div>

			<!-- Withdrawals Table -->
			<table class="wp-list-table widefat fixed striped wpss-withdrawals-table wpss-stacked-table">
				<thead>
					<tr>
						<td class="manage-column column-cb check-column">
							<input type="checkbox" id="cb-select-all-1" aria-label="<?php esc_attr_e( 'Select all withdrawals', 'wp-sell-services' ); ?>">
						</td>
						<?php wpss_admin_sortable_th( 'id', 'id', __( 'ID', 'wp-sell-services' ), $orderby, $order ); ?>
						<th scope="col" class="column-vendor"><?php esc_html_e( 'Vendor', 'wp-sell-services' ); ?></th>
						<?php wpss_admin_sortable_th( 'amount', 'amount', __( 'Amount', 'wp-sell-services' ), $orderby, $order ); ?>
						<th scope="col" class="column-method"><?php esc_html_e( 'Payout to', 'wp-sell-services' ); ?></th>
						<?php wpss_admin_sortable_th( 'status', 'status', __( 'Status', 'wp-sell-services' ), $orderby, $order ); ?>
						<?php wpss_admin_sortable_th( 'date', 'created_at', __( 'Date', 'wp-sell-services' ), $orderby, $order ); ?>
						<th scope="col" class="column-actions"><?php esc_html_e( 'Actions', 'wp-sell-services' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $withdrawals as $withdrawal ) : ?>
						<?php $this->render_withdrawal_row( $withdrawal, $statuses, $methods ); ?>
					<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr>
						<td class="manage-column column-cb check-column">
							<input type="checkbox" id="cb-select-all-2" aria-label="<?php esc_attr_e( 'Select all withdrawals', 'wp-sell-services' ); ?>">
						</td>
						<th scope="col" class="column-id"><?php esc_html_e( 'ID', 'wp-sell-services' ); ?></th>
						<th scope="col" class="column-vendor"><?php esc_html_e( 'Vendor', 'wp-sell-services' ); ?></th>
						<th scope="col" class="column-amount"><?php esc_html_e( 'Amount', 'wp-sell-services' ); ?></th>
						<th scope="col" class="column-method"><?php esc_html_e( 'Payout to', 'wp-sell-services' ); ?></th>
						<th scope="col" class="column-status"><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></th>
						<th scope="col" class="column-date"><?php esc_html_e( 'Date', 'wp-sell-services' ); ?></th>
						<th scope="col" class="column-actions"><?php esc_html_e( 'Actions', 'wp-sell-services' ); ?></th>
					</tr>
				</tfoot>
			</table>

			<!-- Pagination -->
				<?php wpss_admin_list_pager( (int) $total, 20 ); // get_withdrawals() pages by 20. ?>
			<?php endif; // withdrawals empty check. ?>
				</div><!-- .wpss-list-card__body -->
			</div><!-- .wpss-list-card -->
		</div>

		<?php
	}

	/**
	 * Requests (what vendors asked for) and Balances (what each vendor can be paid now).
	 *
	 * @param string $current requests|balances.
	 * @return void
	 */
	private function render_tabs( string $current ): void {
		$url  = admin_url( 'admin.php?page=wpss-withdrawals' );
		$tabs = array(
			'requests' => array( $url, __( 'Withdrawal requests', 'wp-sell-services' ) ),
			'balances' => array( add_query_arg( 'tab', 'balances', $url ), __( 'Balances', 'wp-sell-services' ) ),
		);
		?>
		<nav class="nav-tab-wrapper wpss-withdrawals-tabs" aria-label="<?php esc_attr_e( 'Withdrawals', 'wp-sell-services' ); ?>">
			<?php foreach ( $tabs as $key => $tab ) : ?>
				<a href="<?php echo esc_url( $tab[0] ); ?>" class="nav-tab<?php echo $key === $current ? ' nav-tab-active' : ''; ?>"<?php echo $key === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $tab[1] ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
	}

	/**
	 * Balances tab: every vendor with a wallet, and Mark paid for money the owner sent outside the site.
	 *
	 * @since 2.1.1
	 *
	 * @return void
	 */
	private function render_balances(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list controls.
		$view     = sanitize_key( $_GET['view'] ?? '' );
		$search   = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$orderby  = sanitize_key( $_GET['orderby'] ?? 'available' );
		$order    = 'ASC' === strtoupper( sanitize_key( $_GET['order'] ?? '' ) ) ? 'ASC' : 'DESC';
		$paged    = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$paid_row = $this->earnings_service->get_withdrawal( absint( $_GET['updated'] ?? 0 ) );
		// phpcs:enable

		// The sort links are built from the current address; the "paid" message is for this load only.
		$_SERVER['REQUEST_URI'] = remove_query_arg( 'updated' );

		$result = $this->earnings_service->get_balances(
			array(
				'view'    => $view,
				'search'  => $search,
				'orderby' => $orderby,
				'order'   => $order,
				'offset'  => ( $paged - 1 ) * 20,
			)
		);
		$url    = admin_url( 'admin.php?page=wpss-withdrawals&tab=balances' );
		$views  = array(
			''      => array( __( 'All', 'wp-sell-services' ), 'all' ),
			'ready' => array( __( 'Ready to pay', 'wp-sell-services' ), 'ready' ),
			'hold'  => array( __( 'On hold', 'wp-sell-services' ), 'hold' ),
			'owes'  => array( __( 'Owes the site', 'wp-sell-services' ), 'owes' ),
		);
		$links  = array();
		foreach ( $views as $key => $link ) {
			$links[] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( array_filter( array( $key, $search ) ) ? add_query_arg( array_filter( array( 'view' => $key, 's' => rawurlencode( $search ) ) ), $url ) : $url ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				$view === $key ? ' class="current" aria-current="page"' : '',
				esc_html( $link[0] ),
				esc_html( number_format_i18n( $result['counts'][ $link[1] ] ?? 0 ) )
			);
		}
		?>
		<div class="wrap wpss-listing-page wpss-withdrawals-page">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Withdrawals', 'wp-sell-services' ); ?></h1>
			<hr class="wp-header-end">
			<?php if ( $paid_row && EarningsService::WITHDRAWAL_COMPLETED === $paid_row['status'] ) : ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					/* translators: 1: vendor name, 2: amount */
					echo esc_html( sprintf( __( '%1$s is marked as paid: %2$s. The vendor has been notified.', 'wp-sell-services' ), wpss_get_member_display_name( (int) $paid_row['vendor_id'], __( 'Deleted user', 'wp-sell-services' ) ), wpss_format_price( (float) $paid_row['amount'] ) ) );
					?>
				</p></div>
			<?php endif; ?>
			<?php $this->render_tabs( 'balances' ); ?>
			<p class="description wpss-balances-intro"><?php esc_html_e( 'What each vendor can be paid now. Pay them by PayPal, bank transfer or any other way, then mark it paid here. This site does not send the money.', 'wp-sell-services' ); ?></p>

			<div class="wpss-list-card">
				<div class="wpss-list-card__filters wpss-withdrawals-filters">
					<ul class="subsubsub">
						<li><?php echo implode( " |</li>\n<li>", $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped above. ?></li>
					</ul>
					<form method="get" class="wpss-withdrawals-method-filter">
						<input type="hidden" name="page" value="wpss-withdrawals">
						<input type="hidden" name="tab" value="balances">
						<?php if ( $view ) : ?>
							<input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>">
						<?php endif; ?>
						<label for="wpss-balances-search" class="screen-reader-text"><?php esc_html_e( 'Search vendors', 'wp-sell-services' ); ?></label>
						<input type="search" id="wpss-balances-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Vendor name or email', 'wp-sell-services' ); ?>">
						<button type="submit" class="button"><?php esc_html_e( 'Filter', 'wp-sell-services' ); ?></button>
					</form>
				</div>
				<div class="wpss-list-card__body">
				<?php if ( ! $result['items'] ) : ?>
					<div class="wpss-empty-state">
						<div class="wpss-empty-state__icon"><?php echo \WPSellServices\Services\Icon::render( 'banknote' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
						<?php if ( $view || '' !== $search ) : ?>
							<h2 class="wpss-empty-state__title"><?php esc_html_e( 'No vendors match this filter', 'wp-sell-services' ); ?></h2>
							<p class="wpss-empty-state__actions"><a href="<?php echo esc_url( $url ); ?>" class="wpss-btn wpss-btn--primary"><?php esc_html_e( 'Clear filter', 'wp-sell-services' ); ?></a></p>
						<?php else : ?>
							<h2 class="wpss-empty-state__title"><?php esc_html_e( 'No vendor has earned anything yet', 'wp-sell-services' ); ?></h2>
							<p class="wpss-empty-state__body"><?php esc_html_e( 'When an order is completed, the vendor and their balance appear here.', 'wp-sell-services' ); ?></p>
						<?php endif; ?>
					</div>
				<?php else : ?>
					<table class="wp-list-table widefat fixed striped wpss-balances-table wpss-stacked-table">
						<thead>
							<tr>
								<?php wpss_admin_sortable_th( 'vendor', 'vendor', __( 'Vendor', 'wp-sell-services' ), $orderby, $order ); ?>
								<th scope="col" class="column-method"><?php esc_html_e( 'Payout to', 'wp-sell-services' ); ?></th>
								<?php wpss_admin_sortable_th( 'amount', 'available', __( 'Available', 'wp-sell-services' ), $orderby, $order ); ?>
								<?php wpss_admin_sortable_th( 'amount', 'on_hold', __( 'On hold', 'wp-sell-services' ), $orderby, $order ); ?>
								<?php wpss_admin_sortable_th( 'amount', 'requested', __( 'Requested', 'wp-sell-services' ), $orderby, $order ); ?>
								<?php wpss_admin_sortable_th( 'amount', 'paid', __( 'Paid to date', 'wp-sell-services' ), $orderby, $order ); ?>
								<th scope="col" class="column-actions"><?php esc_html_e( 'Actions', 'wp-sell-services' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php array_map( array( $this, 'render_balance_row' ), $result['items'] ); ?>
						</tbody>
					</table>
					<?php wpss_admin_list_pager( $result['total'], 20 ); ?>
				<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
		$this->render_payment_form();
	}

	/**
	 * One vendor's balance, with the one thing the owner can do about it.
	 *
	 * @param array<string, mixed> $row Row from EarningsService::get_balances().
	 * @return void
	 */
	private function render_balance_row( array $row ): void {
		$destination = $row['payout_method'] && $row['details'] ? EarningsService::format_payout_destination( $row['payout_method'], $row['details'], false ) : '';
		$amounts     = array(
			__( 'Available', 'wp-sell-services' )    => $row['available'],
			__( 'On hold', 'wp-sell-services' )      => $row['on_hold'],
			__( 'Requested', 'wp-sell-services' )    => $row['requested'],
			__( 'Paid to date', 'wp-sell-services' ) => $row['paid'],
		);
		$first       = array_key_first( $amounts );
		?>
		<tr>
			<td class="column-vendor">
				<div class="wpss-vendor-info">
					<img src="<?php echo esc_url( (string) get_avatar_url( $row['vendor_id'], array( 'size' => 64 ) ) ); ?>" alt="" class="wpss-vendor-avatar">
					<div>
						<div class="wpss-vendor-name"><a href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-vendors&action=view&vendor_id=' . $row['vendor_id'] ) ); ?>"><?php echo esc_html( $row['vendor_name'] ); ?></a></div>
						<div class="wpss-vendor-email"><?php echo esc_html( $row['vendor_email'] ); ?></div>
					</div>
				</div>
			</td>
			<td class="column-method" data-colname="<?php esc_attr_e( 'Payout to', 'wp-sell-services' ); ?>"><span><?php echo esc_html( $destination ? $destination : __( 'No details saved', 'wp-sell-services' ) ); ?></span></td>
			<?php foreach ( $amounts as $label => $amount ) : ?>
				<td class="column-amount" data-colname="<?php echo esc_attr( $label ); ?>">
					<?php if ( $label === $first && $row['ledger'] < 0 ) : ?>
						<strong class="wpss-withdrawal-details--missing">
							<?php
							/* translators: %s: amount the vendor owes the site */
							echo esc_html( sprintf( __( 'Owes %s', 'wp-sell-services' ), wpss_format_price( abs( $row['ledger'] ) ) ) );
							?>
						</strong>
					<?php elseif ( $label === $first ) : ?>
						<strong><?php echo esc_html( wpss_format_price( $amount ) ); ?></strong>
					<?php else : ?>
						<span><?php echo esc_html( wpss_format_price( $amount ) ); ?></span>
					<?php endif; ?>
				</td>
			<?php endforeach; ?>
			<td class="column-actions">
				<div class="wpss-withdrawal-actions">
				<?php if ( $row['open_request'] ) : ?>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-withdrawals&s=' . $row['open_request'] ) ); ?>"><?php esc_html_e( 'View request', 'wp-sell-services' ); ?></a>
				<?php elseif ( $row['available'] > 0 ) : ?>
					<button type="button" class="button button-primary wpss-record-payment"
						data-vendor-id="<?php echo esc_attr( (string) $row['vendor_id'] ); ?>"
						data-vendor="<?php echo esc_attr( $row['vendor_name'] ); ?>"
						data-available="<?php echo esc_attr( number_format( $row['available'], wpss_get_currency_decimals( wpss_get_currency() ), '.', '' ) ); ?>"
						data-method="<?php echo esc_attr( $row['payout_method'] ); ?>"
						data-destination="<?php echo esc_attr( $destination ); ?>"
						aria-label="<?php /* translators: %s: vendor name */ echo esc_attr( sprintf( __( 'Mark %s as paid', 'wp-sell-services' ), $row['vendor_name'] ) ); ?>"><?php esc_html_e( 'Mark paid', 'wp-sell-services' ); ?></button>
				<?php elseif ( $row['ledger'] < 0 ) : ?>
					<span class="wpss-withdrawal-details"><?php esc_html_e( 'Next sales clear this first', 'wp-sell-services' ); ?></span>
				<?php elseif ( $row['hold_until'] ) : ?>
					<span class="wpss-withdrawal-details">
						<?php
						/* translators: %s: date */
						echo esc_html( sprintf( __( 'On hold until %s', 'wp-sell-services' ), wpss_date_label( $row['hold_until'] ) ) );
						?>
					</span>
				<?php elseif ( $row['requested'] > 0 ) : ?>
					<span class="wpss-withdrawal-details"><?php esc_html_e( 'Payout on its way', 'wp-sell-services' ); ?></span>
				<?php else : ?>
					<span class="wpss-withdrawal-details"><?php esc_html_e( 'Nothing to pay', 'wp-sell-services' ); ?></span>
				<?php endif; ?>
				</div>
			</td>
		</tr>
		<?php
	}

	/**
	 * The fields of the Mark paid dialog; admin-withdrawals.js puts them in wpssConfirm().
	 *
	 * @return void
	 */
	private function render_payment_form(): void {
		$step = 1 / ( 10 ** wpss_get_currency_decimals( wpss_get_currency() ) ); // not-money: the input's step.
		?>
		<template id="wpss-payment-form">
			<div class="wpss-confirm__fields">
				<label class="wpss-confirm__label" for="wpss-payment-amount"><?php esc_html_e( 'Amount', 'wp-sell-services' ); ?></label>
				<input type="number" class="wpss-confirm__input" id="wpss-payment-amount" min="<?php echo esc_attr( (string) $step ); ?>" step="<?php echo esc_attr( (string) $step ); ?>" aria-describedby="wpss-payment-available" required>
				<p class="description" id="wpss-payment-available"></p>
				<label class="wpss-confirm__label" for="wpss-payment-method"><?php esc_html_e( 'How you paid', 'wp-sell-services' ); ?></label>
				<select class="wpss-confirm__input" id="wpss-payment-method" aria-describedby="wpss-payment-destination">
					<?php foreach ( EarningsService::get_manual_methods() as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description" id="wpss-payment-destination"></p>
				<label class="wpss-confirm__label" for="wpss-payment-note"><?php esc_html_e( 'Payment reference (optional)', 'wp-sell-services' ); ?></label>
				<input type="text" class="wpss-confirm__input" id="wpss-payment-note" maxlength="191" autocomplete="off" aria-describedby="wpss-payment-note-help">
				<p class="description" id="wpss-payment-note-help"><?php esc_html_e( 'The vendor sees this in their email and history.', 'wp-sell-services' ); ?></p>
			</div>
		</template>
		<?php
	}

	/**
	 * Render withdrawal table row.
	 *
	 * @param object $withdrawal Withdrawal data.
	 * @param array  $statuses   Status labels.
	 * @param array  $methods    Method labels.
	 * @return void
	 */
	private function render_withdrawal_row( object $withdrawal, array $statuses, array $methods ): void {
		$avatar = get_avatar_url( $withdrawal->vendor_id, array( 'size' => 64 ) );
		// array_filter: a blank field (stored as [""]) is no destination either.
		$details = array_filter( (array) json_decode( wpss_decrypt_secret( (string) ( $withdrawal->details ?? '' ) ), true ), static fn( $value ) => is_scalar( $value ) && '' !== trim( (string) $value ) );
		$status  = $withdrawal->status ?? 'pending';
		?>
		<tr data-withdrawal-id="<?php echo esc_attr( $withdrawal->id ); ?>">
			<th scope="row" class="check-column">
				<label class="screen-reader-text" for="wpss-cb-withdrawal-<?php echo esc_attr( $withdrawal->id ); ?>"><?php esc_html_e( 'Select withdrawal', 'wp-sell-services' ); ?></label>
				<?php
				// data-amount / data-vendor-id feed the bulk mark-paid settlement
				// confirmation, which states the exact total and how many vendors
				// it settles before the admin commits.
				?>
				<input type="checkbox" id="wpss-cb-withdrawal-<?php echo esc_attr( $withdrawal->id ); ?>" name="withdrawal_ids[]" value="<?php echo esc_attr( $withdrawal->id ); ?>"
					data-amount="<?php echo esc_attr( (string) (float) $withdrawal->amount ); ?>"
					data-vendor-id="<?php echo esc_attr( (string) (int) $withdrawal->vendor_id ); ?>"
					data-method="<?php echo esc_attr( $methods[ $withdrawal->method ] ?? ucfirst( (string) $withdrawal->method ) ); ?>"
					<?php if ( ! empty( $withdrawal->balance_note ) ) : ?>
						data-balance-note="<?php echo esc_attr( $withdrawal->balance_note ); ?>"
					<?php endif; ?>
					<?php disabled( ! in_array( $status, array( 'pending', 'approved' ), true ) ); ?>>
			</th>
			<td class="column-id">
				<strong>#<?php echo esc_html( $withdrawal->id ); ?></strong>
			</td>
			<td class="column-vendor">
				<div class="wpss-vendor-info">
					<img src="<?php echo esc_url( $avatar ); ?>" alt="" class="wpss-vendor-avatar">
					<div>
						<div class="wpss-vendor-name">
							<a href="<?php echo esc_url( get_edit_user_link( $withdrawal->vendor_id ) ); ?>">
								<?php echo esc_html( $withdrawal->vendor_name ?? __( 'Unknown', 'wp-sell-services' ) ); ?>
							</a>
						</div>
						<div class="wpss-vendor-email">
							<?php echo esc_html( $withdrawal->vendor_email ?? '' ); ?>
						</div>
					</div>
				</div>
			</td>
			<td class="column-amount" data-colname="<?php esc_attr_e( 'Amount', 'wp-sell-services' ); ?>">
				<strong><?php echo esc_html( wpss_format_price( (float) $withdrawal->amount ) ); ?></strong>
			</td>
			<td class="column-method" data-colname="<?php esc_attr_e( 'Payout to', 'wp-sell-services' ); ?>">
				<?php if ( empty( $details ) ) : ?>
					<?php // With details on file the destination line below already starts with the method. ?>
					<?php echo esc_html( $methods[ $withdrawal->method ] ?? ucfirst( $withdrawal->method ) ); ?>
				<?php endif; ?>
				<?php if ( ! empty( $withdrawal->is_auto ) ) : ?>
					<?php
					// is_auto was stored, and changed behaviour - a vendor cannot
					// cancel an automatic withdrawal - but was shown nowhere, so
					// an admin asked "why can't I cancel this?" had no way to
					// tell which ones were automatic. The docs had claimed this
					// badge existed for some time (Basecamp 10235851403).
					?>
					<span class="wpss-badge wpss-badge--default" title="<?php esc_attr_e( 'Raised automatically because the vendor passed the payout threshold. The vendor cannot cancel it.', 'wp-sell-services' ); ?>">
						<?php esc_html_e( 'Auto', 'wp-sell-services' ); ?>
					</span>
				<?php endif; ?>
				<?php if ( ! empty( $details ) ) : ?>
					<div class="wpss-withdrawal-details">
						<?php
						// The full destination: the admin sends this payout by hand.
						echo esc_html( EarningsService::format_payout_destination( (string) $withdrawal->method, $details, false ) );
						?>
					</div>
				<?php elseif ( in_array( $status, array( 'pending', 'approved' ), true ) ) : ?>
					<?php // Requests before 1.8.0 could be made with no details; while the payout is still to be sent, say so beside Mark paid rather than show a bare method. ?>
					<div class="wpss-withdrawal-details wpss-withdrawal-details--missing">
						<?php esc_html_e( 'No payout details on file. Ask the vendor before paying.', 'wp-sell-services' ); ?>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $withdrawal->balance_note ) ) : ?>
					<div class="wpss-withdrawal-details wpss-withdrawal-details--missing" id="wpss-balance-note-<?php echo esc_attr( $withdrawal->id ); ?>"><?php echo esc_html( $withdrawal->balance_note ); ?></div>
				<?php endif; ?>
			</td>
			<td class="column-status" data-colname="<?php esc_attr_e( 'Status', 'wp-sell-services' ); ?>">
				<span class="<?php echo esc_attr( wpss_status_class( $status ) ); ?>">
					<?php echo esc_html( $statuses[ $status ] ?? ucfirst( $status ) ); ?>
				</span>
			</td>
			<td class="column-date" data-colname="<?php esc_attr_e( 'Date', 'wp-sell-services' ); ?>">
				<?php
				// Stored in UTC since 1.8.0 (10351460106), shown in site time.
				// Same short date as the Orders list, full date and time on hover.
				?>
				<span title="<?php echo esc_attr( wpss_datetime_label( $withdrawal->created_at ) ); ?>"><?php echo esc_html( wpss_date_label( $withdrawal->created_at, '—' ) ); ?></span>
				<?php if ( ! empty( $withdrawal->processed_at ) ) : ?>
					<div class="wpss-withdrawal-details">
						<?php
						printf(
							/* translators: %s: date */
							esc_html__( 'Processed: %s', 'wp-sell-services' ),
							esc_html( wpss_date_label( $withdrawal->processed_at, '—' ) )
						);
						?>
					</div>
				<?php endif; ?>
			</td>
			<td class="column-actions">
				<div class="wpss-withdrawal-actions">
					<?php if ( in_array( $status, array( 'pending', 'approved' ), true ) ) : ?>
						<?php // Mark paid is THE terminal step of the manual rail and only an ?>
						<?php // approved request can take it (mark_paid() refuses pending): ?>
						<?php // approve, pay offline, then mark paid. ?>
						<?php if ( 'approved' === $status ) : ?>
							<button type="button" class="button button-primary wpss-process-withdrawal"
									data-withdrawal-id="<?php echo esc_attr( $withdrawal->id ); ?>"
									data-action="complete"
									<?php if ( ! empty( $withdrawal->cannot_pay ) ) : ?>
										disabled aria-describedby="wpss-balance-note-<?php echo esc_attr( $withdrawal->id ); ?>"
									<?php endif; ?>
									data-amount="<?php echo esc_attr( wpss_format_price( (float) $withdrawal->amount ) ); ?>"
									data-vendor="<?php echo esc_attr( $withdrawal->vendor_name ); ?>">
								<?php esc_html_e( 'Mark paid', 'wp-sell-services' ); ?>
							</button>
						<?php else : ?>
							<button type="button" class="button button-primary wpss-process-withdrawal"
									data-withdrawal-id="<?php echo esc_attr( $withdrawal->id ); ?>"
									data-action="approve"
									data-amount="<?php echo esc_attr( wpss_format_price( (float) $withdrawal->amount ) ); ?>"
									data-vendor="<?php echo esc_attr( $withdrawal->vendor_name ); ?>">
								<?php esc_html_e( 'Approve', 'wp-sell-services' ); ?>
							</button>
						<?php endif; ?>
						<button type="button" class="button wpss-withdrawal-reject wpss-process-withdrawal"
								data-withdrawal-id="<?php echo esc_attr( $withdrawal->id ); ?>"
								data-action="reject"
								data-amount="<?php echo esc_attr( wpss_format_price( (float) $withdrawal->amount ) ); ?>"
								data-vendor="<?php echo esc_attr( $withdrawal->vendor_name ); ?>">
							<?php esc_html_e( 'Reject', 'wp-sell-services' ); ?>
						</button>
					<?php else : ?>
						<span class="wpss-withdrawal-details">&mdash;</span>
					<?php endif; ?>
				</div>
			</td>
		</tr>
		<?php
	}

	/**
	 * AJAX handler for processing withdrawal.
	 *
	 * @return void
	 */
	public function ajax_process_withdrawal(): void {
		check_ajax_referer( 'wpss_withdrawals_admin', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sell-services' ) ) );
		}

		$withdrawal_id = absint( $_POST['withdrawal_id'] ?? 0 );
		$action_type   = sanitize_key( $_POST['action_type'] ?? '' );
		$admin_note    = sanitize_textarea_field( wp_unslash( $_POST['admin_note'] ?? '' ) );

		if ( ! $withdrawal_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid withdrawal ID.', 'wp-sell-services' ) ) );
		}

		// Map action to status.
		$status_map = array(
			'approve'  => EarningsService::WITHDRAWAL_APPROVED,
			'complete' => EarningsService::WITHDRAWAL_COMPLETED,
			'reject'   => EarningsService::WITHDRAWAL_REJECTED,
		);

		if ( ! isset( $status_map[ $action_type ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid action.', 'wp-sell-services' ) ) );
		}

		$result = $this->earnings_service->process_withdrawal(
			$withdrawal_id,
			$status_map[ $action_type ],
			$admin_note
		);

		if ( $result['success'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		} else {
			wp_send_json_error( array( 'message' => $result['message'] ) );
		}
	}

	/**
	 * AJAX handler for bulk-processing withdrawals.
	 *
	 * Loops the selected IDs and routes each through the same
	 * `EarningsService::process_withdrawal()` path the per-row Approve /
	 * Reject / Mark-as-completed buttons use, so per-row side-effects
	 * (wallet ledger, audit log, vendor notification, idempotency) stay
	 * identical. Reports the per-id success/failure counts back to the UI.
	 *
	 * @return void
	 */
	public function ajax_bulk_process_withdrawals(): void {
		check_ajax_referer( 'wpss_withdrawals_bulk', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sell-services' ) ), 403 );
		}

		$bulk_action = sanitize_key( $_POST['bulk_action'] ?? '' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- IDs cast to int below.
		$ids_raw = isset( $_POST['withdrawal_ids'] ) ? (array) $_POST['withdrawal_ids'] : array();
		$ids     = array_values( array_filter( array_map( 'absint', $ids_raw ) ) );

		$status_map = array(
			'approve'  => EarningsService::WITHDRAWAL_APPROVED,
			'complete' => EarningsService::WITHDRAWAL_COMPLETED,
			'reject'   => EarningsService::WITHDRAWAL_REJECTED,
		);

		if ( ! isset( $status_map[ $bulk_action ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid bulk action.', 'wp-sell-services' ) ) );
		}

		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'No withdrawals selected.', 'wp-sell-services' ) ) );
		}

		$success = 0;
		$failed  = array();
		foreach ( $ids as $withdrawal_id ) {
			$result = $this->earnings_service->process_withdrawal(
				$withdrawal_id,
				$status_map[ $bulk_action ],
				''
			);
			if ( ! empty( $result['success'] ) ) {
				++$success;
			} else {
				$failed[] = sprintf( '#%d (%s)', $withdrawal_id, (string) ( $result['message'] ?? __( 'failed', 'wp-sell-services' ) ) );
			}
		}

		$message = sprintf(
			/* translators: 1: number of successful withdrawals, 2: total selected */
			_n(
				'Processed %1$d of %2$d withdrawal.',
				'Processed %1$d of %2$d withdrawals.',
				count( $ids ),
				'wp-sell-services'
			),
			$success,
			count( $ids )
		);
		if ( ! empty( $failed ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: comma-separated list of failed IDs and reasons */
				__( 'Failed: %s', 'wp-sell-services' ),
				implode( ', ', $failed )
			);
		}

		// Persist the per-row report so it survives the JS success reload. The
		// success callback reloads the page, which discarded this message and
		// hid partial failures (e.g. "Failed: #12 (already paid)") from the admin.
		set_transient( 'wpss_bulk_withdrawal_report_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );

		wp_send_json_success( array( 'message' => $message ) );
	}

	/**
	 * Stream the current withdrawal filter as CSV (admin-post handler).
	 *
	 * The manual payout rail: export the batch, pay by bank / PayPal bulk
	 * upload OUTSIDE the system, then come back and Mark paid. Columns cover
	 * what a bank transfer or a PayPal bulk-payments upload needs (recipient,
	 * amount, currency, account detail).
	 *
	 * Export NEVER mutates status (MONEY-FLOW.md rule 2.4) — an export that
	 * auto-marked rows paid would lie the moment a transfer failed. This
	 * method runs SELECTs only.
	 *
	 * Batched at 500 rows per query so a 100k-row table streams without
	 * exhausting memory; no LIMIT on the export itself — the admin asked for
	 * the batch, a silently truncated batch means unpaid vendors.
	 *
	 * @return void
	 */
	public function export_csv(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'wp-sell-services' ), 403 );
		}

		check_admin_referer( 'wpss_export_withdrawals' );

		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		$method = isset( $_GET['method'] ) ? sanitize_key( $_GET['method'] ) : '';

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_withdrawals';

		$where  = array( '1=1' );
		$values = array();

		if ( $status ) {
			$where[]  = 'w.status = %s';
			$values[] = $status;
		}

		if ( $method ) {
			$where[]  = 'w.method = %s';
			$values[] = $method;
		}

		$where_clause = implode( ' AND ', $where );
		$currency     = wpss_get_currency();

		$filename = 'wpss-payouts-' . ( $status ? $status . '-' : '' ) . gmdate( 'Ymd-His' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming CSV to the response body.
		$out = fopen( 'php://output', 'w' );

		wpss_fputcsv(
			$out,
			array(
				'withdrawal_id',
				'vendor_id',
				'vendor_name',
				'vendor_email',
				'amount',
				'currency',
				'method',
				'paypal_email',
				'bank_name',
				'account_number',
				'status',
				'requested_at',
				'processed_at',
			)
		);

		$batch_size = 500;
		$last_id    = 0;

		do {
			// Keyset pagination on id — stable while rows are appended, and no
			// O(N) OFFSET walk on large tables.
			$query_values   = $values;
			$query_values[] = $last_id;
			$query_values[] = $batch_size;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT w.*, u.display_name AS vendor_name, u.user_email AS vendor_email
					FROM {$table} w
					LEFT JOIN {$wpdb->users} u ON w.vendor_id = u.ID
					WHERE {$where_clause} AND w.id > %d
					ORDER BY w.id ASC
					LIMIT %d",
					$query_values
				)
			);

			$row_count = count( $rows );

			foreach ( $rows as $row ) {
				$last_id = (int) $row->id;
				$details = json_decode( wpss_decrypt_secret( (string) ( $row->details ?? '' ) ), true ) ?: array();

				wpss_fputcsv(
					$out,
					array(
						(int) $row->id,
						(int) $row->vendor_id,
						(string) ( $row->vendor_name ?? '' ),
						(string) ( $row->vendor_email ?? '' ),
						number_format( (float) $row->amount, wpss_get_currency_decimals( $currency ), '.', '' ),
						$currency,
						(string) $row->method,
						(string) ( $details['email'] ?? '' ),
						(string) ( $details['bank_name'] ?? '' ),
						(string) ( $details['account_number'] ?? '' ),
						(string) $row->status,
						(string) $row->created_at,
						(string) ( $row->processed_at ?? '' ),
					)
				);
			}
		} while ( $row_count === $batch_size );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );
		exit;
	}
}
