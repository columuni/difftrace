<?php
/**
 * Database repository for DiffTrace revisions, snapshots, and scan logs.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides safe, prepared SQL access to DiffTrace custom tables.
 */
final class Repository {

	public const EVENT_BASELINE = 'baseline';
	public const EVENT_ADDED    = 'added';
	public const EVENT_MODIFIED = 'modified';
	public const EVENT_DELETED  = 'deleted';

	public const SOURCE_EDITOR       = 'editor';
	public const SOURCE_SCAN         = 'scan';
	public const SOURCE_THEME_UPDATE = 'theme_update';
	public const SOURCE_RESTORE      = 'restore';
	public const SOURCE_PRE_RESTORE  = 'pre_restore';

	public const STATUS_STORED    = 'stored';
	public const STATUS_DELETED   = 'deleted';
	public const STATUS_TOO_LARGE = 'too_large';

	public const SCAN_STATUS_RUNNING               = 'running';
	public const SCAN_STATUS_COMPLETED             = 'completed';
	public const SCAN_STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';
	public const SCAN_STATUS_FAILED                = 'failed';

	private const ALLOWED_EVENTS = array(
		self::EVENT_BASELINE,
		self::EVENT_ADDED,
		self::EVENT_MODIFIED,
		self::EVENT_DELETED,
	);

	private const ALLOWED_SOURCES = array(
		self::SOURCE_EDITOR,
		self::SOURCE_SCAN,
		self::SOURCE_THEME_UPDATE,
		self::SOURCE_RESTORE,
		self::SOURCE_PRE_RESTORE,
	);

	private const ALLOWED_STORAGE_STATUSES = array(
		self::STATUS_STORED,
		self::STATUS_DELETED,
		self::STATUS_TOO_LARGE,
	);

	private const PRUNE_CHUNK_SIZE = 500;

	/**
	 * File inspector used for canonical path hashing.
	 *
	 * @var File_Inspector
	 */
	private File_Inspector $inspector;

	/**
	 * Constructor.
	 *
	 * @param File_Inspector|null $inspector Optional file inspector instance.
	 */
	public function __construct( ?File_Inspector $inspector = null ) {
		$this->inspector = $inspector ?? new File_Inspector();
	}

