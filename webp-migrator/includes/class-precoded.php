<?php
/**
 * WebP files encoded on another computer (tools/wpmig_local_encode.py).
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Stores uploaded WebP bytes in the protected trash folder until a run uses them.
 * Each file is bound to the SHA-1 of the original it was made from: if the
 * original changes, the stored WebP is ignored and the server encodes as usual.
 *
 * Layout: <trash>/precoded/<md5(original rel)>-<sha1(original bytes)>.webp
 */
final class Precoded {

	/** Folder inside the trash root. */
	const DIR = 'precoded';

	/** Largest accepted WebP (bytes). */
	const MAX_BYTES = 64 * MB_IN_BYTES;

	/**
	 * Stores a WebP for an original. Replaces older ones for the same original.
	 *
	 * @param string $rel   Original, uploads-relative.
	 * @param string $sha1  SHA-1 of the original's bytes (already verified by the caller).
	 * @param string $bytes WebP bytes (already validated by the caller).
	 * @return true|WP_Error
	 */
	public static function store( string $rel, string $sha1, string $bytes ) {
		$root = Path_Guard::ensure_trash_root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$dir = Path_Guard::ensure_dir( 'trash', self::DIR );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		self::forget( $rel );
		$abs = Path_Guard::resolve( 'trash', self::name( $rel, $sha1 ) );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		$written = file_put_contents( $abs, $bytes, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( strlen( $bytes ) !== $written ) {
			wp_delete_file( $abs );
			return new WP_Error( 'wpmig_write', __( 'Could not store the uploaded WebP file.', 'webp-migrator' ) );
		}
		return true;
	}

	/**
	 * Stored WebP bytes for an original whose content is unchanged, or null.
	 *
	 * @param string $rel Original, uploads-relative.
	 * @param string $abs Original absolute path (from Path_Guard).
	 */
	public static function take( string $rel, string $abs ): ?string {
		if ( ! self::has( $rel ) ) {
			return null;
		}
		$sha1 = sha1_file( $abs );
		if ( false === $sha1 ) {
			return null;
		}
		$path = Path_Guard::readable( 'trash', self::name( $rel, $sha1 ) );
		if ( is_wp_error( $path ) ) {
			return null;
		}
		$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_string( $bytes ) || 'image/webp' !== Image_Inspector::mime_from_bytes( substr( $bytes, 0, 64 ) ) ) {
			return null;
		}
		return $bytes;
	}

	/**
	 * Whether any stored WebP exists for an original (content not checked).
	 *
	 * @param string $rel Original, uploads-relative.
	 */
	public static function has( string $rel ): bool {
		return (bool) self::existing( $rel );
	}

	/**
	 * Deletes the stored WebP files of an original.
	 *
	 * @param string $rel Original, uploads-relative.
	 */
	public static function forget( string $rel ): void {
		foreach ( self::existing( $rel ) as $path ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Deletes every stored WebP. Returns how many were deleted.
	 */
	public static function clear(): int {
		$base = self::base();
		if ( '' === $base ) {
			return 0;
		}
		$count = 0;
		foreach ( (array) glob( $base . '/*.webp' ) as $path ) {
			if ( is_file( $path ) && ! is_link( $path ) ) {
				wp_delete_file( $path );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Number of stored WebP files.
	 */
	public static function count(): int {
		$base = self::base();
		return '' === $base ? 0 : count( (array) glob( $base . '/*.webp' ) );
	}

	/**
	 * Trash-relative name.
	 *
	 * @param string $rel  Original.
	 * @param string $sha1 SHA-1 of the original.
	 */
	private static function name( string $rel, string $sha1 ): string {
		return self::DIR . '/' . md5( $rel ) . '-' . strtolower( $sha1 ) . '.webp';
	}

	/**
	 * Absolute folder, '' if it does not exist.
	 */
	private static function base(): string {
		$abs = Path_Guard::resolve( 'trash', self::DIR );
		return ( ! is_wp_error( $abs ) && is_dir( $abs ) && ! is_link( $abs ) ) ? $abs : '';
	}

	/**
	 * Stored files of an original.
	 *
	 * @param string $rel Original.
	 * @return string[]
	 */
	private static function existing( string $rel ): array {
		$base = self::base();
		if ( '' === $base ) {
			return array();
		}
		$out = array();
		foreach ( (array) glob( $base . '/' . md5( $rel ) . '-*.webp' ) as $path ) {
			if ( is_file( $path ) && ! is_link( $path ) && preg_match( '/^[a-f0-9]{32}-[a-f0-9]{40}\.webp$/', wp_basename( $path ) ) ) {
				$out[] = $path;
			}
		}
		return $out;
	}
}
