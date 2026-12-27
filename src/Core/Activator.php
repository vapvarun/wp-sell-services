<?php
/**
 * Plugin Activator
 *
 * @package WPSellServices\Core
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Core;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Database\SchemaManager;
use WPSellServices\Services\Scheduler;

/**
 * Fired during plugin activation.
 *
 * This class defines all code necessary to run during the plugin's activation.
 *
 * @since 1.0.0
 */
class Activator {

	/**
	 * User meta marking a seller whose access the 1.7.1 upgrade preserved.
	 *
	 * Written by {@see self::migrate_existing_sellers()}, read by the Vendors
	 * screen's "Migrated" filter so the owner can review exactly that set.
	 *
	 * @since 1.7.1
	 * @var string
	 */
	public const MIGRATED_SELLER_META = '_wpss_migrated_seller';

	/**
	 * How many sellers that migration preserved. 0 / absent on every site
	 * where it found nobody, which is every fresh install.
	 *
	 * @since 1.7.1
	 * @var string
	 */
	public const MIGRATED_SELLERS_OPTION = 'wpss_migrated_sellers';

	/**
	 * Run activation tasks (called from register_activation_hook).
	 *
	 * @return void
	 */
	public static function activate(): void {
		self::check_dependencies();
		self::install();
		// wpss_version is written by the first normal load after this, so it is
		// empty only on a site that has never run the plugin.
		self::create_pages( '' === (string) get_option( 'wpss_version', '' ) );
		self::schedule_cron_events();
		self::flush_rewrite_rules();
	}

	/**
	 * Run install/upgrade tasks safe for plugins_loaded.
	 *
	 * Handles DB schema, migrations, roles, and default options.
	 * Does NOT call create_pages() — that requires $wp_rewrite (available on init).
	 * Does NOT flush rewrite rules — that also requires init.
	 *
	 * Called from Plugin::maybe_run_install() on version change, and
	 * from activate() on first activation.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	public static function install(): void {
		// Install and upgrades run before the plugin's own init and on activation, where
		// it never runs: register the audit listeners first so their rows are not lost.
		( new \WPSellServices\Services\AuditLogService() )->init();
		self::create_tables();
		self::create_roles();
		self::set_default_options();
	}

	/**
	 * Check plugin dependencies.
	 *
	 * @return void
	 */
	private static function check_dependencies(): void {
		// No required dependencies for standalone mode.
	}

	/**
	 * Create database tables using SchemaManager.
	 *
	 * Creates all 18 plugin tables.
	 *
	 * @return void
	 */
	private static function create_tables(): void {
		$schema = new SchemaManager();
		$schema->install();
	}

