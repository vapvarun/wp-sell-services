<?php
/**
 * Template: Order Requirements
 *
 * Displays the requirements form for buyers to submit after purchase.
 * Uses CSS classes from orders.css design system.
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/order/order-requirements.php
 *
 * @package WPSellServices\Templates
 * @since   1.0.0
 * @version 2.1.1
 *
 * @var int $order_id Order ID passed from parent template.
 *
 * The form itself is templates/order/requirements-form.php, shared with the
 * order page so there is one requirements form.
 *
 * Available Hooks:
 * - wpss_before_requirements_form
 * - wpss_after_requirements_form
 */

defined( 'ABSPATH' ) || exit;

wpss_enqueue_style( 'wpss-orders', 'assets/css/orders.css' );

if ( empty( $order_id ) ) {
	return;
}

$order = wpss_get_order( $order_id );

if ( ! $order ) {
	echo '<div class="wpss-notice wpss-notice--error">' . esc_html__( 'Order not found.', 'wp-sell-services' ) . '</div>';
	return;
}

$user_id     = get_current_user_id();
$is_customer = (int) $order->customer_id === $user_id;

// Only customers can submit requirements.
if ( ! $is_customer && ! current_user_can( 'manage_options' ) ) {
	echo '<div class="wpss-notice wpss-notice--error">' . esc_html__( 'You do not have permission to view this page.', 'wp-sell-services' ) . '</div>';
	return;
}

// Nothing to fill in (the service asks nothing, or it was already sent): show the order. Checkout sends every buyer
// here, and the theme header is already printed, so a redirect would leave a broken page.
if ( ! in_array( $order->status, array( 'pending_requirements', 'pending_payment' ), true ) ) {
	include wpss_locate_template( 'order/order-view.php' );
	return;
}

$service = $order->service_id ? get_post( $order->service_id ) : null;

$order_title = wpss_get_order_title( $order );
$vendor      = get_userdata( $order->vendor_id );

/**
 * Hook: wpss_before_requirements_form
 *
 * Fires before the requirements form is displayed.
 *
 * @since 1.0.0
 *
 * @param object $order Order object.
 */
do_action( 'wpss_before_requirements_form', $order );
?>

