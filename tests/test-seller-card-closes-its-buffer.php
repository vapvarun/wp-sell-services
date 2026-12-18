<?php
/**
 * The Seller Card block never leaves an output buffer open (Basecamp 10545751709).
 *
 * render() started buffering before its two early returns (no user, unknown user), so a logged-out page
 * with an empty Seller Card kept a buffer open and the rest of the page could be swallowed.
 *
 * Run: wp eval-file tests/test-seller-card-closes-its-buffer.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

wp_set_current_user( 0 );
$block = new \WPSellServices\Blocks\SellerCard();

foreach ( array( 'no user, logged out' => 0, 'unknown user id' => PHP_INT_MAX ) as $label => $id ) {
	$level = ob_get_level();
	$out   = $block->render( array( 'userId' => $id ) );
	$after = ob_get_level();
	while ( ob_get_level() > $level ) {
		ob_end_clean();
	}
	$check( "{$label}: empty output", '' === $out );
	$check( "{$label}: buffer level unchanged", $after === $level, "{$level} -> {$after}" );
}

$vendor = (int) $GLOBALS['wpdb']->get_var( "SELECT user_id FROM {$GLOBALS['wpdb']->prefix}wpss_vendor_profiles WHERE status = 'active' LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$level  = ob_get_level();
$out    = $block->render( array( 'userId' => $vendor ) );
$check( 'a real vendor: renders a card and closes its buffer', '' !== trim( $out ) && ob_get_level() === $level );

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
