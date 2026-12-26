<?php
/**
 * Core diff generation service using WordPress native wp_text_diff().
 *
 * Designed as a UI-independent service so both admin screens and future integrations
 * (such as WordPress Abilities API) can safely inspect revision differences.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generates safe, non-executing text diffs and metadata comparisons between revisions.
 */
final class Diff_Service {

	public const MODE_TEXT_DIFF   = 'text_diff';
	public const MODE_IDENTICAL   = 'identical';
	public const MODE_BINARY      = 'binary';
	public const MODE_TOO_LARGE   = 'too_large';
	public const MODE_SINGLE_VIEW = 'single_view';
	public const MODE_ERROR       = 'error';

	public const DEFAULT_CONTEXT_LINES = 3;

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * File inspector service.
	 *
	 * @var File_Inspector
	 */
	private File_Inspector $inspector;

	/**
	 * Repository service.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * Constructor.
	 *
	 * @param Settings       $settings   Settings service.
	 * @param File_Inspector $inspector  File inspector service.
	 * @param Repository     $repository Repository service.
	 */
	public function __construct( Settings $settings, File_Inspector $inspector, Repository $repository ) {
		$this->settings   = $settings;
		$this->inspector  = $inspector;
		$this->repository = $repository;
	}

	/**
	 * Compares two stored revisions belonging to the same theme file.
	 *
	 * @param int         $left_revision_id  Older/left revision ID (0 allowed for single-revision display).
	 * @param int         $right_revision_id Target/right revision ID.
	 * @param bool        $show_all          Whether to render all unchanged lines instead of surrounding context only.
	 * @param string|null $layout            Optional layout ('unified' or 'split'); defaults to saved setting.
	 * @return array<string, mixed>
	 */
	public function compare_revisions( int $left_revision_id, int $right_revision_id, bool $show_all = false, ?string $layout = null ): array {
		$resolved_layout = $this->resolve_layout( $layout );
		$right           = $this->repository->get_revision( $right_revision_id );
		if ( null === $right ) {
			return $this->error_result( __( 'The selected revision could not be found.', 'difftrace' ) );
		}

		$left = null;
		if ( $left_revision_id > 0 ) {
			$left = $this->repository->get_revision( $left_revision_id );
			if ( null === $left ) {
				return $this->error_result( __( 'The comparison revision could not be found.', 'difftrace' ) );
			}

			if (
				$left['theme_slug'] !== $right['theme_slug'] ||
				$left['path_hash'] !== $right['path_hash']
			) {
				return $this->error_result( __( 'Cannot compare revisions from different theme files.', 'difftrace' ) );
			}
		}

		$right_payload = $this->resolve_revision_payload( $right );
		if ( ! $right_payload['ok'] ) {
			return $this->error_result( (string) $right_payload['error'], $left, $right );
		}

		if ( null === $left ) {
			return $this->build_single_revision_result( $right, $right_payload );
		}

		$left_payload = $this->resolve_revision_payload( $left );
		if ( ! $left_payload['ok'] ) {
			return $this->error_result( (string) $left_payload['error'], $left, $right );
		}

		if ( $left_payload['too_large'] || $right_payload['too_large'] ) {
			return array(
				'ok'             => true,
				'mode'           => self::MODE_TOO_LARGE,
				'theme_slug'     => $right['theme_slug'],
				'relative_path'  => $right['relative_path'],
				'left_revision'  => $left,
				'right_revision' => $right,
				'diff_html'      => '',
				'message'        => __( 'One or both revisions exceeded the maximum snapshot size limit, so text diff is unavailable.', 'difftrace' ),
			);
		}

		if ( $left_payload['is_binary'] || $right_payload['is_binary'] ) {
			$same_hash = is_string( $left['content_hash'] ) &&
				is_string( $right['content_hash'] ) &&
				hash_equals( $left['content_hash'], $right['content_hash'] );

			return array(
				'ok'             => true,
				'mode'           => self::MODE_BINARY,
				'theme_slug'     => $right['theme_slug'],
				'relative_path'  => $right['relative_path'],
				'left_revision'  => $left,
				'right_revision' => $right,
				'diff_html'      => '',
				'message'        => $same_hash
					? __( 'Binary file: both selected revisions have identical content.', 'difftrace' )
					: __( 'Binary file: change detected. Text diff is not available for binary files.', 'difftrace' ),
			);
		}

		$left_text  = (string) $left_payload['content'];
		$right_text = (string) $right_payload['content'];

		if ( $left_text === $right_text && $left['storage_status'] === $right['storage_status'] ) {
			return array(
				'ok'             => true,
				'mode'           => self::MODE_IDENTICAL,
				'theme_slug'     => $right['theme_slug'],
				'relative_path'  => $right['relative_path'],
				'left_revision'  => $left,
				'right_revision' => $right,
				'diff_html'      => '',
				'message'        => __( 'No textual differences between the selected revisions.', 'difftrace' ),
			);
		}

		$diff_html = $this->render_text_diff(
			$left_text,
			$right_text,
			$this->format_revision_title( $left ),
			$this->format_revision_title( $right ),
			$show_all,
			$resolved_layout
		);

		$message = '';
		if ( '' === $diff_html ) {
			$message = __( 'Only line endings (CRLF/LF) differ between the selected revisions.', 'difftrace' );
		}

		return array(
			'ok'             => true,
			'mode'           => self::MODE_TEXT_DIFF,
			'theme_slug'     => $right['theme_slug'],
			'relative_path'  => $right['relative_path'],
			'left_revision'  => $left,
			'right_revision' => $right,
			'diff_layout'    => $resolved_layout,
			'cm_mode'        => $this->detect_codemirror_mode( (string) $right['relative_path'], '' !== $right_text ? $right_text : $left_text ),
			'diff_html'      => $diff_html,
			'message'        => $message,
		);
	}

