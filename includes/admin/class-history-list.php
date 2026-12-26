<?php
/**
 * Revision history list table built on WordPress WP_List_Table.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace\Admin;

use DiffTrace\Diff_Service;
use DiffTrace\File_Inspector;
use DiffTrace\Repository;
use DiffTrace\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Displays filterable, paginated theme file change revisions.
 */
final class History_List extends \WP_List_Table {

	/**
	 * Repository service.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * Diff service (used for formatting timestamps and labels consistently).
	 *
	 * @var Diff_Service
	 */
	private Diff_Service $diff_service;

	/**
	 * Active sanitized filter values.
	 *
	 * @var array<string, mixed>
	 */
	private array $filters = array();

	/**
	 * Cached theme display names keyed by theme slug.
	 *
	 * @var array<string, string>
	 */
	private array $theme_names = array();

	/**
	 * Number of revisions displayed per page.
	 *
	 * @var int
	 */
	private int $per_page;

	/**
	 * File inspector service for checking current server file states.
	 *
	 * @var File_Inspector
	 */
	private File_Inspector $inspector;

	/**
	 * Per-request cache of current server file states keyed by theme and path.
	 *
	 * @var array<string, array{status: string, hash: ?string}>
	 */
	private array $current_file_states = array();

	/**
	 * Map of revision IDs on the current page that are protected latest baselines (cannot be manually deleted).
	 *
	 * @var array<int, true>
	 */
	private array $protected_latest_ids = array();

	/**
	 * Constructor.
	 *
	 * @param Repository          $repository   Repository service.
	 * @param Diff_Service        $diff_service Diff service.
	 * @param int                 $per_page     Revisions displayed per page.
	 * @param File_Inspector|null $inspector    Optional file inspector service.
	 */
	public function __construct(
		Repository $repository,
		Diff_Service $diff_service,
		int $per_page = Settings::DEFAULT_HISTORY_PER_PAGE,
		?File_Inspector $inspector = null
	) {
		parent::__construct(
			array(
				'singular' => 'difftrace_revision',
				'plural'   => 'difftrace_revisions',
				'ajax'     => false,
			)
		);

		$this->repository   = $repository;
		$this->diff_service = $diff_service;
		$this->inspector    = $inspector ?? new File_Inspector();
		$this->per_page     = max(
			Settings::MIN_HISTORY_PER_PAGE,
			min( Settings::MAX_HISTORY_PER_PAGE, $per_page )
		);
		$this->load_theme_names();
	}

	/**
	 * Returns sanitized filter values extracted from current GET query parameters.
	 *
	 * @return array<string, mixed>
	 */
	public function get_active_filters(): array {
		return $this->filters;
	}

	/**
	 * Defines list table columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'            => '<input type="checkbox" />',
			'created_at'    => __( 'Date & Time', 'difftrace' ),
			'theme_slug'    => __( 'Theme', 'difftrace' ),
			'relative_path' => __( 'File', 'difftrace' ),
			'event_type'    => __( 'Change', 'difftrace' ),
			'source'        => __( 'Source', 'difftrace' ),
			'actions'       => __( 'Actions', 'difftrace' ),
		);
	}

	/**
	 * Defines sortable columns for the revision history table.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'created_at'    => array( 'created_at', true ),
			'relative_path' => array( 'content_size', true ),
			'event_type'    => array( 'lines_changed', true ),
		);
	}

	/**
	 * Renders the row selection checkbox (disabled for each file's protected latest baseline revision).
	 *
	 * @param array<string, mixed> $item Revision row.
	 * @return string
	 */
	protected function column_cb( $item ): string {
		$revision_id   = (int) ( $item['id'] ?? 0 );
		$relative_path = (string) ( $item['relative_path'] ?? '' );

		if ( isset( $this->protected_latest_ids[ $revision_id ] ) ) {
			$protected_label = sprintf(
				/* translators: 1: Revision ID, 2: File relative path. */
				__( 'Revision #%1$d (%2$s) is the latest baseline for this file and cannot be deleted', 'difftrace' ),
				$revision_id,
				$relative_path
			);
			return sprintf(
				'<input type="checkbox" disabled="disabled" aria-label="%1$s" title="%2$s" />',
				esc_attr( $protected_label ),
				esc_attr__( 'Protected latest revision (baseline)', 'difftrace' )
			);
		}

		$select_label = sprintf(
			/* translators: 1: Revision ID, 2: File relative path. */
			__( 'Select revision #%1$d (%2$s)', 'difftrace' ),
			$revision_id,
			$relative_path
		);

		return sprintf(
			'<label class="screen-reader-text" for="difftrace-cb-%1$d">%2$s</label><input id="difftrace-cb-%1$d" type="checkbox" name="revision_ids[]" value="%1$d" />',
			$revision_id,
			esc_html( $select_label )
		);
	}

	/**
	 * Returns sanitized history filters for preserving state after POST actions.
	 *
	 * @return array<string, string>
	 */
	public function get_return_filters(): array {
		return $this->return_filters;
	}

