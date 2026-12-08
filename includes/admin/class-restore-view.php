<?php
/**
 * Admin restore confirmation screen with explicit action preview and deletion safeguards.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace\Admin;

use DiffTrace\Diff_Service;
use DiffTrace\Restorer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the pre-restore confirmation UI before executing any filesystem mutation.
 */
final class Restore_View {

	/**
	 * Diff service.
	 *
	 * @var Diff_Service
	 */
	private Diff_Service $diff_service;

	/**
	 * Restorer service.
	 *
	 * @var Restorer
	 */
	private Restorer $restorer;

	/**
	 * Constructor.
	 *
	 * @param Diff_Service $diff_service Diff service.
	 * @param Restorer     $restorer     Restorer service.
	 */
	public function __construct( Diff_Service $diff_service, Restorer $restorer ) {
		$this->diff_service = $diff_service;
		$this->restorer     = $restorer;
	}

	/**
	 * Renders the confirmation page for restoring a given revision ID.
	 *
	 * @param int                   $revision_id    Target revision ID.
	 * @param array<string, string> $return_filters Sanitized history filter parameters to preserve.
	 */
	public function render( int $revision_id, array $return_filters = array() ): void {
		$back_url = Admin_Page::get_history_url( $return_filters );
		$preview  = $this->restorer->preview_restore( $revision_id );
		$revision = is_array( $preview['revision'] ?? null ) ? $preview['revision'] : null;
		$action   = (string) ( $preview['action'] ?? Restorer::ACTION_BLOCKED );
		?>
		<div class="difftrace-subpage-header">
			<p>
				<a class="button" href="<?php echo esc_url( $back_url ); ?>">
					&larr; <?php esc_html_e( 'Back to History', 'difftrace' ); ?>
				</a>
			</p>
			<h2><?php esc_html_e( 'Confirm Restore', 'difftrace' ); ?></h2>
		</div>

		<?php if ( null === $revision ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( (string) ( $preview['message'] ?? __( 'Revision not found.', 'difftrace' ) ) ); ?></p></div>
			<?php
			return;
		endif;

		$theme_slug    = (string) $revision['theme_slug'];
		$relative_path = (string) $revision['relative_path'];
		$is_delete     = Restorer::ACTION_DELETE === $action;
		?>

		<?php if ( ! empty( $preview['previous_stored_revision'] ) && is_array( $preview['previous_stored_revision'] ) ) : ?>
			<?php $prev = $preview['previous_stored_revision']; ?>
			<div class="difftrace-callout difftrace-callout--info">
				<h3><?php esc_html_e( 'Need to recover the deleted file instead?', 'difftrace' ); ?></h3>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: Selected deleted revision ID, 2: Previous revision ID, 3: Date/time of previous saved version. */
							__( 'The selected revision (#%1$d) represents a deleted state. If you want to bring the file back, use the previous saved version (#%2$d from %3$s) instead.', 'difftrace' ),
							(int) $revision['id'],
							(int) $prev['id'],
							$this->diff_service->format_utc_datetime( (string) $prev['created_at_utc'] )
						)
					);
					?>
				</p>
				<p>
					<a class="button button-secondary" href="<?php echo esc_url( Admin_Page::get_restore_url( (int) $prev['id'], $return_filters ) ); ?>">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: Previous revision ID. */
								__( 'Switch to Previous Saved Version (#%d)', 'difftrace' ),
								(int) $prev['id']
							)
						);
						?>
					</a>
					<a class="button button-link" href="<?php echo esc_url( Admin_Page::get_diff_url( (int) $revision['id'], (int) $prev['id'], $return_filters ) ); ?>">
						<?php esc_html_e( 'Inspect Diff Before Deletion', 'difftrace' ); ?>
					</a>
				</p>
			</div>
		<?php endif; ?>

		<div class="difftrace-summary-card">
			<h3><?php esc_html_e( 'Target File & Action Summary', 'difftrace' ); ?></h3>
			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Theme', 'difftrace' ); ?></th>
						<td><code><?php echo esc_html( $theme_slug ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'File Path', 'difftrace' ); ?></th>
						<td><code><?php echo esc_html( $relative_path ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Target Revision', 'difftrace' ); ?></th>
						<td><?php echo esc_html( $this->diff_service->format_revision_title( $revision ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Current State on Server', 'difftrace' ); ?></th>
						<td>
							<?php if ( ! empty( $preview['current_exists'] ) && is_array( $preview['current_info'] ) ) : ?>
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: Formatted file size. */
										__( 'File exists (%s)', 'difftrace' ),
										(string) size_format( (int) $preview['current_info']['content_size'], 1 )
									)
								);
								?>
							<?php else : ?>
								<?php esc_html_e( 'File does not currently exist on the server', 'difftrace' ); ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Action to Execute', 'difftrace' ); ?></th>
						<td>
							<span class="difftrace-action-label difftrace-action-label--<?php echo esc_attr( sanitize_html_class( $action ) ); ?>">
								<?php echo esc_html( $this->get_action_label( $action ) ); ?>
							</span>
						</td>
					</tr>
				</tbody>
			</table>
		</div>

		<?php if ( empty( $preview['can_restore'] ) ) : ?>
			<div class="notice <?php echo Restorer::ACTION_NOOP === $action ? 'notice-info' : 'notice-error'; ?> inline">
				<p><?php echo esc_html( (string) ( $preview['message'] ?? '' ) ); ?></p>
			</div>
			<p>
				<a class="button" href="<?php echo esc_url( $back_url ); ?>">
					<?php esc_html_e( 'Back to History', 'difftrace' ); ?>
				</a>
			</p>
			<?php
			return;
		endif;
		?>

		<div class="difftrace-callout <?php echo $is_delete ? 'difftrace-callout--danger' : 'difftrace-callout--warning'; ?>" role="alert">
			<h3>
				<?php
				echo esc_html(
					$is_delete
						? __( 'Warning: This Operation Will Delete the File from the Server', 'difftrace' )
						: __( 'Please Review Before Executing Restore', 'difftrace' )
				);
				?>
			</h3>
			<ul>
				<?php foreach ( (array) ( $preview['warnings'] ?? array() ) as $warning ) : ?>
					<li><?php echo esc_html( (string) $warning ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>

		<?php
		$current_diff = $this->diff_service->compare_revision_with_current( $revision_id );
		if ( ! empty( $current_diff['ok'] ) && Diff_Service::MODE_TEXT_DIFF === $current_diff['mode'] && '' !== (string) $current_diff['diff_html'] ) :
			?>
			<details class="difftrace-preview-diff">
				<summary><?php esc_html_e( 'Preview Changes Against Current Server File', 'difftrace' ); ?></summary>
				<div class="difftrace-diff-container" role="region" aria-label="<?php esc_attr_e( 'Preview diff against current server file', 'difftrace' ); ?>" tabindex="0" data-cm-mode="<?php echo esc_attr( (string) ( $current_diff['cm_mode'] ?? '' ) ); ?>">
					<?php echo wp_kses( (string) $current_diff['diff_html'], Diff_View::get_allowed_diff_html() ); ?>
				</div>
			</details>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="difftrace-restore-form">
			<input type="hidden" name="action" value="difftrace_execute_restore" />
			<input type="hidden" name="revision_id" value="<?php echo esc_attr( (string) $revision_id ); ?>" />
			<?php foreach ( $return_filters as $filter_key => $filter_val ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $filter_key ); ?>" value="<?php echo esc_attr( $filter_val ); ?>" />
			<?php endforeach; ?>
			<?php wp_nonce_field( 'difftrace_restore_' . $revision_id, 'difftrace_nonce' ); ?>

			<?php if ( $is_delete ) : ?>
				<p class="difftrace-delete-confirm">
					<label>
						<input type="checkbox" id="difftrace-confirm-delete" name="confirm_delete" value="1" required="required" />
						<strong>
							<?php esc_html_e( 'I understand that this will delete the file from the server and automatically save its current state to history first.', 'difftrace' ); ?>
						</strong>
					</label>
				</p>
			<?php endif; ?>

			<p class="submit">
				<button
					type="submit"
					id="difftrace-execute-restore-btn"
					class="button <?php echo $is_delete ? 'difftrace-button-danger' : 'button-primary'; ?>"
					<?php echo $is_delete ? 'data-requires-delete-confirm="1"' : ''; ?>
				>
					<?php
					echo esc_html(
						match ( $action ) {
							Restorer::ACTION_CREATE    => __( 'Execute Restore (Create File)', 'difftrace' ),
							Restorer::ACTION_OVERWRITE => __( 'Execute Restore (Overwrite File)', 'difftrace' ),
							Restorer::ACTION_DELETE    => __( 'Execute Restore (Delete File from Server)', 'difftrace' ),
							default                    => __( 'Execute Restore', 'difftrace' ),
						}
					);
					?>
				</button>
				<a class="button button-secondary" href="<?php echo esc_url( $back_url ); ?>">
					<?php esc_html_e( 'Cancel', 'difftrace' ); ?>
				</a>
			</p>
		</form>
		<?php
	}

	/**
	 * Returns clear human-readable text describing the restore operation.
	 *
	 * @param string $action Restorer action constant.
	 * @return string
	 */
	private function get_action_label( string $action ): string {
		return match ( $action ) {
			Restorer::ACTION_CREATE    => __( 'Create new file (current missing state recorded as pre-restore backup)', 'difftrace' ),
			Restorer::ACTION_OVERWRITE => __( 'Overwrite existing file (pre-restore backup saved automatically)', 'difftrace' ),
			Restorer::ACTION_DELETE    => __( 'Delete file from server (pre-restore backup saved automatically)', 'difftrace' ),
			Restorer::ACTION_NOOP      => __( 'No change required (already matches)', 'difftrace' ),
			default                    => __( 'Unavailable', 'difftrace' ),
		};
	}
}
