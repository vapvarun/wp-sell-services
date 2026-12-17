<?php
/**
 * Buyer request attachments field: pick files, upload each at once, keep IDs.
 *
 * One field for posting and for editing a request. Editing had no attachment
 * control at all, so a buyer could not add or remove a file after posting
 * (Basecamp 10337217098).
 *
 * Uploads and Remove are handled in assets/js/unified-dashboard.js.
 *
 * The form carries `attachments_present=1` plus one `attachments[]` per kept
 * file, so the update handler can tell "removed them all" from "not sent".
 *
 * This template can be overridden in your theme:
 * yourtheme/wp-sell-services/partials/request-attachments.php
 *
 * @package WPSellServices
 * @version 2.1.0
 *
 * @var array<int> $wpss_attachment_ids Attachment IDs already on the request (edit). Optional.
 * @var bool       $wpss_files_locked   A vendor has proposed: the files already on the request stay. Optional.
 */

defined( 'ABSPATH' ) || exit;

$wpss_files_locked   = ! empty( $wpss_files_locked );
$wpss_attachment_ids = array_filter( array_map( 'absint', (array) ( $wpss_attachment_ids ?? array() ) ) );
$wpss_file_types     = array_filter( array_map( 'trim', explode( ',', strtolower( (string) wpss_get_option( 'advanced', 'allowed_file_types' ) ) ) ) );
$wpss_file_max       = wpss_get_max_upload_size();
?>
<div class="wpss-form-row">
	<label for="request_attachments"><?php esc_html_e( 'Attachments', 'wp-sell-services' ); ?></label>
	<input type="hidden" name="attachments_present" value="1">
	<input
		type="file"
		id="request_attachments"
		class="wpss-input"
		multiple
		data-i18n-uploading="<?php esc_attr_e( 'Uploading...', 'wp-sell-services' ); ?>"
		data-i18n-remove="<?php esc_attr_e( 'Remove', 'wp-sell-services' ); ?>"
		data-i18n-failed="<?php esc_attr_e( 'The file could not be uploaded.', 'wp-sell-services' ); ?>"
		accept="<?php echo esc_attr( implode( ',', array_map( static fn( $ext ) => '.' . $ext, $wpss_file_types ) ) ); ?>"
	>
	<ul class="wpss-request-files" aria-live="polite">
		<?php foreach ( $wpss_attachment_ids as $wpss_attachment_id ) : ?>
			<li class="wpss-request-files__item">
				<span class="wpss-request-files__name"><?php echo esc_html( wpss_attachment_display_name( (int) $wpss_attachment_id ) ); ?></span>
				<input type="hidden" name="attachments[]" value="<?php echo esc_attr( (string) $wpss_attachment_id ); ?>">
				<?php if ( ! $wpss_files_locked ) : ?>
					<button type="button" class="wpss-btn wpss-btn--ghost wpss-btn--sm wpss-request-files__remove"><?php esc_html_e( 'Remove', 'wp-sell-services' ); ?></button>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php if ( $wpss_files_locked && $wpss_attachment_ids ) : ?>
		<p class="wpss-form-hint"><?php esc_html_e( 'A vendor has sent a proposal, so the files above stay on the request. You can still add more.', 'wp-sell-services' ); ?></p>
	<?php endif; ?>
	<p class="wpss-form-hint">
		<?php
		printf(
			/* translators: %s: maximum file size */
			esc_html__( 'A brief, mockups or reference images. Vendors see them on your request. Up to %s each.', 'wp-sell-services' ),
			esc_html( size_format( $wpss_file_max ) )
		);
		?>
	</p>
</div>
