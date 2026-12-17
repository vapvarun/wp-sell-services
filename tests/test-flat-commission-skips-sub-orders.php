<?php
/**
 * A flat commission rule applies to the service order, not to its tips, extensions or milestones
 * (Basecamp 10593520876).
 *
 * Pro's flat rule set the fee on every order, sub-orders included: a $15 flat rule took the whole
 * of a $10 tip (and the vendor's credit was dropped), and the same fixed fee was taken again on
 * every extension and milestone. Sub-orders now keep the percentage fee they would have without
 * the rule. A manual order keeps the rate the admin entered: the flat rule replaced it on the fee seam.
 *
 * Run: wp eval-file tests/test-flat-commission-skips-sub-orders.php
 *
 * Creates one flat rule (QA-FLAT-SUB) and deletes it.
 *
 * @package WPSellServices
 */

use WPSellServices\Services\CommissionService;
use WPSellServicesPro\TieredCommission\CommissionRuleRepository;

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

if ( ! class_exists( CommissionRuleRepository::class ) || ! has_filter( 'wpss_commission_fee' ) ) {
	echo "SKIP  Pro tiered commission is not active\n";
	return;
}

global $wpdb;
// A vendor with completed sales, so a volume rule with a minimum of 0.01 matches (as in test-tiered-commission-matches-once.php).
$vendor = (int) $wpdb->get_var( "SELECT vendor_id FROM {$wpdb->prefix}wpss_orders WHERE status = 'completed' AND total > 0 GROUP BY vendor_id ORDER BY SUM( total ) DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
if ( ! $vendor ) {
	echo "SKIP  no vendor with completed sales on this site\n";
	return;
}

$order = static fn( string $platform ) => (object) array( 'id' => 0, 'vendor_id' => $vendor, 'service_id' => 0, 'total' => 10, 'currency' => '', 'platform' => $platform );
$fee   = static fn( string $platform, float $base ) => (float) CommissionService::compute_breakdown( $base, $order( $platform ) )['platform_fee'];

// What each sub-order pays with no rule at all: the percentage default.
$default = array();
foreach ( array( 'tip', 'extension', 'milestone' ) as $p ) {
	$default[ $p ] = $fee( $p, 10.0 );
}

$repo = new CommissionRuleRepository();
$id   = $repo->create(
	array(
		'name'       => 'QA-FLAT-SUB',
		'rule_type'  => 'volume',
		'priority'   => -1000,
		// Stored switched off, so a real checkout on this shared site never meets it; this request alone
		// reads it as active (query filter below).
		'is_active'  => 0,
		'conditions' => array( 'min_earnings' => 0.01 ),
		'rate_type'  => 'flat',
		'rate'       => 15,
	)
);

$see_it = static fn( string $sql ): string => false !== strpos( $sql, 'wpss_pro_commission_rules' ) ? str_replace( 'WHERE is_active = 1', 'WHERE ( is_active = 1 OR id = ' . (int) $id . ' )', $sql ) : $sql;
add_filter( 'query', $see_it );
wp_cache_set_last_changed( CommissionRuleRepository::CACHE_GROUP );

try {
	$check( 'the flat rule was created', $id > 0 );
	$check( 'a service order of 100 pays the flat 15', abs( $fee( 'standalone', 100.0 ) - 15.0 ) < 0.001, (string) $fee( 'standalone', 100.0 ) );
	foreach ( array( 'tip', 'extension', 'milestone' ) as $p ) {
		$got = $fee( $p, 10.0 );
		$check( "a {$p} of 10 keeps its percentage fee ({$default[$p]}), not the flat rule", abs( $got - $default[ $p ] ) < 0.001, (string) $got );
	}

	// Manual order: the admin's 20% must stand against the flat rule.
	$service = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'wpss_service' AND post_status = 'publish' AND post_author = %d LIMIT 1", $vendor ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $service ) {
		$price  = new ReflectionMethod( \WPSellServices\Admin\Pages\ManualOrderPage::class, 'price_manual_order' );
		$priced = $price->invoke( ( new ReflectionClass( \WPSellServices\Admin\Pages\ManualOrderPage::class ) )->newInstanceWithoutConstructor(), $service, '', $vendor, 100.0, array(), 0.0, 20.0 );
		$net    = is_array( $priced ) ? (float) $priced['line']['net'] : 0.0;
		$got    = is_array( $priced ) ? (float) $priced['platform_fee'] : -1.0;
		$check( 'a manual order keeps the admin\'s 20% against the flat rule', $net > 0 && abs( $got - round( $net * 0.2, 2 ) ) < 0.011, is_wp_error( $priced ) ? $priced->get_error_message() : "fee {$got} on net {$net}" );
	} else {
		echo "SKIP  no published service by this vendor for the manual-order case\n";
	}
} finally {
	remove_filter( 'query', $see_it );
	$repo->delete( $id );
	wp_cache_set_last_changed( CommissionRuleRepository::CACHE_GROUP );
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
