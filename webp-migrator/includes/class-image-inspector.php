<?php
/**
 * Reads image facts from file headers without decoding pixels.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Image inspector.
 */
final class Image_Inspector {

	const WEBP_MAX = 16383;

	/**
	 * Real MIME type from the file content (magic bytes), '' if unknown.
	 *
	 * @param string $abs Absolute path (obtained from Path_Guard).
	 */
	public static function detect_mime( string $abs ): string {
		$fh = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return '';
		}
		$head = (string) fread( $fh, 64 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return self::mime_from_bytes( $head );
	}

	/**
	 * MIME type from leading bytes.
	 *
	 * @param string $head First bytes.
	 */
	public static function mime_from_bytes( string $head ): string {
		if ( strlen( $head ) < 12 ) {
			return '';
		}
		if ( "\xFF\xD8\xFF" === substr( $head, 0, 3 ) ) {
			return 'image/jpeg';
		}
		if ( "\x89PNG\r\n\x1A\n" === substr( $head, 0, 8 ) ) {
			return 'image/png';
		}
		if ( 'GIF87a' === substr( $head, 0, 6 ) || 'GIF89a' === substr( $head, 0, 6 ) ) {
			return 'image/gif';
		}
		if ( 'RIFF' === substr( $head, 0, 4 ) && 'WEBP' === substr( $head, 8, 4 ) ) {
			return 'image/webp';
		}
		if ( 'ftyp' === substr( $head, 4, 4 ) && in_array( substr( $head, 8, 4 ), array( 'avif', 'avis' ), true ) ) {
			return 'image/avif';
		}
		if ( "\x00\x00\x01\x00" === substr( $head, 0, 4 ) ) {
			return 'image/x-icon';
		}
		$trim = ltrim( $head );
		if ( 0 === stripos( $trim, '<svg' ) || 0 === stripos( $trim, '<?xml' ) ) {
			return 'image/svg+xml';
		}
		return '';
	}

	/**
	 * Dimensions and channel info from the header.
	 *
	 * @param string $abs  Absolute path.
	 * @param string $mime Known real MIME.
	 * @return array{width:int,height:int,channels:int}|null
	 */
	public static function dimensions( string $abs, string $mime ): ?array {
		if ( 'image/webp' === $mime ) {
			return self::webp_dimensions( $abs );
		}
		$info = @getimagesize( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) ) {
			return null;
		}
		return array(
			'width'    => (int) $info[0],
			'height'   => (int) $info[1],
			'channels' => isset( $info['channels'] ) ? (int) $info['channels'] : 0,
		);
	}

	/**
	 * WebP canvas size parsed from the RIFF header (VP8, VP8L, VP8X).
	 *
	 * @param string $abs Absolute path.
	 */
	public static function webp_dimensions( string $abs ): ?array {
		$fh = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return null;
		}
		$head = (string) fread( $fh, 40 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return self::webp_dimensions_from_bytes( $head );
	}

	/**
	 * WebP canvas size from header bytes.
	 *
	 * @param string $head Header bytes (at least 30).
	 */
	public static function webp_dimensions_from_bytes( string $head ): ?array {
		if ( strlen( $head ) < 30 || 'RIFF' !== substr( $head, 0, 4 ) || 'WEBP' !== substr( $head, 8, 4 ) ) {
			return null;
		}
		$chunk = substr( $head, 12, 4 );
		$b     = array_values( unpack( 'C*', $head ) );
		if ( 'VP8 ' === $chunk ) {
			// Frame tag (3 bytes) + start code 9D 01 2A at offset 23.
			if ( 0x9D !== $b[23] || 0x01 !== $b[24] || 0x2A !== $b[25] ) {
				return null;
			}
			$w = ( $b[26] | ( $b[27] << 8 ) ) & 0x3FFF;
			$h = ( $b[28] | ( $b[29] << 8 ) ) & 0x3FFF;
		} elseif ( 'VP8L' === $chunk ) {
			if ( 0x2F !== $b[20] ) {
				return null;
			}
			$bits = $b[21] | ( $b[22] << 8 ) | ( $b[23] << 16 ) | ( $b[24] << 24 );
			$w    = ( $bits & 0x3FFF ) + 1;
			$h    = ( ( $bits >> 14 ) & 0x3FFF ) + 1;
		} elseif ( 'VP8X' === $chunk ) {
			$w = ( $b[24] | ( $b[25] << 8 ) | ( $b[26] << 16 ) ) + 1;
			$h = ( $b[27] | ( $b[28] << 8 ) | ( $b[29] << 16 ) ) + 1;
		} else {
			return null;
		}
		return array(
			'width'    => (int) $w,
			'height'   => (int) $h,
			'channels' => 0,
		);
	}

	/**
	 * Whether a GIF has more than one frame. Reads in chunks; never decodes.
	 *
	 * @param string $abs Absolute path.
	 */
	public static function is_animated_gif( string $abs ): bool {
		$fh = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return false;
		}
		$frames = 0;
		$carry  = '';
		while ( ! feof( $fh ) && $frames < 2 ) {
			$chunk = $carry . (string) fread( $fh, 1024 * 128 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			// Graphic control extension followed by an image descriptor or another extension.
			// The pattern is 10 bytes long, so a 9-byte carry can never hold a whole match twice.
			$frames += preg_match_all( '#\x00\x21\xF9\x04.{4}\x00(?:\x2C|\x21)#s', $chunk );
			$carry   = substr( $chunk, -9 );
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $frames > 1;
	}

	/**
	 * Full pre-conversion inspection.
	 *
	 * @param string $abs         Absolute path.
	 * @param string $engine      Engine name (imagick|gd).
	 * @param int    $max_mpx     Megapixel limit.
	 * @return array{ok:bool,reason:string,mime:string,width:int,height:int}
	 */
	public static function inspect( string $abs, string $engine, int $max_mpx ): array {
		$result = array(
			'ok'     => false,
			'reason' => '',
			'mime'   => '',
			'width'  => 0,
			'height' => 0,
		);
		$mime   = self::detect_mime( $abs );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/gif' ), true ) ) {
			$result['reason'] = 'image/webp' === $mime ? 'already_webp' : 'unsupported_content';
			return $result;
		}
		$result['mime'] = $mime;
		$dims           = self::dimensions( $abs, $mime );
		if ( ! $dims ) {
			$result['reason'] = 'unreadable';
			return $result;
		}
		$result['width']  = $dims['width'];
		$result['height'] = $dims['height'];
		if ( $dims['width'] > self::WEBP_MAX || $dims['height'] > self::WEBP_MAX ) {
			$result['reason'] = 'too_large_dimensions';
			return $result;
		}
		if ( ( $dims['width'] * $dims['height'] ) > ( $max_mpx * 1000000 ) ) {
			$result['reason'] = 'too_many_megapixels';
			return $result;
		}
		if ( 'image/gif' === $mime && self::is_animated_gif( $abs ) ) {
			$result['reason'] = 'animated_gif';
			return $result;
		}
		if ( 'image/jpeg' === $mime && 4 === $dims['channels'] && 'gd' === $engine ) {
			$result['reason'] = 'cmyk_gd';
			return $result;
		}
		$result['ok'] = true;
		return $result;
	}
}
