<?php
/**
 * Cancelling an order after a partial refund asks the payment method for what the buyer still has paid,
 * never the whole total again (money uniformity audit #1, 2.1.0).
 *
 * Uses the offline method, which records the amount it was asked to send back as a pending manual refund.
 *
 * Run: wp eval-file tests/test-cancel-refunds-only-what-is-left.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\OrderWorkflowManager;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$f       = wpss_test_fixtures();
$pending = defined( OrderWorkflowManager::class . '::REFUND_PENDING_META' ) ? OrderWorkflowManager::REFUND_PENDING_META : '_wpss_refund_pending';
$asked   = static fn( int $id ): float => (float) wpss_get_order_provider()->get_item_meta( $id, $pending );
$order   = static fn( array $more ): int => ( $f->order )(
	$more + array(
		'status'         => 'in_progress',
		'payment_status' => 'paid',
		'payment_method' => 'offline',
		'transaction_id' => 'OFFLINE-QA-' . wp_generate_password( 6, false ),
		'total'          => 80.00,
		'subtotal'       => 80.00,
		'currency'       => 'USD',
	)
);

// 1. Partly refunded (30 of 80), then cancelled: the cancel asks for the 50 left.
$a = $order( array( 'refunded_amount' => 30.00 ) );
( new OrderWorkflowManager() )->handle_order_cancelled( $a, 'in_progress' );
$check( 'cancel after a 30.00 refund asks for 50.00, not 80.00', 50.0 === $asked( $a ), (string) $asked( $a ) );

// 2. Nothing refunded: the cancel asks for the whole 80.
$b = $order( array() );
( new OrderWorkflowManager() )->handle_order_cancelled( $b, 'in_progress' );
$check( 'cancel with no earlier refund asks for 80.00', 80.0 === $asked( $b ), (string) $asked( $b ) );

// 3. Already fully refunded through partials (80 of 80): nothing is asked.
$c = $order( array( 'refunded_amount' => 80.00 ) );
( new OrderWorkflowManager() )->handle_order_cancelled( $c, 'in_progress' );
$check( 'cancel after refunds that cover the total asks for nothing', 0.0 === $asked( $c ), (string) $asked( $c ) );

// 4. Three-decimal currency: 12.345 KWD with 2.005 refunded leaves 10.340.
$d = $order(
	array(
		'total'           => 12.345,
		'subtotal'        => 12.345,
		'currency'        => 'KWD',
		'refunded_amount' => 2.005,
	)
);
( new OrderWorkflowManager() )->handle_order_cancelled( $d, 'in_progress' );
$check( 'KWD: cancel after 2.005 refunded asks for 10.340', 10.34 === round( $asked( $d ), 3 ), (string) $asked( $d ) );

// 5. The refund engine reads "already refunded" through the one reader: a payment marked refunded with no
//    amount recorded (the full-refund NULL state) is refunded in full already, so a second refund is refused.
$e   = $order( array( 'status' => 'completed', 'payment_status' => 'refunded' ) );
$res = ( new \WPSellServices\Services\OrderService() )->refund( $e, null, \WPSellServices\Models\ServiceOrder::STATUS_REFUNDED );
$check( 'refund engine refuses an order whose payment is already refunded in full (NULL amount)', is_array( $res ) && false === $res['ok'] && 'refused' === $res['outcome'], wp_json_encode( $res ) );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
