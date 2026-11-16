<?php
/**
 * Pre-run environment check.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Blockers stop a run from starting; warnings are informational.
 */
final class Environment {

	const OPTIMIZER_PLUGINS = array(
		'webp-express'               => 'WebP Express',
		'ewww-image-optimizer'       => 'EWWW Image Optimizer',
		'imagify'                    => 'Imagify',
		'shortpixel-image-optimiser' => 'ShortPixel',
		'shortpixel-adaptive-images' => 'ShortPixel Adaptive Images',
		'wp-smushit'                 => 'Smush',
		'wp-smush-pro'               => 'Smush Pro',
		'optimole-wp'                => 'Optimole',
		'webp-converter-for-media'   => 'Converter for Media',
		'webp-uploads'               => 'Modern Image Formats',
		'performance-lab'            => 'Performance Lab',
		'robin-image-optimizer'      => 'Robin Image Optimizer',
		'tiny-compress-images'       => 'TinyPNG',
		'resmushit-image-optimizer'  => 'reSmush.it',
		'wp-optimize'                => 'WP-Optimize',
		'litespeed-cache'            => 'LiteSpeed Cache (image optimization)',
	);

	const OFFLOAD_PLUGINS = array(
		'amazon-s3-and-cloudfront'     => 'WP Offload Media',
		'amazon-s3-and-cloudfront-pro' => 'WP Offload Media Pro',
		'wp-stateless'                 => 'WP-Stateless',
		'ilab-media-tools'             => 'Media Cloud',
		'media-cloud'                  => 'Media Cloud',
		'cloudinary-image-management-and-manipulation-in-the-cloud-cdn' => 'Cloudinary',
		'wp2cloud'                     => 'WP2Cloud',
	);

	/**
	 * Runs all checks.
	 *
	 * @return array{blockers:array,warnings:array,info:array}
	 */
	public static function check(): array {
		$blockers = array();
		$warnings = array();
		$info     = array();

		$add = static function ( array &$list, string $id, string $message ) {
			$list[] = array(
				'id'      => $id,
				'message' => $message,
			);
		};

		// Engine.
		$engine = Webp_Encoder::resolve_engine( (string) Settings::get( 'engine' ) );
		if ( '' === $engine ) {
			$add( $blockers, 'no_engine', __( 'Neither Imagick nor GD can write WebP on this server.', 'webp-migrator' ) );
		} elseif ( 'gd' === $engine ) {
			$add( $warnings, 'gd_only', __( 'Only GD is available (or selected): color profiles are not kept and CMYK JPEGs will be skipped.', 'webp-migrator' ) );
		} else {
			$add( $info, 'engine', __( 'Imagick will be used (keeps ICC color profiles, converts CMYK to sRGB).', 'webp-migrator' ) );
		}

		// Uploads and trash.
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || '' === Path_Guard::uploads_base() || ! wp_is_writable( Path_Guard::uploads_base() ) ) {
			$add( $blockers, 'uploads', __( 'The uploads folder is not writable.', 'webp-migrator' ) );
		} else {
			$trash = Path_Guard::ensure_trash_root();
			if ( is_wp_error( $trash ) ) {
				$add( $blockers, 'trash', __( 'The trash folder cannot be created.', 'webp-migrator' ) . ' ' . $trash->get_error_message() );
			}
		}

		// Active run.
		$active = Repository::get_active_run();
		if ( $active ) {
			/* translators: %d: run ID. */
			$add( $blockers, 'active', sprintf( __( 'Run #%d is still active. Finish, cancel or wait for it first.', 'webp-migrator' ), (int) $active['id'] ) );
		}

