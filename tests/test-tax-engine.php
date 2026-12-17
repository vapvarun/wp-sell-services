<?php
/**
 * The tax engine (Wbcom Tax Standard sections 2, 3, 9 and 12; src/functions/tax.php).
 *
 * 1. Shared fixture: our reader over tests/fixtures/wbcom-tax-rules.json gives the same figures as
 *    Learnomy, BuddyNext and ConnectPress (the exemption cases wait for the reverse-charge step).
 * 2. Rounding sweep: exclusive and inclusive tax equal the exact half-up answer (bcmath) over
 *    300,000 price x rate cases, on whatever PHP runs this (CI: 8.1 to 8.5).
 * 3. Resolution order: state rule, country rule, site rate, wpss_tax_rate last; tax off is 0 even
 *    with the filter attached; the deprecated wpss_checkout_tax_rate still applies while tax is on.
 * 4. Upgrade: the 2.1.0 seeding never changes what WPSS charges.
 * 5. Settings save: keeps own_rates and rules, edits the shared rules while following them, and
 *    refuses a rate outside 0 to 100 with a message instead of clamping it.
 *
 * Fails on 2.0.0: none of these functions exist there. Every option it touches is restored.
 *
 * Run: wp eval-file tests/test-tax-engine.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$saved_tax    = get_option( 'wpss_tax', null );
$saved_shared = get_option( 'wbcom_tax_rules', null );
$restore      = static function () use ( $saved_tax, $saved_shared ) {
	null === $saved_tax ? delete_option( 'wpss_tax' ) : update_option( 'wpss_tax', $saved_tax );
	null === $saved_shared ? delete_option( 'wbcom_tax_rules' ) : update_option( 'wbcom_tax_rules', $saved_shared );
};
add_filter( 'deprecated_hook_trigger_error', '__return_false' );

try {
	// 1. Shared fixture.
	$fixture = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/wbcom-tax-rules.json' ), true );
	update_option( 'wbcom_tax_rules', $fixture['option'] );
	update_option( 'wpss_tax', array( 'own_rates' => 0 ) );
	foreach ( $fixture['cases'] as $case ) {
		if ( ! empty( $case['exemption'] ) || ! empty( $case['buyer']['tax_number'] ) ) {
			echo 'SKIP  fixture: ' . $case['what'] . " (reverse charge and exempt buyers come with the exemption step)\n";
			continue;
		}
		$quote = wpss_tax_quote(
			(float) $case['amount'],
			$case['currency'],
			array(
				'billing_country' => $case['buyer']['country'],
				'billing_state'   => $case['buyer']['state'],
			)
		);
		$lines = array_map( static fn( array $c ): array => array( $c['name'], $c['tax'] ), $quote['components'] );
		$want  = array_map( static fn( array $l ): array => array( $l[0], (float) $l[1] ), $case['lines'] );
		$ok    = abs( $quote['tax'] - $case['tax'] ) < 0.0001 && abs( $quote['gross'] - $case['gross'] ) < 0.0001 && wp_json_encode( $lines ) === wp_json_encode( $want );
		$check( 'fixture: ' . $case['what'], $ok, wp_json_encode( array( $quote['tax'], $quote['gross'], $lines ) ) );
	}

	// 2. Rounding sweep against exact decimal arithmetic.
	$half_up = static function ( string $exact ): int {
		return (int) bcadd( $exact, '0.5', 0 );
	};
	$rates   = array( '0.5', '2.9', '5', '6.35', '7.5', '8.25', '8.875', '9.975', '10', '13', '15.4738', '17.5', '19', '20', '21' );
	$bad     = array();
	$cases   = 0;
	for ( $minor = 1; $minor <= 10000; $minor++ ) {
		foreach ( $rates as $rate ) {
			$exclusive = $half_up( bcdiv( bcmul( (string) $minor, $rate, 6 ), '100', 12 ) );
			$net_inc   = $half_up( bcdiv( bcmul( (string) $minor, '100', 6 ), bcadd( '100', $rate, 6 ), 12 ) );
			$got_ex    = wpss_tax_split_minor( $minor, (float) $rate, false );
			$got_in    = wpss_tax_split_minor( $minor, (float) $rate, true );
			$cases    += 2;
			if ( $got_ex[1] !== $exclusive || $got_ex[2] !== $minor + $exclusive ) {
				$bad[] = "ex {$minor}@{$rate}";
			}
			if ( $got_in[0] !== $net_inc || $got_in[1] !== $minor - $net_inc || $got_in[2] !== $minor ) {
				$bad[] = "in {$minor}@{$rate}";
			}
		}
	}
	$check( "rounding sweep: {$cases} cases equal exact half-up on PHP " . PHP_VERSION, ! $bad, implode( ', ', array_slice( $bad, 0, 5 ) ) );
	$check( 'KWD tax is on the 10-fils step (12.340 at 5% is 0.620)', 620 === wpss_tax_split_minor( 12340, 5, false, wpss_money_step_minor( 'KWD' ) )[1] );
	$check( 'JPY has no step beyond the yen', 1 === wpss_money_step_minor( 'JPY' ) );

	// 3. Resolution order, on WPSS's own rates.
	update_option(
		'wpss_tax',
		array(
			'own_rates'  => 1,
			'enable_tax' => true,
			'tax_rate'   => 10,
			'tax_label'  => 'Tax',
			'rules'      => array(
				array(
					'country'    => 'US',
					'state'      => 'NY',
					'label'      => 'NY tax',
					'components' => array( array( 'name' => 'NY tax', 'rate' => 8.875 ) ),
				),
				array(
					'country'    => 'US',
					'state'      => '',
					'label'      => 'US tax',
					'components' => array( array( 'name' => 'US tax', 'rate' => 5 ) ),
				),
			),
		)
	);
	$at = static fn( string $country, string $state = '' ): float => wpss_tax_rate(
		array(
			'billing_country' => $country,
			'billing_state'   => $state,
		)
	);
	$check( 'order: a state rule wins (US/NY 8.875)', 8.875 === $at( 'US', 'ny' ) );
	$check( 'order: then the country rule (US/CA 5)', 5.0 === $at( 'US', 'CA' ) );
	$check( 'order: then the site rate (GB 10)', 10.0 === $at( 'GB' ) );
	$check( 'order: no address uses the site rate', 10.0 === $at( '' ) );
	$three = static fn(): float => 3.0;
	add_filter( 'wpss_tax_rate', $three );
	$check( 'order: wpss_tax_rate has the last word', 3.0 === $at( 'US', 'NY' ) );
	$quote = wpss_tax_quote( 100, 'USD', array( 'billing_country' => 'US' ) );
	$check( '  and a changed rate is charged as one tax', 1 === count( $quote['components'] ) && 3.0 === $quote['tax'], wp_json_encode( $quote['components'] ) );
	$opt                = get_option( 'wpss_tax' );
	$opt['enable_tax'] = false;
	update_option( 'wpss_tax', $opt );
	$check( 'tax off: 0 even with wpss_tax_rate attached', 0.0 === $at( 'US', 'NY' ) && 0.0 === wpss_tax_quote( 100, 'USD' )['tax'] );
	remove_filter( 'wpss_tax_rate', $three );
	$opt['enable_tax'] = true;
	update_option( 'wpss_tax', $opt );
	$args = null;
	$old  = static function ( $rate, $vendor, $service ) use ( &$args ) {
		$args = array( $vendor, $service );
		return 4.0;
	};
	add_filter( 'wpss_checkout_tax_rate', $old, 10, 3 );
	$check( 'the deprecated wpss_checkout_tax_rate still applies, with vendor and service', 4.0 === wpss_calculate_tax( 100, 7, 42 )['rate'] && array( 7, 42 ) === $args, wp_json_encode( $args ) );
	remove_filter( 'wpss_checkout_tax_rate', $old, 10 );
	$legacy = wpss_calculate_tax( 100, 0, 0 );
	$check( 'wpss_calculate_tax keeps its shape: 100 at 10% is 10 tax, 110 total, 100 net', 10.0 === $legacy['amount'] && 110.0 === $legacy['total'] && 100.0 === $legacy['net'] && false === $legacy['included'], wp_json_encode( $legacy ) );
	$opt['tax_included'] = true;
	update_option( 'wpss_tax', $opt );
	$legacy = wpss_calculate_tax( 110, 0, 0 );
	$check( 'inclusive: 110 holds 10 tax, total stays 110, net 100', 10.0 === $legacy['amount'] && 110.0 === $legacy['total'] && 100.0 === $legacy['net'] && $legacy['included'], wp_json_encode( $legacy ) );

	// 4. Upgrade seeding.
	$schema = new \WPSellServices\Database\SchemaManager();
	$seed   = new ReflectionMethod( $schema, 'seed_shared_tax_rules' );
	$seed->setAccessible( true );
	$ours = array(
		'enable_tax' => true,
		'tax_rate'   => 20,
		'tax_label'  => 'VAT',
	);

	delete_option( 'wbcom_tax_rules' );
	update_option( 'wpss_tax', $ours );
	$check( 'before the upgrade, WPSS reads its own rates even if shared ones exist later', wpss_tax_own_rates() );
	$seed->invoke( $schema );
	$shared = get_option( 'wbcom_tax_rules' );
	$check( 'upgrade, no shared rules: seeded from WPSS and followed', is_array( $shared ) && 20.0 === (float) $shared['default_rate'] && 'VAT' === $shared['default_label'] && $shared['enabled'] && 0 === get_option( 'wpss_tax' )['own_rates'] );
	$check( '  and WPSS still charges 20%', 20.0 === wpss_tax_rate() );

	update_option( 'wpss_tax', $ours );
	$seed->invoke( $schema );
	$check( 'upgrade, shared rules equal: followed', 0 === get_option( 'wpss_tax' )['own_rates'] && empty( get_option( 'wpss_tax' )['rules_review'] ) );

	update_option( 'wbcom_tax_rules', array( 'enabled' => true, 'default_rate' => 7, 'default_label' => 'GST' ) );
	update_option( 'wpss_tax', $ours );
	$seed->invoke( $schema );
	$check( 'upgrade, shared rules differ: WPSS keeps its own, owner asked to review', 1 === get_option( 'wpss_tax' )['own_rates'] && 1 === get_option( 'wpss_tax' )['rules_review'] && 20.0 === wpss_tax_rate() );

	update_option( 'wpss_tax', array( 'enable_tax' => false ) );
	$seed->invoke( $schema );
	$check( 'upgrade, WPSS tax off while the shared copy is on: WPSS stays untaxed', 1 === get_option( 'wpss_tax' )['own_rates'] && 0.0 === wpss_tax_rate() );

	$seed->invoke( $schema );
	$check( 'upgrade runs twice without changing the answer', 1 === get_option( 'wpss_tax' )['own_rates'] && 0.0 === wpss_tax_rate() );

	// 5. Settings save.
	$settings = new \WPSellServices\Admin\Settings();
	update_option( 'wbcom_tax_rules', $fixture['option'] );
	update_option( 'wpss_tax', array( 'own_rates' => 0, 'tax_rate' => 5 ) );
	$saved = $settings->sanitize_tax_settings(
		array(
			'enable_tax' => '1',
			'tax_rate'   => '8.875',
			'tax_label'  => 'Sales tax',
		)
	);
	$shared = get_option( 'wbcom_tax_rules' );
	$check( 'save while following the shared rules: edits them, keeps their country rules', 8.875 === (float) $shared['default_rate'] && 'Sales tax' === $shared['default_label'] && count( $shared['rules'] ) === count( $fixture['option']['rules'] ) && 0 === $saved['own_rates'], wp_json_encode( $shared ) );
	update_option( 'wpss_tax', $saved );
	$saved = $settings->sanitize_tax_settings( array( 'tax_rate' => '150' ) );
	$codes = wp_list_pluck( get_settings_errors( 'wpss_tax' ), 'code' );
	$check( 'a rate of 150 is refused with a message and the previous rate kept', 8.875 === $saved['tax_rate'] && in_array( 'wpss_tax_rate_range', $codes, true ), wp_json_encode( $saved ) );
} finally {
	$restore();
}

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
