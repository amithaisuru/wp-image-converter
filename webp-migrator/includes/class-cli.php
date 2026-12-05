<?php
/**
 * WP-CLI commands.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Manage WebP migrations.
 */
final class CLI {

	/**
	 * Shows the environment check.
	 *
	 * ## EXAMPLES
	 *
	 *     wp webp-migrator check
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function check( $args, $assoc_args ) {
		$check = Environment::check();
		foreach ( array( 'blockers' => 'BLOCKER', 'warnings' => 'WARNING', 'info' => 'INFO' ) as $key => $label ) {
			foreach ( $check[ $key ] as $entry ) {
				WP_CLI::line( $label . ': ' . $entry['message'] );
			}
		}
		if ( $check['blockers'] ) {
			WP_CLI::error( 'The run cannot start.' );
		}
		WP_CLI::success( 'Ready.' );
	}

	/**
	 * Starts a migration.
	 *
	 * ## OPTIONS
	 *
	 * [--auto]
	 * : Continue automatically up to verification (skip the preview pause).
	 *
	 * [--yes]
	 * : Confirm that you have a backup.
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function start( $args, $assoc_args ) {
		WP_CLI::confirm( 'Do you have a current backup of the database and the uploads folder?', $assoc_args );
		$run_id = Runner::start_migration( ! empty( $assoc_args['auto'] ) );
		if ( is_wp_error( $run_id ) ) {
			WP_CLI::error( $run_id->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Run #%d started. Process it with "wp webp-migrator run".', $run_id ) );
	}

	/**
	 * Processes the active run until it finishes or waits for input.
	 *
	 * ## OPTIONS
	 *
	 * [--continue]
	 * : Apply replacements automatically when the preview is ready.
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function run( $args, $assoc_args ) {
		$last_log = 0;
		while ( true ) {
			$run = Repository::get_active_run();
			if ( ! $run ) {
				WP_CLI::success( 'No active run.' );
				return;
			}
			if ( 'awaiting' === $run['status'] ) {
				if ( 'replace' === $run['step'] && ! empty( $assoc_args['continue'] ) ) {
					Runner::proceed( (int) $run['id'] );
					continue;
				}
				WP_CLI::line( (string) $run['message'] );
				WP_CLI::success( sprintf( 'Run #%d is waiting at step "%s". Use "wp webp-migrator continue" or "wp webp-migrator trash".', $run['id'], $run['step'] ) );
				return;
			}
			if ( 'paused' === $run['status'] ) {
				WP_CLI::warning( sprintf( 'Run #%d is paused. Use "wp webp-migrator resume".', $run['id'] ) );
				return;
			}
			$result = Runner::tick( 60 );
			foreach ( Logger::recent( (int) $run['id'], $last_log, 100 ) as $entry ) {
				$last_log = (int) $entry['id'];
				WP_CLI::line( '[' . $entry['level'] . '] ' . $entry['message'] );
			}
			if ( 'locked' === $result ) {
				WP_CLI::line( 'Another process holds the lock; waiting…' );
				sleep( 5 );
			}
			$fresh = Repository::get_run( (int) $run['id'] );
			if ( $fresh && in_array( $fresh['status'], array( 'completed', 'cancelled', 'failed' ), true ) ) {
				WP_CLI::success( sprintf( 'Run #%d %s.', $fresh['id'], $fresh['status'] ) );
				return;
			}
		}
	}

	/**
	 * Shows the status of the active or latest run.
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function status( $args, $assoc_args ) {
		$run = Repository::get_active_run() ?: Repository::latest_run();
		if ( ! $run ) {
			WP_CLI::line( 'No runs yet.' );
			return;
		}
		$payload = Runner::status_payload( $run );
		WP_CLI::line( sprintf( 'Run #%d (%s): %s, step %s', $run['id'], $run['type'], $run['status'], $run['step'] ) );
		$rows = array();
		foreach ( $payload['steps'] as $step ) {
			$rows[] = array(
				'step'     => $step['label'],
				'state'    => $step['state'],
				'progress' => $step['done'] . '/' . $step['total'],
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'step', 'state', 'progress' ) );
		$counts = array();
		foreach ( Repository::status_counts() as $status => $n ) {
			$counts[] = array(
				'status' => $status,
				'images' => $n,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $counts, array( 'status', 'images' ) );
	}

	/**
	 * Pauses the active run.
	 */
	public function pause() {
		$this->control( 'pause' );
	}

