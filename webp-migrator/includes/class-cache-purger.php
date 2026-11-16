<?php
/**
 * Clears page builder and cache plugin caches.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Every third-party call is guarded and wrapped so a failure never stops the run.
 */
final class Cache_Purger {

	/**
	 * Clears everything that is active.
	 *
	 * @return array<int,array{label:string,status:string}> status: done|failed.
	 */
	public static function purge_all(): array {
		$results = array();
		foreach ( self::handlers() as $label => $handler ) {
			try {
				$ran = (bool) call_user_func( $handler );
				if ( $ran ) {
					$results[] = array(
						'label'  => $label,
						'status' => 'done',
					);
				}
			} catch ( \Throwable $e ) {
				$results[] = array(
					'label'  => $label,
					'status' => 'failed',
				);
				Logger::warning(
					'cache_failed',
					/* translators: 1: cache name, 2: error. */
					sprintf( __( 'Clearing %1$s failed: %2$s', 'webp-migrator' ), $label, Logger::strip_paths( $e->getMessage() ) )
				);
			}
		}
		/**
		 * Fires after WebP Migrator cleared caches, so other code can purge its own.
		 */
		do_action( 'wpmig_caches_cleared' );
		return $results;
	}

	/**
	 * Handlers: each returns true when it applied.
	 *
	 * @return array<string,callable>
	 */
	private static function handlers(): array {
		return array(
			'Elementor'        => array( __CLASS__, 'elementor' ),
			'Divi'             => array( __CLASS__, 'divi' ),
			'Beaver Builder'   => array( __CLASS__, 'beaver' ),
			'WP Rocket'        => array( __CLASS__, 'wp_rocket' ),
			'LiteSpeed Cache'  => array( __CLASS__, 'litespeed' ),
			'W3 Total Cache'   => array( __CLASS__, 'w3tc' ),
			'WP Super Cache'   => array( __CLASS__, 'wp_super_cache' ),
			'WP Fastest Cache' => array( __CLASS__, 'wp_fastest_cache' ),
			'Autoptimize'      => array( __CLASS__, 'autoptimize' ),
			'SiteGround'       => array( __CLASS__, 'siteground' ),
			'Object cache'     => array( __CLASS__, 'object_cache' ),
		);
	}

	/**
	 * Elementor: generated CSS files, inline CSS meta and element cache.
	 */
	public static function elementor(): bool {
		if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance ) ) {
			return false;
		}
		$plugin = \Elementor\Plugin::$instance;
		if ( isset( $plugin->files_manager ) && method_exists( $plugin->files_manager, 'clear_cache' ) ) {
			$plugin->files_manager->clear_cache();
		}
		// Belt and braces for versions that keep element caches in post meta.
		delete_post_meta_by_key( '_elementor_element_cache' );
		delete_post_meta_by_key( '_elementor_css' );
		return true;
	}

	/**
	 * Divi static resources.
	 */
	public static function divi(): bool {
		if ( class_exists( '\ET_Core_PageResource' ) && method_exists( '\ET_Core_PageResource', 'remove_static_resources' ) ) {
			\ET_Core_PageResource::remove_static_resources( 'all', 'all' );
			return true;
		}
		if ( function_exists( 'et_core_clear_wp_cache' ) ) {
			et_core_clear_wp_cache();
			return true;
		}
		return false;
	}

	/**
	 * Beaver Builder asset cache.
	 */
	public static function beaver(): bool {
		if ( class_exists( '\FLBuilderModel' ) && method_exists( '\FLBuilderModel', 'delete_asset_cache_for_all_posts' ) ) {
			\FLBuilderModel::delete_asset_cache_for_all_posts();
			return true;
		}
		return false;
	}

	/**
	 * WP Rocket.
	 */
	public static function wp_rocket(): bool {
		$ran = false;
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$ran = true;
		}
		if ( function_exists( 'rocket_clean_minify' ) ) {
			rocket_clean_minify();
			$ran = true;
		}
		return $ran;
	}

	/**
	 * LiteSpeed Cache.
	 */
	public static function litespeed(): bool {
		if ( defined( 'LSCWP_V' ) || class_exists( '\LiteSpeed\Purge' ) ) {
			do_action( 'litespeed_purge_all' );
			return true;
		}
		return false;
	}

	/**
	 * W3 Total Cache.
	 */
	public static function w3tc(): bool {
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			return true;
		}
		return false;
	}

	/**
	 * WP Super Cache.
	 */
	public static function wp_super_cache(): bool {
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
			return true;
		}
		return false;
	}

	/**
	 * WP Fastest Cache.
	 */
	public static function wp_fastest_cache(): bool {
		if ( isset( $GLOBALS['wp_fastest_cache'] ) && is_object( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'deleteCache' ) ) {
			$GLOBALS['wp_fastest_cache']->deleteCache( true );
			return true;
		}
		if ( class_exists( '\WpFastestCache' ) ) {
			do_action( 'wpfc_clear_all_cache' );
			return true;
		}
		return false;
	}

	/**
	 * Autoptimize.
	 */
	public static function autoptimize(): bool {
		if ( class_exists( '\autoptimizeCache' ) && method_exists( '\autoptimizeCache', 'clearall' ) ) {
			\autoptimizeCache::clearall();
			return true;
		}
		return false;
	}

	/**
	 * SiteGround Optimizer.
	 */
	public static function siteground(): bool {
		if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
			sg_cachepress_purge_everything();
			return true;
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
			return true;
		}
		return false;
	}

	/**
	 * Object cache.
	 */
	public static function object_cache(): bool {
		wp_cache_flush();
		return true;
	}

	/**
	 * Steps the plugin cannot do for the user.
	 */
	public static function manual_steps(): array {
		return array(
			__( 'Purge your CDN (for example Cloudflare, BunnyCDN, KeyCDN or your host’s CDN).', 'webp-migrator' ),
			__( 'Purge server-level caches such as Varnish, Nginx FastCGI cache or your host’s page cache.', 'webp-migrator' ),
			__( 'Regenerate CSS in any page builder or theme option panel not listed above.', 'webp-migrator' ),
			__( 'Clear caches of other optimization or caching plugins not listed above.', 'webp-migrator' ),
		);
	}
}
