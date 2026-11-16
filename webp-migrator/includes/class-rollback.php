<?php
/**
 * Full rollback of converted images.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Order that never shows a broken image:
 * 1. move originals back (both files exist), 2. restore the record from its snapshot,
 * 3. reverse the URL replacement, 4. clear caches, 5. delete the WebP files.
 * Each step is idempotent so a cancelled rollback can be re-run.
 */
final class Rollback {

	const ROLLBACKABLE = array( 'converted', 'replaced', 'verified', 'needs_review', 'trashed', 'rolling_back' );

	/**
	 * Whether an item can be rolled back.
	 *
	 * @param array $item Item.
	 */
	public static function can_rollback( array $item ): bool {
		if ( ! in_array( (string) $item['status'], self::ROLLBACKABLE, true ) || empty( $item['snapshot'] ) ) {
			return false;
		}
		return ! Repository::files_for_item( (int) $item['id'], array( 'purged' ) );
	}

	/**
	 * Step 1+2: originals back in place and record restored.
	 *
	 * @param array $item   Item.
	 * @param int   $run_id Rollback run.
	 * @return true|WP_Error
	 */
	public static function restore_files( array $item, int $run_id ) {
		$item_id = (int) $item['id'];
		$aid     = (int) $item['attachment_id'];
		if ( ! self::can_rollback( $item ) ) {
			return new WP_Error( 'wpmig_rollback', __( 'This image cannot be rolled back (its originals were deleted permanently or no snapshot exists).', 'webp-migrator' ) );
		}
		$trashed = Repository::files_for_item( $item_id, array( 'trashed' ) );
		foreach ( $trashed as $file ) {
			if ( Path_Guard::exists( 'uploads', (string) $file['old_rel'] ) ) {
				return new WP_Error( 'wpmig_rollback', __( 'Another file now uses an original file name; restore it manually first.', 'webp-migrator' ) );
			}
		}
		foreach ( $trashed as $file ) {
			$done = Path_Guard::restore_from_trash( (string) $file['trash_rel'], (string) $file['old_rel'] );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			Repository::update_file(
				(int) $file['id'],
				array(
					'status'    => 'converted',
					'trash_rel' => '',
				)
			);
		}
		foreach ( Repository::files_for_item( $item_id, array( 'converted' ) ) as $file ) {
			if ( ! Path_Guard::exists( 'uploads', (string) $file['old_rel'] ) ) {
				return new WP_Error( 'wpmig_rollback', __( 'An original file is missing, so the image cannot be rolled back.', 'webp-migrator' ) );
			}
		}
		if ( ! Attachment_Converter::restore_snapshot( $aid, (string) $item['snapshot'] ) ) {
			return new WP_Error( 'wpmig_rollback', __( 'The saved attachment record could not be restored.', 'webp-migrator' ) );
		}
		Repository::update_item(
			$item_id,
			array(
				'status' => 'rolling_back',
				'run_id' => $run_id,
			)
		);
		return true;
	}

	/**
	 * Step 5: delete the WebP files the plugin created and finish the item.
	 *
	 * @param array $item   Item.
	 * @param int   $run_id Rollback run.
	 */
	public static function cleanup( array $item, int $run_id ): void {
		$item_id = (int) $item['id'];
		$aid     = (int) $item['attachment_id'];
		$failed  = false;
		foreach ( Repository::files_for_item( $item_id, array( 'converted' ) ) as $file ) {
			if ( '' !== $file['new_rel'] && ! empty( $file['created_by_plugin'] ) ) {
				$done = Path_Guard::delete_created_webp( (string) $file['new_rel'] );
				if ( is_wp_error( $done ) ) {
					$failed = true;
					continue;
				}
			}
			Repository::update_file( (int) $file['id'], array( 'status' => 'restored' ) );
		}
		Repository::update_item(
			$item_id,
			array(
				'status'         => 'restored',
				'reason'         => '',
				'reason_detail'  => $failed ? __( 'Some WebP files could not be deleted.', 'webp-migrator' ) : '',
				'force_trash'    => 0,
				'remaining_refs' => 0,
				'bytes_after'    => 0,
				'new_mime'       => '',
			)
		);
		Repository::clear_findings( 0, array( 'remaining_ref' ), array( $aid ) );
		Logger::info(
			'restored',
			/* translators: %d: attachment ID. */
			sprintf( __( 'Rolled back attachment #%d to its original files.', 'webp-migrator' ), $aid ),
			array(),
			$run_id,
			$aid
		);
	}
}
