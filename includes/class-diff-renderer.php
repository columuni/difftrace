<?php
/**
 * Custom WordPress core diff table renderer preserving code indentation
 * and displaying GitHub-style hunk separators in context mode.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Text_Diff_Renderer_Table', false ) && defined( 'WPINC' ) ) {
	$difftrace_wp_diff = ABSPATH . WPINC . '/wp-diff.php';
	if ( is_file( $difftrace_wp_diff ) ) {
		require_once $difftrace_wp_diff;
	}
}

if ( ! class_exists( 'WP_Text_Diff_Renderer_Table', false ) ) {
	return;
}

/**
 * Extends WordPress core WP_Text_Diff_Renderer_Table to emit real file line numbers,
 * unified (top-to-bottom) or split (side-by-side) layouts, and line-range hunk dividers.
 */
final class Diff_Renderer extends \WP_Text_Diff_Renderer_Table {

	/**
	 * Whether full-file mode is enabled (hides omitted-line hunk dividers).
	 *
	 * @var bool
	 */
	private bool $show_all = false;

	/**
	 * Active diff layout: 'unified' (3 columns) or 'split' (4 columns).
	 *
	 * @var string
	 */
	private string $layout = Settings::DIFF_LAYOUT_UNIFIED;

	/**
	 * Total number of lines in the left text.
	 *
	 * @var int
	 */
	private int $total_left_lines = 0;

	/**
	 * Total number of lines in the right text.
	 *
	 * @var int
	 */
	private int $total_right_lines = 0;

	/**
	 * Whether at least one diff block has been rendered.
	 *
	 * @var bool
	 */
	private bool $has_blocks = false;

	/**
	 * Last rendered 1-based line number on the left side.
	 *
	 * @var int
	 */
	private int $last_x_end = 0;

	/**
	 * Last rendered 1-based line number on the right side.
	 *
	 * @var int
	 */
	private int $last_y_end = 0;

	/**
	 * Current 1-based line counter on the left side inside the active block.
	 *
	 * @var int
	 */
	private int $left_line = 1;

	/**
	 * Current 1-based line counter on the right side inside the active block.
	 *
	 * @var int
	 */
	private int $right_line = 1;

	/**
	 * Re-entrancy guard while delegating inline diff generation to parent::_changed().
	 *
	 * WordPress core's WP_Text_Diff_Renderer_Table::_changed() internally calls
	 * $this->_added(), $this->_deleted(), and $this->_context() for unmatched lines.
	 * While this flag is true, those methods delegate directly to parent so they return
	 * strict 2-cell rows without double-wrapping line numbers.
	 *
	 * @var bool
	 */
	private bool $in_parent_changed = false;

	/**
	 * Constructor.
	 *
	 * Intentionally keeps untyped parameter signature for full LSP compatibility
	 * with WordPress core WP_Text_Diff_Renderer_Table::__construct().
	 *
	 * @param array $params Renderer parameters.
	 */
	public function __construct( $params = array() ) {
		if ( is_array( $params ) ) {
			if ( isset( $params['show_all'] ) ) {
				$this->show_all = (bool) $params['show_all'];
			}
			if ( isset( $params['layout'] ) && is_string( $params['layout'] ) ) {
				$this->layout = Settings::DIFF_LAYOUT_SPLIT === $params['layout']
					? Settings::DIFF_LAYOUT_SPLIT
					: Settings::DIFF_LAYOUT_UNIFIED;
			} elseif ( isset( $params['show_split_view'] ) ) {
				$this->layout = ! empty( $params['show_split_view'] )
					? Settings::DIFF_LAYOUT_SPLIT
					: Settings::DIFF_LAYOUT_UNIFIED;
			}
			if ( isset( $params['total_left_lines'] ) ) {
				$this->total_left_lines = max( 0, (int) $params['total_left_lines'] );
			}
			if ( isset( $params['total_right_lines'] ) ) {
				$this->total_right_lines = max( 0, (int) $params['total_right_lines'] );
			}
		}

		// Always keep parent split-view enabled so parent::_changed() emits structured left/right cells with inline <del>/<ins>.
		$parent_params                    = is_array( $params ) ? $params : array();
		$parent_params['show_split_view'] = true;

		parent::__construct( $parent_params );
	}

