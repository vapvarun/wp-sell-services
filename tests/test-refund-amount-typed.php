<?php
/**
 * A refund form refunds the amount typed, everything when left blank, and nothing when the amount makes no sense
 * (Basecamp 10620425976).
 *
 * Run: wp eval-file tests/test-refund-amount-typed.php
 *
 * Both doors: the admin order screen and the order action a seller can be allowed to use. Offline orders, so no
 * gateway is asked. Everything created is deleted.
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
$table = $wpdb->prefix . 'wpss_orders';
$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

require_once ABSPATH . 'wp-admin/includes/user.php';
$tag    = 'qa_rft_' . wp_generate_password( 5, false, false );
$vendor = (int) wp_insert_user( array( 'user_login' => $tag . '_v', 'user_pass' => wp_generate_password(), 'user_email' => $tag . '_v@example.test' ) );
$buyer  = (int) wp_insert_user( array( 'user_login' => $tag . '_b', 'user_pass' => wp_generate_password(), 'user_email' => $tag . '_b@example.test' ) );
$admin  = (int) current( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) ) );
$ids    = array();
$die    = static fn() => static function () {
	throw new RuntimeException( 'ajax sent' );
};
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', $die );
add_filter( 'pre_wp_mail', '__return_true' );

$order = static function ( ?float $refunded = null ) use ( $wpdb, $table, $tag, $vendor, $buyer, &$ids ): int {
	$wpdb->insert(
		$table,
		array(
			'order_number'    => $tag . count( $ids ),
			'customer_id'     => $buyer,
			'vendor_id'       => $vendor,
			'service_id'      => 0,
			'subtotal'        => 100,
			'total'           => 100,
			'currency'        => 'USD',
			'status'          => null === $refunded ? 'in_progress' : 'partially_refunded',
			'payment_method'  => 'offline',
			'payment_status'  => 'paid',
			'paid_at'         => current_time( 'mysql', true ),
			'refunded_amount' => $refunded,
			'vendor_earnings' => 90,
			'platform_fee'    => 10,
			'commission_rate' => 10,
			'platform'        => 'standalone',
			'created_at'      => current_time( 'mysql', true ),
		)
	);
	$ids[] = (int) $wpdb->insert_id;
	return (int) $wpdb->insert_id;
};
$screen = new \WPSellServices\Admin\OrderScreen();
$front  = new \WPSellServices\Frontend\AjaxHandlers();
$send   = static function ( string $door, int $id, array $amount ) use ( $screen, $front ): array {
	$_POST = 'admin' === $door
		? array( 'nonce' => wp_create_nonce( 'wpss_order_admin' ), 'order_id' => $id, 'status' => 'refunded' ) + $amount
		: array( 'nonce' => wp_create_nonce( 'wpss_order_action' ), 'order_id' => $id, 'order_action' => 'refund' ) + $amount;
	$_REQUEST = $_POST;
	ob_start();
	try {
		'admin' === $door ? $screen->ajax_update_status() : $front->order_action();
	} catch ( RuntimeException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
	}
	$answer = json_decode( (string) ob_get_clean(), true );
	$_POST  = $_REQUEST = array();
	return (array) $answer;
};
$state = static function ( int $id ) use ( $wpdb, $table ): string {
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT status, refunded_amount FROM {$table} WHERE id = %d", $id ) );
	return $row->status . ' ' . ( null === $row->refunded_amount ? '-' : (float) $row->refunded_amount );
};

try {
	wp_set_current_user( $admin );
	foreach ( array( 'admin', 'seller' ) as $door ) {
		foreach ( array( '-50', 'abc', '0', '100.01', '1e999', '50abc' ) as $typed ) {
			$id = $order();
			$r  = $send( $door, $id, array( 'refund_amount' => $typed ) );
			$check( "{$door}: \"{$typed}\" on 100 is refused and refunds nothing", empty( $r['success'] ) && 'in_progress -' === $state( $id ), $state( $id ) );
		}
		$r = $send( $door, $id = $order(), array( 'refund_amount' => '' ) );
		$check( "{$door}: blank refunds all of it", ! empty( $r['success'] ) && 'refunded 100' === $state( $id ), $state( $id ) . ' ' . wp_json_encode( $r ) );
		$send( $door, $id = $order(), array() );
		$check( "{$door}: no amount sent (the status menu) refunds all of it", 'refunded 100' === $state( $id ), $state( $id ) );
		$send( $door, $id = $order(), array( 'refund_amount' => '30.50' ) );
		$check( "{$door}: 30.50 refunds exactly that", 'partially_refunded 30.5' === $state( $id ), $state( $id ) );
		$r = $send( $door, $id = $order( 60 ), array( 'refund_amount' => '50' ) );
		$check( "{$door}: after 60 was refunded, 50 is refused", empty( $r['success'] ) && 'partially_refunded 60' === $state( $id ), $state( $id ) );
		$send( $door, $id, array( 'refund_amount' => '40' ) );
		$check( "{$door}:   and 40 completes the refund", 'refunded 100' === $state( $id ), $state( $id ) );
	}
} finally {
	wp_set_current_user( 0 );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	remove_filter( 'wp_die_ajax_handler', $die );
	remove_filter( 'pre_wp_mail', '__return_true' );
	foreach ( $ids as $id ) {
		$wpdb->delete( $table, array( 'id' => $id ) );
	}
	$wpdb->delete( $wpdb->prefix . 'wpss_wallet_transactions', array( 'user_id' => $vendor ) );
	wp_delete_user( $buyer );
	wp_delete_user( $vendor );
}

echo $fails ? "\n{$fails} FAILED\n" : "\nALL PASS\n";