	/**
	 * Compares a stored revision against the file currently on disk.
	 *
	 * @param int         $revision_id Target revision ID.
	 * @param bool        $show_all    Whether to render all unchanged lines instead of surrounding context only.
	 * @param string|null $layout      Optional layout ('unified' or 'split'); defaults to saved setting.
	 * @return array<string, mixed>
	 */
	public function compare_revision_with_current( int $revision_id, bool $show_all = false, ?string $layout = null ): array {
		$resolved_layout = $this->resolve_layout( $layout );
		$revision        = $this->repository->get_revision( $revision_id );
		if ( null === $revision ) {
			return $this->error_result( __( 'The selected revision could not be found.', 'difftrace' ) );
		}

		$rev_payload = $this->resolve_revision_payload( $revision );
		if ( ! $rev_payload['ok'] ) {
			return $this->error_result( (string) $rev_payload['error'], $revision, null );
		}

		$theme_slug    = (string) $revision['theme_slug'];
		$relative_path = (string) $revision['relative_path'];
		$max_file_size = (int) $this->settings->get( 'max_file_size', Settings::DEFAULT_MAX_FILE_SIZE );

		$existing_path = $this->inspector->resolve_existing_file_path( $theme_slug, $relative_path );
		$current_meta  = array(
			'id'             => 0,
			'theme_slug'     => $theme_slug,
			'relative_path'  => $relative_path,
			'event_type'     => null === $existing_path ? Repository::EVENT_DELETED : Repository::EVENT_MODIFIED,
			'source'         => 'current',
			'storage_status' => null === $existing_path ? Repository::STATUS_DELETED : Repository::STATUS_STORED,
			'content_hash'   => null,
			'content_size'   => null,
			'is_binary'      => false,
			'created_at_utc' => gmdate( 'Y-m-d H:i:s' ),
		);

		$current_text      = '';
		$current_too_large = false;
		$current_is_binary = false;

		if ( null !== $existing_path ) {
			$inspected = $this->inspector->inspect_resolved_file( $existing_path, $relative_path, $max_file_size );
			if ( ! $inspected['ok'] ) {
				return $this->error_result( (string) ( $inspected['error'] ?? __( 'Could not read current file on server.', 'difftrace' ) ), $revision, $current_meta );
			}

			$current_meta['content_hash']   = $inspected['content_hash'];
			$current_meta['content_size']   = $inspected['content_size'];
			$current_meta['is_binary']      = (bool) $inspected['is_binary'];
			$current_meta['storage_status'] = ! empty( $inspected['too_large'] ) ? Repository::STATUS_TOO_LARGE : Repository::STATUS_STORED;

			$current_too_large = ! empty( $inspected['too_large'] );
			$current_is_binary = (bool) $inspected['is_binary'];
			$current_text      = (string) ( $inspected['content'] ?? '' );
		}

		if ( $rev_payload['too_large'] || $current_too_large ) {
			return array(
				'ok'             => true,
				'mode'           => self::MODE_TOO_LARGE,
				'theme_slug'     => $theme_slug,
				'relative_path'  => $relative_path,
				'left_revision'  => $current_meta,
				'right_revision' => $revision,
				'diff_html'      => '',
				'message'        => __( 'Either the selected revision or the current server file exceeds the maximum size limit, so text diff is unavailable.', 'difftrace' ),
			);
		}

		if ( $rev_payload['is_binary'] || $current_is_binary ) {
			$same_hash = is_string( $current_meta['content_hash'] ) &&
				is_string( $revision['content_hash'] ) &&
				hash_equals( $current_meta['content_hash'], $revision['content_hash'] );

			return array(
				'ok'             => true,
				'mode'           => self::MODE_BINARY,
				'theme_slug'     => $theme_slug,
				'relative_path'  => $relative_path,
				'left_revision'  => $current_meta,
				'right_revision' => $revision,
				'diff_html'      => '',
				'message'        => $same_hash
					? __( 'Binary file: the selected revision matches the current file on the server.', 'difftrace' )
					: __( 'Binary file: content differs from the current file on the server. Text diff is not available.', 'difftrace' ),
			);
		}

		$target_text = (string) $rev_payload['content'];
		if ( $current_text === $target_text && $current_meta['storage_status'] === $revision['storage_status'] ) {
			return array(
				'ok'             => true,
				'mode'           => self::MODE_IDENTICAL,
				'theme_slug'     => $theme_slug,
				'relative_path'  => $relative_path,
				'left_revision'  => $current_meta,
				'right_revision' => $revision,
				'diff_html'      => '',
				'message'        => __( 'The selected revision is identical to the current file on the server.', 'difftrace' ),
			);
		}

		$diff_html = $this->render_text_diff(
			$current_text,
			$target_text,
			__( 'Current file on server', 'difftrace' ),
			$this->format_revision_title( $revision ),
			$show_all,
			$resolved_layout
		);

		$message = '';
		if ( '' === $diff_html ) {
			$message = __( 'Only line endings (CRLF/LF) differ from the current file on the server.', 'difftrace' );
		}

		return array(
			'ok'             => true,
			'mode'           => self::MODE_TEXT_DIFF,
			'theme_slug'     => $theme_slug,
			'relative_path'  => $relative_path,
			'left_revision'  => $current_meta,
			'right_revision' => $revision,
			'diff_layout'    => $resolved_layout,
			'cm_mode'        => $this->detect_codemirror_mode( $relative_path, '' !== $target_text ? $target_text : $current_text ),
			'diff_html'      => $diff_html,
			'message'        => $message,
		);
	}

