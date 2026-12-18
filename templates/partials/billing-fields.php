<?php
/**
 * Billing details block.
 *
 * OWNED BY US, NOT BY THE GATEWAY. Rendered as its own section above the
 * payment block, from wpss_get_billing_fields(), so it is identical whether the
 * buyer pays by Stripe, PayPal, Razorpay or WooCommerce. The gateway is handed
 * these values at confirm time; it never renders or owns them.
 *
 * Stripe's Address Element was used here originally and was wrong: it rendered
 * inside the card iframe, only appeared for Stripe, and has no company or tax
 * number field — so the GST an invoice needs could not be collected at all.
 *
 * Collapses to a one-line summary when the profile is already complete, which
 * is the whole point: a returning buyer enters card details and nothing else.
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/partials/billing-fields.php
 *
 * @package WPSellServices
 * @since   1.2.3
 * @version 2.1.0
 *
 * @var array<string,string> $wpss_billing  Current values (profile or posted).
 * @var bool                 $wpss_complete Whether every required field is set.
 * @var bool                 $wpss_optional Profile use: nothing is required there,
 *                                          so a member without an address can
 *                                          still save the rest of the form.
 *                                          Checkout requires the fields.
 * @var bool                 $wpss_card     Render as a .wpss-card like the other
 *                                          checkout sections (default). The
 *                                          profile form passes false.
 */

defined( 'ABSPATH' ) || exit;

$wpss_billing  = isset( $wpss_billing ) && is_array( $wpss_billing ) ? $wpss_billing : wpss_get_billing_address();
$wpss_complete = isset( $wpss_complete ) ? (bool) $wpss_complete : wpss_is_billing_address_complete( $wpss_billing );
$wpss_fields   = wpss_get_billing_fields();
$wpss_card     = $wpss_card ?? true;

