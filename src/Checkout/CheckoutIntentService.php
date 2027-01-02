<?php
/**
 * Checkout Intent Service — the single, gateway-agnostic place that decides
 * WHAT to charge (resolve) and turns a successful charge into order(s) (settle).
 *
 * Every gateway (Stripe, PayPal, Razorpay, and any future one) routes through
 * this. A gateway no longer re-implements single / multi-cart / pay-order
 * pricing or order creation — it calls resolve() to get an authoritative amount,
 * charges it with its own create_payment(), then calls settle() on success.
 *
 * @package WPSellServices\Checkout
 * @since   1.3.0
 */

declare(strict_types=1);

namespace WPSellServices\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves and settles gateway-agnostic checkout intents.
 *
 * @since 1.3.0
 */
class CheckoutIntentService {

	/**
	 * Error code for a verified charge started by another member.
	 *
	 * A charge with this refusal is never refunded by the member who tried to
	 * confirm it: it is not theirs to give back.
	 *
	 * @since 1.9.4
	 */
	public const PAYMENT_NOT_YOURS = 'wpss_payment_not_yours';

	/**
	 * Resolve the current checkout request into an authoritative CheckoutIntent.
	 *
	 * Pricing is ALWAYS computed server-side (live post meta / stored order /
	 * server cart) — the client-supplied amount is never trusted. Priority:
	 * pay an existing order → multi-item cart → single service+package.
	 *
	 * @since 1.3.0
	 *
	 * @param array<string,mixed> $request Sanitized request data ($_POST-shaped).
	 * @param int                 $buyer_id Buyer user ID (defaults to current user).
	 * @return CheckoutIntent|\WP_Error
	 */
	public function resolve( array $request, int $buyer_id = 0 ) {
		$buyer_id = $buyer_id > 0 ? $buyer_id : get_current_user_id();

		if ( $buyer_id <= 0 ) {
			return new \WP_Error( 'wpss_not_logged_in', __( 'Please sign in to continue.', 'wp-sell-services' ) );
		}

		$pay_order_id = absint( $request['pay_order'] ?? 0 );
		if ( $pay_order_id ) {
			return $this->resolve_order( $pay_order_id, $buyer_id );
		}

		// New purchases only: paying an order already placed (above) is an
		// existing obligation and stays open to a member whose standing changed.
		$standing = wpss_account_status_block( $buyer_id );
		if ( $standing ) {
			return $standing;
		}

		$intent = ! empty( $request['is_multi_checkout'] ) ? $this->resolve_cart( $buyer_id ) : $this->resolve_single( $request, $buyer_id );

		// The page showed one total and the server now prices another (the address changed, the owner changed a
		// rate): the buyer sees the new total before anything is charged, never after.
		$shown = $request['expected_total'] ?? null;
		if ( ! is_wp_error( $intent ) && null !== $shown && wpss_amount_to_minor_units( (float) $shown, $intent->currency ) !== wpss_amount_to_minor_units( $intent->amount, $intent->currency ) ) {
			return new \WP_Error(
				'wpss_price_changed',
				/* translators: %s: the new total */
				sprintf( __( 'The total is now %s. Please check it and pay again.', 'wp-sell-services' ), wp_strip_all_tags( wpss_format_price( $intent->amount, $intent->currency ) ) ),
				array(
					'status' => 409,
					'total'  => $intent->amount,
				)
			);
		}

		return $intent;
	}

	/**
	 * Resolve a "pay an existing order" intent (proposal / milestone / tip / …).
	 *
	 * @since 1.3.0
	 *
	 * @param int $order_id Order ID.
	 * @param int $buyer_id Buyer ID.
	 * @return CheckoutIntent|\WP_Error
	 */
	private function resolve_order( int $order_id, int $buyer_id ) {
		$order = wpss_get_order( $order_id );

		if ( ! $order || (int) $order->customer_id !== $buyer_id ) {
			return new \WP_Error( 'wpss_invalid_order', __( 'Invalid order.', 'wp-sell-services' ) );
		}

		// A locked phase keeps its own documented code.
		if ( wpss_is_order_phase_locked( $order ) ) {
			return new \WP_Error( 'wpss_phase_locked', __( 'This phase is locked. Pay the previous phase first.', 'wp-sell-services' ) );
		}

		$refusal = wpss_get_order_payment_refusal( $order );
		if ( '' !== $refusal ) {
			if ( 'pending_payment' === $order->status ) {
				$code = 'wpss_order_on_hold';
			} else {
				$code = in_array( $order->status, array( 'cancelled', 'refunded' ), true ) ? 'wpss_order_closed' : 'wpss_already_paid';
			}
			return new \WP_Error( $code, $refusal );
		}

		$amount = (float) $order->total;
		if ( $amount <= 0 ) {
			return new \WP_Error( 'wpss_invalid_amount', __( 'Invalid amount.', 'wp-sell-services' ) );
		}

		return CheckoutIntent::order(
			$order_id,
			$amount,
			$order->currency ?: wpss_get_currency(),
			$buyer_id,
			array(
				'order_id'    => $order_id,
				'vendor_id'   => (int) $order->vendor_id,
				'service_id'  => (int) $order->service_id,
				'customer_id' => $buyer_id,
				/* translators: %d: order ID */
				'description' => wp_strip_all_tags( wpss_get_order_title( $order ) ) ?: sprintf( __( 'Order #%d', 'wp-sell-services' ), $order_id ),
			)
		);
	}

