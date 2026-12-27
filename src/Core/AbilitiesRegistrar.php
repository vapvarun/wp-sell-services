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

	/** The one ability category. */
	public const CATEGORY = 'wpss';

	/** Who can run an ability. */
	public const CAPABILITY = 'manage_options';

	/** Main fields of the records several abilities return. See register(). */
	private const ORDER   = 'id:integer order_number:string service_id:integer? service_title:string? vendor_id:integer vendor_name:string? customer_id:integer customer_name:string? status:string status_label:string total:number currency:string due_date:string? created_at:string? available_actions:array';
	private const DISPUTE = 'id:integer number:string order_id:integer reason:string? status:string status_label:string initiated_by:object? created_at:string? updated_at:string?';
	private const REQUEST = 'id:integer title:string description:string? status:string budget_min:number? budget_max:number? currency:string deadline:string? proposal_count:integer author:object? created_at:string?';
	private const SERVICE = 'id:integer title:string slug:string excerpt:string? status:string paused:boolean link:string? vendor:object? pricing:object? delivery:object? categories:array tags:array rating:object? created_at:string? updated_at:string?';
	private const VENDOR  = 'id:integer display_name:string username:string tagline:string? country:string? rating_average:number rating_count:integer completed_orders:integer member_since:string? is_verified:boolean';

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
	 * Register the one category. Pro adds to it.
	 *
	 * @return void
	 */
	public function register_categories(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Service marketplace', 'wp-sell-services' ),
				'description' => __( 'Set up and manage your service marketplace: settings, services, orders, vendors and disputes.', 'wp-sell-services' ),
			)
		);
	}

	/**
	 * Register all marketplace abilities.
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		SiteAbilities::register();
		foreach ( $this->route_abilities() as $name => $spec ) {
			self::register_route_ability( $name, $spec );
		}
	}

	/**
	 * Register an ability: the one door for Free and Pro.
	 *
	 * Administrators only. Members and visitors use the screens and the REST API
	 * (docs/standards/abilities.md). A change takes dry_run, and confirm when it cannot be undone.
	 *
	 * @since 2.1.1
	 *
	 * @param string               $name Ability name, e.g. 'wpss/start-order'.
	 * @param array<string, mixed> $spec {
	 *     What the ability is.
	 *
	 *     @type string       $label       Label.
	 *     @type string       $description What it does, for an agent.
	 *     @type array        $input       JSON schema properties.
	 *     @type array        $required    Required input keys.
	 *     @type string|array $output      Main fields of the answer: 'id:integer note:string?', where ? may be null, or JSON schema properties.
	 *     @type bool         $list        The answer is a list of those. A paged input implies it.
	 *     @type string       $kind        'read', 'write' or 'destructive'.
	 *     @type bool         $idempotent  For a write that is safe to repeat.
	 *     @type bool         $open_world  It can call a service outside the site.
	 *     @type bool         $confirm     It cannot be undone, so the caller must send confirm: true.
	 *     @type callable     $run         Given the input, does the work. On a dry_run it only checks.
	 *     @type string       $route       Meta: the REST route it is.
	 * }
	 * @return void
	 */
	public static function register( string $name, array $spec ): void {
		$read       = 'read' === $spec['kind'];
		$confirm    = ! empty( $spec['confirm'] );
		$properties = (array) ( $spec['input'] ?? array() );
		$output     = is_array( $spec['output'] ?? '' ) ? $spec['output'] : self::fields( (string) ( $spec['output'] ?? '' ) );
		$list       = ! empty( $spec['list'] ) || isset( $properties['per_page'] );

		if ( ! $read ) {
			$properties['dry_run'] = array(
				'type'        => 'boolean',
				'description' => __( 'Only check the input and say whether it would be accepted. Nothing is changed.', 'wp-sell-services' ),
			);
			$output['dry_run']     = array( 'type' => 'boolean' );
			if ( $confirm ) {
				$properties['confirm'] = array(
					'type'        => 'boolean',
					'description' => __( 'Must be true: this cannot be undone. Ask the owner first.', 'wp-sell-services' ),
				);
			}
		}

		$input = array(
			'type'                 => 'object',
			'additionalProperties' => false,
		);
		if ( $properties ) {
			$input['properties'] = $properties;
		}
		if ( ! empty( $spec['required'] ) ) {
			$input['required'] = $spec['required'];
		} else {
			// Called with no input at all, core validates this default instead of null.
			$input['default'] = array();
		}

		$item = array( 'type' => 'object' ) + ( $output ? array( 'properties' => $output ) : array() );

		/**
		 * Filter whether AI tools and the REST API can see an ability. Only administrators can run it either way.
		 *
		 * @since 2.1.1
		 *
		 * @param bool   $public Default true.
		 * @param string $name   Ability name.
		 */
		$public = (bool) apply_filters( 'wpss_ability_public', true, $name );

		$ability = array(
			'label'               => $spec['label'],
			'description'         => $spec['description'],
			'category'            => self::CATEGORY,
			'input_schema'        => $input,
			// A list says so, or core's run endpoint sends an empty one as {} (QA 10618432637).
			'output_schema'       => $list ? array(
				'type'  => 'array',
				'items' => $item,
			) : $item,
			'execute_callback'    => static function ( $given = array() ) use ( $spec, $input, $confirm ) {
				// A GET run carries its input as text: "false" is not true.
				$given = (array) rest_sanitize_value_from_schema( (array) $given, $input );
				if ( $confirm && empty( $given['confirm'] ) && empty( $given['dry_run'] ) ) {
					return new \WP_Error( 'wpss_confirm_required', __( 'This cannot be undone. Ask the owner, then send confirm: true.', 'wp-sell-services' ), array( 'status' => 400 ) );
				}
				return ( $spec['run'] )( $given );
			},
			'permission_callback' => static fn(): bool => current_user_can( self::CAPABILITY ),
			'meta'                => array(
				'annotations'  => array(
					'readonly'    => $read,
					'destructive' => 'destructive' === $spec['kind'],
					'idempotent'  => $read || ! empty( $spec['idempotent'] ),
					'open_world'  => ! empty( $spec['open_world'] ),
				),
				'public'       => $public,
				'show_in_rest' => $public,
				'mcp'          => array( 'public' => $public ),
			) + ( isset( $spec['route'] ) ? array( 'wpss_route' => $spec['route'] ) : array() ),
		);
		if ( is_wp_version_compatible( '7.2' ) ) {
			$ability['required_capabilities'] = array( self::CAPABILITY );
		}

		wp_register_ability( $name, $ability );
	}

	/**
	 * JSON schema properties from 'id:integer note:string?', where ? may be null.
	 *
	 * @since 2.1.1
	 *
	 * @param string $list Fields.
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields( string $list ): array {
		$out = array();
		foreach ( array_filter( explode( ' ', $list ) ) as $field ) {
			list( $name, $type ) = explode( ':', $field );
			$out[ $name ]        = array( 'type' => str_ends_with( $type, '?' ) ? array( rtrim( $type, '?' ), 'null' ) : $type );
		}
		return $out;
	}

	/**
	 * Register an ability that is one REST route: the route does the work and enforces its own rules.
	 *
	 * One outcome per ability, so readonly/destructive can be honest and each input can be required where
	 * the route requires it. Pro registers its own through this too, so there is one dispatcher.
	 *
	 * Keys of $spec besides register()'s own:
	 * - string   route  Verb and wpss/v1 path, ids as {placeholders}: 'POST orders/{order_id}/start'. A placeholder
	 *                   is always a required input.
	 * - array    fixed  Params always sent, e.g. array( 'status' => 'closed' ).
	 * - callable map    Renames the ability's input to the route's params.
	 * - string[] hide   Fields of each row that stay out of the answer.
	 *
	 * @since 2.1.0
	 *
	 * @param string               $name Ability name.
	 * @param array<string, mixed> $spec As register(), without $run, plus the keys above.
	 * @return void
	 */
	public static function register_route_ability( string $name, array $spec ): void {
		preg_match_all( '/\{(\w+)\}/', $spec['route'], $ids );
		foreach ( $ids[1] as $id ) {
			$spec['input'][ $id ] = ( $spec['input'][ $id ] ?? array() ) + array(
				'type'    => 'integer',
				'minimum' => 1,
			);
		}
		$spec['required'] = array_values( array_unique( array_merge( $ids[1], (array) ( $spec['required'] ?? array() ) ) ) );
		$spec['run']      = static function ( array $input ) use ( $spec ) {
			$dry_run = ! empty( $input['dry_run'] );
			unset( $input['dry_run'], $input['confirm'] );
			if ( isset( $spec['map'] ) ) {
				$input = ( $spec['map'] )( $input );
			}
			$data = self::dispatch_route( $spec['route'], $input, (array) ( $spec['fixed'] ?? array() ), $dry_run );
			return isset( $spec['hide'] ) && is_array( $data ) ? array_map( static fn( $row ) => array_diff_key( (array) $row, array_flip( $spec['hide'] ) ), $data ) : $data;
		};

		self::register( $name, $spec );
	}

	/**
	 * Send an ability's input to its route: ids fill the path, the rest is the query (GET) or the body.
	 *
	 * @since 2.1.0
	 *
	 * @param string               $route 'VERB path/{id}'.
	 * @param array<string, mixed> $input Validated ability input.
	 * @param array<string, mixed> $fixed Params always sent.
	 * @param bool                 $dry_run Stop once the route has checked the input and permission.
	 * @return mixed|\WP_Error Route data, or the route's error.
	 */
	public static function dispatch_route( string $route, array $input, array $fixed = array(), bool $dry_run = false ) {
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

		// Core asks this filter after it has checked the input and permission, and just before the route runs.
		$stop = static fn( $result, $asked ) => $asked === $request ? new \WP_REST_Response( array( 'dry_run' => true ) ) : $result;
		if ( $dry_run ) {
			add_filter( 'rest_dispatch_request', $stop, 10, 2 );
		}
		$response = rest_do_request( $request );
		remove_filter( 'rest_dispatch_request', $stop );

		return $response->is_error() ? $response->as_error() : $response->get_data();
	}

	/**
	 * The one-outcome abilities: each is one route, and none pays, tips or decides a refund.
	 *
	 * Only what the service lets the site owner do. Milestones, extensions, proposals and messages belong to
	 * the buyer and the vendor: an administrator can read them and is refused the rest.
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
				'description' => __( 'Orders on the marketplace, newest first, or only those in one status.', 'wp-sell-services' ),
				'route'       => 'GET orders',
				'fixed'       => array( 'role' => 'all' ),
				'input'       => array(
					'status' => $text( __( 'Only orders in this status.', 'wp-sell-services' ) ),
				) + $page,
				'output'      => self::ORDER,
				'kind'        => 'read',
			),
			'wpss/get-order'                   => array(
				'label'       => __( 'Get an order', 'wp-sell-services' ),
				'description' => __( 'One order: its status, what is due, and the actions open to the site owner.', 'wp-sell-services' ),
				'route'       => 'GET orders/{order_id}',
				'output'      => self::ORDER,
				'kind'        => 'read',
			),
			'wpss/start-order'                 => array(
				'label'       => __( 'Start an order', 'wp-sell-services' ),
				'description' => __( 'Start the work on an order for its vendor.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/start',
				'kind'        => 'write',
			),
			'wpss/deliver-order'               => array(
				'label'       => __( 'Deliver an order', 'wp-sell-services' ),
				'description' => __( 'Deliver an order for its vendor, with a note to the buyer.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/deliver',
				'input'       => array( 'message' => $text( __( 'The delivery note.', 'wp-sell-services' ) ) ),
				'required'    => array( 'message' ),
				'kind'        => 'write',
			),
			'wpss/complete-order'              => array(
				'label'       => __( 'Complete an order', 'wp-sell-services' ),
				'description' => __( 'Accept the delivery for the buyer and complete the order. The vendor is then paid and this cannot be undone.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/complete',
				'kind'        => 'destructive',
				'confirm'     => true,
			),
			'wpss/request-order-revision'      => array(
				'label'       => __( 'Ask for a revision', 'wp-sell-services' ),
				'description' => __( 'Send a delivery back to the vendor for the buyer, with what to change.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/revision',
				'input'       => array( 'reason' => $text( __( 'What to change.', 'wp-sell-services' ) ) ),
				'required'    => array( 'reason' ),
				'kind'        => 'write',
			),
			'wpss/cancel-order'                => array(
				'label'       => __( 'Cancel an order', 'wp-sell-services' ),
				'description' => __( 'Cancel an order. The buyer is refunded through the payment method when it allows that. This cannot be undone.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/cancel',
				'input'       => array(
					'reason' => $text( __( 'Why: a key (buyer: changed_mind, found_alternative, taking_too_long, wrong_order, communication_issues; vendor: cannot_complete, scope_changed, buyer_unresponsive, order_mistake; either: other) or your own words.', 'wp-sell-services' ) ),
					'note'   => $text( __( 'More detail for the other side.', 'wp-sell-services' ) ),
				),
				'required'    => array( 'reason' ),
				'kind'        => 'destructive',
				'confirm'     => true,
				'open_world'  => true,
			),
			'wpss/accept-order-cancellation'   => array(
				'label'       => __( 'Agree to cancel an order', 'wp-sell-services' ),
				'description' => __( 'Agree to a cancellation the buyer or the vendor asked for. The buyer is refunded when the payment method allows that. This cannot be undone.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/accept-cancellation',
				'kind'        => 'destructive',
				'confirm'     => true,
				'open_world'  => true,
			),
			'wpss/decline-order-cancellation'  => array(
				'label'       => __( 'Decline a cancellation', 'wp-sell-services' ),
				'description' => __( 'Refuse a cancellation the vendor asked for, so the work goes on. One the buyer asked for is answered by the vendor.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/reject-cancellation',
				'input'       => array( 'reason' => $text( __( 'Why it is declined.', 'wp-sell-services' ) ) ),
				'required'    => array( 'reason' ),
				'kind'        => 'write',
			),
			'wpss/get-order-requirements'      => array(
				'label'       => __( 'Get order requirements', 'wp-sell-services' ),
				'description' => __( 'The questions the vendor needs answered on an order, and any answers given.', 'wp-sell-services' ),
				'route'       => 'GET orders/{order_id}/requirements',
				'output'      => 'template:array submitted:array attachments:array status:string? submitted_at:string?',
				'kind'        => 'read',
			),
			'wpss/submit-order-requirements'   => array(
				'label'       => __( 'Submit order requirements', 'wp-sell-services' ),
				'description' => __( 'Answer the vendor\'s questions for the buyer, so the work can start.', 'wp-sell-services' ),
				'route'       => 'POST orders/{order_id}/requirements',
				'input'       => array(
					'requirements' => array(
						'type'        => 'object',
						'description' => __( 'Answers keyed by question.', 'wp-sell-services' ),
					),
				),
				'required'    => array( 'requirements' ),
				'kind'        => 'write',
			),
			'wpss/list-extensions'             => array(
				'label'       => __( 'List extension requests', 'wp-sell-services' ),
				'description' => __( 'Extra time and money the vendor asked for on an order, and what is due.', 'wp-sell-services' ),
				'route'       => 'GET orders/{order_id}/extensions',
				'kind'        => 'read',
				'list'        => true,
			),
			'wpss/list-milestones'             => array(
				'label'       => __( 'List milestones', 'wp-sell-services' ),
				'description' => __( 'The milestones of an order, with what is paid and what is due.', 'wp-sell-services' ),
				'route'       => 'GET orders/{order_id}/milestones',
				'output'      => 'order_id:integer milestones:array count:integer',
				'kind'        => 'read',
			),
			// Disputes.
			'wpss/list-disputes'               => array(
				'label'       => __( 'List disputes', 'wp-sell-services' ),
				'description' => __( 'Disputes on the marketplace, newest first.', 'wp-sell-services' ),
				'route'       => 'GET disputes',
				'input'       => array(
					'status' => array(
						'type' => 'string',
						'enum' => array( 'open', 'pending_review', 'escalated', 'resolved', 'closed' ),
					),
				) + $page,
				'output'      => self::DISPUTE,
				'kind'        => 'read',
			),
			'wpss/get-dispute'                 => array(
				'label'       => __( 'Get a dispute', 'wp-sell-services' ),
				'description' => __( 'One dispute and where it stands.', 'wp-sell-services' ),
				'route'       => 'GET disputes/{dispute_id}',
				'output'      => self::DISPUTE,
				'kind'        => 'read',
			),
			'wpss/respond-to-dispute'          => array(
				'label'       => __( 'Respond to a dispute', 'wp-sell-services' ),
				'description' => __( 'Add a response to a dispute, as the site owner. Deciding a dispute moves money, so that is done on its admin screen.', 'wp-sell-services' ),
				'route'       => 'POST disputes/{dispute_id}/respond',
				'input'       => array( 'response' => $text( __( 'Your response.', 'wp-sell-services' ) ) ),
				'required'    => array( 'response' ),
				'kind'        => 'write',
			),
			'wpss/cancel-dispute'              => array(
				'label'       => __( 'Withdraw a dispute', 'wp-sell-services' ),
				'description' => __( 'Withdraw a dispute for the member who opened it. This cannot be undone.', 'wp-sell-services' ),
				'route'       => 'POST disputes/{dispute_id}/cancel',
				'input'       => array( 'reason' => $text( __( 'Why it is withdrawn.', 'wp-sell-services' ) ) ),
				'kind'        => 'destructive',
				'confirm'     => true,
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
				'output'      => self::REQUEST,
				'kind'        => 'read',
			),
			'wpss/get-buyer-request'           => array(
				'label'       => __( 'Get a buyer request', 'wp-sell-services' ),
				'description' => __( 'One job a buyer posted.', 'wp-sell-services' ),
				'route'       => 'GET buyer-requests/{request_id}',
				'output'      => self::REQUEST,
				'kind'        => 'read',
			),
			'wpss/close-buyer-request'         => array(
				'label'       => __( 'Close a buyer request', 'wp-sell-services' ),
				'description' => __( 'Stop taking proposals on a job a buyer posted.', 'wp-sell-services' ),
				'route'       => 'PUT buyer-requests/{request_id}',
				'fixed'       => array( 'status' => 'closed' ),
				'kind'        => 'write',
				'idempotent'  => true,
			),
			'wpss/list-request-proposals'      => array(
				'label'       => __( 'List proposals on a request', 'wp-sell-services' ),
				'description' => __( 'Proposals vendors sent for a job.', 'wp-sell-services' ),
				'route'       => 'GET buyer-requests/{request_id}/proposals',
				'input'       => $page,
				'output'      => 'id:integer vendor:object cover_letter:string? price:number currency:string delivery_days:integer? contract_type:string? status:string created_at:string?',
				'kind'        => 'read',
			),
			// Vendors and payouts.
			'wpss/list-vendors'                => array(
				'label'       => __( 'List vendors', 'wp-sell-services' ),
				'description' => __( 'Vendors on the marketplace, with their rating and completed orders.', 'wp-sell-services' ),
				'route'       => 'GET vendors',
				'input'       => array( 'search' => $text( __( 'Words to search for.', 'wp-sell-services' ) ) ) + $page,
				'output'      => self::VENDOR,
				'kind'        => 'read',
			),
			'wpss/get-vendor'                  => array(
				'label'       => __( 'Get a vendor', 'wp-sell-services' ),
				'description' => __( 'One vendor: profile, rating and completed orders.', 'wp-sell-services' ),
				'route'       => 'GET vendors/{vendor_id}',
				'output'      => self::VENDOR,
				'kind'        => 'read',
			),
			'wpss/list-payout-balances'        => array(
				'label'       => __( 'List vendor balances', 'wp-sell-services' ),
				'description' => __( 'What the marketplace owes each vendor: ready to pay, on hold and already paid. Paying a vendor is done on its admin screen.', 'wp-sell-services' ),
				'route'       => 'GET withdrawals/balances',
				'hide'        => array( 'details' ), // Bank and PayPal details.
				'input'       => $page,
				'output'      => 'vendor_id:integer vendor_name:string? available:number on_hold:number requested:number paid:number payout_method:string? currency:string',
				'kind'        => 'read',
			),
			'wpss/list-withdrawals'            => array(
				'label'       => __( 'List withdrawals', 'wp-sell-services' ),
				'description' => __( 'Withdrawal requests of every vendor, and where each stands. Paying one is done on its admin screen.', 'wp-sell-services' ),
				'route'       => 'GET withdrawals',
				'hide'        => array( 'details' ), // Bank and PayPal details.
				'input'       => array(
					'status' => array(
						'type' => 'string',
						'enum' => array( 'pending', 'approved', 'completed', 'rejected', 'cancelled' ),
					),
				) + $page,
				'output'      => 'id:integer vendor_id:integer vendor_name:string? amount:number currency:string method:string? status:string notes:string? processed_at:string? created_at:string?',
				'kind'        => 'read',
			),
			// Moderation and tax.
			'wpss/list-pending-services'       => array(
				'label'       => __( 'List services awaiting review', 'wp-sell-services' ),
				'description' => __( 'Services waiting for approval.', 'wp-sell-services' ),
				'route'       => 'GET moderation/pending',
				'input'       => $page,
				'kind'        => 'read',
			),
			'wpss/approve-service'             => array(
				'label'       => __( 'Approve a service', 'wp-sell-services' ),
				'description' => __( 'Publish a service waiting for approval. Its vendor is told.', 'wp-sell-services' ),
				'route'       => 'POST moderation/{service_id}/approve',
				'input'       => array( 'notes' => $text( __( 'Optional note to the vendor.', 'wp-sell-services' ) ) ),
				'kind'        => 'write',
			),
			'wpss/reject-service'              => array(
				'label'       => __( 'Reject a service', 'wp-sell-services' ),
				'description' => __( 'Send a service back to its vendor with the reason.', 'wp-sell-services' ),
				'route'       => 'POST moderation/{service_id}/reject',
				'input'       => array( 'reason' => $text( __( 'What the vendor must change.', 'wp-sell-services' ) ) ),
				'required'    => array( 'reason' ),
				'kind'        => 'write',
			),
			'wpss/get-tax-report'              => array(
				'label'       => __( 'Get the tax report', 'wp-sell-services' ),
				'description' => __( 'Tax collected between two dates.', 'wp-sell-services' ),
				'route'       => 'GET orders/tax-report',
				'input'       => array(
					'first' => $text( __( 'First day, YYYY-MM-DD.', 'wp-sell-services' ) ),
					'last'  => $text( __( 'Last day, YYYY-MM-DD.', 'wp-sell-services' ) ),
				),
				'required'    => array( 'first', 'last' ),
				'output'      => 'first:string last:string currencies:array',
				'kind'        => 'read',
			),
			// Catalog.
			'wpss/browse-services'             => array(
				'label'       => __( 'Browse services', 'wp-sell-services' ),
				'description' => __( 'Search published services by category, price and rating.', 'wp-sell-services' ),
				'route'       => 'GET services',
				'input'       => array(
					'search'    => $text( __( 'Search term to filter services.', 'wp-sell-services' ) ),
					// The route takes an ID or a slug, as a string; an integer here was refused.
					'category'  => $text( __( 'Category ID or slug to filter by.', 'wp-sell-services' ) ),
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
				) + $page,
				// The route reads orderby/order, not sort_by.
				'map'         => static function ( array $input ): array {
					$sort = (string) ( $input['sort_by'] ?? 'newest' );
					unset( $input['sort_by'] );
					return $input + array(
						'orderby' => array(
							'price_low'  => 'price',
							'price_high' => 'price',
							'rating'     => 'rating',
							'popular'    => 'popular',
						)[ $sort ] ?? 'date',
						'order'   => 'price_low' === $sort ? 'ASC' : 'DESC',
					);
				},
				'output'      => self::SERVICE,
				'kind'        => 'read',
			),
			'wpss/view-service'                => array(
				'label'       => __( 'View service', 'wp-sell-services' ),
				'description' => __( 'One service with its packages, extras, questions and vendor.', 'wp-sell-services' ),
				'route'       => 'GET services/{id}',
				'input'       => array(
					'id' => array( 'description' => __( 'The service ID to retrieve.', 'wp-sell-services' ) ),
				),
				'output'      => self::SERVICE,
				'kind'        => 'read',
			),
			'wpss/create-service'              => array(
				'label'       => __( 'Create service', 'wp-sell-services' ),
				'description' => __( 'Create a service with its packages, prices and delivery times, in the site owner\'s name.', 'wp-sell-services' ),
				'route'       => 'POST services',
				'input'       => array(
					'title'       => $text( __( 'Service title', 'wp-sell-services' ) ),
					'description' => $text( __( 'Full service description.', 'wp-sell-services' ) ),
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
				'required'    => array( 'title', 'description', 'category', 'packages' ),
				// The route reads a categories list; the ability takes one category.
				'map'         => static function ( array $input ): array {
					if ( isset( $input['category'] ) ) {
						$input['categories'] = array( (int) $input['category'] );
						unset( $input['category'] );
					}
					return $input;
				},
				'kind'        => 'write',
			),
		);
	}
}
