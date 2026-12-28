<?php
/**
 * Extension Order View
 *
 * Rendered when the current order in the dashboard context has
 * platform='extension'. Extensions are payment records on top of an
 * existing service order, not standalone service deliveries, so they
 * skip the requirements/messaging/delivery panels and show a receipt
 * card tailored to the viewer (buyer or vendor) with the extra days
 * + amount spelled out.
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/order/extension-view.php
 *
 * @package WPSellServices\Templates
 * @since   1.1.0
 * @version 2.1.1
 *
 * @var \WPSellServices\Models\ServiceOrder $current_order Extension sub-order row.
 * @var int                                 $user_id       Current user ID.
 */

defined( 'ABSPATH' ) || exit;

$is_buyer  = (int) $current_order->customer_id === $user_id;
$is_vendor = (int) $current_order->vendor_id === $user_id;
$is_paid   = 'completed' === $current_order->status;
// A refunded or cancelled extra was paid for: say what happened to the money, not "Quote declined".
$wpss_refund = wpss_get_order_refund_notice( $current_order );
// Same split as the milestone view: pending_payment means "not paid yet" OR
// "offline instruction submitted, waiting on the owner". Showing the second as
// the first hands the buyer back the button they just used (Basecamp
// 10305169436).
$awaiting_confirmation = wpss_order_awaits_payment_confirmation( $current_order );
$is_pending            = 'pending_payment' === $current_order->status && ! $awaiting_confirmation;
$currency              = $current_order->currency ?: wpss_get_currency();
$gross                 = (float) $current_order->total;
$net_vendor            = (float) ( $current_order->vendor_earnings ?? $gross );
$platform_f            = (float) ( $current_order->platform_fee ?? 0 );
$parent_id             = (int) ( $current_order->platform_order_id ?? 0 );
$parent_url            = $parent_id ? wpss_get_order_url( $parent_id ) : '';
// Resolved through the seam, never rebuilt inline: ?pay_order=N is a real
// payment page only on the standalone rail. On WooCommerce it lands on the
// store cart and bounces the buyer away, so this button was dead on every
// Woo site. wpss_get_pay_order_url() returns an order-pay URL there instead.
// An extension on hold (its order is not active) cannot be paid: no pay
// button, the reason instead. Same rule the pay page applies.
$pay_refusal = wpss_get_order_payment_refusal( $current_order );
$pay_url     = '' === $pay_refusal ? wpss_get_pay_order_url( (int) $current_order->id, $current_order ) : '';

// Extension metadata lives on the sub-order's `meta` JSON plus the linked
// wpss_extension_requests row. Prefer the JSON for extra_days and reason
// since it is written atomically with the sub-order.
$meta       = $current_order->meta ?? '';
$meta       = is_string( $meta ) ? json_decode( $meta, true ) : ( is_array( $meta ) ? $meta : array() );
$extra_days = (int) ( $meta['extra_days'] ?? 0 );
$reason     = (string) ( $meta['reason'] ?? ( $current_order->vendor_notes ?? '' ) );

$counterparty_id = $is_buyer ? (int) $current_order->vendor_id : (int) $current_order->customer_id;
$counterparty    = get_userdata( $counterparty_id );

$format = static function ( float $amount ) use ( $currency ): string {
	return wpss_format_price( $amount, $currency );
};

/**
 * Fires before the extension sub-order view content.
 *
 * @since 1.1.0
 *
 * @param \WPSellServices\Models\ServiceOrder $current_order Extension sub-order row.
 */
do_action( 'wpss_before_extension_view', $current_order );
?>

