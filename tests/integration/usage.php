<?php
/**
 * Media usage scan checks.
 * Usage: wp eval-file usage.php setup|verify <photo_jpg> <photo_png> <logo_gif> <anim_gif> <banner_jpg> [<converted_with_original_kept>]
 *
 * setup:  imports images that are unused, used only as a featured image, used only in a draft;
 *         puts files in uploads that belong to no attachment (one referenced, one not) and an
 *         old size of photo.jpg that is not in its metadata.
 * verify: checks the result of "wp webp-migrator usage scan".
 */
$phase = array_shift( $args );
list( $jpg, $png, $gif, $anim, $banner ) = array_map( 'intval', $args );
$kept = (int) ( $args[5] ?? 0 );
$up = wp_upload_dir();

if ( 'setup' === $phase ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	$import = static function ( string $name ) use ( $jpg ) {
		$src = get_attached_file( $jpg );
		$tmp = sys_get_temp_dir() . '/' . $name;
		copy( wp_get_original_image_path( $jpg ) ?: $src, $tmp );
		$id = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), 0 );
		return is_wp_error( $id ) ? 0 : (int) $id;
	};
	$unused   = $import( 'never-used.jpg' );
	$featured = $import( 'featured-only.jpg' );
	$draft    = $import( 'draft-only.jpg' );
	$later    = $import( 'featured-after-scan.jpg' );

	$post = wp_insert_post( array( 'post_title' => 'Featured', 'post_content' => 'text', 'post_status' => 'publish' ) );
	set_post_thumbnail( $post, $featured );
	wp_insert_post( array( 'post_title' => 'Draft', 'post_content' => '<img src="' . esc_url( wp_get_attachment_url( $draft ) ) . '">', 'post_status' => 'draft' ) );

	wp_mkdir_p( $up['basedir'] . '/2020/01' );
	copy( get_attached_file( $jpg ), $up['basedir'] . '/2020/01/stray.jpg' );
	copy( get_attached_file( $jpg ), $up['basedir'] . '/2020/01/hardcoded.jpg' );
	wp_insert_post( array( 'post_title' => 'Hardcoded', 'post_content' => '<img src="' . $up['baseurl'] . '/2020/01/hardcoded.jpg">', 'post_status' => 'publish' ) );
	// The extension depends on earlier test steps (photo.jpg may have been converted to WebP again).
	$old_size = preg_replace( '/(\.[A-Za-z0-9]+)$/', '-77x77$1', get_attached_file( $jpg ) );
	copy( get_attached_file( $jpg ), $old_size );

	update_option( 'test_usage_ids', compact( 'unused', 'featured', 'draft', 'later', 'post' ) );
	echo "usage fixtures: unused=$unused featured=$featured draft=$draft later=$later\n";
	return;
}

if ( 'prepare-remove' === $phase ) {
	// Becomes used after the scan without editing any post: the removal must skip it.
	$ids = (array) get_option( 'test_usage_ids' );
	set_post_thumbnail( (int) $ids['post'], (int) $ids['later'] );
	$aid = (int) $ids['unused'];
	update_option(
		'test_usage_before',
		array(
			'file'  => get_post_meta( $aid, '_wp_attached_file', true ),
			'meta'  => md5( serialize( wp_get_attachment_metadata( $aid ) ) ),
			'title' => get_the_title( $aid ),
			'alt'   => 'alt text ' . $aid,
		)
	);
	update_post_meta( $aid, '_wp_attachment_image_alt', 'alt text ' . $aid );
	echo "prepared\n";
	return;
}

if ( 'edit-post' === $phase ) {
	$ids = (array) get_option( 'test_usage_ids' );
	wp_update_post( array( 'ID' => (int) $ids['post'], 'post_content' => 'edited after the scan' ) );
	echo "edited\n";
	return;
}

$fails  = 0;
$checks = 0;
$check  = static function ( $name, $ok, $info = '' ) use ( &$fails, &$checks ) {
	++$checks;
	if ( ! $ok ) {
		++$fails;
		echo "FAIL: $name" . ( '' !== $info ? " ($info)" : '' ) . "\n";
	} else {
		echo "ok:   $name\n";
	}
};