	/**
	 * Formats a revision header label using the site's timezone.
	 *
	 * @param array<string, mixed> $revision Revision row.
	 * @return string
	 */
	public function format_revision_title( array $revision ): string {
		$id         = (int) ( $revision['id'] ?? 0 );
		$local_time = $this->format_utc_datetime( (string) ( $revision['created_at_utc'] ?? '' ) );
		$source     = $this->get_source_label( (string) ( $revision['source'] ?? '' ) );
		$event      = $this->get_event_label( (string) ( $revision['event_type'] ?? '' ) );

		return sprintf(
			/* translators: 1: Revision ID, 2: Formatted date/time, 3: Event type, 4: Source. */
			__( '#%1$d — %2$s (%3$s / %4$s)', 'difftrace' ),
			$id,
			$local_time,
			$event,
			$source
		);
	}

	/**
	 * Formats a UTC datetime string in the WordPress site timezone (Y-m-d H:i) via wp_date().
	 *
	 * @param string $utc_datetime UTC datetime (Y-m-d H:i:s).
	 * @return string
	 */
	public function format_utc_datetime( string $utc_datetime ): string {
		if ( '' === $utc_datetime ) {
			return '';
		}

		$timestamp = strtotime( $utc_datetime . ' UTC' );
		if ( false === $timestamp ) {
			return $utc_datetime;
		}

		if ( function_exists( 'wp_date' ) ) {
			$formatted = wp_date( 'Y-m-d H:i', $timestamp );
			if ( is_string( $formatted ) ) {
				return $formatted;
			}
		}

		return gmdate( 'Y-m-d H:i', $timestamp ) . ' UTC';
	}

