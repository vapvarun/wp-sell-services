<?php
/**
 * A store that never saved a minimum order amount sold for any price before 2.1.1. The update keeps that;
 * a saved figure stays, and a new store starts with 5.
 *
 * Run: wp eval-file tests/test-update-keeps-no-minimum.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - ' . wp_json_encode( $got ) ) . "\n";
	$fails += $ok ? 0 : 1;
};

$was_min     = get_option( 'wpss_min_order_amount', null );
$was_version = get_option( 'wpss_version' );

// A second process loads WordPress with the old version stored, which is what runs the update.
$after = static function ( string $version, ?string $saved ): string {
	null === $saved ? delete_option( 'wpss_min_order_amount' ) : update_option( 'wpss_min_order_amount', $saved );
	update_option( 'wpss_version', $version );
	return (string) WP_CLI::runcommand( 'eval \'$r = wpss_check_order_limits( 3.0 ); echo is_wp_error( $r ) ? $r->get_error_code() : "sold";\'', array( 'return' => true, 'launch' => true, 'exit_error' => false ) );
};

try {
	$got = $after( '2.1.0', null );
	$check( 'updated from 2.1.0 with no minimum saved: a 3.00 order is still taken', 'sold' === $got, $got );
	$got = $after( '2.1.0', '12' );
	$check( 'updated from 2.1.0 with 12 saved: the minimum stays', 'wpss_below_minimum' === $got, $got );
	$got = $after( WPSS_VERSION, null );
	$check( 'a store that starts on this version has the minimum of 5', 'wpss_below_minimum' === $got, $got );
} finally {
	null === $was_min ? delete_option( 'wpss_min_order_amount' ) : update_option( 'wpss_min_order_amount', $was_min );
	update_option( 'wpss_version', $was_version );
}

exit( $fails ? 1 : 0 );
