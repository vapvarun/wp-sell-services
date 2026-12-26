<?php
/**
 * With another store taking the payments, the cart and checkout shortcodes link to it.
 *
 * They used to redirect and exit, so opening the page in the editor, or listing
 * pages over REST, sent the owner to the store's cart.
 *
 * @package WPSellServices\Tests
 */

declare(strict_types=1);

namespace WPSellServices\Tests\Integration;

use WPSellServices\Frontend\Shortcodes;
use WPSellServices\Integrations\Contracts\CheckoutProviderInterface;
use WPSellServices\Integrations\Contracts\EcommerceAdapterInterface;
use WPSellServices\Tests\TestCase;

class StoreShortcodesNeverRedirectTest extends TestCase {

	public function test_cart_and_checkout_return_a_link(): void {
		if ( headers_sent() ) {
			$this->markTestSkipped( 'The old redirect only ran before output: run with php -d output_buffering=1000000.' );
		}
		$manager = wpss()->get_integration_manager();
		$active  = new \ReflectionProperty( $manager, 'active_adapter' );
		$before  = $active->getValue( $manager );
		$store   = $this->createStub( EcommerceAdapterInterface::class );
		$store->method( 'get_id' )->willReturn( 'woocommerce' );
		$checkout = $this->createStub( CheckoutProviderInterface::class );
		$checkout->method( 'get_checkout_url' )->willReturn( home_url( '/store-checkout/' ) );
		$store->method( 'get_checkout_provider' )->willReturn( $checkout );
		$active->setValue( $manager, $store );
		// On a page of its own, as in the editor preview: not the store's page.
		$query = $GLOBALS['wp_query'];
		$page  = new \WP_Query();

		$page->queried_object    = new \stdClass();
		$page->queried_object_id = PHP_INT_MAX;
		$GLOBALS['wp_query']     = $page;
		$no_redirect = static function ( $to ) {
			throw new \RuntimeException( 'redirected to ' . $to );
		};
		add_filter( 'wp_redirect', $no_redirect );

		try {
			$shortcodes = ( new \ReflectionClass( Shortcodes::class ) )->newInstanceWithoutConstructor();
			$this->assertStringContainsString( 'handled by the store', $shortcodes->cart_page() );
			$this->assertStringContainsString( 'handled by the store', $shortcodes->checkout_fallback() );
		} finally {
			remove_filter( 'wp_redirect', $no_redirect );
			$active->setValue( $manager, $before );
			$GLOBALS['wp_query'] = $query;
		}
	}
}
