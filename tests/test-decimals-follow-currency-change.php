<?php
/**
 * Price decimal places follow a currency change the owner makes before the first order.
 *
 * A store saved once in USD keeps "Price decimal places" = 2. Switching to KWD (3) left it at 2, so
 * KWD prices showed two decimals. Places equal to the old currency's own were never customised and
 * now follow the new currency, on the settings form and in the setup wizard; places the owner set
 * themselves are kept. The currency lock is lifted by its filter, as on a store with no orders.
 *
 * Run: wp eval-file tests/test-decimals-follow-currency-change.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$saved_general = get_option( 'wpss_general' );
$saved_places  = get_option( 'wpss_decimal_places', null );
add_filter( 'wpss_currency_locked', '__return_false' );
$settings = new \WPSellServices\Admin\Settings();
$settings->register_settings(); // The sanitizers update_option() runs.
$currency = static function ( string $code ): void {
	update_option( 'wpss_general', array_merge( (array) get_option( 'wpss_general', array() ), array( 'currency' => $code ) ) );
};
$form = static function ( string $code, int $places ) use ( $currency ): void {
	// options.php saves the group in registration order: wpss_general, then wpss_decimal_places.
	$currency( $code );
	update_option( 'wpss_decimal_places', $places );
};

try {
	// 1. Setup wizard: the currency alone.
	$currency( 'USD' );
	update_option( 'wpss_decimal_places', 2 );
	$currency( 'KWD' );
	$check( 'wizard: USD 2 -> KWD shows three decimals', 3 === wpss_get_decimal_places(), (string) wpss_get_decimal_places() );
	$check( '  a KWD price reads 12.345', false !== strpos( wpss_format_price( 12.345 ), '12.345' ), wpss_format_price( 12.345 ) );

	// 2. Settings form: the same submit posts the old places back.
	$form( 'USD', 3 );
	$form( 'USD', 2 );
	$form( 'KWD', 2 );
	$check( 'form: USD 2 -> KWD saves 3', 3 === (int) get_option( 'wpss_decimal_places' ), (string) get_option( 'wpss_decimal_places' ) );

	// 3. Places the owner chose themselves are kept.
	$form( 'USD', 2 );
	$form( 'USD', 0 );
	$form( 'KWD', 0 );
	$check( 'form: an owner\'s own 0 stays 0 on a currency change', 0 === (int) get_option( 'wpss_decimal_places' ), (string) get_option( 'wpss_decimal_places' ) );
} finally {
	remove_filter( 'wpss_currency_locked', '__return_false' );
	remove_all_filters( 'sanitize_option_wpss_general' );
	remove_all_filters( 'sanitize_option_wpss_decimal_places' );
	update_option( 'wpss_general', $saved_general );
	null === $saved_places ? delete_option( 'wpss_decimal_places' ) : update_option( 'wpss_decimal_places', $saved_places );
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
