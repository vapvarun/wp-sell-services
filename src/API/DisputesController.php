<?php
/**
 * Disputes REST Controller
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
use WPSellServices\Services\DisputeService;
use WPSellServices\Services\DisputeWorkflowManager;

/**
 * REST API controller for disputes.
 *
 * @since 1.0.0
 */
class DisputesController extends RestController {

	/**
	 * Resource name.
	 *
	 * @var string
	 */
	protected $rest_base = 'disputes';

	/**
	 * Dispute service.
	 *
	 * @var DisputeService
	 */
	private DisputeService $dispute_service;

	/**
	 * Workflow manager.
	 *
	 * @var DisputeWorkflowManager
	 */
	private DisputeWorkflowManager $workflow_manager;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->dispute_service  = new DisputeService();
		$this->workflow_manager = new DisputeWorkflowManager();
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// Get user's disputes.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'check_permissions' ),
					'args'                => array_merge(
						$this->get_collection_params(),
						array(
							'status' => array(
								'type' => 'string',
								'enum' => array_keys( DisputeService::get_statuses() ),
							),
						)
					),
				),
			)
		);

		// Open a dispute.
		register_rest_route(
			$this->namespace,
			'/orders/(?P<order_id>[\d]+)/dispute',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'check_order_permission' ),
					'args'                => array(
						'order_id'    => array(
							'validate_callback' => array( $this, 'validate_id' ),
						),
						'reason'      => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'description' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
			)
		);

		// Get single dispute.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'check_dispute_permission' ),
					'args'                => array(
						'id' => array(
							'validate_callback' => array( $this, 'validate_id' ),
						),
					),
				),
			)
		);

		// Get dispute by order.
		register_rest_route(
			$this->namespace,
			'/orders/(?P<order_id>[\d]+)/dispute',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_by_order' ),
					'permission_callback' => array( $this, 'check_order_permission' ),
					'args'                => array(
						'order_id' => array(
							'validate_callback' => array( $this, 'validate_id' ),
						),
					),
				),
			)
		);

		// Submit response to dispute.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/respond',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'submit_response' ),
					'permission_callback' => array( $this, 'check_dispute_permission' ),
					'args'                => array(
						'id'          => array(
							'validate_callback' => array( $this, 'validate_id' ),
						),
						'response'    => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'wp_kses_post',
						),
						'attachments' => array(
							'description' => __( 'Ids of files you already uploaded to this order (evidence, requirement or delivery records).', 'wp-sell-services' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'default'     => array(),
						),
					),
				),
			)
		);

		// Add evidence.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/evidence',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_evidence' ),
					'permission_callback' => array( $this, 'check_dispute_permission' ),
					'args'                => array(
						'id' => array(
							'validate_callback' => array( $this, 'validate_id' ),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_evidence' ),
					'permission_callback' => array( $this, 'check_dispute_permission' ),
					'args'                => array(
						'id'          => array(
							'validate_callback' => array( $this, 'validate_id' ),
						),
						'type'        => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => array( 'text', 'image', 'file', 'link' ),
						),
						'content'     => array(
							'description'       => __( 'Text or link. Optional when a multipart `file` is sent.', 'wp-sell-services' ),
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'description' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
			)
		);

		// Get timeline.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/timeline',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_timeline' ),
					'permission_callback' => array( $this, 'check_dispute_permission' ),
					'args'                => array(
						'id' => array(
							'validate_callback' => array( $this, 'validate_id' ),
						),
					),
				),
			)
		);

		// Escalate dispute.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/escalate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'escalate' ),
					'permission_callback' => array( $this, 'check_dispute_permission' ),
					'args'                => array(
						'id'     => array(
							'validate_callback' => array( $this, 'validate_id' ),
						),
						'reason' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
			)
		);

		// Cancel dispute.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/cancel',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel' ),
					'permission_callback' => array( $this, 'check_dispute_permission' ),
					'args'                => array(
						'id'     => array(
							'validate_callback' => array( $this, 'validate_id' ),
						),
						'reason' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
			)
		);

		// Admin: Resolve dispute.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/resolve',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resolve' ),
					'permission_callback' => array( $this, 'check_admin_permissions' ),
					'args'                => array(
						'id'            => array(
							'validate_callback' => array( $this, 'validate_id' ),
						),
						'resolution'    => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => array_keys( DisputeService::get_resolution_types() ),
						),
						'notes'         => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'refund_amount' => array(
							'type'    => 'number',
							'default' => 0,
						),
					),
				),
			)
		);

		// Admin: Assign dispute.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/assign',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'assign' ),
					'permission_callback' => array( $this, 'check_admin_permissions' ),
					'args'                => array(
						'id'       => array(
							'validate_callback' => array( $this, 'validate_id' ),
						),
						'admin_id' => array(
							'required'          => true,
							'type'              => 'integer',
							'validate_callback' => array( $this, 'validate_id' ),
						),
					),
				),
			)
		);

		// Get statuses and resolution types.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/options',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_options' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Check if user can access dispute.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function check_dispute_permission( WP_REST_Request $request ) {
		$permission = $this->check_permissions( $request );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$dispute_id = (int) $request->get_param( 'id' );
		$dispute    = $this->dispute_service->get( $dispute_id );

		if ( ! $dispute ) {
			return new WP_Error(
				'dispute_not_found',
				__( 'Dispute not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		// Check if user is part of the order or admin.
		// $wpdb hands every column back as a string, and user_owns_resource()
		// declares an int parameter — so this threw a TypeError inside the
		// PERMISSION callback, killing the route for every role at once.
		if ( ! $this->user_owns_resource( (int) $dispute->order_id, 'order' ) && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'wpss_not_owner',
				__( 'You do not have permission to access this dispute.', 'wp-sell-services' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Get user's disputes.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$user_id    = get_current_user_id();
		$pagination = $this->get_pagination_args( $request );
		$status     = $request->get_param( 'status' );

		$args = array(
			'limit'  => $pagination['per_page'],
			'offset' => $pagination['offset'],
		);

		if ( $status ) {
			$args['status'] = $status;
		}

		if ( current_user_can( 'manage_options' ) ) {
			$disputes = $this->dispute_service->get_all( $args );
			$counts   = $this->dispute_service->count_by_status();
			$total    = $status ? (int) ( $counts[ $status ] ?? 0 ) : array_sum( $counts );
		} else {
			$disputes = $this->dispute_service->get_by_user( $user_id, $args );
			$total    = count( $disputes ); // Simplified count.
		}

		$data = array_map( array( $this, 'prepare_dispute_for_response' ), $disputes );

		return $this->paginated_response( $data, $total, $pagination['page'], $pagination['per_page'] );
	}

	/**
	 * Get single dispute.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_item( $request ) {
		$dispute_id = (int) $request->get_param( 'id' );
		$dispute    = $this->dispute_service->get( $dispute_id );

		return new WP_REST_Response( $this->prepare_dispute_for_response( $dispute, true ) );
	}

	/**
	 * Get dispute by order.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_by_order( $request ) {
		$order_id = (int) $request->get_param( 'order_id' );
		$dispute  = $this->dispute_service->get_by_order( $order_id );

		if ( ! $dispute ) {
			return new WP_Error(
				'dispute_not_found',
				__( 'No dispute found for this order.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		return new WP_REST_Response( $this->prepare_dispute_for_response( $dispute, true ) );
	}

	/**
	 * Create a dispute.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		// Check if disputes are enabled in settings.
		if ( ! wpss_get_option( 'orders', 'allow_disputes' ) ) {
			return new WP_Error(
				'disputes_disabled',
				__( 'Disputes are not enabled on this platform.', 'wp-sell-services' ),
				array( 'status' => 403 )
			);
		}

		$order_id    = (int) $request->get_param( 'order_id' );
		$user_id     = get_current_user_id();
		$reason      = $request->get_param( 'reason' );
		$description = $request->get_param( 'description' );

		$dispute_id = $this->dispute_service->open( $order_id, $user_id, $reason, $description );

		if ( ! $dispute_id ) {
			return new WP_Error(
				'dispute_create_failed',
				$this->dispute_service->last_error() ?: __( 'Failed to open dispute.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		$dispute = $this->dispute_service->get( $dispute_id );

		return new WP_REST_Response(
			array(
				'message' => __( 'Dispute opened successfully.', 'wp-sell-services' ),
				'data'    => $this->prepare_dispute_for_response( $dispute ),
			),
			201
		);
	}

	/**
	 * Submit response to dispute.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function submit_response( $request ) {
		$dispute_id  = (int) $request->get_param( 'id' );
		$user_id     = get_current_user_id();
		$response    = $request->get_param( 'response' );
		$attachments = $request->get_param( 'attachments' );

		$result = $this->workflow_manager->submit_response( $dispute_id, $user_id, $response, (array) $attachments );

		if ( ! $result['success'] ) {
			$forbidden = 'forbidden' === ( $result['code'] ?? '' );

			return new WP_Error(
				$forbidden ? 'wpss_not_owner' : 'response_failed',
				$result['message'],
				array( 'status' => $forbidden ? 403 : 400 )
			);
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * Get dispute evidence.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_evidence( $request ) {
		$dispute_id = (int) $request->get_param( 'id' );
		$evidence   = $this->dispute_service->get_evidence( $dispute_id );

		$data = array_map( array( $this, 'prepare_evidence_for_response' ), $evidence );

		return new WP_REST_Response( $data );
	}

	/**
	 * Add evidence to dispute.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_evidence( $request ) {
		$dispute_id  = (int) $request->get_param( 'id' );
		$user_id     = get_current_user_id();
		$type        = $request->get_param( 'type' );
		$content     = (string) $request->get_param( 'content' );
		$description = $request->get_param( 'description' ) ?? '';
		$files       = $request->get_file_params();
		$attachments = array();

		// Before any file is stored: a refused add must not leave an orphan.
		$open = $this->dispute_service->get( $dispute_id );

		if ( $open && ! DisputeService::accepts_input( $open ) ) {
			return new WP_Error( 'wpss_dispute_closed', __( 'This dispute is no longer accepting evidence.', 'wp-sell-services' ), array( 'status' => 409 ) );
		}

		// A multipart `file` goes through the one order-file seam, exactly as
		// the dashboard form does; the record, not a URL, is what is kept.
		if ( ! empty( $files['file'] ) ) {
			$refused = wpss_check_upload( (array) $files['file'] );

			if ( $refused ) {
				return $refused;
			}

			$dispute = $this->dispute_service->get( $dispute_id );
			$record  = $dispute ? wpss_store_order_file( (array) $files['file'], (int) $dispute->order_id, 'dispute' ) : null;

			if ( ! $record ) {
				return new WP_Error( 'upload_failed', __( 'Could not store the file.', 'wp-sell-services' ), array( 'status' => 500 ) );
			}

			$attachments = array( $record );
			$content     = '';
			$type        = 0 === strpos( (string) $record['type'], 'image/' ) ? 'image' : 'file';
		} elseif ( '' === trim( $content ) ) {
			return new WP_Error( 'rest_missing_callback_param', __( 'Please provide a message or attach a file.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$result = $this->dispute_service->add_evidence( $dispute_id, $user_id, $type, $content, $description, $attachments );

		if ( ! $result ) {
			foreach ( $attachments as $stored ) {
				wpss_discard_order_file( $stored, (int) ( $stored['order_id'] ?? 0 ) );
			}
			return new WP_Error(
				'evidence_add_failed',
				__( 'Failed to add evidence.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'message' => __( 'Evidence added successfully.', 'wp-sell-services' ),
			),
			201
		);
	}

	/**
	 * Get dispute timeline.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_timeline( $request ) {
		$dispute_id = (int) $request->get_param( 'id' );
		$timeline   = $this->workflow_manager->get_timeline( $dispute_id );

		/*
		 * The workflow manager returns raw table rows, so its dates arrive as
		 * MySQL datetimes. Converted at the REST boundary - the wire format is
		 * this layer's concern (Basecamp 10154919636).
		 */
		foreach ( $timeline as $index => $entry ) {
			$entry = (array) $entry;

			foreach ( array( 'created_at', 'updated_at' ) as $date_key ) {
				if ( array_key_exists( $date_key, $entry ) ) {
					$entry[ $date_key ] = wpss_rest_date( $entry[ $date_key ] );
				}
			}

			// Storage internals stay server-side (Basecamp 10551464950).
			if ( ! empty( $entry['attachments'] ) && is_array( $entry['attachments'] ) ) {
				$entry['attachments'] = array_map( static fn( $a ) => is_array( $a ) ? wpss_order_file_for_client( $a ) : $a, $entry['attachments'] );
			}

			$timeline[ $index ] = $entry;
		}

		return new WP_REST_Response( $timeline );
	}

	/**
	 * Escalate dispute.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function escalate( $request ) {
		$dispute_id = (int) $request->get_param( 'id' );
		$user_id    = get_current_user_id();
		$reason     = $request->get_param( 'reason' );

		$result = $this->workflow_manager->escalate( $dispute_id, $reason, $user_id );

		if ( ! $result['success'] ) {
			return new WP_Error(
				'escalate_failed',
				$result['message'],
				array( 'status' => 400 )
			);
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * Cancel dispute.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel( $request ) {
		$dispute_id = (int) $request->get_param( 'id' );
		$user_id    = get_current_user_id();
		$reason     = $request->get_param( 'reason' ) ?? '';

		$result = $this->workflow_manager->cancel( $dispute_id, $user_id, $reason );

		if ( ! $result['success'] ) {
			return new WP_Error(
				'cancel_failed',
				$result['message'],
				array( 'status' => 400 )
			);
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * Resolve dispute (admin only).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function resolve( $request ) {
		$dispute_id    = (int) $request->get_param( 'id' );
		$admin_id      = get_current_user_id();
		$resolution    = $request->get_param( 'resolution' );
		$notes         = $request->get_param( 'notes' );
		$refund_amount = (float) $request->get_param( 'refund_amount' );

		$result = $this->dispute_service->resolve( $dispute_id, $resolution, $notes, $admin_id, $refund_amount );

		if ( ! $result ) {
			return new WP_Error(
				'resolve_failed',
				$this->dispute_service->last_error() ?: __( 'Failed to resolve dispute.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'message' => __( 'Dispute resolved successfully.', 'wp-sell-services' ),
			)
		);
	}

	/**
	 * Assign dispute to admin.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function assign( $request ) {
		$dispute_id = (int) $request->get_param( 'id' );
		$admin_id   = (int) $request->get_param( 'admin_id' );

		$result = $this->workflow_manager->assign_to_admin( $dispute_id, $admin_id );

		if ( ! $result['success'] ) {
			return new WP_Error(
				'assign_failed',
				$result['message'],
				array( 'status' => 400 )
			);
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * Get dispute options.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_options( $request ) {
		return new WP_REST_Response(
			array(
				'statuses'         => DisputeService::get_statuses(),
				'resolution_types' => DisputeService::get_resolution_types(),
				// Why a buyer opens one. Published so a client renders the
				// site's list instead of inventing its own — the `reason` arg
				// on POST /orders/{id}/dispute is a free string with no enum,
				// so without this every client guessed.
				//
				// Unchanged meaning: the buyer's list, so an existing client
				// keeps offering buyers what it offered them before.
				'reasons'          => wpss_get_dispute_reasons( 'customer' ),
				// Which list to offer, by the role the user holds on the order.
				'reasons_by_role'  => array(
					'customer' => wpss_get_dispute_reasons( 'customer' ),
					'vendor'   => wpss_get_dispute_reasons( 'vendor' ),
				),
				// Every label, for rendering a dispute either party opened.
				'reason_labels'    => wpss_get_dispute_reasons(),
			)
		);
	}

	/**
	 * Prepare dispute for response.
	 *
	 * @param object $dispute Dispute object.
	 * @param bool   $detailed Include full details.
	 * @return array
	 */
	private function prepare_dispute_for_response( object $dispute, bool $detailed = false ): array {
		/*
		 * DisputeService returns hydrated Dispute models, so the column names are
		 * the model's (initiated_by -> initiator_id, resolution -> resolution_type)
		 * and timestamps are ?DateTimeImmutable.
		 *
		 * A THIRD date implementation used to live here, formatting to
		 * 'Y-m-d H:i:s' while /services and /orders emitted ISO-8601 - so a client
		 * needed two parsers and had to guess the zone for this one (Basecamp
		 * 10154919636). RestController::format_datetime() is the one formatter.
		 */
		$format_date = fn( $value ): ?string => $this->format_datetime( $value );

		$data = array(
			'id'           => (int) $dispute->id,
			'number'       => (string) $dispute->dispute_number,
			'order_id'     => (int) $dispute->order_id,
			'reason'       => $dispute->reason,
			'status'       => $dispute->status,
			'status_label' => DisputeService::get_statuses()[ $dispute->status ] ?? $dispute->status,
			// The shared actor shape. Same id/name/avatar keys as before, plus
			// `deleted` - a dispute outlives the people in it, so a client needs
			// to tell "this member is gone" from "no member acted".
			'initiated_by' => wpss_rest_user( (int) $dispute->initiator_id ),
			'created_at'   => $format_date( $dispute->created_at ),
			'updated_at'   => $format_date( $dispute->updated_at ),
		);

		if ( $detailed ) {
			$data['description'] = $dispute->description;
			// The row's JSON entries (notes, refund info) keep every key; only the date is converted.
			$data['evidence']          = array_map(
				fn( $entry ) => is_array( $entry ) && array_key_exists( 'created_at', $entry )
					? array_merge( $entry, array( 'created_at' => $format_date( $entry['created_at'] ) ) )
					: $entry,
				(array) ( $dispute->evidence ?? array() )
			);
			$data['response_deadline'] = $format_date( $dispute->response_deadline );
			$data['resolved_at']       = $format_date( $dispute->resolved_at );
			$data['resolution']        = $dispute->resolution_type ?? null;
			$data['resolution_notes']  = $dispute->resolution_notes ?? null;
			$data['refund_amount']     = $dispute->refund_amount ?? null;

			// Get resolver if resolved.
			if ( ! empty( $dispute->resolved_by ) ) {
				$data['resolved_by'] = array(
					'id'   => (int) $dispute->resolved_by,
					'name' => wpss_get_member_display_name( (int) $dispute->resolved_by ),
				);
			}
		}

		return $data;
	}

	/**
	 * Prepare evidence for response.
	 *
	 * Evidence items are stored as JSON arrays in the dispute table.
	 *
	 * @param array $evidence Evidence item array.
	 * @return array
	 */
	private function prepare_evidence_for_response( array $evidence ): array {
		$user_id = (int) ( $evidence['user_id'] ?? 0 );

		return array(
			'id'          => $evidence['id'] ?? '',
			'type'        => $evidence['type'] ?? '',
			'content'     => $evidence['content'] ?? '',
			'description' => $evidence['description'] ?? '',
			'user'        => wpss_rest_user( (int) $user_id ),
			'created_at'  => $this->format_datetime( $evidence['created_at'] ?? null ),
		);
	}

	/**
	 * Get collection parameters.
	 *
	 * @return array
	 */
	public function get_collection_params(): array {
		return array(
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
		);
	}
}
