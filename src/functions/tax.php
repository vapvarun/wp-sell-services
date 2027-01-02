<?php
/**
 * Tax: the one reader of the tax settings and the one formula (Wbcom Tax Standard,
 * docs/standards/tax.md).
 *
 * Tax is a rule the plugin owns. The plugin works out net, tax and gross once, in
 * integers, and every gateway charges the gross number it is handed. Nothing else
 * reads the `wpss_tax` or `wbcom_tax_rules` options: tests/test-tax-one-reader.php
 * refuses any other reader.
 *
 * Shapes and figures match Learnomy 2.4.3, BuddyNext 1.3.3 and ConnectPress 1.3.2,
 * which share the `wbcom_tax_rules` option on one site (tests/fixtures/wbcom-tax-rules.json).
 *
 * @package WPSellServices
 * @since   2.1.0
 */

defined( 'ABSPATH' ) || exit;

/** The site's tax rules, shared by every Wbcom plugin that takes money. */
const WPSS_SHARED_TAX_RULES_OPTION = 'wbcom_tax_rules';

/**
 * The shared tax rules in their schema, every key present and clean:
 * {version, enabled, inclusive, default_rate, default_label, rules:[{country,
 * state, label, components:[{name, rate, compound}]}]}. A 0% rule is kept: it
 * is a real answer (this place is not taxed).
 *
 * @since 2.1.0
 *
 * @param mixed $raw The option's value.
 * @return array{version:int, enabled:bool, inclusive:bool, default_rate:float, default_label:string, rules:array<int, array{country:string, state:string, label:string, components:array<int, array{name:string, rate:float, compound:bool}>}>}
 */
function wpss_shared_tax_rules_clean( $raw ): array {
	$raw   = is_array( $raw ) ? $raw : array();
	$rules = array();
	foreach ( (array) ( $raw['rules'] ?? array() ) as $rule ) {
		if ( ! is_array( $rule ) || '' === trim( (string) ( $rule['country'] ?? '' ) ) ) {
			continue;
		}
		$components = array();
		foreach ( (array) ( $rule['components'] ?? array() ) as $component ) {
			if ( is_array( $component ) && is_numeric( $component['rate'] ?? null ) ) {
				$components[] = array(
					'name'     => trim( (string) ( $component['name'] ?? '' ) ),
					'rate'     => max( 0.0, min( 100.0, (float) $component['rate'] ) ),
					'compound' => ! empty( $component['compound'] ),
				);
			}
		}
		$rules[] = array(
			'country'    => strtoupper( trim( (string) $rule['country'] ) ),
			'state'      => strtoupper( trim( (string) ( $rule['state'] ?? '' ) ) ),
			'label'      => trim( (string) ( $rule['label'] ?? '' ) ),
			'components' => $components,
		);
	}

	return array(
		'version'       => max( 1, (int) ( $raw['version'] ?? 1 ) ),
		'enabled'       => ! empty( $raw['enabled'] ),
		'inclusive'     => ! empty( $raw['inclusive'] ),
		'default_rate'  => max( 0.0, min( 100.0, (float) ( $raw['default_rate'] ?? 0 ) ) ),
		'default_label' => trim( (string) ( $raw['default_label'] ?? '' ) ),
		'rules'         => $rules,
	);
}

/**
 * WPSS's own `wpss_tax` option written as the shared schema: what the upgrade
 * seeds the shared option with, what the Tax settings save to it, and how the
 * reader reads WPSS's own rates when "own rates" is on.
 *
 * @since 2.1.0
 *
 * @param array<string, mixed> $tax The `wpss_tax` option.
 * @return array<string, mixed> wpss_shared_tax_rules_clean() shape.
 */
function wpss_tax_rules_from_option( array $tax ): array {
	return wpss_shared_tax_rules_clean(
		array(
			'version'       => 1,
			'enabled'       => ! empty( $tax['enable_tax'] ),
			'inclusive'     => ! empty( $tax['tax_included'] ),
			'default_rate'  => (float) ( $tax['tax_rate'] ?? 0 ),
			'default_label' => (string) ( $tax['tax_label'] ?? '' ),
			'rules'         => (array) ( $tax['rules'] ?? array() ),
		)
	);
}

/** The site's seller details, shared by every Wbcom plugin that takes money. */
const WPSS_SHARED_BUSINESS_OPTION = 'wbcom_business_details';

/**
 * The seller's details in the shared schema (Wbcom Tax Standard section 12),
 * every key present and clean. The site is the seller of record, so these
 * print on every invoice, and the country decides the EU reverse charge.
 *
 * @since 2.1.0
 *
 * @param array<string, mixed> $raw Stored or posted details.
 * @return array{version:int, name:string, address:string, country:string, tax_number:string, email:string, phone:string, logo_id:int}
 */
function wpss_business_details_clean( array $raw ): array {
	$country = strtoupper( trim( (string) ( $raw['country'] ?? '' ) ) );

	return array(
		'version'    => max( 1, (int) ( $raw['version'] ?? 1 ) ),
		'name'       => sanitize_text_field( (string) ( $raw['name'] ?? '' ) ),
		'address'    => sanitize_textarea_field( (string) ( $raw['address'] ?? '' ) ),
		'country'    => isset( wpss_get_countries()[ $country ] ) ? $country : '',
		'tax_number' => sanitize_text_field( (string) ( $raw['tax_number'] ?? '' ) ),
		'email'      => sanitize_email( (string) ( $raw['email'] ?? '' ) ),
		'phone'      => sanitize_text_field( (string) ( $raw['phone'] ?? '' ) ),
		'logo_id'    => absint( $raw['logo_id'] ?? 0 ),
	);
}