	/**
	 * Resets internal block tracking before rendering a diff.
	 *
	 * @return string
	 */
	public function _startDiff() {
		$this->has_blocks        = false;
		$this->last_x_end        = 0;
		$this->last_y_end        = 0;
		$this->left_line         = 1;
		$this->right_line        = 1;
		$this->in_parent_changed = false;
		return '';
	}

	/**
	 * Builds a human-readable line-range header for each changed hunk and syncs block line counters.
	 *
	 * @param int $xbeg 1-based start line on left.
	 * @param int $xlen Line count on left.
	 * @param int $ybeg 1-based start line on right.
	 * @param int $ylen Line count on right.
	 * @return string
	 */
	public function _blockHeader( $xbeg, $xlen, $ybeg, $ylen ) {
		$xbeg = (int) $xbeg;
		$xlen = (int) $xlen;
		$ybeg = (int) $ybeg;
		$ylen = (int) $ylen;

		$had_previous     = $this->has_blocks;
		$this->has_blocks = true;
		$this->left_line  = max( 1, $xbeg );
		$this->right_line = max( 1, $ybeg );
		$this->last_x_end = $xlen > 0 ? ( $xbeg + $xlen - 1 ) : max( 0, $xbeg - 1 );
		$this->last_y_end = $ylen > 0 ? ( $ybeg + $ylen - 1 ) : max( 0, $ybeg - 1 );

		if ( $this->show_all ) {
			return '';
		}

		$has_omitted_before = $had_previous || $xbeg > 1 || $ybeg > 1;
		$left_range         = $this->format_line_range( $xbeg, $xlen );
		$right_range        = $this->format_line_range( $ybeg, $ylen );

		if ( $has_omitted_before ) {
			return sprintf(
				/* translators: 1: Left file line range, 2: Right file line range. */
				__( '… Unchanged lines omitted — Left lines %1$s / Right lines %2$s', 'difftrace' ),
				$left_range,
				$right_range
			);
		}

		return sprintf(
			/* translators: 1: Left file line range, 2: Right file line range. */
			__( 'Left lines %1$s / Right lines %2$s', 'difftrace' ),
			$left_range,
			$right_range
		);
	}

	/**
	 * Renders the hunk header as a full-width table row in context mode.
	 *
	 * @param string $header Header text returned by _blockHeader().
	 * @return string
	 */
	public function _startBlock( $header ) {
		$header_str = is_string( $header ) ? $header : '';
		if ( $this->show_all || '' === $header_str ) {
			return '';
		}

		$colspan = $this->get_column_count();

		return "<tr class='difftrace-diff-hunk'><td colspan='{$colspan}'>" . esc_html( $header_str ) . "</td></tr>\n";
	}

	/**
	 * Renders unchanged context lines with real left/right line numbers.
	 *
	 * @param array $lines  Context lines.
	 * @param bool  $encode Whether to HTML-escape lines.
	 * @return string
	 */
	public function _context( $lines, $encode = true ) {
		if ( $this->in_parent_changed ) {
			return (string) parent::_context( $lines, $encode );
		}

		$out = '';
		foreach ( (array) $lines as $line ) {
			$text     = $encode ? htmlspecialchars( (string) $line, ENT_QUOTES, 'UTF-8' ) : (string) $line;
			$cell     = $this->build_context_cell( $text );
			$left_no  = $this->left_line++;
			$right_no = $this->right_line++;

			if ( Settings::DIFF_LAYOUT_SPLIT === $this->layout ) {
				$out .= '<tr>' .
					$this->build_line_num_cell( $left_no, 'old' ) .
					$cell .
					$this->build_line_num_cell( $right_no, 'new' ) .
					$cell .
					"</tr>\n";
			} else {
				$out .= '<tr>' .
					$this->build_line_num_cell( $left_no, 'old' ) .
					$this->build_line_num_cell( $right_no, 'new' ) .
					$cell .
					"</tr>\n";
			}
		}

		return $out;
	}

