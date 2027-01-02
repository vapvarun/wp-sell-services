<?php
/**
 * Orders REST Controller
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
use WPSellServices\Models\ServiceOrder;
use WPSellServices\Services\ConversationService;
use WPSellServices\Services\DeliveryService;
use WPSellServices\Services\OrderService;
use WPSellServices\Services\RequirementsService;

/**
 * REST API controller for orders.
 *
 * @since 1.0.0
 */
class OrdersController extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'orders';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// GET /downloads - the signed-in buyer's digital purchases they may still download.
		register_rest_route(
			$this->namespace,
			'/downloads',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_downloads' ),
					'permission_callback' => array( $this, 'check_permissions' ),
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
					),
				),
			)
		);

		// List orders.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'check_permissions' ),
					'args'                => $this->get_collection_params(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		// Single order.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'check_item_permissions' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'Unique identifier for the order.', 'wp-sell-services' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'check_item_permissions' ),
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::EDITABLE ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		// Order messages/conversation.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/messages',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_messages' ),
					'permission_callback' => array( $this, 'check_item_permissions' ),
					'args'                => array(
						'page'     => array(
							'description' => __( 'Current page.', 'wp-sell-services' ),
							'type'        => 'integer',
							'default'     => 1,
							'minimum'     => 1,
						),
						'per_page' => array(
							'description' => __( 'Items per page.', 'wp-sell-services' ),
							'type'        => 'integer',
							'default'     => 20,
							'minimum'     => 1,
							'maximum'     => 100,
						),
						'since'    => array(
							'description' => __( 'Only return messages after this ISO 8601 datetime.', 'wp-sell-services' ),
							'type'        => 'string',
							'format'      => 'date-time',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_message' ),
					'permission_callback' => array( $this, 'check_item_permissions' ),
					'args'                => array(
						'message'     => array(
							'description' => __( 'Message content.', 'wp-sell-services' ),
							'type'        => 'string',
							'required'    => true,
						),

						/*
						 * Attachment IDs, declared - this route read the param
						 * as a raw array and send_message() json-encoded it
						 * straight into the row, which get_messages() then
						 * handed to the counterparty verbatim. A participant
						 * could inject arbitrary { url, name } objects into the
						 * other party's thread, which renders as a real
						 * attachment pointing anywhere (Basecamp 10321653478,
						 * finding 3). Same shape the sibling
						 * POST /conversations/{id}/messages already publishes.
						 */
						'attachments' => array(
							'description' => __( 'Attachment IDs.', 'wp-sell-services' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'default'     => array(),
						),
					),
				),
			)
		);

		// Order deliverables.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/deliverables',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_deliverables' ),
					'permission_callback' => array( $this, 'check_item_permissions' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_deliverable' ),
					'permission_callback' => array( $this, 'check_vendor_permissions' ),
					// Files are sent as a multipart files[] upload (handled in the
					// callback), not as JSON args - DeliveryService requires raw
					// uploaded-file specs. description is optional (a delivery may
					// be files-only).
					'args'                => array(
						'description' => array(
							'description' => __( 'Deliverable description.', 'wp-sell-services' ),
							'type'        => 'string',
							'required'    => false,
							'default'     => '',
						),
					),
				),
			)
		);

		// One order file, for clients that hold a token and no cookie.
		//
		// The admin-post link that wpss_get_order_file_url() builds authenticates
		// from the session cookie, so an app sending Basic auth got 400 from it
		// and deliverables[].url was false for every private record. This route
		// runs the same wpss_can_read_order_files() gate and the same locate
		// step, then streams the bytes (local) or returns a signed URL (bucket).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/files/(?P<file_id>[A-Za-z0-9\-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_file' ),
					'permission_callback' => array( $this, 'check_file_permissions' ),
					'args'                => array(
						'scope' => array(
							'description' => __( 'Whose file: order (default; {id} is the order), conversation ({id} is a pre-sale conversation), request ({id} is a buyer request) or service ({id} is a digital product).', 'wp-sell-services' ),
							'type'        => 'string',
							'enum'        => array( 'order', 'conversation', 'request', 'service' ),
							'default'     => 'order',
						),
					),
				),
			)
		);

		// Record a payment made outside the plugin (a bank transfer, or a gateway the plugin does not ship) and settle the
		// order the same way the admin Mark as Paid button does. Admin only: it moves money.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/mark-paid',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'mark_order_paid' ),
					'permission_callback' => array( $this, 'check_admin_permissions' ),
					'args'                => array(
						'id'             => array(
							'description' => __( 'Order ID.', 'wp-sell-services' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'transaction_id' => array(
							'description'       => __( 'Reference from the payment provider. Generated when empty.', 'wp-sell-services' ),
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'payment_method' => array(
							'description'       => __( 'Slug stored on the order, for example flutterwave. Empty keeps the order\'s own manual method, else offline. A gateway that takes payment itself is refused.', 'wp-sell-services' ),
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);

		// Order status actions.
		//
		// 'accept' and 'reject' are deliberately absent. Both gated on status
		// 'pending', which nothing in either plugin ever writes - real orders go
		// pending_payment -> pending_requirements -> in_progress - so every call
		// returned 400 and no order could ever reach the state they were written
		// for. There is no vendor-acceptance step in this product; it is
		// payment-first. Advertising verbs that can only fail is worse than not
		// having them.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/(?P<action>start|deliver|complete|revision|cancel|dispute|hold|resume|accept-cancellation|reject-cancellation|retry-refund|assign-refund)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'perform_action' ),
					'permission_callback' => array( $this, 'check_action_permissions' ),
					'args'                => array(
						'id'          => array(
							'description' => __( 'Order ID.', 'wp-sell-services' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'action'      => array(
							'description' => __( 'Action to perform.', 'wp-sell-services' ),
							'type'        => 'string',
							'required'    => true,
						),
						'reason'      => array(
							'description' => __( 'Reason for action (required for reject, cancel, dispute).', 'wp-sell-services' ),
							'type'        => 'string',
						),
						'message'     => array(
							'description' => __( 'deliver only: the delivery note. A delivery needs a note or files.', 'wp-sell-services' ),
							'type'        => 'string',
						),
						'note'        => array(
							'description' => __( 'cancel only: more detail for the other side.', 'wp-sell-services' ),
							'type'        => 'string',
						),
						'description' => array(
							'description' => __( 'dispute only: what happened. Defaults to the reason.', 'wp-sell-services' ),
							'type'        => 'string',
						),
						'amount'      => array(
							'description' => __( 'assign-refund only: part of the waiting refund to assign to this order.', 'wp-sell-services' ),
							'type'        => 'number',
						),
					),
				),
			)
		);

		// Order requirements.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/requirements',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_requirements' ),
					'permission_callback' => array( $this, 'check_item_permissions' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'submit_requirements' ),
					'permission_callback' => array( $this, 'check_customer_permissions' ),
					'args'                => array(
						'requirements' => array(
							'description' => __( 'Requirements data.', 'wp-sell-services' ),
							'type'        => 'object',
							'required'    => true,
						),
					),
				),
			)
		);

		// Skip requirements.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/requirements/skip',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'skip_requirements' ),
					'permission_callback' => array( $this, 'check_customer_permissions' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'Order ID.', 'wp-sell-services' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
			)
		);

		// List sub-orders (milestones + extensions + tips) for a parent.
		// Single normalised view mobile clients can use to render the
		// "related activity" column without making three separate calls.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/sub-orders',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sub_orders' ),
					'permission_callback' => array( $this, 'check_item_permissions' ),
					'args'                => array(
						'type' => array(
							'description' => __( 'Filter by sub-order type: milestone, extension, or tip.', 'wp-sell-services' ),
							'type'        => 'string',
							'enum'        => array_keys( ServiceOrder::get_sub_order_types() ),
						),
					),
				),
			)
		);

		// Order activity log. Disputes already exposed a timeline; orders did
		// not, so an Activity tab had to be invented from notifications or
		// left blank. Same participants-only gate as the order itself.
		// Offline payment proof (Basecamp #10194890682).
		//
		// The third entry point. This project's own rule is frontend + admin +
		// REST for every data store; a receipts table reachable only from two
		// rendered forms would be half a feature, and the mobile client has no
		// other way to submit or read proof of an offline payment.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/receipts',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_receipts' ),
					'permission_callback' => array( $this, 'check_item_permissions' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_receipt' ),
					'permission_callback' => array( $this, 'check_item_permissions' ),
					'args'                => array(
						'note' => array(
							'description' => __( 'Optional reference number or note.', 'wp-sell-services' ),
							'type'        => 'string',
							'required'    => false,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/timeline',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_timeline' ),
					'permission_callback' => array( $this, 'check_item_permissions' ),
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 50,
							'minimum' => 1,
							'maximum' => 100,
						),
					),
				),
			)
		);

		// Order again: put a finished order's package and add-ons back in the buyer's cart.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/reorder',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reorder' ),
					'permission_callback' => array( $this, 'check_item_permissions' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'The finished order to repeat.', 'wp-sell-services' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
			)
		);

		// Trigger payment on an existing order (primarily used for
		// milestone sub-orders where the lock-step rule must be enforced
		// server-side so a crafted URL can't leapfrog phases).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/pay',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'trigger_pay_order' ),
					'permission_callback' => array( $this, 'check_customer_permissions' ),
				),
			)
		);

		// The tax report (owner only: it lists buyers' tax numbers). Same numbers as Sell Services > Tax report.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/tax-report',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_tax_report' ),
					'permission_callback' => 'wpss_rest_require_admin',
					'args'                => array(
						'first' => array(
							'description' => __( 'First day of the period, Y-m-d, in the site timezone.', 'wp-sell-services' ),
							'type'        => 'string',
							'format'      => 'date',
							'required'    => true,
						),
						'last'  => array(
							'description' => __( 'Last day of the period, Y-m-d, included.', 'wp-sell-services' ),
							'type'        => 'string',
							'format'      => 'date',
							'required'    => true,
						),
					),
				),
			)
		);

		// The owner corrects the buyer's details on an issued invoice; amounts never change.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/billing',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'revise_billing' ),
					'permission_callback' => static fn() => current_user_can( 'manage_options' ) || current_user_can( 'wpss_manage_orders' ),
					'args'                => array_fill_keys(
						\WPSellServices\Services\InvoiceService::REVISABLE,
						array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						)
					),
				),
			)
		);

		// Remove requirement file.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/requirements/files/(?P<file_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_requirement_file' ),
					'permission_callback' => array( $this, 'check_customer_permissions' ),
					'args'                => array(
						'id'      => array(
							'description' => __( 'Order ID.', 'wp-sell-services' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'file_id' => array(
							'description' => __( 'Attachment file ID.', 'wp-sell-services' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
			)
		);
	}

	/**
	 * GET /orders/tax-report: the tax charged in a period, per currency, place and tax (TaxReportService).
	 *
	 * @since 2.1.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_tax_report( WP_REST_Request $request ) {
		$bounds = \WPSellServices\Services\TaxReportService::period( (string) $request->get_param( 'first' ), (string) $request->get_param( 'last' ) );
		if ( is_wp_error( $bounds ) ) {
			return $bounds;
		}
		$report = array();
		foreach ( \WPSellServices\Services\TaxReportService::report( $bounds[0], $bounds[1] ) as $currency => $data ) {
			$amount   = static fn( int $minor ): float => wpss_amount_from_minor_units( $minor, (string) $currency );
			$report[] = array(
				'currency' => $currency,
				'totals'   => array(
					'sales'              => $data['totals']['sales'],
					'refunds'            => $data['totals']['refunds'],
					'net'                => $amount( $data['totals']['net'] ),
					'tax'                => $amount( $data['totals']['tax'] ),
					'refunded_tax'       => $amount( $data['totals']['refunded_tax'] ),
					'net_minor'          => $data['totals']['net'],
					'tax_minor'          => $data['totals']['tax'],
					'refunded_tax_minor' => $data['totals']['refunded_tax'],
				),
				'taxes'    => array_values(
					array_map(
						static fn( array $r ): array => array(
							'country'            => $r['country'],
							'state'              => $r['state'],
							'name'               => $r['name'],
							'rate'               => $r['rate'],
							'sales'              => $r['count'],
							'taxable'            => $amount( $r['taxable'] ),
							'tax'                => $amount( $r['tax'] ),
							'refunded_tax'       => $amount( $r['refunded'] ),
							'tax_due'            => $amount( $r['tax'] - $r['refunded'] ),
							// The exact figures: floats can print as 4.3300000000000001 on some hosts.
							'taxable_minor'      => $r['taxable'],
							'tax_minor'          => $r['tax'],
							'refunded_tax_minor' => $r['refunded'],
							'tax_due_minor'      => $r['tax'] - $r['refunded'],
						),
						$data['rows']
					)
				),
				'untaxed'  => array_values(
					array_map(
						static fn( string $why, array $b ): array => array(
							'treatment' => $why,
							'sales'     => $b['count'],
							'net'       => $amount( $b['net'] ),
							'net_minor' => $b['net'],
						),
						array_keys( $data['untaxed'] ),
						$data['untaxed']
					)
				),
			);
		}

		return rest_ensure_response(
			array(
				'first'      => (string) $request->get_param( 'first' ),
				'last'       => (string) $request->get_param( 'last' ),
				'currencies' => $report,
			)
		);
	}

	/**
	 * PATCH /orders/{id}/billing: revise the buyer block of an issued invoice.
	 *
	 * @since 2.1.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function revise_billing( WP_REST_Request $request ) {
		$fields = array_intersect_key( $request->get_params(), array_flip( \WPSellServices\Services\InvoiceService::REVISABLE ) );
		$buyer  = \WPSellServices\Services\InvoiceService::revise_buyer( (int) $request->get_param( 'id' ), $fields, get_current_user_id() );
		if ( is_wp_error( $buyer ) ) {
			return $buyer;
		}
		$order = wpss_get_order( (int) $request->get_param( 'id' ) );

		return rest_ensure_response(
			array(
				'buyer'      => $buyer,
				'revised_at' => $order ? \WPSellServices\Services\InvoiceService::revised_at( $order ) : '',
			)
		);
	}

	/**
	 * Get orders.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$pagination = $this->get_pagination_args( $request );
		$user_id    = get_current_user_id();

		$args = array(
			'limit'  => $pagination['per_page'],
			'offset' => $pagination['offset'],
		);

		// Filter by role.
		$role = $request->get_param( 'role' );
		if ( 'vendor' === $role ) {
			$args['vendor_id'] = $user_id;
		} elseif ( 'customer' === $role ) {
			$args['customer_id'] = $user_id;
		} elseif ( 'all' !== $role || ! current_user_can( 'manage_options' ) ) {
			// Default: show orders where user is either vendor or customer.
			$args['user_id'] = $user_id;
		}

		// Status filter.
		$status = $request->get_param( 'status' );
		if ( $status ) {
			$args['status'] = $status;
		}

		// Exclusion filter.
		//
		// A seller queue is defined by what it is NOT - everything except
		// completed and cancelled - and the only way to express that was to
		// fetch a page and filter client-side. That drops rows silently: a
		// seeded seller with 24 orders had 5 needing action and the app showed
		// 3, losing the two oldest, because the exclusion happened after
		// pagination rather than before it.
		//
		// ServiceOrder has supported status__not_in since account deletion
		// needed it; it was simply never exposed.
		$exclude = $request->get_param( 'status__not_in' );
		if ( ! empty( $exclude ) ) {
			$args['status__not_in'] = array_values( array_filter( array_map( 'sanitize_key', (array) $exclude ) ) );
		}

		// Service filter.
		$service_id = $request->get_param( 'service_id' );
		if ( $service_id ) {
			$args['service_id'] = (int) $service_id;
		}

		$orders = ServiceOrder::query( $args );
		$total  = ServiceOrder::count( $args );

		// Everything prepare_item_for_response() reads per row, loaded once for
		// the page: the two members (name, avatar), the service (title), the
		// submitted requirements and the revision note. Measured at 152 queries
		// for 36 rows before.
		$member_ids  = array();
		$service_ids = array();
		$order_ids   = array();
		foreach ( $orders as $order ) {
			$member_ids[]  = (int) $order->vendor_id;
			$member_ids[]  = (int) $order->customer_id;
			$service_ids[] = (int) $order->service_id;
			$order_ids[]   = (int) $order->id;
		}
		// Users, their meta, and the attachment behind a custom avatar.
		wpss_prime_vendor_card_caches( $member_ids );
		_prime_post_caches( array_values( array_unique( array_filter( $service_ids ) ) ), false, false );
		wpss_prime_order_requirements( $order_ids );
		ServiceOrder::prime_revision_reasons( $order_ids );

		$data = array();
		foreach ( $orders as $order ) {
			$data[] = $this->prepare_item_for_response( $order, $request )->get_data();
		}

		return $this->paginated_response( $data, $total, $pagination['page'], $pagination['per_page'] );
	}

	/**
	 * Get single order.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$order_id = (int) $request->get_param( 'id' );
		$order    = ServiceOrder::find( $order_id );

		if ( ! $order ) {
			return new WP_Error(
				'rest_order_not_found',
				__( 'Order not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		return $this->prepare_item_for_response( $order, $request );
	}

	/**
	 * Update order.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$order_id = (int) $request->get_param( 'id' );
		$order    = ServiceOrder::find( $order_id );

		if ( ! $order ) {
			return new WP_Error(
				'rest_order_not_found',
				__( 'Order not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		// vendor_notes and due_date are not PATCHable. vendor_notes held the
		// cancellation request that drives the 48-hour auto-cancel timer, so a
		// buyer who could write it could cancel an order early (Basecamp
		// 10336370631); due_date was accepted and silently ignored. Refuse both
		// out loud rather than return 200 for nothing.
		foreach ( array( 'vendor_notes', 'due_date' ) as $readonly_field ) {
			if ( $request->has_param( $readonly_field ) ) {
				return new WP_Error(
					'wpss_field_not_writable',
					/* translators: %s: field name */
					sprintf( __( '%s cannot be changed through this endpoint.', 'wp-sell-services' ), $readonly_field ),
					array( 'status' => 400 )
				);
			}
		}

		if ( ! $request->has_param( 'status' ) ) {
			return $this->prepare_item_for_response( $order, $request );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'wpss_field_not_writable',
				__( 'Only an administrator can set an order status directly. Use the order actions instead.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		$new_status = sanitize_key( (string) $request->get_param( 'status' ) );

		// Refunds and disputes have their own actions, which move money and
		// create the dispute. A bare status would do neither.
		if ( ! isset( OrderService::get_settable_statuses()[ $new_status ] ) ) {
			return new WP_Error(
				'wpss_invalid_status',
				__( 'That status cannot be set directly. Refunds and disputes have their own actions.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		if ( $new_status !== $order->status && ! ( new OrderService() )->update_status( $order_id, $new_status ) ) {
			return new WP_Error(
				'wpss_invalid_transition',
				__( 'The order cannot move to that status from its current one.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		$order = ServiceOrder::find( $order_id );

		return $this->prepare_item_for_response( $order, $request );
	}

	/**
	 * Get order messages.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_messages( $request ) {
		$order_id   = (int) $request->get_param( 'id' );
		$pagination = $this->get_pagination_args( $request );
		$since      = $request->get_param( 'since' );

		$conversation_service = new ConversationService();
		$conversation         = $conversation_service->get_by_order( $order_id );

		if ( ! $conversation ) {
			// Create conversation if it doesn't exist yet.
			$conversation = $conversation_service->create_for_order( $order_id );
		}

		if ( ! $conversation ) {
			return $this->paginated_response( array(), 0, $pagination['page'], $pagination['per_page'] );
		}

		$query_args = array(
			'limit'  => $pagination['per_page'],
			'offset' => $pagination['offset'],
		);

		// Support 'since' parameter for efficient polling.
		if ( $since ) {
			$query_args['since'] = sanitize_text_field( $since );
		}

		$messages = $conversation_service->get_messages( (int) $conversation->id, $query_args );
		$total    = $conversation_service->count_messages( (int) $conversation->id );

		$data = array();
		foreach ( $messages as $message ) {
			$data[] = array(
				'id'          => (int) $message->id,
				'order_id'    => $order_id,
				'user_id'     => (int) $message->sender_id,
				'user_name'   => wpss_get_member_display_name( (int) $message->sender_id ),
				'user_avatar' => get_avatar_url( (int) $message->sender_id, array( 'size' => 48 ) ),
				'message'     => $message->content,
				'attachments' => $message->attachments ? json_decode( $message->attachments, true ) : array(),
				'is_system'   => 'system' === $message->type,
				'created_at'  => $this->format_datetime( $message->created_at ),
			);
		}

		return $this->paginated_response( $data, $total, $pagination['page'], $pagination['per_page'] );
	}

	/**
	 * Create order message.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_message( $request ) {
		$order_id     = (int) $request->get_param( 'id' );
		$message_text = sanitize_textarea_field( $request->get_param( 'message' ) );
		$user_id      = get_current_user_id();

		if ( empty( $message_text ) ) {
			return new WP_Error(
				'rest_invalid_message',
				__( 'Message cannot be empty.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		$conversation_service = new ConversationService();
		$conversation         = $conversation_service->get_by_order( $order_id );

		if ( ! $conversation ) {
			$conversation = $conversation_service->create_for_order( $order_id );
		}

		if ( ! $conversation ) {
			return new WP_Error(
				'rest_conversation_failed',
				__( 'Failed to create or find conversation.', 'wp-sell-services' ),
				array( 'status' => 500 )
			);
		}

		$attachments_raw = $request->get_param( 'attachments' );
		$attachments     = is_array( $attachments_raw ) ? $attachments_raw : array();

		$message = $conversation_service->send_message(
			(int) $conversation->id,
			$user_id,
			$message_text,
			$attachments
		);

		if ( ! $message ) {
			return new WP_Error(
				'rest_message_failed',
				__( 'Failed to create message.', 'wp-sell-services' ),
				array( 'status' => 500 )
			);
		}

		// Trigger notification.
		do_action( 'wpss_order_message_created', (int) $message->id, $order_id, $user_id );

		$user = get_userdata( $user_id );

		return new WP_REST_Response(
			array(
				'id'          => (int) $message->id,
				'order_id'    => $order_id,
				'user_id'     => $user_id,
				'user_name'   => $user->display_name,
				'user_avatar' => get_avatar_url( $user_id, array( 'size' => 48 ) ),
				'message'     => $message->content,
				'attachments' => $attachments,
				'is_system'   => false,
				'created_at'  => wpss_rest_date( $message->created_at ),
			),
			201
		);
	}

	/**
	 * Get order deliverables.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_deliverables( $request ) {
		$order_id = (int) $request->get_param( 'id' );

		$delivery_service = new DeliveryService();
		$deliveries       = $delivery_service->get_order_deliveries( $order_id );

		$data = array();
		foreach ( $deliveries as $delivery ) {
			$attachments = $delivery->attachments ? json_decode( $delivery->attachments, true ) : array();
			$file_data   = array();

			if ( is_array( $attachments ) ) {
				foreach ( $attachments as $attachment ) {
					$file_data[] = $this->prepare_file_for_response( $attachment, (int) $delivery->order_id );
				}
			}

			$data[] = array(
				'id'               => (int) $delivery->id,
				'order_id'         => (int) $delivery->order_id,
				'description'      => $delivery->message,
				'files'            => $file_data,
				'status'           => $delivery->status,
				'version'          => (int) $delivery->version,
				'response_message' => $delivery->response_message,
				'responded_at'     => wpss_rest_date( $delivery->responded_at ),
				'created_at'       => wpss_rest_date( $delivery->created_at ),
			);
		}

		return new WP_REST_Response( $data );
	}

	/**
	 * Shape one stored file for a payload.
	 *
	 * Since 1.7.0 an attachment is a record (id, name, type, size, path or
	 * remote_path) rather than an attachment post id. This method treated every
	 * entry as a post id, so a record came back with url false and a name of ''.
	 * A record now points at GET /orders/{id}/files/{file}; a pre-1.7.0 integer
	 * still resolves through the media library.
	 *
	 * @since 1.7.1
	 *
	 * @param array<string,mixed>|int|string $attachment Stored entry.
	 * @param int                            $order_id   Order the file belongs to.
	 * @return array{id:string,url:string|null,name:string,type:string,size:int}
	 */
	private function prepare_file_for_response( $attachment, int $order_id ): array {
		if ( ! is_array( $attachment ) ) {
			$attachment_id = (int) $attachment;

			return array(
				'id'   => (string) $attachment_id,
				'url'  => wp_get_attachment_url( $attachment_id ) ?: null,
				'name' => get_the_title( $attachment_id ),
				'type' => (string) get_post_mime_type( $attachment_id ),
				'size' => 0,
			);
		}

		$file_id = (string) ( $attachment['id'] ?? '' );

		return array(
			'id'   => $file_id,
			'url'  => '' !== $file_id ? rest_url( sprintf( '%s/%s/%d/files/%s', $this->namespace, $this->rest_base, $order_id, rawurlencode( $file_id ) ) ) : null,
			'name' => (string) ( $attachment['name'] ?? '' ),
			'type' => (string) ( $attachment['type'] ?? '' ),
			'size' => (int) ( $attachment['size'] ?? 0 ),
		);
	}

	/**
	 * GET /orders/{id}/files/{file_id}
	 *
	 * Over HTTP a locally stored file is streamed as the response body, with
	 * Content-Disposition, in place of JSON. A file held in a bucket answers
	 * JSON carrying a signed `url` good for `expires_in` seconds. In-process
	 * callers (rest_do_request(), the batch route) always get the JSON.
	 *
	 * @since 1.7.1
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_file( $request ) {
		$order_id = (int) $request->get_param( 'id' );
		$file_id  = sanitize_text_field( (string) $request->get_param( 'file_id' ) );

		$located = wpss_locate_order_file( $order_id, $file_id, (string) $request->get_param( 'scope' ) );

		if ( is_wp_error( $located ) ) {
			return $located;
		}

		/**
		 * Fires when a stored file is handed to the person allowed to read it, on the web link or this route.
		 *
		 * The audit log keeps one row per download of a digital product's file.
		 *
		 * @since 2.0.0
		 *
		 * @param string              $scope    order|conversation|request|service.
		 * @param int                 $scope_id The scope's id.
		 * @param array<string,mixed> $record   The file record.
		 * @param int                 $user_id  Who downloaded it.
		 */
		do_action( 'wpss_file_downloaded', (string) $request->get_param( 'scope' ), $order_id, $located['record'], get_current_user_id() );

		$record = $located['record'];
		$data   = array(
			'id'         => (string) ( $record['id'] ?? $file_id ),
			'name'       => (string) ( $record['name'] ?? '' ),
			'type'       => (string) ( $record['type'] ?? '' ),
			'size'       => (int) ( $record['size'] ?? 0 ),
			'url'        => $located['url'] ?? null,
			'expires_in' => $located['expires_in'] ?? null,
		);

		if ( isset( $located['path'] ) ) {
			$path = $located['path'];

			add_filter(
				'rest_pre_serve_request',
				static function ( $served, $result, $served_request ) use ( $request, $record, $path ) {
					// Only the request that located the file - never the outer
					// request of a /batch that happened to include it.
					if ( $served || $served_request !== $request ) {
						return $served;
					}

					wpss_stream_order_file( $record, $path );

					return true;
				},
				10,
				3
			);
		}

		return new WP_REST_Response( $data );
	}

	/**
	 * The signed-in buyer's digital purchases, newest first, each with its current file.
	 *
	 * @since 2.0.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_downloads( $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$args    = $this->get_pagination_args( $request );
		$rows    = wpss_get_buyer_downloads( $user_id, 0, $args['per_page'], ( $args['page'] - 1 ) * $args['per_page'] );

		return $this->paginated_response(
			array_map( 'wpss_buyer_download_for_client', $rows ),
			wpss_get_buyer_downloads( $user_id, 0, 0 ),
			$args['page'],
			$args['per_page']
		);
	}

	/**
	 * Create order deliverable.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_deliverable( $request ) {
		$order_id    = (int) $request->get_param( 'id' );
		$description = sanitize_textarea_field( (string) $request->get_param( 'description' ) );

		// Raw multipart uploads (the delivery composer posts files[]).
		// DeliveryService::submit()/process_file() require uploaded-file specs
		// (tmp_name), so we feed the normalized $_FILES group - the same shape
		// the legacy admin-ajax deliver handler used.
		$files       = array();
		$file_params = $request->get_file_params();
		if ( ! empty( $file_params['files'] ) ) {
			$files = wpss_normalize_uploaded_files( (array) $file_params['files'] );
		}

		// Use DeliveryService to create the delivery.
		$delivery_service = new DeliveryService();
		$result           = $delivery_service->submit( $order_id, $description, $files );

		if ( ! $result && '' !== $delivery_service->get_last_error() ) {
			return new WP_Error( 'rest_deliverable_file_refused', $delivery_service->get_last_error(), array( 'status' => 400 ) );
		}

		if ( ! $result ) {
			return new WP_Error(
				'rest_deliverable_failed',
				__( 'Failed to create deliverable. Order may not be in correct status.', 'wp-sell-services' ),
				array( 'status' => 500 )
			);
		}

		// Get the latest delivery to return in response.
		$deliveries = $delivery_service->get_order_deliveries( $order_id );
		$delivery   = ! empty( $deliveries ) ? end( $deliveries ) : null;

		if ( ! $delivery ) {
			return new WP_Error(
				'rest_deliverable_failed',
				__( 'Delivery created but could not be retrieved.', 'wp-sell-services' ),
				array( 'status' => 500 )
			);
		}

		// Decode attachments if JSON string.
		$attachments = $delivery->attachments ?? array();
		if ( is_string( $attachments ) ) {
			$decoded     = json_decode( $attachments, true );
			$attachments = is_array( $decoded ) ? $decoded : array();
		}

		return new WP_REST_Response(
			array(
				'id'          => (int) $delivery->id,
				'order_id'    => $order_id,
				'description' => $delivery->message ?? $description,
				'files'       => $attachments,
				'version'     => (int) ( $delivery->version ?? 1 ),
				'status'      => $delivery->status ?? 'pending',
				'created_at'  => $delivery->created_at ?? current_time( 'mysql', true ),
			),
			201
		);
	}

	/**
	 * Perform order action.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function perform_action( $request ) {
		$order_id = (int) $request->get_param( 'id' );
		$action   = $request->get_param( 'action' );
		$reason   = sanitize_textarea_field( $request->get_param( 'reason' ) ?? '' );

		$order = ServiceOrder::find( $order_id );

		if ( ! $order ) {
			return new WP_Error(
				'rest_order_not_found',
				__( 'Order not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		$user_id       = get_current_user_id();
		$is_vendor     = (int) $order->vendor_id === $user_id;
		$is_customer   = (int) $order->customer_id === $user_id;
		$is_admin      = current_user_can( 'manage_options' );
		$order_service = new OrderService();

		$result = false;
		$error  = null;

		switch ( $action ) {
			case 'start':
				if ( ! $is_vendor && ! $is_admin ) {
					$error = __( 'Only the vendor can start work.', 'wp-sell-services' );
				} elseif ( ! in_array( $order->status, OrderService::STARTABLE_STATUSES, true ) ) {
					$error = __( 'Order cannot be started in current status.', 'wp-sell-services' );
				} else {
					$result = $order_service->start_work( $order_id );
					if ( $result ) {
						/**
						 * Fires when the vendor starts work on an order through the start action (REST or the
						 * legacy wpss_start_work AJAX wrapper).
						 *
						 * @since 1.0.0
						 *
						 * @param int $order_id Order ID.
						 */
						do_action( 'wpss_order_started', $order_id );
					}
				}
				break;

			case 'deliver':
				if ( ! $is_vendor && ! $is_admin ) {
					$error = __( 'Only the vendor can deliver orders.', 'wp-sell-services' );
				} elseif ( ! in_array( $order->status, array( 'in_progress', 'revision_requested', 'late' ), true ) ) {
					$error = __( 'Order cannot be delivered in current status.', 'wp-sell-services' );
				} else {
					// Through DeliveryService, the same seam the web AJAX handler
					// and POST /orders/{id}/deliverables both use.
					//
					// This used to call update_status( STATUS_DELIVERED ) directly.
					// It returned 200, so it looked like it worked - and then the
					// order was stranded: no delivery row for the buyer to open,
					// and a status no template understands. Every buyer-side
					// surface keys on pending_approval, so the approval panel
					// never rendered, "Accept delivery" failed its own guard and
					// the revision button was hidden. A successful call left the
					// order unfinishable by either party.
					// The files a client posts with the action are delivered with it, exactly as
					// POST /orders/{id}/deliverables does; they used to be dropped without a word.
					$files       = array();
					$file_params = $request->get_file_params();
					if ( ! empty( $file_params['files'] ) ) {
						$files = wpss_normalize_uploaded_files( (array) $file_params['files'] );
					}

					$delivery = new \WPSellServices\Services\DeliveryService();
					$result   = $delivery->submit( $order_id, (string) $request->get_param( 'message' ), $files );

					if ( ! $result ) {
						$error = '' !== $delivery->get_last_error()
							? $delivery->get_last_error()
							: __( 'Delivery could not be submitted.', 'wp-sell-services' );
					}
				}
				break;

			case 'complete':
				if ( ! $is_customer && ! $is_admin ) {
					$error = __( 'Only the buyer can mark orders as complete.', 'wp-sell-services' );
				} elseif ( ! in_array( $order->status, array( 'delivered', 'pending_approval' ), true ) ) {
					$error = __( 'Order cannot be completed in current status.', 'wp-sell-services' );
				} elseif ( ( new \WPSellServices\Services\MilestoneService() )->is_contract( $order ) ) {
					$error = __( 'This project is approved phase by phase. Approve the delivered phase instead.', 'wp-sell-services' );
				} elseif ( ServiceOrder::STATUS_PENDING_APPROVAL === $order->status ) {
					/*
					 * Approving from pending_approval IS accepting the delivery.
					 *
					 * This called update_status() straight to completed, which
					 * leaves the delivery row on 'pending' - so the order read
					 * Completed while the Delivery panel still read Pending, and
					 * both parties were left unsure whether the handover had
					 * actually happened (Basecamp 10304615155). The AJAX path the
					 * dashboard button uses has always gone through accept();
					 * this is the same flow reached over REST.
					 *
					 * accept() marks the delivery, completes the order in the
					 * same call, and fires wpss_delivery_accepted - which this
					 * path was also skipping.
					 */
					$result = ( new \WPSellServices\Services\DeliveryService() )->accept( $order_id );

					if ( ! $result ) {
						$error = __( 'Delivery could not be accepted.', 'wp-sell-services' );
					}
				} else {
					// 'delivered' has no pending delivery row to accept.
					$result = $order_service->update_status( $order_id, ServiceOrder::STATUS_COMPLETED );
				}
				break;

			case 'revision':
				if ( ! $is_customer && ! $is_admin ) {
					$error = __( 'Only the buyer can request a revision.', 'wp-sell-services' );
				} elseif ( ! in_array( $order->status, array( 'delivered', 'pending_approval' ), true ) ) {
					$error = __( 'Cannot request revision in current status.', 'wp-sell-services' );
				} elseif ( ! $order->can_request_revision() ) {
					$error = __( 'Revision limit reached for this order.', 'wp-sell-services' );
				} else {
					$result = ( new \WPSellServices\Services\DeliveryService() )->request_revision( $order_id, $reason );
				}
				break;

			case 'hold':
				// Admin only: a seller pausing their own deadline clock is a loophole (see order-lifecycle docs).
				if ( ! $is_admin ) {
					$error = __( 'Only an administrator can put an order on hold.', 'wp-sell-services' );
				} elseif ( 'in_progress' !== $order->status ) {
					$error = __( 'Only in-progress orders can be put on hold.', 'wp-sell-services' );
				} else {
					$result = $order_service->update_status( $order_id, ServiceOrder::STATUS_ON_HOLD );
				}
				break;

			case 'retry-refund':
				// A refund the gateway refused (see OrderService::refund()).
				// The site owner's call only: it moves money.
				if ( ! $is_admin ) {
					$error = __( 'Only an administrator can retry a refund.', 'wp-sell-services' );
				} else {
					$retry  = $order_service->retry_refund( $order_id );
					$result = $retry['ok'];
					if ( ! $result ) {
						$error = $retry['message'];
					}
				}
				break;

			case 'assign-refund':
				// A refund the payment platform reported without naming the gig.
				if ( ! $is_admin ) {
					$error = __( 'Only an administrator can assign a refund.', 'wp-sell-services' );
				} else {
					$amount   = $request->get_param( 'amount' );
					$assigned = ( new \WPSellServices\Services\PendingRefundService() )->assign( $order_id, is_numeric( $amount ) ? (float) $amount : null );
					$result   = $assigned['ok'];
					if ( ! $result ) {
						$error = $assigned['message'];
					}
				}
				break;

			case 'resume':
				if ( ! $is_admin ) {
					$error = __( 'Only an administrator can resume an order.', 'wp-sell-services' );
				} elseif ( 'on_hold' !== $order->status ) {
					$error = __( 'Only on-hold orders can be resumed.', 'wp-sell-services' );
				} else {
					$result = $order_service->update_status( $order_id, ServiceOrder::STATUS_IN_PROGRESS );
				}
				break;

			case 'cancel':
				if ( $is_admin ) {
					// Admin can always cancel.
					if ( empty( $reason ) ) {
						$error = __( 'Reason is required for cancellation.', 'wp-sell-services' );
					} else {
						$cancel_result = $order_service->cancel( $order_id, $user_id, $reason, sanitize_textarea_field( $request->get_param( 'note' ) ?? '' ) );
						$result        = $cancel_result['success'] ?? false;
						if ( ! $result ) {
							$error = $cancel_result['message'] ?? __( 'Failed to cancel order.', 'wp-sell-services' );
						}
					}
				} elseif ( $is_customer ) {
					$immediate_statuses = array( 'pending_payment', 'pending_requirements', 'pending', 'accepted', 'requirements_submitted' );

					if ( in_array( $order->status, $immediate_statuses, true ) ) {
						// Immediate cancel — work hasn't started.
						if ( empty( $reason ) ) {
							$error = __( 'Reason is required for cancellation.', 'wp-sell-services' );
						} else {
							$cancel_result = $order_service->cancel( $order_id, $user_id, $reason, sanitize_textarea_field( $request->get_param( 'note' ) ?? '' ) );
							$result        = $cancel_result['success'] ?? false;
							if ( ! $result ) {
								$error = $cancel_result['message'] ?? __( 'Failed to cancel order.', 'wp-sell-services' );
							}
						}
					} elseif ( 'in_progress' === $order->status ) {
						// Request cancellation — vendor gets 48h to respond.
						if ( empty( $reason ) ) {
							$error = __( 'Reason is required for cancellation.', 'wp-sell-services' );
						} else {
							$note          = sanitize_textarea_field( $request->get_param( 'note' ) ?? '' );
							$cancel_result = $order_service->request_cancellation( $order_id, $user_id, $reason, $note );

							if ( $cancel_result['success'] ) {
								$result = true;
							} else {
								$error = $cancel_result['message'];
							}
						}
					} else {
						$error = __( 'You cannot cancel this order in its current status.', 'wp-sell-services' );
					}
				} elseif ( $is_vendor && 'pending' === $order->status ) {
					if ( empty( $reason ) ) {
						$error = __( 'Reason is required for cancellation.', 'wp-sell-services' );
					} else {
						$cancel_result = $order_service->cancel( $order_id, $user_id, $reason, sanitize_textarea_field( $request->get_param( 'note' ) ?? '' ) );
						$result        = $cancel_result['success'] ?? false;
						if ( ! $result ) {
							$error = $cancel_result['message'] ?? __( 'Failed to cancel order.', 'wp-sell-services' );
						}
					}
				} elseif ( $is_vendor && in_array( $order->status, OrderService::seller_cancellation_statuses(), true ) ) {
					// The seller asks, the buyer decides.
					if ( empty( $reason ) ) {
						$error = __( 'Reason is required for cancellation.', 'wp-sell-services' );
					} else {
						$cancel_result = $order_service->request_seller_cancellation( $order_id, $user_id, $reason, sanitize_textarea_field( $request->get_param( 'note' ) ?? '' ) );
						$result        = $cancel_result['success'] ?? false;
						if ( ! $result ) {
							$error = $cancel_result['message'] ?? __( 'Failed to request cancellation.', 'wp-sell-services' );
						}
					}
				} else {
					$error = __( 'You cannot cancel this order in its current status.', 'wp-sell-services' );
				}
				break;

			case 'accept-cancellation':
				// The other party answers: the buyer for a seller's request, the vendor for a buyer's.
				$by_vendor = 'cancellation_requested' === $order->status && $order->is_cancellation_requested_by_vendor();
				if ( ! $is_admin && ! ( $by_vendor ? $is_customer : $is_vendor ) ) {
					$error = $by_vendor
						? __( 'Only the buyer can accept the seller\'s cancellation request.', 'wp-sell-services' )
						: __( 'Only the vendor can accept cancellation requests.', 'wp-sell-services' );
				} elseif ( 'cancellation_requested' !== $order->status ) {
					$error = __( 'No cancellation request to accept.', 'wp-sell-services' );
				} else {
					$cancel_result = $order_service->cancel( $order_id, $user_id, $by_vendor ? __( 'Buyer accepted cancellation request.', 'wp-sell-services' ) : __( 'Vendor accepted cancellation request.', 'wp-sell-services' ) );
					$result        = $cancel_result['success'] ?? false;
					if ( ! $result ) {
						$error = $cancel_result['message'] ?? __( 'Failed to cancel order.', 'wp-sell-services' );
					}
				}
				break;

			case 'reject-cancellation':
				$by_vendor = 'cancellation_requested' === $order->status && $order->is_cancellation_requested_by_vendor();
				if ( ! $is_admin && ! ( $by_vendor ? $is_customer : $is_vendor ) ) {
					$error = __( 'Only the other party can respond to a cancellation request.', 'wp-sell-services' );
				} elseif ( 'cancellation_requested' !== $order->status ) {
					$error = __( 'No cancellation request to respond to.', 'wp-sell-services' );
				} elseif ( $by_vendor ) {
					// Buyer declines the seller's request: work resumes, nothing to dispute.
					$decline = $order_service->decline_seller_cancellation( $order_id, $user_id );
					$result  = $decline['success'];
					if ( ! $result ) {
						$error = $decline['message'] ?? __( 'Failed to resume the order.', 'wp-sell-services' );
					}
				} else {
					// Vendor disputes the cancellation — escalate to dispute.
					$disputed = $order_service->dispute_cancellation( $order_id, $user_id, (string) $reason );
					$result   = $disputed['success'];
					if ( ! $result ) {
						$error = $disputed['message'];
					}
				}
				break;

			case 'dispute':
				if ( ! $is_customer && ! $is_vendor ) {
					$error = __( 'Only order participants can open disputes.', 'wp-sell-services' );
				} elseif ( empty( $reason ) ) {
					$error = __( 'Reason is required for disputes.', 'wp-sell-services' );
				} else {
					$opened_by   = $is_vendor ? 'vendor' : 'customer';
					$description = sanitize_textarea_field( $request->get_param( 'description' ) ?? '' );
					if ( empty( $description ) ) {
						$description = $reason;
					}

					// Create dispute using DisputeService.
					$dispute_service = new \WPSellServices\Services\DisputeService();
					$dispute_id      = $dispute_service->open( $order_id, $user_id, $reason, $description );

					if ( $dispute_id ) {
						// DisputeService::open() already sets status to disputed.
						$result = true;
						do_action( 'wpss_order_disputed', $order_id, $opened_by, $reason );
					} else {
						// Order-status and one-per-order guards live in open().
						$error = $dispute_service->last_error() ?: __( 'Failed to open dispute.', 'wp-sell-services' );
					}
				}
				break;

			default:
				$error = __( 'Invalid action.', 'wp-sell-services' );
		}

		if ( $error ) {
			return new WP_Error(
				'rest_action_failed',
				$error,
				array( 'status' => 400 )
			);
		}

		if ( false === $result ) {
			return new WP_Error(
				'rest_action_failed',
				__( 'Action could not be completed. The order status transition may not be allowed.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		// Refresh order data.
		$order = ServiceOrder::find( $order_id );

		return $this->prepare_item_for_response( $order, $request );
	}

	/**
	 * Get order requirements.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_requirements( $request ) {
		$order_id = (int) $request->get_param( 'id' );
		$order    = ServiceOrder::find( $order_id );

		if ( ! $order ) {
			return new WP_Error(
				'rest_order_not_found',
				__( 'Order not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		$requirements = wpss_get_order_requirement_questions( $order );

		// The same read the order page uses, so attachments come back as
		// records and a files-only submission counts as submitted
		// (Basecamp 10380601755).
		$submitted = $order->get_submitted_requirements();

		return new WP_REST_Response(
			array(
				'template'     => $requirements,
				'submitted'    => $submitted['data'],
				'attachments'  => array_map( fn( $record ) => $this->prepare_file_for_response( $record, $order_id ), $submitted['attachments'] ),
				'status'       => null === $submitted['submitted_at'] ? 'pending' : 'submitted',
				'submitted_at' => $this->format_datetime( $submitted['submitted_at'] ),
			)
		);
	}

	/**
	 * Submit order requirements.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function submit_requirements( $request ) {
		$order_id        = (int) $request->get_param( 'id' );
		$requirements    = $request->get_param( 'requirements' );
		$attachments_raw = $request->get_param( 'attachments' );
		$attachments     = is_array( $attachments_raw ) ? $attachments_raw : array();

		// Ensure requirements is an array.
		if ( ! is_array( $requirements ) ) {
			$requirements = array();
		}

		$order = ServiceOrder::find( $order_id );

		if ( ! $order ) {
			return new WP_Error(
				'rest_order_not_found',
				__( 'Order not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		// One validator, one writer: the same service the buyer form posts to.
		// Answers are keyed by requirement id (see GET /requirements template).
		$result = ( new RequirementsService() )->submit( $order_id, $requirements, array(), array_map( 'absint', $attachments ) );

		if ( empty( $result['success'] ) ) {
			return new WP_Error(
				'rest_validation_failed',
				trim( $result['message'] . ' ' . implode( ' ', (array) ( $result['errors'] ?? array() ) ) ),
				array(
					'status' => 400,
					'errors' => $result['errors'] ?? array(),
				)
			);
		}

		return new WP_REST_Response(
			array(
				'success'      => true,
				'message'      => $result['message'],
				'submitted'    => $result['submitted'],
				'submitted_at' => wpss_rest_date( current_time( 'mysql', true ) ),
			)
		);
	}

	/**
	 * Skip requirements step.
	 *
	 * Marks requirements as skipped so the vendor can start working.
	 * The buyer can still submit requirements later.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function skip_requirements( $request ) {
		$order_id = (int) $request->get_param( 'id' );
		$order    = ServiceOrder::find( $order_id );

		if ( ! $order ) {
			return new WP_Error(
				'rest_order_not_found',
				__( 'Order not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		// Skipping happens once, while the order still waits on requirements.
		if ( ServiceOrder::STATUS_PENDING_REQUIREMENTS !== $order->status ) {
			return new WP_Error(
				'wpss_requirements_not_pending',
				__( 'This order is no longer waiting for requirements.', 'wp-sell-services' ),
				array( 'status' => 409 )
			);
		}

		// Mark requirements as skipped (can be submitted later).
		update_post_meta( $order_id, '_wpss_requirements_skipped', true );

		// Advance order to in_progress so the vendor can start working.
		( new OrderService() )->start_work( $order_id );

		// Refresh order data.
		$order = ServiceOrder::find( $order_id );

		return new WP_REST_Response(
			array(
				'success' => true,
				'message' => __( 'Requirements skipped. You can submit them later.', 'wp-sell-services' ),
				'order'   => $this->prepare_item_for_response( $order, $request )->get_data(),
			)
		);
	}

	/**
	 * Remove a requirement file attachment.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove_requirement_file( $request ) {
		$order_id = (int) $request->get_param( 'id' );
		$file_id  = (int) $request->get_param( 'file_id' );
		$user_id  = get_current_user_id();

		if ( ! $file_id ) {
			return new WP_Error(
				'rest_invalid_file_id',
				__( 'Invalid file ID.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		// Verify attachment exists and user owns it.
		$attachment = get_post( $file_id );

		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return new WP_Error(
				'rest_file_not_found',
				__( 'File not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		if ( (int) $attachment->post_author !== $user_id && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'wpss_not_owner',
				__( 'You do not have permission to delete this file.', 'wp-sell-services' ),
				array( 'status' => 403 )
			);
		}

		// A refused delete is reported, not answered as "File removed". The
		// commonest refusal: the file is locked to a buyer request that has a
		// proposal (wpss_guard_locked_request_file()).
		if ( ! wp_delete_attachment( $file_id, true ) ) {
			return new WP_Error(
				'wpss_file_in_use',
				__( 'This file cannot be deleted. It may belong to a request that already has proposals.', 'wp-sell-services' ),
				array( 'status' => 409 )
			);
		}

		return new WP_REST_Response(
			array(
				'deleted'  => true,
				'file_id'  => $file_id,
				'order_id' => $order_id,
				'message'  => __( 'File removed.', 'wp-sell-services' ),
			)
		);
	}

	/**
	 * GET /orders/{id}/sub-orders
	 *
	 * Returns a normalised listing of the milestone / extension / tip
	 * sub-orders attached to a parent order, so the mobile client can
	 * render the parent's receipt the same way the dashboard template
	 * does. Each row carries the platform marker, the wallet commission
	 * breakdown (when settled), and — for milestones — the computed
	 * `is_locked` value so the client doesn't have to re-derive the
	 * lock-step state on its own.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_sub_orders( $request ) {
		global $wpdb;

		$order_id = (int) $request->get_param( 'id' );
		$type     = $request->get_param( 'type' );
		$parent   = ServiceOrder::find( $order_id );

		if ( ! $parent ) {
			return new WP_Error(
				'rest_order_not_found',
				__( 'Order not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		$platforms = array( 'milestone', 'extension' );
		if ( wpss_tipping_enabled() ) {
			$platforms[] = 'tip';
		}
		if ( $type && in_array( $type, $platforms, true ) ) {
			$platforms = array( $type );
		}

		$table        = $wpdb->prefix . 'wpss_orders';
		$placeholders = implode( ',', array_fill( 0, count( $platforms ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				WHERE platform_order_id = %d AND platform IN ({$placeholders})
				ORDER BY created_at ASC, id ASC",
				array_merge( array( $order_id ), $platforms )
			)
		);
		// phpcs:enable

		// Pre-fetch milestone lock state in one pass so we don't re-scan
		// per row. Tip and extension sub-orders never lock.
		$milestone_locks = array();
		if ( in_array( 'milestone', $platforms, true ) && $rows ) {
			$milestone_service = new \WPSellServices\Services\MilestoneService();
			foreach ( $milestone_service->get_for_parent( $order_id ) as $ms ) {
				$milestone_locks[ (int) $ms['id'] ] = (bool) $ms['is_locked'];
			}
		}

		$data = array();
		// One query for the list: the earnings reader asks which orders were credited.
		wpss_get_credited_order_ids( array_map( 'intval', wp_list_pluck( $rows ?: array(), 'id' ) ) );

		foreach ( $rows ?: array() as $row ) {
			// `meta` is a nullable column. The old guard tested `$row->meta ??
			// ''` for is_string but then compared the RAW value to '', so a
			// NULL meta passed both halves and fatalled in json_decode( null ).
			$meta_raw = is_string( $row->meta ?? null ) ? $row->meta : '';
			$decoded  = '' !== $meta_raw ? json_decode( $meta_raw, true ) : null;
			$meta     = is_array( $decoded ) ? $decoded : array();

			// One currency for the whole row, so the minor units are added
			// alongside the floats rather than through wpss_rest_money() -
			// that would repeat the shared 'currency' key three times.
			$row_currency = (string) $row->currency;
			// The one earnings reader (refunds take their share off); null while no split is recorded.
			$money           = wpss_get_order_revenue( $row );
			$vendor_earnings = isset( $row->vendor_earnings ) ? (float) $money->vendor_earnings : null;
			$platform_fee    = isset( $row->platform_fee ) ? (float) $money->commission : null;

			$item = array(
				'id'                    => (int) $row->id,
				'parent_order_id'       => $order_id,
				'type'                  => (string) $row->platform,
				'order_number'          => (string) $row->order_number,
				'status'                => (string) $row->status,
				'payment_status'        => (string) $row->payment_status,
				'amount'                => (float) $row->total,
				'amount_minor'          => wpss_amount_to_minor_units( (float) $row->total, $row_currency ),
				'currency'              => $row_currency,
				'vendor_earnings'       => $vendor_earnings,
				'vendor_earnings_minor' => null !== $vendor_earnings ? wpss_amount_to_minor_units( $vendor_earnings, $row_currency ) : null,
				'platform_fee'          => $platform_fee,
				'platform_fee_minor'    => null !== $platform_fee ? wpss_amount_to_minor_units( $platform_fee, $row_currency ) : null,
				'title'                 => (string) ( $meta['title'] ?? '' ),
				'description'           => (string) ( $meta['description'] ?? ( $row->vendor_notes ?? '' ) ),
				'created_at'            => $this->format_datetime( $row->created_at ?? null ),
				'completed_at'          => $this->format_datetime( $row->completed_at ?? null ),
			);

			if ( 'milestone' === $row->platform ) {
				$item['is_locked']             = $milestone_locks[ (int) $row->id ] ?? false;
				$item['is_contract_milestone'] = ! empty( $meta['is_contract_milestone'] );
				$item['deliverables']          = (string) ( $meta['deliverables'] ?? '' );
				$item['sort_order']            = (int) ( $meta['sort_order'] ?? 0 );
			}

			if ( 'extension' === $row->platform ) {
				$item['extra_days'] = (int) ( $meta['extra_days'] ?? 0 );
				$item['reason']     = (string) ( $meta['reason'] ?? '' );
			}

			if ( 'tip' === $row->platform ) {
				$item['message'] = (string) ( $meta['message'] ?? '' );
			}

			$data[] = $item;
		}

		return new WP_REST_Response(
			array(
				'parent_order_id' => $order_id,
				'sub_orders'      => $data,
				'count'           => count( $data ),
			),
			200
		);
	}

	/**
	 * GET /orders/{id}/receipts — proof of payment on this order.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_receipts( $request ) {
		$order_id = (int) $request->get_param( 'id' );

		if ( ! $this->order_exists( $order_id ) ) {
			return new \WP_Error( 'wpss_order_not_found', __( 'Order not found.', 'wp-sell-services' ), array( 'status' => 404 ) );
		}

		$receipts = ( new \WPSellServices\Services\PaymentReceiptService() )->get_for_order( $order_id );

		$data = array_map(
			static function ( $receipt ) {
				return array(
					'id'          => (int) $receipt->id,
					'order_id'    => (int) $receipt->order_id,
					'status'      => (string) $receipt->status,
					'note'        => (string) ( $receipt->note ?? '' ),
					'admin_note'  => (string) ( $receipt->admin_note ?? '' ),
					// The permission-checked endpoint, never the uploads path:
					// a receipt is the buyer's bank detail, not public media
					// (Basecamp 10267994010).
					'file_url'    => wpss_get_receipt_file( $receipt )['url'],
					'uploaded_by' => (int) $receipt->uploaded_by,
					'created_at'  => wpss_rest_date( $receipt->created_at ),
					'verified_at' => wpss_rest_date( $receipt->verified_at ),
				);
			},
			$receipts
		);

		return new \WP_REST_Response( $data, 200 );
	}

	/**
	 * POST /orders/{id}/receipts — submit proof of an offline payment.
	 *
	 * Multipart, same as the conversation attachment endpoint: the file arrives
	 * in $_FILES['attachments'] and is validated by
	 * wpss_handle_message_attachments() rather than trusting the client.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_receipt( $request ) {
		$order_id = (int) $request->get_param( 'id' );
		$note     = (string) ( $request->get_param( 'note' ) ?? '' );

		$files       = $request->get_file_params();
		$attachments = isset( $files['attachments'] ) ? (array) $files['attachments'] : array();

		$result = ( new \WPSellServices\Services\PaymentReceiptService() )
			->submit( $order_id, get_current_user_id(), $attachments, $note );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( array( 'id' => $result ), 201 );
	}

	/**
	 * GET /orders/{id}/timeline
	 *
	 * The ordered list of what actually happened on an order, so a client can
	 * render an Activity tab from the record instead of reconstructing one
	 * from notifications.
	 *
	 * @since 1.4.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_timeline( WP_REST_Request $request ): WP_REST_Response {
		$order_id = (int) $request->get_param( 'id' );
		$events   = ( new \WPSellServices\Services\OrderTimelineService() )->get_timeline( $order_id );

		$pagination = $this->get_pagination_args( $request );
		$total      = count( $events );

		$response = new WP_REST_Response( array_slice( $events, $pagination['offset'], $pagination['per_page'] ) );

		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / $pagination['per_page'] ) ); // not-money: a page count

		return $response;
	}

	/**
	 * POST /orders/{id}/pay
	 *
	 * Buyer-side endpoint that yields a checkout URL for a pending-payment
	 * order. Enforces the milestone lock-step guard so a crafted REST
	 * call can't let a buyer skip ahead to a later phase — mirrors the
	 * server-side guard inside
	 * {@see StandaloneCheckoutProvider::render_pay_order_checkout()}.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function trigger_pay_order( $request ) {
		$order_id = (int) $request->get_param( 'id' );
		$order    = wpss_get_order( $order_id );

		if ( ! $order ) {
			return new WP_Error(
				'wpss_order_not_found',
				__( 'Order not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		// A locked phase keeps its own documented code (mobile shows the "previous phase first" hint).
		if ( wpss_is_order_phase_locked( $order ) ) {
			return new WP_Error(
				'wpss_milestone_locked',
				__( 'This phase is locked. Pay the previous phase first — once it is approved or cancelled, this one will unlock.', 'wp-sell-services' ),
				array( 'status' => 409 )
			);
		}

		$refusal = wpss_get_order_payment_refusal( $order );
		if ( '' !== $refusal ) {
			return new WP_Error( 'wpss_order_not_payable', $refusal, array( 'status' => 409 ) );
		}

		$checkout_url = wpss_ensure_pay_order( $order_id );

		return new WP_REST_Response(
			array(
				'success'      => true,
				'order_id'     => $order_id,
				'checkout_url' => $checkout_url,
				'platform'     => (string) ( $order->platform ?? '' ),
			),
			200
		);
	}

	/**
	 * Order again: add a finished order's package and add-ons to the buyer's cart.
	 *
	 * Everything is decided by wpss_get_reorder_plan() (shared with the order page's
	 * button); the cart write goes through ServiceCart, so it lands in the active
	 * rail's cart. Warnings (a changed price, an add-on that no longer exists) are
	 * returned so a client can say them before the buyer pays.
	 *
	 * @since 1.9.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reorder( WP_REST_Request $request ) {
		$order = ServiceOrder::find( (int) $request->get_param( 'id' ) );

		if ( ! $order ) {
			return new WP_Error( 'wpss_order_not_found', __( 'Order not found.', 'wp-sell-services' ), array( 'status' => 404 ) );
		}

		$plan = wpss_get_reorder_plan( $order, get_current_user_id() );

		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$added = \WPSellServices\Checkout\ServiceCart::add( get_current_user_id(), $plan['service_id'], $plan['line'], $plan['quantity'] );

		if ( is_wp_error( $added ) ) {
			return $added;
		}

		return new WP_REST_Response(
			array(
				'success'        => true,
				'checkout_url'   => $added['checkout_url'],
				'cart_count'     => $added['cart_count'],
				'service_id'     => $plan['service_id'],
				'package_id'     => (int) ( $plan['line']['package']['id'] ?? $plan['package_id'] ),
				'quantity'       => $plan['quantity'],
				'previous_total' => $plan['previous_total'],
				'current_total'  => $plan['current_total'],
				'price_changed'  => $plan['price_changed'],
				'warnings'       => $plan['warnings'],
			),
			201
		);
	}

	/**
	 * Check if user can access the specific order.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function check_item_permissions( WP_REST_Request $request ) {
		$permission = $this->check_permissions( $request );

		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$order_id = (int) $request->get_param( 'id' );

		// An order that does not exist is 404, not 403.
		//
		// user_owns_resource() answers false for a missing row exactly as it does
		// for someone else's, so a request for a non-existent order came back
		// "You do not have permission to access this order" with status 403. A
		// client cannot tell "this order is gone, drop it from the cache" from
		// "this belongs to another account", which is what the app's error
		// branching needs.
		//
		// This matches the convention the rest of the plugin already follows:
		// /disputes/{id} and /proposals/{id} are private too and both answer 404
		// for a missing record. Orders was the outlier, so no enumeration
		// guarantee is being given up here - it was never being kept.
		if ( ! $this->order_exists( $order_id ) ) {
			return new WP_Error(
				'wpss_order_not_found',
				__( 'Order not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		if ( ! $this->user_owns_resource( $order_id, 'order' ) ) {
			return new WP_Error(
				'wpss_not_owner',
				__( 'You do not have permission to access this order.', 'wp-sell-services' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * May the caller read this order's files?
	 *
	 * The ONE rule for customer files - wpss_can_read_file(), which the
	 * admin-post link also runs - so a change there applies to app clients too.
	 *
	 * @since 1.7.1
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function check_file_permissions( WP_REST_Request $request ) {
		$permission = $this->check_permissions( $request );

		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		if ( ! wpss_can_read_file( (string) $request->get_param( 'scope' ), (int) $request->get_param( 'id' ) ) ) {
			return new WP_Error(
				'wpss_not_owner',
				__( 'You do not have permission to access this order.', 'wp-sell-services' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Whether an order row exists.
	 *
	 * Deliberately a bare existence probe, not a full fetch: it runs inside a
	 * permission callback, before we know the caller may see anything.
	 *
	 * @since 1.5.1
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	private function order_exists( int $order_id ): bool {
		if ( $order_id <= 0 ) {
			return false;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'wpss_orders';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d", $order_id ) );
	}

	/**
	 * Mark an order as paid. Repeating the call on a paid order changes nothing.
	 *
	 * @since 1.9.2
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function mark_order_paid( WP_REST_Request $request ) {
		$order_id = (int) $request->get_param( 'id' );
		$order    = wpss_get_order( $order_id );

		// mark_as_paid() treats a second call as success, so an integration that retries is safe. Answer it
		// here too: the settle check below would call a paid order "not awaiting payment".
		if ( $order && 'paid' === ( $order->payment_status ?? '' ) ) {
			return rest_ensure_response(
				array(
					'order_id'       => $order_id,
					'status'         => (string) $order->status,
					'payment_status' => 'paid',
					'already_paid'   => true,
				)
			);
		}

		$result = ( new \WPSellServices\Services\ManualPaymentService() )->settle(
			$order_id,
			(string) $request->get_param( 'transaction_id' ),
			(string) $request->get_param( 'payment_method' )
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'order_id'       => $order_id,
				'status'         => $result['status'],
				'payment_status' => 'paid',
				'already_paid'   => false,
			)
		);
	}

	/**
	 * Check if user is the vendor for this order.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function check_vendor_permissions( WP_REST_Request $request ) {
		$permission = $this->check_item_permissions( $request );

		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$order_id = (int) $request->get_param( 'id' );
		$order    = ServiceOrder::find( $order_id );

		if ( ! $order || (int) $order->vendor_id !== get_current_user_id() ) {
			return new WP_Error(
				'wpss_not_vendor',
				__( 'Only the vendor can perform this action.', 'wp-sell-services' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Check if user is the customer for this order.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function check_customer_permissions( WP_REST_Request $request ) {
		$permission = $this->check_item_permissions( $request );

		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$order_id = (int) $request->get_param( 'id' );
		$order    = ServiceOrder::find( $order_id );

		if ( ! $order || (int) $order->customer_id !== get_current_user_id() ) {
			return new WP_Error(
				'wpss_not_owner',
				__( 'Only the buyer can perform this action.', 'wp-sell-services' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Check action-specific permissions.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function check_action_permissions( WP_REST_Request $request ) {
		return $this->check_item_permissions( $request );
	}

	/**
	 * Prepare order for response.
	 *
	 * @param ServiceOrder    $order   Order object.
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	/**
	 * What kind of order this is.
	 *
	 * `service` for a normal purchase, otherwise the sub-order type (tip,
	 * milestone, extension). Sourced from the same platform column the rest of
	 * the plugin keys off, so it cannot drift from how orders are filtered and
	 * counted elsewhere.
	 *
	 * @since 1.4.0
	 *
	 * @param object $order Order row.
	 * @return string
	 */
	private function get_order_type( $order ): string {
		$platform = (string) ( $order->platform ?? '' );

		return in_array( $platform, wpss_get_sub_order_platforms(), true ) ? $platform : 'service';
	}

	/**
	 * The order a sub-order hangs off, if any.
	 *
	 * Sub-orders store the parent id in platform_order_id, with a copy in the
	 * meta JSON; a normal order has no parent.
	 *
	 * @since 1.4.0
	 *
	 * @param object $order Order row.
	 * @return int|null
	 */
	private function get_parent_order_id( $order ): ?int {
		if ( 'service' === $this->get_order_type( $order ) ) {
			return null;
		}

		$parent = (int) ( $order->platform_order_id ?? 0 );

		if ( $parent <= 0 ) {
			$meta   = $order->meta ?? array();
			$meta   = is_string( $meta ) ? json_decode( $meta, true ) : $meta;
			$parent = (int) ( is_array( $meta ) ? ( $meta['parent_order_id'] ?? 0 ) : 0 );
		}

		return $parent > 0 ? $parent : null;
	}

	/**
	 * Where the buyer pays this order, when it can still be paid.
	 *
	 * Resolved through the shared seam, so it is correct on whichever rail the
	 * site runs — the standalone checkout, or a real WooCommerce order-pay URL.
	 *
	 * @since 1.4.0
	 *
	 * @param object $order Order row.
	 * @return string|null
	 */
	private function get_checkout_url_for( $order ): ?string {
		// Cancelled, refunded, a locked phase or an extension on hold: the pay
		// page refuses it, so no link is offered. Only pending_payment rows get
		// past the status check, so the lock/hold lookups run for those alone.
		if ( 'paid' === (string) ( $order->payment_status ?? '' ) || '' !== wpss_get_order_payment_refusal( $order ) ) {
			return null;
		}

		// Pass the row we already hold: a read, once per listed order.
		return wpss_get_pay_order_url( (int) $order->id, $order );
	}

	/**
	 * The tax an order was priced with, for the response.
	 *
	 * @since 1.9.1
	 *
	 * @since 2.1.0 Adds the rows the order page shows (one per tax, or why none), the place, the buyer's tax
	 *              number, the refunded tax, and for admins the VIES result.
	 *
	 * @param object $order Order.
	 * @return array<string, mixed>
	 */
	private function get_tax_payload( object $order ): array {
		$tax      = wpss_get_order_tax( $order );
		$currency = (string) $order->currency;
		$payload  = array(
			'amount'       => $tax['amount'],
			'amount_minor' => wpss_amount_to_minor_units( $tax['amount'], $currency ),
			'rate'         => $tax['rate'],
			'label'        => $tax['label'],
			'included'     => $tax['included'],
			// What the order page, emails and receipt show, in the same words (wpss_order_tax_rows()).
			'lines'        => array_map(
				static fn( array $row ): array => $row + array( 'amount_minor' => wpss_amount_to_minor_units( $row['amount'], $currency ) ),
				wpss_order_tax_rows( $order )
			),
			'country'      => $tax['country'],
			'state'        => $tax['state'],
			'exemption'    => $tax['exemption'],
			'tax_number'   => $tax['tax_number'],
			'refunded'     => $tax['refunded'],
		);
		// The VIES answer is the owner's evidence for a reverse charge.
		if ( current_user_can( 'manage_options' ) ) {
			$payload['vat_status']     = $tax['vat_status'];
			$payload['vat_checked_at'] = $tax['vat_checked_at'];
		}

		return $payload;
	}

	/**
	 * Shape one order row for the API.
	 *
	 * @param object          $order   Order row.
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function prepare_item_for_response( $order, $request ): WP_REST_Response {
		$data = array(
			'id'                  => (int) $order->id,
			'order_number'        => $order->order_number,
			'service_id'          => (int) $order->service_id,
			'service_title'       => wpss_get_order_title( $order ),
			'package_id'          => (int) $order->package_id,
			// Flat keys KEPT. The app reads them today, so removing them would
			// break it; they are the compatibility surface and should be retired
			// on a stated version, not silently.
			'vendor_id'           => (int) $order->vendor_id,
			'vendor_name'         => wpss_get_member_display_name( (int) $order->vendor_id ),
			'vendor_avatar'       => get_avatar_url( (int) $order->vendor_id, array( 'size' => 48 ) ),
			'customer_id'         => (int) $order->customer_id,
			'customer_name'       => wpss_get_member_display_name( (int) $order->customer_id ),
			'customer_avatar'     => get_avatar_url( (int) $order->customer_id, array( 'size' => 48 ) ),
			// The same two people in the shared actor shape. Order detail was the
			// only place that embedded NO user object at all -- a client had to
			// reassemble a person from three sibling keys here, read a nested
			// object on a service, and a third shape on /vendors.
			'vendor'              => wpss_rest_user( (int) $order->vendor_id ),
			'customer'            => wpss_rest_user( (int) $order->customer_id ),
			'status'              => $order->status,
			'status_label'        => $this->get_status_label( $order->status ),
			// A tip, milestone or extension was indistinguishable from a service
			// purchase in this payload: same shape, no type, no link to the
			// order it belongs to, and no way to pay it. A client could render
			// the row but not explain or action it.
			'type'                => $this->get_order_type( $order ),
			'parent_id'           => $this->get_parent_order_id( $order ),
			// digital or service, frozen when the order was paid; a digital order carries its file for whoever may download it.
			'kind'                => wpss_get_order_kind( $order ),
			'download'            => 'digital' === wpss_get_order_kind( $order ) && wpss_can_read_file( 'service', (int) $order->service_id )
				? wpss_product_file_for_client( (int) $order->service_id )
				: null,
			'checkout_url'        => $this->get_checkout_url_for( $order ),
			'total'               => (float) $order->total,
			// Exact integer minor units. `total` stays a float for existing
			// clients, but it cannot represent most amounts precisely — 150.20
			// serialises as 150.19999999999999 — so anything doing arithmetic
			// should read this instead. Scaled by the ORDER's currency: the
			// old `* 100` fallback was wrong for JPY (x1) and KWD (x1000).
			'total_minor'         => wpss_amount_to_minor_units( (float) $order->total, (string) $order->currency ),
			'currency'            => $order->currency,
			'formatted_total'     => wpss_format_currency( wpss_get_order_worth( $order ), $order->currency ),
			// The tax inside `total`, from the same reader as the pay page and the
			// emails. amount is 0 when the order carries none.
			'tax'                 => $this->get_tax_payload( $order ),
			// The invoice: its number (or the order number for an order paid before 2.1.0) and print page.
			// Empty for an unpaid order and for one a shop (WooCommerce, EDD, FluentCart) took the money for.
			'invoice'             => array(
				'number' => \WPSellServices\Services\InvoiceService::has_invoice( $order ) ? \WPSellServices\Services\InvoiceService::label( $order ) : '',
				'url'    => \WPSellServices\Services\InvoiceService::url( $order ),
			),
			// Revisions. Both numbers were already ON the order row and simply
			// never exposed, so a client could not tell a buyer how many
			// revisions were left before requesting one -- nor a vendor before
			// accepting. `remaining` is computed rather than stored so it cannot
			// drift from the two values it derives from.
			'revisions_included'  => (int) ( $order->revisions_included ?? 0 ),
			'revisions_used'      => (int) ( $order->revisions_used ?? 0 ),
			'revisions_remaining' => 'digital' === wpss_get_order_kind( $order ) ? 0 : max( 0, (int) ( $order->revisions_included ?? 0 ) - (int) ( $order->revisions_used ?? 0 ) ),
			'revision_reason'     => $order->get_revision_reason(),
			// The package the buyer actually bought, frozen onto the order in
			// 1.6.0. Read from the snapshot, NOT from the service -- the service
			// may have been edited or re-priced since, and what the buyer paid
			// for is the authoritative answer.
			'package'             => $this->get_package_snapshot( $order ),
			'requirements'        => wpss_get_order_requirements( (int) $order->id ),
			'cancellation_request' => $this->get_cancellation_payload( $order ),
			'due_date'            => $this->format_datetime( wpss_get_order_due_date( $order ) ),
			'started_at'          => $this->format_datetime( $order->started_at ),
			'completed_at'        => $this->format_datetime( $order->completed_at ),
			'auto_complete_at'    => $this->format_datetime( wpss_get_auto_complete_at( $order ) ),
			'created_at'          => $this->format_datetime( $order->created_at ),
			'updated_at'          => $this->format_datetime( $order->updated_at ),
			'available_actions'   => $this->get_available_actions( $order ),
		);

		/**
		 * Filters the order data returned in REST API responses.
		 *
		 * @since 1.4.0
		 *
		 * @param array           $data    Prepared order response data.
		 * @param ServiceOrder    $order   Order object.
		 * @param WP_REST_Request $request REST request object.
		 */
		$data = apply_filters( 'wpss_rest_order_data', $data, $order, $request );

		return new WP_REST_Response( $data );
	}

	/**
	 * Why a cancellation was asked for, by whom and when, as the order page shows it.
	 *
	 * @since 2.1.1
	 *
	 * @param ServiceOrder $order Order.
	 * @return array<string, mixed>|null Null when nobody asked.
	 */
	private function get_cancellation_payload( ServiceOrder $order ): ?array {
		$request = $order->get_cancellation_request();

		return null === $request ? null : array(
			'reason'       => (string) ( $request['reason'] ?? '' ),
			'reason_label' => wpss_get_cancellation_reason_label( (string) ( $request['reason'] ?? '' ) ),
			'details'      => (string) ( $request['note'] ?? '' ),
			'requested_by' => (int) ( $request['requested_by'] ?? 0 ),
			'requested_at' => $this->format_datetime( $request['requested_at'] ?? null ),
		);
	}

	/**
	 * Get the display label for an order status.
	 *
	 * Delegates to the canonical map. This method used to carry its own
	 * hardcoded copy of 11 statuses and fall through to `ucfirst( $status )`
	 * for the rest — but there are 18, so the seven it did not list came back
	 * as "Pending_payment", underscore and all, untranslated. Those seven
	 * included pending_payment, pending_requirements and pending_approval: the
	 * three states most buyers see most often.
	 *
	 * The copy also could not be filtered, so a site that customised
	 * `wpss_order_statuses` saw the change on the web and not in the API, and
	 * every client had to keep its own label map to compensate — which is how
	 * the mobile app ended up rendering English on localised sites.
	 *
	 * @since 1.5.1 Delegated to wpss_get_order_status_label().
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	private function get_status_label( string $status ): string {
		return wpss_get_order_status_label( $status );
	}

	/**
	 * The package the buyer actually purchased.
	 *
	 * Read from the snapshot frozen onto the order in 1.6.0, never from the
	 * service. A vendor may have renamed, re-priced or removed that tier since,
	 * and the order must keep reporting what was bought and paid for -- that is
	 * the whole reason the snapshot exists.
	 *
	 * Returns null rather than a guess for orders placed before the snapshot
	 * existed and not covered by the backfill. A client can then say "package
	 * details unavailable" instead of showing today's price as though it were
	 * the one the buyer agreed to.
	 *
	 * @since 1.6.0
	 *
	 * @param object $order Order row.
	 * @return array<string, mixed>|null
	 */
	private function get_package_snapshot( object $order ): ?array {
		$meta = $order->meta ?? null;

		if ( is_string( $meta ) ) {
			$meta = json_decode( $meta, true );
		}

		$snapshot = is_array( $meta ) ? ( $meta['package_snapshot'] ?? null ) : null;

		if ( ! is_array( $snapshot ) || empty( $snapshot ) ) {
			return null;
		}

		return array(
			'id'            => (int) ( $order->package_id ?? 0 ),
			'name'          => (string) ( $snapshot['name'] ?? '' ),
			'description'   => (string) ( $snapshot['description'] ?? '' ),
			'price'         => (float) ( $snapshot['price'] ?? 0 ),
			'delivery_days' => (int) ( $snapshot['delivery_days'] ?? 0 ),
			'revisions'     => (int) ( $snapshot['revisions'] ?? 0 ),
			'features'      => array_values( (array) ( $snapshot['features'] ?? array() ) ),
		) + wpss_sanitize_package_express( $snapshot );
	}

	/**
	 * Get available actions for order.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return array
	 */
	private function get_available_actions( ServiceOrder $order ): array {
		$user_id     = get_current_user_id();
		$is_vendor   = (int) $order->vendor_id === $user_id;
		$is_customer = (int) $order->customer_id === $user_id;
		$is_admin    = current_user_can( 'manage_options' );

		$actions = array();

		switch ( $order->status ) {
			// Kept only so an order somehow left in this legacy status still
			// offers a way out. 'accept'/'reject' are not listed: the routes are
			// gone, and advertising an action the client cannot call is how the
			// app team ended up building screens around two dead verbs.
			case 'pending':
				if ( $is_customer || $is_admin ) {
					$actions[] = 'cancel';
				}
				break;

			case 'pending_payment':
			case 'pending_requirements':
				if ( $is_customer || $is_admin ) {
					$actions[] = 'cancel';
				}
				break;

			case 'accepted':
			case 'requirements_submitted':
				if ( $is_vendor || $is_admin ) {
					$actions[] = 'start';
				}
				if ( $is_customer || $is_admin ) {
					$actions[] = 'cancel';
				}
				break;

			case 'in_progress':
			case 'late':
				if ( $is_vendor || $is_admin ) {
					$actions[] = 'deliver';
				}
				if ( $is_admin && 'in_progress' === $order->status ) {
					$actions[] = 'hold';
				}
				if ( $is_customer && 'in_progress' === $order->status && $this->can_buyer_cancel_in_progress( $order ) ) {
					$actions[] = 'cancel';
				}
				if ( $is_vendor && in_array( $order->status, OrderService::seller_cancellation_statuses(), true ) ) {
					$actions[] = 'cancel';
				}
				if ( $is_customer || $is_vendor ) {
					$actions[] = 'dispute';
				}
				break;

			case 'cancellation_requested':
				// The other party answers the request.
				if ( $is_admin || ( $order->is_cancellation_requested_by_vendor() ? $is_customer : $is_vendor ) ) {
					$actions[] = 'accept-cancellation';
					$actions[] = 'reject-cancellation';
				}
				if ( $is_admin ) {
					$actions[] = 'cancel';
				}
				break;

			case 'revision_requested':
				if ( $is_vendor || $is_admin ) {
					$actions[] = 'deliver';
				}
				if ( $is_vendor ) {
					$actions[] = 'cancel';
				}
				if ( $is_customer || $is_vendor ) {
					$actions[] = 'dispute';
				}
				break;

			case 'pending_approval':
			case 'delivered':
				if ( $is_customer || $is_admin ) {
					$actions[] = 'complete';
					if ( $order->can_request_revision() ) {
						$actions[] = 'revision';
					}
				}
				if ( $is_customer || $is_vendor ) {
					$actions[] = 'dispute';
				}
				if ( $is_admin ) {
					$actions[] = 'cancel';
				}
				break;

			case 'on_hold':
				if ( $is_admin ) {
					$actions[] = 'resume';
				}
				if ( $is_admin ) {
					$actions[] = 'cancel';
				}
				break;
		}

		// A phased project is delivered, approved and revised on its phases.
		if ( array_intersect( $actions, array( 'deliver', 'complete', 'revision' ) ) && ( new \WPSellServices\Services\MilestoneService() )->is_contract( $order ) ) {
			$actions = array_values( array_diff( $actions, array( 'deliver', 'complete', 'revision' ) ) );
		}

		return $actions;
	}

	/**
	 * Check if buyer can cancel an in-progress order.
	 *
	 * Buyer can cancel within 24h of work starting and before any delivery.
	 *
	 * @param ServiceOrder $order Order object.
	 * @return bool
	 */
	private function can_buyer_cancel_in_progress( ServiceOrder $order ): bool {
		if ( ! $order->started_at ) {
			return false;
		}

		// Check 24h window.
		$now         = new \DateTimeImmutable();
		$hours_since = ( $now->getTimestamp() - $order->started_at->getTimestamp() ) / 3600;

		if ( $hours_since > wpss_cancel_window_hours() ) {
			return false;
		}

		// Check no delivery exists.
		$delivery_service = new DeliveryService();
		$deliveries       = $delivery_service->get_order_deliveries( $order->id );

		return empty( $deliveries );
	}

	/**
	 * Get collection parameters.
	 *
	 * @return array
	 */
	public function get_collection_params(): array {
		return array(
			'page'           => array(
				'description' => __( 'Current page of the collection.', 'wp-sell-services' ),
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			),
			'per_page'       => array(
				'description' => __( 'Maximum number of items per page.', 'wp-sell-services' ),
				'type'        => 'integer',
				'default'     => 10,
				'minimum'     => 1,
				'maximum'     => 100,
			),
			'role'           => array(
				'description' => __( 'Filter by user role (vendor or customer). An administrator can ask for all orders.', 'wp-sell-services' ),
				'type'        => 'string',
				'enum'        => array( 'vendor', 'customer', 'all' ),
			),
			'status'         => array(
				'description' => __( 'Filter by order status.', 'wp-sell-services' ),
				'type'        => 'string',
			),
			'service_id'     => array(
				'description' => __( 'Filter by service ID.', 'wp-sell-services' ),
				'type'        => 'integer',
			),

			/*
			 * get_items() has read this since account deletion shipped, but the
			 * declaration was sitting in the args of GET /orders/{id}/messages,
			 * where get_messages() never looks at it.
			 *
			 * Nothing was broken - WordPress hands undeclared query params to
			 * get_param() anyway and the handler sanitises them itself - but the
			 * public schema at GET /wp-json/wpss/v1 listed the filter on the
			 * route that ignores it and not on the route that honours it. An app
			 * developer reading the index would find it in exactly the wrong
			 * place. Declaring it here also gets it type-checked as an array of
			 * strings instead of arriving unvalidated.
			 */
			'status__not_in' => array(
				'description' => __( 'Exclude orders in these statuses. Repeatable.', 'wp-sell-services' ),
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Get item schema.
	 *
	 * @return array
	 */
	public function get_item_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'order',
			'type'       => 'object',
			'properties' => array_merge(
				$this->get_common_schema_properties(),
				array(
					'order_number' => array(
						'description' => __( 'Order number', 'wp-sell-services' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
					'service_id'   => array(
						'description' => __( 'Service ID.', 'wp-sell-services' ),
						'type'        => 'integer',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
					'vendor_id'    => array(
						'description' => __( 'Vendor user ID.', 'wp-sell-services' ),
						'type'        => 'integer',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
					'customer_id'  => array(
						'description' => __( 'Buyer user ID.', 'wp-sell-services' ),
						'type'        => 'integer',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
					'status'       => array(
						'description' => __( 'Order status', 'wp-sell-services' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit' ),
					),
					'total'        => array(
						'description' => __( 'Order total', 'wp-sell-services' ),
						'type'        => 'number',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
					'tax'          => array(
						'description' => __( 'Tax included in the total: amount, amount_minor, rate, label, whether the price already included it, the rows the order shows (one per tax, or why none was charged), the place, the buyer\'s tax number and the refunded tax.', 'wp-sell-services' ),
						'type'        => 'object',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
					'invoice'      => array(
						'description' => __( 'The invoice: number and print page url. Empty for an unpaid order and one a shop took the money for.', 'wp-sell-services' ),
						'type'        => 'object',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
					'currency'     => array(
						'description' => __( 'Order currency.', 'wp-sell-services' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
					'vendor_notes' => array(
						'description' => __( 'Note written with a sub-order (tip message, extension reason, milestone description).', 'wp-sell-services' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
					'due_date'     => array(
						'description' => __( 'Due date', 'wp-sell-services' ),
						'type'        => 'string',
						'format'      => 'date-time',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
				)
			),
		);
	}
}