/**
 * The seller's details: the one reader of `wbcom_business_details`.
 *
 * @since 2.1.0
 *
 * @return array{version:int, name:string, address:string, country:string, tax_number:string, email:string, phone:string, logo_id:int}
 */
function wpss_business_details(): array {
	$details = get_option( WPSS_SHARED_BUSINESS_OPTION, array() );

	return wpss_business_details_clean( is_array( $details ) ? $details : array() );
}

/**
 * The country the seller is in: the business details, else WooCommerce's store
 * country, else ''. No seller country means no EU reverse charge.
 *
 * @since 2.1.0
 */
function wpss_seller_country(): string {
	$country = wpss_business_details()['country'];
	if ( '' === $country ) {
		// WooCommerce stores "US:CA" for a store with a state.
		$country = strtoupper( (string) strtok( (string) get_option( 'woocommerce_default_country', '' ), ':' ) );
	}

	return 2 === strlen( $country ) ? $country : '';
}

/**
 * The other Wbcom plugins active on this site that read the same shared tax
 * rules and seller details, by name, for the "Shared with" note.
 *
 * @since 2.1.0
 *
 * @return string[]
 */
function wpss_tax_shared_with_plugins(): array {
	$names = array();
	foreach ( array(
		'LEARNOMY_VERSION'  => 'Learnomy',
		'BUDDYNEXT_VERSION' => 'BuddyNext',
		'WPCP_VERSION'      => 'ConnectPress',
	) as $constant => $name ) {
		if ( defined( $constant ) ) {
			$names[] = $name;
		}
	}

	return $names;
}

/**
 * Whether WPSS charges its own tax rates instead of the site's shared ones.
 *
 * True until the 2.1.0 upgrade has compared the two (it writes `own_rates`
 * either way), so new code on an old site never starts reading another
 * plugin's rates; true whenever the shared option does not exist; and true
 * when the owner turned "Use different rates for services" on.
 *
 * @since 2.1.0
 */
function wpss_tax_own_rates(): bool {
	$tax = get_option( 'wpss_tax', array() );
	$tax = is_array( $tax ) ? $tax : array();

	return ! array_key_exists( 'own_rates', $tax ) || ! empty( $tax['own_rates'] ) || ! is_array( get_option( WPSS_SHARED_TAX_RULES_OPTION, null ) );
}

/**
 * The tax settings: the single reader of the tax options.
 *
 * Every surface (checkout, the charge, the order record, emails, REST, the
 * store rails) reads tax through here or through wpss_tax_quote(), so a filter
 * on the rate or a change to the label reaches all of them at once.
 *
 * @since 2.1.0
 *
 * @return array{enabled:bool, rate:float, label:string, inclusive:bool, tips:bool, prefix:string, rules:array<int, array{country:string, state:string, label:string, rate:float, components:array<int, array{name:string, rate:float, compound:bool}>}>}
 */
function wpss_tax_settings(): array {
	$tax   = get_option( 'wpss_tax', array() );
	$tax   = is_array( $tax ) ? $tax : array();
	$rules = wpss_tax_own_rates()
		? wpss_tax_rules_from_option( $tax )
		: wpss_shared_tax_rules_clean( get_option( WPSS_SHARED_TAX_RULES_OPTION, array() ) );
	$label = '' !== $rules['default_label'] ? $rules['default_label'] : __( 'Tax', 'wp-sell-services' );

	return array(
		'enabled'   => $rules['enabled'],
		'rate'      => $rules['default_rate'],
		'label'     => $label,
		'inclusive' => $rules['inclusive'],
		// Whether tips carry tax is WPSS's own choice, whichever rates apply.
		'tips'      => ! empty( $tax['tax_tips'] ),
		'prefix'    => isset( $tax['invoice_prefix'] ) ? (string) $tax['invoice_prefix'] : 'INV-',
		'rules'     => array_map(
			static function ( array $rule ): array {
				// A rule with no taxes listed is one tax at 0%, named by the rule.
				$rule['components'] = $rule['components'] ? $rule['components'] : array(
					array(
						'name'     => $rule['label'],
						'rate'     => 0.0,
						'compound' => false,
					),
				);
				$rule['rate']       = wpss_tax_components_rate( $rule['components'] );

				return $rule;
			},
			$rules['rules']
		),
	);
}

/**
 * A list of taxes as the engine reads it: name, rate in [0, 100] and the
 * compound flag; rows with no rate dropped.
 *
 * @since 2.1.0
 *
 * @param array<int, mixed> $components Raw rows.
 * @return array<int, array{name:string, rate:float, compound:bool}>
 */
function wpss_tax_components_clean( array $components ): array {
	$clean = array();
	foreach ( $components as $component ) {
		if ( ! is_array( $component ) || ! is_numeric( $component['rate'] ?? null ) ) {
			continue;
		}
		$rate = max( 0.0, min( 100.0, (float) $component['rate'] ) );
		if ( $rate <= 0 ) {
			continue;
		}
		$clean[] = array(
			'name'     => trim( (string) ( $component['name'] ?? '' ) ),
			'rate'     => $rate,
			'compound' => ! empty( $component['compound'] ),
		);
	}

	return $clean;
}

/**
 * The one rate several taxes add up to, as a percentage: each tax on the price,
 * a compound one on the price plus the taxes before it. GST 5 + PST 7 is 12;
 * GST 5 then a compound 9.975 is 15.4738. Kept to a ten-thousandth of a percent,
 * the precision wpss_tax_split_minor() charges at.
 *
 * @since 2.1.0
 *
 * @param array<int, array<string, mixed>> $components Taxes, in order.
 */
