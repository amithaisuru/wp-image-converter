<?php
/**
 * Generates test images with GD. Usage: php make-images.php <dir>
 */
$dir = rtrim( $argv[1], '/' );

// Big JPEG (triggers -scaled), with a gradient so WebP is smaller.
$im = imagecreatetruecolor( 2800, 1900 );
for ( $x = 0; $x < 2800; $x += 20 ) {
	imagefilledrectangle( $im, $x, 0, $x + 19, 1899, imagecolorallocate( $im, ( $x / 11 ) % 256, 120, 200 - ( $x / 15 ) % 200 ) );
}
imagejpeg( $im, "$dir/photo.jpg", 90 );
imagedestroy( $im );

// Same-folder name collision: photo.png (will become photo-png.webp).
$im = imagecreatetruecolor( 800, 600 );
imagealphablending( $im, false );
imagesavealpha( $im, true );
imagefill( $im, 0, 0, imagecolorallocatealpha( $im, 0, 0, 0, 127 ) );
imagefilledellipse( $im, 400, 300, 500, 400, imagecolorallocatealpha( $im, 255, 0, 0, 30 ) );
imagepng( $im, "$dir/photo.png" );
imagedestroy( $im );

// Static GIF.
$im = imagecreate( 300, 200 );
imagecolorallocate( $im, 255, 255, 255 );
imagefilledrectangle( $im, 50, 50, 250, 150, imagecolorallocate( $im, 0, 128, 0 ) );
imagegif( $im, "$dir/logo.gif" );
imagedestroy( $im );

// Animated GIF (two frames, hand-built).
$frame = static function ( $color ) {
	return "\x21\xF9\x04\x00\x0A\x00\x00\x00" . "\x2C\x00\x00\x00\x00\x02\x00\x02\x00\x00" . "\x02\x02\x44\x01\x00";
};
$gif = 'GIF89a' . "\x02\x00\x02\x00\x80\x00\x00" . "\x00\x00\x00\xFF\xFF\xFF" . "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00" . $frame( 0 ) . $frame( 1 ) . "\x3B";
file_put_contents( "$dir/anim.gif", $gif );

// Second JPEG in another name.
$im = imagecreatetruecolor( 1200, 900 );
imagefilledrectangle( $im, 0, 0, 1199, 899, imagecolorallocate( $im, 30, 90, 160 ) );
imagejpeg( $im, "$dir/banner.jpg", 85 );
imagedestroy( $im );

echo "ok\n";
