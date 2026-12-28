<?php
/**
 * The dispute mails open a page their reader may open, and a withdrawal the balance no longer covers says so in the list.
 *
 * Run: wp eval-file tests/test-dispute-mails-and-low-balance.php
 *
 * @package WPSellServices
 */

use WPSellServices\Models\ServiceOrder;
use WPSellServices\Services\EmailService;
use WPSellServices\Services\NotificationService;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

global $wpdb;
$check = static function ( string $label, bool $ok ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
};
$f        = wpss_test_fixtures();
$order    = ServiceOrder::find( ( $f->order )( array( 'status' => 'disputed' ) ) );
$disputes = $wpdb->prefix . 'wpss_disputes';
$requests = $wpdb->prefix . 'wpss_withdrawals';
$wpdb->insert( $disputes, array( 'order_id' => $order->id, 'initiated_by' => $f->buyer, 'reason' => 'quality', 'description' => 'QA', 'status' => 'resolved', 'resolution_notes' => 'Half of the work was delivered.', 'created_at' => current_time( 'mysql', true ) ) );
$dispute = (int) $wpdb->insert_id;
$made    = array();
register_shutdown_function(
	static function () use ( $wpdb, $disputes, $requests, $dispute, &$made ) {
		$wpdb->delete( $disputes, array( 'id' => $dispute ) );
		foreach ( $made as $id ) {
			$wpdb->delete( $requests, array( 'id' => $id ) );
		}
	}
);
$mails = array();
add_filter(
	'pre_wp_mail',
	static function ( $done, array $mail ) use ( &$mails ) {
		$mails[ implode( ',', (array) $mail['to'] ) ] = html_entity_decode( $mail['message'] );
		return true;
	},
	10,
	2
);

// The administrator decides; the buyer and the vendor read.
wp_set_current_user( 1 );
( new NotificationService() )->notify_dispute_resolved( $dispute, 'partial_refund', (object) array( 'order_id' => $order->id ), 20.0 );
foreach ( array( 'buyer' => $f->buyer, 'vendor' => $f->vendor ) as $who => $id ) {
	$mail = $mails[ get_userdata( $id )->user_email ] ?? '';
	$check( "{$who}: the resolved mail opens the dashboard dispute, not wp-admin", str_contains( $mail, 'dispute=' . $dispute ) && ! str_contains( $mail, 'wpss-disputes' ) );
	$check( "{$who}: the mail carries the decision note", str_contains( $mail, 'Half of the work was delivered.' ) );
}
$check( 'the vendor is not told that the whole refund left their earnings', ! str_contains( $mails[ get_userdata( $f->vendor )->user_email ] ?? 'deducted from earnings', 'deducted from earnings' ) );
$check( 'an administrator who gets the notice goes to wp-admin, whoever sent it', str_contains( wpss_get_notification_url( array( 'dispute_id' => $dispute ), null, 1 ), 'wpss-disputes&action=view' ) );
wp_set_current_user( $f->buyer );
$check( 'the same when a buyer sent it', str_contains( wpss_get_notification_url( array( 'dispute_id' => $dispute ), null, 1 ), 'wpss-disputes&action=view' ) );

$mails = array();
( new EmailService() )->send_dispute_opened( $order );
$check( 'the opened mail takes the owner to the dispute', (bool) array_filter( $mails, static fn( $m ) => str_contains( $m, 'page=wpss-disputes&action=view&dispute_id=' . $dispute ) ) );

// A balance of $25 and approved requests of $30, $20 and $10.
$wpdb->insert( $wpdb->prefix . 'wpss_wallet_transactions', array( 'user_id' => $f->vendor, 'type' => 'order_earning', 'amount' => 25, 'balance_after' => 25, 'currency' => wpss_get_currency(), 'reference_type' => 'order', 'reference_id' => $order->id, 'status' => 'completed', 'created_at' => current_time( 'mysql', true ) ) );
$rows = array();
foreach ( array( 30, 20, 10 ) as $amount ) {
	$wpdb->insert( $requests, array( 'vendor_id' => $f->vendor, 'amount' => $amount, 'method' => 'paypal', 'status' => 'approved', 'created_at' => current_time( 'mysql', true ) ) );
	$made[] = (int) $wpdb->insert_id;
}
wp_set_current_user( 1 );
$page = ( new ReflectionClass( WPSellServices\Admin\Pages\WithdrawalsPage::class ) )->newInstanceWithoutConstructor();
$get  = new ReflectionMethod( $page, 'get_withdrawals' );
$list = static function () use ( $get, $page, $made ): array {
	$out = array();
	foreach ( $get->invoke( $page, array( 'per_page' => 500 ) )['withdrawals'] as $row ) {
		if ( in_array( (int) $row->id, $made, true ) ) {
			$out[ (int) $row->amount ] = array( ! empty( $row->cannot_pay ), (string) ( $row->balance_note ?? '' ) );
		}
	}
	return $out;
};
$rows = $list();
$check( 'a request above the balance cannot be paid and says why', true === $rows[30][0] && '' !== $rows[30][1] );
$check( 'requests that only together exceed it are flagged, not blocked', false === $rows[20][0] && '' !== $rows[20][1] );
$wpdb->update( $requests, array( 'status' => 'cancelled' ), array( 'id' => $made[0] ) );
$wpdb->update( $requests, array( 'status' => 'cancelled' ), array( 'id' => $made[1] ) );
$check( 'a request the balance covers has no note', '' === $list()[10][1] );
echo "done\n";
