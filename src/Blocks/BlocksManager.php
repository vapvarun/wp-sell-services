<?php
/**
 * Gutenberg Blocks Manager
 *
 * Registers and manages all Gutenberg blocks for the plugin.
 *
 * @package WPSellServices\Blocks
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * BlocksManager class.
 *
 * @since 1.0.0
 */
class BlocksManager {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Registered blocks.
	 *
	 * @var array<string, AbstractBlock>
	 */
	private array $blocks = [];

	/**
	 * Get singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialize blocks.
	 *
	 * @return void
	 */
	public function init(): void {
		// Register blocks.
		$this->register_blocks();

		// Block assets are registered here and enqueued by AbstractBlock::start_render(), so only a page that
		// renders a block loads them; enqueue_block_assets loaded them on every page.
		$this->register_block_assets();
		add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue_editor_assets' ] );

		// Register block category.
		add_filter( 'block_categories_all', [ $this, 'register_block_category' ], 10, 2 );
	}

	/**
	 * Register all plugin blocks.
	 *
	 * @return void
	 */
	private function register_blocks(): void {
		$block_classes = [
			ServiceGrid::class,
			ServiceSearch::class,
			ServiceCategories::class,
			FeaturedServices::class,
			SellerCard::class,
			BuyerRequests::class,
		];

		foreach ( $block_classes as $block_class ) {
			if ( class_exists( $block_class ) ) {
				$block                              = new $block_class();
				$this->blocks[ $block->get_name() ] = $block;
				$block->register();
			}
		}

		/**
		 * Filter registered blocks.
		 *
		 * @param array $blocks Registered block instances.
		 */
		$this->blocks = apply_filters( 'wpss_blocks', $this->blocks );
	}

	/**
	 * Enqueue editor-only assets.
	 *
	 * @return void
	 */
	public function enqueue_editor_assets(): void {
		$asset_file = \WPSS_PLUGIN_DIR . 'assets/js/blocks.asset.php';

		$dependencies = [ 'wp-blocks', 'wp-element', 'wp-editor', 'wp-components', 'wp-i18n', 'wp-block-editor' ];
		$version      = \WPSS_VERSION;

		if ( file_exists( $asset_file ) ) {
			$asset        = include $asset_file;
			$dependencies = array_merge( $dependencies, $asset['dependencies'] ?? [] );
			$version      = $asset['version'] ?? $version;
		}

		wpss_register_lucide();

		wp_enqueue_script(
			'wpss-blocks-editor',
			\WPSS_PLUGIN_URL . 'assets/js/blocks.js',
			array_unique( array_merge( $dependencies, array( 'lucide' ) ) ),
			$version,
			true
		);
		wp_set_script_translations( 'wpss-blocks-editor', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

		wp_localize_script(
			'wpss-blocks-editor',
			'wpssBlocks',
			[
				'pluginUrl'  => \WPSS_PLUGIN_URL,
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'wpss_blocks' ),
				'categories' => $this->get_service_categories(),
				'i18n'       => [
					'blockTitle'      => __( 'WP Sell Services', 'wp-sell-services' ),
					'services'        => __( 'Services', 'wp-sell-services' ),
					'search'          => __( 'Search', 'wp-sell-services' ),
					'categories'      => __( 'Categories', 'wp-sell-services' ),
					'featured'        => __( 'Featured', 'wp-sell-services' ),
					'seller'          => __( 'Vendor', 'wp-sell-services' ),
					'requests'        => __( 'Requests', 'wp-sell-services' ),
					'columns'         => __( 'Columns', 'wp-sell-services' ),
					'perPage'         => __( 'Services per page', 'wp-sell-services' ),
					'showPagination'  => __( 'Show pagination', 'wp-sell-services' ),
					'showFilters'     => __( 'Show filters', 'wp-sell-services' ),
					'showRating'      => __( 'Show rating', 'wp-sell-services' ),
					'showPrice'       => __( 'Show price', 'wp-sell-services' ),
					'category'        => __( 'Category', 'wp-sell-services' ),
					'orderBy'         => __( 'Order by', 'wp-sell-services' ),
					'order'           => __( 'Order', 'wp-sell-services' ),
					'allCategories'   => __( 'All categories', 'wp-sell-services' ),
					'placeholder'     => __( 'Search services...', 'wp-sell-services' ),
					'searchButton'    => __( 'Search', 'wp-sell-services' ),
					'noServicesFound' => __( 'No services found.', 'wp-sell-services' ),
				],
			]
		);

		// The editor iframe gets no frontend enqueue, so register the tokens here.
		wpss_register_design_system();

		wp_enqueue_style(
			'wpss-blocks-editor',
			\WPSS_PLUGIN_URL . 'assets/css/blocks-editor.css',
			[ 'wp-edit-blocks', 'wpss-design-system' ],
			\WPSS_VERSION
		);
		wp_style_add_data( 'wpss-blocks-editor', 'rtl', 'replace' );
	}

