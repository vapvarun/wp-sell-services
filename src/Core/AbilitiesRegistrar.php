<?php
/**
 * Abilities API Registrar
 *
 * Registers WP Sell Services abilities with the WordPress Abilities API (WP 6.9+).
 * This makes the marketplace AI-assistant ready by exposing structured capabilities
 * that AI agents can discover and invoke.
 *
 * @package WPSellServices\Core
 * @since   1.4.0
 */

declare(strict_types=1);

namespace WPSellServices\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Registers marketplace abilities with the WordPress Abilities API.
 *
 * @since 1.4.0
 */
class AbilitiesRegistrar {

	/**
	 * The REST API namespace.
	 *
	 * @var string
	 */
	private const API_NAMESPACE = 'wpss/v1';

	/**
	 * Initialize the registrar.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the marketplace ability category.
	 *
	 * @return void
	 */
	public function register_categories(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			'wpss-marketplace',
			array(
				'label'       => __( 'Service marketplace', 'wp-sell-services' ),
				'description' => __( 'Manage your service marketplace — services, orders, vendors, and earnings.', 'wp-sell-services' ),
			)
		);
	}

	/**
	 * Register all marketplace abilities.
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$this->register_browse_services();
		$this->register_view_service();
		$this->register_create_service();
		$this->register_send_message();
		$this->register_view_earnings();
		$this->register_request_withdrawal();
		$this->register_post_buyer_request();
		$this->register_submit_proposal();
		$this->register_leave_review();
		$this->register_view_notifications();
		$this->register_manage_favorites();

		foreach ( $this->route_abilities() as $name => $spec ) {
			self::register_route_ability( $name, $spec );
		}
	}

	/**
	 * Register an ability that is one REST route: the route does the work and enforces its own permission.
	 *
	 * One outcome per ability, so readonly/destructive can be honest and each input can be required where
	 * the route requires it. Pro registers its own through this too, so there is one dispatcher.
	 *
	 * @since 2.1.0
	 *
	 * @param string               $name Ability name, e.g. 'wpss/start-order'.
	 * @param array<string, mixed> $spec {
	 *     @type string $label       Label.
	 *     @type string $description What it does, for an agent.
	 *     @type string $route       Verb and wpss/v1 path, ids as {placeholders}: 'POST orders/{order_id}/start'.
	 *     @type array  $input       JSON schema properties. Every {placeholder} must be one.
	 *     @type array  $required    Required input keys. Placeholders are always required.
	 *     @type string $who         'public', 'member' (signed in) or 'admin'.
	 *     @type string $kind        'read', 'write' or 'destructive'.
	 *     @type bool   $idempotent  Optional, for a write that is safe to repeat.
	 *     @type array  $fixed       Optional params always sent, e.g. array( 'status' => 'closed' ).
	 * }
	 * @return void
	 */
	public static function register_route_ability( string $name, array $spec ): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		preg_match_all( '/\{(\w+)\}/', $spec['route'], $ids );
		$properties = (array) ( $spec['input'] ?? array() );
		foreach ( $ids[1] as $id ) {
			$properties[ $id ] = ( $properties[ $id ] ?? array() ) + array(
				'type'    => 'integer',
				'minimum' => 1,
			);
		}
		$required = array_values( array_unique( array_merge( $ids[1], (array) ( $spec['required'] ?? array() ) ) ) );
		$schema   = array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
		if ( $required ) {
			$schema['required'] = $required;
		} else {
			// Called with no input at all, core validates this default instead of null.
			$schema['default'] = array();
		}

		$kind = $spec['kind'];
		$who  = $spec['who'];

		wp_register_ability(
			$name,
			array(
				'label'               => $spec['label'],
				'description'         => $spec['description'],
				'category'            => 'wpss-marketplace',
				'input_schema'        => $schema,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => static function ( $input = array() ) use ( $spec ) {
					return self::dispatch_route( $spec['route'], is_array( $input ) ? $input : array(), (array) ( $spec['fixed'] ?? array() ) );
				},
				'permission_callback' => static function () use ( $who ): bool {
					if ( 'public' === $who ) {
						return true;
					}
					return 'admin' === $who ? current_user_can( 'manage_options' ) : is_user_logged_in();
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => 'read' === $kind,
						'destructive' => 'destructive' === $kind,
						'idempotent'  => 'read' === $kind || ! empty( $spec['idempotent'] ),
					),
					'show_in_rest' => true,
					'wpss_route'   => $spec['route'],
				),
			)
		);
	}

	/**
	 * Send an ability's input to its route: ids fill the path, the rest is the query (GET) or the body.
	 *
	 * @since 2.1.0
	 *
	 * @param string               $route 'VERB path/{id}'.
	 * @param array<string, mixed> $input Validated ability input.
	 * @param array<string, mixed> $fixed Params always sent.
	 * @return mixed|\WP_Error Route data, or the route's error.
	 */
	public static function dispatch_route( string $route, array $input, array $fixed = array() ) {
		list( $method, $path ) = explode( ' ', $route, 2 );

		$missing = '';
		$path    = preg_replace_callback(
			'/\{(\w+)\}/',
			static function ( array $m ) use ( &$input, &$missing ): string {
				$id = (int) ( $input[ $m[1] ] ?? 0 );
				unset( $input[ $m[1] ] );
				if ( $id < 1 ) {
					$missing = $m[1];
				}
				return (string) $id;
			},
			$path
		);
		if ( '' !== $missing ) {
			/* translators: %s: input name, e.g. order_id */
			return new \WP_Error( 'wpss_missing_id', sprintf( __( '%s is required.', 'wp-sell-services' ), $missing ), array( 'status' => 400 ) );
		}

		$params  = array_merge( array_filter( $input, static fn( $v ) => null !== $v && '' !== $v ), $fixed );
		$request = new \WP_REST_Request( $method, '/' . self::API_NAMESPACE . '/' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}

		$response = rest_do_request( $request );

		return $response->is_error() ? $response->as_error() : $response->get_data();
	}

	/**
	 * The one-outcome abilities: each is one route, and none moves money (no checkout, payment or tip).
	 *
	 * An agent can still read what is due through get-order, list-milestones and list-extensions.
	 *
	 * @since 2.1.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function route_abilities(): array {
		$text = static fn( string $description ): array => array(
			'type'        => 'string',
			'description' => $description,
		);
		$page = array(
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 50,
			),
		);
		return array(
			// Orders.
			'wpss/list-orders'                 => array(
				'label'       => __( 'List orders', 'wp-sell-services' ),
				'description' => __( 'List your orders, as the buyer or as the vendor.', 'wp-sell-services' ),
				'route'       => 'GET orders',
				'input'       => array(
					'role'   => array(
						'type'        => 'string',
						'enum'        => array( 'customer', 'vendor' ),
						'description' => __( 'customer for orders you bought, vendor for orders you sell.', 'wp-sell-services' ),
					),
					'status' => $text( __( 'Only orders in this status.', 'wp-sell-services' ) ),
				) + $page,
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/get-order'                   => array(
				'label'       => __( 'Get an order', 'wp-sell-services' ),
				'description' => __( 'One order: its status, what is due, and the actions open to you.', 'wp-sell-services' ),
				'route'       => 'GET orders/{order_id}',
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/start-order'                 => array(
				'label'       => __( 'Start an order', 'wp-sell-services' ),
				'description' => __( 'Vendor: accept an order and start the work.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/start',
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/deliver-order'               => array(
				'label'       => __( 'Deliver an order', 'wp-sell-services' ),
				'description' => __( 'Vendor: deliver the work with a note to the buyer.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/deliver',
				'input'       => array( 'message' => $text( __( 'The delivery note.', 'wp-sell-services' ) ) ),
				'required'    => array( 'message' ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/complete-order'              => array(
				'label'       => __( 'Complete an order', 'wp-sell-services' ),
				'description' => __( 'Buyer: accept the delivery and complete the order.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/complete',
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/request-order-revision'      => array(
				'label'       => __( 'Ask for a revision', 'wp-sell-services' ),
				'description' => __( 'Buyer: send a delivery back with what to change.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/revision',
				'input'       => array( 'reason' => $text( __( 'What to change.', 'wp-sell-services' ) ) ),
				'required'    => array( 'reason' ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/cancel-order'                => array(
				'label'       => __( 'Cancel an order', 'wp-sell-services' ),
				'description' => __( 'Cancel an order, or ask the other side to agree to cancel it.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/cancel',
				'input'       => array(
					'reason' => $text( __( 'Why: a key (buyer: changed_mind, found_alternative, taking_too_long, wrong_order, communication_issues; vendor: cannot_complete, scope_changed, buyer_unresponsive, order_mistake; either: other) or your own words.', 'wp-sell-services' ) ),
					'note'   => $text( __( 'More detail for the other side.', 'wp-sell-services' ) ),
				),
				'required'    => array( 'reason' ),
				'who'         => 'member',
				'kind'        => 'destructive',
			),
			'wpss/accept-order-cancellation'   => array(
				'label'       => __( 'Agree to cancel an order', 'wp-sell-services' ),
				'description' => __( 'Agree to the cancellation the other side asked for.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/accept-cancellation',
				'who'         => 'member',
				'kind'        => 'destructive',
			),
			'wpss/decline-order-cancellation'  => array(
				'label'       => __( 'Decline a cancellation', 'wp-sell-services' ),
				'description' => __( 'Refuse the cancellation the other side asked for. When the buyer declines, work continues; when the vendor declines, a dispute opens for the site owner to decide.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/reject-cancellation',
				'input'       => array( 'reason' => $text( __( 'Why you are declining. When the vendor declines, this becomes the dispute description.', 'wp-sell-services' ) ) ),
				'required'    => array( 'reason' ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/get-order-requirements'      => array(
				'label'       => __( 'Get order requirements', 'wp-sell-services' ),
				'description' => __( 'The questions the vendor needs answered, and any answers given.', 'wp-sell-services' ),
				'route'       => 'GET orders/{order_id}/requirements',
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/submit-order-requirements'   => array(
				'label'       => __( 'Submit order requirements', 'wp-sell-services' ),
				'description' => __( 'Buyer: answer the vendor\'s questions so the work can start.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/requirements',
				'input'       => array(
					'requirements' => array(
						'type'        => 'object',
						'description' => __( 'Answers keyed by question.', 'wp-sell-services' ),
					),
				),
				'required'    => array( 'requirements' ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/open-dispute'                => array(
				'label'       => __( 'Open a dispute', 'wp-sell-services' ),
				'description' => __( 'Ask the site to step in on an order.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/dispute',
				'input'       => array(
					'reason'      => $text( __( 'Short reason.', 'wp-sell-services' ) ),
					'description' => $text( __( 'What happened.', 'wp-sell-services' ) ),
				),
				'required'    => array( 'reason', 'description' ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/list-extensions'             => array(
				'label'       => __( 'List extension requests', 'wp-sell-services' ),
				'description' => __( 'Extra time and money the vendor asked for on an order, and what is due.', 'wp-sell-services' ),
				'route'       => 'GET orders/{order_id}/extensions',
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/request-extension'           => array(
				'label'       => __( 'Ask for an extension', 'wp-sell-services' ),
				'description' => __( 'Vendor: ask the buyer for more days and an extra amount. The buyer pays it themselves.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/extensions',
				'input'       => array(
					'amount'     => array(
						'type'    => 'number',
						'minimum' => 0,
					),
					'extra_days' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'reason'     => $text( __( 'Why more is needed.', 'wp-sell-services' ) ),
				),
				'required'    => array( 'amount', 'extra_days', 'reason' ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/decline-extension'           => array(
				'label'       => __( 'Decline an extension', 'wp-sell-services' ),
				'description' => __( 'Buyer: refuse an extension request.', 'wp-sell-services' ),
				'route'       => 'POST extensions/{extension_id}/decline',
				'input'       => array( 'note' => $text( __( 'Optional note to the vendor.', 'wp-sell-services' ) ) ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/list-milestones'             => array(
				'label'       => __( 'List milestones', 'wp-sell-services' ),
				'description' => __( 'The milestones of an order, with what is paid and what is due.', 'wp-sell-services' ),
				'route'       => 'GET orders/{order_id}/milestones',
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/propose-milestone'           => array(
				'label'       => __( 'Propose a milestone', 'wp-sell-services' ),
				'description' => __( 'Vendor: propose a milestone. The buyer pays it themselves.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/milestones',
				'input'       => array(
					'title'        => $text( __( 'Milestone title.', 'wp-sell-services' ) ),
					'description'  => $text( __( 'What it covers.', 'wp-sell-services' ) ),
					'amount'       => array(
						'type'    => 'number',
						'minimum' => 0,
					),
					'days'         => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'deliverables' => $text( __( 'What will be delivered.', 'wp-sell-services' ) ),
				),
				'required'    => array( 'title', 'amount' ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/submit-milestone'            => array(
				'label'       => __( 'Submit a milestone', 'wp-sell-services' ),
				'description' => __( 'Vendor: hand in the work for a milestone.', 'wp-sell-services' ),
				'route'       => 'POST milestones/{milestone_id}/submit',
				'input'       => array( 'note' => $text( __( 'Note to the buyer.', 'wp-sell-services' ) ) ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/approve-milestone'           => array(
				'label'       => __( 'Approve a milestone', 'wp-sell-services' ),
				'description' => __( 'Buyer: accept the work handed in for a milestone.', 'wp-sell-services' ),
				'route'       => 'POST milestones/{milestone_id}/approve',
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/request-milestone-revision'  => array(
				'label'       => __( 'Ask for a milestone revision', 'wp-sell-services' ),
				'description' => __( 'Buyer: send a milestone back with what to change.', 'wp-sell-services' ),
				'route'       => 'POST milestones/{milestone_id}/request-revision',
				'input'       => array( 'reason' => $text( __( 'What to change.', 'wp-sell-services' ) ) ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/decline-milestone'           => array(
				'label'       => __( 'Decline a milestone', 'wp-sell-services' ),
				'description' => __( 'Buyer: turn down a proposed milestone.', 'wp-sell-services' ),
				'route'       => 'POST milestones/{milestone_id}/decline',
				'who'         => 'member',
				'kind'        => 'destructive',
			),
			// Disputes.
			'wpss/list-disputes'               => array(
				'label'       => __( 'List disputes', 'wp-sell-services' ),
				'description' => __( 'Disputes on your orders.', 'wp-sell-services' ),
				'route'       => 'GET disputes',
				'input'       => array(
					'status' => array(
						'type' => 'string',
						'enum' => array( 'open', 'pending_review', 'escalated', 'resolved', 'closed' ),
					),
				) + $page,
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/get-dispute'                 => array(
				'label'       => __( 'Get a dispute', 'wp-sell-services' ),
				'description' => __( 'One dispute and where it stands.', 'wp-sell-services' ),
				'route'       => 'GET disputes/{dispute_id}',
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/respond-to-dispute'          => array(
				'label'       => __( 'Respond to a dispute', 'wp-sell-services' ),
				'description' => __( 'Add your side to a dispute.', 'wp-sell-services' ),
				'route'       => 'POST disputes/{dispute_id}/respond',
				'input'       => array( 'response' => $text( __( 'Your response.', 'wp-sell-services' ) ) ),
				'required'    => array( 'response' ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/cancel-dispute'              => array(
				'label'       => __( 'Withdraw a dispute', 'wp-sell-services' ),
				'description' => __( 'Withdraw a dispute you opened.', 'wp-sell-services' ),
				'route'       => 'POST disputes/{dispute_id}/cancel',
				'input'       => array( 'reason' => $text( __( 'Why it is withdrawn.', 'wp-sell-services' ) ) ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			// Buyer requests and proposals.
			'wpss/list-buyer-requests'         => array(
				'label'       => __( 'List buyer requests', 'wp-sell-services' ),
				'description' => __( 'Open jobs buyers have posted.', 'wp-sell-services' ),
				'route'       => 'GET buyer-requests',
				'input'       => array(
					'search'     => $text( __( 'Words to search for.', 'wp-sell-services' ) ),
					'category'   => array( 'type' => 'integer' ),
					'budget_min' => array( 'type' => 'number' ),
					'budget_max' => array( 'type' => 'number' ),
				) + $page,
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/list-my-buyer-requests'      => array(
				'label'       => __( 'List my buyer requests', 'wp-sell-services' ),
				'description' => __( 'The jobs you have posted.', 'wp-sell-services' ),
				'route'       => 'GET buyer-requests/mine',
				'input'       => $page,
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/get-buyer-request'           => array(
				'label'       => __( 'Get a buyer request', 'wp-sell-services' ),
				'description' => __( 'One posted job.', 'wp-sell-services' ),
				'route'       => 'GET buyer-requests/{request_id}',
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/close-buyer-request'         => array(
				'label'       => __( 'Close a buyer request', 'wp-sell-services' ),
				'description' => __( 'Stop taking proposals on a job you posted.', 'wp-sell-services' ),
				'route'       => 'PUT buyer-requests/{request_id}',
				'fixed'       => array( 'status' => 'closed' ),
				'who'         => 'member',
				'kind'        => 'write',
				'idempotent'  => true,
			),
			'wpss/list-request-proposals'      => array(
				'label'       => __( 'List proposals on a request', 'wp-sell-services' ),
				'description' => __( 'Proposals vendors sent for a job you posted.', 'wp-sell-services' ),
				'route'       => 'GET buyer-requests/{request_id}/proposals',
				'input'       => $page,
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/accept-proposal'             => array(
				'label'       => __( 'Accept a proposal', 'wp-sell-services' ),
				'description' => __( 'Buyer: accept a proposal. It creates the order; you pay it yourself.', 'wp-sell-services' ),
				'route'       => 'POST buyer-requests/{request_id}/proposals/{proposal_id}/accept',
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/reject-proposal'             => array(
				'label'       => __( 'Reject a proposal', 'wp-sell-services' ),
				'description' => __( 'Buyer: turn down a proposal.', 'wp-sell-services' ),
				'route'       => 'POST buyer-requests/{request_id}/proposals/{proposal_id}/reject',
				'input'       => array( 'reason' => $text( __( 'Optional reason for the vendor.', 'wp-sell-services' ) ) ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			'wpss/list-my-proposals'           => array(
				'label'       => __( 'List my proposals', 'wp-sell-services' ),
				'description' => __( 'Vendor: the proposals you have sent.', 'wp-sell-services' ),
				'route'       => 'GET proposals',
				'input'       => array(
					'status' => array(
						'type' => 'string',
						'enum' => array( 'pending', 'accepted', 'rejected', 'withdrawn' ),
					),
				) + $page,
				'who'         => 'member',
				'kind'        => 'read',
			),
			// Messages.
			'wpss/list-conversations'          => array(
				'label'       => __( 'List conversations', 'wp-sell-services' ),
				'description' => __( 'Your conversations with buyers and vendors.', 'wp-sell-services' ),
				'route'       => 'GET conversations',
				'input'       => $page,
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/list-conversation-messages'  => array(
				'label'       => __( 'Read a conversation', 'wp-sell-services' ),
				'description' => __( 'The messages in one conversation.', 'wp-sell-services' ),
				'route'       => 'GET conversations/{conversation_id}/messages',
				'input'       => $page,
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/reply-to-conversation'       => array(
				'label'       => __( 'Reply in a conversation', 'wp-sell-services' ),
				'description' => __( 'Send a message in a conversation.', 'wp-sell-services' ),
				'route'       => 'POST conversations/{conversation_id}/messages',
				'input'       => array( 'content' => $text( __( 'The message.', 'wp-sell-services' ) ) ),
				'required'    => array( 'content' ),
				'who'         => 'member',
				'kind'        => 'write',
			),
			// Notifications.
			'wpss/mark-notification-read'      => array(
				'label'       => __( 'Mark a notification read', 'wp-sell-services' ),
				'description' => __( 'Mark one notification as read.', 'wp-sell-services' ),
				'route'       => 'POST notifications/{notification_id}/read',
				'who'         => 'member',
				'kind'        => 'write',
				'idempotent'  => true,
			),
			'wpss/mark-all-notifications-read' => array(
				'label'       => __( 'Mark all notifications read', 'wp-sell-services' ),
				'description' => __( 'Mark every notification as read.', 'wp-sell-services' ),
				'route'       => 'POST notifications/read-all',
				'who'         => 'member',
				'kind'        => 'write',
				'idempotent'  => true,
			),
			// Vendor.
			'wpss/list-earnings-history'       => array(
				'label'       => __( 'List earnings history', 'wp-sell-services' ),
				'description' => __( 'Vendor: earnings over time.', 'wp-sell-services' ),
				'route'       => 'GET earnings/history',
				'input'       => array(
					'period' => array(
						'type' => 'string',
						'enum' => array( 'day', 'week', 'month', 'year' ),
					),
				) + $page,
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/list-withdrawals'            => array(
				'label'       => __( 'List withdrawals', 'wp-sell-services' ),
				'description' => __( 'Vendor: your withdrawal requests and where each stands.', 'wp-sell-services' ),
				'route'       => 'GET withdrawals',
				'input'       => array(
					'status' => array(
						'type' => 'string',
						'enum' => array( 'pending', 'approved', 'completed', 'rejected', 'cancelled' ),
					),
				) + $page,
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/get-vendor-profile'          => array(
				'label'       => __( 'Get my vendor profile', 'wp-sell-services' ),
				'description' => __( 'Vendor: your public profile and settings.', 'wp-sell-services' ),
				'route'       => 'GET vendors/me',
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/get-seller-level'            => array(
				'label'       => __( 'Get my seller level', 'wp-sell-services' ),
				'description' => __( 'Vendor: your level and progress to the next one.', 'wp-sell-services' ),
				'route'       => 'GET vendors/me/level',
				'who'         => 'member',
				'kind'        => 'read',
			),
			'wpss/set-vacation-mode'           => array(
				'label'       => __( 'Set vacation mode', 'wp-sell-services' ),
				'description' => __( 'Vendor: stop or resume taking new orders.', 'wp-sell-services' ),
				'route'       => 'POST vendors/me/vacation',
				'input'       => array(
					'enabled'     => array( 'type' => 'boolean' ),
					'message'     => $text( __( 'Shown to buyers while away.', 'wp-sell-services' ) ),
					'return_date' => $text( __( 'Date you are back, YYYY-MM-DD.', 'wp-sell-services' ) ),
				),
				'required'    => array( 'enabled' ),
				'who'         => 'member',
				'kind'        => 'write',
				'idempotent'  => true,
			),
			// Site owner.
			'wpss/list-pending-services'       => array(
				'label'       => __( 'List services awaiting review', 'wp-sell-services' ),
				'description' => __( 'Admin: services waiting for approval.', 'wp-sell-services' ),
				'route'       => 'GET moderation/pending',
				'input'       => $page,
				'who'         => 'admin',
				'kind'        => 'read',
			),
			'wpss/approve-service'             => array(
				'label'       => __( 'Approve a service', 'wp-sell-services' ),
				'description' => __( 'Admin: publish a service waiting for approval.', 'wp-sell-services' ),
				'route'       => 'POST moderation/{service_id}/approve',
				'input'       => array( 'notes' => $text( __( 'Optional note to the vendor.', 'wp-sell-services' ) ) ),
				'who'         => 'admin',
				'kind'        => 'write',
			),
			'wpss/reject-service'              => array(
				'label'       => __( 'Reject a service', 'wp-sell-services' ),
				'description' => __( 'Admin: send a service back to its vendor with the reason.', 'wp-sell-services' ),
				'route'       => 'POST moderation/{service_id}/reject',
				'input'       => array( 'reason' => $text( __( 'What the vendor must change.', 'wp-sell-services' ) ) ),
				'required'    => array( 'reason' ),
				'who'         => 'admin',
				'kind'        => 'write',
			),
			'wpss/get-tax-report'              => array(
				'label'       => __( 'Get the tax report', 'wp-sell-services' ),
				'description' => __( 'Admin: tax collected between two dates.', 'wp-sell-services' ),
				'route'       => 'GET orders/tax-report',
				'input'       => array(
					'first' => $text( __( 'First day, YYYY-MM-DD.', 'wp-sell-services' ) ),
					'last'  => $text( __( 'Last day, YYYY-MM-DD.', 'wp-sell-services' ) ),
				),
				'required'    => array( 'first', 'last' ),
				'who'         => 'admin',
				'kind'        => 'read',
			),
		);
	}

	/**
	 * Register the browse-services ability.
	 *
	 * @return void
	 */
	private function register_browse_services(): void {
		wp_register_ability(
			'wpss/browse-services',
			array(
				'label'               => __( 'Browse services', 'wp-sell-services' ),
				'description'         => __( 'Search and browse services by category, price, rating, and delivery time.', 'wp-sell-services' ),
				'category'            => 'wpss-marketplace',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'search'    => array(
							'type'        => 'string',
							'description' => __( 'Search term to filter services.', 'wp-sell-services' ),
						),
						'category'  => array(
							'type'        => 'integer',
							'description' => __( 'Category ID to filter by.', 'wp-sell-services' ),
						),
						'min_price' => array(
							'type'        => 'number',
							'description' => __( 'Minimum price filter.', 'wp-sell-services' ),
						),
						'max_price' => array(
							'type'        => 'number',
							'description' => __( 'Maximum price filter.', 'wp-sell-services' ),
						),
						'sort_by'   => array(
							'type'        => 'string',
							'enum'        => array( 'newest', 'price_low', 'price_high', 'rating', 'popular' ),
							'description' => __( 'Sort order for results.', 'wp-sell-services' ),
						),
						'page'      => array(
							'type'        => 'integer',
							'description' => __( 'Page number for pagination.', 'wp-sell-services' ),
							'minimum'     => 1,
						),
						'per_page'  => array(
							'type'        => 'integer',
							'description' => __( 'Number of results per page.', 'wp-sell-services' ),
							'minimum'     => 1,
							'maximum'     => 50,
						),
					),
					'additionalProperties' => false,
					// Called with no input at all, core validates this default instead of null.
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'Paginated list of services with metadata.', 'wp-sell-services' ),
					'properties'  => array(
						'services'    => array(
							'type'  => 'array',
							'items' => array(
								'type' => 'object',
							),
						),
						'total'       => array(
							'type' => 'integer',
						),
						'total_pages' => array(
							'type' => 'integer',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_browse_services' ),
				'permission_callback' => static function (): bool {
					return true;
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the view-service ability.
	 *
	 * @return void
	 */
	private function register_view_service(): void {
		wp_register_ability(
			'wpss/view-service',
			array(
				'label'               => __( 'View service', 'wp-sell-services' ),
				'description'         => __( 'Get detailed service information including packages, reviews, and vendor profile.', 'wp-sell-services' ),
				'category'            => 'wpss-marketplace',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'id' ),
					'properties'           => array(
						'id' => array(
							'type'        => 'integer',
							'description' => __( 'The service ID to retrieve.', 'wp-sell-services' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'Full service details with packages, reviews, and vendor info.', 'wp-sell-services' ),
				),
				'execute_callback'    => array( $this, 'execute_view_service' ),
				'permission_callback' => static function (): bool {
					return true;
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the create-service ability.
	 *
	 * @return void
	 */
	private function register_create_service(): void {
		wp_register_ability(
			'wpss/create-service',
			array(
				'label'               => __( 'Create service', 'wp-sell-services' ),
				'description'         => __( 'Create a new service listing with packages, pricing, and delivery time. Requires vendor role.', 'wp-sell-services' ),
				'category'            => 'wpss-marketplace',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'title', 'description', 'category', 'packages' ),
					'properties'           => array(
						'title'       => array(
							'type'        => 'string',
							'description' => __( 'Service title.', 'wp-sell-services' ),
						),
						'description' => array(
							'type'        => 'string',
							'description' => __( 'Full service description.', 'wp-sell-services' ),
						),
						'category'    => array(
							'type'        => 'integer',
							'description' => __( 'Service category ID.', 'wp-sell-services' ),
						),
						'packages'    => array(
							'type'        => 'array',
							'description' => __( 'Service packages with pricing and delivery time.', 'wp-sell-services' ),
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'name'          => array( 'type' => 'string' ),
									'description'   => array( 'type' => 'string' ),
									'price'         => array( 'type' => 'number' ),
									'delivery_days' => array( 'type' => 'integer' ),
									'revisions'     => array( 'type' => 'integer' ),
									'express_price' => array(
										'type'        => 'number',
										'description' => __( 'Optional Express delivery price; 0 means not offered.', 'wp-sell-services' ),
									),
									'express_days'  => array(
										'type'        => 'integer',
										'description' => __( 'Express delivery time in days; replaces delivery_days and must be shorter.', 'wp-sell-services' ),
									),
								),
							),
						),
						'tags'        => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => __( 'Service tags', 'wp-sell-services' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The created service object.', 'wp-sell-services' ),
					'properties'  => array(
						'id'     => array( 'type' => 'integer' ),
						'status' => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_create_service' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'wpss_manage_services' );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the send-message ability.
	 *
	 * @return void
	 */
	private function register_send_message(): void {
		wp_register_ability(
			'wpss/send-message',
			array(
				'label'               => __( 'Send message', 'wp-sell-services' ),
				'description'         => __( 'Send a message in an order conversation.', 'wp-sell-services' ),
				'category'            => 'wpss-marketplace',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'order_id', 'message' ),
					'properties'           => array(
						'order_id' => array(
							'type'        => 'integer',
							'description' => __( 'The order ID to send a message in.', 'wp-sell-services' ),
						),
						'message'  => array(
							'type'        => 'string',
							'description' => __( 'The message content.', 'wp-sell-services' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The sent message object.', 'wp-sell-services' ),
					'properties'  => array(
						'id'      => array( 'type' => 'integer' ),
						'sent_at' => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_send_message' ),
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the view-earnings ability.
	 *
	 * @return void
	 */
	private function register_view_earnings(): void {
		wp_register_ability(
			'wpss/view-earnings',
			array(
				'label'               => __( 'View earnings', 'wp-sell-services' ),
				'description'         => __( 'Check earnings summary, available balance, and withdrawal history. Requires vendor role.', 'wp-sell-services' ),
				'category'            => 'wpss-marketplace',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => new \stdClass(),
					'additionalProperties' => false,
					// Called with no input at all, core validates this default instead of null.
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'Earnings summary with totals and withdrawal history.', 'wp-sell-services' ),
					'properties'  => array(
						'total_earned'       => array( 'type' => 'number' ),
						'available_balance'  => array( 'type' => 'number' ),
						'pending_clearance'  => array( 'type' => 'number' ),
						'total_withdrawn'    => array( 'type' => 'number' ),
						'recent_withdrawals' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_view_earnings' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'wpss_manage_services' ) || wpss_suspended_vendor_money_access();
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the request-withdrawal ability.
	 *
	 * @return void
	 */
	private function register_request_withdrawal(): void {
		wp_register_ability(
			'wpss/request-withdrawal',
			array(
				'label'               => __( 'Request withdrawal', 'wp-sell-services' ),
				'description'         => __( 'Request a withdrawal of available earnings. Requires vendor role.', 'wp-sell-services' ),
				'category'            => 'wpss-marketplace',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'amount', 'method' ),
					'properties'           => array(
						'amount' => array(
							'type'        => 'number',
							'description' => __( 'Amount to withdraw.', 'wp-sell-services' ),
							'minimum'     => 0.01,
						),
						'method' => array(
							'type'        => 'string',
							'description' => __( 'Preferred withdrawal method.', 'wp-sell-services' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'Withdrawal request confirmation.', 'wp-sell-services' ),
					'properties'  => array(
						'id'     => array( 'type' => 'integer' ),
						'status' => array( 'type' => 'string' ),
						'amount' => array( 'type' => 'number' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_request_withdrawal' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'wpss_manage_services' ) || wpss_suspended_vendor_money_access();
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the post-buyer-request ability.
	 *
	 * @return void
	 */
	private function register_post_buyer_request(): void {
		wp_register_ability(
			'wpss/post-buyer-request',
			array(
				'label'               => __( 'Post buyer request', 'wp-sell-services' ),
				'description'         => __( 'Post a buyer request for vendors to bid on with proposals.', 'wp-sell-services' ),
				'category'            => 'wpss-marketplace',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'title', 'description', 'budget' ),
					'properties'           => array(
						'title'       => array(
							'type'        => 'string',
							'description' => __( 'Request title.', 'wp-sell-services' ),
						),
						'description' => array(
							'type'        => 'string',
							'description' => __( 'Detailed description of what you need.', 'wp-sell-services' ),
						),
						'budget'      => array(
							'type'        => 'number',
							'description' => __( 'Maximum budget', 'wp-sell-services' ),
						),
						'category'    => array(
							'type'        => 'integer',
							'description' => __( 'Service category ID.', 'wp-sell-services' ),
						),
						'deadline'    => array(
							'type'        => 'string',
							'format'      => 'date',
							'description' => __( 'Desired completion date (YYYY-MM-DD).', 'wp-sell-services' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The created buyer request.', 'wp-sell-services' ),
					'properties'  => array(
						'id'     => array( 'type' => 'integer' ),
						'status' => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_post_buyer_request' ),
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the submit-proposal ability.
	 *
	 * @return void
	 */
	private function register_submit_proposal(): void {
		wp_register_ability(
			'wpss/submit-proposal',
			array(
				'label'               => __( 'Submit proposal', 'wp-sell-services' ),
				'description'         => __( 'Submit a proposal for a buyer request. Requires vendor role.', 'wp-sell-services' ),
				'category'            => 'wpss-marketplace',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'request_id', 'price', 'delivery_days', 'cover_letter' ),
					'properties'           => array(
						'request_id'    => array(
							'type'        => 'integer',
							'description' => __( 'The buyer request ID to submit a proposal for.', 'wp-sell-services' ),
						),
						'price'         => array(
							'type'        => 'number',
							'description' => __( 'Proposed price', 'wp-sell-services' ),
						),
						'delivery_days' => array(
							'type'        => 'integer',
							'description' => __( 'Proposed delivery time in days.', 'wp-sell-services' ),
						),
						'cover_letter'  => array(
							'type'        => 'string',
							'description' => __( 'Cover letter explaining your proposal.', 'wp-sell-services' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The submitted proposal.', 'wp-sell-services' ),
					'properties'  => array(
						'id'     => array( 'type' => 'integer' ),
						'status' => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_submit_proposal' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'wpss_respond_to_requests' );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the leave-review ability.
	 *
	 * @return void
	 */
	private function register_leave_review(): void {
		wp_register_ability(
			'wpss/leave-review',
			array(
				'label'               => __( 'Leave review', 'wp-sell-services' ),
				'description'         => __( 'Leave a review for a completed order.', 'wp-sell-services' ),
				'category'            => 'wpss-marketplace',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'order_id', 'rating', 'comment' ),
					'properties'           => array(
						'order_id' => array(
							'type'        => 'integer',
							'description' => __( 'The completed order ID to review.', 'wp-sell-services' ),
						),
						'rating'   => array(
							'type'        => 'integer',
							'description' => __( 'Rating from 1 to 5.', 'wp-sell-services' ),
							'minimum'     => 1,
							'maximum'     => 5,
						),
						'comment'  => array(
							'type'        => 'string',
							'description' => __( 'Review comment text.', 'wp-sell-services' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'The created review.', 'wp-sell-services' ),
					'properties'  => array(
						'id'     => array( 'type' => 'integer' ),
						'rating' => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_leave_review' ),
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the view-notifications ability.
	 *
	 * @return void
	 */
	private function register_view_notifications(): void {
		wp_register_ability(
			'wpss/view-notifications',
			array(
				'label'               => __( 'View notifications', 'wp-sell-services' ),
				'description'         => __( 'Check unread marketplace notifications.', 'wp-sell-services' ),
				'category'            => 'wpss-marketplace',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'unread_only' => array(
							'type'        => 'boolean',
							'description' => __( 'Only return unread notifications.', 'wp-sell-services' ),
						),
						'page'        => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'per_page'    => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
						),
					),
					'additionalProperties' => false,
					// Called with no input at all, core validates this default instead of null.
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'List of notifications with unread count.', 'wp-sell-services' ),
					'properties'  => array(
						'notifications' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'unread_count'  => array( 'type' => 'integer' ),
						'total'         => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_view_notifications' ),
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the manage-favorites ability.
	 *
	 * @return void
	 */
	private function register_manage_favorites(): void {
		wp_register_ability(
			'wpss/manage-favorites',
			array(
				'label'               => __( 'Manage favorites', 'wp-sell-services' ),
				'description'         => __( 'Add or remove services from your favorites list.', 'wp-sell-services' ),
				'category'            => 'wpss-marketplace',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'action' ),
					'properties'           => array(
						'action'     => array(
							'type'        => 'string',
							'enum'        => array( 'add', 'remove', 'list' ),
							'description' => __( 'Whether to add, remove, or list favorites.', 'wp-sell-services' ),
						),
						'service_id' => array(
							'type'        => 'integer',
							'description' => __( 'The service ID to add or remove.', 'wp-sell-services' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'Favorite action result or favorites list.', 'wp-sell-services' ),
				),
				'execute_callback'    => array( $this, 'execute_manage_favorites' ),
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	// -------------------------------------------------------------------------
	// Execute callbacks — delegate to REST API internal dispatch.
	// -------------------------------------------------------------------------

	/**
	 * Execute browse-services ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error
	 */
	public function execute_browse_services( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		$request = new \WP_REST_Request( 'GET', '/' . self::API_NAMESPACE . '/services' );
		// Leave out filters the caller did not give: the price params are numbers and refuse ''.
		$filters = array_filter(
			array(
				'search'    => $input['search'] ?? null,
				'category'  => $input['category'] ?? null,
				'min_price' => $input['min_price'] ?? null,
				'max_price' => $input['max_price'] ?? null,
			),
			static fn( $value ): bool => null !== $value && '' !== $value
		);
		$request->set_query_params(
			$filters + array(
				// REST reads orderby/order, not sort_by: translate the ability's names.
				'orderby'   => array(
					'price_low'  => 'price',
					'price_high' => 'price',
					'rating'     => 'rating',
					'popular'    => 'popular',
				)[ $input['sort_by'] ?? 'newest' ] ?? 'date',
				'order'     => 'price_low' === ( $input['sort_by'] ?? '' ) ? 'ASC' : 'DESC',
				'page'      => $input['page'] ?? 1,
				'per_page'  => $input['per_page'] ?? 10,
			)
		);

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response->get_data();
	}

	/**
	 * Execute view-service ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error
	 */
	public function execute_view_service( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		if ( empty( $input['id'] ) ) {
			return new \WP_Error( 'missing_id', __( 'Service ID is required.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$request  = new \WP_REST_Request( 'GET', '/' . self::API_NAMESPACE . '/services/' . (int) $input['id'] );
		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response->get_data();
	}

	/**
	 * Execute create-service ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error
	 */
	public function execute_create_service( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		$request = new \WP_REST_Request( 'POST', '/' . self::API_NAMESPACE . '/services' );
		// The route reads a categories list; the ability takes one category.
		if ( isset( $input['category'] ) ) {
			$input['categories'] = array( (int) $input['category'] );
			unset( $input['category'] );
		}
		$request->set_body_params( $input );

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response->get_data();
	}

	/**
	 * Execute send-message ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error
	 */
	public function execute_send_message( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		if ( empty( $input['order_id'] ) || empty( $input['message'] ) ) {
			return new \WP_Error( 'missing_params', __( 'Order ID and message are required.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$request = new \WP_REST_Request( 'POST', '/' . self::API_NAMESPACE . '/orders/' . (int) $input['order_id'] . '/messages' );
		$request->set_body_params( array( 'message' => $input['message'] ) );

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response->get_data();
	}

	/**
	 * Execute view-earnings ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error
	 */
	public function execute_view_earnings( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		// The summary is all-time: the route takes no period.
		$request = new \WP_REST_Request( 'GET', '/' . self::API_NAMESPACE . '/earnings/summary' );

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response->get_data();
	}

	/**
	 * Execute request-withdrawal ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error
	 */
	public function execute_request_withdrawal( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		if ( empty( $input['amount'] ) ) {
			return new \WP_Error( 'missing_amount', __( 'Withdrawal amount is required.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$request = new \WP_REST_Request( 'POST', '/' . self::API_NAMESPACE . '/withdrawals' );
		$request->set_body_params(
			array(
				'amount' => $input['amount'],
				'method' => (string) ( $input['method'] ?? '' ),
			)
		);

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response->get_data();
	}

	/**
	 * Execute post-buyer-request ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error
	 */
	public function execute_post_buyer_request( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		$request = new \WP_REST_Request( 'POST', '/' . self::API_NAMESPACE . '/buyer-requests' );
		// The route takes a budget range; the ability's single budget is a fixed price.
		if ( isset( $input['budget'] ) ) {
			$input['budget_min'] = (float) $input['budget'];
			$input['budget_max'] = (float) $input['budget'];
			unset( $input['budget'] );
		}
		$request->set_body_params( $input );

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response->get_data();
	}

	/**
	 * Execute submit-proposal ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error
	 */
	public function execute_submit_proposal( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		if ( empty( $input['request_id'] ) ) {
			return new \WP_Error( 'missing_request_id', __( 'Buyer request ID is required.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$request = new \WP_REST_Request( 'POST', '/' . self::API_NAMESPACE . '/buyer-requests/' . (int) $input['request_id'] . '/proposals' );
		$request->set_body_params(
			array(
				'price'         => $input['price'] ?? 0,
				'delivery_days' => $input['delivery_days'] ?? 0,
				'cover_letter'  => $input['cover_letter'] ?? '',
			)
		);

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response->get_data();
	}

	/**
	 * Execute leave-review ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error
	 */
	public function execute_leave_review( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		if ( empty( $input['order_id'] ) || empty( $input['rating'] ) ) {
			return new \WP_Error( 'missing_params', __( 'Order ID and rating are required.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$request = new \WP_REST_Request( 'POST', '/' . self::API_NAMESPACE . '/orders/' . (int) $input['order_id'] . '/review' );
		$request->set_body_params(
			array(
				'rating' => $input['rating'],
				'review' => $input['comment'] ?? '',
			)
		);

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response->get_data();
	}

	/**
	 * Execute view-notifications ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error
	 */
	public function execute_view_notifications( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		$request = new \WP_REST_Request( 'GET', '/' . self::API_NAMESPACE . '/notifications' );
		$request->set_query_params(
			array(
				'page'     => $input['page'] ?? 1,
				'per_page' => $input['per_page'] ?? 10,
			) + ( empty( $input['unread_only'] ) ? array() : array( 'is_read' => false ) )
		);

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response->get_data();
	}

	/**
	 * Execute manage-favorites ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error
	 */
	public function execute_manage_favorites( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$action = $input['action'] ?? 'list';

		if ( 'list' === $action ) {
			$request = new \WP_REST_Request( 'GET', '/' . self::API_NAMESPACE . '/favorites' );
		} elseif ( 'add' === $action ) {
			if ( empty( $input['service_id'] ) ) {
				return new \WP_Error( 'missing_service_id', __( 'Service ID is required.', 'wp-sell-services' ), array( 'status' => 400 ) );
			}
			$request = new \WP_REST_Request( 'POST', '/' . self::API_NAMESPACE . '/favorites/' . (int) $input['service_id'] );
		} elseif ( 'remove' === $action ) {
			if ( empty( $input['service_id'] ) ) {
				return new \WP_Error( 'missing_service_id', __( 'Service ID is required.', 'wp-sell-services' ), array( 'status' => 400 ) );
			}
			$request = new \WP_REST_Request( 'DELETE', '/' . self::API_NAMESPACE . '/favorites/' . (int) $input['service_id'] );
		} else {
			return new \WP_Error( 'invalid_action', __( 'Invalid action. Use add, remove, or list.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response->get_data();
	}
}