	/**
	 * Resolve a multi-item cart intent, pricing the total from the SERVER cart.
	 *
	 * Each line is priced and taxed exactly as create_order() will price and tax
	 * its order row, and the priced numbers travel on the intent so settle_cart()
	 * writes the rows from them. A two-item cart was charged untaxed while every
	 * row it produced stored a taxed total (Basecamp 10264284228).
	 *
	 * @since 1.3.0
	 *
	 * @param int $buyer_id Buyer ID.
	 * @return CheckoutIntent|\WP_Error
	 */
	private function resolve_cart( int $buyer_id ) {
		$cart = wpss_get_user_cart( (int) $buyer_id );

		if ( empty( $cart ) ) {
			return new \WP_Error( 'wpss_empty_cart', __( 'Your cart is empty.', 'wp-sell-services' ) );
		}

		$lines   = array();
		$vendors = array();
		$totals  = array(
			'subtotal'     => 0.0,
			'addons_total' => 0.0,
			'tax'          => 0.0,
			'total'        => 0.0,
		);

		foreach ( $cart as $key => $item ) {
			$service_id = (int) ( $item['service_id'] ?? 0 );
			if ( ! $service_id ) {
				continue;
			}

			$line = self::price_service_line( $service_id, (int) ( $item['package_id'] ?? 0 ), max( 1, (int) ( $item['quantity'] ?? 1 ) ), $item['addons'] ?? array(), $buyer_id );

			// A line whose package or required add-on no longer resolves stops
			// the checkout with the reason, rather than dropping out of the
			// total while the buyer still sees it.
			if ( is_wp_error( $line ) ) {
				return $line;
			}

			$vendors[ (int) $line['vendor_id'] ] = true;

			foreach ( $totals as $k => $v ) {
				$totals[ $k ] = $v + $line[ $k ];
			}

			// The priced line wins over what the cart stored (its old add-on prices).
			$lines[ $key ] = $line + $item;
		}

		if ( $totals['total'] <= 0 ) {
			return new \WP_Error( 'wpss_invalid_amount', __( 'Invalid amount.', 'wp-sell-services' ) );
		}

		// A rail that splits at charge time (Pro's Stripe Connect) needs ONE
		// vendor on the intent. A cart from a single vendor carries vendor_id
		// like a single purchase does; a cart spanning vendors carries the
		// list, and the rail keeps the whole charge on the platform - the
		// wallet settles each vendor on completion as it always has.
		$vendor_ids = array_keys( $vendors );
		$metadata   = array(
			'is_multi_checkout' => 1,
			'customer_id'       => $buyer_id,
			'description'       => __( 'Multi-service cart checkout', 'wp-sell-services' ),
		);
		if ( 1 === count( $vendor_ids ) ) {
			$metadata['vendor_id'] = $vendor_ids[0];
		} else {
			$metadata['vendor_ids'] = implode( ',', $vendor_ids );
		}

		$intent = CheckoutIntent::cart(
			$lines,
			$totals['total'],
			wpss_get_currency(),
			$buyer_id,
			$metadata
		);

		$intent->addons_total = $totals['addons_total'];
		$intent->taxable_base = $totals['subtotal'] + $totals['addons_total'];
		$intent->tax          = $totals['tax'];

		// Per line, as the rows are written: a commission rule or a flat fee can differ by service.
		if ( 1 === count( $vendor_ids ) ) {
			$intent->vendor_earnings = array_sum( array_map( array( self::class, 'line_vendor_earnings' ), $lines ) );
		}

		return $this->check_order_limits( $totals['total'] ) ?? $intent;
	}

	/**
	 * Enforce the owner's minimum / maximum order amount.
	 *
	 * Both are standalone options from Settings > General. 0 means no limit on
	 * that side. Applies to new purchases only - paying a phase of an existing
	 * order is a partial amount the limits were never meant to cover.
	 *
	 * @since 1.7.1
	 *
	 * @param float $total Checkout total, tax included.
	 * @return \WP_Error|null Error when outside the range, null when fine.
	 */
	private function check_order_limits( float $total ): ?\WP_Error {
		// The rule itself lives in wpss_check_order_limits() so the Offline rail,
		// which never routes through resolve(), can apply the same one.
		return wpss_check_order_limits( $total, 'intent' );
	}

	/**
	 * Price one service line from ids alone: package, quantity, add-ons, tax.
	 *
	 * THE line pricer. Checkout, the cart, the app's payment intent, the order
	 * modal quote and the admin manual order all price through here, so a
	 * buyer is charged the same on every surface. Nothing a request says about
	 * money is read - only which package, how many, and which add-ons.
	 *
	 * @since 1.8.0
	 *
	 * @param int   $service_id  Service post ID.
	 * @param int   $package_ref Stable package id, or legacy index.
	 * @param int   $quantity    How many of the package.
	 * @param mixed $selection   Add-on selection (see wpss_normalize_addon_selection()).
	 * @param int   $buyer_id    Who is buying; their billing address picks the tax. 0 = the current user. A webhook has
	 *                           no current user, so the settle path passes the buyer or it would price another tax.
	 * @return array<string, mixed>|\WP_Error Line: service_id, vendor_id, package_id (index), package, quantity,
	 *                                        subtotal, addons, addons_total, delivery_days_extra, tax, tax_rate,
	 *                                        net, tax_included, total.
	 */
	public static function price_service_line( int $service_id, int $package_ref, int $quantity, $selection, int $buyer_id = 0 ) {
		// Paused: the page stays up but no new order is taken. The service page
		// only hid its button, so /service-checkout/{id}/ still sold a paused
		// service (Basecamp 10337190248, order 6962). Every purchase path prices
		// through here - checkout, cart, REST cart and quote, the gateways - so
		// the refusal is here once, and it is the shared rule (deleted,
		// unpublished, paused, seller on vacation), not a copy of part of it.
		$unavailable = wpss_service_unavailable_reason( $service_id );

		if ( '' !== $unavailable ) {
			return new \WP_Error( 'paused' === wpss_get_service_status( $service_id ) ? 'wpss_service_paused' : 'wpss_service_unavailable', $unavailable, array( 'status' => 409 ) );
		}

		$resolved = wpss_resolve_service_package( $service_id, $package_ref );

		// A service sold without packages is bought at its starting price.
		if ( null === $resolved && ! wpss_get_service_packages( $service_id ) ) {
			$resolved = array(
				'package' => array( 'price' => (float) get_post_meta( $service_id, '_wpss_starting_price', true ) ),
				'index'   => 0,
			);
		}

		if ( null === $resolved ) {
			return new \WP_Error( 'wpss_invalid_package', __( 'Invalid package.', 'wp-sell-services' ), array( 'status' => 404 ) );
		}

		// The owner's per-service ceiling (filter, default 1) is enforced here, so cart, checkout, REST and
		// every gateway agree with the quantity box the service page draws.
		$max_quantity = max( 1, (int) apply_filters( 'wpss_max_order_quantity', 1, $service_id ) );
		$quantity     = min( max( 1, $quantity ), $max_quantity );
		$subtotal     = round( (float) ( $resolved['package']['price'] ?? 0 ) * $quantity, wpss_get_currency_decimals() );
		$addons       = wpss_price_addons( $service_id, $selection, $subtotal, $resolved['package'] );

		if ( is_wp_error( $addons ) ) {
			return $addons;
		}

		// Before tax: a huge price overflows the whole-number arithmetic there and comes out small.
		$too_large = wpss_check_amount_fits( $subtotal + (float) $addons['addons_total'] );
		if ( $too_large ) {
			return $too_large;
		}

		$vendor_id = (int) get_post_field( 'post_author', $service_id );
		$line      = self::price_line( $service_id, $subtotal, (float) $addons['addons_total'], $vendor_id, $buyer_id );

		return array(
			'service_id'          => $service_id,
			'vendor_id'           => $vendor_id,
			'package_id'          => (int) $resolved['index'],
			'package'             => $resolved['package'],
			'quantity'            => $quantity,
			'addons'              => $addons['addons'],
			'delivery_days_extra' => (int) $addons['delivery_days_extra'],
			'delivery_days'       => wpss_line_delivery_days( $resolved['package'], $addons['addons'] ),
		) + $line;
	}

