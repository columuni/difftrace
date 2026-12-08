<?php
/**
 * Plugin settings management and validation.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages DiffTrace configuration values, defaults, and theme selection helpers.
 */
final class Settings {

	public const OPTION_KEY = 'difftrace_settings';

	public const MIN_RETENTION_DAYS     = 1;
	public const MAX_RETENTION_DAYS     = 365;
	public const DEFAULT_RETENTION_DAYS = 30;

	public const MIN_MAX_FILE_SIZE     = 102400;   // 100 KB.
	public const MAX_MAX_FILE_SIZE     = 10485760; // 10 MB.
	public const DEFAULT_MAX_FILE_SIZE = 1048576;  // 1 MB.

	public const MIN_HISTORY_PER_PAGE     = 10;
	public const MAX_HISTORY_PER_PAGE     = 100;
	public const DEFAULT_HISTORY_PER_PAGE = 20;

	public const DIFF_LAYOUT_UNIFIED = 'unified';
	public const DIFF_LAYOUT_SPLIT   = 'split';
	public const DEFAULT_DIFF_LAYOUT = self::DIFF_LAYOUT_UNIFIED;

	public const ALLOWED_DIFF_LAYOUTS = array(
		self::DIFF_LAYOUT_UNIFIED,
		self::DIFF_LAYOUT_SPLIT,
	);

	public const DEFAULT_SYNTAX_HIGHLIGHT = false;

	public const DEFAULT_SCAN_INTERVAL = 'hourly';

	public const ALLOWED_SCAN_INTERVALS = array(
		'hourly',
		'difftrace_every_6_hours',
		'twicedaily',
		'daily',
		'disabled',
	);

	public const BATCH_FILE_LIMIT         = 100;
	public const BATCH_TIME_LIMIT_SECONDS = 15;
	public const LOCK_TTL_SECONDS         = 600; // 10 minutes.

	public const EXCLUDED_DIRECTORIES = array(
		'.git',
		'.svn',
		'.hg',
		'node_modules',
	);

	public const EXCLUDED_FILES = array(
		'.DS_Store',
		'Thumbs.db',
		'desktop.ini',
	);

	/**
	 * Returns default plugin settings.
	 *
	 * @return array{
	 *     additional_themes: list<string>,
	 *     scan_interval: string,
	 *     retention_days: int,
	 *     max_file_size: int,
	 *     history_per_page: int,
	 *     diff_layout: string,
	 *     syntax_highlight: bool
	 * }
	 */
	public function get_defaults(): array {
		return array(
			'additional_themes' => array(),
			'scan_interval'     => self::DEFAULT_SCAN_INTERVAL,
			'retention_days'    => self::DEFAULT_RETENTION_DAYS,
			'max_file_size'     => self::DEFAULT_MAX_FILE_SIZE,
			'history_per_page'  => self::DEFAULT_HISTORY_PER_PAGE,
			'diff_layout'       => self::DEFAULT_DIFF_LAYOUT,
			'syntax_highlight'  => self::DEFAULT_SYNTAX_HIGHLIGHT,
		);
	}

	/**
	 * Returns all sanitized plugin settings merged with defaults.
	 *
	 * @return array{
	 *     additional_themes: list<string>,
	 *     scan_interval: string,
	 *     retention_days: int,
	 *     max_file_size: int,
	 *     history_per_page: int,
	 *     diff_layout: string,
	 *     syntax_highlight: bool
	 * }
	 */
	public function get_all(): array {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return $this->sanitize( array_merge( $this->get_defaults(), $stored ) );
	}

