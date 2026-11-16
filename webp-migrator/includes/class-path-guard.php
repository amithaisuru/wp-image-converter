<?php
/**
 * The single gate for every file-system operation.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Builds paths only from the uploads or trash base plus a stored relative path.
 * Rejects "..", null bytes, stream wrappers, backslashes and symlinks, and checks
 * with realpath() that the result stays inside the allowed folder.
 * Only .webp and temp files may be created. Only plugin-created WebP files,
 * trashed files and temp files may be deleted.
 */
final class Path_Guard {

	const TRASH_OPTION = 'wpmig_trash_dir';
	const TEMP_PATTERN = '/^\.[^\/]+\.wpmig-[a-z0-9]{12}\.tmp$/';

	/**
	 * Cached uploads base.
	 *
	 * @var string|null
	 */
	private static $uploads_base = null;

	/**
	 * Clears cached bases (after switch_to_blog()).
	 */
	public static function reset(): void {
		self::$uploads_base = null;
	}

	/**
	 * Real, normalized uploads base without trailing slash ('' if unavailable).
	 */
	public static function uploads_base(): string {
		if ( null === self::$uploads_base ) {
			$up                 = wp_upload_dir( null, false );
			$base               = isset( $up['basedir'] ) ? (string) $up['basedir'] : '';
			$real               = '' !== $base ? realpath( $base ) : false;
			self::$uploads_base = $real ? rtrim( wp_normalize_path( $real ), '/' ) : '';
		}
		return self::$uploads_base;
	}

	/**
	 * Trash folder name inside uploads.
	 */
	public static function trash_dirname(): string {
		$name = (string) get_option( self::TRASH_OPTION, '' );
		return preg_match( '/^wpmig-trash-[a-z0-9]{16}$/', $name ) ? $name : '';
	}

	/**
	 * Absolute trash base ('' if unavailable). Server-side only; never displayed.
	 */
	public static function trash_base(): string {
		$uploads = self::uploads_base();
		$name    = self::trash_dirname();
		return ( '' !== $uploads && '' !== $name ) ? $uploads . '/' . $name : '';
	}