if ( 'removed' === $phase || 'restored' === $phase ) {
	global $wpdb;
	$ids    = (array) get_option( 'test_usage_ids' );
	$before = (array) get_option( 'test_usage_before' );
	$aid    = (int) $ids['unused'];
	$trash  = $up['basedir'] . '/' . get_option( 'wpmig_trash_dir' );
	$groups = array_filter(
		\WebPMigrator\Trash::groups(),
		static function ( $g ) {
			return 'removed' === $g['kind'];
		}
	);
	wp_cache_flush();
	if ( 'removed' === $phase ) {
		$check( 'unused image deleted from the Media Library', null === get_post( $aid ) );
		$check( 'its main file left uploads', ! file_exists( $up['basedir'] . '/' . $before['file'] ) );
		$in_trash = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE attachment_id = %d AND role = 'file' AND status = 'trashed'", \WebPMigrator\Usage_Cleanup::table(), $aid ) );
		$check( 'its files are in the Trash', $in_trash > 1, (string) $in_trash );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT trash_rel FROM %i WHERE attachment_id = %d AND rel = %s", \WebPMigrator\Usage_Cleanup::table(), $aid, $before['file'] ), ARRAY_A );
		$check( 'main file stored in the trash folder', $row && file_exists( $trash . '/' . $row['trash_rel'] ) );
		$check( 'image used after the scan was skipped', null !== get_post( (int) $ids['later'] ) );
		$check( 'used image kept', null !== get_post( (int) $ids['featured'] ) && null !== get_post( (int) $ids['draft'] ) );
		$check( 'stray file moved', ! file_exists( $up['basedir'] . '/2020/01/stray.jpg' ) );
		$check( 'used stray file kept', file_exists( $up['basedir'] . '/2020/01/hardcoded.jpg' ) );
		$check( 'removal groups in the Trash', count( $groups ) >= 2, (string) count( $groups ) );
		$check( 'scan rows marked removed', 'removed' === ( \WebPMigrator\Usage_Store::primary_for_attachment( \WebPMigrator\Usage_Store::latest_id(), $aid )['status'] ?? '' ) );
		$check( 'trash size includes removed files', \WebPMigrator\Trash::size() > 0 );
		echo implode( ' ', wp_list_pluck( $groups, 'run_id' ) ) . "\n";
		file_put_contents( '/tmp/wpmig-removal-runs', implode( ' ', wp_list_pluck( $groups, 'run_id' ) ) );
	} else {
		$check( 'image restored with the same ID', null !== get_post( $aid ) && 'attachment' === get_post_type( $aid ) );
		$check( 'attached file restored', get_post_meta( $aid, '_wp_attached_file', true ) === $before['file'] );
		$check( 'metadata restored', md5( serialize( wp_get_attachment_metadata( $aid ) ) ) === $before['meta'] );
		$check( 'title restored', get_the_title( $aid ) === $before['title'] );
		$check( 'alt text restored', get_post_meta( $aid, '_wp_attachment_image_alt', true ) === $before['alt'] );
		$check( 'main file back in uploads', file_exists( $up['basedir'] . '/' . $before['file'] ) );
		$check( 'stray file back', file_exists( $up['basedir'] . '/2020/01/stray.jpg' ) );
		$check( 'removal groups emptied', ! $groups, (string) count( $groups ) );
		$check( 'scan rows unused again', 'unused' === ( \WebPMigrator\Usage_Store::primary_for_attachment( \WebPMigrator\Usage_Store::latest_id(), $aid )['status'] ?? '' ) );
	}
	echo "\n$phase: $checks checks, $fails failed\n";
	return;
}

$ids     = (array) get_option( 'test_usage_ids' );
$scan_id = \WebPMigrator\Usage_Store::latest_id();
$check( 'scan completed', $scan_id > 0 );

