<?php
/**
 * Marketplace Demo Seeder
 *
 * Seeds a full, realistic WP Sell Services marketplace: vendors with profiles
 * and portfolios, buyers, services, orders across every order status, reviews,
 * buyer requests + proposals, conversations + messages, favorites, and
 * withdrawals.
 *
 * Written as a service that returns a structured summary array (never an inline
 * CLI script), so it can be driven from WP-CLI, REST, or a unit test. See the
 * wp-plugin-development skill, Part 1.0 ("write the logic as a service that
 * returns a structured array").
 *
 * @package WPSellServices\Demo
 * @since   1.1.2
 */

declare(strict_types=1);

namespace WPSellServices\Demo;

use WPSellServices\Models\BuyerRequest;
use WPSellServices\Models\Review;
use WPSellServices\Models\ServiceOrder;
use WPSellServices\Models\VendorProfile;
use WPSellServices\PostTypes\BuyerRequestPostType;
use WPSellServices\Services\CommissionService;
use WPSellServices\Services\ConversationService;
use WPSellServices\Services\DisputeService;
use WPSellServices\Services\EarningsService;
use WPSellServices\Services\ProposalService;

defined( 'ABSPATH' ) || exit;

/**
 * Seeds a complete demo marketplace using the plugin's existing models and
 * data tables.
 *
 * @since 1.1.2
 */
class MarketplaceSeeder {

	/**
	 * Vendor display-name pool. Each entry seeds one vendor with a profile.
	 *
	 * @var array<int, array{login: string, name: string, country: string, tier: string, tagline: string, skills: array<int, string>}>
	 */
	private array $vendor_blueprints = array(
		array(
			'login'   => 'wpss_vendor_maya',
			'name'    => 'Maya Chen',
			'country' => 'SG',
			'tier'    => VendorProfile::TIER_PRO,
			'tagline' => 'Brand & logo designer with 10+ years crafting identities',
			'skills'  => array( 'Logo Design', 'Branding', 'Illustration' ),
		),
		array(
			'login'   => 'wpss_vendor_diego',
			'name'    => 'Diego Alvarez',
			'country' => 'ES',
			'tier'    => VendorProfile::TIER_TOP_RATED,
			'tagline' => 'Full-stack WordPress developer & plugin specialist',
			'skills'  => array( 'WordPress', 'PHP', 'REST API' ),
		),
		array(
			'login'   => 'wpss_vendor_aisha',
			'name'    => 'Aisha Khan',
			'country' => 'AE',
			'tier'    => VendorProfile::TIER_TOP_RATED,
			'tagline' => 'SEO strategist driving organic growth for SaaS brands',
			'skills'  => array( 'SEO', 'Content Strategy', 'Analytics' ),
		),
		array(
			'login'   => 'wpss_vendor_liam',
			'name'    => 'Liam O\'Connor',
			'country' => 'IE',
			'tier'    => VendorProfile::TIER_RISING,
			'tagline' => 'Motion designer & explainer-video producer',
			'skills'  => array( 'Animation', 'Video Editing', 'After Effects' ),
		),
		array(
			'login'   => 'wpss_vendor_yuki',
			'name'    => 'Yuki Tanaka',
			'country' => 'JP',
			'tier'    => VendorProfile::TIER_RISING,
			'tagline' => 'Copywriter turning features into stories that sell',
			'skills'  => array( 'Copywriting', 'Editing', 'Localization' ),
		),
		array(
			'login'   => 'wpss_vendor_sofia',
			'name'    => 'Sofia Rossi',
			'country' => 'IT',
			'tier'    => VendorProfile::TIER_NEW,
			'tagline' => 'UI/UX designer focused on conversion-first interfaces',
			'skills'  => array( 'UI Design', 'Figma', 'Prototyping' ),
		),
	);

	/**
	 * Buyer display-name pool.
	 *
	 * @var array<int, array{login: string, name: string}>
	 */
	private array $buyer_blueprints = array(
		array(
			'login' => 'wpss_buyer_noah',
			'name'  => 'Noah Williams',
		),
		array(
			'login' => 'wpss_buyer_emma',
			'name'  => 'Emma Johnson',
		),
		array(
			'login' => 'wpss_buyer_oliver',
			'name'  => 'Oliver Brown',
		),
		array(
			'login' => 'wpss_buyer_ava',
			'name'  => 'Ava Davis',
		),
		array(
			'login' => 'wpss_buyer_ethan',
			'name'  => 'Ethan Miller',
		),
		array(
			'login' => 'wpss_buyer_mia',
			'name'  => 'Mia Wilson',
		),
		array(
			'login' => 'wpss_buyer_lucas',
			'name'  => 'Lucas Moore',
		),
		array(
			'login' => 'wpss_buyer_amelia',
			'name'  => 'Amelia Taylor',
		),
		array(
			'login' => 'wpss_buyer_james',
			'name'  => 'James Anderson',
		),
		array(
			'login' => 'wpss_buyer_harper',
			'name'  => 'Harper Thomas',
		),
		array(
			'login' => 'wpss_buyer_ben',
			'name'  => 'Benjamin Lee',
		),
		array(
			'login' => 'wpss_buyer_ella',
			'name'  => 'Ella Martinez',
		),
	);

	/**
	 * Default service-category names the marketplace expects.
	 *
	 * @var array<int, string>
	 */
	private array $category_names = array(
		'Graphics & Design',
		'Programming & Tech',
		'Digital Marketing',
		'Video & Animation',
		'Writing & Translation',
	);

	/**
	 * Child categories, as parent name => child names.
	 *
	 * Demo data used to be five FLAT parents and nothing else, which meant the
	 * entire subcategory surface shipped untested: the wizard's Subcategory
	 * dropdown, getSubcategories() in the wizard JS, the archive optgroup
	 * rendering and every caller of wpss_group_category_terms() only run when a
	 * child term exists. A local QA pass walked straight past all of it, which
	 * is how a mixed parent/child dropdown reached a customer (Basecamp
	 * 10208080926, then 10212520711).
	 *
	 * Two parents get children deliberately, not one: a single hierarchy can be
	 * satisfied by code that assumes every child belongs to the same parent.
	 *
	 * @var array<string, array<int, string>>
	 */
	private array $child_category_names = array(
		'Graphics & Design'  => array( 'Logo Design', 'Banner Design' ),
		'Programming & Tech' => array( 'WordPress Development', 'Mobile Apps' ),
	);

	/**
	 * Sample review bodies reused across seeded reviews.
	 *
	 * @var array<int, string>
	 */
	private array $review_bodies = array(
		'Excellent work, delivered ahead of schedule and exactly to brief.',
		'Communication was clear throughout and the quality exceeded expectations.',
		'Professional, fast, and easy to work with. Will hire again.',
		'Great attention to detail. Made the revisions without any fuss.',
		'Outstanding result. Highly recommended to anyone on the fence.',
		'Solid delivery. A couple of small tweaks needed but handled quickly.',
		'Top-tier talent. The final files were polished and well organized.',
		'Really happy with the outcome - captured the vision perfectly.',
	);

	/**
	 * Conversation message snippets (buyer-first ordering).
	 *
	 * @var array<int, string>
	 */
	private array $message_snippets = array(
		'Hi! I am interested in this service - do you have availability this week?',
		'Absolutely, I can start right away. Could you share more about the goal?',
		'Sure, here are the brand colors and a few references I like.',
		'Perfect, that gives me everything I need. I will get started.',
		'Thanks! Looking forward to seeing the first draft.',
		'First draft is on the way - let me know your thoughts when you can.',
	);

	/**
	 * Conversation service used to seed conversations + messages.
	 *
	 * @var ConversationService
	 */
	private ConversationService $conversations;

	/**
	 * Optional logger callback for progress output (e.g. WP_CLI::log).
	 *
	 * @var callable|null
	 */
	private $logger;

	/**
	 * Whether to attach demo images (service galleries, portfolio items, vendor
	 * avatars). On by default so the seeded marketplace is image-complete out of
	 * the box - the demo is the customer's first impression. Disable via the
	 * seed() 'images' arg (e.g. CLI --no-images) for a fast text-only seed.
	 *
	 * @var bool
	 */
	private bool $seed_images = true;

	/**
	 * How far dates are stretched so the oldest order lands on the build's start date.
	 *
	 * @var float
	 */
	private float $pace = 1.0;

	/**
	 * Constructor.
	 *
	 * @param callable|null $logger Optional progress logger receiving a string.
	 */
	public function __construct( ?callable $logger = null ) {
		$this->conversations = new ConversationService();
		$this->logger        = $logger;
	}

