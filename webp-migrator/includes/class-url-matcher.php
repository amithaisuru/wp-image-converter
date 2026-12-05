<?php
/**
 * Finds and rewrites upload URLs in text, in several encodings.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * A reference counts only when the relative path follows an uploads URL path
 * (from wp_upload_dir() plus extra bases). Matching is scheme-agnostic and
 * recognizes plain, JSON-escaped, double-escaped, URL-encoded and \uXXXX forms.
 * The extension must end at a boundary and the full relative path is looked up,
 * so photo.jpg.webp, photo.jpgx and myphoto.jpg never match photo.jpg.
 * Replacement swaps only the trailing suffix, so no decoding/re-encoding is needed.
 */
final class Url_Matcher {

	const SEPARATORS = array(
		'plain' => '/',
		'json'  => '\\/',
		'json2' => '\\\\/',
		'json3' => '\\\\\\/',
		'url'   => '%2F',
	);

	const SEGMENT = '(?:[A-Za-z0-9._~@+!$\-]|[\x80-\xFF]|%(?!2[Ff])[0-9A-Fa-f]{2}|\\\\{1,3}u[0-9A-Fa-f]{4})';

	/**
	 * Direction.
	 *
	 * @var string
	 */
	private $direction;

	/**
	 * Extension alternation.
	 *
	 * @var string
	 */
	private $ext_alt;

	/**
	 * Compiled patterns.
	 *
	 * @var array<int,array{pass:string,regex:string}>
	 */
	private $patterns = array();

	/**
	 * Allowed hosts (lowercase => true).
	 *
	 * @var array
	 */
	private $allowed = array();

	/**
	 * Plain substrings, one of which must be present for any match.
	 *
	 * @var string[]
	 */
	private $tokens = array();

	/**
	 * Base paths without leading slash, for encoded-content detection.
	 *
	 * @var string[]
	 */
	private $needles = array();

	/**
	 * Base64 tokens of the needles.
	 *
	 * @var string[]
	 */
	private $b64_tokens = array();

	/**
	 * Constructor.
	 *
	 * @param string     $direction forward (match jpg/png/gif), reverse (match webp) or usage (match every image type).
	 * @param array|null $bases     Optional bases (tests); defaults to site bases.
	 * @param array|null $allowed   Optional allowed hosts (tests).
	 */
	public function __construct( string $direction, ?array $bases = null, ?array $allowed = null ) {
		$this->direction = $direction;
		if ( 'usage' === $direction ) {
			$this->ext_alt = Usage_Rules::IMAGE_EXT_ALT;
		} else {
			$this->ext_alt = 'reverse' === $direction ? 'webp' : 'jpe?g|png|gif';
		}
		$this->allowed   = null === $allowed ? self::allowed_hosts() : $allowed;
		$this->build( null === $bases ? self::site_bases() : $bases );
	}

	/**
	 * Uploads URL bases: the site's own plus extra CDN/old-domain bases.
	 *
	 * @return array<int,array{host:string,path:string}>
	 */
	public static function site_bases(): array {
		$up    = wp_upload_dir( null, false );
		$urls  = array_merge( array( (string) $up['baseurl'] ), (array) Settings::get( 'extra_bases' ) );
		$bases = array();
		foreach ( $urls as $url ) {
			$parts = wp_parse_url( (string) $url );
			if ( ! is_array( $parts ) ) {
				continue;
			}
			$path = isset( $parts['path'] ) ? '/' . trim( (string) $parts['path'], '/' ) : '';
			if ( '/' === $path ) {
				$path = '';
			}
			$bases[] = array(
				'host' => isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '',
				'path' => $path,
			);
		}
		return $bases;
	}

	/**
	 * Hosts whose URLs may be rewritten: this site (with and without www),
	 * extra bases and the user allowlist.
	 */
	public static function allowed_hosts(): array {
		$up    = wp_upload_dir( null, false );
		$hosts = array();
		foreach ( array_merge( array( home_url(), site_url(), (string) $up['baseurl'] ), (array) Settings::get( 'extra_bases' ) ) as $url ) {
			$host = wp_parse_url( (string) $url, PHP_URL_HOST );
			if ( is_string( $host ) && '' !== $host ) {
				$hosts[] = strtolower( $host );
			}
		}
		foreach ( (array) Settings::get( 'allowed_hosts' ) as $host ) {
			$hosts[] = strtolower( (string) $host );
		}
		$out = array();
		foreach ( $hosts as $host ) {
			$out[ $host ] = true;
			if ( 0 === strpos( $host, 'www.' ) ) {
				$out[ substr( $host, 4 ) ] = true;
			} else {
				$out[ 'www.' . $host ] = true;
			}
		}
		return $out;
	}

