<?php
/**
 * Money: currency registry, formatting, minor units, refunds and the wallet/ledger helpers.
 *
 * Split out of src/functions.php, which had grown to 6,187 lines and 148
 * global functions in a single file. This is a positional move only - no
 * function was renamed, resignatured or changed, so every call site is
 * untouched. src/functions.php now just requires these files.
 *
 * @package WPSellServices
 * @since   1.5.1
 */

defined( 'ABSPATH' ) || exit;

/**
 * Format price with currency symbol.
 *
 * @param float  $price    The price to format.
 * @param string $currency Currency code.
 * @return string
 */
function wpss_format_price( float $price, string $currency = '' ): string {
	if ( empty( $currency ) ) {
		$currency = wpss_get_currency();
	}

	// Use the canonical symbol map (wpss_get_currency_symbol) so every
	// supported currency renders with its proper symbol out of the box - no
	// code snippet required. Falls back to the code plus a space for a
	// currency with no known symbol.
	$symbol   = wpss_get_currency_symbol( $currency );
	$decimals = wpss_get_decimal_places( $currency );

	/**
	 * Filter the formatted price.
	 *
	 * @param string $formatted Formatted price string.
	 * @param float  $price     Original price.
	 * @param string $currency  Currency code.
	 */
	// Negative amounts put the minus BEFORE the symbol ("-$90.00"), not after
	// it ("$-90.00"). Concatenating the symbol onto a pre-signed number gave
	// the latter, which reads as a typo — and negatives became reachable in the
	// UI once refunds started driving vendor balances below zero.
	$is_negative = $price < 0;
	$separators  = wpss_get_price_separators();
	$number      = number_format( abs( $price ), $decimals, $separators['decimal'], $separators['thousand'] );
	$formatted   = sprintf( wpss_currency_pattern( trim( $symbol ) ), $number );

	if ( $is_negative ) {
		$formatted = '-' . $formatted;
	}

	return apply_filters(
		'wpss_format_price',
		$formatted,
		$price,
		$currency
	);
}

/**
 * Where the currency symbol goes: before or after the amount, with or without a space.
 *
 * Set on Settings > General since 1.8.0 (it was on Advanced, away from the
 * currency it formats - Basecamp 10337154229). A site that has not saved
 * General since then still reads its Advanced value, so nothing moves.
 * A shop route (WooCommerce, EDD, FluentCart) supplies its own through the filter.
 *
 * @since 1.8.0
 * @since 2.0.0 Adds before_space and after_space, and the wpss_currency_position filter.
 *
 * @return string 'before', 'after', 'before_space' or 'after_space'.
 */
function wpss_get_currency_position(): string {
	$general  = get_option( 'wpss_general', array() );
	$position = is_array( $general ) && isset( $general['currency_position'] )
		? $general['currency_position']
		: wpss_get_option( 'advanced', 'currency_position' );

	/**
	 * Filter where the currency symbol goes.
	 *
	 * @since 2.0.0
	 *
	 * @param string $position 'before', 'after', 'before_space' or 'after_space'.
	 */
	$position = (string) apply_filters( 'wpss_currency_position', (string) $position );

	return in_array( $position, wpss_currency_positions(), true ) ? $position : 'before';
}

/**
 * The symbol positions an amount can take.
 *
 * @since 2.0.0
 *
 * @return string[]
 */
function wpss_currency_positions(): array {
	return array( 'before', 'after', 'before_space', 'after_space' );
}

/**
 * A sprintf pattern placing the symbol around the number (%s), for PHP and JS alike.
 *
 * A currency with no symbol of its own shows its code, always with a space (USD 5, not USD5).
 *
 * @since 2.0.0
 *
 * @param string $symbol Currency symbol, or the code.
 * @return string
 */
function wpss_currency_pattern( string $symbol ): string {
	$position = wpss_get_currency_position();
	$space    = str_ends_with( $position, '_space' ) || preg_match( '/^[A-Z]{3}$/', $symbol ) ? ' ' : '';
	$symbol   = str_replace( '%', '%%', $symbol );

	return str_starts_with( $position, 'after' ) ? '%s' . $space . $symbol : $symbol . $space . '%s';
}

/**
 * Thousand and decimal separators for displayed prices.
 *
 * Stored in wpss_general (thousand_separator, decimal_separator); defaults keep 1,234.56.
 * A shop route supplies its own through the filter.
 *
 * @since 2.0.0
 *
 * @return array{thousand: string, decimal: string}
 */
function wpss_get_price_separators(): array {
	$general = (array) get_option( 'wpss_general', array() );

	/**
	 * Filter the price separators.
	 *
	 * @since 2.0.0
	 *
	 * @param array{thousand: string, decimal: string} $separators Separators.
	 */
	$separators = (array) apply_filters(
		'wpss_price_separators',
		array(
			'thousand' => (string) ( $general['thousand_separator'] ?? ',' ),
			'decimal'  => (string) ( $general['decimal_separator'] ?? '.' ),
		)
	);

	return array(
		'thousand' => (string) ( $separators['thousand'] ?? ',' ),
		'decimal'  => '' !== (string) ( $separators['decimal'] ?? '' ) ? (string) $separators['decimal'] : '.',
	);
}

/**
 * Decimal places to DISPLAY a price with.
 *
 * The owner's "Price Decimal Places" setting applies to the store currency only; any other
 * currency (an order placed before a change, a Stripe refund in JPY) uses its own minor-unit
 * count, so a JPY order never shows .00 and a KWD one keeps its third digit. Display only:
 * minor-unit conversion for gateways keeps using wpss_get_currency_decimals().
 *
 * @since 1.7.1
 * @since 2.0.0 The saved setting applies to the store currency only; filter wpss_decimal_places.
 *
 * @param string $currency Currency code. Defaults to the store currency.
 * @return int
 */
function wpss_get_decimal_places( string $currency = '' ): int {
	$store    = wpss_get_currency();
	$currency = '' === $currency ? $store : strtoupper( $currency );
	$saved    = get_option( 'wpss_decimal_places', null );
	$own      = wpss_get_currency_decimals( $currency );
	// shortcut: the owner's places apply only to the store currency, and never add .00 to one without minor units.
	$places = null !== $saved && $currency === $store && $own > 0 ? (int) $saved : $own;

	/**
	 * Filter the decimal places a price is shown with.
	 *
	 * @since 2.0.0
	 *
	 * @param int    $places   Decimal places.
	 * @param string $currency Currency code.
	 */
	return max( 0, (int) apply_filters( 'wpss_decimal_places', $places, $currency ) );
}

/**
 * Class for a price input's symbol box: 'wpss-money-after' when the symbol follows the amount, else ''.
 *
 * @since 2.0.0
 *
 * @return string
 */
function wpss_money_affix_class(): string {
	return str_starts_with( wpss_get_currency_position(), 'after' ) ? 'wpss-money-after' : '';
}

/**
 * Everything the browser needs to format money exactly as wpss_format_price() does.
 *
 * @since 2.0.0
 *
 * @param string $currency Currency code. Defaults to the store currency.
 * @return array{currency: string, symbol: string, pattern: string, decimals: int, thousand: string, decimal: string}
 */
function wpss_money_js_config( string $currency = '' ): array {
	$currency   = '' === $currency ? wpss_get_currency() : strtoupper( $currency );
	$symbol     = trim( wpss_get_currency_symbol( $currency ) );
	$separators = wpss_get_price_separators();

	return array(
		'currency' => $currency,
		'symbol'   => $symbol,
		'pattern'  => str_replace( '%%', '%', wpss_currency_pattern( $symbol ) ),
		'decimals' => wpss_get_decimal_places( $currency ),
		'thousand' => $separators['thousand'],
		'decimal'  => $separators['decimal'],
	);
}

/**
 * Whether the store currency can no longer be changed: an order exists (owner, 2026-11-27).
 *
 * Orders keep the currency they were placed in, but catalog prices, vendor balances and past
 * withdrawals carry no currency of their own, so a later change would relabel them without
 * converting. No migration is offered.
 *
 * @since 2.0.0
 *
 * @return bool
 */
function wpss_currency_is_locked(): bool {
	/**
	 * Filter whether the store currency is locked. Return false to allow a deliberate change.
	 *
	 * @since 2.0.0
	 *
	 * @param bool $locked True once any order exists.
	 */
	return (bool) apply_filters( 'wpss_currency_locked', ( new \WPSellServices\Database\Repositories\OrderRepository() )->has_any() );
}

/**
 * Check a requested store currency: supported, and not a change once the currency is locked.
 *
 * The one rule for Settings and the setup wizard.
 *
 * @since 2.0.0
 *
 * @param string $currency Requested code (any case).
 * @return string|\WP_Error The upper-case code, or why it is refused.
 */
