<?php
/**
 * Buyer Request Metabox
 *
 * Custom metabox for Buyer Request post type.
 *
 * @package WPSellServices\Admin\Metaboxes
 * @since   1.0.0
 */

declare(strict_types=1);

namespace WPSellServices\Admin\Metaboxes;

use WPSellServices\PostTypes\BuyerRequestPostType;
use WPSellServices\Services\BuyerRequestService;
use WPSellServices\Services\ProposalService;

defined( 'ABSPATH' ) || exit;

/**
 * BuyerRequestMetabox class.
 *
 * @since 1.0.0
 */
class BuyerRequestMetabox {

	/**
	 * Initialize metabox.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'add_meta_boxes', array( $this, 'register_metaboxes' ) );
		add_action( 'save_post_' . BuyerRequestPostType::POST_TYPE, array( $this, 'save_meta' ), 10, 2 );
	}

	/**
	 * Register metaboxes.
	 *
	 * @return void
	 */
	public function register_metaboxes(): void {
		add_meta_box(
			'wpss_request_details',
			__( 'Request details', 'wp-sell-services' ),
			array( $this, 'render_details_metabox' ),
			BuyerRequestPostType::POST_TYPE,
			'normal',
			'high'
		);

		add_meta_box(
			'wpss_request_proposals',
			__( 'Proposals', 'wp-sell-services' ),
			array( $this, 'render_proposals_metabox' ),
			BuyerRequestPostType::POST_TYPE,
			'normal',
			'default'
		);

		add_meta_box(
			'wpss_request_attachments',
			__( 'Attachments', 'wp-sell-services' ),
			array( $this, 'render_attachments_metabox' ),
			BuyerRequestPostType::POST_TYPE,
			'side',
			'default'
		);
	}

