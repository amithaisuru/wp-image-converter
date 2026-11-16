<?php
/**
 * Checks the site state. Usage: wp eval-file verify.php <phase> <photo_jpg> <photo_png> <logo_gif> <anim_gif> <banner_jpg>
 * Phases: converted, trashed, rolledback.
 */
global $wpdb;
$phase = array_shift( $args );
list( $jpg, $png, $gif, $anim, $banner ) = array_map( 'intval', $args );
$post    = (int) get_option( 'test_post' );
$guids   = get_option( 'test_guids' );
$up      = wp_upload_dir();
$fails   = 0;
$checks  = 0;
$check   = static function ( $name, $ok, $info = '' ) use ( &$fails, &$checks ) {
	++$checks;
	if ( ! $ok ) {
		++$fails;
		echo "FAIL: $name" . ( '' !== $info ? " ($info)" : '' ) . "\n";
	} else {
		echo "ok:   $name\n";
	}
};
wp_cache_flush();

$files_of = static function ( $id ) use ( $up ) {
	$meta = wp_get_attachment_metadata( $id );
	$file = get_post_meta( $id, '_wp_attached_file', true );
	$dir  = dirname( $file );
	$out  = array( $file );
	if ( ! empty( $meta['original_image'] ) ) {
		$out[] = $dir . '/' . $meta['original_image'];
	}
	foreach ( (array) ( $meta['sizes'] ?? array() ) as $s ) {
		$out[] = $dir . '/' . $s['file'];
	}
	return array_unique( $out );
};

$content = get_post_field( 'post_content', $post );
$eldata  = get_post_meta( $post, '_elementor_data', true );
$encoded = get_post_meta( $post, 'url_encoded', true );
$widget  = get_option( 'widget_media_image' );
$mods    = get_theme_mods();
$corrupt = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'test_corrupt'" );
$trash   = $up['basedir'] . '/' . get_option( 'wpmig_trash_dir' );

foreach ( array( $jpg, $png, $gif, $anim, $banner ) as $id ) {
	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT guid FROM {$wpdb->posts} WHERE ID = %d", $id ) ); $check( "guid unchanged #$id", md5( (string) $raw ) === $guids[ $id ], (string) $raw );
}

if ( 'converted' === $phase || 'trashed' === $phase ) {
	foreach ( array( $jpg, $png, $gif, $banner ) as $id ) {
		$check( "mime webp #$id", 'image/webp' === get_post_mime_type( $id ), get_post_mime_type( $id ) );
		foreach ( $files_of( $id ) as $rel ) {
			$check( "webp file exists $rel", '.webp' === substr( $rel, -5 ) && file_exists( $up['basedir'] . '/' . $rel ) );
		}
	}
	$check( 'animated gif untouched', 'image/gif' === get_post_mime_type( $anim ) );
	$check( 'png collision name', false !== strpos( get_post_meta( $png, '_wp_attached_file', true ), 'photo-png.webp' ), get_post_meta( $png, '_wp_attached_file', true ) );
	$check( 'jpg has scaled original', ! empty( wp_get_attachment_metadata( $jpg )['original_image'] ) );

	$check( 'content: no old jpg/png/gif of ours', ! preg_match( '#/uploads/[0-9]{4}/[0-9]{2}/(photo|logo|banner)[^"\'\s)]*\.(jpe?g|png|gif)#', preg_replace( '#https://foreign\.example\.org[^"]+#', '', $content ) ), $content );
	$check( 'content: foreign link untouched', false !== strpos( $content, 'https://foreign.example.org' ) && preg_match( '#foreign\.example\.org[^"]+banner\.jpg#', $content ) );
	$check( 'content: anim gif untouched', false !== strpos( $content, 'anim.gif' ) );
	$check( 'content: block id kept', false !== strpos( $content, '"id":' . $jpg ) && false !== strpos( $content, 'wp-image-' . $jpg ) );
	$check( 'content: srcset rewritten', (bool) preg_match( '#srcset="[^"]*photo-[0-9]+x[0-9]+\.webp#', $content ) );
	$el = json_decode( $eldata, true );
	$check( 'elementor json rewritten', isset( $el[0]['settings']['image']['url'] ) && '.webp' === substr( $el[0]['settings']['image']['url'], -5 ) && $jpg === $el[0]['settings']['image']['id'], (string) $eldata );
	$check( 'url-encoded meta rewritten', false !== strpos( $encoded, 'photo-png.webp' ), $encoded );
	$check( 'serialized widget rewritten', is_array( $widget ) && '.webp' === substr( $widget[2]['url'], -5 ) );
	$check( 'theme mod rewritten', isset( $mods['header_image'] ) && false !== strpos( $mods['header_image'], 'photo-png.webp' ), (string) ( $mods['header_image'] ?? '' ) );
	$check( 'corrupt serialized untouched', false !== strpos( (string) $corrupt, 'photo' ) && false === strpos( (string) $corrupt, '.webp' ) );

	$findings = $wpdb->get_results( "SELECT type, COUNT(*) n FROM {$wpdb->prefix}wpmig_findings GROUP BY type", OBJECT_K );
	$check( 'finding: foreign host', isset( $findings['foreign_host'] ) );
	$check( 'finding: unchangeable', isset( $findings['unchangeable'] ) );
	$check( 'finding: encoded', isset( $findings['encoded'] ) );
	$check( 'finding: remaining refs for corrupt option', isset( $findings['remaining_ref'] ) );
}

if ( 'converted' === $phase ) {
	foreach ( array( 'photo.jpg', 'photo.png', 'logo.gif', 'banner.jpg' ) as $name ) {
		$hits = glob( $up['basedir'] . '/*/*/' . $name );
		$check( "original still present $name", ! empty( $hits ) );
	}
}

if ( 'trashed' === $phase ) {
	foreach ( array( 'banner.jpg', 'logo.gif' ) as $name ) {
		$check( "original moved out of uploads $name", ! glob( $up['basedir'] . '/[0-9]*/*/' . $name ) );
		$check( "original in trash $name", (bool) glob( $trash . '/*/*/*/' . $name ) );
	}
	$check( 'trash protected (.htaccess)', file_exists( $trash . '/.htaccess' ) && file_exists( $trash . '/web.config' ) && file_exists( $trash . '/index.php' ) );
}

if ( 'rolledback' === $phase ) {
	$check( 'jpg mime restored', 'image/jpeg' === get_post_mime_type( $jpg ), get_post_mime_type( $jpg ) );
	foreach ( $files_of( $jpg ) as $rel ) {
		$check( "original back $rel", '.jpg' === substr( $rel, -4 ) && file_exists( $up['basedir'] . '/' . $rel ) );
	}
	$check( 'jpg webp deleted', ! glob( $up['basedir'] . '/*/*/photo.webp' ) && ! glob( $up['basedir'] . '/*/*/photo-scaled.webp' ) );
	$check( 'content jpg reverted', false !== strpos( $content, 'photo-scaled.jpg' ) || (bool) preg_match( '#photo-[0-9]+x[0-9]+\.jpg#', $content ), $content );
	$el = json_decode( $eldata, true );
	$check( 'elementor reverted', '.jpg' === substr( $el[0]['settings']['image']['url'], -4 ) );
	$check( 'png still webp', 'image/webp' === get_post_mime_type( $png ) && false !== strpos( $encoded, 'photo-png.webp' ) );
}

echo "\n$phase: $checks checks, $fails failed\n";