	/**
	 * Returns human-readable label for a revision event_type.
	 *
	 * @param string $event_type Event type key.
	 * @return string
	 */
	public function get_event_label( string $event_type ): string {
		return match ( $event_type ) {
			Repository::EVENT_BASELINE => __( 'Baseline', 'difftrace' ),
			Repository::EVENT_ADDED    => __( 'Added', 'difftrace' ),
			Repository::EVENT_MODIFIED => __( 'Modified', 'difftrace' ),
			Repository::EVENT_DELETED  => __( 'Deleted', 'difftrace' ),
			default                    => $event_type,
		};
	}

	/**
	 * Returns human-readable label for a revision source.
	 *
	 * @param string $source Source key.
	 * @return string
	 */
	public function get_source_label( string $source ): string {
		return match ( $source ) {
			Repository::SOURCE_EDITOR       => __( 'Theme Editor', 'difftrace' ),
			Repository::SOURCE_SCAN         => __( 'Scan', 'difftrace' ),
			Repository::SOURCE_THEME_UPDATE => __( 'Theme Update', 'difftrace' ),
			Repository::SOURCE_RESTORE      => __( 'Restore', 'difftrace' ),
			Repository::SOURCE_PRE_RESTORE  => __( 'Pre-restore backup', 'difftrace' ),
			'current'                       => __( 'Current file', 'difftrace' ),
			default                         => $source,
		};
	}

