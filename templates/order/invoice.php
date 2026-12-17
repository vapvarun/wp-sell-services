<?php
/**
 * The invoice of an order the site collected: a print page, "Print / save as PDF" (no PDF library, so any
 * script prints). Seller and buyer as frozen on the order, one row per tax, the reverse-charge or exempt
 * note, refunds, and "Revised" when the owner corrected the buyer's details.
 *
 * Served by InvoiceService::maybe_render() at ?wpss_invoice=<order id>.
 * Override: {theme}/wp-sell-services/order/invoice.php
 *
 * @package WPSellServices
 * @since   2.1.0
 * @version 2.1.0
 *
 * @var \WPSellServices\Models\ServiceOrder $wpss_order The order.
 */

use WPSellServices\Services\InvoiceService;

defined( 'ABSPATH' ) || exit;

$wpss_currency  = (string) $wpss_order->currency;
$wpss_seller    = InvoiceService::seller( $wpss_order );
$wpss_buyer     = InvoiceService::buyer( $wpss_order );
$wpss_tax_info  = wpss_get_order_tax( $wpss_order );
$wpss_tax_rows  = wpss_order_tax_rows( $wpss_order );
$wpss_items     = $wpss_order->get_items();
// The first line is the service bought, with its package beneath: "Logo design", "Basic".
if ( $wpss_items ) {
	$wpss_items[0]['description'] = trim( $wpss_items[0]['name'] . ( '' !== $wpss_items[0]['description'] ? ', ' . $wpss_items[0]['description'] : '' ) );
	$wpss_items[0]['name']        = wpss_get_order_title( $wpss_order );
}
$wpss_revised   = InvoiceService::revised_at( $wpss_order );
$wpss_countries = wpss_get_countries();
$wpss_paid_at   = $wpss_order->paid_at ? $wpss_order->paid_at->format( 'Y-m-d H:i:s' ) : '';
$wpss_lines_sum = array_sum( array_column( $wpss_items, 'total' ) ) + ( $wpss_tax_info['included'] ? 0 : $wpss_tax_info['amount'] );
// In minor units, so a 3-decimal currency (KWD) is compared to its own last digit.
$wpss_gap_minor = wpss_amount_to_minor_units( (float) $wpss_order->total, $wpss_currency ) - wpss_amount_to_minor_units( $wpss_lines_sum, $wpss_currency );
$wpss_gap       = (float) $wpss_order->total - $wpss_lines_sum;
$wpss_refunded  = wpss_get_order_refunded_amount( $wpss_order );

$wpss_place = static function ( array $who, string $prefix ) use ( $wpss_countries ): array {
	$country = (string) ( $who[ $prefix . 'country' ] ?? '' );
	$state   = (string) ( $who[ $prefix . 'state' ] ?? '' );
	$states  = '' !== $country ? wpss_get_country_states( $country ) : array();
	// "Vancouver, British Columbia V5K 0A1": the city, then the state and postcode.
	$region  = trim( implode( ' ', array_filter( array( $states[ $state ] ?? $state, $who[ $prefix . 'postcode' ] ?? '' ) ) ) );
	$city    = implode( ', ', array_filter( array( $who[ $prefix . 'city' ] ?? '', $region ) ) );

	return array_values( array_filter( array( $who[ $prefix . 'address_1' ] ?? '', $who[ $prefix . 'address_2' ] ?? '', $city, $wpss_countries[ $country ] ?? $country ) ) );
};
// The number the sale was decided on (a reverse charge typed at checkout) before the one saved on the profile.
$wpss_buyer_tax_no = '' !== (string) $wpss_tax_info['tax_number'] ? (string) $wpss_tax_info['tax_number'] : (string) ( $wpss_buyer['billing_gst'] ?? '' );
$wpss_buyer_name   = trim( ( $wpss_buyer['billing_first_name'] ?? '' ) . ' ' . ( $wpss_buyer['billing_last_name'] ?? '' ) );
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<?php /* translators: %s: invoice number */ ?>
	<title><?php echo esc_html( sprintf( __( 'Invoice %s', 'wp-sell-services' ), InvoiceService::label( $wpss_order ) ) ); ?></title>
	<link rel="stylesheet" href="<?php echo esc_url( WPSS_PLUGIN_URL . 'assets/css/invoice.min.css?ver=' . WPSS_VERSION ); ?>">
