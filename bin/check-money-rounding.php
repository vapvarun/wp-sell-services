<?php // phpcs:ignoreFile -- CLI gate, not shipped plugin code.
/**
 * check-money-rounding.php - money is rounded once, where it is created, and nowhere else.
 *
 * Rule (owner, 2026-12-16; ~/.claude/workflows/wbcom-tax-standard.md; ported from buddynext-pro bin/check-money-rounding.php): an amount is
 * rounded to its currency's precision at the moment it is created (a price times a rate, a
 * coupon, a proration, a refund's tax share, a points conversion, an amount arriving from
 * outside). After that it is only added and subtracted, compared in minor units, and shown
 * through the money formatter, which never changes its value.
 *
 *   MR1  number_format(), number_format_i18n() with a decimals argument, or a printf-style
 *        "%.2f" format, anywhere in src/ or templates/. Showing money goes through
 *        wpss_format_price(); a CSV or API figure is number_format() to the currency's own decimals
 *        (wpss_get_currency_decimals(), or a $dec / $decimals holding it), which is not flagged.
 *   MR2  round(), floor(), ceil() or intdiv() in a money file: a gateway, integration, money,
 *        tax, order, earnings or commission file (see scan()), or any file that uses the money
 *        helpers. A new amount is rounded once, where it is created, to its currency's own decimals:
 *        round( $x, wpss_get_currency_decimals( $c ) ) (or a $dec / $decimals holding it) is
 *        allowed only in a function listed in CREATION_SITES below; round( $x, 2 ), round( $x ),
 *        floor() and ceil() on money are always flagged.
 *
 *   MR3  In a money file, a comparison (<, >, <=, >=, ==, !=, ===, !==) of two amounts, where a
 *        side names money (amount, price, total, refund, paid, tax, discount, subtotal,
 *        remaining, cumulative, charge, gross, balance) and neither side is a number literal
 *        or already in minor units (to_minor_units, a *_m / *_minor / *_cents variable).
 *        Compare amounts with wpss_amounts_match(), or in minor units.
 *        A sign check against 0 is not flagged: a stored amount is exact, so its sign is too.
 *
 * Allowed only inside the named creation and formatting helpers (ALLOWED below), or on code
 * that is not money, marked with a `not-money: <reason>` comment on the line of the call or
 * the line above it (a percentage, a day count, a page count, a tax rate).
 *
 * Reads PHP with the tokenizer, so a call split over several lines is still one call, and a
 * method call such as $q->round() is not mistaken for round().
 *
 * Usage:  php bin/check-money-rounding.php [plugin-dir]
 * Exit:   0 clean, 1 findings, 2 usage error.
 */

/*
 * Where round( $x, <currency decimals> ) is allowed: the places an amount is created, and nowhere else (BN QA's
 * condition for the WPSS deviation, 2026-12-17). Keyed by function, so line moves do not churn it. Adding one is a
 * review point: a sum or a difference of amounts that already exist is added in minor units instead.
 */
const CREATION_SITES = array(
	// An amount created: a price times a quantity, a percentage share, a commission split, tax met at checkout.
	'CheckoutIntentService::price_service_line',
	'CheckoutIntentService::price_sub_order',
	'wpss_price_addons',
	'wpss_sanitize_package_express',   // An express price typed by a vendor.
	'wpss_order_tax_meta',
	'wpss_get_reorder_plan',           // A reorder's price, worked out from the old order's unit price.
	'CommissionService::net_locked_breakdown', // The split scaled by the share kept.
	'TippingService::credit_tip_on_payment_complete', // The owner's tip rate applied to the tip.
	'OrderWorkflowManager::reverse_order_earnings',   // The fee share a partial refund reverses.
	'RepairCommand::stripe_tax',       // An amount arriving from Stripe.
	'RepairCommand::repair_order',     // A double-taxed order re-split at its locked rate.
	'SubscriptionManager::enforce_plan_override_fee', // Pro: the plan's rate applied on the fee seam.
	'EDDOrderProvider::get_package_price', // Pro: a package price read for EDD.
	'WCOrderProvider::get_sellable_items', // Pro: amounts arriving from WooCommerce.
	'WCOrderProvider::handle_order_refunded',
	'WCOrderProvider::handle_order_processed',
	// A report or wire figure made once from the database: a SQL SUM of products, cut to the currency at the edge.
	'OrderRepository::get_revenue',
	'wpss_rest_money',
	'TippingController::get_vendor_tips_total',
	'VendorAnalyticsController::vendor_overview',
	'VendorAnalyticsController::vendor_revenue',
	// Demo data, created by the seeder.
	'MarketplaceSeeder::seed_wallet_ledger',
	'MarketplaceSeeder::seed_withdrawals',
);