	/**
	 * Compiles the patterns.
	 *
	 * @param array $bases Bases.
	 */
	private function build( array $bases ): void {
		$paths       = array();
		$empty_hosts = array();
		foreach ( $bases as $base ) {
			if ( '' === $base['path'] ) {
				if ( '' !== $base['host'] ) {
					$empty_hosts[ $base['host'] ] = true;
					$this->allowed[ $base['host'] ] = true;
				}
				continue;
			}
			$paths[ strtolower( $base['path'] ) ] = $base['path'];
		}
		$paths = array_values( $paths );
		usort(
			$paths,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		foreach ( array_keys( self::SEPARATORS ) as $pass ) {
			if ( $paths ) {
				$this->patterns[] = array(
					'pass'  => $pass,
					'regex' => $this->path_regex( $pass, $paths ),
				);
			}
			if ( $empty_hosts ) {
				$this->patterns[] = array(
					'pass'  => $pass,
					'regex' => $this->host_regex( $pass, array_keys( $empty_hosts ) ),
				);
			}
		}
		foreach ( $paths as $path ) {
			$segments       = explode( '/', trim( $path, '/' ) );
			$this->tokens[] = (string) end( $segments );
			$needle         = trim( $path, '/' ) . '/';
			$this->needles[] = $needle;
			foreach ( Encoded_Detector::base64_tokens( $needle ) as $token ) {
				$this->b64_tokens[] = $token;
			}
		}
		foreach ( array_keys( $empty_hosts ) as $host ) {
			$this->tokens[] = $host;
		}
		$this->tokens     = array_values( array_unique( array_filter( $this->tokens ) ) );
		$this->b64_tokens = array_values( array_unique( $this->b64_tokens ) );
	}

	/**
	 * Separator regex for a pass.
	 *
	 * @param string $pass Pass.
	 */
	private static function sep( string $pass ): string {
		return 'url' === $pass ? '%2[Ff]' : preg_quote( self::SEPARATORS[ $pass ], '#' );
	}

	/**
	 * Relative-path + extension tail of a pattern.
	 *
	 * @param string $s Separator regex.
	 */
	private function tail( string $s ): string {
		$seg = self::SEGMENT;
		return $s . '(?P<rel>(?:' . $seg . '+' . $s . ')*' . $seg . '+?)\.(?P<ext>' . $this->ext_alt . ')(?![A-Za-z0-9_.\-])';
	}

	/**
	 * Pattern for bases with a path: optional scheme+host prefix, or a relative path
	 * that is not preceded by another path character.
	 *
	 * @param string   $pass  Pass.
	 * @param string[] $paths Base paths.
	 */
	private function path_regex( string $pass, array $paths ): string {
		$s     = self::sep( $pass );
		$colon = '(?::|%3[Aa])';
		$host  = '(?P<host>[A-Za-z0-9](?:[A-Za-z0-9.\-]*[A-Za-z0-9])?(?:' . $colon . '[0-9]{1,5})?)';
		$alts  = array();
		foreach ( $paths as $path ) {
			$encoded = array();
			foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
				$encoded[] = preg_quote( 'url' === $pass ? rawurlencode( $segment ) : $segment, '#' );
			}
			$alts[] = $s . implode( $s, $encoded );
		}
		$prefix     = '(?:https?' . $colon . ')?' . $s . $s . $host;
		$lookbehind = '(?<![A-Za-z0-9._~%\-/\\\\:])';
		return '#(?:' . $prefix . '|' . $lookbehind . ')(?P<base>' . implode( '|', $alts ) . ')' . $this->tail( $s ) . '#i';
	}

	/**
	 * Pattern for bases without a path (a CDN host mapped to the uploads root): host required.
	 *
	 * @param string   $pass  Pass.
	 * @param string[] $hosts Hosts.
	 */
	private function host_regex( string $pass, array $hosts ): string {
		$s     = self::sep( $pass );
		$colon = '(?::|%3[Aa])';
		$alts  = array();
		foreach ( $hosts as $host ) {
			$alts[] = preg_quote( $host, '#' );
		}
		return '#(?<![A-Za-z0-9.\-])(?:https?' . $colon . ')?' . $s . $s . '(?P<host>(?:' . implode( '|', $alts ) . ')(?:' . $colon . '[0-9]{1,5})?)' . $this->tail( $s ) . '#i';
	}