<div class="wpss-tip-view wpss-extension-view">
	<?php
	// CB6 (the 1.1 order-flow audit): top breadcrumb to parent service order.
	if ( $parent_id ) :
		$parent_order = \WPSellServices\Models\ServiceOrder::find( $parent_id );
		if ( $parent_order ) :
			?>
			<div class="wpss-suborder-crumb">
				<i data-lucide="corner-down-right" class="wpss-icon" aria-hidden="true"></i>
				<?php
				printf(
					/* translators: %s: parent order number link */
					esc_html__( 'Extension on order %s', 'wp-sell-services' ),
					'<a href="' . esc_url( $parent_url ) . '">#' . esc_html( $parent_order->order_number ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL + label escaped above.
				);
				?>
			</div>
			<?php
		endif;
	endif;
	?>
	<div class="wpss-tip-view__card">
		<div class="wpss-tip-view__icon wpss-extension-view__icon" aria-hidden="true">
			<i data-lucide="clock-alert" class="wpss-icon wpss-icon--lg"></i>
		</div>

		<h2 class="wpss-tip-view__title">
			<?php
			if ( ! $is_paid && '' !== $wpss_refund['label'] ) {
				echo esc_html( $wpss_refund['label'] );
			} elseif ( $is_vendor ) {
				if ( $is_paid ) {
					esc_html_e( 'Extra work paid', 'wp-sell-services' );
				} elseif ( $is_pending ) {
					esc_html_e( 'Quote sent, awaiting buyer payment', 'wp-sell-services' );
				} elseif ( $awaiting_confirmation ) {
					esc_html_e( 'Payment submitted, awaiting your confirmation', 'wp-sell-services' );
				} else {
					esc_html_e( 'Quote declined', 'wp-sell-services' );
				}
			} elseif ( $is_buyer ) {
				if ( $is_paid ) {
					esc_html_e( 'Extra work paid', 'wp-sell-services' );
				} elseif ( $is_pending ) {
					esc_html_e( 'Quote from vendor', 'wp-sell-services' );
				} elseif ( $awaiting_confirmation ) {
					esc_html_e( 'Payment submitted, awaiting confirmation', 'wp-sell-services' );
				} else {
					esc_html_e( 'Quote declined', 'wp-sell-services' );
				}
			} else {
				esc_html_e( 'Extension', 'wp-sell-services' );
			}
			?>
		</h2>

		<p class="wpss-tip-view__amount">
			<?php
			if ( $is_vendor && $is_paid ) {
				echo esc_html( $format( $net_vendor ) );
			} else {
				echo esc_html( $format( $gross ) );
			}
			?>
		</p>

		<?php // An extra that ended without being paid never moved the delivery date. ?>
		<?php if ( $extra_days > 0 && ( 'cancelled' !== $current_order->status || in_array( $current_order->payment_status, array( 'paid', 'refunded' ), true ) ) ) : ?>
			<p class="wpss-extension-view__days">
				<?php
				printf(
					/* translators: %d: extra days */
					esc_html( _n( '+%d day added to delivery', '+%d days added to delivery', $extra_days, 'wp-sell-services' ) ),
					absint( $extra_days )
				);
				?>
			</p>
		<?php endif; ?>

		<dl class="wpss-tip-view__meta">
			<?php if ( $counterparty ) : ?>
				<div>
					<dt><?php echo esc_html( $is_vendor ? __( 'From', 'wp-sell-services' ) : __( 'Vendor', 'wp-sell-services' ) ); ?></dt>
					<dd><?php echo esc_html( $counterparty->display_name ); ?></dd>
				</div>
			<?php endif; ?>

			<div>
				<dt><?php esc_html_e( 'Extension order #', 'wp-sell-services' ); ?></dt>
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
					<dt><?php esc_html_e( 'Buyer paid', 'wp-sell-services' ); ?></dt>
					<dd><?php echo esc_html( $format( $gross ) ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'Platform fee', 'wp-sell-services' ); ?></dt>
					<dd>&minus;<?php echo esc_html( $format( $platform_f ) ); ?></dd>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $reason ) ) : ?>
				<div class="wpss-tip-view__message">
					<dt><?php esc_html_e( 'Reason', 'wp-sell-services' ); ?></dt>
					<dd><?php echo esc_html( $reason ); ?></dd>
				</div>
			<?php endif; ?>
		</dl>

		<div class="wpss-tip-view__actions">
			<?php if ( $is_buyer && $is_pending && '' !== $pay_refusal ) : ?>
				<p class="wpss-alert wpss-alert-info"><?php echo esc_html( $pay_refusal ); ?></p>
			<?php endif; ?>
			<?php if ( $is_buyer && $is_pending && '' !== $pay_url ) : ?>
				<a href="<?php echo esc_url( $pay_url ); ?>" class="wpss-btn wpss-btn--primary">
					<?php
					printf(
						/* translators: %s: amount */
						esc_html__( 'Accept & pay %s', 'wp-sell-services' ),
						esc_html( $format( $gross ) )
					);
					?>
				</a>
			<?php endif; ?>
			<?php
			$extension_request = $is_buyer && $is_pending ? ( new \WPSellServices\Services\ExtensionOrderService() )->get_request_by_pay_order( (int) $current_order->id ) : null;
			if ( $extension_request ) :
				?>
				<button type="button" class="wpss-btn wpss-btn--secondary wpss-extension-decline-btn"
					data-request="<?php echo esc_attr( (int) $extension_request->id ); ?>"
					data-order="<?php echo esc_attr( (int) $current_order->id ); ?>"
					data-parent="<?php echo esc_attr( $parent_id ); ?>">
					<?php esc_html_e( 'Decline', 'wp-sell-services' ); ?>
				</button>
			<?php endif; ?>

			<?php // Waiting on the owner to confirm: the notice, bank instructions and proof upload hang off wpss_order_view_details (as on the milestone page); paying another way stays reachable. ?>
			<?php if ( $is_buyer && $awaiting_confirmation ) : ?>
				<?php do_action( 'wpss_order_view_details', $current_order ); ?>
				<?php $wpss_other_pay_url = wpss_get_other_payment_url( $current_order ); ?>
				<?php if ( '' !== $wpss_other_pay_url ) : ?>
					<a href="<?php echo esc_url( $wpss_other_pay_url ); ?>" class="wpss-btn wpss-btn--ghost">
						<?php esc_html_e( 'Pay by another method', 'wp-sell-services' ); ?>
					</a>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( $parent_url ) : ?>
				<a href="<?php echo esc_url( $parent_url ); ?>" class="wpss-btn wpss-btn--outline">
					<?php esc_html_e( 'View original order', 'wp-sell-services' ); ?>
				</a>
			<?php endif; ?>
		</div>
	</div>
</div>

<?php
/**
 * Fires after the extension sub-order view content.
 *
 * @since 1.1.0
 *
 * @param \WPSellServices\Models\ServiceOrder $current_order Extension sub-order row.
 */
do_action( 'wpss_after_extension_view', $current_order );
