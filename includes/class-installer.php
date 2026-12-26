<?php
/**
 * Handles plugin activation, deactivation, database schema installation, and cron scheduling.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

namespace DiffTrace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Installs and upgrades DiffTrace database tables and scheduled events.
 */
final class Installer {

	public const DB_VERSION_OPTION            = 'difftrace_db_version';
	public const SCAN_LOCK_OPTION             = 'difftrace_scan_lock';
	public const SCAN_QUEUE_OPTION            = 'difftrace_scan_queue';
	public const BASELINED_THEMES_OPTION      = 'difftrace_baselined_themes';
	public const LINE_STATS_BACKFILLED_OPTION = 'difftrace_line_stats_backfilled';
	public const PENDING_UPDATE_THEMES_OPTION = 'difftrace_pending_update_themes';

	public const CRON_SCAN_HOOK          = 'difftrace_scheduled_scan';
	public const CRON_SCAN_CONTINUE_HOOK = 'difftrace_continue_scan';
	public const CRON_PRUNE_HOOK         = 'difftrace_daily_prune';
	public const CRON_THEME_UPDATE_HOOK  = 'difftrace_theme_update_scan';

	public const MIN_PHP_VERSION = '8.3';
	public const MIN_WP_VERSION  = '7.1';

	/**
	 * Returns the revisions table name.
	 *
	 * @return string
	 */
	public static function get_revisions_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'difftrace_revisions';
	}

	/**
	 * Returns the snapshots table name.
	 *
	 * @return string
	 */
	public static function get_snapshots_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'difftrace_snapshots';
	}

	/**
	 * Returns the scans table name.
	 *
	 * @return string
	 */
	public static function get_scans_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'difftrace_scans';
	}

	/**
	 * Runs on plugin activation.
	 */
	public static function activate(): void {
		global $wp_version;

		$php_ok = function_exists( 'is_php_version_compatible' )
			? is_php_version_compatible( self::MIN_PHP_VERSION )
			: version_compare( PHP_VERSION, self::MIN_PHP_VERSION, '>=' );

		if ( ! $php_ok ) {
			deactivate_plugins( DIFFTRACE_BASENAME );
			wp_die(
				esc_html(
					sprintf(
						/* translators: 1: Required PHP version, 2: Current PHP version. */
						__( 'DiffTrace requires PHP %1$s or higher. Your server is running PHP %2$s.', 'difftrace' ),
						self::MIN_PHP_VERSION,
						PHP_VERSION
					)
				),
				esc_html__( 'Plugin Activation Error', 'difftrace' ),
				array( 'back_link' => true )
			);
		}

		$current_wp = function_exists( 'wp_get_wp_version' )
			? wp_get_wp_version()
			: ( isset( $wp_version ) ? (string) $wp_version : '' );

		$wp_ok = function_exists( 'is_wp_version_compatible' )
			? is_wp_version_compatible( self::MIN_WP_VERSION )
			: ( '' === $current_wp || version_compare( (string) preg_replace( '/-.*$/', '', $current_wp ), self::MIN_WP_VERSION, '>=' ) );

		if ( ! $wp_ok ) {
			deactivate_plugins( DIFFTRACE_BASENAME );
			wp_die(
				esc_html(
					sprintf(
						/* translators: 1: Required WordPress version, 2: Current WordPress version. */
						__( 'DiffTrace requires WordPress %1$s or higher. Your site is running WordPress %2$s.', 'difftrace' ),
						self::MIN_WP_VERSION,
						$current_wp
					)
				),
				esc_html__( 'Plugin Activation Error', 'difftrace' ),
				array( 'back_link' => true )
			);
		}

		add_filter( 'cron_schedules', array( self::class, 'register_cron_schedules' ) );

		self::create_tables();

		$settings = new Settings();
		if ( false === get_option( Settings::OPTION_KEY, false ) ) {
			add_option( Settings::OPTION_KEY, $settings->get_defaults() );
		}

		$scan_interval = (string) $settings->get( 'scan_interval', Settings::DEFAULT_SCAN_INTERVAL );
		self::reschedule_scan_event( $scan_interval );
		self::ensure_prune_event();
	}

	/**
	 * Runs on plugin deactivation.
	 *
	 * Pauses scheduled events and clears runtime lock/queue while keeping history data intact.
	 */
	public static function deactivate(): void {
		wp_unschedule_hook( self::CRON_SCAN_HOOK );
		wp_unschedule_hook( self::CRON_SCAN_CONTINUE_HOOK );
		wp_unschedule_hook( self::CRON_PRUNE_HOOK );
		wp_unschedule_hook( self::CRON_THEME_UPDATE_HOOK );

		delete_option( self::SCAN_LOCK_OPTION );
		delete_option( self::SCAN_QUEUE_OPTION );
		delete_option( self::PENDING_UPDATE_THEMES_OPTION );
	}

	/**
	 * Upgrades database schema if the stored DB version is outdated.
	 */
	public static function maybe_upgrade(): void {
		$installed_version = (string) get_option( self::DB_VERSION_OPTION, '' );
		if ( version_compare( $installed_version, DIFFTRACE_DB_VERSION, '<' ) ) {
			if ( '' !== $installed_version && version_compare( $installed_version, '1.1.0', '<' ) ) {
				delete_option( self::LINE_STATS_BACKFILLED_OPTION );
			}
			self::create_tables();
		}
	}

	/**
	 * Creates or updates custom database tables using dbDelta().
	 */
	public static function create_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$revisions_table = self::get_revisions_table();
		$snapshots_table = self::get_snapshots_table();
		$scans_table     = self::get_scans_table();

		$sql_revisions = "CREATE TABLE {$revisions_table} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	theme_slug varchar(191) NOT NULL,
	relative_path varchar(1000) NOT NULL,
	path_hash char(64) NOT NULL,
	event_type varchar(20) NOT NULL,
	source varchar(20) NOT NULL,
	storage_status varchar(30) NOT NULL DEFAULT 'stored',
	snapshot_id bigint(20) unsigned DEFAULT NULL,
	content_hash char(64) DEFAULT NULL,
	content_size bigint(20) unsigned DEFAULT NULL,
	lines_added int(10) unsigned DEFAULT NULL,
	lines_removed int(10) unsigned DEFAULT NULL,
	lines_changed int(10) unsigned DEFAULT NULL,
	is_binary tinyint(1) unsigned NOT NULL DEFAULT 0,
	restored_from_id bigint(20) unsigned DEFAULT NULL,
	status_note text DEFAULT NULL,
	scan_id bigint(20) unsigned DEFAULT NULL,
	user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	created_at_utc datetime NOT NULL,
	PRIMARY KEY  (id),
	KEY theme_path_id (theme_slug, path_hash, id),
	KEY created_at_utc (created_at_utc),
	KEY lines_changed_id (lines_changed, id),
	KEY event_source (event_type, source),
	KEY snapshot_id (snapshot_id),
	KEY scan_id (scan_id)
) {$charset_collate};";

		$sql_snapshots = "CREATE TABLE {$snapshots_table} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	content_hash char(64) NOT NULL,
	compression varchar(16) NOT NULL DEFAULT 'gzip',
	original_size bigint(20) unsigned NOT NULL DEFAULT 0,
	stored_size bigint(20) unsigned NOT NULL DEFAULT 0,
	content_blob longblob NOT NULL,
	created_at_utc datetime NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY content_hash (content_hash),
	KEY created_at_utc (created_at_utc)
) {$charset_collate};";

		$sql_scans = "CREATE TABLE {$scans_table} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	trigger_type varchar(20) NOT NULL,
	status varchar(30) NOT NULL,
	target_themes text NOT NULL,
	total_files int(10) unsigned NOT NULL DEFAULT 0,
	processed_files int(10) unsigned NOT NULL DEFAULT 0,
	baseline_count int(10) unsigned NOT NULL DEFAULT 0,
	added_count int(10) unsigned NOT NULL DEFAULT 0,
	modified_count int(10) unsigned NOT NULL DEFAULT 0,
	deleted_count int(10) unsigned NOT NULL DEFAULT 0,
	error_count int(10) unsigned NOT NULL DEFAULT 0,
	error_details longtext DEFAULT NULL,
	started_at_utc datetime NOT NULL,
	finished_at_utc datetime DEFAULT NULL,
	user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	KEY status_started (status, started_at_utc),
	KEY started_at_utc (started_at_utc)
) {$charset_collate};";

		dbDelta( $sql_revisions );
		dbDelta( $sql_snapshots );
		dbDelta( $sql_scans );

		update_option( self::DB_VERSION_OPTION, DIFFTRACE_DB_VERSION );
	}

	/**
	 * Registers custom WP-Cron intervals used by DiffTrace.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Existing schedules.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function register_cron_schedules( array $schedules ): array {
		if ( ! isset( $schedules['difftrace_every_6_hours'] ) ) {
			$schedules['difftrace_every_6_hours'] = array(
				'interval' => 6 * HOUR_IN_SECONDS,
				'display'  => did_action( 'init' ) ? __( 'Every 6 hours', 'difftrace' ) : 'Every 6 hours',
			);
		}

		return $schedules;
	}

	/**
	 * Reschedules or disables the recurring theme scan event.
	 *
	 * @param string $interval Scan interval key.
	 */
	public static function reschedule_scan_event( string $interval ): void {
		wp_unschedule_hook( self::CRON_SCAN_HOOK );

		if ( 'disabled' === $interval || ! in_array( $interval, Settings::ALLOWED_SCAN_INTERVALS, true ) ) {
			return;
		}

		$schedules      = wp_get_schedules();
		$offset_seconds = isset( $schedules[ $interval ]['interval'] )
			? (int) $schedules[ $interval ]['interval']
			: HOUR_IN_SECONDS;

		wp_schedule_event( time() + $offset_seconds, $interval, self::CRON_SCAN_HOOK );
	}

	/**
	 * Ensures the daily retention pruning event is scheduled.
	 */
	public static function ensure_prune_event(): void {
		if ( false === wp_next_scheduled( self::CRON_PRUNE_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CRON_PRUNE_HOOK );
		}
	}
}
