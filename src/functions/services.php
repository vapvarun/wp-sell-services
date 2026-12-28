<?php
/**
 * Services: lookup, packages, gallery, add-ons and the shared services grid renderer.
 *
 * Split out of src/functions.php, which had grown to 6,187 lines and 148
 * global functions in a single file. This is a positional move only - no
 * function was renamed, resignatured or changed, so every call site is
 * untouched. src/functions.php now just requires these files.
 *
 * @package WPSellServices
 * @since   1.5.1
 */

defined( 'ABSPATH' ) || exit;

/**
 * Get service by ID.
 *
 * @param int $service_id Service post ID.
 * @return \WPSellServices\Models\Service|null
 */
function wpss_get_service( int $service_id ): ?\WPSellServices\Models\Service {
	$post = get_post( $service_id );

	if ( ! $post || \WPSellServices\PostTypes\ServicePostType::POST_TYPE !== $post->post_type ) {
		return null;
	}

	return \WPSellServices\Models\Service::from_post( $post );
}

/**
 * Get a service's publish status (active / paused).
 *
 * Shared accessor for every service-status read. Resolves the canonical
 * _wpss_status meta written by the admin service metabox Status select
 * (values: 'active', 'paused').
 *
 * The three SEO integrations used to read '_wpss_service_status', which
 * nothing has ever written, so every "paused service should be noindexed"
 * rule silently evaluated false and paused services stayed indexed.
 *
 * @since 1.2.3
 *
 * @param int $service_id Service post ID.
 * @return string 'active' or 'paused'. Defaults to 'active' when unset, which
 *                matches how an unsaved service behaves everywhere else.
 */
function wpss_get_service_status( int $service_id ): string {
	$status = get_post_meta( $service_id, '_wpss_status', true );

	return is_string( $status ) && '' !== $status ? $status : 'active';
}

/**
 * Pause or resume a service: it stays published and listed, but takes no new orders.
 *
 * The one writer of _wpss_status for services. The vendor dashboard used to "pause" by
 * unpublishing, which dropped the listing, while the admin metabox wrote this meta, so
 * paused meant two things (Basecamp 10432412187).
 *
 * @since 1.9.2
 *
 * @param int  $service_id Service post ID.
 * @param bool $paused     True to pause, false to resume.
 * @return void
 */
function wpss_set_service_paused( int $service_id, bool $paused ): void {
	update_post_meta( $service_id, '_wpss_status', $paused ? 'paused' : 'active' );
}

/**
 * The kinds of service a vendor can list, and what each one needs.
 *
 * A type decides which wizard steps the vendor sees and whether buyers can pay
 * for a package straight away. `fixed` is every service listed before types
 * existed: a missing `_wpss_service_type` reads as fixed, so no migration runs.
 * `custom` is quote-first: the packages stay as a price guide, buyers message
 * the vendor or post a request, and the vendor answers with a proposal.
 *
 * Each entry: label, description (shown to the vendor), purchasable (false
 * refuses package checkout on every rail, through wpss_service_unavailable_reason()),
 * steps (wizard step keys, in order), addons (whether paid add-ons apply) and
 * delivery (whether the vendor works to a delivery time; missing reads as true).
 * Another plugin adds a type here without editing WP Sell Services.
 *
 * @since 2.0.0
 *
 * @return array<string, array{label:string, description:string, purchasable:bool, steps:string[], addons:bool, delivery?:bool}>
 */
function wpss_get_service_types(): array {
	$all = array( 'basic', 'pricing', 'gallery', 'requirements', 'extras', 'review' );

	$defaults = array(
		'fixed'   => array(
			'label'       => __( 'Fixed price', 'wp-sell-services' ),
			'description' => __( 'Buyers choose a package and pay before you start.', 'wp-sell-services' ),
			'purchasable' => true,
			'steps'       => $all,
			'addons'      => true,
			'delivery'    => true,
		),
		'custom'  => array(
			'label'       => __( 'Custom quote', 'wp-sell-services' ),
			'description' => __( 'Buyers message you or post a request, and you send them a price. Your packages show as a price guide.', 'wp-sell-services' ),
			'purchasable' => false,
			// Requirements and add-ons belong to a package purchase, which a quote never has.
			'steps'       => array_values( array_diff( $all, array( 'requirements' ) ) ),
			'addons'      => false,
			'delivery'    => true,
		),
		'digital' => array(
			'label'       => __( 'Digital product', 'wp-sell-services' ),
			'description' => __( 'Buyers pay and download your file at once: a template, a preset, an e-book.', 'wp-sell-services' ),
			'purchasable' => true,
			// The file replaces the brief, the add-ons and the delivery time: the order is delivered the moment it is paid.
			'steps'       => array( 'basic', 'pricing', 'gallery', 'file', 'extras', 'review' ),
			'addons'      => false,
			'delivery'    => false,
		),
	);

	/**
	 * Filter the service types vendors can choose from.
	 *
	 * @since 2.0.0
	 *
	 * @param array $types Type id => label, description, purchasable, steps (wizard step keys), addons, delivery (whether the vendor works to a delivery time).
	 */
	$types = (array) apply_filters( 'wpss_service_types', $defaults );

	// Fixed is the fallback every reader relies on, so a filter cannot remove it.
	return $types + array( 'fixed' => $defaults['fixed'] );
}

/**
 * A service's type id; 'fixed' when unset or no longer registered.
 *
 * @since 2.0.0
 *
 * @param int $service_id Service post ID.
 * @return string
 */
function wpss_get_service_type( int $service_id ): string {
	$type = (string) get_post_meta( $service_id, '_wpss_service_type', true );

	return '' !== $type && isset( wpss_get_service_types()[ $type ] ) ? $type : 'fixed';
}

/**
 * Whether a service's type has a wizard step or a feature flag (addons, delivery, purchasable).
 *
 * @since 2.0.0
 *
 * @param int    $service_id Service post ID.
 * @param string $feature    A step key, or addons|delivery|purchasable.
 * @return bool
 */
function wpss_service_type_supports( int $service_id, string $feature ): bool {
	$type = wpss_get_service_types()[ wpss_get_service_type( $service_id ) ];

	// A flag a type leaves out means yes, so a type another plugin adds behaves like fixed unless it says otherwise.
	if ( in_array( $feature, array( 'addons', 'delivery', 'purchasable' ), true ) ) {
		return (bool) ( $type[ $feature ] ?? true );
	}

	return in_array( $feature, (array) ( $type['steps'] ?? array() ), true );
}

