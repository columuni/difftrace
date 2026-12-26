=== DiffTrace ===
Contributors: tbd
Tags: theme, diff, history, backup, security
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Track WordPress theme file changes, inspect diffs with WordPress core tools, and safely restore previous versions from the admin dashboard.

== Description ==

DiffTrace helps WordPress administrators detect changes to theme files, compare revisions side by side, and safely restore previous states when needed.

**Key Features:**

* **Triple Change Detection:** Records before-and-after changes made through the WordPress Theme File Editor, automatically scans monitored themes right after automatic or manual WordPress theme updates (`Theme Update`), and detects external changes (such as FTP or SSH edits) via manual and scheduled scans.
* **Works Without Theme Editor:** Even when `DISALLOW_FILE_EDIT` is enabled, scan-based detection and restoration continue to work normally.
* **Database-Backed Storage & Visibility:** Stores revision metadata and compressed file snapshots in dedicated database tables rather than writing history files under `/wp-content/`, with estimated database and snapshot storage visibility on the Settings screen.
* **Filtering, Sorting & Diff Stats:** Filter history by theme, change type, source (including `Theme Update`), custom date range or quick ranges (Today / Last 7 days / Last 30 days), and file path; view per-revision `+added / -removed` line counts; and sort by date, change size, or file size.
* **Native WordPress Diffs:** Uses WordPress core diff classes (`Text_Diff` and `WP_Text_Diff_Renderer_Table`) for lightweight, accessible, and properly escaped diffs with real line numbers, preserved code indentation, unified (default) and split view switching, ±3-line context collapsing with a full-file toggle, and optional WordPress built-in CodeMirror syntax highlighting (off by default).
* **Safe Restoration & Cleanup:** Automatically saves the current file state before restoring, requires confirmation of the exact action (create, overwrite, or delete), writes via temporary files for safer replacement, and lets administrators safely delete individual/selected past revisions or run manual cleanup/history reset without modifying theme files on disk (each file's latest baseline is always protected).

**Requirements:**

* WordPress 7.1 or higher (tested up to 7.2)
* PHP 8.3 or higher
* MySQL 8.4 or higher (or MariaDB 10.11 or higher)

**Scope Note:**

DiffTrace monitors and restores theme files stored on the server only. Database-stored customizations made in the block theme Site Editor (such as templates, template parts, and Global Styles), plugins, and WordPress core files are not monitored.

== Installation ==

1. Upload the `difftrace` folder to the `/wp-content/plugins/` directory, or install the plugin through the WordPress Plugins screen.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Go to **Tools > DiffTrace** to run your initial baseline scan and configure monitored themes, scan intervals, and retention settings.

== Frequently Asked Questions ==

= Where are snapshots stored? =

All revision metadata and compressed snapshots are stored in dedicated custom database tables created by the plugin. DiffTrace does not write snapshot files into `/wp-content/`.

= Does DiffTrace monitor Site Editor changes in block themes? =

No. DiffTrace monitors server-side theme files only. Customizations saved in the WordPress database through the Site Editor are outside the scope of this plugin.

= Does DiffTrace work if the Theme File Editor is disabled? =

Yes. If `DISALLOW_FILE_EDIT` or similar security settings disable the Theme File Editor, DiffTrace automatically detects this and continues tracking changes through manual and scheduled scans.

= What happens when I deactivate or delete the plugin? =

Deactivating the plugin pauses scheduled scans while keeping your history intact. Deleting the plugin from the WordPress Plugins screen removes all custom database tables, settings, and scheduled tasks created by DiffTrace.

== Changelog ==

= 0.2.0 =
* Added estimated database and snapshot storage size reporting on the Settings & Scan screen.
* Added quick date range filters (Today, Last 7 days, Last 30 days) and sorting by date, changed line count, and file size.
* Added per-revision line change stats (`+added / -removed` badges) with automatic one-time historical backfill on DB upgrade (`1.1.0`).
* Added automatic WordPress theme update tracking (`upgrader_process_complete`) recorded under the dedicated `Theme Update` source.
* Added safe manual history deletion (single row, bulk checkbox selection, immediate retention cleanup, and confirmed past-history purge keeping latest baselines only) without touching theme files on disk.

= 0.1.0 =
* Initial MVP release.

== Upgrade Notice ==

= 0.2.0 =
Adds storage size visibility, quick date filters, sorting with line-change badges, theme update tracking, and safe manual history deletion/cleanup.