	/**
	 * Calculates added, removed, and total changed line counts between two text versions.
	 *
	 * Uses WordPress core Text_Diff when available for exact line-level accuracy,
	 * with a fast multiset fallback for extremely large files (> 10,000 combined lines)
	 * or CLI environments where wp-diff.php is unavailable.
	 *
	 * @param string|null $left_text    Previous text content (null for newly added files).
	 * @param string|null $right_text   New text content (null for deleted files).
	 * @param bool        $is_binary    Whether either side is binary.
	 * @param bool        $is_too_large Whether either side exceeded the snapshot size limit.
	 * @return array{lines_added: ?int, lines_removed: ?int, lines_changed: ?int}
	 */
	public static function calculate_line_change_stats(
		?string $left_text,
		?string $right_text,
		bool $is_binary = false,
		bool $is_too_large = false
	): array {
		if ( $is_binary || $is_too_large || ( null === $left_text && null === $right_text ) ) {
			return array(
				'lines_added'   => null,
				'lines_removed' => null,
				'lines_changed' => null,
			);
		}

		$split_lines = static function ( string $text ): array {
			$normalized = str_replace( array( "\r\n", "\r" ), "\n", $text );
			if ( '' === $normalized ) {
				return array();
			}
			return explode( "\n", $normalized );
		};

		if ( null === $left_text ) {
			$added = count( $split_lines( (string) $right_text ) );
			return array(
				'lines_added'   => $added,
				'lines_removed' => 0,
				'lines_changed' => $added,
			);
		}

		if ( null === $right_text ) {
			$removed = count( $split_lines( $left_text ) );
			return array(
				'lines_added'   => 0,
				'lines_removed' => $removed,
				'lines_changed' => $removed,
			);
		}

		$left_lines  = $split_lines( $left_text );
		$right_lines = $split_lines( $right_text );

		if ( $left_lines === $right_lines ) {
			return array(
				'lines_added'   => 0,
				'lines_removed' => 0,
				'lines_changed' => 0,
			);
		}

		$total_lines = count( $left_lines ) + count( $right_lines );

		if ( $total_lines <= 10000 ) {
			if ( ! class_exists( 'Text_Diff', false ) && defined( 'WPINC' ) ) {
				$wp_diff_path = ABSPATH . WPINC . '/wp-diff.php';
				if ( is_file( $wp_diff_path ) ) {
					require_once $wp_diff_path;
				}
			}

			if ( class_exists( 'Text_Diff', false ) ) {
				$text_diff = new \Text_Diff( 'auto', array( $left_lines, $right_lines ) );
				$added     = 0;
				$removed   = 0;

				foreach ( $text_diff->getDiff() as $op ) {
					if ( $op instanceof \Text_Diff_Op_add ) {
						$added += is_array( $op->final ) ? count( $op->final ) : 0;
					} elseif ( $op instanceof \Text_Diff_Op_delete ) {
						$removed += is_array( $op->orig ) ? count( $op->orig ) : 0;
					} elseif ( $op instanceof \Text_Diff_Op_change ) {
						$removed += is_array( $op->orig ) ? count( $op->orig ) : 0;
						$added   += is_array( $op->final ) ? count( $op->final ) : 0;
					}
				}

				return array(
					'lines_added'   => $added,
					'lines_removed' => $removed,
					'lines_changed' => $added + $removed,
				);
			}
		}

		// Fast bounded fallback for huge files or environments without Text_Diff.
		$left_counts  = array_count_values( $left_lines );
		$right_counts = array_count_values( $right_lines );
		$added        = 0;
		$removed      = 0;

		foreach ( $left_counts as $line => $l_count ) {
			$r_count = $right_counts[ $line ] ?? 0;
			if ( $l_count > $r_count ) {
				$removed += ( $l_count - $r_count );
			}
		}
		foreach ( $right_counts as $line => $r_count ) {
			$l_count = $left_counts[ $line ] ?? 0;
			if ( $r_count > $l_count ) {
				$added += ( $r_count - $l_count );
			}
		}

		return array(
			'lines_added'   => $added,
			'lines_removed' => $removed,
			'lines_changed' => $added + $removed,
		);
	}

	/**
	 * Resolves text/binary payload for a single revision row.
	 *
	 * @param array<string, mixed> $revision Revision row.
	 * @return array{
	 *     ok: bool,
	 *     content: string,
	 *     is_binary: bool,
	 *     too_large: bool,
	 *     error: ?string
	 * }
	 */
	private function resolve_revision_payload( array $revision ): array {
		$status = (string) ( $revision['storage_status'] ?? '' );

		if ( Repository::STATUS_DELETED === $status ) {
			return array(
				'ok'        => true,
				'content'   => '',
				'is_binary' => false,
				'too_large' => false,
				'error'     => null,
			);
		}

		if ( Repository::STATUS_TOO_LARGE === $status ) {
			return array(
				'ok'        => true,
				'content'   => '',
				'is_binary' => (bool) ( $revision['is_binary'] ?? false ),
				'too_large' => true,
				'error'     => null,
			);
		}

		if ( ! empty( $revision['is_binary'] ) ) {
			return array(
				'ok'        => true,
				'content'   => '',
				'is_binary' => true,
				'too_large' => false,
				'error'     => null,
			);
		}

		$snapshot_id = isset( $revision['snapshot_id'] ) ? (int) $revision['snapshot_id'] : 0;
		$expected    = is_string( $revision['content_hash'] ?? null ) ? $revision['content_hash'] : null;
		$snapshot    = $this->repository->get_snapshot_content( $snapshot_id, $expected );

		if ( ! $snapshot['ok'] ) {
			return array(
				'ok'        => false,
				'content'   => '',
				'is_binary' => false,
				'too_large' => false,
				'error'     => (string) ( $snapshot['error'] ?? __( 'Failed to load snapshot.', 'difftrace' ) ),
			);
		}

		return array(
			'ok'        => true,
			'content'   => (string) $snapshot['content'],
			'is_binary' => false,
			'too_large' => false,
			'error'     => null,
		);
	}

