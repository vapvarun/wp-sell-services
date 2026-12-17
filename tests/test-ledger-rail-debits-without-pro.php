<?php
/**
 * A payout rail's debit stays a debit with Pro off (Basecamp 10615695336).
 *
 * Settled Stripe Connect transfers and PayPal payouts are stored as positive amounts and read as
 * debits only when their type is in wpss_get_ledger_debit_types(). Pro used to add both types only
 * through the filter, so deactivating Pro flipped every settled payout into a credit and inflated
 * the vendor's balance by twice the payout. Free now owns both types.
 *
 * Run: wp eval-file tests/test-ledger-rail-debits-without-pro.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

global $wpdb;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$f      = wpss_test_fixtures();
$vendor = (int) $f->vendor;

// Pro being off looks like this: nothing hooks the filter.
$saved = $GLOBALS['wp_filter']['wpss_ledger_debit_types'] ?? null;
remove_all_filters( 'wpss_ledger_debit_types' );

$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
try {
	foreach ( array( 'connect_transfer', 'paypal_payout' ) as $type ) {
		$before = (float) wpss_get_ledger_balance( $vendor );
		wpss_insert_ledger_row(
			array(
				'user_id'        => $vendor,
				'type'           => $type,
				'amount'         => 100.0,
				'currency'       => wpss_get_currency(),
				'reference_type' => $type,
				'reference_id'   => 9900000 + wp_rand( 1, 99999 ),
				'status'         => 'completed',
			)
		);
		$after = (float) wpss_get_ledger_balance( $vendor );
		$check( "{$type} of 100 with no filter attached lowers the balance by 100", abs( ( $before - 100.0 ) - $after ) < 0.001, "before {$before}, after {$after}" );
		$check( "  {$type} is in Free's own debit list", in_array( $type, wpss_get_ledger_debit_types(), true ) );
	}
} finally {
	$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( null !== $saved ) {
		$GLOBALS['wp_filter']['wpss_ledger_debit_types'] = $saved;
	}
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
