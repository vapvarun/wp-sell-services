<?php
/**
 * Frontend Class
 *
 * @package WPSellServices\Frontend
 * @since   1.0.0
 */

declare(strict_types=1);


namespace WPSellServices\Frontend;

use WPSellServices\Assets\ScriptRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Handles all frontend functionality.
 *
 * @since 1.0.0
 */
class Frontend {

	/**
	 * Constructor.
	 *
	 * Boots the shared shell layer (page-header component + theme-agnostic
	 * entry-title suppression) on front-end requests. Constructed from
	 * Plugin::define_frontend_hooks() during `init`, which is early enough for
	 * the `the_title` / `body_class` suppression filters to be in place before
	 * the main query renders.
	 *
	 * @since 1.2.0
	 */
	public function __construct() {
		ShellHeader::init();
	}

	/**
	 * Register frontend styles.
	 *
	 * Styles are registered globally but only enqueued on-demand
	 * when a shortcode, block, or view calls wpss_enqueue_frontend_assets().
	 *
	 * @return void
	 */
	public function enqueue_styles(): void {
		// Design system tokens (must load first). Shared registrar so the src
		// and version cannot drift between the frontend and admin.
		wpss_register_design_system();

		wp_register_style(
			'wpss-frontend',
			\WPSS_PLUGIN_URL . 'assets/css/frontend.css',
			array( 'wpss-design-system' ),
			\WPSS_VERSION
		);
		wp_style_add_data( 'wpss-frontend', 'rtl', 'replace' );
	}

