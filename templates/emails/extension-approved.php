<?php
/**
 * Extension Approved Email (HTML)
 *
 * Sent to the vendor when the buyer pays an extension quote. Confirms
 * the net amount lands in the wallet and the parent deadline has
 * moved — vendor continues work on the expanded scope.
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/emails/extension-approved.php
 *
 * @package WPSellServices\Templates\Emails
 * @since   1.1.0
 * @version 2.1.0
 *
 * @var \WPSellServices\Models\ServiceOrder $extension
 * @var \WP_User                            $recipient Vendor.
 * @var string $vendor_name
 * @var string $buyer_name
 * @var float  $gross_amount
 * @var float  $net_amount
 * @var int    $extra_days
 * @var string $old_deadline   Y-m-d H:i:s — parent's deadline before the extension. May be empty.
 * @var string $new_deadline   Y-m-d H:i:s — parent's deadline after the extension. May be empty.
 * @var string $currency
 */

defined( 'ABSPATH' ) || exit;

$old_deadline = $old_deadline ?? '';
$recipient    = $recipient ?? null;
$new_deadline = $new_deadline ?? '';

$format = static function ( float $amt ) use ( $currency ): string {
	return wpss_format_price( $amt, $currency );
};

// In the vendor's own time zone: the buyer's payment sends this, so the current user is the buyer.
$format_date = static function ( string $utc ) use ( $recipient ): string {
	return wpss_deadline_label( $utc, '', (int) ( $recipient->ID ?? 0 ) );
};

// The tax inside what the buyer paid is held for the tax office, not a platform fee.
$wpss_tax     = isset( $extension ) ? wpss_get_order_tax( $extension ) : array( 'amount' => 0.0, 'label' => '' );
// The fee recorded when the commission was split, not re-derived here.
$platform_fee = isset( $extension->platform_fee ) ? (float) $extension->platform_fee : max( 0.0, $gross_amount - (float) $wpss_tax['amount'] - $net_amount ); // not-money: fallback for an order with no recorded split.
$dashboard    = wpss_get_dashboard_url() ?: wpss_get_page_url( 'dashboard' );
$parent_id    = (int) ( $extension->platform_order_id ?? 0 );
$order_url    = $parent_id ? add_query_arg(
	array(
		'section'  => 'sales',
		'order_id' => $parent_id,
	),
	$dashboard
) : $dashboard;

do_action( 'wpss_email_content_before', 'extension_approved', $extension, $recipient );
?>

<p style="margin: 0 0 16px 0; font-size: 16px; color: #3c3c3c; line-height: 1.6;">
	<?php /* translators: %s: recipient first name. */ printf( esc_html__( 'Hi %s,', 'wp-sell-services' ), esc_html( $vendor_name ) ); ?>
</p>

<p style="margin: 0 0 20px 0; font-size: 16px; color: #3c3c3c; line-height: 1.6;">
	<?php
	printf(
		/* translators: 1: buyer name, 2: net amount */
		esc_html__( '%1$s approved your extension quote. %2$s is in your wallet, and the order deadline has been updated. You can continue working on the expanded scope.', 'wp-sell-services' ),
		'<strong>' . esc_html( $buyer_name ) . '</strong>',
		'<strong>' . esc_html( $format( $net_amount ) ) . '</strong>'
	);
	?>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px 0; border-collapse: collapse;">
	<tr>
		<td style="padding: 16px 20px; background: #f0fdf4; border-radius: 6px; border-left: 3px solid #22c55e; font-size: 14px; color: #3c3c3c; line-height: 1.6;">
			<div style="margin-bottom: 8px;"><strong><?php esc_html_e( 'Buyer paid:', 'wp-sell-services' ); ?></strong> <?php echo esc_html( $format( $gross_amount ) ); ?></div>
			<?php if ( $wpss_tax['amount'] > 0 ) : ?>
				<div style="margin-bottom: 8px; color: #666;"><strong><?php echo esc_html( wpss_tax_line_label( (string) $wpss_tax['label'] ) ); ?>:</strong> &minus;<?php echo esc_html( $format( (float) $wpss_tax['amount'] ) ); ?></div>
			<?php endif; ?>
			<?php if ( $platform_fee > 0 ) : ?>
				<div style="margin-bottom: 8px; color: #666;"><strong><?php esc_html_e( 'Platform fee:', 'wp-sell-services' ); ?></strong> &minus;<?php echo esc_html( $format( $platform_fee ) ); ?></div>
			<?php endif; ?>
			<div style="margin-bottom: 8px;"><strong><?php esc_html_e( 'Credited to your wallet:', 'wp-sell-services' ); ?></strong> <?php echo esc_html( $format( $net_amount ) ); ?></div>
			<?php if ( $extra_days > 0 ) : ?>
				<div><strong><?php esc_html_e( 'Extra delivery time:', 'wp-sell-services' ); ?></strong> <?php /* translators: %d: number of extra delivery days. */ printf( esc_html( _n( '+%d day', '+%d days', $extra_days, 'wp-sell-services' ) ), (int) $extra_days ); ?></div>
			<?php endif; ?>
		</td>
	</tr>
</table>

<?php
// VS5 (the 1.1 order-flow audit): old deadline → new deadline panel so the
// vendor sees exactly how the extension changed their delivery date.
if ( '' !== $old_deadline && '' !== $new_deadline ) :
	?>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px 0; border-collapse: collapse;">
		<tr>
			<td style="padding: 16px 20px; background: #eef2ff; border-radius: 6px; border-left: 3px solid #4f46e5; font-size: 14px; color: #3c3c3c; line-height: 1.6;">
				<div style="font-weight: 600; margin-bottom: 8px; color: #4338ca;">
					<?php esc_html_e( 'Updated delivery deadline', 'wp-sell-services' ); ?>
				</div>
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
					<tr>
						<td style="padding: 4px 0; color: #6b7280; font-size: 13px; width: 50%;">
							<?php esc_html_e( 'Was:', 'wp-sell-services' ); ?>
							<span style="text-decoration: line-through;"><?php echo esc_html( $format_date( $old_deadline ) ); ?></span>
						</td>
						<td style="padding: 4px 0; color: #1f2937; font-size: 14px; font-weight: 600; width: 50%; text-align: right;">
							<?php esc_html_e( 'Now:', 'wp-sell-services' ); ?>
							<?php echo esc_html( $format_date( $new_deadline ) ); ?>
						</td>
					</tr>
				</table>
			</td>
		</tr>
	</table>
<?php endif; ?>

<p style="margin: 0 0 24px 0; text-align: center;">
	<a href="<?php echo esc_url( $order_url ); ?>" style="display: inline-block; padding: 12px 24px; background: #4f46e5; color: #fff; text-decoration: none; border-radius: 6px; font-weight: 600;">
		<?php esc_html_e( 'Open the order', 'wp-sell-services' ); ?>
	</a>
</p>

<?php
do_action( 'wpss_email_content_after', 'extension_approved', $extension, $recipient );
