<?php
/**
 * A suspended seller's service page neither sells nor gets indexed.
 *
 * The catalog, cart and checkout already refused a suspended seller, but the service page opened by a
 * direct link still showed an enabled buy button that ended in a 409, and stayed index,follow
 * (Basecamp 10617827161). wpss_service_is_off_market() is now the one rule for the buy button, the robots
 * meta, Yoast, Rank Math and the sitemaps. Checked over HTTP: an active seller's page sells and is
 * indexable; suspended, the button is disabled with the reason, robots is noindex and the core sitemap
 * leaves the service out; reactivated, it sells again. On vacation it does not sell but stays indexed and in the
 * sitemap (Basecamp 10618431983).
 *
 * Run: wp eval-file tests/test-off-market-service-page.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/Factories/UserFactory.php';
require_once __DIR__ . '/Factories/ServiceFactory.php';

use WPSellServices\Services\VendorService;
use WPSellServices\Tests\Factories\ServiceFactory;
use WPSellServices\Tests\Factories\UserFactory;

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

add_filter( 'pre_wp_mail', '__return_true' );

$suffix  = wp_rand( 10000, 99999 );
$vendor  = UserFactory::vendor( array( 'user_login' => 'wpss_om_' . $suffix, 'user_email' => 'wpss_om_' . $suffix . '@example.test' ) );
$service = ServiceFactory::simple( array( 'vendor_id' => $vendor->ID ) );
$id      = (int) ( is_array( $service ) ? $service['id'] : $service->id );
$check( 'fixture service is published', 'publish' === get_post_status( $id ), (string) get_post_status( $id ) );

$page = static function () use ( $id ): string {
	return (string) wp_remote_retrieve_body( wp_remote_get( get_permalink( $id ), array( 'timeout' => 30 ) ) );
};
$sells   = static fn( string $html ): bool => (bool) preg_match( '/class="[^"]*\bwpss-order-btn\b(?!--)[^"]*"/', $html );
$noindex = static fn( string $html ): bool => (bool) preg_match( '/<meta name=[\'"]robots[\'"][^>]*noindex/i', $html );
$map_why = '';
$mapped  = static function () use ( $id, &$map_why ): bool {
	// The SEO hooks load on front-end requests only, so ask the real core sitemap.
	$url      = (string) get_sitemap_url( 'posts', 'wpss_service', 1 );
	$response = wp_remote_get( $url, array( 'timeout' => 30 ) );
	$xml      = (string) wp_remote_retrieve_body( $response );
	$map_why  = sprintf( '%s answered %s with %d <loc>; looking for %s', $url, wp_remote_retrieve_response_code( $response ), substr_count( $xml, '<loc>' ), get_permalink( $id ) ) . ' | ' . substr( trim( wp_strip_all_tags( $xml ) ), 0, 80 );
	return str_contains( $xml, '<loc>' . esc_url( get_permalink( $id ) ) . '</loc>' );
};

$contact = static fn( string $html ): bool => str_contains( $html, 'wpss-contact-btn' );
$profile = static fn(): string => (string) wp_remote_retrieve_body( wp_remote_get( wpss_get_vendor_url( (int) $vendor->ID ), array( 'timeout' => 30 ) ) );

$html = $page();
$check( 'active seller: the buy button is live', $sells( $html ) );
$check( 'active seller: Contact me is offered', $contact( $html ) );
$check( 'active seller: the page is indexable', ! $noindex( $html ) );
$check( '  in exactly one robots tag', 1 === preg_match_all( '/<meta name=[\'"]robots[\'"]/i', $html ) );
$check( 'active seller: the service is in the sitemap', $mapped(), $map_why );

// Vacation blocks buying only; the page stays indexed and in the sitemap (owner, Basecamp 10618431983).
$repo = new \WPSellServices\Database\Repositories\VendorProfileRepository();
$repo->set_vacation_mode( (int) $vendor->ID, true, 'Back soon' );
$html = $page();
$check( 'vacation: no live buy button', ! $sells( $html ) );
$check( 'vacation: the page stays indexable', ! $noindex( $html ) );
$check( 'vacation: the service stays in the sitemap', $mapped(), $map_why );
$check( 'vacation: not off the market', ! wpss_service_is_off_market( $id ) );
$check( 'vacation: still hidden from the catalog list', in_array( (int) $vendor->ID, wpss_get_unlisted_seller_ids(), true ) );
$repo->set_vacation_mode( (int) $vendor->ID, false );

( new VendorService() )->set_status( $vendor->ID, 'suspended', 'test' );
$html = $page();
$check( 'suspended: no live buy button', ! $sells( $html ) );
$check( 'suspended: a disabled button says why', str_contains( $html, 'wpss-order-btn--disabled' ) && str_contains( $html, 'This vendor is not taking new orders right now.' ) );
$check( 'suspended: robots is noindex', $noindex( $html ) );
$check( '  in exactly one robots tag', 1 === preg_match_all( '/<meta name=[\'"]robots[\'"]/i', $html ) );
$check( 'suspended: the service leaves the sitemap', ! $mapped() );
// The server refuses a message to a suspended seller, so no door offers one (QA nit on 10617827161).
$check( 'suspended: no Contact me on the service page', ! $contact( $html ) );

( new VendorService() )->set_status( $vendor->ID, 'active', '' );
// A suspended account with a still-active vendor row: the profile renders, and the server refuses messages.
update_user_meta( (int) $vendor->ID, 'wpss_account_status', 'suspended' );
$html = $profile();
$check( 'account suspended: the profile renders', str_contains( $html, 'wpss-profile-actions' ) );
$check( 'account suspended: no Contact me on the profile', ! str_contains( $html, 'wpss-contact-btn' ) && ! str_contains( $html, 'Contact me' ) );
delete_user_meta( (int) $vendor->ID, 'wpss_account_status' );
$check( 'account back in standing: Contact me on the profile', str_contains( $profile(), 'wpss-contact-btn' ) || str_contains( $profile(), 'Contact me' ) );

( new VendorService() )->set_status( $vendor->ID, 'active', '' );
$html = $page();
$check( 'reactivated: the buy button is back', $sells( $html ) );
$check( 'reactivated: Contact me is back', $contact( $html ) );

ServiceFactory::cleanup();
UserFactory::cleanup();

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
