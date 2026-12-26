<?php
/**
 * Core plugin bootstrap and service wiring.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates plugin initialization, hook registration, and core services.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Whether boot() has already run.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Plugin settings manager.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Safe theme file inspector.
	 *
	 * @var File_Inspector
	 */
	private File_Inspector $inspector;

	/**
	 * Custom tables repository.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * Chunked theme scanner.
	 *
	 * @var Scanner
	 */
	private Scanner $scanner;

	/**
	 * Theme File Editor change tracker.
	 *
	 * @var Editor_Tracker
	 */
	private Editor_Tracker $editor_tracker;

	/**
	 * Scheduled retention pruner.
	 *
	 * @var Pruner
	 */
	private Pruner $pruner;

	/**
	 * Core diff generation service.
	 *
	 * @var Diff_Service
	 */
	private Diff_Service $diff_service;

	/**
	 * Safe theme file restorer.
	 *
	 * @var Restorer
	 */
	private Restorer $restorer;

	/**
	 * WordPress admin UI controller.
	 *
	 * @var Admin\Admin_Page|null
	 */
	private ?Admin\Admin_Page $admin_page = null;

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->settings       = new Settings();
		$this->inspector      = new File_Inspector();
		$this->repository     = new Repository( $this->inspector );
		$this->scanner        = new Scanner( $this->settings, $this->inspector, $this->repository );
		$this->editor_tracker = new Editor_Tracker( $this->settings, $this->inspector, $this->repository );
		$this->pruner         = new Pruner( $this->settings, $this->repository );
		$this->diff_service   = new Diff_Service( $this->settings, $this->inspector, $this->repository );
		$this->restorer       = new Restorer( $this->settings, $this->inspector, $this->repository );
	}

	/**
	 * Returns the singleton plugin instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Boots the plugin and registers WordPress hooks.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_filter( 'cron_schedules', array( Installer::class, 'register_cron_schedules' ) );
		add_action( 'update_option_' . Settings::OPTION_KEY, array( $this, 'on_settings_updated' ), 10, 2 );

		// WP-Cron hooks for scheduled scans, deferred theme-update scans, and daily retention pruning.
		add_action( Installer::CRON_SCAN_HOOK, array( $this->scanner, 'run_scheduled_scan' ) );
		add_action( Installer::CRON_SCAN_CONTINUE_HOOK, array( $this->scanner, 'continue_scheduled_scan' ) );
		add_action( Installer::CRON_THEME_UPDATE_HOOK, array( $this->scanner, 'run_pending_theme_update_scan' ) );
		add_action( Installer::CRON_PRUNE_HOOK, array( $this->pruner, 'run' ) );

		// Theme update tracking (automatic, manual, or ZIP theme upgrades).
		add_action( 'upgrader_process_complete', array( $this->scanner, 'handle_upgrader_process_complete' ), 10, 2 );

		// Theme File Editor change tracking.
		$this->editor_tracker->register();

		// Admin interface (Tools -> DiffTrace).
		if ( is_admin() ) {
			$this->admin_page = new Admin\Admin_Page(
				$this->settings,
				$this->repository,
				$this->scanner,
				$this->diff_service,
				$this->restorer,
				$this->pruner
			);
			$this->admin_page->register();
		}

		Installer::maybe_upgrade();
		Installer::ensure_prune_event();

		if ( is_admin() ) {
			$this->maybe_backfill_line_stats();
		}
	}

	/**
	 * Runs one bounded backfill pass in wp-admin to populate line change stats for existing revisions after upgrade.
	 */
	private function maybe_backfill_line_stats(): void {
		$state = get_option( Installer::LINE_STATS_BACKFILLED_OPTION, null );
		if ( is_array( $state ) && ! empty( $state['done'] ) ) {
			return;
		}

		$last_id = is_array( $state ) ? max( 0, (int) ( $state['last_id'] ?? 0 ) ) : 0;
		$result  = $this->repository->backfill_missing_line_stats( $last_id, 100, 3.0 );

		update_option(
			Installer::LINE_STATS_BACKFILLED_OPTION,
			array(
				'done'    => ! empty( $result['done'] ),
				'last_id' => (int) $result['last_id'],
			),
			false
		);
	}

	/**
	 * Loads plugin translation files.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'difftrace',
			false,
			dirname( DIFFTRACE_BASENAME ) . '/languages'
		);
	}

	/**
	 * Keeps WP-Cron scan scheduling in sync when settings are updated.
	 *
	 * @param mixed $old_value Previous option value.
	 * @param mixed $new_value Updated option value.
	 */
	public function on_settings_updated( mixed $old_value, mixed $new_value ): void {
		$old_interval = is_array( $old_value ) && isset( $old_value['scan_interval'] )
			? (string) $old_value['scan_interval']
			: '';
		$new_interval = is_array( $new_value ) && isset( $new_value['scan_interval'] )
			? (string) $new_value['scan_interval']
			: Settings::DEFAULT_SCAN_INTERVAL;

		if ( $old_interval !== $new_interval ) {
			Installer::reschedule_scan_event( $new_interval );
		}
	}

	/**
	 * Returns the settings manager instance.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Returns the file inspector instance.
	 *
	 * @return File_Inspector
	 */
	public function inspector(): File_Inspector {
		return $this->inspector;
	}

	/**
	 * Returns the database repository instance.
	 *
	 * @return Repository
	 */
	public function repository(): Repository {
		return $this->repository;
	}

	/**
	 * Returns the scanner instance.
	 *
	 * @return Scanner
	 */
	public function scanner(): Scanner {
		return $this->scanner;
	}

	/**
	 * Returns the Theme File Editor tracker instance.
	 *
	 * @return Editor_Tracker
	 */
	public function editor_tracker(): Editor_Tracker {
		return $this->editor_tracker;
	}

	/**
	 * Returns the retention pruner instance.
	 *
	 * @return Pruner
	 */
	public function pruner(): Pruner {
		return $this->pruner;
	}

	/**
	 * Returns the diff service instance.
	 *
	 * @return Diff_Service
	 */
	public function diff_service(): Diff_Service {
		return $this->diff_service;
	}

	/**
	 * Returns the restorer service instance.
	 *
	 * @return Restorer
	 */
	public function restorer(): Restorer {
		return $this->restorer;
	}
}
