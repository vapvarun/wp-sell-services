<?php
/**
 * The settings screens as a list an AI agent can search and change.
 *
 * Nothing is listed by hand: the rows are read from what Admin\Settings registers, what each payment
 * gateway declares and the feature modules, so a new setting is reachable the day it ships. Saving
 * goes through update_option(), which runs the same checks as the screen.
 *
 * @package WPSellServices\Core
 * @since   2.1.1
 */

declare(strict_types=1);

namespace WPSellServices\Core;

use WP_Error;
use WPSellServices\Admin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Read, search and change the settings.
 *
 * @since 2.1.1
 */
class AbilitySettings {

	/** What a saved secret reads as. */
	public const MASK = '********';

	/** Settings screen group => tab, where the two names differ. */
	private const TABS = array(
		'tax'           => 'commission',
		'notifications' => 'emails',
		'realtime'      => 'integrations',
	);

	/** Free's settings that lose something or move money when changed. See `ask` in row(). */
	private const ASK = array( 'general.ecommerce_platform', 'general.currency', 'advanced.delete_data_on_uninstall' );

	/** Sections where every setting decides who is paid, how much or how. */
	private const ASK_SECTIONS = array( 'payments', 'commission', 'payouts' );

	/**
	 * The settings screen.
	 *
	 * @var Settings|null
	 */
	private static ?Settings $screen = null;

	/**
	 * The settings screen, registered. REST and MCP requests never run admin_init.
	 *
	 * @return Settings
	 */
	private static function screen(): Settings {
		global $wp_settings_fields;

		if ( ! self::$screen ) {
			require_once ABSPATH . 'wp-admin/includes/template.php'; // add_settings_section(), get_settings_errors().
			self::$screen = new Settings();

			if ( empty( $wp_settings_fields['wpss_general'] ) ) {
				self::$screen->register_settings();
			}
			foreach ( wpss()->get_payment_gateways() as $gateway ) {
				$card = $gateway->get_settings_card();
				if ( $card && ! isset( get_registered_settings()[ $card['option_group'] ] ) && method_exists( $gateway, 'register_settings' ) ) {
					$gateway->register_settings();
				}
			}
		}

		return self::$screen;
	}

	/**
	 * Settings sections: tab id => label.
	 *
	 * @return array<string, string>
	 */
	public static function sections(): array {
		$used = array_column( self::fields(), 'section', 'section' );

		return array_map( static fn( string $label ): string => html_entity_decode( $label, ENT_QUOTES, 'UTF-8' ), array_intersect_key( self::screen()->get_tabs(), $used ) );
	}

	/**
	 * Every setting, with its value now.
	 *
	 * @return array<string, array<string, mixed>> Id => row. See row().
	 */
	public static function fields(): array {
		global $wp_settings_fields;

		$screen = self::screen();
		$rows   = array();

		foreach ( (array) $wp_settings_fields as $page => $groups ) {
			if ( ! str_starts_with( (string) $page, 'wpss_' ) ) {
				continue;
			}
			$tab = substr( $page, 5 );
			foreach ( array_merge( ...array_values( $groups ) ) as $key => $field ) {
				$args     = (array) $field['args'];
				$callback = is_array( $field['callback'] ) ? (string) $field['callback'][1] : '';
				$rows    += self::screen_rows( $screen, $callback, (string) $key, $args, self::TABS[ $tab ] ?? $tab, wp_strip_all_tags( (string) $field['title'] ) );
			}
		}

		foreach ( wpss()->get_payment_gateways() as $id => $gateway ) {
			$card = $gateway->get_settings_card();
			if ( ! $card ) {
				continue;
			}
			foreach ( $gateway->get_settings_fields() as $key => $field ) {
				$type = (string) ( $field['type'] ?? 'text' );
				// Gateways save '1' and '' for a tick box.
				$rows[ $id . '.' . $key ] = self::row(
					array(
						'option'      => (string) $card['option_group'],
						'key'         => (string) $key,
						'section'     => 'payments',
						'label'       => $card['title'] . ': ' . (string) ( $field['label'] ?? $key ),
						'description' => (string) ( $field['description'] ?? '' ),
						'type'        => array(
							'checkbox' => 'boolean',
							'number'   => 'number',
						)[ $type ] ?? 'string',
						'secret'      => 'password' === $type,
						'choices'     => (array) ( $field['options'] ?? array() ),
						'min'         => $field['min'] ?? null,
						'max'         => $field['max'] ?? null,
						'default'     => $field['default'] ?? null,
						'flag'        => true,
					)
				);
			}
		}

		foreach ( wpss_modules() as $id => $module ) {
			$rows[ 'module.' . $id ] = self::row(
				array(
					'module'      => $id,
					'section'     => 'features',
					'label'       => $module['name'],
					'description' => $module['description'],
					'type'        => 'boolean',
					'default'     => $module['default'],
					'value'       => wpss_module_enabled( $id ),
					'locked'      => $module['available'] ? '' : ( $module['unavailable_reason'] ? $module['unavailable_reason'] : __( 'This feature is not available yet.', 'wp-sell-services' ) ),
				)
			);
		}

		/**
		 * Filter the settings AI tools can read and change.
		 *
		 * For a setting whose screen does not use the Settings API. Build each row with
		 * AbilitySettings::row().
		 *
		 * @since 2.1.1
		 *
		 * @param array<string, array<string, mixed>> $rows Setting id => row.
		 */
		return (array) apply_filters( 'wpss_ability_settings', $rows );
	}