/**
 * The one writer of _wpss_service_type. An unknown id is ignored.
 *
 * @since 2.0.0
 *
 * @param int    $service_id Service post ID.
 * @param string $type       Type id from wpss_get_service_types().
 * @return void
 */
function wpss_set_service_type( int $service_id, string $type ): void {
	if ( isset( wpss_get_service_types()[ $type ] ) ) {
		update_post_meta( $service_id, '_wpss_service_type', $type );
	}
}

/**
 * A meta_query clause selecting services of one type, for every listing query.
 *
 * Fixed also matches services with no type saved, which is every service from before 2.0.0.
 *
 * @since 2.0.0
 *
 * @param string $type Type id.
 * @return array<string, mixed> Empty for an unknown type, so the caller adds no clause.
 */
function wpss_service_type_meta_query( string $type ): array {
	if ( ! isset( wpss_get_service_types()[ $type ] ) ) {
		return array();
	}

	$clause = array(
		'key'   => '_wpss_service_type',
		'value' => $type,
	);

	return 'fixed' === $type
		? array(
			'relation' => 'OR',
			$clause,
			array(
				'key'     => '_wpss_service_type',
				'compare' => 'NOT EXISTS',
			),
		)
		: $clause;
}

/**
 * Get service URL.
 *
 * @param int $service_id Service ID.
 * @return string
 */
function wpss_get_service_url( int $service_id ): string {
	return get_permalink( $service_id ) ?: '';
}

/**
 * Get the Create Service URL.
 *
 * Returns the URL to the Dashboard create section where vendors can create new services.
 *
 * @since 1.1.0
 *
 * @return string Create service URL (dashboard with create section).
 */
function wpss_get_create_service_url(): string {
	$dashboard_url = wpss_get_page_url( 'dashboard' );
	if ( ! $dashboard_url ) {
		return '';
	}
	return wpss_append_dashboard_section( $dashboard_url, 'create' );
}

/**
 * Whether a person may see a service at all.
 *
 * Published services are public; an unpublished one (draft, pending, private,
 * rejected) is visible only to its author and site admins. The single rule for
 * every route that resolves a service by id - GET /services/{id} had it inline
 * and its /packages, /faqs, /addons, /reviews and review-summary siblings did
 * not, so they served unpublished listings to anyone (Basecamp 10336370426).
 *
 * @since 1.8.0
 *
 * @param int      $service_id Service post ID.
 * @param int|null $user_id    Viewer; null for the current user.
 * @return bool
 */
function wpss_can_view_service( int $service_id, ?int $user_id = null ): bool {
	$service = get_post( $service_id );

	if ( ! $service || 'wpss_service' !== $service->post_type ) {
		return false;
	}

	return 'publish' === $service->post_status || wpss_can_view_unpublished_service( $service_id, $user_id );
}

/**
 * Whether a person may see a service that is not public yet (draft, pending, rejected).
 *
 * Its author and site admins only. Shared by wpss_can_view_service() and the moderation
 * guard that lets the author and the reviewer open a held service's permalink.
 *
 * @since 1.9.2
 *
 * @param int      $service_id Service post ID.
 * @param int|null $user_id    Viewer; null for the current user.
 * @return bool
 */
function wpss_can_view_unpublished_service( int $service_id, ?int $user_id = null ): bool {
	$user_id = null === $user_id ? get_current_user_id() : $user_id;
	$service = $service_id > 0 ? get_post( $service_id ) : null;

	return $user_id > 0 && $service instanceof \WP_Post && ( (int) $service->post_author === $user_id || user_can( $user_id, 'manage_options' ) );
}

/**
 * The limits that govern how much a vendor can put on one service.
 *
 * Single source of truth. These used to live inside ServiceWizard, which meant
 * they reached the web wizard as a template var and reached nothing else - an
 * app building a create-service screen had no way to learn max_gallery before
 * the server rejected the eighth image. Defining them here lets the wizard and
 * the REST route read the same array instead of drifting apart, which is the
 * failure this codebase keeps paying for.
 *
 * Free ships conservative numbers; Pro raises them through the filters below.
 * -1 means unlimited.
 *
 * @since 1.7.1
 *
 * @return array<string,int> Limit key => maximum, or -1 for unlimited.
 */
function wpss_get_service_limits(): array {
	return array(
		/**
		 * Max pricing packages (tiers).
		 *
		 * Free: 3 (Basic, Standard, Premium)
		 * Pro: 3 (same, but more flexibility)
		 *
		 * @param int $max Maximum packages.
		 */
		'max_packages'     => apply_filters( 'wpss_service_max_packages', 3 ),

		/**
		 * Max gallery images (additional, not including main).
		 *
		 * Free: 4
		 * Pro: Unlimited (-1)
		 *
		 * @param int $max Maximum gallery images. -1 for unlimited.
		 */
		'max_gallery'      => apply_filters( 'wpss_service_max_gallery', 4 ),

		/**
		 * Max video URLs.
		 *
		 * Free: 1
		 * Pro: 1 (not raised — Pro lifts gallery, extras, FAQ and requirements only)
		 *
		 * @param int $max Maximum videos.
		 */
		'max_videos'       => apply_filters( 'wpss_service_max_videos', 1 ),

		/**
		 * Max service extras (add-ons).
		 *
		 * Free: 3
		 * Pro: Unlimited (-1)
		 *
		 * @param int $max Maximum extras. -1 for unlimited.
		 */
		'max_extras'       => apply_filters( 'wpss_service_max_extras', 3 ),

		/**
		 * Max FAQs.
		 *
		 * Free: 5
		 * Pro: Unlimited (-1)
		 *
		 * @param int $max Maximum FAQs. -1 for unlimited.
		 */
		'max_faq'          => apply_filters( 'wpss_service_max_faq', 5 ),

		/**
		 * Max buyer requirements.
		 *
		 * Free: 5
		 * Pro: Unlimited (-1)
		 *
		 * @param int $max Maximum requirements. -1 for unlimited.
		 */
		'max_requirements' => apply_filters( 'wpss_service_max_requirements', 5 ),

		/**
		 * Max service tags.
		 *
		 * The save paths already cut the list to this many; it lives here so
		 * the wizard can warn the vendor before their extra tags are dropped,
		 * and so a site can raise the cap like any other limit.
		 *
		 * @since 1.7.2
		 *
		 * @param int $max Maximum tags.
		 */
		'max_tags'         => apply_filters( 'wpss_service_max_tags', 5 ),
	);
}

