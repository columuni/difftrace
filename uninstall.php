<?php
/**
 * Fired when the plugin is deleted from the WordPress Plugins screen.
 *
 * Removes all custom database tables, options, and scheduled events created by DiffTrace.
 *
 * @package DiffTrace
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Deletes DiffTrace tables, options, and cron hooks for the current site.
 */
$difftrace_cleanup_site = static function (): void {
	global $wpdb;

	$tables = array(
		$wpdb->prefix . 'difftrace_revisions',
		$wpdb->prefix . 'difftrace_snapshots',
		$wpdb->prefix . 'difftrace_scans',
	);

	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Controlled plugin table name during uninstall.
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}

	$options = array(
		'difftrace_settings',
		'difftrace_db_version',
		'difftrace_scan_lock',
		'difftrace_scan_queue',
		'difftrace_baselined_themes',
		'difftrace_line_stats_backfilled',
		'difftrace_pending_update_themes',
	);

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	$cron_hooks = array(
		'difftrace_scheduled_scan',
		'difftrace_continue_scan',
		'difftrace_daily_prune',
		'difftrace_theme_update_scan',
	);

	foreach ( $cron_hooks as $hook ) {
		wp_unschedule_hook( $hook );
	}
};

if ( is_multisite() ) {
	$difftrace_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $difftrace_site_ids as $difftrace_site_id ) {
		switch_to_blog( (int) $difftrace_site_id );
		$difftrace_cleanup_site();
		restore_current_blog();
	}
} else {
	$difftrace_cleanup_site();
}
