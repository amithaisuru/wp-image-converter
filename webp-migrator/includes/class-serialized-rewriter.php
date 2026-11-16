<?php
/**
 * Tokenizer for PHP-serialized data.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites string values inside serialized data and recomputes their byte lengths.
 * Never calls unserialize(), never instantiates objects, never changes class names
 * or array/property keys. Handles nested serialized strings. C: custom payloads,
 * S: escaped strings and E: enums are copied verbatim; references inside them are
 * reported through the opaque callback. Corrupt input returns null (no change).
 */
final class Serialized_Rewriter {

	const MAX_DEPTH = 64;

	/** Serialized strings nested inside serialized strings. Real data uses 1-3 levels. */
	const MAX_NESTED = 8;

	/**
	 * Nesting level of this parser (0 = the cell itself).
	 *
	 * @var int
	 */
	private $nested = 0;

	/**
	 * Input.
	 *
	 * @var string
	 */
	private $s = '';

	/**
	 * Input length.
	 *
	 * @var int
	 */
	private $len = 0;

	/**
	 * Callback for plain string values: function( string ): string.
	 *
	 * @var callable
	 */
	private $on_string;

	/**
	 * Callback for data that must not change: function( string ): int (reference count).
	 *
	 * @var callable
	 */
	private $on_opaque;

	/**
	 * Issue codes found (code => true).
	 *
	 * @var array
	 */
	public $issues = array();

	/**
	 * Constructor.
	 *
	 * @param callable $on_string String callback.
	 * @param callable $on_opaque Opaque callback.
	 * @param int      $nested    Nesting level (internal; 0 for the cell itself).
	 */
	public function __construct( callable $on_string, callable $on_opaque, int $nested = 0 ) {
		$this->on_string = $on_string;
		$this->on_opaque = $on_opaque;
		$this->nested    = $nested;
	}

	/**
	 * Rewrites serialized data.
	 *
	 * @param string $data Serialized data.
	 * @return string|null New data, or null when the input is corrupt.
	 */
	public function rewrite( string $data ): ?string {
		$this->s   = $data;
		$this->len = strlen( $data );
		$pos       = 0;
		try {
			// is_serialized() tolerates surrounding whitespace.
			while ( $pos < $this->len && ctype_space( $data[ $pos ] ) ) {
				++$pos;
			}
			$lead = substr( $data, 0, $pos );
			$out  = $this->value( $pos, 0 );
			$rest = substr( $data, $pos );
			if ( '' !== trim( $rest ) ) {
				return null;
			}
			return $lead . $out . $rest;
		} catch ( \UnexpectedValueException $e ) {
			return null;
		}
	}

	/**
	 * Throws a parse failure.
	 *
	 * @throws \UnexpectedValueException Always.
	 */
	private function fail(): void {
		throw new \UnexpectedValueException( 'corrupt' );
	}

	/**
	 * Expects one character.
	 *
	 * @param int    $pos Position.
	 * @param string $ch  Character.
	 */
	private function expect( int &$pos, string $ch ): void {
		if ( $pos >= $this->len || $this->s[ $pos ] !== $ch ) {
			$this->fail();
		}
		++$pos;
	}

	/**
	 * Matches a token with a regex anchored at $pos.
	 *
	 * @param int    $pos   Position.
	 * @param string $regex Regex using \G.
	 * @return array Match.
	 */
	private function match( int $pos, string $regex ): array {
		if ( ! preg_match( $regex, $this->s, $m, 0, $pos ) ) {
			$this->fail();
		}
		return $m;
	}

	/**
	 * Copies a fixed token.
	 *
	 * @param int    $pos   Position.
	 * @param string $regex Regex.
	 */
	private function literal( int &$pos, string $regex ): string {
		$m    = $this->match( $pos, $regex );
		$pos += strlen( $m[0] );
		return $m[0];
	}

	/**
	 * Reads X:<len>:"<bytes>" and returns the bytes; $pos ends after the closing quote.
	 *
	 * @param int    $pos    Position.
	 * @param string $prefix Type letter.
	 */
	private function read_counted( int &$pos, string $prefix ): string {
		$m     = $this->match( $pos, '/\G' . $prefix . ':([0-9]+):"/' );
		$len   = (int) $m[1];
		$start = $pos + strlen( $m[0] );
		if ( $start + $len >= $this->len || '"' !== $this->s[ $start + $len ] ) {
			$this->fail();
		}
		$pos = $start + $len + 1;
		return substr( $this->s, $start, $len );
	}