	/**
	 * Builds the response when displaying a single revision without a left comparison target.
	 *
	 * @param array<string, mixed> $revision Revision row.
	 * @param array<string, mixed> $payload  Resolved payload.
	 * @return array<string, mixed>
	 */
	private function build_single_revision_result( array $revision, array $payload ): array {
		if ( ! empty( $payload['too_large'] ) ) {
			return array(
				'ok'             => true,
				'mode'           => self::MODE_TOO_LARGE,
				'theme_slug'     => $revision['theme_slug'],
				'relative_path'  => $revision['relative_path'],
				'left_revision'  => null,
				'right_revision' => $revision,
				'diff_html'      => '',
				'content_text'   => '',
				'message'        => __( 'This revision exceeded the maximum snapshot size limit. Only change detection metadata is available.', 'difftrace' ),
			);
		}

		if ( ! empty( $payload['is_binary'] ) ) {
			return array(
				'ok'             => true,
				'mode'           => self::MODE_BINARY,
				'theme_slug'     => $revision['theme_slug'],
				'relative_path'  => $revision['relative_path'],
				'left_revision'  => null,
				'right_revision' => $revision,
				'diff_html'      => '',
				'content_text'   => '',
				'message'        => __( 'Binary file: change detected. Text view and diff are not available.', 'difftrace' ),
			);
		}

		$content_text = (string) $payload['content'];

		return array(
			'ok'             => true,
			'mode'           => self::MODE_SINGLE_VIEW,
			'theme_slug'     => $revision['theme_slug'],
			'relative_path'  => $revision['relative_path'],
			'left_revision'  => null,
			'right_revision' => $revision,
			'cm_mode'        => $this->detect_codemirror_mode( (string) $revision['relative_path'], $content_text ),
			'diff_html'      => '',
			'content_text'   => $content_text,
			'message'        => Repository::STATUS_DELETED === $revision['storage_status']
				? __( 'This revision represents a state where the file did not exist on the server.', 'difftrace' )
				: __( 'Showing the stored text content of this revision without a comparison target.', 'difftrace' ),
		);
	}

	/**
	 * Renders a single-revision code block as an escaped, line-numbered HTML table.
	 *
	 * @param string $content Raw text content.
	 * @return string Escaped HTML table markup.
	 */
	public function render_numbered_code_html( string $content ): string {
		$normalized = str_replace( array( "\r\n", "\r" ), "\n", $content );
		$lines      = '' === $normalized ? array( '' ) : explode( "\n", $normalized );

		$html  = "<table class='difftrace-code-table'>\n";
		$html .= "<colgroup><col class='difftrace-line-num' /><col class='difftrace-line-code' /></colgroup>\n";
		$html .= "<tbody>\n";

		foreach ( $lines as $index => $line ) {
			$line_no = $index + 1;
			$escaped = htmlspecialchars( $line, ENT_QUOTES, 'UTF-8' );
			$html   .= "<tr><td class='difftrace-line-num' aria-hidden='true'>{$line_no}</td><td class='difftrace-line-code'>{$escaped}</td></tr>\n";
		}

		$html .= "</tbody>\n</table>";

		return $html;
	}

