<?php
/**
 * Pure parsing rules for the media usage scan (no database access).
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Finds attachment IDs in stored values and classifies where a value lives.
 *
 * Values are never unserialized or JSON-decoded: IDs are read with patterns,
 * the same way the rest of the plugin treats scanned data.
 */
final class Usage_Rules {

	/** Image extensions recognized in URLs and on disk (regex alternation). */
	const IMAGE_EXT_ALT = 'jpe?g|png|gif|webp|avif|svg|bmp|ico|tiff?|heic|heif';

	/** Contexts that count as "in use". Everything else is a weak use. */
	const LIVE = 'live';

	/** Post statuses that are not (yet) visible on the site. */
	const DRAFT_STATUSES = array( 'draft', 'pending', 'auto-draft' );

	/** Core blocks and the attributes that hold attachment IDs. */
	const CORE_BLOCK_ATTRS = array(
		'image'      => array( 'id' ),
		'cover'      => array( 'id' ),
		'media-text' => array( 'mediaId' ),
		'gallery'    => array( 'ids' ),
	);

	/** Attribute names (any block) that hold attachment IDs. */
	const MEDIA_ATTR_PATTERN = '(?:[A-Za-z]*(?:[Ii]mage|[Ii]mg|[Mm]edia|[Pp]hoto|[Ll]ogo|[Bb]ackground|[Bb]g|[Ii]con|[Aa]vatar|[Tt]humbnail|[Pp]oster)[A-Za-z]*_?(?:[Ii][Dd]s?))';

	/** Shortcode attributes that hold attachment IDs. */
	const SHORTCODE_ATTRS = array( 'ids', 'include', 'image', 'images', 'image_id', 'img_id', 'img', 'attachment_id', 'bg_image', 'background_image', 'logo', 'photo' );

	/** Tables (without prefix) that only hold data derived from other tables (indexes, caches, logs). */
	const DERIVED_TABLES = array(
		'yoast_indexable',
		'yoast_indexable_hierarchy',
		'yoast_seo_links',
		'yoast_seo_meta',
		'yoast_primary_term',
		'rank_math_internal_links',
		'rank_math_internal_meta',
		'rank_math_analytics_objects',
		'litespeed_url',
		'litespeed_url_file',
		'redirection_404',
		'redirection_logs',
		'actionscheduler_actions',
		'actionscheduler_logs',
		'wpr_rocket_cache',
		'wpr_above_the_fold',
	);

	/** Meta keys holding caches. Keys ending in "*" are prefixes. */
	const DERIVED_META = array( '_elementor_css', '_elementor_element_cache', '_elementor_page_assets', '_oembed_*', '_wp_old_slug' );

