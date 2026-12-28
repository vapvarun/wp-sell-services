<?php
/**
 * The owner's maximum order amount refuses a tip, a proposal, a phase or an extension when it is
 * proposed, and never blocks one already agreed. Offline checks the same taxed total as the other
 * payment methods (Basecamp 10620427226, 10620427303).
 *
 * Run: wp eval-file tests/test-proposed-amount-maximum.php
 *
 * The limits and the tax are set in memory. Every row made here is deleted.
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

use WPSellServices\Integrations\Gateways\OfflineGateway;
use WPSellServices\Services\BuyerRequestService;
use WPSellServices\Services\ExtensionOrderService;
use WPSellServices\Services\MilestoneService;
use WPSellServices\Services\ProposalService;
use WPSellServices\Services\TippingService;

global $wpdb;
$check = static function ( string $label, bool $ok, $got = null ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - got ' . wp_json_encode( is_wp_error( $got ) ? $got->get_error_message() : $got ) ) . "\n";
};

$max = '100';
$min = '50';
$tax = array();
add_filter( 'pre_option_wpss_max_order_amount', static function ( $pre, $option, $fallback ) use ( &$max ) { return $max ?? $fallback; }, 99, 3 );
add_filter( 'pre_option_wpss_min_order_amount', static function ( $pre, $option, $fallback ) use ( &$min ) { return $min ?? $fallback; }, 99, 3 );
add_filter( 'pre_option_wpss_tax', static function () use ( &$tax ) { return $tax; }, 99 );
add_filter( 'pre_option_wbcom_tax_rules', static fn() => array(), 99 );
add_filter( 'pre_wp_mail', '__return_true', 99 );
add_filter( 'wpss_tipping_enabled', '__return_true', 99 );

$f = wpss_test_fixtures();
wpss_test_activate_vendor( $f->vendor );
$service = (int) wp_insert_post( array( 'post_type' => 'wpss_service', 'post_status' => 'draft', 'post_title' => 'QA maximum', 'post_author' => $f->vendor ) );
$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $service ) );
clean_post_cache( $service );
update_post_meta( $service, '_wpss_moderation_status', 'approved' );
update_post_meta( $service, '_wpss_packages', array( array( 'name' => 'Basic', 'price' => 95, 'delivery_days' => 3 ) ) );

register_shutdown_function(
	static function () use ( $wpdb, $f ) {
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}wpss_orders WHERE customer_id = %d", $f->buyer ) ) as $id ) {
			$wpdb->delete( $wpdb->prefix . 'wpss_extension_requests', array( 'order_id' => $id ) );
			$wpdb->delete( $wpdb->prefix . 'wpss_order_meta', array( 'order_id' => $id ) );
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}wpss_conversations WHERE order_id = %d", $id ) ) as $conversation ) {
				$wpdb->delete( $wpdb->prefix . 'wpss_messages', array( 'conversation_id' => $conversation ) );
			}
			$wpdb->delete( $wpdb->prefix . 'wpss_conversations', array( 'order_id' => $id ) );
			$wpdb->delete( $wpdb->prefix . 'wpss_orders', array( 'id' => $id ) );
		}
		$wpdb->delete( $wpdb->prefix . 'wpss_proposals', array( 'vendor_id' => $f->vendor ) );
		foreach ( array( $f->buyer, $f->vendor ) as $user ) {
			$wpdb->delete( $wpdb->prefix . 'wpss_notifications', array( 'user_id' => $user ) );
		}
	}
);

$order = static fn( array $columns ) => ( $f->order )( $columns + array( 'service_id' => $service ) );

// Tips.
$tips = new TippingService();
$done = $order( array( 'status' => 'completed' ) );
$r    = $tips->create_pending_tip_order( $done, 999999.0, $f->buyer );
$check( 'a 999,999 tip is refused', empty( $r['success'] ), $r );
$check( 'the refusal names the maximum', str_contains( (string) $r['message'], html_entity_decode( wp_strip_all_tags( wpss_format_price( 100 ) ) ) ) || str_contains( (string) $r['message'], wpss_format_price( 100 ) ), $r['message'] );
$r = $tips->create_pending_tip_order( $done, 5.0, $f->buyer );
$check( 'then a 5 tip works, below the 50 minimum', ! empty( $r['success'] ), $r );

// Phases.
$contract = $order( array( 'platform' => 'request', 'service_id' => 0, 'status' => 'in_progress' ) );
$phases   = new MilestoneService();
$r        = $phases->propose( $contract, $f->vendor, 'Big', 'QA', 100.01, 3 );
$check( 'a phase of 100.01 is refused', empty( $r['success'] ), $r );
$r = $phases->propose( $contract, $f->vendor, 'Exact', 'QA', 100.0, 3 );
$check( 'a phase of exactly 100 works', ! empty( $r['success'] ), $r );
$r = $phases->propose( $contract, $f->vendor, 'Agreed', 'QA', 500.0, 3, '', true );
$check( 'a phase of a contract already agreed is not refused', ! empty( $r['success'] ), $r );

// Extensions.
$active     = $order( array( 'status' => 'in_progress' ) );
$extensions = new ExtensionOrderService();
$r          = $extensions->create_extension_request( $active, 101.0, 2, $f->vendor, 'A long enough reason' );
$check( 'an extension of 101 is refused', empty( $r['success'] ), $r );
$r = $extensions->create_extension_request( $active, 10.0, 2, $f->vendor, 'A long enough reason' );
$check( 'an extension of 10 works', ! empty( $r['success'] ), $r );

// Proposals.
$proposals = new ProposalService();
$request   = static function () use ( $f ): int {
	wp_set_current_user( $f->buyer );
	return (int) ( new BuyerRequestService() )->create( array( 'title' => 'QA request', 'description' => 'QA request text', 'budget_min' => 50, 'budget_max' => 100 ) );
};
$fixed = static fn( float $price ) => array( 'description' => 'QA', 'price' => $price, 'delivery_days' => 3 );
$phase = static fn( float ...$amounts ) => array( 'description' => 'QA', 'contract_type' => 'milestone', 'milestones' => array_map( static fn( $a ) => array( 'title' => 'P', 'amount' => $a, 'days' => 2 ), $amounts ) );

$one = $request();
$r   = $proposals->submit( $one, $f->vendor, $fixed( 999999999.0 ) );
$check( 'a 999,999,999 proposal is refused with a reason', is_wp_error( $r ) && 'wpss_above_maximum' === $r->get_error_code(), $r );
$r = $proposals->submit( $one, $f->vendor, $phase( 60.0, 101.0 ) );
$check( 'a contract with one phase of 101 is refused', is_wp_error( $r ), $r );
$r = $proposals->submit( $one, $f->vendor, $phase( 80.0, 90.0 ) );
$check( 'phases of 80 and 90 work: the maximum is per payment', is_int( $r ) && $r > 0, $r );
$r = $proposals->update( (int) $r, array( 'contract_type' => 'fixed', 'price' => 200.0 ) );
$check( 'raising it to 200 is refused', is_wp_error( $r ), $r );
$r = $proposals->update( (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}wpss_proposals WHERE request_id = %d", $one ) ), array( 'contract_type' => 'fixed' ) );
$check( 'turning the two phases into one payment of 170 is refused, with no price sent', is_wp_error( $r ), $r );

// Sent under a higher maximum, accepted after the owner lowers it.
$two      = $request();
$max      = '1000';
$sent     = $proposals->submit( $two, $f->vendor, $fixed( 500.0 ) );
$max      = '100';
$edited   = $proposals->update( (int) $sent, array( 'description' => 'New words' ) );
$accepted = $proposals->accept( (int) $sent, $f->buyer );
$check( 'an older proposal can still be reworded', true === $edited, $edited );
$check( 'an older proposal can still be accepted', true === $accepted, $accepted );

// Nothing saved: a minimum of 5 and no maximum, as the settings screen and the app's settings route show.
$max = null;
$r   = $proposals->submit( $request(), $f->vendor, $fixed( 10001.0 ) );
$check( 'with nothing saved, a proposal of 10,001 works', is_int( $r ) && $r > 0, $r );
$min   = null;
$shown = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/settings' ) )->get_data();
$check( 'with nothing saved, the app reads 5 and no maximum', 5.0 === (float) $shown['min_order_amount'] && 0.0 === (float) $shown['max_order_amount'], $shown );
foreach ( array( array( 4.99, 'wpss_below_minimum' ), array( 5.0, '' ), array( 15000.0, '' ), array( 99999999.0, '' ), array( 100000000.0, 'wpss_above_maximum' ), array( INF, 'wpss_above_maximum' ) ) as list( $total, $code ) ) {
	$r = wpss_check_order_limits( $total );
	$check( "with nothing saved, checkout of {$total} is " . ( $code ? 'refused' : 'taken' ), $code === ( is_wp_error( $r ) ? $r->get_error_code() : '' ), $r );
}
$min = '0';
$check( 'with the minimum set to 0, checkout takes 1', null === wpss_check_order_limits( 1.0 ) );
$min = '50';
$max = '0';
$r   = $proposals->submit( $request(), $f->vendor, $fixed( 10001.0 ) );
$check( 'with the maximum set to 0 there is no limit', is_int( $r ) && $r > 0, $r );

// Tax counts: 95 + 10% is 104.50.
$max = '100';
$tax = array( 'enable_tax' => 1, 'tax_rate' => 10 );
$r   = $proposals->submit( $request(), $f->vendor, $fixed( 95.0 ) );
$check( 'a proposal of 95 plus 10% tax is refused', is_wp_error( $r ), $r );

wp_set_current_user( $f->buyer );
$offline = new OfflineGateway();
$r       = $offline->create_service_order( $service, 0, 1, array(), 'offline' );
$check( 'Offline refuses one service of 95 plus tax', is_wp_error( $r ) && 'wpss_above_maximum' === $r->get_error_code(), $r );
$row = array( 'service_id' => $service, 'package_id' => 0, 'quantity' => 1, 'addons' => array(), 'subtotal' => 95, 'total' => 95 );
update_user_meta( $f->buyer, '_wpss_cart', array( 'qa' => $row ) );
$r = $offline->open_pending_cart_orders( $f->buyer );
$check( 'Offline refuses a cart whose saved total is from before the tax', is_wp_error( $r ) && 'wpss_above_maximum' === $r->get_error_code(), $r );
$max = '104.50';
$r   = $offline->open_pending_cart_orders( $f->buyer );
$check( 'and takes it when the maximum is exactly the taxed total', is_array( $r ) && 1 === count( $r ), $r );

// An order in yen on a store in another currency: yen has no smaller unit, and the store's maximum is not in yen.
$tax    = array();
$max    = '100';
$in_yen = array( 'currency' => 'JPY', 'subtotal' => 5000, 'total' => 5000 );
$yen    = $order( $in_yen + array( 'status' => 'completed' ) );
$r      = $tips->create_pending_tip_order( $yen, 0.4, $f->buyer );
$check( 'a tip of 0.4 yen is refused, not saved as 0', empty( $r['success'] ), $r );
$r     = $tips->create_pending_tip_order( $yen, 150.6, $f->buyer );
$total = (float) $wpdb->get_var( $wpdb->prepare( "SELECT total FROM {$wpdb->prefix}wpss_orders WHERE id = %d", (int) ( $r['tip_order_id'] ?? 0 ) ) );
$check( 'then a tip of 150.6 yen works and is charged as 151', 151.0 === $total, array( $r, $total ) );
$r = $phases->propose( $order( $in_yen + array( 'platform' => 'request', 'service_id' => 0, 'status' => 'in_progress' ) ), $f->vendor, 'Tiny', 'QA', 0.4, 3 );
$check( 'a phase of 0.4 yen is refused', empty( $r['success'] ), $r );
$r = $extensions->create_extension_request( $order( $in_yen + array( 'status' => 'in_progress' ) ), 0.4, 2, $f->vendor, 'A long enough reason' );
$check( 'an extension of 0.4 yen is refused', empty( $r['success'] ), $r );
$r = $proposals->submit( $request(), $f->vendor, $phase( 50.0, 0.001 ) );
$check( 'a contract with a phase that rounds to nothing is refused', is_wp_error( $r ) && 'wpss_amount_too_small' === $r->get_error_code(), $r );

// Figures the arithmetic or the database cannot hold, with tax on and no maximum set.
$max = '0';
$tax = array( 'enable_tax' => 1, 'tax_rate' => 10 );
$big = $order( array( 'status' => 'completed' ) );
$job = $order( array( 'platform' => 'request', 'service_id' => 0, 'status' => 'in_progress' ) );
$ext = $order( array( 'status' => 'in_progress' ) );
foreach ( array( 100000000.0, 1.85e17, 1e30, INF, NAN ) as $huge ) {
	$check(
		"{$huge} is refused everywhere",
		empty( $tips->create_pending_tip_order( $big, $huge, $f->buyer )['success'] )
		&& empty( $phases->propose( $job, $f->vendor, 'Huge', 'QA', $huge, 3 )['success'] )
		&& empty( $extensions->create_extension_request( $ext, $huge, 2, $f->vendor, 'A long enough reason' )['success'] )
		&& ! is_int( $proposals->submit( $request(), $f->vendor, $fixed( $huge ) ) )
	);
}

// A price big enough to overflow is refused where every purchase is priced, before tax is worked out.
$huge = wp_insert_post( array( 'post_type' => 'wpss_service', 'post_status' => 'publish', 'post_title' => 'Huge price', 'post_author' => 1 ) );
foreach ( array( '99999999' => false, '1e20' => true ) as $price => $refused ) {
	update_post_meta( $huge, '_wpss_starting_price', $price );
	$line = \WPSellServices\Checkout\CheckoutIntentService::price_service_line( $huge, 0, 1, array() );
	$got  = is_wp_error( $line ) ? $line->get_error_code() : $line['total'];
	echo ( ( 'wpss_above_maximum' === $got ) === $refused && is_wp_error( $line ) === $refused ? 'PASS  ' : 'FAIL  ' ) . "a service priced {$price} is " . ( $refused ? 'refused' : 'sold' ) . ' - got ' . wp_json_encode( $got ) . "\n";
}
wp_delete_post( $huge, true );