	/**
	 * The vendor's earnings create_order() will store for a priced line, in the currency's smallest unit.
	 *
	 * @since 2.1.1
	 *
	 * @param array<string, mixed> $line A price_service_line() line.
	 * @return int
	 */
	private static function line_vendor_earnings( array $line ): int {
		$breakdown = \WPSellServices\Services\CommissionService::compute_breakdown(
			(float) $line['net'],
			(object) array(
				'id'         => 0,
				'vendor_id'  => (int) $line['vendor_id'],
				'service_id' => (int) $line['service_id'],
			)
		);

		return wpss_amount_to_minor_units( $breakdown['vendor_earnings'], wpss_get_currency() );
	}

	/**
	 * Price one line the way StandaloneOrderProvider::create_order() prices its
	 * row: subtotal plus add-ons is the taxable base, tax through the shared
	 * helper. Every caller (single, cart, and an order created from an
	 * accepted proposal) and the order row are the same arithmetic by
	 * construction - a proposal order used to be inserted untaxed while
	 * catalog checkout charged the configured rate (Basecamp F23).
	 *
	 * @since 1.7.1
	 *
	 * @param int       $service_id   Service ID (0 for a custom request with none).
	 * @param float     $subtotal     Package / proposal price (times quantity).
	 * @param float     $addons_total Add-ons total.
	 * @param int       $vendor_id    Vendor, when the service cannot say (proposals).
	 * @param int       $buyer_id     The buyer, whose billing address picks the rate; 0 is the current user.
	 * @param bool|null $inclusive True when the amounts already include the tax (an exact total), null for the setting.
	 * @return array{subtotal:float,addons_total:float,tax:float,tax_rate:float,total:float,net:float,not_charged:float,tax_included:bool,tax_label:string,tax_components:array<int, array<string, mixed>>,tax_country:string,tax_state:string}
	 */
	public static function price_line( int $service_id, float $subtotal, float $addons_total, int $vendor_id = 0, int $buyer_id = 0, ?bool $inclusive = null ): array {
		$vendor_id = $vendor_id > 0 ? $vendor_id : (int) get_post_field( 'post_author', $service_id );
		$tax       = wpss_calculate_tax( $subtotal + $addons_total, $vendor_id, $service_id, $buyer_id, $inclusive );

		return array(
			'subtotal'       => $subtotal,
			'addons_total'   => $addons_total,
			'tax'            => (float) $tax['amount'],
			'tax_rate'       => (float) $tax['rate'],
			'total'          => (float) $tax['total'],
			'net'            => (float) $tax['net'],
			'not_charged'    => (float) $tax['not_charged'],
			'tax_included'   => (bool) $tax['included'],
			'tax_label'      => (string) $tax['label'],
			'tax_components' => $tax['components'],
			'tax_country'    => $tax['country'],
			'tax_state'      => $tax['state'],
			'tax_exemption'  => $tax['exemption'],
			'tax_number'     => $tax['tax_number'],
			'vat_status'     => $tax['vat_status'],
			'vat_checked_at' => $tax['vat_checked_at'],
		);
	}

	/**
	 * Price a newly proposed tip, phase or extension, or say why it is refused.
	 *
	 * The amount itself is checked first, because a huge one cannot be taxed; then what the buyer would pay.
	 *
	 * @since 2.1.1
	 *
	 * @param string $kind         'milestone', 'extension' or 'tip'.
	 * @param float  $amount       Amount the vendor quoted or the buyer tipped.
	 * @param object $parent_order The order it hangs off.
	 * @return array{subtotal:float,total:float,tax_meta:array<string,mixed>}|\WP_Error
	 */
	public static function price_proposed( string $kind, float $amount, object $parent_order ) {
		$currency = (string) $parent_order->currency;
		$refusal  = wpss_check_proposed_amount( $amount, $kind, $currency );
		if ( $refusal ) {
			return $refusal;
		}

		$priced = self::price_sub_order( $kind, $amount, (int) $parent_order->service_id, (int) $parent_order->vendor_id, $parent_order );

		return wpss_check_proposed_amount( $priced['total'], $kind, $currency ) ?? $priced;
	}

	/**
	 * Price a phase, an extension or a tip on the terms of the order it hangs off.
	 *
	 * A sub-order reuses its parent's frozen tax terms (rate, each tax, inclusive or not, and the place),
	 * so a milestone paid a year later, or after the buyer moved, is taxed the way the contract was
	 * (Wbcom Tax Standard section 13). A parent with no tax stays untaxed, and when its price included tax the
	 * tax inside is not charged on the sub-order either (section 15), a tip excepted. A parent from before 2.1.0
	 * recorded no terms, so its sub-orders are taxed by the current settings, as they always were. A tip
	 * is taxed only when the owner turns on "Tax tips" (off by default: it is often treated as a gift).
	 * The row keeps the quoted amount as `subtotal` and the taxed `total` (what the buyer pays on every
	 * rail), with the terms in `meta`; wpss_order_commission_base() takes the tax out of an inclusive
	 * subtotal, so commission is never taken on tax in either mode.
	 *
	 * @since 1.9.1
	 * @since 2.1.0 Reuses the parent order's frozen tax terms.
	 *
	 * @param string      $kind       'milestone', 'extension' or 'tip'.
	 * @param float       $amount     Amount the vendor quoted or the buyer tipped.
	 * @param int         $service_id Parent order's service ID (0 for a custom request).
	 * @param int         $vendor_id  Parent order's vendor.
	 * @param object|null $parent_order The parent order, whose terms are reused.
	 * @return array{subtotal:float,total:float,tax_meta:array<string,mixed>}
	 */
	public static function price_sub_order( string $kind, float $amount, int $service_id, int $vendor_id, ?object $parent_order = null ): array {
		$terms   = $parent_order ? wpss_get_order_tax( $parent_order ) : array( 'treatment' => '' );
		$taxable = ( 'tip' !== $kind || wpss_tips_are_taxed() ) && 'untaxed' !== $terms['treatment'];

		if ( $taxable && 'taxed' === $terms['treatment'] ) {
			$quote = wpss_tax_quote( $amount, (string) ( $parent_order->currency ?? '' ), array(), $terms['rate'], $terms['entered_gross'] ? null : $terms['included'], $terms['components'] );
			$line  = array(
				'tax'            => $quote['tax'],
				'tax_rate'       => $quote['rate'],
				'total'          => $quote['gross'],
				'tax_included'   => $quote['inclusive'],
				'tax_label'      => $terms['label'],
				'tax_components' => $quote['components'],
				'tax_country'    => $terms['country'],
				'tax_state'      => $terms['state'],
			);
		} elseif ( $taxable ) {
			$line = self::price_line( $service_id, $amount, 0.0, $vendor_id, (int) ( $parent_order->customer_id ?? 0 ) );
		} else {
			// Priced like the order it hangs off: a buyer who owes no tax does not pay the tax inside the price.
			// shortcut: the seller's rate is today's, the order does not store it; freeze it if that rate ever changes mid-project.
			$currency = (string) ( $parent_order->currency ?? '' );
			$tax_free = 'tip' !== $kind && $terms['included'] && ( '' !== $terms['exemption'] || '' !== $terms['country'] );
			$context  = array(
				'vendor_id' => $vendor_id,
				'item_type' => $kind,
				'item_id'   => $service_id,
				'amount'    => $amount,
				'currency'  => $currency,
			);
			$line     = array(
				'tax'            => 0.0,
				'tax_rate'       => 0.0,
				'total'          => $tax_free ? wpss_amount_from_minor_units( wpss_price_without_tax_minor( wpss_amount_to_minor_units( $amount, $currency ), $currency, $context ), $currency ) : $amount,
				'tax_included'   => $tax_free,
				'tax_label'      => '',
				// An exempt or reverse-charged order's phases say why, as the order does.
				'tax_exemption'  => 'untaxed' === $terms['treatment'] ? (string) ( $terms['exemption'] ?? '' ) : '',
				'tax_number'     => 'untaxed' === $terms['treatment'] ? (string) ( $terms['tax_number'] ?? '' ) : '',
				'vat_status'     => 'untaxed' === $terms['treatment'] ? (string) ( $terms['vat_status'] ?? '' ) : '',
				'vat_checked_at' => 'untaxed' === $terms['treatment'] ? (string) ( $terms['vat_checked_at'] ?? '' ) : '',
			);
		}

		return array(
			'subtotal' => $amount,
			// To the order's own minor unit: the column holds 3 places, and every rail charges in minor units.
			'total'    => round( (float) $line['total'], wpss_get_currency_decimals( (string) ( $parent_order->currency ?? '' ) ) ),
			'tax_meta' => wpss_order_tax_meta( (float) $line['tax_rate'], (float) $line['tax'], (bool) $line['tax_included'], (string) $line['tax_label'], $line ),
		);
	}

