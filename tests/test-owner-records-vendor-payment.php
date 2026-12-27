<?php
/**
 * The owner can record money sent to a vendor who never asked (Basecamp 10638347068): the same writer,
 * ledger debit and checks as a requested withdrawal, and never the same money twice.
 *
 * Run: wp eval-file tests/test-owner-records-vendor-payment.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\EarningsService;

require_once __DIR__ . '/exit-on-fail.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;

$fails = 0;
$check = static function ( string $label, bool $ok, $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - ' . wp_json_encode( $detail ) ) . "\n";
	$fails += $ok ? 0 : 1;
};

$ledger  = $wpdb->prefix . 'wpss_wallet_transactions';
$table   = $wpdb->prefix . 'wpss_withdrawals';
$service = new EarningsService();
$users   = array();
$n       = 0;
$tag     = strtolower( wp_generate_password( 8, false ) );
$make    = static function ( float $cleared, float $clearing = 0.0 ) use ( &$users, &$n, $tag ): int {
	$id      = (int) wp_insert_user( array( 'user_login' => "wpss_own_{$tag}_" . ++$n, 'user_pass' => wp_generate_password( 20 ), 'user_email' => "own{$tag}{$n}@example.test", 'display_name' => "Own {$tag} {$n}" ) );
	$users[] = $id;
	foreach ( array( array( $cleared, 90 ), array( $clearing, 0 ) ) as $i => $credit ) {
		if ( $credit[0] ) {
			wpss_insert_ledger_row( array( 'user_id' => $id, 'type' => 'order_earning', 'amount' => $credit[0], 'reference_type' => "own_test_{$i}", 'reference_id' => $id, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $credit[1] * DAY_IN_SECONDS ) ) );
		}
	}
	return $id;
};
$debits  = static fn( int $id ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ledger} WHERE user_id = %d AND reference_type = 'withdrawal'", $id ) ); // phpcs:ignore WordPress.DB
$open    = static fn( int $id ): int => $service->count_open_withdrawals( $id );
$row     = static function ( int $id, string $view = '' ) use ( $service, $tag ): array {
	$list = $service->get_balances( array( 'view' => $view, 'search' => "Own {$tag}", 'limit' => 50 ) );
	return array_values( array_filter( $list['items'], static fn( $r ) => $r['vendor_id'] === $id ) )[0] ?? array();
};

$settings = static fn( $value ) => array( 'min_withdrawal' => 50, 'auto_withdrawal_enabled' => 0, 'clearance_days' => 14 ) + (array) $value;
add_filter( 'option_wpss_payouts', $settings );
add_filter( 'default_option_wpss_payouts', $settings );
$mails = array();
$grab  = static function ( $null, array $mail ) use ( &$mails ) {
	$mails[] = $mail;
	return true;
};
add_filter( 'pre_wp_mail', $grab, 10, 2 );
$requested = 0;
add_action( 'wpss_withdrawal_requested', static function () use ( &$requested ) { ++$requested; } );

try {
	$v = $make( 100, 40 );
	$b = $row( $v );
	$s = $service->get_summary( $v );
	$check( 'The list shows the summary figures', abs( $b['available'] - $s['available_balance'] ) < 0.001 && abs( $b['on_hold'] - $s['in_clearance'] ) < 0.001 && 100.0 === $b['available'], array( $b, $s ) );

	$over = $service->record_payment( $v, 100.01, 'other' );
	$check( 'A cent over the available balance is refused', 'insufficient_balance' === ( $over['code'] ?? '' ) && 0 === $debits( $v ), $over );
	$check( 'Zero, negative and NaN are refused', ! array_filter( array( 0.0, -5.0, NAN ), static fn( $a ) => ! empty( $service->record_payment( $v, $a, 'other' )['success'] ) ) );
	$check( 'An unknown method is refused', 'invalid_method' === ( $service->record_payment( $v, 10, 'made_up' )['code'] ?? '' ) );
	$check( 'A vendor cannot ask with Other', empty( $service->request_withdrawal( $v, 60, 'other', array() )['success'] ) );

	$mails = array();
	$paid  = $service->record_payment( $v, 30, 'other', 'Wise REF-77' );
	$check( 'Below the 50 minimum, no saved details: recorded', ! empty( $paid['success'] ), $paid );
	$stored = $service->get_withdrawal( (int) ( $paid['withdrawal_id'] ?? 0 ) );
	$check( '  completed, with method and reference', 'completed' === ( $stored['status'] ?? '' ) && 'other' === $stored['method'] && 'Wise REF-77' === $stored['admin_note'], $stored );
	$check( '  one debit; 70 left; 30 paid', 1 === $debits( $v ) && 70.0 === $row( $v )['available'] && 30.0 === $row( $v )['paid'], $row( $v ) );
	$check( '  one email, to the vendor, with the reference', 1 === count( $mails ) && str_contains( (string) $mails[0]['message'], 'Wise REF-77' ) && str_contains( (string) $mails[0]['message'], 'You have been paid' ) && ! str_contains( (string) $mails[0]['message'], 'request' ), array_column( $mails, 'subject' ) );
	$check( '  no "requested" event', 0 === $requested );

	$service->record_payment( $v, 70, 'other' );
	$twice = $service->record_payment( $v, 70, 'other' );
	$check( 'The full balance a second time is refused', 'insufficient_balance' === ( $twice['code'] ?? '' ) && 2 === $debits( $v ), $twice );

	// Refund after payment: the vendor owes, and nothing can be paid.
	wpss_insert_ledger_row( array( 'user_id' => $v, 'type' => 'order_reversal', 'amount' => -60, 'reference_type' => 'own_test_refund', 'reference_id' => $v ) );
	$check( 'Refund afterwards: owes, not payable', $row( $v, 'owes' ) && 0.0 === $row( $v )['available'] && empty( $service->record_payment( $v, 1, 'other' )['success'] ), $row( $v ) );

	$h = $make( 0, 25 );
	$check( 'All on hold: listed under On hold with a date, not payable', ! empty( $row( $h, 'hold' )['hold_until'] ) && ! $row( $h, 'ready' ) && empty( $service->record_payment( $h, 25, 'other' )['success'] ), $row( $h ) );

	$o = $make( 100 );
	$wpdb->insert( $table, array( 'vendor_id' => $o, 'amount' => 60, 'method' => 'bank_transfer', 'details' => '', 'status' => 'pending', 'created_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB
	$blocked = $service->record_payment( $o, 40, 'other' );
	$check( 'Open request: refused, the row points at it', 'pending_exists' === ( $blocked['code'] ?? '' ) && $row( $o )['open_request'] === (int) $wpdb->insert_id && ! $row( $o, 'ready' ), $blocked );

	$r       = $make( 100 );
	$reserve = static fn( float $x, int $id ): float => $id === $r ? $x + 100.0 : $x;
	add_filter( 'wpss_vendor_reserved_payouts', $reserve, 10, 2 );
	$flight = $service->record_payment( $r, 100, 'paypal' );
	$check( 'Money already in a PayPal batch: refused, no open request left behind', empty( $flight['success'] ) && 0 === $debits( $r ) && 0 === $open( $r ) && 0.0 === $row( $r )['available'], $flight );
	remove_filter( 'wpss_vendor_reserved_payouts', $reserve, 10 );

	// mark_paid() refusing after the row was written must not leave an open request.
	$calls = 0;
	$late  = static function ( float $x, int $id ) use ( $r, &$calls ): float {
		return $id === $r && ++$calls > 1 ? $x + 100.0 : $x;
	};
	add_filter( 'wpss_vendor_reserved_payouts', $late, 10, 2 );
	$lost = $service->record_payment( $r, 100, 'paypal' );
	remove_filter( 'wpss_vendor_reserved_payouts', $late, 10 );
	$check( 'Balance taken between the two steps: refused and nothing left open', empty( $lost['success'] ) && 0 === $debits( $r ) && 0 === $open( $r ), $lost );

	$call = static function ( int $user, string $verb, string $route, array $params = array() ) {
		wp_set_current_user( $user );
		$request = new WP_REST_Request( $verb, $route );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	};
	$admin = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );
	$body  = array( 'vendor_id' => $r, 'amount' => 40, 'method' => 'other', 'note' => 'API' );
	$check( 'REST: visitor 401, vendor 403, even for their own id', 401 === $call( 0, 'POST', '/wpss/v1/withdrawals', $body )->get_status() && 403 === $call( $r, 'POST', '/wpss/v1/withdrawals', $body )->get_status() );
	$check( 'REST: vendor cannot read balances', 403 === $call( $r, 'GET', '/wpss/v1/withdrawals/balances' )->get_status() );
	$check( 'REST: owner records 40', 201 === ( $res = $call( $admin, 'POST', '/wpss/v1/withdrawals', $body ) )->get_status() && 60.0 === $row( $r )['available'], $res->get_data() );
	// Rows of deleted accounts are kept under user 0: nobody to pay, and never one row for all of them.
	$entries = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$ledger} WHERE user_id = %d", $r ) ) ); // phpcs:ignore WordPress.DB
	foreach ( $entries as $entry ) {
		$wpdb->update( $ledger, array( 'user_id' => 0 ), array( 'id' => $entry ) ); // phpcs:ignore WordPress.DB
	}
	$all   = $service->get_balances( array( 'limit' => 500 ) )['items'];
	$minus = wpss_get_negative_ledger_balances( 500 );
	foreach ( $entries as $entry ) {
		$wpdb->update( $ledger, array( 'user_id' => $r ), array( 'id' => $entry ) ); // phpcs:ignore WordPress.DB
	}
	$check( 'A deleted seller is in no balance list', $entries && $all && ! array_filter( $all, static fn( $b ) => 1 > (int) $b['vendor_id'] ) && ! array_filter( $minus, static fn( $b ) => 1 > $b['user_id'] ) );
	$check( 'REST: owner reads balances', 200 === $call( $admin, 'GET', '/wpss/v1/withdrawals/balances' )->get_status() );
} finally {
	remove_filter( 'pre_wp_mail', $grab, 10 );
	foreach ( $users as $id ) {
		$wpdb->delete( $ledger, array( 'user_id' => $id ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( $table, array( 'vendor_id' => $id ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( $wpdb->prefix . 'wpss_notifications', array( 'user_id' => $id ) ); // phpcs:ignore WordPress.DB
		wp_delete_user( $id );
	}
}

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
exit( $fails ? 1 : 0 );