function wpss_tax_components_rate( array $components ): float {
	$total = 0.0;
	foreach ( $components as $component ) {
		$rate   = (float) ( $component['rate'] ?? 0 ) / 100;
		$total += ! empty( $component['compound'] ) ? $rate * ( 1 + $total ) : $rate;
	}

	return max( 0.0, min( 100.0, round( $total * 100, 4 ) ) ); // not-money: a tax rate
}

/**
 * One tax total split into its lines (GST, PST), in minor units.
 *
 * Every line but the last is its own rate of its base, rounded once, half up;
 * the last is what is left of the total, so the lines always add up to the tax
 * charged. A compound line's base is the net price plus the lines before it.
 *
 * @since 2.1.0
 *
 * @param int                              $net        Net price in minor units, >= 0.
 * @param int                              $tax        The tax total in minor units, >= 0.
 * @param array<int, array<string, mixed>> $components Taxes, in order.
 * @param int                              $step       The chargeable step (wpss_money_step_minor()).
 * @return int[] One amount per component, same order, summing to $tax.
 */
function wpss_tax_component_split( int $net, int $tax, array $components, int $step = 1 ): array {
	$components = array_values( $components );
	$count      = count( $components );
	$lines      = array();
	$sum        = 0;
	foreach ( $components as $i => $component ) {
		if ( $i === $count - 1 ) {
			$lines[] = $tax - $sum;
			break;
		}
		$base    = $net + ( ! empty( $component['compound'] ) ? $sum : 0 );
		$line    = min( max( 0, $tax - $sum ), wpss_percent_of_minor( max( 0, $base ), (float) $component['rate'], $step ) );
		$lines[] = $line;
		$sum    += $line;
	}

	return $lines;
}

/**
 * What a rule's tax line is called: one tax, its name; several, the rule's own name (HST), else every
 * tax's name ("GST + PST"). A several-tax rule saved before 2.1.0 was named after its first tax alone,
 * which read as if it charged only that tax; that name is read as no name.
 *
 * @since 2.1.0
 *
 * @param string                           $label      The rule's saved name.
 * @param array<int, array<string, mixed>> $components Its taxes.
 * @return string '' when nothing names it.
 */
function wpss_tax_rule_label( string $label, array $components ): string {
	$names = array_values( array_filter( array_map( static fn( $c ): string => trim( (string) ( $c['name'] ?? '' ) ), $components ) ) );
	$label = trim( $label );
	if ( count( $components ) < 2 ) {
		return $names[0] ?? $label;
	}

	return '' !== $label && $label !== ( $names[0] ?? '' ) ? $label : implode( ' + ', $names );
}

/**
 * The owner's tax rule for a billing address, or null when none applies: a
 * rule for the country and state wins, then one for the whole country.
 *
 * @since 2.1.0
 *
 * @param string $country Two-letter billing country.
 * @param string $state   Billing state code, '' for none.
 * @return array<string, mixed>|null
 */
function wpss_tax_rule_for( string $country, string $state = '' ): ?array {
	$country = strtoupper( trim( $country ) );
	$state   = strtoupper( trim( $state ) );
	if ( '' === $country ) {
		return null;
	}
	$country_rule = null;
	foreach ( wpss_tax_settings()['rules'] as $rule ) {
		if ( $rule['country'] !== $country ) {
			continue;
		}
		if ( '' !== $state && $rule['state'] === $state ) {
			return $rule;
		}
		if ( '' === $rule['state'] ) {
			$country_rule = $rule;
		}
	}

	return $country_rule;
}

/**
 * The EU member states, by ISO code (Greece is GR here, EL in VAT numbers).
 *
 * @since 2.1.0
 *
 * @return string[]
 */
function wpss_eu_countries(): array {
	return array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE' );
}

/**
 * The EU VAT number patterns by VAT prefix (Greece is EL), as regular expression bodies for the number
 * after its prefix, normalised by wpss_vat_number_normalise(). The same table as Learnomy and BuddyNext.
 *
 * @since 2.1.0
 *
 * @return array<string, string> Prefix => pattern.
 */
function wpss_vat_number_patterns(): array {
	return array(
		'AT' => 'U\d{8}',
		'BE' => '[01]\d{9}',
		'BG' => '\d{9,10}',
		'HR' => '\d{11}',
		'CY' => '\d{8}[A-Z]',
		'CZ' => '\d{8,10}',
		'DK' => '\d{8}',
		'EE' => '\d{9}',
		'FI' => '\d{8}',
		'FR' => '[A-Z0-9]{2}\d{9}',
		'DE' => '\d{9}',
		'EL' => '\d{9}',
		'HU' => '\d{8}',
		'IE' => '(\d{7}[A-Z]{1,2}|\d[A-Z+*]\d{5}[A-Z])',
		'IT' => '\d{11}',
		'LV' => '\d{11}',
		'LT' => '(\d{9}|\d{12})',
		'LU' => '\d{8}',
		'MT' => '\d{8}',
		'NL' => '\d{9}B\d{2}',
		'PL' => '\d{10}',
		'PT' => '\d{9}',
		'RO' => '\d{2,10}',
		'SK' => '\d{10}',
		'SI' => '\d{8}',
		'ES' => '[A-Z0-9]\d{7}[A-Z0-9]',
		'SE' => '\d{12}',
	);
}

/**
 * A VAT number as compared and sent to VIES: spaces, dots and dashes removed, upper case.
 *
 * @since 2.1.0
 *
 * @param string $number The number as typed.
 * @return string
 */
function wpss_vat_number_normalise( string $number ): string {
	return strtoupper( (string) preg_replace( '/[\s.\-]+/', '', $number ) );
}

