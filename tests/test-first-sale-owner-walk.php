<?php
/**
 * A new shop's first sale, as the owner and the buyer meet it: sign-up keeps the purchase, an offline order whose
 * instructions nobody wrote says so to the owner, the publish check names the real package.
 *
 * Run: wp eval-file tests/test-first-sale-owner-walk.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

global $wpdb;
$check = static function ( string $label, bool $ok, string $detail = '' ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : ' - ' . $detail ) . "\n";
};

// 1. Sign-up keeps the purchase.
wp_set_current_user( 0 );
$checkout = add_query_arg( 'package', 1, wpss_get_checkout_base_url() . '77/' );
$mapped   = '' !== wpss_marketplace_register_url( '' );
if ( $mapped && get_option( 'users_can_register' ) ) {
	$short = new \WPSellServices\Frontend\Shortcodes();
	$show  = static function ( string $form, string $back ) use ( $short ): string {
		$_GET['redirect_to'] = $back;
		$html                = $short->$form();
		unset( $_GET['redirect_to'] );
		return html_entity_decode( $html );
	};
	$login = $show( 'login_form', $checkout );
	$check( 'Create an account on the sign-in page carries the checkout', str_contains( $login, 'href="' . add_query_arg( 'redirect_to', rawurlencode( $checkout ), wp_registration_url() ) . '"' ) );
	$check( 'the sign-in page says it is about the order', str_contains( $login, 'finish your order' ) );
	$form = $show( 'register_form', $checkout );
	$check( 'the sign-up form sends the checkout along', str_contains( $form, 'name="redirect_to" value="' . $checkout . '"' ) );
	$check( 'an address on another site is dropped', ! str_contains( $show( 'register_form', 'https://evil.example/x' ), 'name="redirect_to"' ) );
	$check( 'sign-up from the menu has no return address', ! str_contains( $show( 'register_form', '' ), 'name="redirect_to"' ) );
	$_POST['redirect_to'] = '//evil.example/x';
	$check( 'the handler refuses it too', '' === wpss_requested_return_url() );
	unset( $_POST['redirect_to'] );
} else {
	echo "SKIP  no sign-up page on this site\n";
}

// 2. Offline order, instructions not written yet.
$was    = get_option( 'wpss_offline_settings' );
$orders = $wpdb->prefix . 'wpss_orders';
$ids    = array();
$buyer  = (int) wp_insert_user( array( 'user_login' => 'qa_first_' . wp_rand( 1000, 99999 ), 'user_pass' => wp_generate_password(), 'user_email' => 'qa-first-' . wp_rand( 1000, 99999 ) . '@example.test' ) );
$mails  = array();
$catch  = static function ( $pre, $atts ) use ( &$mails ) {
	$mails[ (string) ( is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : $atts['to'] ) ] = (string) $atts['message'];
	return true;
};
add_filter( 'pre_wp_mail', $catch, 10, 2 );
register_shutdown_function(
	static function () use ( &$ids, $wpdb, $orders, $was, $buyer ) {
		foreach ( $ids as $id ) {
			$wpdb->delete( $orders, array( 'id' => $id ) );
		}
		update_option( 'wpss_offline_settings', $was );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $buyer );
	}
);
$place = static function ( ?array $method ) use ( $wpdb, $orders, $buyer, &$ids, &$mails ): object {
	$wpdb->insert( $orders, array( 'order_number' => 'QA-FIRST-' . wp_generate_password( 6, false ), 'customer_id' => $buyer, 'vendor_id' => 1, 'service_id' => 0, 'platform' => 'standalone', 'status' => 'pending_payment', 'payment_status' => 'pending', 'payment_method' => 'offline', 'subtotal' => 80, 'total' => 80, 'currency' => wpss_get_currency(), 'created_at' => current_time( 'mysql', true ), 'meta' => $method ? wp_json_encode( array( 'offline_method' => $method ) ) : null ) );
	$ids[] = $id = (int) $wpdb->insert_id;
	$mails = array();
	do_action( 'wpss_offline_order_created', $id, wpss_get_order( $id ) );
	return wpss_get_order( $id );
};
$stand_in = 'The site owner will send you payment instructions by email.';
$admin    = (string) apply_filters( 'wpss_admin_notification_email', get_option( 'admin_email' ) );
$to_buyer = get_userdata( $buyer )->user_email;

update_option( 'wpss_offline_settings', array( 'enabled' => true, 'title' => 'Offline', 'instructions' => $stand_in ) );
$order   = $place( array( 'id' => 'offline', 'label' => 'Offline', 'instructions' => $stand_in ) );
$gateway = '\WPSellServices\Integrations\Gateways\OfflineGateway';
$check( 'the owner is told to send the buyer payment details', str_contains( $mails[ $admin ] ?? '', 'You have not written payment instructions yet' ) );
$check( 'the buyer is not pointed at details that are not there', ! str_contains( $mails[ $to_buyer ] ?? 'details below', 'details below' ) );
$check( 'the buyer reads that the owner will write', str_contains( $mails[ $to_buyer ] ?? '', $stand_in ) );
$check( 'the dashboard asks for instructions', ( new $gateway() )->needs_instructions() );

$screen = static function ( object $order ): string {
	ob_start();
	( new \ReflectionClass( '\WPSellServices\Admin\OrderScreen' ) )->newInstanceWithoutConstructor()->render_admin_order_actions( $order, $order->status );
	return (string) ob_get_clean();
};
$check( 'the order screen asks for instructions', str_contains( $screen( $order ), 'You have not written payment instructions yet' ) );
// The first save in Settings: the sanitizer gives each method its id, as the form does.
$row  = array( 'label' => 'Manual / Offline payment', 'instructions' => 'Pay to IBAN QA-123.', 'enabled' => '1' );
$save = static fn( array $rows ) => update_option( 'wpss_offline_settings', ( new $gateway() )->sanitize_settings( array( 'enabled' => '1', 'title' => 'Offline', 'methods' => $rows ) ) );
$save( array( $row ) );
$check( 'the order placed before now shows the real instructions', str_contains( ( new $gateway() )->render_buyer_instructions( (int) $order->id ), 'IBAN QA-123' ) );
$check( 'the order screen stops asking', ! str_contains( $screen( $order ), 'You have not written payment instructions yet' ) );
$check( 'the dashboard stops asking', ! ( new $gateway() )->needs_instructions() );
$place( $gateway::get_methods()[0] ); // What checkout records on the order.
$check( 'with instructions the buyer email carries them', str_contains( $mails[ $to_buyer ] ?? '', 'details below' ) && str_contains( $mails[ $to_buyer ] ?? '', 'IBAN QA-123' ) );
$check( 'and the owner email no longer asks', ! str_contains( $mails[ $admin ] ?? 'You have not written', 'You have not written' ) );

update_option( 'wpss_offline_settings', array( 'enabled' => '1', 'methods' => array( array( 'id' => 'bank', 'label' => 'Bank', 'instructions' => 'IBAN X', 'enabled' => true ), array( 'id' => 'cash', 'label' => 'Cash', 'instructions' => '', 'enabled' => true ) ) ) );
$check( 'one named method without instructions still asks', ( new $gateway() )->needs_instructions() );

$check( 'an order whose method was removed still says the owner will write', str_contains( ( new $gateway() )->render_buyer_instructions( (int) $order->id ), $stand_in ) );

// 3. The publish check uses the package's own name.
$errors = implode( ' ', wpss_validate_service_publishable( array( 'packages' => array( array( 'name' => 'Standard', 'price' => 1, 'delivery_days' => 3 ) ) ) ) );
$check( 'the price error names the Standard package', str_contains( $errors, 'The price of the Standard package' ) && ! str_contains( $errors, 'Basic' ), $errors );

echo "done\n";
