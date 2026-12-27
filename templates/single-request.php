<?php
/**
 * Template: Single Buyer Request
 *
 * This template displays a single buyer request page.
 * Vendors can view details and submit proposals.
 *
 * Override this template by copying to:
 * yourtheme/wp-sell-services/single-request.php
 *
 * Available Hooks:
 *
 * - wpss_single_request_layout (filter)
 *   Allows changing the layout type. Default: 'default'.
 *
 *   @param string $layout     Layout type ('default', 'wide', 'minimal').
 *   @param int    $request_id Request post ID.
 *
 * - wpss_before_single_request (action)
 *   Fires before the single request wrapper.
 *   @param int $request_id Request post ID.
 *
 * - wpss_single_request_header (action)
 *   Header area - breadcrumb, title, status badge.
 *   @param int $request_id Request post ID.
 *   @hooked wpss_request_breadcrumb - 5
 *
 * - wpss_single_request_content (action)
 *   Content area - description, skills, attachments.
 *   @param int $request_id Request post ID.
 *
 * - wpss_single_request_proposals (action)
 *   Proposals section (visible to buyer only).
 *   @param int $request_id Request post ID.
 *
 * - wpss_single_request_sidebar (action)
 *   Sidebar area - request details, buyer info.
 *   @param int $request_id Request post ID.
 *
 * - wpss_after_single_request (action)
 *   Fires after the single request wrapper.
 *   @param int $request_id Request post ID.
 *
 * @package WPSellServices\Templates
 * @since   1.0.0
 * @version 2.1.1
 */

defined( 'ABSPATH' ) || exit;

wpss_get_header();

$request_id         = get_the_ID();
$buyer_id           = (int) get_post_field( 'post_author', $request_id );
$buyer              = get_userdata( $buyer_id );
$current_user_id    = get_current_user_id();
$is_buyer           = $current_user_id === $buyer_id;
$is_vendor          = wpss_is_vendor( $current_user_id );
$request_status_raw = get_post_meta( $request_id, '_wpss_status', true );
$request_status     = $request_status_raw ? $request_status_raw : 'open';
$budget_min         = (float) get_post_meta( $request_id, '_wpss_budget_min', true );
$budget_max         = (float) get_post_meta( $request_id, '_wpss_budget_max', true );
$delivery_days      = (int) get_post_meta( $request_id, '_wpss_delivery_days', true );
$expires_at         = get_post_meta( $request_id, '_wpss_expires_at', true );
$skills_raw         = get_post_meta( $request_id, '_wpss_skills_required', true );
$skills             = $skills_raw ? $skills_raw : array();
$attachments_raw    = get_post_meta( $request_id, '_wpss_attachments', true );
$attachments        = $attachments_raw ? $attachments_raw : array();
$categories         = wp_get_post_terms( $request_id, 'wpss_service_category' );

// Check if current vendor has already submitted proposal.
$has_proposed = false;
if ( $is_vendor && ! $is_buyer ) {
	$proposal_service = new \WPSellServices\Services\ProposalService();
	$has_proposed     = $proposal_service->vendor_has_proposed( $request_id, $current_user_id );
	$vendor_proposal  = $has_proposed ? $proposal_service->get_vendor_proposal( $request_id, $current_user_id ) : null;
}

// Get proposals — full data for buyer, just count for everyone else.
$proposals = array();
if ( ! isset( $proposal_service ) ) {
	$proposal_service = new \WPSellServices\Services\ProposalService();
}
if ( $is_buyer ) {
	// Withdrawn offers are not counted anywhere else, so they are not listed here either.
	$proposals = array_values(
		array_filter(
			$proposal_service->get_by_request( $request_id ),
			static fn( $proposal ) => 'withdrawn' !== ( $proposal->status ?? '' )
		)
	);
}
// "Proposals" means the same number on every surface - archive card, this
// page, the buyer dashboard and REST: every proposal except withdrawn ones,
// accepted included, since a vendor sizing up the competition needs to know.
$proposal_count = ( new \WPSellServices\Services\BuyerRequestService() )->get_proposal_count( $request_id );