	/**
	 * Stores a file snapshot (gzip-compressed when available) with SHA-256 deduplication.
	 *
	 * @param string      $raw_content   Uncompressed original file content.
	 * @param string|null $expected_hash Optional precomputed SHA-256 hash to verify.
	 * @return array{
	 *     ok: bool,
	 *     snapshot_id: ?int,
	 *     content_hash: string,
	 *     original_size: int,
	 *     stored_size: int,
	 *     error: ?string
	 * }
	 */
	public function store_snapshot( string $raw_content, ?string $expected_hash = null ): array {
		global $wpdb;

		$content_hash  = hash( 'sha256', $raw_content );
		$original_size = strlen( $raw_content );

		if ( null !== $expected_hash && ! hash_equals( $expected_hash, $content_hash ) ) {
			return array(
				'ok'            => false,
				'snapshot_id'   => null,
				'content_hash'  => $content_hash,
				'original_size' => $original_size,
				'stored_size'   => 0,
				'error'         => __( 'Snapshot checksum mismatch before saving.', 'difftrace' ),
			);
		}

		$table = Installer::get_snapshots_table();

		// Reuse existing snapshot if identical content is already stored.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT id, stored_size FROM `{$table}` WHERE content_hash = %s LIMIT 1",
				$content_hash
			),
			ARRAY_A
		);

		if ( is_array( $existing ) && isset( $existing['id'] ) ) {
			return array(
				'ok'            => true,
				'snapshot_id'   => (int) $existing['id'],
				'content_hash'  => $content_hash,
				'original_size' => $original_size,
				'stored_size'   => (int) $existing['stored_size'],
				'error'         => null,
			);
		}

		$compression = 'none';
		$blob        = $raw_content;

		if ( function_exists( 'gzencode' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Guarded gzip compression (RFC 1952) with fallback.
			$compressed = @gzencode( $raw_content, 6 );
			if ( false !== $compressed ) {
				$compression = 'gzip';
				$blob        = $compressed;
			}
		}

		$stored_size = strlen( $blob );
		$now_utc     = gmdate( 'Y-m-d H:i:s' );

		// Use UNHEX(%s) with bin2hex() and INSERT IGNORE to keep SQL ASCII-safe under utf8mb4 connections and handle concurrent inserts cleanly.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table insert.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"INSERT IGNORE INTO `{$table}` (content_hash, compression, original_size, stored_size, content_blob, created_at_utc) VALUES (%s, %s, %d, %d, UNHEX(%s), %s)",
				$content_hash,
				$compression,
				$original_size,
				$stored_size,
				bin2hex( $blob ),
				$now_utc
			)
		);

		if ( false !== $inserted && (int) $inserted > 0 && $wpdb->insert_id > 0 ) {
			return array(
				'ok'            => true,
				'snapshot_id'   => (int) $wpdb->insert_id,
				'content_hash'  => $content_hash,
				'original_size' => $original_size,
				'stored_size'   => $stored_size,
				'error'         => null,
			);
		}

		// Handle possible race condition where another request inserted the same hash concurrently.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup after insert conflict.
		$retry = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT id, stored_size FROM `{$table}` WHERE content_hash = %s LIMIT 1",
				$content_hash
			),
			ARRAY_A
		);

		if ( is_array( $retry ) && isset( $retry['id'] ) ) {
			return array(
				'ok'            => true,
				'snapshot_id'   => (int) $retry['id'],
				'content_hash'  => $content_hash,
				'original_size' => $original_size,
				'stored_size'   => (int) $retry['stored_size'],
				'error'         => null,
			);
		}

		return array(
			'ok'            => false,
			'snapshot_id'   => null,
			'content_hash'  => $content_hash,
			'original_size' => $original_size,
			'stored_size'   => 0,
			'error'         => __( 'Failed to store snapshot in database.', 'difftrace' ),
		);
	}

	/**
	 * Loads, decompresses, and integrity-verifies a stored snapshot by ID.
	 *
	 * @param int         $snapshot_id   Snapshot row ID.
	 * @param string|null $expected_hash Optional SHA-256 hash expected by the revision record.
	 * @return array{
	 *     ok: bool,
	 *     content: ?string,
	 *     content_hash: ?string,
	 *     original_size: int,
	 *     error: ?string
	 * }
	 */
	public function get_snapshot_content( int $snapshot_id, ?string $expected_hash = null ): array {
		global $wpdb;

		if ( $snapshot_id <= 0 ) {
			return array(
				'ok'            => false,
				'content'       => null,
				'content_hash'  => null,
				'original_size' => 0,
				'error'         => __( 'Invalid snapshot ID.', 'difftrace' ),
			);
		}

		$table = Installer::get_snapshots_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT content_hash, compression, original_size, content_blob FROM `{$table}` WHERE id = %d LIMIT 1",
				$snapshot_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return array(
				'ok'            => false,
				'content'       => null,
				'content_hash'  => null,
				'original_size' => 0,
				'error'         => __( 'Snapshot data could not be found.', 'difftrace' ),
			);
		}

		$blob        = (string) ( $row['content_blob'] ?? '' );
		$compression = (string) ( $row['compression'] ?? 'none' );
		$stored_hash = (string) ( $row['content_hash'] ?? '' );

		if ( 'gzip' === $compression ) {
			if ( ! function_exists( 'gzdecode' ) ) {
				return array(
					'ok'            => false,
					'content'       => null,
					'content_hash'  => $stored_hash,
					'original_size' => (int) ( $row['original_size'] ?? 0 ),
					'error'         => __( 'Server zlib extension is unavailable to decompress the snapshot.', 'difftrace' ),
				);
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Guarded gzip decompression with explicit error handling.
			$content = @gzdecode( $blob );
			if ( false === $content ) {
				return array(
					'ok'            => false,
					'content'       => null,
					'content_hash'  => $stored_hash,
					'original_size' => (int) ( $row['original_size'] ?? 0 ),
					'error'         => __( 'Snapshot data is corrupted and could not be decompressed.', 'difftrace' ),
				);
			}
		} elseif ( 'zlib' === $compression ) {
			if ( ! function_exists( 'gzuncompress' ) ) {
				return array(
					'ok'            => false,
					'content'       => null,
					'content_hash'  => $stored_hash,
					'original_size' => (int) ( $row['original_size'] ?? 0 ),
					'error'         => __( 'Server zlib extension is unavailable to decompress the snapshot.', 'difftrace' ),
				);
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Guarded zlib decompression for backward compatibility.
			$content = @gzuncompress( $blob );
			if ( false === $content ) {
				return array(
					'ok'            => false,
					'content'       => null,
					'content_hash'  => $stored_hash,
					'original_size' => (int) ( $row['original_size'] ?? 0 ),
					'error'         => __( 'Snapshot data is corrupted and could not be decompressed.', 'difftrace' ),
				);
			}
		} elseif ( 'none' === $compression ) {
			$content = $blob;
		} else {
			return array(
				'ok'            => false,
				'content'       => null,
				'content_hash'  => $stored_hash,
				'original_size' => (int) ( $row['original_size'] ?? 0 ),
				'error'         => __( 'Unsupported snapshot compression format.', 'difftrace' ),
			);
		}

		$actual_hash = hash( 'sha256', $content );
		if ( ! hash_equals( $stored_hash, $actual_hash ) ) {
			return array(
				'ok'            => false,
				'content'       => null,
				'content_hash'  => $stored_hash,
				'original_size' => (int) ( $row['original_size'] ?? 0 ),
				'error'         => __( 'Snapshot integrity check failed (checksum mismatch).', 'difftrace' ),
			);
		}

		if ( null !== $expected_hash && ! hash_equals( $expected_hash, $actual_hash ) ) {
			return array(
				'ok'            => false,
				'content'       => null,
				'content_hash'  => $stored_hash,
				'original_size' => (int) ( $row['original_size'] ?? 0 ),
				'error'         => __( 'Revision checksum does not match stored snapshot.', 'difftrace' ),
			);
		}

		return array(
			'ok'            => true,
			'content'       => $content,
			'content_hash'  => $actual_hash,
			'original_size' => strlen( $content ),
			'error'         => null,
		);
	}

	/**
	 * Inserts a new revision record.
	 *
	 * @param array{
	 *     theme_slug: string,
	 *     relative_path: string,
	 *     event_type: string,
	 *     source: string,
	 *     storage_status?: string,
	 *     snapshot_id?: ?int,
	 *     content_hash?: ?string,
	 *     content_size?: ?int,
	 *     is_binary?: bool,
	 *     restored_from_id?: ?int,
	 *     status_note?: ?string,
	 *     scan_id?: ?int,
	 *     user_id?: int,
	 *     created_at_utc?: string
	 * } $data Revision metadata.
	 * @return int|null Inserted revision ID, or null on failure.
	 */
	public function insert_revision( array $data ): ?int {
		global $wpdb;

		$normalized_path = $this->inspector->normalize_relative_path( (string) ( $data['relative_path'] ?? '' ) );
		$theme_slug      = sanitize_text_field( (string) ( $data['theme_slug'] ?? '' ) );
		$event_type      = (string) ( $data['event_type'] ?? '' );
		$source          = (string) ( $data['source'] ?? '' );
		$storage_status  = (string) ( $data['storage_status'] ?? self::STATUS_STORED );

		if (
			'' === $theme_slug ||
			null === $normalized_path ||
			! in_array( $event_type, self::ALLOWED_EVENTS, true ) ||
			! in_array( $source, self::ALLOWED_SOURCES, true ) ||
			! in_array( $storage_status, self::ALLOWED_STORAGE_STATUSES, true )
		) {
			return null;
		}

		$columns = array(
			'theme_slug'     => $theme_slug,
			'relative_path'  => $normalized_path,
			'path_hash'      => $this->inspector->hash_relative_path( $normalized_path ),
			'event_type'     => $event_type,
			'source'         => $source,
			'storage_status' => $storage_status,
			'is_binary'      => ! empty( $data['is_binary'] ) ? 1 : 0,
			'user_id'        => max( 0, (int) ( $data['user_id'] ?? 0 ) ),
			'created_at_utc' => isset( $data['created_at_utc'] ) && '' !== $data['created_at_utc']
				? (string) $data['created_at_utc']
				: gmdate( 'Y-m-d H:i:s' ),
		);
		$formats = array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' );

		if ( isset( $data['snapshot_id'] ) && null !== $data['snapshot_id'] ) {
			$columns['snapshot_id'] = (int) $data['snapshot_id'];
			$formats[]              = '%d';
		}
		if ( isset( $data['content_hash'] ) && null !== $data['content_hash'] ) {
			$columns['content_hash'] = (string) $data['content_hash'];
			$formats[]               = '%s';
		}
		if ( isset( $data['content_size'] ) && null !== $data['content_size'] ) {
			$columns['content_size'] = max( 0, (int) $data['content_size'] );
			$formats[]               = '%d';
		}
		if ( isset( $data['lines_added'] ) && null !== $data['lines_added'] ) {
			$columns['lines_added'] = max( 0, (int) $data['lines_added'] );
			$formats[]              = '%d';
		}
		if ( isset( $data['lines_removed'] ) && null !== $data['lines_removed'] ) {
			$columns['lines_removed'] = max( 0, (int) $data['lines_removed'] );
			$formats[]                = '%d';
		}
		if ( isset( $data['lines_changed'] ) && null !== $data['lines_changed'] ) {
			$columns['lines_changed'] = max( 0, (int) $data['lines_changed'] );
			$formats[]                = '%d';
		}
		if ( isset( $data['restored_from_id'] ) && null !== $data['restored_from_id'] ) {
			$columns['restored_from_id'] = (int) $data['restored_from_id'];
			$formats[]                   = '%d';
		}
		if ( isset( $data['status_note'] ) && null !== $data['status_note'] ) {
			$columns['status_note'] = (string) $data['status_note'];
			$formats[]              = '%s';
		}
		if ( isset( $data['scan_id'] ) && null !== $data['scan_id'] ) {
			$columns['scan_id'] = (int) $data['scan_id'];
			$formats[]          = '%d';
		}

		$table = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table insert.
		$inserted = $wpdb->insert( $table, $columns, $formats );
		if ( false === $inserted || $wpdb->insert_id <= 0 ) {
			return null;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Fetches a single revision by ID.
	 *
	 * @param int $revision_id Revision ID.
	 * @return array<string, mixed>|null
	 */
	public function get_revision( int $revision_id ): ?array {
		global $wpdb;

		if ( $revision_id <= 0 ) {
			return null;
		}

		$table = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT * FROM `{$table}` WHERE id = %d LIMIT 1",
				$revision_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate_revision( $row ) : null;
	}

	/**
	 * Returns the latest revision recorded for a specific theme file.
	 *
	 * @param string $theme_slug    Theme slug.
	 * @param string $relative_path Theme-relative path.
	 * @return array<string, mixed>|null
	 */
	public function get_latest_revision_for_file( string $theme_slug, string $relative_path ): ?array {
		global $wpdb;

		$normalized = $this->inspector->normalize_relative_path( $relative_path );
		if ( '' === $theme_slug || null === $normalized ) {
			return null;
		}

		$path_hash = $this->inspector->hash_relative_path( $normalized );
		$table     = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT * FROM `{$table}` WHERE theme_slug = %s AND path_hash = %s ORDER BY id DESC LIMIT 1",
				$theme_slug,
				$path_hash
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate_revision( $row ) : null;
	}

	/**
	 * Returns the immediately preceding revision before a given revision ID for the same file.
	 *
	 * @param string $theme_slug         Theme slug.
	 * @param string $relative_path      Theme-relative path.
	 * @param int    $before_revision_id Reference revision ID.
	 * @return array<string, mixed>|null
	 */
	public function get_previous_revision( string $theme_slug, string $relative_path, int $before_revision_id ): ?array {
		global $wpdb;

		$normalized = $this->inspector->normalize_relative_path( $relative_path );
		if ( '' === $theme_slug || null === $normalized || $before_revision_id <= 0 ) {
			return null;
		}

		$path_hash = $this->inspector->hash_relative_path( $normalized );
		$table     = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT * FROM `{$table}` WHERE theme_slug = %s AND path_hash = %s AND id < %d ORDER BY id DESC LIMIT 1",
				$theme_slug,
				$path_hash,
				$before_revision_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate_revision( $row ) : null;
	}

	/**
	 * Returns the most recent revision with a stored snapshot before the given revision ID.
	 *
	 * Useful on deletion rows so users can quickly inspect or restore the last known content.
	 *
	 * @param string $theme_slug         Theme slug.
	 * @param string $relative_path      Theme-relative path.
	 * @param int    $before_revision_id Reference revision ID.
	 * @return array<string, mixed>|null
	 */
	public function get_previous_stored_revision( string $theme_slug, string $relative_path, int $before_revision_id ): ?array {
		global $wpdb;

		$normalized = $this->inspector->normalize_relative_path( $relative_path );
		if ( '' === $theme_slug || null === $normalized || $before_revision_id <= 0 ) {
			return null;
		}

		$path_hash = $this->inspector->hash_relative_path( $normalized );
		$table     = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT * FROM `{$table}` WHERE theme_slug = %s AND path_hash = %s AND id < %d AND storage_status = %s AND snapshot_id IS NOT NULL ORDER BY id DESC LIMIT 1",
				$theme_slug,
				$path_hash,
				$before_revision_id,
				self::STATUS_STORED
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate_revision( $row ) : null;
	}

	/**
	 * Lists revisions for a single file ordered newest-first.
	 *
	 * @param string $theme_slug    Theme slug.
	 * @param string $relative_path Theme-relative path.
	 * @param int    $limit         Maximum number of revisions to return.
	 * @return list<array<string, mixed>>
	 */
	public function get_file_revisions( string $theme_slug, string $relative_path, int $limit = 100 ): array {
		global $wpdb;

		$normalized = $this->inspector->normalize_relative_path( $relative_path );
		if ( '' === $theme_slug || null === $normalized ) {
			return array();
		}

		$path_hash = $this->inspector->hash_relative_path( $normalized );
		$limit     = max( 1, min( 500, $limit ) );
		$table     = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT * FROM `{$table}` WHERE theme_slug = %s AND path_hash = %s ORDER BY id DESC LIMIT %d",
				$theme_slug,
				$path_hash,
				$limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( array( $this, 'hydrate_revision' ), $rows );
	}

	/**
	 * Checks whether any revision has ever been recorded for the given theme.
	 *
	 * @param string $theme_slug Theme slug.
	 * @return bool
	 */
	public function has_theme_revisions( string $theme_slug ): bool {
		global $wpdb;

		if ( '' === $theme_slug ) {
			return false;
		}

		$table = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT 1 FROM `{$table}` WHERE theme_slug = %s LIMIT 1",
				$theme_slug
			)
		);

		return null !== $found;
	}

	/**
	 * Checks whether the given theme has already completed at least one scan-sourced revision.
	 *
	 * Ensures editor edits made before the first scan do not prevent remaining files from being recorded as baseline.
	 *
	 * @param string $theme_slug Theme slug.
	 * @return bool
	 */
	public function has_theme_scan_revisions( string $theme_slug ): bool {
		global $wpdb;

		if ( '' === $theme_slug ) {
			return false;
		}

		$table = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT 1 FROM `{$table}` WHERE theme_slug = %s AND source IN (%s, %s) LIMIT 1",
				$theme_slug,
				self::SOURCE_SCAN,
				self::SOURCE_THEME_UPDATE
			)
		);

		return null !== $found;
	}

	/**
	 * Returns relative paths whose latest revision for a theme is not marked deleted.
	 *
	 * @param string $theme_slug Theme slug.
	 * @return list<string>
	 */
	public function get_latest_non_deleted_paths_for_theme( string $theme_slug ): array {
		global $wpdb;

		if ( '' === $theme_slug ) {
			return array();
		}

		$table = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table aggregation.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT r.relative_path
				FROM `{$table}` AS r
				INNER JOIN (
					SELECT path_hash, MAX(id) AS max_id
					FROM `{$table}`
					WHERE theme_slug = %s
					GROUP BY path_hash
				) AS latest ON r.id = latest.max_id
				WHERE r.event_type <> %s
				ORDER BY r.relative_path ASC",
				$theme_slug,
				self::EVENT_DELETED
			)
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_values( array_map( 'strval', $rows ) );
	}

	/**
	 * Queries revisions with filtering and pagination for admin list views and future integrations.
	 *
	 * @param array{
	 *     theme_slug?: string,
	 *     search?: string,
	 *     event_type?: string,
	 *     source?: string,
	 *     include_baseline?: bool,
	 *     date_from_utc?: string,
	 *     date_to_utc?: string,
	 *     page?: int,
	 *     per_page?: int
	 * } $filters Query filter options.
	 * @return array{
	 *     items: list<array<string, mixed>>,
	 *     total: int,
	 *     page: int,
	 *     per_page: int
	 * }
	 */
	public function query_revisions( array $filters = array() ): array {
		global $wpdb;

		$table  = Installer::get_revisions_table();
		$where  = array( '1 = 1' );
		$params = array();

		if ( ! empty( $filters['theme_slug'] ) && is_string( $filters['theme_slug'] ) ) {
			$where[]  = 'theme_slug = %s';
			$params[] = sanitize_text_field( $filters['theme_slug'] );
		}

		if ( ! empty( $filters['search'] ) && is_string( $filters['search'] ) ) {
			$where[]  = 'relative_path LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
		}

		$event_type = isset( $filters['event_type'] ) && is_string( $filters['event_type'] ) ? $filters['event_type'] : '';
		if ( '' !== $event_type && in_array( $event_type, self::ALLOWED_EVENTS, true ) ) {
			$where[]  = 'event_type = %s';
			$params[] = $event_type;
		} else {
			$include_baseline = ! empty( $filters['include_baseline'] );
			if ( ! $include_baseline ) {
				$where[]  = 'event_type <> %s';
				$params[] = self::EVENT_BASELINE;
			}
		}

		$source = isset( $filters['source'] ) && is_string( $filters['source'] ) ? $filters['source'] : '';
		if ( '' !== $source && in_array( $source, self::ALLOWED_SOURCES, true ) ) {
			$where[]  = 'source = %s';
			$params[] = $source;
		}

		if ( ! empty( $filters['date_from_utc'] ) && is_string( $filters['date_from_utc'] ) ) {
			$where[]  = 'created_at_utc >= %s';
			$params[] = $filters['date_from_utc'];
		}

		if ( ! empty( $filters['date_to_utc'] ) && is_string( $filters['date_to_utc'] ) ) {
			$where[]  = 'created_at_utc <= %s';
			$params[] = $filters['date_to_utc'];
		}

		$page     = max( 1, (int) ( $filters['page'] ?? 1 ) );
		$per_page = max( 1, min( 100, (int) ( $filters['per_page'] ?? 20 ) ) );
		$offset   = ( $page - 1 ) * $per_page;

		$orderby   = isset( $filters['orderby'] ) && is_string( $filters['orderby'] ) ? $filters['orderby'] : 'created_at';
		$order_raw = isset( $filters['order'] ) && is_string( $filters['order'] ) ? strtolower( $filters['order'] ) : 'desc';
		$order_sql = 'asc' === $order_raw ? 'ASC' : 'DESC';

		$order_by_sql = match ( $orderby ) {
			'lines_changed' => "CASE WHEN lines_changed IS NULL THEN 1 ELSE 0 END ASC, lines_changed {$order_sql}, id DESC",
			'content_size'  => "CASE WHEN content_size IS NULL THEN 1 ELSE 0 END ASC, content_size {$order_sql}, id DESC",
			default         => "created_at_utc {$order_sql}, id {$order_sql}",
		};

		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM `{$table}` WHERE {$where_sql}";
		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Built strictly from static clauses and %s placeholders.
			$count_sql = $wpdb->prepare( $count_sql, $params );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$total = (int) $wpdb->get_var( $count_sql );

		$list_params = array_merge( $params, array( $per_page, $offset ) );
		$list_sql    = "SELECT * FROM `{$table}` WHERE {$where_sql} ORDER BY {$order_by_sql} LIMIT %d OFFSET %d";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Built strictly from static clauses and placeholders.
		$prepared_list_sql = $wpdb->prepare( $list_sql, $list_params );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$rows = $wpdb->get_results( $prepared_list_sql, ARRAY_A );

		$items = is_array( $rows ) ? array_map( array( $this, 'hydrate_revision' ), $rows ) : array();

		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Returns distinct theme slugs currently present in the revisions table.
	 *
	 * @return list<string>
	 */
	public function get_distinct_themes_in_revisions(): array {
		global $wpdb;

		$table = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
		$rows = $wpdb->get_col( "SELECT DISTINCT theme_slug FROM `{$table}` ORDER BY theme_slug ASC" );

		return is_array( $rows ) ? array_values( array_map( 'strval', $rows ) ) : array();
	}

	/**
	 * Creates a new scan log row.
	 *
	 * @param string       $trigger_type  'manual' or 'cron'.
	 * @param list<string> $target_themes List of monitored theme slugs.
	 * @param int          $user_id       Initiating user ID (0 for cron).
	 * @return int|null Inserted scan ID, or null on failure.
	 */
	public function create_scan( string $trigger_type, array $target_themes, int $user_id = 0 ): ?int {
		global $wpdb;

		$trigger_type = in_array( $trigger_type, array( 'manual', 'cron', 'theme_update' ), true ) ? $trigger_type : 'manual';
		$table        = Installer::get_scans_table();
		$encoded      = wp_json_encode( array_values( $target_themes ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table insert.
		$inserted = $wpdb->insert(
			$table,
			array(
				'trigger_type'   => $trigger_type,
				'status'         => self::SCAN_STATUS_RUNNING,
				'target_themes'  => false === $encoded ? '[]' : $encoded,
				'started_at_utc' => gmdate( 'Y-m-d H:i:s' ),
				'user_id'        => max( 0, $user_id ),
			),
			array( '%s', '%s', '%s', '%s', '%d' )
		);

		if ( false === $inserted || $wpdb->insert_id <= 0 ) {
			return null;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Updates progress, counters, status, or error details for a scan record.
	 *
	 * @param int                  $scan_id Scan ID.
	 * @param array<string, mixed> $fields  Allowed column updates.
	 * @return bool
	 */
	public function update_scan( int $scan_id, array $fields ): bool {
		global $wpdb;

		if ( $scan_id <= 0 ) {
			return false;
		}

		$allowed_int = array(
			'total_files',
			'processed_files',
			'baseline_count',
			'added_count',
			'modified_count',
			'deleted_count',
			'error_count',
		);

		$update_data = array();
		$formats     = array();

		foreach ( $allowed_int as $col ) {
			if ( array_key_exists( $col, $fields ) ) {
				$update_data[ $col ] = max( 0, (int) $fields[ $col ] );
				$formats[]           = '%d';
			}
		}

		if ( isset( $fields['status'] ) && is_string( $fields['status'] ) ) {
			$allowed_statuses = array(
				self::SCAN_STATUS_RUNNING,
				self::SCAN_STATUS_COMPLETED,
				self::SCAN_STATUS_COMPLETED_WITH_ERRORS,
				self::SCAN_STATUS_FAILED,
			);
			if ( in_array( $fields['status'], $allowed_statuses, true ) ) {
				$update_data['status'] = $fields['status'];
				$formats[]             = '%s';
			}
		}

		if ( array_key_exists( 'error_details', $fields ) ) {
			if ( is_array( $fields['error_details'] ) ) {
				$encoded                      = wp_json_encode( $fields['error_details'] );
				$update_data['error_details'] = false === $encoded ? '[]' : $encoded;
			} else {
				$update_data['error_details'] = null === $fields['error_details'] ? null : (string) $fields['error_details'];
			}
			$formats[] = '%s';
		}

		if ( array_key_exists( 'finished_at_utc', $fields ) && is_string( $fields['finished_at_utc'] ) ) {
			$update_data['finished_at_utc'] = $fields['finished_at_utc'];
			$formats[]                      = '%s';
		}

		if ( empty( $update_data ) ) {
			return false;
		}

		$table = Installer::get_scans_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table update.
		$updated = $wpdb->update(
			$table,
			$update_data,
			array( 'id' => $scan_id ),
			$formats,
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Fetches a scan log row by ID.
	 *
	 * @param int $scan_id Scan ID.
	 * @return array<string, mixed>|null
	 */
	public function get_scan( int $scan_id ): ?array {
		global $wpdb;

		if ( $scan_id <= 0 ) {
			return null;
		}

		$table = Installer::get_scans_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT * FROM `{$table}` WHERE id = %d LIMIT 1",
				$scan_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate_scan( $row ) : null;
	}

	/**
	 * Fetches the most recent scan record.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_latest_scan(): ?array {
		global $wpdb;

		$table = Installer::get_scans_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
		$row = $wpdb->get_row( "SELECT * FROM `{$table}` ORDER BY id DESC LIMIT 1", ARRAY_A );

		return is_array( $row ) ? $this->hydrate_scan( $row ) : null;
	}

	/**
	 * Marks stale running scan records as failed after lock expiration.
	 *
	 * @param int    $older_than_seconds Age threshold in seconds.
	 * @param string $reason             Failure reason stored in error_details.
	 * @return int Number of scan rows updated.
	 */
	public function mark_stale_running_scans_failed( int $older_than_seconds, string $reason ): int {
		global $wpdb;

		$table       = Installer::get_scans_table();
		$cutoff_utc  = gmdate( 'Y-m-d H:i:s', time() - max( 1, $older_than_seconds ) );
		$now_utc     = gmdate( 'Y-m-d H:i:s' );
		$error_json  = wp_json_encode(
			array(
				array(
					'theme_slug'    => '',
					'relative_path' => '',
					'message'       => $reason,
				),
			)
		);
		$error_value = false === $error_json ? '[]' : $error_json;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table update.
		$affected = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"UPDATE `{$table}`
				SET status = %s,
					finished_at_utc = %s,
					error_count = GREATEST(error_count, 1),
					error_details = COALESCE(error_details, %s)
				WHERE status = %s AND started_at_utc < %s",
				self::SCAN_STATUS_FAILED,
				$now_utc,
				$error_value,
				self::SCAN_STATUS_RUNNING,
				$cutoff_utc
			)
		);

		return false === $affected ? 0 : (int) $affected;
	}

	/**
	 * Prunes expired revision rows while protecting the latest non-deleted baseline for every file.
	 *
	 * Latest rows that represent deleted files and are older than the cutoff are also eligible for pruning.
	 *
	 * @param string $cutoff_utc UTC datetime string (Y-m-d H:i:s).
	 * @return int Total deleted revision rows.
	 */
	public function prune_expired_revisions( string $cutoff_utc ): int {
		global $wpdb;

		$table         = Installer::get_revisions_table();
		$total_deleted = 0;

		while ( true ) {
			// Select expired revision IDs in chunks to avoid MySQL Error 1093 and long locks.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table maintenance.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
					"SELECT r.id
					FROM `{$table}` AS r
					LEFT JOIN (
						SELECT theme_slug, path_hash, MAX(id) AS max_id
						FROM `{$table}`
						GROUP BY theme_slug, path_hash
					) AS latest ON r.id = latest.max_id
					WHERE r.created_at_utc < %s
						AND ( latest.max_id IS NULL OR r.event_type = %s )
					ORDER BY r.id ASC
					LIMIT %d",
					$cutoff_utc,
					self::EVENT_DELETED,
					self::PRUNE_CHUNK_SIZE
				)
			);

			if ( ! is_array( $ids ) || empty( $ids ) ) {
				break;
			}

			$int_ids      = array_map( 'intval', $ids );
			$placeholders = implode( ',', array_fill( 0, count( $int_ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table maintenance.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Controlled table name and dynamic integer placeholders.
					"DELETE FROM `{$table}` WHERE id IN ({$placeholders})",
					$int_ids
				)
			);

			if ( false === $deleted || 0 === $deleted ) {
				break;
			}

			$total_deleted += (int) $deleted;

			if ( count( $int_ids ) < self::PRUNE_CHUNK_SIZE ) {
				break;
			}
		}

		return $total_deleted;
	}

	/**
	 * Deletes snapshot rows that are no longer referenced by any revision.
	 *
	 * @return int Total deleted snapshot rows.
	 */
	public function prune_orphan_snapshots(): int {
		global $wpdb;

		$snapshots_table = Installer::get_snapshots_table();
		$revisions_table = Installer::get_revisions_table();
		$total_deleted   = 0;

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table maintenance.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table names.
					"SELECT s.id
					FROM `{$snapshots_table}` AS s
					LEFT JOIN `{$revisions_table}` AS r ON r.snapshot_id = s.id
					WHERE r.id IS NULL
					ORDER BY s.id ASC
					LIMIT %d",
					self::PRUNE_CHUNK_SIZE
				)
			);

			if ( ! is_array( $ids ) || empty( $ids ) ) {
				break;
			}

			$int_ids      = array_map( 'intval', $ids );
			$placeholders = implode( ',', array_fill( 0, count( $int_ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table maintenance.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Controlled table name and dynamic integer placeholders.
					"DELETE FROM `{$snapshots_table}` WHERE id IN ({$placeholders})",
					$int_ids
				)
			);

			if ( false === $deleted || 0 === $deleted ) {
				break;
			}

			$total_deleted += (int) $deleted;

			if ( count( $int_ids ) < self::PRUNE_CHUNK_SIZE ) {
				break;
			}
		}

		return $total_deleted;
	}

	/**
	 * Deletes old completed/failed scan logs no longer referenced by revisions while keeping recent records.
	 *
	 * @param string $cutoff_utc  UTC datetime threshold.
	 * @param int    $keep_recent Minimum number of most recent scan records to preserve.
	 * @return int Total deleted scan rows.
	 */
	public function prune_old_scans( string $cutoff_utc, int $keep_recent = 20 ): int {
		global $wpdb;

		$scans_table     = Installer::get_scans_table();
		$revisions_table = Installer::get_revisions_table();
		$keep_recent     = max( 1, $keep_recent );

		// Find the ID boundary for the newest $keep_recent scan records.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table maintenance.
		$recent_ids = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT id FROM `{$scans_table}` ORDER BY id DESC LIMIT %d",
				$keep_recent
			)
		);

		if ( ! is_array( $recent_ids ) || count( $recent_ids ) < $keep_recent ) {
			return 0;
		}

		$min_keep_id   = min( array_map( 'intval', $recent_ids ) );
		$total_deleted = 0;

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table maintenance.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table names.
					"SELECT sc.id
					FROM `{$scans_table}` AS sc
					LEFT JOIN `{$revisions_table}` AS r ON r.scan_id = sc.id
					WHERE sc.id < %d
						AND sc.status <> %s
						AND sc.started_at_utc < %s
						AND r.id IS NULL
					ORDER BY sc.id ASC
					LIMIT %d",
					$min_keep_id,
					self::SCAN_STATUS_RUNNING,
					$cutoff_utc,
					self::PRUNE_CHUNK_SIZE
				)
			);

			if ( ! is_array( $ids ) || empty( $ids ) ) {
				break;
			}

			$int_ids      = array_map( 'intval', $ids );
			$placeholders = implode( ',', array_fill( 0, count( $int_ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table maintenance.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Controlled table name and dynamic integer placeholders.
					"DELETE FROM `{$scans_table}` WHERE id IN ({$placeholders})",
					$int_ids
				)
			);

			if ( false === $deleted || 0 === $deleted ) {
				break;
			}

			$total_deleted += (int) $deleted;

			if ( count( $int_ids ) < self::PRUNE_CHUNK_SIZE ) {
				break;
			}
		}

		return $total_deleted;
	}

	/**
	 * Returns estimated database and snapshot storage statistics for DiffTrace tables.
	 *
	 * @return array{
	 *     revisions_count: int,
	 *     change_revisions_count: int,
	 *     snapshots_count: int,
	 *     scans_count: int,
	 *     snapshots_stored_bytes: int,
	 *     snapshots_original_bytes: int,
	 *     db_estimated_bytes: ?int
	 * }
	 */
	public function get_storage_stats(): array {
		global $wpdb;

		$revisions_table = Installer::get_revisions_table();
		$snapshots_table = Installer::get_snapshots_table();
		$scans_table     = Installer::get_scans_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
		$rev_counts = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT COUNT(*) AS total_count, SUM(CASE WHEN event_type <> %s THEN 1 ELSE 0 END) AS change_count FROM `{$revisions_table}`",
				self::EVENT_BASELINE
			),
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
		$snap_stats = $wpdb->get_row(
			"SELECT COUNT(*) AS total_count, COALESCE(SUM(stored_size), 0) AS stored_bytes, COALESCE(SUM(original_size), 0) AS original_bytes FROM `{$snapshots_table}`",
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
		$scans_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$scans_table}`" );

		$db_estimated_bytes = null;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only table status estimate.
		$status_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SHOW TABLE STATUS WHERE Name IN (%s, %s, %s)',
				$revisions_table,
				$snapshots_table,
				$scans_table
			),
			ARRAY_A
		);

		if ( is_array( $status_rows ) && ! empty( $status_rows ) ) {
			$sum = 0;
			foreach ( $status_rows as $s_row ) {
				if ( ! is_array( $s_row ) ) {
					continue;
				}
				$data_len  = isset( $s_row['Data_length'] ) ? (int) $s_row['Data_length'] : (int) ( $s_row['data_length'] ?? 0 );
				$index_len = isset( $s_row['Index_length'] ) ? (int) $s_row['Index_length'] : (int) ( $s_row['index_length'] ?? 0 );
				$sum      += max( 0, $data_len ) + max( 0, $index_len );
			}
			$db_estimated_bytes = $sum;
		}

		return array(
			'revisions_count'          => is_array( $rev_counts ) ? (int) ( $rev_counts['total_count'] ?? 0 ) : 0,
			'change_revisions_count'   => is_array( $rev_counts ) ? (int) ( $rev_counts['change_count'] ?? 0 ) : 0,
			'snapshots_count'          => is_array( $snap_stats ) ? (int) ( $snap_stats['total_count'] ?? 0 ) : 0,
			'scans_count'              => max( 0, $scans_count ),
			'snapshots_stored_bytes'   => is_array( $snap_stats ) ? max( 0, (int) ( $snap_stats['stored_bytes'] ?? 0 ) ) : 0,
			'snapshots_original_bytes' => is_array( $snap_stats ) ? max( 0, (int) ( $snap_stats['original_bytes'] ?? 0 ) ) : 0,
			'db_estimated_bytes'       => $db_estimated_bytes,
		);
	}

	/**
	 * Identifies which of the given revision IDs are the latest (protected baseline) record for their file.
	 *
	 * Protecting each file's newest revision prevents false re-detection on subsequent scans.
	 *
	 * @param list<int> $revision_ids Revision IDs to check.
	 * @return array<int, true> Map of protected revision ID => true.
	 */
	public function get_protected_latest_ids_for_revisions( array $revision_ids ): array {
		global $wpdb;

		$clean_ids = array_values( array_unique( array_filter( array_map( 'intval', $revision_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( empty( $clean_ids ) ) {
			return array();
		}

		$table        = Installer::get_revisions_table();
		$placeholders = implode( ',', array_fill( 0, count( $clean_ids ), '%d' ) );

		// Find any ID among $clean_ids that has no newer revision for the same (theme_slug, path_hash).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
		$protected = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Controlled table name and dynamic integer placeholders.
				"SELECT r.id
				FROM `{$table}` AS r
				WHERE r.id IN ({$placeholders})
					AND NOT EXISTS (
						SELECT 1
						FROM `{$table}` AS newer
						WHERE newer.theme_slug = r.theme_slug
							AND newer.path_hash = r.path_hash
							AND newer.id > r.id
					)",
				$clean_ids
			)
		);

		$map = array();
		if ( is_array( $protected ) ) {
			foreach ( $protected as $pid ) {
				$int_id = (int) $pid;
				if ( $int_id > 0 ) {
					$map[ $int_id ] = true;
				}
			}
		}

		return $map;
	}

	/**
	 * Safely deletes specific revision rows from the database while protecting each file's latest baseline.
	 *
	 * Never touches theme files on disk. Immediately removes snapshots that become unreferenced.
	 *
	 * @param list<int> $revision_ids Revision IDs requested for deletion.
	 * @return array{deleted: int, skipped_protected: int, snapshots_deleted: int}
	 */
	public function delete_revisions( array $revision_ids ): array {
		global $wpdb;

		$clean_ids = array_values( array_unique( array_filter( array_map( 'intval', $revision_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( empty( $clean_ids ) ) {
			return array(
				'deleted'           => 0,
				'skipped_protected' => 0,
				'snapshots_deleted' => 0,
			);
		}

		$protected_map     = $this->get_protected_latest_ids_for_revisions( $clean_ids );
		$deletable_ids     = array();
		$skipped_protected = 0;

		foreach ( $clean_ids as $id ) {
			if ( isset( $protected_map[ $id ] ) ) {
				++$skipped_protected;
			} else {
				$deletable_ids[] = $id;
			}
		}

		if ( empty( $deletable_ids ) ) {
			return array(
				'deleted'           => 0,
				'skipped_protected' => $skipped_protected,
				'snapshots_deleted' => 0,
			);
		}

		$table         = Installer::get_revisions_table();
		$total_deleted = 0;

		foreach ( array_chunk( $deletable_ids, self::PRUNE_CHUNK_SIZE ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table delete.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Controlled table name and dynamic integer placeholders.
					"DELETE FROM `{$table}` WHERE id IN ({$placeholders})",
					$chunk
				)
			);
			if ( false !== $deleted ) {
				$total_deleted += (int) $deleted;
			}
		}

		$snapshots_deleted = $total_deleted > 0 ? $this->prune_orphan_snapshots() : 0;

		return array(
			'deleted'           => $total_deleted,
			'skipped_protected' => $skipped_protected,
			'snapshots_deleted' => $snapshots_deleted,
		);
	}

	/**
	 * Deletes all past revisions across every file while preserving each file's latest baseline revision.
	 *
	 * Also removes newly orphaned snapshots and old unreferenced scan records (keeping the latest scan record).
	 * Never modifies theme files on disk.
	 *
	 * @return array{revisions_deleted: int, snapshots_deleted: int, scans_deleted: int}
	 */
	public function purge_old_revisions_keep_latest(): array {
		global $wpdb;

		$table         = Installer::get_revisions_table();
		$total_deleted = 0;

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table maintenance.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
					"SELECT r.id
					FROM `{$table}` AS r
					LEFT JOIN (
						SELECT theme_slug, path_hash, MAX(id) AS max_id
						FROM `{$table}`
						GROUP BY theme_slug, path_hash
					) AS latest ON r.id = latest.max_id
					WHERE latest.max_id IS NULL
					ORDER BY r.id ASC
					LIMIT %d",
					self::PRUNE_CHUNK_SIZE
				)
			);

			if ( ! is_array( $ids ) || empty( $ids ) ) {
				break;
			}

			$int_ids      = array_map( 'intval', $ids );
			$placeholders = implode( ',', array_fill( 0, count( $int_ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table maintenance.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Controlled table name and dynamic integer placeholders.
					"DELETE FROM `{$table}` WHERE id IN ({$placeholders})",
					$int_ids
				)
			);

			if ( false === $deleted || 0 === $deleted ) {
				break;
			}

			$total_deleted += (int) $deleted;

			if ( count( $int_ids ) < self::PRUNE_CHUNK_SIZE ) {
				break;
			}
		}

		$snapshots_deleted = $this->prune_orphan_snapshots();
		$scans_deleted     = $this->prune_old_scans( gmdate( 'Y-m-d H:i:s', time() + 60 ), 1 );

		return array(
			'revisions_deleted' => $total_deleted,
			'snapshots_deleted' => $snapshots_deleted,
			'scans_deleted'     => $scans_deleted,
		);
	}

	/**
	 * Updates cached line change counts for a single revision row.
	 *
	 * @param int      $revision_id   Revision ID.
	 * @param int|null $lines_added   Added line count.
	 * @param int|null $lines_removed Removed line count.
	 * @param int|null $lines_changed Total changed line count.
	 * @return bool
	 */
	public function update_revision_line_stats( int $revision_id, ?int $lines_added, ?int $lines_removed, ?int $lines_changed ): bool {
		global $wpdb;

		if ( $revision_id <= 0 || null === $lines_added || null === $lines_removed || null === $lines_changed ) {
			return false;
		}

		$table = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table update.
		$updated = $wpdb->update(
			$table,
			array(
				'lines_added'   => max( 0, $lines_added ),
				'lines_removed' => max( 0, $lines_removed ),
				'lines_changed' => max( 0, $lines_changed ),
			),
			array( 'id' => $revision_id ),
			array( '%d', '%d', '%d' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Backfills missing line change statistics for historical non-baseline text revisions in bounded chunks.
	 *
	 * @param int   $after_id            Cursor revision ID already processed.
	 * @param int   $batch_limit         Maximum revisions to inspect per call.
	 * @param float $time_budget_seconds Maximum wall-clock seconds per call.
	 * @return array{processed: int, updated: int, last_id: int, done: bool}
	 */
	public function backfill_missing_line_stats( int $after_id = 0, int $batch_limit = 100, float $time_budget_seconds = 4.0 ): array {
		global $wpdb;

		$batch_limit = max( 1, min( 500, $batch_limit ) );
		$table       = Installer::get_revisions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table maintenance.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled table name.
				"SELECT *
				FROM `{$table}`
				WHERE id > %d
					AND event_type <> %s
					AND is_binary = 0
					AND storage_status <> %s
					AND lines_changed IS NULL
				ORDER BY id ASC
				LIMIT %d",
				max( 0, $after_id ),
				self::EVENT_BASELINE,
				self::STATUS_TOO_LARGE,
				$batch_limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array(
				'processed' => 0,
				'updated'   => 0,
				'last_id'   => max( 0, $after_id ),
				'done'      => true,
			);
		}

		$started_at = microtime( true );
		$processed  = 0;
		$updated    = 0;
		$last_id    = max( 0, $after_id );
		$timed_out  = false;

		foreach ( $rows as $raw_row ) {
			if ( $processed > 0 && ( microtime( true ) - $started_at ) >= $time_budget_seconds ) {
				$timed_out = true;
				break;
			}

			$rev     = $this->hydrate_revision( $raw_row );
			$rev_id  = (int) $rev['id'];
			$last_id = $rev_id;
			++$processed;

			$stats = $this->compute_stats_for_existing_revision( $rev );
			if ( null !== $stats['lines_changed'] ) {
				if ( $this->update_revision_line_stats( $rev_id, $stats['lines_added'], $stats['lines_removed'], $stats['lines_changed'] ) ) {
					++$updated;
				}
			}
		}

		$done = ! $timed_out && count( $rows ) < $batch_limit;

		return array(
			'processed' => $processed,
			'updated'   => $updated,
			'last_id'   => $last_id,
			'done'      => $done,
		);
	}

	/**
	 * Computes line change stats for an already-persisted revision against its preceding revision.
	 *
	 * @param array<string, mixed> $rev Hydrated revision row.
	 * @return array{lines_added: ?int, lines_removed: ?int, lines_changed: ?int}
	 */
	private function compute_stats_for_existing_revision( array $rev ): array {
		$empty = array(
			'lines_added'   => null,
			'lines_removed' => null,
			'lines_changed' => null,
		);

		if ( self::EVENT_BASELINE === $rev['event_type'] || ! empty( $rev['is_binary'] ) || self::STATUS_TOO_LARGE === $rev['storage_status'] ) {
			return $empty;
		}

		$right_text = null;
		if ( self::STATUS_STORED === $rev['storage_status'] ) {
			$snap_id = (int) ( $rev['snapshot_id'] ?? 0 );
			$snap    = $this->get_snapshot_content( $snap_id, is_string( $rev['content_hash'] ) ? $rev['content_hash'] : null );
			if ( ! $snap['ok'] ) {
				return $empty;
			}
			$right_text = (string) $snap['content'];
		} elseif ( self::STATUS_DELETED !== $rev['storage_status'] ) {
			return $empty;
		}

		$prev = $this->get_previous_revision(
			(string) $rev['theme_slug'],
			(string) $rev['relative_path'],
			(int) $rev['id']
		);

		$left_text = null;
		if ( is_array( $prev ) && self::STATUS_DELETED !== $prev['storage_status'] ) {
			if ( ! empty( $prev['is_binary'] ) || self::STATUS_TOO_LARGE === $prev['storage_status'] ) {
				return $empty;
			}
			if ( self::STATUS_STORED === $prev['storage_status'] ) {
				$prev_snap = $this->get_snapshot_content(
					(int) ( $prev['snapshot_id'] ?? 0 ),
					is_string( $prev['content_hash'] ) ? $prev['content_hash'] : null
				);
				if ( ! $prev_snap['ok'] ) {
					return $empty;
				}
				$left_text = (string) $prev_snap['content'];
			}
		}

		return Diff_Service::calculate_line_change_stats( $left_text, $right_text );
	}

	/**
	 * Casts database revision row values to strict PHP types.
	 *
	 * @param array<string, mixed> $row Raw DB row.
	 * @return array<string, mixed>
	 */
	private function hydrate_revision( array $row ): array {
		return array(
			'id'               => (int) $row['id'],
			'theme_slug'       => (string) $row['theme_slug'],
			'relative_path'    => (string) $row['relative_path'],
			'path_hash'        => (string) $row['path_hash'],
			'event_type'       => (string) $row['event_type'],
			'source'           => (string) $row['source'],
			'storage_status'   => (string) $row['storage_status'],
			'snapshot_id'      => null === $row['snapshot_id'] ? null : (int) $row['snapshot_id'],
			'content_hash'     => null === $row['content_hash'] ? null : (string) $row['content_hash'],
			'content_size'     => null === $row['content_size'] ? null : (int) $row['content_size'],
			'lines_added'      => array_key_exists( 'lines_added', $row ) && null !== $row['lines_added'] ? (int) $row['lines_added'] : null,
			'lines_removed'    => array_key_exists( 'lines_removed', $row ) && null !== $row['lines_removed'] ? (int) $row['lines_removed'] : null,
			'lines_changed'    => array_key_exists( 'lines_changed', $row ) && null !== $row['lines_changed'] ? (int) $row['lines_changed'] : null,
			'is_binary'        => (bool) ( (int) $row['is_binary'] ),
			'restored_from_id' => null === $row['restored_from_id'] ? null : (int) $row['restored_from_id'],
			'status_note'      => null === $row['status_note'] ? null : (string) $row['status_note'],
			'scan_id'          => null === $row['scan_id'] ? null : (int) $row['scan_id'],
			'user_id'          => (int) $row['user_id'],
			'created_at_utc'   => (string) $row['created_at_utc'],
		);
	}

	/**
	 * Casts database scan row values and decodes JSON fields.
	 *
	 * @param array<string, mixed> $row Raw DB row.
	 * @return array<string, mixed>
	 */
	private function hydrate_scan( array $row ): array {
		$themes = json_decode( (string) ( $row['target_themes'] ?? '[]' ), true );
		$errors = null !== $row['error_details']
			? json_decode( (string) $row['error_details'], true )
			: array();

		return array(
			'id'              => (int) $row['id'],
			'trigger_type'    => (string) $row['trigger_type'],
			'status'          => (string) $row['status'],
			'target_themes'   => is_array( $themes ) ? array_values( array_map( 'strval', $themes ) ) : array(),
			'total_files'     => (int) $row['total_files'],
			'processed_files' => (int) $row['processed_files'],
			'baseline_count'  => (int) $row['baseline_count'],
			'added_count'     => (int) $row['added_count'],
			'modified_count'  => (int) $row['modified_count'],
			'deleted_count'   => (int) $row['deleted_count'],
			'error_count'     => (int) $row['error_count'],
			'error_details'   => is_array( $errors ) ? $errors : array(),
			'started_at_utc'  => (string) $row['started_at_utc'],
			'finished_at_utc' => null === $row['finished_at_utc'] ? null : (string) $row['finished_at_utc'],
			'user_id'         => (int) $row['user_id'],
		);
	}
}
