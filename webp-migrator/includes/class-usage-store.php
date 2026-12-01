<?php
/**
 * Data access for the media usage scan.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Two tables: media_files (every image file found, one scan at a time) and usage
 * (every place a file or attachment is used). Only the latest completed scan is kept;
 * rows of cancelled scans are removed when the next scan starts.
 */
final class Usage_Store {

	/** Option holding the summary of the latest completed scan. */
	const SCAN_OPTION = 'wpmig_usage_scan';

	/** Rows per multi-row INSERT. */
	const INSERT_CHUNK = 200;

	/** Most usage rows loaded for one image's "where used" list. */
	const WHERE_LIMIT = 2000;

	/**
	 * List views: key => WHERE fragment on primary rows. Each view covers one group only:
	 * Media Library images (attachment_id > 0) or files that belong to no image ("stray").
	 */
	const VIEWS = array(
		'unused'     => "attachment_id > 0 AND status = 'unused'",
		'weak'       => "attachment_id > 0 AND status = 'weak'",
		'used'       => "attachment_id > 0 AND status = 'used'",
		'all'        => "attachment_id > 0 AND status <> 'removed'",
		'stray'      => "attachment_id = 0 AND status = 'unused'",
		'stray_weak' => "attachment_id = 0 AND status = 'weak'",
		'stray_used' => "attachment_id = 0 AND status = 'used'",
		'stray_all'  => "attachment_id = 0 AND status <> 'removed'",
		'removed'    => "status = 'removed'",
	);

	const FILE_DEFAULTS = array(
		'scan_id'       => 0,
		'attachment_id' => 0,
		'rel'           => '',
		'rel_hash'      => '',
		'rel_hash_ci'   => '',
		'role'          => '',
		'size_name'     => '',
		'bytes'         => 0,
		'on_disk'       => 0,
		'is_primary'    => 0,
	);

	const USAGE_DEFAULTS = array(
		'scan_id'       => 0,
		'attachment_id' => 0,
		'file_id'       => 0,
		'via'           => '',
		'rule'          => '',
		'context'       => 'live',
		'table_name'    => '',
		'pk_value'      => '',
		'column_name'   => '',
		'object_type'   => '',
		'object_id'     => 0,
		'object_ref'    => '',
		'detail'        => '',
		'count'         => 0,
	);

	/**
	 * Files table.
	 */
	public static function files_table(): string {
		return Repository::table( 'media_files' );
	}

	/**
	 * Usage table.
	 */
	public static function usage_table(): string {
		return Repository::table( 'usage' );
	}

	/**
	 * Inserts file rows.
	 *
	 * @param array $rows Rows (missing columns get defaults; hashes are computed from rel).
	 */
	public static function insert_files( array $rows ): void {
		$clean = array();
		foreach ( $rows as $row ) {
			$row                = array_merge( self::FILE_DEFAULTS, array_intersect_key( $row, self::FILE_DEFAULTS ) );
			$row['rel']         = substr( (string) $row['rel'], 0, 1024 );
			$row['rel_hash']    = Repository::path_hash( $row['rel'] );
			$row['rel_hash_ci'] = Repository::path_hash_ci( $row['rel'] );
			$row['size_name']   = substr( (string) $row['size_name'], 0, 64 );
			$clean[]            = $row;
		}
		self::insert_rows( self::files_table(), self::FILE_DEFAULTS, $clean );
	}

	/**
	 * Inserts usage rows.
	 *
	 * @param array $rows Rows (missing columns get defaults).
	 */
	public static function insert_usages( array $rows ): void {
		$clean = array();
		foreach ( $rows as $row ) {
			$row               = array_merge( self::USAGE_DEFAULTS, array_intersect_key( $row, self::USAGE_DEFAULTS ) );
			$row['pk_value']   = substr( (string) $row['pk_value'], 0, 191 );
			$row['object_ref'] = substr( (string) $row['object_ref'], 0, 1024 );
			$row['detail']     = substr( (string) $row['detail'], 0, 255 );
			$row['rule']       = substr( (string) $row['rule'], 0, 64 );
			$clean[]           = $row;
		}
		self::insert_rows( self::usage_table(), self::USAGE_DEFAULTS, $clean );
	}