	/**
	 * Determines the most appropriate WordPress CodeMirror MIME mode from file path and content.
	 *
	 * For pure PHP files (opening with "<?php" and containing no closing tag), returns "text/x-php"
	 * so context-mode diffs starting mid-file highlight PHP tokens accurately without needing "<?php".
	 *
	 * @param string $relative_path Theme-relative file path.
	 * @param string $content       Optional full file content for PHP vs HTML-mixed disambiguation.
	 * @return string CodeMirror MIME mode string, or empty string for plain text.
	 */
	public function detect_codemirror_mode( string $relative_path, string $content = '' ): string {
		$ext = strtolower( (string) pathinfo( $relative_path, PATHINFO_EXTENSION ) );

		if ( in_array( $ext, array( 'php', 'phtml', 'inc' ), true ) ) {
			$trimmed = ltrim( $content );
			if ( '' !== $trimmed && str_starts_with( $trimmed, '<?php' ) && ! str_contains( $trimmed, '?>' ) ) {
				return 'text/x-php';
			}
			return 'application/x-httpd-php';
		}

		return match ( $ext ) {
			'css'             => 'text/css',
			'scss'            => 'text/x-scss',
			'less'            => 'text/x-less',
			'js', 'mjs', 'cjs' => 'text/javascript',
			'json'            => 'application/json',
			'html', 'htm'     => 'text/html',
			'xml', 'svg'      => 'application/xml',
			'md', 'markdown'  => 'text/x-markdown',
			'yml', 'yaml'     => 'text/x-yaml',
			'sql'             => 'text/x-sql',
			default           => '',
		};
	}

	/**
	 * Resolves the effective diff layout ('unified' or 'split').
	 *
	 * @param string|null $layout Explicit layout override or null to use saved setting.
	 * @return string
	 */
	public function resolve_layout( ?string $layout = null ): string {
		if ( null !== $layout && in_array( $layout, Settings::ALLOWED_DIFF_LAYOUTS, true ) ) {
			return $layout;
		}

		$configured = (string) $this->settings->get( 'diff_layout', Settings::DEFAULT_DIFF_LAYOUT );
		return in_array( $configured, Settings::ALLOWED_DIFF_LAYOUTS, true )
			? $configured
			: Settings::DEFAULT_DIFF_LAYOUT;
	}

