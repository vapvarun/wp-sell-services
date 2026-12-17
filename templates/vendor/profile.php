<?php
/**
 * Template: Vendor Profile page
 *
 * The full page for the vendor profile route: the theme's header, the profile body
 * (vendor/profile-content.php) and the theme's footer. The [wpss_vendor_profile] shortcode
 * renders the body alone.
 *
 * Override this template by copying to:
 * yourtheme/wp-sell-services/vendor/profile.php
 *
 * @package WPSellServices\Templates
 * @since   1.0.0
 * @version 2.1.0
 *
 * @var int $vendor_id Vendor user ID, when the caller has one.
 */

defined( 'ABSPATH' ) || exit;

wpss_get_header();

include wpss_locate_template( 'vendor/profile-content.php' );

wpss_get_footer();
