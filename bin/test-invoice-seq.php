<?php
/**
 * Keep a test run from using up the site's invoice numbers.
 *
 * Every check that pays a fixture order claims the next invoice number, and deleting the order
 * does not give it back (the sequence is gap-free on purpose). Wrap a run of the eval-file checks:
 *
 *   wp eval-file bin/test-invoice-seq.php save   <file>   before the run
 *   wp eval-file bin/test-invoice-seq.php settle <file>   after it
 *
 * Settle puts the counter back to what it was, or to the highest number an order still holds if a
 * check left one behind, so the next real invoice can never repeat a number. Used by bin/coverage-run.sh.
 *
 * @package WPSellServices
 */

use WPSellServices\Services\InvoiceService;

[ $wpss_mode, $wpss_file ] = array_pad( (array) ( $args ?? array() ), 2, '' );
if ( ! in_array( $wpss_mode, array( 'save', 'settle' ), true ) || '' === $wpss_file ) {
	WP_CLI::error( 'Usage: wp eval-file bin/test-invoice-seq.php save|settle <file>' );
}

if ( 'save' === $wpss_mode ) {
	file_put_contents( $wpss_file, (string) (int) get_option( InvoiceService::SEQ_OPTION, 0 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	return;
}

if ( ! is_readable( $wpss_file ) ) {
	WP_CLI::error( "No saved counter at {$wpss_file}." );
}

global $wpdb;
$wpss_was  = (int) file_get_contents( $wpss_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$wpss_held = 0;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
foreach ( (array) $wpdb->get_col( "SELECT meta FROM {$wpdb->prefix}wpss_orders WHERE meta LIKE '%invoice\\_number%'" ) as $wpss_meta ) {
	$wpss_number = (string) ( json_decode( (string) $wpss_meta, true )['invoice_number'] ?? '' );
	if ( preg_match( '/(\d+)$/', $wpss_number, $wpss_m ) ) {
		$wpss_held = max( $wpss_held, (int) $wpss_m[1] );
	}
}

$wpss_now = (int) get_option( InvoiceService::SEQ_OPTION, 0 );
$wpss_to  = max( $wpss_was, $wpss_held );
if ( $wpss_to < $wpss_now ) {
	update_option( InvoiceService::SEQ_OPTION, (string) $wpss_to, false );
}
WP_CLI::log( "invoice counter: before {$wpss_was}, after the run {$wpss_now}, highest held {$wpss_held}, now " . get_option( InvoiceService::SEQ_OPTION ) );
