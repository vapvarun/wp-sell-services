<?php
/**
 * The vendor's completion email and notification say a Stripe Connect share was paid to Stripe (Basecamp 10615768108).
 *
 * On a split order the vendor is paid at charge time; "released to your account / earnings" was wrong there.
 * Rolled back at the end.
 *
 * Run: wp eval-file tests/pro/test-connect-vendor-wording.php
 *
 * @package WPSellServices
 */

require_once dirname( __DIR__ ) . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;
$orders = $wpdb->prefix . 'wpss_orders';
if ( ! $wpdb->get_var( "SHOW COLUMNS FROM {$orders} LIKE 'connect_transfer_id'" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	echo "SKIP  no connect_transfer_id column (Pro schema not installed)\n";
	return;
}

$render = static function ( int $order_id ): string {
	$order         = wpss_get_order( $order_id );
	$recipient     = get_userdata( 1 );
	$email_heading = '';
	$base_color    = '#000';
	$is_customer   = false;
	$vendor_name   = 'V';
	$customer_name = 'B';
	$email         = null;
	ob_start();
	include dirname( __DIR__, 2 ) . '/templates/emails/order-completed.php';
	return (string) ob_get_clean();
};

$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
try {
	$row = array( 'customer_id' => 1, 'vendor_id' => 1, 'service_id' => 0, 'status' => 'completed', 'payment_status' => 'paid', 'total' => 100, 'vendor_earnings' => 90, 'currency' => wpss_get_currency(), 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) );
	$wpdb->insert( $orders, $row + array( 'order_number' => 'QA-CW-S' . wp_generate_password( 5, false ), 'connect_transfer_id' => 'acct_QA' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$split = (int) $wpdb->insert_id;
	$wpdb->insert( $orders, $row + array( 'order_number' => 'QA-CW-P' . wp_generate_password( 5, false ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$plain = (int) $wpdb->insert_id;

	$check( 'email, Connect order: says it was paid to Stripe', false !== strpos( $render( $split ), 'paid to your Stripe account' ) );
	$check( 'email, other order: keeps "released to your earnings"', false !== strpos( $render( $plain ), 'released to your earnings' ) );

	( new \WPSellServices\Services\NotificationService() )->notify_order_status( $split, 'completed', 'delivered' );
	$msg = (string) $wpdb->get_var( $wpdb->prepare( "SELECT message FROM {$wpdb->prefix}wpss_notifications WHERE user_id = 1 AND type = 'order_completed_vendor' ORDER BY id DESC LIMIT 1" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( 'notification, Connect order: says it was paid to Stripe', false !== strpos( $msg, 'paid to your Stripe account' ), substr( $msg, 0, 160 ) );
} finally {
	$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
