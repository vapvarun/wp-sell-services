<?php
/**
 * Tip Order View
 *
 * Rendered when the current order in the dashboard context has
 * platform='tip'. Tips are payment records, not service-delivery orders,
 * so they skip requirements/messaging/delivery panels and show a simple
 * receipt card tailored to the viewer (buyer or vendor).
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/order/tip-view.php
 *
 * @package WPSellServices\Templates
 * @since   1.1.0
 * @version 2.1.1
 *
 * @var \WPSellServices\Models\ServiceOrder $current_order The tip order row.
 * @var int                                 $user_id       Current user ID.
 */

defined( 'ABSPATH' ) || exit;

$is_buyer   = (int) $current_order->customer_id === $user_id;
$is_vendor  = (int) $current_order->vendor_id === $user_id;
$is_paid    = 'completed' === $current_order->status;
// A refunded or cancelled tip was paid: say what happened to the money, not that the payment failed.
$wpss_refund = wpss_get_order_refund_notice( $current_order );
$awaiting   = wpss_order_awaits_payment_confirmation( $current_order );
$currency   = $current_order->currency ?: wpss_get_currency();
$gross      = (float) $current_order->total;
$net_vendor = (float) ( $current_order->vendor_earnings ?? $gross );
$platform_f = (float) ( $current_order->platform_fee ?? 0 );
$parent_id  = (int) ( $current_order->platform_order_id ?? 0 );
$parent_url = $parent_id ? wpss_get_order_url( $parent_id ) : '';
$note       = $current_order->vendor_notes ?? '';

// Tipping is off, but the link still resolves. Falling through to the full
// order view would present a tip as a service order, and a blank page is a
// dead end - so say the record is not available and point at the order it
// belongs to.
if ( ! wpss_tipping_enabled() ) {
	?>
	<div class="wpss-empty-state">
		<p><?php esc_html_e( 'This item is not available.', 'wp-sell-services' ); ?></p>
		<?php if ( $parent_url ) : ?>
			<a href="<?php echo esc_url( $parent_url ); ?>" class="wpss-btn wpss-btn--primary">
				<?php esc_html_e( 'View the order', 'wp-sell-services' ); ?>
			</a>
		<?php endif; ?>
	</div>
	<?php
	return;
}

$counterparty_id = $is_buyer ? (int) $current_order->vendor_id : (int) $current_order->customer_id;
$counterparty    = get_userdata( $counterparty_id );

$format = static function ( float $amount ) use ( $currency ): string {
	return wpss_format_price( $amount, $currency );
};

/**
 * Fires before the tip sub-order view content.
 *
 * @since 1.1.0
 *
 * @param \WPSellServices\Models\ServiceOrder $current_order The tip order row.
 */
do_action( 'wpss_before_tip_view', $current_order );
?>

<div class="wpss-tip-view">
	<?php
	// CB6 (the 1.1 order-flow audit): top-of-page breadcrumb gives immediate
	// context that this is a sub-order tied to a parent service order.
	// Complements the existing "View original order" button at the bottom.
	if ( $parent_id ) :
		$parent_order = \WPSellServices\Models\ServiceOrder::find( $parent_id );
		if ( $parent_order ) :
			?>
			<div class="wpss-suborder-crumb">
				<i data-lucide="corner-down-right" class="wpss-icon" aria-hidden="true"></i>
				<?php
				printf(
					/* translators: %s: parent order number link */
					esc_html__( 'Tip on order %s', 'wp-sell-services' ),
					'<a href="' . esc_url( $parent_url ) . '">#' . esc_html( $parent_order->order_number ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL + label escaped above.
				);
				?>
			</div>
			<?php
		endif;
	endif;
	?>
	<div class="wpss-tip-view__card">
		<div class="wpss-tip-view__icon" aria-hidden="true">
			<i data-lucide="heart" class="wpss-icon wpss-icon--lg"></i>
		</div>

		<h2 class="wpss-tip-view__title">
			<?php
			if ( ! $is_paid && '' !== $wpss_refund['label'] ) {
				echo esc_html( $wpss_refund['label'] );
			} elseif ( $is_vendor ) {
				echo esc_html( $is_paid ? __( 'Tip received', 'wp-sell-services' ) : ( $awaiting ? __( 'Tip pending, payment awaiting confirmation', 'wp-sell-services' ) : __( "Tip pending, buyer hasn't paid yet", 'wp-sell-services' ) ) );
			} elseif ( $is_buyer ) {
				echo esc_html( $is_paid ? __( 'Tip sent', 'wp-sell-services' ) : ( $awaiting ? __( 'Tip sent, payment awaiting confirmation', 'wp-sell-services' ) : __( "Tip not sent yet, payment didn't complete", 'wp-sell-services' ) ) );
			} else {
				echo esc_html__( 'Tip', 'wp-sell-services' );
			}
			?>
		</h2>

		<p class="wpss-tip-view__amount">
			<?php
			if ( $is_vendor && $is_paid ) {
				// Vendor sees net credited (after commission split).
				echo esc_html( $format( $net_vendor ) );
			} else {
				// Buyer (or pending state) sees the gross they paid / will pay.
				echo esc_html( $format( $gross ) );
			}
			?>
		</p>

		<dl class="wpss-tip-view__meta">
			<?php if ( $counterparty ) : ?>
				<div>
					<dt><?php echo esc_html( $is_vendor ? __( 'From', 'wp-sell-services' ) : __( 'To', 'wp-sell-services' ) ); ?></dt>
					<dd><?php echo esc_html( $counterparty->display_name ); ?></dd>
				</div>
			<?php endif; ?>

			<div>
				<dt><?php esc_html_e( 'Tip order #', 'wp-sell-services' ); ?></dt>
				<dd><?php echo esc_html( $current_order->order_number ); ?></dd>
			</div>

			<?php if ( '' !== $wpss_refund['label'] ) : ?>
				<div>
					<dt><?php echo esc_html( $wpss_refund['label'] ); ?></dt>
					<dd><?php echo esc_html( $wpss_refund['amount'] ); ?></dd>
				</div>
			<?php endif; ?>

			<?php if ( $is_vendor && $is_paid && $platform_f > 0 ) : ?>
				<div>
					<dt><?php esc_html_e( 'Gross tip', 'wp-sell-services' ); ?></dt>
					<dd><?php echo esc_html( $format( $gross ) ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'Platform fee', 'wp-sell-services' ); ?></dt>
					<dd>&minus;<?php echo esc_html( $format( $platform_f ) ); ?></dd>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $note ) ) : ?>
				<div class="wpss-tip-view__message">
					<dt><?php esc_html_e( 'Message', 'wp-sell-services' ); ?></dt>
					<dd><?php echo esc_html( $note ); ?></dd>
				</div>
			<?php endif; ?>
		</dl>

		<?php if ( $is_buyer && $awaiting ) : ?>
			<?php do_action( 'wpss_order_view_details', $current_order ); ?>
		<?php endif; ?>

		<?php if ( $parent_url ) : ?>
			<a href="<?php echo esc_url( $parent_url ); ?>" class="wpss-btn wpss-btn--primary wpss-tip-view__back">
				<?php esc_html_e( 'View original order', 'wp-sell-services' ); ?>
			</a>
		<?php endif; ?>
	</div>
</div>

<?php
/**
 * Fires after the tip sub-order view content.
 *
 * @since 1.1.0
 *
 * @param \WPSellServices\Models\ServiceOrder $current_order The tip order row.
 */
do_action( 'wpss_after_tip_view', $current_order );