	/**
	 * Parses any value and returns its (possibly rewritten) serialization.
	 *
	 * @param int $pos   Position.
	 * @param int $depth Depth.
	 */
	private function value( int &$pos, int $depth ): string {
		if ( $depth > self::MAX_DEPTH || $pos >= $this->len ) {
			$this->fail();
		}
		switch ( $this->s[ $pos ] ) {
			case 'N':
				return $this->literal( $pos, '/\GN;/' );
			case 'b':
				return $this->literal( $pos, '/\Gb:[01];/' );
			case 'i':
				return $this->literal( $pos, '/\Gi:[+-]?[0-9]+;/' );
			case 'd':
				return $this->literal( $pos, '/\Gd:(?:[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?|-?INF|NAN);/' );
			case 'r':
			case 'R':
				return $this->literal( $pos, '/\G[rR]:[0-9]+;/' );
			case 's':
				$content = $this->read_counted( $pos, 's' );
				$this->expect( $pos, ';' );
				$new = $this->rewrite_string( $content );
				return 's:' . strlen( $new ) . ':"' . $new . '";';
			case 'S':
				return $this->escaped_string( $pos );
			case 'a':
				$m    = $this->match( $pos, '/\Ga:([0-9]+):\{/' );
				$pos += strlen( $m[0] );
				$out  = $m[0];
				$n    = (int) $m[1];
				for ( $i = 0; $i < $n; $i++ ) {
					$out .= $this->key( $pos );
					$out .= $this->value( $pos, $depth + 1 );
				}
				$this->expect( $pos, '}' );
				return $out . '}';
			case 'O':
				$start = $pos;
				$this->read_counted( $pos, 'O' );
				$m    = $this->match( $pos, '/\G:([0-9]+):\{/' );
				$pos += strlen( $m[0] );
				$out  = substr( $this->s, $start, $pos - $start );
				$n    = (int) $m[1];
				for ( $i = 0; $i < $n; $i++ ) {
					$out .= $this->key( $pos );
					$out .= $this->value( $pos, $depth + 1 );
				}
				$this->expect( $pos, '}' );
				return $out . '}';
			case 'C':
				$start = $pos;
				$this->read_counted( $pos, 'C' );
				$m      = $this->match( $pos, '/\G:([0-9]+):\{/' );
				$len    = (int) $m[1];
				$pstart = $pos + strlen( $m[0] );
				if ( $pstart + $len >= $this->len ) {
					$this->fail();
				}
				$payload = substr( $this->s, $pstart, $len );
				$pos     = $pstart + $len;
				$this->expect( $pos, '}' );
				if ( ( $this->on_opaque )( $payload ) > 0 ) {
					$this->issues['custom_serialized'] = true;
				}
				return substr( $this->s, $start, $pos - $start );
			case 'E':
				$start = $pos;
				$this->read_counted( $pos, 'E' );
				$this->expect( $pos, ';' );
				return substr( $this->s, $start, $pos - $start );
		}
		$this->fail();
		return '';
	}

	/**
	 * Copies an array key or property name verbatim.
	 *
	 * @param int $pos Position.
	 */
	private function key( int &$pos ): string {
		if ( $pos >= $this->len ) {
			$this->fail();
		}
		$start = $pos;
		switch ( $this->s[ $pos ] ) {
			case 'i':
				return $this->literal( $pos, '/\Gi:[+-]?[0-9]+;/' );
			case 's':
				$this->read_counted( $pos, 's' );
				$this->expect( $pos, ';' );
				return substr( $this->s, $start, $pos - $start );
			case 'S':
				$this->escaped_string( $pos );
				return substr( $this->s, $start, $pos - $start );
		}
		$this->fail();
		return '';
	}

	/**
	 * Copies an S: (escaped) string verbatim; reports references inside it.
	 *
	 * @param int $pos Position.
	 */
	private function escaped_string( int &$pos ): string {
		$start   = $pos;
		$m       = $this->match( $pos, '/\GS:([0-9]+):"/' );
		$n       = (int) $m[1];
		$p       = $pos + strlen( $m[0] );
		$decoded = '';
		for ( $i = 0; $i < $n; $i++ ) {
			if ( $p >= $this->len ) {
				$this->fail();
			}
			if ( '\\' === $this->s[ $p ] ) {
				if ( ! preg_match( '/\G\\\\[0-9a-fA-F]{2}/', $this->s, $mm, 0, $p ) ) {
					$this->fail();
				}
				$decoded .= chr( (int) hexdec( substr( $mm[0], 1 ) ) );
				$p       += 3;
			} else {
				$decoded .= $this->s[ $p ];
				++$p;
			}
		}
		$pos = $p;
		$this->expect( $pos, '"' );
		$this->expect( $pos, ';' );
		if ( ( $this->on_opaque )( $decoded ) > 0 ) {
			$this->issues['escaped_string'] = true;
		}
		return substr( $this->s, $start, $pos - $start );
	}

	/**
	 * Rewrites a string value; recurses into nested serialized strings.
	 *
	 * @param string $content Raw string bytes.
	 */
	private function rewrite_string( string $content ): string {
		if ( strlen( $content ) > 3 && is_serialized( $content ) ) {
			if ( $this->nested >= self::MAX_NESTED ) {
				// Too deep to be real data (and each level would hold another copy in memory):
				// leave it untouched, but report what it references.
				if ( ( $this->on_opaque )( $content ) > 0 ) {
					$this->issues['too_deep'] = true;
				}
				return $content;
			}
			$nested = new self( $this->on_string, $this->on_opaque, $this->nested + 1 );
			$out    = $nested->rewrite( $content );
			$this->issues = array_merge( $this->issues, $nested->issues );
			if ( null === $out ) {
				// Corrupt nested data: leave it untouched, but report what it references.
				if ( ( $this->on_opaque )( $content ) > 0 ) {
					$this->issues['corrupt_nested'] = true;
				}
				return $content;
			}
			return $out;
		}
		return ( $this->on_string )( $content );
	}
}
