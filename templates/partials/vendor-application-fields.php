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
?>
<div class="wpss-application-fields">
	<p>
		<label><?php esc_html_e( 'What do you sell?', 'wp-sell-services' ); ?>
		<input type="text" name="tagline" class="wpss-input" maxlength="100" placeholder="<?php esc_attr_e( 'e.g. Logo design for small businesses', 'wp-sell-services' ); ?>"></label>
	</p>
	<p>
		<label><?php esc_html_e( 'Tell us about your work', 'wp-sell-services' ); ?>
		<textarea name="bio" class="wpss-input" rows="3" maxlength="1000" placeholder="<?php esc_attr_e( 'Experience, a portfolio link, anything that helps us approve you.', 'wp-sell-services' ); ?>"></textarea></label>
	</p>
</div>
