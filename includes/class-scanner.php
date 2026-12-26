<?php
/**
 * Chunked batch theme scanner with locking, baseline detection, and safe deletion tracking.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scans monitored WordPress themes in bounded batches to prevent timeouts and false deletions.
 */
final class Scanner {

	/**
	 * Maximum detailed error entries persisted in a single scan record.
	 */
	private const MAX_STORED_ERRORS = 200;

	/**
	 * Delay in seconds before continuing an unfinished WP-Cron batch scan.
	 */
	private const CRON_CONTINUE_DELAY_SECONDS = 10;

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
	 * Database repository service.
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
	 * WP-Cron entry point for scheduled recurring scans.
	 */
	public function run_scheduled_scan(): void {
		$started = $this->start_scan( 'cron', 0 );
		if ( ! $started['ok'] ) {
			return;
		}

		$result = $this->process_batch( (string) $started['lock_token'] );
		if ( $result['ok'] && empty( $result['done'] ) ) {
			$this->schedule_cron_continuation();
		}
	}

	/**
	 * WP-Cron entry point for continuing a multi-batch scheduled scan.
	 */
	public function continue_scheduled_scan(): void {
		$queue = get_option( Installer::SCAN_QUEUE_OPTION, null );
		if ( ! is_array( $queue ) || empty( $queue['lock_token'] ) ) {
			return;
		}

		$result = $this->process_batch( (string) $queue['lock_token'] );
		if ( $result['ok'] && empty( $result['done'] ) ) {
			$this->schedule_cron_continuation();
		}
	}

