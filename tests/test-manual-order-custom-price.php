<?php
/**
 * A manual order priced by the admin is a custom order, not the package.
 *
 * Run: wp eval-file tests/test-manual-order-custom-price.php
 *
 * Owner decision 2026-10-20: the admin's price becomes the subtotal and the
 * order reads "Custom order" instead of the package name and price.
 *
 * @package WPSellServices
 */

use WPSellServices\Admin\Pages\ManualOrderPage;

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

$found   = get_posts( array( 'post_type' => 'wpss_service', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_wpss_packages' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
$service = (int) ( $found[0] ?? 0 );
$price   = new ReflectionMethod( ManualOrderPage::class, 'price_manual_order' );
$run     = static fn( string $pkg, float $typed, float $override ) => $price->invoke( new ManualOrderPage(), $service, $pkg, 1, $typed, array(), $override, 10.0 );

$pkg = $run( '0', 0.0, 0.0 );
$check( 'no typed price keeps the package', ! is_wp_error( $pkg ) && null !== $pkg['package_id'] );

$typed = $run( '0', 77.0, 0.0 );
$check( 'typed price drops the package link', ! is_wp_error( $typed ) && null === $typed['package_id'] );
$check( 'typed price is the subtotal', ! is_wp_error( $typed ) && 77.0 === (float) $typed['subtotal'] );

$over = $run( '0', 0.0, 55.0 );
$check( 'exact total drops the package link', ! is_wp_error( $over ) && null === $over['package_id'] );
$check( 'exact total is the subtotal and the total', ! is_wp_error( $over ) && 55.0 === (float) $over['subtotal'] && 55.0 === (float) $over['total'] );

$order             = new \WPSellServices\Models\ServiceOrder();
$order->package_id = null;
$order->platform   = 'manual';
$order->meta       = array();
$check( 'order without a package reads Custom order', 'Custom order' === $order->get_package_name() );

// An exact total is what the buyer pays: the buyer's tax is inside it and recorded, not dropped.
$saved_rules = get_option( 'wbcom_tax_rules' );
$saved_tax   = get_option( 'wpss_tax' );
$buyer       = (int) get_users( array( 'role__not_in' => array( 'administrator' ), 'number' => 1, 'fields' => 'ID' ) )[0];
$saved_addr  = array( get_user_meta( $buyer, 'billing_country', true ), get_user_meta( $buyer, 'billing_state', true ) );
try {
	update_option( 'wpss_tax', array_merge( (array) $saved_tax, array( 'own_rates' => 0 ) ) );
	update_option(
		'wbcom_tax_rules',
		array(
			'version'      => 1,
			'enabled'      => true,
			'inclusive'    => false,
			'default_rate' => 10,
			'rules'        => array(
				array(
					'country'    => 'CA',
					'state'      => 'BC',
					'label'      => 'GST',
					'components' => array(
						array( 'name' => 'GST', 'rate' => 5, 'compound' => false ),
						array( 'name' => 'PST', 'rate' => 7, 'compound' => false ),
					),
				),
			),
		)
	);
	update_user_meta( $buyer, 'billing_country', 'CA' );
	update_user_meta( $buyer, 'billing_state', 'BC' );
	$taxed = $price->invoke( new ManualOrderPage(), $service, '0', 1, 0.0, array(), 56.00, 10.0, $buyer );
	$line  = is_wp_error( $taxed ) ? array() : $taxed['line'];
	$check( 'exact total 56.00 for a CA/BC buyer: still 56.00, with 6.00 GST + PST inside it (net 50.00)', 56.0 === (float) ( $taxed['total'] ?? 0 ) && 6.0 === (float) ( $line['tax'] ?? 0 ) && 50.0 === (float) ( $line['net'] ?? 0 ) && ! empty( $line['tax_included'] ) );
	$meta = wpss_order_tax_meta( (float) $line['tax_rate'], (float) $line['tax'], (bool) $line['tax_included'], (string) $line['tax_label'], $line );
	$check( '  recorded as taxed, each tax kept, so its milestones are taxed the same way', 'taxed' === $meta['tax_treatment'] && 2 === count( $meta['tax_components'] ?? array() ) );
	$check( '  commission is taken on the net, never on the tax', 5.0 === (float) $taxed['platform_fee'] );
	$check( 'a two-tax rule left named after its first tax reads "GST + PST"', 'GST + PST' === (string) $line['tax_label'] );
	$parent = (object) array( 'meta' => wp_json_encode( $meta ), 'currency' => 'USD', 'customer_id' => $buyer );
	$phase  = \WPSellServices\Checkout\CheckoutIntentService::price_sub_order( 'milestone', 45.00, $service, 1, $parent );
	$check( '  a 45.00 milestone on it is taxed on top (50.40, net 45.00), like on any order, not "included"', 50.4 === (float) $phase['total'] && empty( $phase['tax_meta']['tax_included'] ) && ! empty( $meta['tax_entered_gross'] ) );
} finally {
	update_option( 'wbcom_tax_rules', $saved_rules );
	update_option( 'wpss_tax', $saved_tax );
	update_user_meta( $buyer, 'billing_country', $saved_addr[0] );
	update_user_meta( $buyer, 'billing_state', $saved_addr[1] );
}

exit( $fails ? 1 : 0 );
