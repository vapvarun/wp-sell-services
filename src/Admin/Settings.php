<?php
/**
 * Settings Class
 *
 * Handles plugin settings registration and rendering.
 *
 * @package WPSellServices\Admin
 * @since   1.0.0
 */

declare(strict_types=1);

namespace WPSellServices\Admin;

use WPSellServices\Services\AuditLogService;

defined( 'ABSPATH' ) || exit;

/**
 * Settings class.
 *
 * @since 1.0.0
 */
class Settings {

	/**
	 * Settings tabs (lazy-initialized to avoid early __() calls).
	 *
	 * @var array<string, string>|null
	 */
	private ?array $tabs = null;

	/**
	 * The store currency before this save, when the save changes it ('' otherwise).
	 *
	 * Set by the wpss_general sanitizer, which runs before wpss_decimal_places on the same form.
	 *
	 * @var string
	 */
	private static string $currency_changed_from = '';

	/**
	 * Tab groups for visual organization (lazy-initialized).
	 *
	 * @var array<string, array>|null
	 */
	private ?array $tab_groups = null;


	/**
	 * Constructor.
	 */
	public function __construct() {
		// Tabs and groups are lazy-initialized in init_tabs() to avoid
		// calling __() before the 'init' action (WP 6.7+ compat).

		// Reschedule auto-withdrawal cron when payouts settings are saved.
		add_action( 'update_option_wpss_payouts', array( $this, 'reschedule_auto_withdrawal_cron' ) );
		add_action( 'add_option_wpss_payouts', array( $this, 'reschedule_auto_withdrawal_cron' ) );
	}

	/**
	 * Reschedule auto-withdrawal cron when payouts settings change.
	 *
	 * Fired after the wpss_payouts option is updated or first added,
	 * so that toggling the setting or changing the schedule takes
	 * effect immediately without requiring plugin reactivation.
	 *
	 * @return void
	 */
	public function reschedule_auto_withdrawal_cron(): void {
		\WPSellServices\Services\EarningsService::schedule_auto_withdrawal_cron();
	}

	/**
	 * Initialize tabs and groups on first access.
	 *
	 * @return void
	 */
	private function init_tabs(): void {
		if ( null !== $this->tabs ) {
			return;
		}

		$this->tabs = array(
			// Setup.
			'general'      => __( 'General', 'wp-sell-services' ),
			'checkout'     => __( 'Checkout', 'wp-sell-services' ),
			'pages'        => __( 'Pages', 'wp-sell-services' ),
			'features'     => __( 'Features', 'wp-sell-services' ),
			// Money. The old single "Payments" tab carried commission, tax,
			// payouts AND every gateway credential set — eight independent
			// forms with eight save buttons, where editing across two cards
			// silently lost the unsaved one. Split into the three questions an
			// owner actually asks: how does money come IN, what do we KEEP, and
			// how does it go OUT.
			'payments'     => __( 'Payment gateways', 'wp-sell-services' ),
			'commission'   => __( 'Commission &amp; tax', 'wp-sell-services' ),
			'payouts'      => __( 'Payouts', 'wp-sell-services' ),
			// Marketplace.
			'vendor'       => __( 'Vendor settings', 'wp-sell-services' ),
			'orders'       => __( 'Orders &amp; disputes', 'wp-sell-services' ),
			'emails'       => __( 'Emails', 'wp-sell-services' ),
			// System (Pro tabs inserted before this via filter). Advanced was
			// split in two (Basecamp 10337154229): outside services on
			// Integrations, the site's own plumbing on System. The System tab
			// keeps the `advanced` slug so every existing #advanced link lands.
			'integrations' => __( 'Integrations', 'wp-sell-services' ),
			'advanced'     => __( 'System', 'wp-sell-services' ),
		);

		// Settings > Features lists feature modules (2.0.0); with none registered it has nothing to show.
		if ( ! wpss_modules() ) {
			unset( $this->tabs['features'] );
		}

		$this->tab_groups = array(
			'setup'      => array( 'general', 'checkout', 'pages', 'features' ),
			'money'      => array( 'payments', 'commission', 'payouts' ),
			'operations' => array( 'vendor', 'orders', 'emails' ),
			'pro'        => array(), // Pro tabs added via filter.
			'system'     => array( 'integrations', 'advanced' ),
		);
	}

	/**
	 * Every settings tab, Pro's included: tab id => label.
	 *
	 * @since 2.1.1
	 *
	 * @return array<string, string>
	 */
	public function get_tabs(): array {
		$this->init_tabs();

		return (array) apply_filters( 'wpss_settings_tabs', $this->tabs ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- documented in init().
	}

	/**
	 * The tabs FREE ships — the single authority for "is this a Pro tab?".
	 *
	 * Anything not in this list is treated as added by Pro or an extension: it
	 * lands in the EXTENSIONS group, gets a Pro badge, and renders through the
	 * `wpss_settings_tab_{slug}` action instead of a core method.
	 *
	 * This list previously existed as three separate copies (grouping, panel
	 * dispatch, sidebar). Splitting the Payments tab updated two of them and
	 * missed the sidebar, which promptly badged two free tabs as "Pro" — so it
	 * is defined once here and read everywhere.
	 *
	 * @since 1.3.0
	 *
	 * @return array<int, string> Core tab slugs.
	 */
	private function get_core_tabs(): array {
		return array(
			'general',
			'checkout',
			'pages',
			'features',
			'payments',
			'commission',
			'payouts',
			'vendor',
			'orders',
			'emails',
			'integrations',
			'advanced',
		);
	}

	/**
	 * Get tabs organized by groups.
	 *
	 * Maps all registered tabs to their groups for visual separation.
	 * Pro tabs are auto-detected and placed in the 'pro' group.
	 *
	 * @return array<string, array<string, string>> Grouped tabs.
	 */
	private function get_grouped_tabs(): array {
		$this->init_tabs();

		$core_tabs = $this->get_core_tabs();

		$grouped = array(
			'setup'      => array(),
			'money'      => array(),
			'operations' => array(),
			'pro'        => array(),
			'system'     => array(),
		);

		// Map tabs to their groups.
		foreach ( $this->tabs as $tab_key => $tab_label ) {
			// Check which group this tab belongs to.
			$placed = false;
			foreach ( $this->tab_groups as $group_name => $group_tabs ) {
				if ( in_array( $tab_key, $group_tabs, true ) ) {
					$grouped[ $group_name ][ $tab_key ] = $tab_label;
					$placed                             = true;
					break;
				}
			}

			// If not in predefined groups and not a core tab, it's a Pro/extension tab.
			if ( ! $placed && ! in_array( $tab_key, $core_tabs, true ) ) {
				$grouped['pro'][ $tab_key ] = $tab_label;
			}
		}

		return $grouped;
	}

	/**
	 * Lucide icon map for sidebar nav items.
	 *
	 * @return array<string, string> Tab slug => Lucide icon name.
	 */
	private function get_icon_map(): array {
		return array(
			'general'      => 'settings',
			'checkout'     => 'shopping-bag',
			'pages'        => 'layout-template',
			'features'     => 'toggle-right',
			'payments'     => 'credit-card',
			'commission'   => 'percent',
			'payouts'      => 'banknote',
			'vendor'       => 'store',
			'orders'       => 'shopping-cart',
			'emails'       => 'mail',
			'integrations' => 'plug',
			'advanced'     => 'wrench',
			// Tabs an add-on registers; a missing icon drew a hollow circle
			// that read as a locked option.
			'analytics'    => 'bar-chart-3',
			'branding'     => 'palette',
		);
	}

	/**
	 * Group labels for sidebar nav.
	 *
	 * @return array<string, string> Group slug => Display label.
	 */
	private function get_group_labels(): array {
		return array(
			'setup'      => __( 'Setup', 'wp-sell-services' ),
			'money'      => __( 'Money', 'wp-sell-services' ),
			'operations' => __( 'Marketplace', 'wp-sell-services' ),
			'pro'        => __( 'Extensions', 'wp-sell-services' ),
			'system'     => __( 'System', 'wp-sell-services' ),
		);
	}

	/**
	 * Initialize settings.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->init_tabs();

		/**
		 * Filter the settings tabs.
		 *
		 * @since 1.0.0
		 *
		 * @param array $tabs Settings tabs (slug => label).
		 */
		$this->tabs = apply_filters( 'wpss_settings_tabs', $this->tabs );

		$this->register_settings();
		add_action( 'admin_init', array( $this, 'label_single_controls' ), 99 );
		add_action( 'wp_ajax_wpss_create_page', array( $this, 'ajax_create_page' ) );
		add_action( 'wp_ajax_wpss_send_test_email', array( $this, 'ajax_send_test_email' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// Expose the safe masked-secret renderer as a shared extension point so
		// gateway settings renderers (Stripe, PayPal, Pro gateways) emit secret
		// fields that never echo the stored value. Usage:
		// do_action( 'wpss_render_secret_field', $args );
		add_action( 'wpss_render_secret_field', array( $this, 'render_secret_field' ) );
	}

	/**
	 * Enqueue the masked-secret progressive-enhancement script.
	 *
	 * Loaded only on the plugin settings page. The script is pure progressive
	 * enhancement: the masked-secret fields rendered by render_secret_field()
	 * work without it (the stored secret is never echoed regardless of JS).
	 *
	 * @since 1.6.0
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook ): void {
		if ( ! str_contains( $hook, 'wpss-settings' ) ) {
			return;
		}

		wp_enqueue_script(
			'wpss-admin-settings',
			\WPSS_PLUGIN_URL . 'assets/js/admin-settings.js',
			array(),
			\WPSS_VERSION,
			true
		);

		wp_set_script_translations( 'wpss-admin-settings', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

		wp_localize_script(
			'wpss-admin-settings',
			'wpssSettingsSecret',
			array(
				'reveal'      => __( 'Reveal', 'wp-sell-services' ),
				'hide'        => __( 'Hide', 'wp-sell-services' ),
				'replace'     => __( 'Replace', 'wp-sell-services' ),
				'cancel'      => __( 'Cancel', 'wp-sell-services' ),
				'enterSecret' => __( 'Enter the new secret value', 'wp-sell-services' ),
			)
		);

		wp_localize_script(
			'wpss-admin-settings',
			'wpssSettingsAdvanced',
			array(
				'confirmDeleteTitle' => __( 'Delete all plugin data on uninstall?', 'wp-sell-services' ),
				'confirmDelete'      => __( 'When this plugin is deleted, every order, delivery, message, dispute, review, vendor profile, wallet ledger, withdrawal and setting it created will be removed permanently. Deactivating keeps the data; only Delete on the Plugins screen triggers this.', 'wp-sell-services' ),
				'confirmDeleteYes'   => __( 'Yes, delete on uninstall', 'wp-sell-services' ),
			)
		);
	}

	/**
	 * AJAX handler to create a page.
	 *
	 * @return void
	 */
	public function ajax_create_page(): void {
		check_ajax_referer( 'wpss_settings_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sell-services' ) ) );
		}

