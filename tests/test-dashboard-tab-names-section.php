<?php
/**
 * The dashboard's browser tab and page heading name the same section.
 *
 * Every section's tab read "Dashboard", because the section is resolved inside the shortcode after the
 * title has printed, and Pro's Subscription section had no heading title at all (Basecamp 10617904533).
 * Checked over HTTP as a vendor: for each section, the <title> starts with the page heading.
 *
 * Run: wp eval-file tests/test-dashboard-tab-names-section.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/Factories/SessionCookies.php';

use WPSellServices\Tests\Factories\SessionCookies;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$admins  = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
$user    = (int) $admins[0];
$cookies = SessionCookies::for_user( $user );

foreach ( array( 'sales', 'portfolio', 'earnings', 'notifications' ) as $section ) {
	$html = (string) wp_remote_retrieve_body( wp_remote_get( wpss_get_dashboard_url( $section ), array( 'cookies' => $cookies, 'timeout' => 30 ) ) );
	preg_match( '#<title>([^<]*)</title>#', $html, $t );
	preg_match( '#class="wpss-dashboard__title[^"]*"[^>]*>\s*([^<]+?)\s*<#', $html, $h );
	$tab     = html_entity_decode( $t[1] ?? '', ENT_QUOTES );
	$heading = html_entity_decode( $h[1] ?? '', ENT_QUOTES );
	$check( "{$section}: the tab names the section", '' !== $heading && str_starts_with( $tab, $heading . ' ' ), "tab '{$tab}', heading '{$heading}'" );
}

SessionCookies::end( $user );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
