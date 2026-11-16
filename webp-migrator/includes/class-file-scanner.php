<?php
/**
 * Report-only scans of theme/plugin files and of orphaned upload files.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Never edits any file.
 */
final class File_Scanner {

	const CODE_EXTENSIONS = array( 'css', 'scss', 'less', 'js', 'mjs', 'php', 'html', 'htm', 'json', 'twig' );
	const MAX_FILE_BYTES  = 3145728;
	const SKIP_DIRS       = array( 'node_modules', '.git', '.svn', 'vendor-bin' );
	const ORPHAN_CAP      = 5000;

	/**
	 * Roots to scan: each theme and plugin folder, plus mu-plugins.
	 * Stored with absolute paths in server-side state only.
	 */
	public static function code_roots(): array {
		$roots = array();
		$own   = wp_normalize_path( untrailingslashit( WPMIG_DIR ) );
		foreach ( (array) search_theme_directories() as $slug => $theme ) {
			$dir = wp_normalize_path( trailingslashit( $theme['theme_root'] ) . $theme['theme_file'] );
			$dir = dirname( $dir );
			if ( is_dir( $dir ) ) {
				$roots[] = array(
					'abs'   => $dir,
					'label' => 'themes/' . $slug,
				);
			}
		}
		$plugin_dir = wp_normalize_path( WP_PLUGIN_DIR );
		$entries    = is_dir( $plugin_dir ) ? scandir( $plugin_dir ) : array();
		foreach ( (array) $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$abs = $plugin_dir . '/' . $entry;
			if ( $abs === $own || is_link( $abs ) ) {
				continue;
			}
			if ( is_dir( $abs ) || ( is_file( $abs ) && '.php' === substr( $entry, -4 ) ) ) {
				$roots[] = array(
					'abs'   => $abs,
					'label' => 'plugins/' . $entry,
				);
			}
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$roots[] = array(
				'abs'   => wp_normalize_path( WPMU_PLUGIN_DIR ),
				'label' => 'mu-plugins',
			);
		}
		return $roots;
	}

	/**
	 * Lists scannable files of a root, in a stable order.
	 *
	 * @param string $abs Root.
	 */
	private static function files_of( string $abs ): array {
		if ( is_file( $abs ) ) {
			return array( $abs );
		}
		$out = array();
		try {
			$dir      = new \RecursiveDirectoryIterator( $abs, \FilesystemIterator::SKIP_DOTS );
			$filter   = new \RecursiveCallbackFilterIterator(
				$dir,
				static function ( $current ) {
					if ( $current->isLink() ) {
						return false;
					}
					if ( $current->isDir() ) {
						return ! in_array( $current->getFilename(), self::SKIP_DIRS, true );
					}
					$ext = strtolower( pathinfo( $current->getFilename(), PATHINFO_EXTENSION ) );
					return in_array( $ext, self::CODE_EXTENSIONS, true ) && $current->getSize() <= self::MAX_FILE_BYTES;
				}
			);
			$iterator = new \RecursiveIteratorIterator( $filter );
			foreach ( $iterator as $file ) {
				$out[] = wp_normalize_path( $file->getPathname() );
			}
		} catch ( \Throwable $e ) {
			return array();
		}
		sort( $out );
		return $out;
	}

	/**
	 * Scans code files for old upload paths. Report only.
	 *
	 * @param int           $run_id   Run.
	 * @param Reference_Map $map      Forward map.
	 * @param array         $state    State (roots, ri, offset, files_scanned, hits).
	 * @param float         $deadline Deadline.
	 * @return bool Done.
	 */
	public static function scan_code( int $run_id, Reference_Map $map, array &$state, float $deadline ): bool {
		if ( ! isset( $state['roots'] ) ) {
			$state = array(
				'roots'   => self::code_roots(),
				'ri'      => 0,
				'offset'  => 0,
				'scanned' => 0,
				'hits'    => 0,
			);
		}
		$matcher = new Url_Matcher( 'forward' );
		while ( $state['ri'] < count( $state['roots'] ) ) {
			$root  = $state['roots'][ $state['ri'] ];
			$files = self::files_of( $root['abs'] );
			$total = count( $files );
			while ( $state['offset'] < $total ) {
				if ( Runner::out_of_budget( $deadline ) ) {
					return false;
				}
				$file = $files[ $state['offset'] ];
				++$state['offset'];
				++$state['scanned'];
				$state['hits'] += self::scan_file( $run_id, $map, $matcher, $root, $file );
			}
			++$state['ri'];
			$state['offset'] = 0;
		}
		return true;
	}

