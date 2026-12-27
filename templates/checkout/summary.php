<?php
/**
 * Checkout: order summary card with the Pay button.
 *
 * Shared by the single-service / pay-order checkout and the multi-item cart
 * checkout. The two differ only in WHICH lines they list (one package plus
 * add-ons, one total for a pay-order, one line per cart item), so the caller
 * builds the lines and this template owns the card, the total, the payable
 * total hook and the submit button.
 *
 * Override by copying to yourtheme/wp-sell-services/checkout/summary.php.
 *
 * @package WPSellServices
 * @since   1.8.0
 * @version 2.1.1
 *
 * @var string $wpss_title    Card title.
 * @var array  $wpss_lines    Lines, each: label (string), amount (float), and
 *                            optionally note (string, shown as a caption),
 *                            type ('addon'|'tax' modifier) and strong (bool).
 * @var float  $wpss_total    Payable total.
 * @var string $wpss_button_label Label for the selected gateway (wpss_checkout_button_label()).
 * @var string $wpss_currency Currency code.
 * @var bool   $wpss_manual   Whether the method chosen first is paid outside the site.
 */

defined( 'ABSPATH' ) || exit;

$wpss_title        = isset( $wpss_title ) ? (string) $wpss_title : __( 'Order summary', 'wp-sell-services' );
$wpss_lines        = isset( $wpss_lines ) && is_array( $wpss_lines ) ? $wpss_lines : array();
$wpss_total        = isset( $wpss_total ) ? (float) $wpss_total : 0.0;
$wpss_currency     = isset( $wpss_currency ) ? (string) $wpss_currency : wpss_get_currency();
$wpss_button_label = isset( $wpss_button_label ) ? (string) $wpss_button_label : '';
$wpss_manual       = ! empty( $wpss_manual );
?>
<div class="wpss-card wpss-co-card--summary">
	<div class="wpss-card__header">
		<h3 class="wpss-card__title"><?php echo esc_html( $wpss_title ); ?></h3>
	</div>
	<div class="wpss-card__body">
		<?php
		$wpss_addons_heading = false;
		foreach ( $wpss_lines as $wpss_line ) :
			// Add-ons under their own heading, apart from the package line.
			if ( 'addon' === ( $wpss_line['type'] ?? '' ) && ! $wpss_addons_heading ) :
				$wpss_addons_heading = true;
				?>
				<div class="wpss-co-summary-subheading"><?php esc_html_e( 'Add-ons', 'wp-sell-services' ); ?></div>
				<?php
			endif;

			$wpss_line_class = 'wpss-co-summary-line';
			if ( ! empty( $wpss_line['type'] ) ) {
				$wpss_line_class .= ' wpss-co-summary-line--' . $wpss_line['type'];
			}
			$wpss_line_price = wpss_format_price( (float) ( $wpss_line['amount'] ?? 0 ), $wpss_currency );
			?>
			<div class="<?php echo esc_attr( $wpss_line_class ); ?>">
				<span>
					<?php echo esc_html( $wpss_line['label'] ?? '' ); ?>
					<?php if ( ! empty( $wpss_line['note'] ) ) : ?>
						<span class="wpss-caption"><?php echo esc_html( $wpss_line['note'] ); ?></span>
					<?php endif; ?>
				</span>
				<?php if ( ! empty( $wpss_line['strong'] ) ) : ?>
					<span><strong><?php echo esc_html( $wpss_line_price ); ?></strong></span>
				<?php else : ?>
					<span><?php echo esc_html( $wpss_line_price ); ?></span>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>

		<div class="wpss-co-summary-total">
			<span><?php esc_html_e( 'Total', 'wp-sell-services' ); ?></span>
			<span><?php echo esc_html( wpss_format_price( $wpss_total, $wpss_currency ) ); ?></span>
		</div>
	</div>

	<?php
	/**
	 * Fires after the payable total, before the Pay button.
	 *
	 * Same hook the cart summary fires - see templates/cart/cart.php. Fires on
	 * every checkout shape (single, pay-order, multi-item cart).
	 *
	 * @since 1.5.1
	 *
	 * @param float  $total   Payable total in the store base currency.
	 * @param string $context Surface identifier ('cart', 'checkout').
	 */
	do_action( 'wpss_payable_total_after', $wpss_total, 'checkout' );
	?>

	<div class="wpss-card__footer" style="flex-direction:column;align-items:stretch;">
		<button type="submit" class="wpss-btn wpss-btn--primary wpss-btn--lg wpss-btn--full wpss-checkout-button">
			<span class="wpss-checkout-button__text">
				<?php
				if ( '' !== $wpss_button_label ) {
					echo esc_html( $wpss_button_label );
				} else {
					/* translators: %s: formatted price */
					printf( esc_html__( 'Pay %s', 'wp-sell-services' ), esc_html( wpss_format_price( $wpss_total, $wpss_currency ) ) );
				}
				?>
			</span>
		</button>

		<?php wpss_get_template_part( 'partials/legal', 'links' ); ?>

		<?php // Money paid outside the site is not held here, so nothing is promised about it; checkout.js follows the chosen method. ?>
		<div class="wpss-co-trust"<?php echo $wpss_manual ? ' hidden' : ''; ?>>
			<div class="wpss-co-trust__item">
				<i data-lucide="lock" class="wpss-icon wpss-co-trust__icon" aria-hidden="true"></i>
				<span><?php esc_html_e( 'Secure payment', 'wp-sell-services' ); ?></span>
			</div>
			<div class="wpss-co-trust__item">
				<i data-lucide="shield-check" class="wpss-icon wpss-co-trust__icon" aria-hidden="true"></i>
				<span><?php esc_html_e( 'Order protection', 'wp-sell-services' ); ?></span>
			</div>
		</div>
	</div>
</div>