	/**
	 * Resumes the active run.
	 */
	public function resume() {
		$this->control( 'resume' );
	}

	/**
	 * Cancels the active run.
	 */
	public function cancel() {
		$this->control( 'cancel' );
	}

	/**
	 * Applies the replacements after the preview.
	 *
	 * @subcommand continue
	 */
	public function continue_() {
		$run = Repository::get_active_run();
		if ( ! $run || 'awaiting' !== $run['status'] || 'replace' !== $run['step'] ) {
			WP_CLI::error( 'No run is waiting for the replacement step.' );
		}
		Runner::proceed( (int) $run['id'] );
		WP_CLI::success( 'Continuing. Run "wp webp-migrator run".' );
	}

	/**
	 * Moves originals of verified images to the Trash (explicit confirmation).
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function trash( $args, $assoc_args ) {
		$run = Repository::get_active_run();
		if ( ! $run || 'awaiting' !== $run['status'] || 'trash' !== $run['step'] ) {
			WP_CLI::error( 'No run is waiting for the trash step.' );
		}
		WP_CLI::confirm( 'Move the originals of verified images to the plugin Trash?', $assoc_args );
		Runner::proceed( (int) $run['id'] );
		$this->run( array(), array() );
	}

	/**
	 * Finishes a run waiting at the trash step, keeping the originals.
	 */
	public function finish() {
		$run = Repository::get_active_run();
		if ( ! $run || ! Runner::finish( (int) $run['id'] ) ) {
			WP_CLI::error( 'No run is waiting for the trash step.' );
		}
		WP_CLI::success( 'Finished.' );
	}

