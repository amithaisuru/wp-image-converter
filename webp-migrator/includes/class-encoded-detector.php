<?php
/**
 * Heuristic detection of base64 or compressed content that contains upload URLs.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Report-only: such content is never modified.
 */
final class Encoded_Detector {

	const MAX_RUNS   = 20;
	const MAX_INFLATE = 16777216;

	/**
	 * Base64 substrings that appear in any base64 encoding containing the needle,
	 * one per byte alignment.
	 *
	 * @param string $needle Plain needle.
	 */
	public static function base64_tokens( string $needle ): array {
		$tokens = array();
		for ( $k = 0; $k < 3; $k++ ) {
			$encoded = base64_encode( str_repeat( "\0", $k ) . $needle ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			$start   = $k > 0 ? 4 : 0;
			$end     = intdiv( $k + strlen( $needle ), 3 ) * 4;
			if ( $end - $start >= 8 ) {
				$tokens[] = substr( $encoded, $start, $end - $start );
			}
		}
		return $tokens;
	}

	/**
	 * Whether a value seems to hold encoded upload references.
	 *
	 * @param string   $value   Value.
	 * @param string[] $needles Base paths without leading slash.
	 * @param string[] $tokens  Base64 tokens.
	 */
	public static function suspect( string $value, array $needles, array $tokens ): bool {
		$hint = false !== strpos( $value, 'H4sI' );
		foreach ( $tokens as $token ) {
			if ( $hint ) {
				break;
			}
			$hint = false !== strpos( $value, $token );
		}
		if ( ! $hint ) {
			return false;
		}
		if ( ! preg_match_all( '#[A-Za-z0-9+/]{24,}={0,2}#', $value, $m ) ) {
			return false;
		}
		$checked = 0;
		foreach ( $m[0] as $run ) {
			if ( ++$checked > self::MAX_RUNS ) {
				break;
			}
			$run     = substr( $run, 0, strlen( $run ) - ( strlen( $run ) % 4 ) );
			$decoded = base64_decode( $run, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $decoded || '' === $decoded ) {
				continue;
			}
			if ( "\x1f\x8b" === substr( $decoded, 0, 2 ) && function_exists( 'gzdecode' ) ) {
				$inflated = @gzdecode( $decoded, self::MAX_INFLATE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( is_string( $inflated ) ) {
					$decoded = $inflated;
				}
			} elseif ( preg_match( '/^\x78[\x01\x5e\x9c\xda]/', $decoded ) && function_exists( 'gzuncompress' ) ) {
				$inflated = @gzuncompress( $decoded, self::MAX_INFLATE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( is_string( $inflated ) ) {
					$decoded = $inflated;
				}
			}
			if ( self::contains_reference( $decoded, $needles ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether decoded data contains a base path and an image extension.
	 *
	 * @param string   $data    Data.
	 * @param string[] $needles Needles.
	 */
	private static function contains_reference( string $data, array $needles ): bool {
		foreach ( $needles as $needle ) {
			if ( false !== stripos( $data, $needle ) || false !== stripos( $data, str_replace( '/', '\\/', $needle ) ) ) {
				return (bool) preg_match( '#\.(?:jpe?g|png|gif)(?![A-Za-z0-9])#i', $data );
			}
		}
		return false;
	}
}
