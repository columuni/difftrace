<?php
/**
 * Safe theme file restoration service with pre-flight validation, automatic pre-restore backup,
 * and atomic temporary-file replacement.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Previews and executes restoration of theme files to any saved revision state.
 */
final class Restorer {

	public const ACTION_CREATE    = 'create';
	public const ACTION_OVERWRITE = 'overwrite';
	public const ACTION_DELETE    = 'delete';
	public const ACTION_NOOP      = 'noop';
	public const ACTION_BLOCKED   = 'blocked';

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
	 * Performs full pre-flight checks and describes the exact effect of restoring a revision.
	 *
	 * Safe to call for confirmation screens and future dry-run integrations (no filesystem mutations).
	 *
	 * @param int $revision_id Target revision ID.
	 * @return array<string, mixed>
	 */
	public function preview_restore( int $revision_id ): array {
		$revision = $this->repository->get_revision( $revision_id );
		if ( null === $revision ) {
			return $this->blocked_preview( null, __( 'The selected revision could not be found.', 'difftrace' ) );
		}

		if ( $this->settings->is_file_mods_disabled() ) {
			return $this->blocked_preview(
				$revision,
				__( 'File restoration is disabled because DISALLOW_FILE_MODS is enabled in this WordPress environment.', 'difftrace' )
			);
		}

		$theme_slug    = (string) $revision['theme_slug'];
		$relative_path = (string) $revision['relative_path'];
		$status        = (string) $revision['storage_status'];

		$monitored_themes = $this->settings->get_monitored_theme_slugs();
		if ( ! in_array( $theme_slug, $monitored_themes, true ) ) {
			return $this->blocked_preview(
				$revision,
				__( 'This theme is not currently in your monitored themes list. Add it in Settings & Scan before restoring files for this theme.', 'difftrace' )
			);
		}

		if ( Repository::STATUS_TOO_LARGE === $status ) {
			return $this->blocked_preview(
				$revision,
				__( 'This revision cannot be restored because its file content exceeded the maximum snapshot size limit and was not stored.', 'difftrace' )
			);
		}

		if ( Repository::STATUS_STORED !== $status && Repository::STATUS_DELETED !== $status ) {
			return $this->blocked_preview(
				$revision,
				__( 'This revision does not have a restorable state.', 'difftrace' )
			);
		}

		$target_path = $this->inspector->resolve_target_file_path( $theme_slug, $relative_path );
		if ( null === $target_path ) {
			return $this->blocked_preview(
				$revision,
				__( 'Target file path is invalid, excluded, contains a symbolic link, or the theme directory is missing.', 'difftrace' )
			);
		}

		$existing_path = $this->inspector->resolve_existing_file_path( $theme_slug, $relative_path );
		$file_exists   = null !== $existing_path;
		$max_file_size = (int) $this->settings->get( 'max_file_size', Settings::DEFAULT_MAX_FILE_SIZE );

		$current_info = null;
		if ( $file_exists ) {
			$inspected = $this->inspector->inspect_resolved_file( $existing_path, $relative_path, $max_file_size );
			if ( ! $inspected['ok'] ) {
				return $this->blocked_preview(
					$revision,
					sprintf(
						/* translators: %s: Filesystem error message. */
						__( 'Cannot inspect current file before restoring: %s', 'difftrace' ),
						(string) ( $inspected['error'] ?? __( 'Unknown read error.', 'difftrace' ) )
					)
				);
			}
			$current_info = $inspected;
		}

		$previous_stored = null;
		if ( Repository::STATUS_DELETED === $status ) {
			$previous_stored = $this->repository->get_previous_stored_revision( $theme_slug, $relative_path, (int) $revision['id'] );

			if ( ! $file_exists ) {
				return array(
					'ok'                       => true,
					'can_restore'              => false,
					'action'                   => self::ACTION_NOOP,
					'is_destructive_delete'    => false,
					'revision'                 => $revision,
					'previous_stored_revision' => $previous_stored,
					'target_path'              => $target_path,
					'current_exists'           => false,
					'current_info'             => null,
					'warnings'                 => array(),
					'message'                  => __( 'The file already does not exist on the server. No change is needed.', 'difftrace' ),
				);
			}

			$perm_error = $this->check_delete_permission( $target_path );
			if ( null !== $perm_error ) {
				return $this->blocked_preview( $revision, $perm_error, $previous_stored );
			}

			return array(
				'ok'                       => true,
				'can_restore'              => true,
				'action'                   => self::ACTION_DELETE,
				'is_destructive_delete'    => true,
				'revision'                 => $revision,
				'previous_stored_revision' => $previous_stored,
				'target_path'              => $target_path,
				'current_exists'           => true,
				'current_info'             => $current_info,
				'warnings'                 => array(
					__( 'Restoring to this revision will delete the file from the server.', 'difftrace' ),
					__( 'The current file state will be automatically saved as a pre-restore backup before deletion.', 'difftrace' ),
				),
				'message'                  => __( 'Ready to restore to the deleted state (remove file from server).', 'difftrace' ),
			);
		}

		// STATUS_STORED: Verify snapshot integrity before allowing restore.
		$snapshot_id = isset( $revision['snapshot_id'] ) ? (int) $revision['snapshot_id'] : 0;
		$expected    = is_string( $revision['content_hash'] ?? null ) ? $revision['content_hash'] : null;
		$snapshot    = $this->repository->get_snapshot_content( $snapshot_id, $expected );

		if ( ! $snapshot['ok'] ) {
			return $this->blocked_preview(
				$revision,
				(string) ( $snapshot['error'] ?? __( 'Stored snapshot failed integrity verification.', 'difftrace' ) )
			);
		}

		if (
			$file_exists &&
			is_array( $current_info ) &&
			is_string( $current_info['content_hash'] ) &&
			is_string( $snapshot['content_hash'] ) &&
			hash_equals( $current_info['content_hash'], $snapshot['content_hash'] )
		) {
			return array(
				'ok'                       => true,
				'can_restore'              => false,
				'action'                   => self::ACTION_NOOP,
				'is_destructive_delete'    => false,
				'revision'                 => $revision,
				'previous_stored_revision' => null,
				'target_path'              => $target_path,
				'current_exists'           => true,
				'current_info'             => $current_info,
				'warnings'                 => array(),
				'message'                  => __( 'The current file on the server already matches this revision. No change is needed.', 'difftrace' ),
			);
		}

		$action     = $file_exists ? self::ACTION_OVERWRITE : self::ACTION_CREATE;
		$perm_error = $this->check_write_permission( $target_path, $file_exists );
		if ( null !== $perm_error ) {
			return $this->blocked_preview( $revision, $perm_error );
		}

		return array(
			'ok'                       => true,
			'can_restore'              => true,
			'action'                   => $action,
			'is_destructive_delete'    => false,
			'revision'                 => $revision,
			'previous_stored_revision' => null,
			'target_path'              => $target_path,
			'current_exists'           => $file_exists,
			'current_info'             => $current_info,
			'warnings'                 => array(
				$file_exists
					? __( 'The existing file will be overwritten after saving a pre-restore backup of its current state.', 'difftrace' )
					: __( 'A new file will be created with the saved content of this revision, and the current missing-file state will be recorded as a pre-restore backup.', 'difftrace' ),
			),
			'message'                  => $file_exists
				? __( 'Ready to overwrite the current file with this revision.', 'difftrace' )
				: __( 'Ready to recreate the missing file from this revision.', 'difftrace' ),
		);
	}

