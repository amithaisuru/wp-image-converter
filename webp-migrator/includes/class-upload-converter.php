<?php
/**
 * Optional conversion of new uploads.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Converts the uploaded file to WebP before WordPress creates the attachment,
 * so every sub-size is generated as WebP. The original upload goes to the Trash.
 */
final class Upload_Converter {

	/**
	 * Paths already handled in this request.
	 *
	 * @var array<string,bool>
	 */
	private static $done = array();

	/**
	 * Hooks.
	 */
	public static function init(): void {
		if ( Settings::get( 'convert_uploads' ) ) {
			add_filter( 'wp_handle_upload', array( __CLASS__, 'handle' ), 20, 2 );
			add_filter( 'wp_handle_sideload', array( __CLASS__, 'handle' ), 20, 2 );
		}
	}

	/**
	 * Filter callback.
	 *
	 * @param mixed  $upload  {file, url, type}.
	 * @param string $context upload|sideload.
	 * @return mixed
	 */
	public static function handle( $upload, $context = 'upload' ) {
		unset( $context );
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) || empty( $upload['url'] ) ) {
			return $upload;
		}
		if ( ! in_array( (string) ( $upload['type'] ?? '' ), Attachment_Converter::CONVERTIBLE, true ) ) {
			return $upload;
		}
		try {
			$converted = self::convert( $upload );
		} catch ( \Throwable $e ) {
			Logger::warning( 'upload_failed', Logger::strip_paths( $e->getMessage() ) );
			return $upload;
		}
		return $converted ? $converted : $upload;
	}

	/**
	 * Converts one uploaded file.
	 *
	 * @param array $upload Upload.
	 * @return array|null New upload array, or null to keep the original.
	 */
	private static function convert( array $upload ): ?array {
		if ( ! wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) ) {
			return null;
		}
		$rel = Path_Guard::rel_from_abs_uploads( (string) $upload['file'] );
		if ( null === $rel || isset( self::$done[ $rel ] ) || ! preg_match( '/\.(?:jpe?g|png|gif)$/i', $rel ) ) {
			return null;
		}
		self::$done[ $rel ] = true;

		$engine = Webp_Encoder::create( (string) Settings::get( 'engine' ) );
		if ( is_wp_error( $engine ) ) {
			return null;
		}
		$abs = Path_Guard::readable( 'uploads', $rel );
		if ( is_wp_error( $abs ) ) {
			return null;
		}
		$check = Image_Inspector::inspect( $abs, $engine->name(), (int) Settings::get( 'max_megapixels' ) );
		if ( ! $check['ok'] ) {
			Logger::info(
				'upload_skipped',
				/* translators: 1: file name, 2: reason. */
				sprintf( __( 'New upload %1$s was kept as is: %2$s', 'webp-migrator' ), wp_basename( $rel ), Labels::reason( $check['reason'] ) )
			);
			return null;
		}
		$bytes = $engine->encode(
			$abs,
			$check['mime'],
			array(
				'quality'        => (int) Settings::get( 'quality' ),
				'lossless'       => (bool) Settings::get( 'lossless' ),
				'max_megapixels' => (int) Settings::get( 'max_megapixels' ),
			)
		);
		if ( is_wp_error( $bytes ) ) {
			Logger::warning( 'upload_failed', $bytes->get_error_message() );
			return null;
		}
		$old_size = (int) filesize( $abs );
		if ( Settings::get( 'skip_if_larger' ) && strlen( $bytes ) > $old_size ) {
			return null;
		}
		$new_rel = File_Namer::target( $rel );
		if ( is_wp_error( $new_rel ) ) {
			return null;
		}
		$temp = Path_Guard::temp_rel( $new_rel, substr( md5( 'upload|' . $rel . '|' . microtime() ), 0, 12 ) );
		if ( is_wp_error( $temp ) || is_wp_error( Path_Guard::write_temp( $temp, $bytes ) ) ) {
			File_Namer::release( $new_rel );
			return null;
		}
		$temp_abs = Path_Guard::temp_abs( $temp );
		$dims     = is_wp_error( $temp_abs ) ? null : Image_Inspector::webp_dimensions( $temp_abs );
		if ( is_wp_error( $temp_abs ) || 'image/webp' !== Image_Inspector::detect_mime( $temp_abs ) || ! $dims || $dims['width'] !== $check['width'] || $dims['height'] !== $check['height'] ) {
			Path_Guard::delete_temp( $temp );
			File_Namer::release( $new_rel );
			return null;
		}
		$file_id = Repository::insert_file(
			array(
				'item_id'       => 0,
				'run_id'        => 0,
				'attachment_id' => 0,
				'kind'          => 'upload',
				'old_rel'       => $rel,
				'new_rel'       => $new_rel,
				'old_bytes'     => $old_size,
				'new_bytes'     => strlen( $bytes ),
				'status'        => 'pending',
			)
		);
		if ( is_wp_error( Path_Guard::finalize_temp( $temp, $new_rel ) ) ) {
			Path_Guard::delete_temp( $temp );
			Repository::update_file( $file_id, array( 'status' => 'failed' ) );
			return null;
		}
		Repository::update_file(
			$file_id,
			array(
				'created_by_plugin' => 1,
				'status'            => 'converted',
			)
		);

		$trash_rel = Path_Guard::trash_rel_for( 0, $rel );
		if ( Path_Guard::exists( 'trash', $trash_rel ) ) {
			$trash_rel = Path_Guard::trash_rel_for( 0, Path_Guard::join( Path_Guard::dir_of( $rel ), gmdate( 'YmdHis' ) . '-' . wp_basename( $rel ) ) );
		}
		$moved = Path_Guard::move_to_trash( $rel, $trash_rel );
		if ( ! is_wp_error( $moved ) ) {
			Repository::update_file(
				$file_id,
				array(
					'status'     => 'trashed',
					'trash_rel'  => $trash_rel,
					'trashed_at' => Repository::now(),
				)
			);
		}

		$url  = (string) $upload['url'];
		$slash = strrpos( $url, '/' );
		$upload['url']  = ( false === $slash ? '' : substr( $url, 0, $slash + 1 ) ) . wp_basename( $new_rel );
		$upload['file'] = Path_Guard::uploads_base() . '/' . $new_rel;
		$upload['type'] = 'image/webp';
		self::$done[ $new_rel ] = true;

		Logger::info(
			'upload_converted',
			/* translators: 1: original name, 2: WebP name. */
			sprintf( __( 'New upload %1$s was converted to %2$s.', 'webp-migrator' ), wp_basename( $rel ), wp_basename( $new_rel ) )
		);
		return $upload;
	}
}