	/**
	 * Resolve a single service + package (+ add-ons) intent.
	 *
	 * @since 1.3.0
	 *
	 * @param array<string, mixed> $request  Request data.
	 * @param int                  $buyer_id Buyer ID.
	 * @return CheckoutIntent|\WP_Error
	 */
	private function resolve_single( array $request, int $buyer_id ) {
		$service_id = absint( $request['service_id'] ?? 0 );

		$service = get_post( $service_id );
		if ( ! $service || 'wpss_service' !== $service->post_type || 'publish' !== $service->post_status ) {
			return new \WP_Error( 'wpss_invalid_service', __( 'Invalid service.', 'wp-sell-services' ) );
		}

		// Nobody buys from themselves; every rail used to check this on its own
		// (or, on Stripe, not at all).
		if ( (int) $service->post_author === $buyer_id ) {
			return new \WP_Error( 'wpss_own_service', __( 'You cannot purchase your own service.', 'wp-sell-services' ) );
		}

		// Priced from ids alone by the one line pricer: package (stable id or
		// index), quantity, add-ons as the vendor set them, then tax. Charge
		// what the buyer was shown (Basecamp 10254444011) - the template, this
		// intent and the order row all read the same line.
		$selection = self::request_selection( $request );
		$line      = self::price_service_line( $service_id, absint( $request['package_id'] ?? 0 ), max( 1, absint( $request['quantity'] ?? 1 ) ), $selection, $buyer_id );

		if ( is_wp_error( $line ) ) {
			return $line;
		}

		if ( $line['subtotal'] <= 0 ) {
			return new \WP_Error( 'wpss_invalid_amount', __( 'Invalid amount.', 'wp-sell-services' ) );
		}

		$intent = CheckoutIntent::single(
			$service_id,
			(int) $line['package_id'],
			$line['addons'],
			$line['addons_total'],
			$line['total'],
			wpss_get_currency(),
			$buyer_id,
			array(
				'service_id'  => $service_id,
				'package_id'  => (int) $line['package_id'],
				'quantity'    => (int) $line['quantity'],
				'customer_id' => $buyer_id,
				// Every order type names its vendor. Without this only
				// pay-order intents did, so a split rail (Pro Connect) never
				// split a catalog purchase.
				'vendor_id'   => (int) $service->post_author,
				// What the gateway prints on the receipt; gateways never look the product up.
				'description' => wp_strip_all_tags( get_the_title( $service ) ) ?: __( 'Service purchase', 'wp-sell-services' ),
			) + self::selection_metadata( $line['addons'] ),
			$line['subtotal'] + $line['addons_total']
		);

		$intent->tax             = $line['tax'];
		$intent->vendor_earnings = self::line_vendor_earnings( $line );

		return $this->check_order_limits( $line['total'] ) ?? $intent;
	}

	/**
	 * The add-on selection a resolve() request carries, in any accepted key.
	 *
	 * Accepts addon_sel (the full selection, JSON), addons (array or JSON), or the
	 * legacy addon_ids CSV. Never read from a superglobal: rails build the
	 * request with request_from_post() or from their own stored metadata.
	 *
	 * @since 1.8.0
	 *
	 * @param array<string, mixed> $request Request.
	 * @return array<int, array<string, mixed>>
	 */
	public static function request_selection( array $request ): array {
		foreach ( array( 'addon_sel', 'addons', 'addon_ids' ) as $key ) {
			if ( isset( $request[ $key ] ) && '' !== $request[ $key ] && array() !== $request[ $key ] ) {
				return wpss_normalize_addon_selection( $request[ $key ] );
			}
		}

		return array();
	}

	/**
	 * Build a resolve() request from a checkout POST - the one reader of it.
	 *
	 * @since 1.8.0
	 *
	 * @param array<string, mixed> $post Raw $_POST (unslashed here).
	 * @return array<string, mixed>
	 */
	public static function request_from_post( array $post ): array {
		$post = wp_unslash( $post );

		return array(
			'pay_order'         => absint( $post['pay_order'] ?? 0 ),
			'is_multi_checkout' => ! empty( $post['is_multi_checkout'] ),
			'service_id'        => absint( $post['service_id'] ?? 0 ),
			'package_id'        => absint( $post['package_id'] ?? 0 ),
			'quantity'          => max( 1, absint( $post['quantity'] ?? 1 ) ),
			'addon_sel'         => isset( $post['addon_sel'] ) ? (string) $post['addon_sel'] : '',
			'addon_ids'         => isset( $post['addon_ids'] ) ? sanitize_text_field( (string) $post['addon_ids'] ) : '',
			// The total the page showed, checked against the server's price; absent = not checked.
			'expected_total'    => isset( $post['expected_total'] ) && is_numeric( $post['expected_total'] ) ? (float) $post['expected_total'] : null,
		);
	}

