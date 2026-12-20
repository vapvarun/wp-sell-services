<?php
/**
 * The personal-data eraser removes marketplace data and never the account.
 *
 * Tools > Erase Personal Data used to delete the WordPress user. That broke
 * erasure itself: every plugin eraser that ran after ours looked the member up
 * by email, found nobody, and erased nothing. The eraser and the delete_user
 * cascade now share one table list (DataCascadeHandler::OWN_ROWS and
 * SHARED_ROWS), and the class test below plants a row in every entry of it.
 *
 * @package WPSellServices\Tests\Integration
 */

declare(strict_types=1);

namespace WPSellServices\Tests\Integration;

use WPSellServices\Privacy\PersonalData;
use WPSellServices\Services\DataCascadeHandler;
use WPSellServices\Tests\TestCase;

/**
 * Privacy eraser behaviour.
 */
class PrivacyEraserTest extends TestCase {

	/**
	 * Users created by a test, removed in tear_down.
	 *
	 * @var int[]
	 */
	private array $users = array();

	/**
	 * Rows planted by a test, as table => ids.
	 *
	 * @var array<string, int[]>
	 */
	private array $rows = array();

	/**
	 * Remove what the test made.
	 *
	 * @return void
	 */
	protected function tear_down(): void {
		global $wpdb;

		foreach ( $this->rows as $table => $ids ) {
			foreach ( $ids as $id ) {
				$wpdb->delete( $wpdb->prefix . 'wpss_' . $table, array( 'id' => $id ), array( '%d' ) );
			}
		}

		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $this->users as $user_id ) {
			if ( get_userdata( $user_id ) ) {
				wp_delete_user( $user_id );
			}
		}