// Format budget display.
// Budget is a pre-purchase estimate, so it goes through wpss_request_budget_html()
// (wpss_catalog_price_html under the hood: it carries data-wbcom-amount so the
// display-currency switcher can convert it in the browser). HTML from here on, so
// the 'Negotiable' fallback is escaped at assignment and the echo sites pass it
// through wp_kses_post() instead of esc_html().
$budget_display = wpss_request_budget_html( (float) $budget_min, (float) $budget_max );
if ( '' === $budget_display ) {
	$budget_display = esc_html__( 'Negotiable', 'wp-sell-services' );
}

// Check if request is still open.
$is_open = 'open' === $request_status;
if ( $expires_at && strtotime( $expires_at ) < time() ) {
	$is_open = false;
}

/**
 * Filter: wpss_single_request_layout
 *
 * Allows changing the layout type for single request page.
 *
 * @since 1.0.0
 *
 * @param string $layout     Layout type. Default 'default'. Accepts 'default', 'wide', 'minimal'.
 * @param int    $request_id Request post ID.
 */
$layout = apply_filters( 'wpss_single_request_layout', 'default', $request_id );

/**
 * Hook: wpss_before_single_request
 *
 * @param int $request_id Request post ID.
 */
do_action( 'wpss_before_single_request', $request_id );
?>

