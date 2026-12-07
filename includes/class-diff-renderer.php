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
 * Extends WordPress core WP_Text_Diff_Renderer_Table to emit line-range separator rows
 * whenever unchanged lines are collapsed around changed hunks.
 */
final class Diff_Renderer extends \WP_Text_Diff_Renderer_Table {

	/**
	 * Whether full-file mode is enabled (hides omitted-line hunk dividers).
	 *
	 * @var bool
	 */
	private bool $show_all = false;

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
			if ( isset( $params['total_left_lines'] ) ) {
				$this->total_left_lines = max( 0, (int) $params['total_left_lines'] );
			}
			if ( isset( $params['total_right_lines'] ) ) {
				$this->total_right_lines = max( 0, (int) $params['total_right_lines'] );
			}
		}

		parent::__construct( $params );
	}

	/**
	 * Resets internal block tracking before rendering a diff.
	 *
	 * @return string
	 */
	public function _startDiff() {
		$this->has_blocks = false;
		$this->last_x_end = 0;
		$this->last_y_end = 0;
		return '';
	}

	/**
	 * Builds a human-readable line-range header for each changed hunk.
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

		$colspan = ! empty( $this->_show_split_view ) ? 2 : 1;

		return "<tr class='difftrace-diff-hunk'><td colspan='{$colspan}'>" . esc_html( $header_str ) . "</td></tr>\n";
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

		$colspan = ! empty( $this->_show_split_view ) ? 2 : 1;

		return "<tr class='difftrace-diff-hunk difftrace-diff-hunk--tail'><td colspan='{$colspan}'>" .
			esc_html__( '… Remaining unchanged lines omitted', 'difftrace' ) .
			"</td></tr>\n";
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
