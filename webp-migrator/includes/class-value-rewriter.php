<?php
/**
 * Rewrites one database cell.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Serialized cells go through the tokenizer; everything else (HTML, JSON, CSS,
 * plain text) is rewritten at string level only. JSON is never decoded.
 */
final class Value_Rewriter {

	const UNCHANGEABLE_ISSUES = array( 'corrupt_serialized', 'custom_serialized', 'escaped_string', 'corrupt_nested', 'too_deep', 'suffix_mismatch', 'regex_error' );

	/**
	 * Matcher.
	 *
	 * @var Url_Matcher
	 */
	private $matcher;

	/**
	 * Map.
	 *
	 * @var Reference_Map
	 */
	private $map;

	/**
	 * Whether to look for encoded content.
	 *
	 * @var bool
	 */
	private $detect_encoded;

	/**
	 * Constructor.
	 *
	 * @param Url_Matcher   $matcher        Matcher.
	 * @param Reference_Map $map            Map.
	 * @param bool          $detect_encoded Detect base64/compressed content.
	 */
	public function __construct( Url_Matcher $matcher, Reference_Map $map, bool $detect_encoded = false ) {
		$this->matcher        = $matcher;
		$this->map            = $map;
		$this->detect_encoded = $detect_encoded;
	}

	/**
	 * Empty report.
	 */
	public static function empty_report(): array {
		return array(
			'count'               => 0,
			'attachments'         => array(),
			'foreign'             => array(),
			'blocked'             => 0,
			'blocked_attachments' => array(),
			'issues'              => array(),
			'encoded'             => false,
		);
	}

	/**
	 * Processes a value.
	 *
	 * @param string $value Cell value.
	 * @return array{value:string,report:array}
	 */
	public function process( string $value ): array {
		$report    = self::empty_report();
		$on_string = function ( string $s ) use ( &$report ) {
			return $this->matcher->rewrite( $s, $this->map, $report );
		};
		$on_opaque = function ( string $s ) use ( &$report ) {
			return $this->count_blocked( $s, $report );
		};

		if ( is_serialized( $value ) ) {
			$tokenizer = new Serialized_Rewriter( $on_string, $on_opaque );
			$new       = $tokenizer->rewrite( $value );
			if ( null === $new ) {
				// Corrupt: never fall back to plain replacement. Count and report only.
				$report = self::empty_report();
				if ( $this->count_blocked( $value, $report ) > 0 ) {
					$report['issues']['corrupt_serialized'] = true;
				}
				$new = $value;
			} else {
				foreach ( array_keys( $tokenizer->issues ) as $issue ) {
					$report['issues'][ $issue ] = true;
				}
			}
		} else {
			$new = $on_string( $value );
		}

		if ( $this->detect_encoded && 0 === $report['count'] && 0 === $report['blocked'] && $this->matcher->maybe_encoded( $value ) ) {
			$report['encoded'] = true;
		}
		return array(
			'value'  => $new,
			'report' => $report,
		);
	}

	/**
	 * Counts references in data that will not be changed.
	 *
	 * @param string $s      Data.
	 * @param array  $report Report.
	 */
	private function count_blocked( string $s, array &$report ): int {
		$tmp = self::empty_report();
		$this->matcher->rewrite( $s, $this->map, $tmp );
		$n                 = $tmp['count'] + $tmp['blocked'];
		$report['blocked'] += $n;
		foreach ( array( $tmp['attachments'], $tmp['blocked_attachments'] ) as $set ) {
			foreach ( $set as $aid => $count ) {
				$report['blocked_attachments'][ $aid ] = ( $report['blocked_attachments'][ $aid ] ?? 0 ) + $count;
			}
		}
		foreach ( $tmp['foreign'] as $host => $count ) {
			$report['foreign'][ $host ] = ( $report['foreign'][ $host ] ?? 0 ) + $count;
		}
		return $n;
	}

	/**
	 * Unchangeable issue codes present in a report.
	 *
	 * @param array $report Report.
	 */
	public static function unchangeable_issues( array $report ): array {
		return array_values( array_intersect( array_keys( $report['issues'] ), self::UNCHANGEABLE_ISSUES ) );
	}
}
