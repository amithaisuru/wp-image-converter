<?php
/**
 * Data access for the plugin tables.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Repository for runs, items, files, findings and changes.
 */
final class Repository {

	const ACTIVE_STATUSES = array( 'running', 'paused', 'awaiting' );

	/** Item statuses where WebP files exist and the attachment record points to them. */
	const CONVERTED_STATUSES = array( 'converted', 'replaced', 'verified', 'needs_review', 'trashed', 'purged' );

	const FINDINGS_CAP = 20000;

	/**
	 * Full table name.
	 *
	 * @param string $name Table key.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'wpmig_' . $name;
	}

	/**
	 * Current GMT datetime.
	 */
	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Lookup key for a relative path, stored in the files table hash columns.
	 *
	 * Used only to index long paths for equality lookups (not for any security purpose).
	 * SHA-256 hex digest, 64 characters. Must stay in sync with Installer::rehash_files().
	 *
	 * @param string $path Relative path.
	 */
	public static function path_hash( string $path ): string {
		return hash( 'sha256', $path );
	}

	/**
	 * Case-insensitive lookup key for a relative path.
	 *
	 * @param string $path Relative path.
	 */
	public static function path_hash_ci( string $path ): string {
		return self::path_hash( strtolower( $path ) );
	}

	/**
	 * Builds an IN() placeholder list.
	 *
	 * @param array  $values Values.
	 * @param string $type   Placeholder.
	 */
	public static function placeholders( array $values, string $type = '%s' ): string {
		return implode( ',', array_fill( 0, max( 1, count( $values ) ), $type ) );
	}

	/**
	 * Builds a format array from values.
	 *
	 * @param array $data Data.
	 */
	private static function formats( array $data ): array {
		$formats = array();
		foreach ( $data as $value ) {
			$formats[] = is_int( $value ) || is_bool( $value ) ? '%d' : '%s';
		}
		return $formats;
	}

	/* ---------------------------------------------------------------------
	 * Runs
	 * ------------------------------------------------------------------- */

