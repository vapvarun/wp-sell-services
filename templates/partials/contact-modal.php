<?php
/**
 * "Contact vendor" dialog: the one copy the service page and the vendor profile share.
 *
 * Opened by .wpss-contact-btn, sent by single-service.js on a service page and by frontend.js elsewhere.
 *
 * Override: {theme}/wp-sell-services/partials/contact-modal.php
 *
 * @package WPSellServices
 * @since   2.1.1
 * @version 2.1.1
 *
 * @var WP_User $wpss_vendor     Vendor.
 * @var int     $wpss_service_id Service the message is about, 0 for none.
 */

defined( 'ABSPATH' ) || exit;

$wpss_page_url = (string) get_permalink();
?>
<div id="wpss-contact-modal" class="wpss-modal" hidden role="dialog" aria-modal="true" aria-labelledby="wpss-contact-modal-title">
	<div class="wpss-modal__backdrop"></div>
	<div class="wpss-modal__dialog">
		<div class="wpss-modal__header">
			<h3 id="wpss-contact-modal-title" class="wpss-modal__title"><?php esc_html_e( 'Contact vendor', 'wp-sell-services' ); ?></h3>
			<button type="button" class="wpss-modal__close" aria-label="<?php esc_attr_e( 'Close', 'wp-sell-services' ); ?>">&times;</button>
		</div>

		<div class="wpss-modal__body">
			<div class="wpss-contact-vendor-info">
				<img src="<?php echo esc_url( get_avatar_url( $wpss_vendor->ID, array( 'size' => 50 ) ) ); ?>"
					alt="<?php echo esc_attr( $wpss_vendor->display_name ); ?>"
					class="wpss-vendor-avatar">
				<div class="wpss-vendor-details">
					<strong><?php echo esc_html( $wpss_vendor->display_name ); ?></strong>
					<?php
					$wpss_response_time = ( new \WPSellServices\Services\VendorService() )->get_response_time( (int) $wpss_vendor->ID );
					if ( $wpss_response_time ) :
						?>
						<span class="wpss-response-time">
							<?php
							printf(
								/* translators: %s: response time */
								esc_html__( 'Usually responds in %s', 'wp-sell-services' ),
								esc_html( $wpss_response_time )
							);
							?>
						</span>
					<?php endif; ?>
				</div>
			</div>

			<?php if ( ! is_user_logged_in() ) : ?>
				<div class="wpss-login-notice">
					<p>
						<?php
						printf(
							wp_kses(
								/* translators: 1: login URL, 2: register URL */
								__( 'Please <a href="%1$s">sign in</a> or <a href="%2$s">register</a> to contact this vendor.', 'wp-sell-services' ),
								array( 'a' => array( 'href' => array() ) )
							),
							esc_url( wp_login_url( $wpss_page_url ) ),
							esc_url( wpss_registration_url( $wpss_page_url ) )
						);
						?>
					</p>
				</div>
			<?php else : ?>
				<form id="wpss-contact-form" class="wpss-contact-form">
					<input type="hidden" name="vendor_id" value="<?php echo esc_attr( (string) $wpss_vendor->ID ); ?>">
					<input type="hidden" name="service_id" value="<?php echo esc_attr( (string) $wpss_service_id ); ?>">

					<div class="wpss-form-field">
						<label for="wpss-contact-message"><?php esc_html_e( 'Your message', 'wp-sell-services' ); ?></label>
						<textarea id="wpss-contact-message"
									name="message"
									rows="5"
									placeholder="<?php esc_attr_e( 'Tell the vendor what you need...', 'wp-sell-services' ); ?>"
									required></textarea>
						<p class="wpss-field-hint">
							<?php esc_html_e( 'Be specific about your requirements for better assistance.', 'wp-sell-services' ); ?>
						</p>
					</div>

					<div class="wpss-form-field">
						<label for="wpss-contact-attachment"><?php esc_html_e( 'Attach files (optional)', 'wp-sell-services' ); ?></label>
						<input type="file"
								id="wpss-contact-attachment"
								name="attachments[]"
								multiple
								accept="<?php echo esc_attr( wpss_upload_accept( 'message' ) ); ?>">
						<p class="wpss-field-hint">
							<?php
							$wpss_types = explode( ',', wpss_upload_accept( 'message' ) );
							/* translators: %s: allowed file extensions, e.g. .jpg,.pdf */
							echo esc_html( sprintf( __( 'Max 5 files. Allowed: %s', 'wp-sell-services' ), count( $wpss_types ) > 8 ? implode( ', ', array_slice( $wpss_types, 0, 8 ) ) . ', …' : implode( ', ', $wpss_types ) ) );
							?>
						</p>
					</div>

					<div class="wpss-form-actions">
						<button type="submit" class="wpss-btn wpss-btn--primary">
							<?php esc_html_e( 'Send message', 'wp-sell-services' ); ?>
						</button>
						<button type="button" class="wpss-btn wpss-btn--secondary wpss-modal__close-btn"><?php esc_html_e( 'Cancel', 'wp-sell-services' ); ?></button>
					</div>
				</form>
			<?php endif; ?>
		</div>
	</div>
</div>