$status = static function ( int $aid ) use ( $scan_id ) {
	$row = \WebPMigrator\Usage_Store::primary_for_attachment( $scan_id, $aid );
	return $row ? (string) $row['status'] : 'missing';
};
$rules = static function ( int $aid ) use ( $scan_id ) {
	$out = array();
	foreach ( \WebPMigrator\Usage_Store::usages( $scan_id, $aid ) as $row ) {
		$out[ $row['rule'] ] = true;
	}
	return $out;
};
$file = static function ( string $rel ) use ( $scan_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE scan_id = %d AND rel = %s', \WebPMigrator\Usage_Store::files_table(), $scan_id, $rel ), ARRAY_A );
};

foreach ( array( $jpg, $png, $gif, $anim, $banner ) as $id ) {
	$check( "used #$id", 'used' === $status( $id ), $status( $id ) );
}
$r = $rules( $jpg );
$check( 'jpg found by URL', isset( $r['url'] ) );
$check( 'jpg found by block ID', isset( $r['block'] ) );
$check( 'jpg found by wp-image class', isset( $r['image_class'] ) );
$check( 'jpg found in Elementor data', isset( $r['elementor'] ) );
$check( 'banner found in image widget', isset( $rules( $banner )['widget'] ) );
$check( 'png found in theme mods (header image URL)', (bool) array_filter( \WebPMigrator\Usage_Store::usages( $scan_id, $png ), static function ( $row ) { return 'options' === $row['object_type'] || 'option' === $row['object_type']; } ) );

$check( 'unused image', 'unused' === $status( (int) $ids['unused'] ), $status( (int) $ids['unused'] ) );
$check( 'featured-only image used', 'used' === $status( (int) $ids['featured'] ), $status( (int) $ids['featured'] ) );
$check( 'featured-only rule', isset( $rules( (int) $ids['featured'] )['featured_image'] ) );
$check( 'draft-only image weak', 'weak' === $status( (int) $ids['draft'] ), $status( (int) $ids['draft'] ) );

$stray = $file( '2020/01/stray.jpg' );
$check( 'stray file inventoried', $stray && 0 === (int) $stray['attachment_id'] && 'unregistered' === $stray['role'] );
$check( 'stray file unused', $stray && 'unused' === $stray['status'], $stray['status'] ?? '' );
$hard = $file( '2020/01/hardcoded.jpg' );
$check( 'hard-coded stray file used', $hard && 'used' === $hard['status'], $hard['status'] ?? '' );

$old_rel = preg_replace( '/(\.[A-Za-z0-9]+)$/', '-77x77$1', get_post_meta( $jpg, '_wp_attached_file', true ) );
$old     = $file( $old_rel );
$check( 'old size linked to its image', $old && (int) $jpg === (int) $old['attachment_id'] && 'extra_size' === $old['role'], $old ? $old['role'] . ' #' . $old['attachment_id'] : 'not found' );

$main = \WebPMigrator\Usage_Store::primary_for_attachment( $scan_id, $jpg );
$check( 'group size counted', $main && (int) $main['group_bytes'] > 0 && (int) $main['group_files'] > 1 );
$where = \WebPMigrator\Usage_Store::group_by_location( \WebPMigrator\Usage_Store::usages( $scan_id, $jpg ) );
$check( 'where-used lists the test post', (bool) array_filter( $where, static function ( $g ) { return 'post' === $g['object_type'] && (int) get_option( 'test_post' ) === (int) $g['object_id']; } ) );
$check( 'no self-references', ! array_filter( $where, static function ( $g ) use ( $jpg ) { return 'post' === $g['object_type'] && (int) $jpg === (int) $g['object_id']; } ) );

if ( $kept ) {
	global $wpdb;
	$orig = (string) $wpdb->get_var( $wpdb->prepare( "SELECT old_rel FROM %i WHERE attachment_id = %d AND status = 'converted' ORDER BY id ASC LIMIT 1", \WebPMigrator\Repository::table( 'files' ), $kept ) );
	$row  = '' !== $orig ? $file( $orig ) : null;
	$check( 'original kept after conversion linked to its image', $row && 'webp_original' === $row['role'] && $kept === (int) $row['attachment_id'], $row ? $row['role'] : 'not found: ' . $orig );
}

echo "\nusage: $checks checks, $fails failed\n";
