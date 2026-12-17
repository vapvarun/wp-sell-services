<?php
/**
 * Invoices: one gap-free number per order the site collected, the print page, and the owner's
 * billing-details revision (Wbcom Tax Standard sections 9 and 13).
 *
 * The site is the seller of record, so the invoice prints the seller details frozen on the order
 * (wpss_order_tax_meta()) and the buyer's billing details frozen when it was paid (billing_address), never
 * as they are today. An order a shop took the money for (WooCommerce, EDD, FluentCart) gets its invoice from that
 * shop, so it has no WPSS invoice.
 *
 * @package WPSellServices\Services
 * @since   2.1.0
 */

declare( strict_types=1 );

namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Numbers, shows and revises invoices.
 */
class InvoiceService {

	/**
	 * The counter behind every invoice number. Only ever raised in one statement (claim_sequence()).
	 */
	public const SEQ_OPTION = 'wpss_invoice_seq';

	/**
	 * The query arg of the print page: ?wpss_invoice=<order id>.
	 */
	public const QUERY_ARG = 'wpss_invoice';

	/**
	 * Payment states that have an invoice: the money was taken, even if some or all was given back since.
	 */
	private const INVOICED = array( 'paid', 'partially_refunded', 'refunded' );

	/**
	 * The buyer fields an owner may revise; amounts and taxes are never among them (a tax change is a refund).
	 */
	public const REVISABLE = array( 'billing_first_name', 'billing_last_name', 'billing_company', 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_state', 'billing_postcode', 'billing_country', 'billing_gst', 'billing_email' );

	/**
	 * Hooks: number an order the moment it is paid, and serve the print page.
	 *
	 * @return void
	 */
	public function init(): void {
		// Early, so the order-paid emails sent at the default priority already carry the number.
		add_action( 'wpss_order_paid', array( self::class, 'on_order_paid' ), 5, 1 );
		add_action( 'template_redirect', array( $this, 'maybe_render' ) );
	}

	/**
	 * Orders a shop took the money for. Checked by platform too, so a deactivated shop's old orders
	 * (whose money-rail filter is gone) never gain WPSS invoices.
	 */
	private const SHOP_PLATFORMS = array( 'woocommerce', 'edd', 'fluentcart' );

	/**
	 * Does this order have an invoice: real money the site collected. Not a sandbox or test-gateway sale,
	 * not sample data, not a zero total (a milestone contract's parent; its phases are invoiced).
	 *
	 * @param object $order Order row or model.
	 * @return bool
	 */
	public static function has_invoice( object $order ): bool {
		$transaction = (string) ( $order->transaction_id ?? '' );

		return in_array( (string) ( $order->payment_status ?? '' ), self::INVOICED, true )
			&& (float) ( $order->total ?? 0 ) > 0
			&& ! wpss_is_test_sale( $order )
			// Sample data: no money moved, so no invoice (our seeder's demo_txn_, the Wbcom Demo Installer's demo-).
			&& ! str_starts_with( $transaction, 'demo_txn_' ) && ! str_starts_with( $transaction, 'demo-' )
			&& ! in_array( (string) ( $order->platform ?? '' ), self::SHOP_PLATFORMS, true )
			&& '' === wpss_order_money_rail( $order );
	}

	/**
	 * An order's meta as an array, whether given a model (decoded) or a raw row (JSON).
	 *
	 * @param object $order Order row or model.
	 * @return array<string, mixed>
	 */
	private static function meta( object $order ): array {
		$meta = $order->meta ?? null;

		return is_array( $meta ) ? $meta : (array) json_decode( (string) $meta, true );
	}

	/**
	 * The order's invoice number, or '' when it has none. An order paid before 2.1.0 has no number and its
	 * invoice prints the order number instead (label()).
	 *
	 * @param object $order Order row or model.
	 * @return string
	 */
	public static function number( object $order ): string {
		return (string) ( self::meta( $order )['invoice_number'] ?? '' );
	}

	/**
	 * What the invoice is called on the page, in emails and in the API: its number, or for an order paid
	 * before invoices were numbered, the order number.
	 *
	 * @param object $order Order row or model.
	 * @return string
	 */
	public static function label( object $order ): string {
		$number = self::number( $order );

		return '' !== $number ? $number : '#' . (string) ( $order->order_number ?? $order->id ?? '' );
	}

	/**
	 * The print page's address, or '' for an order with no invoice.
	 *
	 * @param object $order Order row or model.
	 * @return string
	 */
	public static function url( object $order ): string {
		return self::has_invoice( $order ) ? add_query_arg( self::QUERY_ARG, (int) $order->id, home_url( '/' ) ) : '';
	}

	/**
	 * Number the invoice when an order is paid. The hook callback; assign() returns the number for its callers.
	 *
	 * @since 2.1.0
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function on_order_paid( $order_id ): void {
		self::assign( (int) $order_id );
	}

	/**
	 * Give a paid order its invoice number: the next in the sequence, once. Idempotent; a second call,
	 * or two at once, return the number the first one gave.
	 *
	 * The order row is locked while the counter is raised, so two requests that mark the same order paid
	 * (a webhook and the return page) cannot both claim a number; the counter is raised and written in
	 * the same transaction, so a failure rolls both back and leaves no gap.
	 *
	 * @param int $order_id Order ID.
	 * @return string The number, or '' for an order with no invoice.
	 */
	public static function assign( int $order_id ): string {
		global $wpdb;

		$order = wpss_get_order( $order_id );
		if ( ! $order || ! self::has_invoice( $order ) ) {
			return '';
		}
		if ( '' !== self::number( $order ) ) {
			return self::number( $order );
		}

		// Created outside the transaction: an option insert there would be rolled back with a failed claim.
		add_option( self::SEQ_OPTION, '0', '', false );

		// Inside a caller's transaction (a milestone or tip paid), join it: a second START would commit it,
		// and its ROLLBACK then takes the claim back with it, so the sequence still has no gap.
		$own = ! EmailService::in_transaction();
		$end = static function ( string $sql ) use ( $own, $wpdb ): void {
			if ( $own ) {
				$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		};

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$end( 'START TRANSACTION' );
		$meta = $wpdb->get_var( $wpdb->prepare( "SELECT meta FROM {$wpdb->prefix}wpss_orders WHERE id = %d FOR UPDATE", $order_id ) );
		$meta = json_decode( (string) $meta, true );
		if ( is_array( $meta ) && '' !== (string) ( $meta['invoice_number'] ?? '' ) ) {
			$end( 'COMMIT' );

			return (string) $meta['invoice_number'];
		}

		$raised = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID( option_value + 1 ) WHERE option_name = %s", self::SEQ_OPTION ) );
		$seq    = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		if ( 1 !== $raised || $seq <= 0 ) {
			$end( 'ROLLBACK' );

			return '';
		}
		$number = self::format( $seq );
		OrderService::write_meta_keys(
			$order_id,
			array(
				'invoice_number' => $number,
				'invoice_seq'    => $seq,
			)
		);
		$end( 'COMMIT' );
		// phpcs:enable
		wp_cache_delete( self::SEQ_OPTION, 'options' );

		return $number;
	}

	/**
	 * An invoice number as printed: the owner's prefix (Settings > Tax, "INV-" by default, so it never reads like an order number) and six digits.
	 *
	 * @param int $seq The sequence.
	 * @return string
	 */
	public static function format( int $seq ): string {
		return wpss_tax_settings()['prefix'] . str_pad( (string) max( 1, $seq ), 6, '0', STR_PAD_LEFT );
	}

	/**
	 * The buyer's tax number on the invoice and in the tax report: the number the sale was decided on (a
	 * reverse charge typed at checkout) before the one in the billing details frozen on the order.
	 *
	 * @param object $order Order row or model.
	 * @return string
	 */
	public static function buyer_tax_number( object $order ): string {
		$decided = (string) wpss_get_order_tax( $order )['tax_number'];

		return '' !== $decided ? $decided : (string) ( self::buyer( $order )['billing_gst'] ?? '' );
	}

	/**
	 * The buyer block of an invoice: the billing details frozen on the order when it was paid
	 * (wpss_orders.billing_address, the same copy the order page shows), or for an order that has none, the
	 * order's own buyer's saved details (never the viewer's).
	 *
	 * @param object $order Order row or model.
	 * @return array<string, string>
	 */
	public static function buyer( object $order ): array {
		$saved = $order->billing_address ?? null;
		$saved = is_array( $saved ) ? $saved : (array) json_decode( (string) $saved, true );
		$saved = array_filter( array_map( 'strval', array_filter( $saved, 'is_scalar' ) ), static fn( $v ) => '' !== $v );

		return $saved ? $saved : wpss_billing_snapshot( (int) $order->customer_id );
	}

	/**
	 * The seller block: the copy frozen on the order, or the site's details today for an older order.
	 *
	 * @param object $order Order row or model.
	 * @return array<string, string>
	 */
	public static function seller( object $order ): array {
		$meta   = self::meta( $order );
		$seller = is_array( $meta['seller'] ?? null ) && $meta['seller'] ? $meta['seller'] : wpss_business_details();
		$seller = array_map( 'strval', array_diff_key( $seller, array_flip( array( 'version', 'logo_id' ) ) ) );
		if ( '' === ( $seller['name'] ?? '' ) ) {
			$seller['name'] = (string) get_bloginfo( 'name' );
		}

		return $seller;
	}

	/**
	 * The owner corrects the buyer's details on an issued invoice (a misspelt company, a missing tax number).
	 * Only the frozen buyer changes; amount, taxes and status never do. Each revision is kept on the order
	 * (who, which fields, when), the invoice reads "Revised <date>", and the audit log records it through
	 * the wpss_order_billing_revised action.
	 *
	 * @param int                   $order_id Order ID.
	 * @param array<string, string> $fields   Revisable billing_* fields; others are ignored.
	 * @param int                   $user_id  Who revised it.
	 * @return array<string, string>|\WP_Error The buyer block now, or why not.
	 */
	public static function revise_buyer( int $order_id, array $fields, int $user_id ) {
		$order = wpss_get_order( $order_id );
		if ( ! $order || ! self::has_invoice( $order ) ) {
			return new \WP_Error( 'wpss_no_invoice', __( 'This order has no invoice to revise.', 'wp-sell-services' ), array( 'status' => 404 ) );
		}

		$before = self::buyer( $order );
		$after  = $before;
		foreach ( self::REVISABLE as $key ) {
			if ( array_key_exists( $key, $fields ) ) {
				$after[ $key ] = sanitize_text_field( (string) $fields[ $key ] );
			}
		}
		$after['billing_country'] = strtoupper( $after['billing_country'] ?? '' );
		if ( '' !== $after['billing_country'] && ! array_key_exists( $after['billing_country'], wpss_get_countries() ) ) {
			return new \WP_Error( 'wpss_bad_country', __( 'Choose a country from the list.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}
		$after   = array_filter( $after, static fn( $v ) => '' !== $v );
		$changed = array_keys( array_diff_assoc( $after, $before ) + array_diff_assoc( $before, $after ) );
		if ( ! $changed ) {
			return $before;
		}

		$revisions   = is_array( self::meta( $order )['billing_revisions'] ?? null ) ? self::meta( $order )['billing_revisions'] : array();
		$revisions[] = array(
			'by'     => $user_id,
			'at'     => gmdate( 'Y-m-d H:i:s' ),
			'fields' => $changed,
		);
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $wpdb->prefix . 'wpss_orders', array( 'billing_address' => wp_json_encode( $after ) ), array( 'id' => $order_id ) );
		OrderService::write_meta_keys( $order_id, array( 'billing_revisions' => $revisions ) );

		/**
		 * Fires when an owner revises the buyer's details on an issued invoice.
		 *
		 * @since 2.1.0
		 *
		 * @param int                   $order_id Order ID.
		 * @param array<string, string> $before   The buyer block before.
		 * @param array<string, string> $after    The buyer block now.
		 * @param int                   $user_id  Who revised it.
		 */
		do_action( 'wpss_order_billing_revised', $order_id, $before, $after, $user_id );

		return $after;
	}

	/**
	 * When the invoice was last revised (UTC), or ''.
	 *
	 * @param object $order Order row or model.
	 * @return string
	 */
	public static function revised_at( object $order ): string {
		$revisions = self::meta( $order )['billing_revisions'] ?? array();
		$revisions = is_array( $revisions ) ? $revisions : array();
		$last      = end( $revisions );

		return is_array( $last ) ? (string) ( $last['at'] ?? '' ) : '';
	}

	/**
	 * Serve ?wpss_invoice=<id> to the order's buyer, vendor, an admin or a shop manager.
	 *
	 * @return void
	 */
	public function maybe_render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only page, access checked below.
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order_id = absint( wp_unslash( $_GET[ self::QUERY_ARG ] ) );

		if ( ! is_user_logged_in() ) {
			auth_redirect();
		}

		$order = $order_id ? wpss_get_order( $order_id ) : null;
		if ( ! $order || ! wpss_user_can_view_order( $order ) ) {
			wp_die( esc_html__( 'This invoice is not available to you.', 'wp-sell-services' ), esc_html__( 'Invoice', 'wp-sell-services' ), array( 'response' => 403 ) );
		}
		if ( ! self::has_invoice( $order ) ) {
			// Only someone who may see the order learns it has no invoice (unpaid, a test sale, a shop's order).
			wp_die( esc_html__( 'This order has no invoice.', 'wp-sell-services' ), esc_html__( 'Invoice', 'wp-sell-services' ), array( 'response' => 404 ) );
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page-cache convention.
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );

		wpss_get_template( 'order/invoice.php', array( 'wpss_order' => $order ) );
		exit;
	}
}
