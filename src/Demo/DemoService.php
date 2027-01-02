<?php
/**
 * Demo content for AI tools and the Wbcom Demo Installer: state, build in steps, remove.
 *
 * @package WPSellServices\Demo
 * @since   2.1.1
 */

declare( strict_types=1 );

namespace WPSellServices\Demo;

defined( 'ABSPATH' ) || exit;

/**
 * The seeder and the removal the admin buttons use, one short step per request.
 *
 * @since 2.1.1
 */
class DemoService {

	/**
	 * Transient holding a build that is not finished.
	 */
	public const BUILD = 'wpss_demo_build';

	/**
	 * What can be asked for: kind => array( default, minimum, maximum ).
	 */
	public const KINDS = array(
		'services' => array( 12, 1, 24 ),
		'orders'   => array( 55, 22, 200 ), // 22 shows every order status twice.
		'requests' => array( 6, 0, 6 ),
	);

	/**
	 * What demo content is on the site.
	 *
	 * @return array{present: bool, build_id: string|null, counts: array<string, int>, next_step: string|null}
	 */
	public static function state(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- counts, for an administrator.
		$posts  = $wpdb->get_results( "SELECT p.post_type, COUNT(DISTINCT p.ID) AS n FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wpss_demo_content' WHERE p.post_type IN ( 'wpss_service', 'wpss_request' ) GROUP BY p.post_type", OBJECT_K );
		$counts = array(
			'services' => (int) ( $posts['wpss_service']->n ?? 0 ),
			'orders'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpss_orders WHERE meta LIKE '%Seeded demo order.%'" ),
			'requests' => (int) ( $posts['wpss_request']->n ?? 0 ),
			'members'  => (int) $wpdb->get_var( "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE meta_key = '_wpss_demo_content'" ),
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$build = get_transient( self::BUILD );

		return array(
			'present'   => wpss_has_demo_content(),
			'build_id'  => $build ? $build['id'] : null,
			'counts'    => $counts,
			'next_step' => $build ? self::token( $build ) : null,
		);
	}

	/**
	 * Start a build, or run its next step.
	 *
	 * @param array<string, mixed> $input As wpss/seed-demo.
	 * @return array<string, mixed>|\WP_Error `created`, `counts`, `next_step`, `notes`.
	 */
	public static function seed( array $input ) {
		return self::locked( static fn() => self::next_step( $input ) );
	}

	/**
	 * Run one demo job at a time: a removal during a step would be undone when the step saves.
	 *
	 * @param callable $job What to run.
	 * @return array<string, mixed>|\WP_Error What the job returns, or that one is running.
	 */
	private static function locked( callable $job ) {
		global $wpdb;

		$lock = wpss_lock_name( 'wpss_demo_build' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) ) { // Null on a database without locks (SQLite): go on.
			return new \WP_Error( 'wpss_demo_busy', __( 'A step is already running. Ask wpss/get-demo-state in a moment.', 'wp-sell-services' ), array( 'status' => 409 ) );
		}

		try {
			return $job();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		}
	}