/**
 * The numeric floors a service must clear to go live.
 *
 * Exists so the wizard's client-side checklist and the server-side validator
 * cannot hold different numbers. The validator below reads these, and
 * ServiceWizard hands the same array to the browser - #10304336130 was filed
 * because the 120-character floor was written out as a literal in four places.
 *
 * @since 1.7.1
 *
 * @return array{title_length:int,description_length:int,min_price:float}
 */
function wpss_service_publish_thresholds(): array {
	return array(
		'title_length'       => 10,
		'description_length' => 120,
		'min_price'          => (float) apply_filters( 'wpss_min_service_price', 5 ),
	);
}

/**
 * The rules a service must satisfy before buyers can see it.
 *
 * The one place those rules live. The frontend wizard enforced six of them
 * server-side while the admin metabox enforced none, so a site owner could
 * publish straight from wp-admin what the wizard refused from the vendor
 * dashboard: no category, no main image, no delivery time, and a price under
 * the minimum. Verified on a live install - a $2.00 service with no category
 * and no image published and appeared on /services/, auto-approved, because
 * admin-created services bypass moderation too. See Basecamp 10289819803.
 *
 * Callers pass what they have; a key that is absent is not checked, so a
 * partial save path can validate the subset it owns.
 *
 * @since 1.7.1
 *
 * @param array<string,mixed> $service {
 *     The service fields to check.
 *
 *     @type string                         $title        Service title.
 *     @type array<int,int>                 $category_ids Assigned category term ids.
 *     @type string                         $description  Service description.
 *     @type array<int,array<string,mixed>> $packages     Package rows with price + delivery_days.
 *     @type int                            $thumbnail_id Main image attachment id.
 *     @type array|null                     $product_file A digital product's current file; null when none is uploaded.
 *     @type string                         $service_type The service type; a type without delivery (digital) needs no delivery time.
 * }
 * @return string[] User-facing error sentences; empty when the service may go live.
 */
function wpss_validate_service_publishable( array $service ): array {
	$errors = array();
	$types  = wpss_get_service_types();
	// A digital product has no delivery time: the wizard hides the field (Basecamp 10551449503).
	$needs_delivery = false !== ( $types[ (string) ( $service['service_type'] ?? '' ) ]['delivery'] ?? true );

	$thresholds = wpss_service_publish_thresholds();

	if ( array_key_exists( 'title', $service ) ) {
		$title = trim( (string) $service['title'] );
		if ( '' === $title ) {
			$errors[] = __( 'Please enter a service title.', 'wp-sell-services' );
		} elseif ( mb_strlen( $title ) < $thresholds['title_length'] ) {
			$errors[] = sprintf(
				/* translators: %d: minimum number of characters. */
				__( 'Please enter at least %d characters for the service title.', 'wp-sell-services' ),
				$thresholds['title_length']
			);
		}
	}

	if ( array_key_exists( 'category_ids', $service ) && empty( $service['category_ids'] ) ) {
		$errors[] = __( 'Please select a category.', 'wp-sell-services' );
	}

	if ( array_key_exists( 'description', $service ) ) {
		$description = trim( wp_strip_all_tags( (string) $service['description'] ) );
		if ( mb_strlen( $description ) < $thresholds['description_length'] ) {
			$errors[] = sprintf(
				/* translators: %d: minimum number of characters. */
				__( 'Description must be at least %d characters.', 'wp-sell-services' ),
				$thresholds['description_length']
			);
		}
	}

	if ( array_key_exists( 'packages', $service ) ) {
		$packages = array_filter(
			(array) $service['packages'],
			static function ( $package ) {
				if ( ! is_array( $package ) ) {
					return false;
				}

				// A tier the vendor switched off is not part of the offer, so it
				// must not be validated. The wizard keeps placeholder objects for
				// Standard and Premium with their names already filled in and
				// their prices empty; without this guard the placeholder passed
				// the name test below, then won "cheapest" at price 0 and had its
				// own empty fields reported against Basic - which is why a
				// Basic-only service could not be published at all.
				//
				// Checked with array_key_exists so callers that never send the
				// key (the admin metabox) keep their previous behaviour.
				if ( array_key_exists( 'enabled', $package ) && ! $package['enabled'] ) {
					return false;
				}

				return ! empty( $package['name'] ) || ! empty( $package['price'] );
			}
		);

		if ( empty( $packages ) ) {
			$errors[] = __( 'Please add at least one package.', 'wp-sell-services' );
		} else {
			// The cheapest package is the price buyers see on the card, so it is
			// the one the floor applies to - and it is the wizard's Basic tier by
			// construction.
			$min_price = $thresholds['min_price'];
			$cheapest  = null;
			$cheap_key = '';

			/*
			 * The wizard keys packages by tier ('basic', 'standard'), REST
			 * and the metabox key them numerically. Naming a tier "the 1
			 * package" helps nobody, so '' then and the caller words it.
			 */
			$label_of = static function ( $key, array $package ): string {
				$name = trim( (string) ( $package['name'] ?? '' ) );

				return '' !== $name ? $name : ( is_numeric( $key ) ? '' : ucfirst( (string) $key ) );
			};

			foreach ( $packages as $key => $package ) {
				if ( null === $cheapest || wpss_amount_to_minor_units( (float) ( $package['price'] ?? 0 ) ) < wpss_amount_to_minor_units( (float) ( $cheapest['price'] ?? 0 ) ) ) {
					$cheapest  = $package;
					$cheap_key = $key;
				}
			}

			if ( wpss_amount_to_minor_units( (float) ( $cheapest['price'] ?? 0 ) ) < wpss_amount_to_minor_units( (float) $min_price ) ) {
				$cheap_label = $label_of( $cheap_key, $cheapest );
				$errors[]    = '' !== $cheap_label
					? sprintf(
						/* translators: 1: package name (e.g. Standard), 2: formatted minimum price (e.g. $5.00). */
						__( 'The price of the %1$s package must be at least %2$s.', 'wp-sell-services' ),
						$cheap_label,
						wpss_format_price( $min_price )
					)
					: sprintf(
						/* translators: %s: formatted minimum price (e.g. $5.00). */
						__( 'The package price must be at least %s.', 'wp-sell-services' ),
						wpss_format_price( $min_price )
					);
			}

			/*
			 * Every enabled tier, not only the cheapest one.
			 *
			 * The delivery and name checks used to run against $cheapest alone,
			 * so an enabled Standard or Premium with a price but no delivery
			 * time - or no name - published without complaint, and the buyer was
			 * shown a purchasable tier with no date on it. The price floor stays
			 * on the cheapest deliberately: that is the lowest a buyer can pay,
			 * so checking the minimum covers every tier at once (Basecamp
			 * 10320551446).
			 */
			$position = 0;

			foreach ( $packages as $key => $package ) {
				++$position;
				$name = trim( (string) ( $package['name'] ?? '' ) );

				$label = $label_of( $key, $package );

				if ( '' === $name ) {
					$errors[] = '' !== $label
						? sprintf(
							/* translators: %s: package tier name (e.g. Standard). */
							__( 'Please name the %s package.', 'wp-sell-services' ),
							$label
						)
						: sprintf(
							/* translators: %d: position of the package in the list, starting at 1. */
							__( 'Please name package %d.', 'wp-sell-services' ),
							$position
						);
				}

				if ( $needs_delivery && empty( $package['delivery_days'] ) ) {
					$errors[] = '' !== $label
						? sprintf(
							/* translators: %s: package name or tier (e.g. Standard). */
							__( 'Please set a delivery time for the %s package.', 'wp-sell-services' ),
							$label
						)
						: sprintf(
							/* translators: %d: position of the package in the list, starting at 1. */
							__( 'Please set a delivery time for package %d.', 'wp-sell-services' ),
							$position
						);
				}

				// Express is optional, but once priced it must be a real, faster
				// time - otherwise the buyer pays extra for nothing.
				if ( (float) ( $package['express_price'] ?? 0 ) > 0 && null === wpss_get_package_express( wpss_sanitize_package_express( $package ) + array( 'delivery_days' => (int) ( $package['delivery_days'] ?? 0 ) ) ) ) {
					$errors[] = '' !== $label
						? sprintf(
							/* translators: %s: package name or tier (e.g. Standard). */
							__( 'Express delivery on the %s package must be faster than its delivery time.', 'wp-sell-services' ),
							$label
						)
						: sprintf(
							/* translators: %d: position of the package in the list, starting at 1. */
							__( 'Express delivery on package %d must be faster than its delivery time.', 'wp-sell-services' ),
							$position
						);
				}
			}
		}
	}

	if ( array_key_exists( 'thumbnail_id', $service ) && empty( $service['thumbnail_id'] ) ) {
		$errors[] = __( 'Please upload a main image.', 'wp-sell-services' );
	}

	if ( array_key_exists( 'product_file', $service ) && empty( $service['product_file'] ) ) {
		$errors[] = __( 'Please upload the file buyers download.', 'wp-sell-services' );
	}

	/**
	 * Filter the reasons a service may not go live.
	 *
	 * @since 1.7.1
	 *
	 * @param string[]            $errors  Error sentences.
	 * @param array<string,mixed> $service The validated input.
	 */
	return apply_filters( 'wpss_service_publish_errors', $errors, $service );
}

