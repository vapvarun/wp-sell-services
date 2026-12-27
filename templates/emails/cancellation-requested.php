<?php
/**
 * Cancellation Requested Email (HTML)
 *
 * Sent to the vendor when a buyer requests order cancellation.
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/emails/cancellation-requested.php
 *
 * @package WPSellServices\Templates\Emails
 * @since   1.3.0
 * @version 2.1.1
 *
 * @var WPSellServices\Models\ServiceOrder $order Service order object.
 * @var WP_User $recipient     Recipient user object (vendor).
 * @var string  $email_heading Email heading.
 * @var string  $base_color    Brand color.
 * @var string  $buyer_name    Buyer display name.
 * @var string  $reason        Cancellation reason label.
 * @var string  $note          Optional additional note from buyer.
 * @var string  $deadline      Response deadline (formatted date).
 * @var WC_Email|null $email   WC Email object (when using WooCommerce).
 */

defined( 'ABSPATH' ) || exit;

// WooCommerce compatibility.
if ( isset( $email ) && function_exists( 'WC' ) ) {
	do_action( 'woocommerce_email_header', $email_heading, $email );
}

$base_color = $base_color ?? '#4f46e5';
$buyer_name = $buyer_name ?? __( 'The buyer', 'wp-sell-services' );

// The side that did not ask is the one that answers; the other only follows the order.
$wpss_must_answer = ! empty( $requested_by_vendor ) === ! empty( $is_customer );

/**
 * Fires before the email content for the cancellation requested email.
 *
 * @since 1.3.0
 *
 * @param WPSellServices\Models\ServiceOrder $order Service order object.
 * @param WP_User                            $recipient Recipient user object.
 */
do_action( 'wpss_email_content_before', 'cancellation_requested', $order, $recipient );
?>

<p style="margin: 0 0 16px 0; font-size: 16px; color: #3c3c3c; line-height: 1.6;">
	<?php
	printf(
		/* translators: %s: recipient name */
		esc_html__( 'Hi %s,', 'wp-sell-services' ),
		esc_html( wpss_get_member_display_name( (int) ( $recipient->ID ?? 0 ), __( 'there', 'wp-sell-services' ) ) )
	);
	?>
</p>

<p style="margin: 0 0 20px 0; font-size: 16px; color: #3c3c3c; line-height: 1.6;">
	<?php if ( ! empty( $requested_by_vendor ) ) : ?>
		<?php
		if ( ! empty( $is_customer ) ) {
			printf(
				/* translators: %s: vendor name */
				esc_html__( '%s has asked to cancel the following order. You decide: accept to cancel and refund it, or decline to continue the work.', 'wp-sell-services' ),
				'<strong>' . esc_html( $vendor_name ?? '' ) . '</strong>'
			);
		} else {
			esc_html_e( 'Your request to cancel the following order has been sent to the buyer. The order stays as it is until they answer.', 'wp-sell-services' );
		}
		?>
	<?php elseif ( ! empty( $is_customer ) ) : ?>
		<?php esc_html_e( 'Your cancellation request has been submitted for the following order. The vendor has 48 hours to respond.', 'wp-sell-services' ); ?>
	<?php else : ?>
		<?php
		printf(
			/* translators: %s: buyer name */
			esc_html__( '%s has requested to cancel the following order. Please review and respond within 48 hours.', 'wp-sell-services' ),
			'<strong>' . esc_html( $buyer_name ) . '</strong>'
		);
		?>
	<?php endif; ?>
</p>

<h2 style="margin: 0 0 20px 0; font-size: 20px; color: #3c3c3c;">
	<?php /* translators: %s: order number. */ printf( esc_html__( 'Order #%s', 'wp-sell-services' ), esc_html( $order->order_number ) ); ?>
</h2>

<table style="width: 100%; border-collapse: collapse; margin-bottom: 20px; background-color: #f9f9f9; border-radius: 4px;">
	<tbody>
		<tr>
			<th style="padding: 12px; text-align: left; border-bottom: 1px solid #e5e5e5; width: 35%; font-weight: 600;"><?php esc_html_e( 'Service', 'wp-sell-services' ); ?></th>
			<td style="padding: 12px; border-bottom: 1px solid #e5e5e5;"><?php echo esc_html( wpss_get_order_title( $order ) ); ?></td>
		</tr>
		<tr>
			<th style="padding: 12px; text-align: left; border-bottom: 1px solid #e5e5e5; font-weight: 600;"><?php esc_html_e( 'Order total', 'wp-sell-services' ); ?></th>
			<td style="padding: 12px; border-bottom: 1px solid #e5e5e5;"><?php echo esc_html( wpss_format_price( wpss_get_order_worth( $order ), $order->currency ) ); ?></td>
		</tr>
		<tr>
			<th style="padding: 12px; text-align: left; font-weight: 600;"><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></th>
			<td style="padding: 12px; font-weight: 600; color: #f59e0b;"><?php esc_html_e( 'Cancellation requested', 'wp-sell-services' ); ?></td>
		</tr>
	</tbody>
