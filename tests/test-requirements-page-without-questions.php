<?php
/**
 * The requirements page of an order with nothing to fill in shows the order. It used to redirect after the theme
 * header was printed, so a buyer who paid for a service without questions got a broken page.
 *
 * Run: wp eval-file tests/test-requirements-page-without-questions.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
$table  = $wpdb->prefix . 'wpss_orders';
$fails  = 0;
$check  = static function ( string $label, bool $ok ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};
$users  = get_users( array( 'number' => 2, 'fields' => 'ID' ) );
$number = 'qa_req_' . wp_generate_password( 6, false, false );
$wpdb->insert( $table, array( 'order_number' => $number, 'customer_id' => $users[0], 'vendor_id' => $users[1], 'service_id' => 0, 'subtotal' => 50, 'total' => 50, 'currency' => 'USD', 'status' => 'in_progress', 'payment_method' => 'test', 'payment_status' => 'paid', 'platform' => 'standalone', 'created_at' => current_time( 'mysql', true ) ) );
$id     = (int) $wpdb->insert_id;
$stop   = static function () {
	throw new RuntimeException( 'redirected' );
};
$render = static function ( int $order_id ): string {
	$user_id = get_current_user_id();
	$level   = ob_get_level();
	ob_start();
	try {
		include wpss_locate_template( 'order/order-requirements.php' );
		return (string) ob_get_contents();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	} finally {
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
	}
};

add_filter( 'wp_redirect', $stop );
try {
	wp_set_current_user( (int) $users[0] );
	$html = $render( $id );
	$check( 'Order in progress: no redirect, the order itself is shown', 'redirected' !== $html && str_contains( $html, $number ) );
	$check( '  and not the form', ! str_contains( $html, 'wpss-requirements-page' ) );
	$wpdb->update( $table, array( 'status' => 'pending_requirements' ), array( 'id' => $id ) );
	wp_cache_flush_group( 'wpss_orders' );
	$check( 'Order waiting for requirements: the form is shown', str_contains( $render( $id ), 'wpss-requirements-page' ) );
} finally {
	remove_filter( 'wp_redirect', $stop );
	wp_set_current_user( 0 );
	$wpdb->delete( $table, array( 'id' => $id ) );
}

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