</head>
<body>
<main class="wpss-invoice">
	<header class="wpss-invoice__head">
		<div>
			<h1><?php esc_html_e( 'Invoice', 'wp-sell-services' ); ?></h1>
			<?php if ( '' !== $wpss_revised ) : ?>
				<?php /* translators: %s: date */ ?>
				<span class="wpss-invoice__revised"><?php echo esc_html( sprintf( __( 'Revised %s', 'wp-sell-services' ), wpss_date_label( $wpss_revised ) ) ); ?></span>
			<?php endif; ?>
		</div>
		<dl class="wpss-invoice__meta">
			<dt><?php esc_html_e( 'Invoice number', 'wp-sell-services' ); ?></dt>
			<dd><?php echo esc_html( InvoiceService::label( $wpss_order ) ); ?></dd>
			<dt><?php esc_html_e( 'Date', 'wp-sell-services' ); ?></dt>
			<dd><?php echo esc_html( wpss_date_label( $wpss_paid_at ) ); ?></dd>
			<dt><?php esc_html_e( 'Order', 'wp-sell-services' ); ?></dt>
			<dd>#<?php echo esc_html( (string) $wpss_order->order_number ); ?></dd>
			<?php if ( '' !== (string) $wpss_order->payment_method ) : ?>
				<dt><?php esc_html_e( 'Paid by', 'wp-sell-services' ); ?></dt>
				<dd><?php echo esc_html( wpss_get_payment_method_label( (string) $wpss_order->payment_method ) ); ?></dd>
			<?php endif; ?>
		</dl>
	</header>

	<section class="wpss-invoice__parties">
		<div>
			<h2><?php esc_html_e( 'From', 'wp-sell-services' ); ?></h2>
			<p><strong><?php echo esc_html( $wpss_seller['name'] ?? '' ); ?></strong></p>
			<?php foreach ( array_filter( preg_split( '/\r\n|\r|\n/', (string) ( $wpss_seller['address'] ?? '' ) ) ) as $wpss_line ) : ?>
				<p><?php echo esc_html( $wpss_line ); ?></p>
			<?php endforeach; ?>
			<?php if ( '' !== ( $wpss_seller['country'] ?? '' ) ) : ?>
				<p><?php echo esc_html( $wpss_countries[ $wpss_seller['country'] ] ?? $wpss_seller['country'] ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== ( $wpss_seller['tax_number'] ?? '' ) ) : ?>
				<?php /* translators: %s: tax registration number */ ?>
				<p><?php echo esc_html( sprintf( __( 'Tax number: %s', 'wp-sell-services' ), $wpss_seller['tax_number'] ) ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== ( $wpss_seller['email'] ?? '' ) ) : ?>
				<p><?php echo esc_html( $wpss_seller['email'] ); ?></p>
			<?php endif; ?>
		</div>
		<div>
			<h2><?php esc_html_e( 'Bill to', 'wp-sell-services' ); ?></h2>
			<?php if ( '' !== ( $wpss_buyer['billing_company'] ?? '' ) ) : ?>
				<p><strong><?php echo esc_html( $wpss_buyer['billing_company'] ); ?></strong></p>
			<?php endif; ?>
			<?php if ( '' !== $wpss_buyer_name ) : ?>
				<p><?php echo esc_html( $wpss_buyer_name ); ?></p>
			<?php endif; ?>
			<?php foreach ( $wpss_place( $wpss_buyer, 'billing_' ) as $wpss_line ) : ?>
				<p><?php echo esc_html( $wpss_line ); ?></p>
			<?php endforeach; ?>
			<?php if ( '' !== $wpss_buyer_tax_no ) : ?>
				<?php /* translators: %s: tax registration number */ ?>
				<p><?php echo esc_html( sprintf( __( 'Tax number: %s', 'wp-sell-services' ), $wpss_buyer_tax_no ) ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== ( $wpss_buyer['billing_email'] ?? '' ) ) : ?>
				<p><?php echo esc_html( $wpss_buyer['billing_email'] ); ?></p>
			<?php endif; ?>
		</div>
	</section>

	<table>
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Description', 'wp-sell-services' ); ?></th>
				<th scope="col" class="wpss-invoice__num"><?php esc_html_e( 'Qty', 'wp-sell-services' ); ?></th>
				<th scope="col" class="wpss-invoice__num"><?php esc_html_e( 'Amount', 'wp-sell-services' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $wpss_items as $wpss_item ) : ?>
				<tr>
					<td>
						<?php echo esc_html( $wpss_item['name'] ); ?>
						<?php if ( '' !== $wpss_item['description'] ) : ?>
							<span class="wpss-invoice__detail"><?php echo esc_html( $wpss_item['description'] ); ?></span>
						<?php endif; ?>
					</td>
					<td class="wpss-invoice__num"><?php echo esc_html( (string) $wpss_item['quantity'] ); ?></td>
					<td class="wpss-invoice__num"><?php echo esc_html( wpss_format_price( (float) $wpss_item['total'], $wpss_currency ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( 0 !== $wpss_gap_minor && (float) $wpss_order->total > 0 ) : ?>
				<tr>
					<td colspan="2"><?php echo $wpss_gap < 0 ? esc_html__( 'Discount', 'wp-sell-services' ) : esc_html__( 'Price adjustment', 'wp-sell-services' ); ?></td>
					<td class="wpss-invoice__num"><?php echo esc_html( ( $wpss_gap < 0 ? '-' : '' ) . wpss_format_price( abs( $wpss_gap ), $wpss_currency ) ); ?></td>
				</tr>
			<?php endif; ?>
			<?php foreach ( $wpss_tax_rows as $wpss_tax_row ) : ?>
				<tr>
					<td colspan="2">
						<?php echo esc_html( $wpss_tax_row['label'] ); ?>
						<?php if ( '' !== $wpss_tax_row['note'] ) : ?>
							<span class="wpss-invoice__detail"><?php echo esc_html( $wpss_tax_row['note'] ); ?></span>
						<?php endif; ?>
					</td>
					<td class="wpss-invoice__num"><?php echo esc_html( wpss_format_price( $wpss_tax_row['amount'], $wpss_currency ) ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
		<tfoot>
			<tr>
				<th scope="row" colspan="2"><?php esc_html_e( 'Total', 'wp-sell-services' ); ?></th>
				<td class="wpss-invoice__num"><?php echo esc_html( wpss_format_price( (float) $wpss_order->total, $wpss_currency ) ); ?></td>
			</tr>
			<?php if ( $wpss_refunded > 0 ) : ?>
				<tr>
					<th scope="row" colspan="2">
						<?php esc_html_e( 'Refunded', 'wp-sell-services' ); ?>
						<?php foreach ( $wpss_tax_rows as $wpss_tax_row ) : ?>
							<?php if ( $wpss_tax_row['refunded'] > 0 ) : ?>
								<?php /* translators: 1: tax label, e.g. GST (5%), 2: amount */ ?>
								<span class="wpss-invoice__detail"><?php echo esc_html( sprintf( __( 'Including %1$s: %2$s', 'wp-sell-services' ), $wpss_tax_row['label'], wpss_format_price( $wpss_tax_row['refunded'], $wpss_currency ) ) ); ?></span>
							<?php endif; ?>
						<?php endforeach; ?>
					</th>
					<td class="wpss-invoice__num">-<?php echo esc_html( wpss_format_price( $wpss_refunded, $wpss_currency ) ); ?></td>
				</tr>
			<?php endif; ?>
		</tfoot>
	</table>

	<?php if ( $wpss_tax_info['included'] && $wpss_tax_info['amount'] > 0 ) : ?>
		<p class="wpss-invoice__note"><?php esc_html_e( 'Prices include tax.', 'wp-sell-services' ); ?></p>
	<?php endif; ?>

	<p class="wpss-invoice__print"><button type="button" data-wpss-invoice-print><?php esc_html_e( 'Print / save as PDF', 'wp-sell-services' ); ?></button></p>
</main>
<script src="<?php echo esc_url( WPSS_PLUGIN_URL . 'assets/js/invoice.min.js?ver=' . WPSS_VERSION ); ?>"></script>
</body>
</html>