	/**
	 * Seed the full marketplace.
	 *
	 * @param array<string, int|bool> $args {
	 *     Optional overrides.
	 *
	 *     @type int  $orders Minimum number of orders to create. Default 55.
	 *     @type bool $images Whether to attach demo images. Default true.
	 * }
	 * @return array<string, int> Structured summary of what was created.
	 */
	public function seed( array $args = array() ): array {
		$state = $this->begin( array( 'orders' => max( 50, (int) ( $args['orders'] ?? 55 ) ) ) + $args );

		while ( $state['queue'] ) {
			$state = $this->advance( $state );
		}

		return $state['summary'];
	}

	/**
	 * A new build: what to make, and the steps still to run. Plain data, so it can wait between requests.
	 *
	 * @since 2.1.1
	 *
	 * @param array<string, mixed> $args As seed(), plus `services` (default 12), `requests` (default 6),
	 *                                   `people` (user ids to use instead of demo accounts), `start` (timestamp of
	 *                                   the oldest order) and `profile` (business, audience, tone, language).
	 * @return array<string, mixed>
	 */
	public function begin( array $args ): array {
		return array(
			'args'       => $args + array(
				'orders'   => 55,
				'services' => 12,
				'requests' => 6,
				'images'   => true,
				'people'   => array(),
				'start'    => 0,
				'profile'  => array(),
			),
			'queue'      => array( 'members' ),
			'categories' => array(),
			'vendors'    => array(),
			'buyers'     => array(),
			'services'   => array(),
			'orders'     => array(),
			'made'       => array(),
			'summary'    => array_fill_keys( array( 'categories', 'vendors', 'buyers', 'services', 'portfolio', 'orders', 'reviews', 'requests', 'proposals', 'conversations', 'messages', 'favorites', 'withdrawals', 'disputes' ), 0 ),
		);
	}

	/**
	 * Run the next step of a build. Each is short enough for one web request.
	 *
	 * @since 2.1.1
	 *
	 * @param array<string, mixed> $state From begin() or the last advance().
	 * @return array<string, mixed> The state after it; `made` holds the ids this step created.
	 */
	public function advance( array $state ): array {
		list( $step, $at ) = explode( ':', array_shift( $state['queue'] ) . ':0' );

		$args              = $state['args'];
		$at                = (int) $at;
		$sum               = &$state['summary'];
		$state['made']     = array();
		$this->seed_images = (bool) $args['images'];
		// Orders go back three days each: the oldest lands on the start date.
		$this->pace = $args['start'] ? max( 0, time() - (int) $args['start'] ) / DAY_IN_SECONDS / max( 1, ( $args['orders'] - 1 ) * 3 + 1 ) : 1.0;

		switch ( $step ) {
			case 'members':
				$state['categories'] = $this->ensure_categories();
				$sum['categories']   = count( $state['categories'] );
				$this->log( 'Categories ready: ' . $sum['categories'] );

				list( $sellers, $buyers ) = $this->cast( $args['people'] );
				$state['vendors']         = $sellers ? $sellers : $this->seed_vendors();
				$state['buyers']          = $buyers ? $buyers : $this->seed_buyers();
				$sum['vendors']           = count( $state['vendors'] );
				$sum['buyers']            = count( $state['buyers'] );
				$state['made']            = array_filter(
					array(
						'vendors' => $sellers ? array() : array_column( $state['vendors'], 'user_id' ),
						'buyers'  => $buyers ? array() : $state['buyers'],
					)
				);
				$this->log( 'Vendors ready: ' . $sum['vendors'] . ', buyers ready: ' . $sum['buyers'] );

				$each           = $sum['vendors'] ? (int) ceil( $args['services'] / $sum['vendors'] ) : 0; // not-money: services per vendor
				$state['queue'] = array( 'orders', 'briefs', 'money', 'conversations', 'requests', 'finish' );
				for ( $i = $sum['vendors'] - 1; $i >= 0; $i-- ) {
					if ( $i * $each < $args['services'] ) {
						array_unshift( $state['queue'], 'services:' . $i, 'portfolio:' . $i );
					}
				}
				break;

			case 'services':
				$each  = (int) ceil( $args['services'] / count( $state['vendors'] ) ); // not-money: services per vendor
				$added = $this->seed_services( $state['vendors'][ $at ], $at, $at * $each, min( $each, $args['services'] - $at * $each ), $state['categories'], (array) $args['profile'] );

				$state['services']         = array_merge( $state['services'], $added );
				$sum['services']           = count( $state['services'] );
				$state['made']['services'] = array_column( $added, 'id' );
				break;

			case 'portfolio':
				$sum['portfolio'] += $this->seed_portfolios( array( $state['vendors'][ $at ] ), $state['services'] );
				break;

			case 'orders':
				$this->log( 'Services created: ' . $sum['services'] . ', portfolio items: ' . $sum['portfolio'] );
				// One service of every type, so the quote-first page and its archive filter are walked too.
				// It leaves the list orders are seeded on: a quote service sells no package.
				if ( count( $state['services'] ) > 1 ) {
					wpss_set_service_type( (int) array_pop( $state['services'] )['id'], 'custom' );
				}
				$state['orders']         = $this->seed_orders( $state['services'], $state['buyers'], (int) $args['orders'] );
				$sum['orders']           = count( $state['orders'] );
				$state['made']['orders'] = array_column( $state['orders'], 'id' );
				$this->log( 'Orders created: ' . $sum['orders'] );
				break;

			case 'briefs':
				$this->log( 'Order briefs with files: ' . $this->seed_requirements( $state['orders'] ) );
				break;

			case 'money':
				// The ledger first: it is what every earnings screen reads, and withdrawals are sized to it.
				// Demo accounts only: a real member could ask to be paid money that does not exist.
				$demo               = array_filter( $state['vendors'], static fn( array $v ): bool => empty( $v['real'] ) );
				$ids                = array_column( $demo, 'user_id' );
				$available          = $this->seed_wallet_ledger( array_filter( $state['orders'], static fn( array $o ): bool => in_array( $o['vendor_id'], $ids, true ) ) );
				$sum['withdrawals'] = $this->seed_withdrawals( $demo, $available );
				$sum['reviews']     = $this->seed_reviews( $state['orders'] );
				$sum['disputes']    = $this->seed_disputes( $state['orders'] );
				$this->log( 'Reviews created: ' . $sum['reviews'] . ', withdrawals: ' . $sum['withdrawals'] . ', disputes opened: ' . $sum['disputes'] );
				break;

			case 'conversations':
				$sum = array_merge( $sum, $this->seed_conversations( $state['orders'] ) );
				$this->log( 'Conversations created: ' . $sum['conversations'] . ' (messages: ' . $sum['messages'] . ')' );
				break;

			case 'requests':
				$made                      = $this->seed_requests_and_proposals( $state['buyers'], $state['vendors'], $state['categories'], (int) $args['requests'], (array) $args['profile'] );
				$sum['requests']           = $made['requests'];
				$sum['proposals']          = $made['proposals'];
				$state['made']['requests'] = $made['ids'];
				$this->log( 'Buyer requests created: ' . $sum['requests'] . ' (proposals: ' . $sum['proposals'] . ')' );
				break;

			case 'finish':
				$sum['favorites'] = $this->seed_favorites( $state['buyers'], $state['services'] );
				$this->refresh_vendor_stats( $state['vendors'], $state['orders'] );
				// Rows went in with $wpdb->insert, which fires no status hook, so the
				// "N orders" figure was never written (Basecamp 10350812405).
				foreach ( $state['services'] as $service ) {
					wpss_sync_service_order_count( (int) $service['id'] );
				}
				break;
		}

		return $state;
	}

	/**
	 * The given people as sellers and buyers. Their accounts and profiles are used as they are.
	 *
	 * @param int[] $people User ids.
	 * @return array{0: array<int, array<string, mixed>>, 1: int[]} Sellers, buyers.
	 */
	private function cast( array $people ): array {
		$sellers = array();
		$buyers  = array();

		foreach ( array_unique( array_map( 'intval', $people ) ) as $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user ) {
				continue;
			}
			if ( ! wpss_is_vendor( $user_id ) ) {
				$buyers[] = $user_id;
				continue;
			}
			$sellers[] = array(
				'user_id'   => $user_id,
				'real'      => true,
				'blueprint' => array( 'name' => $user->display_name ) + $this->vendor_blueprints[ count( $sellers ) % count( $this->vendor_blueprints ) ],
			);
		}

