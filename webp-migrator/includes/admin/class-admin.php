<?php
/**
 * Admin menu, assets and notices.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator\Admin;

use WebPMigrator\Installer;
use WebPMigrator\Repository;
use WebPMigrator\Settings;
use WebPMigrator\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Admin bootstrap.
 */
final class Admin {

	const SLUG = 'wpmig';

	/**
	 * Page hook suffixes keyed by page key.
	 *
	 * @var array<string,string>
	 */
	private static $hooks = array();

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_init', array( Settings_Page::class, 'register' ) );
		add_filter( 'option_page_capability_' . Settings_Page::GROUP, array( __CLASS__, 'settings_capability' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WPMIG_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'after_plugin_row_' . plugin_basename( WPMIG_FILE ), array( __CLASS__, 'plugin_row_notice' ), 10, 2 );
		Actions::init();
	}

	/**
	 * Capability for saving settings through options.php.
	 */
	public static function settings_capability(): string {
		return Installer::CAPABILITY;
	}

	/**
	 * Menu icon (own SVG).
	 */
	private static function icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M2 3h11v2H4v9l3.5-4 2.5 3 1.5-2 2.5 3H4v1h12v-5h2v7H2zm4.5 3.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3zM15 1h2v4h2l-3 3.5L13 5h2z"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Registers the top-level menu (directly below Media) and subpages.
	 */
	public static function menu(): void {
		$cap = Installer::CAPABILITY;

		self::$hooks['dashboard'] = (string) add_menu_page(
			__( 'WebP Migrator', 'webp-migrator' ),
			__( 'WebP Migrator', 'webp-migrator' ),
			$cap,
			self::SLUG,
			array( Pages::class, 'dashboard' ),
			self::icon(),
			10.5
		);
		$pages = array(
			'dashboard' => array( self::SLUG, __( 'Dashboard', 'webp-migrator' ), array( Pages::class, 'dashboard' ) ),
			'migration' => array( self::SLUG . '-migration', __( 'Migration', 'webp-migrator' ), array( Pages::class, 'migration' ) ),
			'images'    => array( self::SLUG . '-images', __( 'Images', 'webp-migrator' ), array( Pages::class, 'images' ) ),
			'usage'     => array( self::SLUG . '-usage', __( 'Media usage', 'webp-migrator' ), array( Pages::class, 'usage' ) ),
			'reports'   => array( self::SLUG . '-reports', __( 'Reports', 'webp-migrator' ), array( Pages::class, 'reports' ) ),
			'trash'     => array( self::SLUG . '-trash', __( 'Trash', 'webp-migrator' ), array( Pages::class, 'trash' ) ),
			'settings'  => array( self::SLUG . '-settings', __( 'Settings', 'webp-migrator' ), array( Pages::class, 'settings' ) ),
			'logs'      => array( self::SLUG . '-logs', __( 'Logs', 'webp-migrator' ), array( Pages::class, 'logs' ) ),
		);
		foreach ( $pages as $key => $page ) {
			$hook = add_submenu_page( self::SLUG, $page[1] . ' ‹ ' . __( 'WebP Migrator', 'webp-migrator' ), $page[1], $cap, $page[0], $page[2] );
			if ( $hook ) {
				self::$hooks[ $key ] = (string) $hook;
			}
		}
		if ( isset( self::$hooks['images'] ) ) {
			add_action( 'load-' . self::$hooks['images'], array( Actions::class, 'load_images' ) );
		}
		if ( isset( self::$hooks['usage'] ) ) {
			add_action( 'load-' . self::$hooks['usage'], array( Actions::class, 'load_usage' ) );
		}
		if ( isset( self::$hooks['reports'] ) ) {
			add_action( 'load-' . self::$hooks['reports'], array( Actions::class, 'load_reports' ) );
		}
	}

	/**
	 * URL of a plugin page.
	 *
	 * @param string $page Page key (dashboard, migration, …).
	 * @param array  $args Query args.
	 */
	public static function url( string $page, array $args = array() ): string {
		$slug = 'dashboard' === $page ? self::SLUG : self::SLUG . '-' . $page;
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Whether the current screen is a plugin page.
	 */
	private static function on_plugin_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && in_array( $screen->id, self::$hooks, true );
	}

