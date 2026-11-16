<?php
/**
 * Plugin settings: defaults, access and whitelist sanitization.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Settings store.
 */
final class Settings {

	const OPTION = 'wpmig_settings';

	const ENGINES = array( 'auto', 'imagick', 'gd' );

	/**
	 * Cached merged settings.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default values.
	 */
	public static function defaults(): array {
		return array(
			'quality'                   => 82,
			'lossless'                  => 1,
			'engine'                    => 'auto',
			'skip_if_larger'            => 1,
			'max_megapixels'            => 50,
			'include_revisions'         => 1,
			'excluded_tables'           => array(),
			'extra_bases'               => array(),
			'allowed_hosts'             => array(),
			'batch_size'                => 5,
			'db_batch_size'             => 100,
			'time_budget'               => 20,
			'trash_retention_days'      => 30,
			'redirects'                 => 1,
			'htaccess_rules'            => 0,
			'convert_uploads'           => 0,
			'scan_code_files'           => 1,
			'report_orphans'            => 0,
			'delete_data_on_uninstall'  => 0,
			'delete_trash_on_uninstall' => 0,
		);
	}

	/**
	 * All settings merged with defaults.
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/**
	 * Clears the in-request cache.
	 */
	public static function flush_cache(): void {
		self::$cache = null;
	}

	/**
	 * Sanitizes the settings array. Unknown keys are dropped.
	 *
	 * @param mixed $input Raw input.
	 */
	public static function sanitize( $input ): array {
		$defaults = self::defaults();
		$current  = self::all();
		$input    = is_array( $input ) ? $input : array();
		$out      = array();

		$ints = array(
			'quality'              => array( 1, 100 ),
			'max_megapixels'       => array( 1, 500 ),
			'batch_size'           => array( 1, 50 ),
			'db_batch_size'        => array( 10, 1000 ),
			'time_budget'          => array( 5, 120 ),
			'trash_retention_days' => array( 0, 3650 ),
		);
		foreach ( $ints as $key => $range ) {
			$value       = isset( $input[ $key ] ) ? (int) $input[ $key ] : (int) $current[ $key ];
			$out[ $key ] = max( $range[0], min( $range[1], $value ) );
		}

		$bools = array( 'lossless', 'skip_if_larger', 'include_revisions', 'redirects', 'htaccess_rules', 'convert_uploads', 'scan_code_files', 'report_orphans', 'delete_data_on_uninstall', 'delete_trash_on_uninstall' );
		foreach ( $bools as $key ) {
			$out[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
		}

		$engine        = isset( $input['engine'] ) ? sanitize_key( $input['engine'] ) : $current['engine'];
		$out['engine'] = in_array( $engine, self::ENGINES, true ) ? $engine : $defaults['engine'];

		$out['excluded_tables'] = self::sanitize_tables( isset( $input['excluded_tables'] ) ? $input['excluded_tables'] : array() );
		$out['extra_bases']     = self::sanitize_bases( isset( $input['extra_bases'] ) ? $input['extra_bases'] : array() );
		$out['allowed_hosts']   = self::sanitize_hosts( isset( $input['allowed_hosts'] ) ? $input['allowed_hosts'] : array() );

		self::flush_cache();
		return $out;
	}

	/**
	 * Splits textarea or array input into trimmed lines.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function lines( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\r\n,]+/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$lines = array();
		foreach ( $value as $line ) {
			if ( ! is_scalar( $line ) ) {
				continue;
			}
			$line = trim( (string) $line );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}
		return array_slice( array_values( array_unique( $lines ) ), 0, 200 );
	}

	/**
	 * Table names: must be plain identifiers with the site prefix.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function sanitize_tables( $value ): array {
		global $wpdb;
		$out = array();
		foreach ( self::lines( $value ) as $table ) {
			if ( preg_match( '/^[A-Za-z0-9_]+$/', $table ) && 0 === strpos( $table, $wpdb->prefix ) ) {
				$out[] = $table;
			}
		}
		return $out;
	}

	/**
	 * Extra URL bases (CDN, old domain). Only http(s) URLs with a host.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function sanitize_bases( $value ): array {
		$out = array();
		foreach ( self::lines( $value ) as $url ) {
			if ( 0 === strpos( $url, '//' ) ) {
				$url = 'https:' . $url;
			}
			$url   = esc_url_raw( $url, array( 'http', 'https' ) );
			$parts = $url ? wp_parse_url( $url ) : false;
			if ( empty( $parts['host'] ) || ! preg_match( '/^[A-Za-z0-9.-]+$/', $parts['host'] ) ) {
				continue;
			}
			$path = isset( $parts['path'] ) ? '/' . trim( $parts['path'], '/' ) : '';
			if ( '/' === $path ) {
				$path = '';
			}
			if ( '' !== $path && ! preg_match( '#^(/[A-Za-z0-9._~-]+)+$#', $path ) ) {
				continue;
			}
			$port  = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
			$out[] = strtolower( $parts['scheme'] . '://' . $parts['host'] . $port ) . $path;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Hosts for the allowlist.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function sanitize_hosts( $value ): array {
		$out = array();
		foreach ( self::lines( $value ) as $host ) {
			$host = strtolower( $host );
			if ( false !== strpos( $host, '://' ) ) {
				$parsed = wp_parse_url( $host, PHP_URL_HOST );
				$host   = is_string( $parsed ) ? $parsed : '';
			}
			if ( preg_match( '/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[0-9]{1,5})?$/', $host ) ) {
				$out[] = $host;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
