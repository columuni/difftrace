<?php
/**
 * Tracks before-and-after theme file edits made via the WordPress Theme File Editor.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Captures Theme File Editor saves and records verified before/after revisions.
 */
final class Editor_Tracker {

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
	 * Pending edit state captured right before WordPress writes the theme file.
	 *
	 * @var array{
	 *     theme_slug: string,
	 *     relative_path: string,
	 *     expected_hash: string,
	 *     before: array<string, mixed>,
	 *     user_id: int,
	 *     max_file_size: int
	 * }|null
	 */
	private ?array $pending_edit = null;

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
	 * Registers WordPress hooks for Theme File Editor change tracking.
	 */
	public function register(): void {
		// Priority 1 runs before WordPress core's wp_ajax_edit_theme_plugin_file() at priority 10.
		add_action( 'wp_ajax_edit-theme-plugin-file', array( $this, 'capture_before_ajax_edit' ), 1 );
		// Fallback for non-AJAX theme-editor.php form submissions.
		add_action( 'load-theme-editor.php', array( $this, 'capture_before_form_edit' ), 1 );
	}

	/**
	 * Captures file state before WordPress processes an AJAX Theme File Editor save.
	 */
	public function capture_before_ajax_edit(): void {
		if ( ! current_user_can( 'edit_themes' ) ) {
			return;
		}

		// Only intercept theme edits (ignore plugin editor requests).
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified immediately below using WordPress core's action format.
		if ( empty( $_POST['theme'] ) || ! empty( $_POST['plugin'] ) || ! isset( $_POST['file'], $_POST['newcontent'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified via check_ajax_referer() below.
		$theme_slug = sanitize_text_field( wp_unslash( (string) $_POST['theme'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified via check_ajax_referer() below.
		$raw_file = (string) wp_unslash( $_POST['file'] );

		if ( false === check_ajax_referer( 'edit-theme_' . $theme_slug . '_' . $raw_file, 'nonce', false ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact raw file content required for checksum verification; never executed or rendered unsanitized.
		$new_content = (string) wp_unslash( $_POST['newcontent'] );

		$this->prepare_pending_edit( $theme_slug, $raw_file, $new_content );
	}

	/**
	 * Captures file state before WordPress processes a legacy non-AJAX theme-editor.php POST save.
	 */
	public function capture_before_form_edit(): void {
		if ( ! current_user_can( 'edit_themes' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified via wp_verify_nonce() below.
		if ( ! isset( $_POST['action'], $_POST['theme'], $_POST['file'], $_POST['newcontent'] ) || 'update' !== $_POST['action'] ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below.
		$theme_slug = sanitize_text_field( wp_unslash( (string) $_POST['theme'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below.
		$raw_file = (string) wp_unslash( $_POST['file'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below.
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'edit-theme_' . $theme_slug . '_' . $raw_file ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact raw file content required for checksum verification.
		$new_content = (string) wp_unslash( $_POST['newcontent'] );

		$this->prepare_pending_edit( $theme_slug, $raw_file, $new_content );
	}

	/**
	 * Verifies whether the Theme File Editor save actually succeeded and records before/after revisions.
	 *
	 * Called on PHP shutdown after WordPress completes (or rolls back) the file edit.
	 */
	public function finalize_after_edit(): void {
		if ( null === $this->pending_edit ) {
			return;
		}

		$pending            = $this->pending_edit;
		$this->pending_edit = null;

		$after = $this->inspector->inspect_file(
			$pending['theme_slug'],
			$pending['relative_path'],
			$pending['max_file_size']
		);

		if ( ! $after['ok'] || ! is_string( $after['content_hash'] ) ) {
			return;
		}

		$before      = $pending['before'];
		$before_hash = is_string( $before['content_hash'] ?? null ) ? $before['content_hash'] : null;

		// If the file on disk did not change (e.g., failed write, rollback after syntax check, or no-op save), record nothing.
		if ( null !== $before_hash && hash_equals( $before_hash, $after['content_hash'] ) ) {
			return;
		}

		// Only record as a successful editor save if the persisted file matches the submitted content.
		if ( ! hash_equals( $pending['expected_hash'], $after['content_hash'] ) ) {
			return;
		}

		$latest = $this->repository->get_latest_revision_for_file( $pending['theme_slug'], $pending['relative_path'] );

		// Ensure the pre-edit version is preserved in history if it is not already the latest recorded state.
		$latest_matches_before = is_array( $latest ) &&
			Repository::EVENT_DELETED !== $latest['event_type'] &&
			is_string( $latest['content_hash'] ) &&
			null !== $before_hash &&
			hash_equals( $latest['content_hash'], $before_hash );

		if ( ! $latest_matches_before && ! empty( $before['ok'] ) ) {
			$before_event = null === $latest ? Repository::EVENT_BASELINE : Repository::EVENT_MODIFIED;
			$before_stats = array(
				'lines_added'   => null,
				'lines_removed' => null,
				'lines_changed' => null,
			);

			if (
				Repository::EVENT_MODIFIED === $before_event &&
				empty( $before['is_binary'] ) &&
				empty( $before['too_large'] ) &&
				is_array( $latest ) &&
				empty( $latest['is_binary'] ) &&
				Repository::STATUS_STORED === $latest['storage_status']
			) {
				$prev_snap = $this->repository->get_snapshot_content(
					(int) ( $latest['snapshot_id'] ?? 0 ),
					is_string( $latest['content_hash'] ) ? $latest['content_hash'] : null
				);
				if ( $prev_snap['ok'] ) {
					$before_stats = Diff_Service::calculate_line_change_stats(
						(string) $prev_snap['content'],
						(string) ( $before['content'] ?? '' )
					);
				}
			}

			$this->persist_inspected_revision(
				$pending['theme_slug'],
				$pending['relative_path'],
				$before,
				$before_event,
				Repository::SOURCE_EDITOR,
				$pending['user_id'],
				$pending['max_file_size'],
				$before_stats
			);
		}

		$after_stats = array(
			'lines_added'   => null,
			'lines_removed' => null,
			'lines_changed' => null,
		);
		if (
			empty( $after['is_binary'] ) &&
			empty( $after['too_large'] ) &&
			! empty( $before['ok'] ) &&
			empty( $before['is_binary'] ) &&
			empty( $before['too_large'] )
		) {
			$after_stats = Diff_Service::calculate_line_change_stats(
				(string) ( $before['content'] ?? '' ),
				(string) ( $after['content'] ?? '' )
			);
		}

		$this->persist_inspected_revision(
			$pending['theme_slug'],
			$pending['relative_path'],
			$after,
			Repository::EVENT_MODIFIED,
			Repository::SOURCE_EDITOR,
			$pending['user_id'],
			$pending['max_file_size'],
			$after_stats
		);
	}

	/**
	 * Validates the target theme/path, captures pre-edit file state, and registers the post-save callback.
	 *
	 * @param string $theme_slug  Target theme slug.
	 * @param string $raw_file    Raw relative path submitted by Theme File Editor.
	 * @param string $new_content Unslashed new file content submitted by Theme File Editor.
	 */
	private function prepare_pending_edit( string $theme_slug, string $raw_file, string $new_content ): void {
		$monitored = $this->settings->get_monitored_theme_slugs();
		if ( ! in_array( $theme_slug, $monitored, true ) ) {
			return;
		}

		$normalized = $this->inspector->normalize_relative_path( $raw_file );
		if ( null === $normalized || $this->inspector->is_excluded_relative_path( $normalized ) ) {
			return;
		}

		$max_file_size = (int) $this->settings->get( 'max_file_size', Settings::DEFAULT_MAX_FILE_SIZE );
		$before        = $this->inspector->inspect_file( $theme_slug, $normalized, $max_file_size );

		if ( ! $before['ok'] ) {
			return;
		}

		$this->pending_edit = array(
			'theme_slug'    => $theme_slug,
			'relative_path' => $normalized,
			'expected_hash' => hash( 'sha256', $new_content ),
			'before'        => $before,
			'user_id'       => get_current_user_id(),
			'max_file_size' => $max_file_size,
		);

		add_action( 'shutdown', array( $this, 'finalize_after_edit' ), 1 );
	}

	/**
	 * Persists an inspected file snapshot and revision row.
	 *
	 * @param string               $theme_slug    Theme slug.
	 * @param string               $relative_path Normalized relative path.
	 * @param array<string, mixed> $inspected     Result of File_Inspector::inspect_file().
	 * @param string               $event_type    Revision event_type constant.
	 * @param string               $source        Revision source constant.
	 * @param int                  $user_id       User ID.
	 * @param int                  $max_file_size Max file size in bytes.
	 */
	private function persist_inspected_revision(
		string $theme_slug,
		string $relative_path,
		array $inspected,
		string $event_type,
		string $source,
		int $user_id,
		int $max_file_size,
		array $line_stats = array()
	): void {
		$storage_status = Repository::STATUS_STORED;
		$snapshot_id    = null;
		$status_note    = null;

		if ( ! empty( $inspected['too_large'] ) ) {
			$storage_status = Repository::STATUS_TOO_LARGE;
			$size_label     = function_exists( 'size_format' ) ? (string) size_format( (int) $inspected['content_size'], 1 ) : ( (int) $inspected['content_size'] . ' B' );
			$limit_label    = function_exists( 'size_format' ) ? (string) size_format( $max_file_size, 1 ) : ( $max_file_size . ' B' );
			$status_note    = sprintf(
				/* translators: 1: Actual file size, 2: Configured maximum size. */
				__( 'File size (%1$s) exceeds the maximum snapshot size limit (%2$s). Content was not stored.', 'difftrace' ),
				$size_label,
				$limit_label
			);
		} else {
			$stored = $this->repository->store_snapshot( (string) $inspected['content'], $inspected['content_hash'] );
			if ( ! $stored['ok'] || null === $stored['snapshot_id'] ) {
				return;
			}
			$snapshot_id = $stored['snapshot_id'];
		}

		$this->repository->insert_revision(
			array(
				'theme_slug'     => $theme_slug,
				'relative_path'  => $relative_path,
				'event_type'     => $event_type,
				'source'         => $source,
				'storage_status' => $storage_status,
				'snapshot_id'    => $snapshot_id,
				'content_hash'   => $inspected['content_hash'],
				'content_size'   => $inspected['content_size'],
				'lines_added'    => $line_stats['lines_added'] ?? null,
				'lines_removed'  => $line_stats['lines_removed'] ?? null,
				'lines_changed'  => $line_stats['lines_changed'] ?? null,
				'is_binary'      => (bool) $inspected['is_binary'],
				'status_note'    => $status_note,
				'user_id'        => $user_id,
			)
		);
	}
}