	/**
	 * Handles WordPress theme upgrades (automatic, manual, or ZIP upload) via upgrader_process_complete.
	 *
	 * Starts a theme-scoped scan immediately for updated monitored themes with source "theme_update",
	 * or queues a one-shot background scan if another scan lock is currently active.
	 *
	 * @param mixed $upgrader   WP_Upgrader instance.
	 * @param mixed $hook_extra Upgrade context array.
	 */
	public function handle_upgrader_process_complete( mixed $upgrader, mixed $hook_extra ): void {
		if ( ! is_array( $hook_extra ) || 'theme' !== ( $hook_extra['type'] ?? '' ) ) {
			return;
		}

		$action = (string) ( $hook_extra['action'] ?? '' );
		if ( ! in_array( $action, array( 'update', 'install' ), true ) ) {
			return;
		}

		$updated_slugs = $this->extract_updated_theme_slugs( $upgrader, $hook_extra );
		if ( empty( $updated_slugs ) ) {
			return;
		}

		$monitored = $this->settings->get_monitored_theme_slugs();
		$matched   = array_values( array_intersect( $monitored, $updated_slugs ) );
		if ( empty( $matched ) ) {
			return;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$started = $this->start_scan( 'theme_update', $user_id, $matched, Repository::SOURCE_THEME_UPDATE );

		if ( ! $started['ok'] ) {
			if ( ! empty( $started['locked'] ) ) {
				$this->queue_pending_theme_update_scan( $matched );
			}
			return;
		}

		if ( ! empty( $started['done'] ) ) {
			return;
		}

		$result = $this->process_batch( (string) $started['lock_token'] );
		if ( $result['ok'] && empty( $result['done'] ) ) {
			$this->schedule_cron_continuation();
		}
	}

	/**
	 * WP-Cron entry point for deferred theme-update scans when another scan lock was busy.
	 */
	public function run_pending_theme_update_scan(): void {
		$pending = get_option( Installer::PENDING_UPDATE_THEMES_OPTION, null );
		if ( ! is_array( $pending ) || empty( $pending['themes'] ) || ! is_array( $pending['themes'] ) ) {
			delete_option( Installer::PENDING_UPDATE_THEMES_OPTION );
			return;
		}

		$themes   = array_values( array_unique( array_filter( array_map( 'strval', $pending['themes'] ) ) ) );
		$attempts = (int) ( $pending['attempts'] ?? 0 );

		$started = $this->start_scan( 'theme_update', 0, $themes, Repository::SOURCE_THEME_UPDATE );
		if ( ! $started['ok'] ) {
			if ( ! empty( $started['locked'] ) && $attempts < 3 ) {
				update_option(
					Installer::PENDING_UPDATE_THEMES_OPTION,
					array(
						'themes'   => $themes,
						'attempts' => $attempts + 1,
					),
					false
				);
				if ( false === wp_next_scheduled( Installer::CRON_THEME_UPDATE_HOOK ) ) {
					wp_schedule_single_event( time() + 30, Installer::CRON_THEME_UPDATE_HOOK );
				}
			} else {
				delete_option( Installer::PENDING_UPDATE_THEMES_OPTION );
			}
			return;
		}

		delete_option( Installer::PENDING_UPDATE_THEMES_OPTION );

		if ( ! empty( $started['done'] ) ) {
			return;
		}

		$result = $this->process_batch( (string) $started['lock_token'] );
		if ( $result['ok'] && empty( $result['done'] ) ) {
			$this->schedule_cron_continuation();
		}
	}

	/**
	 * Step 1: Acquires execution lock, builds the file queue, and initializes a scan record.
	 *
	 * @param string            $trigger_type    'manual', 'cron', or 'theme_update'.
	 * @param int               $user_id         Initiating WordPress user ID (0 for cron).
	 * @param list<string>|null $specific_themes Optional subset of monitored theme slugs to scan.
	 * @param string            $revision_source Revision source constant (SOURCE_SCAN or SOURCE_THEME_UPDATE).
	 * @return array<string, mixed>
	 */
	public function start_scan(
		string $trigger_type = 'manual',
		int $user_id = 0,
		?array $specific_themes = null,
		string $revision_source = Repository::SOURCE_SCAN
	): array {
		$trigger_type    = in_array( $trigger_type, array( 'manual', 'cron', 'theme_update' ), true ) ? $trigger_type : 'manual';
		$revision_source = in_array( $revision_source, array( Repository::SOURCE_SCAN, Repository::SOURCE_THEME_UPDATE ), true )
			? $revision_source
			: Repository::SOURCE_SCAN;

		$this->recover_stale_lock_if_needed();

		$lock_token = $this->generate_lock_token();
		if ( ! $this->acquire_lock( $lock_token, 0, $trigger_type ) ) {
			return array(
				'ok'      => false,
				'locked'  => true,
				'message' => __( 'Another scan is currently running. Please wait until it finishes.', 'difftrace' ),
			);
		}

		$monitored_themes = $this->settings->get_monitored_theme_slugs();
		if ( is_array( $specific_themes ) ) {
			$clean_specific = array_values( array_unique( array_filter( array_map( 'strval', $specific_themes ) ) ) );
			$target_themes  = array_values( array_intersect( $monitored_themes, $clean_specific ) );
		} else {
			$target_themes = $monitored_themes;
		}
		$scan_id = $this->repository->create_scan( $trigger_type, $target_themes, $user_id );

		if ( null === $scan_id ) {
			$this->release_lock();
			return array(
				'ok'      => false,
				'locked'  => false,
				'message' => __( 'Could not create scan record in the database.', 'difftrace' ),
			);
		}

		$this->refresh_lock( $lock_token, $scan_id, $trigger_type );

		if ( empty( $target_themes ) ) {
			$this->repository->update_scan(
				$scan_id,
				array(
					'status'          => Repository::SCAN_STATUS_COMPLETED,
					'total_files'     => 0,
					'processed_files' => 0,
					'finished_at_utc' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			$this->release_lock();

			return array(
				'ok'              => true,
				'done'            => true,
				'scan_id'         => $scan_id,
				'lock_token'      => $lock_token,
				'total_files'     => 0,
				'processed_files' => 0,
				'message'         => __( 'No monitored themes were found to scan.', 'difftrace' ),
			);
		}

		$items                   = array();
		$baseline_themes         = array();
		$accessible_themes       = array();
		$unreadable_dir_prefixes = array();
		$errors                  = array();
		$error_count             = 0;

		foreach ( $target_themes as $theme_slug ) {
			$baseline_themes[ $theme_slug ] = ! $this->has_completed_baseline( $theme_slug );
			$listed                         = $this->inspector->list_theme_files( $theme_slug );

			if ( ! $listed['ok'] ) {
				$accessible_themes[ $theme_slug ] = false;
				foreach ( $listed['errors'] as $err ) {
					++$error_count;
					if ( count( $errors ) < self::MAX_STORED_ERRORS ) {
						$errors[] = $err;
					}
				}
				continue;
			}

			$accessible_themes[ $theme_slug ] = true;

			if ( ! empty( $listed['errors'] ) ) {
				$unreadable_dir_prefixes[ $theme_slug ] = array();
				foreach ( $listed['errors'] as $err ) {
					++$error_count;
					if ( count( $errors ) < self::MAX_STORED_ERRORS ) {
						$errors[] = $err;
					}
					if ( '' !== $err['relative_path'] ) {
						$unreadable_dir_prefixes[ $theme_slug ][] = rtrim( $err['relative_path'], '/' ) . '/';
					} else {
						// Root listing itself failed; prevent deletion detection for this theme.
						$accessible_themes[ $theme_slug ] = false;
					}
				}
			}

			foreach ( $listed['files'] as $relative_path ) {
				$items[] = array( $theme_slug, $relative_path );
			}
		}

		$total_files = count( $items );
		$queue       = array(
			'scan_id'                 => $scan_id,
			'lock_token'              => $lock_token,
			'trigger_type'            => $trigger_type,
			'revision_source'         => $revision_source,
			'user_id'                 => max( 0, $user_id ),
			'target_themes'           => $target_themes,
			'baseline_themes'         => $baseline_themes,
			'accessible_themes'       => $accessible_themes,
			'unreadable_dir_prefixes' => $unreadable_dir_prefixes,
			'items'                   => $items,
			'error_paths'             => array(),
			'cursor'                  => 0,
			'total_files'             => $total_files,
			'baseline_count'          => 0,
			'added_count'             => 0,
			'modified_count'          => 0,
			'deleted_count'           => 0,
			'error_count'             => $error_count,
			'errors'                  => $errors,
		);

		$this->repository->update_scan(
			$scan_id,
			array(
				'total_files'   => $total_files,
				'error_count'   => $error_count,
				'error_details' => ! empty( $errors ) ? $errors : null,
			)
		);

		update_option( Installer::SCAN_QUEUE_OPTION, $queue, false );

		if ( 0 === $total_files ) {
			return $this->finalize_scan( $queue );
		}

		return array(
			'ok'              => true,
			'done'            => false,
			'scan_id'         => $scan_id,
			'lock_token'      => $lock_token,
			'total_files'     => $total_files,
			'processed_files' => 0,
			'message'         => __( 'Scan initialized.', 'difftrace' ),
		);
	}

	/**
	 * Step 2: Processes one bounded batch of queued theme files and finalizes when done.
	 *
	 * @param string|null $expected_token Optional lock token to guard against mismatched callers.
	 * @return array<string, mixed>
	 */
	public function process_batch( ?string $expected_token = null ): array {
		$lock  = get_option( Installer::SCAN_LOCK_OPTION, null );
		$queue = get_option( Installer::SCAN_QUEUE_OPTION, null );

		if ( ! is_array( $lock ) || ! is_array( $queue ) ) {
			return array(
				'ok'      => false,
				'done'    => true,
				'message' => __( 'No active scan queue found.', 'difftrace' ),
			);
		}

		$lock_token = (string) ( $lock['token'] ?? '' );
		$queue_tok  = (string) ( $queue['lock_token'] ?? '' );

		if ( '' === $lock_token || ! hash_equals( $lock_token, $queue_tok ) ) {
			return array(
				'ok'      => false,
				'done'    => true,
				'message' => __( 'Scan lock mismatch. Please start a new scan.', 'difftrace' ),
			);
		}

		if ( null !== $expected_token && '' !== $expected_token && ! hash_equals( $lock_token, $expected_token ) ) {
			return array(
				'ok'      => false,
				'done'    => true,
				'message' => __( 'This scan session is no longer active.', 'difftrace' ),
			);
		}

		if ( (int) ( $lock['expires_at'] ?? 0 ) <= time() ) {
			$this->recover_stale_lock_if_needed();
			return array(
				'ok'      => false,
				'done'    => true,
				'message' => __( 'The scan lock expired before completion. Please run the scan again.', 'difftrace' ),
			);
		}

		$scan_id       = (int) $queue['scan_id'];
		$trigger_type  = (string) $queue['trigger_type'];
		$user_id       = (int) $queue['user_id'];
		$max_file_size = (int) $this->settings->get( 'max_file_size', Settings::DEFAULT_MAX_FILE_SIZE );
		$items         = is_array( $queue['items'] ?? null ) ? $queue['items'] : array();
		$total_files   = (int) ( $queue['total_files'] ?? count( $items ) );
		$cursor        = (int) ( $queue['cursor'] ?? 0 );

		$started_at = microtime( true );
		$processed  = 0;

		while (
			$cursor < $total_files &&
			$processed < Settings::BATCH_FILE_LIMIT &&
			( microtime( true ) - $started_at ) < Settings::BATCH_TIME_LIMIT_SECONDS
		) {
			$entry = $items[ $cursor ] ?? null;
			++$cursor;
			++$processed;

			if ( ! is_array( $entry ) || count( $entry ) < 2 ) {
				continue;
			}

			$theme_slug    = (string) $entry[0];
			$relative_path = (string) $entry[1];

			$this->scan_single_file( $queue, $theme_slug, $relative_path, $max_file_size, $scan_id, $user_id );
		}

		$queue['cursor'] = $cursor;

		$this->repository->update_scan(
			$scan_id,
			array(
				'processed_files' => $cursor,
				'baseline_count'  => (int) $queue['baseline_count'],
				'added_count'     => (int) $queue['added_count'],
				'modified_count'  => (int) $queue['modified_count'],
				'deleted_count'   => (int) $queue['deleted_count'],
				'error_count'     => (int) $queue['error_count'],
				'error_details'   => ! empty( $queue['errors'] ) ? $queue['errors'] : null,
			)
		);

		if ( $cursor >= $total_files ) {
			return $this->finalize_scan( $queue );
		}

		$this->refresh_lock( $lock_token, $scan_id, $trigger_type );
		update_option( Installer::SCAN_QUEUE_OPTION, $queue, false );

		return array(
			'ok'              => true,
			'done'            => false,
			'scan_id'         => $scan_id,
			'lock_token'      => $lock_token,
			'total_files'     => $total_files,
			'processed_files' => $cursor,
			'baseline_count'  => (int) $queue['baseline_count'],
			'added_count'     => (int) $queue['added_count'],
			'modified_count'  => (int) $queue['modified_count'],
			'deleted_count'   => (int) $queue['deleted_count'],
			'error_count'     => (int) $queue['error_count'],
		);
	}

	/**
	 * Returns current scan lock state, latest scan summary, and next scheduled cron timestamp.
	 *
	 * @return array{
	 *     is_running: bool,
	 *     lock_expires_at: ?int,
	 *     latest_scan: ?array<string, mixed>,
	 *     next_scheduled_timestamp: ?int,
	 *     needs_initial_baseline: bool
	 * }
	 */
	public function get_status(): array {
		$this->recover_stale_lock_if_needed();

		$lock       = get_option( Installer::SCAN_LOCK_OPTION, null );
		$is_running = is_array( $lock ) && (int) ( $lock['expires_at'] ?? 0 ) > time();
		$next_cron  = wp_next_scheduled( Installer::CRON_SCAN_HOOK );

		$monitored = $this->settings->get_monitored_theme_slugs();
		$needs     = false;
		foreach ( $monitored as $slug ) {
			if ( ! $this->has_completed_baseline( $slug ) ) {
				$needs = true;
				break;
			}
		}

		return array(
			'is_running'               => $is_running,
			'lock_expires_at'          => $is_running ? (int) $lock['expires_at'] : null,
			'latest_scan'              => $this->repository->get_latest_scan(),
			'next_scheduled_timestamp' => false === $next_cron ? null : (int) $next_cron,
			'needs_initial_baseline'   => $needs,
		);
	}

	/**
	 * Inspects and records changes for a single queued file.
	 *
	 * @param array<string, mixed> $queue         Mutable scan queue state.
	 * @param string               $theme_slug    Theme slug.
	 * @param string               $relative_path Normalized relative path.
	 * @param int                  $max_file_size Configured max snapshot size in bytes.
	 * @param int                  $scan_id       Current scan ID.
	 * @param int                  $user_id       Initiating user ID.
	 */
	private function scan_single_file(
		array &$queue,
		string $theme_slug,
		string $relative_path,
		int $max_file_size,
		int $scan_id,
		int $user_id
	): void {
		$inspected = $this->inspector->inspect_file( $theme_slug, $relative_path, $max_file_size );

		if ( ! $inspected['ok'] ) {
			$this->record_queue_error(
				$queue,
				$theme_slug,
				$relative_path,
				(string) ( $inspected['error'] ?? __( 'Could not read file.', 'difftrace' ) )
			);
			$queue['error_paths'][ $theme_slug ][ $relative_path ] = true;
			return;
		}

		$latest            = $this->repository->get_latest_revision_for_file( $theme_slug, $relative_path );
		$is_baseline_theme = ! empty( $queue['baseline_themes'][ $theme_slug ] );

		if ( $is_baseline_theme && null === $latest ) {
			$event_type = Repository::EVENT_BASELINE;
		} elseif ( null === $latest || Repository::EVENT_DELETED === $latest['event_type'] ) {
			$event_type = Repository::EVENT_ADDED;
		} else {
			$same_hash = is_string( $latest['content_hash'] ) &&
				is_string( $inspected['content_hash'] ) &&
				hash_equals( $latest['content_hash'], $inspected['content_hash'] );

			// Do not record duplicate revisions when file contents are unchanged.
			if ( $same_hash ) {
				return;
			}

			$event_type = Repository::EVENT_MODIFIED;
		}

		$storage_status = Repository::STATUS_STORED;
		$snapshot_id    = null;
		$status_note    = null;

		if ( ! empty( $inspected['too_large'] ) ) {
			$storage_status = Repository::STATUS_TOO_LARGE;
			$status_note    = sprintf(
				/* translators: 1: Actual file size, 2: Configured maximum size. */
				__( 'File size (%1$s) exceeds the maximum snapshot size limit (%2$s). Content was not stored.', 'difftrace' ),
				$this->format_bytes( (int) $inspected['content_size'] ),
				$this->format_bytes( $max_file_size )
			);
		} else {
			$stored = $this->repository->store_snapshot( (string) $inspected['content'], $inspected['content_hash'] );
			if ( ! $stored['ok'] || null === $stored['snapshot_id'] ) {
				$this->record_queue_error(
					$queue,
					$theme_slug,
					$relative_path,
					(string) ( $stored['error'] ?? __( 'Failed to save file snapshot.', 'difftrace' ) )
				);
				$queue['error_paths'][ $theme_slug ][ $relative_path ] = true;
				return;
			}
			$snapshot_id = $stored['snapshot_id'];
		}

		$revision_source = (string) ( $queue['revision_source'] ?? Repository::SOURCE_SCAN );
		if ( ! in_array( $revision_source, array( Repository::SOURCE_SCAN, Repository::SOURCE_THEME_UPDATE ), true ) ) {
			$revision_source = Repository::SOURCE_SCAN;
		}

		$line_stats = $this->calculate_line_stats_for_file_change( $event_type, $latest, $inspected );

		$revision_id = $this->repository->insert_revision(
			array(
				'theme_slug'     => $theme_slug,
				'relative_path'  => $relative_path,
				'event_type'     => $event_type,
				'source'         => $revision_source,
				'storage_status' => $storage_status,
				'snapshot_id'    => $snapshot_id,
				'content_hash'   => $inspected['content_hash'],
				'content_size'   => $inspected['content_size'],
				'lines_added'    => $line_stats['lines_added'],
				'lines_removed'  => $line_stats['lines_removed'],
				'lines_changed'  => $line_stats['lines_changed'],
				'is_binary'      => (bool) $inspected['is_binary'],
				'status_note'    => $status_note,
				'scan_id'        => $scan_id,
				'user_id'        => $user_id,
			)
		);

		if ( null === $revision_id ) {
			$this->record_queue_error(
				$queue,
				$theme_slug,
				$relative_path,
				__( 'Failed to record revision in the database.', 'difftrace' )
			);
			return;
		}

		if ( Repository::EVENT_BASELINE === $event_type ) {
			$queue['baseline_count'] = (int) $queue['baseline_count'] + 1;
		} elseif ( Repository::EVENT_ADDED === $event_type ) {
			$queue['added_count'] = (int) $queue['added_count'] + 1;
		} else {
			$queue['modified_count'] = (int) $queue['modified_count'] + 1;
		}
	}

	/**
	 * Step 3: Detects deleted files safely after all batches complete and releases the lock.
	 *
	 * @param array<string, mixed> $queue Completed scan queue state.
	 * @return array<string, mixed>
	 */
	private function finalize_scan( array $queue ): array {
		$scan_id                 = (int) $queue['scan_id'];
		$user_id                 = (int) $queue['user_id'];
		$target_themes           = is_array( $queue['target_themes'] ?? null ) ? $queue['target_themes'] : array();
		$baseline_themes         = is_array( $queue['baseline_themes'] ?? null ) ? $queue['baseline_themes'] : array();
		$accessible_themes       = is_array( $queue['accessible_themes'] ?? null ) ? $queue['accessible_themes'] : array();
		$unreadable_dir_prefixes = is_array( $queue['unreadable_dir_prefixes'] ?? null ) ? $queue['unreadable_dir_prefixes'] : array();
		$error_paths             = is_array( $queue['error_paths'] ?? null ) ? $queue['error_paths'] : array();
		$items                   = is_array( $queue['items'] ?? null ) ? $queue['items'] : array();

		$seen_map = array();
		foreach ( $items as $entry ) {
			if ( is_array( $entry ) && count( $entry ) >= 2 ) {
				$seen_map[ (string) $entry[0] ][ (string) $entry[1] ] = true;
			}
		}

		foreach ( $target_themes as $theme_slug ) {
			if ( empty( $accessible_themes[ $theme_slug ] ) ) {
				continue;
			}

			if ( ! empty( $baseline_themes[ $theme_slug ] ) ) {
				$this->mark_baseline_completed( $theme_slug );
				continue;
			}

			$known_paths  = $this->repository->get_latest_non_deleted_paths_for_theme( $theme_slug );
			$dir_prefixes = $unreadable_dir_prefixes[ $theme_slug ] ?? array();

			foreach ( $known_paths as $known_path ) {
				if ( isset( $seen_map[ $theme_slug ][ $known_path ] ) ) {
					continue;
				}
				if ( isset( $error_paths[ $theme_slug ][ $known_path ] ) ) {
					continue;
				}
				if ( $this->inspector->is_excluded_relative_path( $known_path ) ) {
					continue;
				}
				if ( $this->is_under_unreadable_directory( $known_path, $dir_prefixes ) ) {
					continue;
				}

				// Double-check the file truly does not exist on disk before marking deleted.
				if ( null !== $this->inspector->resolve_existing_file_path( $theme_slug, $known_path ) ) {
					continue;
				}

				$revision_source = (string) ( $queue['revision_source'] ?? Repository::SOURCE_SCAN );
				if ( ! in_array( $revision_source, array( Repository::SOURCE_SCAN, Repository::SOURCE_THEME_UPDATE ), true ) ) {
					$revision_source = Repository::SOURCE_SCAN;
				}

				$prev_rev   = $this->repository->get_latest_revision_for_file( $theme_slug, $known_path );
				$line_stats = $this->calculate_line_stats_for_deletion( $prev_rev );

				$revision_id = $this->repository->insert_revision(
					array(
						'theme_slug'     => $theme_slug,
						'relative_path'  => $known_path,
						'event_type'     => Repository::EVENT_DELETED,
						'source'         => $revision_source,
						'storage_status' => Repository::STATUS_DELETED,
						'snapshot_id'    => null,
						'content_hash'   => null,
						'content_size'   => null,
						'lines_added'    => $line_stats['lines_added'],
						'lines_removed'  => $line_stats['lines_removed'],
						'lines_changed'  => $line_stats['lines_changed'],
						'is_binary'      => false,
						'scan_id'        => $scan_id,
						'user_id'        => $user_id,
					)
				);

				if ( null !== $revision_id ) {
					$queue['deleted_count'] = (int) $queue['deleted_count'] + 1;
				} else {
					$this->record_queue_error(
						$queue,
						$theme_slug,
						$known_path,
						__( 'Failed to record file deletion in the database.', 'difftrace' )
					);
				}
			}
		}

		$error_count  = (int) ( $queue['error_count'] ?? 0 );
		$final_status = $error_count > 0
			? Repository::SCAN_STATUS_COMPLETED_WITH_ERRORS
			: Repository::SCAN_STATUS_COMPLETED;

		$this->repository->update_scan(
			$scan_id,
			array(
				'status'          => $final_status,
				'processed_files' => (int) ( $queue['total_files'] ?? 0 ),
				'baseline_count'  => (int) ( $queue['baseline_count'] ?? 0 ),
				'added_count'     => (int) ( $queue['added_count'] ?? 0 ),
				'modified_count'  => (int) ( $queue['modified_count'] ?? 0 ),
				'deleted_count'   => (int) ( $queue['deleted_count'] ?? 0 ),
				'error_count'     => $error_count,
				'error_details'   => ! empty( $queue['errors'] ) ? $queue['errors'] : null,
				'finished_at_utc' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		delete_option( Installer::SCAN_QUEUE_OPTION );
		$this->release_lock();
		wp_unschedule_hook( Installer::CRON_SCAN_CONTINUE_HOOK );

		return array(
			'ok'              => true,
			'done'            => true,
			'scan_id'         => $scan_id,
			'status'          => $final_status,
			'total_files'     => (int) ( $queue['total_files'] ?? 0 ),
			'processed_files' => (int) ( $queue['total_files'] ?? 0 ),
			'baseline_count'  => (int) ( $queue['baseline_count'] ?? 0 ),
			'added_count'     => (int) ( $queue['added_count'] ?? 0 ),
			'modified_count'  => (int) ( $queue['modified_count'] ?? 0 ),
			'deleted_count'   => (int) ( $queue['deleted_count'] ?? 0 ),
			'error_count'     => $error_count,
			'message'         => $error_count > 0
				? __( 'Scan completed with some read errors. Check the scan status details below.', 'difftrace' )
				: __( 'Scan completed successfully.', 'difftrace' ),
		);
	}

	/**
	 * Atomically acquires the scan execution lock using add_option().
	 *
	 * @param string $token        Unique lock token.
	 * @param int    $scan_id      Associated scan ID (0 during initial acquisition).
	 * @param string $trigger_type 'manual' or 'cron'.
	 * @return bool True if acquired.
	 */
	private function acquire_lock( string $token, int $scan_id, string $trigger_type ): bool {
		$lock = array(
			'token'        => $token,
			'scan_id'      => $scan_id,
			'trigger_type' => $trigger_type,
			'expires_at'   => time() + Settings::LOCK_TTL_SECONDS,
		);

		return add_option( Installer::SCAN_LOCK_OPTION, $lock, '', false );
	}

	/**
	 * Refreshes lock expiration while a multi-batch scan is actively making progress.
	 *
	 * @param string $token        Lock token.
	 * @param int    $scan_id      Scan ID.
	 * @param string $trigger_type 'manual' or 'cron'.
	 */
	private function refresh_lock( string $token, int $scan_id, string $trigger_type ): void {
		update_option(
			Installer::SCAN_LOCK_OPTION,
			array(
				'token'        => $token,
				'scan_id'      => $scan_id,
				'trigger_type' => $trigger_type,
				'expires_at'   => time() + Settings::LOCK_TTL_SECONDS,
			),
			false
		);
	}

	/**
	 * Releases the scan execution lock.
	 */
	private function release_lock(): void {
		delete_option( Installer::SCAN_LOCK_OPTION );
	}

	/**
	 * Recovers automatically from an expired lock left behind by a crashed or timed-out scan.
	 */
	private function recover_stale_lock_if_needed(): void {
		$lock = get_option( Installer::SCAN_LOCK_OPTION, null );
		if ( ! is_array( $lock ) ) {
			return;
		}

		$expires_at = (int) ( $lock['expires_at'] ?? 0 );
		if ( $expires_at > time() ) {
			return;
		}

		$scan_id = (int) ( $lock['scan_id'] ?? 0 );
		$reason  = __( 'The previous scan timed out or terminated unexpectedly before completion.', 'difftrace' );

		if ( $scan_id > 0 ) {
			$existing = $this->repository->get_scan( $scan_id );
			if ( is_array( $existing ) && Repository::SCAN_STATUS_RUNNING === $existing['status'] ) {
				$errors   = is_array( $existing['error_details'] ) ? $existing['error_details'] : array();
				$errors[] = array(
					'theme_slug'    => '',
					'relative_path' => '',
					'message'       => $reason,
				);
				$this->repository->update_scan(
					$scan_id,
					array(
						'status'          => Repository::SCAN_STATUS_FAILED,
						'error_count'     => max( 1, (int) $existing['error_count'] + 1 ),
						'error_details'   => $errors,
						'finished_at_utc' => gmdate( 'Y-m-d H:i:s' ),
					)
				);
			}
		}

		$this->repository->mark_stale_running_scans_failed( Settings::LOCK_TTL_SECONDS, $reason );
		delete_option( Installer::SCAN_QUEUE_OPTION );
		delete_option( Installer::SCAN_LOCK_OPTION );
		wp_unschedule_hook( Installer::CRON_SCAN_CONTINUE_HOOK );
	}

	/**
	 * Schedules a one-shot WP-Cron event to continue the current batch scan.
	 */
	private function schedule_cron_continuation(): void {
		if ( false === wp_next_scheduled( Installer::CRON_SCAN_CONTINUE_HOOK ) ) {
			wp_schedule_single_event( time() + self::CRON_CONTINUE_DELAY_SECONDS, Installer::CRON_SCAN_CONTINUE_HOOK );
		}
	}

	/**
	 * Appends a bounded error entry to the scan queue.
	 *
	 * @param array<string, mixed> $queue         Mutable scan queue state.
	 * @param string               $theme_slug    Theme slug.
	 * @param string               $relative_path Relative path.
	 * @param string               $message       Error reason.
	 */
	private function record_queue_error( array &$queue, string $theme_slug, string $relative_path, string $message ): void {
		$queue['error_count'] = (int) ( $queue['error_count'] ?? 0 ) + 1;

		if ( ! isset( $queue['errors'] ) || ! is_array( $queue['errors'] ) ) {
			$queue['errors'] = array();
		}

		if ( count( $queue['errors'] ) < self::MAX_STORED_ERRORS ) {
			$queue['errors'][] = array(
				'theme_slug'    => $theme_slug,
				'relative_path' => $relative_path,
				'message'       => $message,
			);
		}
	}

	/**
	 * Checks whether a path sits beneath a directory that could not be read during scanning.
	 *
	 * @param string       $relative_path Normalized relative path.
	 * @param list<string> $dir_prefixes  Unreadable directory prefixes ending with '/'.
	 * @return bool
	 */
	private function is_under_unreadable_directory( string $relative_path, array $dir_prefixes ): bool {
		foreach ( $dir_prefixes as $prefix ) {
			if ( '' !== $prefix && str_starts_with( $relative_path, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Generates a cryptographically random lock token.
	 *
	 * @return string
	 */
	private function generate_lock_token(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Checks whether the given theme has completed a full initial baseline scan.
	 *
	 * @param string $theme_slug Theme slug.
	 * @return bool
	 */
	private function has_completed_baseline( string $theme_slug ): bool {
		$stored = get_option( Installer::BASELINED_THEMES_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return false;
		}

		return in_array( $theme_slug, $stored, true );
	}

	/**
	 * Records that a theme has completed its full initial baseline scan.
	 *
	 * @param string $theme_slug Theme slug.
	 */
	private function mark_baseline_completed( string $theme_slug ): void {
		$stored = get_option( Installer::BASELINED_THEMES_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		if ( ! in_array( $theme_slug, $stored, true ) ) {
			$stored[] = $theme_slug;
			update_option( Installer::BASELINED_THEMES_OPTION, array_values( $stored ), false );
		}
	}

	/**
	 * Extracts updated theme slugs from upgrader_process_complete hook arguments.
	 *
	 * @param mixed                $upgrader   WP_Upgrader instance.
	 * @param array<string, mixed> $hook_extra Hook extra metadata.
	 * @return list<string>
	 */
	private function extract_updated_theme_slugs( mixed $upgrader, array $hook_extra ): array {
		$slugs = array();

		if ( ! empty( $hook_extra['themes'] ) && is_array( $hook_extra['themes'] ) ) {
			foreach ( $hook_extra['themes'] as $slug ) {
				if ( is_string( $slug ) && '' !== trim( $slug ) ) {
					$slugs[] = sanitize_text_field( $slug );
				}
			}
		}

		if ( ! empty( $hook_extra['theme'] ) && is_string( $hook_extra['theme'] ) ) {
			$slugs[] = sanitize_text_field( $hook_extra['theme'] );
		}

		if ( empty( $slugs ) && is_object( $upgrader ) && isset( $upgrader->result ) && is_array( $upgrader->result ) ) {
			$dest = $upgrader->result['destination_name'] ?? '';
			if ( is_string( $dest ) && '' !== trim( $dest ) ) {
				$slugs[] = sanitize_text_field( $dest );
			}
		}

		return array_values( array_unique( array_filter( $slugs ) ) );
	}

	/**
	 * Queues a deferred theme-update scan when the scan lock is busy.
	 *
	 * @param list<string> $theme_slugs Updated monitored theme slugs.
	 */
	private function queue_pending_theme_update_scan( array $theme_slugs ): void {
		$existing = get_option( Installer::PENDING_UPDATE_THEMES_OPTION, null );
		$merged   = $theme_slugs;

		if ( is_array( $existing ) && ! empty( $existing['themes'] ) && is_array( $existing['themes'] ) ) {
			$merged = array_merge( array_map( 'strval', $existing['themes'] ), $theme_slugs );
		}

		$merged = array_values( array_unique( array_filter( $merged ) ) );
		if ( empty( $merged ) ) {
			return;
		}

		update_option(
			Installer::PENDING_UPDATE_THEMES_OPTION,
			array(
				'themes'   => $merged,
				'attempts' => 0,
			),
			false
		);

		if ( false === wp_next_scheduled( Installer::CRON_THEME_UPDATE_HOOK ) ) {
			wp_schedule_single_event( time() + 30, Installer::CRON_THEME_UPDATE_HOOK );
		}
	}

	/**
	 * Computes line change statistics for a newly added or modified text file during scanning.
	 *
	 * @param string                    $event_type Event type constant.
	 * @param array<string, mixed>|null $latest     Previous latest revision row (if any).
	 * @param array<string, mixed>      $inspected  Inspected file data.
	 * @return array{lines_added: ?int, lines_removed: ?int, lines_changed: ?int}
	 */
	private function calculate_line_stats_for_file_change( string $event_type, ?array $latest, array $inspected ): array {
		$empty = array(
			'lines_added'   => null,
			'lines_removed' => null,
			'lines_changed' => null,
		);

		if ( Repository::EVENT_BASELINE === $event_type || ! empty( $inspected['is_binary'] ) || ! empty( $inspected['too_large'] ) ) {
			return $empty;
		}

		$new_text = (string) ( $inspected['content'] ?? '' );

		if ( Repository::EVENT_ADDED === $event_type || null === $latest || Repository::EVENT_DELETED === $latest['event_type'] ) {
			return Diff_Service::calculate_line_change_stats( null, $new_text );
		}

		if ( ! empty( $latest['is_binary'] ) || Repository::STATUS_STORED !== $latest['storage_status'] ) {
			return $empty;
		}

		$prev_snap = $this->repository->get_snapshot_content(
			(int) ( $latest['snapshot_id'] ?? 0 ),
			is_string( $latest['content_hash'] ) ? $latest['content_hash'] : null
		);
		if ( ! $prev_snap['ok'] ) {
			return $empty;
		}

		return Diff_Service::calculate_line_change_stats( (string) $prev_snap['content'], $new_text );
	}

	/**
	 * Computes removed line statistics for a deleted file against its immediately preceding stored revision.
	 *
	 * @param array<string, mixed>|null $prev_rev Previous latest revision row.
	 * @return array{lines_added: ?int, lines_removed: ?int, lines_changed: ?int}
	 */
	private function calculate_line_stats_for_deletion( ?array $prev_rev ): array {
		if (
			! is_array( $prev_rev ) ||
			! empty( $prev_rev['is_binary'] ) ||
			Repository::STATUS_STORED !== ( $prev_rev['storage_status'] ?? '' )
		) {
			return array(
				'lines_added'   => null,
				'lines_removed' => null,
				'lines_changed' => null,
			);
		}

		$prev_snap = $this->repository->get_snapshot_content(
			(int) ( $prev_rev['snapshot_id'] ?? 0 ),
			is_string( $prev_rev['content_hash'] ) ? $prev_rev['content_hash'] : null
		);
		if ( ! $prev_snap['ok'] ) {
			return array(
				'lines_added'   => null,
				'lines_removed' => null,
				'lines_changed' => null,
			);
		}

		return Diff_Service::calculate_line_change_stats( (string) $prev_snap['content'], null );
	}

	/**
	 * Formats byte counts cleanly with WordPress size_format() fallback.
	 *
	 * @param int $bytes Byte count.
	 * @return string
	 */
	private function format_bytes( int $bytes ): string {
		if ( function_exists( 'size_format' ) ) {
			$formatted = size_format( $bytes, 1 );
			if ( is_string( $formatted ) && '' !== $formatted ) {
				return $formatted;
			}
		}

		return $bytes . ' B';
	}
}
