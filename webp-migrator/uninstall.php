<?php
/**
 * Uninstall: removes data only when the user opted in.
 * Converted images and updated references are never reverted.
 *
 * @package WebPMigrator
 */

defined( 'ABSPATH' ) || exit;
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'WPMIG_DIR' ) ) {
	define( 'WPMIG_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'WPMIG_FILE' ) ) {
	define( 'WPMIG_FILE', WPMIG_DIR . 'webp-migrator.php' );
}

require_once WPMIG_DIR . 'includes/class-autoloader.php';
\WebPMigrator\Autoloader::register();

/**
 * Cleans one site.
 */
function wpmig_uninstall_site() {
	global $wpdb;
	$settings = get_option( 'wpmig_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();

	wp_clear_scheduled_hook( 'wpmig_process' );
	wp_clear_scheduled_hook( 'wpmig_daily' );
	\WebPMigrator\Redirects::remove_htaccess_rules();

	if ( ! empty( $settings['delete_trash_on_uninstall'] ) ) {
		\WebPMigrator\Path_Guard::reset();
		\WebPMigrator\Path_Guard::remove_trash_root();
	}

	if ( ! empty( $settings['delete_data_on_uninstall'] ) ) {
		foreach ( \WebPMigrator\Installer::table_keys() as $key ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wpmig_' . $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		foreach ( array( 'wpmig_settings', 'wpmig_db_version', 'wpmig_lock', 'wpmig_trash_dir', 'wpmig_usage_scan' ) as $option ) {
			delete_option( $option );
		}
		delete_transient( 'wpmig_packet_check' );
		$role = get_role( 'administrator' );
		if ( $role ) {
			$role->remove_cap( 'wpmig_manage' );
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
		switch_to_blog( (int) $site_id );
		wpmig_uninstall_site();
		restore_current_blog();
	}
} else {
	wpmig_uninstall_site();
}