/**
 * The prefix a country's VAT numbers start with: its ISO code, except Greece (EL).
 *
 * @since 2.1.0
 *
 * @param string $country ISO 3166-1 alpha-2 code.
 * @return string
 */
function wpss_vat_prefix( string $country ): string {
	$country = strtoupper( trim( $country ) );
	return 'GR' === $country ? 'EL' : $country;
}

/**
 * Does the number look like a VAT number of the buyer's country (prefix, then pattern)? Offline only.
 *
 * @since 2.1.0
 *
 * @param string $number  The number as typed.
 * @param string $country The buyer's billing country.
 * @return bool
 */
function wpss_vat_number_format_ok( string $number, string $country ): bool {
	$prefix   = wpss_vat_prefix( $country );
	$patterns = wpss_vat_number_patterns();
	$number   = wpss_vat_number_normalise( $number );
	if ( ! isset( $patterns[ $prefix ] ) || 0 !== strpos( $number, $prefix ) ) {
		return false;
	}
	return 1 === preg_match( '/^' . $patterns[ $prefix ] . '$/', substr( $number, strlen( $prefix ) ) );
}

/**
 * Is this EU VAT number valid: the offline format, then VIES, the EU's register (Wbcom Tax Standard 11.6).
 *
 * `not_verified` means VIES did not answer (down, timed out, a member state busy): the sale goes through
 * as a reverse charge, recorded as not verified, never blocked. Deny by default: any other "not valid"
 * answer is invalid. Answers are cached a day per number, a failed call a minute.
 *
 * @since 2.1.0
 *
 * @param string $number  The number as typed.
 * @param string $country The buyer's billing country (an EU country).
 * @return array{status:string, checked_at:string} valid, invalid or not_verified; checked_at UTC 'Y-m-d H:i:s'.
 */
function wpss_vat_number_check( string $number, string $country ): array {
	static $seen = array();

	$now = gmdate( 'Y-m-d H:i:s' );
	if ( ! wpss_vat_number_format_ok( $number, $country ) ) {
		return array(
			'status'     => 'invalid',
			'checked_at' => $now,
		);
	}
	$prefix = wpss_vat_prefix( $country );
	$digits = substr( wpss_vat_number_normalise( $number ), strlen( $prefix ) );
	$key    = 'wpss_vies_' . md5( $prefix . $digits );
	if ( isset( $seen[ $key ] ) ) {
		return $seen[ $key ];
	}
	$cached = get_transient( $key );
	if ( is_array( $cached ) && isset( $cached['status'], $cached['checked_at'] ) ) {
		$seen[ $key ] = $cached;
		return $cached;
	}

	$status   = 'not_verified';
	$response = wp_remote_post(
		'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number',
		array(
			// VIES often takes 3-8 seconds.
			'timeout' => 10,
			'headers' => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => (string) wp_json_encode(
				array(
					'countryCode' => $prefix,
					'vatNumber'   => $digits,
				)
			),
		)
	);
	if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( is_array( $body ) && true === ( $body['valid'] ?? null ) ) {
			$status = 'valid';
		} elseif ( is_array( $body ) && false === ( $body['valid'] ?? null ) ) {
			$outage = array( 'MS_UNAVAILABLE', 'MS_MAX_CONCURRENT_REQ', 'GLOBAL_MAX_CONCURRENT_REQ', 'SERVICE_UNAVAILABLE', 'TIMEOUT' );
			$status = in_array( strtoupper( (string) ( $body['userError'] ?? '' ) ), $outage, true ) ? 'not_verified' : 'invalid';
		}
	}

	/**
	 * Filter the VIES answer for a number: valid, invalid or not_verified. Any other value is invalid.
	 *
	 * @since 2.1.0
	 *
	 * @param string $status The answer.
	 * @param string $prefix VAT prefix (EL for Greece).
	 * @param string $digits The number without its prefix.
	 */
	$status = (string) apply_filters( 'wpss_vat_check_status', $status, $prefix, $digits );
	$status = in_array( $status, array( 'valid', 'invalid', 'not_verified' ), true ) ? $status : 'invalid';

	$result = array(
		'status'     => $status,
		'checked_at' => $now,
	);
	set_transient( $key, $result, 'not_verified' === $status ? MINUTE_IN_SECONDS : DAY_IN_SECONDS );
	$seen[ $key ] = $result;

	return $result;
}

/**
 * Would checking this number call VIES: a cross-border EU sale, a number that passes the format, no answer cached yet?
 *
 * @since 2.1.0
 *
 * @param string $number  The number as typed.
 * @param string $country The buyer's billing country.
 * @return bool
 */
function wpss_vat_number_needs_lookup( string $number, string $country ): bool {
	$eu     = wpss_eu_countries();
	$seller = strtoupper( wpss_seller_country() );
	// Only a cross-border EU sale asks VIES (wpss_tax_decision()): an EU seller, a buyer in another EU country.
	if ( ! in_array( $seller, $eu, true ) || ! in_array( strtoupper( $country ), $eu, true ) || strtoupper( $country ) === $seller || ! wpss_vat_number_format_ok( $number, $country ) ) {
		return false;
	}
	$prefix = wpss_vat_prefix( $country );
	return false === get_transient( 'wpss_vies_' . md5( $prefix . substr( wpss_vat_number_normalise( $number ), strlen( $prefix ) ) ) );
}

/**
 * What a sale says about the buyer's EU VAT number: why tax is charged, or that it could not be checked.
 *
 * @since 2.1.0
 *
 * @param string $status valid, invalid or not_verified, as recorded.
 * @return string
 */
function wpss_vat_status_note( string $status ): string {
	return match ( $status ) {
		'invalid'      => __( 'The VAT number is not valid, so tax is charged.', 'wp-sell-services' ),
		'not_verified' => __( 'The VAT number could not be verified (the EU VAT service did not answer).', 'wp-sell-services' ),
		default        => '',
	};
}

