<?php
/**
 * Sell Services > Tax report: the tax collected in a period, for the owner's tax return, with a CSV of every
 * sale and refund behind it. Reads TaxReportService only.
 *
 * @package WPSellServices\Admin\Pages
 * @since   2.1.0
 */

declare( strict_types=1 );

namespace WPSellServices\Admin\Pages;

use WPSellServices\Services\TaxReportService;

defined( 'ABSPATH' ) || exit;

/**
 * The tax report screen and its CSV download.
 */
class TaxReportPage {

	/**
	 * Admin page slug.
	 */
	public const SLUG = 'wpss-tax-report';

	/**
	 * Hook the menu and the CSV download.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ), 26 );
		add_action( 'admin_post_wpss_tax_report_csv', array( $this, 'download_csv' ) );
	}

	/**
	 * Register the submenu. Owner only: the report lists buyers' tax numbers.
	 *
	 * @return void
	 */
	public function add_menu_page(): void {
		add_submenu_page(
			'wp-sell-services',
			__( 'Tax report', 'wp-sell-services' ),
			__( 'Tax report', 'wp-sell-services' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * The chosen first and last day; this quarter by default, in the display timezone.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function chosen_days(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only filter.
		$first = isset( $_GET['first'] ) ? sanitize_text_field( wp_unslash( $_GET['first'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only filter.
		$last = isset( $_GET['last'] ) ? sanitize_text_field( wp_unslash( $_GET['last'] ) ) : '';
		if ( '' === $first || '' === $last ) {
			$now   = new \DateTimeImmutable( 'now', wpss_display_timezone() );
			$month = (int) ( floor( ( (int) $now->format( 'n' ) - 1 ) / 3 ) * 3 + 1 ); // not-money: a quarter's first month
			$start = $now->setDate( (int) $now->format( 'Y' ), $month, 1 );
			$first = $start->format( 'Y-m-d' );
			$last  = $start->modify( '+3 months -1 day' )->format( 'Y-m-d' );
		}

		return array( $first, $last );
	}

	/**
	 * A place as words: "Canada, British Columbia"; "Not recorded" for an order sold before taxes were kept by place.
	 *
	 * @param string $country Country code.
	 * @param string $state   State code.
	 * @return string
	 */
	public static function place( string $country, string $state ): string {
		if ( '' === $country ) {
			return __( 'Not recorded', 'wp-sell-services' );
		}
		$name = wpss_get_countries()[ $country ] ?? $country;

		return '' === $state ? $name : $name . ', ' . ( wpss_get_country_states( $country )[ $state ] ?? $state );
	}

	/**
	 * How a sale with no tax was treated, in words.
	 *
	 * @param string $treatment reverse_charge, exempt or none.
	 * @return string
	 */
	public static function treatment_label( string $treatment ): string {
		$labels = array(
			'reverse_charge' => __( 'Reverse charge (the buyer accounts for the VAT)', 'wp-sell-services' ),
			'exempt'         => __( 'Exempt buyers', 'wp-sell-services' ),
			'none'           => __( 'No tax charged', 'wp-sell-services' ),
		);

		return $labels[ $treatment ] ?? $treatment;
	}

	/**
	 * Minor units as a price in the currency.
	 *
	 * @param int    $minor    Amount in minor units.
	 * @param string $currency Currency code.
	 * @return string
	 */
	private static function money( int $minor, string $currency ): string {
		return wpss_format_price( wpss_amount_from_minor_units( $minor, $currency ), $currency );
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'wp-sell-services' ), 403 );
		}
		list( $first, $last ) = self::chosen_days();
		$bounds               = TaxReportService::period( $first, $last );
		$report               = is_wp_error( $bounds ) ? array() : TaxReportService::report( $bounds[0], $bounds[1] );
		$csv                  = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'wpss_tax_report_csv',
					'first'  => $first,
					'last'   => $last,
				),
				admin_url( 'admin-post.php' )
			),
			'wpss_tax_report_csv'
		);
		?>
		<div class="wrap wpss-listing-page wpss-tax-report-page">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Tax report', 'wp-sell-services' ); ?></h1>
			<?php if ( ! is_wp_error( $bounds ) ) : ?>
				<a href="<?php echo esc_url( $csv ); ?>" class="page-title-action"><?php esc_html_e( 'Download CSV', 'wp-sell-services' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">

			<p class="description">
				<?php esc_html_e( 'The tax your marketplace charged in a period, by place and tax, for your tax return. A sale counts on the day it was paid and a refund on the day it was made. Each sale keeps the rates it was sold at, so changing a rate never changes a past period. Test and sample orders are left out, and so are orders a shop (WooCommerce, Easy Digital Downloads, FluentCart) took the money for: the shop reports that tax.', 'wp-sell-services' ); ?>
			</p>

			<div class="wpss-list-card">
				<div class="wpss-list-card__filters">
					<form method="get" action="">
						<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
						<label for="wpss-tax-first"><?php esc_html_e( 'From', 'wp-sell-services' ); ?></label>
						<input type="date" id="wpss-tax-first" name="first" value="<?php echo esc_attr( $first ); ?>" required>
						<label for="wpss-tax-last"><?php esc_html_e( 'to', 'wp-sell-services' ); ?></label>
						<input type="date" id="wpss-tax-last" name="last" value="<?php echo esc_attr( $last ); ?>" required>
						<button type="submit" class="button"><?php esc_html_e( 'Show', 'wp-sell-services' ); ?></button>
					</form>
				</div>

				<?php if ( is_wp_error( $bounds ) ) : ?>
					<div class="notice notice-error inline"><p><?php echo esc_html( $bounds->get_error_message() ); ?></p></div>
				<?php elseif ( ! $report ) : ?>
					<div class="wpss-empty-state">
						<p><?php esc_html_e( 'No paid sales or refunds in this period.', 'wp-sell-services' ); ?></p>
					</div>
				<?php endif; ?>
			</div>

			<?php foreach ( $report as $currency => $data ) : ?>
				<h2><?php echo esc_html( sprintf( /* translators: %s: currency code */ __( 'Sales in %s', 'wp-sell-services' ), $currency ) ); ?></h2>
				<div class="wpss-stats-grid">
					<div class="wpss-stat-card">
						<span class="wpss-stat-card__value"><?php echo esc_html( self::money( $data['totals']['tax'], $currency ) ); ?></span>
						<span class="wpss-stat-card__label"><?php esc_html_e( 'Tax collected, after refunds', 'wp-sell-services' ); ?></span>
					</div>
					<div class="wpss-stat-card">
						<span class="wpss-stat-card__value"><?php echo esc_html( self::money( $data['totals']['net'], $currency ) ); ?></span>
						<span class="wpss-stat-card__label"><?php esc_html_e( 'Sales before tax, after refunds', 'wp-sell-services' ); ?></span>
					</div>
					<div class="wpss-stat-card">
						<span class="wpss-stat-card__value"><?php echo esc_html( number_format_i18n( $data['totals']['sales'] ) . ' / ' . number_format_i18n( $data['totals']['refunds'] ) ); ?></span>
						<span class="wpss-stat-card__label"><?php esc_html_e( 'Sales / refunds', 'wp-sell-services' ); ?></span>
					</div>
				</div>

				<?php if ( $data['rows'] ) : ?>
					<div class="wpss-table-wrap"><table class="widefat striped">
						<caption class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: currency code */ __( 'Tax collected in %s, by place and tax', 'wp-sell-services' ), $currency ) ); ?></caption>
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Place', 'wp-sell-services' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Tax', 'wp-sell-services' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Tax due', 'wp-sell-services' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Sales', 'wp-sell-services' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Taxable amount', 'wp-sell-services' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Tax charged', 'wp-sell-services' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Tax refunded', 'wp-sell-services' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $data['rows'] as $row ) : ?>
								<tr>
									<td><?php echo esc_html( self::place( $row['country'], $row['state'] ) ); ?></td>
									<td><?php echo esc_html( wpss_tax_line_label( $row['name'], (float) $row['rate'] ) ); ?></td>
									<td class="num"><strong><?php echo esc_html( self::money( $row['tax'] - $row['refunded'], $currency ) ); ?></strong></td>
									<td class="num"><?php echo esc_html( number_format_i18n( $row['count'] ) ); ?></td>
									<td class="num"><?php echo esc_html( self::money( $row['taxable'], $currency ) ); ?></td>
									<td class="num"><?php echo esc_html( self::money( $row['tax'], $currency ) ); ?></td>
									<td class="num"><?php echo esc_html( self::money( $row['refunded'], $currency ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table></div>
				<?php endif; ?>

				<?php if ( $data['untaxed'] ) : ?>
					<h3><?php esc_html_e( 'Sales with no tax charged', 'wp-sell-services' ); ?></h3>
					<div class="wpss-table-wrap"><table class="widefat striped">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Why', 'wp-sell-services' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Sales', 'wp-sell-services' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Amount, after refunds', 'wp-sell-services' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $data['untaxed'] as $treatment => $bucket ) : ?>
								<tr>
									<td><?php echo esc_html( self::treatment_label( (string) $treatment ) ); ?></td>
									<td class="num"><?php echo esc_html( number_format_i18n( $bucket['count'] ) ); ?></td>
									<td class="num"><?php echo esc_html( self::money( $bucket['net'], $currency ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table></div>
				<?php endif; ?>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Stream the CSV: one line per sale and per refund in the period, written as the orders are read.
	 *
	 * @return void
	 */
	public function download_csv(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to download this report.', 'wp-sell-services' ), 403 );
		}
		check_admin_referer( 'wpss_tax_report_csv' );
		list( $first, $last ) = self::chosen_days();
		$bounds               = TaxReportService::period( $first, $last );
		if ( is_wp_error( $bounds ) ) {
			wp_die( esc_html( $bounds->get_error_message() ), 400 );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=wpss-tax-report-' . $first . '-to-' . $last . '.csv' );
		$out = fopen( 'php://output', 'w' );
		wpss_fputcsv( $out, array( 'type', 'date', 'order_number', 'invoice_number', 'currency', 'country', 'state', 'treatment', 'buyer_tax_number', 'net', 'tax', 'taxes' ) );
		TaxReportService::each_line(
			$bounds[0],
			$bounds[1],
			static function ( array $line ) use ( $out ): void {
				$cur   = $line['currency'];
				$dec   = wpss_get_currency_decimals( $cur );
				$num   = static fn( int $minor ): string => number_format( wpss_amount_from_minor_units( $minor, $cur ), $dec, '.', '' );
				$taxes = array_map( static fn( array $p ): string => wpss_tax_line_label( $p['name'], (float) $p['rate'] ) . ': ' . $num( $p['amount'] ), $line['parts'] );
				wpss_fputcsv(
					$out,
					array(
						$line['type'],
						wpss_datetime_label( $line['at'] ),
						$line['order'],
						$line['invoice'],
						$cur,
						$line['country'],
						$line['state'],
						$line['treatment'],
						$line['tax_number'],
						$num( $line['net'] ),
						$num( $line['tax'] ),
						implode( '; ', $taxes ),
					)
				);
			}
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );
		exit;
	}
}
