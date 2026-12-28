<?php
/**
 * Service Moderation Page
 *
 * Admin page for reviewing and approving vendor services.
 *
 * @package WPSellServices\Admin\Pages
 * @since   1.0.0
 */

declare(strict_types=1);

namespace WPSellServices\Admin\Pages;

use WPSellServices\Services\ModerationService;

defined( 'ABSPATH' ) || exit;

/**
 * Service Moderation Page Class.
 *
 * @since 1.0.0
 */
class ServiceModerationPage {

	/**
	 * Admin page hook suffix returned by add_submenu_page().
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Meta key for moderation status.
	 */
	public const META_KEY = '_wpss_moderation_status';

	/**
	 * Meta key for rejection reason.
	 */
	public const REJECTION_REASON_KEY = '_wpss_rejection_reason';

	/**
	 * Screen option for items per page.
	 *
	 * @var string
	 */
	public const SCREEN_OPTION = 'wpss_moderation_per_page';

	/**
	 * Initialize the page.
	 *
	 * @return void
	 */
	public function init(): void {
		// Always register admin menu - shows enabled/disabled state.
		add_action( 'admin_menu', array( $this, 'add_menu_page' ), 15 );
		// Priority 20 ensures this runs after Admin::enqueue_scripts registers wpss-admin.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ), 20 );

		// Screen options.
		add_filter( 'set-screen-option', array( $this, 'set_screen_option' ), 10, 3 );

		// AJAX handlers - always registered for admin use.
		add_action( 'wp_ajax_wpss_approve_service', array( $this, 'ajax_approve_service' ) );
		add_action( 'wp_ajax_wpss_reject_service', array( $this, 'ajax_reject_service' ) );
		add_action( 'wp_ajax_wpss_bulk_moderate_services', array( $this, 'ajax_bulk_moderate' ) );

		// Add moderation column to services list.
		add_filter( 'manage_wpss_service_posts_columns', array( $this, 'add_moderation_column' ) );
		add_action( 'manage_wpss_service_posts_custom_column', array( $this, 'render_moderation_column' ), 10, 2 );
		add_filter( 'manage_edit-wpss_service_sortable_columns', array( $this, 'sortable_columns' ) );

		// Save the editor's moderation decision. Quick Edit keeps core's Status
		// dropdown and carries no moderation field of its own: a shared select
		// has no per-row value, so a title edit used to unpublish a live service.
		add_action( 'save_post_wpss_service', array( $this, 'save_moderation_status' ), 10, 2 );

		// Add metabox to service edit screen.
		add_action( 'add_meta_boxes', array( $this, 'add_moderation_metabox' ) );

		// The moderation guards themselves are registered by
		// register_guards(), which the plugin calls on every request. They used
		// to live here, but this method only ever runs inside wp-admin, so a
		// vendor publishing over REST - which is what the dashboard's Publish
		// button does - was never intercepted at all.
	}

	/**
	 * Register the moderation guards.
	 *
	 * Deliberately separate from init(): these three must run on EVERY request,
	 * not just in wp-admin. The dashboard Publish button issues
	 * PUT /wpss/v1/services/{id}, where is_admin() is false, so when these were
	 * registered from the admin-only bootstrap a vendor could publish an
	 * unapproved service and it went live on the single service page and in the
	 * public REST list while the admin queue still reported it as Pending.
	 *
	 * @since 1.7.2
	 *
	 * @return void
	 */
	public function register_guards(): void {
		if ( ! ModerationService::is_enabled() ) {
			return;
		}

		// Set default moderation status on new service.
		add_action( 'save_post_wpss_service', array( $this, 'set_default_moderation_status' ), 10, 3 );

		// Hide non-approved services from public queries.
		add_action( 'pre_get_posts', array( $this, 'filter_frontend_queries' ) );

		// An administrator publishing from any admin door (editor, Quick Edit,
		// bulk edit, REST) is the approval. Runs after save_moderation_status().
		add_action( 'save_post_wpss_service', array( $this, 'approve_admin_publish' ), 20, 2 );

		// Hold a vendor's publish at pending until it is approved.
		add_filter( 'wp_insert_post_data', array( $this, 'intercept_publish' ), 10, 2 );

		// Core /wp/v2 also writes categories, tags and the featured image after the post save, out of that filter's sight.
		add_action( 'rest_after_insert_wpss_service', array( $this, 'requeue_core_rest_edit' ), 10, 3 );
	}