	/**
	 * Register the frontend block style and script (handle wpss-blocks).
	 *
	 * Registered, not enqueued: AbstractBlock::start_render() enqueues it when a block renders
	 * (Basecamp 10545808637).
	 *
	 * @return void
	 */
	public function register_block_assets(): void {
		// The editor asks for the page's stylesheet by handle, before any page would register it.
		if ( is_admin() ) {
			wpss_register_frontend_style();
		}

		wp_register_style(
			'wpss-blocks',
			\WPSS_PLUGIN_URL . 'assets/css/blocks.css',
			[],
			\WPSS_VERSION
		);
		wp_style_add_data( 'wpss-blocks', 'rtl', 'replace' );

		wp_register_script(
			'wpss-blocks',
			\WPSS_PLUGIN_URL . 'assets/js/blocks-frontend.js',
			[ 'jquery' ],
			\WPSS_VERSION,
			true
		);
		wp_set_script_translations( 'wpss-blocks', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

		wp_localize_script(
			'wpss-blocks',
			'wpssBlocksFrontend',
			[
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'wpss_blocks_frontend' ),
				'apiUrl'    => esc_url_raw( rest_url( 'wpss/v1' ) ),
				'restNonce' => wp_create_nonce( 'wp_rest' ),
			]
		);
	}

	/**
	 * Register custom block category.
	 *
	 * @param array                    $categories Block categories.
	 * @param \WP_Block_Editor_Context $context    Block editor context.
	 * @return array
	 */
	public function register_block_category( array $categories, $context ): array {
		return array_merge(
			[
				[
					'slug'  => 'wp-sell-services',
					'title' => __( 'WP Sell Services', 'wp-sell-services' ),
					'icon'  => 'store',
				],
			],
			$categories
		);
	}

	/**
	 * Get service categories for block editor.
	 *
	 * @return array
	 */
	private function get_service_categories(): array {
		// wpss_get_category_terms() already returns an array on WP_Error, so the
		// is_wp_error() branch that used to be here could never be taken.
		$terms = wpss_get_category_terms( [ 'hide_empty' => false ] );

		$categories = [];

		// Term names are stored HTML-escaped ("Graphics &amp; Design"); the control prints a label as
		// text, so decode them or the editor shows the literal entity.
		// The control takes a flat value/label list, so a child can only be
		// distinguished by its label. Without this a subcategory looked exactly
		// like a top-level category in the block sidebar (Basecamp 10208080926).
		foreach ( wpss_group_category_terms( $terms ) as $group ) {
			$categories[] = [
				'value' => $group['term']->term_id,
				'label' => wp_specialchars_decode( $group['term']->name, ENT_QUOTES ), // decode-ok: block editor option label, React renders it as text.
			];

			foreach ( $group['children'] as $child ) {
				$categories[] = [
					'value' => $child->term_id,
					/* translators: %s: subcategory name, indented under its parent. */
					'label' => sprintf( __( '— %s', 'wp-sell-services' ), wp_specialchars_decode( $child->name, ENT_QUOTES ) ), // decode-ok: block editor option label, React renders it as text.
				];
			}
		}

		return $categories;
	}

	/**
	 * Get a registered block by name.
	 *
	 * @param string $name Block name.
	 * @return AbstractBlock|null
	 */
	public function get_block( string $name ): ?AbstractBlock {
		return $this->blocks[ $name ] ?? null;
	}

	/**
	 * Get all registered blocks.
	 *
	 * @return array<string, AbstractBlock>
	 */
	public function get_blocks(): array {
		return $this->blocks;
	}
}