/**
 * Why a sale is charged no tax, and what was checked to decide it.
 *
 * `exempt`: the owner marked the buyer tax-exempt (Users > Edit user). `reverse_charge`: an EU business
 * sale across a border - the seller (wpss_seller_country()) and the buyer are in different EU countries and
 * the buyer's VAT number is valid for theirs (wpss_vat_number_check()); a VIES outage still reverse-charges,
 * recorded "not verified". A number that is not valid is taxed. A non-EU number is printed, never checked.
 *
 * @since 2.1.0
 *
 * @param array<string, mixed> $context The tax context (wpss_tax_context()).
 * @return array{why:string, tax_number:string, vat_status:string, vat_checked_at:string}
 */
function wpss_tax_decision( array $context ): array {
	$context = wpss_tax_context( $context );
	$why     = '';
	$vat     = array(
		'status'     => '',
		'checked_at' => '',
	);
	if ( $context['tax_exempt'] ) {
		$why = 'exempt';
	} elseif ( '' !== $context['billing_gst'] ) {
		$seller = wpss_seller_country();
		$buyer  = $context['billing_country'];
		if ( '' !== $seller && '' !== $buyer && $seller !== $buyer && in_array( $seller, wpss_eu_countries(), true ) && in_array( $buyer, wpss_eu_countries(), true ) ) {
			$vat = wpss_vat_number_check( $context['billing_gst'], $buyer );
			$why = 'invalid' === $vat['status'] ? '' : 'reverse_charge';
		}
	}

	/**
	 * Filter why a sale is charged no tax. Runs while tax is on.
	 *
	 * For a buyer the owner cannot mark one by one (every member of a group, a school's accounts), return
	 * 'exempt'. Anything other than 'exempt' or 'reverse_charge' means taxed.
	 *
	 * @since 2.1.0
	 *
	 * @param string $why     '', 'exempt' or 'reverse_charge'.
	 * @param array  $context The tax context (wpss_tax_context()).
	 */
	$why = (string) apply_filters( 'wpss_tax_exemption', $why, $context );
	$why = in_array( $why, array( 'exempt', 'reverse_charge' ), true ) ? $why : '';

	return array(
		'why'            => $why,
		'tax_number'     => $context['billing_gst'],
		'vat_status'     => $vat['status'],
		'vat_checked_at' => $vat['checked_at'],
	);
}

/**
 * What a checkout, order or receipt says about a sale charged no tax ("Reverse charge: ..." or "Tax
 * exempt.", with the buyer's tax number), or about an EU number that was not valid. '' otherwise.
 *
 * @since 2.1.0
 *
 * @param string $why        'exempt', 'reverse_charge' or '' as recorded.
 * @param string $number     The buyer's tax number recorded with it.
 * @param string $vat_status valid, invalid or not_verified as recorded.
 * @return string
 */
function wpss_tax_exemption_note( string $why, string $number = '', string $vat_status = '' ): string {
	if ( 'reverse_charge' === $why ) {
		$note = __( 'Reverse charge: the customer accounts for the VAT.', 'wp-sell-services' );
	} elseif ( 'exempt' === $why ) {
		$note = __( 'Tax exempt.', 'wp-sell-services' );
	} else {
		return wpss_vat_status_note( 'invalid' === $vat_status ? 'invalid' : '' );
	}
	$number = trim( $number );
	/* translators: 1: "Reverse charge: ..." or "Tax exempt.", 2: the customer's tax number */
	$note = '' !== $number ? sprintf( __( '%1$s Customer tax number: %2$s', 'wp-sell-services' ), $note, $number ) : $note;

	return 'reverse_charge' === $why && 'not_verified' === $vat_status ? $note . ' ' . wpss_vat_status_note( 'not_verified' ) : $note;
}

/**
 * The countries a tax rule names a state for, so checkout asks for (and requires) the state there.
 *
 * @since 2.1.0
 *
 * @return string[] Upper-case ISO codes; empty while tax is off.
 */
function wpss_tax_state_rule_countries(): array {
	$tax = wpss_tax_settings();
	if ( empty( $tax['enabled'] ) || empty( $tax['rules'] ) ) {
		return array();
	}
	$countries = array();
	foreach ( (array) $tax['rules'] as $rule ) {
		if ( '' !== (string) ( $rule['state'] ?? '' ) ) {
			$countries[] = strtoupper( (string) $rule['country'] );
		}
	}
	return array_values( array_unique( $countries ) );
}

/**
 * The address a checkout quote is priced for while the buyer is still typing it (POST /payment/quote).
 *
 * Set for one quote and cleared after it; while set, the current user's tax is worked out for it instead
 * of the saved billing details, so the page shows the tax for the address in the form without saving it.
 * Every rail saves the posted address before it prices the charge, so the charge is the same figure.
 *
 * @since 2.1.0
 *
 * @param array<string, string>|false|null $address The address to price for, false to clear, null to read.
 * @return array<string, string>|null The address being priced for, or null when none.
 */
function wpss_tax_quote_address( $address = null ): ?array {
	static $current = null;
	if ( false === $address ) {
		$current = null;
	} elseif ( is_array( $address ) ) {
		$current = $address;
	}
	return $current;
}

/**
 * The context a tax rate is resolved for, every key present, so a rule plugged
 * into `wpss_tax_rate` always receives the same shape whichever surface asked.
 * Billing fields not given are read from the buyer's saved billing details.
 *
 * @since 2.1.0
 *
 * @param array<string, mixed> $context Partial context.
 * @return array{user_id:int, vendor_id:int, item_type:string, item_id:int, amount:float, currency:string, billing_country:string, billing_state:string, billing_postcode:string, billing_company:string, billing_gst:string, tax_exempt:bool, mode:string}
 */
