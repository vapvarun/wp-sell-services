<?php
/**
 * Earnings REST Controller
 *
 * @package WPSellServices\API
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\API;

defined( 'ABSPATH' ) || exit;

use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * REST controller for vendor earnings and withdrawals.
 *
 * @since 1.0.0
 */
class EarningsController extends RestController {

	/**
	 * Vendor permission, relaxed for suspended vendors only when the owner allows money access.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function check_vendor_permissions( WP_REST_Request $request ) {
		return $this->check_vendor_money_permissions( $request );
	}


	/**
	 * Resource type.
	 *
	 * @var string
	 */
	protected $rest_base = 'earnings';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// GET /earnings/summary - Get vendor earnings summary.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/summary',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_summary' ),
					'permission_callback' => array( $this, 'check_vendor_permissions' ),
				),
			)
		);

		// GET /earnings/history - Get earnings transaction history.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/history',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_history' ),
					'permission_callback' => array( $this, 'check_vendor_permissions' ),
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'maximum' => 100,
						),
						'period'   => array(
							'description' => __( 'Group by period.', 'wp-sell-services' ),
							'type'        => 'string',
							'enum'        => array_keys( \WPSellServices\Services\EarningsService::get_periods() ),
						),
					),
				),
			)
		);

		// GET /wallet/transactions - Get own wallet transaction ledger.
		register_rest_route(
			$this->namespace,
			'/wallet/transactions',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_wallet_transactions' ),
					'permission_callback' => array( $this, 'check_vendor_permissions' ),
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
						'type'     => array(
							'description'       => __( 'Filter by transaction type.', 'wp-sell-services' ),
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_key',
						),
						'from'     => array(
							'description' => __( 'Only transactions at or after this UTC time (Y-m-d H:i:s).', 'wp-sell-services' ),
							'type'        => 'string',
							'pattern'     => '^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$',
						),
						'to'       => array(
							'description' => __( 'Only transactions at or before this UTC time (Y-m-d H:i:s).', 'wp-sell-services' ),
							'type'        => 'string',
							'pattern'     => '^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$',
						),
					),
				),
			)
		);

		// POST /withdrawals - Request withdrawal.
		register_rest_route(
			$this->namespace,
			'/withdrawals',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'request_withdrawal' ),
					'permission_callback' => array( $this, 'check_withdrawal_create_permissions' ),
					'args'                => array(
						'vendor_id' => array(
							'description' => __( 'Site owner only: record a payment you have already sent to this vendor. Left out, the caller requests their own withdrawal.', 'wp-sell-services' ),
							'type'        => 'integer',
							'minimum'     => 1,
						),
						'note'      => array(
							'description'       => __( 'With vendor_id: the payment reference. The vendor sees it.', 'wp-sell-services' ),
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'amount'  => array(
							'description' => __( 'Withdrawal amount.', 'wp-sell-services' ),
							'type'        => 'number',
							'required'    => true,
						),
						'method'  => array(
							'description' => __( 'Withdrawal method.', 'wp-sell-services' ),
							'type'        => 'string',
							'required'    => true,
						),
						'details' => array(
							'description'       => __( 'Payment details.', 'wp-sell-services' ),
							'type'              => 'object',
							'sanitize_callback' => function ( $details ) {
								return map_deep( (array) $details, 'sanitize_text_field' );
							},
						),
					),
				),
			)
		);

		// GET /withdrawals - Get withdrawal history.
		register_rest_route(
			$this->namespace,
			'/withdrawals',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_withdrawals' ),
					'permission_callback' => fn( WP_REST_Request $request ) => current_user_can( 'manage_options' ) ? true : $this->check_vendor_permissions( $request ), // An administrator sees every vendor's.
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'maximum' => 100,
						),
						'status'   => array(
							'description' => __( 'Filter by status', 'wp-sell-services' ),
							'type'        => 'string',
							'enum'        => array_keys( \WPSellServices\Services\EarningsService::get_withdrawal_statuses() ),
						),
					),
				),
			)
		);

		// PUT /withdrawals/{id} - Process withdrawal (admin).
		register_rest_route(
			$this->namespace,
			'/withdrawals/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'process_withdrawal' ),
					'permission_callback' => array( $this, 'check_admin_permissions' ),
					'args'                => array(
						'status' => array(
							'description' => __( 'New status.', 'wp-sell-services' ),
							'type'        => 'string',
							'required'    => true,
							'enum'        => \WPSellServices\Services\EarningsService::get_processable_withdrawal_statuses(),
						),
						'note'   => array(
							'description' => __( 'Admin note.', 'wp-sell-services' ),
							'type'        => 'string',
						),
					),
				),
				// DELETE /withdrawals/{id} - The vendor cancels their own pending request.
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'cancel_withdrawal' ),
					'permission_callback' => array( $this, 'check_vendor_permissions' ),
				),
			)
		);

		// GET|PUT /withdrawals/profile - The vendor's payout profile (where payouts go).
		register_rest_route(
			$this->namespace,
			'/withdrawals/profile',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_payout_profile' ),
					'permission_callback' => array( $this, 'check_vendor_permissions' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_payout_profile' ),
					'permission_callback' => array( $this, 'check_vendor_permissions' ),
					'args'                => array(
						'method'  => array(
							'type'     => 'string',
							'required' => true,
						),
						'details' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);

		// GET /withdrawals/balances - What each vendor can be paid now (admin).
		register_rest_route(
			$this->namespace,
			'/withdrawals/balances',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_balances' ),
					'permission_callback' => array( $this, 'check_admin_permissions' ),
					'args'                => array(
						'view'     => array(
							'type' => 'string',
							'enum' => array( 'ready', 'hold', 'owes' ),
						),
						'search'   => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
					),
				),
			)
		);

		// GET /withdrawals/methods - Get withdrawal methods.
		register_rest_route(
			$this->namespace,
			'/withdrawals/methods',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_withdrawal_methods' ),
					'permission_callback' => array( $this, 'check_vendor_permissions' ),
				),
			)
		);
	}

	/**
	 * Get earnings summary.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_summary( WP_REST_Request $request ): WP_REST_Response {
		// Delegate to EarningsService — it is the ONE place the balance is
		// computed. This endpoint used to run its own three queries against
		// wpss_orders and wpss_withdrawals, and disagreed with the dashboard on
		// two counts: it ignored the clearance window entirely (reporting money
		// as withdrawable days before it was), and it counted 'approved'
		// withdrawals as already withdrawn rather than as reserved.
		$summary = ( new \WPSellServices\Services\EarningsService() )->get_summary( get_current_user_id() );

		$currency = wpss_get_currency();

		// Floats stay exactly as they were - changing them would break every
		// existing consumer to fix a problem only some clients have. The
		// *_minor integers are added alongside for clients that do arithmetic
		// rather than just print: a withdrawal form has to answer "is this
		// amount within the balance", and in float 63 - 37.8 is
		// 25.200000000000003, which fails a >= check against 25.2.
		return new WP_REST_Response(
			array(
				'total_earned'             => wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) $summary['total_earned'], $currency ), $currency ),
				'total_withdrawn'          => wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) $summary['withdrawn'], $currency ), $currency ),
				'pending_withdrawal'       => wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) $summary['pending_withdrawal'], $currency ), $currency ),
				'available_balance'        => wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) $summary['available_balance'], $currency ), $currency ),
				'in_clearance'             => wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) $summary['in_clearance'], $currency ), $currency ),
				// The dashboard's "Clearing from open orders": not credited yet, so not in total_earned. in_clearance is.
				'pending_clearance'        => wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) $summary['pending_clearance'], $currency ), $currency ),
				// 'negative' when the vendor owes the platform; clients show an explanation, not a bare minus figure.
				// What the admin Vendors screen shows; available_balance also subtracts a withdrawal in progress.
				'ledger_balance'           => wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) $summary['ledger_balance'], $currency ), $currency ),
				'balance_state'            => \WPSellServices\Services\EarningsService::classify_balance( (float) $summary['available_balance'] ),
				'total_earned_minor'       => wpss_amount_to_minor_units( (float) $summary['total_earned'], $currency ),
				'total_withdrawn_minor'    => wpss_amount_to_minor_units( (float) $summary['withdrawn'], $currency ),
				'pending_withdrawal_minor' => wpss_amount_to_minor_units( (float) $summary['pending_withdrawal'], $currency ),
				'available_balance_minor'  => wpss_amount_to_minor_units( (float) $summary['available_balance'], $currency ),
				'in_clearance_minor'       => wpss_amount_to_minor_units( (float) $summary['in_clearance'], $currency ),
				'pending_clearance_minor'  => wpss_amount_to_minor_units( (float) $summary['pending_clearance'], $currency ),
				'currency'                 => $currency,
			)
		);
	}

	/**
	 * Get earnings history.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_history( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;

		$pagination   = $this->get_pagination_args( $request );
		$vendor_id    = get_current_user_id();
		$orders_table = $wpdb->prefix . 'wpss_orders';

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$orders_table} WHERE vendor_id = %d AND status = 'completed'",
				$vendor_id
			)
		);

		$orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, order_number, service_id, status, payment_status, paid_at, total, refunded_amount, vendor_earnings, platform_fee, currency, completed_at, created_at
				FROM {$orders_table}
				WHERE vendor_id = %d AND status = 'completed'
				ORDER BY completed_at DESC
				LIMIT %d OFFSET %d",
				$vendor_id,
				$pagination['per_page'],
				$pagination['offset']
			),
			ARRAY_A
		);

		// One query for the page: the earnings reader asks which orders were credited.
		wpss_get_credited_order_ids( array_map( 'intval', wp_list_pluck( $orders ?: array(), 'id' ) ) );

		$items = array();
		foreach ( $orders ?: array() as $order ) {
			$service = get_post( $order['service_id'] );

			$row_currency = (string) $order['currency'];
			// The one earnings reader, so a refunded order reads here as on the dashboard.
			$money = wpss_get_order_revenue( (object) $order );

			$items[] = array(
				'order_id'              => (int) $order['id'],
				'order_number'          => $order['order_number'],
				'service_title'         => $service ? $service->post_title : __( 'Deleted service', 'wp-sell-services' ),
				'total'                 => (float) $order['total'],
				'vendor_earnings'       => (float) $money->vendor_earnings,
				'commission'            => (float) $money->commission,
				// Minor units alongside the floats, same contract as /orders
				// and /earnings/summary. Per-row currency, not the site
				// default, because a historic row keeps the currency it was
				// sold in and zero-decimal currencies scale differently.
				'total_minor'           => wpss_amount_to_minor_units( (float) $order['total'], $row_currency ),
				'vendor_earnings_minor' => wpss_amount_to_minor_units( (float) $money->vendor_earnings, $row_currency ),
				'commission_minor'      => wpss_amount_to_minor_units( (float) $money->commission, $row_currency ),
				'currency'              => $row_currency,
				'completed_at'          => $this->format_datetime( $order['completed_at'] ),
			);
		}

		return $this->paginated_response( $items, $total, $pagination['page'], $pagination['per_page'] );
	}

	/**
	 * Get the current user's wallet transaction ledger.
	 *
	 * Additive, read-only endpoint exposing the rows in
	 * `wpss_wallet_transactions` for the authenticated vendor only. Returns the
	 * standard list envelope so app/web clients can paginate the ledger that
	 * already drives the admin wallet view and the earnings dashboard balance.
	 *
	 * @since 1.2.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_wallet_transactions( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;

		$pagination = $this->get_pagination_args( $request );
		$user_id    = get_current_user_id();
		$txn_table  = $wpdb->prefix . 'wpss_wallet_transactions';

		$type  = $request->get_param( 'type' );
		$where = $wpdb->prepare( 'user_id = %d', $user_id );

		if ( ! empty( $type ) ) {
			$where .= $wpdb->prepare( ' AND type = %s', sanitize_key( $type ) );
		}

		if ( $request->get_param( 'from' ) ) {
			$where .= $wpdb->prepare( ' AND created_at >= %s', (string) $request->get_param( 'from' ) );
		}

		if ( $request->get_param( 'to' ) ) {
			$where .= $wpdb->prepare( ' AND created_at <= %s', (string) $request->get_param( 'to' ) );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $txn_table from $wpdb->prefix; $where built from $wpdb->prepare fragments only; LIMIT/OFFSET prepared below. gate-ok: prepared fragments only.
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$txn_table} WHERE {$where}" );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, type, amount, currency, description, reference_type, reference_id, status, created_at
				FROM {$txn_table}
				WHERE {$where}
				ORDER BY created_at DESC, id DESC
				LIMIT %d OFFSET %d",
				$pagination['per_page'],
				$pagination['offset']
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Reference types that resolve to an order (incl. order sub-types — tips,
		// extensions and milestones are all stored as sub-orders), mapped to the
		// vendor-facing link label.
		$reference_labels = array(
			'order'     => __( 'View order', 'wp-sell-services' ),
			'tip'       => __( 'View tip', 'wp-sell-services' ),
			'extension' => __( 'View extension', 'wp-sell-services' ),
			'milestone' => __( 'View milestone', 'wp-sell-services' ),
		);

		// No link into a tip when tipping is off: the tip view is hidden, so the
		// link would lead nowhere. The ledger row stays, as plain text, because
		// it is part of what the balance adds up to - removing it would leave a
		// wallet total that its own history cannot explain.
		if ( ! wpss_tipping_enabled() ) {
			unset( $reference_labels['tip'] );
		}

		$items = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$reference_id   = null !== $row['reference_id'] ? (int) $row['reference_id'] : null;
			$reference_type = (string) $row['reference_type'];

			// Build a clickable reference (label + order detail URL) instead of an
			// opaque internal ID. Empty url => the JS renders plain text.
			$reference_label = '';
			$reference_url   = '';
			if ( $reference_id && isset( $reference_labels[ $reference_type ] ) ) {
				$url = wpss_get_order_url( $reference_id );
				if ( '' !== $url ) {
					$reference_label = $reference_labels[ $reference_type ];
					$reference_url   = $url;
				}
			}

			$items[] = array(
				'id'               => (int) $row['id'],
				'type'             => $row['type'],
				'amount'           => (float) $row['amount'],
				// Minor units alongside the float, as everywhere else money is
				// returned. balance_after is not exposed: it is a stored running
				// number that drifts from the ledger SUM; the balance comes from
				// /earnings/summary.
				'amount_minor'     => wpss_amount_to_minor_units( (float) $row['amount'], (string) $row['currency'] ),
				// Whether this row REDUCES the balance. The client cannot infer
				// it from the sign: debits are stored POSITIVE and the sign is
				// applied on read from wpss_get_ledger_debit_types(), so a
				// withdrawal rendered as "+90.00" — a payout looking like a
				// credit. The server owns the debit-type list, so it answers
				// here rather than the JS duplicating the rule.
				'is_debit'         => in_array( $row['type'], wpss_get_ledger_debit_types(), true )
					|| (float) $row['amount'] < 0,
				'currency'         => $row['currency'],
				// Unsigned and formatted the way every other screen shows money
				// ("$22.50"); the client prefixes the +/- from is_debit.
				'amount_formatted' => wpss_format_price( abs( (float) $row['amount'] ), (string) $row['currency'] ),
				'description'      => $row['description'],
				'reference_type'   => $reference_type,
				'reference_id'     => $reference_id,
				'reference_label'  => $reference_label,
				'reference_url'    => $reference_url,
				'status'           => $row['status'],
				'created_at'       => $this->format_datetime( $row['created_at'] ),
				// The date the way every other screen prints it, in the display timezone, so the
				// ledger does not show the browser's day (an evening entry would land on tomorrow).
				'created_at_label' => wpss_date_label( $row['created_at'], '' ),
			);
		}

		return $this->paginated_response( $items, $total, $pagination['page'], $pagination['per_page'] );
	}

	/**
	 * A vendor asks for their own money; only the site owner may name a vendor.
	 *
	 * @since 2.1.1
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function check_withdrawal_create_permissions( WP_REST_Request $request ) {
		return null !== $request->get_param( 'vendor_id' ) ? $this->check_admin_permissions( $request ) : $this->check_vendor_permissions( $request );
	}

	/**
	 * What each vendor can be paid now.
	 *
	 * @since 2.1.1
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_balances( WP_REST_Request $request ): WP_REST_Response {
		$pagination = $this->get_pagination_args( $request );
		$result     = ( new \WPSellServices\Services\EarningsService() )->get_balances(
			array(
				'view'   => (string) $request->get_param( 'view' ),
				'search' => (string) $request->get_param( 'search' ),
				'limit'  => $pagination['per_page'],
				'offset' => $pagination['offset'],
			)
		);
		$currency   = wpss_get_currency();
		$items      = array_map(
			fn( $row ) => array_merge(
				$row,
				array(
					'currency'        => $currency,
					'available_minor' => wpss_amount_to_minor_units( (float) $row['available'], $currency ),
					'hold_until'      => $this->format_datetime( $row['hold_until'] ),
				)
			),
			$result['items']
		);

		return $this->paginated_response( $items, $result['total'], $pagination['page'], $pagination['per_page'] );
	}

	/**
	 * Request withdrawal, or record a payment the site owner has already sent (vendor_id).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function request_withdrawal( WP_REST_Request $request ) {
		$vendor_id = get_current_user_id();
		$amount    = (float) $request->get_param( 'amount' );
		$method    = sanitize_text_field( (string) $request->get_param( 'method' ) );
		$details   = map_deep( (array) ( $request->get_param( 'details' ) ?: array() ), 'sanitize_text_field' );

		/*
		 * One writer for withdrawals.
		 *
		 * This method used to carry its own transaction, its own FOR UPDATE
		 * lock, its own pending-request rule and its own encrypted insert - a
		 * second complete implementation beside EarningsService. Pro's
		 * /wallet/withdraw was a third, and consolidating it onto the service
		 * exposed the split: the queue rule lived here, so the two routes
		 * disagreed about how many open requests a vendor may hold
		 * (Basecamp 10322374689).
		 *
		 * The service now owns every rule - minimum, lock, one-open-request,
		 * balance, encryption, notifications and the wpss_withdrawal_requested
		 * hook - and all three routes call it. ONE FLOW, ONE IMPLEMENTATION, as
		 * CLAUDE.md requires; it is the rule this endpoint broke twice.
		 */
		$service = new \WPSellServices\Services\EarningsService();
		$result  = null !== $request->get_param( 'vendor_id' )
			? $service->record_payment( (int) $request->get_param( 'vendor_id' ), $amount, $method, (string) $request->get_param( 'note' ) )
			: $service->request_withdrawal( $vendor_id, $amount, $method, $details );

		if ( empty( $result['success'] ) ) {
			return new WP_Error(
				(string) ( $result['code'] ?? 'withdrawal_failed' ),
				(string) ( $result['message'] ?? __( 'Failed to create withdrawal request.', 'wp-sell-services' ) ),
				array( 'status' => 400 )
			);
		}

		// The stored row, as GET /withdrawals shows it: the amount is what was checked and saved,
		// not what was posted (28050.904 is saved as 28050.90, QA 10618431846).
		return new WP_REST_Response( $this->prepare_withdrawal( ( new \WPSellServices\Services\EarningsService() )->get_withdrawal( (int) $result['withdrawal_id'] ) ), 201 );
	}

	/**
	 * The caller's payout profile, with the fields each method needs.
	 *
	 * @since 1.8.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_payout_profile( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );
		$service = \WPSellServices\Services\EarningsService::class;
		$profile = $service::get_payout_profile( get_current_user_id() );
		$fields  = array();

		foreach ( array_keys( $service::get_withdrawal_methods() ) as $method ) {
			$fields[ $method ] = $service::get_payout_fields( $method );
		}

		return new WP_REST_Response(
			array(
				'method'      => $profile['method'],
				'details'     => $profile['details'],
				'destination' => '' !== $profile['method'] ? $service::format_payout_destination( $profile['method'], $profile['details'] ) : '',
				'fields'      => $fields,
			)
		);
	}

	/**
	 * Save the caller's payout profile.
	 *
	 * @since 1.8.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_payout_profile( WP_REST_Request $request ) {
		$saved = \WPSellServices\Services\EarningsService::save_payout_profile( get_current_user_id(), (string) $request->get_param( 'method' ), (array) $request->get_param( 'details' ) );

		return is_wp_error( $saved ) ? $saved : $this->get_payout_profile( $request );
	}

	/**
	 * Get withdrawals.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_withdrawals( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;

		$pagination = $this->get_pagination_args( $request );
		$wd_table   = $wpdb->prefix . 'wpss_withdrawals';
		$is_admin   = current_user_can( 'manage_options' );
		$user_id    = get_current_user_id();

		$where = $is_admin ? '1=1' : $wpdb->prepare( 'vendor_id = %d', $user_id );

		$status = $request->get_param( 'status' );
		if ( $status ) {
			$where .= $wpdb->prepare( ' AND status = %s', sanitize_text_field( $status ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: $where is built from prepare() fragments above.
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wd_table} WHERE {$where}" );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wd_table} WHERE {$where} ORDER BY created_at DESC LIMIT %d OFFSET %d",
				$pagination['per_page'],
				$pagination['offset']
			),
			ARRAY_A
		);

		$withdrawals = array();
		foreach ( $items ?: array() as $item ) {
			$withdrawals[] = $this->prepare_withdrawal( $item, $is_admin );
		}

		return $this->paginated_response( $withdrawals, $total, $pagination['page'], $pagination['per_page'] );
	}

	/**
	 * One withdrawal row as the API returns it: the list and the create response share it.
	 *
	 * @since 2.1.0
	 *
	 * @param array<string, mixed> $item     Row from wpss_withdrawals.
	 * @param bool                 $is_admin Add the vendor's name for the admin.
	 * @return array<string, mixed>
	 */
	public function prepare_withdrawal( array $item, bool $is_admin = false ): array {
		$wd = array(
			'id'           => (int) $item['id'],
			'vendor_id'    => (int) $item['vendor_id'],
			'amount'       => (float) $item['amount'],
			// See get_summary(): float kept, integer added. This is the
			// value a client compares against available_balance_minor.
			'amount_minor' => wpss_amount_to_minor_units( (float) $item['amount'], wpss_get_currency() ),
			'currency'     => wpss_get_currency(),
			'method'       => $item['method'],
			'details'      => json_decode( wpss_decrypt_secret( (string) ( $item['details'] ?? '' ) ), true ) ?: array(),
			'status'       => $item['status'],
			'notes'        => $item['admin_note'] ?? '',
			'processed_at' => $this->format_datetime( $item['processed_at'] ?? null ),
			'created_at'   => $this->format_datetime( $item['created_at'] ),
		);

		if ( $is_admin ) {
			$user              = get_user_by( 'id', $item['vendor_id'] );
			$wd['vendor_name'] = wpss_get_member_display_name( (int) ( $user->ID ?? 0 ), __( 'Unknown', 'wp-sell-services' ) );
		}

		return $wd;
	}

	/**
	 * Cancel the caller's pending withdrawal.
	 *
	 * @since 1.8.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function cancel_withdrawal( WP_REST_Request $request ) {
		$result = ( new \WPSellServices\Services\EarningsService() )->cancel_withdrawal( (int) $request['id'], get_current_user_id() );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'id'      => (int) $request['id'],
				'status'  => \WPSellServices\Services\EarningsService::WITHDRAWAL_CANCELLED,
				'message' => __( 'Withdrawal cancelled. The amount is back in your available balance.', 'wp-sell-services' ),
			),
			200
		);
	}

	/**
	 * Process withdrawal (admin).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function process_withdrawal( WP_REST_Request $request ) {
		global $wpdb;

		$withdrawal_id = (int) $request->get_param( 'id' );
		$new_status    = sanitize_text_field( $request->get_param( 'status' ) );
		$note          = sanitize_textarea_field( $request->get_param( 'note' ) ?: '' );
		$wd_table      = $wpdb->prefix . 'wpss_withdrawals';

		// Delegate to the service — the ONE transition path. It row-locks the
		// withdrawal, enforces the terminal-state guard, and for 'completed'
		// routes through mark_paid(), which writes the wallet-ledger debit in
		// the same transaction. This controller used to run its own UPDATE and
		// fire the hook itself: a second, driftable copy of the money path with
		// no vendor notification and no ledger guarantee.
		$result = ( new \WPSellServices\Services\EarningsService() )->process_withdrawal( $withdrawal_id, $new_status, $note );

		if ( empty( $result['success'] ) ) {
			$code        = $result['code'] ?? 'update_failed';
			$http_status = 'not_found' === $code ? 404 : 400;
			return new WP_Error( 'wpss_' . $code, $result['message'], array( 'status' => $http_status ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$withdrawal = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wd_table} WHERE id = %d", $withdrawal_id ),
			ARRAY_A
		);

		if ( $withdrawal ) {
			$withdrawal['notes'] = $withdrawal['admin_note'] ?? '';
		}

		return new WP_REST_Response( $withdrawal );
	}

	/**
	 * Get withdrawal methods.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_withdrawal_methods( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( \WPSellServices\Services\EarningsService::get_withdrawal_methods() );
	}
}