	/**
	 * Add submenu page.
	 *
	 * @return void
	 */
	public function add_menu_page(): void {
		$pending_count = $this->get_pending_count();
		$menu_title    = __( 'Moderation', 'wp-sell-services' );

		$menu_title = wpss_admin_menu_title( $menu_title, (int) $pending_count );

		$hook = add_submenu_page(
			'wp-sell-services',
			__( 'Service moderation', 'wp-sell-services' ),
			$menu_title,
			'manage_options',
			'wpss-moderation',
			array( $this, 'render_page' )
		);

		$this->hook_suffix = (string) $hook;

		// Add screen options.
		add_action( "load-{$hook}", array( $this, 'add_screen_options' ) );

		// Register contextual help tabs.
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'add_help_tabs' ) );
		}
	}

	/**
	 * Register screen help tabs.
	 *
	 * @return void
	 */
	public function add_help_tabs(): void {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$screen->add_help_tab(
			array(
				'id'      => 'wpss-overview',
				'title'   => __( 'Overview', 'wp-sell-services' ),
				'content' => '<p>' . esc_html__( 'Service moderation gives you a final review step before vendor-submitted services go live. When moderation is enabled, new services from vendors land in the pending queue and stay hidden from the marketplace until an admin approves them. Switch the status tabs to browse pending, approved, and rejected submissions.', 'wp-sell-services' ) . '</p>',
			)
		);

		$screen->add_help_tab(
			array(
				'id'      => 'wpss-actions',
				'title'   => __( 'Available actions', 'wp-sell-services' ),
				'content' => '<p>' . esc_html__( 'Approve a service to publish it immediately, or reject it with an optional reason emailed to the vendor. Bulk actions let you approve or reject multiple queue entries at once. Moderation is toggled from Sell Services > Settings > Vendor — turn it off if you trust vendor submissions to auto-publish.', 'wp-sell-services' ) . '</p>',
			)
		);

		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'For more information:', 'wp-sell-services' ) . '</strong></p>' .
			'<p><a href="https://wbcomdesigns.com/docs/wp-sell-services/" target="_blank" rel="noopener">' . esc_html__( 'Plugin docs', 'wp-sell-services' ) . '</a></p>' .
			'<p><a href="https://wbcomdesigns.com/docs/wp-sell-services/moderation-wpss" target="_blank" rel="noopener">' . esc_html__( 'Moderation guide', 'wp-sell-services' ) . '</a></p>'
		);
	}

	/**
	 * Add screen options for items per page.
	 *
	 * @return void
	 */
	public function add_screen_options(): void {
		$option = 'per_page';
		$args   = array(
			'label'   => __( 'Services per page', 'wp-sell-services' ),
			'default' => 20,
			'option'  => self::SCREEN_OPTION,
		);

		add_screen_option( $option, $args );
	}

	/**
	 * Save screen option value.
	 *
	 * @param mixed  $status Screen option value. Default false to skip.
	 * @param string $option The option name.
	 * @param int    $value  The number of items per page.
	 * @return mixed
	 */
	public function set_screen_option( $status, string $option, int $value ) {
		if ( self::SCREEN_OPTION === $option ) {
			return $value;
		}

		return $status;
	}

	/**
	 * Enqueue page scripts.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_scripts( string $hook ): void {
		// Match the STORED hook suffix. The old check compared against
		// 'wp-sell-services_page_wpss-moderation', which the real suffix
		// ('sell-services_page_…', derived from the parent MENU TITLE) never
		// equals — so this entire method was dead code. That is precisely why
		// the page ended up printing its config and 120 lines of JS inline: the
		// enqueue it was meant to rely on never fired.
		if ( '' === $this->hook_suffix || $this->hook_suffix !== $hook ) {
			return;
		}

		wp_enqueue_style( 'wpss-admin' );
		wp_enqueue_script( 'wpss-admin' );

		// wpss-ui supplies window.wpssConfirm, which this screen's approve and
		// reject actions go through instead of the browser's own dialogs.
		\WPSellServices\Assets\ScriptRegistry::enqueue_ui();

		wp_enqueue_script(
			'wpss-admin-moderation',
			\WPSS_PLUGIN_URL . 'assets/js/admin-moderation.js',
			array( 'jquery', 'wpss-admin', \WPSellServices\Assets\ScriptRegistry::HANDLE_UI ),
			\WPSS_VERSION,
			true
		);
		wp_set_script_translations( 'wpss-admin-moderation', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

		// localize, NOT add_inline_script: this prints before the handle it is
		// attached to, so the config exists by the time the file runs.
		wp_localize_script(
			'wpss-admin-moderation',
			'wpssModeration',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wpss_moderation' ),
				'i18n'    => array(
					'approve'           => __( 'Approve', 'wp-sell-services' ),
					'confirmApprove'    => __( 'Approve this service?', 'wp-sell-services' ),
					'editService'       => __( 'Edit service', 'wp-sell-services' ),
					'confirmReject'     => __( 'Reject this service?', 'wp-sell-services' ),
					'rejectTitle'       => __( 'Reject service', 'wp-sell-services' ),
					'rejectConfirm'     => __( 'Reject', 'wp-sell-services' ),
					'rejectReason'      => __( 'Reason for rejection (optional)', 'wp-sell-services' ),
					'rejectPlaceholder' => __( 'The vendor sees this. Say what needs to change.', 'wp-sell-services' ),
					'loading'           => __( 'Processing...', 'wp-sell-services' ),
					'approved'          => __( 'Service approved!', 'wp-sell-services' ),
					'rejected'          => __( 'Service rejected', 'wp-sell-services' ),
					'error'             => __( 'An error occurred. Please try again.', 'wp-sell-services' ),
					'selectServices'    => __( 'Please select at least one service.', 'wp-sell-services' ),
					'confirmBulk'       => __( 'Apply this action to selected services?', 'wp-sell-services' ),
				),
			)
		);
	}

	/**
	 * Get count of pending services.
	 *
	 * @return int
	 */
	public function get_pending_count(): int {
		return ModerationService::is_enabled() ? wpss_count_pending_services() : 0; // Moderation off: no queue, so no badge.
	}

	/**
	 * Render the moderation page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		// Moderation off still lists the services, as Review moderation does; there is no queue, so All opens first.
		$is_enabled = ModerationService::is_enabled();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status_filter = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : ( $is_enabled ? ModerationService::STATUS_PENDING : 'all' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;

		// Get items per page from screen option.
		$user_id  = get_current_user_id();
		$per_page = get_user_meta( $user_id, self::SCREEN_OPTION, true );
		if ( empty( $per_page ) || $per_page < 1 ) {
			$per_page = 20;
		}

		// Rejecting a service flips it to draft (ajax_reject_service) so it leaves
		// the marketplace and the vendor dashboard can show the Resubmit CTA. The
		// moderation queries must therefore include drafts, or the service the
		// admin just rejected disappears from every tab and drops out of Total
		// Services. See Basecamp 10295239620.
		$args = array(
			'post_type'      => 'wpss_service',
			'post_status'    => array( 'pending', 'publish', 'draft' ),
			'posts_per_page' => absint( $per_page ),
			'paged'          => $paged,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);

		// Effective state, so a service with no moderation meta is read by its
		// post status (see wpss_get_service_moderation_state()). The All tab
		// lists every service that entered moderation, and a vendor's
		// unsubmitted draft never did.
		$args['wpss_moderation_state'] = 'all' === $status_filter
			? array( ModerationService::STATUS_PENDING, ModerationService::STATUS_APPROVED, ModerationService::STATUS_REJECTED )
			: $status_filter;

		$query    = new \WP_Query( $args );
		$services = $query->posts;

		// Get counts for tabs.
		$counts = $this->get_status_counts();
		?>
		<div class="wrap wpss-listing-page wpss-moderation-page">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Service moderation', 'wp-sell-services' ); ?></h1>
			<hr class="wp-header-end">

			<?php if ( ! $is_enabled ) : ?>
				<div class="notice notice-info inline">
					<p>
						<?php
						printf(
							/* translators: %s: settings page URL. */
							wp_kses_post( __( 'Service moderation is currently <strong>disabled</strong>, so new services go live without approval. You can still review existing services below, or <a href="%s">enable moderation in Settings</a>.', 'wp-sell-services' ) ),
							esc_url( wpss_get_settings_url( 'vendor' ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<!-- Stats Cards -->
			<?php
			$moderation_total    = array_sum( $counts );
			$moderation_pending  = $counts[ ModerationService::STATUS_PENDING ] ?? 0;
			$moderation_approved = $counts[ ModerationService::STATUS_APPROVED ] ?? 0;
			$moderation_rejected = $counts[ ModerationService::STATUS_REJECTED ] ?? 0;
			?>
			<div class="wpss-stats-grid wpss-moderation-stats">
				<div class="wpss-stat-card">
					<span class="wpss-stat-card__value"><?php echo esc_html( number_format_i18n( $moderation_total ) ); ?></span>
					<span class="wpss-stat-card__label"><?php esc_html_e( 'Total services', 'wp-sell-services' ); ?></span>
				</div>
				<div class="wpss-stat-card">
					<span class="wpss-stat-card__value"><?php echo esc_html( number_format_i18n( $moderation_pending ) ); ?></span>
					<span class="wpss-stat-card__label"><?php esc_html_e( 'Pending', 'wp-sell-services' ); ?></span>
				</div>
				<div class="wpss-stat-card">
					<span class="wpss-stat-card__value"><?php echo esc_html( number_format_i18n( $moderation_approved ) ); ?></span>
					<span class="wpss-stat-card__label"><?php esc_html_e( 'Approved', 'wp-sell-services' ); ?></span>
				</div>
				<div class="wpss-stat-card">
					<span class="wpss-stat-card__value"><?php echo esc_html( number_format_i18n( $moderation_rejected ) ); ?></span>
					<span class="wpss-stat-card__label"><?php esc_html_e( 'Rejected', 'wp-sell-services' ); ?></span>
				</div>
			</div>

			<!-- Filter + content unified card -->
			<form method="post" id="wpss-moderation-form">
				<?php wp_nonce_field( 'wpss_moderation_bulk', 'wpss_moderation_nonce' ); ?>

				<div class="wpss-list-card">
					<div class="wpss-list-card__filters">
						<ul class="subsubsub">
							<li>
								<a href="<?php echo esc_url( add_query_arg( 'status', 'all' ) ); ?>"
									class="<?php echo 'all' === $status_filter ? 'current' : ''; ?>">
									<?php esc_html_e( 'All', 'wp-sell-services' ); ?>
									<span class="count">(<?php echo esc_html( array_sum( $counts ) ); ?>)</span>
								</a> |
							</li>
							<li>
								<a href="<?php echo esc_url( add_query_arg( 'status', ModerationService::STATUS_PENDING ) ); ?>"
									class="<?php echo ModerationService::STATUS_PENDING === $status_filter ? 'current' : ''; ?>">
									<?php esc_html_e( 'Pending', 'wp-sell-services' ); ?>
									<span class="count">(<?php echo esc_html( $counts[ ModerationService::STATUS_PENDING ] ?? 0 ); ?>)</span>
								</a> |
							</li>
							<li>
								<a href="<?php echo esc_url( add_query_arg( 'status', ModerationService::STATUS_APPROVED ) ); ?>"
									class="<?php echo ModerationService::STATUS_APPROVED === $status_filter ? 'current' : ''; ?>">
									<?php esc_html_e( 'Approved', 'wp-sell-services' ); ?>
									<span class="count">(<?php echo esc_html( $counts[ ModerationService::STATUS_APPROVED ] ?? 0 ); ?>)</span>
								</a> |
							</li>
							<li>
								<a href="<?php echo esc_url( add_query_arg( 'status', ModerationService::STATUS_REJECTED ) ); ?>"
									class="<?php echo ModerationService::STATUS_REJECTED === $status_filter ? 'current' : ''; ?>">
									<?php esc_html_e( 'Rejected', 'wp-sell-services' ); ?>
									<span class="count">(<?php echo esc_html( $counts[ ModerationService::STATUS_REJECTED ] ?? 0 ); ?>)</span>
								</a>
							</li>
						</ul>

						<!-- Bulk actions sit alongside filter tabs in the filter row -->
						<div class="alignleft actions bulkactions">
							<label class="screen-reader-text" for="bulk-action-selector"><?php esc_html_e( 'Select bulk action', 'wp-sell-services' ); ?></label>
							<select name="bulk_action" id="bulk-action-selector">
								<option value=""><?php esc_html_e( 'Bulk actions', 'wp-sell-services' ); ?></option>
								<option value="approve"><?php esc_html_e( 'Approve', 'wp-sell-services' ); ?></option>
								<option value="reject"><?php esc_html_e( 'Reject', 'wp-sell-services' ); ?></option>
							</select>
							<button type="button" class="button wpss-bulk-action-btn" id="doaction">
								<?php esc_html_e( 'Apply', 'wp-sell-services' ); ?>
							</button>
						</div>
					</div>

					<div class="wpss-list-card__body">
				<?php if ( empty( $services ) ) : ?>
					<div class="wpss-empty-state">
						<div class="wpss-empty-state__icon">
							<?php echo \WPSellServices\Services\Icon::render( 'check-circle' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</div>
						<?php // Only reached with moderation on: when it is off, the page shows the "Enable in Settings" notice instead of the list. ?>
						<h2 class="wpss-empty-state__title"><?php esc_html_e( 'No services awaiting moderation', 'wp-sell-services' ); ?></h2>
						<p class="wpss-empty-state__body"><?php esc_html_e( 'Services vendors submit wait here for your review before they go live.', 'wp-sell-services' ); ?></p>
						<p class="wpss-empty-state__actions">
							<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=wpss_service' ) ); ?>" class="wpss-btn wpss-btn--primary"><?php esc_html_e( 'View all services', 'wp-sell-services' ); ?></a>
							<a href="https://wbcomdesigns.com/docs/wp-sell-services/moderation-wpss" class="wpss-empty-state__learn" target="_blank" rel="noopener"><?php esc_html_e( 'Learn more', 'wp-sell-services' ); ?></a>
						</p>
					</div>
				<?php else : ?>
				<table class="wp-list-table widefat fixed striped wpss-moderation-table wpss-stacked-table">
					<thead>
						<tr>
							<td class="manage-column column-cb check-column">
								<label class="screen-reader-text" for="cb-select-all-1"><?php esc_html_e( 'Select all', 'wp-sell-services' ); ?></label>
								<input type="checkbox" id="cb-select-all-1">
							</td>
							<th scope="col" class="manage-column column-thumbnail"><?php esc_html_e( 'Image', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-title"><?php esc_html_e( 'Service', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-vendor"><?php esc_html_e( 'Vendor', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-category"><?php esc_html_e( 'Category', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-price"><?php esc_html_e( 'Price', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-date"><?php esc_html_e( 'Submitted', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-status"><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-actions"><?php esc_html_e( 'Actions', 'wp-sell-services' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $services as $service ) : ?>
							<?php $this->render_service_row( $service ); ?>
						<?php endforeach; ?>
					</tbody>
					<tfoot>
						<tr>
							<td class="manage-column column-cb check-column">
								<label class="screen-reader-text" for="cb-select-all-2"><?php esc_html_e( 'Select all', 'wp-sell-services' ); ?></label>
								<input type="checkbox" id="cb-select-all-2">
							</td>
							<th scope="col" class="manage-column column-thumbnail"><?php esc_html_e( 'Image', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-title"><?php esc_html_e( 'Service', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-vendor"><?php esc_html_e( 'Vendor', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-category"><?php esc_html_e( 'Category', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-price"><?php esc_html_e( 'Price', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-date"><?php esc_html_e( 'Submitted', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-status"><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></th>
							<th scope="col" class="manage-column column-actions"><?php esc_html_e( 'Actions', 'wp-sell-services' ); ?></th>
						</tr>
					</tfoot>
				</table>

				<!-- Pagination -->
					<?php if ( $query->max_num_pages > 1 ) : ?>
					<div class="tablenav bottom">
						<div class="tablenav-pages">
							<?php
							$page_links = paginate_links(
								array(
									'base'      => add_query_arg( 'paged', '%#%' ),
									'format'    => '',
									'prev_text' => '&laquo;',
									'next_text' => '&raquo;',
									'total'     => $query->max_num_pages,
									'current'   => $paged,
								)
							);
							echo wp_kses_post( $page_links );
							?>
						</div>
					</div>
				<?php endif; ?>
				<?php endif; // services empty check. ?>
					</div><!-- .wpss-list-card__body -->
				</div><!-- .wpss-list-card -->
			</form>
		</div>


		<?php
	}

	/**
	 * Render a single service row.
	 *
	 * @param \WP_Post $service The service post.
	 * @return void
	 */
	private function render_service_row( \WP_Post $service ): void {
		$status           = wpss_get_service_moderation_state( $service );
		$rejection_reason = get_post_meta( $service->ID, self::REJECTION_REASON_KEY, true );
		$vendor           = get_user_by( 'ID', $service->post_author );
		$categories       = get_the_terms( $service->ID, 'wpss_service_category' );
		$price            = get_post_meta( $service->ID, '_wpss_starting_price', true );
		$thumbnail        = get_the_post_thumbnail_url( $service->ID, 'thumbnail' );
		?>
		<tr>
			<th scope="row" class="check-column">
				<label class="screen-reader-text" for="cb-select-<?php echo esc_attr( (string) $service->ID ); ?>">
					<?php
					/* translators: %s: service title */
					echo esc_html( sprintf( __( 'Select %s', 'wp-sell-services' ), $service->post_title ) );
					?>
				</label>
				<input type="checkbox" id="cb-select-<?php echo esc_attr( (string) $service->ID ); ?>" name="service_ids[]" value="<?php echo esc_attr( $service->ID ); ?>">
			</th>
			<?php // An empty cell is marked so the phone layout can drop it (Basecamp 10337190248). ?>
			<td class="column-thumbnail<?php echo $thumbnail ? '' : ' column-thumbnail--empty'; ?>">
				<?php if ( $thumbnail ) : ?>
					<img src="<?php echo esc_url( $thumbnail ); ?>" alt="" class="service-thumb">
				<?php else : ?>
					<i data-lucide="image" class="wpss-icon wpss-moderation-thumb-placeholder" aria-hidden="true"></i>
				<?php endif; ?>
			</td>
			<td class="column-title">
				<strong>
					<a href="<?php echo esc_url( get_edit_post_link( $service->ID ) ); ?>">
						<?php echo esc_html( $service->post_title ); ?>
					</a>
				</strong>
				<div class="row-actions">
					<span class="edit">
						<a href="<?php echo esc_url( get_edit_post_link( $service->ID ) ); ?>">
							<?php esc_html_e( 'Edit', 'wp-sell-services' ); ?>
						</a>
					</span>
					|
					<span class="view">
						<a href="<?php echo esc_url( get_permalink( $service->ID ) ); ?>" target="_blank">
							<?php esc_html_e( 'View', 'wp-sell-services' ); ?>
						</a>
					</span>
				</div>
			</td>
			<td class="column-vendor">
				<?php if ( $vendor ) : ?>
					<a href="<?php echo esc_url( get_edit_user_link( $vendor->ID ) ); ?>">
						<?php echo esc_html( $vendor->display_name ); ?>
					</a>
				<?php else : ?>
					<em><?php esc_html_e( 'Unknown', 'wp-sell-services' ); ?></em>
				<?php endif; ?>
			</td>
			<td class="column-category" data-colname="<?php esc_attr_e( 'Category', 'wp-sell-services' ); ?>">
				<?php
				if ( $categories && ! is_wp_error( $categories ) ) {
					$cat_names = wp_list_pluck( $categories, 'name' );
					echo esc_html( implode( ', ', $cat_names ) );
				} else {
					echo '—';
				}
				?>
			</td>
			<td class="column-price" data-colname="<?php esc_attr_e( 'Price', 'wp-sell-services' ); ?>">
				<?php echo $price ? esc_html( wpss_format_price( (float) $price ) ) : '—'; ?>
			</td>
			<td class="column-date" data-colname="<?php esc_attr_e( 'Submitted', 'wp-sell-services' ); ?>">
				<span title="<?php echo esc_attr( get_the_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $service ) ); ?>"><?php echo esc_html( get_the_date( 'M j, Y', $service ) ); ?></span>
			</td>
			<td class="column-status" data-colname="<?php esc_attr_e( 'Status', 'wp-sell-services' ); ?>">
				<span class="<?php echo esc_attr( wpss_status_class( $status ) ); ?>">
					<?php echo esc_html( ucfirst( $status ) ); ?>
				</span>
				<?php if ( ModerationService::STATUS_REJECTED === $status && $rejection_reason ) : ?>
					<div class="wpss-rejection-reason">
						<?php echo esc_html( $rejection_reason ); ?>
					</div>
				<?php endif; ?>
			</td>
			<td class="column-actions">
				<?php if ( ModerationService::STATUS_APPROVED !== $status ) : ?>
					<a href="#" class="button button-small wpss-approve-service approve-action" data-service="<?php echo esc_attr( $service->ID ); ?>" data-edit="<?php echo esc_url( (string) get_edit_post_link( $service->ID, 'url' ) ); ?>">
						<?php esc_html_e( 'Approve', 'wp-sell-services' ); ?>
					</a>
				<?php endif; ?>
				<?php if ( ModerationService::STATUS_REJECTED !== $status ) : ?>
					<a href="#" class="button button-small wpss-reject-service reject-action" data-service="<?php echo esc_attr( $service->ID ); ?>">
						<?php esc_html_e( 'Reject', 'wp-sell-services' ); ?>
					</a>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}


	/**
	 * Get status counts.
	 *
	 * @return array
	 */
	private function get_status_counts(): array {
		global $wpdb;

		$counts = array(
			ModerationService::STATUS_PENDING  => 0,
			ModerationService::STATUS_APPROVED => 0,
			ModerationService::STATUS_REJECTED => 0,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT state AS status, COUNT(*) AS count
				FROM ( SELECT ' . wpss_service_moderation_state_sql( 'p' ) . " AS state
					FROM {$wpdb->posts} p
					WHERE p.post_type = %s AND p.post_status IN ('pending', 'publish', 'draft') ) wpss_states
				WHERE state <> ''
				GROUP BY state",
				'wpss_service'
			)
		);

		foreach ( $results as $row ) {
			if ( isset( $counts[ $row->status ] ) ) {
				$counts[ $row->status ] = absint( $row->count );
			}
		}

		return $counts;
	}

	/**
	 * AJAX: Approve a service.
	 *
	 * @return void
	 */
	public function ajax_approve_service(): void {
		check_ajax_referer( 'wpss_moderation', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sell-services' ) ) );
		}

		$service_id = absint( $_POST['service_id'] ?? 0 );

		if ( ! $service_id || get_post_type( $service_id ) !== 'wpss_service' ) {
			wp_send_json_error( array( 'message' => __( 'Invalid service.', 'wp-sell-services' ) ) );
		}

		$result = ( new ModerationService() )->approve( $service_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => __( 'Service approved', 'wp-sell-services' ) ) );
	}

	/**
	 * AJAX: Reject a service.
	 *
	 * @return void
	 */
	public function ajax_reject_service(): void {
		check_ajax_referer( 'wpss_moderation', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sell-services' ) ) );
		}

		$service_id = absint( $_POST['service_id'] ?? 0 );
		$reason     = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) );

		if ( ! $service_id || get_post_type( $service_id ) !== 'wpss_service' ) {
			wp_send_json_error( array( 'message' => __( 'Invalid service.', 'wp-sell-services' ) ) );
		}

		$result = ( new ModerationService() )->reject( $service_id, $reason );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => __( 'Service rejected', 'wp-sell-services' ) ) );
	}

	/**
	 * AJAX: Bulk moderate services.
	 *
	 * @return void
	 */
	public function ajax_bulk_moderate(): void {
		check_ajax_referer( 'wpss_moderation', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sell-services' ) ) );
		}

		$bulk_action = sanitize_text_field( wp_unslash( $_POST['bulk_action'] ?? '' ) );
		$service_ids = array_map( 'absint', (array) ( $_POST['service_ids'] ?? array() ) );
		$reason      = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) );

		if ( empty( $service_ids ) ) {
			wp_send_json_error( array( 'message' => __( 'No services selected.', 'wp-sell-services' ) ) );
		}

		$moderation = new ModerationService();
		$processed  = 0;
		$skipped    = array();

		foreach ( $service_ids as $service_id ) {
			if ( 'approve' === $bulk_action ) {
				$result = $moderation->approve( $service_id );
			} elseif ( 'reject' === $bulk_action ) {
				$result = $moderation->reject( $service_id, $reason );
			} else {
				continue;
			}

			if ( is_wp_error( $result ) ) {
				$skipped[] = get_the_title( $service_id ) . ': ' . $result->get_error_message();
				continue;
			}

			++$processed;
		}

		if ( $skipped ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: 1: number of services processed, 2: the services that were not, with why. */
						__( '%1$d services processed. Not processed: %2$s', 'wp-sell-services' ),
						$processed,
						implode( ' | ', $skipped )
					),
				)
			);
		}

		wp_send_json_success(
			array(
				/* translators: %d: number of services processed */
				'message' => sprintf( __( '%d services processed.', 'wp-sell-services' ), $processed ),
			)
		);
	}

	/**
	 * Stamp a new admin service approved; send a member's service that lands in review through submit().
	 *
	 * Every door that holds a member's service for review ends in a save at
	 * post_status=pending: the wizard and REST settle it there, the dashboard
	 * Publish toggle is REST, and wp-admin's Submit for Review or a publish
	 * held by intercept_publish() saves it there too. Announcing from this one
	 * save means the owner notice and audit row fire on every door, once:
	 * submit() is a no-op for a service already queued. A new draft is not
	 * stamped, so a later submit is the first one and does announce.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @param bool     $update  Whether this is an update.
	 * @return void
	 */
	public function set_default_moderation_status( int $post_id, \WP_Post $post, bool $update ): void {
		if ( 'auto-draft' === $post->post_status ) {
			return;
		}

		// An admin's own service is approved; an admin acting on a member's service is not a submit.
		if ( current_user_can( 'manage_options' ) ) {
			if ( ! $update && ! metadata_exists( 'post', $post_id, self::META_KEY ) ) {
				update_post_meta( $post_id, self::META_KEY, ModerationService::STATUS_APPROVED );
			}
			return;
		}

		// A save with nobody logged in (upgrade migration, cron, CLI) is the system, not a member
		// submitting: re-queuing a rejected service there must not erase the rejection or email the owner.
		if ( 'pending' === $post->post_status && get_current_user_id() && ModerationService::is_enabled() ) {
			( new ModerationService() )->submit( $post_id );
		}
	}

	/**
	 * Resolve which service a singular front-end query is about.
	 *
	 * Runs at pre_get_posts, before $query->queried_object is populated, so the
	 * post has to be found from whichever of the two addressing forms the link
	 * used: ?p=ID or the pretty permalink's slug.
	 *
	 * @since 1.7.2
	 *
	 * @param \WP_Query $query The query object.
	 * @return int Service post ID, or 0 when it cannot be resolved.
	 */
	private static function resolve_queried_service( \WP_Query $query ): int {
		$by_id = (int) $query->get( 'p' );

		if ( $by_id > 0 ) {
			return $by_id;
		}

		$slug = (string) $query->get( 'name' );

		if ( '' === $slug ) {
			return 0;
		}

		$post = get_page_by_path( $slug, OBJECT, 'wpss_service' );

		return $post instanceof \WP_Post ? (int) $post->ID : 0;
	}

	/**
	 * Filter frontend queries to only show approved services.
	 *
	 * @param \WP_Query $query The query object.
	 * @return void
	 */
	public function filter_frontend_queries( \WP_Query $query ): void {
		// Skip admin.
		if ( is_admin() ) {
			return;
		}

		// Skip if not main query or not our post type.
		if ( ! $query->is_main_query() ) {
			return;
		}

		/*
		 * Two people are entitled to open a service that is still waiting for
		 * review: the vendor who wrote it, and whoever is reviewing it. Both
		 * reach it through the ordinary public permalink - the dashboard's View
		 * button (templates/dashboard/sections/services.php) and the queue's
		 * View link (self::render_page()) both emit get_permalink().
		 *
		 * A held service sits at post_status=pending, which WordPress refuses to
		 * serve to anyone on the front end, so both of those links answered 404
		 * the moment moderation started holding publishes. Hiding it from the
		 * public is right; hiding it from its own author and from the reviewer
		 * is not - it left the reviewer unable to look at the thing they are
		 * being asked to approve.
		 *
		 * Widen the status and skip the approved-only clause for exactly those
		 * two, and only on a single service. The archive and every public list
		 * keep the original behaviour.
		 *
		 * is_single(), not is_singular( 'wpss_service' ). The post-type-qualified
		 * form calls get_queried_object(), which is still empty at pre_get_posts
		 * for a ?p=ID request, so it answers false on exactly the URL this needs
		 * to catch. Check the flag and the post_type query var separately.
		 */
		$queried_type = $query->get( 'post_type' );
		$is_service   = in_array( 'wpss_service', (array) $queried_type, true );

		if ( $query->is_single() && $is_service ) {
			$viewed = self::resolve_queried_service( $query );

			if ( $viewed && wpss_can_view_unpublished_service( $viewed ) ) {
				$query->set( 'post_status', array( 'publish', 'pending', 'draft' ) );
				return;
			}
		}

		// Check if querying services.
		$post_type = $query->get( 'post_type' );
		if ( 'wpss_service' !== $post_type && ! $query->is_singular( 'wpss_service' ) ) {
			// Also check archive.
			if ( ! $query->is_post_type_archive( 'wpss_service' ) ) {
				return;
			}
		}

		// Only approved services are public (effective state, so a live service
		// with no moderation meta still shows).
		$query->set( 'wpss_moderation_state', ModerationService::STATUS_APPROVED );
	}

	/**
	 * Add moderation column to services list.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_moderation_column( array $columns ): array {
		$new_columns = array();

		foreach ( $columns as $key => $value ) {
			$new_columns[ $key ] = $value;

			// Add moderation column after title.
			if ( 'title' === $key ) {
				$new_columns['wpss_moderation'] = __( 'Moderation', 'wp-sell-services' );
			}
		}

		return $new_columns;
	}

	/**
	 * Render moderation column.
	 *
	 * @param string $column  Column name.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_moderation_column( string $column, int $post_id ): void {
		if ( 'wpss_moderation' !== $column ) {
			return;
		}

		$status = wpss_get_service_moderation_state( $post_id );

		$status_labels = array(
			ModerationService::STATUS_PENDING  => __( 'Pending', 'wp-sell-services' ),
			ModerationService::STATUS_APPROVED => __( 'Approved', 'wp-sell-services' ),
			ModerationService::STATUS_REJECTED => __( 'Rejected', 'wp-sell-services' ),
		);

		$label = $status_labels[ $status ] ?? ucfirst( $status );

		printf(
			'<span class="%s">%s</span>',
			esc_attr( wpss_status_class( $status ) ),
			esc_html( $label )
		);
	}

	/**
	 * Make moderation column sortable.
	 *
	 * @param array $columns Sortable columns.
	 * @return array
	 */
	public function sortable_columns( array $columns ): array {
		$columns['wpss_moderation'] = 'wpss_moderation';
		return $columns;
	}

	/**
	 * Save moderation status from quick edit, bulk edit, or admin edit screen.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public function save_moderation_status( int $post_id, \WP_Post $post ): void {
		// Skip when moderation is disabled.
		if ( ! ModerationService::is_enabled() ) {
			return;
		}

		// Skip autosaves.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// Skip revisions.
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		// Only admins can change moderation status.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Check if moderation status was submitted.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['wpss_moderation_status'] ) ) {
			// If this is a new service created by admin, auto-approve.
			if ( 'auto-draft' !== $post->post_status && ! metadata_exists( 'post', $post_id, self::META_KEY ) ) {
				update_post_meta( $post_id, self::META_KEY, ModerationService::STATUS_APPROVED );
			}
			return;
		}

		// Verify nonce (from metabox or inline edit).
		$nonce_valid = false;
		if ( isset( $_POST['wpss_moderation_nonce'] ) ) {
			$nonce_valid = wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpss_moderation_nonce'] ) ), 'wpss_moderation_metabox' );
		}
		// Quick edit uses WordPress's built-in inline-save action which verifies its own nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$is_inline_edit = isset( $_POST['action'] ) && 'inline-save' === $_POST['action'];

		if ( ! $nonce_valid && ! $is_inline_edit ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$new_status = sanitize_text_field( wp_unslash( $_POST['wpss_moderation_status'] ) );

		// Validate status.
		$valid_statuses = array( ModerationService::STATUS_PENDING, ModerationService::STATUS_APPROVED, ModerationService::STATUS_REJECTED );
		if ( ! in_array( $new_status, $valid_statuses, true ) ) {
			return;
		}

		// The select was left as the page rendered it: no decision was made. Acting
		// on it anyway re-applied a stale "pending" after the admin's Publish had
		// already approved the service, and put it straight back in the queue.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		if ( isset( $_POST['wpss_moderation_status_was'] ) && sanitize_text_field( wp_unslash( $_POST['wpss_moderation_status_was'] ) ) === $new_status ) {
			return;
		}

		// A decision goes through the one moderation path, so the editor, Quick
		// Edit and bulk edit record history, email the vendor and refuse to
		// approve an incomplete service exactly like the queue does. This used
		// to write the meta and fire the hooks itself (Basecamp 10337190248).
		if ( wpss_get_service_moderation_state( $post_id ) === $new_status ) {
			return;
		}

		$service = new ModerationService();

		remove_action( 'save_post_wpss_service', array( $this, 'save_moderation_status' ), 10 );

		if ( ModerationService::STATUS_APPROVED === $new_status ) {
			$result = $service->approve( $post_id );
		} elseif ( ModerationService::STATUS_REJECTED === $new_status ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
			$reason = isset( $_POST['wpss_rejection_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['wpss_rejection_reason'] ) ) : '';
			$result = $service->reject( $post_id, $reason );
		} else {
			$result = $service->set_pending( $post_id );
		}

		add_action( 'save_post_wpss_service', array( $this, 'save_moderation_status' ), 10, 2 );

		if ( is_wp_error( $result ) ) {
			$key      = 'wpss_service_limit_notice_' . get_current_user_id();
			$messages = get_transient( $key );
			$messages = is_array( $messages ) ? $messages : array();
			set_transient( $key, array_merge( $messages, array( $result->get_error_message() ) ), MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Treat an administrator's Publish as the approval.
	 *
	 * Without this a service published by an admin while its state was pending
	 * went live but stayed "pending" (hidden from public queries, counted in the
	 * queue). Goes through ModerationService::approve() so history, the vendor
	 * email and the completeness check all apply.
	 *
	 * @since 1.9.0
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object (may be stale; the status is re-read).
	 * @return void
	 */
	public function approve_admin_publish( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( 'publish' !== get_post_status( $post_id ) || ModerationService::STATUS_APPROVED === wpss_get_service_moderation_state( $post_id ) ) {
			return;
		}

		remove_action( 'save_post_wpss_service', array( $this, 'approve_admin_publish' ), 20 );
		remove_action( 'save_post_wpss_service', array( $this, 'save_moderation_status' ), 10 );
		$result = ( new ModerationService() )->approve( $post_id );
		add_action( 'save_post_wpss_service', array( $this, 'save_moderation_status' ), 10, 2 );
		add_action( 'save_post_wpss_service', array( $this, 'approve_admin_publish' ), 20, 2 );

		if ( is_wp_error( $result ) ) {
			$key      = 'wpss_service_limit_notice_' . get_current_user_id();
			$messages = get_transient( $key );
			$messages = is_array( $messages ) ? $messages : array();
			set_transient( $key, array_merge( $messages, array( $result->get_error_message() ) ), MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Add moderation metabox to service edit screen.
	 *
	 * @return void
	 */
	public function add_moderation_metabox(): void {
		add_meta_box(
			'wpss_moderation_status',
			__( 'Moderation status', 'wp-sell-services' ),
			array( $this, 'render_moderation_metabox' ),
			'wpss_service',
			'side',
			'high'
		);
	}

	/**
	 * Render moderation metabox.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render_moderation_metabox( \WP_Post $post ): void {
		$current_status = wpss_get_service_moderation_state( $post );

		$statuses = array(
			ModerationService::STATUS_PENDING  => __( 'Pending review', 'wp-sell-services' ),
			ModerationService::STATUS_APPROVED => __( 'Approved', 'wp-sell-services' ),
			ModerationService::STATUS_REJECTED => __( 'Rejected', 'wp-sell-services' ),
		);

		$status_colors = array(
			ModerationService::STATUS_PENDING  => '#856404',
			ModerationService::STATUS_APPROVED => '#155724',
			ModerationService::STATUS_REJECTED => '#721c24',
		);

		// A draft the vendor never submitted is not in moderation. Without this
		// choice the select showed "Pending Review" and saving the draft would
		// have submitted it.
		if ( '' === $current_status ) {
			$statuses = array( '' => __( 'Not submitted (draft)', 'wp-sell-services' ) ) + $statuses;
		}

		wp_nonce_field( 'wpss_moderation_metabox', 'wpss_moderation_nonce' );
		?>
		<input type="hidden" name="wpss_moderation_status_was" value="<?php echo esc_attr( $current_status ); ?>">
		<div class="wpss-moderation-metabox">
			<p>
				<label for="wpss-moderation-decision"><strong><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></strong></label>
			</p>
			<p>
				<select name="wpss_moderation_status" id="wpss-moderation-decision" class="widefat">
					<?php foreach ( $statuses as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current_status, $value ); ?>>
							<?php echo esc_html( $label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</p>
			<p>
				<label for="wpss_rejection_reason"><?php esc_html_e( 'Reason for the vendor (when rejecting)', 'wp-sell-services' ); ?></label>
				<textarea name="wpss_rejection_reason" id="wpss_rejection_reason" class="widefat" rows="3"><?php echo esc_textarea( (string) get_post_meta( $post->ID, self::REJECTION_REASON_KEY, true ) ); ?></textarea>
			</p>
			<p class="description">
				<?php if ( ! ModerationService::is_enabled() ) : ?>
					<em><?php esc_html_e( 'Note: Service moderation is currently disabled in settings.', 'wp-sell-services' ); ?></em>
				<?php else : ?>
					<?php esc_html_e( 'This decision sets the service status: Approved publishes it, Rejected moves it to draft and tells the vendor, Pending holds it for review.', 'wp-sell-services' ); ?>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Hold a member's service at pending until it is reviewed: the one gate under every save door.
	 *
	 * Runs inside wp_insert_post(), so the wizard, this plugin's REST routes, core
	 * /wp/v2/wpss-services, the admin editor and Quick Edit all meet it. Three ways
	 * to go live are held: publishing an unapproved service or republishing an
	 * approved one from draft, scheduling one (cron publishes a future post without
	 * a save, so the review has to happen now), and editing a live approved one.
	 * set_default_moderation_status() queues and announces it once saved.
	 *
	 * @param array $data    Post data (slashed).
	 * @param array $postarr Post array.
	 * @return array
	 */
	public function intercept_publish( array $data, array $postarr ): array {
		if ( 'wpss_service' !== $data['post_type'] || current_user_can( 'manage_options' ) ) {
			return $data;
		}

		$post_id = (int) ( $postarr['ID'] ?? 0 );

		if ( 'future' === $data['post_status'] ) {
			$data['post_status'] = 'pending';
			return $data;
		}

		if ( 'publish' !== $data['post_status'] ) {
			return $data;
		}

		// A listing already live with no record went live while moderation was off (approval always writes one), so
		// it is judged as a live edit below, not held as unapproved: turning moderation on does not pull every existing service.
		$already_live = $post_id && 'publish' === get_post_status( $post_id );

		if ( ! $post_id || ( ModerationService::STATUS_APPROVED !== get_post_meta( $post_id, self::META_KEY, true ) && ! $already_live ) ) {
			$data['post_status'] = 'pending';
			return $data;
		}

		// Approved once is not approved for ever: a member bringing a draft back is reviewed again, and so is one changing a live listing when the owner turned Re-review Live Edits on.
		if ( get_current_user_id() && ( 'publish' !== get_post_status( $post_id ) || ( ModerationService::re_reviews_live_edits() && self::edits_live_listing( $post_id, $data, $postarr ) ) ) ) {
			$data['post_status'] = 'pending';
		}

		return $data;
	}

	/**
	 * Whether a member's save changes what buyers see on a live service.
	 *
	 * The fields buyers read are compared, so a status-only save (pause, settle)
	 * stays live. A save from the editor form or Quick Edit counts whole, as the
	 * wizard does, because it also carries the meta boxes this filter cannot see.
	 *
	 * @param int                  $post_id Service ID.
	 * @param array<string, mixed> $data    Post data being saved (slashed).
	 * @param array<string, mixed> $postarr Post array.
	 * @return bool
	 */
	private static function edits_live_listing( int $post_id, array $data, array $postarr ): bool {
		if ( in_array( $postarr['action'] ?? '', array( 'editpost', 'inline-save' ), true ) ) {
			return true;
		}

		$current = get_post( $post_id );

		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
			if ( isset( $data[ $field ] ) && wp_unslash( $data[ $field ] ) !== $current->$field ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Send a live service back to review after a member's core /wp/v2 edit changed more than its status.
	 *
	 * @param \WP_Post         $post     Saved service.
	 * @param \WP_REST_Request $request  Request.
	 * @param bool             $creating Whether this request created the service.
	 * @return void
	 */
	public function requeue_core_rest_edit( \WP_Post $post, \WP_REST_Request $request, bool $creating ): void {
		$edits = array_diff_key( $request->get_params(), array_flip( array( 'id', 'status', 'context', '_locale', '_fields', '_embed' ) ) );

		if ( ! $creating && $edits ) {
			( new ModerationService() )->requeue_live_edit( $post->ID );
		}
	}

	/**
	 * Get moderation status for a service.
	 *
	 * @param int $service_id Service ID.
	 * @return string
	 */
	public static function get_status( int $service_id ): string {
		return wpss_get_service_moderation_state( $service_id );
	}

	/**
	 * Check if a service is approved.
	 *
	 * @param int $service_id Service ID.
	 * @return bool
	 */
	public static function is_approved( int $service_id ): bool {
		return self::get_status( $service_id ) === ModerationService::STATUS_APPROVED;
	}
}