function wpss_tax_context( array $context = array() ): array {
	$user_id = (int) ( $context['user_id'] ?? 0 );
	$quoting = wpss_tax_quote_address();
	$billing = array();
	foreach ( array( 'billing_country', 'billing_state', 'billing_postcode', 'billing_company', 'billing_gst' ) as $key ) {
		if ( isset( $context[ $key ] ) ) {
			$billing[ $key ] = (string) $context[ $key ];
		} elseif ( null !== $quoting && $user_id === get_current_user_id() ) {
			$billing[ $key ] = (string) ( $quoting[ $key ] ?? '' );
		} else {
			$billing[ $key ] = $user_id > 0 ? (string) get_user_meta( $user_id, $key, true ) : '';
		}
	}

	return array(
		'user_id'          => $user_id,
		'vendor_id'        => (int) ( $context['vendor_id'] ?? 0 ),
		'item_type'        => sanitize_key( (string) ( $context['item_type'] ?? '' ) ),
		'item_id'          => (int) ( $context['item_id'] ?? 0 ),
		'amount'           => (float) ( $context['amount'] ?? 0 ),
		'currency'         => strtoupper( (string) ( $context['currency'] ?? '' ) ),
		'billing_country'  => strtoupper( trim( $billing['billing_country'] ) ),
		'billing_state'    => strtoupper( trim( $billing['billing_state'] ) ),
		'billing_postcode' => trim( $billing['billing_postcode'] ),
		'billing_company'  => trim( $billing['billing_company'] ),
		'billing_gst'      => trim( $billing['billing_gst'] ),
		// Set by the owner on Users > Edit user, never by the buyer, so only the saved flag counts.
		'tax_exempt'       => isset( $context['tax_exempt'] ) ? (bool) $context['tax_exempt'] : ( $user_id > 0 && (bool) get_user_meta( $user_id, 'billing_tax_exempt', true ) ),
		'mode'             => 'one_time',
	);
}

/**
 * The taxes a sale is charged and the one rate they add up to, resolved once
 * per order (once per cart), never per line or list row.
 *
 * The owner's state rule, then country rule, then the site rate give the list;
 * `wpss_tax_components` may replace it and `wpss_tax_rate` has the last word on
 * the total. Nothing runs while tax is off, the filters included.
 *
 * @since 2.1.0
 *
 * @param array<string, mixed> $context Who buys what (wpss_tax_context()).
 * @return array{rate:float, label:string, components:array<int, array{name:string, rate:float, compound:bool}>}
 */
function wpss_tax_resolve( array $context = array() ): array {
	$settings = wpss_tax_settings();
	$none     = array(
		'rate'           => 0.0,
		'label'          => $settings['label'],
		'components'     => array(),
		'exemption'      => '',
		'tax_number'     => '',
		'vat_status'     => '',
		'vat_checked_at' => '',
	);
	if ( ! $settings['enabled'] ) {
		return $none;
	}
	$context = wpss_tax_context( $context );
	// A tax-exempt buyer or an EU reverse charge: no tax, and the sale records why.
	$decision = wpss_tax_decision( $context );
	$checked  = array(
		'exemption'      => $decision['why'],
		'tax_number'     => '' !== $decision['why'] ? $decision['tax_number'] : '',
		'vat_status'     => $decision['vat_status'],
		'vat_checked_at' => $decision['vat_checked_at'],
	);
	if ( '' !== $decision['why'] ) {
		return $checked + $none;
	}
	$rule       = wpss_tax_rule_for( $context['billing_country'], $context['billing_state'] );
	$label      = $rule ? wpss_tax_rule_label( (string) $rule['label'], $rule['components'] ) : '';
	$label      = '' !== $label ? $label : $settings['label'];
	$components = $rule ? $rule['components'] : array(
		array(
			'name'     => $settings['label'],
			'rate'     => $settings['rate'],
			'compound' => false,
		),
	);

	/**
	 * Filter the taxes one sale is charged: name + rate pairs, each on the price,
	 * or with `compound` on the price plus the taxes before it. Runs only while
	 * tax is on, before wpss_tax_rate. Return an empty list to charge no tax.
	 *
	 * @since 2.1.0
	 *
	 * @param array $components Each { name: string, rate: float, compound: bool }.
	 * @param array $context    Same shape as for wpss_tax_rate.
	 */
	$components = wpss_tax_components_clean( (array) apply_filters( 'wpss_tax_components', $components, $context ) );
	foreach ( $components as $i => $component ) {
		$components[ $i ]['name'] = '' !== $component['name'] ? $component['name'] : $label;
	}
	$rate = wpss_tax_components_rate( $components );

	$filtered = $rate;
	if ( has_filter( 'wpss_checkout_tax_rate' ) ) {
		$filtered = (float) apply_filters_deprecated( 'wpss_checkout_tax_rate', array( $filtered, $context['vendor_id'], 'service' === $context['item_type'] ? $context['item_id'] : 0 ), '2.1.0', 'wpss_tax_rate' );
	}

	/**
	 * Filter the tax rate for one sale. Runs last and only while tax is on, for
	 * rules the settings cannot express: a tax-exempt buyer, a rate per service
	 * or vendor, a postcode rate, an outside tax service. A changed rate is
	 * charged as one tax.
	 *
	 * @since 2.1.0
	 *
	 * @param float $rate    Percentage, e.g. 8.875.
	 * @param array $context {
	 *     @type int    $user_id          Buyer, 0 for a guest.
	 *     @type int    $vendor_id        Vendor of what is bought.
	 *     @type string $item_type        service, milestone, extension, tip, offer or request.
	 *     @type int    $item_id          Service id (0 for a custom request).
	 *     @type float  $amount           The price the rate applies to, major units.
	 *     @type string $currency         ISO code.
	 *     @type string $billing_country  Two-letter code, '' when not given.
	 *     @type string $billing_state    '' when not given.
	 *     @type string $billing_postcode '' when not given.
	 *     @type string $billing_company  '' when not given.
	 *     @type string $billing_gst      The buyer's tax number, '' when not given.
	 *     @type string $mode             one_time.
	 * }
	 */
	$filtered = max( 0.0, min( 100.0, (float) apply_filters( 'wpss_tax_rate', $filtered, $context ) ) );
	if ( abs( $filtered - $rate ) >= 0.00005 ) {
		$components = $filtered > 0 ? array(
			array(
				'name'     => $label,
				'rate'     => $filtered,
				'compound' => false,
			),
		) : array();
		$rate       = $filtered;
	}

	return array(
		'rate'       => $rate,
		'label'      => $label,
		'components' => $components,
	) + $checked;
}

