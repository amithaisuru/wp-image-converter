<?php
/**
 * WebP encoding with Imagick (preferred) or GD.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Encodes a JPEG/PNG/GIF into WebP bytes. Never writes files itself:
 * the caller stores the bytes through Path_Guard.
 */
final class Webp_Encoder {

	/**
	 * Engine name.
	 *
	 * @var string
	 */
	private $engine;

	/**
	 * Whether Imagick limits were applied.
	 *
	 * @var bool
	 */
	private static $limits_set = false;

	/**
	 * Whether the ImageMagick temp path was set up.
	 *
	 * @var bool
	 */
	private static $temp_set = false;

	/** ImageMagick temp folder, relative to the trash root. */
	const TEMP_DIR = 'imagick-tmp';

	/**
	 * Constructor.
	 *
	 * @param string $engine imagick|gd.
	 */
	private function __construct( string $engine ) {
		$this->engine = $engine;
	}

	/**
	 * Engine name.
	 */
	public function name(): string {
		return $this->engine;
	}

	/**
	 * Whether Imagick can write WebP.
	 */
	public static function imagick_available(): bool {
		if ( ! extension_loaded( 'imagick' ) || ! class_exists( '\Imagick' ) ) {
			return false;
		}
		try {
			$formats = \Imagick::queryFormats( 'WEBP' );
		} catch ( \Throwable $e ) {
			return false;
		}
		return in_array( 'WEBP', (array) $formats, true );
	}

	/**
	 * Whether GD can write WebP.
	 */
	public static function gd_available(): bool {
		if ( ! function_exists( 'imagewebp' ) || ! function_exists( 'gd_info' ) ) {
			return false;
		}
		$info = gd_info();
		return ! empty( $info['WebP Support'] );
	}

	/**
	 * Engine that would be used for a preference ('' if none).
	 *
	 * @param string $preference auto|imagick|gd.
	 */
	public static function resolve_engine( string $preference ): string {
		$imagick = self::imagick_available();
		$gd      = self::gd_available();
		if ( 'gd' === $preference ) {
			return $gd ? 'gd' : ( $imagick ? 'imagick' : '' );
		}
		return $imagick ? 'imagick' : ( $gd ? 'gd' : '' );
	}

	/**
	 * Creates an encoder.
	 *
	 * @param string $preference auto|imagick|gd.
	 * @return Webp_Encoder|WP_Error
	 */
	public static function create( string $preference ) {
		$engine = self::resolve_engine( $preference );
		if ( '' === $engine ) {
			return new WP_Error( 'wpmig_no_engine', __( 'No WebP-capable image engine is available.', 'webp-migrator' ) );
		}
		return new self( $engine );
	}

