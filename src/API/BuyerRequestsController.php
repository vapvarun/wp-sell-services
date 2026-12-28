<?php
/**
 * Buyer Requests REST Controller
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
use WPSellServices\Services\BuyerRequestService;
use WPSellServices\Services\ProposalService;

/**
 * REST API controller for buyer requests.
 *
 * @since 1.0.0
 */
class BuyerRequestsController extends RestController {

	/**
	 * Resource name.
	 *
	 * @var string
	 */
	protected $rest_base = 'buyer-requests';

	/**
	 * Buyer request service.
	 *
	 * @var BuyerRequestService
	 */
	private BuyerRequestService $request_service;

	/**
	 * Proposal service.
	 *
	 * @var ProposalService
	 */
	private ProposalService $proposal_service;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->request_service  = new BuyerRequestService();
		$this->proposal_service = new ProposalService();
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// Get all buyer requests (public for vendors).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'permission_callback' => '__return_true',
					'args'                => array_merge(
						$this->get_collection_params(),
						[
							'category'   => [
								'type'              => 'integer',
								'sanitize_callback' => 'absint',
							],
							'budget_min' => [
								'type'              => 'number',
								'sanitize_callback' => function ( $value ) {
									return (float) $value; },
							],
							'budget_max' => [
								'type'              => 'number',
								'sanitize_callback' => function ( $value ) {
									return (float) $value; },
							],
							'search'     => [
								'type'              => 'string',
								'sanitize_callback' => 'sanitize_text_field',
							],
						]
					),
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_item' ],
					'permission_callback' => [ $this, 'check_permissions' ],
					'args'                => [
						'title'           => [
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						],
						'description'     => [
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'wp_kses_post',
						],
						'category'        => [
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
						'budget_min'      => [
							'type'              => 'number',
							'sanitize_callback' => function ( $value ) {
								return (float) $value; },
						],
						'budget_max'      => [
							'type'              => 'number',
							'sanitize_callback' => function ( $value ) {
								return (float) $value; },
						],
						'deadline'        => [
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						],
						'attachments'     => [
							'type'    => 'array',
							'items'   => [ 'type' => 'integer' ],
							'default' => [],
						],
						'skills_required' => [
							'type'              => 'array',
							'items'             => [ 'type' => 'string' ],
							'default'           => [],
							'sanitize_callback' => function ( $value ) {
								return is_array( $value ) ? array_map( 'sanitize_text_field', $value ) : [];
							},
						],
					],
				],
			]
		);

		// Get user's own requests.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/mine',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_my_requests' ],
					'permission_callback' => [ $this, 'check_permissions' ],
					'args'                => $this->get_collection_params(),
				],
			]
		);

		// Get single request.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_item' ],
					'permission_callback' => '__return_true',
					'args'                => [
						'id' => [
							'validate_callback' => [ $this, 'validate_id' ],
						],
					],
				],
				[
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => [ $this, 'update_item' ],
					'permission_callback' => [ $this, 'check_owner_permission' ],
					'args'                => [
						'id'          => [
							'validate_callback' => [ $this, 'validate_id' ],
						],
						'title'       => [
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						],
						'description' => [
							'type'              => 'string',
							'sanitize_callback' => 'wp_kses_post',
						],
						'budget_min'  => [
							'type'              => 'number',
							'sanitize_callback' => function ( $value ) {
								return (float) $value; },
						],
						'budget_max'  => [
							'type'              => 'number',
							'sanitize_callback' => function ( $value ) {
								return (float) $value; },
						],
						'deadline'    => [
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						],
						'attachments' => [
							'description' => __( 'Media IDs from POST /media with context "request". Replaces the list; a file left out is deleted. Omit to leave attachments unchanged.', 'wp-sell-services' ),
							'type'        => 'array',
							'items'       => [ 'type' => 'integer' ],
						],
						'status'      => [
							'type' => 'string',
							'enum' => \WPSellServices\Services\BuyerRequestService::get_buyer_settable_statuses(),
						],
					],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'delete_item' ],
					'permission_callback' => [ $this, 'check_owner_permission' ],
					'args'                => [
						'id' => [
							'validate_callback' => [ $this, 'validate_id' ],
						],
					],
				],
			]
		);

		// Get proposals for a request (owner only).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/proposals',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_proposals' ],
					'permission_callback' => [ $this, 'check_owner_permission' ],
					'args'                => [
						'id'       => [
							'validate_callback' => [ $this, 'validate_id' ],
						],
						'page'     => $this->get_collection_params()['page'],
						// 50 is what the route returned before it paged, so an unpaged client sees no change.
						'per_page' => array_merge( $this->get_collection_params()['per_page'], [ 'default' => 50 ] ),
					],
				],
			]
		);

		// Submit proposal (vendor).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/proposals',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'submit_proposal' ],
					'permission_callback' => [ $this, 'check_vendor_permission' ],
					'args'                => [
						'id'            => [
							'validate_callback' => [ $this, 'validate_id' ],
						],
						'cover_letter'  => [
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'wp_kses_post',
						],
						'price'         => [
							'required'          => true,
							'type'              => 'number',
							'sanitize_callback' => function ( $value ) {
								return (float) $value; },
						],
						'delivery_days' => [
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
						'service_id'    => [
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
						'contract_type' => [
							'description' => __( 'Left out, a proposal with milestones is a milestone contract and any other is fixed.', 'wp-sell-services' ),
							'type'        => 'string',
							'enum'        => [ ProposalService::CONTRACT_TYPE_FIXED, ProposalService::CONTRACT_TYPE_MILESTONE ],
						],
						'milestones'    => [
							'type' => 'array',
						],
						'attachments'   => [
							'type' => 'array',
						],
					],
				],
			]
		);

		// Accept proposal.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/proposals/(?P<proposal_id>[\d]+)/accept',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'accept_proposal' ],
					'permission_callback' => [ $this, 'check_owner_permission' ],
					'args'                => [
						'id'             => [
							'validate_callback' => [ $this, 'validate_id' ],
						],
						'proposal_id'    => [
							'validate_callback' => [ $this, 'validate_id' ],
						],
						'expected_price' => [
							'description' => __( 'The proposal price the buyer was shown. If the seller has changed it, nothing is accepted and the answer is 409 with the new price.', 'wp-sell-services' ),
							'type'        => 'number',
						],
						'expected_terms' => [
							'description' => __( 'The terms_version of the proposal the buyer was shown. If the seller has changed the price, days, phases, text or files, nothing is accepted and the answer is 409.', 'wp-sell-services' ),
							'type'        => 'string',
						],
					],
				],
			]
		);

		// Reject proposal.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/proposals/(?P<proposal_id>[\d]+)/reject',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'reject_proposal' ],
					'permission_callback' => [ $this, 'check_owner_permission' ],
					'args'                => [
						'id'          => [
							'validate_callback' => [ $this, 'validate_id' ],
						],
						'proposal_id' => [
							'validate_callback' => [ $this, 'validate_id' ],
						],
						'reason'      => [
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						],
					],
				],
			]
		);
	}

	/**
	 * Check if user is the request owner.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function check_owner_permission( WP_REST_Request $request ) {
		$permission = $this->check_permissions( $request );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$request_id    = (int) $request->get_param( 'id' );
		$buyer_request = get_post( $request_id );

		if ( ! $buyer_request || 'wpss_request' !== $buyer_request->post_type ) {
			return new WP_Error(
				'request_not_found',
				__( 'Buyer request not found.', 'wp-sell-services' ),
				[ 'status' => 404 ]
			);
		}

		if ( (int) $buyer_request->post_author !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'wpss_not_owner',
				__( 'You do not have permission to access this request.', 'wp-sell-services' ),
				[ 'status' => 403 ]
			);
		}

		return true;
	}

	/**
	 * Check if user is a vendor.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function check_vendor_permission( WP_REST_Request $request ) {
		$permission = $this->check_permissions( $request );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		// Same rule as POST /proposals — the two routes reach the same act, so
		// gating only one of them would leave the other as the way around it.
		return wpss_proposal_vendor_block() ?? true;
	}

	/**
	 * Get all buyer requests.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$pagination = $this->get_pagination_args( $request );

		$args = [
			'limit'  => $pagination['per_page'],
			'offset' => $pagination['offset'],
			'status' => 'open',
		];

		if ( $request->get_param( 'category' ) ) {
			$args['category'] = (int) $request->get_param( 'category' );
		}

		if ( $request->get_param( 'budget_min' ) ) {
			$args['budget_min'] = (float) $request->get_param( 'budget_min' );
		}

		if ( $request->get_param( 'budget_max' ) ) {
			$args['budget_max'] = (float) $request->get_param( 'budget_max' );
		}

		if ( $request->get_param( 'search' ) ) {
			$args['search'] = $request->get_param( 'search' );
		}

		$requests = $this->request_service->get_all( $args );
		$total    = $this->request_service->count( $args );

		$data = array_map( [ $this, 'prepare_request_for_response' ], $requests );

		return $this->paginated_response( $data, $total, $pagination['page'], $pagination['per_page'] );
	}

	/**
	 * Get user's own requests.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_my_requests( $request ) {
		$user_id    = get_current_user_id();
		$pagination = $this->get_pagination_args( $request );

		$requests = $this->request_service->get_by_user(
			$user_id,
			[
				'limit'  => $pagination['per_page'],
				'offset' => $pagination['offset'],
			]
		);

		$total = $this->request_service->count_by_user( $user_id );

		$data = array_map(
			function ( $req ) {
				return $this->prepare_request_for_response( $req, true );
			},
			$requests
		);

		return $this->paginated_response( $data, $total, $pagination['page'], $pagination['per_page'] );
	}

	/**
	 * Get single request.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$request_id    = (int) $request->get_param( 'id' );
		$buyer_request = $this->request_service->get( $request_id );

		// A private offer is answered as not found to everyone but its buyer, its vendor and admins.
		if ( ! $buyer_request || ( 'publish' !== get_post_status( $request_id ) && ! current_user_can( 'read_post', $request_id ) ) ) {
			return new WP_Error(
				'request_not_found',
				__( 'Buyer request not found.', 'wp-sell-services' ),
				[ 'status' => 404 ]
			);
		}

		// Check if owner for detailed view.
		// BuyerRequestService::get() is declared `?object`, so this indexed an
		// object as an array and fataled — but only inside the logged-in branch,
		// so anonymous callers got a 200 and the owner and bidding vendor, the
		// only people who can act on the request, got a 500.
		$is_owner = is_user_logged_in() && (int) $buyer_request->author_id === get_current_user_id();

		return new WP_REST_Response( $this->prepare_request_for_response( (object) $buyer_request, $is_owner ) );
	}

	/**
	 * Turn a client's deadline into the UTC string the request stores.
	 *
	 * A date alone is that whole day on the site's calendar; a value with an offset keeps that offset. The
	 * raw string used to be stored, so the same deadline read a day early west of UTC.
	 *
	 * @param mixed $deadline Raw `deadline` parameter.
	 * @return string|WP_Error UTC `Y-m-d H:i:s`, '' when none was sent, or a 400 for an unreadable value.
	 */
	private function deadline_to_utc( $deadline ) {
		if ( null === $deadline || '' === $deadline ) {
			return '';
		}

		$deadline = trim( (string) $deadline );
		$utc      = wpss_datetime_input_to_utc( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $deadline ) ? $deadline . ' 23:59:59' : $deadline );

		return $utc ?? new WP_Error(
			'invalid_deadline',
			__( 'The deadline is not a valid date.', 'wp-sell-services' ),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Create buyer request.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$deadline = $this->deadline_to_utc( $request->get_param( 'deadline' ) );
		if ( is_wp_error( $deadline ) ) {
			return $deadline;
		}

		$data = [
			'title'           => $request->get_param( 'title' ),
			'description'     => $request->get_param( 'description' ),
			'category_id'     => $request->get_param( 'category' ),
			'budget_min'      => $request->get_param( 'budget_min' ),
			'budget_max'      => $request->get_param( 'budget_max' ),
			'expires_at'      => $deadline,
			'attachments'     => $request->get_param( 'attachments' ),
			'skills_required' => $request->get_param( 'skills_required' ),
		];

		$result = $this->request_service->create( $data );

		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				$result->get_error_code() ?: 'create_failed',
				$result->get_error_message(),
				[ 'status' => (int) ( $result->get_error_data()['status'] ?? 400 ) ]
			);
		}

		if ( false === $result ) {
			return new WP_Error(
				'create_failed',
				__( 'Failed to create request. Please check required fields.', 'wp-sell-services' ),
				[ 'status' => 400 ]
			);
		}

		$buyer_request = $this->request_service->get( $result );

		return new WP_REST_Response(
			[
				'message' => __( 'Request created successfully.', 'wp-sell-services' ),
				'data'    => $this->prepare_request_for_response( (object) $buyer_request ),
			],
			201
		);
	}

	/**
	 * Update buyer request.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$request_id = (int) $request->get_param( 'id' );

		if ( wpss_private_offer_locked( $request_id ) ) {
			return new WP_Error( 'wpss_offer_locked', __( 'A private offer cannot be edited. Accept or decline it instead.', 'wp-sell-services' ), [ 'status' => 403 ] );
		}

		$data = [];

		if ( $request->get_param( 'title' ) ) {
			$data['title'] = $request->get_param( 'title' );
		}

		if ( $request->get_param( 'description' ) ) {
			$data['description'] = $request->get_param( 'description' );
		}

		if ( $request->get_param( 'budget_min' ) !== null ) {
			$data['budget_min'] = $request->get_param( 'budget_min' );
		}

		if ( $request->get_param( 'budget_max' ) !== null ) {
			$data['budget_max'] = $request->get_param( 'budget_max' );
		}

		if ( $request->get_param( 'deadline' ) ) {
			// Stored as expires_at; under 'deadline' the service ignored it.
			$deadline = $this->deadline_to_utc( $request->get_param( 'deadline' ) );
			if ( is_wp_error( $deadline ) ) {
				return $deadline;
			}
			$data['expires_at'] = $deadline;
		}

		if ( $request->get_param( 'status' ) ) {
			$data['status'] = $request->get_param( 'status' );
		}

		// Normalize 'category' to 'category_id' for BuyerRequestService::update().
		if ( $request->get_param( 'category' ) !== null ) {
			$data['category_id'] = (int) $request->get_param( 'category' );
		}

		// Only when the caller sends the list, as the website's edit form does:
		// a client that omits it must not wipe the files. This route ignored
		// attachments, so an app could add files on create and never change them.
		if ( null !== $request->get_param( 'attachments' ) ) {
			$data['attachments'] = array_map( 'absint', (array) $request->get_param( 'attachments' ) );
		}

		$result = $this->request_service->update( $request_id, $data );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! $result ) {
			return new WP_Error(
				'update_failed',
				__( 'Failed to update request.', 'wp-sell-services' ),
				[ 'status' => 400 ]
			);
		}

		$buyer_request = $this->request_service->get( $request_id );

		return new WP_REST_Response(
			[
				'message' => __( 'Request updated successfully.', 'wp-sell-services' ),
				'data'    => $this->prepare_request_for_response( (object) $buyer_request ),
			]
		);
	}

	/**
	 * Delete buyer request.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$request_id = (int) $request->get_param( 'id' );

		if ( ! $this->request_service->is_untouched( $request_id ) ) {
			return new WP_Error( 'wpss_request_has_proposals', __( 'This request has proposals, so it cannot be deleted. You can close it instead.', 'wp-sell-services' ), [ 'status' => 409 ] );
		}

		$result = $this->request_service->delete( $request_id );

		if ( ! $result ) {
			return new WP_Error(
				'delete_failed',
				__( 'Failed to delete request.', 'wp-sell-services' ),
				[ 'status' => 400 ]
			);
		}

		return new WP_REST_Response( [ 'message' => __( 'Request deleted successfully.', 'wp-sell-services' ) ] );
	}

	/**
	 * Get proposals for a request.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_proposals( $request ) {
		$request_id = (int) $request->get_param( 'id' );
		$paging     = $this->get_pagination_args( $request );
		$proposals  = $this->proposal_service->get_by_request(
			$request_id,
			[
				'limit'  => $paging['per_page'],
				'offset' => $paging['offset'],
			]
		);

		$data = array_map( [ $this, 'prepare_proposal_for_response' ], $proposals );

		return $this->paginated_response( $data, $this->proposal_service->count_by_request( $request_id ), $paging['page'], $paging['per_page'] );
	}

	/**
	 * Submit proposal.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function submit_proposal( $request ) {
		$request_id = (int) $request->get_param( 'id' );
		$vendor_id  = get_current_user_id();

		// ProposalService::submit() reads 'description' (mapped to the
		// cover_letter column), 'price', 'delivery_days', 'contract_type' and
		// 'milestones' — mirror the ajax handler exactly. The REST field is
		// still named cover_letter for BC; map it to the service's 'description'
		// key. Previously this sent 'cover_letter', which submit() ignored, so
		// its empty-description guard rejected EVERY REST proposal with a 400.
		$contract_type_param = $request->get_param( 'contract_type' );
		$contract_type       = $contract_type_param ? (string) $contract_type_param : ( empty( $request->get_param( 'milestones' ) ) ? ProposalService::CONTRACT_TYPE_FIXED : ProposalService::CONTRACT_TYPE_MILESTONE );

		$data = [
			'description'   => $request->get_param( 'cover_letter' ),
			'price'         => $request->get_param( 'price' ),
			'delivery_days' => $request->get_param( 'delivery_days' ),
			'contract_type' => $contract_type,
			'milestones'    => $request->get_param( 'milestones' ),
			'attachments'   => $request->get_param( 'attachments' ),
		];

		$result = $this->proposal_service->submit( $request_id, $vendor_id, $data );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( false === $result ) {
			return new WP_Error(
				'proposal_failed',
				__( 'Failed to submit proposal. The request may be closed or you already submitted one.', 'wp-sell-services' ),
				[ 'status' => 400 ]
			);
		}

		return new WP_REST_Response(
			[
				'message'     => __( 'Proposal submitted successfully.', 'wp-sell-services' ),
				'proposal_id' => $result,
			],
			201
		);
	}

	/**
	 * Accept proposal.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function accept_proposal( $request ) {
		$request_id  = (int) $request->get_param( 'id' );
		$proposal_id = (int) $request->get_param( 'proposal_id' );

		$expected    = $request->get_param( 'expected_price' );

		$result = $this->request_service->convert_to_order( $request_id, $proposal_id, null === $expected ? null : (float) $expected, (string) $request->get_param( 'expected_terms' ) );

		if ( ! $result['success'] ) {
			// A standing refusal is a 403, not a malformed request.
			return new WP_Error(
				$result['code'] ?? 'accept_failed',
				$result['message'],
				[ 'status' => (int) ( $result['status'] ?? 400 ) ] + array_intersect_key( $result, [ 'price' => 0 ] )
			);
		}

		$checkout_url = wpss_ensure_pay_order( (int) $result['order_id'] );

		return new WP_REST_Response(
			[
				'message'      => __( 'Proposal accepted. Order created. Proceed to payment.', 'wp-sell-services' ),
				'order_id'     => $result['order_id'],
				'checkout_url' => $checkout_url,
			]
		);
	}

	/**
	 * Reject proposal.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reject_proposal( $request ) {
		$proposal_id = (int) $request->get_param( 'proposal_id' );
		$reason      = $request->get_param( 'reason' ) ?? '';

		$result = $this->proposal_service->reject( $proposal_id, get_current_user_id(), $reason );

		if ( ! $result ) {
			return new WP_Error(
				'reject_failed',
				__( 'Failed to reject proposal.', 'wp-sell-services' ),
				[ 'status' => 400 ]
			);
		}

		return new WP_REST_Response( [ 'message' => __( 'Proposal rejected', 'wp-sell-services' ) ] );
	}

	/**
	 * Prepare request for response.
	 *
	 * @param object $buyer_request Request object.
	 * @param bool   $is_owner Whether current user is owner.
	 * @return array
	 */
	private function prepare_request_for_response( object $buyer_request, bool $is_owner = false ): array {
		$author_id = $buyer_request->author_id ?? $buyer_request->post_author ?? 0;

		// A buyer request has no currency of its own, so both budget bounds
		// are in the store currency. Two money fields sharing one currency
		// read better with the minor units added directly than with two
		// wpss_rest_money() merges each repeating the same 'currency' key.
		$currency   = wpss_get_currency();
		$budget_min = (float) ( $buyer_request->budget_min ?? 0 );
		$budget_max = (float) ( $buyer_request->budget_max ?? 0 );

		$data = [
			'id'               => (int) ( $buyer_request->id ?? $buyer_request->ID ),
			'title'            => $buyer_request->title ?? $buyer_request->post_title ?? '',
			'description'      => $buyer_request->description ?? $buyer_request->post_content ?? '',
			'status'           => $buyer_request->status ?? 'open',
			'budget_min'       => $budget_min,
			'budget_min_minor' => wpss_amount_to_minor_units( $budget_min, $currency ),
			'budget_max'       => $budget_max,
			'budget_max_minor' => wpss_amount_to_minor_units( $budget_max, $currency ),
			'currency'         => $currency,
			// The request object carries it as expires_at; 'deadline' was never set, so this was always null.
			'deadline'         => wpss_rest_date( $buyer_request->expires_at ?? '' ),
			'category'         => $buyer_request->category ?? null,
			'proposal_count'   => (int) ( $buyer_request->proposal_count ?? 0 ),
			'author'           => wpss_rest_user( (int) $author_id ),
			// ISO-8601 through the shared formatter (Basecamp 10154919636).
			// BuyerRequestService::format_request() already carries post_date_gmt, so this is UTC and is not converted again.
			'created_at'       => $this->format_datetime( $buyer_request->created_at ?? null ),
		];

		// Same rule as the website (Basecamp 10337217098).
		if ( isset( $buyer_request->attachments ) && wpss_can_view_request_attachments( (int) ( $buyer_request->id ?? $buyer_request->ID ) ) ) {
			$data['attachments'] = wpss_request_files_for_client( $buyer_request->attachments, (int) ( $buyer_request->id ?? $buyer_request->ID ) );
		}

		return $data;
	}

	/**
	 * Prepare proposal for response.
	 *
	 * @param object $proposal Proposal object.
	 * @return array
	 */
	private function prepare_proposal_for_response( object $proposal ): array {

		return array_merge(
			[
				'id'           => (int) $proposal->id,
				'vendor'       => wpss_rest_user( (int) $proposal->vendor_id ),
				'cover_letter' => $proposal->cover_letter,
			],
			// DB columns are proposed_price / proposed_days; the old code read
			// non-existent price / delivery_days, so every proposal came back as
			// $0 / 0 days and the buyer could not tell proposals apart. The
			// proposals table has no currency column, so the store currency
			// (the helper's default) is the right one.
			wpss_rest_money( 'price', (float) ( $proposal->proposed_price ?? 0 ) ),
			[
				'delivery_days' => (int) ( $proposal->proposed_days ?? 0 ),
				'contract_type' => $proposal->contract_type ?? ProposalService::CONTRACT_TYPE_FIXED,
				'terms_version' => ProposalService::terms_version( $proposal ),
				'milestones'    => is_array( $proposal->milestones ?? null ) ? $proposal->milestones : [],
				'status'        => $proposal->status,
				'created_at'    => $this->format_datetime( $proposal->created_at ?? null ),
			]
		);
	}

	/**
	 * Get collection parameters.
	 *
	 * @return array
	 */
	public function get_collection_params(): array {
		return [
			'page'     => [
				'description' => __( 'Current page.', 'wp-sell-services' ),
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			],
			'per_page' => [
				'description' => __( 'Items per page.', 'wp-sell-services' ),
				'type'        => 'integer',
				'default'     => 20,
				'minimum'     => 1,
				'maximum'     => 100,
			],
		];
	}
}
