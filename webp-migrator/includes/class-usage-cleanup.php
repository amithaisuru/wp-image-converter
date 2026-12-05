<?php
/**
 * Moves unused images and stray files to the plugin Trash, and restores them.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Removal runs ("cleanup") take images that the latest media usage scan found unused:
 *
 * - a Media Library image: a snapshot of its database record (post, meta, terms) is kept,
 *   all its files are moved to the Trash, then the attachment is deleted;
 * - a file that belongs to no attachment: the file is moved to the Trash.
 *
 * Restore runs ("cleanup_restore") move the files back and re-create the attachment with
 * the same ID. Trashed removals follow the Trash retention period like migration originals.
 * Trash layout: uploads/wpmig-trash-<random>/<run_id>/<original relative path>.
 */
final class Usage_Cleanup {

	/** Images handled per batch (each can have many files). */
	const BATCH = 10;

	/** Views whose images may be removed. */
	const REMOVABLE_VIEWS = array( 'unused', 'stray' );

	/** Most IDs accepted in one selection. */
	const MAX_IDS = 1000;

	/** Post types whose changes do not affect where images are used. */
	const IGNORED_TYPES = array( 'revision', 'attachment', 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_subscription', 'scheduled-action', 'oembed_cache', 'user_request' );

	/**
	 * Table of removed files and attachment snapshots.
	 */
	public static function table(): string {
		return Repository::table( 'removed' );
	}

	/* ---------------------------------------------------------------------
	 * Starting
	 * ------------------------------------------------------------------- */

	/**
	 * Number of posts edited after the scan finished (a removal needs a fresh scan).
	 *
	 * @param array $scan Scan summary.
	 */
	public static function changes_since_scan( array $scan ): int {
		global $wpdb;
		$finished = (string) ( $scan['finished_at'] ?? '' );
		if ( '' === $finished ) {
			return 0;
		}
		$types = self::IGNORED_TYPES;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_modified_gmt > %s AND post_status <> 'auto-draft' AND post_type NOT IN (" . Repository::placeholders( $types ) . ')',
				array_merge( array( $finished ), $types )
			)
		);
	}

	/**
	 * The removable views among the given keys, in a fixed order.
	 *
	 * @param array $views View keys (e.g. from a request).
	 * @return string[]
	 */
	public static function clean_views( array $views ): array {
		$views = array_map( 'strval', $views );
		return array_values( array_intersect( self::REMOVABLE_VIEWS, $views ) );
	}