const ALLOWED = array(
	'wpss_amount_to_minor_units',   // A major-unit amount to integer minor units: the one conversion.
	'wpss_amount_from_minor_units', // Integer minor units back to a major-unit amount.
	'wpss_amounts_match',           // Compares two amounts in minor units.
	'wpss_money_step_minor',        // The currency's chargeable step (10 fils for KWD).
	'wpss_percent_of_minor',        // A share of an amount, created once, half up.
	'wpss_tax_split_minor',         // Net, tax and gross in minor units, half up.
	'wpss_tax_component_split',     // Each tax's part, exact over the parts.
	'wpss_tax_quote',               // The one tax quote.
	'wpss_refund_tax_share',        // A refund's share of the tax.
	'wpss_format_price',            // Member-facing money: "$19.50".
	'wpss_format_currency',         // The formatter's figure.
	'CommissionService::compute_breakdown', // The one commission split.
);

$dir = rtrim( $argv[1] ?? '.', '/' );
if ( ! is_dir( "$dir/src" ) ) {
	fwrite( STDERR, "check-money-rounding: no src/ under $dir\n" );
	exit( 2 );
}

$findings = array();
$scanned  = 0;
foreach ( array( 'src', 'templates' ) as $root ) {
	if ( ! is_dir( "$dir/$root" ) ) {
		continue;
	}
	$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$dir/$root", FilesystemIterator::SKIP_DOTS ) );
	foreach ( $files as $file ) {
		if ( 'php' !== $file->getExtension() ) {
			continue;
		}
		$rel = substr( $file->getPathname(), strlen( $dir ) + 1 );
		++$scanned;
		foreach ( scan( (string) file_get_contents( $file->getPathname() ), $rel ) as $finding ) {
			$findings[] = $finding;
		}
	}
}

if ( 0 === $scanned ) {
	fwrite( STDERR, "check-money-rounding: no PHP file scanned under $dir\n" );
	exit( 2 );
}

if ( $findings ) {
	echo "Money rounding outside the creation helpers (" . count( $findings ) . "):\n";
	foreach ( $findings as $f ) {
		echo "  $f\n";
	}
	echo "Round a new amount once, through minor units (wpss_amount_to_minor_units(); wpss_tax_quote() for tax),\n";
	echo "compare with wpss_amounts_match() or in minor units, show with wpss_format_price(), and write a CSV or API\n";
	echo "figure with number_format( \$amount, wpss_get_currency_decimals( \$currency ), '.', '' ).\n";
	echo "Code that is not money: add a `not-money: <reason>` comment on the line or the line above.\n";
	exit( 1 );
}

echo "Money rounding: only in the creation helpers ($scanned files).\n";
exit( 0 );

/**
 * Findings in one file.
 *
 * @param string $src PHP source.
 * @param string $rel Path relative to the plugin, for the report and the money-file test.
 * @return string[]
 */