/**
 * Move a newly written service to the status it was meant to have.
 *
 * Every creator must insert the post as a draft, write its packages, gallery,
 * terms and thumbnail, and only then call this. Inserting straight as
 * 'publish' ran the publish rules (ServiceMetabox::enforce_publish_rules) on a
 * post with no meta yet, which demoted it to draft, and nothing published it
 * again - the wizard said "published" while the service stayed a draft
 * (Basecamp 10350940481, 10350889943).
 *
 * @since 1.8.0
 *
 * @param int    $service_id Service post ID.
 * @param string $status     Intended status: publish, pending or draft.
 * @return string The status the service actually has afterwards.
 */
function wpss_settle_service_status( int $service_id, string $status ): string {
	if ( get_post_status( $service_id ) !== $status ) {
		wp_update_post(
			array(
				'ID'          => $service_id,
				'post_status' => $status,
			)
		);
		clean_post_cache( $service_id );
	}

	return (string) get_post_status( $service_id );
}

/**
 * What stands between a saved service and going live, read from the post.
 *
 * The same check as {@see wpss_validate_service_publishable()} for a service
 * that already exists, so every "make it live" path - the editor, moderation
 * approval, REST - asks one question and gets one answer.
 *
 * @since 1.8.0
 *
 * @param int $service_id Service post ID.
 * @return string[] User-facing error sentences; empty when the service may go live.
 */
function wpss_get_service_publish_errors( int $service_id ): array {
	$post = get_post( $service_id );

	if ( ! $post ) {
		return array( __( 'Service not found.', 'wp-sell-services' ) );
	}

	return wpss_validate_service_publishable(
		array(
			'title'        => $post->post_title,
			'category_ids' => wp_get_post_terms( $post->ID, 'wpss_service_category', array( 'fields' => 'ids' ) ),
			'description'  => $post->post_content,
			'packages'     => (array) get_post_meta( $post->ID, '_wpss_packages', true ),
			'thumbnail_id' => get_post_thumbnail_id( $post->ID ),
			'service_type' => wpss_get_service_type( $post->ID ),
		) + ( wpss_service_type_supports( $post->ID, 'file' ) ? array( 'product_file' => wpss_get_product_file( $post->ID ) ) : array() )
	);
}

/**
 * Why a vendor may not make this service count against their limit, or ''.
 *
 * The one answer for every door that takes a service live: the wizard, REST
 * and the dashboard Publish toggle (which is REST). A published or pending
 * service already counts, so only a new service or a draft is held to the
 * limit; the site owner is not bound by it. Pro's plan limits ride the same
 * `wpss_vendor_can_create_service` filter.
 *
 * @since 1.9.1
 *
 * @param int $service_id Service post ID, or 0 for a service not yet created.
 * @param int $user_id    The member saving; a site owner is never limited. A new service is judged against this member, an existing one against its author.
 * @return string User-facing sentence; empty when the service may count.
 */
function wpss_service_limit_error( int $service_id, int $user_id ): string {
	// The site owner may knowingly publish past a vendor's limit (the control rung).
	if ( wpss_member_bypasses_limits( $user_id ) ) {
		return '';
	}

	if ( $service_id ) {
		$existing = get_post( $service_id );
		// Already counted toward the limit (the same statuses the count uses), so no new slot is taken.
		if ( ! $existing || in_array( $existing->post_status, wpss_get_limit_counted_statuses(), true ) ) {
			return '';
		}

		// The slot is the seller's: anyone else saving it is judged against the seller's limit.
		$user_id = (int) $existing->post_author;

		if ( wpss_member_bypasses_limits( $user_id ) ) {
			return '';
		}
	}

	/** This filter is documented in src/API/ServicesController.php */
	if ( apply_filters( 'wpss_vendor_can_create_service', true, $user_id ) ) {
		return '';
	}

	/** This filter is documented in src/API/ServicesController.php */
	$message = apply_filters(
		'wpss_service_limit_error_message',
		__( 'You have reached the maximum number of services allowed. Please remove an existing service before creating a new one.', 'wp-sell-services' )
	);

	return wp_strip_all_tags( (string) $message );
}