function wpss_validate_store_currency( string $currency ) {
	$currency = strtoupper( trim( $currency ) );
	$current  = strtoupper( (string) wpss_get_option( 'general', 'currency', 'USD' ) );

	if ( ! array_key_exists( $currency, wpss_get_currencies() ) ) {
		return new \WP_Error( 'wpss_currency_unsupported', __( 'That currency is not supported. Pick one from the list.', 'wp-sell-services' ) );
	}

	if ( $currency !== $current && wpss_currency_is_locked() ) {
		return new \WP_Error( 'wpss_currency_locked', __( 'This store already has orders, so its currency can no longer be changed. Prices, vendor balances and past withdrawals would be relabelled without being converted.', 'wp-sell-services' ) );
	}

	return $currency;
}

/**
 * Let a shop plugin own the currency and its formatting on its route (owner, 2026-11-27).
 *
 * Called once by each shop adapter (WooCommerce, EDD, FluentCart) when it is the active route.
 * The callback is read on every lookup, so a change in the shop's settings shows at once.
 *
 * @since 2.0.0
 *
 * @param string   $owner  Shop name shown on our read-only fields, e.g. "WooCommerce".
 * @param callable $format Returns array{currency?: string, position?: string, decimals?: int, thousand?: string, decimal?: string};
 *                         position uses our names (before, after, before_space, after_space).
 * @return void
 */
function wpss_follow_shop_currency( string $owner, callable $format ): void {
	$read = static fn( string $key ) => ( (array) $format() )[ $key ] ?? null;

	add_filter( 'wpss_currency_owner', static fn() => $owner );
	add_filter( 'wpss_currency', static fn( $currency ) => (string) ( $read( 'currency' ) ?: $currency ) );
	add_filter( 'wpss_currency_position', static fn( $position ) => (string) ( $read( 'position' ) ?? $position ) );
	add_filter(
		'wpss_price_separators',
		static fn( $separators ) => array(
			'thousand' => (string) ( $read( 'thousand' ) ?? $separators['thousand'] ),
			'decimal'  => (string) ( $read( 'decimal' ) ?? $separators['decimal'] ),
		)
	);
	// The shop's decimals are for its own currency; an order in another keeps that currency's own.
	add_filter(
		'wpss_decimal_places',
		static fn( $places, $currency ) => null !== $read( 'decimals' ) && strtoupper( (string) $currency ) === wpss_get_currency() ? (int) $read( 'decimals' ) : $places,
		10,
		2
	);
}

/**
 * Name of the shop plugin that sets the currency on this route ('' on our own checkout).
 *
 * @since 2.0.0
 *
 * @return string For example "WooCommerce".
 */
function wpss_currency_owner(): string {
	/**
	 * Filter which shop plugin owns the currency and its formatting. A shop adapter sets its name.
	 *
	 * @since 2.0.0
	 *
	 * @param string $owner Shop name, or '' when WP Sell Services owns it.
	 */
	return (string) apply_filters( 'wpss_currency_owner', '' );
}

/**
 * Format a CATALOG price (what a shopper pays) with an optional display hint.
 *
 * Identical to wpss_format_price() by default, but scoped to catalog surfaces —
 * service card, package tiers, single-service price — so an add-on (Pro) can
 * append a "≈ €46" converted hint next to the base amount WITHOUT the hint ever
 * appearing on vendor-facing money (wallet, earnings, payouts) that runs through
 * plain wpss_format_price().
 *
 * The stored value is ALWAYS the base amount; any hint is presentation only and
 * changes nothing in the database, the charge, or the ledger.
 *
 * @since 1.3.0
 *
 * @param float  $amount  Catalog amount in the store base currency.
 * @param string $context Where it is shown ('card', 'package', 'single', …).
 * @param string $currency Currency code the amount is in. Defaults to the store
 *                         currency. Present so this is a genuine drop-in for
 *                         wpss_format_price() on rows that carry their own
 *                         currency - without it, swapping a call over silently
 *                         relabelled a foreign-currency order in store currency.
 * @return string Base-price HTML, with a display hint appended if one is hooked.
 */
function wpss_catalog_price_html( float $amount, string $context = '', string $currency = '' ): string {
	// The base amount travels with the markup so a display-currency add-on can
	// render its hint IN THE BROWSER instead of forking the server response.
	// That distinction is the whole point: this HTML is identical for every
	// visitor, so it stays cacheable, and a page cache can never serve one
	// shopper's currency to another. %F (not %f) keeps the decimal separator a
	// dot regardless of locale, so JS can parseFloat() it.
	//
	// PORTFOLIO CONTRACT — `data-wbcom-amount` is deliberately NOT wpss-prefixed.
	// A site can run several Wbcom products at once (BuddyNext bundles them), and
	// per-plugin attributes would mean each one shipping its own rate fetch,
	// timezone map and renderer for the same job. One neutral attribute lets a
	// single currency layer hint prices emitted by any of them. See
	// ~/.claude/workflows/wbcom-display-currency-standard.md. The wpss-prefixed
	// class stays for styling, which IS plugin-specific.
	$html = sprintf(
		'<span class="wpss-price wbcom-price" data-wbcom-amount="%s">%s</span>',
		esc_attr( sprintf( '%.4F', $amount ) ), // not-money: the shared data-wbcom-amount attribute; four decimals hold every currency exactly
		wpss_format_price( $amount, $currency )
	);

	/**
	 * Filter catalog price HTML to append a display-currency hint.
	 *
	 * Hooked by Pro's display-currency feature. Receives the base-formatted HTML
	 * and the raw base amount; must return HTML that still shows the base price
	 * (append, never replace) so the shopper always sees what they are charged.
	 *
	 * Server-side hinting is the no-JS fallback only — see Pro's
	 * DisplayCurrencyManager::append_hint(), which deliberately fires only on an
	 * explicit ?wpss_currency= request because a query-var URL is cache-keyed
	 * separately by every page cache.
	 *
	 * @since 1.5.1
	 *
	 * @param string $html    Base price HTML, wrapped in a .wpss-price span.
	 * @param float  $amount  Raw base amount.
	 * @param string $context Catalog surface identifier.
	 */
	return apply_filters( 'wpss_catalog_price_html', $html, $amount, $context );
}

/**
 * Get the number of decimal places to display for a currency.
 *
 * Zero-decimal currencies (e.g. JPY, KRW, VND) are conventionally shown
 * without minor units - "¥120,000", not "¥120,000.00". This is the single
 * source of truth used by both PHP price formatting and the client-side
 * JS formatter (localized as `currencyDecimals`).
 *
 * @since 1.2.1
 *
 * @param string $currency Currency code. Defaults to site currency.
 * @return int Number of decimal places (0 or 2).
 */
function wpss_get_currency_decimals( string $currency = '' ): int {
	if ( empty( $currency ) ) {
		$currency = wpss_get_currency();
	}

	// Stripe and Razorpay send lowercase codes; 'jpy' must read as JPY, not as a 2-decimal currency.
	$currency = strtoupper( $currency );

	$registry = wpss_get_currency_registry();
	$decimals = isset( $registry[ $currency ] ) ? (int) $registry[ $currency ]['decimals'] : 2;

	if ( in_array( $currency, wpss_get_zero_decimal_currencies(), true ) ) {
		$decimals = 0;
	}

	if ( in_array( $currency, wpss_get_three_decimal_currencies(), true ) ) {
		$decimals = 3;
	}

	/**
	 * Filter the number of decimal places for a currency.
	 *
	 * @since 1.2.1
	 *
	 * @param int    $decimals Number of decimal places.
	 * @param string $currency Currency code.
	 */
	return (int) apply_filters( 'wpss_currency_decimals', $decimals, $currency );
}

/**
 * The one tax calculation.
 *
 * Tax was written out inline in four places and MISSING from a fifth, which is
 * how a buyer came to be shown $100.30 and charged $85.00: the checkout
 * template computed and displayed tax, the order row recorded a taxed total,
 * and CheckoutIntentService - the figure the gateway actually charges - built
 * its amount from package price plus add-ons and never applied any tax at all
 * (Basecamp 10254444011).
 *
 * Tax is not revenue to split. Commission stays on the pre-tax base, which is
 * what CommissionService already does via $order->subtotal + addons_total, so
 * this returns the base back separately rather than folding it in.
 *
 * The inclusive branch is the one worth reading twice: when a price already
 * contains tax, the tax is extracted from it and the total is unchanged. Get
 * that backwards and every inclusive-tax site over-charges by the rate.
 *
 * @since 1.7.0
 *
 * @param float     $base       Pre-tax amount (package price plus add-ons).
 * @param int       $vendor_id  Vendor user ID, for the rate filter.
 * @param int       $service_id Service post ID, for the rate filter.
 * @param int       $buyer_id   Who is buying, whose billing address picks the rate; 0 is the current user.
 * @param bool|null $inclusive True when $base already includes the tax (an exact total), null for the setting.
 * @return array{rate: float, amount: float, base: float, total: float, net: float, not_charged: float, included: bool, label: string, enabled: bool, components: array<int, array<string, mixed>>, country: string, state: string, exemption: string, tax_number: string, vat_status: string, vat_checked_at: string}
 */
