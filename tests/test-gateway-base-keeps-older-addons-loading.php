<?php
/**
 * A method added to the gateway base class must not clash with a gateway an older add-on ships.
 *
 * Pro 2.0.0's RazorpayGateway declares a private is_test_mode(). A public is_test_mode() in
 * AbstractPaymentGateway made PHP refuse that class ("Access level ... must be public"), so updating
 * Free before Pro took the whole site down. Test mode is therefore read through
 * AbstractPaymentGateway::gateway_in_test_mode(), which asks only when the gateway's own method is callable.
 *
 * Run: wp eval-file tests/test-gateway-base-keeps-older-addons-loading.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

use WPSellServices\Integrations\Gateways\AbstractPaymentGateway;

$fails = 0;
$check = static function ( string $label, bool $ok ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
};

$base = new ReflectionClass( AbstractPaymentGateway::class );
$check( 'the base class declares no is_test_mode() (Pro 2.0.0 declares it private)', ! $base->hasMethod( 'is_test_mode' ) );

// Every gateway on this site: none may hide a method the base class makes public or protected.
foreach ( (array) wpss()->get_payment_gateways() as $id => $gateway ) {
	$ref    = new ReflectionObject( $gateway );
	$hidden = array();
	foreach ( $base->getMethods() as $m ) {
		if ( $m->isPublic() && $ref->hasMethod( $m->getName() ) && ! $ref->getMethod( $m->getName() )->isPublic() ) {
			$hidden[] = $m->getName();
		}
	}
	$check( "gateway {$id} keeps every public base method public" . ( $hidden ? ' (hides: ' . implode( ', ', $hidden ) . ')' : '' ), ! $hidden );
}

$private = new class() {
	private function is_test_mode(): bool { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		return true;
	}
};
$public  = new class() {
	public function is_test_mode(): bool { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		return true;
	}
};
$check( 'a gateway with a private is_test_mode() reads as live, no error', false === AbstractPaymentGateway::gateway_in_test_mode( $private ) );
$check( 'a gateway with a public is_test_mode() reads its answer', true === AbstractPaymentGateway::gateway_in_test_mode( $public ) );
$check( 'a gateway with no is_test_mode() reads as live', false === AbstractPaymentGateway::gateway_in_test_mode( new stdClass() ) );

exit( $fails ? 1 : 0 );
