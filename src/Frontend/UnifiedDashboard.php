<?php
/**
 * Unified Dashboard
 *
 * Single dashboard for both buyers and vendors with context-aware navigation.
 *
 * @package WPSellServices\Frontend
 * @since   1.1.0
 */

declare(strict_types=1);

namespace WPSellServices\Frontend;

use WPSellServices\Services\VendorService;
use WPSellServices\Assets\ScriptRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * UnifiedDashboard class.
 *
 * Replaces separate vendor and buyer dashboards with a single unified interface.
 *
 * @since 1.1.0
 */
class UnifiedDashboard {

	/**
	 * Sections only an active vendor may open.
	 *
	 * One list. It used to be copied into three methods, which is how a new
	 * selling section could be gated in one place and left open in another.
	 *
	 * @var string[]
	 */
	private const VENDOR_SECTIONS = array( 'services', 'sales', 'proposals', 'reviews', 'earnings', 'wallet', 'analytics', 'portfolio', 'create' );

	/**
	 * Vendor service instance.
	 *
	 * @var VendorService
	 */
	private VendorService $vendor_service;

	/**
	 * Current section.
	 *
	 * @var string
	 */
	private string $current_section = 'orders';

	/**
	 * Available sections.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $sections = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->vendor_service = new VendorService();
	}

	/**
	 * Initialize the dashboard.
	 *
	 * @return void
	 */
	public function init(): void {
		add_shortcode( 'wpss_dashboard', array( $this, 'render' ) );
		add_action( 'wp_ajax_wpss_become_vendor', array( $this, 'ajax_become_vendor' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		/**
		 * Load the dashboard assets from wherever a dashboard surface renders.
		 *
		 * The page check in enqueue_assets() reads the page's own content, so
		 * a shortcode placed in a synced pattern, a widget or a page builder
		 * rendered with no stylesheet and no script.
		 *
		 * @since 1.8.0
		 */
		add_action(
			'wpss_enqueue_dashboard_assets',
			function (): void {
				$this->enqueue_assets( true );
			}
		);
	}

	/**
	 * The title of the dashboard section on screen, '' off the dashboard.
	 *
	 * The browser tab names the section, as the page heading does (Basecamp 10617904533), with or without an
	 * SEO plugin: SEO::align_route_identity() hands it to core and to Yoast, Rank Math and AIOSEO (10618644975).
	 * Same resolution as render(), so tab and heading cannot differ.
	 *
	 * @since 2.1.0
	 *
	 * @return string
	 */
	public function current_section_title(): string {
		// Only a page that renders the dashboard: is_dashboard_page() also matches [wpss_post_request], which
		// borrows the dashboard's CSS but keeps its own title (10618706824).
		$content = (string) ( $GLOBALS['post']->post_content ?? '' );
		if ( ! is_user_logged_in() || ! ( has_shortcode( $content, 'wpss_dashboard' ) || has_shortcode( $content, 'wpss_account' ) ) ) {
			return '';
		}

		$this->sections = $this->get_sections();
		$section        = $this->resolve_current_section();
		if ( ! $this->can_access_section( $section ) ) {
			$section = $this->default_section();
		}

		return (string) ( $this->get_section_data( $section )['title'] ?? '' );
	}

	/**
	 * Enqueue dashboard assets.
	 *
	 * @param mixed $force True to load without the page check. Untyped: WordPress
	 *                     passes an empty string to wp_enqueue_scripts callbacks.
	 * @return void
	 */
	public function enqueue_assets( $force = false ): void {
		static $done = false;

		// Once per request: on wp_enqueue_scripts when the page's content names
		// a dashboard shortcode, otherwise when one renders ($force).
		if ( $done || ( true !== $force && ! $this->is_dashboard_page() ) ) {
			return;
		}

		$done = true;

		// Media library for profile avatar/portfolio uploads.
		if ( is_user_logged_in() ) {
			// Members without upload_files get it for images while the dashboard
			// renders (so the modal offers Upload) and on the upload request itself.
			add_filter( 'user_has_cap', 'wpss_grant_member_image_upload' );
			wp_enqueue_media();
		}

		// Enqueue frontend assets to ensure wpssData is available for WPSS functions
		wpss_enqueue_frontend_assets();

		// Shared UI primitives: wpssConfirm (Promise modal) + wpssToast fallback.
		// Must be enqueued before any dashboard script (free or pro) that calls
		// wpssConfirm() / wpssToast().
		ScriptRegistry::enqueue_ui();

		wp_enqueue_style(
			'wpss-unified-dashboard',
			WPSS_PLUGIN_URL . 'assets/css/unified-dashboard.css',
			array(),
			WPSS_VERSION
		);
		wp_style_add_data( 'wpss-unified-dashboard', 'rtl', 'replace' );

		// The Messages section renders through wpss_render_message_row(), the
		// same renderer the order conversation uses, so it needs the same
		// stylesheet. That sheet used to be enqueued only from
		// templates/order/conversation.php, which is why the dashboard thread
		// could not simply reuse the renderer (Basecamp #10159632931).
		wp_enqueue_style(
			'wpss-messaging',
			WPSS_PLUGIN_URL . 'assets/css/messaging.css',
			array( 'wpss-design-system' ),
			WPSS_VERSION
		);
		wp_style_add_data( 'wpss-messaging', 'rtl', 'replace' );

		// A single order (orders/{id} or sales/{id}) renders templates/order/order-view.php.
		if ( wpss_resolve_request_order_id() ) {
			wpss_enqueue_order_view_style();
		}

		// wpss-ui provides window.wpssToast. The dashboard reports a saved
		// profile through it, so declare the dependency rather than relying on
		// some other surface having registered the handle first.
		ScriptRegistry::register_ui();

		ScriptRegistry::enqueue(
			'wpss-unified-dashboard',
			'assets/js/unified-dashboard.js',
			array( 'jquery', ScriptRegistry::HANDLE_UI )
		);

		wp_localize_script(
			'wpss-unified-dashboard',
			'wpssUnifiedDashboard',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'wpss_dashboard_nonce' ),
				'serviceNonce' => wp_create_nonce( 'wpss_service_nonce' ),
				'restUrl'      => esc_url_raw( rest_url( 'wpss/v1/' ) ),
				'restNonce'    => wp_create_nonce( 'wp_rest' ),
				// Which profile route Save Changes should use. Buyers own a
				// billing address and a display name but no vendor profile, and
				// PUT /vendors/me refuses them outright.
				'isVendor'     => wpss_is_vendor( get_current_user_id() ),
				'i18n'         => array(
					'becomeVendorConfirm'    => __( 'Start selling services on this marketplace?', 'wp-sell-services' ),

					// Wallet transactions table. These are rendered entirely in JS,
					// so without them here the table headers and its empty/error
					// states stay English in every locale - the JS `|| 'Date'`
					// fallbacks were doing the work.
					'walletColDate'          => __( 'Date', 'wp-sell-services' ),
					'walletColType'          => __( 'Type', 'wp-sell-services' ),
					'walletColDescription'   => __( 'Description', 'wp-sell-services' ),
					'walletColAmount'        => __( 'Amount', 'wp-sell-services' ),
					'walletEmpty'            => __( 'No wallet transactions yet.', 'wp-sell-services' ),
					'walletLoadFailed'       => __( 'Could not load transactions. Please try again.', 'wp-sell-services' ),
					'seeNewPrice'            => __( 'See the new price', 'wp-sell-services' ),
					'offerFailed'            => __( 'The offer could not be sent or answered. Please try again.', 'wp-sell-services' ),
					'offerDeclineConfirm'    => __( 'Decline this offer? The seller is told, and it cannot be accepted afterwards.', 'wp-sell-services' ),
					'walletTypeUnknown'      => __( 'Other', 'wp-sell-services' ),
					'processing'             => __( 'Processing...', 'wp-sell-services' ),
					'confirmDelete'          => __( 'Are you sure you want to delete this service? This action cannot be undone.', 'wp-sell-services' ),
					'withdrawalFillRequired' => __( 'Enter an amount, choose a payout method and fill in its details.', 'wp-sell-services' ),
					'withdrawalSubmitted'    => __( 'Withdrawal request submitted.', 'wp-sell-services' ),
					'pause'                  => __( 'Pause', 'wp-sell-services' ),
					// The same button toggles between these two labels, but only
					// 'pause' was ever sent -- so it read translated when paused and
					// English when published. Both are sent now.
					'publish'                => __( 'Publish', 'wp-sell-services' ),
					'activate'               => __( 'Activate', 'wp-sell-services' ),
					// Shown after a successful profile save.
					'profileSaved'           => __( 'Profile updated successfully.', 'wp-sell-services' ),
					'closeRequestConfirm'    => __( 'Close this request? It will no longer be visible to vendors.', 'wp-sell-services' ),
					'reopenRequestConfirm'   => __( 'Reopen this request? It will be visible to vendors again.', 'wp-sell-services' ),
					'deleteRequestConfirm'   => __( 'Delete this request permanently? This cannot be undone.', 'wp-sell-services' ),
					'deletePortfolioConfirm' => __( 'Are you sure you want to delete this portfolio item?', 'wp-sell-services' ),
					'deleteConfirmBtn'       => __( 'Delete', 'wp-sell-services' ),
					'errorOccurred'          => __( 'An error occurred.', 'wp-sell-services' ),
					'errorTryAgain'          => __( 'An error occurred. Please try again.', 'wp-sell-services' ),
					'published'              => __( 'Published', 'wp-sell-services' ),
					'paused'                 => __( 'Paused', 'wp-sell-services' ),
					'resume'                 => __( 'Resume', 'wp-sell-services' ),
					'draft'                  => __( 'Draft', 'wp-sell-services' ),
					'pendingReview'          => __( 'Pending review', 'wp-sell-services' ),
					'requestClosed'          => __( 'Request closed.', 'wp-sell-services' ),
					'requestCloseFailed'     => __( 'Failed to close request.', 'wp-sell-services' ),
					'requestReopened'        => __( 'Request reopened.', 'wp-sell-services' ),
					'requestReopenFailed'    => __( 'Failed to reopen request.', 'wp-sell-services' ),
					'requestDeleted'         => __( 'Request deleted.', 'wp-sell-services' ),
					'requestDeleteFailed'    => __( 'Failed to delete request.', 'wp-sell-services' ),
					'deleteFailed'           => __( 'Delete failed.', 'wp-sell-services' ),
					'saveFailed'             => __( 'Save failed', 'wp-sell-services' ),
					'failed'                 => __( 'Failed', 'wp-sell-services' ),
					/* translators: %d: number of saved services */
					'favoriteCountSingular'  => __( '%d saved service', 'wp-sell-services' ),
					/* translators: %d: number of saved services. */
					'favoriteCountPlural'    => __( '%d saved services', 'wp-sell-services' ),
					'favoriteRemoveFailed'   => __( 'Could not remove favorite. Please try again.', 'wp-sell-services' ),
					'chooseProfilePhoto'     => __( 'Choose profile photo', 'wp-sell-services' ),
					'useAsProfilePhoto'      => __( 'Use as profile photo', 'wp-sell-services' ),
					'selectCoverImage'       => __( 'Select cover image', 'wp-sell-services' ),
					'setCoverImage'          => __( 'Set cover image', 'wp-sell-services' ),
					'addPortfolioItem'       => __( 'Add portfolio item', 'wp-sell-services' ),
					'editPortfolioItem'      => __( 'Edit portfolio item', 'wp-sell-services' ),
					'selectPortfolioImages'  => __( 'Select portfolio images', 'wp-sell-services' ),
					'removeImage'            => __( 'Remove image', 'wp-sell-services' ),
					'addToPortfolio'         => __( 'Add to portfolio', 'wp-sell-services' ),
					'remove'                 => __( 'Remove', 'wp-sell-services' ),
					'reviewReplySent'        => __( 'Your reply has been posted.', 'wp-sell-services' ),
					'reviewReplyFailed'      => __( 'Could not post your reply. Please try again.', 'wp-sell-services' ),
					'sellerResponse'         => __( 'Vendor response:', 'wp-sell-services' ),
				),
			)
		);

		/**
		 * Fires once the dashboard's own assets are enqueued, wherever it renders.
		 *
		 * An add-on that styles or scripts dashboard sections hooks here instead of
		 * guessing which page the dashboard is on: it may sit in any page, synced
		 * pattern or widget.
		 *
		 * @since 1.9.3
		 */
		do_action( 'wpss_dashboard_assets_enqueued' );
	}

