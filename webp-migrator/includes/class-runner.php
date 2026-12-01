<?php
/**
 * Background run state machine.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Runs are processed in small, resumable batches by WP-Cron, by progress requests
 * from the admin page and by WP-CLI. An atomic lock ensures only one process works
 * at a time. Each tick has a time and memory budget.
 */
final class Runner {

	const CRON_HOOK     = 'wpmig_process';
	const CRON_SCHEDULE = 'wpmig_every_minute';

	const MIGRATE_STEPS  = array( 'scan', 'convert', 'preview', 'replace', 'caches', 'verify', 'trash' );
	const ROLLBACK_STEPS = array( 'restore_files', 'reverse_replace', 'caches', 'cleanup' );
	const USAGE_STEPS    = array( 'inventory', 'db_urls', 'db_ids', 'code', 'summarize' );

	/** Run types of the media usage feature (scan, removal, restore of removed images). */
	const USAGE_TYPES = array( 'usage', 'cleanup', 'cleanup_restore' );

	/**
	 * Lock token held by this request.
	 *
	 * @var string
	 */
	private static $token = '';

	/* ---------------------------------------------------------------------
	 * Starting and controlling runs
	 * ------------------------------------------------------------------- */

	/**
	 * Starts a migration.
	 *
	 * @param bool $auto_continue Continue automatically up to verification.
	 * @return int|WP_Error Run ID.
	 */
	public static function start_migration( bool $auto_continue ) {
		$check = Environment::check();
		if ( $check['blockers'] ) {
			return new WP_Error( 'wpmig_blocked', implode( ' ', wp_list_pluck( $check['blockers'], 'message' ) ) );
		}
		$run_id = Repository::create_run( 'migrate', 'scan', array(), $auto_continue, get_current_user_id() );
		if ( ! $run_id ) {
			return new WP_Error( 'wpmig_db', __( 'Could not create the run.', 'webp-migrator' ) );
		}
		Logger::info( 'run_started', __( 'Migration started.', 'webp-migrator' ), array( 'auto' => $auto_continue ), $run_id );
		self::schedule();
		return $run_id;
	}

	/**
	 * Starts a replacement-only run for items that still have references.
	 *
	 * @param int[] $item_ids Items (needs_review / replaced / converted).
	 * @return int|WP_Error
	 */
	public static function start_replacement_retry( array $item_ids ) {
		if ( Repository::get_active_run() ) {
			return new WP_Error( 'wpmig_active', __( 'Another run is already active.', 'webp-migrator' ) );
		}
		$items = array();
		foreach ( Repository::get_items( $item_ids ) as $item ) {
			if ( in_array( $item['status'], array( 'needs_review', 'replaced', 'converted', 'verified' ), true ) ) {
				$items[] = $item;
			}
		}
		if ( ! $items ) {
			return new WP_Error( 'wpmig_none', __( 'None of the selected images can be retried.', 'webp-migrator' ) );
		}
		$run_id = Repository::create_run( 'migrate', 'preview', array(), true, get_current_user_id() );
		foreach ( $items as $item ) {
			Repository::update_item(
				(int) $item['id'],
				array(
					'run_id' => $run_id,
					'status' => 'converted',
				)
			);
		}
		Repository::clear_findings( 0, array( 'remaining_ref' ), wp_list_pluck( $items, 'attachment_id' ) );
		Logger::info(
			'run_started',
			/* translators: %d: number of images. */
			sprintf( _n( 'Retrying reference replacement for %d image.', 'Retrying reference replacement for %d images.', count( $items ), 'webp-migrator' ), count( $items ) ),
			array(),
			$run_id
		);
		self::schedule();
		return $run_id;
	}

	/**
	 * Starts a rollback run.
	 *
	 * @param int[] $item_ids Items.
	 * @return int|WP_Error
	 */
	public static function start_rollback( array $item_ids ) {
		if ( Repository::get_active_run() ) {
			return new WP_Error( 'wpmig_active', __( 'Another run is already active.', 'webp-migrator' ) );
		}
		$ids = array();
		foreach ( Repository::get_items( $item_ids ) as $item ) {
			if ( Rollback::can_rollback( $item ) ) {
				$ids[] = (int) $item['id'];
			}
		}
		if ( ! $ids ) {
			return new WP_Error( 'wpmig_none', __( 'None of the selected images can be rolled back.', 'webp-migrator' ) );
		}
		$run_id = Repository::create_run( 'rollback', 'restore_files', array( 'item_ids' => $ids ), true, get_current_user_id() );
		Logger::info(
			'run_started',
			/* translators: %d: number of images. */
			sprintf( _n( 'Rollback started for %d image.', 'Rollback started for %d images.', count( $ids ), 'webp-migrator' ), count( $ids ) ),
			array(),
			$run_id
		);
		self::schedule();
		return $run_id;
	}

