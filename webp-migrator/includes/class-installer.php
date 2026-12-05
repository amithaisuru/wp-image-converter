<?php
/**
 * Activation, deactivation and per-site installation.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Installer.
 */
final class Installer {

	const CAPABILITY = 'wpmig_manage';
	const DB_OPTION  = 'wpmig_db_version';
	const DAILY_HOOK = 'wpmig_daily';

	/**
	 * Activation hook.
	 */
	public static function activate(): void {
		global $wp_version;
		if ( version_compare( PHP_VERSION, WPMIG_MIN_PHP, '<' ) || version_compare( $wp_version, WPMIG_MIN_WP, '<' ) ) {
			deactivate_plugins( plugin_basename( WPMIG_FILE ) );
			wp_die(
				esc_html(
					sprintf(
						/* translators: 1: minimum WordPress version, 2: minimum PHP version. */
						__( 'WebP Migrator requires WordPress %1$s and PHP %2$s or newer.', 'webp-migrator' ),
						WPMIG_MIN_WP,
						WPMIG_MIN_PHP
					)
				),
				esc_html__( 'Plugin activation failed', 'webp-migrator' ),
				array( 'back_link' => true )
			);
		}
		self::install_site();
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Installs tables, capability and defaults for the current site.
	 */
	public static function install_site(): void {
		$from = (string) get_option( self::DB_OPTION, '' );
		self::create_tables();
		if ( '' !== $from && version_compare( $from, '2', '<' ) ) {
			// DB version 2 switched the files table path hashes from MD5 to SHA-256.
			self::rehash_files();
		}
		self::add_capability();
		add_option( Settings::OPTION, Settings::defaults(), '', false );
		if ( ! get_option( Path_Guard::TRASH_OPTION ) ) {
			add_option( Path_Guard::TRASH_OPTION, 'wpmig-trash-' . strtolower( wp_generate_password( 16, false, false ) ), '', true );
		}
		update_option( self::DB_OPTION, WPMIG_DB_VERSION, true );
	}

	/**
	 * Lazily installs on a site that has not used the plugin yet (multisite) or after an update.
	 */
	public static function maybe_install(): void {
		if ( WPMIG_DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::install_site();
		}
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Grants the capability to administrators.
	 */
	public static function add_capability(): void {
		$role = get_role( 'administrator' );
		if ( $role && ! $role->has_cap( self::CAPABILITY ) ) {
			$role->add_cap( self::CAPABILITY );
		}
	}

	/**
	 * Plugin table names (without prefix).
	 */
	public static function table_keys(): array {
		return array( 'runs', 'items', 'files', 'changes', 'findings', 'log', 'media_files', 'usage', 'removed' );
	}

	/**
	 * Creates or upgrades the custom tables.
	 */
	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$runs    = Repository::table( 'runs' );
		$items   = Repository::table( 'items' );
		$files   = Repository::table( 'files' );
		$changes = Repository::table( 'changes' );
		$finds   = Repository::table( 'findings' );
		$log     = Repository::table( 'log' );
		$media   = Repository::table( 'media_files' );
		$usage   = Repository::table( 'usage' );
		$removed = Repository::table( 'removed' );

		$sql = array();

		$sql[] = "CREATE TABLE {$runs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(20) NOT NULL DEFAULT 'migrate',
  status varchar(20) NOT NULL DEFAULT 'running',
  step varchar(32) NOT NULL DEFAULT '',
  auto_continue tinyint(1) NOT NULL DEFAULT 0,
  state longtext NULL,
  message text NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NULL,
  updated_at datetime NULL,
  finished_at datetime NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) {$charset};";

		$sql[] = "CREATE TABLE {$items} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  attachment_id bigint(20) unsigned NOT NULL,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'pending',
  reason varchar(64) NOT NULL DEFAULT '',
  reason_detail varchar(255) NOT NULL DEFAULT '',
  original_mime varchar(100) NOT NULL DEFAULT '',
  new_mime varchar(100) NOT NULL DEFAULT '',
  bytes_before bigint(20) unsigned NOT NULL DEFAULT 0,
  bytes_after bigint(20) unsigned NOT NULL DEFAULT 0,
  remaining_refs int(10) unsigned NOT NULL DEFAULT 0,
  force_trash tinyint(1) NOT NULL DEFAULT 0,
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  snapshot longtext NULL,
  created_at datetime NULL,
  updated_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY attachment_id (attachment_id),
  KEY run_status (run_id,status),
  KEY status (status)
) {$charset};";

