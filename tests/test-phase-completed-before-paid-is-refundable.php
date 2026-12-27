<?php
/**
 * A phase the owner completes before it is paid saves its commission split with the credit, so a refund
 * takes the vendor's share back; the update repairs phases credited without one (Basecamp 10638587772).
 *
 * Run: wp eval-file tests/test-phase-completed-before-paid-is-refundable.php
 *
 * @package WPSellServices
 */

use WPSellServices\Database\SchemaManager;
use WPSellServices\Services\ManualPaymentService;
use WPSellServices\Services\MilestoneService;
use WPSellServices\Services\OrderService;

require_once __DIR__ . '/exit-on-fail.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;
$fails = 0;
$check = static function ( string $label, bool $ok, string $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - ' . $got ) . "\n";
	$fails += $ok ? 0 : 1;
};
add_filter( 'pre_wp_mail', '__return_true' );
$rate = static fn() => 10.0;
add_filter( 'wpss_commission_rate', $rate, 9999 );

$orders = $wpdb->prefix . 'wpss_orders';
$ledger = $wpdb->prefix . 'wpss_wallet_transactions';
$tag    = strtolower( wp_generate_password( 6, false ) );
$make   = static fn( string $who ): int => (int) wp_insert_user( array( 'user_login' => "qa_{$who}_{$tag}", 'user_pass' => wp_generate_password(), 'user_email' => "qa_{$who}_{$tag}@example.test" ) );
$vendor = $make( 'v' );
$buyer  = $make( 'b' );
$made   = array();
$wpdb->insert( $wpdb->prefix . 'wpss_vendor_profiles', array( 'user_id' => $vendor, 'display_name' => 'QA', 'status' => 'active' ) );