	/**
	 * Metadata that lets a return leg re-price the same add-ons.
	 *
	 * The addon_ids key stays compact for rails with small metadata fields (PayPal's
	 * custom_id is 127 characters); addon_sel carries quantity, option and text
	 * when there is any, for rails that can hold it.
	 *
	 * @since 1.8.0
	 *
	 * @param array<int, array<string, mixed>> $addons Priced add-on lines.
	 * @return array<string, string>
	 */
	public static function selection_metadata( array $addons ): array {
		if ( empty( $addons ) ) {
			return array();
		}

		$meta  = array( 'addon_ids' => implode( ',', array_column( $addons, 'id' ) ) );
		$plain = true;

		foreach ( $addons as $addon ) {
			if ( (int) ( $addon['quantity'] ?? 1 ) > 1 || '' !== (string) ( $addon['option'] ?? '' ) || '' !== (string) ( $addon['text'] ?? '' ) ) {
				$plain = false;
				break;
			}
		}

		if ( ! $plain ) {
			$meta['addon_sel'] = (string) wp_json_encode(
				array_map(
					static fn( array $a ): array => array(
						'id'       => (int) $a['id'],
						'quantity' => (int) ( $a['quantity'] ?? 1 ),
						'option'   => (string) ( $a['option'] ?? '' ),
						'text'     => (string) ( $a['text'] ?? '' ),
					),
					$addons
				)
			);
		}

		return $meta;
	}

	/**
	 * Turn a verified successful charge into order(s).
	 *
	 * Gateway-agnostic. Does NOT refund on failure — the gateway owns its own
	 * refund API, so on a false return the gateway refunds the charge it made.
	 *
	 * @since 1.3.0
	 *
	 * @param CheckoutIntent $intent          The resolved intent.
	 * @param string         $gateway_id      Gateway slug (e.g. 'stripe').
	 * @param string         $transaction_id  Gateway transaction / intent ID.
	 * @param float          $charged_amount  Verified charged amount.
	 * @param string         $charged_currency Verified charged currency.
	 * @param int            $charged_buyer_id Member the gateway's stored metadata says started the charge.
	 * @return array<string,mixed> { success:bool, ... }
	 */
	public function settle( CheckoutIntent $intent, string $gateway_id, string $transaction_id, float $charged_amount, string $charged_currency, int $charged_buyer_id ): array {
		return $this->locked(
			$gateway_id,
			$transaction_id,
			fn() => $this->settle_once( $intent, $gateway_id, $transaction_id, $charged_amount, $charged_currency, $charged_buyer_id )
		);
	}

	/**
	 * Settle a verified charge from what this server stored on it when it was created.
	 *
	 * The one confirm path for rails that keep the intent's metadata on the
	 * charge (Stripe metadata, Razorpay notes): the purchase is re-priced from
	 * that metadata, never from the confirm request, and only for the member
	 * who started the charge. Buyer B confirming buyer A's payment id is
	 * refused before anything is looked up, created or refunded.
	 *
	 * @since 1.9.4
	 *
	 * @param string              $gateway_id     Gateway slug.
	 * @param string              $transaction_id Verified gateway payment id.
	 * @param float               $amount         Verified charged amount.
	 * @param string              $currency       Verified charged currency.
	 * @param array<string,mixed> $metadata       Metadata the gateway holds for the charge.
	 * @param int                 $buyer_id       Member settling it (the caller; the payer on a webhook).
	 * @return array<string,mixed> settle() result; on failure { success:false, error, code? }.
	 */
	public function settle_from_metadata( string $gateway_id, string $transaction_id, float $amount, string $currency, array $metadata, int $buyer_id ): array {
		$charged_buyer = (int) ( $metadata['customer_id'] ?? 0 );
		$refusal       = self::foreign_charge( $charged_buyer, $buyer_id, $gateway_id, $transaction_id );

		if ( null !== $refusal ) {
			return $refusal;
		}

		// A replay of a charge that already paid answers with its order. The
		// stamped order_id would otherwise read as a pay-order request below.
		$existing = $this->existing_result( $gateway_id, $transaction_id );

		if ( null !== $existing ) {
			return $existing;
		}

		$intent = $this->resolve(
			array(
				'pay_order'         => absint( $metadata['order_id'] ?? 0 ),
				'is_multi_checkout' => ! empty( $metadata['is_multi_checkout'] ),
				'service_id'        => absint( $metadata['service_id'] ?? 0 ),
				'package_id'        => absint( $metadata['package_id'] ?? 0 ),
				'quantity'          => max( 1, absint( $metadata['quantity'] ?? 1 ) ),
				'addon_sel'         => (string) ( $metadata['addon_sel'] ?? '' ),
				'addon_ids'         => (string) ( $metadata['addon_ids'] ?? '' ),
			),
			$buyer_id
		);

		if ( is_wp_error( $intent ) ) {
			return array(
				'success' => false,
				'error'   => $intent->get_error_message(),
			);
		}

		return $this->settle( $intent, $gateway_id, $transaction_id, $amount, $currency, $charged_buyer );
	}

	/**
	 * Refusal for a charge someone other than $buyer_id started, else null.
	 *
	 * @since 1.9.4
	 *
	 * @param int    $charged_buyer_id Member stored on the charge.
	 * @param int    $buyer_id         Member settling it.
	 * @param string $gateway_id       Gateway slug, for the log.
	 * @param string $transaction_id   Payment id, for the log.
	 * @return array<string,mixed>|null
	 */
	public static function foreign_charge( int $charged_buyer_id, int $buyer_id, string $gateway_id, string $transaction_id ): ?array {
		if ( $charged_buyer_id > 0 && $charged_buyer_id === $buyer_id ) {
			return null;
		}

		wpss_log( sprintf( '%s payment %s was started by member %d; member %d tried to confirm it. Refused, not refunded.', $gateway_id, $transaction_id, $charged_buyer_id, $buyer_id ), 'warning' );

		return array(
			'success' => false,
			'code'    => self::PAYMENT_NOT_YOURS,
			'error'   => __( 'This payment was made from a different account. Sign in to the account that paid, or contact the site owner.', 'wp-sell-services' ),
		);
	}

