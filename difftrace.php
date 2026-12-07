<?php
/**
 * Plugin Name:       DiffTrace
 * Description:       Track WordPress theme file changes, inspect diffs with WordPress core tools, and safely restore previous versions.
 * Version:           0.1.0
 * Requires at least: 7.1
 * Requires PHP:      8.3
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       difftrace
 * Domain Path:       /languages
 *
 * @package DiffTrace
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DIFFTRACE_VERSION', '0.1.0' );
define( 'DIFFTRACE_DB_VERSION', '1.0.0' );
define( 'DIFFTRACE_FILE', __FILE__ );
define( 'DIFFTRACE_DIR', plugin_dir_path( __FILE__ ) );
define( 'DIFFTRACE_URL', plugin_dir_url( __FILE__ ) );
define( 'DIFFTRACE_BASENAME', plugin_basename( __FILE__ ) );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'DiffTrace\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$parts    = explode( '\\', $relative );
		$class    = array_pop( $parts );

		if ( null === $class || '' === $class ) {
			return;
		}

		$sub_dir = '';
		if ( ! empty( $parts ) ) {
			$normalized_dirs = array_map(
				static fn ( string $part ): string => strtolower( str_replace( '_', '-', $part ) ),
				$parts
			);
			$sub_dir = implode( DIRECTORY_SEPARATOR, $normalized_dirs ) . DIRECTORY_SEPARATOR;
		}

		$file_name = 'class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';
		$file_path = DIFFTRACE_DIR . 'includes' . DIRECTORY_SEPARATOR . $sub_dir . $file_name;

		if ( is_file( $file_path ) ) {
			require_once $file_path;
		}
	}
);

register_activation_hook( DIFFTRACE_FILE, array( \DiffTrace\Installer::class, 'activate' ) );
register_deactivation_hook( DIFFTRACE_FILE, array( \DiffTrace\Installer::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		\DiffTrace\Plugin::instance()->boot();
	}
);