function wpss_calculate_tax( float $base, int $vendor_id = 0, int $service_id = 0, int $buyer_id = 0, ?bool $inclusive = null ): array {
	// A thin caller of the one quote (src/functions/tax.php), kept for its callers' shape.
	$settings = wpss_tax_settings();
	$quote    = wpss_tax_quote(
		$base,
		'',
		array(
			'user_id'   => $buyer_id > 0 ? $buyer_id : get_current_user_id(),
			'vendor_id' => $vendor_id,
			'item_type' => 'service',
			'item_id'   => $service_id,
		),
		null,
		$inclusive
	);

	return array(
		'enabled'        => $settings['enabled'],
		'included'       => $quote['inclusive'] || ( $settings['enabled'] && $settings['inclusive'] ),
		'label'          => $quote['label'],
		'rate'           => $quote['rate'],
		'base'           => $base,
		'amount'         => $quote['tax'],
		// Inclusive: the tax is already inside the price, so the buyer pays the
		// base. Exclusive: it is added on top.
		'total'          => $quote['gross'],
		// The price without tax, in both modes - what commission is taken on.
		// Tax is held for someone else; the platform never takes a cut of it.
		'net'            => $quote['net'],
		'not_charged'    => $quote['not_charged'],
		'components'     => $quote['components'],
		'country'        => $quote['country'],
		'state'          => $quote['state'],
		// Why no tax ('exempt', 'reverse_charge'), and the VAT number check (wpss_tax_decision()).
		'exemption'      => $quote['exemption'],
		'tax_number'     => $quote['tax_number'],
		'vat_status'     => $quote['vat_status'],
		'vat_checked_at' => $quote['vat_checked_at'],
	);
}

/**
 * The tax terms an order freezes in its meta, in one shape for every order creator.
 *
 * Everything the sale was taxed on is stored with it, so a later change to the
 * settings, the buyer's address or the seller's details never rewrites a past
 * sale (Wbcom Tax Standard section 13): the label, rate, each tax with its
 * amount, the place, whether it was taxed at all (milestones, extensions and
 * tips reuse these terms), and the seller as the invoice prints it.
 * `wpss_get_order_tax()` reads these keys.
 *
 * @since 1.9.1
 * @since 2.1.0 Freezes the taxes, the place, the treatment and the seller.
 *
 * @param float                $rate     Tax rate in percent.
 * @param float                $amount   Tax amount.
 * @param bool                 $included Whether the price already includes the tax.
 * @param string               $label    Tax label; empty uses the current setting.
 * @param array<string, mixed> $terms    tax_components (each with its tax), tax_country, tax_state, and when
 *                                       charged no tax tax_exemption, tax_number, vat_status, vat_checked_at.
 * @return array<string, mixed>
 */
function wpss_order_tax_meta( float $rate, float $amount, bool $included, string $label = '', array $terms = array() ): array {
	$label = trim( $label );
	$meta  = array(
		'tax_rate'      => $rate,
		'tax_amount'    => round( $amount, wpss_get_currency_decimals() ),
		'tax_included'  => $included,
		'tax_label'     => '' !== $label ? $label : wpss_tax_settings()['label'],
		// 'untaxed' when no tax applied (tax off, or a 0% place): its milestones and extensions stay untaxed too.
		'tax_treatment' => $rate > 0 ? 'taxed' : 'untaxed',
		'tax_country'   => strtoupper( (string) ( $terms['tax_country'] ?? '' ) ),
		'tax_state'     => strtoupper( (string) ( $terms['tax_state'] ?? '' ) ),
	);
	if ( $rate > 0 && ! empty( $terms['tax_components'] ) ) {
		$meta['tax_components'] = array_values( (array) $terms['tax_components'] );
	}
	// An exact total typed with the tax inside it: only that amount was gross, its phases are taxed the usual way.
	if ( ! empty( $terms['tax_entered_gross'] ) ) {
		$meta['tax_entered_gross'] = true;
	}
	// Why it was charged no tax (exempt, EU reverse charge) with the buyer's number, and the VAT check.
	foreach ( array( 'tax_exemption', 'tax_number', 'vat_status', 'vat_checked_at' ) as $key ) {
		if ( '' !== (string) ( $terms[ $key ] ?? '' ) ) {
			$meta[ $key ] = (string) $terms[ $key ];
		}
	}
	$seller = array_filter( array_diff_key( wpss_business_details(), array_flip( array( 'version', 'logo_id' ) ) ) );
	if ( $seller ) {
		$meta['seller'] = $seller;
	}

	return $meta;
}

/**
 * The tax an order was priced with, as stored in its meta at creation.
 *
 * One reader for the pay page and every store rail's pay-order, so none of them re-parses the meta
 * or re-derives a rate. `amount` is 0 when the order carries no tax.
 *
 * @since 1.9.1
 *
 * Orders from before 2.1.0 have no taxes list: their one tax is read as one
 * component, and their treatment is '' (unknown), so a milestone or extension
 * on one is taxed by the current settings, as it always was.
 *
 * @param object $order Order row (JSON meta string) or ServiceOrder (decoded meta array).
 * @return array{amount: float, not_charged: float, rate: float, label: string, included: bool, entered_gross: bool, components: array<int, array<string, mixed>>, country: string, state: string, treatment: string, exemption: string, tax_number: string, vat_status: string, vat_checked_at: string, refunded: float}
 */
function wpss_get_order_tax( object $order ): array {
	$meta       = $order->meta ?? array();
	$meta       = is_string( $meta ) ? (array) json_decode( $meta, true ) : (array) $meta;
	$label      = trim( (string) ( $meta['tax_label'] ?? '' ) );
	$label      = '' !== $label ? $label : wpss_tax_settings()['label'];
	$rate       = (float) ( $meta['tax_rate'] ?? 0 );
	$amount     = (float) ( $meta['tax_amount'] ?? 0 );
	$components = array_values( array_filter( (array) ( $meta['tax_components'] ?? array() ), 'is_array' ) );
	// An order frozen with a two-tax rule named after its first tax reads "GST + PST" (wpss_tax_rule_label()).
	$label = count( $components ) > 1 ? wpss_tax_rule_label( $label, $components ) : $label;
	if ( ! $components && $rate > 0 ) {
		$components = array(
			array(
				'name'     => $label,
				'rate'     => $rate,
				'compound' => false,
				'tax'      => $amount,
			),
		);
	}

	// What an untaxed buyer was not charged of a price that includes tax: the lines less the total, both frozen.
	$not_charged = 0;
	$currency    = (string) ( $order->currency ?? '' );
	if ( ! empty( $meta['tax_included'] ) && $amount <= 0 && 'untaxed' === ( $meta['tax_treatment'] ?? '' ) && isset( $order->total ) ) {
		$lines       = (float) ( $order->subtotal ?? 0 ) + (float) ( $order->addons_total ?? 0 );
		$not_charged = max( 0, wpss_amount_to_minor_units( $lines, $currency ) - wpss_amount_to_minor_units( (float) $order->total, $currency ) );
	}

	return array(
		'amount'         => $amount,
		'not_charged'    => $not_charged > 0 ? wpss_amount_from_minor_units( $not_charged, $currency ) : 0.0,
		'rate'           => $rate,
		'label'          => $label,
		'included'       => ! empty( $meta['tax_included'] ),
		// The admin typed this total with the tax inside it; its phases do not inherit "included".
		'entered_gross'  => ! empty( $meta['tax_entered_gross'] ),
		'components'     => array_map(
			static fn( array $c, int $i ): array => $c + array( 'refunded' => (float) ( $meta['tax_refunded_components'][ $i ] ?? 0 ) ),
			$components,
			array_keys( $components )
		),
		'country'        => (string) ( $meta['tax_country'] ?? '' ),
		'state'          => (string) ( $meta['tax_state'] ?? '' ),
		'treatment'      => in_array( $meta['tax_treatment'] ?? '', array( 'taxed', 'untaxed' ), true ) ? (string) $meta['tax_treatment'] : '',
		// '', 'exempt' or 'reverse_charge', with the number and the VAT check; wpss_tax_exemption_note() words it.
		'exemption'      => (string) ( $meta['tax_exemption'] ?? '' ),
		'tax_number'     => (string) ( $meta['tax_number'] ?? '' ),
		'vat_status'     => (string) ( $meta['vat_status'] ?? '' ),
		'vat_checked_at' => (string) ( $meta['vat_checked_at'] ?? '' ),
		// Tax handed back by refunds so far (each component carries its own 'refunded' too).
		'refunded'       => (float) ( $meta['tax_refunded'] ?? 0 ),
	);
}

/**
 * A tax line's words: "VAT (20%)", "VAT (20%, included)", or with no rate "VAT" / "VAT (included)".
 * One wording for checkout, the order, its emails and receipt.
 *
 * @since 2.1.0
 *
 * @param string     $label    The tax's name; '' reads "Tax".
 * @param float|null $rate     Percent, or null to leave it out.
 * @param bool       $included The price already includes it.
 * @return string
 */