</table>

<div style="background: #fff8e1; padding: 16px; border-radius: 4px; margin: 20px 0; border-left: 4px solid #f59e0b;">
	<strong style="color: #92400e;"><?php esc_html_e( 'Cancellation reason:', 'wp-sell-services' ); ?></strong>
	<p style="margin: 8px 0 0; color: #92400e;"><?php echo esc_html( $reason ); ?></p>
	<?php if ( ! empty( $note ) ) : ?>
		<p style="margin: 8px 0 0; color: #92400e;">
			<strong><?php esc_html_e( 'Additional details:', 'wp-sell-services' ); ?></strong>
			<?php echo esc_html( $note ); ?>
		</p>
	<?php endif; ?>
</div>

<?php if ( empty( $requested_by_vendor ) ) : ?>
<div style="background: #fef2f2; padding: 16px; border-radius: 4px; margin: 20px 0; border-left: 4px solid #ef4444;">
	<p style="margin: 0; color: #991b1b; font-weight: 600;">
		<?php
		printf(
			/* translators: %s: response deadline */
			$wpss_must_answer ? esc_html__( 'You have until %s to respond.', 'wp-sell-services' ) : esc_html__( 'The vendor has until %s to respond.', 'wp-sell-services' ),
			esc_html( $deadline )
		);
		?>
	</p>
	<p style="margin: 8px 0 0; color: #991b1b; font-size: 14px;">
		<?php $wpss_must_answer ? esc_html_e( 'If you do not respond, the order will be automatically cancelled.', 'wp-sell-services' ) : esc_html_e( 'If they do not respond, the order will be automatically cancelled.', 'wp-sell-services' ); ?>
	</p>
</div>
<?php endif; ?>

<?php if ( $wpss_must_answer ) : ?>
<p style="margin: 0 0 10px 0; font-size: 16px; color: #3c3c3c; line-height: 1.6;">
	<?php esc_html_e( 'You can:', 'wp-sell-services' ); ?>
</p>
<ul style="margin: 0 0 20px 0; padding-left: 20px; color: #3c3c3c; line-height: 1.8;">
	<li><strong><?php esc_html_e( 'Accept cancellation', 'wp-sell-services' ); ?></strong> &mdash; <?php esc_html_e( 'the order will be cancelled and a refund may be initiated.', 'wp-sell-services' ); ?></li>
	<?php if ( ! empty( $requested_by_vendor ) ) : ?>
		<li><strong><?php esc_html_e( 'Decline cancellation', 'wp-sell-services' ); ?></strong> &mdash; <?php esc_html_e( 'the work continues.', 'wp-sell-services' ); ?></li>
	<?php else : ?>
		<li><strong><?php esc_html_e( 'Dispute cancellation', 'wp-sell-services' ); ?></strong> &mdash; <?php esc_html_e( 'the case will be escalated to admin mediation.', 'wp-sell-services' ); ?></li>
	<?php endif; ?>
</ul>
<?php endif; ?>

<p style="text-align: center; margin: 30px 0;">
	<?php
	$button_url  = apply_filters( 'wpss_email_button_url', wpss_get_order_url( $order->id ), 'cancellation_requested', $order );
	$button_text = apply_filters( 'wpss_email_button_text', $wpss_must_answer ? __( 'Respond to request', 'wp-sell-services' ) : __( 'View order', 'wp-sell-services' ), 'cancellation_requested' );
	?>
	<a href="<?php echo esc_url( $button_url ); ?>" style="display: inline-block; background-color: <?php echo esc_attr( $base_color ); ?>; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 4px; font-weight: 600;">
		<?php echo esc_html( $button_text ); ?>
	</a>
</p>

<?php
/**
 * Fires after the email content for the cancellation requested email.
 *
 * @since 1.3.0
 *
 * @param WPSellServices\Models\ServiceOrder $order Service order object.
 * @param WP_User                            $recipient Recipient user object.
 */
do_action( 'wpss_email_content_after', 'cancellation_requested', $order, $recipient );

// WooCommerce compatibility.
if ( isset( $email ) && function_exists( 'WC' ) ) {
	do_action( 'woocommerce_email_footer', $email );
}
