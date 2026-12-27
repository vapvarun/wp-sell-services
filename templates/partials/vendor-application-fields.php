<?php
/**
 * The two optional questions a member answers when applying to sell.
 *
 * Shown on the dashboard's Start selling panels, the public Become a vendor page and its sign-up form when
 * "Ask applicants what they sell" is on; saved to the vendor profile the owner reviews. The site owner joining
 * their own marketplace is never asked.
 *
 * Override: {theme}/wp-sell-services/partials/vendor-application-fields.php
 *
 * @package WPSellServices
 * @since   2.1.1
 * @version 2.1.1
 */

defined( 'ABSPATH' ) || exit;

if ( ! wpss_get_option( 'vendor', 'application_fields' ) || current_user_can( 'manage_options' ) ) {
	return;
}

$wpss_field = wp_unique_id( 'wpss-application-' ); // The dashboard can show these twice on one page.
?>
<div class="wpss-application-fields">
	<div class="wpss-form-group">
		<label class="wpss-form-label" for="<?php echo esc_attr( $wpss_field ); ?>-tagline"><?php esc_html_e( 'What do you sell?', 'wp-sell-services' ); ?></label>
		<input type="text" id="<?php echo esc_attr( $wpss_field ); ?>-tagline" name="tagline" class="wpss-form-input" maxlength="100" placeholder="<?php esc_attr_e( 'e.g. Logo design', 'wp-sell-services' ); ?>">
	</div>
	<div class="wpss-form-group">
		<label class="wpss-form-label" for="<?php echo esc_attr( $wpss_field ); ?>-bio"><?php esc_html_e( 'Tell us about your work', 'wp-sell-services' ); ?></label>
		<textarea id="<?php echo esc_attr( $wpss_field ); ?>-bio" name="bio" class="wpss-form-textarea" rows="3" maxlength="1000" placeholder="<?php esc_attr_e( 'Experience, a portfolio link, anything that helps us approve you.', 'wp-sell-services' ); ?>"></textarea>
	</div>
</div>
