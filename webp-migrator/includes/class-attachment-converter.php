<?php
/**
 * Converts one attachment, with all of its files, in place.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * In-place attachment conversion. The attachment keeps its ID; only its files,
 * post_mime_type, _wp_attached_file, _wp_attachment_metadata and
 * _wp_attachment_backup_sizes change. Sizes are converted 1:1, never regenerated.
 */
final class Attachment_Converter {

	const CONVERTIBLE = array( 'image/jpeg', 'image/jpg', 'image/pjpeg', 'image/png', 'image/x-png', 'image/gif' );

	const SKIP_TYPES = array(
		'image/svg+xml'            => 'svg',
		'image/x-icon'             => 'ico',
		'image/vnd.microsoft.icon' => 'ico',
		'image/avif'               => 'avif',
		'image/webp'               => 'already_webp',
	);

	const PROTECTED_META = array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' );

	const MAX_ATTEMPTS = 3;

	/**
	 * Converts an item. Never throws.
	 *
	 * @param array $item   Item row.
	 * @param int   $run_id Run ID.
	 * @return array{status:string,reason:string}
	 */
	public static function convert_item( array $item, int $run_id ): array {
		$item_id  = (int) $item['id'];
		$aid      = (int) $item['attachment_id'];
		$attempts = (int) $item['attempts'] + 1;

		self::cleanup_leftovers( $item );

		if ( $attempts > self::MAX_ATTEMPTS ) {
			return self::finish( $item_id, $aid, $run_id, 'failed', 'crashed' );
		}
		Repository::update_item( $item_id, array( 'attempts' => $attempts ) );

		try {
			$result = self::convert( $item_id, $aid, $run_id );
		} catch ( \Throwable $e ) {
			self::cleanup_leftovers( Repository::get_item( $item_id ) ?: $item );
			$result = array(
				'status' => 'failed',
				'reason' => 'exception',
				'detail' => Logger::strip_paths( $e->getMessage() ),
			);
		}
		return self::finish( $item_id, $aid, $run_id, $result['status'], $result['reason'], $result['detail'] ?? '', $result );
	}

	/**
	 * Stores the outcome and logs it.
	 *
	 * @param int    $item_id Item ID.
	 * @param int    $aid     Attachment ID.
	 * @param int    $run_id  Run ID.
	 * @param string $status  Status.
	 * @param string $reason  Reason code.
	 * @param string $detail  Detail text.
	 * @param array  $result  Full result.
	 */
	private static function finish( int $item_id, int $aid, int $run_id, string $status, string $reason, string $detail = '', array $result = array() ): array {
		$data = array(
			'status'        => $status,
			'reason'        => $reason,
			'reason_detail' => substr( $detail, 0, 255 ),
		);
		if ( 'converted' === $status ) {
			$data['bytes_before']  = (int) $result['bytes_before'];
			$data['bytes_after']   = (int) $result['bytes_after'];
			$data['new_mime']      = 'image/webp';
			$data['attempts']      = 0;
			$data['force_trash']   = 0;
			$data['remaining_refs'] = 0;
		}
		Repository::update_item( $item_id, $data );

		$label = Labels::reason( $reason );
		if ( 'converted' === $status ) {
			Logger::info(
				'converted',
				sprintf(
					/* translators: 1: attachment ID, 2: number of files, 3: size before, 4: size after. */
					__( 'Converted attachment #%1$d (%2$d files, %3$s → %4$s).', 'webp-migrator' ),
					$aid,
					(int) $result['files'],
					size_format( (int) $result['bytes_before'] ),
					size_format( (int) $result['bytes_after'] )
				),
				array(),
				$run_id,
				$aid
			);
		} elseif ( 'skipped' === $status ) {
			/* translators: 1: attachment ID, 2: reason. */
			Logger::info( 'skipped', sprintf( __( 'Skipped attachment #%1$d: %2$s', 'webp-migrator' ), $aid, $label ), array( 'reason' => $reason ), $run_id, $aid );
		} else {
			Logger::error(
				'failed',
				/* translators: 1: attachment ID, 2: reason, 3: detail. */
				'' !== $detail
					? sprintf( __( 'Failed to convert attachment #%1$d: %2$s: %3$s', 'webp-migrator' ), $aid, $label, $detail )
					/* translators: 1: attachment ID, 2: reason. */
					: sprintf( __( 'Failed to convert attachment #%1$d: %2$s', 'webp-migrator' ), $aid, $label ),
				array( 'reason' => $reason ),
				$run_id,
				$aid
			);
		}
		return array(
			'status' => $status,
			'reason' => $reason,
		);
	}