	/**
	 * Executes restoration to the selected revision state after saving a pre-restore backup.
	 *
	 * @param int $revision_id Target revision ID.
	 * @param int $user_id     Acting WordPress user ID.
	 * @return array<string, mixed>
	 */
	public function restore( int $revision_id, int $user_id = 0 ): array {
		$preview = $this->preview_restore( $revision_id );
		if ( empty( $preview['can_restore'] ) ) {
			return array(
				'ok'                      => false,
				'action'                  => (string) ( $preview['action'] ?? self::ACTION_BLOCKED ),
				'pre_restore_revision_id' => null,
				'restored_revision_id'    => null,
				'message'                 => (string) ( $preview['message'] ?? __( 'Restore could not be executed.', 'difftrace' ) ),
			);
		}

		$revision      = $preview['revision'];
		$action        = (string) $preview['action'];
		$target_path   = (string) $preview['target_path'];
		$theme_slug    = (string) $revision['theme_slug'];
		$relative_path = (string) $revision['relative_path'];
		$max_file_size = (int) $this->settings->get( 'max_file_size', Settings::DEFAULT_MAX_FILE_SIZE );
		$user_id       = max( 0, $user_id );

		// Step 1: Load and verify snapshot payload up front for create/overwrite.
		$snapshot = null;
		if ( self::ACTION_CREATE === $action || self::ACTION_OVERWRITE === $action ) {
			$snapshot = $this->repository->get_snapshot_content(
				(int) $revision['snapshot_id'],
				is_string( $revision['content_hash'] ) ? $revision['content_hash'] : null
			);
			if ( ! $snapshot['ok'] ) {
				return array(
					'ok'                      => false,
					'action'                  => $action,
					'pre_restore_revision_id' => null,
					'restored_revision_id'    => null,
					'message'                 => (string) ( $snapshot['error'] ?? __( 'Snapshot verification failed before restore.', 'difftrace' ) ),
				);
			}
		}

		// Step 2: Automatically save the current state as pre_restore before mutating disk.
		$pre_backup = $this->save_pre_restore_backup(
			$theme_slug,
			$relative_path,
			! empty( $preview['current_exists'] ),
			is_array( $preview['current_info'] ) ? $preview['current_info'] : null,
			$max_file_size,
			$user_id
		);

		if ( ! $pre_backup['ok'] ) {
			return array(
				'ok'                      => false,
				'action'                  => $action,
				'pre_restore_revision_id' => null,
				'restored_revision_id'    => null,
				'message'                 => (string) $pre_backup['error'],
			);
		}

		$pre_restore_id = (int) $pre_backup['revision_id'];

		// Step 3: Perform the filesystem mutation safely.
		if ( self::ACTION_DELETE === $action ) {
			$delete_error = $this->delete_file_safely( $target_path );
			if ( null !== $delete_error ) {
				return array(
					'ok'                      => false,
					'action'                  => $action,
					'pre_restore_revision_id' => $pre_restore_id,
					'restored_revision_id'    => null,
					'message'                 => $delete_error,
				);
			}

			$delete_stats = array(
				'lines_added'   => null,
				'lines_removed' => null,
				'lines_changed' => null,
			);
			$curr_info    = is_array( $preview['current_info'] ?? null ) ? $preview['current_info'] : null;
			if ( null !== $curr_info && empty( $curr_info['is_binary'] ) && empty( $curr_info['too_large'] ) ) {
				$delete_stats = Diff_Service::calculate_line_change_stats( (string) ( $curr_info['content'] ?? '' ), null );
			}

			$restored_id = $this->repository->insert_revision(
				array(
					'theme_slug'       => $theme_slug,
					'relative_path'    => $relative_path,
					'event_type'       => Repository::EVENT_DELETED,
					'source'           => Repository::SOURCE_RESTORE,
					'storage_status'   => Repository::STATUS_DELETED,
					'snapshot_id'      => null,
					'content_hash'     => null,
					'content_size'     => null,
					'lines_added'      => $delete_stats['lines_added'],
					'lines_removed'    => $delete_stats['lines_removed'],
					'lines_changed'    => $delete_stats['lines_changed'],
					'is_binary'        => false,
					'restored_from_id' => $revision_id,
					'user_id'          => $user_id,
				)
			);

			if ( null === $restored_id ) {
				return array(
					'ok'                      => false,
					'action'                  => $action,
					'pre_restore_revision_id' => $pre_restore_id,
					'restored_revision_id'    => null,
					'message'                 => __( 'The file was removed, but recording the restore history entry failed.', 'difftrace' ),
				);
			}

			return array(
				'ok'                      => true,
				'action'                  => $action,
				'pre_restore_revision_id' => $pre_restore_id,
				'restored_revision_id'    => $restored_id,
				'message'                 => __( 'File was removed to match the selected deleted revision. A pre-restore backup was saved automatically.', 'difftrace' ),
			);
		}

		// Create or overwrite via atomic temporary file replacement.
		$write_error = $this->write_file_atomically(
			$theme_slug,
			$relative_path,
			$target_path,
			(string) $snapshot['content'],
			(string) $snapshot['content_hash']
		);

		if ( null !== $write_error ) {
			return array(
				'ok'                      => false,
				'action'                  => $action,
				'pre_restore_revision_id' => $pre_restore_id,
				'restored_revision_id'    => null,
				'message'                 => $write_error,
			);
		}

		$event_type    = self::ACTION_CREATE === $action ? Repository::EVENT_ADDED : Repository::EVENT_MODIFIED;
		$restore_stats = array(
			'lines_added'   => null,
			'lines_removed' => null,
			'lines_changed' => null,
		);

		if ( empty( $revision['is_binary'] ) ) {
			if ( self::ACTION_CREATE === $action ) {
				$restore_stats = Diff_Service::calculate_line_change_stats( null, (string) $snapshot['content'] );
			} else {
				$curr_info = is_array( $preview['current_info'] ?? null ) ? $preview['current_info'] : null;
				if ( null !== $curr_info && empty( $curr_info['is_binary'] ) && empty( $curr_info['too_large'] ) ) {
					$restore_stats = Diff_Service::calculate_line_change_stats(
						(string) ( $curr_info['content'] ?? '' ),
						(string) $snapshot['content']
					);
				}
			}
		}

		$restored_id = $this->repository->insert_revision(
			array(
				'theme_slug'       => $theme_slug,
				'relative_path'    => $relative_path,
				'event_type'       => $event_type,
				'source'           => Repository::SOURCE_RESTORE,
				'storage_status'   => Repository::STATUS_STORED,
				'snapshot_id'      => (int) $revision['snapshot_id'],
				'content_hash'     => (string) $snapshot['content_hash'],
				'content_size'     => (int) $snapshot['original_size'],
				'lines_added'      => $restore_stats['lines_added'],
				'lines_removed'    => $restore_stats['lines_removed'],
				'lines_changed'    => $restore_stats['lines_changed'],
				'is_binary'        => (bool) $revision['is_binary'],
				'restored_from_id' => $revision_id,
				'user_id'          => $user_id,
			)
		);

		if ( null === $restored_id ) {
			return array(
				'ok'                      => false,
				'action'                  => $action,
				'pre_restore_revision_id' => $pre_restore_id,
				'restored_revision_id'    => null,
				'message'                 => __( 'The file was restored on disk, but recording the restore history entry failed.', 'difftrace' ),
			);
		}

		return array(
			'ok'                      => true,
			'action'                  => $action,
			'pre_restore_revision_id' => $pre_restore_id,
			'restored_revision_id'    => $restored_id,
			'message'                 => self::ACTION_CREATE === $action
				? __( 'File was recreated from the selected revision.', 'difftrace' )
				: __( 'File was restored to the selected revision. A pre-restore backup was saved automatically.', 'difftrace' ),
		);
	}

