<?php
/**
 * Invoices (Wbcom Tax Standard sections 9 and 13): one gap-free number per paid order the site collected,
 * the print page with the frozen seller and buyer, and the owner's billing revision that never touches money.
 *
 * Restores the invoice counter it raises. Touches no tax setting: each order carries its own frozen terms.
 *
 * Run: wp eval-file tests/test-invoice.php
 *
 * @package WPSellServices
 */

use WPSellServices\Services\InvoiceService;

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$f        = wpss_test_fixtures();
$seq_was  = get_option( InvoiceService::SEQ_OPTION, null );
$tax_was  = get_option( 'wpss_tax', array() );
register_shutdown_function(
	static function () use ( $seq_was ): void {
		null === $seq_was ? delete_option( InvoiceService::SEQ_OPTION ) : update_option( InvoiceService::SEQ_OPTION, $seq_was, false );
	}
);
$meta = array(
	'tax_rate'       => 12,
	'tax_amount'     => 5.88,
	'tax_label'      => 'GST',
	'tax_treatment'  => 'taxed',
	'tax_country'    => 'CA',
	'tax_state'      => 'BC',
	'tax_components' => array(
		array( 'name' => 'GST', 'rate' => 5, 'compound' => false, 'tax' => 2.45 ),
		array( 'name' => 'PST', 'rate' => 7, 'compound' => false, 'tax' => 3.43 ),
	),
	'seller'         => array(
		'name'       => 'Test Seller Ltd',
		'country'    => 'GB',
		'tax_number' => 'GB999999973',
	),
);
$paid     = ( $f->order )(
	array(
		'status'         => 'completed',
		'payment_status' => 'paid',
		'paid_at'        => '2026-12-17 09:00:00',
		'currency'       => 'USD',
		'subtotal'       => 49.00,
		'total'          => 54.88,
		'meta'           => wp_json_encode( $meta ),
		// The buyer as frozen at payment (mark_as_paid()), the copy the order page and the invoice share.
		'billing_address' => wp_json_encode(
			array(
				'billing_first_name' => 'Ana',
				'billing_last_name'  => 'Lee',
				'billing_company'    => 'Maple Co',
				'billing_country'    => 'CA',
				'billing_state'      => 'BC',
				'billing_city'       => 'Victoria',
				'billing_gst'        => '123456789RT0001',
			)
		),
	)
);
$unpaid   = ( $f->order )(
	array(
		'status'         => 'pending_payment',
		'payment_status' => 'pending',
		'total'          => 54.88,
	)
);

// 1. Numbering.
update_option( InvoiceService::SEQ_OPTION, '41', false );
update_option( 'wpss_tax', array( 'invoice_prefix' => 'TST-' ) + ( is_array( $tax_was ) ? $tax_was : array() ) );
$first = InvoiceService::assign( $paid );
update_option( 'wpss_tax', $tax_was );
$check( 'a paid order gets the next number, with the prefix', 'TST-000042' === $first, $first );
$check( '  a second claim returns the same number and raises nothing', 'TST-000042' === InvoiceService::assign( $paid ) && '42' === (string) get_option( InvoiceService::SEQ_OPTION ) );
$check( '  the number is kept on the order, the rest of its meta untouched', 'TST-000042' === InvoiceService::number( wpss_get_order( $paid ) ) && 'GST' === ( wpss_get_order( $paid )->meta['tax_components'][0]['name'] ?? '' ) );
$check( 'an unpaid order gets no number and no invoice', '' === InvoiceService::assign( $unpaid ) && '' === InvoiceService::url( wpss_get_order( $unpaid ) ) && '42' === (string) get_option( InvoiceService::SEQ_OPTION ) );
$none = static fn( array $o ): bool => ! InvoiceService::has_invoice( wpss_get_order( ( $f->order )( $o + array( 'status' => 'completed', 'payment_status' => 'paid', 'total' => 10 ) ) ) );
$check( 'no invoice for a test-gateway sale, a sandbox sale, sample data, a zero total, a shop platform', $none( array( 'payment_method' => 'test' ) ) && $none( array( 'meta' => wp_json_encode( array( 'test_mode' => true ) ) ) ) && $none( array( 'transaction_id' => 'demo_txn_1' ) ) && $none( array( 'total' => 0 ) ) && $none( array( 'platform' => 'woocommerce' ) ) );
add_filter( 'wpss_order_money_rail', $woo = static fn( $rail, $order ) => (int) $order->id === $paid ? 'WooCommerce' : $rail, 10, 2 );
$check( 'an order a shop took the money for has no WPSS invoice (the shop issues it)', '' === InvoiceService::url( wpss_get_order( $paid ) ) );
remove_filter( 'wpss_order_money_rail', $woo, 10 );

