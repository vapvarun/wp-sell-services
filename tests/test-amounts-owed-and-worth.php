<?php
/**
 * Four figures people act on: a seller's debt, a refund still to be sent, what a phased project is worth, and
 * who has to answer a cancellation request (Basecamp 10638518547, 10638517156, 10636971835, 10638526041).
 *
 * Run: wp eval-file tests/test-amounts-owed-and-worth.php
 *
 * @package WPSellServices
 */

use WPSellServices\Models\ServiceOrder;
use WPSellServices\Services\EarningsService;
use WPSellServices\Services\OrderService;
use WPSellServices\Services\OrderWorkflowManager;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

global $wpdb;
$check = static function ( string $label, bool $ok, $got = null ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - got ' . wp_json_encode( $got ) ) . "\n";
};

$mail = array();
add_filter(
	'pre_wp_mail',
	static function ( $short, $atts ) use ( &$mail ) {
		$to = is_array( $atts['to'] ) ? $atts['to'][0] : $atts['to'];
		$mail[ $to ] = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $atts['message'] ) ) ) );
		return true;
	},
	10,
	2
);

$days     = 14;
$clearing = static function ( $value ) use ( &$days ) { return array( 'clearance_days' => $days ) + (array) $value; };
add_filter( 'option_wpss_payouts', $clearing, 99 );
add_filter( 'default_option_wpss_payouts', $clearing, 99 );

$f     = wpss_test_fixtures();
$cur   = wpss_get_currency();
$price = static fn( float $amount ): string => html_entity_decode( wp_strip_all_tags( wpss_format_price( $amount, $cur ) ) );

// 1. Money in clearance pays a debt first.
$ledger = static function ( float $credit, float $old ) use ( $f, $wpdb, $cur ): float {
	$wpdb->delete( $wpdb->prefix . 'wpss_wallet_transactions', array( 'user_id' => $f->vendor ) );
	foreach ( array( array( 'order_earning', $credit, 0 ), array( $old < 0 ? 'withdrawal' : 'order_earning', abs( $old ), 60 ) ) as $row ) {
		$wpdb->insert( $wpdb->prefix . 'wpss_wallet_transactions', array( 'user_id' => $f->vendor, 'type' => $row[0], 'amount' => $row[1], 'balance_after' => 0, 'currency' => $cur, 'description' => 'QA', 'reference_type' => 'qa', 'reference_id' => 1 + $row[2], 'status' => 'completed', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $row[2] * DAY_IN_SECONDS ) ) );
	}
	return round( (float) ( new EarningsService() )->get_summary( $f->vendor )['available_balance'], 2 );
};
$got = $ledger( 40.5, -100 );
$check( 'a seller $100 short with $40.50 clearing owes $59.50', -59.5 === $got, $got );
$got = $ledger( 40.5, -30 );
$check( 'when clearing money covers the debt, nothing is owed and nothing can be withdrawn', 0.0 === $got, $got );
$got = $ledger( 40.5, 25 );
$check( 'with no debt, clearing money is still held back', 25.0 === $got, $got );
$days = 0;
$got  = $ledger( 40.5, -100 );
$check( 'with no clearance days the debt is the same $59.50', -59.5 === $got, $got );
$days = 14;

// 2. A second refund sent by hand is added to the one not sent yet.
$order_id = ( $f->order )( array( 'status' => 'in_progress', 'payment_status' => 'paid', 'payment_method' => 'offline', 'transaction_id' => 'BANK-1', 'subtotal' => 100, 'total' => 100, 'platform_fee' => 10, 'vendor_earnings' => 90, 'paid_at' => current_time( 'mysql', true ) ) );
$owed     = static fn(): float => (float) wpss_get_order_provider()->get_item_meta( $order_id, OrderWorkflowManager::REFUND_PENDING_META );
$orders   = new OrderService();
$orders->apply_refund_status( $order_id, 10.1, ServiceOrder::STATUS_PARTIALLY_REFUNDED );
$check( 'one refund to send shows its own amount', 10.1 === $owed(), $owed() );
$orders->apply_refund_status( $order_id, 20.2, ServiceOrder::STATUS_PARTIALLY_REFUNDED );
$check( 'two unsent refunds show their sum', 30.3 === $owed(), $owed() );
wpss_get_order_provider()->update_item_meta( $order_id, OrderWorkflowManager::REFUND_PENDING_META, 0 ); // What "Mark refund sent" does.
$orders->apply_refund_status( $order_id, 5.0, ServiceOrder::STATUS_PARTIALLY_REFUNDED );
$check( 'after "Mark refund sent" the next refund shows only itself', 5.0 === $owed(), $owed() );
$orders->apply_refund_status( $order_id, null, ServiceOrder::STATUS_REFUNDED );
$check( 'refunding the rest leaves everything not sent yet, 69.70', 69.7 === $owed(), $owed() );
wpss_get_order_provider()->update_item_meta( $order_id, OrderWorkflowManager::REFUND_PENDING_META, 0 );

