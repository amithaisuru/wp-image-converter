<?php
/**
 * Form handlers. Every handler checks the capability and a nonce.
 * Requests reference images by numeric ID only; file paths are never accepted.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator\Admin;

use WebPMigrator\Installer;
use WebPMigrator\Labels;
use WebPMigrator\Logger;
use WebPMigrator\Repository;
use WebPMigrator\Rollback;
use WebPMigrator\Runner;
use WebPMigrator\Trash;
use WebPMigrator\Usage_Cleanup;
use WebPMigrator\Usage_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Admin actions.
 */
final class Actions {

	const CONFIRM_WORD = 'DELETE';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		$handlers = array(
			'wpmig_start'          => 'start',
			'wpmig_control'        => 'control',
			'wpmig_rollback'       => 'rollback',
			'wpmig_trash_restore'  => 'trash_restore',
			'wpmig_trash_delete'   => 'trash_delete',
			'wpmig_trash_empty'    => 'trash_empty',
			'wpmig_export'         => 'export',
			'wpmig_retry_review'   => 'retry_review',
			'wpmig_exclude'        => 'exclude_attachment',
			'wpmig_usage_start'    => 'usage_start',
			'wpmig_usage_export'   => 'usage_export',
			'wpmig_usage_remove'   => 'usage_remove',
		);
		foreach ( $handlers as $action => $method ) {
			add_action( 'admin_post_' . $action, array( __CLASS__, $method ) );
		}
	}

	/**
	 * Capability + nonce check.
	 *
	 * @param string $nonce_action Nonce action.
	 */
	private static function guard( string $nonce_action ): void {
		if ( ! current_user_can( Installer::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'webp-migrator' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce_action );
	}

	/**
	 * Reads a non-negative integer from POST.
	 *
	 * @param string $key Key.
	 */
	private static function post_int( string $key ): int {
		return isset( $_POST[ $key ] ) ? absint( wp_unslash( $_POST[ $key ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
	}

	/**
	 * Reads a key from POST, limited to a whitelist.
	 *
	 * @param string $key     Key.
	 * @param array  $allowed Allowed values.
	 */
	private static function post_choice( string $key, array $allowed ): string {
		$value = isset( $_POST[ $key ] ) ? sanitize_key( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		return in_array( $value, $allowed, true ) ? $value : '';
	}

	/**
	 * Whether the typed confirmation matches.
	 */
	private static function confirmed(): bool {
		$typed = isset( $_POST['wpmig_confirm'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['wpmig_confirm'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		return self::CONFIRM_WORD === $typed;
	}

	/**
	 * Redirects to a plugin page.
	 *
	 * @param string $page Page key.
	 * @param array  $args Args.
	 */
	private static function back( string $page, array $args = array() ): void {
		wp_safe_redirect( Admin::url( $page, $args ) );
		exit;
	}

	/**
	 * Integer IDs from a request array.
	 *
	 * @param string $key Key.
	 */
	private static function request_ids( string $key ): array {
		$raw = isset( $_REQUEST[ $key ] ) ? wp_unslash( $_REQUEST[ $key ] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified by caller; cast to int below.
		$raw = is_array( $raw ) ? $raw : array( $raw );
		return array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Runs
	 * ------------------------------------------------------------------- */

	/**
	 * Starts a migration.
	 */
	public static function start(): void {
		self::guard( 'wpmig_start' );
		if ( empty( $_POST['wpmig_backup'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
			Admin::flash( 'error', __( 'Please confirm that you have a backup before starting.', 'webp-migrator' ) );
			self::back( 'migration' );
		}
		$auto   = ! empty( $_POST['wpmig_auto'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$run_id = Runner::start_migration( $auto );
		if ( is_wp_error( $run_id ) ) {
			Admin::flash( 'error', $run_id->get_error_message() );
			self::back( 'migration' );
		}
		Admin::flash( 'success', __( 'Migration started. You can leave this page; it continues in the background.', 'webp-migrator' ) );
		self::back( 'migration', array( 'run' => $run_id ) );
	}

	/**
	 * Pause / resume / cancel / continue / trash / finish.
	 */
	public static function control(): void {
		self::guard( 'wpmig_control' );
		$run_id = self::post_int( 'run_id' );
		$op     = self::post_choice( 'op', array( 'pause', 'resume', 'cancel', 'proceed', 'trash', 'finish' ) );
		$run    = $run_id ? Repository::get_run( $run_id ) : null;
		if ( ! $run || '' === $op ) {
			self::back( 'migration' );
		}
		$ok = false;
		switch ( $op ) {
			case 'pause':
				$ok = Runner::pause( $run_id );
				break;
			case 'resume':
				$ok = Runner::resume( $run_id );
				break;
			case 'cancel':
				$ok = Runner::cancel( $run_id );
				break;
			case 'proceed':
				$ok = 'replace' === $run['step'] && Runner::proceed( $run_id );
				break;
			case 'trash':
				$ok = 'trash' === $run['step'] && Runner::proceed( $run_id );
				break;
			case 'finish':
				$ok = Runner::finish( $run_id );
				break;
		}
		if ( $ok ) {
			Admin::flash( 'success', __( 'Done.', 'webp-migrator' ) );
		} else {
			Admin::flash( 'error', __( 'That action is not possible in the run’s current state.', 'webp-migrator' ) );
		}
		if ( in_array( $run['type'], Runner::USAGE_TYPES, true ) ) {
			self::back( 'usage' );
		}
		self::back( 'migration', array( 'run' => $run_id ) );
	}

	/**
	 * Full rollback of one attachment (from the confirmation screen).
	 */
	public static function rollback(): void {
		$aid = self::post_int( 'attachment_id' );
		self::guard( 'wpmig_rollback_' . $aid );
		$item = $aid ? Repository::get_item_by_attachment( $aid ) : null;
		if ( ! $item ) {
			Admin::flash( 'error', __( 'This image has no conversion to roll back.', 'webp-migrator' ) );
			self::back( 'images' );
		}
		$run_id = Runner::start_rollback( array( (int) $item['id'] ) );
		if ( is_wp_error( $run_id ) ) {
			Admin::flash( 'error', $run_id->get_error_message() );
			self::back( 'images' );
		}
		Admin::flash( 'success', __( 'Rollback started.', 'webp-migrator' ) );
		self::back( 'migration', array( 'run' => $run_id ) );
	}

	/**
	 * Retry replacement for every image that needs review.
	 */
	public static function retry_review(): void {
		global $wpdb;
		self::guard( 'wpmig_retry_review' );
		$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'needs_review'", Repository::table( 'items' ) ) );
		$run_id = Runner::start_replacement_retry( array_map( 'intval', (array) $ids ) );
		if ( is_wp_error( $run_id ) ) {
			Admin::flash( 'error', $run_id->get_error_message() );
			self::back( 'reports' );
		}
		Admin::flash( 'success', __( 'Replacement retry started.', 'webp-migrator' ) );
		self::back( 'migration', array( 'run' => $run_id ) );
	}

	/**
	 * Excludes or includes one attachment (link from the attachment edit screen).
	 */
	public static function exclude_attachment(): void {
		$aid = isset( $_REQUEST['attachment_id'] ) ? absint( wp_unslash( $_REQUEST['attachment_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified in guard().
		self::guard( 'wpmig_exclude_' . $aid );
		$post = $aid ? get_post( $aid ) : null;
		if ( ! $post || 'attachment' !== $post->post_type ) {
			self::back( 'images' );
		}
		$item = Repository::get_item_by_attachment( $aid );
		if ( ! $item ) {
			Repository::insert_item(
				array(
					'attachment_id' => $aid,
					'status'        => 'excluded',
					'original_mime' => (string) $post->post_mime_type,
				)
			);
			Admin::flash( 'success', __( 'Image excluded from conversion.', 'webp-migrator' ) );
		} elseif ( 'excluded' === $item['status'] ) {
			Repository::update_item( (int) $item['id'], array( 'status' => 'pending' ) );
			Admin::flash( 'success', __( 'Image included again.', 'webp-migrator' ) );
		} elseif ( in_array( $item['status'], array( 'pending', 'failed', 'skipped', 'restored' ), true ) ) {
			Repository::update_item( (int) $item['id'], array( 'status' => 'excluded' ) );
			Admin::flash( 'success', __( 'Image excluded from conversion.', 'webp-migrator' ) );
		}
		$edit = get_edit_post_link( $aid, 'raw' );
		wp_safe_redirect( $edit ? $edit : Admin::url( 'images' ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Trash
	 * ------------------------------------------------------------------- */

	/**
	 * Restore a trash group (full rollback of its images).
	 */
	public static function trash_restore(): void {
		self::guard( 'wpmig_trash' );
		$run_id = self::post_int( 'run_id' );
		if ( Usage_Cleanup::is_group( $run_id ) ) {
			$result = Usage_Cleanup::start_restore( $run_id );
			if ( is_wp_error( $result ) ) {
				Admin::flash( 'error', $result->get_error_message() );
				self::back( 'trash' );
			}
			Admin::flash( 'success', __( 'Restore started. The images go back to the Media Library with their old IDs, and the files go back to their folders.', 'webp-migrator' ) );
			self::back( 'usage' );
		}
		$items  = Trash::restorable_items( $run_id );
		$result = $items ? Runner::start_rollback( $items ) : new \WP_Error( 'wpmig_none', __( 'Nothing in this group can be restored.', 'webp-migrator' ) );
		if ( is_wp_error( $result ) ) {
			Admin::flash( 'error', $result->get_error_message() );
			self::back( 'trash' );
		}
		Admin::flash( 'success', __( 'Restore started. Originals are moved back and references are reverted.', 'webp-migrator' ) );
		self::back( 'migration', array( 'run' => $result ) );
	}

	/**
	 * Permanently delete one trash group (typed confirmation).
	 */
	public static function trash_delete(): void {
		self::guard( 'wpmig_trash' );
		if ( ! self::confirmed() ) {
			Admin::flash( 'error', __( 'Type DELETE to confirm permanent deletion.', 'webp-migrator' ) );
			self::back( 'trash' );
		}
		$count = Trash::delete( self::post_int( 'run_id' ) );
		/* translators: %d: number of files. */
		Admin::flash( 'success', sprintf( _n( '%d file deleted permanently.', '%d files deleted permanently.', $count, 'webp-migrator' ), $count ) );
		self::back( 'trash' );
	}

	/**
	 * Empty the whole trash (typed confirmation).
	 */
	public static function trash_empty(): void {
		self::guard( 'wpmig_trash' );
		if ( ! self::confirmed() ) {
			Admin::flash( 'error', __( 'Type DELETE to confirm permanent deletion.', 'webp-migrator' ) );
			self::back( 'trash' );
		}
		$count = Trash::delete( null );
		/* translators: %d: number of files. */
		Admin::flash( 'success', sprintf( _n( '%d file deleted permanently.', '%d files deleted permanently.', $count, 'webp-migrator' ), $count ) );
		self::back( 'trash' );
	}

	/* ---------------------------------------------------------------------
	 * List table bulk actions (handled on page load, before output)
	 * ------------------------------------------------------------------- */

	/**
	 * Images page: bulk and row actions.
	 */
	public static function load_images(): void {
		if ( ! current_user_can( Installer::CAPABILITY ) ) {
			return;
		}
		$table  = new Images_Table();
		$action = sanitize_key( (string) $table->current_action() );
		if ( ! in_array( $action, array( 'retry', 'exclude', 'include', 'rollback', 'retry_replace', 'trash', 'force_trash' ), true ) ) {
			return;
		}
		$ids = self::request_ids( 'item' );
		if ( isset( $_GET['wpmig_item'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
			$one = absint( wp_unslash( $_GET['wpmig_item'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			check_admin_referer( 'wpmig_item_' . $action . '_' . $one );
			$ids = array( $one );
		} else {
			check_admin_referer( 'bulk-images' );
		}
		if ( ! $ids ) {
			return;
		}
		self::apply_item_action( $action, $ids, 'images' );
	}

	/**
	 * Applies an action to items.
	 *
	 * @param string $action Action.
	 * @param int[]  $ids    Item IDs.
	 * @param string $page   Page to return to.
	 */
	private static function apply_item_action( string $action, array $ids, string $page ): void {
		$items = Repository::get_items( $ids );
		$done  = 0;
		$back  = array();
		foreach ( array( 'status', 'mime', 's', 'paged', 'type' ) as $keep ) {
			if ( isset( $_REQUEST[ $keep ] ) && is_scalar( $_REQUEST[ $keep ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by caller.
				$back[ $keep ] = sanitize_text_field( wp_unslash( $_REQUEST[ $keep ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		$active = Repository::get_active_run();

		switch ( $action ) {
			case 'retry':
				foreach ( $items as $item ) {
					if ( in_array( $item['status'], array( 'failed', 'skipped', 'restored', 'pending' ), true ) ) {
						Repository::update_item(
							(int) $item['id'],
							array(
								'status'        => 'pending',
								'reason'        => '',
								'reason_detail' => '',
								'attempts'      => 0,
							)
						);
						++$done;
					}
				}
				/* translators: %d: number of images. */
				Admin::flash( 'success', sprintf( _n( '%d image will be converted by the next migration run.', '%d images will be converted by the next migration run.', $done, 'webp-migrator' ), $done ) );
				break;

			case 'exclude':
				foreach ( $items as $item ) {
					if ( in_array( $item['status'], array( 'pending', 'failed', 'skipped', 'restored' ), true ) ) {
						Repository::update_item( (int) $item['id'], array( 'status' => 'excluded' ) );
						++$done;
					}
				}
				/* translators: %d: number of images. */
				Admin::flash( 'success', sprintf( _n( '%d image excluded.', '%d images excluded.', $done, 'webp-migrator' ), $done ) );
				break;

			case 'include':
				foreach ( $items as $item ) {
					if ( 'excluded' === $item['status'] ) {
						Repository::update_item( (int) $item['id'], array( 'status' => 'pending' ) );
						++$done;
					}
				}
				/* translators: %d: number of images. */
				Admin::flash( 'success', sprintf( _n( '%d image included again.', '%d images included again.', $done, 'webp-migrator' ), $done ) );
				break;

			case 'rollback':
				$result = Runner::start_rollback( wp_list_pluck( $items, 'id' ) );
				if ( is_wp_error( $result ) ) {
					Admin::flash( 'error', $result->get_error_message() );
					break;
				}
				Admin::flash( 'success', __( 'Rollback started.', 'webp-migrator' ) );
				self::back( 'migration', array( 'run' => $result ) );
				break;

			case 'retry_replace':
				$result = Runner::start_replacement_retry( wp_list_pluck( $items, 'id' ) );
				if ( is_wp_error( $result ) ) {
					Admin::flash( 'error', $result->get_error_message() );
					break;
				}
				Admin::flash( 'success', __( 'Replacement retry started.', 'webp-migrator' ) );
				self::back( 'migration', array( 'run' => $result ) );
				break;

			case 'trash':
			case 'force_trash':
				if ( $active ) {
					Admin::flash( 'error', __( 'Wait until the active run has finished.', 'webp-migrator' ) );
					break;
				}
				$force  = 'force_trash' === $action;
				$errors = 0;
				foreach ( $items as $item ) {
					if ( $force && 'needs_review' === $item['status'] ) {
						Repository::update_item( (int) $item['id'], array( 'force_trash' => 1 ) );
						$item['force_trash'] = 1;
						Logger::warning(
							'force_trash',
							/* translators: %d: attachment ID. */
							sprintf( __( 'Attachment #%d was force-trashed despite remaining references.', 'webp-migrator' ), (int) $item['attachment_id'] ),
							array(),
							(int) $item['run_id'],
							(int) $item['attachment_id']
						);
					}
					$result = Trash::trash_item( $item, $force );
					if ( is_wp_error( $result ) ) {
						++$errors;
					} else {
						++$done;
					}
				}
				/* translators: 1: moved, 2: not moved. */
				Admin::flash( $errors ? 'warning' : 'success', sprintf( __( 'Originals moved to the Trash: %1$d. Not moved: %2$d.', 'webp-migrator' ), $done, $errors ) );
				break;
		}
		self::back( $page, $back );
	}

	/**
	 * Reports page: bulk actions on findings.
	 */
	public static function load_reports(): void {
		if ( ! current_user_can( Installer::CAPABILITY ) ) {
			return;
		}
		$table  = new Findings_Table();
		$action = sanitize_key( (string) $table->current_action() );
		if ( ! in_array( $action, array( 'dismiss', 'reopen', 'retry_replace', 'force_trash' ), true ) ) {
			return;
		}
		check_admin_referer( 'bulk-findings' );
		$ids = self::request_ids( 'finding' );
		if ( ! $ids ) {
			return;
		}
		$type = isset( $_REQUEST['type'] ) ? sanitize_key( wp_unslash( $_REQUEST['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above.
		switch ( $action ) {
			case 'dismiss':
				Repository::set_findings_status( $ids, 'dismissed' );
				Admin::flash( 'success', __( 'Findings dismissed.', 'webp-migrator' ) );
				break;
			case 'reopen':
				Repository::set_findings_status( $ids, 'open' );
				Admin::flash( 'success', __( 'Findings reopened.', 'webp-migrator' ) );
				break;
			case 'retry_replace':
			case 'force_trash':
				$aids = array();
				foreach ( Repository::get_findings( $ids ) as $finding ) {
					if ( (int) $finding['attachment_id'] ) {
						$aids[] = (int) $finding['attachment_id'];
					}
				}
				$items = Repository::get_items_by_attachments( $aids );
				if ( ! $items ) {
					Admin::flash( 'error', __( 'The selected findings are not linked to an image.', 'webp-migrator' ) );
					break;
				}
				self::apply_item_action( $action, wp_list_pluck( $items, 'id' ), 'reports' );
				break;
		}
		self::back( 'reports', $type ? array( 'type' => $type ) : array() );
	}

	/* ---------------------------------------------------------------------
	 * CSV export
	 * ------------------------------------------------------------------- */

	/**
	 * Exports findings as CSV. Cells are protected against formula injection.
	 */
	public static function export(): void {
		global $wpdb;
		self::guard( 'wpmig_export' );
		$types = array_keys( Labels::finding_types() );
		$type  = self::post_choice( 'type', array_merge( $types, array( 'all' ) ) );
		if ( '' === $type ) {
			$type = 'all';
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="webp-migrator-' . $type . '-' . gmdate( 'Ymd-His' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fputcsv( $out, array( 'id', 'run', 'type', 'status', 'attachment_id', 'table', 'row', 'column', 'object_type', 'object_id', 'reference', 'detail', 'count', 'created_at' ) );
		$last = 0;
		do {
			if ( 'all' === $type ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT 1000', Repository::table( 'findings' ), $last ), ARRAY_A );
			} else {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE type = %s AND id > %d ORDER BY id ASC LIMIT 1000', Repository::table( 'findings' ), $type, $last ), ARRAY_A );
			}
			foreach ( (array) $rows as $row ) {
				$last = (int) $row['id'];
				fputcsv(
					$out,
					array_map(
						array( __CLASS__, 'csv_cell' ),
						array( $row['id'], $row['run_id'], $row['type'], $row['status'], $row['attachment_id'], $row['table_name'], $row['pk_value'], $row['column_name'], $row['object_type'], $row['object_id'], $row['object_ref'], $row['detail'], $row['count'], $row['created_at'] )
					)
				);
			}
		} while ( $rows );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Media usage
	 * ------------------------------------------------------------------- */

	/**
	 * Starts a media usage scan.
	 */
	public static function usage_start(): void {
		self::guard( 'wpmig_usage_start' );
		$run_id = Runner::start_usage_scan();
		if ( is_wp_error( $run_id ) ) {
			Admin::flash( 'error', $run_id->get_error_message() );
		} else {
			Admin::flash( 'success', __( 'Media usage scan started. You can leave this page; it continues in the background.', 'webp-migrator' ) );
		}
		self::back( 'usage' );
	}

	/**
	 * Media usage page: the "Move to Trash" bulk action leads to the confirmation screen.
	 */
	public static function load_usage(): void {
		if ( ! current_user_can( Installer::CAPABILITY ) ) {
			return;
		}
		$table = new Usage_Table( 0 );
		if ( 'wpmig_remove' !== $table->current_action() ) {
			return;
		}
		check_admin_referer( 'bulk-media-files' );
		$view = Usage_Table::current_view();
		$ids  = Usage_Cleanup::clean_ids( self::request_ids( 'file' ) );
		if ( ! $ids ) {
			Admin::flash( 'error', __( 'Select the images to move to the plugin Trash first.', 'webp-migrator' ) );
			self::back( 'usage', array( 'usage' => $view ) );
		}
		self::back(
			'usage',
			array(
				'view'  => 'remove',
				'usage' => $view,
				'ids'   => implode( ',', $ids ),
			)
		);
	}

	/**
	 * Starts moving the confirmed images to the Trash.
	 */
	public static function usage_remove(): void {
		self::guard( 'wpmig_usage_remove' );
		$raw_views = isset( $_POST['views'] ) ? (array) wp_unslash( $_POST['views'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in guard(); whitelisted below.
		$views     = Usage_Cleanup::clean_views( array_map( 'sanitize_key', $raw_views ) );
		$all       = ! empty( $_POST['all'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$raw       = isset( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$ids       = $all ? array() : Usage_Cleanup::clean_ids( explode( ',', $raw ) );
		$back      = array( 'usage' => 1 === count( $views ) ? $views[0] : 'unused' );
		if ( ! $views || ( ! $all && ! $ids ) ) {
			Admin::flash( 'error', __( 'Nothing was selected. Tick unused Media Library images, unused files not in the Media Library, or both.', 'webp-migrator' ) );
			self::back( 'usage' );
		}
		$run_id = Usage_Cleanup::start( $views, $ids );
		if ( is_wp_error( $run_id ) ) {
			Admin::flash( 'error', $run_id->get_error_message() );
			self::back( 'usage', $back );
		}
		Admin::flash( 'success', __( 'Moving to the plugin Trash. You can restore everything from the plugin Trash page.', 'webp-migrator' ) );
		self::back( 'usage', $back );
	}

	/**
	 * Exports the images of a usage view, or every place of use, as CSV.
	 */
	public static function usage_export(): void {
		global $wpdb;
		self::guard( 'wpmig_usage_export' );
		$scan_id = Usage_Store::latest_id();
		if ( ! $scan_id ) {
			Admin::flash( 'error', __( 'There is no scan to export yet.', 'webp-migrator' ) );
			self::back( 'usage' );
		}
		$what = self::post_choice( 'what', array( 'images', 'places' ) );
		$view = self::post_choice( 'usage', array_keys( Usage_Table::views_def() ) );
		$what = '' !== $what ? $what : 'images';
		$view = '' !== $view ? $view : 'unused';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="media-usage-' . ( 'places' === $what ? 'places' : $view ) . '-' . gmdate( 'Ymd-His' ) . '.csv"' );
		$out  = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$last = 0;
		if ( 'places' === $what ) {
			fputcsv( $out, array( 'attachment_id', 'file', 'how', 'location_status', 'table', 'row', 'column', 'object_type', 'object_id', 'reference', 'detail', 'count' ) );
			do {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE scan_id = %d AND id > %d ORDER BY id ASC LIMIT 1000', Usage_Store::usage_table(), $scan_id, $last ), ARRAY_A );
				$rels = Usage_Store::rels( $scan_id, wp_list_pluck( (array) $rows, 'file_id' ) );
				foreach ( (array) $rows as $row ) {
					$last = (int) $row['id'];
					fputcsv(
						$out,
						array_map(
							array( __CLASS__, 'csv_cell' ),
							array( $row['attachment_id'], $rels[ (int) $row['file_id'] ] ?? '', $row['rule'], $row['context'], $row['table_name'], $row['pk_value'], $row['column_name'], $row['object_type'], $row['object_id'], $row['object_ref'], $row['detail'], $row['count'] )
						)
					);
				}
			} while ( $rows );
		} else {
			list( $where, $args ) = Usage_Table::where( $scan_id, $view );
			fputcsv( $out, array( 'file', 'attachment_id', 'status', 'places', 'bytes', 'files' ) );
			do {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} AND id > %d ORDER BY id ASC LIMIT 1000", array_merge( array( Usage_Store::files_table() ), $args, array( $last ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- constant fragments.
				foreach ( (array) $rows as $row ) {
					$last = (int) $row['id'];
					fputcsv(
						$out,
						array_map(
							array( __CLASS__, 'csv_cell' ),
							array( $row['rel'], $row['attachment_id'], $row['status'], $row['ref_count'], $row['group_bytes'], $row['group_files'] )
						)
					);
				}
			} while ( $rows );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Neutralizes spreadsheet formulas.
	 *
	 * @param mixed $value Value.
	 */
	public static function csv_cell( $value ): string {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r", '|' ), true ) ) {
			$value = "'" . $value;
		}
		return $value;
	}

	/**
	 * Whether an item may be rolled back (for UI).
	 *
	 * @param array|null $item Item.
	 */
	public static function can_rollback( ?array $item ): bool {
		return $item && Rollback::can_rollback( $item );
	}
}
