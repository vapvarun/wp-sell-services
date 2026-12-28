<?php
/**
 * Dashboard Section: Proposals (vendor only)
 *
 * Every proposal the vendor has sent, with its outcome. Before this section a
 * vendor had no list of what they had bid on and learned they had lost a job
 * only by re-opening the request (Basecamp 10264294123).
 *
 * Rows reuse the request-card markup, so the list stacks under 480px with the
 * same rules as Buyer Requests and needs no stylesheet of its own.
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/dashboard/sections/proposals.php
 *
 * @package WPSellServices\Templates
 * @since   1.7.1
 * @version 2.1.0
 *
 * @var int           $user_id        Current user ID.
 * @var VendorService $vendor_service Vendor service instance.
 * @var bool          $is_vendor      Whether user is a vendor.
 */

use WPSellServices\Services\ProposalService;

defined( 'ABSPATH' ) || exit;

do_action( 'wpss_dashboard_section_before', 'proposals', $user_id );

$proposal_service = new ProposalService();
$per_page         = 20;
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter and pagination params.
$proposals_page  = isset( $_GET['proposals_page'] ) ? max( 1, absint( $_GET['proposals_page'] ) ) : 1;
$proposals_group = isset( $_GET['proposals_status'] ) ? sanitize_key( wp_unslash( $_GET['proposals_status'] ) ) : 'all';
// phpcs:enable WordPress.Security.NonceVerification.Recommended
$status_labels = ProposalService::get_statuses();
// One word for "the buyer went another way": the buyer never writes a reason,
// whether they hired someone else or just declined. "Declined" and "Not
// selected" both appeared for the same status, and the stat counted both.
$status_labels[ ProposalService::STATUS_REJECTED ] = __( 'Not selected', 'wp-sell-services' );

// Chips from the one GROUP BY the service already runs; empty statuses are not shown.
$status_counts = array_diff_key( $proposal_service->count_by_vendor( $user_id ), array( 'total' => 0 ) );

// The thread's rule: past its end date an offer is expired, though its row stays pending.
$expired_offers = $proposal_service->count_expired_offers( $user_id );
if ( $expired_offers ) {
	$status_labels['expired']                          = __( 'Expired', 'wp-sell-services' );
	$status_counts['expired']                          = $expired_offers;
	$status_counts[ ProposalService::STATUS_PENDING ] -= $expired_offers;
}
$status_groups = wpss_status_filter_groups( $status_counts, $status_labels );
if ( ! isset( $status_groups[ $proposals_group ] ) ) {
	$proposals_group = 'all';
}
$proposals_status = 'all' === $proposals_group ? '' : $proposals_group;
$proposals_total  = '' === $proposals_status ? array_sum( $status_counts ) : (int) ( $status_counts[ $proposals_status ] ?? 0 );
$total_pages      = (int) ceil( $proposals_total / $per_page ); // not-money: a page count
$proposals        = $proposal_service->get_by_vendor(
	$user_id,
	array(
		'status'         => 'expired' === $proposals_status ? ProposalService::STATUS_PENDING : $proposals_status,
		'expired_offers' => in_array( $proposals_status, array( 'expired', ProposalService::STATUS_PENDING ), true ) ? 'expired' === $proposals_status : null,
		'limit'          => $per_page,
		'offset'         => ( $proposals_page - 1 ) * $per_page,
	)
);

// One query for the request posts and one for their meta, instead of two per row.
$request_ids = array_values( array_unique( array_map( static fn( $p ) => (int) $p->request_id, $proposals ) ) );
if ( $request_ids ) {
	_prime_post_caches( $request_ids, false, false );
	update_meta_cache( 'post', $request_ids );
}
?>

