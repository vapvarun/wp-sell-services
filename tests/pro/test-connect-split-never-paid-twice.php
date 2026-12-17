<?php
/**
 * An order Stripe already split to the vendor is never also paid from the wallet (Basecamp 10615768108).
 *
 * Two doors used to pay the vendor twice:
 * (a) Connect switched off between checkout and the paid event: record_connect_settlement() returned
 *     early, so connect_transfer_id stayed empty and completion credited the wallet in full.
 * (b) Pro off (or failing) at completion: only Pro's listener wrote the offsetting debit.
 * The PaymentIntent now decides (a), and Free writes the offset itself, so (b) holds with Pro off.
 * (c) A tip on a split order: tips, extensions and milestones credit the wallet themselves and only fire
 *     wpss_commission_recorded, so Free's offset listens there (ponytail review of 3d0dc05f).
 *
 * The services under test open their own transactions, which commit any outer one, so this test deletes
 * the rows it made by hand in finally. Stripe is faked with pre_http_request.
 *
 * Run: wp eval-file tests/pro/test-connect-split-never-paid-twice.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\CommissionService;
use WPSellServicesPro\StripeConnect\ConnectPaymentProcessor;

require_once dirname( __DIR__ ) . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

if ( ! class_exists( ConnectPaymentProcessor::class ) ) {
	echo "SKIP  Pro Stripe Connect is not loaded\n";
	return;
}

global $wpdb;
$orders = $wpdb->prefix . 'wpss_orders';
$ledger = $wpdb->prefix . 'wpss_wallet_transactions';
$vendor = (int) $wpdb->get_var( "SELECT vendor_id FROM {$orders} WHERE vendor_id > 0 LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$pi     = 'pi_QA_' . wp_generate_password( 10, false );

// Stripe answers: the intent was split to acct_QA_SPLIT.
$fake = static function ( $pre, $args, $url ) use ( $pi ) {
	if ( false !== strpos( (string) $url, 'payment_intents/' . $pi ) ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'id' => $pi, 'status' => 'succeeded', 'transfer_data' => array( 'destination' => 'acct_QA_SPLIT' ) ) ),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
		);
	}
	return $pre;
};
add_filter( 'pre_http_request', $fake, 10, 3 );

$connect_option = 'wpss_pro_stripe_connect_enabled'; // ConnectPaymentProcessor::CONNECT_ENABLED_OPTION (private).
$was_enabled    = get_option( $connect_option );

$made = array();
try {
	$wpdb->insert( $orders, array( 'order_number' => 'QA-CS-' . wp_generate_password( 6, false ), 'customer_id' => 1, 'vendor_id' => $vendor, 'service_id' => 0, 'status' => 'completed', 'subtotal' => 100, 'total' => 100, 'currency' => wpss_get_currency(), 'payment_method' => 'stripe', 'payment_status' => 'paid', 'transaction_id' => $pi, 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$order_id = (int) $wpdb->insert_id;
	$made[]   = $order_id;

	// Door (a): the owner switched Connect off after the buyer paid a split charge.
	update_option( $connect_option, false );
	( new ConnectPaymentProcessor() )->record_connect_settlement( $order_id, $pi );
	$dest = (string) $wpdb->get_var( $wpdb->prepare( "SELECT connect_transfer_id FROM {$orders} WHERE id = %d", $order_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( '(a) Connect off: the split the intent records is still noted on the order', 'acct_QA_SPLIT' === $dest, "'{$dest}'" );

	// Door (b): Pro's listeners are gone when the order completes; Free's own offset listener stays.
	$saved_recorded = $GLOBALS['wp_filter']['wpss_commission_recorded'] ?? null;
	remove_all_actions( 'wpss_commission_recorded' );
	add_action( 'wpss_commission_recorded', array( CommissionService::class, 'offset_connect_split' ), 5, 3 );
	( new CommissionService() )->record( $order_id );
	( new CommissionService() )->record( $order_id ); // A replay.

	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT type, amount FROM {$ledger} WHERE reference_id = %d AND reference_type IN ( 'order', 'connect_transfer' )", $order_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$by   = array();
	foreach ( $rows as $r ) {
		$by[ $r->type ] = ( $by[ $r->type ] ?? 0 ) + 1;
		$net            = ( $net ?? 0.0 ) + ( in_array( $r->type, wpss_get_ledger_debit_types(), true ) ? -1 : 1 ) * (float) $r->amount;
	}
	$check( '(b) Pro off at completion: the credit is offset, the vendor nets 0 on the order', isset( $net ) && abs( $net ) < 0.001 && ! empty( $by['order_earning'] ), wp_json_encode( $rows ) );
	$check( '  exactly one credit and one offset after a replay', 1 === ( $by['order_earning'] ?? 0 ) && 1 === ( $by['connect_transfer'] ?? 0 ), wp_json_encode( $by ) );

	// Refund with Pro off: Stripe reclaimed the share (reverse_transfer), so the wallet, already at 0, is left alone.
	$wf      = new \WPSellServices\Services\OrderWorkflowManager();
	$results = new ReflectionProperty( \WPSellServices\Services\OrderWorkflowManager::class, 'refund_results' );
	$reverse = new ReflectionMethod( \WPSellServices\Services\OrderWorkflowManager::class, 'reverse_order_earnings' );
	$net_now = static fn() => (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE( SUM( CASE WHEN type IN ( " . wpss_get_ledger_debit_types_sql() . " ) THEN -amount ELSE amount END ), 0 ) FROM {$ledger} WHERE user_id = %d AND reference_id = %d", $vendor, $order_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$saved   = $GLOBALS['wp_filter']['wpss_should_reverse_vendor_earnings'] ?? null;
	remove_all_filters( 'wpss_should_reverse_vendor_earnings' );

	$results->setValue( null, array( $order_id => array( 'success' => true, 'transfer_reversed' => true ) ) );
	$reverse->invoke( $wf, $order_id, wpss_get_order( $order_id ) );
	$check( '(refund) Pro off, Stripe reclaimed the share: no wallet debit, the vendor still nets 0', abs( $net_now() ) < 0.001, (string) $net_now() );

	$results->setValue( null, array( $order_id => array( 'success' => true, 'transfer_reversed' => false ) ) );
	$reverse->invoke( $wf, $order_id, wpss_get_order( $order_id ) );
	$check( '(refund) the clawback failed: the share is recorded as a wallet debt', $net_now() < -0.001, (string) $net_now() );

	$results->setValue( null, array() );
	if ( null !== $saved ) {
		$GLOBALS['wp_filter']['wpss_should_reverse_vendor_earnings'] = $saved;
	}

	// (c) A tip Stripe split to the vendor: TippingService credits it and fires wpss_commission_recorded.
	$wpdb->insert( $orders, array( 'order_number' => 'QA-CS-TIP-' . wp_generate_password( 6, false ), 'customer_id' => 1, 'vendor_id' => $vendor, 'service_id' => 0, 'platform' => 'tip', 'status' => 'completed', 'subtotal' => 10, 'total' => 10, 'currency' => wpss_get_currency(), 'payment_method' => 'stripe', 'payment_status' => 'paid', 'transaction_id' => $pi, 'connect_transfer_id' => 'acct_QA_SPLIT', 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$tip_id = (int) $wpdb->insert_id;
	$made[] = $tip_id;
	wpss_insert_ledger_row( array( 'user_id' => $vendor, 'type' => \WPSellServices\Services\TippingService::TYPE_TIP, 'amount' => 9.0, 'reference_type' => 'order', 'reference_id' => $tip_id ) );
	do_action( 'wpss_commission_recorded', $tip_id, array( 'vendor_earnings' => 9.0 ), $vendor );
	$tip_net = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE( SUM( CASE WHEN type IN ( " . wpss_get_ledger_debit_types_sql() . " ) THEN -amount ELSE amount END ), 0 ) FROM {$ledger} WHERE user_id = %d AND reference_id = %d AND reference_type IN ( 'order', 'connect_transfer' )", $vendor, $tip_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( '(c) a split tip is offset too: the vendor nets 0 on it', abs( $tip_net ) < 0.001, (string) $tip_net );
} finally {
	if ( null !== ( $GLOBALS['wp_filter']['wpss_commission_recorded'] ?? null ) && isset( $saved_recorded ) ) {
		$GLOBALS['wp_filter']['wpss_commission_recorded'] = $saved_recorded;
	}
	foreach ( $made as $id ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$ledger} WHERE user_id = %d AND reference_id = %d AND ( reference_type IN ( 'order', 'tip', 'connect_transfer' ) OR reference_type LIKE 'order\\_refund\\_%%' )", $vendor, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->delete( $orders, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	( new \WPSellServices\Database\Repositories\VendorProfileRepository() )->sync_ledger_totals( $vendor );
	update_option( $connect_option, $was_enabled );
	remove_filter( 'pre_http_request', $fake, 10 );
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