	/**
	 * Create custom roles and capabilities.
	 *
	 * @return void
	 */
	private static function create_roles(): void {
		// Vendor capabilities. wpss_vendor_orders is the vendor-side order cap;
		// wpss_manage_orders is admin-only and is what can_transition() honours
		// as "force any status" - vendors never hold it. Services carry their
		// own capability type (edit_wpss_services...) rather than edit_posts, so
		// holding the vendor role does not also mean writing blog posts, and
		// holding edit_posts (every author) does not mean listing services.
		$vendor_caps = array(
			'wpss_vendor'                    => true,
			'wpss_manage_services'           => true,
			'wpss_vendor_orders'             => true,
			'wpss_view_analytics'            => true,
			'wpss_respond_to_requests'       => true,
			'read'                           => true, // Basic WordPress capability.
			'upload_files'                   => true,
			'edit_wpss_services'             => true,
			'edit_published_wpss_services'   => true,
			'publish_wpss_services'          => true,
			'delete_wpss_services'           => true,
			'delete_published_wpss_services' => true,
		);

		// Granted to vendors before 1.7.1; removed on upgrade.
		$retired_vendor_caps = array( 'wpss_manage_orders', 'edit_posts' );

		// Create the vendor role if it doesn't exist.
		if ( ! get_role( 'wpss_vendor' ) ) {
			add_role(
				'wpss_vendor',
				'Vendor', // Avoid __() here — runs before init, causes textdomain early-loading notice.
				$vendor_caps
			);
		} else {
			// Role exists, ensure it has exactly these capabilities.
			$vendor_role = get_role( 'wpss_vendor' );
			foreach ( $vendor_caps as $cap => $grant ) {
				$vendor_role->add_cap( $cap, $grant );
			}
			foreach ( $retired_vendor_caps as $cap ) {
				$vendor_role->remove_cap( $cap );
			}
		}

		// Site staff hold the vendor set plus the admin-side order cap and the
		// others_/private_ service caps so they can moderate every listing.
		$staff_caps = array_merge(
			$vendor_caps,
			array(
				'wpss_manage_orders'             => true,
				'edit_others_wpss_services'      => true,
				'edit_private_wpss_services'     => true,
				'read_private_wpss_services'     => true,
				'delete_others_wpss_services'    => true,
				'delete_private_wpss_services'   => true,
				// Buyer requests carry their own capability set (1.9.3); only site staff moderate them.
				'edit_wpss_requests'             => true,
				'edit_others_wpss_requests'      => true,
				'edit_private_wpss_requests'     => true,
				'edit_published_wpss_requests'   => true,
				'publish_wpss_requests'          => true,
				'read_private_wpss_requests'     => true,
				'delete_wpss_requests'           => true,
				'delete_others_wpss_requests'    => true,
				'delete_private_wpss_requests'   => true,
				'delete_published_wpss_requests' => true,
			)
		);

		foreach ( array( 'administrator', 'shop_manager' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				foreach ( $staff_caps as $cap => $grant ) {
					$role->add_cap( $cap, $grant );
				}
			}
		}

		// Authors were granted the whole vendor set up to 1.7.0, which made every
		// blog author a seller with no application. They get nothing now.
		$author_role = get_role( 'author' );
		if ( $author_role ) {
			foreach ( array_keys( $vendor_caps ) as $cap ) {
				if ( 0 === strpos( $cap, 'wpss_' ) ) {
					$author_role->remove_cap( $cap );
				}
			}
			$author_role->remove_cap( 'wpss_manage_orders' );
		}

		// Admin-only capabilities.
		$admin_role = get_role( 'administrator' );
		if ( $admin_role ) {
			$admin_role->add_cap( 'wpss_manage_settings', true );
			$admin_role->add_cap( 'wpss_manage_disputes', true );
			$admin_role->add_cap( 'wpss_manage_vendors', true );
		}
	}

	/**
	 * One-time 1.7.1 upgrade: strip the retired caps from vendor USERS.
	 *
	 * VendorService::add_vendor_capabilities() also wrote wpss_manage_orders
	 * and edit_posts onto each vendor's own capability map, so fixing the role
	 * alone would leave every existing vendor able to force transitions.
	 *
	 * ponytail: full scan of the vendor role, once per site on upgrade; batch
	 * by user_id if a site with tens of thousands of vendors times out.
	 *
	 * @since 1.7.1
	 *
	 * @return void
	 */
	public static function migrate_vendor_user_caps(): void {
		$vendor_ids = get_users(
			array(
				'role'   => 'wpss_vendor',
				'fields' => 'ID',
				'number' => -1,
			)
		);

		foreach ( $vendor_ids as $vendor_id ) {
			$user = new \WP_User( (int) $vendor_id );
			$user->remove_cap( 'wpss_manage_orders' );
			$user->remove_cap( 'edit_posts' );
			$user->add_cap( 'wpss_vendor_orders' );
		}
	}

