<?php
/**
 * Standalone Order Provider
 *
 * @package WPSellServices\Integrations\Standalone
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Integrations\Standalone;

defined( 'ABSPATH' ) || exit;

use WPSellServices\Integrations\Contracts\OrderProviderInterface;
use WPSellServices\Models\ServiceOrder;
use WPSellServices\Models\ServiceItem;
use WPSellServices\Services\CommissionService;

/**
 * Order provider for standalone mode.
 *
 * @since 1.0.0
 */
class StandaloneOrderProvider implements OrderProviderInterface {

	/**
	 * Create service order from payment.
	 *
	 * @param array $order_data Order data.
	 * @return ServiceOrder|null
	 */
	public function create_order( array $order_data ): ?ServiceOrder {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		$service = wpss_get_service( (int) $order_data['service_id'] );

		if ( ! $service ) {
			return null;
		}

		// Calculate totals.
		$subtotal     = (float) ( $order_data['subtotal'] ?? 0 );
		$addons_total = (float) ( $order_data['addons_total'] ?? 0 );
		$total        = $subtotal + $addons_total;

		/*
		 * Apply tax through the shared helper.
		 *
		 * This block used to compute it inline, as did the checkout display and
		 * the multi-item checkout, while CheckoutIntentService - the amount the
		 * gateway actually charges - applied none at all. Four sites, one of
		 * them silently missing, which is how a buyer was shown $100.30 and
		 * charged $85.00 (Basecamp 10254444011).
		 *
		 * The filter and both branches live in wpss_calculate_tax() now, so the
		 * displayed total, the charged amount and this order row are the same
		 * arithmetic by construction.
		 */
		$tax = wpss_calculate_tax( (float) $total, (int) $service->vendor_id, (int) $service->id, (int) ( $order_data['customer_id'] ?? 0 ) );

		$tax_rate   = (float) $tax['rate'];
		$tax_amount = (float) $tax['amount'];
		$total      = (float) $tax['total'];

		// Snapshot the package data at order creation time so it's immune to later edits.
		$package_snapshot = null;
		// package_id is an index, so 0 is a real package. isset(), not empty().
		if ( isset( $order_data['package_id'] ) && '' !== $order_data['package_id'] ) {
			$packages = get_post_meta( $service->id, '_wpss_packages', true ) ?: [];
			if ( isset( $packages[ $order_data['package_id'] ] ) ) {
				$package_snapshot = $packages[ $order_data['package_id'] ];
			}
		}

		// Get delivery info. Revisions default to the package the buyer bought
		// (-1 = unlimited): no checkout path passes them explicitly, so every
		// standalone order stored 0 and the buyer could never request one
		// (Basecamp 10264292240).
		$delivery_days = (int) ( $order_data['delivery_days'] ?? 7 );
		$revisions     = (int) ( $order_data['revisions'] ?? ( $package_snapshot['revisions'] ?? 0 ) );

		// Compute the commission breakdown through the single authority so the
		// value PERSISTED here (read later by the Stripe Connect split at payment
		// time) already reflects per-vendor rates, tiered rules, plan overrides
		// and flat fees — instead of a divergent local round( base * rate / 100 ).
		// Pre-tax base so vendors aren't charged fees on tax.
		$commission_base = (float) $tax['net'];
		$order_context   = (object) array(
			'id'         => 0,
			'vendor_id'  => (int) $service->vendor_id,
			'service_id' => (int) $service->id,
		);
		$breakdown       = CommissionService::compute_breakdown( (float) $commission_base, $order_context );
		$commission_rate = $breakdown['commission_rate'];
		$platform_fee    = $breakdown['platform_fee'];
		$vendor_earnings = $breakdown['vendor_earnings'];

		/**
		 * Filters order data before database insertion.
		 *
		 * Allows modification of order data before the order is created.
		 *
		 * @since 1.4.0
		 *
		 * @param array $order_data Raw order data from the checkout flow.
		 */
		$order_data = apply_filters( 'wpss_pre_create_order', $order_data );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$table,
			[
				'order_number'       => wpss_generate_order_number(),
				'customer_id'        => (int) $order_data['customer_id'],
				'vendor_id'          => $service->vendor_id,
				'service_id'         => $service->id,
				// Storing NULL for index 0 lost the package on every order of a
				// service's first package - only a genuinely absent value is NULL.
				'package_id'         => ( isset( $order_data['package_id'] ) && '' !== $order_data['package_id'] ) ? (int) $order_data['package_id'] : null,
				'addons'             => wp_json_encode( $order_data['addons'] ?? [] ),
				'platform'           => 'standalone',
				'platform_order_id'  => null,
				'platform_item_id'   => null,
				'subtotal'           => $subtotal,
				'addons_total'       => $addons_total,
				'total'              => $total,
				'currency'           => $order_data['currency'] ?? wpss_get_currency(),
				'status'             => ServiceOrder::STATUS_PENDING_PAYMENT,
				'payment_method'     => $order_data['payment_method'] ?? null,
				'payment_status'     => 'pending',
				'revisions_included' => $revisions,
				'commission_rate'    => $commission_rate,
				'platform_fee'       => $platform_fee,
				'vendor_earnings'    => $vendor_earnings,
				'created_at'         => wpss_order_timestamp( 'created_at' ),
				'updated_at'         => wpss_order_timestamp( 'updated_at' ),
				'meta'               => wp_json_encode(
					array_filter(
						[
							...wpss_order_tax_meta(
								(float) $tax_rate,
								(float) $tax_amount,
								(bool) $tax['included'],
								(string) ( $tax['label'] ?? '' ),
								array(
									'tax_components' => $tax['components'],
									'tax_country'    => $tax['country'],
									'tax_state'      => $tax['state'],
									'tax_exemption'  => $tax['exemption'] ?? '',
									'tax_number'     => $tax['tax_number'] ?? '',
									'vat_status'     => $tax['vat_status'] ?? '',
									'vat_checked_at' => $tax['vat_checked_at'] ?? '',
								)
							),
							'package_snapshot' => $package_snapshot,
						]
					)
				),
			],
			[ '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%f', '%f', '%f', '%s', '%s', '%s', '%s', '%d', '%f', '%f', '%f', '%s', '%s', '%s' ]
		);

