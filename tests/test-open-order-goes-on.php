<?php
/**
 * An open order goes on by itself: after a partial refund (Basecamp 10641612456), and when the buyer of a
 * delivered phase never answers (Basecamp 10641846076).
 *
 * A partial refund froze the order: nobody could deliver or accept, and the vendor was never paid for the rest.
 * A delivered phase waited for its buyer without end, although the auto-complete setting said otherwise.
 *
 * Run: wp eval-file tests/test-open-order-goes-on.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/exit-on-fail.php';

use WPSellServices\Services\DeliveryService;
use WPSellServices\Services\DisputeService;
use WPSellServices\Services\MilestoneService;
use WPSellServices\Services\OrderService;
use WPSellServices\Services\OrderWorkflowManager;

global $wpdb;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$subjects = array();
$bodies   = array();
add_filter( 'pre_wp_mail', static function ( $short, array $atts ) use ( &$subjects, &$bodies ) { $subjects[] = $atts['subject']; $bodies[] = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $atts['message'] ) ) ) ); return true; }, 10, 2 );

$f       = wpss_test_fixtures();
$now     = gmdate( 'Y-m-d H:i:s' );
$ago     = static fn( float $days ) => gmdate( 'Y-m-d H:i:s', time() - (int) ( $days * DAY_IN_SECONDS ) );
$status  = static fn( int $id ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$f->orders_t} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
$earned  = static fn( int $id ) => (float) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(amount) FROM {$wpdb->prefix}wpss_wallet_transactions WHERE reference_type = 'order' AND reference_id = %d", $id ) ); // phpcs:ignore WordPress.DB
$make    = static fn( string $st, array $more = array() ) => ( $f->order )( $more + array( 'status' => $st, 'total' => 40, 'subtotal' => 40, 'platform_fee' => 4, 'vendor_earnings' => 36, 'commission_rate' => 10, 'payment_status' => 'paid', 'paid_at' => $now, 'started_at' => $now, 'delivery_deadline' => gmdate( 'Y-m-d H:i:s', time() + 5 * DAY_IN_SECONDS ) ) );
$refund  = static fn( int $id ) => ( new OrderService() )->refund( $id, 10.0, 'partially_refunded' );
$deliver = static fn( int $id ) => ( new DeliveryService() )->submit( $id, 'Done', array() );
wp_set_current_user( 0 ); // A webhook or cron: no admin rights to force a status.

// 1. Every open status survives a partial refund.
foreach ( array( 'pending_requirements', 'in_progress', 'late', 'revision_requested', 'pending_approval', 'on_hold', 'cancellation_requested' ) as $st ) {
	$id  = $make( $st );
	$res = $refund( $id );
	$check( "{$st}: still {$st} after a partial refund, 10 recorded", $res['ok'] && $st === $status( $id ) && $st === $res['status_after'] && 10.0 === (float) wpss_get_order( $id )->refunded_amount, $status( $id ) );
}
$done = $make( 'completed', array( 'completed_at' => $now ) );
$refund( $done );
$check( 'a completed order still reads partially refunded', 'partially_refunded' === $status( $done ) );
$groups = wpss_get_order_status_groups();
$check( '  and is counted under Completed, not Cancelled', in_array( 'partially_refunded', $groups['completed']['statuses'], true ) && ! in_array( 'partially_refunded', $groups['closed']['statuses'], true ) );

// 2. The work goes on and the vendor is paid their share of what is left.
$id       = $make( 'in_progress' );
$subjects = array();
$refund( $id );
$check( 'nobody gets an "in progress" mail again', ! preg_grep( '/in progress/i', $subjects ), implode( ' | ', $subjects ) );
$bodies = array();
$refund( $id );
$ten    = wpss_format_price( 10.0, (string) wpss_get_order( $id )->currency );
$twenty = wpss_format_price( 20.0, (string) wpss_get_order( $id )->currency );
$mail   = (string) current( preg_grep( '/sent back to you by hand/', $bodies ) );
$check( '  the second refund mail names this refund and the sum so far (Basecamp 10642389057)', false !== strpos( $mail, $ten . ' is sent back to you by hand' ) && false !== strpos( $mail, 'Refunded so far: ' . $twenty . ' of ' ) && false !== strpos( $mail, 'The order goes on.' ), $mail );
$bodies = array();
$refund( $done );
$mail = (string) current( preg_grep( '/sent back to you by hand/', $bodies ) );
$check( '  and so on a completed order, without "goes on"', false !== strpos( $mail, 'Refunded so far: ' . $twenty . ' of ' ) && false === strpos( $mail, 'goes on' ), $mail );
$check( 'a second partial refund adds up and the order is still open', 'in_progress' === $status( $id ) && 20.0 === (float) wpss_get_order( $id )->refunded_amount );
$check( 'the seller can deliver', $deliver( $id ) && 'pending_approval' === $status( $id ) );
$check( 'the buyer can accept', ( new DeliveryService() )->accept( $id ) && 'completed' === $status( $id ) );
$check( 'the vendor earns 18 of the 20 that stayed paid', 18.0 === round( $earned( $id ), 2 ), (string) $earned( $id ) );

// 3. The same after a dispute ruling.
$id       = $make( 'late' );
$disputes = new DisputeService();
$dispute  = $disputes->open( $id, (int) $f->buyer, 'other', 'Half of it is missing' );
$dispute  = is_array( $dispute ) ? (int) ( $dispute['dispute_id'] ?? 0 ) : (int) $dispute;
$check( 'fixture: the order is disputed', $dispute > 0 && 'disputed' === $status( $id ), $status( $id ) . ' ' . $disputes->last_error() );
$ok = $disputes->resolve( $dispute, DisputeService::RESOLUTION_PARTIAL_REFUND, 'Ten back', (int) $f->admin, 10.0 );
$check( 'a partial refund ruling puts the order back to late', $ok && 'late' === $status( $id ), $status( $id ) . ' ' . $disputes->last_error() );
$check( '  and it can be delivered, accepted and paid (27)', $deliver( $id ) && ( new DeliveryService() )->accept( $id ) && 27.0 === round( $earned( $id ), 2 ), (string) $earned( $id ) );

// The seller's completed mail names what the wallet gets (Basecamp 10642418527).
$id = $make( 'in_progress' );
$refund( $id );
$deliver( $id );
$bodies = array();
( new DeliveryService() )->accept( $id );
$cur  = (string) wpss_get_order( $id )->currency;
$mail = (string) current( preg_grep( '/will be released to your earnings/', $bodies ) );
$check( 'the completed mail says 27 and the refund of 10', 27.0 === round( $earned( $id ), 2 ) && false !== strpos( $mail, 'Payment of ' . wpss_format_price( 27.0, $cur ) ) && false !== strpos( $mail, 'Refunded -' . wpss_format_price( 10.0, $cur ) ), $mail );

// A payment method that cannot refund by itself: the buyer is not told the money is on its way (Basecamp 10642428453).
$told = array();
foreach ( array( 'offline', 'test-rail' ) as $method ) {
	$id     = $make( 'in_progress', array( 'payment_method' => $method, 'transaction_id' => '' ) );
	$bodies = array();
	( new OrderService() )->refund( $id, 10.0, 'partially_refunded', 'offline' === $method ? array() : array( 'settled_at_rail' => true ) );
	$told[ $method ] = implode( ' | ', preg_grep( '/_buyer,/', $bodies ) );
}
$check( 'offline: sent back by hand', false !== strpos( $told['offline'], 'sent back to you by hand' ) && false === strpos( $told['offline'], 'original payment method' ), $told['offline'] );
$check( '  a refund the gateway made keeps its text', false !== strpos( $told['test-rail'], 'on its way back to your original payment method' ), $told['test-rail'] );

// 4. A delivered phase completes by itself.
$orders_was = get_option( 'wpss_orders' );
$days       = static fn( int $n ) => update_option( 'wpss_orders', array_merge( (array) $orders_was, array( 'auto_complete_days' => $n ) ) );
$project    = ( $f->order )( array( 'platform' => 'request', 'total' => 0, 'subtotal' => 0, 'status' => 'in_progress', 'started_at' => $ago( 9 ), 'meta' => wp_json_encode( array( 'proposal_snapshot' => array( 'request_title' => 'New shop' ) ) ) ) );
$phase      = static fn( int $n, string $st, array $meta = array() ) => $make( $st, array( 'platform' => MilestoneService::ORDER_TYPE, 'platform_order_id' => $project, 'meta' => wp_json_encode( $meta + array( 'title' => "Phase {$n}", 'sort_order' => $n, 'is_contract_milestone' => true ) ) ) );
$sweep      = static fn() => ( new OrderWorkflowManager() )->auto_complete_orders();
$reminded   = static fn( int $id ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_notifications WHERE type = 'auto_complete_reminder' AND user_id = %d AND data LIKE %s", $f->buyer, '%"order_id":' . $id . '%' ) ); // phpcs:ignore WordPress.DB
$ms         = new MilestoneService();

try {
	$days( 3 );
	$one = $phase( 1, 'pending_approval', array( 'submitted_at' => $ago( 2.5 ) ) );
	$two = $phase( 2, 'pending_payment' );
	$wpdb->update( $f->orders_t, array( 'payment_status' => 'pending', 'paid_at' => null ), array( 'id' => $two ) );
	$check( 'the phase has a date', abs( strtotime( (string) wpss_get_auto_complete_at( wpss_get_order( $one ) ) . ' UTC' ) - ( time() + DAY_IN_SECONDS / 2 ) ) < 120 );
	$sweep();
	$sweep();
	$check( 'the buyer is reminded once, the day before', 1 === $reminded( $one ) && 'pending_approval' === $status( $one ), (string) $reminded( $one ) );
	$note = (string) $wpdb->get_var( $wpdb->prepare( "SELECT message FROM {$wpdb->prefix}wpss_notifications WHERE type = 'auto_complete_reminder' AND user_id = %d ORDER BY id DESC LIMIT 1", $f->buyer ) ); // phpcs:ignore WordPress.DB
	$check( '  by the phase name and the button that stops it', false !== strpos( $note, 'Phase 1' ) && false !== strpos( $note, 'Request changes' ), $note );
	$check( 'the next phase is still locked', $ms->is_locked( $two ) );

	OrderService::write_meta_keys( $one, array( 'submitted_at' => $ago( 3.1 ) ) );
	$days( 0 );
	$sweep();
	$check( 'auto-complete off: it waits for the buyer', 'pending_approval' === $status( $one ) && null === wpss_get_auto_complete_at( wpss_get_order( $one ) ) );
	$days( 3 );
	$sweep();
	$sweep();
	$check( 'after 3 days the phase completes', 'completed' === $status( $one ), $status( $one ) );
	$check( '  the vendor is paid once', 36.0 === round( $earned( $one ), 2 ), (string) $earned( $one ) );
	$check( '  the next phase opens and the project stays open', ! $ms->is_locked( $two ) && 'in_progress' === $status( $project ) );

	// A refund that is no ruling leaves the dispute, and so the order, open (order page and gateway webhook).
	foreach ( array( 'admin', 'stripe' ) as $origin ) {
		$id      = $make( 'in_progress' );
		$deliver( $id );
		$wpdb->update( $wpdb->prefix . 'wpss_deliveries', array( 'created_at' => $ago( 9 ) ), array( 'order_id' => $id ) );
		$dispute = $disputes->open( $id, (int) $f->buyer, 'other', 'Half of it is missing' );
		$dispute = is_array( $dispute ) ? (int) ( $dispute['dispute_id'] ?? 0 ) : (int) $dispute;
		$ctx     = array( 'origin' => $origin, 'settled_at_rail' => 'stripe' === $origin );
		$res     = ( new OrderService() )->refund( $id, 10.0, 'partially_refunded', $ctx );
		$check( "{$origin} refund during a dispute: the order stays disputed", $res['ok'] && 'disputed' === $status( $id ) && 'disputed' === $res['status_after'], $status( $id ) );
		( new OrderService() )->refund( $id, 5.0, 'partially_refunded', $ctx );
		$check( '  after a second one too', 'disputed' === $status( $id ) && 15.0 === (float) wpss_get_order( $id )->refunded_amount, $status( $id ) );
		$sweep();
		$check( '  and the job does not complete it or pay the seller', 'disputed' === $status( $id ) && 0.0 === $earned( $id ), $status( $id ) );
		$ok = $disputes->resolve( $dispute, DisputeService::RESOLUTION_PARTIAL_REFUND, 'Five more', (int) $f->admin, 5.0 );
		$check( '  the ruling then hands it back', $ok && 'pending_approval' === $status( $id ), $status( $id ) . ' ' . $disputes->last_error() );
	}

	// A refunded phase tells both sides, with its own and the project's name (Basecamp 10642418477).
	foreach ( array( 'partially_refunded' => 10.0, 'refunded' => null ) as $to => $sum ) {
		$paid   = $phase( 9, 'completed', array( 'title' => 'Phase nine' ) );
		$bodies = array();
		( new OrderService() )->refund( $paid, $sum, $to );
		$told = preg_grep( '/Project: New shop.*Phase: Phase nine.*Refund amount/', $bodies );
		$check( "a phase {$to}: buyer and seller are told once each", 2 === count( $told ), implode( ' | ', $bodies ) );
	}

	// 5. On an update nothing completes before the buyer had the full time.
	$old = $phase( 3, 'pending_approval', array( 'submitted_at' => $ago( 60 ) ) );
	$ms->restart_waiting_reviews();
	$sweep();
	$check( 'a phase delivered long before the update gets its full review time', 'pending_approval' === $status( $old ) && strtotime( (string) wpss_get_auto_complete_at( wpss_get_order( $old ) ) . ' UTC' ) > time() + 2 * DAY_IN_SECONDS );
	$check( '  and shows its real delivery date', $ago( 60 ) >= ( wpss_get_order( $old )->meta['submitted_at'] ?? '' ) );
	$ms->request_revision( $old, (int) $f->buyer, 'Please change it' );
	OrderService::write_meta_keys( $old, array( 'review_from' => $ago( 9 ) ) );
	$sweep();
	$check( 'a phase sent back for changes does not complete', 'revision_requested' === $status( $old ) );
	$bodies = array();
	$ms->submit( $old, (int) $f->vendor, 'Changed' );
	$mail = (string) current( preg_grep( '/Phase 3/', $bodies ) );
	$check( 'the delivery mail names Request changes and does not send the buyer to the chat', false !== strpos( $mail, 'Request changes' ) && ! preg_match( '/reply in chat|conversation thread/', implode( ' ', $bodies ) ), $mail );
	$sweep();
	$check( 'a new delivery starts the time again', 'pending_approval' === $status( $old ) && ! isset( wpss_get_order( $old )->meta['review_from'] ) );
} finally {
	update_option( 'wpss_orders', $orders_was );
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
