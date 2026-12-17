<?php
/**
 * SEO Manager
 *
 * @package WPSellServices\SEO
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\SEO;

defined( 'ABSPATH' ) || exit;

/**
 * Handles SEO functionality for the plugin.
 *
 * @since 1.0.0
 */
class SEO {

	/**
	 * Schema markup instance.
	 *
	 * @var SchemaMarkup
	 */
	private SchemaMarkup $schema;

	/**
	 * Active SEO plugin integrations, id => integration.
	 *
	 * @var array<string, SeoIntegrationInterface>
	 */
	private array $integrations = array();

	/**
	 * Initialize SEO functionality.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->schema = new SchemaMarkup();
		$this->schema->init();

		/**
		 * Filter the SEO plugin integrations.
		 *
		 * @since 1.9.0
		 *
		 * @param array<string, SeoIntegrationInterface> $integrations Integrations keyed by id.
		 */
		$registered = wpss_validate_registry(
			apply_filters(
				'wpss_seo_integrations',
				array(
					'yoast'     => new YoastIntegration(),
					'rank_math' => new RankMathIntegration(),
					'aioseo'    => new AioseoIntegration(),
				)
			),
			SeoIntegrationInterface::class,
			'wpss_seo_integrations'
		);

		foreach ( $registered as $id => $integration ) {
			if ( $integration->is_active() ) {
				$this->integrations[ $id ] = $integration;
				$integration->init();
			}
		}

		// Register hooks.
		add_action( 'wp_head', [ $this, 'output_meta_tags' ], 1 );
		add_filter( 'wp_robots', [ $this, 'service_robots' ] );
		add_filter( 'document_title_parts', [ $this, 'modify_title' ] );
		add_filter( 'get_canonical_url', [ $this, 'modify_canonical_url' ], 10, 2 );
		add_action( 'wp_head', [ $this, 'output_open_graph' ], 5 );

		// Sitemap hooks.
		add_filter( 'wp_sitemaps_post_types', [ $this, 'add_to_sitemap' ] );
		add_filter( 'wp_sitemaps_posts_query_args', [ $this, 'sitemap_query_args' ], 10, 2 );