// 2. Joined transaction: a claim inside a caller's transaction rolls back with it, leaving no gap.
$second = ( $f->order )( array( 'status' => 'completed', 'payment_status' => 'paid', 'total' => 10 ) );
$GLOBALS['wpdb']->query( 'START TRANSACTION' );
$inside = InvoiceService::assign( $second );
$GLOBALS['wpdb']->query( 'ROLLBACK' );
$check( 'a claim inside a rolled-back transaction leaves no gap', '' !== $inside && '42' === (string) get_option( InvoiceService::SEQ_OPTION ) && '' === InvoiceService::number( wpss_get_order( $second ) ), (string) get_option( InvoiceService::SEQ_OPTION ) );
$check( '  claimed again, it takes the same next number', InvoiceService::format( 43 ) === InvoiceService::assign( $second ) );

// 2b. Paid through mark_as_paid(): numbered before the status hooks send the paid emails, buyer frozen.
$pending  = ( $f->order )( array( 'status' => 'pending_payment', 'payment_status' => 'pending', 'total' => 20 ) );
$at_email = null;
add_action( 'wpss_order_status_changed', $spy = static function ( $id ) use ( $pending, &$at_email ): void {
	if ( (int) $id === $pending ) {
		$at_email = InvoiceService::number( wpss_get_order( $pending ) );
	}
}, 1 );
wpss_get_order_provider()->mark_as_paid( $pending, 'txn_inv_' . $pending, 'offline' );
remove_action( 'wpss_order_status_changed', $spy, 1 );
$check( 'mark_as_paid: the number exists when the paid emails are sent', null !== $at_email && '' !== $at_email && $at_email === InvoiceService::number( wpss_get_order( $pending ) ), (string) $at_email );
$check( '  and the buyer\'s billing is frozen on the order', '' !== ( InvoiceService::buyer( wpss_get_order( $pending ) )['billing_email'] ?? '' ) );

// 2c. A service with no requirements is paid straight into work: the buyer still gets the receipt with the invoice.
$starts = ( $f->order )( array( 'status' => 'pending_payment', 'payment_status' => 'pending', 'total' => 30 ) );
add_filter( 'wpss_order_needs_requirements', $no_brief = static fn( $needs, $o ) => (int) $o->id === $starts ? false : $needs, 10, 2 );
$mails = array();
add_filter( 'pre_wp_mail', $catch = static function ( $short, $atts ) use ( &$mails ) {
	$mails[] = $atts;
	return true;
}, 10, 2 );
wpss_get_order_provider()->mark_as_paid( $starts, 'txn_inv_' . $starts, 'offline' );
\WPSellServices\Services\EmailService::release_held_mail();
remove_filter( 'pre_wp_mail', $catch, 10 );
remove_filter( 'wpss_order_needs_requirements', $no_brief, 10 );
$buyer_mail = (string) get_userdata( $f->buyer )->user_email;
$receipt    = array_values( array_filter( $mails, static fn( $m ) => in_array( $buyer_mail, (array) $m['to'], true ) && false !== strpos( (string) $m['message'], 'confirmed' ) ) );
$check( 'no requirements: paid straight into work, the buyer gets the receipt with the invoice row', 'in_progress' === wpss_get_order( $starts )->status && $receipt && false !== strpos( (string) $receipt[0]['message'], InvoiceService::number( wpss_get_order( $starts ) ) ), wp_json_encode( array_map( static fn( $m ) => $m['subject'], $mails ) ) );

// 2d. An order moved straight into work while its service has questions (a manual order made "In progress"):
// the receipt says it is confirmed, never "submit your requirements" on an order already being worked on.
$manual = ( $f->order )( array( 'status' => 'in_progress', 'payment_status' => 'paid', 'total' => 30 ) );
add_filter( 'wpss_order_needs_requirements', $brief = static fn( $needs, $o ) => (int) $o->id === $manual ? true : $needs, 10, 2 );
$mails = array();
add_filter( 'pre_wp_mail', $catch, 10, 2 );
( new \WPSellServices\Services\EmailService() )->send_new_order( \WPSellServices\Models\ServiceOrder::find( $manual ) );
\WPSellServices\Services\EmailService::release_held_mail();
remove_filter( 'pre_wp_mail', $catch, 10 );
remove_filter( 'wpss_order_needs_requirements', $brief, 10 );
$to_buyer = implode( ' ', array_map( static fn( $m ) => (string) $m['message'], array_filter( $mails, static fn( $m ) => in_array( $buyer_mail, (array) $m['to'], true ) ) ) );
$check( 'an order already in progress: the receipt says confirmed, with no requirements step', '' !== $to_buyer && false !== strpos( $to_buyer, 'confirmed' ) && false === strpos( $to_buyer, 'submit your requirements' ) && false === strpos( $to_buyer, 'Submit requirements' ), wp_json_encode( array_map( static fn( $m ) => $m['subject'], $mails ) ) );

