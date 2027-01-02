<?php
/**
 * Main Plugin Class
 *
 * @package WPSellServices\Core
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Core;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Admin\Admin;
use WPSellServices\Admin\ProTeaser;
use WPSellServices\Frontend\Frontend;
use WPSellServices\Frontend\AjaxHandlers;
use WPSellServices\Frontend\Shortcodes;
use WPSellServices\Frontend\SingleServiceView;
use WPSellServices\Frontend\TemplateLoader;
use WPSellServices\Frontend\ServiceArchiveView;
use WPSellServices\Frontend\BuyerRequestArchiveView;
use WPSellServices\Frontend\ServiceWizard;
use WPSellServices\Frontend\PublicSignup;
use WPSellServices\Frontend\Tour;
use WPSellServices\Frontend\UnifiedDashboard;
use WPSellServices\Integrations\IntegrationManager;
use WPSellServices\PostTypes\ServicePostType;
use WPSellServices\PostTypes\BuyerRequestPostType;
use WPSellServices\Taxonomies\ServiceCategoryTaxonomy;
use WPSellServices\Taxonomies\ServiceTagTaxonomy;
use WPSellServices\Services\NotificationService;
use WPSellServices\API\API;
use WPSellServices\Blocks\BlocksManager;
use WPSellServices\SEO\SEO;
use WPSellServices\Database\SchemaManager;
use WPSellServices\Database\Repositories\VendorProfileRepository;

/**
 * Main plugin class.
 *
 * Orchestrates the plugin initialization and manages all components.
 *
 * @since 1.0.0
 */
final class Plugin {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	public const VERSION = '1.2.0';

	/**
	 * How many stranded services one upgrade pass repairs before re-querying.
	 *
	 * @since 1.7.2
	 * @var int
	 */
	private const MODERATION_MIGRATION_BATCH = 200;

	/**
	 * Loader instance for managing hooks.
	 *
	 * @var Loader
	 */
	private Loader $loader;

	/**
	 * Integration manager instance.
	 *
	 * @var IntegrationManager|null
	 */
	private ?IntegrationManager $integration_manager = null;

	/**
	 * Admin instance.
	 *
	 * @var Admin|null
	 */
	private ?Admin $admin = null;

	/**
	 * Frontend instance.
	 *
	 * @var Frontend|null
	 */
	private ?Frontend $frontend = null;

	/**
	 * Blocks manager instance.
	 *
	 * @var BlocksManager|null
	 */
	private ?BlocksManager $blocks_manager = null;

	/**
	 * SEO instance.
	 *
	 * @var SEO|null
	 */
	private ?SEO $seo = null;

	/**
	 * Abilities registrar instance.
	 *
	 * @var AbilitiesRegistrar|null
	 * @since 1.4.0
	 */
	private ?AbilitiesRegistrar $abilities_registrar = null;

	/**
	 * Registered payment gateways.
	 *
	 * @var array
	 * @since 1.1.0
	 */
	private array $payment_gateways = array();

	/**
	 * Registered wallet providers.
	 *
	 * @var array
	 * @since 1.1.0
	 */
	private array $wallet_providers = array();

	/**
	 * Registered product types (id => ProductTypeInterface).
	 *
	 * @var array
	 * @since 1.9.0
	 */
	private array $product_types = array();

	/**
	 * Registered storage providers.
	 *
	 * @var array
	 * @since 1.1.0
	 */
	private array $storage_providers = array();

	/**
	 * Registered analytics widgets.
	 *
	 * @var array
	 * @since 1.1.0
	 */
	private array $analytics_widgets = array();

	/**
	 * AJAX handlers instance.
	 *
	 * @var AjaxHandlers|null
	 */
	private ?AjaxHandlers $ajax_handlers = null;

	/**
	 * Shortcodes instance.
	 *
	 * @var Shortcodes|null
	 */
	private ?Shortcodes $shortcodes = null;

	/**
	 * Single service view instance.
	 *
	 * @var SingleServiceView|null
	 */
	private ?SingleServiceView $single_service_view = null;

	/**
	 * Service archive view instance.
	 *
	 * @var ServiceArchiveView|null
	 */
	private ?ServiceArchiveView $service_archive_view = null;

	/**
	 * Buyer request archive view instance.
	 *
	 * @var BuyerRequestArchiveView|null
	 */
	private ?BuyerRequestArchiveView $buyer_request_archive_view = null;

	/**
	 * Service wizard instance.
	 *
	 * @var ServiceWizard|null
	 */
	private ?ServiceWizard $service_wizard = null;

	/**
	 * Unified dashboard instance.
	 *
	 * @var UnifiedDashboard|null
	 * @since 1.1.0
	 */
	private ?UnifiedDashboard $unified_dashboard = null;

	/**
	 * Get plugin instance (Singleton).
	 *
	 * @return Plugin
	 */
	public static function get_instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor to prevent direct instantiation.
	 */
	private function __construct() {
		$this->loader = new Loader();
	}

	/**
	 * Initialize the plugin.
	 *
	 * @return void
	 */
	public function init(): void {
		// Asset min-swap filters fire on every request (admin + frontend),
		// so register them before any enqueue hooks bind. Skipped entirely
		// in SCRIPT_DEBUG mode by Assets::init() itself.
		\WPSellServices\Frontend\Assets::init();

		$this->maybe_run_install();
		$this->set_locale();
		$this->define_vendor_settings_filters();
		$this->define_login_lock_hooks();
		$this->define_avatar_filter();
		$this->register_post_types();
		$this->register_rewrite_rules();
		$this->define_moderation_hooks();
		$this->define_admin_hooks();
		$this->define_frontend_hooks();
		$this->define_ajax_hooks();
		$this->define_integration_hooks();
		$this->define_notification_hooks();
		$this->define_api_hooks();
		$this->define_blocks_hooks();
		$this->define_seo_hooks();
		$this->define_shortcode_hooks();
		$this->define_wizard_hooks();
		$this->define_unified_dashboard_hooks();
		$this->define_auto_vendor_hooks();
		$this->define_provider_hooks();
		$this->define_cron_hooks();
		$this->define_cascade_hooks();
		$this->define_pro_teasers();
		$this->define_abilities_hooks();

		// Post-payment tip crediting — hooks wpss_order_paid to credit the
		// vendor wallet when a tip-platform order is paid via the gateway.
		( new \WPSellServices\Services\TippingService() )->init();

		// Same post-payment pattern for paid extension sub-orders: listens for
		// a cleared payment on platform='extension' and extends the parent.
		( new \WPSellServices\Services\ExtensionOrderService() )->init();

		// Milestones: per-phase sub-orders on platform='milestone'. Credits
		// the vendor at payment time and flips the milestone to in_progress
		// so the vendor can submit delivery.
		( new \WPSellServices\Services\MilestoneService() )->init();

		// Audit-log retention: binds wpss_audit_log_cleanup (scheduled on
		// activation) to the pruning handler. Without this the cron fired with
		// no listener, so the retention setting never trimmed the table.
		( new \WPSellServices\Services\AuditLogService() )->init();

		// Invoices: numbered when an order is paid, printed at ?wpss_invoice=<id>.
		( new \WPSellServices\Services\InvoiceService() )->init();

		// Notification retention: read rows older than 90 days (UTC cutoff).
		add_action(
			\WPSellServices\Services\NotificationService::CLEANUP_HOOK,
			static function (): void {
				( new \WPSellServices\Services\NotificationService() )->cleanup_expired();
			}
		);

		// Guided onboarding tour — registers its own admin/front hooks and
		// the REST completion endpoint internally.
		( new Tour() )->init();

		// Realtime bridge — relays wpss_message_sent / wpss_notification_created
		// to the configured Pusher-protocol server (Pusher.com or self-hosted
		// Soketi). Every publish no-ops while realtime is disabled.
		( new \WPSellServices\Services\RealtimeBridge() )->init();

		// Run the loader to register all hooks.
		$this->loader->run();

		/**
		 * Fires after the plugin is fully loaded.
		 *
		 * @since 1.0.0
		 * @param Plugin $plugin Plugin instance.
		 */
		$this->hold_back_stale_pro();

		do_action( 'wpss_loaded', $this );

		// Modules boot once their labels can be translated, after every add-on registered them on wpss_loaded.
		add_action( 'init', 'wpss_boot_modules', 0 );
	}