		$field = sanitize_key( $_POST['field'] ?? '' );
		$title = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );

		if ( ! $field || ! $title ) {
			wp_send_json_error( array( 'message' => __( 'Missing required data.', 'wp-sell-services' ) ) );
		}

		$page = $this->create_page( $field, $title );

		if ( is_wp_error( $page ) ) {
			wp_send_json_error( array( 'message' => $page->get_error_message() ) );
		}

		wp_send_json_success( $page );
	}

	/**
	 * Create and map a marketplace page, or map the one that already shows its shortcode.
	 *
	 * @since 2.1.1 Split from the AJAX handler, so the setup ability uses it too.
	 *
	 * @param string $field Page key.
	 * @param string $title Title, for a key the registry does not know.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_page( string $field, string $title ) {
		// The registry, not the browser, decides what a known page is called and
		// where it lives. This handler used to take the posted title and let
		// WordPress derive a slug from it, so creating the cart page on a site
		// running WooCommerce found `cart` taken and silently produced
		// `/cart-2/`, `/cart-3/` … while the installer's `service-cart` slug was
		// never used. A key the registry does not know (added through the
		// wpss_page_definitions filter) still honours the posted title.
		$definitions = wpss_get_page_definitions();
		$definition  = $definitions[ $field ] ?? null;
		$slug        = '';

		if ( is_array( $definition ) ) {
			$title = $definition['title'];
			$slug  = $definition['slug'];
		}

		// Check if a page with this shortcode already exists.
		$page_content     = $this->get_page_content( $field );
		$existing_page_id = $this->find_existing_page( $field, $page_content );

		if ( $existing_page_id ) {
			// Page already exists - update option and return existing page.
			$options           = get_option( 'wpss_pages', array() );
			$options[ $field ] = $existing_page_id;
			update_option( 'wpss_pages', $options );

			return array(
				'page_id'  => $existing_page_id,
				'title'    => get_the_title( $existing_page_id ),
				'view_url' => get_permalink( $existing_page_id ),
				'edit_url' => get_edit_post_link( $existing_page_id, 'raw' ),
				'existing' => true,
				'message'  => __( 'Existing page found and linked.', 'wp-sell-services' ),
			);
		}

		// Create the page. Same marker the installer stamps, for the same
		// reason - the branch above adopts an existing page and must not.
		$new_page = array(
			'post_title'   => $title,
			'post_content' => $page_content,
			'post_status'  => 'publish',
			'post_type'    => 'page',
			'meta_input'   => array( '_wpss_created_page' => $field ),
		);

		if ( '' !== $slug ) {
			$new_page['post_name'] = $slug;
		}

		$page_id = wp_insert_post( $new_page, true );

		if ( is_wp_error( $page_id ) ) {
			return $page_id;
		}

		// Update the option.
		$options           = get_option( 'wpss_pages', array() );
		$options[ $field ] = $page_id;
		update_option( 'wpss_pages', $options );

		return array(
			'page_id'  => $page_id,
			'title'    => $title,
			'view_url' => get_permalink( $page_id ),
			'edit_url' => get_edit_post_link( $page_id, 'raw' ),
		);
	}

	/**
	 * AJAX handler to send a test email.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_send_test_email(): void {
		check_ajax_referer( 'wpss_test_email', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sell-services' ) ) );
		}

		$admin_email = get_option( 'admin_email' );
		$site_name   = wpss_get_platform_name();

		$email_service = new \WPSellServices\Services\EmailService();
		$result        = $email_service->send(
			$admin_email,
			/* translators: %s: site/platform name */
			sprintf( __( '[%s] Test email', 'wp-sell-services' ), $site_name ),
			\WPSellServices\Services\EmailService::TYPE_TEST_EMAIL,
			array(
				'recipient' => wp_get_current_user(),
				'site_name' => $site_name,
			)
		);

		if ( $result ) {
			wp_send_json_success(
				array(
					/* translators: %s: admin email address */
					'message' => sprintf( __( 'Test email sent to %s', 'wp-sell-services' ), $admin_email ),
				)
			);
		} else {
			wp_send_json_error(
				array(
					'message' => __( 'Failed to send test email. Check your SMTP configuration.', 'wp-sell-services' ),
				)
			);
		}
	}

	/**
	 * Find an existing page with the WPSS shortcode.
	 *
	 * @param string $field        Page field key.
	 * @param string $page_content Expected shortcode content.
	 * @return int|null Page ID if found, null otherwise.
	 */
	private function find_existing_page( string $field, string $page_content ): ?int {
		// First check if we already have a valid page ID stored.
		$options = get_option( 'wpss_pages', array() );
		if ( ! empty( $options[ $field ] ) ) {
			$stored_page = get_post( $options[ $field ] );
			if ( $stored_page && 'page' === $stored_page->post_type && 'trash' !== $stored_page->post_status ) {
				return (int) $stored_page->ID;
			}
		}

		// If no shortcode, skip search.
		if ( empty( $page_content ) ) {
			return null;
		}

		// Search for pages containing this shortcode.
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 1,
				's'              => $page_content,
			)
		);

		if ( ! empty( $pages ) ) {
			return (int) $pages[0]->ID;
		}

		return null;
	}

	/**
	 * Get default page content for a page type.
	 *
	 * @param string $field Page field key.
	 * @return string Page content.
	 */
	private function get_page_content( string $field ): string {
		$definitions = wpss_get_page_definitions();

		return $definitions[ $field ]['shortcode'] ?? '';
	}

	/**
	 * Register all settings.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		// General settings.
		register_setting(
			'wpss_general',
			'wpss_general',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_general_settings' ),
			)
		);

		add_settings_section(
			'wpss_general_section',
			__( 'General', 'wp-sell-services' ),
			array( $this, 'render_general_section' ),
			'wpss_general'
		);

		add_settings_field(
			'platform_name',
			__( 'Platform name', 'wp-sell-services' ),
			array( $this, 'render_text_field' ),
			'wpss_general',
			'wpss_general_section',
			array(
				'option_name' => 'wpss_general',
				'field'       => 'platform_name',

				/*
				 * Names the site title explicitly and says how to get back to
				 * it. Basecamp 10240020765 asked for a one-click "Use site
				 * title" button; clearing the field already does exactly that,
				 * because wpss_get_platform_name() falls back to the site name
				 * when the value is empty. Documenting the behaviour that
				 * exists beats shipping a button that duplicates it - and it
				 * tells the owner which name their emails are actually using,
				 * which is the thing they came to this field to find out.
				 */
				'description' => sprintf(
					/* translators: %s: the site title */
					__( 'Used in emails and notifications. Leave empty to use your site title (%s). If you rename the site later, update this too or your emails will keep the old name.', 'wp-sell-services' ),
					get_bloginfo( 'name' )
				),
			)
		);

		add_settings_field(
			'currency',
			__( 'Currency', 'wp-sell-services' ),
			array( $this, 'render_select_field' ),
			'wpss_general',
			'wpss_general_section',
			array(
				'option_name' => 'wpss_general',
				'field'       => 'currency',
				'options'     => $this->get_currencies(),
				'value'       => '' !== wpss_currency_owner() ? wpss_get_currency() : null,
				'disabled'    => '' !== wpss_currency_owner() || wpss_currency_is_locked(),
				'description' => $this->money_field_note( wpss_currency_is_locked() ? __( 'Locked: this store already has orders. Prices, vendor balances and past withdrawals have no currency of their own, so changing it would relabel them without converting.', 'wp-sell-services' ) : __( 'Choose before the first order. Once an order exists the currency locks.', 'wp-sell-services' ) ),
			)
		);

		// All money formatting in one place (Basecamp 10337154229): the symbol
		// position lived on Advanced, away from the currency it formats.
		add_settings_field(
			'currency_position',
			__( 'Currency symbol position', 'wp-sell-services' ),
			array( $this, 'render_select_field' ),
			'wpss_general',
			'wpss_general_section',
			array(
				'option_name' => 'wpss_general',
				'field'       => 'currency_position',
				'default'     => wpss_get_currency_position(),
				'value'       => '' !== wpss_currency_owner() ? wpss_get_currency_position() : null,
				'disabled'    => '' !== wpss_currency_owner(),
				'description' => $this->money_field_note( '' ),
				'options'     => array(
					'before'       => __( 'Before amount ($99)', 'wp-sell-services' ),
					'after'        => __( 'After amount (99$)', 'wp-sell-services' ),
					'before_space' => __( 'Before amount, with a space ($ 99)', 'wp-sell-services' ),
					'after_space'  => __( 'After amount, with a space (99 $)', 'wp-sell-services' ),
				),
			)
		);

		foreach (
			array(
				'thousand_separator' => array( __( 'Thousand separator', 'wp-sell-services' ), ',' ),
				'decimal_separator'  => array( __( 'Decimal separator', 'wp-sell-services' ), '.' ),
			) as $wpss_key => $wpss_field
		) {
			add_settings_field(
				$wpss_key,
				$wpss_field[0],
				array( $this, 'render_text_field' ),
				'wpss_general',
				'wpss_general_section',
				array(
					'option_name' => 'wpss_general',
					'field'       => $wpss_key,
					'default'     => $wpss_field[1],
					'class'       => 'small-text',
					'value'       => '' !== wpss_currency_owner() ? wpss_get_price_separators()[ 'thousand_separator' === $wpss_key ? 'thousand' : 'decimal' ] : null,
					'disabled'    => '' !== wpss_currency_owner(),
					'description' => $this->money_field_note( sprintf( /* translators: %s: example price */ __( 'Prices show as %s.', 'wp-sell-services' ), wp_strip_all_tags( wpss_format_price( 1234.56 ) ) ) ),
				)
			);
		}

		// E-commerce integration section.
		add_settings_section(
			'wpss_ecommerce_section',
			__( 'E-commerce integration', 'wp-sell-services' ),
			array( $this, 'render_ecommerce_section' ),
			'wpss_general'
		);

		add_settings_field(
			'ecommerce_platform',
			__( 'E-commerce platform', 'wp-sell-services' ),
			array( $this, 'render_ecommerce_platform_field' ),
			'wpss_general',
			'wpss_ecommerce_section',
			array(
				'option_name' => 'wpss_general',
				'field'       => 'ecommerce_platform',
			)
		);

		// Checkout tab (Basecamp 10337154229): checkout behaviour and the
		// billing fields, which sat under "Checkout Reassurance" and on Orders.
		// Its own option group; the keys stay in wpss_general, whose sanitizer
		// merges into the stored array, so each tab saves only its own keys.
		register_setting(
			'wpss_checkout',
			'wpss_general',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_general_settings' ),
			)
		);

		add_settings_section(
			'wpss_checkout_section',
			__( 'Checkout', 'wp-sell-services' ),
			'__return_empty_string',
			'wpss_checkout'
		);

		// Checkout reassurance badges.
		//
		// These print on a PUBLIC page a buyer reads while paying, so the words
		// belong to the site owner, not to us. The plugin ships factual
		// defaults derived from the package being bought and never asserts a
		// guarantee on the owner's behalf - it previously promised "on-time
		// delivery or your money back", which nothing in the code honours.
		add_settings_section(
			'wpss_checkout_badges_section',
			__( 'Checkout reassurance', 'wp-sell-services' ),
			array( $this, 'render_checkout_badges_section' ),
			'wpss_checkout'
		);

		add_settings_field(
			'checkout_badges_enabled',
			__( 'Show reassurance badges', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_checkout',
			'wpss_checkout_badges_section',
			array(
				'option_name' => 'wpss_general',
				'field'       => 'checkout_badges_enabled',
				'label'       => __( 'Display a short row of reassurance items on the checkout page.', 'wp-sell-services' ),
			)
		);

		// Only worth showing when a second cart exists to be confused with AND the
		// marketplace is the one taking payment. When WooCommerce owns checkout its
		// cart holds the order, the link is never redirected, and the box would be inert.
		if ( class_exists( 'WooCommerce' ) && wpss_uses_standalone_payments() ) {
			add_settings_field(
				'use_marketplace_cart_link',
				__( 'Site cart link', 'wp-sell-services' ),
				array( $this, 'render_checkbox_field' ),
				'wpss_checkout',
				'wpss_checkout_section',
				array(
					'option_name' => 'wpss_general',
					'field'       => 'use_marketplace_cart_link',
					'label'       => __( 'Always point the theme\'s cart link at the marketplace cart. Left unticked, the plugin decides: marketplace cart when you sell no WooCommerce products, WooCommerce\'s cart when you do.', 'wp-sell-services' ),
				)
			);
		}

		add_settings_field(
			'checkout_account_creation',
			__( 'Account at checkout', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_checkout',
			'wpss_checkout_section',
			array(
				'option_name' => 'wpss_general',
				'field'       => 'checkout_account_creation',
				'label'       => __( 'Let a logged-out buyer complete checkout. Their account is created from the billing name and email they enter, and they are signed in before the order is placed, so they can submit requirements and message the vendor straight away. Off by default: it changes who can transact on your site.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'checkout_badges',
			__( 'Badge text', 'wp-sell-services' ),
			array( $this, 'render_checkout_badges_field' ),
			'wpss_checkout',
			'wpss_checkout_badges_section',
			array(
				'option_name' => 'wpss_general',
				'field'       => 'checkout_badges',
			)
		);

		// Commission settings.
		register_setting(
			'wpss_commission',
			'wpss_commission',
			array( $this, 'sanitize_commission_settings' )
		);

		add_settings_section(
			'wpss_commission_section',
			__( 'Platform commission', 'wp-sell-services' ),
			array( $this, 'render_commission_section' ),
			'wpss_commission'
		);

		$commission_rate = \WPSellServices\Services\CommissionService::get_global_commission_rate();

		add_settings_field(
			'commission_rate',
			__( 'Commission rate (%)', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_commission',
			'wpss_commission_section',
			array(
				'option_name' => 'wpss_commission',
				'field'       => 'commission_rate',
				'min'         => 0,
				'max'         => 50,
				'step'        => 0.1,
				'default'     => 10,
				// The example uses the saved rate: a fixed "20%" read as the setting.
				'description' => sprintf(
					/* translators: 1: commission rate, 2: example order total, 3: platform share, 4: vendor share */
					__( 'Platform commission deducted from each order. At %1$s%%, a %2$s order means you keep %3$s and the vendor gets %4$s.', 'wp-sell-services' ),
					number_format_i18n( $commission_rate, floor( $commission_rate ) === $commission_rate ? 0 : 1 ), // not-money: a percentage
					wpss_format_price( 100 ),
					wpss_format_price( $commission_rate ),
					wpss_format_price( 100 - $commission_rate )
				),
			)
		);

		add_settings_field(
			'enable_vendor_rates',
			__( 'Per-vendor rates', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_commission',
			'wpss_commission_section',
			array(
				'option_name' => 'wpss_commission',
				'field'       => 'enable_vendor_rates',
				'label'       => __( 'Allow custom commission rates per vendor (configured in vendor profile)', 'wp-sell-services' ),
				'default'     => true,
				'description' => __( 'Allow setting custom commission rates per vendor in their admin profile. Per-vendor rates override the default above.', 'wp-sell-services' ),
			)
		);

		/**
		 * Register fields that belong directly above the tip commission rate.
		 *
		 * Fires whether or not tipping is on, so a switch that turns tipping on
		 * can always be shown. Settings fields render in the order they are
		 * added, which is why this is an action at this exact point rather
		 * than a hook priority for callers to guess at.
		 *
		 * @since 1.7.1
		 */
		do_action( 'wpss_register_tipping_settings' );

		// Shown only while tipping is on.
		if ( wpss_tipping_enabled() ) {
			add_settings_field(
				'tip_commission_rate',
				__( 'Tip commission rate (%)', 'wp-sell-services' ),
				array( $this, 'render_number_field' ),
				'wpss_commission',
				'wpss_commission_section',
				array(
					'option_name' => 'wpss_commission',
					'field'       => 'tip_commission_rate',
					'min'         => 0,
					'max'         => 50,
					'step'        => 0.1,
					'default'     => '',
					'description' => __( 'Cut the platform keeps on tips. Leave empty to use the main commission rate (vendors receive the same net cut as on regular orders). Set to 0 to give vendors 100% of every tip.', 'wp-sell-services' ),
				)
			);
		}

		// Payouts settings.
		register_setting(
			'wpss_payouts',
			'wpss_payouts',
			array( $this, 'sanitize_payouts_settings' )
		);

		add_settings_section(
			'wpss_payouts_section',
			__( 'Payouts', 'wp-sell-services' ),
			array( $this, 'render_payouts_section' ),
			'wpss_payouts'
		);

		// Wallet provider lives as a standalone option (single canonical key
		// read by Pro's WalletManager and this select — Basecamp #9985173976).
		// Free has no reader: the free plugin's own accessor was a second copy
		// of the same fall-through with zero callers, deleted in 1.7.0.
		register_setting(
			'wpss_payouts',
			'wpss_wallet_provider',
			array( 'sanitize_callback' => 'sanitize_key' )
		);

		add_settings_field(
			'wpss_wallet_provider',
			__( 'Wallet provider', 'wp-sell-services' ),
			array( $this, 'render_wallet_provider_field' ),
			'wpss_payouts',
			'wpss_payouts_section',
			array( 'label_for' => 'wpss_wallet_provider' )
		);

		add_settings_field(
			'min_withdrawal',
			__( 'Minimum withdrawal', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_payouts',
			'wpss_payouts_section',
			array(
				'option_name' => 'wpss_payouts',
				'field'       => 'min_withdrawal',
				'min'         => self::NUMBER_LIMITS['min_withdrawal'][0],
				'max'         => self::NUMBER_LIMITS['min_withdrawal'][1],
				'step'        => 1,
				'description' => __( 'Two rules, one number. A vendor needs at least this much in available earnings before they can request a withdrawal at all, and every individual request must also be for at least this amount. Recommended: $50-$100 for most marketplaces.', 'wp-sell-services' ),
			)
		);

		// clearance_days is stored AND enforced by EarningsService::get_summary()
		// — reads from wpss_payouts.clearance_days, used in the in_clearance
		// bucket query. (VS1 from the 1.1 order-flow audit.)
		//
		// OWNER DECISION 2026-07-23: default 0 (no hold); the owner opts in.
		// How long to hold a vendor's money is a business-policy call, not a
		// safety rail we impose — many marketplaces pay out the moment an order
		// completes and want the vendor experience to match.
		//
		// Zero is safe HERE specifically because the wallet ledger records a
		// refund-after-payout as a NEGATIVE balance that future earnings pay
		// down automatically (get_summary() deliberately does not clamp at
		// zero), so the platform never silently absorbs the loss and nobody
		// chases money already in a vendor's bank. Owners who would rather never
		// have that conversation set a refund window: 7 / 14 / 30.
		add_settings_field(
			'clearance_days',
			__( 'Clearance period (days)', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_payouts',
			'wpss_payouts_section',
			array(
				'option_name' => 'wpss_payouts',
				'field'       => 'clearance_days',
				'min'         => 0,
				'max'         => 90,
				'step'        => 1,
				'description' => trim( __( 'Days to hold earnings after an order completes, before a vendor can be paid. 0 pays out as soon as an order completes. A hold is your refund window: if a refund lands after you have already paid the vendor, their balance goes negative and future earnings clear it — a hold avoids that situation entirely. 7 = weekly, 14 = fortnightly, 30 = monthly.', 'wp-sell-services' ) . ' ' . wpss_clearance_dispute_note() ),
			)
		);

		add_settings_section(
			'wpss_auto_withdrawal_section',
			__( 'Automatic withdrawals', 'wp-sell-services' ),
			array( $this, 'render_auto_withdrawal_section' ),
			'wpss_payouts'
		);

		add_settings_field(
			'auto_withdrawal_enabled',
			__( 'Enable auto-withdrawal', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_payouts',
			'wpss_auto_withdrawal_section',
			array(
				'option_name' => 'wpss_payouts',
				'field'       => 'auto_withdrawal_enabled',
				'label'       => __( 'Automatically create withdrawal requests for high-earning vendors', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'auto_withdrawal_threshold',
			__( 'Auto-withdrawal threshold', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_payouts',
			'wpss_auto_withdrawal_section',
			array(
				'option_name' => 'wpss_payouts',
				'field'       => 'auto_withdrawal_threshold',
				'min'         => self::NUMBER_LIMITS['auto_withdrawal_threshold'][0],
				'max'         => self::NUMBER_LIMITS['auto_withdrawal_threshold'][1],
				'step'        => 50,
				'description' => __( 'A withdrawal request is created for any vendor whose available balance is above this amount, on the schedule below. You still approve and pay each request - no money leaves your account on its own. To stop, untick Enable Auto-Withdrawal above.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'auto_withdrawal_schedule',
			__( 'Auto-withdrawal schedule', 'wp-sell-services' ),
			array( $this, 'render_select_field' ),
			'wpss_payouts',
			'wpss_auto_withdrawal_section',
			array(
				'option_name' => 'wpss_payouts',
				'field'       => 'auto_withdrawal_schedule',
				'options'     => array(
					'weekly'   => __( 'Weekly (every Monday)', 'wp-sell-services' ),
					'biweekly' => __( 'Bi-weekly (1st and 15th)', 'wp-sell-services' ),
					'monthly'  => __( 'Monthly (1st of month)', 'wp-sell-services' ),
				),
				'description' => __( 'How often automatic withdrawals are processed for eligible vendors.', 'wp-sell-services' ),
			)
		);

		// Tax settings.
		register_setting(
			'wpss_tax',
			'wpss_tax',
			array( $this, 'sanitize_tax_settings' )
		);

		add_settings_section(
			'wpss_tax_section',
			__( 'Tax configuration', 'wp-sell-services' ),
			array( $this, 'render_tax_section' ),
			'wpss_tax'
		);

		// The values in force: the site's shared rules, or WPSS's own with "Use different rates" on.
		$tax_now = wpss_tax_settings();

		if ( wpss_tax_shared_with_plugins() || wpss_tax_own_rates() ) {
			add_settings_field(
				'own_rates',
				__( 'Rates for services', 'wp-sell-services' ),
				array( $this, 'render_tax_own_rates_field' ),
				'wpss_tax',
				'wpss_tax_section'
			);
		}

		add_settings_field(
			'enable_tax',
			__( 'Enable tax', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_tax',
			'wpss_tax_section',
			array(
				'option_name' => 'wpss_tax',
				'field'       => 'enable_tax',
				'label'       => __( 'Enable tax calculation on service orders', 'wp-sell-services' ),
				'value'       => $tax_now['enabled'],
				'default'     => false,
				'description' => __( 'Add tax to service orders at checkout. Milestone phases and extensions carry it on every store. On WooCommerce, Easy Digital Downloads or FluentCart, the store taxes catalog orders with its own tax settings.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'tax_label',
			__( 'Tax label', 'wp-sell-services' ),
			array( $this, 'render_text_field' ),
			'wpss_tax',
			'wpss_tax_section',
			array(
				'option_name' => 'wpss_tax',
				'field'       => 'tax_label',
				'value'       => $tax_now['label'],
				'default'     => __( 'Tax', 'wp-sell-services' ),
				'description' => __( 'Label shown to buyers at checkout and in emails (e.g., VAT, GST, Sales Tax).', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'tax_rate',
			__( 'Tax rate (%)', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_tax',
			'wpss_tax_section',
			array(
				'option_name' => 'wpss_tax',
				'field'       => 'tax_rate',
				'min'         => 0,
				'max'         => 100,
				'step'        => 0.0001,
				'value'       => $tax_now['rate'],
				'default'     => 0,
				'description' => __( 'The site rate: used where no country or state rate below matches the buyer. Decimals allowed, for example 8.875.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'tax_included',
			__( 'Prices include tax', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_tax',
			'wpss_tax_section',
			array(
				'option_name' => 'wpss_tax',
				'field'       => 'tax_included',
				'label'       => __( 'Service prices already include tax (display tax as part of price)', 'wp-sell-services' ),
				'value'       => $tax_now['inclusive'],
				'default'     => false,
				'description' => __( 'When enabled, displayed prices already include tax. When disabled, tax is added on top at checkout.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'tax_tips',
			__( 'Tax tips', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_tax',
			'wpss_tax_section',
			array(
				'option_name' => 'wpss_tax',
				'field'       => 'tax_tips',
				'label'       => __( 'Charge tax on tips', 'wp-sell-services' ),
				'default'     => false,
				'description' => __( 'Milestone phases and extensions are taxed like the order they belong to. Tips are not taxed unless you turn this on; many tax authorities treat a tip as a gift, so check with your accountant.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'rules',
			__( 'Rates by country and state', 'wp-sell-services' ),
			array( $this, 'render_tax_rules_field' ),
			'wpss_tax',
			'wpss_tax_section',
			// Full row width: a narrow settings column cut state names and stacked each tax (10618778464).
			array(
				'rules'   => $tax_now['rules'],
				'enabled' => $tax_now['enabled'],
				'class'   => 'wpss-field--wide',
			)
		);

		// Seller details: printed on invoices; the country decides the EU reverse charge.
		add_settings_section(
			'wpss_business_section',
			__( 'Business details', 'wp-sell-services' ),
			array( $this, 'render_business_section' ),
			'wpss_tax'
		);

		$business_fields = array(
			'name'       => array( __( 'Business name', 'wp-sell-services' ), 'text', __( 'The legal name printed on invoices as the seller.', 'wp-sell-services' ) ),
			'address'    => array( __( 'Address', 'wp-sell-services' ), 'textarea', '' ),
			'country'    => array( __( 'Country', 'wp-sell-services' ), 'country', __( 'Where the business is registered. Needed for the EU reverse charge; until it is set, EU business buyers are taxed like everyone else.', 'wp-sell-services' ) ),
			'tax_number' => array( __( 'Tax number', 'wp-sell-services' ), 'text', __( 'Your VAT, GST or sales tax registration number, printed on invoices.', 'wp-sell-services' ) ),
			'email'      => array( __( 'Email', 'wp-sell-services' ), 'email', '' ),
			'phone'      => array( __( 'Phone', 'wp-sell-services' ), 'text', '' ),
		);
		add_settings_field(
			'invoice_prefix',
			__( 'Invoice number prefix', 'wp-sell-services' ),
			array( $this, 'render_text_field' ),
			'wpss_tax',
			'wpss_business_section',
			array(
				'option_name' => 'wpss_tax',
				'field'       => 'invoice_prefix',
				'default'     => 'INV-',
				'description' => __( 'Printed before the number on every invoice, for example INV-000042. Changing it affects new invoices only.', 'wp-sell-services' ),
			)
		);

		foreach ( $business_fields as $key => $field ) {
			add_settings_field(
				'business_' . $key,
				$field[0],
				array( $this, 'render_business_field' ),
				'wpss_tax',
				'wpss_business_section',
				array(
					'key'         => $key,
					'type'        => $field[1],
					'description' => $field[2],
					'label_for'   => 'wpss-business-' . $key,
				)
			);
		}

		// Vendor settings.
		register_setting(
			'wpss_vendor',
			'wpss_vendor',
			array( $this, 'sanitize_vendor_settings' )
		);

		add_settings_section(
			'wpss_vendor_section',
			__( 'Vendor settings', 'wp-sell-services' ),
			array( $this, 'render_vendor_section' ),
			'wpss_vendor'
		);

		add_settings_field(
			'vendor_registration',
			__( 'Vendor registration', 'wp-sell-services' ),
			array( $this, 'render_select_field' ),
			'wpss_vendor',
			'wpss_vendor_section',
			array(
				'option_name' => 'wpss_vendor',
				'field'       => 'vendor_registration',
				'options'     => array(
					'open'     => __( 'Open (any member can start selling at once)', 'wp-sell-services' ),
					'approval' => __( 'Requires approval', 'wp-sell-services' ),
					'closed'   => __( 'Closed (admin only)', 'wp-sell-services' ),
				),
			)
		);

		add_settings_field(
			'max_services_per_vendor',
			__( 'Max services per vendor', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_vendor',
			'wpss_vendor_section',
			array(
				'option_name' => 'wpss_vendor',
				'field'       => 'max_services_per_vendor',
				'min'         => 0,
				'max'         => 100,
				'description' => __( 'Maximum services each vendor can publish. Set to 0 for unlimited. Vendors see an error when they reach the limit.', 'wp-sell-services' ),
			)
		);

		// Vendor verification is not yet implemented — setting removed to avoid confusion.

		add_settings_field(
			'require_service_moderation',
			__( 'Service moderation', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_vendor',
			'wpss_vendor_section',
			array(
				'option_name' => 'wpss_vendor',
				'field'       => 'require_service_moderation',
				'label'       => __( 'Require admin approval before services are published', 'wp-sell-services' ),
				'description' => __( 'New services require admin approval before becoming visible to buyers. Manage pending services in the Moderation page.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'signup_notify_admin',
			__( 'Sign-up notice', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_vendor',
			'wpss_vendor_section',
			array(
				'option_name' => 'wpss_vendor',
				'field'       => 'signup_notify_admin',
				'label'       => __( 'Email the site admin when someone signs up through the plugin', 'wp-sell-services' ),
				'description' => __( 'The same "New user registration" email WordPress sends for its own sign-up form.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'verify_email_for_vendors',
			__( 'Verify email before selling', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_vendor',
			'wpss_vendor_section',
			array(
				'option_name' => 'wpss_vendor',
				'field'       => 'verify_email_for_vendors',
				'label'       => __( 'Members who sign up here must confirm their email before they can become vendors', 'wp-sell-services' ),
				'description' => __( 'Off: sign-up works as before. On: new members get a confirmation link, and the Start selling button asks them to use it first. Members who joined earlier are not affected.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'application_fields',
			__( 'Vendor application questions', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_vendor',
			'wpss_vendor_section',
			array(
				'option_name' => 'wpss_vendor',
				'field'       => 'application_fields',
				'label'       => __( 'Ask applicants what they sell', 'wp-sell-services' ),
				'description' => __( 'Off: members become vendors with one click. On: the Start selling panel asks for a tagline and a short description, which you see on the Vendors screen when you approve.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'suspended_money_access',
			__( 'Suspended vendors and earnings', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_vendor',
			'wpss_vendor_section',
			array(
				'option_name' => 'wpss_vendor',
				'field'       => 'suspended_money_access',
				'label'       => __( 'Let suspended vendors view their earnings and request withdrawals', 'wp-sell-services' ),
				'description' => __( 'Off: a suspended vendor keeps Sales Orders only, and money already earned is held until you reactivate them or pay it by hand. On: they can still see their balance, request a withdrawal and update payout details. You still approve every withdrawal.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			're_review_live_edits',
			__( 'Re-review live edits', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_vendor',
			'wpss_vendor_section',
			array(
				'option_name' => 'wpss_vendor',
				'field'       => 're_review_live_edits',
				'label'       => __( 'Send a live service back for approval when its vendor edits it', 'wp-sell-services' ),
				'description' => __( 'Off: once a service is approved, its edits stay live. On: every edit takes it offline until you approve it again. New services always wait for approval when moderation is on.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'moderate_reviews',
			__( 'Review moderation', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_vendor',
			'wpss_vendor_section',
			array(
				'option_name' => 'wpss_vendor',
				'field'       => 'moderate_reviews',
				'label'       => __( 'Hold new reviews for admin approval before they are published', 'wp-sell-services' ),
				'description' => __( 'New reviews land as pending and appear on the Review Moderation page until approved.', 'wp-sell-services' ),
			)
		);

		// Checkout billing fields. Owner picks which of the twelve are collected
		// (Basecamp #10159633185).
		register_setting(
			'wpss_checkout',
			'wpss_billing_field_settings',
			array( $this, 'sanitize_billing_field_settings' )
		);

		// Offline payment proof (Basecamp #10194890682).
		register_setting(
			'wpss_orders',
			'wpss_offline_receipt_settings',
			array( $this, 'sanitize_offline_receipt_settings' )
		);

		// Order settings.
		register_setting(
			'wpss_orders',
			'wpss_orders',
			array( $this, 'sanitize_order_settings' )
		);

		add_settings_section(
			'wpss_orders_section',
			__( 'Orders', 'wp-sell-services' ),
			array( $this, 'render_orders_section' ),
			'wpss_orders'
		);

		add_settings_field(
			'cancel_window_hours',
			__( 'Buyer cancellation window (hours)', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_orders',
			'wpss_orders_section',
			array(
				'option_name' => 'wpss_orders',
				'field'       => 'cancel_window_hours',
				'min'         => self::NUMBER_LIMITS['cancel_window_hours'][0],
				'max'         => self::NUMBER_LIMITS['cancel_window_hours'][1],
				'description' => __( 'Hours after work starts during which a buyer can ask to cancel an in-progress order, if nothing has been delivered. The vendor still answers the request. Set to 0 to turn it off; buyers then use a dispute.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'auto_complete_days',
			__( 'Auto-complete days', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_orders',
			'wpss_orders_section',
			array(
				'option_name' => 'wpss_orders',
				'field'       => 'auto_complete_days',
				'min'         => self::NUMBER_LIMITS['auto_complete_days'][0],
				'max'         => self::NUMBER_LIMITS['auto_complete_days'][1],
				'description' => __( 'Days after vendor submits delivery before the order auto-completes if buyer does not respond. Set to 0 to require buyer action.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'wpss_billing_fields',
			__( 'Checkout billing fields', 'wp-sell-services' ),
			array( $this, 'render_billing_fields_field' ),
			'wpss_checkout',
			'wpss_checkout_section'
		);

		add_settings_field(
			'wpss_offline_receipts',
			__( 'Offline payment proof', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_orders',
			'wpss_orders_section',
			array(
				'option_name' => 'wpss_offline_receipt_settings',
				'field'       => 'enabled',
				'id'          => 'wpss-offline-receipts-enabled',
				'label'       => __( 'Let buyers upload proof of an offline payment for an admin to verify', 'wp-sell-services' ),
				'default'     => false,
				'description' => __( 'A buyer paying by bank transfer can attach a receipt to their order. An admin reviews it and either approves it — which marks the order paid — or rejects it with a reason so the buyer can try again. Off by default: a marketplace taking only card payments should not see an upload box it will never use.', 'wp-sell-services' ),
			)
		);

		// Revision limits are defined per-package in service packages, not as a global setting.

		add_settings_field(
			'allow_disputes',
			__( 'Allow disputes', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_orders',
			'wpss_disputes_section',
			array(
				'option_name' => 'wpss_orders',
				'field'       => 'allow_disputes',
				'label'       => __( 'Allow buyers to open disputes on orders', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'dispute_window_days',
			__( 'Dispute window (days)', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_orders',
			'wpss_disputes_section',
			array(
				'option_name' => 'wpss_orders',
				'field'       => 'dispute_window_days',
				'min'         => self::NUMBER_LIMITS['dispute_window_days'][0],
				'max'         => self::NUMBER_LIMITS['dispute_window_days'][1],
				'description' => __( 'Days after order completion during which buyers can open a dispute. After this window, disputes are locked.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'auto_dispute_late_days',
			__( 'Auto-dispute late orders (days)', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_orders',
			'wpss_disputes_section',
			array(
				'option_name' => 'wpss_orders',
				'field'       => 'auto_dispute_late_days',
				'min'         => self::NUMBER_LIMITS['auto_dispute_late_days'][0],
				'max'         => self::NUMBER_LIMITS['auto_dispute_late_days'][1],
				'description' => __( 'Automatically open a dispute if delivery is overdue by this many days past the deadline. Set to 0 to disable.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'allow_late_requirements',
			__( 'Late requirements submission', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_orders',
			'wpss_orders_section',
			array(
				'option_name' => 'wpss_orders',
				'field'       => 'allow_late_requirements',
				'label'       => __( 'Allow buyers to submit requirements after work has started', 'wp-sell-services' ),
				'description' => __( 'If enabled, buyers can submit requirements even if the order is already in progress without them.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'requirements_timeout_days',
			__( 'Requirements timeout (days)', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_orders',
			'wpss_orders_section',
			array(
				'option_name' => 'wpss_orders',
				'field'       => 'requirements_timeout_days',
				'min'         => self::NUMBER_LIMITS['requirements_timeout_days'][0],
				'max'         => self::NUMBER_LIMITS['requirements_timeout_days'][1],
				'description' => __( 'Days to wait for buyer to submit requirements before the order auto-starts or auto-cancels (see next setting). Set to 0 to disable.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'auto_start_on_timeout',
			__( 'Auto-start on timeout', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_orders',
			'wpss_orders_section',
			array(
				'option_name' => 'wpss_orders',
				'field'       => 'auto_start_on_timeout',
				'label'       => __( 'Auto-start order when requirements timeout is reached', 'wp-sell-services' ),
				'description' => __( 'If enabled, the order starts without requirements. If disabled, the order is cancelled instead.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'review_window_days',
			__( 'Review window (days)', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_orders',
			'wpss_orders_section',
			array(
				'option_name' => 'wpss_orders',
				'field'       => 'review_window_days',
				'min'         => self::NUMBER_LIMITS['review_window_days'][0],
				'max'         => self::NUMBER_LIMITS['review_window_days'][1],
				'description' => __( 'Days after an order completes during which the buyer can leave a review. Set to 0 for no limit.', 'wp-sell-services' ),
			)
		);

		// Notification settings.
		register_setting(
			'wpss_notifications',
			'wpss_notifications',
			array( $this, 'sanitize_notification_settings' )
		);

		// Delivery behaviour, as opposed to which types are switched on.
		//
		// This option was read by wpss_should_skip_message_email() and by the
		// message-email delay, and registered nowhere - so neither could be
		// changed from the screen. A setting nothing can write is a setting
		// nobody has.
		register_setting(
			'wpss_notifications',
			'wpss_notification_settings',
			array( $this, 'sanitize_notification_delivery_settings' )
		);

		add_settings_section(
			'wpss_notification_delivery_section',
			__( 'Message email delivery', 'wp-sell-services' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Message emails are the most frequent mail the marketplace sends - one per message on every active order. These two settings cut the ones nobody needed.', 'wp-sell-services' ) . '</p>';
			},
			'wpss_notifications'
		);

		add_settings_field(
			'skip_message_email_when_online',
			__( 'Skip when they are already here', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_notifications',
			'wpss_notification_delivery_section',
			array(
				'option_name' => 'wpss_notification_settings',
				'field'       => 'skip_message_email_when_online',
				'label'       => __( 'Do not email a message to someone who is browsing the site right now', 'wp-sell-services' ),
				'default'     => true,
				'description' => __( 'Presence is read from recent activity. On a quiet site where that is sparse, turn this off if members report missing message emails.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'message_email_delay_minutes',
			__( 'Hold message emails for', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_notifications',
			'wpss_notification_delivery_section',
			array(
				'option_name' => 'wpss_notification_settings',
				'field'       => 'message_email_delay_minutes',
				'default'     => 0,
				'min'         => 0,
				'max'         => 120,
				'description' => __( 'Minutes to wait before sending, up to 120. When the wait is over the email is sent only if the conversation is still unread. Set to 0 to send immediately. A held email needs background jobs (WP-Cron) to run; if they stop, a warning appears at the top of the plugin screens.', 'wp-sell-services' ),
			)
		);

		// Grouped by who receives the email, each with when it is sent
		// (Basecamp 10337154229): 30 look-alike toggles in one list, with
		// "Tip Received" and "Tip Receipt" impossible to tell apart. The option
		// keys are unchanged. A type an add-on registers without a group lands
		// under "More emails".
		$email_groups = array(
			'buyer'  => __( 'Emails to buyers', 'wp-sell-services' ),
			'vendor' => __( 'Emails to vendors', 'wp-sell-services' ),
			'both'   => __( 'Emails to buyer and vendor', 'wp-sell-services' ),
			'admin'  => __( 'Emails to you', 'wp-sell-services' ),
			'other'  => __( 'More emails', 'wp-sell-services' ),
		);

		$email_meta  = $this->get_notification_recipients();
		$used_groups = array();
		foreach ( array_keys( $this->get_notification_types() ) as $type ) {
			$used_groups[ $email_meta[ $type ][0] ?? 'other' ] = true;
		}

		foreach ( $email_groups as $group_key => $group_title ) {
			// An empty group would print a heading over nothing.
			if ( isset( $used_groups[ $group_key ] ) ) {
				add_settings_section(
					'wpss_notifications_section_' . $group_key,
					$group_title,
					'__return_empty_string',
					'wpss_notifications'
				);
			}
		}

		foreach ( $this->get_notification_types() as $key => $label ) {
			$meta = $email_meta[ $key ] ?? array( 'other', '' );

			add_settings_field(
				'notify_' . $key,
				$label,
				array( $this, 'render_checkbox_field' ),
				'wpss_notifications',
				'wpss_notifications_section_' . $meta[0],
				array(
					'option_name' => 'wpss_notifications',
					'field'       => 'notify_' . $key,
					'label'       => sprintf(
						/* translators: %s: notification type */
						__( 'Send email for %s', 'wp-sell-services' ),
						strtolower( $label )
					),
					'description' => $meta[1],
					'default'     => true,
				)
			);
		}

		// Pages settings.
		register_setting(
			'wpss_pages',
			'wpss_pages',
			array( $this, 'sanitize_pages_settings' )
		);

		add_settings_section(
			'wpss_pages_section',
			__( 'Pages', 'wp-sell-services' ),
			array( $this, 'render_pages_section' ),
			'wpss_pages'
		);

		// Every key here must also appear in sanitize_pages_settings()'s
		// $page_keys, or saving this panel drops it from the option.
		//
		// `vendors_page` and `cart` were both readable and unwritable before:
		// the vendors page had no field at all (so `wpss_pages['vendors_page']`
		// could never be set by anyone) and the cart page was seeded by the
		// installer but missing from the save whitelist, so the first save of
		// this panel deleted it with no way to put it back.
		// The panel iterates the page registry, so a key added through the
		// wpss_page_definitions filter gets a mapping field automatically
		// instead of being creatable but unmappable.
		//
		// The field label describes the mapping ("Services Page"); the page
		// title is what the page will actually be called ("Services"). Where
		// the two differ the label is overridden below -- anything else falls
		// back to the registry title.
		$page_definitions = wpss_get_page_definitions();

		$page_labels = array(
			'services_page' => __( 'Services page', 'wp-sell-services' ),
			'vendors_page'  => __( 'Vendors directory', 'wp-sell-services' ),
		);

		$pages = array();

		foreach ( $page_definitions as $page_key => $page_definition ) {
			$pages[ $page_key ] = $page_labels[ $page_key ] ?? $page_definition['title'];
		}

		// Hide the "Become a Vendor" mapping when vendor registration is closed.
		$pages_vendor_settings   = get_option( 'wpss_vendor', array() );
		$pages_registration_mode = $pages_vendor_settings['vendor_registration'] ?? 'open';

		if ( 'closed' === $pages_registration_mode ) {
			unset( $pages['become_vendor'] );
		}

		foreach ( $pages as $key => $label ) {
			add_settings_field(
				$key,
				$label,
				array( $this, 'render_page_select_field' ),
				'wpss_pages',
				'wpss_pages_section',
				array(
					'option_name' => 'wpss_pages',
					'field'       => $key,
					'page_title'  => $page_definitions[ $key ]['title'] ?? $label,
				)
			);
		}

		// Advanced settings.
		register_setting(
			'wpss_advanced',
			'wpss_advanced',
			array( $this, 'sanitize_advanced_settings' )
		);

		add_settings_section(
			'wpss_advanced_section',
			__( 'System', 'wp-sell-services' ),
			array( $this, 'render_advanced_section' ),
			'wpss_advanced'
		);

		add_settings_field(
			'delete_data_on_uninstall',
			__( 'Delete data on uninstall', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_advanced',
			'wpss_advanced_section',
			array(
				'option_name' => 'wpss_advanced',
				'field'       => 'delete_data_on_uninstall',
				'label'       => __( 'Delete all plugin data when uninstalling', 'wp-sell-services' ),
				'description' => __( 'Applies only when the plugin is deleted from the Plugins screen, not on deactivation. Removes the plugin\'s own tables, posts, options, user meta and uploaded files: every order, delivery, message, dispute, review, vendor profile, wallet ledger, withdrawal and setting the plugin created. There is no undo. The pages mapped under Settings > Pages are left in place, because they may hold content you wrote. Delete them by hand if you no longer want them.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'enable_debug_mode',
			__( 'Debug mode', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_advanced',
			'wpss_advanced_section',
			array(
				'option_name' => 'wpss_advanced',
				'field'       => 'enable_debug_mode',
				'label'       => __( 'Enable debug logging', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'max_file_size',
			__( 'Max file upload size (MB)', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_advanced',
			'wpss_advanced_section',
			array(
				'option_name' => 'wpss_advanced',
				'field'       => 'max_file_size',
				'min'         => self::NUMBER_LIMITS['max_file_size'][0],
				'max'         => self::NUMBER_LIMITS['max_file_size'][1],
				'step'        => 1,
				'description' => __( 'Maximum file size in megabytes for uploads.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'allowed_file_types',
			__( 'Allowed file types', 'wp-sell-services' ),
			array( $this, 'render_text_field' ),
			'wpss_advanced',
			'wpss_advanced_section',
			array(
				'option_name' => 'wpss_advanced',
				'field'       => 'allowed_file_types',
				'description' => __( 'Comma-separated list of allowed file extensions.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'wpss_trusted_proxies',
			__( 'Trusted proxies', 'wp-sell-services' ),
			array( $this, 'render_trusted_proxies_field' ),
			'wpss_advanced',
			'wpss_advanced_section',
			array( 'label_for' => 'wpss_trusted_proxies' )
		);

		// Realtime (WebSocket) settings.
		register_setting(
			'wpss_realtime',
			'wpss_realtime_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_realtime_settings' ),
			)
		);

		add_settings_section(
			'wpss_realtime_section',
			__( 'Real-time (WebSockets)', 'wp-sell-services' ),
			array( $this, 'render_realtime_section' ),
			'wpss_realtime'
		);

		add_settings_field(
			'enabled',
			__( 'Enable real-time updates', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_realtime',
			'wpss_realtime_section',
			array(
				'option_name' => 'wpss_realtime_settings',
				'field'       => 'enabled',
				'id'          => 'wpss-realtime-enabled',
				'label'       => __( 'Push live messages and notifications to logged-in users over WebSockets', 'wp-sell-services' ),
				'default'     => false,
			)
		);

		add_settings_field(
			'app_id',
			__( 'App ID', 'wp-sell-services' ),
			array( $this, 'render_text_field' ),
			'wpss_realtime',
			'wpss_realtime_section',
			array(
				'option_name' => 'wpss_realtime_settings',
				'field'       => 'app_id',
				'id'          => 'wpss-realtime-app-id',
				'default'     => '',
				'description' => __( 'The application ID from your Pusher.com app or Soketi configuration.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'key',
			__( 'Key', 'wp-sell-services' ),
			array( $this, 'render_text_field' ),
			'wpss_realtime',
			'wpss_realtime_section',
			array(
				'option_name' => 'wpss_realtime_settings',
				'field'       => 'key',
				'default'     => '',
				'description' => __( 'The publishable app key. This is shared with browsers; it cannot publish events on its own.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'secret',
			__( 'Secret', 'wp-sell-services' ),
			array( $this, 'render_secret_field' ),
			'wpss_realtime',
			'wpss_realtime_section',
			array(
				'option_name' => 'wpss_realtime_settings',
				'field'       => 'secret',
				'label'       => __( 'Realtime app secret', 'wp-sell-services' ),
				'description' => __( 'The app secret used to sign events and channel authorizations. Never sent to browsers.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'host',
			__( 'Host', 'wp-sell-services' ),
			array( $this, 'render_text_field' ),
			'wpss_realtime',
			'wpss_realtime_section',
			array(
				'option_name' => 'wpss_realtime_settings',
				'field'       => 'host',
				'default'     => '',
				'description' => __( 'Leave empty for Pusher.com, or enter your self-hosted Pusher-compatible (Soketi) server hostname, e.g. wss-server.example.com.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'cluster',
			__( 'Cluster', 'wp-sell-services' ),
			array( $this, 'render_text_field' ),
			'wpss_realtime',
			'wpss_realtime_section',
			array(
				'option_name' => 'wpss_realtime_settings',
				'field'       => 'cluster',
				'default'     => 'mt1',
				'description' => __( 'Pusher.com cluster (e.g. mt1, eu, ap2). Ignored when a custom host is set.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'port',
			__( 'Port', 'wp-sell-services' ),
			array( $this, 'render_number_field' ),
			'wpss_realtime',
			'wpss_realtime_section',
			array(
				'option_name' => 'wpss_realtime_settings',
				'field'       => 'port',
				'default'     => 443,
				'min'         => 1,
				'max'         => 65535,
				'step'        => 1,
				'description' => __( 'Server port. 443 for Pusher.com and TLS-terminated Soketi servers.', 'wp-sell-services' ),
			)
		);

		add_settings_field(
			'use_tls',
			__( 'Use TLS', 'wp-sell-services' ),
			array( $this, 'render_checkbox_field' ),
			'wpss_realtime',
			'wpss_realtime_section',
			array(
				'option_name' => 'wpss_realtime_settings',
				'field'       => 'use_tls',
				'label'       => __( 'Connect over TLS (wss/https) - recommended', 'wp-sell-services' ),
				'default'     => true,
			)
		);

		// Last, so a tab's own section comes before the tuning sections added
		// to it: Orders & Disputes opened on "Dispute Settings" because this
		// registered the disputes section before the orders one.
		$this->register_tuning_settings();
	}

	/**
	 * Render settings page.
	 *
	 * Uses Pattern A (sidebar + hash routing). All tab sections are rendered
	 * at once; JavaScript shows/hides sections based on the URL hash.
	 *
	 * @return void
	 */
	public function render(): void {
		// Guard on the SAME capability the menu registers this page under
		// (Admin::add_admin_menu uses `wpss_manage_settings`). Guarding on
		// `manage_options` instead meant a role granted only
		// `wpss_manage_settings` saw the menu item, clicked it, and got a
		// completely blank page with no explanation. Administrators are
		// unaffected — they hold both.
		if ( ! current_user_can( 'wpss_manage_settings' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to manage these settings.', 'wp-sell-services' ),
				esc_html__( 'Permission denied.', 'wp-sell-services' ),
				array( 'response' => 403 )
			);
		}

		$this->init_tabs();

		$core_tabs = $this->get_core_tabs();
		?>
		<div class="wrap wpss-admin">
			<div class="wpss-page-header">
				<div class="wpss-page-header__left">
					<h1 class="wpss-page-header__title">
						<i data-lucide="settings" class="wpss-icon--sm"></i>
						<?php echo esc_html__( 'WP Sell Services settings', 'wp-sell-services' ); ?>
					</h1>
					<p class="wpss-page-header__desc">
						<?php echo esc_html__( 'Configure your service marketplace.', 'wp-sell-services' ); ?>
					</p>
				</div>
			</div>

			<div class="wpss-settings-wrap">
				<?php $this->render_sidebar(); ?>

				<div class="wpss-settings-content">
					<?php
					foreach ( $this->tabs as $tab_key => $tab_label ) {
						echo '<div class="wpss-settings-section" id="section-' . esc_attr( $tab_key ) . '">';
						$this->render_tab_content( $tab_key, $core_tabs );
						echo '</div>';
					}
					?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the sidebar navigation.
	 *
	 * @return void
	 */
	private function render_sidebar(): void {
		$grouped_tabs = $this->get_grouped_tabs();
		$group_labels = $this->get_group_labels();
		$icon_map     = $this->get_icon_map();
		$core_tabs    = $this->get_core_tabs();
		?>
		<div class="wpss-settings-sidebar">
			<div class="wpss-settings-sidebar__brand">
				<span class="wpss-settings-sidebar__logo">
					<i data-lucide="shopping-bag"></i>
				</span>
				<div>
					<strong><?php echo esc_html( wpss_get_platform_name() ); ?></strong>
					<span><?php esc_html_e( 'Settings', 'wp-sell-services' ); ?></span>
				</div>
			</div>

			<?php foreach ( $grouped_tabs as $group_name => $group_tabs ) : ?>
				<?php if ( empty( $group_tabs ) ) : ?>
					<?php continue; ?>
				<?php endif; ?>
				<div class="wpss-settings-nav-group">
					<span class="wpss-settings-nav-group__label">
						<?php echo esc_html( $group_labels[ $group_name ] ?? strtoupper( $group_name ) ); ?>
					</span>
					<?php foreach ( $group_tabs as $tab_key => $tab_label ) : ?>
						<?php
						$icon   = $icon_map[ $tab_key ] ?? 'puzzle';
						$is_pro = ! in_array( $tab_key, $core_tabs, true );
						?>
						<a class="wpss-settings-nav-item"
							href="#<?php echo esc_attr( $tab_key ); ?>"
							data-section="<?php echo esc_attr( $tab_key ); ?>">
							<i data-lucide="<?php echo esc_attr( $icon ); ?>"></i>
							<?php echo esc_html( $tab_label ); ?>
							<?php // The badge is an upsell: with Pro active the tab is simply a tab. ?>
							<?php if ( $is_pro && ! defined( 'WPSS_PRO_VERSION' ) ) : ?>
								<span class="wpss-pro-badge"><?php esc_html_e( 'Pro', 'wp-sell-services' ); ?></span>
							<?php endif; ?>
						</a>
					<?php endforeach; ?>
				</div>
			<?php endforeach; ?>

			<div class="wpss-settings-nav-group" style="margin-top:auto;padding-top:12px;border-top:1px solid var(--wpss-admin-border);">
				<a class="wpss-settings-nav-item" href="<?php echo esc_url( wpss_docs_url() ); ?>" target="_blank" rel="noopener noreferrer" style="color:var(--wpss-admin-text-light);">
					<i data-lucide="book-open"></i>
					<?php esc_html_e( 'Documentation', 'wp-sell-services' ); ?>
				</a>
				<?php if ( ! defined( 'WPSS_PRO_VERSION' ) ) : ?>
					<a class="wpss-settings-nav-item" href="<?php echo esc_url( wpss_pro_upgrade_url() ); ?>" target="_blank" rel="noopener noreferrer" style="color:#EA580C;font-weight:600;">
						<i data-lucide="zap"></i>
						<?php esc_html_e( 'Get Pro', 'wp-sell-services' ); ?>
					</a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the content for a single tab.
	 *
	 * @param string        $tab_key   Tab identifier.
	 * @param array<string> $core_tabs List of core (non-Pro) tab slugs.
	 * @return void
	 */
	private function render_tab_content( string $tab_key, array $core_tabs ): void {
		if ( ! in_array( $tab_key, $core_tabs, true ) ) {
			/**
			 * Fires when rendering a custom settings tab added by Pro or extensions.
			 *
			 * @since 1.2.0
			 *
			 * @param string $tab_key The active tab slug.
			 */
			do_action( 'wpss_settings_tab_' . $tab_key );
			return;
		}

		switch ( $tab_key ) {
			case 'general':
				$this->render_general_tab();
				break;
			case 'checkout':
				$this->render_tab_sections(
					'checkout',
					array(
						array(
							'id'           => 'checkout',
							'title'        => __( 'Checkout', 'wp-sell-services' ),
							'description'  => __( 'What buyers see and give when they pay.', 'wp-sell-services' ),
							'option_group' => 'wpss_checkout',
							'settings_id'  => 'wpss_checkout',
						),
					)
				);
				break;
			case 'integrations':
				$this->render_tab_sections(
					'integrations',
					array(
						array(
							'id'           => 'realtime',
							'title'        => __( 'Real-time (WebSockets)', 'wp-sell-services' ),
							'description'  => __( 'Push live messages and notifications to logged-in users. Works with Pusher.com or any self-hosted Pusher-compatible server such as Soketi.', 'wp-sell-services' ),
							'option_group' => 'wpss_realtime',
							'settings_id'  => 'wpss_realtime',
						),
					)
				);
				break;
			case 'pages':
				$this->render_pages_tab();
				break;
			case 'features':
				$this->render_features_tab();
				break;
			case 'payments':
				$this->render_payments_tab();
				break;
			case 'commission':
				$this->render_commission_tab();
				break;
			case 'payouts':
				$this->render_payouts_tab();
				break;
			case 'vendor':
				$this->render_vendor_tab();
				break;
			case 'orders':
				$this->render_orders_tab();
				break;
			case 'emails':
				$this->render_emails_tab();
				break;
			case 'advanced':
				$this->render_advanced_tab();
				break;
		}
	}

	/**
	 * Render the General tab wrapped in a card.
	 *
	 * @return void
	 */
	private function render_general_tab(): void {
		?>
		<?php // The "General Settings" section heads this card; a card head repeated it. ?>
		<div class="wpss-card">
			<div class="wpss-card__body">
				<form method="post" action="options.php">
					<?php
					settings_fields( 'wpss_general' );
					do_settings_sections( 'wpss_general' );
					?>
					<div class="wpss-settings-section__footer">
						<?php submit_button( __( 'Save general settings', 'wp-sell-services' ), 'primary', 'submit', false, array( 'id' => 'wpss-save-general' ) ); ?>
					</div>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Pages tab wrapped in a card.
	 *
	 * @return void
	 */
	private function render_pages_tab(): void {
		?>
		<?php // The "Pages" section heads this card; a card head repeated it. ?>
		<div class="wpss-card">
			<div class="wpss-card__body">
				<form method="post" action="options.php">
					<?php
					settings_fields( 'wpss_pages' );
					do_settings_sections( 'wpss_pages' );
					?>
					<div class="wpss-settings-section__footer">
						<?php submit_button( __( 'Save page settings', 'wp-sell-services' ), 'primary', 'submit', false, array( 'id' => 'wpss-save-pages' ) ); ?>
					</div>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Payment Gateways tab — how money comes IN.
	 *
	 * Gateways only. Commission/tax moved to the Commission &amp; Tax tab and
	 * withdrawal config to the Payouts tab: this one panel used to carry all
	 * three plus every gateway, which meant eight independent forms and eight
	 * save buttons on a single screen, where editing across two cards silently
	 * discarded whichever you did not save.
	 *
	 * @return void
	 */
	private function render_payments_tab(): void {
		echo '<div class="wpss-settings-subhead">';
		echo '<h2 class="wpss-settings-subhead__title">' . esc_html__( 'Payment gateways', 'wp-sell-services' ) . '</h2>';
		if ( wpss_uses_standalone_payments() ) {
			echo '<p class="wpss-settings-subhead__desc">' . esc_html__( 'Configure how buyers pay for services. Each gateway can be enabled independently.', 'wp-sell-services' ) . '</p>';
		}
		echo '</div>';

		$this->render_gateway_cards();

		/**
		 * Legacy payments-sections hook.
		 *
		 * Kept firing HERE so extensions written against the old single
		 * "Payments" tab keep rendering after the split. Free + Pro ship
		 * version-locked, so Pro's own renderers move to the precise
		 * wpss_settings_sections_commission / _payouts hooks below; this remains
		 * for third-party code.
		 *
		 * @since 1.1.0
		 */
		do_action( 'wpss_settings_sections_payments', $this );
	}

	/**
	 * Render the Commission &amp; Tax tab — what the platform KEEPS.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	private function render_commission_tab(): void {
		$this->render_tab_sections(
			'commission',
			array(
				array(
					'id'           => 'commission',
					'title'        => __( 'Platform commission', 'wp-sell-services' ),
					'description'  => __( 'Configure the platform commission deducted from vendor earnings.', 'wp-sell-services' ),
					'option_group' => 'wpss_commission',
					'settings_id'  => 'wpss_commission',
				),
				array(
					'id'           => 'tax',
					'title'        => __( 'Tax configuration', 'wp-sell-services' ),
					'description'  => __( 'Configure tax calculation for services.', 'wp-sell-services' ),
					'option_group' => 'wpss_tax',
					'settings_id'  => 'wpss_tax',
				),
			)
		);
	}

	/**
	 * Render the Payouts tab — how money goes OUT to vendors.
	 *
	 * Sits next to the Withdrawals screen in the admin's mental model: this is
	 * where the rules are set, that is where the batch is worked. Previously
	 * buried inside "Payments", so an owner looking for payout configuration
	 * had to guess it lived under the tab about taking payments.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	private function render_payouts_tab(): void {
		$this->render_tab_sections(
			'payouts',
			array(
				array(
					'id'           => 'payouts',
					'title'        => __( 'Payouts', 'wp-sell-services' ),
					'description'  => __( 'Configure vendor withdrawal and payout settings.', 'wp-sell-services' ),
					'option_group' => 'wpss_payouts',
					'settings_id'  => 'wpss_payouts',
				),
			)
		);

		// A card, like every other direct child of a settings panel.
		$this->render_single_section(
			array(
				'id'       => 'payout-batches',
				'title'    => __( 'Payout batches', 'wp-sell-services' ),
				'callback' => static function (): void {
					printf(
						'<p class="description wpss-settings-crosslink">%s</p>',
						wp_kses_post(
							sprintf(
								/* translators: %s: link to the Withdrawals admin screen. */
								__( 'Work the payout batch itself on the %s screen.', 'wp-sell-services' ),
								'<a href="' . esc_url( admin_url( 'admin.php?page=wpss-withdrawals' ) ) . '">' . esc_html__( 'Withdrawals', 'wp-sell-services' ) . '</a>'
							)
						)
					);
				},
			)
		);
	}

	/**
	 * Render the consolidated payment-gateway cards.
	 *
	 * One collapsible card per registered gateway, described by the gateway's
	 * own get_settings_card(). wpss_gateway_cards and
	 * wpss_settings_sections_gateways stay for panels that are not gateways.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private function render_gateway_cards(): void {
		// When a cart plugin owns payment, say so before showing anything else.
		//
		// These gateways are for the standalone rail. With WooCommerce (or EDD,
		// FluentCart, SureCart) active, that plugin takes the money and none of
		// this is used - but the screen still rendered enabled toggles and key
		// fields, so an owner could configure Stripe here, see it saved, and
		// reasonably believe their store was taking card payments through it.
		// A saved setting that silently does nothing is worse than one that is
		// not offered.
		if ( ! wpss_uses_standalone_payments() ) {
			$adapter = wpss_get_ecommerce_adapter();
			$rail    = $adapter ? $adapter->get_name() : __( 'your store plugin', 'wp-sell-services' );

			printf(
				'<div class="notice notice-info inline wpss-gateway-notice"><p><strong>%s</strong> %s</p><p>%s</p></div>',
				esc_html__( 'Payments are handled by', 'wp-sell-services' ) . ' ' . esc_html( $rail ) . '.',
				esc_html__( 'The payment gateways built into this plugin are not used while a store plugin is taking payment, so they are not shown here.', 'wp-sell-services' ),
				esc_html__( 'Configure your payment methods in that plugin instead. Switch Ecommerce Platform to Standalone under General if you want this plugin to take payment directly.', 'wp-sell-services' )
			);

			/**
			 * Fires instead of the gateway cards when a cart rail owns payment.
			 *
			 * @since 1.4.0
			 *
			 * @param string $rail Active ecommerce rail name.
			 */
			do_action( 'wpss_gateway_settings_owned_by_rail', $rail );

			return;
		}

		$this->render_payment_methods_table();

		// Each registered gateway describes its own card (see
		// PaymentGatewayInterface::get_settings_card()); core never names one.
		$cards = array();
		foreach ( \WPSellServices\Core\Plugin::get_instance()->get_payment_gateways() as $id => $gateway ) {
			$card = $gateway->get_settings_card();
			if ( $card ) {
				$cards[ (string) $id ] = $card;
			}
		}
		uasort( $cards, static fn( array $a, array $b ): int => $a['order'] <=> $b['order'] );

		// Cards ordered below 80 print before the extension hooks, the rest (Offline) after.
		$split = static fn( bool $before ): array => array_filter( $cards, static fn( array $c ): bool => $before === ( $c['order'] < 80 ) );

		foreach ( $split( true ) as $id => $card ) {
			$this->render_gateway_card( $id, $card['title'], $card['description'], $card['option_group'] );
		}

		/**
		 * Fires after the registered gateway cards, before Offline.
		 *
		 * For panels that belong beside a gateway but are not one (Stripe Connect).
		 * A gateway adds its own card through get_settings_card().
		 *
		 * @since 1.1.0
		 */
		do_action( 'wpss_gateway_cards', $this );

		/**
		 * Unified gateway sections hook.
		 *
		 * Fires alongside the legacy wpss_gateway_cards hook.
		 *
		 * @since 1.3.0
		 */
		do_action( 'wpss_settings_sections_gateways' );

		foreach ( $split( false ) as $id => $card ) {
			$this->render_gateway_card( $id, $card['title'], $card['description'], $card['option_group'] );
		}
	}

	/**
	 * Render Settings > Features: one card per group, each feature module with its on/off switch,
	 * what it needs and a link to its settings. admin-settings.js saves through POST /modules.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	private function render_features_tab(): void {
		echo '<div class="wpss-settings-subhead">';
		echo '<h2 class="wpss-settings-subhead__title">' . esc_html__( 'Features', 'wp-sell-services' ) . '</h2>';
		echo '<p class="wpss-settings-subhead__desc">' . esc_html__( 'Switch optional features on or off. Turning one off hides it from new use only: orders, payments, refunds and files it already has keep working.', 'wp-sell-services' ) . '</p>';
		echo '</div>';

		foreach ( wpss_module_rows() as $group ) :
			?>
			<div class="wpss-card wpss-modules" data-rest="<?php echo esc_url( rest_url( 'wpss/v1/modules' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" data-saved="<?php esc_attr_e( 'Saved', 'wp-sell-services' ); ?>">
				<div class="wpss-card__head">
					<h2 class="wpss-card__title"><?php echo esc_html( $group['label'] ); ?></h2>
				</div>
				<table class="widefat wpss-modules__table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Feature', 'wp-sell-services' ); ?></th>
							<th scope="col"><?php esc_html_e( 'On', 'wp-sell-services' ); ?></th>
							<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Settings', 'wp-sell-services' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $group['modules'] as $row ) : ?>
							<tr data-id="<?php echo esc_attr( $row['id'] ); ?>">
								<td class="wpss-modules__name">
									<strong><?php echo esc_html( $row['name'] ); ?></strong>
									<?php if ( '' !== $row['description'] ) : ?>
										<p class="description"><?php echo esc_html( $row['description'] ); ?></p>
									<?php endif; ?>
									<?php if ( $row['requires'] ) : ?>
										<?php /* translators: %s: comma-separated feature names */ ?>
										<p class="description wpss-modules__needs"><?php echo esc_html( sprintf( __( 'Needs %s.', 'wp-sell-services' ), implode( ', ', $row['requires'] ) ) ); ?></p>
									<?php endif; ?>
									<?php if ( ! $row['available'] && '' !== $row['unavailable_reason'] ) : ?>
										<p class="description"><?php echo esc_html( $row['unavailable_reason'] ); ?></p>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( $row['available'] ) : ?>
										<?php /* translators: %s: feature name */ ?>
										<input type="checkbox" class="wpss-modules__toggle" aria-label="<?php echo esc_attr( sprintf( __( 'Turn %s on', 'wp-sell-services' ), $row['name'] ) ); ?>" <?php checked( $row['enabled'] ); ?>>
									<?php else : ?>
										<span class="wpss-gateway-badge wpss-gateway-badge--off"><?php esc_html_e( 'Not available yet', 'wp-sell-services' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( '' !== $row['settings_url'] && $row['available'] ) : ?>
										<?php /* translators: %s: feature name */ ?>
										<a href="<?php echo esc_url( $row['settings_url'] ); ?>" aria-label="<?php echo esc_attr( sprintf( __( '%s settings', 'wp-sell-services' ), $row['name'] ) ); ?>"><?php esc_html_e( 'Settings', 'wp-sell-services' ); ?></a>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="wpss-modules__notice" role="status" aria-live="polite"></p>
			</div>
			<?php
		endforeach;
	}

	/**
	 * Render the Payment methods table: every method with its on/off switch, status and a Manage
	 * link to its card, in the order buyers see them. Rows are dragged (or moved with the arrow
	 * buttons) to reorder; admin-settings.js saves through POST /payments/settings.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	private function render_payment_methods_table(): void {
		$rows = wpss_payment_method_rows();
		if ( ! $rows ) {
			return;
		}
		?>
		<div class="wpss-card wpss-payment-methods" data-rest="<?php echo esc_url( rest_url( 'wpss/v1/payments/settings' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" data-saved="<?php esc_attr_e( 'Saved', 'wp-sell-services' ); ?>">
			<div class="wpss-card__head">
				<div>
					<h2 class="wpss-card__title"><?php esc_html_e( 'Payment methods', 'wp-sell-services' ); ?></h2>
					<p class="wpss-card__desc"><?php esc_html_e( 'Turn methods on or off and drag them into the order buyers see at checkout. The first one is selected by default.', 'wp-sell-services' ); ?></p>
				</div>
			</div>
			<table class="widefat wpss-payment-methods__table">
				<thead>
					<tr>
						<th scope="col" class="wpss-payment-methods__order"><span class="screen-reader-text"><?php esc_html_e( 'Order', 'wp-sell-services' ); ?></span></th>
						<th scope="col"><?php esc_html_e( 'Method', 'wp-sell-services' ); ?></th>
						<th scope="col"><?php esc_html_e( 'On', 'wp-sell-services' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Manage', 'wp-sell-services' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr data-id="<?php echo esc_attr( $row['id'] ); ?>">
							<td class="wpss-payment-methods__order">
								<span class="wpss-payment-methods__handle" aria-hidden="true"><i data-lucide="grip-vertical"></i></span>
								<?php /* translators: %s: payment method name */ ?>
								<button type="button" class="button-link wpss-payment-methods__move" data-dir="-1" aria-label="<?php echo esc_attr( sprintf( __( 'Move %s up', 'wp-sell-services' ), $row['name'] ) ); ?>"><i data-lucide="chevron-up"></i></button>
								<?php /* translators: %s: payment method name */ ?>
								<button type="button" class="button-link wpss-payment-methods__move" data-dir="1" aria-label="<?php echo esc_attr( sprintf( __( 'Move %s down', 'wp-sell-services' ), $row['name'] ) ); ?>"><i data-lucide="chevron-down"></i></button>
							</td>
							<td class="wpss-payment-methods__name"><?php echo esc_html( $row['name'] ); ?></td>
							<td>
								<?php /* translators: %s: payment method name */ ?>
								<input type="checkbox" class="wpss-payment-methods__toggle" aria-label="<?php echo esc_attr( sprintf( __( 'Offer %s at checkout', 'wp-sell-services' ), $row['name'] ) ); ?>" <?php checked( $row['enabled'] ); ?>>
							</td>
							<td><span class="wpss-gateway-badge wpss-gateway-badge--<?php echo esc_attr( $row['status'] ); ?>" data-status><?php echo esc_html( $row['status_label'] ); ?></span></td>
							<td><a href="#wpss-gateway-<?php echo esc_attr( $row['id'] ); ?>" class="wpss-payment-methods__manage"><?php esc_html_e( 'Manage', 'wp-sell-services' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="wpss-payment-methods__notice" role="status" aria-live="polite"></p>
		</div>
		<?php
	}

	/**
	 * Render a single gateway as a card section.
	 *
	 * @since 1.1.0
	 *
	 * @param string $gateway_id   Gateway identifier.
	 * @param string $title        Gateway title.
	 * @param string $description  Gateway description.
	 * @param string $option_group Option group for settings_fields().
	 * @return void
	 */
	public function render_gateway_card( string $gateway_id, string $title, string $description, string $option_group ): void {
		$plugin  = \WPSellServices\Core\Plugin::get_instance();
		$gateway = $plugin->get_payment_gateway( $gateway_id );
		$enabled = $gateway && $gateway->is_enabled();
		// Refused or unchecked keys say so on the card, and its panel opens on the reason.
		$row  = current( wp_list_filter( wpss_payment_method_rows(), array( 'id' => $gateway_id ) ) ) ?: array();
		$keys = 0 === strpos( (string) ( $row['status'] ?? '' ), 'keys_' );

		$badge_class = $keys ? 'wpss-gateway-badge--' . $row['status'] : ( $enabled ? 'wpss-gateway-badge--enabled' : 'wpss-gateway-badge--disabled' );
		$badge_text  = $keys ? $row['status_label'] : ( $enabled ? __( 'Enabled', 'wp-sell-services' ) : __( 'Disabled', 'wp-sell-services' ) );
		$collapsed   = $enabled || $keys ? '' : ' is-collapsed';
		?>
		<div id="wpss-gateway-<?php echo esc_attr( $gateway_id ); ?>" class="wpss-card<?php echo esc_attr( $collapsed ); ?>" data-gateway="<?php echo esc_attr( $gateway_id ); ?>">
			<div class="wpss-card__head wpss-card__head--with-badge">
				<div>
					<h2 class="wpss-card__title"><?php echo esc_html( $title ); ?></h2>
					<p class="wpss-card__desc"><?php echo esc_html( $description ); ?></p>
				</div>
				<span class="wpss-gateway-badge <?php echo esc_attr( $badge_class ); ?>" data-card-status data-on="<?php esc_attr_e( 'Enabled', 'wp-sell-services' ); ?>" data-off="<?php esc_attr_e( 'Disabled', 'wp-sell-services' ); ?>">
					<?php echo esc_html( $badge_text ); ?>
				</span>
				<button type="button" class="wpss-card__toggle" aria-expanded="<?php echo $collapsed ? 'false' : 'true'; ?>" aria-label="<?php /* translators: %s: payment method name, e.g. Stripe */ echo esc_attr( sprintf( __( '%s settings', 'wp-sell-services' ), $title ) ); ?>">
					<i data-lucide="chevron-down"></i>
				</button>
			</div>
			<div class="wpss-card__body">
				<form method="post" action="options.php">
					<?php
					settings_fields( $option_group );
					/**
					 * Hook to render gateway-specific settings fields.
					 *
					 * @since 1.0.0
					 */
					do_action( "wpss_gateway_settings_{$gateway_id}" );
					?>
					<div class="wpss-settings-section__footer">
						<?php
						submit_button(
							// The button sits in the gateway's own card; a title mid-sentence read "Save Test gateway settings".
							__( 'Save changes', 'wp-sell-services' ),
							'primary',
							'submit',
							false,
							array( 'id' => 'wpss-save-gateway-' . sanitize_html_class( $gateway_id ) )
						);
						?>
					</div>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Advanced tab with collapsible sections.
	 *
	 * Uses accordion pattern for consistency with Pro sections.
	 *
	 * @return void
	 */
	private function render_advanced_tab(): void {
		$this->render_tab_sections(
			'advanced',
			array(
				array(
					'id'           => 'system',
					'title'        => __( 'System', 'wp-sell-services' ),
					'description'  => __( 'Configure advanced system options.', 'wp-sell-services' ),
					'option_group' => 'wpss_advanced',
					'settings_id'  => 'wpss_advanced',
				),
				array(
					'id'          => 'demo-content',
					'title'       => __( 'Demo content', 'wp-sell-services' ),
					'description' => __( 'Import sample services, vendors, and categories to preview your marketplace. Demo content can be removed at any time.', 'wp-sell-services' ),
					'collapsed'   => true,
					'callback'    => array( $this, 'render_demo_content_section' ),
				),
				array(
					'id'          => 'template-overrides',
					'title'       => __( 'Template overrides', 'wp-sell-services' ),
					'description' => __( 'Templates your theme replaces, and whether each is older than the version this plugin ships.', 'wp-sell-services' ),
					'collapsed'   => true,
					'callback'    => array( $this, 'render_template_overrides_section' ),
				),
				array(
					'id'          => 'setup-wizard',
					'title'       => __( 'Setup wizard', 'wp-sell-services' ),
					'description' => __( 'Re-run the setup wizard to reconfigure your marketplace settings.', 'wp-sell-services' ),
					'collapsed'   => true,
					'callback'    => array( $this, 'render_setup_wizard_section' ),
				),
			)
		);

		// Backward compatibility: fire legacy hook for third-party extensions.
		do_action( 'wpss_advanced_settings_sections' );
	}

	/**
	 * Render general section description.
	 *
	 * @return void
	 */
	public function render_general_section(): void {
		echo '<p>' . esc_html__( 'Configure general platform settings.', 'wp-sell-services' ) . '</p>';
	}

	/**
	 * Render the checkout badges section description.
	 *
	 * @since 1.4.0
	 * @return void
	 */
	public function render_checkout_badges_section(): void {
		echo '<p>' . esc_html__( 'Short reassurance items shown to buyers on the checkout page. These are your words, on your storefront - edit or clear anything you do not want to say.', 'wp-sell-services' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Leave a row empty to hide it. Delivery time and revisions fall back to the real values from the package being bought, so they always match the order.', 'wp-sell-services' ) . '</p>';
	}

	/**
	 * Render the editable checkout badge rows.
	 *
	 * @since 1.4.0
	 *
	 * @param array<string, mixed> $args Field args.
	 * @return void
	 */
	public function render_checkout_badges_field( array $args ): void {
		$option = get_option( 'wpss_general', array() );
		$stored = isset( $option['checkout_badges'] ) && is_array( $option['checkout_badges'] ) ? $option['checkout_badges'] : array();

		// Same source the checkout uses, so the placeholders an owner sees are
		// exactly what buyers get when a row is left blank.
		$defaults = wpss_get_checkout_badge_defaults();

		echo '<table class="widefat striped wpss-badge-editor"><thead><tr>';
		echo '<th class="wpss-badge-editor__item">' . esc_html__( 'Item', 'wp-sell-services' ) . '</th>';
		echo '<th>' . esc_html__( 'Heading', 'wp-sell-services' ) . '</th>';
		echo '<th>' . esc_html__( 'Sub-text', 'wp-sell-services' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $defaults as $key => $default ) {
			$title = (string) ( $stored[ $key ]['title'] ?? '' );
			$note  = (string) ( $stored[ $key ]['note'] ?? '' );

			// Each cell names its column, so the stacked phone layout still
			// says which box is the heading and which the sub-text.
			printf(
				'<tr><td data-colname="%9$s"><strong>%1$s</strong></td>
				<td data-colname="%10$s"><input type="text" class="regular-text" name="wpss_general[checkout_badges][%2$s][title]" value="%3$s" placeholder="%4$s" aria-label="%7$s"></td>
				<td data-colname="%11$s"><input type="text" class="regular-text" name="wpss_general[checkout_badges][%5$s][note]" value="%6$s" placeholder="%12$s" aria-label="%8$s"></td></tr>',
				esc_html( $default['label'] ),
				esc_attr( $key ),
				esc_attr( $title ),
				esc_attr( $default['title'] ),
				esc_attr( $key ),
				esc_attr( $note ),
				/* translators: %s: badge name, e.g. Delivery time */
				esc_attr( sprintf( __( '%s heading', 'wp-sell-services' ), $default['label'] ) ),
				/* translators: %s: badge name, e.g. Delivery time */
				esc_attr( sprintf( __( '%s sub-text', 'wp-sell-services' ), $default['label'] ) ),
				esc_attr__( 'Item', 'wp-sell-services' ),
				esc_attr__( 'Heading', 'wp-sell-services' ),
				esc_attr__( 'Sub-text', 'wp-sell-services' ),
				esc_attr( $default['note'] )
			);
		}

		echo '</tbody></table>';
	}

	/**
	 * Render e-commerce section description.
	 *
	 * @return void
	 */
	public function render_ecommerce_section(): void {
		echo '<p>' . esc_html__( 'Choose which platform runs service checkout. Standalone checkout is included; Pro adds WooCommerce.', 'wp-sell-services' ) . '</p>';
	}

	/**
	 * Render commission section description.
	 *
	 * @return void
	 */
	public function render_commission_section(): void {
		echo '<p>' . esc_html__( 'Configure how much commission the platform takes from each order.', 'wp-sell-services' ) . '</p>';
	}

	/**
	 * Render payouts section description.
	 *
	 * @return void
	 */
	public function render_payouts_section(): void {
		echo '<p>' . esc_html__( 'Configure how and when vendors can withdraw their earnings.', 'wp-sell-services' ) . '</p>';
	}

	/**
	 * Render automatic withdrawal section description.
	 *
	 * @return void
	 */
	public function render_auto_withdrawal_section(): void {
		echo '<p>' . esc_html__( 'Save yourself checking who has crossed the payout threshold: when enabled, a withdrawal request is raised automatically for every vendor who has. Approving and paying them stays with you, on the Withdrawals screen.', 'wp-sell-services' ) . '</p>';
	}

	/**
	 * Render tax section description.
	 *
	 * @return void
	 */
	public function render_tax_section(): void {
		echo '<p>' . esc_html__( 'Add tax to service orders: one site rate, plus rates by country and state, each made of one tax or several (GST and PST). WP Sell Services works out the tax once and every payment method charges that total. On WooCommerce, Easy Digital Downloads or FluentCart, the store taxes catalog orders with its own tax settings.', 'wp-sell-services' ) . '</p>';

		$tax = get_option( 'wpss_tax', array() );
		if ( is_array( $tax ) && ! empty( $tax['rules_review'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Your service tax rates differ from the site\'s shared tax rates, so the update kept them as "Use different rates for services". Review them, turn the switch off to use the shared rates, and save. This note goes once you save this tab.', 'wp-sell-services' ) . '</p></div>';
		}

		$shared = wpss_tax_shared_with_plugins();
		if ( $shared && ! wpss_tax_own_rates() ) {
			/* translators: %s: plugin names, e.g. "Learnomy and BuddyNext" */
			echo '<p class="description">' . esc_html( sprintf( __( 'Shared with %s: these rates apply to their sales too.', 'wp-sell-services' ), wp_sprintf_l( '%l', $shared ) ) ) . '</p>';
		}
	}

	/**
	 * "Use different rates for services": off reads and edits the site's shared tax rules.
	 *
	 * @since 2.1.0
	 * @return void
	 */
	public function render_tax_own_rates_field(): void {
		printf(
			'<input type="hidden" name="wpss_tax[own_rates]" value="0"><label><input type="checkbox" id="own_rates" name="wpss_tax[own_rates]" value="1" %s> %s</label>',
			checked( wpss_tax_own_rates(), true, false ),
			esc_html__( 'Use different rates for services', 'wp-sell-services' )
		);
		echo '<p class="description">' . esc_html__( 'Off: the site\'s tax rates, shared by every Wbcom plugin that takes payments. On: the rates on this tab apply to service orders only. Switching saves first; set the rates after.', 'wp-sell-services' ) . '</p>';
	}

	/**
	 * The country and state rates grid: each row a place and its taxes (one, or several such as GST + PST).
	 *
	 * @since 2.1.0
	 *
	 * @param array<string, mixed> $args Field args: rules (wpss_tax_settings() shape).
	 * @return void
	 */
	public function render_tax_rules_field( array $args ): void {
		$countries = wpss_get_countries();
		$rules     = (array) ( $args['rules'] ?? array() );

		echo '<input type="hidden" name="wpss_tax[rules_posted]" value="1">';
		echo '<div class="wpss-tax-rules" data-wpss-tax-rules data-states="' . esc_attr( (string) wp_json_encode( wpss_get_country_states_all() ) ) . '">';
		echo '<table class="widefat striped wpss-tax-rules__table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Country', 'wp-sell-services' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'State', 'wp-sell-services' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Taxes', 'wp-sell-services' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Total', 'wp-sell-services' ) . '</th>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Remove', 'wp-sell-services' ) . '</span></th>';
		echo '</tr></thead><tbody data-wpss-tax-rows>';
		foreach ( array_values( $rules ) as $i => $rule ) {
			$this->render_tax_rule_row( (string) $i, $rule, $countries );
		}
		echo '</tbody></table>';
		echo '<template data-wpss-tax-row-template>';
		$this->render_tax_rule_row( '__ROW__', array(), $countries );
		echo '</template>';
		echo '<template data-wpss-tax-part-template>';
		$this->render_tax_part( '__ROW__', '__PART__', array() );
		echo '</template>';
		echo '<p><button type="button" class="button" data-wpss-tax-add-row>' . esc_html__( 'Add a rate', 'wp-sell-services' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Pick the country, then a state for a state rate or leave it on "All of the country". The buyer\'s billing address picks the row: a state row first, then the country row, then the site rate. Tick "on top" for a tax charged on the price plus the taxes before it (Quebec QST).', 'wp-sell-services' ) . '</p>';
		if ( empty( $args['enabled'] ) ) {
			echo '<p class="description"><strong>' . esc_html__( 'Tax is off, so these rates are not charged until you tick Enable tax above.', 'wp-sell-services' ) . '</strong></p>';
		}
		echo '</div>';
	}

	/**
	 * One row of the rates grid.
	 *
	 * @param string                $index     Row index, or the template placeholder.
	 * @param array<string, mixed>  $rule      The rule, empty for a new row.
	 * @param array<string, string> $countries Code => name.
	 * @return void
	 */
	private function render_tax_rule_row( string $index, array $rule, array $countries ): void {
		$name    = 'wpss_tax[rules][' . $index . ']';
		$country = (string) ( $rule['country'] ?? '' );
		$state   = (string) ( $rule['state'] ?? '' );
		$states  = '' !== $country ? wpss_get_country_states( $country ) : array();
		$parts   = (array) ( $rule['components'] ?? array() );
		$parts   = $parts ? $parts : array( array() );

		echo '<tr data-wpss-tax-row data-index="' . esc_attr( $index ) . '">';
		echo '<td data-label="' . esc_attr__( 'Country', 'wp-sell-services' ) . '">';
		// The rule's own label is kept: other plugins share these rules and print it (HST over GST + PST).
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name . '[label]' ), esc_attr( (string) ( $rule['label'] ?? '' ) ) );
		echo '<select name="' . esc_attr( $name . '[country]' ) . '" aria-label="' . esc_attr__( 'Country', 'wp-sell-services' ) . '" data-wpss-tax-country>';
		echo '<option value="">' . esc_html__( 'Choose a country', 'wp-sell-services' ) . '</option>';
		foreach ( $countries as $code => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $code ), selected( $country, $code, false ), esc_html( $label ) );
		}
		echo '</select></td>';

		echo '<td data-label="' . esc_attr__( 'State', 'wp-sell-services' ) . '" data-wpss-tax-state-cell>';
		if ( $states ) {
			echo '<select name="' . esc_attr( $name . '[state]' ) . '" aria-label="' . esc_attr__( 'State, or all of the country', 'wp-sell-services' ) . '" data-wpss-tax-state>';
			echo '<option value="">' . esc_html__( 'All of the country', 'wp-sell-services' ) . '</option>';
			foreach ( $states as $code => $label ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $code ), selected( $state, $code, false ), esc_html( $label ) );
			}
			echo '</select>';
		} else {
			printf(
				'<input type="text" name="%s" value="%s" class="small-text" placeholder="%s" pattern="[A-Za-z0-9]{1,3}" title="%s" aria-label="%s" data-wpss-tax-state>',
				esc_attr( $name . '[state]' ),
				esc_attr( $state ),
				esc_attr__( 'All', 'wp-sell-services' ),
				esc_attr__( 'The state or province code of 1 to 3 letters, for example NY or ON, not its name. Blank for the whole country.', 'wp-sell-services' ),
				esc_attr__( 'State code, blank for the whole country', 'wp-sell-services' )
			);
		}
		echo '</td>';

		echo '<td data-label="' . esc_attr__( 'Taxes', 'wp-sell-services' ) . '"><div class="wpss-tax-parts" data-wpss-tax-parts>';
		foreach ( array_values( $parts ) as $p => $part ) {
			$this->render_tax_part( $index, (string) $p, (array) $part );
		}
		echo '</div><button type="button" class="button-link" data-wpss-tax-add-part>' . esc_html__( 'Add another tax', 'wp-sell-services' ) . '</button></td>';

		$total = isset( $rule['rate'] ) ? (string) round( (float) $rule['rate'], 4 ) . '%' : ''; // not-money: a percentage
		echo '<td data-label="' . esc_attr__( 'Total', 'wp-sell-services' ) . '" class="wpss-tax-rules__total" data-wpss-tax-total>' . esc_html( $total ) . '</td>';
		echo '<td><button type="button" class="button-link button-link-delete wpss-tax-rules__remove" data-wpss-tax-remove-row aria-label="' . esc_attr__( 'Remove this rate', 'wp-sell-services' ) . '">' . \WPSellServices\Services\Icon::render( 'trash-2' ) . '</button></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Icon::render() escapes.
		echo '</tr>';
	}

	/**
	 * One tax inside a rates row: name, rate, and whether it is charged on top of the taxes before it.
	 *
	 * @param string               $index Row index or placeholder.
	 * @param string               $part  Part index or placeholder.
	 * @param array<string, mixed> $tax   The tax, empty for a new one.
	 * @return void
	 */
	private function render_tax_part( string $index, string $part, array $tax ): void {
		$base  = 'wpss_tax[rules][' . $index . '][components][' . $part . ']';
		$first = '0' === $part;

		echo '<div class="wpss-tax-part" data-wpss-tax-part>';
		printf( '<input type="text" name="%s" value="%s" class="wpss-tax-part__name" placeholder="%s" aria-label="%s">', esc_attr( $base . '[name]' ), esc_attr( (string) ( $tax['name'] ?? '' ) ), esc_attr__( 'Same as the tax label', 'wp-sell-services' ), esc_attr__( 'Tax name', 'wp-sell-services' ) );
		printf( '<input type="number" name="%s" value="%s" min="0" max="100" step="0.0001" class="small-text" aria-label="%s" data-wpss-tax-part-rate> %%', esc_attr( $base . '[rate]' ), esc_attr( isset( $tax['rate'] ) ? (string) $tax['rate'] : '' ), esc_attr__( 'Rate (%)', 'wp-sell-services' ) );
		printf( '<label class="wpss-tax-part__compound"%s><input type="checkbox" name="%s" value="1"%s data-wpss-tax-part-compound> %s</label>', $first ? ' hidden' : '', esc_attr( $base . '[compound]' ), checked( ! empty( $tax['compound'] ), true, false ), esc_html__( 'on top', 'wp-sell-services' ) );
		printf( '<button type="button" class="button-link button-link-delete" data-wpss-tax-remove-part aria-label="%s"%s>%s</button>', esc_attr__( 'Remove this tax', 'wp-sell-services' ), $first ? ' hidden' : '', \WPSellServices\Services\Icon::render( 'x' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Icon::render() escapes.
		echo '</div>';
	}

	/**
	 * Business details section intro.
	 *
	 * @since 2.1.0
	 * @return void
	 */
	public function render_business_section(): void {
		echo '<p>' . esc_html__( 'The site is the seller on every order, so these details print on invoices.', 'wp-sell-services' ) . '</p>';
		$shared = wpss_tax_shared_with_plugins();
		if ( $shared ) {
			/* translators: %s: plugin names, e.g. "Learnomy and BuddyNext" */
			echo '<p class="description">' . esc_html( sprintf( __( 'Shared with %s.', 'wp-sell-services' ), wp_sprintf_l( '%l', $shared ) ) ) . '</p>';
		}
	}

	/**
	 * One business details field, writing the shared seller details.
	 *
	 * @since 2.1.0
	 *
	 * @param array<string, string> $args key, type, description, label_for.
	 * @return void
	 */
	public function render_business_field( array $args ): void {
		$key   = $args['key'];
		$value = (string) ( wpss_business_details()[ $key ] ?? '' );
		$name  = 'wpss_tax[business][' . $key . ']';
		$id    = $args['label_for'];

		if ( 'textarea' === $args['type'] ) {
			printf( '<textarea id="%s" name="%s" rows="3" class="large-text">%s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( $value ) );
		} elseif ( 'country' === $args['type'] ) {
			printf( '<select id="%s" name="%s"><option value="">%s</option>', esc_attr( $id ), esc_attr( $name ), esc_html__( 'Choose a country', 'wp-sell-services' ) );
			foreach ( wpss_get_countries() as $code => $label ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $code ), selected( $value, $code, false ), esc_html( $label ) );
			}
			echo '</select>';
		} else {
			printf( '<input type="%s" id="%s" name="%s" value="%s" class="regular-text">', 'email' === $args['type'] ? 'email' : 'text', esc_attr( $id ), esc_attr( $name ), esc_attr( $value ) );
		}

		if ( '' !== $args['description'] ) {
			printf( '<p class="description">%s</p>', esc_html( $args['description'] ) );
		}
	}

	/**
	 * Render vendor section description.
	 *
	 * @return void
	 */
	public function render_vendor_section(): void {
		echo '<p>' . esc_html__( 'Configure vendor registration and capabilities.', 'wp-sell-services' ) . '</p>';
	}

	/**
	 * Render orders section description.
	 *
	 * @return void
	 */
	public function render_orders_section(): void {
		echo '<p>' . esc_html__( 'Configure order workflow and policies.', 'wp-sell-services' ) . '</p>';
	}

	/**
	 * Render the checkout billing-field toggles.
	 *
	 * Twelve fields, most of them required, is a physical-goods checkout. A
	 * marketplace selling logo design has no use for street address, apartment,
	 * city, state or postcode, and each one is a reason to abandon
	 * (Basecamp #10159633185).
	 *
	 * Name and email cannot be switched off - an order has to be attributable to
	 * someone who can be contacted about it - so those render as disabled,
	 * checked boxes rather than being hidden, which would look like an omission.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function render_billing_fields_field(): void {
		// The unfiltered definitions, so a field the owner has already switched
		// off still appears here to be switched back on.
		$all      = wpss_get_all_billing_field_definitions();
		$settings = get_option( 'wpss_billing_field_settings', array() );
		$enabled  = isset( $settings['enabled'] ) && is_array( $settings['enabled'] )
			? array_map( 'strval', $settings['enabled'] )
			: array_map( 'strval', array_keys( $all ) );

		$locked = wpss_get_required_billing_fields();
		$preset = wpss_get_digital_billing_field_preset();

		echo '<fieldset class="wpss-billing-fields-toggles">';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Checkout billing fields', 'wp-sell-services' ) . '</legend>';

		foreach ( $all as $key => $definition ) {
			$is_locked  = in_array( $key, $locked, true );
			$is_checked = $is_locked || in_array( (string) $key, $enabled, true );

			printf(
				'<label style="display:block;margin-bottom:6px;"><input type="checkbox" name="wpss_billing_field_settings[enabled][]" value="%1$s"%2$s%3$s> %4$s%5$s</label>',
				esc_attr( (string) $key ),
				checked( $is_checked, true, false ),
				$is_locked ? ' disabled' : '',
				esc_html( (string) ( $definition['label'] ?? $key ) ),
				$is_locked
					? ' <em>' . esc_html__( '(always collected)', 'wp-sell-services' ) . '</em>'
					: ''
			);

			// A disabled checkbox submits nothing, so post the locked keys
			// explicitly - otherwise saving the form would try to drop them and
			// the sanitiser would have to guess.
			if ( $is_locked ) {
				printf(
					'<input type="hidden" name="wpss_billing_field_settings[enabled][]" value="%s">',
					esc_attr( (string) $key )
				);
			}
		}

		echo '</fieldset>';

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Uncheck what your marketplace does not need. Address fields suit physical goods; a digital service rarely needs more than a name, an email and a country.', 'wp-sell-services' )
		);

		// Field names as the owner reads them above, not the billing_* keys.
		printf(
			'<p class="description">%s %s</p>',
			esc_html__( 'Suggested set for digital services:', 'wp-sell-services' ),
			esc_html( implode( ', ', array_map( static fn( $key ) => (string) ( $all[ $key ]['label'] ?? $key ), $preset ) ) )
		);
	}

	/**
	 * Sanitize the offline payment proof settings.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $input Raw option value.
	 * @return array<string, bool> Clean value.
	 */
	public function sanitize_offline_receipt_settings( $input ): array {
		return array( 'enabled' => ! empty( $input['enabled'] ) );
	}

	/**
	 * Sanitize the billing-field toggles.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $input Raw option value.
	 * @return array<string, array<int, string>> Clean value.
	 */
	public function sanitize_billing_field_settings( $input ): array {
		$all   = array_keys( wpss_get_all_billing_field_definitions() );
		$given = is_array( $input ) && isset( $input['enabled'] ) && is_array( $input['enabled'] )
			? array_map( 'sanitize_key', $input['enabled'] )
			: array();

		// Only real field keys, and never without the ones an order cannot do
		// without - a hand-crafted POST must not be able to strip the buyer's
		// name and email off checkout.
		$clean = array_values( array_intersect( $all, $given ) );
		$clean = array_values( array_unique( array_merge( $clean, wpss_get_required_billing_fields() ) ) );

		return array( 'enabled' => $clean );
	}

	/**
	 * Render pages section description.
	 *
	 * @return void
	 */
	public function render_pages_section(): void {
		echo '<p>' . esc_html__( 'Assign pages for plugin functionality.', 'wp-sell-services' ) . '</p>';
	}

	/**
	 * Render advanced section description.
	 *
	 * @return void
	 */
	public function render_advanced_section(): void {
		echo '<p>' . esc_html__( 'Advanced configuration options.', 'wp-sell-services' ) . '</p>';
	}

	/**
	 * Render realtime section description.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public function render_realtime_section(): void {
		echo '<p>' . esc_html__( 'Real-time updates power live order messages and notifications without page refreshes. Paste credentials from a Pusher.com app, or point the host at any self-hosted Pusher-compatible server (e.g. Soketi).', 'wp-sell-services' ) . '</p>';

		$link = static function ( string $url, string $label ): string {
			return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>';
		};

		echo '<ol class="wpss-realtime-steps">';
		echo '<li>' . wp_kses_post(
			sprintf(
				/* translators: %s: link to the Pusher Channels dashboard */
				__( 'Open the %s and create a Channels app (or pick an existing one).', 'wp-sell-services' ),
				$link( 'https://dashboard.pusher.com/channels', __( 'Pusher Channels dashboard', 'wp-sell-services' ) )
			)
		) . '</li>';
		echo '<li>' . esc_html__( 'Open the app, go to App Keys, and copy the App ID, Key, Secret and Cluster into the fields below.', 'wp-sell-services' ) . '</li>';
		echo '<li>' . wp_kses_post(
			sprintf(
				/* translators: %s: link to the Soketi documentation */
				__( 'Running your own server instead? Follow the %s and enter its host and port.', 'wp-sell-services' ),
				$link( 'https://docs.soketi.app/', __( 'Soketi documentation', 'wp-sell-services' ) )
			)
		) . '</li>';
		echo '</ol>';
	}

	/**
	 * Render card sections for a settings tab.
	 *
	 * Each section gets its own card with an optional form. Fires a hook after
	 * all sections so Pro and extensions can inject additional cards.
	 *
	 * @since 1.3.0
	 *
	 * @param string            $tab_id   Tab identifier (e.g. 'payments', 'vendor').
	 * @param array<int, array> $sections Array of section definitions.
	 * @return void
	 */
	public function render_tab_sections( string $tab_id, array $sections ): void {
		foreach ( $sections as $section ) {
			$this->render_single_section( $section );
		}

		/**
		 * Fires after core sections are rendered for a tab.
		 *
		 * Pro and extensions use this to inject additional card sections
		 * into any settings tab.
		 *
		 * @since 1.3.0
		 *
		 * @param string $tab_id The tab being rendered.
		 */
		do_action( "wpss_settings_sections_{$tab_id}" );
	}

	/**
	 * Whether a settings page's first section already heads the card.
	 *
	 * The card head repeated the first section's own heading and description
	 * ("GENERAL SETTINGS / Configure..." over "General Settings / Configure...",
	 * Basecamp 10337154229). When they match, the section's heading is the
	 * card's heading and the card head is left out.
	 *
	 * @param string $page  Settings page (do_settings_sections id).
	 * @param string $title Card title.
	 * @return bool
	 */
	private function page_leads_with( string $page, string $title ): bool {
		global $wp_settings_sections;

		$sections = $wp_settings_sections[ $page ] ?? array();
		$first    = $sections ? reset( $sections ) : array();

		return '' !== $title && 0 === strcasecmp( trim( (string) ( $first['title'] ?? '' ) ), trim( $title ) );
	}

	/**
	 * Render a single card section.
	 *
	 * Used by render_tab_sections() and available publicly so Pro renderers
	 * can output sections in the unified card format.
	 *
	 * Section definition keys:
	 *   - id           (string) Section identifier.
	 *   - title        (string) Section heading text.
	 *   - description  (string) Optional description paragraph.
	 *   - option_group (string) Option group for settings_fields(). Omit if using callback.
	 *   - settings_id  (string) Settings ID for do_settings_sections(). Omit if using callback.
	 *   - callback     (callable) Optional custom render callback (replaces default form).
	 *
	 * @since 1.3.0
	 *
	 * @param array<string, mixed> $section Section definition.
	 * @return void
	 */
	public function render_single_section( array $section ): void {
		$title = $section['title'] ?? '';
		?>
		<div class="wpss-card" data-section="<?php echo esc_attr( $section['id'] ?? '' ); ?>">
			<?php if ( empty( $section['option_group'] ) || ! $this->page_leads_with( (string) ( $section['settings_id'] ?? $section['option_group'] ), $title ) ) : ?>
				<div class="wpss-card__head">
					<h2 class="wpss-card__title"><?php echo esc_html( $title ); ?></h2>
					<?php if ( ! empty( $section['description'] ) ) : ?>
						<p class="wpss-card__desc"><?php echo esc_html( $section['description'] ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<div class="wpss-card__body">
				<?php if ( ! empty( $section['callback'] ) ) : ?>
					<?php call_user_func( $section['callback'] ); ?>
				<?php elseif ( ! empty( $section['option_group'] ) ) : ?>
					<form method="post" action="options.php">
						<?php
						settings_fields( $section['option_group'] );
						do_settings_sections( $section['settings_id'] ?? $section['option_group'] );
						?>
						<div class="wpss-settings-section__footer">
							<?php
							submit_button(
								// Core's wording; a sentence-case section title cannot sit mid-sentence ("Save Vendor settings").
								__( 'Save changes', 'wp-sell-services' ),
								'primary',
								'submit',
								false,
								array( 'id' => 'wpss-save-' . sanitize_html_class( (string) ( $section['id'] ?? $section['option_group'] ) ) )
							);
							?>
						</div>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}


	/**
	 * Render the Vendor tab with accordion sections.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	private function render_vendor_tab(): void {
		$this->render_tab_sections(
			'vendor',
			array(
				array(
					'id'           => 'vendor-settings',
					'title'        => __( 'Vendor settings', 'wp-sell-services' ),
					'description'  => __( 'Configure vendor registration and capabilities.', 'wp-sell-services' ),
					'option_group' => 'wpss_vendor',
					'settings_id'  => 'wpss_vendor',
				),
			)
		);
	}

	/**
	 * Render the Orders tab with accordion sections.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	private function render_orders_tab(): void {
		$this->render_tab_sections(
			'orders',
			array(
				array(
					'id'           => 'order-settings',
					'title'        => __( 'Orders', 'wp-sell-services' ),
					'description'  => __( 'Configure order workflow and policies.', 'wp-sell-services' ),
					'option_group' => 'wpss_orders',
					'settings_id'  => 'wpss_orders',
				),
			)
		);
	}

	/**
	 * Render the Emails tab with accordion sections.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	private function render_emails_tab(): void {
		$this->render_tab_sections(
			'emails',
			array(
				array(
					'id'          => 'email-test',
					'title'       => __( 'Email deliverability', 'wp-sell-services' ),
					'description' => __( 'Verify that your site can send emails. If the test fails, check your SMTP or email sending plugin configuration.', 'wp-sell-services' ),
					'callback'    => array( $this, 'render_test_email_section' ),
				),
				array(
					'id'           => 'email-notifications',
					'title'        => __( 'Email notifications', 'wp-sell-services' ),
					'description'  => __( 'Configure which email notifications are sent. These toggles are the master switch for each notification type.', 'wp-sell-services' ),
					'option_group' => 'wpss_notifications',
					'settings_id'  => 'wpss_notifications',
				),
			)
		);
	}

	/**
	 * Render the test email section in the Emails tab.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render_test_email_section(): void {
		$admin_email = get_option( 'admin_email' );
		$nonce       = wp_create_nonce( 'wpss_test_email' );
		?>
		<div class="wpss-test-email-section" style="margin-top: 15px;">
			<p>
				<?php
				printf(
					/* translators: %s: admin email address */
					esc_html__( 'Send a test email to %s to verify email delivery is working.', 'wp-sell-services' ),
					'<strong>' . esc_html( $admin_email ) . '</strong>'
				);
				?>
			</p>
			<button type="button" class="button button-primary wpss-send-test-email" data-nonce="<?php echo esc_attr( $nonce ); ?>">
				<?php esc_html_e( 'Send test email', 'wp-sell-services' ); ?>
			</button>
			<span class="wpss-test-email-status" style="margin-left: 10px; display: none;"></span>
		</div>
		<?php
	}

	/**
	 * Render demo content controls inside the advanced tab accordion.
	 *
	 * Used as a callback in render_advanced_tab()'s section definition.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public function render_demo_content_section(): void {
		$demo_imported = wpss_has_demo_content();
		$nonce         = wp_create_nonce( 'wpss_demo_content' );
		?>
		<div class="wpss-demo-content-actions" style="margin-top: 15px;">
			<?php if ( $demo_imported ) : ?>
				<p style="color: #00a32a; margin-bottom: 10px;">
					<i data-lucide="check-circle-2" class="wpss-icon" style="vertical-align: middle;" aria-hidden="true"></i>
					<?php esc_html_e( 'Demo content is currently installed.', 'wp-sell-services' ); ?>
				</p>
				<button type="button" class="button button-secondary wpss-delete-demo" data-nonce="<?php echo esc_attr( $nonce ); ?>">
					<?php esc_html_e( 'Delete demo content', 'wp-sell-services' ); ?>
				</button>
			<?php else : ?>
				<p style="margin-bottom: 10px;">
					<?php esc_html_e( 'Creates sample services across 6 categories with 4 demo vendors.', 'wp-sell-services' ); ?>
				</p>
				<button type="button" class="button button-primary wpss-import-demo" data-nonce="<?php echo esc_attr( $nonce ); ?>">
					<?php esc_html_e( 'Import demo content', 'wp-sell-services' ); ?>
				</button>
			<?php endif; ?>

			<span class="wpss-demo-status" style="margin-left: 10px; display: none;"></span>
		</div>
		<?php
	}

	/**
	 * Render the theme template overrides and their versions.
	 *
	 * @since 1.9.0
	 *
	 * @return void
	 */
	public function render_template_overrides_section(): void {
		$rows   = wpss_get_template_overrides();
		$labels = array(
			'current'     => __( 'Up to date', 'wp-sell-services' ),
			'outdated'    => __( 'Outdated', 'wp-sell-services' ),
			'unversioned' => __( 'No version', 'wp-sell-services' ),
		);

		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Your theme does not override any templates.', 'wp-sell-services' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Template', 'wp-sell-services' ); ?></th>
					<th><?php esc_html_e( 'Your version', 'wp-sell-services' ); ?></th>
					<th><?php esc_html_e( 'Plugin version', 'wp-sell-services' ); ?></th>
					<th><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><code><?php echo esc_html( $row['path'] ); ?></code></td>
						<td><?php echo esc_html( $row['theirs'] ? $row['theirs'] : '-' ); ?></td>
						<td><?php echo esc_html( $row['shipped'] ? $row['shipped'] : '-' ); ?></td>
						<td><?php echo esc_html( $labels[ $row['status'] ] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Compare an outdated or unversioned override with the plugin file and copy across what changed.', 'wp-sell-services' ); ?></p>
		<?php
	}

	/**
	 * Render setup wizard re-run section.
	 *
	 * Used as a callback in render_advanced_tab()'s section definition.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function render_setup_wizard_section(): void {
		$completed  = get_option( 'wpss_setup_wizard_completed', false );
		$wizard_url = admin_url( 'admin.php?page=wpss-setup-wizard' );

		/*
		 * The option is a timestamp NOW, and was not always one.
		 *
		 * Anything truthy took the "completed" branch and went through
		 * (int) + wp_date(), so a site carrying a plain `1` - an older
		 * version's boolean, an import, a seeder - was told "Setup wizard was
		 * completed on January 1, 1970." An owner reads that as a real date
		 * and has no way to tell it is the epoch showing through.
		 *
		 * A completion date is only printed when the value can actually be
		 * one: after the plugin itself existed, and not in the future.
		 */
		$completed_at = is_numeric( $completed ) && (int) $completed > 1451606400 && (int) $completed <= time()
			? (int) $completed
			: 0;
		?>
		<div style="margin-top: 15px;">
			<?php if ( $completed_at ) : ?>
				<p style="margin-bottom: 10px;">
					<?php
					printf(
						/* translators: %s: completion date */
						esc_html__( 'Setup wizard was completed on %s.', 'wp-sell-services' ),
						esc_html( wpss_date_label( $completed_at ) )
					);
					?>
				</p>
			<?php elseif ( $completed ) : ?>
				<p style="margin-bottom: 10px;">
					<?php esc_html_e( 'Setup wizard has been completed.', 'wp-sell-services' ); ?>
				</p>
			<?php else : ?>
				<p style="margin-bottom: 10px;">
					<?php esc_html_e( 'The setup wizard has not been completed yet.', 'wp-sell-services' ); ?>
				</p>
			<?php endif; ?>
			<a href="<?php echo esc_url( $wizard_url ); ?>" class="button button-secondary">
				<?php echo $completed ? esc_html__( 'Re-run setup wizard', 'wp-sell-services' ) : esc_html__( 'Run setup wizard', 'wp-sell-services' ); ?>
			</a>
		</div>
		<?php
	}


	/**
	 * Render the Trusted proxies textarea (its own option, wpss_trusted_proxies).
	 *
	 * @since 1.9.2
	 *
	 * @return void
	 */
	public function render_trusted_proxies_field(): void {
		printf(
			'<textarea id="wpss_trusted_proxies" name="wpss_trusted_proxies" rows="4" class="large-text code" aria-describedby="wpss_trusted_proxies_help" placeholder="10.0.0.0/8">%s</textarea>',
			esc_textarea( (string) get_option( 'wpss_trusted_proxies', '' ) )
		);
		printf(
			'<p class="description" id="wpss_trusted_proxies_help">%s</p>',
			esc_html__( 'Only needed if your site sits behind a load balancer or proxy other than Cloudflare. List its IP addresses, one per line (a range like 10.0.0.0/8 works too), so visitors are recognised individually. Cloudflare is handled automatically. Leave empty if you are not sure.', 'wp-sell-services' )
		);
	}

	/**
	 * A field's HTML id: its own 'id' arg when two options share a field key (both say
	 * 'enabled'), else the key, so existing ids and the labels that point at them keep working.
	 *
	 * @param array<string, mixed> $args Field args.
	 * @return string
	 */
	private function field_id( array $args ): string {
		return (string) ( $args['id'] ?? $args['field'] );
	}

	/**
	 * Give every single-control field its row title as its label.
	 *
	 * Core prints the row title as a <label for> only when the field passes label_for; almost none did, so
	 * screen readers announced about 70 inputs with no name (Basecamp 10617818834). One pass after every
	 * field is registered sets it for each renderer that draws one control. A checkbox already sits inside
	 * its own label, and a group of controls has no single input to name.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function label_single_controls(): void {
		global $wp_settings_fields;

		// Renderer => the arg its control id comes from (field_id() for the keyed ones, the option name for
		// the ones that save a whole option).
		$single = array(
			'render_text_field'               => 'field',
			'render_number_field'             => 'field',
			'render_select_field'             => 'field',
			'render_page_select_field'        => 'field',
			'render_ecommerce_platform_field' => 'field',
			'render_standalone_number_field'  => 'option',
			'render_standalone_email_field'   => 'option',
			'render_standalone_page_field'    => 'option',
		);

		foreach ( (array) $wp_settings_fields as $page => $sections ) {
			if ( ! str_starts_with( (string) $page, 'wpss' ) ) {
				continue;
			}
			foreach ( $sections as $section => $fields ) {
				foreach ( $fields as $id => $field ) {
					$callback = $field['callback'] ?? null;
					$args     = (array) ( $field['args'] ?? array() );
					$from     = is_array( $callback ) && $this === $callback[0] ? ( $single[ $callback[1] ] ?? '' ) : '';
					if ( '' === $from || isset( $args['label_for'] ) || ! isset( $args[ $from ] ) ) {
						continue;
					}
					$wp_settings_fields[ $page ][ $section ][ $id ]['args']['label_for'] = 'field' === $from ? $this->field_id( $args ) : (string) $args['option']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- core's own registry, adding the key core reads.
				}
			}
		}
	}

	/**
	 * Render a text field.
	 *
	 * @param array<string, mixed> $args Field arguments.
	 * @return void
	 */
	public function render_text_field( array $args ): void {
		$options = get_option( $args['option_name'], array() );
		$value   = $args['value'] ?? $options[ $args['field'] ] ?? $this->field_default( $args ) ?? '';

		printf(
			'<input type="text" id="%6$s" name="%2$s[%1$s]" value="%3$s" class="%4$s"%5$s>',
			esc_attr( $args['field'] ),
			esc_attr( $args['option_name'] ),
			esc_attr( $value ),
			esc_attr( $args['class'] ?? 'regular-text' ),
			disabled( ! empty( $args['disabled'] ), true, false ),
			esc_attr( $this->field_id( $args ) )
		);

		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( $args['description'] ) );
		}
	}

	/**
	 * Render a masked webhook-secret / API-secret field.
	 *
	 * Security contract: the stored secret value is NEVER echoed into the page.
	 * When a secret is already saved, the field shows a fixed masked placeholder
	 * and an empty input — submitting an empty value keeps the existing secret
	 * (see sanitize_secret()). Admins type a new value only when rotating the
	 * secret, so the real secret never travels to the browser in markup, browser
	 * history, autofill caches, or page-source views.
	 *
	 * Expected $args keys:
	 *   - option_name (string) Option array name.
	 *   - field       (string) Field key within the option array.
	 *   - label       (string) Optional accessible label (falls back to field).
	 *   - id          (string) Optional input id, so a caller's <label for> matches
	 *                          (falls back to field; pass one when two forms on a
	 *                          page share a field key).
	 *   - description (string) Optional help text.
	 *   - prefix      (string) Optional non-secret prefix to hint which key is set
	 *                          (e.g. 'whsec_'). Shown for recognition only.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $args Field arguments.
	 * @return void
	 */
	public function render_secret_field( array $args ): void {
		$option_name = (string) ( $args['option_name'] ?? '' );
		$field       = (string) ( $args['field'] ?? '' );
		$options     = get_option( $option_name, array() );
		$options     = is_array( $options ) ? $options : array();
		$stored      = (string) ( $options[ $field ] ?? '' );
		$has_secret  = '' !== $stored;
		$unreadable  = $has_secret && '' === wpss_decrypt_secret( $stored );
		$label       = (string) ( $args['label'] ?? $field );
		$prefix_hint = isset( $args['prefix'] ) ? (string) $args['prefix'] : '';
		$input_name  = (string) ( $args['name'] ?? $option_name . '[' . $field . ']' );
		// Gateways share key names (Stripe and Razorpay both have webhook_secret), so the default id names the option too.
		$input_id = (string) ( $args['id'] ?? sanitize_html_class( $option_name . '-' . $field ) );

		// Supplied by wp-config.php: nothing to type here, and a save never stores it.
		$constant = wpss_secret_constant( $option_name, $field );

		if ( '' !== $constant ) {
			printf(
				'<input type="password" id="%1$s" value="" disabled placeholder="%2$s" aria-label="%3$s" aria-describedby="%1$s-constant" class="regular-text">',
				esc_attr( $input_id ),
				esc_attr__( 'Set in wp-config.php', 'wp-sell-services' ),
				esc_attr( $label )
			);
			printf(
				'<p class="description" id="%1$s-constant">%2$s</p>',
				esc_attr( $input_id ),
				esc_html(
					sprintf(
						/* translators: %s: constant name, e.g. WPSS_STRIPE_LIVE_SECRET_KEY */
						__( 'This secret comes from %s and is not stored in the database. Remove the constant to manage it here.', 'wp-sell-services' ),
						$constant
					)
				)
			);
			return;
		}

		$placeholder = $has_secret
			? __( '••••••••••••  (saved — leave blank to keep)', 'wp-sell-services' )
			: __( 'Not set', 'wp-sell-services' );

		printf(
			'<div class="wpss-secret-field" data-has-secret="%1$s">',
			$has_secret ? '1' : '0'
		);

		printf(
			'<input type="password" id="%1$s" name="%2$s" value="" autocomplete="off" spellcheck="false" placeholder="%3$s" aria-label="%4$s" class="regular-text wpss-secret-field__input">',
			esc_attr( $input_id ),
			esc_attr( $input_name ),
			esc_attr( $placeholder ),
			esc_attr( $label )
		);

		printf(
			'<button type="button" class="button wpss-secret-field__toggle" aria-pressed="false" hidden>%s</button>',
			esc_html__( 'Reveal', 'wp-sell-services' )
		);

		// Tick and save to clear the saved secret; a blank field keeps it (Tax Standard section 13). Only for a
		// field stored at option[field], the shape wpss_remove_ticked_secrets() clears.
		if ( $has_secret && ! isset( $args['name'] ) ) {
			printf(
				'<label class="wpss-secret-field__remove"><input type="checkbox" name="wpss_remove_secret[%1$s][]" value="%2$s"> %3$s</label>',
				esc_attr( $option_name ),
				esc_attr( $field ),
				esc_html__( 'Remove', 'wp-sell-services' )
			);
		}

		echo '</div>';

		if ( $unreadable ) {
			// WordPress salts changed since this was saved, so it cannot be read back.
			printf(
				'<p class="description wpss-secret-field__status"><span class="wpss-secret-field__badge">%1$s</span> %2$s</p>',
				esc_html__( 'Re-enter', 'wp-sell-services' ),
				esc_html__( 'The saved value can no longer be read. Type it again to restore it.', 'wp-sell-services' )
			);
		} elseif ( $has_secret && '' !== $prefix_hint ) {
			printf(
				'<p class="description wpss-secret-field__status"><span class="wpss-secret-field__badge">%1$s</span> %2$s</p>',
				esc_html__( 'Configured', 'wp-sell-services' ),
				esc_html(
					sprintf(
						/* translators: %s: non-secret key prefix, e.g. whsec_ */
						__( 'A secret starting with %s is stored. Type a new value to replace it.', 'wp-sell-services' ),
						$prefix_hint
					)
				)
			);
		} elseif ( $has_secret ) {
			printf(
				'<p class="description wpss-secret-field__status"><span class="wpss-secret-field__badge">%1$s</span> %2$s</p>',
				esc_html__( 'Configured', 'wp-sell-services' ),
				esc_html__( 'A secret is stored. Type a new value to replace it.', 'wp-sell-services' )
			);
		}

		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $args['description'] ) );
		}
	}

	/**
	 * Sanitize a masked secret value for a settings field.
	 *
	 * Companion to render_secret_field(). An empty submitted value means
	 * "keep the existing secret" (the input is always rendered blank), so the
	 * admin never has to re-enter the secret to save unrelated fields. A
	 * non-empty value replaces the stored secret.
	 *
	 * @since 1.6.0
	 *
	 * @param string $submitted   Raw submitted value.
	 * @param string $option_name Option array name holding the stored secret.
	 * @param string $field       Field key within the option array.
	 * @return string Sanitized secret to persist.
	 */
	public function sanitize_secret( string $submitted, string $option_name, string $field ): string {
		$submitted = trim( wp_unslash( $submitted ) );

		if ( '' === $submitted ) {
			$options = get_option( $option_name, array() );
			$options = is_array( $options ) ? $options : array();
			return isset( $options[ $field ] ) ? (string) $options[ $field ] : '';
		}

		return sanitize_text_field( $submitted );
	}

	/**
	 * Render number field.
	 *
	 * @param array<string, mixed> $args Field arguments.
	 * @return void
	 */
	public function render_number_field( array $args ): void {
		$options = get_option( $args['option_name'], array() );
		$value   = $args['value'] ?? $options[ $args['field'] ] ?? $this->field_default( $args ) ?? 0;

		$min  = (float) ( $args['min'] ?? 0 );
		$max  = (float) ( $args['max'] ?? 100 );
		$step = $args['step'] ?? 1;

		// A STORED value outside this field's constraints must never make the
		// form unsubmittable.
		//
		// min/max/step are browser constraints on the whole FORM, not just this
		// field: if the stored value violates one, the browser refuses to submit
		// and — when the offending field is scrolled out of view — the admin
		// sees nothing at all. Save simply appears dead, and one bad value
		// silently bricks every other setting on that tab. Reproduced
		// 2026-07-23: auto_withdrawal_threshold = 40 against min = 100 made the
		// entire Payout Settings form unsubmittable, so clearance_days could not
		// be saved either.
		//
		// Such a value arrives from an older release with different bounds, a
		// migration, a filter, WP-CLI or a direct DB edit — and nothing warns.
		// So relax the constraints just enough to let the form through, keeping
		// the TRUE value on screen (clamping the display would show a number
		// that is not what is stored).
		//
		// Nothing is weakened by this: min/max/step are browser hints only, and
		// the sanitizer for each option group is the real authority on what may
		// be stored. Where a bound genuinely matters it must be enforced THERE
		// (as sanitize_payouts_settings does for clearance_days) — never left to
		// an attribute a posted request can ignore anyway.
		if ( is_numeric( $value ) ) {
			$numeric_value = (float) $value;
			$min           = min( $min, $numeric_value );
			$max           = max( $max, $numeric_value );

			// Step is measured from min, so a stored value off the ladder (120
			// against min 100 step 50) blocks submission just as hard as an
			// out-of-range one. Fall back to a free-form step for that render
			// only; valid values keep the intended stepping.
			if ( is_numeric( $step ) && (float) $step > 0 ) {
				$offset = ( $numeric_value - $min ) / (float) $step;
				if ( abs( $offset - round( $offset ) ) > 0.00001 ) { // not-money: a settings offset
					$step = 'any';
				}
			}
		}

		printf(
			'<input type="number" id="%7$s" name="%2$s[%1$s]" value="%3$s" min="%4$s" max="%5$s" step="%6$s" class="small-text">',
			esc_attr( $args['field'] ),
			esc_attr( $args['option_name'] ),
			esc_attr( (string) $value ),
			esc_attr( self::format_number_attr( $min ) ),
			esc_attr( self::format_number_attr( $max ) ),
			esc_attr( (string) $step ),
			esc_attr( $this->field_id( $args ) )
		);

		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( $args['description'] ) );
		}
	}

	/**
	 * Format a bound for a number input's min/max attribute.
	 *
	 * Keeps whole numbers whole — `min="0"`, not `min="0.0"` — while preserving
	 * a genuine decimal bound (a 2.5 % rate stays 2.5).
	 *
	 * @since 1.3.0
	 *
	 * @param float $bound Bound value.
	 * @return string Attribute-ready value.
	 */
	private static function format_number_attr( float $bound ): string {
		if ( abs( $bound - round( $bound ) ) < 0.00001 ) { // not-money: a settings field bound
			return (string) (int) round( $bound ); // not-money: a settings field bound
		}

		return rtrim( rtrim( number_format( $bound, 4, '.', '' ), '0' ), '.' ); // not-money: a settings field bound
	}

	/**
	 * Render select field.
	 *
	 * @param array<string, mixed> $args Field arguments.
	 * @return void
	 */
	public function render_select_field( array $args ): void {
		$options = get_option( $args['option_name'], array() );
		$value   = $args['value'] ?? $options[ $args['field'] ] ?? $this->field_default( $args ) ?? '';

		// A disabled select is not submitted, so the sanitizer keeps the stored value.
		printf(
			'<select id="%4$s" name="%2$s[%1$s]"%3$s>',
			esc_attr( $args['field'] ),
			esc_attr( $args['option_name'] ),
			disabled( ! empty( $args['disabled'] ), true, false ),
			esc_attr( $this->field_id( $args ) )
		);

		foreach ( $args['options'] as $option_value => $option_label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $option_value ),
				selected( $value, $option_value, false ),
				esc_html( $option_label )
			);
		}

		echo '</select>';

		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( $args['description'] ) );
		}
	}

	/**
	 * The wallet providers to choose from.
	 *
	 * @since 2.1.1
	 *
	 * @return array<string, string> Provider id => name.
	 */
	public function get_wallet_provider_options(): array {
		$providers = array();

		if ( class_exists( '\\WPSellServicesPro\\Integrations\\Wallets\\WalletManager' ) ) {
			foreach ( \WPSellServicesPro\Integrations\Wallets\WalletManager::get_instance()->get_providers() as $id => $provider ) {
				$providers[ $id ] = method_exists( $provider, 'get_name' ) ? $provider->get_name() : ucfirst( $id );
			}
		}

		if ( empty( $providers ) ) {
			foreach ( \WPSellServices\Core\Plugin::get_instance()->get_wallet_providers() as $id => $provider ) {
				$providers[ $id ] = is_object( $provider ) && method_exists( $provider, 'get_name' ) ? $provider->get_name() : ucfirst( (string) $id );
			}
		}

		if ( empty( $providers ) ) {
			$providers = array( 'internal' => __( 'Internal wallet', 'wp-sell-services' ) );
		}

		return $providers;
	}

	/**
	 * Render the wallet provider select.
	 *
	 * Lists every registered wallet provider (Pro's WalletManager when
	 * present, otherwise the free registry) and writes the single canonical
	 * `wpss_wallet_provider` option both sides read.
	 *
	 * @return void
	 */
	public function render_wallet_provider_field(): void {
		$providers = $this->get_wallet_provider_options();
		$selected = get_option( 'wpss_wallet_provider', 'internal' );
		?>
		<select id="wpss_wallet_provider" name="wpss_wallet_provider">
			<?php foreach ( $providers as $id => $label ) : ?>
				<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $selected, $id ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php if ( '' !== (string) $selected && 'internal' !== $selected && ! isset( $providers[ $selected ] ) ) : ?>
			<p class="notice notice-warning inline" role="alert">
				<?php
				printf(
					/* translators: %s: wallet provider id saved in settings */
					esc_html__( 'The saved wallet provider "%s" is not active, so vendor balances are being held in the Internal Wallet. Activate its plugin, or save this page to choose another provider.', 'wp-sell-services' ),
					esc_html( (string) $selected )
				);
				?>
			</p>
		<?php endif; ?>
		<?php
		// Says what the free plugin already does BEFORE describing what a
		// provider adds. The old wording opened with "wallet integration" and
		// "when their plugin is active", which read as "vendors have no wallet
		// until I install something" - so owners bought Pro for a balance they
		// already had (Basecamp 10235851532).
		?>
		<p class="description">
			<?php esc_html_e( 'Vendor earnings, balances and withdrawals already work with no wallet plugin installed - that is the Internal Wallet below. A provider does not add the wallet; it changes where the balance is held, so it can sit alongside one you already run. Each appears here only while its plugin is active.', 'wp-sell-services' ); ?>
		</p>
		<?php
	}

	/**
	 * Register tuning options that previously had no writer anywhere
	 * (Basecamp #9985175023). Each is a STANDALONE option (not part of a
	 * settings array) so the existing runtime read sites keep their keys.
	 *
	 * @return void
	 */
	private function register_tuning_settings(): void {
		$number = fn( string $option, string $group, string $section, string $label, array $args ) => array(
			register_setting(
				$group,
				$option,
				array(
					// Clamp to the field's own min/max: the HTML attributes are client-only.
					// (int), not absint(): absint() turned -4 into 4 before the clamp saw it.
					'sanitize_callback' => static function ( $value ) use ( $args, $option ) {
						if ( null === $value ) {
							// A disabled field (a shop owns it) is not posted; keep what is stored.
							return get_option( $option, $args['default'] ?? 0 );
						}
						$value = ( $args['float'] ?? false ) ? (float) $value : (int) $value;
						// The same form posts the old currency's places back; they follow the new currency (see above).
						$old = self::$currency_changed_from;
						if ( 'wpss_decimal_places' === $option && '' !== $old && $value === wpss_get_currency_decimals( $old ) ) {
							$value = wpss_get_currency_decimals();
						}
						return max( $args['min'] ?? $value, min( $args['max'] ?? $value, $value ) );
					},
				)
			),
			add_settings_field(
				$option,
				$label,
				array( $this, 'render_standalone_number_field' ),
				$group,
				$section,
				array_merge( array( 'option' => $option ), $args )
			),
		);

		// General: order amount limits + currency decimals (exposed via GET /settings).
		$number(
			'wpss_decimal_places',
			'wpss_general',
			'wpss_general_section',
			__( 'Price decimal places', 'wp-sell-services' ),
			array(
				'default'     => wpss_get_currency_decimals(),
				'value'       => '' !== wpss_currency_owner() ? wpss_get_decimal_places( wpss_get_currency() ) : null,
				'disabled'    => '' !== wpss_currency_owner(),
				'min'         => 0,
				'max'         => 4,
				'description' => $this->money_field_note( __( 'Decimal places used when formatting prices in the store currency. A currency without minor units (JPY, KRW) always shows whole amounts.', 'wp-sell-services' ) ),
			)
		);
		$number(
			'wpss_min_order_amount',
			'wpss_general',
			'wpss_general_section',
			__( 'Minimum order amount', 'wp-sell-services' ),
			array(
				'default'     => 5,
				'min'         => 0,
				'max'         => 100000,
				'float'       => true,
				'step'        => '0.01',
				'description' => __( 'Smallest order total buyers can place.', 'wp-sell-services' ),
			)
		);
		$number(
			'wpss_max_order_amount',
			'wpss_general',
			'wpss_general_section',
			__( 'Maximum order amount', 'wp-sell-services' ),
			array(
				'default'     => 10000,
				'min'         => 0,
				'max'         => 10000000,
				'float'       => true,
				'step'        => '0.01',
				'description' => __( 'The most one payment can be, tax included. Also applies to new tips, proposals, milestones and extensions. 0 means no limit.', 'wp-sell-services' ),
			)
		);

		// Orders: extension + buyer-request tuning.
		$number(
			'wpss_max_extension_days',
			'wpss_orders',
			'wpss_orders_section',
			__( 'Max extension days', 'wp-sell-services' ),
			array(
				'default'     => 14,
				'min'         => 1,
				'max'         => 90,
				'description' => __( 'Longest deadline extension a vendor can quote on an order.', 'wp-sell-services' ),
			)
		);
		$number(
			'wpss_request_expiry_days',
			'wpss_orders',
			'wpss_orders_section',
			__( 'Buyer request expiry (days)', 'wp-sell-services' ),
			array(
				'default'     => 30,
				'min'         => 1,
				'max'         => 365,
				'description' => __( 'Open buyer requests expire after this many days.', 'wp-sell-services' ),
			)
		);

		// Disputes: SLA timing + escalation contact.
		add_settings_section(
			'wpss_disputes_section',
			__( 'Disputes', 'wp-sell-services' ),
			'__return_empty_string',
			'wpss_orders'
		);
		$number(
			'wpss_dispute_response_days',
			'wpss_orders',
			'wpss_disputes_section',
			__( 'Response window (days)', 'wp-sell-services' ),
			array(
				'default'     => 3,
				'min'         => 1,
				'max'         => 30,
				'description' => __( 'Days the other party has to respond to a dispute before it can escalate.', 'wp-sell-services' ),
			)
		);
		$number(
			'wpss_dispute_reminder_days',
			'wpss_orders',
			'wpss_disputes_section',
			__( 'Reminder after (days)', 'wp-sell-services' ),
			array(
				'default'     => 2,
				'min'         => 1,
				'max'         => 30,
				'description' => __( 'Days of silence before a dispute reminder email is sent.', 'wp-sell-services' ),
			)
		);
		$number(
			'wpss_dispute_auto_escalate_days',
			'wpss_orders',
			'wpss_disputes_section',
			__( 'Auto-escalate after (days)', 'wp-sell-services' ),
			array(
				'default'     => 7,
				'min'         => 1,
				'max'         => 60,
				'description' => __( 'Unresolved disputes escalate to admin review after this many days.', 'wp-sell-services' ),
			)
		);

		register_setting( 'wpss_orders', 'wpss_dispute_admin_email', array( 'sanitize_callback' => 'sanitize_email' ) );
		add_settings_field(
			'wpss_dispute_admin_email',
			__( 'Dispute notifications email', 'wp-sell-services' ),
			array( $this, 'render_standalone_email_field' ),
			'wpss_orders',
			'wpss_disputes_section',
			array(
				'option'      => 'wpss_dispute_admin_email',
				'description' => __( 'Escalated disputes are sent here. Leave blank to use the site admin email.', 'wp-sell-services' ),
			)
		);

		// Vendor: portfolio caps.
		$number(
			'wpss_max_portfolio_items',
			'wpss_vendor',
			'wpss_vendor_section',
			__( 'Max portfolio items', 'wp-sell-services' ),
			array(
				'default'     => 50,
				'min'         => 1,
				'max'         => 500,
				'description' => __( 'Portfolio items each vendor can publish.', 'wp-sell-services' ),
			)
		);
		$number(
			'wpss_max_featured_portfolio',
			'wpss_vendor',
			'wpss_vendor_section',
			__( 'Max featured portfolio items', 'wp-sell-services' ),
			array(
				'default'     => 6,
				'min'         => 1,
				'max'         => 24,
				'description' => __( 'Portfolio items a vendor can mark as featured.', 'wp-sell-services' ),
			)
		);

		// Advanced: audit log retention.
		$number(
			'wpss_audit_log_retention_days',
			'wpss_advanced',
			'wpss_advanced_section',
			__( 'Audit log retention (days)', 'wp-sell-services' ),
			array(
				'default'     => AuditLogService::RETENTION_DEFAULT,
				'min'         => 0,
				'max'         => 3650,
				'description' => __( 'Audit log entries older than this are pruned. 0 keeps entries forever.', 'wp-sell-services' ),
			)
		);

		// Pages: confirmation + terms mapping.
		foreach ( array(
			'wpss_order_confirmation_page' => array( __( 'Order confirmation page', 'wp-sell-services' ), __( 'Custom thank-you page buyers land on after checkout. Leave unset to use the default order view.', 'wp-sell-services' ) ),
			'wpss_terms_page'              => array( __( 'Terms & conditions page', 'wp-sell-services' ), __( 'Map your own page - we never publish one. Linked from checkout and exposed to API clients. Privacy Policy comes from Settings > Privacy.', 'wp-sell-services' ) ),
		) as $option => $labels ) {
			register_setting( 'wpss_pages', $option, array( 'sanitize_callback' => 'absint' ) );
			add_settings_field(
				$option,
				$labels[0],
				array( $this, 'render_standalone_page_field' ),
				'wpss_pages',
				'wpss_pages_section',
				array(
					'option'      => $option,
					'description' => $labels[1],
				)
			);
		}
	}

	/**
	 * Render a number input for a standalone option.
	 *
	 * @param array<string, mixed> $args Field arguments (option, default, min, max, step, description).
	 * @return void
	 */
	public function render_standalone_number_field( array $args ): void {
		$option = (string) $args['option'];
		$value  = $args['value'] ?? get_option( $option, $args['default'] ?? 0 );

		printf(
			'<input type="number" id="%1$s" name="%1$s" value="%2$s" class="small-text" min="%3$s" max="%4$s" step="%5$s"%6$s>',
			esc_attr( $option ),
			esc_attr( (string) $value ),
			esc_attr( (string) ( $args['min'] ?? 0 ) ),
			esc_attr( (string) ( $args['max'] ?? 999999 ) ),
			esc_attr( (string) ( $args['step'] ?? '1' ) ),
			disabled( ! empty( $args['disabled'] ), true, false )
		);

		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $args['description'] ) );
		}
	}

	/**
	 * Render an email input for a standalone option.
	 *
	 * @param array<string, mixed> $args Field arguments (option, description).
	 * @return void
	 */
	public function render_standalone_email_field( array $args ): void {
		$option = (string) $args['option'];

		printf(
			'<input type="email" id="%1$s" name="%1$s" value="%2$s" class="regular-text" placeholder="%3$s">',
			esc_attr( $option ),
			esc_attr( (string) get_option( $option, '' ) ),
			esc_attr( get_option( 'admin_email' ) )
		);

		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $args['description'] ) );
		}
	}

	/**
	 * Build the walker that disambiguates same-titled pages in a dropdown.
	 *
	 * @since 1.5.1
	 *
	 * @return PageDropdownWalker
	 */
	private function page_dropdown_walker(): PageDropdownWalker {
		return new PageDropdownWalker( get_pages( array( 'post_status' => 'publish' ) ) ?: array() );
	}

	/**
	 * Render a page dropdown for a standalone option.
	 *
	 * @param array<string, mixed> $args Field arguments (option, description).
	 * @return void
	 */
	public function render_standalone_page_field( array $args ): void {
		$option = (string) $args['option'];

		$dropdown = wp_dropdown_pages( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_dropdown_pages_wp_dropdown_pages
			array(
				'name'              => esc_attr( $option ),
				'id'                => esc_attr( $option ),
				'selected'          => (int) get_option( $option, 0 ),
				'show_option_none'  => esc_html__( '— Not set —', 'wp-sell-services' ),
				'option_none_value' => '0',
				'echo'              => 0,
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A Walker OBJECT passed as an argument, not output. The sniff sees `$this` inside a function call that can echo.
				'walker'            => $this->page_dropdown_walker(),
			)
		);

		echo wp_kses(
			$dropdown,
			array(
				'select' => array(
					'name'  => true,
					'id'    => true,
					'class' => true,
				),
				'option' => array(
					'value'    => true,
					'selected' => true,
					'class'    => true,
				),
			)
		);

		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $args['description'] ) );
		}
	}

	/**
	 * Render checkbox field.
	 *
	 * @param array<string, mixed> $args Field arguments.
	 * @return void
	 */
	public function render_checkbox_field( array $args ): void {
		$options = get_option( $args['option_name'], array() );
		$value   = $args['value'] ?? $options[ $args['field'] ] ?? $this->field_default( $args ) ?? false;

		/*
		 * The hidden 0 is what makes unchecking possible.
		 *
		 * A browser omits an unchecked box from the POST entirely, and the
		 * sanitizers guard every key with array_key_exists - deliberately, so a
		 * partial `wp option patch` or a migration cannot wipe keys it never
		 * mentioned. The two rules together meant an unchecked box looked like
		 * "not submitted", the stored 1 survived, and the owner could turn
		 * these settings ON but never OFF (Basecamp 10304564392).
		 *
		 * Pairing the checkbox with a hidden 0 means the key is ALWAYS present
		 * on a real form submit, so absent still safely means "not this form"
		 * while unchecked now means false. Fixed here rather than in the
		 * sanitizers so every checkbox on every tab gets it, not the two that
		 * were reported.
		 */
		printf(
			'<input type="hidden" name="%2$s[%1$s]" value="0"><label><input type="checkbox" id="%5$s" name="%2$s[%1$s]" value="1" %3$s> %4$s</label>',
			esc_attr( $args['field'] ),
			esc_attr( $args['option_name'] ),
			checked( $value, true, false ),
			esc_html( $args['label'] ?? '' ),
			esc_attr( $this->field_id( $args ) )
		);

		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( $args['description'] ) );
		}
	}

	/**
	 * Description for a money-format field: who sets it on a shop route, else the given note.
	 *
	 * @param string $note Note for our own checkout.
	 * @return string
	 */
	private function money_field_note( string $note ): string {
		$owner = wpss_currency_owner();

		/* translators: %s: shop plugin name, e.g. WooCommerce */
		return '' !== $owner ? sprintf( __( 'Set by %s. Change it in its settings.', 'wp-sell-services' ), $owner ) : $note;
	}

	/**
	 * Default for a field: the shared wpss_settings_defaults() entry, else the
	 * field's own 'default' for option groups the shared list does not cover.
	 *
	 * @since 1.7.1
	 *
	 * @param array<string, mixed> $args Field arguments.
	 * @return mixed
	 */
	private function field_default( array $args ) {
		return wpss_settings_defaults()[ $args['option_name'] ][ $args['field'] ] ?? $args['default'] ?? null;
	}

	/**
	 * The e-commerce platforms to choose from, with whether each is ready.
	 *
	 * @since 2.1.1
	 *
	 * @return array<string, string> Adapter id => label.
	 */
	public function get_platform_options(): array {
		$integration_mgr = wpss()->get_integration_manager();
		$registered      = $integration_mgr ? $integration_mgr->get_adapters() : array();

		// Build adapter options with availability status.
		$platform_options = array(
			'auto' => __( 'Auto-detect (recommended)', 'wp-sell-services' ),
		);

		foreach ( $registered as $id => $adapter ) {
			$name      = $adapter->get_name();
			$is_active = $adapter->is_active();
			$status    = $is_active ? __( 'Available', 'wp-sell-services' ) : __( 'Not installed', 'wp-sell-services' );

			/**
			 * Filter the status word shown beside one platform.
			 *
			 * "Available" only means the platform's plugin is installed. A rail
			 * that is installed but cannot yet take a purchase has to say so
			 * here, or the owner reads it as working. Pro uses this for its beta
			 * rails.
			 *
			 * @since 1.7.1
			 *
			 * @param string $status    Status word, plain text.
			 * @param string $id        Adapter id.
			 * @param bool   $is_active Whether the platform's plugin is active.
			 */
			$status = (string) apply_filters( 'wpss_ecommerce_platform_status', $status, $id, $is_active );

			$platform_options[ $id ] = sprintf( '%s (%s)', $name, $status );
		}

		return $platform_options;
	}

	/**
	 * Render e-commerce platform selection field.
	 *
	 * @param array<string, mixed> $args Field arguments.
	 * @return void
	 */
	public function render_ecommerce_platform_field( array $args ): void {
		$options = get_option( $args['option_name'], array() );
		$value   = $options[ $args['field'] ] ?? 'auto';

		$integration_mgr  = wpss()->get_integration_manager();
		$active_adapter   = $integration_mgr ? $integration_mgr->get_active_adapter() : null;
		$platform_options = $this->get_platform_options();

		printf(
			'<select id="%1$s" name="%2$s[%1$s]">',
			esc_attr( $args['field'] ),
			esc_attr( $args['option_name'] )
		);

		foreach ( $platform_options as $option_value => $option_label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $option_value ),
				selected( $value, $option_value, false ),
				esc_html( $option_label )
			);
		}

		echo '</select>';

		// Show current active platform.
		if ( $active_adapter ) {
			printf(
				'<p class="description"><strong>%s:</strong> %s</p>',
				esc_html__( 'Currently active', 'wp-sell-services' ),
				esc_html( $active_adapter->get_name() )
			);
		} else {
			printf(
				'<p class="description" style="color: #d63638;">%s</p>',
				esc_html__( 'No e-commerce platform detected. Please check your configuration.', 'wp-sell-services' )
			);
		}

		/**
		 * Filter the platform field description.
		 *
		 * Pro appends why a rail is missing from the list (beta rails).
		 *
		 * @since 1.7.1
		 *
		 * @param string $description Field description, plain text.
		 */
		$description = apply_filters(
			'wpss_ecommerce_platform_description',
			__( 'Select which e-commerce platform should handle service checkouts. Standalone checkout is included. Pro adds WooCommerce.', 'wp-sell-services' )
		);

		printf( '<p class="description">%s</p>', esc_html( $description ) );
	}

	/**
	 * Render page select field.
	 *
	 * @param array<string, mixed> $args Field arguments.
	 * @return void
	 */
	public function render_page_select_field( array $args ): void {
		$options    = get_option( $args['option_name'], array() );
		$value      = $options[ $args['field'] ] ?? '';
		$page_title = $args['page_title'] ?? '';
		// A page that changes sign-in for the whole site: say what "none" means.
		$takes_over = ! empty( wpss_get_page_definitions()[ $args['field'] ]['takes_over'] );

		echo '<div class="wpss-page-select-wrap">';

		wp_dropdown_pages(
			array(
				'name'              => esc_attr( $args['option_name'] . '[' . $args['field'] . ']' ),
				'id'                => esc_attr( $args['field'] ),
				'show_option_none'  => $takes_over ? esc_html__( "None (use this site's own login)", 'wp-sell-services' ) : esc_html__( '— Select —', 'wp-sell-services' ),
				'option_none_value' => '',
				'selected'          => esc_attr( $value ),
				'class'             => 'wpss-page-dropdown',
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A Walker OBJECT passed as an argument, not output. The sniff sees `$this` inside a function call that can echo.
				'walker'            => $this->page_dropdown_walker(),
			)
		);

		// Create page button.
		printf(
			'<button type="button" class="button wpss-create-page" data-field="%s" data-title="%s">%s</button>',
			esc_attr( $args['field'] ),
			esc_attr( $page_title ),
			esc_html__( 'Create page', 'wp-sell-services' )
		);

		// View page link (only show if page is selected).
		if ( $value ) {
			printf(
				'<a href="%s" class="button wpss-view-page" target="_blank">%s</a>',
				esc_url( get_permalink( $value ) ),
				esc_html__( 'View', 'wp-sell-services' )
			);
		} else {
			printf(
				'<a href="#" class="button wpss-view-page" target="_blank" style="display:none;">%s</a>',
				esc_html__( 'View', 'wp-sell-services' )
			);
		}

		echo '</div>';

		if ( $takes_over ) {
			printf(
				'<p class="description">%s</p>',
				esc_html__( 'When a page is chosen, every Sign in link on the site (the theme and other plugins included) goes to it. Choose None if a membership, security or two-factor plugin already provides your sign in page.', 'wp-sell-services' )
			);
		}
	}

	/**
	 * Sanitize general settings.
	 *
	 * @param mixed $input Raw input (may be null from register_setting).
	 * @return array<string, mixed> Sanitized input.
	 */
	public function sanitize_general_settings( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();

		// Start from what is stored, not from an empty array. Returning only the
		// keys this panel renders silently deletes every other key in
		// wpss_general, so anything added later - a future tab, a migration, an
		// integration - is destroyed the next time an owner saves this screen.
		// Same defect that was fixed on the Pages tab.
		$existing  = get_option( 'wpss_general', array() );
		$existing  = is_array( $existing ) ? $existing : array();
		$sanitized = $existing;

		/*
		 * ABSENT IS NOT EMPTY.
		 *
		 * register_setting() hangs this sanitizer on sanitize_option_wpss_general,
		 * so it runs for EVERY update_option( 'wpss_general', ... ) - not just a
		 * settings-form submit. `wp option patch`, a migration, a Pro feature or a
		 * unit test all pass a PARTIAL array, and defaulting an absent key
		 * overwrites a stored value nobody asked to change.
		 *
		 * For `ecommerce_platform` that is not cosmetic: absent became 'auto',
		 * which resolves to whichever cart plugin is detected first, so a
		 * one-key patch silently moved the site's PAYMENT RAIL. Reproduced by
		 * accident here - `wp option patch insert wpss_general
		 * checkout_account_creation 1` flipped a standalone site to EDD, changing
		 * who takes the money, with nothing in the UI to show it.
		 *
		 * The guard below is the same one the `use_marketplace_cart_link` block
		 * further down already carries; these three keys never got it.
		 */
		if ( array_key_exists( 'platform_name', $input ) ) {
			// Platform name defaults to site name if empty.
			$platform_name              = sanitize_text_field( (string) $input['platform_name'] );
			$sanitized['platform_name'] = '' !== $platform_name ? $platform_name : get_bloginfo( 'name' );
		}

		self::$currency_changed_from = '';
		if ( array_key_exists( 'currency', $input ) ) {
			$currency = wpss_validate_store_currency( sanitize_text_field( (string) $input['currency'] ) );
			if ( is_wp_error( $currency ) ) {
				add_settings_error( 'wpss_general', $currency->get_error_code(), $currency->get_error_message() . ' ' . __( 'The previous currency was kept.', 'wp-sell-services' ) );
			} else {
				$sanitized['currency'] = $currency;
				$old                   = wpss_get_currency();
				if ( $currency !== $old ) {
					self::$currency_changed_from = $old;
					// Places equal to the old currency's own were never customised: let them follow the new one
					// (USD 2 -> KWD 3). Covers the setup wizard, which saves the currency without this field.
					if ( (int) get_option( 'wpss_decimal_places', -1 ) === wpss_get_currency_decimals( $old ) ) {
						delete_option( 'wpss_decimal_places' );
					}
				}
			}
		}

		foreach ( array( 'thousand_separator', 'decimal_separator' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				// A space is a real thousand separator (1 234,56), so only tags are stripped, not whitespace.
				$sanitized[ $key ] = mb_substr( wp_strip_all_tags( (string) $input[ $key ] ), 0, 3 );
			}
		}
		if ( '' === ( $sanitized['decimal_separator'] ?? '.' ) || ( $sanitized['decimal_separator'] ?? '.' ) === ( $sanitized['thousand_separator'] ?? ',' ) ) {
			$sanitized['decimal_separator'] = $existing['decimal_separator'] ?? '.';
			if ( $sanitized['decimal_separator'] === ( $sanitized['thousand_separator'] ?? ',' ) ) {
				$sanitized['thousand_separator'] = $existing['thousand_separator'] ?? ',';
			}
		}

		$previous = (string) ( $existing['ecommerce_platform'] ?? 'auto' );

		if ( array_key_exists( 'ecommerce_platform', $input ) ) {
			$sanitized['ecommerce_platform'] = sanitize_key( (string) $input['ecommerce_platform'] );
		}

		// Changing the rail changes which rewrite rules exist (each rail adds its
		// own checkout and account routes). Without a flush those stay stale
		// until somebody happens to re-save Permalinks. The payment callback
		// route is registered on every rail, so webhooks are not affected.
		//
		// Deferred through the transient the plugin already uses rather than
		// flushed inline, because this runs during option save - before the new
		// rail's adapter has registered its rules, so an inline flush would
		// persist the OLD rail's rule set again.
		if ( $previous !== (string) ( $sanitized['ecommerce_platform'] ?? 'auto' ) ) {
			set_transient( 'wpss_flush_rewrite_rules', true, MINUTE_IN_SECONDS );
		}

		// Checkout reassurance badges. Owner-authored text for a public page,
		// so it is sanitised as plain text - no markup, no shortcodes.
		if ( array_key_exists( 'checkout_badges_enabled', $input ) ) {
			$sanitized['checkout_badges_enabled'] = ! empty( $input['checkout_badges_enabled'] );
		}

		// The field only renders when WooCommerce is active, so an absent key
		// must not clear a stored preference on a site that has since
		// deactivated Woo — same trap that once wiped wpss_pages['cart'].
		// The checkbox sends a hidden 0, so present means "this form"; the
		// General form no longer carries it since the Checkout tab split.
		if ( array_key_exists( 'use_marketplace_cart_link', $input ) ) {
			// '' (not false) when unticked, so the derived default stays in charge.
			$sanitized['use_marketplace_cart_link'] = empty( $input['use_marketplace_cart_link'] ) ? '' : true;
		}

		if ( array_key_exists( 'checkout_account_creation', $input ) ) {
			$sanitized['checkout_account_creation'] = ! empty( $input['checkout_account_creation'] );
		}

		if ( array_key_exists( 'currency_position', $input ) ) {
			$sanitized['currency_position'] = in_array( $input['currency_position'], wpss_currency_positions(), true ) ? $input['currency_position'] : 'before';
		}

		// Only the Checkout form carries the badge table; the General form
		// saving without it must not empty it.
		if ( isset( $input['checkout_badges'] ) && is_array( $input['checkout_badges'] ) ) {
			$badges = array();
			foreach ( wpss_get_checkout_badge_defaults() as $key => $unused ) {
				$badges[ $key ] = array(
					'title' => sanitize_text_field( (string) ( $input['checkout_badges'][ $key ]['title'] ?? '' ) ),
					'note'  => sanitize_text_field( (string) ( $input['checkout_badges'][ $key ]['note'] ?? '' ) ),
				);
			}

			$sanitized['checkout_badges'] = $badges;
		}

		// Written by wpss_save_payment_methods(); only registered gateway ids, first = default.
		if ( isset( $input['payment_methods'] ) && is_array( $input['payment_methods'] ) ) {
			$known                        = array_map( 'strval', array_keys( wpss()->get_payment_gateways() ) );
			$sanitized['payment_methods'] = array_values( array_intersect( array_unique( array_map( static fn( $id ) => sanitize_key( (string) $id ), $input['payment_methods'] ) ), $known ) );
		}

		return $sanitized;
	}

	/**
	 * Sanitize commission settings.
	 *
	 * @param array<string, mixed>|null $input Raw input (null when all checkboxes unchecked).
	 * @return array<string, mixed> Sanitized input.
	 */
	public function sanitize_commission_settings( ?array $input ): array {
		$input     = $input ?? array();
		$sanitized = array();

		$sanitized['commission_rate']     = min( 50, max( 0, (float) ( $input['commission_rate'] ?? 10 ) ) );
		$sanitized['enable_vendor_rates'] = ! empty( $input['enable_vendor_rates'] );

		// Tip commission rate is optional; empty string means "match the main
		// commission rate at runtime" rather than a saved 0 (which means
		// "no platform cut"). Admins can clear the field to revert to the
		// matching-rate behavior.
		//
		// Absent from the POST is not the same as cleared. The field is not
		// rendered while tipping is off, and without this the next save of the
		// Commission tab would quietly wipe a rate the owner set - so switching
		// tipping back on would come back to the wrong commission.
		if ( ! array_key_exists( 'tip_commission_rate', $input ) ) {
			$existing                         = get_option( 'wpss_commission', array() );
			$sanitized['tip_commission_rate'] = is_array( $existing ) && array_key_exists( 'tip_commission_rate', $existing )
				? $existing['tip_commission_rate']
				: '';

			return $sanitized;
		}

		$tip_rate_raw = $input['tip_commission_rate'];
		if ( '' === $tip_rate_raw ) {
			$sanitized['tip_commission_rate'] = '';
		} else {
			$sanitized['tip_commission_rate'] = min( 50, max( 0, (float) $tip_rate_raw ) );
		}

		return $sanitized;
	}

	/**
	 * Sanitize payouts settings.
	 *
	 * @param array<string, mixed>|null $input Raw input (null when all checkboxes unchecked).
	 * @return array<string, mixed> Sanitized input.
	 */
	public function sanitize_payouts_settings( ?array $input ): array {
		$input     = $input ?? array();
		$sanitized = array();

		$sanitized['min_withdrawal'] = $this->clamp_number( 'min_withdrawal', $input['min_withdrawal'] ?? 50 );

		// 0 is a legitimate, supported value: pay vendors out the moment an
		// order completes (owner decision 2026-07-23 — see the field definition
		// for why the wallet ledger makes that safe). Capped at 90 to match the
		// field, enforced HERE and not just by the max attribute, which is only
		// a browser hint a posted value can sail straight past.
		$sanitized['clearance_days']            = min( 90, max( 0, (int) ( $input['clearance_days'] ?? 0 ) ) );
		$sanitized['auto_withdrawal_enabled']   = ! empty( $input['auto_withdrawal_enabled'] );
		$sanitized['auto_withdrawal_threshold'] = $this->clamp_number( 'auto_withdrawal_threshold', $input['auto_withdrawal_threshold'] ?? 500 );
		$sanitized['auto_withdrawal_schedule']  = sanitize_key( $input['auto_withdrawal_schedule'] ?? 'monthly' );

		// Validate schedule.
		$valid_schedules = array( 'weekly', 'biweekly', 'monthly' );
		if ( ! in_array( $sanitized['auto_withdrawal_schedule'], $valid_schedules, true ) ) {
			$sanitized['auto_withdrawal_schedule'] = 'monthly';
		}

		return $sanitized;
	}

	/**
	 * Sanitize tax settings.
	 *
	 * @param array<string, mixed>|null $input Raw input (null when all checkboxes unchecked).
	 * @return array<string, mixed> Sanitized input.
	 */
	public function sanitize_tax_settings( ?array $input ): array {
		$input     = $input ?? array();
		$stored    = get_option( 'wpss_tax', array() );
		$stored    = is_array( $stored ) ? $stored : array();
		$sanitized = array();

		$sanitized['enable_tax'] = ! empty( $input['enable_tax'] );
		$sanitized['tax_label']  = sanitize_text_field( $input['tax_label'] ?? '' );
		// A blank label would print as " (20%)" on checkout; keep the default instead.
		if ( '' === trim( $sanitized['tax_label'] ) ) {
			$sanitized['tax_label'] = __( 'Tax', 'wp-sell-services' );
		}
		$rate = $input['tax_rate'] ?? 0;
		if ( ! is_numeric( $rate ) || (float) $rate < 0 || (float) $rate > 100 ) {
			add_settings_error( 'wpss_tax', 'wpss_tax_rate_range', __( 'The tax rate must be a number from 0 to 100, so the previous rate was kept.', 'wp-sell-services' ) );
			$rate = $stored['tax_rate'] ?? 0;
		}
		$sanitized['tax_rate']     = max( 0.0, min( 100.0, (float) $rate ) );
		$sanitized['tax_included'] = ! empty( $input['tax_included'] );
		$sanitized['tax_tips']     = ! empty( $input['tax_tips'] );
		// Letters, digits and - _ / only, 0-12 long: it prints on every invoice and must stay readable.
		$prefix                      = array_key_exists( 'invoice_prefix', $input ) ? (string) preg_replace( '/[^A-Za-z0-9\-_\/]/', '', (string) $input['invoice_prefix'] ) : (string) ( $stored['invoice_prefix'] ?? 'INV-' );
		$sanitized['invoice_prefix'] = substr( $prefix, 0, 12 );

		// Not the Tax tab (a programmatic update_option, or WordPress's second pass when the option is
		// new): keep whether WPSS uses its own rates, its rules and the review note as given, else stored.
		if ( empty( $input['rules_posted'] ) ) {
			foreach ( array( 'own_rates', 'rules', 'rules_review' ) as $key ) {
				if ( array_key_exists( $key, $input ) ) {
					$sanitized[ $key ] = $input[ $key ];
				} elseif ( array_key_exists( $key, $stored ) ) {
					$sanitized[ $key ] = $stored[ $key ];
				}
			}

			return $sanitized;
		}

		// The Tax tab. Saving it is the owner's review, so the upgrade's note goes.
		$cleaned = self::sanitize_tax_rules( $input['rules'] ?? array() );
		if ( $cleaned['refused'] ) {
			add_settings_error(
				'wpss_tax',
				'wpss_tax_rules_refused',
				/* translators: %s: list of places, e.g. "Canada / Ontario, Germany (twice)" */
				sprintf( __( 'These rates were not saved: %s. Each needs a country from the list, a state code of 1 to 3 letters (or All), a rate from 0 to 100, and no second row for the same place.', 'wp-sell-services' ), implode( ', ', $cleaned['refused'] ) )
			);
		}
		$sanitized['rules'] = $cleaned['rules'];

		$was_own = wpss_tax_own_rates();
		$own     = array_key_exists( 'own_rates', $input ) ? ! empty( $input['own_rates'] ) : $was_own;
		$shared  = get_option( WPSS_SHARED_TAX_RULES_OPTION, null );

		if ( ! $own ) {
			// The site's shared rules are what this tab shows and edits; WPSS's own keep their values
			// for the day the owner switches "Use different rates" back on.
			$stored_posted = array();
			foreach ( array( 'enable_tax', 'tax_label', 'tax_rate', 'tax_included', 'rules' ) as $key ) {
				$posted = $sanitized[ $key ];
				unset( $sanitized[ $key ] );
				if ( array_key_exists( $key, $stored ) ) {
					$sanitized[ $key ] = $stored[ $key ];
				}
				$stored_posted[ $key ] = $posted;
			}
			// Switching the override off reads the shared rules as they are: the screen showed WPSS's
			// own, and writing those over the shared copy would change the other plugins' tax.
			if ( ! $was_own || ! is_array( $shared ) ) {
				$site             = wpss_shared_tax_rules_clean( is_array( $shared ) ? $shared : array() );
				$write            = wpss_tax_rules_from_option( $stored_posted );
				$write['version'] = $site['version'];
				update_option( WPSS_SHARED_TAX_RULES_OPTION, $write );
			}
		}
		$sanitized['own_rates'] = $own ? 1 : 0;

		if ( isset( $input['business'] ) && is_array( $input['business'] ) ) {
			// The logo is kept: this tab has no logo field.
			update_option( WPSS_SHARED_BUSINESS_OPTION, wpss_business_details_clean( $input['business'] + wpss_business_details() ) );
		}

		return $sanitized;
	}

	/**
	 * Clean the posted rates by country and state.
	 *
	 * The only writer of the rules: each row needs a country from the list and at least one tax with a
	 * rate from 0 to 100; the state is optional (the whole country) and, when given, the 1 to 3 character
	 * code checkout matches on (NY, ON, NSW), never a name. A second row for the same place is refused,
	 * so one address never has two rates. Blank rows are dropped quietly. Refused rows are named, never
	 * cut or saved half-right. Saved rows are sorted by country name, then state.
	 *
	 * @since 2.1.0
	 *
	 * @param mixed $raw Rows as posted and already unslashed by options.php: [ { country, state, label, components: [ { name, rate, compound } ] } ].
	 * @return array{rules: array<int, array{country:string, state:string, label:string, components:array<int, array{name:string, rate:float, compound:bool}>}>, refused: string[]}
	 */
	public static function sanitize_tax_rules( $raw ): array {
		$countries = wpss_get_countries();
		$rules     = array();
		$refused   = array();
		$seen      = array();

		foreach ( (array) $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$country    = strtoupper( sanitize_text_field( (string) ( $row['country'] ?? '' ) ) );
			$state      = strtoupper( trim( sanitize_text_field( (string) ( $row['state'] ?? '' ) ) ) );
			$components = array();
			$bad_part   = false;
			foreach ( (array) ( $row['components'] ?? array() ) as $part ) {
				if ( ! is_array( $part ) ) {
					continue;
				}
				$part_rate = trim( (string) ( $part['rate'] ?? '' ) );
				$part_name = sanitize_text_field( (string) ( $part['name'] ?? '' ) );
				if ( '' === $part_rate && '' === $part_name ) {
					continue;
				}
				if ( ! is_numeric( $part_rate ) || (float) $part_rate < 0 || (float) $part_rate > 100 ) {
					$bad_part = true;
					continue;
				}
				$components[] = array(
					'name'     => $part_name,
					'rate'     => round( (float) $part_rate, 4 ), // not-money: a rate.
					// The first tax is on the price; only a later one can be charged on top.
					'compound' => $components && ! empty( $part['compound'] ),
				);
			}
			if ( '' === $country && '' === $state && ! $components && ! $bad_part ) {
				continue;
			}

			$place = (string) ( $countries[ $country ] ?? ( '' !== $country ? $country : __( 'a row with no country', 'wp-sell-services' ) ) );
			$place = '' !== $state ? $place . ' / ' . $state : $place;
			if ( ! isset( $countries[ $country ] ) || $bad_part || ! $components || ( '' !== $state && 1 !== preg_match( '/^[A-Z0-9]{1,3}$/', $state ) ) ) {
				$refused[] = $place;
				continue;
			}
			if ( isset( $seen[ $country . '|' . $state ] ) ) {
				/* translators: %s: country / state, e.g. Canada / BC */
				$refused[] = sprintf( __( '%s (twice)', 'wp-sell-services' ), $place );
				continue;
			}
			$seen[ $country . '|' . $state ] = true;

			$label   = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			$rules[] = array(
				'country'    => $country,
				'state'      => $state,
				// One tax: the rule is named by it. Several: its own name (HST), else every tax's ("GST + PST").
				'label'      => wpss_tax_rule_label( $label, $components ),
				'components' => $components,
			);
		}

		usort(
			$rules,
			static fn( array $a, array $b ): int => array( remove_accents( (string) $countries[ $a['country'] ] ), $a['state'] ) <=> array( remove_accents( (string) $countries[ $b['country'] ] ), $b['state'] )
		);

		return array(
			'rules'   => $rules,
			'refused' => $refused,
		);
	}

	/**
	 * Sanitize vendor settings.
	 *
	 * @param array<string, mixed>|null $input Raw input (null when all checkboxes unchecked).
	 * @return array<string, mixed> Sanitized input.
	 */
	public function sanitize_vendor_settings( ?array $input ): array {
		$input     = $input ?? array();
		$sanitized = array();

		$sanitized['vendor_registration'] = sanitize_key( $input['vendor_registration'] ?? 'open' );
		if ( isset( $input['max_services_per_vendor'] ) && ( ! is_numeric( $input['max_services_per_vendor'] ) || (float) $input['max_services_per_vendor'] < 0 ) ) {
			add_settings_error( 'wpss_vendor', 'wpss_max_services_negative', __( 'Max services per vendor must be 0 or more, so the previous value was kept. Use 0 for no limit.', 'wp-sell-services' ) );
		}

		$sanitized['max_services_per_vendor'] = wpss_clamp_limit( $input['max_services_per_vendor'] ?? 20, 0, 100, (int) wpss_get_option( 'vendor', 'max_services_per_vendor', 20 ) );
		// Vendor verification is not yet implemented — setting removed to avoid confusion.
		$sanitized['require_service_moderation'] = ! empty( $input['require_service_moderation'] );
		$sanitized['moderate_reviews']           = ! empty( $input['moderate_reviews'] );
		$sanitized['re_review_live_edits']       = ! empty( $input['re_review_live_edits'] );
		$sanitized['suspended_money_access']     = ! empty( $input['suspended_money_access'] );
		$sanitized['application_fields']         = ! empty( $input['application_fields'] );
		$sanitized['verify_email_for_vendors']   = ! empty( $input['verify_email_for_vendors'] );
		$sanitized['signup_notify_admin']        = ! empty( $input['signup_notify_admin'] );

		return $sanitized;
	}

	/**
	 * Min and max of the number fields on the Orders, Payouts and Advanced screens.
	 *
	 * The field definitions and clamp_number() both read this table, so the limit
	 * a browser shows and the limit the server enforces cannot drift apart.
	 *
	 * @var array<string, array{0:int, 1:int}>
	 */
	private const NUMBER_LIMITS = array(
		'auto_complete_days'        => array( 0, 30 ),
		'dispute_window_days'       => array( 1, 90 ),
		'cancel_window_hours'       => array( 0, 720 ),
		'auto_dispute_late_days'    => array( 0, 30 ),
		'requirements_timeout_days' => array( 0, 30 ),
		'review_window_days'        => array( 0, 365 ),
		'min_withdrawal'            => array( 0, 1000 ),
		'auto_withdrawal_threshold' => array( 100, 10000 ),
		'max_file_size'             => array( 1, 100 ),
	);

	/**
	 * Clamp a posted number to its field's limits.
	 *
	 * The raw integer is clamped, never absint()'d first, so -4 stores the
	 * minimum and not 4. The HTML min and max attributes are a browser hint only.
	 *
	 * @param string $field Key in NUMBER_LIMITS.
	 * @param mixed  $value Posted value.
	 * @return int
	 */
	private function clamp_number( string $field, $value ): int {
		[ $min, $max ] = self::NUMBER_LIMITS[ $field ];

		return max( $min, min( $max, (int) $value ) );
	}

	/**
	 * Sanitize order settings.
	 *
	 * @param array<string, mixed>|null $input Raw input (null when all checkboxes unchecked).
	 * @return array<string, mixed> Sanitized input.
	 */
	public function sanitize_order_settings( ?array $input ): array {
		$input     = $input ?? array();
		$sanitized = array();

		$sanitized['auto_complete_days'] = $this->clamp_number( 'auto_complete_days', $input['auto_complete_days'] ?? 3 );
		// Revision limits are defined per-package in service packages, not as a global setting.
		$sanitized['cancel_window_hours']       = $this->clamp_number( 'cancel_window_hours', $input['cancel_window_hours'] ?? 24 );
		$sanitized['allow_disputes']            = ! empty( $input['allow_disputes'] );
		$sanitized['dispute_window_days']       = $this->clamp_number( 'dispute_window_days', $input['dispute_window_days'] ?? 14 );
		$sanitized['auto_dispute_late_days']    = $this->clamp_number( 'auto_dispute_late_days', $input['auto_dispute_late_days'] ?? 3 );
		$sanitized['allow_late_requirements']   = ! empty( $input['allow_late_requirements'] );
		$sanitized['requirements_timeout_days'] = $this->clamp_number( 'requirements_timeout_days', $input['requirements_timeout_days'] ?? 0 );
		$sanitized['auto_start_on_timeout']     = ! empty( $input['auto_start_on_timeout'] );
		$sanitized['review_window_days']        = $this->clamp_number( 'review_window_days', $input['review_window_days'] ?? 30 );

		return $sanitized;
	}

	/**
	 * Sanitize notification settings.
	 *
	 * @param array<string, mixed>|null $input Raw input (null when all checkboxes unchecked).
	 * @return array<string, mixed> Sanitized input.
	 */
	/**
	 * Sanitize message-email delivery settings.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed>|null $input Raw input.
	 * @return array<string, mixed>
	 */
	public function sanitize_notification_delivery_settings( ?array $input ): array {
		$input = $input ?? array();

		return array(
			// Checkbox: absent means unticked, so an explicit false is stored
			// rather than the key going missing - the reader treats a missing
			// key as "on", which is how this defaulted unreachable before.
			'skip_message_email_when_online' => ! empty( $input['skip_message_email_when_online'] ),
			'message_email_delay_minutes'    => min( 120, max( 0, (int) ( $input['message_email_delay_minutes'] ?? 0 ) ) ),
		);
	}

	/**
	 * Sanitize the notification settings group.
	 *
	 * The keys are built from get_notification_types(), the same registry the
	 * checkboxes render from, so a type added there is saved without a second
	 * edit here - which is how notify_moderation ended up gated on by
	 * EmailService and written by nothing.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed>|null $input Raw submitted values.
	 * @return array<string, bool> Sanitized values.
	 */
	public function sanitize_notification_settings( ?array $input ): array {
		$input     = $input ?? array();
		$sanitized = array();

		// Build keys dynamically from the same filter used to render the UI.
		$notification_types = $this->get_notification_types();

		foreach ( array_keys( $notification_types ) as $type_key ) {
			$key               = 'notify_' . $type_key;
			$sanitized[ $key ] = ! empty( $input[ $key ] );
		}

		return $sanitized;
	}

	/**
	 * Sanitize pages settings.
	 *
	 * @param array<string, mixed>|null $input Raw input (null when all checkboxes unchecked).
	 * @return array<string, mixed> Sanitized input.
	 */
	public function sanitize_pages_settings( ?array $input ): array {
		$input = $input ?? array();

		// Derived from the page registry, not listed again here. This list
		// having to be kept in step by hand is what dropped `cart` (seeded by
		// the installer, absent from the whitelist) on the first save of this
		// panel; a registry key can no longer go missing from it.
		$page_keys = array_keys( wpss_get_page_definitions() );

		// Preserve the stored value for any key the submitted form did not
		// contain, instead of zeroing it.
		//
		// `become_vendor` is only REGISTERED as a field while vendor
		// registration is open (see the field loop), so with registration
		// closed the Pages panel posts no `become_vendor` at all — and the old
		// unconditional `absint( $input[$key] ?? 0 )` wrote 0 over a perfectly
		// good page ID. One save of an unrelated panel silently destroyed the
		// mapping, and reopening registration then pointed at nothing. Absent
		// key now means "unchanged", not "clear it".
		$existing = get_option( 'wpss_pages', array() );
		$existing = is_array( $existing ) ? $existing : array();

		// Start from what is already stored rather than from an empty array.
		// The old code returned ONLY the whitelisted keys, so any key the
		// Pages panel does not enumerate was destroyed on every save — `cart`
		// is seeded by the installer and was missing from the whitelist, so
		// saving this tab once silently deleted `wpss_pages['cart']` and left
		// no field able to restore it. Keys this panel does not own now
		// survive it.
		$sanitized = array_map( 'absint', $existing );

		foreach ( $page_keys as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$sanitized[ $key ] = absint( $input[ $key ] );
				continue;
			}

			$sanitized[ $key ] = absint( $existing[ $key ] ?? 0 );
		}

		// A re-mapped (or cleared) vendors page invalidates the discovery
		// cache behind wpss_get_vendors_page_id().
		delete_transient( 'wpss_vendors_page_lookup' );

		return $sanitized;
	}

	/**
	 * Sanitize advanced settings.
	 *
	 * @param array<string, mixed>|null $input Raw input (null when all checkboxes unchecked).
	 * @return array<string, mixed> Sanitized input.
	 */
	public function sanitize_advanced_settings( ?array $input ): array {
		$input     = $input ?? array();
		$sanitized = array();

		$sanitized['delete_data_on_uninstall'] = ! empty( $input['delete_data_on_uninstall'] );
		$sanitized['enable_debug_mode']        = ! empty( $input['enable_debug_mode'] );

		$sanitized['max_file_size']      = $this->clamp_number( 'max_file_size', $input['max_file_size'] ?? 10 );
		$sanitized['allowed_file_types'] = sanitize_text_field( $input['allowed_file_types'] ?? 'jpg,jpeg,png,gif,pdf,doc,docx' );

		// Keep stored keys this form does not own. currency_position moved to
		// General in 1.8.0 but is still read from here until General is saved;
		// rebuilding the option dropped it, so "20.00$" became "$20.00" on the
		// next System save (Basecamp 10337154229).
		$stored = get_option( 'wpss_advanced', array() );

		return $sanitized + ( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Sanitize realtime (WebSocket) settings.
	 *
	 * The secret follows the masked-field contract ({@see sanitize_secret()}):
	 * an empty submission keeps the stored secret, so admins never re-type it
	 * to save other fields and the secret never travels back to the browser.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string, mixed>|null $input Raw input (null when all checkboxes unchecked).
	 * @return array<string, mixed> Sanitized input.
	 */
	public function sanitize_realtime_settings( ?array $input ): array {
		$input     = $input ?? array();
		$sanitized = array();

		$sanitized['enabled'] = ! empty( $input['enabled'] );
		$sanitized['app_id']  = sanitize_text_field( $input['app_id'] ?? '' );
		$sanitized['key']     = sanitize_text_field( $input['key'] ?? '' );
		$sanitized['secret']  = $this->sanitize_secret( (string) ( $input['secret'] ?? '' ), 'wpss_realtime_settings', 'secret' );

		// Host: bare hostname only — strip scheme and trailing slash so both
		// "soketi.example.com" and "https://soketi.example.com/" work.
		$host              = sanitize_text_field( $input['host'] ?? '' );
		$sanitized['host'] = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', untrailingslashit( $host ) );

		$cluster              = sanitize_text_field( $input['cluster'] ?? 'mt1' );
		$sanitized['cluster'] = '' !== $cluster ? $cluster : 'mt1';

		$port              = (int) ( $input['port'] ?? 443 ); // A negative falls back to 443, never flips to its positive twin.
		$sanitized['port'] = ( $port >= 1 && $port <= 65535 ) ? $port : 443;

		$sanitized['use_tls'] = ! empty( $input['use_tls'] );

		return $sanitized;
	}

	/**
	 * Get available currencies.
	 *
	 * @return array<string, string> Currency codes and labels.
	 */
	private function get_currencies(): array {
		// Derive from the single canonical currency list so the Settings
		// dropdown offers every supported currency (with its symbol) out of
		// the box - a site owner never needs a code snippet to make a
		// currency selectable.
		$currencies = array();
		foreach ( wpss_get_currencies() as $code => $name ) {
			$currencies[ $code ] = sprintf( '%1$s (%2$s)', $name, wpss_get_currency_symbol( $code ) );
		}

		/**
		 * Filter the currencies available in the Settings currency dropdown.
		 *
		 * The default list already covers every supported currency; this is
		 * an optional developer extension point, not a requirement for a
		 * currency to appear.
		 *
		 * @since 1.2.1
		 *
		 * @param array<string, string> $currencies Currency code => label map.
		 */
		return apply_filters( 'wpss_settings_currencies', $currencies );
	}

	/**
	 * Get a setting value.
	 *
	 * @param string $group Setting group.
	 * @param string $key Setting key.
	 * @param mixed  $default Default value.
	 * @return mixed Setting value.
	 */
	public static function get( string $group, string $key, mixed $default = null ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Public API; renaming is a named-argument BC break.
		$options = get_option( 'wpss_' . $group, array() );
		return $options[ $key ] ?? $default;
	}

	/**
	 * Who each email goes to, and when (Basecamp 10337154229).
	 *
	 * @since 1.8.0
	 *
	 * @return array<string, array{0: string, 1: string}> Type => [group, "sent when"].
	 */
	private function get_notification_recipients(): array {
		return array(
			'delivery_submitted'     => array( 'buyer', __( 'When the vendor delivers work to review.', 'wp-sell-services' ) ),
			'proposal_submitted'     => array( 'buyer', __( 'When a vendor sends a proposal for the buyer\'s request.', 'wp-sell-services' ) ),
			'milestone_proposed'     => array( 'buyer', __( 'When the vendor proposes a milestone to pay for.', 'wp-sell-services' ) ),
			'milestone_submitted'    => array( 'buyer', __( 'When the vendor delivers a milestone for approval.', 'wp-sell-services' ) ),
			'extension_proposed'     => array( 'buyer', __( 'When the vendor asks for more time or money.', 'wp-sell-services' ) ),
			'tip_receipt'            => array( 'buyer', __( 'A receipt to the buyer for a tip they paid.', 'wp-sell-services' ) ),
			'request_expired'        => array( 'buyer', __( 'When the buyer\'s request closes without a hire.', 'wp-sell-services' ) ),
			'review_reply'           => array( 'buyer', __( 'When the vendor replies to the buyer\'s review.', 'wp-sell-services' ) ),
			'revision_requested'     => array( 'vendor', __( 'When the buyer asks for changes to a delivery.', 'wp-sell-services' ) ),
			'new_review'             => array( 'vendor', __( 'When a buyer reviews the vendor.', 'wp-sell-services' ) ),
			'vendor_contact'         => array( 'vendor', __( 'When someone messages the vendor from their profile.', 'wp-sell-services' ) ),
			'withdrawal_approved'    => array( 'vendor', __( 'When you approve the vendor\'s withdrawal.', 'wp-sell-services' ) ),
			'withdrawal_completed'   => array( 'vendor', __( 'When you mark the vendor\'s withdrawal as paid.', 'wp-sell-services' ) ),
			'withdrawal_rejected'    => array( 'vendor', __( 'When you reject the vendor\'s withdrawal.', 'wp-sell-services' ) ),
			'proposal_accepted'      => array( 'vendor', __( 'When the buyer hires the vendor from a proposal.', 'wp-sell-services' ) ),
			'tip_received'           => array( 'vendor', __( 'To the vendor, when a buyer tips them.', 'wp-sell-services' ) ),
			'milestone_paid'         => array( 'vendor', __( 'When the buyer pays for a milestone.', 'wp-sell-services' ) ),
			'milestone_approved'     => array( 'vendor', __( 'When the buyer approves a milestone.', 'wp-sell-services' ) ),
			'extension_approved'     => array( 'vendor', __( 'When the buyer accepts an extension.', 'wp-sell-services' ) ),
			'extension_declined'     => array( 'vendor', __( 'When the buyer declines an extension.', 'wp-sell-services' ) ),
			'moderation'             => array( 'vendor', __( 'When you approve or reject the vendor\'s service.', 'wp-sell-services' ) ),
			'new_order'              => array( 'both', __( 'A confirmation to the buyer and a new-order alert to the vendor.', 'wp-sell-services' ) ),
			'order_completed'        => array( 'both', __( 'When an order is completed.', 'wp-sell-services' ) ),
			'order_cancelled'        => array( 'both', __( 'When an order is cancelled.', 'wp-sell-services' ) ),
			'cancellation_requested' => array( 'both', __( 'To the other party, when one side asks to cancel.', 'wp-sell-services' ) ),
			'new_message'            => array( 'both', __( 'To the other party, when a message arrives on an order.', 'wp-sell-services' ) ),
			'dispute_opened'         => array( 'both', __( 'When a dispute is opened on an order (you are told too).', 'wp-sell-services' ) ),
			'dispute_cancelled'      => array( 'both', __( 'When a dispute is withdrawn or closed.', 'wp-sell-services' ) ),
			'withdrawal_requested'   => array( 'admin', __( 'When a vendor asks to withdraw.', 'wp-sell-services' ) ),
			'dispute_escalated'      => array( 'admin', __( 'When a dispute is escalated for your decision.', 'wp-sell-services' ) ),
		);
	}

	/**
	 * The switchable notification types.
	 *
	 * One list. This literal was written twice - once to render the checkboxes,
	 * once to sanitize them - and the copies were free to drift. EmailService
	 * gates three moderation emails on `notify_moderation`, a key neither copy
	 * carried, so no control could ever write it and those emails could not be
	 * turned off. A key the sanitizer will not persist is a key that can be
	 * read forever without existing.
	 *
	 * @since 1.7.0
	 *
	 * @return array<string, string> notification_key => label.
	 */
	public function get_notification_types(): array {
		/**
		 * Filter the switchable notification types.
		 *
		 * @since 1.1.0
		 *
		 * @param array $types Associative array of notification_key => label.
		 */
		return apply_filters(
			'wpss_notification_types',
			array(
				'new_order'              => __( 'New order', 'wp-sell-services' ),
				'order_completed'        => __( 'Order completed', 'wp-sell-services' ),
				'order_cancelled'        => __( 'Order cancelled', 'wp-sell-services' ),
				'cancellation_requested' => __( 'Cancellation requested', 'wp-sell-services' ),
				'delivery_submitted'     => __( 'Delivery submitted', 'wp-sell-services' ),
				'revision_requested'     => __( 'Revision requested', 'wp-sell-services' ),
				'new_message'            => __( 'New message', 'wp-sell-services' ),
				'vendor_contact'         => __( 'Vendor direct message', 'wp-sell-services' ),
				'new_review'             => __( 'New review', 'wp-sell-services' ),
				'dispute_opened'         => __( 'Dispute opened', 'wp-sell-services' ),
				'withdrawal_requested'   => __( 'Withdrawal requested', 'wp-sell-services' ),
				'withdrawal_approved'    => __( 'Withdrawal approved', 'wp-sell-services' ),
				'withdrawal_completed'   => __( 'Withdrawal paid', 'wp-sell-services' ),
				'withdrawal_rejected'    => __( 'Withdrawal rejected', 'wp-sell-services' ),
				'proposal_submitted'     => __( 'Proposal submitted', 'wp-sell-services' ),
				'proposal_accepted'      => __( 'Proposal accepted', 'wp-sell-services' ),
				'tip_received'           => __( 'Tip received', 'wp-sell-services' ),
				'milestone_proposed'     => __( 'Milestone proposed', 'wp-sell-services' ),
				'milestone_paid'         => __( 'Milestone paid', 'wp-sell-services' ),
				'milestone_submitted'    => __( 'Milestone delivered', 'wp-sell-services' ),
				'milestone_approved'     => __( 'Milestone approved', 'wp-sell-services' ),
				'extension_proposed'     => __( 'Extension proposed', 'wp-sell-services' ),
				'extension_approved'     => __( 'Extension approved', 'wp-sell-services' ),
				'extension_declined'     => __( 'Extension declined', 'wp-sell-services' ),
				'moderation'             => __( 'Service moderation', 'wp-sell-services' ),
				'review_reply'           => __( 'Review reply', 'wp-sell-services' ),
				'request_expired'        => __( 'Request expired', 'wp-sell-services' ),
				'dispute_escalated'      => __( 'Dispute escalated', 'wp-sell-services' ),
				'dispute_cancelled'      => __( 'Dispute cancelled', 'wp-sell-services' ),
				'tip_receipt'            => __( 'Tip receipt', 'wp-sell-services' ),
			)
		);
	}
}
