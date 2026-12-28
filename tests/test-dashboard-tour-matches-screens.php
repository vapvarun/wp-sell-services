<?php
/**
 * The seller's dashboard tour promises only what is on the seller's screens.
 *
 * Run: wp eval-file tests/test-dashboard-tour-matches-screens.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';
require_once __DIR__ . '/fixtures.php';

$check = static function ( string $label, bool $ok ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
};
wp_set_current_user( wpss_test_fixtures()->vendor );
$tour = ( new ReflectionClass( \WPSellServices\Frontend\Tour::class ) )->newInstanceWithoutConstructor();
$step = static fn( string $id ): array => array_column( $tour->get_frontend_tour_steps(), null, 'id' )[ $id ] ?? array( 'title' => '', 'text' => '' );

remove_all_actions( 'wpss_earnings_ledger_actions' );
$check( 'the seller gets the Earnings step, named as in the menu', __( 'Earnings & payouts', 'wp-sell-services' ) === $step( 'earnings' )['title'] );
$check( 'no CSV file is promised when nothing adds one', '' !== $step( 'earnings' )['text'] && ! str_contains( $step( 'earnings' )['text'], 'CSV' ) );
add_action( 'wpss_earnings_ledger_actions', '__return_null' );
$check( 'with an export button the tour says so', str_contains( $step( 'earnings' )['text'], 'CSV' ) );
$check( 'the seller is not told to request revisions', '' !== $step( 'sales' )['text'] && ! str_contains( $step( 'sales' )['text'], 'request revisions' ) );

// The owner's tour: every box it points at is on the dashboard, in words the owner sees.
wp_set_current_user( 1 );
$screen = (string) file_get_contents( dirname( __DIR__ ) . '/src/Admin/Admin.php' );
$owner  = $tour->get_admin_tour_steps();
$here   = array_filter( array_column( array_column( $owner, 'attachTo' ), 'element' ), static fn( $css ) => str_starts_with( $css, '.' ) );
$gone   = array_filter( $here, static fn( $css ) => ! preg_match( '/class="[^"]*' . preg_quote( trim( preg_replace( '/:not.*/', '', $css ), '.' ), '/' ) . '[ "]/', $screen ) );
$check( 'every dashboard part the owner tour names exists', $here && ! $gone );
$check( 'the owner tour uses no code words', ! preg_match( '/<code>|pending_payment/', implode( ' ', array_column( $owner, 'text' ) ) ) );
echo "done\n";