function wpss_tax_line_label( string $label, ?float $rate = null, bool $included = false ): string {
	$label = '' !== trim( $label ) ? $label : __( 'Tax', 'wp-sell-services' );
	if ( null === $rate ) {
		/* translators: %s: tax label, e.g. VAT. */
		return $included ? sprintf( __( '%s (included)', 'wp-sell-services' ), $label ) : $label;
	}

	return $included
		/* translators: 1: tax label, e.g. VAT. 2: tax rate in percent. */
		? sprintf( __( '%1$s (%2$s%%, included)', 'wp-sell-services' ), $label, $rate )
		: sprintf( '%s (%s%%)', $label, $rate );
}

/**
 * The tax rows an order shows on its page, emails, receipt and API: one per tax ("GST (5%)", "PST (7%)"),
 * or, for a sale charged none, one row with why ("Reverse charge: ...", "Tax exempt."): "Tax not charged" with
 * the tax taken out of a price that includes it, below zero so the lines add up to the total, else a zero row.
 *
 * @since 2.1.0
 *
 * @param object $order Order row or ServiceOrder.
 * @return array<int, array{label: string, rate: float, amount: float, refunded: float, note: string}> Empty when the order has no tax to show.
 */
function wpss_order_tax_rows( object $order ): array {
	$tax = wpss_get_order_tax( $order );
	if ( $tax['amount'] <= 0 ) {
		$note = '' !== $tax['exemption'] ? wpss_tax_exemption_note( $tax['exemption'], $tax['tax_number'], $tax['vat_status'] ) : '';

		return '' === $note && $tax['not_charged'] <= 0 ? array() : array(
			array(
				'label'    => $tax['not_charged'] > 0 ? __( 'Tax not charged', 'wp-sell-services' ) : wpss_tax_line_label( '' ),
				'rate'     => 0.0,
				'amount'   => 0.0 - $tax['not_charged'],
				'refunded' => 0.0,
				'note'     => $note,
			),
		);
	}
	$parts = count( $tax['components'] ) > 1 ? $tax['components'] : array(
		array(
			'name'     => $tax['label'],
			'rate'     => $tax['rate'],
			'tax'      => $tax['amount'],
			'refunded' => $tax['refunded'],
		),
	);

	return array_map(
		static fn( array $c ): array => array(
			'label'    => wpss_tax_line_label( (string) ( $c['name'] ?? '' ), (float) ( $c['rate'] ?? 0 ), $tax['included'] ),
			'rate'     => (float) ( $c['rate'] ?? 0 ),
			'amount'   => (float) ( $c['tax'] ?? 0 ),
			'refunded' => (float) ( $c['refunded'] ?? 0 ),
			'note'     => '',
		),
		array_values( $parts )
	);
}

/**
 * The tax a refund hands back, tax by tax, and the order's refunded tax after it.
 *
 * Each tax gives back the refund's share of what it collected, in the currency's smallest unit; the refund
 * that takes the rest of the order gives back all each tax has left. So an order refunded in parts returns
 * exactly the tax it collected, and the tax report can net refunds per tax.
 *
 * @since 2.1.0
 *
 * @param object $order The order before this refund (row or ServiceOrder).
 * @param float  $delta Refunded now.
 * @param bool   $rest  This refund takes the rest of the order.
 * @return array{share: float, parts: array<int, float>, meta: array<string, mixed>} The tax in this refund, its share per component, and the order meta keys to save
 *                                                          (tax_refunded, tax_refunded_components; empty with no tax).
 */
function wpss_refund_tax_share( object $order, float $delta, bool $rest ): array {
	$tax      = wpss_get_order_tax( $order );
	$currency = (string) ( $order->currency ?? '' );
	$total    = wpss_amount_to_minor_units( (float) ( $order->total ?? 0 ), $currency );
	$now      = wpss_amount_to_minor_units( $delta, $currency );
	if ( $tax['amount'] <= 0 || ! $tax['components'] || $total <= 0 || $now <= 0 ) {
		return array(
			'share' => 0.0,
			'parts' => array(),
			'meta'  => array(),
		);
	}

	$meta = $order->meta ?? array();
	$meta = is_string( $meta ) ? (array) json_decode( $meta, true ) : (array) $meta;
	$done = (array) ( $meta['tax_refunded_components'] ?? array() );
	$left = array();
	foreach ( $tax['components'] as $i => $component ) {
		$left[ $i ] = max( 0, wpss_amount_to_minor_units( (float) ( $component['tax'] ?? 0 ), $currency ) - wpss_amount_to_minor_units( (float) ( $done[ $i ] ?? 0 ), $currency ) );
	}
	$all = array_sum( $left );
	if ( $rest ) {
		$share = $all;
		$parts = $left;
	} else {
		// Integers, half up, on the currency's chargeable step (KWD: 10 fils), as wpss_percent_of_minor().
		$step  = wpss_money_step_minor( $currency );
		$units = intdiv( 2 * wpss_amount_to_minor_units( $tax['amount'], $currency ) * $now + $total * $step, 2 * $total * $step );
		$units = min( intdiv( $all, $step ), $units );
		$share = $units * $step;

		// Share it over what each tax has left: whole steps first, the odd steps to the largest remainders.
		$parts = array();
		$rems  = array();
		foreach ( $left as $i => $l ) {
			$parts[ $i ] = $all > 0 ? intdiv( $units * $l, $all ) : 0;
			$rems[ $i ]  = $all > 0 ? ( $units * $l ) % $all : 0;
		}
		arsort( $rems );
		foreach ( array_slice( array_keys( $rems ), 0, $units - array_sum( $parts ) ) as $i ) {
			++$parts[ $i ];
		}
		$parts = array_map( static fn( int $u ): int => $u * $step, $parts );
	}
	$after = array();
	foreach ( $left as $i => $l ) {
		$after[ $i ] = wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) ( $done[ $i ] ?? 0 ), $currency ) + $parts[ $i ], $currency );
	}

	return array(
		'share' => wpss_amount_from_minor_units( $share, $currency ),
		// This refund's part of each tax, in the order's component order (the tax report's per-tax refunds).
		'parts' => array_map( static fn( int $u ): float => wpss_amount_from_minor_units( $u, $currency ), $parts ),
		'meta'  => array(
			'tax_refunded'            => wpss_amount_from_minor_units( wpss_amount_to_minor_units( (float) ( $meta['tax_refunded'] ?? 0 ), $currency ) + $share, $currency ),
			'tax_refunded_components' => $after,
		),
	);
}

/**
 * Get the list of three-decimal currency codes (ISO 4217).
 *
 * These are charged in thousandths, not hundredths — a 10.000 BHD charge is
 * 10000 minor units, not 1000. They are NOT in the built-in currency registry,
 * so without this list they silently fell back to two decimals and every
 * gateway amount for them was 10x wrong.
 *
 * @since 1.2.2
 *
 * @return string[] Uppercase currency codes.
 */
function wpss_get_three_decimal_currencies(): array {
	$codes = array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' );

	/**
	 * Filter the list of three-decimal currency codes.
	 *
	 * @since 1.2.2
	 *
	 * @param string[] $codes Uppercase currency codes.
	 */
	return apply_filters( 'wpss_three_decimal_currencies', $codes );
}

/**
 * Convert a major-unit amount to integer minor units for the given currency.
 *
 * Mirrors WooCommerce's `wc_add_number_precision()`: scale by the currency's
 * decimal places and round to an integer, so money is compared and transported
 * as integers instead of floats. Currency-aware by construction — JPY/KRW have
 * no minor unit (x1), USD/EUR have two (x100), BHD/KWD have three (x1000).
 *
 * THE canonical converter. Do not hand-roll `* 100` or a `0.01` epsilon
 * anywhere — both are wrong for zero-decimal and three-decimal currencies.
 *
 * @since 1.2.2
 *
 * @param float  $amount   Amount in major units (e.g. dollars).
 * @param string $currency Optional. Currency code. Defaults to the store currency.
 * @return int Amount in minor units (e.g. cents).
 */
function wpss_amount_to_minor_units( float $amount, string $currency = '' ): int {
	$decimals = wpss_get_currency_decimals( $currency );

	return (int) round( $amount * ( 10 ** $decimals ) );
}

/**
 * Convert integer minor units back to a major-unit amount.
 *
 * Inverse of {@see wpss_amount_to_minor_units()}; mirrors WooCommerce's
 * `wc_remove_number_precision()`. Use this when reading an amount back from a
 * gateway — Stripe reports amounts in the smallest currency unit.
 *
 * @since 1.2.2
 *
 * @param int    $minor    Amount in minor units (e.g. cents).
 * @param string $currency Optional. Currency code. Defaults to the store currency.
 * @return float Amount in major units.
 */
function wpss_amount_from_minor_units( int $minor, string $currency = '' ): float {
	$decimals = wpss_get_currency_decimals( $currency );

	return $minor / ( 10 ** $decimals );
}

/**
 * Whether two amounts are equal for the given currency.
 *
 * Compares integer minor units, so there is no float epsilon to tune and the
 * comparison is exact at the currency's real precision. Use this for every
 * "did the buyer pay what we expected?" check.
 *
 * @since 1.2.2
 *
 * @param float  $a        First amount in major units.
 * @param float  $b        Second amount in major units.
 * @param string $currency Optional. Currency code. Defaults to the store currency.
 * @return bool True when the two amounts are the same to the currency's precision.
 */