		$order_id = (int) $wpdb->insert_id;

		if ( $order_id ) {
			wpss_after_order_created( $order_id, $order_data );
		}

		return $order_id ? wpss_get_order( $order_id ) : null;
	}

	/**
	 * Create multiple orders from cart items after a shared payment completes.
	 *
	 * Each item becomes its own independent order. They all share the same
	 * transaction_id so the payment can be reconciled if needed.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $cart_items      Cart items from user meta.
	 * @param string $payment_method  Payment method used (e.g. 'stripe', 'paypal', 'offline').
	 * @param string $transaction_id  Shared transaction / payment-intent ID.
	 * @param int    $customer_id     Buyer user ID.
	 * @return int[] Array of created order IDs.
	 */
	public function create_orders_from_cart( array $cart_items, string $payment_method, string $transaction_id, int $customer_id ): array {
		$order_ids = array();

		foreach ( $cart_items as $item ) {
			$service_id = (int) ( $item['service_id'] ?? 0 );
			$package_id = (int) ( $item['package_id'] ?? 0 );
			$quantity   = max( 1, (int) ( $item['quantity'] ?? 1 ) );

			if ( ! $service_id ) {
				continue;
			}

			/*
			 * The backstop at the money boundary.
			 *
			 * Every rail should already have read the cart through
			 * wpss_get_user_cart(), which drops what cannot be sold. This is
			 * the last place before a paid order exists, and it is reached by
			 * four callers (two gateways, the REST cart route and the CLI test
			 * flow), so it refuses here too rather than trusting all four to
			 * keep doing the right thing. A line reaching this point is a rail
			 * that bypassed the guard, which is worth saying out loud.
			 */
			$unavailable = wpss_service_unavailable_reason( $service_id );

			if ( '' !== $unavailable ) {
				error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					sprintf(
						'WPSS: refused to create an order for service %d - %s. The cart was read without wpss_get_user_cart().',
						$service_id,
						$unavailable
					)
				);
				continue;
			}

			// Determine package price from live post meta so we never trust client-side values.
			// Priced from ids by the one line pricer - never from the prices
			// the cart stored when the item was added.
			$line = \WPSellServices\Checkout\CheckoutIntentService::price_service_line( $service_id, $package_id, $quantity, $item['addons'] ?? array(), $customer_id );

			if ( is_wp_error( $line ) ) {
				continue;
			}

			$package_id   = (int) $line['package_id'];
			$subtotal     = (float) $line['subtotal'];
			$addons_total = (float) $line['addons_total'];
			$item_addons  = $line['addons'];

			$order = $this->create_order(
				array(
					'service_id'     => $service_id,
					'package_id'     => $package_id,
					'quantity'       => $quantity,
					'customer_id'    => $customer_id,
					'subtotal'       => $subtotal,
					'addons'         => $item_addons,
					'addons_total'   => $addons_total,
					'currency'       => wpss_get_currency(),
					'payment_method' => $payment_method,
					'transaction_id' => $transaction_id,
				)
			);

			if ( $order ) {
				$order_ids[] = $order->id;
			}
		}

		return $order_ids;
	}

	/**
	 * Create service order from platform order (not used in standalone).
	 *
	 * @param int $platform_order_id Platform order ID.
	 * @return ServiceOrder|null
	 */
	public function create_from_platform_order( int $platform_order_id ): ?ServiceOrder {
		return null;
	}

	/**
	 * Get service order by platform order ID (not used in standalone).
	 *
	 * @param int $platform_order_id Platform order ID.
	 * @return ServiceOrder|null
	 */
	public function get_by_platform_order( int $platform_order_id ): ?ServiceOrder {
		return null;
	}

	/**
	 * Sync order status with platform (not used in standalone).
	 *
	 * @param ServiceOrder $order Service order.
	 * @return bool
	 */
	public function sync_status( ServiceOrder $order ): bool {
		return true;
	}

	/**
	 * Get payment status.
	 *
	 * @param ServiceOrder $order Service order.
	 * @return string
	 */
	public function get_payment_status( ServiceOrder $order ): string {
		return $order->payment_status;
	}

	/*
	 * NOTE: there is deliberately no process_refund() here.
	 *
	 * One used to exist with zero callers. It duplicated
	 * OrderWorkflowManager::attempt_payment_refund() — resolve the gateway from
	 * wpss_payment_gateways, call its process_refund() — but WITHOUT that
	 * method's payment_status guard against refunding twice, without the audit
	 * log write, and without updating the order. Anyone "reusing" it would have
	 * reintroduced the double-refund the guard exists to prevent.
	 *
	 * Refunds go through OrderWorkflowManager, which owns the guard, the audit
	 * trail and the vendor-earnings reversal.
	 */

	/**
	 * Get orders URL.
	 *
	 * @return string
	 */
	public function get_orders_url(): string {
		return wpss_get_dashboard_url( 'orders' );
	}

	/**
	 * Get single order view URL.
	 *
	 * @param ServiceOrder $order Service order.
	 * @return string
	 */
	public function get_order_url( ServiceOrder $order ): string {
		return wpss_get_order_url( $order->id );
	}

	/**
	 * Mark order as paid.
	 *
	 * @param int    $order_id       Order ID.
	 * @param string $transaction_id Transaction ID.
	 * @param string $payment_method Payment method.
	 * @return bool
	 */
	public function mark_as_paid( int $order_id, string $transaction_id, string $payment_method ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		// Get current order.
		$order = wpss_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		// Gateways retry webhooks. A second mark-as-paid on an already-paid
		// order must not reset paid_at / transaction_id, re-fire the status
		// hooks, or resend the "new order" notifications.
		// A refunded payment is final too: a replayed "succeeded" event must not
		// reopen a refunded order and credit the vendor again (Basecamp 10372723087).
		if ( in_array( $order->payment_status ?? '', array( 'paid', 'refunded', 'partially_refunded' ), true ) ) {
			wpss_log( sprintf( 'mark_as_paid ignored for order #%d: payment already %s (incoming transaction %s)', $order_id, $order->payment_status, $transaction_id ) );
			return true;
		}

		// A cancelled or refunded order is closed. Marking it paid revived a declined milestone
		// phase under a completed parent when a stale store link was still paid. The payment
		// is announced instead, so the owner can refund it.
		if ( in_array( $order->status ?? '', array( ServiceOrder::STATUS_CANCELLED, ServiceOrder::STATUS_REFUNDED ), true ) ) {
			wpss_log( sprintf( 'mark_as_paid refused for order #%d: it is %s (incoming transaction %s)', $order_id, $order->status, $transaction_id ), 'warning' );

			/**
			 * Fires when a payment arrives for an order that is already closed.
			 *
			 * @since 1.9.0
			 *
			 * @param int    $order_id       WPSS order ID.
			 * @param string $transaction_id Gateway transaction.
			 * @param string $payment_method Gateway slug.
			 */
			do_action( 'wpss_payment_for_closed_order', $order_id, $transaction_id, $payment_method );

			return false;
		}

		// Sub-order platforms (tip, extension, milestone) do NOT go through
		// the requirements workflow — they have their own service handler
		// wired to `wpss_order_paid` which credits the vendor wallet and
		// flips the sub-order straight to its correct terminal / in_progress
		// state. Running them through the generic pending_requirements
		// transition here caused two problems:
		// 1. A brief pending_requirements status flicker fired the wrong
		// "new order received" email to buyer + vendor.
		// 2. The sub-order's final status update (e.g. completed for tips)
		// then had to re-fire status-change hooks for a status the
		// subscriber thought had already been reached.
		// Treating sub-orders as paid-only (no status transition here) keeps
		// the money + notification path clean — the service handler for
		// each platform is the authority on what state the sub-order ends
		// up in.
		$is_sub_order = in_array(
			$order->platform ?? '',
			array(
				\WPSellServices\Services\TippingService::ORDER_TYPE,
				\WPSellServices\Services\ExtensionOrderService::ORDER_TYPE,
				\WPSellServices\Services\MilestoneService::ORDER_TYPE,
			),
			true
		);

		$update_data = array(
			'payment_status' => 'paid',
			'payment_method' => $payment_method,
			'transaction_id' => $transaction_id,
			'paid_at'        => wpss_order_timestamp( 'paid_at', $order_id ),
			'updated_at'     => wpss_order_timestamp( 'updated_at', $order_id ),
		);

		// Snapshot the buyer's billing address AT PAYMENT TIME. The profile
		// holds the current address; the order holds the one that was billed,
		// so editing the profile later cannot rewrite past invoices. Same split
		// WooCommerce uses between billing_* on the user and _billing_* on the
		// order.
		//
		// Only written when it is not already set — a re-run of mark_as_paid()
		// must not overwrite the address the buyer actually paid under.
		if ( empty( $order->billing_address ) ) {
			// Every saved field, the tax number included: the invoice prints this copy (InvoiceService::buyer()).
			$billing = wpss_billing_snapshot( (int) $order->customer_id );

			if ( ! empty( array_filter( $billing ) ) ) {
				$update_data['billing_address'] = wp_json_encode( $billing );
			}
		}

		// What was bought is frozen with the payment, before the status hooks below, so the new-order
		// emails and notices already know a digital product is a download (Basecamp 10553849784).
		if ( ! $is_sub_order && wpss_service_type_supports( (int) $order->service_id, 'file' ) ) {
			$update_data['meta'] = wp_json_encode( array_merge( $order->meta, array( 'service_type' => 'digital' ) ) );
		}

		// A service with no requirement questions starts at once; the others wait for the buyer.
		$paid_status = ServiceOrder::STATUS_PENDING_REQUIREMENTS;

		if ( ! $is_sub_order && ! wpss_order_needs_requirements( $order ) ) {
			$paid_status               = ServiceOrder::STATUS_IN_PROGRESS;
			$update_data['started_at'] = $update_data['paid_at'];
		}

		if ( ! $is_sub_order ) {
			$update_data['status'] = $paid_status;

			// Calculate delivery deadline only if not already set (e.g., by convert_to_order).
			if ( empty( $order->delivery_deadline ) ) {
				// The same count the real deadline uses once requirements are in,
				// so the placeholder shown until then does not promise a
				// different day (Express, add-on days).
				$delivery_days = ( new \WPSellServices\Services\OrderService() )->get_delivery_days( $order );

				$deadline                         = new \DateTimeImmutable( '+' . $delivery_days . ' days' );
				$update_data['delivery_deadline'] = $deadline->format( 'Y-m-d H:i:s' );
				$update_data['original_deadline'] = $deadline->format( 'Y-m-d H:i:s' );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$table,
			$update_data,
			array(
				'id'             => $order_id,
				// Uncast: a legacy NULL becomes `IS NULL`; (string) matched 0 rows and reported the charge unconfirmed.
				'payment_status' => $order->payment_status,
			)
		);

		// Another request recorded this payment between our read and this write
		// (a webhook and the return page together): it already fired the hooks,
		// so this one stays silent and reports what is true now.
		if ( 0 === $result ) {
			$now = wpss_get_order( $order_id );

			return $now && in_array( (string) $now->payment_status, array( 'paid', 'partially_refunded', 'refunded' ), true );
		}

		if ( $result ) {
			// A sandbox sale is no sale: frozen now, so it never gets an invoice number or counts in the tax report.
			$gateway = wpss()->get_payment_gateway( (string) $payment_method );
			if ( $gateway && \WPSellServices\Integrations\Gateways\AbstractPaymentGateway::gateway_in_test_mode( $gateway ) ) {
				\WPSellServices\Services\OrderService::write_meta_keys( $order_id, array( 'test_mode' => true ) );
			}
			// Numbered before the status hooks below send the paid emails, so they print the same number as the page.
			\WPSellServices\Services\InvoiceService::assign( $order_id );

			// Fire status-change hooks only for real service orders. Sub-orders
			// manage their own lifecycle via their service handler on wpss_order_paid.
			if ( ! $is_sub_order ) {
				do_action( 'wpss_order_status_changed', $order_id, $paid_status, ServiceOrder::STATUS_PENDING_PAYMENT );
				if ( ServiceOrder::STATUS_IN_PROGRESS === $paid_status ) {
					do_action( 'wpss_order_status_in_progress', $order_id, ServiceOrder::STATUS_PENDING_PAYMENT );
				} else {
					do_action( 'wpss_order_status_pending_requirements', $order_id, ServiceOrder::STATUS_PENDING_PAYMENT );
				}
			}

			/**
			 * Fires when an order is marked as paid.
			 *
			 * @param int    $order_id       Order ID.
			 * @param string $transaction_id Transaction ID.
			 */
			do_action( 'wpss_order_paid', $order_id, $transaction_id );
		}

		return (bool) $result;
	}

	/**
	 * Get order by WPSS order ID.
	 *
	 * @param int $order_id WPSS order ID.
	 * @return ServiceOrder|null
	 */
	public function get_order( int $order_id ): ?ServiceOrder {
		return wpss_get_order( $order_id );
	}

	/**
	 * Get order item by platform item ID.
	 *
	 * @param int $item_id Item ID (same as order ID in standalone).
	 * @return ServiceItem|null
	 */
	public function get_order_item( int $item_id ): ?ServiceItem {
		$order = $this->get_order( $item_id );

		if ( ! $order ) {
			return null;
		}

		$item             = new ServiceItem();
		$item->id         = $order->id;
		$item->item_id    = $order->id;
		$item->order_id   = $order->id;
		$item->service_id = $order->service_id;
		$item->package_id = $order->package_id ?? 0;
		$item->vendor_id  = $order->vendor_id;
		$item->price      = (float) $order->subtotal;
		$item->total      = (float) $order->total;
		$item->quantity   = 1;

		return $item;
	}

	/**
	 * Get orders for a customer.
	 *
	 * @param int   $user_id Customer user ID.
	 * @param array $args    Query arguments.
	 * @return ServiceOrder[]
	 */
	public function get_customer_orders( int $user_id, array $args = [] ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		$defaults = [
			'limit'  => 20,
			'offset' => 0,
			'status' => '',
		];
		$args     = wp_parse_args( $args, $defaults );

		// No platform filter: this is THE marketplace order list, not a per-rail
		// view. A third-party plugin (WooCommerce, EDD, ...) is only the payment
		// processor - the order is ours either way. Filtering by platform meant a
		// buyer saw only the orders whose processor happened to match the rail the
		// site is on TODAY, so switching rails made past orders disappear from
		// their account. `platform` still records which processor took the money.
		$where = $wpdb->prepare( 'WHERE customer_id = %d', $user_id );

		if ( ! empty( $args['status'] ) ) {
			$where .= $wpdb->prepare( ' AND status = %s', $args['status'] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} {$where} ORDER BY created_at DESC LIMIT %d OFFSET %d",
				$args['limit'],
				$args['offset']
			)
		);

		return array_map( [ ServiceOrder::class, 'from_db' ], $rows ?: [] );
	}

	/**
	 * Get orders for a vendor.
	 *
	 * @param int   $vendor_id Vendor user ID.
	 * @param array $args      Query arguments.
	 * @return ServiceOrder[]
	 */
	public function get_vendor_orders( int $vendor_id, array $args = [] ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wpss_orders';

		$defaults = [
			'limit'  => 20,
			'offset' => 0,
			'status' => '',
		];
		$args     = wp_parse_args( $args, $defaults );

		// Same as get_customer_orders(): one marketplace list, no per-rail filter.
		$where = $wpdb->prepare( 'WHERE vendor_id = %d', $vendor_id );

		if ( ! empty( $args['status'] ) ) {
			$where .= $wpdb->prepare( ' AND status = %s', $args['status'] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} {$where} ORDER BY created_at DESC LIMIT %d OFFSET %d",
				$args['limit'],
				$args['offset']
			)
		);

		return array_map( [ ServiceOrder::class, 'from_db' ], $rows ?: [] );
	}

	/**
	 * Check if order contains service items.
	 *
	 * In standalone mode, all orders are service orders.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public function has_sellable_items( int $order_id ): bool {
		$order = $this->get_order( $order_id );
		return $order !== null;
	}

	/**
	 * Get all service items from an order.
	 *
	 * In standalone mode, each order has one service item.
	 *
	 * @param int $order_id Order ID.
	 * @return ServiceItem[]
	 */
	public function get_sellable_items( int $order_id ): array {
		$item = $this->get_order_item( $order_id );
		return $item ? [ $item ] : [];
	}

	/**
	 * Ensure order meta table exists.
	 *
	 * @return void
	 */
	private function maybe_create_meta_table(): void {
		if ( get_option( 'wpss_order_meta_table_version' ) === '1.0' ) {
			return;
		}

		global $wpdb;
		$table           = $wpdb->prefix . 'wpss_order_meta';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE IF NOT EXISTS {$table} (
			meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			meta_key varchar(255) NOT NULL,
			meta_value longtext,
			PRIMARY KEY (meta_id),
			KEY order_id (order_id),
			KEY meta_key (meta_key(191))
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( 'wpss_order_meta_table_version', '1.0' );
	}

	/**
	 * Update order item meta.
	 *
	 * @param int    $item_id Item ID (same as order ID).
	 * @param string $key     Meta key.
	 * @param mixed  $value   Meta value.
	 * @return bool
	 */
	public function update_item_meta( int $item_id, string $key, mixed $value ): bool {
		$this->maybe_create_meta_table();

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_order_meta';

		// Check if meta exists.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_id FROM {$table} WHERE order_id = %d AND meta_key = %s LIMIT 1",
				$item_id,
				$key
			)
		);

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (bool) $wpdb->update(
				$table,
				[ 'meta_value' => maybe_serialize( $value ) ],
				[ 'meta_id' => $existing ]
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return (bool) $wpdb->insert(
			$table,
			[
				'order_id'   => $item_id,
				'meta_key'   => $key,
				'meta_value' => maybe_serialize( $value ),
			]
		);
	}

	/**
	 * Get order item meta.
	 *
	 * @param int    $item_id Item ID (same as order ID).
	 * @param string $key     Meta key.
	 * @param bool   $single  Return single value.
	 * @return mixed
	 */
	public function get_item_meta( int $item_id, string $key, bool $single = true ): mixed {
		$this->maybe_create_meta_table();

		global $wpdb;
		$table = $wpdb->prefix . 'wpss_order_meta';

		if ( $single ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$value = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_value FROM {$table} WHERE order_id = %d AND meta_key = %s LIMIT 1",
					$item_id,
					$key
				)
			);

			return $value ? maybe_unserialize( $value ) : '';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$table} WHERE order_id = %d AND meta_key = %s",
				$item_id,
				$key
			)
		);

		return array_map( 'maybe_unserialize', $rows ?: [] );
	}

	/**
	 * Get customer data from order.
	 *
	 * @param int $order_id Order ID.
	 * @return array{id: int, email: string, name: string}|null
	 */
	public function get_customer_data( int $order_id ): ?array {
		$order = $this->get_order( $order_id );

		if ( ! $order ) {
			return null;
		}

		$user = get_userdata( $order->customer_id );

		if ( ! $user ) {
			return null;
		}

		return [
			'id'    => $user->ID,
			'email' => $user->user_email,
			'name'  => $user->display_name,
		];
	}

	/**
	 * Handle order completion callback.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function handle_order_complete( int $order_id ): void {
		$order = $this->get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		/**
		 * Fires when a standalone order is completed.
		 *
		 * @param ServiceOrder $order The completed order.
		 */
		do_action( 'wpss_standalone_order_complete', $order );
	}
}