	/**
	 * Render request details metabox.
	 *
	 * @param \WP_Post $post Post object.
	 * @return void
	 */
	public function render_details_metabox( \WP_Post $post ): void {
		wp_nonce_field( 'wpss_request_meta', 'wpss_request_nonce' );

		$status        = get_post_meta( $post->ID, '_wpss_status', true ) ?: BuyerRequestService::STATUS_OPEN;
		$budget_type   = get_post_meta( $post->ID, '_wpss_budget_type', true ) ?: BuyerRequestService::BUDGET_FIXED;
		$budget_min    = get_post_meta( $post->ID, '_wpss_budget_min', true );
		$budget_max    = get_post_meta( $post->ID, '_wpss_budget_max', true );
		$delivery_days = get_post_meta( $post->ID, '_wpss_delivery_days', true );
		$expires_at    = get_post_meta( $post->ID, '_wpss_expires_at', true );
		$skills        = get_post_meta( $post->ID, '_wpss_skills_required', true ) ?: array();
		?>
		<table class="form-table wpss-metabox-table">
			<tr>
				<th><label for="wpss_status"><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></label></th>
				<td>
					<select id="wpss_status" name="wpss_status">
						<?php foreach ( BuyerRequestService::get_statuses() as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $status, $key ); ?>>
								<?php echo esc_html( $label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th><label for="wpss_budget_type"><?php esc_html_e( 'Budget type', 'wp-sell-services' ); ?></label></th>
				<td>
					<select id="wpss_budget_type" name="wpss_budget_type">
						<?php foreach ( BuyerRequestService::get_budget_types() as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $budget_type, $key ); ?>>
								<?php echo esc_html( $label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th><span class="wpss-field-group-label"><?php esc_html_e( 'Budget amount', 'wp-sell-services' ); ?></span></th>
				<td>
					<label for="wpss_budget_min">
						<?php esc_html_e( 'Min:', 'wp-sell-services' ); ?>
						<input type="number" id="wpss_budget_min" name="wpss_budget_min"
								value="<?php echo esc_attr( $budget_min ); ?>"
								min="0" step="<?php echo esc_attr( wpss_get_price_input_attrs()['step'] ); ?>" class="small-text">
					</label>
					<label for="wpss_budget_max" style="margin-left: 10px;">
						<?php esc_html_e( 'Max:', 'wp-sell-services' ); ?>
						<input type="number" id="wpss_budget_max" name="wpss_budget_max"
								value="<?php echo esc_attr( $budget_max ); ?>"
								min="0" step="<?php echo esc_attr( wpss_get_price_input_attrs()['step'] ); ?>" class="small-text">
					</label>
				</td>
			</tr>
			<tr>
				<th><label for="wpss_delivery_days"><?php esc_html_e( 'Expected delivery (days)', 'wp-sell-services' ); ?></label></th>
				<td>
					<input type="number" id="wpss_delivery_days" name="wpss_delivery_days"
							value="<?php echo esc_attr( $delivery_days ); ?>"
							min="1" max="365" class="small-text">
				</td>
			</tr>
			<tr>
				<th><label for="wpss_expires_at"><?php esc_html_e( 'Expires on', 'wp-sell-services' ); ?></label></th>
				<td>
					<input type="datetime-local" id="wpss_expires_at" name="wpss_expires_at"
							value="<?php echo esc_attr( $expires_at ? wpss_datetime_local_input( $expires_at ) : '' ); ?>">
				</td>
			</tr>
			<tr>
				<th><label for="wpss_skills"><?php esc_html_e( 'Required skills', 'wp-sell-services' ); ?></label></th>
				<td>
					<textarea id="wpss_skills" name="wpss_skills" rows="3" class="large-text"
								placeholder="<?php esc_attr_e( 'One skill per line', 'wp-sell-services' ); ?>"><?php echo esc_textarea( implode( "\n", $skills ) ); ?></textarea>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Render proposals metabox.
	 *
	 * @param \WP_Post $post Post object.
	 * @return void
	 */
	public function render_proposals_metabox( \WP_Post $post ): void {
		$proposal_service = new ProposalService();
		$proposals        = $proposal_service->get_by_request( $post->ID );

		if ( empty( $proposals ) ) {
			echo '<p>' . esc_html__( 'No proposals yet', 'wp-sell-services' ) . '</p>';
			return;
		}

		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Vendor', 'wp-sell-services' ); ?></th>
					<th><?php esc_html_e( 'Price', 'wp-sell-services' ); ?></th>
					<th><?php esc_html_e( 'Delivery', 'wp-sell-services' ); ?></th>
					<th><?php esc_html_e( 'Status', 'wp-sell-services' ); ?></th>
					<th><?php esc_html_e( 'Date', 'wp-sell-services' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $proposals as $proposal ) : ?>
					<?php $vendor = get_userdata( $proposal->vendor_id ); ?>
					<tr>
						<td>
							<?php if ( $vendor ) : ?>
								<a href="<?php echo esc_url( get_edit_user_link( $vendor->ID ) ); ?>">
									<?php echo esc_html( $vendor->display_name ); ?>
								</a>
							<?php else : ?>
								<?php esc_html_e( 'Unknown', 'wp-sell-services' ); ?>
							<?php endif; ?>
						</td>
						<?php
						// DB columns are proposed_price / proposed_days; reading
						// price / delivery_days (which do not exist) rendered 0.00
						// and "0 days" for every proposal in this admin table.
						$proposed_price = (float) ( $proposal->proposed_price ?? 0 );
						$proposed_days  = (int) ( $proposal->proposed_days ?? 0 );
						?>
						<td><?php echo esc_html( wpss_format_price( $proposed_price ) ); ?></td>
						<td>
							<?php
							printf(
								/* translators: %d: number of days */
								esc_html( _n( '%d day', '%d days', $proposed_days, 'wp-sell-services' ) ),
								esc_html( (string) $proposed_days )
							);
							?>
						</td>
						<td>
							<?php
							$statuses     = ProposalService::get_statuses();
							$status_class = wpss_status_class( $proposal->status );
							printf(
								'<span class="%s">%s</span>',
								esc_attr( $status_class ),
								esc_html( $statuses[ $proposal->status ] ?? $proposal->status )
							);
							?>
						</td>
						<td><?php echo esc_html( wpss_date_label( $proposal->created_at, '—' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render attachments metabox.
	 *
	 * @param \WP_Post $post Post object.
	 * @return void
	 */
	public function render_attachments_metabox( \WP_Post $post ): void {
		$attachments = get_post_meta( $post->ID, '_wpss_attachments', true ) ?: array();
		?>
		<div class="wpss-attachments-wrapper">
			<div id="wpss-request-attachments">
				<?php if ( empty( $attachments ) ) : ?>
					<p><?php esc_html_e( 'No attachments.', 'wp-sell-services' ); ?></p>
				<?php else : ?>
					<ul>
						<?php foreach ( $attachments as $attachment_id ) : ?>
							<?php
							$attachment = get_post( $attachment_id );
							if ( ! $attachment ) {
								continue;
							}
							?>
							<li>
								<?php if ( ! get_post_meta( $attachment_id, '_wpss_file', true ) && wp_attachment_is_image( $attachment_id ) ) : ?>
									<?php echo wp_get_attachment_image( $attachment_id, 'thumbnail' ); ?>
								<?php else : ?>
									<a href="<?php echo esc_url( wpss_request_file_url( (int) $attachment_id, (int) $post->ID ) ); ?>" target="_blank" rel="noopener">
										<?php echo esc_html( wpss_attachment_display_name( (int) $attachment_id ) ); ?>
									</a>
								<?php endif; ?>
								<input type="hidden" name="wpss_attachments[]" value="<?php echo esc_attr( (string) $attachment_id ); ?>">
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
			<button type="button" class="button" id="wpss-add-attachment"><?php esc_html_e( 'Add attachment', 'wp-sell-services' ); ?></button>
		</div>
		<?php
	}

	/**
	 * Save meta fields.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post Post object.
	 * @return void
	 */
	public function save_meta( int $post_id, \WP_Post $post ): void {
		// Verify nonce.
		if ( ! isset( $_POST['wpss_request_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['wpss_request_nonce'] ), 'wpss_request_meta' ) ) {
			return;
		}

		// Check autosave.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// Check permissions.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Save status.
		if ( isset( $_POST['wpss_status'] ) ) {
			update_post_meta( $post_id, '_wpss_status', sanitize_key( $_POST['wpss_status'] ) );
		}

		// Save budget type.
		if ( isset( $_POST['wpss_budget_type'] ) ) {
			update_post_meta( $post_id, '_wpss_budget_type', sanitize_key( $_POST['wpss_budget_type'] ) );
		}

		// Save budget amounts (ensure non-negative).
		if ( isset( $_POST['wpss_budget_min'] ) ) {
			update_post_meta( $post_id, '_wpss_budget_min', max( 0, (float) $_POST['wpss_budget_min'] ) );
		}

		if ( isset( $_POST['wpss_budget_max'] ) ) {
			update_post_meta( $post_id, '_wpss_budget_max', max( 0, (float) $_POST['wpss_budget_max'] ) );
		}

		// Typed the wrong way round: keep both amounts, smaller first.
		$budget_min = (float) get_post_meta( $post_id, '_wpss_budget_min', true );
		$budget_max = (float) get_post_meta( $post_id, '_wpss_budget_max', true );
		if ( $budget_max > 0 && $budget_min > $budget_max ) {
			update_post_meta( $post_id, '_wpss_budget_min', $budget_max );
			update_post_meta( $post_id, '_wpss_budget_max', $budget_min );
		}

		// Save delivery days.
		if ( isset( $_POST['wpss_delivery_days'] ) ) {
			update_post_meta( $post_id, '_wpss_delivery_days', absint( $_POST['wpss_delivery_days'] ) );
		}

		// Save expiry date.
		if ( isset( $_POST['wpss_expires_at'] ) && ! empty( $_POST['wpss_expires_at'] ) ) {
			$expires_at = sanitize_text_field( wp_unslash( $_POST['wpss_expires_at'] ) );
			update_post_meta( $post_id, '_wpss_expires_at', wpss_datetime_input_to_utc( $expires_at ) ); // Typed in the display timezone, stored in UTC.
		}

		// Save skills.
		if ( isset( $_POST['wpss_skills'] ) ) {
			$skills = array_filter( array_map( 'sanitize_text_field', explode( "\n", sanitize_textarea_field( wp_unslash( $_POST['wpss_skills'] ) ) ) ) );
			update_post_meta( $post_id, '_wpss_skills_required', $skills );
		}

		// Save attachments.
		// Read the explicit key into a local before iterating (no direct superglobal iteration);
		// values are attachment IDs, so unslash + absint fully sanitises each entry.
		$attachments_raw = isset( $_POST['wpss_attachments'] ) ? wp_unslash( $_POST['wpss_attachments'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized via absint below.
		if ( is_array( $attachments_raw ) ) {
			$attachments = array_filter( array_map( 'absint', $attachments_raw ) );
			update_post_meta( $post_id, '_wpss_attachments', $attachments );
		} else {
			delete_post_meta( $post_id, '_wpss_attachments' );
		}

		/**
		 * Fires after buyer request meta is saved.
		 *
		 * @since 1.0.0
		 * @param int      $post_id Post ID.
		 * @param \WP_Post $post    Post object.
		 */
		do_action( 'wpss_buyer_request_meta_saved', $post_id, $post );
	}
}