		return array( $sellers, $buyers );
	}

	/**
	 * A UTC time some days ago, stretched or squeezed to the build's start date.
	 *
	 * @param int $days Days ago at the normal pace.
	 * @return string
	 */
	private function ago( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', time() - (int) round( $days * $this->pace * DAY_IN_SECONDS ) ); // not-money: seconds
	}

	/**
	 * Demo text, which an installer or the site can rewrite for one business.
	 *
	 * @param array<string, string[]> $text    `services` or `requests` => titles.
	 * @param array<string, string>   $profile business, audience, tone, language.
	 * @return string[]
	 */
	private function text( array $text, array $profile ): array {
		/**
		 * Filter the demo's titles. Shared by every Wbcom product; the second argument says whose they are.
		 *
		 * @since 2.1.1
		 *
		 * @param array  $text    `services` or `requests` => titles.
		 * @param string $product 'wp-sell-services'.
		 * @param array  $profile business, audience, tone and language, as given.
		 */
		$new = (array) apply_filters( 'wbcom_demo_content', $text, 'wp-sell-services', $profile ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- one hook for every Wbcom product.
		$new = array_values( array_filter( (array) ( $new[ key( $text ) ] ?? array() ), 'is_string' ) );

		return $new ? $new : reset( $text );
	}


	/**
	 * Ensure all default service categories exist, returning name => term_id.
	 *
	 * @return array<string, int>
	 */
	private function ensure_categories(): array {
		$ids = array();

		foreach ( $this->category_names as $name ) {
			$term = get_term_by( 'name', $name, 'wpss_service_category' );

			if ( $term instanceof \WP_Term ) {
				$ids[ $name ] = (int) $term->term_id;
				continue;
			}

			$created = wp_insert_term( $name, 'wpss_service_category' );
			if ( ! is_wp_error( $created ) ) {
				add_term_meta( (int) $created['term_id'], '_wpss_demo_content', 1, true );
				$ids[ $name ] = (int) $created['term_id'];
			}
		}

		foreach ( $this->child_category_names as $parent_name => $children ) {
			if ( empty( $ids[ $parent_name ] ) ) {
				continue;
			}

			foreach ( $children as $child_name ) {
				$term = get_term_by( 'name', $child_name, 'wpss_service_category' );

				if ( $term instanceof \WP_Term ) {
					$ids[ $child_name ] = (int) $term->term_id;
					continue;
				}

				$created = wp_insert_term(
					$child_name,
					'wpss_service_category',
					array( 'parent' => $ids[ $parent_name ] )
				);

				if ( ! is_wp_error( $created ) ) {
					add_term_meta( (int) $created['term_id'], '_wpss_demo_content', 1, true );
					$ids[ $child_name ] = (int) $created['term_id'];
				}
			}
		}

		return $ids;
	}

	/**
	 * The child term a demo service should also carry, if any.
	 *
	 * Creating child TERMS is only half of it. The archive filter uses
	 * hide_empty, so a child with no services attached is invisible there and
	 * the optgroup path still never renders - which was the second half of
	 * Basecamp 10212520711.
	 *
	 * Every third service in a parent that has children is filed under one, so
	 * the parents keep most of their catalogue and the children are populated
	 * but not dominant, which is how a real marketplace looks.
	 *
	 * @param string             $parent_name  Parent category name.
	 * @param int                $index        Index of this service within its category.
	 * @param array<string, int> $category_ids Name => term id.
	 * @return int Child term id, or 0 for none.
	 */
	private function pick_child_category( string $parent_name, int $index, array $category_ids ): int {
		if ( empty( $this->child_category_names[ $parent_name ] ) || 0 !== $index % 3 ) {
			return 0;
		}

		$children = $this->child_category_names[ $parent_name ];
		$child    = $children[ intdiv( $index, 3 ) % count( $children ) ]; // not-money: a category index

		return (int) ( $category_ids[ $child ] ?? 0 );
	}

	/**
	 * Create vendor users + vendor_profiles rows.
	 *
	 * @return array<int, array{user_id: int, blueprint: array<string, mixed>}>
	 */
	private function seed_vendors(): array {
		global $wpdb;

		$table   = $wpdb->prefix . 'wpss_vendor_profiles';
		$vendors = array();

		foreach ( $this->vendor_blueprints as $index => $blueprint ) {
			$user_id = $this->ensure_user(
				$blueprint['login'],
				$blueprint['name'],
				'wpss_vendor'
			);

			if ( ! $user_id ) {
				continue;
			}

			// An account of that name without the demo mark is a member: it is used as it is.
			if ( ! get_user_meta( $user_id, '_wpss_demo_content', true ) ) {
				if ( wpss_is_vendor( $user_id ) ) {
					$vendors[] = array(
						'user_id'   => $user_id,
						'real'      => true,
						'blueprint' => $blueprint,
					);
				}
				continue;
			}

			// Tier-driven realistic stats.
			$completed  = $this->tier_completed_orders( $blueprint['tier'], $index );
			$created_at = gmdate( 'Y-m-d H:i:s', strtotime( '-' . ( 90 + $index * 45 ) . ' days' ) );

			$data = array(
				'user_id'             => $user_id,
				'display_name'        => $blueprint['name'],
				'tagline'             => $blueprint['tagline'],
				'bio'                 => sprintf(
					'%s. Based in %s, I have helped %d+ clients ship work they are proud of. Let us build something great together.',
					$blueprint['tagline'],
					wpss_get_country_name( $blueprint['country'] ),
					$completed
				),
				'status'              => 'active',
				'verification_tier'   => $blueprint['tier'],
				// An ISO code, as the profile form stores it: a name here listed Italy twice in the directory's country filter.
				'country'             => $blueprint['country'],
				'social_links'        => wp_json_encode(
					array(
						'twitter'  => 'https://twitter.com/' . sanitize_title( $blueprint['name'] ),
						'linkedin' => 'https://linkedin.com/in/' . sanitize_title( $blueprint['name'] ),
					)
				),
				'response_time_hours' => 1 + ( $index % 5 ),
				'is_available'        => 1,
				'created_at'          => $created_at,
			);

			// Store skills as user meta (profile UI reads these as future-feature data).
			update_user_meta( $user_id, '_wpss_vendor_skills', $blueprint['skills'] );

			$existing = VendorProfile::get_by_user_id( $user_id );
			if ( $existing ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $table, $data, array( 'user_id' => $user_id ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->insert( $table, $data );
			}

			// Vendor avatar (square) so profiles and cards are not faceless.
			$avatar_id = $this->sideload_image( 'wpss-vendor-' . $user_id, 400, 400, 0, $blueprint['name'] );
			if ( $avatar_id ) {
				update_user_meta( $user_id, '_wpss_avatar_id', $avatar_id );
			}

			$vendors[] = array(
				'user_id'   => $user_id,
				'blueprint' => $blueprint,
			);
		}

		return $vendors;
	}

	/**
	 * Create buyer users.
	 *
	 * @return array<int, int> Buyer user IDs.
	 */
	private function seed_buyers(): array {
		$buyers = array();

		foreach ( $this->buyer_blueprints as $blueprint ) {
			$user_id = $this->ensure_user( $blueprint['login'], $blueprint['name'], 'subscriber' );
			if ( ! $user_id ) {
				continue;
			}
			$buyers[] = $user_id;
			$avatar   = get_user_meta( $user_id, '_wpss_avatar_id', true ) || ! get_user_meta( $user_id, '_wpss_demo_content', true ) ? 0 : $this->sideload_image( 'wpss-buyer-' . $user_id, 400, 400, 0, $blueprint['name'] );
			if ( $avatar ) {
				update_user_meta( $user_id, '_wpss_avatar_id', $avatar );
			}
		}

		return $buyers;
	}

	/**
	 * Create one vendor's services.
	 *
	 * @param array{user_id: int, blueprint: array<string, mixed>} $vendor       Vendor.
	 * @param int                                                  $v_index      Their place among the vendors.
	 * @param int                                                  $title_index  First title to use.
	 * @param int                                                  $count        How many.
	 * @param array<string, int>                                   $category_ids Category map.
	 * @param array<string, string>                                $profile      The business the demo is for.
	 * @return array<int, array{id: int, vendor_id: int, starting_price: float, delivery_days: int, revisions: int}>
	 */
	private function seed_services( array $vendor, int $v_index, int $title_index, int $count, array $category_ids, array $profile = array() ): array {
		/*
		 * PARENTS only. $category_ids now also carries the child terms, and
		 * rotating over all of them would file services under children at
		 * random and quietly change how the parents are populated. Children are
		 * assigned deliberately, below, by pick_child_category().
		 */
		$category_keys = $this->category_names;
		$titles        = array(
			'I will design a modern, memorable logo for your brand',
			'I will build a custom WordPress plugin to spec',
			'I will run a full technical SEO audit of your site',
			'I will create a 60-second animated explainer video',
			'I will write conversion-focused website copy',
			'I will design a polished, responsive landing page',
			'I will develop a REST API integration for your app',
			'I will craft a complete brand identity kit',
			'I will optimize your store for higher conversions',
			'I will produce social media motion graphics',
		);
		$titles        = $this->text( array( 'services' => $titles ), $profile );
		$services      = array();

		for ( $s = 0; $s < $count; $s++ ) { // not-money: a service count
			$title    = $titles[ $title_index % count( $titles ) ];
			$category = $category_keys[ ( $v_index + $s ) % count( $category_keys ) ];
			++$title_index;

			$packages = $this->build_packages( $v_index + $s );

			$post_id = wp_insert_post(
				array(
					'post_type'    => 'wpss_service',
					'post_title'   => $title,
					'post_content' => 'Professional, reliable delivery with clear communication and unlimited collaboration. I have shipped this work for clients across many industries and stand behind every order.',
					'post_excerpt' => 'High-quality work, on time, every time.',
					'post_status'  => 'draft', // Published below once the meta is in.
					'post_author'  => $vendor['user_id'],
				),
				true
			);

			if ( is_wp_error( $post_id ) ) {
				continue;
			}

			// The marker `wp wpss demo delete` scopes to by default.
			update_post_meta( $post_id, '_wpss_demo_content', 1 );

			if ( isset( $category_ids[ $category ] ) ) {
				/*
				 * Some services also land in a child term. Creating the child
				 * terms is only half the job - the archive filter uses
				 * hide_empty, so a child with nothing in it never renders and
				 * the optgroup path stays untested (Basecamp 10212520711).
				 *
				 * The parent is kept alongside the child, which is what a
				 * vendor picking "Logo Design" under "Graphics & Design"
				 * actually produces.
				 */
				$terms = array( $category_ids[ $category ] );
				$child = $this->pick_child_category( $category, $v_index + $s, $category_ids );

				if ( $child > 0 ) {
					$terms[] = $child;
				}

				wp_set_object_terms( $post_id, $terms, 'wpss_service_category' );
			}

			$prices    = wp_list_pluck( $packages, 'price' );
			$delivery  = wp_list_pluck( $packages, 'delivery_days' );
			$revisions = wp_list_pluck( $packages, 'revisions' );

			update_post_meta( $post_id, '_wpss_packages', $packages );
			update_post_meta( $post_id, '_wpss_fastest_delivery', min( $delivery ) );
			update_post_meta( $post_id, '_wpss_delivery_days', min( $delivery ) );
			// Both revision meta keys are kept in sync so the wizard key
			// and the admin/REST key agree regardless of creation path.
			update_post_meta( $post_id, '_wpss_max_revisions', max( $revisions ) );
			update_post_meta( $post_id, '_wpss_revisions', max( $revisions ) );

			if ( 0 === $s ) {
				update_post_meta( $post_id, '_wpss_featured', 1 );
			}

			// Service gallery (landscape). First image doubles as the WP
			// featured image so both the grid card and single-service gallery
			// render. Stored as attachment IDs (the format Service::normalize
			// _gallery_ids expects).
			$gallery = array();
			for ( $g = 0; $g < 3; $g++ ) {
				$attachment_id = $this->sideload_image( 'wpss-service-' . $post_id . '-' . $g, 800, 600, $post_id, $title, (string) $category );
				if ( $attachment_id ) {
					$gallery[] = $attachment_id;
				}
			}
			if ( ! empty( $gallery ) ) {
				update_post_meta( $post_id, '_wpss_gallery', $gallery );
				set_post_thumbnail( $post_id, $gallery[0] );
			}

			wpss_settle_service_status( (int) $post_id, 'publish' );

			$services[] = array(
				'id'             => (int) $post_id,
				'vendor_id'      => $vendor['user_id'],
				'starting_price' => (float) min( $prices ),
				'delivery_days'  => (int) min( $delivery ),
				'revisions'      => (int) max( $revisions ),
			);
		}

		return $services;
	}

	/**
	 * Build a Basic/Standard/Premium package set with price variation.
	 *
	 * @param int $variation Variation seed.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_packages( int $variation ): array {
		$base = 25 + ( $variation * 10 );

		return array(
			array(
				'name'          => 'Basic',
				'description'   => 'Everything you need to get started.',
				'price'         => $base,
				'delivery_days' => 3,
				'revisions'     => 2,
				'features'      => array( 'Core deliverable', '2 revisions', 'Source file' ),
			),
			array(
				'name'          => 'Standard',
				'description'   => 'The popular choice for most clients.',
				'price'         => $base * 2,
				'delivery_days' => 5,
				'revisions'     => 5,
				'features'      => array( 'Everything in Basic', '5 revisions', 'Commercial license' ),
			),
			array(
				'name'          => 'Premium',
				'description'   => 'The full package with priority support.',
				'price'         => $base * 4,
				'delivery_days' => 7,
				'revisions'     => -1,
				'features'      => array( 'Everything in Standard', 'Unlimited revisions', 'Priority support' ),
			),
		);
	}

	/**
	 * Seed portfolio items for each vendor.
	 *
	 * @param array<int, array{user_id: int, blueprint: array<string, mixed>}>                                      $vendors  Vendors.
	 * @param array<int, array{id: int, vendor_id: int, starting_price: float, delivery_days: int, revisions: int}> $services Services.
	 * @return int Number of portfolio rows created.
	 */
	private function seed_portfolios( array $vendors, array $services ): int {
		global $wpdb;

		$table   = $wpdb->prefix . 'wpss_portfolio_items';
		$created = 0;

		foreach ( $vendors as $vendor ) {
			$vendor_service = null;
			foreach ( $services as $service ) {
				if ( $service['vendor_id'] === $vendor['user_id'] ) {
					$vendor_service = $service['id'];
					break;
				}
			}

			for ( $i = 1; $i <= 3; $i++ ) {
				// Portfolio image (attachment IDs, the format PortfolioController
				// stores + the UI renders).
				$media_ids     = array();
				$portfolio_img = $this->sideload_image( 'wpss-portfolio-' . $vendor['user_id'] . '-' . $i, 800, 600, 0, $vendor['blueprint']['name'] . ' project' );
				if ( $portfolio_img ) {
					$media_ids[] = $portfolio_img;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->insert(
					$table,
					array(
						'vendor_id'   => $vendor['user_id'],
						'service_id'  => $vendor_service,
						'title'       => sprintf( '%s - Project #%d', $vendor['blueprint']['name'], $i ),
						'description' => 'A representative sample of recent client work delivered end to end.',
						'media'       => wp_json_encode( $media_ids ),
						'tags'        => wp_json_encode( $vendor['blueprint']['skills'] ),
						'is_featured' => 1 === $i ? 1 : 0,
						'sort_order'  => $i,
						'created_at'  => gmdate( 'Y-m-d H:i:s', strtotime( "-{$i} months" ) ),
					)
				);
				++$created;
			}
		}

		return $created;
	}

	/**
	 * Seed orders across every primary order status.
	 *
	 * @param array<int, array{id: int, vendor_id: int, starting_price: float, delivery_days: int, revisions: int}> $services   Services.
	 * @param array<int, int>                                                                                       $buyers     Buyer IDs.
	 * @param int                                                                                                   $min_orders Minimum orders.
	 * @return array<int, array{id: int, status: string, customer_id: int, vendor_id: int, service_id: int}>
	 */
	private function seed_orders( array $services, array $buyers, int $min_orders ): array {
		global $wpdb;

		if ( empty( $services ) || empty( $buyers ) ) {
			return array();
		}

		$table    = $wpdb->prefix . 'wpss_orders';
		$statuses = $this->primary_order_statuses();
		$orders   = array();

		// Distribute so every status appears at least twice, then top up to min_orders.
		$total     = max( $min_orders, count( $statuses ) * 2 );
		$buyer_n   = count( $buyers );
		$service_n = count( $services );
		$status_n  = count( $statuses );

		for ( $i = 0; $i < $total; $i++ ) { // not-money: a row count
			$status   = $statuses[ $i % $status_n ];
			$service  = $services[ $i % $service_n ];
			$customer = $buyers[ $i % $buyer_n ];

			// Avoid a vendor ordering their own service.
			if ( $customer === $service['vendor_id'] ) {
				$customer = $buyers[ ( $i + 1 ) % $buyer_n ];
			}

			$subtotal     = $service['starting_price'] * ( 1 + ( $i % 3 ) );
			$addons_total = 0 === $i % 4 ? 15.0 : 0.0;
			$order_total  = $subtotal + $addons_total;

			// Compute through the single authority so demo orders carry the same
			// breakdown the live engine would produce (no divergent local math).
			$breakdown       = CommissionService::compute_breakdown(
				(float) $order_total,
				(object) array(
					'id'         => 0,
					'vendor_id'  => (int) $service['vendor_id'],
					'service_id' => (int) $service['id'],
				)
			);
			$platform_fee    = $breakdown['platform_fee'];
			$earnings        = $breakdown['vendor_earnings'];
			$commission_rate = $breakdown['commission_rate'];

			$created_at = $this->ago( ( $i * 3 ) + 1 );
			$deadline   = gmdate( 'Y-m-d H:i:s', strtotime( $created_at . ' +' . $service['delivery_days'] . ' days' ) );

			$is_paid      = ! in_array( $status, array( ServiceOrder::STATUS_PENDING_PAYMENT ), true );
			$is_completed = ServiceOrder::STATUS_COMPLETED === $status;
			$db_status    = ServiceOrder::STATUS_DISPUTED === $status ? ServiceOrder::STATUS_IN_PROGRESS : $status;

			// Same shape a live checkout stores, so a demo order can be ordered again (Order Again
			// needs the package id and its snapshot; a bare row never offers it).
			$demo_packages = wpss_get_service_packages( (int) $service['id'] );
			$demo_package  = $demo_packages ? reset( $demo_packages ) : null;

			$data = array(
				'order_number'       => sprintf( 'WPSS-%s-%04d', gmdate( 'Ymd', strtotime( $created_at ) ), $i + 1 ),
				'customer_id'        => $customer,
				'vendor_id'          => $service['vendor_id'],
				'service_id'         => $service['id'],
				'package_id'         => $demo_package ? (int) key( $demo_packages ) : null,
				'addons'             => wp_json_encode( array() ),
				'platform'           => 'standalone',
				'subtotal'           => $subtotal,
				'addons_total'       => $addons_total,
				'total'              => $order_total,
				'currency'           => wpss_get_currency(),
				'commission_rate'    => $commission_rate,
				'platform_fee'       => $platform_fee,
				'vendor_earnings'    => $earnings,
				// A disputed order is seeded in progress and opened through
				// DisputeService::open() (seed_disputes) - a bare `disputed` row had no
				// dispute behind it (Basecamp 10350812405).
				'status'             => $db_status,
				'delivery_deadline'  => $deadline,
				'original_deadline'  => $deadline,
				'payment_method'     => $is_paid ? 'test' : null, // Demo money is the Test gateway's; 'standalone' is a rail, not a gateway.
				'payment_status'     => $is_paid ? 'paid' : 'pending',
				'transaction_id'     => $is_paid ? 'demo_txn_' . wp_generate_password( 12, false ) : null,
				'paid_at'            => $is_paid ? $created_at : null,
				'revisions_included' => $service['revisions'],
				'revisions_used'     => ServiceOrder::STATUS_REVISION_REQUESTED === $status ? 1 : 0,
				'created_at'         => $created_at,
				'updated_at'         => $created_at,
				'started_at'         => $is_paid ? $created_at : null,
				'meta'               => wp_json_encode(
					array_filter(
						array(
							'package_snapshot' => $demo_package,
							'status_history'   => array(
								array(
									'status'    => $db_status,
									'timestamp' => $created_at,
									'note'      => 'Seeded demo order.',
								),
							),
						)
					)
				),
				'completed_at'       => $is_completed ? $deadline : null,
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$inserted = $wpdb->insert( $table, $data );
			if ( ! $inserted ) {
				continue;
			}

			$orders[] = array(
				'id'          => (int) $wpdb->insert_id,
				'status'      => $status,
				'customer_id' => $customer,
				'vendor_id'   => $service['vendor_id'],
				'service_id'  => $service['id'],
			);
		}

		return $orders;
	}

	/**
	 * Seed a submitted brief with a buyer file on every third paid order.
	 *
	 * Without it every seeded order rendered the requirements partial's empty
	 * branch, so a fatal on the populated branch passed every browser check
	 * (Basecamp 10380173025). Stored through the same normaliser real
	 * submissions use.
	 *
	 * @param array<int, array{id: int, status: string, customer_id: int, vendor_id: int, service_id: int}> $orders Orders.
	 * @return int Number of briefs written.
	 */
	private function seed_requirements( array $orders ): int {
		global $wpdb;

		$count = 0;

		foreach ( $orders as $i => $order ) {
			if ( 0 !== $i % 3 || in_array( $order['status'], array( ServiceOrder::STATUS_PENDING_PAYMENT, ServiceOrder::STATUS_PENDING_REQUIREMENTS ), true ) ) {
				continue;
			}

			$file = $this->seed_buyer_file( (int) $order['customer_id'], 'Order brief ' . $order['id'] );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$count += (int) $wpdb->insert(
				$wpdb->prefix . 'wpss_order_requirements',
				array(
					'order_id'     => $order['id'],
					'field_data'   => wp_json_encode( array( 'description' => 'Brand colours are navy and coral. The attached file has the reference layout.' ) ),
					'attachments'  => wp_json_encode( wpss_normalize_requirement_attachments( $file ? array( $file ) : array(), (int) $order['customer_id'] ) ),
					'submitted_at' => current_time( 'mysql', true ),
				)
			);

			// Into the order's private folder now, as a real upload would be; nothing left in uploads.
			$file && wpss_locate_order_file( (int) $order['id'], (string) $file );
		}

		return $count;
	}

	/**
	 * A demo file uploaded by a buyer: a placeholder image they own.
	 *
	 * @param int    $buyer_id Owner.
	 * @param string $label    Drawn on the image and used as its title.
	 * @return int Attachment ID, or 0 when GD is unavailable.
	 */
	private function seed_buyer_file( int $buyer_id, string $label ): int {
		$file = $this->generate_placeholder_image( $label, 800, 500, 0 );

		if ( $file ) {
			wp_update_post(
				array(
					'ID'          => $file,
					'post_author' => $buyer_id,
				)
			);
		}

		return $file;
	}

	/**
	 * Seed reviews for completed orders.
	 *
	 * @param array<int, array{id: int, status: string, customer_id: int, vendor_id: int, service_id: int}> $orders Orders.
	 * @return int Number of reviews created.
	 */
	private function seed_reviews( array $orders ): int {
		global $wpdb;

		$table   = $wpdb->prefix . 'wpss_reviews';
		$created = 0;

		foreach ( $orders as $index => $order ) {
			if ( ServiceOrder::STATUS_COMPLETED !== $order['status'] ) {
				continue;
			}

			$rating     = 4 + ( $index % 2 ); // 4 or 5.
			$created_at = $this->ago( ( $index * 2 ) + 1 );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$inserted = $wpdb->insert(
				$table,
				array(
					'order_id'    => $order['id'],
					'reviewer_id' => $order['customer_id'],
					'reviewee_id' => $order['vendor_id'],
					'service_id'  => $order['service_id'],
					'customer_id' => $order['customer_id'],
					'vendor_id'   => $order['vendor_id'],
					'rating'      => $rating,
					'review'      => $this->review_bodies[ $index % count( $this->review_bodies ) ],
					'status'      => Review::STATUS_APPROVED,
					'is_public'   => 1,
					'created_at'  => $created_at,
				)
			);

			if ( $inserted ) {
				++$created;
			}
		}

		return $created;
	}

	/**
	 * Seed conversations + messages for active orders.
	 *
	 * @param array<int, array{id: int, status: string, customer_id: int, vendor_id: int, service_id: int}> $orders Orders.
	 * @return array{conversations: int, messages: int}
	 */
	private function seed_conversations( array $orders ): array {
		$active_statuses = array(
			ServiceOrder::STATUS_IN_PROGRESS,
			ServiceOrder::STATUS_PENDING_APPROVAL,
			ServiceOrder::STATUS_REVISION_REQUESTED,
			ServiceOrder::STATUS_COMPLETED,
			ServiceOrder::STATUS_DELIVERED,
		);

		$conversation_count = 0;
		$message_count      = 0;

		// Muting mail is not enough: with a message delay the notice is queued and sent after the seeding.
		$mute = static fn(): bool => false;
		add_filter( 'wpss_notify_message_participants', $mute );

		foreach ( $orders as $order ) {
			if ( ! in_array( $order['status'], $active_statuses, true ) ) {
				continue;
			}

			$conversation = $this->conversations->create_direct(
				$order['customer_id'],
				$order['vendor_id'],
				__( 'Order discussion', 'wp-sell-services' ),
				$order['service_id']
			);

			if ( ! $conversation ) {
				continue;
			}

			++$conversation_count;

			// Alternate sender: buyer starts, vendor replies.
			foreach ( $this->message_snippets as $m_index => $snippet ) {
				$sender  = 0 === $m_index % 2 ? $order['customer_id'] : $order['vendor_id'];
				$message = $this->conversations->send_message(
					$conversation->id,
					$sender,
					$snippet
				);
				if ( $message ) {
					++$message_count;
				}
			}
		}

		remove_filter( 'wpss_notify_message_participants', $mute );

		return array(
			'conversations' => $conversation_count,
			'messages'      => $message_count,
		);
	}

	/**
	 * Seed buyer requests and vendor proposals.
	 *
	 * @param array<int, int>                                                  $buyers       Buyer IDs.
	 * @param array<int, array{user_id: int, blueprint: array<string, mixed>}> $vendors      Vendors.
	 * @param array<string, int>                                               $category_ids Category map.
	 * @param int                                                              $count        How many requests, 6 at most.
	 * @param array<string, string>                                            $profile      The business the demo is for.
	 * @return array{requests: int, proposals: int, ids: int[]}
	 */
	private function seed_requests_and_proposals( array $buyers, array $vendors, array $category_ids, int $count = 6, array $profile = array() ): array {
		global $wpdb;

		if ( empty( $buyers ) || empty( $vendors ) ) {
			return array(
				'requests'  => 0,
				'proposals' => 0,
				'ids'       => array(),
			);
		}

		$proposals_table = $wpdb->prefix . 'wpss_proposals';
		$category_keys   = array_keys( $category_ids );

		$request_titles = array(
			'Need a logo and brand kit for a new coffee startup',
			'Looking for a developer to build a custom booking plugin',
			'Want a technical SEO audit for a 200-page WooCommerce store',
			'Need a 90-second animated explainer for our SaaS',
			'Seeking a copywriter for a 5-page marketing website',
			'Need a Figma-to-WordPress conversion for a landing page',
		);
		$request_titles = array_slice( $this->text( array( 'requests' => $request_titles ), $profile ), 0, max( 0, $count ) );
		$ids            = array();

		$request_count  = 0;
		$proposal_count = 0;

		foreach ( $request_titles as $r_index => $title ) {
			$buyer    = $buyers[ $r_index % count( $buyers ) ];
			$category = $category_keys[ $r_index % count( $category_keys ) ];

			$post_id = wp_insert_post(
				array(
					'post_type'    => BuyerRequestPostType::POST_TYPE,
					'post_title'   => $title,
					'post_content' => 'Looking for an experienced professional. Please share relevant samples, your proposed approach, timeline, and budget. Open to ongoing collaboration for the right fit.',
					'post_status'  => 'publish',
					'post_author'  => $buyer,
					'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '-' . ( $r_index * 4 + 2 ) . ' days' ) ),
				),
				true
			);

			if ( is_wp_error( $post_id ) ) {
				continue;
			}

			update_post_meta( $post_id, '_wpss_demo_content', 1 );
			++$request_count;
			$ids[] = (int) $post_id;

			// Half the requests carry a brief file, the way a buyer attaches one,
			// so the request page and the order it converts into are exercised
			// with files, not only the empty branch (1.8.0 shipped a fatal there).
			$brief = 0 === $r_index % 2 ? $this->seed_buyer_file( $buyer, 'Request brief ' . ( $r_index + 1 ) ) : 0;
			if ( $brief ) {
				update_post_meta( $post_id, '_wpss_attachments', array( $brief ) );
				add_post_meta( $brief, '_wpss_request_id', $post_id );
				// A brief, stored as POST /media stores one: in the private store, never in uploads.
				update_post_meta( $brief, '_wpss_upload_context', 'request' );
				wpss_locate_order_file( $post_id, (string) $brief, 'request' );
			}

			$budget_min = 100 + ( $r_index * 50 );
			$budget_max = $budget_min * 3;

			update_post_meta( $post_id, '_wpss_status', BuyerRequest::STATUS_OPEN );
			update_post_meta( $post_id, '_wpss_budget_min', $budget_min );
			update_post_meta( $post_id, '_wpss_budget_max', $budget_max );
			update_post_meta( $post_id, '_wpss_deadline', gmdate( 'Y-m-d', strtotime( '+' . ( $r_index + 1 ) . ' weeks' ) ) );

			if ( isset( $category_ids[ $category ] ) ) {
				wp_set_object_terms( $post_id, array( $category_ids[ $category ] ), 'wpss_service_category' );
			}

			// Each request gets 2-3 proposals from different vendors.
			$proposal_total    = 2 + ( $r_index % 2 );
			$proposal_statuses = array(
				ProposalService::STATUS_PENDING,
				ProposalService::STATUS_ACCEPTED,
				ProposalService::STATUS_REJECTED,
				ProposalService::STATUS_WITHDRAWN,
			);

			for ( $p = 0; $p < $proposal_total; $p++ ) { // not-money: a proposal count
				$vendor = $vendors[ ( $r_index + $p ) % count( $vendors ) ];
				$status = $proposal_statuses[ ( $r_index + $p ) % count( $proposal_statuses ) ];

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$inserted = $wpdb->insert(
					$proposals_table,
					array(
						'request_id'     => $post_id,
						'vendor_id'      => $vendor['user_id'],
						'service_id'     => null,
						'cover_letter'   => sprintf(
							'Hi! I specialize in %s and would love to help with this project. I can deliver a polished result within your timeline. Here is my proposed approach and a few relevant samples.',
							strtolower( implode( ', ', $vendor['blueprint']['skills'] ) )
						),
						'proposed_price' => $budget_min + ( $p * 50 ),
						'proposed_days'  => 5 + ( $p * 2 ),
						'contract_type'  => 'fixed',
						'status'         => $status,
						'created_at'     => gmdate( 'Y-m-d H:i:s', strtotime( '-' . ( $r_index * 4 + 1 ) . ' days' ) ),
					)
				);

				if ( $inserted ) {
					++$proposal_count;
				}
			}
		}

		return array(
			'requests'  => $request_count,
			'proposals' => $proposal_count,
			'ids'       => $ids,
		);
	}

	/**
	 * Seed buyer favorites (wishlist) as user meta.
	 *
	 * Writes the canonical favorites meta (FavoritesService::META_KEY) - every
	 * surface reads and writes through FavoritesService since 1.2.0.
	 *
	 * @param array<int, int>                                                                                       $buyers   Buyer IDs.
	 * @param array<int, array{id: int, vendor_id: int, starting_price: float, delivery_days: int, revisions: int}> $services Services.
	 * @return int Number of favorite relationships created.
	 */
	private function seed_favorites( array $buyers, array $services ): int {
		if ( empty( $buyers ) || empty( $services ) ) {
			return 0;
		}

		$service_ids = wp_list_pluck( $services, 'id' );
		$created     = 0;

		foreach ( $buyers as $b_index => $buyer ) {
			// Each buyer favorites 2-4 distinct services.
			$count     = 2 + ( $b_index % 3 );
			$favorites = \WPSellServices\Services\FavoritesService::get_ids( (int) $buyer ); // A real member keeps their own.
			$had       = count( $favorites );

			for ( $i = 0; $i < $count; $i++ ) {
				$service_id = (int) $service_ids[ ( $b_index + $i ) % count( $service_ids ) ];
				if ( ! in_array( $service_id, $favorites, true ) ) {
					$favorites[] = $service_id;
				}
			}

			update_user_meta( $buyer, \WPSellServices\Services\FavoritesService::META_KEY, $favorites );
			$created += count( $favorites ) - $had;
		}

		return $created;
	}

	/**
	 * Write `order_earning` ledger credits for every completed order.
	 *
	 * The ledger (`wpss_wallet_transactions`) is the money authority every
	 * earnings surface reads. A real order completion writes this credit;
	 * seed_orders() inserts order rows directly and does not, so the ledger
	 * would show nothing for seeded history. This backfills one credit per
	 * completed order, with a per-vendor running `balance_after`, and returns
	 * the resulting available balance per vendor so withdrawals can be sized to
	 * fit (never reserving more than the vendor actually earned).
	 *
	 * @param array<int, array{id: int, status: string, vendor_id: int}> $orders Seeded orders.
	 * @return array<int, float> vendor_id => available (credited) balance.
	 */
	private function seed_wallet_ledger( array $orders ): array {
		global $wpdb;

		$table     = $wpdb->prefix . 'wpss_wallet_transactions';
		$balances  = array();
		$order_ids = array();

		foreach ( $orders as $order ) {
			if ( ServiceOrder::STATUS_COMPLETED !== $order['status'] ) {
				continue;
			}
			$order_ids[] = (int) $order['id'];
		}

		if ( ! $order_ids ) {
			return $balances;
		}

		// Idempotency. This never removed anything, so a second seeder run
		// credited every completed order AGAIN - doubling each vendor's ledger
		// and leaving balance_after values that no longer matched the running
		// total. Scoped precisely to the ledger rows this method writes
		// (reference_type 'order' for the orders being seeded), so a real
		// site's tips, milestones, adjustments and debits are untouched.
		$id_placeholders = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built from a count; ids bound via prepare().
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE type = 'order_earning' AND reference_type = 'order' AND reference_id IN ( {$id_placeholders} )",
				...$order_ids
			)
		);

		// Pull the recorded vendor earnings for the completed orders in one read.
		$orders_table = $wpdb->prefix . 'wpss_orders';
		$placeholders = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; placeholders are %d built from a count; ids passed to prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, order_number, vendor_id, vendor_earnings, currency, completed_at FROM {$orders_table} WHERE id IN ( {$placeholders} ) ORDER BY completed_at ASC, id ASC",
				...$order_ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Earnings credited inside the clearance window are NOT withdrawable, and
		// EarningsService subtracts them: available = ledger - pending - in_clearance.
		// This method used to return the GROSS credited total, so seed_withdrawals()
		// sized requests against money the vendor could not actually draw and the
		// Earnings screen then showed a withdrawal larger than the available
		// balance. Tracked separately: $balances is what was credited (used for
		// balance_after), $withdrawable is what has cleared (what is returned).
		$clearance_days = EarningsService::get_clearance_days();
		// strtotime() with no base uses the same clock strtotime( $created_at )
		// will use below, so the two sides of the comparison agree. current_time(
		// 'timestamp' ) is explicitly discouraged - it does not return a real
		// Unix timestamp - and would have skewed the cut-off by the site's offset.
		$clearance_cut = $clearance_days > 0
			? strtotime( '-' . $clearance_days . ' days' )
			: PHP_INT_MAX;
		$withdrawable  = array();

		foreach ( (array) $rows as $row ) {
			$vendor_id = (int) $row->vendor_id;
			$earnings  = round( (float) $row->vendor_earnings, wpss_get_currency_decimals() );
			if ( $earnings <= 0 ) {
				continue;
			}

			$balances[ $vendor_id ] = round( ( $balances[ $vendor_id ] ?? 0 ) + $earnings, wpss_get_currency_decimals() );
			$created_at             = $row->completed_at ? $row->completed_at : current_time( 'mysql', true );

			// Only credits OLDER than the clearance window count as withdrawable.
			if ( PHP_INT_MAX === $clearance_cut || strtotime( $created_at ) <= $clearance_cut ) {
				$withdrawable[ $vendor_id ] = round( ( $withdrawable[ $vendor_id ] ?? 0 ) + $earnings, wpss_get_currency_decimals() );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$table,
				array(
					'user_id'        => $vendor_id,
					'type'           => 'order_earning',
					'amount'         => $earnings,
					'balance_after'  => $balances[ $vendor_id ],
					'currency'       => $row->currency ? $row->currency : wpss_get_currency(),
					/* translators: %s: order number */
					'description'    => sprintf( __( 'Earning from order #%s', 'wp-sell-services' ), (string) $row->order_number ?: (string) $row->id ),
					'reference_type' => 'order',
					'reference_id'   => (int) $row->id,
					'status'         => 'completed',
					'created_at'     => $created_at,
				),
				array( '%d', '%s', '%f', '%f', '%s', '%s', '%s', '%d', '%s', '%s' )
			);
		}

		// Deliberately the CLEARED total, not $balances. Callers use this to size
		// withdrawals, and a withdrawal must be funded by money that has actually
		// cleared or the Earnings screen reserves against nothing.
		return $withdrawable;
	}

	/**
	 * Seed vendor withdrawals across pending/approved/completed/rejected states.
	 *
	 * @param array<int, array{user_id: int, blueprint: array<string, mixed>}> $vendors   Vendors.
	 * @param array<int, float>                                                $available vendor_id => credited balance from the ledger.
	 * @return int Number of withdrawals created.
	 */
	private function seed_withdrawals( array $vendors, array $available = array() ): int {
		global $wpdb;

		$table        = $wpdb->prefix . 'wpss_withdrawals';
		$ledger_table = $wpdb->prefix . 'wpss_wallet_transactions';
		$statuses     = array_keys( EarningsService::get_withdrawal_statuses() );
		$methods      = array_keys( EarningsService::get_withdrawal_methods() ) ?: array( 'bank_transfer' ); // The methods this site offers.
		$created      = 0;

		foreach ( $vendors as $index => $vendor ) {
			// Skip the newest vendor to keep the data realistic (no payouts yet).
			if ( VendorProfile::TIER_NEW === $vendor['blueprint']['tier'] ) {
				continue;
			}

			$vendor_id = (int) $vendor['user_id'];
			$balance   = round( (float) ( $available[ $vendor_id ] ?? 0 ), wpss_get_currency_decimals() );

			// A withdrawal must be funded by real ledger earnings, or the
			// Earnings screen reserves against nothing and shows a phantom
			// negative balance. Withdraw a realistic slice (up to ~60%) of what
			// the vendor has actually earned; skip vendors with too little.
			if ( $balance < 20 ) {
				continue;
			}
			$amount = round( min( $balance * 0.6, $balance - 10 ), wpss_get_currency_decimals() );
			if ( $amount < 10 ) {
				continue;
			}

			$status     = $statuses[ $index % count( $statuses ) ];
			$method     = $methods[ $index % count( $methods ) ];
			$created_at = gmdate( 'Y-m-d H:i:s', strtotime( '-' . ( $index * 7 + 5 ) . ' days' ) );
			$processed  = in_array( $status, EarningsService::get_processable_withdrawal_statuses(), true );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$inserted = $wpdb->insert(
				$table,
				array(
					'vendor_id'    => $vendor_id,
					'amount'       => $amount,
					'method'       => $method,
					'details'      => wp_json_encode( array( 'account' => 'demo@' . sanitize_title( $vendor['blueprint']['name'] ) . '.test' ) ),
					'status'       => $status,
					'is_auto'      => 0,
					'admin_note'   => EarningsService::WITHDRAWAL_REJECTED === $status ? 'Insufficient available balance at time of request.' : '',
					'processed_at' => $processed ? gmdate( 'Y-m-d H:i:s', strtotime( $created_at . ' +2 days' ) ) : null,
					'created_at'   => $created_at,
				)
			);

			if ( ! $inserted ) {
				continue;
			}
			++$created;

			// Only a COMPLETED withdrawal writes a ledger DEBIT — that is when
			// the money has actually left, matching production's mark_paid().
			// A pending or approved request is a RESERVATION: the Earnings
			// screen subtracts it from available on its own (via the withdrawals
			// table). Debiting the ledger for those too would double-count the
			// amount — reserved once by the screen, again by the ledger — and
			// drive available negative (a $81 approved withdrawal against a $54
			// balance showed -$27 "available" with a phantom refund message).
			if ( EarningsService::WITHDRAWAL_COMPLETED !== $status ) {
				continue;
			}

			$balance = round( $balance - $amount, wpss_get_currency_decimals() );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$ledger_table,
				array(
					'user_id'        => $vendor_id,
					'type'           => 'withdrawal',
					'amount'         => $amount,
					'balance_after'  => $balance,
					'currency'       => wpss_get_currency(),
					'description'    => __( 'Withdrawal to demo payout account', 'wp-sell-services' ),
					'reference_type' => 'withdrawal',
					'reference_id'   => (int) $wpdb->insert_id,
					'status'         => 'completed',
					'created_at'     => $processed ? gmdate( 'Y-m-d H:i:s', strtotime( $created_at . ' +2 days' ) ) : $created_at,
				),
				array( '%d', '%s', '%f', '%f', '%s', '%s', '%s', '%d', '%s', '%s' )
			);
		}

		return $created;
	}

	/**
	 * Recompute every seeded vendor's stored counters through the production writer.
	 *
	 * Orders and reviews went in with $wpdb->insert, which fires no order hook, so the
	 * order counters stayed at whatever the profile row was created with (Basecamp 10431939228).
	 *
	 * @param array<int, array{user_id: int}>   $vendors Seeded vendors.
	 * @param array<int, array{vendor_id: int}> $orders  Seeded orders (their vendors may be existing users).
	 * @return void
	 */
	private function refresh_vendor_stats( array $vendors, array $orders ): void {
		$vendor_ids = array_unique(
			array_merge(
				array_map( 'intval', array_column( $vendors, 'user_id' ) ),
				array_map( 'intval', array_column( $orders, 'vendor_id' ) )
			)
		);
		$service    = new \WPSellServices\Services\VendorService();

		foreach ( array_filter( $vendor_ids ) as $vendor_id ) {
			$service->update_stats( $vendor_id );
		}
	}

	/**
	 * Open a real dispute on every order seeded as disputed.
	 *
	 * Through DisputeService::open(), the production writer, so the order gets
	 * its thread, opening statement and status_before_dispute. Mail is muted:
	 * a seeder must not email its demo people.
	 *
	 * @param array<int, array{id: int, status: string, customer_id: int}> $orders Seeded orders.
	 * @return int Disputes opened.
	 */
	private function seed_disputes( array $orders ): int {
		$disputes = new DisputeService();
		$opened   = 0;

		add_filter( 'pre_wp_mail', '__return_false' );

		foreach ( $orders as $order ) {
			if ( ServiceOrder::STATUS_DISPUTED !== $order['status'] ) {
				continue;
			}

			if ( $disputes->open( (int) $order['id'], (int) $order['customer_id'], 'other', __( 'Demo dispute: the delivery does not match what we agreed.', 'wp-sell-services' ) ) ) {
				++$opened;
			} else {
				$this->log( 'Dispute not opened for order ' . $order['id'] . ': ' . $disputes->last_error() );
			}
		}

		remove_filter( 'pre_wp_mail', '__return_false' );

		return $opened;
	}

	/**
	 * Ensure a user exists with the given login + role, returning the user ID.
	 *
	 * @param string $login Login (also used to derive a demo email).
	 * @param string $name  Display name.
	 * @param string $role  Role to grant.
	 * @return int User ID, or 0 on failure.
	 */
	private function ensure_user( string $login, string $name, string $role ): int {
		$existing = get_user_by( 'login', $login );
		if ( $existing instanceof \WP_User ) {
			if ( get_user_meta( $existing->ID, '_wpss_demo_content', true ) ) {
				$existing->add_role( $role );
			}
			return (int) $existing->ID;
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_pass'    => wp_generate_password( 20, true ),
				'user_email'   => $login . '@example.test',
				'display_name' => $name,
				'first_name'   => explode( ' ', $name )[0],
				'role'         => $role,
			)
		);

		if ( is_wp_error( $user_id ) ) {
			return 0;
		}

		update_user_meta( $user_id, '_wpss_demo_content', 1 ); // So deleting the demo takes its members too.

		return (int) $user_id;
	}

	/**
	 * The 11 primary order statuses the marketplace surfaces in its UI.
	 *
	 * @return array<int, string>
	 */
	private function primary_order_statuses(): array {
		return array(
			ServiceOrder::STATUS_PENDING_PAYMENT,
			ServiceOrder::STATUS_PENDING_REQUIREMENTS,
			ServiceOrder::STATUS_IN_PROGRESS,
			ServiceOrder::STATUS_PENDING_APPROVAL,
			ServiceOrder::STATUS_REVISION_REQUESTED,
			ServiceOrder::STATUS_COMPLETED,
			ServiceOrder::STATUS_CANCELLED,
			ServiceOrder::STATUS_DISPUTED,
			ServiceOrder::STATUS_ON_HOLD,
			ServiceOrder::STATUS_LATE,
			ServiceOrder::STATUS_CANCELLATION_REQUESTED,
		);
	}

	/**
	 * Derive a believable completed-orders count from a vendor tier.
	 *
	 * @param string $tier  Vendor tier.
	 * @param int    $index Vendor index for spread.
	 * @return int
	 */
	private function tier_completed_orders( string $tier, int $index ): int {
		switch ( $tier ) {
			case VendorProfile::TIER_PRO:
				return 320 + ( $index * 12 );
			case VendorProfile::TIER_TOP_RATED:
				return 140 + ( $index * 8 );
			case VendorProfile::TIER_RISING:
				return 45 + ( $index * 5 );
			default:
				return 6 + $index;
		}
	}

	/**
	 * Attach a bundled demo image to the media library and return its ID.
	 *
	 * Images ship inside the plugin (assets/demo-media/) so the seeded
	 * marketplace is image-complete with NO network dependency - the demo is the
	 * customer's first impression and must look good on any install. A file is
	 * chosen from the matching pool deterministically by seed (square => avatars,
	 * otherwise the landscape service pool), copied into the media library, and
	 * the bundled original is left untouched. If the bundled folder is ever
	 * missing, a locally generated placeholder is used so a seed is never
	 * imageless.
	 *
	 * @param string $seed   Deterministic seed that varies which bundled file is picked.
	 * @param int    $width  Intended width (square => avatar pool; used for the placeholder fallback).
	 * @param int    $height Intended height (used for the placeholder fallback).
	 * @param int    $parent_id Parent post ID to attach to (0 for none).
	 * @param string $label  Human label used for alt text + placeholder fallback.
	 * @param string $category Service category name. A landscape image is picked
	 *                         from `services/<category-slug>-N.jpg` when such files
	 *                         ship, so a logo service does not show a field of hay;
	 *                         otherwise from the general `service-N.jpg` pool.
	 * @return int Attachment ID, or 0 when images are disabled or all paths fail.
	 */
	public function sideload_image( string $seed, int $width, int $height, int $parent_id, string $label, string $category = '' ): int {
		if ( ! $this->seed_images ) {
			return 0;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$dir = WPSS_PLUGIN_DIR . 'assets/demo-media/';

		if ( $width === $height ) {
			$files = glob( $dir . 'avatars/*.jpg' );
		} else {
			$themed = '' !== $category ? glob( $dir . 'services/' . sanitize_title( $category ) . '-*.jpg' ) : array();
			$files  = $themed ? $themed : glob( $dir . 'services/service-*.jpg' );
		}

		if ( ! empty( $files ) ) {
			sort( $files );
			$source = $files[ abs( (int) crc32( $seed ) ) % count( $files ) ];
			$tmp    = wp_tempnam( basename( $source ) );

			if ( $tmp && copy( $source, $tmp ) ) {
				$file          = array(
					'name'     => sanitize_file_name( basename( $source ) ),
					'tmp_name' => $tmp,
				);
				$attachment_id = media_handle_sideload( $file, $parent_id, $label );
				if ( is_wp_error( $attachment_id ) ) {
					if ( file_exists( $tmp ) ) {
						wp_delete_file( $tmp );
					}
				} else {
					update_post_meta( (int) $attachment_id, '_wpss_demo_content', 1 );
					return (int) $attachment_id;
				}
			}
		}

		// Bundled media missing - guarantee an image via a generated placeholder.
		return $this->generate_placeholder_image( $label, $width, $height, $parent_id );
	}

	/**
	 * Generate a simple branded placeholder image locally and attach it.
	 *
	 * Used as the offline fallback for sideload_image() so a demo seed never
	 * leaves a service, portfolio item, or vendor without an image.
	 *
	 * @param string $label  Label drawn on the placeholder + used as alt text.
	 * @param int    $width  Image width in pixels.
	 * @param int    $height Image height in pixels.
	 * @param int    $parent_id Parent post ID to attach to (0 for none).
	 * @return int Attachment ID, or 0 when GD is unavailable / insertion fails.
	 */
	private function generate_placeholder_image( string $label, int $width, int $height, int $parent_id ): int {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			return 0;
		}

		$image = imagecreatetruecolor( $width, $height );
		$bg    = imagecolorallocate(
			$image,
			60 + ( (int) crc32( $label ) % 120 ),
			70 + ( (int) crc32( $label . 'g' ) % 120 ),
			90 + ( (int) crc32( $label . 'b' ) % 120 )
		);
		imagefilledrectangle( $image, 0, 0, $width, $height, $bg );
		$white = imagecolorallocate( $image, 255, 255, 255 );
		imagestring( $image, 5, 20, (int) ( $height / 2 ) - 8, strtoupper( substr( $label, 0, 28 ) ), $white );

		$uploads  = wp_upload_dir();
		$filename = 'wpss-demo-' . md5( $label . $width . 'x' . $height ) . '.png';
		$path     = trailingslashit( $uploads['path'] ) . $filename;

		// imagedestroy() is deprecated from PHP 8.0: GD images are objects and
		// are freed automatically, so calling it is a no-op that only trips the
		// deprecation sniff.
		if ( ! imagepng( $image, $path ) ) {
			return 0;
		}

		$filetype   = wp_check_filetype( $filename, null );
		$attachment = array(
			'post_mime_type' => $filetype['type'],
			'post_title'     => $label,
			'post_status'    => 'inherit',
		);

		$attachment_id = wp_insert_attachment( $attachment, $path, $parent_id );
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			return 0;
		}

		update_post_meta( (int) $attachment_id, '_wpss_demo_content', 1 ); // First: whatever fails next, removing the demo finds it.
		require_once ABSPATH . 'wp-admin/includes/image.php'; // Each step can be its own REST request.
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $path ) );

		return (int) $attachment_id;
	}

	/**
	 * Emit a progress line through the optional logger.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	private function log( string $message ): void {
		if ( is_callable( $this->logger ) ) {
			call_user_func( $this->logger, $message );
		}
	}
}
