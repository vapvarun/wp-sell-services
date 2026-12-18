<?php
/**
 * Dashboard Section: Profile
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/dashboard/sections/profile.php
 *
 * @package WPSellServices\Templates
 * @since   1.1.0
 * @version 2.1.0
 *
 * @var int            $user_id        Current user ID.
 * @var VendorService  $vendor_service Vendor service instance.
 * @var bool           $is_vendor      Whether user is a vendor.
 */

defined( 'ABSPATH' ) || exit;

$user = get_userdata( $user_id );
if ( ! $user ) {
	return;
}
$vendor_profile = $is_vendor ? $vendor_service->get_profile( $user_id ) : null;

/**
 * Fires before the profile dashboard section content.
 *
 * @since 1.1.0
 *
 * @param string $section_name  Section identifier ('profile').
 * @param WP_User $current_user Current user object.
 */
do_action( 'wpss_dashboard_section_before', 'profile', $user );
?>

<?php
// No wpss-card here on purpose. This screen is BUILT of cards — every
// .wpss-profile-form__section is one — so an outer card wrapped a card in a
// card and drew two borders a few pixels apart. On form screens the card unit
// is the form section, not the screen.
?>
<div class="wpss-section wpss-section--profile">
	<form class="wpss-profile-form" method="post" action="" data-ajax-form="update-profile">
		<?php wp_nonce_field( 'wpss_update_profile', 'wpss_profile_nonce' ); ?>

		<div class="wpss-profile-form__section">
			<h3><?php esc_html_e( 'Basic information', 'wp-sell-services' ); ?></h3>

			<?php
			// Check user meta first (works for all users), then vendor profile table.
			$avatar_id = (int) get_user_meta( $user_id, '_wpss_avatar_id', true );
			if ( ! $avatar_id && $is_vendor && $vendor_profile ) {
				$avatar_id = (int) ( $vendor_profile->avatar_id ?? 0 );
			}
			$avatar_url = $avatar_id ? wp_get_attachment_image_url( $avatar_id, 'thumbnail' ) : get_avatar_url( $user_id, array( 'size' => 150 ) );
			?>
			<div class="wpss-form-row wpss-avatar-upload">
				<label><?php esc_html_e( 'Profile photo', 'wp-sell-services' ); ?></label>
				<div class="wpss-avatar-upload__preview">
					<img src="<?php echo esc_url( $avatar_url ); ?>" alt="<?php esc_attr_e( 'Profile photo', 'wp-sell-services' ); ?>" class="wpss-avatar-upload__image" id="wpss-avatar-preview" data-gravatar="<?php echo esc_url( get_avatar_url( $user_id, array( 'size' => 150 ) ) ); ?>">
					<input type="hidden" name="avatar_id" id="wpss-avatar-id" value="<?php echo esc_attr( $avatar_id ); ?>">
					<div class="wpss-avatar-upload__actions">
						<button type="button" class="wpss-btn wpss-btn--sm wpss-btn--secondary" id="wpss-avatar-upload-btn">
							<?php esc_html_e( 'Upload photo', 'wp-sell-services' ); ?>
						</button>
						<?php if ( $avatar_id ) : ?>
							<button type="button" class="wpss-btn wpss-btn--sm wpss-btn--link" id="wpss-avatar-remove-btn">
								<?php esc_html_e( 'Remove', 'wp-sell-services' ); ?>
							</button>
						<?php endif; ?>
					</div>
				</div>
			</div>

			<?php if ( $is_vendor && $vendor_profile ) : ?>
				<?php
				$cover_id  = $vendor_profile->cover_image_id ?? 0;
				$cover_url = $cover_id ? wp_get_attachment_image_url( (int) $cover_id, 'large' ) : '';
				?>
				<div class="wpss-form-row wpss-cover-upload">
					<label><?php esc_html_e( 'Cover image', 'wp-sell-services' ); ?></label>
					<div class="wpss-cover-upload__preview" style="position:relative;width:100%;max-width:600px;aspect-ratio:3/1;border: 2px dashed var(--wpss-border);border-radius:8px;overflow:hidden;background:var(--wpss-bg-subtle);">
						<?php if ( $cover_url ) : ?>
							<img src="<?php echo esc_url( $cover_url ); ?>" alt="<?php esc_attr_e( 'Cover image', 'wp-sell-services' ); ?>" id="wpss-cover-preview" style="width:100%;height:100%;object-fit:cover;">
						<?php else : ?>
							<div id="wpss-cover-placeholder" style="display:flex;align-items:center;justify-content:center;width:100%;height:100%;color:var(--wpss-text-muted);font-size:14px;">
								<?php esc_html_e( 'No cover image set', 'wp-sell-services' ); ?>
							</div>
							<img src="" alt="<?php esc_attr_e( 'Cover image', 'wp-sell-services' ); ?>" id="wpss-cover-preview" style="width:100%;height:100%;object-fit:cover;display:none;">
						<?php endif; ?>
						<input type="hidden" name="cover_id" id="wpss-cover-id" value="<?php echo esc_attr( $cover_id ); ?>">
					</div>
					<div class="wpss-cover-upload__actions" style="margin-top:8px;">
						<button type="button" class="wpss-btn wpss-btn--sm wpss-btn--secondary" id="wpss-cover-upload-btn">
							<?php esc_html_e( 'Upload cover', 'wp-sell-services' ); ?>
						</button>
						<?php if ( $cover_id ) : ?>
							<button type="button" class="wpss-btn wpss-btn--sm wpss-btn--link" id="wpss-cover-remove-btn">
								<?php esc_html_e( 'Remove', 'wp-sell-services' ); ?>
							</button>
						<?php endif; ?>
					</div>
					<p class="wpss-form-hint"><?php esc_html_e( 'Recommended: 1200x400px. Displayed on your public profile.', 'wp-sell-services' ); ?></p>
				</div>
			<?php endif; ?>

			<div class="wpss-form-row">
				<label for="display_name"><?php esc_html_e( 'Display name', 'wp-sell-services' ); ?></label>
				<input type="text" id="display_name" name="display_name" value="<?php echo esc_attr( $user->display_name ); ?>" class="wpss-input" required>
			</div>

			<div class="wpss-form-row">
				<label for="email"><?php esc_html_e( 'Email address', 'wp-sell-services' ); ?></label>
				<input type="email" id="email" name="email" value="<?php echo esc_attr( $user->user_email ); ?>" class="wpss-input" readonly>
				<p class="wpss-form-hint"><?php esc_html_e( 'Email cannot be changed here.', 'wp-sell-services' ); ?></p>
			</div>
		</div>

		<div class="wpss-profile-form__section">
			<?php
			// The SAME partial checkout renders — one field definition, one
			// markup, so the two can never drift. Forced open here because this
			// is the edit surface; checkout collapses it to a summary.
			//
			// Shown to every user, not just vendors: a buyer needs a billing
			// address for invoices and never sees the seller fields below.
			$wpss_billing  = wpss_get_billing_address( $user->ID );
			$wpss_complete = false;
			wpss_get_template_part(
				'partials/billing',
				'fields',
				array(
					'wpss_billing'  => $wpss_billing,
					'wpss_complete' => $wpss_complete,
					'wpss_optional' => true,
					'wpss_card'     => false,
				)
			);
			// The partial carries the "Billing details" heading (checkout shows
			// it too); a second one here printed the title twice.
			?>
			<p class="wpss-form-hint">
				<?php esc_html_e( 'Used on your invoices and filled in for you at checkout, so you only have to enter it once.', 'wp-sell-services' ); ?>
			</p>
		</div>

		<?php if ( $is_vendor && $vendor_profile ) : ?>
			<div class="wpss-profile-form__section">
				<h3><?php esc_html_e( 'Vendor profile', 'wp-sell-services' ); ?></h3>

				<div class="wpss-form-row">
					<label for="tagline"><?php esc_html_e( 'Tagline', 'wp-sell-services' ); ?></label>
					<input type="text" id="tagline" name="tagline" value="<?php echo esc_attr( $vendor_profile->tagline ?? '' ); ?>" class="wpss-input" placeholder="<?php esc_attr_e( 'e.g., Professional Logo Designer', 'wp-sell-services' ); ?>">
				</div>

				<div class="wpss-form-row">
					<label for="bio"><?php esc_html_e( 'Bio', 'wp-sell-services' ); ?></label>
					<textarea id="bio" name="bio" rows="4" class="wpss-textarea" placeholder="<?php esc_attr_e( 'Tell buyers about yourself and your expertise...', 'wp-sell-services' ); ?>"><?php echo esc_textarea( $vendor_profile ? wpss_get_vendor_bio( $user_id ) : '' ); // The bio buyers see, WordPress profile bio included. ?></textarea>
				</div>

				<div class="wpss-form-row wpss-form-row--half">
					<div>
						<label for="country"><?php esc_html_e( 'Country', 'wp-sell-services' ); ?></label>
						<?php
						// Was a free-text input, which meant every vendor stored
						// a different spelling and nothing could be filtered or
						// grouped by country. Now the shared list, like every
						// other country field in the plugin.
						//
						// resolve_country_code() maps legacy free-text values
						// ("India") onto their code so an existing vendor's
						// country stays selected instead of silently blanking.
						$wpss_country_code = wpss_resolve_country_code( (string) ( $vendor_profile->country ?? '' ) );
						?>
						<select id="country" name="country" class="wpss-input">
							<option value=""><?php esc_html_e( 'Select a country…', 'wp-sell-services' ); ?></option>
							<?php foreach ( wpss_get_countries() as $wpss_code => $wpss_label ) : ?>
								<option value="<?php echo esc_attr( $wpss_code ); ?>" <?php selected( $wpss_country_code, $wpss_code ); ?>>
									<?php echo esc_html( $wpss_label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
					<div>
						<label for="city"><?php esc_html_e( 'City', 'wp-sell-services' ); ?></label>
						<input type="text" id="city" name="city" value="<?php echo esc_attr( $vendor_profile->city ?? '' ); ?>" class="wpss-input">
					</div>
				</div>

				<div class="wpss-form-row">
					<label for="timezone"><?php esc_html_e( 'Time zone', 'wp-sell-services' ); ?></label>
					<?php $wpss_zone = (string) ( $vendor_profile->timezone ?? '' ); ?>
					<select id="timezone" name="timezone" class="wpss-input" aria-describedby="timezone-help">
						<option value="">
							<?php
							/* translators: %s: the site's time zone, e.g. Europe/Berlin. */
							echo esc_html( sprintf( __( 'Site default (%s)', 'wp-sell-services' ), wp_timezone_string() ) );
							?>
						</option>
						<?php foreach ( timezone_identifiers_list() as $wpss_tz ) : ?>
							<option value="<?php echo esc_attr( $wpss_tz ); ?>" <?php selected( $wpss_zone, $wpss_tz ); ?>><?php echo esc_html( str_replace( '_', ' ', $wpss_tz ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<p id="timezone-help" class="wpss-form-hint"><?php esc_html_e( 'Deadlines, messages and emails show times in this zone.', 'wp-sell-services' ); ?></p>
				</div>

				<div class="wpss-form-row">
					<label for="website"><?php esc_html_e( 'Website', 'wp-sell-services' ); ?></label>
					<input type="url" id="website" name="website" value="<?php echo esc_url( $vendor_profile->website ?? '' ); ?>" class="wpss-input" placeholder="https://">
				</div>

				<?php
				// The profile page lists exactly these, so a seller can set every link a buyer sees.
				$wpss_social = array(
					'linkedin'  => 'LinkedIn',
					'twitter'   => 'X (Twitter)',
					'facebook'  => 'Facebook',
					'instagram' => 'Instagram',
					'github'    => 'GitHub',
					'youtube'   => 'YouTube',
					'dribbble'  => 'Dribbble',
					'behance'   => 'Behance',
				);
				// The column holds JSON; the public profile decodes it the same way.
				$wpss_saved = ! empty( $vendor_profile->social_links ) ? json_decode( (string) $vendor_profile->social_links, true ) : array();
				$wpss_saved = is_array( $wpss_saved ) ? $wpss_saved : array();
				foreach ( $wpss_social as $wpss_platform => $wpss_platform_label ) :
					?>
					<div class="wpss-form-row">
						<label for="social_<?php echo esc_attr( $wpss_platform ); ?>"><?php echo esc_html( $wpss_platform_label ); ?></label>
						<input type="url" id="social_<?php echo esc_attr( $wpss_platform ); ?>" name="social_links[<?php echo esc_attr( $wpss_platform ); ?>]" value="<?php echo esc_url( $wpss_saved[ $wpss_platform ] ?? '' ); ?>" class="wpss-input" placeholder="https://">
					</div>
				<?php endforeach; ?>

				<div class="wpss-form-row">
					<label for="intro_video_url"><?php esc_html_e( 'Intro video', 'wp-sell-services' ); ?></label>
					<input type="url" id="intro_video_url" name="intro_video_url" value="<?php echo esc_url( $vendor_profile->intro_video_url ?? '' ); ?>" class="wpss-input" placeholder="https://www.youtube.com/watch?v=... or https://vimeo.com/...">
					<p class="wpss-form-hint"><?php esc_html_e( 'Paste a YouTube or Vimeo URL. Shown on your profile and on every service detail page, so buyers can get a quick pitch before ordering.', 'wp-sell-services' ); ?></p>
				</div>
			</div>

			<div class="wpss-profile-form__section">
				<h3><?php esc_html_e( 'Availability', 'wp-sell-services' ); ?></h3>

				<div class="wpss-form-row">
					<label class="wpss-toggle">
						<input type="checkbox" name="vacation_mode" value="1" <?php checked( ! empty( $vendor_profile->vacation_mode ) ); ?>>
						<span class="wpss-toggle__label"><?php esc_html_e( 'Vacation mode', 'wp-sell-services' ); ?></span>
					</label>
					<p class="wpss-form-hint"><?php esc_html_e( 'When enabled, your services are hidden from this marketplace\'s listings and search, and buyers cannot place new orders. Your pages stay listed on search engines.', 'wp-sell-services' ); ?></p>
				</div>

				<div class="wpss-form-row">
					<label for="vacation_message"><?php esc_html_e( 'Vacation message (optional)', 'wp-sell-services' ); ?></label>
					<textarea id="vacation_message" name="vacation_message" rows="3" class="wpss-textarea" placeholder="<?php esc_attr_e( 'e.g., Out of office until March 15. Orders will resume then.', 'wp-sell-services' ); ?>"><?php echo esc_textarea( $vendor_profile->vacation_message ?? '' ); ?></textarea>
					<p class="wpss-form-hint"><?php esc_html_e( 'Shown to buyers on your profile and services while Vacation Mode is on. Leave empty for the default notice.', 'wp-sell-services' ); ?></p>
				</div>

				<div class="wpss-form-row">
					<label for="vacation_return_date"><?php esc_html_e( 'Back on (optional)', 'wp-sell-services' ); ?></label>
					<input type="date" id="vacation_return_date" name="vacation_return_date" class="wpss-input" value="<?php echo esc_attr( $vendor_profile->vacation_return_date ?? '' ); ?>">
					<p class="wpss-form-hint"><?php esc_html_e( 'Optional date when you will resume taking orders. Shown to buyers on your service pages.', 'wp-sell-services' ); ?></p>
				</div>
			</div>
		<?php endif; ?>

		<?php
		// VS11 (the 1.1 order-flow audit): per-vendor email preferences. Lets each
		// vendor mute specific notification categories without affecting others on
		// the platform. Stored in user meta wpss_email_preferences as a key=>bool
		// array. Missing key OR true = receive; explicit false = mute.
		$user_prefs = get_user_meta( $user_id, 'wpss_email_preferences', true );
		if ( ! is_array( $user_prefs ) ) {
			$user_prefs = array();
		}
		// Role-aware, and resolved in PHP rather than hardcoded here.
		//
		// This list used to be a single vendor-oriented array rendered to everyone,
		// so a buyer was offered "New orders on your services", "Tips received" and
		// "Withdrawal status updates" - none of which can ever fire for them
		// (Basecamp #10159633379). The registry decides what a given person can
		// actually receive; the template just renders it.
		$pref_categories = wpss_get_email_preference_categories( $user_id );
		?>

		<div class="wpss-profile-form__section wpss-email-preferences" id="wpss-email-preferences">
			<h3><?php esc_html_e( 'Email preferences', 'wp-sell-services' ); ?></h3>
			<p class="wpss-email-preferences__intro">
				<?php esc_html_e( 'Choose which emails you want to receive. In-app notifications still appear regardless of these settings.', 'wp-sell-services' ); ?>
			</p>
			<p class="wpss-email-preferences__intro">
				<?php esc_html_e( 'Emails about payments, proposals, milestones and extensions are always sent, because they carry an amount or a deadline.', 'wp-sell-services' ); ?>
			</p>
			<?php // Saved by Save Changes with the rest of the form (wpss_save_member_profile()). ?>
			<input type="hidden" name="email_prefs_submitted" value="1">
			<div class="wpss-email-pref-list">
				<?php foreach ( $pref_categories as $key => $category ) : ?>
					<?php $is_enabled = ! array_key_exists( $key, $user_prefs ) || ! empty( $user_prefs[ $key ] ); ?>
					<label class="wpss-email-pref">
						<input type="checkbox" name="prefs[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $is_enabled ); ?>>
						<span class="wpss-email-pref__body">
							<strong><?php echo esc_html( $category['label'] ); ?></strong>
							<small><?php echo esc_html( $category['desc'] ); ?></small>
						</span>
					</label>
				<?php endforeach; ?>
			</div>
		</div>

		<div class="wpss-profile-form__actions">
			<?php
			/**
			 * Fires in the profile form before the submit button.
			 *
			 * Allows developers to add custom fields to the profile form.
			 *
			 * @since 1.1.0
			 *
			 * @param int $user_id Current user ID.
			 */
			do_action( 'wpss_profile_form_fields', $user_id );
			?>

			<button type="submit" class="wpss-btn wpss-btn--primary">
				<?php esc_html_e( 'Save changes', 'wp-sell-services' ); ?>
			</button>
		</div>
	</form>

</div>

<?php
/**
 * Fires after the profile dashboard section content.
 *
 * @since 1.1.0
 *
 * @param string $section_name  Section identifier ('profile').
 * @param WP_User $current_user Current user object.
 */
do_action( 'wpss_dashboard_section_after', 'profile', $user_id );
?>