<div class="wpss-single-request wpss-layout-<?php echo esc_attr( $layout ); ?>">
	<div class="wpss-container">
		<?php
		while ( have_posts() ) :
			the_post();
			?>
			<div class="wpss-request-layout">
				<div class="wpss-request-main">
					<?php
					/**
					 * Hook: wpss_single_request_header
					 *
					 * @hooked wpss_request_breadcrumb - 5
					 */
					do_action( 'wpss_single_request_header', $request_id );
					?>

					<header class="wpss-request-header">
						<span class="<?php echo esc_attr( wpss_status_class( $request_status ) ); ?>">
							<?php echo esc_html( \WPSellServices\Services\BuyerRequestService::get_statuses()[ $request_status ] ?? ucfirst( str_replace( '_', ' ', $request_status ) ) ); ?>
						</span>

						<?php
						/*
						 * Raw title, NOT the_title(). ShellHeader blanks the
						 * queried object's `the_title` inside the main loop so a
						 * theme's duplicate entry-title disappears on plugin
						 * surfaces — and this heading sits inside that same loop,
						 * so calling the_title() here made the plugin blank its
						 * OWN <h1>: the request page rendered with no visible
						 * title and an empty heading for SEO/screen readers.
						 * SingleServiceView::render_title() already dodges this
						 * by printing the model value; 'raw' context is the same
						 * idea for a post field.
						 */
						?>
						<h1 class="wpss-request-title"><?php echo esc_html( get_post_field( 'post_title', $request_id, 'raw' ) ); ?></h1>

						<div class="wpss-request-meta-bar">
							<?php
							/*
							 * Link every assigned category. Rendering only $categories[0]
							 * misrepresented the scope of a multi-category request and hid
							 * the other terms' archives from the reader. The meta bar is
							 * uncapped on purpose: the single page is where the full scope
							 * belongs, and the taxonomy caps the count upstream.
							 * See Basecamp 10286357906.
							 */
							?>
							<?php foreach ( ( is_wp_error( $categories ) ? array() : (array) $categories ) as $wpss_category ) : ?>
								<?php $wpss_term_link = get_term_link( $wpss_category ); ?>
								<span class="wpss-request-category">
									<?php if ( is_wp_error( $wpss_term_link ) ) : ?>
										<?php echo esc_html( $wpss_category->name ); ?>
									<?php else : ?>
										<a href="<?php echo esc_url( $wpss_term_link ); ?>">
											<?php echo esc_html( $wpss_category->name ); ?>
										</a>
									<?php endif; ?>
								</span>
							<?php endforeach; ?>

							<span class="wpss-request-date">
								<?php
								printf(
									/* translators: %s: human readable time difference */
									esc_html__( 'Posted %s ago', 'wp-sell-services' ),
									esc_html( human_time_diff( get_the_time( 'U' ), time() ) )
								);
								?>
							</span>
						</div>
					</header>

					<div class="wpss-request-content">
						<?php // An empty card read as broken; a request without a description shows none (Basecamp 10337197376). ?>
						<?php if ( '' !== trim( wp_strip_all_tags( (string) get_post_field( 'post_content', $request_id ) ) ) ) : ?>
							<section class="wpss-request-section wpss-request-description">
								<h2><?php esc_html_e( 'Project description', 'wp-sell-services' ); ?></h2>
								<div class="wpss-request-text">
									<?php the_content(); ?>
								</div>
							</section>
						<?php endif; ?>

						<?php if ( ! empty( $skills ) ) : ?>
							<section class="wpss-request-section wpss-request-skills">
								<h2><?php esc_html_e( 'Skills required', 'wp-sell-services' ); ?></h2>
								<div class="wpss-skills-list">
									<?php foreach ( $skills as $skill ) : ?>
										<span class="wpss-skill-tag"><?php echo esc_html( $skill ); ?></span>
									<?php endforeach; ?>
								</div>
							</section>
						<?php endif; ?>

						<?php if ( ! empty( $attachments ) ) : ?>
							<section class="wpss-request-section wpss-request-attachments">
								<h2><?php esc_html_e( 'Attachments', 'wp-sell-services' ); ?></h2>
								<?php if ( ! wpss_can_view_request_attachments( (int) $request_id ) ) : ?>
									<p class="wpss-notice wpss-notice--info">
										<?php
										printf(
											/* translators: 1: number of files, 2: sign-in URL */
											wp_kses_post( _n( '%1$d file attached. <a href="%2$s">Sign in</a> to view it.', '%1$d files attached. <a href="%2$s">Sign in</a> to view them.', count( $attachments ), 'wp-sell-services' ) ),
											(int) count( $attachments ),
											esc_url( wp_login_url( (string) get_permalink( $request_id ) ) )
										);
										?>
									</p>
								<?php else : ?>
								<div class="wpss-attachments-list">
									<?php foreach ( wpss_request_files_for_client( $attachments, (int) $request_id ) as $attachment_file ) : ?>
										<a href="<?php echo esc_url( $attachment_file['url'] ); ?>" class="wpss-attachment-item" target="_blank" rel="noopener">
											<i data-lucide="paperclip" class="wpss-icon" aria-hidden="true"></i>
											<span class="wpss-attachment-name"><?php echo esc_html( $attachment_file['filename'] ); ?></span>
										</a>
									<?php endforeach; ?>
								</div>
								<?php endif; ?>
							</section>
						<?php endif; ?>

						<?php
						/**
						 * Hook: wpss_single_request_content
						 *
						 * @param int $request_id Request post ID.
						 */
						do_action( 'wpss_single_request_content', $request_id );
						?>
					</div>

					<?php
					/**
					 * Hook: wpss_single_request_proposals
					 *
					 * Fires in the proposals section area.
					 * Use this to add custom proposal displays or filters.
					 *
					 * @since 1.0.0
					 *
					 * @param int $request_id Request post ID.
					 */
					do_action( 'wpss_single_request_proposals', $request_id );
					?>

					<?php if ( $is_buyer && ! empty( $proposals ) ) : ?>
						<section class="wpss-request-section wpss-request-proposals">
							<h2>
								<?php
								printf(
									/* translators: %d: number of proposals */
									esc_html__( 'Proposals (%d)', 'wp-sell-services' ),
									count( $proposals )
								);
								?>
							</h2>

							<div class="wpss-proposals-list">
								<?php foreach ( $proposals as $proposal ) : ?>
									<?php
									$vendor = get_userdata( $proposal->vendor_id );

									// Rating + completed orders come from the canonical
									// wpss_vendor_profiles table — the _wpss_vendor_rating /
									// _wpss_completed_orders user-meta keys were never written.
									$vendor_profile = wpss_get_vendor( (int) $proposal->vendor_id );
									$vendor_rating  = $vendor_profile ? $vendor_profile->rating : 0.0;
									$vendor_orders  = $vendor_profile ? $vendor_profile->orders_completed : 0;
									?>
									<div class="wpss-proposal-item" data-proposal="<?php echo esc_attr( $proposal->id ); ?>">
										<div class="wpss-proposal-header">
											<div class="wpss-proposal-vendor">
												<img src="<?php echo esc_url( get_avatar_url( $proposal->vendor_id, array( 'size' => 48 ) ) ); ?>"
													alt="<?php echo esc_attr( $vendor ? $vendor->display_name : '' ); ?>"
													class="wpss-vendor-avatar">
												<div class="wpss-vendor-info">
													<a href="<?php echo esc_url( wpss_get_vendor_url( $proposal->vendor_id ) ); ?>" class="wpss-vendor-name">
														<?php echo esc_html( wpss_get_member_display_name( (int) ( $vendor->ID ?? 0 ), __( 'Unknown', 'wp-sell-services' ) ) ); ?>
													</a>
													<div class="wpss-vendor-stats">
														<?php if ( $vendor_rating > 0 ) : ?>
															<span class="wpss-vendor-rating">
																<i data-lucide="star" class="wpss-icon wpss-star filled" aria-hidden="true"></i>
																<?php echo esc_html( number_format_i18n( $vendor_rating, 1 ) ); // not-money: a star rating ?>
															</span>
														<?php endif; ?>
														<span class="wpss-vendor-orders">
															<?php
															printf(
																/* translators: %d: number of orders */
																esc_html( _n( '%d order', '%d orders', $vendor_orders, 'wp-sell-services' ) ),
																esc_html( $vendor_orders )
															);
															?>
														</span>
													</div>
												</div>
											</div>

											<div class="wpss-proposal-meta">
												<div class="wpss-proposal-price">
													<?php echo wp_kses_post( wpss_catalog_price_html( (float) ( $proposal->proposed_price ?? 0.0 ), 'proposal' ) ); ?>
												</div>
												<div class="wpss-proposal-delivery">
													<?php
													$days = (int) ( $proposal->proposed_days ?? 0 );
													printf(
														/* translators: %d: number of days */
														esc_html( _n( '%d day delivery', '%d days delivery', $days, 'wp-sell-services' ) ),
														esc_html( $days )
													);
													?>
												</div>
												<?php
												$proposal_contract   = $proposal->contract_type ?? 'fixed';
												$proposal_milestones = is_array( $proposal->milestones ?? null ) ? $proposal->milestones : array();
												if ( 'milestone' === $proposal_contract && ! empty( $proposal_milestones ) ) :
													?>
													<div class="wpss-proposal-contract-badge wpss-proposal-contract-badge--milestone">
														<?php
														printf(
															/* translators: %d: phase count */
															esc_html( _n( '%d-phase plan', '%d-phase plan', count( $proposal_milestones ), 'wp-sell-services' ) ),
															count( $proposal_milestones )
														);
														?>
													</div>
												<?php else : ?>
													<div class="wpss-proposal-contract-badge wpss-proposal-contract-badge--fixed">
														<?php esc_html_e( 'Fixed price', 'wp-sell-services' ); ?>
													</div>
												<?php endif; ?>
											</div>
										</div>

										<div class="wpss-proposal-description">
											<?php echo wp_kses_post( nl2br( $proposal->cover_letter ?? '' ) ); ?>
										</div>

										<?php if ( 'milestone' === $proposal_contract && ! empty( $proposal_milestones ) ) : ?>
											<details class="wpss-proposal-milestone-breakdown">
												<summary><?php esc_html_e( 'View phase breakdown', 'wp-sell-services' ); ?></summary>
												<ol class="wpss-proposal-milestone-list">
													<?php foreach ( $proposal_milestones as $idx => $ms ) : ?>
														<li class="wpss-proposal-milestone-list__item">
															<div class="wpss-proposal-milestone-list__head">
																<strong><?php echo esc_html( (string) ( $ms['title'] ?? '' ) ); ?></strong>
																<span><?php echo wp_kses_post( wpss_catalog_price_html( (float) ( $ms['amount'] ?? 0 ), 'proposal-phase' ) ); ?> &middot;
																	<?php
																	$row_days = (int) ( $ms['days'] ?? 0 );
																	printf(
																		/* translators: %d: number of days */
																		esc_html( _n( '%d day', '%d days', $row_days, 'wp-sell-services' ) ),
																		(int) $row_days
																	);
																	?>
																</span>
															</div>
															<?php if ( ! empty( $ms['description'] ) ) : ?>
																<p class="wpss-proposal-milestone-list__desc"><?php echo esc_html( (string) $ms['description'] ); ?></p>
															<?php endif; ?>
															<?php if ( ! empty( $ms['deliverables'] ) ) : ?>
																<p class="wpss-proposal-milestone-list__delivs"><strong><?php esc_html_e( 'Deliverables:', 'wp-sell-services' ); ?></strong> <?php echo esc_html( (string) $ms['deliverables'] ); ?></p>
															<?php endif; ?>
														</li>
													<?php endforeach; ?>
												</ol>
												<p class="wpss-proposal-milestone-list__total">
													<?php esc_html_e( 'Project total:', 'wp-sell-services' ); ?>
													<strong><?php echo wp_kses_post( wpss_catalog_price_html( (float) ( $proposal->proposed_price ?? 0 ), 'proposal' ) ); ?></strong>
												</p>
											</details>
										<?php endif; ?>

										<?php if ( 'pending' === $proposal->status && 'open' === $request_status ) : ?>
											<div class="wpss-proposal-actions">
												<button type="button" class="wpss-btn wpss-btn--primary wpss-accept-proposal"
													data-proposal="<?php echo esc_attr( $proposal->id ); ?>"
													data-price="<?php echo esc_attr( (string) (float) ( $proposal->proposed_price ?? 0 ) ); ?>"
													data-terms="<?php echo esc_attr( \WPSellServices\Services\ProposalService::terms_version( $proposal ) ); ?>"
													data-contract-type="<?php echo esc_attr( $proposal_contract ); ?>"
													data-phase-count="<?php echo esc_attr( count( $proposal_milestones ) ); ?>"
													data-total-formatted="<?php echo esc_attr( wpss_format_price( (float) ( $proposal->proposed_price ?? 0 ) ) ); ?>">
													<?php esc_html_e( 'Accept proposal', 'wp-sell-services' ); ?>
												</button>
												<button type="button" class="wpss-btn wpss-btn--outline wpss-reject-proposal" data-proposal="<?php echo esc_attr( $proposal->id ); ?>">
													<?php esc_html_e( 'Decline', 'wp-sell-services' ); ?>
												</button>
												<a href="<?php echo esc_url( wpss_get_vendor_url( $proposal->vendor_id ) ); ?>" class="wpss-btn wpss-btn--ghost">
													<?php esc_html_e( 'View profile', 'wp-sell-services' ); ?>
												</a>
											</div>
										<?php else : ?>
											<div class="wpss-proposal-status">
												<span class="<?php echo esc_attr( wpss_status_class( $proposal->status ) ); ?>">
													<?php echo esc_html( \WPSellServices\Services\ProposalService::get_statuses()[ $proposal->status ] ?? ucfirst( $proposal->status ) ); ?>
												</span>
											</div>
										<?php endif; ?>
									</div>
								<?php endforeach; ?>
							</div>
						</section>
					<?php endif; ?>
				</div>

				<aside class="wpss-request-details-sidebar">
					<div class="wpss-request-details-card">
						<h3><?php esc_html_e( 'Request details', 'wp-sell-services' ); ?></h3>

						<div class="wpss-details-list">
							<div class="wpss-detail-item">
								<span class="wpss-detail-label"><?php esc_html_e( 'Budget', 'wp-sell-services' ); ?></span>
								<span class="wpss-detail-value wpss-detail-budget"><?php echo wp_kses_post( $budget_display ); ?></span>
							</div>

							<?php // The buyer never types a delivery time (the form only asks for Open until), so none is shown: the old row printed a stored default of 7 days. ?>

							<?php if ( $expires_at ) : ?>
								<div class="wpss-detail-item">
									<span class="wpss-detail-label"><?php esc_html_e( 'Open until', 'wp-sell-services' ); ?></span>
									<span class="wpss-detail-value">
										<?php echo esc_html( wpss_deadline_label( $expires_at ) ); ?>
									</span>
								</div>
							<?php endif; ?>

							<div class="wpss-detail-item">
								<span class="wpss-detail-label"><?php esc_html_e( 'Proposals', 'wp-sell-services' ); ?></span>
								<span class="wpss-detail-value"><?php echo esc_html( $proposal_count ); ?></span>
							</div>
						</div>

						<?php if ( $is_vendor && ! $is_buyer && $is_open ) : ?>
							<?php if ( $has_proposed ) : ?>
								<div class="wpss-proposal-submitted">
									<div class="wpss-proposal-submitted-icon">&#10003;</div>
									<p><?php esc_html_e( 'You have already submitted a proposal for this request.', 'wp-sell-services' ); ?></p>
									<?php if ( $vendor_proposal && 'pending' === $vendor_proposal->status ) : ?>
										<button type="button" class="wpss-btn wpss-btn--outline wpss-btn--block wpss-withdraw-proposal" data-proposal-id="<?php echo esc_attr( $vendor_proposal->id ); ?>">
											<?php esc_html_e( 'Withdraw proposal', 'wp-sell-services' ); ?>
										</button>
									<?php endif; ?>
								</div>
							<?php else : ?>
								<button type="button" class="wpss-btn wpss-btn--primary wpss-btn--block wpss-submit-proposal-btn" data-request-id="<?php echo esc_attr( $request_id ); ?>">
									<?php esc_html_e( 'Submit proposal', 'wp-sell-services' ); ?>
								</button>
							<?php endif; ?>
						<?php elseif ( ! $is_open ) : ?>
							<?php // Checked before the sign-in and become-a-vendor prompts: a hired or closed request offered visitors a proposal they could never send. ?>
							<div class="wpss-request-closed">
								<p><?php esc_html_e( 'This request is no longer accepting proposals.', 'wp-sell-services' ); ?></p>
							</div>
						<?php elseif ( ! is_user_logged_in() ) : ?>
							<a href="<?php echo esc_url( wp_login_url( get_permalink() ) ); ?>" class="wpss-btn wpss-btn--primary wpss-btn--block">
								<?php esc_html_e( 'Sign in to send a proposal', 'wp-sell-services' ); ?>
							</a>
							<?php
						elseif ( ! $is_vendor && ! $is_buyer ) :
							// A suspended vendor cannot re-apply: the account is theirs, held, and the gate refuses them after the click.
							if ( ! wpss_vendor_registration_closed_for() && 'suspended' !== wpss_get_vendor_status( get_current_user_id() ) ) :
								?>
							<a href="<?php echo esc_url( wpss_get_become_vendor_url() ); ?>" class="wpss-btn wpss-btn--primary wpss-btn--block">
								<?php esc_html_e( 'Become a vendor', 'wp-sell-services' ); ?>
							</a>
							<?php endif; ?>
						<?php endif; ?>
					</div>

					<div class="wpss-buyer-card">
						<h3><?php esc_html_e( 'About the buyer', 'wp-sell-services' ); ?></h3>

						<div class="wpss-buyer-profile">
							<img src="<?php echo esc_url( get_avatar_url( $buyer_id, array( 'size' => 64 ) ) ); ?>"
								alt="<?php echo esc_attr( $buyer ? $buyer->display_name : '' ); ?>"
								class="wpss-buyer-avatar">
							<div class="wpss-buyer-info">
								<span class="wpss-buyer-name" title="<?php echo esc_attr( $buyer ? $buyer->display_name : '' ); ?>">
									<?php echo esc_html( wpss_get_member_display_name( (int) ( $buyer->ID ?? 0 ), __( 'Anonymous', 'wp-sell-services' ) ) ); ?>
								</span>
								<span class="wpss-buyer-member-since">
									<?php
									if ( $buyer ) :
										printf(
											/* translators: %s: date when user registered */
											esc_html__( 'Member since %s', 'wp-sell-services' ),
											esc_html( wpss_date_label( $buyer->user_registered, '', 'M Y' ) )
										);
									endif;
									?>
								</span>
							</div>
						</div>
					</div>

					<?php
					/**
					 * Hook: wpss_single_request_sidebar
					 *
					 * @param int $request_id Request post ID.
					 */
					do_action( 'wpss_single_request_sidebar', $request_id );
					?>
				</aside>
			</div>
		<?php endwhile; ?>
	</div>
