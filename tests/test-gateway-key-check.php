<?php
/**
 * Gateway keys are checked with the processor when they change (owner, 2026-12-17): accepted keys are marked
 * verified, keys the processor refuses take the gateway out of checkout, and no answer changes nothing.
 *
 * Calls sanitize_settings() only, with HTTP stubbed: no saved setting changes and no call leaves the machine.
 *
 * Run: wp eval-file tests/test-gateway-key-check.php
 *
 * @package WPSellServices
 */

use WPSellServices\Integrations\PayPal\PayPalGateway;
use WPSellServices\Integrations\Stripe\StripeGateway;

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$answer = 200;
$urls   = array();
add_filter(
	'pre_http_request',
	$stub = static function ( $pre, $args, $url ) use ( &$answer, &$urls ) {
		$urls[] = $url;
		if ( 0 === $answer ) {
			return new WP_Error( 'http_request_failed', 'timed out' );
		}
		return array(
			'headers'  => array(),
			'body'     => '{}',
			'response' => array( 'code' => $answer, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);
$rejected = static function ( object $gw, array $settings ): bool {
	$m = new ReflectionMethod( $gw, 'keys_rejected' );
	return $m->invoke( $gw, $settings );
};

$stripe = new StripeGateway();
$saved  = (array) get_option( 'wpss_stripe_settings', array() );
$keys   = array(
	'test_mode'            => '1',
	'test_secret_key'      => 'sk_test_' . wp_generate_password( 12, false ),
	'test_publishable_key' => 'pk_test_qa',
);

// 1. New keys the processor accepts: verified, with the time.
$urls = array();
$out  = $stripe->sanitize_settings( $keys );
$check( 'Stripe: new keys are checked once against /v1/balance and marked verified', '1' === ( $out['verified_test'] ?? '' ) && '' !== ( $out['verified_test_at'] ?? '' ) && array( 'https://api.stripe.com/v1/balance' ) === $urls, wp_json_encode( $urls ) );

// 2. Refused: flagged '0', and the gateway leaves checkout in that mode.
$answer = 401;
$out    = $stripe->sanitize_settings( $keys + array( 'test_secret_key' => 'sk_test_wrong' ) );
$live = new StripeGateway();
$prop = new ReflectionProperty( $live, 'settings' );
$prop->setAccessible( true );
$prop->setValue( $live, $out + array( 'enabled' => '1' ) );
$check( 'Stripe: refused keys are flagged and take the gateway out of checkout', '0' === ( $out['verified_test'] ?? '' ) && ! $live->is_enabled(), wp_json_encode( $out ) );
$prop->setValue( $live, array( 'verified_test' => '1', 'enabled' => '1' ) + $out );
$check( '  the same keys once accepted keep it in checkout', $live->is_enabled() );

// 3. No answer (timeout, 500): nothing is written, so the gateway stays offered.
$answer = 0;
$out    = $stripe->sanitize_settings( $keys );
$check( 'Stripe: no answer writes no flag', ! isset( $out['verified_test'] ) );
$answer = 500;
$out    = $stripe->sanitize_settings( $keys );
$check( 'Stripe: a 500 writes no flag either', ! isset( $out['verified_test'] ) );

// 4. Keys unchanged since the last save: the saved flag is kept, no request is made.
$answer = 200;
$urls   = array();
add_filter( 'pre_option_wpss_stripe_settings', $pre = static fn() => $keys + array( 'verified_test' => '0', 'verified_test_at' => '2026-12-01 10:00:00' ) );
$out = $stripe->sanitize_settings( $keys );
remove_filter( 'pre_option_wpss_stripe_settings', $pre );
$check( 'Stripe: unchanged keys keep their flag without a new request', '0' === ( $out['verified_test'] ?? '' ) && array() === $urls );

// 5. An install from before 2.1.0 has no flag: not rejected.
$check( 'no flag (an older install) counts as fine', ! $rejected( $stripe, array( 'test_mode' => '1' ) ) );

// 6. PayPal checks with an OAuth token request on the sandbox host.
$urls = array();
$out  = ( new PayPalGateway() )->sanitize_settings(
	array(
		'sandbox_mode'          => '1',
		'sandbox_client_id'     => 'qa_id_' . wp_generate_password( 8, false ),
		'sandbox_client_secret' => 'qa_secret',
	)
);
$check( 'PayPal: new sandbox keys are checked with an OAuth token request', '1' === ( $out['verified_test'] ?? '' ) && array( 'https://api-m.sandbox.paypal.com/v1/oauth2/token' ) === $urls, wp_json_encode( $urls ) );

// 7. Razorpay (Pro), when present.
if ( class_exists( '\WPSellServicesPro\Integrations\Razorpay\RazorpayGateway' ) ) {
	$urls = array();
	$out  = ( new \WPSellServicesPro\Integrations\Razorpay\RazorpayGateway() )->sanitize_settings(
		array(
			'test_mode'       => '1',
			'test_key_id'     => 'rzp_test_' . wp_generate_password( 8, false ),
			'test_key_secret' => 'qa_secret',
		)
	);
	$check( 'Razorpay: new test keys are checked against /v1/payments', '1' === ( $out['verified_test'] ?? '' ) && array( 'https://api.razorpay.com/v1/payments?count=1' ) === $urls, wp_json_encode( $urls ) );
}

remove_filter( 'pre_http_request', $stub, 10 );
$check( 'the saved Stripe settings were not touched', $saved === (array) get_option( 'wpss_stripe_settings', array() ) );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