	/**
	 * Check if current page is dashboard.
	 *
	 * @return bool
	 */
	private function is_dashboard_page(): bool {
		global $post;

		if ( ! $post ) {
			return false;
		}

		// [wpss_account] renders this dashboard too - it is a thin wrapper that
		// maps the legacy account pages onto our sections - so a page using it
		// needs these assets just as much. Matching only [wpss_dashboard] left
		// the wrapper rendering correct markup with no stylesheet: nav and stats
		// came out as bare bullet lists. Caught in the browser; no PHP-level
		// check would have shown it.
		// [wpss_post_request] renders the dashboard's create-request section.
		$shortcodes = array( 'wpss_dashboard', 'wpss_account', 'wpss_post_request' );

		/**
		 * Filters the shortcodes that make a page load the dashboard assets.
		 *
		 * @since 1.6.0
		 *
		 * @param string[] $shortcodes Shortcode tags.
		 */
		$shortcodes = (array) apply_filters( 'wpss_dashboard_asset_shortcodes', $shortcodes );

		foreach ( $shortcodes as $tag ) {
			if ( has_shortcode( $post->post_content, (string) $tag ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Render the dashboard.
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @return string Dashboard HTML.
	 */
	public function render( array $atts = array() ): string {
		// Before the sign-in prompt too: it is styled by the same sheet.
		$this->enqueue_assets( true );

		if ( ! is_user_logged_in() ) {
			return $this->render_login_prompt();
		}

		$this->current_section = $this->resolve_current_section();
		$this->sections        = $this->get_sections();

		// A hidden/denied section reached by direct URL falls back to the default
		// landing section — hiding a menu item must also block its address, not
		// just remove the link.
		if ( ! $this->can_access_section( $this->current_section ) ) {
			$this->current_section = $this->default_section();
		}

		ob_start();
		$this->render_shell();
		return ob_get_clean();
	}

	/**
	 * Resolve the current dashboard section from request state.
	 *
	 * Prefers the pretty-permalink endpoint query var (`wpss_section`, populated
	 * by the /{dashboard}/{section}/ rewrite). Falls back to the legacy
	 * `?section=` query arg so plain-permalink sites and old links keep working.
	 * Defaults to the role-aware landing section (see default_section()).
	 *
	 * The requested slug is resolved through wpss_normalize_dashboard_section(),
	 * which maps label-derived guesses (`my-orders` -> `orders`) onto the real
	 * slug and answers with an empty string for anything this product does not
	 * have. An unrecognised slug therefore falls through to the default landing
	 * section instead of being handed on to the renderer, which used to accept
	 * ANY sanitize_key-clean string and then render a dead "Section Not
	 * Available" card. Plugin::redirect_dashboard_section_url() normally
	 * redirects those URLs before we get here; this is the fallback for the
	 * contexts template_redirect never runs in (AJAX, the shortcode embedded on
	 * a page that is not the mapped dashboard).
	 *
	 * @since 1.2.0
	 *
	 * @return string Sanitized section slug.
	 */
	private function resolve_current_section(): string {
		$section = (string) get_query_var( 'wpss_section', '' );

		if ( '' === $section ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Section routing, no data processing.
			$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		}

		$section = wpss_normalize_dashboard_section( $section );

		// On an order URL the order decides buying vs selling, even when the
		// path says /orders/: wpss_get_order_url() without a section (wallet
		// "View Order", notifications, emails) sends a vendor to
		// /dashboard/orders/<sale>/, which titled a sale "My Orders".
		if ( '' !== $section && ! in_array( $section, array( 'orders', 'sales' ), true ) ) {
			return $section;
		}

		// A URL that names an order belongs to THAT order's side of the trade,
		// not to whatever the viewer's role defaults to. Without this, a member
		// who both buys and sells — which is every vendor who also orders, and
		// the state a buyer lands in the moment they register as a vendor — was
		// sent to "Sales Orders" straight after PAYING for something: the page
		// title, and the highlighted nav item, both claimed a purchase was a
		// sale. Deciding from the order keeps buying and selling honest.
		$section_for_order = $this->section_for_order( $this->resolve_requested_order_id() );

		if ( '' !== $section_for_order ) {
			return $section_for_order;
		}

		return '' !== $section ? $section : $this->default_section();
	}

	/**
	 * Read the order ID a dashboard URL is pointing at, if any.
	 *
	 * @since 1.2.4
	 *
	 * @return int Order ID, or 0 when the URL names no order.
	 */
	private function resolve_requested_order_id(): int {
		return wpss_resolve_request_order_id();
	}

	/**
	 * Which dashboard section an order belongs to for the current viewer.
	 *
	 * @since 1.2.4
	 *
	 * @param int $order_id Order ID (0 for none).
	 * @return string `orders` when the viewer bought it, `sales` when they sold
	 *                it, empty string when neither (or no order).
	 */
	private function section_for_order( int $order_id ): string {
		if ( ! $order_id ) {
			return '';
		}

		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return '';
		}

		$user_id = get_current_user_id();

		if ( (int) ( $order->customer_id ?? 0 ) === $user_id ) {
			return 'orders';
		}

		if ( (int) ( $order->vendor_id ?? 0 ) === $user_id ) {
			return 'sales';
		}

		return '';
	}

	/**
	 * Resolve the role-aware default landing section.
	 *
	 * Active vendors land on their selling overview (`sales`) — a seller's
	 * operational home — while buyers land on `orders`. Explicit section
	 * requests always win (see resolve_current_section()).
	 *
	 * @since 1.2.0
	 *
	 * @return string Section slug.
	 */
	private function default_section(): string {
		$user_id = get_current_user_id();
		$default = 'orders';

		if ( $this->vendor_service->is_vendor( $user_id )
			&& 'active' === $this->vendor_service->get_vendor_status( $user_id ) ) {
			$default = 'sales';
		}

		/**
		 * Filter the dashboard's default landing section.
		 *
		 * @since 1.2.0
		 *
		 * @param string $default Section slug (`sales` for active vendors, `orders` otherwise).
		 * @param int    $user_id Current user ID.
		 */
		return (string) apply_filters( 'wpss_dashboard_default_section', $default, $user_id );
	}

	/**
	 * Whether a user is a vendor whose vendor account is suspended.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function is_suspended_vendor( int $user_id ): bool {
		return 'suspended' === $this->vendor_service->get_vendor_status( $user_id );
	}

	/**
	 * Optional application fields on the Start selling panel.
	 *
	 * Off by default (one click, as before). When the owner turns on "Ask
	 * applicants about what they sell", a member sees a tagline and a short
	 * description, saved to the vendor profile the owner reviews. The site
	 * owner joining their own marketplace is never asked.
	 *
	 * @return void
	 */
	private function render_application_fields(): void {
		if ( ! wpss_get_option( 'vendor', 'application_fields' ) || current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wpss-application-fields">
			<p>
				<label><?php esc_html_e( 'What do you sell?', 'wp-sell-services' ); ?>
				<input type="text" name="tagline" class="wpss-input" maxlength="100" placeholder="<?php esc_attr_e( 'e.g. Logo design for small businesses', 'wp-sell-services' ); ?>"></label>
			</p>
			<p>
				<label><?php esc_html_e( 'Tell us about your work', 'wp-sell-services' ); ?>
				<textarea name="bio" class="wpss-input" rows="3" maxlength="1000" placeholder="<?php esc_attr_e( 'Experience, a portfolio link, anything that helps us approve you.', 'wp-sell-services' ); ?>"></textarea></label>
			</p>
		</div>
		<?php
	}

	/**
	 * Check if user can access a section.
	 *
	 * Vendor-only sections require an active (approved) vendor. Pending vendors
	 * are refused; a suspended vendor keeps Sales Orders to finish paid work.
	 *
	 * @param string $section Section slug.
	 * @return bool True if accessible.
	 */
	private function can_access_section( string $section ): bool {
		$vendor_only_sections = self::VENDOR_SECTIONS;
		$user_id              = get_current_user_id();

		// A vendor-only section requires an active (approved) vendor — pending
		// vendors and non-vendors are refused outright. A suspended vendor keeps
		// Sales Orders only: paid work in flight must still be finishable.
		if ( in_array( $section, $vendor_only_sections, true )
			&& ! ( $this->vendor_service->is_vendor( $user_id )
				&& 'active' === $this->vendor_service->get_vendor_status( $user_id ) )
			&& ! ( 'sales' === $section && $this->is_suspended_vendor( $user_id ) )
			&& ! ( in_array( $section, array( 'earnings', 'wallet' ), true ) && wpss_suspended_vendor_money_access( $user_id ) )
			&& ! ( 'create' === $section && current_user_can( 'manage_options' ) ) ) {
			return false;
		}

		/**
		 * Filter whether user can access a dashboard section.
		 *
		 * Runs for EVERY section — including vendor-only ones — so role-based menu
		 * visibility can hide a selling section too. The filter only ever tightens
		 * access; a section already refused above never reaches here.
		 *
		 * @since 1.1.0
		 * @param bool   $can_access Whether user can access section.
		 * @param string $section    Section slug.
		 * @param int    $user_id    Current user ID.
		 */
		return apply_filters( 'wpss_can_access_dashboard_section', true, $section, $user_id );
	}

	/**
	 * Get all available sections.
	 *
	 * The Selling section is only shown for active (approved) vendors.
	 * Pending vendors see only Buying and Account sections.
	 *
	 * @return array<string, array<string, mixed>> Sections configuration.
	 */
	public function get_sections(): array {
		$user_id       = get_current_user_id();
		$is_vendor     = $this->vendor_service->is_vendor( $user_id );
		$vendor_status = $this->vendor_service->get_vendor_status( $user_id );
		$is_active     = $is_vendor && 'active' === $vendor_status;

		$sections = array(
			'buying' => array(
				'label' => __( 'Buying', 'wp-sell-services' ),
				'items' => array(
					'orders'    => array(
						'icon'  => 'shopping-bag',
						'label' => __( 'My orders', 'wp-sell-services' ),
					),
					'favorites' => array(
						'icon'  => 'heart',
						'label' => __( 'Favorites', 'wp-sell-services' ),
					),
					'requests'  => array(
						'icon'  => 'megaphone',
						'label' => __( 'Buyer requests', 'wp-sell-services' ),
					),
				),
			),
		);

		// Only buyers who bought a digital product see Downloads, so a services-only site shows no empty item.
		if ( wpss_get_buyer_downloads( $user_id, 0, 0 ) > 0 ) {
			$sections['buying']['items'] = array_slice( $sections['buying']['items'], 0, 1, true )
				+ array(
					'downloads' => array(
						'icon'  => 'download',
						'label' => __( 'Downloads', 'wp-sell-services' ),
					),
				)
				+ $sections['buying']['items'];
		}

		if ( ! $is_active && $this->is_suspended_vendor( $user_id ) ) {
			$sections['selling'] = array(
				'label' => __( 'Selling', 'wp-sell-services' ),
				'items' => array(
					'sales' => array(
						'icon'  => 'receipt',
						'label' => __( 'Sales orders', 'wp-sell-services' ),
					),
				),
			);

			// Owner setting: a suspended vendor can still reach the money they already earned.
			if ( wpss_suspended_vendor_money_access( $user_id ) ) {
				$sections['selling']['items']['earnings'] = array(
					'icon'  => 'wallet',
					'label' => __( 'Earnings & payouts', 'wp-sell-services' ),
				);
			}
		}

		if ( $is_active ) {
			$sections['selling'] = array(
				'label' => __( 'Selling', 'wp-sell-services' ),
				'items' => array(
					'services'  => array(
						'icon'  => 'briefcase',
						'label' => __( 'My services', 'wp-sell-services' ),
					),
					'sales'     => array(
						'icon'  => 'receipt',
						'label' => __( 'Sales orders', 'wp-sell-services' ),
					),
					'proposals' => array(
						'icon'  => 'send',
						'label' => __( 'Proposals', 'wp-sell-services' ),
					),
					'reviews'   => array(
						'icon'  => 'star',
						'label' => __( 'Reviews', 'wp-sell-services' ),
					),
					'earnings'  => array(
						'icon'  => 'wallet',
						'label' => __( 'Earnings & payouts', 'wp-sell-services' ),
					),
					'portfolio' => array(
						'icon'  => 'folder',
						'label' => __( 'Portfolio', 'wp-sell-services' ),
					),
				),
			);
		}

		$sections['account'] = array(
			'label' => __( 'Account', 'wp-sell-services' ),
			'items' => array(
				'messages'      => array(
					'icon'  => 'chat',
					'label' => __( 'Messages', 'wp-sell-services' ),
				),
				'notifications' => array(
					'icon'  => 'bell',
					'label' => __( 'Notifications', 'wp-sell-services' ),
				),
				'disputes'      => array(
					'icon'  => 'shield',
					'label' => __( 'Disputes', 'wp-sell-services' ),
				),
				'profile'       => array(
					'icon'  => 'user',
					'label' => __( 'Profile', 'wp-sell-services' ),
				),
			),
		);

		/**
		 * Filter dashboard sections.
		 *
		 * @since 1.1.0
		 * @param array $sections  Sections configuration.
		 * @param int   $user_id   Current user ID.
		 * @param bool  $is_vendor Whether user is a vendor (active).
		 */
		return apply_filters( 'wpss_dashboard_sections', $sections, $user_id, $is_active );
	}

	/**
	 * Label for the become-vendor button.
	 *
	 * The site owner is already the seller (decision of 2026-11-14), so for an
	 * administrator the button says what happens next instead of asking them to
	 * join their own marketplace.
	 *
	 * @since 1.9.3
	 * @return string
	 */
	private function become_vendor_label(): string {
		return current_user_can( 'manage_options' )
			? __( 'Add your first service', 'wp-sell-services' )
			: __( 'Start selling', 'wp-sell-services' );
	}

	/**
	 * Attribute that lets the script skip the confirm dialog for an administrator.
	 *
	 * @since 1.9.3
	 * @return string Empty, or a fixed attribute literal.
	 */
	private function become_vendor_attrs(): string {
		return current_user_can( 'manage_options' ) ? ' data-skip-confirm="1"' : '';
	}

	/**
	 * Render login prompt.
	 *
	 * @return string Login prompt HTML.
	 */
	private function render_login_prompt(): string {
		$login_url = wp_login_url( get_permalink() ?: home_url() );

		/*
		 * The page's H1 is the theme's title band: logged out, the dashboard is
		 * not a shell surface (ShellHeader::is_shell_surface()), so the theme
		 * title is kept and this prompt carries an H2. Printing a ShellHeader
		 * H1 here as well would make two (Basecamp 10208511245, 10337197376).
		 *
		 * A visitor with no account got only "Log In"; sign-up is offered
		 * beside it whenever the site takes registrations.
		 */
		$signup = get_option( 'users_can_register' )
			? sprintf( '<a href="%s" class="wpss-btn wpss-btn--outline">%s</a>', esc_url( wp_registration_url() ), esc_html__( 'Create account', 'wp-sell-services' ) )
			: '';

		return sprintf(
			'<div class="wpss-dashboard-login">
				<div class="wpss-dashboard-login__icon">
					<i data-lucide="user" class="wpss-icon wpss-icon--lg" aria-hidden="true"></i>
				</div>
				<h2 class="wpss-dashboard-login__title">%s</h2>
				<p>%s</p>
				<div class="wpss-dashboard-login__actions">
					<a href="%s" class="wpss-btn wpss-btn--primary">%s</a>
					%s
				</div>
			</div>',
			esc_html__( 'Access your dashboard', 'wp-sell-services' ),
			esc_html__( 'Sign in to view your orders, messages, and manage your services.', 'wp-sell-services' ),
			esc_url( $login_url ),
			esc_html__( 'Sign in', 'wp-sell-services' ),
			$signup // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		);
	}


	/**
	 * Render the dashboard shell.
	 *
	 * @return void
	 */
	private function render_shell(): void {
		$user_id       = get_current_user_id();
		$user          = get_userdata( $user_id );
		$is_vendor     = $this->vendor_service->is_vendor( $user_id );
		$vendor_status = $this->vendor_service->get_vendor_status( $user_id );
		$is_active     = $is_vendor && 'active' === $vendor_status;
		$is_pending    = 'pending' === $vendor_status;
		$section_data  = $this->get_section_data( $this->current_section );
		?>
		<?php
		// A block theme holds page content to its reading width (645px on
		// Twenty Twenty-Five), which left the dashboard 344px beside its own
		// menu. alignwide is the theme's own way to ask for its wide width.
		?>
		<div class="wpss-app-shell<?php echo wp_is_block_theme() ? ' alignwide' : ''; ?>">
			<div class="wpss-app-shell__container">
				<div class="wpss-dashboard">
					<aside class="wpss-dashboard__sidebar">
				<?php
				// At 1024px and below the sidebar collapses to this bar (see the
				// CSS), so the section content gets the full width; the toggle
				// opens the drawer below as an off-canvas panel. Hidden on wider
				// viewports, where the drawer is the plain sidebar.
				?>
				<div class="wpss-dashboard__nav-bar">
					<span class="wpss-dashboard__nav-bar-title"><?php echo esc_html( $section_data['title'] ); ?></span>
					<?php // Replay tour sits in this bar on a phone or iPad; a header row of its own pushed the section down 73px. ?>
					<?php if ( ! $this->resolve_requested_order_id() ) : ?>
						<button type="button" class="wpss-btn wpss-btn--ghost wpss-btn--sm wpss-dashboard__tour-replay wpss-dashboard__tour-replay--bar" aria-label="<?php esc_attr_e( 'Replay tour', 'wp-sell-services' ); ?>" title="<?php esc_attr_e( 'Replay tour', 'wp-sell-services' ); ?>">
							<i data-lucide="help-circle" class="wpss-icon" aria-hidden="true"></i>
						</button>
					<?php endif; ?>
					<button type="button" class="wpss-btn wpss-btn--outline wpss-btn--sm wpss-dashboard__nav-toggle" aria-expanded="false" aria-controls="wpss-dashboard-drawer">
						<?php $this->render_icon( 'menu' ); ?>
						<span><?php esc_html_e( 'Menu', 'wp-sell-services' ); ?></span>
					</button>
				</div>
				<div id="wpss-dashboard-drawer" class="wpss-dashboard__drawer">
				<button type="button" class="wpss-dashboard__drawer-close" aria-label="<?php esc_attr_e( 'Close menu', 'wp-sell-services' ); ?>">
					<?php $this->render_icon( 'x' ); ?>
				</button>
				<div class="wpss-dashboard__user">
					<?php echo get_avatar( $user_id, 48, '', '', array( 'class' => 'wpss-dashboard__avatar' ) ); ?>
					<div class="wpss-dashboard__user-info">
						<span class="wpss-dashboard__user-name"><?php echo esc_html( $user->display_name ); ?></span>
						<?php if ( $is_active ) : ?>
							<span class="wpss-dashboard__user-badge"><?php esc_html_e( 'Vendor', 'wp-sell-services' ); ?></span>
						<?php elseif ( $is_pending ) : ?>
							<span class="wpss-dashboard__user-badge wpss-dashboard__user-badge--pending"><?php esc_html_e( 'Pending approval', 'wp-sell-services' ); ?></span>
						<?php endif; ?>
					</div>
				</div>

				<nav id="wpss-dashboard-nav" class="wpss-dashboard__nav">
					<?php
					foreach ( $this->sections as $group_key => $group ) :
						// Drop items the current user's role cannot access (vendor-only
						// gate + role-based menu visibility, via can_access_section) so
						// the nav never shows a link that would be denied. A group whose
						// items are all hidden is skipped entirely — no empty header.
						$visible_items = array_filter(
							$group['items'],
							function ( $item_key ) {
								return $this->can_access_section( (string) $item_key );
							},
							ARRAY_FILTER_USE_KEY
						);

						if ( empty( $visible_items ) ) {
							continue;
						}
						?>
						<div class="wpss-dashboard__nav-group">
							<span class="wpss-dashboard__nav-label"><?php echo esc_html( $group['label'] ); ?></span>
							<ul class="wpss-dashboard__nav-list">
								<?php foreach ( $visible_items as $item_key => $item ) : ?>
									<li>
										<a href="<?php echo esc_url( $this->get_section_url( $item_key ) ); ?>"
											class="wpss-dashboard__nav-item <?php echo $this->current_section === $item_key ? 'wpss-dashboard__nav-item--active' : ''; ?>">
											<?php $this->render_icon( $item['icon'] ); ?>
											<span><?php echo esc_html( $item['label'] ); ?></span>
											<?php
											if ( 'notifications' === $item_key ) :
												$unread = wpss_count_user_notifications( get_current_user_id(), array( 'unread_only' => true ) );
												?>
												<span class="wpss-dashboard__nav-badge" data-wpss-notification-count <?php echo $unread ? '' : 'hidden'; ?>><?php echo esc_html( (string) $unread ); ?></span>
												<?php
											elseif ( 'messages' === $item_key ) :
												// The count the Messages banner shows (Basecamp 10585226767).
												$unread = ( new \WPSellServices\Services\ConversationService() )->get_unread_count( get_current_user_id() );
												if ( $unread ) :
													?>
													<span class="wpss-dashboard__nav-badge"><?php echo esc_html( (string) $unread ); ?></span>
													<?php
												endif;
											endif;
											?>
										</a>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endforeach; ?>

					<?php
					// Log Out — members sign in through the dashboard, so give them
					// a way out here too (Basecamp #10092963015). Pinned in its own
					// group at the bottom of the nav.
					?>
					<div class="wpss-dashboard__nav-group wpss-dashboard__nav-group--account">
						<ul class="wpss-dashboard__nav-list">
							<li>
								<a href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>"
									class="wpss-dashboard__nav-item wpss-dashboard__nav-item--logout">
									<?php $this->render_icon( 'log-out' ); ?>
									<span><?php esc_html_e( 'Log out', 'wp-sell-services' ); ?></span>
								</a>
							</li>
						</ul>
					</div>
				</nav>

				<?php $closed_notice = $is_vendor || $is_pending ? '' : wpss_vendor_closed_notice( $user_id ); ?>
				<?php if ( $is_pending ) : ?>
					<div class="wpss-dashboard__pending-notice">
						<p><?php esc_html_e( 'Your vendor application is pending admin approval. You will be notified once your application is reviewed.', 'wp-sell-services' ); ?></p>
					</div>
					<?php
				elseif ( '' !== $closed_notice ) :
					// The Become a Vendor section shows it in the page itself: once is enough.
					echo 'become-vendor' === $this->current_section ? '' : $closed_notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the partial.
				elseif ( ! $is_vendor && ! $is_pending ) :
					if ( ! wpss_vendor_registration_closed_for( $user_id ) ) :
						?>
					<div class="wpss-dashboard__become-vendor">
						<p><?php esc_html_e( 'Start selling your services', 'wp-sell-services' ); ?></p>
						<?php $this->render_application_fields(); ?>
						<button type="button" class="wpss-btn wpss-btn--primary wpss-btn--full" data-action="become-vendor"<?php echo $this->become_vendor_attrs(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal. ?>>
							<?php echo esc_html( $this->become_vendor_label() ); ?>
						</button>
					</div>
					<?php endif; ?>
				<?php endif; ?>
				</div>
			</aside>

			<main class="wpss-dashboard__content">
				<?php
				// Contextual prompts live in their own sections (the payout prompt
				// in Earnings & Payouts, profile completeness in the Profile
				// section) - they are NOT rendered globally here, which previously
				// leaked the same banner onto every dashboard tab.
				?>
				<header class="wpss-dashboard__header">
					<?php
					/**
					 * Fires at the start of the unified dashboard header.
					 *
					 * Pro's WhiteLabel DashboardBrandingService listens here (priority 5)
					 * to render a branded logo or brand name before the section title.
					 * Free shipped without firing this action, leaving that listener
					 * dead; added in 1.2.0 to complete the contract.
					 *
					 * @since 1.2.0
					 */
					do_action( 'wpss_dashboard_header' );
					?>
					<?php
					// An open order carries its own H1 ("Order #..."); the section name
					// is then context, not a second page heading.
					$title_tag = $this->resolve_requested_order_id() ? 'p' : 'h1';
					?>
					<<?php echo esc_attr( $title_tag ); ?> class="wpss-dashboard__title wpss-page-header__title">
						<?php
						echo esc_html( $section_data['title'] );
						?>
					</<?php echo esc_attr( $title_tag ); ?>>
					<?php
					// F4 (baseline-2026-04-25.md): show the top "Create Service" button
					// only when the vendor already has at least one service. On the empty
					// state, the in-card "Create Your First Service" CTA stands alone so
					// vendors aren't presented with two competing entry points.
					if ( 'services' === $this->current_section && $this->vendor_has_any_services( $user_id ) ) :
						?>
						<a href="<?php echo esc_url( $this->get_section_url( 'create' ) ); ?>" class="wpss-btn wpss-btn--primary">
							<?php esc_html_e( 'Create service', 'wp-sell-services' ); ?>
						</a>
					<?php elseif ( 'requests' === $this->current_section ) : ?>
						<a href="<?php echo esc_url( $this->get_section_url( 'create-request' ) ); ?>" class="wpss-btn wpss-btn--primary">
							<?php esc_html_e( 'Post request', 'wp-sell-services' ); ?>
						</a>
					<?php endif; ?>
					<?php // The tour does not load on an order URL (Tour::should_load), so neither does its button. ?>
					<?php if ( 'h1' === $title_tag ) : ?>
						<button type="button" class="wpss-btn wpss-btn--ghost wpss-btn--sm wpss-dashboard__tour-replay">
							<i data-lucide="help-circle" class="wpss-icon" aria-hidden="true"></i>
							<span><?php esc_html_e( 'Replay tour', 'wp-sell-services' ); ?></span>
						</button>
					<?php endif; ?>
				</header>

				<div class="wpss-dashboard__body">
					<?php $this->render_section( $this->current_section ); ?>
				</div>

				<?php
				/**
				 * Filters whether the "Powered by WP Sell Services" footer credit
				 * is rendered on the frontend dashboard.
				 *
				 * DEFAULT FALSE since 1.4.0. This is a self-hosted plugin, not a
				 * hosted service: the dashboard belongs to the site owner and their
				 * members, and we do not put our name and an outbound link on it
				 * uninvited. It previously defaulted to true and could only be
				 * taken off with Pro's white-label toggle, which made an owner pay
				 * to remove our branding from their own site — a SaaS pattern that
				 * does not belong in a WordPress plugin.
				 *
				 * Owners who want to credit the plugin can opt in:
				 *
				 *     add_filter( 'wpss_show_powered_by', '__return_true' );
				 *
				 * Pro's white-label toggle still filters this hook; with the default
				 * off it simply has nothing left to remove.
				 *
				 * @since 1.2.0
				 * @since 1.4.0 Default changed from true to false.
				 *
				 * @param bool $show_powered_by Whether to render the credit. Default false.
				 */
				if ( apply_filters( 'wpss_show_powered_by', false ) ) :
					?>
					<footer class="wpss-dashboard__footer">
						<p class="wpss-powered-by">
							<?php
							printf(
								/* translators: %s: linked plugin name "WP Sell Services". */
								esc_html__( 'Powered by %s', 'wp-sell-services' ),
								'<a href="https://wbcomdesigns.com/downloads/wp-sell-services/" target="_blank" rel="noopener nofollow">' . esc_html__( 'WP Sell Services', 'wp-sell-services' ) . '</a>'
							);
							?>
						</p>
					</footer>
				<?php endif; ?>
			</main>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Get section data.
	 *
	 * @param string $section Section slug.
	 * @return array<string, mixed> Section data.
	 */
	private function get_section_data( string $section ): array {
		$titles = array(
			'orders'         => __( 'My orders', 'wp-sell-services' ),
			'favorites'      => __( 'Favorites', 'wp-sell-services' ),
			'downloads'      => __( 'Downloads', 'wp-sell-services' ),
			'requests'       => __( 'Buyer requests', 'wp-sell-services' ),
			'services'       => __( 'My services', 'wp-sell-services' ),
			'sales'          => __( 'Sales orders', 'wp-sell-services' ),
			'proposals'      => __( 'Proposals', 'wp-sell-services' ),
			'reviews'        => __( 'Reviews', 'wp-sell-services' ),
			'earnings'       => __( 'Earnings & payouts', 'wp-sell-services' ),
			'wallet'         => __( 'Earnings & payouts', 'wp-sell-services' ),
			'analytics'      => __( 'Analytics', 'wp-sell-services' ),
			'portfolio'      => __( 'Portfolio', 'wp-sell-services' ),
			'messages'       => __( 'Messages', 'wp-sell-services' ),
			// Disputes and Notifications are in the dashboard nav but were
			// missing from this map, so both fell through to the generic
			// "Dashboard" default: the page header read "Dashboard" while the
			// section repeated its own name below it — two headings, and the
			// top one wrong. Every nav destination needs an entry here.
			'disputes'       => __( 'Disputes', 'wp-sell-services' ),
			'notifications'  => __( 'Notifications', 'wp-sell-services' ),
			'profile'        => __( 'Profile', 'wp-sell-services' ),
			// Editing a service reuses the create section with ?id=; the page
			// heading and the phone bar both read this one title, so they can no
			// longer say "Update Service" and "Create Service" at once
			// (Basecamp 10337227125).
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only URL parameter for display.
			'create'         => ! empty( $_GET['id'] ) ? __( 'Update service', 'wp-sell-services' ) : __( 'Create service', 'wp-sell-services' ),
			'create-request' => __( 'Post a request', 'wp-sell-services' ),
			'edit-request'   => __( 'Edit request', 'wp-sell-services' ),
		);

		/**
		 * Filter dashboard section titles.
		 *
		 * @since 1.1.0
		 * @param array $titles Section titles keyed by slug.
		 */
		$titles = apply_filters( 'wpss_dashboard_section_titles', $titles );

		return array(
			'title' => $titles[ $section ] ?? __( 'Dashboard', 'wp-sell-services' ),
		);
	}

	/**
	 * Get section URL.
	 *
	 * @param string $section Section slug.
	 * @return string Section URL.
	 */
	private function get_section_url( string $section ): string {
		// Try to get the dashboard page URL from settings first (works in AJAX context).
		$base_url = wpss_get_page_url( 'dashboard' );

		// Fallback to get_permalink() for non-AJAX, then home_url() as last resort.
		if ( ! $base_url ) {
			$base_url = get_permalink() ?: home_url();
		}

		// Centralized builder emits the pretty endpoint (/dashboard/{section}/)
		// when permalinks are pretty and falls back to ?section= otherwise.
		return wpss_append_dashboard_section( $base_url, $section );
	}

	/**
	 * Render a section.
	 *
	 * @param string $section Section slug.
	 * @return void
	 */
	private function render_section( string $section ): void {
		// One resolver: Free's file, Pro's via the filter, then a theme copy
		// (Basecamp 10340929957, 10372723832).
		$template_path = wpss_get_dashboard_section_template( $section );

		$user_id        = get_current_user_id();
		$vendor_service = $this->vendor_service;
		$is_vendor      = $vendor_service->is_vendor( $user_id );

		// One gate, the same one the route and the menu use. This used to be a
		// second, stricter copy that refused a suspended vendor on Sales Orders
		// even though the menu offered it and the route let them in.
		if ( in_array( $section, self::VENDOR_SECTIONS, true ) && ! $this->can_access_section( $section ) ) {
			$this->render_section_fallback( $section );
			return;
		}

		if ( '' !== $template_path ) {
			/**
			 * Fires before the dashboard section content is rendered.
			 *
			 * Allows Pro or third-party plugins to inject banners or notices
			 * above the section content (e.g. subscription-required prompts).
			 *
			 * @since 1.2.0
			 *
			 * @param string $section Current section slug.
			 * @param int    $user_id Current user ID.
			 */
			do_action( 'wpss_dashboard_section_before_content', $section, $user_id );

			// The menu shrinks to Sales Orders for a suspended vendor; say why on the one page left.
			if ( 'sales' === $section && $this->is_suspended_vendor( $user_id ) ) {
				printf(
					'<p class="wpss-notice wpss-notice--warning" role="status">%s</p>',
					esc_html__( 'Your vendor account is suspended. You can finish the orders below, but you cannot take new work. Contact the site team to find out more.', 'wp-sell-services' )
				);
			}

			include $template_path;
		} else {
			$this->render_section_fallback( $section );
		}
	}

	/**
	 * Render fallback content for missing section templates.
	 *
	 * @param string $section Section slug.
	 * @return void
	 */
	private function render_section_fallback( string $section ): void {
		$user_id   = get_current_user_id();
		$is_vendor = $this->vendor_service->is_vendor( $user_id );

		// Check if vendor registration is open.
		$registration_is_open = ! wpss_vendor_registration_closed_for( $user_id );

		// Vendor-only sections: show a CTA to become a vendor.
		$vendor_only_sections = self::VENDOR_SECTIONS;

		// A rejected or suspended member is not an applicant: the button would only be refused after the click.
		$closed_notice = $is_vendor ? '' : wpss_vendor_closed_notice( $user_id );

		if ( '' !== $closed_notice && ( 'become-vendor' === $section || in_array( $section, $vendor_only_sections, true ) ) ) {
			echo $closed_notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the partial.
		} elseif ( 'become-vendor' === $section && ! $is_vendor && $registration_is_open ) {
			// The become-vendor section should show the vendor onboarding prompt, not an error.
			// The confirmation link lands here: say it worked.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by the verification redirect.
			if ( isset( $_GET['wpss_email_verified'] ) ) :
				?>
				<div class="wpss-notice wpss-notice--success" role="status"><?php esc_html_e( 'Your email is confirmed. You can start selling now.', 'wp-sell-services' ); ?></div>
				<?php
			endif;
			?>
			<div class="wpss-dashboard__empty">
				<div class="wpss-dashboard__empty-icon">
					<?php $this->render_icon( 'briefcase' ); ?>
				</div>
				<h3><?php esc_html_e( 'Become a vendor', 'wp-sell-services' ); ?></h3>
				<p><?php esc_html_e( 'Start selling your services on this marketplace. Click the button below to register as a vendor and begin offering your skills.', 'wp-sell-services' ); ?></p>
				<?php $this->render_application_fields(); ?>
				<button type="button" class="wpss-btn wpss-btn--primary" data-action="become-vendor"<?php echo $this->become_vendor_attrs(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal. ?>>
					<?php echo esc_html( $this->become_vendor_label() ); ?>
				</button>
			</div>
			<?php
		} elseif ( ! $is_vendor && in_array( $section, $vendor_only_sections, true ) ) {
			// Non-vendor trying to access vendor-only sections.
			?>
			<div class="wpss-dashboard__empty">
				<div class="wpss-dashboard__empty-icon">
					<?php $this->render_icon( 'briefcase' ); ?>
				</div>
				<h3><?php esc_html_e( 'Vendor access required', 'wp-sell-services' ); ?></h3>
				<p><?php esc_html_e( 'This section is available to vendors. Become a vendor to access this feature and start selling your services.', 'wp-sell-services' ); ?></p>
				<?php if ( $registration_is_open ) : ?>
					<?php $this->render_application_fields(); ?>
				<button type="button" class="wpss-btn wpss-btn--primary" data-action="become-vendor"<?php echo $this->become_vendor_attrs(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal. ?>>
					<?php echo esc_html( $this->become_vendor_label() ); ?>
				</button>
				<?php endif; ?>
			</div>
			<?php
		} else {
			// A KNOWN section whose template this install cannot render. Since
			// the router now redirects unrecognised slugs instead of routing
			// them here (see wpss_normalize_dashboard_section()), the only way
			// to land in this branch is a real address whose template ships
			// somewhere else — in practice, a Pro-only section such as
			// Analytics viewed on a Free-only site. Say that, rather than the
			// old flat "This section is not available", which read as a broken
			// link and sent testers to file bugs against working URLs.
			$pro_active = defined( 'WPSS_PRO_VERSION' );
			?>
			<div class="wpss-dashboard__empty">
				<div class="wpss-dashboard__empty-icon">
					<?php $this->render_icon( 'folder' ); ?>
				</div>
				<h3><?php esc_html_e( 'Section not available', 'wp-sell-services' ); ?></h3>
				<p>
					<?php
					if ( $pro_active ) {
						esc_html_e( 'This section is not available on this site.', 'wp-sell-services' );
					} else {
						esc_html_e( 'This section is part of WP Sell Services Pro and is not available on this site.', 'wp-sell-services' );
					}
					?>
				</p>
				<a href="<?php echo esc_url( wpss_get_dashboard_url() ); ?>" class="wpss-btn wpss-btn--primary">
					<?php esc_html_e( 'Back to dashboard', 'wp-sell-services' ); ?>
				</a>
			</div>
			<?php
		}
	}

	/**
	 * Show a payout setup banner if vendor has earnings but no payout method.
	 *
	 * @since 1.0.0
	 *
	 * @param int  $user_id   Current user ID.
	 * @param bool $is_active Whether user is an active vendor.
	 * @return void
	 */
	/**
	 * Whether the vendor has any services in any status (publish/draft/pending).
	 *
	 * Used to decide whether to show the top "+ Create Service" button (vendors
	 * with services) or rely on the in-card empty-state CTA (vendors with none).
	 * Cached per request to avoid repeating the count query in the template.
	 *
	 * @param int $user_id Vendor user ID.
	 * @return bool True if at least one service exists, false otherwise.
	 */
	private function vendor_has_any_services( int $user_id ): bool {
		static $cache = array();
		if ( isset( $cache[ $user_id ] ) ) {
			return $cache[ $user_id ];
		}

		$count = (int) ( new \WP_Query(
			array(
				'post_type'      => 'wpss_service',
				'author'         => $user_id,
				'post_status'    => array( 'publish', 'draft', 'pending' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
			)
		) )->found_posts;

		$cache[ $user_id ] = $count > 0;
		return $cache[ $user_id ];
	}

	/**
	 * Render a dashboard nav / empty-state icon using Lucide.
	 *
	 * Packet H (1.1.0): replaces previously-inlined Lucide SVGs with
	 * <i data-lucide="…" class="wpss-icon"> markers. The lucide vendor
	 * library (enqueued by `wpss_enqueue_frontend_assets()`) replaces the
	 * <i> with the correct SVG on DOMContentLoaded, and re-renders after
	 * any `wpss:icons:refresh` CustomEvent.
	 *
	 * Legacy short names (`chat`, `receipt`, `awards`, `chart-bar`) are
	 * aliased to their Lucide names so existing callers keep working.
	 *
	 * @param string $icon Internal icon name (may be a legacy alias).
	 * @return void
	 */
	private function render_icon( string $icon ): void {
		$aliases = array(
			'chat'      => 'message-square',
			'receipt'   => 'banknote',
			'awards'    => 'award',
			'chart-bar' => 'chart-column',
		);

		$lucide = $aliases[ $icon ] ?? $icon;
		// Only whitelisted characters are allowed in a lucide name to keep
		// the attribute safe — Lucide names are lowercase alphanumeric +
		// hyphen only.
		$lucide = preg_replace( '/[^a-z0-9-]/', '', $lucide );
		if ( '' === $lucide ) {
			return;
		}

		printf(
			'<i data-lucide="%s" class="wpss-icon" aria-hidden="true"></i>',
			esc_attr( $lucide )
		);
	}

	/**
	 * Handle AJAX become vendor request.
	 *
	 * @return void
	 */
	public function ajax_become_vendor(): void {
		check_ajax_referer( 'wpss_dashboard_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please sign in first.', 'wp-sell-services' ) ) );
		}

		// Reject if vendor registration is closed.
		if ( wpss_vendor_registration_closed_for() ) {
			wp_send_json_error( array( 'message' => __( 'Vendor registration is currently closed.', 'wp-sell-services' ) ) );
		}

		$user_id = get_current_user_id();

		if ( $this->vendor_service->is_vendor( $user_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are already a vendor.', 'wp-sell-services' ) ) );
		}

		// Check for existing pending application.
		if ( $this->vendor_service->has_pending_application( $user_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Your vendor application is already pending approval.', 'wp-sell-services' ) ) );
		}

		// The site owner sells without applying: no profile yet. It is made when they
		// save their first service, so the click alone never lists them as a vendor.
		if ( current_user_can( 'manage_options' ) ) {
			wp_send_json_success(
				array(
					'message'  => __( 'Add your first service. You become a listed seller when you save it.', 'wp-sell-services' ),
					'redirect' => $this->get_section_url( 'create' ),
				)
			);
		}

		$block = $this->vendor_service->registration_block( $user_id );
		if ( $block ) {
			wp_send_json_error( array( 'message' => $block->get_error_message() ) );
		}

		// "Verify email before vendor promotion" is on and this member has not confirmed yet.
		if ( wpss_email_verification_pending( $user_id ) ) {
			wpss_send_email_verification( $user_id );
			wp_send_json_error( array( 'message' => __( 'Please confirm your email first. We sent you a link; open it, then click Start selling again.', 'wp-sell-services' ) ) );
		}

		// The optional application fields (empty when the owner has not switched them on).
		$application = array(
			// The limits the form states (maxlength 100 and 1000), enforced here too.
			'tagline' => isset( $_POST['tagline'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['tagline'] ) ), 0, 100 ) : '',
			'bio'     => isset( $_POST['bio'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['bio'] ) ), 0, 1000 ) : '',
		);

		$result = $this->vendor_service->register( $user_id, wpss_get_option( 'vendor', 'application_fields' ) ? $application : array() );

		if ( $result ) {
			// Pending when approval is required; an administrator is approved at once.
			if ( ! $this->vendor_service->is_active_vendor( $user_id ) ) {
				wp_send_json_success(
					array(
						'message'          => __( 'Your vendor application has been submitted! It is pending admin approval.', 'wp-sell-services' ),
						'pending_approval' => true,
						'redirect'         => $this->get_section_url( 'orders' ),
					)
				);
			} else {
				/**
				 * Filter the redirect URL after a vendor successfully registers.
				 *
				 * Allows Pro or third-party plugins to redirect newly registered vendors
				 * to a different page (e.g. subscription plan selection).
				 *
				 * @since 1.2.0
				 *
				 * @param string $redirect_url Default redirect URL (services section).
				 * @param int    $user_id      The newly registered vendor's user ID.
				 */
				$redirect_url = apply_filters(
					'wpss_after_become_vendor_redirect',
					$this->get_section_url( 'services' ),
					$user_id
				);

				wp_send_json_success(
					array(
						'message'  => __( 'Welcome! You can now create and sell services.', 'wp-sell-services' ),
						'redirect' => $redirect_url,
					)
				);
			}
		} else {
			wp_send_json_error( array( 'message' => __( 'Unable to complete registration. Please try again.', 'wp-sell-services' ) ) );
		}
	}
}