/**
 * Truncate a service's lists to wpss_get_service_limits().
 *
 * The one enforcer for every save path (wizard, REST, admin metabox,
 * ServiceManager). Pass whichever of the keyed lists the caller has; each is
 * cut to its cap and reported back so the caller can tell the user.
 *
 * @since 1.7.1
 *
 * @param array<string,mixed> $meta Any of packages, gallery, extras, faqs, requirements => list.
 * @return array{meta: array<string,mixed>, truncated: array<string,string>} The capped lists and, per cut key, a user-facing sentence.
 */
function wpss_enforce_service_limits( array $meta ): array {
	$limits = wpss_get_service_limits();
	$rules  = array(
		'packages'     => array( 'max_packages', __( 'packages', 'wp-sell-services' ) ),
		'gallery'      => array( 'max_gallery', __( 'additional gallery images', 'wp-sell-services' ) ),
		'extras'       => array( 'max_extras', __( 'extras', 'wp-sell-services' ) ),
		'faqs'         => array( 'max_faq', __( 'FAQs', 'wp-sell-services' ) ),
		'requirements' => array( 'max_requirements', __( 'requirements', 'wp-sell-services' ) ),
		// The wizard enforces the tag cap and REST did not, so the same service
		// could carry more tags depending on which surface created it.
		'tags'         => array( 'max_tags', __( 'tags', 'wp-sell-services' ) ),
	);

	$truncated = array();

	/*
	 * The gallery is keyed on the attachment id wherever it is rendered - most
	 * sharply in the wizard, whose x-for keys on image.id, where a repeated id
	 * breaks Alpine's reconciliation outright. A duplicate saved through REST
	 * therefore did not show up until the vendor next opened their own service
	 * to edit it, and then broke that screen. Collapse repeats at the single
	 * point every save path passes through, before the cap is applied, so the
	 * cap counts distinct images.
	 */
	if ( ! empty( $meta['gallery'] ) && is_array( $meta['gallery'] ) ) {
		$unique_gallery = array_values( array_unique( array_map( 'absint', $meta['gallery'] ) ) );

		if ( count( $unique_gallery ) !== count( $meta['gallery'] ) ) {
			$truncated['gallery_duplicates'] = __( 'The same image was listed more than once; the repeats were not saved.', 'wp-sell-services' );
		}

		$meta['gallery'] = $unique_gallery;
	}

	foreach ( $rules as $key => [ $limit_key, $label ] ) {
		$max = (int) ( $limits[ $limit_key ] ?? -1 );
		// Every save path stores the main image as the first gallery entry and
		// max_gallery counts the additional ones, so the list may hold one more.
		$cap = 'gallery' === $key ? $max + 1 : $max;

		if ( $max < 0 || empty( $meta[ $key ] ) || ! is_array( $meta[ $key ] ) || count( $meta[ $key ] ) <= $cap ) {
			continue;
		}

		$meta[ $key ]      = array_slice( $meta[ $key ], 0, $cap, true );
		$truncated[ $key ] = sprintf(
			/* translators: 1: maximum count, 2: list name (packages, gallery images, extras, FAQs, requirements) */
			__( 'A service can have at most %1$d %2$s; the extra entries were not saved.', 'wp-sell-services' ),
			$max,
			$label
		);
	}

	return array(
		'meta'      => $meta,
		'truncated' => $truncated,
	);
}

/**
 * Set or clear a service's Featured flag.
 *
 * The one writer: the service metabox and the list table's bulk action both come here, so the
 * `wpss_service_is_featured` filter sees every change. The caller checks wpss_user_can_feature_service().
 *
 * @since 1.9.0
 *
 * @param int  $service_id Service post ID.
 * @param bool $featured   Whether the service should be featured.
 * @return void
 */
function wpss_set_service_featured( int $service_id, bool $featured ): void {
	/**
	 * Filter whether a service is featured as it saves.
	 *
	 * The owner's choice is the default. A site can force the flag from its own rule - a vendor tier, a
	 * paid placement, a campaign window - without having to intercept save_post.
	 *
	 * @since 1.7.1
	 *
	 * @param bool $featured   Whether the service should be featured.
	 * @param int  $service_id Service post ID.
	 */
	$featured = (bool) apply_filters( 'wpss_service_is_featured', $featured, $service_id );

	if ( $featured ) {
		update_post_meta( $service_id, '_wpss_featured', 1 );
		return;
	}

	// Deleted rather than stored as 0: both readers compare the value to '1', and a row for every
	// service anyone ever unticked is meta nobody reads.
	delete_post_meta( $service_id, '_wpss_featured' );
}

/**
 * Whether the current user may set a service's Featured flag.
 *
 * Featured is marketplace curation, not service authoring: `_wpss_featured` is
 * what the Featured Services block and `[wpss_featured_services]` select on, so
 * it decides who appears in the promoted slot on the marketplace's front page.
 * `edit_post` is therefore the wrong gate - every vendor holds it on their own
 * service, which would let any vendor promote themselves above everyone else.
 * The owner's capability is the default; a site running paid placement or a
 * vendor tier lowers it through the filter rather than by editing the metabox.
 *
 * @since 1.7.1
 *
 * @param int $service_id Service post ID.
 * @return bool
 */
function wpss_user_can_feature_service( int $service_id = 0 ): bool {
	$can = current_user_can( 'manage_options' );

	/**
	 * Filter who may mark a service as Featured.
	 *
	 * @since 1.7.1
	 *
	 * @param bool $can        Whether the current user may set the flag.
	 * @param int  $service_id Service post ID.
	 */
	return (bool) apply_filters( 'wpss_user_can_feature_service', $can, $service_id );
}