	/**
	 * One setting.
	 *
	 * @param array<string, mixed> $row {
	 *     Only what differs from the defaults below.
	 *
	 *     @type string        $option  Option it is kept in.
	 *     @type string        $key     Key in that option; '' when the option is the value itself.
	 *     @type string        $module  Feature module id, instead of an option.
	 *     @type string        $type    string, integer, number, boolean, array or object.
	 *     @type array         $choices Value => label; empty when any value of the type is allowed.
	 *     @type bool          $secret  Never shown; masked when saved.
	 *     @type string        $locked  Why it cannot be changed here.
	 *     @type bool          $flag    The option stores '1' and '' for a boolean.
	 *     @type callable|null $check   Given the new value, returns why it is refused or ''.
	 *     @type bool          $ask     The caller must send confirm to change it. A secret always asks.
	 *     @type callable|null $clean   Turns the new value into what is stored, for an option without its own save checks.
	 *     @type callable|null $saved   Runs after the option is saved; a text it returns is passed on to the caller.
	 * }
	 * @return array<string, mixed>
	 */
	public static function row( array $row ): array {
		$row += array(
			'option'      => '',
			'key'         => '',
			'module'      => '',
			'section'     => 'advanced',
			'label'       => '',
			'description' => '',
			'type'        => 'string',
			'choices'     => array(),
			'secret'      => false,
			'min'         => null,
			'max'         => null,
			'default'     => null,
			'locked'      => '',
			'flag'        => false,
			'check'       => null,
			'ask'         => false,
			'clean'       => null,
			'saved'       => null,
		);

		if ( ! array_key_exists( 'value', $row ) ) {
			$stored       = get_option( $row['option'], null );
			$row['value'] = '' === $row['key'] ? $stored : ( is_array( $stored ) ? ( $stored[ $row['key'] ] ?? null ) : null );
		}
		$row['value'] ??= $row['default'];
		if ( $row['secret'] ) {
			$row['value'] = '' === (string) $row['value'] ? '' : self::MASK;
			if ( '' !== wpss_secret_constant( $row['option'], $row['key'] ) ) {
				$row['value']  = self::MASK;
				$row['locked'] = __( 'This key is set in wp-config.php.', 'wp-sell-services' );
			}
		}
		$row['value']   = self::typed( $row['value'], $row['type'] );
		$row['default'] = null === $row['default'] ? null : self::typed( $row['default'], $row['type'] );
		$row['label']   = html_entity_decode( $row['label'], ENT_QUOTES, 'UTF-8' );
		$row['where'] ??= wpss_get_settings_url( $row['section'] );

		return $row;
	}