	/**
	 * Asset version: plugin version plus the file's modification time, so a changed file
	 * always gets a new URL and no browser or cache keeps serving the old one.
	 *
	 * @param string $file File name in assets/.
	 */
	private static function asset_version( string $file ): string {
		$mtime = @filemtime( WPMIG_DIR . 'assets/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file just keeps the plugin version.
		return WPMIG_VERSION . ( $mtime ? '.' . $mtime : '' );
	}

	/**
	 * Enqueues assets on plugin pages only.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ): void {
		if ( ! in_array( $hook, self::$hooks, true ) ) {
			return;
		}
		wp_enqueue_style( 'wpmig-admin', WPMIG_URL . 'assets/admin.css', array(), self::asset_version( 'admin.css' ) );
		wp_enqueue_script( 'wpmig-admin', WPMIG_URL . 'assets/admin.js', array(), self::asset_version( 'admin.js' ), true );
		wp_localize_script(
			'wpmig-admin',
			'wpmigAdmin',
			array(
				'restUrl' => esc_url_raw( rest_url( 'wpmig/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'done'      => __( 'Done', 'webp-migrator' ),
					'current'   => __( 'In progress', 'webp-migrator' ),
					'pending'   => __( 'Not started', 'webp-migrator' ),
					'offline'   => __( 'Could not reach the server. Retrying…', 'webp-migrator' ),
					'confirm'   => __( 'Are you sure?', 'webp-migrator' ),
				),
			)
		);
	}

	/**
	 * Stores a one-time notice for the current user.
	 *
	 * @param string $type    success|error|warning|info.
	 * @param string $message Message (plain text).
	 */
	public static function flash( string $type, string $message ): void {
		set_transient( 'wpmig_notice_' . get_current_user_id(), array( $type, $message ), 120 );
	}

	/**
	 * Admin notices.
	 */
	public static function notices(): void {
		if ( ! current_user_can( Installer::CAPABILITY ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$ours   = self::on_plugin_screen();

		if ( $ours ) {
			$key    = 'wpmig_notice_' . get_current_user_id();
			$notice = get_transient( $key );
			if ( is_array( $notice ) && 2 === count( $notice ) ) {
				delete_transient( $key );
				$type = in_array( $notice[0], array( 'success', 'error', 'warning', 'info' ), true ) ? $notice[0] : 'info';
				printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( (string) $notice[1] ) );
			}
		}

		if ( $ours || ( $screen && 'dashboard' === $screen->id ) ) {
			$soon = Trash::upcoming_purges( 3 );
			if ( $soon ) {
				$files = array_sum( wp_list_pluck( $soon, 'files' ) );
				$first = min( wp_list_pluck( $soon, 'purge' ) );
				printf(
					'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
					esc_html(
						sprintf(
							/* translators: 1: number of files, 2: date. */
							_n( 'WebP Migrator will permanently delete %1$d file from its plugin Trash on %2$s.', 'WebP Migrator will permanently delete %1$d files from its plugin Trash on %2$s.', $files, 'webp-migrator' ),
							$files,
							wp_date( get_option( 'date_format' ), (int) $first )
						)
					),
					esc_url( self::url( 'trash' ) ),
					esc_html__( 'Review the Trash', 'webp-migrator' )
				);
			}
		}
	}

	/**
	 * Plugin action links.
	 *
	 * @param array $links Links.
	 */
	public static function action_links( $links ) {
		if ( current_user_can( Installer::CAPABILITY ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::url( 'dashboard' ) ) . '">' . esc_html__( 'Dashboard', 'webp-migrator' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * Warning row on the Plugins screen: redirects stop when the plugin is deactivated.
	 *
	 * @param string $file Plugin file.
	 * @param array  $data Plugin data.
	 */
	public static function plugin_row_notice( $file, $data ): void {
		global $wpdb, $wp_list_table;
		unset( $file, $data );
		if ( ! current_user_can( Installer::CAPABILITY ) || ! Settings::get( 'redirects' ) ) {
			return;
		}
		$has = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN ('converted','trashed','purged') AND created_by_plugin = 1", Repository::table( 'files' ) ) );
		if ( ! $has ) {
			return;
		}
		$colspan = ( $wp_list_table && method_exists( $wp_list_table, 'get_column_count' ) ) ? (int) $wp_list_table->get_column_count() : 4;
		printf(
			'<tr class="plugin-update-tr active"><td colspan="%1$d" class="plugin-update colspanchange"><div class="notice inline notice-warning notice-alt"><p>%2$s</p></div></td></tr>',
			(int) $colspan,
			esc_html__( 'WebP Migrator: deactivating stops the 301 redirects from old image URLs to their WebP versions. Any remaining links to old image URLs will return 404.', 'webp-migrator' )
		);
	}
}
