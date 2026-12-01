<?php
/**
 * Plugin Name:       WebP Migrator
 * Description:       Converts Media Library images to WebP in place, rewrites every reference in the database, clears caches, verifies the result and keeps the originals in a restorable Trash.
 * Version:           1.2.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       webp-migrator
 * Domain Path:       /languages
 *
 * @package WebPMigrator
 */

defined( 'ABSPATH' ) || exit;

define( 'WPMIG_VERSION', '1.2.0' );
define( 'WPMIG_DB_VERSION', '4' );
define( 'WPMIG_MIN_PHP', '7.4' );
define( 'WPMIG_MIN_WP', '6.4' );
define( 'WPMIG_FILE', __FILE__ );
define( 'WPMIG_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPMIG_URL', plugin_dir_url( __FILE__ ) );

if ( version_compare( PHP_VERSION, WPMIG_MIN_PHP, '<' ) ) {
	add_action( 'admin_notices', 'wpmig_php_version_notice' );
	return;
}

/**
 * Shows a notice when the PHP version is too old.
 */
function wpmig_php_version_notice() {
	echo '<div class="notice notice-error"><p>';
	echo esc_html(
		sprintf(
			/* translators: %s: minimum PHP version. */
			__( 'WebP Migrator requires PHP %s or newer.', 'webp-migrator' ),
			WPMIG_MIN_PHP
		)
	);
	echo '</p></div>';
}

require_once WPMIG_DIR . 'includes/class-autoloader.php';
\WebPMigrator\Autoloader::register();

register_activation_hook( __FILE__, array( '\WebPMigrator\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\WebPMigrator\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( '\WebPMigrator\Plugin', 'instance' ) );
