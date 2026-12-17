<?php
/**
 * The tax report (Wbcom Tax Standard section 11): the tax the site collected in a period, per currency,
 * place and tax, with the refunds made in that period netted, and the sales it charged no tax on (reverse
 * charge, exempt) listed apart.
 *
 * Reads only what each order froze when it was sold (wpss_get_order_tax()), so a later rate change never
 * rewrites a past period. A sale counts in the period it was paid (the tax point); a refund counts in the
 * period it was made (meta.refund_events), so a refund next quarter never rewrites a period already filed.
 * Only sales that have an invoice count (InvoiceService::has_invoice()): no test or sandbox sale, no sample
 * data, no order a shop (WooCommerce, EDD, FluentCart) took the money for, since the shop reports that tax.
 *
 * No schema change (owner, 2026-12-17): the orders are read in keyset batches of 500 and summed in minor
 * units in PHP. Every currency has its own totals; amounts in two currencies are never added together.
 *
 * @package WPSellServices\Services
 * @since   2.1.0
 */

declare( strict_types=1 );

namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the tax report and its CSV lines.
 */
class TaxReportService {

	/**
	 * Orders read per query.
	 */
	private const BATCH = 500;

	/**
	 * Walk every sale paid in [from, to) and every refund made in it, oldest first, one line each.
	 *
	 * @param string   $from  UTC start, inclusive (Y-m-d H:i:s).
	 * @param string   $to    UTC end, exclusive.
	 * @param callable $each  Receives one line: type (sale|refund), at, order, invoice, currency, country,
	 *                        state, treatment (taxed|reverse_charge|exempt|none), tax_number, net, tax,
	 *                        parts (list of name, rate, amount); amounts in minor units, a refund's negative.
	 * @return void
	 */
	public static function each_line( string $from, string $to, callable $each ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// Sales: by the paid date, keyset on (paid_at, id), which idx_paid serves.
		$last_at = $from;
		$last_id = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE paid_at < %s AND ( paid_at > %s OR ( paid_at = %s AND id > %d ) ) ORDER BY paid_at ASC, id ASC LIMIT %d", $to, $last_at, $last_at, $last_id, self::BATCH ) );
			foreach ( $rows as $row ) {
				$last_at = (string) $row->paid_at;
				$last_id = (int) $row->id;
				if ( InvoiceService::has_invoice( $row ) ) {
					$each( self::sale_line( $row ) );
				}
			}
			$more = self::BATCH === count( $rows );
		} while ( $more );

