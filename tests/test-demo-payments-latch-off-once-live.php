<?php
/**
 * Demo (Test) payments never come back once the store has been live (Basecamp 10551463173).
 *
 * wpss_demo_payments_enabled() was true whenever no real gateway was enabled, so an owner turning Stripe
 * off to rotate keys put a free "pay" button at checkout: any buyer could order, vendors were credited.
 * It now latches off the first time the store is live (a real gateway enabled, or an order not made
 * with Test). Offline alone does not latch: it is on from activation, and a fresh install must still
 * offer the demo checkout.
 *
 * Run: wp eval-file tests/test-demo-payments-latch-off-once-live.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

global $wpdb;

$plugin = wpss();
$prop   = new ReflectionProperty( $plugin, 'payment_gateways' );
$all    = $prop->getValue( $plugin );
$saved  = get_option( 'wpss_demo_payments', null );
// The real-order lookup (wpss_store_has_real_order) is swapped for a fixed set of rows.
$orders = static fn( string $rows ): callable => static function ( string $q ) use ( $wpdb, $rows ): string {
	return preg_match( '/wpss_orders\s+WHERE payment_method/', $q )
		? str_replace( "{$wpdb->prefix}wpss_orders", "({$rows}) AS fixture_orders", $q )
		: $q;
};
// A fresh install: no order rows yet.
$no_orders = $orders( 'SELECT NULL AS payment_method, NULL AS transaction_id FROM DUAL WHERE 0' );
// A store holding only what Import demo data seeds: Test-paid, sample-paid (demo_txn_) and unpaid orders.
$demo_only = $orders( "SELECT 'test' AS payment_method, NULL AS transaction_id UNION ALL SELECT 'standalone', 'demo_txn_1' UNION ALL SELECT NULL, NULL" );
// A store that has taken one real payment.
$real_order = $orders( "SELECT 'stripe' AS payment_method, 'pi_QA' AS transaction_id" );

// The Offline settings as Activator writes them, or as $offline_saved.
$offline_saved = null;
$offline       = static function () use ( &$offline_saved ): array {
	return $offline_saved ?? array( 'enabled' => true, 'title' => 'Manual / Offline payment', 'instructions' => 'x' );
};
// Our own checkout, whatever rail this site uses: swapped in memory for this process, the setting is not touched.
$mgr = $plugin->get_integration_manager();
( new ReflectionProperty( $mgr, 'active_adapter' ) )->setValue( $mgr, $mgr->get_adapter( 'standalone' ) );

try {
	if ( ! function_exists( 'wpss_store_is_live' ) ) {
		$check( 'wpss_store_is_live() exists', false );
	}

	// 1. Fresh install, Offline on as activation leaves it: demo payments are offered, nothing latched (10637261936).
	delete_option( 'wpss_demo_payments' );
	add_filter( 'pre_option_wpss_offline_settings', $offline );
	add_filter( 'query', $no_orders );
	$prop->setValue( $plugin, array( 'offline' => new \WPSellServices\Integrations\Gateways\OfflineGateway() ) + array_intersect_key( $all, array( 'test' => 1 ) ) );
	$check( 'Fresh install with the default Offline on: demo payments offered', wpss_demo_payments_enabled() );
	$check( '  and nothing latched', false === get_option( 'wpss_demo_payments', false ) );

	$check( '  and the owner is told, with Offline on beside it', isset( ( new \WPSellServices\Admin\Admin() )->get_setup_health_problems()['demo'] ) );

	// The on/off switch in the Payment methods table is an owner's choice too (captured, not written).
	$written = array();
	$capture = static function ( $value, $old ) use ( &$written ) {
		$written = (array) $value;
		return $old;
	};
	add_filter( 'pre_update_option_wpss_offline_settings', $capture, 10, 2 );
	wpss_save_payment_methods( array(), array( 'offline' => true ) );
	remove_filter( 'pre_update_option_wpss_offline_settings', $capture );
	$offline_saved = $written;
	$check( 'Offline switched on in the table: no demo payments', ! wpss_demo_payments_enabled() );

	// 1b. The owner saved the Offline settings: a bank transfer store never shows buyers a free test payment.
	$offline_saved = array( 'enabled' => '1', 'title' => 'Bank transfer', 'description' => '', 'auto_hold_hours' => 0, 'instructions' => 'IBAN' );
	$check( 'Offline saved by the owner, no order yet: no demo payments', ! wpss_demo_payments_enabled() );
	$offline_saved = array( 'enabled' => '1', 'title' => 'Manual / Offline payment', 'instructions' => 'x' );
	$check( 'A store set up before 2.1.1, Offline never saved, no order yet: no demo payments', ! wpss_demo_payments_enabled() );
	$offline_saved = null;
	remove_filter( 'query', $no_orders );
	add_filter( 'query', $real_order );
	$check( 'The default Offline with a real order: the Terms notice is due', wpss_terms_notice_due() );
	remove_filter( 'query', $real_order );
	delete_option( 'wpss_demo_payments' );
	add_filter( 'query', $no_orders );

	// 2. Fresh install with no real method: the demo checkout is offered.
	$prop->setValue( $plugin, array_intersect_key( $all, array_flip( array( 'test' ) ) ) );
	$check( 'Fresh install, no method on: demo payments offered', wpss_demo_payments_enabled() );
	remove_filter( 'query', $no_orders );

	// 2b. Right after Import demo data (Test-paid orders plus unpaid ones with no method): still offered, nothing latched.
	delete_option( 'wpss_demo_payments' );
	add_filter( 'query', $demo_only );
	$check( 'Demo-seeded orders only: demo payments still offered', wpss_demo_payments_enabled() );
	$check( '  and nothing latched', false === get_option( 'wpss_demo_payments', false ) );
	remove_filter( 'query', $demo_only );

	// 3. The store has real orders: latched off, and it stays off with every method switched off.
	add_filter( 'query', $real_order );
	$check( 'Store with a real order: demo off', ! wpss_demo_payments_enabled() );
	$check( '  and latched (wpss_demo_payments = live, the automatic latch, not the owner\'s no)', 'live' === get_option( 'wpss_demo_payments' ) );
	remove_filter( 'query', $real_order );
	add_filter( 'query', $no_orders );
	$check( '  still off later with no method enabled (Stripe off to rotate keys)', ! wpss_demo_payments_enabled() );
	remove_filter( 'query', $no_orders );

	// 4. The Terms notice reads the same rule: Offline alone on a fresh site is not due.
	delete_option( 'wpss_demo_payments' );
	add_filter( 'query', $no_orders );
	$prop->setValue( $plugin, array_intersect_key( $all, array_flip( array( 'offline', 'test' ) ) ) );
	$check( 'Terms notice not due on a fresh Offline-only site', ! wpss_terms_notice_due() );
	remove_filter( 'query', $no_orders );
} finally {
	remove_filter( 'pre_option_wpss_offline_settings', $offline );
	remove_filter( 'query', $no_orders );
	remove_filter( 'query', $demo_only );
	remove_filter( 'query', $real_order );
	$prop->setValue( $plugin, $all );
	null === $saved ? delete_option( 'wpss_demo_payments' ) : update_option( 'wpss_demo_payments', $saved );
}

echo $fails ? "\n{$fails} FAILED\n" : "\nall passed\n";