		$this->rows  = array();
		$this->users = array();
		parent::tear_down();
	}

	/**
	 * A throwaway member.
	 *
	 * @return \WP_User
	 */
	private function member(): \WP_User {
		$login = 'wpss-erase-' . wp_generate_password( 8, false );
		$id    = wp_insert_user(
			array(
				'user_login' => $login,
				'user_email' => $login . '@example.test',
				'user_pass'  => wp_generate_password(),
				'role'       => 'subscriber',
			)
		);
		$this->assertIsInt( $id );
		$this->users[] = $id;

		return get_userdata( $id );
	}

	/**
	 * Insert a row with $column = $user_id, filling every required column with a harmless value.
	 *
	 * @param string               $table     Table without prefix.
	 * @param string               $column    Column that names the member.
	 * @param int                  $user_id   Member.
	 * @param array<string, mixed> $overrides Values to force.
	 * @return int Row id.
	 */
	private function plant( string $table, string $column, int $user_id, array $overrides = array() ): int {
		global $wpdb;

		$full = $wpdb->prefix . 'wpss_' . $table;
		$data = array();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $wpdb->get_results( "SHOW COLUMNS FROM {$full}" ) as $col ) {
			if ( 'NO' !== $col->Null || null !== $col->Default || str_contains( (string) $col->Extra, 'auto_increment' ) ) {
				continue;
			}
			$type = strtolower( (string) $col->Type );
			if ( preg_match( "/^enum\\('([^']*)'/", $type, $m ) ) {
				$data[ $col->Field ] = $m[1];
			} elseif ( preg_match( '/int|decimal|float|double/', $type ) ) {
				$data[ $col->Field ] = 987654;
			} elseif ( preg_match( '/date|time/', $type ) ) {
				$data[ $col->Field ] = current_time( 'mysql', true );
			} else {
				$data[ $col->Field ] = 'wpss-erase-test-' . wp_generate_password( 6, false );
			}
		}

		$data[ $column ] = $user_id;
		$data            = array_merge( $data, $overrides );

		$this->assertNotFalse( $wpdb->insert( $full, $data ), "Could not plant {$table}.{$column}: {$wpdb->last_error}" );
		$id                     = (int) $wpdb->insert_id;
		$this->rows[ $table ][] = $id;

		return $id;
	}

	/**
	 * Settled values, so a planted order or withdrawal does not count as work in flight.
	 *
	 * @param string $table Table without prefix.
	 * @return array<string, mixed>
	 */
	private function settled( string $table ): array {
		return match ( $table ) {
			'orders'      => array( 'status' => 'completed' ),
			'withdrawals' => array( 'status' => 'completed' ),
			default       => array(),
		};
	}

	/**
	 * Every ( table, column ) pair the eraser and the delete_user cascade cover.
	 *
	 * @return array<int, array{0:string,1:string}>
	 */
	private function covered(): array {
		$pairs = DataCascadeHandler::OWN_ROWS;
		foreach ( DataCascadeHandler::SHARED_ROWS as $table => $columns ) {
			foreach ( array_keys( $columns ) as $column ) {
				$pairs[] = array( $table, $column );
			}
		}

		return $pairs;
	}

	/**
	 * Rows still naming the member, as "table.column" => count.
	 *
	 * @param int $user_id Member.
	 * @return array<string, int>
	 */
	private function leftovers( int $user_id ): array {
		global $wpdb;

		$left = array();
		foreach ( $this->covered() as list( $table, $column ) ) {
			$full = $wpdb->prefix . 'wpss_' . $table;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$full} WHERE {$column} = %d", $user_id ) );
			if ( $n > 0 ) {
				$left[ "{$table}.{$column}" ] = $n;
			}
		}

		return $left;
	}

	/**
	 * Run the eraser the way core does: page until done.
	 *
	 * @param string $email Email.
	 * @return array<int, array<string, mixed>> Each page's response.
	 */
	private function erase_all( string $email ): array {
		$eraser = new PersonalData();
		$pages  = array();
		$page   = 1;
		do {
			$response = $eraser->erase( $email, $page );
			$pages[]  = $response;
			++$page;
		} while ( ! $response['done'] && $page < 50 );

		return $pages;
	}

	/**
	 * After erase() the user still exists and the marketplace rows for them are gone.
	 *
	 * @return void
	 */
	public function test_erase_keeps_the_account_and_removes_marketplace_data(): void {
		global $wpdb;

		$member = $this->member();
		$other  = $this->member();

		$order = $this->plant(
			'orders',
			'customer_id',
			$member->ID,
			array(
				'vendor_id'       => $other->ID,
				'status'          => 'completed',
				'billing_address' => '{"billing_city":"Testville"}',
			)
		);
		$this->plant( 'notifications', 'user_id', $member->ID );
		update_user_meta( $member->ID, '_wpss_favorite_services', array( 1, 2 ) );
		update_user_meta( $member->ID, 'wpss_payout_details', 'IBAN 123' );
		update_user_meta( $member->ID, 'wpss_account_status', 'suspended' );

		$pages = $this->erase_all( $member->user_email );
		$last  = end( $pages );

		$this->assertInstanceOf( \WP_User::class, get_userdata( $member->ID ), 'The eraser deleted the WordPress account.' );
		$this->assertInstanceOf( \WP_User::class, get_user_by( 'email', $member->user_email ), 'Erasers that run after ours can no longer find the member.' );
		$this->assertTrue( $last['done'] );
		$this->assertTrue( $pages[0]['items_removed'] );
		$this->assertTrue( $last['items_retained'], 'The kept, anonymised order must be reported as retained.' );

		$this->assertSame( array(), $this->leftovers( $member->ID ) );
		$this->assertSame( '', (string) get_user_meta( $member->ID, '_wpss_favorite_services', true ) );
		$this->assertSame( '', (string) get_user_meta( $member->ID, 'wpss_payout_details', true ) );
		$this->assertSame( 'suspended', get_user_meta( $member->ID, 'wpss_account_status', true ), 'Erasure must not lift a suspension.' );

		// The order stays for the other party, without the member.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT customer_id, vendor_id, billing_address FROM {$wpdb->prefix}wpss_orders WHERE id = %d", $order ) );
		$this->assertSame( 0, (int) $row->customer_id );
		$this->assertSame( $other->ID, (int) $row->vendor_id );
		$this->assertNull( $row->billing_address );

		// A second run finds nothing and says so.
		$again = $this->erase_all( $member->user_email );
		$this->assertFalse( $again[0]['items_removed'] );
		$this->assertFalse( $again[0]['items_retained'] );
	}

	/**
	 * An order in flight still refuses, keeps the data and keeps its message.
	 *
	 * @return void
	 */
	public function test_order_in_flight_refuses_and_keeps_data(): void {
		$member = $this->member();
		$other  = $this->member();

		$this->plant(
			'orders',
			'customer_id',
			$member->ID,
			array(
				'vendor_id' => $other->ID,
				'status'    => 'in_progress',
			)
		);
		$this->plant( 'notifications', 'user_id', $member->ID );
		update_user_meta( $member->ID, '_wpss_favorite_services', array( 1 ) );

		$response = ( new PersonalData() )->erase( $member->user_email, 1 );

		$this->assertFalse( $response['items_removed'] );
		$this->assertTrue( $response['items_retained'] );
		$this->assertTrue( $response['done'] );
		$this->assertStringContainsString( 'Marketplace data was kept: 1 order is still in progress or awaiting payout.', $response['messages'][0] );
		$this->assertInstanceOf( \WP_User::class, get_userdata( $member->ID ) );
		$this->assertEqualsCanonicalizing( array( 'orders.customer_id' => 1, 'notifications.user_id' => 1 ), $this->leftovers( $member->ID ) );
		$this->assertSame( array( 1 ), get_user_meta( $member->ID, '_wpss_favorite_services', true ) );
	}

	/**
	 * Class test: a row in every covered table, then erase and delete; nothing names the member after either.
	 *
	 * @return void
	 */
	public function test_every_covered_table_is_cleared_by_eraser_and_by_user_delete(): void {
		foreach ( array( 'erase', 'delete' ) as $path ) {
			$member = $this->member();

			foreach ( $this->covered() as list( $table, $column ) ) {
				$this->plant( $table, $column, $member->ID, $this->settled( $table ) );
			}
			$this->assertCount( count( $this->covered() ), $this->leftovers( $member->ID ), 'Every pair should start planted.' );

			if ( 'erase' === $path ) {
				$this->erase_all( $member->user_email );
				$this->assertInstanceOf( \WP_User::class, get_userdata( $member->ID ), 'The eraser deleted the account.' );
			} else {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $member->ID );
			}

			$this->assertSame( array(), $this->leftovers( $member->ID ), "Rows still name the member after {$path}." );
		}
	}
}
