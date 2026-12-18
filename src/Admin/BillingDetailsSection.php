<?php
/**
 * Users > Edit user: the "Billing details" section.
 *
 * Shared by every Wbcom plugin that sells (Wbcom Tax Standard section 12): whichever plugin's hook
 * runs first renders it under the shared action `wbcom-billing-details` and saves it under
 * `wbcom_billing_details_saved`, so a site running Learnomy, BuddyNext or ConnectPress beside WP Sell
 * Services shows one section and saves it once. Same keys, nonce and rules as theirs. With
 * WooCommerce active its own customer section holds the address, so only the tax number is added.
 *
 * @package WPSellServices\Admin
 * @since   2.1.0
 */

namespace WPSellServices\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The shared Billing details section on the user screen.
 */
final class BillingDetailsSection {

	/** Shared action fired once the section has rendered; also the nonce action. */
	public const SHARED_SECTION = 'wbcom-billing-details';

	/** Shared action fired once the section has saved. */
	public const SHARED_SAVED = 'wbcom_billing_details_saved';

	/** Nonce field name every plugin's section posts. */
	public const NONCE_FIELD = '_wbcom_billing_nonce';

	/** The owner's "charge this customer no tax" flag, shared with the other plugins. */
	public const TAX_EXEMPT_KEY = 'billing_tax_exempt';

	/**
	 * Hook the section into the profile screens.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'show_user_profile', array( self::class, 'render' ), 20 );
		add_action( 'edit_user_profile', array( self::class, 'render' ), 20 );
		add_action( 'personal_options_update', array( self::class, 'save' ) );
		add_action( 'edit_user_profile_update', array( self::class, 'save' ) );
	}

	/**
	 * The fields edited here: only the tax number when WooCommerce shows the address itself.
	 *
	 * @return string[]
	 */
	private static function keys(): array {
		return class_exists( 'WooCommerce' ) ? array( 'billing_gst' ) : array_keys( wpss_get_all_billing_field_definitions() );
	}

	/**
	 * Render the section, once per screen.
	 *
	 * @param \WP_User $user User being edited.
	 * @return void
	 */
	public static function render( \WP_User $user ): void {
		if ( did_action( self::SHARED_SECTION ) || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		do_action( self::SHARED_SECTION ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound,WordPress.NamingConventions.ValidHookName.UseUnderscores -- the id every Wbcom plugin shares.

		$fields  = wpss_get_all_billing_field_definitions();
		$details = array();
		foreach ( self::keys() as $key ) {
			$details[ $key ] = (string) get_user_meta( $user->ID, $key, true );
		}
		$states = wpss_get_country_states( $details['billing_country'] ?? '' );

		echo '<h2>' . esc_html__( 'Billing details', 'wp-sell-services' ) . '</h2>';
		wp_nonce_field( self::SHARED_SECTION, self::NONCE_FIELD );
		echo '<table class="form-table" role="presentation">';
		foreach ( self::keys() as $key ) {
			$label = 'billing_gst' === $key ? __( 'Tax number', 'wp-sell-services' ) : (string) ( $fields[ $key ]['label'] ?? $key );
			echo '<tr><th><label for="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
			if ( 'billing_country' === $key ) {
				echo '<select id="billing_country" name="billing_country"><option value="">' . esc_html__( 'Choose a country', 'wp-sell-services' ) . '</option>';
				foreach ( wpss_get_countries() as $code => $name ) {
					printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $code ), selected( $details[ $key ], (string) $code, false ), esc_html( $name ) );
				}
				echo '</select>';
			} elseif ( 'billing_state' === $key && $states ) {
				echo '<select id="billing_state" name="billing_state"><option value="">' . esc_html__( 'Select one', 'wp-sell-services' ) . '</option>';
				foreach ( $states as $code => $name ) {
					printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $code ), selected( strtoupper( $details[ $key ] ), strtoupper( (string) $code ), false ), esc_html( $name ) );
				}
				echo '</select>';
			} else {
				printf( '<input type="%s" class="regular-text" id="%s" name="%s" value="%s">', 'billing_email' === $key ? 'email' : 'text', esc_attr( $key ), esc_attr( $key ), esc_attr( $details[ $key ] ) );
			}
			echo '</td></tr>';
		}
		// The owner decides who pays no tax; a member editing their own profile never sees it.
		if ( current_user_can( 'manage_options' ) ) {
			echo '<tr><th>' . esc_html__( 'Tax', 'wp-sell-services' ) . '</th><td><label for="' . esc_attr( self::TAX_EXEMPT_KEY ) . '">';
			printf( '<input type="checkbox" id="%1$s" name="%1$s" value="1"%2$s> ', esc_attr( self::TAX_EXEMPT_KEY ), checked( (bool) get_user_meta( $user->ID, self::TAX_EXEMPT_KEY, true ), true, false ) );
			esc_html_e( 'Tax exempt: charge this customer no tax', 'wp-sell-services' );
			echo '</label><p class="description">' . esc_html__( 'For a charity, a school or another buyer you do not charge tax. Their checkout and orders say "Tax exempt."', 'wp-sell-services' ) . '</p></td></tr>';
		}
		echo '</table>';
	}

	/**
	 * Save the section, once per request.
	 *
	 * @param int $user_id User being saved.
	 * @return void
	 */
	public static function save( int $user_id ): void {
		if ( did_action( self::SHARED_SAVED ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::SHARED_SECTION ) ) {
			return;
		}
		do_action( self::SHARED_SAVED ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- shared by every Wbcom plugin.

		$posted = array();
		foreach ( self::keys() as $key ) {
			$posted[ $key ] = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		wpss_save_billing_address( $user_id, $posted, true );

		if ( current_user_can( 'manage_options' ) ) {
			if ( ! empty( $_POST[ self::TAX_EXEMPT_KEY ] ) ) {
				update_user_meta( $user_id, self::TAX_EXEMPT_KEY, '1' );
			} else {
				delete_user_meta( $user_id, self::TAX_EXEMPT_KEY );
			}
		}
	}
}
