<?php
/**
 * Chooses WebP file names.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * photo-300x200.jpg becomes photo-300x200.webp. If that name is taken (on disk,
 * case-insensitively, or claimed earlier in this run), photo-300x200-jpg.webp,
 * then photo-300x200-jpg-2.webp and so on. Only the part after the stem changes,
 * and the new part is plain ASCII.
 */
final class File_Namer {

	/**
	 * Lower-cased directory listings, keyed by directory.
	 *
	 * @var array<string,array<string,bool>>
	 */
	private static $listings = array();

	/**
	 * Lower-cased names claimed in this request, keyed by directory.
	 *
	 * @var array<string,array<string,bool>>
	 */
	private static $claimed = array();

	/**
	 * Splits a relative path into directory, stem and extension.
	 *
	 * @param string $rel Relative path.
	 * @return array{0:string,1:string,2:string}
	 */
	public static function split( string $rel ): array {
		$dir  = Path_Guard::dir_of( $rel );
		$name = wp_basename( $rel );
		$dot  = strrpos( $name, '.' );
		if ( false === $dot ) {
			return array( $dir, $name, '' );
		}
		return array( $dir, substr( $name, 0, $dot ), substr( $name, $dot + 1 ) );
	}

	/**
	 * Picks the WebP name for an original.
	 *
	 * @param string $old_rel Original relative path.
	 * @return string|WP_Error New relative path.
	 */
	public static function target( string $old_rel ) {
		list( $dir, $stem, $ext ) = self::split( $old_rel );
		if ( '' === $stem || '' === $ext ) {
			return new WP_Error( 'wpmig_name', __( 'The file has no extension.', 'webp-migrator' ) );
		}
		$ext_l = strtolower( $ext );
		$sep   = '-' === substr( $stem, -1 ) ? '' : '-';
		$names = array( $stem . '.webp', $stem . $sep . $ext_l . '.webp' );
		for ( $i = 2; $i <= 99; $i++ ) {
			$names[] = $stem . $sep . $ext_l . '-' . $i . '.webp';
		}
		foreach ( $names as $name ) {
			if ( ! self::is_taken( $dir, $name ) ) {
				self::claim( $dir, $name );
				return Path_Guard::join( $dir, $name );
			}
		}
		return new WP_Error( 'wpmig_name', __( 'Could not find a free WebP file name.', 'webp-migrator' ) );
	}

	/**
	 * Whether a name is taken.
	 *
	 * @param string $dir  Directory.
	 * @param string $name Basename.
	 */
	private static function is_taken( string $dir, string $name ): bool {
		$key = strtolower( $name );
		if ( isset( self::$claimed[ $dir ][ $key ] ) ) {
			return true;
		}
		if ( ! isset( self::$listings[ $dir ] ) ) {
			$list                   = Path_Guard::list_dir( 'uploads', $dir );
			self::$listings[ $dir ] = array();
			if ( is_array( $list ) ) {
				foreach ( $list as $entry ) {
					self::$listings[ $dir ][ strtolower( $entry ) ] = true;
				}
			}
		}
		if ( isset( self::$listings[ $dir ][ $key ] ) ) {
			return true;
		}
		// Re-check the disk in case the listing is stale.
		return Path_Guard::exists( 'uploads', Path_Guard::join( $dir, $name ) );
	}

	/**
	 * Claims a name for the rest of this request.
	 *
	 * @param string $dir  Directory.
	 * @param string $name Basename.
	 */
	private static function claim( string $dir, string $name ): void {
		self::$claimed[ $dir ][ strtolower( $name ) ] = true;
	}

	/**
	 * Releases a claim (after a failed conversion).
	 *
	 * @param string $rel Relative path.
	 */
	public static function release( string $rel ): void {
		$dir = Path_Guard::dir_of( $rel );
		unset( self::$claimed[ $dir ][ strtolower( wp_basename( $rel ) ) ] );
		unset( self::$listings[ $dir ] );
	}

	/**
	 * Stem of a relative path (path without the final extension).
	 *
	 * @param string $rel Relative path.
	 */
	public static function stem_of( string $rel ): string {
		$dot   = strrpos( $rel, '.' );
		$slash = strrpos( $rel, '/' );
		if ( false === $dot || ( false !== $slash && $dot < $slash ) ) {
			return $rel;
		}
		return substr( $rel, 0, $dot );
	}
}
