<?php
/**
 * Translatable labels for codes stored in the database.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Labels. Unknown codes are returned as-is (they are plugin-generated keys).
 */
final class Labels {

	/**
	 * Item status label.
	 *
	 * @param string $status Code.
	 */
	public static function status( string $status ): string {
		$map = array(
			'pending'      => __( 'Pending', 'webp-migrator' ),
			'converted'    => __( 'Converted', 'webp-migrator' ),
			'replaced'     => __( 'References replaced', 'webp-migrator' ),
			'verified'     => __( 'Verified', 'webp-migrator' ),
			'needs_review' => __( 'Needs review', 'webp-migrator' ),
			'trashed'      => __( 'Original in Trash', 'webp-migrator' ),
			'purged'       => __( 'Original deleted', 'webp-migrator' ),
			'skipped'      => __( 'Skipped', 'webp-migrator' ),
			'failed'       => __( 'Failed', 'webp-migrator' ),
			'excluded'     => __( 'Excluded', 'webp-migrator' ),
			'rolling_back' => __( 'Rolling back', 'webp-migrator' ),
			'restored'     => __( 'Rolled back', 'webp-migrator' ),
		);
		return $map[ $status ] ?? $status;
	}

	/**
	 * Reason label.
	 *
	 * @param string $reason Code.
	 */
	public static function reason( string $reason ): string {
		$map = array(
			''                     => '',
			'animated_gif'         => __( 'Animated GIF', 'webp-migrator' ),
			'too_large_dimensions' => __( 'Wider or taller than 16383 px (WebP limit)', 'webp-migrator' ),
			'too_many_megapixels'  => __( 'Above the megapixel limit', 'webp-migrator' ),
			'cmyk_gd'              => __( 'CMYK JPEG and only GD is available', 'webp-migrator' ),
			'missing'              => __( 'File missing', 'webp-migrator' ),
			'offloaded'            => __( 'Media offloaded to a remote host', 'webp-migrator' ),
			'shared'               => __( 'File shared by more than one attachment', 'webp-migrator' ),
			'svg'                  => __( 'SVG', 'webp-migrator' ),
			'ico'                  => __( 'ICO', 'webp-migrator' ),
			'avif'                 => __( 'AVIF', 'webp-migrator' ),
			'already_webp'         => __( 'Already WebP', 'webp-migrator' ),
			'unsupported_type'     => __( 'Unsupported type', 'webp-migrator' ),
			'mime_mismatch'        => __( 'File content does not match its type', 'webp-migrator' ),
			'unreadable'           => __( 'Image header could not be read', 'webp-migrator' ),
			'larger'               => __( 'WebP would be larger than the original', 'webp-migrator' ),
			'outside_uploads'      => __( 'File is outside the uploads folder', 'webp-migrator' ),
			'unsafe_path'          => __( 'Unsafe file path (symlink or invalid)', 'webp-migrator' ),
			'no_engine'            => __( 'No WebP-capable image engine', 'webp-migrator' ),
			'naming'               => __( 'No free file name', 'webp-migrator' ),
			'encode'               => __( 'Encoding failed', 'webp-migrator' ),
			'validation'           => __( 'Converted file failed validation', 'webp-migrator' ),
			'write'                => __( 'Could not write the file', 'webp-migrator' ),
			'not_found'            => __( 'Attachment not found', 'webp-migrator' ),
			'crashed'              => __( 'Stopped repeatedly while converting (memory or time limit?)', 'webp-migrator' ),
			'exception'            => __( 'Unexpected error', 'webp-migrator' ),
			'rollback_failed'      => __( 'Rollback failed', 'webp-migrator' ),
		);
		return $map[ $reason ] ?? $reason;
	}

	/**
	 * Finding type label.
	 *
	 * @param string $type Code.
	 */
	public static function finding( string $type ): string {
		$map = self::finding_types();
		return $map[ $type ] ?? $type;
	}

	/**
	 * Finding types.
	 */
	public static function finding_types(): array {
		return array(
			'remaining_ref' => __( 'Remaining references', 'webp-migrator' ),
			'foreign_host'  => __( 'Other domains', 'webp-migrator' ),
			'file_ref'      => __( 'Theme & plugin files', 'webp-migrator' ),
			'orphan'        => __( 'Orphaned files', 'webp-migrator' ),
			'unchangeable'  => __( 'Unchangeable data', 'webp-migrator' ),
			'encoded'       => __( 'Encoded content', 'webp-migrator' ),
			'conflict'      => __( 'Conflicts', 'webp-migrator' ),
			'no_pk'         => __( 'Tables without primary key', 'webp-migrator' ),
		);
	}

	/**
	 * Issue code label (unchangeable data).
	 *
	 * @param string $code Code(s), comma-separated.
	 */
	public static function issue( string $code ): string {
		$map = array(
			'corrupt_serialized'   => __( 'Corrupt serialized data', 'webp-migrator' ),
			'custom_serialized'    => __( 'Custom-serialized (C:) object', 'webp-migrator' ),
			'escaped_string'       => __( 'Escaped serialized string (S:)', 'webp-migrator' ),
			'corrupt_nested'       => __( 'Corrupt nested serialized data', 'webp-migrator' ),
			'too_deep'             => __( 'Serialized data nested too deeply', 'webp-migrator' ),
			'suffix_mismatch'      => __( 'Unexpected encoding of the file name', 'webp-migrator' ),
			'regex_error'          => __( 'Text could not be processed', 'webp-migrator' ),
			'write_failed'         => __( 'Database write failed', 'webp-migrator' ),
			'changed_concurrently' => __( 'Row changed during the run', 'webp-migrator' ),
			'base64'               => __( 'Base64 or compressed data', 'webp-migrator' ),
		);
		$out = array();
		foreach ( explode( ',', $code ) as $part ) {
			$out[] = $map[ $part ] ?? $part;
		}
		return implode( ', ', $out );
	}

	/**
	 * Step label.
	 *
	 * @param string $step Code.
	 */
	public static function step( string $step ): string {
		$map = array(
			'environment'     => __( 'Environment check', 'webp-migrator' ),
			'scan'            => __( 'Scan', 'webp-migrator' ),
			'convert'         => __( 'Convert', 'webp-migrator' ),
			'preview'         => __( 'Preview', 'webp-migrator' ),
			'replace'         => __( 'Replace references', 'webp-migrator' ),
			'caches'          => __( 'Clear caches', 'webp-migrator' ),
			'verify'          => __( 'Verify', 'webp-migrator' ),
			'trash'           => __( 'Move to Trash', 'webp-migrator' ),
			'restore_files'   => __( 'Restore originals', 'webp-migrator' ),
			'reverse_replace' => __( 'Restore references', 'webp-migrator' ),
			'cleanup'         => __( 'Remove WebP files', 'webp-migrator' ),
			'done'            => __( 'Done', 'webp-migrator' ),
		);
		return $map[ $step ] ?? $step;
	}

	/**
	 * Run status label.
	 *
	 * @param string $status Code.
	 */
	public static function run_status( string $status ): string {
		$map = array(
			'running'   => __( 'Running', 'webp-migrator' ),
			'paused'    => __( 'Paused', 'webp-migrator' ),
			'awaiting'  => __( 'Waiting for you', 'webp-migrator' ),
			'completed' => __( 'Completed', 'webp-migrator' ),
			'cancelled' => __( 'Cancelled', 'webp-migrator' ),
			'failed'    => __( 'Failed', 'webp-migrator' ),
		);
		return $map[ $status ] ?? $status;
	}
}