	/**
	 * Multi-row INSERT in chunks. Column formats follow the default values' types.
	 *
	 * @param string $table    Table.
	 * @param array  $defaults Column => default value (defines columns and formats).
	 * @param array  $rows     Complete rows.
	 */
	private static function insert_rows( string $table, array $defaults, array $rows ): void {
		global $wpdb;
		if ( ! $rows ) {
			return;
		}
		$columns = array_keys( $defaults );
		$formats = array();
		foreach ( $defaults as $value ) {
			$formats[] = is_int( $value ) ? '%d' : '%s';
		}
		$tuple = '(' . implode( ',', $formats ) . ')';
		$cols  = implode( ',', array_fill( 0, count( $columns ), '%i' ) );
		foreach ( array_chunk( $rows, self::INSERT_CHUNK ) as $chunk ) {
			$args = array_merge( array( $table ), $columns );
			foreach ( $chunk as $row ) {
				foreach ( $columns as $column ) {
					$args[] = $row[ $column ];
				}
			}
			$sql = "INSERT INTO %i ({$cols}) VALUES " . implode( ',', array_fill( 0, count( $chunk ), $tuple ) );
			$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- built from constants and placeholders.
		}
	}

	/**
	 * Marks files as present on disk with their sizes.
	 *
	 * @param array<int,int> $bytes File ID => size.
	 */
	public static function mark_on_disk( array $bytes ): void {
		global $wpdb;
		foreach ( array_chunk( $bytes, self::INSERT_CHUNK, true ) as $chunk ) {
			$cases = '';
			$args  = array( self::files_table() );
			foreach ( $chunk as $id => $size ) {
				$cases .= ' WHEN %d THEN %d';
				$args[] = (int) $id;
				$args[] = (int) $size;
			}
			$ids  = array_map( 'intval', array_keys( $chunk ) );
			$args = array_merge( $args, $ids );
			$sql  = "UPDATE %i SET on_disk = 1, bytes = CASE id{$cases} ELSE bytes END WHERE id IN (" . Repository::placeholders( $ids, '%d' ) . ')';
			$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- built from constants and placeholders.
		}
	}

