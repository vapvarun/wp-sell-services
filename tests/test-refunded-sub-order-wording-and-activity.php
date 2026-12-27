<?php
/**
 * A refunded tip, extra or phase says so with the amount (Basecamp 10638604921), and the order's activity
 * names who really completed it and lists every refund (Basecamp 10638604966).
 *
 * Run: wp eval-file tests/test-refunded-sub-order-wording-and-activity.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\MilestoneService;
use WPSellServices\Services\OrderService;
use WPSellServices\Services\OrderTimelineService;
use WPSellServices\Services\OrderWorkflowManager;

require_once __DIR__ . '/exit-on-fail.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;
$fails = 0;
$check = static function ( string $label, bool $ok, string $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' - ' . $got ) . "\n";
	$fails += $ok ? 0 : 1;
};
add_filter( 'pre_wp_mail', '__return_true' );

$orders = $wpdb->prefix . 'wpss_orders';
$tag    = strtolower( wp_generate_password( 6, false ) );
$make   = static fn( string $who ): int => (int) wp_insert_user( array( 'user_login' => "qa_{$who}_{$tag}", 'display_name' => "QA {$who} {$tag}", 'user_pass' => wp_generate_password(), 'user_email' => "qa_{$who}_{$tag}@example.test" ) );
$vendor = $make( 'vendor' );
$buyer  = $make( 'buyer' );
$made   = array();
$wpdb->insert( $wpdb->prefix . 'wpss_vendor_profiles', array( 'user_id' => $vendor, 'display_name' => 'QA', 'status' => 'active' ) );

$order = static function ( string $status, string $platform = 'standalone', int $parent = 0 ) use ( $wpdb, $orders, $vendor, $buyer, &$made ): int {
	$wpdb->insert( $orders, array( 'order_number' => 'QA-' . wp_generate_password( 8, false ), 'customer_id' => $buyer, 'vendor_id' => $vendor, 'service_id' => 0, 'platform' => $platform, 'platform_order_id' => $parent, 'status' => $status, 'payment_status' => 'paid', 'payment_method' => 'offline', 'transaction_id' => '', 'subtotal' => 50, 'total' => 50, 'vendor_earnings' => 45, 'platform_fee' => 5, 'commission_rate' => 10, 'currency' => wpss_get_currency(), 'meta' => wp_json_encode( array( 'title' => 'QA phase', 'extra_days' => 2 ) ), 'created_at' => current_time( 'mysql', true ), 'paid_at' => current_time( 'mysql', true ), 'completed_at' => 'completed' === $status ? current_time( 'mysql', true ) : null ) );
	$made[] = (int) $wpdb->insert_id;
	return (int) $wpdb->insert_id;
};
$page  = static function ( string $view, int $id, int $user ): string {
	wp_set_current_user( $user );
	ob_start();
	wpss_get_template( "order/{$view}-view.php", array( 'current_order' => wpss_get_order( $id ), 'user_id' => $user ) );
	return trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) ob_get_clean() ) ) );
};
$list  = static function ( int $id, int $user ): array {
	wp_set_current_user( $user );
	return array_map( static fn( array $e ): string => ( $e['actor']['name'] ?? 'System' ) . ': ' . $e['message'], ( new OrderTimelineService() )->get_timeline( $id ) );
};
$has   = static fn( array $lines, string $line ): bool => in_array( $line, $lines, true );
$price = static fn( float $amount ): string => wpss_format_price( $amount, wpss_get_currency() );
$owner = get_userdata( 1 )->display_name;

try {
	$parent = $order( 'completed' );

	foreach ( array( 'tip' => 'tip', 'extension' => 'extension', 'milestone' => MilestoneService::ORDER_TYPE ) as $view => $platform ) {
		$sub  = $order( 'completed', $platform, $parent );
		$text = $page( $view, $sub, $buyer );
		$check( "{$view}: nothing about a refund before there is one", ! str_contains( strtolower( $text ), 'refund' ), $text );

		wp_set_current_user( 1 );
		( new OrderService() )->refund( $sub, 20.0, 'partially_refunded', array( 'settled_at_rail' => true ) );
		foreach ( array( $buyer, $vendor ) as $viewer ) {
			$text = $page( $view, $sub, $viewer );
			$check( "{$view}: Partially refunded with 20", str_contains( $text, 'Partially refunded' ) && str_contains( $text, '-' . $price( 20 ) ), $text );
			$check( '  and not declined or unpaid', ! preg_match( "/declined|not sent yet|hasn't paid/", html_entity_decode( $text, ENT_QUOTES ) ), $text );
		}

		wp_set_current_user( 1 );
		( new OrderService() )->refund( $sub, null, 'refunded', array( 'settled_at_rail' => true ) );
		$text = $page( $view, $sub, $buyer );
		$check( "{$view}: Refunded with 50", str_contains( $text, 'Refunded' ) && str_contains( $text, '-' . $price( 50 ) ), $text );
	}

	// A paid extra cancelled with its refund still to send.
	$sub = $order( 'cancelled', 'extension', $parent );
	wpss_get_order_provider()->update_item_meta( $sub, OrderWorkflowManager::REFUND_PENDING_META, 50 );
	$text = $page( 'extension', $sub, $buyer );
	$check( 'cancelled extra with money to send: Refund on its way', str_contains( $text, 'Refund on its way' ) && ! str_contains( $text, 'declined' ), $text );
	$check( '  and its days stay: they were added', str_contains( $text, '+2 days added' ), $text );
	$sub = $order( 'cancelled', 'extension', $parent );
	$wpdb->update( $orders, array( 'payment_status' => 'pending', 'paid_at' => null ), array( 'id' => $sub ) );
	$text = $page( 'extension', $sub, $buyer );
	$check( 'an extra the buyer declined still says so, with no days added', str_contains( $text, 'Quote declined' ) && ! str_contains( $text, 'days added' ), $text );

	// The tip box on the main order.
	$box = static function ( callable $change, string $status = 'completed' ) use ( $order, $buyer ): string {
		$main = $order( 'completed' );
		$tip  = $order( $status, 'tip', $main );
		wp_set_current_user( 1 );
		$change( $tip );
		wp_set_current_user( $buyer );
		ob_start();
		wpss_get_template( 'order/order-view.php', array( 'order_id' => $main ) );
		return preg_match( '/wpss-tip-receipt__title">(.*?)<\/h3>/s', (string) ob_get_clean(), $m ) ? trim( html_entity_decode( $m[1], ENT_QUOTES ) ) : 'no tip box';
	};
	$rail = static fn( ?float $amount, string $status ) => static fn( int $tip ) => ( new OrderService() )->refund( $tip, $amount, $status, array( 'settled_at_rail' => true ) );
	foreach ( array(
		'Tip sent'                                       => $box( static fn() => null ),
		'Tip · Partially refunded -' . $price( 20 )      => $box( $rail( 20.0, 'partially_refunded' ) ),
		'Tip · Refunded -' . $price( 50 )                => $box( $rail( null, 'refunded' ) ),
		'Tip · Refund on its way ' . $price( 50 )        => $box( static fn( int $tip ) => ( new OrderService() )->refund( $tip, null, 'refunded' ) ),
		'Tip sent, payment awaiting confirmation'        => $box( static fn( int $tip ) => $wpdb->update( $orders, array( 'payment_status' => 'pending' ), array( 'id' => $tip ) ), 'pending_payment' ),
	) as $want => $got ) {
		$check( "tip box on the main order: {$want}", html_entity_decode( $want, ENT_QUOTES ) === $got, $got );
	}

	// Who completed it.
	foreach ( array( array( $buyer, "QA buyer {$tag}", $buyer ), array( 1, $owner, 1 ), array( 1, 'System', $buyer ), array( 0, 'System', 1 ) ) as list( $by, $name, $viewer ) ) {
		$id = $order( 'pending_approval' );
		wp_set_current_user( $by );
		( new OrderService() )->update_status( $id, 'completed' );
		$lines = $list( $id, $viewer );
		$check( "completed by {$by}, seen by {$viewer}: {$name}", $has( $lines, "{$name}: Order completed" ), implode( ' | ', $lines ) );
	}
	$lines = $list( $parent, 1 );
	$check( 'no record of who completed it: nobody is named', $has( $lines, 'System: Order completed' ), implode( ' | ', $lines ) );

	// Refund by hand: on its way, then sent, by the owner; one made at the store has no person.
	wp_set_current_user( 1 );
	( new OrderService() )->refund( $id, null, 'refunded' );
	do_action( 'wpss_order_refund_marked_sent', $id, 50.0, wpss_get_order( $id ) );
	$lines = $list( $id, 1 );
	$check( 'a refund by hand is listed once on its way and once sent', 1 === count( array_keys( $lines, $owner . ': Refund of ' . $price( 50 ) . ' on its way.', true ) ) && 1 === count( array_keys( $lines, $owner . ': Refund of ' . $price( 50 ) . ' sent.', true ) ) && ! preg_grep( '/Status changed to Refunded/', $lines ), implode( ' | ', $lines ) );
	( new OrderService() )->refund( $parent, 10.0, 'partially_refunded', array( 'settled_at_rail' => true ) );
	$lines = $list( $parent, 1 );
	$check( 'a refund made at the store is listed', $has( $lines, 'System: Refund of ' . $price( 10 ) . ' sent.' ), implode( ' | ', $lines ) );
} finally {
	wp_set_current_user( 0 );
	foreach ( $made as $row ) {
		$wpdb->delete( $orders, array( 'id' => $row ) );
		$wpdb->delete( $wpdb->prefix . 'wpss_wallet_transactions', array( 'reference_id' => $row, 'user_id' => $vendor ) );
		$wpdb->delete( $wpdb->prefix . 'wpss_audit_log', array( 'object_type' => 'order', 'object_id' => $row ) );
	}
	$wpdb->delete( $wpdb->prefix . 'wpss_vendor_profiles', array( 'user_id' => $vendor ) );
	wp_delete_user( $vendor );
	wp_delete_user( $buyer );
}

echo $fails ? "\n{$fails} FAILED\n" : "\nALL PASS\n";
exit( $fails ? 1 : 0 );