	/**
	 * Default ID rules for meta and option values.
	 *
	 * Each rule: table (postmeta|termmeta|usermeta|options), key (exact name, or a prefix ending in "*"),
	 * format (int|csv|serialized|media_objects|content), keys (serialized format: array keys holding IDs),
	 * rule (label code).
	 */
	public static function default_rules(): array {
		return array(
			array( 'table' => 'postmeta', 'key' => '_thumbnail_id', 'format' => 'int', 'rule' => 'featured_image' ),
			array( 'table' => 'postmeta', 'key' => '_product_image_gallery', 'format' => 'csv', 'rule' => 'product_gallery' ),
			array( 'table' => 'postmeta', 'key' => '_elementor_data', 'format' => 'media_objects', 'rule' => 'elementor' ),
			array( 'table' => 'postmeta', 'key' => '_yoast_wpseo_opengraph-image-id', 'format' => 'int', 'rule' => 'seo_image' ),
			array( 'table' => 'postmeta', 'key' => '_yoast_wpseo_twitter-image-id', 'format' => 'int', 'rule' => 'seo_image' ),
			array( 'table' => 'postmeta', 'key' => 'rank_math_facebook_image_id', 'format' => 'int', 'rule' => 'seo_image' ),
			array( 'table' => 'postmeta', 'key' => 'rank_math_twitter_image_id', 'format' => 'int', 'rule' => 'seo_image' ),
			array( 'table' => 'termmeta', 'key' => 'thumbnail_id', 'format' => 'int', 'rule' => 'term_image' ),
			array( 'table' => 'usermeta', 'key' => 'simple_local_avatar', 'format' => 'serialized', 'keys' => array( 'media_id' ), 'rule' => 'avatar' ),
			array( 'table' => 'options', 'key' => 'site_icon', 'format' => 'int', 'rule' => 'site_icon' ),
			array( 'table' => 'options', 'key' => 'site_logo', 'format' => 'int', 'rule' => 'site_logo' ),
			array( 'table' => 'options', 'key' => 'woocommerce_placeholder_image', 'format' => 'int', 'rule' => 'placeholder_image' ),
			array( 'table' => 'options', 'key' => 'theme_mods_*', 'format' => 'serialized', 'keys' => array( 'custom_logo', 'attachment_id' ), 'rule' => 'theme_mod' ),
			array( 'table' => 'options', 'key' => 'widget_media_image', 'format' => 'serialized', 'keys' => array( 'attachment_id' ), 'rule' => 'widget' ),
			array( 'table' => 'options', 'key' => 'widget_media_gallery', 'format' => 'serialized', 'keys' => array( 'ids' ), 'rule' => 'widget' ),
			array( 'table' => 'options', 'key' => 'widget_block', 'format' => 'content', 'rule' => 'widget' ),
			array( 'table' => 'options', 'key' => 'widget_text', 'format' => 'content', 'rule' => 'widget' ),
			array( 'table' => 'options', 'key' => 'widget_custom_html', 'format' => 'content', 'rule' => 'widget' ),
			array( 'table' => 'options', 'key' => 'wpseo_social', 'format' => 'serialized', 'keys' => array( 'og_default_image_id' ), 'rule' => 'seo_image' ),
			array( 'table' => 'options', 'key' => 'wpseo_titles', 'format' => 'serialized', 'keys' => array( 'company_logo_id', 'person_logo_id', 'open_graph_frontpage_image_id' ), 'rule' => 'seo_image' ),
		);
	}