// One-line summary for the collapsed state.
$wpss_summary_name = trim( ( $wpss_billing['billing_first_name'] ?? '' ) . ' ' . ( $wpss_billing['billing_last_name'] ?? '' ) );
$wpss_summary_addr = array_filter(
	array(
		$wpss_billing['billing_address_1'] ?? '',
		$wpss_billing['billing_city'] ?? '',
		$wpss_billing['billing_state'] ?? '',
		$wpss_billing['billing_postcode'] ?? '',
		// Readable name, not the stored ISO code — the collapsed summary was
		// showing "US" where the order view shows "United States", and the
		// buyer confirming their address at checkout is exactly who should not
		// have to recognise a country code.
		! empty( $wpss_billing['billing_country'] )
			? wpss_get_country_name( (string) $wpss_billing['billing_country'] )
			: '',
	)
);
?>
<section class="wpss-billing<?php echo $wpss_card ? ' wpss-card' : ''; ?>" data-wpss-billing data-complete="<?php echo $wpss_complete ? '1' : '0'; ?>" data-state-required="<?php echo ! empty( $wpss_fields['billing_state']['required'] ) && empty( $wpss_optional ) ? '1' : '0'; ?>">
	<div class="wpss-billing__header<?php echo $wpss_card ? ' wpss-card__header' : ''; ?>">
		<h3 class="wpss-billing__title<?php echo $wpss_card ? ' wpss-card__title' : ''; ?>"><?php esc_html_e( 'Billing details', 'wp-sell-services' ); ?></h3>
		<?php if ( $wpss_complete ) : ?>
			<button type="button" class="wpss-btn wpss-btn--link wpss-billing__edit" data-wpss-billing-edit>
				<?php esc_html_e( 'Edit', 'wp-sell-services' ); ?>
			</button>
		<?php endif; ?>
	</div>

	<div class="wpss-billing__body<?php echo $wpss_card ? ' wpss-card__body' : ''; ?>">
	<?php if ( $wpss_complete ) : ?>
		<div class="wpss-billing__summary" data-wpss-billing-summary>
			<strong><?php echo esc_html( $wpss_summary_name ); ?></strong>
			<?php if ( ! empty( $wpss_billing['billing_company'] ) ) : ?>
				<span class="wpss-billing__company"><?php echo esc_html( $wpss_billing['billing_company'] ); ?></span>
			<?php endif; ?>
			<span class="wpss-billing__address"><?php echo esc_html( implode( ', ', $wpss_summary_addr ) ); ?></span>
			<?php if ( ! empty( $wpss_billing['billing_email'] ) ) : ?>
				<?php // The receipt goes here. Collapsed, this was the one field the buyer could not see before paying, and billing-summary.php has always shown it (Basecamp 10240017373). ?>
				<span class="wpss-billing__contact"><?php echo esc_html( $wpss_billing['billing_email'] ); ?></span>
			<?php endif; ?>
			<?php if ( ! empty( $wpss_billing['billing_gst'] ) ) : ?>
				<span class="wpss-billing__gst">
					<?php
					printf(
						/* translators: %s: tax registration number */
						esc_html__( 'GST / VAT: %s', 'wp-sell-services' ),
						esc_html( $wpss_billing['billing_gst'] )
					);
					?>
				</span>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<div class="wpss-billing__form" data-wpss-billing-form <?php echo $wpss_complete ? 'hidden' : ''; ?>>
		<?php foreach ( $wpss_fields as $wpss_key => $wpss_field ) : ?>
			<?php
			$wpss_value = $wpss_billing[ $wpss_key ] ?? '';
			$wpss_id    = 'wpss-' . str_replace( '_', '-', $wpss_key );
			// A tax rule names a state for this country: the state decides the tax, so it is required here.
			if ( $wpss_card && 'billing_state' === $wpss_key && in_array( strtoupper( (string) ( $wpss_billing['billing_country'] ?? '' ) ), wpss_tax_state_rule_countries(), true ) ) {
				$wpss_field['required'] = true;
			}
			?>
			<div class="wpss-form-group wpss-billing__field wpss-billing__field--<?php echo esc_attr( $wpss_key ); ?>">
				<label for="<?php echo esc_attr( $wpss_id ); ?>">
					<?php echo esc_html( $wpss_field['label'] ); ?>
					<?php if ( ! empty( $wpss_field['required'] ) && empty( $wpss_optional ) ) : ?>
						<span class="wpss-required" aria-hidden="true">*</span>
					<?php endif; ?>
				</label>

				<?php if ( 'country' === $wpss_field['type'] ) : ?>
					<select id="<?php echo esc_attr( $wpss_id ); ?>"
						name="<?php echo esc_attr( $wpss_key ); ?>"
						class="wpss-input"
						autocomplete="<?php echo esc_attr( $wpss_field['autocomplete'] ); ?>"
						<?php echo ! empty( $wpss_field['required'] ) && empty( $wpss_optional ) ? 'required' : ''; ?>>
						<option value=""><?php esc_html_e( 'Select a country…', 'wp-sell-services' ); ?></option>
						<?php foreach ( wpss_get_countries() as $wpss_code => $wpss_label ) : ?>
							<option value="<?php echo esc_attr( $wpss_code ); ?>" <?php selected( $wpss_value, $wpss_code ); ?>>
								<?php echo esc_html( $wpss_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				<?php elseif ( 'billing_state' === $wpss_key && wpss_get_country_states( (string) ( $wpss_billing['billing_country'] ?? '' ) ) ) : ?>
					<?php // A list where the country's states are known: checkout.js swaps it when the country changes; on the profile, saving a new country drops the old state and the next view lists the new one. ?>
					<select id="<?php echo esc_attr( $wpss_id ); ?>"
						name="<?php echo esc_attr( $wpss_key ); ?>"
						class="wpss-input"
						autocomplete="<?php echo esc_attr( $wpss_field['autocomplete'] ); ?>"
						<?php echo ! empty( $wpss_field['required'] ) && empty( $wpss_optional ) ? 'required' : ''; ?>>
						<option value=""><?php esc_html_e( 'Select one', 'wp-sell-services' ); ?></option>
						<?php foreach ( wpss_get_country_states( (string) $wpss_billing['billing_country'] ) as $wpss_code => $wpss_label ) : ?>
							<option value="<?php echo esc_attr( $wpss_code ); ?>" <?php selected( strtoupper( (string) $wpss_value ), strtoupper( (string) $wpss_code ) ); ?>><?php echo esc_html( $wpss_label ); ?></option>
						<?php endforeach; ?>
					</select>
				<?php else : ?>
					<input type="<?php echo esc_attr( $wpss_field['type'] ); ?>"
						id="<?php echo esc_attr( $wpss_id ); ?>"
						name="<?php echo esc_attr( $wpss_key ); ?>"
						class="wpss-input"
						value="<?php echo esc_attr( $wpss_value ); ?>"
						autocomplete="<?php echo esc_attr( $wpss_field['autocomplete'] ); ?>"
						<?php echo ! empty( $wpss_field['required'] ) && empty( $wpss_optional ) ? 'required' : ''; ?>>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
	</div>
	</div>
</section>
