<?php
/**
 * AI tools read and change the settings the screens have, and finish setup, without breaking either.
 *
 * All of a change is saved or none; a wrong value, a locked setting and an unconfirmed key are refused;
 * a key is never shown and is stored encrypted; setup creates what is missing and keeps what the owner chose.
 *
 * Run: wp eval-file tests/test-ability-settings-and-setup.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

use WPSellServices\Core\AbilitySettings;
use WPSellServices\Services\SetupService;

$fails = 0;
$check = static function ( string $label, bool $ok, string $got = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $got ? '' : " (got {$got})" ) . "\n";
	$fails += $ok ? 0 : 1;
};
$json  = static fn( $value ): string => is_wp_error( $value ) ? $value->get_error_message() : (string) wp_json_encode( $value );

$keep = array();
foreach ( array( 'wpss_general', 'wpss_orders', 'wpss_vendor', 'wpss_tax', 'wbcom_tax_rules', 'wbcom_business_details', 'wpss_realtime_settings', 'wpss_offline_settings', 'wpss_modules', 'wpss_pages', 'wpss_setup_wizard_completed', 'wpss_s3_settings', 'wpss_pro_currency' ) as $name ) {
	$keep[ $name ] = get_option( $name, null );
}
$restore = static function () use ( $keep ): void {
	global $wpdb;
	foreach ( $keep as $name => $value ) {
		// Straight to the row: these values were saved once already, and some save checks write other options.
		null === $value ? delete_option( $name ) : $wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $value ) ), array( 'option_name' => $name ) );
	}
	wp_cache_flush();
};
register_shutdown_function( $restore );
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );

$fields = AbilitySettings::fields();
$days   = static fn(): int => (int) get_option( 'wpss_orders' )['auto_complete_days'];
$was    = $fields['orders.auto_complete_days']['value'];

// Every setting on a screen is reachable: what the Settings API registered against what came out.
$missing = array();
foreach ( $GLOBALS['wp_settings_fields'] as $page => $groups ) {
	foreach ( str_starts_with( $page, 'wpss_' ) ? array_merge( ...array_values( $groups ) ) : array() as $key => $field ) {
		$option = $field['args']['option_name'] ?? $field['args']['option'] ?? '';
		$name   = $field['args']['field'] ?? '';
		$found  = array_filter( $fields, static fn( array $f ): bool => ( $option && $f['option'] === $option && $f['key'] === $name ) || $f['label'] === html_entity_decode( wp_strip_all_tags( (string) $field['title'] ), ENT_QUOTES, 'UTF-8' ) );
		if ( ! $found ) {
			$missing[] = "{$page}.{$key}";
		}
	}
}
$check( 'every setting on the screens can be found', ! $missing, implode( ', ', $missing ) );
$check( 'plain words find it', 'payouts.min_withdrawal' === array_key_first( AbilitySettings::find( 'minimum withdrawal' ) ) );

$got = AbilitySettings::update( array( 'orders.auto_complete_days' => $was + 1, 'orders.dispute_window_days' => 9999 ), false, false );
$check( 'one bad value: nothing is saved', is_wp_error( $got ) && $was === $days(), $json( $got ) );
$got = AbilitySettings::update( array( 'orders.auto_complete_days' => $was + 1 ), true, false );
$check( 'a dry run shows old and new, saves nothing', ! is_wp_error( $got ) && $was === $got['settings'][0]['old'] && $was + 1 === $got['settings'][0]['new'] && $was === $days(), $json( $got ) );
$other = get_option( 'wpss_orders' );
$got   = AbilitySettings::update( array( 'orders.auto_complete_days' => $was + 1 ), false, false );
$now   = get_option( 'wpss_orders' );
$check( 'it saves', ! is_wp_error( $got ) && $was + 1 === $days(), $json( $got ) );
unset( $other['auto_complete_days'], $now['auto_complete_days'] );
$check( 'the other settings on that screen stay as they were', array_intersect_key( $now, $other ) == array_intersect_key( $other, $now ), $json( array( $other, $now ) ) ); // phpcs:ignore Universal.Operators.StrictComparisons -- '1' and true are the same tick box.
$check( 'an unknown setting is refused', is_wp_error( AbilitySettings::update( array( 'nope.nope' => 1 ), false, false ) ) );
$check( 'a value outside the choices is refused', is_wp_error( AbilitySettings::update( array( 'vendor.vendor_registration' => 'everyone' ), false, false ) ) );
$check( 'a page that does not exist is refused', is_wp_error( AbilitySettings::update( array( 'pages.cart' => 99999999 ), false, false ) ) );
if ( '' !== $fields['general.currency']['locked'] ) {
	$check( 'a setting the shop owns is refused', is_wp_error( AbilitySettings::update( array( 'general.currency' => 'EUR' ), false, true ) ) );
}

// Keys.
foreach ( array( 'offline.enabled' => ! AbilitySettings::fields()['offline.enabled']['value'], 'commission.commission_rate' => 33, 'payouts.clearance_days' => 21 ) as $id => $value ) {
	$got = AbilitySettings::update( array( $id => $value ), false, false );
	$check( "$id asks first", is_wp_error( $got ) && 'wpss_confirm_required' === $got->get_error_code() );
}
$check( 'a key asks first', is_wp_error( AbilitySettings::update( array( 'realtime_settings.secret' => 'qa-key-1' ), false, false ) ) && ! str_contains( $json( get_option( 'wpss_realtime_settings' ) ), 'qa-key-1' ) );
$got = AbilitySettings::update( array( 'realtime_settings.secret' => 'qa-key-1' ), false, true );
$check( 'a key is saved and never shown', ! is_wp_error( $got ) && AbilitySettings::MASK === AbilitySettings::fields()['realtime_settings.secret']['value'] && ! str_contains( $json( $got ), 'qa-key-1' ), $json( $got ) );
$got = AbilitySettings::update( array( 'realtime_settings.host' => 'ws.example.test' ), false, false );
$check( 'saving a neighbour keeps the key', 'qa-key-1' === get_option( 'wpss_realtime_settings' )['secret'] && 'ws.example.test' === get_option( 'wpss_realtime_settings' )['host'], $json( $got ) );
if ( isset( $fields['storage.s3_secret_key'] ) ) {
	AbilitySettings::update( array( 'storage.s3_secret_key' => 'qa-key-2', 'storage.s3_bucket' => 'qa-bucket' ), false, true );
	$s3 = (array) get_option( 'wpss_s3_settings' );
	$check( 'Pro: a storage key is stored encrypted', str_starts_with( (string) $s3['secret_key'], 'enc:' ) && 'qa-bucket' === $s3['bucket'] );
	$check( 'Pro: storage credentials that are not JSON are refused', is_wp_error( AbilitySettings::update( array( 'storage.gcs_service_account_json' => 'not json at all' ), false, true ) ) );
	$check( 'Pro: a bad bucket name is refused', is_wp_error( AbilitySettings::update( array( 'storage.s3_bucket' => 'evil.com/x' ), false, false ) ) );
	AbilitySettings::update( array( 'display_currency.currencies' => array( 'EUR', 'GBP' ) ), false, false );
	$check( 'Pro: the shopper currencies are saved', array( 'EUR', 'GBP' ) === get_option( 'wpss_pro_currency' )['currencies'] );
}

// Tax is one form over an option other plugins share.
$rules = array( array( 'country' => 'CA', 'state' => 'ON', 'components' => array( array( 'name' => 'HST', 'rate' => 13, 'compound' => false ) ) ) );
$got   = AbilitySettings::update( array( 'tax.rules' => $rules ), false, true );
$check( 'tax rows are saved', 13.0 === (float) ( wpss_tax_settings()['rules'][0]['rate'] ?? 0 ), $json( $got ) );
AbilitySettings::update( array( 'tax.business_name' => 'QA Business' ), false, true );
$check( 'the business name is saved and the tax rows stay', 'QA Business' === wpss_business_details()['name'] && 1 === count( wpss_tax_settings()['rules'] ) );
$check( 'a country that does not exist is refused', is_wp_error( AbilitySettings::update( array( 'tax.rules' => array( array( 'country' => 'ZZ' ) ) ), false, false ) ) );

// Setup, on a site with one required page missing and a name the owner chose.
add_filter( 'wpss_page_definitions', static fn( array $pages ): array => $pages + array( 'qa_page' => array( 'title' => 'QA setup page', 'shortcode' => '[wpss_qa_setup_page]', 'slug' => 'qa-setup-page', 'required' => true ) ) );
update_option( 'wpss_general', array( 'platform_name' => 'The Owner Chose This' ) + (array) get_option( 'wpss_general' ) );
delete_option( 'wpss_setup_wizard_completed' );
$check( 'setup says the page is missing', ! SetupService::state()['complete'] && str_contains( (string) SetupService::state()['steps'][0]['missing'], 'QA setup page' ) );
$got = SetupService::run( array( 'platform_name' => 'Someone else' ), true );
$check( 'a dry run creates no page', in_array( 'Page: QA setup page', $got['changes'], true ) && ! wpss_get_page_id( 'qa_page' ), $json( $got ) );
$check( 'a wrong choice stops before anything is made', is_wp_error( SetupService::run( array( 'vendor_registration' => 'everyone' ), false ) ) && ! wpss_get_page_id( 'qa_page' ) );
$got  = SetupService::run( array( 'platform_name' => 'Someone else' ), false );
$page = wpss_get_page_id( 'qa_page' );
$check( 'setup makes the page and finishes', $page && true === $got['complete'] && SetupService::state()['complete'] && get_option( 'wpss_setup_wizard_completed' ), $json( $got ) );
$check( 'the owner\'s name was kept', 'The Owner Chose This' === get_option( 'wpss_general' )['platform_name'] && array( 'Platform name' ) === $got['kept'] );
foreach ( array( 'draft', 'trash' ) as $status ) {
	wp_update_post( array( 'ID' => (int) $page, 'post_status' => $status ) );
	$made = ( new WPSellServices\Admin\Settings() )->create_page( 'qa_page', 'QA setup page' );
	$check( "a required page that is in {$status} is made again and works", ! is_wp_error( $made ) && (int) $made['page_id'] !== (int) $page && (int) $made['page_id'] === wpss_get_page_id( 'qa_page' ), $json( $made ) );
	wp_delete_post( (int) ( is_wp_error( $made ) ? 0 : $made['page_id'] ), true );
	update_option( 'wpss_pages', array( 'qa_page' => (int) $page ) + (array) get_option( 'wpss_pages' ) );
}
wp_delete_post( (int) $page, true );

wp_set_current_user( 0 );
exit( $fails ? 1 : 0 );
