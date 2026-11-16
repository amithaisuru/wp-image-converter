<?php
/**
 * Old path ↔ new path lookups, backed by the files table.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves canonical relative paths found in content to a replacement suffix.
 * Because a WebP name only differs after the stem, each hit is expressed as
 * "replace trailing `from` with `to`".
 */
final class Reference_Map {

	const CACHE_LIMIT = 50000;

	/**
	 * Direction: forward (old → new) or reverse (new → old).
	 *
	 * @var string
	 */
	private $direction;

	/**
	 * Run scope (forward).
	 *
	 * @var int
	 */
	private $run_id = 0;

	/**
	 * Item scope (reverse).
	 *
	 * @var int[]
	 */
	private $item_ids = array();

	/**
	 * Resolved keys. key => hit array or false.
	 *
	 * @var array
	 */
	private $cache = array();

	/**
	 * Constructor.
	 *
	 * @param string $direction forward|reverse.
	 */
	private function __construct( string $direction ) {
		$this->direction = $direction;
	}

	/**
	 * Forward map for the items of a run.
	 *
	 * @param int $run_id Run ID.
	 */
	public static function for_run( int $run_id ): self {
		$map         = new self( 'forward' );
		$map->run_id = $run_id;
		return $map;
	}

	/**
	 * Reverse map for a set of items being rolled back.
	 *
	 * @param int[] $item_ids Item IDs.
	 */
	public static function reverse_for_items( array $item_ids ): self {
		$map           = new self( 'reverse' );
		$map->item_ids = array_values( array_filter( array_map( 'intval', $item_ids ) ) );
		return $map;
	}

	/**
	 * Direction.
	 */
	public function direction(): string {
		return $this->direction;
	}

	/**
	 * Resolves many keys with as few queries as possible.
	 *
	 * @param string[] $keys Canonical relative paths.
	 */
	public function prefetch( array $keys ): void {
		$todo = array();
		foreach ( array_unique( $keys ) as $key ) {
			if ( is_string( $key ) && '' !== $key && ! array_key_exists( $key, $this->cache ) ) {
				$todo[] = $key;
			}
		}
		if ( ! $todo ) {
			return;
		}
		if ( count( $this->cache ) + count( $todo ) > self::CACHE_LIMIT ) {
			$this->cache = array();
		}
		foreach ( array_chunk( $todo, 200 ) as $chunk ) {
			$this->resolve_chunk( $chunk );
		}
	}

	/**
	 * Gets a hit for a key.
	 *
	 * @param string $key Canonical relative path.
	 * @return array|null {attachment_id, item_id, from, to}
	 */
	public function get( string $key ): ?array {
		if ( ! array_key_exists( $key, $this->cache ) ) {
			$this->prefetch( array( $key ) );
		}
		return $this->cache[ $key ] ?: null;
	}

	/**
	 * Resolves a chunk of keys.
	 *
	 * @param string[] $keys Keys.
	 */
	private function resolve_chunk( array $keys ): void {
		global $wpdb;
		$files  = Repository::table( 'files' );
		$items  = Repository::table( 'items' );
		$exact  = array();
		$folded = array();
		foreach ( $keys as $key ) {
			$exact[]  = Repository::path_hash( $key );
			$folded[] = Repository::path_hash_ci( $key );
		}
		$folded = array_values( array_unique( $folded ) );

		if ( 'forward' === $this->direction ) {
			$statuses = array( 'converted', 'replaced', 'verified', 'needs_review' );
			$sql      = 'SELECT f.old_rel, f.new_rel, f.attachment_id, f.item_id FROM %i f INNER JOIN %i i ON i.id = f.item_id'
				. " WHERE f.status = 'converted' AND i.run_id = %d AND i.status IN (" . Repository::placeholders( $statuses ) . ')'
				. ' AND ( f.old_hash IN (' . Repository::placeholders( $exact ) . ') OR f.old_hash_ci IN (' . Repository::placeholders( $folded ) . ') )';
			$args     = array_merge( array( $files, $items, $this->run_id ), $statuses, $exact, $folded );
		} else {
			if ( ! $this->item_ids ) {
				foreach ( $keys as $key ) {
					$this->cache[ $key ] = false;
				}
				return;
			}
			$sql  = 'SELECT f.old_rel, f.new_rel, f.attachment_id, f.item_id FROM %i f'
				. " WHERE f.status = 'converted' AND f.item_id IN (" . Repository::placeholders( $this->item_ids, '%d' ) . ')'
				. ' AND ( f.new_hash IN (' . Repository::placeholders( $exact ) . ') OR f.new_hash_ci IN (' . Repository::placeholders( $folded ) . ') )';
			$args = array_merge( array( $files ), $this->item_ids, $exact, $folded );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$by_exact = array();
		$by_fold  = array();
		foreach ( (array) $rows as $row ) {
			$hit = $this->hit( $row );
			if ( ! $hit ) {
				continue;
			}
			$from_path                         = 'forward' === $this->direction ? $row['old_rel'] : $row['new_rel'];
			$by_exact[ $from_path ]            = $hit;
			$by_fold[ strtolower( $from_path ) ][ $from_path ] = $hit;
		}
		foreach ( $keys as $key ) {
			if ( isset( $by_exact[ $key ] ) ) {
				$this->cache[ $key ] = $by_exact[ $key ];
				continue;
			}
			$fold = strtolower( $key );
			if ( isset( $by_fold[ $fold ] ) && 1 === count( $by_fold[ $fold ] ) ) {
				$this->cache[ $key ] = reset( $by_fold[ $fold ] );
				continue;
			}
			$this->cache[ $key ] = false;
		}
	}

	/**
	 * Builds a hit from a file row.
	 *
	 * @param array $row Row.
	 */
	private function hit( array $row ): ?array {
		$old  = (string) $row['old_rel'];
		$new  = (string) $row['new_rel'];
		$stem = File_Namer::stem_of( $old );
		if ( '' === $new || 0 !== strpos( $new, $stem ) ) {
			return null;
		}
		$old_suffix = substr( $old, strlen( $stem ) );
		$new_suffix = substr( $new, strlen( $stem ) );
		if ( ! preg_match( '/^[A-Za-z0-9.\-]+$/', $new_suffix ) || ! preg_match( '/^\.[A-Za-z]+$/', $old_suffix ) ) {
			return null;
		}
		return array(
			'attachment_id' => (int) $row['attachment_id'],
			'item_id'       => (int) $row['item_id'],
			'from'          => 'forward' === $this->direction ? $old_suffix : $new_suffix,
			'to'            => 'forward' === $this->direction ? $new_suffix : $old_suffix,
		);
	}
}