	/**
	 * The rows of one field on a settings screen.
	 *
	 * @param Settings             $screen   Settings screen.
	 * @param string               $callback Method that renders the field.
	 * @param string               $key      Field id.
	 * @param array<string, mixed> $args     Field arguments.
	 * @param string               $tab      Settings tab.
	 * @param string               $label    Field label.
	 * @return array<string, array<string, mixed>>
	 */
	private static function screen_rows( Settings $screen, string $callback, string $key, array $args, string $tab, string $label ): array {
		$option = (string) ( $args['option_name'] ?? $args['option'] ?? '' );
		$field  = (string) ( $args['field'] ?? '' );
		$id     = substr( '' !== $option ? $option : 'wpss_' . $key, 5 ) . ( '' !== $field ? '.' . $field : '' );
		$step   = $args['step'] ?? ( empty( $args['float'] ) ? 1 : 0.01 );
		$row    = array(
			'option'      => $option,
			'key'         => $field,
			'section'     => $tab,
			'label'       => $label,
			'description' => trim( wp_strip_all_tags( ( $args['label'] ?? '' ) . ' ' . ( $args['description'] ?? '' ) ) ),
			'default'     => wpss_settings_defaults()[ $option ][ $field ] ?? $args['default'] ?? null,
			'min'         => $args['min'] ?? null,
			'max'         => $args['max'] ?? null,
			'locked'      => empty( $args['disabled'] ) ? '' : ( '' !== wpss_currency_owner() ? __( 'Your shop plugin sets this.', 'wp-sell-services' ) : __( 'Locked: this store already has orders.', 'wp-sell-services' ) ),
		);
		if ( $row['locked'] ) {
			$row['value'] = $args['value'];
		}

		if ( 'wpss_tax' === $option ) {
			$row['value'] = self::tax_form()[ $field ] ?? null;
		}

		switch ( $callback ) {
			case 'render_checkbox_field':
				$row['type'] = 'boolean';
				break;
			case 'render_number_field':
			case 'render_standalone_number_field':
				$row['type'] = is_numeric( $step ) && floor( (float) $step ) === (float) $step ? 'integer' : 'number';
				break;
			case 'render_select_field':
				$row['choices'] = (array) $args['options'];
				if ( 'wpss_general.currency' === $option . '.' . $field ) {
					$row['check'] = static function ( string $code ): string {
						$valid = wpss_validate_store_currency( $code );
						return is_wp_error( $valid ) ? $valid->get_error_message() : '';
					};
				}
				break;
			case 'render_secret_field':
				$row['secret'] = true;
				break;
			case 'render_page_select_field':
			case 'render_standalone_page_field':
				$row['type']  = 'integer';
				$row['min']   = 0;
				$row['check'] = static fn( int $page ): string => ! $page || ( 'page' === get_post_type( $page ) && 'publish' === get_post_status( $page ) ) ? '' : __( 'Send the ID of a published page, or 0 for none.', 'wp-sell-services' );
				break;
			case 'render_standalone_email_field':
				$row['check'] = static fn( string $email ): string => '' === $email || is_email( $email ) ? '' : __( 'Not an email address.', 'wp-sell-services' );
				break;
			case 'render_ecommerce_platform_field':
				$row['choices'] = $screen->get_platform_options();
				$row['default'] = 'auto';
				break;
			case 'render_wallet_provider_field':
				$row = array(
					'option'  => 'wpss_wallet_provider',
					'choices' => $screen->get_wallet_provider_options(),
					'default' => 'internal',
				) + $row;
				break;
			case 'render_checkout_badges_field':
				$row['type']        = 'object';
				$row['default']     = array();
				$row['description'] = __( 'Badge => title and note. Badges: delivery, communication, revisions. An empty text uses the built-in one.', 'wp-sell-services' );
				break;
			case 'render_billing_fields_field':
				$id  = 'billing_field_settings.enabled';
				$row = array(
					'option'      => 'wpss_billing_field_settings',
					'key'         => 'enabled',
					'type'        => 'array',
					'choices'     => array_map( static fn( array $f ): string => $f['label'], wpss_get_all_billing_field_definitions() ),
					'default'     => array_map( 'strval', array_keys( wpss_get_all_billing_field_definitions() ) ),
					'description' => __( 'The fields checkout asks for. Name and email are always asked.', 'wp-sell-services' ),
				) + $row;
				break;
			case 'render_trusted_proxies_field':
				$row = array(
					'option'      => 'wpss_trusted_proxies',
					'description' => __( 'IP addresses or ranges of a proxy in front of the site, one per line.', 'wp-sell-services' ),
				) + $row;
				break;
			case 'render_tax_own_rates_field':
				$id  = 'tax.own_rates';
				$row = array(
					'option'      => 'wpss_tax',
					'key'         => 'own_rates',
					'type'        => 'boolean',
					'value'       => wpss_tax_own_rates(),
					'description' => __( 'Use different rates here than the other plugins on this site that share the tax settings.', 'wp-sell-services' ),
				) + $row;
				break;
			case 'render_tax_rules_field':
				$id  = 'tax.rules';
				$row = array(
					'option'      => 'wpss_tax',
					'key'         => 'rules',
					'type'        => 'array',
					'value'       => self::tax_form()['rules'],
					'description' => __( 'All the rows: country (two letters), state (its code, or empty for the whole country) and components, a list of name, rate and compound. What you send replaces the list.', 'wp-sell-services' ),
					'check'       => static function ( array $rules ): string {
						$refused = Settings::sanitize_tax_rules( $rules )['refused'];
						/* translators: %s: places, e.g. "Canada / Ontario" */
						return $refused ? sprintf( __( 'These rows are not valid: %s.', 'wp-sell-services' ), implode( ', ', $refused ) ) : '';
					},
				) + $row;
				break;
			case 'render_business_field':
				$id  = 'tax.business_' . $args['key'];
				$row = array(
					'option'  => 'wpss_tax',
					'key'     => 'business_' . $args['key'],
					'value'   => (string) ( wpss_business_details()[ $args['key'] ] ?? '' ),
					'choices' => 'country' === $args['type'] ? array( '' => __( 'None', 'wp-sell-services' ) ) + wpss_get_countries() : array(),
					'check'   => 'email' === $args['type'] ? static fn( string $email ): string => '' === $email || is_email( $email ) ? '' : __( 'Not an email address.', 'wp-sell-services' ) : null,
				) + $row;
				break;
			case 'render_text_field':
				break;
			default:
				return array(); // Not a control: nothing to read or change.
		}

		return array( $id => self::row( $row ) );
	}

