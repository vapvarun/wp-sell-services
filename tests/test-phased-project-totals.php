<?php
/**
 * A project paid in phases shows its money and deliveries wherever the order is listed, not $0.00.
 *
 * Run: wp eval-file tests/test-phased-project-totals.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\MilestoneService;

require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
$fails = 0;
$check = static function ( string $label, bool $ok, string $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $got ? '' : " (got {$got})" ) . "\n";
	$fails += $ok ? 0 : 1;
};
$text = static fn( string $html ): string => trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $html ) ) ) );

$paid = array(
	'status'         => 'completed',
	'payment_status' => 'paid',
	'paid_at'        => current_time( 'mysql', true ),
);
$c    = wpss_test_milestone_contract( array( $paid, array(), array( 'status' => 'cancelled' ) ) );
$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpss_orders WHERE id = %d", $c['parent'] ) );
$phase = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpss_orders WHERE id = %d", $c['phases'][0] ) );
$svc  = new MilestoneService();

$model  = wpss_get_order( $c['parent'] );
$before = $wpdb->num_queries;
$totals = $svc->get_contract_totals_for( array( $row, $phase, $model ) );
$check( 'a page of orders is totalled in two queries at most', $wpdb->num_queries - $before <= 2, (string) ( $wpdb->num_queries - $before ) );
$check( 'only the contract is in the answer, the phase is not', array( $c['parent'] ) === array_keys( $totals ) );
$check( '100 agreed, 50 paid, 2 live phases', 100.0 === $totals[ $c['parent'] ]['total'] && 50.0 === $totals[ $c['parent'] ]['paid'] && 2 === $totals[ $c['parent'] ]['count'], wp_json_encode( $totals ) );
$check( 'the single reader says the same', $totals[ $c['parent'] ] === $svc->get_contract_totals( $c['parent'] ) );
$check( 'an empty page is an empty answer', array() === $svc->get_contract_totals_for( array() ) );

$money = static fn( float $n ): string => $text( wpss_format_price( $n, (string) $row->currency ) );

foreach ( array( 'buyer', 'seller' ) as $side ) {
	ob_start();
	wpss_get_template(
		'dashboard/partials/order-row.php',
		array(
			'order_item'    => $row,
			'wpss_side'     => $side,
			'status_labels' => wpss_get_order_statuses(),
			'wpss_contract' => $totals[ $c['parent'] ],
		)
	);
	$html = $text( (string) ob_get_clean() );
	$check( "the {$side}'s list row shows the contract total", str_contains( $html, 'Contract total ' . $money( 100 ) ), $html );
}

ob_start();
wpss_get_template_part(
	'order/deliveries',
	'',
	array(
		'wpss_order'      => wpss_get_order( $c['parent'] ),
		'wpss_deliveries' => array(),
		'wpss_viewer'     => 'admin',
	)
);
$html = $text( (string) ob_get_clean() );
$check( 'the admin sees the phases, not "Nothing delivered yet"', str_contains( $html, 'QA phase 1' ) && ! str_contains( $html, 'Nothing delivered yet' ), $html );

require_once ABSPATH . 'wp-admin/includes/admin.php';
$table = new \WPSellServices\Admin\Tables\OrdersListTable();
$prop  = new ReflectionProperty( $table, 'contracts' );
$prop->setValue( $table, $totals );
$html = $text( $table->column_total( $row ) );
$check( 'the admin orders list shows the total and what is paid so far', str_contains( $html, $money( 100 ) ) && str_contains( $html, $money( 50 ) . ' paid so far' ), $html );

// Emptying a service's packages clears what was worked out from them; Unlimited survives a save.
$vendor = get_user_by( 'login', 'wpss_vendor_maya' );
$id     = wp_insert_post( array( 'post_type' => 'wpss_service', 'post_status' => 'draft', 'post_title' => 'QA emptied packages', 'post_author' => $vendor->ID ) );
wp_set_current_user( $vendor->ID );
$put = static function ( array $packages ) use ( $id ) {
	$request = new WP_REST_Request( 'PUT', "/wpss/v1/services/{$id}" );
	$request->set_body_params( array( 'packages' => $packages ) );
	return rest_do_request( $request );
};
$res = $put( array( array( 'name' => 'Basic', 'description' => 'One logo', 'price' => 50, 'delivery_days' => 3, 'revisions' => -1 ) ) );
$check( 'packages save', 200 === $res->get_status() && 50.0 === (float) get_post_meta( $id, '_wpss_starting_price', true ), wp_json_encode( $res->get_data() ) );
$check( 'Unlimited revisions stay Unlimited', '-1' === (string) get_post_meta( $id, '_wpss_max_revisions', true ), (string) get_post_meta( $id, '_wpss_max_revisions', true ) );
$res = $put( array() );
$check( 'emptied packages leave no old price or delivery time', '' === (string) get_post_meta( $id, '_wpss_starting_price', true ) . get_post_meta( $id, '_wpss_fastest_delivery', true ) . get_post_meta( $id, '_wpss_delivery_days', true ) . get_post_meta( $id, '_wpss_max_revisions', true ), $res->get_status() . ' ' . get_post_meta( $id, '_wpss_starting_price', true ) );

exit( $fails ? 1 : 0 );
