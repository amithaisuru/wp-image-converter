<?php
/**
 * Checks that a WebP shows the same picture as its source.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Header and dimension checks cannot tell a good WebP from one whose encoder stopped
 * part-way through decoding the source (ImageMagick does this without an error when
 * its pixel cache cannot be written, e.g. a full temp disk; the rest of the picture
 * is then whatever was in memory). This decodes both images into small thumbnails
 * and compares them row by row.
 */
final class Pixel_Check {

	/** Longest side of the comparison thumbnails. */
	const SIZE = 64;

	/** Largest allowed mean difference of one thumbnail row (0..1). */
	const MAX_ROW_ERROR = 0.15;

	/** Largest allowed mean difference of the whole thumbnail (0..1). */
	const MAX_MEAN_ERROR = 0.06;

	/**
	 * Whether the WebP matches the source.
	 *
	 * @param string $src_abs  Source absolute path (from Path_Guard).
	 * @param string $src_mime Real source MIME.
	 * @param string $webp     WebP bytes.
	 * @return bool|null True if it matches, false if it does not, null if it could not be checked.
	 */
	public static function matches( string $src_abs, string $src_mime, string $webp ): ?bool {
		$score = self::score( $src_abs, $src_mime, $webp );
		if ( null === $score ) {
			return null;
		}
		return $score['row'] <= self::MAX_ROW_ERROR && $score['mean'] <= self::MAX_MEAN_ERROR;
	}

	/**
	 * Difference scores.
	 *
	 * @param string $src_abs  Source path.
	 * @param string $src_mime Source MIME.
	 * @param string $webp     WebP bytes.
	 * @return array{row:float,mean:float}|null Worst row and overall mean difference.
	 */
	public static function score( string $src_abs, string $src_mime, string $webp ): ?array {
		$dims = Image_Inspector::webp_dimensions_from_bytes( substr( $webp, 0, 40 ) );
		if ( ! $dims || $dims['width'] < 1 || $dims['height'] < 1 ) {
			return null;
		}
		// Lets GD decode larger images, and keeps ImageMagick's pixel cache off the system temp disk.
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		if ( Webp_Encoder::imagick_available() ) {
			Webp_Encoder::use_private_temp_dir();
		}
		$scale = min( 1, self::SIZE / max( $dims['width'], $dims['height'] ) );
		$tw    = max( 1, (int) round( $dims['width'] * $scale ) );
		$th    = max( 1, (int) round( $dims['height'] * $scale ) );

		$a = self::source_thumb( $src_abs, $src_mime, $dims['width'], $dims['height'], $tw, $th );
		if ( null === $a ) {
			return null;
		}
		$b = self::webp_thumb( $webp, $dims['width'], $dims['height'], $tw, $th );
		if ( null === $b || count( $a ) !== count( $b ) ) {
			return null;
		}

		$worst = 0.0;
		$total = 0.0;
		$per   = $tw * 3;
		for ( $y = 0; $y < $th; $y++ ) {
			$sum = 0;
			for ( $i = $y * $per, $end = $i + $per; $i < $end; $i++ ) {
				$sum += abs( $a[ $i ] - $b[ $i ] );
			}
			$row   = $sum / ( $per * 255 );
			$worst = max( $worst, $row );
			$total += $row;
		}
		return array(
			'row'  => $worst,
			'mean' => $total / $th,
		);
	}