	/**
	 * Saves the current file state as a pre_restore revision before performing a restore.
	 *
	 * @param string                    $theme_slug     Theme slug.
	 * @param string                    $relative_path  Normalized relative path.
	 * @param bool                      $current_exists Whether file currently exists on disk.
	 * @param array<string, mixed>|null $current_info   Inspection result of existing file.
	 * @param int                       $max_file_size  Max snapshot size in bytes.
	 * @param int                       $user_id        Acting user ID.
	 * @return array{ok: bool, revision_id: ?int, error: ?string}
	 */
	private function save_pre_restore_backup(
		string $theme_slug,
		string $relative_path,
		bool $current_exists,
		?array $current_info,
		int $max_file_size,
		int $user_id
	): array {
		if ( ! $current_exists ) {
			$revision_id = $this->repository->insert_revision(
				array(
					'theme_slug'     => $theme_slug,
					'relative_path'  => $relative_path,
					'event_type'     => Repository::EVENT_DELETED,
					'source'         => Repository::SOURCE_PRE_RESTORE,
					'storage_status' => Repository::STATUS_DELETED,
					'snapshot_id'    => null,
					'content_hash'   => null,
					'content_size'   => null,
					'is_binary'      => false,
					'user_id'        => $user_id,
				)
			);

			return null !== $revision_id
				? array(
					'ok'          => true,
					'revision_id' => $revision_id,
					'error'       => null,
				)
				: array(
					'ok'          => false,
					'revision_id' => null,
					'error'       => __( 'Failed to record pre-restore state. Restore aborted.', 'difftrace' ),
				);
		}

		if ( null === $current_info || empty( $current_info['ok'] ) ) {
			return array(
				'ok'          => false,
				'revision_id' => null,
				'error'       => __( 'Could not read current file for pre-restore backup. Restore aborted.', 'difftrace' ),
			);
		}

		$latest     = $this->repository->get_latest_revision_for_file( $theme_slug, $relative_path );
		$event_type = ( null === $latest || Repository::EVENT_DELETED === $latest['event_type'] )
			? Repository::EVENT_ADDED
			: Repository::EVENT_MODIFIED;

		$storage_status = Repository::STATUS_STORED;
		$snapshot_id    = null;
		$status_note    = null;

		if ( ! empty( $current_info['too_large'] ) ) {
			$storage_status = Repository::STATUS_TOO_LARGE;
			$size_label     = function_exists( 'size_format' ) ? (string) size_format( (int) $current_info['content_size'], 1 ) : ( (int) $current_info['content_size'] . ' B' );
			$limit_label    = function_exists( 'size_format' ) ? (string) size_format( $max_file_size, 1 ) : ( $max_file_size . ' B' );
			$status_note    = sprintf(
				/* translators: 1: Actual file size, 2: Configured maximum size. */
				__( 'Pre-restore file size (%1$s) exceeded the maximum snapshot size limit (%2$s). Content was not stored.', 'difftrace' ),
				$size_label,
				$limit_label
			);
		} else {
			$stored = $this->repository->store_snapshot( (string) $current_info['content'], $current_info['content_hash'] );
			if ( ! $stored['ok'] || null === $stored['snapshot_id'] ) {
				return array(
					'ok'          => false,
					'revision_id' => null,
					'error'       => __( 'Failed to save pre-restore snapshot. Restore aborted.', 'difftrace' ),
				);
			}
			$snapshot_id = $stored['snapshot_id'];
		}

		$pre_stats = array(
			'lines_added'   => null,
			'lines_removed' => null,
			'lines_changed' => null,
		);
		if ( empty( $current_info['is_binary'] ) && empty( $current_info['too_large'] ) ) {
			if ( Repository::EVENT_ADDED === $event_type ) {
				$pre_stats = Diff_Service::calculate_line_change_stats( null, (string) ( $current_info['content'] ?? '' ) );
			} elseif ( is_array( $latest ) && empty( $latest['is_binary'] ) && Repository::STATUS_STORED === $latest['storage_status'] ) {
				$prev_snap = $this->repository->get_snapshot_content(
					(int) ( $latest['snapshot_id'] ?? 0 ),
					is_string( $latest['content_hash'] ) ? $latest['content_hash'] : null
				);
				if ( $prev_snap['ok'] ) {
					$pre_stats = Diff_Service::calculate_line_change_stats(
						(string) $prev_snap['content'],
						(string) ( $current_info['content'] ?? '' )
					);
				}
			}
		}

		$revision_id = $this->repository->insert_revision(
			array(
				'theme_slug'     => $theme_slug,
				'relative_path'  => $relative_path,
				'event_type'     => $event_type,
				'source'         => Repository::SOURCE_PRE_RESTORE,
				'storage_status' => $storage_status,
				'snapshot_id'    => $snapshot_id,
				'content_hash'   => $current_info['content_hash'],
				'content_size'   => $current_info['content_size'],
				'lines_added'    => $pre_stats['lines_added'],
				'lines_removed'  => $pre_stats['lines_removed'],
				'lines_changed'  => $pre_stats['lines_changed'],
				'is_binary'      => (bool) $current_info['is_binary'],
				'status_note'    => $status_note,
				'user_id'        => $user_id,
			)
		);

		if ( null === $revision_id ) {
			return array(
				'ok'          => false,
				'revision_id' => null,
				'error'       => __( 'Failed to save pre-restore revision record. Restore aborted.', 'difftrace' ),
			);
		}

		return array(
			'ok'          => true,
			'revision_id' => $revision_id,
			'error'       => null,
		);
	}

