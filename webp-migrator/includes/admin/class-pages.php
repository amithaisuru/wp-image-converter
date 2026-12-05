<?php
/**
 * Server-rendered admin pages.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator\Admin;

use WebPMigrator\Attachment_Converter;
use WebPMigrator\Cache_Purger;
use WebPMigrator\Environment;
use WebPMigrator\Installer;
use WebPMigrator\Labels;
use WebPMigrator\Logger;
use WebPMigrator\Path_Guard;
use WebPMigrator\Repository;
use WebPMigrator\Rollback;
use WebPMigrator\Runner;
use WebPMigrator\Settings;
use WebPMigrator\Trash;
use WebPMigrator\Usage_Cleanup;
use WebPMigrator\Usage_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Page renderers. Every page checks the capability; all output is escaped.
 */
final class Pages {

	/**
	 * Capability check.
	 */
	private static function guard(): void {
		if ( ! current_user_can( Installer::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'webp-migrator' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Page header.
	 *
	 * @param string $title Title.
	 */
	private static function open( string $title ): void {
		echo '<div class="wrap wpmig">';
		echo '<h1>' . esc_html( $title ) . '</h1>';
	}

	/**
	 * Page footer.
	 */
	private static function close(): void {
		echo '</div>';
	}

	/**
	 * Hidden nonce/action fields for an admin-post form.
	 *
	 * @param string $action Action.
	 * @param string $nonce  Nonce action.
	 */
	private static function post_fields( string $action, string $nonce ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( $nonce );
	}

	/**
	 * A control button posting to wpmig_control.
	 *
	 * @param int    $run_id  Run.
	 * @param string $op      Operation.
	 * @param string $label   Label.
	 * @param string $class   Button class.
	 * @param string $confirm Optional confirm message.
	 */
	private static function control_button( int $run_id, string $op, string $label, string $class = 'button', string $confirm = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpmig-inline-form">';
		self::post_fields( 'wpmig_control', 'wpmig_control' );
		echo '<input type="hidden" name="run_id" value="' . (int) $run_id . '" />';
		echo '<input type="hidden" name="op" value="' . esc_attr( $op ) . '" />';
		printf(
			'<button type="submit" class="%1$s"%2$s>%3$s</button>',
			esc_attr( $class ),
			'' !== $confirm ? ' data-wpmig-confirm-message="' . esc_attr( $confirm ) . '"' : '',
			esc_html( $label )
		);
		echo '</form>';
	}

	/* ---------------------------------------------------------------------
	 * Dashboard
	 * ------------------------------------------------------------------- */

	/**
	 * Dashboard page.
	 */
	public static function dashboard(): void {
		global $wpdb;
		self::guard();
		self::open( __( 'WebP Migrator', 'webp-migrator' ) );

		$counts     = Repository::status_counts();
		$bytes      = Repository::byte_totals();
		$mimes      = Attachment_Converter::CONVERTIBLE;
		$candidates = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN (" . Repository::placeholders( $mimes ) . ')',
				$mimes
			)
		);
		$converted  = 0;
		foreach ( Repository::CONVERTED_STATUSES as $status ) {
			$converted += $counts[ $status ] ?? 0;
		}
		$next_purge = Trash::next_purge();
		$saved      = max( 0, $bytes['before'] - $bytes['after'] );

		$cards = array(
			array( __( 'Candidates (not yet WebP)', 'webp-migrator' ), number_format_i18n( $candidates ) ),
			array( __( 'Converted', 'webp-migrator' ), number_format_i18n( $converted ) ),
			array( __( 'Skipped', 'webp-migrator' ), number_format_i18n( $counts['skipped'] ?? 0 ) ),
			array( __( 'Failed', 'webp-migrator' ), number_format_i18n( $counts['failed'] ?? 0 ) ),
			array( __( 'Needs review', 'webp-migrator' ), number_format_i18n( $counts['needs_review'] ?? 0 ) ),
			array( __( 'Space saved', 'webp-migrator' ), $saved ? size_format( $saved, 1 ) : '—' ),
			array( __( 'Plugin Trash size', 'webp-migrator' ), Trash::size() ? size_format( Trash::size(), 1 ) : '—' ),
			array( __( 'Next purge', 'webp-migrator' ), $next_purge ? wp_date( get_option( 'date_format' ), $next_purge ) : '—' ),
		);
		echo '<h2 class="screen-reader-text">' . esc_html__( 'Totals', 'webp-migrator' ) . '</h2>';
		echo '<ul class="wpmig-cards">';
		foreach ( $cards as $card ) {
			echo '<li class="wpmig-card"><span class="wpmig-card__label">' . esc_html( $card[0] ) . '</span><span class="wpmig-card__value">' . esc_html( $card[1] ) . '</span></li>';
		}
		echo '</ul>';

		$active = Repository::get_active_run();
		if ( $active ) {
			echo '<h2>' . esc_html__( 'Active run', 'webp-migrator' ) . '</h2>';
			self::run_progress( $active );
			self::run_controls( $active, true );
		} else {
			$check = Environment::check();
			self::environment_list( $check );
			echo '<p><a class="button button-primary button-hero" href="' . esc_url( Admin::url( 'migration' ) ) . '">' . esc_html__( 'Start migration', 'webp-migrator' ) . '</a></p>';
			$latest = Repository::latest_run();
			if ( $latest ) {
				echo '<p>' . esc_html(
					sprintf(
						/* translators: 1: run ID, 2: status, 3: date. */
						__( 'Last run: #%1$d, %2$s, %3$s.', 'webp-migrator' ),
						(int) $latest['id'],
						Labels::run_status( (string) $latest['status'] ),
						get_date_from_gmt( (string) $latest['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) )
					)
				) . ' <a href="' . esc_url( Admin::url( 'migration', array( 'run' => (int) $latest['id'] ) ) ) . '">' . esc_html__( 'Details', 'webp-migrator' ) . '</a></p>';
			}
		}
		self::close();
	}

	/**
	 * Environment check list.
	 *
	 * @param array $check Result of Environment::check().
	 */
	private static function environment_list( array $check ): void {
		echo '<div class="wpmig-env">';
		echo '<h2>' . esc_html__( 'Environment check', 'webp-migrator' ) . '</h2>';
		if ( ! $check['blockers'] && ! $check['warnings'] ) {
			echo '<p class="wpmig-ok">' . esc_html__( 'Everything looks fine.', 'webp-migrator' ) . '</p>';
		}
		$groups = array(
			'blockers' => array( 'error', __( 'Blocks the run', 'webp-migrator' ) ),
			'warnings' => array( 'warning', __( 'Warning', 'webp-migrator' ) ),
			'info'     => array( 'info', __( 'Info', 'webp-migrator' ) ),
		);
		echo '<ul class="wpmig-env__list">';
		foreach ( $groups as $key => $group ) {
			foreach ( $check[ $key ] as $entry ) {
				printf(
					'<li class="wpmig-env__item is-%1$s"><strong>%2$s:</strong> %3$s</li>',
					esc_attr( $group[0] ),
					esc_html( $group[1] ),
					esc_html( $entry['message'] )
				);
			}
		}
		echo '</ul></div>';
	}

	/* ---------------------------------------------------------------------
	 * Migration
	 * ------------------------------------------------------------------- */

	/**
	 * Migration page: step-by-step screen.
	 */
	public static function migration(): void {
		self::guard();
		self::open( __( 'Migration', 'webp-migrator' ) );

		$active = Repository::get_active_run();
		$run_id = isset( $_GET['run'] ) ? absint( wp_unslash( $_GET['run'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
		$run    = $run_id ? Repository::get_run( $run_id ) : ( $active ?: null );

		if ( ! $active ) {
			$check = Environment::check();
			echo '<section class="wpmig-section" aria-labelledby="wpmig-start-title">';
			echo '<h2 id="wpmig-start-title">' . esc_html__( '1. Environment check', 'webp-migrator' ) . '</h2>';
			self::environment_list( $check );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpmig-start">';
			self::post_fields( 'wpmig_start', 'wpmig_start' );
			echo '<p><label for="wpmig-backup"><input type="checkbox" id="wpmig-backup" name="wpmig_backup" value="1" required /> ';
			echo esc_html__( 'I have a current backup of the database and the uploads folder.', 'webp-migrator' ) . '</label></p>';
			echo '<p><label for="wpmig-auto"><input type="checkbox" id="wpmig-auto" name="wpmig_auto" value="1" /> ';
			echo esc_html__( 'Continue automatically after the preview, up to verification. (Moving originals to the Trash always needs a click.)', 'webp-migrator' ) . '</label></p>';
			printf(
				'<p><button type="submit" id="wpmig-start" class="button button-primary button-hero"%1$s>%2$s</button></p>',
				$check['blockers'] ? ' disabled data-blocked="1"' : '',
				esc_html__( 'Start migration', 'webp-migrator' )
			);
			echo '<p class="description">' . esc_html__( 'Order of work: WebP files are written next to the originals and the attachment records are switched; then references in the database are replaced (after a preview), caches are cleared and everything is verified. Originals are only moved to the Trash after you confirm.', 'webp-migrator' ) . '</p>';
			echo '</form></section>';
		}

		if ( $run && in_array( $run['type'], Runner::USAGE_TYPES, true ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'This run belongs to Media usage.', 'webp-migrator' ) . ' <a href="' . esc_url( Admin::url( 'usage' ) ) . '">' . esc_html__( 'Open Media usage', 'webp-migrator' ) . '</a></p></div>';
			$run = null;
		}
		if ( $run ) {
			echo '<section class="wpmig-section" aria-labelledby="wpmig-run-title">';
			/* translators: 1: run ID, 2: run type. */
			echo '<h2 id="wpmig-run-title">' . esc_html( sprintf( __( 'Run #%1$d (%2$s)', 'webp-migrator' ), (int) $run['id'], 'rollback' === $run['type'] ? __( 'rollback', 'webp-migrator' ) : __( 'migration', 'webp-migrator' ) ) ) . '</h2>';
			self::run_progress( $run );
			self::run_controls( $run, false );
			self::run_details( $run );
			echo '</section>';
		}
		self::close();
	}

	/**
	 * Step list with progress bars and the live log.
	 *
	 * @param array $run Run.
	 */
	private static function run_progress( array $run ): void {
		$payload = Runner::status_payload( $run );
		$log     = Logger::recent( (int) $run['id'], 0, 50 );
		$last    = $log ? (int) end( $log )['id'] : 0;
		printf(
			'<div class="wpmig-run" data-wpmig-run="%1$d" data-status="%2$s" data-last-log="%3$d">',
			(int) $run['id'],
			esc_attr( (string) $run['status'] ),
			(int) $last
		);
		echo '<p class="wpmig-run__head">' . esc_html__( 'Status:', 'webp-migrator' ) . ' <strong class="wpmig-run__status">' . esc_html( $payload['run']['status_label'] ) . '</strong></p>';
		echo '<p class="wpmig-run__message" role="status" aria-live="polite">' . esc_html( (string) $run['message'] ) . '</p>';
		echo '<ol class="wpmig-steps">';
		if ( 'migrate' === $run['type'] ) {
			echo '<li class="wpmig-step is-done"><span class="wpmig-step__label">' . esc_html( Labels::step( 'environment' ) ) . '</span> <span class="wpmig-step__state">' . esc_html__( 'Done', 'webp-migrator' ) . '</span></li>';
		}
		foreach ( $payload['steps'] as $step ) {
			$pct = $step['total'] > 0 ? (int) min( 100, round( $step['done'] * 100 / $step['total'] ) ) : ( 'done' === $step['state'] ? 100 : 0 );
			$id  = 'wpmig-step-' . $step['key'];
			printf(
				'<li class="wpmig-step is-%1$s" data-step="%2$s"><span class="wpmig-step__label" id="%3$s">%4$s</span> <span class="wpmig-step__state">%5$s</span> <progress max="100" value="%6$d" aria-labelledby="%3$s">%6$d%%</progress> <span class="wpmig-step__count">%7$s</span></li>',
				esc_attr( $step['state'] ),
				esc_attr( $step['key'] ),
				esc_attr( $id ),
				esc_html( $step['label'] ),
				esc_html( 'done' === $step['state'] ? __( 'Done', 'webp-migrator' ) : ( 'current' === $step['state'] ? __( 'In progress', 'webp-migrator' ) : __( 'Not started', 'webp-migrator' ) ) ),
				(int) $pct,
				esc_html( $step['total'] > 0 ? number_format_i18n( $step['done'] ) . ' / ' . number_format_i18n( $step['total'] ) : '' )
			);
		}
		echo '</ol>';
		echo '<h3>' . esc_html__( 'Live log', 'webp-migrator' ) . '</h3>';
		echo '<ul class="wpmig-log" aria-live="polite" aria-relevant="additions" tabindex="0">';
		foreach ( $log as $entry ) {
			printf(
				'<li class="is-%1$s"><time>%2$s</time> %3$s</li>',
				esc_attr( (string) $entry['level'] ),
				esc_html( mysql2date( 'H:i:s', get_date_from_gmt( (string) $entry['created_at'] ) ) ),
				esc_html( (string) $entry['message'] )
			);
		}
		echo '</ul>';
		echo '</div>';
	}

	/**
	 * Buttons for the run's state.
	 *
	 * @param array $run     Run.
	 * @param bool  $compact Dashboard variant.
	 */
	private static function run_controls( array $run, bool $compact ): void {
		$id = (int) $run['id'];
		echo '<div class="wpmig-controls">';
		switch ( $run['status'] ) {
			case 'running':
				self::control_button( $id, 'pause', __( 'Pause', 'webp-migrator' ) );
				self::control_button( $id, 'cancel', __( 'Cancel', 'webp-migrator' ), 'button button-link-delete', __( 'Cancel this run? Images converted so far keep working; you can start a new run later.', 'webp-migrator' ) );
				break;
			case 'paused':
				self::control_button( $id, 'resume', __( 'Resume', 'webp-migrator' ), 'button button-primary' );
				self::control_button( $id, 'cancel', __( 'Cancel', 'webp-migrator' ), 'button button-link-delete', __( 'Cancel this run?', 'webp-migrator' ) );
				break;
			case 'awaiting':
				if ( $compact ) {
					echo '<a class="button button-primary" href="' . esc_url( Admin::url( 'migration', array( 'run' => $id ) ) ) . '">' . esc_html__( 'Review and continue', 'webp-migrator' ) . '</a>';
				} elseif ( 'replace' === $run['step'] ) {
					self::control_button( $id, 'proceed', __( 'Apply replacements', 'webp-migrator' ), 'button button-primary' );
					self::control_button( $id, 'cancel', __( 'Cancel', 'webp-migrator' ), 'button button-link-delete', __( 'Cancel this run?', 'webp-migrator' ) );
				} elseif ( 'trash' === $run['step'] ) {
					self::control_button( $id, 'trash', __( 'Move originals of verified images to Trash', 'webp-migrator' ), 'button button-primary', __( 'Move the originals of all verified images (and images you force-selected) to the plugin Trash? You can restore them from the Trash page.', 'webp-migrator' ) );
					self::control_button( $id, 'finish', __( 'Finish and keep originals for now', 'webp-migrator' ) );
				}
				break;
		}
		echo '</div>';
	}

	/**
	 * Step details: preview counts, cache results, verification summary.
	 *
	 * @param array $run Run.
	 */
	private static function run_details( array $run ): void {
		$state = $run['state'];

		$scan = $state['scan'] ?? array();
		if ( isset( $scan['total'] ) ) {
			echo '<h3>' . esc_html__( 'Scan summary', 'webp-migrator' ) . '</h3><p>' . esc_html(
				sprintf(
					/* translators: 1: attachments scanned, 2: queued, 3: earlier conversions adopted, 4: skipped. */
					__( '%1$d attachments scanned: %2$d queued for conversion, %3$d earlier conversions picked up, %4$d skipped (not convertible).', 'webp-migrator' ),
					(int) $scan['done'],
					(int) $scan['queued'],
					(int) $scan['adopted'],
					(int) $scan['skipped']
				)
			) . '</p>';
		}
		$convert = $state['convert'] ?? array();
		if ( isset( $convert['total'] ) ) {
			echo '<h3>' . esc_html__( 'Conversion', 'webp-migrator' ) . '</h3><p>' . esc_html(
				sprintf(
					/* translators: 1: converted, 2: skipped, 3: failed. */
					__( '%1$d converted, %2$d skipped, %3$d failed.', 'webp-migrator' ),
					(int) $convert['converted'],
					(int) $convert['skipped'],
					(int) $convert['failed']
				)
			) . ' <a href="' . esc_url( Admin::url( 'images' ) ) . '">' . esc_html__( 'View images', 'webp-migrator' ) . '</a></p>';
		}

		foreach ( array( 'preview', 'replace', 'reverse_replace' ) as $step ) {
			$s = $state[ $step ] ?? array();
			if ( empty( $s['stats'] ) && ! isset( $s['tables'] ) ) {
				continue;
			}
			echo '<h3>' . esc_html( 'preview' === $step ? __( 'Dry-run preview', 'webp-migrator' ) : Labels::step( $step ) ) . '</h3>';
			if ( empty( $s['stats'] ) ) {
				echo '<p>' . esc_html__( 'No references found so far.', 'webp-migrator' ) . '</p>';
				continue;
			}
			echo '<table class="widefat striped wpmig-stats"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Table and column', 'webp-migrator' ) . '</th>';
			echo '<th scope="col" class="num">' . esc_html__( 'Rows', 'webp-migrator' ) . '</th>';
			echo '<th scope="col" class="num">' . esc_html__( 'References', 'webp-migrator' ) . '</th>';
			echo '<th scope="col" class="num">' . esc_html__( 'Unchangeable', 'webp-migrator' ) . '</th>';
			echo '<th scope="col" class="num">' . esc_html__( 'Other domains', 'webp-migrator' ) . '</th>';
			echo '</tr></thead><tbody>';
			$totals = array( 0, 0, 0, 0 );
			foreach ( $s['stats'] as $key => $row ) {
				printf(
					'<tr><td><code>%1$s</code></td><td class="num">%2$s</td><td class="num">%3$s</td><td class="num">%4$s</td><td class="num">%5$s</td></tr>',
					esc_html( (string) $key ),
					esc_html( number_format_i18n( (int) $row['rows'] ) ),
					esc_html( number_format_i18n( (int) $row['refs'] ) ),
					esc_html( number_format_i18n( (int) $row['blocked'] ) ),
					esc_html( number_format_i18n( (int) $row['foreign'] ) )
				);
				$totals[0] += (int) $row['rows'];
				$totals[1] += (int) $row['refs'];
				$totals[2] += (int) $row['blocked'];
				$totals[3] += (int) $row['foreign'];
			}
			printf(
				'</tbody><tfoot><tr><th scope="row">%1$s</th><td class="num">%2$s</td><td class="num">%3$s</td><td class="num">%4$s</td><td class="num">%5$s</td></tr></tfoot></table>',
				esc_html__( 'Total', 'webp-migrator' ),
				esc_html( number_format_i18n( $totals[0] ) ),
				esc_html( number_format_i18n( $totals[1] ) ),
				esc_html( number_format_i18n( $totals[2] ) ),
				esc_html( number_format_i18n( $totals[3] ) )
			);
			if ( 'preview' !== $step ) {
				echo '<p>' . esc_html(
					sprintf(
						/* translators: 1: cells changed, 2: conflicts. */
						__( '%1$d cells changed, %2$d conflicts.', 'webp-migrator' ),
						(int) ( $s['changed'] ?? 0 ),
						(int) ( $s['conflicts'] ?? 0 )
					)
				) . '</p>';
			} elseif ( $totals[2] || $totals[3] ) {
				echo '<p><a href="' . esc_url( Admin::url( 'reports', array( 'type' => $totals[2] ? 'unchangeable' : 'foreign_host' ) ) ) . '">' . esc_html__( 'See the details in Reports', 'webp-migrator' ) . '</a></p>';
			}
		}

		$caches = $state['caches'] ?? array();
		if ( isset( $caches['results'] ) ) {
			echo '<h3>' . esc_html__( 'Caches', 'webp-migrator' ) . '</h3><ul class="wpmig-list">';
			foreach ( (array) $caches['results'] as $result ) {
				printf(
					'<li>%1$s: %2$s</li>',
					esc_html( (string) $result['label'] ),
					'done' === $result['status'] ? esc_html__( 'cleared', 'webp-migrator' ) : esc_html__( 'failed (see log)', 'webp-migrator' )
				);
			}
			echo '</ul><p>' . esc_html__( 'Please also do these steps manually:', 'webp-migrator' ) . '</p><ul class="wpmig-list">';
			foreach ( Cache_Purger::manual_steps() as $step ) {
				echo '<li>' . esc_html( $step ) . '</li>';
			}
			echo '</ul>';
		}

		$verify = $state['verify'] ?? array();
		if ( isset( $verify['verified'] ) ) {
			echo '<h3>' . esc_html__( 'Verification', 'webp-migrator' ) . '</h3><p>' . esc_html(
				sprintf(
					/* translators: 1: verified, 2: needs review. */
					__( '%1$d images verified, %2$d need review.', 'webp-migrator' ),
					(int) $verify['verified'],
					(int) $verify['review']
				)
			) . '</p>';
			if ( (int) $verify['review'] ) {
				echo '<p>' . esc_html__( 'Images that need review still have old references (listed in Reports). Retry the replacement, edit the content, dismiss the finding, or force-move their originals to the Trash; the redirect safety net covers old URLs.', 'webp-migrator' ) . ' <a href="' . esc_url( Admin::url( 'reports' ) ) . '">' . esc_html__( 'Open Reports', 'webp-migrator' ) . '</a></p>';
			}
		}

		$trash = $state['trash'] ?? array();
		if ( isset( $trash['total'] ) ) {
			echo '<h3>' . esc_html__( 'Trash', 'webp-migrator' ) . '</h3><p>' . esc_html(
				sprintf(
					/* translators: 1: processed, 2: failed. */
					__( 'Originals of %1$d images processed, %2$d could not be moved.', 'webp-migrator' ),
					(int) $trash['done'],
					(int) $trash['failed']
				)
			) . '</p>';
		}
	}

	/* ---------------------------------------------------------------------
	 * Images
	 * ------------------------------------------------------------------- */

	/**
	 * Images page (list, files view, rollback confirmation).
	 */
	public static function images(): void {
		self::guard();
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.

		if ( 'files' === $view ) {
			self::image_files( isset( $_GET['item'] ) ? absint( wp_unslash( $_GET['item'] ) ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( 'rollback' === $view ) {
			self::rollback_confirm( isset( $_GET['attachment'] ) ? absint( wp_unslash( $_GET['attachment'] ) ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		self::open( __( 'Images', 'webp-migrator' ) );
		$table = new Images_Table();
		$table->prepare_items();
		$table->views();
		echo '<form method="post" action="' . esc_url( Admin::url( 'images' ) ) . '">';
		if ( isset( $_REQUEST['status'] ) && is_scalar( $_REQUEST['status'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<input type="hidden" name="status" value="' . esc_attr( sanitize_key( wp_unslash( $_REQUEST['status'] ) ) ) . '" />'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		$table->search_box( __( 'Search images', 'webp-migrator' ), 'wpmig-images' );
		$table->display();
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'Rolled-back images are not converted again unless you retry them. Excluded images are never converted.', 'webp-migrator' ) . '</p>';
		self::close();
	}

	/**
	 * Old → new file map of one item.
	 *
	 * @param int $item_id Item.
	 */
	private static function image_files( int $item_id ): void {
		$item = $item_id ? Repository::get_item( $item_id ) : null;
		self::open( __( 'Image files', 'webp-migrator' ) );
		echo '<p><a href="' . esc_url( Admin::url( 'images' ) ) . '">&larr; ' . esc_html__( 'Back to images', 'webp-migrator' ) . '</a></p>';
		if ( ! $item ) {
			echo '<p>' . esc_html__( 'Image not found.', 'webp-migrator' ) . '</p>';
			self::close();
			return;
		}
		$aid = (int) $item['attachment_id'];
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: title, 2: attachment ID, 3: status. */
				__( '%1$s (ID %2$d) — %3$s', 'webp-migrator' ),
				get_the_title( $aid ),
				$aid,
				Labels::status( (string) $item['status'] )
			)
		) . '</p>';
		$files = Repository::files_for_item( $item_id );
		if ( ! $files ) {
			echo '<p>' . esc_html__( 'No files recorded for this image.', 'webp-migrator' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr>';
			foreach ( array( __( 'Kind', 'webp-migrator' ), __( 'Old file', 'webp-migrator' ), __( 'New file', 'webp-migrator' ), __( 'Before', 'webp-migrator' ), __( 'After', 'webp-migrator' ), __( 'Status', 'webp-migrator' ) ) as $head ) {
				echo '<th scope="col">' . esc_html( $head ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $files as $file ) {
				printf(
					'<tr><td>%1$s</td><td><code>%2$s</code></td><td><code>%3$s</code></td><td>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
					esc_html( str_replace( ',', ', ', (string) $file['kind'] ) ),
					esc_html( (string) $file['old_rel'] ),
					esc_html( '' !== (string) $file['new_rel'] ? (string) $file['new_rel'] : '—' ),
					esc_html( $file['old_bytes'] ? size_format( (int) $file['old_bytes'], 1 ) : '—' ),
					esc_html( $file['new_bytes'] ? size_format( (int) $file['new_bytes'], 1 ) : '—' ),
					esc_html( (string) $file['status'] . ( '' !== (string) $file['error'] ? ' (' . $file['error'] . ')' : '' ) )
				);
			}
			echo '</tbody></table>';
			echo '<p class="description">' . esc_html__( 'Paths are relative to the uploads folder.', 'webp-migrator' ) . '</p>';
		}
		self::close();
	}

	/**
	 * Rollback confirmation for one attachment.
	 *
	 * @param int $aid Attachment.
	 */
	private static function rollback_confirm( int $aid ): void {
		$item = $aid ? Repository::get_item_by_attachment( $aid ) : null;
		self::open( __( 'Roll back image', 'webp-migrator' ) );
		if ( ! $item || ! Rollback::can_rollback( $item ) ) {
			echo '<p>' . esc_html__( 'This image cannot be rolled back.', 'webp-migrator' ) . '</p>';
			self::close();
			return;
		}
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: title, 2: ID. */
				__( 'Roll back “%1$s” (ID %2$d)? The original files are moved back, references are changed back to the old file names, the attachment record is restored, caches are cleared and the WebP files are deleted.', 'webp-migrator' ),
				get_the_title( $aid ),
				$aid
			)
		) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::post_fields( 'wpmig_rollback', 'wpmig_rollback_' . $aid );
		echo '<input type="hidden" name="attachment_id" value="' . (int) $aid . '" />';
		submit_button( __( 'Roll back', 'webp-migrator' ), 'primary', 'submit', false );
		echo ' <a class="button" href="' . esc_url( Admin::url( 'images' ) ) . '">' . esc_html__( 'Cancel', 'webp-migrator' ) . '</a>';
		echo '</form>';
		self::close();
	}

	/* ---------------------------------------------------------------------
	 * Reports
	 * ------------------------------------------------------------------- */

	/**
	 * Reports page.
	 */
	public static function reports(): void {
		self::guard();
		self::open( __( 'Reports', 'webp-migrator' ) );
		$table   = new Findings_Table();
		$current = $table->type();
		$counts  = Repository::finding_counts();

		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Report types', 'webp-migrator' ) . '">';
		foreach ( Labels::finding_types() as $type => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s <span class="count">(%5$s)</span></a>',
				esc_url( Admin::url( 'reports', array( 'type' => $type ) ) ),
				$current === $type ? ' nav-tab-active' : '',
				$current === $type ? ' aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $counts[ $type ] ?? 0 ) )
			);
		}
		echo '</nav>';

		$descriptions = array(
			'remaining_ref' => __( 'Old file references that are still in the database after replacement. Edit the content, retry the replacement, dismiss, or force-move the originals to the Trash.', 'webp-migrator' ),
			'foreign_host'  => __( 'References to your files on other domains. They were left unchanged, because they may be links to other WordPress sites. Add the host to the allowlist in Settings if it is yours.', 'webp-migrator' ),
			'file_ref'      => __( 'Theme and plugin files that mention old upload paths. These files are never edited; update them by hand.', 'webp-migrator' ),
			'orphan'        => __( 'Image files in uploads that belong to no attachment. Nothing was changed.', 'webp-migrator' ),
			'unchangeable'  => __( 'Data that references converted images but cannot be changed safely (custom-serialized objects, corrupt serialized data, unexpected encodings).', 'webp-migrator' ),
			'encoded'       => __( 'Base64 or compressed values that seem to contain old upload URLs. They were not changed.', 'webp-migrator' ),
			'conflict'      => __( 'Rows that changed while they were being updated, or could not be written.', 'webp-migrator' ),
			'no_pk'         => __( 'Tables without a single-column primary key cannot be updated safely and were not scanned.', 'webp-migrator' ),
		);
		echo '<p class="description">' . esc_html( $descriptions[ $current ] ?? '' ) . '</p>';

		echo '<div class="wpmig-report-actions">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpmig-inline-form">';
		self::post_fields( 'wpmig_export', 'wpmig_export' );
		echo '<input type="hidden" name="type" value="' . esc_attr( $current ) . '" />';
		submit_button( __( 'Export CSV', 'webp-migrator' ), 'secondary', 'submit', false );
		echo '</form>';
		if ( 'remaining_ref' === $current && ( Repository::status_counts()['needs_review'] ?? 0 ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpmig-inline-form">';
			self::post_fields( 'wpmig_retry_review', 'wpmig_retry_review' );
			submit_button( __( 'Retry replacement for all images that need review', 'webp-migrator' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		$show_dismissed = ! empty( $_GET['dismissed'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		printf(
			'<a class="button-link" href="%1$s">%2$s</a>',
			esc_url( Admin::url( 'reports', array( 'type' => $current, 'dismissed' => $show_dismissed ? 0 : 1 ) ) ),
			$show_dismissed ? esc_html__( 'Hide dismissed', 'webp-migrator' ) : esc_html__( 'Show dismissed', 'webp-migrator' )
		);
		echo '</div>';

		$table->prepare_items();
		echo '<form method="post" action="' . esc_url( Admin::url( 'reports', array( 'type' => $current ) ) ) . '">';
		echo '<input type="hidden" name="type" value="' . esc_attr( $current ) . '" />';
		$table->display();
		echo '</form>';
		self::close();
	}

	/* ---------------------------------------------------------------------
	 * Media usage
	 * ------------------------------------------------------------------- */

	/**
	 * Media usage page: scan, summary and lists; or the "where used" view of one image.
	 */
	public static function usage(): void {
		self::guard();
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
		if ( 'where' === $view ) {
			self::usage_where();
			return;
		}
		if ( 'remove' === $view ) {
			self::usage_remove_confirm();
			return;
		}
		self::open( __( 'Media usage', 'webp-migrator' ) );
		echo '<p>' . esc_html__( 'Finds out which images are used on the site and where: by URL in every database table, by ID (featured images, blocks, galleries, logos, widgets, custom fields) and in theme, plugin and CSS files. The scan only reads; nothing is changed or deleted.', 'webp-migrator' ) . '</p>';

		$active = Repository::get_active_run();
		$latest = Usage_Store::latest();
		if ( $active && in_array( $active['type'], Runner::USAGE_TYPES, true ) ) {
			$titles = array(
				/* translators: %d: run ID. */
				'usage'           => __( 'Scan #%d', 'webp-migrator' ),
				/* translators: %d: run ID. */
				'cleanup'         => __( 'Moving unused images to the plugin Trash (run #%d)', 'webp-migrator' ),
				/* translators: %d: run ID. */
				'cleanup_restore' => __( 'Restoring removed images (run #%d)', 'webp-migrator' ),
			);
			echo '<section class="wpmig-section" aria-labelledby="wpmig-usage-run-title">';
			echo '<h2 id="wpmig-usage-run-title">' . esc_html( sprintf( $titles[ $active['type'] ], (int) $active['id'] ) ) . '</h2>';
			self::run_progress( $active );
			self::run_controls( $active, false );
			echo '</section>';
		} elseif ( $active ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'A migration or rollback is active. Start the media usage scan when it has finished.', 'webp-migrator' ) . ' <a href="' . esc_url( Admin::url( 'migration' ) ) . '">' . esc_html__( 'View the run', 'webp-migrator' ) . '</a></p></div>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			self::post_fields( 'wpmig_usage_start', 'wpmig_usage_start' );
			printf( '<p><button type="submit" class="button button-primary">%s</button></p>', esc_html( $latest ? __( 'Scan again', 'webp-migrator' ) : __( 'Scan media usage', 'webp-migrator' ) ) );
			echo '</form>';
		}

		if ( ! $latest ) {
			if ( ! $active ) {
				echo '<p>' . esc_html__( 'No scan yet.', 'webp-migrator' ) . '</p>';
			}
			self::close();
			return;
		}
		$current = Usage_Table::current_view();
		echo '<div class="wpmig-usage-top">';
		self::usage_summary( $latest, $current );
		if ( ! $active ) {
			self::usage_remove_panel( $latest );
		}
		echo '</div>';
		self::usage_notes( $latest );

		$views        = Usage_Table::views_def();
		$descriptions = array(
			'unused'     => __( 'Media Library images that nothing on the site refers to, by URL or by ID. Check before removing: uses from outside the site (emails, other sites) and IDs written only in custom code cannot be detected.', 'webp-migrator' ),
			'weak'       => __( 'Media Library images used only in drafts, trashed posts, revisions, inactive themes or plugins, or caches and indexes. They are not visible on the site now.', 'webp-migrator' ),
			'used'       => __( 'Media Library images used on the site. Open an image to see every place it is used.', 'webp-migrator' ),
			'all'        => '',
			'stray'      => __( 'Image files in the uploads folder that belong to no Media Library image and that nothing refers to. They are not part of the Media Library numbers. These are the most likely to be left-overs.', 'webp-migrator' ),
			'stray_weak' => __( 'Files that belong to no Media Library image and are used only in drafts, trashed posts or caches.', 'webp-migrator' ),
			'stray_used' => __( 'Files that belong to no Media Library image but are used on the site, for example an image URL typed into a post. Keep them.', 'webp-migrator' ),
			'stray_all'  => '',
			'removed'    => __( 'Moved to the plugin Trash from this scan. Restore them from the Trash page.', 'webp-migrator' ),
		);
		echo '<h2 class="wpmig-usage-list-title">' . esc_html( $views[ $current ][0] ) . '</h2>';
		if ( '' !== $descriptions[ $current ] ) {
			echo '<p class="description">' . esc_html( $descriptions[ $current ] ) . '</p>';
		}

		echo '<div class="wpmig-report-actions">';
		foreach ( array( 'images' => __( 'Export this list (CSV)', 'webp-migrator' ), 'places' => __( 'Export all places of use (CSV)', 'webp-migrator' ) ) as $what => $label ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpmig-inline-form">';
			self::post_fields( 'wpmig_usage_export', 'wpmig_usage_export' );
			echo '<input type="hidden" name="usage" value="' . esc_attr( $current ) . '" />';
			echo '<input type="hidden" name="what" value="' . esc_attr( $what ) . '" />';
			submit_button( $label, 'secondary', 'submit', false );
			echo '</form>';
		}
		echo '</div>';

		$table = new Usage_Table( (int) $latest['id'] );
		$table->prepare_items();
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="wpmig-usage" />';
		echo '<input type="hidden" name="usage" value="' . esc_attr( $current ) . '" />';
		$table->search_box( __( 'Search file name or image ID', 'webp-migrator' ), 'wpmig-usage' );
		$table->display();
		echo '</form>';
		self::close();
	}

	/**
	 * Count or size of one group and status in the latest scan.
	 *
	 * @param array  $latest Scan summary.
	 * @param string $group  library|stray.
	 * @param string $status used|weak|unused|removed.
	 * @param string $field  n|bytes.
	 */
	private static function usage_count( array $latest, string $group, string $status, string $field = 'n' ): int {
		return (int) ( $latest['counts'][ $group ][ $status ][ $field ] ?? 0 );
	}

	/**
	 * Summary of the latest scan as one table: a column per group (Media Library images,
	 * files not in the Media Library) and a row per status, total first. The two columns never
	 * overlap. Every number opens its list. Built from WordPress admin table markup, so it
	 * reads correctly with core styles alone.
	 *
	 * @param array  $latest  Scan summary.
	 * @param string $current Current list view.
	 */
	private static function usage_summary( array $latest, string $current ): void {
		$columns = array(
			'library' => array(
				'title' => __( 'Media Library images', 'webp-migrator' ),
				'views' => array(
					'total'  => 'all',
					'used'   => 'used',
					'weak'   => 'weak',
					'unused' => 'unused',
				),
			),
			'stray'   => array(
				'title' => __( 'Files not in the Media Library', 'webp-migrator' ),
				'views' => array(
					'total'  => 'stray_all',
					'used'   => 'stray_used',
					'weak'   => 'stray_weak',
					'unused' => 'stray',
				),
			),
		);
		$rows    = array(
			'total'  => __( 'Total', 'webp-migrator' ),
			'used'   => __( 'Used', 'webp-migrator' ),
			'weak'   => __( 'Only in drafts, trashed posts or caches', 'webp-migrator' ),
			'unused' => __( 'Unused', 'webp-migrator' ),
		);

		echo '<div class="wpmig-usage-summary">';
		echo '<table class="widefat wpmig-usage-matrix">';
		echo '<caption class="screen-reader-text">' . esc_html__( 'Images found by the last scan', 'webp-migrator' ) . '</caption>';
		echo '<thead><tr><td></td>';
		foreach ( $columns as $column ) {
			echo '<th scope="col" class="num">' . esc_html( $column['title'] ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row => $label ) {
			echo '<tr class="is-' . esc_attr( $row ) . '">';
			echo '<th scope="row"><span class="wpmig-dot is-' . esc_attr( $row ) . '" aria-hidden="true"></span>' . esc_html( $label ) . '</th>';
			foreach ( $columns as $group => $column ) {
				if ( 'total' === $row ) {
					$count = self::usage_count( $latest, $group, 'used' ) + self::usage_count( $latest, $group, 'weak' ) + self::usage_count( $latest, $group, 'unused' );
				} else {
					$count = self::usage_count( $latest, $group, $row );
				}
				$view = $column['views'][ $row ];
				$size = 'unused' === $row ? self::usage_count( $latest, $group, 'unused', 'bytes' ) : 0;
				echo '<td class="num' . ( $current === $view ? ' is-current' : '' ) . '">';
				if ( $count ) {
					printf(
						'<a href="%1$s"%2$s>%3$s</a>',
						esc_url( Admin::url( 'usage', array( 'usage' => $view ) ) ),
						$current === $view ? ' aria-current="page"' : '',
						esc_html( number_format_i18n( $count ) )
					);
				} else {
					echo '0';
				}
				if ( $size ) {
					echo '<br><span class="description">' . esc_html( size_format( $size, 1 ) ) . '</span>';
				}
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Each Media Library image counts once, with all its sizes. Files not in the Media Library are files in the uploads folder that no Media Library image owns; they are counted on their own and never in the Media Library column.', 'webp-migrator' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Notes about the latest scan: removed items, date, what was not checked.
	 *
	 * @param array $latest Scan summary.
	 */
	private static function usage_notes( array $latest ): void {
		$removed_images = self::usage_count( $latest, 'library', 'removed' );
		$removed_files  = self::usage_count( $latest, 'stray', 'removed' );
		if ( $removed_images || $removed_files ) {
			printf(
				'<p class="wpmig-usage-removed">%1$s <a href="%2$s">%3$s</a> · <a href="%4$s">%5$s</a></p>',
				esc_html(
					sprintf(
						/* translators: 1: number of images, 2: number of files. */
						__( 'Moved to the plugin Trash since this scan: %1$s Media Library images and %2$s files not in the Media Library. They are not counted above.', 'webp-migrator' ),
						number_format_i18n( $removed_images ),
						number_format_i18n( $removed_files )
					)
				),
				esc_url( Admin::url( 'usage', array( 'usage' => 'removed' ) ) ),
				esc_html__( 'List them', 'webp-migrator' ),
				esc_url( Admin::url( 'trash' ) ),
				esc_html__( 'Open the plugin Trash', 'webp-migrator' )
			);
		}

		$notes = array();
		/* translators: %s: date and time. */
		$notes[] = sprintf( __( 'Last scan finished %s.', 'webp-migrator' ), get_date_from_gmt( (string) ( $latest['finished_at'] ?? '' ), get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );
		if ( ! empty( $latest['missing'] ) ) {
			/* translators: %d: number of files. */
			$notes[] = sprintf( _n( '%d file listed in the Media Library is missing on disk.', '%d files listed in the Media Library are missing on disk.', (int) $latest['missing'], 'webp-migrator' ), (int) $latest['missing'] );
		}
		if ( ! empty( $latest['skipped'] ) ) {
			/* translators: %d: number of images. */
			$notes[] = sprintf( _n( '%d image was not checked because its file is not in the uploads folder (for example offloaded to cloud storage).', '%d images were not checked because their files are not in the uploads folder (for example offloaded to cloud storage).', (int) $latest['skipped'], 'webp-migrator' ), (int) $latest['skipped'] );
		}
		if ( ! empty( $latest['no_pk'] ) ) {
			/* translators: %s: table names. */
			$notes[] = sprintf( __( 'Not scanned (no single-column primary key): %s.', 'webp-migrator' ), implode( ', ', array_map( 'strval', (array) $latest['no_pk'] ) ) );
		}
		if ( empty( $latest['code'] ) ) {
			$notes[] = __( 'Theme and plugin files were not scanned (see Settings).', 'webp-migrator' );
		}
		if ( empty( $latest['revisions'] ) ) {
			$notes[] = __( 'Revisions were not scanned (see Settings).', 'webp-migrator' );
		}
		echo '<ul class="wpmig-list">';
		foreach ( $notes as $note ) {
			echo '<li>' . esc_html( $note ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * "Remove unused" panel: one tick per group, leading to the confirmation screen.
	 * Unused Media Library images are ticked by default; files not in the Media Library are not.
	 *
	 * @param array $latest Scan summary.
	 */
	private static function usage_remove_panel( array $latest ): void {
		$library = self::usage_count( $latest, 'library', 'unused' );
		$stray   = self::usage_count( $latest, 'stray', 'unused' );
		if ( ! $library && ! $stray ) {
			return;
		}
		$options = array(
			'unused' => array(
				'count'   => $library,
				/* translators: %s: number of images. */
				'label'   => sprintf( _n( '%s unused Media Library image', '%s unused Media Library images', $library, 'webp-migrator' ), number_format_i18n( $library ) ),
				'detail'  => sprintf(
					/* translators: %s: size. */
					__( '%s. Removed from the Media Library, all sizes included.', 'webp-migrator' ),
					size_format( self::usage_count( $latest, 'library', 'unused', 'bytes' ), 1 ) ?: '0 B'
				),
				'checked' => $library > 0,
			),
			'stray'  => array(
				'count'   => $stray,
				/* translators: %s: number of files. */
				'label'   => sprintf( _n( '%s unused file not in the Media Library', '%s unused files not in the Media Library', $stray, 'webp-migrator' ), number_format_i18n( $stray ) ),
				'detail'  => sprintf(
					/* translators: %s: size. */
					__( '%s. Files in the uploads folder that no Media Library image owns.', 'webp-migrator' ),
					size_format( self::usage_count( $latest, 'stray', 'unused', 'bytes' ), 1 ) ?: '0 B'
				),
				'checked' => false,
			),
		);
		echo '<div class="card wpmig-remove-panel">';
		echo '<h2 class="title">' . esc_html__( 'Remove unused', 'webp-migrator' ) . '</h2>';
		echo '<p>' . esc_html__( 'Tick what to move to the plugin Trash. Only what you tick is moved; the next screen lists it before anything moves, and everything can be restored.', 'webp-migrator' ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="wpmig-usage" />';
		echo '<input type="hidden" name="view" value="remove" />';
		echo '<input type="hidden" name="all" value="1" />';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'What to remove', 'webp-migrator' ) . '</legend>';
		foreach ( $options as $view => $option ) {
			$id = 'wpmig-remove-' . $view;
			printf(
				'<p class="wpmig-remove-panel__option"><label for="%1$s"><input type="checkbox" id="%1$s" name="views[]" value="%2$s"%3$s%4$s /> <strong>%5$s</strong></label><br><span class="description">%6$s</span></p>',
				esc_attr( $id ),
				esc_attr( $view ),
				$option['checked'] ? ' checked' : '',
				$option['count'] ? '' : ' disabled',
				esc_html( $option['label'] ),
				esc_html( $option['detail'] )
			);
		}
		echo '</fieldset>';
		echo '<p><button type="submit" class="button button-primary" id="wpmig-remove-review">' . esc_html__( 'Review what will be moved…', 'webp-migrator' ) . '</button></p>';
		echo '</form></div>';
	}

	/**
	 * Confirmation before moving unused images or files to the plugin Trash.
	 */
	private static function usage_remove_confirm(): void {
		$all = ! empty( $_GET['all'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view; the action has its own nonce.
		if ( isset( $_GET['views'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
			$views = Usage_Cleanup::clean_views( array_map( 'sanitize_key', (array) wp_unslash( $_GET['views'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_key and the whitelist.
		} else {
			$views = Usage_Cleanup::clean_views( array( Usage_Table::current_view() ) );
		}
		$raw  = isset( $_GET['ids'] ) ? sanitize_text_field( wp_unslash( $_GET['ids'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
		$ids  = $all ? array() : Usage_Cleanup::clean_ids( explode( ',', $raw ) );
		$back = Admin::url( 'usage', array( 'usage' => 1 === count( $views ) ? $views[0] : 'unused' ) );
		self::open( __( 'Move unused images to the plugin Trash', 'webp-migrator' ) );
		echo '<p><a href="' . esc_url( $back ) . '">&larr; ' . esc_html__( 'Back to Media usage', 'webp-migrator' ) . '</a></p>';

		$scan = Usage_Store::latest();
		if ( ! $scan || ! $views || ( ! $all && ! $ids ) ) {
			echo '<p>' . esc_html__( 'Nothing to move. On the Media usage page, tick unused Media Library images, unused files not in the Media Library, or both.', 'webp-migrator' ) . '</p>';
			self::close();
			return;
		}
		$preview = Usage_Cleanup::preview( $views, $ids, 50 );
		if ( ! $preview['count'] ) {
			echo '<p>' . esc_html__( 'None of the selected images can be moved to the plugin Trash (they may be in use now or already removed).', 'webp-migrator' ) . '</p>';
			self::close();
			return;
		}

		// What is included, per group, and what is explicitly left alone.
		$library = in_array( 'unused', $views, true ) ? Usage_Cleanup::preview( array( 'unused' ), $ids, 0 ) : null;
		$stray   = in_array( 'stray', $views, true ) ? Usage_Cleanup::preview( array( 'stray' ), $ids, 0 ) : null;
		echo '<h2>' . esc_html__( 'What will be moved', 'webp-migrator' ) . '</h2>';
		echo '<div class="wpmig-remove-summary">';
		if ( $library && $library['count'] ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html(
				/* translators: 1: number of images, 2: number of files, 3: size. */
				sprintf( _n( '%1$s Media Library image (%2$s files, %3$s)', '%1$s Media Library images (%2$s files, %3$s)', $library['count'], 'webp-migrator' ), number_format_i18n( $library['count'] ), number_format_i18n( $library['files'] ), size_format( $library['bytes'], 1 ) ?: '0 B' )
			) . '</strong> ' . esc_html__( 'are removed from the Media Library; their files go to the plugin Trash.', 'webp-migrator' ) . '</p></div>';
		}
		if ( $stray && $stray['count'] ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html(
				/* translators: 1: number of files, 2: size. */
				sprintf( _n( '%1$s file not in the Media Library (%2$s)', '%1$s files not in the Media Library (%2$s)', $stray['count'], 'webp-migrator' ), number_format_i18n( $stray['count'] ), size_format( $stray['bytes'], 1 ) ?: '0 B' )
			) . '</strong> ' . esc_html__( 'go to the plugin Trash.', 'webp-migrator' ) . '</p></div>';
		}
		if ( $all ) {
			$left_library = self::usage_count( $scan, 'library', 'unused' );
			$left_stray   = self::usage_count( $scan, 'stray', 'unused' );
			if ( ! $library && $left_library ) {
				/* translators: %s: number of images. */
				echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( _n( 'Not included: %s unused Media Library image. It stays in the Media Library.', 'Not included: %s unused Media Library images. They stay in the Media Library.', $left_library, 'webp-migrator' ), number_format_i18n( $left_library ) ) ) . '</p></div>';
			}
			if ( ! $stray && $left_stray ) {
				/* translators: %s: number of files. */
				echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( _n( 'Not included: %s unused file not in the Media Library. It stays where it is.', 'Not included: %s unused files not in the Media Library. They stay where they are.', $left_stray, 'webp-migrator' ), number_format_i18n( $left_stray ) ) ) . '</p></div>';
			}
		}
		echo '</div>';

		$days = (int) Settings::get( 'trash_retention_days' );
		echo '<ul class="wpmig-list">';
		echo '<li>' . esc_html(
			$days > 0
				/* translators: %d: days. */
				? sprintf( _n( 'You can restore them from the plugin Trash page for %d day; after that they are deleted permanently.', 'You can restore them from the plugin Trash page for %d days; after that they are deleted permanently.', $days, 'webp-migrator' ), $days )
				: __( 'You can restore them from the plugin Trash page until you delete them there.', 'webp-migrator' )
		) . '</li>';
		echo '<li>' . esc_html__( 'The plugin Trash is separate from the WordPress trash: removed images do not appear in Media > Library while they are there.', 'webp-migrator' ) . '</li>';
		if ( $library ) {
			echo '<li>' . esc_html__( 'Restoring brings each image back to the Media Library with the same ID, title, alt text and files.', 'webp-migrator' ) . '</li>';
		}
		echo '<li>' . esc_html__( 'Uses from outside the site (emails, other sites, shared links) and IDs used only in custom code were not detected. Check the list before you continue.', 'webp-migrator' ) . '</li>';
		echo '<li>' . esc_html__( 'Images that became used since the scan (featured image, logo, site icon), files that were added to the Media Library since, and files shared by two images are skipped.', 'webp-migrator' ) . '</li>';
		echo '</ul>';

		$changed = Usage_Cleanup::changes_since_scan( $scan );
		if ( $changed ) {
			/* translators: %d: number of posts. */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( _n( '%d post or page was edited after the last scan. Scan again first, so nothing that is used now is removed.', '%d posts or pages were edited after the last scan. Scan again first, so nothing that is used now is removed.', $changed, 'webp-migrator' ), $changed ) ) . '</p></div>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			self::post_fields( 'wpmig_usage_start', 'wpmig_usage_start' );
			submit_button( __( 'Scan again', 'webp-migrator' ), 'primary', 'submit', false );
			echo '</form>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			self::post_fields( 'wpmig_usage_remove', 'wpmig_usage_remove' );
			foreach ( $views as $view ) {
				echo '<input type="hidden" name="views[]" value="' . esc_attr( $view ) . '" />';
			}
			if ( $all ) {
				echo '<input type="hidden" name="all" value="1" />';
			} else {
				echo '<input type="hidden" name="ids" value="' . esc_attr( implode( ',', $ids ) ) . '" />';
			}
			$n_library = $library ? $library['count'] : 0;
			$n_stray   = $stray ? $stray['count'] : 0;
			if ( $n_library && $n_stray ) {
				/* translators: 1: number of images, 2: number of files. */
				$button = sprintf( __( 'Move %1$s images and %2$s files to the plugin Trash', 'webp-migrator' ), number_format_i18n( $n_library ), number_format_i18n( $n_stray ) );
			} elseif ( $n_library ) {
				/* translators: %s: number of images. */
				$button = sprintf( _n( 'Move %s image to the plugin Trash', 'Move %s images to the plugin Trash', $n_library, 'webp-migrator' ), number_format_i18n( $n_library ) );
			} else {
				/* translators: %s: number of files. */
				$button = sprintf( _n( 'Move %s file to the plugin Trash', 'Move %s files to the plugin Trash', $n_stray, 'webp-migrator' ), number_format_i18n( $n_stray ) );
			}
			printf(
				'<p><button type="submit" class="button button-primary">%1$s</button> <a class="button" href="%2$s">%3$s</a></p>',
				esc_html( $button ),
				esc_url( $back ),
				esc_html__( 'Cancel', 'webp-migrator' )
			);
			echo '</form>';
		}

		/* translators: %d: number of rows shown. */
		echo '<h2>' . esc_html( $preview['count'] > count( $preview['rows'] ) ? sprintf( __( 'The %d largest', 'webp-migrator' ), count( $preview['rows'] ) ) : __( 'Everything that will be moved', 'webp-migrator' ) ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'File', 'webp-migrator' ), __( 'Media Library', 'webp-migrator' ), __( 'Size on disk', 'webp-migrator' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $preview['rows'] as $row ) {
			$aid = (int) $row['attachment_id'];
			echo '<tr><td><a href="' . esc_url( Usage_Table::where_url( $row ) ) . '">' . esc_html( (string) $row['rel'] ) . '</a></td>';
			echo '<td>' . esc_html( $aid ? sprintf( '%1$s (#%2$d)', get_the_title( $aid ), $aid ) : __( 'Not in the Media Library', 'webp-migrator' ) ) . '</td>';
			echo '<td>' . esc_html( size_format( (int) $row['group_bytes'], 1 ) ?: '—' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		self::close();
	}

	/**
	 * Where one image (or one file outside the Media Library) is used.
	 */
	private static function usage_where(): void {
		$scan_id = Usage_Store::latest_id();
		$aid     = isset( $_GET['attachment'] ) ? absint( wp_unslash( $_GET['attachment'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
		$fid     = isset( $_GET['file'] ) ? absint( wp_unslash( $_GET['file'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
		self::open( __( 'Where is this image used?', 'webp-migrator' ) );
		echo '<p><a href="' . esc_url( Admin::url( 'usage' ) ) . '">&larr; ' . esc_html__( 'Back to Media usage', 'webp-migrator' ) . '</a></p>';

		$row = null;
		if ( $scan_id ) {
			if ( ! $aid && $fid ) {
				$row = Usage_Store::file( $scan_id, $fid );
				$aid = $row ? (int) $row['attachment_id'] : 0;
			}
			if ( $aid ) {
				$row = Usage_Store::primary_for_attachment( $scan_id, $aid );
			}
		}
		if ( ! $row ) {
			echo '<p>' . esc_html__( 'This image is not in the latest scan. Run a new scan on the Media usage page.', 'webp-migrator' ) . '</p>';
			self::close();
			return;
		}

		echo '<div class="wpmig-usage-head">';
		if ( $aid ) {
			echo wp_get_attachment_image( $aid, array( 150, 150 ), false, array( 'alt' => '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core-escaped markup.
		} elseif ( ! empty( $row['on_disk'] ) ) {
			echo '<img src="' . esc_url( Usage_Table::upload_url( (string) $row['rel'] ) ) . '" width="150" height="150" alt="" class="wpmig-usage__thumb" />';
		}
		echo '<div>';
		echo '<p><strong>' . esc_html( (string) $row['rel'] ) . '</strong></p>';
		if ( $aid ) {
			$title = get_the_title( $aid );
			$edit  = get_edit_post_link( $aid, 'raw' );
			/* translators: 1: title, 2: attachment ID. */
			$label = sprintf( __( 'Media Library: %1$s (#%2$d)', 'webp-migrator' ), '' !== $title ? $title : __( '(no title)', 'webp-migrator' ), $aid );
			echo '<p>' . ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label ) ) . '</p>';
			$parent = (int) wp_get_post_parent_id( $aid );
			if ( $parent && get_post( $parent ) ) {
				$parent_title = get_the_title( $parent );
				/* translators: %s: post title. */
				echo '<p class="description">' . esc_html( sprintf( __( 'Uploaded to: %s. Being attached to a post does not count as a use; only references count.', 'webp-migrator' ), '' !== $parent_title ? $parent_title : '#' . $parent ) ) . '</p>';
			}
		} else {
			echo '<p class="description">' . esc_html__( 'This file belongs to no Media Library image.', 'webp-migrator' ) . '</p>';
		}
		$size = (int) $row['group_bytes'];
		/* translators: 1: status, 2: size. */
		echo '<p>' . esc_html( sprintf( __( 'Status: %1$s. Size on disk: %2$s.', 'webp-migrator' ), Labels::usage_status( (string) $row['status'] ), $size ? size_format( $size, 1 ) : '—' ) ) . '</p>';
		echo '</div></div>';

		$rows   = Usage_Store::usages( $scan_id, $aid, $aid ? 0 : (int) $row['id'] );
		$groups = Usage_Store::group_by_location( $rows );
		echo '<h2>' . esc_html__( 'Places of use', 'webp-migrator' ) . '</h2>';
		if ( ! $groups ) {
			echo '<p>' . esc_html__( 'No uses were found on the site. Uses from outside the site (emails, other sites, shared links) cannot be detected.', 'webp-migrator' ) . '</p>';
		} else {
			$file_ids = array();
			foreach ( $groups as $group ) {
				$file_ids = array_merge( $file_ids, array_keys( $group['file_ids'] ) );
			}
			$rels = Usage_Store::rels( $scan_id, $file_ids );
			echo '<table class="widefat striped wpmig-usage-where"><thead><tr>';
			foreach ( array( __( 'Location', 'webp-migrator' ), __( 'How it is used', 'webp-migrator' ), __( 'File', 'webp-migrator' ), __( 'Location status', 'webp-migrator' ), __( 'Count', 'webp-migrator' ) ) as $head ) {
				echo '<th scope="col">' . esc_html( $head ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $groups as $group ) {
				$how = array();
				foreach ( array_keys( $group['rules'] ) as $rule ) {
					$how[] = Labels::usage_rule( (string) $rule );
				}
				$names = array();
				foreach ( array_keys( $group['file_ids'] ) as $id ) {
					if ( isset( $rels[ $id ] ) ) {
						$names[] = wp_basename( $rels[ $id ] );
					}
				}
				echo '<tr>';
				echo '<td>' . Locations::render( $group ) . ( '' !== $group['detail'] ? '<br><span class="description">' . esc_html( $group['detail'] ) . '</span>' : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Locations::render().
				echo '<td>' . esc_html( implode( ', ', $how ) ) . '</td>';
				echo '<td>' . esc_html( $names ? implode( ', ', $names ) : __( 'The image (by ID)', 'webp-migrator' ) ) . '</td>';
				echo '<td>' . esc_html( Labels::usage_context( $group['context'] ) ) . '</td>';
				echo '<td>' . esc_html( number_format_i18n( $group['count'] ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
			if ( count( $rows ) >= Usage_Store::WHERE_LIMIT ) {
				/* translators: %d: number of rows. */
				echo '<p class="description">' . esc_html( sprintf( __( 'Only the first %d references are shown. Export all places of use as CSV for the full list.', 'webp-migrator' ), Usage_Store::WHERE_LIMIT ) ) . '</p>';
			}
		}

		if ( $aid ) {
			echo '<h2>' . esc_html__( 'Files of this image', 'webp-migrator' ) . '</h2>';
			echo '<table class="widefat striped"><thead><tr>';
			foreach ( array( __( 'File', 'webp-migrator' ), __( 'Role', 'webp-migrator' ), __( 'Size', 'webp-migrator' ) ) as $head ) {
				echo '<th scope="col">' . esc_html( $head ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( Usage_Store::attachment_files( $scan_id, $aid ) as $file ) {
				echo '<tr><td>' . esc_html( (string) $file['rel'] ) . '</td>';
				echo '<td>' . esc_html( Labels::usage_role( (string) $file['role'], (string) $file['size_name'] ) ) . '</td>';
				echo '<td>' . esc_html( $file['on_disk'] ? size_format( (int) $file['bytes'], 1 ) : __( 'Missing on disk', 'webp-migrator' ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		self::close();
	}

	/* ---------------------------------------------------------------------
	 * Trash
	 * ------------------------------------------------------------------- */

	/**
	 * Trash page.
	 */
	public static function trash(): void {
		self::guard();
		self::open( __( 'Plugin Trash', 'webp-migrator' ) );
		$groups = Trash::groups();
		$days   = (int) Settings::get( 'trash_retention_days' );
		echo '<p>' . esc_html(
			$days > 0
				/* translators: %d: days. */
				? sprintf( _n( 'Files are deleted permanently %d day after they were moved here.', 'Files are deleted permanently %d days after they were moved here.', $days, 'webp-migrator' ), $days )
				: __( 'Automatic purging is off; originals stay here until you delete them.', 'webp-migrator' )
		) . '</p>';
		echo '<p>' . esc_html__( 'Files that WebP Migrator moved out of uploads: originals of converted images, and unused images and files you removed on the Media usage page. This is separate from the WordPress trash.', 'webp-migrator' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'The Trash folder is protected with index.php, .htaccess and web.config deny rules, and is excluded from all scans. On nginx, add the deny snippet from the Settings page.', 'webp-migrator' ) . '</p>';

		if ( ! $groups ) {
			echo '<p>' . esc_html__( 'The Trash is empty.', 'webp-migrator' ) . '</p>';
			self::close();
			return;
		}
		echo '<table class="widefat striped wpmig-trash"><thead><tr>';
		foreach ( array( __( 'Run', 'webp-migrator' ), __( 'Images', 'webp-migrator' ), __( 'Files', 'webp-migrator' ), __( 'Size', 'webp-migrator' ), __( 'Moved', 'webp-migrator' ), __( 'Purge date', 'webp-migrator' ), __( 'Actions', 'webp-migrator' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $groups as $group ) {
			$run_id  = (int) $group['run_id'];
			$removed = 'removed' === ( $group['kind'] ?? '' );
			echo '<tr>';
			if ( $removed ) {
				/* translators: %d: run ID. */
				echo '<td>' . esc_html( sprintf( __( 'Unused images removed (run #%d)', 'webp-migrator' ), $run_id ) ) . '</td>';
				$images = number_format_i18n( (int) $group['images'] );
				if ( ! empty( $group['stray'] ) ) {
					/* translators: %s: number of files. */
					$images .= ' ' . sprintf( __( '+ %s files not in the Media Library', 'webp-migrator' ), number_format_i18n( (int) $group['stray'] ) );
				}
				echo '<td>' . esc_html( $images ) . '</td>';
			} else {
				/* translators: %d: run ID. */
				echo '<td>' . esc_html( $run_id ? sprintf( __( 'Run #%d', 'webp-migrator' ), $run_id ) : __( 'New uploads', 'webp-migrator' ) ) . '</td>';
				echo '<td>' . esc_html( $run_id ? number_format_i18n( (int) $group['images'] ) : '—' ) . '</td>';
			}
			echo '<td>' . esc_html( number_format_i18n( (int) $group['files'] ) ) . '</td>';
			echo '<td>' . esc_html( size_format( (int) $group['bytes'], 1 ) ) . '</td>';
			echo '<td>' . esc_html( get_date_from_gmt( (string) $group['trashed_at'], get_option( 'date_format' ) ) ) . '</td>';
			echo '<td>' . esc_html( $group['purge'] ? wp_date( get_option( 'date_format' ), (int) $group['purge'] ) : '—' ) . '</td>';
			echo '<td class="wpmig-trash__actions">';
			if ( $run_id ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpmig-inline-form">';
				self::post_fields( 'wpmig_trash_restore', 'wpmig_trash' );
				echo '<input type="hidden" name="run_id" value="' . (int) $run_id . '" />';
				if ( $removed ) {
					echo '<button type="submit" class="button" data-wpmig-confirm-message="' . esc_attr__( 'Restore this group? The images go back to the Media Library with their old IDs, and the files go back to their folders.', 'webp-migrator' ) . '">' . esc_html__( 'Restore', 'webp-migrator' ) . '</button>';
				} else {
					echo '<button type="submit" class="button" data-wpmig-confirm-message="' . esc_attr__( 'Restore this group? This is a full rollback: originals go back, references are reverted and the WebP files are deleted.', 'webp-migrator' ) . '">' . esc_html__( 'Restore (full rollback)', 'webp-migrator' ) . '</button>';
				}
				echo '</form>';
			}
			self::delete_form( 'wpmig_trash_delete', $run_id, __( 'Delete permanently', 'webp-migrator' ) );
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Empty Trash', 'webp-migrator' ) . '</h2>';
		echo '<p>' . esc_html__( 'Permanently deletes every file in the Trash. Those images can no longer be rolled back or restored.', 'webp-migrator' ) . '</p>';
		self::delete_form( 'wpmig_trash_empty', 0, __( 'Empty Trash', 'webp-migrator' ) );
		self::close();
	}

	/**
	 * Typed-confirmation delete form.
	 *
	 * @param string $action Action.
	 * @param int    $run_id Run.
	 * @param string $label  Button label.
	 */
	private static function delete_form( string $action, int $run_id, string $label ): void {
		$id = 'wpmig-confirm-' . $action . '-' . $run_id;
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpmig-inline-form wpmig-delete-form">';
		self::post_fields( $action, 'wpmig_trash' );
		echo '<input type="hidden" name="run_id" value="' . (int) $run_id . '" />';
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html__( 'Type DELETE to confirm', 'webp-migrator' ) . '</label> ';
		echo '<input type="text" id="' . esc_attr( $id ) . '" name="wpmig_confirm" class="small-text" autocomplete="off" data-wpmig-confirm="DELETE" required /> ';
		echo '<button type="submit" class="button button-link-delete">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/* ---------------------------------------------------------------------
	 * Settings and logs
	 * ------------------------------------------------------------------- */

	/**
	 * Settings page.
	 */
	public static function settings(): void {
		self::guard();
		self::open( __( 'Settings', 'webp-migrator' ) );
		settings_errors();
		Settings_Page::render();
		self::close();
	}

	/**
	 * Logs page.
	 */
	public static function logs(): void {
		self::guard();
		self::open( __( 'Logs', 'webp-migrator' ) );
		$table = new Logs_Table();
		$table->prepare_items();
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="wpmig-logs" />';
		$table->search_box( __( 'Search log', 'webp-migrator' ), 'wpmig-logs' );
		$table->display();
		echo '</form>';
		self::close();
	}
}