		// Runs on `wp` (see Plugin::define_seo_hooks()), before any template_redirect reads the conditionals.
		$this->align_route_identity();
	}

	/**
	 * Give a page with no post of its own one identity: its host page for themes and builders, its own URL and title for search.
	 *
	 * A vendor profile (/provider/{user}/, or the Vendors page with ?vendor=) and the standalone checkout of one
	 * service (/{checkout}/{service_id}/) are not posts. The family rule (Eventonomy 10584751989, MediaVerse 2.8.0)
	 * is one shared real host page as the queried object, so theme builders apply their site-wide header and footer,
	 * and core plus the SEO plugins describe the item: a vendor gets its own canonical, og:url and title; a checkout
	 * is not a landing page, so it is noindex with no canonical (Basecamp 10584751929, 10617650511).
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function align_route_identity(): void {
		$route = $this->route_identity();
		if ( ! $route ) {
			return;
		}

		$this->borrow_host_page( (int) $route['host'] );

		if ( ! empty( $route['noindex'] ) ) {
			add_filter( 'wp_robots', 'wp_robots_no_robots', 30 );
			foreach ( array( 'get_canonical_url', 'wpseo_canonical', 'wpseo_opengraph_url', 'rank_math/frontend/canonical', 'rank_math/opengraph/url', 'aioseo_canonical_url' ) as $hook ) {
				add_filter( $hook, '__return_empty_string', 30 );
			}
			add_filter( 'wpseo_robots', static fn(): string => 'noindex, nofollow', 30 );
			add_filter( 'rank_math/frontend/robots', static fn( $robots ): array => array_merge( (array) $robots, array( 'index' => 'noindex', 'follow' => 'nofollow' ) ), 30 );
			return;
		}

		$url = static fn(): string => (string) $route['url'];
		foreach ( array( 'get_canonical_url', 'wpseo_canonical', 'wpseo_opengraph_url', 'rank_math/frontend/canonical', 'rank_math/opengraph/url', 'aioseo_canonical_url' ) as $hook ) {
			add_filter( $hook, $url, 30 );
		}

		$title = (string) $route['title'] . ' ' . apply_filters( 'document_title_separator', '-' ) . ' ' . get_bloginfo( 'name', 'display' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		foreach ( array( 'wpseo_title', 'wpseo_opengraph_title', 'wpseo_twitter_title', 'rank_math/frontend/title', 'rank_math/opengraph/facebook/og_title', 'rank_math/opengraph/twitter/twitter_title', 'aioseo_title' ) as $hook ) {
			add_filter( $hook, static fn(): string => $title, 30 );
		}
		add_filter(
			'document_title_parts',
			static function ( array $parts ) use ( $route ): array {
				$parts['title'] = (string) $route['title'];
				return $parts;
			},
			30
		);
	}

	/**
	 * Which route-without-a-post this request is, if any.
	 *
	 * @return array{host:int,noindex?:bool,url?:string,title?:string}|null
	 */
	private function route_identity(): ?array {
		if ( get_query_var( 'wpss_checkout' ) && (int) get_query_var( 'wpss_service_id' ) > 0 ) {
			return array(
				'host'    => (int) wpss_get_page_id( 'checkout' ),
				'noindex' => true,
			);
		}

		$slug      = (string) get_query_var( 'wpss_vendor' );
		$directory = wpss_get_vendors_page_id();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only public link.
		if ( '' === $slug && isset( $_GET['vendor'] ) && $directory && is_page( $directory ) ) {
			$slug = sanitize_title( wp_unslash( $_GET['vendor'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		// An unknown slug is the template loader's to answer (404, or the directory kept out of search).
		$user = '' !== $slug ? get_user_by( 'slug', $slug ) : false;
		if ( ! $user || ! wpss_is_vendor( $user->ID ) ) {
			return null;
		}

		return array(
			'host'  => $directory,
			'url'   => wpss_get_vendor_url( (int) $user->ID ),
			'title' => wpss_get_member_display_name( (int) $user->ID ),
		);
	}

	/**
	 * Make the main query read as the host page, so themes and builders treat the route as that page.
	 *
	 * @param int $page_id Host page, 0 for none.
	 * @return void
	 */
	private function borrow_host_page( int $page_id ): void {
		$page = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page instanceof \WP_Post || 'publish' !== $page->post_status || get_queried_object_id() === $page_id ) {
			return;
		}

		global $wp_query;
		$wp_query->queried_object    = $page;
		$wp_query->queried_object_id = $page_id;
		$wp_query->is_page           = true;
		$wp_query->is_singular       = true;
		$wp_query->is_home           = false;
		$wp_query->is_404            = false;
		if ( ! $wp_query->post instanceof \WP_Post ) {
			$GLOBALS['post'] = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- singular readers (body_class, builders) need a post.
			$wp_query->post  = $page;
		}

		// A host page set as the front page would make the route the front page.
		if ( (int) get_option( 'page_on_front' ) === $page_id ) {
			add_filter( 'pre_option_page_on_front', '__return_zero' );
		}

		// The admin bar would offer to edit the host page from a vendor profile or a checkout.
		add_action(
			'admin_bar_menu',
			static function ( \WP_Admin_Bar $bar ): void {
				$bar->remove_node( 'edit' );
			},
			999
		);
	}

	/**
	 * Whether an SEO plugin owns the page's title, meta and Open Graph tags.
	 *
	 * @return bool
	 */
	public function has_active_seo_plugin(): bool {
		return array() !== $this->integrations;
	}

	/**
	 * Output custom meta tags.
	 *
	 * @return void
	 */
	public function output_meta_tags(): void {
		// Skip if another SEO plugin handles this.
		if ( $this->has_active_seo_plugin() ) {
			return;
		}

		if ( ! is_singular( 'wpss_service' ) ) {
			return;
		}

		$service_id  = get_the_ID();
		$description = $this->get_meta_description( $service_id );

		if ( $description ) {
			printf(
				'<meta name="description" content="%s" />' . "\n",
				esc_attr( $description )
			);
		}
	}

	/**
	 * A service page's robots rule, added to core's one robots tag.
	 *
	 * This used to print a second robots tag beside core's (QA, Basecamp 10617827161).
	 *
	 * @since 2.1.0
	 *
	 * @param array<string, bool|string> $robots Core robots directives.
	 * @return array<string, bool|string>
	 */
	public function service_robots( array $robots ): array {
		if ( $this->has_active_seo_plugin() || ! is_singular( 'wpss_service' ) ) {
			return $robots;
		}

		$rule = $this->get_robots_meta( (int) get_the_ID() );
		if ( str_starts_with( $rule, 'noindex' ) ) {
			$robots['noindex'] = true;
			unset( $robots['max-image-preview'] );
		}
		if ( str_ends_with( $rule, 'nofollow' ) ) {
			$robots['nofollow'] = true;
		}

		return $robots;
	}

	/**
	 * Modify document title.
	 *
	 * @param array $title_parts Title parts.
	 * @return array
	 */
	public function modify_title( array $title_parts ): array {
		// Skip if another SEO plugin handles this.
		if ( $this->has_active_seo_plugin() ) {
			return $title_parts;
		}

		if ( is_singular( 'wpss_service' ) ) {
			$service_id = get_the_ID();
			$price      = get_post_meta( $service_id, '_wpss_starting_price', true );

			if ( $price ) {
				$title_parts['title'] .= ' | ' . sprintf(
					/* translators: %s: price */
					__( 'Starting at %s', 'wp-sell-services' ),
					wpss_format_currency( (float) $price )
				);
			}
		}

		if ( is_post_type_archive( 'wpss_service' ) ) {
			$title_parts['title'] = __( 'Services', 'wp-sell-services' );
		}

		if ( is_tax( 'wpss_service_category' ) ) {
			$term = get_queried_object();
			/* translators: %s: category name */
			$title_parts['title'] = sprintf( __( '%s Services', 'wp-sell-services' ), $term->name );
		}

		return $title_parts;
	}

	/**
	 * Modify canonical URL.
	 *
	 * @param string   $canonical_url Canonical URL.
	 * @param \WP_Post $post          Post object.
	 * @return string
	 */
	public function modify_canonical_url( string $canonical_url, $post ): string {
		if ( 'wpss_service' !== $post->post_type ) {
			return $canonical_url;
		}

		// Remove any query parameters for clean canonical.
		return strtok( $canonical_url, '?' ) ?: $canonical_url;
	}

	/**
	 * Output Open Graph tags.
	 *
	 * @return void
	 */
	public function output_open_graph(): void {
		// Skip if another SEO plugin handles this.
		if ( $this->has_active_seo_plugin() ) {
			return;
		}

		if ( ! is_singular( 'wpss_service' ) ) {
			return;
		}

		$service_id = get_the_ID();
		$og_data    = $this->get_open_graph_data( $service_id );

		foreach ( $og_data as $property => $content ) {
			if ( empty( $content ) ) {
				continue;
			}
			printf(
				'<meta property="%s" content="%s" />' . "\n",
				esc_attr( $property ),
				esc_attr( $content )
			);
		}
	}

	/**
	 * Get Open Graph data for a service.
	 *
	 * @param int $service_id Service ID.
	 * @return array
	 */
	public function get_open_graph_data( int $service_id ): array {
		$post        = get_post( $service_id );
		$description = $this->get_meta_description( $service_id );
		$image       = get_the_post_thumbnail_url( $service_id, 'large' );
		$price       = get_post_meta( $service_id, '_wpss_starting_price', true );

		$data = [
			'og:type'        => 'product',

			/*
			 * Raw post_title, never get_the_title().
			 *
			 * ShellHeader::maybe_suppress_theme_title() blanks `the_title` for
			 * the queried object on a single-service page, and it cannot tell
			 * the theme's H1 apart from the plugin's own reads. This came back
			 * empty, the empty value was dropped before output, and so every
			 * service page shipped with NO og:title and no twitter:title -
			 * every share on Facebook, LinkedIn, Slack or WhatsApp was untitled.
			 */
			'og:title'       => (string) get_post_field( 'post_title', $service_id ),
			'og:description' => $description,
			'og:url'         => get_permalink( $service_id ),
			'og:site_name'   => get_bloginfo( 'name' ),
		];

		if ( $image ) {
			$data['og:image'] = $image;
		}

		if ( $price ) {
			$data['product:price:amount']   = $price;
			$data['product:price:currency'] = wpss_get_currency();
		}

		// Twitter cards.
		$data['twitter:card']        = 'summary_large_image';
		$data['twitter:title']       = $data['og:title'];
		$data['twitter:description'] = $data['og:description'];

		if ( $image ) {
			$data['twitter:image'] = $image;
		}

		return apply_filters( 'wpss_open_graph_data', $data, $service_id );
	}

	/**
	 * Get meta description for a service.
	 *
	 * @param int $service_id Service ID.
	 * @return string
	 */
	public function get_meta_description( int $service_id ): string {
		$post = get_post( $service_id );

		if ( ! $post ) {
			return '';
		}

		// Try excerpt first.
		if ( ! empty( $post->post_excerpt ) ) {
			return wp_strip_all_tags( $post->post_excerpt );
		}

		// Generate from content.
		$content = wp_strip_all_tags( $post->post_content );
		$content = preg_replace( '/\s+/', ' ', $content );

		return wp_trim_words( $content, 25, '...' );
	}

	/**
	 * Get robots meta for a service.
	 *
	 * @param int $service_id Service ID.
	 * @return string
	 */
	public function get_robots_meta( int $service_id ): string {
		$post = get_post( $service_id );

		if ( ! $post ) {
			return '';
		}

		// Don't index draft/pending services.
		if ( 'publish' !== $post->post_status ) {
			return 'noindex,nofollow';
		}

		if ( wpss_service_is_off_market( $service_id ) ) {
			return 'noindex,follow';
		}

		return 'index,follow';
	}

	/**
	 * Add service post type to sitemap.
	 *
	 * @param array $post_types Post types.
	 * @return array
	 */
	public function add_to_sitemap( array $post_types ): array {
		// Services are already a public post type, so should be included.
		// This filter allows removal if needed.
		return apply_filters( 'wpss_sitemap_post_types', $post_types );
	}

	/**
	 * Modify sitemap query args.
	 *
	 * @param array  $args      Query args.
	 * @param string $post_type Post type.
	 * @return array
	 */
	public function sitemap_query_args( array $args, string $post_type ): array {
		if ( 'wpss_service' !== $post_type ) {
			return $args;
		}

		// Only include active published services.
		$args['meta_query'] = [
			'relation' => 'OR',
			[
				'key'     => '_wpss_status',
				'value'   => 'active',
				'compare' => '=',
			],
			[
				'key'     => '_wpss_status',
				'compare' => 'NOT EXISTS',
			],
		];

		// Sellers the owner took down stay out of the sitemap; a seller on vacation stays in.
		$unlisted = wpss_get_unlisted_seller_ids( false );
		if ( $unlisted ) {
			$args['author__not_in'] = $unlisted;
		}

		return $args;
	}

	/**
	 * Get breadcrumb data for a service.
	 *
	 * @param int $service_id Service ID.
	 * @return array
	 */
	public function get_breadcrumbs( int $service_id ): array {
		$breadcrumbs = [
			[
				'name' => __( 'Home', 'wp-sell-services' ),
				'url'  => home_url( '/' ),
			],
			[
				'name' => __( 'Services', 'wp-sell-services' ),
				'url'  => get_post_type_archive_link( 'wpss_service' ),
			],
		];

		// Add category.
		$categories = get_the_terms( $service_id, 'wpss_service_category' );
		if ( $categories && ! is_wp_error( $categories ) ) {
			$category      = $categories[0];
			$breadcrumbs[] = [
				'name' => $category->name,
				'url'  => get_term_link( $category ),
			];
		}

		// Add service. Raw title: `the_title` is blanked for the queried object
		// on shell surfaces, so get_the_title() empties this crumb for anyone
		// consuming the `wpss_breadcrumbs` filter on a single-service page.
		$breadcrumbs[] = [
			'name' => (string) get_post_field( 'post_title', $service_id ),
			'url'  => get_permalink( $service_id ),
		];

		return apply_filters( 'wpss_breadcrumbs', $breadcrumbs, $service_id );
	}

	/**
	 * Get schema instance.
	 *
	 * @return SchemaMarkup
	 */
	public function get_schema(): SchemaMarkup {
		return $this->schema;
	}
}
