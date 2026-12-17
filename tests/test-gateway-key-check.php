<?php
/**
 * Gateway keys are checked with the processor when they change (owner, 2026-12-17; Tax Standard section 13):
 * only keys that pass are offered at checkout; refused or unconfirmed new keys are hidden until a save passes.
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
$prop->setValue( $live, $out + array( 'enabled' => '1' ) );
$check( 'Stripe: refused keys are flagged and take the gateway out of checkout', '0' === ( $out['verified_test'] ?? '' ) && ! $live->is_enabled(), wp_json_encode( $out ) );
$prop->setValue( $live, array( 'verified_test' => '1', 'enabled' => '1' ) + $out );
$check( '  the same keys once accepted keep it in checkout', $live->is_enabled() );

// 3. No answer (timeout, 500): new keys stay hidden until a save passes.
$answer = 0;
$out    = $stripe->sanitize_settings( $keys );
$prop->setValue( $live, $out + array( 'enabled' => '1' ) );
$check( 'Stripe: no answer marks new keys unchecked and keeps them from checkout', 'unchecked' === ( $out['verified_test'] ?? '' ) && ! $live->is_enabled() );
$answer = 500;
$out    = $stripe->sanitize_settings( $keys );
$check( 'Stripe: a 500 is no answer too', 'unchecked' === ( $out['verified_test'] ?? '' ) );

// 4. Keys unchanged since the last save: the saved flag is kept, no request is made.
$answer = 200;
$urls   = array();
add_filter( 'pre_option_wpss_stripe_settings', $pre = static fn() => $keys + array( 'verified_test' => '0', 'verified_test_at' => '2026-12-01 10:00:00' ) );
$out = $stripe->sanitize_settings( $keys );
remove_filter( 'pre_option_wpss_stripe_settings', $pre );
$check( 'Stripe: unchanged keys keep their flag without a new request', '0' === ( $out['verified_test'] ?? '' ) && array() === $urls );

// 5. Keys saved before 2.1.0 have no flag and stay offered.
$prop->setValue( $live, $keys + array( 'enabled' => '1' ) );
$check( 'keys saved before 2.1.0 (no flag) stay offered', $live->is_enabled() );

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

// 7. The owner sees why on the screen they land on: the save says it, and the Payment methods row and card name it.
$GLOBALS['wp_settings_errors'] = array();
$answer = 401;
$stripe->sanitize_settings( $keys + array( 'test_secret_key' => 'sk_test_wrong2' ) );
$stripe->sanitize_settings( $keys + array( 'test_secret_key' => 'sk_test_wrong2' ) ); // options.php may sanitize twice.
$said = wp_list_filter( get_settings_errors(), array( 'code' => 'wpss_keys_stripe_test' ) );
$check( 'a refused save shows one error naming the refusal', 1 === count( $said ) && false !== strpos( (string) current( $said )['message'], 'refused your test keys' ), wp_json_encode( get_settings_errors() ) );
$GLOBALS['wp_settings_errors'] = array();
$answer = 0;
$stripe->sanitize_settings( $keys + array( 'test_secret_key' => 'sk_test_wrong3' ) );
$check( '  no answer says save again', false !== strpos( (string) ( current( get_settings_errors() )['message'] ?? '' ), 'could not be checked' ) );
$GLOBALS['wp_settings_errors'] = array();
$answer = 200;
$stripe->sanitize_settings( $keys + array( 'test_secret_key' => 'sk_test_ok4' ) );
$check( '  accepted keys add no error, so the save reads "Settings saved."', array() === get_settings_errors() );

$row = static function ( string $flag ): array {
	$f = static fn( $v ) => array_merge( (array) $v, array( 'enabled' => '1', 'verified_test' => $flag, 'verified_live' => $flag ) );
	// option_ runs only for a stored option, default_option_ only for a missing one (a site that never saved Stripe).
	add_filter( 'option_wpss_stripe_settings', $f );
	add_filter( 'default_option_wpss_stripe_settings', $f );
	$r = current( wp_list_filter( wpss_payment_method_rows(), array( 'id' => 'stripe' ) ) ) ?: array();
	remove_filter( 'option_wpss_stripe_settings', $f );
	remove_filter( 'default_option_wpss_stripe_settings', $f );
	return $r;
};
$check( 'Payment methods row: refused keys read "Keys refused"', 'keys_refused' === ( $row( '0' )['status'] ?? '' ) && 'Keys refused' === ( $row( '0' )['status_label'] ?? '' ), wp_json_encode( $row( '0' ) ) );
$check( '  unchecked keys read "Keys not checked, save again"', 'keys_unchecked' === ( $row( 'unchecked' )['status'] ?? '' ) );
$check( '  accepted keys are not flagged', ! in_array( $row( '1' )['status'] ?? '', array( 'keys_refused', 'keys_unchecked' ), true ) );
$check( '  keys from before 2.1.0 (no flag) are not flagged', ! in_array( $row( '' )['status'] ?? '', array( 'keys_refused', 'keys_unchecked' ), true ) );

remove_filter( 'pre_http_request', $stub, 10 );
$check( 'the saved Stripe settings were not touched', $saved === (array) get_option( 'wpss_stripe_settings', array() ) );

echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
