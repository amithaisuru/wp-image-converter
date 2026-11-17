<?php
/**
 * REST routes for encoding on another computer (tools/wpmig_local_encode.py).
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * GET    /wpmig/v1/offload/files   attachments and files still to convert, plus the encoding settings.
 * GET    /wpmig/v1/offload/source  raw bytes of one original file.
 * POST   /wpmig/v1/offload/upload  stores a WebP for one original (raw request body).
 * DELETE /wpmig/v1/offload         deletes every stored WebP.
 *
 * Only the encoding moves off the server. Conversion, reference replacement, trash
 * and rollback still happen in a normal run, which uses the stored files.
 */
final class Offload_Controller {

	/**
	 * Registers routes.
	 */
	public static function register(): void {
		$file_args = array(
			'attachment' => array(
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			),
			'rel'        => array(
				'type'     => 'string',
				'required' => true,
			),
		);
		$perm      = array( REST_Controller::class, 'can_manage' );

		register_rest_route(
			REST_Controller::NAMESPACE_V1,
			'/offload/files',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'files' ),
				'permission_callback' => $perm,
				'args'                => array(
					'after' => array(
						'type'              => 'integer',
						'minimum'           => 0,
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'limit' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 25,
					),
				),
			)
		);
		register_rest_route(
			REST_Controller::NAMESPACE_V1,
			'/offload/source',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'source' ),
				'permission_callback' => $perm,
				'args'                => $file_args,
			)
		);
		register_rest_route(
			REST_Controller::NAMESPACE_V1,
			'/offload/upload',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'upload' ),
				'permission_callback' => $perm,
				'args'                => array_merge(
					$file_args,
					array(
						'sha1' => array(
							'type'     => 'string',
							'required' => true,
							'pattern'  => '^[A-Fa-f0-9]{40}$',
						),
					)
				),
			)
		);
		register_rest_route(
			REST_Controller::NAMESPACE_V1,
			'/offload',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'clear' ),
				'permission_callback' => $perm,
			)
		);
	}

	/**
	 * Lists convertible attachments after a cursor.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function files( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$mimes = Attachment_Converter::CONVERTIBLE;
		$limit = (int) $request->get_param( 'limit' );
		$ids   = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d AND post_mime_type IN (" . Repository::placeholders( $mimes ) . ') ORDER BY ID ASC LIMIT %d',
					array_merge( array( (int) $request->get_param( 'after' ) ), $mimes, array( $limit ) )
				)
			)
		);
		$items = Repository::get_items_by_attachments( $ids );
		$out   = array();
		foreach ( $ids as $aid ) {
			if ( isset( $items[ $aid ] ) && in_array( $items[ $aid ]['status'], array( 'excluded', 'converted' ), true ) ) {
				$out[] = array(
					'id'   => $aid,
					'skip' => (string) $items[ $aid ]['status'],
				);
				continue;
			}
			$found = Attachment_Converter::collect_files( $aid );
			if ( isset( $found['skip'] ) || isset( $found['fail'] ) ) {
				$out[] = array(
					'id'   => $aid,
					'skip' => (string) ( $found['skip'] ?? $found['fail'] ),
				);
				continue;
			}
			$files = array();
			foreach ( $found['files'] as $rel => $info ) {
				$abs     = Path_Guard::readable( 'uploads', $rel );
				$files[] = array(
					'rel'      => $rel,
					'kinds'    => $info['kinds'],
					'bytes'    => is_wp_error( $abs ) ? 0 : (int) filesize( $abs ),
					'missing'  => is_wp_error( $abs ),
					'precoded' => Precoded::has( $rel ),
				);
			}
			$out[] = array(
				'id'    => $aid,
				'files' => $files,
			);
		}
		$resp = new WP_REST_Response(
			array(
				'settings'    => array(
					'quality'        => (int) Settings::get( 'quality' ),
					'lossless'       => (bool) Settings::get( 'lossless' ),
					'max_megapixels' => (int) Settings::get( 'max_megapixels' ),
				),
				'attachments' => $out,
				'next_after'  => count( $ids ) === $limit ? (int) end( $ids ) : 0,
				'stored'      => Precoded::count(),
			)
		);
		$resp->header( 'Cache-Control', 'no-store' );
		return $resp;
	}

	/**
	 * Sends one original file. Ends the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_Error On failure only.
	 */
	public static function source( WP_REST_Request $request ) {
		$abs = self::original( (int) $request->get_param( 'attachment' ), (string) $request->get_param( 'rel' ) );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Length: ' . filesize( $abs ) );
		header( 'X-WPMig-SHA1: ' . sha1_file( $abs ) );
		readfile( $abs ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/**
	 * Stores an uploaded WebP after checking it belongs to the original.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function upload( WP_REST_Request $request ) {
		$rel = (string) $request->get_param( 'rel' );
		$abs = self::original( (int) $request->get_param( 'attachment' ), $rel );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		$body = (string) $request->get_body();
		if ( '' === $body ) {
			return new WP_Error( 'wpmig_empty', __( 'The request body is empty (it may be larger than post_max_size).', 'webp-migrator' ), array( 'status' => 400 ) );
		}
		if ( strlen( $body ) > Precoded::MAX_BYTES ) {
			return new WP_Error( 'wpmig_too_big', __( 'The WebP file is too large.', 'webp-migrator' ), array( 'status' => 413 ) );
		}
		if ( 'image/webp' !== Image_Inspector::mime_from_bytes( substr( $body, 0, 64 ) ) ) {
			return new WP_Error( 'wpmig_not_webp', __( 'The uploaded data is not a WebP image.', 'webp-migrator' ), array( 'status' => 400 ) );
		}
		$sha1 = strtolower( (string) $request->get_param( 'sha1' ) );
		if ( sha1_file( $abs ) !== $sha1 ) {
			return new WP_Error( 'wpmig_changed', __( 'The original on the server is not the file this WebP was made from.', 'webp-migrator' ), array( 'status' => 409 ) );
		}
		$check = Image_Inspector::inspect( $abs, Webp_Encoder::resolve_engine( (string) Settings::get( 'engine' ) ), (int) Settings::get( 'max_megapixels' ) );
		if ( ! $check['ok'] ) {
			return new WP_Error( 'wpmig_skipped', Labels::reason( $check['reason'] ), array( 'status' => 422 ) );
		}
		$dims = Image_Inspector::webp_dimensions_from_bytes( substr( $body, 0, 40 ) );
		if ( ! $dims || $dims['width'] !== $check['width'] || $dims['height'] !== $check['height'] ) {
			return new WP_Error( 'wpmig_dimensions', __( 'The WebP dimensions do not match the original.', 'webp-migrator' ), array( 'status' => 400 ) );
		}
		$stored = Precoded::store( $rel, $sha1, $body );
		if ( is_wp_error( $stored ) ) {
			$stored->add_data( array( 'status' => 500 ) );
			return $stored;
		}
		return new WP_REST_Response(
			array(
				'stored' => true,
				'bytes'  => strlen( $body ),
			)
		);
	}

	/**
	 * Deletes every stored WebP.
	 */
	public static function clear(): WP_REST_Response {
		return new WP_REST_Response( array( 'deleted' => Precoded::clear() ) );
	}

	/**
	 * Absolute path of an original that belongs to a convertible attachment.
	 *
	 * @param int    $aid Attachment ID.
	 * @param string $rel Uploads-relative path.
	 * @return string|WP_Error
	 */
	private static function original( int $aid, string $rel ) {
		$found = Attachment_Converter::collect_files( $aid );
		if ( isset( $found['skip'] ) || isset( $found['fail'] ) ) {
			return new WP_Error( 'wpmig_not_convertible', __( 'This attachment is not converted.', 'webp-migrator' ), array( 'status' => 404 ) );
		}
		if ( ! isset( $found['files'][ $rel ] ) ) {
			return new WP_Error( 'wpmig_not_attachment_file', __( 'This file does not belong to the attachment.', 'webp-migrator' ), array( 'status' => 404 ) );
		}
		$abs = Path_Guard::readable( 'uploads', $rel );
		if ( is_wp_error( $abs ) ) {
			$abs->add_data( array( 'status' => 404 ) );
		}
		return $abs;
	}
}