	/**
	 * Register frontend scripts.
	 *
	 * Scripts are registered globally but only enqueued on-demand
	 * when a shortcode, block, or view calls wpss_enqueue_frontend_assets().
	 * Localization data is attached lazily in maybe_localize_scripts().
	 *
	 * @return void
	 */
	public function enqueue_scripts(): void {
		// Register Alpine.js (loaded in footer).
		wp_register_script(
			'wpss-alpine',
			\WPSS_PLUGIN_URL . 'assets/js/vendor/alpine.min.js',
			array(),
			'3.13.3',
			true
		);

		// Add defer attribute to Alpine.js so it waits for DOM and other scripts.
		add_filter( 'script_loader_tag', array( $this, 'add_defer_attribute' ), 10, 2 );

		// Register Lucide icon vendor library + bootstrap (Packet H: house-style).
		wp_register_script(
			'lucide',
			\WPSS_PLUGIN_URL . 'assets/js/vendor/lucide.min.js',
			array(),
			'0.460.0',
			true
		);

		wp_register_script(
			'wpss-icons',
			\WPSS_PLUGIN_URL . 'assets/js/wpss-icons.js',
			array( 'lucide' ),
			\WPSS_VERSION,
			true
		);
		wp_set_script_translations( 'wpss-icons', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

		// UX primitives (form errors, autosave indicator) — dependency-free
		// helpers used by the wizard, profile editor, and any future form UI.
		wp_register_script(
			'wpss-ux-primitives',
			\WPSS_PLUGIN_URL . 'assets/js/components/wpss-ux-primitives.js',
			array(),
			\WPSS_VERSION,
			true
		);
		wp_set_script_translations( 'wpss-ux-primitives', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

		wp_register_script(
			'wpss-frontend',
			\WPSS_PLUGIN_URL . 'assets/js/frontend.js',
			array( 'jquery', 'wpss-alpine', 'wpss-icons', 'wpss-ux-primitives', ScriptRegistry::HANDLE_UI ),
			\WPSS_VERSION,
			true
		);
		wp_set_script_translations( 'wpss-frontend', 'wp-sell-services', \WPSS_PLUGIN_DIR . 'languages' );

		// Realtime (WebSocket) client — vendored pusher-js + thin bridge.
		// Registered always, enqueued only when realtime is enabled and the
		// user is logged in (see enqueue_realtime_script()).
		wp_register_script(
			'wpss-pusher',
			\WPSS_PLUGIN_URL . 'assets/js/vendor/pusher.min.js',
			array(),
			'8.4.0',
			true
		);

		// wpss-ui is otherwise only registered by the dashboard, so on any other
		// page the realtime script's dependency on it would go unmet and
		// WordPress would silently drop realtime entirely. Registering is
		// idempotent, so this simply guarantees the handle exists wherever
		// realtime runs.
		ScriptRegistry::register_ui();

		ScriptRegistry::register(
			'wpss-realtime',
			'assets/js/wpss-realtime.js',
			// wpss-ui provides window.wpssToast, which is how a realtime event
			// becomes something the user can actually see.
			array( 'wpss-pusher', ScriptRegistry::HANDLE_UI )
		);

		$this->enqueue_realtime_script();

		// Localize only when the script is actually enqueued.
		add_action( 'wp_footer', array( $this, 'maybe_localize_scripts' ), 1 );
	}

	/**
	 * Enqueue the realtime client when realtime is enabled and the user is
	 * logged in.
	 *
	 * The localized config is the NON-SENSITIVE client config only
	 * ({@see \WPSellServices\Services\RealtimeService::get_client_config()})
	 * plus the current user ID and a REST nonce for the private-channel
	 * auth endpoint. The app secret never reaches the browser.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	private function enqueue_realtime_script(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$realtime = new \WPSellServices\Services\RealtimeService();
		if ( ! $realtime->is_enabled() ) {
			return;
		}

		wp_enqueue_script( 'wpss-realtime' );
		wp_localize_script(
			'wpss-realtime',
			'wpssRealtime',
			array_merge(
				$realtime->get_client_config(),
				array(
					'userId'    => get_current_user_id(),
					'restNonce' => wp_create_nonce( 'wp_rest' ),
					'i18n'      => array(
						'notification' => __( 'You have a new notification.', 'wp-sell-services' ),
						'message'      => __( 'You have a new message.', 'wp-sell-services' ),
					),
				)
			)
		);
	}

	/**
	 * Localize frontend scripts only when they are enqueued.
	 *
	 * @return void
	 */
	public function maybe_localize_scripts(): void {
		if ( ! wp_script_is( 'wpss-frontend', 'enqueued' ) ) {
			return;
		}

		// Legacy 'wpss' for backward compatibility.
		wp_localize_script(
			'wpss-frontend',
			'wpss',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'restUrl'   => rest_url( 'wpss/v1/' ),
				'nonce'     => wp_create_nonce( 'wpss_frontend_nonce' ),
				'restNonce' => wp_create_nonce( 'wp_rest' ),
			)
		);

		$wpss_dispute_days = wpss_post_completion_dispute_days();
		$wpss_dispute_note = $wpss_dispute_days
			/* translators: %d: number of days. */
			? sprintf( _n( 'If something is wrong, you can still open a dispute for %d day.', 'If something is wrong, you can still open a dispute for %d days.', $wpss_dispute_days, 'wp-sell-services' ), $wpss_dispute_days )
			: '';

		// Primary 'wpssData' object used by frontend.js.
		$cart_count = is_user_logged_in() ? wpss_get_cart_count( get_current_user_id() ) : 0;

		wp_localize_script(
			'wpss-frontend',
			'wpssData',
			array(
				'ajaxUrl'               => admin_url( 'admin-ajax.php' ),
				'apiUrl'                => rest_url( 'wpss/v1/' ),
				// The site's own sign-in address. frontend.js reads this for a
				// logged-out click on the favourite heart; it was never sent,
				// so the script fell back to /wp-login.php (Basecamp 10352980066).
				'loginUrl'              => wp_login_url(),
				'nonce'                 => wp_create_nonce( 'wpss_proposal_action' ),
				'proposalNonce'         => wp_create_nonce( 'wpss_proposal_action' ),
				'orderNonce'            => wp_create_nonce( 'wpss_order_action' ),
				'contactNonce'          => wp_create_nonce( 'wpss_service_nonce' ),
				'serviceNonce'          => wp_create_nonce( 'wpss_service_nonce' ),
				'messageNonce'          => wp_create_nonce( 'wpss_message_nonce' ),
				'sendMessageNonce'      => wp_create_nonce( 'wpss_send_message' ),
				'restNonce'             => wp_create_nonce( 'wp_rest' ),
				'pollingInterval'       => 10000,
				'cartCount'             => $cart_count,
				'checkoutUrl'           => wpss_get_checkout_base_url(),
				'cartNonce'             => wp_create_nonce( 'wpss_cart_nonce' ),
				'declineExtensionNonce' => wp_create_nonce( 'wpss_decline_extension' ),
				/**
				 * Extra pixels to add above every sticky WPSS surface.
				 *
				 * The frontend script measures whatever is actually pinned to the
				 * top of the viewport (admin bar + theme header) and writes the
				 * total into `--wpss-sticky-top`. That covers themes whose header is
				 * a real fixed/sticky element, which is nearly all of them.
				 *
				 * This filter is the escape hatch for the rest: a header positioned
				 * by transform, one rendered inside a shadow root, or a floating
				 * toolbar from another plugin that the measurement cannot see. The
				 * value is ADDED to the measurement, not a replacement for it.
				 *
				 * @since 1.6.0
				 *
				 * @param int $offset Extra offset in pixels. Default 0.
				 */
				'stickyTopOffset'       => (int) apply_filters( 'wpss_sticky_top_offset', 0 ),
				'i18n'                  => array(
					'loading'                        => __( 'Loading...', 'wp-sell-services' ),
					'error'                          => __( 'An error occurred. Please try again.', 'wp-sell-services' ),
					'tipAmountRequired'              => __( 'Enter a tip amount greater than zero.', 'wp-sell-services' ),
					'tipRedirecting'                 => __( 'Redirecting to payment…', 'wp-sell-services' ),
					'tipFailed'                      => __( 'Could not start tip flow. Please try again.', 'wp-sell-services' ),
					'ajaxError'                      => __( 'An error occurred. Please try again.', 'wp-sell-services' ),
					'accept'                         => __( 'Accept', 'wp-sell-services' ),
					'seeChanges'                     => __( 'See the changes', 'wp-sell-services' ),
					/* translators: {total} is the formatted price, filled in by the script. */
					'confirmAcceptFixedProposal'     => __( 'Accept this fixed-price proposal ({total})?', 'wp-sell-services' ),
					/* translators: {phases} is the number of milestone phases, {total} the formatted price; both are filled by the script. */
					'confirmAcceptMilestoneProposal' => __( 'Accept this {phases}-phase milestone plan ({total} total)?', 'wp-sell-services' ),
					'milestoneLockstepNote'          => __( 'You pay each phase as the vendor finishes the one before it. No parent payment: every phase is its own payment.', 'wp-sell-services' ),
					'milestonePhaseRequired'         => __( 'Add at least one milestone phase.', 'wp-sell-services' ),
					'milestonePhaseInvalid'          => __( 'Each phase needs a title and an amount greater than zero.', 'wp-sell-services' ),
					'sendMessage'                    => __( 'Send', 'wp-sell-services' ),
					'uploadFile'                     => __( 'Upload file', 'wp-sell-services' ),
					'confirmTitle'                   => __( 'Are you sure?', 'wp-sell-services' ),
					'submitting'                     => __( 'Submitting…', 'wp-sell-services' ),
					'saved'                          => __( 'Saved', 'wp-sell-services' ),
					'disputeEscalateConfirm'         => __( 'Ask a site administrator to review this dispute and decide it? You and the other party can keep adding messages while they look at it.', 'wp-sell-services' ),
					'disputeEscalateBtn'             => __( 'Ask for a reviewer', 'wp-sell-services' ),
					'disputeCancelConfirm'           => __( 'Withdraw this dispute? The order goes back to where it was, with no refund and no decision recorded. You can open a new dispute later if you need to.', 'wp-sell-services' ),
					'disputeCancelBtn'               => __( 'Withdraw dispute', 'wp-sell-services' ),
					'disputeReasonPrompt'            => __( 'Briefly, what would you like the reviewer to look at?', 'wp-sell-services' ),
					'processing'                     => __( 'Processing...', 'wp-sell-services' ),
					'proposalDescriptionRequired'    => __( 'Please provide a proposal description.', 'wp-sell-services' ),
					'proposalPriceRequired'          => __( 'Please enter a valid price.', 'wp-sell-services' ),
					'proposalDeliveryRequired'       => __( 'Please enter delivery time in days.', 'wp-sell-services' ),
					'proposalSubmitted'              => __( 'Proposal submitted successfully!', 'wp-sell-services' ),
					'proposalFailed'                 => __( 'Failed to submit proposal.', 'wp-sell-services' ),
					'confirmAcceptProposal'          => __( 'Accept this proposal and create an order?', 'wp-sell-services' ),
					'rejectProposalReason'           => __( 'Reason for declining (optional):', 'wp-sell-services' ),
					'confirmWithdrawProposal'        => __( 'Withdraw this proposal?', 'wp-sell-services' ),
					'messageFailed'                  => __( 'Failed to send message.', 'wp-sell-services' ),
					'revisionRequired'               => __( 'Please describe what changes you need.', 'wp-sell-services' ),
					'confirmAcceptOrder'             => __( 'Are you sure you want to accept this order?', 'wp-sell-services' ),
					'confirmStartOrder'              => __( 'Are you sure you want to start working on this order?', 'wp-sell-services' ),
					'confirmDeliverOrder'            => __( 'Are you sure you want to mark this order as delivered?', 'wp-sell-services' ),
					'confirmCompleteOrder'           => trim( __( 'Accept this delivery? The seller will be paid, and you can no longer ask for changes.', 'wp-sell-services' ) . ' ' . $wpss_dispute_note ),
					'acceptDelivery'                 => __( 'Accept delivery', 'wp-sell-services' ),
					'confirmAcceptCancellation'      => __( 'Are you sure you want to accept this cancellation request? The order will be cancelled.', 'wp-sell-services' ),
					'confirmRejectCancellation'      => __( 'Are you sure you want to dispute this cancellation? The order will be escalated for admin review.', 'wp-sell-services' ),
					'promptReject'                   => __( 'Please provide a reason for declining:', 'wp-sell-services' ),
					'promptCancel'                   => __( 'Please provide a reason for cancellation:', 'wp-sell-services' ),
					'promptDispute'                  => __( 'Please describe your issue:', 'wp-sell-services' ),
					'promptDefault'                  => __( 'Please provide details:', 'wp-sell-services' ),
					'actionFailed'                   => __( 'Action failed. Please try again.', 'wp-sell-services' ),
					'loadMoreReviews'                => __( 'Load more reviews', 'wp-sell-services' ),
					'reviewsFailed'                  => __( 'Failed to load reviews.', 'wp-sell-services' ),
					'addedToCart'                    => __( 'Added to cart!', 'wp-sell-services' ),
					'cartFailed'                     => __( 'Failed to add to cart.', 'wp-sell-services' ),
					'deliveryRequired'               => __( 'Please provide a delivery message.', 'wp-sell-services' ),
					'deliverySubmitted'              => __( 'Delivery submitted successfully!', 'wp-sell-services' ),
					'deliveryFailed'                 => __( 'Failed to submit delivery.', 'wp-sell-services' ),
					'reviewSubmitted'                => __( 'Review submitted successfully!', 'wp-sell-services' ),
					'reviewFailed'                   => __( 'Failed to submit review.', 'wp-sell-services' ),
					'disputeOpened'                  => __( 'Dispute opened successfully. Our team will review your case.', 'wp-sell-services' ),
					'disputeFailed'                  => __( 'Failed to open dispute.', 'wp-sell-services' ),
					'revisionSubmitted'              => __( 'Revision requested successfully!', 'wp-sell-services' ),
					'revisionFailed'                 => __( 'Failed to request revision.', 'wp-sell-services' ),
					'vendorRegistered'               => __( 'Application submitted successfully!', 'wp-sell-services' ),
					'sellerResponse'                 => __( 'Vendor response:', 'wp-sell-services' ),
					'justNow'                        => __( 'Just now', 'wp-sell-services' ),
					'confirm'                        => __( 'Confirm', 'wp-sell-services' ),
					'withdraw'                       => __( 'Withdraw', 'wp-sell-services' ),
					'decline'                        => __( 'Decline', 'wp-sell-services' ),
					'confirmDeclineExtension'        => __( 'Decline this extra-work quote?', 'wp-sell-services' ),
					'declineFailed'                  => __( 'Could not decline.', 'wp-sell-services' ),
					'cancel'                         => __( 'Cancel', 'wp-sell-services' ),
					'submit'                         => __( 'Submit', 'wp-sell-services' ),
					'promptRequired'                 => __( 'Please provide a response.', 'wp-sell-services' ),
					'describeDelivery'               => __( 'Describe your delivery:', 'wp-sell-services' ),
					'deliveryPlaceholder'            => __( 'Describe what you are delivering...', 'wp-sell-services' ),
					'skipRequirementsConfirm'        => __( 'You can submit requirements later. Continue to checkout?', 'wp-sell-services' ),
					'continue'                       => __( 'Continue', 'wp-sell-services' ),
					'enterReason'                    => __( 'Enter your reason...', 'wp-sell-services' ),
					// Image lightbox — the dialog label and its control names.
					'imagePreview'                   => __( 'Image preview', 'wp-sell-services' ),
					'close'                          => __( 'Close', 'wp-sell-services' ),
					'previousImage'                  => __( 'Previous image', 'wp-sell-services' ),
					'nextImage'                      => __( 'Next image', 'wp-sell-services' ),
					// UX primitives — autosave indicator labels.
					'autosaveSaving'                 => __( 'Saving…', 'wp-sell-services' ),
					'autosaveSaved'                  => __( 'Saved', 'wp-sell-services' ),
					'autosaveError'                  => __( 'Save failed', 'wp-sell-services' ),
					// UX primitives — form-level error summary heading.
					'formErrorSummaryTitle'          => __( 'Please fix the following:', 'wp-sell-services' ),
					// Favourites. frontend.js has always read these keys, and none of
					// them were ever sent -- the English fallbacks in the JS stood in
					// silently, so every string the favourites feature shows was
					// untranslatable in every locale. Sending them is the fix; the
					// fallbacks are removed in the same change.
					'favoriteSaved'                  => __( 'Saved to favorites', 'wp-sell-services' ),
					'favoriteRemoved'                => __( 'Removed from favorites.', 'wp-sell-services' ),
					'favoriteFailed'                 => __( 'Could not update favorites. Please try again.', 'wp-sell-services' ),
					'favoriteSaveLabel'              => __( 'Save to favorites', 'wp-sell-services' ),
					'favoriteSavedLabel'             => __( 'Saved to favorites', 'wp-sell-services' ),
					'favoriteAddLabel'               => __( 'Add to favorites', 'wp-sell-services' ),
					'favoriteRemoveLabel'            => __( 'Remove from favorites', 'wp-sell-services' ),
				),
			)
		);
	}

	/**
	 * Add defer attribute to Alpine.js only.
	 *
	 * Alpine must load with defer so it waits for other scripts (like service-wizard)
	 * to define their x-data functions before Alpine auto-initializes.
	 *
	 * @param string $tag    Script tag HTML.
	 * @param string $handle Script handle.
	 * @return string Modified script tag.
	 */
	public function add_defer_attribute( string $tag, string $handle ): string {
		// Only defer Alpine - other scripts should run immediately to register functions.
		if ( 'wpss-alpine' === $handle && strpos( $tag, 'defer' ) === false ) {
			$tag = str_replace( ' src', ' defer src', $tag );
		}

		return $tag;
	}

	/**
	 * Render floating mini-cart indicator in footer.
	 *
	 * Shows a cart icon with item count that persists across page navigations.
	 * Hidden when cart is empty. Updated via JS after add-to-cart AJAX calls.
	 *
	 * @return void
	 */
	public function render_mini_cart(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		// Hide standalone mini-cart when a non-standalone adapter (e.g. WooCommerce) is active.
		$adapter = wpss_get_ecommerce_adapter();
		if ( $adapter && 'standalone' !== $adapter->get_id() ) {
			return;
		}

		// Not on a surface that already owns the purchase action. The button is
		// fixed to the bottom-right of the viewport while these pages pin a card
		// to the right rail, so on a theme whose content column runs close to the
		// viewport edge (Reign at ~1250px puts the card's right edge at 1177 and
		// the button's left at 1173) the button lands on top of that card. It was
		// reported on the single service as a stray circular element clipping the
		// add-ons row; the same collision hits the About the Seller card on
		// checkout. On all of these the buyer is already holding the cart - the
		// packages widget, the cart page, the checkout form - so the floating
		// shortcut is redundant exactly where it does damage. See Basecamp
		// 10285949893.
		/**
		 * Filter whether the floating mini-cart renders on the current request.
		 *
		 * Defaults to false on a single service, where the packages widget and
		 * the Continue CTA already own the purchase action. An owner whose menu
		 * carries no cart or checkout link can switch it back on here rather
		 * than leaving buyers with items and no way back to them.
		 *
		 * @since 1.7.1
		 *
		 * @param bool $show Whether to render the floating mini-cart.
		 */
		$owns_cart_action = is_singular( 'wpss_service' )
			|| wpss_is_page( 'checkout' )
			|| wpss_is_page( 'cart' )
			|| (bool) get_query_var( 'wpss_checkout' )
			|| (bool) get_query_var( 'wpss_pay_order' );

		if ( ! apply_filters( 'wpss_show_mini_cart', ! $owns_cart_action ) ) {
			return;
		}

		$cart_count = wpss_get_cart_count( get_current_user_id() );

		if ( $cart_count > 0 ) {
			wpss_enqueue_frontend_assets();
		}

		$hidden       = 0 === $cart_count ? ' style="display:none;"' : '';
		$checkout_url = wpss_get_cart_url();
		?>
		<div id="wpss-mini-cart" class="wpss-mini-cart"<?php echo $hidden; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<a href="<?php echo esc_url( $checkout_url ); ?>" class="wpss-mini-cart-link" title="<?php esc_attr_e( 'View cart', 'wp-sell-services' ); ?>">
				<i data-lucide="shopping-cart" class="wpss-icon wpss-icon--lg wpss-mini-cart-icon" aria-hidden="true"></i>
				<span class="screen-reader-text"><?php esc_html_e( 'View cart, items:', 'wp-sell-services' ); ?></span>
				<span class="wpss-cart-count"><?php echo esc_html( (string) $cart_count ); ?></span>
			</a>
		</div>
		<?php
	}
}