/**
 * The tax rate for a sale, as a percentage in [0, 100]. Zero when tax is off.
 *
 * @since 2.1.0
 *
 * @param array<string, mixed> $context Who buys what (wpss_tax_context()).
 */
function wpss_tax_rate( array $context = array() ): float {
	return wpss_tax_resolve( $context )['rate'];
}

/**
 * The smallest amount a currency is charged in, in minor units: 1, or 10 for the
 * three-decimal currencies (KWD, BHD...), which PayPal requires. Tax is charged
 * on this step, as in the other Wbcom plugins: 5% of KWD 12.340 is 0.620.
 *
 * @since 2.1.0
 *
 * @param string $currency ISO code; '' for the store currency.
 */
function wpss_money_step_minor( string $currency = '' ): int {
	$step = 3 === wpss_get_currency_decimals( $currency ) ? 10 : 1;

	/**
	 * Filter the chargeable step of a currency, in minor units.
	 *
	 * @since 2.1.0
	 *
	 * @param int    $step     1, or 10 for a three-decimal currency.
	 * @param string $currency ISO code as given.
	 */
	return max( 1, (int) apply_filters( 'wpss_money_step_minor', $step, strtoupper( $currency ) ) );
}

/**
 * A percentage of an amount in minor units, half up, in integers: the one
 * percentage formula. The rate is carried to a ten-thousandth of a percent.
 *
 * @since 2.1.0
 *
 * @param int   $minor   Amount in minor units, >= 0.
 * @param float $percent Percentage, >= 0.
 * @param int   $step    The chargeable step in minor units.
 */
function wpss_percent_of_minor( int $minor, float $percent, int $step = 1 ): int {
	$micro = (int) round( $percent * 10000 );
	$step  = max( 1, $step );

	return $minor > 0 && $micro > 0 ? intdiv( $minor * $micro + $step * 500000, $step * 1000000 ) * $step : 0;
}

/**
 * Split an amount in minor units into net, tax and gross at a rate.
 *
 * Integer arithmetic, half up, so the answer is the same on every PHP version:
 * PHP 8.4 changed float round(), and a float formula disagreed with the page by
 * a cent at hundreds of prices.
 *
 * @since 2.1.0
 *
 * @param int   $minor     Amount in minor units, >= 0.
 * @param float $rate      Percentage.
 * @param bool  $inclusive True when $minor already includes the tax.
 * @param int   $step      The chargeable step in minor units.
 * @return array{0:int, 1:int, 2:int} Net, tax, gross in minor units.
 */
function wpss_tax_split_minor( int $minor, float $rate, bool $inclusive, int $step = 1 ): array {
	$micro = (int) round( $rate * 10000 );
	if ( $minor <= 0 || $micro <= 0 ) {
		$minor = max( 0, $minor );
		return array( $minor, 0, $minor );
	}
	if ( $inclusive ) {
		$step  = max( 1, $step );
		$scale = 1000000 + $micro;
		$net   = intdiv( 2 * $minor * 1000000 + $step * $scale, 2 * $step * $scale ) * $step;
		return array( $net, $minor - $net, $minor );
	}
	$tax = wpss_percent_of_minor( $minor, $rate, $step );

	return array( $minor, $tax, $minor + $tax );
}

/**
 * The note beside a package's price when tax comes on top of it: "Plus tax, calculated at checkout."
 *
 * @since 2.1.1
 *
 * @param int $service_id Service.
 * @return string '' while tax is off or in the price, or when the store (WooCommerce) taxes the sale itself.
 */
function wpss_price_tax_note( int $service_id ): string {
	$settings = wpss_tax_settings();
	$on_top   = $settings['enabled'] && ! $settings['inclusive'] && ( $settings['rate'] > 0 || $settings['rules'] ) && wpss_uses_standalone_payments();

	/**
	 * Filter the tax note beside a package's price. Display only: it changes no amount.
	 *
	 * @since 2.1.1
	 *
	 * @param string $note       The note, '' for none.
	 * @param int    $service_id Service.
	 */
	return (string) apply_filters( 'wpss_price_tax_note', $on_top ? __( 'Plus tax, calculated at checkout.', 'wp-sell-services' ) : '', $service_id );
}

/**
 * What a buyer who owes no tax pays for a price that includes it: the price without the tax a private buyer
 * in the seller's own country pays (Wbcom Tax Standard section 15).
 *
 * Never the buyer's own rate, which is 0. With no seller country set it is the site rate. An item a filter
 * makes untaxed for everyone has no tax inside, so its price stays.
 *
 * @since 2.1.1
 *
 * @param int                  $minor    The price, in minor units.
 * @param string               $currency ISO code.
 * @param array<string, mixed> $context  Who buys what (wpss_tax_context()).
 * @return int Minor units.
 */
