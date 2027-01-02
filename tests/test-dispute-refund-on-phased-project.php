<?php
/**
 * A refund ruling on a project paid in phases returns what the buyer paid on the phases, a withdrawn dispute does
 * not block a new one, and the admin sees what was delivered on a phase.
 *
 * The ruling refunded the project itself, whose own total is 0, so it always answered "already refunded in full".
 *
 * Run: wp eval-file tests/test-dispute-refund-on-phased-project.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\DisputeService;
use WPSellServices\Services\DisputeWorkflowManager;
use WPSellServices\Services\MilestoneService;

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_option_wpss_orders', static fn() => array( 'allow_disputes' => 1, 'dispute_window_days' => 14 ) );

$fails = 0;
$check = static function ( string $label, bool $ok, $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $got ? '' : ' - ' . wp_json_encode( $got ) ) . "\n";
	$fails += $ok ? 0 : 1;
};

$f       = wpss_test_fixtures();
$service = new DisputeService();
$ids     = array();
$project = static fn() => ( $f->order )( array( 'platform' => 'request', 'total' => 0, 'subtotal' => 0, 'status' => 'in_progress' ) );
$phase   = static fn( int $parent, int $n, float $total, string $status, array $more = array() ) => ( $f->order )(
	$more + array(
		'platform'          => MilestoneService::ORDER_TYPE,
		'platform_order_id' => $parent,
		'status'            => $status,
		'total'             => $total,
		'subtotal'          => $total,
		'currency'          => 'USD',
		'payment_method'    => 'pending_payment' === $status ? '' : 'offline', // An unpaid offline phase stays open for the owner to confirm.
		'payment_status'    => 'pending_payment' === $status ? 'pending' : 'paid',
		'meta'              => wp_json_encode( array( 'title' => "Phase {$n}", 'sort_order' => $n, 'is_contract_milestone' => true ) ),
	)
);
$open    = static function ( int $order ) use ( $service, $f, &$ids ): int {
	$id    = (int) $service->open( $order, $f->buyer, 'other', 'qa' );
	$ids[] = $id;
	return $id;
};
$form    = static function ( int $dispute, int $order ) use ( $wpdb ): string {
	$render = new ReflectionMethod( \WPSellServices\Admin\Admin::class, 'render_dispute_resolution_fields' );
	$admin  = ( new ReflectionClass( \WPSellServices\Admin\Admin::class ) )->newInstanceWithoutConstructor();
	ob_start();
	$render->invoke( $admin, ( new DisputeService() )->get( $dispute ), $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpss_orders WHERE id = %d", $order ) ), DisputeService::get_resolution_types(), 'qa' );
	return (string) ob_get_clean();
};
$sent    = static fn( int $id ): float => wpss_get_order_refunded_amount( wpss_get_order( $id ) );

wp_set_current_user( 1 );

try {
	// 1. One phase approved and paid out, one in work with 20 already returned, one unpaid.
	$parent = $project();
	$one    = $phase( $parent, 1, 90.0, 'completed', array( 'completed_at' => gmdate( 'Y-m-d H:i:s' ), 'platform_fee' => 9, 'vendor_earnings' => 81 ) );
	$two    = $phase( $parent, 2, 220.0, 'in_progress', array( 'refunded_amount' => 20.0 ) );
	$three  = $phase( $parent, 3, 40.0, 'pending_payment' );
	( new \WPSellServices\Services\CommissionService() )->record( $one );
	$balance = static fn(): float => (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE( SUM( amount ), 0 ) FROM {$wpdb->prefix}wpss_wallet_transactions WHERE reference_type = 'order' AND reference_id = %d", $one ) );

	$dispute = $open( $parent );
	$html    = $form( $dispute, $parent );
	$check( 'the decision form counts the money on the phases (90 + 200)', str_contains( $html, 'data-total="290"' ), $html ? substr( $html, strpos( $html, 'data-total' ), 30 ) : '' );
	$check( '  offers no partial refund of a whole project', ! str_contains( $html, 'value="partial_refund"' ) );
	$check( '  and links both paid phases, not the unpaid one', str_contains( $html, "order_id={$one}" ) && str_contains( $html, "order_id={$two}" ) && ! str_contains( $html, "order_id={$three}" ) );

	$check( '  the project itself shows no "Process refund, Full: 0.00" button, its phases do', ! wpss_order_is_refundable( wpss_get_order( $parent ) ) && wpss_order_is_refundable( wpss_get_order( $two ) ) );

	$partial = $service->resolve( $dispute, DisputeService::RESOLUTION_PARTIAL_REFUND, 'qa', 1, 10.0 );
	$check( 'a partial ruling on the project is refused and says where to do it', false === $partial && str_contains( $service->last_error(), 'paid in phases' ) && 20.0 === $sent( $two ), $service->last_error() );

	// A shop that holds one phase's money is asked first: nothing may move before that.
	$shop = static fn( $rail, $order ) => (int) $order->id === $two ? 'WooCommerce' : $rail;
	add_filter( 'wpss_order_money_rail', $shop, 99, 2 );
	$blocked = $service->resolve( $dispute, DisputeService::RESOLUTION_REFUND, 'qa', 1 );
	remove_filter( 'wpss_order_money_rail', $shop, 99 );
	$check( 'a phase paid through a shop: refused before any phase is refunded', false === $blocked && str_contains( $service->last_error(), 'WooCommerce' ) && 'completed' === wpss_get_order( $one )->status, $service->last_error() );

	$ruled = $service->resolve( $dispute, DisputeService::RESOLUTION_REFUND, 'qa', 1 );
	$check( 'a full refund ruling works', true === $ruled, $service->last_error() );
	$check( '  both paid phases are refunded in full', 'refunded' === wpss_get_order( $one )->status && 'refunded' === wpss_get_order( $two )->status && 90.0 === $sent( $one ) && 220.0 === $sent( $two ) );
	$check( '  the unpaid phase is cancelled', 'cancelled' === wpss_get_order( $three )->status, wpss_get_order( $three )->status );
	$check( '  the project is refunded and the dispute resolved with 290', 'refunded' === wpss_get_order( $parent )->status && 'resolved' === (string) $service->get( $dispute )->status && 290.0 === (float) $service->get( $dispute )->refund_amount, $service->get( $dispute )->refund_amount );
	$check( '  the seller no longer holds the earnings of the phase already paid out', abs( $balance() ) < 0.005, $balance() );
	$check( '  a second ruling moves nothing', false === $service->resolve( $dispute, DisputeService::RESOLUTION_REFUND, 'qa', 1 ) && 220.0 === $sent( $two ) );

	// 2. A phase that fails keeps the dispute open; asking again refunds only what is left.
	$parent = $project();
	$one    = $phase( $parent, 1, 50.0, 'completed' );
	$two    = $phase( $parent, 2, 60.0, 'in_progress' );
	$dispute = $open( $parent );
	$lock    = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ); // Another request is refunding phase 2.
	$name    = ( new ReflectionMethod( \WPSellServices\Services\OrderService::class, 'refund_lock_name' ) )->invoke( null, $two );
	$lock->get_var( $lock->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) );
	$half = $service->resolve( $dispute, DisputeService::RESOLUTION_REFUND, 'qa', 1 );
	$said = $service->last_error();
	$check( 'phase 2 cannot be refunded: the dispute and the project stay open', false === $half && 'open' === (string) $service->get( $dispute )->status && 'disputed' === wpss_get_order( $parent )->status );
	$check( '  and the admin reads which phase, and what already went back', str_contains( $said, 'Phase 2' ) && str_contains( $said, wpss_format_price( 50.0, 'USD' ) ), $said );
	$lock->get_var( $lock->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
	$check( '  trying again refunds the rest and closes it', $service->resolve( $dispute, DisputeService::RESOLUTION_REFUND, 'qa', 1 ) && 60.0 === (float) $service->get( $dispute )->refund_amount && 'refunded' === wpss_get_order( $parent )->status, $service->last_error() );

	// 3. Every phase refunded by hand first; and nothing paid at all.
	$parent = $project();
	$phase( $parent, 1, 50.0, 'refunded', array( 'payment_status' => 'refunded', 'refunded_amount' => 50.0 ) );
	$dispute = $open( $parent );
	$check( 'phases refunded by hand before: the ruling just closes the project', $service->resolve( $dispute, DisputeService::RESOLUTION_REFUND, 'qa', 1 ) && 'refunded' === wpss_get_order( $parent )->status, $service->last_error() );
	$parent = $project();
	$phase( $parent, 1, 50.0, 'pending_payment' );
	$dispute = $open( $parent );
	$check( 'nothing paid: refused with the reason', ! $service->resolve( $dispute, DisputeService::RESOLUTION_REFUND, 'qa', 1 ) && str_contains( $service->last_error(), 'Nothing has been paid' ), $service->last_error() );

	// 4. Withdrawn by its opener: a new dispute may be opened. Closed by the site team or decided: not.
	$order   = ( $f->order )( array( 'status' => 'in_progress', 'total' => 100.0 ) );
	$flow    = new DisputeWorkflowManager();
	$dispute = $open( $order );
	$check( 'an open dispute blocks a second one', ! $service->can_open_dispute( wpss_get_order( $order ) ) );
	wp_set_current_user( $f->buyer );
	$flow->cancel( $dispute, $f->buyer, 'fixed' );
	$check( 'after withdrawing, the buyer can open a new dispute', $service->can_open_dispute( wpss_get_order( $order ) ) );
	$again = $open( $order );
	$check( '  and it opens', $again > $dispute && 'disputed' === wpss_get_order( $order )->status, $service->last_error() );
	wp_set_current_user( 1 );
	$flow->cancel( $again, 1, 'closed by the team' );
	$check( 'a dispute the site team closed stays final', ! $service->can_open_dispute( wpss_get_order( $order ) ) );

	// 5. The admin page of a delivered phase.
	$parent = $project();
	$done   = $phase( $parent, 1, 50.0, 'completed', array( 'completed_at' => '2026-12-20 10:00:00', 'meta' => wp_json_encode( array( 'title' => 'Phase 1', 'submit_note' => 'Logo <b>files</b> attached', 'submitted_at' => '2026-12-19 09:00:00' ) ) ) );
	$todo   = $phase( $parent, 2, 50.0, 'in_progress' );
	$shown  = static function ( string $template, int $id ): string {
		ob_start();
		wpss_get_template( $template, array( 'wpss_order' => wpss_get_order( $id ), 'wpss_deliveries' => array(), 'wpss_viewer' => 'admin' ) );
		return (string) ob_get_clean();
	};
	$date = wpss_datetime_label( '2026-12-19 09:00:00' );
	$html = $shown( 'order/deliveries.php', $done );
	$check( 'the admin reads the note and date of a delivered phase', ! str_contains( $html, 'Nothing delivered yet' ) && str_contains( $html, 'Logo &lt;b&gt;files' ) && str_contains( $html, $date ) );
	$check( '  and the timeline dates "Delivered"', str_contains( $shown( 'order/timeline.php', $done ), $date ) );
	$check( '  a phase not delivered yet still says so', str_contains( $shown( 'order/deliveries.php', $todo ), 'Nothing delivered yet' ) );
} finally {
	foreach ( array_filter( $ids ) as $id ) {
		$wpdb->delete( $wpdb->prefix . 'wpss_disputes', array( 'id' => $id ) );
	}
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
exit( $fails ? 1 : 0 );
