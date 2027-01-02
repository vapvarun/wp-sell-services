<?php
/**
 * The abilities every Wbcom product has under the same names: describe, settings, setup.
 *
 * Contract: docs/standards/central-command.md. Each hands over to the service its screen uses.
 *
 * @package WPSellServices\Core
 * @since   2.1.1
 */

declare(strict_types=1);

namespace WPSellServices\Core;

use WPSellServices\Demo\DemoService;
use WPSellServices\PostTypes\BuyerRequestPostType;
use WPSellServices\Services\DisputeService;
use WPSellServices\Services\SetupService;
use WPSellServices\Services\VendorService;

defined( 'ABSPATH' ) || exit;

/**
 * Site-level abilities.
 *
 * @since 2.1.1
 */
class SiteAbilities {

	/**
	 * Register them.
	 *
	 * @return void
	 */
	public static function register(): void {
		$any     = array( 'type' => array( 'string', 'integer', 'number', 'boolean', 'array', 'object', 'null' ) );
		$texts   = array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		);
		$rows    = static fn( array $properties ): array => array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'properties' => $properties,
			),
		);
		$fields  = array( AbilitiesRegistrar::class, 'fields' );
		$setting = $fields( 'id:string label:string where:string' );

		AbilitiesRegistrar::register(
			'wpss/describe',
			array(
				'label'       => __( 'Describe the marketplace', 'wp-sell-services' ),
				'description' => __( 'What WP Sell Services is, its version, whether Pro and its licence are active, what visitors can do, what the demo can hold and which settings sections exist. Start here.', 'wp-sell-services' ),
				'output'      => $fields( 'name:string summary:string version:string pro_active:boolean licence:string' ) + array(
					'does'              => $texts,
					'demo_kinds'        => $rows( $fields( 'id:string label:string default:integer max:integer' ) ),
					'settings_sections' => $rows( $fields( 'id:string label:string' ) ),
					'needs'             => $texts,
				),
				'kind'        => 'read',
				'run'         => array( self::class, 'describe' ),
			)
		);

		AbilitiesRegistrar::register(
			'wpss/get-settings',
			array(
				'label'       => __( 'Find settings', 'wp-sell-services' ),
				'description' => __( 'Find settings by plain words or by section, with their value, default and allowed choices. Secret keys are masked. A locked setting says why it cannot be changed here.', 'wp-sell-services' ),
				'input'       => array(
					'search'  => array(
						'type'        => 'string',
						'description' => __( 'Plain words, for example "minimum withdrawal". The 20 closest settings come back.', 'wp-sell-services' ),
					),
					'section' => array(
						'type'        => 'string',
						'description' => __( 'Every setting of one section. Section IDs come from wpss/describe.', 'wp-sell-services' ),
					),
				),
				'output'      => array(
					'settings' => $rows(
						$setting + $fields( 'section:string description:string type:string secret:boolean locked:string min:number? max:number?' ) + array(
							'value'   => $any,
							'default' => $any,
							'choices' => $rows( $fields( 'value:string label:string' ) ),
						)
					),
					'total'    => array( 'type' => 'integer' ),
				),
				'kind'        => 'read',
				'run'         => array( self::class, 'get_settings' ),
			)
		);

		AbilitiesRegistrar::register(
			'wpss/update-settings',
			array(
				'label'       => __( 'Update settings', 'wp-sell-services' ),
				'description' => __( 'Change one or more settings found with wpss/get-settings. All of them are saved or none. Returns the old value of each, so sending those back undoes it, except for a secret key.', 'wp-sell-services' ),
				'input'       => array(
					'settings' => array(
						'type'                 => 'object',
						'minProperties'        => 1,
						'description'          => __( 'Setting ID => new value.', 'wp-sell-services' ),
						'additionalProperties' => $any,
					),
					'confirm'  => array(
						'type'        => 'boolean',
						'description' => __( 'Needed for payment, payout, commission and tax settings, a secret key, the shop platform, the currency and deleting data on uninstall. Ask the owner first.', 'wp-sell-services' ),
					),
				),
				'required'    => array( 'settings' ),
				'output'      => array(
					'settings' => $rows(
						$setting + array(
							'old' => $any,
							'new' => $any,
						)
					),
					'notes'    => $texts,
				),
				'kind'        => 'destructive',
				'open_world'  => true, // Saving payment keys checks them with the payment service.
				'run'         => static function ( array $input ) {
					$done = AbilitySettings::update( (array) $input['settings'], ! empty( $input['dry_run'] ), ! empty( $input['confirm'] ) );
					return is_wp_error( $done ) ? $done : array( 'dry_run' => ! empty( $input['dry_run'] ) ) + $done;
				},
			)
		);

		AbilitiesRegistrar::register(
			'wpss/get-setup-state',
			array(
				'label'       => __( 'Get setup state', 'wp-sell-services' ),
				'description' => __( 'Whether the marketplace is set up, and for each step whether it is done, what is missing and where to fix it.', 'wp-sell-services' ),
				'output'      => array(
					'complete' => array( 'type' => 'boolean' ),
					'steps'    => $rows( $fields( 'id:string label:string done:boolean required:boolean missing:string? where:string' ) ),
				),
				'kind'        => 'read',
				'run'         => static fn(): array => SetupService::state(),
			)
		);

		$choices = array();
		foreach ( array(
			'platform_name'              => array( 'string', __( 'Name of the marketplace.', 'wp-sell-services' ) ),
			'currency'                   => array( 'string', __( 'Three-letter code, for example USD.', 'wp-sell-services' ) ),
			'commission_rate'            => array( 'number', __( 'Percentage of each sale the marketplace keeps.', 'wp-sell-services' ) ),
			'vendor_registration'        => array( 'string', __( 'Who can become a vendor: open, or approval when you check each one.', 'wp-sell-services' ) ),
			'require_service_moderation' => array( 'boolean', __( 'Check every service before it is published.', 'wp-sell-services' ) ),
			'categories'                 => array( 'array', __( 'Names of service categories to add.', 'wp-sell-services' ) ),
		) as $name => list( $type, $description ) ) {
			$choices[ $name ] = array(
				'type'        => $type,
				'description' => $description,
			);
		}
		$choices['categories'] += array(
			'maxItems' => 50,
			'items'    => array( 'type' => 'string' ),
		);
		AbilitiesRegistrar::register(
			'wpss/run-setup',
			array(
				'label'       => __( 'Run setup', 'wp-sell-services' ),
				'description' => __( 'Finish setup without the wizard: create the missing pages and apply the choices given. Anything the owner already chose is kept; change that with wpss/update-settings.', 'wp-sell-services' ),
				'input'       => $choices,
				'output'      => array(
					'changes'  => $texts,
					'kept'     => $texts,
					'complete' => array( 'type' => 'boolean' ),
				),
				'kind'        => 'write',
				'idempotent'  => true,
				'run'         => static function ( array $input ) {
					$done = SetupService::run( $input, ! empty( $input['dry_run'] ) );
					return is_wp_error( $done ) ? $done : array( 'dry_run' => ! empty( $input['dry_run'] ) ) + $done;
				},
			)
		);

		AbilitiesRegistrar::register(
			'wpss/get-site-overview',
			array(
				'label'       => __( 'Get the marketplace at a glance', 'wp-sell-services' ),
				'description' => __( 'How many services, vendors, orders, disputes and buyer requests there are, by status, and what is waiting for the owner.', 'wp-sell-services' ),
				'output'      => $fields( 'services:object vendors:integer orders:object disputes:object buyer_requests:object waiting:object' ),
				'kind'        => 'read',
				'run'         => array( self::class, 'overview' ),
			)
		);

		self::register_demo();
	}

	/**
	 * Demo content: is it there, add it in steps, remove it.
	 *
	 * @return void
	 */
	private static function register_demo(): void {
		$counts = array(
			'type'                 => 'object',
			'additionalProperties' => array( 'type' => 'integer' ),
		);
		$next   = array(
			'type'        => array( 'string', 'null' ),
			'description' => __( 'Not null when there is more to do: send it to wpss/seed-demo as step.', 'wp-sell-services' ),
		);
		$texts  = array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		);
		$kinds  = array();
		foreach ( DemoService::KINDS as $kind => $range ) {
			$kinds[ $kind ] = array_combine( array( 'default', 'minimum', 'maximum' ), $range ) + array( 'type' => 'integer' );
		}

		AbilitiesRegistrar::register(
			'wpss/get-demo-state',
			array(
				'label'       => __( 'Get demo state', 'wp-sell-services' ),
				'description' => __( 'Whether demo content is on the site, how much of each kind, and the next step of a build that was not finished.', 'wp-sell-services' ),
				'output'      => array(
					'present'   => array( 'type' => 'boolean' ),
					'build_id'  => array( 'type' => array( 'string', 'null' ) ),
					'counts'    => $counts,
					'next_step' => $next,
				),
				'kind'        => 'read',
				'run'         => static fn(): array => DemoService::state(),
			)
		);

		AbilitiesRegistrar::register(
			'wpss/seed-demo',
			array(
				'label'       => __( 'Add demo content', 'wp-sell-services' ),
				'description' => __( 'Fill the site with a ready-to-show marketplace: vendors, services, orders in every status, reviews, conversations and buyer requests. It runs in steps: call again with step set to the next_step returned until that is null. No email is sent. When demo content is already here it says so and adds nothing.', 'wp-sell-services' ),
				'input'       => array(
					'kinds'      => array(
						'type'                 => 'object',
						'description'          => __( 'How many of each kind. Vendors, reviews and conversations come with them.', 'wp-sell-services' ),
						'properties'           => $kinds,
						'additionalProperties' => false,
					),
					'profile'    => array(
						'type'        => 'object',
						'description' => __( 'The business the demo is for, passed to the wbcom_demo_content filter that can rewrite the titles.', 'wp-sell-services' ),
						'properties'  => AbilitiesRegistrar::fields( 'business:string audience:string tone:string language:string' ),
					),
					'people'     => array(
						'type'        => 'array',
						'maxItems'    => 50,
						'items'       => array( 'type' => 'integer' ),
						'description' => __( 'User IDs to use instead of demo accounts: vendors among them sell, the others buy and review. Their accounts are never changed or removed, they get no demo earnings, and what the demo gave them goes with it.', 'wp-sell-services' ),
					),
					'start_date' => array(
						'type'        => 'string',
						'pattern'     => '^\d{4}-\d{2}-\d{2}$',
						'description' => __( 'YYYY-MM-DD of the oldest order; 90 days ago when left out.', 'wp-sell-services' ),
					),
					'step'       => array(
						'type'        => 'string',
						'description' => __( 'The next_step of the previous call. Leave it out to start.', 'wp-sell-services' ),
					),
				),
				'output'      => array(
					'created'   => array(
						'type'                 => 'object',
						'description'          => __( 'IDs made by this step, by kind.', 'wp-sell-services' ),
						'additionalProperties' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
					),
					'counts'    => $counts,
					'next_step' => $next,
					'notes'     => $texts,
				),
				'kind'        => 'write',
				'run'         => static fn( array $input ) => DemoService::seed( $input ),
			)
		);

		AbilitiesRegistrar::register(
			'wpss/remove-demo',
			array(
				'label'       => __( 'Remove demo content', 'wp-sell-services' ),
				'description' => __( 'Remove the demo content with its demo accounts. Your own content and people stay, and so does a demo service someone really ordered.', 'wp-sell-services' ),
				'output'      => array(
					'removed' => $counts,
					'notes'   => $texts,
				),
				'kind'        => 'destructive',
				'confirm'     => true,
				'run'         => static function ( array $input ) {
					if ( ! empty( $input['dry_run'] ) ) {
						return array(
							'dry_run' => true,
							'removed' => DemoService::state()['counts'],
							'notes'   => array(),
						);
					}

					$removed = DemoService::remove();
					return is_wp_error( $removed ) ? $removed : array( 'dry_run' => false ) + $removed;
				},
			)
		);
	}

	/**
	 * What the marketplace is on this site.
	 *
	 * @return array<string, mixed>
	 */
	public static function describe(): array {
		$sections = array();
		foreach ( AbilitySettings::sections() as $id => $label ) {
			$sections[] = array(
				'id'    => $id,
				'label' => $label,
			);
		}

		$labels = array(
			'services' => __( 'Services', 'wp-sell-services' ),
			'orders'   => __( 'Orders', 'wp-sell-services' ),
			'requests' => __( 'Buyer requests', 'wp-sell-services' ),
		);
		$kinds  = array();
		foreach ( DemoService::KINDS as $kind => $range ) {
			$kinds[] = array(
				'id'      => $kind,
				'label'   => $labels[ $kind ],
				'default' => $range[0],
				'max'     => $range[2],
			);
		}

		/**
		 * Filter what wpss/describe says. Pro adds its licence.
		 *
		 * @since 2.1.1
		 *
		 * @param array<string, mixed> $about name, summary, version, pro_active, licence, does, demo_kinds, settings_sections, needs.
		 */
		return (array) apply_filters(
			'wpss_ability_describe',
			array(
				'name'              => 'WP Sell Services',
				'summary'           => __( 'A marketplace where members sell services: packages, orders, delivery, milestones, disputes, reviews and vendor payouts.', 'wp-sell-services' ),
				'version'           => WPSS_VERSION,
				'pro_active'        => false,
				'licence'           => 'not_needed',
				'does'              => array( 'hire', 'buy', 'sell', 'give-feedback' ),
				'demo_kinds'        => $kinds,
				'settings_sections' => $sections,
				'needs'             => array(),
			)
		);
	}

	/**
	 * Settings that match.
	 *
	 * @param array<string, mixed> $input `search`, `section`.
	 * @return array{settings: array<int, array<string, mixed>>, total: int}
	 */
	public static function get_settings( array $input ): array {
		$out = array();
		foreach ( AbilitySettings::find( (string) ( $input['search'] ?? '' ), (string) ( $input['section'] ?? '' ) ) as $id => $field ) {
			$choices = array();
			foreach ( $field['choices'] as $value => $label ) {
				$choices[] = array(
					'value' => (string) $value,
					'label' => (string) $label,
				);
			}
			$out[] = array(
				'id'      => (string) $id,
				'choices' => $choices,
			) + array_intersect_key( $field, array_flip( array( 'label', 'where', 'section', 'description', 'type', 'secret', 'locked', 'min', 'max', 'value', 'default' ) ) );
		}

		return array(
			'settings' => $out,
			'total'    => count( $out ),
		);
	}

	/**
	 * How much of everything there is: one COUNT per kind.
	 *
	 * @return array<string, mixed>
	 */
	public static function overview(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one count, for an administrator.
		$orders = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$wpdb->prefix}wpss_orders GROUP BY status", OBJECT_K );

		return array(
			'services'       => array_filter( array_map( 'intval', (array) wp_count_posts( 'wpss_service' ) ) ),
			'vendors'        => ( new VendorService() )->count_all(),
			'orders'         => array_map( static fn( object $row ): int => (int) $row->n, $orders ),
			'disputes'       => ( new DisputeService() )->count_by_status(),
			'buyer_requests' => array_filter( array_map( 'intval', (array) wp_count_posts( BuyerRequestPostType::POST_TYPE ) ) ),
			'waiting'        => array(
				'services_to_review'   => wpss_count_pending_services(),
				'disputes_to_decide'   => wpss_count_disputes_awaiting_admin(),
				'withdrawals_to_check' => wpss_count_withdrawals_to_approve(),
			),
		);
	}
}