	/**
	 * Removes files left by an interrupted attempt and restores the record if it was already switched.
	 *
	 * @param array $item Item row.
	 */
	private static function cleanup_leftovers( array $item ): void {
		$item_id = (int) $item['id'];
		$pending = Repository::files_for_item( $item_id, array( 'pending' ) );
		if ( ! $pending ) {
			return;
		}
		$aid      = (int) $item['attachment_id'];
		$attached = (string) get_post_meta( $aid, '_wp_attached_file', true );
		foreach ( $pending as $file ) {
			if ( $file['new_rel'] === $attached && ! empty( $item['snapshot'] ) ) {
				self::restore_snapshot( $aid, (string) $item['snapshot'] );
				break;
			}
		}
		foreach ( $pending as $file ) {
			$temp = Path_Guard::temp_rel( (string) $file['new_rel'], self::token( $item_id, (string) $file['old_rel'] ) );
			if ( ! is_wp_error( $temp ) ) {
				Path_Guard::delete_temp( $temp );
			}
			if ( ! empty( $file['created_by_plugin'] ) && '' !== $file['new_rel'] ) {
				Path_Guard::delete_created_webp( (string) $file['new_rel'] );
			}
		}
		Repository::delete_files_for_item( $item_id );
	}

	/**
	 * Deterministic temp token for a file of an item.
	 *
	 * @param int    $item_id Item ID.
	 * @param string $old_rel Original path.
	 */
	private static function token( int $item_id, string $old_rel ): string {
		return substr( md5( $item_id . '|' . $old_rel ), 0, 12 );
	}

	/**
	 * Whether an attachment's media lives on a remote host.
	 *
	 * @param int    $aid      Attachment ID.
	 * @param string $attached _wp_attached_file value.
	 */
	public static function is_offloaded( int $aid, string $attached ): bool {
		if ( preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $attached ) ) {
			return true;
		}
		if ( get_post_meta( $aid, 'amazonS3_info', true ) || get_post_meta( $aid, 'sm_cloud', true ) ) {
			return true;
		}
		$meta = wp_get_attachment_metadata( $aid, true );
		if ( is_array( $meta ) && ( isset( $meta['s3'] ) || isset( $meta['cloudinary'] ) ) ) {
			return true;
		}
		$class = '\DeliciousBrains\WP_Offload_Media\Items\Media_Library_Item';
		if ( class_exists( $class ) && method_exists( $class, 'get_by_source_id' ) ) {
			try {
				if ( call_user_func( array( $class, 'get_by_source_id' ), $aid ) ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		/**
		 * Filters whether an attachment is stored remotely and must be skipped.
		 *
		 * @param bool $offloaded     Offloaded.
		 * @param int  $attachment_id Attachment ID.
		 */
		return (bool) apply_filters( 'wpmig_is_offloaded', false, $aid );
	}

	/**
	 * Every file of an attachment that would be converted (main, original_image,
	 * sub-sizes, backups of edited versions). Reads only; changes nothing.
	 *
	 * @param int $aid Attachment ID.
	 * @return array Either ['fail' => reason], ['skip' => reason] or
	 *               ['mime', 'main_rel', 'meta', 'backups', 'files' => [rel => [kinds, critical]]].
	 */
	public static function collect_files( int $aid ): array {
		global $wpdb;
		$post = get_post( $aid );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return array( 'fail' => 'not_found' );
		}
		$mime = (string) $post->post_mime_type;
		if ( isset( self::SKIP_TYPES[ $mime ] ) ) {
			return array( 'skip' => self::SKIP_TYPES[ $mime ] );
		}
		if ( ! in_array( $mime, self::CONVERTIBLE, true ) ) {
			return array( 'skip' => 'unsupported_type' );
		}

		$attached = (string) get_post_meta( $aid, '_wp_attached_file', true );
		if ( '' === $attached ) {
			return array( 'skip' => 'missing' );
		}
		if ( self::is_offloaded( $aid, $attached ) ) {
			return array( 'skip' => 'offloaded' );
		}
		$main_rel = $attached;
		if ( '/' === $attached[0] || preg_match( '#^[A-Za-z]:[\\\\/]#', $attached ) ) {
			$main_rel = Path_Guard::rel_from_abs_uploads( $attached );
			if ( null === $main_rel ) {
				return array( 'skip' => 'outside_uploads' );
			}
		}
		if ( ! Path_Guard::validate_rel( $main_rel ) ) {
			return array( 'skip' => 'unsafe_path' );
		}

		$shared = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN (%s, %s) AND post_id <> %d",
				$attached,
				$main_rel,
				$aid
			)
		);
		if ( $shared > 0 ) {
			return array( 'skip' => 'shared' );
		}