	/**
	 * Validates a stored relative path.
	 *
	 * @param string $rel Relative path.
	 */
	public static function validate_rel( string $rel ): bool {
		if ( '' === $rel || strlen( $rel ) > 1100 ) {
			return false;
		}
		if ( false !== strpos( $rel, "\0" ) || false !== strpos( $rel, '\\' ) || false !== strpos( $rel, ':' ) ) {
			return false;
		}
		if ( '/' === $rel[0] ) {
			return false;
		}
		foreach ( explode( '/', $rel ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Resolves a relative path inside a root.
	 *
	 * @param string $root uploads|trash.
	 * @param string $rel  Relative path.
	 * @return string|WP_Error Absolute path.
	 */
	public static function resolve( string $root, string $rel ) {
		$base = ( 'trash' === $root ) ? self::trash_base() : self::uploads_base();
		if ( '' === $base ) {
			return new WP_Error( 'wpmig_no_base', __( 'The storage folder is not available.', 'webp-migrator' ) );
		}
		if ( ! self::validate_rel( $rel ) ) {
			return new WP_Error( 'wpmig_bad_path', __( 'Rejected an invalid file path.', 'webp-migrator' ) );
		}
		if ( 'uploads' === $root ) {
			$first = explode( '/', $rel, 2 )[0];
			$trash = self::trash_dirname();
			if ( '' !== $trash && 0 === strcasecmp( $first, $trash ) ) {
				return new WP_Error( 'wpmig_bad_path', __( 'Rejected a path inside the trash folder.', 'webp-migrator' ) );
			}
		}
		if ( is_link( $base ) ) {
			return new WP_Error( 'wpmig_symlink', __( 'Rejected a symbolic link.', 'webp-migrator' ) );
		}
		$path = $base;
		foreach ( explode( '/', $rel ) as $segment ) {
			$path .= '/' . $segment;
			if ( is_link( $path ) ) {
				return new WP_Error( 'wpmig_symlink', __( 'Rejected a symbolic link.', 'webp-migrator' ) );
			}
			if ( ! file_exists( $path ) ) {
				break;
			}
		}
		$abs   = $base . '/' . $rel;
		$check = $abs;
		while ( ! file_exists( $check ) && $check !== $base ) {
			$parent = dirname( $check );
			if ( $parent === $check ) {
				break;
			}
			$check = $parent;
		}
		$real = realpath( $check );
		if ( false === $real ) {
			return new WP_Error( 'wpmig_bad_path', __( 'Could not resolve a file path.', 'webp-migrator' ) );
		}
		$real = rtrim( wp_normalize_path( $real ), '/' );
		if ( $real !== $base && 0 !== strpos( $real . '/', $base . '/' ) ) {
			return new WP_Error( 'wpmig_outside', __( 'Rejected a path outside the allowed folder.', 'webp-migrator' ) );
		}
		return $abs;
	}

	/**
	 * Absolute path of an existing regular file, for reading.
	 *
	 * @param string $root uploads|trash.
	 * @param string $rel  Relative path.
	 * @return string|WP_Error
	 */
	public static function readable( string $root, string $rel ) {
		$abs = self::resolve( $root, $rel );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( ! is_file( $abs ) || ! is_readable( $abs ) ) {
			return new WP_Error( 'wpmig_missing', __( 'File not found.', 'webp-migrator' ) );
		}
		return $abs;
	}

	/**
	 * Whether a file exists.
	 *
	 * @param string $root uploads|trash.
	 * @param string $rel  Relative path.
	 */
	public static function exists( string $root, string $rel ): bool {
		$abs = self::resolve( $root, $rel );
		return ! is_wp_error( $abs ) && file_exists( $abs );
	}

	/**
	 * File size or 0.
	 *
	 * @param string $root uploads|trash.
	 * @param string $rel  Relative path.
	 */
	public static function size( string $root, string $rel ): int {
		$abs = self::resolve( $root, $rel );
		if ( is_wp_error( $abs ) || ! is_file( $abs ) ) {
			return 0;
		}
		clearstatcache( true, $abs );
		return (int) filesize( $abs );
	}

	/**
	 * Converts an absolute path given by WordPress core (uploads) into a validated relative path.
	 *
	 * @param string $abs Absolute path.
	 */
	public static function rel_from_abs_uploads( string $abs ): ?string {
		$base = self::uploads_base();
		if ( '' === $base || '' === $abs || is_link( $abs ) ) {
			return null;
		}
		$real = realpath( $abs );
		if ( false === $real ) {
			return null;
		}
		$real = wp_normalize_path( $real );
		if ( 0 !== strpos( $real, $base . '/' ) ) {
			return null;
		}
		$rel = substr( $real, strlen( $base ) + 1 );
		if ( ! self::validate_rel( $rel ) || is_wp_error( self::resolve( 'uploads', $rel ) ) ) {
			return null;
		}
		return $rel;
	}

	/**
	 * Directory part of a relative path ('' for the root).
	 *
	 * @param string $rel Relative path.
	 */
	public static function dir_of( string $rel ): string {
		$pos = strrpos( $rel, '/' );
		return false === $pos ? '' : substr( $rel, 0, $pos );
	}

	/**
	 * Joins a directory and a basename.
	 *
	 * @param string $dir  Directory ('' = root).
	 * @param string $name Basename.
	 */
	public static function join( string $dir, string $name ): string {
		return '' === $dir ? $name : $dir . '/' . $name;
	}

	/**
	 * Lists a directory (names only).
	 *
	 * @param string $root    uploads|trash.
	 * @param string $dir_rel Directory ('' = root).
	 * @return array|WP_Error
	 */
	public static function list_dir( string $root, string $dir_rel ) {
		if ( '' === $dir_rel ) {
			$abs = ( 'trash' === $root ) ? self::trash_base() : self::uploads_base();
		} else {
			$abs = self::resolve( $root, $dir_rel );
		}
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( '' === $abs || ! is_dir( $abs ) ) {
			return array();
		}
		$names = scandir( $abs );
		if ( false === $names ) {
			return new WP_Error( 'wpmig_unreadable', __( 'Could not read a folder.', 'webp-migrator' ) );
		}
		return array_values( array_diff( $names, array( '.', '..' ) ) );
	}

	/**
	 * Creates a directory inside a root.
	 *
	 * @param string $root    uploads|trash.
	 * @param string $dir_rel Directory.
	 * @return true|WP_Error
	 */
	public static function ensure_dir( string $root, string $dir_rel ) {
		if ( '' === $dir_rel ) {
			return true;
		}
		$abs = self::resolve( $root, $dir_rel );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( ! is_dir( $abs ) && ! wp_mkdir_p( $abs ) ) {
			return new WP_Error( 'wpmig_mkdir', __( 'Could not create a folder.', 'webp-migrator' ) );
		}
		$check = self::resolve( $root, $dir_rel );
		return is_wp_error( $check ) ? $check : true;
	}

	/* ---------------------------------------------------------------------
	 * Temp and WebP files
	 * ------------------------------------------------------------------- */

	/**
	 * Whether a basename is a plugin temp file.
	 *
	 * @param string $name Basename.
	 */
	public static function is_temp_name( string $name ): bool {
		return (bool) preg_match( self::TEMP_PATTERN, $name );
	}

	/**
	 * Relative temp path next to a final WebP path.
	 *
	 * @param string $final_rel Final relative path.
	 * @param string $token     12-char lowercase alphanumeric token.
	 * @return string|WP_Error
	 */
	public static function temp_rel( string $final_rel, string $token ) {
		if ( ! preg_match( '/^[a-z0-9]{12}$/', $token ) || ! self::validate_rel( $final_rel ) ) {
			return new WP_Error( 'wpmig_bad_path', __( 'Rejected an invalid temp path.', 'webp-migrator' ) );
		}
		$name = wp_basename( $final_rel );
		$dot  = strrpos( $name, '.' );
		$stem = false === $dot ? $name : substr( $name, 0, $dot );
		return self::join( self::dir_of( $final_rel ), '.' . $stem . '.wpmig-' . $token . '.tmp' );
	}

	/**
	 * Writes a temp file.
	 *
	 * @param string $temp_rel Temp relative path.
	 * @param string $data     Bytes.
	 * @return true|WP_Error
	 */
	public static function write_temp( string $temp_rel, string $data ) {
		if ( ! self::is_temp_name( wp_basename( $temp_rel ) ) ) {
			return new WP_Error( 'wpmig_bad_path', __( 'Only temp and WebP files may be created.', 'webp-migrator' ) );
		}
		$abs = self::resolve( 'uploads', $temp_rel );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( file_exists( $abs ) ) {
			wp_delete_file( $abs );
		}
		$written = file_put_contents( $abs, $data, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( strlen( $data ) !== $written ) {
			if ( file_exists( $abs ) ) {
				wp_delete_file( $abs );
			}
			return new WP_Error( 'wpmig_write', __( 'Could not write a temp file.', 'webp-migrator' ) );
		}
		return true;
	}

	/**
	 * Absolute path of a temp file for reading/validation.
	 *
	 * @param string $temp_rel Temp relative path.
	 * @return string|WP_Error
	 */
	public static function temp_abs( string $temp_rel ) {
		if ( ! self::is_temp_name( wp_basename( $temp_rel ) ) ) {
			return new WP_Error( 'wpmig_bad_path', __( 'Rejected an invalid temp path.', 'webp-migrator' ) );
		}
		return self::readable( 'uploads', $temp_rel );
	}

	/**
	 * Deletes a temp file.
	 *
	 * @param string $temp_rel Temp relative path.
	 */
	public static function delete_temp( string $temp_rel ): bool {
		if ( ! self::is_temp_name( wp_basename( $temp_rel ) ) ) {
			return false;
		}
		$abs = self::resolve( 'uploads', $temp_rel );
		if ( is_wp_error( $abs ) || ! is_file( $abs ) ) {
			return false;
		}
		wp_delete_file( $abs );
		return ! file_exists( $abs );
	}

	/**
	 * Moves a validated temp file to its final .webp name.
	 *
	 * @param string $temp_rel  Temp relative path.
	 * @param string $final_rel Final relative path.
	 * @return true|WP_Error
	 */
	public static function finalize_temp( string $temp_rel, string $final_rel ) {
		if ( ! self::is_temp_name( wp_basename( $temp_rel ) ) || '.webp' !== substr( $final_rel, -5 ) ) {
			return new WP_Error( 'wpmig_bad_path', __( 'Only temp and WebP files may be created.', 'webp-migrator' ) );
		}
		$src = self::readable( 'uploads', $temp_rel );
		$dst = self::resolve( 'uploads', $final_rel );
		if ( is_wp_error( $src ) ) {
			return $src;
		}
		if ( is_wp_error( $dst ) ) {
			return $dst;
		}
		if ( file_exists( $dst ) ) {
			return new WP_Error( 'wpmig_exists', __( 'The target file already exists.', 'webp-migrator' ) );
		}
		if ( ! @rename( $src, $dst ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			return new WP_Error( 'wpmig_rename', __( 'Could not rename the converted file.', 'webp-migrator' ) );
		}
		$stat = @stat( dirname( $dst ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $stat ) {
			@chmod( $dst, $stat['mode'] & 0000666 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}
		return true;
	}

	/**
	 * Deletes a WebP file created by this plugin.
	 *
	 * @param string $rel Relative path.
	 * @return true|WP_Error
	 */
	public static function delete_created_webp( string $rel ) {
		if ( '.webp' !== strtolower( substr( $rel, -5 ) ) ) {
			return new WP_Error( 'wpmig_forbidden', __( 'Only WebP files created by this plugin may be deleted.', 'webp-migrator' ) );
		}
		if ( ! Repository::is_created_webp( $rel ) ) {
			return new WP_Error( 'wpmig_forbidden', __( 'Only WebP files created by this plugin may be deleted.', 'webp-migrator' ) );
		}
		$abs = self::resolve( 'uploads', $rel );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( ! file_exists( $abs ) ) {
			return true;
		}
		if ( ! is_file( $abs ) ) {
			return new WP_Error( 'wpmig_forbidden', __( 'Not a regular file.', 'webp-migrator' ) );
		}
		wp_delete_file( $abs );
		return file_exists( $abs ) ? new WP_Error( 'wpmig_delete', __( 'Could not delete a file.', 'webp-migrator' ) ) : true;
	}

	/* ---------------------------------------------------------------------
	 * Trash
	 * ------------------------------------------------------------------- */

	/**
	 * Creates the trash root and its protection files.
	 *
	 * @return true|WP_Error
	 */
	public static function ensure_trash_root() {
		$uploads = self::uploads_base();
		$name    = self::trash_dirname();
		if ( '' === $uploads ) {
			return new WP_Error( 'wpmig_no_base', __( 'The uploads folder is not available.', 'webp-migrator' ) );
		}
		if ( '' === $name ) {
			update_option( self::TRASH_OPTION, 'wpmig-trash-' . strtolower( wp_generate_password( 16, false, false ) ), true );
			$name = self::trash_dirname();
			if ( '' === $name ) {
				return new WP_Error( 'wpmig_no_base', __( 'Could not set up the trash folder.', 'webp-migrator' ) );
			}
		}
		$abs = $uploads . '/' . $name;
		if ( is_link( $abs ) ) {
			return new WP_Error( 'wpmig_symlink', __( 'Rejected a symbolic link.', 'webp-migrator' ) );
		}
		if ( ! is_dir( $abs ) && ! wp_mkdir_p( $abs ) ) {
			return new WP_Error( 'wpmig_mkdir', __( 'Could not create the trash folder.', 'webp-migrator' ) );
		}
		$real = realpath( $abs );
		if ( false === $real || rtrim( wp_normalize_path( $real ), '/' ) !== $abs ) {
			return new WP_Error( 'wpmig_outside', __( 'The trash folder resolves outside uploads.', 'webp-migrator' ) );
		}
		foreach ( self::protection_files() as $file => $contents ) {
			$target = $abs . '/' . $file;
			if ( is_link( $target ) ) {
				return new WP_Error( 'wpmig_symlink', __( 'Rejected a symbolic link.', 'webp-migrator' ) );
			}
			if ( ! file_exists( $target ) || file_get_contents( $target ) !== $contents ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( false === file_put_contents( $target, $contents ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					return new WP_Error( 'wpmig_write', __( 'Could not write the trash protection files.', 'webp-migrator' ) );
				}
			}
		}
		return true;
	}

	/**
	 * Fixed protection files for the trash root.
	 */
	public static function protection_files(): array {
		return array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "# WebP Migrator trash: never serve these files.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\nOptions -Indexes\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <security>\n      <authorization>\n        <remove users=\"*\" roles=\"\" verbs=\"\" />\n        <add accessType=\"Deny\" users=\"*\" />\n      </authorization>\n    </security>\n    <directoryBrowse enabled=\"false\" />\n  </system.webServer>\n</configuration>\n",
		);
	}

	/**
	 * Moves an original into the trash.
	 *
	 * @param string $old_rel   Uploads-relative path.
	 * @param string $trash_rel Trash-relative path.
	 * @return true|WP_Error
	 */
	public static function move_to_trash( string $old_rel, string $trash_rel ) {
		$root = self::ensure_trash_root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$src = self::readable( 'uploads', $old_rel );
		if ( is_wp_error( $src ) ) {
			return $src;
		}
		$dir = self::ensure_dir( 'trash', self::dir_of( $trash_rel ) );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$dst = self::resolve( 'trash', $trash_rel );
		if ( is_wp_error( $dst ) ) {
			return $dst;
		}
		if ( file_exists( $dst ) ) {
			return new WP_Error( 'wpmig_exists', __( 'A file with this name is already in the trash.', 'webp-migrator' ) );
		}
		if ( ! @rename( $src, $dst ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			return new WP_Error( 'wpmig_rename', __( 'Could not move a file to the trash.', 'webp-migrator' ) );
		}
		return true;
	}

	/**
	 * Moves a trashed file back to uploads.
	 *
	 * @param string $trash_rel Trash-relative path.
	 * @param string $old_rel   Uploads-relative path.
	 * @return true|WP_Error
	 */
	public static function restore_from_trash( string $trash_rel, string $old_rel ) {
		$src = self::readable( 'trash', $trash_rel );
		if ( is_wp_error( $src ) ) {
			return $src;
		}
		$dir = self::ensure_dir( 'uploads', self::dir_of( $old_rel ) );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$dst = self::resolve( 'uploads', $old_rel );
		if ( is_wp_error( $dst ) ) {
			return $dst;
		}
		if ( file_exists( $dst ) ) {
			return new WP_Error( 'wpmig_exists', __( 'Another file now uses the original name.', 'webp-migrator' ) );
		}
		if ( ! @rename( $src, $dst ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			return new WP_Error( 'wpmig_rename', __( 'Could not restore a file from the trash.', 'webp-migrator' ) );
		}
		self::prune_empty_dirs( 'trash', self::dir_of( $trash_rel ) );
		return true;
	}

	/**
	 * Permanently deletes a trashed file.
	 *
	 * @param string $trash_rel Trash-relative path.
	 * @return true|WP_Error
	 */
	public static function delete_trashed( string $trash_rel ) {
		$abs = self::resolve( 'trash', $trash_rel );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( file_exists( $abs ) ) {
			if ( ! is_file( $abs ) ) {
				return new WP_Error( 'wpmig_forbidden', __( 'Not a regular file.', 'webp-migrator' ) );
			}
			wp_delete_file( $abs );
			if ( file_exists( $abs ) ) {
				return new WP_Error( 'wpmig_delete', __( 'Could not delete a file.', 'webp-migrator' ) );
			}
		}
		self::prune_empty_dirs( 'trash', self::dir_of( $trash_rel ) );
		return true;
	}

	/**
	 * Removes empty directories upwards inside the trash (never the trash root itself).
	 *
	 * @param string $root    Must be 'trash'.
	 * @param string $dir_rel Directory.
	 */
	private static function prune_empty_dirs( string $root, string $dir_rel ): void {
		if ( 'trash' !== $root ) {
			return;
		}
		while ( '' !== $dir_rel ) {
			$abs = self::resolve( 'trash', $dir_rel );
			if ( is_wp_error( $abs ) || ! is_dir( $abs ) ) {
				return;
			}
			$list = scandir( $abs );
			if ( false === $list || count( $list ) > 2 ) {
				return;
			}
			if ( ! @rmdir( $abs ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				return;
			}
			$dir_rel = self::dir_of( $dir_rel );
		}
	}

	/**
	 * Deletes the whole trash folder (uninstall only). Does not follow symlinks.
	 */
	public static function remove_trash_root(): void {
		$base = self::trash_base();
		if ( '' === $base || ! is_dir( $base ) || is_link( $base ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			$path = wp_normalize_path( $item->getPathname() );
			if ( 0 !== strpos( $path, $base . '/' ) ) {
				continue;
			}
			if ( $item->isLink() || $item->isFile() ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			} elseif ( $item->isDir() ) {
				@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}
		@rmdir( $base ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Trash-relative path for an original.
	 *
	 * @param int    $run_id  Run ID.
	 * @param string $old_rel Uploads-relative path.
	 */
	public static function trash_rel_for( int $run_id, string $old_rel ): string {
		return $run_id . '/' . $old_rel;
	}
}