	/**
	 * File rows of a scan by case-insensitive path hash.
	 *
	 * @param int      $scan_id         Scan.
	 * @param string[] $hashes_ci       Case-insensitive hashes.
	 * @param bool     $registered_only Only files of attachments.
	 */
	public static function files_by_hash_ci( int $scan_id, array $hashes_ci, bool $registered_only = false ): array {
		global $wpdb;
		$hashes_ci = array_values( array_unique( $hashes_ci ) );
		if ( ! $hashes_ci ) {
			return array();
		}
		$sql = 'SELECT id, rel, attachment_id FROM %i WHERE scan_id = %d AND rel_hash_ci IN (' . Repository::placeholders( $hashes_ci ) . ')';
		if ( $registered_only ) {
			$sql .= ' AND attachment_id > 0';
		}
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( self::files_table(), $scan_id ), $hashes_ci ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Which of the given IDs are image attachments in the scan inventory.
	 *
	 * @param int   $scan_id Scan.
	 * @param int[] $ids     Candidate IDs.
	 * @return array<int,bool>
	 */
	public static function known_attachments( int $scan_id, array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$found = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT attachment_id FROM %i WHERE scan_id = %d AND attachment_id IN (' . Repository::placeholders( $chunk, '%d' ) . ')',
					array_merge( array( self::files_table(), $scan_id ), $chunk )
				)
			);
			foreach ( (array) $found as $id ) {
				$out[ (int) $id ] = true;
			}
		}
		return $out;
	}

	/**
	 * Removes all rows except those of one scan.
	 *
	 * @param int $keep Scan to keep (0 = none).
	 */
	public static function purge_except( int $keep ): void {
		global $wpdb;
		foreach ( array( self::files_table(), self::usage_table() ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE scan_id <> %d', $table, $keep ) );
		}
	}

	/**
	 * Summary of the latest completed scan, or null.
	 */
	public static function latest(): ?array {
		$scan = get_option( self::SCAN_OPTION );
		return ( is_array( $scan ) && ! empty( $scan['id'] ) ) ? $scan : null;
	}

	/**
	 * ID of the latest completed scan (0 if none).
	 */
	public static function latest_id(): int {
		$scan = self::latest();
		return $scan ? (int) $scan['id'] : 0;
	}

	/**
	 * Records a completed scan and removes older results.
	 *
	 * @param int   $scan_id Scan.
	 * @param array $summary Summary.
	 */
	public static function complete( int $scan_id, array $summary ): void {
		update_option( self::SCAN_OPTION, array_merge( $summary, array( 'id' => $scan_id ) ), false );
		self::purge_except( $scan_id );
	}

	/**
	 * Counts and sizes per group (library|stray) and status, for primary rows.
	 *
	 * @param int $scan_id Scan.
	 * @return array<string,array<string,array{n:int,bytes:int}>>
	 */
	public static function counts( int $scan_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT IF(attachment_id > 0, 'library', 'stray') AS grp, status, COUNT(*) AS n, SUM(group_bytes) AS b FROM %i WHERE scan_id = %d AND is_primary = 1 GROUP BY grp, status",
				self::files_table(),
				$scan_id
			),
			ARRAY_A
		);
		$out = array(
			'library' => array(),
			'stray'   => array(),
		);
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['grp'] ][ (string) $row['status'] ] = array(
				'n'     => (int) $row['n'],
				'bytes' => (int) $row['b'],
			);
		}
		return $out;
	}

	/**
	 * WHERE clause and arguments of a list view on the files table.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $view    Key of VIEWS.
	 * @param string $search  File name part, or an attachment ID.
	 * @return array{0:string,1:array}
	 */
	public static function view_where( int $scan_id, string $view, string $search = '' ): array {
		return self::views_where( $scan_id, array( $view ), $search );
	}

	/**
	 * WHERE clause and arguments for rows in any of several views.
	 *
	 * @param int      $scan_id Scan.
	 * @param string[] $views   Keys of VIEWS (unknown keys are ignored; none left means "unused").
	 * @param string   $search  File name part, or an attachment ID.
	 * @return array{0:string,1:array}
	 */
	public static function views_where( int $scan_id, array $views, string $search = '' ): array {
		global $wpdb;
		$parts = array();
		foreach ( array_unique( $views ) as $view ) {
			if ( isset( self::VIEWS[ $view ] ) ) {
				$parts[] = '(' . self::VIEWS[ $view ] . ')';
			}
		}
		if ( ! $parts ) {
			$parts[] = '(' . self::VIEWS['unused'] . ')';
		}
		$sql  = 'scan_id = %d AND is_primary = 1 AND (' . implode( ' OR ', $parts ) . ')';
		$args = array( $scan_id );
		if ( '' !== $search ) {
			if ( ctype_digit( $search ) ) {
				$sql   .= ' AND attachment_id = %d';
				$args[] = (int) $search;
			} else {
				$sql   .= ' AND rel LIKE %s';
				$args[] = '%' . $wpdb->esc_like( $search ) . '%';
			}
		}
		return array( $sql, $args );
	}

	/**
	 * Sets the status of an attachment's rows, or of one file row.
	 *
	 * @param int    $scan_id       Scan.
	 * @param int    $attachment_id Attachment (0 to use the file).
	 * @param int    $file_id       File row.
	 * @param string $status        New status.
	 * @param string $from          Only rows with this status ('' = any).
	 */
	public static function set_status( int $scan_id, int $attachment_id, int $file_id, string $status, string $from = '' ): void {
		global $wpdb;
		$sql  = 'UPDATE %i SET status = %s WHERE scan_id = %d AND ' . ( $attachment_id ? 'attachment_id = %d' : 'id = %d' );
		$args = array( self::files_table(), $status, $scan_id, $attachment_id ? $attachment_id : $file_id );
		if ( '' !== $from ) {
			$sql   .= ' AND status = %s';
			$args[] = $from;
		}
		$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from constants and placeholders.
	}

	/**
	 * Sets the status of a file that belongs to no attachment, by path.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $rel     Relative path.
	 * @param string $status  New status.
	 * @param string $from    Only rows with this status.
	 */
	public static function set_status_by_rel( int $scan_id, string $rel, string $status, string $from ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE scan_id = %d AND attachment_id = 0 AND rel_hash = %s AND status = %s', self::files_table(), $status, $scan_id, Repository::path_hash( $rel ), $from ) );
	}

	/**
	 * Whether any of the paths also belongs to another attachment.
	 *
	 * @param int      $scan_id       Scan.
	 * @param int      $attachment_id Attachment.
	 * @param string[] $rels          Relative paths.
	 */
	public static function shared_with_other( int $scan_id, int $attachment_id, array $rels ): bool {
		global $wpdb;
		$hashes = array();
		foreach ( $rels as $rel ) {
			$hashes[] = Repository::path_hash_ci( (string) $rel );
		}
		if ( ! $hashes ) {
			return false;
		}
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE scan_id = %d AND attachment_id > 0 AND attachment_id <> %d AND rel_hash_ci IN (' . Repository::placeholders( $hashes ) . ') LIMIT 1',
				array_merge( array( self::files_table(), $scan_id, $attachment_id ), $hashes )
			)
		);
	}

	/**
	 * Recomputes the counts stored with the latest scan (after removals or restores).
	 *
	 * @param int $scan_id Scan.
	 */
	public static function refresh_counts( int $scan_id ): void {
		$scan = self::latest();
		if ( ! $scan || (int) $scan['id'] !== $scan_id ) {
			return;
		}
		$scan['counts'] = self::counts( $scan_id );
		update_option( self::SCAN_OPTION, $scan, false );
	}

	/**
	 * Primary row of an attachment.
	 *
	 * @param int $scan_id       Scan.
	 * @param int $attachment_id Attachment.
	 */
	public static function primary_for_attachment( int $scan_id, int $attachment_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE scan_id = %d AND attachment_id = %d AND is_primary = 1 ORDER BY id ASC LIMIT 1', self::files_table(), $scan_id, $attachment_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * One file row.
	 *
	 * @param int $scan_id Scan.
	 * @param int $file_id File.
	 */
	public static function file( int $scan_id, int $file_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE scan_id = %d AND id = %d', self::files_table(), $scan_id, $file_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * All file rows of an attachment.
	 *
	 * @param int $scan_id       Scan.
	 * @param int $attachment_id Attachment.
	 */
	public static function attachment_files( int $scan_id, int $attachment_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE scan_id = %d AND attachment_id = %d ORDER BY is_primary DESC, id ASC', self::files_table(), $scan_id, $attachment_id ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Usage rows of an attachment (all its files and its ID) or of one unregistered file.
	 *
	 * @param int $scan_id       Scan.
	 * @param int $attachment_id Attachment (0 to use the file).
	 * @param int $file_id       File.
	 */
	public static function usages( int $scan_id, int $attachment_id, int $file_id = 0 ): array {
		global $wpdb;
		if ( $attachment_id ) {
			$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE scan_id = %d AND attachment_id = %d ORDER BY id ASC LIMIT %d', self::usage_table(), $scan_id, $attachment_id, self::WHERE_LIMIT );
		} else {
			$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE scan_id = %d AND file_id = %d AND attachment_id = 0 ORDER BY id ASC LIMIT %d', self::usage_table(), $scan_id, $file_id, self::WHERE_LIMIT );
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Groups usage rows by location: one entry per cell or file, with every rule,
	 * file and count that points there. Live locations first.
	 *
	 * @param array $rows Usage rows.
	 * @return array<int,array>
	 */
	public static function group_by_location( array $rows ): array {
		$groups = array();
		foreach ( $rows as $row ) {
			$key = implode( "\0", array( $row['table_name'], $row['pk_value'], $row['column_name'], $row['object_type'], $row['object_ref'] ) );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'table_name'  => (string) $row['table_name'],
					'pk_value'    => (string) $row['pk_value'],
					'column_name' => (string) $row['column_name'],
					'object_type' => (string) $row['object_type'],
					'object_id'   => (int) $row['object_id'],
					'object_ref'  => (string) $row['object_ref'],
					'context'     => (string) $row['context'],
					'rules'       => array(),
					'file_ids'    => array(),
					'detail'      => (string) $row['detail'],
					'count'       => 0,
				);
			}
			$groups[ $key ]['rules'][ (string) $row['rule'] ] = true;
			if ( (int) $row['file_id'] ) {
				$groups[ $key ]['file_ids'][ (int) $row['file_id'] ] = true;
			}
			$groups[ $key ]['count'] += (int) $row['count'];
		}
		$out = array_values( $groups );
		usort(
			$out,
			static function ( $a, $b ) {
				$la = Usage_Rules::LIVE === $a['context'] ? 0 : 1;
				$lb = Usage_Rules::LIVE === $b['context'] ? 0 : 1;
				return $la <=> $lb;
			}
		);
		return $out;
	}

	/**
	 * Status and reference count per attachment (for the Media Library column).
	 *
	 * @param int   $scan_id Scan.
	 * @param int[] $ids     Attachments.
	 * @return array<int,array{status:string,refs:int}>
	 */
	public static function attachment_statuses( int $scan_id, array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $scan_id || ! $ids ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT attachment_id, status, ref_count FROM %i WHERE scan_id = %d AND is_primary = 1 AND attachment_id IN (' . Repository::placeholders( $ids, '%d' ) . ')',
				array_merge( array( self::files_table(), $scan_id ), $ids )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['attachment_id'] ] = array(
				'status' => (string) $row['status'],
				'refs'   => (int) $row['ref_count'],
			);
		}
		return $out;
	}

	/**
	 * Relative paths of file IDs.
	 *
	 * @param int   $scan_id Scan.
	 * @param int[] $ids     File IDs.
	 * @return array<int,string>
	 */
	public static function rels( int $scan_id, array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, rel FROM %i WHERE scan_id = %d AND id IN (' . Repository::placeholders( $ids, '%d' ) . ')',
				array_merge( array( self::files_table(), $scan_id ), $ids )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['id'] ] = (string) $row['rel'];
		}
		return $out;
	}
}
