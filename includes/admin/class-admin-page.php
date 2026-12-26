<?php
/**
 * Main WordPress admin controller for Tools -> DiffTrace.
 *
 * Handles menu registration, capability & nonce verification, settings management,
 * AJAX chunked scanning, restore form processing, and view routing.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace\Admin;

use DiffTrace\Diff_Service;
use DiffTrace\Installer;
use DiffTrace\Pruner;
use DiffTrace\Repository;
use DiffTrace\Restorer;
use DiffTrace\Scanner;
use DiffTrace\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates DiffTrace WordPress admin screens and authenticated actions.
 */
final class Admin_Page {

	public const PAGE_SLUG              = 'difftrace';
	private const SCAN_NONCE_KEY        = 'difftrace_scan_action';
	private const INLINE_DIFF_NONCE_KEY = 'difftrace_inline_diff_action';
	private const NOTICE_TTL            = 60;

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Repository service.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * Scanner service.
	 *
	 * @var Scanner
	 */
	private Scanner $scanner;

	/**
	 * Diff service.
	 *
	 * @var Diff_Service
	 */
	private Diff_Service $diff_service;

	/**
	 * Restorer service.
	 *
	 * @var Restorer
	 */
	private Restorer $restorer;

	/**
	 * Optional retention pruner service (lazily instantiated if omitted).
	 *
	 * @var Pruner|null
	 */
	private ?Pruner $pruner = null;

	/**
	 * Registered admin page hook suffix.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Constructor.
	 *
	 * @param Settings     $settings     Settings service.
	 * @param Repository   $repository   Repository service.
	 * @param Scanner      $scanner      Scanner service.
	 * @param Diff_Service $diff_service Diff service.
	 * @param Restorer     $restorer     Restorer service.
	 * @param Pruner|null  $pruner       Optional retention pruner service.
	 */
	public function __construct(
		Settings $settings,
		Repository $repository,
		Scanner $scanner,
		Diff_Service $diff_service,
		Restorer $restorer,
		?Pruner $pruner = null
	) {
		$this->settings     = $settings;
		$this->repository   = $repository;
		$this->scanner      = $scanner;
		$this->diff_service = $diff_service;
		$this->restorer     = $restorer;
		$this->pruner       = $pruner;
	}

	/**
	 * Registers admin menus, scripts, POST handlers, and AJAX endpoints.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		if ( defined( 'DIFFTRACE_BASENAME' ) ) {
			add_filter( 'plugin_action_links_' . DIFFTRACE_BASENAME, array( $this, 'add_plugin_action_links' ) );
		}

		add_action( 'admin_post_difftrace_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_difftrace_execute_restore', array( $this, 'handle_execute_restore' ) );
		add_action( 'admin_post_difftrace_manual_scan_fallback', array( $this, 'handle_manual_scan_fallback' ) );
		add_action( 'admin_post_difftrace_delete_revisions', array( $this, 'handle_delete_revisions' ) );
		add_action( 'admin_post_difftrace_run_cleanup', array( $this, 'handle_run_cleanup' ) );
		add_action( 'admin_post_difftrace_purge_history', array( $this, 'handle_purge_history' ) );

		add_action( 'wp_ajax_difftrace_scan_start', array( $this, 'handle_ajax_scan_start' ) );
		add_action( 'wp_ajax_difftrace_scan_batch', array( $this, 'handle_ajax_scan_batch' ) );
		add_action( 'wp_ajax_difftrace_inline_diff', array( $this, 'handle_ajax_inline_diff' ) );
	}

	/**
	 * Adds a Settings link directly to the right of Deactivate on the Plugins screen.
	 *
	 * @param array<string, string> $links Existing plugin action links.
	 * @return array<string, string>
	 */
	public function add_plugin_action_links( array $links ): array {
		if ( ! current_user_can( Settings::get_required_capability() ) ) {
			return $links;
		}

		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( self::get_page_url() ),
			esc_html__( 'Settings', 'difftrace' )
		);

		$updated  = array();
		$inserted = false;
		foreach ( $links as $key => $link_html ) {
			$updated[ $key ] = $link_html;
			if ( 'deactivate' === $key ) {
				$updated['settings'] = $settings_link;
				$inserted            = true;
			}
		}

		if ( ! $inserted ) {
			$updated['settings'] = $settings_link;
		}

