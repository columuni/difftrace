<?php
/**
 * Admin diff comparison screen using WordPress native wp_text_diff().
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace\Admin;

use DiffTrace\Diff_Service;
use DiffTrace\Repository;
use DiffTrace\Restorer;
use DiffTrace\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders side-by-side diffs and revision metadata safely without executing file contents.
 */
final class Diff_View {

	/**
	 * Repository service.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * Diff service.
	 *
	 * @var Diff_Service
	 */
	private Diff_Service $diff_service;

	/**
	 * Restorer service (used for non-mutating restore action summary).
	 *
	 * @var Restorer
	 */
	private Restorer $restorer;

	/**
	 * Constructor.
	 *
	 * @param Repository   $repository   Repository service.
	 * @param Diff_Service $diff_service Diff service.
	 * @param Restorer     $restorer     Restorer service.
	 */
	public function __construct( Repository $repository, Diff_Service $diff_service, Restorer $restorer ) {
		$this->repository   = $repository;
		$this->diff_service = $diff_service;
		$this->restorer     = $restorer;
	}

	/**
	 * Renders the diff view for the requested revision(s).
	 *
	 * @param int                   $revision_id    Target (right) revision ID.
	 * @param string                $compare_param  '', 'none', 'current', or positive integer string.
	 * @param array<string, string> $return_filters Sanitized history filter parameters to preserve.
	 * @param string                $diff_scope     'context' (changes ±3 lines, default) or 'all' (full file).
	 * @param string                $diff_layout    Optional layout override ('unified' or 'split'); empty uses saved default.
	 */
	public function render( int $revision_id, string $compare_param = '', array $return_filters = array(), string $diff_scope = 'context', string $diff_layout = '' ): void {
		$back_url        = Admin_Page::get_history_url( $return_filters );
		$target          = $this->repository->get_revision( $revision_id );
		$show_all        = 'all' === $diff_scope;
		$resolved_layout = $this->diff_service->resolve_layout( '' !== $diff_layout ? $diff_layout : null );
		$is_split        = Settings::DIFF_LAYOUT_SPLIT === $resolved_layout;

		if ( null === $target ) {
			?>
			<div class="notice notice-error"><p><?php esc_html_e( 'The requested revision could not be found.', 'difftrace' ); ?></p></div>
			<p><a class="button" href="<?php echo esc_url( $back_url ); ?>"><?php esc_html_e( 'Back to History', 'difftrace' ); ?></a></p>
			<?php
			return;
		}

		$theme_slug     = (string) $target['theme_slug'];
		$relative_path  = (string) $target['relative_path'];
		$file_revisions = $this->repository->get_file_revisions( $theme_slug, $relative_path, 200 );

		$compare_current = false;
		$selected_left   = 'none';

		if ( 'current' === $compare_param ) {
			$compare_current = true;
			$selected_left   = 'current';
			$result          = $this->diff_service->compare_revision_with_current( $revision_id, $show_all, $resolved_layout );
		} elseif ( 'none' === $compare_param ) {
			$selected_left = 'none';
			$result        = $this->diff_service->compare_revisions( 0, $revision_id, $show_all, $resolved_layout );
		} elseif ( ctype_digit( $compare_param ) && (int) $compare_param > 0 ) {
			$compare_id    = (int) $compare_param;
			$selected_left = (string) $compare_id;
			$result        = $this->diff_service->compare_revisions( $compare_id, $revision_id, $show_all, $resolved_layout );
		} else {
			// Default auto mode when compare_id is omitted: compare against immediate previous revision.
			$prev = $this->repository->get_previous_revision( $theme_slug, $relative_path, $revision_id );
			if ( is_array( $prev ) ) {
				$compare_id    = (int) $prev['id'];
				$selected_left = (string) $compare_id;
				$result        = $this->diff_service->compare_revisions( $compare_id, $revision_id, $show_all, $resolved_layout );
			} else {
				$selected_left = 'none';
				$result        = $this->diff_service->compare_revisions( 0, $revision_id, $show_all, $resolved_layout );
			}
		}

		$preview = $this->restorer->preview_restore( $revision_id );
		$cm_mode = (string) ( $result['cm_mode'] ?? '' );
		?>
		<div class="difftrace-subpage-header">
			<p>
				<a class="button" href="<?php echo esc_url( $back_url ); ?>">
					&larr; <?php esc_html_e( 'Back to History', 'difftrace' ); ?>
				</a>
			</p>
			<h2>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: Theme slug, 2: File relative path. */
						__( 'Diff: %1$s / %2$s', 'difftrace' ),
						$theme_slug,
						$relative_path
					)
				);
				?>
			</h2>
		</div>

		<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>" class="difftrace-compare-bar">
			<input type="hidden" name="page" value="<?php echo esc_attr( Admin_Page::PAGE_SLUG ); ?>" />
			<input type="hidden" name="view" value="diff" />
			<?php if ( $show_all ) : ?>
				<input type="hidden" name="diff_scope" value="all" />
			<?php endif; ?>
			<?php if ( '' !== $diff_layout ) : ?>
				<input type="hidden" name="diff_layout" value="<?php echo esc_attr( $diff_layout ); ?>" />
			<?php endif; ?>
			<?php foreach ( $return_filters as $filter_key => $filter_val ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $filter_key ); ?>" value="<?php echo esc_attr( $filter_val ); ?>" />
			<?php endforeach; ?>

			<label for="difftrace-left-select"><?php esc_html_e( 'Left (Compare From):', 'difftrace' ); ?></label>
			<select id="difftrace-left-select" name="compare_id">
				<option value="none" <?php selected( $selected_left, 'none' ); ?>>
					<?php esc_html_e( '— None (Single revision view) —', 'difftrace' ); ?>
				</option>
				<option value="current" <?php selected( $selected_left, 'current' ); ?>>
					<?php esc_html_e( 'Current file on server', 'difftrace' ); ?>
				</option>
				<?php foreach ( $file_revisions as $rev ) : ?>
					<option value="<?php echo esc_attr( (string) $rev['id'] ); ?>" <?php selected( $selected_left, (string) $rev['id'] ); ?>>
						<?php echo esc_html( $this->diff_service->format_revision_title( $rev ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<label for="difftrace-right-select"><?php esc_html_e( 'Right (Target Revision):', 'difftrace' ); ?></label>
			<select id="difftrace-right-select" name="revision_id">
				<?php foreach ( $file_revisions as $rev ) : ?>
					<option value="<?php echo esc_attr( (string) $rev['id'] ); ?>" <?php selected( (int) $rev['id'] === $revision_id ); ?>>
						<?php echo esc_html( $this->diff_service->format_revision_title( $rev ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<?php submit_button( __( 'Compare', 'difftrace' ), 'secondary', '', false ); ?>

			<a class="button <?php echo $compare_current ? 'button-primary' : ''; ?>" href="<?php echo esc_url( Admin_Page::get_diff_url( $revision_id, 'current', $return_filters, $show_all ? 'all' : '', $diff_layout ) ); ?>">
				<?php esc_html_e( 'Compare with Current Server File', 'difftrace' ); ?>
			</a>
		</form>

		<div class="difftrace-meta-grid">
			<?php if ( is_array( $result['left_revision'] ) ) : ?>
				<?php $this->render_meta_card( __( 'Left Version', 'difftrace' ), $result['left_revision'] ); ?>
			<?php endif; ?>
			<?php if ( is_array( $result['right_revision'] ) ) : ?>
				<?php $this->render_meta_card( __( 'Right Version (Selected)', 'difftrace' ), $result['right_revision'] ); ?>
			<?php endif; ?>
		</div>

		<?php if ( ! $result['ok'] ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( (string) $result['message'] ); ?></p></div>
		<?php elseif ( Diff_Service::MODE_TEXT_DIFF === $result['mode'] ) : ?>
			<?php if ( '' !== (string) $result['message'] ) : ?>
				<div class="notice notice-info inline"><p><?php echo esc_html( (string) $result['message'] ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' !== (string) $result['diff_html'] ) : ?>
				<?php
				$context_url = Admin_Page::get_diff_url( $revision_id, $selected_left, $return_filters, '', $diff_layout );
				$all_url     = Admin_Page::get_diff_url( $revision_id, $selected_left, $return_filters, 'all', $diff_layout );
				$unified_url = Admin_Page::get_diff_url( $revision_id, $selected_left, $return_filters, $show_all ? 'all' : '', Settings::DIFF_LAYOUT_UNIFIED );
				$split_url   = Admin_Page::get_diff_url( $revision_id, $selected_left, $return_filters, $show_all ? 'all' : '', Settings::DIFF_LAYOUT_SPLIT );
				?>
				<div class="difftrace-diff-toolbar">
					<p class="difftrace-diff-mode-note">
						<?php
						echo esc_html(
							$show_all
								? __( 'Showing all lines in the file.', 'difftrace' )
								: __( 'Showing changes with 3 lines of context.', 'difftrace' )
						);
						?>
					</p>
					<div class="difftrace-diff-toolbar-controls">
						<div class="difftrace-diff-mode-switch" role="group" aria-label="<?php esc_attr_e( 'Diff layout', 'difftrace' ); ?>">
							<a
								class="button <?php echo ! $is_split ? 'button-primary' : 'button-secondary'; ?>"
								href="<?php echo esc_url( $unified_url ); ?>"
								<?php echo ! $is_split ? 'aria-current="true"' : ''; ?>
							>
								<?php esc_html_e( 'Unified view', 'difftrace' ); ?>
							</a>
							<a
								class="button <?php echo $is_split ? 'button-primary' : 'button-secondary'; ?>"
								href="<?php echo esc_url( $split_url ); ?>"
								<?php echo $is_split ? 'aria-current="true"' : ''; ?>
							>
								<?php esc_html_e( 'Split view', 'difftrace' ); ?>
							</a>
						</div>
						<div class="difftrace-diff-mode-switch" role="group" aria-label="<?php esc_attr_e( 'Diff display mode', 'difftrace' ); ?>">
							<a
								class="button <?php echo ! $show_all ? 'button-primary' : 'button-secondary'; ?>"
								href="<?php echo esc_url( $context_url ); ?>"
								<?php echo ! $show_all ? 'aria-current="true"' : ''; ?>
							>
								<?php esc_html_e( 'Changes only (±3 lines)', 'difftrace' ); ?>
							</a>
							<a
								class="button <?php echo $show_all ? 'button-primary' : 'button-secondary'; ?>"
								href="<?php echo esc_url( $all_url ); ?>"
								<?php echo $show_all ? 'aria-current="true"' : ''; ?>
							>
								<?php esc_html_e( 'Show all lines', 'difftrace' ); ?>
							</a>
						</div>
					</div>
				</div>
				<div class="difftrace-diff-container" role="region" aria-label="<?php esc_attr_e( 'File comparison table', 'difftrace' ); ?>" tabindex="0" data-cm-mode="<?php echo esc_attr( $cm_mode ); ?>">
					<?php echo wp_kses( (string) $result['diff_html'], self::get_allowed_diff_html() ); ?>
				</div>
			<?php endif; ?>
		<?php elseif ( Diff_Service::MODE_SINGLE_VIEW === $result['mode'] ) : ?>
			<div class="notice notice-info inline"><p><?php echo esc_html( (string) $result['message'] ); ?></p></div>
			<?php if ( Repository::STATUS_STORED === $target['storage_status'] ) : ?>
				<div class="difftrace-code-viewer" role="region" aria-label="<?php esc_attr_e( 'Stored file content', 'difftrace' ); ?>" tabindex="0" data-cm-mode="<?php echo esc_attr( $cm_mode ); ?>">
					<?php echo wp_kses( $this->diff_service->render_numbered_code_html( (string) ( $result['content_text'] ?? '' ) ), self::get_allowed_diff_html() ); ?>
				</div>
			<?php endif; ?>
		<?php else : ?>
			<div class="notice notice-info inline"><p><?php echo esc_html( (string) $result['message'] ); ?></p></div>
			<?php if ( ! empty( $target['status_note'] ) ) : ?>
				<p class="description"><?php echo esc_html( (string) $target['status_note'] ); ?></p>
			<?php endif; ?>
		<?php endif; ?>

		<?php $this->render_restore_footer( $target, $preview, $return_filters ); ?>
		<?php
	}

	/**
	 * Returns allowed HTML tags/attributes for WordPress wp_text_diff() output.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function get_allowed_diff_html(): array {
		return array(
			'table'    => array( 'class' => true ),
			'colgroup' => array(),
			'col'      => array( 'class' => true ),
			'thead'    => array(),
			'tbody'    => array(),
			'tr'       => array( 'class' => true ),
			'th'       => array(
				'class'   => true,
				'colspan' => true,
				'scope'   => true,
			),
			'td'       => array(
				'class'       => true,
				'colspan'     => true,
				'aria-hidden' => true,
			),
			'del'      => array( 'class' => true ),
			'ins'      => array( 'class' => true ),
			'span'     => array(
				'class'       => true,
				'aria-hidden' => true,
			),
		);
	}

	/**
	 * Renders a metadata card for one side of the comparison.
	 *
	 * @param string               $heading  Card title.
	 * @param array<string, mixed> $revision Revision metadata.
	 */
	private function render_meta_card( string $heading, array $revision ): void {
		$id         = (int) ( $revision['id'] ?? 0 );
		$is_current = 0 === $id && 'current' === ( $revision['source'] ?? '' );
		$hash       = is_string( $revision['content_hash'] ?? null ) ? $revision['content_hash'] : '';
		?>
		<div class="difftrace-meta-card">
			<h3><?php echo esc_html( $heading ); ?></h3>
			<dl class="difftrace-meta-list">
				<dt><?php esc_html_e( 'Revision', 'difftrace' ); ?></dt>
				<dd><?php echo esc_html( $is_current ? __( 'Current file on server', 'difftrace' ) : sprintf( '#%d', $id ) ); ?></dd>

				<dt><?php esc_html_e( 'Date & Time', 'difftrace' ); ?></dt>
				<dd><?php echo esc_html( $this->diff_service->format_utc_datetime( (string) ( $revision['created_at_utc'] ?? '' ) ) ); ?></dd>

				<dt><?php esc_html_e( 'Change / Source', 'difftrace' ); ?></dt>
				<dd>
					<?php
					echo esc_html(
						sprintf(
							'%s / %s',
							$this->diff_service->get_event_label( (string) ( $revision['event_type'] ?? '' ) ),
							$this->diff_service->get_source_label( (string) ( $revision['source'] ?? '' ) )
						)
					);
					?>
				</dd>

				<dt><?php esc_html_e( 'File Size', 'difftrace' ); ?></dt>
				<dd>
					<?php
					echo esc_html(
						null !== ( $revision['content_size'] ?? null )
							? (string) size_format( (int) $revision['content_size'], 1 )
							: __( 'N/A (file deleted)', 'difftrace' )
					);
					?>
				</dd>

				<dt><?php esc_html_e( 'Checksum (SHA-256)', 'difftrace' ); ?></dt>
				<dd>
					<?php if ( '' !== $hash ) : ?>
						<details class="difftrace-hash-details">
							<summary>
								<code title="<?php echo esc_attr( $hash ); ?>"><?php echo esc_html( substr( $hash, 0, 16 ) . '...' ); ?></code>
								<span class="difftrace-meta-sub"><?php esc_html_e( '(Show full)', 'difftrace' ); ?></span>
							</summary>
							<code class="difftrace-hash-full"><?php echo esc_html( $hash ); ?></code>
						</details>
					<?php else : ?>
						<code>—</code>
					<?php endif; ?>
				</dd>
			</dl>
		</div>
		<?php
	}

	/**
	 * Renders restoration summary and navigation box below the diff output.
	 *
	 * @param array<string, mixed>  $target         Target revision.
	 * @param array<string, mixed>  $preview        Output from Restorer::preview_restore().
	 * @param array<string, string> $return_filters Sanitized history filter parameters.
	 */
	private function render_restore_footer( array $target, array $preview, array $return_filters ): void {
		$revision_id = (int) $target['id'];
		$action      = (string) ( $preview['action'] ?? Restorer::ACTION_BLOCKED );
		?>
		<div class="difftrace-action-panel">
			<h3><?php esc_html_e( 'Restore This Revision', 'difftrace' ); ?></h3>
			<p><?php echo esc_html( (string) ( $preview['message'] ?? '' ) ); ?></p>

			<?php if ( ! empty( $preview['can_restore'] ) ) : ?>
				<p>
					<a class="button <?php echo Restorer::ACTION_DELETE === $action ? 'difftrace-button-danger' : 'button-primary'; ?>" href="<?php echo esc_url( Admin_Page::get_restore_url( $revision_id, $return_filters ) ); ?>">
						<?php
						echo esc_html(
							match ( $action ) {
								Restorer::ACTION_CREATE    => __( 'Proceed to Restore Confirmation (Create File)', 'difftrace' ),
								Restorer::ACTION_OVERWRITE => __( 'Proceed to Restore Confirmation (Overwrite File)', 'difftrace' ),
								Restorer::ACTION_DELETE    => __( 'Proceed to Restore Confirmation (Delete File)', 'difftrace' ),
								default                    => __( 'Proceed to Restore Confirmation', 'difftrace' ),
							}
						);
						?>
					</a>
				</p>
			<?php endif; ?>

			<?php if ( is_array( $preview['previous_stored_revision'] ?? null ) ) : ?>
				<?php $prev_id = (int) $preview['previous_stored_revision']['id']; ?>
				<p class="description">
					<?php esc_html_e( 'Looking to recover the deleted file instead?', 'difftrace' ); ?>
					<a href="<?php echo esc_url( Admin_Page::get_restore_url( $prev_id, $return_filters ) ); ?>">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: Previous saved revision ID. */
								__( 'Open restore confirmation for previous saved version (#%d)', 'difftrace' ),
								$prev_id
							)
						);
						?>
					</a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