<div class="wpss-section wpss-section--proposals wpss-card">
	<?php
	if ( array_sum( $status_counts ) > 0 ) {
		$filter_prefix = 'proposals';
		$filter_group  = $proposals_group;
		$filter_label  = __( 'Filter proposals by status.', 'wp-sell-services' );
		$show_search   = false;
		wpss_get_template( 'dashboard/partials/order-filters.php', compact( 'filter_prefix', 'status_groups', 'status_counts', 'filter_group', 'filter_label', 'show_search' ) );
	}
	?>

	<?php if ( empty( $proposals ) ) : ?>
		<div class="wpss-empty-state">
			<div class="wpss-empty-state__icon">
				<i data-lucide="send" class="wpss-icon wpss-icon--lg" aria-hidden="true"></i>
			</div>
			<h3><?php esc_html_e( 'No proposals yet', 'wp-sell-services' ); ?></h3>
			<p><?php esc_html_e( 'Proposals you send on buyer requests will appear here with their status.', 'wp-sell-services' ); ?></p>
			<?php $requests_url = get_post_type_archive_link( 'wpss_request' ); ?>
			<?php if ( $requests_url ) : ?>
				<a href="<?php echo esc_url( $requests_url ); ?>" class="wpss-btn wpss-btn--primary">
					<?php esc_html_e( 'Browse requests', 'wp-sell-services' ); ?>
				</a>
			<?php endif; ?>
		</div>
	<?php else : ?>
		<div class="wpss-requests-list">
			<?php
			foreach ( $proposals as $proposal ) :
				$request_id    = (int) $proposal->request_id;
				$status        = (string) $proposal->status;
				$status_text   = $status_labels[ $status ] ?? ucfirst( $status );
				$request_title = get_the_title( $request_id );
				$is_offer      = wpss_is_private_offer( $request_id );
				if ( $is_offer && ProposalService::STATUS_PENDING === $status && wpss_private_offer_is_expired( $request_id ) ) {
					$status      = 'expired';
					$status_text = $status_labels['expired'] ?? __( 'Expired', 'wp-sell-services' );
				}
				$sent_on       = $proposal->created_at ? wpss_date_label( (string) $proposal->created_at ) : '';
				?>
				<div class="wpss-request-card">
					<div class="wpss-request-card__main">
						<h4 class="wpss-request-card__title">
							<?php echo esc_html( '' !== $request_title ? $request_title : __( '(request removed)', 'wp-sell-services' ) ); ?>
							<?php if ( $is_offer ) : ?>
								<span class="wpss-badge"><?php esc_html_e( 'Private offer', 'wp-sell-services' ); ?></span>
							<?php endif; ?>
						</h4>
						<p class="wpss-request-card__excerpt"><?php echo esc_html( wp_trim_words( (string) $proposal->cover_letter, 20 ) ); ?></p>
						<div class="wpss-request-card__meta">
							<span>
								<?php
								printf(
									/* translators: %s: proposed price */
									esc_html__( 'Offer: %s', 'wp-sell-services' ),
									esc_html( wpss_format_price( (float) $proposal->proposed_price ) )
								);
								?>
							</span>
							<span class="wpss-request-card__sep">&bull;</span>
							<span>
								<?php
								printf(
									/* translators: %d: proposed delivery time in days */
									esc_html( _n( 'Delivery: %d day', 'Delivery: %d days', (int) $proposal->proposed_days, 'wp-sell-services' ) ),
									(int) $proposal->proposed_days
								);
								?>
							</span>
							<?php if ( $sent_on ) : ?>
								<span class="wpss-request-card__sep">&bull;</span>
								<span>
									<?php
									printf(
										/* translators: %s: date the proposal was sent */
										esc_html__( 'Sent %s', 'wp-sell-services' ),
										esc_html( $sent_on )
									);
									?>
								</span>
							<?php endif; ?>
						</div>
					</div>
					<div class="wpss-request-card__actions">
						<span class="<?php echo esc_attr( wpss_status_class( $status ) ); ?>"><?php echo esc_html( $status_text ); ?></span>
						<?php if ( '' !== $request_title ) : ?>
							<?php $view_label = $is_offer ? __( 'View conversation', 'wp-sell-services' ) : __( 'View request', 'wp-sell-services' ); ?>
							<a href="<?php echo esc_url( $is_offer ? wpss_private_offer_url( $request_id ) : (string) get_permalink( $request_id ) ); ?>" class="wpss-btn wpss-btn--outline wpss-btn--sm">
								<?php echo esc_html( $view_label ); ?>
							</a>
						<?php endif; ?>
						<?php if ( ProposalService::STATUS_PENDING === $status ) : ?>
							<button type="button" class="wpss-btn wpss-btn--ghost wpss-btn--danger wpss-btn--sm" data-wpss-rest-action="<?php echo esc_attr( 'proposals/' . (int) $proposal->id . '/withdraw' ); ?>" data-confirm="<?php esc_attr_e( 'Withdraw this proposal? The buyer will no longer see it.', 'wp-sell-services' ); ?>">
								<?php esc_html_e( 'Withdraw', 'wp-sell-services' ); ?>
							</button>
						<?php endif; ?>
						<?php if ( ! empty( $proposal->order_id ) ) : ?>
							<?php $order_label = __( 'View order', 'wp-sell-services' ); ?>
							<a href="<?php echo esc_url( wpss_get_order_url( (int) $proposal->order_id, 'sales' ) ); ?>" class="wpss-btn wpss-btn--outline wpss-btn--sm">
								<?php echo esc_html( $order_label ); ?>
							</a>
						<?php endif; ?>
					</div>
				</div>
			<?php endforeach; ?>
		</div>

		<?php if ( $total_pages > 1 ) : ?>
			<nav class="wpss-pagination" aria-label="<?php esc_attr_e( 'Proposal pages', 'wp-sell-services' ); ?>">
				<?php
				$proposals_page_url = static function ( int $page ): string {
					return $page > 1 ? add_query_arg( 'proposals_page', $page ) : remove_query_arg( 'proposals_page' );
				};
	?>
				<?php if ( $proposals_page > 1 ) : ?>
					<a href="<?php echo esc_url( $proposals_page_url( $proposals_page - 1 ) ); ?>" class="wpss-pagination__link wpss-pagination__link--prev">
						<i data-lucide="chevron-left" class="wpss-icon" aria-hidden="true"></i>
						<?php esc_html_e( 'Previous', 'wp-sell-services' ); ?>
					</a>
				<?php endif; ?>
				<span class="wpss-pagination__current">
					<?php
					printf(
						/* translators: 1: current page, 2: total pages */
						esc_html__( 'Page %1$d of %2$d', 'wp-sell-services' ),
						(int) $proposals_page,
						(int) $total_pages
					);
					?>
				</span>
				<?php if ( $proposals_page < $total_pages ) : ?>
					<a href="<?php echo esc_url( $proposals_page_url( $proposals_page + 1 ) ); ?>" class="wpss-pagination__link wpss-pagination__link--next">
						<?php esc_html_e( 'Next', 'wp-sell-services' ); ?>
						<i data-lucide="chevron-right" class="wpss-icon" aria-hidden="true"></i>
					</a>
				<?php endif; ?>
			</nav>
		<?php endif; ?>
	<?php endif; ?>
</div>

<?php
do_action( 'wpss_dashboard_section_after', 'proposals', $user_id );