/**
 * Why a service cannot be bought right now, or '' when it can.
 *
 * The ONE place either rail asks "is this still purchasable". The standalone
 * cart reads it through wpss_get_user_cart(); the WooCommerce cart reads it
 * through the Pro adapter's cart re-check. Two copies of this rule is how the
 * two rails drift, and the drift already happened once: the standalone cart was
 * fixed on 2026-09-23 and WooCommerce - the rail most sites actually run - kept
 * selling unpublished services for another afternoon, because "the cart" meant
 * a different thing there and nobody asked the question twice.
 *
 * @since 1.7.2
 *
 * @param  int $service_id Service post ID.
 * @return string Empty when purchasable; otherwise a sentence for the buyer.
 */
function wpss_service_unavailable_reason( int $service_id ): string {
	$service = $service_id ? get_post( $service_id ) : null;

	if ( ! $service || 'wpss_service' !== $service->post_type ) {
		return __( 'This service is no longer offered.', 'wp-sell-services' );
	}

	if ( 'publish' !== $service->post_status ) {
		return __( 'This service is not currently available.', 'wp-sell-services' );
	}

	// Paused: still listed, not sold. The cart, the Woo rail and the order
	// provider all ask here; only the standalone pricer checked it before
	// (Basecamp 10375174747). Same words as CheckoutIntentService's refusal.
	if ( 'paused' === wpss_get_service_status( $service_id ) ) {
		return __( 'This service is not taking new orders right now.', 'wp-sell-services' );
	}

	// A quote-first type: the vendor prices the job in a proposal, so no package is sold.
	if ( ! wpss_service_type_supports( $service_id, 'purchasable' ) ) {
		return __( 'This service is priced by quote. Message the seller or post a request to get a price.', 'wp-sell-services' );
	}

	// A digital product sells its file; until one is uploaded there is nothing to deliver.
	if ( wpss_service_type_supports( $service_id, 'file' ) && ! wpss_get_product_file( $service_id ) ) {
		return __( 'This product has no file to download yet.', 'wp-sell-services' );
	}

	$seller_reason = wpss_seller_unavailable_reason( (int) $service->post_author );

	if ( '' !== $seller_reason ) {
		return $seller_reason;
	}

	/**
	 * Let an integration refuse a service for its own reason.
	 *
	 * @since 1.7.2
	 *
	 * @param string $reason     Empty when purchasable.
	 * @param int    $service_id Service post ID.
	 */
	return (string) apply_filters( 'wpss_service_unavailable_reason', '', $service_id );
}

/**
 * Whether a published service is off the market: paused, or its seller is suspended, banned or blocked.
 *
 * The one rule the service page's buy button, its robots meta, every SEO plugin and every sitemap read, so a
 * service the owner took down is neither sold nor indexed from a direct link (Basecamp 10617827161). A seller
 * on vacation is not off the market: the page stays indexed and its own branch blocks buying (10618431983).
 *
 * @since 2.1.0
 *
 * @param int $service_id Service post ID.
 * @return bool
 */
function wpss_service_is_off_market( int $service_id ): bool {
	static $unlisted = null; // shortcut: one seller read per request, since sitemaps ask per post; a status change mid-request is not seen.

	if ( 'paused' === wpss_get_service_status( $service_id ) ) {
		return true;
	}

	$unlisted ??= wpss_get_unlisted_seller_ids( false );

	return in_array( (int) get_post_field( 'post_author', $service_id ), $unlisted, true );
}

/**
 * Why a seller cannot take a new order right now, or '' when they can.
 *
 * The seller half of wpss_service_unavailable_reason(), for a cart whose product
 * is the service itself (an EDD service download with no linked service post).
 *
 * @since 1.9.2
 *
 * @param int $seller_id Seller's user ID.
 * @return string Empty when they can sell; otherwise a sentence for the buyer.
 */
function wpss_seller_unavailable_reason( int $seller_id ): string {
	// Seller away: the service page says so and disables its button, but a
	// line already in the cart, a saved checkout link or a REST call still
	// sold it (Basecamp 10379595852).
	$seller = \WPSellServices\Models\VendorProfile::get_by_user_id( $seller_id );

	if ( $seller && $seller->is_on_vacation() ) {
		return __( 'This vendor is away and not taking new orders right now.', 'wp-sell-services' );
	}

	// Seller suspended, rejected or banned by an owner: the live service stays
	// out of listings and cannot be bought from a saved link or a REST call.
	if ( in_array( $seller_id, wpss_get_unlisted_seller_ids(), true ) ) {
		return __( 'This vendor is not taking new orders right now.', 'wp-sell-services' );
	}

	return '';
}

/**
 * A service's rating: the average and count of its approved reviews.
 *
 * The one read for the service page header, the reviews block, checkout and
 * the service card. They used to read three ways - stored meta in the header,
 * a live query in the reviews block, a repository summary at checkout - and
 * showed "4.8 (4)" above "4.7 / 3 reviews" once the stored figure went stale
 * (Basecamp 10337201764). It stays a stored number because the "top rated"
 * sort and every card in a grid need it without a query each.
 *
 * @since 1.8.0
 *
 * @param int $service_id Service ID.
 * @return array{average: float, count: int} Average to one decimal, and count.
 */
function wpss_get_service_rating( int $service_id ): array {
	$count = (int) get_post_meta( $service_id, '_wpss_rating_count', true );

	return array(
		'average' => $count > 0 ? round( (float) get_post_meta( $service_id, '_wpss_rating_average', true ), 1 ) : 0.0, // not-money: a star rating
		'count'   => $count,
	);
}

/**
 * Recount a service's rating from its approved reviews.
 *
 * The only writer of the stored rating; every review create, moderation and
 * delete calls it.
 *
 * @since 1.8.0
 *
 * @param int $service_id Service ID.
 * @return array{average: float, count: int} The stored rating.
 */
function wpss_recount_service_rating( int $service_id ): array {
	$stats = ( new \WPSellServices\Database\Repositories\ReviewRepository() )->rating_stats( 'service_id', $service_id );
	$count = $stats['count'];

	update_post_meta( $service_id, '_wpss_rating_average', $count > 0 ? round( $stats['average'], 2 ) : 0 ); // not-money: a star rating
	update_post_meta( $service_id, '_wpss_rating_count', $count );
	update_post_meta( $service_id, '_wpss_review_count', $count );

	return wpss_get_service_rating( $service_id );
}

/**
 * Recount a service's completed orders into _wpss_order_count.
 *
 * The stored count feeds the admin list, the editor stats, the service page,
 * schema markup and the "most orders" sort, but its only writer
 * (ServiceManager::increment_order_count()) was never called, so every real
 * sale read 0 (Basecamp 10337190248). It is now recounted from the orders
 * table whenever one of the service's orders changes status - the count
 * stays a stored number because the popularity sort needs one.
 *
 * @since 1.8.0
 *
 * @param int $service_id Service ID.
 * @return int The count.
 */
