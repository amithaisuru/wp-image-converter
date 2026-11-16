<?php
/** Encodes JPEG/PNG/GIF through the plugin's Imagick path. Run in an image with Imagick+WebP. */
define( 'ABSPATH', __DIR__ . '/' ); define( 'WPMIG_DIR', dirname( __DIR__ ) . '/webp-migrator/' ); define( 'MB_IN_BYTES', 1048576 );
function __( $s ) { return $s; }
class WP_Error { public $m; function __construct( $c, $m = '' ) { $this->m = $m; } function get_error_message() { return $this->m; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
require WPMIG_DIR . 'includes/class-autoloader.php'; \WebPMigrator\Autoloader::register();
use WebPMigrator\Webp_Encoder; use WebPMigrator\Image_Inspector;
$enc = Webp_Encoder::create( 'imagick' ); echo 'engine: ', $enc->name(), "\n";
$fails = 0;
foreach ( array( 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif' ) as $fmt => $mime ) {
	$im = new Imagick(); $im->newImage( 320, 200, 'steelblue' ); $im->setImageFormat( $fmt ); file_put_contents( "/tmp/src.$fmt", $im->getImageBlob() );
	foreach ( array( false, true ) as $lossless ) {
		$out  = $enc->encode( "/tmp/src.$fmt", $mime, array( 'quality' => 82, 'lossless' => $lossless, 'max_megapixels' => 50 ) );
		$ok   = is_string( $out ) && 'image/webp' === Image_Inspector::mime_from_bytes( substr( $out, 0, 64 ) );
		$dims = $ok ? Image_Inspector::webp_dimensions_from_bytes( substr( $out, 0, 40 ) ) : null;
		$ok   = $ok && $dims && 320 === $dims['width'] && 200 === $dims['height'];
		$fails += $ok ? 0 : 1;
		printf( "%s %-4s lossless=%d -> %s\n", $ok ? 'ok:  ' : 'FAIL:', $fmt, $lossless, is_string( $out ) ? bin2hex( substr( $out, 0, 4 ) ) . '..' . substr( $out, 8, 4 ) . ' ' . strlen( $out ) . 'B' : $out->get_error_message() );
	}
}
echo "$fails failed\n"; exit( $fails ? 1 : 0 );
