<?php
/**
 * Dashboard Section: Disputes (buyer + vendor)
 *
 * Gives members an on-site surface to see and inspect the disputes they are a
 * party to. Previously the dispute backend (REST + services) existed but had no
 * member-facing list/detail view anywhere — only a modal to OPEN a dispute.
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/dashboard/sections/disputes.php
 *
 * @package WPSellServices\Templates
 * @since   1.2.2
 * @version 2.1.0
 *
 * @var int           $user_id        Current user ID.
 * @var VendorService $vendor_service Vendor service instance.
 * @var bool          $is_vendor      Whether user is a vendor.
 */

use WPSellServices\Models\Dispute;
use WPSellServices\Services\DisputeService;
use WPSellServices\Services\DisputeWorkflowManager;
use WPSellServices\Services\OrderWorkflowManager;

defined( 'ABSPATH' ) || exit;

// Reason labels come from the model, which already owns the map. This template
// printed the raw column instead, so members were shown machine slugs like
// "not_as_described" where the open-dispute form offers "Not as described".
$wpss_dispute_reasons = wpss_get_dispute_reasons();

do_action( 'wpss_dashboard_section_before', 'disputes', $user_id );

$dispute_service = new DisputeService();
$statuses        = DisputeService::get_statuses();

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display; access controlled by dispute/order ownership below.
$view_dispute_id = isset( $_GET['dispute'] ) ? absint( $_GET['dispute'] ) : 0;

$section_base_url = remove_query_arg( array( 'dispute' ) );

/**
 * Detail view — a single dispute the current user is a party to.
 */
