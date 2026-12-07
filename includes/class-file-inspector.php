<?php
/**
 * Safe theme file path validation, enumeration, hashing, and binary detection.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Inspects files strictly within monitored WordPress theme directories.
 */
final class File_Inspector {

	/**
	 * Bytes read from the start of a file to inspect for binary data.
	 */
	private const BINARY_SAMPLE_BYTES = 8192;

	/**
	 * Common binary file extensions that should not be rendered as text diffs.
	 *
	 * @var list<string>
	 */
	private const BINARY_EXTENSIONS = array(
		'png',
		'jpg',
		'jpeg',
		'gif',
		'webp',
		'avif',
		'bmp',
		'ico',
		'tif',
		'tiff',
		'psd',
		'woff',
		'woff2',
		'ttf',
		'otf',
		'eot',
		'zip',
		'gz',
		'tgz',
		'bz2',
		'xz',
		'tar',
		'rar',
		'7z',
		'pdf',
		'doc',
		'docx',
		'xls',
		'xlsx',
		'ppt',
		'pptx',
		'mp3',
		'wav',
		'ogg',
		'flac',
		'm4a',
		'mp4',
		'webm',
		'mov',
		'avi',
		'mkv',
		'mo',
		'phar',
		'exe',
		'dll',
		'so',
		'dylib',
		'wasm',
		'sqlite',
		'db',
	);

