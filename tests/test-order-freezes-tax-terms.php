<?php
/**
 * Every order freezes its tax terms, and its milestones, extensions and tips reuse them
 * (Wbcom Tax Standard section 13; tax steps 4 and 5).
 *
 * 1. A real order row (StandaloneOrderProvider::create_order) stores each tax with its amount, the
 *    buyer's place, the treatment and the seller, priced by the BUYER's address.
 * 2. A milestone on it is taxed on the parent's terms after the owner changes the rate and the buyer
 *    moves country: 49.00 = 2.45 + 3.43 = 54.88, place still CA/BC.
 * 3. A parent with no tax keeps its milestones untaxed; a pre-2.1.0 parent (no terms) is taxed by the
 *    current settings, as before; a tip stays untaxed while "Tax tips" is off.
 * 4. A manual order is priced by the buyer's address, not the admin's.
 *
 * Fails on 2.0.0: price_sub_order() takes no parent and taxes at the current rate (20% in case 2),
 * and the order meta has no tax_components, tax_country or seller.
 *
 * Every option, user meta and row it touches is restored or deleted.
 *
 * Run: wp eval-file tests/test-order-freezes-tax-terms.php
 *
 * @package WPSellServices
 */

use WPSellServices\Checkout\CheckoutIntentService;
use WPSellServices\Integrations\Standalone\StandaloneOrderProvider;

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;
$service = $wpdb->get_row( "SELECT ID, post_author FROM {$wpdb->posts} WHERE post_type = 'wpss_service' AND post_status = 'publish' ORDER BY ID LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$buyer   = $service ? (int) ( get_users( array( 'role__not_in' => array( 'administrator' ), 'exclude' => array( (int) $service->post_author ), 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 ) : 0;
if ( ! $service || ! $buyer ) {
	echo "SKIP  needs a published service and a buyer\n";
	return;
}

$options  = array();
foreach ( array( 'wpss_tax', 'wbcom_tax_rules', 'wbcom_business_details' ) as $name ) {
	$options[ $name ] = get_option( $name, null );
}
$user_meta = array();
foreach ( array( $buyer, 1 ) as $uid ) {
	foreach ( array( 'billing_country', 'billing_state', '_wpss_cart' ) as $key ) {
		$user_meta[ $uid ][ $key ] = get_user_meta( $uid, $key, true );
	}
}
$orders = array();

$rules = static fn( float $pst ): array => array(
	'own_rates'    => 1,
	'enable_tax'   => true,
	'tax_rate'     => 10,
	'tax_label'    => 'Tax',
	'tax_included' => false,
	'tax_tips'     => false,
	'rules'        => array(
		array(
			'country'    => 'CA',
			'state'      => 'BC',
			'label'      => 'GST',
			'components' => array(
				array( 'name' => 'GST', 'rate' => 5, 'compound' => false ),
				array( 'name' => 'PST', 'rate' => $pst, 'compound' => false ),
			),
		),
	),
);

try {
	update_option( 'wpss_tax', $rules( 7 ) );
	update_option( 'wbcom_business_details', array( 'name' => 'QA Seller Ltd', 'country' => 'GB', 'tax_number' => 'GB123' ) );
	update_user_meta( $buyer, 'billing_country', 'CA' );
	update_user_meta( $buyer, 'billing_state', 'BC' );
	update_user_meta( 1, 'billing_country', 'US' );
	update_user_meta( 1, 'billing_state', 'NY' );
	wp_set_current_user( 1 ); // An admin is the one creating it, as on the manual order screen.

	// 1. A real order row.
	$order = ( new StandaloneOrderProvider() )->create_order(
		array(
			'service_id'  => (int) $service->ID,
			'customer_id' => $buyer,
			'subtotal'    => 49.00,
			'currency'    => 'USD',
		)
	);
	$orders[] = $order ? (int) $order->id : 0;
	$row      = $order ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpss_orders WHERE id = %d", $order->id ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$frozen   = $row ? wpss_get_order_tax( $row ) : array();
	$meta     = $row ? (array) json_decode( (string) $row->meta, true ) : array();
	$check( 'order: priced by the buyer\'s address (CA/BC 12%), not the admin\'s (US/NY 10%)', $row && 54.88 === round( (float) $row->total, 2 ) && 'CA' === $frozen['country'] && 'BC' === $frozen['state'], $row ? $row->total . ' ' . $row->meta : 'no order' );
	$check( 'order: each tax is stored with its amount (GST 2.45, PST 3.43)', 2 === count( $frozen['components'] ?? array() ) && 2.45 === (float) $frozen['components'][0]['tax'] && 3.43 === (float) $frozen['components'][1]['tax'], wp_json_encode( $frozen['components'] ?? null ) );
	$check( 'order: treatment "taxed" and the seller as the invoice prints it', 'taxed' === $frozen['treatment'] && 'QA Seller Ltd' === ( $meta['seller']['name'] ?? '' ) && 'GB123' === ( $meta['seller']['tax_number'] ?? '' ) );

	// 2. The owner changes PST to 20 and the buyer moves to Germany: the milestone keeps the contract's terms.
	update_option( 'wpss_tax', $rules( 20 ) );
	update_user_meta( $buyer, 'billing_country', 'DE' );
	update_user_meta( $buyer, 'billing_state', '' );
	$milestone = CheckoutIntentService::price_sub_order( 'milestone', 49.00, (int) $service->ID, (int) $service->post_author, $row );
	$m_terms   = wpss_get_order_tax( (object) array( 'meta' => $milestone['tax_meta'] ) );
	$check( 'milestone: parent\'s terms, not today\'s rate or address (54.88, CA/BC)', 54.88 === $milestone['total'] && 'CA' === $m_terms['country'] && 'BC' === $m_terms['state'] && 'taxed' === $m_terms['treatment'], wp_json_encode( $milestone ) );
	$check( 'milestone: each tax line is its own (2.45 + 3.43)', 2.45 === (float) $m_terms['components'][0]['tax'] && 3.43 === (float) $m_terms['components'][1]['tax'] );
	$tip = CheckoutIntentService::price_sub_order( 'tip', 10.00, (int) $service->ID, (int) $service->post_author, $row );
	$check( 'tip: untaxed while "Tax tips" is off, even on a taxed order', 10.0 === $tip['total'] && 'untaxed' === $tip['tax_meta']['tax_treatment'] );

	// 3. An untaxed parent, and a parent from before 2.1.0.
	$untaxed = (object) array( 'meta' => wp_json_encode( wpss_order_tax_meta( 0.0, 0.0, false, '' ) ), 'currency' => 'USD', 'customer_id' => $buyer );
	$ext     = CheckoutIntentService::price_sub_order( 'extension', 49.00, (int) $service->ID, (int) $service->post_author, $untaxed );
	$check( 'extension on an untaxed order: stays untaxed after tax is turned on', 49.0 === $ext['total'], wp_json_encode( $ext ) );
	$legacy = (object) array( 'meta' => wp_json_encode( array( 'tax_rate' => 7.5, 'tax_amount' => 3.68, 'tax_included' => false ) ), 'currency' => 'USD', 'customer_id' => $buyer );
	$old    = CheckoutIntentService::price_sub_order( 'extension', 100.00, (int) $service->ID, (int) $service->post_author, $legacy );
	$check( 'extension on a pre-2.1.0 order: current settings for the buyer\'s address (DE: site rate 10%)', 110.0 === $old['total'], wp_json_encode( $old ) );
	$check( 'a pre-2.1.0 order reads as one tax with treatment unknown', '' === wpss_get_order_tax( $legacy )['treatment'] && 1 === count( wpss_get_order_tax( $legacy )['components'] ) );

	// 4. Manual order: the buyer picks the rate, not the admin creating it.
	update_option( 'wpss_tax', $rules( 7 ) );
	update_user_meta( $buyer, 'billing_country', 'CA' );
	update_user_meta( $buyer, 'billing_state', 'BC' );
	$line = CheckoutIntentService::price_line( (int) $service->ID, 100.00, 0.0, (int) $service->post_author, $buyer );
	$check( 'manual order: priced by the buyer (12.00), the admin is in NY', 12.0 === $line['tax'] && 'BC' === $line['tax_state'], wp_json_encode( $line ) );

	// 5. A webhook settles with no one signed in: the buyer's address still picks the tax (CA/BC 5 + 20),
	// not an address-less site rate (10%), or the recovered charge would not match and be refunded.
	update_option( 'wpss_tax', $rules( 20 ) );
	update_user_meta( $buyer, 'billing_country', 'CA' );
	update_user_meta( $buyer, 'billing_state', 'BC' );
	wp_set_current_user( 0 );
	$intent = ( new CheckoutIntentService() )->resolve( array( 'service_id' => (int) $service->ID, 'package_id' => 0, 'quantity' => 1 ), $buyer );
	$rate   = ! is_wp_error( $intent ) && $intent->taxable_base > 0 ? round( $intent->tax / $intent->taxable_base * 100 ) : -1;
	$check( 'webhook settle (no current user): priced at the buyer\'s 25%, not the site 10%', 25.0 === (float) $rate, is_wp_error( $intent ) ? $intent->get_error_message() : (string) $rate );
	wp_set_current_user( 1 );

	// 6. Quote equals charge. The live quote prices the address being typed and saves nothing; a charge
	// for a total other than the one shown is refused before any money moves.
	wp_set_current_user( $buyer );
	$quote_req = new WP_REST_Request( 'POST', '/wpss/v1/payments/quote' );
	$quote_req->set_body_params( array( 'service_id' => (int) $service->ID, 'billing_country' => 'CA', 'billing_state' => 'BC' ) );
	update_user_meta( $buyer, 'billing_country', 'DE' );
	$quoted = rest_do_request( $quote_req )->get_data();
	$check( 'quote: priced for the typed address (CA/BC 25%), the saved one (DE) left alone', isset( $quoted['tax_line']['label'] ) && false !== strpos( (string) $quoted['tax_line']['label'], '25' ) && 'DE' === get_user_meta( $buyer, 'billing_country', true ) && isset( $quoted['states']->BC ), wp_json_encode( $quoted ) );
	update_user_meta( $buyer, 'billing_country', 'CA' );
	$request = array( 'service_id' => (int) $service->ID, 'package_id' => 0, 'quantity' => 1 );
	$right   = ( new CheckoutIntentService() )->resolve( $request + array( 'expected_total' => (float) $quoted['total'] ), $buyer );
	$wrong   = ( new CheckoutIntentService() )->resolve( $request + array( 'expected_total' => (float) $quoted['total'] - 1 ), $buyer );
	$check( 'charge: the shown total is charged; a different one is refused with the new total (409)', ! is_wp_error( $right ) && is_wp_error( $wrong ) && 'wpss_price_changed' === $wrong->get_error_code() && 409 === ( $wrong->get_error_data()['status'] ?? 0 ), is_wp_error( $right ) ? $right->get_error_message() : '' );
	// The pay-later rails (Offline) place the order through the shared writers: the same refusal, and no order.
	$offline = wpss()->get_payment_gateways()['offline'];
	$before  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_orders WHERE customer_id = %d", $buyer ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$refused = $offline->open_pending_order( $request + array( 'pay_order' => 0, 'expected_total' => (float) $quoted['total'] - 1 ) );
	update_user_meta( $buyer, '_wpss_cart', array( 'qa' => array( 'service_id' => (int) $service->ID, 'package_id' => 0, 'quantity' => 1, 'total' => (float) $quoted['total'] ) ) );
	$cart    = $offline->open_pending_cart_orders( $buyer, (float) $quoted['total'] - 1 );
	$after   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_orders WHERE customer_id = %d", $buyer ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$check( 'offline: a single order and a cart at a total the page did not show are refused, and no order is placed', is_wp_error( $refused ) && 'wpss_price_changed' === $refused->get_error_code() && is_wp_error( $cart ) && 'wpss_price_changed' === $cart->get_error_code() && $before === $after, wp_json_encode( array( is_wp_error( $refused ) ? $refused->get_error_code() : $refused, is_wp_error( $cart ) ? $cart->get_error_code() : $cart, $before, $after ) ) );
	$placed = $offline->open_pending_order( $request + array( 'pay_order' => 0, 'expected_total' => (float) $quoted['total'] ) );
	$orders[] = is_wp_error( $placed ) ? 0 : (int) $placed->id;
	$frozen = is_wp_error( $placed ) ? array() : (array) ( wpss_get_order( (int) $placed->id )->meta['buyer'] ?? array() );
	$check( 'the order freezes the buyer\'s billing for its invoice (country and state as at the sale)', 'CA' === ( $frozen['billing_country'] ?? '' ) && 'BC' === ( $frozen['billing_state'] ?? '' ), wp_json_encode( $frozen ) );
	$check( 'offline: at the shown total the order is placed', ! is_wp_error( $placed ) && wpss_amount_to_minor_units( (float) $placed->total ) === wpss_amount_to_minor_units( (float) $quoted['total'] ), is_wp_error( $placed ) ? $placed->get_error_message() : (string) $placed->total );
	wp_set_current_user( 1 );
} finally {
	foreach ( array_filter( $orders ) as $id ) {
		$wpdb->delete( $wpdb->prefix . 'wpss_orders', array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	foreach ( $options as $name => $value ) {
		null === $value ? delete_option( $name ) : update_option( $name, $value );
	}
	foreach ( $user_meta as $uid => $keys ) {
		foreach ( $keys as $key => $value ) {
			'' === $value ? delete_user_meta( $uid, $key ) : update_user_meta( $uid, $key, $value );
		}
	}
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