	/**
	 * Writes restored contents via a same-directory temporary file and atomic rename, then verifies checksum.
	 *
	 * @param string $theme_slug    Theme slug.
	 * @param string $relative_path Normalized relative path.
	 * @param string $target_path   Validated absolute target path.
	 * @param string $content       Verified file bytes to write.
	 * @param string $expected_hash Expected SHA-256 hash after write.
	 * @return string|null Error message on failure, or null on success.
	 */
	private function write_file_atomically(
		string $theme_slug,
		string $relative_path,
		string $target_path,
		string $content,
		string $expected_hash
	): ?string {
		$parent_dir = dirname( $target_path );

		if ( ! is_dir( $parent_dir ) ) {
			$created = function_exists( 'wp_mkdir_p' )
				? wp_mkdir_p( $parent_dir )
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- CLI fallback when wp_mkdir_p is unavailable.
				: @mkdir( $parent_dir, 0755, true );

			if ( ! $created || ! is_dir( $parent_dir ) ) {
				return __( 'Could not create target directory for restoration.', 'difftrace' );
			}
		}

		// Re-validate path confinement after ensuring parent directories exist.
		$rechecked = $this->inspector->resolve_target_file_path( $theme_slug, $relative_path );
		if ( null === $rechecked ) {
			return __( 'Target path failed safety verification after directory creation.', 'difftrace' );
		}

		$existing_perms = null;
		if ( is_file( $target_path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Guarded permission inspection.
			$perms = @fileperms( $target_path );
			if ( false !== $perms ) {
				$existing_perms = $perms & 0777;
			}
		}

		$temp_path = $parent_dir . DIRECTORY_SEPARATOR . File_Inspector::TEMP_FILE_PREFIX . bin2hex( random_bytes( 8 ) );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Atomic temporary file creation inside validated theme directory.
		$handle = @fopen( $temp_path, 'xb' );
		if ( false === $handle ) {
			return __( 'Could not create temporary file in the target theme directory. Check directory permissions.', 'difftrace' );
		}

		$expected_len = strlen( $content );
		$written      = 0;
		$write_failed = false;

		while ( $written < $expected_len ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writing verified snapshot bytes to temporary file.
			$chunk = fwrite( $handle, substr( $content, $written ) );
			if ( false === $chunk || 0 === $chunk ) {
				$write_failed = true;
				break;
			}
			$written += $chunk;
		}

		$flushed = fflush( $handle );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing temporary file handle.
		$closed = fclose( $handle );

		if ( $write_failed || $written !== $expected_len || ! $flushed || ! $closed ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleaning up failed temporary file.
			@unlink( $temp_path );
			return __( 'Failed to write complete file contents to temporary file. Original file was not modified.', 'difftrace' );
		}

		if ( null !== $existing_perms && PHP_OS_FAMILY !== 'Windows' ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.chmod_chmod -- Preserving original file permissions on POSIX servers.
			@chmod( $temp_path, $existing_perms );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replacement of target theme file.
		$renamed = @rename( $temp_path, $target_path );
		if ( ! $renamed ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleaning up temporary file after failed rename.
			@unlink( $temp_path );
			return __( 'Failed to replace target file. Check file and directory permissions.', 'difftrace' );
		}

		clearstatcache( true, $target_path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Verifying final file checksum after replacement.
		$final_hash = @hash_file( 'sha256', $target_path );
		if ( false === $final_hash || ! hash_equals( $expected_hash, $final_hash ) ) {
			return __( 'Post-restore verification failed (written file checksum mismatch).', 'difftrace' );
		}

		return null;
	}

	/**
	 * Safely removes a validated target theme file.
	 *
	 * @param string $target_path Validated absolute target path.
	 * @return string|null Error message on failure, or null on success.
	 */
	private function delete_file_safely( string $target_path ): ?string {
		if ( is_link( $target_path ) || ! is_file( $target_path ) ) {
			return __( 'Target file is missing or not a regular file.', 'difftrace' );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Deleting validated theme file for restore-to-deleted state.
		$removed = @unlink( $target_path );
		clearstatcache( true, $target_path );

		if ( ! $removed || file_exists( $target_path ) ) {
			return __( 'Failed to delete the file from the server. Check file and directory permissions.', 'difftrace' );
		}

		return null;
	}

	/**
	 * Checks write permissions before creating or overwriting a theme file.
	 *
	 * @param string $target_path Validated target path.
	 * @param bool   $file_exists Whether target file currently exists.
	 * @return string|null Error message if blocked, or null if writable.
	 */
	private function check_write_permission( string $target_path, bool $file_exists ): ?string {
		if ( PHP_OS_FAMILY === 'Windows' ) {
			// On Windows, is_writable() can produce false negatives under NTFS ACLs; rely on file existence/read-only check and atomic write validation.
			return null;
		}

		if ( $file_exists && ! is_writable( $target_path ) ) {
			return __( 'The target file is not writable. Please check file permissions on the server.', 'difftrace' );
		}

		$existing_parent = $this->find_deepest_existing_directory( dirname( $target_path ) );
		if ( null === $existing_parent || ! is_writable( $existing_parent ) ) {
			return __( 'The target directory is not writable. Please check directory permissions on the server.', 'difftrace' );
		}

		return null;
	}

	/**
	 * Checks permissions before deleting a theme file.
	 *
	 * @param string $target_path Validated target path.
	 * @return string|null Error message if blocked, or null if removable.
	 */
	private function check_delete_permission( string $target_path ): ?string {
		if ( PHP_OS_FAMILY === 'Windows' ) {
			return null;
		}

		$parent_dir = dirname( $target_path );
		if ( ! is_dir( $parent_dir ) || ! is_writable( $parent_dir ) ) {
			return __( 'The parent directory is not writable, so the file cannot be deleted. Please check permissions on the server.', 'difftrace' );
		}

		return null;
	}

	/**
	 * Walks upward until an existing directory is found.
	 *
	 * @param string $dir Starting directory path.
	 * @return string|null
	 */
	private function find_deepest_existing_directory( string $dir ): ?string {
		$current = $dir;
		while ( '' !== $current ) {
			if ( is_dir( $current ) ) {
				return $current;
			}
			$parent = dirname( $current );
			if ( $parent === $current ) {
				break;
			}
			$current = $parent;
		}

		return null;
	}

	/**
	 * Builds a blocked preview response.
	 *
	 * @param array<string, mixed>|null $revision        Target revision if found.
	 * @param string                    $message         Blocking reason.
	 * @param array<string, mixed>|null $previous_stored Optional previous stored revision.
	 * @return array<string, mixed>
	 */
	private function blocked_preview( ?array $revision, string $message, ?array $previous_stored = null ): array {
		return array(
			'ok'                       => false,
			'can_restore'              => false,
			'action'                   => self::ACTION_BLOCKED,
			'is_destructive_delete'    => false,
			'revision'                 => $revision,
			'previous_stored_revision' => $previous_stored,
			'target_path'              => null,
			'current_exists'           => false,
			'current_info'             => null,
			'warnings'                 => array(),
			'message'                  => $message,
		);
	}
}