	/**
	 * Starts a media usage scan (read-only).
	 *
	 * @return int|WP_Error Run ID.
	 */
	public static function start_usage_scan() {
		if ( Repository::get_active_run() ) {
			return new WP_Error( 'wpmig_active', __( 'Another run is active. Start the media usage scan when it has finished.', 'webp-migrator' ) );
		}
		$run_id = Repository::create_run( 'usage', 'inventory', array(), true, get_current_user_id() );
		if ( ! $run_id ) {
			return new WP_Error( 'wpmig_db', __( 'Could not create the run.', 'webp-migrator' ) );
		}
		Logger::info( 'run_started', __( 'Media usage scan started.', 'webp-migrator' ), array(), $run_id );
		self::schedule();
		return $run_id;
	}

	/**
	 * Steps of a run type.
	 *
	 * @param string $type migrate|rollback|usage.
	 */
	public static function steps_for( string $type ): array {
		switch ( $type ) {
			case 'rollback':
				return self::ROLLBACK_STEPS;
			case 'usage':
				return self::USAGE_STEPS;
			case 'cleanup':
				return array( 'remove' );
			case 'cleanup_restore':
				return array( 'restore_removed' );
		}
		return self::MIGRATE_STEPS;
	}

	/**
	 * Pause.
	 *
	 * @param int $run_id Run.
	 */
	public static function pause( int $run_id ): bool {
		$ok = Repository::set_run_status( $run_id, 'paused', array( 'running' ) );
		if ( $ok ) {
			Logger::info( 'run_paused', __( 'Run paused.', 'webp-migrator' ), array(), $run_id );
		}
		return $ok;
	}

	/**
	 * Resume.
	 *
	 * @param int $run_id Run.
	 */
	public static function resume( int $run_id ): bool {
		$ok = Repository::set_run_status( $run_id, 'running', array( 'paused' ) );
		if ( $ok ) {
			Logger::info( 'run_resumed', __( 'Run resumed.', 'webp-migrator' ), array(), $run_id );
			self::schedule();
		}
		return $ok;
	}

	/**
	 * Cancel. Converted images stay converted (their originals remain), so the site stays intact.
	 *
	 * @param int $run_id Run.
	 */
	public static function cancel( int $run_id ): bool {
		$run = Repository::get_run( $run_id );
		$ok  = Repository::set_run_status( $run_id, 'cancelled', array( 'running', 'paused', 'awaiting' ) );
		if ( $ok ) {
			if ( $run && 'usage' === $run['type'] ) {
				Logger::warning( 'run_cancelled', __( 'Media usage scan cancelled. The results of the previous scan are kept.', 'webp-migrator' ), array(), $run_id );
			} elseif ( $run && in_array( $run['type'], array( 'cleanup', 'cleanup_restore' ), true ) ) {
				Logger::warning( 'run_cancelled', __( 'Run cancelled. Images handled so far stay where they are now (in the Trash or restored).', 'webp-migrator' ), array(), $run_id );
			} else {
				Logger::warning( 'run_cancelled', __( 'Run cancelled. Converted images keep working; their originals are still in place.', 'webp-migrator' ), array(), $run_id );
			}
		}
		return $ok;
	}

	/**
	 * Continue from an awaiting step (apply replacements, or move to trash).
	 *
	 * @param int $run_id Run.
	 */
	public static function proceed( int $run_id ): bool {
		$ok = Repository::set_run_status( $run_id, 'running', array( 'awaiting' ) );
		if ( $ok ) {
			$run = Repository::get_run( $run_id );
			Logger::info(
				'run_continued',
				/* translators: %s: step name. */
				sprintf( __( 'Continuing with: %s.', 'webp-migrator' ), Labels::step( (string) ( $run['step'] ?? '' ) ) ),
				array(),
				$run_id
			);
			self::schedule();
		}
		return $ok;
	}

	/**
	 * Finish a run that waits at the trash step without trashing.
	 *
	 * @param int $run_id Run.
	 */
	public static function finish( int $run_id ): bool {
		$run = Repository::get_run( $run_id );
		if ( ! $run || 'awaiting' !== $run['status'] || 'trash' !== $run['step'] ) {
			return false;
		}
		$ok = Repository::set_run_status( $run_id, 'completed', array( 'awaiting' ), __( 'Finished. Originals were kept; you can move them to the Trash later from the Images page.', 'webp-migrator' ) );
		if ( $ok ) {
			Logger::info( 'run_finished', __( 'Run finished without moving originals to the Trash.', 'webp-migrator' ), array(), $run_id );
		}
		return $ok;
	}

	/* ---------------------------------------------------------------------
	 * Scheduling and budget
	 * ------------------------------------------------------------------- */

