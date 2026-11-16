<?php
/**
 * Atomic process lock.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Database-backed mutex. Uses the unique option_name key so only one INSERT can win.
 * Bypasses the options API so object caches cannot return stale values.
 */
final class Lock {

	const NAME = 'wpmig_lock';

	/**
	 * Acquires the lock.
	 *
	 * @param int $ttl Seconds after which a held lock is considered stale.
	 * @return string|false Token or false.
	 */
	public static function acquire( int $ttl ) {
		global $wpdb;
		$token = wp_generate_password( 20, false, false );
		$value = time() . '|' . $token;

		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::NAME,
				$value
			)
		);
		if ( 1 === (int) $inserted ) {
			return $token;
		}

		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::NAME ) );
		if ( ! is_string( $current ) ) {
			return false;
		}
		$parts = explode( '|', $current, 2 );
		$since = (int) $parts[0];
		if ( time() - $since < $ttl ) {
			return false;
		}
		// Stale: take it over with compare-and-swap.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$value,
				self::NAME,
				$current
			)
		);
		return 1 === (int) $updated ? $token : false;
	}

	/**
	 * Extends the lock while work continues.
	 *
	 * @param string $token Token.
	 */
	public static function refresh( string $token ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value LIKE %s",
				time() . '|' . $token,
				self::NAME,
				'%|' . $wpdb->esc_like( $token )
			)
		);
	}

	/**
	 * Releases the lock if this process holds it.
	 *
	 * @param string $token Token.
	 */
	public static function release( string $token ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
				self::NAME,
				'%|' . $wpdb->esc_like( $token )
			)
		);
		wp_cache_delete( self::NAME, 'options' );
	}

	/**
	 * Whether a non-stale lock is held.
	 *
	 * @param int $ttl TTL.
	 */
	public static function is_locked( int $ttl ): bool {
		global $wpdb;
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::NAME ) );
		if ( ! is_string( $current ) ) {
			return false;
		}
		$parts = explode( '|', $current, 2 );
		return time() - (int) $parts[0] < $ttl;
	}
}