	/**
	 * What the tax form posts now. The screen saves the whole form, partly to an option shared with other plugins.
	 *
	 * @return array<string, mixed>
	 */
	private static function tax_form(): array {
		$now    = wpss_tax_settings();
		$stored = (array) get_option( 'wpss_tax', array() );

		return array(
			'enable_tax'     => (bool) $now['enabled'],
			'tax_label'      => (string) $now['label'],
			'tax_rate'       => $now['rate'],
			'tax_included'   => (bool) $now['inclusive'],
			'tax_tips'       => ! empty( $stored['tax_tips'] ),
			'invoice_prefix' => $stored['invoice_prefix'] ?? null,
			'own_rates'      => wpss_tax_own_rates(),
			'rules'          => (array) $now['rules'],
			'rules_posted'   => 1,
		);
	}

	/**
	 * Settings that match plain words, closest first, or all of a section.
	 *
	 * @param string $search  Words.
	 * @param string $section Section id.
	 * @return array<string, array<string, mixed>>
	 */
	public static function find( string $search = '', string $section = '' ): array {
		$fields = self::fields();
		if ( '' !== $section ) {
			$fields = array_filter( $fields, static fn( array $f ): bool => $section === $f['section'] );
		}
		$words = array_diff( (array) preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $search ), -1, PREG_SPLIT_NO_EMPTY ), array( 'the', 'a', 'an', 'of', 'for', 'to', 'is', 'in', 'on', 'and', 'my', 'how', 'what' ) );
		if ( ! $words ) {
			return $fields;
		}

		$sections = self::sections();
		$scores   = array();
		foreach ( $fields as $id => $field ) {
			$score = 0;
			foreach ( $words as $word ) {
				$stem   = (string) preg_replace( '/(ing|ed|es|s)$/', '', $word );
				$find   = '/\b' . preg_quote( mb_strlen( $stem ) > 2 ? $stem : $word, '/' ) . '/iu';
				$score += preg_match( $find, $field['label'] . ' ' . strtr( $id, '_.', '  ' ) ) ? 3 : ( preg_match( $find, $sections[ $field['section'] ] ?? '' ) ? 2 : (int) preg_match( $find, $field['description'] ) );
			}
			if ( $score ) {
				$scores[ $id ] = $score;
			}
		}
		arsort( $scores );

		return array_map( static fn( string $id ): array => $fields[ $id ], array_combine( array_slice( array_keys( $scores ), 0, 20 ), array_slice( array_keys( $scores ), 0, 20 ) ) );
	}

	/**
	 * Change settings: all of them or none.
	 *
	 * @param array<string, mixed> $values    Setting id => new value.
	 * @param bool                 $dry_run   Only check, and say what would change.
	 * @param bool                 $confirmed The owner agreed to what needs asking.
	 * @return array{settings: array<int, array<string, mixed>>, notes: string[]}|WP_Error
	 */
	public static function update( array $values, bool $dry_run, bool $confirmed ) {
		$fields  = self::fields();
		$refused = array();
		$clean   = array();
		$ask     = array();

		foreach ( $values as $id => $value ) {
			$id    = (string) $id;
			$field = $fields[ $id ] ?? null;
			if ( ! $field ) {
				$refused[] = $id . ': ' . __( 'There is no setting with this ID. Find the right one with wpss/get-settings.', 'wp-sell-services' );
				continue;
			}
			if ( wp_json_encode( $value ) === wp_json_encode( $field['value'] ) ) {
				continue; // Already so; a masked key sent back stays as it is.
			}
			$checked = self::check( $value, $field );
			if ( is_wp_error( $checked ) ) {
				$refused[] = $id . ': ' . $checked->get_error_message();
				continue;
			}
			$clean[ $id ] = $checked;
			if ( $field['secret'] || $field['ask'] || in_array( $id, self::ASK, true ) || in_array( $field['section'], self::ASK_SECTIONS, true ) ) {
				$ask[] = $field['label'];
			}
		}

		$separators = array_intersect_key( $clean, array_flip( array( 'general.thousand_separator', 'general.decimal_separator' ) ) );
		if ( $separators && ( $clean['general.thousand_separator'] ?? $fields['general.thousand_separator']['value'] ) === ( $clean['general.decimal_separator'] ?? $fields['general.decimal_separator']['value'] ) ) {
			$refused[] = 'general.decimal_separator: ' . __( 'The two separators must differ.', 'wp-sell-services' );
		}

		if ( $refused ) {
			return new WP_Error( 'wpss_invalid_settings', __( 'Nothing was saved.', 'wp-sell-services' ) . ' ' . implode( ' ', $refused ), array( 'status' => 400 ) );
		}
		if ( $ask && ! $confirmed && ! $dry_run ) {
			/* translators: %s: setting names */
			return new WP_Error( 'wpss_confirm_required', sprintf( __( 'Nothing was saved. Ask the owner, then send confirm: true to change: %s.', 'wp-sell-services' ), implode( ', ', $ask ) ), array( 'status' => 400 ) );
		}

		$notes = $dry_run ? array() : self::save( $clean, $fields );
		if ( is_wp_error( $notes ) ) {
			return $notes;
		}

		$now     = $dry_run ? array() : self::fields();
		$changes = array();
		foreach ( $clean as $id => $value ) {
			$changes[] = array(
				'id'    => $id,
				'label' => $fields[ $id ]['label'],
				'where' => $fields[ $id ]['where'],
				'old'   => $fields[ $id ]['value'],
				'new'   => $now[ $id ]['value'] ?? ( $fields[ $id ]['secret'] ? self::MASK : $value ),
			);
		}

		return array(
			'settings' => $changes,
			'notes'    => $notes,
		);
	}

	/**
	 * Save checked values through each option's own save checks.
	 *
	 * @param array<string, mixed>                $clean  Setting id => value.
	 * @param array<string, array<string, mixed>> $fields All settings.
	 * @return string[]|WP_Error What the screen would have said.
	 */
	private static function save( array $clean, array $fields ) {
		$modules = array();
		$options = array();
		foreach ( $clean as $id => $value ) {
			if ( '' !== $fields[ $id ]['module'] ) {
				$modules[ $fields[ $id ]['module'] ] = $value;
			} else {
				$value = $fields[ $id ]['clean'] ? ( $fields[ $id ]['clean'] )( $value ) : $value;
				$options[ $fields[ $id ]['option'] ][ $fields[ $id ]['key'] ] = $fields[ $id ]['flag'] && is_bool( $value ) ? ( $value ? '1' : '' ) : $value;
			}
		}

		// First: this can still refuse, and then nothing else has been saved.
		$switched = $modules ? wpss_set_modules( $modules ) : true;
		if ( is_wp_error( $switched ) ) {
			return $switched;
		}

		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- only this save's messages.
		foreach ( $options as $option => $values ) {
			if ( array_key_exists( '', $values ) ) {
				update_option( $option, $values[''] );
				continue;
			}
			$stored = get_option( $option, array() );
			$post   = $values + ( 'wpss_tax' === $option ? array_filter( self::tax_form(), static fn( $v ): bool => null !== $v ) : ( is_array( $stored ) ? $stored : array() ) + ( wpss_settings_defaults()[ $option ] ?? array() ) );
			foreach ( $values as $key => $value ) {
				if ( 'wpss_tax' === $option && str_starts_with( $key, 'business_' ) ) {
					$post['business'][ substr( $key, 9 ) ] = $value;
				}
			}
			update_option( $option, $post );
		}

		$notes = array_map( static fn( array $e ): string => wp_strip_all_tags( (string) $e['message'] ), get_settings_errors() );
		foreach ( array_filter( array_column( array_intersect_key( $fields, $clean ), 'saved' ) ) as $saved ) {
			$notes[] = (string) $saved();
		}

		return array_values( array_unique( array_filter( $notes ) ) );
	}

	/**
	 * A new value in its own type, or why it is refused.
	 *
	 * @param mixed                $value New value.
	 * @param array<string, mixed> $field Setting.
	 * @return mixed|WP_Error
	 */
	private static function check( $value, array $field ) {
		$no = static fn( string $why ): WP_Error => new WP_Error( 'wpss_refused', $why );

		if ( '' !== $field['locked'] ) {
			return $no( $field['locked'] );
		}
		$schema = array( 'type' => $field['type'] );
		foreach ( array(
			'min' => 'minimum',
			'max' => 'maximum',
		) as $limit => $name ) {
			if ( null !== $field[ $limit ] && in_array( $field['type'], array( 'integer', 'number' ), true ) ) {
				$schema[ $name ] = (float) $field[ $limit ];
			}
		}
		$valid = rest_validate_value_from_schema( $value, $schema, $field['label'] );
		if ( is_wp_error( $valid ) ) {
			return $no( $valid->get_error_message() );
		}
		$value = self::typed( $value, $field['type'] );

		if ( $field['choices'] && array_diff( array_map( 'strval', (array) $value ), array_map( 'strval', array_keys( $field['choices'] ) ) ) ) {
			/* translators: %s: allowed values */
			return $no( sprintf( __( 'Choose from: %s.', 'wp-sell-services' ), implode( ', ', array_slice( array_keys( $field['choices'] ), 0, 40 ) ) ) );
		}
		if ( $field['secret'] && ( '' === $value || self::MASK === $value ) ) {
			return $no( __( 'Send the new key. A saved key can be replaced here but not removed.', 'wp-sell-services' ) );
		}
		$why = $field['check'] ? (string) ( $field['check'] )( $value ) : '';

		return '' === $why ? $value : $no( $why );
	}

	/**
	 * A stored or sent value in the setting's own type.
	 *
	 * @param mixed  $value Value.
	 * @param string $type  Type.
	 * @return mixed
	 */
	private static function typed( $value, string $type ) {
		switch ( $type ) {
			case 'boolean':
				return is_string( $value ) ? ! in_array( strtolower( $value ), array( '', '0', 'false' ), true ) : (bool) $value; // As rest_sanitize_boolean().
			case 'integer':
				return is_numeric( $value ) ? (int) $value : null;
			case 'number':
				return is_numeric( $value ) ? $value + 0 : null;
			case 'array':
				return array_values( (array) $value );
			case 'object':
				return (array) $value;
			default:
				return is_scalar( $value ) ? (string) $value : '';
		}
	}
}