</div>

<?php if ( $is_vendor && ! $is_buyer && $is_open && ! $has_proposed ) : ?>
	<!-- Proposal Modal -->
	<div class="wpss-modal" id="wpss-proposal-modal" data-request-id="<?php echo esc_attr( $request_id ); ?>" role="dialog" aria-modal="true" aria-labelledby="wpss-proposal-modal-title">
		<div class="wpss-modal__backdrop"></div>
		<div class="wpss-modal__dialog wpss-modal__dialog--lg">
			<div class="wpss-modal__header">
				<h3 id="wpss-proposal-modal-title" class="wpss-modal__title"><?php esc_html_e( 'Submit your proposal', 'wp-sell-services' ); ?></h3>
				<button type="button" class="wpss-modal__close" aria-label="<?php esc_attr_e( 'Close', 'wp-sell-services' ); ?>">&times;</button>
			</div>
			<form id="wpss-proposal-form" class="wpss-proposal-form">
				<?php wp_nonce_field( 'wpss_submit_proposal', 'wpss_proposal_nonce' ); ?>
				<input type="hidden" name="request_id" value="<?php echo esc_attr( $request_id ); ?>">

				<div class="wpss-modal__body">
					<div class="wpss-form-group">
						<label for="proposal-description" class="wpss-form-label">
							<?php esc_html_e( 'Cover letter', 'wp-sell-services' ); ?>
							<span class="wpss-required">*</span>
						</label>
						<textarea id="proposal-description" name="description" class="wpss-form-textarea" rows="6" required
									placeholder="<?php esc_attr_e( 'Introduce yourself and explain why you are the best fit for this project...', 'wp-sell-services' ); ?>"></textarea>
						<p class="wpss-form-help"><?php esc_html_e( 'Explain your relevant experience and how you would approach this project.', 'wp-sell-services' ); ?></p>
					</div>

					<fieldset class="wpss-form-group wpss-contract-type-group">
						<legend class="wpss-form-label"><?php esc_html_e( 'Contract type', 'wp-sell-services' ); ?></legend>
						<label class="wpss-radio">
							<input type="radio" name="contract_type" value="fixed" checked data-contract-toggle="fixed">
							<span><strong><?php esc_html_e( 'Fixed price', 'wp-sell-services' ); ?></strong> &mdash; <?php esc_html_e( 'one payment, one delivery.', 'wp-sell-services' ); ?></span>
						</label>
						<label class="wpss-radio">
							<input type="radio" name="contract_type" value="milestone" data-contract-toggle="milestone">
							<span><strong><?php esc_html_e( 'Phased project', 'wp-sell-services' ); ?></strong> &mdash; <?php esc_html_e( 'split the work into paid phases the buyer funds one at a time. Each phase is paid up front, delivered, then approved before the next unlocks.', 'wp-sell-services' ); ?></span>
						</label>
					</fieldset>

					<div class="wpss-form-row" data-contract-pane="fixed">
						<div class="wpss-form-group wpss-form-col-6">
							<label for="proposal-price" class="wpss-form-label">
								<?php esc_html_e( 'Your price', 'wp-sell-services' ); ?>
								<span class="wpss-input-prefix">(<?php echo esc_html( wpss_get_currency_symbol() ); ?>)</span>
								<span class="wpss-required">*</span>
							</label>
							<div class="wpss-input-group">
								<input type="number" id="proposal-price" name="price" class="wpss-form-input" min="1" step="0.01"
										data-budget-min="<?php echo esc_attr( (float) $budget_min ); ?>" data-budget-max="<?php echo esc_attr( (float) $budget_max ); ?>"
										placeholder="<?php echo esc_attr( $budget_min ? $budget_min : '100' ); ?>">
							</div>
							<?php if ( $budget_min || $budget_max ) : ?>
								<p class="wpss-form-help">
									<?php
									printf(
										/* translators: %s: budget amount or range */
										esc_html__( 'Budget: %s', 'wp-sell-services' ),
										wp_kses_post( $budget_display )
									);
									?>
								</p>
							<?php endif; ?>
							<?php if ( $budget_min || $budget_max ) : ?>
								<?php // A heads-up, never a block: a price over or under the stated budget can be a real offer, and the buyer decides. ?>
								<p class="wpss-form-help wpss-form-help--warning" id="proposal-price-note" role="status" hidden>
									<?php
									printf(
										/* translators: %s: the buyer's budget, as price HTML. */
										esc_html__( 'This price is outside the buyer\'s budget (%s). You can still send it; the buyer decides.', 'wp-sell-services' ),
										wp_kses_post( $budget_display )
									);
									?>
								</p>
							<?php endif; ?>
						</div>

						<div class="wpss-form-group wpss-form-col-6">
							<label for="proposal-delivery" class="wpss-form-label">
								<?php esc_html_e( 'Delivery time', 'wp-sell-services' ); ?>
								<span class="wpss-required">*</span>
							</label>
							<div class="wpss-input-group">
								<input type="number" id="proposal-delivery" name="delivery_days" class="wpss-form-input" min="1"
										value="<?php echo esc_attr( $delivery_days ? $delivery_days : 7 ); ?>">
								<span class="wpss-input-suffix"><?php esc_html_e( 'days', 'wp-sell-services' ); ?></span>
							</div>
						</div>
					</div>

					<div class="wpss-milestones-builder" data-contract-pane="milestone" hidden>
						<p class="wpss-form-help">
							<?php esc_html_e( 'Plan the project as paid phases. Each phase is a separate payment the buyer makes when ready. You can add more phases later if scope grows.', 'wp-sell-services' ); ?>
						</p>
						<div class="wpss-milestone-rows" data-milestone-rows>
							<!-- rows injected by JS -->
						</div>
						<button type="button" class="wpss-btn wpss-btn--outline wpss-btn--sm" data-add-milestone>
							<?php esc_html_e( '+ Add another phase', 'wp-sell-services' ); ?>
						</button>
						<div class="wpss-milestones-summary">
							<span><?php esc_html_e( 'Project total:', 'wp-sell-services' ); ?> <strong data-milestones-total><?php echo esc_html( wpss_format_price( 0 ) ); ?></strong></span>
							<span><?php esc_html_e( 'Total time:', 'wp-sell-services' ); ?> <strong data-milestones-days>0</strong> <?php esc_html_e( 'days', 'wp-sell-services' ); ?></span>
						</div>
					</div>
				</div>

				<template data-milestone-row-template>
					<div class="wpss-milestone-row" data-milestone-row>
						<div class="wpss-milestone-row__head">
							<span class="wpss-milestone-row__num" data-milestone-num>1.</span>
							<?php
							/*
							 * No `required` here on purpose.
							 *
							 * This row is cloned into a pane that is HIDDEN whenever the
							 * vendor is proposing a fixed price, and a hidden required
							 * field fails HTML5 validation on a control the browser
							 * cannot focus or show a message on - so the form silently
							 * refuses to submit and logs "An invalid form control with
							 * name='milestones[0][title]' is not focusable."
							 *
							 * `required` is owned by WPSS.applyContractToggle(), which is
							 * the only code that knows which pane is active. Asserting it
							 * here as well made two writers for one property, and they
							 * disagreed the moment a row existed before the toggle ran.
							 */
							?>
							<input type="text" class="wpss-form-input wpss-milestone-row__title" name="milestones[__INDEX__][title]" placeholder="<?php esc_attr_e( 'Phase title (e.g. Wireframes)', 'wp-sell-services' ); ?>">
							<button type="button" class="wpss-milestone-row__remove" data-remove-milestone aria-label="<?php esc_attr_e( 'Remove phase', 'wp-sell-services' ); ?>">&times;</button>
						</div>
						<textarea class="wpss-form-textarea wpss-milestone-row__desc" rows="2" name="milestones[__INDEX__][description]" placeholder="<?php esc_attr_e( 'What the buyer is paying for in this phase.', 'wp-sell-services' ); ?>"></textarea>
						<div class="wpss-milestone-row__meta">
							<label>
								<span><?php esc_html_e( 'Amount', 'wp-sell-services' ); ?></span>
								<input type="number" min="1" step="0.01" name="milestones[__INDEX__][amount]" class="wpss-form-input" data-milestone-amount placeholder="100.00">
							</label>
							<label>
								<span><?php esc_html_e( 'Days', 'wp-sell-services' ); ?></span>
								<input type="number" min="0" step="1" name="milestones[__INDEX__][days]" class="wpss-form-input" data-milestone-days placeholder="3">
							</label>
						</div>
						<input type="text" class="wpss-form-input wpss-milestone-row__deliverables" name="milestones[__INDEX__][deliverables]" placeholder="<?php esc_attr_e( 'Deliverables (optional, e.g. Figma file + 2 mockups)', 'wp-sell-services' ); ?>">
					</div>
				</template>

				<div class="wpss-modal__footer">
					<button type="button" class="wpss-btn wpss-btn--secondary wpss-modal__close-btn">
						<?php esc_html_e( 'Cancel', 'wp-sell-services' ); ?>
					</button>
					<button type="submit" class="wpss-btn wpss-btn--primary">
						<?php esc_html_e( 'Submit proposal', 'wp-sell-services' ); ?>
					</button>
				</div>
			</form>
		</div>
	</div>
<?php endif; ?>

<?php
/**
 * Hook: wpss_after_single_request
 *
 * @param int $request_id Request post ID.
 */
do_action( 'wpss_after_single_request', $request_id );

wpss_get_footer();