function wpss_sync_service_order_count( int $service_id ): int {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$count = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}wpss_orders WHERE service_id = %d AND status = 'completed' AND COALESCE( platform, '' ) NOT IN ( 'tip', 'extension', 'milestone' )",
			$service_id
		)
	);

	update_post_meta( $service_id, '_wpss_order_count', $count );

	return $count;
}

add_action(
	'wpss_order_status_changed',
	static function ( $order_id ) {
		$order = wpss_get_order( (int) $order_id );

		if ( $order && (int) $order->service_id > 0 ) {
			wpss_sync_service_order_count( (int) $order->service_id );
		}

		// The vendor's stored order counters feed the profile, directory, admin and REST; only the
		// 12-hour sweep refreshed them, so a sale read 0 until then (Basecamp 10431939228).
		if ( $order && (int) $order->vendor_id > 0 ) {
			( new \WPSellServices\Services\VendorService() )->update_stats( (int) $order->vendor_id );
		}

		// A seller's level follows completed orders now, not a week later.
		if ( $order && 'completed' === $order->status && (int) $order->vendor_id > 0 ) {
			( new \WPSellServices\Services\SellerLevelService() )->recalculate( (int) $order->vendor_id );
		}
	},
	30
);

// A new order counts toward "orders placed" straight away, on every rail.
add_action(
	'wpss_order_created',
	static function ( $order_id ) {
		$order = wpss_get_order( (int) $order_id );

		if ( $order && (int) $order->vendor_id > 0 ) {
			( new \WPSellServices\Services\VendorService() )->update_stats( (int) $order->vendor_id );
		}
	},
	30
);

// ...and follows the rating as soon as a review lands.
add_action(
	'wpss_review_created',
	static function ( $review_id, $order_id ) {
		$order = wpss_get_order( (int) $order_id );

		if ( $order && (int) $order->vendor_id > 0 ) {
			( new \WPSellServices\Services\SellerLevelService() )->recalculate( (int) $order->vendor_id );
		}
	},
	30,
	2
);

/**
 * Why a service may not be permanently deleted, or an empty string.
 *
 * Deleting a service for good cascades into every order, delivery, dispute,
 * message and review placed against it (DataCascadeHandler), so a seller could
 * erase a buyer's purchase history and a dispute with one call. Only an admin
 * may do that; everyone else can trash the service, which keeps the order
 * history readable and the service restorable.
 *
 * @since 1.9.1
 *
 * @param int $service_id Service post ID.
 * @return string
 */
function wpss_service_delete_refusal( int $service_id ): string {
	// An operator at the command line (no member logged in) decides for themselves.
	if ( current_user_can( 'manage_options' ) || ( ! is_user_logged_in() && defined( 'WP_CLI' ) && WP_CLI ) ) {
		return '';
	}

	if ( ( new \WPSellServices\Database\Repositories\OrderRepository() )->count( array( 'service_id' => $service_id ) ) > 0 ) {
		return __( 'This service has orders, so it can only be moved to the trash. Its order history stays on the site.', 'wp-sell-services' );
	}

	return '';
}

/**
 * Stop a permanent delete of a service that has orders, on every door.
 *
 * `pre_delete_post` is core's one seam: REST, wp-admin, bulk delete and
 * wp_delete_post() all pass through it. A member closing their account trashes
 * their listings and never reaches it.
 *
 * @since 1.9.1
 *
 * @param mixed    $check Short-circuit value; non-null stops the delete.
 * @param \WP_Post $post  The post.
 * @return mixed False to refuse, otherwise $check unchanged.
 */
function wpss_guard_service_with_orders( $check, $post ) {
	if ( null !== $check || ! $post instanceof \WP_Post || 'wpss_service' !== $post->post_type ) {
		return $check;
	}

	return '' === wpss_service_delete_refusal( (int) $post->ID ) ? $check : false;
}

add_filter( 'pre_delete_post', 'wpss_guard_service_with_orders', 10, 2 );


/**
 * Whether the current member may put an attachment in a service gallery.
 *
 * The one ownership rule for every door that accepts media ids (wizard, REST):
 * the attachment must exist and be an image, and be the member's own upload or
 * attached to a service they may edit; admins may use any.
 *
 * @since 1.9.1
 *
 * @param int $attachment_id Attachment ID to verify.
 * @return bool True if the current member can use this attachment.
 */
function wpss_user_can_use_attachment( int $attachment_id ): bool {
	if ( $attachment_id <= 0 ) {
		return false;
	}

	$attachment = get_post( $attachment_id );

	// Attachment must exist and be an attachment post type.
	if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
		return false;
	}

	// Only allow image attachments in the gallery.
	if ( ! wp_attachment_is_image( $attachment_id ) ) {
		return false;
	}

	// Admins can use any attachment.
	if ( current_user_can( 'manage_options' ) ) {
		return true;
	}

	// The member's own upload.
	if ( get_current_user_id() === (int) $attachment->post_author ) {
		return true;
	}

	// Attached to a service the member may edit (e.g. images imported with another author).
	// Nothing broader: every seller can upload_files, so that alone would let them show another member's images.
	return $attachment->post_parent > 0 && wpss_user_can_edit_service( get_post( $attachment->post_parent ), get_current_user_id() );
}

/**
 * The service's main image: the explicit choice, else the first usable image.
 *
 * @since 1.9.1
 *
 * @param int              $explicit    Requested main attachment ID (0 for none).
 * @param array<int,mixed> $gallery_ids Gallery attachment IDs.
 * @return int Attachment ID, 0 when none is usable.
 */
function wpss_pick_service_main_image( int $explicit, array $gallery_ids ): int {
	foreach ( array_merge( array( $explicit ), $gallery_ids ) as $id ) {
		$id = absint( $id );

		if ( $id && wpss_user_can_use_attachment( $id ) ) {
			return $id;
		}
	}

	return 0;
}

/**
 * Save a service's gallery and main image: the one writer for every door.
 *
 * Keeps only attachments the member may use, writes the structured
 * `_wpss_gallery` shape the readers expect, keeps the stored video unless one
 * is passed, and sets the main image (the featured image a publish needs) so a
 * service made through REST is not left without one.
 *
 * @since 1.9.1
 *
 * @param int              $service_id    Service post ID.
 * @param array<int,mixed> $image_ids     Gallery attachment IDs (already capped).
 * @param int              $explicit_main Requested main attachment ID, 0 for automatic.
 * @param string|null      $video         Video URL, null to keep the stored one.
 * @return int The main image ID that was set, 0 when none.
 */