		// Limits.
		$memory = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $memory > 0 && $memory < 256 * MB_IN_BYTES ) {
			/* translators: %s: memory limit. */
			$add( $warnings, 'memory', sprintf( __( 'PHP memory limit is low (%s). Large images may fail; 256 MB or more is recommended.', 'webp-migrator' ), size_format( $memory ) ) );
		}
		$time = (int) ini_get( 'max_execution_time' );
		if ( $time > 0 && $time < 30 ) {
			/* translators: %d: seconds. */
			$add( $warnings, 'time', sprintf( __( 'PHP max_execution_time is short (%d s). Batches will be small.', 'webp-migrator' ), $time ) );
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$add( $warnings, 'cron', __( 'WP-Cron is disabled. Keep this page open, use a real cron job, or run "wp webp-migrator run".', 'webp-migrator' ) );
		}

		// Disk.
		if ( function_exists( 'disk_free_space' ) && '' !== Path_Guard::uploads_base() ) {
			$free = @disk_free_space( Path_Guard::uploads_base() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $free && $free < 1024 * MB_IN_BYTES ) {
				/* translators: %s: free space. */
				$add( $warnings, 'disk', sprintf( __( 'Low disk space (%s free). WebP files are written next to the originals before anything is removed.', 'webp-migrator' ), size_format( (float) $free ) ) );
			}
		}

		// Plugins.
		$active_plugins = self::active_plugin_slugs();
		$optimizers     = array_intersect_key( self::OPTIMIZER_PLUGINS, $active_plugins );
		if ( $optimizers ) {
			/* translators: %s: plugin names. */
			$add( $warnings, 'optimizers', sprintf( __( 'Other image optimization or WebP plugins are active: %s. They may also rewrite or generate images; consider pausing them during the run.', 'webp-migrator' ), implode( ', ', $optimizers ) ) );
		}
		$offload = array_intersect_key( self::OFFLOAD_PLUGINS, $active_plugins );
		if ( $offload ) {
			/* translators: %s: plugin names. */
			$add( $warnings, 'offload', sprintf( __( 'Media offload plugins are active: %s. Offloaded images are skipped.', 'webp-migrator' ), implode( ', ', $offload ) ) );
		}

		// Server.
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		if ( false !== strpos( $software, 'nginx' ) ) {
			$add( $warnings, 'nginx', __( 'nginx detected: add the redirect and trash snippets from the Settings page so old image URLs reach WordPress and the trash is never served.', 'webp-migrator' ) );
		}

		// Uploads location.
		$default = wp_normalize_path( WP_CONTENT_DIR . '/uploads' );
		if ( defined( 'UPLOADS' ) || get_option( 'upload_path' ) || ( '' !== Path_Guard::uploads_base() && 0 !== strpos( Path_Guard::uploads_base(), rtrim( $default, '/' ) ) ) ) {
			$add( $warnings, 'custom_uploads', __( 'A custom uploads path or URL is configured. If your content uses older URLs, add them as extra bases in Settings.', 'webp-migrator' ) );
		}

		if ( is_multisite() ) {
			$add( $warnings, 'multisite', __( 'Multisite: the run covers this site only. Run it on each site separately.', 'webp-migrator' ) );
		}

		$packet = self::packet_warning();
		if ( '' !== $packet ) {
			$add( $warnings, 'packet', $packet );
		}

		return array(
			'blockers' => $blockers,
			'warnings' => $warnings,
			'info'     => $info,
		);
	}

	/**
	 * Active plugin directory slugs (site + network).
	 */
	private static function active_plugin_slugs(): array {
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$slugs = array();
		foreach ( $plugins as $plugin ) {
			$slug           = strtok( (string) $plugin, '/' );
			$slugs[ $slug ] = true;
		}
		return $slugs;
	}

	/**
	 * Warns when the largest content rows are close to max_allowed_packet (cached for an hour).
	 */
	private static function packet_warning(): string {
		global $wpdb;
		$cached = get_transient( 'wpmig_packet_check' );
		if ( is_array( $cached ) ) {
			$packet  = (int) $cached['packet'];
			$largest = (int) $cached['largest'];
		} else {
			$packet  = (int) $wpdb->get_var( "SELECT @@max_allowed_packet" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$largest = max(
				(int) $wpdb->get_var( "SELECT MAX(LENGTH(post_content)) FROM {$wpdb->posts}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				(int) $wpdb->get_var( "SELECT MAX(LENGTH(meta_value)) FROM {$wpdb->postmeta}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				(int) $wpdb->get_var( "SELECT MAX(LENGTH(option_value)) FROM {$wpdb->options}" ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			);
			set_transient(
				'wpmig_packet_check',
				array(
					'packet'  => $packet,
					'largest' => $largest,
				),
				HOUR_IN_SECONDS
			);
		}
		if ( $packet > 0 && $largest * 2 + 1024 > $packet ) {
			return sprintf(
				/* translators: 1: largest row size, 2: max_allowed_packet. */
				__( 'Some database rows (%1$s) are close to MySQL max_allowed_packet (%2$s). Updating them may fail; such rows are reported as conflicts.', 'webp-migrator' ),
				size_format( $largest ),
				size_format( $packet )
			);
		}
		return '';
	}
}
