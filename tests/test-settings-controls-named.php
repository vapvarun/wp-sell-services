<?php
/**
 * Every settings control has an accessible name.
 *
 * Core prints a row title as <label for> only for a field that passes label_for, and only 2 of 67 did,
 * so screen readers announced the text, number and select inputs with no name (Basecamp 10617818834).
 * Settings::label_single_controls() sets it once for every single-control renderer. Checked over HTTP
 * on the settings page as an admin: every visible input, select and textarea is named by a <label for>,
 * a wrapping <label>, aria-label or aria-labelledby, and the general tab's currency select is named by
 * its row title.
 *
 * Run: wp eval-file tests/test-settings-controls-named.php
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

$response = wp_remote_get( admin_url( 'admin.php?page=wpss-settings' ), array( 'cookies' => SessionCookies::for_user( $admin ), 'timeout' => 30, 'sslverify' => false ) );
SessionCookies::end( $admin );

$html = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
$check( 'the settings page loads', str_contains( $html, 'wpss-settings-content' ) );

// Script templates (core's media modal) are not in the live page.
$live = (string) preg_replace( '#<script\b[^>]*>.*?</script>#is', '', $html );
$doc  = new DOMDocument();
libxml_use_internal_errors( true );
$doc->loadHTML( '<?xml encoding="utf-8"?>' . $live );
libxml_clear_errors();
$xpath = new DOMXPath( $doc );

$label_for = array();
foreach ( $xpath->query( '//label[@for]' ) as $label ) {
	$label_for[ $label->getAttribute( 'for' ) ] = trim( $label->textContent );
}

$unnamed = array();
foreach ( $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " wpss-settings-content ")]//*[self::input or self::select or self::textarea]' ) as $control ) {
	$type = strtolower( $control->getAttribute( 'type' ) );
	if ( in_array( $type, array( 'hidden', 'submit', 'button' ), true ) ) {
		continue;
	}
	$id    = $control->getAttribute( 'id' );
	$named = ( '' !== $id && '' !== ( $label_for[ $id ] ?? '' ) )
		|| '' !== trim( $control->getAttribute( 'aria-label' ) )
		|| '' !== trim( $control->getAttribute( 'aria-labelledby' ) )
		|| $xpath->query( 'ancestor::label', $control )->length > 0;
	if ( ! $named ) {
		$unnamed[] = $control->nodeName . '[' . ( $id ?: $control->getAttribute( 'name' ) ) . ']';
	}
}

$check( 'every settings control has an accessible name', array() === $unnamed, count( $unnamed ) . ': ' . implode( ', ', $unnamed ) );
$check( 'a select is named by its row title', '' !== ( $label_for['currency'] ?? '' ), 'currency label: ' . ( $label_for['currency'] ?? 'none' ) );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