	/**
	 * Adds the per-minute schedule.
	 *
	 * @param array $schedules Schedules.
	 */
	public static function cron_schedules( $schedules ) {
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (WebP Migrator)', 'webp-migrator' ),
		);
		return $schedules;
	}

	/**
	 * Ensures the cron event exists.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * Cron callback.
	 */
	public static function cron_tick(): void {
		$run = Repository::get_active_run();
		if ( ! $run ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			return;
		}
		if ( 'running' === $run['status'] ) {
			self::tick( 0 );
		}
	}

	/**
	 * Memory limit in bytes (0 = unlimited), resolved once.
	 *
	 * @var float|null
	 */
	private static $memory_limit = null;

	/**
	 * Whether the time or memory budget is exhausted.
	 *
	 * @param float $deadline Deadline.
	 */
	public static function out_of_budget( float $deadline ): bool {
		if ( microtime( true ) >= $deadline ) {
			return true;
		}
		if ( null === self::$memory_limit ) {
			$limit              = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
			self::$memory_limit = $limit > 0 ? (float) $limit : 0.0;
		}
		if ( self::$memory_limit > 0 && memory_get_usage( true ) > 0.8 * self::$memory_limit ) {
			return true;
		}
		if ( self::$token ) {
			Lock::refresh( self::$token );
		}
		return false;
	}

	/**
	 * Seconds for one tick.
	 *
	 * @param int $requested Requested seconds (0 = setting).
	 */
	private static function budget( int $requested ): int {
		$budget = $requested > 0 ? $requested : (int) Settings::get( 'time_budget' );
		$max    = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$budget = min( $budget, max( 5, (int) floor( $max * 0.6 ) ) );
		}
		return max( 3, $budget );
	}

	/* ---------------------------------------------------------------------
	 * Processing
	 * ------------------------------------------------------------------- */

	/**
	 * Processes the active run for one time budget.
	 *
	 * @param int $seconds Budget (0 = setting).
	 * @return string processed|locked|idle
	 */
	public static function tick( int $seconds = 0 ): string {
		$run = Repository::get_active_run();
		if ( ! $run || 'running' !== $run['status'] ) {
			return 'idle';
		}
		$budget = self::budget( $seconds );
		$token  = Lock::acquire( $budget + 120 );
		if ( ! $token ) {
			return 'locked';
		}
		self::$token = $token;
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		$deadline = microtime( true ) + $budget;
		try {
			$run = Repository::get_run( (int) $run['id'] );
			while ( $run && 'running' === Repository::get_run_status( (int) $run['id'] ) ) {
				$done = self::run_step( $run, $deadline );
				if ( $done ) {
					if ( ! self::advance( $run ) ) {
						break;
					}
				}
				Repository::save_run_progress( (int) $run['id'], (string) $run['step'], $run['state'] );
				if ( self::out_of_budget( $deadline ) ) {
					break;
				}
			}
		} catch ( \Throwable $e ) {
			if ( $run ) {
				Repository::save_run_progress( (int) $run['id'], (string) $run['step'], $run['state'] );
				Repository::set_run_status( (int) $run['id'], 'paused', array( 'running' ), __( 'Paused after an unexpected error. Check the log, then resume.', 'webp-migrator' ) );
				Logger::error( 'run_error', Logger::strip_paths( $e->getMessage() ), array(), (int) $run['id'] );
			}
		} finally {
			Lock::release( $token );
			self::$token = '';
		}
		return 'processed';
	}

	/**
	 * Runs one unit of the current step.
	 *
	 * @param array $run      Run (by reference).
	 * @param float $deadline Deadline.
	 * @return bool Step finished.
	 */
	private static function run_step( array &$run, float $deadline ): bool {
		$step = (string) $run['step'];
		if ( ! isset( $run['state'][ $step ] ) || ! is_array( $run['state'][ $step ] ) ) {
			$run['state'][ $step ] = array();
		}
		$state =& $run['state'][ $step ];
		$id    = (int) $run['id'];

		switch ( $step ) {
			case 'scan':
				return self::step_scan( $id, $state );
			case 'convert':
				return self::step_convert( $id, $state, $deadline );
			case 'preview':
				return self::step_db( $id, 'preview', Reference_Map::for_run( $id ), $state, $deadline );
			case 'replace':
				return self::step_db( $id, 'replace', Reference_Map::for_run( $id ), $state, $deadline );
			case 'caches':
				$state['results'] = Cache_Purger::purge_all();
				Logger::info( 'caches_cleared', __( 'Caches cleared.', 'webp-migrator' ), array(), $id );
				return true;
			case 'verify':
				return self::step_verify( $id, $state, $deadline );
			case 'trash':
				return self::step_trash( $id, $state, $deadline );
			case 'restore_files':
				return self::step_restore_files( $run, $state, $deadline );
			case 'reverse_replace':
				return self::step_db( $id, 'reverse', Reference_Map::reverse_for_items( (array) ( $run['state']['item_ids'] ?? array() ) ), $state, $deadline );
			case 'cleanup':
				return self::step_cleanup( $run, $state, $deadline );
			case 'inventory':
				return Usage_Scanner::inventory( $id, $state, $deadline );
			case 'db_urls':
				return Usage_Scanner::db_urls( $id, $state, $deadline );
			case 'db_ids':
				return Usage_Scanner::db_ids( $id, $state, $deadline );
			case 'code':
				return Usage_Scanner::code( $id, $state, $deadline, (array) ( $run['state']['inventory']['css'] ?? array() ) );
			case 'summarize':
				return Usage_Scanner::summarize( $id, $state, $run['state'] );
			case 'remove':
				return Usage_Cleanup::remove_step( $id, $state, $deadline, $run['state'] );
			case 'restore_removed':
				return Usage_Cleanup::restore_step( $id, $state, $deadline, $run['state'] );
		}
		return true;
	}

	/**
	 * Moves to the next step. Returns false when processing must stop (awaiting/completed).
	 *
	 * @param array $run Run (by reference).
	 */
	private static function advance( array &$run ): bool {
		$id    = (int) $run['id'];
		$steps = self::steps_for( (string) $run['type'] );
		$index = array_search( $run['step'], $steps, true );

		if ( 'migrate' === $run['type'] && 'convert' === $run['step'] && 0 === Repository::count_run_items( $id, array( 'converted' ) ) ) {
			$run['step'] = 'done';
			Repository::save_run_progress( $id, 'done', $run['state'] );
			Repository::set_run_status( $id, 'completed', array( 'running' ), __( 'No images were converted, so there was nothing to replace.', 'webp-migrator' ) );
			Logger::info( 'run_completed', __( 'Run completed: no images were converted.', 'webp-migrator' ), array(), $id );
			return false;
		}
		if ( 'migrate' === $run['type'] && 'replace' === $run['step'] ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'replaced', updated_at = %s WHERE run_id = %d AND status = 'converted'", Repository::table( 'items' ), Repository::now(), $id ) );
		}

		if ( false === $index || $index + 1 >= count( $steps ) ) {
			$run['step'] = 'done';
			Repository::save_run_progress( $id, 'done', $run['state'] );
			Repository::set_run_status( $id, 'completed', array( 'running' ), __( 'Completed.', 'webp-migrator' ) );
			Logger::info( 'run_completed', __( 'Run completed.', 'webp-migrator' ), array(), $id );
			return false;
		}

		$next        = $steps[ $index + 1 ];
		$run['step'] = $next;
		Repository::save_run_progress( $id, $next, $run['state'] );

		if ( 'migrate' === $run['type'] && 'replace' === $next && empty( $run['auto_continue'] ) ) {
			Repository::set_run_status( $id, 'awaiting', array( 'running' ), __( 'Review the preview, then apply the replacements.', 'webp-migrator' ) );
			Logger::info( 'awaiting', __( 'Preview ready. Waiting for you to apply the replacements.', 'webp-migrator' ), array(), $id );
			return false;
		}
		if ( 'migrate' === $run['type'] && 'trash' === $next ) {
			Repository::set_run_status( $id, 'awaiting', array( 'running' ), __( 'Verification finished. Moving originals to the Trash needs your confirmation.', 'webp-migrator' ) );
			Logger::info( 'awaiting', __( 'Verification finished. Waiting for you to move the originals to the Trash.', 'webp-migrator' ), array(), $id );
			return false;
		}
		Logger::info(
			'step_started',
			/* translators: %s: step name. */
			sprintf( __( 'Step started: %s.', 'webp-migrator' ), Labels::step( $next ) ),
			array(),
			$id
		);
		return true;
	}

	/**
	 * Scan: queue attachments.
	 *
	 * @param int   $run_id Run.
	 * @param array $state  State.
	 */
	private static function step_scan( int $run_id, array &$state ): bool {
		global $wpdb;
		$mimes = array_merge( Attachment_Converter::CONVERTIBLE, array_keys( Attachment_Converter::SKIP_TYPES ) );
		if ( ! isset( $state['total'] ) ) {
			$state = array(
				'cursor'  => 0,
				'total'   => (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN (" . Repository::placeholders( $mimes ) . ')',
						$mimes
					)
				),
				'done'    => 0,
				'queued'  => 0,
				'adopted' => 0,
				'skipped' => 0,
			);
		}
		$state += array(
			'reconvert' => 0, // Runs started before these counters existed.
			'held'      => array(),
			'no_upload' => 0,
		);
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_mime_type FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d AND post_mime_type IN (" . Repository::placeholders( $mimes ) . ') ORDER BY ID ASC LIMIT 500',
				array_merge( array( (int) $state['cursor'] ), $mimes )
			),
			ARRAY_A
		);
		if ( ! $rows ) {
			if ( $state['reconvert'] ) {
				Logger::info(
					'scan_reconvert',
					/* translators: %d: number of images. */
					sprintf( __( '%d rolled-back images are converted again because WebP files were uploaded for them.', 'webp-migrator' ), (int) $state['reconvert'] ),
					array(),
					$run_id
				);
			}
			if ( $state['held'] ) {
				$parts = array();
				foreach ( $state['held'] as $status => $n ) {
					$parts[] = sprintf( '%s: %d', Labels::status( (string) $status ), (int) $n );
				}
				Logger::info(
					'scan_held',
					/* translators: 1: list like "Rolled back: 12, Excluded: 3", 2: number of images. */
					sprintf( __( 'Not queued because of their status: %1$s. Rolled back without uploaded WebP files: %2$d.', 'webp-migrator' ), implode( ', ', $parts ), (int) $state['no_upload'] ),
					array(
						'held'      => $state['held'],
						'no_upload' => (int) $state['no_upload'],
					),
					$run_id
				);
			}
			Logger::info(
				'scan_done',
				/* translators: 1: queued, 2: skipped, 3: number of files. */
				sprintf( __( 'Scan finished: %1$d images queued, %2$d skipped. WebP files uploaded from another computer: %3$d.', 'webp-migrator' ), (int) $state['queued'] + (int) $state['adopted'], (int) $state['skipped'], Precoded::count() ),
				array(),
				$run_id
			);
			return true;
		}
		$existing = Repository::get_items_by_attachments( wp_list_pluck( $rows, 'ID' ) );
		foreach ( $rows as $row ) {
			$aid             = (int) $row['ID'];
			$mime            = (string) $row['post_mime_type'];
			$state['cursor'] = $aid;
			++$state['done'];
			$item = $existing[ $aid ] ?? null;

			if ( isset( Attachment_Converter::SKIP_TYPES[ $mime ] ) ) {
				if ( $item && 'converted' === $item['status'] ) {
					// Converted earlier (so now image/webp) but references were never replaced,
					// e.g. a cancelled run: this run finishes it.
					Repository::update_item( (int) $item['id'], array( 'run_id' => $run_id ) );
					++$state['adopted'];
					continue;
				}
				if ( ! $item ) {
					Repository::insert_item(
						array(
							'attachment_id' => $aid,
							'run_id'        => $run_id,
							'status'        => 'skipped',
							'reason'        => Attachment_Converter::SKIP_TYPES[ $mime ],
							'original_mime' => $mime,
						)
					);
					++$state['skipped'];
				}
				continue;
			}
			if ( ! $item ) {
				Repository::insert_item(
					array(
						'attachment_id' => $aid,
						'run_id'        => $run_id,
						'status'        => 'pending',
						'original_mime' => $mime,
					)
				);
				++$state['queued'];
				continue;
			}
			$status = (string) $item['status'];
			if ( 'restored' === $status ) {
				if ( self::has_precoded( $aid ) ) {
					// Rolled back earlier, but WebP files were since encoded for it on another computer:
					// that is a deliberate request to convert it again.
					$status = 'pending';
					++$state['reconvert'];
				} else {
					++$state['no_upload'];
				}
			}
			if ( ! in_array( $status, array( 'pending', 'failed', 'skipped', 'converted' ), true ) ) {
				$state['held'][ $status ] = (int) ( $state['held'][ $status ] ?? 0 ) + 1;
			}
			switch ( $status ) {
				case 'pending':
				case 'failed':
				case 'skipped':
					Repository::update_item(
						(int) $item['id'],
						array(
							'run_id'        => $run_id,
							'status'        => 'pending',
							'reason'        => '',
							'reason_detail' => '',
							'attempts'      => 0,
							'original_mime' => $mime,
						)
					);
					++$state['queued'];
					break;
				case 'converted':
					// Converted earlier but references were never replaced (e.g. cancelled run).
					Repository::update_item( (int) $item['id'], array( 'run_id' => $run_id ) );
					++$state['adopted'];
					break;
			}
		}
		return false;
	}

	/**
	 * Whether WebP files encoded on another computer wait for any file of an attachment.
	 *
	 * @param int $aid Attachment.
	 */
	private static function has_precoded( int $aid ): bool {
		$plan = Attachment_Converter::collect_files( $aid );
		foreach ( array_keys( (array) ( $plan['files'] ?? array() ) ) as $rel ) {
			if ( Precoded::has( (string) $rel ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Convert: one batch of pending items.
	 *
	 * @param int   $run_id   Run.
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 */
	private static function step_convert( int $run_id, array &$state, float $deadline ): bool {
		if ( ! isset( $state['total'] ) ) {
			$state = array(
				'total'     => Repository::count_run_items( $run_id, array( 'pending' ) ),
				'done'      => 0,
				'converted' => 0,
				'skipped'   => 0,
				'failed'    => 0,
			);
		}
		$items = Repository::next_items( $run_id, array( 'pending' ), max( 1, (int) Settings::get( 'batch_size' ) ) );
		if ( ! $items ) {
			Logger::info(
				'convert_done',
				/* translators: 1: converted, 2: skipped, 3: failed. */
				sprintf( __( 'Conversion finished: %1$d converted, %2$d skipped, %3$d failed.', 'webp-migrator' ), (int) $state['converted'], (int) $state['skipped'], (int) $state['failed'] ),
				array(),
				$run_id
			);
			return true;
		}
		foreach ( $items as $item ) {
			if ( self::out_of_budget( $deadline ) ) {
				return false;
			}
			$result = Attachment_Converter::convert_item( $item, $run_id );
			++$state['done'];
			if ( isset( $state[ $result['status'] ] ) ) {
				++$state[ $result['status'] ];
			}
		}
		return false;
	}

	/**
	 * Database steps (preview, replace, reverse).
	 *
	 * @param int           $run_id   Run.
	 * @param string        $mode     Mode.
	 * @param Reference_Map $map      Map.
	 * @param array         $state    State.
	 * @param float         $deadline Deadline.
	 */
	private static function step_db( int $run_id, string $mode, Reference_Map $map, array &$state, float $deadline ): bool {
		if ( ! isset( $state['tables'] ) ) {
			$state = DB_Scanner::init_state();
			if ( 'preview' === $mode ) {
				Repository::clear_findings( $run_id, array( 'foreign_host', 'unchangeable', 'encoded', 'no_pk' ) );
				foreach ( $state['no_pk'] as $table ) {
					Repository::add_finding(
						$run_id,
						'no_pk',
						array(
							'table_name' => $table,
							'detail'     => 'no_single_primary_key',
						)
					);
				}
				if ( $state['no_pk'] ) {
					Logger::warning(
						'no_pk',
						/* translators: %s: table names. */
						sprintf( __( 'Tables without a single-column primary key were not scanned: %s', 'webp-migrator' ), implode( ', ', $state['no_pk'] ) ),
						array(),
						$run_id
					);
				}
			}
		}
		$scanner = new DB_Scanner( $run_id, $mode, $map );
		$done    = $scanner->run( $state, $deadline );
		if ( $done ) {
			if ( 'preview' === $mode ) {
				$message = sprintf(
					/* translators: 1: references, 2: rows scanned. */
					__( 'Preview finished: %1$d references to replace (%2$d matching rows scanned).', 'webp-migrator' ),
					(int) $state['refs'],
					(int) $state['rows']
				);
			} else {
				$message = sprintf(
					/* translators: 1: cells changed, 2: references, 3: conflicts. */
					__( 'Replacement finished: %1$d cells changed (%2$d references), %3$d conflicts.', 'webp-migrator' ),
					(int) $state['changed'],
					(int) $state['refs'],
					(int) $state['conflicts']
				);
			}
			Logger::info( $mode . '_done', $message, array(), $run_id );
		}
		return $done;
	}

	/**
	 * Verify: database rescan, theme/plugin files, orphans, then item statuses.
	 *
	 * @param int   $run_id   Run.
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 */
	private static function step_verify( int $run_id, array &$state, float $deadline ): bool {
		global $wpdb;
		if ( ! isset( $state['phase'] ) ) {
			$aids = $wpdb->get_col( $wpdb->prepare( 'SELECT attachment_id FROM %i WHERE run_id = %d', Repository::table( 'items' ), $run_id ) );
			Repository::clear_findings( 0, array( 'remaining_ref' ), array_map( 'intval', (array) $aids ) );
			Repository::clear_findings( $run_id, array( 'remaining_ref', 'file_ref', 'orphan' ) );
			$state = array(
				'phase'   => 'db',
				'db'      => array(),
				'files'   => array(),
				'orphans' => array(),
			);
		}
		$map = Reference_Map::for_run( $run_id );
		if ( 'db' === $state['phase'] ) {
			if ( ! isset( $state['db']['tables'] ) ) {
				$state['db'] = DB_Scanner::init_state();
			}
			$scanner = new DB_Scanner( $run_id, 'verify', $map );
			if ( ! $scanner->run( $state['db'], $deadline ) ) {
				return false;
			}
			$state['phase'] = Settings::get( 'scan_code_files' ) ? 'files' : ( Settings::get( 'report_orphans' ) ? 'orphans' : 'final' );
		}
		if ( 'files' === $state['phase'] ) {
			if ( ! File_Scanner::scan_code( $run_id, $map, $state['files'], $deadline ) ) {
				return false;
			}
			$state['phase'] = Settings::get( 'report_orphans' ) ? 'orphans' : 'final';
		}
		if ( 'orphans' === $state['phase'] ) {
			if ( ! File_Scanner::scan_orphans( $run_id, $state['orphans'], $deadline ) ) {
				return false;
			}
			$state['phase'] = 'final';
		}

		// Final: per-item status from remaining references in the database.
		$remaining = array();
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT attachment_id, SUM(count) AS n FROM %i WHERE run_id = %d AND type = 'remaining_ref' AND status = 'open' GROUP BY attachment_id",
				Repository::table( 'findings' ),
				$run_id
			),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$remaining[ (int) $row['attachment_id'] ] = (int) $row['n'];
		}
		$verified = 0;
		$review   = 0;
		$after    = 0;
		do {
			$items = Repository::next_items( $run_id, array( 'replaced', 'converted' ), 500, $after );
			foreach ( $items as $item ) {
				$after = (int) $item['id'];
				$aid   = (int) $item['attachment_id'];
				$n     = $remaining[ $aid ] ?? 0;
				Repository::update_item(
					(int) $item['id'],
					array(
						'status'         => $n > 0 ? 'needs_review' : 'verified',
						'remaining_refs' => $n,
					)
				);
				if ( $n > 0 ) {
					++$review;
				} else {
					++$verified;
				}
			}
		} while ( $items );
		$state['verified'] = $verified;
		$state['review']   = $review;
		Logger::info(
			'verify_done',
			/* translators: 1: verified images, 2: images needing review. */
			sprintf( __( 'Verification finished: %1$d images verified, %2$d need review.', 'webp-migrator' ), $verified, $review ),
			array(),
			$run_id
		);
		return true;
	}

	/**
	 * Trash: move originals of verified (or force-selected) images.
	 *
	 * @param int   $run_id   Run.
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 */
	private static function step_trash( int $run_id, array &$state, float $deadline ): bool {
		global $wpdb;
		if ( ! isset( $state['total'] ) ) {
			$state = array(
				'total'   => (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM %i WHERE run_id = %d AND ( status = 'verified' OR ( status = 'needs_review' AND force_trash = 1 ) )",
						Repository::table( 'items' ),
						$run_id
					)
				),
				'done'    => 0,
				'failed'  => 0,
				'last_id' => 0,
			);
		}
		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE run_id = %d AND id > %d AND ( status = 'verified' OR ( status = 'needs_review' AND force_trash = 1 ) ) ORDER BY id ASC LIMIT 20",
				Repository::table( 'items' ),
				$run_id,
				(int) $state['last_id']
			),
			ARRAY_A
		);
		if ( ! $items ) {
			return true;
		}
		foreach ( $items as $item ) {
			if ( self::out_of_budget( $deadline ) ) {
				return false;
			}
			$state['last_id'] = (int) $item['id'];
			$result           = Trash::trash_item( $item );
			++$state['done'];
			if ( is_wp_error( $result ) ) {
				++$state['failed'];
			}
		}
		return false;
	}

	/**
	 * Rollback step 1+2.
	 *
	 * @param array $run      Run.
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 */
	private static function step_restore_files( array &$run, array &$state, float $deadline ): bool {
		$ids = array_values( (array) ( $run['state']['item_ids'] ?? array() ) );
		if ( ! isset( $state['index'] ) ) {
			$state = array(
				'index'  => 0,
				'total'  => count( $ids ),
				'failed' => array(),
			);
		}
		while ( $state['index'] < count( $ids ) ) {
			if ( self::out_of_budget( $deadline ) ) {
				return false;
			}
			$item_id = (int) $ids[ $state['index'] ];
			++$state['index'];
			$item = Repository::get_item( $item_id );
			if ( ! $item ) {
				continue;
			}
			$result = Rollback::restore_files( $item, (int) $run['id'] );
			if ( is_wp_error( $result ) ) {
				$state['failed'][] = $item_id;
				Repository::update_item( $item_id, array( 'reason_detail' => substr( $result->get_error_message(), 0, 255 ) ) );
				Logger::error(
					'rollback_failed',
					/* translators: 1: attachment ID, 2: error. */
					sprintf( __( 'Could not roll back attachment #%1$d: %2$s', 'webp-migrator' ), (int) $item['attachment_id'], $result->get_error_message() ),
					array(),
					(int) $run['id'],
					(int) $item['attachment_id']
				);
			}
		}
		// Items that failed are excluded from the remaining rollback steps.
		$run['state']['item_ids'] = array_values( array_diff( $ids, $state['failed'] ) );
		return true;
	}

	/**
	 * Rollback step 5.
	 *
	 * @param array $run      Run.
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 */
	private static function step_cleanup( array &$run, array &$state, float $deadline ): bool {
		$ids = array_values( (array) ( $run['state']['item_ids'] ?? array() ) );
		if ( ! isset( $state['index'] ) ) {
			$state = array(
				'index' => 0,
				'total' => count( $ids ),
			);
		}
		while ( $state['index'] < count( $ids ) ) {
			if ( self::out_of_budget( $deadline ) ) {
				return false;
			}
			$item = Repository::get_item( (int) $ids[ $state['index'] ] );
			++$state['index'];
			if ( $item && 'rolling_back' === $item['status'] ) {
				Rollback::cleanup( $item, (int) $run['id'] );
			}
		}
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Status for the UI / REST / CLI
	 * ------------------------------------------------------------------- */

	/**
	 * Progress of one step.
	 *
	 * @param array  $run  Run.
	 * @param string $step Step.
	 * @return array{done:int,total:int}
	 */
	public static function step_progress( array $run, string $step ): array {
		$state = $run['state'][ $step ] ?? array();
		switch ( $step ) {
			case 'preview':
			case 'replace':
			case 'reverse_replace':
				return DB_Scanner::progress( $state );
			case 'verify':
				$phases = array( 'db', 'files', 'orphans', 'final' );
				$phase  = $state['phase'] ?? 'db';
				$db     = DB_Scanner::progress( $state['db'] ?? array() );
				if ( 'db' === $phase && $db['total'] ) {
					return array(
						'done'  => $db['done'],
						'total' => $db['total'] * 2,
					);
				}
				$index = (int) array_search( $phase, $phases, true );
				return array(
					'done'  => $index,
					'total' => 3,
				);
			case 'caches':
				return array(
					'done'  => isset( $state['results'] ) ? 1 : 0,
					'total' => 1,
				);
			case 'inventory':
			case 'db_urls':
			case 'db_ids':
			case 'code':
			case 'summarize':
				return Usage_Scanner::progress( $step, $state );
			case 'remove':
			case 'restore_removed':
				return Usage_Cleanup::progress( $state );
			case 'restore_files':
			case 'cleanup':
				return array(
					'done'  => (int) ( $state['index'] ?? 0 ),
					'total' => (int) ( $state['total'] ?? 0 ),
				);
			default:
				return array(
					'done'  => (int) ( $state['done'] ?? 0 ),
					'total' => (int) ( $state['total'] ?? 0 ),
				);
		}
	}

	/**
	 * Status payload (no absolute paths, no content).
	 *
	 * @param array|null $run      Run.
	 * @param int        $after_log Last log ID the client has.
	 */
	public static function status_payload( ?array $run, int $after_log = 0 ): array {
		if ( ! $run ) {
			return array( 'run' => null );
		}
		$steps   = self::steps_for( (string) $run['type'] );
		$current = array_search( $run['step'], $steps, true );
		$list    = array();
		foreach ( $steps as $i => $step ) {
			if ( 'done' === $run['step'] ) {
				$phase = 'done';
			} elseif ( false === $current ) {
				$phase = 'pending';
			} elseif ( $i < $current ) {
				$phase = 'done';
			} elseif ( $i === $current ) {
				$phase = 'current';
			} else {
				$phase = 'pending';
			}
			$progress = self::step_progress( $run, $step );
			if ( 'done' === $phase && 0 === $progress['total'] ) {
				$progress = array(
					'done'  => 1,
					'total' => 1,
				);
			}
			$list[] = array(
				'key'   => $step,
				'label' => Labels::step( $step ),
				'state' => $phase,
				'done'  => $progress['done'],
				'total' => $progress['total'],
			);
		}
		$log = array();
		foreach ( Logger::recent( (int) $run['id'], $after_log, 30 ) as $entry ) {
			$log[] = array(
				'id'      => (int) $entry['id'],
				'level'   => (string) $entry['level'],
				'time'    => mysql2date( 'H:i:s', get_date_from_gmt( (string) $entry['created_at'] ) ),
				'message' => (string) $entry['message'],
			);
		}
		return array(
			'run'   => array(
				'id'           => (int) $run['id'],
				'type'         => (string) $run['type'],
				'status'       => (string) $run['status'],
				'status_label' => Labels::run_status( (string) $run['status'] ),
				'step'         => (string) $run['step'],
				'step_label'   => Labels::step( (string) $run['step'] ),
				'message'      => (string) $run['message'],
			),
			'steps' => $list,
			'log'   => $log,
		);
	}
}