if ( $view_dispute_id ) {
	$dispute       = $dispute_service->get( $view_dispute_id );
	$dispute_order = $dispute ? wpss_get_order( (int) $dispute->order_id ) : null;

	$is_party = $dispute_order && ( (int) $dispute_order->customer_id === $user_id || (int) $dispute_order->vendor_id === $user_id );

	if ( ! $dispute || ! $is_party ) {
		?>
		<div class="wpss-dashboard__empty">
			<p><?php esc_html_e( 'Dispute not found, or you do not have access to it.', 'wp-sell-services' ); ?></p>
			<a class="wpss-btn wpss-btn--secondary" href="<?php echo esc_url( $section_base_url ); ?>">
				<?php esc_html_e( 'Back to disputes', 'wp-sell-services' ); ?>
			</a>
		</div>
		<?php
		return;
	}

	$status_key = (string) $dispute->status;
	$timeline   = ( new DisputeWorkflowManager() )->get_timeline( (int) $dispute->id );

	// Fetched here rather than beside the thread below because the Reason block
	// needs to know whether the opening statement already has a home in the
	// conversation. Since 1.7.1 it is written to the messages table as a typed
	// opening_statement row; disputes opened before that carry the text only on
	// the dispute row, so the Reason block is still their one place to show it.
	$evidence_items  = $dispute_service->get_evidence( (int) $dispute->id );
	$has_opening_msg = false;
	foreach ( $evidence_items as $wpss_ev ) {
		if ( 'opening_statement' === (string) ( $wpss_ev['type'] ?? '' ) ) {
			$has_opening_msg = true;
			break;
		}
	}
	?>
	<div class="wpss-section wpss-section--disputes wpss-card wpss-disputes wpss-dispute-detail">
		<?php
		/*
		 * wpss-back-link is the existing primitive for this control, used by the
		 * order views. This link carried only wpss-dispute-detail__back, which no
		 * stylesheet defines, so it rendered as whatever the host theme said a
		 * bare anchor looks like - on BuddyX a 20px unstyled line that did not
		 * read as a control at all (Basecamp 10312821624).
		 */
		?>
		<p class="wpss-dispute-detail__back">
			<a class="wpss-back-link" href="<?php echo esc_url( $section_base_url ); ?>">&larr; <?php esc_html_e( 'All disputes', 'wp-sell-services' ); ?></a>
		</p>

		<div class="wpss-dispute-detail__head">
			<h2>
				<?php
				printf(
					/* translators: %s: order number */
					esc_html__( 'Dispute for order %s', 'wp-sell-services' ),
					esc_html( $dispute_order->order_number ?? ( '#' . (int) $dispute->order_id ) )
				);
				?>
			</h2>
			<span class="<?php echo esc_attr( wpss_status_class( $status_key ) ); ?>">
				<?php echo esc_html( $statuses[ $status_key ] ?? $status_key ); ?>
			</span>
		</div>

		<?php
		// The outcome. Both parties used to see only the "Resolved" badge -
		// no ruling, no amount, no note - and had to ask support what happened
		// to the money (Basecamp 10264294123). The row already carries all of
		// it since F7 made DisputeService the state machine.
		$wpss_is_vendor_party = (int) $dispute_order->vendor_id === $user_id;
		$wpss_resolution      = (string) ( $dispute->resolution_type ?? '' );
		$wpss_refund          = (float) ( $dispute->refund_amount ?? 0 );
		$wpss_currency        = (string) ( $dispute_order->currency ?? '' );
		// A full ruling stores the refund that moved (what was left); a ruling from before 2.1.0 stored none.
		if ( $wpss_refund <= 0 && in_array( $wpss_resolution, array( DisputeService::RESOLUTION_REFUND, DisputeService::RESOLUTION_FAVOR_BUYER ), true ) ) {
			$wpss_refund = (float) $dispute_order->total;
		}
		// An offline payment cannot be refunded by the gateway: the ruling parks
		// the amount on the order for the site owner to send by hand, and until
		// they clear it the buyer must not read that the money already arrived.
		$wpss_refund_pending = $wpss_refund > 0 && (float) wpss_get_order_provider()->get_item_meta( (int) $dispute_order->id, OrderWorkflowManager::REFUND_PENDING_META ) > 0;
		$wpss_outcome_copy   = '';
		if ( 'resolved' === $status_key ) {
			$wpss_is_partial = DisputeService::RESOLUTION_PARTIAL_REFUND === $wpss_resolution;
			if ( $wpss_refund > 0 && $wpss_is_partial ) {
				if ( $wpss_is_vendor_party ) {
					/* translators: %s: refunded amount */
					$wpss_outcome_copy = sprintf( __( '%s was refunded to the buyer. The rest of the order amount stays in your earnings.', 'wp-sell-services' ), wpss_format_price( $wpss_refund, $wpss_currency ) );
				} elseif ( $wpss_refund_pending ) {
					/* translators: %s: refunded amount */
					$wpss_outcome_copy = sprintf( __( '%s is being refunded to you. The refund is sent manually, outside the site, and is on its way.', 'wp-sell-services' ), wpss_format_price( $wpss_refund, $wpss_currency ) );
				} else {
					/* translators: %s: refunded amount */
					$wpss_outcome_copy = sprintf( __( '%s was refunded to you.', 'wp-sell-services' ), wpss_format_price( $wpss_refund, $wpss_currency ) );
				}
			} elseif ( $wpss_refund > 0 ) {
				// Named, not "the full order amount": after an earlier partial refund, only what was left went back.
				if ( $wpss_is_vendor_party ) {
					/* translators: %s: refunded amount */
					$wpss_outcome_copy = sprintf( __( '%s, everything left on the order, was refunded to the buyer. No earnings were released for this order.', 'wp-sell-services' ), wpss_format_price( $wpss_refund, $wpss_currency ) );
				} elseif ( $wpss_refund_pending ) {
					/* translators: %s: refunded amount */
					$wpss_outcome_copy = sprintf( __( '%s, everything left on the order, is being refunded to you. The refund is sent manually, outside the site, and is on its way.', 'wp-sell-services' ), wpss_format_price( $wpss_refund, $wpss_currency ) );
				} else {
					/* translators: %s: refunded amount */
					$wpss_outcome_copy = sprintf( __( '%s, everything left on the order, was refunded to you.', 'wp-sell-services' ), wpss_format_price( $wpss_refund, $wpss_currency ) );
				}
			} else {
				$wpss_outcome_copy = $wpss_is_vendor_party
					? __( 'The order was marked completed and your earnings were released as usual.', 'wp-sell-services' )
					: __( 'The order was marked completed. No refund was issued.', 'wp-sell-services' );
			}
		} elseif ( 'closed' === $status_key ) {
			$wpss_outcome_copy = __( 'This dispute was closed without a ruling and the order went back to where it was.', 'wp-sell-services' );
		}
		?>
		<?php if ( '' !== $wpss_outcome_copy ) : ?>
			<div class="wpss-dispute-detail__reason wpss-dispute-detail__outcome">
				<h3><?php esc_html_e( 'Outcome', 'wp-sell-services' ); ?></h3>
				<?php if ( '' !== $wpss_resolution ) : ?>
					<p class="wpss-dispute-detail__reason-label"><strong><?php echo esc_html( $dispute->get_resolution_label() ); ?></strong></p>
				<?php endif; ?>
				<p><?php echo esc_html( $wpss_outcome_copy ); ?></p>
				<?php if ( '' !== (string) $dispute->resolution_notes ) : ?>
					<p><?php echo esc_html( $dispute->resolution_notes ); ?></p>
				<?php endif; ?>
				<?php if ( $dispute->resolved_at ) : ?>
					<p class="wpss-text-muted">
						<?php
						printf(
							/* translators: %s: date the dispute was resolved */
							esc_html__( 'Resolved on %s', 'wp-sell-services' ),
							esc_html( wpss_date_label( $dispute->resolved_at->getTimestamp() ) )
						);
						?>
					</p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $dispute->reason ) || ! empty( $dispute->description ) ) : ?>
			<div class="wpss-dispute-detail__reason">
				<h3><?php esc_html_e( 'Reason', 'wp-sell-services' ); ?></h3>
				<?php if ( ! empty( $dispute->reason ) ) : ?>
					<p class="wpss-dispute-detail__reason-label"><strong><?php echo esc_html( $wpss_dispute_reasons[ $dispute->reason ] ?? $dispute->reason ); ?></strong></p>
				<?php endif; ?>
				<?php // Shown once. When the statement is in the conversation below, this block stays the category alone. ?>
				<?php if ( ! $has_opening_msg && ! empty( $dispute->description ) ) : ?>
					<p><?php echo esc_html( $dispute->description ); ?></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $timeline ) ) : ?>
			<div class="wpss-dispute-detail__timeline">
				<h3><?php esc_html_e( 'Activity', 'wp-sell-services' ); ?></h3>
				<ul class="wpss-dispute-timeline">
					<?php
					foreach ( $timeline as $entry ) :
						$entry_name  = ! empty( $entry['user_id'] ) ? wpss_get_member_display_name( (int) $entry['user_id'] ) : __( 'System', 'wp-sell-services' );
						$entry_when  = ! empty( $entry['created_at'] ) ? wpss_datetime_label( $entry['created_at'] ) : '';
						$entry_text  = (string) ( $entry['content'] ?? '' );
						$entry_class = 'wpss-dispute-timeline__item wpss-dispute-timeline__item--' . sanitize_html_class( (string) ( $entry['type'] ?? 'event' ) );
						?>
						<li class="<?php echo esc_attr( $entry_class ); ?>">
							<span class="wpss-dispute-timeline__meta">
								<strong><?php echo esc_html( $entry_name ); ?></strong>
								<?php if ( $entry_when ) : ?>
									<time><?php echo esc_html( $entry_when ); ?></time>
								<?php endif; ?>
							</span>
							<?php if ( '' !== $entry_text ) : ?>
								<span class="wpss-dispute-timeline__text"><?php echo esc_html( $entry_text ); ?></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>

		<?php
		wpss_get_template_part(
			'partials/dispute-thread',
			'',
			array(
				'wpss_dispute'     => $dispute,
				'wpss_evidence'    => $evidence_items,
				'wpss_viewer_id'   => $user_id,
				'wpss_customer_id' => (int) $dispute_order->customer_id,
				'wpss_vendor_id'   => (int) $dispute_order->vendor_id,
			)
		);
		?>

		<p class="wpss-dispute-detail__actions">
			<?php
			$view_order_url = add_query_arg(
				array(
					'section'  => 'orders',
					'order_id' => (int) $dispute->order_id,
				),
				$section_base_url
			);
			?>
			<a class="wpss-btn wpss-btn--secondary" href="<?php echo esc_url( $view_order_url ); ?>">
				<?php esc_html_e( 'View order', 'wp-sell-services' ); ?>
			</a>

			<?php
			/*
			 * Withdraw and Escalate. Both already existed as REST routes and
			 * workflow methods with nothing on the dashboard to reach them, so
			 * a member could neither take back a dispute they opened nor ask
			 * for a reviewer.
			 *
			 * The conditions mirror what the API enforces, so a control is only
			 * offered when the request behind it would actually be accepted:
			 * only the opener may withdraw (DisputeWorkflowManager::cancel()
			 * checks initiator_id), and the state machine allows closing from
			 * open, pending or escalated, and escalating from open or pending
			 * only.
			 */

			/*
			 * Ask the state machine, do not restate it.
			 *
			 * These two gates used to carry their own hardcoded status lists,
			 * which included 'pending'. No dispute is ever in 'pending' -
			 * DisputeService::STATUS_PENDING is the CONSTANT name and its value
			 * is 'pending_review'. So the moment the other party answered and
			 * the dispute moved to pending_review, both controls vanished,
			 * while DisputeWorkflowManager happily still accepted cancel and
			 * escalate from that state. The buttons disappeared exactly when
			 * they were most needed.
			 *
			 * cancel() and escalate() both decide through can_transition(), so
			 * asking the same question here means the UI cannot drift from the
			 * API again, whatever statuses are added later.
			 */
			$wpss_dispute_service = new \WPSellServices\Services\DisputeService();
			$wpss_is_opener       = (int) $dispute->initiator_id === $user_id;
			$wpss_can_cancel      = $wpss_is_opener
				&& $wpss_dispute_service->can_transition( $status_key, \WPSellServices\Services\DisputeService::STATUS_CLOSED );
			$wpss_can_escalate    = $wpss_dispute_service->can_transition( $status_key, \WPSellServices\Services\DisputeService::STATUS_ESCALATED );
			?>

			<?php if ( $wpss_can_escalate ) : ?>
				<button type="button" class="wpss-btn wpss-btn--secondary wpss-dispute-escalate" data-dispute-id="<?php echo esc_attr( (string) (int) $dispute->id ); ?>">
					<i data-lucide="life-buoy" class="wpss-icon" aria-hidden="true"></i>
					<?php esc_html_e( 'Ask for a reviewer', 'wp-sell-services' ); ?>
				</button>
			<?php endif; ?>

			<?php if ( $wpss_can_cancel ) : ?>
				<button type="button" class="wpss-btn wpss-btn--ghost wpss-dispute-cancel" data-dispute-id="<?php echo esc_attr( (string) (int) $dispute->id ); ?>">
					<?php esc_html_e( 'Withdraw dispute', 'wp-sell-services' ); ?>
				</button>
			<?php endif; ?>
		</p>

		<?php if ( $wpss_can_escalate || $wpss_can_cancel ) : ?>
			<p class="wpss-dispute-detail__actions-hint">
				<?php if ( $wpss_can_escalate && $wpss_can_cancel ) : ?>
					<?php esc_html_e( 'Asking for a reviewer brings a site administrator in to decide. Withdrawing closes the dispute and returns the order to where it was, with no refund and no decision recorded.', 'wp-sell-services' ); ?>
				<?php elseif ( $wpss_can_escalate ) : ?>
					<?php esc_html_e( 'Asking for a reviewer brings a site administrator in to decide.', 'wp-sell-services' ); ?>
				<?php else : ?>
					<?php esc_html_e( 'Withdrawing closes the dispute and returns the order to where it was, with no refund and no decision recorded.', 'wp-sell-services' ); ?>
				<?php endif; ?>
			</p>
		<?php endif; ?>
	</div>
	<?php
	return;
}

