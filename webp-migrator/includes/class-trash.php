<?php
/**
 * Plugin-managed trash for original images.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Trash layout: uploads/wpmig-trash-<random>/<run_id>/<original relative path>.
 */
final class Trash {

	/**
	 * Moves all originals of an item to the trash.
	 *
	 * @param array $item  Item row.
	 * @param bool  $force Allow items that still have references.
	 * @return true|WP_Error
	 */
	public static function trash_item( array $item, bool $force = false ) {
		$status = (string) $item['status'];
		if ( 'verified' !== $status && ! ( ( $force || ! empty( $item['force_trash'] ) ) && in_array( $status, array( 'needs_review', 'replaced', 'converted' ), true ) ) ) {
			return new WP_Error( 'wpmig_not_ready', __( 'Only verified images (or images you force-select) can be moved to the trash.', 'webp-migrator' ) );
		}
		$item_id = (int) $item['id'];
		$run_id  = (int) $item['run_id'];
		$files   = Repository::files_for_item( $item_id, array( 'converted' ) );
		$errors  = array();
		foreach ( $files as $file ) {
			// The WebP must exist before its original can go.
			if ( ! Path_Guard::exists( 'uploads', (string) $file['new_rel'] ) ) {
				$errors[] = __( 'A WebP file is missing, so its original was kept.', 'webp-migrator' );
				continue;
			}
			$trash_rel = Path_Guard::trash_rel_for( $run_id, (string) $file['old_rel'] );
			if ( ! Path_Guard::exists( 'uploads', (string) $file['old_rel'] ) ) {
				Repository::update_file(
					(int) $file['id'],
					array(
						'status' => 'purged',
						'error'  => 'original_missing',
					)
				);
				continue;
			}
			$moved = Path_Guard::move_to_trash( (string) $file['old_rel'], $trash_rel );
			if ( is_wp_error( $moved ) ) {
				$errors[] = $moved->get_error_message();
				continue;
			}
			Repository::update_file(
				(int) $file['id'],
				array(
					'status'     => 'trashed',
					'trash_rel'  => $trash_rel,
					'trashed_at' => Repository::now(),
				)
			);
		}
		if ( $errors ) {
			Repository::update_item( $item_id, array( 'reason_detail' => substr( implode( ' ', array_unique( $errors ) ), 0, 255 ) ) );
			Logger::error(
				'trash_failed',
				/* translators: 1: attachment ID, 2: error. */
				sprintf( __( 'Could not move every original of attachment #%1$d to the trash: %2$s', 'webp-migrator' ), (int) $item['attachment_id'], implode( ' ', array_unique( $errors ) ) ),
				array(),
				$run_id,
				(int) $item['attachment_id']
			);
			return new WP_Error( 'wpmig_trash', implode( ' ', array_unique( $errors ) ) );
		}
		Repository::update_item( $item_id, array( 'status' => 'trashed' ) );
		Logger::info(
			'trashed',
			/* translators: %d: attachment ID. */
			sprintf( __( 'Moved the originals of attachment #%d to the trash.', 'webp-migrator' ), (int) $item['attachment_id'] ),
			array(),
			$run_id,
			(int) $item['attachment_id']
		);
		return true;
	}

