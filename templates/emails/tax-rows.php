<?php
/**
 * Email rows for an order's tax: one per tax ("GST (5%)", "PST (7%)"), or a zero row saying why none was
 * charged (reverse charge with the buyer's VAT number, tax exempt). Drawn before the Total by the order emails.
 *
 * Override: {theme}/wp-sell-services/emails/tax-rows.php
 *
 * @package WPSellServices\Templates\Emails
 * @since   2.1.0
 * @version 2.1.0
 *
 * @var object $wpss_order The order.
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $wpss_order ) ) {
	return;
}

foreach ( wpss_order_tax_rows( $wpss_order ) as $wpss_tax_row ) :
	?>
	<tr>
		<th style="padding: 12px; text-align: left; border-bottom: 1px solid #e5e5e5; font-weight: 600;"><?php echo esc_html( $wpss_tax_row['label'] ); ?></th>
		<td style="padding: 12px; border-bottom: 1px solid #e5e5e5;">
			<?php echo wp_kses_post( wpss_format_price( $wpss_tax_row['amount'], (string) $wpss_order->currency ) ); ?>
			<?php if ( '' !== $wpss_tax_row['note'] ) : ?>
				<br><span style="font-size: 13px; color: #6b7280;"><?php echo esc_html( $wpss_tax_row['note'] ); ?></span>
			<?php endif; ?>
		</td>
	</tr>
	<?php
endforeach;