	/**
	 * Renders added lines with real right-side line numbers.
	 *
	 * @param array $lines  Added lines.
	 * @param bool  $encode Whether to HTML-escape lines.
	 * @return string
	 */
	public function _added( $lines, $encode = true ) {
		if ( $this->in_parent_changed ) {
			return (string) parent::_added( $lines, $encode );
		}

		$out = '';
		foreach ( (array) $lines as $line ) {
			$text     = $encode ? htmlspecialchars( (string) $line, ENT_QUOTES, 'UTF-8' ) : (string) $line;
			$cell     = $this->build_added_cell( $text );
			$right_no = $this->right_line++;

			if ( Settings::DIFF_LAYOUT_SPLIT === $this->layout ) {
				$out .= '<tr>' .
					$this->build_line_num_cell( null, 'old' ) .
					"<td class='diff-empty'></td>" .
					$this->build_line_num_cell( $right_no, 'new' ) .
					$cell .
					"</tr>\n";
			} else {
				$out .= '<tr>' .
					$this->build_line_num_cell( null, 'old' ) .
					$this->build_line_num_cell( $right_no, 'new' ) .
					$cell .
					"</tr>\n";
			}
		}

		return $out;
	}

	/**
	 * Renders deleted lines with real left-side line numbers.
	 *
	 * @param array $lines  Deleted lines.
	 * @param bool  $encode Whether to HTML-escape lines.
	 * @return string
	 */
	public function _deleted( $lines, $encode = true ) {
		if ( $this->in_parent_changed ) {
			return (string) parent::_deleted( $lines, $encode );
		}

		$out = '';
		foreach ( (array) $lines as $line ) {
			$text    = $encode ? htmlspecialchars( (string) $line, ENT_QUOTES, 'UTF-8' ) : (string) $line;
			$cell    = $this->build_deleted_cell( $text );
			$left_no = $this->left_line++;

			if ( Settings::DIFF_LAYOUT_SPLIT === $this->layout ) {
				$out .= '<tr>' .
					$this->build_line_num_cell( $left_no, 'old' ) .
					$cell .
					$this->build_line_num_cell( null, 'new' ) .
					"<td class='diff-empty'></td>" .
					"</tr>\n";
			} else {
				$out .= '<tr>' .
					$this->build_line_num_cell( $left_no, 'old' ) .
					$this->build_line_num_cell( null, 'new' ) .
					$cell .
					"</tr>\n";
			}
		}

		return $out;
	}

