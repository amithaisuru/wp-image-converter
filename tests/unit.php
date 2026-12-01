<?php
/**
 * Logic tests for the matcher, tokenizer and value rewriter (no WordPress needed).
 * Run: php tests/unit.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPMIG_DIR', dirname( __DIR__ ) . '/webp-migrator/' );

// --- Minimal WordPress stubs -------------------------------------------------
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function is_serialized( $data, $strict = true ) {
	if ( ! is_string( $data ) ) { return false; }
	$data = trim( $data );
	if ( 'N;' === $data ) { return true; }
	if ( strlen( $data ) < 4 || ':' !== $data[1] ) { return false; }
	if ( $strict ) {
		$lastc = substr( $data, -1 );
		if ( ';' !== $lastc && '}' !== $lastc ) { return false; }
	}
	$token = $data[0];
	switch ( $token ) {
		case 's':
			if ( $strict ) { if ( '"' !== substr( $data, -2, 1 ) ) { return false; } }
			elseif ( false === strpos( $data, '"' ) ) { return false; }
			// Fall through.
		case 'a':
		case 'O':
		case 'E':
			return (bool) preg_match( "/^{$token}:[0-9]+:/s", $data );
		case 'b':
		case 'i':
		case 'd':
			$end = $strict ? '$' : '';
			return (bool) preg_match( "/^{$token}:[0-9.E+-]+;$end/", $data );
	}
	return false;
}
define( 'ARRAY_A', 'ARRAY_A' );
class wpdb_stub { public $prefix = 'wp_'; public function prepare( $q ) { return $q; } public function get_results() { return array(); } }
$GLOBALS['wpdb'] = new wpdb_stub();

require WPMIG_DIR . 'includes/class-autoloader.php';
\WebPMigrator\Autoloader::register();

use WebPMigrator\Reference_Map;
use WebPMigrator\Url_Matcher;
use WebPMigrator\Value_Rewriter;
use WebPMigrator\Serialized_Rewriter;
use WebPMigrator\Encoded_Detector;
use WebPMigrator\Image_Inspector;

// --- Helpers -------------------------------------------------------------------
function make_map( string $direction, array $pairs ): Reference_Map {
	$ref = new ReflectionClass( Reference_Map::class );
	$map = $ref->newInstanceWithoutConstructor();
	$p   = $ref->getProperty( 'direction' );
	$p->setAccessible( true );
	$p->setValue( $map, $direction );
	$hit = $ref->getMethod( 'hit' );
	$hit->setAccessible( true );
	$cache = array();
	$aid   = 100;
	foreach ( $pairs as $old => $new ) {
		$row = array( 'old_rel' => $old, 'new_rel' => $new, 'attachment_id' => $aid++, 'item_id' => 1 );
		$key = 'forward' === $direction ? $old : $new;
		$cache[ $key ] = $hit->invoke( $map, $row );
	}
	$c = $ref->getProperty( 'cache' );
	$c->setAccessible( true );
	$c->setValue( $map, $cache );
	return $map;
}

$pairs = array(
	'2024/05/photo.jpg'          => '2024/05/photo.webp',
	'2024/05/photo-300x200.jpg'  => '2024/05/photo-300x200.webp',
	'2024/05/photo-768x512.jpg'  => '2024/05/photo-768x512.webp',
	'2024/05/photo.png'          => '2024/05/photo-png.webp',
	'2024/05/café.jpg'           => '2024/05/café.webp',
	'2024/05/my--photo.jpg'      => '2024/05/my--photo.webp',
	'2024/05/BIG.JPG'            => '2024/05/BIG.webp',
	'2024/05/pic.jpeg'           => '2024/05/pic.webp',
	'logo.gif'                   => 'logo.webp',
);

$bases   = array( array( 'host' => 'example.com', 'path' => '/wp-content/uploads' ), array( 'host' => 'cdn.example.net', 'path' => '' ) );
$allowed = array( 'example.com' => true, 'www.example.com' => true );

$fails = 0;
$count = 0;
function check( string $name, $actual, $expected ) {
	global $fails, $count;
	++$count;
	if ( $actual !== $expected ) {
		++$fails;
		echo "FAIL: $name\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n";
	}
}

$fwd     = make_map( 'forward', $pairs );
$matcher = new Url_Matcher( 'forward', $bases, $allowed );
$rw      = new Value_Rewriter( $matcher, $fwd, true );

function run( $value ) {
	global $rw;
	return $rw->process( $value );
}

// --- Plain HTML ------------------------------------------------------------------
$r = run( '<img src="https://example.com/wp-content/uploads/2024/05/photo.jpg" class="wp-image-5">' );
check( 'plain https', $r['value'], '<img src="https://example.com/wp-content/uploads/2024/05/photo.webp" class="wp-image-5">' );
check( 'plain count', $r['report']['count'], 1 );

$r = run( 'srcset="https://example.com/wp-content/uploads/2024/05/photo-300x200.jpg 300w, https://www.example.com/wp-content/uploads/2024/05/photo-768x512.jpg 768w"' );
check( 'srcset + www', $r['value'], 'srcset="https://example.com/wp-content/uploads/2024/05/photo-300x200.webp 300w, https://www.example.com/wp-content/uploads/2024/05/photo-768x512.webp 768w"' );

$r = run( 'background:url(/wp-content/uploads/2024/05/photo.jpg);x:url(//example.com/wp-content/uploads/logo.gif)' );
check( 'relative + protocol-relative', $r['value'], 'background:url(/wp-content/uploads/2024/05/photo.webp);x:url(//example.com/wp-content/uploads/logo.webp)' );

$r = run( 'http://example.com:8080/wp-content/uploads/2024/05/photo.jpg' );
check( 'host with port', $r['value'], 'http://example.com:8080/wp-content/uploads/2024/05/photo.webp' );

// --- Boundaries ---------------------------------------------------------------------
$in = 'a /wp-content/uploads/2024/05/photo.jpg.webp b /wp-content/uploads/2024/05/photo.jpgx c /wp-content/uploads/2024/05/myphoto.jpg d /sub/wp-content/uploads/2024/05/photo.jpg';
$r  = run( $in );
check( 'boundaries untouched', $r['value'], $in );
check( 'boundaries count', $r['report']['count'], 0 );

$r = run( '"/wp-content/uploads/2024/05/BIG.JPG" "/wp-content/uploads/2024/05/pic.jpeg"' );
check( 'uppercase + jpeg', $r['value'], '"/wp-content/uploads/2024/05/BIG.webp" "/wp-content/uploads/2024/05/pic.webp"' );

$r = run( '<img src="/wp-content/uploads/2024/05/photo.png">' );
check( 'collision suffix', $r['value'], '<img src="/wp-content/uploads/2024/05/photo-png.webp">' );

// --- Foreign host -------------------------------------------------------------------
$in = '<img src="https://other.org/wp-content/uploads/2024/05/photo.jpg">';
$r  = run( $in );
check( 'foreign untouched', $r['value'], $in );
check( 'foreign reported', $r['report']['foreign'], array( 'other.org' => 1 ) );

// --- Empty-path CDN base --------------------------------------------------------------
$r = run( '<img src="https://cdn.example.net/2024/05/photo.jpg"> <img src="https://cdn2.example.net/2024/05/photo.jpg">' );
check( 'cdn root base', $r['value'], '<img src="https://cdn.example.net/2024/05/photo.webp"> <img src="https://cdn2.example.net/2024/05/photo.jpg">' );

// --- Encodings --------------------------------------------------------------------------
$r = run( '{"url":"https:\/\/example.com\/wp-content\/uploads\/2024\/05\/photo.jpg","id":5}' );
check( 'json escaped', $r['value'], '{"url":"https:\/\/example.com\/wp-content\/uploads\/2024\/05\/photo.webp","id":5}' );

$r = run( '"{\\"url\\":\\"https:\\\\\\/\\\\\\/example.com\\\\\\/wp-content\\\\\\/uploads\\\\\\/2024\\\\\\/05\\\\\\/photo.jpg\\"}"' );
check( 'double escaped', $r['value'], '"{\\"url\\":\\"https:\\\\\\/\\\\\\/example.com\\\\\\/wp-content\\\\\\/uploads\\\\\\/2024\\\\\\/05\\\\\\/photo.webp\\"}"' );

$r = run( 'u=https%3A%2F%2Fexample.com%2Fwp-content%2Fuploads%2F2024%2F05%2Fphoto.jpg&x=1' );
check( 'url encoded', $r['value'], 'u=https%3A%2F%2Fexample.com%2Fwp-content%2Fuploads%2F2024%2F05%2Fphoto.webp&x=1' );

$r = run( '{"src":"\/wp-content\/uploads\/2024\/05\/café.jpg"}' );
check( 'unicode escape', $r['value'], '{"src":"\/wp-content\/uploads\/2024\/05\/café.webp"}' );

$r = run( '<!-- wp:image {"url":"https://example.com/wp-content/uploads/2024/05/my--photo.jpg"} -->' );
check( 'gutenberg escaped hyphens', $r['value'], '<!-- wp:image {"url":"https://example.com/wp-content/uploads/2024/05/my--photo.webp"} -->' );

$r = run( '<img src="/wp-content/uploads/2024/05/caf%C3%A9.jpg">' );
check( 'percent-encoded filename', $r['value'], '<img src="/wp-content/uploads/2024/05/caf%C3%A9.webp">' );

// --- Serialized ---------------------------------------------------------------------------
$data = array(
	'url'    => 'https://example.com/wp-content/uploads/2024/05/photo.jpg',
	'nested' => serialize( array( 'img' => '/wp-content/uploads/logo.gif' ) ),
	'https://example.com/wp-content/uploads/2024/05/photo.jpg' => 'key stays',
	'n'      => 5,
	'f'      => 1.5,
	'b'      => true,
	'null'   => null,
	'list'   => array( '<img src="/wp-content/uploads/2024/05/photo.png">' ),
);
$r        = run( serialize( $data ) );
$expected = $data;
$expected['url']    = 'https://example.com/wp-content/uploads/2024/05/photo.webp';
$expected['nested'] = serialize( array( 'img' => '/wp-content/uploads/logo.webp' ) );
$expected['list']   = array( '<img src="/wp-content/uploads/2024/05/photo-png.webp">' );
check( 'serialized rewrite', $r['value'], serialize( $expected ) );
check( 'serialized count', $r['report']['count'], 3 );

$obj = 'O:8:"stdClass":2:{s:3:"src";s:56:"https://example.com/wp-content/uploads/2024/05/photo.jpg";s:1:"x";i:1;}';
$r   = run( $obj );
check( 'object rewrite', $r['value'], 'O:8:"stdClass":2:{s:3:"src";s:57:"https://example.com/wp-content/uploads/2024/05/photo.webp";s:1:"x";i:1;}' );

$custom = 'a:1:{s:1:"c";C:11:"ArrayObject":56:{https://example.com/wp-content/uploads/2024/05/photo.jpg}}';
$r      = run( $custom );
check( 'custom serialized untouched', $r['value'], $custom );
check( 'custom serialized issue', Value_Rewriter::unchangeable_issues( $r['report'] ), array( 'custom_serialized' ) );

$corrupt = 'a:1:{s:3:"url";s:10:"https://example.com/wp-content/uploads/2024/05/photo.jpg";}';
$r       = run( $corrupt );
check( 'corrupt untouched', $r['value'], $corrupt );
check( 'corrupt issue', Value_Rewriter::unchangeable_issues( $r['report'] ), array( 'corrupt_serialized' ) );
check( 'corrupt counted as blocked', $r['report']['blocked'], 1 );

// Serialized strings nested inside serialized strings: normal depth is rewritten,
// excessive depth (memory exhaustion attempt) is left untouched and reported.
$wrap = static function ( $value, int $levels ) {
	for ( $i = 0; $i < $levels; $i++ ) {
		$value = serialize( $value );
	}
	return $value;
};
$url = 'https://example.com/wp-content/uploads/2024/05/photo.jpg';
$r   = run( $wrap( $url, 3 ) );
check( 'nested 3 levels rewritten', $r['value'], $wrap( 'https://example.com/wp-content/uploads/2024/05/photo.webp', 3 ) );
check( 'nested 3 levels count', $r['report']['count'], 1 );
$r = run( $wrap( $url, 9 ) );
check( 'nested 9 levels (limit) rewritten', $r['value'], $wrap( 'https://example.com/wp-content/uploads/2024/05/photo.webp', 9 ) );
$deep = $wrap( $url, 20 );
$r    = run( $deep );
check( 'nested 20 levels untouched', $r['value'], $deep );
check( 'nested 20 levels issue', Value_Rewriter::unchangeable_issues( $r['report'] ), array( 'too_deep' ) );
check( 'nested 20 levels counted as blocked', $r['report']['blocked'], 1 );
$huge   = $wrap( $url, 6000 );
$before = memory_get_peak_usage();
$r      = run( $huge );
check( 'nested 6000 levels untouched', $r['value'], $huge );
check( 'nested 6000 levels memory bounded', memory_get_peak_usage() - $before < 8 * 1048576, true );

$utf = serialize( array( 'img' => '/wp-content/uploads/2024/05/café.jpg' ) );
$r   = run( $utf );
check( 'serialized multibyte length', $r['value'], serialize( array( 'img' => '/wp-content/uploads/2024/05/café.webp' ) ) );

// --- Reverse --------------------------------------------------------------------------------
$rev  = make_map( 'reverse', $pairs );
$rrw  = new Value_Rewriter( new Url_Matcher( 'reverse', $bases, $allowed ), $rev );
$r    = $rrw->process( '<img src="https://example.com/wp-content/uploads/2024/05/photo-png.webp"><img src="/wp-content/uploads/2024/05/photo.webp"><img src="/wp-content/uploads/2024/05/other.webp">' );
check( 'reverse', $r['value'], '<img src="https://example.com/wp-content/uploads/2024/05/photo.png"><img src="/wp-content/uploads/2024/05/photo.jpg"><img src="/wp-content/uploads/2024/05/other.webp">' );
$r = $rrw->process( serialize( array( 'u' => '/wp-content/uploads/2024/05/photo.webp' ) ) );
check( 'reverse serialized', $r['value'], serialize( array( 'u' => '/wp-content/uploads/2024/05/photo.jpg' ) ) );

// --- Encoded detection ------------------------------------------------------------------
$b64 = base64_encode( '<div><img src="https://example.com/wp-content/uploads/2024/05/photo.jpg"></div>' );
$r   = run( 'data=' . $b64 );
check( 'base64 detected', $r['report']['encoded'], true );
$gz  = base64_encode( gzencode( str_repeat( 'x', 50 ) . '/wp-content/uploads/2024/05/photo.jpg' ) );
check( 'gzip detected', Encoded_Detector::suspect( $gz, array( 'wp-content/uploads/' ), Encoded_Detector::base64_tokens( 'wp-content/uploads/' ) ), true );
check( 'plain not encoded', run( 'hello world' )['report']['encoded'], false );

// --- Keys -----------------------------------------------------------------------------------
check( 'keys plain', Url_Matcher::keys_for( '2024/05/photo', 'jpg', 'plain' ), array( '2024/05/photo.jpg' ) );
check( 'keys json', Url_Matcher::keys_for( '2024\/05\/café', 'jpg', 'json' ), array( '2024/05/café.jpg' ) );
check( 'keys url', Url_Matcher::keys_for( '2024%2F05%2Fcaf%C3%A9', 'jpg', 'url' ), array( '2024/05/café.jpg' ) );
check( 'surrogate pair', Url_Matcher::decode_unicode( '😀' ), "\xF0\x9F\x98\x80" );

// --- WebP header parsing ---------------------------------------------------------------------
$vp8x = 'RIFF' . pack( 'V', 100 ) . 'WEBP' . 'VP8X' . pack( 'V', 10 ) . "\x10\x00\x00\x00" . substr( pack( 'V', 1999 ), 0, 3 ) . substr( pack( 'V', 999 ), 0, 3 );
check( 'vp8x dims', Image_Inspector::webp_dimensions_from_bytes( $vp8x ), array( 'width' => 2000, 'height' => 1000, 'channels' => 0 ) );
check( 'mime jpeg', Image_Inspector::mime_from_bytes( "\xFF\xD8\xFF\xE0" . str_repeat( "\0", 20 ) ), 'image/jpeg' );
check( 'mime webp', Image_Inspector::mime_from_bytes( $vp8x ), 'image/webp' );

// --- Media usage: URL matching ---------------------------------------------------------------
$um    = new Url_Matcher( 'usage', $bases, $allowed );
$found = $um->find( '<img src="https://example.com/wp-content/uploads/2024/05/photo.webp"><img src="/wp-content/uploads/logo.svg"><img src="https://other.org/wp-content/uploads/2024/05/x.png"><img src="https://cdn.example.net/2024/05/c.avif">' );
check( 'usage find keys', array_column( $found, 'keys' ), array( array( '2024/05/photo.webp' ), array( 'logo.svg' ), array( '2024/05/x.png' ), array( '2024/05/c.avif' ) ) );
check( 'usage find allowed', array_column( $found, 'allowed' ), array( true, true, false, true ) );
check( 'usage find host', array_column( $found, 'host' ), array( 'example.com', '', 'other.org', 'cdn.example.net' ) );
check( 'usage json escaped', array_column( $um->find( '{"url":"https:\/\/example.com\/wp-content\/uploads\/2024\/05\/a.jpg"}' ), 'keys' ), array( array( '2024/05/a.jpg' ) ) );
check( 'usage sidecar name', array_column( $um->find( '/wp-content/uploads/2024/05/photo.jpg.webp' ), 'keys' ), array( array( '2024/05/photo.jpg.webp' ) ) );
check( 'forward ignores webp', ( new Url_Matcher( 'forward', $bases, $allowed ) )->find( '/wp-content/uploads/a.webp' ), array() );

// --- Media usage: IDs in content -------------------------------------------------------------
$acf_types = static function ( $key ) {
	return array( 'field_abc' => 'image', 'field_num' => 'number' )[ $key ] ?? '';
};
$content   = '<!-- wp:image {"id":12,"sizeSlug":"large"} --><figure><img class="wp-image-12"/></figure><!-- /wp:image -->'
	. '<!-- wp:gallery {"ids":[13,"14"],"linkTo":"none"} /-->'
	. '<!-- wp:media-text {"mediaId":15,"mediaType":"image"} --><!-- /wp:media-text -->'
	. '<!-- wp:kadence/rowlayout {"bgImgID":16,"uniqueID":"_abc123"} /-->'
	. '<!-- wp:paragraph {"id":99} /-->'
	. '[gallery ids="17, 18"] [vc_single_image image="19"] [contact-form-7 id="98"]'
	. '<!-- wp:acf/hero {"name":"acf/hero","data":{"photo":"20","_photo":"field_abc","count":"97","_count":"field_num"}} /-->';
$hits      = array();
foreach ( \WebPMigrator\Usage_Rules::content_ids( $content, $acf_types ) as $hit ) {
	$hits[] = $hit['id'] . ':' . $hit['rule'];
}
sort( $hits );
$expected = array( '12:block', '12:image_class', '13:block', '14:block', '15:block', '16:block', '17:shortcode', '18:shortcode', '19:shortcode', '20:acf' );
sort( $expected );
check( 'content ids', $hits, $expected );

// --- Media usage: IDs in meta and options ----------------------------------------------------
$rule = static function ( string $key ) {
	foreach ( \WebPMigrator\Usage_Rules::default_rules() as $r ) {
		if ( $r['key'] === $key ) {
			return $r;
		}
	}
	return null;
};
$ids  = static function ( array $hits ) {
	$out = array_column( $hits, 'id' );
	sort( $out );
	return $out;
};
$mods = serialize( array( 'custom_logo' => 21, 'header_image_data' => (object) array( 'attachment_id' => 22, 'url' => 'x' ), 'nav_menu_locations' => array( 'primary' => 5 ) ) );
check( 'theme mods ids', $ids( \WebPMigrator\Usage_Rules::apply( $rule( 'theme_mods_*' ), $mods ) ), array( 21, 22 ) );
$gallery = serialize( array( 2 => array( 'ids' => array( 23, '24' ), 'title' => '' ), '_multiwidget' => 1 ) );
check( 'gallery widget ids', $ids( \WebPMigrator\Usage_Rules::apply( $rule( 'widget_media_gallery' ), $gallery ) ), array( 23, 24 ) );
check( 'featured image', \WebPMigrator\Usage_Rules::apply( $rule( '_thumbnail_id' ), '42' ), array( array( 'id' => 42, 'rule' => 'featured_image' ) ) );
check( 'featured image not numeric', \WebPMigrator\Usage_Rules::apply( $rule( '_thumbnail_id' ), 'abc' ), array() );
$elementor = '[{"settings":{"image":{"url":"https:\/\/example.com\/a.jpg","id":25,"source":"library"},"gallery":[{"id":26,"url":"x"},{"id":"27","url":"y"}],"other":{"id":99}}}]';
check( 'elementor media objects', $ids( \WebPMigrator\Usage_Rules::apply( $rule( '_elementor_data' ), $elementor ) ), array( 25, 26, 27 ) );
check( 'product gallery csv', $ids( \WebPMigrator\Usage_Rules::apply( $rule( '_product_image_gallery' ), '30, 31,,32' ) ), array( 30, 31, 32 ) );
check( 'csv rejects text', \WebPMigrator\Usage_Rules::csv_ids( 'abc' ), array() );
check( 'acf gallery value', \WebPMigrator\Usage_Rules::acf_value_ids( serialize( array( '33', '34' ) ) ), array( 33, 34 ) );
check( 'acf image value', \WebPMigrator\Usage_Rules::acf_value_ids( '35' ), array( 35 ) );
check( 'acf field type', \WebPMigrator\Usage_Rules::acf_field_type( serialize( array( 'type' => 'gallery', 'name' => 'x' ) ) ), 'gallery' );
check( 'rule prefix match', \WebPMigrator\Usage_Rules::key_matches( 'theme_mods_*', 'theme_mods_astra' ), true );

// --- Media usage: variants and contexts -------------------------------------------------------
check( 'variant size', \WebPMigrator\Usage_Rules::variant_keys( '2024/05/photo-300x200.jpg' ), array( '2024/05/photo.jpg' ) );
check( 'variant scaled size', \WebPMigrator\Usage_Rules::variant_keys( '2024/05/photo-scaled-1024x768.jpg' ), array( '2024/05/photo-scaled.jpg', '2024/05/photo.jpg' ) );
check( 'variant edited', \WebPMigrator\Usage_Rules::variant_keys( '2024/05/photo-e1700000000000-300x200.png' ), array( '2024/05/photo-e1700000000000.png', '2024/05/photo.png' ) );
check( 'variant sidecar', \WebPMigrator\Usage_Rules::variant_keys( 'a/photo.jpg.webp' ), array( 'a/photo.jpg' ) );
check( 'variant none', \WebPMigrator\Usage_Rules::variant_keys( 'photo.jpg' ), array() );
check( 'context revision', \WebPMigrator\Usage_Rules::post_context( 'revision', 'inherit' ), 'revision' );
check( 'context draft', \WebPMigrator\Usage_Rules::post_context( 'post', 'draft' ), 'draft' );
check( 'context private is live', \WebPMigrator\Usage_Rules::post_context( 'post', 'private' ), 'live' );
check( 'context trash', \WebPMigrator\Usage_Rules::post_context( 'page', 'trash' ), 'trash' );
check( 'context inactive theme', \WebPMigrator\Usage_Rules::option_context( 'theme_mods_old', array( 'astra' ) ), 'inactive' );
check( 'context active theme', \WebPMigrator\Usage_Rules::option_context( 'theme_mods_astra', array( 'astra' ) ), 'live' );
check( 'context transient', \WebPMigrator\Usage_Rules::option_context( '_transient_x', array() ), 'derived' );
check( 'context spam comment', \WebPMigrator\Usage_Rules::comment_context( 'spam' ), 'trash' );
check( 'derived meta prefix', \WebPMigrator\Usage_Rules::is_derived_meta( '_oembed_abc' ), true );

// --- Media usage: map with variant fallback ---------------------------------------------------
$umap  = new \WebPMigrator\Usage_Map( 1 );
$cache = ( new ReflectionClass( \WebPMigrator\Usage_Map::class ) )->getProperty( 'cache' );
$cache->setAccessible( true );
$cache->setValue(
	$umap,
	array(
		'2024/05/photo.jpg'          => array( array( 'file_id' => 5, 'attachment_id' => 100, 'variant' => false ) ),
		'2024/05/stray.jpg'          => array( array( 'file_id' => 6, 'attachment_id' => 0, 'variant' => false ) ),
		'2024/05/photo-1024x768.jpg' => array(),
		'2024/05/stray-150x150.jpg'  => array(),
	)
);
check( 'map exact', $umap->resolve( '2024/05/photo.jpg' ), array( array( 'file_id' => 5, 'attachment_id' => 100, 'variant' => false ) ) );
check( 'map variant', $umap->resolve( '2024/05/photo-1024x768.jpg' ), array( array( 'file_id' => 5, 'attachment_id' => 100, 'variant' => true ) ) );
check( 'map no variant of stray file', $umap->resolve( '2024/05/stray-150x150.jpg' ), array() );

// --- Media usage: removal input ---------------------------------------------------------------
check( 'clean ids', \WebPMigrator\Usage_Cleanup::clean_ids( array( '3', 'x', 0, -2, 3, '7' ) ), array( 3, 7 ) );
check( 'clean ids capped', count( \WebPMigrator\Usage_Cleanup::clean_ids( range( 1, 5000 ) ) ), \WebPMigrator\Usage_Cleanup::MAX_IDS );

check( 'clean views keep order and whitelist', \WebPMigrator\Usage_Cleanup::clean_views( array( 'stray', 'bogus', 'used', 'unused' ) ), array( 'unused', 'stray' ) );
check( 'clean views none', \WebPMigrator\Usage_Cleanup::clean_views( array( 'all', 'weak' ) ), array() );
check(
	'views where: images only',
	\WebPMigrator\Usage_Store::views_where( 7, array( 'unused' ) ),
	array( "scan_id = %d AND is_primary = 1 AND ((attachment_id > 0 AND status = 'unused'))", array( 7 ) )
);
check(
	'views where: images and stray files',
	\WebPMigrator\Usage_Store::views_where( 7, array( 'unused', 'stray' ) ),
	array( "scan_id = %d AND is_primary = 1 AND ((attachment_id > 0 AND status = 'unused') OR (attachment_id = 0 AND status = 'unused'))", array( 7 ) )
);
foreach ( array( 'unused', 'weak', 'used', 'all' ) as $library_view ) {
	check( "view $library_view is Media Library only", 0 === strpos( \WebPMigrator\Usage_Store::VIEWS[ $library_view ], 'attachment_id > 0' ), true );
}
foreach ( array( 'stray', 'stray_weak', 'stray_used', 'stray_all' ) as $stray_view ) {
	check( "view $stray_view is stray files only", 0 === strpos( \WebPMigrator\Usage_Store::VIEWS[ $stray_view ], 'attachment_id = 0' ), true );
}

echo "\n$count checks, $fails failed\n";
exit( $fails ? 1 : 0 );
