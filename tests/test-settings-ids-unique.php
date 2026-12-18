<?php
/**
 * The settings page gives every element its own id.
 *
 * Every tab renders on one page, and the field renderers used the bare field key as the id, so the
 * offline-proof and real-time switches were both id="enabled" (and both real-time and display
 * currency fields app_id): a label or script naming the id reached the wrong control. Fetched over
 * HTTP as an admin. Core's own settings_fields() repeats _wpnonce and _wp_http_referer on every
 * form; that is core behaviour and is skipped (Basecamp 10504204482).
 *
 * Run: wp eval-file tests/test-settings-ids-unique.php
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

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
$admin  = (int) ( $admins[0] ?? 0 );

$response = wp_remote_get(
	admin_url( 'admin.php?page=wpss-settings' ),
	array( 'cookies' => SessionCookies::for_user( $admin ), 'timeout' => 30, 'sslverify' => false )
);
SessionCookies::end( $admin );

$html = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
$check( 'the settings page loads', str_contains( $html, 'wpss-settings-content' ), is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response ) );

// Ids inside <script> templates (core's media modal) are not in the live page.
$live = (string) preg_replace( '#<script\b[^>]*>.*?</script>#is', '', $html );
preg_match_all( '/\sid="([^"]+)"/', $live, $m );
$counts = array_count_values( $m[1] );
unset( $counts['_wpnonce'], $counts['_wp_http_referer'] );
$dupes = array_filter( $counts, static fn( $n ) => $n > 1 );

$check( 'no id repeats on the settings page', array() === $dupes, implode( ', ', array_map( static fn( $id, $n ) => "{$id} x{$n}", array_keys( $dupes ), $dupes ) ) );
$check( 'the offline-proof switch has its own id', 1 === ( $counts['wpss-offline-receipts-enabled'] ?? 0 ) );
$check( 'a field with no id of its own keeps its key as the id', 1 === ( $counts['platform_name'] ?? $counts['currency'] ?? 0 ) );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