	/**
	 * Applies one rule's format to a value.
	 *
	 * @param array  $rule  Rule.
	 * @param string $value Stored value.
	 * @return array<int,array{id:int,rule:string}>
	 */
	public static function apply( array $rule, string $value ): array {
		$name = (string) $rule['rule'];
		switch ( $rule['format'] ) {
			case 'int':
				$ids = self::int_value( $value );
				break;
			case 'csv':
				$ids = self::csv_ids( $value );
				break;
			case 'serialized':
				$ids = self::serialized_ids( $value, (array) ( $rule['keys'] ?? array() ) );
				break;
			case 'media_objects':
				$ids = self::media_object_ids( $value );
				break;
			case 'content':
				$out = array();
				foreach ( self::content_ids( $value ) as $hit ) {
					$out[] = array(
						'id'   => $hit['id'],
						'rule' => $name,
					);
				}
				return $out;
			default:
				$ids = array();
		}
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = array(
				'id'   => $id,
				'rule' => $name,
			);
		}
		return $out;
	}

	/**
	 * A whole value that is a positive integer.
	 *
	 * @param string $value Value.
	 * @return int[]
	 */
	public static function int_value( string $value ): array {
		$value = trim( $value );
		return preg_match( '/^[1-9][0-9]{0,19}$/', $value ) ? array( (int) $value ) : array();
	}

	/**
	 * Comma-separated IDs.
	 *
	 * @param string $value Value.
	 * @return int[]
	 */
	public static function csv_ids( string $value ): array {
		if ( ! preg_match( '/^[\s0-9,]+$/', $value ) ) {
			return array();
		}
		$out = array();
		foreach ( explode( ',', $value ) as $part ) {
			foreach ( self::int_value( $part ) as $id ) {
				$out[] = $id;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * IDs stored under the given keys of serialized data: an integer, a numeric string,
	 * or a flat array of either.
	 *
	 * @param string   $value Serialized value.
	 * @param string[] $keys  Array keys / property names.
	 * @return int[]
	 */
	public static function serialized_ids( string $value, array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			$pattern = '/s:[0-9]+:"' . preg_quote( (string) $key, '/' ) . '";(?:i:([0-9]+);|s:[0-9]+:"([0-9]+)";|a:[0-9]+:\{([^{}]*)\})/';
			if ( ! preg_match_all( $pattern, $value, $all, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $all as $m ) {
				if ( isset( $m[3] ) && '' !== $m[3] ) {
					if ( preg_match_all( '/(?:i:[0-9]+|s:[0-9]+:"[^"]*");(?:i:([0-9]+);|s:[0-9]+:"([0-9]+)";)/', $m[3], $items, PREG_SET_ORDER ) ) {
						foreach ( $items as $item ) {
							$out[] = (int) ( '' !== ( $item[1] ?? '' ) ? $item[1] : ( $item[2] ?? 0 ) );
						}
					}
				} else {
					$out[] = (int) ( '' !== ( $m[1] ?? '' ) ? $m[1] : ( $m[2] ?? 0 ) );
				}
			}
		}
		return array_values( array_unique( array_filter( $out ) ) );
	}

	/**
	 * IDs of JSON media objects: innermost objects with both a "url" and a numeric "id"
	 * (Elementor, many page builders and block attributes).
	 *
	 * @param string $json JSON text.
	 * @return int[]
	 */
	public static function media_object_ids( string $json ): array {
		if ( false === strpos( $json, '"id"' ) || ! preg_match_all( '/\{[^{}]*\}/', $json, $objects ) ) {
			return array();
		}
		$out = array();
		foreach ( $objects[0] as $object ) {
			if ( false === strpos( $object, '"url"' ) ) {
				continue;
			}
			if ( preg_match( '/"id"\s*:\s*"?([1-9][0-9]{0,19})"?\s*[,}]/', $object, $m ) ) {
				$out[] = (int) $m[1];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * IDs in post content: wp-image-N classes, block attributes, shortcodes and ACF blocks.
	 *
	 * @param string        $text      Content.
	 * @param callable|null $acf_type  Optional: field key => ACF field type ('' if unknown).
	 * @return array<int,array{id:int,rule:string}>
	 */
	public static function content_ids( string $text, ?callable $acf_type = null ): array {
		$out = array();
		if ( false !== strpos( $text, 'wp-image-' ) && preg_match_all( '/\bwp-image-([1-9][0-9]{0,19})\b/', $text, $all ) ) {
			foreach ( $all[1] as $id ) {
				$out[] = array(
					'id'   => (int) $id,
					'rule' => 'image_class',
				);
			}
		}
		if ( false !== strpos( $text, '<!-- wp:' ) && preg_match_all( '/<!--\s+wp:([a-z0-9-]+(?:\/[a-z0-9-]+)?)\s+(\{.*?\})\s*\/?-->/s', $text, $blocks, PREG_SET_ORDER ) ) {
			foreach ( $blocks as $block ) {
				foreach ( self::block_ids( $block[1], $block[2], $acf_type ) as $hit ) {
					$out[] = $hit;
				}
			}
		}
		if ( false !== strpos( $text, '[' ) && preg_match_all( '/\[([A-Za-z][\w-]*)\s([^\[\]]*)\]/', $text, $codes, PREG_SET_ORDER ) ) {
			$attrs = implode( '|', array_map( 'preg_quote', self::SHORTCODE_ATTRS ) );
			foreach ( $codes as $code ) {
				if ( ! preg_match_all( '/(?<![\w-])(?:' . $attrs . ')\s*=\s*(?:"([0-9,\s]+)"|\'([0-9,\s]+)\'|([0-9][0-9,]*))(?=[\s\]\/]|$)/', $code[2], $found, PREG_SET_ORDER ) ) {
					continue;
				}
				foreach ( $found as $f ) {
					$list = (string) ( $f[1] ?? '' ) . (string) ( $f[2] ?? '' ) . (string) ( $f[3] ?? '' );
					foreach ( self::csv_ids( $list ) as $id ) {
						$out[] = array(
							'id'   => $id,
							'rule' => 'shortcode',
						);
					}
				}
			}
		}
		return self::unique_hits( $out );
	}

	/**
	 * IDs in one block's attributes.
	 *
	 * @param string        $name     Block name (core blocks have no namespace).
	 * @param string        $attrs    Attribute JSON.
	 * @param callable|null $acf_type Field key => ACF field type.
	 * @return array<int,array{id:int,rule:string}>
	 */
	public static function block_ids( string $name, string $attrs, ?callable $acf_type = null ): array {
		$out  = array();
		$core = 0 === strpos( $name, 'core/' ) ? substr( $name, 5 ) : $name;
		$keys = array();
		if ( false === strpos( $core, '/' ) && isset( self::CORE_BLOCK_ATTRS[ $core ] ) ) {
			$keys = self::CORE_BLOCK_ATTRS[ $core ];
		}
		$pattern = '/"(' . ( $keys ? implode( '|', array_map( 'preg_quote', $keys ) ) . '|' : '' ) . self::MEDIA_ATTR_PATTERN . ')"\s*:\s*(\[[^\[\]]*\]|"[1-9][0-9]{0,19}"|[1-9][0-9]{0,19})/';
		if ( preg_match_all( $pattern, $attrs, $all, PREG_SET_ORDER ) ) {
			foreach ( $all as $m ) {
				foreach ( self::json_number_list( $m[2] ) as $id ) {
					$out[] = array(
						'id'   => $id,
						'rule' => 'block',
					);
				}
			}
		}
		foreach ( self::media_object_ids( $attrs ) as $id ) {
			$out[] = array(
				'id'   => $id,
				'rule' => 'block',
			);
		}
		if ( null !== $acf_type && false !== strpos( $attrs, '"_' ) && preg_match_all( '/"_([A-Za-z0-9_-]+)"\s*:\s*"(field_[A-Za-z0-9_]+)"/', $attrs, $refs, PREG_SET_ORDER ) ) {
			foreach ( $refs as $ref ) {
				if ( ! self::is_acf_media_type( (string) $acf_type( $ref[2] ) ) ) {
					continue;
				}
				if ( preg_match( '/"' . preg_quote( $ref[1], '/' ) . '"\s*:\s*(\[[^\[\]]*\]|"[1-9][0-9]{0,19}"|[1-9][0-9]{0,19})/', $attrs, $m ) ) {
					foreach ( self::json_number_list( $m[1] ) as $id ) {
						$out[] = array(
							'id'   => $id,
							'rule' => 'acf',
						);
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Numbers in a JSON scalar or flat array ("12", 12, [12,"13"]).
	 *
	 * @param string $json JSON fragment.
	 * @return int[]
	 */
	public static function json_number_list( string $json ): array {
		if ( ! preg_match_all( '/(?<![0-9.])"?([1-9][0-9]{0,19})"?(?![0-9.])/', $json, $all ) ) {
			return array();
		}
		return array_values( array_unique( array_map( 'intval', $all[1] ) ) );
	}

	/**
	 * ACF field types that store attachment IDs.
	 *
	 * @param string $type Field type.
	 */
	public static function is_acf_media_type( string $type ): bool {
		return in_array( $type, array( 'image', 'gallery', 'file', 'image_aspect_ratio_crop', 'focal_point' ), true );
	}

	/**
	 * Field type from the serialized settings of an acf-field post.
	 *
	 * @param string $post_content Serialized field settings.
	 */
	public static function acf_field_type( string $post_content ): string {
		return preg_match( '/s:4:"type";s:[0-9]+:"([a-z0-9_]+)";/', $post_content, $m ) ? $m[1] : '';
	}

	/**
	 * IDs in an ACF field value.
	 *
	 * @param string $value Value (an ID, or a serialized list of IDs for galleries).
	 * @return int[]
	 */
	public static function acf_value_ids( string $value ): array {
		$single = self::int_value( $value );
		if ( $single ) {
			return $single;
		}
		if ( 0 !== strpos( $value, 'a:' ) ) {
			return array();
		}
		if ( ! preg_match_all( '/i:[0-9]+;(?:s:[0-9]+:"([1-9][0-9]{0,19})";|i:([1-9][0-9]{0,19});)/', $value, $all, PREG_SET_ORDER ) ) {
			return array();
		}
		$out = array();
		foreach ( $all as $m ) {
			$out[] = (int) ( '' !== ( $m[1] ?? '' ) ? $m[1] : ( $m[2] ?? 0 ) );
		}
		return array_values( array_unique( array_filter( $out ) ) );
	}

	/**
	 * Other names a referenced file may have when it is not in the inventory:
	 * the full-size file of a size (-300x200), of a scaled/rotated image, of an edited
	 * image (-e1700000000000), and the original of a sidecar (photo.jpg.webp).
	 *
	 * @param string $rel Relative path.
	 * @return string[]
	 */
	public static function variant_keys( string $rel ): array {
		$out = array();
		if ( preg_match( '/^(.+\.(?:jpe?g|png|gif))\.(?:webp|avif)$/i', $rel, $m ) ) {
			$out[] = $m[1];
		}
		if ( ! preg_match( '/^(.*[^\/])(\.[A-Za-z0-9]+)$/', $rel, $m ) ) {
			return $out;
		}
		$stem = $m[1];
		$ext  = $m[2];
		$base = (string) preg_replace( '/-[0-9]{1,5}x[0-9]{1,5}$/', '', $stem );
		$c1   = (string) preg_replace( '/-(?:scaled|rotated)$/', '', $base );
		$c2   = (string) preg_replace( '/-e[0-9]{13}$/', '', $c1 );
		foreach ( array( $base, $c1, $c2 ) as $candidate ) {
			if ( $candidate !== $stem && '' !== $candidate && '/' !== substr( $candidate, -1 ) ) {
				$out[] = $candidate . $ext;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Context of a post row.
	 *
	 * @param string $type   Post type.
	 * @param string $status Post status.
	 */
	public static function post_context( string $type, string $status ): string {
		if ( 'revision' === $type ) {
			return 'revision';
		}
		if ( 'trash' === $status ) {
			return 'trash';
		}
		if ( in_array( $status, self::DRAFT_STATUSES, true ) ) {
			return 'draft';
		}
		return self::LIVE;
	}

	/**
	 * Context of a comment row.
	 *
	 * @param string $approved comment_approved value.
	 */
	public static function comment_context( string $approved ): string {
		if ( in_array( $approved, array( 'trash', 'spam', 'post-trashed' ), true ) ) {
			return 'trash';
		}
		return '0' === $approved ? 'draft' : self::LIVE;
	}

	/**
	 * Context of an option.
	 *
	 * @param string   $name   Option name.
	 * @param string[] $themes Active theme stylesheet and template.
	 */
	public static function option_context( string $name, array $themes ): string {
		if ( 0 === strpos( $name, '_transient_' ) || 0 === strpos( $name, '_site_transient_' ) ) {
			return 'derived';
		}
		if ( 0 === strpos( $name, 'theme_mods_' ) && ! in_array( substr( $name, 11 ), $themes, true ) ) {
			return 'inactive';
		}
		return self::LIVE;
	}

	/**
	 * Whether a meta key holds a cache.
	 *
	 * @param string $key Meta key.
	 */
	public static function is_derived_meta( string $key ): bool {
		foreach ( self::DERIVED_META as $pattern ) {
			if ( '*' === substr( $pattern, -1 ) ? 0 === strpos( $key, substr( $pattern, 0, -1 ) ) : $key === $pattern ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a rule key (exact, or prefix ending in "*") matches a name.
	 *
	 * @param string $pattern Rule key.
	 * @param string $name    Meta key or option name.
	 */
	public static function key_matches( string $pattern, string $name ): bool {
		return '*' === substr( $pattern, -1 ) ? 0 === strpos( $name, substr( $pattern, 0, -1 ) ) : $name === $pattern;
	}

	/**
	 * Removes duplicate id+rule pairs.
	 *
	 * @param array $hits Hits.
	 */
	private static function unique_hits( array $hits ): array {
		$seen = array();
		$out  = array();
		foreach ( $hits as $hit ) {
			$key = $hit['id'] . ':' . $hit['rule'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $hit;
		}
		return $out;
	}
}
