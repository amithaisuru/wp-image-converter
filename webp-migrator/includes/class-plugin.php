<?php
/**
 * Plugin bootstrap.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Wires hooks.
 */
final class Plugin {

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Singleton.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'on_init' ) );
		add_filter( 'cron_schedules', array( Runner::class, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- one minute is intended while a run is active.
		add_action( Runner::CRON_HOOK, array( Runner::class, 'cron_tick' ) );
		add_action( Installer::DAILY_HOOK, array( Trash::class, 'purge_expired' ) );
		add_action( 'rest_api_init', array( REST_Controller::class, 'register' ) );
		add_action( 'rest_api_init', array( Offload_Controller::class, 'register' ) );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'on_settings_updated' ) );
		add_action( 'switch_blog', array( Path_Guard::class, 'reset' ) );
		add_action( 'switch_blog', array( Settings::class, 'flush_cache' ) );

		Redirects::init();
		Upload_Converter::init();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'webp-migrator', CLI::class );
		}
		if ( is_admin() ) {
			Admin\Admin::init();
			Admin\Media_Integration::init();
		}
	}

	/**
	 * Init: translations and lazy per-site install.
	 */
	public function on_init(): void {
		load_plugin_textdomain( 'webp-migrator', false, dirname( plugin_basename( WPMIG_FILE ) ) . '/languages' );
		Installer::maybe_install();
	}

	/**
	 * Settings changed.
	 */
	public function on_settings_updated(): void {
		Settings::flush_cache();
		Redirects::sync_htaccess();
	}
}