	/**
	 * Keep an older Pro from booting against this Free.
	 *
	 * Free updates first on many sites (auto-updates, one-at-a-time updates).
	 * An older Pro then declares classes against contracts that gained abstract
	 * methods, and PHP fatals the whole site. Pro starts from a `wpss_loaded`
	 * callback in its own namespace, so those callbacks are removed before the
	 * action fires and an admin notice says what to update.
	 *
	 * @since 1.9.1
	 * @param string|null $pro_version Installed Pro version; defaults to WPSS_PRO_VERSION (a parameter so a test can pass an old one).
	 * @return void
	 */
	private function hold_back_stale_pro( ?string $pro_version = null ): void {
		$pro_version = $pro_version ?? ( defined( 'WPSS_PRO_VERSION' ) ? WPSS_PRO_VERSION : null );
		if ( null === $pro_version || version_compare( $pro_version, WPSS_MIN_PRO_VERSION, '>=' ) ) {
			return;
		}

		global $wp_filter;
		foreach ( $wp_filter['wpss_loaded']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_string( $callback['function'] ) && 0 === strpos( $callback['function'], 'WPSellServicesPro\\' ) ) {
					remove_action( 'wpss_loaded', $callback['function'], $priority );
				}
			}
		}

		add_action(
			'admin_notices',
			static function () use ( $pro_version ): void {
				if ( ! current_user_can( 'manage_options' ) ) {
					return;
				}
				printf(
					'<div class="notice notice-error"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: 1: minimum Pro version, 2: installed Pro version. */
							__( 'WP Sell Services Pro is switched off until you update it. This version of WP Sell Services needs Pro %1$s or later, and %2$s is installed.', 'wp-sell-services' ),
							WPSS_MIN_PRO_VERSION,
							$pro_version
						)
					)
				);
			}
		);
	}

	/**
	 * Run install/upgrade routine when plugin version changes.
	 *
	 * Compares the stored plugin version against the code version (WPSS_VERSION).
	 * When they differ — fresh install, zip-upload update, or git pull — runs
	 * the Activator which handles DB schema, roles, and default settings.
	 *
	 * Page creation and rewrite flush are deferred to the `init` action because
	 * they require $wp_rewrite which is not available on plugins_loaded.
	 *
	 * Follows the WooCommerce check_version() / install() pattern: heavy setup
	 * work runs only on version change, not on every request.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	private function maybe_run_install(): void {
		$installed_version = get_option( 'wpss_version', '' );

		// One-time wallet-ledger reconciliation. Deliberately gated on its OWN
		// flag rather than on a version comparison: the vendor balance is now
		// derived from the wallet ledger, and on any install that never wrote
		// withdrawal debit rows (every free-only site — the debit used to live
		// in Pro) each vendor's balance reads HIGH by the total they have
		// already been paid, and they could withdraw it a second time.
		//
		// A version guard would have tied this to someone remembering to bump
		// the version in the same release that shipped the new balance formula.
		// If the two ever came apart, sites would silently run the new formula
		// without the reconciliation — which is the failure mode this exists to
		// prevent. The flag makes it self-triggering and exactly-once.
		//
		// Safe to run on a fresh install: there are no withdrawals to scan.
		// Idempotent regardless — backfill_withdrawal_debits() skips any
		// withdrawal that already has a ledger row, including the type 'debit'
		// rows Pro wrote on paired installs.
		if ( ! get_option( 'wpss_ledger_reconciled', false ) ) {
			add_action(
				'init',
				static function (): void {
					( new \WPSellServices\Services\EarningsService() )->backfill_withdrawal_debits();
					update_option( 'wpss_ledger_reconciled', 1, false );
				},
				20
			);
		}

		// Dispute evidence used to live in the disputes row's `evidence` JSON
		// while the opening statement and admin replies lived in
		// wpss_dispute_messages, and each surface read only one of them. The
		// table is now the single store, so existing evidence has to move
		// there or those disputes lose their history. Own flag rather than the
		// version gate, for the same reason as the ledger reconciliation
		// above: a release that forgets to bump the version cannot skip it.
		// Idempotent — see migrate_evidence_to_messages().
		if ( ! get_option( 'wpss_dispute_evidence_migrated', false ) ) {
			add_action(
				'init',
				static function (): void {
					( new \WPSellServices\Services\DisputeService() )->migrate_evidence_to_messages();
					update_option( 'wpss_dispute_evidence_migrated', 1, false );
				},
				20
			);
		}

		/*
		 * Withdrawal payout details were plaintext JSON until 1.7.1. Idempotent
		 * (rows already prefixed are not selected), so re-running is free.
		 *
		 * The flag is a VERSION stamp, not a boolean, because a one-shot flag
		 * repaired the rows that existed when it ran and then closed the door.
		 * Pro's POST /wallet/withdraw kept writing cleartext after that
		 * (WalletController.php:265, fixed in 1.7.2), so on any site that
		 * upgraded to 1.7.1 those rows would never be repaired - vendor IBAN,
		 * bank and PayPal identifiers sitting in the clear permanently
		 * (Basecamp 10321653459).
		 *
		 * Bump the version below whenever a defect is found that could have
		 * written plaintext since the last stamp. A legacy value of 1 sorts
		 * below any version string, so sites carrying the old boolean re-run
		 * once and are stamped properly.
		 */
		$wpss_details_encrypted_through = (string) get_option( 'wpss_withdrawal_details_encrypted', '' );

		if ( '' === $wpss_details_encrypted_through || version_compare( $wpss_details_encrypted_through, '1.7.2', '<' ) ) {
			add_action(
				'init',
				static function (): void {
					wpss_encrypt_legacy_withdrawal_details();
					update_option( 'wpss_withdrawal_details_encrypted', '1.7.2', false );
				},
				20
			);
		}

		// The schema has its OWN version, and it moves independently of the
		// plugin version — a release can add a table without changing
		// WPSS_VERSION. Gating the installer on the plugin version alone meant
		// such a release silently never ran: 1.5.1 shipped DB_VERSION 1.5.3 and
		// the wpss_reports table, but every site already on 1.5.1 saw
		// wpss_version === WPSS_VERSION, returned here, and never created it.
		// Abuse reports then wrote to a table that did not exist.
		//
		// Compared as an autoloaded option rather than by calling
		// SchemaManager::needs_update(), which falls through to a SHOW TABLES
		// probe when the version matches — that is the common case, so asking it
		// here would add a query to every request to catch a once-per-release
		// event. Activator::install() still runs the full check, including
		// missing tables, once we know something is stale.
		$schema_installed = get_option( SchemaManager::VERSION_OPTION, '0.0.0' );
		$schema_is_stale  = version_compare( $schema_installed, SchemaManager::DB_VERSION, '<' );

		// The option comparison above catches a release that bumps DB_VERSION,
		// which is the case that broke reports. It does NOT catch a table that
		// vanished while the version option stayed current — a manual drop, a
		// half-restored backup, a migration that died midway. needs_update()
		// does catch that, by probing for missing tables, but the probe is a
		// SHOW TABLES query and the version-matches case is every normal
		// request, so asking it on the front end would buy a once-in-a-lifetime
		// recovery at the cost of a query on every page view.
		//
		// Admin requests are a small fraction of traffic and already do far more
		// work, so the expensive question is asked only there. A site with a
		// dropped table self-heals the next time an admin loads a page, rather
		// than never.
		if ( ! $schema_is_stale && is_admin() ) {
			$schema_is_stale = ( new SchemaManager() )->needs_update();
		}

		if ( version_compare( $installed_version, WPSS_VERSION, '<' ) || $schema_is_stale ) {
			// DB, roles, settings — safe on plugins_loaded.
			Activator::install();

			// One-time WP-Cron → Action Scheduler migration for installs
			// upgrading from pre-1.1.0. Clears the legacy WP-Cron entries
			// so they don't fire alongside the new AS recurring actions
			// (which Activator::schedule_cron_events() registers below).
			if ( $installed_version && version_compare( $installed_version, '1.1.0', '<' ) ) {
				self::clear_legacy_wpcron_hooks();
			}

			// 1.7.1 split wpss_manage_orders (admin) from wpss_vendor_orders
			// (vendor). create_roles() fixed the roles above; this fixes the
			// per-user grants existing vendors carry. The same release made an
			// active profile row the definition of a vendor, so anyone who was
			// selling without one gets the row rather than the door.
			if ( $installed_version && version_compare( $installed_version, '1.7.1', '<' ) ) {
				Activator::migrate_vendor_user_caps();
				Activator::migrate_existing_sellers();
				Activator::migrate_advanced_standalone_keys();
			}

			// Until 1.7.2 the moderation guards were registered only inside
			// wp-admin, so a vendor publishing over REST slipped past them and
			// the service went live unapproved. Those services sit at
			// post_status=publish with _wpss_moderation_status=pending, which
			// the moderation queue cannot show either - it selects on
			// post_status=pending - so the owner cannot even find them. Pull
			// them back to pending so they re-enter the queue.
			if ( $installed_version && version_compare( $installed_version, '1.7.2', '<' ) ) {
				self::migrate_unapproved_published_services();
			}

			// 1.9.0 stores a buyer request's deadline in UTC through every door; the dates typed
			// before 1.8.0 are still midnight with no zone.
			if ( $installed_version && version_compare( $installed_version, '1.9.0', '<' ) ) {
				\WPSellServices\Database\UtcMigration::repair_request_deadlines();
			}

			// 1.9.1 removed the review Helpful vote: drop its daily sweep and the vote rows it left.
			if ( $installed_version && version_compare( $installed_version, '1.9.1', '<' ) ) {
				self::remove_helpful_votes();
			}

			// Note: the wallet-ledger reconciliation is NOT here. It runs off its
			// own wpss_ledger_reconciled flag at the top of this method, so it
			// cannot be missed by a release that forgets to bump the version.

			// Page creation needs $wp_rewrite — defer to init.
			add_action(
				'init',
				static function () use ( $installed_version ): void {
					Activator::create_pages( '' === (string) $installed_version );

					if ( $installed_version && version_compare( (string) $installed_version, '2.1.1', '<' ) ) {
						( new \WPSellServices\Services\MilestoneService() )->restart_waiting_reviews();
						\WPSellServices\Services\Scheduler::schedule_single( 'wpss_repair_contracts', time(), array( 0 ) );
						// Until 2.1.1 a store that never saved a minimum had none at checkout: keep selling what it sold. Only adds.
						add_option( 'wpss_min_order_amount', 0 );
					}

					// 2.0.0 latched demo payments off on sites whose only orders were pre-2.0.0 sample data, leaving
					// checkout with no payment method (Basecamp 10560538394). 2.0.0 wrote the owner's own 'no', so
					// the repair runs only where those sample rows exist (the sites the bug hit) and the store has
					// never been live by the corrected test. Everywhere else the owner's choice stands.
					if ( $installed_version && version_compare( (string) $installed_version, '2.1.0', '<' ) && 'no' === get_option( 'wpss_demo_payments', '' ) && wpss_has_legacy_demo_orders() && ! wpss_store_is_live() ) {
						delete_option( 'wpss_demo_payments' );
					}
					// Re-run cron scheduling so new hooks shipped in this
					// version get registered without a deactivate / reactivate.
					// Idempotent — Scheduler::has_pending() gates every insert.
					Activator::schedule_cron_events();

					/**
					 * Fires after the plugin has been installed or upgraded.
					 *
					 * @since 1.3.0
					 * @param string $installed_version Previous version (empty on fresh install).
					 * @param string $new_version       Current code version.
					 */
					do_action( 'wpss_updated', $installed_version, WPSS_VERSION );
				},
				5
			);

			// Flush rewrite rules at init:99 — AFTER register_rewrite_rules()
			// registers the dashboard section endpoint and the vendor/order
			// rules at init:5. Flushing earlier (same closure at init:5, which
			// runs before endpoint registration because maybe_run_install() is
			// called before register_rewrite_rules() in boot order) would drop
			// the new /{dashboard}/{section}/ pretty permalink rule on upgrade.
			add_action( 'init', 'flush_rewrite_rules', 99 );

			update_option( 'wpss_version', WPSS_VERSION );
		}
	}

	/**
	 * Clear legacy WP-Cron entries for hooks that now run on Action Scheduler.
	 *
	 * Fires once per site, when upgrading from a pre-1.1.0 install. Skips
	 * the sister call in Activator::schedule_cron_events() because AS's
	 * has_pending() gate would still double-fire against an existing
	 * WP-Cron entry for the same hook name.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private static function clear_legacy_wpcron_hooks(): void {
		$legacy = array(
			'wpss_check_late_orders',
			'wpss_auto_complete_orders',
			'wpss_send_deadline_reminders',
			'wpss_send_requirements_reminders',
			'wpss_check_requirements_timeout',
			'wpss_recalculate_seller_levels',
			'wpss_process_cancellation_timeouts',
			'wpss_process_offline_auto_cancel',
			'wpss_cleanup_expired_requests',
			'wpss_update_vendor_stats',
			'wpss_process_auto_withdrawals',
			'wpss_cron_daily',
			'wpss_audit_log_cleanup',
			'wpss_cleanup_abandoned_tips',
			'wpss_cleanup_abandoned_extensions',
			'wpss_cleanup_abandoned_milestones',
			'wpss_pro_cleanup_exports',
		);

		foreach ( $legacy as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Define REST API hooks.
	 *
	 * @return void
	 */
	private function define_api_hooks(): void {
		$api = new API();
		$this->loader->add_action( 'rest_api_init', $api, 'register_routes' );

		// Wrong method on a known route answers 405 with an Allow header rather
		// than 404. WordPress matches path AND method together, so DELETE on a
		// GET-only route is indistinguishable from a path that does not exist -
		// a client cannot tell "endpoint gone" from "wrong verb", and neither
		// retrying nor re-authenticating helps.
		//
		// Hooked here rather than inside API::init(): that method is never
		// called - this class wires register_routes directly - so everything in
		// it has always been dead code. See the note on API::init() itself;
		// enabling the rest of it is a behaviour change that belongs in its own
		// release, not a quiet side effect of this fix.
		$this->loader->add_filter( 'rest_post_dispatch', $api, 'clarify_method_not_allowed', 10, 3 );

		// One place that guarantees ISO 8601 on every wpss route, so a new endpoint
		// cannot ship a bare MySQL datetime (Time Standard rule 7). It used to be
		// hooked only from the never-called API::init(), so no route was normalised.
		$this->loader->add_filter( 'rest_post_dispatch', $api, 'normalise_response_dates', 10, 3 );

		// Enforce app-token expiry at authentication. Application passwords do
		// not expire on their own, so `expires` on a login response was purely
		// decorative and a stolen token worked forever (Basecamp 10154918753).
		//
		// Registered here, not on rest_api_init: authentication runs before
		// that fires, so a hook added there would never see the request it is
		// supposed to reject.
		$token_guard = new \WPSellServices\API\AppTokenGuard();

		$this->loader->add_action(
			'wp_authenticate_application_password_errors',
			$token_guard,
			'reject_expired_token',
			10,
			4
		);

		// A dead token must not block the route that replaces it. WordPress
		// 401s the WHOLE request on a failed application password, so
		// POST /auth/login with a stale token in the header never reaches the
		// handler - and a mobile client that attaches its stored token to every
		// request can never sign in again. Late priority so this runs after
		// core has had its say.
		$this->loader->add_filter(
			'rest_authentication_errors',
			$token_guard,
			'allow_anonymous_auth_routes',
			100,
			1
		);
	}

	/**
	 * Register custom post types and taxonomies.
	 *
	 * @return void
	 */
	private function register_post_types(): void {
		// Register taxonomies first (before post types).
		$service_category = new ServiceCategoryTaxonomy();
		$service_category->init();

		$service_tag = new ServiceTagTaxonomy();
		$service_tag->init();

		// Register post types.
		$service_post_type = new ServicePostType();
		$service_post_type->init();

		$buyer_request_post_type = new BuyerRequestPostType();
		$buyer_request_post_type->init();
	}

	/**
	 * Register rewrite rules for vendor profiles and service orders.
	 *
	 * Must run in ALL contexts (admin + frontend) so rules
	 * are captured when flushed from the admin permalink page.
	 *
	 * @return void
	 */
	private function register_rewrite_rules(): void {
		add_action(
			'init',
			function (): void {
				/**
				 * Filter the vendor profile URL slug.
				 *
				 * @since 1.3.0
				 * @param string $slug Default vendor slug.
				 */
				$vendor_slug = apply_filters( 'wpss_vendor_slug', 'provider' );

				/**
				 * Filter the service order URL slug.
				 *
				 * @since 1.3.0
				 * @param string $slug Default service-order slug.
				 */
				$order_slug = apply_filters( 'wpss_service_order_slug', 'service-order' );

				// Vendor profile: /{vendor slug}/{username}/ is the vendors page with the vendor named
				// (page_id + query var, like the dashboard sections below), so themes and SEO plugins read a real page.
				$vendors_page = (int) wpss_get_vendors_page_id();
				$vendor_regex = '^' . $vendor_slug . '/([^/]+)/?$';
				$vendor_query = $vendors_page
					? 'index.php?page_id=' . $vendors_page . '&wpss_vendor=$matches[1]'
					: 'index.php?wpss_vendor=$matches[1]';
				add_rewrite_rule( $vendor_regex, $vendor_query, 'top' );

				// Service order with action: /service-order/{id}/{action}/.
				add_rewrite_rule(
					'^' . $order_slug . '/([0-9]+)/([^/]+)/?$',
					'index.php?wpss_service_order=$matches[1]&wpss_order_action=$matches[2]',
					'top'
				);

				// Service order view: /service-order/{id}/.
				add_rewrite_rule(
					'^' . $order_slug . '/([0-9]+)/?$',
					'index.php?wpss_service_order=$matches[1]',
					'top'
				);

				// Dashboard section: /{dashboard-page-path}/{section}/.
				//
				// add_rewrite_endpoint() is deliberately NOT used here: it
				// produces /{dashboard}/wpss_section/{section}/ (the endpoint
				// name leaks into the path), which 404s every section because
				// internal links emit the clean /{dashboard}/{section}/ shape.
				//
				// Instead, anchor an explicit rule to the live dashboard page
				// path so the clean URL resolves to the dashboard page with
				// `wpss_section` populated as a query var. Reading the path from
				// the live page slug keeps the rule correct when the dashboard
				// page slug (or its parent) changes. The query-arg form
				// (?section=services) keeps working as a 301 fallback.
				$this->register_dashboard_section_rule();

				// Payment callback: /wpss-payment/{gateway}/callback/. Registered on every
				// rail, because orders already paid through our gateways still receive
				// refund, dispute and capture webhooks after a switch to a shop plugin.
				$callback_regex = '^wpss-payment/([^/]+)/callback/?$';
				add_rewrite_rule( $callback_regex, 'index.php?wpss_payment_callback=1&wpss_gateway=$matches[1]', 'top' );

				// Sites upgraded from a rail that never registered the callback rule, or whose vendors page changed,
				// get the rules rebuilt without a Permalinks save.
				$live_rules = get_option( 'rewrite_rules' );
				$stale      = ! isset( $live_rules[ $callback_regex ] ) || ( $live_rules[ $vendor_regex ] ?? '' ) !== $vendor_query;
				if ( is_array( $live_rules ) && $stale && get_option( 'permalink_structure' ) ) {
					add_action(
						'wp_loaded',
						static function (): void {
							flush_rewrite_rules( false );
						}
					);
				}
			},
			5
		);

		// Register query vars in all contexts.
		add_filter(
			'query_vars',
			function ( array $vars ): array {
				$vars[] = 'wpss_vendor';
				$vars[] = 'wpss_service_order';
				$vars[] = 'wpss_order_action';
				$vars[] = 'wpss_section';
				$vars[] = 'wpss_order_id';
				$vars[] = 'wpss_pay_order';
				$vars[] = 'wpss_payment_callback';
				$vars[] = 'wpss_gateway';
				return $vars;
			}
		);

		// A route on a host page that is also the front page (/provider/x/, /dashboard/orders/): core sends
		// ?page_id=<front page> to / (wp-includes/canonical.php), which would drop the route.
		add_filter(
			'redirect_canonical',
			static function ( $url ) {
				$on_route = get_query_var( 'wpss_vendor' ) || get_query_var( 'wpss_service_id' ) || get_query_var( 'wpss_section' ) || get_query_var( 'wpss_pay_order' );
				return ( $on_route && is_front_page() ) ? false : $url;
			}
		);

		// The archive filter form on a services page that is ALSO the static
		// front page must not knock the request over to the blog.
		add_filter( 'request', array( $this, 'drop_front_page_filter_vars' ) );

		// Validate + canonicalize the requested dashboard section (aliases,
		// unknown-slug fallback, legacy ?section= -> pretty endpoint).
		add_action( 'template_redirect', array( $this, 'redirect_legacy_section_url' ) );

		// Legacy ?order_id= / ?pay_order= → pretty paths.
		add_action( 'template_redirect', array( $this, 'redirect_legacy_order_urls' ), 5 );

		// Send the standalone cart/checkout pages to the active rail's own
		// pages before ANY output is produced.
		add_action( 'template_redirect', array( $this, 'redirect_dormant_store_pages' ), 1 );
		add_action( 'template_redirect', array( $this, 'redirect_legacy_vendor_slug' ), 1 );
		add_action( 'template_redirect', array( $this, 'dispatch_payment_callback' ), 0 );

		// Order files are never linked directly, so this is the only way to read
		// one. Logged-in only: no nopriv twin.
		add_action( 'admin_post_wpss_order_file', 'wpss_serve_order_file' );

		// Keep those dormant pages out of search results and the sitemap.
		add_filter( 'wp_robots', array( $this, 'filter_dormant_store_page_robots' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'exclude_dormant_store_pages_from_sitemap' ), 10, 2 );

		// Proposal counts for any list of buyer requests, in one query per list.
		// Per-request only: a persistent object cache would show stale counts.
		wp_cache_add_non_persistent_groups( \WPSellServices\Services\BuyerRequestService::PROPOSAL_COUNT_GROUP );
		add_filter( 'the_posts', array( \WPSellServices\Services\BuyerRequestService::class, 'prime_proposal_counts_for_posts' ) );

		// Flush rewrite rules once after activation (consumes transient set by Activator).
		add_action(
			'init',
			function (): void {
				if ( get_transient( 'wpss_flush_rewrite_rules' ) ) {
					delete_transient( 'wpss_flush_rewrite_rules' );
					flush_rewrite_rules();
				}
			},
			99
		);
	}

	/**
	 * Register the dashboard section rewrite rule, anchored to the live page path.
	 *
	 * Resolves the dashboard WP page's path (relative to home, accounting for
	 * any parent-page nesting) and registers a rule of the form
	 * `^{path}/([^/]+)/?$` → `index.php?page_id={id}&wpss_section=$matches[1]`.
	 *
	 * Routing by `page_id` (not `pagename`) sidesteps the front-page slug
	 * collision: when the dashboard is the front page, WordPress canonical-
	 * redirects `/dashboard/...` to `/`, but a `page_id` query var resolves the
	 * page directly without triggering that redirect.
	 *
	 * Bails when no dashboard page is mapped yet (e.g. before activation seeds
	 * the pages) — the `?section=` query-arg form remains the canonical URL
	 * until a page exists.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	private function register_dashboard_section_rule(): void {
		$dashboard_id = wpss_get_page_id( 'dashboard' );

		// Legacy fallback so sites mapped via the older single option still work.
		if ( ! $dashboard_id ) {
			$dashboard_id = (int) get_option( 'wpss_dashboard_page' );
		}

		if ( ! $dashboard_id ) {
			return;
		}

		// get_page_uri() returns the full nested slug path (parent/child/...)
		// without a leading or trailing slash, e.g. "account/dashboard".
		$page_path = get_page_uri( $dashboard_id );
		if ( ! is_string( $page_path ) || '' === $page_path ) {
			return;
		}

		// Trim slashes and escape regex metacharacters in the path segments
		// (slashes between segments are intentional and must NOT be escaped).
		$page_path = trim( $page_path, '/' );
		$segments  = array_map( 'preg_quote', explode( '/', $page_path ) );
		$path_re   = implode( '/', $segments );

		// More-specific order rules first so /dashboard/orders/3407/requirements/
		// is not swallowed by the bare /dashboard/{section}/ rule.
		$order_action_regex = '^' . $path_re . '/(orders|sales)/([0-9]+)/([^/]+)/?$';
		$order_regex        = '^' . $path_re . '/(orders|sales)/([0-9]+)/?$';
		$rule_regex         = '^' . $path_re . '/([^/]+)/?$';

		add_rewrite_rule(
			$order_action_regex,
			'index.php?page_id=' . $dashboard_id . '&wpss_section=$matches[1]&wpss_order_id=$matches[2]&wpss_order_action=$matches[3]',
			'top'
		);

		add_rewrite_rule(
			$order_regex,
			'index.php?page_id=' . $dashboard_id . '&wpss_section=$matches[1]&wpss_order_id=$matches[2]',
			'top'
		);

		add_rewrite_rule(
			$rule_regex,
			'index.php?page_id=' . $dashboard_id . '&wpss_section=$matches[1]',
			'top'
		);

		// Self-healing flush: a registered rule is invisible to WordPress
		// until the rules option is regenerated. The upgrade-path flush only
		// fires on a version change, which misses same-version deploys (and
		// any plugin/user action that rebuilt the option without our rule -
		// the rule itself re-registers on every request, so a flush here is
		// always safe). Flush once whenever the live option lacks our rule.
		$live_rules  = get_option( 'rewrite_rules' );
		$needs_flush = ! is_array( $live_rules )
			|| ! isset( $live_rules[ $rule_regex ] )
			|| ! isset( $live_rules[ $order_regex ] )
			|| ! isset( $live_rules[ $order_action_regex ] );

		if ( $needs_flush ) {
			add_action(
				'wp_loaded',
				static function (): void {
					flush_rewrite_rules( false );
				}
			);
		}
	}

	/**
	 * Validate and canonicalise the dashboard section a URL is asking for.
	 *
	 * Runs on the dashboard page for BOTH URL shapes — the pretty endpoint
	 * (`/dashboard/{section}/`, matched into the `wpss_section` query var) and
	 * the legacy `?section=` query arg — and does three things:
	 *
	 * 1. Maps a label-derived guess onto the slug it means. The nav item for
	 *    `orders` is labelled "My Orders", so `?section=my-orders` is what
	 *    people type; nothing in the product has ever EMITTED that slug, and
	 *    the dashboard used to answer it with a dead "Section Not Available"
	 *    card. Worse, this method used to 301 it to `/dashboard/my-orders/`,
	 *    blessing a broken address as canonical.
	 * 2. Sends an unrecognised slug to the dashboard's default landing section
	 *    (302 — it is a correction, not a permanent address) instead of
	 *    rendering a dead end or canonicalising it.
	 * 3. 301s the legacy query-arg form to the pretty endpoint when permalinks
	 *    are pretty, preserving every sibling query arg (order_id, action,
	 *    conversation_id, ...) — the original job of this method.
	 *
	 * A slug that IS known but has no template here (Analytics on a Free-only
	 * site) is deliberately left alone so the renderer can explain the gap.
	 *
	 * @since 1.2.0
	 * @since 1.6.0 Validates and aliases the slug instead of trusting it.
	 *
	 * @return void
	 */
	public function redirect_legacy_section_url(): void {
		if ( ! wpss_is_page( 'dashboard' ) ) {
			return;
		}

		$requested   = (string) get_query_var( 'wpss_section', '' );
		$from_getarg = false;

		if ( '' === $requested ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only canonicalization of a public URL.
			if ( ! isset( $_GET['section'] ) ) {
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only canonicalization of a public URL.
			$requested   = sanitize_key( wp_unslash( $_GET['section'] ) );
			$from_getarg = true;
		}

		$requested = sanitize_key( (string) $requested );

		if ( '' === $requested ) {
			return;
		}

		$canonical = wpss_normalize_dashboard_section( $requested );

		// Unrecognised slug: correct it to the dashboard landing section. Query
		// args are dropped on purpose — they belonged to a section that does
		// not exist, so carrying them forward would only re-target the mistake.
		if ( '' === $canonical ) {
			$fallback = wpss_get_dashboard_url();

			if ( '' === $fallback ) {
				return;
			}

			wp_safe_redirect( $fallback, 302 );
			exit;
		}

		// The legacy query-arg form is only worth canonicalising when pretty
		// permalinks are on; on "plain" permalinks it IS the canonical shape.
		$needs_pretty = $from_getarg && (bool) get_option( 'permalink_structure' );

		if ( ! $needs_pretty && $canonical === $requested ) {
			return;
		}

		$target = wpss_get_dashboard_url( $canonical );
		if ( '' === $target ) {
			return;
		}

		// Carry over sibling query args, minus `section`. Order detail args are
		// lifted into the pretty path instead of staying as ?order_id=.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only canonicalization of a public URL.
		$extra = array_diff_key( wp_unslash( $_GET ), array( 'section' => true ) );

		$order_id = isset( $extra['order_id'] ) ? absint( $extra['order_id'] ) : 0;
		$action   = isset( $extra['action'] ) ? sanitize_key( (string) $extra['action'] ) : '';
		unset( $extra['order_id'], $extra['action'] );

		if ( $order_id > 0 && in_array( $canonical, array( 'orders', 'sales' ), true ) ) {
			$target = wpss_append_dashboard_order( $target, $order_id, $action );
		}

		if ( ! empty( $extra ) ) {
			$target = add_query_arg( array_map( 'sanitize_text_field', $extra ), $target );
		}

		wp_safe_redirect( $target, 301 );
		exit;
	}

	/**
	 * 301 legacy query-arg order URLs onto pretty dashboard / checkout paths.
	 *
	 * - `/{dashboard}/?order_id=N` → `/{dashboard}/orders/N/`
	 * - `/{dashboard}/orders/?order_id=N` → `/{dashboard}/orders/N/`
	 * - `/{checkout}/?pay_order=N` → `/{checkout}/pay/N/`
	 *
	 * Plain permalink sites keep the query form as canonical.
	 *
	 * @since 1.7.0
	 *
	 * @return void
	 */
	public function redirect_legacy_order_urls(): void {
		if ( ! get_option( 'permalink_structure' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only canonicalization.
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only canonicalization.
		$pay_order = isset( $_GET['pay_order'] ) ? absint( wp_unslash( $_GET['pay_order'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only canonicalization.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';

		// Already on a pretty order path — nothing to do.
		if ( (int) get_query_var( 'wpss_order_id', 0 ) > 0 || (int) get_query_var( 'wpss_pay_order', 0 ) > 0 ) {
			return;
		}

		if ( $pay_order > 0 && wpss_is_page( 'checkout' ) ) {
			$target = wpss_get_pay_order_url( $pay_order );
			if ( $target && false === strpos( $target, 'pay_order=' ) ) {
				wp_safe_redirect( $target, 301 );
				exit;
			}
		}

		if ( $order_id <= 0 || ! wpss_is_page( 'dashboard' ) ) {
			return;
		}

		$section = (string) get_query_var( 'wpss_section', '' );
		if ( '' === $section ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only canonicalization.
			$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		}

		$normalized = wpss_normalize_dashboard_section( $section );
		if ( '' !== $normalized ) {
			$section = $normalized;
		}

		if ( ! in_array( $section, array( 'orders', 'sales' ), true ) ) {
			$section = 'orders';
		}

		$target = ( 'requirements' === $action )
			? wpss_get_order_requirements_url( $order_id )
			: wpss_get_order_url( $order_id, $section );

		if ( ! $target || false !== strpos( $target, 'order_id=' ) ) {
			return;
		}

		// Preserve unrelated query args (utm_*, etc.).
		$extra = array_diff_key(
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only canonicalization.
			wp_unslash( $_GET ),
			array(
				'order_id' => true,
				'action'   => true,
				'section'  => true,
			)
		);
		if ( ! empty( $extra ) ) {
			$target = add_query_arg( array_map( 'sanitize_text_field', $extra ), $target );
		}

		wp_safe_redirect( $target, 301 );
		exit;
	}

	/**
	 * Memoised dormant page IDs for this request.
	 *
	 * @var array<string, int>|null
	 */
	private ?array $dormant_page_ids = null;

	/**
	 * WPSS pages that are published but have nothing behind them.
	 *
	 * Two separate causes, one treatment:
	 *
	 * 1. **Cart / checkout on a non-standalone rail.** The installer seeds
	 *    `/service-cart/` and `/service-checkout/` for the standalone rail and
	 *    NEVER removes them, so on a site running WooCommerce (or EDD, or any
	 *    other adapter) those two sit published with nothing behind them.
	 *
	 * 2. **The legacy `/create-service/` page.** `create_service` is a VIRTUAL
	 *    route — the dashboard renders it, and it is deliberately absent from
	 *    `wpss_get_page_definitions()`, so no current install creates a page for
	 *    it. Installs that upgraded from a version which DID create one are left
	 *    with a published, empty, unmapped page that renders no wizard and is
	 *    reachable by anyone (Basecamp 10208199338). Same shape as the orphan
	 *    `cart-N` pages.
	 *
	 * None of them may be unpublished — old bookmarks, emailed `?pay_order=N`
	 * links and the pages' own IDs still have to resolve — so they are
	 * redirected, de-indexed and dropped from the sitemap instead.
	 *
	 * A page an owner has deliberately MAPPED in Settings → Pages is never
	 * treated as dormant: that is them telling us it is in use.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, int> Page key (`cart`/`checkout`/`create_service`) => page ID.
	 */
	private function get_dormant_page_ids(): array {
		if ( null !== $this->dormant_page_ids ) {
			return $this->dormant_page_ids;
		}

		$ids     = array();
		$adapter = wpss_get_active_adapter();

		// Cause 1 — only when another rail owns payment.
		if ( $adapter && 'standalone' !== $adapter->get_id() ) {
			foreach ( array( 'cart', 'checkout' ) as $key ) {
				$page_id = wpss_get_page_id( $key );

				if ( $page_id > 0 ) {
					$ids[ $key ] = $page_id;
				}
			}
		}

		// Cause 2 — always, on every rail: the route is virtual regardless.
		$legacy_create = $this->find_legacy_create_service_page();

		if ( $legacy_create > 0 ) {
			$ids['create_service'] = $legacy_create;
		}

		$this->dormant_page_ids = $ids;

		return $ids;
	}

	/**
	 * Find a leftover published page sitting on the virtual `create-service` slug.
	 *
	 * Returns 0 when there is none, or when the page an owner has mapped in
	 * Settings → Pages happens to live there — a mapped page is in use by
	 * definition and must be left alone.
	 *
	 * @since 1.6.0
	 *
	 * @return int Page ID, or 0.
	 */
	private function find_legacy_create_service_page(): int {
		$slug = wpss_get_default_page_slugs()['create_service'] ?? '';

		if ( '' === $slug ) {
			return 0;
		}

		$page = get_page_by_path( $slug );

		if ( ! $page || 'publish' !== $page->post_status ) {
			return 0;
		}

		$mapped = array_map( 'intval', array_values( (array) get_option( 'wpss_pages', array() ) ) );

		return in_array( (int) $page->ID, $mapped, true ) ? 0 : (int) $page->ID;
	}

	/**
	 * Send either become-vendor spelling to whichever page this site actually has.
	 *
	 * The registry used to create `become-vendor` while shipped installs carry
	 * `become-a-vendor`, so which URL 404'd depended on when the site was
	 * installed - and the one a member would guess was as likely to fail as not
	 * (Basecamp 10235849842). Rather than pick a winner and strand the other
	 * half of installs, both spellings resolve to the mapped page.
	 *
	 * Only fires on a 404, so a site that legitimately has a page at either slug
	 * is never touched.
	 *
	 * @since 1.7.0
	 *
	 * @return void
	 */
	public function redirect_legacy_vendor_slug(): void {
		if ( is_admin() || wp_doing_ajax() || ! is_404() ) {
			return;
		}

		$path = trim( (string) wp_parse_url( add_query_arg( array() ), PHP_URL_PATH ), '/' );

		if ( ! in_array( $path, array( 'become-vendor', 'become-a-vendor' ), true ) ) {
			return;
		}

		$target = wpss_get_page_url( 'become_vendor' );

		if ( ! $target || untrailingslashit( $target ) === untrailingslashit( home_url( $path ) ) ) {
			return;
		}

		wp_safe_redirect( $target, 301 );
		exit;
	}

	/**
	 * Keep the services archive filters off the main query on the front page.
	 *
	 * WooCommerce registers `min_price` / `max_price` as public query vars and
	 * core registers `search`. WP_Query treats ANY public var in the query
	 * string - even an empty one - as "not the static front page" and renders
	 * the blog instead. When the mapped services page is the front page the
	 * archive filter form emits exactly those keys (the browser sends the empty
	 * ones too), so submitting it showed the blog. The archive view reads every
	 * filter from $_GET; the main query never needs them, so they are dropped
	 * here - only when the services page is the front page and the request is
	 * otherwise the front page, so WooCommerce's own price filter is untouched.
	 *
	 * @param array<string,mixed> $query_vars Parsed public query vars.
	 * @return array<string,mixed>
	 */
	public function drop_front_page_filter_vars( array $query_vars ): array {
		$filters = array( 'search', 'min_price', 'max_price' );
		$front   = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;

		if ( $front <= 0 || wpss_get_page_id( 'services_page' ) !== $front ) {
			return $query_vars;
		}

		// Anything else in the query (a real page, a search, a feed) is not the
		// front page - WP_Query's own allow-list, kept in sync with it.
		if ( array_diff( array_keys( $query_vars ), $filters, array( 'preview', 'page', 'paged', 'cpage' ) ) ) {
			return $query_vars;
		}

		return array_diff_key( $query_vars, array_flip( $filters ) );
	}

	/**
	 * Hand a payment provider's webhook to its gateway, on every rail.
	 *
	 * A gateway hooks `wpss_payment_callback_{id}` and answers the request itself. When
	 * nothing listens (the gateway's plugin is gone, or an unknown id) the answer is 503,
	 * so the provider retries later; an empty 200 would tell it the event was handled.
	 *
	 * @since 1.9.4 Moved here from StandaloneAdapter, which runs only on the standalone rail.
	 * @return void
	 */
	public function dispatch_payment_callback(): void {
		if ( ! get_query_var( 'wpss_payment_callback' ) ) {
			return;
		}

		$gateway_id = sanitize_key( (string) get_query_var( 'wpss_gateway' ) );

		/**
		 * Fires when a payment callback is received.
		 *
		 * @param string $gateway_id Gateway ID.
		 */
		do_action( 'wpss_payment_callback', $gateway_id );

		if ( '' === $gateway_id || ! has_action( "wpss_payment_callback_{$gateway_id}" ) ) {
			status_header( 503 );
			header( 'Retry-After: 3600' );
			exit;
		}

		do_action( "wpss_payment_callback_{$gateway_id}" );
		exit;
	}

	/**
	 * Redirect the dormant standalone cart/checkout pages to the active rail.
	 *
	 * The guard used to live inside the `[wpss_cart]` / `[wpss_checkout]`
	 * shortcodes, which run during `the_content` — by then the theme has
	 * already emitted the whole document head and half the page (~34KB on the
	 * default theme), so the redirect only ever worked because PHP's output
	 * buffering happened to be on. With `output_buffering = Off` the header is
	 * refused and the visitor gets a truncated page instead of the cart. Doing
	 * it on `template_redirect` is the correct seam: nothing has been sent yet.
	 *
	 * The shortcodes themselves only link to the store: the editor and REST render
	 * them too, and must never be redirected.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function redirect_dormant_store_pages(): void {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}

		$dormant = $this->get_dormant_page_ids();

		if ( empty( $dormant ) ) {
			return;
		}

		$current = get_queried_object_id();

		if ( ! $current || ! in_array( $current, $dormant, true ) ) {
			return;
		}

		$key = (string) array_search( $current, $dormant, true );

		if ( 'create_service' === $key ) {
			// The wizard lives on the dashboard's create section — the virtual
			// route this leftover page was named after. Sending the visitor there
			// is what the page was always meant to do; it just never carried
			// anything (Basecamp 10208199338).
			$target = wpss_get_create_service_url();
		} elseif ( 'cart' === $key ) {
			$target = wpss_get_cart_url();
		} else {
			// `?pay_order=N` is how a buyer pays ONE order: every Pay button and
			// emailed link on a store rail lands here. This click is where the
			// rail creates its store order (wpss_ensure_pay_order), so the
			// buyer lands on that order's real payment page instead of a
			// generic (empty) checkout.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect of a public link.
			$pay_order = isset( $_GET['pay_order'] ) ? absint( wp_unslash( $_GET['pay_order'] ) ) : 0;

			$target = ( $pay_order > 0 )
				? wpss_ensure_pay_order( $pay_order )
				: wpss_get_checkout_base_url();
		}

		if ( '' === $target ) {
			return;
		}

		// A rail that resolves back to this very page (misconfiguration, or an
		// owner who mapped the WPSS page as the rail's own) must not loop.
		if ( (int) url_to_postid( $target ) === $current ) {
			return;
		}

		wp_safe_redirect( $target, 302 );
		exit;
	}

	/**
	 * Keep the dormant cart/checkout pages out of search engines.
	 *
	 * They 302 to the live rail, but a page that redirects is still a page a
	 * crawler can be pointed at, and they were sitting in the WP core sitemap
	 * next to WooCommerce's real cart and checkout.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $robots Robots directives.
	 * @return array<string, mixed>
	 */
	public function filter_dormant_store_page_robots( array $robots ): array {
		$dormant = $this->get_dormant_page_ids();

		if ( empty( $dormant ) ) {
			return $robots;
		}

		$current = get_queried_object_id();

		if ( $current && in_array( $current, $dormant, true ) ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}

		return $robots;
	}

	/**
	 * Drop the dormant cart/checkout pages from the WP core sitemap.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $args      Query args.
	 * @param string               $post_type Post type being listed.
	 * @return array<string, mixed>
	 */
	public function exclude_dormant_store_pages_from_sitemap( array $args, string $post_type ): array {
		if ( 'page' !== $post_type ) {
			return $args;
		}

		$dormant = $this->get_dormant_page_ids();

		if ( empty( $dormant ) ) {
			return $args;
		}

		$existing = isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array();

		$args['post__not_in'] = array_values( array_unique( array_merge( $existing, array_values( $dormant ) ) ) );

		return $args;
	}

	/**
	 * Define notification event hooks.
	 *
	 * @return void
	 */
	private function define_notification_hooks(): void {
		// Record presence, so "is this person online" can ever be true.
		//
		// VendorService::update_last_active() has always existed and was never
		// hooked to anything, so `_wpss_last_active` was never written. Every
		// reader of it therefore answered "offline" for everybody: the
		// skip-the-email-when-they-are-here behaviour could not fire, and the
		// SellerCard online dot could not light. A store with no writer.
		//
		// Throttled to one write per 5 minutes per user. The readers use a
		// 15-minute window, so 5 minutes is precise enough while keeping this
		// off the hot path -- an unthrottled usermeta write on every page load
		// is exactly the kind of per-request cost this codebase has been
		// removing elsewhere.
		$this->loader->add_action(
			'init',
			static function (): void {
				$user_id = get_current_user_id();

				if ( ! $user_id ) {
					return;
				}

				$last = get_user_meta( $user_id, '_wpss_last_active', true );

				if ( $last && ( time() - (int) strtotime( (string) $last ) ) < 5 * MINUTE_IN_SECONDS ) {
					return;
				}

				update_user_meta( $user_id, '_wpss_last_active', current_time( 'mysql', true ) );
			}
		);

		$notification_service = new NotificationService();
		// Sub-order email dispatcher shared by every milestone / extension /
		// tip listener below — declared up front so closures further down
		// can capture it via use().
		$email_service = new \WPSellServices\Services\EmailService();

		// Order status change notifications.
		$this->loader->add_action(
			'wpss_order_status_changed',
			function ( int $order_id, string $new_status, string $old_status ) use ( $notification_service ): void {
				$notification_service->notify_order_status( $order_id, $new_status, $old_status );
			},
			null,
			10,
			3
		);

		// Message sent notification.
		$this->loader->add_action(
			'wpss_message_sent',
			function ( $message, $conversation ) use ( $notification_service ): void {
				// Deliveries and revision requests ring their own bell (order status, milestone hooks).
				if ( $message instanceof \WPSellServices\Models\Message && ! $message->is_chat() ) {
					return;
				}

				/**
				 * Filter whether a sent message notifies the other participants.
				 *
				 * Return false when the caller already told them, as the vendor
				 * contact form does with its branded email.
				 *
				 * @since 1.9.3
				 *
				 * @param bool                          $notify       Whether to notify.
				 * @param \WPSellServices\Models\Message $message      The message.
				 * @param object                        $conversation The conversation.
				 */
				if ( ! apply_filters( 'wpss_notify_message_participants', true, $message, $conversation ) ) {
					return;
				}

				// Notify other participants.
				foreach ( $conversation->participants as $participant_id ) {
					if ( $participant_id !== $message->sender_id ) {
						$notification_service->notify_new_message(
							$conversation->id,
							$message->sender_id,
							$participant_id,
							$message->content ?? '' // Include actual message content.
						);
					}
				}
			},
			null,
			10,
			2
		);

		// Vendor registration notification.
		$this->loader->add_action(
			'wpss_vendor_registered',
			function ( int $user_id, array $profile_data ) use ( $notification_service ): void {
				$notification_service->notify_vendor_registered( $user_id, $profile_data );
			},
			null,
			10,
			2
		);

		// Vendor status update notifications (approval/rejection).
		$this->loader->add_action(
			'wpss_vendor_status_updated',
			function ( int $vendor_id, string $status, ?string $from = null, string $reason = '' ) use ( $notification_service ): void {
				if ( 'active' === $status ) {
					// A suspended vendor coming back is reactivated, not newly approved: the wording must not say they applied.
					$notification_service->notify_vendor_approved( $vendor_id, 'suspended' === $from );
				} elseif ( 'rejected' === $status ) {
					$notification_service->notify_vendor_rejected( $vendor_id, $reason );
				} elseif ( 'suspended' === $status ) {
					$notification_service->notify_vendor_suspended( $vendor_id, $reason );
				}
			},
			null,
			10,
			4
		);

		// Proposal notifications.
		//
		// EmailService has listened to these three events since 1.0.0, so the
		// buyer got an email when a seller proposed — but no in-app row was
		// ever written, and the marketplace dashboard is where buyers actually
		// live. Notification::TYPE_PROPOSAL_RECEIVED existed with an icon and a
		// label the whole time; nothing produced one.
		$this->loader->add_action(
			'wpss_proposal_submitted',
			function ( int $proposal_id, int $request_id, int $vendor_id, array $proposal_data ) use ( $notification_service ): void {
				$request = get_post( $request_id );

				if ( ! $request ) {
					return;
				}

				$buyer_id = (int) $request->post_author;

				// A seller proposing on their own request has nobody to tell.
				if ( ! $buyer_id || $buyer_id === $vendor_id ) {
					return;
				}

				$notification_service->send(
					$buyer_id,
					'proposal_received',
					array(
						'proposal_id'   => $proposal_id,
						'request_id'    => $request_id,
						'request_title' => $request->post_title,
						'vendor_id'     => $vendor_id,
						// ProposalService::submit() passes its insert row to this
						// hook, so the price key is `proposed_price`.
						'bid_amount'    => $proposal_data['proposed_price'] ?? 0,
						// A private offer is answered in its conversation.
						'action_url'    => wpss_private_offer_url( $request_id ) ?: get_permalink( $request_id ),
					)
				);
			},
			null,
			10,
			4
		);

		$this->loader->add_action(
			'wpss_proposal_rejected',
			function ( int $proposal_id, $proposal, string $reason = '' ) use ( $notification_service ): void {
				$vendor_id = (int) ( $proposal->vendor_id ?? 0 );

				if ( ! $vendor_id ) {
					return;
				}

				$request_id = (int) ( $proposal->request_id ?? 0 );
				$request    = $request_id ? get_post( $request_id ) : null;

				$notification_service->send(
					$vendor_id,
					'proposal_rejected',
					array(
						'proposal_id'   => $proposal_id,
						'request_id'    => $request_id,
						'request_title' => $request ? $request->post_title : '',
						'reason'        => $reason,
						'not_selected'  => ! empty( $proposal->wpss_not_selected ),
						'action_url'    => wpss_private_offer_url( $request_id ) ?: ( $request_id ? get_permalink( $request_id ) : '' ),
					)
				);
			},
			null,
			10,
			3
		);

		// Tell the seller about a review once it is live. A review held for
		// moderation tells nobody; approving it from the queue does.
		$tell_vendor_of_review = function ( int $review_id ) use ( $notification_service, $email_service ): void {
			global $wpdb;
			$review = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}wpss_reviews WHERE id = %d",
					$review_id
				)
			);
			if ( ! $review || \WPSellServices\Models\Review::STATUS_APPROVED !== $review->status ) {
				return;
			}

			$notification_service->notify_review_received( $review_id, (int) $review->order_id );

			$buyer_name = \WPSellServices\Models\Review::resolve_reviewer_name( (int) $review->customer_id, $review->reviewer_name ?? null );

			$email_service->send_review_received(
				$review_id,
				(int) $review->vendor_id,
				(int) $review->rating,
				(string) ( $review->review ?? '' ),
				$buyer_name,
				(int) $review->service_id
			);
		};
		$this->loader->add_action( 'wpss_review_created', $tell_vendor_of_review, null, 10, 1 );
		$this->loader->add_action(
			'wpss_review_moderated',
			function ( int $review_id, string $new_status ) use ( $tell_vendor_of_review ): void {
				if ( \WPSellServices\Models\Review::STATUS_APPROVED === $new_status ) {
					$tell_vendor_of_review( $review_id );
				}
			},
			null,
			10,
			2
		);

		// Vendor replied to a review: tell the reviewer. Guest reviews
		// (customer_id 0) have nobody to tell.
		$this->loader->add_action(
			'wpss_review_reply_created',
			function ( int $review_id ) use ( $notification_service ): void {
				global $wpdb;
				$review = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpss_reviews WHERE id = %d", $review_id )
				);
				if ( ! $review || (int) $review->customer_id <= 0 ) {
					return;
				}
				$vendor  = get_user_by( 'id', (int) $review->vendor_id );
				$service = get_post( (int) $review->service_id );
				$notification_service->send(
					(int) $review->customer_id,
					'review_reply',
					array(
						'review_id'     => $review_id,
						'order_id'      => (int) $review->order_id,
						'service_id'    => (int) $review->service_id,
						'vendor_id'     => (int) $review->vendor_id,
						'vendor_name'   => $vendor ? $vendor->display_name : '',
						'service_title' => $service ? $service->post_title : '',
						'reply'         => (string) ( $review->vendor_reply ?? '' ),
						'action_url'    => $service ? (string) get_permalink( $service ) : '',
					)
				);
			},
			null,
			10,
			1
		);

		// A buyer request reached its closing date.
		$this->loader->add_action(
			'wpss_buyer_request_status_changed',
			function ( int $request_id, string $status ) use ( $notification_service ): void {
				if ( \WPSellServices\Services\BuyerRequestService::STATUS_EXPIRED !== $status ) {
					return;
				}
				$request = get_post( $request_id );
				if ( ! $request || (int) $request->post_author <= 0 ) {
					return;
				}
				$notification_service->send(
					(int) $request->post_author,
					'request_expired',
					array(
						'request_id'    => $request_id,
						'request_title' => $request->post_title,
						'action_url'    => (string) get_permalink( $request ),
					)
				);
			},
			null,
			10,
			2
		);

		// Service moderation decisions. Three surfaces fire these actions
		// (ModerationService, the admin moderation page, the REST controller);
		// the vendor is told from here, once, whichever one it was.
		$this->loader->add_action(
			'wpss_service_pending_moderation',
			static function ( int $service_id ): void {
				( new \WPSellServices\Services\ModerationService() )->notify_pending( $service_id );
			},
			null,
			10,
			1
		);
		$this->loader->add_action(
			'wpss_service_approved',
			static function ( int $service_id ): void {
				( new \WPSellServices\Services\ModerationService() )->notify_approved( $service_id );
			},
			null,
			10,
			1
		);
		$this->loader->add_action(
			'wpss_service_rejected',
			static function ( int $service_id, string $reason = '' ): void {
				( new \WPSellServices\Services\ModerationService() )->notify_rejected( $service_id, $reason );
			},
			null,
			10,
			2
		);

		// Dispute resolved notification.
		$this->loader->add_action(
			'wpss_dispute_resolved',
			function ( int $dispute_id, string $resolution, $dispute, float $refund_amount ) use ( $notification_service ): void {
				$notification_service->notify_dispute_resolved( $dispute_id, $resolution, $dispute, $refund_amount );
			},
			null,
			10,
			4
		);

		// The owner hears about every new report. A new dispute reaches the owner
		// once, through EmailService::send_dispute_opened().
		$this->loader->add_action(
			'wpss_report_filed',
			static function ( int $report_id, string $target_type, int $target_id, int $reported_user_id ) use ( $notification_service ): void {
				$reporter = get_current_user_id();

				// Every report is stored and listed; only the owner's email is capped,
				// so one member filing in a loop cannot flood the owner's inbox.
				if ( ! current_user_can( 'manage_options' ) && \WPSellServices\Core\RateLimiter::check_and_track( 'report_alert', $reporter ) ) {
					return;
				}

				$target = $reported_user_id ? get_userdata( $reported_user_id ) : false;
				$notification_service->notify_admin_of_filing(
					'report',
					$report_id,
					$reporter,
					sprintf( '%s #%d%s', $target_type, $target_id, $target ? ' (' . $target->display_name . ')' : '' )
				);
			},
			null,
			10,
			4
		);

		// Tip received notification — fires after TippingService credits the
		// vendor wallet for a paid tip sub-order.
		$this->loader->add_action(
			'wpss_tip_sent',
			function ( int $wallet_txn_id, int $parent_order_id, int $vendor_id, int $customer_id, float $amount, string $message = '' ) use ( $notification_service ): void {
				// The credit has already happened by the time this fires; only
				// the announcement is withheld when tipping is off.
				if ( ! wpss_tipping_enabled() ) {
					return;
				}
				$notification_service->notify_tip_received( $wallet_txn_id, $parent_order_id, $vendor_id, $customer_id, $amount, $message );
			},
			null,
			10,
			6
		);

		// Extension requested — vendor fires a paid extension sub-order that
		// is now awaiting the buyer's payment. Buyer gets in-app + email
		// with an Accept & Pay deep link so they can move without hunting
		// through the dashboard.
		$this->loader->add_action(
			'wpss_extension_request_created',
			function ( int $request_id, int $pay_order_id, int $parent_order_id, int $vendor_id ) use ( $notification_service, $email_service ): void {
				$parent = wpss_get_order( $parent_order_id );
				if ( ! $parent ) {
					return;
				}
				$notification_service->send(
					(int) $parent->customer_id,
					'extension_requested',
					array(
						'order_id'     => $parent_order_id,
						'request_id'   => $request_id,
						'pay_order_id' => $pay_order_id,
						'vendor_id'    => $vendor_id,
					)
				);
				$sub = wpss_get_order( $pay_order_id );
				if ( ! $sub ) {
					return;
				}
				// ServiceOrder::from_row() already json_decodes `meta`, so
				// it arrives here as an array — no nullable / string guards
				// needed.
				$extra_days = (int) ( $sub->meta['extra_days'] ?? 0 );
				$email_service->send_extension_proposed( $sub, $extra_days );
			},
			null,
			10,
			4
		);

		// Extension approved — buyer's payment cleared, vendor was credited,
		// parent deadline was pushed. Email vendor with breakdown.
		$this->loader->add_action(
			'wpss_extension_approved',
			function ( int $pay_order_id, int $parent_order_id, int $vendor_id, int $customer_id, float $net_amount, int $extra_days, int $request_id ) use ( $notification_service, $email_service ): void {
				unset( $customer_id, $request_id );
				$notification_service->send(
					$vendor_id,
					'extension_approved',
					array(
						'order_id'   => $parent_order_id,
						'net_amount' => $net_amount,
						'extra_days' => $extra_days,
					)
				);
				$sub = wpss_get_order( $pay_order_id );
				if ( $sub ) {
					// VS5 (the 1.1 order-flow audit): pass the parent order's
					// new deadline so the vendor email shows old + new dates
					// side-by-side instead of a silent push.
					$parent       = wpss_get_order( $parent_order_id );
					$new_deadline = null;
					if ( $parent && $parent->delivery_deadline instanceof \DateTimeImmutable ) {
						$new_deadline = $parent->delivery_deadline->format( 'Y-m-d H:i:s' );
					}
					$email_service->send_extension_approved( $sub, $net_amount, $extra_days, $new_deadline );
				}
			},
			null,
			10,
			7
		);

		// Extension declined — buyer rejected the request. Notify the vendor
		// via in-app + email so they can raise a revised quote or move on.
		$this->loader->add_action(
			'wpss_extension_rejected',
			function ( int $request_id, int $parent_order_id, int $customer_id, string $response_note ) use ( $notification_service, $email_service ): void {
				unset( $customer_id );
				$parent = wpss_get_order( $parent_order_id );
				if ( ! $parent ) {
					return;
				}
				$notification_service->send(
					(int) $parent->vendor_id,
					'extension_rejected',
					array(
						'order_id'      => $parent_order_id,
						'response_note' => $response_note,
					)
				);
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$pay_order_id = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT pay_order_id FROM {$wpdb->prefix}wpss_extension_requests WHERE id = %d",
						$request_id
					)
				);
				if ( $pay_order_id ) {
					$sub = wpss_get_order( $pay_order_id );
					if ( $sub ) {
						$email_service->send_extension_declined( $sub, $response_note );
					}
				}
			},
			null,
			10,
			4
		);

		// Milestone proposed — vendor created a pending_payment phase.
		// Buyer gets in-app notification AND email with Accept & Pay link.
		$this->loader->add_action(
			'wpss_milestone_proposed',
			function ( int $milestone_id, int $parent_order_id, int $vendor_id ) use ( $notification_service, $email_service ): void {
				unset( $vendor_id );
				$parent = wpss_get_order( $parent_order_id );
				if ( ! $parent ) {
					return;
				}
				// Phases created with an accepted contract are announced once by wpss_contract_phases_proposed below.
				$phase = wpss_get_order( $milestone_id );
				if ( $phase && ! empty( $phase->meta['is_contract_milestone'] ) ) {
					return;
				}
				$notification_service->send(
					(int) $parent->customer_id,
					'milestone_proposed',
					array(
						'order_id'     => $parent_order_id,
						'milestone_id' => $milestone_id,
					)
				);
				$milestone = wpss_get_order( $milestone_id );
				if ( $milestone ) {
					$email_service->send_milestone_proposed( $milestone );
				}
			},
			null,
			10,
			3
		);

		// A phased proposal was accepted: one notification and one email for the whole contract.
		$this->loader->add_action(
			'wpss_contract_phases_proposed',
			function ( int $order_id, array $milestone_ids ) use ( $notification_service, $email_service ): void {
				$parent = wpss_get_order( $order_id );
				if ( ! $parent || empty( $milestone_ids ) ) {
					return;
				}
				$notification_service->send(
					(int) $parent->customer_id,
					'milestone_proposed',
					array(
						'order_id'     => $order_id,
						'milestone_id' => (int) $milestone_ids[0],
						'phase_count'  => count( $milestone_ids ),
					)
				);
				$email_service->send_contract_phases_proposed( $order_id, array_map( 'intval', $milestone_ids ) );
			},
			null,
			10,
			2
		);

		// Milestone paid - buyer's payment cleared, the phase is in_progress.
		// The vendor is credited on approval (MilestoneService::credit_phase()).
		$this->loader->add_action(
			'wpss_milestone_paid',
			function ( int $milestone_id, int $parent_order_id, int $vendor_id, int $customer_id, float $net_amount ) use ( $notification_service, $email_service ): void {
				unset( $customer_id );
				$notification_service->send(
					$vendor_id,
					'milestone_paid',
					array(
						'order_id'     => $parent_order_id,
						'milestone_id' => $milestone_id,
						'net_amount'   => $net_amount,
					)
				);
				$milestone = wpss_get_order( $milestone_id );
				if ( $milestone ) {
					$email_service->send_milestone_paid( $milestone, (float) $milestone->total, $net_amount );
				}
			},
			null,
			10,
			5
		);

		// Milestone submitted — vendor marked the phase as delivered.
		// Buyer needs to approve or request revision in chat.
		$this->loader->add_action(
			'wpss_milestone_submitted',
			function ( int $milestone_id, int $parent_order_id, int $vendor_id, int $customer_id ) use ( $notification_service, $email_service ): void {
				unset( $vendor_id );
				$notification_service->send(
					$customer_id,
					'milestone_submitted',
					array(
						'order_id'     => $parent_order_id,
						'milestone_id' => $milestone_id,
					)
				);
				$milestone = wpss_get_order( $milestone_id );
				if ( $milestone ) {
					$email_service->send_milestone_submitted( $milestone );
				}
			},
			null,
			10,
			4
		);

		// Milestone revision requested - buyer sent the phase back; the seller must act.
		$this->loader->add_action(
			'wpss_milestone_revision_requested',
			function ( int $milestone_id, int $parent_order_id, int $vendor_id, int $customer_id, string $reason ) use ( $notification_service, $email_service ): void {
				unset( $customer_id );
				$notification_service->send(
					$vendor_id,
					'milestone_revision_requested',
					array(
						'order_id'     => $parent_order_id,
						'milestone_id' => $milestone_id,
					)
				);
				$milestone = wpss_get_order( $milestone_id );
				if ( $milestone ) {
					$email_service->send_milestone_revision_requested( $milestone, $reason );
				}
			},
			null,
			10,
			5
		);

		// Milestone approved - buyer accepted the delivery; the phase has just
		// been credited to the vendor. Notify them.
		$this->loader->add_action(
			'wpss_milestone_approved',
			function ( int $milestone_id, int $parent_order_id, int $vendor_id, int $customer_id ) use ( $notification_service, $email_service ): void {
				unset( $customer_id );
				$notification_service->send(
					$vendor_id,
					'milestone_approved',
					array(
						'order_id'     => $parent_order_id,
						'milestone_id' => $milestone_id,
					)
				);
				$milestone = wpss_get_order( $milestone_id );
				if ( $milestone ) {
					$email_service->send_milestone_approved( $milestone );
				}
			},
			null,
			10,
			4
		);

		// Auto-complete the parent order once every milestone on it is
		// terminal (completed or cancelled) AND no pending_payment phases
		// remain. Closes the journey cleanly without forcing the vendor
		// to click an extra "mark project done" button after the last
		// approval. Same listener fires on milestone cancellation too —
		// a contract that ends after only 2 of 3 phases (because phase 3
		// was abandoned) still rolls up to a completed parent.
		//
		// Routes through OrderService::update_status so the full completion
		// pipeline runs: wpss_order_status_changed / wpss_order_status_completed
		// hooks fire → OrderWorkflowManager::handle_order_completed logs audit,
		// updates vendor stats, fires wpss_order_completed — same treatment
		// a regular catalog order would get when the vendor clicks Deliver.
		// A raw $wpdb->update would silently bypass all of that.
		// Only a phased project closes this way: a fixed-price project with an extra phase is delivered and accepted
		// itself, so approving the extra phase must not complete it and pay the seller for undelivered work.
		$auto_complete_parent = static function ( int $milestone_id, int $parent_order_id ): void {
			unset( $milestone_id );
			( new \WPSellServices\Services\MilestoneService() )->sync_contract( $parent_order_id );
		};
		$this->loader->add_action( 'wpss_milestone_approved', $auto_complete_parent, null, 20, 2 );
		$this->loader->add_action( 'wpss_milestone_declined', $auto_complete_parent, null, 20, 2 );
		// Cancelling a phase settles it just as approving or declining does, so
		// it has to re-check the parent too. Without this, a project whose last
		// open phase was cancelled - by the vendor, or by the abandoned-phase
		// cron - stayed In Progress forever with every phase settled.
		$this->loader->add_action( 'wpss_milestone_cancelled', $auto_complete_parent, null, 20, 2 );
		// A phase refunded in full is settled too.
		$this->loader->add_action(
			'wpss_order_status_refunded',
			static function ( int $order_id ) use ( $auto_complete_parent ): void {
				$order = wpss_get_order( $order_id );
				if ( $order && \WPSellServices\Services\MilestoneService::ORDER_TYPE === $order->platform ) {
					$auto_complete_parent( $order_id, (int) $order->platform_order_id );
				}
			},
			null,
			20,
			1
		);
		// What happened to the phases during a dispute was held back; its closing catches up.
		$this->loader->add_action(
			'wpss_dispute_cancelled',
			static function ( int $dispute_id ) use ( $auto_complete_parent ): void {
				$auto_complete_parent( 0, (int) ( ( new \WPSellServices\Services\DisputeService() )->get( $dispute_id )->order_id ?? 0 ) );
			},
			null,
			20,
			1
		);

		// Cascade-cancel: when a parent order is cancelled, every still-
		// pending_payment milestone under it is cancelled immediately.
		// Paid-but-in-progress and paid-but-submitted phases are left
		// alone — money has already moved to the vendor's wallet, and the
		// fair resolution for that work-in-flight is the dispute flow,
		// not a silent refund. When that situation is detected, we notify
		// both parties so they know to open a dispute if either party
		// thinks the paid phase shouldn't stand.
		$this->loader->add_action(
			'wpss_order_cancelled',
			static function ( int $order_id ) use ( $notification_service ): void {
				global $wpdb;

				// Cancel pending_payment milestones immediately.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->prefix}wpss_orders
						SET status = 'cancelled', updated_at = %s
						WHERE platform = %s AND platform_order_id = %d AND status = %s",
						current_time( 'mysql', true ),
						\WPSellServices\Services\MilestoneService::ORDER_TYPE,
						$order_id,
						'pending_payment'
					)
				);

				// Identify paid-but-open phases (in_progress / pending_approval).
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$open_paid = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id FROM {$wpdb->prefix}wpss_orders
						WHERE platform = %s AND platform_order_id = %d
						AND status IN ('in_progress', 'pending_approval')",
						\WPSellServices\Services\MilestoneService::ORDER_TYPE,
						$order_id
					)
				);

				if ( empty( $open_paid ) ) {
					return;
				}

				$parent = wpss_get_order( $order_id );
				if ( ! $parent ) {
					return;
				}

				// Warn both parties so nobody assumes the paid phase auto-refunded.
				$body = sprintf(
					/* translators: %d: count of paid phases */
					esc_html__( 'Project cancelled while %d milestone was already paid. Money has moved to the vendor wallet; open a dispute if the work cannot be accepted.', 'wp-sell-services' ),
					count( $open_paid )
				);
				$data = array( 'order_id' => $order_id );

				$notification_service->create( (int) $parent->customer_id, 'milestone_cancel_warning', __( 'Paid milestone not delivered', 'wp-sell-services' ), $body, $data );
				$notification_service->create( (int) $parent->vendor_id, 'milestone_cancel_warning', __( 'Paid milestone on cancelled project', 'wp-sell-services' ), $body, $data );
			},
			null,
			10,
			1
		);
	}

	/**
	 * Set the plugin locale for internationalization.
	 *
	 * Note: Text domain is loaded immediately in init() method for AJAX calls.
	 * This hook ensures it's also loaded on 'init' for standard page loads.
	 *
	 * @return void
	 */
	private function set_locale(): void {
		$this->loader->add_action(
			'init',
			function (): void {
				load_plugin_textdomain(
					'wp-sell-services',
					false,
					dirname( \WPSS_PLUGIN_BASENAME ) . '/languages'
				);
			}
		);
	}

	/**
	 * Retire the sign-in lockout.
	 *
	 * Locking sign-ins after failed passwords is a security plugin's job, not a
	 * marketplace's: it applied to wp-login.php for every user, administrators
	 * included (Basecamp 10504362544). The app's login route keeps only the
	 * per-IP RateLimiter. The wpss_web_login_lock filter is kept as a deprecated
	 * no-op so a site that hooked it is told, not broken.
	 *
	 * @since 1.9.3 Lockout removed.
	 * @return void
	 */
	private function define_login_lock_hooks(): void {
		add_action(
			'init',
			static function (): void {
				apply_filters_deprecated( 'wpss_web_login_lock', array( true ), '1.9.3', '', 'The sign-in lockout was removed; use a security plugin.' );
			}
		);
	}

	/**
	 * Define filters to connect vendor settings to their filters.
	 *
	 * This connects the wpss_vendor_registration_open and wpss_auto_approve_vendors
	 * filters to the actual admin settings values.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	private function define_vendor_settings_filters(): void {
		// Connect vendor registration open/closed filter to settings.
		add_filter(
			'wpss_vendor_registration_open',
			function ( bool $default_value ): bool {
				return ! wpss_vendor_registration_closed_for();
			}
		);

		// Connect auto-approve vendors filter to settings.
		add_filter(
			'wpss_auto_approve_vendors',
			function ( bool $default_value ): bool {
				$registration_mode = wpss_get_option( 'vendor', 'vendor_registration' );
				return 'open' === $registration_mode;
			}
		);

		// Enforce max services per vendor limit for REST API service creation.
		add_filter(
			'wpss_vendor_can_create_service',
			function ( bool $can_create, int $vendor_id ): bool {
				if ( ! $can_create ) {
					return false;
				}

				// The site owner is not bound by the marketplace's own selling
				// limits. Shared with Pro's plan enforcer, which gates the same
				// filter at priority 20 (Basecamp 10212521285).
				if ( wpss_member_bypasses_limits( $vendor_id ) ) {
					return true;
				}

				$vendor_profile = \WPSellServices\Models\VendorProfile::get_by_user_id( $vendor_id );
				if ( $vendor_profile && $vendor_profile->has_reached_service_limit() ) {
					return false;
				}

				return true;
			},
			10,
			2
		);
	}

	/**
	 * Filter WordPress avatar to use vendor's uploaded profile picture.
	 *
	 * Hooks into 'pre_get_avatar_data' so that both get_avatar() and
	 * get_avatar_url() return the custom image when a vendor has uploaded one.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	private function define_avatar_filter(): void {
		// In-memory cache to avoid repeated DB queries within a single request.
		$cache = array();

		// Whether the vendor-avatar table has been bulk-loaded this request.
		$primed = false;

		add_filter(
			'pre_get_avatar_data',
			function ( array $args, $id_or_email ) use ( &$cache, &$primed ): array {
				$user_id = 0;

				if ( is_numeric( $id_or_email ) ) {
					$user_id = (int) $id_or_email;
				} elseif ( $id_or_email instanceof \WP_User ) {
					$user_id = $id_or_email->ID;
				} elseif ( $id_or_email instanceof \WP_Post ) {
					$user_id = (int) $id_or_email->post_author;
				} elseif ( $id_or_email instanceof \WP_Comment ) {
					$user_id = (int) $id_or_email->user_id;
				} elseif ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
					// Themes pass the current user's email (BuddyX and Reign headers).
					$by_email = get_user_by( 'email', $id_or_email );
					$user_id  = $by_email ? (int) $by_email->ID : 0;
				}

				if ( ! $user_id ) {
					return $args;
				}

				// Check in-memory cache first.
				if ( ! array_key_exists( $user_id, $cache ) ) {
					// First check user meta (works for ALL users including customers).
					$meta_avatar = get_user_meta( $user_id, '_wpss_avatar_id', true );

					if ( $meta_avatar ) {
						$cache[ $user_id ] = (int) $meta_avatar;
					} else {
						// Fall back to the vendor profiles table. Prime EVERY
						// vendor avatar in one query the first time we get here,
						// instead of one query per user.
						//
						// Any page that renders many avatars — a leaderboard, a
						// member directory, an order list — otherwise costs one
						// query per avatar, and the overwhelming majority return
						// nothing because most users are not vendors. Vendors are
						// a small, bounded set (they are the sellers, not the
						// buyers), so priming the whole table once is cheaper
						// than N lookups and is what makes this O(1) per request.
						if ( ! $primed ) {
							$primed = true;

							$map = wp_cache_get(
								VendorProfileRepository::AVATAR_MAP_CACHE_KEY,
								VendorProfileRepository::CACHE_GROUP
							);

							if ( false === $map ) {
								global $wpdb;
								$table = $wpdb->prefix . 'wpss_vendor_profiles';
								$rows  = $wpdb->get_results(
									"SELECT user_id, avatar_id FROM {$table} WHERE avatar_id > 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
									ARRAY_A
								);

								$map = array();
								foreach ( (array) $rows as $row ) {
									$map[ (int) $row['user_id'] ] = (int) $row['avatar_id'];
								}

								// Invalidated by VendorProfileRepository::upsert().
								wp_cache_set(
									VendorProfileRepository::AVATAR_MAP_CACHE_KEY,
									$map,
									VendorProfileRepository::CACHE_GROUP,
									HOUR_IN_SECONDS
								);
							}

							foreach ( (array) $map as $vendor_uid => $avatar ) {
								// Never clobber a user-meta avatar already resolved
								// this request — user meta wins over the table.
								if ( ! array_key_exists( (int) $vendor_uid, $cache ) ) {
									$cache[ (int) $vendor_uid ] = (int) $avatar;
								}
							}
						}

						// Absent from the primed set means "no vendor avatar" —
						// record it so we do not look again this request.
						if ( ! array_key_exists( $user_id, $cache ) ) {
							$cache[ $user_id ] = 0;
						}
					}
				}

				$avatar_id = $cache[ $user_id ];

				if ( ! $avatar_id ) {
					return $args;
				}

				$url = wp_get_attachment_image_url( $avatar_id, 'thumbnail' );
				if ( ! $url ) {
					return $args;
				}

				$args['url']          = $url;
				$args['found_avatar'] = true;

				return $args;
			},
			10,
			2
		);
	}

	/**
	 * Define admin-specific hooks.
	 *
	 * @return void
	 */
	/**
	 * Remove what the retired review Helpful vote left behind.
	 *
	 * @return void
	 */
	public static function remove_helpful_votes(): void {
		global $wpdb;

		\WPSellServices\Services\Scheduler::unschedule_all( 'wpss_cleanup_review_votes' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_wpss_vote_' ) . '%' ) );
	}

	/**
	 * Return services that went live without approval to the moderation queue.
	 *
	 * Only runs where moderation is switched on right now. A site that turned
	 * the setting off since publishing meant those services to be public, and
	 * unpublishing them on upgrade would take a working catalogue offline.
	 *
	 * @since 1.7.2
	 *
	 * @return void
	 */
	private static function migrate_unapproved_published_services(): void {
		if ( ! \WPSellServices\Services\ModerationService::is_enabled() ) {
			return;
		}

		/*
		 * In batches, because this runs on every customer's upgrade.
		 *
		 * posts_per_page => -1 with a meta_query is fine on the marketplace
		 * with forty services and is a stall on the one with forty thousand -
		 * and an upgrade is exactly when a site owner is least able to tell a
		 * slow migration from a broken one. The batch is re-queried each pass
		 * rather than paged: every row it touches stops matching post_status
		 * publish, so offsetting would skip as many as it processed.
		 */
		$moved = 0;

		// Run as the system: the save hook treats a logged-in member's pending save as a
		// submit, and the upgrade can fire on any member's request.
		$acting_user = get_current_user_id();
		wp_set_current_user( 0 );

		do {
			$stranded = get_posts(
				array(
					'post_type'        => 'wpss_service',
					'post_status'      => 'publish',
					'posts_per_page'   => self::MODERATION_MIGRATION_BATCH,
					'fields'           => 'ids',
					// A migration must see the same rows on every site. A
					// theme or plugin filtering pre_get_posts would otherwise
					// decide which stranded services get repaired.
					'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
					'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => \WPSellServices\Services\ModerationService::META_MODERATION_STATUS,
							'value'   => array( 'pending', 'rejected' ),
							'compare' => 'IN',
						),
					),
				)
			);

			$found = count( $stranded );

			foreach ( $stranded as $service_id ) {
				wp_update_post(
					array(
						'ID'          => (int) $service_id,
						'post_status' => 'pending',
					)
				);
				++$moved;
			}
		} while ( self::MODERATION_MIGRATION_BATCH === $found );

		wp_set_current_user( $acting_user );

		if ( $moved ) {
			wpss_log(
				sprintf( 'Moderation: returned %d published-but-unapproved service(s) to the review queue.', $moved ),
				'info'
			);
		}
	}

	/**
	 * Register the service-moderation guards on every request.
	 *
	 * Separate from define_admin_hooks() on purpose: that method returns early
	 * when ! is_admin(), and moderation has to hold on the front end and over
	 * REST too - the vendor dashboard publishes with PUT /wpss/v1/services/{id}.
	 *
	 * @since 1.7.2
	 *
	 * @return void
	 */
	private function define_moderation_hooks(): void {
		( new \WPSellServices\Admin\Pages\ServiceModerationPage() )->register_guards();

		/*
		 * The publish checklist has the same requirement as moderation and was
		 * not given the same treatment: define_admin_hooks() returns early when
		 * ! is_admin(), and is_admin() is FALSE during a REST request. The block
		 * editor publishes over /wp/v2/wpss-services/<id>, so ServiceMetabox was
		 * never constructed there and the rule did not exist on the path most
		 * owners use. An incomplete service published through the native Publish
		 * button with a 200 (reproduced 2026-09-23).
		 */
		( new \WPSellServices\Admin\Metaboxes\ServiceMetabox() )->register_publish_guards();
	}

	/**
	 * Define admin-specific hooks.
	 *
	 * @return void
	 */
	private function define_admin_hooks(): void {
		if ( ! is_admin() ) {
			return;
		}

		$this->admin = new Admin();

		$this->loader->add_action( 'admin_enqueue_scripts', $this->admin, 'enqueue_styles' );
		$this->loader->add_action( 'admin_enqueue_scripts', $this->admin, 'enqueue_scripts' );
		$this->loader->add_action( 'admin_menu', $this->admin, 'add_admin_menu' );
		$this->loader->add_action( 'admin_init', $this->admin, 'register_settings' );
	}

	/**
	 * Define frontend-specific hooks.
	 *
	 * @return void
	 */
	private function define_frontend_hooks(): void {
		if ( is_admin() ) {
			return;
		}

		$this->frontend = new Frontend();

		$this->loader->add_action( 'wp_enqueue_scripts', $this->frontend, 'enqueue_styles' );
		$this->loader->add_action( 'wp_enqueue_scripts', $this->frontend, 'enqueue_scripts' );
		$this->loader->add_action( 'wp_footer', $this->frontend, 'render_mini_cart' );

		// Initialize single service view.
		$this->single_service_view = new SingleServiceView();
		$this->single_service_view->init();

		// Initialize service archive view.
		$this->service_archive_view = new ServiceArchiveView();
		$this->service_archive_view->init();

		// Initialize buyer request archive view.
		$this->buyer_request_archive_view = new BuyerRequestArchiveView();
		$this->buyer_request_archive_view->init();

		// Initialize template loader.
		$template_loader = new TemplateLoader();
		$template_loader->init();
	}

	/**
	 * Define AJAX hooks.
	 *
	 * AJAX handlers need to be registered on both admin and frontend contexts
	 * since admin-ajax.php runs in admin context.
	 *
	 * @return void
	 */
	private function define_ajax_hooks(): void {
		$this->ajax_handlers = new AjaxHandlers();
		$this->ajax_handlers->init();
	}

	/**
	 * Define integration hooks.
	 *
	 * @return void
	 */
	private function define_integration_hooks(): void {
		$this->integration_manager = new IntegrationManager();

		// Priority 1, NOT the default 10.
		//
		// Cart plugins dispatch their own form handlers on `init` at priority
		// 10 -- EDD routes every checkout POST through edd_post_actions, which
		// is added on `init` at file-load time. Because EDD's plugin file loads
		// before ours, its callback was registered first and therefore ran
		// first, completing the whole purchase (payment created, marked
		// complete, edd_complete_purchase fired) BEFORE this line had
		// registered a single adapter.
		//
		// The effect was silent and total: on the checkout POST the adapter
		// list was empty, so our edd_complete_purchase handler was never
		// attached, no WPSS order was created and no vendor was credited --
		// while EDD reported a completed payment and the buyer saw a
		// confirmation page. Every other request looked healthy, which is why
		// this survived a hook audit: the hooks were right, they just fired on
		// a request where our integration did not exist yet.
		//
		// Found by driving a real EDD checkout; no amount of code reading
		// surfaced it, because nothing is wrong with the code that runs.
		$this->loader->add_action( 'init', $this->integration_manager, 'init', 1 );
	}

	/**
	 * Define Gutenberg blocks hooks.
	 *
	 * @return void
	 */
	private function define_blocks_hooks(): void {
		$this->blocks_manager = BlocksManager::instance();

		$this->loader->add_action( 'init', $this->blocks_manager, 'init' );
	}

	/**
	 * Define SEO hooks.
	 *
	 * @return void
	 */
	private function define_seo_hooks(): void {
		$this->seo = new SEO();

		$this->loader->add_action( 'wp', $this->seo, 'init' );
	}

	/**
	 * Define shortcode hooks.
	 *
	 * Shortcodes need to be available on both frontend and admin (for editor preview).
	 *
	 * @return void
	 */
	private function define_shortcode_hooks(): void {
		$this->shortcodes = new Shortcodes();

		$this->loader->add_action( 'init', $this->shortcodes, 'init' );
	}

	/**
	 * Define wizard hooks.
	 *
	 * Service wizard needs AJAX handlers available on admin (for admin-ajax.php)
	 * and shortcode on frontend. Initialize on both contexts.
	 *
	 * @return void
	 */
	private function define_wizard_hooks(): void {
		$this->service_wizard = new ServiceWizard();

		$this->loader->add_action( 'init', $this->service_wizard, 'init' );
	}

	/**
	 * Define unified dashboard hooks.
	 *
	 * Single dashboard for both buyers and vendors.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private function define_unified_dashboard_hooks(): void {
		$this->unified_dashboard = new UnifiedDashboard();

		$this->loader->add_action( 'init', $this->unified_dashboard, 'init' );

		// Role-based menu visibility: hides dashboard sections + admin submenu
		// pages per role (config under Settings > Advanced). No-op until an owner
		// configures wpss_menu_visibility.
		( new \WPSellServices\Frontend\MenuVisibility() )->register();

		// Public signup AJAX handler — registered on init so it's available to
		// both logged-in (re-promote) and logged-out (new signup) requests.
		( new PublicSignup() )->init();
	}

	/**
	 * Define auto-vendor hooks.
	 *
	 * An administrator becomes a vendor the first time they author a service,
	 * not on their first wp-admin page load (Basecamp 10475419083): the old
	 * admin_init hook listed and counted every site owner as a vendor whether
	 * they sold or not. Profiles made that way before 1.9.3 are left as they are.
	 *
	 * @since 1.1.0
	 * @since 1.9.3 Lazy, on the first service the administrator authors.
	 * @return void
	 */
	private function define_auto_vendor_hooks(): void {
		$this->loader->add_action(
			'save_post_wpss_service',
			function ( int $post_id, \WP_Post $post ): void {
				if ( wp_is_post_revision( $post_id ) || 'auto-draft' === $post->post_status || ! user_can( (int) $post->post_author, 'manage_options' ) ) {
					return;
				}

				( new \WPSellServices\Services\VendorService() )->ensure_admin_profile( (int) $post->post_author );
			},
			null,
			10,
			2
		);
	}

	/**
	 * Define provider hooks for Pro extension.
	 *
	 * These filters allow the Pro plugin to register additional providers
	 * for payments, wallets, storage, email, and analytics.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private function define_provider_hooks(): void {
		$this->loader->add_action(
			'init',
			function (): void {
				$this->init_providers();
			},
			null,
			20 // After wpss_loaded fires so Pro can register first.
		);

		// Marketplace data reaches Tools > Export Personal Data and Erase
		// Personal Data. Registering nothing here meant a site owner answering a
		// subject-access request handed over core WordPress data and nothing
		// this plugin stores - an export that looked complete and was not.
		( new \WPSellServices\Privacy\PersonalData() )->register();
	}


	/**
	 * Initialize providers via filters.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private function init_providers(): void {
		// Gateways stay REGISTERED on every rail, deliberately.
		//
		// It is tempting to skip this when WooCommerce is taking payment, but
		// init() is also what hooks each gateway's webhook handler
		// (wpss_payment_callback_stripe and friends), which the always-on
		// callback route in register_rewrite_rules() dispatches to. Switching a site from our
		// Stripe to Woo must not change orders that were already paid through
		// our Stripe - a later refund, dispute or delayed-capture webhook for
		// one of those still has to be received and applied. Unregistering the
		// gateway would silently drop it, and the old order would sit there
		// saying "paid" forever.
		//
		// What IS gated is starting a NEW payment: PaymentController does not
		// register its routes unless wpss_uses_standalone_payments(), so on a
		// cart rail there is no way to begin a payment through our gateways.
		// New orders go through the rail; historical orders keep their own.

		// Register Stripe Gateway.
		$stripe_gateway = new \WPSellServices\Integrations\Stripe\StripeGateway();
		$stripe_gateway->init();
		$this->payment_gateways['stripe'] = $stripe_gateway;

		// Register PayPal Gateway.
		$paypal_gateway = new \WPSellServices\Integrations\PayPal\PayPalGateway();
		$paypal_gateway->init();
		$this->payment_gateways['paypal'] = $paypal_gateway;

		// Register Offline Gateway (always available).
		$offline_gateway = new \WPSellServices\Integrations\Gateways\OfflineGateway();
		$offline_gateway->init();
		$this->payment_gateways['offline'] = $offline_gateway;

		/**
		 * Filter the registered payment gateways.
		 *
		 * Allows Pro or third-party plugins to register payment gateways
		 * for standalone mode (without WooCommerce).
		 *
		 * @since 1.1.0
		 *
		 * @param array $gateways Array of payment gateway instances.
		 */
		$this->payment_gateways = wpss_validate_registry( apply_filters( 'wpss_payment_gateways', $this->payment_gateways ), \WPSellServices\Integrations\Contracts\PaymentGatewayInterface::class, 'wpss_payment_gateways' );

		// Test gateway LAST, on purpose: it decides whether to register by asking
		// whether any real gateway is usable, and that is only correct once
		// Stripe, PayPal, Offline and anything Pro or a third party adds through
		// the filter above are all present. Registered first it would always see
		// an empty list, and demo mode would never switch itself off.
		$this->maybe_register_test_gateway();

		/**
		 * Filter the registered wallet providers.
		 *
		 * Allows Pro or third-party plugins to register wallet integrations
		 * for vendor payouts and balance management.
		 *
		 * @since 1.1.0
		 *
		 * @param array $providers Array of wallet provider instances.
		 */
		/**
		 * Filter the registered product types.
		 *
		 * "service" is registered by core. A type added here is known to the
		 * REST payment routes, earnings labels and any code that asks the registry;
		 * it still needs an item-based checkout intent before it can be bought.
		 *
		 * @since 1.9.0
		 *
		 * @param array $types Map of type id to ProductTypeInterface instance.
		 */
		$this->product_types = wpss_validate_registry(
			apply_filters( 'wpss_product_types', array( 'service' => new \WPSellServices\Integrations\ProductTypes\ServiceProductType() ) ),
			\WPSellServices\Integrations\Contracts\ProductTypeInterface::class,
			'wpss_product_types'
		);

		$this->wallet_providers = wpss_validate_registry( apply_filters( 'wpss_wallet_providers', $this->wallet_providers ), \WPSellServices\Integrations\Contracts\WalletProviderInterface::class, 'wpss_wallet_providers' );

		/**
		 * Filter the registered storage providers.
		 *
		 * Allows Pro or third-party plugins to register cloud storage
		 * for service deliveries (S3, GCS, etc.).
		 *
		 * @since 1.1.0
		 *
		 * @param array $providers Array of storage provider instances.
		 */
		$this->storage_providers = wpss_validate_registry( apply_filters( 'wpss_storage_providers', $this->storage_providers ), \WPSellServices\Integrations\Contracts\StorageProviderInterface::class, 'wpss_storage_providers' );

		/**
		 * Filter the registered analytics widgets.
		 *
		 * Allows Pro or third-party plugins to register analytics
		 * dashboard widgets.
		 *
		 * @since 1.1.0
		 *
		 * @param array $widgets Array of analytics widget instances.
		 */
		$this->analytics_widgets = apply_filters( 'wpss_analytics_widgets', $this->analytics_widgets );
	}

	/**
	 * Register test gateway if in debug mode.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	private function maybe_register_test_gateway(): void {
		// Registered when this is a developer site OR when the store has no
		// real gateway yet.
		//
		// It used to be WP_DEBUG only, which is off on every production site -
		// so a fresh install had Stripe and PayPal with no credentials, no Test
		// gateway, and therefore no way to complete a purchase at all. The
		// owner met an empty gateway list at checkout with nothing explaining
		// which step they had missed.
		//
		// wpss_demo_payments_enabled() switches itself off the moment real
		// credentials are saved, so a live store cannot sit in demo mode by
		// accident. Admin\Admin surfaces a standing notice while it is on.
		$is_dev_site = defined( 'WP_DEBUG' ) && WP_DEBUG;

		if ( ! $is_dev_site && ! wpss_demo_payments_enabled() ) {
			return;
		}

		$test_gateway = new \WPSellServices\Integrations\Gateways\TestGateway();
		$test_gateway->init();
		$this->payment_gateways['test'] = $test_gateway;
	}

	/**
	 * Define cron action hooks.
	 *
	 * Registers handlers for scheduled cron events.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	private function define_cron_hooks(): void {
		// --- OrderWorkflowManager: lazy-init on first hook fire ---
		// Singleton factory shared across all closures.
		$get_order_workflow = static function (): \WPSellServices\Services\OrderWorkflowManager {
			static $instance;
			if ( null === $instance ) {
				$instance = new \WPSellServices\Services\OrderWorkflowManager();
			}
			return $instance;
		};

		// Cron schedule registration (lightweight, no object needed).
		add_filter(
			'cron_schedules',
			static function ( array $schedules ): array {
				$schedules['wpss_hourly']      = array(
					'interval' => HOUR_IN_SECONDS,
					'display'  => 'Every Hour (WPSS)',
				);
				$schedules['wpss_twice_daily'] = array(
					'interval' => 12 * HOUR_IN_SECONDS,
					'display'  => 'Twice Daily (WPSS)',
				);
				$schedules['wpss_weekly']      = array(
					'interval' => WEEK_IN_SECONDS,
					'display'  => 'Once Weekly (WPSS)',
				);
				$schedules['weekly']           = array(
					'interval' => WEEK_IN_SECONDS,
					'display'  => 'Weekly',
				);
				$schedules['biweekly']         = array(
					'interval' => 14 * DAY_IN_SECONDS,
					'display'  => 'Every 14 Days (Bi-weekly)',
				);
				$schedules['monthly']          = array(
					'interval' => 30 * DAY_IN_SECONDS,
					'display'  => 'Monthly',
				);
				return $schedules;
			}
		);

		// Scheduling itself lives in Activator::schedule_cron_events() and runs
		// once at activation and again on version bump via Plugin::maybe_run_install().
		// The handlers below are wired to the same hook names so Action Scheduler
		// firing them (via do_action()) reaches the same callbacks as the old
		// WP-Cron path — no behavioral change.

		// Cron handlers — object created only when cron actually fires.
		$cron_hooks = array(
			'wpss_check_late_orders',
			'wpss_auto_complete_orders',
			'wpss_send_deadline_reminders',
			'wpss_send_requirements_reminders',
			'wpss_check_requirements_timeout',
			'wpss_recalculate_seller_levels',
			'wpss_process_cancellation_timeouts',
			'wpss_process_offline_auto_cancel',
			'wpss_cleanup_expired_requests',
			'wpss_update_vendor_stats',
		);

		foreach ( $cron_hooks as $hook ) {
			$method = str_replace( 'wpss_', '', $hook );
			add_action(
				$hook,
				static function () use ( $get_order_workflow, $method ): void {
					$get_order_workflow()->$method();
				}
			);
		}

		// Held message emails. Takes args, so it is not one of the no-arg cron
		// handlers above.
		add_action(
			'wpss_send_delayed_message_email',
			static function ( $order_id = 0, $sender_id = 0, $message = '', $payload_key = '', $conversation_id = 0 ): void {
				( new \WPSellServices\Services\EmailService() )->send_delayed_message_email(
					(int) $order_id,
					(int) $sender_id,
					(string) $message,
					(string) $payload_key,
					(int) $conversation_id
				);
			},
			10,
			5
		);

		// Queued once by the update to 2.1.1, then batch by batch.
		add_action(
			'wpss_repair_contracts',
			static function ( $after = 0 ): void {
				( new \WPSellServices\Services\MilestoneService() )->repair_contracts( (int) $after );
			}
		);

		// Bucket objects of a deleted order, one job each (wpss_delete_order_files(), Basecamp 10551464914).
		add_action(
			'wpss_delete_remote_order_file',
			static function ( $provider_id = '', $remote_path = '', $order_id = 0, $location = array() ): void {
				wpss_delete_remote_order_file( (string) $provider_id, (string) $remote_path, (int) $order_id, (array) $location );
			},
			10,
			4
		);

		// A credit Stripe Connect already paid to the vendor's Stripe account is offset, on every credit path.
		add_action( 'wpss_commission_recorded', array( \WPSellServices\Services\CommissionService::class, 'offset_connect_split' ), 5, 3 );

		// A vendor credit whose ledger write failed is retried (CommissionService::record(), Basecamp 10551463043).
		add_action(
			'wpss_retry_commission',
			static function ( $order_id = 0, $attempt = 0 ): void {
				( new \WPSellServices\Services\CommissionService() )->record( (int) $order_id, (int) $attempt );
			},
			10,
			2
		);

		// Status change hooks.
		$status_hooks = array(
			'wpss_order_status_changed'                => array( 'handle_status_change', 10, 3 ),
			'wpss_order_status_completed'              => array( 'handle_order_completed', 10, 2 ),
			'wpss_order_status_cancelled'              => array( 'handle_order_cancelled', 10, 2 ),
			'wpss_order_status_refunded'               => array( 'handle_order_refunded', 10, 2 ),
			'wpss_order_status_partially_refunded'     => array( 'handle_order_partially_refunded', 10, 2 ),
			'wpss_order_status_cancellation_requested' => array( 'handle_cancellation_requested', 10, 2 ),
			// Refunds that happened AT the rail (Stripe / PayPal / Razorpay /
			// Woo webhooks). One listener; no gateway applies refunds inline.
			'wpss_gateway_refund_received'             => array( 'handle_gateway_refund', 10, 4 ),
		);

		foreach ( $status_hooks as $hook => $config ) {
			add_action(
				$hook,
				static function ( ...$args ) use ( $get_order_workflow, $config ): void {
					$get_order_workflow()->{$config[0]}( ...$args );
				},
				$config[1],
				$config[2]
			);
		}

		// Note: wpss_order_status_changed → log_status_change wiring lives in
		// OrderWorkflowManager::define_hooks(). Having a second listener here
		// caused duplicate audit log rows because the wpss_order_status_changed
		// signature is ($order_id, $new_status, $old_status) — the positional
		// swap mismatched the log_status_change() signature and bypassed the
		// static dedup key.

		// Debit the wallet ledger when a withdrawal completes. The ledger is the
		// balance authority, so a payout that never lands in it leaves the
		// vendor's balance inflated. Previously only Pro listened here, which
		// meant a free-only site paid vendors out without ever debiting them.
		add_action(
			'wpss_withdrawal_processed',
			static function ( int $withdrawal_id, string $status, $withdrawal ): void {
				( new \WPSellServices\Services\EarningsService() )
					->record_withdrawal_debit( $withdrawal_id, $status, $withdrawal );
			},
			10,
			3
		);

		// A bank-transfer order placed: instructions to the buyer, a heads-up to the admin and seller (one email set per order).
		add_action(
			'wpss_offline_order_created',
			static function ( int $order_id ): void {
				( new \WPSellServices\Services\EmailService() )->send_offline_order_placed( $order_id );
			}
		);

		add_action(
			'wpss_offline_multi_orders_created',
			static function ( array $order_ids ): void {
				$email = new \WPSellServices\Services\EmailService();
				foreach ( $order_ids as $order_id ) {
					$email->send_offline_order_placed( (int) $order_id );
				}
			}
		);

		// A bank chargeback opened: the owner is told once (Basecamp 10553225092).
		add_action(
			'wpss_chargeback_opened',
			static function ( string $dispute_id, array $order_ids, array $record ): void {
				( new \WPSellServices\Services\EmailService() )->send_chargeback_opened( $dispute_id, $order_ids, $record );
			},
			10,
			3
		);

		// Offline payment proof: tell the people who need to act
		// (Basecamp #10194890682). The service fires these three; the emails
		// route through EmailService so they honour the member's own
		// preferences rather than sending regardless.
		add_action(
			'wpss_payment_receipt_submitted',
			static function ( int $receipt_id, int $order_id ): void {
				( new \WPSellServices\Services\EmailService() )->send_receipt_submitted( $receipt_id, $order_id );
			},
			10,
			2
		);

		add_action(
			'wpss_payment_receipt_verified',
			static function ( int $receipt_id, int $order_id ): void {
				( new \WPSellServices\Services\EmailService() )->send_receipt_verified( $receipt_id, $order_id );
			},
			10,
			2
		);

		add_action(
			'wpss_seller_cancellation_declined',
			static function ( int $order_id ): void {
				( new \WPSellServices\Services\EmailService() )->send_seller_cancellation_declined( $order_id );
				( new \WPSellServices\Services\NotificationService() )->notify_seller_cancellation_declined( $order_id );
			}
		);

		add_action(
			'wpss_payment_receipt_rejected',
			static function ( int $receipt_id, int $order_id, int $reviewer_id, string $reason = '' ): void {
				( new \WPSellServices\Services\EmailService() )->send_receipt_rejected( $receipt_id, $order_id, $reason );
			},
			10,
			4
		);

		// Payment hooks.
		add_action(
			'wpss_order_paid',
			static function ( int $order_id, string $transaction_id = '' ) use ( $get_order_workflow ): void {
				$get_order_workflow()->handle_payment_complete( $order_id, $transaction_id );
			},
			10,
			2
		);

		// Freeze what was bought, at the moment money changes hands.
		//
		// `package_id` is a POSITIONAL index into the service's _wpss_packages
		// meta, not a stable key. Reorder or delete a tier and every order
		// carrying that index silently re-resolves to a different package - an
		// order placed for "Premium" starts reading as "Basic" (Basecamp
		// #10154919857).
		//
		// A snapshot makes the order self-describing, so the index stops
		// mattering for anything already sold. StandaloneOrderProvider took one
		// at creation, but the cart rails never did, and
		// wpss_capture_order_package_snapshot() - written for exactly this - was
		// never called from anywhere.
		//
		// Priority 5 so it runs BEFORE the workflow, milestone, extension and
		// tipping listeners: those can change the order's state, and the point
		// of the snapshot is to record what was bought at the moment of payment.
		//
		// wpss_order_paid is the right seam because, since the 1.6.0 rail work,
		// EVERY rail reaches it - WooCommerce, EDD, FluentCart, SureCart and
		// standalone all route through mark_as_paid(). One listener covers all
		// five. The function is idempotent and skips sub-orders itself.
		add_action(
			'wpss_order_paid',
			static function ( int $order_id ): void {
				wpss_capture_order_package_snapshot( $order_id );
			},
			5,
			1
		);

		// Set delivery deadline when requirements are submitted.
		add_action(
			'wpss_requirements_submitted',
			static function ( int $order_id, array $field_data, array $attachments ): void {
				$order_service = new \WPSellServices\Services\OrderService();
				$order_service->set_deadline_on_requirements( $order_id, $field_data, $attachments );
			},
			10,
			3
		);

		// --- EmailService: lazy-init on first hook fire ---
		$get_email_service = static function (): \WPSellServices\Services\EmailService {
			static $instance;
			if ( null === $instance ) {
				$instance = new \WPSellServices\Services\EmailService();
			}
			return $instance;
		};

		// Email hook map: hook => [ method, priority, accepted_args ].
		$email_hooks = array(
			'wpss_order_status_changed'             => array( 'handle_status_change', 20, 3 ),
			'wpss_order_cancelled'                  => array( 'handle_order_cancelled', 20, 1 ),
			'wpss_requirements_submitted'           => array( 'send_requirements_submitted', 20, 3 ),
			'wpss_delivery_submitted'               => array( 'send_delivery_ready', 20, 2 ),
			'wpss_new_order_message'                => array( 'send_new_message', 20, 4 ),
			'wpss_send_requirements_reminder_email' => array( 'send_requirements_reminder', 10, 3 ),
			'wpss_vendor_level_promoted'            => array( 'send_level_promotion', 10, 3 ),
			'wpss_withdrawal_processed'             => array( 'send_withdrawal_status', 10, 3 ),
			'wpss_proposal_submitted'               => array( 'send_proposal_submitted', 10, 4 ),
			'wpss_proposal_accepted'                => array( 'send_proposal_accepted', 10, 3 ),
			'wpss_proposal_rejected'                => array( 'send_proposal_rejected', 10, 3 ),
		);

		foreach ( $email_hooks as $hook => $config ) {
			add_action(
				$hook,
				static function ( ...$args ) use ( $get_email_service, $config ): void {
					$get_email_service()->{$config[0]}( ...$args );
				},
				$config[1],
				$config[2]
			);
		}

		// A send that fails is logged to the audit log and retried once.
		add_action( 'wp_mail_failed', array( \WPSellServices\Services\EmailService::class, 'on_mail_failed' ) );

		// This plugin's mail sent inside a database transaction waits for its COMMIT and is dropped on ROLLBACK.
		add_filter( 'query', array( \WPSellServices\Services\EmailService::class, 'track_transaction' ) );
		add_action( 'shutdown', array( \WPSellServices\Services\EmailService::class, 'release_held_mail' ) );
		add_action( \WPSellServices\Services\EmailService::RETRY_HOOK, array( \WPSellServices\Services\EmailService::class, 'retry' ), 10, 4 );

		// --- DisputeWorkflowManager: lazy-init on first hook fire ---
		$get_dispute_workflow = static function (): \WPSellServices\Services\DisputeWorkflowManager {
			static $instance;
			if ( null === $instance ) {
				$instance = new \WPSellServices\Services\DisputeWorkflowManager();
			}
			return $instance;
		};

		// wpss_cron_daily scheduling lives in Activator::schedule_cron_events()
		// (AS recurring). The handler below remains here; it will fire when
		// Action Scheduler calls do_action( 'wpss_cron_daily' ).

		// Dispute cron handlers.
		add_action(
			'wpss_cron_daily',
			static function () use ( $get_dispute_workflow ): void {
				$manager = $get_dispute_workflow();
				$manager->check_response_deadlines();
				$manager->auto_escalate_disputes();
				$manager->send_reminder_notifications();
				$manager->auto_open_disputes_for_late_orders();
			}
		);

		// Dispute event hooks.
		$dispute_event_hooks = array(
			'wpss_dispute_opened'             => array( 'on_dispute_opened', 10, 4 ),
			'wpss_dispute_response_submitted' => array( 'on_response_submitted', 10, 3 ),
			'wpss_dispute_evidence_added'     => array( 'on_evidence_added', 10, 2 ),
			'wpss_dispute_escalated'          => array( 'on_dispute_escalated', 10, 3 ),
			'wpss_dispute_cancelled'          => array( 'on_dispute_cancelled', 10, 3 ),
			// NOTE: 'wpss_dispute_resolved' is deliberately NOT wired here.
			// NotificationService::notify_dispute_resolved() (wired above, ~:818)
			// already notifies both parties with resolution-aware copy. Listening
			// again through DisputeWorkflowManager::on_dispute_resolved() sent a
			// second, generic notification of the SAME type to the SAME people —
			// two "Dispute Resolved" entries per party, every time.
		);

		foreach ( $dispute_event_hooks as $hook => $config ) {
			add_action(
				$hook,
				static function ( ...$args ) use ( $get_dispute_workflow, $config ): void {
					$get_dispute_workflow()->{$config[0]}( ...$args );
				},
				$config[1],
				$config[2]
			);
		}

		// Register EarningsService cron schedules early so they are available during activation.
		// The sniff wants a literal interval at the add_filter() site and cannot
		// follow into a class callback. The interval IS defined, in
		// EarningsService::add_cron_schedules(): 'biweekly' => 14 * DAY_IN_SECONDS.
		// phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- Interval defined in EarningsService::add_cron_schedules().
		add_filter( 'cron_schedules', array( \WPSellServices\Services\EarningsService::class, 'add_cron_schedules' ) );

		// Auto-withdrawal processing.
		$this->loader->add_action(
			'wpss_process_auto_withdrawals',
			array( \WPSellServices\Services\EarningsService::class, 'run_scheduled_auto_withdrawals' )
		);

		// Moves a site that upgraded with the old recurring action onto the dated chain,
		// and re-arms it if a run ever died; cheap, and only when auto-withdrawal is on.
		add_action(
			'action_scheduler_init',
			static function (): void {
				if ( \WPSellServices\Services\EarningsService::is_auto_withdrawal_enabled() ) {
					\WPSellServices\Services\EarningsService::schedule_auto_withdrawal_cron();
				}
			}
		);
	}

	/**
	 * Define cascade deletion hooks.
	 *
	 * Ensures plugin data in custom tables is cleaned up when
	 * services, buyer requests, or users are permanently deleted.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function define_cascade_hooks(): void {
		// Lazy-init: DataCascadeHandler only created when a post or user is deleted.
		$get_cascade_handler = static function (): \WPSellServices\Services\DataCascadeHandler {
			static $instance;
			if ( null === $instance ) {
				$instance = new \WPSellServices\Services\DataCascadeHandler();
			}
			return $instance;
		};

		add_action(
			'before_delete_post',
			static function ( int $post_id ) use ( $get_cascade_handler ): void {
				$get_cascade_handler()->on_post_deleted( $post_id );
			},
			10,
			1
		);
		add_action(
			'delete_user',
			static function ( int $user_id ) use ( $get_cascade_handler ): void {
				$get_cascade_handler()->on_user_deleted( $user_id );
			},
			10,
			1
		);
	}

	/**
	 * Define Pro upgrade teasers.
	 *
	 * Shows upgrade CTAs throughout the free plugin when Pro is not active.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	private function define_pro_teasers(): void {
		$pro_teaser = new ProTeaser();
		$pro_teaser->init();
	}

	/**
	 * Define WordPress Abilities API hooks.
	 *
	 * Registers marketplace abilities for AI assistant integration (WordPress 6.9 Abilities API).
	 *
	 * @since 1.4.0
	 * @return void
	 */
	private function define_abilities_hooks(): void {
		$this->abilities_registrar = new AbilitiesRegistrar();
		$this->abilities_registrar->init();
	}

	/**
	 * Get the loader instance.
	 *
	 * @return Loader
	 */
	public function get_loader(): Loader {
		return $this->loader;
	}

	/**
	 * Get the integration manager instance.
	 *
	 * @return IntegrationManager|null
	 */
	public function get_integration_manager(): ?IntegrationManager {
		return $this->integration_manager;
	}

	/**
	 * Get the admin instance.
	 *
	 * @return Admin|null
	 */
	public function get_admin(): ?Admin {
		return $this->admin;
	}

	/**
	 * Get the frontend instance.
	 *
	 * @return Frontend|null
	 */
	public function get_frontend(): ?Frontend {
		return $this->frontend;
	}

	/**
	 * Get the blocks manager instance.
	 *
	 * @return BlocksManager|null
	 */
	public function get_blocks_manager(): ?BlocksManager {
		return $this->blocks_manager;
	}

	/**
	 * Get the SEO instance.
	 *
	 * @return SEO|null
	 */
	public function get_seo(): ?SEO {
		return $this->seo;
	}

	/**
	 * Get the shortcodes instance.
	 *
	 * @return Shortcodes|null
	 */
	public function get_shortcodes(): ?Shortcodes {
		return $this->shortcodes;
	}

	/**
	 * Get the single service view instance.
	 *
	 * @return SingleServiceView|null
	 */
	public function get_single_service_view(): ?SingleServiceView {
		return $this->single_service_view;
	}

	/**
	 * Get the service wizard instance.
	 *
	 * @return ServiceWizard|null
	 */
	public function get_service_wizard(): ?ServiceWizard {
		return $this->service_wizard;
	}

	/**
	 * Get registered payment gateways.
	 *
	 * @since 1.1.0
	 * @return array
	 */
	public function get_payment_gateways(): array {
		return $this->payment_gateways;
	}

	/**
	 * Get a single payment gateway by ID.
	 *
	 * @since 1.1.0
	 *
	 * @param string $gateway_id Gateway identifier.
	 * @return \WPSellServices\Integrations\Contracts\PaymentGatewayInterface|null
	 */
	public function get_payment_gateway( string $gateway_id ) {
		return $this->payment_gateways[ $gateway_id ] ?? null;
	}

	/**
	 * The member dashboard, once its hooks are defined.
	 *
	 * @since 1.9.0
	 *
	 * @return UnifiedDashboard|null
	 */
	public function get_unified_dashboard(): ?UnifiedDashboard {
		return $this->unified_dashboard;
	}

	/**
	 * Get registered wallet providers.
	 *
	 * @since 1.1.0
	 * @return array
	 */
	public function get_wallet_providers(): array {
		return $this->wallet_providers;
	}

	/**
	 * Get registered product types.
	 *
	 * @since 1.9.0
	 * @return array<string, \WPSellServices\Integrations\Contracts\ProductTypeInterface>
	 */
	public function get_product_types(): array {
		return $this->product_types;
	}

	/**
	 * Get one product type by id.
	 *
	 * @since 1.9.0
	 * @param string $id Type id.
	 * @return \WPSellServices\Integrations\Contracts\ProductTypeInterface|null
	 */
	public function get_product_type( string $id ): ?\WPSellServices\Integrations\Contracts\ProductTypeInterface {
		return $this->product_types[ $id ] ?? null;
	}

	/**
	 * Get registered storage providers.
	 *
	 * @since 1.1.0
	 * @return array
	 */
	public function get_storage_providers(): array {
		return $this->storage_providers;
	}


	/**
	 * Get registered analytics widgets.
	 *
	 * @since 1.1.0
	 * @return array
	 */
	public function get_analytics_widgets(): array {
		return $this->analytics_widgets;
	}

	/**
	 * Prevent cloning.
	 *
	 * @return void
	 */
	private function __clone() {}

	/**
	 * Prevent unserializing.
	 *
	 * @throws \Exception Always throws exception.
	 * @return void
	 */
	public function __wakeup(): void {
		throw new \Exception( 'Cannot unserialize singleton' );
	}
}