function wpss_amounts_match( float $a, float $b, string $currency = '' ): bool {
	return wpss_amount_to_minor_units( $a, $currency ) === wpss_amount_to_minor_units( $b, $currency );
}

/**
 * Get the list of zero-decimal currency codes.
 *
 * Derived from the registry (codes whose `decimals` is 0), so it stays in sync
 * automatically. Exposed as its own accessor so JS surfaces that format
 * arbitrary per-row currencies (e.g. the wallet ledger) can localize it.
 *
 * @since 1.2.1
 *
 * @return array<int, string> Currency codes rendered without minor units.
 */
function wpss_get_zero_decimal_currencies(): array {
	$codes = array();
	foreach ( wpss_get_currency_registry() as $code => $data ) {
		if ( 0 === (int) $data['decimals'] ) {
			$codes[] = $code;
		}
	}

	/**
	 * Filter the list of zero-decimal currency codes.
	 *
	 * @since 1.2.1
	 *
	 * @param array<int, string> $codes Currency codes rendered without minor units.
	 */
	return apply_filters( 'wpss_zero_decimal_currencies', $codes );
}

/**
 * Get the HTML attributes for a price <input type="number"> in a currency.
 *
 * Zero-decimal currencies (JPY, KRW, VND) get whole-number step + placeholder;
 * everything else gets cent precision. Single source so no template hardcodes
 * step="0.01" / placeholder="0.00".
 *
 * @since 1.2.1
 *
 * @param string $currency Currency code. Defaults to site currency.
 * @return array{step: string, placeholder: string} Input step + placeholder.
 */
function wpss_get_price_input_attrs( string $currency = '' ): array {
	$decimals = wpss_get_currency_decimals( $currency );

	return array(
		'step'        => $decimals > 0 ? '0.01' : '1',
		'placeholder' => $decimals > 0 ? '0.00' : '0',
	);
}

/**
 * Get the default currency.
 *
 * @return string
 */
function wpss_get_currency(): string {
	// Read from wpss_general settings array.
	$currency = (string) wpss_get_option( 'general', 'currency' );

	/**
	 * Filter the default currency.
	 *
	 * @param string $currency Currency code.
	 */
	$currency = strtoupper( (string) apply_filters( 'wpss_currency', $currency ) );

	return '' !== $currency ? $currency : 'USD';
}

/**
 * Format currency (alias for wpss_format_price).
 *
 * @param float  $amount   Amount to format.
 * @param string $currency Currency code.
 * @return string
 */
function wpss_format_currency( float $amount, string $currency = '' ): string {
	return wpss_format_price( $amount, $currency );
}

/**
 * Get currency symbol.
 *
 * @param string $currency Currency code. Defaults to site currency.
 * @return string
 */
function wpss_get_currency_symbol( string $currency = '' ): string {
	// Recurring rows and gateway responses carry 'usd'; the registry is upper case.
	$currency = '' === $currency ? wpss_get_currency() : strtoupper( $currency );

	$symbols = array();
	foreach ( wpss_get_currency_registry() as $code => $data ) {
		$symbols[ $code ] = $data['symbol'];
	}

	/**
	 * Filter currency symbols.
	 *
	 * @param array $symbols Currency symbols array (code => symbol).
	 */
	$symbols = apply_filters( 'wpss_currency_symbols', $symbols );

	return $symbols[ $currency ] ?? $currency;
}

/**
 * Get currency format string for JavaScript price formatting.
 *
 * Returns a format string like '$%s' or '€%s' where %s is replaced
 * with the formatted price value in JavaScript.
 *
 * @since 1.1.0
 *
 * @param string $currency Currency code. Defaults to site currency.
 * @return string Format string with %s placeholder.
 */
function wpss_get_currency_format( string $currency = '' ): string {
	$symbol = wpss_get_currency_symbol( $currency );

	/**
	 * Filter the currency format string.
	 *
	 * @since 1.1.0
	 * @param string $format   Format string (e.g., '$%s').
	 * @param string $symbol   Currency symbol.
	 * @param string $currency Currency code.
	 */
	return apply_filters( 'wpss_currency_format', str_replace( '%%', '%', wpss_currency_pattern( trim( $symbol ) ) ), $symbol, $currency );
}

/**
 * Get the canonical currency registry.
 *
 * Single source of truth for every supported currency - its display name,
 * symbol, and number of decimal places. Modeled on WooCommerce's currency
 * list: all currency surfaces (settings dropdowns, price formatting, symbols,
 * decimals, JS localization) derive from this one array, so the name, symbol,
 * and decimals lists can never drift apart.
 *
 * Free owns this registry; Pro (and any add-on) reuses it through the
 * accessors below rather than maintaining its own currency list.
 *
 * @since 1.2.1
 *
 * @return array<string, array{name: string, symbol: string, decimals: int}>
 */