	/**
	 * Encodes a file.
	 *
	 * @param string $src_abs  Source absolute path (from Path_Guard).
	 * @param string $src_mime Real source MIME.
	 * @param array  $opts     quality (int), lossless (bool), max_megapixels (int).
	 * @return string|WP_Error WebP bytes.
	 */
	public function encode( string $src_abs, string $src_mime, array $opts ) {
		try {
			if ( 'gd' === $this->engine ) {
				$blob = $this->encode_gd( $src_abs, $src_mime, $opts );
				// GD decodes the whole file or fails; an unverifiable result (null) is accepted.
				if ( is_wp_error( $blob ) || false !== Pixel_Check::matches( $src_abs, $src_mime, $blob ) ) {
					return $blob;
				}
				return new WP_Error( 'wpmig_mismatch', __( 'The converted image does not look like the original (the image engine stopped part-way). It was not used.', 'webp-migrator' ) );
			}

			$blob = $this->encode_imagick( $src_abs, $src_mime, $opts );
			if ( is_wp_error( $blob ) ) {
				return $blob;
			}
			$match = Pixel_Check::matches( $src_abs, $src_mime, $blob );
			if ( true === $match ) {
				return $blob;
			}
			// ImageMagick can stop decoding part-way without an error (its pixel cache could
			// not be written), so its output is only used once it has been verified.
			if ( self::gd_available() ) {
				Logger::warning(
					false === $match ? 'imagick_mismatch' : 'imagick_unverified',
					false === $match
						? __( 'Imagick produced a damaged image (is the server temp disk full?); GD was used for this file.', 'webp-migrator' )
						: __( 'The Imagick result could not be verified; GD was used for this file.', 'webp-migrator' )
				);
				$blob = $this->encode_gd( $src_abs, $src_mime, $opts );
				if ( is_wp_error( $blob ) || false !== Pixel_Check::matches( $src_abs, $src_mime, $blob ) ) {
					return $blob;
				}
				return new WP_Error( 'wpmig_mismatch', __( 'The converted image does not look like the original (the image engine stopped part-way). It was not used.', 'webp-migrator' ) );
			}
			if ( false === $match ) {
				return new WP_Error( 'wpmig_mismatch', __( 'The converted image does not look like the original (the image engine stopped part-way). It was not used.', 'webp-migrator' ) );
			}
			return new WP_Error( 'wpmig_unverified', __( 'The converted image could not be compared with the original (not enough memory to decode it), so it was not used. Raise the PHP memory limit and retry.', 'webp-migrator' ) );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'wpmig_encode', Logger::strip_paths( $e->getMessage() ) );
		}
	}

	/**
	 * Sets ImageMagick resource limits once per request.
	 *
	 * @param int $max_megapixels Megapixel limit.
	 */
	private static function set_limits( int $max_megapixels ): void {
		self::use_private_temp_dir();
		if ( self::$limits_set || ! method_exists( '\Imagick', 'setResourceLimit' ) ) {
			return;
		}
		self::$limits_set = true;
		$limits           = array(
			'RESOURCETYPE_MEMORY' => 256 * MB_IN_BYTES,
			'RESOURCETYPE_MAP'    => 512 * MB_IN_BYTES,
			'RESOURCETYPE_DISK'   => 1024 * MB_IN_BYTES,
			'RESOURCETYPE_AREA'   => $max_megapixels * 1000000,
			'RESOURCETYPE_WIDTH'  => Image_Inspector::WEBP_MAX,
			'RESOURCETYPE_HEIGHT' => Image_Inspector::WEBP_MAX,
			'RESOURCETYPE_THREAD' => 1,
			'RESOURCETYPE_TIME'   => 120,
		);
		foreach ( $limits as $name => $value ) {
			if ( defined( '\Imagick::' . $name ) ) {
				try {
					\Imagick::setResourceLimit( constant( '\Imagick::' . $name ), (int) $value );
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
		}
	}

	/**
	 * Points ImageMagick's temp files (its pixel cache for large images) at a folder
	 * inside the protected trash root, once per request. The system temp folder is
	 * often small or quota-limited on shared hosts; when it fills up ImageMagick
	 * silently stops decoding part-way and the WebP gets a garbage bottom section.
	 * A temp path the host set via MAGICK_TEMPORARY_PATH is respected.
	 */
	public static function use_private_temp_dir(): void {
		if ( self::$temp_set ) {
			return;
		}
		self::$temp_set = true;
		if ( ! method_exists( '\Imagick', 'setRegistry' ) || '' !== (string) getenv( 'MAGICK_TEMPORARY_PATH' ) ) {
			return;
		}
		if ( is_wp_error( Path_Guard::ensure_trash_root() ) || is_wp_error( Path_Guard::ensure_dir( 'trash', self::TEMP_DIR ) ) ) {
			return;
		}
		$dir = Path_Guard::resolve( 'trash', self::TEMP_DIR );
		if ( is_wp_error( $dir ) || ! wp_is_writable( $dir ) ) {
			return;
		}
		try {
			\Imagick::setRegistry( 'temporary-path', $dir );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Imagick path: keeps ICC profiles, converts CMYK to sRGB.
	 *
	 * @param string $src  Source path.
	 * @param string $mime MIME.
	 * @param array  $opts Options.
	 * @return string|WP_Error
	 */
	private function encode_imagick( string $src, string $mime, array $opts ) {
		self::set_limits( (int) $opts['max_megapixels'] );
		$formats = array(
			'image/jpeg' => 'JPEG',
			'image/png'  => 'PNG',
			'image/gif'  => 'GIF',
		);
		if ( ! isset( $formats[ $mime ] ) ) {
			return new WP_Error( 'wpmig_mime', __( 'Unsupported source type.', 'webp-migrator' ) );
		}
		$fh = fopen( $src, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return new WP_Error( 'wpmig_read', __( 'Could not read the source image.', 'webp-migrator' ) );
		}
		$im = new \Imagick();
		try {
			// Force the decoder that matches the verified content; read from a handle so the
			// file name is never interpreted by ImageMagick.
			$im->setFormat( $formats[ $mime ] );
			$im->readImageFile( $fh );
		} finally {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( $im->getNumberImages() > 1 ) {
			$im->setIteratorIndex( 0 );
		}
		if ( \Imagick::COLORSPACE_CMYK === $im->getImageColorspace() ) {
			$im->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
			$profiles = $im->getImageProfiles( 'icc', false );
			if ( ! empty( $profiles ) ) {
				$im->removeImageProfile( 'icc' );
			}
		}
		$lossless = ! empty( $opts['lossless'] ) && 'image/jpeg' !== $mime;
		$im->setImageFormat( 'WEBP' );
		// setFormat() above also sets the wand's output format, which getImageBlob()
		// prefers over the image format; without this the blob would be the source type.
		$im->setFormat( 'WEBP' );
		$im->setOption( 'webp:method', '4' );
		$im->setOption( 'webp:alpha-quality', '100' );
		if ( $lossless ) {
			$im->setOption( 'webp:lossless', 'true' );
			$im->setImageCompressionQuality( 100 );
		} else {
			$im->setOption( 'webp:lossless', 'false' );
			$im->setImageCompressionQuality( (int) $opts['quality'] );
		}
		$blob = $im->getImageBlob();
		$im->clear();
		$im->destroy();
		if ( ! is_string( $blob ) || '' === $blob ) {
			return new WP_Error( 'wpmig_encode', __( 'The encoder returned no data.', 'webp-migrator' ) );
		}
		if ( 'image/webp' !== Image_Inspector::mime_from_bytes( substr( $blob, 0, 64 ) ) && self::gd_available() ) {
			// Defensive: some ImageMagick builds still ignore the requested format. Use GD instead.
			Logger::warning( 'imagick_fallback', __( 'Imagick did not produce WebP output; GD was used for this file.', 'webp-migrator' ) );
			return $this->encode_gd( $src, $mime, $opts );
		}
		return $blob;
	}

	/**
	 * GD path: keeps transparency. Color profiles are not preserved.
	 *
	 * @param string $src  Source path.
	 * @param string $mime MIME.
	 * @param array  $opts Options.
	 * @return string|WP_Error
	 */
	private function encode_gd( string $src, string $mime, array $opts ) {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		// Running out of memory in GD is a fatal error, not a catchable one.
		$size = @getimagesize( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( is_array( $size ) && ! Pixel_Check::gd_fits( (int) $size[0], (int) $size[1] ) ) {
			return new WP_Error( 'wpmig_memory', __( 'Not enough PHP memory to convert this image with GD. Raise the PHP memory limit and retry.', 'webp-migrator' ) );
		}
		switch ( $mime ) {
			case 'image/jpeg':
				$img = @imagecreatefromjpeg( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				break;
			case 'image/png':
				$img = @imagecreatefrompng( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				break;
			case 'image/gif':
				$img = @imagecreatefromgif( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				break;
			default:
				$img = false;
		}
		if ( ! $img ) {
			return new WP_Error( 'wpmig_decode', __( 'GD could not decode the image.', 'webp-migrator' ) );
		}
		if ( ! imageistruecolor( $img ) ) {
			imagepalettetotruecolor( $img );
		}
		imagealphablending( $img, false );
		imagesavealpha( $img, true );

		$lossless = ! empty( $opts['lossless'] ) && 'image/jpeg' !== $mime;
		if ( $lossless ) {
			$quality = defined( 'IMG_WEBP_LOSSLESS' ) ? IMG_WEBP_LOSSLESS : 100;
		} else {
			$quality = (int) $opts['quality'];
		}
		ob_start();
		$ok   = imagewebp( $img, null, $quality );
		$blob = ob_get_clean();
		imagedestroy( $img );
		if ( ! $ok || ! is_string( $blob ) || '' === $blob ) {
			return new WP_Error( 'wpmig_encode', __( 'GD could not encode WebP.', 'webp-migrator' ) );
		}
		return $blob;
	}
}
