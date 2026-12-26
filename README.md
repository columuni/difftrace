# DiffTrace

Track WordPress theme file changes, inspect diffs with WordPress core tools, and safely restore previous versions from the admin dashboard.

> **Status:** MVP implemented (under live testing)

## Overview

DiffTrace helps WordPress administrators monitor server-side theme files, review line-by-line differences without external diff libraries, and safely roll back unintended edits.

* **Triple Change Detection:** Automatically records before-and-after revisions when files are saved via the WordPress Theme File Editor, detects automatic/manual WordPress theme updates (`upgrader_process_complete`) under a dedicated `Theme Update` source, and catches external edits (such as FTP or SSH changes) through chunked manual and scheduled WP-Cron scans.
* **Works Without Theme File Editor:** Even when `DISALLOW_FILE_EDIT` is enabled, scan-based change detection, diff viewing, and restoration continue to work normally.
* **Database-Backed Storage & Storage Visibility:** Stores revision metadata, scan logs, and RFC 1952 gzip-compressed snapshots in dedicated custom database tables with SHA-256 deduplication and integrity checks—never writing snapshot files under `/wp-content/`—and reports estimated DB/snapshot storage usage on the Settings screen.
* **Filtering, Sorting & Line Change Stats:** Filter revisions by theme, change type, source (including `Theme Update`), custom dates or quick presets (`Today` / `Last 7 days` / `Last 30 days`), and file path; inspect `+added / -removed` line counts per revision; and sort by date, change size, or file size.
* **Readable WordPress Core Diffs:** Uses WordPress core diff classes (`Text_Diff` and `WP_Text_Diff_Renderer_Table`) with real file line numbers, indentation preservation, unified (default) and split view switching, ±3-line context collapsing with a full-file toggle, and optional WordPress built-in CodeMirror syntax highlighting (off by default).
* **Inline History Overview & Safe Cleanup:** Expand or collapse diffs directly inside the History list (individually or via "Expand all diffs" / "Collapse all diffs"), configure items per page (`10`–`100`, default `20`), and safely delete individual or selected past revisions, run retention cleanup on demand, or clear all past history while preserving every file's latest baseline (theme files on disk are never modified).
* **Safe Restoration:** Automatically records the current state as a `pre_restore` backup before making changes, clearly confirms whether the action will create, overwrite, or delete a file, and uses atomic temporary-file replacement.

## Requirements

Aligned with WordPress official support and recommended hosting standards:

* **WordPress:** 7.1 or higher (tested up to 7.2)
* **PHP:** 8.3 or higher
* **Database:** MySQL 8.4 or higher, or MariaDB 10.11 or higher

## Installation

1. Copy the plugin files into `/wp-content/plugins/difftrace/` (excluding local/development files listed in `.distignore`).
2. Activate **DiffTrace** on the WordPress **Plugins** screen.
3. Open **Tools > DiffTrace** (or click **Settings** on the Plugins list), review monitored themes and settings, and run an initial baseline scan.

## Scope & Limitations

* DiffTrace monitors and restores **server-side theme files only**.
* Database-stored customizations made in the block theme **Site Editor** (templates, template parts, Global Styles), plugins, and WordPress core files are out of scope.
* Symbolic links, paths outside monitored theme directories, temporary restore files (`.difftrace-tmp-*`), and `.git` / `.svn` / `.hg` / `node_modules` / `.DS_Store` / `Thumbs.db` / `desktop.ini` are excluded automatically.

## Documentation

* WordPress.org plugin readme: [`readme.txt`](readme.txt)
* Changelog: [`changelog.txt`](changelog.txt)
* License text: [`license.txt`](license.txt)

## License

GNU General Public License v2.0 or later (**GPL-2.0-or-later**).

See [`license.txt`](license.txt) or <https://www.gnu.org/licenses/gpl-2.0.html> for the full license text.