	/**
	 * Renders a unified or split HTML diff table with real line numbers via WordPress core Text_Diff classes
	 * without stripping code indentation.
	 *
	 * Unlike wp_text_diff(), which calls normalize_whitespace() and collapses
	 * leading tabs/spaces, this method passes raw line arrays directly to
	 * WordPress core's Text_Diff and Diff_Renderer (extending WP_Text_Diff_Renderer_Table).
	 *
	 * @param string $left_text   Left side text content.
	 * @param string $right_text  Right side text content.
	 * @param string $left_title  Left column header.
	 * @param string $right_title Right column header.
	 * @param bool   $show_all    Whether to display all lines instead of surrounding context only.
	 * @param string $layout      Diff layout ('unified' or 'split').
	 * @return string Escaped HTML diff table.
	 */
	private function render_text_diff(
		string $left_text,
		string $right_text,
		string $left_title,
		string $right_title,
		bool $show_all = false,
		string $layout = Settings::DEFAULT_DIFF_LAYOUT
	): string {
		if ( ! class_exists( 'WP_Text_Diff_Renderer_Table', false ) && defined( 'WPINC' ) ) {
			$wp_diff_path = ABSPATH . WPINC . '/wp-diff.php';
			if ( is_file( $wp_diff_path ) ) {
				require_once $wp_diff_path;
			}
		}

		// Normalize CRLF/CR to LF only for visual line-diffing so line-ending noise does not break display.
		$left_norm  = str_replace( array( "\r\n", "\r" ), "\n", $left_text );
		$right_norm = str_replace( array( "\r\n", "\r" ), "\n", $right_text );

		if ( $left_norm === $right_norm ) {
			return '';
		}

		$is_split = Settings::DIFF_LAYOUT_SPLIT === $layout;

		if ( class_exists( 'Text_Diff', false ) && class_exists( 'WP_Text_Diff_Renderer_Table', false ) ) {
			$left_lines  = '' === $left_norm ? array() : explode( "\n", $left_norm );
			$right_lines = '' === $right_norm ? array() : explode( "\n", $right_norm );

			$context_lines = $show_all
				? max( count( $left_lines ), count( $right_lines ) ) + 10
				: self::DEFAULT_CONTEXT_LINES;

			$text_diff = new \Text_Diff( 'auto', array( $left_lines, $right_lines ) );
			$renderer  = new Diff_Renderer(
				array(
					'layout'                 => $is_split ? Settings::DIFF_LAYOUT_SPLIT : Settings::DIFF_LAYOUT_UNIFIED,
					'show_split_view'        => $is_split,
					'leading_context_lines'  => $context_lines,
					'trailing_context_lines' => $context_lines,
					'show_all'               => $show_all,
					'total_left_lines'       => count( $left_lines ),
					'total_right_lines'      => count( $right_lines ),
				)
			);

			$diff_rows = $renderer->render( $text_diff );
			if ( ! is_string( $diff_rows ) || '' === $diff_rows ) {
				return '';
			}

			if ( $is_split ) {
				$html  = "<table class='diff is-split-view difftrace-has-line-nums'>\n";
				$html .= "<colgroup><col class='difftrace-line-num left' /><col class='content diffsplit left' /><col class='difftrace-line-num right' /><col class='content diffsplit right' /></colgroup>\n";
				if ( '' !== $left_title || '' !== $right_title ) {
					$html .= "<thead>\n<tr class='diff-sub-title'>\n";
					$html .= "\t<th scope='col' class='difftrace-line-num-head'><span class='screen-reader-text'>" . esc_html__( 'Old line', 'difftrace' ) . "</span></th>\n";
					$html .= "\t<th scope='col'>" . esc_html( $left_title ) . "</th>\n";
					$html .= "\t<th scope='col' class='difftrace-line-num-head'><span class='screen-reader-text'>" . esc_html__( 'New line', 'difftrace' ) . "</span></th>\n";
					$html .= "\t<th scope='col'>" . esc_html( $right_title ) . "</th>\n";
					$html .= "</tr>\n</thead>\n";
				}
			} else {
				$html  = "<table class='diff is-unified-view difftrace-has-line-nums'>\n";
				$html .= "<colgroup><col class='difftrace-line-num left' /><col class='difftrace-line-num right' /><col class='content difftrace-line-code' /></colgroup>\n";
				if ( '' !== $left_title || '' !== $right_title ) {
					$combined_title = trim( $left_title ) . ( '' !== $left_title && '' !== $right_title ? ' → ' : '' ) . trim( $right_title );
					$html          .= "<thead>\n<tr class='diff-sub-title'>\n";
					$html          .= "\t<th scope='col' class='difftrace-line-num-head'><span class='screen-reader-text'>" . esc_html__( 'Old line', 'difftrace' ) . "</span></th>\n";
					$html          .= "\t<th scope='col' class='difftrace-line-num-head'><span class='screen-reader-text'>" . esc_html__( 'New line', 'difftrace' ) . "</span></th>\n";
					$html          .= "\t<th scope='col'>" . esc_html( $combined_title ) . "</th>\n";
					$html          .= "</tr>\n</thead>\n";
				}
			}

			$html .= "<tbody>\n" . $diff_rows . "\n</tbody>\n";
			$html .= '</table>';

			return $html;
		}

		if ( ! function_exists( 'wp_text_diff' ) ) {
			return '';
		}

		$html = wp_text_diff(
			$left_norm,
			$right_norm,
			array(
				'title_left'      => $left_title,
				'title_right'     => $right_title,
				'show_split_view' => $is_split,
			)
		);

		return is_string( $html ) ? $html : '';
	}

	/**
	 * Builds a standardized error result.
	 *
	 * @param string                    $message Error message.
	 * @param array<string, mixed>|null $left    Optional left revision.
	 * @param array<string, mixed>|null $right   Optional right revision.
	 * @return array<string, mixed>
	 */
	private function error_result( string $message, ?array $left = null, ?array $right = null ): array {
		return array(
			'ok'             => false,
			'mode'           => self::MODE_ERROR,
			'theme_slug'     => is_array( $right ) ? (string) $right['theme_slug'] : '',
			'relative_path'  => is_array( $right ) ? (string) $right['relative_path'] : '',
			'left_revision'  => $left,
			'right_revision' => $right,
			'diff_html'      => '',
			'message'        => $message,
		);
	}
}