	/**
	 * Normalizes a theme-relative path to forward slashes and rejects traversal or invalid segments.
	 *
	 * @param string $relative_path Raw relative path.
	 * @return string|null Normalized path, or null if invalid.
	 */
	public function normalize_relative_path( string $relative_path ): ?string {
		if ( '' === $relative_path || str_contains( $relative_path, "\0" ) ) {
			return null;
		}

		$normalized = str_replace( '\\', '/', $relative_path );
		$normalized = ltrim( $normalized, '/' );

		if ( '' === $normalized || str_ends_with( $normalized, '/' ) ) {
			return null;
		}

		// Reject Windows drive letters or stream wrappers (e.g., C:/ or phar://).
		if ( 1 === preg_match( '/^[a-zA-Z]:/', $normalized ) || str_contains( $normalized, '://' ) ) {
			return null;
		}

		$segments = explode( '/', $normalized );
		$clean    = array();

		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return null;
			}
			$clean[] = $segment;
		}

		return implode( '/', $clean );
	}

	/**
	 * Computes the canonical SHA-256 hash for a normalized relative path.
	 *
	 * @param string $normalized_relative_path Normalized relative path.
	 * @return string 64-char hex hash.
	 */
	public function hash_relative_path( string $normalized_relative_path ): string {
		return hash( 'sha256', $normalized_relative_path );
	}

	/**
	 * Prefix used for atomic temporary files during restoration (excluded from scans).
	 */
	public const TEMP_FILE_PREFIX = '.difftrace-tmp-';

	/**
	 * Checks whether a normalized relative path matches the automatic exclusion rules.
	 *
	 * Directory and file comparisons are case-insensitive to protect across Windows and POSIX servers.
	 *
	 * @param string $normalized_relative_path Normalized relative path.
	 * @return bool True if excluded.
	 */
	public function is_excluded_relative_path( string $normalized_relative_path ): bool {
		$segments = explode( '/', $normalized_relative_path );
		$filename = array_pop( $segments );

		$excluded_dirs  = array_map( 'strtolower', Settings::EXCLUDED_DIRECTORIES );
		$excluded_files = array_map( 'strtolower', Settings::EXCLUDED_FILES );

		foreach ( $segments as $dir_name ) {
			if ( in_array( strtolower( $dir_name ), $excluded_dirs, true ) ) {
				return true;
			}
		}

		if ( null !== $filename ) {
			$lower_file = strtolower( $filename );
			if ( in_array( $lower_file, $excluded_files, true ) || str_starts_with( $lower_file, self::TEMP_FILE_PREFIX ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolves and validates the real root directory of an installed WordPress theme.
	 *
	 * @param string $theme_slug Theme directory slug.
	 * @return string|null Canonical real path without trailing separator, or null if invalid/missing.
	 */
	public function get_theme_root_real_path( string $theme_slug ): ?string {
		if ( '' === $theme_slug || str_contains( $theme_slug, "\0" ) || str_contains( $theme_slug, '/' ) || str_contains( $theme_slug, '\\' ) || '..' === $theme_slug ) {
			return null;
		}

		$theme = wp_get_theme( $theme_slug );
		if ( ! $theme->exists() ) {
			return null;
		}

		$raw_dir = $theme->get_stylesheet_directory();
		if ( '' === $raw_dir || is_link( $raw_dir ) || ! is_dir( $raw_dir ) ) {
			return null;
		}

		$real_dir = realpath( $raw_dir );
		if ( false === $real_dir || ! is_dir( $real_dir ) ) {
			return null;
		}

		return rtrim( $real_dir, '/\\' );
	}

	/**
	 * Resolves an existing regular file strictly inside the given theme directory.
	 *
	 * Rejects symlinks (both intermediate directories and the file itself), excluded paths, and escapes.
	 *
	 * @param string $theme_slug    Theme slug.
	 * @param string $relative_path Theme-relative path.
	 * @return string|null Canonical real file path, or null if invalid/outside/symlink/missing.
	 */
	public function resolve_existing_file_path( string $theme_slug, string $relative_path ): ?string {
		$theme_root = $this->get_theme_root_real_path( $theme_slug );
		if ( null === $theme_root ) {
			return null;
		}

		return $this->resolve_existing_file_within_root( $theme_root, $relative_path );
	}

	/**
	 * Resolves an existing regular file strictly inside a known real root directory.
	 *
	 * @param string $root_real_path Canonical real root directory without trailing separator.
	 * @param string $relative_path  Relative path within root.
	 * @return string|null Canonical real file path, or null if rejected.
	 */
	public function resolve_existing_file_within_root( string $root_real_path, string $relative_path ): ?string {
		$normalized = $this->normalize_relative_path( $relative_path );
		if ( null === $normalized || $this->is_excluded_relative_path( $normalized ) ) {
			return null;
		}

		$segments = explode( '/', $normalized );
		$current  = $root_real_path;

		foreach ( $segments as $segment ) {
			$current .= DIRECTORY_SEPARATOR . $segment;
			if ( is_link( $current ) ) {
				return null;
			}
		}

		if ( ! is_file( $current ) ) {
			return null;
		}

		$real_file = realpath( $current );
		if ( false === $real_file ) {
			return null;
		}

		if ( ! $this->is_path_within_root( $real_file, $root_real_path ) ) {
			return null;
		}

		return $real_file;
	}

	/**
	 * Resolves a safe target path inside the given theme directory for restore/create/delete operations.
	 *
	 * Works even when the target file or intermediate subdirectories do not yet exist.
	 *
	 * @param string $theme_slug    Theme slug.
	 * @param string $relative_path Theme-relative path.
	 * @return string|null Safe absolute target path, or null if rejected.
	 */
	public function resolve_target_file_path( string $theme_slug, string $relative_path ): ?string {
		$theme_root = $this->get_theme_root_real_path( $theme_slug );
		if ( null === $theme_root ) {
			return null;
		}

		return $this->resolve_target_file_within_root( $theme_root, $relative_path );
	}

	/**
	 * Resolves a safe target path inside a known real root directory.
	 *
	 * @param string $root_real_path Canonical real root directory without trailing separator.
	 * @param string $relative_path  Relative path within root.
	 * @return string|null Safe absolute target path, or null if rejected.
	 */
	public function resolve_target_file_within_root( string $root_real_path, string $relative_path ): ?string {
		$normalized = $this->normalize_relative_path( $relative_path );
		if ( null === $normalized || $this->is_excluded_relative_path( $normalized ) ) {
			return null;
		}

		$segments        = explode( '/', $normalized );
		$current         = $root_real_path;
		$last_index      = count( $segments ) - 1;
		$deepest_present = $root_real_path;

		foreach ( $segments as $index => $segment ) {
			$current .= DIRECTORY_SEPARATOR . $segment;

			if ( is_link( $current ) ) {
				return null;
			}

			if ( file_exists( $current ) ) {
				// Intermediate segments must be directories, not files.
				if ( $index < $last_index && ! is_dir( $current ) ) {
					return null;
				}
				// Final segment, if present, must not be a directory.
				if ( $index === $last_index && is_dir( $current ) ) {
					return null;
				}

				$real_current = realpath( $current );
				if ( false === $real_current || ! $this->is_path_within_root( $real_current, $root_real_path ) ) {
					return null;
				}

				$deepest_present = $real_current;
			}
		}

		if ( $deepest_present !== $root_real_path && ! $this->is_path_within_root( $deepest_present, $root_real_path ) ) {
			return null;
		}

		return $current;
	}

	/**
	 * Lists all monitorable theme-relative file paths for a given theme.
	 *
	 * Skips symlinks and excluded directories/files. Directory read errors are recorded without aborting.
	 *
	 * @param string $theme_slug Theme slug.
	 * @return array{
	 *     ok: bool,
	 *     theme_root: ?string,
	 *     files: list<string>,
	 *     errors: list<array{theme_slug: string, relative_path: string, message: string}>
	 * }
	 */
	public function list_theme_files( string $theme_slug ): array {
		$theme_root = $this->get_theme_root_real_path( $theme_slug );
		if ( null === $theme_root ) {
			return array(
				'ok'         => false,
				'theme_root' => null,
				'files'      => array(),
				'errors'     => array(
					array(
						'theme_slug'    => $theme_slug,
						'relative_path' => '',
						'message'       => __( 'Theme directory could not be found or is not accessible.', 'difftrace' ),
					),
				),
			);
		}

		$result               = $this->list_files_within_root( $theme_root, $theme_slug );
		$result['theme_root'] = $theme_root;
		return $result;
	}

	/**
	 * Lists all monitorable relative files inside a canonical real root directory.
	 *
	 * @param string $root_real_path Canonical real root directory without trailing separator.
	 * @param string $theme_slug     Theme slug used for error reporting.
	 * @return array{
	 *     ok: bool,
	 *     files: list<string>,
	 *     errors: list<array{theme_slug: string, relative_path: string, message: string}>
	 * }
	 */
	public function list_files_within_root( string $root_real_path, string $theme_slug ): array {
		$files  = array();
		$errors = array();

		$this->scan_directory_recursive( $root_real_path, $root_real_path, '', $theme_slug, $files, $errors );
		sort( $files, SORT_STRING );

		return array(
			'ok'     => true,
			'files'  => $files,
			'errors' => $errors,
		);
	}

	/**
	 * Inspects a single theme file: validates path, hashes contents, detects binary, and reads content within size limit.
	 *
	 * @param string $theme_slug    Theme slug.
	 * @param string $relative_path Theme-relative path.
	 * @param int    $max_file_size Maximum byte size allowed for snapshot storage.
	 * @return array{
	 *     ok: bool,
	 *     relative_path: ?string,
	 *     content_hash: ?string,
	 *     content_size: ?int,
	 *     is_binary: bool,
	 *     too_large: bool,
	 *     content: ?string,
	 *     error: ?string
	 * }
	 */
	public function inspect_file( string $theme_slug, string $relative_path, int $max_file_size ): array {
		$normalized = $this->normalize_relative_path( $relative_path );
		if ( null === $normalized ) {
			return $this->error_inspection( null, __( 'Invalid file path.', 'difftrace' ) );
		}

		$real_path = $this->resolve_existing_file_path( $theme_slug, $normalized );
		if ( null === $real_path ) {
			return $this->error_inspection( $normalized, __( 'File is outside the monitored theme directory, excluded, a symbolic link, or no longer exists.', 'difftrace' ) );
		}

		return $this->inspect_resolved_file( $real_path, $normalized, $max_file_size );
	}

	/**
	 * Inspects an already validated real file path.
	 *
	 * @param string $real_path     Validated real path to an existing regular file.
	 * @param string $normalized    Normalized relative path.
	 * @param int    $max_file_size Maximum byte size allowed for snapshot storage.
	 * @return array{
	 *     ok: bool,
	 *     relative_path: ?string,
	 *     content_hash: ?string,
	 *     content_size: ?int,
	 *     is_binary: bool,
	 *     too_large: bool,
	 *     content: ?string,
	 *     error: ?string
	 * }
	 */
	public function inspect_resolved_file( string $real_path, string $normalized, int $max_file_size ): array {
		clearstatcache( true, $real_path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Guarded filesystem size check with explicit error handling.
		$size = @filesize( $real_path );
		if ( false === $size ) {
			return $this->error_inspection( $normalized, __( 'Could not determine file size.', 'difftrace' ) );
		}

		$size = (int) $size;

		if ( $size > $max_file_size ) {
			// Stream hash without loading large file into memory.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Guarded hash_file with explicit error handling.
			$hash = @hash_file( 'sha256', $real_path );
			if ( false === $hash ) {
				return $this->error_inspection( $normalized, __( 'Could not read file to calculate checksum.', 'difftrace' ) );
			}

			$sample = $this->read_file_sample( $real_path, self::BINARY_SAMPLE_BYTES );
			if ( null === $sample ) {
				return $this->error_inspection( $normalized, __( 'Could not read file header for content inspection.', 'difftrace' ) );
			}

			return array(
				'ok'            => true,
				'relative_path' => $normalized,
				'content_hash'  => $hash,
				'content_size'  => $size,
				'is_binary'     => $this->is_binary_content( $normalized, $sample ),
				'too_large'     => true,
				'content'       => null,
				'error'         => null,
			);
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading validated local theme file.
		$content = @file_get_contents( $real_path );
		if ( false === $content ) {
			return $this->error_inspection( $normalized, __( 'Could not read file contents.', 'difftrace' ) );
		}

		$actual_size = strlen( $content );
		if ( $actual_size > $max_file_size ) {
			return array(
				'ok'            => true,
				'relative_path' => $normalized,
				'content_hash'  => hash( 'sha256', $content ),
				'content_size'  => $actual_size,
				'is_binary'     => $this->is_binary_content( $normalized, substr( $content, 0, self::BINARY_SAMPLE_BYTES ) ),
				'too_large'     => true,
				'content'       => null,
				'error'         => null,
			);
		}

		return array(
			'ok'            => true,
			'relative_path' => $normalized,
			'content_hash'  => hash( 'sha256', $content ),
			'content_size'  => $actual_size,
			'is_binary'     => $this->is_binary_content( $normalized, substr( $content, 0, self::BINARY_SAMPLE_BYTES ) ),
			'too_large'     => false,
			'content'       => $content,
			'error'         => null,
		);
	}

	/**
	 * Determines whether a file should be treated as binary based on extension and content sample.
	 *
	 * @param string $relative_path Normalized relative path.
	 * @param string $sample        Leading bytes of file content.
	 * @return bool True if binary, false if text.
	 */
	public function is_binary_content( string $relative_path, string $sample ): bool {
		$extension = strtolower( pathinfo( $relative_path, PATHINFO_EXTENSION ) );
		if ( '' !== $extension && in_array( $extension, self::BINARY_EXTENSIONS, true ) ) {
			return true;
		}

		if ( '' === $sample ) {
			return false;
		}

		if ( str_contains( $sample, "\0" ) ) {
			return true;
		}

		// Count non-whitespace ASCII control bytes (0x01-0x08, 0x0E-0x1F, 0x7F).
		$control_count = preg_match_all( '/[\x01-\x08\x0E-\x1F\x7F]/', $sample );
		$sample_len    = strlen( $sample );

		if ( false !== $control_count && $sample_len > 0 && ( $control_count / $sample_len ) > 0.10 ) {
			return true;
		}

		return false;
	}

	/**
	 * Recursively scans a directory while strictly skipping symlinks and excluded paths.
	 *
	 * @param string                                                                $root_real_path Canonical root path.
	 * @param string                                                                $current_dir    Current directory path.
	 * @param string                                                                $prefix         Relative path prefix.
	 * @param string                                                                $theme_slug     Theme slug.
	 * @param list<string>                                                          $files          Collected relative file paths.
	 * @param list<array{theme_slug: string, relative_path: string, message: string}> $errors         Collected directory read errors.
	 */
	private function scan_directory_recursive(
		string $root_real_path,
		string $current_dir,
		string $prefix,
		string $theme_slug,
		array &$files,
		array &$errors
	): void {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Guarded scandir with explicit error logging.
		$entries = @scandir( $current_dir );
		if ( false === $entries ) {
			$errors[] = array(
				'theme_slug'    => $theme_slug,
				'relative_path' => $prefix,
				'message'       => __( 'Directory is not readable or could not be listed.', 'difftrace' ),
			);
			return;
		}

		$excluded_dirs  = array_map( 'strtolower', Settings::EXCLUDED_DIRECTORIES );
		$excluded_files = array_map( 'strtolower', Settings::EXCLUDED_FILES );

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$full_path     = $current_dir . DIRECTORY_SEPARATOR . $entry;
			$relative_path = '' === $prefix ? $entry : $prefix . '/' . $entry;
			$lower_entry   = strtolower( $entry );

			// Strictly skip symlinks.
			if ( is_link( $full_path ) ) {
				continue;
			}

			if ( is_dir( $full_path ) ) {
				if ( in_array( $lower_entry, $excluded_dirs, true ) ) {
					continue;
				}

				$real_sub = realpath( $full_path );
				if ( false === $real_sub || ! $this->is_path_within_root( $real_sub, $root_real_path ) ) {
					continue;
				}

				$this->scan_directory_recursive( $root_real_path, $real_sub, $relative_path, $theme_slug, $files, $errors );
				continue;
			}

			if ( is_file( $full_path ) ) {
				if ( in_array( $lower_entry, $excluded_files, true ) || str_starts_with( $lower_entry, self::TEMP_FILE_PREFIX ) ) {
					continue;
				}

				$real_file = realpath( $full_path );
				if ( false === $real_file || ! $this->is_path_within_root( $real_file, $root_real_path ) ) {
					continue;
				}

				$normalized = $this->normalize_relative_path( $relative_path );
				if ( null !== $normalized && ! $this->is_excluded_relative_path( $normalized ) ) {
					$files[] = $normalized;
				}
			}
		}
	}

	/**
	 * Reads up to $max_bytes from the start of a local file.
	 *
	 * @param string $real_path Validated real file path.
	 * @param int    $max_bytes Number of bytes to read.
	 * @return string|null Sample bytes, or null on failure.
	 */
	private function read_file_sample( string $real_path, int $max_bytes ): ?string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reading local sample bytes.
		$handle = @fopen( $real_path, 'rb' );
		if ( false === $handle ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reading bounded header bytes.
		$sample = fread( $handle, $max_bytes );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing local file handle.
		fclose( $handle );

		return false === $sample ? null : $sample;
	}

	/**
	 * Checks whether a canonical real path lies strictly inside a canonical root directory.
	 *
	 * @param string $real_path      Canonical path to test.
	 * @param string $root_real_path Canonical root path without trailing separator.
	 * @return bool
	 */
	private function is_path_within_root( string $real_path, string $root_real_path ): bool {
		$normalized_path = str_replace( '\\', '/', $real_path );
		$normalized_root = rtrim( str_replace( '\\', '/', $root_real_path ), '/' ) . '/';

		if ( PHP_OS_FAMILY === 'Windows' ) {
			return str_starts_with( strtolower( $normalized_path ), strtolower( $normalized_root ) );
		}

		return str_starts_with( $normalized_path, $normalized_root );
	}

	/**
	 * Builds a standardized failed inspection array.
	 *
	 * @param string|null $relative_path Normalized relative path if available.
	 * @param string      $message       Error message.
	 * @return array{
	 *     ok: bool,
	 *     relative_path: ?string,
	 *     content_hash: ?string,
	 *     content_size: ?int,
	 *     is_binary: bool,
	 *     too_large: bool,
	 *     content: ?string,
	 *     error: ?string
	 * }
	 */
	private function error_inspection( ?string $relative_path, string $message ): array {
		return array(
			'ok'            => false,
			'relative_path' => $relative_path,
			'content_hash'  => null,
			'content_size'  => null,
			'is_binary'     => false,
			'too_large'     => false,
			'content'       => null,
			'error'         => $message,
		);
	}
}
