<?php
/**
 * A dispute ruling counts from what is still refundable, and records the refund that actually moved
 * (money uniformity audit #5, 2.1.0).
 *
 * A 100.00 order with 30.00 already refunded: a partial ruling of 80.00 is refused (only 70.00 is left),
 * and a full ruling records 70.00 on the dispute, the figure the buyer's and vendor's dispute card shows.
 *
 * Run: wp eval-file tests/test-dispute-ruling-refunds-what-is-left.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\DisputeService;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

global $wpdb;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$f        = wpss_test_fixtures();
$disputes = $wpdb->prefix . 'wpss_disputes';
$saved    = get_option( 'wpss_orders', array() );
update_option( 'wpss_orders', array_merge( (array) $saved, array( 'allow_disputes' => 1, 'dispute_window_days' => 14 ) ) );
wp_set_current_user( 1 );

$order = ( $f->order )(
	array(
		'status'          => 'in_progress',
		'payment_status'  => 'paid',
		'payment_method'  => 'offline',
		'total'           => 100.00,
		'subtotal'        => 100.00,
		'refunded_amount' => 30.00,
		'currency'        => 'USD',
	)
);

try {
	$service    = new DisputeService();
	$dispute_id = (int) $service->open( $order, $f->buyer, 'other', 'qa' );
	$check( 'a dispute opens on the order', $dispute_id > 0 );

	$refused = $service->resolve( $dispute_id, DisputeService::RESOLUTION_PARTIAL_REFUND, 'qa', 0, 80.00 );
	$error   = (string) $service->last_error();
	$check( 'a partial ruling of 80.00 is refused when 70.00 is left', false === $refused );
	$check( '  and the message names the 70.00 still refundable', str_contains( $error, wpss_format_price( 70.0, 'USD' ) ), $error );

	$ruled  = $service->resolve( $dispute_id, DisputeService::RESOLUTION_REFUND, 'qa', 0 );
	$stored = $wpdb->get_var( $wpdb->prepare( "SELECT refund_amount FROM {$disputes} WHERE id = %d", $dispute_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$check( 'a full ruling resolves the dispute', true === $ruled, (string) $service->last_error() );
	$check( '  and records 70.00, what actually went back, not the 100.00 total', null !== $stored && 70.0 === (float) $stored, var_export( $stored, true ) );
	$check( '  and the order is refunded to its total', wpss_amounts_match( wpss_get_order_refunded_amount( wpss_get_order( $order ) ), 100.0, 'USD' ) );
} finally {
	update_option( 'wpss_orders', $saved );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	$did = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$disputes} WHERE order_id = %d", $order ) );
	$wpdb->delete( $wpdb->prefix . 'wpss_dispute_messages', array( 'dispute_id' => $did ) );
	$wpdb->delete( $disputes, array( 'order_id' => $order ) );
	$wpdb->delete( $wpdb->prefix . 'wpss_order_meta', array( 'order_id' => $order ) );
	$wpdb->delete( $wpdb->prefix . 'wpss_conversations', array( 'order_id' => $order ) );
	$wpdb->delete( $wpdb->prefix . 'wpss_audit_log', array( 'object_type' => 'order', 'object_id' => $order ) );
	// phpcs:enable
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