/**
 * List view — every dispute the current user is a party to.
 */
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter and pagination params.
$disputes_page  = isset( $_GET['disputes_page'] ) ? max( 1, absint( $_GET['disputes_page'] ) ) : 1;
$disputes_group = isset( $_GET['disputes_status'] ) ? sanitize_key( wp_unslash( $_GET['disputes_status'] ) ) : 'all';
// phpcs:enable WordPress.Security.NonceVerification.Recommended
$disputes_per  = 20;
$status_counts = $dispute_service->count_by_user_grouped( $user_id );
$status_groups = wpss_status_filter_groups( $status_counts, $statuses );
if ( ! isset( $status_groups[ $disputes_group ] ) ) {
	$disputes_group = 'all';
}
$disputes_status = 'all' === $disputes_group ? '' : $disputes_group;
$disputes_total  = '' === $disputes_status ? array_sum( $status_counts ) : (int) ( $status_counts[ $disputes_status ] ?? 0 );
$disputes_pages  = max( 1, (int) ceil( $disputes_total / $disputes_per ) ); // not-money: a page count
$disputes        = $dispute_service->get_by_user(
	$user_id,
	array(
		'status' => $disputes_status,
		'limit'  => $disputes_per,
		'offset' => ( $disputes_page - 1 ) * $disputes_per,
	)
);
?>
<div class="wpss-section wpss-section--disputes wpss-card wpss-disputes">
	<?php
	// No <h2>Disputes</h2> here. The dashboard shell already renders the
	// section title in its header; this was the ONLY section of the fourteen
	// that also printed its own, so the page showed "Disputes" twice. (It was
	// hidden until now because the title map was missing 'disputes', so the
	// header said "Dashboard" and this looked like the real title.)
	?>

	<?php
	if ( array_sum( $status_counts ) > 0 ) {
		$filter_prefix = 'disputes';
		$filter_group  = $disputes_group;
		$filter_label  = __( 'Filter disputes by status.', 'wp-sell-services' );
		$show_search   = false;
		wpss_get_template( 'dashboard/partials/order-filters.php', compact( 'filter_prefix', 'status_groups', 'status_counts', 'filter_group', 'filter_label', 'show_search' ) );
	}
	?>

	<?php if ( empty( $disputes ) ) : ?>
		<div class="wpss-dashboard__empty">
			<p><?php esc_html_e( 'You have no disputes. Disputes you open on an order will appear here.', 'wp-sell-services' ); ?></p>
		</div>
	<?php else : ?>
		<table class="wpss-disputes-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Order', 'wp-sell-services' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Reason', 'wp-sell-services' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Opened', 'wp-sell-services' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'wp-sell-services' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $disputes as $dispute ) :
					$status_key   = (string) $dispute->status;
					$order_number = $dispute->order_id ? ( '#' . (int) $dispute->order_id ) : '';
					$order_row    = wpss_get_order( (int) $dispute->order_id );
					if ( $order_row && ! empty( $order_row->order_number ) ) {
						$order_number = $order_row->order_number;
					}
					$detail_url = add_query_arg( 'dispute', (int) $dispute->id, $section_base_url );
					// $dispute is a hydrated Dispute model, so created_at is a
					// DateTimeImmutable - mysql2date() takes a STRING and fataled
					// with "date_create(): Argument #1 must be of type string",
					// white-screening this whole section. Same accessor the admin
					// order screen uses.
					$opened = $dispute->created_at
						? wpss_date_label( $dispute->created_at->getTimestamp() )
						: '';
					?>
					<?php
					// data-title feeds the stacked mobile layout: under 782px the
					// stylesheet hides <thead> and renders `content: attr(data-title)`
					// as each cell's label. Without it the labels were empty and
					// `justify-content: space-between` pushed every value hard right
					// against a blank gutter. Nobody had seen it, because this whole
					// section 500'd before the date fix above.
					?>
					<tr>
						<td data-title="<?php esc_attr_e( 'Order', 'wp-sell-services' ); ?>"><?php echo esc_html( $order_number ); ?></td>
						<?php $wpss_reason_key = (string) ( $dispute->reason ?? '' ); ?>
						<td data-title="<?php esc_attr_e( 'Reason', 'wp-sell-services' ); ?>"><?php echo esc_html( $wpss_dispute_reasons[ $wpss_reason_key ] ?? $wpss_reason_key ); ?></td>
						<td data-title="<?php esc_attr_e( 'Status', 'wp-sell-services' ); ?>">
							<span class="<?php echo esc_attr( wpss_status_class( $status_key ) ); ?>">
								<?php echo esc_html( $statuses[ $status_key ] ?? $status_key ); ?>
							</span>
						</td>
						<td data-title="<?php esc_attr_e( 'Opened', 'wp-sell-services' ); ?>"><?php echo esc_html( $opened ); ?></td>
						<td>
							<?php // Same outline View as the order and sales lists: one action, one look. ?>
							<a class="wpss-btn wpss-btn--outline wpss-btn--sm" href="<?php echo esc_url( $detail_url ); ?>">
								<?php esc_html_e( 'View', 'wp-sell-services' ); ?>
							</a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $disputes_pages > 1 ) : ?>
			<nav class="wpss-pagination" aria-label="<?php esc_attr_e( 'Dispute pages', 'wp-sell-services' ); ?>">
				<?php
				$disputes_page_url = static function ( int $page ): string {
					return $page > 1 ? add_query_arg( 'disputes_page', $page ) : remove_query_arg( 'disputes_page' );
				};
	?>
				<?php if ( $disputes_page > 1 ) : ?>
					<a href="<?php echo esc_url( $disputes_page_url( $disputes_page - 1 ) ); ?>" class="wpss-pagination__link wpss-pagination__link--prev">
						<i data-lucide="chevron-left" class="wpss-icon" aria-hidden="true"></i>
						<?php esc_html_e( 'Previous', 'wp-sell-services' ); ?>
					</a>
				<?php endif; ?>
				<span class="wpss-pagination__current">
					<?php
					printf(
						/* translators: 1: current page, 2: total pages */
						esc_html__( 'Page %1$d of %2$d', 'wp-sell-services' ),
						(int) $disputes_page,
						(int) $disputes_pages
					);
					?>
				</span>
				<?php if ( $disputes_page < $disputes_pages ) : ?>
					<a href="<?php echo esc_url( $disputes_page_url( $disputes_page + 1 ) ); ?>" class="wpss-pagination__link wpss-pagination__link--next">
						<?php esc_html_e( 'Next', 'wp-sell-services' ); ?>
						<i data-lucide="chevron-right" class="wpss-icon" aria-hidden="true"></i>
					</a>
				<?php endif; ?>
			</nav>
		<?php endif; ?>
	<?php endif; ?>
</div>