	/**
	 * Returns a single setting value.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback value if key does not exist.
	 * @return mixed
	 */
	public function get( string $key, mixed $default = null ): mixed {
		$all = $this->get_all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Updates plugin settings after sanitization.
	 *
	 * @param array<string, mixed> $values Raw settings array.
	 * @return bool
	 */
	public function update( array $values ): bool {
		$merged    = array_merge( $this->get_all(), $values );
		$sanitized = $this->sanitize( $merged );

		return update_option( self::OPTION_KEY, $sanitized );
	}

	/**
	 * Sanitizes and validates raw settings input.
	 *
	 * @param mixed $raw Raw option value.
	 * @return array{
	 *     additional_themes: list<string>,
	 *     scan_interval: string,
	 *     retention_days: int,
	 *     max_file_size: int,
	 *     history_per_page: int,
	 *     diff_layout: string,
	 *     syntax_highlight: bool
	 * }
	 */
	public function sanitize( mixed $raw ): array {
		$defaults = $this->get_defaults();
		if ( ! is_array( $raw ) ) {
			return $defaults;
		}

		$installed_slugs = array_keys( $this->get_installed_themes() );
		$active_slugs    = $this->get_active_theme_slugs();

		$additional_themes = array();
		if ( isset( $raw['additional_themes'] ) && is_array( $raw['additional_themes'] ) ) {
			foreach ( $raw['additional_themes'] as $slug ) {
				if ( ! is_string( $slug ) ) {
					continue;
				}
				$slug = sanitize_text_field( $slug );
				if ( '' === $slug ) {
					continue;
				}
				if ( in_array( $slug, $installed_slugs, true ) && ! in_array( $slug, $active_slugs, true ) ) {
					$additional_themes[] = $slug;
				}
			}
			$additional_themes = array_values( array_unique( $additional_themes ) );
		}

		$scan_interval = isset( $raw['scan_interval'] ) && is_string( $raw['scan_interval'] )
			? sanitize_key( $raw['scan_interval'] )
			: $defaults['scan_interval'];
		if ( ! in_array( $scan_interval, self::ALLOWED_SCAN_INTERVALS, true ) ) {
			$scan_interval = $defaults['scan_interval'];
		}

		$retention_days = isset( $raw['retention_days'] )
			? (int) $raw['retention_days']
			: $defaults['retention_days'];
		$retention_days = max( self::MIN_RETENTION_DAYS, min( self::MAX_RETENTION_DAYS, $retention_days ) );

		$max_file_size = isset( $raw['max_file_size'] )
			? (int) $raw['max_file_size']
			: $defaults['max_file_size'];
		$max_file_size = max( self::MIN_MAX_FILE_SIZE, min( self::MAX_MAX_FILE_SIZE, $max_file_size ) );

		$history_per_page = isset( $raw['history_per_page'] )
			? (int) $raw['history_per_page']
			: $defaults['history_per_page'];
		$history_per_page = max( self::MIN_HISTORY_PER_PAGE, min( self::MAX_HISTORY_PER_PAGE, $history_per_page ) );

		$diff_layout = isset( $raw['diff_layout'] ) && is_string( $raw['diff_layout'] )
			? sanitize_key( $raw['diff_layout'] )
			: $defaults['diff_layout'];
		if ( ! in_array( $diff_layout, self::ALLOWED_DIFF_LAYOUTS, true ) ) {
			$diff_layout = $defaults['diff_layout'];
		}

		$syntax_highlight = ! empty( $raw['syntax_highlight'] );

		return array(
			'additional_themes' => $additional_themes,
			'scan_interval'     => $scan_interval,
			'retention_days'    => $retention_days,
			'max_file_size'     => $max_file_size,
			'history_per_page'  => $history_per_page,
			'diff_layout'       => $diff_layout,
			'syntax_highlight'  => $syntax_highlight,
		);
	}

	/**
	 * Returns all installed themes indexed by directory slug.
	 *
	 * @return array<string, \WP_Theme>
	 */
	public function get_installed_themes(): array {
		$themes = wp_get_themes();
		return is_array( $themes ) ? $themes : array();
	}

	/**
	 * Returns active theme and parent theme slugs (deduplicated).
	 *
	 * @return list<string>
	 */
	public function get_active_theme_slugs(): array {
		$slugs = array();

		$stylesheet = get_stylesheet();
		if ( is_string( $stylesheet ) && '' !== $stylesheet ) {
			$slugs[] = $stylesheet;
		}

		$template = get_template();
		if ( is_string( $template ) && '' !== $template && ! in_array( $template, $slugs, true ) ) {
			$slugs[] = $template;
		}

		return $slugs;
	}

	/**
	 * Returns all monitored theme slugs (active theme, parent theme, and additional themes).
	 *
	 * @return list<string>
	 */
	public function get_monitored_theme_slugs(): array {
		$active     = $this->get_active_theme_slugs();
		$additional = $this->get( 'additional_themes', array() );

		if ( ! is_array( $additional ) ) {
			$additional = array();
		}

		$installed = array_keys( $this->get_installed_themes() );
		$merged    = array_values( array_unique( array_merge( $active, $additional ) ) );

		return array_values(
			array_filter(
				$merged,
				static fn ( string $slug ): bool => in_array( $slug, $installed, true )
			)
		);
	}

	/**
	 * Returns human-readable labels for scan intervals.
	 *
	 * @return array<string, string>
	 */
	public function get_scan_interval_labels(): array {
		return array(
			'hourly'                  => __( 'Every hour', 'difftrace' ),
			'difftrace_every_6_hours' => __( 'Every 6 hours', 'difftrace' ),
			'twicedaily'              => __( 'Every 12 hours', 'difftrace' ),
			'daily'                   => __( 'Once daily', 'difftrace' ),
			'disabled'                => __( 'Disabled (manual scan only)', 'difftrace' ),
		);
	}

	/**
	 * Returns human-readable labels for default diff layout options.
	 *
	 * @return array<string, string>
	 */
	public function get_diff_layout_labels(): array {
		return array(
			self::DIFF_LAYOUT_UNIFIED => __( 'Unified (top-to-bottom, recommended for long code)', 'difftrace' ),
			self::DIFF_LAYOUT_SPLIT   => __( 'Split (side-by-side)', 'difftrace' ),
		);
	}

	/**
	 * Returns the required WordPress capability to access and operate DiffTrace.
	 *
	 * On multisite networks, theme files are shared across all sites so network theme capability is required.
	 *
	 * @return string
	 */
	public static function get_required_capability(): string {
		return is_multisite() ? 'manage_network_themes' : 'manage_options';
	}

	/**
	 * Returns whether all server-side file modifications are disabled via DISALLOW_FILE_MODS.
	 *
	 * @return bool
	 */
	public function is_file_mods_disabled(): bool {
		return defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS;
	}

	/**
	 * Detects whether the WordPress Theme File Editor is disabled in the current environment.
	 *
	 * @return bool
	 */
	public function is_theme_editor_disabled(): bool {
		return '' !== $this->get_theme_editor_disabled_reason();
	}

	/**
	 * Returns a machine-readable reason why the Theme File Editor is disabled, or empty string if enabled.
	 *
	 * @return string One of 'disallow_file_edit', 'disallow_file_mods', 'capability', or ''.
	 */
	public function get_theme_editor_disabled_reason(): string {
		if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
			return 'disallow_file_edit';
		}

		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			return 'disallow_file_mods';
		}

		if ( is_user_logged_in() && ! current_user_can( 'edit_themes' ) ) {
			return 'capability';
		}

		return '';
	}
}
