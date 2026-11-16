<?php
/**
 * Creates content that references the test attachments in many forms.
 * Usage: wp eval-file fixtures.php <photo_jpg> <photo_png> <logo_gif> <anim_gif> <banner_jpg>
 */
global $wpdb;
list( $jpg, $png, $gif, $anim, $banner ) = array_map( 'intval', $args );

$url  = static function ( $id ) {
	return wp_get_attachment_url( $id );
};
$size = static function ( $id, $s ) {
	$src = wp_get_attachment_image_src( $id, $s );
	return $src[0];
};

$content  = '<!-- wp:image {"id":' . $jpg . ',"sizeSlug":"large"} -->' . "\n";
$content .= '<figure class="wp-block-image size-large"><img src="' . esc_url( $size( $jpg, 'large' ) ) . '" class="wp-image-' . $jpg . '" srcset="' . esc_attr( wp_get_attachment_image_srcset( $jpg, 'large' ) ) . '"/></figure>' . "\n";
$content .= '<!-- /wp:image -->' . "\n";
$content .= '<p style="background:url(' . wp_make_link_relative( $url( $png ) ) . ')">relative</p>' . "\n";
$content .= '<a href="https://foreign.example.org' . wp_make_link_relative( $url( $banner ) ) . '">foreign</a>' . "\n";
$content .= '<img src="' . str_replace( 'http:', '', $url( $gif ) ) . '">' . "\n";
$content .= '<img src="' . $url( $anim ) . '">' . "\n";
$content .= '<img src="' . $size( $jpg, 'full' ) . '">' . "\n";

$post = wp_insert_post(
	array(
		'post_title'   => 'WebP test',
		'post_content' => wp_slash( $content ),
		'post_status'  => 'publish',
	)
);

update_post_meta( $post, '_elementor_data', wp_slash( wp_json_encode( array( array( 'settings' => array( 'image' => array( 'url' => $url( $jpg ), 'id' => $jpg ) ) ) ) ) ) );
update_post_meta( $post, 'url_encoded', rawurlencode( $url( $png ) ) );
update_option( 'widget_media_image', array( 2 => array( 'url' => $url( $banner ), 'attachment_id' => $banner ), '_multiwidget' => 1 ) );
set_theme_mod( 'header_image', $url( $png ) );
$wpdb->insert( $wpdb->options, array( 'option_name' => 'test_corrupt', 'option_value' => 'a:1:{s:3:"url";s:5:"' . $url( $jpg ) . '";}', 'autoload' => 'off' ) );
update_option( 'test_b64', base64_encode( '<img src="' . $url( $jpg ) . '">' ) );

$guids = array();
foreach ( array( $jpg, $png, $gif, $anim, $banner ) as $id ) {
	$guids[ $id ] = md5( (string) $wpdb->get_var( $wpdb->prepare( "SELECT guid FROM {$wpdb->posts} WHERE ID = %d", $id ) ) );
}
update_option( 'test_guids', $guids );
update_option( 'test_post', $post );
echo "post=$post\n";