	/**
	 * Renders modified blocks by preserving WordPress core inline <del>/<ins> highlights
	 * while attaching exact file line numbers in unified or split layout.
	 *
	 * @param array $orig  Original lines.
	 * @param array $final New lines.
	 * @return string
	 */
	public function _changed( $orig, $final ) {
		$orig_lines  = array_values( (array) $orig );
		$final_lines = array_values( (array) $final );

		$start_left  = $this->left_line;
		$start_right = $this->right_line;

		$prev_split              = $this->_show_split_view;
		$this->_show_split_view  = true;
		$this->in_parent_changed = true;
		try {
			$parent_html = (string) parent::_changed( $orig_lines, $final_lines );
		} finally {
			$this->in_parent_changed = false;
			$this->_show_split_view  = $prev_split;
		}

		$pairs = $this->extract_parent_cell_pairs( $parent_html );

		if ( empty( $pairs ) ) {
			// Safe fallback if parent renderer returned an unexpected format.
			return $this->_deleted( $orig_lines ) . $this->_added( $final_lines );
		}

		if ( Settings::DIFF_LAYOUT_SPLIT === $this->layout ) {
			$out = '';
			foreach ( $pairs as $pair ) {
				$left_td  = $pair[0];
				$right_td = $pair[1];

				$has_left  = $this->is_populated_diff_cell( $left_td );
				$has_right = $this->is_populated_diff_cell( $right_td );

				$left_no  = $has_left ? $this->left_line++ : null;
				$right_no = $has_right ? $this->right_line++ : null;

				$out .= '<tr>' .
					$this->build_line_num_cell( $left_no, 'old' ) .
					( $has_left ? $left_td : "<td class='diff-empty'></td>" ) .
					$this->build_line_num_cell( $right_no, 'new' ) .
					( $has_right ? $right_td : "<td class='diff-empty'></td>" ) .
					"</tr>\n";
			}

			$this->left_line  = $start_left + count( $orig_lines );
			$this->right_line = $start_right + count( $final_lines );

			return $out;
		}

		// Unified (GitHub-style top-to-bottom): group consecutive deletions above consecutive additions.
		$out           = '';
		$deleted_rows  = array();
		$added_rows    = array();
		$flush_pending = static function () use ( &$out, &$deleted_rows, &$added_rows ): void {
			if ( ! empty( $deleted_rows ) ) {
				$out         .= implode( '', $deleted_rows );
				$deleted_rows = array();
			}
			if ( ! empty( $added_rows ) ) {
				$out       .= implode( '', $added_rows );
				$added_rows = array();
			}
		};

		foreach ( $pairs as $pair ) {
			$left_td  = $pair[0];
			$right_td = $pair[1];

			$left_is_context  = str_contains( $left_td, 'diff-context' );
			$right_is_context = str_contains( $right_td, 'diff-context' );

			if ( $left_is_context && $right_is_context ) {
				$flush_pending();
				$left_no  = $this->left_line++;
				$right_no = $this->right_line++;
				$out     .= '<tr>' .
					$this->build_line_num_cell( $left_no, 'old' ) .
					$this->build_line_num_cell( $right_no, 'new' ) .
					$right_td .
					"</tr>\n";
				continue;
			}

			if ( $this->is_populated_diff_cell( $left_td ) ) {
				$left_no        = $this->left_line++;
				$deleted_rows[] = '<tr>' .
					$this->build_line_num_cell( $left_no, 'old' ) .
					$this->build_line_num_cell( null, 'new' ) .
					$left_td .
					"</tr>\n";
			}

			if ( $this->is_populated_diff_cell( $right_td ) ) {
				$right_no     = $this->right_line++;
				$added_rows[] = '<tr>' .
					$this->build_line_num_cell( null, 'old' ) .
					$this->build_line_num_cell( $right_no, 'new' ) .
					$right_td .
					"</tr>\n";
			}
		}

		$flush_pending();

		$this->left_line  = $start_left + count( $orig_lines );
		$this->right_line = $start_right + count( $final_lines );

		return $out;
	}

	/**
	 * Appends a trailing omitted-lines indicator when unchanged lines remain after the final hunk.
	 *
	 * @return string
	 */
	public function _endDiff() {
		if ( $this->show_all || ! $this->has_blocks ) {
			return '';
		}

		$has_omitted_after = ( $this->total_left_lines > 0 && $this->last_x_end < $this->total_left_lines ) ||
			( $this->total_right_lines > 0 && $this->last_y_end < $this->total_right_lines );

		if ( ! $has_omitted_after ) {
			return '';
		}

		$colspan = $this->get_column_count();

		return "<tr class='difftrace-diff-hunk difftrace-diff-hunk--tail'><td colspan='{$colspan}'>" .
			esc_html__( '… Remaining unchanged lines omitted', 'difftrace' ) .
			"</td></tr>\n";
	}

	/**
	 * Returns the total column count of the rendered diff table (3 for unified, 4 for split).
	 *
	 * @return int
	 */
	private function get_column_count(): int {
		return Settings::DIFF_LAYOUT_SPLIT === $this->layout ? 4 : 3;
	}