		$sql[] = "CREATE TABLE {$files} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  item_id bigint(20) unsigned NOT NULL DEFAULT 0,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  kind text NULL,
  old_rel varchar(1024) NOT NULL DEFAULT '',
  new_rel varchar(1024) NOT NULL DEFAULT '',
  old_hash char(64) NOT NULL DEFAULT '',
  old_hash_ci char(64) NOT NULL DEFAULT '',
  new_hash char(64) NOT NULL DEFAULT '',
  new_hash_ci char(64) NOT NULL DEFAULT '',
  old_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  new_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'pending',
  error varchar(255) NOT NULL DEFAULT '',
  created_by_plugin tinyint(1) NOT NULL DEFAULT 0,
  trash_rel varchar(1100) NOT NULL DEFAULT '',
  trashed_at datetime NULL,
  created_at datetime NULL,
  updated_at datetime NULL,
  PRIMARY KEY  (id),
  KEY item_id (item_id),
  KEY run_status (run_id,status),
  KEY attachment_id (attachment_id),
  KEY old_hash (old_hash),
  KEY old_hash_ci (old_hash_ci),
  KEY new_hash (new_hash),
  KEY new_hash_ci (new_hash_ci)
) {$charset};";

		$sql[] = "CREATE TABLE {$changes} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  direction varchar(10) NOT NULL DEFAULT 'forward',
  table_name varchar(64) NOT NULL DEFAULT '',
  pk_column varchar(64) NOT NULL DEFAULT '',
  pk_value varchar(191) NOT NULL DEFAULT '',
  column_name varchar(64) NOT NULL DEFAULT '',
  replacements int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NULL,
  PRIMARY KEY  (id),
  KEY run_id (run_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$finds} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  type varchar(32) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'open',
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  table_name varchar(64) NOT NULL DEFAULT '',
  pk_value varchar(191) NOT NULL DEFAULT '',
  column_name varchar(64) NOT NULL DEFAULT '',
  object_type varchar(20) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  object_ref varchar(1024) NOT NULL DEFAULT '',
  detail varchar(255) NOT NULL DEFAULT '',
  count int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NULL,
  PRIMARY KEY  (id),
  KEY run_type (run_id,type),
  KEY type_status (type,status),
  KEY attachment_id (attachment_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  level varchar(10) NOT NULL DEFAULT 'info',
  event varchar(64) NOT NULL DEFAULT '',
  message text NULL,
  context text NULL,
  created_at datetime NULL,
  PRIMARY KEY  (id),
  KEY run_id (run_id),
  KEY level (level),
  KEY created_at (created_at)
) {$charset};";

		// Media usage scan: every image file in uploads (one scan at a time is kept).
		$sql[] = "CREATE TABLE {$media} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scan_id bigint(20) unsigned NOT NULL DEFAULT 0,
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  rel varchar(1024) NOT NULL DEFAULT '',
  rel_hash char(64) NOT NULL DEFAULT '',
  rel_hash_ci char(64) NOT NULL DEFAULT '',
  role varchar(20) NOT NULL DEFAULT '',
  size_name varchar(64) NOT NULL DEFAULT '',
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  on_disk tinyint(1) NOT NULL DEFAULT 0,
  is_primary tinyint(1) NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'unused',
  ref_count int(10) unsigned NOT NULL DEFAULT 0,
  group_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  group_files int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY scan_hash (scan_id,rel_hash),
  KEY scan_hash_ci (scan_id,rel_hash_ci),
  KEY scan_attachment (scan_id,attachment_id),
  KEY scan_primary (scan_id,is_primary,status)
) {$charset};";

		// Media usage scan: one row per place a file or attachment is used.
		$sql[] = "CREATE TABLE {$usage} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scan_id bigint(20) unsigned NOT NULL DEFAULT 0,
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  file_id bigint(20) unsigned NOT NULL DEFAULT 0,
  via varchar(10) NOT NULL DEFAULT '',
  rule varchar(64) NOT NULL DEFAULT '',
  context varchar(20) NOT NULL DEFAULT 'live',
  table_name varchar(64) NOT NULL DEFAULT '',
  pk_value varchar(191) NOT NULL DEFAULT '',
  column_name varchar(64) NOT NULL DEFAULT '',
  object_type varchar(20) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  object_ref varchar(1024) NOT NULL DEFAULT '',
  detail varchar(255) NOT NULL DEFAULT '',
  count int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY scan_attachment (scan_id,attachment_id),
  KEY scan_file (scan_id,file_id)
) {$charset};";

		// Unused images and files moved to the Trash by a removal run (snapshots of attachments on "record" rows).
		$sql[] = "CREATE TABLE {$removed} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  role varchar(20) NOT NULL DEFAULT '',
  rel varchar(1024) NOT NULL DEFAULT '',
  trash_rel varchar(1100) NOT NULL DEFAULT '',
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  snapshot longtext NULL,
  status varchar(20) NOT NULL DEFAULT '',
  trashed_at datetime NULL,
  updated_at datetime NULL,
  PRIMARY KEY  (id),
  KEY run_status (run_id,status),
  KEY attachment_id (attachment_id),
  KEY status (status)
) {$charset};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}
	}

	/**
	 * Recomputes the files table path hashes with Repository::path_hash() / path_hash_ci().
	 *
	 * Idempotent, so an interrupted upgrade is simply repeated on the next request.
	 * Pure-ASCII paths are rehashed in one statement (MySQL SHA2/LOWER equal PHP hash/strtolower
	 * for ASCII bytes); the rare non-ASCII paths are rehashed in PHP so the result is byte-identical.
	 */
	public static function rehash_files(): void {
		global $wpdb;
		$files = Repository::table( 'files' );
		$ascii = '^([0-7][0-9A-F])*$';

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE %i SET old_hash = SHA2(old_rel, 256), old_hash_ci = SHA2(LOWER(old_rel), 256),
				new_hash = IF(new_rel = '', '', SHA2(new_rel, 256)), new_hash_ci = IF(new_rel = '', '', SHA2(LOWER(new_rel), 256))
				WHERE HEX(old_rel) REGEXP %s AND HEX(new_rel) REGEXP %s",
				$files,
				$ascii,
				$ascii
			)
		);

		$last = 0;
		do {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					'SELECT id, old_rel, new_rel FROM %i WHERE id > %d AND NOT ( HEX(old_rel) REGEXP %s AND HEX(new_rel) REGEXP %s ) ORDER BY id ASC LIMIT 500',
					$files,
					$last,
					$ascii,
					$ascii
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$last = (int) $row['id'];
				$old  = (string) $row['old_rel'];
				$new  = (string) $row['new_rel'];
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$files,
					array(
						'old_hash'    => Repository::path_hash( $old ),
						'old_hash_ci' => Repository::path_hash_ci( $old ),
						'new_hash'    => '' === $new ? '' : Repository::path_hash( $new ),
						'new_hash_ci' => '' === $new ? '' : Repository::path_hash_ci( $new ),
					),
					array( 'id' => $last ),
					array( '%s', '%s', '%s', '%s' ),
					array( '%d' )
				);
			}
		} while ( is_array( $rows ) && 500 === count( $rows ) );
	}

	/**
	 * Deactivation hook: stop tasks, pause runs, remove .htaccess rules.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( Runner::CRON_HOOK );
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		if ( WPMIG_DB_VERSION === get_option( self::DB_OPTION ) ) {
			$run = Repository::get_active_run();
			if ( $run && 'running' === $run['status'] ) {
				Repository::set_run_status( (int) $run['id'], 'paused', array( 'running' ) );
				Logger::warning( 'run_paused', __( 'Run paused because the plugin was deactivated.', 'webp-migrator' ), array(), (int) $run['id'] );
			}
		}
		Redirects::remove_htaccess_rules();
	}
}
