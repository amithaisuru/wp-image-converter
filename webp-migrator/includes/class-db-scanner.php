<?php
/**
 * Scans and rewrites references across the database.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Walks every table with the site prefix that has text columns and a single-column
 * primary key, in resumable keyset-paginated batches.
 *
 * Modes: preview (dry run with counts), replace (forward writes), verify (count
 * remaining references per attachment), reverse (rollback writes).
 */
final class DB_Scanner {

	const CONTEXT = array(
		'posts'       => array( 'post_type' ),
		'postmeta'    => array( 'post_id', 'meta_key' ),
		'comments'    => array( 'comment_post_ID' ),
		'commentmeta' => array( 'comment_id', 'meta_key' ),
		'termmeta'    => array( 'term_id', 'meta_key' ),
		'usermeta'    => array( 'user_id', 'meta_key' ),
		'options'     => array( 'option_name' ),
		'sitemeta'    => array( 'meta_key' ),
	);

	/** Columns never scanned in wp_posts. */
	const POSTS_SKIP_COLUMNS = array( 'guid', 'post_title', 'post_name', 'post_mime_type', 'post_status', 'post_type', 'post_password', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt' );

	/** Meta rows never scanned: attachment data handled by the converter, alt text, own data. */
	const SKIP_META = array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_wp_attachment_image_alt' );

	/**
	 * Run ID.
	 *
	 * @var int
	 */
	private $run_id;

	/**
	 * Mode.
	 *
	 * @var string
	 */
	private $mode;

	/**
	 * Map.
	 *
	 * @var Reference_Map
	 */
	private $map;

	/**
	 * Matcher.
	 *
	 * @var Url_Matcher
	 */
	private $matcher;

	/**
	 * Rewriter.
	 *
	 * @var Value_Rewriter
	 */
	private $rewriter;

	/**
	 * Rows per query.
	 *
	 * @var int
	 */
	private $batch;

	/**
	 * Constructor.
	 *
	 * @param int           $run_id Run ID.
	 * @param string        $mode   preview|replace|verify|reverse.
	 * @param Reference_Map $map    Map.
	 */
	public function __construct( int $run_id, string $mode, Reference_Map $map ) {
		$this->run_id   = $run_id;
		$this->mode     = $mode;
		$this->map      = $map;
		$this->matcher  = new Url_Matcher( 'reverse' === $mode ? 'reverse' : 'forward' );
		$this->rewriter = new Value_Rewriter( $this->matcher, $map, 'preview' === $mode );
		$this->batch    = (int) Settings::get( 'db_batch_size' );
	}

	/**
	 * Discovers scannable tables.
	 *
	 * @return array{tables:array,no_pk:string[]}
	 */
	public static function discover(): array {
		global $wpdb;
		$prefix   = $wpdb->prefix;
		$own      = $prefix . 'wpmig_';
		$excluded = (array) Settings::get( 'excluded_tables' );
		$tables   = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		$out      = array();
		$no_pk    = array();
		$other    = is_multisite() && $prefix === $wpdb->base_prefix ? '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '[0-9]+_/' : '';

		foreach ( (array) $tables as $table ) {
			if ( ! is_string( $table ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) || 0 !== strpos( $table, $prefix ) ) {
				continue;
			}
			if ( 0 === strpos( $table, $own ) || in_array( $table, $excluded, true ) ) {
				continue;
			}
			// On the main site, other sites' tables (wp_2_…) are out of scope.
			if ( '' !== $other && preg_match( $other, $table ) ) {
				continue;
			}
			$columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
			$keys    = $wpdb->get_results( $wpdb->prepare( "SHOW KEYS FROM %i WHERE Key_name = 'PRIMARY'", $table ), ARRAY_A );
			$base    = substr( $table, strlen( $prefix ) );
			$names   = array();
			$text    = array();
			foreach ( (array) $columns as $column ) {
				$name = (string) $column['Field'];
				if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $name ) ) {
					continue;
				}
				$names[] = $name;
				if ( preg_match( '/^(?:(?:var)?char|(?:tiny|medium|long)?text|json)\b/i', (string) $column['Type'] ) ) {
					$text[] = $name;
				}
			}
			if ( 'posts' === $base ) {
				$text = array_values( array_diff( $text, self::POSTS_SKIP_COLUMNS ) );
			}
			if ( ! $text ) {
				continue;
			}
			$pk_columns = array();
			foreach ( (array) $keys as $key ) {
				$pk_columns[ (string) $key['Column_name'] ] = true;
			}
			if ( 1 !== count( $pk_columns ) ) {
				$no_pk[] = $table;
				continue;
			}
			$pk = (string) key( $pk_columns );
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $pk ) ) {
				$no_pk[] = $table;
				continue;
			}
			$text = array_values( array_diff( $text, array( $pk ) ) );
			$ctx  = array();
			foreach ( self::CONTEXT[ $base ] ?? array() as $column ) {
				if ( in_array( $column, $names, true ) ) {
					$ctx[] = $column;
				}
			}
			if ( $text ) {
				$out[] = array(
					'table' => $table,
					'base'  => $base,
					'pk'    => $pk,
					'cols'  => $text,
					'ctx'   => $ctx,
					'names' => $names,
				);
			}
		}
		return array(
			'tables' => $out,
			'no_pk'  => $no_pk,
		);
	}

	/**
	 * Fresh scan state.
	 */
	public static function init_state(): array {
		$found = self::discover();
		return array(
			'tables'    => $found['tables'],
			'no_pk'     => $found['no_pk'],
			'ti'        => 0,
			'last'      => null,
			'rows'      => 0,
			'refs'      => 0,
			'changed'   => 0,
			'conflicts' => 0,
			'errors'    => 0,
			'stats'     => array(),
		);
	}

	/**
	 * Processes batches until done or out of budget.
	 *
	 * @param array $state    State (by reference).
	 * @param float $deadline microtime deadline.
	 * @return bool Done.
	 */
	public function run( array &$state, float $deadline ): bool {
		while ( $state['ti'] < count( $state['tables'] ) ) {
			if ( Runner::out_of_budget( $deadline ) ) {
				return false;
			}
			if ( $this->batch( $state['tables'][ $state['ti'] ], $state ) ) {
				++$state['ti'];
				$state['last'] = null;
			}
		}
		return true;
	}

	/**
	 * Whether this mode writes.
	 */
	private function writes(): bool {
		return in_array( $this->mode, array( 'replace', 'reverse' ), true );
	}

	/**
	 * One batch of one table.
	 *
	 * @param array $spec  Table spec.
	 * @param array $state State.
	 * @return bool Table finished.
	 */
	private function batch( array $spec, array &$state ): bool {
		global $wpdb;
		$table  = $spec['table'];
		$pk     = $spec['pk'];
		$tokens = $this->matcher->like_tokens( 'preview' === $this->mode );
		if ( ! $tokens ) {
			return true;
		}

		$select = array( '%i' );
		$args   = array( $pk );
		foreach ( $spec['ctx'] as $column ) {
			$select[] = '%i';
			$args[]   = $column;
		}
		foreach ( $spec['cols'] as $i => $column ) {
			$select[] = '%i';
			$args[]   = $column;
			if ( $this->writes() ) {
				$select[] = 'MD5(%i) AS %i';
				$args[]   = $column;
				$args[]   = 'wpmig_md5_' . $i;
			}
		}
		$sql    = 'SELECT ' . implode( ', ', $select ) . ' FROM %i WHERE ';
		$args[] = $table;
		if ( null !== $state['last'] ) {
			$sql   .= '%i > %s AND ';
			$args[] = $pk;
			$args[] = (string) $state['last'];
		}
		$likes = array();
		foreach ( $spec['cols'] as $column ) {
			foreach ( $tokens as $token ) {
				$likes[] = '%i LIKE %s';
				$args[]  = $column;
				$args[]  = '%' . $wpdb->esc_like( $token ) . '%';
			}
		}
		$sql   .= '(' . implode( ' OR ', $likes ) . ') ORDER BY %i ASC LIMIT %d';
		$args[] = $pk;
		$args[] = $this->batch;

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers via %i.
		if ( ! is_array( $rows ) || ( '' !== $wpdb->last_error && ! $rows ) ) {
			++$state['errors'];
			Logger::error(
				'scan_error',
				/* translators: %s: table name. */
				sprintf( __( 'Could not read table %s; it was skipped.', 'webp-migrator' ), $table ),
				array(),
				$this->run_id
			);
			return true;
		}
		if ( ! $rows ) {
			return true;
		}

		$skip = $this->skip_rows( $spec, $rows );
		$keys = array();
		foreach ( $rows as $i => $row ) {
			if ( isset( $skip[ $i ] ) ) {
				continue;
			}
			foreach ( $spec['cols'] as $column ) {
				if ( isset( $row[ $column ] ) && is_string( $row[ $column ] ) && '' !== $row[ $column ] ) {
					foreach ( $this->matcher->collect_keys( $row[ $column ] ) as $key ) {
						$keys[] = $key;
					}
				}
			}
		}
		$this->map->prefetch( $keys );

		foreach ( $rows as $i => $row ) {
			++$state['rows'];
			$state['last'] = (string) $row[ $pk ];
			if ( isset( $skip[ $i ] ) ) {
				continue;
			}
			foreach ( $spec['cols'] as $ci => $column ) {
				$value = $row[ $column ] ?? null;
				if ( ! is_string( $value ) || '' === $value ) {
					continue;
				}
				if ( 'posts' === $spec['base'] && 'post_excerpt' === $column && isset( $row['post_type'] ) && 'attachment' === $row['post_type'] ) {
					continue; // Attachment caption is never changed.
				}
				if ( ! $this->matcher->might_contain( $value ) && 'preview' !== $this->mode ) {
					continue;
				}
				$result = $this->rewriter->process( $value );
				$this->record( $spec, $row, $column, $value, $result, (string) ( $row[ 'wpmig_md5_' . $ci ] ?? '' ), $state );
			}
		}
		return count( $rows ) < $this->batch;
	}

	/**
	 * Rows to skip in a batch.
	 *
	 * @param array $spec Table spec.
	 * @param array $rows Rows.
	 * @return array<int,bool>
	 */
	private function skip_rows( array $spec, array $rows ): array {
		global $wpdb;
		$skip      = array();
		$revisions = (bool) Settings::get( 'include_revisions' );
		switch ( $spec['base'] ) {
			case 'posts':
				if ( ! $revisions ) {
					foreach ( $rows as $i => $row ) {
						if ( isset( $row['post_type'] ) && 'revision' === $row['post_type'] ) {
							$skip[ $i ] = true;
						}
					}
				}
				break;
			case 'postmeta':
				$ids = array();
				foreach ( $rows as $i => $row ) {
					$key = (string) ( $row['meta_key'] ?? '' );
					if ( in_array( $key, self::SKIP_META, true ) || 0 === strpos( $key, '_wpmig' ) ) {
						$skip[ $i ] = true;
					} elseif ( isset( $row['post_id'] ) ) {
						$ids[ (int) $row['post_id'] ] = true;
					}
				}
				if ( ! $revisions && $ids ) {
					$ids   = array_keys( $ids );
					$types = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND ID IN (" . Repository::placeholders( $ids, '%d' ) . ')',
							$ids
						),
						ARRAY_A
					);
					$rev   = array();
					foreach ( (array) $types as $type ) {
						$rev[ (int) $type['ID'] ] = true;
					}
					foreach ( $rows as $i => $row ) {
						if ( isset( $row['post_id'] ) && isset( $rev[ (int) $row['post_id'] ] ) ) {
							$skip[ $i ] = true;
						}
					}
				}
				break;
			case 'options':
				foreach ( $rows as $i => $row ) {
					$name = (string) ( $row['option_name'] ?? '' );
					if ( 0 === strpos( $name, 'wpmig_' ) || 0 === strpos( $name, '_transient_wpmig' ) || 0 === strpos( $name, '_transient_timeout_' ) || 0 === strpos( $name, '_site_transient_timeout_' ) ) {
						$skip[ $i ] = true;
					}
				}
				break;
		}
		return $skip;
	}

	/**
	 * Where a cell lives (for reports and edit links). Never contains content.
	 *
	 * @param array  $spec   Table spec.
	 * @param array  $row    Row.
	 * @param string $column Column.
	 */
	public static function location( array $spec, array $row, string $column ): array {
		$loc = array(
			'table_name'  => $spec['table'],
			'pk_value'    => (string) $row[ $spec['pk'] ],
			'column_name' => $column,
		);
		$pk  = (int) $row[ $spec['pk'] ];
		switch ( $spec['base'] ) {
			case 'posts':
				$loc['object_type'] = 'post';
				$loc['object_id']   = $pk;
				break;
			case 'postmeta':
				$loc['object_type'] = 'post';
				$loc['object_id']   = (int) ( $row['post_id'] ?? 0 );
				$loc['object_ref']  = (string) ( $row['meta_key'] ?? '' );
				break;
			case 'comments':
				$loc['object_type'] = 'comment';
				$loc['object_id']   = $pk;
				break;
			case 'commentmeta':
				$loc['object_type'] = 'comment';
				$loc['object_id']   = (int) ( $row['comment_id'] ?? 0 );
				$loc['object_ref']  = (string) ( $row['meta_key'] ?? '' );
				break;
			case 'terms':
				$loc['object_type'] = 'term';
				$loc['object_id']   = $pk;
				break;
			case 'termmeta':
				$loc['object_type'] = 'term';
				$loc['object_id']   = (int) ( $row['term_id'] ?? 0 );
				$loc['object_ref']  = (string) ( $row['meta_key'] ?? '' );
				break;
			case 'users':
				$loc['object_type'] = 'user';
				$loc['object_id']   = $pk;
				break;
			case 'usermeta':
				$loc['object_type'] = 'user';
				$loc['object_id']   = (int) ( $row['user_id'] ?? 0 );
				$loc['object_ref']  = (string) ( $row['meta_key'] ?? '' );
				break;
			case 'options':
				$loc['object_type'] = 'option';
				$loc['object_ref']  = (string) ( $row['option_name'] ?? '' );
				break;
		}
		return $loc;
	}

	/**
	 * Records stats and findings, and writes in write modes.
	 *
	 * @param array  $spec   Table spec.
	 * @param array  $row    Row.
	 * @param string $column Column.
	 * @param string $old    Old value.
	 * @param array  $result Rewrite result.
	 * @param string $md5    MD5 of the old value as computed by MySQL.
	 * @param array  $state  State.
	 */
	private function record( array $spec, array $row, string $column, string $old, array $result, string $md5, array &$state ): void {
		$report = $result['report'];
		$key    = $spec['table'] . '.' . $column;
		if ( $report['count'] || $report['blocked'] || $report['foreign'] ) {
			if ( ! isset( $state['stats'][ $key ] ) ) {
				$state['stats'][ $key ] = array(
					'rows'    => 0,
					'refs'    => 0,
					'blocked' => 0,
					'foreign' => 0,
				);
			}
			++$state['stats'][ $key ]['rows'];
			$state['stats'][ $key ]['refs']    += $report['count'];
			$state['stats'][ $key ]['blocked'] += $report['blocked'];
			$state['stats'][ $key ]['foreign'] += array_sum( $report['foreign'] );
		}
		$state['refs'] += $report['count'];

		switch ( $this->mode ) {
			case 'preview':
				$loc = null;
				foreach ( $report['foreign'] as $host => $n ) {
					$loc = $loc ?? self::location( $spec, $row, $column );
					Repository::add_finding( $this->run_id, 'foreign_host', array_merge( $loc, array( 'detail' => (string) $host, 'count' => (int) $n ) ) );
				}
				$issues = Value_Rewriter::unchangeable_issues( $report );
				if ( $issues ) {
					$loc = $loc ?? self::location( $spec, $row, $column );
					Repository::add_finding( $this->run_id, 'unchangeable', array_merge( $loc, array( 'detail' => implode( ',', $issues ), 'count' => (int) $report['blocked'] ) ) );
				}
				if ( $report['encoded'] ) {
					$loc = $loc ?? self::location( $spec, $row, $column );
					Repository::add_finding( $this->run_id, 'encoded', array_merge( $loc, array( 'detail' => 'base64' ) ) );
				}
				break;

			case 'verify':
				$per = $report['attachments'];
				foreach ( $report['blocked_attachments'] as $aid => $n ) {
					$per[ $aid ] = ( $per[ $aid ] ?? 0 ) + $n;
				}
				if ( $per ) {
					$loc = self::location( $spec, $row, $column );
					foreach ( $per as $aid => $n ) {
						Repository::add_finding( $this->run_id, 'remaining_ref', array_merge( $loc, array( 'attachment_id' => (int) $aid, 'count' => (int) $n ) ) );
					}
				}
				break;

			case 'replace':
			case 'reverse':
				if ( $result['value'] !== $old ) {
					$this->write( $spec, $row, $column, $result, $md5, $state );
				}
				break;
		}
	}

	/**
	 * Compare-and-swap write with one retry.
	 *
	 * @param array  $spec   Table spec.
	 * @param array  $row    Row.
	 * @param string $column Column.
	 * @param array  $result Rewrite result.
	 * @param string $md5    MD5 of the value we read.
	 * @param array  $state  State.
	 */
	private function write( array $spec, array $row, string $column, array $result, string $md5, array &$state ): void {
		global $wpdb;
		$table = $spec['table'];
		$pk    = $spec['pk'];
		$pkv   = (string) $row[ $pk ];
		$count = (int) $result['report']['count'];
		$ok    = $this->cas( $table, $pk, $pkv, $column, $result['value'], $md5 );

		if ( true !== $ok ) {
			$fresh = $wpdb->get_row( $wpdb->prepare( 'SELECT %i AS v, MD5(%i) AS h FROM %i WHERE %i = %s', $column, $column, $table, $pk, $pkv ), ARRAY_A );
			if ( ! is_array( $fresh ) || ! is_string( $fresh['v'] ) ) {
				return; // Row is gone.
			}
			$again = $this->rewriter->process( $fresh['v'] );
			if ( $again['value'] === $fresh['v'] ) {
				return; // Nothing left to change.
			}
			$count = (int) $again['report']['count'];
			$ok    = $this->cas( $table, $pk, $pkv, $column, $again['value'], (string) $fresh['h'] );
			if ( true !== $ok ) {
				++$state['conflicts'];
				Repository::add_finding(
					$this->run_id,
					'conflict',
					array_merge( self::location( $spec, $row, $column ), array( 'detail' => 'error' === $ok ? 'write_failed' : 'changed_concurrently' ) )
				);
				Logger::warning(
					'write_conflict',
					/* translators: 1: table, 2: column, 3: primary key value. */
					sprintf( __( 'Could not update %1$s.%2$s (row %3$s); it changed during the run or the write failed.', 'webp-migrator' ), $table, $column, $pkv ),
					array(),
					$this->run_id
				);
				return;
			}
		}
		++$state['changed'];
		Repository::log_change( $this->run_id, 'reverse' === $this->mode ? 'reverse' : 'forward', $table, $pk, $pkv, $column, $count );
		$this->clean_cache( $spec, $row );
	}

	/**
	 * UPDATE … WHERE pk = ? AND MD5(col) = ?.
	 *
	 * @param string $table  Table.
	 * @param string $pk     PK column.
	 * @param string $pkv    PK value.
	 * @param string $column Column.
	 * @param string $value  New value.
	 * @param string $md5    Expected MD5.
	 * @return true|string True, 'conflict' or 'error'.
	 */
	private function cas( string $table, string $pk, string $pkv, string $column, string $value, string $md5 ) {
		global $wpdb;
		if ( '' === $md5 ) {
			return 'conflict';
		}
		$result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %s WHERE %i = %s AND MD5(%i) = %s', $table, $column, $value, $pk, $pkv, $column, $md5 ) );
		if ( false === $result ) {
			return 'error';
		}
		return (int) $result >= 1 ? true : 'conflict';
	}

	/**
	 * Cleans object-cache entries related to a written row.
	 *
	 * @param array $spec Table spec.
	 * @param array $row  Row.
	 */
	private function clean_cache( array $spec, array $row ): void {
		$pk = $row[ $spec['pk'] ];
		switch ( $spec['base'] ) {
			case 'posts':
				clean_post_cache( (int) $pk );
				break;
			case 'postmeta':
				if ( isset( $row['post_id'] ) ) {
					wp_cache_delete( (int) $row['post_id'], 'post_meta' );
					clean_post_cache( (int) $row['post_id'] );
				}
				break;
			case 'options':
				if ( isset( $row['option_name'] ) ) {
					wp_cache_delete( (string) $row['option_name'], 'options' );
				}
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				break;
			case 'terms':
				clean_term_cache( (int) $pk );
				break;
			case 'termmeta':
				if ( isset( $row['term_id'] ) ) {
					wp_cache_delete( (int) $row['term_id'], 'term_meta' );
				}
				break;
			case 'users':
				clean_user_cache( (int) $pk );
				break;
			case 'usermeta':
				if ( isset( $row['user_id'] ) ) {
					wp_cache_delete( (int) $row['user_id'], 'user_meta' );
				}
				break;
			case 'comments':
				clean_comment_cache( (int) $pk );
				break;
			case 'commentmeta':
				if ( isset( $row['comment_id'] ) ) {
					wp_cache_delete( (int) $row['comment_id'], 'comment_meta' );
				}
				break;
			case 'sitemeta':
				if ( isset( $row['meta_key'] ) ) {
					wp_cache_delete( get_current_network_id() . ':' . $row['meta_key'], 'site-options' );
				}
				break;
		}
	}

	/**
	 * Progress for display.
	 *
	 * @param array $state State.
	 */
	public static function progress( array $state ): array {
		return array(
			'done'  => (int) ( $state['ti'] ?? 0 ),
			'total' => isset( $state['tables'] ) ? count( $state['tables'] ) : 0,
		);
	}
}
