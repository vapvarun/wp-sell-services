<?php
/**
 * Email rows for an order's tax: one per tax ("GST (5%)", "PST (7%)"), or a zero row saying why none was
 * charged (reverse charge with the buyer's VAT number, tax exempt). Drawn before the Total by the order emails,
 * after the invoice row of a paid order the site collected (its number, linking the invoice page).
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

$wpss_invoice_url = \WPSellServices\Services\InvoiceService::url( $wpss_order );
if ( '' !== $wpss_invoice_url ) :
	?>
	<tr>
		<th style="padding: 12px; text-align: left; border-bottom: 1px solid #e5e5e5; font-weight: 600;"><?php esc_html_e( 'Invoice', 'wp-sell-services' ); ?></th>
		<td style="padding: 12px; border-bottom: 1px solid #e5e5e5;"><a href="<?php echo esc_url( $wpss_invoice_url ); ?>"><?php echo esc_html( \WPSellServices\Services\InvoiceService::label( $wpss_order ) ); ?></a></td>
	</tr>
	<?php
endif;

// A coupon or custom price: the same Discount row the order page and the invoice show, so the lines above add up.
$wpss_gap = $wpss_order instanceof \WPSellServices\Models\ServiceOrder ? $wpss_order->get_price_adjustment() : 0.0;
if ( 0.0 !== $wpss_gap ) :
	?>
	<tr>
		<th style="padding: 12px; text-align: left; border-bottom: 1px solid #e5e5e5; font-weight: 600;"><?php echo $wpss_gap < 0 ? esc_html__( 'Discount', 'wp-sell-services' ) : esc_html__( 'Price adjustment', 'wp-sell-services' ); ?></th>
		<td style="padding: 12px; border-bottom: 1px solid #e5e5e5;"><?php echo wp_kses_post( ( $wpss_gap < 0 ? '-' : '' ) . wpss_format_price( abs( $wpss_gap ), (string) $wpss_order->currency ) ); ?></td>
	</tr>
	<?php
endif;

$wpss_tax_info = wpss_get_order_tax( $wpss_order );
// Tax on top, or tax not charged: the subtotal it was added to or taken from, so the rows add up to the Total below them.
if ( ( $wpss_tax_info['amount'] > 0 && ! $wpss_tax_info['included'] ) || $wpss_tax_info['not_charged'] > 0 ) :
	?>
	<tr>
		<th style="padding: 12px; text-align: left; border-bottom: 1px solid #e5e5e5; font-weight: 600;"><?php esc_html_e( 'Subtotal', 'wp-sell-services' ); ?></th>
		<td style="padding: 12px; border-bottom: 1px solid #e5e5e5;"><?php echo wp_kses_post( wpss_format_price( (float) $wpss_order->total - $wpss_tax_info['amount'] + $wpss_tax_info['not_charged'], (string) $wpss_order->currency ) ); ?></td>
	</tr>
	<?php
endif;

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