// $50 and $5 tax on top, completed by the owner while unpaid.
$phase = static function () use ( $wpdb, $orders, $vendor, $buyer, &$made ): int {
	$wpdb->insert( $orders, array( 'order_number' => 'QA-' . wp_generate_password( 8, false ), 'customer_id' => $buyer, 'vendor_id' => $vendor, 'service_id' => 0, 'platform' => MilestoneService::ORDER_TYPE, 'platform_order_id' => 0, 'status' => 'completed', 'payment_status' => 'pending', 'payment_method' => 'offline', 'subtotal' => 50, 'total' => 55, 'currency' => wpss_get_currency(), 'meta' => wp_json_encode( array( 'title' => 'QA', 'tax_amount' => 5, 'tax_included' => false ) ), 'created_at' => current_time( 'mysql', true ), 'completed_at' => current_time( 'mysql', true ) ) );
	$made[] = (int) $wpdb->insert_id;
	return (int) $wpdb->insert_id;
};
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$split = static fn( int $id ): string => implode( '/', array_map( static fn( $v ) => null === $v ? 'empty' : (string) (float) $v, $wpdb->get_row( $wpdb->prepare( "SELECT commission_rate, platform_fee, vendor_earnings FROM {$orders} WHERE id = %d", $id ), ARRAY_N ) ) );
$net   = static fn( int $id ): float => round( (float) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(amount) FROM {$ledger} WHERE reference_type LIKE 'order%%' AND reference_id = %d", $id ) ), 2 ); // A later refund is filed as order_refund_2.
// phpcs:enable
$settle = static fn( int $id ) => ( new ManualPaymentService() )->settle( $id, 'QA-CASH' );
$refund = static fn( int $id, ?float $amount ) => ( new OrderService() )->refund( $id, $amount, null === $amount ? 'refunded' : 'partially_refunded' );
// What 2.1.0 left behind: credited, but no split on the order.
$broken = static function () use ( $wpdb, $orders, $phase, $settle ): int {
	$id = $phase();
	$settle( $id );
	$wpdb->update( $orders, array( 'commission_rate' => null, 'platform_fee' => null, 'vendor_earnings' => null ), array( 'id' => $id ) );
	return $id;
};
$repair = static function (): void {
	$method = new ReflectionMethod( SchemaManager::class, 'backfill_phase_earnings' );
	$method->invoke( new SchemaManager() );
};

try {
	wp_set_current_user( 1 );
	$id = $phase();
	$settle( $id );
	$check( 'marked paid: the vendor is credited 45', 45.0 === $net( $id ), (string) $net( $id ) );
	$check( '  and the order says rate 10, commission 5, vendor 45', '10/5/45' === $split( $id ), $split( $id ) );
	$settle( $id );
	$check( '  and a second Mark as paid changes nothing', 45.0 === $net( $id ), (string) $net( $id ) );
	$refund( $id, 11.0 );
	$check( 'a part refund of 11 (a fifth) takes back 9', 36.0 === $net( $id ), (string) $net( $id ) );
	$refund( $id, null );
	$check( 'refunding the rest takes back the rest', 0.0 === $net( $id ), (string) $net( $id ) );

	// Paid the normal way (split locked), a fifth refunded before the work is approved, then completed.
	$early = $phase();
	$wpdb->update( $orders, array( 'status' => 'pending_payment' ), array( 'id' => $early ) );
	$settle( $early );
	$check( 'a phase paid first locks its split and credits nothing', '10/5/45' === $split( $early ) && 0.0 === $net( $early ), $split( $early ) . ' ' . $net( $early ) );
	$refund( $early, 11.0 );
	$wpdb->update( $orders, array( 'status' => 'completed' ), array( 'id' => $early ) );
	( new MilestoneService() )->credit_phase( $early );
	$check( '  part refunded before approval: the vendor is credited 36, not 45', 36.0 === $net( $early ), (string) $net( $early ) );
	$check( '  and the order says the same', '10/4/36' === $split( $early ), $split( $early ) );
	$refund( $early, null );
	$check( '  and refunding the rest leaves nothing', 0.0 === $net( $early ), (string) $net( $early ) );

	if ( method_exists( SchemaManager::class, 'backfill_phase_earnings' ) ) {
		$old   = $broken();
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ledger}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		add_filter( 'wpss_commission_rate', $new_rate = static fn() => 30.0, 10000 );
		$repair();
		remove_filter( 'wpss_commission_rate', $new_rate, 10000 );
		$check( 'the update fills an old one from its credit, not from today\'s rate', '10/5/45' === $split( $old ), $split( $old ) );
		$check( '  without a wallet row', $count === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ledger}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$repair();
		$check( '  and running it again changes nothing', '10/5/45' === $split( $old ), $split( $old ) );
		$refund( $old, null );
		$check( '  and a full refund now takes the 45 back', 0.0 === $net( $old ), (string) $net( $old ) );
		$repair();
		$check( 'a refunded one stays as the refund left it', 'empty/empty/empty' === $split( $old ), $split( $old ) );

		// Part refunded while broken: nothing came back then, so the vendor still holds the whole 45.
		$part = $broken();
		$refund( $part, 11.0 );
		$repair();
		$check( 'one part refunded before the update: vendor 45', '10/0/45' === $split( $part ), $split( $part ) );
		$refund( $part, null );
		$check( '  and refunding the rest takes all 45 back', 0.0 === $net( $part ), (string) $net( $part ) );
	} else {
		$check( 'the update repairs phases credited without a split', false, 'no repair step' );
	}
} finally {
	remove_filter( 'wpss_commission_rate', $rate, 9999 );
	foreach ( $made as $order_id ) {
		$wpdb->delete( $ledger, array( 'user_id' => $vendor, 'reference_id' => $order_id ) );
		$wpdb->delete( $orders, array( 'id' => $order_id ) );
	}
	$wpdb->delete( $wpdb->prefix . 'wpss_vendor_profiles', array( 'user_id' => $vendor ) );
	wp_set_current_user( 0 );
	wp_delete_user( $vendor );
	wp_delete_user( $buyer );
}

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
exit( $fails ? 1 : 0 );