function scan( string $src, string $rel ): array {
	$money_file = 1 === preg_match( '#^src/(Integrations/|functions/(money|tax)\.php|Services/(Commission|Earnings|Order|Refund|Tipping|Milestone|Wallet|PendingRefund|Payout|Invoice|TaxReport))|^src/(PayPalPayouts|StripeConnect|VendorSubscriptions|TieredCommission|Wallet)/#', $rel )
		|| 1 === preg_match( '/\bwpss_(amount_to_minor_units|format_price|tax_quote|refund_tax_share|percent_of_minor)\s*\(|CommissionService::/', $src );

	$tokens  = token_get_all( $src );
	$marked  = array();
	$out     = array();
	$class   = '';
	$method  = '';
	$depth   = 0;
	$m_depth = -1;
	$pending = '';
	$count   = count( $tokens );

	foreach ( $tokens as $t ) {
		if ( is_array( $t ) && T_COMMENT === $t[0] && false !== strpos( $t[1], 'not-money:' ) ) {
			$marked[ $t[2] ] = true;
		}
	}

	for ( $i = 0; $i < $count; $i++ ) {
		$t = $tokens[ $i ];

		if ( is_string( $t ) && ( '<' === $t || '>' === $t ) ) {
			if ( $money_file && money_comparison( $tokens, $i ) ) {
				$line = line_of( $tokens, $i );
				$where = '' !== $method ? ( '' !== $class ? "$class::$method" : $method ) : '';
				if ( ! in_array( $where, ALLOWED, true ) && ! isset( $marked[ $line ] ) && ! isset( $marked[ $line - 1 ] ) ) {
					$out[] = sprintf( '%s:%d  MR3 compare  %s%s', $rel, $line, $t, '' !== $where ? "  in $where()" : '' );
				}
			}
			continue;
		}
		if ( is_string( $t ) ) {
			if ( '{' === $t ) {
				++$depth;
				if ( '' !== $pending ) {
					$method  = $pending;
					$m_depth = $depth;
					$pending = '';
				}
			} elseif ( '}' === $t ) {
				if ( $depth === $m_depth ) {
					$method  = '';
					$m_depth = -1;
				}
				--$depth;
			} elseif ( ';' === $t && '' !== $pending ) {
				$pending = ''; // Abstract or interface method: no body.
			}
			continue;
		}

		if ( T_CURLY_OPEN === $t[0] || T_DOLLAR_OPEN_CURLY_BRACES === $t[0] ) {
			++$depth;
			continue;
		}

		if ( in_array( $t[0], array( T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM ), true ) ) {
			$next = next_token( $tokens, $i );
			if ( null !== $next && is_array( $tokens[ $next ] ) && T_STRING === $tokens[ $next ][0] ) {
				$class = $tokens[ $next ][1];
			}
			continue;
		}

		if ( T_FUNCTION === $t[0] && '' === $method ) {
			$next = next_token( $tokens, $i );
			if ( null !== $next && is_array( $tokens[ $next ] ) && T_STRING === $tokens[ $next ][0] ) {
				$pending = $tokens[ $next ][1];
			}
			continue;
		}

		$rule = rule_for( $tokens, $i, $money_file );
		if ( '' === $rule && $money_file && is_comparison( $t ) && money_comparison( $tokens, $i ) ) {
			$rule = 'MR3 compare';
		}
		if ( '' === $rule ) {
			continue;
		}

		$where = '' !== $method ? ( '' !== $class ? "$class::$method" : $method ) : '';
		if ( in_array( $where, ALLOWED, true ) ) {
			continue;
		}
		if ( 'MR2 creation' === $rule ) {
			// A round to the currency's decimals is allowed only where an amount is created: listed, so a reviewer sees
			// the list grow in the diff and can refuse one that rounds a sum.
			if ( in_array( '' !== $where ? $where : $rel, CREATION_SITES, true ) ) {
				continue;
			}
			$rule = 'MR2 round( currency decimals ) outside CREATION_SITES';
		}
		$line = $t[2];
		if ( isset( $marked[ $line ] ) || isset( $marked[ $line - 1 ] ) ) {
			continue;
		}
		$out[] = sprintf( '%s:%d  %s  %s%s', $rel, $line, $rule, trim( is_array( $t ) ? $t[1] : $t ), '' !== $where ? "  in $where()" : '' );
	}

	return $out;
}

/**
 * The rule a token breaks, or ''.
 *
 * @param array $tokens     All tokens.
 * @param int   $i          Index of the token.
 * @param bool  $money_file Whether MR2 applies to this file.
 * @return string
 */
