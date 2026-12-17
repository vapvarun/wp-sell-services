<?php
/**
 * An offline tip awaiting payment can be found and is described as a tip (Basecamp 10589163896, 10589158634).
 *
 * The admin Orders list showed service orders only by default, so an offline tip waiting to be marked paid
 * appeared under neither All nor Awaiting payment, and searching its TIP- number found nothing. The tip's
 * own page said "Work starts once it is confirmed".
 *
 * Seeds a parent order and an awaiting tip in a transaction rolled back at the end.
 *
 * Run: wp eval-file tests/test-admin-orders-show-awaiting-tips.php
 *
 * @package WPSellServices
 */

use WPSellServices\Admin\Tables\OrdersListTable;

require_once __DIR__ . '/exit-on-fail.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;
$orders = $wpdb->prefix . 'wpss_orders';
wp_set_current_user( 1 );
set_current_screen( 'toplevel_page_wpss-orders' );

$ids_in_list = static function ( array $get ): array {
	$_GET = $get;
	$table = new OrdersListTable();
	$table->prepare_items();
	$_GET = array();
	return array_map( static fn( $r ) => (int) ( is_array( $r ) ? $r['id'] : $r->id ), (array) $table->items );
};

$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
try {
	$row = array( 'customer_id' => 1, 'vendor_id' => 1, 'service_id' => 0, 'total' => 10, 'currency' => wpss_get_currency(), 'created_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ), 'updated_at' => current_time( 'mysql', true ) );
	$wpdb->insert( $orders, $row + array( 'order_number' => 'QA-AT-P' . wp_generate_password( 5, false ), 'status' => 'completed' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$parent = (int) $wpdb->insert_id;
	$number = 'TIP-QA' . strtoupper( wp_generate_password( 6, false ) );
	$wpdb->insert( $orders, $row + array( 'order_number' => $number, 'status' => 'pending_payment', 'platform' => 'tip', 'platform_order_id' => $parent, 'payment_method' => 'offline' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$tip = (int) $wpdb->insert_id;
	$wpdb->insert( $orders, $row + array( 'order_number' => 'TIP-QA-PAID' . wp_generate_password( 4, false ), 'status' => 'completed', 'platform' => 'tip', 'platform_order_id' => $parent ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$paid_tip = (int) $wpdb->insert_id;

	$check( 'default list (All) shows the awaiting tip', in_array( $tip, $ids_in_list( array() ), true ) );
	$check( 'Awaiting payment tab shows the awaiting tip', in_array( $tip, $ids_in_list( array( 'group' => 'awaiting' ) ), true ) );
	$check( 'a paid tip stays out of the default list (service orders only)', ! in_array( $paid_tip, $ids_in_list( array() ), true ) );
	$check( 'searching the TIP- number finds it', in_array( $tip, $ids_in_list( array( 's' => $number ) ), true ) );
	$check( 'the Tips type still lists it', in_array( $tip, $ids_in_list( array( 'suborder_type' => 'tip' ) ), true ) );

	$notice = wpss_offline_payment_notice( wpss_get_order( $tip ) );
	$check( 'the tip notice does not promise work', false === stripos( $notice, 'Work starts' ) && false !== stripos( $notice, 'tip' ), $notice );
	$check( 'a service order keeps its notice', false !== stripos( wpss_offline_payment_notice( (object) array( 'id' => $parent, 'platform' => '', 'service_id' => 0 ) ), 'Work starts' ) );
} finally {
	$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