	/**
	 * Substrings for SQL LIKE prefiltering.
	 *
	 * @param bool $with_encoded Include base64/gzip hints.
	 */
	public function like_tokens( bool $with_encoded = false ): array {
		$tokens = $this->tokens;
		if ( $with_encoded ) {
			$tokens   = array_merge( $tokens, $this->b64_tokens );
			$tokens[] = 'H4sI';
		}
		return array_values( array_unique( $tokens ) );
	}

	/**
	 * Cheap check before running regexes.
	 *
	 * @param string $text Text.
	 */
	public function might_contain( string $text ): bool {
		foreach ( $this->tokens as $token ) {
			if ( false !== stripos( $text, $token ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a pass can possibly match the text.
	 *
	 * @param string $pass Pass.
	 * @param string $text Text.
	 */
	private static function pass_applies( string $pass, string $text ): bool {
		switch ( $pass ) {
			case 'plain':
				return false !== strpos( $text, '/' );
			case 'url':
				return false !== stripos( $text, '%2f' );
			default:
				return false !== strpos( $text, self::SEPARATORS[ $pass ] );
		}
	}

	/**
	 * Candidate lookup keys found in a text (for batch prefetching).
	 *
	 * @param string $text Text.
	 */
	public function collect_keys( string $text ): array {
		if ( ! $this->might_contain( $text ) ) {
			return array();
		}
		$keys = array();
		foreach ( $this->patterns as $pattern ) {
			if ( ! self::pass_applies( $pattern['pass'], $text ) ) {
				continue;
			}
			if ( preg_match_all( $pattern['regex'], $text, $all, PREG_SET_ORDER ) ) {
				foreach ( $all as $m ) {
					foreach ( self::keys_for( $m['rel'], $m['ext'], $pattern['pass'] ) as $key ) {
						$keys[] = $key;
					}
				}
			}
		}
		return $keys;
	}

	/**
	 * Every reference in a text, without resolving it: lookup keys, the host as written
	 * ('' for relative URLs) and whether that host is this site's.
	 *
	 * @param string $text Text.
	 * @return array<int,array{keys:string[],host:string,allowed:bool}>
	 */
	public function find( string $text ): array {
		if ( ! $this->might_contain( $text ) ) {
			return array();
		}
		$out = array();
		foreach ( $this->patterns as $pattern ) {
			if ( ! self::pass_applies( $pattern['pass'], $text ) ) {
				continue;
			}
			if ( ! preg_match_all( $pattern['regex'], $text, $all, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $all as $m ) {
				$host  = isset( $m['host'] ) ? (string) $m['host'] : '';
				$out[] = array(
					'keys'    => self::keys_for( $m['rel'], $m['ext'], $pattern['pass'] ),
					'host'    => '' === $host ? '' : self::normalize_host( $host ),
					'allowed' => '' === $host || $this->host_allowed( $host ),
				);
			}
		}
		return $out;
	}

	/**
	 * Rewrites all resolvable references in a text and updates the report.
	 *
	 * @param string        $text   Text.
	 * @param Reference_Map $map    Map.
	 * @param array         $report Report (by reference).
	 */
	public function rewrite( string $text, Reference_Map $map, array &$report ): string {
		if ( ! $this->might_contain( $text ) ) {
			return $text;
		}
		foreach ( $this->patterns as $pattern ) {
			$pass = $pattern['pass'];
			if ( ! self::pass_applies( $pass, $text ) ) {
				continue;
			}
			$out = preg_replace_callback(
				$pattern['regex'],
				function ( $m ) use ( $pass, $map, &$report ) {
					return $this->replace_match( $m, $pass, $map, $report );
				},
				$text
			);
			if ( null === $out ) {
				$report['issues']['regex_error'] = true;
				continue;
			}
			$text = $out;
		}
		return $text;
	}

	/**
	 * Handles one match.
	 *
	 * @param array         $m      Match.
	 * @param string        $pass   Pass.
	 * @param Reference_Map $map    Map.
	 * @param array         $report Report.
	 */
	private function replace_match( array $m, string $pass, Reference_Map $map, array &$report ): string {
		$full = $m[0];
		$host = isset( $m['host'] ) ? (string) $m['host'] : '';
		$hit  = null;
		foreach ( self::keys_for( $m['rel'], $m['ext'], $pass ) as $key ) {
			$hit = $map->get( $key );
			if ( $hit ) {
				break;
			}
		}
		if ( ! $hit ) {
			return $full;
		}
		$aid = (int) $hit['attachment_id'];
		if ( '' !== $host && ! $this->host_allowed( $host ) ) {
			$normalized                       = self::normalize_host( $host );
			$report['foreign'][ $normalized ] = ( $report['foreign'][ $normalized ] ?? 0 ) + 1;
			return $full;
		}
		$from = (string) $hit['from'];
		$len  = strlen( $from );
		if ( strlen( $full ) <= $len || 0 !== strcasecmp( substr( $full, -$len ), $from ) ) {
			++$report['blocked'];
			$report['blocked_attachments'][ $aid ] = ( $report['blocked_attachments'][ $aid ] ?? 0 ) + 1;
			$report['issues']['suffix_mismatch']   = true;
			return $full;
		}
		++$report['count'];
		$report['attachments'][ $aid ] = ( $report['attachments'][ $aid ] ?? 0 ) + 1;
		return substr( $full, 0, -$len ) . $hit['to'];
	}

	/**
	 * Canonical relative-path keys for a matched relative part.
	 *
	 * @param string $rel  Encoded relative part (without extension).
	 * @param string $ext  Extension as matched.
	 * @param string $pass Pass.
	 */
	public static function keys_for( string $rel, string $ext, string $pass ): array {
		if ( 'url' === $pass ) {
			$rel = (string) preg_replace( '#%2F#i', '/', $rel );
		} elseif ( 'plain' !== $pass ) {
			$rel = str_replace( self::SEPARATORS[ $pass ], '/', $rel );
		}
		$rel = self::decode_unicode( $rel );
		if ( 'url' === $pass ) {
			$rel = rawurldecode( $rel );
		}
		$keys = array( $rel . '.' . $ext );
		if ( 'url' !== $pass && false !== strpos( $rel, '%' ) ) {
			$keys[] = rawurldecode( $rel ) . '.' . $ext;
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Decodes \uXXXX escapes (with 1–3 backslashes), including surrogate pairs.
	 *
	 * @param string $s Text.
	 */
	public static function decode_unicode( string $s ): string {
		if ( false === strpos( $s, '\\' ) ) {
			return $s;
		}
		$s = (string) preg_replace_callback(
			'#\\\\{1,3}u([dD][89abAB][0-9a-fA-F]{2})\\\\{1,3}u([dD][c-fC-F][0-9a-fA-F]{2})#',
			static function ( $m ) {
				$cp = 0x10000 + ( ( hexdec( $m[1] ) - 0xD800 ) << 10 ) + ( hexdec( $m[2] ) - 0xDC00 );
				return self::utf8( (int) $cp );
			},
			$s
		);
		return (string) preg_replace_callback(
			'#\\\\{1,3}u([0-9a-fA-F]{4})#',
			static function ( $m ) {
				return self::utf8( (int) hexdec( $m[1] ) );
			},
			$s
		);
	}

	/**
	 * UTF-8 encoding of a code point (no mbstring dependency).
	 *
	 * @param int $cp Code point.
	 */
	private static function utf8( int $cp ): string {
		if ( $cp < 0x80 ) {
			return chr( $cp );
		}
		if ( $cp < 0x800 ) {
			return chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		if ( $cp < 0x10000 ) {
			return chr( 0xE0 | ( $cp >> 12 ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		return chr( 0xF0 | ( $cp >> 18 ) ) . chr( 0x80 | ( ( $cp >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}

	/**
	 * Lower-cased, URL-decoded host.
	 *
	 * @param string $host Host as matched.
	 */
	private static function normalize_host( string $host ): string {
		return strtolower( rawurldecode( $host ) );
	}

	/**
	 * Whether a matched host is allowed (with or without its port).
	 *
	 * @param string $host Host.
	 */
	public function host_allowed( string $host ): bool {
		$host = self::normalize_host( $host );
		if ( isset( $this->allowed[ $host ] ) ) {
			return true;
		}
		$bare = (string) preg_replace( '/:[0-9]+$/', '', $host );
		return isset( $this->allowed[ $bare ] );
	}

	/**
	 * Whether a value looks like base64/compressed content containing old upload URLs.
	 *
	 * @param string $value Value.
	 */
	public function maybe_encoded( string $value ): bool {
		if ( 'forward' !== $this->direction || ! $this->needles ) {
			return false;
		}
		return Encoded_Detector::suspect( $value, $this->needles, $this->b64_tokens );
	}
}