		$meta    = wp_get_attachment_metadata( $aid, true );
		$meta    = is_array( $meta ) ? $meta : array();
		$backups = get_post_meta( $aid, '_wp_attachment_backup_sizes', true );
		$backups = is_array( $backups ) ? $backups : array();
		$dir     = Path_Guard::dir_of( $main_rel );

		$files = array();
		$add   = static function ( string $rel, string $kind, bool $critical ) use ( &$files ) {
			if ( ! preg_match( '/\.(?:jpe?g|png|gif)$/i', $rel ) || ! Path_Guard::validate_rel( $rel ) ) {
				return;
			}
			if ( ! isset( $files[ $rel ] ) ) {
				$files[ $rel ] = array(
					'kinds'    => array(),
					'critical' => false,
				);
			}
			$files[ $rel ]['kinds'][] = $kind;
			$files[ $rel ]['critical'] = $files[ $rel ]['critical'] || $critical;
		};
		$basename_ok = static function ( $name ) {
			return is_string( $name ) && '' !== $name && wp_basename( $name ) === $name;
		};

		$add( $main_rel, 'main', true );
		if ( ! empty( $meta['original_image'] ) && $basename_ok( $meta['original_image'] ) ) {
			$add( Path_Guard::join( $dir, $meta['original_image'] ), 'original', true );
		}
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size => $data ) {
				if ( is_array( $data ) && ! empty( $data['file'] ) && $basename_ok( $data['file'] ) ) {
					$add( Path_Guard::join( $dir, $data['file'] ), 'size:' . $size, false );
				}
			}
		}
		foreach ( $backups as $key => $data ) {
			if ( is_array( $data ) && ! empty( $data['file'] ) && $basename_ok( $data['file'] ) ) {
				$add( Path_Guard::join( $dir, $data['file'] ), 'backup:' . $key, false );
			}
		}
		if ( ! isset( $files[ $main_rel ] ) ) {
			return array( 'skip' => 'unsupported_type' );
		}
		return array(
			'mime'     => $mime,
			'main_rel' => $main_rel,
			'meta'     => $meta,
			'backups'  => $backups,
			'files'    => $files,
		);
	}

	/**
	 * Main conversion.
	 *
	 * @param int $item_id Item ID.
	 * @param int $aid     Attachment ID.
	 * @param int $run_id  Run ID.
	 */
	private static function convert( int $item_id, int $aid, int $run_id ): array {
		$skip = static function ( string $reason, string $detail = '' ) {
			return array(
				'status' => 'skipped',
				'reason' => $reason,
				'detail' => $detail,
			);
		};
		$fail = static function ( string $reason, string $detail = '' ) {
			return array(
				'status' => 'failed',
				'reason' => $reason,
				'detail' => $detail,
			);
		};

		$found = self::collect_files( $aid );
		if ( isset( $found['fail'] ) ) {
			return $fail( $found['fail'] );
		}
		if ( isset( $found['skip'] ) ) {
			return $skip( $found['skip'] );
		}
		$mime     = $found['mime'];
		$main_rel = $found['main_rel'];
		$meta     = $found['meta'];
		$backups  = $found['backups'];
		$files    = $found['files'];

		$engine = Webp_Encoder::create( (string) Settings::get( 'engine' ) );
		if ( is_wp_error( $engine ) ) {
			return $fail( 'no_engine' );
		}

		// Inspect everything before writing anything.
		$max_mpx = (int) Settings::get( 'max_megapixels' );
		$missing = array();
		foreach ( $files as $rel => $info ) {
			$abs = Path_Guard::readable( 'uploads', $rel );
			if ( is_wp_error( $abs ) ) {
				if ( 'wpmig_missing' !== $abs->get_error_code() ) {
					return $skip( 'unsafe_path' );
				}
				if ( $info['critical'] ) {
					return $skip( 'missing' );
				}
				$missing[ $rel ] = true;
				continue;
			}
			$check = Image_Inspector::inspect( $abs, $engine->name(), $max_mpx );
			if ( ! $check['ok'] ) {
				return $skip( 'already_webp' === $check['reason'] || 'unsupported_content' === $check['reason'] ? 'mime_mismatch' : $check['reason'] );
			}
			$files[ $rel ]['abs']    = $abs;
			$files[ $rel ]['mime']   = $check['mime'];
			$files[ $rel ]['width']  = $check['width'];
			$files[ $rel ]['height'] = $check['height'];
			$files[ $rel ]['bytes']  = (int) filesize( $abs );
		}

		// Snapshot of the original record, before any change.
		Repository::update_item(
			$item_id,
			array(
				'snapshot'      => self::take_snapshot( $aid, $mime ),
				'original_mime' => $mime,
			)
		);

		// Names and pending rows (so an interrupted attempt can be cleaned up).
		$plan = array();
		foreach ( $files as $rel => $info ) {
			if ( isset( $missing[ $rel ] ) ) {
				Repository::insert_file(
					array(
						'item_id'       => $item_id,
						'run_id'        => $run_id,
						'attachment_id' => $aid,
						'kind'          => implode( ',', $info['kinds'] ),
						'old_rel'       => $rel,
						'new_rel'       => '',
						'status'        => 'missing',
					)
				);
				continue;
			}
			$new_rel = File_Namer::target( $rel );
			if ( is_wp_error( $new_rel ) ) {
				self::rollback_attempt( $item_id, $plan, false, $aid );
				return $fail( 'naming', $new_rel->get_error_message() );
			}
			$file_id      = Repository::insert_file(
				array(
					'item_id'       => $item_id,
					'run_id'        => $run_id,
					'attachment_id' => $aid,
					'kind'          => implode( ',', $info['kinds'] ),
					'old_rel'       => $rel,
					'new_rel'       => $new_rel,
					'old_bytes'     => $info['bytes'],
					'status'        => 'pending',
				)
			);
			$plan[ $rel ] = array_merge(
				$info,
				array(
					'id'      => $file_id,
					'new_rel' => $new_rel,
					'temp'    => Path_Guard::temp_rel( $new_rel, self::token( $item_id, $rel ) ),
				)
			);
		}

		// Encode into temp files and validate them.
		$opts = array(
			'quality'        => (int) Settings::get( 'quality' ),
			'lossless'       => (bool) Settings::get( 'lossless' ),
			'max_megapixels' => $max_mpx,
		);
		$before    = 0;
		$after     = 0;
		$precoded  = 0;
		foreach ( $plan as $rel => $p ) {
			if ( is_wp_error( $p['temp'] ) ) {
				self::rollback_attempt( $item_id, $plan, false, $aid );
				return $fail( 'unsafe_path' );
			}
			// A WebP encoded and pixel-checked on another computer, bound to this exact original.
			$bytes = Precoded::take( $rel, $p['abs'] );
			if ( null === $bytes ) {
				$bytes = $engine->encode( $p['abs'], $p['mime'], $opts );
			} else {
				++$precoded;
			}
			if ( is_wp_error( $bytes ) ) {
				self::rollback_attempt( $item_id, $plan, false, $aid );
				return $fail( in_array( $bytes->get_error_code(), array( 'wpmig_mismatch', 'wpmig_unverified' ), true ) ? 'validation' : 'encode', $bytes->get_error_message() );
			}
			$dims     = Image_Inspector::webp_dimensions_from_bytes( substr( $bytes, 0, 40 ) );
			$out_mime = Image_Inspector::mime_from_bytes( substr( $bytes, 0, 64 ) );
			if ( 'image/webp' !== $out_mime || ! $dims ) {
				self::rollback_attempt( $item_id, $plan, false, $aid );
				return $fail(
					'validation',
					sprintf(
						/* translators: 1: engine name, 2: detected type. */
						__( 'The %1$s encoder output is not WebP (got %2$s).', 'webp-migrator' ),
						$engine->name(),
						'' !== $out_mime ? $out_mime : __( 'unknown data', 'webp-migrator' )
					)
				);
			}
			$written = Path_Guard::write_temp( $p['temp'], $bytes );
			unset( $bytes );
			if ( is_wp_error( $written ) ) {
				self::rollback_attempt( $item_id, $plan, false, $aid );
				return $fail( 'write', $written->get_error_message() );
			}
			$temp_abs = Path_Guard::temp_abs( $p['temp'] );
			$real     = is_wp_error( $temp_abs ) ? '' : Image_Inspector::detect_mime( $temp_abs );
			$on_disk  = is_wp_error( $temp_abs ) ? null : Image_Inspector::webp_dimensions( $temp_abs );
			if ( 'image/webp' !== $real || ! $on_disk || $on_disk['width'] !== $p['width'] || $on_disk['height'] !== $p['height'] ) {
				self::rollback_attempt( $item_id, $plan, false, $aid );
				return $fail( 'validation', __( 'The WebP file failed validation (type or dimensions).', 'webp-migrator' ) );
			}
			$plan[ $rel ]['new_bytes'] = (int) filesize( $temp_abs );
			$before                   += $p['bytes'];
			$after                    += $plan[ $rel ]['new_bytes'];
		}

		if ( Settings::get( 'skip_if_larger' ) && $after > $before ) {
			self::rollback_attempt( $item_id, $plan, false, $aid );
			Repository::delete_files_for_item( $item_id );
			return $skip(
				'larger',
				/* translators: 1: original size, 2: WebP size. */
				sprintf( __( '%1$s → %2$s', 'webp-migrator' ), size_format( $before ), size_format( $after ) )
			);
		}

		// Move temps to their final names.
		foreach ( $plan as $rel => $p ) {
			$done = Path_Guard::finalize_temp( $p['temp'], $p['new_rel'] );
			if ( is_wp_error( $done ) ) {
				self::rollback_attempt( $item_id, $plan, false, $aid );
				return $fail( 'write', $done->get_error_message() );
			}
			Repository::update_file(
				(int) $p['id'],
				array(
					'created_by_plugin' => 1,
					'new_bytes'         => (int) $p['new_bytes'],
				)
			);
		}

		// Switch the attachment record.
		self::update_record( $aid, $main_rel, $meta, $backups, $plan );

		foreach ( $plan as $rel => $p ) {
			Repository::update_file( (int) $p['id'], array( 'status' => 'converted' ) );
			Precoded::forget( $rel );
		}
		if ( $precoded > 0 ) {
			Logger::info(
				'precoded',
				/* translators: 1: number of files, 2: attachment ID. */
				sprintf( __( 'Used %1$d WebP files encoded on another computer for attachment #%2$d.', 'webp-migrator' ), $precoded, $aid ),
				array(),
				$run_id,
				$aid
			);
		}

		return array(
			'status'       => 'converted',
			'reason'       => '',
			'detail'       => '',
			'bytes_before' => $before,
			'bytes_after'  => $after,
			'files'        => count( $plan ),
		);
	}

	/**
	 * Undoes a partial attempt: removes temps and created WebP files and pending rows.
	 *
	 * @param int   $item_id         Item ID.
	 * @param array $plan            Plan.
	 * @param bool  $record_switched Whether the record was already switched.
	 * @param int   $aid             Attachment ID.
	 */
	private static function rollback_attempt( int $item_id, array $plan, bool $record_switched, int $aid ): void {
		if ( $record_switched ) {
			$item = Repository::get_item( $item_id );
			if ( $item && ! empty( $item['snapshot'] ) ) {
				self::restore_snapshot( $aid, (string) $item['snapshot'] );
			}
		}
		foreach ( $plan as $p ) {
			if ( ! is_wp_error( $p['temp'] ) ) {
				Path_Guard::delete_temp( $p['temp'] );
			}
			if ( Repository::is_created_webp( (string) $p['new_rel'] ) ) {
				Path_Guard::delete_created_webp( (string) $p['new_rel'] );
			}
			File_Namer::release( (string) $p['new_rel'] );
		}
		Repository::delete_files_for_item( $item_id );
	}

	/**
	 * Points the attachment record at the WebP files.
	 *
	 * @param int    $aid      Attachment ID.
	 * @param string $main_rel Original main relative path.
	 * @param array  $meta     Original metadata.
	 * @param array  $backups  Original backup sizes.
	 * @param array  $plan     Conversion plan keyed by old relative path.
	 */
	private static function update_record( int $aid, string $main_rel, array $meta, array $backups, array $plan ): void {
		global $wpdb;
		$by_base = array();
		$size_of = array();
		foreach ( $plan as $old_rel => $p ) {
			$by_base[ wp_basename( $old_rel ) ] = wp_basename( $p['new_rel'] );
			$size_of[ wp_basename( $old_rel ) ] = (int) $p['new_bytes'];
		}
		$new_main = $plan[ $main_rel ]['new_rel'];

		if ( isset( $meta['file'] ) && is_string( $meta['file'] ) ) {
			$meta['file'] = $new_main;
		}
		if ( isset( $meta['filesize'] ) ) {
			$meta['filesize'] = (int) $plan[ $main_rel ]['new_bytes'];
		}
		if ( ! empty( $meta['original_image'] ) && isset( $by_base[ $meta['original_image'] ] ) ) {
			$meta['original_image'] = $by_base[ $meta['original_image'] ];
		}
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size => $data ) {
				if ( ! is_array( $data ) || empty( $data['file'] ) || ! isset( $by_base[ $data['file'] ] ) ) {
					continue;
				}
				$old                               = $data['file'];
				$meta['sizes'][ $size ]['file']      = $by_base[ $old ];
				$meta['sizes'][ $size ]['mime-type'] = 'image/webp';
				if ( isset( $data['filesize'] ) ) {
					$meta['sizes'][ $size ]['filesize'] = $size_of[ $old ];
				}
			}
		}
		foreach ( $backups as $key => $data ) {
			if ( ! is_array( $data ) || empty( $data['file'] ) || ! isset( $by_base[ $data['file'] ] ) ) {
				continue;
			}
			$old                     = $data['file'];
			$backups[ $key ]['file'] = $by_base[ $old ];
			if ( isset( $data['mime-type'] ) ) {
				$backups[ $key ]['mime-type'] = 'image/webp';
			}
			if ( isset( $data['filesize'] ) ) {
				$backups[ $key ]['filesize'] = $size_of[ $old ];
			}
		}

		update_post_meta( $aid, '_wp_attached_file', $new_main );
		update_post_meta( $aid, '_wp_attachment_metadata', $meta );
		if ( $backups ) {
			update_post_meta( $aid, '_wp_attachment_backup_sizes', $backups );
		}
		// Direct update so post_modified, guid, title and slug stay untouched.
		$wpdb->update( $wpdb->posts, array( 'post_mime_type' => 'image/webp' ), array( 'ID' => $aid ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $aid );
	}

	/**
	 * Serializes the original record. Meta values are kept as raw database strings
	 * (base64 in JSON) so they can be written back byte-for-byte without unserializing.
	 *
	 * @param int    $aid  Attachment ID.
	 * @param string $mime Original MIME.
	 */
	public static function take_snapshot( int $aid, string $mime ): string {
		global $wpdb;
		$keys = self::PROTECTED_META;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN (%s, %s, %s) ORDER BY meta_id ASC",
				$aid,
				$keys[0],
				$keys[1],
				$keys[2]
			),
			ARRAY_A
		);
		$meta = array();
		foreach ( (array) $rows as $row ) {
			$meta[] = array(
				'meta_id'  => (int) $row['meta_id'],
				'meta_key' => (string) $row['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'value'    => base64_encode( (string) $row['meta_value'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			);
		}
		return (string) wp_json_encode(
			array(
				'v'              => 1,
				'post_mime_type' => $mime,
				'meta'           => $meta,
			)
		);
	}

	/**
	 * Restores the record from a snapshot.
	 *
	 * @param int    $aid  Attachment ID.
	 * @param string $json Snapshot JSON.
	 */
	public static function restore_snapshot( int $aid, string $json ): bool {
		global $wpdb;
		$snap = json_decode( $json, true );
		if ( ! is_array( $snap ) || empty( $snap['post_mime_type'] ) || ! isset( $snap['meta'] ) || ! is_array( $snap['meta'] ) ) {
			return false;
		}
		$mime = sanitize_mime_type( (string) $snap['post_mime_type'] );
		$wpdb->update( $wpdb->posts, array( 'post_mime_type' => $mime ), array( 'ID' => $aid ), array( '%s' ), array( '%d' ) );

		$keep = array();
		foreach ( $snap['meta'] as $m ) {
			if ( ! is_array( $m ) || ! isset( $m['meta_key'], $m['value'] ) || ! in_array( $m['meta_key'], self::PROTECTED_META, true ) ) {
				continue;
			}
			$value = base64_decode( (string) $m['value'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $value ) {
				continue;
			}
			$meta_id = (int) ( $m['meta_id'] ?? 0 );
			$exists  = $meta_id ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_id = %d AND post_id = %d AND meta_key = %s", $meta_id, $aid, $m['meta_key'] ) ) : 0;
			if ( $exists ) {
				$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $value ), array( 'meta_id' => $meta_id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			} else {
				$wpdb->insert(
					$wpdb->postmeta,
					array(
						'post_id'    => $aid,
						'meta_key'   => $m['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					),
					array( '%d', '%s', '%s' )
				);
				$meta_id = (int) $wpdb->insert_id;
			}
			$keep[] = $meta_id;
		}
		$keys = self::PROTECTED_META;
		$sql  = "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN (%s, %s, %s)";
		$args = array( $aid, $keys[0], $keys[1], $keys[2] );
		if ( $keep ) {
			$sql .= ' AND meta_id NOT IN (' . Repository::placeholders( $keep, '%d' ) . ')';
			$args = array_merge( $args, $keep );
		}
		$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		wp_cache_delete( $aid, 'post_meta' );
		clean_post_cache( $aid );
		return true;
	}
}
