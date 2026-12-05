<?php
/**
 * Media usage scan: which image files are used on the site, and where.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. Runs as a "usage" run in resumable steps:
 *
 * 1. inventory  – every file of every image attachment (main, original, sizes, edit backups),
 *                 then every image file on disk in uploads (files no attachment knows about,
 *                 old sizes, originals kept after WebP conversion).
 * 2. db_urls    – every table with the site prefix: upload URLs, resolved to files.
 * 3. db_ids     – attachment IDs: featured images, blocks, wp-image-N, shortcodes, galleries,
 *                 logos, widgets, ACF fields, SEO plugins and WooCommerce (see Usage_Rules).
 * 4. code       – theme and plugin files, and CSS files in uploads (page builder caches).
 * 5. summarize  – used / weak (only drafts, trash, revisions, inactive themes, caches) / unused.
 *
 * An attachment counts as used when any of its files or its ID is used; then all of its
 * files are used, because WordPress picks sizes itself (srcset).
 */
final class Usage_Scanner {

	const ATTACHMENT_BATCH = 200;
	const ID_BATCH         = 200;
	const FILE_CHUNK       = 200;
	const CSS_CAP          = 2000;

	const DISK_PATTERN = '/\.(?:' . Usage_Rules::IMAGE_EXT_ALT . ')$/i';

	/** Plain substrings that prefilter post_content for ID patterns. */
	const CONTENT_TOKENS = array( 'wp-image-', '<!-- wp:', 'ids=', 'include=', 'image=', 'images=', 'image_id=', 'img=', 'img_id=', 'attachment_id=', 'logo=', 'photo=' );

	/**
	 * ACF field key => type, for the current request.
	 *
	 * @var array<string,string>|null
	 */
	private static $acf_types = null;

	/* ---------------------------------------------------------------------
	 * Step 1: inventory
	 * ------------------------------------------------------------------- */