function rule_for( array $tokens, int $i, bool $money_file ): string {
	$t = $tokens[ $i ];

	if ( T_CONSTANT_ENCAPSED_STRING === $t[0] ) {
		return 1 === preg_match( '/%(\d+\$)?[-+ 0\']*\d*\.\d+[fF]/', $t[1] ) ? 'MR1 printf format' : '';
	}

	$name = '';
	if ( T_STRING === $t[0] ) {
		$name = strtolower( $t[1] );
	} elseif ( defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $t[0] ) {
		$name = strtolower( ltrim( $t[1], '\\' ) );
	}
	if ( '' === $name ) {
		return '';
	}

	$next = next_token( $tokens, $i );
	if ( null === $next || '(' !== $tokens[ $next ] ) {
		return '';
	}
	$prev = prev_token( $tokens, $i );
	if ( null !== $prev && is_array( $tokens[ $prev ] ) && in_array( $tokens[ $prev ][0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST ), true ) ) {
		return ''; // A method, a declaration or a constant, not the global function.
	}

	if ( 'number_format' === $name || 'number_format_i18n' === $name ) {
		if ( 'number_format_i18n' === $name && ! has_second_argument( $tokens, $next ) ) {
			return '';
		}
		// To the currency's own decimals is the wire form of an amount already exact (CSV, a gateway's amount):
		// it shows the value, it does not change it. A fixed count (2) is what breaks KWD and JPY.
		return 1 === preg_match( '/wpss_get_currency_decimals|\$\w*dec(imals)?\b/', argument_text( $tokens, $next, 2 ) ) ? '' : 'MR1';
	}
	if ( $money_file && in_array( $name, array( 'round', 'floor', 'ceil', 'intdiv' ), true ) ) {
		// round() to the currency's own decimals is the one rounding an amount gets where it is created (a price
		// times a quantity, a share): the same value as the minor-unit round trip. A fixed count is the bug.
		return 'round' === $name && 1 === preg_match( '/wpss_get_currency_decimals|\$\w*dec(imals)?\b/', argument_text( $tokens, $next, 2 ) ) ? 'MR2 creation' : 'MR2';
	}
	return '';
}

/**
 * Whether the call whose "(" is at $open has more than one argument.
 *
 * @param array $tokens All tokens.
 * @param int   $open   Index of the opening parenthesis.
 * @return bool
 */
function has_second_argument( array $tokens, int $open ): bool {
	$depth = 0;
	$count = count( $tokens );
	for ( $j = $open; $j < $count; $j++ ) {
		$tok = $tokens[ $j ];
		if ( '(' === $tok || '[' === $tok || '{' === $tok ) {
			++$depth;
		} elseif ( ')' === $tok || ']' === $tok || '}' === $tok ) {
			--$depth;
			if ( 0 === $depth ) {
				return false;
			}
		} elseif ( ',' === $tok && 1 === $depth ) {
			return true;
		}
	}
	return false;
}

/**
 * The source text of argument $n (1-based) of the call whose "(" is at $open.
 *
 * @param array $tokens All tokens.
 * @param int   $open   Index of the opening parenthesis.
 * @param int   $n      Argument number.
 * @return string
 */
function argument_text( array $tokens, int $open, int $n ): string {
	$depth = 0;
	$arg   = 1;
	$text  = '';
	$count = count( $tokens );
	for ( $j = $open; $j < $count; $j++ ) {
		$tok = $tokens[ $j ];
		if ( '(' === $tok || '[' === $tok || '{' === $tok ) {
			++$depth;
			if ( 1 === $depth ) {
				continue;
			}
		} elseif ( ')' === $tok || ']' === $tok || '}' === $tok ) {
			--$depth;
			if ( 0 === $depth ) {
				break;
			}
		} elseif ( ',' === $tok && 1 === $depth ) {
			++$arg;
			continue;
		}
		if ( $arg === $n ) {
			$text .= is_array( $tok ) ? $tok[1] : $tok;
		}
	}
	return $text;
}

/**
 * Index of the next token that is not whitespace or a comment.
 *
 * @param array $tokens All tokens.
 * @param int   $i      Start index.
 * @return int|null
 */
function next_token( array $tokens, int $i ): ?int {
	$count = count( $tokens );
	for ( $j = $i + 1; $j < $count; $j++ ) {
		if ( ! is_array( $tokens[ $j ] ) || ! in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			return $j;
		}
	}
	return null;
}

/**
 * Index of the previous token that is not whitespace or a comment.
 *
 * @param array $tokens All tokens.
 * @param int   $i      Start index.
 * @return int|null
 */
function prev_token( array $tokens, int $i ): ?int {
	for ( $j = $i - 1; $j >= 0; $j-- ) {
		if ( ! is_array( $tokens[ $j ] ) || ! in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			return $j;
		}
	}
	return null;
}

/**
 * Whether a token is a comparison operator (the array-token ones; < and > are plain strings).
 *
 * @param mixed $t Token.
 * @return bool
 */
function is_comparison( $t ): bool {
	return is_array( $t ) && in_array( $t[0], array( T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_IS_EQUAL, T_IS_NOT_EQUAL, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL ), true );
}

/**
 * The line a token sits on (plain-string tokens carry none: take the nearest array token before it).
 *
 * @param array $tokens All tokens.
 * @param int   $i      Index.
 * @return int
 */
