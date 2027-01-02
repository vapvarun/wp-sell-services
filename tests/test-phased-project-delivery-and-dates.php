<?php
/**
 * A project in phases is paid, delivered and due phase by phase.
 *
 * It could be delivered and completed as a whole with nothing paid, a late phase could not be delivered by anyone,
 * a late project never completed, and the due date ran before the buyer had paid.
 *
 * Run: wp eval-file tests/test-phased-project-delivery-and-dates.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\DeliveryService;
use WPSellServices\Services\MilestoneService;
use WPSellServices\Services\OrderWorkflowManager;

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

$f     = wpss_test_fixtures();
$ms    = new MilestoneService();
$ago   = static fn( int $days ) => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
$set   = static fn( int $id, array $data ) => $wpdb->update( $f->orders_t, $data, array( 'id' => $id ) );
$project  = static fn( array $more = array() ) => ( $f->order )( $more + array( 'platform' => 'request', 'total' => 0, 'subtotal' => 0, 'started_at' => $ago( 10 ), 'delivery_deadline' => $ago( 1 ) ) );
$phase    = static fn( int $parent, int $n, array $more = array() ) => ( $f->order )(
	$more + array(
		'platform'          => MilestoneService::ORDER_TYPE,
		'platform_order_id' => $parent,
		'status'            => 'pending_payment',
		'payment_status'    => 'pending',
		'paid_at'           => null,
		'created_at'        => $ago( 10 ),
		'delivery_deadline' => $ago( 7 ),
		'meta'              => wp_json_encode( array( 'title' => "Phase {$n}", 'sort_order' => $n, 'is_contract_milestone' => true ) ),
	)
);

$timeline = static function ( int $id ): string {
	ob_start();
	wpss_get_template( 'order/timeline.php', array( 'wpss_order' => wpss_get_order( $id ) ) );
	return (string) ob_get_clean();
};

// 1. Nothing is delivered or completed on the project itself.
$parent = $project();
$one    = $phase( $parent, 1 );
$two    = $phase( $parent, 2 );

$service = new DeliveryService();
wp_set_current_user( $f->vendor );
$check( 'the project cannot be delivered as a whole', false === $service->submit( $parent, 'All done', array() ) && 'in_progress' === wpss_get_order( $parent )->status );
$check( 'and the seller is told where to deliver', false !== strpos( $service->get_last_error(), 'phase by phase' ) );

$request = new WP_REST_Request( 'POST', "/wpss/v1/orders/{$parent}/deliver" );
$request->set_param( 'message', 'All done' );
$check( 'REST refuses it too', rest_do_request( $request )->is_error() && 'in_progress' === wpss_get_order( $parent )->status );

$actions = rest_do_request( new WP_REST_Request( 'GET', "/wpss/v1/orders/{$parent}" ) )->get_data();
$check( 'REST does not offer deliver on it', ! in_array( 'deliver', $actions['available_actions'] ?? $actions['actions'] ?? array( 'deliver' ), true ) );

// 2. Not late before the buyer paid; the days count from the payment.
( new OrderWorkflowManager() )->check_late_orders();
$check( 'an unpaid project is not marked late', 'in_progress' === wpss_get_order( $parent )->status );

$check( 'the timeline does not say "Work started" yet', str_contains( $timeline( $parent ), 'Order placed' ) && ! str_contains( $timeline( $parent ), 'Work started' ) );

$set( $one, array( 'payment_status' => 'paid', 'paid_at' => current_time( 'mysql', true ) ) );
$ms->start_paid_phase( $one );
$due = wpss_get_order( $one )->delivery_deadline->getTimestamp();
$check( 'the three days of the phase start with the payment', abs( $due - ( time() + 3 * DAY_IN_SECONDS ) ) < 120 );
$check( 'the project is due when its paid phase is', wpss_get_order( $parent )->delivery_deadline && $due === wpss_get_order( $parent )->delivery_deadline->getTimestamp() );

$check( 'and says it after the first payment', str_contains( $timeline( $parent ), 'Work started' ) );

// 3. A late phase can be delivered, and the project closes after the last one.
$set( $one, array( 'delivery_deadline' => $ago( 1 ) ) );
( new OrderWorkflowManager() )->check_late_orders();
$check( 'the overdue phase is late', 'late' === wpss_get_order( $one )->status );
$notices = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, message FROM {$wpdb->prefix}wpss_notifications WHERE type = 'order_late' AND user_id IN ( %d, %d )", $f->vendor, $f->buyer ) ); // phpcs:ignore WordPress.DB
$check( 'seller and buyer are each told once, with the phase name', 2 === count( $notices ) && 2 === count( array_unique( array_column( $notices, 'user_id' ) ) ) && 2 === count( preg_grep( '/Phase 1/', array_column( $notices, 'message' ) ) ) );
$check( 'the seller can still deliver it', ! empty( $ms->submit( $one, $f->vendor, 'Here it is' )['success'] ) && 'pending_approval' === wpss_get_order( $one )->status );

$check( 'a delivered phase waits for the buyer: the project has no due date and is not late', null === wpss_get_order( $parent )->delivery_deadline && ! wpss_is_order_late( wpss_get_order( $parent ) ) );

$ms->request_revision( $one, $f->buyer, 'Please change the colour' );
$check( 'a revision gets the days of the phase again', wpss_get_order( $one )->delivery_deadline->getTimestamp() > time() + 2 * DAY_IN_SECONDS );
$ms->submit( $one, $f->vendor, 'Changed' );
$ms->approve( $one, $f->buyer );
$check( 'between two phases the project has no due date', null === wpss_get_order( $parent )->delivery_deadline && 'in_progress' === wpss_get_order( $parent )->status );

$set( $two, array( 'payment_status' => 'paid', 'paid_at' => current_time( 'mysql', true ) ) );
$ms->start_paid_phase( $two );
$set( $parent, array( 'status' => 'late' ) );
$ms->submit( $two, $f->vendor, 'Phase two' );
$ms->approve( $two, $f->buyer );
$check( 'the last approval completes even a late project', 'completed' === wpss_get_order( $parent )->status );
$credits = static fn( int $id ) => (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}wpss_wallet_transactions WHERE reference_id = %d AND type = 'order_earning'", $id ) );
$check( '  and leaves no +0.00 line in the wallet', 0 === $credits( $parent ) );

// 4. A fixed-price project with an extra phase is delivered itself: the extra phase does not complete it.
$fixed = $project( array( 'total' => 200, 'subtotal' => 200 ) );
$extra = $phase( $fixed, 1, array( 'status' => 'pending_approval', 'payment_status' => 'paid', 'started_at' => $ago( 2 ) ) );
$ms->approve( $extra, $f->buyer );
$check( 'an approved extra phase leaves the fixed-price project open', 'completed' === wpss_get_order( $extra )->status && 'in_progress' === wpss_get_order( $fixed )->status );

// 5. The update sets stuck projects free.
$late = $project( array( 'status' => 'late' ) );
$phase( $late, 1 );
$done = $project( array( 'status' => 'late' ) );
$phase( $done, 1, array( 'status' => 'completed', 'payment_status' => 'paid', 'completed_at' => $ago( 2 ) ) );
$ms->repair_contracts();
$check( 'a late project with an unpaid phase is open again, without a due date', 'in_progress' === wpss_get_order( $late )->status && null === wpss_get_order( $late )->delivery_deadline );
$check( 'a late project with every phase approved is completed', 'completed' === wpss_get_order( $done )->status );

// 6. A phase is known by its name.
$check( 'a phase has its own title', 'Phase 1' === wpss_get_order_title( wpss_get_order( $one ) ) );
$label = wpss_get_order_subject( wpss_get_order( $one ), 'admin' )['label'];
$check( 'the order screen names the phase and the order number people know', false !== strpos( $label, 'Phase 1' ) && false !== strpos( $label, wpss_get_order( $parent )->order_number ) );

// 7. Whatever status a project was left in, the app cannot deliver, approve or revise it as a whole.
$rest = static function ( string $method, string $path, int $user ) {
	wp_set_current_user( $user );
	return rest_do_request( new WP_REST_Request( $method, $path ) );
};
foreach ( array( 'revision_requested' => $f->vendor, 'pending_approval' => $f->buyer, 'delivered' => $f->buyer ) as $status => $user ) {
	$stuck = $project( array( 'status' => $status ) );
	$phase( $stuck, 1 );
	$offered = $rest( 'GET', "/wpss/v1/orders/{$stuck}", $user )->get_data()['available_actions'];
	$check( "a project left in {$status} offers no whole-project action", array() === array_intersect( array( 'deliver', 'complete', 'revision' ), $offered ) );
	if ( $user === $f->buyer ) {
		$check( '  and refuses complete and revision', $rest( 'POST', "/wpss/v1/orders/{$stuck}/complete", $user )->is_error() && ! $service->request_revision( $stuck, 'No' ) && $status === wpss_get_order( $stuck )->status );
	}
}

// 8. An old project waiting for approval is not completed by the daily sweep.
$waiting = $project( array( 'status' => 'pending_approval', 'updated_at' => $ago( 60 ) ) );
$phase( $waiting, 1 );
$wpdb->insert( $wpdb->prefix . 'wpss_deliveries', array( 'order_id' => $waiting, 'vendor_id' => $f->vendor, 'message' => 'Old', 'status' => 'pending', 'created_at' => $ago( 60 ) ) );
( new OrderWorkflowManager() )->auto_complete_orders();
$check( 'the sweep leaves a project with unpaid phases open', 'pending_approval' === wpss_get_order( $waiting )->status );
$wpdb->delete( $wpdb->prefix . 'wpss_deliveries', array( 'order_id' => $waiting ) );

// 9. Closed early (a dispute ruled for the seller, an admin): nobody is asked to pay the rest.
$closed = $project();
$paid   = $phase( $closed, 1, array( 'status' => 'in_progress', 'payment_status' => 'paid' ) );
$unpaid = $phase( $closed, 2, array( 'payment_method' => null ) );
$bank   = $phase( $closed, 3, array( 'payment_method' => 'offline' ) );
( new \WPSellServices\Services\OrderService() )->update_status( $closed, 'completed' );
$check( 'closing a project cancels its unpaid phase', 'completed' === wpss_get_order( $closed )->status && 'cancelled' === wpss_get_order( $unpaid )->status );
$check( '  leaves the paid one and the bank transfer on its way', 'in_progress' === wpss_get_order( $paid )->status && 'pending_payment' === wpss_get_order( $bank )->status );
$extra_unpaid = $phase( $fixed, 2, array( 'payment_method' => null ) );
( new MilestoneService() )->close_unpaid_phases( $fixed );
$check( '  and does not touch a fixed-price project', 'pending_payment' === wpss_get_order( $extra_unpaid )->status );

exit( $fails ? 1 : 0 );