	/**
	 * Start a build, or run its next step. Runs inside locked().
	 *
	 * @param array<string, mixed> $input As wpss/seed-demo.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function next_step( array $input ) {
		$dry_run = ! empty( $input['dry_run'] );
		$build   = get_transient( self::BUILD );
		$step    = (string) ( $input['step'] ?? '' );

		if ( '' !== $step ) {
			if ( ! $build || self::token( $build ) !== $step ) {
				return new \WP_Error( 'wpss_demo_step', __( 'That step is not the next one. wpss/get-demo-state says which is.', 'wp-sell-services' ), array( 'status' => 409 ) );
			}
		} elseif ( $build ) {
			return self::answer( array(), self::token( $build ), array( __( 'A build is not finished. Continue it with next_step, or remove it with wpss/remove-demo.', 'wp-sell-services' ) ), $dry_run );
		} elseif ( wpss_has_demo_content() ) {
			return self::answer( array(), null, array( __( 'Already seeded: demo content is on this site. Nothing was added.', 'wp-sell-services' ) ), $dry_run );
		} else {
			$build = self::plan( $input );
			if ( is_wp_error( $build ) ) {
				return $build;
			}
		}

		if ( $dry_run ) {
			return self::answer( array(), '' === $step ? null : self::token( $build ), array( sprintf( /* translators: 1: services, 2: orders, 3: buyer requests. */ __( 'Would add %1$d services, %2$d orders and %3$d buyer requests, with their members, reviews and conversations.', 'wp-sell-services' ), $build['state']['args']['services'], $build['state']['args']['orders'], $build['state']['args']['requests'] ) ), true );
		}

		$build['state'] = self::quietly( static fn(): array => ( new MarketplaceSeeder() )->advance( $build['state'] ) );
		$done           = ! $build['state']['queue'];
		$done ? delete_transient( self::BUILD ) : set_transient( self::BUILD, $build, WEEK_IN_SECONDS );

		return self::answer( $build['state']['made'], $done ? null : self::token( $build ), array(), false );
	}

	/**
	 * Remove the demo content. A demo service with a real order stays.
	 *
	 * @return array{removed: array<string, int>, notes: string[]}|\WP_Error
	 */
	public static function remove() {
		return self::locked( static fn(): array => self::remove_all() );
	}

	/**
	 * Remove the demo content. Runs inside locked().
	 *
	 * @return array{removed: array<string, int>, notes: string[]}
	 */
	private static function remove_all(): array {
		$before = self::state()['counts'];
		$kept   = self::quietly( 'wpss_delete_demo_content' )['kept'];
		$after  = self::state()['counts'];
		$out    = array();
		foreach ( $before as $kind => $count ) {
			$out[ $kind ] = $count - $after[ $kind ];
		}

		return array(
			'removed' => $out,
			/* translators: %d: number of services. */
			'notes'   => $kept ? array( sprintf( _n( '%d demo service has a real order, so it stays with its vendor.', '%d demo services have real orders, so they stay with their vendors.', $kept, 'wp-sell-services' ), $kept ) ) : array(),
		);
	}

	/**
	 * A new build from what was asked.
	 *
	 * @param array<string, mixed> $input As wpss/seed-demo.
	 * @return array{id: string, state: array<string, mixed>}|\WP_Error
	 */
	private static function plan( array $input ) {
		$args = array(
			'people'  => array_map( 'intval', (array) ( $input['people'] ?? array() ) ),
			'profile' => (array) ( $input['profile'] ?? array() ),
			'start'   => isset( $input['start_date'] ) ? (int) strtotime( $input['start_date'] . ' UTC' ) : time() - 90 * DAY_IN_SECONDS,
		);
		foreach ( self::KINDS as $kind => $range ) {
			$args[ $kind ] = (int) ( $input['kinds'][ $kind ] ?? $range[0] );
		}
		if ( $args['start'] <= 0 || $args['start'] > time() - DAY_IN_SECONDS ) {
			return new \WP_Error( 'wpss_demo_date', __( 'start_date must be a day in the past, as YYYY-MM-DD.', 'wp-sell-services' ), array( 'status' => 400 ) );
		}
		foreach ( $args['people'] as $user_id ) {
			if ( ! get_userdata( $user_id ) ) {
				return new \WP_Error( 'wpss_demo_people', sprintf( /* translators: %d: user ID. */ __( 'There is no user with ID %d.', 'wp-sell-services' ), $user_id ), array( 'status' => 400 ) );
			}
		}

		return array(
			'id'    => strtolower( wp_generate_password( 8, false ) ),
			'state' => ( new MarketplaceSeeder() )->begin( $args ),
		);
	}

	/**
	 * The name of a build's next step: it changes with every step, so none runs twice.
	 *
	 * @param array{id: string, state: array<string, mixed>} $build Build.
	 * @return string
	 */
	private static function token( array $build ): string {
		return $build['id'] . '-' . count( $build['state']['queue'] ) . '-' . str_replace( ':', '-', $build['state']['queue'][0] );
	}

	/**
	 * The answer of wpss/seed-demo.
	 *
	 * @param array<string, int[]> $created Ids made, by kind.
	 * @param string|null          $next    Next step.
	 * @param string[]             $notes   Notes.
	 * @param bool                 $dry_run Whether nothing was done.
	 * @return array<string, mixed>
	 */
	private static function answer( array $created, ?string $next, array $notes, bool $dry_run ): array {
		return array(
			'dry_run'   => $dry_run,
			'created'   => $created,
			'counts'    => self::state()['counts'],
			'next_step' => $next,
			'notes'     => $notes,
		);
	}

	/**
	 * Run something that sends no mail and tells no real member.
	 *
	 * @param callable $run What to run.
	 * @return mixed
	 */
	private static function quietly( callable $run ) {
		$notify = static fn( bool $yes, int $user_id ): bool => $yes && (bool) get_user_meta( $user_id, '_wpss_demo_content', true );
		add_filter( 'pre_wp_mail', '__return_false', 99 );
		add_filter( 'wpss_create_notification', $notify, 99, 2 );
		try {
			return $run();
		} finally {
			remove_filter( 'pre_wp_mail', '__return_false', 99 );
			remove_filter( 'wpss_create_notification', $notify, 99 );
		}
	}
}
