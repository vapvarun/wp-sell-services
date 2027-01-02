<?php
/**
 * Every job the plugin queues has a handler when the queue runs.
 *
 * The repair of projects in phases was queued by the update, but its handler sat in a method nothing calls: the job
 * failed with "no callbacks are registered" on every store, while the test that called the repair itself passed.
 *
 * Run: wp eval-file tests/test-queued-jobs-have-a-handler.php
 *
 * @package WPSellServices
 */

require_once __DIR__ . '/exit-on-fail.php';

$fails = 0;
$hooks = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( WPSS_PLUGIN_DIR . 'src' ) ) as $file ) {
	if ( 'php' === $file->getExtension() ) {
		preg_match_all( "/(?:schedule_(?:single|recurring)|enqueue_async|as_(?:schedule_\w+|enqueue_async)_action)\(\s*(?:[^,'()]+(?:\(\))?[^,'()]*,\s*){0,2}'(wpss_\w+)'/", (string) file_get_contents( $file->getPathname() ), $found ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$hooks = array_merge( $hooks, $found[1] );
	}
}
$pending = function_exists( 'as_get_scheduled_actions' ) ? as_get_scheduled_actions( array( 'group' => 'wpss', 'status' => 'pending', 'per_page' => 200 ) ) : array();
foreach ( $pending as $action ) {
	$hooks[] = $action->get_hook();
}
$hooks = array_unique( $hooks );
sort( $hooks );

foreach ( array_merge( $hooks, array( 'wpss_repair_contracts' ) ) as $hook ) {
	$ok = (bool) has_action( $hook );
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $hook . "\n";
	$fails += $ok ? 0 : 1;
}

exit( $fails || count( $hooks ) < 5 ? 1 : 0 );