function wpss_get_currency_registry(): array {
	$registry = array(
		'USD' => array(
			'name'     => __( 'US Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'EUR' => array(
			'name'     => __( 'Euro', 'wp-sell-services' ),
			'symbol'   => '€',
			'decimals' => 2,
		),
		'GBP' => array(
			'name'     => __( 'British Pound', 'wp-sell-services' ),
			'symbol'   => '£',
			'decimals' => 2,
		),
		'JPY' => array(
			'name'     => __( 'Japanese Yen', 'wp-sell-services' ),
			'symbol'   => '¥',
			'decimals' => 0,
		),
		'INR' => array(
			'name'     => __( 'Indian Rupee', 'wp-sell-services' ),
			'symbol'   => '₹',
			'decimals' => 2,
		),
		'AUD' => array(
			'name'     => __( 'Australian Dollar', 'wp-sell-services' ),
			'symbol'   => 'A$',
			'decimals' => 2,
		),
		'CAD' => array(
			'name'     => __( 'Canadian Dollar', 'wp-sell-services' ),
			'symbol'   => 'C$',
			'decimals' => 2,
		),
		'CHF' => array(
			'name'     => __( 'Swiss Franc', 'wp-sell-services' ),
			'symbol'   => 'CHF',
			'decimals' => 2,
		),
		'CNY' => array(
			'name'     => __( 'Chinese Yuan', 'wp-sell-services' ),
			'symbol'   => '¥',
			'decimals' => 2,
		),
		'KRW' => array(
			'name'     => __( 'South Korean Won', 'wp-sell-services' ),
			'symbol'   => '₩',
			'decimals' => 0,
		),
		'BRL' => array(
			'name'     => __( 'Brazilian Real', 'wp-sell-services' ),
			'symbol'   => 'R$',
			'decimals' => 2,
		),
		'MXN' => array(
			'name'     => __( 'Mexican Peso', 'wp-sell-services' ),
			'symbol'   => 'MX$',
			'decimals' => 2,
		),
		'SGD' => array(
			'name'     => __( 'Singapore Dollar', 'wp-sell-services' ),
			'symbol'   => 'S$',
			'decimals' => 2,
		),
		'HKD' => array(
			'name'     => __( 'Hong Kong Dollar', 'wp-sell-services' ),
			'symbol'   => 'HK$',
			'decimals' => 2,
		),
		'NOK' => array(
			'name'     => __( 'Norwegian Krone', 'wp-sell-services' ),
			'symbol'   => 'kr',
			'decimals' => 2,
		),
		'SEK' => array(
			'name'     => __( 'Swedish Krona', 'wp-sell-services' ),
			'symbol'   => 'kr',
			'decimals' => 2,
		),
		'DKK' => array(
			'name'     => __( 'Danish Krone', 'wp-sell-services' ),
			'symbol'   => 'kr',
			'decimals' => 2,
		),
		'NZD' => array(
			'name'     => __( 'New Zealand Dollar', 'wp-sell-services' ),
			'symbol'   => 'NZ$',
			'decimals' => 2,
		),
		'ZAR' => array(
			'name'     => __( 'South African Rand', 'wp-sell-services' ),
			'symbol'   => 'R',
			'decimals' => 2,
		),
		'RUB' => array(
			'name'     => __( 'Russian Ruble', 'wp-sell-services' ),
			'symbol'   => '₽',
			'decimals' => 2,
		),
		'TRY' => array(
			'name'     => __( 'Turkish Lira', 'wp-sell-services' ),
			'symbol'   => '₺',
			'decimals' => 2,
		),
		'PLN' => array(
			'name'     => __( 'Polish Zloty', 'wp-sell-services' ),
			'symbol'   => 'zł',
			'decimals' => 2,
		),
		'THB' => array(
			'name'     => __( 'Thai Baht', 'wp-sell-services' ),
			'symbol'   => '฿',
			'decimals' => 2,
		),
		'MYR' => array(
			'name'     => __( 'Malaysian Ringgit', 'wp-sell-services' ),
			'symbol'   => 'RM',
			'decimals' => 2,
		),
		'PHP' => array(
			'name'     => __( 'Philippine Peso', 'wp-sell-services' ),
			'symbol'   => '₱',
			'decimals' => 2,
		),
		'IDR' => array(
			'name'     => __( 'Indonesian Rupiah', 'wp-sell-services' ),
			'symbol'   => 'Rp',
			'decimals' => 2,
		),
		'VND' => array(
			'name'     => __( 'Vietnamese Dong', 'wp-sell-services' ),
			'symbol'   => '₫',
			'decimals' => 0,
		),
		'AED' => array(
			'name'     => __( 'UAE Dirham', 'wp-sell-services' ),
			'symbol'   => 'د.إ',
			'decimals' => 2,
		),
		'SAR' => array(
			'name'     => __( 'Saudi Riyal', 'wp-sell-services' ),
			'symbol'   => '﷼',
			'decimals' => 2,
		),
		'EGP' => array(
			'name'     => __( 'Egyptian Pound', 'wp-sell-services' ),
			'symbol'   => 'E£',
			'decimals' => 2,
		),
		'NGN' => array(
			'name'     => __( 'Nigerian Naira', 'wp-sell-services' ),
			'symbol'   => '₦',
			'decimals' => 2,
		),
		'AFN' => array(
			'name'     => __( 'Afghan Afghani', 'wp-sell-services' ),
			'symbol'   => '؋',
			'decimals' => 2,
		),
		'ALL' => array(
			'name'     => __( 'Albanian Lek', 'wp-sell-services' ),
			'symbol'   => 'L',
			'decimals' => 2,
		),
		'AMD' => array(
			'name'     => __( 'Armenian Dram', 'wp-sell-services' ),
			'symbol'   => '֏',
			'decimals' => 2,
		),
		'ANG' => array(
			'name'     => __( 'Netherlands Antillean Guilder', 'wp-sell-services' ),
			'symbol'   => 'ƒ',
			'decimals' => 2,
		),
		'AOA' => array(
			'name'     => __( 'Angolan Kwanza', 'wp-sell-services' ),
			'symbol'   => 'Kz',
			'decimals' => 2,
		),
		'ARS' => array(
			'name'     => __( 'Argentine Peso', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'AWG' => array(
			'name'     => __( 'Aruban Florin', 'wp-sell-services' ),
			'symbol'   => 'ƒ',
			'decimals' => 2,
		),
		'AZN' => array(
			'name'     => __( 'Azerbaijani Manat', 'wp-sell-services' ),
			'symbol'   => '₼',
			'decimals' => 2,
		),
		'BAM' => array(
			'name'     => __( 'Bosnia-Herzegovina Mark', 'wp-sell-services' ),
			'symbol'   => 'KM',
			'decimals' => 2,
		),
		'BBD' => array(
			'name'     => __( 'Barbadian Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'BDT' => array(
			'name'     => __( 'Bangladeshi Taka', 'wp-sell-services' ),
			'symbol'   => '৳',
			'decimals' => 2,
		),
		'BGN' => array(
			'name'     => __( 'Bulgarian Lev', 'wp-sell-services' ),
			'symbol'   => 'лв',
			'decimals' => 2,
		),
		'BHD' => array(
			'name'     => __( 'Bahraini Dinar', 'wp-sell-services' ),
			'symbol'   => 'BD',
			'decimals' => 3,
		),
		'BIF' => array(
			'name'     => __( 'Burundian Franc', 'wp-sell-services' ),
			'symbol'   => 'FBu',
			'decimals' => 0,
		),
		'BMD' => array(
			'name'     => __( 'Bermudan Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'BND' => array(
			'name'     => __( 'Brunei Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'BOB' => array(
			'name'     => __( 'Bolivian Boliviano', 'wp-sell-services' ),
			'symbol'   => 'Bs.',
			'decimals' => 2,
		),
		'BSD' => array(
			'name'     => __( 'Bahamian Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'BTN' => array(
			'name'     => __( 'Bhutanese Ngultrum', 'wp-sell-services' ),
			'symbol'   => 'Nu.',
			'decimals' => 2,
		),
		'BWP' => array(
			'name'     => __( 'Botswanan Pula', 'wp-sell-services' ),
			'symbol'   => 'P',
			'decimals' => 2,
		),
		'BYN' => array(
			'name'     => __( 'Belarusian Ruble', 'wp-sell-services' ),
			'symbol'   => 'Br',
			'decimals' => 2,
		),
		'BZD' => array(
			'name'     => __( 'Belize Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'CDF' => array(
			'name'     => __( 'Congolese Franc', 'wp-sell-services' ),
			'symbol'   => 'FC',
			'decimals' => 2,
		),
		'CLP' => array(
			'name'     => __( 'Chilean Peso', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 0,
		),
		'COP' => array(
			'name'     => __( 'Colombian Peso', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'CRC' => array(
			'name'     => __( 'Costa Rican Colon', 'wp-sell-services' ),
			'symbol'   => '₡',
			'decimals' => 2,
		),
		'CUP' => array(
			'name'     => __( 'Cuban Peso', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'CVE' => array(
			'name'     => __( 'Cape Verdean Escudo', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'CZK' => array(
			'name'     => __( 'Czech Koruna', 'wp-sell-services' ),
			'symbol'   => 'Kc',
			'decimals' => 2,
		),
		'DJF' => array(
			'name'     => __( 'Djiboutian Franc', 'wp-sell-services' ),
			'symbol'   => 'Fdj',
			'decimals' => 0,
		),
		'DOP' => array(
			'name'     => __( 'Dominican Peso', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'DZD' => array(
			'name'     => __( 'Algerian Dinar', 'wp-sell-services' ),
			'symbol'   => 'DA',
			'decimals' => 2,
		),
		'ETB' => array(
			'name'     => __( 'Ethiopian Birr', 'wp-sell-services' ),
			'symbol'   => 'Br',
			'decimals' => 2,
		),
		'FJD' => array(
			'name'     => __( 'Fijian Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'GEL' => array(
			'name'     => __( 'Georgian Lari', 'wp-sell-services' ),
			'symbol'   => '₾',
			'decimals' => 2,
		),
		'GHS' => array(
			'name'     => __( 'Ghanaian Cedi', 'wp-sell-services' ),
			'symbol'   => '₵',
			'decimals' => 2,
		),
		'GMD' => array(
			'name'     => __( 'Gambian Dalasi', 'wp-sell-services' ),
			'symbol'   => 'D',
			'decimals' => 2,
		),
		'GNF' => array(
			'name'     => __( 'Guinean Franc', 'wp-sell-services' ),
			'symbol'   => 'FG',
			'decimals' => 0,
		),
		'GTQ' => array(
			'name'     => __( 'Guatemalan Quetzal', 'wp-sell-services' ),
			'symbol'   => 'Q',
			'decimals' => 2,
		),
		'GYD' => array(
			'name'     => __( 'Guyanaese Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'HNL' => array(
			'name'     => __( 'Honduran Lempira', 'wp-sell-services' ),
			'symbol'   => 'L',
			'decimals' => 2,
		),
		'HRK' => array(
			'name'     => __( 'Croatian Kuna', 'wp-sell-services' ),
			'symbol'   => 'kn',
			'decimals' => 2,
		),
		'HTG' => array(
			'name'     => __( 'Haitian Gourde', 'wp-sell-services' ),
			'symbol'   => 'G',
			'decimals' => 2,
		),
		'HUF' => array(
			'name'     => __( 'Hungarian Forint', 'wp-sell-services' ),
			'symbol'   => 'Ft',
			'decimals' => 2,
		),
		'ILS' => array(
			'name'     => __( 'Israeli Shekel', 'wp-sell-services' ),
			'symbol'   => '₪',
			'decimals' => 2,
		),
		'IQD' => array(
			'name'     => __( 'Iraqi Dinar', 'wp-sell-services' ),
			'symbol'   => 'ID',
			'decimals' => 3,
		),
		'IRR' => array(
			'name'     => __( 'Iranian Rial', 'wp-sell-services' ),
			'symbol'   => 'IR',
			'decimals' => 2,
		),
		'ISK' => array(
			'name'     => __( 'Icelandic Krona', 'wp-sell-services' ),
			'symbol'   => 'kr',
			'decimals' => 0,
		),
		'JMD' => array(
			'name'     => __( 'Jamaican Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'JOD' => array(
			'name'     => __( 'Jordanian Dinar', 'wp-sell-services' ),
			'symbol'   => 'JD',
			'decimals' => 3,
		),
		'KES' => array(
			'name'     => __( 'Kenyan Shilling', 'wp-sell-services' ),
			'symbol'   => 'KSh',
			'decimals' => 2,
		),
		'KGS' => array(
			'name'     => __( 'Kyrgystani Som', 'wp-sell-services' ),
			'symbol'   => 'c',
			'decimals' => 2,
		),
		'KHR' => array(
			'name'     => __( 'Cambodian Riel', 'wp-sell-services' ),
			'symbol'   => '៛',
			'decimals' => 2,
		),
		'KMF' => array(
			'name'     => __( 'Comorian Franc', 'wp-sell-services' ),
			'symbol'   => 'CF',
			'decimals' => 0,
		),
		'KWD' => array(
			'name'     => __( 'Kuwaiti Dinar', 'wp-sell-services' ),
			'symbol'   => 'KD',
			'decimals' => 3,
		),
		'KYD' => array(
			'name'     => __( 'Cayman Islands Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'KZT' => array(
			'name'     => __( 'Kazakhstani Tenge', 'wp-sell-services' ),
			'symbol'   => '₸',
			'decimals' => 2,
		),
		'LAK' => array(
			'name'     => __( 'Laotian Kip', 'wp-sell-services' ),
			'symbol'   => '₭',
			'decimals' => 2,
		),
		'LBP' => array(
			'name'     => __( 'Lebanese Pound', 'wp-sell-services' ),
			'symbol'   => 'LL',
			'decimals' => 2,
		),
		'LKR' => array(
			'name'     => __( 'Sri Lankan Rupee', 'wp-sell-services' ),
			'symbol'   => 'Rs',
			'decimals' => 2,
		),
		'LRD' => array(
			'name'     => __( 'Liberian Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'LSL' => array(
			'name'     => __( 'Lesotho Loti', 'wp-sell-services' ),
			'symbol'   => 'L',
			'decimals' => 2,
		),
		'LYD' => array(
			'name'     => __( 'Libyan Dinar', 'wp-sell-services' ),
			'symbol'   => 'LD',
			'decimals' => 3,
		),
		'MAD' => array(
			'name'     => __( 'Moroccan Dirham', 'wp-sell-services' ),
			'symbol'   => 'DH',
			'decimals' => 2,
		),
		'MDL' => array(
			'name'     => __( 'Moldovan Leu', 'wp-sell-services' ),
			'symbol'   => 'L',
			'decimals' => 2,
		),
		'MGA' => array(
			'name'     => __( 'Malagasy Ariary', 'wp-sell-services' ),
			'symbol'   => 'Ar',
			'decimals' => 2,
		),
		'MKD' => array(
			'name'     => __( 'Macedonian Denar', 'wp-sell-services' ),
			'symbol'   => 'den',
			'decimals' => 2,
		),
		'MMK' => array(
			'name'     => __( 'Myanmar Kyat', 'wp-sell-services' ),
			'symbol'   => 'K',
			'decimals' => 2,
		),
		'MNT' => array(
			'name'     => __( 'Mongolian Tugrik', 'wp-sell-services' ),
			'symbol'   => '₮',
			'decimals' => 2,
		),
		'MOP' => array(
			'name'     => __( 'Macanese Pataca', 'wp-sell-services' ),
			'symbol'   => 'MOP$',
			'decimals' => 2,
		),
		'MUR' => array(
			'name'     => __( 'Mauritian Rupee', 'wp-sell-services' ),
			'symbol'   => 'Rs',
			'decimals' => 2,
		),
		'MVR' => array(
			'name'     => __( 'Maldivian Rufiyaa', 'wp-sell-services' ),
			'symbol'   => 'Rf',
			'decimals' => 2,
		),
		'MWK' => array(
			'name'     => __( 'Malawian Kwacha', 'wp-sell-services' ),
			'symbol'   => 'MK',
			'decimals' => 2,
		),
		'MZN' => array(
			'name'     => __( 'Mozambican Metical', 'wp-sell-services' ),
			'symbol'   => 'MT',
			'decimals' => 2,
		),
		'NAD' => array(
			'name'     => __( 'Namibian Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'NIO' => array(
			'name'     => __( 'Nicaraguan Cordoba', 'wp-sell-services' ),
			'symbol'   => 'C$',
			'decimals' => 2,
		),
		'NPR' => array(
			'name'     => __( 'Nepalese Rupee', 'wp-sell-services' ),
			'symbol'   => 'Rs',
			'decimals' => 2,
		),
		'OMR' => array(
			'name'     => __( 'Omani Rial', 'wp-sell-services' ),
			'symbol'   => 'RO',
			'decimals' => 3,
		),
		'PAB' => array(
			'name'     => __( 'Panamanian Balboa', 'wp-sell-services' ),
			'symbol'   => 'B/.',
			'decimals' => 2,
		),
		'PEN' => array(
			'name'     => __( 'Peruvian Sol', 'wp-sell-services' ),
			'symbol'   => 'S/',
			'decimals' => 2,
		),
		'PGK' => array(
			'name'     => __( 'Papua New Guinean Kina', 'wp-sell-services' ),
			'symbol'   => 'K',
			'decimals' => 2,
		),
		'PKR' => array(
			'name'     => __( 'Pakistani Rupee', 'wp-sell-services' ),
			'symbol'   => 'Rs',
			'decimals' => 2,
		),
		'PYG' => array(
			'name'     => __( 'Paraguayan Guarani', 'wp-sell-services' ),
			'symbol'   => '₲',
			'decimals' => 0,
		),
		'QAR' => array(
			'name'     => __( 'Qatari Rial', 'wp-sell-services' ),
			'symbol'   => 'QR',
			'decimals' => 2,
		),
		'RON' => array(
			'name'     => __( 'Romanian Leu', 'wp-sell-services' ),
			'symbol'   => 'lei',
			'decimals' => 2,
		),
		'RSD' => array(
			'name'     => __( 'Serbian Dinar', 'wp-sell-services' ),
			'symbol'   => 'din.',
			'decimals' => 2,
		),
		'RWF' => array(
			'name'     => __( 'Rwandan Franc', 'wp-sell-services' ),
			'symbol'   => 'FRw',
			'decimals' => 0,
		),
		'SBD' => array(
			'name'     => __( 'Solomon Islands Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'SCR' => array(
			'name'     => __( 'Seychellois Rupee', 'wp-sell-services' ),
			'symbol'   => 'Rs',
			'decimals' => 2,
		),
		'SDG' => array(
			'name'     => __( 'Sudanese Pound', 'wp-sell-services' ),
			'symbol'   => 'SDG',
			'decimals' => 2,
		),
		'SLE' => array(
			'name'     => __( 'Sierra Leonean Leone', 'wp-sell-services' ),
			'symbol'   => 'Le',
			'decimals' => 2,
		),
		'SOS' => array(
			'name'     => __( 'Somali Shilling', 'wp-sell-services' ),
			'symbol'   => 'S',
			'decimals' => 2,
		),
		'SRD' => array(
			'name'     => __( 'Surinamese Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'SSP' => array(
			'name'     => __( 'South Sudanese Pound', 'wp-sell-services' ),
			'symbol'   => 'GBP',
			'decimals' => 2,
		),
		'SVC' => array(
			'name'     => __( 'Salvadoran Colon', 'wp-sell-services' ),
			'symbol'   => '₡',
			'decimals' => 2,
		),
		'SZL' => array(
			'name'     => __( 'Swazi Lilangeni', 'wp-sell-services' ),
			'symbol'   => 'E',
			'decimals' => 2,
		),
		'TJS' => array(
			'name'     => __( 'Tajikistani Somoni', 'wp-sell-services' ),
			'symbol'   => 'SM',
			'decimals' => 2,
		),
		'TMT' => array(
			'name'     => __( 'Turkmenistani Manat', 'wp-sell-services' ),
			'symbol'   => 'm',
			'decimals' => 2,
		),
		'TND' => array(
			'name'     => __( 'Tunisian Dinar', 'wp-sell-services' ),
			'symbol'   => 'DT',
			'decimals' => 3,
		),
		'TOP' => array(
			'name'     => __( 'Tongan Paanga', 'wp-sell-services' ),
			'symbol'   => 'T$',
			'decimals' => 2,
		),
		'TTD' => array(
			'name'     => __( 'Trinidad and Tobago Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'TWD' => array(
			'name'     => __( 'New Taiwan Dollar', 'wp-sell-services' ),
			'symbol'   => 'NT$',
			'decimals' => 2,
		),
		'TZS' => array(
			'name'     => __( 'Tanzanian Shilling', 'wp-sell-services' ),
			'symbol'   => 'TSh',
			'decimals' => 2,
		),
		'UAH' => array(
			'name'     => __( 'Ukrainian Hryvnia', 'wp-sell-services' ),
			'symbol'   => '₴',
			'decimals' => 2,
		),
		'UGX' => array(
			'name'     => __( 'Ugandan Shilling', 'wp-sell-services' ),
			'symbol'   => 'USh',
			'decimals' => 0,
		),
		'UYU' => array(
			'name'     => __( 'Uruguayan Peso', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'UZS' => array(
			'name'     => __( 'Uzbekistani Som', 'wp-sell-services' ),
			'symbol'   => 'soum',
			'decimals' => 2,
		),
		'VES' => array(
			'name'     => __( 'Venezuelan Bolivar', 'wp-sell-services' ),
			'symbol'   => 'Bs.',
			'decimals' => 2,
		),
		'VUV' => array(
			'name'     => __( 'Vanuatu Vatu', 'wp-sell-services' ),
			'symbol'   => 'VT',
			'decimals' => 0,
		),
		'WST' => array(
			'name'     => __( 'Samoan Tala', 'wp-sell-services' ),
			'symbol'   => 'T',
			'decimals' => 2,
		),
		'XAF' => array(
			'name'     => __( 'Central African CFA Franc', 'wp-sell-services' ),
			'symbol'   => 'FCFA',
			'decimals' => 0,
		),
		'XCD' => array(
			'name'     => __( 'East Caribbean Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
		'XOF' => array(
			'name'     => __( 'West African CFA Franc', 'wp-sell-services' ),
			'symbol'   => 'CFA',
			'decimals' => 0,
		),
		'XPF' => array(
			'name'     => __( 'CFP Franc', 'wp-sell-services' ),
			'symbol'   => 'F',
			'decimals' => 0,
		),
		'YER' => array(
			'name'     => __( 'Yemeni Rial', 'wp-sell-services' ),
			'symbol'   => 'YR',
			'decimals' => 2,
		),
		'ZMW' => array(
			'name'     => __( 'Zambian Kwacha', 'wp-sell-services' ),
			'symbol'   => 'ZK',
			'decimals' => 2,
		),
		'ZWL' => array(
			'name'     => __( 'Zimbabwean Dollar', 'wp-sell-services' ),
			'symbol'   => '$',
			'decimals' => 2,
		),
	);

	/**
	 * Filter the canonical currency registry.
	 *
	 * Add, remove, or adjust a currency (name / symbol / decimals) in ONE
	 * place and every currency surface updates. Preferred over the
	 * per-surface currency filters.
	 *
	 * @since 1.2.1
	 *
	 * @param array<string, array{name: string, symbol: string, decimals: int}> $registry Currency registry.
	 */
	return apply_filters( 'wpss_currency_registry', $registry );
}

/**
 * Get supported currencies (code => name).
 *
 * Derived from {@see wpss_get_currency_registry()}.
 *
 * @return array<string, string>
 */
function wpss_get_currencies(): array {
	$currencies = array();
	foreach ( wpss_get_currency_registry() as $code => $data ) {
		$currencies[ $code ] = $data['name'];
	}

	/**
	 * Filter supported currencies.
	 *
	 * @param array $currencies Currencies array (code => name).
	 */
	return apply_filters( 'wpss_currencies', $currencies );
}

/**
 * Refuse an amount the orders table cannot hold, whatever maximum the owner set.
 *
 * @since 2.1.1
 *
 * @param float $total Amount to pay, tax included.
 * @return \WP_Error|null Refusal, or null when it fits.
 */
function wpss_check_amount_fits( float $total ): ?\WP_Error {
	// The order's total column holds less than 100 million and saves a bigger figure as 99,999,999.999.
	// Compared before any whole-number arithmetic, which a huge figure overflows.
	if ( ! is_finite( $total ) || $total >= 100000000 ) {
		return new \WP_Error( 'wpss_above_maximum', __( 'This amount is too large.', 'wp-sell-services' ), array( 'status' => 400 ) );
	}

	return null;
}

/**
 * Refuse a checkout total that falls outside the owner's configured range.
 *
 * ONE reading of wpss_min_order_amount / wpss_max_order_amount. The check lived
 * as a private method on CheckoutIntentService, which only the Stripe and PayPal
 * rails route through - so the Offline gateway priced and created orders without
 * ever consulting it and a $2,500 order sailed past a $10 maximum (Basecamp
 * 10304350394). A limit the owner sets is a marketplace rule, not a property of
 * one payment method.
 *
 * @since 1.7.1
 *
 * @param float  $total   Checkout total, tax included.
 * @param string $context Which rail is asking - offline, stripe, paypal, cart.
 * @return \WP_Error|null Error when outside the range, null when acceptable.
 */
function wpss_check_order_limits( float $total, string $context = '' ): ?\WP_Error {
	$too_large = wpss_check_amount_fits( $total );
	if ( $too_large ) {
		return $too_large;
	}

	// The fallbacks are what Settings > General shows until the owner saves other figures; 0 is no limit.
	// No maximum by default: one figure cannot suit every currency (10,000 yen is a small order).
	$min = (float) get_option( 'wpss_min_order_amount', 5 );
	$max = (float) get_option( 'wpss_max_order_amount', 0 );

	$error = null;

	if ( $min > 0 && wpss_amount_to_minor_units( $total ) < wpss_amount_to_minor_units( $min ) ) {
		$error = new \WP_Error(
			'wpss_below_minimum',
			/* translators: %s: formatted minimum order amount */
			sprintf( __( 'The minimum order amount is %s.', 'wp-sell-services' ), wpss_format_price( $min ) )
		);
	} elseif ( $max > 0 && wpss_amount_to_minor_units( $total ) > wpss_amount_to_minor_units( $max ) ) {
		$error = new \WP_Error(
			'wpss_above_maximum',
			/* translators: %s: formatted maximum order amount */
			sprintf( __( 'The maximum order amount is %s.', 'wp-sell-services' ), wpss_format_price( $max ) )
		);
	}

	/**
	 * Filter the order-limit decision.
	 *
	 * Return a WP_Error to refuse a total the built-in range would allow, or
	 * null to permit one it would refuse - a B2B site exempting a trusted buyer,
	 * for instance. $context names the rail so a rule can apply to one only.
	 *
	 * @since 1.7.1
	 *
	 * @param \WP_Error|null $error   Refusal, or null when acceptable.
	 * @param float          $total   Checkout total, tax included.
	 * @param string         $context Rail asking: offline, stripe, paypal, cart. Or what is proposed: tip, proposal, milestone, extension.
	 */
	return apply_filters( 'wpss_check_order_limits', $error, $total, $context );
}

/**
 * Refuse a newly proposed amount that is above the owner's maximum or rounds to nothing: a tip, a proposal, a phase or an extension.
 *
 * Asked when the amount is proposed and never when it is paid, so an agreed contract cannot get stuck.
 * The minimum does not apply: a small tip or phase is normal.
 *
 * @since 2.1.1
 *
 * @param float  $total   What the buyer would pay, tax included.
 * @param string $context 'tip', 'proposal', 'milestone' or 'extension'.
 * @param string $currency Currency it is paid in; empty is the store's.
 * @return \WP_Error|null Refusal, or null when acceptable.
 */
function wpss_check_proposed_amount( float $total, string $context, string $currency = '' ): ?\WP_Error {
	$currency = '' !== $currency ? $currency : wpss_get_currency();

	$too_large = wpss_check_amount_fits( $total );
	if ( $too_large ) {
		return $too_large;
	}

	if ( wpss_amount_to_minor_units( $total, $currency ) < 1 ) {
		/* translators: %s: currency code, e.g. JPY */
		return new \WP_Error( 'wpss_amount_too_small', sprintf( __( 'This amount is too small to be paid in %s.', 'wp-sell-services' ), $currency ), array( 'status' => 400 ) );
	}

	// 0 is no limit, and the default. The maximum is in the store's currency, so it says nothing about an older order sold in another one.
	$max   = wpss_get_currency() === $currency ? (float) get_option( 'wpss_max_order_amount', 0 ) : 0.0;
	$error = $max > 0 && wpss_amount_to_minor_units( $total ) > wpss_amount_to_minor_units( $max )
		? new \WP_Error(
			'wpss_above_maximum',
			/* translators: %s: formatted maximum amount */
			sprintf( __( 'One payment can be at most %s on this site, tax included.', 'wp-sell-services' ), wpss_format_price( $max ) ),
			array( 'status' => 400 )
		)
		: null;

	/** This filter is documented in wpss_check_order_limits(). */
	return apply_filters( 'wpss_check_order_limits', $error, $total, $context );
}

/**
 * Whether tips carry tax (Settings > Tax > Tax tips, off by default).
 *
 * @since 1.9.1
 *
 * @return bool
 */
function wpss_tips_are_taxed(): bool {
	return wpss_tax_settings()['tips'];
}


/**
 * A buyer request's budget as catalog price HTML, one rule for every reader.
 *
 * Minimum and maximum differing is a range; one amount alone, or both equal, is
 * a fixed price (a fixed budget is stored in the minimum); a maximum alone reads
 * "Up to". The Negotiable fallback is the caller's, since a list row and a
 * detail page word the empty case differently.
 *
 * @since 1.9.3
 *
 * @param float $min Stored minimum, 0 when unset.
 * @param float $max Stored maximum, 0 when unset.
 * @return string Price HTML, or '' when neither is set.
 */
function wpss_request_budget_html( float $min, float $max ): string {
	if ( $min > 0 && $max > 0 && $min !== $max ) {
		return wpss_catalog_price_html( $min, 'request-budget' ) . ' - ' . wpss_catalog_price_html( $max, 'request-budget' );
	}

	if ( $min > 0 ) {
		return wpss_catalog_price_html( $min, 'request-budget' );
	}

	if ( $max > 0 ) {
		/* translators: %s: maximum budget, as price HTML. */
		return sprintf( __( 'Up to %s', 'wp-sell-services' ), wpss_catalog_price_html( $max, 'request-budget' ) );
	}

	return '';
}