// A cancellation queues all that is left; nothing may put the same money on the list again.
$offline = static fn(): int => ( $f->order )( array( 'status' => 'in_progress', 'payment_status' => 'paid', 'payment_method' => 'offline', 'transaction_id' => 'BANK-1', 'subtotal' => 100, 'total' => 100, 'platform_fee' => 10, 'vendor_earnings' => 90, 'paid_at' => current_time( 'mysql', true ) ) );
$queued  = static fn( int $id ): float => (float) wpss_get_order_provider()->get_item_meta( $id, OrderWorkflowManager::REFUND_PENDING_META );
$id      = $offline();
$orders->apply_refund_status( $id, 30.0, ServiceOrder::STATUS_PARTIALLY_REFUNDED );
$orders->update_status( $id, 'cancelled' );
$check( 'an unsent $30, then cancelled: $100 to send', 100.0 === $queued( $id ), $queued( $id ) );
$check( 'no refund is offered on it, and one that is asked for is refused', ! wpss_order_is_refundable( wpss_get_order( $id ) ) && ! $orders->refund( $id, null, 'refunded' )['ok'] && ! $orders->refund( $id, 20.0, 'partially_refunded' )['ok'] && 100.0 === $queued( $id ), $queued( $id ) );
wp_set_current_user( $f->admin ); // Staff can force any status.
$id = $offline();
$orders->update_status( $id, 'cancelled' );
$orders->update_status( $id, 'refunded' );
$check( 'cancelled, then set to refunded by hand: still $100', 100.0 === $queued( $id ), $queued( $id ) );
$id = $offline();
$orders->update_status( $id, 'cancelled' );
$orders->update_status( $id, 'in_progress' );
$check( 'cancelled and restored: nothing to send for a live order', 0.0 === $queued( $id ), $queued( $id ) );
$orders->update_status( $id, 'cancelled' );
$check( 'cancelled, restored and cancelled again: still $100', 100.0 === $queued( $id ), $queued( $id ) );
$id = $offline();
$orders->apply_refund_status( $id, 60.0, ServiceOrder::STATUS_PARTIALLY_REFUNDED );
wpss_get_order_provider()->update_item_meta( $id, OrderWorkflowManager::REFUND_PENDING_META, 0 ); // $60 really sent.
foreach ( array( 'cancelled', 'in_progress', 'cancelled' ) as $status ) {
	$orders->update_status( $id, $status );
}
$check( '$60 sent, then cancelled twice: the other $40', 40.0 === $queued( $id ), $queued( $id ) );
$id = $offline();
$orders->apply_refund_status( $id, 30.0, ServiceOrder::STATUS_PARTIALLY_REFUNDED );
$orders->update_status( $id, 'cancelled' );
$orders->update_status( $id, 'in_progress' );
$check( 'restored with an earlier $30 not sent yet: the $30 stays', 30.0 === $queued( $id ), $queued( $id ) );

// A sample order completed for a real seller puts nothing in the wallet; a paid one does.
$credit = static function ( string $transaction ) use ( $f, $wpdb ): int {
	$id = ( $f->order )( array( 'status' => 'completed', 'payment_status' => 'paid', 'payment_method' => 'test', 'transaction_id' => $transaction, 'subtotal' => 100, 'total' => 100, 'platform_fee' => 10, 'vendor_earnings' => 90, 'paid_at' => current_time( 'mysql', true ) ) );
	( new WPSellServices\Services\CommissionService() )->record( $id );
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_wallet_transactions WHERE reference_type = 'order' AND reference_id = %d", $id ) );
};
$check( 'a real seller is not credited for a sample order', 0 === $credit( 'demo_txn_qa' ) && 1 === $credit( 'QA-REAL-1' ) );
wp_set_current_user( 0 );

// 3. A phased project shows the sum of its phases.
$paid     = array( 'status' => 'completed', 'payment_status' => 'paid', 'paid_at' => current_time( 'mysql', true ) );
$contract = wpss_test_milestone_contract( array( array( 'total' => 110 ) + $paid, array( 'total' => 220 ) + $paid, array( 'total' => 99, 'status' => 'rejected' ) ) );
$plain    = ( $f->order )( array( 'status' => 'completed', 'subtotal' => 45, 'total' => 45 ) );
$wpdb->update( $f->orders_t, array( 'status' => 'disputed' ), array( 'id' => $contract['parent'] ) );
$parent = wpss_get_order( $contract['parent'] );

