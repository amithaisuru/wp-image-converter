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
			'inventory'       => __( 'Find image files', 'webp-migrator' ),
			'db_urls'         => __( 'Find image URLs in the database', 'webp-migrator' ),
			'db_ids'          => __( 'Find image IDs in the database', 'webp-migrator' ),
			'code'            => __( 'Scan theme, plugin and CSS files', 'webp-migrator' ),
			'summarize'       => __( 'Summarize', 'webp-migrator' ),
			'remove'          => __( 'Move unused images to the plugin Trash', 'webp-migrator' ),
			'restore_removed' => __( 'Restore removed images', 'webp-migrator' ),
			'done'            => __( 'Done', 'webp-migrator' ),
		);
		return $map[ $step ] ?? $step;
	}

	/**
	 * Media usage status label.
	 *
	 * @param string $status used|weak|unused.
	 */
	public static function usage_status( string $status ): string {
		$map = array(
			'used'    => __( 'Used', 'webp-migrator' ),
			'weak'    => __( 'Only in drafts, trashed posts or caches', 'webp-migrator' ),
			'unused'  => __( 'Unused', 'webp-migrator' ),
			'removed' => __( 'In the plugin Trash', 'webp-migrator' ),
		);
		return $map[ $status ] ?? $status;
	}

	/**
	 * Media usage context label.
	 *
	 * @param string $context Code.
	 */
	public static function usage_context( string $context ): string {
		$map = array(
			'live'     => __( 'Live', 'webp-migrator' ),
			'draft'    => __( 'Draft or pending', 'webp-migrator' ),
			'trash'    => __( 'Trashed post or left-over data', 'webp-migrator' ),
			'revision' => __( 'Revision', 'webp-migrator' ),
			'inactive' => __( 'Inactive theme or plugin', 'webp-migrator' ),
			'derived'  => __( 'Cache or index', 'webp-migrator' ),
		);
		return $map[ $context ] ?? $context;
	}

	/**
	 * How a use was found.
	 *
	 * @param string $rule Code.
	 */
	public static function usage_rule( string $rule ): string {
		$map = array(
			'url'               => __( 'URL', 'webp-migrator' ),
			'url_variant'       => __( 'URL of another size or edit', 'webp-migrator' ),
			'featured_image'    => __( 'Featured image', 'webp-migrator' ),
			'product_gallery'   => __( 'Product gallery', 'webp-migrator' ),
			'elementor'         => __( 'Elementor', 'webp-migrator' ),
			'seo_image'         => __( 'SEO / social image', 'webp-migrator' ),
			'term_image'        => __( 'Category / term image', 'webp-migrator' ),
			'avatar'            => __( 'Avatar', 'webp-migrator' ),
			'site_icon'         => __( 'Site icon', 'webp-migrator' ),
			'site_logo'         => __( 'Site logo', 'webp-migrator' ),
			'placeholder_image' => __( 'WooCommerce placeholder', 'webp-migrator' ),
			'theme_mod'         => __( 'Theme setting (logo, header)', 'webp-migrator' ),
			'widget'            => __( 'Widget', 'webp-migrator' ),
			'image_class'       => __( 'Image in content (wp-image-ID)', 'webp-migrator' ),
			'block'             => __( 'Block', 'webp-migrator' ),
			'shortcode'         => __( 'Shortcode', 'webp-migrator' ),
			'acf'               => __( 'Custom field (ACF)', 'webp-migrator' ),
		);
		return $map[ $rule ] ?? $rule;
	}

	/**
	 * Role of a file in the usage inventory.
	 *
	 * @param string $role Code.
	 * @param string $size Size name.
	 */
	public static function usage_role( string $role, string $size = '' ): string {
		switch ( $role ) {
			case 'main':
				return __( 'Main file', 'webp-migrator' );
			case 'original':
				return __( 'Original before scaling', 'webp-migrator' );
			case 'size':
				/* translators: %s: image size name. */
				return sprintf( __( 'Size: %s', 'webp-migrator' ), $size );
			case 'backup':
				return __( 'Backup of an edited image', 'webp-migrator' );
			case 'extra_size':
				return __( 'Old size or edit (not in the metadata)', 'webp-migrator' );
			case 'webp_original':
				return __( 'Original kept after WebP conversion', 'webp-migrator' );
			case 'unregistered':
				return __( 'Not in the Media Library', 'webp-migrator' );
		}
		return $role;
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