	/**
	 * Mark the order a gateway webhook names as paid.
	 *
	 * A webhook names the order its payment was CREATED for. The buyer may have
	 * confirmed that payment against a different order of the same price, and
	 * the webhook then paid the named one as well: two orders, one payment
	 * (Basecamp 10375173905). Same lock and same lookup as settle(), so a
	 * payment that already paid other orders pays nothing more. And the same
	 * amount check: an order this payment has not paid yet is marked paid only
	 * when the payment is for its total.
	 *
	 * ponytail: a mismatch is logged and left for the owner; the gateway-side
	 * refund lives in each gateway and is not called from here.
	 *
	 * @since 1.8.0
	 *
	 * @param int    $order_id       Order the webhook names.
	 * @param string $gateway_id     Gateway slug.
	 * @param string $transaction_id Gateway payment id, as settle() stamps it.
	 * @param float  $amount         Amount the gateway reports as paid.
	 * @param string $currency       Currency the gateway reports.
	 * @param string $refusal        Set to why a false answer was given: 'refunded', 'spent', 'closed' (the
	 *                               order is gone, cancelled or refunded) or 'mismatch' (not for this amount).
	 *                               Empty with false means a write failed. Only 'mismatch' gives the charge back.
	 * @return bool False when the payment was spent elsewhere or does not match.
	 */
	public function settle_webhook_order( int $order_id, string $gateway_id, string $transaction_id, float $amount, string $currency, string &$refusal = '' ): bool {
		$refusal = '';

		return $this->locked(
			$gateway_id,
			$transaction_id,
			static function () use ( $order_id, $gateway_id, $transaction_id, $amount, $currency, &$refusal ): bool {
				// Given back as unsettled (refund_unsettled()): the same rule as
				// settle(), so a late webhook cannot mark an order paid with money
				// the buyer already has back.
				if ( get_transient( self::refunded_key( $gateway_id, $transaction_id ) ) ) {
					wpss_log( sprintf( '%s webhook names order #%d, but transaction %s was refunded as unsettled. Not marking it paid.', $gateway_id, $order_id, $transaction_id ), 'warning' );
					$refusal = 'refunded';
					return false;
				}

				$paid = ( new \WPSellServices\Database\Repositories\OrderRepository() )->get_by_transaction_ids( array( $transaction_id ) );

				if ( $paid && ! in_array( $order_id, array_map( static fn( $row ) => (int) $row->id, $paid ), true ) ) {
					wpss_log( sprintf( '%s webhook names order #%d, but transaction %s already paid %d other order(s). Not marking it paid.', $gateway_id, $order_id, $transaction_id, count( $paid ) ), 'warning' );
					$refusal = 'spent';
					return false;
				}

				$order = wpss_get_order( $order_id );

				// A cart stamps one payment on several orders, so the total is
				// compared only for an order this payment has not paid yet.
				if ( ! $paid && $order && ( strtoupper( $currency ) !== strtoupper( (string) $order->currency ) || ! wpss_amounts_match( $amount, (float) $order->total, (string) $order->currency ) ) ) {
					wpss_log( sprintf( '%s webhook: transaction %s paid %s %s but order #%d is %s %s. Not marking it paid; review this payment.', $gateway_id, $transaction_id, $currency, $amount, $order_id, $order->currency, $order->total ), 'error' );
					$refusal = 'mismatch';
					return false;
				}

				$marked = wpss_get_order_provider()->mark_as_paid( $order_id, $transaction_id, $gateway_id );

				// A gone or closed order will not become paid however often the event comes; any other
				// false is a write that failed and is worth another delivery.
				if ( ! $marked && ( ! $order || in_array( (string) $order->status, array( \WPSellServices\Models\ServiceOrder::STATUS_CANCELLED, \WPSellServices\Models\ServiceOrder::STATUS_REFUNDED ), true ) ) ) {
					$refusal = 'closed';
				}

				return $marked;
			}
		);
	}