foreach ( array( $contract['parent'], $plain ) as $id ) {
	$wpdb->insert( $wpdb->prefix . 'wpss_disputes', array( 'order_id' => $id, 'initiated_by' => $f->buyer, 'reason' => 'QAWORTH', 'description' => 'QA', 'status' => 'open', 'created_at' => current_time( 'mysql', true ) ) );
}
register_shutdown_function( static fn() => $wpdb->delete( $wpdb->prefix . 'wpss_disputes', array( 'reason' => 'QAWORTH' ) ) );

require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
wp_set_current_user( $f->admin );
$GLOBALS['hook_suffix'] = 'wpss-disputes'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$_GET                   = array( 's' => 'QAWORTH', 'orderby' => 'amount', 'order' => 'desc' );
$table                  = new WPSellServices\Admin\Tables\DisputesListTable();
$table->prepare_items();
$shown = array_map( static fn( $item ) => html_entity_decode( wp_strip_all_tags( $table->column_amount( $item ) ) ), $table->items );
$check( 'Disputes list: the project shows its phases, and sorts by them', array( $price( 330 ), $price( 45 ) ) === $shown, $shown );
$_GET = array();

$emails = new WPSellServices\Services\EmailService();
$to     = static fn( int $id ): string => get_userdata( $id )->user_email;
$emails->send_order_completed( $parent );
$check( 'Order completed email: both sides see the project total', str_contains( $mail[ $to( $f->vendor ) ] ?? '', $price( 330 ) ) && str_contains( $mail[ $to( $f->buyer ) ] ?? '', $price( 330 ) ), $mail );
$emails->send_order_completed( wpss_get_order( $plain ) );
$check( 'Order completed email: an ordinary order is unchanged', str_contains( $mail[ $to( $f->vendor ) ] ?? '', $price( 45 ) ), $mail );

wp_set_current_user( $f->buyer );
$html = html_entity_decode( wp_strip_all_tags( do_shortcode( '[wpss_my_orders]' ) ) );
$check( 'My orders: the project shows its phases and the ordinary order its total', str_contains( $html, $price( 330 ) ) && str_contains( $html, $price( 45 ) ) && ! str_contains( $html, $price( 0 ) ), $html );

$rest = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/orders/' . $contract['parent'] ) )->get_data();
$rest = $rest['data'] ?? $rest;
$check( 'API: formatted_total is the project total, total stays the stored amount', $price( 330 ) === html_entity_decode( wp_strip_all_tags( (string) ( $rest['formatted_total'] ?? '' ) ) ) && 0.0 === (float) ( $rest['total'] ?? -1 ), $rest['formatted_total'] ?? null );

// 4. Only the side that did not ask is told to answer.
$ask = static function ( int $requested_by ) use ( $f, $wpdb, $plain, $emails, &$mail, $to ): array {
	$wpdb->update( $f->orders_t, array( 'status' => 'cancellation_requested' ), array( 'id' => $plain ) );
	OrderService::write_meta_keys( $plain, array( 'cancellation_request' => array( 'requested_by' => $requested_by, 'reason' => 'other', 'note' => 'QA', 'requested_at' => current_time( 'mysql', true ) ) ) );
	$mail = array();
	$emails->send_cancellation_requested( wpss_get_order( $plain ) );
	return array( $mail[ $to( $f->buyer ) ] ?? '', $mail[ $to( $f->vendor ) ] ?? '' );
};
$told = static fn( string $body ): bool => str_contains( $body, 'Respond to request' ) && str_contains( $body, 'You can:' );

list( $buyer, $vendor ) = $ask( $f->buyer );
$check( 'buyer asked: the seller is told to answer', $told( $vendor ) && str_contains( $vendor, 'You have until' ), $vendor );
$check( 'buyer asked: the buyer is told who answers, with no choices', str_contains( $buyer, 'The vendor has until' ) && str_contains( $buyer, 'View order' ) && ! str_contains( $buyer, 'You can:' ) && ! str_contains( $buyer, 'You have until' ), $buyer );
list( $buyer, $vendor ) = $ask( $f->vendor );
$check( 'seller asked: the buyer is told to answer', $told( $buyer ), $buyer );
$check( 'seller asked: the seller only follows the order', '' !== $vendor && ! str_contains( $vendor, 'Respond to request' ) && ! str_contains( $vendor, 'You can:' ), $vendor );