function line_of( array $tokens, int $i ): int {
	for ( $j = $i; $j >= 0; $j-- ) {
		if ( is_array( $tokens[ $j ] ) ) {
			return $tokens[ $j ][2] + substr_count( $tokens[ $j ][1], "\n" );
		}
	}
	return 0;
}

/**
 * Whether the comparison at $i compares two amounts outside minor units.
 *
 * @param array $tokens All tokens.
 * @param int   $i      Index of the operator.
 * @return bool
 */
function money_comparison( array $tokens, int $i ): bool {
	$left  = operand( $tokens, $i, -1 );
	$right = operand( $tokens, $i, 1 );
	if ( '' === $left || '' === $right ) {
		return false;
	}
	foreach ( array( $left, $right ) as $side ) {
		if ( 1 === preg_match( '/^[-+(\s]*(\(\s*(float|int)\s*\)\s*)?[0-9.]+[\s)]*$/', $side ) ) {
			return false; // A sign check or a literal threshold.
		}
		if ( 1 === preg_match( '/^\s*([\'"]).*\1\s*$/', $side ) ) {
			return false; // A string literal: a status or a code, not an amount.
		}
		if ( 1 === preg_match( '/^\s*[A-Za-z0-9_\\\\]+::[A-Z][A-Z0-9_]*\s*$/', $side ) ) {
			return false; // A class constant: a status, not an amount.
		}
		if ( 1 === preg_match( '/to_minor_units|_minor\b|_m\b|_cents\b|minor_unit_multiplier|unit_amount|\bcount\b|_count\b|count\s*\(|_pages?\b|per_page|_cap\b|limit|points|currency|array\s*\(|strtotime|time\s*\(|_ts\b|_days?\b|_id\b|\bnull\b|\btrue\b|\bfalse\b/i', $side ) ) {
			return false; // Minor units already, or not an amount at all.
		}
	}
	$money = '/(amount|price|total|refund|paid|tax\b|discount|subtotal|remaining|cumulative|charge|gross|balance)/i';
	return 1 === preg_match( $money, $left ) || 1 === preg_match( $money, $right );
}

/**
 * Source text of one operand next to a comparison, up to the nearest boundary at the same depth.
 *
 * @param array $tokens All tokens.
 * @param int   $i      Index of the operator.
 * @param int   $dir    -1 for the left operand, 1 for the right.
 * @return string
 */
function operand( array $tokens, int $i, int $dir ): string {
	$stop  = array( ';', ',', '?', ':', '=', '{', '}' );
	$stopt = array( T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR, T_RETURN, T_DOUBLE_ARROW, T_COALESCE, T_PLUS_EQUAL, T_MINUS_EQUAL, T_ECHO, T_IF, T_ELSEIF, T_WHILE );
	$depth = 0;
	$text  = '';
	$count = count( $tokens );
	for ( $j = $i + $dir; $j >= 0 && $j < $count; $j += $dir ) {
		$tok = $tokens[ $j ];
		if ( is_array( $tok ) && ( T_COMMENT === $tok[0] || T_DOC_COMMENT === $tok[0] ) ) {
			continue; // A translators comment between the operator and its operand is not part of it.
		}
		$str = is_array( $tok ) ? $tok[1] : $tok;
		if ( is_string( $tok ) ) {
			$open  = 1 === $dir ? array( '(', '[' ) : array( ')', ']' );
			$close = 1 === $dir ? array( ')', ']' ) : array( '(', '[' );
			if ( in_array( $tok, $open, true ) ) {
				++$depth;
			} elseif ( in_array( $tok, $close, true ) ) {
				if ( 0 === $depth ) {
					break;
				}
				--$depth;
			} elseif ( 0 === $depth && ( in_array( $tok, $stop, true ) || is_comparison_char( $tok ) ) ) {
				break;
			}
		} elseif ( 0 === $depth && ( in_array( $tok[0], $stopt, true ) || is_comparison( $tok ) ) ) {
			break;
		}
		$text = 1 === $dir ? $text . $str : $str . $text;
	}
	return trim( $text );
}

/**
 * Whether a plain-string token is < or >.
 *
 * @param string $tok Token.
 * @return bool
 */
function is_comparison_char( string $tok ): bool {
	return '<' === $tok || '>' === $tok;
}
