<?php
/**
 * Setting the marketplace up: the steps, their state, and finishing.
 *
 * The setup wizard and the run-setup ability share it.
 *
 * @package WPSellServices\Services
 * @since   2.1.1
 */

declare(strict_types=1);

namespace WPSellServices\Services;

use WP_Error;
use WPSellServices\Admin\Settings;
use WPSellServices\Core\AbilitySettings;

defined( 'ABSPATH' ) || exit;

/**
 * Marketplace setup.
 *
 * @since 2.1.1
 */
class SetupService {

	/** Choices run() takes => the setting each one is. */
	public const CHOICES = array(
		'platform_name'              => 'general.platform_name',
		'currency'                   => 'general.currency',
		'commission_rate'            => 'commission.commission_rate',
		'vendor_registration'        => 'vendor.vendor_registration',
		'require_service_moderation' => 'vendor.require_service_moderation',
	);

	/**
	 * Required pages that do not exist, as page key => title.
	 *
	 * @return array<string, string>
	 */
	public static function missing_pages(): array {
		return array_filter( wpss_get_required_pages(), static fn( string $key ): bool => ! wpss_get_page_id( $key ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Each step, and whether the marketplace can run.
	 *
	 * @return array{complete: bool, steps: array<int, array<string, mixed>>}
	 */
	public static function state(): array {
		$pages    = self::missing_pages();
		$statuses = array_column( wpss_payment_method_rows(), 'status' );
		$ready    = ! wpss_uses_standalone_payments() || in_array( 'live', $statuses, true );
		$people   = (bool) get_option( 'users_can_register' );
		$terms    = (int) wp_count_terms( array( 'taxonomy' => 'wpss_service_category', 'hide_empty' => false ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one line.
		$steps    = array(
			array(
				'id'       => 'pages',
				'label'    => __( 'Marketplace pages', 'wp-sell-services' ),
				'done'     => ! $pages,
				'required' => true,
				/* translators: %s: page titles */
				'missing'  => $pages ? sprintf( __( 'These pages are missing: %s.', 'wp-sell-services' ), implode( ', ', $pages ) ) : null,
				'where'    => wpss_get_settings_url( 'pages' ),
			),
			array(
				'id'       => 'payments',
				'label'    => __( 'A way to take payments', 'wp-sell-services' ),
				'done'     => $ready,
				'required' => false,
				'missing'  => $ready ? null : ( in_array( 'test', $statuses, true ) ? __( 'Payments are in test mode: no real money is taken.', 'wp-sell-services' ) : __( 'No payment method is ready, so nobody can buy.', 'wp-sell-services' ) ),
				'where'    => wpss_get_settings_url( 'payments' ),
			),
			array(
				'id'       => 'categories',
				'label'    => __( 'Service categories', 'wp-sell-services' ),
				'done'     => $terms > 0,
				'required' => false,
				'missing'  => $terms ? null : __( 'There are no service categories.', 'wp-sell-services' ),
				'where'    => admin_url( 'edit-tags.php?taxonomy=wpss_service_category&post_type=wpss_service' ),
			),
			array(
				'id'       => 'sign_up',
				'label'    => __( 'New members can sign up', 'wp-sell-services' ),
				'done'     => $people,
				'required' => false,
				'missing'  => $people ? null : __( 'Registration is off in WordPress, so nobody new can join as a buyer or a vendor.', 'wp-sell-services' ),
				'where'    => admin_url( 'options-general.php' ),
			),
		);

		return array(
			'complete' => ! $pages,
			'steps'    => $steps,
		);
	}

	/**
	 * Create what is missing and apply the choices the owner has not made yet.
	 *
	 * @param array<string, mixed> $choices CHOICES, plus categories: a list of names.
	 * @param bool                 $dry_run Only say what would happen.
	 * @return array{changes: string[], kept: string[], complete: bool}|WP_Error
	 */
	public static function run( array $choices, bool $dry_run ) {
		$fields  = AbilitySettings::fields();
		$save    = array();
		$changes = array();
		$kept    = array();

		foreach ( self::CHOICES as $name => $id ) {
			if ( ! array_key_exists( $name, $choices ) || $choices[ $name ] === $fields[ $id ]['value'] ) {
				continue;
			}
			if ( '' !== $fields[ $id ]['locked'] || $fields[ $id ]['value'] !== $fields[ $id ]['default'] ) {
				$kept[] = $fields[ $id ]['label'];
				continue;
			}
			$save[ $id ] = $choices[ $name ];
			$changes[]   = $fields[ $id ]['label'];
		}

		// First: a choice that is not valid stops here, before anything is created.
		$saved = AbilitySettings::update( $save, $dry_run, true );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		foreach ( self::missing_pages() as $key => $title ) {
			$page = $dry_run ? array() : ( new Settings() )->create_page( $key, $title );
			if ( is_wp_error( $page ) ) {
				return $page;
			}
			/* translators: %s: page title */
			$changes[] = sprintf( __( 'Page: %s', 'wp-sell-services' ), $title );
		}

		foreach ( self::new_categories( (array) ( $choices['categories'] ?? array() ) ) as $name ) {
			$term = $dry_run ? array() : wp_insert_term( $name, 'wpss_service_category' );
			if ( is_wp_error( $term ) ) {
				return $term;
			}
			/* translators: %s: category name */
			$changes[] = sprintf( __( 'Category: %s', 'wp-sell-services' ), $name );
		}

		return array(
			'changes'  => $changes,
			'kept'     => $kept,
			'complete' => ! $dry_run && self::finish(),
		);
	}

	/**
	 * Names that are not a service category yet.
	 *
	 * @param string[] $names Names.
	 * @return string[]
	 */
	public static function new_categories( array $names ): array {
		$names = array_unique( array_filter( array_map( static fn( $name ): string => trim( sanitize_text_field( (string) $name ) ), $names ) ) );

		return array_values( array_filter( $names, static fn( string $name ): bool => ! term_exists( $name, 'wpss_service_category' ) ) );
	}

	/**
	 * Mark setup as finished, when every required page exists.
	 *
	 * @return bool
	 */
	public static function finish(): bool {
		if ( self::missing_pages() ) {
			return false;
		}
		update_option( 'wpss_setup_wizard_completed', time() );
		// Clear the pages notice dismissal so it doesn't linger from a previous state.
		delete_metadata( 'user', 0, '_wpss_pages_notice_dismissed', '', true );

		return true;
	}
}
