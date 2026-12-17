<?php
/**
 * A cancellation with reason "other" needs details, and a vendor's dispute of a cancellation carries
 * the buyer's reason (QA 10618432637, items 6 and 7).
 *
 * The rule lives in OrderService, so AJAX, REST and the cancel-order ability refuse the same thing the
 * modal does. The dispute flow is OrderService::dispute_cancellation(), used by both doors.
 *
 * Run: wp eval-file wp-content/plugins/wp-sell-services/tests/test-cancel-other-needs-details.php
 *
 * Every row this script creates is removed at the end.
 *
 * @package WPSellServices
 */

use WPSellServices\Services\OrderService;

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;
$orders      = $wpdb->prefix . 'wpss_orders';
$buyer       = get_user_by( 'login', 'wpss_buyer_ella' );
$vendor      = get_user_by( 'login', 'wpss_vendor_maya' );
$notif_floor = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$wpdb->prefix}wpss_notifications" );

if ( ! $buyer || ! $vendor ) {
	echo "SKIP  needs the QA personas (bin/qa-fixtures.sh)\n";
	return;
}

add_filter( 'pre_wp_mail', '__return_true' );

$seed = static function ( string $status ) use ( $wpdb, $orders, $buyer, $vendor ): int {
	$wpdb->insert(
		$orders,
		array(
			'order_number'   => 'WPSS-CANCEL-OTHER-' . wp_generate_password( 6, false ),
			'customer_id'    => $buyer->ID,
			'vendor_id'      => $vendor->ID,
			'service_id'     => 0,
			'platform'       => 'standalone',
			'total'          => 40.000,
			'currency'       => 'USD',
			'status'         => $status,
			'payment_status' => 'paid',
			'started_at'     => current_time( 'mysql' ),
			'created_at'     => current_time( 'mysql' ),
		)
	);
	return (int) $wpdb->insert_id;
};
$status = static fn( int $id ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$orders} WHERE id = %d", $id ) );

$ids     = array();
$service = new OrderService();

try {
	// Request (in progress): "other" with no details is refused, with details it goes through.
	$a     = $seed( 'in_progress' );
	$ids[] = $a;
	wp_set_current_user( $buyer->ID );
	$res = $service->request_cancellation( $a, $buyer->ID, 'other', '  ' );
	$check( 'request: "other" with blank details is refused', empty( $res['success'] ) && 'wpss_cancel_details_required' === ( $res['code'] ?? '' ) );
	$check( '  and the order is untouched', 'in_progress' === $status( $a ) );
	$res = $service->request_cancellation( $a, $buyer->ID, 'other', 'The brief changed completely.' );
	$check( 'request: "other" with details goes through', ! empty( $res['success'] ) && 'cancellation_requested' === $status( $a ) );

	// The vendor disputes it: the dispute description names the buyer's reason and details.
	wp_set_current_user( $vendor->ID );
	$dispute = $service->dispute_cancellation( $a, $vendor->ID );
	$desc    = (string) $wpdb->get_var( $wpdb->prepare( "SELECT description FROM {$wpdb->prefix}wpss_disputes WHERE id = %d", (int) ( $dispute['dispute_id'] ?? 0 ) ) );
	$check( 'dispute: opened', ! empty( $dispute['success'] ) && 'disputed' === $status( $a ) );
	$check( '  the description carries the buyer\'s details', str_contains( $desc, 'The brief changed completely.' ) );
	$check( '  and the buyer\'s reason', str_contains( $desc, wpss_get_cancellation_reason_label( 'other' ) ) );

	// Immediate cancel and the seller's request follow the same rule.
	$b     = $seed( 'pending' );
	$ids[] = $b;
	wp_set_current_user( $buyer->ID );
	$res = $service->cancel( $b, $buyer->ID, 'other', '' );
	$check( 'cancel: "other" with no details is refused', empty( $res['success'] ) && 'pending' === $status( $b ) );
	$res = $service->cancel( $b, $buyer->ID, 'changed_mind', '' );
	$check( 'cancel: a named reason needs no details', ! empty( $res['success'] ) );

	$c     = $seed( 'in_progress' );
	$ids[] = $c;
	wp_set_current_user( $vendor->ID );
	$res = $service->request_seller_cancellation( $c, $vendor->ID, 'other', '' );
	$check( 'seller request: "other" with no details is refused', empty( $res['success'] ) && 'in_progress' === $status( $c ) );
} finally {
	wp_set_current_user( 0 );
	foreach ( $ids as $id ) {
		$wpdb->delete( $wpdb->prefix . 'wpss_disputes', array( 'order_id' => $id ) );
		$wpdb->delete( $wpdb->prefix . 'wpss_conversations', array( 'order_id' => $id ) );
		$wpdb->delete( $wpdb->prefix . 'wpss_audit_log', array( 'object_type' => 'order', 'object_id' => $id ) );
		$wpdb->delete( $wpdb->prefix . 'wpss_order_meta', array( 'order_id' => $id ) );
		$wpdb->delete( $orders, array( 'id' => $id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wpss_notifications WHERE id > %d AND JSON_EXTRACT( data, '$.order_id' ) = %d", $notif_floor, $id ) );
	}
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
