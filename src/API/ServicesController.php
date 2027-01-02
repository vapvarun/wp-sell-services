<?php
/**
 * Services REST Controller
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
use WP_Query;
use WPSellServices\Services\ModerationService;
use WPSellServices\Models\Review;

/**
 * REST controller for services.
 *
 * @since 1.0.0
 */
class ServicesController extends RestController {

	/**
	 * Resource type.
	 *
	 * @var string
	 */
	protected $rest_base = 'services';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// GET /services - List all services.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => '__return_true',
					'args'                => $this->get_collection_params(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		// GET /services/grid - Server-rendered services grid for the services
		// block (cards + pagination HTML). Public read; mirrors the legacy
		// wpss_load_services admin-ajax response shape so the block's
		// progressive enhancement (filters / pagination) works without
		// admin-ajax. Rendering stays server-side so the card template's
		// extension hooks + theme overrides are preserved.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/grid',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_grid' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'page'         => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
						'postsPerPage' => array(
							'type'              => 'integer',
							'default'           => 12,
							'minimum'           => 1,
							'maximum'           => 48,
							'sanitize_callback' => 'absint',
						),
						'orderBy'      => array(
							'type'              => 'string',
							'default'           => 'date',
							'sanitize_callback' => 'sanitize_key',
						),
						'order'        => array(
							'type'    => 'string',
							'default' => 'DESC',
							'enum'    => array( 'ASC', 'DESC' ),
						),
						'category'     => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// GET /services/limits - what one service may contain.
		//
		// The app needs these before it can render a create-service screen: how
		// many gallery images the vendor may add, how many packages, add-ons,
		// FAQs and buyer requirements. They were previously reachable only as a
		// template var inside the web wizard, so a client had to discover each
		// ceiling by being rejected. Public read - a limit is not a secret, and
		// the web wizard already prints the same numbers to anyone loading it.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/limits',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_limits' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		// GET /services/{id} - Get single service.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'id' => array(
							'description' => __( 'Service ID.', 'wp-sell-services' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		// POST /services - Create service (vendors only).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE ),
				),
			)
		);

		// PUT/PATCH /services/{id} - Update service.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array_merge(
						$this->get_endpoint_args_for_item_schema( WP_REST_Server::EDITABLE ),
						array(
							'status' => array(
								'description' => __( 'Vendor-controllable publish state.', 'wp-sell-services' ),
								'type'        => 'string',
								'enum'        => array( 'publish', 'draft' ),
							),
							'paused' => array(
								'description' => __( 'Pause (true) or resume (false): the service stays listed but takes no new orders.', 'wp-sell-services' ),
								'type'        => 'boolean',
							),
						)
					),
				),
			)
		);

		// DELETE /services/{id} - Delete service.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
				),
			)
		);

		// GET /services/{id}/packages - Get service packages.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/packages',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_packages' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		// GET /services/{id}/quote - What a selection costs, priced by the server.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/quote',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_quote' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'package'  => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'quantity' => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'maximum'           => 10,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// GET /services/{id}/faqs - Get service FAQs.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/faqs',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_faqs' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		// GET /services/{id}/reviews - Get service reviews.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/reviews',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_reviews' ),
					'permission_callback' => '__return_true',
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
							'default'     => 10,
							'minimum'     => 1,
							'maximum'     => 100,
						),
					),
				),
			)
		);

		// GET /services/{id}/addons - List addons.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/addons',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_addons' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		// POST /services/{id}/file - Upload a digital product's file (multipart field `file`); each upload is a new version.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/file',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload_product_file' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
				),
			)
		);

		// POST /services/{id}/addons - Create addon (vendor only).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/addons',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_addon' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $this->addon_args( true ),
				),
			)
		);

		// PUT /services/{id}/addons/{addon_id} - Update addon.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/addons/(?P<addon_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_addon' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $this->addon_args( false ),
				),
			)
		);

		// DELETE /services/{id}/addons/{addon_id} - Delete addon.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/addons/(?P<addon_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_addon' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Get services collection.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$pagination = $this->get_pagination_args( $request );

		$args = array(
			'post_type'      => 'wpss_service',
			'post_status'    => 'publish',
			'posts_per_page' => $pagination['per_page'],
			'offset'         => $pagination['offset'],
			'orderby'        => $request->get_param( 'orderby' ) ?: 'date',
			'order'          => $request->get_param( 'order' ) ?: 'DESC',
		);

		// price / rating / popular are stored numbers, not WP_Query orderby values
		// (they silently fell back to newest-first). One shared sort that also
		// keeps services without the value.
		$sort = (string) $request->get_param( 'orderby' );
		if ( 'price' === $sort ) {
			$sort = self::SORT_ASC === strtoupper( (string) $request->get_param( 'order' ) ) ? 'price_low' : 'price_high';
		}
		if ( isset( wpss_service_meta_sorts()[ $sort ] ) ) {
			$args = wpss_apply_service_sort( $args, $sort );
		}

		// Same catalog rule as the storefront: vendors on vacation are not listed.
		$vacation_vendors = wpss_get_unlisted_seller_ids();
		if ( ! empty( $vacation_vendors ) ) {
			$args['author__not_in'] = $vacation_vendors;
		}

		// Filter by category.
		$category = $request->get_param( 'category' );
		if ( $category ) {
			$args['tax_query'] = array(
				array(
					'taxonomy' => 'wpss_service_category',
					'field'    => is_numeric( $category ) ? 'term_id' : 'slug',
					'terms'    => $category,
				),
			);
		}

		// Filter by vendor.
		$vendor = $request->get_param( 'vendor' );
		if ( $vendor ) {
			$args['author'] = (int) $vendor;
		}

		// Search.
		$search = $request->get_param( 'search' ) ?: $request->get_param( 'q' );
		if ( $search ) {
			$args['s'] = sanitize_text_field( $search );
		}

		// Price range.
		$min_price = $request->get_param( 'min_price' );
		$max_price = $request->get_param( 'max_price' );

		if ( $min_price || $max_price ) {
			$args['meta_query'] = array();

			if ( $min_price ) {
				$args['meta_query'][] = array(
					'key'     => '_wpss_starting_price',
					'value'   => (float) $min_price,
					'compare' => '>=',
					'type'    => 'DECIMAL',
				);
			}

			if ( $max_price ) {
				$args['meta_query'][] = array(
					'key'     => '_wpss_starting_price',
					'value'   => (float) $max_price,
					'compare' => '<=',
					'type'    => 'DECIMAL',
				);
			}
		}

		// Max delivery days filter.
		$max_delivery_days = $request->get_param( 'max_delivery_days' );
		if ( $max_delivery_days ) {
			if ( ! isset( $args['meta_query'] ) ) {
				$args['meta_query'] = array();
			}
			$args['meta_query'][] = array(
				'key'     => '_wpss_fastest_delivery',
				'value'   => (int) $max_delivery_days,
				'compare' => '<=',
				'type'    => 'NUMERIC',
			);
		}

		// Minimum rating filter.
		$min_rating = $request->get_param( 'min_rating' );
		if ( $min_rating ) {
			if ( ! isset( $args['meta_query'] ) ) {
				$args['meta_query'] = array();
			}
			$args['meta_query'][] = array(
				'key'     => '_wpss_rating_average',
				'value'   => (float) $min_rating,
				'compare' => '>=',
				'type'    => 'DECIMAL',
			);
		}

		$type_clause = wpss_service_type_meta_query( (string) $request->get_param( 'service_type' ) );
		if ( $type_clause ) {
			$args['meta_query']   = $args['meta_query'] ?? array();
			$args['meta_query'][] = $type_clause;
		}

		$query    = new WP_Query( $args );
		$services = array();

		foreach ( $query->posts as $post ) {
			$services[] = $this->prepare_item_for_response( $post, $request )->get_data();
		}

		return $this->paginated_response(
			$services,
			$query->found_posts,
			$pagination['page'],
			$pagination['per_page']
		);
	}

	/**
	 * Get the server-rendered services grid (cards + pagination HTML).
	 *
	 * Powers the services block's progressive enhancement (filters /
	 * pagination) over REST instead of admin-ajax. Returns the same
	 * { html, pagination } shape the legacy wpss_load_services handler
	 * produced. Rendering is delegated to wpss_render_services_grid() so the
	 * card template + extension hooks + theme overrides are identical to a
	 * first server-side paint.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_grid( $request ): WP_REST_Response {
		$attributes = array(
			'postsPerPage' => (int) $request->get_param( 'postsPerPage' ),
			'orderBy'      => (string) $request->get_param( 'orderBy' ),
			'order'        => (string) $request->get_param( 'order' ),
			'category'     => (int) $request->get_param( 'category' ),
		);

		// Pagination links should point back at the page the block lives on,
		// not at the REST URL. Use the request Referer when present, falling
		// back to the services archive.
		$referer  = (string) $request->get_header( 'referer' );
		$base_url = ( '' !== $referer ) ? esc_url_raw( $referer ) : get_post_type_archive_link( 'wpss_service' );

		$grid = wpss_render_services_grid( $attributes, (int) $request->get_param( 'page' ), (string) $base_url );

		return new WP_REST_Response(
			array(
				'html'       => $grid['html'],
				'pagination' => $grid['pagination'],
				'total'      => $grid['total'],
				'pages'      => $grid['pages'],
			)
		);
	}

	/**
	 * Get single service.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$service_id = (int) $request->get_param( 'id' );

		if ( ! wpss_can_view_service( $service_id ) ) {
			return $this->service_not_found();
		}

		$service = get_post( $service_id );

		// The detail response is the LIST shape plus the fields a service page
		// needs. Both routes share prepare_item_for_response(), which is exactly
		// why /services/{id} returned a payload byte-identical to a list item:
		// 16 keys either way, nothing a client could not already see.
		//
		// Enriched here rather than inside the shared method on purpose. Adding
		// packages, add-ons and requirements to prepare_item_for_response()
		// would put them on every card in a grid too, undoing the query work in
		// 1.6.0 that took a services grid from 70 queries to 30.
		$response = $this->prepare_item_for_response( $service, $request );
		$response->set_data( array_merge( $response->get_data(), $this->get_detail_fields( $service ) ) );

		return $response;
	}

	/**
	 * Store an uploaded file as the product's new version.
	 *
	 * @since 2.0.0
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload_product_file( $request ) {
		$service_id = (int) $request->get_param( 'id' );
		$file       = $request->get_file_params()['file'] ?? null;

		if ( ! is_array( $file ) || empty( $file['tmp_name'] ) ) {
			return new WP_Error( 'wpss_no_file', __( 'Choose a file to upload.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		// wpss_check_upload() names the reason (type or size); the store refuses the same file for the same reason.
		$refused = wpss_check_upload( $file, 'delivery' );

		if ( $refused ) {
			return new WP_Error( 'wpss_file_refused', $refused->get_error_message(), array( 'status' => 400 ) );
		}

		if ( ! wpss_add_product_file( $service_id, $file ) ) {
			return new WP_Error( 'wpss_file_not_saved', __( 'The file could not be saved. Please try again.', 'wp-sell-services' ), array( 'status' => 500 ) );
		}

		return new WP_REST_Response( wpss_product_file_for_client( $service_id ), 201 );
	}

	/**
	 * Fields that belong on a single service, not on a card in a grid.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_Post $service Service post.
	 * @return array<string, mixed>
	 */
	private function get_detail_fields( \WP_Post $service ): array {
		$service_id = (int) $service->ID;

		// Packages carry the STABLE id introduced in 1.6.0, not the array index.
		// A client that stores an index sends the wrong tier the moment a vendor
		// reorders their packages, which is the bug that release repaired on ten
		// live orders.
		$packages = (array) wpss_get_service_packages( $service_id );

		return array(
			// A digital product's current file, for its seller and for buyers who paid; null for anyone else.
			'product_file'   => wpss_service_type_supports( $service_id, 'file' ) && wpss_can_read_file( 'service', $service_id ) ? wpss_product_file_for_client( $service_id ) : null,
			'content'        => apply_filters( 'the_content', $service->post_content ),
			'packages'       => array_values( $packages ),
			'extras'         => array_values( (array) wpss_get_service_extras( $service_id ) ),
			'requirements'   => array_values( (array) wpss_get_service_requirements( $service_id ) ),
			'faqs'           => wpss_get_service_faqs( $service_id ),
			// The full vendor profile, not the compact actor shape already on the
			// card. A service page shows the seller's tagline, rating and
			// completed orders; without this a client had to make a second call
			// to /vendors/{id} to render the page it just fetched.
			'vendor_profile' => $this->get_vendor_profile( (int) $service->post_author ),
		);
	}

	/**
	 * Public vendor profile for a service detail response.
	 *
	 * @since 1.6.0
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return array<string, mixed>|null
	 */
	private function get_vendor_profile( int $vendor_id ): ?array {
		if ( $vendor_id <= 0 ) {
			return null;
		}

		$profile = wpss_get_vendor( $vendor_id );

		return array(
			'id'               => $vendor_id,
			'tagline'          => $profile ? (string) $profile->title : '',
			'bio'              => wpss_get_vendor_bio( $vendor_id ),
			'country'          => $profile ? (string) $profile->country : '',
			'is_verified'      => $profile ? (bool) $profile->is_verified : false,
			'completed_orders' => $profile ? (int) $profile->orders_completed : 0,
			'rating_average'   => $profile ? (float) $profile->rating : 0.0,
			'rating_count'     => $profile ? (int) $profile->review_count : 0,
			'response_time'    => (string) ( get_user_meta( $vendor_id, '_wpss_vendor_response_time', true ) ?: '' ),
		);
	}

	/**
	 * Resolve requested categories to term IDs.
	 *
	 * Accepts term IDs or slugs, because /categories hands the client both and
	 * nothing said which one to send back. The previous intval() turned every
	 * slug into 0 and assigned nothing at all — the service saved "successfully"
	 * and came back uncategorised, which is the worst of both outcomes.
	 * Unknown terms are dropped rather than created: taxonomy is the site
	 * owner's, and an API that invents categories fills the catalog with
	 * one-off duplicates.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $categories Term IDs or slugs.
	 * @return int[] Term IDs that exist.
	 */
	private function resolve_category_terms( $categories ): array {
		if ( ! is_array( $categories ) ) {
			$categories = ( null === $categories || '' === $categories ) ? array() : array( $categories );
		}

		$term_ids = array();

		foreach ( $categories as $category ) {
			if ( is_numeric( $category ) ) {
				$term = get_term( (int) $category, 'wpss_service_category' );
			} else {
				$term = get_term_by( 'slug', sanitize_title( (string) $category ), 'wpss_service_category' );
			}

			if ( $term instanceof \WP_Term ) {
				$term_ids[] = (int) $term->term_id;
			}
		}

		return array_values( array_unique( $term_ids ) );
	}

	/**
	 * Create service.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		// The web wizard refuses to publish a service without a category, and
		// this endpoint must refuse for the same reason: an uncategorised
		// service is invisible to category browse, so it is published and
		// unfindable at the same time. Letting the app create one produced
		// exactly the "categories are empty, discovery is broken" catalogue
		// the web form was written to prevent.
		$requested_categories = $this->resolve_category_terms( $request->get_param( 'categories' ) );

		if ( empty( $requested_categories ) ) {
			return new WP_Error(
				'wpss_category_required',
				__( 'Select at least one category. A service without one cannot be found by buyers browsing the catalog.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		/*
		 * An app may legitimately save a half-finished service, so status=draft
		 * is honoured on create. It was ignored: a draft request came back 201
		 * published, or 201 pending straight into the owner's review queue with
		 * a 0-character description (Basecamp 10320551446).
		 *
		 * Only draft is vendor-selectable here, the same pair update_item
		 * allows. Anything else is the moderation setting's decision, not the
		 * client's - a client must not be able to skip the review queue.
		 */
		$requested_status = $request->has_param( 'status' )
			? sanitize_key( (string) $request->get_param( 'status' ) )
			: '';

		if ( '' !== $requested_status && ! in_array( $requested_status, array( 'publish', 'draft' ), true ) ) {
			return new WP_Error(
				'invalid_status',
				__( 'Status must be either publish or draft.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		$post_status = 'draft' === $requested_status
			? 'draft'
			: ( ModerationService::requires_review() ? 'pending' : 'publish' );

		/*
		 * Creating a service over REST is the app's version of finishing the
		 * wizard, and it has to clear the same bar. It did not: with moderation
		 * off this endpoint went straight to 'publish', so POST /services with
		 * no packages at all put a live, unbuyable listing in the catalogue,
		 * and with moderation on a 0-character description reached the review
		 * queue (Basecamp 10320551446).
		 *
		 * A draft is exempt, exactly as it is on update - that is the point of
		 * saving one. Pending is NOT exempt: the review queue is the owner's
		 * time, and an unfinishable service should never reach it.
		 */
		if ( 'draft' !== $post_status ) {
			$publish_errors = wpss_validate_service_publishable(
				array(
					'title'        => (string) $request->get_param( 'title' ),
					'description'  => (string) $request->get_param( 'description' ),
					'packages'     => (array) $request->get_param( 'packages' ),
					'service_type' => (string) $request->get_param( 'service_type' ),
				)
			);

			if ( $publish_errors ) {
				return new WP_Error(
					'wpss_not_publishable',
					implode( ' ', $publish_errors ),
					array(
						'status' => 400,
						'errors' => array_values( $publish_errors ),
					)
				);
			}
		}

		$service_data = array(
			'post_type'    => 'wpss_service',
			'post_title'   => sanitize_text_field( $request->get_param( 'title' ) ),
			'post_content' => wp_kses_post( $request->get_param( 'description' ) ),
			'post_excerpt' => sanitize_textarea_field( $request->get_param( 'excerpt' ) ?: '' ),
			'post_status'  => 'draft', // Settled after the meta is written, see wpss_settle_service_status().
			'post_author'  => get_current_user_id(),
		);

		$service_id = wp_insert_post( $service_data, true );

		if ( is_wp_error( $service_id ) ) {
			return $service_id;
		}

		// Save meta.
		$notices = $this->save_service_meta( $service_id, $request );

		// Into the review queue: tell the owner, as the wizard and set_pending() do.
		wp_set_object_terms( $service_id, $requested_categories, 'wpss_service_category' );

		// Set tags. Capped by wpss_enforce_service_limits() inside
		// save_service_meta(), the same cap the wizard shows, so a service
		// cannot carry more tags just because it was created over the API.
		$tags = wpss_enforce_service_limits( array( 'tags' => (array) $request->get_param( 'tags' ) ) )['meta']['tags'];
		if ( $tags ) {
			wp_set_object_terms( $service_id, $tags, 'wpss_service_tag' );
		}

		$settled   = wpss_settle_service_status( $service_id, $post_status );
		$to_review = 'pending' === $settled;
		if ( $to_review ) {
			( new ModerationService() )->submit( $service_id );
		}
		// Saved, but held back (no main image, say): say why instead of a silent draft.
		if ( $settled !== $post_status ) {
			$notices = array_merge( $notices, wpss_get_service_publish_errors( $service_id ) );
		}
		$service = get_post( $service_id );

		/**
		 * Fires after a service is created via REST API.
		 *
		 * @param int             $service_id Service ID.
		 * @param WP_REST_Request $request    Request object.
		 */
		do_action( 'wpss_rest_service_created', $service_id, $request );

		return new WP_REST_Response(
			$this->with_review_notice( $this->with_limit_notices( $this->prepare_item_for_response( $service, $request )->get_data(), $notices ), $to_review ),
			201
		);
	}

	/**
	 * Update service.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$service_id = (int) $request->get_param( 'id' );
		$service    = get_post( $service_id );

		if ( ! $service || 'wpss_service' !== $service->post_type ) {
			return new WP_Error(
				'not_found',
				__( 'Service not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		$update_data = array( 'ID' => $service_id );

		if ( $request->has_param( 'title' ) ) {
			$update_data['post_title'] = sanitize_text_field( $request->get_param( 'title' ) );
		}

		if ( $request->has_param( 'description' ) ) {
			$update_data['post_content'] = wp_kses_post( $request->get_param( 'description' ) );
		}

		if ( $request->has_param( 'excerpt' ) ) {
			$update_data['post_excerpt'] = sanitize_textarea_field( $request->get_param( 'excerpt' ) );
		}

		// Status toggle (publish <-> draft) - the REST twin of the legacy
		// wpss_update_service_status AJAX handler the dashboard "pause/publish"
		// control used. Restricted to the two vendor-controllable states; any
		// other value is rejected so the route cannot be used to force a
		// rejected/pending service live.
		if ( $request->has_param( 'status' ) ) {
			$requested_status = sanitize_key( (string) $request->get_param( 'status' ) );
			if ( ! in_array( $requested_status, array( 'publish', 'draft' ), true ) ) {
				return new WP_Error(
					'invalid_status',
					__( 'Status must be either publish or draft.', 'wp-sell-services' ),
					array( 'status' => 400 )
				);
			}

			// Publishing a draft counts against the vendor's service limit, like
			// creating one does. The dashboard Publish toggle comes through here.
			if ( 'publish' === $requested_status ) {
				$limit_error = wpss_service_limit_error( $service_id, get_current_user_id() );
				if ( '' !== $limit_error ) {
					return new WP_Error( 'wpss_service_limit_reached', $limit_error, array( 'status' => 403 ) );
				}
			}

			$update_data['post_status'] = $requested_status;
		}

		/*
		 * Taking a service live is settled AFTER its meta, terms and gallery are
		 * written, and refused with the reasons when it cannot go live. Writing
		 * the status first let ServiceMetabox::enforce_publish_rules() demote it
		 * before this request's own image or category landed, and the client got
		 * 200 with status draft and no word why (Basecamp 10475574103).
		 */
		$going_live = 'publish' === ( $update_data['post_status'] ?? '' ) && 'publish' !== get_post_status( $service_id );
		if ( $going_live ) {
			unset( $update_data['post_status'] );
		}

		/*
		 * Anything that ends up live has to clear the same bar as the wizard.
		 *
		 * The gate used to hang off the status parameter, so it only ran when a
		 * client asked to go live - and an ALREADY published service could be
		 * edited straight past it. PUT /services/{id} carrying nothing but a
		 * crafted package list repriced a live listing to $2 under the $5 floor,
		 * or emptied its packages entirely, because no status was sent and the
		 * validator was therefore never called (Basecamp 10320551446).
		 *
		 * Keyed off the status the service will HAVE, not the one it was asked
		 * for. A draft is still free to be saved half-finished; publishing it,
		 * or editing it while public, is not.
		 */
		$effective_status = $update_data['post_status'] ?? get_post_status( $service_id );

		if ( 'publish' === $effective_status ) {
			$publish_errors = wpss_validate_service_publishable(
				array(
					'title'        => $update_data['post_title'] ?? get_the_title( $service_id ),
					'description'  => $update_data['post_content'] ?? (string) get_post_field( 'post_content', $service_id ),
					'packages'     => $request->has_param( 'packages' )
						? (array) $request->get_param( 'packages' )
						: (array) get_post_meta( $service_id, '_wpss_packages', true ),
					'service_type' => $request->has_param( 'service_type' ) ? (string) $request->get_param( 'service_type' ) : wpss_get_service_type( $service_id ),
				)
			);

			/*
			 * Judge the EDIT, not the listing.
			 *
			 * Validating the merged result alone closed the repricing hole, and
			 * locked out every service that was already live and already short
			 * of the bar - a dataset from before the rule, or a force-publish
			 * outside the wizard. Those could not be edited at all: not the
			 * title, not the category, not even the very field that was
			 * missing, because some OTHER pre-existing gap failed the same
			 * check. The owner's only route was to send a complete object in
			 * one request or leave a broken listing public, and the admin
			 * screen and wp-cli both saved the same edit happily - two save
			 * paths for one object, enforcing different rules.
			 *
			 * So an edit to an already-live service is refused only for what it
			 * BREAKS. Errors the listing already had pass through untouched;
			 * an error this request introduces is still a 400. Repricing a live
			 * listing under the floor adds an error it did not have, so the
			 * original exploit stays closed - the regression test for Basecamp
			 * 10320551446 is what proves that, not this comment.
			 *
			 * Going live is unchanged: a draft asking for publish, or any
			 * request that sets status, must clear the whole bar.
			 */
			// status=publish on a listing that is already live changes nothing about its status, so it is an edit too.
			$edits_a_live_listing = 'publish' === get_post_status( $service_id ) && ( ! isset( $update_data['post_status'] ) || 'publish' === $update_data['post_status'] );

			if ( $publish_errors && $edits_a_live_listing ) {
				$existing_errors = wpss_validate_service_publishable(
					array(
						'title'        => get_the_title( $service_id ),
						'description'  => (string) get_post_field( 'post_content', $service_id ),
						'packages'     => (array) get_post_meta( $service_id, '_wpss_packages', true ),
						'service_type' => wpss_get_service_type( $service_id ),
					)
				);

				$publish_errors = array_diff( $publish_errors, $existing_errors );
			}

			if ( $publish_errors ) {
				return new WP_Error(
					'wpss_not_publishable',
					implode( ' ', $publish_errors ),
					array(
						'status' => 400,
						'errors' => array_values( $publish_errors ),
					)
				);
			}
		}

		/*
		 * With moderation on, a vendor going live or editing a live listing
		 * goes back through review, as the wizard does. Judged after the
		 * publishable check above, which pending must clear too.
		 */
		$to_review = false;
		if ( ModerationService::requires_review() ) {
			// Any field but the route id counts, as in the wizard: a gallery, add-on or category swap is as reviewable as a title.
			// Pausing is not: it changes nothing a buyer would buy.
			$edits_content = (bool) array_diff_key( $request->get_params(), array_flip( array( 'id', 'status', 'paused', 'context', '_locale', '_fields', '_embed', 'rest_route', '_wpnonce' ) ) );
			// Sending status=publish for a listing that is already live is not "going live": it is a live edit, and the Re-review setting decides.
			$is_live      = 'publish' === get_post_status( $service_id );
			$asks_publish = 'publish' === ( $update_data['post_status'] ?? '' );
			$goes_live    = $going_live || ( $asks_publish && ! $is_live );
			$edits_live   = $is_live && $edits_content && ( ! isset( $update_data['post_status'] ) || $asks_publish ) && ModerationService::re_reviews_live_edits();

			if ( $goes_live || $edits_live ) {
				if ( ! $going_live ) {
					$update_data['post_status'] = 'pending';
				}
				$to_review = true;
			}
		}

		$result = wp_update_post( $update_data, true );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( $to_review && ! $going_live ) {
			( new ModerationService() )->submit( $service_id );
		}

		if ( $request->has_param( 'paused' ) ) {
			wpss_set_service_paused( $service_id, (bool) $request->get_param( 'paused' ) );
		}

		// Update meta.
		$notices = $this->save_service_meta( $service_id, $request );

		// Update categories.
		if ( $request->has_param( 'categories' ) ) {
			wp_set_object_terms( $service_id, $this->resolve_category_terms( $request->get_param( 'categories' ) ), 'wpss_service_category' );
		}

		// Update tags, capped the same way as on create.
		if ( $request->has_param( 'tags' ) ) {
			$capped_tags = wpss_enforce_service_limits( array( 'tags' => (array) $request->get_param( 'tags' ) ) )['meta']['tags'];
			wp_set_object_terms( $service_id, $capped_tags, 'wpss_service_tag' );
		}

		// The edits above are saved either way; only the status change is refused.
		$publish_errors = $going_live ? wpss_get_service_publish_errors( $service_id ) : array();
		if ( $going_live && ! $publish_errors ) {
			wpss_settle_service_status( $service_id, $to_review ? 'pending' : 'publish' );
			if ( $to_review ) {
				( new ModerationService() )->submit( $service_id );
			}
		}

		/**
		 * Fires after a service is updated via REST API.
		 *
		 * @param int             $service_id Service ID.
		 * @param WP_REST_Request $request    Request object.
		 */
		do_action( 'wpss_rest_service_updated', $service_id, $request );

		if ( $publish_errors ) {
			return new WP_Error(
				'wpss_not_publishable',
				implode( ' ', $publish_errors ),
				array(
					'status' => 400,
					'errors' => array_values( $publish_errors ),
				)
			);
		}

		$response = $this->prepare_item_for_response( get_post( $service_id ), $request );
		$response->set_data( $this->with_review_notice( $this->with_limit_notices( $response->get_data(), $notices ), $to_review ) );

		return $response;
	}

	/**
	 * Delete service.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$service_id = (int) $request->get_param( 'id' );
		$service    = get_post( $service_id );

		if ( ! $service || 'wpss_service' !== $service->post_type ) {
			return new WP_Error(
				'not_found',
				__( 'Service not found.', 'wp-sell-services' ),
				array( 'status' => 404 )
			);
		}

		$force = (bool) $request->get_param( 'force' );

		if ( $force ) {
			$refusal = wpss_service_delete_refusal( $service_id );

			if ( '' !== $refusal ) {
				return new WP_Error( 'wpss_service_has_orders', $refusal, array( 'status' => 409 ) );
			}

			$result = wp_delete_post( $service_id, true );
		} else {
			$result = wp_trash_post( $service_id );
		}

		if ( ! $result ) {
			return new WP_Error(
				'delete_failed',
				__( 'Failed to delete service.', 'wp-sell-services' ),
				array( 'status' => 500 )
			);
		}

		/**
		 * Fires after a service is deleted via REST API.
		 *
		 * @param int  $service_id Service ID.
		 * @param bool $force      Whether permanently deleted.
		 */
		do_action( 'wpss_rest_service_deleted', $service_id, $force );

		return new WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * Get service packages.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_packages( $request ) {
		$service_id = (int) $request->get_param( 'id' );

		if ( ! wpss_can_view_service( $service_id ) ) {
			return $this->service_not_found();
		}

		// Publish a STABLE id with every package.
		//
		// This response carried no id at all, while POST /cart/add required
		// `package_id` - so every client had to send the array INDEX and inherit
		// its instability: reorder the tiers and saved carts, deep links and
		// order history all repoint at a different package (Basecamp
		// #10154919857).
		//
		// Assigning here rather than only in the backfill means a service always
		// answers with ids the moment a client asks for them, including services
		// created after the upgrade pass ran. It writes only when an id is
		// missing, so a normal request does no work.
		$packages = wpss_assign_package_ids( $service_id );

		return new WP_REST_Response( array_values( $packages ), 200 );
	}

	/**
	 * Quote a package and add-on selection: the numbers checkout will charge.
	 *
	 * Every screen that shows a price before checkout - the order modal, the
	 * cart, the admin Create Order preview, the app - asks here instead of
	 * adding prices up itself, so a percentage add-on, a per-quantity add-on
	 * or tax can never read one way on screen and charge another (Basecamp
	 * 10336467507). Takes `package` (stable id or index), `quantity`, and the
	 * add-on selection as `addon_sel` (JSON), `addons` or `addon_ids` - never
	 * a price.
	 *
	 * @since 1.8.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_quote( $request ) {
		$service_id = (int) $request->get_param( 'id' );

		if ( ! wpss_can_view_service( $service_id ) ) {
			return $this->service_not_found();
		}

		$line = \WPSellServices\Checkout\CheckoutIntentService::price_service_line(
			$service_id,
			(int) $request->get_param( 'package' ),
			max( 1, (int) $request->get_param( 'quantity' ) ),
			\WPSellServices\Checkout\CheckoutIntentService::request_selection( $request->get_params() )
		);

		if ( is_wp_error( $line ) ) {
			return $line;
		}

		// On a store rail the store taxes a catalog order with its own rules, so quote what it charges.
		if ( ! wpss_uses_standalone_payments() ) {
			$line = array(
				'tax'         => 0.0,
				'not_charged' => 0.0,
				'tax_rate'    => 0.0,
				'total'       => (float) $line['subtotal'] + (float) $line['addons_total'],
			) + $line;
		}

		$currency = wpss_get_currency();
		$addons   = array();

		foreach ( $line['addons'] as $addon ) {
			$addons[] = array(
				'id'       => (int) $addon['id'],
				'title'    => (string) $addon['title'],
				'quantity' => (int) $addon['quantity'],
				'option'   => (string) $addon['option'],
				'text'     => (string) $addon['text'],
			) + wpss_rest_money( 'price', (float) $addon['price'], $currency ) + array(
				'price_formatted' => wpss_format_price( (float) $addon['price'] ),
			);
		}

		return new WP_REST_Response(
			array(
				'service_id'    => $service_id,
				'package_id'    => (int) ( $line['package']['id'] ?? $line['package_id'] ),
				'package_name'  => (string) ( $line['package']['name'] ?? '' ),
				'quantity'      => (int) $line['quantity'],
				'addons'        => $addons,
				'delivery_days' => (int) $line['delivery_days'],
				'tax_label'     => (string) $line['tax_label'],
				'tax_rate'      => (float) $line['tax_rate'],
				'tax_included'  => (bool) $line['tax_included'],
				'formatted'     => array(
					'subtotal'        => wpss_format_price( (float) $line['subtotal'] ),
					'addons_total'    => wpss_format_price( (float) $line['addons_total'] ),
					'tax'             => wpss_format_price( (float) $line['tax'] ),
					// Below zero, as it is listed: subtotal and add-ons plus this make the total.
					'tax_not_charged' => wpss_format_price( 0.0 - (float) $line['not_charged'] ),
					'total'           => wpss_format_price( (float) $line['total'] ),
				),
			) + wpss_rest_money( 'subtotal', (float) $line['subtotal'], $currency )
				+ wpss_rest_money( 'addons_total', (float) $line['addons_total'], $currency )
				+ wpss_rest_money( 'tax', (float) $line['tax'], $currency )
				+ wpss_rest_money( 'tax_not_charged', (float) $line['not_charged'], $currency )
				+ wpss_rest_money( 'total', (float) $line['total'], $currency ),
			200
		);
	}

	/**
	 * Get service FAQs.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_faqs( $request ) {
		$service_id = (int) $request->get_param( 'id' );

		if ( ! wpss_can_view_service( $service_id ) ) {
			return $this->service_not_found();
		}

		return new WP_REST_Response( wpss_get_service_faqs( $service_id ), 200 );
	}

	/**
	 * Get service reviews.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_reviews( $request ) {
		$service_id = (int) $request->get_param( 'id' );

		if ( ! wpss_can_view_service( $service_id ) ) {
			return $this->service_not_found();
		}
		$pagination = $this->get_pagination_args( $request );

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_reviews';

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE service_id = %d AND status = 'approved'",
				$service_id
			)
		);

		$reviews = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE service_id = %d AND status = 'approved' ORDER BY created_at DESC LIMIT %d OFFSET %d",
				$service_id,
				$pagination['per_page'],
				$pagination['offset']
			),
			ARRAY_A
		);

		// Add reviewer info. Migrated guest reviews (customer_id = 0) carry the
		// original author name in reviewer_name; resolve through the shared
		// helper so the API never returns "Anonymous" for a known name.
		foreach ( $reviews as &$review ) {
			$review['reviewer']   = array(
				'id'     => (int) $review['customer_id'],
				'name'   => Review::resolve_reviewer_name( (int) $review['customer_id'], $review['reviewer_name'] ?? null ),
				'avatar' => get_avatar_url( $review['customer_id'], array( 'size' => 48 ) ),
			);
			$review['created_at'] = $this->format_datetime( $review['created_at'] ?? null );
		}

		return $this->paginated_response( $reviews, $total, $pagination['page'], $pagination['per_page'] );
	}

	/**
	 * Get service addons.
	 *
	 * Add-ons live in `_wpss_addons` post meta and are addressed by index -
	 * the same index the order modal, cart and checkout use.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_addons( $request ) {
		$service_id = (int) $request->get_param( 'id' );

		if ( ! wpss_can_view_service( $service_id ) ) {
			return $this->service_not_found();
		}

		$data = array();
		foreach ( wpss_get_service_extras( $service_id ) as $index => $addon ) {
			$data[] = $this->format_addon( $service_id, $index, $addon );
		}

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * What an add-on write may set: every field the admin metabox and the
	 * vendor wizard offer, so the app can create a percentage, per-quantity,
	 * dropdown or text add-on too. Stored through wpss_save_service_addons(),
	 * which normalises every key.
	 */
	private const ADDON_KEYS = array( 'title', 'description', 'price', 'delivery_days_extra', 'field_type', 'price_type', 'options', 'min_quantity', 'max_quantity', 'is_required' );

	/**
	 * REST args for creating or updating an add-on.
	 *
	 * @param bool $create Whether title and price are required.
	 * @return array<string, array<string, mixed>>
	 */
	private function addon_args( bool $create ): array {
		return array(
			'title'               => array(
				'description' => __( 'Addon title.', 'wp-sell-services' ),
				'type'        => 'string',
				'required'    => $create,
			),
			'description'         => array(
				'description' => __( 'Addon description.', 'wp-sell-services' ),
				'type'        => 'string',
			),
			'price'               => array(
				'description' => __( 'Addon price: an amount, or a percent of the package when price_type is percentage.', 'wp-sell-services' ),
				'type'        => 'number',
				'minimum'     => 0,
				'required'    => $create,
			),
			'delivery_days_extra' => array(
				'description' => __( 'Days the add-on adds to delivery.', 'wp-sell-services' ),
				'type'        => 'integer',
				'minimum'     => 0,
			),
			'field_type'          => array(
				'description' => __( 'How the buyer chooses it.', 'wp-sell-services' ),
				'type'        => 'string',
				'enum'        => array_keys( wpss_get_addon_field_types() ),
			),
			'price_type'          => array(
				'description' => __( 'How it is priced.', 'wp-sell-services' ),
				'type'        => 'string',
				'enum'        => array_keys( wpss_get_addon_price_types() ),
			),
			'options'             => array(
				'description' => __( 'Dropdown choices, comma separated.', 'wp-sell-services' ),
				'type'        => 'string',
			),
			'min_quantity'        => array(
				'description' => __( 'Smallest quantity (quantity add-ons).', 'wp-sell-services' ),
				'type'        => 'integer',
				'minimum'     => 1,
			),
			'max_quantity'        => array(
				'description' => __( 'Largest quantity (quantity add-ons).', 'wp-sell-services' ),
				'type'        => 'integer',
				'minimum'     => 1,
			),
			'is_required'         => array(
				'description' => __( 'Every order includes it.', 'wp-sell-services' ),
				'type'        => 'boolean',
			),
		);
	}

	/**
	 * One add-on in the REST shape.
	 *
	 * @param int                  $service_id Service ID.
	 * @param int                  $index      Add-on index.
	 * @param array<string, mixed> $addon      Normalised add-on row.
	 * @return array<string, mixed>
	 */
	private function format_addon( int $service_id, int $index, array $addon ): array {
		// Addons have no currency of their own - they are always priced in the
		// store currency, so the helper's default is the right one.
		return array_merge(
			array(
				'id'                  => $index,
				'service_id'          => $service_id,
				'title'               => $addon['title'],
				'description'         => $addon['description'],
				'delivery_days_extra' => $addon['delivery_days_extra'],
				'field_type'          => $addon['field_type'],
				'price_type'          => $addon['price_type'],
				'options'             => $addon['options'],
				'min_quantity'        => (int) $addon['min_quantity'],
				'max_quantity'        => (int) $addon['max_quantity'],
				'is_required'         => (bool) $addon['is_required'],
				// A percentage is not money: "+10%" / "$5.00 each" / "+$20.00".
				'price_label'         => wpss_addon_price_label( $addon ),
			),
			wpss_rest_money( 'price', (float) $addon['price'] )
		);
	}

	/**
	 * Create a service addon.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_addon( $request ) {
		$service_id = (int) $request->get_param( 'id' );
		$addons     = wpss_get_service_extras( $service_id );
		$addon      = array();
		foreach ( self::ADDON_KEYS as $key ) {
			if ( $request->has_param( $key ) ) {
				$addon[ $key ] = $request->get_param( $key );
			}
		}
		$addons[] = $addon;

		$capped = wpss_enforce_service_limits( array( 'extras' => $addons ) );
		if ( ! empty( $capped['truncated'] ) ) {
			return new WP_Error( 'wpss_service_limit', implode( ' ', $capped['truncated'] ), array( 'status' => 400 ) );
		}

		wpss_save_service_addons( $service_id, $addons );
		$saved = wpss_get_service_extras( $service_id );
		$index = count( $saved ) - 1;

		if ( $index < 0 ) {
			return new WP_Error( 'addon_create_failed', __( 'Failed to create addon.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		$queued = ( new ModerationService() )->requeue_live_edit( $service_id );

		return new WP_REST_Response( $this->with_review_notice( $this->format_addon( $service_id, $index, $saved[ $index ] ), $queued ), 201 );
	}

	/**
	 * Update a service addon.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_addon( $request ) {
		$service_id = (int) $request->get_param( 'id' );
		$index      = (int) $request->get_param( 'addon_id' );
		$addons     = wpss_get_service_extras( $service_id );

		if ( ! isset( $addons[ $index ] ) ) {
			return new WP_Error( 'addon_not_found', __( 'Addon not found.', 'wp-sell-services' ), array( 'status' => 404 ) );
		}

		foreach ( self::ADDON_KEYS as $key ) {
			if ( $request->has_param( $key ) ) {
				$addons[ $index ][ $key ] = $request->get_param( $key );
			}
		}

		wpss_save_service_addons( $service_id, $addons );
		$saved  = wpss_get_service_extras( $service_id );
		$queued = ( new ModerationService() )->requeue_live_edit( $service_id );

		return new WP_REST_Response( $this->with_review_notice( $this->format_addon( $service_id, $index, $saved[ $index ] ), $queued ) );
	}

	/**
	 * Delete a service addon.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_addon( $request ) {
		// ponytail: add-ons are addressed by index, so deleting one renumbers
		// those after it - the same rule the cart and checkout already live by.
		// Give add-ons a stable id like packages got in 1.6.0 if a client needs
		// to hold a reference across edits.
		$service_id = (int) $request->get_param( 'id' );
		$index      = (int) $request->get_param( 'addon_id' );
		$addons     = wpss_get_service_extras( $service_id );

		if ( ! isset( $addons[ $index ] ) ) {
			return new WP_Error( 'addon_not_found', __( 'Addon not found.', 'wp-sell-services' ), array( 'status' => 404 ) );
		}

		unset( $addons[ $index ] );
		wpss_save_service_addons( $service_id, array_values( $addons ) );
		$queued = ( new ModerationService() )->requeue_live_edit( $service_id );

		return new WP_REST_Response( $this->with_review_notice( array( 'deleted' => true ), $queued ) );
	}

	/**
	 * Check create permissions.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		$perm_check = $this->check_permissions( $request );

		if ( is_wp_error( $perm_check ) ) {
			return $perm_check;
		}

		// A suspended, pending or rejected vendor cannot list new work. The web
		// wizard has always enforced this; this route did not, so the rule was
		// reachable around by anyone holding an Application Password.
		$status_block = wpss_vendor_status_block();

		if ( $status_block ) {
			return $status_block;
		}

		// Check if user can create services (Pro may restrict by subscription plan).
		/**
		 * Filter whether a vendor can create a new service.
		 *
		 * @since 1.1.0
		 *
		 * @param bool $can_create Whether the vendor can create a service.
		 * @param int  $vendor_id  The vendor user ID.
		 */
		$can_create = apply_filters( 'wpss_vendor_can_create_service', true, get_current_user_id() );

		if ( ! $can_create ) {
			/**
			 * Filter the error message shown when a vendor cannot create more services.
			 *
			 * Pro uses this to inject a subscription upgrade link.
			 *
			 * @since 1.1.0
			 *
			 * @param string $message Default error message.
			 */
			$error_message = apply_filters(
				'wpss_service_limit_error_message',
				__( 'You have reached the maximum number of services allowed. Please remove an existing service before creating a new one.', 'wp-sell-services' )
			);

			// Its own code: the caller is permitted, they have simply hit their
			// plan's service limit, and a client should offer "remove one" rather
			// than "you are not allowed".
			return new WP_Error(
				'wpss_service_limit_reached',
				$error_message,
				array( 'status' => 403 )
			);
		}

		if ( ! current_user_can( 'wpss_manage_services' ) ) {
			return new WP_Error(
				'wpss_cannot_create',
				__( 'You do not have permission to create services.', 'wp-sell-services' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Check update permissions.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		$perm_check = $this->check_permissions( $request );

		if ( is_wp_error( $perm_check ) ) {
			return $perm_check;
		}

		$service_id = (int) $request->get_param( 'id' );

		if ( ! $this->user_owns_resource( $service_id, 'service' ) && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'wpss_not_owner',
				__( 'You do not have permission to edit this service.', 'wp-sell-services' ),
				array( 'status' => 403 )
			);
		}

		// Editing is supply too: a suspended vendor re-pricing or rewriting a
		// listing is the same act as publishing one. Ownership is checked
		// first so the caller learns "not yours" before "not active", and
		// administrators pass both (they edit on a vendor's behalf).
		$status_block = wpss_vendor_status_block();

		if ( $status_block ) {
			return $status_block;
		}

		return true;
	}

	/**
	 * Check delete permissions.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		// Delegating means delete inherits the vendor-status gate, which is the
		// behaviour we want: a vendor suspended for abuse should not be able to
		// clear their listings out from under a moderator who is still looking
		// at them. Administrators are exempt, so the owner can always remove
		// content on their behalf.
		return $this->update_item_permissions_check( $request );
	}

	/**
	 * Prepare service for response.
	 *
	 * @param \WP_Post        $service Service post.
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function prepare_item_for_response( $service, $request ) {
		/*
		 * This shape used to be written out here, which is how /favorites came to
		 * return a different one: the pieces it needed were private methods on
		 * this class, so it invented a `thumbnail` string and a flat `price`
		 * instead. The definition now lives in wpss_rest_service_card() and both
		 * endpoints read it, which is the point of Basecamp 10154919636 - a client
		 * should be able to write ONE renderer for "a service card".
		 *
		 * Byte-for-byte the same keys this endpoint already returned.
		 */
		$data = wpss_rest_service_card( $service );

		/**
		 * Filter service REST response data.
		 *
		 * @param array           $data    Response data.
		 * @param \WP_Post        $service Service post.
		 * @param WP_REST_Request $request Request object.
		 */
		$data = apply_filters( 'wpss_rest_service_data', $data, $service, $request );

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * Save service meta from request.
	 *
	 * Lists over wpss_get_service_limits() are cut to the cap before they are
	 * stored. The save succeeds and the cuts come back as notices, as in the web
	 * wizard, so a client that retries on an error never creates a duplicate.
	 *
	 * @param int             $service_id Service ID.
	 * @param WP_REST_Request $request    Request object.
	 * @return string[] One sentence per cut list; empty when nothing was cut.
	 */
	private function save_service_meta( int $service_id, WP_REST_Request $request ): array {
		$capped = wpss_enforce_service_limits(
			array(
				'packages'     => $request->get_param( 'packages' ),
				'gallery'      => $request->get_param( 'gallery' ),
				'extras'       => wpss_normalize_service_addons( (array) $request->get_param( 'addons' ) ),
				'requirements' => wpss_normalize_service_requirements( (array) $request->get_param( 'requirements' ) ),
				'tags'         => (array) $request->get_param( 'tags' ),
				'faqs'         => (array) $request->get_param( 'faqs' ),
			)
		);

		if ( $request->has_param( 'service_type' ) ) {
			wpss_set_service_type( $service_id, (string) $request->get_param( 'service_type' ) );
		}

		// Save packages (primary source of truth).
		if ( $request->has_param( 'packages' ) ) {
			$raw_packages = $capped['meta']['packages'];
			$packages     = array();
			if ( is_array( $raw_packages ) ) {
				foreach ( $raw_packages as $pkg ) {
					/*
					 * A tier the vendor switched off is not part of the offer.
					 * wpss_validate_service_publishable() skips those rows, and
					 * ServiceWizard::save_service_meta() drops them before
					 * storing - but this saver kept them, so the validator and
					 * the store disagreed about what the service actually
					 * offers. A package sent as { price: 2, enabled: false }
					 * alongside a valid one was never price-checked and was
					 * then written anyway, becoming _wpss_starting_price: the
					 * $5 floor was bypassed with a $2 listing over REST
					 * (Basecamp 10320551446).
					 */
					if ( is_array( $pkg ) && array_key_exists( 'enabled', $pkg ) && ! $pkg['enabled'] ) {
						continue;
					}
					$packages[] = wpss_package_id_from_input( (array) $pkg ) + array(
						'name'          => sanitize_text_field( $pkg['name'] ?? '' ),
						'description'   => sanitize_textarea_field( $pkg['description'] ?? '' ),
						'price'         => (float) ( $pkg['price'] ?? 0 ),
						'delivery_days' => absint( $pkg['delivery_days'] ?? 7 ),
						'revisions'     => max( -1, (int) ( $pkg['revisions'] ?? 0 ) ), // -1 is Unlimited, as in the editor.
						'features'      => isset( $pkg['features'] ) && is_array( $pkg['features'] ) ? array_map( 'sanitize_text_field', $pkg['features'] ) : array(),
					) + wpss_sanitize_package_express( (array) $pkg );
				}
			}
			update_post_meta( $service_id, '_wpss_packages', $packages );

			// Compute and store derived values from packages.
			if ( is_array( $packages ) && ! empty( $packages ) ) {
				$prices        = array_filter( wp_list_pluck( $packages, 'price' ) );
				$delivery_days = array_filter( wp_list_pluck( $packages, 'delivery_days' ) );
				$revisions     = wp_list_pluck( $packages, 'revisions' );

				update_post_meta( $service_id, '_wpss_starting_price', ! empty( $prices ) ? min( $prices ) : 0 );
				// Both delivery meta keys are kept in sync so meta-query
				// filters (archive + REST) match services from either path.
				$fastest_delivery = ! empty( $delivery_days ) ? min( $delivery_days ) : 7;
				update_post_meta( $service_id, '_wpss_fastest_delivery', $fastest_delivery );
				update_post_meta( $service_id, '_wpss_delivery_days', $fastest_delivery );
				// Both revision meta keys are kept in sync so the wizard key
				// and the admin/REST key agree regardless of creation path.
				$max_revisions = in_array( -1, $revisions, true ) ? -1 : max( $revisions );
				update_post_meta( $service_id, '_wpss_max_revisions', $max_revisions );
				update_post_meta( $service_id, '_wpss_revisions', $max_revisions );
			} else {
				// No package left: the values worked out from the old ones go too.
				foreach ( array( '_wpss_starting_price', '_wpss_fastest_delivery', '_wpss_delivery_days', '_wpss_max_revisions', '_wpss_revisions' ) as $derived ) {
					delete_post_meta( $service_id, $derived );
				}
			}
		}

		// Save gallery (array of media IDs) and the main image, through the one
		// writer the wizard uses: ownership-checked, structured, thumbnail set.
		if ( $request->has_param( 'gallery' ) || $request->has_param( 'thumbnail_id' ) ) {
			wpss_save_service_gallery(
				$service_id,
				$request->has_param( 'gallery' ) ? (array) $capped['meta']['gallery'] : (array) wpss_get_gallery_ids( get_post_meta( $service_id, '_wpss_gallery', true ) ),
				absint( $request->get_param( 'thumbnail_id' ) )
			);
		}

		// Add-ons and requirements replace the stored list wholesale; both
		// are normalised above, so what is saved is what every surface reads.
		if ( $request->has_param( 'addons' ) ) {
			wpss_save_service_addons( $service_id, $capped['meta']['extras'] );
		}

		if ( $request->has_param( 'requirements' ) ) {
			wpss_save_service_requirements( $service_id, $capped['meta']['requirements'] );
		}

		// The app edits FAQs here too; `faqs: []` clears them, an absent key leaves them alone.
		if ( $request->has_param( 'faqs' ) ) {
			( new \WPSellServices\Services\ServiceManager() )->save_faqs( $service_id, array_values( array_filter( $capped['meta']['faqs'], 'is_array' ) ) );
		}

		return array_values( $capped['truncated'] );
	}

	/**
	 * Add the limit notices to a saved service's payload.
	 *
	 * @param array<string, mixed> $data    Service payload.
	 * @param string[]             $notices Sentences from save_service_meta().
	 * @return array<string, mixed> Payload, with `notices` and `limits` when a list was cut.
	 */
	private function with_limit_notices( array $data, array $notices ): array {
		if ( $notices ) {
			$data['notices'] = $notices;
			$data['limits']  = wpss_get_service_limits();
		}

		return $data;
	}

	/**
	 * Tell the caller its save went to review instead of live.
	 *
	 * The status field alone reads as a silent downgrade to an app that asked for publish.
	 *
	 * @param array<string, mixed> $data   Response payload.
	 * @param bool                 $queued Whether this request sent the service to review.
	 * @return array<string, mixed> Payload, with the sentence added to `notices` when queued.
	 */
	private function with_review_notice( array $data, bool $queued ): array {
		if ( $queued ) {
			$data['notices'][] = __( 'Service submitted for review. You will be notified once it is approved.', 'wp-sell-services' );
		}

		return $data;
	}

	/**
	 * Get collection params.
	 *
	 * @return array
	 */
	public function get_collection_params(): array {
		return array(
			'page'              => array(
				'description' => __( 'Current page.', 'wp-sell-services' ),
				'type'        => 'integer',
				'default'     => 1,
			),
			'per_page'          => array(
				'description' => __( 'Items per page.', 'wp-sell-services' ),
				'type'        => 'integer',
				'default'     => 10,
				'maximum'     => 100,
			),
			'category'          => array(
				'description' => __( 'Filter by category ID or slug.', 'wp-sell-services' ),
				'type'        => 'string',
			),
			'vendor'            => array(
				'description' => __( 'Filter by vendor ID.', 'wp-sell-services' ),
				'type'        => 'integer',
			),
			'search'            => array(
				'description' => __( 'Search term.', 'wp-sell-services' ),
				'type'        => 'string',
			),
			// /search names this same thing `q`. Rather than have one endpoint
			// silently ignore the other's parameter name — which returns 200
			// and the whole unfiltered catalogue, so it reads as "search
			// matched everything" — both names work on both endpoints.
			'q'                 => array(
				'description' => __( 'Search term. Alias of `search`, accepted for parity with /search.', 'wp-sell-services' ),
				'type'        => 'string',
			),
			'min_price'         => array(
				'description' => __( 'Minimum price filter.', 'wp-sell-services' ),
				'type'        => 'number',
			),
			'max_price'         => array(
				'description' => __( 'Maximum price filter.', 'wp-sell-services' ),
				'type'        => 'number',
			),
			'orderby'           => array(
				'description' => __( 'Order by field.', 'wp-sell-services' ),
				'type'        => 'string',
				'enum'        => array( 'date', 'title', 'price', 'rating', 'popular' ),
				'default'     => 'date',
			),
			'order'             => array(
				'description' => __( 'Sort order.', 'wp-sell-services' ),
				'type'        => 'string',
				'enum'        => self::sort_directions(),
				'default'     => self::SORT_DESC,
			),
			'max_delivery_days' => array(
				'description' => __( 'Maximum delivery days filter.', 'wp-sell-services' ),
				'type'        => 'integer',
				'minimum'     => 1,
			),
			'min_rating'        => array(
				'description' => __( 'Minimum rating filter (0-5).', 'wp-sell-services' ),
				'type'        => 'number',
				'minimum'     => 0,
				'maximum'     => 5,
			),
			'service_type'      => array(
				'description' => __( 'Only services of this type (fixed includes services with no type saved).', 'wp-sell-services' ),
				'type'        => 'string',
				'enum'        => array_keys( wpss_get_service_types() ),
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
			'title'      => 'service',
			'type'       => 'object',
			'properties' => array_merge(
				$this->get_common_schema_properties(),
				array(
					'title'        => array(
						'description' => __( 'Service title', 'wp-sell-services' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit' ),
						'required'    => true,
					),
					'description'  => array(
						'description' => __( 'Service description.', 'wp-sell-services' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit' ),
					),
					'excerpt'      => array(
						'description' => __( 'Service excerpt.', 'wp-sell-services' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit' ),
					),
					'service_type' => array(
						'description' => __( 'How buyers pay: fixed (buy a package) or custom (quote first). See the wpss_service_types filter.', 'wp-sell-services' ),
						'type'        => 'string',
						'enum'        => array_keys( wpss_get_service_types() ),
						'context'     => array( 'view', 'edit' ),
					),
					'base_price'   => array(
						'description' => __( 'Base price.', 'wp-sell-services' ),
						'type'        => 'number',
						'context'     => array( 'view', 'edit' ),
					),
					'categories'   => array(
						// IDs or slugs. /categories hands the client both and
						// never said which to send back, so rejecting slugs
						// here meant the API refused half of what it published.
						'description' => __( 'Category IDs or slugs.', 'wp-sell-services' ),
						'type'        => 'array',
						'items'       => array( 'type' => array( 'integer', 'string' ) ),
						'context'     => array( 'view', 'edit' ),
					),
					'packages'     => array(
						// Read on create and update and returned on every read; it was never declared.
						'description' => __( 'Pricing packages: name, description, price, delivery_days, revisions.', 'wp-sell-services' ),
						// A list or keyed by tier: clients send both.
						'type'        => array( 'array', 'object' ),
						'context'     => array( 'view', 'edit' ),
					),
					'tags'         => array(
						'description' => __( 'Tags.', 'wp-sell-services' ),
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'context'     => array( 'view', 'edit' ),
					),
				)
			),
		);
	}

	/**
	 * Return the limits that govern how much one service may contain.
	 *
	 * Reads the same wpss_get_service_limits() the web wizard reads, so the two
	 * surfaces cannot drift. -1 means unlimited.
	 *
	 * @since 1.7.1
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response Limits keyed by limit name.
	 */
	public function get_limits( $request ) {
		unset( $request );

		return rest_ensure_response( wpss_get_service_limits() );
	}

	/**
	 * The 404 every service route answers for a service the caller may not see.
	 *
	 * Deliberately the same as "does not exist", so an id cannot be probed.
	 *
	 * @since 1.8.0
	 *
	 * @return WP_Error
	 */
	private function service_not_found(): WP_Error {
		return new WP_Error(
			'not_found',
			__( 'Service not found.', 'wp-sell-services' ),
			array( 'status' => 404 )
		);
	}
}
