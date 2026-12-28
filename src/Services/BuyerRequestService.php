<?php
/**
 * Buyer Request Service
 *
 * Business logic for buyer request management.
 *
 * @package WPSellServices\Services
 * @since   1.0.0
 */

namespace WPSellServices\Services;

use WPSellServices\Checkout\CheckoutIntentService;

use WPSellServices\PostTypes\BuyerRequestPostType;
use WPSellServices\Taxonomies\ServiceCategoryTaxonomy;

defined( 'ABSPATH' ) || exit;

/**
 * BuyerRequestService class.
 *
 * @since 1.0.0
 */
class BuyerRequestService {

	/**
	 * Non-persistent cache group for proposal counts.
	 *
	 * @var string
	 */
	public const PROPOSAL_COUNT_GROUP = 'wpss_proposal_count';


	/**
	 * Request statuses.
	 */
	public const STATUS_OPEN      = 'open';
	public const STATUS_IN_REVIEW = 'in_review';
	public const STATUS_HIRED     = 'hired';
	public const STATUS_EXPIRED   = 'expired';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_CLOSED    = 'closed';

	/**
	 * Budget types.
	 */
	public const BUDGET_FIXED = 'fixed';
	public const BUDGET_RANGE = 'range';

	/**
	 * Proposals table.
	 *
	 * @var string
	 */
	private string $proposals_table;

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->proposals_table = $wpdb->prefix . 'wpss_proposals';
	}

	/**
	 * Create a buyer request.
	 *
	 * @param array<string, mixed> $data Request data.
	 * @return int|false|\WP_Error Post ID, false on validation failure, or WP_Error on insert failure.
	 */
	public function create( array $data ): int|false|\WP_Error {
		$defaults = array(
			'title'           => '',
			'description'     => '',
			'category_id'     => 0,
			'budget_min'      => 0,
			'budget_max'      => 0,
			'delivery_days'   => 0, // The buyer is not asked for one.
			'attachments'     => array(),
			'skills_required' => array(),
			'expires_at'      => '',
		);

		$data = wp_parse_args( $data, $defaults );

		// Validate required fields.
		if ( empty( $data['title'] ) || empty( $data['description'] ) ) {
			return false;
		}

		// A suspended or closed member posts no new request.
		$standing = wpss_account_status_block( get_current_user_id() );

		if ( $standing ) {
			return $standing;
		}

		$bad_budget = $this->refuse_budget( (float) $data['budget_min'], (float) $data['budget_max'] );

		if ( $bad_budget ) {
			return $bad_budget;
		}

		$post_data = array(
			'post_type'    => BuyerRequestPostType::POST_TYPE,
			'post_title'   => sanitize_text_field( $data['title'] ),
			'post_content' => wp_kses_post( $data['description'] ),
			'post_status'  => 'publish',
			'post_author'  => get_current_user_id(),
		);

		$post_id = wp_insert_post( $post_data, true );

		if ( is_wp_error( $post_id ) ) {
			wpss_log( 'Failed to create buyer request: ' . $post_id->get_error_message(), 'error' );
			return new \WP_Error( 'wpss_insert_failed', $post_id->get_error_message() );
		}

		// Save meta.
		$this->save_meta( $post_id, $data );

		// Set category.
		if ( $data['category_id'] ) {
			wp_set_object_terms( $post_id, array( (int) $data['category_id'] ), ServiceCategoryTaxonomy::TAXONOMY );
		}

		/**
		 * Fires when a buyer request is created.
		 *
		 * @since 1.0.0
		 * @param int   $post_id Post ID.
		 * @param array $data    Request data.
		 */
		do_action( 'wpss_buyer_request_created', $post_id, $data );

		return $post_id;
	}

	/**
	 * Update a buyer request.
	 *
	 * @param int                  $request_id Request post ID.
	 * @param array<string, mixed> $data Request data.
	 * @return bool|\WP_Error True on success, or the refusal of a bad budget or a status the buyer cannot set.
	 */
	public function update( int $request_id, array $data ): bool|\WP_Error {
		$request = get_post( $request_id );

		// An offer's terms are the vendor's: no edit door may rewrite them.
		if ( ! $request || $request->post_type !== BuyerRequestPostType::POST_TYPE || wpss_private_offer_locked( $request_id ) ) {
			return false;
		}

		// Only when a budget is sent: an old bad one must not block editing the title.
		if ( isset( $data['budget_min'] ) || isset( $data['budget_max'] ) ) {
			$bad_budget = $this->refuse_budget(
				(float) ( $data['budget_min'] ?? get_post_meta( $request_id, '_wpss_budget_min', true ) ),
				(float) ( $data['budget_max'] ?? get_post_meta( $request_id, '_wpss_budget_max', true ) )
			);

			if ( $bad_budget ) {
				return $bad_budget;
			}
		}

		$current = (string) get_post_meta( $request_id, '_wpss_status', true );
		$renewed = ! empty( $data['expires_at'] ) && strtotime( $data['expires_at'] . ' UTC' ) > time();

		if ( ! empty( $data['status'] ) && ( self::STATUS_HIRED === $current || ( self::STATUS_EXPIRED === $current && self::STATUS_OPEN === $data['status'] && ! $renewed ) ) ) {
			return new \WP_Error(
				'wpss_request_status_locked',
				self::STATUS_HIRED === $current
					? __( 'This request already has a hired seller, so its status cannot change.', 'wp-sell-services' )
					: __( 'This request has expired. Choose a later "Open until" date to open it again.', 'wp-sell-services' ),
				array( 'status' => 409 )
			);
		}

		$post_data = array( 'ID' => $request_id );

		if ( isset( $data['title'] ) ) {
			$post_data['post_title'] = sanitize_text_field( $data['title'] );
		}

		if ( isset( $data['description'] ) ) {
			$post_data['post_content'] = wp_kses_post( $data['description'] );
		}

		if ( count( $post_data ) > 1 ) {
			$result = wp_update_post( $post_data, true );
			if ( is_wp_error( $result ) ) {
				wpss_log( "Failed to update buyer request {$request_id}: " . $result->get_error_message(), 'error' );
				return false;
			}
		}

		// Status goes through update_status(): its allow-list and its changed hook.
		$new_status = isset( $data['status'] ) ? sanitize_key( $data['status'] ) : '';
		unset( $data['status'] );

		// Update meta.
		$this->save_meta( $request_id, $data );

		// A later date opens an expired request again. One the buyer had also closed goes back to closed, so Reopen works on it.
		if ( $renewed && self::STATUS_EXPIRED === $current ) {
			$this->update_status( $request_id, 'publish' === get_post_status( $request_id ) ? self::STATUS_OPEN : self::STATUS_CLOSED );
		}

		if ( '' !== $new_status && ( ! in_array( $new_status, self::get_buyer_settable_statuses(), true ) || ! $this->update_status( $request_id, $new_status ) ) ) {
			return false;
		}

		// Update category. Accept both 'category_id' and 'category' keys.
		$category_id = $data['category_id'] ?? ( $data['category'] ?? null );
		if ( null !== $category_id && (int) $category_id > 0 ) {
			wp_set_object_terms( $request_id, array( (int) $category_id ), ServiceCategoryTaxonomy::TAXONOMY );
		}

		/**
		 * Fires when a buyer request is updated.
		 *
		 * @since 1.0.0
		 * @param int   $request_id Request post ID.
		 * @param array $data       Updated data.
		 */
		do_action( 'wpss_buyer_request_updated', $request_id, $data );

		return true;
	}

	/**
	 * Whether nobody but its author has acted on a request: no proposal was ever made on it.
	 *
	 * Deliberately not the request's status: the author can change that, and a
	 * gate must rest on something they cannot. A hired request always has a
	 * proposal behind it. Withdrawn proposals count - the vendor read the brief.
	 *
	 * @since 1.8.0
	 *
	 * @param int $request_id Request post ID.
	 * @return bool
	 */
	public function is_untouched( int $request_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a destructive step must not trust a cached count.
		return ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}wpss_proposals WHERE request_id = %d LIMIT 1", $request_id ) );
	}

	/**
	 * Whether a file belongs to a request somebody else has already acted on.
	 *
	 * For anything that deletes media: such a file is the brief a proposal or
	 * an order was written against, and must outlive the buyer's change of mind.
	 * Looked up from the file, across every request that lists it, whoever
	 * wrote the request and however old it is.
	 *
	 * @since 1.8.0
	 *
	 * @param int $attachment_id Media ID.
	 * @return bool
	 */
	public function is_file_locked( int $attachment_id ): bool {
		global $wpdb;

		// Every request this file was ever attached to, stamped on the file by
		// save_meta(). Taking the file off a request's list does not remove the
		// stamp, so unlisting it first cannot unlock a delete.
		$requests = array_map( 'absint', (array) get_post_meta( $attachment_id, '_wpss_request_id', false ) );

		// Files attached before the stamp existed: found through the list.
		// The LIKE only narrows - in the serialized list an array position is
		// written the same way as a file ID, and a request lists its own
		// author's files only - so both are confirmed below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a destructive step must not trust a cache.
		$listing = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wpss_attachments' AND meta_value LIKE %s",
				'%' . $wpdb->esc_like( 'i:' . $attachment_id . ';' ) . '%'
			)
		);
		$owner   = (int) get_post_field( 'post_author', $attachment_id );

		foreach ( $listing as $request_id ) {
			$listed = array_map( 'absint', (array) get_post_meta( (int) $request_id, '_wpss_attachments', true ) );

			if ( in_array( $attachment_id, $listed, true ) && (int) get_post_field( 'post_author', (int) $request_id ) === $owner ) {
				$requests[] = (int) $request_id;
			}
		}

		foreach ( array_unique( array_filter( $requests ) ) as $request_id ) {
			if ( BuyerRequestPostType::POST_TYPE === get_post_type( $request_id ) && ! $this->is_untouched( (int) $request_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Refuse a budget below zero, or a minimum above the maximum. No maximum (0) means open-ended.
	 *
	 * @since 2.1.1
	 *
	 * @param float $min Minimum budget.
	 * @param float $max Maximum budget.
	 * @return \WP_Error|null Refusal, or null when acceptable.
	 */
	private function refuse_budget( float $min, float $max ): ?\WP_Error {
		if ( $min < 0 || $max < 0 ) {
			return new \WP_Error( 'wpss_invalid_budget', __( 'A budget cannot be below zero.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		if ( $max > 0 && $min > $max ) {
			return new \WP_Error( 'wpss_invalid_budget', __( 'Minimum budget cannot be greater than maximum budget.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}

		return null;
	}

	/**
	 * Save request meta.
	 *
	 * @param int                  $request_id Request post ID.
	 * @param array<string, mixed> $data Meta data.
	 * @return void
	 */
	private function save_meta( int $request_id, array $data ): void {
		// Forms post min and max only. A max above the min is a range; leaving the type at
		// "fixed" made the request page show the minimum alone.
		if ( empty( $data['budget_type'] ) && isset( $data['budget_min'], $data['budget_max'] ) ) {
			$data['budget_type'] = (float) $data['budget_max'] > (float) $data['budget_min'] ? self::BUDGET_RANGE : self::BUDGET_FIXED;
		}

		$meta_fields = array(
			'budget_type'   => 'sanitize_key',
			'budget_min'    => 'floatval',
			'budget_max'    => 'floatval',
			'delivery_days' => 'absint',
			'expires_at'    => 'sanitize_text_field',
		);

		foreach ( $meta_fields as $field => $sanitize ) {
			if ( isset( $data[ $field ] ) ) {
				update_post_meta( $request_id, '_wpss_' . $field, $sanitize( $data[ $field ] ) );
			}
		}

		// Handle arrays.
		if ( isset( $data['attachments'] ) && is_array( $data['attachments'] ) ) {
			// Only files the request's author uploaded: an ID is just a number,
			// and the request page links whatever is listed here.
			$author = (int) get_post_field( 'post_author', $request_id );
			$owned  = static fn( int $id ) => $id && 'attachment' === get_post_type( $id ) && (int) get_post_field( 'post_author', $id ) === $author;
			$before = array_map( 'absint', (array) get_post_meta( $request_id, '_wpss_attachments', true ) );
			$files  = array_values( array_filter( array_unique( array_map( 'absint', $data['attachments'] ) ), $owned ) );

			// Once a vendor has proposed, the files already on the request are
			// the brief that proposal was priced against: they stay on it. New
			// files can still be added (owner decision, Basecamp 10377676994).
			if ( ! $this->is_untouched( $request_id ) ) {
				$files = array_values( array_unique( array_merge( $before, $files ) ) );
			}

			// Stamp the request on each file, kept and leaving alike, before the
			// list changes: is_file_locked() reads the stamp, not the list.
			foreach ( array_unique( array_merge( $before, $files ) ) as $file ) {
				if ( $owned( $file ) && ! in_array( $request_id, array_map( 'absint', (array) get_post_meta( $file, '_wpss_request_id', false ) ), true ) ) {
					add_post_meta( $file, '_wpss_request_id', $request_id );
				}
			}

			update_post_meta( $request_id, '_wpss_attachments', $files );

			// A file taken off the request is deleted, not just unlisted: it sat
			// in the public uploads folder and its link kept working (Basecamp
			// 10377676994). Only a file uploaded for a request by this author -
			// never a profile photo or portfolio image passed in by ID - and never
			// one that was ever attached to a request a vendor has proposed on.
			// The lock is asked per file, at the moment of deleting it.
			foreach ( array_diff( $before, $files ) as $file ) {
				if ( $owned( $file ) && 'request' === get_post_meta( $file, '_wpss_upload_context', true ) && ! $this->is_file_locked( (int) $file ) ) {
					wp_delete_attachment( $file, true );
				}
			}
		}

		if ( isset( $data['skills_required'] ) && is_array( $data['skills_required'] ) ) {
			update_post_meta( $request_id, '_wpss_skills_required', array_map( 'sanitize_text_field', $data['skills_required'] ) );
		}

		// Set default status if not set.
		if ( ! get_post_meta( $request_id, '_wpss_status', true ) ) {
			update_post_meta( $request_id, '_wpss_status', self::STATUS_OPEN );
		}

		// Set default expiry if not set.
		if ( ! get_post_meta( $request_id, '_wpss_expires_at', true ) && empty( $data['expires_at'] ) ) {
			$default_days = (int) get_option( 'wpss_request_expiry_days', 30 );
			$expires_at   = wpss_datetime_input_to_utc( wpss_date_label( strtotime( "+{$default_days} days" ), '', 'Y-m-d' ) . ' 23:59:59' );
			update_post_meta( $request_id, '_wpss_expires_at', $expires_at );
		}
	}

	/**
	 * Get buyer request.
	 *
	 * @param int $request_id Request post ID.
	 * @return object|null Request object or null.
	 */
	public function get( int $request_id ): ?object {
		$post = get_post( $request_id );

		if ( ! $post || $post->post_type !== BuyerRequestPostType::POST_TYPE ) {
			return null;
		}

		return $this->format_request( $post );
	}

	/**
	 * Format request post with meta.
	 *
	 * @param \WP_Post $post Post object.
	 * @return object Formatted request.
	 */
	private function format_request( \WP_Post $post ): object {
		$request = (object) array(
			'id'              => $post->ID,
			'title'           => $post->post_title,
			'description'     => $post->post_content,
			'author_id'       => (int) $post->post_author,
			'status'          => get_post_meta( $post->ID, '_wpss_status', true ) ?: self::STATUS_OPEN,
			'budget_type'     => get_post_meta( $post->ID, '_wpss_budget_type', true ) ?: self::BUDGET_FIXED,
			'budget_min'      => (float) get_post_meta( $post->ID, '_wpss_budget_min', true ),
			'budget_max'      => (float) get_post_meta( $post->ID, '_wpss_budget_max', true ),
			'delivery_days'   => (int) get_post_meta( $post->ID, '_wpss_delivery_days', true ),
			'attachments'     => get_post_meta( $post->ID, '_wpss_attachments', true ) ?: array(),
			'skills_required' => get_post_meta( $post->ID, '_wpss_skills_required', true ) ?: array(),
			'expires_at'      => get_post_meta( $post->ID, '_wpss_expires_at', true ),
			'created_at'      => $post->post_date_gmt, // UTC: REST stamps it +00:00.
			'proposal_count'  => $this->get_proposal_count( $post->ID ),
		);

		// Get category.
		$categories        = wp_get_post_terms( $post->ID, ServiceCategoryTaxonomy::TAXONOMY );
		$request->category = ( ! is_wp_error( $categories ) && ! empty( $categories ) ) ? $categories[0] : null;

		return $request;
	}

	/**
	 * THE definition of "a request a buyer can still be offered on".
	 *
	 * Open AND not past its expiry (a request with no expiry never expires).
	 *
	 * It lives here because it was previously expressed twice: this service had
	 * the full rule, while the wpss/buyer-requests block re-implemented it with
	 * the status clause only. The block therefore listed EXPIRED requests that
	 * [wpss_buyer_requests] correctly hid - a seller could open one and pitch
	 * for work that had already closed. Any surface listing open requests asks
	 * this instead of writing the clause again.
	 *
	 * @since 1.5.1
	 *
	 * @return array<mixed> meta_query fragment.
	 */
	public static function open_meta_query(): array {
		return array(
			'relation' => 'AND',
			array(
				'key'     => '_wpss_status',
				'value'   => self::STATUS_OPEN,
				'compare' => '=',
			),
			array(
				'relation' => 'OR',
				array(
					'key'     => '_wpss_expires_at',
					'value'   => current_time( 'mysql', true ), // expires_at is stored in UTC.
					'compare' => '>',
					'type'    => 'DATETIME',
				),
				array(
					'key'     => '_wpss_expires_at',
					'compare' => 'NOT EXISTS',
				),
			),
		);
	}

	/**
	 * Open requests per category, a subcategory's counted in its parent too.
	 *
	 * One grouped query for the requests sidebar, which ran a WP_Query per
	 * category and listed categories with no open request as "(0)" - the
	 * category list is shared with services, so hide_empty counted services
	 * (Basecamp 10337197376). Same conditions as open_meta_query().
	 *
	 * @since 1.8.0
	 *
	 * @return array<int, int> Term ID => open requests.
	 */
	public static function count_open_by_category(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID AS request_id, tt.term_id
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'wpss_service_category'
				INNER JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = '_wpss_status' AND st.meta_value = %s
				LEFT JOIN {$wpdb->postmeta} ex ON ex.post_id = p.ID AND ex.meta_key = '_wpss_expires_at'
				WHERE p.post_type = 'wpss_request' AND p.post_status = 'publish'
					AND ( ex.meta_id IS NULL OR CAST( ex.meta_value AS DATETIME ) > %s )
				",
				self::STATUS_OPEN,
				current_time( 'mysql', true )
			)
		);

		// One request counts once per category it sits in or under: a request
		// filed in both a parent and its child must not count twice in the parent.
		$terms_by_request = array();
		foreach ( (array) $rows as $row ) {
			$term_id = (int) $row->term_id;
			$terms_by_request[ (int) $row->request_id ][ $term_id ] = true;
			foreach ( get_ancestors( $term_id, 'wpss_service_category', 'taxonomy' ) as $ancestor ) {
				$terms_by_request[ (int) $row->request_id ][ (int) $ancestor ] = true;
			}
		}

		$counts = array();
		foreach ( $terms_by_request as $term_ids ) {
			foreach ( array_keys( $term_ids ) as $term_id ) {
				$counts[ $term_id ] = ( $counts[ $term_id ] ?? 0 ) + 1;
			}
		}

		return $counts;
	}

	/**
	 * Get open requests.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<object> Array of requests.
	 */
	public function get_open( array $args = array() ): array {
		$query = new \WP_Query( self::open_query_args( $args ) );

		$requests = array();
		foreach ( $query->posts as $post ) {
			$requests[] = $this->format_request( $post );
		}

		return $requests;
	}

	/**
	 * THE query that lists open requests, as WP_Query arguments.
	 *
	 * Where open_meta_query() above settles what "open" MEANS, this settles how the
	 * list is actually built - paging, category, budget bounds, ordering - so
	 * that a caller needing the WP_Query itself (to run a loop, to read
	 * max_num_pages) does not have to restate any of it.
	 *
	 * Why this exists as well: get_open() returns flattened objects from
	 * format_request(), which is what [wpss_buyer_requests] wanted, but the
	 * shared content-request-card.php template is loop-based and needs real
	 * posts. Without this, the block had to rebuild the query by hand - and it
	 * did, which is precisely how it came to omit the expiry half of the rule.
	 * Both surfaces now build from this one definition.
	 *
	 * Ordering is sanitised HERE rather than at each call site: `order` is
	 * allow-listed to ASC/DESC and `orderby` passed through sanitize_key(),
	 * because both surfaces previously handed user input straight to WP_Query.
	 *
	 * @since 1.5.1
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<string, mixed> WP_Query arguments.
	 */
	public static function open_query_args( array $args = array() ): array {
		$defaults = array(
			'posts_per_page' => 20,
			'paged'          => 1,
			'category_id'    => 0,
			'budget_min'     => 0,
			'budget_max'     => 0,
			'order_by'       => 'date',
			'order'          => 'DESC',
		);

		$args = wp_parse_args( $args, $defaults );

		$order = strtoupper( (string) $args['order'] );
		if ( ! in_array( $order, array( 'ASC', 'DESC' ), true ) ) {
			$order = 'DESC';
		}

		$query_args = array(
			'post_type'      => BuyerRequestPostType::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => (int) $args['posts_per_page'],
			'paged'          => max( 1, (int) $args['paged'] ),
			'orderby'        => sanitize_key( (string) $args['order_by'] ),
			'order'          => $order,
			'meta_query'     => self::open_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		);

		// Filter by category.
		if ( $args['category_id'] ) {
			$query_args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => ServiceCategoryTaxonomy::TAXONOMY,
					'field'    => 'term_id',
					'terms'    => array( (int) $args['category_id'] ),
				),
			);
		}

		// Filter by budget.
		if ( $args['budget_min'] > 0 ) {
			$query_args['meta_query'][] = array(
				'key'     => '_wpss_budget_min',
				'value'   => $args['budget_min'],
				'compare' => '>=',
				'type'    => 'DECIMAL',
			);
		}

		if ( $args['budget_max'] > 0 ) {
			$query_args['meta_query'][] = array(
				'key'     => '_wpss_budget_max',
				'value'   => $args['budget_max'],
				'compare' => '<=',
				'type'    => 'DECIMAL',
			);
		}

		return $query_args;
	}

	/**
	 * Get requests by buyer.
	 *
	 * @param int                  $user_id User ID.
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<object> Array of requests.
	 */
	public function get_by_buyer( int $user_id, array $args = array() ): array {
		$defaults = array(
			'posts_per_page' => 20,
			'paged'          => 1,
			'status'         => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$query_args = array(
			'post_type'      => BuyerRequestPostType::POST_TYPE,
			'post_status'    => 'publish',
			'author'         => $user_id,
			'posts_per_page' => $args['posts_per_page'],
			'paged'          => $args['paged'],
		);

		if ( $args['status'] ) {
			$query_args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'   => '_wpss_status',
					'value' => $args['status'],
				),
			);
		}

		$query = new \WP_Query( $query_args );

		$requests = array();
		foreach ( $query->posts as $post ) {
			$requests[] = $this->format_request( $post );
		}

		return $requests;
	}

	/**
	 * Statuses a buyer may set by hand (REST PUT, app). Hired is only reached
	 * by accepting a proposal, and expired by the expiry job.
	 *
	 * @since 1.9.3
	 *
	 * @return array<int, string>
	 */
	public static function get_buyer_settable_statuses(): array {
		return array( self::STATUS_OPEN, self::STATUS_CLOSED );
	}

	/**
	 * Update request status.
	 *
	 * @param int    $request_id Request post ID.
	 * @param string $status New status.
	 * @return bool True on success.
	 */
	public function update_status( int $request_id, string $status ): bool {
		$valid_statuses = array(
			self::STATUS_OPEN,
			self::STATUS_IN_REVIEW,
			self::STATUS_HIRED,
			self::STATUS_EXPIRED,
			self::STATUS_CANCELLED,
			self::STATUS_CLOSED,
		);

		if ( ! in_array( $status, $valid_statuses, true ) ) {
			return false;
		}

		$old_status = get_post_meta( $request_id, '_wpss_status', true );

		update_post_meta( $request_id, '_wpss_status', $status );

		/**
		 * Fires when request status changes.
		 *
		 * @since 1.0.0
		 * @param int    $request_id Request post ID.
		 * @param string $status     New status.
		 * @param string $old_status Old status.
		 */
		do_action( 'wpss_buyer_request_status_changed', $request_id, $status, $old_status );

		return true;
	}

	/**
	 * Mark request as hired.
	 *
	 * @param int $request_id Request post ID.
	 * @param int $vendor_id Hired vendor ID.
	 * @param int $proposal_id Accepted proposal ID.
	 * @return bool True on success.
	 */
	public function mark_hired( int $request_id, int $vendor_id, int $proposal_id ): bool {
		update_post_meta( $request_id, '_wpss_hired_vendor_id', $vendor_id );
		update_post_meta( $request_id, '_wpss_accepted_proposal_id', $proposal_id );

		return $this->update_status( $request_id, self::STATUS_HIRED );
	}

	/**
	 * How many proposals a request has: every proposal except withdrawn ones.
	 *
	 * The one count every surface shows - archive card, single page, buyer
	 * dashboard, REST. The card used to read `_wpss_proposal_count` meta that
	 * only the demo seeder wrote, so every real request read "Proposals 0"
	 * (Basecamp 10337193560). Lists are primed in one query by
	 * prime_proposal_counts(), so a page of cards costs one query, not one each.
	 *
	 * @param int $request_id Request post ID.
	 * @return int Proposal count.
	 */
	public function get_proposal_count( int $request_id ): int {
		$count = wp_cache_get( $request_id, self::PROPOSAL_COUNT_GROUP, false, $found );

		if ( ! $found ) {
			self::prime_proposal_counts( array( $request_id ) );
			$count = wp_cache_get( $request_id, self::PROPOSAL_COUNT_GROUP );
		}

		return (int) $count;
	}

	/**
	 * Count proposals for many requests in one query.
	 *
	 * The cache group is non-persistent (see Plugin), so a count lives for one
	 * request and never needs invalidating when a proposal is sent or withdrawn.
	 *
	 * @param int[] $request_ids Request post IDs.
	 * @return void
	 */
	public static function prime_proposal_counts( array $request_ids ): void {
		global $wpdb;

		$request_ids = array_values( array_unique( array_filter( array_map( 'intval', $request_ids ) ) ) );

		if ( ! $request_ids ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $request_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached per request below.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
				"SELECT request_id, COUNT(*) AS n FROM {$wpdb->prefix}wpss_proposals WHERE request_id IN ({$placeholders}) AND status != 'withdrawn' GROUP BY request_id",
				...$request_ids
			),
			OBJECT_K
		);

		foreach ( $request_ids as $id ) {
			wp_cache_set( $id, isset( $rows[ $id ] ) ? (int) $rows[ $id ]->n : 0, self::PROPOSAL_COUNT_GROUP );
		}
	}

	/**
	 * Prime proposal counts for any list of requests (the_posts filter).
	 *
	 * @param \WP_Post[] $posts Posts the query found.
	 * @return \WP_Post[]
	 */
	public static function prime_proposal_counts_for_posts( $posts ) {
		if ( is_array( $posts ) && $posts ) {
			$ids = array();
			foreach ( $posts as $post ) {
				if ( $post instanceof \WP_Post && BuyerRequestPostType::POST_TYPE === $post->post_type ) {
					$ids[] = $post->ID;
				}
			}
			self::prime_proposal_counts( $ids );
		}

		return $posts;
	}

	/**
	 * Expire old requests.
	 *
	 * @return int Number of expired requests.
	 */
	public function expire_old_requests(): int {
		$args = array(
			'post_type'      => BuyerRequestPostType::POST_TYPE,
			'post_status'    => array( 'publish', 'private' ), // Private offers expire on the same sweep.

			/*
			 * Bounded per run; the next cron tick picks up the rest.
			 *
			 * The sniff exists to stop a page render asking for an unbounded set.
			 * This is a cron sweep whose whole job is to walk old rows in batches,
			 * and 200 with `fields => ids` is the batch size, not a page size - a
			 * smaller number would just mean more ticks to drain the same backlog.
			 */
			'posts_per_page' => 100, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Cron batch size, not a query for display.
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'AND',
				array(
					'key'   => '_wpss_status',
					'value' => self::STATUS_OPEN,
				),
				array(
					'key'     => '_wpss_expires_at',
					'value'   => current_time( 'mysql', true ), // expires_at is stored in UTC.
					'compare' => '<',
					'type'    => 'DATETIME',
				),
			),
		);

		$request_ids = get_posts( $args );
		$count       = 0;

		foreach ( $request_ids as $request_id ) {
			if ( $this->update_status( $request_id, self::STATUS_EXPIRED ) ) {
				++$count;

				if ( wpss_is_private_offer( (int) $request_id ) ) {
					/**
					 * Fires when a private offer expires unanswered.
					 *
					 * @since 2.0.0
					 *
					 * @param int $proposal_id The offer's proposal ID.
					 * @param int $request_id  The hidden request ID.
					 */
					do_action( 'wpss_private_offer_expired', (int) get_post_meta( $request_id, '_wpss_private_offer_proposal', true ), (int) $request_id );
				}
			}
		}

		return $count;
	}

	/**
	 * Search requests.
	 *
	 * @param string               $search Search term.
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<object> Array of requests.
	 */
	public function search( string $search, array $args = array() ): array {
		$defaults = array(
			'posts_per_page' => 20,
			'paged'          => 1,
			'status'         => self::STATUS_OPEN,
		);

		$args = wp_parse_args( $args, $defaults );

		$query_args = array(
			'post_type'      => BuyerRequestPostType::POST_TYPE,
			'post_status'    => 'publish',
			's'              => $search,
			'posts_per_page' => $args['posts_per_page'],
			'paged'          => $args['paged'],
		);

		if ( $args['status'] ) {
			$query_args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'   => '_wpss_status',
					'value' => $args['status'],
				),
			);
		}

		$query = new \WP_Query( $query_args );

		$requests = array();
		foreach ( $query->posts as $post ) {
			$requests[] = $this->format_request( $post );
		}

		return $requests;
	}

	/**
	 * The answer when a proposal is no longer the one the buyer accepted.
	 *
	 * @since 2.1.1
	 *
	 * @param object $proposal The proposal now.
	 * @param bool   $price    Whether the price is what changed.
	 * @return array<string, mixed>
	 */
	private function proposal_changed( object $proposal, bool $price = false ): array {
		return array(
			'success' => false,
			'code'    => 'wpss_proposal_changed',
			'message' => $price
				/* translators: %s: the new price */
				? sprintf( __( 'The seller changed the price to %s. Please check the proposal and accept it again.', 'wp-sell-services' ), wp_strip_all_tags( wpss_format_price( (float) $proposal->proposed_price ) ) )
				: __( 'The seller changed this proposal. Please check it and accept it again.', 'wp-sell-services' ),
			'price'   => (float) $proposal->proposed_price,
			'status'  => 409,
		);
	}

	/**
	 * Convert accepted proposal to order.
	 *
	 * Creates a service order from an accepted buyer request proposal.
	 *
	 * @param int        $request_id     Request post ID.
	 * @param int        $proposal_id    Proposal ID to accept.
	 * @param float|null $expected_price The price the buyer was shown; null = not checked.
	 * @param string     $expected_terms ProposalService::terms_version() the buyer was shown; '' = not checked.
	 * @return array Result with success status and order_id if successful.
	 */
	public function convert_to_order( int $request_id, int $proposal_id, ?float $expected_price = null, string $expected_terms = '' ): array {
		$request = $this->get( $request_id );

		if ( ! $request ) {
			return array(
				'success' => false,
				'message' => __( 'Buyer request not found.', 'wp-sell-services' ),
			);
		}

		// An offer past its window cannot be accepted, even before the daily sweep closes it.
		if ( wpss_is_private_offer( $request_id ) && wpss_private_offer_is_expired( $request_id ) ) {
			return array(
				'success' => false,
				'message' => __( 'This offer has expired. Ask the seller to send a new one.', 'wp-sell-services' ),
			);
		}

		// Verify request is open or in review.
		if ( ! in_array( $request->status, array( self::STATUS_OPEN, self::STATUS_IN_REVIEW ), true ) ) {
			return array(
				'success' => false,
				'message' => __( 'This request is no longer accepting proposals.', 'wp-sell-services' ),
			);
		}

		// Get proposal.
		$proposal_service = new ProposalService();
		$proposal         = $proposal_service->get( $proposal_id );

		if ( ! $proposal ) {
			return array(
				'success' => false,
				'message' => __( 'Proposal not found.', 'wp-sell-services' ),
			);
		}

		// Verify proposal belongs to this request.
		if ( (int) $proposal->request_id !== $request_id ) {
			return array(
				'success' => false,
				'message' => __( 'Proposal does not belong to this request.', 'wp-sell-services' ),
			);
		}

		// Verify proposal is pending.
		if ( ProposalService::STATUS_PENDING !== $proposal->status ) {
			return array(
				'success' => false,
				'message' => __( 'This proposal has already been processed.', 'wp-sell-services' ),
			);
		}

		// The seller changed the offer after this buyer saw it: show the new one before anything is agreed.
		if ( null !== $expected_price && wpss_amount_to_minor_units( $expected_price, wpss_get_currency() ) !== wpss_amount_to_minor_units( (float) $proposal->proposed_price, wpss_get_currency() ) ) {
			return $this->proposal_changed( $proposal, true );
		}

		$terms = ProposalService::terms_version( $proposal );

		if ( '' !== $expected_terms && $expected_terms !== $terms ) {
			return $this->proposal_changed( $proposal );
		}

		// Both sides must be in good standing: an accepted proposal is a new
		// purchase and new work, whichever door (AJAX, REST, CLI) it came through.
		$standing = wpss_account_status_block( (int) $request->author_id );

		if ( $standing ) {
			return array(
				'success' => false,
				'message' => $standing->get_error_message(),
				'status'  => 403,
			);
		}

		// The vendor's own wording says "Your vendor account", which the buyer who
		// clicked Accept must not be told about themselves.
		if ( wpss_vendor_status_block( (int) $proposal->vendor_id ) ) {
			return array(
				'success' => false,
				'message' => __( 'This seller cannot take new work right now, so the proposal cannot be accepted.', 'wp-sell-services' ),
				'status'  => 403,
			);
		}

		global $wpdb;
		$orders_table = $wpdb->prefix . 'wpss_orders';

		// Generate order number.
		$order_number = wpss_generate_order_number();

		// Calculate delivery deadline.
		$delivery_days = $proposal->proposed_days ?: $request->delivery_days ?: 7;
		$deadline      = gmdate( 'Y-m-d H:i:s', strtotime( "+{$delivery_days} days" ) );

		// Snapshot the proposal details at order creation time.
		$proposal_snapshot = array_filter(
			[
				'proposed_price' => $proposal->proposed_price,
				'proposed_days'  => $proposal->proposed_days ?? null,
				'contract_type'  => $proposal->contract_type ?? ProposalService::CONTRACT_TYPE_FIXED,
				'cover_letter'   => $proposal->cover_letter ?? '',
				'request_title'  => $request->title,
				'request_budget' => $request->budget ?? null,
			]
		);

		// Milestone-contract proposals create a $0 parent in_progress on
		// acceptance — the buyer never sees a parent checkout, money flows
		// entirely through the milestone sub-orders. Fixed-price proposals
		// keep the existing pending_payment behaviour so the buyer goes
		// through the standard pay_order checkout.
		$is_milestone_contract = isset( $proposal->contract_type ) && ProposalService::CONTRACT_TYPE_MILESTONE === $proposal->contract_type;

		// A phased project is due when its paid phase is (MilestoneService::sync_contract()); nothing is paid yet.
		$deadline = $is_milestone_contract ? null : $deadline;

		// Priced and split the way a catalog order is: tax through the checkout
		// intent's line pricing, commission locked at creation through the one
		// breakdown authority. Both used to be skipped here, so a proposal
		// order carried no tax and took whatever rate applied at completion.
		$parent_subtotal = $is_milestone_contract ? 0.0 : (float) $proposal->proposed_price;
		$parent_service  = isset( $proposal->service_id ) ? (int) $proposal->service_id : 0;
		$line            = CheckoutIntentService::price_line( $parent_service, $parent_subtotal, 0.0, (int) $proposal->vendor_id, (int) $request->author_id );
		$breakdown       = CommissionService::compute_breakdown(
			(float) $line['net'],
			(object) array(
				'id'         => 0,
				'vendor_id'  => (int) $proposal->vendor_id,
				'service_id' => $parent_service,
			)
		);
		$parent_total    = $line['total'];

		$parent_status         = $is_milestone_contract ? 'in_progress' : 'pending_payment';
		$parent_payment_status = $is_milestone_contract ? 'paid' : 'pending';
		$parent_paid_at        = $is_milestone_contract ? current_time( 'mysql', true ) : null;
		$parent_started_at     = $is_milestone_contract ? current_time( 'mysql', true ) : null;

		// Wrap the parent insert + (optional) milestone bulk-create in a
		// single transaction so a partial failure does not leave the order
		// half-built — buyers and sellers cannot be allowed to see a
		// project that is missing some of its predefined phases.
		$wpdb->query( 'START TRANSACTION' );

		// Lock every proposal on this request so a second accept (same
		// proposal double-clicked, or a rival proposal from another tab) waits
		// here, then re-check under the lock. The checks above ran on a stale
		// read; only this one decides.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$locked = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, status FROM {$this->proposals_table} WHERE request_id = %d FOR UPDATE",
				$request_id
			)
		);
		$mine   = array_values( array_filter( $locked, static fn( $row ) => (int) $row->id === $proposal_id ) );
		$taken  = array_filter( $locked, static fn( $row ) => ProposalService::STATUS_ACCEPTED === $row->status );

		if ( empty( $mine ) || ProposalService::STATUS_PENDING !== $mine[0]->status || ! empty( $taken ) ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => __( 'This proposal has already been processed.', 'wp-sell-services' ),
			);
		}

		// Changed between the read above and this lock: the order below would use the old terms.
		$now = $proposal_service->get( $proposal_id );
		if ( ! $now || ProposalService::terms_version( $now ) !== $terms ) {
			$wpdb->query( 'ROLLBACK' );
			return $this->proposal_changed( $now ?? $proposal );
		}

		// Claim the proposal inside the transaction so the row the next caller
		// reads under its lock is already accepted.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$this->proposals_table,
			array(
				'status'     => ProposalService::STATUS_ACCEPTED,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $proposal_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$result = $wpdb->insert(
			$orders_table,
			array(
				'order_number'       => $order_number,
				'customer_id'        => $request->author_id,
				'vendor_id'          => $proposal->vendor_id,
				'service_id'         => $parent_service,
				'package_id'         => null,
				'addons'             => wp_json_encode( array() ),
				'platform'           => 'request',
				'platform_order_id'  => $request_id,
				'subtotal'           => $parent_subtotal,
				'addons_total'       => 0,
				'total'              => $parent_total,
				'currency'           => wpss_get_currency(),
				'commission_rate'    => $breakdown['commission_rate'],
				'platform_fee'       => $breakdown['platform_fee'],
				'vendor_earnings'    => $breakdown['vendor_earnings'],
				'status'             => $parent_status,
				'delivery_deadline'  => $deadline,
				'original_deadline'  => $deadline,
				'payment_status'     => $parent_payment_status,
				'paid_at'            => $parent_paid_at,
				'started_at'         => $parent_started_at,
				'revisions_included' => (int) apply_filters( 'wpss_proposal_order_revisions', 2, $proposal, $request ),
				'revisions_used'     => 0,
				'created_at'         => current_time( 'mysql', true ),
				'updated_at'         => current_time( 'mysql', true ),
				'meta'               => wp_json_encode(
					array_filter(
						[
							'proposal_snapshot' => $proposal_snapshot,
							'contract_type'     => $proposal->contract_type ?? ProposalService::CONTRACT_TYPE_FIXED,
							...wpss_order_tax_meta( (float) $line['tax_rate'], (float) $line['tax'], (bool) $line['tax_included'], (string) ( $line['tax_label'] ?? '' ), $line ),
						]
					)
				),
			),
			// One format per column, in column order. A 27th entry here once
			// shifted created_at onto a %d and every proposal order was born
			// with created_at 0000-00-00 00:00:00.
			array( '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%f', '%f', '%f', '%s', '%f', '%f', '%f', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);

		if ( ! $result ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'success' => false,
				'message' => __( 'Failed to create order. Please try again.', 'wp-sell-services' ),
			);
		}

		$order_id = (int) $wpdb->insert_id;

		// For milestone contracts, pre-create every predefined phase as a
		// pending_payment sub-order. Each row carries an `is_contract_milestone`
		// flag so the abandon-cleanup cron skips them — long projects must not
		// lose phases because the buyer is slow on phase 4.
		if ( $is_milestone_contract ) {
			$milestones = is_array( $proposal->milestones ?? null ) ? $proposal->milestones : array();
			if ( empty( $milestones ) ) {
				$wpdb->query( 'ROLLBACK' );
				return array(
					'success' => false,
					'message' => __( 'This phased proposal has no phases defined.', 'wp-sell-services' ),
				);
			}

			$milestone_service = new MilestoneService();
			// Collect the created milestone IDs so we can fire the
			// `wpss_milestone_proposed` hook (and thus the buyer's
			// notification + email) ONLY after the outer transaction
			// commits. If we fire inside the transaction and a later
			// milestone fails the rollback would leave the buyer with
			// phantom emails containing Pay Now links for rows that no
			// longer exist.
			$created_milestone_ids = array();
			foreach ( $milestones as $row ) {
				$ms_result = $milestone_service->propose(
					$order_id,
					(int) $proposal->vendor_id,
					(string) ( $row['title'] ?? '' ),
					(string) ( $row['description'] ?? '' ),
					(float) ( $row['amount'] ?? 0 ),
					(int) ( $row['days'] ?? 0 ),
					(string) ( $row['deliverables'] ?? '' ),
					true, // mark as contract milestone — abandon-cron will skip these.
					false // defer wpss_milestone_proposed until after COMMIT.
				);
				if ( ! $ms_result['success'] ) {
					$wpdb->query( 'ROLLBACK' );
					return array(
						'success' => false,
						'message' => sprintf(
							/* translators: 1: phase title, 2: error message */
							__( 'Could not create phase "%1$s": %2$s', 'wp-sell-services' ),
							$row['title'] ?? '',
							$ms_result['message']
						),
					);
				}
				$created_milestone_ids[] = (int) $ms_result['milestone_id'];
			}
		}

		$wpdb->query( 'COMMIT' );

		// Transaction has committed — now fire the deferred hooks for each
		// predefined milestone so notifications and emails go out with
		// confidence that the underlying rows exist.
		if ( ! empty( $created_milestone_ids ?? array() ) ) {
			foreach ( $created_milestone_ids as $ms_id ) {
				do_action( 'wpss_milestone_proposed', $ms_id, $order_id, (int) $proposal->vendor_id );
			}

			/**
			 * Fires once when an accepted phased proposal has created all of its phases.
			 *
			 * The built-in buyer email and notification hang off this, not off the per-phase hook above, so a
			 * 17-phase contract sends one message instead of seventeen.
			 *
			 * @since 1.9.2
			 *
			 * @param int   $order_id      Parent order ID.
			 * @param int[] $milestone_ids Phase order IDs, in plan order.
			 * @param int   $vendor_id     Seller user ID.
			 */
			do_action( 'wpss_contract_phases_proposed', $order_id, $created_milestone_ids, (int) $proposal->vendor_id );
		}

		// The proposal was claimed inside the transaction; announce it now that
		// the rows exist, and record WHICH order it produced. The column is
		// published in every proposal REST response and was never written, so
		// nothing could get from an accepted proposal to its order.
		do_action( 'wpss_proposal_status_updated', $proposal_id, ProposalService::STATUS_ACCEPTED );
		$proposal_service->link_order( $proposal_id, $order_id );

		// Reject other proposals for this request.
		$proposal_service->reject_other_proposals( $request_id, $proposal_id );

		// Mark request as hired.
		$this->mark_hired( $request_id, $proposal->vendor_id, $proposal_id );

		// Fire proposal accepted hook so the email notification is sent.
		// ProposalService::accept() fires this, but convert_to_order() bypasses accept().
		$wp_request = get_post( $request_id );
		if ( $wp_request ) {
			/**
			 * Fires when a proposal is accepted via order conversion.
			 *
			 * @param int    $proposal_id Proposal ID.
			 * @param object $proposal    Proposal object.
			 * @param object $wp_request  Request post object.
			 */
			do_action( 'wpss_proposal_accepted', $proposal_id, $proposal, $wp_request );
		}

		// Store request details in order meta for reference.
		$req_result = $wpdb->insert(
			$wpdb->prefix . 'wpss_order_requirements',
			array(
				'order_id'     => $order_id,
				'field_data'   => wp_json_encode(
					array(
						'request_title'       => $request->title,
						'request_description' => $request->description,
						'proposal_cover'      => $proposal->cover_letter ?? '',
					)
				),
				'attachments'  => wp_json_encode( wpss_normalize_requirement_attachments( (array) $request->attachments, (int) $request->author_id ) ),
				'submitted_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s' )
		);

		$warnings = array();

		if ( false === $req_result ) {
			wpss_log( "Failed to save requirements for order {$order_id}: " . $wpdb->last_error, 'error' );
			$warnings[] = __( 'Order requirements could not be saved. Please contact support.', 'wp-sell-services' );
		}

		// Create conversation for the order.
		$conversation_service = new ConversationService();
		$conversation_service->create_for_order( $order_id );

		// Notify vendor.
		$notification_service = new NotificationService();
		$notification_service->send(
			$proposal->vendor_id,
			'proposal_accepted',
			array(
				'order_id'      => $order_id,
				'request_id'    => $request_id,
				'proposal_id'   => $proposal_id,
				'request_title' => $request->title ?? ( $wp_request ? $wp_request->post_title : '' ),
				// Same destination as the proposal-accepted email: the seller's
				// sales list, where the new order is waiting.
				'action_url'    => wpss_get_dashboard_url( 'sales' ),
			)
		);

		/**
		 * Fires when a buyer request is converted to an order.
		 *
		 * @since 1.0.0
		 * @param int    $order_id    New order ID.
		 * @param int    $request_id  Request post ID.
		 * @param int    $proposal_id Accepted proposal ID.
		 * @param object $request     Request object.
		 * @param array  $proposal    Proposal data.
		 */
		do_action( 'wpss_request_converted_to_order', $order_id, $request_id, $proposal_id, $request, $proposal );

		$response = array(
			'success'      => true,
			'message'      => __( 'Order created successfully. Proceed to payment.', 'wp-sell-services' ),
			'order_id'     => $order_id,
			'order_number' => $order_number,
		);

		if ( ! empty( $warnings ) ) {
			$response['warnings'] = $warnings;
		}

		return $response;
	}

	/**
	 * Get all buyer requests with filtering.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<object> Array of requests.
	 */
	public function get_all( array $args = array() ): array {
		$defaults = array(
			'posts_per_page' => 20,
			'paged'          => 1,
			'limit'          => 0,
			'offset'         => 0,
			'status'         => self::STATUS_OPEN,
			'category'       => 0,
			'budget_min'     => 0,
			'budget_max'     => 0,
			'search'         => '',
		);

		$args = wp_parse_args( $args, $defaults );

		// Support limit/offset from REST controller.
		if ( $args['limit'] > 0 ) {
			$args['posts_per_page'] = $args['limit'];
		}

		if ( ! empty( $args['search'] ) ) {
			return $this->search( $args['search'], $args );
		}

		$query_args = array(
			'category_id' => $args['category'],
			'budget_min'  => $args['budget_min'],
			'budget_max'  => $args['budget_max'],
		);

		return $this->get_open( array_merge( $args, $query_args ) );
	}

	/**
	 * Count buyer requests matching criteria.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return int Total count.
	 */
	public function count( array $args = array() ): int {
		$query_args = array(
			'post_type'      => BuyerRequestPostType::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'   => '_wpss_status',
					'value' => $args['status'] ?? self::STATUS_OPEN,
				),
			),
		);

		if ( ! empty( $args['search'] ) ) {
			$query_args['s'] = $args['search'];
		}

		if ( ! empty( $args['category'] ) ) {
			$query_args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => ServiceCategoryTaxonomy::TAXONOMY,
					'field'    => 'term_id',
					'terms'    => array( (int) $args['category'] ),
				),
			);
		}

		$query = new \WP_Query( $query_args );
		return $query->found_posts;
	}

	/**
	 * Get buyer requests by user.
	 *
	 * @param int                  $user_id User ID.
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<object> Array of requests.
	 */
	public function get_by_user( int $user_id, array $args = array() ): array {
		$defaults = array(
			'posts_per_page' => 20,
			'paged'          => 1,
			'limit'          => 0,
			'offset'         => 0,
			'status'         => '',
		);

		$args = wp_parse_args( $args, $defaults );

		if ( $args['limit'] > 0 ) {
			$args['posts_per_page'] = $args['limit'];
		}

		return $this->get_by_buyer( $user_id, $args );
	}

	/**
	 * Count buyer requests by user.
	 *
	 * @param int $user_id User ID.
	 * @return int Total count.
	 */
	public function count_by_user( int $user_id ): int {
		$query = new \WP_Query(
			array(
				'post_type'      => BuyerRequestPostType::POST_TYPE,
				'post_status'    => 'publish',
				'author'         => $user_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		return $query->found_posts;
	}

	/**
	 * A buyer's own requests counted by request status, for the dashboard chips.
	 *
	 * Covers the post statuses the dashboard lists (publish, draft, pending). A request with no
	 * status meta reads as open, as everywhere else.
	 *
	 * @since 2.0.0
	 *
	 * @param int $user_id Buyer user ID.
	 * @return array<string, int> Status => count.
	 */
	public function count_by_author_grouped( int $user_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one GROUP BY, bounded by one author.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE( NULLIF( st.meta_value, '' ), %s ) AS status, COUNT(*) AS n
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = '_wpss_status'
				WHERE p.post_type = %s AND p.post_author = %d AND p.post_status IN ( 'publish', 'draft', 'pending' )
				GROUP BY 1",
				self::STATUS_OPEN,
				BuyerRequestPostType::POST_TYPE,
				$user_id
			)
		);

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row->status ] = (int) $row->n;
		}

		return $counts;
	}

	/**
	 * Meta query selecting requests in the given statuses; a missing status meta counts as open.
	 *
	 * @since 2.0.0
	 *
	 * @param string[] $statuses Request statuses.
	 * @return array<int|string, mixed> A meta_query clause.
	 */
	public static function status_meta_query( array $statuses ): array {
		$has_open = in_array( self::STATUS_OPEN, $statuses, true );
		$clause   = array(
			'key'     => '_wpss_status',
			'value'   => $has_open ? array_merge( $statuses, array( '' ) ) : $statuses,
			'compare' => 'IN',
		);

		if ( ! $has_open ) {
			return array( $clause );
		}

		return array(
			'relation' => 'OR',
			$clause,
			array(
				'key'     => '_wpss_status',
				'compare' => 'NOT EXISTS',
			),
		);
	}

	/**
	 * Delete a buyer request.
	 *
	 * @param int $request_id Request post ID.
	 * @return bool True on success.
	 */
	public function delete( int $request_id ): bool {
		$request = get_post( $request_id );

		if ( ! $request || $request->post_type !== BuyerRequestPostType::POST_TYPE ) {
			return false;
		}

		// A request a seller has proposed on is that seller's work too, and the
		// brief an order may have been made from: it can be closed, not deleted.
		// Deleting it also unlocked its files (Basecamp 10379690155). Refused
		// for everyone here; wpss_guard_proposed_request() holds the same rule
		// on WordPress's own trash and delete for the doors that skip this.
		if ( ! $this->is_untouched( $request_id ) ) {
			return false;
		}

		$result = wp_trash_post( $request_id );

		if ( $result ) {
			/**
			 * Fires when a buyer request is deleted.
			 *
			 * @since 1.0.0
			 * @param int $request_id Request post ID.
			 */
			do_action( 'wpss_buyer_request_deleted', $request_id );
		}

		return (bool) $result;
	}

	/**
	 * When a request stops taking proposals: the one reader for every surface.
	 *
	 * _wpss_expires_at (UTC) is what the request form, REST and the expiry sweep
	 * write. Older demo data carried only _wpss_deadline (Y-m-d), so it is the
	 * fallback; the admin list, the model and the proposals API read it alone and
	 * showed an em dash for every real request (Basecamp 10511341034).
	 *
	 * @since 1.9.4
	 *
	 * @param int $request_id Request post ID.
	 * @return string Stored expiry, '' when none.
	 */
	public static function get_expires_at( int $request_id ): string {
		$expires = (string) get_post_meta( $request_id, '_wpss_expires_at', true );

		return '' !== $expires ? $expires : (string) get_post_meta( $request_id, '_wpss_deadline', true );
	}

	/**
	 * Get available statuses.
	 *
	 * @return array<string, string> Status slugs and labels.
	 */
	public static function get_statuses(): array {
		return array(
			self::STATUS_OPEN      => __( 'Open', 'wp-sell-services' ),
			self::STATUS_IN_REVIEW => __( 'In review', 'wp-sell-services' ),
			self::STATUS_HIRED     => __( 'Hired', 'wp-sell-services' ),
			self::STATUS_CLOSED    => __( 'Closed', 'wp-sell-services' ),
			self::STATUS_EXPIRED   => __( 'Expired', 'wp-sell-services' ),
			self::STATUS_CANCELLED => __( 'Cancelled', 'wp-sell-services' ),
		);
	}

	/**
	 * Get budget types.
	 *
	 * @return array<string, string> Budget type slugs and labels.
	 */
	public static function get_budget_types(): array {
		return array(
			self::BUDGET_FIXED => __( 'Fixed price', 'wp-sell-services' ),
			self::BUDGET_RANGE => __( 'Price range', 'wp-sell-services' ),
		);
	}
}
