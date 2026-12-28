<?php
/**
 * Template: Buyer Request Card
 *
 * Displays a buyer request card in archive/list views.
 *
 * Override this template by copying to:
 * yourtheme/wp-sell-services/content-request-card.php
 *
 * Available hooks:
 * - wpss_before_request_card - Before card wrapper
 * - wpss_request_card_header - After buyer info in header
 * - wpss_request_card_meta - After skills display
 * - wpss_request_card_footer - Inside footer, before actions
 * - wpss_after_request_card - After card wrapper
 *
 * Available filters:
 * - wpss_request_card_classes - Modify card CSS classes
 *
 * @package WPSellServices\Templates
 * @since   1.0.0
 * @version 2.0.0
 */

defined( 'ABSPATH' ) || exit;

/*
 * Display toggles from the Buyer Requests block. Absent means show - the archive,
 * the shortcode and a theme override including this file directly render as before.
 */
$wpss_show_budget   = ! isset( $wpss_show_budget ) || $wpss_show_budget;
$wpss_show_deadline = ! isset( $wpss_show_deadline ) || $wpss_show_deadline;
$wpss_show_offers   = ! isset( $wpss_show_offers ) || $wpss_show_offers;

$request_id         = get_the_ID();
$buyer_id           = (int) get_post_field( 'post_author', $request_id );
$buyer              = get_userdata( $buyer_id );
$request_status_raw = get_post_meta( $request_id, '_wpss_status', true );
$request_status     = $request_status_raw ? $request_status_raw : 'open';
$budget_min         = (float) get_post_meta( $request_id, '_wpss_budget_min', true );
$budget_max         = (float) get_post_meta( $request_id, '_wpss_budget_max', true );
$delivery_days      = (int) get_post_meta( $request_id, '_wpss_delivery_days', true );
$expires_at         = get_post_meta( $request_id, '_wpss_expires_at', true );
$proposal_count     = ( new \WPSellServices\Services\BuyerRequestService() )->get_proposal_count( $request_id );
$skills_raw         = get_post_meta( $request_id, '_wpss_skills_required', true );
$skills             = $skills_raw ? $skills_raw : array();
$categories         = wp_get_post_terms( $request_id, 'wpss_service_category', array( 'fields' => 'names' ) );

// Filter card classes.
$card_classes = apply_filters( 'wpss_request_card_classes', array( 'wpss-request-card' ), $request_id );

// Format budget display.
// Budget is a pre-purchase estimate, so it goes through wpss_request_budget_html()
// (wpss_catalog_price_html under the hood: it carries data-wbcom-amount so the
// display-currency switcher can convert it in the browser). HTML from here on, so
// the 'Negotiable' fallback is escaped at assignment and the echo sites pass it
// through wp_kses_post() instead of esc_html().
$budget_display = wpss_request_budget_html( (float) $budget_min, (float) $budget_max );
if ( '' === $budget_display ) {
	$budget_display = esc_html__( 'Negotiable', 'wp-sell-services' );
}

// Calculate time remaining.
//
// $has_time_left carries the FACT; $time_remaining carries the LABEL. They are
// separate on purpose: the countdown badge used to be gated on
// `'Expired' !== $time_remaining`, comparing a translated string to an English
// literal, so on every non-English site the test passed and already-expired
// requests rendered a clock badge reading "Expired".
$time_remaining = '';
$has_time_left  = false;
if ( $expires_at ) {
	$expires_timestamp = strtotime( $expires_at );
	$now               = time();
	$diff              = $expires_timestamp - $now;

	if ( $diff > 0 ) {
		$has_time_left = true;
		$days          = floor( $diff / DAY_IN_SECONDS );
		$hours         = floor( ( $diff % DAY_IN_SECONDS ) / HOUR_IN_SECONDS );

		if ( $days > 0 ) {
			/* translators: %d: number of days */
			$time_remaining = sprintf( _n( '%d day left', '%d days left', $days, 'wp-sell-services' ), $days );
		} else {
			/* translators: %d: number of hours */
			$time_remaining = sprintf( _n( '%d hour left', '%d hours left', $hours, 'wp-sell-services' ), $hours );
		}
	} else {
		$time_remaining = __( 'Expired', 'wp-sell-services' );
	}
}
?>