	/**
	 * Groups of trashed files by run: migration originals (kind "migration") and unused
	 * images removed from the Media usage page (kind "removed").
	 */
	public static function groups(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT run_id, COUNT(*) AS files, COUNT(DISTINCT attachment_id) AS images, SUM(old_bytes) AS bytes, MIN(trashed_at) AS trashed_at FROM %i WHERE status = 'trashed' GROUP BY run_id ORDER BY run_id DESC",
				Repository::table( 'files' )
			),
			ARRAY_A
		);
		$days = (int) Settings::get( 'trash_retention_days' );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$trashed       = strtotime( (string) $row['trashed_at'] . ' UTC' );
			$row['purge']  = ( $days > 0 && $trashed ) ? $trashed + $days * DAY_IN_SECONDS : 0;
			$row['run_id'] = (int) $row['run_id'];
			$row['kind']   = 'migration';
			$row['stray']  = 0;
			$out[]         = $row;
		}
		return array_merge( $out, Usage_Cleanup::groups() );
	}

	/**
	 * Total trash size.
	 */
	public static function size(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(old_bytes) FROM %i WHERE status = 'trashed'", Repository::table( 'files' ) ) ) + Usage_Cleanup::size();
	}

	/**
	 * Next purge timestamp (0 if none).
	 */
	public static function next_purge(): int {
		$next = 0;
		foreach ( self::groups() as $group ) {
			if ( $group['purge'] && ( ! $next || $group['purge'] < $next ) ) {
				$next = (int) $group['purge'];
			}
		}
		return $next;
	}

	/**
	 * Permanently deletes the trashed files of a run (or of all runs).
	 *
	 * @param int|null $run_id Run ID, or null for everything.
	 * @return int Files deleted.
	 */
	public static function delete( ?int $run_id ): int {
		global $wpdb;
		if ( null !== $run_id && Usage_Cleanup::is_group( $run_id ) ) {
			return Usage_Cleanup::delete( $run_id );
		}
		$removed = null === $run_id ? Usage_Cleanup::delete( null ) : 0;
		$table   = Repository::table( 'files' );
		if ( null === $run_id ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, item_id, trash_rel FROM %i WHERE status = 'trashed'", $table ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, item_id, trash_rel FROM %i WHERE status = 'trashed' AND run_id = %d", $table, $run_id ), ARRAY_A );
		}
		$count = 0;
		$items = array();
		foreach ( (array) $rows as $row ) {
			$done = Path_Guard::delete_trashed( (string) $row['trash_rel'] );
			if ( is_wp_error( $done ) ) {
				continue;
			}
			Repository::update_file(
				(int) $row['id'],
				array(
					'status'    => 'purged',
					'trash_rel' => '',
				)
			);
			$items[ (int) $row['item_id'] ] = true;
			++$count;
		}
		foreach ( array_keys( $items ) as $item_id ) {
			if ( $item_id && ! Repository::files_for_item( $item_id, array( 'trashed' ) ) ) {
				Repository::update_item( $item_id, array( 'status' => 'purged' ) );
			}
		}
		if ( $count ) {
			Logger::info(
				'trash_deleted',
				/* translators: %d: number of files. */
				sprintf( _n( 'Permanently deleted %d file from the trash.', 'Permanently deleted %d files from the trash.', $count, 'webp-migrator' ), $count ),
				array(),
				(int) $run_id
			);
		}
		return $count + $removed;
	}

	/**
	 * Daily auto-purge of groups older than the retention period.
	 */
	public static function purge_expired(): void {
		$days = (int) Settings::get( 'trash_retention_days' );
		if ( $days <= 0 ) {
			return;
		}
		foreach ( self::groups() as $group ) {
			if ( $group['purge'] && $group['purge'] <= time() ) {
				self::delete( (int) $group['run_id'] );
			}
		}
	}

	/**
	 * Groups that will be purged within the warning window.
	 *
	 * @param int $days Window in days.
	 */
	public static function upcoming_purges( int $days = 3 ): array {
		$out = array();
		foreach ( self::groups() as $group ) {
			if ( $group['purge'] && $group['purge'] <= time() + $days * DAY_IN_SECONDS ) {
				$out[] = $group;
			}
		}
		return $out;
	}

	/**
	 * Item IDs of a trash group that can be restored.
	 *
	 * @param int $run_id Run ID.
	 */
	public static function restorable_items( int $run_id ): array {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT f.item_id FROM %i f INNER JOIN %i i ON i.id = f.item_id WHERE f.status = 'trashed' AND f.run_id = %d AND f.item_id > 0 AND i.status = 'trashed'",
				Repository::table( 'files' ),
				Repository::table( 'items' ),
				$run_id
			)
		);
		return array_map( 'intval', (array) $ids );
	}
}
