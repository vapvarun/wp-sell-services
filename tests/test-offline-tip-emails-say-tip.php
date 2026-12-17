<?php
/**
 * The offline-payment emails for a tip talk about a tip, not about work starting (Basecamp 10589158634).
 *
 * Buyer, owner and vendor emails for an offline tip said "It starts as soon as your payment is confirmed" and
 * "we will email you when work can start", contradicting the tip page. A service order keeps that wording.
 * Read from the mail EmailService holds inside the transaction (never sent: it is rolled back).
 *
 * Run: wp eval-file tests/test-offline-tip-emails-say-tip.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;
$orders = $wpdb->prefix . 'wpss_orders';
$held   = new ReflectionProperty( \WPSellServices\Services\EmailService::class, 'held_mail' );

// The QA buyer and vendor (their addresses are not the admin's), so all three emails go out.
$vendor = 5;
$buyer  = 15;
if ( ! get_userdata( $vendor ) || ! get_userdata( $buyer ) ) {
	echo "SKIP  needs QA users 5 (vendor) and 15 (buyer)\n";
	return;
}

$send = static function ( string $platform ) use ( $wpdb, $orders, $vendor, $buyer, $held ): array {
	$wpdb->insert( $orders, array( 'order_number' => 'QA-OTE-' . wp_generate_password( 6, false ), 'customer_id' => $buyer, 'vendor_id' => $vendor, 'service_id' => 0, 'status' => 'pending_payment', 'platform' => $platform, 'payment_method' => 'offline', 'total' => 5, 'currency' => wpss_get_currency(), 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$held->setValue( null, array() );
	( new \WPSellServices\Services\EmailService() )->send_offline_order_placed( (int) $wpdb->insert_id );
	return array_map( static fn( $m ) => wp_strip_all_tags( (string) $m['email']['content'] ), $held->getValue() );
};

$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
try {
	$tip = $send( 'tip' );
	$all = implode( ' | ', $tip );
	$check( 'tip: three emails (buyer, owner, vendor)', 3 === count( $tip ), (string) count( $tip ) );
	$check( 'tip: no email says the work starts', false === stripos( $all, 'starts' ) && false === stripos( $all, 'work can start' ), substr( $all, 0, 300 ) );
	$check( 'tip: they say the vendor is credited', substr_count( $all, 'credited' ) >= 3, (string) substr_count( $all, 'credited' ) );
	$check( 'tip: the vendor is spoken to as "you", not "the vendor"', false === stripos( (string) end( $tip ), 'the vendor is credited' ) && false !== stripos( (string) end( $tip ), 'credited to you' ), (string) end( $tip ) );

	$service = implode( ' | ', $send( '' ) );
	$check( 'service order: keeps "It starts" wording', false !== stripos( $service, 'starts as soon as your payment is confirmed' ) && false !== stripos( $service, 'work can start' ) );
} finally {
	$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$held->setValue( null, array() );
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
