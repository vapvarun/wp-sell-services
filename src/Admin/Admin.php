<?php
/**
 * Admin Class
 *
 * @package WPSellServices\Admin
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Admin;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Admin\Metaboxes\ServiceMetabox;
use WPSellServices\Admin\Metaboxes\BuyerRequestMetabox;
use WPSellServices\Admin\OrderScreen;
use WPSellServices\Admin\Pages\ManualOrderPage;
use WPSellServices\Admin\Pages\VendorsPage;
use WPSellServices\Admin\Pages\ReportsPage;
use WPSellServices\Admin\Pages\ServiceModerationPage;
use WPSellServices\Admin\Pages\ReviewModerationPage;
use WPSellServices\Admin\Pages\WithdrawalsPage;
use WPSellServices\Admin\Pages\NotificationsPage;
use WPSellServices\Admin\Pages\AuditLogPage;
use WPSellServices\Admin\Pages\TaxReportPage;
use WPSellServices\Admin\Pages\SetupWizardPage;
use WPSellServices\Admin\Pages\UpgradePage;
use WPSellServices\Admin\Tables\OrdersListTable;
use WPSellServices\Admin\Tables\DisputesListTable;
use WPSellServices\Models\Dispute;
use WPSellServices\Models\ServiceOrder;
use WPSellServices\Services\DisputeService;
use WPSellServices\Services\OrderService;
use WPSellServices\Services\PendingRefundService;
use WPSellServices\Services\OrderWorkflowManager;
use WPSellServices\Assets\ScriptRegistry;

/**
 * Handles all admin-side functionality.
 *
 * @since 1.0.0
 */
class Admin {

	/**
	 * Settings instance.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Manual order page instance.
	 *
	 * @var ManualOrderPage
	 */
	private ManualOrderPage $manual_order_page;

	/**
	 * Vendors page instance.
	 *
	 * @var VendorsPage
	 */
	private VendorsPage $vendors_page;

	/**
	 * Service moderation page instance.
	 *
	 * @var ServiceModerationPage
	 */
	private ServiceModerationPage $moderation_page;

	/**
	 * Reports queue page.
	 *
	 * @var ReportsPage
	 */
	private ReportsPage $reports_page;

	/**
	 * Review moderation page instance.
	 *
	 * @var ReviewModerationPage
	 */
	private ReviewModerationPage $review_moderation_page;

	/**
	 * Withdrawals page instance.
	 *
	 * @var WithdrawalsPage
	 */
	private WithdrawalsPage $withdrawals_page;

	/**
	 * Notifications viewer page instance.
	 *
	 * @var NotificationsPage
	 */
	private NotificationsPage $notifications_page;

	/**
	 * Audit log viewer page instance.
	 *
	 * @var AuditLogPage
	 */
	private AuditLogPage $audit_log_page;

	/**
	 * Setup wizard page instance.
	 *
	 * @var SetupWizardPage
	 */
	private SetupWizardPage $setup_wizard_page;

	/**
	 * Upgrade page instance (only when Pro is not active).
	 *
	 * @var UpgradePage|null
	 */
	private ?UpgradePage $upgrade_page = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->settings               = new Settings();
		$this->manual_order_page      = new ManualOrderPage();
		$this->vendors_page           = new VendorsPage();
		$this->moderation_page        = new ServiceModerationPage();
		$this->review_moderation_page = new ReviewModerationPage();
		$this->withdrawals_page       = new WithdrawalsPage();
		$this->notifications_page     = new NotificationsPage();
		$this->audit_log_page         = new AuditLogPage();
		$this->reports_page           = new ReportsPage();
		$this->setup_wizard_page      = new SetupWizardPage();

		if ( ! $this->is_pro_active() ) {
			$this->upgrade_page = new UpgradePage();
		}