	/**
	 * Compares every converted WebP with its original and lists damaged ones.
	 *
	 * Only files whose original is still in the uploads folder can be checked.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : "table" (default) or "ids" (space-separated attachment IDs, for `rollback`).
	 *
	 * ## EXAMPLES
	 *
	 *     wp webp-migrator check-images
	 *     wp webp-migrator rollback $(wp webp-migrator check-images --format=ids)
	 *
	 * @subcommand check-images
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function check_images( $args, $assoc_args ) {
		global $wpdb;
		$ids_only = 'ids' === ( $assoc_args['format'] ?? 'table' );
		$table    = Repository::table( 'files' );
		$after    = 0;
		$checked  = 0;
		$no_check = 0;
		$broken   = array();
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, attachment_id, old_rel, new_rel FROM %i WHERE status = 'converted' AND created_by_plugin = 1 AND id > %d ORDER BY id ASC LIMIT 200", $table, $after ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$after = (int) $row['id'];
				$src   = Path_Guard::readable( 'uploads', (string) $row['old_rel'] );
				$dst   = Path_Guard::readable( 'uploads', (string) $row['new_rel'] );
				$mime  = is_wp_error( $src ) ? '' : Image_Inspector::detect_mime( $src );
				$bytes = is_wp_error( $dst ) || '' === $mime ? false : file_get_contents( $dst ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$score = false === $bytes ? null : Pixel_Check::score( $src, $mime, $bytes );
				if ( null === $score ) {
					++$no_check;
					continue;
				}
				++$checked;
				if ( $score['row'] > Pixel_Check::MAX_ROW_ERROR || $score['mean'] > Pixel_Check::MAX_MEAN_ERROR ) {
					$broken[] = array(
						'attachment' => (int) $row['attachment_id'],
						'file'       => (string) $row['new_rel'],
						'worst_row'  => round( $score['row'], 3 ),
						'mean'       => round( $score['mean'], 3 ),
					);
				}
			}
		} while ( $rows );

		$aids = array_values( array_unique( wp_list_pluck( $broken, 'attachment' ) ) );
		if ( $ids_only ) {
			WP_CLI::line( implode( ' ', $aids ) );
			return;
		}
		if ( $broken ) {
			WP_CLI\Utils\format_items( 'table', $broken, array( 'attachment', 'file', 'worst_row', 'mean' ) );
		}
		WP_CLI::line( sprintf( 'Checked %d files, %d could not be checked (original or WebP missing).', $checked, $no_check ) );
		if ( $broken ) {
			WP_CLI::warning( sprintf( '%d damaged files in %d images: %s', count( $broken ), count( $aids ), implode( ' ', $aids ) ) );
			return;
		}
		WP_CLI::success( 'No damaged WebP files found.' );
	}

	/**
	 * Rolls back attachments.
	 *
	 * ## OPTIONS
	 *
	 * <attachment-id>...
	 * : Attachment IDs.
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function rollback( $args, $assoc_args ) {
		$items = Repository::get_items_by_attachments( array_map( 'absint', $args ) );
		$run   = Runner::start_rollback( wp_list_pluck( $items, 'id' ) );
		if ( is_wp_error( $run ) ) {
			WP_CLI::error( $run->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Rollback run #%d started.', $run ) );
		$this->run( array(), array() );
	}

	/**
	 * Media usage: finds which images are used on the site and where. Read-only.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : What to do.
	 * ---
	 * options:
	 *   - scan
	 *   - list
	 *   - where
	 *   - remove
	 *   - restore
	 * ---
	 *
	 * [<id>]
	 * : Attachment ID (for "where"), or the run ID of a removal (for "restore").
	 *
	 * [--file=<file-id>]
	 * : For "where": a file ID from "list", for files that are not in the Media Library.
	 *
	 * [--ids=<file-ids>]
	 * : For "remove": comma-separated file IDs from "list". Without it, everything in --status is removed.
	 *
	 * [--yes]
	 * : For "remove": do not ask for confirmation.
	 *
	 * [--status=<status>]
	 * : For "list": Media Library images: unused (default), weak, used, all; files not in the Media Library: stray (unused), stray_weak, stray_used, stray_all; or removed.
	 * For "remove": unused (Media Library images), stray (files not in the Media Library), or both as "unused,stray".
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp webp-migrator usage scan
	 *     wp webp-migrator usage list --status=unused --format=csv
	 *     wp webp-migrator usage list --status=stray
	 *     wp webp-migrator usage where 123
	 *     wp webp-migrator usage remove --status=stray
	 *     wp webp-migrator usage remove --status=unused --ids=12,15
	 *     wp webp-migrator usage restore 42
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function usage( $args, $assoc_args ) {
		$action = (string) ( $args[0] ?? '' );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'scan' === $action ) {
			$run_id = Runner::start_usage_scan();
			if ( is_wp_error( $run_id ) ) {
				WP_CLI::error( $run_id->get_error_message() );
			}
			WP_CLI::line( sprintf( 'Media usage scan #%d started.', $run_id ) );
			$this->run( array(), array() );
			return;
		}
		if ( 'restore' === $action ) {
			$run_id = Usage_Cleanup::start_restore( absint( $args[1] ?? 0 ) );
			if ( is_wp_error( $run_id ) ) {
				WP_CLI::error( $run_id->get_error_message() );
			}
			WP_CLI::line( sprintf( 'Restore run #%d started.', $run_id ) );
			$this->run( array(), array() );
			return;
		}
		if ( 'remove' === $action ) {
			$views = Usage_Cleanup::clean_views( explode( ',', (string) ( $assoc_args['status'] ?? 'unused' ) ) );
			if ( ! $views ) {
				WP_CLI::error( 'For "remove", --status must be unused, stray or unused,stray.' );
			}
			$ids = isset( $assoc_args['ids'] ) ? Usage_Cleanup::clean_ids( explode( ',', (string) $assoc_args['ids'] ) ) : array();
			if ( isset( $assoc_args['ids'] ) && ! $ids ) {
				WP_CLI::error( 'No valid IDs in --ids.' );
			}
			$parts = array();
			foreach ( $views as $view ) {
				$one     = Usage_Cleanup::preview( array( $view ), $ids, 0 );
				$parts[] = sprintf( 'unused' === $view ? '%d Media Library images (%s)' : '%d files not in the Media Library (%s)', $one['count'], size_format( $one['bytes'], 1 ) ?: '0 B' );
			}
			$preview = Usage_Cleanup::preview( $views, $ids, 0 );
			if ( ! $preview['count'] ) {
				WP_CLI::error( 'Nothing to remove. Use --status=unused, --status=stray or --status=unused,stray after a scan.' );
			}
			WP_CLI::confirm( sprintf( 'Move %s to the plugin Trash?', implode( ' and ', $parts ) ), $assoc_args );
			$run_id = Usage_Cleanup::start( $views, $ids );
			if ( is_wp_error( $run_id ) ) {
				WP_CLI::error( $run_id->get_error_message() );
			}
			$this->run( array(), array() );
			return;
		}

		$scan_id = Usage_Store::latest_id();
		if ( ! $scan_id ) {
			WP_CLI::error( 'No completed media usage scan. Run "wp webp-migrator usage scan" first.' );
		}

		if ( 'list' === $action ) {
			global $wpdb;
			$status = (string) ( $assoc_args['status'] ?? 'unused' );
			if ( ! isset( Usage_Store::VIEWS[ $status ] ) ) {
				WP_CLI::error( 'Unknown status.' );
			}
			list( $where, $where_args ) = Usage_Store::view_where( $scan_id, $status );
			$items = array();
			$last  = 0;
			do {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} AND id > %d ORDER BY id ASC LIMIT 1000", array_merge( array( Usage_Store::files_table() ), $where_args, array( $last ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- constant fragments.
				foreach ( (array) $rows as $row ) {
					$last    = (int) $row['id'];
					$items[] = array(
						'file_id'       => (int) $row['id'],
						'file'          => (string) $row['rel'],
						'attachment_id' => (int) $row['attachment_id'],
						'status'        => (string) $row['status'],
						'places'        => (int) $row['ref_count'],
						'bytes'         => (int) $row['group_bytes'],
						'files'         => (int) $row['group_files'],
					);
				}
			} while ( $rows );
			WP_CLI\Utils\format_items( $format, $items, array( 'file_id', 'file', 'attachment_id', 'status', 'places', 'bytes', 'files' ) );
			return;
		}

		if ( 'where' === $action ) {
			$aid = absint( $args[1] ?? 0 );
			$fid = absint( $assoc_args['file'] ?? 0 );
			$row = null;
			if ( ! $aid && $fid ) {
				$row = Usage_Store::file( $scan_id, $fid );
				$aid = $row ? (int) $row['attachment_id'] : 0;
			}
			if ( $aid ) {
				$row = Usage_Store::primary_for_attachment( $scan_id, $aid );
			}
			if ( ! $row ) {
				WP_CLI::error( 'Not found in the latest scan. Give an attachment ID, or --file=<file-id> from "usage list".' );
			}
			WP_CLI::line( sprintf( '%s: %s', $row['rel'], $row['status'] ) );
			$groups = Usage_Store::group_by_location( Usage_Store::usages( $scan_id, $aid, $aid ? 0 : (int) $row['id'] ) );
			$items  = array();
			foreach ( $groups as $group ) {
				$where = (string) $group['object_type'];
				if ( $group['object_id'] ) {
					$where .= ' #' . $group['object_id'];
				}
				if ( '' !== $group['object_ref'] ) {
					$where .= ' ' . $group['object_ref'];
				}
				$items[] = array(
					'location' => trim( $where ),
					'field'    => trim( $group['table_name'] . ( '' !== $group['column_name'] ? '.' . $group['column_name'] : '' ) . ( '' !== $group['pk_value'] ? ' #' . $group['pk_value'] : '' ) ),
					'how'      => implode( ',', array_keys( $group['rules'] ) ),
					'context'  => $group['context'],
					'count'    => $group['count'],
					'detail'   => $group['detail'],
				);
			}
			WP_CLI\Utils\format_items( $format, $items, array( 'location', 'field', 'how', 'context', 'count', 'detail' ) );
			return;
		}
		WP_CLI::error( 'Unknown action. Use scan, list, where, remove or restore.' );
	}

	/**
	 * Applies a control action to the active run.
	 *
	 * @param string $action Action.
	 */
	private function control( string $action ) {
		$run = Repository::get_active_run();
		if ( ! $run ) {
			WP_CLI::error( 'No active run.' );
		}
		$ok = false;
		switch ( $action ) {
			case 'pause':
				$ok = Runner::pause( (int) $run['id'] );
				break;
			case 'resume':
				$ok = Runner::resume( (int) $run['id'] );
				break;
			case 'cancel':
				$ok = Runner::cancel( (int) $run['id'] );
				break;
		}
		if ( ! $ok ) {
			WP_CLI::error( sprintf( 'Could not %s run #%d (status: %s).', $action, $run['id'], $run['status'] ) );
		}
		WP_CLI::success( sprintf( 'Run #%d: %s.', $run['id'], $action ) );
	}
}
