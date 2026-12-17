<?php
/**
 * Every saved secret has a "Remove" control (Tax Standard section 13): tick and save clears it; a blank field
 * keeps it. Uses a throwaway option, so no real setting changes.
 *
 * Run: wp eval-file tests/test-secret-remove.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$opt   = 'wpss_qa_secret_' . wp_generate_password( 6, false, false );
$admin = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 1 );
$saved = array(
	'secret_key' => 'sk_test_saved',
	'other'      => 'keep',
);
// A sanitizer like every gateway's: a blank secret keeps the saved one.
add_filter(
	"sanitize_option_{$opt}",
	static function ( $value ) use ( $opt ) {
		$old = (array) get_option( $opt, array() );
		if ( '' === (string) ( $value['secret_key'] ?? '' ) ) {
			$value['secret_key'] = $old['secret_key'] ?? '';
		}
		return $value;
	}
);
add_option( $opt, $saved );

$save = static function ( int $user, array $post, array $submit ) use ( $opt ): array {
	wp_set_current_user( $user );
	if ( isset( $post['option_page'] ) && ! isset( $post['_wpnonce'] ) ) {
		$post['_wpnonce'] = wp_create_nonce( $post['option_page'] . '-options' );
	}
	$_POST = $post;
	update_option( $opt, $submit );
	$_POST = array();
	return (array) get_option( $opt );
};

// 1. The field renders with a Remove box once a secret is saved.
ob_start();
( new \WPSellServices\Admin\Settings() )->render_secret_field(
	array(
		'option_name' => $opt,
		'field'       => 'secret_key',
	)
);
$html = (string) ob_get_clean();
$check( 'a saved secret shows a Remove box for that field', false !== strpos( $html, 'name="wpss_remove_secret[' . $opt . '][]" value="secret_key"' ), $html );

// 2. A blank field keeps the secret.
$now = $save( $admin, array( 'option_page' => 'x' ), array( 'secret_key' => '', 'other' => 'keep' ) );
$check( 'a blank field keeps the saved secret', 'sk_test_saved' === $now['secret_key'] );

// 3. Someone who may not manage options cannot clear it, and nor can a post without a settings form.
$sub = wp_insert_user( array( 'user_login' => 'wpss_qa_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$now = $save( (int) $sub, array( 'option_page' => 'x', 'wpss_remove_secret' => array( $opt => array( 'secret_key' ) ) ), array( 'secret_key' => '', 'other' => 'keep' ) );
$check( 'a subscriber cannot clear a secret', 'sk_test_saved' === $now['secret_key'] );
wp_delete_user( (int) $sub );
$now = $save( $admin, array( 'wpss_remove_secret' => array( $opt => array( 'secret_key' ) ) ), array( 'secret_key' => '', 'other' => 'keep' ) );
$check( 'no settings form post, no clearing', 'sk_test_saved' === $now['secret_key'] );
$now = $save( $admin, array( 'option_page' => 'x', '_wpnonce' => 'forged', 'wpss_remove_secret' => array( $opt => array( 'secret_key' ) ) ), array( 'secret_key' => '', 'other' => 'keep' ) );
$check( 'a forged nonce clears nothing', 'sk_test_saved' === $now['secret_key'] );
$blog = get_option( 'blogname' );
$_POST = array( 'option_page' => 'general', '_wpnonce' => wp_create_nonce( 'general-options' ), 'wpss_remove_secret' => array( 'blogname' => array( '0' ) ) );
$check( 'a non-wpss option is never touched', array( 'x' ) === wpss_remove_ticked_secrets( array( 'x' ), 'blogname' ) && get_option( 'blogname' ) === $blog );
$_POST = array();

// 4. Ticked and saved: cleared; the other fields are saved as submitted.
$now = $save( $admin, array( 'option_page' => 'x', 'wpss_remove_secret' => array( $opt => array( 'secret_key' ) ) ), array( 'secret_key' => '', 'other' => 'changed' ) );
$check( 'ticking Remove and saving clears the secret', '' === $now['secret_key'] && 'changed' === $now['other'], wp_json_encode( $now ) );

// 5. Nothing saved: no Remove box.
ob_start();
( new \WPSellServices\Admin\Settings() )->render_secret_field(
	array(
		'option_name' => $opt,
		'field'       => 'secret_key',
	)
);
$check( 'no saved secret, no Remove box', false === strpos( (string) ob_get_clean(), 'wpss_remove_secret' ) );

delete_option( $opt );
wp_set_current_user( 0 );
echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