	/**
	 * One-time 1.7.1 upgrade: keep the people who were already selling.
	 *
	 * 1.7.1 made an ACTIVE wpss_vendor_profiles row the definition of a vendor
	 * ({@see wpss_is_vendor()}) and took the seller capabilities off the author
	 * role. Both are right for a new site and wrong for a live one: up to
	 * 1.7.0 an author, a wpss_vendor role holder and anyone carrying the legacy
	 * _wpss_is_vendor meta could all sell, and a missing profile row read as
	 * active. Upgrading without this would lock every one of them out - people
	 * with live orders included - until an admin approved each by hand, and
	 * the owner would hear about it from their sellers rather than from us.
	 *
	 * So: whoever HELD that access and ACTUALLY sold with it gets the profile
	 * row they were missing, at the status they effectively had. Selling is
	 * evidence, not intent - a service on the site, an order taken, a proposal
	 * sent. An author with none of the three is the case 1.7.1 exists to close
	 * and is left alone.
	 *
	 * Anyone who already has a profile row is skipped whatever its status:
	 * pending, suspended and rejected are the owner's own decisions and blocked
	 * those users before this release too. That is also what makes a second run
	 * a no-op and stops a since-suspended vendor coming back.
	 *
	 * Deliberately does NOT call VendorService::grant_vendor_access(): that
	 * mails "your vendor application is approved" to people who never applied,
	 * and fires the hook Pro uses to hand out a subscription plan. This
	 * preserves access; it does not approve anyone and grants nothing new.
	 *
	 * ponytail: one table scan per site on upgrade; batch by user_id if a
	 * marketplace with millions of orders times out.
	 *
	 * @since 1.7.1
	 *
	 * @return int Number of sellers migrated.
	 */
	public static function migrate_existing_sellers(): int {
		global $wpdb;

		$profiles  = $wpdb->prefix . 'wpss_vendor_profiles';
		$orders    = $wpdb->prefix . 'wpss_orders';
		$proposals = $wpdb->prefix . 'wpss_proposals';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- one-time upgrade scan; table names only, no user input.
		$candidates = $wpdb->get_col(
			"SELECT DISTINCT sellers.user_id FROM (
				SELECT post_author AS user_id FROM {$wpdb->posts}
					WHERE post_type = 'wpss_service' AND post_status IN ('publish', 'pending')
				UNION SELECT vendor_id FROM {$orders}
				UNION SELECT vendor_id FROM {$proposals}
			) sellers
			LEFT JOIN {$profiles} vp ON vp.user_id = sellers.user_id
			WHERE sellers.user_id > 0 AND vp.id IS NULL"
		);

		$repo     = new \WPSellServices\Database\Repositories\VendorProfileRepository();
		$migrated = 0;

		foreach ( $candidates as $candidate_id ) {
			$user = get_userdata( (int) $candidate_id );

			// Administrators are never blocked by the vendor gate, so they have
			// nothing to preserve.
			if ( ! $user instanceof \WP_User || $user->has_cap( 'manage_options' ) ) {
				continue;
			}

			// Did they hold seller access before this upgrade? create_roles()
			// has already stripped the author role by the time this runs, so
			// that one is recognised by name; has_cap() still answers for the
			// vendor role, a custom role and per-user grants.
			$had_access = $user->has_cap( 'wpss_vendor' )
				|| in_array( 'author', (array) $user->roles, true )
				|| (bool) get_user_meta( $user->ID, '_wpss_is_vendor', true );

			if ( ! $had_access ) {
				continue;
			}

			$created = $repo->upsert(
				$user->ID,
				array(
					'display_name' => $user->display_name,
					'status'       => 'active',
				)
			);

			if ( false === $created ) {
				continue;
			}

			$user->add_role( \WPSellServices\Services\VendorService::ROLE );
			update_user_meta( $user->ID, '_wpss_is_vendor', true );
			update_user_meta( $user->ID, self::MIGRATED_SELLER_META, 1 );

			/**
			 * Fires when the 1.7.1 upgrade gives an existing seller an active vendor profile.
			 *
			 * @since 1.9.2
			 *
			 * @param int $user_id User ID.
			 */
			do_action( 'wpss_vendor_migrated', $user->ID );

			++$migrated;
		}

		// Only ever written when someone was migrated, so a later re-run that
		// finds nobody cannot wipe the number the owner was told.
		if ( $migrated > 0 ) {
			update_option( self::MIGRATED_SELLERS_OPTION, $migrated, false );
			wpss_log( sprintf( 'Preserved seller access for %d existing seller(s) on the 1.7.1 upgrade.', $migrated ) );
		}