		$this->init_metaboxes();
		$this->init_pages();
		$this->init_ajax_handlers();
		$this->init_menu_highlights();
	}

	/**
	 * Initialize menu highlight filters.
	 *
	 * @return void
	 */
	private function init_menu_highlights(): void {
		add_filter( 'parent_file', array( $this, 'set_parent_menu' ) );
		add_filter( 'submenu_file', array( $this, 'set_submenu_file' ) );
		add_action( 'admin_menu', array( $this, 'reorder_admin_submenu' ), 999 );
		add_action( 'in_admin_header', array( $this, 'hide_third_party_notices' ), 1 );
	}

	/**
	 * Suppress third-party admin notices on plugin screens.
	 *
	 * Theme/other-plugin banners (TGMPA "recommended plugins", update nags,
	 * promo notices) crowd the plugin's admin pages and undermine trust.
	 * Removes every admin_notices / all_admin_notices callback that does not
	 * belong to WP Sell Services (Free or Pro), so the plugin's own notices
	 * still render.
	 *
	 * @return void
	 */
	public function hide_third_party_notices(): void {
		$screen = get_current_screen();

		if ( ! $screen || ! $this->is_plugin_page( $screen->id ) ) {
			return;
		}

		global $wp_filter;

		foreach ( array( 'admin_notices', 'all_admin_notices' ) as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) ) {
				continue;
			}

			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( ! $this->is_own_notice_callback( $callback['function'] ) ) {
						remove_action( $hook, $callback['function'], $priority );
					}
				}
			}
		}
	}

	/**
	 * Check whether a notice callback belongs to this plugin (Free or Pro).
	 *
	 * @param callable|string|array<int, mixed> $callback Hooked callback.
	 * @return bool
	 */
	private function is_own_notice_callback( $callback ): bool {
		if ( is_string( $callback ) ) {
			return str_starts_with( $callback, 'wpss_' )
				|| str_starts_with( $callback, 'WPSellServices' );
		}

		if ( is_array( $callback ) && isset( $callback[0] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			return str_starts_with( $class, 'WPSellServices' );
		}

		// Closures and other callables can't be attributed — treat as third-party.
		return false;
	}

	/**
	 * Reorder admin submenu items.
	 *
	 * @return void
	 */
	public function reorder_admin_submenu(): void {
		global $submenu;

		if ( ! isset( $submenu['wp-sell-services'] ) ) {
			return;
		}

		$menu_slug = 'wp-sell-services';
		$ordered   = array();
		$rest      = array();

		// Desired order, grouped by what the admin is DOING — not by which
		// class happens to register the page. The blocks below are the house
		// convention: Overview → Content → Moderation → Users → Money →
		// Insights → Config. Keeping every screen of one job together is the
		// whole point; the previous order split the three moderation queues
		// nine slots apart and buried Vendors inside the money block.
		$order = array(
			// --- Overview: where you land, and how you get set up. ---
			'wp-sell-services',                                              // Dashboard.
			// Setup Wizard only registers while setup is incomplete (or there
			// are no published services). Listing it here keeps it at the TOP
			// on exactly those fresh installs — omitting it sent the first
			// screen a new owner needs to the very bottom of the menu, under
			// "Upgrade to Pro", via the unlisted-items tail below.
			'wpss-setup-wizard',                                             // Setup Wizard (onboarding, conditional).

			// --- Content: the things being sold and asked for. Both CPTs stay
			// adjacent, with their taxonomies clustered after them rather than
			// wedged between Services and Requests. ---
			'edit.php?post_type=wpss_service',                               // All Services.
			'post-new.php?post_type=wpss_service',                           // Add New Service.
			'edit.php?post_type=wpss_request',                               // Buyer Requests.
			'post-new.php?post_type=wpss_request',                           // Add New Request.
			'edit-tags.php?taxonomy=wpss_service_category&post_type=wpss_service', // Categories.
			'edit-tags.php?taxonomy=wpss_service_tag&post_type=wpss_service',      // Tags.

			// --- Moderation: every queue an admin works in the same sitting.
			// Disputes belongs here, not marooned in the money block. ---
			'wpss-moderation',                                               // Service Moderation.
			'wpss-review-moderation',                                        // Review Moderation.
			'wpss-disputes',                                                 // Disputes.

			// --- Users: who is selling. Precedes the money they generate. ---
			'wpss-vendors',                                                  // Vendors.

			// --- Money: the full journey, in the order it happens. ---
			'wpss-orders',                                                   // Orders.
			'wpss-subscriptions',                                            // Subscriptions (Pro).
			'wpss-withdrawals',                                              // Withdrawals (payouts).

			// --- Insights: reporting and trails, read not acted on. ---
			'wpss-analytics',                                                // Analytics (Pro).
			'wpss-audit-log',                                                // Audit Log (forensic trail).
			'wpss-notifications',                                            // My Notifications (personal inbox).

			// --- Config: last, so day-to-day work is never scrolled past it. ---
			'wpss-settings',                                                 // Settings.
			'wpss-license',                                                  // License (Pro).
			'wpss-upgrade',                                                  // Upgrade to Pro (free only).
		);

		// Build a map of slug => menu item.
		$menu_map = array();
		foreach ( $submenu[ $menu_slug ] as $item ) {
			$menu_map[ $item[2] ] = $item;
		}

		// Add items in the desired order.
		foreach ( $order as $slug ) {
			if ( isset( $menu_map[ $slug ] ) ) {
				$ordered[] = $menu_map[ $slug ];
				unset( $menu_map[ $slug ] );
			}
		}

		// Add any remaining items not in the order array.
		foreach ( $menu_map as $item ) {
			$ordered[] = $item;
		}

		$submenu[ $menu_slug ] = $ordered;
	}

	/**
	 * Set the parent menu for CPT pages.
	 *
	 * @param string $parent_file The parent file.
	 * @return string
	 */
	public function set_parent_menu( string $parent_file ): string {
		global $current_screen;

		if ( ! $current_screen ) {
			return $parent_file;
		}

		// Set parent menu for Service and Buyer Request CPTs.
		if ( in_array( $current_screen->post_type, array( 'wpss_service', 'wpss_request' ), true ) ) {
			return 'wp-sell-services';
		}

		// Set parent menu for Service taxonomy.
		if ( 'wpss_service_category' === $current_screen->taxonomy || 'wpss_service_tag' === $current_screen->taxonomy ) {
			return 'wp-sell-services';
		}

		// Create Order is a hidden page; without this the menu collapsed on it.
		if ( self::is_create_order_screen() ) {
			return 'wp-sell-services';
		}

		return $parent_file;
	}

	/**
	 * Set the submenu file for CPT pages.
	 *
	 * @param string|null $submenu_file The submenu file.
	 * @return string|null
	 */
	public function set_submenu_file( ?string $submenu_file ): ?string {
		global $current_screen;

		if ( ! $current_screen ) {
			return $submenu_file;
		}

		// Highlight correct submenu for Service CPT.
		if ( 'wpss_service' === $current_screen->post_type ) {
			if ( 'edit' === $current_screen->base ) {
				return 'edit.php?post_type=wpss_service';
			}
			if ( 'post' === $current_screen->base ) {
				return 'edit.php?post_type=wpss_service';
			}
		}

		// Highlight correct submenu for Buyer Request CPT.
		if ( 'wpss_request' === $current_screen->post_type ) {
			return 'edit.php?post_type=wpss_request';
		}

		// Highlight correct submenu for Service Category taxonomy.
		if ( 'wpss_service_category' === $current_screen->taxonomy ) {
			return 'edit-tags.php?taxonomy=wpss_service_category&post_type=wpss_service';
		}

		// Highlight correct submenu for Service Tag taxonomy.
		if ( 'wpss_service_tag' === $current_screen->taxonomy ) {
			return 'edit-tags.php?taxonomy=wpss_service_tag&post_type=wpss_service';
		}

		if ( self::is_create_order_screen() ) {
			return 'wpss-orders';
		}

		return $submenu_file;
	}

	/**
	 * Whether this request is the hidden Create Order page (Basecamp 10337161480).
	 *
	 * @return bool
	 */
	private static function is_create_order_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only menu highlight.
		return is_admin() && isset( $_GET['page'] ) && 'wpss-create-order' === sanitize_key( wp_unslash( $_GET['page'] ) );
	}

	/**
	 * Initialize metaboxes.
	 *
	 * @return void
	 */
	private function init_metaboxes(): void {
		$service_metabox = new ServiceMetabox();
		$service_metabox->init();

		( new ServiceListScreen() )->init();
		( new RequestListScreen() )->init();

		$request_metabox = new BuyerRequestMetabox();
		$request_metabox->init();

		$order_screen = new OrderScreen();
		$order_screen->init();
	}

	/**
	 * Initialize admin pages.
	 *
	 * @return void
	 */
	private function init_pages(): void {
		$this->manual_order_page->init();
		$this->vendors_page->init();
		$this->moderation_page->init();
		$this->review_moderation_page->init();
		$this->withdrawals_page->init();
		$this->notifications_page->init();
		$this->audit_log_page->init();
		( new TaxReportPage() )->init();
		$this->reports_page->init();
		// review_moderation_page and notifications_page were each init()ed a
		// second time here. Harmless — WordPress keys callbacks by identity, so
		// the repeat replaced rather than duplicated the registration — but it
		// read as though those two pages needed something the others did not.
		$this->setup_wizard_page->init();

		if ( $this->upgrade_page ) {
			$this->upgrade_page->init();
		}

		// Users > Edit user: the Billing details section every Wbcom plugin shares.
		BillingDetailsSection::init();

		// Missing pages, no gateway, demo payments, inactive rail plugin.
		add_action( 'admin_notices', array( $this, 'setup_health_notice' ) );
		add_action( 'admin_notices', array( $this, 'order_files_public_notice' ) );
		add_action( 'admin_notices', array( $this, 'pending_manual_refunds_notice' ) );
		add_action( 'admin_notices', array( $this, 'refund_review_notice' ) );
		add_action( 'admin_notices', array( $this, 'migrated_sellers_notice' ) );
		add_action( 'wp_ajax_wpss_dismiss_notice', array( $this, 'ajax_dismiss_notice' ) );
		add_action( 'admin_post_wpss_disable_demo_payments', array( $this, 'disable_demo_payments' ) );
		add_action( 'admin_post_wpss_export_orders', array( $this, 'export_orders_csv' ) );
		add_action( 'admin_post_wpss_mark_refund_sent', array( $this, 'handle_mark_refund_sent' ) );
		add_action( 'admin_post_wpss_revise_billing', array( $this, 'handle_revise_billing' ) );
		add_action( 'admin_post_wpss_retry_refund', array( $this, 'handle_retry_refund' ) );
		add_action( 'admin_post_wpss_assign_pending_refund', array( $this, 'handle_assign_pending_refund' ) );
	}

	/**
	 * Warn when order files are reachable straight from the browser.
	 *
	 * Order files are written outside the document root wherever the parent of
	 * ABSPATH is writable, which is most hosts. Where it is not - shared hosting,
	 * typically - they fall back to a guarded directory inside uploads, and the
	 * guard is a .htaccess that Apache reads and nginx ignores entirely.
	 *
	 * That is not hypothetical: the first host this was tested against served a
	 * file from that directory at HTTP 200 with its contents, deny file present.
	 * The paths are guessable (order id, then filename), so on such a host a
	 * buyer's brief is public and nothing says so.
	 *
	 * wpss_order_files_are_public() answers by writing a canary and asking the
	 * web server for it - the only way to know, since whether a deny rule is
	 * honoured depends on configuration PHP cannot read. It caches for a week,
	 * so this costs one HTTP round trip per week per site.
	 *
	 * @since 1.7.0
	 *
	 * @return void
	 */
	public function order_files_public_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Only on our own screens: this is an owner's problem to fix, not
		// something to shout about while they are writing a post.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || false === strpos( (string) $screen->id, 'wpss' ) ) {
			return;
		}

		if ( true !== wpss_order_files_are_public() ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s</p><p>%s</p><p>%s <code>%s</code></p></div>',
			esc_html__( 'Order files can be downloaded by anyone.', 'wp-sell-services' ),
			esc_html__( 'This server could not store them outside the web root, and it is ignoring the deny rule we wrote alongside them. Requirement briefs and delivered work are readable by anyone who guesses the address.', 'wp-sell-services' ),
			esc_html__( 'Ask your host to block direct access to the wpss-order-files directory, or to make the folder above WordPress writable so the files can be moved out of the web root entirely.', 'wp-sell-services' ),
			esc_html__( 'On nginx, this rule in the server block does it:', 'wp-sell-services' ),
			esc_html( 'location ~ /wpss-order-files/ { deny all; }' )
		);
	}

	/**
	 * List orders whose refund the owner still has to send by hand.
	 *
	 * Offline / test gateways cannot move money, so a refund on one of their
	 * orders only flags the amount (see OrderWorkflowManager). Until it is
	 * marked sent from the order view, the buyer has not been refunded.
	 *
	 * @since 1.7.1
	 * @return void
	 */
	public function pending_manual_refunds_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// The Dashboard holds the full list; its action tile counts it.
		if ( ! self::is_dashboard_screen() ) {
			return;
		}

		$pending = wpss_get_pending_manual_refunds();

		if ( empty( $pending ) ) {
			return;
		}

		$items = array();

		foreach ( $pending as $order_id => $amount ) {
			$order   = wpss_get_order( (int) $order_id );
			$items[] = sprintf(
				'<li><a href="%1$s">%2$s</a>: %3$s</li>',
				esc_url(
					add_query_arg(
						array(
							'page'     => 'wpss-orders',
							'action'   => 'view',
							'order_id' => (int) $order_id,
						),
						admin_url( 'admin.php' )
					)
				),
				/* translators: %d: order ID */
				esc_html( sprintf( __( 'Order #%d', 'wp-sell-services' ), (int) $order_id ) ),
				/* translators: %s: amount */
				esc_html( sprintf( __( 'send %s to the buyer manually', 'wp-sell-services' ), wpss_format_price( $amount, (string) ( $order->currency ?? '' ) ) ) )
			);
		}

		printf(
			'<div id="wpss-refunds-manual" class="notice notice-warning"><p><strong>%s</strong> %s</p><ul style="list-style: disc; margin-inline-start: 1.5em;">%s</ul></div>',
			esc_html( _n( 'A refund is waiting to be sent manually.', 'Refunds are waiting to be sent manually.', count( $items ), 'wp-sell-services' ) ),
			esc_html__( 'These orders were paid through a gateway that cannot refund automatically. Send the money, then open the order and mark the refund as sent.', 'wp-sell-services' ),
			implode( '', $items ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each item escaped above.
		);
	}

	/**
	 * List refunds that did not complete and need a person.
	 *
	 * Refused at the gateway (Retry is on the order), or a fully refunded order
	 * whose paid extensions or tips were never refunded. See
	 * wpss_get_refund_review_items().
	 *
	 * @since 1.8.0
	 * @return void
	 */
	public function refund_review_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// The Dashboard holds the full list; its action tile counts it.
		if ( ! self::is_dashboard_screen() ) {
			return;
		}

		$review = wpss_get_refund_review_items();
		$link   = static function ( int $order_id ): string {
			return sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url(
					add_query_arg(
						array(
							'page'     => 'wpss-orders',
							'action'   => 'view',
							'order_id' => $order_id,
						),
						admin_url( 'admin.php' )
					)
				),
				/* translators: %d: order ID */
				esc_html( sprintf( __( 'Order #%d', 'wp-sell-services' ), $order_id ) )
			);
		};

		if ( ! empty( $review['unassigned'] ) ) {
			$items = array();

			foreach ( $review['unassigned'] as $record ) {
				$orders  = array_map( 'intval', (array) $record['orders'] );
				$items[] = '<li>' . esc_html( wpss_format_price( (float) $record['remaining'], (string) $record['currency'] ) ) . ': '
					. implode( ', ', array_map( $link, $orders ) ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped links.
			}

			printf(
				'<div id="wpss-refunds-unassigned" class="notice notice-warning"><p><strong>%s</strong> %s</p><ul style="list-style: disc; margin-inline-start: 1.5em;">%s</ul></div>',
				esc_html( _n( 'A refund was made at the payment platform without saying which service it was for.', 'Refunds were made at the payment platform without saying which service they were for.', count( $items ), 'wp-sell-services' ) ),
				esc_html__( 'The buyer has the money back. Open the service it was for and assign the refund, so the right vendor is charged.', 'wp-sell-services' ),
				implode( '', $items ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each item escaped above.
			);
		}

		if ( ! empty( $review['failed'] ) ) {
			$items = array();

			foreach ( $review['failed'] as $order_id => $flag ) {
				$cancelled = 'cancel' === ( $flag['origin'] ?? '' ) ? ' ' . esc_html__( '(order cancelled)', 'wp-sell-services' ) : '';
				$items[]   = '<li>' . $link( (int) $order_id ) . $cancelled . ': ' . esc_html( (string) ( $flag['error'] ?? '' ) ) . '</li>';
			}

			printf(
				'<div id="wpss-refunds-failed" class="notice notice-error"><p><strong>%s</strong> %s</p><ul style="list-style: disc; margin-inline-start: 1.5em;">%s</ul></div>',
				esc_html( _n( 'A refund was refused by the payment gateway.', 'Refunds were refused by the payment gateway.', count( $items ), 'wp-sell-services' ) ),
				esc_html__( 'The buyer has not been refunded. A cancelled order stays cancelled; any other order was left as it was. Fix the cause at the gateway, then open the order and use Retry refund.', 'wp-sell-services' ),
				implode( '', $items ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each item escaped above.
			);
		}

		if ( ! empty( $review['uncascaded'] ) ) {
			printf(
				'<div id="wpss-refunds-uncascaded" class="notice notice-warning"><p><strong>%s</strong> %s</p><ul style="list-style: disc; margin-inline-start: 1.5em;">%s</ul></div>',
				esc_html__( 'Refunded orders with extensions or tips still paid.', 'wp-sell-services' ),
				esc_html__( 'These orders were refunded in full, but an extension or tip paid on them was not. Before 1.8.0 a full refund stopped at the main order; a refund made at the payment gateway also leaves them. Review each one and refund the extension or tip from its own order if the buyer is owed it.', 'wp-sell-services' ),
				implode( '', array_map( static fn( int $id ): string => '<li>' . $link( $id ) . '</li>', $review['uncascaded'] ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped links.
			);
		}
	}

	/**
	 * Admin assigned a refund the payment platform reported without a service to this order.
	 *
	 * @since 1.9.0
	 * @return void
	 */
	public function handle_assign_pending_refund(): void {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		if ( ! isset( $_POST['wpss_assign_refund_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpss_assign_refund_nonce'] ) ), 'wpss_assign_pending_refund_' . $order_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		$amount = isset( $_POST['amount'] ) ? (float) wp_unslash( $_POST['amount'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to float.
		$result = ( new PendingRefundService() )->assign( $order_id, $amount );
		$args   = array(
			'page'     => 'wpss-orders',
			'action'   => 'view',
			'order_id' => $order_id,
		);

		if ( $result['ok'] ) {
			$args['updated'] = '1';
		} else {
			$args += $this->signed_error_args( (string) ( $result['message'] ?? '' ) );
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The invoice link and "Edit billing details" on the admin order screen: the buyer block of the issued
	 * invoice, editable; amounts and taxes are not (a tax change is a refund).
	 *
	 * @since 2.1.0
	 *
	 * @param ServiceOrder $order The order.
	 * @return void
	 */
	private function render_invoice_billing_form( ServiceOrder $order ): void {
		$buyer   = \WPSellServices\Services\InvoiceService::buyer( $order );
		$fields  = wpss_get_all_billing_field_definitions();
		$revised = \WPSellServices\Services\InvoiceService::revised_at( $order );
		?>
		<details class="wpss-invoice-billing">
			<summary><?php esc_html_e( 'Edit billing details', 'wp-sell-services' ); ?></summary>
			<p class="description">
				<?php esc_html_e( 'Corrects the buyer details printed on this invoice. The amounts and taxes do not change; to change the tax, refund the order.', 'wp-sell-services' ); ?>
				<?php if ( '' !== $revised ) : ?>
					<?php /* translators: %s: date */ ?>
					<?php echo esc_html( sprintf( __( 'Last revised %s.', 'wp-sell-services' ), wpss_date_label( $revised ) ) ); ?>
				<?php endif; ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wpss_revise_billing">
				<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->id ); ?>">
				<?php wp_nonce_field( 'wpss_revise_billing_' . $order->id, 'wpss_revise_billing_nonce' ); ?>
				<table class="form-table" role="presentation">
					<?php foreach ( \WPSellServices\Services\InvoiceService::REVISABLE as $key ) : ?>
						<tr>
							<th scope="row"><label for="wpss-revise-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $fields[ $key ]['label'] ?? $key ); ?></label></th>
							<td>
								<?php if ( 'billing_country' === $key ) : ?>
									<select id="wpss-revise-<?php echo esc_attr( $key ); ?>" name="billing[<?php echo esc_attr( $key ); ?>]">
										<option value=""><?php esc_html_e( 'Choose a country', 'wp-sell-services' ); ?></option>
										<?php foreach ( wpss_get_countries() as $code => $label ) : ?>
											<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $buyer[ $key ] ?? '', $code ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select>
								<?php else : ?>
									<input type="text" class="regular-text" id="wpss-revise-<?php echo esc_attr( $key ); ?>" name="billing[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $buyer[ $key ] ?? '' ); ?>">
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>
				<?php submit_button( __( 'Save billing details', 'wp-sell-services' ), 'secondary', 'submit', false ); ?>
			</form>
		</details>
		<?php
	}

	/**
	 * The owner corrects the buyer's details on an issued invoice (InvoiceService::revise_buyer()).
	 *
	 * @since 2.1.0
	 * @return void
	 */
	public function handle_revise_billing(): void {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

		if ( ! isset( $_POST['wpss_revise_billing_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpss_revise_billing_nonce'] ) ), 'wpss_revise_billing_' . $order_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'wpss_manage_orders' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		$posted = isset( $_POST['billing'] ) && is_array( $_POST['billing'] ) ? map_deep( wp_unslash( $_POST['billing'] ), 'sanitize_text_field' ) : array();
		$result = \WPSellServices\Services\InvoiceService::revise_buyer( $order_id, $posted, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'back_link' => true ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => 'wpss-orders',
					'action'   => 'view',
					'order_id' => $order_id,
					'updated'  => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Admin confirmed a manual refund went out: clear the pending flag.
	 *
	 * @since 1.7.1
	 * @return void
	 */
	public function handle_mark_refund_sent(): void {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

		if ( ! isset( $_POST['wpss_refund_sent_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpss_refund_sent_nonce'] ) ), 'wpss_mark_refund_sent_' . $order_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		$order   = $order_id ? wpss_get_order( $order_id ) : null;
		$pending = $order ? (float) wpss_get_order_provider()->get_item_meta( $order_id, OrderWorkflowManager::REFUND_PENDING_META ) : 0.0;

		if ( ! $order || $pending <= 0 ) {
			wp_die( esc_html__( 'This order has no manual refund pending.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		wpss_get_order_provider()->update_item_meta( $order_id, OrderWorkflowManager::REFUND_PENDING_META, 0 );

		// A full manual refund closes the payment the same way a gateway
		// refund would; a partial leaves the rest of the payment in place. A
		// cancellation refunds whatever was left, so it closes it too - the
		// order used to stay "paid" after the money went back (10336731713).
		if ( in_array( $order->status, array( ServiceOrder::STATUS_REFUNDED, ServiceOrder::STATUS_CANCELLED ), true ) ) {
			$order->update( array( 'payment_status' => 'refunded' ) );
		}

		/**
		 * Fires when an admin marks a manual refund as sent to the buyer.
		 *
		 * @since 1.9.2
		 *
		 * @param int          $order_id Order ID.
		 * @param float        $amount   Amount the admin sent back.
		 * @param ServiceOrder $order    Order.
		 */
		do_action( 'wpss_order_refund_marked_sent', $order_id, (float) $pending, $order );

		wpss_log( "Manual refund of {$pending} for order {$order_id} marked as sent by user " . get_current_user_id() . '.' );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => 'wpss-orders',
					'action'   => 'view',
					'order_id' => $order_id,
					'updated'  => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Admin retries a refund the gateway refused.
	 *
	 * @since 1.8.0
	 * @return void
	 */
	public function handle_retry_refund(): void {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		if ( ! isset( $_POST['wpss_retry_refund_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpss_retry_refund_nonce'] ) ), 'wpss_retry_refund_' . $order_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		$result = ( new OrderService() )->retry_refund( $order_id );

		// Back to the order either way. A refusal is an expected outcome, not
		// an error page: the Refund failed box on the order already shows the
		// gateway's latest message and the attempt count.
		$args = array(
			'page'     => 'wpss-orders',
			'action'   => 'view',
			'order_id' => $order_id,
		);

		if ( $result['ok'] ) {
			$args['updated'] = '1';
		} else {
			$args += $this->signed_error_args( (string) ( $result['message'] ?? '' ) );
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The missing-Terms problem, or null when there is none or the owner dismissed it for these gateways.
	 *
	 * One condition and one wording for the notice and the Dashboard's Finish setting up block.
	 *
	 * @since 1.9.4
	 *
	 * @return array{title: string, text: string, url: string, label: string, dismiss: string}|null
	 */
	private function terms_problem(): ?array {
		$terms_id = (int) get_option( 'wpss_terms_page' );

		if ( $terms_id && 'publish' === get_post_status( $terms_id ) ) {
			return null;
		}

		if ( ! wpss_terms_notice_due() ) {
			return null;
		}

		$signature = $this->live_gateway_signature();

		if ( get_user_meta( get_current_user_id(), '_wpss_terms_notice_dismissed', true ) === $signature ) {
			return null;
		}

		return array(
			'title'   => __( 'Checkout can take payments on this site, but no Terms page is mapped.', 'wp-sell-services' ),
			'text'    => __( 'Checkout has nothing to link to, so buyers agree to nothing in writing - which is the gap owners usually find out about during a dispute. Map a page you have written; we never publish one for you.', 'wp-sell-services' ),
			'url'     => wpss_get_settings_url( 'pages' ),
			'label'   => __( 'Map a terms page', 'wp-sell-services' ),
			'dismiss' => $signature,
		);
	}

	/**
	 * What the owner still has to do before the marketplace works, for the Dashboard's Finish setting up block.
	 *
	 * Derived on every load, nothing stored: the setup-health problems, the missing Terms page and an
	 * empty catalog, each worded as its notice is. Rows the owner dismissed as a notice stay dismissed.
	 * Empty when the marketplace is ready (Basecamp 10550887795).
	 *
	 * @since 1.9.4
	 *
	 * @return array<string, array{text: string, url: string, label: string, title?: string, dismiss?: string}>
	 */
	public function get_setup_steps(): array {
		$steps = array();

		foreach ( $this->get_setup_health_problems() as $key => $problem ) {
			if ( isset( $problem['dismiss'] ) && get_user_meta( get_current_user_id(), '_wpss_pages_notice_dismissed', true ) === $problem['dismiss'] ) {
				continue;
			}
			$steps[ $key ] = $problem;
		}

		$terms = $this->terms_problem();
		if ( $terms ) {
			$steps['terms'] = $terms;
		}

		if ( ! (int) wp_count_posts( 'wpss_service' )->publish ) {
			$steps['services'] = array(
				'text'  => __( 'No services are published yet, so buyers find an empty catalog. Add one yourself, or invite vendors to sign up.', 'wp-sell-services' ),
				'url'   => admin_url( 'post-new.php?post_type=wpss_service' ),
				'label' => __( 'Add a service', 'wp-sell-services' ),
			);
		}

		return $steps;
	}

	/**
	 * The WPSS Dashboard, the one screen that carries the owner's full notices.
	 * Other screens stay clear so their own content comes first (Basecamp 10337159668);
	 * the Dashboard's action tiles count what waits.
	 *
	 * @return bool
	 */
	private static function is_dashboard_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen && 'toplevel_page_wp-sell-services' === $screen->id;
	}

	/**
	 * Tell the owner which of their sellers this update kept selling.
	 *
	 * 1.7.1 made an approved vendor profile the requirement for selling, and
	 * {@see \WPSellServices\Core\Activator::migrate_existing_sellers()} gave a
	 * profile to everyone who was already selling without one. That is a change
	 * to accounts the owner did not make, so it is reported rather than done
	 * quietly, with the filtered list to check it against.
	 *
	 * Dismissible against the count, which never changes again after the
	 * one-time migration - so dismissing it once dismisses it for good.
	 *
	 * @since 1.7.1
	 * @return void
	 */
	public function migrated_sellers_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// The Vendors screen only: it is about vendors, and on every other
		// screen it pushed the page's own content down (Basecamp 10337159668).
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || ! wpss_is_admin_page( (string) $screen->id, 'wpss-vendors' ) ) {
			return;
		}

		$count = (int) get_option( \WPSellServices\Core\Activator::MIGRATED_SELLERS_OPTION, 0 );

		if ( $count < 1 ) {
			return;
		}

		$signature = (string) $count;

		if ( get_user_meta( get_current_user_id(), '_wpss_sellers_notice_dismissed', true ) === $signature ) {
			return;
		}

		printf(
			'<div class="notice notice-info is-dismissible wpss-dismissible-notice" data-notice="sellers" data-signature="%s" data-nonce="%s"><p><strong>%s</strong> %s</p><p><a class="button" href="%s">%s</a></p></div>',
			esc_attr( $signature ),
			esc_attr( wp_create_nonce( 'wpss_dismiss_notice' ) ),
			esc_html(
				sprintf(
					/* translators: %s: number of sellers. */
					_n(
						'%s vendor kept their selling access in this update.',
						'%s vendors kept their selling access in this update.',
						$count,
						'wp-sell-services'
					),
					number_format_i18n( $count )
				)
			),
			esc_html__( 'This update made an approved vendor profile the requirement for selling. These people were already selling before it - they have a service, an order or a proposal - so their access was preserved and nothing changed for their buyers. Nobody else was given access.', 'wp-sell-services' ),
			esc_url( admin_url( 'admin.php?page=wpss-vendors&status=migrated' ) ),
			esc_html__( 'Review these vendors', 'wp-sell-services' )
		);
	}

	/**
	 * Identify the currently live gateway set.
	 *
	 * Used so a dismissal applies to the configuration it was made against.
	 * Enabling a second gateway is a new decision about taking money, and the
	 * Terms question deserves asking again.
	 *
	 * @since 1.7.0
	 * @return string Short stable hash of the live gateway ids.
	 */
	private function live_gateway_signature(): string {
		$ids = array();

		foreach ( wpss()->get_payment_gateways() as $id => $gateway ) {
			if ( 'test' === $id ) {
				continue;
			}
			if ( $gateway instanceof \WPSellServices\Integrations\Contracts\PaymentGatewayInterface && $gateway->is_enabled() ) {
				$ids[] = (string) $id;
			}
		}

		sort( $ids );

		return substr( md5( implode( ',', $ids ) ), 0, 12 );
	}

	/**
	 * Dismiss one of the plugin's dismissible admin notices.
	 *
	 * Generic on purpose. The pages notice once shipped with its own action
	 * and its own handler; a second notice doing the same would have made a
	 * second pair, and a third a third. The notice key is whitelisted,
	 * so this cannot be used to write arbitrary user meta.
	 *
	 * @since 1.7.0
	 * @return void
	 */
	public function ajax_dismiss_notice(): void {
		check_ajax_referer( 'wpss_dismiss_notice', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}

		$allowed = array(
			'terms'   => '_wpss_terms_notice_dismissed',
			'pages'   => '_wpss_pages_notice_dismissed',
			'sellers' => '_wpss_sellers_notice_dismissed',
		);
		$notice  = isset( $_POST['notice'] ) ? sanitize_key( wp_unslash( $_POST['notice'] ) ) : '';

		if ( ! isset( $allowed[ $notice ] ) ) {
			wp_send_json_error();
		}

		// The signature is stored rather than a bare true, so the notice
		// returns if the gateway configuration changes underneath it.
		$signature = isset( $_POST['signature'] ) ? sanitize_key( wp_unslash( $_POST['signature'] ) ) : '1';

		update_user_meta( get_current_user_id(), $allowed[ $notice ], $signature );
		wp_send_json_success();
	}

	/**
	 * Everything that stops this marketplace working, in one list.
	 *
	 * Three notices used to answer three of these questions separately, and a
	 * fourth (no enabled gateway) was never asked: with demo payments on but
	 * WP_DEBUG off the Test gateway registers yet never enables, so the owner
	 * read "checkout is simulated" while buyers read "no payment methods".
	 * A selected store rail whose plugin was deactivated fell back to
	 * Standalone without a word. Public so the contract test can read it.
	 *
	 * @since 1.7.1
	 *
	 * @return array<string, array{text: string, url: string, label: string, dismiss?: string, extra?: array{url: string, label: string}}>
	 *         Keyed by problem; `dismiss` is a signature a dismissal is stored against.
	 */
	public function get_setup_health_problems(): array {
		$problems = array();

		// Pages: every registry page, since links to an unpublished one either
		// 404 or vanish, and only the owner can say which they meant.
		$missing = array();

		foreach ( wpss_get_page_definitions() as $key => $definition ) {
			if ( wpss_get_page_id( $key ) ) {
				continue;
			}

			$missing[ $key ] = empty( $definition['required'] )
				/* translators: %s: page title */
				? sprintf( __( 'Optional page %s is missing or unpublished; links to it are hidden.', 'wp-sell-services' ), $definition['title'] )
				/* translators: %s: page title */
				: sprintf( __( 'Required page %s is missing or unpublished.', 'wp-sell-services' ), $definition['title'] );
		}

		if ( $missing ) {
			$problems['pages'] = array(
				'text'    => implode( ' ', $missing ),
				'url'     => wpss_get_settings_url( 'pages' ),
				'label'   => __( 'Map pages', 'wp-sell-services' ),
				'dismiss' => substr( md5( implode( ',', array_keys( $missing ) ) ), 0, 12 ),
			);
		}

		// Rail: the setting names a store plugin that is not running.
		$manager    = wpss()->get_integration_manager();
		$active     = $manager ? $manager->get_active_adapter() : null;
		$configured = (string) wpss_get_option( 'general', 'ecommerce_platform', 'auto' );

		if ( $active && 'auto' !== $configured && $configured !== $active->get_id() ) {
			$wanted           = $manager->get_adapter( $configured );
			$problems['rail'] = array(
				'text'  => sprintf(
					/* translators: 1: selected store plugin, 2: the rail checkout is actually using */
					__( 'Settings say %1$s but that plugin is not active; checkout is running on %2$s.', 'wp-sell-services' ),
					$wanted ? $wanted->get_name() : ucfirst( $configured ),
					$active->get_name()
				),
				'url'   => wpss_get_settings_url( 'general' ),
				'label' => __( 'Review store setting', 'wp-sell-services' ),
			);
		}

		// Gateways: only where our own checkout takes the money.
		if ( wpss_uses_standalone_payments() ) {
			// What buyers are offered: enabled and able to take the store currency.
			$enabled = array_map( 'strval', array_keys( wpss_get_checkout_gateways() ) );

			if ( ! $enabled ) {
				$any_on              = array_filter( wpss()->get_payment_gateways(), static fn( $gateway ) => $gateway->is_enabled() );
				$problems['gateway'] = array(
					'text'  => $any_on
						/* translators: %s: currency code */
						? sprintf( __( 'No enabled payment method takes %s. Buyers cannot check out.', 'wp-sell-services' ), wpss_get_currency() )
						: __( 'No payment method is enabled. Buyers cannot check out.', 'wp-sell-services' ),
					'url'   => wpss_get_settings_url( 'payments' ),
					'label' => __( 'Set up payments', 'wp-sell-services' ),
				);
			} elseif ( array( 'test' ) === $enabled || wpss_demo_payments_enabled() ) {
				$problems['demo'] = array(
					'text'  => __( 'Demo payments are on. Checkout is simulated so you can test the whole buying flow - no money moves and no card is charged. Configure a payment gateway, or save the Offline payment settings, before taking real orders; this notice clears itself once one is ready.', 'wp-sell-services' ),
					'url'   => wpss_get_settings_url( 'payments' ),
					'label' => __( 'Set up payments', 'wp-sell-services' ),
					// The opt-out is what makes wpss_demo_payments reachable, so an owner can run a live
					// store with no gateway yet rather than a simulated checkout.
					'extra' => array(
						'url'   => wp_nonce_url( admin_url( 'admin-post.php?action=wpss_disable_demo_payments' ), 'wpss_disable_demo_payments' ),
						'label' => __( 'Turn demo payments off', 'wp-sell-services' ),
					),
				);
			} elseif ( in_array( 'offline', $enabled, true ) && ( new \WPSellServices\Integrations\Gateways\OfflineGateway() )->needs_instructions() ) {
				$problems['offline_instructions'] = array(
					'text'    => __( 'Offline payment is on, but you have not written how buyers should pay you. Until you do, each buyer waits for an email from you with your payment details.', 'wp-sell-services' ),
					'url'     => wpss_get_settings_url( 'payments' ),
					'label'   => __( 'Write payment instructions', 'wp-sell-services' ),
					'dismiss' => 'offline-instructions',
				);
			}
		}

		// Sign-up: vendor registration is open, but WordPress lets nobody create an account, so a
		// visitor's Become a Vendor and Create Account both say sign-up is closed (Basecamp 10550842350).
		if ( 'closed' !== wpss_get_option( 'vendor', 'vendor_registration', 'open' ) && ! get_option( 'users_can_register' ) ) {
			$problems['signup'] = array(
				'text'  => __( 'Visitors cannot create accounts (WordPress: Anyone can register is off), so only existing members can become vendors or buyers. Turn it on, or set Vendor Registration to Closed if the marketplace is invite-only.', 'wp-sell-services' ),
				'url'   => admin_url( 'options-general.php' ),
				'label' => __( 'Open sign-up settings', 'wp-sell-services' ),
			);
		}

		// Background jobs: the queue has stopped, so timed work silently never happens.
		$stalled = \WPSellServices\Services\Scheduler::stalled_since();

		if ( $stalled ) {
			$problems['jobs'] = array(
				'text'  => sprintf(
					/* translators: 1: how long ago, e.g. "3 hours", 2: extra hint about DISABLE_WP_CRON or empty */
					__( 'Background jobs have not run for %1$s. Delayed message emails, late-order checks and auto-complete wait until they do. %2$s', 'wp-sell-services' ),
					human_time_diff( $stalled ),
					( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON )
						? __( 'WP-Cron is turned off on this site (DISABLE_WP_CRON), so a server cron job must call wp-cron.php. Ask your host to add one.', 'wp-sell-services' )
						: __( 'WP-Cron runs when people visit the site; if your host blocks it, ask them to add a server cron job that calls wp-cron.php.', 'wp-sell-services' )
				),
				'url'   => admin_url( 'tools.php?page=action-scheduler&status=past-due&s=wpss' ),
				'label' => __( 'View overdue jobs', 'wp-sell-services' ),
			);
		}

		return $problems;
	}

	/**
	 * Print the setup-health problems on the plugin's own screens.
	 *
	 * Pages is dismissible against the set of missing pages, so trashing
	 * another one asks again. The rest are not: a store that cannot take
	 * money is not something to hide, and each clears by fixing its cause.
	 *
	 * @since 1.7.1
	 * @return void
	 */
	public function setup_health_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		// The Dashboard lists these in Finish setting up instead (Basecamp 10550887795).
		if ( ! $screen || ! $this->is_plugin_page( (string) $screen->id ) || 'toplevel_page_wp-sell-services' === $screen->id ) {
			return;
		}

		foreach ( $this->get_setup_health_problems() as $key => $problem ) {
			$attrs = '';

			if ( isset( $problem['dismiss'] ) ) {
				if ( get_user_meta( get_current_user_id(), '_wpss_pages_notice_dismissed', true ) === $problem['dismiss'] ) {
					continue;
				}

				$attrs = sprintf(
					' is-dismissible wpss-dismissible-notice" data-notice="%s" data-signature="%s" data-nonce="%s',
					esc_attr( $key ),
					esc_attr( $problem['dismiss'] ),
					esc_attr( wp_create_nonce( 'wpss_dismiss_notice' ) )
				);
			}

			$buttons = sprintf( '<a href="%s" class="button button-primary">%s</a>', esc_url( $problem['url'] ), esc_html( $problem['label'] ) );

			if ( isset( $problem['extra'] ) ) {
				$buttons .= sprintf( ' <a href="%s" class="button">%s</a>', esc_url( $problem['extra']['url'] ), esc_html( $problem['extra']['label'] ) );
			}

			printf(
				'<div class="notice notice-warning%s"><p><strong>%s</strong> %s</p><p>%s</p></div>',
				$attrs, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each attribute escaped above.
				esc_html__( 'WP Sell Services:', 'wp-sell-services' ),
				esc_html( $problem['text'] ),
				$buttons // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			);
		}
	}

	/**
	 * Turn the simulated checkout off for good.
	 *
	 * An explicit opt-out, so a store that is live but has not configured a
	 * gateway yet shows buyers nothing rather than a demo checkout. Reversed by
	 * configuring a real gateway, which is what the notice asks for anyway.
	 *
	 * @since 1.4.0
	 * @return void
	 */
	public function disable_demo_payments(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change payment settings.', 'wp-sell-services' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'wpss_disable_demo_payments' );

		update_option( 'wpss_demo_payments', 'no' );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Initialize AJAX handlers.
	 *
	 * @return void
	 */
	private function init_ajax_handlers(): void {
		add_action( 'wp_ajax_wpss_get_service_packages', array( $this, 'ajax_get_service_packages' ) );
		add_action( 'wp_ajax_wpss_admin_search', array( $this, 'ajax_admin_search' ) );
		add_action( 'wp_ajax_wpss_import_demo_content', array( $this, 'ajax_import_demo_content' ) );
		add_action( 'wp_ajax_wpss_delete_demo_content', array( $this, 'ajax_delete_demo_content' ) );
		add_action( 'admin_post_wpss_update_order', array( $this, 'handle_update_order' ) );
		add_action( 'admin_post_wpss_resolve_dispute', array( $this, 'handle_resolve_dispute' ) );
	}

	/**
	 * AJAX: search source for wpss_admin_search_select() pickers.
	 *
	 * A type=service search returns published services with the vendor and starting
	 * price Create Order reads; type=seller returns active sellers only; type=user
	 * returns any user. Capped at 20 rows, so no picker ever loads a full list
	 * (Basecamp 10337161480).
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function ajax_admin_search(): void {
		check_ajax_referer( 'wpss_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sell-services' ) ), 403 );
		}

		$type  = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		$term  = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';
		$limit = 20;
		$items = array();

		if ( 'service' === $type ) {
			$services = get_posts(
				array(
					'post_type'      => 'wpss_service',
					'post_status'    => 'publish',
					's'              => $term,
					'posts_per_page' => $limit,
					'orderby'        => 'title',
					'order'          => 'ASC',
				)
			);
			foreach ( $services as $service ) {
				$vendor  = get_userdata( (int) $service->post_author );
				$price   = (float) get_post_meta( $service->ID, '_wpss_starting_price', true );
				$items[] = array(
					'id'    => $service->ID,
					'label' => $service->post_title . ( $vendor ? ' (' . $vendor->display_name . ')' : '' ) . ( $price ? ' - ' . wpss_format_price( $price ) : '' ),
					// Read by admin-manual-order.js from the selected option, as before.
					'data'  => array(
						'vendor'        => (int) $service->post_author,
						'vendor-label'  => $vendor ? $vendor->display_name . ' (' . $vendor->user_email . ')' : '',
						// Only an active seller may be the order's vendor; the form
						// pre-fills the author only when this is 1.
						'vendor-active' => wpss_is_vendor( (int) $service->post_author ) ? 1 : 0,
						'price'         => $price,
					),
				);
			}
		} else {
			$users = 'seller' === $type
				? ( new \WPSellServices\Database\Repositories\VendorProfileRepository() )->search_active( $term, $limit )
				: get_users(
					array(
						'search'         => '*' . $term . '*',
						'search_columns' => array( 'user_login', 'user_email', 'display_name' ),
						'number'         => $limit,
						'orderby'        => 'display_name',
						'fields'         => array( 'ID', 'display_name', 'user_email' ),
					)
				);
			foreach ( $users as $user ) {
				$items[] = array(
					'id'    => (int) $user->ID,
					'label' => $user->display_name . ' (' . $user->user_email . ')',
				);
			}
		}

		wp_send_json_success( $items );
	}

	/**
	 * AJAX handler to get service packages.
	 *
	 * @return void
	 */
	public function ajax_get_service_packages(): void {
		check_ajax_referer( 'wpss_create_manual_order', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sell-services' ) ) );
		}

		$service_id = absint( $_POST['service_id'] ?? 0 );

		if ( ! $service_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid service ID.', 'wp-sell-services' ) ) );
		}

		$packages = wpss_get_service_packages( $service_id );

		$formatted_packages = array();
		foreach ( $packages as $index => $package ) {
			$formatted_packages[] = array(
				'id'              => $index,
				'name'            => $package['name'] ?? __( 'Standard', 'wp-sell-services' ),
				'price'           => (float) ( $package['price'] ?? 0 ),
				'formatted_price' => wpss_format_price( (float) ( $package['price'] ?? 0 ) ),
				'delivery_days'   => (int) ( $package['delivery_days'] ?? 7 ),
				'revisions'       => (int) ( $package['revisions'] ?? 0 ),
			);
		}

		wp_send_json_success( array( 'packages' => $formatted_packages ) );
	}

	/**
	 * Handle order status update from admin-post.php.
	 *
	 * @return void
	 */
	public function handle_update_order(): void {
		// Verify nonce.
		if ( ! isset( $_POST['wpss_order_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpss_order_nonce'] ) ), 'wpss_update_order' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		// Admin only: hold, resume and status changes are the site owner's tools (vendors act through the dashboard).
		$order_id   = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$has_access = current_user_can( 'manage_options' );

		if ( ! $has_access ) {
			wp_die( esc_html__( 'Permission denied.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}
		$status = isset( $_POST['order_status'] ) ? sanitize_key( $_POST['order_status'] ) : '';

		if ( ! $order_id || ! $status ) {
			wp_die( esc_html__( 'Invalid request.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		// The one list of statuses a person may set by hand. Refunds and
		// disputes have their own actions; this form used to allow "disputed",
		// which left an order in dispute with no dispute behind it.
		if ( ! isset( OrderService::get_settable_statuses()[ $status ] ) ) {
			wp_die( esc_html__( 'Invalid status.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		// Use OrderService for transition validation, timestamps, logging, and hooks.
		$order_service = new OrderService();
		$order         = $order_service->get( $order_id );

		if ( ! $order ) {
			$update_status = 'error';
		} elseif ( $order->status === $status ) {
			$update_status = 'unchanged';
		} else {
			$result        = $order_service->update_status( $order_id, $status );
			$update_status = $result ? '1' : 'error';
		}

		$redirect_url = add_query_arg(
			array(
				'page'     => 'wpss-orders',
				'action'   => 'view',
				'order_id' => $order_id,
				'updated'  => $update_status,
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Handle dispute resolution form submission.
	 *
	 * @return void
	 */
	public function handle_resolve_dispute(): void {
		if ( ! isset( $_POST['wpss_dispute_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpss_dispute_nonce'] ) ), 'wpss_resolve_dispute' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		$dispute_id = isset( $_POST['dispute_id'] ) ? absint( $_POST['dispute_id'] ) : 0;
		$status     = isset( $_POST['dispute_status'] ) ? sanitize_key( $_POST['dispute_status'] ) : '';
		$resolution = isset( $_POST['resolution'] ) ? sanitize_key( $_POST['resolution'] ) : '';
		$notes      = isset( $_POST['admin_notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['admin_notes'] ) ) : '';

		if ( ! $dispute_id || ! $status ) {
			wp_die( esc_html__( 'Invalid request.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		$dispute_service = new DisputeService();
		$error           = '';

		// Three doors, one state machine. Validation (resolution type, partial
		// amount) lives in resolve(); closing goes through the workflow so the
		// order is restored; everything else is a plain transition.
		if ( DisputeService::STATUS_RESOLVED === $status ) {
			// Cast IS the sanitisation for a money field - there is no
			// sanitize_* that returns a float. Nonce verified above.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$refund_amount = isset( $_POST['refund_amount'] ) ? (float) wp_unslash( $_POST['refund_amount'] ) : 0.0;

			$result = $dispute_service->resolve( $dispute_id, $resolution, $notes, get_current_user_id(), $refund_amount );
			$error  = $result ? '' : $dispute_service->last_error();
		} elseif ( DisputeService::STATUS_ESCALATED === $status ) {
			// Escalating tells both parties and the other admins and records the
			// reason, so every door goes through the one workflow method.
			$escalated = ( new \WPSellServices\Services\DisputeWorkflowManager() )->escalate( $dispute_id, $notes, get_current_user_id() );
			$result    = ! empty( $escalated['success'] );
			$error     = $result ? '' : (string) $escalated['message'];
		} elseif ( DisputeService::STATUS_CLOSED === $status ) {
			$closed = ( new \WPSellServices\Services\DisputeWorkflowManager() )->cancel( $dispute_id, get_current_user_id(), $notes );
			$result = ! empty( $closed['success'] );
			$error  = $result ? '' : (string) $closed['message'];
		} else {
			// A resolution type belongs to a resolved dispute only; resolve() writes it.
			$result = $dispute_service->transition( $dispute_id, $status, array( 'note' => $notes ) );
			$error  = $result ? '' : $dispute_service->last_error();
		}

		$redirect_url = add_query_arg(
			array(
				'page'       => 'wpss-disputes',
				'action'     => 'view',
				'dispute_id' => $dispute_id,
				'updated'    => $result ? '1' : '0',
				'wpss_error' => $error ? $error : false,
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Enqueue admin styles.
	 *
	 * @param string $hook The current admin page hook.
	 * @return void
	 */
	public function enqueue_styles( string $hook ): void {
		global $post_type;

		$current_screen = get_current_screen();
		$is_taxonomy    = $current_screen && in_array( $current_screen->taxonomy, array( 'wpss_service_category', 'wpss_service_tag' ), true );

		// Load on plugin pages, CPT edit screens, or taxonomy screens.
		$load_assets = $this->is_plugin_page( $hook )
			|| ( $post_type && in_array( $post_type, array( 'wpss_service', 'wpss_request' ), true ) )
			|| $is_taxonomy;

		if ( ! $load_assets ) {
			return;
		}

		// Design-system tokens. Until 1.6.1 these were registered ONLY on the
		// frontend, so in admin --wpss-primary and the --wpss-vendor-green alias
		// were undefined and every `var( --wpss-vendor-green, #1dbf73 )` fell
		// through to its hardcoded fallback -- the whole admin kept rendering the
		// retired green accent the 1.6.0 work was meant to end.
		wpss_register_design_system( true );

		wp_enqueue_style(
			'wpss-admin',
			\WPSS_PLUGIN_URL . 'assets/css/admin.css',
			array( 'wpss-design-system' ),
			\WPSS_VERSION
		);
		wp_style_add_data( 'wpss-admin', 'rtl', 'replace' );

		// The dispute detail renders the order view's delivery and requirements
		// blocks (Basecamp 10337171525); the order detail loads it in OrderScreen.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen switch.
		if ( str_ends_with( $hook, '_page_wpss-disputes' ) && isset( $_GET['action'] ) && 'view' === sanitize_key( wp_unslash( $_GET['action'] ) ) ) {
			wpss_enqueue_order_view_style();
		}

		// Settings page CSS (loaded only on settings page).
		if ( $this->is_settings_page( $hook ) ) {
			wp_enqueue_style(
				'wpss-admin-settings',
				\WPSS_PLUGIN_URL . 'assets/css/admin-settings.css',
				array( 'wpss-admin' ),
				\WPSS_VERSION
			);
			wp_style_add_data( 'wpss-admin-settings', 'rtl', 'replace' );
		}

		// Color picker for category taxonomy.
		if ( $is_taxonomy ) {
			wp_enqueue_style( 'wp-color-picker' );
		}
	}

	/**
	 * Enqueue admin scripts.
	 *
	 * @param string $hook The current admin page hook.
	 * @return void
	 */
	public function enqueue_scripts( string $hook ): void {
		global $post_type;

		$current_screen = get_current_screen();
		$is_taxonomy    = $current_screen && in_array( $current_screen->taxonomy, array( 'wpss_service_category', 'wpss_service_tag' ), true );

		// Load on plugin pages, CPT edit screens, or taxonomy screens.
		$load_assets = $this->is_plugin_page( $hook )
			|| ( $post_type && in_array( $post_type, array( 'wpss_service', 'wpss_request' ), true ) )
			|| $is_taxonomy;

		if ( ! $load_assets ) {
			return;
		}

		wp_enqueue_media();

		// Shared UI primitives: wpssConfirm (Promise modal) + wpssToast fallback.
		// Enqueued globally on all WPSS admin surfaces so Pro's admin.js can rely
		// on window.wpssConfirm being present (loaded in footer before pro script).
		ScriptRegistry::enqueue_ui();

		// Settings saved via the options.php round-trip reload with
		// settings-updated=true but custom admin pages never render core's
		// notice — surface the confirmation as a design-system toast.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag from core options.php redirect.
		if ( isset( $_GET['settings-updated'] ) && 'true' === sanitize_key( wp_unslash( $_GET['settings-updated'] ) ) ) {
			// What options.php handed back: its own "Settings saved." or the errors a sanitizer added
			// with add_settings_error(). A fixed "Settings saved." toast hid every refusal.
			$toasts = array();

			foreach ( get_settings_errors() as $notice ) {
				$toasts[] = array( wp_strip_all_tags( (string) $notice['message'] ), 'error' === $notice['type'] ? 'error' : 'success' );
			}

			if ( ! $toasts ) {
				$toasts[] = array( __( 'Settings saved.', 'wp-sell-services' ), 'success' );
			}

			wp_add_inline_script(
				'wpss-ui',
				sprintf(
					'(function(){var t=%s;var fire=function(){if(window.wpssToast){t.forEach(function(n){wpssToast(n[0],n[1]);});}else{setTimeout(fire,200);}};if("loading"===document.readyState){document.addEventListener("DOMContentLoaded",fire);}else{fire();}})();',
					wp_json_encode( $toasts )
				)
			);
		}

		wp_enqueue_script(
			'wpss-admin',
			\WPSS_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery', 'jquery-ui-sortable', 'wp-util' ),
			\WPSS_VERSION,
			true
		);
		wp_set_script_translations( 'wpss-admin', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

		wp_localize_script(
			'wpss-admin',
			'wpssAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wpss_admin_nonce' ),
				'i18n'    => array(
					'selectImage'  => __( 'Select image', 'wp-sell-services' ),
					'selectImages' => __( 'Select images', 'wp-sell-services' ),
					'useImage'     => __( 'Use image', 'wp-sell-services' ),
					'confirm'      => __( 'Are you sure?', 'wp-sell-services' ),
				),
			)
		);

		// Lucide icons — all plugin admin pages (Packet H house-style).
		wp_enqueue_script(
			'lucide',
			\WPSS_PLUGIN_URL . 'assets/js/vendor/lucide.min.js',
			array(),
			'0.460.0',
			true
		);

		// Unified icon bootstrap: listens for wpss:icons:refresh so dynamically
		// injected modal / AJAX markup re-hydrates Lucide icons.
		wp_enqueue_script(
			'wpss-icons',
			\WPSS_PLUGIN_URL . 'assets/js/wpss-icons.js',
			array( 'lucide' ),
			\WPSS_VERSION,
			true
		);

		// Legacy admin-icons.js kept for BC (single createIcons call) but
		// wpss-icons.js is now the canonical listener.
		wp_enqueue_script(
			'wpss-admin-icons',
			\WPSS_PLUGIN_URL . 'assets/js/admin-icons.js',
			array( 'lucide', 'wpss-icons' ),
			\WPSS_VERSION,
			true
		);
		wp_set_script_translations( 'wpss-admin-icons', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

		// Reports queue: confirm before suspending or closing an account.
		if ( wpss_is_admin_page( $hook, 'wpss-reports' ) ) {
			wp_enqueue_script(
				'wpss-admin-reports',
				\WPSS_PLUGIN_URL . 'assets/js/admin-reports.js',
				array( 'wpss-ui' ),
				\WPSS_VERSION,
				true
			);
			wp_set_script_translations( 'wpss-admin-reports', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );
		}

		// Settings page scripts.
		if ( $this->is_settings_page( $hook ) ) {
			wp_enqueue_script(
				'wpss-admin-settings-nav',
				\WPSS_PLUGIN_URL . 'assets/js/admin-settings-nav.js',
				array( 'wpss-ui', 'wp-i18n' ),
				\WPSS_VERSION,
				true
			);
			wp_set_script_translations( 'wpss-admin-settings-nav', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

			// Pages tab: create page AJAX.
			wp_enqueue_script(
				'wpss-admin-settings-pages',
				\WPSS_PLUGIN_URL . 'assets/js/admin-settings-pages.js',
				array( 'jquery', 'wpss-ui' ),
				\WPSS_VERSION,
				true
			);
			wp_set_script_translations( 'wpss-admin-settings-pages', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

			wp_localize_script(
				'wpss-admin-settings-pages',
				'wpssSettingsPages',
				array(
					'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
					'homeUrl'        => home_url( '/' ),
					'nonce'          => wp_create_nonce( 'wpss_settings_nonce' ),
					'noTitle'        => __( 'Page title not defined.', 'wp-sell-services' ),
					/* translators: %s: page title */
					'confirmCreate'  => __( 'Create a new page titled "%s"?', 'wp-sell-services' ),
					'creating'       => __( 'Creating...', 'wp-sell-services' ),
					'existingLinked' => __( 'Existing page linked!', 'wp-sell-services' ),
					'pageCreated'    => __( 'Page created!', 'wp-sell-services' ),
					'createPage'     => __( 'Create page', 'wp-sell-services' ),
					'createFailed'   => __( 'Failed to create page.', 'wp-sell-services' ),
					'ajaxError'      => __( 'An error occurred. Please try again.', 'wp-sell-services' ),
				)
			);

			// Emails tab: test email AJAX.
			wp_enqueue_script(
				'wpss-admin-settings-emails',
				\WPSS_PLUGIN_URL . 'assets/js/admin-settings-emails.js',
				array( 'jquery' ),
				\WPSS_VERSION,
				true
			);
			wp_set_script_translations( 'wpss-admin-settings-emails', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

			wp_localize_script(
				'wpss-admin-settings-emails',
				'wpssSettingsEmails',
				array(
					'sending'   => __( 'Sending…', 'wp-sell-services' ),
					'sendTest'  => __( 'Send test email', 'wp-sell-services' ),
					'ajaxError' => __( 'Request failed. Please try again.', 'wp-sell-services' ),
				)
			);

			// Tax tab: the rates by country and state grid.
			wp_enqueue_script( 'wpss-admin-settings-tax', \WPSS_PLUGIN_URL . 'assets/js/admin-settings-tax.js', array(), \WPSS_VERSION, true );
			wp_localize_script(
				'wpss-admin-settings-tax',
				'wpssSettingsTax',
				array(
					'allCountry' => __( 'All of the country', 'wp-sell-services' ),
					'stateLabel' => __( 'State, or all of the country', 'wp-sell-services' ),
					'all'        => __( 'All', 'wp-sell-services' ),
					'stateCode'  => __( 'State code, blank for the whole country', 'wp-sell-services' ),
				)
			);

			// Advanced tab: demo content AJAX.
			wp_enqueue_script(
				'wpss-admin-settings-demo',
				\WPSS_PLUGIN_URL . 'assets/js/admin-settings-demo.js',
				array( 'jquery' ),
				\WPSS_VERSION,
				true
			);
			wp_set_script_translations( 'wpss-admin-settings-demo', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

			wp_localize_script(
				'wpss-admin-settings-demo',
				'wpssSettingsDemo',
				array(
					'confirmImport' => __( 'Import demo content? This will create sample services, vendors, and categories.', 'wp-sell-services' ),
					'importing'     => __( 'Importing...', 'wp-sell-services' ),
					'pleaseWait'    => __( 'Please wait, this may take a moment...', 'wp-sell-services' ),
					'importSuccess' => __( 'Demo content imported successfully!', 'wp-sell-services' ),
					'importFailed'  => __( 'Import failed', 'wp-sell-services' ),
					'importBtn'     => __( 'Import demo content', 'wp-sell-services' ),
					'confirmDelete' => __( 'Delete all demo content? This will permanently remove demo services, vendors, and empty categories. A demo service that a buyer has ordered is kept, with its vendor.', 'wp-sell-services' ),
					'deleting'      => __( 'Deleting...', 'wp-sell-services' ),
					'removing'      => __( 'Removing demo content...', 'wp-sell-services' ),
					'deleteSuccess' => __( 'Demo content deleted successfully!', 'wp-sell-services' ),
					'deleteFailed'  => __( 'Deletion failed.', 'wp-sell-services' ),
					'deleteBtn'     => __( 'Delete demo content', 'wp-sell-services' ),
					'ajaxError'     => __( 'An error occurred. Please try again.', 'wp-sell-services' ),
				)
			);
		}

		// Color picker for category taxonomy.
		if ( $is_taxonomy ) {
			wp_enqueue_script( 'wp-color-picker' );
		}
	}

	/**
	 * Add admin menu pages.
	 *
	 * @return void
	 */
	public function add_admin_menu(): void {
		/**
		 * Filter the admin menu label for white-labelling.
		 *
		 * @since 1.1.0
		 *
		 * @param string $label The menu label.
		 */
		$menu_label = apply_filters( 'wpss_admin_menu_label', __( 'Sell Services', 'wp-sell-services' ) );

		// Packet H: use a data-URL Lucide `store` glyph (instead of a legacy
		// dashicon class) so the admin-menu entry carries the house-style
		// icon consistently with the rest of the plugin.
		// Not obfuscation: WordPress's `menu_icon` API accepts a dashicon
		// class or an SVG data URL, and a data URL must be base64. The SVG
		// source is inline and readable directly above/below.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required encoding for an SVG data URL.
		$menu_icon = 'data:image/svg+xml;base64,' . base64_encode(
			'<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="m2 7 4.41-4.41A2 2 0 0 1 7.83 2h8.34a2 2 0 0 1 1.42.59L22 7"/><path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><path d="M15 22v-4a2 2 0 0 0-2-2h-2a2 2 0 0 0-2 2v4"/><path d="M2 7h20"/><path d="M22 7v3a2 2 0 0 1-2 2 2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 16 12a2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 12 12a2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 8 12a2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 4 12a2 2 0 0 1-2-2V7"/></svg>'
		);

		add_menu_page(
			__( 'WP Sell Services', 'wp-sell-services' ),
			$menu_label,
			'manage_options',
			'wp-sell-services',
			array( $this, 'render_dashboard_page' ),
			$menu_icon,
			30
		);

		add_submenu_page(
			'wp-sell-services',
			__( 'Dashboard', 'wp-sell-services' ),
			__( 'Dashboard', 'wp-sell-services' ),
			'manage_options',
			'wp-sell-services',
			array( $this, 'render_dashboard_page' )
		);

		// Note: Services CPT menus (All Services, Add New) are automatically added
		// since show_in_menu is set to 'wp-sell-services' in ServicePostType.

		// Add taxonomy submenu (not auto-added when using show_in_menu).
		add_submenu_page(
			'wp-sell-services',
			__( 'Service categories', 'wp-sell-services' ),
			__( 'Categories', 'wp-sell-services' ),
			'manage_categories',
			'edit-tags.php?taxonomy=wpss_service_category&post_type=wpss_service'
		);

		add_submenu_page(
			'wp-sell-services',
			__( 'Service tags', 'wp-sell-services' ),
			__( 'Tags', 'wp-sell-services' ),
			'manage_categories',
			'edit-tags.php?taxonomy=wpss_service_tag&post_type=wpss_service'
		);

		// Note: Buyer Requests CPT menus are automatically added
		// since show_in_menu is set to 'wp-sell-services' in BuyerRequestPostType.

		// Same count as the Dashboard's Payments to confirm card (Basecamp 10550842399).
		$to_confirm  = current_user_can( 'manage_options' ) ? wpss_count_payments_to_confirm() : 0;
		$orders_hook = add_submenu_page(
			'wp-sell-services',
			__( 'Orders', 'wp-sell-services' ),
			wpss_admin_menu_title( __( 'Orders', 'wp-sell-services' ), $to_confirm ),
			'wpss_manage_orders',
			'wpss-orders',
			array( $this, 'render_orders_page' )
		);

		if ( $orders_hook ) {
			add_action( 'load-' . $orders_hook, array( $this, 'add_orders_help_tabs' ) );
		}

		$disputes_hook = add_submenu_page(
			'wp-sell-services',
			__( 'Disputes', 'wp-sell-services' ),
			wpss_admin_menu_title( __( 'Disputes', 'wp-sell-services' ), wpss_count_disputes_awaiting_admin() ),
			'wpss_manage_disputes',
			'wpss-disputes',
			array( $this, 'render_disputes_page' )
		);

		if ( $disputes_hook ) {
			add_action( 'load-' . $disputes_hook, array( $this, 'add_disputes_help_tabs' ) );
		}

		add_submenu_page(
			'wp-sell-services',
			__( 'Settings', 'wp-sell-services' ),
			__( 'Settings', 'wp-sell-services' ),
			'wpss_manage_settings',
			'wpss-settings',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Register plugin settings.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		$this->settings->init();
	}

	/**
	 * Check if current page is a plugin page.
	 *
	 * @param string $hook The current admin page hook.
	 * @return bool
	 */
	private function is_plugin_page( string $hook ): bool {
		/*
		 * Page SLUGS, not hook suffixes. A submenu hook is built from the parent
		 * MENU TITLE, which Pro's White Label lets an owner rename, so a list of
		 * literal hooks stops matching on exactly the sites that paid for
		 * renaming. wpss_is_admin_page() compares the slug, which nobody can
		 * change.
		 *
		 * A new admin page that is not listed here still renders - it just
		 * renders with no plugin CSS, which reads as a styling bug rather than a
		 * missing registration. Add the slug in the same commit that adds the
		 * page.
		 */
		$plugin_pages = array(
			'wp-sell-services',
			'wpss-orders',
			'wpss-vendors',
			'wpss-withdrawals',
			'wpss-moderation',
			'wpss-review-moderation',
			'wpss-disputes',
			'wpss-settings',
			'wpss-notifications',
			'wpss-audit-log',
			'wpss-reports',
			'wpss-create-order',
			'wpss-setup-wizard',
			'wpss-upgrade',
		);

		if ( wpss_is_admin_page( $hook, ...$plugin_pages ) ) {
			return true;
		}

		// Anything else this plugin registers later, white-labelled or not.
		return str_contains( $hook, 'wpss' );
	}

	/**
	 * Check if the current page is a settings page.
	 *
	 * @param string $hook The current admin page hook.
	 * @return bool
	 */
	private function is_settings_page( string $hook ): bool {
		return str_contains( $hook, 'wpss-settings' );
	}

	/**
	 * Check if the Pro plugin is active.
	 *
	 * @return bool
	 */
	private function is_pro_active(): bool {
		return defined( 'WPSS_PRO_VERSION' );
	}

	/**
	 * Render dashboard page.
	 *
	 * @return void
	 */
	public function render_dashboard_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-sell-services' ) );
		}

		global $wpdb;

		// Get stats.
		$orders_table   = $wpdb->prefix . 'wpss_orders';
		$services_count = wp_count_posts( 'wpss_service' );
		$requests_count = wp_count_posts( 'wpss_request' );

		// One cached scan for every order tile (see wpss_get_order_aggregates()).
		$order_stats = wpss_get_order_aggregates();
		$revenue     = $order_stats->revenue;

		// Real orders only: tip, extension and milestone rows are parts of an
		// order and crowded it out of the list (Basecamp 10337159668).
		$sub_platforms = wpss_get_sub_order_platforms();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
		$recent_orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$orders_table} WHERE ( platform IS NULL OR platform NOT IN (" . implode( ', ', array_fill( 0, count( $sub_platforms ), '%s' ) ) . ') ) ORDER BY created_at DESC LIMIT 5', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$sub_platforms
			)
		);

		// The owner's queues: the same counts as each screen's own tab and its menu bubble (one
		// wpss_count_* helper per queue, Basecamp 10550910764), each linking to that tab (10337159668).
		$payments_to_confirm = wpss_count_payments_to_confirm();

		$queues = array(
			array(
				'count' => $payments_to_confirm,
				'label' => __( 'Payments to confirm', 'wp-sell-services' ),
				'url'   => admin_url( 'admin.php?page=wpss-orders&status=pending_payment&to_confirm=1&suborder_type=all' ),
				'icon'  => 'hand-coins',
			),
			array(
				'count' => wpss_count_vendors_awaiting_approval(),
				'label' => __( 'Vendors awaiting approval', 'wp-sell-services' ),
				'url'   => admin_url( 'admin.php?page=wpss-vendors&status=pending' ),
				'icon'  => 'user-check',
			),
			array(
				'count' => \WPSellServices\Services\ModerationService::is_enabled() ? wpss_count_pending_services() : 0, // With moderation off there is no queue to act on.
				'label' => __( 'Services awaiting moderation', 'wp-sell-services' ),
				'url'   => admin_url( 'admin.php?page=wpss-moderation&status=pending' ),
				'icon'  => 'badge-check',
			),
			array(
				'count' => $this->reports_page->count_by_status( 'open' ),
				'label' => __( 'Member reports', 'wp-sell-services' ),
				'url'   => admin_url( 'admin.php?page=wpss-reports&status=open' ),
				'icon'  => 'flag',
			),
			array(
				// Escalated is the one waiting on the owner; open and pending
				// review wait on the parties.
				'count' => wpss_count_disputes_awaiting_admin(),
				'label' => __( 'Disputes waiting on you', 'wp-sell-services' ),
				'url'   => admin_url( 'admin.php?page=wpss-disputes&status=escalated' ),
				'icon'  => 'shield-alert',
			),
			array(
				'count' => wpss_count_withdrawals_to_approve(),
				'label' => __( 'Withdrawals to approve', 'wp-sell-services' ),
				'url'   => admin_url( 'admin.php?page=wpss-withdrawals&status=pending' ),
				'icon'  => 'banknote',
			),
		);

		// Refund queues exist only once a refund goes wrong, so their tiles appear only then.
		// Each links to its list in the notices above. shortcut: the review count stops at 20 per list, the notice's own limit.
		$manual_refunds = count( wpss_get_pending_manual_refunds() );
		$review         = wpss_get_refund_review_items();
		$review_lists   = array_filter( array_map( 'count', $review ) );
		if ( $manual_refunds ) {
			$queues[] = array(
				'count' => $manual_refunds,
				'label' => __( 'Refunds to send by hand', 'wp-sell-services' ),
				'url'   => '#wpss-refunds-manual',
				'icon'  => 'hand-coins',
			);
		}
		if ( $review_lists ) {
			$queues[] = array(
				'count' => array_sum( $review_lists ),
				'label' => __( 'Refunds that need you', 'wp-sell-services' ),
				'url'   => '#wpss-refunds-' . array_key_first( $review_lists ),
				'icon'  => 'receipt',
			);
		}

		// Manual payments wait for the owner's Mark as paid; the card goes once none can arrive.
		$manual_on = array_filter( wpss_manual_gateway_ids(), static fn( $id ) => wpss()->get_payment_gateways()[ $id ]->is_enabled() );
		if ( ! $payments_to_confirm && ! $manual_on ) {
			array_shift( $queues );
		}
		?>
		<div class="wrap wpss-dashboard-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'WP Sell Services dashboard', 'wp-sell-services' ); ?></h1>
			<button type="button" class="page-title-action wpss-tour-replay">
				<?php esc_html_e( 'Replay tour', 'wp-sell-services' ); ?>
			</button>
			<hr class="wp-header-end">

			<div class="wpss-dashboard-grid">
				<?php $wpss_setup_steps = $this->get_setup_steps(); ?>
				<?php if ( $wpss_setup_steps ) : ?>
					<section class="wpss-setup-steps" aria-labelledby="wpss-setup-steps-title">
						<h2 id="wpss-setup-steps-title" class="wpss-setup-steps__title">
							<i data-lucide="list-checks" class="wpss-icon" aria-hidden="true"></i>
							<?php esc_html_e( 'Finish setting up', 'wp-sell-services' ); ?>
						</h2>
						<ul class="wpss-setup-steps__list">
							<?php foreach ( $wpss_setup_steps as $wpss_key => $wpss_step ) : ?>
								<?php
								$wpss_dismiss_attrs = isset( $wpss_step['dismiss'] )
									? sprintf( ' data-notice="%s" data-signature="%s" data-nonce="%s"', esc_attr( $wpss_key ), esc_attr( $wpss_step['dismiss'] ), esc_attr( wp_create_nonce( 'wpss_dismiss_notice' ) ) )
									: '';
								?>
								<li class="wpss-setup-steps__item<?php echo $wpss_dismiss_attrs ? ' wpss-dismissible-notice' : ''; ?>" data-step="<?php echo esc_attr( $wpss_key ); ?>"<?php echo $wpss_dismiss_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each value escaped above. ?>>
									<p class="wpss-setup-steps__text">
										<?php if ( isset( $wpss_step['title'] ) ) : ?>
											<strong><?php echo esc_html( $wpss_step['title'] ); ?></strong>
										<?php endif; ?>
										<?php echo esc_html( $wpss_step['text'] ); ?>
									</p>
									<span class="wpss-setup-steps__actions">
										<a class="button button-primary" href="<?php echo esc_url( $wpss_step['url'] ); ?>"><?php echo esc_html( $wpss_step['label'] ); ?></a>
										<?php if ( isset( $wpss_step['extra'] ) ) : ?>
											<a class="button" href="<?php echo esc_url( $wpss_step['extra']['url'] ); ?>"><?php echo esc_html( $wpss_step['extra']['label'] ); ?></a>
										<?php endif; ?>
										<?php if ( isset( $wpss_step['dismiss'] ) ) : ?>
											<button type="button" class="button-link notice-dismiss-link"><?php esc_html_e( 'Dismiss', 'wp-sell-services' ); ?></button>
										<?php endif; ?>
									</span>
								</li>
							<?php endforeach; ?>
						</ul>
					</section>
				<?php endif; ?>

				<!-- Daily action items — counts >0 are highlighted, =0 dim out
					so admin can confirm "nothing on my plate today" at a glance. -->
				<h2 class="wpss-stats-heading"><?php esc_html_e( 'Action items', 'wp-sell-services' ); ?></h2>
				<div class="wpss-stats-grid wpss-stats-grid--queues">
					<?php foreach ( $queues as $queue ) : ?>
						<a class="wpss-stat-card wpss-stat-card--icon wpss-stat-card--link <?php echo $queue['count'] > 0 ? 'is-active' : 'is-empty'; ?>" href="<?php echo esc_url( $queue['url'] ); ?>">
							<span class="wpss-stat-card__icon" aria-hidden="true"><i data-lucide="<?php echo esc_attr( $queue['icon'] ); ?>" class="wpss-icon"></i></span>
							<div class="wpss-stat-card__content">
								<span class="wpss-stat-card__value"><?php echo esc_html( number_format_i18n( $queue['count'] ) ); ?></span>
								<span class="wpss-stat-card__label"><?php echo esc_html( $queue['label'] ); ?></span>
							</div>
						</a>
					<?php endforeach; ?>
				</div>

				<!-- Marketplace health (rolling totals — read-only at-a-glance). -->
				<h2 class="wpss-stats-heading"><?php esc_html_e( 'Marketplace health', 'wp-sell-services' ); ?></h2>
				<div class="wpss-stats-grid">
					<div class="wpss-stat-card wpss-stat-card--icon">
						<span class="wpss-stat-card__icon" aria-hidden="true"><i data-lucide="shopping-cart" class="wpss-icon"></i></span>
						<div class="wpss-stat-card__content">
							<a class="wpss-stat-card__value" href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-orders' ) ); ?>"><?php echo esc_html( (string) $order_stats->total ); ?></a>
							<span class="wpss-stat-card__label"><?php esc_html_e( 'Total orders', 'wp-sell-services' ); ?></span>
						</div>
					</div>

					<div class="wpss-stat-card wpss-stat-card--icon">
						<span class="wpss-stat-card__icon wpss-stat-card__icon--warning" aria-hidden="true"><i data-lucide="clock" class="wpss-icon"></i></span>
						<div class="wpss-stat-card__content">
							<a class="wpss-stat-card__value" href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-orders&status=in_progress' ) ); ?>"><?php echo esc_html( (string) $order_stats->in_progress ); ?></a>
							<span class="wpss-stat-card__label"><?php esc_html_e( 'In progress', 'wp-sell-services' ); ?></span>
						</div>
					</div>

					<div class="wpss-stat-card wpss-stat-card--icon">
						<span class="wpss-stat-card__icon wpss-stat-card__icon--success" aria-hidden="true"><i data-lucide="check-circle-2" class="wpss-icon"></i></span>
						<div class="wpss-stat-card__content">
							<a class="wpss-stat-card__value" href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-orders&status=completed' ) ); ?>"><?php echo esc_html( (string) $order_stats->completed ); ?></a>
							<span class="wpss-stat-card__label"><?php esc_html_e( 'Completed', 'wp-sell-services' ); ?></span>
						</div>
					</div>

					<div class="wpss-stat-card wpss-stat-card--icon">
						<span class="wpss-stat-card__icon wpss-stat-card__icon--info" aria-hidden="true"><i data-lucide="banknote" class="wpss-icon"></i></span>
						<div class="wpss-stat-card__content">
							<span class="wpss-stat-card__value"><?php echo esc_html( wpss_format_price( (float) ( $revenue ?? 0 ) ) ); ?></span>
							<span class="wpss-stat-card__label"><?php esc_html_e( 'Revenue, all time (paid, net of refunds)', 'wp-sell-services' ); ?></span>
							<span class="wpss-stat-card__meta">
								<?php
								/* translators: %s: platform commission earned on that revenue. */
								echo esc_html( sprintf( __( 'Your commission: %s', 'wp-sell-services' ), wpss_format_price( (float) ( $order_stats->commission ?? 0 ) ) ) );
								?>
							</span>
						</div>
					</div>
				</div>

				<div class="wpss-dashboard-columns">
					<!-- Content Stats -->
					<div class="wpss-dashboard-box">
						<h2><?php esc_html_e( 'Content overview', 'wp-sell-services' ); ?></h2>
						<ul class="wpss-content-stats">
							<li>
								<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=wpss_service' ) ); ?>">
									<span class="count"><?php echo esc_html( $services_count->publish ?? 0 ); ?></span>
									<?php esc_html_e( 'Published services', 'wp-sell-services' ); ?>
								</a>
							</li>
							<li>
								<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=wpss_service&post_status=draft' ) ); ?>">
									<span class="count"><?php echo esc_html( $services_count->draft ?? 0 ); ?></span>
									<?php esc_html_e( 'Draft services', 'wp-sell-services' ); ?>
								</a>
							</li>
							<li>
								<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=wpss_request' ) ); ?>">
									<span class="count"><?php echo esc_html( $requests_count->publish ?? 0 ); ?></span>
									<?php esc_html_e( 'Buyer requests', 'wp-sell-services' ); ?>
								</a>
							</li>
						</ul>
					</div>
				</div>

				<!-- Recent Orders -->
				<div class="wpss-dashboard-box wpss-recent-orders">
					<h2>
						<?php esc_html_e( 'Recent orders', 'wp-sell-services' ); ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-orders' ) ); ?>" class="wpss-recent-orders__all"><?php esc_html_e( 'View all orders', 'wp-sell-services' ); ?></a>
					</h2>
					<?php if ( ! empty( $recent_orders ) ) : ?>
						<?php $wpss_contracts = ( new \WPSellServices\Services\MilestoneService() )->get_contract_totals_for( $recent_orders ); ?>
						<table class="wp-list-table widefat fixed striped wpss-stacked-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Order', 'wp-sell-services' ); ?></th>
									<th><?php esc_html_e( 'Service', 'wp-sell-services' ); ?></th>
									<th><?php esc_html_e( 'Total', 'wp-sell-services' ); ?></th>
									<th><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></th>
									<th><?php esc_html_e( 'Date', 'wp-sell-services' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $recent_orders as $order ) : ?>
									<?php $wpss_subject = wpss_get_order_subject( $order, 'admin' ); ?>
									<tr>
										<td data-colname="<?php esc_attr_e( 'Order', 'wp-sell-services' ); ?>">
											<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-orders&action=view&order_id=' . $order->id ) ); ?>">
												#<?php echo esc_html( $order->order_number ); ?>
											</a>
										</td>
										<td data-colname="<?php esc_attr_e( 'Service', 'wp-sell-services' ); ?>"><?php echo esc_html( $wpss_subject['label'] ); ?></td>
										<td data-colname="<?php esc_attr_e( 'Total', 'wp-sell-services' ); ?>"><?php echo esc_html( wpss_format_price( $wpss_contracts[ (int) $order->id ]['total'] ?? (float) $order->total, $order->currency ) ); ?></td>
										<td data-colname="<?php esc_attr_e( 'Status', 'wp-sell-services' ); ?>">
											<span class="<?php echo esc_attr( wpss_status_class( $order->status ) ); ?>">
												<?php echo esc_html( wpss_get_order_status_label( (string) $order->status ) ); ?>
											</span>
										</td>
										<td data-colname="<?php esc_attr_e( 'Date', 'wp-sell-services' ); ?>"><?php echo esc_html( wpss_date_label( $order->created_at, '—' ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php else : ?>
						<p class="wpss-no-data"><?php esc_html_e( 'No orders yet', 'wp-sell-services' ); ?></p>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render orders page.
	 *
	 * @return void
	 */
	public function render_orders_page(): void {
		// Check if viewing a specific order.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;

		if ( 'view' === $action && $order_id ) {
			$this->render_order_detail( $order_id );
			return;
		}

		// Handle bulk actions.
		$this->process_order_bulk_actions( $action );

		$list_table = new OrdersListTable();
		$list_table->prepare_items();
		// A filter that matches nothing keeps the table (and its filters) so it
		// can be changed; only a store with no orders at all gets the empty state.
		// Every filter OrdersListTable::get_filter_sql() reads, so the export file is the list on screen.
		$filter_keys = array( 'group', 'status', 'm', 'suborder_type', 's', 'vendor_id', 'customer_id', 'payment_method', 'to_confirm' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		$is_filtered = (bool) array_filter( array_intersect_key( $_GET, array_flip( $filter_keys ) ) );
		$has_items   = ! empty( $list_table->items ) || $is_filtered;
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Orders', 'wp-sell-services' ); ?></h1>
			<?php if ( current_user_can( 'manage_options' ) ) : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-create-order' ) ); ?>" class="page-title-action">
					<?php esc_html_e( 'Create order', 'wp-sell-services' ); ?>
				</a>
				<?php
				// Export the CURRENT filter, so the file is what the owner is looking at.
				$export_args = array_intersect_key( wp_unslash( $_GET ), array_flip( $filter_keys ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only filters, sanitized in the handler.
				$export_url  = wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'wpss_export_orders' ), $export_args ), admin_url( 'admin-post.php' ) ), 'wpss_export_orders' );
				?>
				<a href="<?php echo esc_url( $export_url ); ?>" class="page-title-action"><?php esc_html_e( 'Export CSV', 'wp-sell-services' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">

			<form method="get" class="wpss-orders-bulk"
				data-wpss-confirm-mark_completed="<?php /* translators: %d: number of orders. */ echo esc_attr__( 'Mark %d selected orders as Completed? Each vendor is credited for their order.', 'wp-sell-services' ); ?>"
				data-wpss-confirm-mark_completed-one="<?php echo esc_attr__( 'Mark the selected order as Completed? The vendor is credited for it.', 'wp-sell-services' ); ?>"
				data-wpss-confirm-mark_cancelled="<?php /* translators: %d: number of orders. */ echo esc_attr__( 'Cancel %d selected orders? Buyers are refunded through the gateway and vendor earnings are taken back.', 'wp-sell-services' ); ?>"
				data-wpss-confirm-mark_cancelled-one="<?php echo esc_attr__( 'Cancel the selected order? The buyer is refunded through the gateway and vendor earnings are taken back.', 'wp-sell-services' ); ?>">
				<input type="hidden" name="page" value="wpss-orders">
				<div class="wpss-list-card">
					<div class="wpss-list-card__filters">
						<?php
						$list_table->views();
						$list_table->search_box( __( 'Search orders', 'wp-sell-services' ), 'order' );
						?>
					</div>
					<div class="wpss-list-card__body">
						<?php
						if ( $has_items ) {
							$list_table->display();
						} else {
							$list_table->no_items();
						}
						?>
					</div>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Stream the filtered Orders list as CSV.
	 *
	 * Same filter SQL as the list (OrdersListTable::get_filter_sql), keyset paged
	 * on id so a 50,000-order store streams in constant memory. Admin-only; it
	 * never changes an order.
	 *
	 * @return void
	 */
	public function export_orders_csv(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'wp-sell-services' ), 403 );
		}

		check_admin_referer( 'wpss_export_orders' );

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		[ $where, $params ] = ( new OrdersListTable() )->get_filter_sql();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=wpss-orders-' . gmdate( 'Ymd-His' ) . '.csv' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming CSV to the response body.
		$out = fopen( 'php://output', 'w' );

		wpss_fputcsv( $out, array( 'order_id', 'order_number', 'status', 'payment_status', 'payment_method', 'buyer_id', 'buyer_email', 'vendor_id', 'vendor_name', 'service_id', 'subtotal', 'total', 'tax', 'tax_refunded', 'tax_country', 'tax_state', 'invoice_number', 'platform_fee', 'vendor_earnings', 'refunded_amount', 'currency', 'platform', 'created_at', 'completed_at' ) );

		$batch_size = 500;
		$last_id    = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE {$where} AND id > %d ORDER BY id ASC LIMIT %d",
					array_merge( $params, array( $last_id, $batch_size ) )
				)
			);

			// One user lookup per batch, not per row.
			$user_ids = array_unique( array_merge( wp_list_pluck( $rows, 'customer_id' ), wp_list_pluck( $rows, 'vendor_id' ) ) );
			$users    = array();
			foreach ( $user_ids ? get_users(
				array(
					'include' => array_map( 'intval', $user_ids ),
					'fields'  => array( 'ID', 'user_email', 'display_name' ),
				)
			) : array() as $u ) {
				$users[ (int) $u->ID ] = $u;
			}

			wpss_get_credited_order_ids( array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) ); // One query per batch for the earnings reader.

			foreach ( $rows as $row ) {
				$last_id = (int) $row->id;
				// The row's own currency precision, so a three-decimal or zero-decimal store exports what was charged.
				$dec   = wpss_get_currency_decimals( (string) $row->currency );
				$tax   = wpss_get_order_tax( $row );
				$money = wpss_get_order_revenue( $row ); // The one earnings reader, as every screen reads it.
				wpss_fputcsv(
					$out,
					array(
						(int) $row->id,
						(string) $row->order_number,
						(string) $row->status,
						(string) $row->payment_status,
						(string) $row->payment_method,
						(int) $row->customer_id,
						(string) ( $users[ (int) $row->customer_id ]->user_email ?? '' ),
						(int) $row->vendor_id,
						(string) ( $users[ (int) $row->vendor_id ]->display_name ?? '' ),
						(int) $row->service_id,
						number_format( (float) $row->subtotal, $dec, '.', '' ),
						number_format( (float) $row->total, $dec, '.', '' ),
						number_format( (float) $tax['amount'], $dec, '.', '' ),
						number_format( (float) $tax['refunded'], $dec, '.', '' ),
						(string) $tax['country'],
						(string) $tax['state'],
						\WPSellServices\Services\InvoiceService::number( $row ),
						number_format( (float) $money->commission, $dec, '.', '' ),
						number_format( (float) $money->vendor_earnings, $dec, '.', '' ),
						number_format( wpss_get_order_refunded_amount( $row ), $dec, '.', '' ),
						(string) $row->currency,
						(string) $row->platform,
						(string) $row->created_at,
						(string) ( $row->completed_at ?? '' ),
					)
				);
			}
			$row_count = count( $rows );
		} while ( $row_count === $batch_size );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );
		exit;
	}

	/**
	 * Process order bulk actions.
	 *
	 * @param string $action The bulk action.
	 * @return void
	 */
	private function process_order_bulk_actions( string $action ): void {
		$bulk_actions = array( 'mark_completed', 'mark_cancelled' );

		if ( ! in_array( $action, $bulk_actions, true ) ) {
			return;
		}

		check_admin_referer( 'bulk-orders' );

		// Bulk status changes act on arbitrary order IDs (not ownership-scoped),
		// so require admin-level access in addition to the nonce.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$order_ids = isset( $_GET['order_ids'] ) ? array_map( 'absint', (array) $_GET['order_ids'] ) : array();

		if ( empty( $order_ids ) ) {
			return;
		}

		$status_map = array(
			'mark_completed' => 'completed',
			'mark_cancelled' => 'cancelled',
		);

		$new_status    = $status_map[ $action ];
		$updated       = 0;
		$failed        = 0;
		$order_service = new OrderService();

		foreach ( $order_ids as $id ) {
			$order = $order_service->get( (int) $id );

			// Re-running or reloading the URL must not count an order already in the target status as updated.
			if ( ! $order || $new_status === $order->status ) {
				continue;
			}

			// A bulk run acts on orders nobody looked at one by one, so it follows the natural workflow only. The admin override stays on the single order screen, where the admin sees the order first.
			// A disputed order ends through the dispute resolution, which sizes refunds and payouts; a bulk status flip would skip it.
			if ( 'disputed' !== $order->status && $order_service->can_transition_naturally( $order->status, $new_status ) && $order_service->update_status( (int) $id, $new_status ) ) {
				++$updated;
			} else {
				++$failed;
			}
		}

		$this->print_bulk_notice(
			sprintf(
				/* translators: %d: number of orders updated */
				_n( '%d order updated.', '%d orders updated.', $updated, 'wp-sell-services' ),
				$updated
			),
			sprintf(
				/* translators: %d: number of orders that could not be moved to the chosen status */
				_n( '%d order could not be moved to that status from its current one.', '%d orders could not be moved to that status from their current one.', $failed, 'wp-sell-services' ),
				$failed
			),
			$updated,
			$failed
		);
	}

	/**
	 * Print a bulk-action result right away.
	 *
	 * The list page callback runs after core has already printed admin_notices,
	 * so a hooked closure would never show.
	 *
	 * @param string $ok_text     Success message.
	 * @param string $failed_text Failure message.
	 * @param int    $ok          Success count.
	 * @param int    $failed      Failure count.
	 * @return void
	 */
	private function print_bulk_notice( string $ok_text, string $failed_text, int $ok, int $failed ): void {
		if ( $ok > 0 ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $ok_text ) );
		}
		if ( $failed > 0 ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $failed_text ) );
		}
	}

	/**
	 * Process dispute bulk actions.
	 *
	 * @param string $action The bulk action.
	 * @return void
	 */
	private function process_disputes_bulk_actions( string $action ): void {
		$bulk_actions = array( 'mark_pending_review', 'mark_escalated', 'mark_closed' );

		if ( ! in_array( $action, $bulk_actions, true ) ) {
			return;
		}

		check_admin_referer( 'bulk-disputes' );

		// Bulk status changes act on arbitrary dispute IDs (not ownership-scoped),
		// so require admin-level access in addition to the nonce.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'wp-sell-services' ), '', array( 'back_link' => true ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$dispute_ids = isset( $_GET['dispute_ids'] ) ? array_map( 'absint', (array) $_GET['dispute_ids'] ) : array();

		if ( empty( $dispute_ids ) ) {
			return;
		}

		$status_map = array(
			'mark_pending_review' => DisputeService::STATUS_PENDING,
			'mark_escalated'      => DisputeService::STATUS_ESCALATED,
			'mark_closed'         => DisputeService::STATUS_CLOSED,
		);

		$new_status      = $status_map[ $action ];
		$dispute_service = new DisputeService();
		$updated         = 0;
		$failed          = 0;

		foreach ( $dispute_ids as $dispute_id ) {
			// Closing restores the order and escalating notifies everyone, so both
			// go through the workflow; only the plain review state is a transition.
			$workflow = new \WPSellServices\Services\DisputeWorkflowManager();
			if ( DisputeService::STATUS_CLOSED === $new_status ) {
				$ok = ! empty( $workflow->cancel( $dispute_id, get_current_user_id() )['success'] );
			} elseif ( DisputeService::STATUS_ESCALATED === $new_status ) {
				$ok = ! empty( $workflow->escalate( $dispute_id, '', get_current_user_id() )['success'] );
			} else {
				$ok = $dispute_service->transition( $dispute_id, $new_status );
			}

			if ( $ok ) {
				++$updated;
			} else {
				++$failed;
			}
		}

		$this->print_bulk_notice(
			sprintf(
				/* translators: %d: number of disputes updated */
				_n( '%d dispute updated.', '%d disputes updated.', $updated, 'wp-sell-services' ),
				$updated
			),
			sprintf(
				/* translators: %d: number of disputes that could not be changed */
				_n( '%d dispute could not be changed from its current status.', '%d disputes could not be changed from their current status.', $failed, 'wp-sell-services' ),
				$failed
			),
			$updated,
			$failed
		);
	}

	/**
	 * Query args that carry a refusal reason to the order page, signed for this user.
	 *
	 * @param string $message Reason text.
	 * @return array<string, string>
	 */
	private function signed_error_args( string $message ): array {
		$message = mb_substr( sanitize_text_field( $message ), 0, 300 );

		return array(
			'wpss_error' => rawurlencode( $message ),
			'wpss_sig'   => $this->error_signature( $message ),
		);
	}

	/**
	 * Signature binding a refusal reason to the signed-in user.
	 *
	 * @param string $message Reason text.
	 * @return string
	 */
	private function error_signature( string $message ): string {
		return wp_hash( get_current_user_id() . '|' . $message, 'auth' );
	}

	/**
	 * Result notice after the order status form posts back with ?updated=.
	 *
	 * @since 1.9.0
	 *
	 * @return void
	 */
	private function render_order_update_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result = isset( $_GET['updated'] ) ? sanitize_key( wp_unslash( $_GET['updated'] ) ) : '';

		// A refused refund or assignment says why, in the words the gateway or service gave.
		// The text rides in the link, so it is signed: a hand-made link cannot put its own words in the notice.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$wpss_error = isset( $_GET['wpss_error'], $_GET['wpss_sig'] ) ? sanitize_text_field( wp_unslash( $_GET['wpss_error'] ) ) : '';
		$wpss_sig   = isset( $_GET['wpss_sig'] ) ? (string) wp_unslash( $_GET['wpss_sig'] ) : '';
		// phpcs:enable

		if ( '' !== $wpss_error && hash_equals( $this->error_signature( $wpss_error ), $wpss_sig ) ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $wpss_error ) );
			return;
		}

		$notices = array(
			'1'         => array( 'notice-success', __( 'Order status updated', 'wp-sell-services' ) ),
			'unchanged' => array( 'notice-info', __( 'The order already has that status. Nothing changed.', 'wp-sell-services' ) ),
			'error'     => array( 'notice-error', __( 'The status could not be changed. The order may not be allowed to move to that status from where it is.', 'wp-sell-services' ) ),
		);

		if ( ! isset( $notices[ $result ] ) ) {
			return;
		}

		printf( '<div class="notice %s is-dismissible"><p>%s</p></div>', esc_attr( $notices[ $result ][0] ), esc_html( $notices[ $result ][1] ) );
	}

	/**
	 * Render order detail view.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	private function render_order_detail( int $order_id ): void {
		global $wpdb;
		$conversations_table = $wpdb->prefix . 'wpss_conversations';

		// Hydrate the MODEL, never a raw row.
		//
		// This screen renders model methods (get_package_name(), get_requirements())
		// and treats timestamps as objects. A raw $wpdb->get_row() is a plain
		// stdClass, so `$order->get_package_name()` was a hard fatal that killed
		// the screen for EVERY order, on every rail - the card renders "There has
		// been a critical error" and everything below it is lost. $wpdb also
		// returns every column as a string, which breaks the typed helpers this
		// screen passes values into. ServiceOrder::find() does the coercion once,
		// in one place.
		$order = \WPSellServices\Models\ServiceOrder::find( $order_id );

		if ( ! $order ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>' . esc_html__( 'Order not found.', 'wp-sell-services' ) . '</p></div></div>';
			return;
		}

		// Vendor access check — vendors can only view their own orders.
		if ( ! current_user_can( 'manage_options' ) && (int) $order->vendor_id !== get_current_user_id() ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>' . esc_html__( 'You do not have permission to view this order.', 'wp-sell-services' ) . '</p></div></div>';
			return;
		}

		// What the order is FOR. Resolved through the shared helper rather than
		// get_post( $order->service_id ): request orders and sub-orders carry
		// service_id = 0 by design, and this screen used to render them all as
		// an italic "Deleted" (Basecamp 10208199238).
		$subject = wpss_get_order_subject( $order, 'admin' );
		$vendor  = get_userdata( $order->vendor_id );
		$buyer   = get_userdata( $order->customer_id );

		// Get messages via the messages table joined with conversations.
		$messages_table = $wpdb->prefix . 'wpss_messages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$messages = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.* FROM {$messages_table} m
				 INNER JOIN {$conversations_table} c ON m.conversation_id = c.id
				 WHERE c.order_id = %d
				 ORDER BY m.created_at ASC",
				$order_id
			)
		);

		// The same rows, from the same service, as the buyer's order view.
		$deliveries = ( new \WPSellServices\Services\DeliveryService() )->get_order_deliveries( $order_id );

		// Labels for every status; the dropdown offers only the settable ones,
		// plus the order's current status so the form never silently shows a
		// different one than the order has.
		$statuses         = ServiceOrder::get_statuses();
		$wpss_set_options = OrderService::get_settable_statuses();

		if ( ! isset( $wpss_set_options[ $order->status ] ) ) {
			$wpss_set_options = array( $order->status => $statuses[ $order->status ] ?? $order->status ) + $wpss_set_options;
		}
		?>
		<div class="wrap wpss-admin-order">
			<?php $this->render_order_update_notice(); ?>
			<h1 class="wp-heading-inline">
				<?php
				printf(
					/* translators: %s: order number */
					esc_html__( 'Order #%s', 'wp-sell-services' ),
					esc_html( $order->order_number )
				);
				?>
			</h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-orders' ) ); ?>" class="page-title-action">
				<?php esc_html_e( 'Back to orders', 'wp-sell-services' ); ?>
			</a>
			<hr class="wp-header-end">

			<?php
			// A bank chargeback still open on this order's payment (Basecamp 10553225092). Cleared when the
			// provider closes it; a lost one then shows as a refund like any other.
			$wpss_gateways = wpss()->get_payment_gateways();
			foreach ( current_user_can( 'manage_options' ) ? \WPSellServices\Services\ChargebackService::open_for_order( $order ) : array() as $wpss_cb ) :
				$wpss_cb_gateway = (string) ( $wpss_cb['gateway'] ?? '' );
				$wpss_cb_label   = isset( $wpss_gateways[ $wpss_cb_gateway ] ) ? $wpss_gateways[ $wpss_cb_gateway ]->get_name() : ucfirst( $wpss_cb_gateway );
				?>
				<div class="notice notice-error wpss-order-chargeback-notice" style="margin-top: 20px;">
					<p>
						<strong><?php esc_html_e( 'Chargeback open', 'wp-sell-services' ); ?></strong>
						&mdash;
						<?php
						printf(
							/* translators: 1: amount with currency, 2: payment provider, e.g. Stripe */
							esc_html__( '%1$s disputed at %2$s. Nothing has moved yet; answer it from your %2$s dashboard.', 'wp-sell-services' ),
							esc_html( wpss_format_price( (float) ( $wpss_cb['amount'] ?? 0 ), (string) ( $wpss_cb['currency'] ?? '' ) ) ),
							esc_html( $wpss_cb_label )
						);
						if ( ! empty( $wpss_cb['due_by'] ) ) {
							echo ' ';
							printf(
								/* translators: %s: date */
								esc_html__( 'Evidence due %s.', 'wp-sell-services' ),
								esc_html( wpss_date_label( (string) $wpss_cb['due_by'] ) )
							);
						}
						?>
					</p>
				</div>
			<?php endforeach; ?>

			<?php
			/*
			 * An order's dispute, surfaced ON the order.
			 *
			 * A dispute does not force the order's status: an order can be
			 * Completed and still carry an open dispute, which is exactly the
			 * case support most needs to see. This screen showed status,
			 * messages, deliveries and the refund controls with no mention of
			 * the dispute at all, so an admin could read the whole order,
			 * process a refund, and never learn a conflict was live on it
			 * (Basecamp 10208211608).
			 *
			 * Resolved disputes are shown too, quieter: "how did that end?" is
			 * asked from the order, and the answer drives whether a refund is
			 * appropriate. Same reasoning as the buyer-facing order view, which
			 * uses the same reader.
			 */
			$wpss_order_dispute = ( new \WPSellServices\Services\DisputeService() )->get_by_order( $order_id );

			if ( $wpss_order_dispute ) :
				$wpss_dispute_statuses = \WPSellServices\Models\Dispute::get_statuses();
				$wpss_dispute_reasons  = wpss_get_dispute_reasons();
				$wpss_dispute_live     = in_array(
					$wpss_order_dispute->status,
					array(
						\WPSellServices\Models\Dispute::STATUS_OPEN,
						\WPSellServices\Models\Dispute::STATUS_PENDING,
						\WPSellServices\Models\Dispute::STATUS_ESCALATED,
					),
					true
				);
				$wpss_dispute_url      = admin_url(
					'admin.php?page=wpss-disputes&action=view&dispute_id=' . (int) $wpss_order_dispute->id
				);
				?>
				<div class="notice <?php echo $wpss_dispute_live ? 'notice-error' : 'notice-info'; ?> wpss-order-dispute-notice" style="margin-top: 20px;">
					<p>
						<strong>
							<?php
							if ( $wpss_dispute_live ) {
								printf(
									/* translators: %s: dispute status label, e.g. Open or Escalated */
									esc_html__( 'Active dispute on this order (%s)', 'wp-sell-services' ),
									esc_html( $wpss_dispute_statuses[ $wpss_order_dispute->status ] ?? $wpss_order_dispute->status )
								);
							} else {
								printf(
									/* translators: %s: dispute status label, e.g. Resolved or Closed */
									esc_html__( 'Dispute history on this order (%s)', 'wp-sell-services' ),
									esc_html( $wpss_dispute_statuses[ $wpss_order_dispute->status ] ?? $wpss_order_dispute->status )
								);
							}
							?>
						</strong>
						&mdash;
						<?php echo esc_html( $wpss_dispute_reasons[ $wpss_order_dispute->reason ] ?? $wpss_order_dispute->reason ); ?>
						<?php if ( ! empty( $wpss_order_dispute->dispute_number ) ) : ?>
							(<?php echo esc_html( $wpss_order_dispute->dispute_number ); ?>)
						<?php endif; ?>
						<a href="<?php echo esc_url( $wpss_dispute_url ); ?>" class="button button-small" style="margin-inline-start: 8px;">
							<?php echo $wpss_dispute_live ? esc_html__( 'Open dispute', 'wp-sell-services' ) : esc_html__( 'View dispute', 'wp-sell-services' ); ?>
						</a>
					</p>
					<?php if ( $wpss_dispute_live && 'completed' === $order->status ) : ?>
						<p>
							<?php esc_html_e( 'This order is marked completed while the dispute is still unresolved. Resolve the dispute before treating the order as settled.', 'wp-sell-services' ); ?>
						</p>
					<?php endif; ?>
				</div>
				<?php
			endif;
			?>

			<?php
			/*
			 * The admin order screen renders the buyer's and seller's order
			 * blocks - payment, timeline, requirements, deliveries - from the
			 * same partials, read-only, with the admin controls around them
			 * (Basecamp 10337161480). The money sits right under the details so
			 * a phone reaches it before the messages.
			 */
			?>
			<div class="wpss-order-layout wpss-admin-order__layout">
				<div class="wpss-order-main wpss-admin-order__main">
					<!-- Order Info -->
					<div class="postbox">
						<h2 class="hndle"><?php esc_html_e( 'Order details', 'wp-sell-services' ); ?></h2>
						<div class="inside">
							<div class="wpss-order-details-grid">
								<div class="wpss-order-detail-item">
									<span class="wpss-order-detail-item__label"><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></span>
									<span class="wpss-order-detail-item__value">
										<span class="<?php echo esc_attr( wpss_status_class( $order->status ) ); ?>">
											<?php echo esc_html( $statuses[ $order->status ] ?? ucwords( str_replace( '_', ' ', $order->status ) ) ); ?>
										</span>
									</span>
								</div>
								<div class="wpss-order-detail-item">
									<span class="wpss-order-detail-item__label"><?php echo 'project' === $subject['kind'] || \WPSellServices\Models\ServiceOrder::SUB_ORDER_TYPE_MILESTONE === $order->platform ? esc_html__( 'Project', 'wp-sell-services' ) : esc_html__( 'Service', 'wp-sell-services' ); ?></span>
									<span class="wpss-order-detail-item__value">
										<?php if ( '' !== $subject['url'] ) : ?>
											<a href="<?php echo esc_url( $subject['url'] ); ?>"><?php echo esc_html( $subject['label'] ); ?></a>
										<?php else : ?>
											<?php echo esc_html( $subject['label'] ); ?>
										<?php endif; ?>
									</span>
								</div>
								<?php $wpss_package_name = $order->get_package_name(); ?>
								<?php if ( '' !== $wpss_package_name && 'service' === $subject['kind'] ) : ?>
									<div class="wpss-order-detail-item">
										<span class="wpss-order-detail-item__label"><?php esc_html_e( 'Package', 'wp-sell-services' ); ?></span>
										<span class="wpss-order-detail-item__value"><?php echo esc_html( $wpss_package_name ); ?></span>
									</div>
								<?php endif; ?>
								<div class="wpss-order-detail-item">
									<span class="wpss-order-detail-item__label"><?php esc_html_e( 'Created', 'wp-sell-services' ); ?></span>
									<span class="wpss-order-detail-item__value"><?php echo esc_html( $order->created_at ? wpss_datetime_label( $order->created_at->getTimestamp() ) : '—' ); ?></span>
								</div>
								<?php $wpss_due_date = wpss_get_order_due_date( $order ); ?>
								<?php if ( $wpss_due_date ) : ?>
									<div class="wpss-order-detail-item">
										<span class="wpss-order-detail-item__label"><?php esc_html_e( 'Due date', 'wp-sell-services' ); ?></span>
										<span class="wpss-order-detail-item__value"><?php echo esc_html( wpss_deadline_label( $wpss_due_date->getTimestamp() ) ); ?></span>
									</div>
								<?php endif; ?>
								<?php wpss_get_template_part( 'order/payment', '', array( 'wpss_order' => $order ) ); ?>
								<?php wpss_get_template_part( 'order/cancellation', '', array( 'wpss_order' => $order ) ); ?>
								<?php
								// `platform_order_id` holds a WooCommerce order id only when
								// the platform really is woocommerce: on a sub-order the same
								// column holds the PARENT WPSS order id.
								if ( ! empty( $order->platform_order_id ) && 'woocommerce' === ( $order->platform ?? '' ) ) :
									?>
									<div class="wpss-order-detail-item">
										<span class="wpss-order-detail-item__label"><?php esc_html_e( 'WooCommerce order', 'wp-sell-services' ); ?></span>
										<span class="wpss-order-detail-item__value">
											<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $order->platform_order_id ) ); ?>">#<?php echo esc_html( (string) $order->platform_order_id ); ?></a>
										</span>
									</div>
								<?php endif; ?>
							</div>
						</div>
					</div>

					<!-- Financial Summary -->
					<div class="postbox wpss-admin-order__money">
						<h2 class="hndle"><?php esc_html_e( 'Financial summary', 'wp-sell-services' ); ?></h2>
						<div class="inside">
							<?php
							// A milestone contract keeps its money on the phases and the parent
							// carries 0, so its figures come from the phases (the buyer sees the same).
							$wpss_contract = ( new \WPSellServices\Services\MilestoneService() )->get_contract_totals( $order_id );

							if ( ! $wpss_contract['count'] ) {
								// The same line items the buyer sees: package, add-ons, tax, total, and the tips and extensions paid on top.
								wpss_get_template_part(
									'order/line-items',
									'',
									array(
										'wpss_order' => $order,
										'wpss_extras_admin_link' => true,
									)
								);
							} else {
								// A contract keeps its money on the phases; its tips are still listed.
								echo '<table class="wpss-line-items"><tfoot>';
								wpss_get_template_part(
									'order/line-items-extras',
									'',
									array(
										'wpss_extras' => ( new \WPSellServices\Database\Repositories\OrderRepository() )->get_paid_extras( $order_id ),
										'wpss_extras_admin_link' => true,
									)
								);
								echo '</tfoot></table>';
							}

							if ( \WPSellServices\Services\InvoiceService::has_invoice( $order ) && ( current_user_can( 'manage_options' ) || current_user_can( 'wpss_manage_orders' ) ) ) {
								$this->render_invoice_billing_form( $order );
							}
							?>
							<?php if ( wpss_is_manual_payment_method( (string) ( $order->payment_method ?? '' ) ) && in_array( $order->platform ?? '', array( ServiceOrder::SUB_ORDER_TYPE_TIP, ServiceOrder::SUB_ORDER_TYPE_MILESTONE, ServiceOrder::SUB_ORDER_TYPE_EXTENSION ), true ) && 'paid' !== ( $order->payment_status ?? '' ) && empty( $order->paid_at ) ) : ?>
								<p class="description"><?php esc_html_e( 'Payment not received. Nothing is credited to the vendor until it is confirmed with Mark as Paid, whatever status this order is given.', 'wp-sell-services' ); ?></p>
							<?php endif; ?>
							<table class="wpss-admin-order__figures">
								<?php if ( $wpss_contract['count'] ) : ?>
									<tr>
										<td><?php esc_html_e( 'Contract total', 'wp-sell-services' ); ?></td>
										<td><?php echo esc_html( wpss_format_price( $wpss_contract['total'], $order->currency ) ); ?></td>
									</tr>
									<tr>
										<td>
											<?php
											/* translators: 1: phases paid, 2: phases in the contract */
											echo esc_html( sprintf( _n( 'Paid so far (%1$d of %2$d phase)', 'Paid so far (%1$d of %2$d phases)', $wpss_contract['count'], 'wp-sell-services' ), $wpss_contract['paid_count'], $wpss_contract['count'] ) );
											?>
										</td>
										<td><?php echo esc_html( wpss_format_price( $wpss_contract['paid'], $order->currency ) ); ?></td>
									</tr>
									<tr>
										<td><?php esc_html_e( 'Commission on paid phases', 'wp-sell-services' ); ?></td>
										<td><?php echo esc_html( wpss_format_price( $wpss_contract['commission'], $order->currency ) ); ?></td>
									</tr>
									<tr>
										<td><?php esc_html_e( 'Vendor earning on paid phases', 'wp-sell-services' ); ?></td>
										<td><?php echo esc_html( wpss_format_price( $wpss_contract['earnings'], $order->currency ) ); ?></td>
									</tr>
								<?php endif; ?>
								<?php
								// The one earnings reader, as the vendor's order page, list and Earnings stat read it.
								$wpss_money  = wpss_get_order_revenue( $order );
								$wpss_refund = wpss_get_order_refund_notice( $order );
								?>
								<?php if ( '' !== $wpss_refund['label'] ) : ?>
									<tr>
										<td><?php echo esc_html( $wpss_refund['label'] ); ?></td>
										<td><?php echo esc_html( $wpss_refund['amount'] ); ?></td>
									</tr>
								<?php endif; ?>
								<?php if ( $wpss_money->vendor_earnings > 0 ) : ?>
									<tr>
										<td><?php esc_html_e( 'Vendor earning', 'wp-sell-services' ); ?></td>
										<td><?php echo esc_html( wpss_format_price( (float) $wpss_money->vendor_earnings, $order->currency ) ); ?></td>
									</tr>
								<?php endif; ?>
								<?php if ( $wpss_money->commission > 0 ) : ?>
									<tr>
										<td><?php esc_html_e( 'Commission', 'wp-sell-services' ); ?></td>
										<td><?php echo esc_html( wpss_format_price( (float) $wpss_money->commission, $order->currency ) ); ?></td>
									</tr>
								<?php endif; ?>
							</table>
						</div>
					</div>

					<?php // Already cards in the order view's own style; a postbox around them boxed them twice. ?>
					<div class="wpss-admin-order__blocks">
						<?php
							wpss_get_template_part( 'order/timeline', '', array( 'wpss_order' => $order ) );
							wpss_get_template_part(
								'order/requirements',
								'',
								array(
									'wpss_order'  => $order,
									'wpss_viewer' => 'admin',
								)
							);
							wpss_get_template_part(
								'order/deliveries',
								'',
								array(
									'wpss_order'      => $order,
									'wpss_deliveries' => $deliveries,
									'wpss_viewer'     => 'admin',
								)
							);
						?>
					</div>

					<?php
					// What was done to the order and by whom - the record the REST
					// timeline already builds - instead of a trip to the Audit Log.
					$wpss_activity = ( new \WPSellServices\Services\OrderTimelineService() )->get_timeline( $order_id );
					?>
					<div class="postbox">
						<h2 class="hndle"><?php esc_html_e( 'Activity', 'wp-sell-services' ); ?></h2>
						<div class="inside">
							<?php if ( $wpss_activity ) : ?>
								<ol class="wpss-admin-order__activity">
									<?php foreach ( $wpss_activity as $wpss_event ) : ?>
										<li>
											<time datetime="<?php echo esc_attr( (string) $wpss_event['created_at'] ); ?>"><?php echo esc_html( $wpss_event['created_at'] ? wpss_datetime_label( (string) $wpss_event['created_at'], '—' ) : '—' ); ?></time>
											<span><?php echo esc_html( $wpss_event['actor']['name'] ?? __( 'System', 'wp-sell-services' ) ); ?></span>
											<span><?php echo esc_html( (string) $wpss_event['message'] ); ?></span>
										</li>
									<?php endforeach; ?>
								</ol>
							<?php else : ?>
								<p><?php esc_html_e( 'Nothing recorded on this order yet.', 'wp-sell-services' ); ?></p>
							<?php endif; ?>
						</div>
					</div>

					<!-- Messages -->
					<div class="postbox">
						<h2 class="hndle"><?php esc_html_e( 'Messages', 'wp-sell-services' ); ?></h2>
						<div class="inside">
							<?php if ( ! empty( $messages ) ) : ?>
								<div class="wpss-order-messages" style="max-height: 400px; overflow-y: auto;">
									<?php foreach ( $messages as $message ) : ?>
										<div class="wpss-message" style="padding: 10px; margin-bottom: 10px; background: #f9f9f9; border-left: 3px solid #0073aa;">
											<div style="margin-bottom: 5px;">
												<?php // No sender means the plugin wrote it (a status change, a note) - not an "Unknown" person. ?>
												<strong><?php echo esc_html( empty( $message->sender_id ) ? __( 'System', 'wp-sell-services' ) : wpss_get_member_display_name( (int) $message->sender_id ) ); ?></strong>
												<span style="color: #666; margin-left: 10px;">
													<?php echo esc_html( wpss_datetime_label( $message->created_at ) ); ?>
												</span>
											</div>
											<div><?php echo wp_kses_post( wpautop( $message->content ?? '' ) ); ?></div>
											<?php
											$msg_attachments = $message->attachments ? json_decode( $message->attachments, true ) : array();
											if ( ! empty( $msg_attachments ) && is_array( $msg_attachments ) ) :
												?>
												<div style="margin-top: 10px; color: #666;">
													<i data-lucide="paperclip" class="wpss-icon" aria-hidden="true"></i>
													<?php esc_html_e( 'Has attachments', 'wp-sell-services' ); ?>
												</div>
											<?php endif; ?>
										</div>
									<?php endforeach; ?>
								</div>
							<?php else : ?>
								<p><?php esc_html_e( 'No messages yet', 'wp-sell-services' ); ?></p>
							<?php endif; ?>
						</div>
					</div>
				</div>

				<div class="wpss-order-sidebar wpss-admin-order__side">
					<!-- Parties -->
					<div class="postbox">
						<h2 class="hndle" style="padding: 10px 12px 0;"><?php esc_html_e( 'Parties', 'wp-sell-services' ); ?></h2>
						<div class="inside">
							<p>
								<strong><?php esc_html_e( 'Buyer:', 'wp-sell-services' ); ?></strong><br>
								<?php if ( $buyer ) : ?>
									<a href="<?php echo esc_url( get_edit_user_link( $buyer->ID ) ); ?>">
										<?php echo esc_html( wpss_get_member_display_name( (int) $buyer->ID ) ); ?>
									</a>
									<br><small><?php echo esc_html( $buyer->user_email ); ?></small>
								<?php else : ?>
									<em><?php esc_html_e( 'Unknown', 'wp-sell-services' ); ?></em>
								<?php endif; ?>
							</p>
							<p>
								<strong><?php esc_html_e( 'Vendor:', 'wp-sell-services' ); ?></strong><br>
								<?php if ( $vendor ) : ?>
									<a href="<?php echo esc_url( get_edit_user_link( $vendor->ID ) ); ?>">
										<?php echo esc_html( wpss_get_member_display_name( (int) $vendor->ID ) ); ?>
									</a>
									<br><small><?php echo esc_html( $vendor->user_email ); ?></small>
								<?php else : ?>
									<em><?php esc_html_e( 'Unknown', 'wp-sell-services' ); ?></em>
								<?php endif; ?>
							</p>
						</div>
					</div>

					<!-- Update Status -->
					<?php if ( ! in_array( $order->status, array( 'completed', 'cancelled' ), true ) ) : ?>
						<div class="postbox">
							<h2 class="hndle" style="padding: 10px 12px 0;"><?php esc_html_e( 'Update order', 'wp-sell-services' ); ?></h2>
							<div class="inside">
								<form method="post" class="wpss-order-status-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
									data-wpss-confirm-completed="<?php echo esc_attr__( 'Mark this order as completed? The vendor is credited for it.', 'wp-sell-services' ); ?>"
									<?php
									// What cancelling gives back: nothing on an unpaid order, else the total less what was already refunded.
									$wpss_cancel_currency = (string) ( $order->currency ?: wpss_get_currency() );
									$wpss_cancel_left     = 'paid' !== ( $order->payment_status ?? '' ) ? 0.0 : wpss_amount_from_minor_units( max( 0, wpss_amount_to_minor_units( (float) $order->total, $wpss_cancel_currency ) - wpss_amount_to_minor_units( wpss_get_order_refunded_amount( $order ), $wpss_cancel_currency ) ), $wpss_cancel_currency );
									?>
									data-wpss-confirm-cancelled="<?php echo esc_attr( 'paid' !== ( $order->payment_status ?? '' ) ? __( 'Cancel this order? It was not paid, so there is nothing to refund.', 'wp-sell-services' ) : ( $wpss_cancel_left > 0 ? sprintf( /* translators: %s: amount refunded to the buyer */ __( 'Cancel this order? %s goes back to the buyer through the gateway (or is listed for a manual refund) and vendor earnings are taken back.', 'wp-sell-services' ), wpss_format_price( $wpss_cancel_left, $wpss_cancel_currency ) ) : __( 'Cancel this order? Nothing is left to refund to the buyer, and vendor earnings are taken back.', 'wp-sell-services' ) ) ); ?>">
									<?php wp_nonce_field( 'wpss_update_order', 'wpss_order_nonce' ); ?>
									<input type="hidden" name="action" value="wpss_update_order">
									<input type="hidden" name="order_id" value="<?php echo esc_attr( $order_id ); ?>">

									<p>
										<label for="order_status"><strong><?php esc_html_e( 'Status:', 'wp-sell-services' ); ?></strong></label><br>
										<select name="order_status" id="order_status" style="width: 100%;">
											<?php foreach ( $wpss_set_options as $value => $label ) : ?>
												<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $order->status, $value ); ?>>
													<?php echo esc_html( $label ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</p>
									<?php // What a change sets off, said before it is saved (OrderWorkflowManager::handle_order_completed / handle_order_cancelled). ?>
									<ul class="wpss-admin-order__effects">
										<li><strong><?php esc_html_e( 'Completed', 'wp-sell-services' ); ?></strong> &ndash; <?php esc_html_e( 'credits the vendor\'s earnings to their wallet.', 'wp-sell-services' ); ?></li>
										<li><strong><?php esc_html_e( 'Cancelled', 'wp-sell-services' ); ?></strong> &ndash; <?php esc_html_e( 'refunds the buyer through the payment gateway (or lists it for a manual refund) and takes back any vendor earnings.', 'wp-sell-services' ); ?></li>
										<li><?php esc_html_e( 'Any other status moves no money.', 'wp-sell-services' ); ?></li>
									</ul>

									<?php submit_button( __( 'Update status', 'wp-sell-services' ), 'primary', 'submit', false, array( 'id' => 'wpss-order-update-status' ) ); ?>
								</form>
							</div>
						</div>
					<?php endif; ?>

					<?php
					// A refund is made where the money was collected. A shop platform refunds its own orders.
					$wpss_money_rail = wpss_order_money_rail( $order );

					if ( '' !== $wpss_money_rail && current_user_can( 'manage_options' ) && wpss_order_is_refundable( $order ) ) :
						?>
						<div class="postbox">
							<h2 class="hndle" style="padding: 10px 12px 0;"><?php esc_html_e( 'Refund', 'wp-sell-services' ); ?></h2>
							<div class="inside">
								<p>
									<?php
									printf(
										/* translators: %s: platform name, for example WooCommerce. */
										esc_html__( 'This order was paid through %s. Refund it there; the refund is recorded here when it is made.', 'wp-sell-services' ),
										esc_html( $wpss_money_rail )
									);
									?>
								</p>
							</div>
						</div>
					<?php endif; ?>

					<?php
					// A refund the payment platform reported without naming the service.
					$wpss_unassigned = current_user_can( 'manage_options' ) ? PendingRefundService::get( $order_id ) : null;

					if ( null !== $wpss_unassigned ) :
						?>
						<div class="postbox wpss-refund-unassigned">
							<h2 class="hndle" style="padding: 10px 12px 0;"><?php esc_html_e( 'Refund waiting for a service', 'wp-sell-services' ); ?></h2>
							<div class="inside">
								<p>
									<?php
									printf(
										/* translators: 1: amount, 2: transaction id */
										esc_html__( '%1$s was refunded at the payment platform (%2$s) without saying which service it was for. If it was this one, assign it here. The vendor\'s earnings are reversed only for the gig you assign it to.', 'wp-sell-services' ),
										'<strong>' . esc_html( wpss_format_price( (float) $wpss_unassigned['remaining'], (string) $wpss_unassigned['currency'] ) ) . '</strong>',
										esc_html( (string) $wpss_unassigned['transaction_id'] )
									);
									?>
								</p>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="wpss_assign_pending_refund">
									<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order_id ); ?>">
									<?php wp_nonce_field( 'wpss_assign_pending_refund_' . $order_id, 'wpss_assign_refund_nonce' ); ?>
									<p>
										<label for="wpss-assign-refund-<?php echo esc_attr( (string) $order_id ); ?>"><strong><?php esc_html_e( 'Amount for this service', 'wp-sell-services' ); ?></strong></label><br>
										<input type="number" id="wpss-assign-refund-<?php echo esc_attr( (string) $order_id ); ?>" name="amount" min="0" step="0.01" max="<?php echo esc_attr( (string) (float) $wpss_unassigned['remaining'] ); ?>" value="<?php echo esc_attr( (string) (float) $wpss_unassigned['remaining'] ); ?>" style="width: 140px;">
									</p>
									<?php submit_button( __( 'Assign to this service', 'wp-sell-services' ), 'primary', 'submit', false, array( 'id' => 'wpss-order-assign-service' ) ); ?>
								</form>
							</div>
						</div>
					<?php endif; ?>

					<!-- Admin Actions -->
					<?php if ( '' === $wpss_money_rail && current_user_can( 'manage_options' ) && wpss_order_is_refundable( $order ) ) : ?>
						<?php
						$wpss_already_refunded = wpss_get_order_refunded_amount( $order );
						// Worked out in minor units (the money rule: compare and subtract stored amounts as integers).
						$wpss_refundable_left = wpss_amount_from_minor_units( max( 0, wpss_amount_to_minor_units( (float) $order->total, (string) $order->currency ) - wpss_amount_to_minor_units( $wpss_already_refunded, (string) $order->currency ) ), (string) $order->currency );
						?>
						<div class="postbox">
							<h2 class="hndle" style="padding: 10px 12px 0;"><?php esc_html_e( 'Admin actions', 'wp-sell-services' ); ?></h2>
							<div class="inside">
								<p>
									<label for="wpss-refund-amount-<?php echo esc_attr( $order_id ); ?>">
										<strong><?php esc_html_e( 'Refund amount', 'wp-sell-services' ); ?></strong>
									</label><br>
									<input type="number" id="wpss-refund-amount-<?php echo esc_attr( $order_id ); ?>"
										class="wpss-refund-amount" min="0" step="0.01"
										max="<?php echo esc_attr( (string) $wpss_refundable_left ); ?>"
										placeholder="<?php echo esc_attr( sprintf( /* translators: %s: amount still refundable */ __( 'Full: %s', 'wp-sell-services' ), wpss_format_price( $wpss_refundable_left, (string) $order->currency ) ) ); ?>"
										style="width: 140px;">
								</p>
								<button type="button" class="button button-link-delete wpss-process-refund"
									data-order="<?php echo esc_attr( (string) $order_id ); ?>"
									data-order-total="<?php echo esc_attr( (string) $wpss_refundable_left ); ?>"
									data-order-total-label="<?php echo esc_attr( wpss_format_price( $wpss_refundable_left, (string) $order->currency ) ); ?>">
									<?php esc_html_e( 'Process refund', 'wp-sell-services' ); ?>
								</button>
								<p class="description">
									<?php esc_html_e( 'Leave the amount blank for a full refund. With a smaller amount the rest stays paid. An unfinished order goes on, and the vendor earns their share of the rest when it completes. On a completed order the vendor\'s share of the refund is taken back. The gateway payment is refunded where supported.', 'wp-sell-services' ); ?>
								</p>
							</div>
						</div>
					<?php endif; ?>

					<?php
					// A refund this gateway could not send (offline / demo): the
					// admin pays the buyer by hand and confirms here.
					$wpss_refund_pending = current_user_can( 'manage_options' )
						? (float) wpss_get_order_provider()->get_item_meta( $order_id, OrderWorkflowManager::REFUND_PENDING_META )
						: 0.0;

					if ( $wpss_refund_pending > 0 ) :
						?>
						<div class="postbox wpss-refund-pending">
							<h2 class="hndle" style="padding: 10px 12px 0;"><?php esc_html_e( 'Manual refund pending', 'wp-sell-services' ); ?></h2>
							<div class="inside">
								<p>
									<?php
									printf(
										/* translators: 1: amount, 2: payment method */
										esc_html__( 'Send %1$s to the buyer manually. This order was paid via %2$s, which cannot refund automatically. The buyer has not been refunded yet.', 'wp-sell-services' ),
										'<strong>' . esc_html( wpss_format_price( $wpss_refund_pending, (string) $order->currency ) ) . '</strong>',
										esc_html( wpss_get_payment_method_label( (string) $order->payment_method, $order ) ?: __( 'a payment method', 'wp-sell-services' ) )
									);
									?>
								</p>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-wpss-order-confirm="<?php echo esc_attr__( 'Mark this refund as sent? This clears the pending refund and cannot be undone. Only do this after the money has gone back to the buyer.', 'wp-sell-services' ); ?>">
									<input type="hidden" name="action" value="wpss_mark_refund_sent">
									<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order_id ); ?>">
									<?php wp_nonce_field( 'wpss_mark_refund_sent_' . $order_id, 'wpss_refund_sent_nonce' ); ?>
									<?php submit_button( __( 'Mark refund sent', 'wp-sell-services' ), 'secondary', 'submit', false, array( 'id' => 'wpss-order-mark-refund-sent' ) ); ?>
								</form>
							</div>
						</div>
					<?php endif; ?>

					<?php
					// A refund the gateway refused. No refund was recorded, so the
					// admin fixes the cause at the gateway and retries here. An
					// accepted cancellation still stands (origin "cancel"); any other
					// refund left the order as it was.
					$wpss_refund_failed = current_user_can( 'manage_options' ) ? OrderWorkflowManager::get_failed_refund( $order_id ) : null;

					if ( null !== $wpss_refund_failed ) :
						?>
						<div class="postbox wpss-refund-failed">
							<h2 class="hndle" style="padding: 10px 12px 0;"><?php esc_html_e( 'Refund failed', 'wp-sell-services' ); ?></h2>
							<div class="inside">
								<p>
									<?php
									printf(
										'cancel' === (string) $wpss_refund_failed['origin']
											/* translators: 1: amount, 2: payment method, 3: number of attempts */
											? esc_html( _n( '%1$s could not be refunded via %2$s (%3$d attempt). The order was cancelled but the buyer has not been refunded.', '%1$s could not be refunded via %2$s (%3$d attempts). The order was cancelled but the buyer has not been refunded.', (int) $wpss_refund_failed['attempts'], 'wp-sell-services' ) )
											/* translators: 1: amount, 2: payment method, 3: number of attempts */
											: esc_html( _n( '%1$s could not be refunded via %2$s (%3$d attempt). The buyer has not been refunded and the order was not changed.', '%1$s could not be refunded via %2$s (%3$d attempts). The buyer has not been refunded and the order was not changed.', (int) $wpss_refund_failed['attempts'], 'wp-sell-services' ) ),
										'<strong>' . esc_html( wpss_format_price( (float) $wpss_refund_failed['amount'], (string) $order->currency ) ) . '</strong>',
										esc_html( wpss_get_payment_method_label( (string) $order->payment_method, $order ) ?: __( 'a payment method', 'wp-sell-services' ) ),
										(int) $wpss_refund_failed['attempts']
									);
									?>
								</p>
								<?php if ( '' !== (string) $wpss_refund_failed['error'] ) : ?>
									<p><code><?php echo esc_html( (string) $wpss_refund_failed['error'] ); ?></code></p>
								<?php endif; ?>
								<p class="description"><?php esc_html_e( 'Fix the cause at the payment gateway, then retry. Check the gateway dashboard first if a refund may already have gone through.', 'wp-sell-services' ); ?></p>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="wpss_retry_refund">
									<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order_id ); ?>">
									<?php wp_nonce_field( 'wpss_retry_refund_' . $order_id, 'wpss_retry_refund_nonce' ); ?>
									<?php submit_button( __( 'Retry refund', 'wp-sell-services' ), 'primary', 'submit', false, array( 'id' => 'wpss-order-retry-refund' ) ); ?>
								</form>
							</div>
						</div>
					<?php endif; ?>

					<?php
					// Gateway-specific admin actions.
					//
					// `wpss_admin_order_actions` used to fire ONLY from
					// OrderMetabox::render_actions_metabox(), and that metabox is
					// registered against post type `wpss_orders` - which is not a
					// registered post type, so the screen does not exist and the
					// hook never ran. OfflineGateway is its only listener, and it
					// renders the "Mark as Paid" control for offline orders
					// awaiting payment. The net effect was that an offline order
					// could NOT be marked paid from the admin at all: the button
					// existed, on a screen no one could reach.
					//
					// Firing it here puts it on the screen admins actually use.
					// Buffered so the postbox wrapper only appears when a gateway
					// has something to contribute - an order with no listener
					// output must not render an empty box.
					ob_start();

					/**
					 * Fires in the admin order actions area for gateway-specific actions.
					 *
					 * @since 1.0.0
					 *
					 * @param \WPSellServices\Models\ServiceOrder $order  The order.
					 * @param string                             $status Current order status.
					 */
					do_action( 'wpss_admin_order_actions', $order, $order->status );

					$wpss_gateway_actions = trim( (string) ob_get_clean() );

					if ( '' !== $wpss_gateway_actions ) :
						?>
						<div class="postbox">
							<h2 class="hndle" style="padding: 10px 12px 0;"><?php esc_html_e( 'Payment actions', 'wp-sell-services' ); ?></h2>
							<div class="inside">
								<?php echo $wpss_gateway_actions; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Listener output; each gateway escapes its own markup. ?>
							</div>
						</div>
						<?php
					endif;
					?>

					<?php
					$wpss_admin_notes = $order->get_admin_notes();
					if ( $wpss_admin_notes ) :
						?>
						<div class="postbox">
							<h2 class="hndle" style="padding: 10px 12px 0;"><?php esc_html_e( 'Admin notes', 'wp-sell-services' ); ?></h2>
							<div class="inside">
								<?php foreach ( $wpss_admin_notes as $wpss_admin_note ) : ?>
									<p><?php echo nl2br( esc_html( (string) ( $wpss_admin_note['content'] ?? '' ) ) ); ?></p>
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'Only administrators see this.', 'wp-sell-services' ); ?></p>
							</div>
						</div>
						<?php
					endif;

					// Billing address as recorded when the order was paid — the
					// SAME partial the buyer's order view renders, so the admin
					// and the customer never see different invoice detail.
					// Silent on pre-1.5.0 orders, which carry no snapshot.
					?>
					<?php
					// Rendered only when there is a billing snapshot - an order paid
					// before 1.5.0, or with no billing captured, left an empty card.
					ob_start();
					wpss_get_template_part( 'partials/billing', 'summary', array( 'wpss_order' => $order ) );
					$wpss_billing = trim( (string) ob_get_clean() );

					if ( '' !== $wpss_billing ) :
						?>
						<div class="postbox wpss-billing-postbox">
							<div class="inside">
								<?php echo $wpss_billing; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the partial escapes its own output. ?>
							</div>
						</div>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render disputes page.
	 *
	 * @return void
	 */
	public function render_disputes_page(): void {
		// Check if viewing a specific dispute.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$dispute_id = isset( $_GET['dispute_id'] ) ? absint( $_GET['dispute_id'] ) : 0;

		if ( 'view' === $action && $dispute_id ) {
			$this->render_dispute_detail( $dispute_id );
			return;
		}

		// Handle bulk actions.
		$this->process_disputes_bulk_actions( $action );

		$list_table = new DisputesListTable();
		$list_table->prepare_items();
		// A filter with no matches keeps the table and its filters (as on Orders).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		$has_items = ! empty( $list_table->items ) || (bool) array_filter( array_intersect_key( $_GET, array_flip( array( 'status', 'reason', 's' ) ) ) );
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Disputes', 'wp-sell-services' ); ?></h1>
			<hr class="wp-header-end">

			<form method="get">
				<input type="hidden" name="page" value="wpss-disputes">
				<div class="wpss-list-card">
					<div class="wpss-list-card__filters">
						<?php
						$list_table->views();
						$list_table->search_box( __( 'Search disputes', 'wp-sell-services' ), 'dispute' );
						?>
					</div>
					<div class="wpss-list-card__body">
						<?php
						if ( $has_items ) {
							$list_table->display();
						} else {
							$list_table->no_items();
						}
						?>
					</div>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Register Orders screen help tabs.
	 *
	 * @return void
	 */
	public function add_orders_help_tabs(): void {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$screen->add_help_tab(
			array(
				'id'      => 'wpss-overview',
				'title'   => __( 'Overview', 'wp-sell-services' ),
				'content' => '<p>' . esc_html__( 'Orders represent every service purchase on your marketplace. Each order carries an 11-step lifecycle: pending payment, pending requirements, in progress, delivered, revision requested, completed, cancelled, disputed, and more. Use the filters above the table to focus on a single status, and click any order to open its detail view with messages, requirements, and delivery history.', 'wp-sell-services' ) . '</p>',
			)
		);

		$screen->add_help_tab(
			array(
				'id'      => 'wpss-actions',
				'title'   => __( 'Available actions', 'wp-sell-services' ),
				'content' => '<p>' . esc_html__( 'Bulk-select orders to mark them completed or cancelled. Click an order to manually update its status, issue a refund note, or open a dispute on the buyer or vendor behalf. Administrators can also create an order manually from Sell Services > Create Order when a buyer pays offline.', 'wp-sell-services' ) . '</p>',
			)
		);

		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'For more information:', 'wp-sell-services' ) . '</strong></p>' .
			'<p><a href="https://wbcomdesigns.com/docs/wp-sell-services/" target="_blank" rel="noopener">' . esc_html__( 'Plugin docs', 'wp-sell-services' ) . '</a></p>' .
			'<p><a href="https://wbcomdesigns.com/docs/wp-sell-services/order-workflow-wpss" target="_blank" rel="noopener">' . esc_html__( 'Order workflow guide', 'wp-sell-services' ) . '</a></p>'
		);
	}

	/**
	 * Register Disputes screen help tabs.
	 *
	 * @return void
	 */
	public function add_disputes_help_tabs(): void {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$screen->add_help_tab(
			array(
				'id'      => 'wpss-overview',
				'title'   => __( 'Overview', 'wp-sell-services' ),
				'content' => '<p>' . esc_html__( 'A dispute opens when a buyer and vendor cannot agree on an order outcome. This screen surfaces every dispute case, its status, the order it relates to, and the most recent activity. Disputes are escalated from order detail pages when either party opens one.', 'wp-sell-services' ) . '</p>',
			)
		);

		$screen->add_help_tab(
			array(
				'id'      => 'wpss-actions',
				'title'   => __( 'Available actions', 'wp-sell-services' ),
				'content' => '<p>' . esc_html__( 'Click a dispute to review the full conversation, both parties evidence, and post an admin mediation note. From the detail screen you can resolve in favour of the buyer (refund) or the vendor (release), escalate, or close without action. Bulk actions can mark multiple disputes as pending review, escalated, or closed.', 'wp-sell-services' ) . '</p>',
			)
		);

		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'For more information:', 'wp-sell-services' ) . '</strong></p>' .
			'<p><a href="https://wbcomdesigns.com/docs/wp-sell-services/" target="_blank" rel="noopener">' . esc_html__( 'Plugin docs', 'wp-sell-services' ) . '</a></p>' .
			'<p><a href="https://wbcomdesigns.com/docs/wp-sell-services/dispute-admin-mediation-wpss" target="_blank" rel="noopener">' . esc_html__( 'Dispute mediation guide', 'wp-sell-services' ) . '</a></p>'
		);
	}

	/**
	 * Resolution type + refund amount, for the dispute resolution forms.
	 *
	 * ONE renderer for both. The detail screen carries two of these forms and
	 * they were byte-near copies, which is how the refund-amount field could be
	 * added to one and missed on the other.
	 *
	 * The amount field is the fix for Basecamp 10240143362: there was nowhere to
	 * type a partial refund, so Admin passed 0.0 and every Partial Refund
	 * returned the buyer the entire order total. Shown only for Partial Refund,
	 * because that is the one resolution where the number is not implied.
	 *
	 * @since 1.7.0
	 *
	 * @param object               $dispute     Dispute row.
	 * @param object|null          $order       Order the dispute is on, when resolvable.
	 * @param array<string,string> $resolutions Resolution type => label.
	 * @param string               $id          Unique id prefix for this form's fields.
	 * @return void
	 */
	private function render_dispute_resolution_fields( object $dispute, ?object $order, array $resolutions, string $id ): void {
		$selected = (string) ( $dispute->resolution ?? '' );
		// What a ruling can still return: the total less earlier refunds, in minor units (the money rule).
		$currency = (string) ( $order->currency ?? '' );
		// A phased project is paid on its phases.
		$contract = $order ? ( ( new \WPSellServices\Services\MilestoneService() )->get_contract_totals_for( array( $order ) )[ (int) $order->id ] ?? null ) : null;
		$total    = $contract ? (float) $contract['paid'] : 0.0;
		if ( $contract ) {
			unset( $resolutions[ DisputeService::RESOLUTION_PARTIAL_REFUND ] ); // Refunded on the phase it belongs to.
		}
		$total    = $order && ! $contract ? wpss_amount_from_minor_units( max( 0, wpss_amount_to_minor_units( (float) $order->total, $currency ) - wpss_amount_to_minor_units( wpss_get_order_refunded_amount( $order ), $currency ) ), $currency ) : $total;
		$decimals = wpss_get_currency_decimals( $currency );
		$step     = $decimals > 0 ? '0.' . str_repeat( '0', $decimals - 1 ) . '1' : '1';
		$existing = isset( $dispute->refund_amount ) ? (float) $dispute->refund_amount : 0.0;
		$partial  = DisputeService::RESOLUTION_PARTIAL_REFUND;
		?>
		<p>
			<label for="<?php echo esc_attr( $id ); ?>"><strong><?php esc_html_e( 'Resolution:', 'wp-sell-services' ); ?></strong></label><br>
			<select name="resolution" id="<?php echo esc_attr( $id ); ?>" class="wpss-dispute-resolution" style="width: 100%;">
				<option value=""><?php esc_html_e( '— Select resolution —', 'wp-sell-services' ); ?></option>
				<?php
				// Five labels, three outcomes (DisputeService::handle_resolution):
				// the buyer gets everything back, part of it, or nothing and the
				// order completes. Each option says which, and the line below
				// states the money before saving (Basecamp 10337171525).
				$refunds = array(
					DisputeService::RESOLUTION_REFUND      => 'full',
					DisputeService::RESOLUTION_FAVOR_BUYER => 'full',
					DisputeService::RESOLUTION_PARTIAL_REFUND => 'partial',
				);
				?>
				<?php foreach ( $resolutions as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" data-refund="<?php echo esc_attr( $refunds[ $value ] ?? 'none' ); ?>" <?php selected( $selected, $value ); ?>>
						<?php echo esc_html( $label ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</p>

		<p class="wpss-dispute-refund-amount" data-wpss-partial="<?php echo esc_attr( $partial ); ?>"
			style="<?php echo $partial === $selected ? '' : 'display:none;'; ?>">
			<label for="<?php echo esc_attr( $id ); ?>_amount">
				<strong><?php esc_html_e( 'Refund amount:', 'wp-sell-services' ); ?></strong>
			</label><br>
			<input
				type="number"
				name="refund_amount"
				id="<?php echo esc_attr( $id ); ?>_amount"
				value="<?php echo $existing > 0 ? esc_attr( (string) $existing ) : ''; ?>"
				min="<?php echo esc_attr( $step ); ?>"
				max="<?php echo esc_attr( (string) $total ); ?>"
				step="<?php echo esc_attr( $step ); ?>"
				style="width: 100%;"
			>
			<span class="description">
				<?php
				if ( $order ) {
					printf(
						/* translators: %s: formatted amount the order can still refund. */
						esc_html__( 'How much of the %s still refundable goes back to the buyer. The rest stays paid. An unfinished order goes on, and the vendor earns their share of the rest when it completes.', 'wp-sell-services' ),
						esc_html( wpss_format_price( $total, $order->currency ?? '' ) )
					);
				} else {
					esc_html_e( 'How much goes back to the buyer. The rest stays paid. An unfinished order goes on, and the vendor earns their share of the rest when it completes.', 'wp-sell-services' );
				}
				?>
			</span>
		</p>

		<p class="wpss-dispute-outcome" aria-live="polite"
			data-total="<?php echo esc_attr( (string) $total ); ?>"
			data-money="<?php echo esc_attr( (string) wp_json_encode( wpss_money_js_config( (string) ( $order->currency ?? '' ) ) ) ); ?>"
			data-full="<?php /* translators: 1: amount refunded to the buyer */ esc_attr_e( 'The buyer gets %1$s back, everything left on the order; the vendor earns nothing more on it.', 'wp-sell-services' ); ?>"
			data-partial="<?php /* translators: 1: amount refunded to the buyer, 2: amount that stays paid */ esc_attr_e( 'The buyer gets %1$s back and %2$s stays paid. An unfinished order goes on, and the vendor earns their share of %2$s when it completes.', 'wp-sell-services' ); ?>"
			data-none="<?php /* translators: 2: amount that stays paid */ esc_attr_e( 'The buyer gets nothing back; the order completes with %2$s paid and the vendor keeps their earnings on it.', 'wp-sell-services' ); ?>"></p>
		<?php if ( $contract ) : ?>
			<p class="description"><?php esc_html_e( 'A full refund returns every paid phase and cancels the unpaid ones. To return only a part, refund that phase on its own order page, then close the dispute:', 'wp-sell-services' ); ?></p>
			<ul>
				<?php foreach ( ( new \WPSellServices\Services\MilestoneService() )->get_for_parent( (int) $order->id ) as $wpss_phase ) : ?>
					<?php if ( 'paid' === $wpss_phase['payment_status'] && ! in_array( $wpss_phase['status'], array( 'refunded', 'cancelled' ), true ) ) : ?>
						<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-orders&action=view&order_id=' . $wpss_phase['id'] ) ); ?>"><?php echo esc_html( $wpss_phase['title'] ? $wpss_phase['title'] : '#' . $wpss_phase['order_number'] ); ?></a></li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render dispute detail view.
	 *
	 * @param int $dispute_id Dispute ID.
	 * @return void
	 */
	private function render_dispute_detail( int $dispute_id ): void {
		global $wpdb;
		$disputes_table = $wpdb->prefix . 'wpss_disputes';
		$orders_table   = $wpdb->prefix . 'wpss_orders';

		// Show update feedback notice.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['updated'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$notice_class = '1' === $_GET['updated'] ? 'notice-success' : 'notice-error';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$notice_msg = '1' === $_GET['updated']
				? __( 'Dispute updated successfully.', 'wp-sell-services' )
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				: ( isset( $_GET['wpss_error'] ) ? sanitize_text_field( wp_unslash( $_GET['wpss_error'] ) ) : __( 'Failed to update dispute.', 'wp-sell-services' ) );

			printf(
				'<div class="notice %s is-dismissible"><p>%s</p></div>',
				esc_attr( $notice_class ),
				esc_html( $notice_msg )
			);
		}

		// Get dispute.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$dispute = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$disputes_table} WHERE id = %d",
				$dispute_id
			)
		);

		if ( ! $dispute ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>' . esc_html__( 'Dispute not found.', 'wp-sell-services' ) . '</p></div></div>';
			return;
		}

		// Get related order.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$order = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$orders_table} WHERE id = %d",
				$dispute->order_id
			)
		);

		$initiated_by = get_userdata( $dispute->initiated_by );
		$vendor       = $order ? get_userdata( $order->vendor_id ) : null;
		$customer     = $order ? get_userdata( $order->customer_id ) : null;

		$statuses    = \WPSellServices\Models\Dispute::get_statuses();
		$resolutions = DisputeService::get_resolution_types();

		$reasons = wpss_get_dispute_reasons();
		?>
		<div class="wrap wpss-admin-dispute">
			<h1 class="wp-heading-inline">
				<?php
				printf(
					/* translators: %d: dispute ID */
					esc_html__( 'Dispute #%d', 'wp-sell-services' ),
					absint( $dispute_id )
				);
				?>
			</h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-disputes' ) ); ?>" class="page-title-action">
				<?php esc_html_e( 'Back to disputes', 'wp-sell-services' ); ?>
			</a>
			<hr class="wp-header-end">

			<?php
			/*
			 * Two columns on a desktop. Below 1024px both columns dissolve
			 * (display: contents) and the boxes take the order an owner works
			 * in: details, the decision, the conversation, the order, the
			 * parties. It used to stay a row at 390px and scroll sideways to
			 * the resolution controls (Basecamp 10337171525).
			 */
			?>
			<?php
			// A phased project is paid on its phases: what is at stake is what the buyer has paid so far.
			$wpss_contract = $order ? ( ( new \WPSellServices\Services\MilestoneService() )->get_contract_totals_for( array( $order ) )[ (int) $order->id ] ?? null ) : null;
			?>
			<div class="wpss-admin-dispute__layout">
				<div class="wpss-admin-dispute__main">
					<div class="postbox wpss-admin-dispute__details">
						<h2 class="hndle"><?php esc_html_e( 'Dispute details', 'wp-sell-services' ); ?></h2>
						<div class="inside">
							<div class="wpss-order-details-grid">
								<div class="wpss-order-detail-item">
									<span class="wpss-order-detail-item__label"><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></span>
									<span class="wpss-order-detail-item__value">
										<span class="<?php echo esc_attr( wpss_status_class( $dispute->status ) ); ?>"><?php echo esc_html( $statuses[ $dispute->status ] ?? $dispute->status ); ?></span>
									</span>
								</div>
								<div class="wpss-order-detail-item">
									<span class="wpss-order-detail-item__label"><?php esc_html_e( 'Reason', 'wp-sell-services' ); ?></span>
									<span class="wpss-order-detail-item__value"><?php echo esc_html( $reasons[ $dispute->reason ] ?? ucwords( str_replace( '_', ' ', (string) $dispute->reason ) ) ); ?></span>
								</div>
								<div class="wpss-order-detail-item">
									<span class="wpss-order-detail-item__label"><?php esc_html_e( 'At stake', 'wp-sell-services' ); ?></span>
									<span class="wpss-order-detail-item__value"><?php echo $order ? esc_html( wpss_format_price( $wpss_contract ? $wpss_contract['paid'] : (float) $order->total - wpss_get_order_refunded_amount( $order ), (string) $order->currency ) ) : '&mdash;'; ?></span>
								</div>
								<div class="wpss-order-detail-item">
									<span class="wpss-order-detail-item__label"><?php esc_html_e( 'Opened', 'wp-sell-services' ); ?></span>
									<span class="wpss-order-detail-item__value">
										<?php
										echo esc_html( wpss_datetime_label( $dispute->created_at ) );
										if ( $initiated_by ) {
											/* translators: %s: member name */
											echo '<br><small>' . esc_html( sprintf( __( 'by %s', 'wp-sell-services' ), wpss_get_member_display_name( (int) $initiated_by->ID ) ) ) . '</small>';
										}
										?>
									</span>
								</div>
							</div>
							<?php if ( ! empty( $dispute->description ) ) : ?>
								<div class="wpss-admin-dispute__statement"><?php echo wp_kses_post( wpautop( $dispute->description ) ); ?></div>
							<?php endif; ?>
						</div>
					</div>

					<div class="postbox wpss-admin-dispute__thread">
						<div class="inside">
							<?php
							wpss_get_template_part(
								'partials/dispute-thread',
								'',
								array(
									'wpss_dispute'     => $dispute,
									'wpss_evidence'    => ( new DisputeService() )->get_evidence( $dispute_id ),
									'wpss_viewer_id'   => get_current_user_id(),
									'wpss_customer_id' => $order ? (int) $order->customer_id : 0,
									'wpss_vendor_id'   => $order ? (int) $order->vendor_id : 0,
								)
							);
							?>
						</div>
					</div>

					<?php if ( $order ) : ?>
						<?php $wpss_order_model = \WPSellServices\Models\ServiceOrder::find( (int) $order->id ); ?>
						<div class="postbox wpss-admin-dispute__order">
							<h2 class="hndle"><?php esc_html_e( 'The order', 'wp-sell-services' ); ?></h2>
							<div class="inside">
								<div class="wpss-order-details-grid">
									<div class="wpss-order-detail-item">
										<span class="wpss-order-detail-item__label"><?php esc_html_e( 'Order', 'wp-sell-services' ); ?></span>
										<span class="wpss-order-detail-item__value">
											<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-orders&action=view&order_id=' . $order->id ) ); ?>">#<?php echo esc_html( $order->order_number ); ?></a>
										</span>
									</div>
									<div class="wpss-order-detail-item">
										<span class="wpss-order-detail-item__label"><?php esc_html_e( 'Order status', 'wp-sell-services' ); ?></span>
										<span class="wpss-order-detail-item__value"><span class="<?php echo esc_attr( wpss_status_class( (string) $order->status ) ); ?>"><?php echo esc_html( wpss_get_order_status_label( (string) $order->status ) ); ?></span></span>
									</div>
									<?php
									if ( $wpss_order_model ) {
										wpss_get_template_part( 'order/payment', '', array( 'wpss_order' => $wpss_order_model ) );
									}
									?>
								</div>
								<?php
								// The delivery and the brief are what a dispute is usually about;
								// the same blocks as the order screen, read-only.
								if ( $wpss_order_model ) {
									wpss_get_template_part(
										'order/deliveries',
										'',
										array(
											'wpss_order'  => $wpss_order_model,
											'wpss_deliveries' => ( new \WPSellServices\Services\DeliveryService() )->get_order_deliveries( (int) $order->id ),
											'wpss_viewer' => 'admin',
										)
									);
									wpss_get_template_part(
										'order/requirements',
										'',
										array(
											'wpss_order'  => $wpss_order_model,
											'wpss_viewer' => 'admin',
										)
									);
								}
								?>
								<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=wpss-orders&action=view&order_id=' . $order->id ) ); ?>"><?php esc_html_e( 'Open the order: timeline, activity and messages', 'wp-sell-services' ); ?> &rarr;</a></p>
							</div>
						</div>
					<?php endif; ?>
				</div>

				<div class="wpss-admin-dispute__side">
					<div class="postbox wpss-admin-dispute__parties">
						<h2 class="hndle"><?php esc_html_e( 'Parties involved', 'wp-sell-services' ); ?></h2>
						<div class="inside">
							<?php
							$wpss_dispute_service = new DisputeService();
							$wpss_order_repo      = new \WPSellServices\Database\Repositories\OrderRepository();
							$wpss_parties         = array(
								array( __( 'Buyer', 'wp-sell-services' ), $customer, 'customer' ),
								array( __( 'Vendor', 'wp-sell-services' ), $vendor, 'vendor' ),
							);
							foreach ( $wpss_parties as list( $wpss_role_label, $wpss_party, $wpss_side ) ) :
								?>
								<div class="wpss-admin-dispute__party">
									<strong><?php echo esc_html( $wpss_role_label ); ?></strong>
									<?php if ( $wpss_party ) : ?>
										<a href="<?php echo esc_url( get_edit_user_link( $wpss_party->ID ) ); ?>"><?php echo esc_html( wpss_get_member_display_name( (int) $wpss_party->ID ) ); ?></a>
										<a href="<?php echo esc_url( 'mailto:' . $wpss_party->user_email ); ?>" class="wpss-admin-dispute__email"><?php echo esc_html( $wpss_party->user_email ); ?></a>
										<small>
											<?php
											$wpss_orders_n   = 'customer' === $wpss_side ? $wpss_order_repo->count_by_customer( (int) $wpss_party->ID ) : $wpss_order_repo->count_by_vendor( (int) $wpss_party->ID );
											$wpss_disputes_n = $wpss_dispute_service->count_for_user( (int) $wpss_party->ID );
											echo esc_html(
												sprintf(
													/* translators: 1: number of orders, 2: number of disputes */
													__( '%1$s · %2$s', 'wp-sell-services' ),
													/* translators: %s: number of orders */
													sprintf( _n( '%s order', '%s orders', $wpss_orders_n, 'wp-sell-services' ), number_format_i18n( $wpss_orders_n ) ),
													/* translators: %s: number of disputes */
													sprintf( _n( '%s dispute', '%s disputes', $wpss_disputes_n, 'wp-sell-services' ), number_format_i18n( $wpss_disputes_n ) )
												)
											);
											?>
										</small>
									<?php else : ?>
										<em><?php esc_html_e( 'Unknown', 'wp-sell-services' ); ?></em>
									<?php endif; ?>
								</div>
							<?php endforeach; ?>
						</div>
					</div>

					<?php if ( ! in_array( $dispute->status, array( 'resolved', 'closed' ), true ) ) : ?>
						<div class="postbox wpss-admin-dispute__decide">
							<h2 class="hndle"><?php esc_html_e( 'Resolution', 'wp-sell-services' ); ?></h2>
							<div class="inside">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<?php wp_nonce_field( 'wpss_resolve_dispute', 'wpss_dispute_nonce' ); ?>
									<input type="hidden" name="action" value="wpss_resolve_dispute">
									<input type="hidden" name="dispute_id" value="<?php echo esc_attr( (string) $dispute_id ); ?>">

									<p>
										<label for="dispute_status"><strong><?php esc_html_e( 'Update status:', 'wp-sell-services' ); ?></strong></label><br>
										<select name="dispute_status" id="dispute_status" style="width: 100%;">
											<?php foreach ( $statuses as $value => $label ) : ?>
												<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $dispute->status, $value ); ?>>
													<?php echo esc_html( $label ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</p>
									<ul class="wpss-admin-order__effects">
										<li><strong><?php esc_html_e( 'Resolved', 'wp-sell-services' ); ?></strong> &ndash; <?php esc_html_e( 'you rule on the money: choose who gets what below.', 'wp-sell-services' ); ?></li>
										<li><strong><?php esc_html_e( 'Closed', 'wp-sell-services' ); ?></strong> &ndash; <?php esc_html_e( 'ends the dispute with no ruling; the order goes back to where it was and no money moves.', 'wp-sell-services' ); ?></li>
									</ul>

									<div id="wpss-resolution-fields" style="<?php echo 'resolved' === $dispute->status ? '' : 'display:none;'; ?>">
										<?php $this->render_dispute_resolution_fields( $dispute, $order, $resolutions, 'resolution' ); ?>
									</div>

									<p>
										<label for="admin_notes"><strong><?php esc_html_e( 'Decision note:', 'wp-sell-services' ); ?></strong></label><br>
										<textarea name="admin_notes" id="admin_notes" rows="4" style="width: 100%;"><?php echo esc_textarea( $dispute->resolution_notes ?? '' ); ?></textarea>
										<span class="description"><?php esc_html_e( 'Saved with the decision and shown to both parties. To ask a question first, use the thread.', 'wp-sell-services' ); ?></span>
									</p>

									<?php submit_button( __( 'Update dispute', 'wp-sell-services' ), 'primary', 'submit', false ); ?>
								</form>
							</div>
						</div>
					<?php else : ?>
						<div class="postbox wpss-admin-dispute__decide">
							<h2 class="hndle"><?php esc_html_e( 'Resolution', 'wp-sell-services' ); ?></h2>
							<div class="inside">
								<p>
									<strong><?php esc_html_e( 'Resolution:', 'wp-sell-services' ); ?></strong><br>
									<?php echo esc_html( $resolutions[ $dispute->resolution ?? '' ] ?? __( 'N/A', 'wp-sell-services' ) ); ?>
								</p>
								<?php if ( ! empty( $dispute->resolution_notes ) ) : ?>
									<p>
										<strong><?php esc_html_e( 'Decision note:', 'wp-sell-services' ); ?></strong><br>
										<?php echo wp_kses_post( wpautop( $dispute->resolution_notes ) ); ?>
									</p>
								<?php endif; ?>
								<?php if ( ! empty( $dispute->resolved_at ) ) : ?>
									<p>
										<strong><?php esc_html_e( 'Resolved at:', 'wp-sell-services' ); ?></strong><br>
										<?php echo esc_html( wpss_datetime_label( $dispute->resolved_at ) ); ?>
									</p>
								<?php endif; ?>
								<p class="description"><?php esc_html_e( 'A resolved or closed dispute is final: the order has already moved, and money moves once.', 'wp-sell-services' ); ?></p>
							</div>
						</div>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render settings page.
	 *
	 * @return void
	 */
	public function render_settings_page(): void {
		$this->settings->render();
	}

	/**
	 * Get settings instance.
	 *
	 * @return Settings
	 */
	public function get_settings(): Settings {
		return $this->settings;
	}

	/**
	 * AJAX handler to import demo content.
	 *
	 * Creates demo services, categories, and vendor profiles.
	 *
	 * @return void
	 */
	public function ajax_import_demo_content(): void {
		check_ajax_referer( 'wpss_demo_content', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sell-services' ) ) );
		}

		// One import at a time: a second click added a second set of services.
		if ( wpss_has_demo_content() ) {
			wp_send_json_error(
				array(
					'code'    => 'already_imported',
					'message' => __( 'Demo content is already imported. Delete it first if you want to import it again.', 'wp-sell-services' ),
				)
			);
		}

		$cli_file = WPSS_PLUGIN_DIR . 'src/CLI/ServiceCommands.php';
		if ( ! file_exists( $cli_file ) ) {
			wp_send_json_error( array( 'message' => __( 'Demo content module not found.', 'wp-sell-services' ) ) );
		}

		// Provide stub WP-CLI classes if not loaded (non-CLI context).
		if ( ! class_exists( 'WP_CLI_Command' ) ) {
			require_once WPSS_PLUGIN_DIR . 'src/CLI/wp-cli-stubs.php';
		}

		// Use the CLI service templates directly.
		require_once $cli_file;
		$commands = new \WPSellServices\CLI\ServiceCommands();

		/*
		 * Reflection reaches the private templates and the create_service
		 * method. No setAccessible( true ) calls: they have done nothing since
		 * PHP 8.1, which is this plugin's minimum, and PHP 8.5 deprecates them.
		 */
		$ref_class     = new \ReflectionClass( $commands );
		$ref_templates = $ref_class->getProperty( 'service_templates' );
		$templates     = $ref_templates->getValue( $commands );

		$ref_create = $ref_class->getMethod( 'create_service' );

		// Create categories first.
		$categories = array_unique( array_column( $templates, 'category' ) );
		foreach ( $categories as $cat_name ) {
			if ( ! term_exists( $cat_name, 'wpss_service_category' ) ) {
				$demo_term = wp_insert_term( $cat_name, 'wpss_service_category' );
				// Marked, so deleting demo content removes this category and no other.
				if ( ! is_wp_error( $demo_term ) ) {
					add_term_meta( (int) $demo_term['term_id'], '_wpss_demo_content', 1, true );
				}
			}
		}

		// Vendors first, so every service is filed under the seller of its category, never the admin.
		$vendors = $this->create_demo_vendors();
		$sellers = array(
			'Graphics & Design'     => array( 'sarah_designer' ),
			'Programming & Tech'    => array( 'mike_developer' ),
			'Writing & Translation' => array( 'emma_writer' ),
			'Digital Marketing'     => array( 'alex_marketer' ),
			'Video & Animation'     => array( 'sarah_designer', 'mike_developer' ),
			'Business'              => array( 'emma_writer', 'alex_marketer' ),
		);

		// Each template once: reworded copies ("expertly ... that converts") read as filler.
		$created  = 0;
		$featured = 0;
		$turns    = array();

		foreach ( array_values( $templates ) as $i => $service_data ) {
			$category = (string) $service_data['category'];
			$logins   = $sellers[ $category ] ?? array( 'sarah_designer' );
			$turn     = $turns[ $category ] ?? 0;

			$turns[ $category ]     = $turn + 1;
			$service_data['author'] = (int) ( $vendors[ $logins[ $turn % count( $logins ) ] ] ?? 0 );

			// Spread over the past weeks, so the demo reads as an established marketplace.
			$service_data['days_ago'] = 2 + ( ( $i * 5 ) % 41 );

			// Mark some as featured.
			if ( $featured < 5 && ( 0 === $i % 3 || ! empty( $service_data['featured'] ) ) ) {
				$service_data['featured'] = true;
				++$featured;
			}

			// create_service() marks the post _wpss_demo_content for cleanup.
			$result = $ref_create->invoke( $commands, $service_data );
			// Count what is actually live or waiting for review, not every insert.
			if ( ! is_wp_error( $result ) && in_array( get_post_status( (int) $result ), array( 'publish', 'pending' ), true ) ) {
				++$created;
			}
		}

		wp_send_json_success(
			array(
				'message'    => sprintf(
					/* translators: 1: services count, 2: categories count, 3: vendors count */
					__( 'Imported %1$d services, %2$d categories, and %3$d vendor profiles.', 'wp-sell-services' ),
					$created,
					count( $categories ),
					count( $vendors )
				),
				'services'   => $created,
				'categories' => count( $categories ),
				'vendors'    => count( $vendors ),
				'view_url'   => admin_url( 'edit.php?post_type=wpss_service' ),
			)
		);
	}

	/**
	 * Create the demo vendors, or reuse the ones a partial delete left behind.
	 *
	 * @return array<string, int> User id per demo login.
	 */
	private function create_demo_vendors(): array {
		$vendors = array(
			array(
				'login'   => 'sarah_designer',
				'email'   => 'sarah@demo.test',
				'name'    => 'Sarah Chen',
				'tagline' => 'Top Rated Logo & Brand Designer',
				'bio'     => 'Award-winning designer with 8+ years creating memorable brand identities. Specializing in minimalist logos and complete branding packages.',
				'country' => 'US',
			),
			array(
				'login'   => 'mike_developer',
				'email'   => 'mike@demo.test',
				'name'    => 'Mike Rodriguez',
				'tagline' => 'Full-Stack WordPress Developer',
				'bio'     => 'WordPress developer building custom themes, plugins, and e-commerce solutions. Clean code, fast delivery.',
				'country' => 'CA',
			),
			array(
				'login'   => 'emma_writer',
				'email'   => 'emma@demo.test',
				'name'    => 'Emma Williams',
				'tagline' => 'SEO Content Writer & Strategist',
				'bio'     => 'Published writer creating SEO-optimized content that ranks. Specializing in tech, SaaS, and marketing niches.',
				'country' => 'GB',
			),
			array(
				'login'   => 'alex_marketer',
				'email'   => 'alex@demo.test',
				'name'    => 'Alex Kim',
				'tagline' => 'Digital Marketing Specialist',
				'bio'     => 'Google Ads certified specialist helping businesses grow through data-driven campaigns and SEO strategies.',
				'country' => 'AU',
			),
		);

		$ids      = array();
		$profiles = new \WPSellServices\Database\Repositories\VendorProfileRepository();

		foreach ( $vendors as $vendor_data ) {
			$user_id = username_exists( $vendor_data['login'] );

			// A real member who happens to share a demo login is not ours to take over.
			if ( $user_id && ! get_user_meta( (int) $user_id, '_wpss_demo_content', true ) ) {
				continue;
			}

			if ( ! $user_id ) {
				$user_id = wp_insert_user(
					array(
						'user_login'   => $vendor_data['login'],
						'user_email'   => $vendor_data['email'],
						'user_pass'    => wp_generate_password(),
						'display_name' => $vendor_data['name'],
						'role'         => 'wpss_vendor',
					)
				);

				if ( is_wp_error( $user_id ) ) {
					continue;
				}

				// Mark as demo user.
				update_user_meta( $user_id, '_wpss_demo_content', 1 );
				update_user_meta( $user_id, '_wpss_is_vendor', true );
			}

			if ( ! $profiles->get_by_user( (int) $user_id ) ) {
				$profiles->upsert(
					(int) $user_id,
					array(
						'display_name' => $vendor_data['name'],
						'tagline'      => $vendor_data['tagline'],
						'bio'          => $vendor_data['bio'],
						'status'       => 'active',
						'country'      => $vendor_data['country'],
						'is_available' => 1,
						'created_at'   => current_time( 'mysql', true ),
					)
				);
			}

			$ids[ $vendor_data['login'] ] = (int) $user_id;
		}

		return $ids;
	}

	/**
	 * AJAX handler to delete demo content.
	 *
	 * @return void
	 */
	public function ajax_delete_demo_content(): void {
		check_ajax_referer( 'wpss_demo_content', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sell-services' ) ) );
		}

		$deleted          = wpss_delete_demo_content();
		$services_deleted = $deleted['services'];
		$vendors_deleted  = $deleted['vendors'];

		$message = sprintf(
			/* translators: 1: services count, 2: members count */
			__( 'Deleted %1$d demo services and %2$d demo members.', 'wp-sell-services' ),
			$services_deleted,
			$vendors_deleted
		);

		if ( $deleted['kept'] ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of demo services kept */
				_n( '%d demo service was kept, with its vendor, because a buyer has ordered it.', '%d demo services were kept, with their vendors, because buyers have ordered them.', $deleted['kept'], 'wp-sell-services' ),
				$deleted['kept']
			);
		}

		wp_send_json_success( array( 'message' => $message ) );
	}
}