	/**
	 * Builds a non-selectable line number cell.
	 *
	 * @param int|null $line_number 1-based line number, or null for blank.
	 * @param string   $side        'old' or 'new'.
	 * @return string
	 */
	private function build_line_num_cell( ?int $line_number, string $side ): string {
		$side_class = 'new' === $side ? 'difftrace-line-num--new' : 'difftrace-line-num--old';
		if ( null === $line_number ) {
			return "<td class='difftrace-line-num {$side_class} difftrace-line-num--empty' aria-hidden='true'></td>";
		}

		return "<td class='difftrace-line-num {$side_class}' aria-hidden='true'>" . (string) $line_number . '</td>';
	}

	/**
	 * Builds a context line cell using parent helper when available.
	 *
	 * @param string $encoded_line HTML-escaped line string.
	 * @return string
	 */
	private function build_context_cell( string $encoded_line ): string {
		if ( method_exists( get_parent_class( $this ), 'contextLine' ) ) {
			return (string) parent::contextLine( $encoded_line );
		}

		return "<td class='diff-context'>{$encoded_line}</td>";
	}

	/**
	 * Builds an added line cell using parent helper when available.
	 *
	 * @param string $encoded_line HTML-escaped line string.
	 * @return string
	 */
	private function build_added_cell( string $encoded_line ): string {
		if ( method_exists( get_parent_class( $this ), 'addedLine' ) ) {
			return (string) parent::addedLine( $encoded_line );
		}

		return "<td class='diff-addedline'><span aria-hidden='true' class='dashicons dashicons-plus'></span><span class='screen-reader-text'>" . esc_html__( 'Added:', 'difftrace' ) . " </span>{$encoded_line}</td>";
	}

	/**
	 * Builds a deleted line cell using parent helper when available.
	 *
	 * @param string $encoded_line HTML-escaped line string.
	 * @return string
	 */
	private function build_deleted_cell( string $encoded_line ): string {
		if ( method_exists( get_parent_class( $this ), 'deletedLine' ) ) {
			return (string) parent::deletedLine( $encoded_line );
		}

		return "<td class='diff-deletedline'><span aria-hidden='true' class='dashicons dashicons-minus'></span><span class='screen-reader-text'>" . esc_html__( 'Deleted:', 'difftrace' ) . " </span>{$encoded_line}</td>";
	}

	/**
	 * Extracts strict 2-cell (left, right) pairs from parent::_changed() table rows.
	 *
	 * @param string $parent_html Raw HTML emitted by WP_Text_Diff_Renderer_Table::_changed().
	 * @return list<array{0: string, 1: string}>
	 */
	private function extract_parent_cell_pairs( string $parent_html ): array {
		if ( '' === $parent_html || ! preg_match_all( '/<tr\b[^>]*>(.*?)<\/tr>/s', $parent_html, $row_matches ) ) {
			return array();
		}

		$pairs = array();
		foreach ( $row_matches[1] as $row_inner ) {
			if ( ! preg_match_all( '/<td\b[^>]*>.*?<\/td>/s', $row_inner, $cell_matches ) ) {
				return array();
			}
			if ( 2 !== count( $cell_matches[0] ) ) {
				return array();
			}
			$pairs[] = array( $cell_matches[0][0], $cell_matches[0][1] );
		}

		return $pairs;
	}

	/**
	 * Determines whether a table cell emitted by parent::_changed() represents an actual file line.
	 *
	 * @param string $cell_html Raw <td>...</td> markup.
	 * @return bool
	 */
	private function is_populated_diff_cell( string $cell_html ): bool {
		return str_contains( $cell_html, 'diff-deletedline' ) ||
			str_contains( $cell_html, 'diff-addedline' ) ||
			str_contains( $cell_html, 'diff-context' );
	}

	/**
	 * Formats a 1-based line range string (e.g. "12–19", "5", or "—").
	 *
	 * @param int $start  1-based starting line number.
	 * @param int $length Number of lines in the block.
	 * @return string
	 */
	private function format_line_range( int $start, int $length ): string {
		if ( $length <= 0 ) {
			return '—';
		}

		if ( 1 === $length ) {
			return (string) $start;
		}

		return $start . '–' . ( $start + $length - 1 );
	}
}