	/**
	 * Defines the default primary column (first column) for WordPress mobile list-table layout.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'created_at';
	}

	/**
	 * Sanitized return query parameters passed into diff/restore links.
	 *
	 * @var array<string, string>
	 */
	private array $return_filters = array();

	/**
	 * Counter used to maintain consistent odd/even row striping alongside hidden inline diff rows.
	 *
	 * @var int
	 */
	private int $row_index = 0;

	/**
	 * Adds a dedicated class to the history list table for nested diff CSS isolation.
	 *
	 * @return array<int, string>
	 */
	protected function get_table_classes() {
		$classes   = parent::get_table_classes();
		$classes[] = 'difftrace-history-table';
		return $classes;
	}

	/**
	 * Renders a revision row followed by a hidden expandable row for inline diff preview.
	 *
	 * @param array<string, mixed> $item Revision row.
	 */
	public function single_row( $item ) {
		++$this->row_index;
		$revision_id  = (int) ( $item['id'] ?? 0 );
		$col_count    = max( 1, $this->get_column_count() );
		$stripe_class = 1 === ( $this->row_index % 2 ) ? 'difftrace-history-row--odd' : 'difftrace-history-row--even';

		echo '<tr class="difftrace-history-row ' . esc_attr( $stripe_class ) . '" data-revision-id="' . esc_attr( (string) $revision_id ) . '">';
		$this->single_row_columns( $item );
		echo '</tr>';

		echo '<tr class="difftrace-inline-diff-row" id="difftrace-inline-diff-' . esc_attr( (string) $revision_id ) . '" data-revision-id="' . esc_attr( (string) $revision_id ) . '" hidden="hidden">';
		echo '<td colspan="' . esc_attr( (string) $col_count ) . '" class="difftrace-inline-diff-cell">';
		echo '<div class="difftrace-inline-diff-body" aria-live="polite"></div>';
		echo '</td>';
		echo '</tr>';
	}