<div class="wpss-requirements-page">
	<div class="wpss-requirements-page__header">
		<h1 class="wpss-requirements-page__title"><?php echo esc_html( wpss_brief_action_label( $order ) ); ?></h1>
		<p class="wpss-requirements-page__intro">
			<?php
			printf(
				$order->is_request_order()
					/* translators: %s: vendor name */
					? esc_html__( 'This is the brief from your request. Check it, add what is missing, and confirm it so %s can start.', 'wp-sell-services' )
					/* translators: %s: vendor name */
					: esc_html__( 'Please provide the information %s needs to start working on your order.', 'wp-sell-services' ),
				esc_html( wpss_get_member_display_name( (int) $order->vendor_id ) )
			);
			?>
		</p>
	</div>

	<div class="wpss-requirements-page__layout">
		<div class="wpss-requirements-page__main">
			<!-- Order Summary -->
			<div class="wpss-requirements-page__summary">
				<?php if ( $service && has_post_thumbnail( $service->ID ) ) : ?>
					<img src="<?php echo esc_url( get_the_post_thumbnail_url( $service->ID, 'thumbnail' ) ); ?>"
						alt="<?php echo esc_attr( $service->post_title ); ?>"
						class="wpss-requirements-page__summary-thumb">
				<?php endif; ?>
				<div class="wpss-requirements-page__summary-info">
					<h3 class="wpss-requirements-page__summary-title"><?php echo esc_html( '' !== $order_title ? $order_title : __( 'Service', 'wp-sell-services' ) ); ?></h3>
					<p class="wpss-requirements-page__summary-order">
						<?php
						printf(
							/* translators: %s: order number */
							esc_html__( 'Order #%s', 'wp-sell-services' ),
							esc_html( $order->order_number )
						);
						?>
					</p>
				</div>
			</div>

			<?php require wpss_locate_template( 'order/requirements-form.php' ); ?>
		</div>

		<aside class="wpss-requirements-page__sidebar">
			<!-- Order Details -->
			<div class="wpss-order-card">
				<div class="wpss-order-card__header">
					<h4 class="wpss-order-card__title"><?php esc_html_e( 'Order details', 'wp-sell-services' ); ?></h4>
				</div>
				<div class="wpss-order-card__body">
					<dl class="wpss-order-card__list">
						<dt><?php esc_html_e( 'Order number', 'wp-sell-services' ); ?></dt>
						<dd><?php echo esc_html( $order->order_number ); ?></dd>

						<dt><?php esc_html_e( 'Total', 'wp-sell-services' ); ?></dt>
						<dd><strong><?php echo esc_html( wpss_format_price( wpss_get_order_worth( $order ), $order->currency ) ); ?></strong></dd>

						<?php $wpss_due_date = wpss_get_order_due_date( $order ); ?>
						<?php $wpss_days = ( new \WPSellServices\Services\OrderService() )->get_delivery_days( $order ); ?>
						<?php if ( $wpss_due_date ) : ?>
							<dt><?php esc_html_e( 'Expected delivery', 'wp-sell-services' ); ?></dt>
							<dd><?php echo esc_html( wpss_deadline_label( $wpss_due_date->getTimestamp() ) ); ?></dd>
						<?php elseif ( $wpss_days > 0 ) : ?>
							<dt><?php esc_html_e( 'Expected delivery', 'wp-sell-services' ); ?></dt>
							<dd>
								<?php
								/* translators: %d: number of days */
								echo esc_html( sprintf( _n( '%d day after you send this', '%d days after you send this', $wpss_days, 'wp-sell-services' ), $wpss_days ) );
								?>
							</dd>
						<?php endif; ?>
					</dl>
				</div>
			</div>

			<!-- Seller Info -->
			<?php if ( $vendor ) : ?>
				<div class="wpss-order-card">
					<div class="wpss-order-card__header">
						<h4 class="wpss-order-card__title"><?php esc_html_e( 'Your vendor', 'wp-sell-services' ); ?></h4>
					</div>
					<div class="wpss-order-card__body">
						<div class="wpss-order-card__user">
							<img src="<?php echo esc_url( (string) get_avatar_url( (int) $order->vendor_id, array( 'size' => 60 ) ) ); ?>"
								alt="<?php echo esc_attr( wpss_get_member_display_name( (int) $order->vendor_id ) ); ?>"
								class="wpss-order-card__avatar">
							<div class="wpss-order-card__user-info">
								<strong><?php echo esc_html( wpss_get_member_display_name( (int) $order->vendor_id ) ); ?></strong>
								<?php
								$wpss_vp       = wpss_get_vendor( (int) $order->vendor_id ); // Profile row: the _wpss_rating_* user meta is never written for vendors.
								$vendor_rating = $wpss_vp ? $wpss_vp->rating : 0.0;
								$vendor_count  = $wpss_vp ? $wpss_vp->review_count : 0;
								?>
								<?php if ( $vendor_count > 0 ) : ?>
									<span class="wpss-order-card__rating">
										<i data-lucide="star" class="wpss-icon wpss-icon--sm" aria-hidden="true"></i>
										<?php echo esc_html( number_format_i18n( $vendor_rating, 1 ) ); // not-money: a star rating ?>
										(<?php echo esc_html( $vendor_count ); ?>)
									</span>
								<?php endif; ?>
							</div>
						</div>
					</div>
				</div>
			<?php endif; ?>

			<!-- Help Box -->
			<div class="wpss-order-card wpss-order-card--info">
				<div class="wpss-order-card__header">
					<h4 class="wpss-order-card__title"><?php esc_html_e( 'Need help?', 'wp-sell-services' ); ?></h4>
				</div>
				<div class="wpss-order-card__body">
					<p><?php esc_html_e( 'Be as detailed as possible so the vendor can deliver exactly what you need.', 'wp-sell-services' ); ?></p>
					<ul>
						<li><?php esc_html_e( 'Include all relevant information', 'wp-sell-services' ); ?></li>
						<li><?php esc_html_e( 'Attach reference files if helpful', 'wp-sell-services' ); ?></li>
						<li><?php esc_html_e( 'Mention any specific preferences', 'wp-sell-services' ); ?></li>
					</ul>
				</div>
			</div>
		</aside>
	</div>
</div>

<?php
/**
 * Hook: wpss_after_requirements_form
 *
 * Fires after the requirements form is displayed.
 *
 * @since 1.0.0
 *
 * @param object $order Order object.
 */
do_action( 'wpss_after_requirements_form', $order );
