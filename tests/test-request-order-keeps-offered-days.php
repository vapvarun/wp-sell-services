<?php
/**
 * An order from a buyer request keeps the days the seller offered, after the brief and after a revision.
 *
 * Run: wp eval-file tests/test-request-order-keeps-offered-days.php
 *
 * @package WPSellServices
 */

use WPSellServices\Models\ServiceOrder;
use WPSellServices\Services\OrderService;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

$check = static function ( string $label, bool $ok, string $got = '' ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : " - got {$got}" ) . "\n";
};
$f       = wpss_test_fixtures();
$service = new OrderService();
$start   = gmdate( 'Y-m-d H:i:s' );

foreach ( array( 3, 14 ) as $days ) {
	$id = ( $f->order )( array( 'platform' => 'request', 'status' => 'pending_requirements', 'started_at' => $start, 'meta' => wp_json_encode( array( 'proposal_snapshot' => array( 'proposed_price' => 40, 'proposed_days' => $days ) ) ) ) );
	$check( "an offer of {$days} days counts {$days} (a revision reads the same)", $days === $service->get_delivery_days( ServiceOrder::find( $id ) ), (string) $service->get_delivery_days( ServiceOrder::find( $id ) ) );
	$service->set_deadline_on_requirements( $id, array(), array() );
	$due = $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT delivery_deadline FROM {$GLOBALS['wpdb']->prefix}wpss_orders WHERE id = %d", $id ) );
	$check( "confirming the brief sets the due date {$days} days after the start", gmdate( 'Y-m-d H:i:s', strtotime( "{$start} UTC +{$days} days" ) ) === $due, (string) $due );
}
$check( 'a package keeps its own days plus the add-on days', 6 === wpss_line_delivery_days( array( 'delivery_days' => 4 ), array( array( 'delivery_days_extra' => 2 ) ) ) );
$check( 'no days anywhere is still 7', 7 === wpss_line_delivery_days( array(), array() ) );
echo "done\n";