	/**
	 * Prepares filtered revision rows and pagination data.
	 */
	public function prepare_items(): void {
		$this->row_index            = 0;
		$this->current_file_states  = array();
		$this->protected_latest_ids = array();
		$this->filters              = $this->parse_filters_from_request();

		$per_page = $this->per_page;
		$page     = max( 1, $this->get_pagenum() );

		// Reset to page 1 when the Filter button is submitted from a deeper page.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination reset on filter submit.
		if ( ! empty( $_GET['difftrace_filter_submit'] ) && $page > 1 ) {
			$page              = 1;
			$_REQUEST['paged'] = 1;
			$_GET['paged']     = 1;
		}

		$query_args = array(
			'theme_slug'       => $this->filters['theme_slug'],
			'search'           => $this->filters['search'],
			'event_type'       => $this->filters['event_type'],
			'source'           => $this->filters['source'],
			'include_baseline' => $this->filters['include_baseline'],
			'date_from_utc'    => $this->filters['date_from_utc'],
			'date_to_utc'      => $this->filters['date_to_utc'],
			'orderby'          => $this->filters['orderby'],
			'order'            => $this->filters['order'],
			'page'             => $page,
			'per_page'         => $per_page,
		);

		$result      = $this->repository->query_revisions( $query_args );
		$total_pages = (int) ceil( $result['total'] / $per_page );

		// Safeguard against out-of-range page numbers returning an empty screen when results exist.
		if ( $result['total'] > 0 && $page > $total_pages ) {
			$page               = 1;
			$_REQUEST['paged']  = 1;
			$_GET['paged']      = 1;
			$query_args['page'] = 1;
			$result             = $this->repository->query_revisions( $query_args );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET filter propagation.
		$this->return_filters = Admin_Page::extract_history_filters( $_GET );
		if ( 'created_at' !== $this->filters['orderby'] || 'desc' !== $this->filters['order'] ) {
			$this->return_filters['orderby'] = $this->filters['orderby'];
			$this->return_filters['order']   = $this->filters['order'];
		} else {
			unset( $this->return_filters['orderby'], $this->return_filters['order'] );
		}

		if ( $page <= 1 ) {
			unset( $this->return_filters['paged'] );
		} else {
			$this->return_filters['paged'] = (string) $page;
		}

		$this->items = $result['items'];

		$page_ids = array();
		foreach ( $this->items as $row ) {
			if ( isset( $row['id'] ) ) {
				$page_ids[] = (int) $row['id'];
			}
		}
		if ( ! empty( $page_ids ) ) {
			$this->protected_latest_ids = $this->repository->get_protected_latest_ids_for_revisions( $page_ids );
		}

		$this->_column_headers = array(
			$this->get_columns(),
			array(),
			$this->get_sortable_columns(),
			'created_at',
		);

		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
				'total_pages' => $total_pages,
			)
		);
	}

	/**
	 * Message displayed when no matching revisions exist.
	 */
	public function no_items(): void {
		if ( empty( $this->filters['include_baseline'] ) && '' === $this->filters['event_type'] ) {
			esc_html_e( 'No change revisions found. Baseline entries are hidden by default — check "Show baseline entries" to view initial scan snapshots, or run a scan from the Settings tab.', 'difftrace' );
			return;
		}

		esc_html_e( 'No matching theme file revisions were found.', 'difftrace' );
	}

	/**
	 * Renders the standalone GET filter, quick date range, and sort controls above the history table.
	 */
	public function render_filter_form(): void {
		$themes      = $this->get_filterable_themes();
		$quick_dates = $this->get_quick_date_ranges();
		$sort_value  = $this->filters['orderby'] . ':' . $this->filters['order'];
		$sort_labels = array(
			'created_at:desc'    => __( 'Sort: Newest first', 'difftrace' ),
			'created_at:asc'     => __( 'Sort: Oldest first', 'difftrace' ),
			'lines_changed:desc' => __( 'Sort: Largest changes first', 'difftrace' ),
			'lines_changed:asc'  => __( 'Sort: Smallest changes first', 'difftrace' ),
			'content_size:desc'  => __( 'Sort: Largest file size first', 'difftrace' ),
			'content_size:asc'   => __( 'Sort: Smallest file size first', 'difftrace' ),
		);
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>" class="difftrace-filter-form">
			<input type="hidden" name="page" value="<?php echo esc_attr( Admin_Page::PAGE_SLUG ); ?>" />
			<div class="difftrace-filters">
				<label for="difftrace-filter-theme" class="screen-reader-text"><?php esc_html_e( 'Filter by theme', 'difftrace' ); ?></label>
				<select name="theme_slug" id="difftrace-filter-theme">
					<option value=""><?php esc_html_e( 'All themes', 'difftrace' ); ?></option>
					<?php foreach ( $themes as $slug => $label ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $this->filters['theme_slug'], $slug ); ?>>
							<?php echo esc_html( $label ); ?>
						</option>
					<?php endforeach; ?>
				</select>

				<label for="difftrace-filter-event" class="screen-reader-text"><?php esc_html_e( 'Filter by change type', 'difftrace' ); ?></label>
				<select name="event_type" id="difftrace-filter-event">
					<option value=""><?php esc_html_e( 'All change types', 'difftrace' ); ?></option>
					<option value="<?php echo esc_attr( Repository::EVENT_BASELINE ); ?>" <?php selected( $this->filters['event_type'], Repository::EVENT_BASELINE ); ?>><?php esc_html_e( 'Baseline', 'difftrace' ); ?></option>
					<option value="<?php echo esc_attr( Repository::EVENT_ADDED ); ?>" <?php selected( $this->filters['event_type'], Repository::EVENT_ADDED ); ?>><?php esc_html_e( 'Added', 'difftrace' ); ?></option>
					<option value="<?php echo esc_attr( Repository::EVENT_MODIFIED ); ?>" <?php selected( $this->filters['event_type'], Repository::EVENT_MODIFIED ); ?>><?php esc_html_e( 'Modified', 'difftrace' ); ?></option>
					<option value="<?php echo esc_attr( Repository::EVENT_DELETED ); ?>" <?php selected( $this->filters['event_type'], Repository::EVENT_DELETED ); ?>><?php esc_html_e( 'Deleted', 'difftrace' ); ?></option>
				</select>

				<label for="difftrace-filter-source" class="screen-reader-text"><?php esc_html_e( 'Filter by source', 'difftrace' ); ?></label>
				<select name="source" id="difftrace-filter-source">
					<option value=""><?php esc_html_e( 'All sources', 'difftrace' ); ?></option>
					<option value="<?php echo esc_attr( Repository::SOURCE_EDITOR ); ?>" <?php selected( $this->filters['source'], Repository::SOURCE_EDITOR ); ?>><?php esc_html_e( 'Theme Editor', 'difftrace' ); ?></option>
					<option value="<?php echo esc_attr( Repository::SOURCE_SCAN ); ?>" <?php selected( $this->filters['source'], Repository::SOURCE_SCAN ); ?>><?php esc_html_e( 'Scan', 'difftrace' ); ?></option>
					<option value="<?php echo esc_attr( Repository::SOURCE_THEME_UPDATE ); ?>" <?php selected( $this->filters['source'], Repository::SOURCE_THEME_UPDATE ); ?>><?php esc_html_e( 'Theme Update', 'difftrace' ); ?></option>
					<option value="<?php echo esc_attr( Repository::SOURCE_RESTORE ); ?>" <?php selected( $this->filters['source'], Repository::SOURCE_RESTORE ); ?>><?php esc_html_e( 'Restore', 'difftrace' ); ?></option>
					<option value="<?php echo esc_attr( Repository::SOURCE_PRE_RESTORE ); ?>" <?php selected( $this->filters['source'], Repository::SOURCE_PRE_RESTORE ); ?>><?php esc_html_e( 'Pre-restore backup', 'difftrace' ); ?></option>
				</select>

				<label for="difftrace-filter-from" class="difftrace-filter-label"><?php esc_html_e( 'From', 'difftrace' ); ?></label>
				<input type="date" id="difftrace-filter-from" name="date_from" value="<?php echo esc_attr( $this->filters['date_from'] ); ?>" />

				<label for="difftrace-filter-to" class="difftrace-filter-label"><?php esc_html_e( 'To', 'difftrace' ); ?></label>
				<input type="date" id="difftrace-filter-to" name="date_to" value="<?php echo esc_attr( $this->filters['date_to'] ); ?>" />

				<label for="difftrace-filter-search" class="screen-reader-text"><?php esc_html_e( 'Search file path', 'difftrace' ); ?></label>
				<input type="search" id="difftrace-filter-search" name="s" value="<?php echo esc_attr( $this->filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'File path...', 'difftrace' ); ?>" />

				<label for="difftrace-filter-sort" class="screen-reader-text"><?php esc_html_e( 'Sort order', 'difftrace' ); ?></label>
				<select name="sort_by" id="difftrace-filter-sort">
					<?php foreach ( $sort_labels as $s_key => $s_label ) : ?>
						<option value="<?php echo esc_attr( $s_key ); ?>" <?php selected( $sort_value, $s_key ); ?>>
							<?php echo esc_html( $s_label ); ?>
						</option>
					<?php endforeach; ?>
				</select>

				<label class="difftrace-checkbox-inline">
					<input type="checkbox" name="show_baseline" value="1" <?php checked( $this->filters['include_baseline'] ); ?> />
					<?php esc_html_e( 'Show baseline entries', 'difftrace' ); ?>
				</label>

				<?php submit_button( __( 'Filter', 'difftrace' ), 'secondary', 'difftrace_filter_submit', false ); ?>

				<a href="<?php echo esc_url( Admin_Page::get_page_url() ); ?>" class="button-link difftrace-reset-link">
					<?php esc_html_e( 'Reset', 'difftrace' ); ?>
				</a>
			</div>

			<div class="difftrace-quick-ranges" role="group" aria-label="<?php esc_attr_e( 'Quick date ranges', 'difftrace' ); ?>">
				<span class="difftrace-quick-ranges-label"><?php esc_html_e( 'Quick range:', 'difftrace' ); ?></span>
				<?php foreach ( $quick_dates as $range ) : ?>
					<?php
					$is_active  = $this->filters['date_from'] === $range['from'] && $this->filters['date_to'] === $range['to'];
					$range_args = $this->return_filters;
					unset( $range_args['paged'] );
					$range_args['date_from'] = $range['from'];
					$range_args['date_to']   = $range['to'];
					$range_url               = Admin_Page::get_history_url( $range_args );
					?>
					<a
						href="<?php echo esc_url( $range_url ); ?>"
						class="button button-small difftrace-quick-range<?php echo $is_active ? ' button-primary' : ''; ?>"
						<?php echo $is_active ? 'aria-current="true"' : ''; ?>
					>
						<?php echo esc_html( $range['label'] ); ?>
					</a>
				<?php endforeach; ?>
			</div>
		</form>
		<?php
	}

	/**
	 * Renders bulk delete and inline diff expansion controls inside the table POST form.
	 *
	 * @param string $which 'top' or 'bottom'.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which || empty( $this->items ) ) {
			return;
		}
		?>
		<div class="alignleft actions difftrace-bulk-actions">
			<label for="difftrace-bulk-action-select" class="screen-reader-text"><?php esc_html_e( 'Select bulk action', 'difftrace' ); ?></label>
			<select name="difftrace_bulk_action" id="difftrace-bulk-action-select">
				<option value=""><?php esc_html_e( 'Bulk actions', 'difftrace' ); ?></option>
				<option value="delete"><?php esc_html_e( 'Delete from history', 'difftrace' ); ?></option>
			</select>
			<button type="submit" name="difftrace_bulk_apply" value="1" class="button action difftrace-bulk-apply-btn">
				<?php esc_html_e( 'Apply', 'difftrace' ); ?>
			</button>
		</div>
		<div
			class="difftrace-bulk-diff-controls"
			id="difftrace-bulk-diff-controls"
			data-return-filters="<?php echo esc_attr( (string) wp_json_encode( $this->return_filters ) ); ?>"
			role="group"
			aria-label="<?php esc_attr_e( 'Inline diff controls', 'difftrace' ); ?>"
			hidden="hidden"
		>
			<button type="button" class="button" id="difftrace-expand-all-btn">
				<?php esc_html_e( 'Expand all diffs', 'difftrace' ); ?>
			</button>
			<button type="button" class="button" id="difftrace-collapse-all-btn" disabled="disabled">
				<?php esc_html_e( 'Collapse all diffs', 'difftrace' ); ?>
			</button>
			<span class="description difftrace-bulk-diff-status" id="difftrace-bulk-diff-status" aria-live="polite"></span>
		</div>
		<?php
	}

	/**
	 * Renders default column content.
	 *
	 * @param array<string, mixed> $item        Revision row.
	 * @param string               $column_name Column key.
	 * @return string
	 */
	protected function column_default( $item, $column_name ): string {
		return match ( $column_name ) {
			'created_at'    => $this->render_created_at( $item ),
			'theme_slug'    => $this->render_theme( $item ),
			'relative_path' => $this->render_file_path( $item ),
			'event_type'    => $this->render_event_type( $item ),
			'source'        => $this->render_source( $item ),
			'actions'       => $this->render_actions( $item ),
			default         => '',
		};
	}

	/**
	 * Formats timestamp and revision ID.
	 *
	 * @param array<string, mixed> $item Revision row.
	 * @return string
	 */
	private function render_created_at( array $item ): string {
		$formatted = $this->diff_service->format_utc_datetime( (string) $item['created_at_utc'] );
		$id_text   = sprintf( '#%d', (int) $item['id'] );

		return sprintf(
			'<strong class="difftrace-date">%s</strong><br><span class="difftrace-meta-sub">%s</span>',
			esc_html( $formatted ),
			esc_html( $id_text )
		);
	}

	/**
	 * Formats theme display name and slug.
	 *
	 * @param array<string, mixed> $item Revision row.
	 * @return string
	 */
	private function render_theme( array $item ): string {
		$slug = (string) $item['theme_slug'];
		$name = $this->theme_names[ $slug ] ?? $slug;

		if ( $name === $slug ) {
			return '<strong>' . esc_html( $slug ) . '</strong>';
		}

		return sprintf(
			'<strong>%s</strong><br><code class="difftrace-slug">%s</code>',
			esc_html( $name ),
			esc_html( $slug )
		);
	}

	/**
	 * Formats relative file path with file metadata badges.
	 *
	 * @param array<string, mixed> $item Revision row.
	 * @return string
	 */
	private function render_file_path( array $item ): string {
		$parts   = array();
		$parts[] = '<code class="difftrace-file-path">' . esc_html( (string) $item['relative_path'] ) . '</code>';

		$meta = array();
		if ( null !== $item['content_size'] ) {
			$meta[] = size_format( (int) $item['content_size'], 1 );
		}
		if ( ! empty( $item['is_binary'] ) ) {
			$meta[] = __( 'Binary', 'difftrace' );
		}
		if ( Repository::STATUS_TOO_LARGE === $item['storage_status'] ) {
			$meta[] = __( 'Size limit exceeded (no snapshot)', 'difftrace' );
		}
		if ( null !== $item['restored_from_id'] ) {
			$meta[] = sprintf(
				/* translators: %d: Source revision ID. */
				__( 'Restored from #%d', 'difftrace' ),
				(int) $item['restored_from_id']
			);
		}

		if ( ! empty( $meta ) ) {
			$parts[] = '<div class="difftrace-meta-sub">' . esc_html( implode( ' / ', $meta ) ) . '</div>';
		}

		return implode( '', $parts );
	}

	/**
	 * Formats event_type badge along with line change counts (+added / -removed) when available.
	 *
	 * @param array<string, mixed> $item Revision row.
	 * @return string
	 */
	private function render_event_type( array $item ): string {
		$event = (string) $item['event_type'];
		$label = $this->diff_service->get_event_label( $event );
		$class = 'difftrace-badge difftrace-badge--' . sanitize_html_class( $event );
		$html  = sprintf( '<span class="%s">%s</span>', esc_attr( $class ), esc_html( $label ) );

		$added   = isset( $item['lines_added'] ) && null !== $item['lines_added'] ? (int) $item['lines_added'] : null;
		$removed = isset( $item['lines_removed'] ) && null !== $item['lines_removed'] ? (int) $item['lines_removed'] : null;
		$changed = isset( $item['lines_changed'] ) && null !== $item['lines_changed'] ? (int) $item['lines_changed'] : null;

		if ( null !== $added && null !== $removed && null !== $changed && Repository::EVENT_BASELINE !== $event ) {
			$stats_aria = sprintf(
				/* translators: 1: Added line count, 2: Removed line count. */
				__( '%1$d lines added, %2$d lines removed', 'difftrace' ),
				$added,
				$removed
			);
			$html .= sprintf(
				'<div class="difftrace-change-stats" aria-label="%1$s"><span class="difftrace-stat-added">+%2$d</span> <span class="difftrace-stat-removed">-%3$d</span></div>',
				esc_attr( $stats_aria ),
				$added,
				$removed
			);
		}

		return $html;
	}

	/**
	 * Formats source label.
	 *
	 * @param array<string, mixed> $item Revision row.
	 * @return string
	 */
	private function render_source( array $item ): string {
		$source = (string) $item['source'];
		$label  = $this->diff_service->get_source_label( $source );

		return sprintf(
			'<span class="difftrace-source difftrace-source--%s">%s</span>',
			esc_attr( sanitize_html_class( $source ) ),
			esc_html( $label )
		);
	}

	/**
	 * Formats clear, contextual action buttons for each revision row.
	 *
	 * @param array<string, mixed> $item Revision row.
	 * @return string
	 */
	private function render_actions( array $item ): string {
		$revision_id   = (int) $item['id'];
		$relative_path = (string) $item['relative_path'];
		$status        = (string) $item['storage_status'];
		$links         = array();

		$diff_url   = Admin_Page::get_diff_url( $revision_id, '', $this->return_filters );
		$is_too_big = Repository::STATUS_TOO_LARGE === $status;
		$diff_label = $is_too_big
			? __( 'View Details', 'difftrace' )
			: __( 'View Diff', 'difftrace' );
		$diff_aria  = $is_too_big
			? sprintf(
				/* translators: 1: File relative path, 2: Revision ID. */
				__( 'View details for %1$s (revision #%2$d)', 'difftrace' ),
				$relative_path,
				$revision_id
			)
			: sprintf(
				/* translators: 1: File relative path, 2: Revision ID. */
				__( 'View diff for %1$s (revision #%2$d)', 'difftrace' ),
				$relative_path,
				$revision_id
			);

		$toggle_open_label = $is_too_big
			? __( 'Open Details', 'difftrace' )
			: __( 'Open Diff', 'difftrace' );
		$toggle_close_label = __( 'Collapse', 'difftrace' );
		$toggle_aria        = $is_too_big
			? sprintf(
				/* translators: 1: File relative path, 2: Revision ID. */
				__( 'Open inline details for %1$s (revision #%2$d)', 'difftrace' ),
				$relative_path,
				$revision_id
			)
			: sprintf(
				/* translators: 1: File relative path, 2: Revision ID. */
				__( 'Open inline diff for %1$s (revision #%2$d)', 'difftrace' ),
				$relative_path,
				$revision_id
			);

		$links[] = sprintf(
			'<button type="button" class="button button-small difftrace-inline-toggle" data-revision-id="%1$d" data-label-open="%2$s" data-label-close="%3$s" aria-expanded="false" aria-controls="difftrace-inline-diff-%1$d" aria-label="%4$s" hidden="hidden">%5$s</button>',
			$revision_id,
			esc_attr( $toggle_open_label ),
			esc_attr( $toggle_close_label ),
			esc_attr( $toggle_aria ),
			esc_html( $toggle_open_label )
		);

		$links[] = sprintf(
			'<a class="button button-small difftrace-diff-fallback-link" href="%s" aria-label="%s">%s</a>',
			esc_url( $diff_url ),
			esc_attr( $diff_aria ),
			esc_html( $diff_label )
		);

		$matches_current = $this->matches_current_file( $item );

		if ( Repository::STATUS_STORED === $status ) {
			if ( $matches_current ) {
				$links[] = '<span class="difftrace-current-match">' . esc_html__( 'Matches current file', 'difftrace' ) . '</span>';
			} else {
				$restore_url  = Admin_Page::get_restore_url( $revision_id, $this->return_filters );
				$restore_aria = sprintf(
					/* translators: 1: File relative path, 2: Revision ID. */
					__( 'Restore content of %1$s from revision #%2$d', 'difftrace' ),
					$relative_path,
					$revision_id
				);
				$links[]      = sprintf(
					'<a class="button button-small" href="%s" aria-label="%s">%s</a>',
					esc_url( $restore_url ),
					esc_attr( $restore_aria ),
					esc_html__( 'Restore This Content', 'difftrace' )
				);
			}
		} elseif ( Repository::STATUS_DELETED === $status ) {
			if ( $matches_current ) {
				$links[] = '<span class="difftrace-current-match">' . esc_html__( 'Matches current state (no file)', 'difftrace' ) . '</span>';
			} else {
				$restore_url  = Admin_Page::get_restore_url( $revision_id, $this->return_filters );
				$restore_aria = sprintf(
					/* translators: 1: File relative path, 2: Revision ID. */
					__( 'Revert %1$s to deleted state (delete file) from revision #%2$d', 'difftrace' ),
					$relative_path,
					$revision_id
				);
				$links[]      = sprintf(
					'<a class="button button-small difftrace-button-danger-outline" href="%s" aria-label="%s">%s</a>',
					esc_url( $restore_url ),
					esc_attr( $restore_aria ),
					esc_html__( 'Revert to Deleted State (Delete File)', 'difftrace' )
				);
			}

			$prev_stored = $this->repository->get_previous_stored_revision(
				(string) $item['theme_slug'],
				$relative_path,
				$revision_id
			);

			if ( is_array( $prev_stored ) ) {
				$prev_id   = (int) $prev_stored['id'];
				$prev_url  = Admin_Page::get_restore_url( $prev_id, $this->return_filters );
				$prev_aria = sprintf(
					/* translators: 1: File relative path, 2: Previous saved revision ID. */
					__( 'Recover previous saved version of %1$s (revision #%2$d)', 'difftrace' ),
					$relative_path,
					$prev_id
				);
				$links[]   = sprintf(
					'<div class="difftrace-meta-sub difftrace-prev-stored-link"><a href="%s" aria-label="%s">%s</a></div>',
					esc_url( $prev_url ),
					esc_attr( $prev_aria ),
					esc_html(
						sprintf(
							/* translators: %d: Previous revision ID with saved content. */
							__( 'Recover previous saved version (#%d)', 'difftrace' ),
							$prev_id
						)
					)
				);
			}
		} else {
			$links[] = '<span class="difftrace-meta-sub">' . esc_html__( 'Restore unavailable', 'difftrace' ) . '</span>';
		}

		if ( ! isset( $this->protected_latest_ids[ $revision_id ] ) ) {
			$delete_aria = sprintf(
				/* translators: 1: File relative path, 2: Revision ID. */
				__( 'Delete revision #%2$d for %1$s from history', 'difftrace' ),
				$relative_path,
				$revision_id
			);
			$links[]     = sprintf(
				'<button type="submit" name="difftrace_single_delete_id" value="%1$d" class="button button-small difftrace-button-danger-outline difftrace-delete-revision-btn" data-revision-id="%1$d" data-file-path="%2$s" aria-label="%3$s">%4$s</button>',
				$revision_id,
				esc_attr( $relative_path ),
				esc_attr( $delete_aria ),
				esc_html__( 'Delete', 'difftrace' )
			);
		}

		return '<div class="difftrace-row-actions">' . implode( ' ', $links ) . '</div>';
	}

	/**
	 * Determines whether a revision already matches the current state of the file on the server.
	 *
	 * @param array<string, mixed> $item Revision row.
	 * @return bool
	 */
	private function matches_current_file( array $item ): bool {
		$status = (string) ( $item['storage_status'] ?? '' );
		if ( Repository::STATUS_STORED !== $status && Repository::STATUS_DELETED !== $status ) {
			return false;
		}

		$theme_slug    = (string) ( $item['theme_slug'] ?? '' );
		$relative_path = (string) ( $item['relative_path'] ?? '' );
		$state         = $this->get_current_file_state( $theme_slug, $relative_path );

		if ( Repository::STATUS_DELETED === $status ) {
			return 'missing' === $state['status'];
		}

		$rev_hash = $item['content_hash'] ?? null;
		return 'exists' === $state['status'] &&
			is_string( $state['hash'] ) &&
			is_string( $rev_hash ) &&
			'' !== $rev_hash &&
			hash_equals( $state['hash'], $rev_hash );
	}

	/**
	 * Reads and caches the current server file state (missing, exists+SHA-256, or unknown) once per unique file.
	 *
	 * @param string $theme_slug    Theme slug.
	 * @param string $relative_path Relative path within theme.
	 * @return array{status: string, hash: ?string}
	 */
	private function get_current_file_state( string $theme_slug, string $relative_path ): array {
		$cache_key = $theme_slug . "\0" . $relative_path;
		if ( isset( $this->current_file_states[ $cache_key ] ) ) {
			return $this->current_file_states[ $cache_key ];
		}

		$state      = array(
			'status' => 'unknown',
			'hash'   => null,
		);
		$theme_root = $this->inspector->get_theme_root_real_path( $theme_slug );

		if ( null !== $theme_root ) {
			$existing = $this->inspector->resolve_existing_file_within_root( $theme_root, $relative_path );
			if ( null !== $existing ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Guarded stream hash with explicit fallback.
				$hash = @hash_file( 'sha256', $existing );
				if ( is_string( $hash ) && '' !== $hash ) {
					$state = array(
						'status' => 'exists',
						'hash'   => $hash,
					);
				}
			} elseif ( null !== $this->inspector->resolve_target_file_path( $theme_slug, $relative_path ) ) {
				$state = array(
					'status' => 'missing',
					'hash'   => null,
				);
			}
		}

		$this->current_file_states[ $cache_key ] = $state;
		return $state;
	}

	/**
	 * Extracts and sanitizes filter parameters from $_GET.
	 *
	 * @return array<string, mixed>
	 */
	private function parse_filters_from_request(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only GET filtering on admin list screen.
		$theme_slug    = isset( $_GET['theme_slug'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['theme_slug'] ) ) : '';
		$event_type    = isset( $_GET['event_type'] ) ? sanitize_key( wp_unslash( (string) $_GET['event_type'] ) ) : '';
		$source        = isset( $_GET['source'] ) ? sanitize_key( wp_unslash( (string) $_GET['source'] ) ) : '';
		$search        = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '';
		$date_from     = isset( $_GET['date_from'] ) ? $this->sanitize_date_input( wp_unslash( (string) $_GET['date_from'] ) ) : '';
		$date_to       = isset( $_GET['date_to'] ) ? $this->sanitize_date_input( wp_unslash( (string) $_GET['date_to'] ) ) : '';
		$show_baseline = ! empty( $_GET['show_baseline'] );

		$allowed_orderby = array( 'created_at', 'lines_changed', 'content_size' );
		$orderby         = 'created_at';
		$order           = 'desc';

		$use_sort_select = ! empty( $_GET['difftrace_filter_submit'] ) && isset( $_GET['sort_by'] ) && is_string( $_GET['sort_by'] );
		if ( $use_sort_select ) {
			$sort_parts = explode( ':', sanitize_text_field( wp_unslash( $_GET['sort_by'] ) ), 2 );
			if ( 2 === count( $sort_parts ) && in_array( $sort_parts[0], $allowed_orderby, true ) ) {
				$orderby = $sort_parts[0];
				$order   = 'asc' === strtolower( $sort_parts[1] ) ? 'asc' : 'desc';
			}
		} elseif ( isset( $_GET['orderby'] ) && is_string( $_GET['orderby'] ) ) {
			$raw_orderby = sanitize_key( wp_unslash( $_GET['orderby'] ) );
			if ( in_array( $raw_orderby, $allowed_orderby, true ) ) {
				$orderby = $raw_orderby;
			}
			if ( isset( $_GET['order'] ) && is_string( $_GET['order'] ) ) {
				$order = 'asc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ? 'asc' : 'desc';
			}
		} elseif ( isset( $_GET['sort_by'] ) && is_string( $_GET['sort_by'] ) ) {
			$sort_parts = explode( ':', sanitize_text_field( wp_unslash( $_GET['sort_by'] ) ), 2 );
			if ( 2 === count( $sort_parts ) && in_array( $sort_parts[0], $allowed_orderby, true ) ) {
				$orderby = $sort_parts[0];
				$order   = 'asc' === strtolower( $sort_parts[1] ) ? 'asc' : 'desc';
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return array(
			'theme_slug'       => $theme_slug,
			'event_type'       => $event_type,
			'source'           => $source,
			'search'           => $search,
			'date_from'        => $date_from,
			'date_to'          => $date_to,
			'date_from_utc'    => '' !== $date_from ? $this->local_date_boundary_to_utc( $date_from, false ) : '',
			'date_to_utc'      => '' !== $date_to ? $this->local_date_boundary_to_utc( $date_to, true ) : '',
			'include_baseline' => $show_baseline,
			'orderby'          => $orderby,
			'order'            => $order,
		);
	}

	/**
	 * Builds site-timezone quick date range presets (Today, Last 7 days, Last 30 days).
	 *
	 * @return list<array{label: string, from: string, to: string}>
	 */
	private function get_quick_date_ranges(): array {
		try {
			$tz    = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
			$today = new \DateTimeImmutable( 'now', $tz );
		} catch ( \Exception ) {
			$today = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		}

		$to_ymd = $today->format( 'Y-m-d' );

		return array(
			array(
				'label' => __( 'Today', 'difftrace' ),
				'from'  => $to_ymd,
				'to'    => $to_ymd,
			),
			array(
				'label' => __( 'Last 7 days', 'difftrace' ),
				'from'  => $today->modify( '-6 days' )->format( 'Y-m-d' ),
				'to'    => $to_ymd,
			),
			array(
				'label' => __( 'Last 30 days', 'difftrace' ),
				'from'  => $today->modify( '-29 days' )->format( 'Y-m-d' ),
				'to'    => $to_ymd,
			),
		);
	}

	/**
	 * Validates a YYYY-MM-DD date string.
	 *
	 * @param string $raw Raw date input.
	 * @return string Valid YYYY-MM-DD string or empty string.
	 */
	private function sanitize_date_input( string $raw ): string {
		$raw = trim( $raw );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
			return '';
		}

		$parts = explode( '-', $raw );
		if ( ! checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
			return '';
		}

		return $raw;
	}

	/**
	 * Converts a site-local date string (start or end of day) into a UTC SQL datetime string.
	 *
	 * @param string $ymd        Validated YYYY-MM-DD date.
	 * @param bool   $end_of_day True for 23:59:59, false for 00:00:00.
	 * @return string UTC datetime (Y-m-d H:i:s).
	 */
	private function local_date_boundary_to_utc( string $ymd, bool $end_of_day ): string {
		$time = $end_of_day ? '23:59:59' : '00:00:00';
		try {
			$tz = wp_timezone();
			$dt = new \DateTimeImmutable( $ymd . ' ' . $time, $tz );
			return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Exception ) {
			return $ymd . ' ' . $time;
		}
	}

	/**
	 * Loads display names for installed themes.
	 */
	private function load_theme_names(): void {
		$themes = wp_get_themes();
		if ( ! is_array( $themes ) ) {
			return;
		}

		foreach ( $themes as $slug => $theme ) {
			$name = $theme->get( 'Name' );
			$this->theme_names[ (string) $slug ] = is_string( $name ) && '' !== $name ? $name : (string) $slug;
		}
	}

	/**
	 * Builds theme options for the filter dropdown from both recorded history and installed themes.
	 *
	 * @return array<string, string>
	 */
	private function get_filterable_themes(): array {
		$options = array();
		foreach ( $this->repository->get_distinct_themes_in_revisions() as $slug ) {
			$name             = $this->theme_names[ $slug ] ?? $slug;
			$options[ $slug ] = $name !== $slug ? sprintf( '%s (%s)', $name, $slug ) : $slug;
		}

		foreach ( $this->theme_names as $slug => $name ) {
			if ( ! isset( $options[ $slug ] ) ) {
				$options[ $slug ] = $name !== $slug ? sprintf( '%s (%s)', $name, $slug ) : $slug;
			}
		}

		asort( $options, SORT_NATURAL | SORT_FLAG_CASE );
		return $options;
	}
}
