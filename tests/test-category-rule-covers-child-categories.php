<?php
/**
 * A category commission rule covers the category's children (Basecamp 10593521508).
 *
 * WordPress does not assign a parent category to a post filed under a child, so a rule on Design
 * missed a service in Design > Logo Design and the global rate applied. The rule now matches
 * services in any child of its categories.
 *
 * Run: wp eval-file tests/test-category-rule-covers-child-categories.php
 *
 * Creates a parent and child category and a service (QA-CAT-*) and deletes them.
 *
 * @package WPSellServices
 */

use WPSellServicesPro\TieredCommission\Rules\CategoryCommissionRule;

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

if ( ! class_exists( CategoryCommissionRule::class ) ) {
	echo "SKIP  Pro tiered commission is not active\n";
	return;
}

$tax     = 'wpss_service_category';
$parent  = wp_insert_term( 'QA-CAT parent ' . wp_generate_password( 4, false ), $tax );
$child   = wp_insert_term( 'QA-CAT child ' . wp_generate_password( 4, false ), $tax, array( 'parent' => $parent['term_id'] ) );
$other   = wp_insert_term( 'QA-CAT other ' . wp_generate_password( 4, false ), $tax );
$service = wp_insert_post( array( 'post_type' => 'wpss_service', 'post_title' => 'QA-CAT service', 'post_status' => 'publish' ) );
wp_set_object_terms( $service, array( (int) $child['term_id'] ), $tax );
clean_term_cache( array( (int) $parent['term_id'], (int) $child['term_id'] ), $tax );

$rule = static fn( int $term ) => new CategoryCommissionRule(
	(object) array(
		'id'         => 0,
		'name'       => 'QA-CAT rule',
		'rule_type'  => 'category',
		'rate_type'  => 'percentage',
		'rate'       => 15,
		'priority'   => 10,
		'is_active'  => 1,
		'conditions' => wp_json_encode( array( 'category_ids' => array( $term ) ) ),
	)
);

try {
	$check( 'a rule on the parent matches a service filed only under its child', $rule( (int) $parent['term_id'] )->matches( 0, 0, array( 'service_id' => $service ) ) );
	$check( 'a rule on the child itself still matches', $rule( (int) $child['term_id'] )->matches( 0, 0, array( 'service_id' => $service ) ) );
	$check( 'a rule on an unrelated category does not', ! $rule( (int) $other['term_id'] )->matches( 0, 0, array( 'service_id' => $service ) ) );
} finally {
	wp_delete_post( $service, true );
	wp_delete_term( (int) $child['term_id'], $tax );
	wp_delete_term( (int) $parent['term_id'], $tax );
	wp_delete_term( (int) $other['term_id'], $tax );
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
