<?php
/**
 * Event log.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Writes events to the log table. Messages must never contain absolute paths.
 */
final class Logger {

	const LEVELS = array( 'info', 'warning', 'error' );

	/**
	 * Writes an entry.
	 *
	 * @param string $level         Level.
	 * @param string $event         Event key.
	 * @param string $message       Human-readable message (already translated).
	 * @param array  $context       Extra data.
	 * @param int    $run_id        Run ID.
	 * @param int    $attachment_id Attachment ID.
	 */
	public static function log( string $level, string $event, string $message, array $context = array(), int $run_id = 0, int $attachment_id = 0 ): void {
		global $wpdb;
		if ( ! in_array( $level, self::LEVELS, true ) ) {
			$level = 'info';
		}
		$wpdb->insert(
			Repository::table( 'log' ),
			array(
				'run_id'        => $run_id,
				'attachment_id' => $attachment_id,
				'level'         => $level,
				'event'         => substr( sanitize_key( $event ), 0, 64 ),
				'message'       => self::strip_paths( $message ),
				'context'       => $context ? wp_json_encode( $context ) : '',
				'created_at'    => Repository::now(),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Info entry.
	 *
	 * @param string $event         Event.
	 * @param string $message       Message.
	 * @param array  $context       Context.
	 * @param int    $run_id        Run.
	 * @param int    $attachment_id Attachment.
	 */
	public static function info( string $event, string $message, array $context = array(), int $run_id = 0, int $attachment_id = 0 ): void {
		self::log( 'info', $event, $message, $context, $run_id, $attachment_id );
	}

	/**
	 * Warning entry.
	 *
	 * @param string $event         Event.
	 * @param string $message       Message.
	 * @param array  $context       Context.
	 * @param int    $run_id        Run.
	 * @param int    $attachment_id Attachment.
	 */
	public static function warning( string $event, string $message, array $context = array(), int $run_id = 0, int $attachment_id = 0 ): void {
		self::log( 'warning', $event, $message, $context, $run_id, $attachment_id );
	}

	/**
	 * Error entry.
	 *
	 * @param string $event         Event.
	 * @param string $message       Message.
	 * @param array  $context       Context.
	 * @param int    $run_id        Run.
	 * @param int    $attachment_id Attachment.
	 */
	public static function error( string $event, string $message, array $context = array(), int $run_id = 0, int $attachment_id = 0 ): void {
		self::log( 'error', $event, $message, $context, $run_id, $attachment_id );
	}

	/**
	 * Recent entries of a run, newer than an ID.
	 *
	 * @param int $run_id   Run ID.
	 * @param int $after_id Last seen ID.
	 * @param int $limit    Limit.
	 */
	public static function recent( int $run_id, int $after_id = 0, int $limit = 30 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, level, message, created_at FROM %i WHERE run_id = %d AND id > %d ORDER BY id DESC LIMIT %d',
				Repository::table( 'log' ),
				$run_id,
				$after_id,
				$limit
			),
			ARRAY_A
		);
		return array_reverse( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Defensive removal of server paths from messages (e.g. PHP error strings).
	 *
	 * @param string $message Message.
	 */
	public static function strip_paths( string $message ): string {
		$roots = array( ABSPATH, WP_CONTENT_DIR, wp_normalize_path( ABSPATH ), wp_normalize_path( WP_CONTENT_DIR ) );
		$up    = wp_upload_dir( null, false );
		if ( ! empty( $up['basedir'] ) ) {
			$roots[] = $up['basedir'];
			$roots[] = wp_normalize_path( $up['basedir'] );
		}
		usort(
			$roots,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		foreach ( $roots as $root ) {
			if ( '' !== $root ) {
				$message = str_replace( rtrim( $root, '/\\' ), '…', $message );
			}
		}
		return $message;
	}
}