function wpss_save_service_gallery( int $service_id, array $image_ids, int $explicit_main = 0, ?string $video = null ): int {
	$usable = array();

	foreach ( $image_ids as $id ) {
		$id = absint( $id );

		if ( $id && ! in_array( $id, $usable, true ) && wpss_user_can_use_attachment( $id ) ) {
			$usable[] = $id;
		}
	}

	// Keep the current main image when it is still in the gallery and none was asked for.
	$current = (int) get_post_thumbnail_id( $service_id );
	$main    = wpss_pick_service_main_image( $explicit_main > 0 ? $explicit_main : ( in_array( $current, $usable, true ) ? $current : 0 ), $usable );

	// The main image is part of the gallery so a template always has one to show.
	if ( $main && ! in_array( $main, $usable, true ) ) {
		array_unshift( $usable, $main );
	}

	if ( null === $video ) {
		$video = wpss_get_gallery_video_url( get_post_meta( $service_id, '_wpss_gallery', true ) );
	}

	update_post_meta(
		$service_id,
		'_wpss_gallery',
		array(
			'images' => $usable,
			'video'  => $video,
		)
	);

	// Set directly: set_post_thumbnail() silently deletes it when attachment
	// metadata is still being generated.
	if ( $main ) {
		update_post_meta( $service_id, '_thumbnail_id', $main );
	}

	return $main;
}

/**
 * Keep a member over their service limit from publishing by any door.
 *
 * The wizard and the REST controllers refuse with a message before they save,
 * but a service can also be inserted by wp-admin Add New, Quick Edit and core
 * REST (/wp/v2/wpss-services), which never asked. One check on the one write
 * every door ends in: a service going live or pending past the limit is saved
 * as a draft instead, and the member is told in the editor. The limit is the
 * author's, so an admin publishing a vendor's draft is held to the vendor's;
 * CLI and cron are not limited, and a service already live or pending keeps its slot.
 *
 * @since 1.9.1
 *
 * @param array<string, mixed> $data    Post data about to be saved.
 * @param array<string, mixed> $postarr Raw post array, with the ID on an update.
 * @return array<string, mixed>
 */
function wpss_enforce_service_limit_on_insert( array $data, array $postarr ): array {
	if ( 'wpss_service' !== ( $data['post_type'] ?? '' ) || ! in_array( $data['post_status'] ?? '', wpss_get_limit_counted_statuses(), true ) ) {
		return $data;
	}

	$user_id = get_current_user_id();

	if ( $user_id <= 0 ) {
		return $data;
	}

	// The site owner is never limited; anyone else's new service is judged against the author it is saved for.
	$error = wpss_member_bypasses_limits( $user_id ) ? '' : wpss_service_limit_error( (int) ( $postarr['ID'] ?? 0 ), (int) ( $data['post_author'] ?? 0 ) ?: $user_id );

	if ( '' === $error ) {
		return $data;
	}

	$data['post_status'] = 'draft';
	set_transient( 'wpss_service_limit_notice_' . $user_id, array( $error ), MINUTE_IN_SECONDS );

	return $data;
}

// Before ServiceModerationPage::intercept_publish (10), so a refused publish is not turned into a pending one.
add_filter( 'wp_insert_post_data', 'wpss_enforce_service_limit_on_insert', 5, 2 );

/**
 * The service statuses that take a slot toward a vendor's limit.
 *
 * One list for the per-profile maximum and Pro's plan limit, so the two cannot
 * disagree about whether a service waiting for review or for its scheduled date counts. A draft never does.
 * A scheduled service is counted and gated because core publishes it later with no further check.
 *
 * @since 1.9.1
 *
 * @return array<string>
 */
function wpss_get_limit_counted_statuses(): array {
	return array( 'publish', 'pending', 'future' );
}


/**
 * Whether a member may open and change a service in the editor.
 *
 * The seller who owns it, or an admin repairing a listing on their behalf. The
 * seller stays the post author either way. The dashboard page and every wizard
 * AJAX door ask this one rule.
 *
 * @since 1.9.1
 *
 * @param \WP_Post|null $service Service post.
 * @param int           $user_id Member ID.
 * @return bool
 */
function wpss_user_can_edit_service( ?\WP_Post $service, int $user_id ): bool {
	return $service && 'wpss_service' === $service->post_type
		&& ( (int) $service->post_author === $user_id || user_can( $user_id, 'manage_options' ) );
}

/**
 * A service's FAQs as buyers see them: only rows with both a question and an answer.
 *
 * The one reader for every display door (service page, REST, the Service model). Rows saved before
 * 1.9.4 could hold a question or an answer alone; the editors still read the raw meta so the vendor
 * can finish such a row.
 *
 * @since 2.0.0
 *
 * @param int $service_id Service post ID.
 * @return array<int, array{question: string, answer: string}>
 */
function wpss_get_service_faqs( int $service_id ): array {
	return wpss_sanitize_service_faqs( (array) ( get_post_meta( $service_id, '_wpss_faqs', true ) ?: array() ) );
}

/**
 * The one FAQ rule: a row is kept only when it has both a question and an answer.
 *
 * Shared by every writer (wizard, admin metabox, REST, WP-CLI) and by the
 * service page, which shows a row only when both are present. Three writers
 * once used three rules, so a half-filled row could be stored and the page
 * printed an empty "Frequently Asked Questions" box (Basecamp 10545978302).
 *
 * @since 1.9.4
 *
 * @param array<int,mixed> $faqs Raw FAQ rows.
 * @return array<int,array{question:string,answer:string}> Sanitised, complete rows.
 */
function wpss_sanitize_service_faqs( array $faqs ): array {
	$clean = array();

	foreach ( $faqs as $faq ) {
		if ( ! is_array( $faq ) ) {
			continue;
		}

		$question = sanitize_text_field( (string) ( $faq['question'] ?? '' ) );
		$answer   = wp_kses_post( (string) ( $faq['answer'] ?? '' ) );

		if ( '' === $question || '' === trim( wp_strip_all_tags( $answer ) ) ) {
			continue;
		}

		$clean[] = array(
			'question' => $question,
			'answer'   => $answer,
		);
	}

	return $clean;
}