function wpss_price_without_tax_minor( int $minor, string $currency, array $context ): int {
	// Every buyer field is given, so the address being typed at checkout cannot fill one in.
	$private = array(
		'user_id'          => 0,
		'billing_country'  => wpss_seller_country(),
		'billing_state'    => '',
		'billing_postcode' => '',
		'billing_company'  => '',
		'billing_gst'      => '',
		'tax_exempt'       => false,
	);

	return wpss_tax_split_minor( $minor, wpss_tax_rate( $private + $context ), true, wpss_money_step_minor( $currency ) )[0];
}

/**
 * The tax on a price and what the buyer pays: the one quote every surface shows
 * and every gateway charges.
 *
 * Exclusive: `$amount` is the net price and tax is added on top. Inclusive: it
 * is what the buyer pays and the tax is the part inside it, which a buyer who owes
 * no tax does not pay (`not_charged`).
 *
 * @since 2.1.0
 *
 * @param float                                 $amount     The price as set (package plus add-ons), major units.
 * @param string                                $currency   ISO code; '' for the store currency.
 * @param array<string, mixed>                  $context    Who buys what (wpss_tax_context()).
 * @param float|null                            $rate       A rate already resolved for this order (a sub-order keeps its parent's), or null to resolve.
 * @param bool|null                             $inclusive  Whether $amount includes tax, or null for the setting.
 * @param array<int, array<string, mixed>>|null $components The taxes $rate adds up to, or null for one tax at $rate.
 * @return array{country:string, state:string, net:float, tax:float, gross:float, rate:float, inclusive:bool, label:string, components:array<int, array{name:string, rate:float, compound:bool, tax:float}>, not_charged:float, exemption:string, tax_number:string, vat_status:string, vat_checked_at:string}
 */
function wpss_tax_quote( float $amount, string $currency = '', array $context = array(), ?float $rate = null, ?bool $inclusive = null, ?array $components = null ): array {
	$currency = '' !== $currency ? strtoupper( $currency ) : wpss_get_currency();
	$settings = wpss_tax_settings();
	$label    = $settings['label'];
	$checked  = array(
		'exemption'      => '',
		'tax_number'     => '',
		'vat_status'     => '',
		'vat_checked_at' => '',
	);
	// A rate already agreed, or an exact total an admin typed, is charged as given.
	$by_settings = null === $rate && null === $inclusive;
	if ( null === $rate ) {
		$resolved   = wpss_tax_resolve(
			array_merge(
				$context,
				array(
					'amount'   => $amount,
					'currency' => $currency,
				)
			)
		);
		$rate       = $resolved['rate'];
		$label      = $resolved['label'];
		$components = $resolved['components'];
		$checked    = array_intersect_key( $resolved, $checked );
	}
	$inclusive = $inclusive ?? ( $settings['enabled'] && $settings['inclusive'] );
	// A rate given without its taxes, or taxes that do not add up to it, are charged as one tax.
	if ( null === $components || ( $rate > 0 && abs( wpss_tax_components_rate( $components ) - $rate ) >= 0.00005 ) ) {
		$components = array(
			array(
				'name'     => $label,
				'rate'     => $rate,
				'compound' => false,
			),
		);
	}
	$components = $rate > 0 ? array_values( $components ) : array();

	// shortcut: the price itself is not moved onto the KWD 10-fils step (that would change today's charges); only tax is.
	$step                      = wpss_money_step_minor( $currency );
	$minor                     = wpss_amount_to_minor_units( max( 0.0, $amount ), $currency );
	list( $net, $tax, $gross ) = wpss_tax_split_minor( $minor, $rate, $inclusive, $step );
	$lines                     = wpss_tax_component_split( $net, $tax, $components, $step );
	$place                     = wpss_tax_context( $context );
	// Owes none: exempt, a reverse charge, a country at 0%, or a rate a filter took off. Not yet known: full price.
	if ( $by_settings && $inclusive && $rate <= 0 && ( '' !== $checked['exemption'] || '' !== $place['billing_country'] || $settings['rate'] > 0 ) ) {
		$net   = wpss_price_without_tax_minor(
			$minor,
			$currency,
			array(
				'amount'   => $amount,
				'currency' => $currency,
			) + $context
		);
		$gross = $net;
	}
	$taxes = array();
	foreach ( $components as $i => $component ) {
		$taxes[] = array(
			'name'     => (string) $component['name'],
			'rate'     => (float) $component['rate'],
			'compound' => ! empty( $component['compound'] ),
			'tax'      => wpss_amount_from_minor_units( (int) ( $lines[ $i ] ?? 0 ), $currency ),
		);
	}

	return array(
		// Where the buyer was taxed, frozen on the order with its taxes (wpss_order_tax_meta()).
		'country'     => $place['billing_country'],
		'state'       => $place['billing_state'],
		'net'         => wpss_amount_from_minor_units( $net, $currency ),
		'tax'         => wpss_amount_from_minor_units( $tax, $currency ),
		'gross'       => wpss_amount_from_minor_units( $gross, $currency ),
		'rate'        => $rate,
		'inclusive'   => $inclusive && $rate > 0,
		'label'       => $label,
		'components'  => $taxes,
		// The tax inside the price that this buyer does not owe and does not pay.
		'not_charged' => wpss_amount_from_minor_units( max( 0, $minor - $gross ) * ( $inclusive ? 1 : 0 ), $currency ),
	) + $checked;
}
