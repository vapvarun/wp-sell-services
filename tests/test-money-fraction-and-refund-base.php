<?php
/**
 * Money edges from the 2.1.0 fix audit (Basecamp 10618431846).
 *
 * 1. A withdrawal stores the amount it was checked at: whole minor units, never a fraction over the balance.
 * 2. A partial refund nets the split the order locked (fee + earnings), so a filtered
 *    wpss_commission_base_amount is honoured, not rebuilt from the unfiltered base.
 * 3. A Stripe Connect refund sends reverse_transfer and refund_application_fee true, and the
 *    wpss_stripe_refund_args filter can turn the fee refund off.
 *
 * The withdrawal row is written through the private writer only (no mail, notification or audit row)
 * and deleted at the end.
 *
 * Run: wp eval-file wp-content/plugins/wp-sell-services/tests/test-money-fraction-and-refund-base.php
 *
 * @package WPSellServices\Tests
 */

global $wpdb;

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

// 1. Withdrawal fraction: the private writer, then the REST route's 201 body.
$vendor = get_user_by( 'login', 'wpss_vendor_maya' );
if ( $vendor && ( new \WPSellServices\Services\EarningsService() )->count_open_withdrawals( $vendor->ID ) ) {
	echo "SKIP withdrawal checks: Maya already has an open withdrawal (another session's fixture)\n";
} elseif ( $vendor ) {
	// A fresh site (CI) has the demo vendor but no saved payout method; save one for the run, remove it after.
	$had_profile = '' !== \WPSellServices\Services\EarningsService::get_payout_profile( $vendor->ID )['method'];
	if ( ! $had_profile ) {
		$method  = (string) array_key_first( \WPSellServices\Services\EarningsService::get_withdrawal_methods() );
		$details = array_map( static fn( $field ) => 'email' === ( $field['type'] ?? '' ) ? 'payout@example.test' : 'test', \WPSellServices\Services\EarningsService::get_payout_fields( $method ) );
		$saved   = \WPSellServices\Services\EarningsService::save_payout_profile( $vendor->ID, $method, $details );
		$check( "fixture payout method saved ({$method}" . ( is_wp_error( $saved ) ? ': ' . $saved->get_error_message() : '' ) . ')', ! is_wp_error( $saved ) );
	}
	$service = new \WPSellServices\Services\EarningsService();
	// A fresh site's demo vendor has no balance; credit one above the minimum and remove it by reference after.
	$credited = (float) $service->get_summary( $vendor->ID )['available_balance'] < \WPSellServices\Services\EarningsService::get_min_withdrawal_amount() + 1;
	if ( $credited ) {
		wpss_insert_ledger_row( array( 'user_id' => $vendor->ID, 'type' => 'credit', 'amount' => \WPSellServices\Services\EarningsService::get_min_withdrawal_amount() + 50.25, 'description' => 'QA fraction balance', 'reference_type' => 'qa_fraction_balance', 'reference_id' => $vendor->ID ) );
	}
	$available = (float) $service->get_summary( $vendor->ID )['available_balance'];
	$writer    = new ReflectionMethod( $service, 'write_withdrawal' );
	$result = $writer->invoke( $service, $vendor->ID, $available + 0.004, '', array(), false );
	$id     = (int) ( $result['withdrawal_id'] ?? 0 );
	if ( $id ) {
		$stored = (string) $wpdb->get_var( $wpdb->prepare( "SELECT amount FROM {$wpdb->prefix}wpss_withdrawals WHERE id = %d", $id ) );
		$wpdb->delete( $wpdb->prefix . 'wpss_withdrawals', array( 'id' => $id ) );
		$check( "withdrawal of balance + 0.004 stores the balance ({$stored})", wpss_amount_to_minor_units( (float) $stored ) === wpss_amount_to_minor_units( $available ) && abs( (float) $stored - $available ) < 0.0001 );
		$check( 'returned amount has no fraction', abs( (float) $result['amount'] - $available ) < 0.0001 );
	} else {
		$check( 'withdrawal written (' . ( $result['code'] ?? '?' ) . ')', false );
	}

	// The 201 body is the stored row, not the posted amount. Mail is held and every row it writes is removed.
	add_filter( 'pre_wp_mail', '__return_true' );
	$floor = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$wpdb->prefix}wpss_notifications" );
	wp_set_current_user( $vendor->ID );
	$req = new WP_REST_Request( 'POST', '/wpss/v1/withdrawals' );
	$req->set_body_params( array( 'amount' => $available + 0.004, 'method' => \WPSellServices\Services\EarningsService::get_payout_profile( $vendor->ID )['method'] ) );
	$res  = rest_do_request( $req );
	$body = $res->get_data();
	$id   = (int) ( $body['id'] ?? 0 );
	wp_set_current_user( 0 );
	if ( $id ) {
		$wpdb->delete( $wpdb->prefix . 'wpss_withdrawals', array( 'id' => $id ) );
		$wpdb->delete( $wpdb->prefix . 'wpss_audit_log', array( 'object_type' => 'withdrawal', 'object_id' => $id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wpss_notifications WHERE id > %d AND user_id = %d AND type = 'withdrawal_requested'", $floor, $vendor->ID ) );
	}
	$check( 'POST /withdrawals answers 201', 201 === $res->get_status() );
	$check( "the 201 body has the stored amount ({$available}, got " . ( $body['amount'] ?? '?' ) . ')', isset( $body['amount_minor'] ) && wpss_amount_to_minor_units( $available ) === (int) $body['amount_minor'] && abs( (float) $body['amount'] - $available ) < 0.0001 );
	$check( 'the 201 body is the list shape (status, details, created_at)', isset( $body['status'], $body['details'], $body['created_at'], $body['vendor_id'] ) );
	if ( $credited ) {
		$wpdb->delete( $wpdb->prefix . 'wpss_wallet_transactions', array( 'reference_type' => 'qa_fraction_balance', 'reference_id' => $vendor->ID ) );
	}
	if ( ! $had_profile ) {
		delete_user_meta( $vendor->ID, 'wpss_payout_method' );
		delete_user_meta( $vendor->ID, 'wpss_payout_details' );
	}
} else {
	echo "SKIP no demo vendor\n";
}

// 2. Partial refund nets the locked split.
$order = (object) array(
	'total'           => 100.0,
	'refunded_amount' => 50.0,
	'commission_rate' => 10.0,
	'platform_fee'    => 8.0,  // A site filtered the base 100 down to 80: fee 8, earnings 72.
	'vendor_earnings' => 72.0,
	'currency'        => 'USD',
);
$net = new ReflectionMethod( \WPSellServices\Services\CommissionService::class, 'net_locked_breakdown' );
$half = $net->invoke( null, $order );
$check( "half refund: earnings 36.00 (got {$half['vendor_earnings']})", 36.0 === (float) $half['vendor_earnings'] );
$check( "half refund: fee 4.00 (got {$half['platform_fee']})", 4.0 === (float) $half['platform_fee'] );
$check( 'half refund: fee + earnings = kept base 40.00', 40.0 === (float) $half['order_total'] );
$order->refunded_amount = 0.0;
$full                   = $net->invoke( null, $order );
$check( 'no refund: the locked split unchanged (8 / 72, base 80)', 8.0 === (float) $full['platform_fee'] && 72.0 === (float) $full['vendor_earnings'] && 80.0 === (float) $full['order_total'] );

// 3. Stripe Connect refund flags.
$stripe  = new \WPSellServices\Integrations\Stripe\StripeGateway();
$connect = array(
	'currency'      => 'usd',
	'transfer_data' => array( 'destination' => 'acct_test' ),
);
$args    = $stripe->build_refund_args( 'pi_test', 10.0, '', $connect );
$check( 'Connect refund reverses the transfer', 'true' === ( $args['reverse_transfer'] ?? null ) );
$check( 'Connect refund returns the application fee', 'true' === ( $args['refund_application_fee'] ?? null ) );
$keep = static function ( array $a ): array {
	$a['refund_application_fee'] = false;
	return $a;
};
add_filter( 'wpss_stripe_refund_args', $keep );
$args = $stripe->build_refund_args( 'pi_test', 10.0, '', $connect );
remove_filter( 'wpss_stripe_refund_args', $keep );
$check( 'the filter can keep the fee (sent as "false")', 'false' === ( $args['refund_application_fee'] ?? null ) );
$plain = $stripe->build_refund_args( 'pi_test', 10.0, '', array( 'currency' => 'usd' ) );
$check( 'a non-Connect refund sends neither flag', ! isset( $plain['reverse_transfer'] ) && ! isset( $plain['refund_application_fee'] ) );

echo $fails ? "FAILED: {$fails}\n" : "ALL PASS\n";
