<?php
/**
 * The repairs an update runs on old orders leave their dates alone.
 *
 * The orders table stamps updated_at on any change, and the timeline shows it as the day an order was refunded or
 * cancelled. One update moved all 55 orders of a store to the day of the update.
 *
 * Run: wp eval-file tests/test-update-keeps-order-dates.php
 *
 * @package WPSellServices
 */

use WPSellServices\Database\SchemaManager;
use WPSellServices\Services\MilestoneService;

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
$fails = 0;
$f     = wpss_test_fixtures();
$t     = $f->orders_t;
$then  = '2026-11-05 10:00:00';
$old   = static function ( array $row, array $set ) use ( $f, $wpdb, $t, $then ): int {
	$id = ( $f->order )( $row );
	$wpdb->update( $t, $set + array( 'updated_at' => $then ), array( 'id' => $id ) );
	return $id;
};
$check = static function ( string $label, int $id, string $sql_done ) use ( &$fails, $wpdb, $t, $then ) {
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT updated_at, ( {$sql_done} ) AS done FROM {$t} WHERE id = %d", $id ) );
	foreach ( array( "{$label}: repaired" => '1' === (string) $row->done, "{$label}: keeps its date" => $then === $row->updated_at ) as $what => $ok ) {
		echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $what . ( $ok ? '' : ' - ' . $row->updated_at ) . "\n";
		$fails += $ok ? 0 : 1;
	}
};
$run = static function ( string $step ): void {
	( new ReflectionMethod( SchemaManager::class, $step ) )->invoke( new SchemaManager() );
};

$product = $old( array( 'status' => 'refunded' ), array( 'product_id' => null ) );
$run( 'backfill_product_id' );
$check( 'product id', $product, 'product_id = service_id' );

$ref = $old( array( 'status' => 'cancelled' ), array( 'platform_order_id' => 77, 'platform_order_ref' => null ) );
$run( 'backfill_platform_order_ref' );
$check( 'platform reference', $ref, "platform_order_ref = '77'" );

$revisions = $old( array( 'status' => 'cancelled', 'platform' => 'standalone' ), array( 'revisions_included' => 0, 'meta' => wp_json_encode( array( 'package_snapshot' => array( 'revisions' => 2 ) ) ) ) );
$run( 'backfill_revisions_included' );
$check( 'revisions', $revisions, 'revisions_included = 2' );

$phase = $old( array( 'platform' => 'milestone', 'status' => 'completed', 'total' => 100, 'subtotal' => 100 ), array( 'vendor_earnings' => null ) );
$wpdb->insert( $wpdb->prefix . 'wpss_wallet_transactions', array( 'user_id' => $f->vendor, 'type' => 'milestone', 'amount' => 90, 'balance_after' => 90, 'currency' => 'USD', 'reference_type' => 'order', 'reference_id' => $phase, 'status' => 'completed' ) );
$run( 'backfill_phase_earnings' );
$check( 'phase earnings', $phase, 'vendor_earnings = 90' );
$wpdb->delete( $wpdb->prefix . 'wpss_wallet_transactions', array( 'reference_type' => 'order', 'reference_id' => $phase ) );

$waiting = $old( array( 'platform' => 'milestone', 'platform_order_id' => $product, 'status' => 'pending_approval' ), array( 'meta' => '{}' ) );
( new MilestoneService() )->restart_waiting_reviews( $product );
$check( 'review time of a phase', $waiting, "JSON_EXTRACT( meta, '$.review_from' ) IS NOT NULL" );

$asked = $old( array( 'status' => 'cancellation_requested' ), array( 'meta' => '{}', 'vendor_notes' => wp_json_encode( array( 'requested_at' => $then, 'reason' => 'qa' ) ) ) );
$run( 'run_1_8_0_data_migrations' );
$check( 'cancellation request', $asked, 'vendor_notes IS NULL' );

exit( $fails ? 1 : 0 );