	/**
	 * Creates a run.
	 *
	 * @param string $type    migrate|rollback.
	 * @param string $step    First step.
	 * @param array  $state   Initial state.
	 * @param bool   $auto    Auto-continue up to verification.
	 * @param int    $user_id User.
	 */
	public static function create_run( string $type, string $step, array $state, bool $auto, int $user_id ): int {
		global $wpdb;
		$now = self::now();
		$wpdb->insert(
			self::table( 'runs' ),
			array(
				'type'          => $type,
				'status'        => 'running',
				'step'          => $step,
				'auto_continue' => $auto ? 1 : 0,
				'state'         => wp_json_encode( $state ),
				'message'       => '',
				'created_by'    => $user_id,
				'created_at'    => $now,
				'updated_at'    => $now,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Decodes a run row.
	 *
	 * @param array|null $row Row.
	 */
	private static function hydrate_run( $row ): ?array {
		if ( ! is_array( $row ) ) {
			return null;
		}
		$state        = json_decode( (string) $row['state'], true );
		$row['state'] = is_array( $state ) ? $state : array();
		$row['id']    = (int) $row['id'];
		return $row;
	}

	/**
	 * Gets a run.
	 *
	 * @param int $id Run ID.
	 */
	public static function get_run( int $id ): ?array {
		global $wpdb;
		return self::hydrate_run( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table( 'runs' ), $id ), ARRAY_A ) );
	}

	/**
	 * The active run (running, paused or awaiting input), if any.
	 */
	public static function get_active_run(): ?array {
		global $wpdb;
		$sql = $wpdb->prepare(
			'SELECT * FROM %i WHERE status IN (' . self::placeholders( self::ACTIVE_STATUSES ) . ') ORDER BY id DESC LIMIT 1',
			array_merge( array( self::table( 'runs' ) ), self::ACTIVE_STATUSES )
		);
		return self::hydrate_run( $wpdb->get_row( $sql, ARRAY_A ) );
	}

	/**
	 * The most recent run.
	 */
	public static function latest_run(): ?array {
		global $wpdb;
		return self::hydrate_run( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 1', self::table( 'runs' ) ), ARRAY_A ) );
	}

	/**
	 * Fresh status of a run.
	 *
	 * @param int $id Run ID.
	 */
	public static function get_run_status( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', self::table( 'runs' ), $id ) );
	}

	/**
	 * Saves step and state without touching the status column.
	 *
	 * @param int         $id      Run ID.
	 * @param string      $step    Step.
	 * @param array       $state   State.
	 * @param string|null $message Optional message.
	 */
	public static function save_run_progress( int $id, string $step, array $state, ?string $message = null ): void {
		global $wpdb;
		$data = array(
			'step'       => $step,
			'state'      => wp_json_encode( $state ),
			'updated_at' => self::now(),
		);
		if ( null !== $message ) {
			$data['message'] = $message;
		}
		$wpdb->update( self::table( 'runs' ), $data, array( 'id' => $id ), self::formats( $data ), array( '%d' ) );
	}

	/**
	 * Compare-and-set of the run status.
	 *
	 * @param int         $id      Run ID.
	 * @param string      $status  New status.
	 * @param array       $from    Allowed current statuses (empty = any).
	 * @param string|null $message Optional message.
	 */
	public static function set_run_status( int $id, string $status, array $from = array(), ?string $message = null ): bool {
		global $wpdb;
		$sets   = 'status = %s, updated_at = %s';
		$args   = array( self::table( 'runs' ), $status, self::now() );
		if ( in_array( $status, array( 'completed', 'cancelled', 'failed' ), true ) ) {
			$sets  .= ', finished_at = %s';
			$args[] = self::now();
		}
		if ( null !== $message ) {
			$sets  .= ', message = %s';
			$args[] = $message;
		}
		$where  = 'id = %d';
		$args[] = $id;
		if ( $from ) {
			$where .= ' AND status IN (' . self::placeholders( $from ) . ')';
			$args   = array_merge( $args, $from );
		}
		$result = $wpdb->query( $wpdb->prepare( "UPDATE %i SET {$sets} WHERE {$where}", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fragments are constant.
		return 1 === (int) $result;
	}

	/**
	 * Recent runs.
	 *
	 * @param int $limit Limit.
	 */
	public static function get_runs( int $limit = 50 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, type, status, step, created_at, finished_at FROM %i ORDER BY id DESC LIMIT %d', self::table( 'runs' ), $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/* ---------------------------------------------------------------------
	 * Items
	 * ------------------------------------------------------------------- */

	/**
	 * Gets an item.
	 *
	 * @param int $id Item ID.
	 */
	public static function get_item( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table( 'items' ), $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Gets the item of an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function get_item_by_attachment( int $attachment_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attachment_id = %d', self::table( 'items' ), $attachment_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Items keyed by attachment ID.
	 *
	 * @param int[] $attachment_ids IDs.
	 */
	public static function get_items_by_attachments( array $attachment_ids ): array {
		global $wpdb;
		$attachment_ids = array_values( array_filter( array_map( 'intval', $attachment_ids ) ) );
		if ( ! $attachment_ids ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE attachment_id IN (' . self::placeholders( $attachment_ids, '%d' ) . ')',
				array_merge( array( self::table( 'items' ) ), $attachment_ids )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['attachment_id'] ] = $row;
		}
		return $out;
	}

	/**
	 * Items by IDs.
	 *
	 * @param int[] $ids Item IDs.
	 */
	public static function get_items( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . self::placeholders( $ids, '%d' ) . ')', array_merge( array( self::table( 'items' ) ), $ids ) ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Inserts an item.
	 *
	 * @param array $data Columns.
	 */
	public static function insert_item( array $data ): int {
		global $wpdb;
		$data['created_at'] = self::now();
		$data['updated_at'] = self::now();
		$wpdb->insert( self::table( 'items' ), $data, self::formats( $data ) );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Updates an item.
	 *
	 * @param int   $id   Item ID.
	 * @param array $data Columns.
	 */
	public static function update_item( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = self::now();
		$wpdb->update( self::table( 'items' ), $data, array( 'id' => $id ), self::formats( $data ), array( '%d' ) );
	}

	/**
	 * Next items of a run in a status.
	 *
	 * @param int   $run_id   Run ID.
	 * @param array $statuses Statuses.
	 * @param int   $limit    Limit.
	 * @param int   $after_id Only IDs greater than this.
	 */
	public static function next_items( int $run_id, array $statuses, int $limit, int $after_id = 0 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE run_id = %d AND id > %d AND status IN (' . self::placeholders( $statuses ) . ') ORDER BY id ASC LIMIT %d',
				array_merge( array( self::table( 'items' ), $run_id, $after_id ), $statuses, array( $limit ) )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Counts items of a run.
	 *
	 * @param int   $run_id   Run ID.
	 * @param array $statuses Statuses (empty = all).
	 */
	public static function count_run_items( int $run_id, array $statuses = array() ): int {
		global $wpdb;
		if ( ! $statuses ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %d', self::table( 'items' ), $run_id ) );
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE run_id = %d AND status IN (' . self::placeholders( $statuses ) . ')',
				array_merge( array( self::table( 'items' ), $run_id ), $statuses )
			)
		);
	}

	/**
	 * Item status counts for a run.
	 *
	 * @param int $run_id Run ID (0 = all items).
	 */
	public static function status_counts( int $run_id = 0 ): array {
		global $wpdb;
		if ( $run_id ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE run_id = %d GROUP BY status', self::table( 'items' ), $run_id ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', self::table( 'items' ) ), ARRAY_A );
		}
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Bytes before/after for converted items.
	 */
	public static function byte_totals(): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT SUM(bytes_before) AS before_bytes, SUM(bytes_after) AS after_bytes FROM %i WHERE status IN (' . self::placeholders( self::CONVERTED_STATUSES ) . ')',
				array_merge( array( self::table( 'items' ) ), self::CONVERTED_STATUSES )
			),
			ARRAY_A
		);
		return array(
			'before' => (int) ( $row['before_bytes'] ?? 0 ),
			'after'  => (int) ( $row['after_bytes'] ?? 0 ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Files
	 * ------------------------------------------------------------------- */

	/**
	 * Inserts a file row. Hash columns are derived here.
	 *
	 * @param array $data Columns.
	 */
	public static function insert_file( array $data ): int {
		global $wpdb;
		$old                 = (string) ( $data['old_rel'] ?? '' );
		$new                 = (string) ( $data['new_rel'] ?? '' );
		$data['old_hash']    = self::path_hash( $old );
		$data['old_hash_ci'] = self::path_hash_ci( $old );
		$data['new_hash']    = '' === $new ? '' : self::path_hash( $new );
		$data['new_hash_ci'] = '' === $new ? '' : self::path_hash_ci( $new );
		$data['created_at']  = self::now();
		$data['updated_at']  = self::now();
		$wpdb->insert( self::table( 'files' ), $data, self::formats( $data ) );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Updates a file row.
	 *
	 * @param int   $id   File row ID.
	 * @param array $data Columns.
	 */
	public static function update_file( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = self::now();
		$wpdb->update( self::table( 'files' ), $data, array( 'id' => $id ), self::formats( $data ), array( '%d' ) );
	}

	/**
	 * Files of an item.
	 *
	 * @param int   $item_id  Item ID.
	 * @param array $statuses Optional statuses.
	 */
	public static function files_for_item( int $item_id, array $statuses = array() ): array {
		global $wpdb;
		if ( $statuses ) {
			$sql = $wpdb->prepare(
				'SELECT * FROM %i WHERE item_id = %d AND status IN (' . self::placeholders( $statuses ) . ') ORDER BY id ASC',
				array_merge( array( self::table( 'files' ), $item_id ), $statuses )
			);
		} else {
			$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE item_id = %d ORDER BY id ASC', self::table( 'files' ), $item_id );
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Deletes file rows of an item.
	 *
	 * @param int $item_id Item ID.
	 */
	public static function delete_files_for_item( int $item_id ): void {
		global $wpdb;
		$wpdb->delete( self::table( 'files' ), array( 'item_id' => $item_id ), array( '%d' ) );
	}

	/**
	 * Whether a WebP path was created by this plugin and still belongs to it.
	 *
	 * @param string $rel Relative path.
	 */
	public static function is_created_webp( string $rel ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE new_hash = %s AND created_by_plugin = 1 AND status IN ('pending','converted','trashed','purged') LIMIT 1",
				self::table( 'files' ),
				self::path_hash( $rel )
			)
		);
	}

	/**
	 * WebP path for an old path (redirects). Exact match first, then a unique case-insensitive match.
	 *
	 * @param string $old_rel Old relative path.
	 */
	public static function redirect_target( string $old_rel ): ?string {
		global $wpdb;
		$table    = self::table( 'files' );
		$statuses = "('converted','trashed','purged')";
		$new      = $wpdb->get_var( $wpdb->prepare( "SELECT new_rel FROM %i WHERE old_hash = %s AND status IN {$statuses} ORDER BY id DESC LIMIT 1", $table, self::path_hash( $old_rel ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $new ) {
			return (string) $new;
		}
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT new_rel FROM %i WHERE old_hash_ci = %s AND status IN {$statuses} LIMIT 2", $table, self::path_hash_ci( $old_rel ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return ( is_array( $rows ) && 1 === count( $rows ) ) ? (string) $rows[0] : null;
	}

	/* ---------------------------------------------------------------------
	 * Findings and changes
	 * ------------------------------------------------------------------- */

	/**
	 * Records a finding (capped per run and type).
	 *
	 * @param int    $run_id Run ID.
	 * @param string $type   Type.
	 * @param array  $data   Columns.
	 */
	public static function add_finding( int $run_id, string $type, array $data ): void {
		global $wpdb;
		static $counts = array();
		$key = $run_id . ':' . $type;
		if ( ! isset( $counts[ $key ] ) ) {
			$counts[ $key ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %d AND type = %s', self::table( 'findings' ), $run_id, $type ) );
		}
		if ( $counts[ $key ] >= self::FINDINGS_CAP ) {
			return;
		}
		++$counts[ $key ];
		$row = array_merge(
			array(
				'run_id'      => $run_id,
				'type'        => $type,
				'status'      => 'open',
				'attachment_id' => 0,
				'table_name'  => '',
				'pk_value'    => '',
				'column_name' => '',
				'object_type' => '',
				'object_id'   => 0,
				'object_ref'  => '',
				'detail'      => '',
				'count'       => 0,
				'created_at'  => self::now(),
			),
			$data
		);
		$row['pk_value']   = substr( (string) $row['pk_value'], 0, 191 );
		$row['detail']     = substr( (string) $row['detail'], 0, 255 );
		$row['object_ref'] = substr( (string) $row['object_ref'], 0, 1024 );
		$wpdb->insert( self::table( 'findings' ), $row, self::formats( $row ) );
	}

	/**
	 * Deletes findings.
	 *
	 * @param int   $run_id         Run ID (0 = any run).
	 * @param array $types          Types.
	 * @param int[] $attachment_ids Optional attachment filter.
	 */
	public static function clear_findings( int $run_id, array $types, array $attachment_ids = array() ): void {
		global $wpdb;
		$sql  = 'DELETE FROM %i WHERE type IN (' . self::placeholders( $types ) . ')';
		$args = array_merge( array( self::table( 'findings' ) ), $types );
		if ( $run_id ) {
			$sql   .= ' AND run_id = %d';
			$args[] = $run_id;
		}
		if ( $attachment_ids ) {
			$attachment_ids = array_map( 'intval', $attachment_ids );
			$sql           .= ' AND attachment_id IN (' . self::placeholders( $attachment_ids, '%d' ) . ')';
			$args           = array_merge( $args, $attachment_ids );
		}
		$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from constants and placeholders.
	}

	/**
	 * Sets finding status.
	 *
	 * @param int[]  $ids    Finding IDs.
	 * @param string $status Status.
	 */
	public static function set_findings_status( array $ids, string $status ): void {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return;
		}
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s WHERE id IN (' . self::placeholders( $ids, '%d' ) . ')',
				array_merge( array( self::table( 'findings' ), $status ), $ids )
			)
		);
	}

	/**
	 * Findings by IDs.
	 *
	 * @param int[] $ids IDs.
	 */
	public static function get_findings( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . self::placeholders( $ids, '%d' ) . ')', array_merge( array( self::table( 'findings' ) ), $ids ) ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Open finding counts per type.
	 */
	public static function finding_counts(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT type, COUNT(*) AS n FROM %i WHERE status = 'open' GROUP BY type", self::table( 'findings' ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['type'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Logs a changed cell.
	 *
	 * @param int    $run_id    Run ID.
	 * @param string $direction forward|reverse.
	 * @param string $table     Table.
	 * @param string $pk_column PK column.
	 * @param string $pk_value  PK value.
	 * @param string $column    Column.
	 * @param int    $count     Replacements.
	 */
	public static function log_change( int $run_id, string $direction, string $table, string $pk_column, string $pk_value, string $column, int $count ): void {
		global $wpdb;
		$wpdb->insert(
			self::table( 'changes' ),
			array(
				'run_id'       => $run_id,
				'direction'    => $direction,
				'table_name'   => $table,
				'pk_column'    => $pk_column,
				'pk_value'     => substr( $pk_value, 0, 191 ),
				'column_name'  => $column,
				'replacements' => $count,
				'created_at'   => self::now(),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
	}
}
