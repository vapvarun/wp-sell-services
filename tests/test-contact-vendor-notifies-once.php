<?php
/**
 * Contacting a vendor notifies them once (Basecamp 10504407114).
 *
 * Run: wp eval-file tests/test-contact-vendor-notifies-once.php
 *
 * The form wrote its own bell entry and branded email, then the message it
 * creates fired the message hook, which added a second bell entry and a second
 * email.
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
$fails = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
	$fails += $ok ? 0 : 1;
};

$vendor_id = (int) $wpdb->get_var( "SELECT user_id FROM {$wpdb->prefix}wpss_vendor_profiles WHERE status = 'active' ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
if ( ! $vendor_id ) {
	echo "SKIP  no active vendor\n";
	return;
}

// EmailService mutes the same mail to the same person for 5 minutes; start clean.
$vendor_email = get_userdata( $vendor_id )->user_email;
foreach ( array( 'vendor_contact', 'new_message' ) as $type ) {
	delete_transient( 'wpss_email_cooldown_' . md5( $vendor_email . '|' . $type ) );
}

$buyer = (int) wp_insert_user( array( 'user_login' => 'qa_cv_' . wp_generate_password( 5, false, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'qa-cv-' . wp_generate_password( 5, false, false ) . '@example.test', 'role' => 'subscriber' ) );
wp_set_current_user( $buyer );

$mails = array();
add_filter( 'pre_wp_mail', static function ( $short, $atts ) use ( &$mails ) { $mails[] = $atts; return true; }, 10, 2 );
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', static fn() => static function () { throw new RuntimeException( 'ajax-done' ); } );
add_filter( 'wp_die_handler', static fn() => static function () { throw new RuntimeException( 'ajax-done' ); } );

$_POST['nonce']     = wp_create_nonce( 'wpss_service_nonce' );
$_POST['vendor_id'] = $vendor_id;
$_POST['message']   = 'Hello, is this still available?';
$_REQUEST           = $_POST;

$notes_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_notifications WHERE user_id = %d ", $vendor_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
ob_start();
try {
	( new \WPSellServices\Frontend\AjaxHandlers() )->contact_vendor();
} catch ( RuntimeException $e ) {
	unset( $e );
}
$out = (string) ob_get_clean();

$notes_now = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_notifications WHERE user_id = %d", $vendor_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$notes     = $notes_now - $notes_before; // delta: earlier scripts in one CI run leave bell rows for this vendor.
$to_vendor = array_filter( $mails, static fn( $m ) => in_array( get_userdata( $vendor_id )->user_email, (array) $m['to'], true ) );

$check( 'the contact call succeeded', false !== strpos( $out, '"success":true' ), substr( $out, 0, 200 ) );
$check( 'the vendor has one bell entry', 1 === $notes, (string) $notes );
$check( 'and receives one email', 1 === count( $to_vendor ), (string) count( $to_vendor ) );

// The buyer's address stays private, and both notices open this conversation (Basecamp 10641866800).
$mail    = (array) reset( $to_vendor );
$address = get_userdata( $buyer )->user_email;
$conv_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT conversation_id FROM {$wpdb->prefix}wpss_messages WHERE sender_id = %d ORDER BY id DESC LIMIT 1", $buyer ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$bell    = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}wpss_notifications WHERE user_id = %d ORDER BY id DESC LIMIT 1", $vendor_id ) ), true ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$check( 'the email does not carry the buyer address', false === strpos( (string) wp_json_encode( $mail, JSON_UNESCAPED_SLASHES ), $address ) );
$check( 'its button opens the conversation', $conv_id && false !== strpos( (string) $mail['message'], 'conversation_id=' . $conv_id ) );
$check( 'the bell opens the conversation', $conv_id && false !== strpos( wpss_get_notification_url( (array) $bell ), 'conversation_id=' . $conv_id ) );

// The vendor's answer reaches the buyer by mail, as on an order (Basecamp 10642389098).
$mails    = array();
$reply    = static fn() => ( new \WPSellServices\Services\ConversationService() )->send_message( $conv_id, $vendor_id, 'QA-RFT yes, I can do that' );
$to_buyer = static function () use ( &$mails, $address ): array { return array_values( array_filter( $mails, static fn( $m ) => in_array( $address, (array) $m['to'], true ) ) ); };
$unmute   = static fn() => delete_transient( 'wpss_email_cooldown_' . md5( $address . '|new_message' ) );
$reply();
$got = $to_buyer();
$raw = (string) wp_json_encode( $got, JSON_UNESCAPED_SLASHES );
$check( 'the buyer gets one mail with the answer', 1 === count( $got ) && false !== strpos( $raw, 'QA-RFT yes, I can do that' ), (string) count( $got ) );
$check( '  its button opens the conversation, and it names no order', false !== strpos( $raw, 'conversation_id=' . $conv_id ) && false === strpos( $raw, 'Order #' ) );
$check( '  without the vendor address', false === strpos( $raw, get_userdata( $vendor_id )->user_email ) );
$check( '  and the vendor gets none', 1 === count( $mails ) );
$notif_was = get_option( 'wpss_notifications' );
update_option( 'wpss_notifications', array_merge( (array) $notif_was, array( 'notify_new_message' => 0 ) ) );
$unmute();
$reply();
$check( 'message emails off: no more mail', 1 === count( $to_buyer() ) );
update_option( 'wpss_notifications', $notif_was );

// Held for a while: sent when unread, dropped when read.
$delay = static fn() => 5;
add_filter( 'wpss_message_email_delay_minutes', $delay );
$mails = array();
$reply();
remove_filter( 'wpss_message_email_delay_minutes', $delay );
$check( 'with a delay nothing is sent at once', array() === $mails );
$unmute();
$mailer = new \WPSellServices\Services\EmailService();
$mailer->send_delayed_message_email( 0, $vendor_id, 'QA-RFT later', '', $conv_id );
$check( '  the held mail goes out while unread', 1 === count( $to_buyer() ) );
( new \WPSellServices\Services\ConversationService() )->mark_as_read( $conv_id, $buyer );
$unmute();
$mailer->send_delayed_message_email( 0, $vendor_id, 'QA-RFT later', '', $conv_id );
$check( '  and not after the buyer read it', 1 === count( $to_buyer() ) );

// No mail between members names a member's address as its reply address.
$source = (string) file_get_contents( WPSS_PLUGIN_DIR . 'src/Services/EmailService.php' );
$check( 'no other email sets a member as its reply address', ! preg_match( "/'reply_to_email'\\s*=>/", $source ) );

$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wpss_notifications WHERE user_id = %d AND created_at >= %s", $vendor_id, gmdate( 'Y-m-d H:i:s', time() - 120 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
wp_set_current_user( 0 );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $buyer );

echo $fails ? "{$fails} FAILED\n" : "All passed\n";