// 3. The print page.
$page = static function ( int $order_id ): string {
	ob_start();
	wpss_get_template( 'order/invoice.php', array( 'wpss_order' => wpss_get_order( $order_id ) ) );
	return trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( html_entity_decode( (string) ob_get_clean() ) ) ) );
};
$html = $page( $paid );
$check( 'invoice: number, seller and its tax number', false !== strpos( $html, 'TST-000042' ) && false !== strpos( $html, 'Test Seller Ltd' ) && false !== strpos( $html, 'Tax number: GB999999973' ), $html );
$check( 'invoice: the frozen buyer, company, place and tax number', false !== strpos( $html, 'Maple Co' ) && false !== strpos( $html, 'Ana Lee' ) && false !== strpos( $html, 'Victoria, British Columbia' ) && false !== strpos( $html, 'Tax number: 123456789RT0001' ), $html );
$check( 'invoice: one row per tax and the total', false !== strpos( $html, 'GST (5%) $2.45' ) && false !== strpos( $html, 'PST (7%) $3.43' ) && false !== strpos( $html, 'Total $54.88' ), $html );

// 4. Access: buyer, vendor and admin see it; a stranger does not.
$stranger = wp_insert_user( array( 'user_login' => 'wpss_inv_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$order    = wpss_get_order( $paid );
$check( 'access: buyer and vendor may view, a stranger may not', wpss_user_can_view_order( $order, $f->buyer ) && wpss_user_can_view_order( $order, $f->vendor ) && ! wpss_user_can_view_order( $order, (int) $stranger ) );
wp_delete_user( (int) $stranger );

// 5. Revising the buyer block.
$audit_rows = static fn(): int => (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}wpss_audit_log WHERE object_id = %d AND event_type = 'order.billing_revised'", $paid ) );
$before     = $audit_rows();
$revised    = InvoiceService::revise_buyer( $paid, array( 'billing_company' => 'Maple Company Inc', 'total' => '1' ), 1 );
$after      = wpss_get_order( $paid );
$check( 'revise: the company changes, amounts and taxes do not', ! is_wp_error( $revised ) && 'Maple Company Inc' === ( InvoiceService::buyer( $after )['billing_company'] ?? '' ) && 54.88 === (float) $after->total && 5.88 === (float) ( $after->meta['tax_amount'] ?? 0 ) && 'TST-000042' === InvoiceService::number( $after ) );
$check( '  the revision is kept and audited, the invoice reads Revised', 1 === count( $after->meta['billing_revisions'] ?? array() ) && $audit_rows() === $before + 1 && false !== strpos( $page( $paid ), 'Revised' ) );
$check( '  a country not in the list is refused', is_wp_error( InvoiceService::revise_buyer( $paid, array( 'billing_country' => 'ZZ' ), 1 ) ) );
$check( '  an unpaid order has nothing to revise', is_wp_error( InvoiceService::revise_buyer( $unpaid, array( 'billing_company' => 'X' ), 1 ) ) );

// 6. REST: the invoice on the order, and the revise route admin-only.
wp_set_current_user( $f->buyer );
$res = rest_do_request( new WP_REST_Request( 'GET', '/wpss/v1/orders/' . $paid ) );
$check( 'API: the order carries its invoice number and page', 'TST-000042' === ( $res->get_data()['invoice']['number'] ?? '' ) && false !== strpos( (string) ( $res->get_data()['invoice']['url'] ?? '' ), 'wpss_invoice=' . $paid ) );
$req = new WP_REST_Request( 'PATCH', '/wpss/v1/orders/' . $paid . '/billing' );
$req->set_body_params( array( 'billing_company' => 'Hacked' ) );
$check( 'API: a buyer may not revise billing', 403 === rest_do_request( $req )->get_status() || 401 === rest_do_request( $req )->get_status() );
wp_set_current_user( 1 );
$req->set_body_params( array( 'billing_company' => 'Maple Co' ) );
$res = rest_do_request( $req );
$check( 'API: an admin revises it', 200 === $res->get_status() && 'Maple Co' === ( $res->get_data()['buyer']['billing_company'] ?? '' ), wp_json_encode( $res->get_data() ) );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