	/**
	 * Thumbnail of the source. JPEGs are decoded by ImageMagick at reduced scale
	 * (small, memory-only pixel cache), otherwise GD is used when it fits in memory.
	 *
	 * @param string $abs  Path.
	 * @param string $mime MIME.
	 * @param int    $w    Width.
	 * @param int    $h    Height.
	 * @param int    $tw   Thumbnail width.
	 * @param int    $th   Thumbnail height.
	 * @return int[]|null RGB bytes.
	 */
	private static function source_thumb( string $abs, string $mime, int $w, int $h, int $tw, int $th ): ?array {
		$gd_types = array(
			'image/jpeg' => IMG_JPG,
			'image/png'  => IMG_PNG,
			'image/gif'  => IMG_GIF,
		);
		$gd_ok    = isset( $gd_types[ $mime ] ) && function_exists( 'imagetypes' ) && ( imagetypes() & $gd_types[ $mime ] ) && self::gd_fits( $w, $h );
		$imagick  = Webp_Encoder::imagick_available();
		if ( $imagick && ( 'image/jpeg' === $mime || ! $gd_ok ) ) {
			$fh = fopen( $abs, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( ! $fh ) {
				return null;
			}
			try {
				return self::imagick_thumb( $fh, $mime, $tw, $th );
			} finally {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
		if ( ! $gd_ok ) {
			return null;
		}
		switch ( $mime ) {
			case 'image/jpeg':
				$img = @imagecreatefromjpeg( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				break;
			case 'image/png':
				$img = @imagecreatefrompng( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				break;
			default:
				$img = @imagecreatefromgif( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		return $img ? self::gd_thumb( $img, $tw, $th ) : null;
	}

	/**
	 * Thumbnail of the WebP, preferring GD (a decoder independent of ImageMagick).
	 *
	 * @param string $webp Bytes.
	 * @param int    $w    Width.
	 * @param int    $h    Height.
	 * @param int    $tw   Thumbnail width.
	 * @param int    $th   Thumbnail height.
	 * @return int[]|null RGB bytes.
	 */
	private static function webp_thumb( string $webp, int $w, int $h, int $tw, int $th ): ?array {
		if ( function_exists( 'imagecreatefromstring' ) && defined( 'IMG_WEBP' ) && ( imagetypes() & IMG_WEBP ) && self::gd_fits( $w, $h ) ) {
			$img = @imagecreatefromstring( $webp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return $img ? self::gd_thumb( $img, $tw, $th ) : null;
		}
		if ( ! Webp_Encoder::imagick_available() ) {
			return null;
		}
		$fh = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return null;
		}
		try {
			fwrite( $fh, $webp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			rewind( $fh );
			return self::imagick_thumb( $fh, 'image/webp', $tw, $th );
		} finally {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * Whether a full GD decode fits in the PHP memory limit.
	 *
	 * @param int $w Width.
	 * @param int $h Height.
	 */
	public static function gd_fits( int $w, int $h ): bool {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return true;
		}
		return memory_get_usage() + ( $w * $h * 5 ) + ( 16 * MB_IN_BYTES ) < $limit;
	}

	/**
	 * Scales a GD image onto white and reads its pixels; frees the image.
	 *
	 * @param \GdImage|resource $img GD image.
	 * @param int               $tw  Width.
	 * @param int               $th  Height.
	 * @return int[]
	 */
	private static function gd_thumb( $img, int $tw, int $th ): array {
		if ( ! imageistruecolor( $img ) ) {
			imagepalettetotruecolor( $img );
		}
		$t = imagecreatetruecolor( $tw, $th );
		imagefill( $t, 0, 0, imagecolorallocate( $t, 255, 255, 255 ) );
		imagealphablending( $t, true );
		imagecopyresampled( $t, $img, 0, 0, 0, 0, $tw, $th, imagesx( $img ), imagesy( $img ) );
		imagedestroy( $img );
		$out = array();
		for ( $y = 0; $y < $th; $y++ ) {
			for ( $x = 0; $x < $tw; $x++ ) {
				$c     = imagecolorat( $t, $x, $y );
				$out[] = ( $c >> 16 ) & 255;
				$out[] = ( $c >> 8 ) & 255;
				$out[] = $c & 255;
			}
		}
		imagedestroy( $t );
		return $out;
	}

	/**
	 * Decodes with ImageMagick, scales onto white and reads the pixels.
	 *
	 * @param resource $fh   Open handle.
	 * @param string   $mime MIME.
	 * @param int      $tw   Width.
	 * @param int      $th   Height.
	 * @return int[]|null
	 */
	private static function imagick_thumb( $fh, string $mime, int $tw, int $th ): ?array {
		$formats = array(
			'image/jpeg' => 'JPEG',
			'image/png'  => 'PNG',
			'image/gif'  => 'GIF',
			'image/webp' => 'WEBP',
		);
		$im      = new \Imagick();
		try {
			$im->setFormat( $formats[ $mime ] );
			if ( 'image/jpeg' === $mime ) {
				// libjpeg decodes at 1/2..1/8 scale: a tiny pixel cache that never goes to disk.
				$im->setOption( 'jpeg:size', ( $tw * 2 ) . 'x' . ( $th * 2 ) );
			}
			$im->readImageFile( $fh );
			if ( $im->getNumberImages() > 1 ) {
				$im->setIteratorIndex( 0 );
			}
			if ( \Imagick::COLORSPACE_CMYK === $im->getImageColorspace() ) {
				$im->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
			}
			$im->resizeImage( $tw, $th, \Imagick::FILTER_TRIANGLE, 1 );
			$im->setImageBackgroundColor( 'white' );
			$flat = $im->mergeImageLayers( \Imagick::LAYERMETHOD_FLATTEN );
			$px   = $flat->exportImagePixels( 0, 0, $tw, $th, 'RGB', \Imagick::PIXEL_CHAR );
			$flat->destroy();
			return is_array( $px ) && count( $px ) === $tw * $th * 3 ? array_map( 'intval', $px ) : null;
		} catch ( \Throwable $e ) {
			return null;
		} finally {
			$im->clear();
			$im->destroy();
		}
	}
}