		return $migrated;
	}

	/**
	 * One-time 1.7.1 upgrade: fold the Advanced tab's standalone copies back
	 * into wpss_advanced and drop them.
	 *
	 * The Advanced sanitizer wrote max_file_size, allowed_file_types
	 * and currency_position twice - into the array and as standalone
	 * options - and the readers only ever looked at the standalone copy. The
	 * array is now the only store. The standalone copy wins: both were written
	 * from one save so they never differ, and install() has already merged the
	 * defaults into the array by the time this runs, so "array lacks the key"
	 * would never be true.
	 *
	 * @since 1.7.1
	 *
	 * @return void
	 */
	public static function migrate_advanced_standalone_keys(): void {
		$advanced = get_option( 'wpss_advanced', array() );
		$advanced = is_array( $advanced ) ? $advanced : array();

		foreach ( array( 'max_file_size', 'allowed_file_types', 'currency_position' ) as $key ) {
			$standalone = get_option( 'wpss_' . $key, null );
			if ( null !== $standalone ) {
				$advanced[ $key ] = $standalone;
			}
			delete_option( 'wpss_' . $key );
		}

		/*
		 * Widen a stored allowlist that is still the old shipped default.
		 *
		 * Requirements and delivery uploads used to enforce private 27- and
		 * 31-type lists and ignore this setting entirely. Now that they read it,
		 * a site sitting on the old 7-type default would start refusing zip,
		 * mp4, psd and 23 other types its vendors were uploading yesterday.
		 *
		 * Only the untouched default is rewritten. An owner who edited the field
		 * chose their list and keeps it, even if it is narrower.
		 */
		$legacy_default = 'jpg,jpeg,png,gif,pdf,doc,docx';

		if ( ( $advanced['allowed_file_types'] ?? '' ) === $legacy_default ) {
			$advanced['allowed_file_types'] = wpss_settings_defaults()['wpss_advanced']['allowed_file_types'] ?? $legacy_default;
		}

		update_option( 'wpss_advanced', $advanced );
	}

	/**
	 * Set default plugin options.
	 *
	 * Option names must match those registered in Settings.php.
	 *
	 * @return void
	 */
	private static function set_default_options(): void {
		$defaults = wpss_settings_defaults();

		foreach ( $defaults as $option_name => $default_values ) {
			$current = get_option( $option_name, false );
			if ( false === $current ) {
				// Fresh install — set all defaults.
				add_option( $option_name, $default_values );
			} elseif ( is_array( $current ) ) {
				// Upgrade — backfill any new keys without overwriting existing values.
				$merged = array_merge( $default_values, $current );
				if ( $merged !== $current ) {
					update_option( $option_name, $merged );
				}
			}
		}

		/*
		 * Clean up old incorrectly-named options from previous versions.
		 *
		 * wpss_notification_settings was on this list and is NOT old: Settings.php
		 * registers it and renders two live controls from it - "Skip when they are
		 * already here" and "Hold message emails for". Activation runs on every
		 * deactivate/reactivate, which is a routine troubleshooting step and
		 * something some managed hosts do around updates, so an owner's choices
		 * were silently reset to defaults with no notice (Basecamp 10304927632).
		 *
		 * The other two have no reader anywhere in src/ or templates/ and stay.
		 */
		$old_options = array( 'wpss_general_settings', 'wpss_vendor_settings' );
		foreach ( $old_options as $old_option ) {
			delete_option( $old_option );
		}

		// First-run only: enable Manual/Offline payment so day-one checkout works
		// without any API keys — a fresh install must be able to take an order
		// (owner accepts bank/manual payment). Gated on BOTH "no offline settings
		// yet" AND "never activated before", so upgrades never re-enable it and an
		// owner who disabled it is never overridden (BC 10134397011).
		if ( false === get_option( 'wpss_offline_settings' ) && false === get_option( 'wpss_activated_at' ) ) {
			add_option(
				'wpss_offline_settings',
				array(
					'enabled'      => true, // Not '1': on by default, not yet the owner's choice (wpss_has_live_gateway()).
					'title'        => __( 'Manual / Offline payment', 'wp-sell-services' ),
					'instructions' => __( 'The site owner will send you payment instructions by email.', 'wp-sell-services' ),
				)
			);
		}

		// First-run only: a new marketplace starts with the digital billing
		// set - name, email, country - not a 13-field postal address for work
		// delivered online (owner decision, Basecamp 10337204220). Same gate as
		// above, so an existing site keeps exactly what it saved.
		if ( false === get_option( 'wpss_billing_field_settings' ) && false === get_option( 'wpss_activated_at' ) ) {
			add_option( 'wpss_billing_field_settings', array( 'enabled' => wpss_get_digital_billing_field_preset() ) );
		}

		// Set activation timestamp.
		if ( false === get_option( 'wpss_activated_at' ) ) {
			add_option( 'wpss_activated_at', time() );
		}

		// Redirect to setup wizard on first activation.
		if ( false === get_option( 'wpss_setup_wizard_completed' ) ) {
			set_transient( 'wpss_activation_redirect', true, 30 );
		}
	}

	/**
	 * Schedule cron events.
	 *
	 * Public so {@see Plugin::maybe_run_install()} can call it on version
	 * change — otherwise new hooks added in an upgrade (e.g. the 1.1.0
	 * tipping / extension / milestone cleanup crons) only get scheduled
	 * on a full deactivate → reactivate cycle.
	 *
	 * @return void
	 */
	public static function schedule_cron_events(): void {
		// Single source of truth for every recurring Action Scheduler job the
		// free plugin owns. All hooks run under the `wpss` group so the
		// deactivator can sweep them in one call via
		// Scheduler::unschedule_all_for_group().
		//
		// Intervals kept close to the legacy WP-Cron values to preserve
		// existing timing guarantees — anything that changes cadence would
		// deserve its own changelog entry.
		$recurring = array(
			// Order lifecycle sweeps (previously scheduled at init).
			'wpss_check_late_orders'             => HOUR_IN_SECONDS,
			'wpss_auto_complete_orders'          => 12 * HOUR_IN_SECONDS,
			'wpss_send_deadline_reminders'       => DAY_IN_SECONDS,
			'wpss_send_requirements_reminders'   => DAY_IN_SECONDS,
			'wpss_check_requirements_timeout'    => DAY_IN_SECONDS,
			'wpss_process_cancellation_timeouts' => HOUR_IN_SECONDS,
			'wpss_process_offline_auto_cancel'   => HOUR_IN_SECONDS,
			'wpss_cleanup_expired_requests'      => DAY_IN_SECONDS,
			'wpss_update_vendor_stats'           => 12 * HOUR_IN_SECONDS,
			'wpss_recalculate_seller_levels'     => WEEK_IN_SECONDS,

			// Dispute response deadline check.
			'wpss_cron_daily'                    => DAY_IN_SECONDS,

			// Abandoned sub-order cleanups (tips, extensions, milestones) and
			// audit log retention.
			\WPSellServices\Services\AuditLogService::CLEANUP_HOOK => DAY_IN_SECONDS,
			\WPSellServices\Services\NotificationService::CLEANUP_HOOK => DAY_IN_SECONDS,
			\WPSellServices\Services\TippingService::CLEANUP_HOOK => DAY_IN_SECONDS,
			\WPSellServices\Services\ExtensionOrderService::CLEANUP_HOOK => DAY_IN_SECONDS,
			\WPSellServices\Services\MilestoneService::CLEANUP_HOOK => DAY_IN_SECONDS,

		);

		foreach ( $recurring as $hook => $interval ) {
			Scheduler::schedule_recurring( $hook, $interval );
		}

		// Auto-withdrawal has its own admin-driven schedule (weekly / biweekly /
		// monthly on specific dates) so it stays encapsulated in EarningsService.
		\WPSellServices\Services\EarningsService::schedule_auto_withdrawal_cron();
	}

	/**
	 * Create WooCommerce carrier product for service orders.
	 *
	 * @deprecated Moved to Pro plugin. Kept for backward compatibility.
	 * @return void
	 */
	private static function create_wc_carrier_product(): void {
		// WooCommerce integration moved to Pro plugin.
	}

	/**
	 * Create required pages with shortcodes on activation.
	 *
	 * Page titles, shortcodes and slugs come from wpss_get_page_definitions() —
	 * the one registry every creator reads, so the installer, the setup wizard
	 * and the Pages panel cannot disagree about what a page is called or where
	 * it lives. Maps page IDs in the wpss_pages option.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $fresh_install True on a site that has never run the plugin.
	 * @return void
	 */
	public static function create_pages( bool $fresh_install = false ): void {
		$pages = wpss_get_page_definitions();

		$saved_pages = get_option( 'wpss_pages', array() );

		foreach ( $pages as $key => $page_data ) {
			// A page that changes sign-in for the whole site is never created
			// or adopted by an update, and not on a fresh install either when
			// something else already owns the site's login. A mapping the
			// owner made is left as it is.
			if ( ! empty( $page_data['takes_over'] ) && ! ( $fresh_install && self::site_uses_core_login() ) ) {
				continue;
			}

			// A mapped page is the owner's. On an update it is kept in any status
			// but the bin: a Draft or Private mapping is how an owner keeps the
			// marketplace hidden, and replacing it with a new published page
			// made it public (Basecamp 10578215758).
			if ( ! empty( $saved_pages[ $key ] ) ) {
				$existing = get_post( (int) $saved_pages[ $key ] );
				if ( $existing && 'page' === $existing->post_type && ( 'publish' === $existing->post_status || ( ! $fresh_install && 'trash' !== $existing->post_status ) ) ) {
					continue;
				}
			}

			// Check if a page with this shortcode already exists.
			$existing_page = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => 'publish',
					's'              => $page_data['shortcode'],
					'posts_per_page' => 1,
				)
			);

			if ( ! empty( $existing_page ) ) {
				$saved_pages[ $key ] = $existing_page[0]->ID;
				continue;
			}

			// Create the page. The marker goes only on pages WE create, never
			// on the adopted ones above: wpss_pages is a mix of both, and
			// without something telling them apart no release can ever offer to
			// clean up its own pages without risking a page the owner wrote.
			// An update never publishes anything: a page it adds is a Draft, and
			// setup health tells the owner it is unpublished.
			$new_page = array(
				'post_title'   => $page_data['title'],
				'post_content' => $page_data['shortcode'],
				'post_status'  => $fresh_install ? 'publish' : 'draft',
				'post_type'    => 'page',
				'meta_input'   => array( '_wpss_created_page' => $key ),
			);

			if ( ! empty( $page_data['slug'] ) ) {
				$new_page['post_name'] = $page_data['slug'];
			}

			$page_id = wp_insert_post( $new_page );

			if ( $page_id && ! is_wp_error( $page_id ) ) {
				$saved_pages[ $key ] = $page_id;
			}
		}

		update_option( 'wpss_pages', $saved_pages );

		self::map_existing_terms_page();
	}

	/**
	 * Whether the site's sign-in link is still WordPress's own wp-login.php.
	 *
	 * Asked with our own redirect out of the way. A membership plugin, a theme
	 * or a security plugin that moved the login answers something else, and
	 * then the site already has a login we must not replace.
	 *
	 * @since 1.8.0
	 *
	 * @return bool
	 */
	public static function site_uses_core_login(): bool {
		$ours = has_filter( 'login_url', 'wpss_marketplace_login_url' );

		if ( false !== $ours ) {
			remove_filter( 'login_url', 'wpss_marketplace_login_url', $ours );
		}

		$url = (string) strtok( wp_login_url(), '?' );

		if ( false !== $ours ) {
			add_filter( 'login_url', 'wpss_marketplace_login_url', $ours, 3 );
		}

		// Against the address as stored, not site_url(): a hide-login plugin
		// renames wp-login.php through the site_url filter, and site_url() on
		// both sides of this comparison always agreed with itself.
		return untrailingslashit( $url ) === untrailingslashit( set_url_scheme( (string) get_option( 'siteurl' ), 'login' ) ) . '/wp-login.php';
	}

	/**
	 * Point the terms setting at a terms page the site ALREADY has.
	 *
	 * Deliberately maps, never creates. A site that sells anything almost always
	 * has its own terms page, written by its owner and probably linked from the
	 * footer; publishing a second empty one under our own slug would be the
	 * plugin talking over the owner. Equally, leaving the setting empty forever
	 * means checkout and the app's `pages.terms` stay null on a site that plainly
	 * has the page - the owner just never told us which one.
	 *
	 * Only ever fills an EMPTY setting, so an owner's explicit choice is never
	 * overwritten, and only matches a published page.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	private static function map_existing_terms_page(): void {
		if ( get_option( 'wpss_terms_page' ) ) {
			return;
		}

		/**
		 * Filters the slugs searched when auto-mapping an existing terms page.
		 *
		 * @since 1.4.0
		 *
		 * @param string[] $slugs Candidate page slugs, most specific first.
		 */
		$slugs = apply_filters(
			'wpss_terms_page_slugs',
			array( 'terms', 'terms-and-conditions', 'terms-conditions', 'terms-of-service', 'terms-of-use' )
		);

		foreach ( (array) $slugs as $slug ) {
			$page = get_page_by_path( (string) $slug );

			if ( $page && 'publish' === $page->post_status ) {
				update_option( 'wpss_terms_page', (int) $page->ID );
				return;
			}
		}

		// No terms page on this site. The setting stays empty and the API reports
		// terms: null, which is the honest answer - not 0, which no client can open.
	}

	/**
	 * Flush rewrite rules.
	 *
	 * @return void
	 */
	private static function flush_rewrite_rules(): void {
		// Set flag to flush rules on next init.
		set_transient( 'wpss_flush_rewrite_rules', true, 60 );
	}
}