	/**
	 * Scans one file line by line.
	 *
	 * @param int           $run_id  Run.
	 * @param Reference_Map $map     Map.
	 * @param Url_Matcher   $matcher Matcher.
	 * @param array         $root    Root.
	 * @param string        $file    Absolute path.
	 * @return int References found.
	 */
	private static function scan_file( int $run_id, Reference_Map $map, Url_Matcher $matcher, array $root, string $file ): int {
		$content = @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_string( $content ) || ! $matcher->might_contain( $content ) ) {
			return 0;
		}
		$map->prefetch( $matcher->collect_keys( $content ) );
		$lines = array();
		$total = 0;
		$per   = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $content ) as $n => $line ) {
			if ( ! $matcher->might_contain( $line ) ) {
				continue;
			}
			$report = Value_Rewriter::empty_report();
			$matcher->rewrite( $line, $map, $report );
			if ( $report['count'] + $report['blocked'] > 0 ) {
				$total  += $report['count'] + $report['blocked'];
				$lines[] = $n + 1;
				foreach ( $report['attachments'] + $report['blocked_attachments'] as $aid => $c ) {
					$per[ $aid ] = true;
				}
			}
		}
		if ( ! $total ) {
			return 0;
		}
		$label = $root['label'];
		if ( is_dir( $root['abs'] ) ) {
			$label .= substr( $file, strlen( $root['abs'] ) );
		}
		Repository::add_finding(
			$run_id,
			'file_ref',
			array(
				'attachment_id' => 1 === count( $per ) ? (int) key( $per ) : 0,
				'object_type'   => 'file',
				'object_ref'    => $label,
				/* translators: %s: comma-separated line numbers. */
				'detail'        => sprintf( __( 'Lines: %s', 'webp-migrator' ), implode( ', ', array_slice( $lines, 0, 10 ) ) . ( count( $lines ) > 10 ? '…' : '' ) ),
				'count'         => $total,
			)
		);
		return $total;
	}

	/**
	 * Lists upload directories (relative), excluding the trash.
	 */
	public static function upload_dirs(): array {
		$base = Path_Guard::uploads_base();
		if ( '' === $base || ! is_dir( $base ) ) {
			return array();
		}
		$trash = Path_Guard::trash_dirname();
		$dirs  = array( '' );
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveCallbackFilterIterator(
					new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ),
					static function ( $current ) use ( $base, $trash ) {
						if ( $current->isLink() || ! $current->isDir() ) {
							return false;
						}
						$rel = substr( wp_normalize_path( $current->getPathname() ), strlen( $base ) + 1 );
						return '' === $trash || 0 !== strpos( $rel . '/', $trash . '/' );
					}
				),
				\RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $iterator as $dir ) {
				$rel = substr( wp_normalize_path( $dir->getPathname() ), strlen( $base ) + 1 );
				if ( Path_Guard::validate_rel( $rel ) ) {
					$dirs[] = $rel;
				}
				if ( count( $dirs ) > 20000 ) {
					break;
				}
			}
		} catch ( \Throwable $e ) {
			return $dirs;
		}
		return $dirs;
	}

	/**
	 * Reports image files in uploads that belong to no attachment. Report only.
	 *
	 * @param int   $run_id   Run.
	 * @param array $state    State (dirs, di, found).
	 * @param float $deadline Deadline.
	 * @return bool Done.
	 */
	public static function scan_orphans( int $run_id, array &$state, float $deadline ): bool {
		global $wpdb;
		if ( ! isset( $state['dirs'] ) ) {
			$state = array(
				'dirs'  => self::upload_dirs(),
				'di'    => 0,
				'found' => 0,
			);
		}
		while ( $state['di'] < count( $state['dirs'] ) ) {
			if ( Runner::out_of_budget( $deadline ) || $state['found'] >= self::ORPHAN_CAP ) {
				return $state['found'] >= self::ORPHAN_CAP;
			}
			$dir = $state['dirs'][ $state['di'] ];
			++$state['di'];
			$names = Path_Guard::list_dir( 'uploads', $dir );
			if ( ! is_array( $names ) ) {
				continue;
			}
			$images = array();
			foreach ( $names as $name ) {
				if ( preg_match( '/\.(?:jpe?g|png|gif|webp)$/i', $name ) && ! Path_Guard::is_temp_name( $name ) ) {
					$images[] = $name;
				}
			}
			if ( ! $images ) {
				continue;
			}
			if ( '' === $dir ) {
				$rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value NOT LIKE '%/%'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} else {
				$like = $wpdb->esc_like( $dir . '/' );
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s AND meta_value NOT LIKE %s",
						$like . '%',
						$like . '%/%'
					),
					ARRAY_A
				);
			}
			$known = array();
			foreach ( (array) $rows as $row ) {
				$known[ strtolower( wp_basename( (string) $row['meta_value'] ) ) ] = true;
				$meta = wp_get_attachment_metadata( (int) $row['post_id'], true );
				if ( is_array( $meta ) ) {
					if ( ! empty( $meta['original_image'] ) ) {
						$known[ strtolower( (string) $meta['original_image'] ) ] = true;
					}
					foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
						if ( is_array( $size ) && ! empty( $size['file'] ) ) {
							$known[ strtolower( (string) $size['file'] ) ] = true;
						}
					}
				}
				$backups = get_post_meta( (int) $row['post_id'], '_wp_attachment_backup_sizes', true );
				foreach ( is_array( $backups ) ? $backups : array() as $backup ) {
					if ( is_array( $backup ) && ! empty( $backup['file'] ) ) {
						$known[ strtolower( (string) $backup['file'] ) ] = true;
					}
				}
			}
			foreach ( $images as $name ) {
				if ( isset( $known[ strtolower( $name ) ] ) ) {
					continue;
				}
				$rel = Path_Guard::join( $dir, $name );
				Repository::add_finding(
					$run_id,
					'orphan',
					array(
						'object_type' => 'upload',
						'object_ref'  => $rel,
						'detail'      => size_format( Path_Guard::size( 'uploads', $rel ) ),
					)
				);
				++$state['found'];
			}
		}
		return true;
	}
}