		return $updated;
	}

	/**
	 * Registers "Tools -> DiffTrace".
	 */
	public function register_menu(): void {
		$hook = add_management_page(
			__( 'DiffTrace', 'difftrace' ),
			__( 'DiffTrace', 'difftrace' ),
			Settings::get_required_capability(),
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);

		if ( is_string( $hook ) ) {
			$this->hook_suffix = $hook;
		}
	}

	/**
	 * Enqueues DiffTrace styles and scripts strictly on the plugin's own admin screen.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		$syntax_highlight = (bool) $this->settings->get( 'syntax_highlight', Settings::DEFAULT_SYNTAX_HIGHLIGHT );
		$style_deps       = array();
		$script_deps      = array();

		if ( $syntax_highlight ) {
			$has_cm_style  = ! function_exists( 'wp_style_is' ) || wp_style_is( 'wp-codemirror', 'registered' );
			$has_cm_script = ! function_exists( 'wp_script_is' ) || wp_script_is( 'wp-codemirror', 'registered' );

			if ( $has_cm_style ) {
				wp_enqueue_style( 'wp-codemirror' );
				$style_deps[] = 'wp-codemirror';
			}
			if ( $has_cm_script ) {
				wp_enqueue_script( 'wp-codemirror' );
				$script_deps[] = 'wp-codemirror';
			}
		}

		wp_enqueue_style(
			'difftrace-admin',
			DIFFTRACE_URL . 'assets/css/admin.css',
			$style_deps,
			$this->get_asset_version( 'assets/css/admin.css' )
		);

		wp_enqueue_script(
			'difftrace-admin',
			DIFFTRACE_URL . 'assets/js/admin.js',
			$script_deps,
			$this->get_asset_version( 'assets/js/admin.js' ),
			true
		);

		wp_localize_script(
			'difftrace-admin',
			'difftraceAdmin',
			array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'nonce'           => wp_create_nonce( self::SCAN_NONCE_KEY ),
				'diffNonce'       => wp_create_nonce( self::INLINE_DIFF_NONCE_KEY ),
				'defaultLayout'   => $this->diff_service->resolve_layout(),
				'syntaxHighlight' => $syntax_highlight,
				'i18n'            => array(
					'starting'            => __( 'Starting scan...', 'difftrace' ),
					/* translators: 1: Processed files count, 2: Total files count. */
					'progress'            => __( 'Scanning theme files: %1$d / %2$d...', 'difftrace' ),
					'finalizing'          => __( 'Checking deleted files and finalizing scan...', 'difftrace' ),
					'completed'           => __( 'Scan completed. Reloading status...', 'difftrace' ),
					'completedErrors'     => __( 'Scan completed with some read errors. Reloading status...', 'difftrace' ),
					'errorGeneric'        => __( 'Scan failed due to a communication or server error.', 'difftrace' ),
					'inlineLoading'       => __( 'Loading diff...', 'difftrace' ),
					/* translators: 1: Loaded diffs count, 2: Total diffs count. */
					'inlineBulkLoading'   => __( 'Loading diffs: %1$d / %2$d...', 'difftrace' ),
					/* translators: %d: Number of expanded diffs. */
					'inlineBulkDone'      => __( 'Expanded %d diffs.', 'difftrace' ),
					'inlineError'         => __( 'Failed to load diff.', 'difftrace' ),
					'inlineRetry'         => __( 'Retry', 'difftrace' ),
					'inlineExpandLabel'   => __( 'Open Diff', 'difftrace' ),
					'inlineCollapseLabel' => __( 'Collapse', 'difftrace' ),
					/* translators: 1: Revision ID, 2: File relative path. */
					'confirmDeleteSingle' => __( 'Delete revision #%1$d (%2$s) from DiffTrace history? Theme files on the server will not be modified.', 'difftrace' ),
					/* translators: %d: Number of selected revisions. */
					'confirmDeleteBulk'   => __( 'Delete %d selected revision(s) from DiffTrace history? Theme files on the server will not be modified.', 'difftrace' ),
					'bulkNoSelection'     => __( 'Please select at least one revision to delete.', 'difftrace' ),
					'bulkNoAction'        => __( 'Please select a bulk action first.', 'difftrace' ),
				),
			)
		);
	}

	/**
	 * Renders the main admin screen and delegates to the active sub-view.
	 */
	public function render_page(): void {
		if ( ! current_user_can( Settings::get_required_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'difftrace' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view routing parameters.
		$view           = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( (string) $_GET['view'] ) ) : 'history';
		$revision_id    = isset( $_GET['revision_id'] ) ? absint( $_GET['revision_id'] ) : 0;
		$return_filters = self::extract_history_filters( $_GET );

		$compare_param = '';
		if ( ! empty( $_GET['compare_current'] ) ) {
			$compare_param = 'current';
		} elseif ( isset( $_GET['compare_id'] ) ) {
			$raw_compare = sanitize_key( wp_unslash( (string) $_GET['compare_id'] ) );
			if ( 'none' === $raw_compare || '0' === $raw_compare ) {
				$compare_param = 'none';
			} elseif ( 'current' === $raw_compare ) {
				$compare_param = 'current';
			} elseif ( ctype_digit( $raw_compare ) && (int) $raw_compare > 0 ) {
				$compare_param = $raw_compare;
			}
		}
		$diff_scope  = isset( $_GET['diff_scope'] ) ? sanitize_key( wp_unslash( (string) $_GET['diff_scope'] ) ) : 'context';
		$diff_scope  = 'all' === $diff_scope ? 'all' : 'context';
		$raw_layout  = isset( $_GET['diff_layout'] ) ? sanitize_key( wp_unslash( (string) $_GET['diff_layout'] ) ) : '';
		$diff_layout = in_array( $raw_layout, Settings::ALLOWED_DIFF_LAYOUTS, true ) ? $raw_layout : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$active_tab = in_array( $view, array( 'history', 'settings' ), true ) ? $view : 'history';
		?>
		<div class="wrap difftrace-wrap">
			<h1><?php esc_html_e( 'DiffTrace', 'difftrace' ); ?></h1>

			<?php $this->render_flash_notice(); ?>
			<?php $this->render_environment_notices( $active_tab ); ?>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'DiffTrace sections', 'difftrace' ); ?>">
				<a
					href="<?php echo esc_url( self::get_page_url( 'history' ) ); ?>"
					class="nav-tab <?php echo 'history' === $active_tab ? 'nav-tab-active' : ''; ?>"
					<?php echo 'history' === $active_tab ? 'aria-current="page"' : ''; ?>
				>
					<?php esc_html_e( 'History', 'difftrace' ); ?>
				</a>
				<a
					href="<?php echo esc_url( self::get_page_url( 'settings' ) ); ?>"
					class="nav-tab <?php echo 'settings' === $active_tab ? 'nav-tab-active' : ''; ?>"
					<?php echo 'settings' === $active_tab ? 'aria-current="page"' : ''; ?>
				>
					<?php esc_html_e( 'Settings & Scan', 'difftrace' ); ?>
				</a>
			</nav>

			<div class="difftrace-content">
				<?php
				if ( 'diff' === $view && $revision_id > 0 ) {
					$diff_view = new Diff_View( $this->repository, $this->diff_service, $this->restorer );
					$diff_view->render( $revision_id, $compare_param, $return_filters, $diff_scope, $diff_layout );
				} elseif ( 'restore' === $view && $revision_id > 0 ) {
					$restore_view = new Restore_View( $this->diff_service, $this->restorer );
					$restore_view->render( $revision_id, $return_filters );
				} elseif ( 'settings' === $view ) {
					$this->render_settings_tab();
				} else {
					$this->render_history_tab();
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Handles saving settings from the Settings tab.
	 */
	public function handle_save_settings(): void {
		$this->assert_post_request();

		if ( ! current_user_can( Settings::get_required_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'difftrace' ) );
		}

		check_admin_referer( 'difftrace_save_settings', 'difftrace_nonce' );

		$additional_raw = isset( $_POST['additional_themes'] ) && is_array( $_POST['additional_themes'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['additional_themes'] ) )
			: array();

		$scan_interval    = isset( $_POST['scan_interval'] ) ? sanitize_key( wp_unslash( (string) $_POST['scan_interval'] ) ) : Settings::DEFAULT_SCAN_INTERVAL;
		$retention_days   = isset( $_POST['retention_days'] ) ? absint( $_POST['retention_days'] ) : Settings::DEFAULT_RETENTION_DAYS;
		$max_size_kb      = isset( $_POST['max_file_size_kb'] ) ? absint( $_POST['max_file_size_kb'] ) : (int) ( Settings::DEFAULT_MAX_FILE_SIZE / 1024 );
		$history_per_page = isset( $_POST['history_per_page'] ) ? absint( $_POST['history_per_page'] ) : Settings::DEFAULT_HISTORY_PER_PAGE;
		$diff_layout      = isset( $_POST['diff_layout'] ) ? sanitize_key( wp_unslash( (string) $_POST['diff_layout'] ) ) : Settings::DEFAULT_DIFF_LAYOUT;
		$syntax_highlight = ! empty( $_POST['syntax_highlight'] );

		$this->settings->update(
			array(
				'additional_themes' => $additional_raw,
				'scan_interval'     => $scan_interval,
				'retention_days'    => $retention_days,
				'max_file_size'     => $max_size_kb * 1024,
				'history_per_page'  => $history_per_page,
				'diff_layout'       => $diff_layout,
				'syntax_highlight'  => $syntax_highlight,
			)
		);

		$this->set_flash_notice( 'success', __( 'Settings saved.', 'difftrace' ) );
		wp_safe_redirect( self::get_page_url( 'settings' ) );
		exit;
	}

	/**
	 * Handles executing a confirmed file restore request.
	 */
	public function handle_execute_restore(): void {
		$this->assert_post_request();

		if ( ! current_user_can( Settings::get_required_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'difftrace' ) );
		}

		$revision_id = isset( $_POST['revision_id'] ) ? absint( $_POST['revision_id'] ) : 0;
		check_admin_referer( 'difftrace_restore_' . $revision_id, 'difftrace_nonce' );

		$return_filters = self::extract_history_filters( $_POST );

		if ( $revision_id <= 0 ) {
			$this->set_flash_notice( 'error', __( 'Invalid revision ID.', 'difftrace' ) );
			wp_safe_redirect( self::get_history_url( $return_filters ) );
			exit;
		}

		$preview = $this->restorer->preview_restore( $revision_id );
		if ( ! empty( $preview['is_destructive_delete'] ) && empty( $_POST['confirm_delete'] ) ) {
			$this->set_flash_notice( 'error', __( 'Please check the confirmation box before deleting the file from the server.', 'difftrace' ) );
			wp_safe_redirect( self::get_restore_url( $revision_id, $return_filters ) );
			exit;
		}

		$result = $this->restorer->restore( $revision_id, get_current_user_id() );

		if ( ! empty( $result['ok'] ) ) {
			$this->set_flash_notice( 'success', (string) $result['message'] );
			wp_safe_redirect( self::get_history_url( $return_filters ) );
			exit;
		}

		$this->set_flash_notice( 'error', (string) ( $result['message'] ?? __( 'Restore failed.', 'difftrace' ) ) );
		wp_safe_redirect( self::get_restore_url( $revision_id, $return_filters ) );
		exit;
	}

	/**
	 * Non-JS fallback handler for the "Scan Now" button.
	 */
	public function handle_manual_scan_fallback(): void {
		$this->assert_post_request();

		if ( ! current_user_can( Settings::get_required_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'difftrace' ) );
		}

		check_admin_referer( self::SCAN_NONCE_KEY, 'difftrace_nonce' );

		$started = $this->scanner->start_scan( 'manual', get_current_user_id() );
		if ( ! $started['ok'] ) {
			$this->set_flash_notice( 'error', (string) ( $started['message'] ?? __( 'Could not start scan.', 'difftrace' ) ) );
			wp_safe_redirect( self::get_page_url( 'settings' ) );
			exit;
		}

		if ( ! empty( $started['done'] ) ) {
			$this->set_flash_notice( 'success', (string) ( $started['message'] ?? __( 'Scan completed.', 'difftrace' ) ) );
			wp_safe_redirect( self::get_page_url( 'settings' ) );
			exit;
		}

		$result = $this->scanner->process_batch( (string) $started['lock_token'] );
		if ( ! $result['ok'] ) {
			$this->set_flash_notice( 'error', (string) ( $result['message'] ?? __( 'Scan failed.', 'difftrace' ) ) );
		} elseif ( empty( $result['done'] ) ) {
			if ( false === wp_next_scheduled( Installer::CRON_SCAN_CONTINUE_HOOK ) ) {
				wp_schedule_single_event( time() + 10, Installer::CRON_SCAN_CONTINUE_HOOK );
			}
			$this->set_flash_notice(
				'info',
				sprintf(
					/* translators: 1: Processed files, 2: Total files. */
					__( 'Partial scan batch completed (%1$d / %2$d). Remaining files will continue via background schedule, or enable JavaScript for interactive progress.', 'difftrace' ),
					(int) $result['processed_files'],
					(int) $result['total_files']
				)
			);
		} else {
			$type = (int) ( $result['error_count'] ?? 0 ) > 0 ? 'warning' : 'success';
			$this->set_flash_notice( $type, (string) ( $result['message'] ?? __( 'Scan completed.', 'difftrace' ) ) );
		}

		wp_safe_redirect( self::get_page_url( 'settings' ) );
		exit;
	}

	/**
	 * Handles single or bulk deletion of history revisions from the database (never modifies theme files).
	 */
	public function handle_delete_revisions(): void {
		$this->assert_post_request();

		if ( ! current_user_can( Settings::get_required_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'difftrace' ) );
		}

		check_admin_referer( 'difftrace_delete_revisions', 'difftrace_nonce' );

		$return_filters = self::extract_history_filters( $_POST );
		$single_id      = isset( $_POST['difftrace_single_delete_id'] ) ? absint( $_POST['difftrace_single_delete_id'] ) : 0;
		$target_ids     = array();

		if ( $single_id > 0 ) {
			$target_ids = array( $single_id );
		} else {
			$bulk_action = isset( $_POST['difftrace_bulk_action'] ) ? sanitize_key( wp_unslash( (string) $_POST['difftrace_bulk_action'] ) ) : '';
			if ( 'delete' !== $bulk_action ) {
				$this->set_flash_notice( 'warning', __( 'Please select a bulk action first.', 'difftrace' ) );
				wp_safe_redirect( self::get_history_url( $return_filters ) );
				exit;
			}

			$raw_ids = isset( $_POST['revision_ids'] ) && is_array( $_POST['revision_ids'] )
				? array_map( 'absint', wp_unslash( $_POST['revision_ids'] ) )
				: array();
			$target_ids = array_values( array_filter( $raw_ids, static fn ( int $id ): bool => $id > 0 ) );
		}

		if ( empty( $target_ids ) ) {
			$this->set_flash_notice( 'warning', __( 'Please select at least one revision to delete.', 'difftrace' ) );
			wp_safe_redirect( self::get_history_url( $return_filters ) );
			exit;
		}

		$result  = $this->repository->delete_revisions( $target_ids );
		$deleted = (int) $result['deleted'];
		$skipped = (int) $result['skipped_protected'];
		$snaps   = (int) $result['snapshots_deleted'];

		if ( $deleted > 0 ) {
			if ( $skipped > 0 ) {
				$msg = sprintf(
					/* translators: 1: Deleted revisions count, 2: Removed unreferenced snapshots count, 3: Skipped protected latest revisions count. */
					__( 'Deleted %1$d revision(s) and %2$d unreferenced snapshot(s) from history (%3$d latest baseline revision(s) were protected). Theme files on the server were not modified.', 'difftrace' ),
					$deleted,
					$snaps,
					$skipped
				);
			} else {
				$msg = sprintf(
					/* translators: 1: Deleted revisions count, 2: Removed unreferenced snapshots count. */
					__( 'Deleted %1$d revision(s) and %2$d unreferenced snapshot(s) from history. Theme files on the server were not modified.', 'difftrace' ),
					$deleted,
					$snaps
				);
			}
			$this->set_flash_notice( 'success', $msg );
		} elseif ( $skipped > 0 ) {
			$this->set_flash_notice(
				'warning',
				__( 'The selected revision(s) are the latest baseline state for their files and cannot be deleted to prevent false change detection.', 'difftrace' )
			);
		} else {
			$this->set_flash_notice( 'info', __( 'No matching revisions were deleted.', 'difftrace' ) );
		}

		wp_safe_redirect( self::get_history_url( $return_filters ) );
		exit;
	}

	/**
	 * Runs retention cleanup immediately from the Settings & Scan tab.
	 */
	public function handle_run_cleanup(): void {
		$this->assert_post_request();

		if ( ! current_user_can( Settings::get_required_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'difftrace' ) );
		}

		check_admin_referer( 'difftrace_run_cleanup', 'difftrace_nonce' );

		$pruner = $this->pruner ?? new Pruner( $this->settings, $this->repository );
		$result = $pruner->run();

		$this->set_flash_notice(
			'success',
			sprintf(
				/* translators: 1: Deleted revisions count, 2: Deleted snapshots count, 3: Deleted scan records count, 4: Retention period in days. */
				__( 'Cleanup completed (retention: %4$d days). Removed %1$d expired revision(s), %2$d unreferenced snapshot(s), and %3$d old scan log(s). Theme files on the server were not modified.', 'difftrace' ),
				(int) $result['revisions_deleted'],
				(int) $result['snapshots_deleted'],
				(int) $result['scans_deleted'],
				(int) $result['retention_days']
			)
		);

		wp_safe_redirect( self::get_page_url( 'settings' ) );
		exit;
	}

	/**
	 * Purges all past history revisions while keeping each file's latest baseline revision.
	 */
	public function handle_purge_history(): void {
		$this->assert_post_request();

		if ( ! current_user_can( Settings::get_required_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'difftrace' ) );
		}

		check_admin_referer( 'difftrace_purge_history', 'difftrace_nonce' );

		if ( empty( $_POST['confirm_purge_history'] ) ) {
			$this->set_flash_notice(
				'error',
				__( 'Please check the confirmation box before deleting all past history.', 'difftrace' )
			);
			wp_safe_redirect( self::get_page_url( 'settings' ) );
			exit;
		}

		$result = $this->repository->purge_old_revisions_keep_latest();

		$this->set_flash_notice(
			'success',
			sprintf(
				/* translators: 1: Deleted revisions count, 2: Deleted snapshots count, 3: Deleted scan logs count. */
				__( 'Past history cleared while keeping the latest baseline for each file. Removed %1$d revision(s), %2$d unreferenced snapshot(s), and %3$d scan log(s). Theme files on the server were not modified.', 'difftrace' ),
				(int) $result['revisions_deleted'],
				(int) $result['snapshots_deleted'],
				(int) $result['scans_deleted']
			)
		);

		wp_safe_redirect( self::get_page_url( 'settings' ) );
		exit;
	}

	/**
	 * AJAX handler to start a manual scan.
	 */
	public function handle_ajax_scan_start(): void {
		if ( ! current_user_can( Settings::get_required_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'difftrace' ) ), 403 );
		}

		check_ajax_referer( self::SCAN_NONCE_KEY, 'nonce' );

		$result = $this->scanner->start_scan( 'manual', get_current_user_id() );
		if ( ! $result['ok'] ) {
			wp_send_json_error( $result, 409 );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler to process one batch of an active manual scan.
	 */
	public function handle_ajax_scan_batch(): void {
		if ( ! current_user_can( Settings::get_required_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'difftrace' ) ), 403 );
		}

		check_ajax_referer( self::SCAN_NONCE_KEY, 'nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by check_ajax_referer() above.
		$token  = isset( $_POST['lock_token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['lock_token'] ) ) : '';
		$result = $this->scanner->process_batch( $token );

		if ( ! $result['ok'] ) {
			wp_send_json_error( $result, 409 );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler to render an escaped inline diff panel for the History list screen.
	 */
	public function handle_ajax_inline_diff(): void {
		if ( ! current_user_can( Settings::get_required_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'difftrace' ) ), 403 );
		}

		check_ajax_referer( self::INLINE_DIFF_NONCE_KEY, 'nonce' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by check_ajax_referer() above.
		$revision_id    = isset( $_POST['revision_id'] ) ? absint( $_POST['revision_id'] ) : 0;
		$raw_scope      = isset( $_POST['diff_scope'] ) ? sanitize_key( wp_unslash( (string) $_POST['diff_scope'] ) ) : 'context';
		$raw_layout     = isset( $_POST['diff_layout'] ) ? sanitize_key( wp_unslash( (string) $_POST['diff_layout'] ) ) : '';
		$return_filters = self::extract_history_filters( $_POST );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $revision_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid revision ID.', 'difftrace' ) ), 400 );
		}

		$target = $this->repository->get_revision( $revision_id );
		if ( null === $target ) {
			wp_send_json_error( array( 'message' => __( 'The requested revision could not be found.', 'difftrace' ) ), 404 );
		}

		$show_all      = 'all' === $raw_scope;
		$diff_layout   = $this->diff_service->resolve_layout( '' !== $raw_layout ? $raw_layout : null );
		$theme_slug    = (string) $target['theme_slug'];
		$relative_path = (string) $target['relative_path'];
		$prev          = $this->repository->get_previous_revision( $theme_slug, $relative_path, $revision_id );

		if ( is_array( $prev ) ) {
			$result = $this->diff_service->compare_revisions( (int) $prev['id'], $revision_id, $show_all, $diff_layout );
		} else {
			$result = $this->diff_service->compare_revisions( 0, $revision_id, $show_all, $diff_layout );
		}

		$html = $this->render_inline_diff_panel( $target, $result, $show_all, $diff_layout, $return_filters );

		wp_send_json_success(
			array(
				'revision_id' => $revision_id,
				'diff_scope'  => $show_all ? 'all' : 'context',
				'diff_layout' => $diff_layout,
				'mode'        => (string) ( $result['mode'] ?? '' ),
				'html'        => $html,
			)
		);
	}

	/**
	 * Builds sanitized HTML for an expandable inline diff panel inside the History list.
	 *
	 * @param array<string, mixed>  $target         Target revision row.
	 * @param array<string, mixed>  $result         Result from Diff_Service::compare_revisions().
	 * @param bool                  $show_all       Whether full-file mode is active.
	 * @param string                $diff_layout    Active diff layout ('unified' or 'split').
	 * @param array<string, string> $return_filters Sanitized history filter parameters.
	 * @return string Escaped HTML markup.
	 */
	private function render_inline_diff_panel( array $target, array $result, bool $show_all, string $diff_layout, array $return_filters ): string {
		$revision_id = (int) $target['id'];
		$left_rev    = is_array( $result['left_revision'] ?? null ) ? $result['left_revision'] : null;
		$is_split    = Settings::DIFF_LAYOUT_SPLIT === $diff_layout;
		$cm_mode     = (string) ( $result['cm_mode'] ?? '' );
		$detail_url  = self::get_diff_url( $revision_id, '', $return_filters, $show_all ? 'all' : '', $diff_layout );

		if ( null !== $left_rev ) {
			$summary_text = sprintf(
				/* translators: 1: Previous revision ID, 2: Target revision ID. */
				__( 'Comparing #%1$d → #%2$d', 'difftrace' ),
				(int) $left_rev['id'],
				$revision_id
			);
		} else {
			$summary_text = sprintf(
				/* translators: %d: Revision ID. */
				__( 'Single revision (#%d)', 'difftrace' ),
				$revision_id
			);
		}

		$has_text_diff = ! empty( $result['ok'] ) &&
			Diff_Service::MODE_TEXT_DIFF === ( $result['mode'] ?? '' ) &&
			'' !== (string) ( $result['diff_html'] ?? '' );

		ob_start();
		?>
		<div class="difftrace-inline-diff-panel" data-revision-id="<?php echo esc_attr( (string) $revision_id ); ?>" data-diff-scope="<?php echo esc_attr( $show_all ? 'all' : 'context' ); ?>" data-diff-layout="<?php echo esc_attr( $diff_layout ); ?>">
			<div class="difftrace-inline-diff-header">
				<div class="difftrace-inline-diff-summary">
					<strong><?php echo esc_html( $summary_text ); ?></strong>
					<?php if ( $has_text_diff ) : ?>
						<span class="difftrace-inline-diff-mode-badge">
							<?php
							echo esc_html(
								$show_all
									? __( 'Showing all lines in the file.', 'difftrace' )
									: __( 'Showing changes with 3 lines of context.', 'difftrace' )
							);
							?>
						</span>
					<?php endif; ?>
				</div>
				<div class="difftrace-inline-diff-tools">
					<?php if ( $has_text_diff ) : ?>
						<button
							type="button"
							class="button button-small difftrace-inline-layout-toggle"
							data-revision-id="<?php echo esc_attr( (string) $revision_id ); ?>"
							data-target-layout="<?php echo esc_attr( $is_split ? Settings::DIFF_LAYOUT_UNIFIED : Settings::DIFF_LAYOUT_SPLIT ); ?>"
						>
							<?php
							echo esc_html(
								$is_split
									? __( 'Unified view', 'difftrace' )
									: __( 'Split view', 'difftrace' )
							);
							?>
						</button>
						<button
							type="button"
							class="button button-small difftrace-inline-scope-toggle"
							data-revision-id="<?php echo esc_attr( (string) $revision_id ); ?>"
							data-target-scope="<?php echo esc_attr( $show_all ? 'context' : 'all' ); ?>"
						>
							<?php
							echo esc_html(
								$show_all
									? __( 'Changes only (±3 lines)', 'difftrace' )
									: __( 'Show all lines', 'difftrace' )
							);
							?>
						</button>
					<?php endif; ?>
					<a class="button button-small" href="<?php echo esc_url( $detail_url ); ?>">
						<?php esc_html_e( 'Open Full Comparison', 'difftrace' ); ?>
					</a>
				</div>
			</div>

			<?php if ( empty( $result['ok'] ) ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( (string) ( $result['message'] ?? __( 'Failed to load diff.', 'difftrace' ) ) ); ?></p></div>
			<?php elseif ( Diff_Service::MODE_TEXT_DIFF === $result['mode'] ) : ?>
				<?php if ( '' !== (string) ( $result['message'] ?? '' ) ) : ?>
					<div class="notice notice-info inline"><p><?php echo esc_html( (string) $result['message'] ); ?></p></div>
				<?php endif; ?>
				<?php if ( '' !== (string) ( $result['diff_html'] ?? '' ) ) : ?>
					<div class="difftrace-diff-container difftrace-diff-container--inline" role="region" aria-label="<?php esc_attr_e( 'File comparison table', 'difftrace' ); ?>" tabindex="0" data-cm-mode="<?php echo esc_attr( $cm_mode ); ?>">
						<?php echo wp_kses( (string) $result['diff_html'], Diff_View::get_allowed_diff_html() ); ?>
					</div>
				<?php endif; ?>
			<?php elseif ( Diff_Service::MODE_SINGLE_VIEW === $result['mode'] ) : ?>
				<div class="notice notice-info inline"><p><?php echo esc_html( (string) ( $result['message'] ?? '' ) ); ?></p></div>
				<?php if ( Repository::STATUS_STORED === ( $target['storage_status'] ?? '' ) ) : ?>
					<div class="difftrace-code-viewer difftrace-code-viewer--inline" role="region" aria-label="<?php esc_attr_e( 'Stored file content', 'difftrace' ); ?>" tabindex="0" data-cm-mode="<?php echo esc_attr( $cm_mode ); ?>">
						<?php echo wp_kses( $this->diff_service->render_numbered_code_html( (string) ( $result['content_text'] ?? '' ) ), Diff_View::get_allowed_diff_html() ); ?>
					</div>
				<?php endif; ?>
			<?php else : ?>
				<div class="notice notice-info inline"><p><?php echo esc_html( (string) ( $result['message'] ?? '' ) ); ?></p></div>
				<?php if ( ! empty( $target['status_note'] ) ) : ?>
					<p class="description"><?php echo esc_html( (string) $target['status_note'] ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Extracts only allow-listed history filter parameters for safe return navigation.
	 *
	 * @param array<string, mixed> $source Raw request array ($_GET or $_POST).
	 * @return array<string, string>
	 */
	public static function extract_history_filters( array $source ): array {
		$out = array();

		if ( ! empty( $source['theme_slug'] ) && is_string( $source['theme_slug'] ) ) {
			$val = sanitize_text_field( wp_unslash( $source['theme_slug'] ) );
			if ( '' !== $val ) {
				$out['theme_slug'] = $val;
			}
		}

		if ( ! empty( $source['event_type'] ) && is_string( $source['event_type'] ) ) {
			$val = sanitize_key( wp_unslash( $source['event_type'] ) );
			if ( '' !== $val ) {
				$out['event_type'] = $val;
			}
		}

		if ( ! empty( $source['source'] ) && is_string( $source['source'] ) ) {
			$val = sanitize_key( wp_unslash( $source['source'] ) );
			if ( '' !== $val ) {
				$out['source'] = $val;
			}
		}

		foreach ( array( 'date_from', 'date_to' ) as $date_key ) {
			if ( ! empty( $source[ $date_key ] ) && is_string( $source[ $date_key ] ) ) {
				$raw = trim( wp_unslash( $source[ $date_key ] ) );
				if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
					$parts = explode( '-', $raw );
					if ( checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
						$out[ $date_key ] = $raw;
					}
				}
			}
		}

		if ( ! empty( $source['s'] ) && is_string( $source['s'] ) ) {
			$val = sanitize_text_field( wp_unslash( $source['s'] ) );
			if ( '' !== $val ) {
				$out['s'] = $val;
			}
		}

		if ( ! empty( $source['show_baseline'] ) ) {
			$out['show_baseline'] = '1';
		}

		if ( ! empty( $source['orderby'] ) && is_string( $source['orderby'] ) ) {
			$orderby = sanitize_key( wp_unslash( $source['orderby'] ) );
			if ( in_array( $orderby, array( 'created_at', 'lines_changed', 'content_size' ), true ) ) {
				$out['orderby'] = $orderby;
			}
		}

		if ( ! empty( $source['order'] ) && is_string( $source['order'] ) ) {
			$order = strtolower( sanitize_key( wp_unslash( $source['order'] ) ) );
			if ( in_array( $order, array( 'asc', 'desc' ), true ) ) {
				$out['order'] = $order;
			}
		}

		if ( ! empty( $source['paged'] ) ) {
			$paged = absint( $source['paged'] );
			if ( $paged > 1 ) {
				$out['paged'] = (string) $paged;
			}
		}

		return $out;
	}

	/**
	 * Builds a safe URL to the DiffTrace admin screen.
	 *
	 * @param string $view Tab/view key ('history' or 'settings').
	 * @return string
	 */
	public static function get_page_url( string $view = 'history' ): string {
		$args = array( 'page' => self::PAGE_SLUG );
		if ( 'history' !== $view ) {
			$args['view'] = $view;
		}
		return add_query_arg( $args, admin_url( 'tools.php' ) );
	}

	/**
	 * Builds a safe URL back to the History tab preserving allow-listed filter parameters.
	 *
	 * @param array<string, string> $filters Sanitized history filter parameters.
	 * @return string
	 */
	public static function get_history_url( array $filters = array() ): string {
		$args = array_merge( array( 'page' => self::PAGE_SLUG ), $filters );
		return add_query_arg( $args, admin_url( 'tools.php' ) );
	}

	/**
	 * Builds a URL to the Diff view for a specific revision.
	 *
	 * @param int                   $revision_id    Target revision ID.
	 * @param string|int            $compare        '', 'none', 'current', or positive comparison revision ID.
	 * @param array<string, string> $return_filters Optional sanitized history filters to preserve.
	 * @param string                $diff_scope     Optional display scope ('all' for full file, '' or 'context' for ±3 lines).
	 * @param string                $diff_layout    Optional layout override ('unified' or 'split').
	 * @return string
	 */
	public static function get_diff_url( int $revision_id, string|int $compare = '', array $return_filters = array(), string $diff_scope = '', string $diff_layout = '' ): string {
		$args = array_merge(
			$return_filters,
			array(
				'page'        => self::PAGE_SLUG,
				'view'        => 'diff',
				'revision_id' => $revision_id,
			)
		);

		$compare_str = is_int( $compare ) ? ( $compare > 0 ? (string) $compare : '' ) : $compare;
		if ( '' !== $compare_str ) {
			$args['compare_id'] = $compare_str;
		}

		if ( 'all' === $diff_scope ) {
			$args['diff_scope'] = 'all';
		}

		if ( in_array( $diff_layout, Settings::ALLOWED_DIFF_LAYOUTS, true ) ) {
			$args['diff_layout'] = $diff_layout;
		}

		return add_query_arg( $args, admin_url( 'tools.php' ) );
	}

	/**
	 * Builds a URL to the Restore confirmation view for a specific revision.
	 *
	 * @param int                   $revision_id    Target revision ID.
	 * @param array<string, string> $return_filters Optional sanitized history filters to preserve.
	 * @return string
	 */
	public static function get_restore_url( int $revision_id, array $return_filters = array() ): string {
		$args = array_merge(
			$return_filters,
			array(
				'page'        => self::PAGE_SLUG,
				'view'        => 'restore',
				'revision_id' => $revision_id,
			)
		);

		return add_query_arg( $args, admin_url( 'tools.php' ) );
	}

	/**
	 * Builds a cache-busting version string from the plugin version and asset filemtime.
	 *
	 * @param string $relative_path Relative path inside the plugin directory.
	 * @return string
	 */
	private function get_asset_version( string $relative_path ): string {
		if ( defined( 'DIFFTRACE_DIR' ) ) {
			$file_path = DIFFTRACE_DIR . ltrim( $relative_path, '/\\' );
			if ( is_file( $file_path ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Safely falls back to plugin version on stat failure.
				$mtime = @filemtime( $file_path );
				if ( is_int( $mtime ) && $mtime > 0 ) {
					return DIFFTRACE_VERSION . '-' . (string) $mtime;
				}
			}
		}

		return DIFFTRACE_VERSION;
	}

	/**
	 * Rejects non-POST requests on state-mutating admin-post handlers.
	 */
	private function assert_post_request(): void {
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) );
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'Invalid request method.', 'difftrace' ), '', array( 'response' => 405 ) );
		}
	}

	/**
	 * Renders environment notices (baseline prompt, Theme File Editor / DISALLOW_FILE_MODS notice).
	 *
	 * @param string $active_tab Currently active tab ('history' or 'settings').
	 */
	private function render_environment_notices( string $active_tab ): void {
		$status = $this->scanner->get_status();

		if ( ! empty( $status['needs_initial_baseline'] ) ) {
			?>
			<div class="notice notice-info inline">
				<p>
					<strong><?php esc_html_e( 'Initial Baseline Scan Needed:', 'difftrace' ); ?></strong>
					<?php esc_html_e( 'One or more monitored themes do not have a baseline snapshot yet. Run a scan from the Settings & Scan tab to create the initial baseline. Changes made before the first scan cannot be retrieved.', 'difftrace' ); ?>
					<?php if ( 'settings' !== $active_tab ) : ?>
						<a href="<?php echo esc_url( self::get_page_url( 'settings' ) ); ?>">
							<?php esc_html_e( 'Open Settings & Scan', 'difftrace' ); ?>
						</a>
					<?php endif; ?>
				</p>
			</div>
			<?php
		}

		if ( $this->settings->is_file_mods_disabled() ) {
			?>
			<div class="notice notice-warning inline">
				<p>
					<strong><?php esc_html_e( 'File Modifications Disabled (DISALLOW_FILE_MODS):', 'difftrace' ); ?></strong>
					<?php esc_html_e( 'DISALLOW_FILE_MODS is enabled in this environment. Scan-based change detection and diff inspection remain active, while file restoration is disabled for safety.', 'difftrace' ); ?>
				</p>
			</div>
			<?php
		} elseif ( $this->settings->is_theme_editor_disabled() ) {
			?>
			<div class="notice notice-warning inline">
				<p>
					<strong><?php esc_html_e( 'Theme File Editor Disabled:', 'difftrace' ); ?></strong>
					<?php esc_html_e( 'The WordPress Theme File Editor is currently disabled in this environment. Scan-based change detection and restoration are running normally.', 'difftrace' ); ?>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * Renders the History list tab.
	 */
	private function render_history_tab(): void {
		$per_page = (int) $this->settings->get( 'history_per_page', Settings::DEFAULT_HISTORY_PER_PAGE );
		$list     = new History_List( $this->repository, $this->diff_service, $per_page );
		$list->prepare_items();
		$return_filters = $list->get_return_filters();
		?>
		<p class="difftrace-scope-note">
			<?php esc_html_e( 'Scope: DiffTrace tracks server-side theme files only. Block theme Site Editor customizations stored in the database (templates, template parts, Global Styles) are not monitored.', 'difftrace' ); ?>
		</p>

		<?php $list->render_filter_form(); ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="difftrace-history-bulk-form">
			<input type="hidden" name="action" value="difftrace_delete_revisions" />
			<?php wp_nonce_field( 'difftrace_delete_revisions', 'difftrace_nonce' ); ?>
			<?php foreach ( $return_filters as $f_key => $f_val ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $f_key ); ?>" value="<?php echo esc_attr( $f_val ); ?>" />
			<?php endforeach; ?>
			<?php $list->display(); ?>
		</form>
		<?php
	}

	/**
	 * Renders the Settings & Scan tab.
	 */
	private function render_settings_tab(): void {
		$all_settings    = $this->settings->get_all();
		$installed       = $this->settings->get_installed_themes();
		$active_slugs    = $this->settings->get_active_theme_slugs();
		$additional      = $all_settings['additional_themes'];
		$interval_labels = $this->settings->get_scan_interval_labels();
		$layout_labels   = $this->settings->get_diff_layout_labels();
		$status          = $this->scanner->get_status();
		$latest_scan     = $status['latest_scan'];
		$storage_stats   = $this->repository->get_storage_stats();
		$max_size_kb     = (int) round( (int) $all_settings['max_file_size'] / 1024 );
		?>

		<div class="difftrace-settings-grid">
			<section class="difftrace-panel">
				<h2><?php esc_html_e( 'Manual Scan & Status', 'difftrace' ); ?></h2>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="difftrace-manual-scan-form">
					<input type="hidden" name="action" value="difftrace_manual_scan_fallback" />
					<?php wp_nonce_field( self::SCAN_NONCE_KEY, 'difftrace_nonce' ); ?>
					<p>
						<button
							type="submit"
							id="difftrace-scan-now-btn"
							class="button button-primary"
							<?php disabled( ! empty( $status['is_running'] ) ); ?>
						>
							<?php esc_html_e( 'Scan Now', 'difftrace' ); ?>
						</button>
						<?php if ( ! empty( $status['is_running'] ) ) : ?>
							<span class="description"><?php esc_html_e( 'A scan is currently in progress.', 'difftrace' ); ?></span>
						<?php endif; ?>
					</p>
				</form>

				<div id="difftrace-scan-progress-wrap" class="difftrace-progress-wrap" hidden="hidden">
					<div
						class="difftrace-progress-bar-outer"
						role="progressbar"
						aria-label="<?php esc_attr_e( 'Theme scan progress', 'difftrace' ); ?>"
						aria-valuemin="0"
						aria-valuemax="100"
						aria-valuenow="0"
						id="difftrace-scan-progressbar"
					>
						<div class="difftrace-progress-bar-inner" id="difftrace-scan-progress-fill" style="width: 0%;"></div>
					</div>
					<p id="difftrace-scan-status-text" class="description" aria-live="polite"></p>
				</div>

				<table class="widefat striped difftrace-status-table">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'Last Scan Time', 'difftrace' ); ?></th>
							<td>
								<?php
								if ( is_array( $latest_scan ) ) {
									$time_utc = (string) ( $latest_scan['finished_at_utc'] ?? $latest_scan['started_at_utc'] );
									echo esc_html( $this->diff_service->format_utc_datetime( $time_utc ) );
								} else {
									esc_html_e( 'No scans have been run yet.', 'difftrace' );
								}
								?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Last Scan Result', 'difftrace' ); ?></th>
							<td>
								<?php if ( is_array( $latest_scan ) ) : ?>
									<strong><?php echo esc_html( $this->get_scan_status_label( (string) $latest_scan['status'] ) ); ?></strong>
									<br />
									<span class="description">
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: Processed files, 2: Baseline count, 3: Added count, 4: Modified count, 5: Deleted count, 6: Error count. */
												__( 'Files: %1$d | Baseline: %2$d | Added: %3$d | Modified: %4$d | Deleted: %5$d | Errors: %6$d', 'difftrace' ),
												(int) $latest_scan['processed_files'],
												(int) $latest_scan['baseline_count'],
												(int) $latest_scan['added_count'],
												(int) $latest_scan['modified_count'],
												(int) $latest_scan['deleted_count'],
												(int) $latest_scan['error_count']
											)
										);
										?>
									</span>
								<?php else : ?>
									—
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Next Scheduled Scan', 'difftrace' ); ?></th>
							<td>
								<?php
								if ( 'disabled' === $all_settings['scan_interval'] ) {
									esc_html_e( 'Disabled (manual scan only)', 'difftrace' );
								} elseif ( is_int( $status['next_scheduled_timestamp'] ) ) {
									$next_utc = gmdate( 'Y-m-d H:i:s', $status['next_scheduled_timestamp'] );
									echo esc_html( $this->diff_service->format_utc_datetime( $next_utc ) );
								} else {
									esc_html_e( 'Not scheduled', 'difftrace' );
								}
								?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'History Storage Size', 'difftrace' ); ?></th>
							<td>
								<?php
								$stored_label   = size_format( (int) $storage_stats['snapshots_stored_bytes'], 1 );
								$original_label = size_format( (int) $storage_stats['snapshots_original_bytes'], 1 );
								$stored_str     = is_string( $stored_label ) && '' !== $stored_label ? $stored_label : '0 B';
								$original_str   = is_string( $original_label ) && '' !== $original_label ? $original_label : '0 B';
								if ( is_int( $storage_stats['db_estimated_bytes'] ) ) {
									$db_label = size_format( $storage_stats['db_estimated_bytes'], 1 );
									$db_str   = is_string( $db_label ) && '' !== $db_label ? $db_label : '0 B';
									echo '<strong>' . esc_html(
										sprintf(
											/* translators: %s: Estimated total database table size including indexes. */
											__( '~%s (estimated DB size)', 'difftrace' ),
											$db_str
										)
									) . '</strong>';
								} else {
									echo '<strong>' . esc_html(
										sprintf(
											/* translators: %s: Stored compressed snapshot size. */
											__( '%s (stored snapshots)', 'difftrace' ),
											$stored_str
										)
									) . '</strong>';
								}
								?>
								<br />
								<span class="description">
									<?php
									echo esc_html(
										sprintf(
											/* translators: 1: Compressed snapshot size, 2: Uncompressed snapshot size, 3: Total revisions count, 4: Change revisions count (excluding baseline), 5: Unique snapshots count, 6: Scan logs count. */
											__( 'Snapshots: %1$s compressed (%2$s uncompressed) | Revisions: %3$d (%4$d changes) | Unique snapshots: %5$d | Scans: %6$d', 'difftrace' ),
											$stored_str,
											$original_str,
											(int) $storage_stats['revisions_count'],
											(int) $storage_stats['change_revisions_count'],
											(int) $storage_stats['snapshots_count'],
											(int) $storage_stats['scans_count']
										)
									);
									?>
								</span>
							</td>
						</tr>
					</tbody>
				</table>

				<?php if ( is_array( $latest_scan ) && ! empty( $latest_scan['error_details'] ) ) : ?>
					<div class="difftrace-scan-errors">
						<h3><?php esc_html_e( 'Last Scan Errors / Failure Reasons', 'difftrace' ); ?></h3>
						<ul>
							<?php foreach ( $latest_scan['error_details'] as $err ) : ?>
								<li>
									<?php
									$err_theme = (string) ( $err['theme_slug'] ?? '' );
									$err_path  = (string) ( $err['relative_path'] ?? '' );
									$err_msg   = (string) ( $err['message'] ?? '' );
									$prefix    = trim( $err_theme . ( '' !== $err_path ? '/' . $err_path : '' ) );
									if ( '' !== $prefix ) {
										echo '<code>' . esc_html( $prefix ) . '</code> — ';
									}
									echo esc_html( $err_msg );
									?>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>

				<p class="description">
					<?php esc_html_e( 'Note: Scheduled scans rely on WP-Cron and may not run at the exact scheduled time depending on site traffic. If a file is changed multiple times between scans, intermediate versions between scans are not recorded.', 'difftrace' ); ?>
				</p>
			</section>

			<section class="difftrace-panel">
				<h2><?php esc_html_e( 'Monitoring & Retention Settings', 'difftrace' ); ?></h2>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="difftrace_save_settings" />
					<?php wp_nonce_field( 'difftrace_save_settings', 'difftrace_nonce' ); ?>

					<table class="form-table" role="presentation">
						<tbody>
							<tr>
								<th scope="row"><?php esc_html_e( 'Monitored Themes', 'difftrace' ); ?></th>
								<td>
									<fieldset>
										<legend class="screen-reader-text"><?php esc_html_e( 'Monitored Themes', 'difftrace' ); ?></legend>
										<p class="description">
											<?php esc_html_e( 'The active theme (and its parent theme, if applicable) is always monitored automatically. You may also monitor additional installed themes:', 'difftrace' ); ?>
										</p>
										<?php foreach ( $installed as $slug => $theme ) : ?>
											<?php
											$slug_str  = (string) $slug;
											$is_active = in_array( $slug_str, $active_slugs, true );
											$checked   = $is_active || in_array( $slug_str, $additional, true );
											$name      = (string) $theme->get( 'Name' );
											?>
											<label class="difftrace-theme-option">
												<input
													type="checkbox"
													name="additional_themes[]"
													value="<?php echo esc_attr( $slug_str ); ?>"
													<?php checked( $checked ); ?>
													<?php disabled( $is_active ); ?>
												/>
												<strong><?php echo esc_html( '' !== $name ? $name : $slug_str ); ?></strong>
												<code><?php echo esc_html( $slug_str ); ?></code>
												<?php if ( $is_active ) : ?>
													<span class="difftrace-meta-sub"><?php esc_html_e( '(Active / Parent — always monitored)', 'difftrace' ); ?></span>
												<?php endif; ?>
											</label>
										<?php endforeach; ?>
									</fieldset>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<label for="difftrace-scan-interval"><?php esc_html_e( 'Scheduled Scan Interval', 'difftrace' ); ?></label>
								</th>
								<td>
									<select id="difftrace-scan-interval" name="scan_interval">
										<?php foreach ( $interval_labels as $key => $label ) : ?>
											<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $all_settings['scan_interval'], $key ); ?>>
												<?php echo esc_html( $label ); ?>
											</option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<label for="difftrace-retention-days"><?php esc_html_e( 'History Retention Period (Days)', 'difftrace' ); ?></label>
								</th>
								<td>
									<input
										type="number"
										id="difftrace-retention-days"
										name="retention_days"
										class="small-text"
										min="<?php echo esc_attr( (string) Settings::MIN_RETENTION_DAYS ); ?>"
										max="<?php echo esc_attr( (string) Settings::MAX_RETENTION_DAYS ); ?>"
										value="<?php echo esc_attr( (string) $all_settings['retention_days'] ); ?>"
									/>
									<span><?php esc_html_e( 'days', 'difftrace' ); ?></span>
									<p class="description">
										<?php esc_html_e( 'Older revisions and unreferenced snapshots are pruned daily. The latest active revision for each file is always protected to maintain an accurate baseline.', 'difftrace' ); ?>
									</p>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<label for="difftrace-max-size-kb"><?php esc_html_e( 'Maximum Snapshot File Size (KB)', 'difftrace' ); ?></label>
								</th>
								<td>
									<input
										type="number"
										id="difftrace-max-size-kb"
										name="max_file_size_kb"
										class="small-text"
										min="<?php echo esc_attr( (string) ( Settings::MIN_MAX_FILE_SIZE / 1024 ) ); ?>"
										max="<?php echo esc_attr( (string) ( Settings::MAX_MAX_FILE_SIZE / 1024 ) ); ?>"
										value="<?php echo esc_attr( (string) $max_size_kb ); ?>"
									/>
									<span><?php esc_html_e( 'KB (100 KB – 10,240 KB / Default: 1,024 KB = 1 MB)', 'difftrace' ); ?></span>
									<p class="description">
										<?php esc_html_e( 'Files larger than this limit are still detected when changed, with the size limit reason recorded, but their contents are not stored for diffing or restoration.', 'difftrace' ); ?>
									</p>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<label for="difftrace-history-per-page"><?php esc_html_e( 'History Items Per Page', 'difftrace' ); ?></label>
								</th>
								<td>
									<input
										type="number"
										id="difftrace-history-per-page"
										name="history_per_page"
										class="small-text"
										min="<?php echo esc_attr( (string) Settings::MIN_HISTORY_PER_PAGE ); ?>"
										max="<?php echo esc_attr( (string) Settings::MAX_HISTORY_PER_PAGE ); ?>"
										value="<?php echo esc_attr( (string) $all_settings['history_per_page'] ); ?>"
									/>
									<span><?php esc_html_e( 'items (10 – 100 / Default: 20)', 'difftrace' ); ?></span>
									<p class="description">
										<?php esc_html_e( 'Controls how many revision entries are shown per page in the History list. Larger values may take longer when using "Expand all diffs".', 'difftrace' ); ?>
									</p>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<label for="difftrace-diff-layout"><?php esc_html_e( 'Default Diff Layout', 'difftrace' ); ?></label>
								</th>
								<td>
									<select id="difftrace-diff-layout" name="diff_layout">
										<?php foreach ( $layout_labels as $key => $label ) : ?>
											<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $all_settings['diff_layout'], $key ); ?>>
												<?php echo esc_html( $label ); ?>
											</option>
										<?php endforeach; ?>
									</select>
									<p class="description">
										<?php esc_html_e( 'Sets the default layout for inline diffs, full comparison pages, and restore previews. You can also switch between unified and split views directly on any diff.', 'difftrace' ); ?>
									</p>
								</td>
							</tr>

							<tr>
								<th scope="row"><?php esc_html_e( 'Syntax Highlighting', 'difftrace' ); ?></th>
								<td>
									<label for="difftrace-syntax-highlight">
										<input
											type="checkbox"
											id="difftrace-syntax-highlight"
											name="syntax_highlight"
											value="1"
											<?php checked( ! empty( $all_settings['syntax_highlight'] ) ); ?>
										/>
										<?php esc_html_e( 'Enable CodeMirror syntax highlighting in diff and single-file views', 'difftrace' ); ?>
									</label>
									<p class="description">
										<?php esc_html_e( 'Uses WordPress built-in CodeMirror to colorize PHP, CSS, JavaScript, HTML, and JSON code. Disabled by default to keep diff colors minimal and lightweight.', 'difftrace' ); ?>
									</p>
								</td>
							</tr>
						</tbody>
					</table>

					<?php submit_button( __( 'Save Settings', 'difftrace' ) ); ?>
				</form>

				<div class="difftrace-scope-box">
					<h3><?php esc_html_e( 'Monitoring Scope & Exclusions', 'difftrace' ); ?></h3>
					<ul>
						<li><?php esc_html_e( 'Only theme files stored on the server are monitored and restorable.', 'difftrace' ); ?></li>
						<li><?php esc_html_e( 'Block theme Site Editor edits saved in the WordPress database (templates, template parts, Global Styles) are outside the scope of DiffTrace.', 'difftrace' ); ?></li>
						<li><?php esc_html_e( 'Symbolic links, paths outside theme directories, temporary restore files (.difftrace-tmp-*), and .git / .svn / .hg / node_modules / .DS_Store / Thumbs.db / desktop.ini are automatically excluded.', 'difftrace' ); ?></li>
					</ul>
				</div>
			</section>

			<section class="difftrace-panel">
				<h2><?php esc_html_e( 'History Cleanup & Data Management', 'difftrace' ); ?></h2>

				<div class="difftrace-cleanup-block">
					<h3><?php esc_html_e( 'Run Retention Cleanup Now', 'difftrace' ); ?></h3>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: Configured retention period in days. */
								__( 'Immediately removes revisions older than %d day(s), unreferenced snapshots, and old scan logs. The latest active baseline for each file is preserved, and theme files on the server are never modified.', 'difftrace' ),
								(int) $all_settings['retention_days']
							)
						);
						?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="difftrace_run_cleanup" />
						<?php wp_nonce_field( 'difftrace_run_cleanup', 'difftrace_nonce' ); ?>
						<p>
							<button type="submit" class="button">
								<?php esc_html_e( 'Run Cleanup Now', 'difftrace' ); ?>
							</button>
						</p>
					</form>
				</div>

				<div class="difftrace-delete-confirm difftrace-purge-box">
					<h3><?php esc_html_e( 'Delete All Past History (Keep Latest Baselines Only)', 'difftrace' ); ?></h3>
					<p>
						<?php esc_html_e( 'Permanently deletes all older change revisions, unreferenced snapshots, and old scan logs from the database while keeping only the latest baseline revision for each file. Theme files on the server will NOT be modified. This action cannot be undone.', 'difftrace' ); ?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="difftrace_purge_history" />
						<?php wp_nonce_field( 'difftrace_purge_history', 'difftrace_nonce' ); ?>
						<p>
							<label for="difftrace-confirm-purge-history">
								<input type="checkbox" id="difftrace-confirm-purge-history" name="confirm_purge_history" value="1" />
								<strong><?php esc_html_e( 'I understand that all past change history will be permanently deleted from the database (theme files will remain untouched).', 'difftrace' ); ?></strong>
							</label>
						</p>
						<p>
							<button type="submit" id="difftrace-purge-history-btn" class="button difftrace-button-danger" disabled="disabled">
								<?php esc_html_e( 'Delete All Past History', 'difftrace' ); ?>
							</button>
						</p>
					</form>
				</div>
			</section>
		</div>
		<?php
	}

	/**
	 * Stores a short-lived admin flash notice scoped to the current user.
	 *
	 * @param string $type    'success', 'error', 'warning', or 'info'.
	 * @param string $message Notice text.
	 */
	private function set_flash_notice( string $type, string $message ): void {
		$allowed = array( 'success', 'error', 'warning', 'info' );
		$type    = in_array( $type, $allowed, true ) ? $type : 'info';

		set_transient(
			'difftrace_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			self::NOTICE_TTL
		);
	}

	/**
	 * Displays and clears the current user's flash notice if present.
	 */
	private function render_flash_notice(): void {
		$key    = 'difftrace_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}

		delete_transient( $key );

		$type = in_array( $notice['type'] ?? '', array( 'success', 'error', 'warning', 'info' ), true )
			? (string) $notice['type']
			: 'info';
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?> is-dismissible">
			<p><?php echo esc_html( (string) $notice['message'] ); ?></p>
		</div>
		<?php
	}

	/**
	 * Returns human-readable label for scan status values.
	 *
	 * @param string $status Scan status key.
	 * @return string
	 */
	private function get_scan_status_label( string $status ): string {
		return match ( $status ) {
			Repository::SCAN_STATUS_RUNNING               => __( 'Running', 'difftrace' ),
			Repository::SCAN_STATUS_COMPLETED             => __( 'Completed', 'difftrace' ),
			Repository::SCAN_STATUS_COMPLETED_WITH_ERRORS => __( 'Completed with read errors', 'difftrace' ),
			Repository::SCAN_STATUS_FAILED                => __( 'Failed', 'difftrace' ),
			default                                       => $status,
		};
	}
}