	/**
	 * Builds the file inventory.
	 *
	 * @param int   $scan_id  Scan (run ID).
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool Done.
	 */
	public static function inventory( int $scan_id, array &$state, float $deadline ): bool {
		global $wpdb;
		if ( ! isset( $state['phase'] ) ) {
			// Results of cancelled scans go; the latest completed scan stays until this one completes.
			Usage_Store::purge_except( Usage_Store::latest_id() );
			$state = array(
				'phase'        => 'attachments',
				'cursor'       => 0,
				'done'         => 0,
				'total'        => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%'" ),
				'files'        => 0,
				'skipped'      => 0,
				'dirs'         => array(),
				'di'           => 0,
				'dirs_total'   => 0,
				'on_disk'      => 0,
				'unregistered' => 0,
				'extra'        => 0,
				'css'          => array(),
			);
		}

		if ( 'attachments' === $state['phase'] ) {
			while ( true ) {
				if ( Runner::out_of_budget( $deadline ) ) {
					return false;
				}
				$ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%%' AND ID > %d ORDER BY ID ASC LIMIT %d",
						(int) $state['cursor'],
						self::ATTACHMENT_BATCH
					)
				);
				if ( ! $ids ) {
					break;
				}
				$ids = array_map( 'intval', $ids );
				update_meta_cache( 'post', $ids );
				$rows = array();
				foreach ( $ids as $aid ) {
					$state['cursor'] = $aid;
					++$state['done'];
					$files = self::attachment_files( $aid );
					if ( ! $files ) {
						++$state['skipped'];
						continue;
					}
					foreach ( $files as $rel => $info ) {
						$rows[] = array(
							'scan_id'       => $scan_id,
							'attachment_id' => $aid,
							'rel'           => (string) $rel,
							'role'          => $info[0],
							'size_name'     => $info[1],
							'is_primary'    => 'main' === $info[0] ? 1 : 0,
						);
					}
				}
				foreach ( $ids as $aid ) {
					wp_cache_delete( $aid, 'post_meta' );
				}
				Usage_Store::insert_files( $rows );
				$state['files'] += count( $rows );
			}
			$state['dirs']       = File_Scanner::upload_dirs();
			$state['dirs_total'] = count( $state['dirs'] );
			$state['di']         = 0;
			$state['phase']      = 'disk';
		}

		if ( 'disk' === $state['phase'] ) {
			while ( $state['di'] < count( $state['dirs'] ) ) {
				if ( Runner::out_of_budget( $deadline ) ) {
					return false;
				}
				$dir = (string) $state['dirs'][ $state['di'] ];
				++$state['di'];
				self::inventory_dir( $scan_id, $dir, $state );
			}
			$state['dirs']  = array();
			$state['phase'] = 'done';
			Logger::info(
				'usage_inventory_done',
				sprintf(
					/* translators: 1: attachments, 2: files of attachments, 3: image files on disk, 4: files that belong to no attachment. */
					__( 'Image files found: %1$d images in the Media Library with %2$d files; %3$d image files on disk, %4$d of them not in the Media Library.', 'webp-migrator' ),
					(int) $state['done'] - (int) $state['skipped'],
					(int) $state['files'],
					(int) $state['on_disk'],
					(int) $state['unregistered']
				),
				array(),
				$scan_id
			);
		}
		return true;
	}

	/**
	 * Files of an image attachment: relative path => [role, size name].
	 *
	 * @param int $aid Attachment.
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function attachment_files( int $aid ): array {
		$attached = (string) get_post_meta( $aid, '_wp_attached_file', true );
		if ( ! Path_Guard::validate_rel( $attached ) ) {
			return array(); // Missing, absolute or remote (offloaded) path.
		}
		$dir = Path_Guard::dir_of( $attached );
		$out = array( $attached => array( 'main', '' ) );
		$add = static function ( $name, string $role, string $size ) use ( $dir, &$out ) {
			if ( ! is_string( $name ) || '' === $name || false !== strpos( $name, '/' ) ) {
				return;
			}
			$rel = Path_Guard::join( $dir, $name );
			if ( Path_Guard::validate_rel( $rel ) && ! isset( $out[ $rel ] ) ) {
				$out[ $rel ] = array( $role, $size );
			}
		};
		$meta = get_post_meta( $aid, '_wp_attachment_metadata', true );
		if ( is_array( $meta ) ) {
			$add( $meta['original_image'] ?? '', 'original', '' );
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $size ) {
				if ( is_array( $size ) ) {
					$add( $size['file'] ?? '', 'size', (string) $name );
				}
			}
		}
		$backups = get_post_meta( $aid, '_wp_attachment_backup_sizes', true );
		foreach ( is_array( $backups ) ? $backups : array() as $name => $backup ) {
			if ( is_array( $backup ) ) {
				$add( $backup['file'] ?? '', 'backup', (string) $name );
			}
		}
		return $out;
	}

	/**
	 * Inventories the image files of one upload directory.
	 *
	 * @param int    $scan_id Scan.
	 * @param string $dir     Relative directory ('' = uploads root).
	 * @param array  $state   State.
	 */
	private static function inventory_dir( int $scan_id, string $dir, array &$state ): void {
		$names = Path_Guard::list_dir( 'uploads', $dir );
		if ( ! is_array( $names ) ) {
			return;
		}
		$images = array();
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( Path_Guard::is_temp_name( $name ) ) {
				continue;
			}
			if ( preg_match( self::DISK_PATTERN, $name ) ) {
				$images[] = Path_Guard::join( $dir, $name );
			} elseif ( count( $state['css'] ) < self::CSS_CAP && preg_match( '/\.css$/i', $name ) ) {
				$state['css'][] = Path_Guard::join( $dir, $name );
			}
		}
		foreach ( array_chunk( $images, self::FILE_CHUNK ) as $chunk ) {
			self::inventory_files( $scan_id, $chunk, $state );
		}
	}

	/**
	 * Matches files on disk with the inventory; adds the ones it does not know.
	 *
	 * @param int      $scan_id Scan.
	 * @param string[] $rels    Relative paths that exist on disk.
	 * @param array    $state   State.
	 */
	private static function inventory_files( int $scan_id, array $rels, array &$state ): void {
		$sizes  = array();
		$hashes = array();
		foreach ( $rels as $rel ) {
			$size = Path_Guard::size( 'uploads', $rel );
			if ( $size <= 0 ) {
				continue; // Not a regular file, unreadable or a symlink.
			}
			$sizes[ $rel ] = $size;
			$hashes[]      = Repository::path_hash_ci( $rel );
		}
		if ( ! $sizes ) {
			return;
		}
		$known = array();
		foreach ( Usage_Store::files_by_hash_ci( $scan_id, $hashes ) as $row ) {
			$known[ strtolower( (string) $row['rel'] ) ][] = $row;
		}
		$on_disk = array();
		$missing = array();
		foreach ( $sizes as $rel => $size ) {
			$rows = $known[ strtolower( $rel ) ] ?? array();
			if ( ! $rows ) {
				$missing[ $rel ] = $size;
				continue;
			}
			$exact = array_filter(
				$rows,
				static function ( $row ) use ( $rel ) {
					return (string) $row['rel'] === (string) $rel;
				}
			);
			foreach ( $exact ? $exact : $rows as $row ) {
				$on_disk[ (int) $row['id'] ] = $size;
			}
		}
		Usage_Store::mark_on_disk( $on_disk );
		$state['on_disk'] += count( $sizes );
		if ( ! $missing ) {
			return;
		}

		// Files no attachment lists: an old size or edit of an attachment, an original the
		// migration kept after converting, or a file that belongs to nothing.
		$owners = self::owners_of( $scan_id, array_keys( $missing ) );
		$rows   = array();
		foreach ( $missing as $rel => $size ) {
			$owner = $owners[ $rel ] ?? null;
			$rows[] = array(
				'scan_id'       => $scan_id,
				'attachment_id' => $owner ? $owner[0] : 0,
				'rel'           => (string) $rel,
				'role'          => $owner ? $owner[1] : 'unregistered',
				'bytes'         => (int) $size,
				'on_disk'       => 1,
				'is_primary'    => $owner ? 0 : 1,
			);
			if ( $owner ) {
				++$state['extra'];
			} else {
				++$state['unregistered'];
			}
		}
		Usage_Store::insert_files( $rows );
	}

	/**
	 * Attachment that a file not in its metadata belongs to.
	 *
	 * @param int      $scan_id Scan.
	 * @param string[] $rels    Relative paths.
	 * @return array<string,array{0:int,1:string}> rel => [attachment ID, role].
	 */
	private static function owners_of( int $scan_id, array $rels ): array {
		global $wpdb;
		$out = array();

		// Originals kept next to their WebP versions by a migration.
		$hashes = array();
		foreach ( $rels as $rel ) {
			$hashes[] = Repository::path_hash_ci( $rel );
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT old_rel, attachment_id FROM %i WHERE status = 'converted' AND old_hash_ci IN (" . Repository::placeholders( $hashes ) . ')',
				array_merge( array( Repository::table( 'files' ) ), $hashes )
			),
			ARRAY_A
		);
		$converted = array();
		foreach ( (array) $rows as $row ) {
			$converted[ strtolower( (string) $row['old_rel'] ) ] = (int) $row['attachment_id'];
		}
		$variants = array();
		foreach ( $rels as $rel ) {
			$aid = $converted[ strtolower( $rel ) ] ?? 0;
			if ( $aid ) {
				$out[ $rel ] = array( $aid, 'webp_original' );
				continue;
			}
			foreach ( Usage_Rules::variant_keys( $rel ) as $variant ) {
				$variants[ strtolower( $variant ) ][] = $rel;
			}
		}
		if ( ! $variants ) {
			return $out;
		}

		// Sizes and edits that are no longer in the metadata.
		$hashes = array();
		foreach ( array_keys( $variants ) as $variant ) {
			$hashes[] = Repository::path_hash( (string) $variant );
		}
		foreach ( Usage_Store::files_by_hash_ci( $scan_id, $hashes, true ) as $row ) {
			foreach ( $variants[ strtolower( (string) $row['rel'] ) ] ?? array() as $rel ) {
				if ( ! isset( $out[ $rel ] ) ) {
					$out[ $rel ] = array( (int) $row['attachment_id'], 'extra_size' );
				}
			}
		}
		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Step 2: URLs in the database
	 * ------------------------------------------------------------------- */

	/**
	 * Scans every table for upload URLs.
	 *
	 * @param int   $scan_id  Scan.
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool Done.
	 */
	public static function db_urls( int $scan_id, array &$state, float $deadline ): bool {
		if ( ! isset( $state['tables'] ) ) {
			$found = DB_Scanner::discover();
			$state = array(
				'tables' => $found['tables'],
				'no_pk'  => $found['no_pk'],
				'ti'     => 0,
				'last'   => null,
				'rows'   => 0,
				'refs'   => 0,
			);
			if ( $found['no_pk'] ) {
				Logger::warning(
					'no_pk',
					/* translators: %s: table names. */
					sprintf( __( 'Tables without a single-column primary key were not scanned: %s', 'webp-migrator' ), implode( ', ', $found['no_pk'] ) ),
					array(),
					$scan_id
				);
			}
		}
		$matcher = new Url_Matcher( 'usage' );
		$map     = new Usage_Map( $scan_id );
		$themes  = self::active_themes();
		while ( $state['ti'] < count( $state['tables'] ) ) {
			if ( Runner::out_of_budget( $deadline ) ) {
				return false;
			}
			if ( self::url_batch( $scan_id, $state['tables'][ $state['ti'] ], $state, $matcher, $map, $themes ) ) {
				++$state['ti'];
				$state['last'] = null;
			}
		}
		Logger::info(
			'usage_urls_done',
			/* translators: 1: references, 2: rows. */
			sprintf( __( 'Database URLs: %1$d references to image files in %2$d rows.', 'webp-migrator' ), (int) $state['refs'], (int) $state['rows'] ),
			array(),
			$scan_id
		);
		return true;
	}

	/**
	 * One batch of one table.
	 *
	 * @param int         $scan_id Scan.
	 * @param array       $spec    Table spec from DB_Scanner::discover().
	 * @param array       $state   State.
	 * @param Url_Matcher $matcher Matcher.
	 * @param Usage_Map   $map     Map.
	 * @param string[]    $themes  Active theme slugs.
	 * @return bool Table finished.
	 */
	private static function url_batch( int $scan_id, array $spec, array &$state, Url_Matcher $matcher, Usage_Map $map, array $themes ): bool {
		global $wpdb;
		$table  = $spec['table'];
		$pk     = $spec['pk'];
		$batch  = (int) Settings::get( 'db_batch_size' );
		$tokens = $matcher->like_tokens();
		if ( ! $tokens ) {
			return true;
		}
		$extra = array();
		if ( 'posts' === $spec['base'] ) {
			$extra = array( 'post_type', 'post_status' );
		} elseif ( 'comments' === $spec['base'] ) {
			$extra = array( 'comment_approved' );
		}
		$ctx = array_values( array_diff( array_unique( array_merge( $spec['ctx'], array_intersect( $extra, (array) ( $spec['names'] ?? array() ) ) ) ), $spec['cols'] ) );

		$select = array( '%i' );
		$args   = array( $pk );
		foreach ( array_merge( $ctx, $spec['cols'] ) as $column ) {
			$select[] = '%i';
			$args[]   = $column;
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
		$args[] = $batch;

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers via %i.
		if ( ! is_array( $rows ) || ( '' !== $wpdb->last_error && ! $rows ) ) {
			Logger::warning(
				'scan_error',
				/* translators: %s: table name. */
				sprintf( __( 'Could not read table %s; it was skipped.', 'webp-migrator' ), $table ),
				array(),
				$scan_id
			);
			return true;
		}
		if ( ! $rows ) {
			return true;
		}

		$parents   = 'postmeta' === $spec['base'] ? self::post_contexts( wp_list_pluck( $rows, 'post_id' ) ) : array();
		$revisions = (bool) Settings::get( 'include_revisions' );
		$found     = array();
		$keys      = array();
		foreach ( $rows as $i => $row ) {
			++$state['rows'];
			$state['last'] = (string) $row[ $pk ];
			$context       = self::row_context( $spec, $row, $parents, $themes );
			if ( null === $context || ( 'revision' === $context && ! $revisions ) ) {
				continue;
			}
			foreach ( $spec['cols'] as $column ) {
				$value = $row[ $column ] ?? null;
				if ( ! is_string( $value ) || '' === $value ) {
					continue;
				}
				$refs = array();
				foreach ( $matcher->find( $value ) as $ref ) {
					if ( $ref['allowed'] ) {
						$refs[] = $ref['keys'];
						foreach ( $ref['keys'] as $key ) {
							$keys[] = $key;
						}
					}
				}
				if ( $refs ) {
					$found[] = array( $i, $column, $context, $refs );
				}
			}
		}
		$map->prefetch( $keys );

		$usages = array();
		foreach ( $found as $cell ) {
			list( $i, $column, $context, $refs ) = $cell;
			$loc = DB_Scanner::location( $spec, $rows[ $i ], $column );
			foreach ( self::resolve_refs( $map, $refs ) as $file_id => $hit ) {
				if ( self::is_self( $loc, $hit['attachment_id'] ) ) {
					continue;
				}
				$usages[]       = array_merge(
					$loc,
					array(
						'scan_id'       => $scan_id,
						'attachment_id' => $hit['attachment_id'],
						'file_id'       => $file_id,
						'via'           => 'url',
						'rule'          => $hit['variant'] ? 'url_variant' : 'url',
						'context'       => $context,
						'count'         => $hit['count'],
					)
				);
				$state['refs'] += $hit['count'];
			}
		}
		Usage_Store::insert_usages( $usages );
		return count( $rows ) < $batch;
	}

	/**
	 * Context of a scanned row, or null when the row is never a use (the attachment's own
	 * records, the plugin's own data).
	 *
	 * @param array    $spec    Table spec.
	 * @param array    $row     Row.
	 * @param array    $parents Post ID => context (postmeta).
	 * @param string[] $themes  Active theme slugs.
	 */
	private static function row_context( array $spec, array $row, array $parents, array $themes ): ?string {
		switch ( $spec['base'] ) {
			case 'posts':
				return Usage_Rules::post_context( (string) ( $row['post_type'] ?? '' ), (string) ( $row['post_status'] ?? '' ) );
			case 'postmeta':
				$key = (string) ( $row['meta_key'] ?? '' );
				if ( in_array( $key, DB_Scanner::SKIP_META, true ) || 0 === strpos( $key, '_wpmig' ) ) {
					return null;
				}
				if ( Usage_Rules::is_derived_meta( $key ) ) {
					return 'derived';
				}
				return $parents[ (int) ( $row['post_id'] ?? 0 ) ] ?? 'trash';
			case 'comments':
				return Usage_Rules::comment_context( (string) ( $row['comment_approved'] ?? '1' ) );
			case 'options':
				$name = (string) ( $row['option_name'] ?? '' );
				if ( 0 === strpos( $name, 'wpmig_' ) || 0 === strpos( $name, '_transient_wpmig' ) || 0 === strpos( $name, '_transient_timeout_' ) || 0 === strpos( $name, '_site_transient_timeout_' ) ) {
					return null;
				}
				return Usage_Rules::option_context( $name, $themes );
		}
		return in_array( $spec['base'], Usage_Rules::DERIVED_TABLES, true ) ? 'derived' : Usage_Rules::LIVE;
	}

	/**
	 * Resolves the references of one cell, aggregated per file.
	 *
	 * @param Usage_Map $map  Map.
	 * @param array     $refs Lists of candidate keys, one list per reference.
	 * @return array<int,array{attachment_id:int,variant:bool,count:int}> File ID => hit.
	 */
	private static function resolve_refs( Usage_Map $map, array $refs ): array {
		$out = array();
		foreach ( $refs as $keys ) {
			foreach ( $keys as $key ) {
				$hits = $map->resolve( (string) $key );
				if ( ! $hits ) {
					continue;
				}
				foreach ( $hits as $hit ) {
					$id = (int) $hit['file_id'];
					if ( ! isset( $out[ $id ] ) ) {
						$out[ $id ] = array(
							'attachment_id' => (int) $hit['attachment_id'],
							'variant'       => (bool) $hit['variant'],
							'count'         => 0,
						);
					}
					++$out[ $id ]['count'];
				}
				break;
			}
		}
		return $out;
	}

	/**
	 * Whether a location is the attachment itself (its own post or meta).
	 *
	 * @param array $loc Location.
	 * @param int   $aid Attachment.
	 */
	private static function is_self( array $loc, int $aid ): bool {
		return $aid > 0 && 'post' === ( $loc['object_type'] ?? '' ) && (int) ( $loc['object_id'] ?? 0 ) === $aid;
	}

	/**
	 * Context of each post (missing posts count as trash: their meta is left over).
	 *
	 * @param array $ids Post IDs.
	 * @return array<int,string>
	 */
	private static function post_contexts( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT ID, post_type, post_status FROM {$wpdb->posts} WHERE ID IN (" . Repository::placeholders( $chunk, '%d' ) . ')', $chunk ),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$out[ (int) $row['ID'] ] = Usage_Rules::post_context( (string) $row['post_type'], (string) $row['post_status'] );
			}
		}
		return $out;
	}

	/**
	 * Active theme slugs (child and parent).
	 */
	private static function active_themes(): array {
		return array_values( array_unique( array( (string) get_stylesheet(), (string) get_template() ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Step 3: attachment IDs in the database
	 * ------------------------------------------------------------------- */

	/**
	 * ID rules, filterable with `wpmig_usage_id_rules`.
	 */
	public static function id_rules(): array {
		/**
		 * Filters the rules that find attachment IDs in meta and option values.
		 *
		 * @param array $rules See Usage_Rules::default_rules().
		 */
		$rules = apply_filters( 'wpmig_usage_id_rules', Usage_Rules::default_rules() );
		$out   = array();
		foreach ( (array) $rules as $rule ) {
			if ( ! is_array( $rule ) || ! isset( $rule['table'], $rule['key'], $rule['format'], $rule['rule'] ) ) {
				continue;
			}
			$key = (string) $rule['key'];
			if ( '' === $key || '*' === $key || ! in_array( $rule['table'], array( 'postmeta', 'termmeta', 'usermeta', 'options' ), true ) || ! in_array( $rule['format'], array( 'int', 'csv', 'serialized', 'media_objects', 'content' ), true ) ) {
				continue;
			}
			$out[] = array(
				'table'  => (string) $rule['table'],
				'key'    => $key,
				'format' => (string) $rule['format'],
				'keys'   => array_values( array_map( 'strval', (array) ( $rule['keys'] ?? array() ) ) ),
				'rule'   => sanitize_key( (string) $rule['rule'] ),
			);
		}
		return $out;
	}

	/**
	 * Meta and option tables that the ID rules read (only tables of this site, not excluded).
	 *
	 * @return array<string,array{table:string,pk:string,owner:string,key:string,value:string}>
	 */
	private static function meta_tables(): array {
		global $wpdb;
		$tables   = array(
			'postmeta' => array( 'table' => $wpdb->postmeta, 'pk' => 'meta_id', 'owner' => 'post_id', 'key' => 'meta_key', 'value' => 'meta_value' ),
			'termmeta' => array( 'table' => $wpdb->termmeta, 'pk' => 'meta_id', 'owner' => 'term_id', 'key' => 'meta_key', 'value' => 'meta_value' ),
			'usermeta' => array( 'table' => $wpdb->usermeta, 'pk' => 'umeta_id', 'owner' => 'user_id', 'key' => 'meta_key', 'value' => 'meta_value' ),
			'options'  => array( 'table' => $wpdb->options, 'pk' => 'option_id', 'owner' => '', 'key' => 'option_name', 'value' => 'option_value' ),
		);
		$excluded = (array) Settings::get( 'excluded_tables' );
		foreach ( $tables as $base => $spec ) {
			if ( ! is_string( $spec['table'] ) || '' === $spec['table'] || 0 !== strpos( $spec['table'], $wpdb->prefix ) || in_array( $spec['table'], $excluded, true ) ) {
				unset( $tables[ $base ] );
			}
		}
		return $tables;
	}

	/**
	 * Finds attachment IDs.
	 *
	 * @param int   $scan_id  Scan.
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool Done.
	 */
	public static function db_ids( int $scan_id, array &$state, float $deadline ): bool {
		if ( ! isset( $state['tasks'] ) ) {
			$tasks = array();
			foreach ( self::id_rules() as $rule ) {
				$tasks[] = array(
					'kind' => 'rule',
					'rule' => $rule,
				);
			}
			$tasks[] = array( 'kind' => 'content' );
			if ( self::acf_present() ) {
				foreach ( array_keys( self::meta_tables() ) as $base ) {
					$tasks[] = array(
						'kind' => 'acf',
						'base' => $base,
					);
				}
			}
			$state = array(
				'tasks' => $tasks,
				'ti'    => 0,
				'last'  => 0,
				'refs'  => 0,
			);
		}
		$themes = self::active_themes();
		while ( $state['ti'] < count( $state['tasks'] ) ) {
			if ( Runner::out_of_budget( $deadline ) ) {
				return false;
			}
			$task = $state['tasks'][ $state['ti'] ];
			switch ( $task['kind'] ) {
				case 'rule':
					$finished = self::rule_batch( $scan_id, $task['rule'], $state, $themes );
					break;
				case 'content':
					$finished = self::content_batch( $scan_id, $state );
					break;
				case 'acf':
					$finished = self::acf_batch( $scan_id, (string) $task['base'], $state, $themes );
					break;
				default:
					$finished = true;
			}
			if ( $finished ) {
				++$state['ti'];
				$state['last'] = 0;
			}
		}
		Logger::info(
			'usage_ids_done',
			/* translators: %d: references. */
			sprintf( __( 'Database IDs: %d references to images by ID (featured images, blocks, galleries, logos, widgets, custom fields).', 'webp-migrator' ), (int) $state['refs'] ),
			array(),
			$scan_id
		);
		return true;
	}

	/**
	 * One batch of a meta/option rule.
	 *
	 * @param int      $scan_id Scan.
	 * @param array    $rule    Rule.
	 * @param array    $state   State.
	 * @param string[] $themes  Active themes.
	 * @return bool Finished.
	 */
	private static function rule_batch( int $scan_id, array $rule, array &$state, array $themes ): bool {
		global $wpdb;
		$tables = self::meta_tables();
		if ( ! isset( $tables[ $rule['table'] ] ) ) {
			return true;
		}
		$mt     = $tables[ $rule['table'] ];
		$cols   = array_values( array_filter( array( $mt['pk'], $mt['owner'], $mt['key'], $mt['value'] ) ) );
		$select = implode( ', ', array_fill( 0, count( $cols ), '%i' ) );
		$prefix = '*' === substr( $rule['key'], -1 );
		$args   = array_merge( $cols, array( $mt['table'], $mt['key'], $prefix ? $wpdb->esc_like( substr( $rule['key'], 0, -1 ) ) . '%' : $rule['key'], $mt['pk'], (int) $state['last'], $mt['pk'], self::ID_BATCH ) );
		$sql    = "SELECT {$select} FROM %i WHERE %i " . ( $prefix ? 'LIKE' : '=' ) . ' %s AND %i > %d ORDER BY %i ASC LIMIT %d';
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers via %i.
		if ( ! is_array( $rows ) || ! $rows ) {
			return true;
		}
		$items = array();
		foreach ( $rows as $row ) {
			$state['last'] = (int) $row[ $mt['pk'] ];
			$hits          = Usage_Rules::apply( $rule, (string) $row[ $mt['value'] ] );
			if ( $hits ) {
				$items[] = array( $row, $mt['value'], $hits );
			}
		}
		self::store_id_hits( $scan_id, $rule['table'], $mt, $items, $state, $themes );
		return count( $rows ) < self::ID_BATCH;
	}

	/**
	 * One batch of post content with ID patterns.
	 *
	 * @param int   $scan_id Scan.
	 * @param array $state   State.
	 * @return bool Finished.
	 */
	private static function content_batch( int $scan_id, array &$state ): bool {
		global $wpdb;
		$excluded = (array) Settings::get( 'excluded_tables' );
		if ( in_array( $wpdb->posts, $excluded, true ) ) {
			return true;
		}
		$likes = array();
		$args  = array( $wpdb->posts, (int) $state['last'] );
		foreach ( self::CONTENT_TOKENS as $token ) {
			$likes[] = 'post_content LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $token ) . '%';
		}
		$args[] = self::ID_BATCH;
		$sql    = 'SELECT ID, post_type, post_status, post_content FROM %i WHERE ID > %d AND (' . implode( ' OR ', $likes ) . ') ORDER BY ID ASC LIMIT %d';
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from constants and placeholders.
		if ( ! is_array( $rows ) || ! $rows ) {
			return true;
		}
		$revisions = (bool) Settings::get( 'include_revisions' );
		$resolver  = array( __CLASS__, 'acf_type' );
		$items     = array();
		foreach ( $rows as $row ) {
			$state['last'] = (int) $row['ID'];
			$context       = Usage_Rules::post_context( (string) $row['post_type'], (string) $row['post_status'] );
			if ( 'revision' === $context && ! $revisions ) {
				continue;
			}
			$hits = Usage_Rules::content_ids( (string) $row['post_content'], $resolver );
			if ( $hits ) {
				$items[] = array( $row, $context, $hits );
			}
		}
		$spec   = array(
			'table' => $wpdb->posts,
			'base'  => 'posts',
			'pk'    => 'ID',
		);
		$ids    = array();
		foreach ( $items as $item ) {
			foreach ( $item[2] as $hit ) {
				$ids[] = $hit['id'];
			}
		}
		$known  = Usage_Store::known_attachments( $scan_id, $ids );
		$usages = array();
		foreach ( $items as $item ) {
			list( $row, $context, $hits ) = $item;
			$loc = DB_Scanner::location( $spec, $row, 'post_content' );
			foreach ( self::count_hits( $hits ) as $key => $n ) {
				list( $aid, $rule ) = explode( '|', $key, 2 );
				$aid = (int) $aid;
				if ( ! isset( $known[ $aid ] ) || self::is_self( $loc, $aid ) ) {
					continue;
				}
				$usages[]       = array_merge(
					$loc,
					array(
						'scan_id'       => $scan_id,
						'attachment_id' => $aid,
						'via'           => 'id',
						'rule'          => $rule,
						'context'       => $context,
						'count'         => $n,
					)
				);
				$state['refs'] += $n;
			}
		}
		Usage_Store::insert_usages( $usages );
		return count( $rows ) < self::ID_BATCH;
	}

	/**
	 * One batch of ACF values: rows whose "_name" sibling points to an image, gallery or file field.
	 *
	 * @param int      $scan_id Scan.
	 * @param string   $base    postmeta|termmeta|usermeta|options.
	 * @param array    $state   State.
	 * @param string[] $themes  Active themes.
	 * @return bool Finished.
	 */
	private static function acf_batch( int $scan_id, string $base, array &$state, array $themes ): bool {
		global $wpdb;
		$tables = self::meta_tables();
		if ( ! isset( $tables[ $base ] ) ) {
			return true;
		}
		$mt   = $tables[ $base ];
		$cols = array_values( array_filter( array( $mt['pk'], $mt['owner'], $mt['key'], $mt['value'] ) ) );
		$sel  = implode( ', ', array_fill( 0, count( $cols ), 'm.%i' ) );
		$args = array_merge( $cols, array( $mt['value'], $mt['table'], $mt['table'] ) );
		$on   = 'r.%i = CONCAT(\'_\', m.%i)';
		if ( '' !== $mt['owner'] ) {
			$on     = 'r.%i = m.%i AND ' . $on;
			$args[] = $mt['owner'];
			$args[] = $mt['owner'];
		}
		$args = array_merge( $args, array( $mt['key'], $mt['key'], $mt['pk'], (int) $state['last'], $mt['value'], $wpdb->esc_like( 'field_' ) . '%', $mt['pk'], self::ID_BATCH ) );
		$sql  = "SELECT {$sel}, r.%i AS wpmig_field FROM %i m INNER JOIN %i r ON {$on} WHERE m.%i > %d AND r.%i LIKE %s ORDER BY m.%i ASC LIMIT %d";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers via %i.
		if ( ! is_array( $rows ) || ! $rows ) {
			return true;
		}
		$items = array();
		foreach ( $rows as $row ) {
			$state['last'] = (int) $row[ $mt['pk'] ];
			if ( ! Usage_Rules::is_acf_media_type( self::acf_type( (string) $row['wpmig_field'] ) ) ) {
				continue;
			}
			$hits = array();
			foreach ( Usage_Rules::acf_value_ids( (string) $row[ $mt['value'] ] ) as $id ) {
				$hits[] = array(
					'id'   => $id,
					'rule' => 'acf',
				);
			}
			if ( $hits ) {
				$items[] = array( $row, $mt['value'], $hits );
			}
		}
		self::store_id_hits( $scan_id, $base, $mt, $items, $state, $themes );
		return count( $rows ) < self::ID_BATCH;
	}

	/**
	 * Stores ID hits found in meta or option rows.
	 *
	 * @param int      $scan_id Scan.
	 * @param string   $base    Table base.
	 * @param array    $mt      Meta table spec.
	 * @param array    $items   [row, value column, hits].
	 * @param array    $state   State.
	 * @param string[] $themes  Active themes.
	 */
	private static function store_id_hits( int $scan_id, string $base, array $mt, array $items, array &$state, array $themes ): void {
		if ( ! $items ) {
			return;
		}
		$ids = array();
		foreach ( $items as $item ) {
			foreach ( $item[2] as $hit ) {
				$ids[] = $hit['id'];
			}
		}
		$known   = Usage_Store::known_attachments( $scan_id, $ids );
		$parents = 'postmeta' === $base ? self::post_contexts( array_map( static function ( $item ) { return $item[0]['post_id'] ?? 0; }, $items ) ) : array();
		$spec    = array(
			'table' => $mt['table'],
			'base'  => $base,
			'pk'    => $mt['pk'],
		);
		$revs    = (bool) Settings::get( 'include_revisions' );
		$usages  = array();
		foreach ( $items as $item ) {
			list( $row, $column, $hits ) = $item;
			if ( 'postmeta' === $base ) {
				$key     = (string) ( $row['meta_key'] ?? '' );
				$context = Usage_Rules::is_derived_meta( $key ) ? 'derived' : ( $parents[ (int) ( $row['post_id'] ?? 0 ) ] ?? 'trash' );
			} elseif ( 'options' === $base ) {
				$context = Usage_Rules::option_context( (string) ( $row['option_name'] ?? '' ), $themes );
			} else {
				$context = Usage_Rules::LIVE;
			}
			if ( 'revision' === $context && ! $revs ) {
				continue;
			}
			$loc = DB_Scanner::location( $spec, $row, $column );
			foreach ( self::count_hits( $hits ) as $key => $n ) {
				list( $aid, $rule ) = explode( '|', $key, 2 );
				$aid = (int) $aid;
				if ( ! isset( $known[ $aid ] ) || self::is_self( $loc, $aid ) ) {
					continue;
				}
				$usages[]       = array_merge(
					$loc,
					array(
						'scan_id'       => $scan_id,
						'attachment_id' => $aid,
						'via'           => 'id',
						'rule'          => $rule,
						'context'       => $context,
						'count'         => $n,
					)
				);
				$state['refs'] += $n;
			}
		}
		Usage_Store::insert_usages( $usages );
	}

	/**
	 * Counts hits per "attachment|rule".
	 *
	 * @param array $hits Hits.
	 * @return array<string,int>
	 */
	private static function count_hits( array $hits ): array {
		$out = array();
		foreach ( $hits as $hit ) {
			$key         = (int) $hit['id'] . '|' . (string) $hit['rule'];
			$out[ $key ] = ( $out[ $key ] ?? 0 ) + 1;
		}
		return $out;
	}

	/**
	 * Whether ACF field definitions may exist.
	 */
	private static function acf_present(): bool {
		global $wpdb;
		if ( function_exists( 'acf_get_field' ) ) {
			return true;
		}
		return (bool) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'acf-field' LIMIT 1" );
	}

	/**
	 * ACF field type of a field key ('' if unknown): from the stored field definitions,
	 * or from ACF itself for fields defined in PHP or JSON.
	 *
	 * @param string $key Field key.
	 */
	public static function acf_type( string $key ): string {
		global $wpdb;
		if ( null === self::$acf_types ) {
			self::$acf_types = array();
			$rows            = $wpdb->get_results( "SELECT post_name, post_content FROM {$wpdb->posts} WHERE post_type = 'acf-field'", ARRAY_A );
			foreach ( (array) $rows as $row ) {
				self::$acf_types[ (string) $row['post_name'] ] = Usage_Rules::acf_field_type( (string) $row['post_content'] );
			}
		}
		if ( ! array_key_exists( $key, self::$acf_types ) ) {
			$type = '';
			if ( function_exists( 'acf_get_field' ) && preg_match( '/^field_[A-Za-z0-9_]+$/', $key ) ) {
				$field = acf_get_field( $key );
				$type  = is_array( $field ) && isset( $field['type'] ) ? (string) $field['type'] : '';
			}
			self::$acf_types[ $key ] = $type;
		}
		return self::$acf_types[ $key ];
	}

	/* ---------------------------------------------------------------------
	 * Step 4: theme, plugin and CSS files
	 * ------------------------------------------------------------------- */

	/**
	 * Scans theme and plugin files (if enabled) and CSS files in uploads.
	 *
	 * @param int   $scan_id  Scan.
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @param array $css      CSS files in uploads (relative paths) from the inventory.
	 * @return bool Done.
	 */
	public static function code( int $scan_id, array &$state, float $deadline, array $css ): bool {
		if ( ! isset( $state['roots'] ) ) {
			$roots = array();
			if ( Settings::get( 'scan_code_files' ) ) {
				$active = self::active_code_labels();
				foreach ( File_Scanner::code_roots() as $root ) {
					$root['context'] = isset( $active[ $root['label'] ] ) ? Usage_Rules::LIVE : 'inactive';
					$roots[]         = $root;
				}
			}
			$state = array(
				'roots'   => $roots,
				'ri'      => 0,
				'offset'  => 0,
				'css'     => array_values( array_map( 'strval', $css ) ),
				'ci'      => 0,
				'scanned' => 0,
				'hits'    => 0,
			);
		}
		$matcher = new Url_Matcher( 'usage' );
		$map     = new Usage_Map( $scan_id );
		while ( $state['ri'] < count( $state['roots'] ) ) {
			$root  = $state['roots'][ $state['ri'] ];
			$files = File_Scanner::files_of( (string) $root['abs'] );
			$total = count( $files );
			while ( $state['offset'] < $total ) {
				if ( Runner::out_of_budget( $deadline ) ) {
					return false;
				}
				$file = $files[ $state['offset'] ];
				++$state['offset'];
				++$state['scanned'];
				$label = (string) $root['label'];
				if ( is_dir( (string) $root['abs'] ) ) {
					$label .= substr( $file, strlen( (string) $root['abs'] ) );
				}
				$state['hits'] += self::code_file( $scan_id, $matcher, $map, $file, 'file', $label, (string) $root['context'] );
			}
			++$state['ri'];
			$state['offset'] = 0;
		}
		while ( $state['ci'] < count( $state['css'] ) ) {
			if ( Runner::out_of_budget( $deadline ) ) {
				return false;
			}
			$rel = $state['css'][ $state['ci'] ];
			++$state['ci'];
			$abs = Path_Guard::readable( 'uploads', $rel );
			if ( is_wp_error( $abs ) ) {
				continue;
			}
			++$state['scanned'];
			$state['hits'] += self::code_file( $scan_id, $matcher, $map, $abs, 'upload', $rel, 'derived' );
		}
		Logger::info(
			'usage_code_done',
			/* translators: 1: references, 2: files. */
			sprintf( __( 'Files: %1$d references to images in %2$d theme, plugin and CSS files scanned.', 'webp-migrator' ), (int) $state['hits'], (int) $state['scanned'] ),
			array(),
			$scan_id
		);
		return true;
	}

	/**
	 * Labels of active code roots (as File_Scanner::code_roots() names them).
	 *
	 * @return array<string,bool>
	 */
	private static function active_code_labels(): array {
		$labels = array( 'mu-plugins' => true );
		foreach ( self::active_themes() as $slug ) {
			$labels[ 'themes/' . $slug ] = true;
		}
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $plugins as $plugin ) {
			$plugin = (string) $plugin;
			$slash  = strpos( $plugin, '/' );
			$labels[ 'plugins/' . ( false === $slash ? $plugin : substr( $plugin, 0, $slash ) ) ] = true;
		}
		return $labels;
	}

	/**
	 * Scans one file and stores its references.
	 *
	 * @param int         $scan_id     Scan.
	 * @param Url_Matcher $matcher     Matcher.
	 * @param Usage_Map   $map         Map.
	 * @param string      $abs         Absolute path (server-side only).
	 * @param string      $object_type file|upload.
	 * @param string      $label       Displayed location (relative).
	 * @param string      $context     Context.
	 * @return int References stored.
	 */
	private static function code_file( int $scan_id, Url_Matcher $matcher, Usage_Map $map, string $abs, string $object_type, string $label, string $context ): int {
		if ( ! is_file( $abs ) || filesize( $abs ) > File_Scanner::MAX_FILE_BYTES ) {
			return 0;
		}
		$content = @file_get_contents( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_string( $content ) || ! $matcher->might_contain( $content ) ) {
			return 0;
		}
		$refs  = array();
		$lines = array();
		$keys  = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $content ) as $n => $line ) {
			if ( ! $matcher->might_contain( $line ) ) {
				continue;
			}
			foreach ( $matcher->find( $line ) as $ref ) {
				if ( ! $ref['allowed'] ) {
					continue;
				}
				$refs[] = array(
					'keys' => $ref['keys'],
					'line' => $n + 1,
				);
				foreach ( $ref['keys'] as $key ) {
					$keys[] = $key;
				}
			}
		}
		if ( ! $refs ) {
			return 0;
		}
		$map->prefetch( $keys );
		$per = array();
		foreach ( $refs as $ref ) {
			foreach ( self::resolve_refs( $map, array( $ref['keys'] ) ) as $file_id => $hit ) {
				if ( ! isset( $per[ $file_id ] ) ) {
					$per[ $file_id ] = $hit + array( 'lines' => array() );
					$per[ $file_id ]['count'] = 0;
				}
				$per[ $file_id ]['count'] += $hit['count'];
				$per[ $file_id ]['lines'][ $ref['line'] ] = true;
			}
		}
		$usages = array();
		$total  = 0;
		foreach ( $per as $file_id => $hit ) {
			$lines = array_keys( $hit['lines'] );
			$usages[] = array(
				'scan_id'       => $scan_id,
				'attachment_id' => $hit['attachment_id'],
				'file_id'       => $file_id,
				'via'           => 'url',
				'rule'          => $hit['variant'] ? 'url_variant' : 'url',
				'context'       => $context,
				'object_type'   => $object_type,
				'object_ref'    => $label,
				/* translators: %s: comma-separated line numbers. */
				'detail'        => sprintf( __( 'Lines: %s', 'webp-migrator' ), implode( ', ', array_slice( $lines, 0, 10 ) ) . ( count( $lines ) > 10 ? '…' : '' ) ),
				'count'         => $hit['count'],
			);
			$total   += $hit['count'];
		}
		Usage_Store::insert_usages( $usages );
		return $total;
	}

	/* ---------------------------------------------------------------------
	 * Step 5: summary
	 * ------------------------------------------------------------------- */

	/**
	 * Computes used / weak / unused per attachment and per stray file, then publishes the scan.
	 *
	 * @param int   $scan_id   Scan.
	 * @param array $state     State.
	 * @param array $run_state Whole run state (for counts of earlier steps).
	 * @return bool Done.
	 */
	public static function summarize( int $scan_id, array &$state, array $run_state ): bool {
		global $wpdb;
		$files = Usage_Store::files_table();
		$usage = Usage_Store::usage_table();

		// Attachments: any use of any of their files or of their ID.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i f INNER JOIN ( SELECT attachment_id, COUNT(DISTINCT table_name, pk_value, column_name, object_ref) AS n, MAX(context = 'live') AS live FROM %i WHERE scan_id = %d AND attachment_id > 0 GROUP BY attachment_id ) u ON u.attachment_id = f.attachment_id
				SET f.status = IF(u.live = 1, 'used', 'weak'), f.ref_count = u.n WHERE f.scan_id = %d AND f.attachment_id > 0",
				$files,
				$usage,
				$scan_id,
				$scan_id
			)
		);
		// Files that belong to no attachment: uses of that file only.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i f INNER JOIN ( SELECT file_id, COUNT(DISTINCT table_name, pk_value, column_name, object_ref) AS n, MAX(context = 'live') AS live FROM %i WHERE scan_id = %d AND attachment_id = 0 AND file_id > 0 GROUP BY file_id ) u ON u.file_id = f.id
				SET f.status = IF(u.live = 1, 'used', 'weak'), f.ref_count = u.n WHERE f.scan_id = %d AND f.attachment_id = 0",
				$files,
				$usage,
				$scan_id,
				$scan_id
			)
		);
		// Sizes of whole attachments (all their files on disk).
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i f INNER JOIN ( SELECT attachment_id, SUM(bytes) AS b, SUM(on_disk) AS n FROM %i WHERE scan_id = %d AND attachment_id > 0 GROUP BY attachment_id ) g ON g.attachment_id = f.attachment_id
				SET f.group_bytes = g.b, f.group_files = g.n WHERE f.scan_id = %d AND f.is_primary = 1 AND f.attachment_id > 0',
				$files,
				$files,
				$scan_id,
				$scan_id
			)
		);
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET group_bytes = bytes, group_files = 1 WHERE scan_id = %d AND attachment_id = 0', $files, $scan_id ) );

		$counts  = Usage_Store::counts( $scan_id );
		$missing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE scan_id = %d AND attachment_id > 0 AND on_disk = 0', $files, $scan_id ) );
		$inv     = (array) ( $run_state['inventory'] ?? array() );
		Usage_Store::complete(
			$scan_id,
			array(
				'finished_at' => Repository::now(),
				'counts'      => $counts,
				'missing'     => $missing,
				'skipped'     => (int) ( $inv['skipped'] ?? 0 ),
				'css_capped'  => count( (array) ( $inv['css'] ?? array() ) ) >= self::CSS_CAP,
				'no_pk'       => array_values( (array) ( $run_state['db_urls']['no_pk'] ?? array() ) ),
				'code'        => (bool) Settings::get( 'scan_code_files' ),
				'revisions'   => (bool) Settings::get( 'include_revisions' ),
			)
		);
		$state = array( 'done' => 1 );
		$n     = static function ( string $group, string $status ) use ( $counts ): int {
			return (int) ( $counts[ $group ][ $status ]['n'] ?? 0 );
		};
		Logger::info(
			'usage_done',
			sprintf(
				/* translators: 1: used, 2: weak, 3: unused images, 4: unused files outside the Media Library. */
				__( 'Media usage scan finished: %1$d images used, %2$d used only in drafts, trash, revisions, inactive themes or caches, %3$d unused; %4$d image files not in the Media Library are unused.', 'webp-migrator' ),
				$n( 'library', 'used' ),
				$n( 'library', 'weak' ),
				$n( 'library', 'unused' ),
				$n( 'stray', 'unused' )
			),
			array(),
			$scan_id
		);
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Progress
	 * ------------------------------------------------------------------- */

	/**
	 * Progress of a step.
	 *
	 * @param string $step  Step.
	 * @param array  $state Step state.
	 * @return array{done:int,total:int}
	 */
	public static function progress( string $step, array $state ): array {
		switch ( $step ) {
			case 'inventory':
				// Folders are only counted once the attachments are done.
				$attachments = (int) ( $state['total'] ?? 0 );
				if ( 'attachments' === ( $state['phase'] ?? '' ) ) {
					return array(
						'done'  => (int) $state['done'],
						'total' => $attachments + 1,
					);
				}
				return array(
					'done'  => $attachments + ( 'done' === ( $state['phase'] ?? '' ) ? (int) ( $state['dirs_total'] ?? 0 ) : (int) ( $state['di'] ?? 0 ) ),
					'total' => $attachments + (int) ( $state['dirs_total'] ?? 0 ),
				);
			case 'db_urls':
				return DB_Scanner::progress( $state );
			case 'db_ids':
				return array(
					'done'  => (int) ( $state['ti'] ?? 0 ),
					'total' => isset( $state['tasks'] ) ? count( $state['tasks'] ) : 0,
				);
			case 'code':
				return array(
					'done'  => (int) ( $state['ri'] ?? 0 ) + (int) ( $state['ci'] ?? 0 ),
					'total' => isset( $state['roots'] ) ? count( $state['roots'] ) + count( (array) $state['css'] ) : 0,
				);
			case 'summarize':
				return array(
					'done'  => isset( $state['done'] ) ? 1 : 0,
					'total' => 1,
				);
		}
		return array(
			'done'  => 0,
			'total' => 0,
		);
	}
}
