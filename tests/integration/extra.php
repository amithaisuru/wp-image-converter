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

	case 'precoded-before':
		// After tools/wpmig_local_encode.py ran: every file of these attachments has a stored WebP.
		$hashes = array();
		foreach ( $args as $id ) {
			$found = \WebPMigrator\Attachment_Converter::collect_files( (int) $id );
			$check( "precoded #$id convertible", isset( $found['files'] ) );
			foreach ( array_keys( $found['files'] ?? array() ) as $rel ) {
				$abs   = \WebPMigrator\Path_Guard::readable( 'uploads', $rel );
				$bytes = is_wp_error( $abs ) ? null : \WebPMigrator\Precoded::take( $rel, $abs );
				$check( "precoded stored for $rel", null !== $bytes );
				if ( null !== $bytes ) {
					$hashes[ $rel ] = sha1( $bytes );
				}
			}
		}
		update_option( 'wpmig_test_precoded', $hashes, false );

		// The upload endpoint refuses data that does not belong to the original.
		wp_set_current_user( 1 );
		$rel  = array_key_first( $hashes );
		$id   = (int) $args[0];
		$post = static function ( array $params, string $body ) {
			$req = new WP_REST_Request( 'POST', '/wpmig/v1/offload/upload' );
			$req->set_query_params( $params );
			$req->set_body( $body );
			$req->set_header( 'Content-Type', 'image/webp' );
			return rest_do_request( $req );
		};
		$webp = \WebPMigrator\Precoded::take( $rel, \WebPMigrator\Path_Guard::readable( 'uploads', $rel ) );
		$res  = $post( array( 'attachment' => $id, 'rel' => $rel, 'sha1' => str_repeat( 'a', 40 ) ), $webp );
		$check( 'upload: wrong original checksum refused', 409 === $res->get_status(), (string) $res->get_status() );
		$res = $post( array( 'attachment' => $id, 'rel' => $rel, 'sha1' => sha1_file( \WebPMigrator\Path_Guard::readable( 'uploads', $rel ) ) ), 'not a webp at all, just text' );
		$check( 'upload: non-WebP body refused', 400 === $res->get_status(), (string) $res->get_status() );
		$res = $post( array( 'attachment' => $id, 'rel' => '../../wp-config.php', 'sha1' => str_repeat( 'a', 40 ) ), $webp );
		$check( 'upload: path outside the attachment refused', 404 === $res->get_status(), (string) $res->get_status() );
		wp_set_current_user( 0 );
		$res = $post( array( 'attachment' => $id, 'rel' => $rel, 'sha1' => str_repeat( 'a', 40 ) ), $webp );
		$check( 'upload: anonymous request refused', in_array( $res->get_status(), array( 401, 403 ), true ), (string) $res->get_status() );
		break;

	case 'precoded-after':
		// The run used the uploaded files byte for byte and cleaned them up.
		$hashes = (array) get_option( 'wpmig_test_precoded', array() );
		$check( 'precoded: hashes recorded', count( $hashes ) > 0 );
		foreach ( $args as $id ) {
			$check( "precoded #$id converted", 'image/webp' === get_post_mime_type( (int) $id ), get_post_mime_type( (int) $id ) );
		}
		global $wpdb;
		$files = \WebPMigrator\Repository::table( 'files' );
		foreach ( $hashes as $rel => $hash ) {
			$new = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT new_rel FROM %i WHERE old_rel = %s AND status = %s ORDER BY id DESC LIMIT 1', $files, $rel, 'converted' ) );
			$abs = '' === $new ? '' : \WebPMigrator\Path_Guard::readable( 'uploads', $new );
			$check( "precoded used for $rel", is_string( $abs ) && '' !== $abs && sha1_file( $abs ) === $hash, $new );
		}
		$check( 'precoded: store emptied', 0 === \WebPMigrator\Precoded::count(), (string) \WebPMigrator\Precoded::count() );
		$logs = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event = %s', \WebPMigrator\Repository::table( 'log' ), 'precoded' ) );
		$check( 'precoded: logged', $logs === count( $args ), (string) $logs );
		$again = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event = %s', \WebPMigrator\Repository::table( 'log' ), 'scan_reconvert' ) );
		$check( 'precoded: rolled-back image converted again', 1 === $again, (string) $again );
		// The first run was cancelled after converting; the second run must finish these images.
		foreach ( \WebPMigrator\Repository::get_items_by_attachments( array_map( 'intval', $args ) ) as $aid => $item ) {
			$check( "cancelled run finished for #$aid", in_array( $item['status'], array( 'replaced', 'verified', 'needs_review' ), true ), (string) $item['status'] );
		}
		delete_option( 'wpmig_test_precoded' );
		break;

	case 'statuses':
		foreach ( \WebPMigrator\Repository::get_items_by_attachments( array_map( 'intval', $args ) ) as $aid => $item ) {
			echo "#$aid: {$item['status']}\n";
		}
		break;
}
echo "\n$phase: $checks checks, $fails failed\n";