		// Refunds: by the date each was made. shortcut: refunded_amount has no index, so this reads every
		// refunded order paid before the end in id batches; add an index if refunds ever reach the tens of thousands.
		$last_id = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE ( refunded_amount > 0 OR ( refunded_amount IS NULL AND ( status = 'refunded' OR payment_status = 'refunded' ) ) ) AND paid_at < %s AND id > %d ORDER BY id ASC LIMIT %d", $to, $last_id, self::BATCH ) );
			foreach ( $rows as $row ) {
				$last_id = (int) $row->id;
				if ( ! InvoiceService::has_invoice( $row ) ) {
					continue;
				}
				$meta   = (array) json_decode( (string) $row->meta, true );
				$events = (array) ( $meta['refund_events'] ?? array() );
				if ( ! $events ) {
					// shortcut: a refund made before 2.1.0 has no date of its own; the order's last change stands in for it.
					// Its amount comes from the one refund reader (a full refund may be stored as NULL), and a full
					// refund with no tax recorded against it gave all the order's tax back.
					$amount = wpss_get_order_refunded_amount( $row );
					$full   = wpss_amounts_match( $amount, (float) $row->total, (string) $row->currency );
					$events = array(
						array(
							'at'     => (string) $row->updated_at,
							'amount' => $amount,
							'tax'    => (float) ( $meta['tax_refunded'] ?? ( $full ? wpss_get_order_tax( $row )['amount'] : 0 ) ),
							'parts'  => array_values( (array) ( $meta['tax_refunded_components'] ?? array() ) ),
						),
					);
				}
				foreach ( $events as $event ) {
					$at = (string) ( $event['at'] ?? '' );
					if ( $at >= $from && $at < $to ) {
						$each( self::refund_line( $row, (array) $event ) );
					}
				}
			}
			$more = self::BATCH === count( $rows );
		} while ( $more );
	}

	/**
	 * A period given as two calendar days in the site's display timezone, as the UTC bounds the report reads.
	 *
	 * @param string $first First day, Y-m-d.
	 * @param string $last  Last day, Y-m-d, included.
	 * @return array{0: string, 1: string}|\WP_Error [from, to): UTC, the end exclusive.
	 */
	public static function period( string $first, string $last ) {
		$ok = static fn( string $d ): bool => (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) && checkdate( (int) substr( $d, 5, 2 ), (int) substr( $d, 8, 2 ), (int) substr( $d, 0, 4 ) );
		if ( ! $ok( $first ) || ! $ok( $last ) || $last < $first ) {
			return new \WP_Error( 'wpss_tax_report_period', __( 'Choose a first and a last day, the last on or after the first.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}
		$next = gmdate( 'Y-m-d', (int) strtotime( $last . ' +1 day' ) );

		return array( (string) wpss_datetime_input_to_utc( $first . ' 00:00' ), (string) wpss_datetime_input_to_utc( $next . ' 00:00' ) );
	}

	/**
	 * The report: per currency, one row per place and tax, the untaxed sales apart, and the totals.
	 *
	 * @param string $from UTC start, inclusive.
	 * @param string $to   UTC end, exclusive.
	 * @return array<string, array{rows: array<string, array<string, mixed>>, untaxed: array<string, array{count: int, net: int}>, totals: array<string, int>}>
	 *               Keyed by currency; amounts in that currency's minor units. totals: sales and refunds (counts),
	 *               net (taxable, after refunds), tax (after refunds), refunded_tax.
	 */
	public static function report( string $from, string $to ): array {
		$out = array();
		self::each_line(
			$from,
			$to,
			static function ( array $line ) use ( &$out ): void {
				$cur           = $line['currency'];
				$out[ $cur ] ??= array(
					'rows'    => array(),
					'untaxed' => array(),
					'totals'  => array_fill_keys( array( 'sales', 'net', 'tax', 'refunds', 'refunded_tax' ), 0 ),
				);
				$sale          = 'sale' === $line['type'];
				if ( $sale ) {
					++$out[ $cur ]['totals']['sales'];
				} else {
					++$out[ $cur ]['totals']['refunds'];
					$out[ $cur ]['totals']['refunded_tax'] -= $line['tax'];
				}
				$out[ $cur ]['totals']['net'] += $line['net'];
				$out[ $cur ]['totals']['tax'] += $line['tax'];

				if ( 'taxed' !== $line['treatment'] ) {
					$bucket                                       = $out[ $cur ]['untaxed'][ $line['treatment'] ] ?? array(
						'count' => 0,
						'net'   => 0,
					);
					$bucket['count']                             += $sale ? 1 : 0;
					$bucket['net']                               += $line['net'];
					$out[ $cur ]['untaxed'][ $line['treatment'] ] = $bucket;
					return;
				}
				foreach ( $line['parts'] as $part ) {
					$key             = $line['country'] . '|' . $line['state'] . '|' . $part['name'] . '|' . $part['rate'];
					$row             = $out[ $cur ]['rows'][ $key ] ?? array(
						'country'  => $line['country'],
						'state'    => $line['state'],
						'name'     => $part['name'],
						'rate'     => $part['rate'],
						'count'    => 0,
						'taxable'  => 0,
						'tax'      => 0,
						'refunded' => 0,
					);
					$row['count']   += $sale ? 1 : 0;
					$row['taxable'] += $line['net'];
					if ( $sale ) {
						$row['tax'] += $part['amount'];
					} else {
						$row['refunded'] -= $part['amount'];
					}
					$out[ $cur ]['rows'][ $key ] = $row;
				}
			}
		);
		ksort( $out );
		foreach ( $out as &$currency ) {
			ksort( $currency['rows'] );
		}

		return $out;
	}

	/**
	 * One sale as a report line.
	 *
	 * @param object $row Order row.
	 * @return array<string, mixed>
	 */
	private static function sale_line( object $row ): array {
		$tax      = wpss_get_order_tax( $row );
		$currency = (string) $row->currency;
		$total    = wpss_amount_to_minor_units( (float) $row->total, $currency );
		$tax_m    = wpss_amount_to_minor_units( (float) $tax['amount'], $currency );
		$parts    = array();
		if ( $tax_m > 0 ) {
			$components = count( $tax['components'] ) > 1 ? $tax['components'] : array(
				array(
					'name' => $tax['label'],
					'rate' => $tax['rate'],
					'tax'  => $tax['amount'],
				),
			);
			foreach ( $components as $c ) {
				$parts[] = array(
					'name'   => (string) ( $c['name'] ?? '' ),
					'rate'   => (float) ( $c['rate'] ?? 0 ),
					'amount' => wpss_amount_to_minor_units( (float) ( $c['tax'] ?? 0 ), $currency ),
				);
			}
		}

		return array(
			'type'       => 'sale',
			'at'         => (string) $row->paid_at,
			'order'      => (string) $row->order_number,
			'invoice'    => InvoiceService::label( $row ),
			'currency'   => $currency,
			'country'    => (string) $tax['country'],
			'state'      => (string) $tax['state'],
			'treatment'  => $tax_m > 0 ? 'taxed' : ( '' !== (string) $tax['exemption'] ? (string) $tax['exemption'] : 'none' ),
			'tax_number' => InvoiceService::buyer_tax_number( $row ),
			'net'        => $total - $tax_m,
			'tax'        => $tax_m,
			'parts'      => $parts,
		);
	}

	/**
	 * One refund as a report line: negative amounts, each tax's share from the refund itself.
	 *
	 * @param object               $row   Order row.
	 * @param array<string, mixed> $event A meta.refund_events entry.
	 * @return array<string, mixed>
	 */
	private static function refund_line( object $row, array $event ): array {
		$line     = self::sale_line( $row );
		$currency = (string) $row->currency;
		$amount   = wpss_amount_to_minor_units( (float) ( $event['amount'] ?? 0 ), $currency );
		$tax      = wpss_amount_to_minor_units( (float) ( $event['tax'] ?? 0 ), $currency );
		$shares   = array_values( (array) ( $event['parts'] ?? array() ) );
		foreach ( $line['parts'] as $i => $part ) {
			// One tax: the whole tax share is its part.
			$line['parts'][ $i ]['amount'] = -( count( $line['parts'] ) > 1 ? wpss_amount_to_minor_units( (float) ( $shares[ $i ] ?? 0 ), $currency ) : $tax );
		}

		return array(
			'type' => 'refund',
			'at'   => (string) ( $event['at'] ?? '' ),
			'net'  => -( $amount - $tax ),
			'tax'  => -$tax,
		) + $line;
	}
}
