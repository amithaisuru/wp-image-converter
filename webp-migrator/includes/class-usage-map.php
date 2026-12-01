<?php
/**
 * Relative path → inventoried file lookups for the media usage scan.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves canonical relative paths found in content to file rows of one scan.
 * Exact matches win; a case-insensitive match is used only when it is unambiguous.
 * A path that is not in the inventory may still be another name of an attachment's
 * file (a size that is no longer in the metadata, an edited image, a sidecar); those
 * resolve to the attachment's file as a "variant" hit.
 */
final class Usage_Map {

	const CACHE_LIMIT = 50000;

	/**
	 * Scan ID.
	 *
	 * @var int
	 */
	private $scan_id;

	/**
	 * Resolved keys: key => list of {file_id, attachment_id}.
	 *
	 * @var array<string,array>
	 */
	private $cache = array();

	/**
	 * Constructor.
	 *
	 * @param int $scan_id Scan.
	 */
	public function __construct( int $scan_id ) {
		$this->scan_id = $scan_id;
	}

	/**
	 * Resolves many keys (and their variants) with as few queries as possible.
	 *
	 * @param string[] $keys Canonical relative paths.
	 */
	public function prefetch( array $keys ): void {
		$todo = array();
		foreach ( array_unique( $keys ) as $key ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			foreach ( array_merge( array( $key ), Usage_Rules::variant_keys( $key ) ) as $candidate ) {
				if ( ! array_key_exists( $candidate, $this->cache ) ) {
					$todo[ $candidate ] = true;
				}
			}
		}
		if ( ! $todo ) {
			return;
		}
		if ( count( $this->cache ) + count( $todo ) > self::CACHE_LIMIT ) {
			$this->cache = array();
		}
		foreach ( array_chunk( array_keys( $todo ), 200 ) as $chunk ) {
			$this->resolve_chunk( $chunk );
		}
	}

	/**
	 * Files a key refers to.
	 *
	 * @param string $key Canonical relative path.
	 * @return array<int,array{file_id:int,attachment_id:int,variant:bool}>
	 */
	public function resolve( string $key ): array {
		$hits = $this->lookup( $key );
		if ( $hits ) {
			return $hits;
		}
		foreach ( Usage_Rules::variant_keys( $key ) as $variant ) {
			$out = array();
			foreach ( $this->lookup( $variant ) as $hit ) {
				if ( $hit['attachment_id'] > 0 ) {
					$hit['variant'] = true;
					$out[]          = $hit;
				}
			}
			if ( $out ) {
				return $out;
			}
		}
		return array();
	}

	/**
	 * Cached hits for one exact key.
	 *
	 * @param string $key Key.
	 */
	private function lookup( string $key ): array {
		if ( ! array_key_exists( $key, $this->cache ) ) {
			$this->resolve_chunk( array( $key ) );
		}
		return $this->cache[ $key ];
	}

	/**
	 * Resolves a chunk of exact keys.
	 *
	 * @param string[] $keys Keys.
	 */
	private function resolve_chunk( array $keys ): void {
		$hashes = array();
		foreach ( $keys as $key ) {
			$hashes[] = Repository::path_hash_ci( $key );
		}
		$by_exact = array();
		$by_fold  = array();
		foreach ( Usage_Store::files_by_hash_ci( $this->scan_id, $hashes ) as $row ) {
			$rel = (string) $row['rel'];
			$hit = array(
				'file_id'       => (int) $row['id'],
				'attachment_id' => (int) $row['attachment_id'],
				'variant'       => false,
			);
			$by_exact[ $rel ][]                    = $hit;
			$by_fold[ strtolower( $rel ) ][ $rel ] = true;
		}
		foreach ( $keys as $key ) {
			if ( isset( $by_exact[ $key ] ) ) {
				$this->cache[ $key ] = $by_exact[ $key ];
				continue;
			}
			$fold = strtolower( $key );
			if ( isset( $by_fold[ $fold ] ) && 1 === count( $by_fold[ $fold ] ) ) {
				$this->cache[ $key ] = $by_exact[ (string) key( $by_fold[ $fold ] ) ];
				continue;
			}
			$this->cache[ $key ] = array();
		}
	}
}
