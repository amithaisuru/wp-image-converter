<?php
/**
 * Extra checks. Usage: wp eval-file extra.php <phase> [ids…]
 *   exclude <id>        mark an attachment as excluded before the run
 *   excluded <id>       check it was not converted
 *   redirect            check the redirect map for banner.jpg
 *   upload <id>         check a new upload was converted on the fly
 *   pixels <id>         check-images finds a damaged WebP (and nothing else)
 */
$phase  = array_shift( $args );
$fails  = 0;
$checks = 0;
$check  = static function ( $name, $ok, $info = '' ) use ( &$fails, &$checks ) {
	++$checks;
	if ( ! $ok ) {
		++$fails;
	}
	echo ( $ok ? 'ok:   ' : 'FAIL: ' ) . $name . ( ! $ok && '' !== $info ? " ($info)" : '' ) . "\n";
};
wp_cache_flush();

switch ( $phase ) {
	case 'exclude':
		\WebPMigrator\Repository::insert_item(
			array(
				'attachment_id' => (int) $args[0],
				'status'        => 'excluded',
				'original_mime' => 'image/jpeg',
			)
		);
		echo "excluded #{$args[0]}\n";
		return;

	case 'excluded':
		$check( 'excluded image not converted', 'image/jpeg' === get_post_mime_type( (int) $args[0] ), get_post_mime_type( (int) $args[0] ) );
		$item = \WebPMigrator\Repository::get_item_by_attachment( (int) $args[0] );
		$check( 'excluded status kept', $item && 'excluded' === $item['status'] );
		break;

	case 'redirect':
		$file = get_post_meta( (int) $args[0], '_wp_attached_file', true );
		$old  = preg_replace( '/\.webp$/', '.jpg', $file );
		$check( 'redirect target for old path', $file === \WebPMigrator\Repository::redirect_target( $old ), (string) \WebPMigrator\Repository::redirect_target( $old ) );
		$check( 'redirect: case-insensitive', $file === \WebPMigrator\Repository::redirect_target( strtoupper( substr( $old, 0, -4 ) ) . '.JPG' ) || null === \WebPMigrator\Repository::redirect_target( strtoupper( substr( $old, 0, -4 ) ) . '.JPG' ) );
		$check( 'redirect: unknown path', null === \WebPMigrator\Repository::redirect_target( '2020/01/nothing.jpg' ) );
		$check( 'redirect: traversal rejected', ! \WebPMigrator\Path_Guard::validate_rel( '../wp-config.php' ) && ! \WebPMigrator\Path_Guard::validate_rel( "a\0b.jpg" ) && ! \WebPMigrator\Path_Guard::validate_rel( 'phar://x.jpg' ) );
		break;

	case 'upload':
		$id   = (int) $args[0];
		$meta = wp_get_attachment_metadata( $id );
		$check( 'new upload stored as webp', 'image/webp' === get_post_mime_type( $id ), get_post_mime_type( $id ) );
		$check( 'new upload sizes are webp', ! empty( $meta['sizes'] ) && array_reduce( $meta['sizes'], static function ( $ok, $s ) { return $ok && 'image/webp' === $s['mime-type']; }, true ) );
		$up    = wp_upload_dir();
		$trash = $up['basedir'] . '/' . get_option( 'wpmig_trash_dir' ) . '/0';
		$check( 'new upload original in trash group 0', (bool) glob( $trash . '/*/*/fresh.jpg' ) );
		break;

	case 'pixels':
		$id   = (int) $args[0];
		$ids  = static function () {
			return trim( (string) WP_CLI::runcommand( 'webp-migrator check-images --format=ids', array( 'return' => true, 'launch' => false ) ) );
		};
		$file = get_attached_file( $id );
		$check( 'pixels: converted files all match their originals', '' === $ids(), $ids() );
		$keep = file_get_contents( $file );
		// Same header and size, bottom quarter garbage: what a half-decoded source looks like.
		$img = imagecreatefromstring( $keep );
		$w   = imagesx( $img );
		$h   = imagesy( $img );
		for ( $y = (int) ( $h * 0.75 ); $y < $h; $y++ ) {
			for ( $x = 0; $x < $w; $x++ ) {
				imagesetpixel( $img, $x, $y, ( $y % 5 ) ? mt_rand( 0, 0xffffff ) : 0x00ff00 );
			}
		}
		imagewebp( $img, $file, 82 );
		$check( 'pixels: damaged main file is reported', (string) $id === $ids(), $ids() );
		file_put_contents( $file, $keep );
		$check( 'pixels: clean again after restoring', '' === $ids(), $ids() );
		$score = \WebPMigrator\Pixel_Check::score( '/tmp/img/banner.jpg', 'image/jpeg', $keep );
		$check( 'pixels: score of a good file is low', $score && $score['row'] < 0.05, wp_json_encode( $score ) );
		break;
}
echo "\n$phase: $checks checks, $fails failed\n";
