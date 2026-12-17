<?php
/**
 * The suggested privacy text reaches Settings > Privacy > Policy guide and names what the marketplace
 * stores and sends (billing, VAT number to VIES, payment providers, payouts, what erasure keeps).
 * Over HTTP: wp_add_privacy_policy_content() only runs in wp-admin.
 *
 * @package WPSellServices
 */
require_once WP_PLUGIN_DIR . '/wp-sell-services/tests/Factories/SessionCookies.php';
$fails=0; $check=function($l,$ok)use(&$fails){echo ($ok?'PASS':'FAIL')."  $l\n"; if(!$ok)$fails++;};
$cookies = \WPSellServices\Tests\Factories\SessionCookies::for_user(1);
$html = (string) wp_remote_retrieve_body( wp_remote_get( admin_url('options-privacy.php?tab=policyguide'), array('cookies'=>$cookies,'timeout'=>30) ) );
\WPSellServices\Tests\Factories\SessionCookies::end(1);
$check('policy guide carries the marketplace section once', 1 === substr_count($html, '>Marketplace<'));
// Core keeps a snapshot of each plugin's text on the privacy page and still prints it after the plugin
// stops adding it, marked removed; so the page alone proves nothing. The snapshot must be current.
$snap = array_values( array_filter( (array) get_post_meta( (int) get_option( 'wp_page_for_privacy_policy' ), '_wp_suggested_privacy_policy_content' ), static fn( $m ) => 'WP Sell Services' === ( $m['plugin_name'] ?? '' ) ) );
$check( 'the stored snapshot is current, not marked removed', 1 === count( $snap ) && empty( $snap[0]['removed'] ) );
foreach (['VIES','tax or VAT number','Stripe','erased','payout details'] as $w) $check("names: $w", str_contains($html,$w));
echo $fails? "$fails failed\n":"All passed\n";