	/**
	 * Run a callback while holding the per-transaction lock.
	 *
	 * @since 1.8.0
	 *
	 * @param string   $gateway_id     Gateway slug.
	 * @param string   $transaction_id Gateway transaction / intent ID.
	 * @param callable $run            Work to do under the lock.
	 * @return mixed Whatever $run returns.
	 */
	private function locked( string $gateway_id, string $transaction_id, callable $run ) {
		global $wpdb;

		/*
		 * One charge settles once. The browser confirm and the gateway webhook
		 * can both arrive for the same charge; the transaction_id check below is
		 * a plain read, so both passed it and each created a paid order
		 * (Basecamp 10375173905). A named lock per transaction makes the second
		 * caller wait, then find the first one's order.
		 */
		$lock = wpss_lock_name( 'wpss_settle_' . md5( $gateway_id . '|' . $transaction_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 15 )', $lock ) );

		if ( ! $locked ) {
			// ponytail: on a 15s lock timeout we settle unlocked rather than fail - every caller refunds on failure, and refunding a good charge is worse than the rare race.
			wpss_log( sprintf( '%s transaction %s: settle lock timed out, settling without it.', $gateway_id, $transaction_id ), 'warning' );
		}

		try {
			return $run();
		} finally {
			if ( $locked ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
			}
		}
	}

	/**
	 * The order(s) a transaction has already paid, as a settle() result.
	 *
	 * One charge, one set of orders: a client retrying a settle it never saw
	 * the response to gets the order it already paid for, not a second one
	 * (Basecamp 10321653385).
	 *
	 * @since 1.8.0
	 *
	 * @param string $gateway_id     Gateway slug.
	 * @param string $transaction_id Gateway transaction / intent ID.
	 * @return array<string,mixed>|null Null when the transaction has paid nothing.
	 */
	private function existing_result( string $gateway_id, string $transaction_id ): ?array {
		$existing = ( new \WPSellServices\Database\Repositories\OrderRepository() )
			->get_by_transaction_ids( array( $transaction_id ) );

		if ( empty( $existing ) ) {
			return null;
		}

		$first = $existing[0];

		wpss_log(
			sprintf(
				'%s transaction %s has already settled into %d order(s); returning the existing order instead of creating another.',
				$gateway_id,
				$transaction_id,
				count( $existing )
			),
			'warning'
		);

		return array(
			'success'      => true,
			'order_id'     => (int) $first->id,
			'order_ids'    => array_map( static fn( $row ) => (int) $row->id, $existing ),
			'order_number' => (string) $first->order_number,
			'redirect_url' => wpss_get_post_checkout_url( (int) $first->id, wpss_get_order_requirements_url( (int) $first->id ), 'intent' ),
			'duplicate'    => true,
		);
	}

	/**
	 * Give back a charge that could not become an order - unless it already did.
	 *
	 * Every gateway refunds when a verified charge cannot be settled. None of
	 * them asked first whether that charge had ALREADY paid an order, so a
	 * buyer could re-send the confirm for a settled payment with a request
	 * that fails (a service that does not exist, an order now paid, a cart
	 * since changed) and be refunded while the order stood.
	 *
	 * Under the same per-transaction lock as settle(), so a refund and a
	 * settle of one charge cannot pass each other; a charge given back here
	 * is remembered and settle() refuses it afterwards.
	 *
	 * @since 1.8.0
	 *
	 * @param string   $gateway_id     Gateway slug.
	 * @param string   $transaction_id Gateway transaction / intent ID.
	 * @param callable $refund         Asks the gateway for the refund; returns whether the money went back.
	 * @return bool Whether the gateway was asked. False means the charge has paid an order and was left alone.
	 */
	public function refund_unsettled( string $gateway_id, string $transaction_id, callable $refund ): bool {
		return (bool) $this->locked(
			$gateway_id,
			$transaction_id,
			function () use ( $gateway_id, $transaction_id, $refund ): bool {
				if ( null !== $this->existing_result( $gateway_id, $transaction_id ) ) {
					wpss_log( sprintf( '%s transaction %s has paid an order; a failed confirm for it is not refunded.', $gateway_id, $transaction_id ), 'warning' );

					return false;
				}

				// Remembered only once the money has gone back: a refund the
				// gateway refused leaves the charge free to settle on a retry.
				if ( $refund() ) {
					set_transient( self::refunded_key( $gateway_id, $transaction_id ), 1, WEEK_IN_SECONDS );
				}

				return true;
			}
		);
	}

	/**
	 * Transient name remembering a charge given back as unsettled.
	 *
	 * @since 1.8.0
	 *
	 * @param string $gateway_id     Gateway slug.
	 * @param string $transaction_id Gateway transaction / intent ID.
	 * @return string
	 */
	private static function refunded_key( string $gateway_id, string $transaction_id ): string {
		return 'wpss_unsettled_' . md5( $gateway_id . '|' . $transaction_id );
	}

	/**
	 * Body of settle(), run while holding the per-transaction lock.
	 *
	 * @since 1.8.0
	 *
	 * @param CheckoutIntent $intent           The resolved intent.
	 * @param string         $gateway_id       Gateway slug.
	 * @param string         $transaction_id   Gateway transaction / intent ID.
	 * @param float          $charged_amount   Verified charged amount.
	 * @param string         $charged_currency Verified charged currency.
	 * @param int            $charged_buyer_id Member stored on the charge.
	 * @return array<string,mixed>
	 */
	private function settle_once( CheckoutIntent $intent, string $gateway_id, string $transaction_id, float $charged_amount, string $charged_currency, int $charged_buyer_id ): array {
		// Whose charge it is comes first: answering with the order it already
		// paid would show another member's order to whoever holds the id.
		$refusal = self::foreign_charge( $charged_buyer_id, (int) $intent->buyer_id, $gateway_id, $transaction_id );

		if ( null !== $refusal ) {
			return $refusal;
		}

		// A charge that already paid an order answers with that order, before
		// anything about THIS request is judged. Checked after the amount
		// used to mean a replay whose cart had since changed failed the amount
		// check and was refunded, although the order it paid stood.
		$existing = $this->existing_result( $gateway_id, $transaction_id );

		if ( null !== $existing ) {
			return $existing;
		}

		// Given back as unsettled (refund_unsettled()): it pays nothing now.
		if ( get_transient( self::refunded_key( $gateway_id, $transaction_id ) ) ) {
			return array(
				'success' => false,
				'error'   => __( 'This payment was refunded and cannot pay for an order.', 'wp-sell-services' ),
			);
		}

		/*
		 * Bind the charge to the intent it is paying for, before anything is
		 * created or marked paid.
		 *
		 * Nothing compared the two. The gateway confirmed only that SOME
		 * PaymentIntent reached 'succeeded'; the intent was then resolved from
		 * the request's own service_id / package_id / pay_order, and
		 * settle_single() priced the order from the server-side intent. So a
		 * buyer could pay for a cheap service, keep the pi_... id the JS
		 * response exposes, re-post it naming an expensive one, and receive a
		 * $5,000 order for a $5 charge - with the vendor credited in full on
		 * completion (Basecamp 10321653099).
		 *
		 * The docblock on settle_single() has claimed since 1.3.0 that
		 * $charged_amount "is checked against the intent below". It never was.
		 * It is now, and this is the line that makes that comment true.
		 *
		 * Placed here rather than in each gateway deliberately: PayPal already
		 * does this check itself (PayPalGateway.php:711) and Stripe and
		 * Razorpay did not. One guard on the shared seam closes both, covers
		 * all three intent kinds, and covers any rail added later. Every caller
		 * refunds on a false return, so a mismatched charge is given back.
		 */
		if ( strtoupper( $charged_currency ) !== strtoupper( $intent->currency )
			|| ! wpss_amounts_match( $charged_amount, $intent->amount, $intent->currency ) ) {
			wpss_log(
				sprintf(
					'%s charge %s took %s %s but the checkout intent is %s %s. Refusing to settle.',
					$gateway_id,
					$transaction_id,
					$charged_currency,
					$charged_amount,
					$intent->currency,
					$intent->amount
				),
				'error'
			);

			return array(
				'success' => false,
				'error'   => __( 'The paid amount does not match the order total.', 'wp-sell-services' ),
			);
		}

		$provider = wpss_get_order_provider();

		switch ( $intent->kind ) {
			case CheckoutIntent::KIND_ORDER:
				return $this->settle_order( $intent, $provider, $gateway_id, $transaction_id );

			case CheckoutIntent::KIND_CART:
				return wpss_with_buyer_lock( (int) $intent->buyer_id, fn() => $this->settle_cart( $intent, $provider, $gateway_id, $transaction_id ), true );

			case CheckoutIntent::KIND_SINGLE:
			default:
				return $this->settle_single( $intent, $provider, $gateway_id, $transaction_id, $charged_amount, $charged_currency );
		}
	}

	/**
	 * Settle an existing-order payment: mark it paid.
	 *
	 * @since 1.3.0
	 *
	 * @param CheckoutIntent $intent   Intent.
	 * @param object         $provider Order provider.
	 * @param string         $gateway  Gateway slug.
	 * @param string         $txn      Transaction ID.
	 * @return array<string,mixed>
	 */
	private function settle_order( CheckoutIntent $intent, $provider, string $gateway, string $txn ): array {
		$order = wpss_get_order( $intent->order_id );
		if ( ! $order || (int) $order->customer_id !== $intent->buyer_id ) {
			return array(
				'success' => false,
				'error'   => __( 'Invalid order.', 'wp-sell-services' ),
			);
		}

		$provider->mark_as_paid( $order->id, $txn, $gateway );

		if ( ! $this->confirm_paid( (int) $order->id ) ) {
			return $this->unconfirmed_payment( array( (int) $order->id ), $gateway, $txn );
		}

		return array(
			'success'      => true,
			'order_id'     => (int) $order->id,
			'order_number' => $order->order_number,
			'redirect_url' => wpss_get_post_checkout_url( (int) $order->id, wpss_get_order_requirements_url( $order->id ), 'intent' ),
		);
	}

	/**
	 * Whether an order really is paid now.
	 *
	 * The provider's mark_as_paid() answers false for a closed order, a failed
	 * update and a lost race. Asked of the order as stored, so a payment a webhook already
	 * recorded counts and a charge that paid nothing never reads as success.
	 *
	 * @since 1.9.1
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	private function confirm_paid( int $order_id ): bool {
		$order = wpss_get_order( $order_id );

		return $order && in_array( (string) $order->payment_status, array( 'paid', 'partially_refunded', 'refunded' ), true );
	}

	/**
	 * The answer for a charge that did not pay its order.
	 *
	 * The buyer is told the truth and given the reference, and the owner gets an
	 * error in the log naming the orders and the transaction to review.
	 *
	 * @since 1.9.1
	 *
	 * @param array<int> $order_ids Orders the charge should have paid.
	 * @param string     $gateway   Gateway slug.
	 * @param string     $txn       Transaction ID.
	 * @return array<string,mixed>
	 */
	private function unconfirmed_payment( array $order_ids, string $gateway, string $txn ): array {
		wpss_log( sprintf( '%s payment %s was taken but order(s) %s could not be marked paid. Review this payment.', $gateway, $txn, implode( ', ', $order_ids ) ), 'error' );

		return array(
			'success' => false,
			'error'   => sprintf(
				/* translators: %s: payment reference */
				__( 'Your payment was received, but the order could not be confirmed. Please contact support and quote this reference: %s', 'wp-sell-services' ),
				$txn
			),
		);
	}

	/**
	 * Settle a multi-item cart: create one order per line, mark paid, clear cart. Runs under the buyer's lock.
	 *
	 * @since 1.3.0
	 *
	 * @param CheckoutIntent $intent   Intent.
	 * @param object         $provider Order provider.
	 * @param string         $gateway  Gateway slug.
	 * @param string         $txn      Transaction ID.
	 * @return array<string,mixed>
	 */
	private function settle_cart( CheckoutIntent $intent, $provider, string $gateway, string $txn ): array {
		// Another tab ordered this cart while this payment was made. Refused, so the gateway gives the charge back.
		if ( array_diff_key( $intent->cart, (array) get_user_meta( $intent->buyer_id, '_wpss_cart', true ) ) ) {
			wpss_log( sprintf( '%s payment %s is for a cart that is already ordered. Refusing to settle.', $gateway, $txn ), 'warning' );

			return array(
				'success' => false,
				'error'   => __( 'Your cart was already ordered in another tab, so this payment is not needed.', 'wp-sell-services' ),
			);
		}

		// Rows are written from the numbers the intent priced and the gateway
		// charged - not re-priced here - so the charge and the sum of the rows
		// cannot drift. create_order() applies tax to the pre-tax subtotal.
		$order_ids = array();
		foreach ( $intent->cart as $line ) {
			$order = $provider->create_order(
				array(
					'service_id'     => (int) ( $line['service_id'] ?? 0 ),
					'package_id'     => (int) ( $line['package_id'] ?? 0 ),
					'quantity'       => max( 1, (int) ( $line['quantity'] ?? 1 ) ),
					'customer_id'    => $intent->buyer_id,
					'subtotal'       => (float) ( $line['subtotal'] ?? 0 ),
					'addons'         => $line['addons'] ?? array(),
					'addons_total'   => (float) ( $line['addons_total'] ?? 0 ),
					'currency'       => $intent->currency,
					'payment_method' => $gateway,
					'transaction_id' => $txn,
				)
			);

			if ( $order ) {
				$order_ids[] = (int) $order->id;
			}
		}

		if ( empty( $order_ids ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Failed to create orders. Please contact support.', 'wp-sell-services' ),
			);
		}

		$unpaid = array();
		foreach ( $order_ids as $oid ) {
			$provider->mark_as_paid( (int) $oid, $txn, $gateway );

			if ( ! $this->confirm_paid( (int) $oid ) ) {
				$unpaid[] = (int) $oid;
			}
		}

		if ( $unpaid ) {
			return $this->unconfirmed_payment( $unpaid, $gateway, $txn );
		}

		delete_user_meta( $intent->buyer_id, '_wpss_cart' );

		return array(
			'success'      => true,
			'order_ids'    => array_map( 'intval', $order_ids ),
			'redirect_url' => wpss_get_dashboard_url( 'orders' ),
		);
	}

	/**
	 * Settle a single purchase: create the order, mark it paid.
	 *
	 * @since 1.3.0
	 *
	 * @param CheckoutIntent $intent           Intent.
	 * @param object         $provider         Order provider.
	 * @param string         $gateway          Gateway slug.
	 * @param string         $txn              Transaction ID.
	 * @param float          $charged_amount   Verified charged amount.
	 * @param string         $charged_currency Verified charged currency.
	 * @return array<string,mixed>
	 */
	private function settle_single( CheckoutIntent $intent, $provider, string $gateway, string $txn, float $charged_amount, string $charged_currency ): array {
		$order = $provider->create_order(
			array(
				'service_id'     => $intent->service_id,
				'package_id'     => $intent->package_id,
				'customer_id'    => $intent->buyer_id,

				/*
				 * PRE-TAX subtotal, deliberately not $charged_amount.
				 *
				 * create_order() applies tax itself and CommissionService takes
				 * its cut from subtotal + addons_total. Passing the charged
				 * amount here - which now includes tax - taxed the order a
				 * SECOND time (Pay $88.50, order total $104.43) and billed
				 * commission on the tax as well (Basecamp 10254561978).
				 *
				 * $charged_amount is still what the gateway reports it took. It
				 * is verified against the intent's amount and currency in
				 * settle(), before this method is reached; it is simply not the
				 * number the order row is built from.
				 */
				'subtotal'       => max( 0, $intent->taxable_base - $intent->addons_total ),
				'addons'         => $intent->addons,
				'addons_total'   => $intent->addons_total,
				'currency'       => $charged_currency,
				'payment_method' => $gateway,
				'transaction_id' => $txn,
			)
		);

		if ( ! $order ) {
			return array(
				'success' => false,
				'error'   => __( 'Failed to create order.', 'wp-sell-services' ),
			);
		}

		$provider->mark_as_paid( $order->id, $txn, $gateway );

		if ( ! $this->confirm_paid( (int) $order->id ) ) {
			return $this->unconfirmed_payment( array( (int) $order->id ), $gateway, $txn );
		}

		// Remove the purchased line from the cart so it can't be re-paid.
		// settle_cart() clears the whole cart after a multi-item checkout; the
		// single path buys one service/package, so drop just that line (matched
		// on service_id + package_id) and leave any unrelated items intact.
		// Without this, a single Stripe checkout left the item in the cart —
		// PayPal and Offline already cleared it (re-checkout risk).
		ServiceCart::remove_line( (int) $intent->buyer_id, (int) $intent->service_id, (int) $intent->package_id );

		return array(
			'success'      => true,
			'order_id'     => (int) $order->id,
			'order_number' => $order->order_number,
			'redirect_url' => wpss_get_post_checkout_url( (int) $order->id, wpss_get_order_requirements_url( $order->id ), 'intent' ),
		);
	}
}