<?php
/**
 * Hook: wpss_before_request_card
 *
 * Fires before the request card wrapper.
 *
 * @since 1.0.0
 *
 * @param int $request_id Request post ID.
 */
do_action( 'wpss_before_request_card', $request_id );
?>

<article <?php post_class( $card_classes ); ?>>
	<div class="wpss-request-card__header">
		<div class="wpss-request-card__buyer">
			<img src="<?php echo esc_url( get_avatar_url( $buyer_id, array( 'size' => 40 ) ) ); ?>"
				alt="<?php echo esc_attr( $buyer ? $buyer->display_name : '' ); ?>"
				class="wpss-request-card__buyer-avatar">
			<div class="wpss-request-card__buyer-info">
				<span class="wpss-request-card__buyer-name">
					<?php echo esc_html( wpss_get_member_display_name( (int) ( $buyer->ID ?? 0 ), __( 'Anonymous', 'wp-sell-services' ) ) ); ?>
				</span>
				<span class="wpss-request-card__date">
					<?php
					printf(
						/* translators: %s: human readable time difference */
						esc_html__( 'Posted %s ago', 'wp-sell-services' ),
						esc_html( human_time_diff( (int) get_post_timestamp(), time() ) )
					);
					?>
				</span>
			</div>
		</div>

		<?php
		/*
		 * Every assigned category, not just $categories[0]. A request filed under
		 * three categories was only discoverable under the first one, and the card
		 * misreported its scope. Capped and overflowed the same way the skills
		 * chips below are, so a request with many terms cannot blow out the card.
		 * See Basecamp 10286357906.
		 */
		?>
		<?php if ( ! empty( $categories ) ) : ?>
			<span class="wpss-request-card__categories">
				<?php foreach ( array_slice( $categories, 0, 3 ) as $wpss_category ) : ?>
					<span class="wpss-request-card__category"><?php echo esc_html( $wpss_category ); ?></span>
				<?php endforeach; ?>
				<?php if ( count( $categories ) > 3 ) : ?>
					<span class="wpss-request-card__category wpss-request-card__category--more">
						<?php
						printf(
							/* translators: %d: number of additional categories */
							esc_html__( '+%d more', 'wp-sell-services' ),
							count( $categories ) - 3
						);
						?>
					</span>
				<?php endif; ?>
			</span>
		<?php endif; ?>

		<?php
		/**
		 * Hook: wpss_request_card_header
		 *
		 * Fires after buyer info in the header area.
		 *
		 * @since 1.0.0
		 *
		 * @param int $request_id Request post ID.
		 */
		do_action( 'wpss_request_card_header', $request_id );
		?>
	</div>

	<div class="wpss-request-card__body">
		<h3 class="wpss-request-card__title">
			<a href="<?php the_permalink(); ?>"><?php the_title(); ?></a>
		</h3>

		<div class="wpss-request-card__excerpt">
			<?php echo wp_kses_post( wp_trim_words( get_the_content(), 40, '...' ) ); ?>
		</div>

		<?php if ( ! empty( $skills ) ) : ?>
			<div class="wpss-request-card__skills">
				<?php foreach ( array_slice( $skills, 0, 5 ) as $skill ) : ?>
					<span class="wpss-request-card__skill"><?php echo esc_html( $skill ); ?></span>
				<?php endforeach; ?>
				<?php if ( count( $skills ) > 5 ) : ?>
					<span class="wpss-request-card__skill wpss-request-card__skill--more">
						<?php
						printf(
							/* translators: %d: number of additional skills */
							esc_html__( '+%d more', 'wp-sell-services' ),
							count( $skills ) - 5
						);
						?>
					</span>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php
		/**
		 * Hook: wpss_request_card_meta
		 *
		 * Fires after skills display, useful for custom metadata.
		 *
		 * @since 1.0.0
		 *
		 * @param int $request_id Request post ID.
		 */
		do_action( 'wpss_request_card_meta', $request_id );
		?>
	</div>

	<div class="wpss-request-card__footer">
		<?php
		/**
		 * Hook: wpss_request_card_footer
		 *
		 * Fires inside footer area, before meta items and actions.
		 *
		 * @since 1.0.0
		 *
		 * @param int $request_id Request post ID.
		 */
		do_action( 'wpss_request_card_footer', $request_id );
		?>
		<div class="wpss-request-card__meta">
			<?php if ( $wpss_show_budget ) : ?>
			<div class="wpss-request-card__meta-item">
				<span class="wpss-request-card__meta-label"><?php esc_html_e( 'Budget', 'wp-sell-services' ); ?></span>
				<span class="wpss-request-card__meta-value"><?php echo wp_kses_post( $budget_display ); ?></span>
			</div>
			<?php endif; ?>

			<?php
			// The buyer's deadline, as the Post a Request form asks for it. This
			// showed "Delivery 14 days" - the days to the deadline frozen at
			// posting, which never counted down (Basecamp 10337197376). A request
			// posted without a date keeps its day count.
			?>
			<?php if ( $wpss_show_deadline && ( $expires_at || $delivery_days ) ) : ?>
				<div class="wpss-request-card__meta-item">
					<span class="wpss-request-card__meta-label"><?php echo esc_html( $expires_at ? __( 'Open until', 'wp-sell-services' ) : __( 'Needed within', 'wp-sell-services' ) ); ?></span>
					<span class="wpss-request-card__meta-value">
						<?php
						if ( $expires_at ) {
							echo esc_html( wpss_date_label( $expires_at ) );
						} else {
							printf(
								/* translators: %d: number of days */
								esc_html( _n( '%d day', '%d days', $delivery_days, 'wp-sell-services' ) ),
								esc_html( $delivery_days )
							);
						}
						?>
					</span>
				</div>
			<?php endif; ?>

			<?php if ( $wpss_show_offers ) : ?>
			<div class="wpss-request-card__meta-item">
				<span class="wpss-request-card__meta-label"><?php esc_html_e( 'Proposals', 'wp-sell-services' ); ?></span>
				<span class="wpss-request-card__meta-value"><?php echo esc_html( number_format_i18n( $proposal_count ) ); ?></span>
			</div>
			<?php endif; ?>
		</div>

		<div class="wpss-request-card__actions">
			<?php if ( $wpss_show_deadline && $has_time_left ) : ?>
				<span class="wpss-request-card__expires">
					<i data-lucide="clock" class="wpss-icon wpss-icon--sm wpss-request-card__expires-icon" aria-hidden="true"></i>
					<?php echo esc_html( $time_remaining ); ?>
				</span>
			<?php endif; ?>

			<?php // A visitor is told what it takes, as on the request page itself (Basecamp 10337197376). ?>
			<?php if ( is_user_logged_in() ) : ?>
				<?php
				// Send Proposal only where the request page offers it: a vendor who is not the buyer, on an
				// open request. The owner, a non-vendor and a suspended vendor get the request itself
				// (Basecamp 10549300372).
				$wpss_viewer      = get_current_user_id();
				$wpss_can_propose = wpss_is_vendor( $wpss_viewer ) && $wpss_viewer !== $buyer_id
					&& 'open' === $request_status && ! ( $expires_at && strtotime( $expires_at ) < time() )
					&& 'suspended' !== wpss_get_vendor_status( $wpss_viewer );
				?>
				<a href="<?php the_permalink(); ?>" class="wpss-btn wpss-btn--primary wpss-btn--sm">
					<?php echo $wpss_can_propose ? esc_html__( 'Send proposal', 'wp-sell-services' ) : esc_html__( 'View request', 'wp-sell-services' ); ?>
				</a>
			<?php else : ?>
				<a href="<?php echo esc_url( wp_login_url( get_permalink() ) ); ?>" class="wpss-btn wpss-btn--primary wpss-btn--sm">
					<?php esc_html_e( 'Sign in to send a proposal', 'wp-sell-services' ); ?>
				</a>
			<?php endif; ?>
		</div>
	</div>

	<?php
	/**
	 * Hook: wpss_after_request_card
	 *
	 * Fires after the request card wrapper closes.
	 *
	 * @since 1.0.0
	 *
	 * @param int $request_id Request post ID.
	 */
	do_action( 'wpss_after_request_card', $request_id );
	?>
</article>
