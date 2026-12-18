<?php
/**
 * Order meta is read by key, so rows MySQL's JSON_SET has rewritten still match.
 *
 * JSON_SET (OrderService::write_meta_keys, e.g. the invoice number on every paid order) stores the
 * document as "key": value with a space. Readers that matched '"key":value' with LIKE then missed
 * those rows: paid digital buyers lost their downloads, and a contract milestone could be swept as
 * abandoned. Every reader now goes through wpss_order_meta_sql().
 *
 * Run: wp eval-file tests/test-order-meta-read-by-key.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\MilestoneService;
use WPSellServices\Services\OrderService;

require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$table = $wpdb->prefix . 'wpss_orders';
$buyer = (int) wp_insert_user( array( 'user_login' => 'qa_meta_key_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$made  = array();
$order = static function ( array $row, array $meta ) use ( $wpdb, $table, $buyer, &$made ): int {
	$wpdb->insert(
		$table,
		$row + array(
			'order_number'   => 'QA-META-' . wp_generate_password( 6, false ),
			'customer_id'    => $buyer,
			'vendor_id'      => 1,
			'service_id'     => 0,
			'platform'       => 'standalone',
			'status'         => 'completed',
			'payment_status' => 'paid',
			'total'          => 10,
			'currency'       => 'USD',
			'meta'           => wp_json_encode( $meta ),
			'created_at'     => gmdate( 'Y-m-d H:i:s' ),
		)
	);
	$id     = (int) $wpdb->insert_id;
	$made[] = $id;
	// What a paid order goes through: JSON_SET rewrites the document with spaces.
	OrderService::write_meta_keys( $id, array( 'qa_touched' => 1 ) );
	return $id;
};

try {
	$digital = $order( array(), array( 'service_type' => 'digital' ) );
	$check( '(fixture) JSON_SET left the meta spaced', false !== strpos( (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta FROM {$table} WHERE id = %d", $digital ) ), '"service_type": "digital"' ) ); // phpcs:ignore WordPress.DB
	$check( 'a paid digital order whose meta was rewritten is still in the buyer\'s downloads', 1 === (int) wpss_get_buyer_downloads( $buyer, 0, 0 ) );

	$old      = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
	$pending  = array( 'platform' => MilestoneService::ORDER_TYPE, 'status' => 'pending_payment', 'payment_status' => 'pending', 'created_at' => $old );
	$contract = $order( $pending, array( 'is_contract_milestone' => true ) );
	$adhoc    = $order( $pending, array( 'is_contract_milestone' => false ) );
	( new MilestoneService() )->cleanup_abandoned_milestones();
	$status = static fn( int $id ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
	$check( 'an old unpaid contract milestone whose meta was rewritten is not swept', 'pending_payment' === $status( $contract ), $status( $contract ) );
	$check( '  while an old ad-hoc one still is', 'cancelled' === $status( $adhoc ), $status( $adhoc ) );

	// The FluentCart pay-order lookup (Pro) matches an id exactly: 12 is not 123.
	$fc     = $order( array(), array( 'fc_pay_order_id' => 123 ) );
	$lookup = static fn( string $v ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE " . wpss_order_meta_sql( 'fc_pay_order_id' ) . ' = %s AND id = %d', $v, $fc ) ); // phpcs:ignore WordPress.DB
	$check( 'a pay-order id is found by its key after a rewrite, and only the exact id', $fc === $lookup( '123' ) && 0 === $lookup( '12' ) );

	$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET meta = '' WHERE id = %d", $adhoc ) ); // phpcs:ignore WordPress.DB
	$wpdb->get_var( $wpdb->prepare( 'SELECT ' . wpss_order_meta_sql( 'service_type' ) . " FROM {$table} WHERE id = %d", $adhoc ) ); // phpcs:ignore WordPress.DB
	$check( '  an empty meta does not break the query', '' === $wpdb->last_error, $wpdb->last_error );
} finally {
	foreach ( $made as $id ) {
		$wpdb->delete( $table, array( 'id' => $id ) );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $buyer );
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