	/**
	 * Rows of the latest scan that a removal would take.
	 *
	 * @param string[] $views Keys of REMOVABLE_VIEWS: "unused" (Media Library images), "stray" (files not in the Media Library).
	 * @param int[]    $ids   File row IDs (primary rows), or empty for the whole views.
	 * @param int      $limit Most rows.
	 * @return array{rows:array,count:int,bytes:int,files:int}
	 */
	public static function preview( array $views, array $ids, int $limit = 50 ): array {
		global $wpdb;
		$scan_id = Usage_Store::latest_id();
		$views   = self::clean_views( $views );
		$out     = array(
			'rows'  => array(),
			'count' => 0,
			'bytes' => 0,
			'files' => 0,
		);
		if ( ! $scan_id || ! $views ) {
			return $out;
		}
		list( $where, $args ) = self::target_where( $scan_id, $views, $ids );
		$table = Usage_Store::files_table();
		$sum   = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, SUM(group_bytes) AS b, SUM(group_files) AS f FROM %i WHERE {$where}", array_merge( array( $table ), $args ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- constant fragments.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY group_bytes DESC, id ASC LIMIT %d", array_merge( array( $table ), $args, array( $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- constant fragments.
		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'count' => (int) ( $sum['n'] ?? 0 ),
			'bytes' => (int) ( $sum['b'] ?? 0 ),
			'files' => (int) ( $sum['f'] ?? 0 ),
		);
	}

	/**
	 * WHERE clause for the targets of a removal.
	 *
	 * @param int      $scan_id Scan.
	 * @param string[] $views   Removable views.
	 * @param int[]    $ids     File row IDs (empty = whole views).
	 * @return array{0:string,1:array}
	 */
	private static function target_where( int $scan_id, array $views, array $ids ): array {
		list( $where, $args ) = Usage_Store::views_where( $scan_id, $views );
		$ids = self::clean_ids( $ids );
		if ( $ids ) {
			$where .= ' AND id IN (' . Repository::placeholders( $ids, '%d' ) . ')';
			$args   = array_merge( $args, $ids );
		}
		return array( $where, $args );
	}

	/**
	 * Positive, unique, capped integer IDs.
	 *
	 * @param array $ids IDs.
	 * @return int[]
	 */
	public static function clean_ids( array $ids ): array {
		$ids = array_filter(
			array_map( 'intval', $ids ),
			static function ( int $id ): bool {
				return $id > 0;
			}
		);
		return array_slice( array_values( array_unique( $ids ) ), 0, self::MAX_IDS );
	}

	/**
	 * Starts moving the selected unused images (or whole views) to the plugin Trash.
	 *
	 * @param string[] $views Keys of REMOVABLE_VIEWS; only these groups are touched.
	 * @param int[]    $ids   File row IDs of primary rows; empty means everything in the views.
	 * @return int|WP_Error Run ID.
	 */
	public static function start( array $views, array $ids ) {
		if ( Repository::get_active_run() ) {
			return new WP_Error( 'wpmig_active', __( 'Another run is active. Try again when it has finished.', 'webp-migrator' ) );
		}
		$scan = Usage_Store::latest();
		if ( ! $scan ) {
			return new WP_Error( 'wpmig_no_scan', __( 'Run a media usage scan first.', 'webp-migrator' ) );
		}
		$views = self::clean_views( $views );
		if ( ! $views ) {
			return new WP_Error( 'wpmig_view', __( 'Tick unused Media Library images, unused files not in the Media Library, or both.', 'webp-migrator' ) );
		}
		if ( self::changes_since_scan( $scan ) ) {
			return new WP_Error( 'wpmig_stale', __( 'Content was edited after the last scan. Scan again before removing images, so nothing that is used now is removed.', 'webp-migrator' ) );
		}
		$ids     = self::clean_ids( $ids );
		$preview = self::preview( $views, $ids, 1 );
		if ( ! $preview['count'] ) {
			return new WP_Error( 'wpmig_none', __( 'None of the selected images can be moved to the plugin Trash.', 'webp-migrator' ) );
		}
		$root = Path_Guard::ensure_trash_root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$run_id = Repository::create_run(
			'cleanup',
			'remove',
			array(
				'scan_id' => (int) $scan['id'],
				'views'   => $views,
				'ids'     => $ids,
			),
			true,
			get_current_user_id()
		);
		if ( ! $run_id ) {
			return new WP_Error( 'wpmig_db', __( 'Could not create the run.', 'webp-migrator' ) );
		}
		Logger::info(
			'run_started',
			/* translators: %d: number of images or files. */
			sprintf( _n( 'Moving %d unused image or file to the plugin Trash.', 'Moving %d unused images and files to the plugin Trash.', $preview['count'], 'webp-migrator' ), $preview['count'] ),
			array(),
			$run_id
		);
		Runner::schedule();
		return $run_id;
	}

	/**
	 * Starts restoring a removal group.
	 *
	 * @param int $removal_run Run that removed the images.
	 * @return int|WP_Error Run ID.
	 */
	public static function start_restore( int $removal_run ) {
		global $wpdb;
		if ( Repository::get_active_run() ) {
			return new WP_Error( 'wpmig_active', __( 'Another run is active. Try again when it has finished.', 'webp-migrator' ) );
		}
		$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE run_id = %d AND status = 'trashed'", self::table(), $removal_run ) );
		if ( ! $n ) {
			return new WP_Error( 'wpmig_none', __( 'Nothing in this group can be restored.', 'webp-migrator' ) );
		}
		$run_id = Repository::create_run( 'cleanup_restore', 'restore_removed', array( 'removal_run' => $removal_run ), true, get_current_user_id() );
		if ( ! $run_id ) {
			return new WP_Error( 'wpmig_db', __( 'Could not create the run.', 'webp-migrator' ) );
		}
		Logger::info(
			'run_started',
			/* translators: %d: run ID. */
			sprintf( __( 'Restoring the images removed by run #%d.', 'webp-migrator' ), $removal_run ),
			array(),
			$run_id
		);
		Runner::schedule();
		return $run_id;
	}

	/* ---------------------------------------------------------------------
	 * Removing
	 * ------------------------------------------------------------------- */

	/**
	 * Step "remove": one batch of images or files.
	 *
	 * @param int   $run_id    Run.
	 * @param array $state     Step state.
	 * @param float $deadline  Deadline.
	 * @param array $run_state Run state (scan_id, view, ids).
	 * @return bool Done.
	 */
	public static function remove_step( int $run_id, array &$state, float $deadline, array $run_state ): bool {
		global $wpdb;
		$scan_id = (int) ( $run_state['scan_id'] ?? 0 );
		$views   = self::clean_views( (array) ( $run_state['views'] ?? array() ) );
		$ids     = (array) ( $run_state['ids'] ?? array() );
		if ( ! isset( $state['total'] ) ) {
			$state = array(
				'total'   => self::preview( $views, $ids, 1 )['count'],
				'done'    => 0,
				'removed' => 0,
				'skipped' => 0,
				'failed'  => 0,
				'bytes'   => 0,
				'cursor'  => 0,
			);
		}
		if ( $scan_id !== Usage_Store::latest_id() || ! $views ) {
			Logger::warning( 'cleanup_stale', __( 'A newer media usage scan exists; the removal stopped.', 'webp-migrator' ), array(), $run_id );
			return true;
		}
		while ( true ) {
			if ( Runner::out_of_budget( $deadline ) ) {
				return false;
			}
			list( $where, $args ) = self::target_where( $scan_id, $views, $ids );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} AND id > %d ORDER BY id ASC LIMIT %d", array_merge( array( Usage_Store::files_table() ), $args, array( (int) $state['cursor'], self::BATCH ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- constant fragments.
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$state['cursor'] = (int) $row['id'];
				++$state['done'];
				$result = (int) $row['attachment_id'] ? self::remove_attachment( $run_id, $scan_id, $row ) : self::remove_file( $run_id, $scan_id, $row );
				if ( is_wp_error( $result ) ) {
					if ( 'wpmig_skip' === $result->get_error_code() ) {
						++$state['skipped'];
					} else {
						++$state['failed'];
						Logger::error(
							'cleanup_failed',
							/* translators: 1: file, 2: error. */
							sprintf( __( 'Could not move %1$s to the plugin Trash: %2$s', 'webp-migrator' ), (string) $row['rel'], $result->get_error_message() ),
							array(),
							$run_id,
							(int) $row['attachment_id']
						);
					}
					continue;
				}
				++$state['removed'];
				$state['bytes'] += (int) $result;
			}
		}
		Usage_Store::refresh_counts( $scan_id );
		Logger::info(
			'cleanup_done',
			sprintf(
				/* translators: 1: removed, 2: size, 3: skipped, 4: failed. */
				__( 'Moved %1$d unused images and files (%2$s) to the plugin Trash; %3$d skipped because they are in use now or changed, %4$d failed.', 'webp-migrator' ),
				(int) $state['removed'],
				size_format( (int) $state['bytes'], 1 ) ?: '0 B',
				(int) $state['skipped'],
				(int) $state['failed']
			),
			array(),
			$run_id
		);
		return true;
	}

	/**
	 * Quick re-check that an attachment is still unused (the scan may be minutes old).
	 *
	 * @param int $aid Attachment.
	 */
	private static function still_unused( int $aid ): bool {
		global $wpdb;
		$featured = $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT 1", (string) $aid ) );
		if ( $featured ) {
			return false;
		}
		foreach ( array( 'site_icon', 'site_logo', 'woocommerce_placeholder_image' ) as $option ) {
			if ( (string) $aid === (string) get_option( $option ) ) {
				return false;
			}
		}
		return (int) get_theme_mod( 'custom_logo' ) !== $aid;
	}

	/**
	 * Moves all files of an unused attachment to the Trash and deletes the attachment.
	 *
	 * @param int   $run_id  Run.
	 * @param int   $scan_id Scan.
	 * @param array $row     Primary file row.
	 * @return int|WP_Error Bytes moved.
	 */
	private static function remove_attachment( int $run_id, int $scan_id, array $row ) {
		global $wpdb;
		$aid  = (int) $row['attachment_id'];
		$post = get_post( $aid );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			Usage_Store::set_status( $scan_id, $aid, 0, 'removed' );
			return new WP_Error( 'wpmig_skip', 'gone' );
		}
		if ( ! self::still_unused( $aid ) ) {
			return new WP_Error( 'wpmig_skip', 'in_use' );
		}

		// Every file: the current metadata, plus files the scan linked to the image.
		$rels = array_keys( Usage_Scanner::attachment_files( $aid ) );
		foreach ( Usage_Store::attachment_files( $scan_id, $aid ) as $file ) {
			$rels[] = (string) $file['rel'];
		}
		$files = array();
		foreach ( array_unique( $rels ) as $rel ) {
			if ( Path_Guard::validate_rel( $rel ) && Path_Guard::exists( 'uploads', $rel ) ) {
				$files[ $rel ] = Path_Guard::size( 'uploads', $rel );
			}
		}
		// A file shared with another attachment would break that one (and WordPress would delete it).
		if ( $files && Usage_Store::shared_with_other( $scan_id, $aid, array_keys( $files ) ) ) {
			return new WP_Error( 'wpmig_skip', 'shared' );
		}

		$snapshot = self::snapshot( $aid );
		if ( '' === $snapshot ) {
			return new WP_Error( 'wpmig_snapshot', __( 'Could not save the image record.', 'webp-migrator' ) );
		}
		$record = self::insert_row(
			array(
				'run_id'        => $run_id,
				'attachment_id' => $aid,
				'role'          => 'record',
				'rel'           => (string) $row['rel'],
				'snapshot'      => $snapshot,
				'status'        => 'pending',
			)
		);
		if ( ! $record ) {
			return new WP_Error( 'wpmig_db', __( 'Could not record the removal.', 'webp-migrator' ) );
		}

		$moved = array();
		$bytes = 0;
		foreach ( $files as $rel => $size ) {
			$trash_rel = Path_Guard::trash_rel_for( $run_id, (string) $rel );
			$result    = Path_Guard::move_to_trash( (string) $rel, $trash_rel );
			if ( is_wp_error( $result ) ) {
				// Put back what was moved; the image stays as it was.
				foreach ( $moved as $done_rel => $done_trash ) {
					Path_Guard::restore_from_trash( $done_trash, $done_rel );
				}
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE run_id = %d AND attachment_id = %d', self::table(), $run_id, $aid ) );
				return $result;
			}
			$moved[ $rel ] = $trash_rel;
			$bytes        += (int) $size;
			self::insert_row(
				array(
					'run_id'        => $run_id,
					'attachment_id' => $aid,
					'role'          => 'file',
					'rel'           => (string) $rel,
					'trash_rel'     => $trash_rel,
					'bytes'         => (int) $size,
					'status'        => 'trashed',
				)
			);
		}

		// Files are already in the Trash, so WordPress only removes the database record here.
		wp_delete_attachment( $aid, true );
		if ( get_post( $aid ) ) {
			foreach ( $moved as $done_rel => $done_trash ) {
				Path_Guard::restore_from_trash( $done_trash, $done_rel );
			}
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE run_id = %d AND attachment_id = %d', self::table(), $run_id, $aid ) );
			return new WP_Error( 'wpmig_delete', __( 'WordPress did not delete the attachment.', 'webp-migrator' ) );
		}
		self::update_row( $record, array( 'status' => 'trashed', 'bytes' => $bytes ) );
		Usage_Store::set_status( $scan_id, $aid, 0, 'removed' );
		return $bytes;
	}

	/**
	 * Moves an unused file that belongs to no attachment to the Trash.
	 *
	 * @param int   $run_id  Run.
	 * @param int   $scan_id Scan.
	 * @param array $row     File row.
	 * @return int|WP_Error Bytes moved.
	 */
	private static function remove_file( int $run_id, int $scan_id, array $row ) {
		global $wpdb;
		$rel = (string) $row['rel'];
		if ( ! Path_Guard::validate_rel( $rel ) || ! Path_Guard::exists( 'uploads', $rel ) ) {
			Usage_Store::set_status( $scan_id, 0, (int) $row['id'], 'removed' );
			return new WP_Error( 'wpmig_skip', 'gone' );
		}
		// Uploaded to the Media Library after the scan?
		$owner = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $rel ) );
		if ( $owner ) {
			return new WP_Error( 'wpmig_skip', 'registered' );
		}
		$size      = Path_Guard::size( 'uploads', $rel );
		$trash_rel = Path_Guard::trash_rel_for( $run_id, $rel );
		$result    = Path_Guard::move_to_trash( $rel, $trash_rel );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::insert_row(
			array(
				'run_id'    => $run_id,
				'role'      => 'unregistered',
				'rel'       => $rel,
				'trash_rel' => $trash_rel,
				'bytes'     => $size,
				'status'    => 'trashed',
			)
		);
		Usage_Store::set_status( $scan_id, 0, (int) $row['id'], 'removed' );
		return $size;
	}

	/**
	 * JSON snapshot of an attachment's database record. String values are base64-encoded,
	 * so any bytes survive JSON.
	 *
	 * @param int $aid Attachment.
	 * @return string '' on failure.
	 */
	public static function snapshot( int $aid ): string {
		global $wpdb;
		$post = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $aid ), ARRAY_A );
		if ( ! is_array( $post ) ) {
			return '';
		}
		$meta  = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id ASC", $aid ), ARRAY_A );
		$terms = $wpdb->get_col( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id = %d", $aid ) );
		$enc   = static function ( array $row ): array {
			$out = array();
			foreach ( $row as $key => $value ) {
				$out[ $key ] = null === $value ? null : base64_encode( (string) $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- lossless storage.
			}
			return $out;
		};
		$data  = array(
			'post'  => $enc( $post ),
			'meta'  => array_map( $enc, (array) $meta ),
			'terms' => array_map( 'intval', (array) $terms ),
		);
		return (string) wp_json_encode( $data );
	}

	/* ---------------------------------------------------------------------
	 * Restoring
	 * ------------------------------------------------------------------- */

	/**
	 * Step "restore_removed": one batch of images or files.
	 *
	 * @param int   $run_id    Run.
	 * @param array $state     Step state.
	 * @param float $deadline  Deadline.
	 * @param array $run_state Run state (removal_run).
	 * @return bool Done.
	 */
	public static function restore_step( int $run_id, array &$state, float $deadline, array $run_state ): bool {
		global $wpdb;
		$removal = (int) ( $run_state['removal_run'] ?? 0 );
		$table   = self::table();
		if ( ! isset( $state['total'] ) ) {
			$state = array(
				'total'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE run_id = %d AND status IN ('trashed','pending') AND role IN ('record','unregistered')", $table, $removal ) ),
				'done'     => 0,
				'restored' => 0,
				'failed'   => 0,
				'cursor'   => 0,
			);
		}
		while ( true ) {
			if ( Runner::out_of_budget( $deadline ) ) {
				return false;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE run_id = %d AND id > %d AND status IN ('trashed','pending') AND role IN ('record','unregistered') ORDER BY id ASC LIMIT %d", $table, $removal, (int) $state['cursor'], self::BATCH ), ARRAY_A );
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$state['cursor'] = (int) $row['id'];
				++$state['done'];
				$result = 'record' === $row['role'] ? self::restore_attachment( $row ) : self::restore_file( $row );
				if ( is_wp_error( $result ) ) {
					++$state['failed'];
					Logger::error(
						'cleanup_restore_failed',
						/* translators: 1: file, 2: error. */
						sprintf( __( 'Could not restore %1$s: %2$s', 'webp-migrator' ), (string) $row['rel'], $result->get_error_message() ),
						array(),
						$run_id,
						(int) $row['attachment_id']
					);
					continue;
				}
				++$state['restored'];
			}
		}
		$scan_id = Usage_Store::latest_id();
		if ( $scan_id ) {
			Usage_Store::refresh_counts( $scan_id );
		}
		Logger::info(
			'cleanup_restore_done',
			/* translators: 1: restored, 2: failed. */
			sprintf( __( 'Restore finished: %1$d images and files restored, %2$d failed.', 'webp-migrator' ), (int) $state['restored'], (int) $state['failed'] ),
			array(),
			$run_id
		);
		return true;
	}

	/**
	 * Restores one attachment: files first, then its database record (same ID).
	 *
	 * @param array $record Record row.
	 * @return true|WP_Error
	 */
	private static function restore_attachment( array $record ) {
		global $wpdb;
		$aid   = (int) $record['attachment_id'];
		$files = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE run_id = %d AND attachment_id = %d AND role = 'file' AND status = 'trashed'", self::table(), (int) $record['run_id'], $aid ), ARRAY_A );
		$back  = array();
		foreach ( (array) $files as $file ) {
			$result = Path_Guard::restore_from_trash( (string) $file['trash_rel'], (string) $file['rel'] );
			if ( is_wp_error( $result ) ) {
				foreach ( $back as $done ) {
					Path_Guard::move_to_trash( (string) $done['rel'], (string) $done['trash_rel'] );
				}
				return $result;
			}
			$back[] = $file;
		}

		if ( ! get_post( $aid ) ) {
			$inserted = self::insert_snapshot( $aid, (string) $record['snapshot'] );
			if ( is_wp_error( $inserted ) ) {
				foreach ( $back as $done ) {
					Path_Guard::move_to_trash( (string) $done['rel'], (string) $done['trash_rel'] );
				}
				return $inserted;
			}
		}
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'restored', updated_at = %s WHERE run_id = %d AND attachment_id = %d AND status IN ('trashed','pending')", self::table(), Repository::now(), (int) $record['run_id'], $aid ) );
		$scan_id = Usage_Store::latest_id();
		if ( $scan_id ) {
			Usage_Store::set_status( $scan_id, $aid, 0, 'unused', 'removed' );
		}
		return true;
	}

	/**
	 * Re-creates an attachment from its snapshot, with the same ID.
	 *
	 * @param int    $aid      Attachment ID.
	 * @param string $snapshot JSON snapshot.
	 * @return true|WP_Error
	 */
	private static function insert_snapshot( int $aid, string $snapshot ) {
		global $wpdb;
		$data = json_decode( $snapshot, true );
		if ( ! is_array( $data ) || ! is_array( $data['post'] ?? null ) ) {
			return new WP_Error( 'wpmig_snapshot', __( 'The saved image record is damaged.', 'webp-migrator' ) );
		}
		$dec  = static function ( array $row ): array {
			$out = array();
			foreach ( $row as $key => $value ) {
				$out[ (string) $key ] = null === $value ? null : base64_decode( (string) $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- lossless storage.
			}
			return $out;
		};
		$post = $dec( $data['post'] );
		if ( (int) ( $post['ID'] ?? 0 ) !== $aid || 'attachment' !== ( $post['post_type'] ?? '' ) || in_array( false, $post, true ) ) {
			return new WP_Error( 'wpmig_snapshot', __( 'The saved image record is damaged.', 'webp-migrator' ) );
		}
		$columns = array_flip( (array) $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->posts}" ) );
		$post    = array_intersect_key( $post, $columns );
		if ( false === $wpdb->insert( $wpdb->posts, $post ) ) {
			return new WP_Error( 'wpmig_db', __( 'Could not re-create the image record (is its ID used by another post now?).', 'webp-migrator' ) );
		}
		foreach ( (array) ( $data['meta'] ?? array() ) as $meta ) {
			$meta = $dec( (array) $meta );
			if ( is_string( $meta['meta_key'] ?? null ) ) {
				$wpdb->insert(
					$wpdb->postmeta,
					array(
						'post_id'    => $aid,
						'meta_key'   => $meta['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
						'meta_value' => (string) $meta['meta_value'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value
					),
					array( '%d', '%s', '%s' )
				);
			}
		}
		$by_tax = array();
		foreach ( (array) ( $data['terms'] ?? array() ) as $tt_id ) {
			$tt_id    = (int) $tt_id;
			$taxonomy = $wpdb->get_var( $wpdb->prepare( "SELECT taxonomy FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $tt_id ) );
			if ( ! $taxonomy ) {
				continue; // The term was deleted meanwhile.
			}
			$wpdb->insert(
				$wpdb->term_relationships,
				array(
					'object_id'        => $aid,
					'term_taxonomy_id' => $tt_id,
				),
				array( '%d', '%d' )
			);
			$by_tax[ (string) $taxonomy ][] = $tt_id;
		}
		foreach ( $by_tax as $taxonomy => $tt_ids ) {
			wp_update_term_count_now( $tt_ids, $taxonomy );
		}
		clean_post_cache( $aid );
		return true;
	}

	/**
	 * Restores one file that belongs to no attachment.
	 *
	 * @param array $row Row.
	 * @return true|WP_Error
	 */
	private static function restore_file( array $row ) {
		$result = Path_Guard::restore_from_trash( (string) $row['trash_rel'], (string) $row['rel'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::update_row( (int) $row['id'], array( 'status' => 'restored' ) );
		$scan_id = Usage_Store::latest_id();
		if ( $scan_id ) {
			Usage_Store::set_status_by_rel( $scan_id, (string) $row['rel'], 'unused', 'removed' );
		}
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Trash groups
	 * ------------------------------------------------------------------- */

	/**
	 * Removal groups in the Trash, in the same shape as Trash::groups().
	 */
	public static function groups(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT run_id, SUM(role <> 'record') AS files, SUM(role = 'record') AS images, SUM(role = 'unregistered') AS stray, SUM(IF(role = 'record', 0, bytes)) AS bytes, MIN(trashed_at) AS trashed_at FROM %i WHERE status = 'trashed' GROUP BY run_id ORDER BY run_id DESC",
				self::table()
			),
			ARRAY_A
		);
		$days = (int) Settings::get( 'trash_retention_days' );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$trashed = strtotime( (string) $row['trashed_at'] . ' UTC' );
			$out[]   = array(
				'kind'       => 'removed',
				'run_id'     => (int) $row['run_id'],
				'files'      => (int) $row['files'],
				'images'     => (int) $row['images'],
				'stray'      => (int) $row['stray'],
				'bytes'      => (int) $row['bytes'],
				'trashed_at' => (string) $row['trashed_at'],
				'purge'      => ( $days > 0 && $trashed ) ? $trashed + $days * DAY_IN_SECONDS : 0,
			);
		}
		return $out;
	}

	/**
	 * Bytes of removed files in the Trash.
	 */
	public static function size(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(bytes) FROM %i WHERE status = 'trashed' AND role <> 'record'", self::table() ) );
	}

	/**
	 * Whether a run is a removal with files in the Trash.
	 *
	 * @param int $run_id Run.
	 */
	public static function is_group( int $run_id ): bool {
		global $wpdb;
		return $run_id > 0 && (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE run_id = %d LIMIT 1', self::table(), $run_id ) );
	}

	/**
	 * Permanently deletes removed files (one group or all). Their images can no longer be restored.
	 *
	 * @param int|null $run_id Run, or null for every group.
	 * @return int Files deleted.
	 */
	public static function delete( ?int $run_id ): int {
		global $wpdb;
		$table = self::table();
		if ( null === $run_id ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, run_id, role, trash_rel FROM %i WHERE status = 'trashed'", $table ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, run_id, role, trash_rel FROM %i WHERE status = 'trashed' AND run_id = %d", $table, $run_id ), ARRAY_A );
		}
		$count = 0;
		foreach ( (array) $rows as $row ) {
			if ( 'record' !== $row['role'] ) {
				if ( is_wp_error( Path_Guard::delete_trashed( (string) $row['trash_rel'] ) ) ) {
					continue;
				}
				++$count;
			}
			self::update_row(
				(int) $row['id'],
				array(
					'status'   => 'purged',
					'snapshot' => '',
				)
			);
		}
		if ( $count ) {
			Logger::info(
				'trash_deleted',
				/* translators: %d: number of files. */
				sprintf( _n( 'Permanently deleted %d removed file from the trash.', 'Permanently deleted %d removed files from the trash.', $count, 'webp-migrator' ), $count ),
				array(),
				(int) $run_id
			);
		}
		return $count;
	}

	/* ---------------------------------------------------------------------
	 * Rows
	 * ------------------------------------------------------------------- */

	/**
	 * Inserts a row.
	 *
	 * @param array $data Columns.
	 * @return int Row ID (0 on failure).
	 */
	private static function insert_row( array $data ): int {
		global $wpdb;
		$now = Repository::now();
		$row = array_merge(
			array(
				'run_id'        => 0,
				'attachment_id' => 0,
				'role'          => '',
				'rel'           => '',
				'trash_rel'     => '',
				'bytes'         => 0,
				'snapshot'      => '',
				'status'        => '',
				'trashed_at'    => $now,
				'updated_at'    => $now,
			),
			$data
		);
		$ok  = $wpdb->insert( self::table(), $row, array( '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ) );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Updates a row.
	 *
	 * @param int   $id   Row ID.
	 * @param array $data Columns.
	 */
	private static function update_row( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = Repository::now();
		$formats            = array();
		foreach ( $data as $value ) {
			$formats[] = is_int( $value ) ? '%d' : '%s';
		}
		$wpdb->update( self::table(), $data, array( 'id' => $id ), $formats, array( '%d' ) );
	}

	/* ---------------------------------------------------------------------
	 * Progress
	 * ------------------------------------------------------------------- */

	/**
	 * Progress of a removal or restore step.
	 *
	 * @param array $state State.
	 * @return array{done:int,total:int}
	 */
	public static function progress( array $state ): array {
		return array(
			'done'  => (int) ( $state['done'] ?? 0 ),
			'total' => (int) ( $state['total'] ?? 0 ),
		);
	}
}
