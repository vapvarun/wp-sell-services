<?php
/**
 * An order paid by an approved payment proof shows the buyer's bank reference.
 *
 * Approval stamps the order with an internal transaction id, offline-receipt-{receipt id}, and the receipt
 * and the order's payment block printed it as "Reference" (Basecamp 10617926774). The buyer's own
 * reference, the one on their bank statement, now shows; no reference typed shows nothing (the order
 * number is already on the receipt). The transaction id stays internal: refund and chargeback lookups
 * match on it. A gateway's real id still shows as before.
 *
 * Run: wp eval-file tests/test-receipt-shows-buyer-reference.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

use WPSellServices\Integrations\Gateways\OfflineGateway;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;
$table   = $wpdb->prefix . 'wpss_payment_receipts';
$order_id = 2147480000 + wp_rand( 1, 999 ); // No real order: payment_reference() reads only the receipt rows.
$ids     = array();
$insert  = static function ( string $note, string $status ) use ( $wpdb, $table, $order_id, &$ids ): int {
	$wpdb->insert( $table, array( 'order_id' => $order_id, 'uploaded_by' => 1, 'attachment_id' => 0, 'note' => $note, 'status' => $status, 'created_at' => current_time( 'mysql', true ) ) );
	return $ids[] = (int) $wpdb->insert_id;
};

try {
	$rejected = $insert( 'WRONG-REF', 'rejected' );
	$typed    = $insert( '  QA-BANK-REF-001 ', 'verified' );
	$order    = (object) array( 'id' => $order_id, 'transaction_id' => OfflineGateway::RECEIPT_TRANSACTION_PREFIX . $typed );
	$check( 'the approved proof shows the reference the buyer typed', 'QA-BANK-REF-001' === OfflineGateway::payment_reference( $order ), OfflineGateway::payment_reference( $order ) );
	$check( '  not the internal receipt id', ! str_contains( OfflineGateway::payment_reference( $order ), 'offline-receipt-' ) );

	$blank = $insert( '', 'verified' );
	$check( 'no reference typed: nothing is shown', '' === OfflineGateway::payment_reference( (object) array( 'id' => $order_id, 'transaction_id' => OfflineGateway::RECEIPT_TRANSACTION_PREFIX . $blank ) ) );
	$check( 'the internal id counts as generated everywhere else', OfflineGateway::is_generated_transaction_id( OfflineGateway::RECEIPT_TRANSACTION_PREFIX . $typed ) );
	$check( 'a gateway id still shows', 'pi_3QA123' === OfflineGateway::payment_reference( (object) array( 'id' => $order_id, 'transaction_id' => 'pi_3QA123' ) ) );
	$check( 'a made-up offline id still hides', '' === OfflineGateway::payment_reference( (object) array( 'id' => $order_id, 'transaction_id' => OfflineGateway::GENERATED_TRANSACTION_PREFIX . '9' ) ) );
} finally {
	foreach ( $ids as $id ) {
		$wpdb->delete( $table, array( 'id' => $id ) );
	}
}

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
