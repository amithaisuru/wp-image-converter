<?php
/**
 * Media Library column and attachment status box.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator\Admin;

use WebPMigrator\Installer;
use WebPMigrator\Labels;
use WebPMigrator\Repository;
use WebPMigrator\Rollback;
use WebPMigrator\Usage_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Media integration.
 */
final class Media_Integration {

	/**
	 * Items preloaded for the current list page.
	 *
	 * @var array|null
	 */
	private static $items = null;

	/**
	 * Usage statuses preloaded for the current list page.
	 *
	 * @var array|null
	 */
	private static $usage = null;

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_filter( 'manage_media_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'add_meta_boxes_attachment', array( __CLASS__, 'meta_box' ) );
	}

	/**
	 * Adds the Format column.
	 *
	 * @param array $columns Columns.
	 */
	public static function columns( $columns ) {
		$columns['wpmig_format'] = __( 'Format', 'webp-migrator' );
		if ( current_user_can( Installer::CAPABILITY ) && Usage_Store::latest_id() ) {
			$columns['wpmig_usage'] = __( 'Usage', 'webp-migrator' );
		}
		return $columns;
	}

	/**
	 * Item for an attachment, loading the whole list page at once.
	 *
	 * @param int $aid Attachment.
	 */
	private static function item( int $aid ): ?array {
		global $wp_query;
		if ( null === self::$items ) {
			$ids = array();
			if ( isset( $wp_query->posts ) && is_array( $wp_query->posts ) ) {
				foreach ( $wp_query->posts as $post ) {
					$ids[] = (int) ( is_object( $post ) ? $post->ID : $post );
				}
			}
			self::$items = Repository::get_items_by_attachments( $ids );
		}
		if ( ! array_key_exists( $aid, self::$items ) ) {
			self::$items[ $aid ] = Repository::get_item_by_attachment( $aid );
		}
		return self::$items[ $aid ];
	}

	/**
	 * Renders the Format column.
	 *
	 * @param string $column Column.
	 * @param int    $aid    Attachment.
	 */
	public static function column( $column, $aid ): void {
		if ( 'wpmig_usage' === $column ) {
			self::usage_column( (int) $aid );
			return;
		}
		if ( 'wpmig_format' !== $column ) {
			return;
		}
		$mime  = (string) get_post_mime_type( (int) $aid );
		$label = strtoupper( str_replace( array( 'image/', 'svg+xml', 'x-icon', 'vnd.microsoft.icon' ), array( '', 'svg', 'ico', 'ico' ), $mime ) );
		echo esc_html( '' !== $label ? $label : '—' );
		$item = self::item( (int) $aid );
		if ( $item ) {
			echo '<br><span class="description">' . esc_html( Labels::status( (string) $item['status'] ) ) . '</span>';
		}
	}

	/**
	 * Usage status of an attachment, loading the whole list page at once.
	 *
	 * @param int $aid Attachment.
	 */
	private static function usage_of( int $aid ): ?array {
		global $wp_query;
		$scan_id = Usage_Store::latest_id();
		if ( null === self::$usage ) {
			$ids = array();
			if ( isset( $wp_query->posts ) && is_array( $wp_query->posts ) ) {
				foreach ( $wp_query->posts as $post ) {
					$ids[] = (int) ( is_object( $post ) ? $post->ID : $post );
				}
			}
			self::$usage = Usage_Store::attachment_statuses( $scan_id, $ids );
		}
		if ( ! array_key_exists( $aid, self::$usage ) ) {
			$one                 = Usage_Store::attachment_statuses( $scan_id, array( $aid ) );
			self::$usage[ $aid ] = $one[ $aid ] ?? null;
		}
		return self::$usage[ $aid ];
	}

	/**
	 * Renders the Usage column.
	 *
	 * @param int $aid Attachment.
	 */
	private static function usage_column( int $aid ): void {
		$usage = self::usage_of( $aid );
		if ( ! $usage ) {
			echo '—';
			return;
		}
		$link = Admin::url(
			'usage',
			array(
				'view'       => 'where',
				'attachment' => $aid,
			)
		);
		echo '<a href="' . esc_url( $link ) . '">' . esc_html( Labels::usage_status( $usage['status'] ) ) . '</a>';
		if ( $usage['refs'] ) {
			/* translators: %d: number of places. */
			echo '<br><span class="description">' . esc_html( sprintf( _n( '%d place', '%d places', $usage['refs'], 'webp-migrator' ), $usage['refs'] ) ) . '</span>';
		}
	}

	/**
	 * Adds the status box on the attachment edit screen.
	 *
	 * @param \WP_Post $post Attachment.
	 */
	public static function meta_box( $post ): void {
		if ( ! current_user_can( Installer::CAPABILITY ) || ! wp_attachment_is_image( $post ) ) {
			return;
		}
		add_meta_box( 'wpmig-status', __( 'WebP Migrator', 'webp-migrator' ), array( __CLASS__, 'render_box' ), 'attachment', 'side', 'low' );
	}

	/**
	 * Status box.
	 *
	 * @param \WP_Post $post Attachment.
	 */
	public static function render_box( $post ): void {
		if ( ! current_user_can( Installer::CAPABILITY ) ) {
			return;
		}
		$item = Repository::get_item_by_attachment( (int) $post->ID );
		/* translators: %s: MIME type. */
		echo '<p>' . esc_html( sprintf( __( 'Current format: %s', 'webp-migrator' ), (string) $post->post_mime_type ) ) . '</p>';
		$scan_id = Usage_Store::latest_id();
		if ( $scan_id ) {
			$usage = Usage_Store::attachment_statuses( $scan_id, array( (int) $post->ID ) )[ (int) $post->ID ] ?? null;
			if ( $usage ) {
				$link = Admin::url(
					'usage',
					array(
						'view'       => 'where',
						'attachment' => (int) $post->ID,
					)
				);
				/* translators: 1: usage status, 2: number of places. */
				echo '<p>' . esc_html( sprintf( __( 'Usage: %1$s (%2$d places)', 'webp-migrator' ), Labels::usage_status( $usage['status'] ), $usage['refs'] ) ) . ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Where used', 'webp-migrator' ) . '</a></p>';
			} else {
				echo '<p>' . esc_html__( 'Usage: not in the latest scan.', 'webp-migrator' ) . '</p>';
			}
		}
		$toggle = wp_nonce_url(
			add_query_arg(
				array(
					'action'        => 'wpmig_exclude',
					'attachment_id' => (int) $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			'wpmig_exclude_' . (int) $post->ID
		);
		if ( ! $item ) {
			echo '<p>' . esc_html__( 'Not processed yet.', 'webp-migrator' ) . '</p>';
			if ( in_array( (string) $post->post_mime_type, \WebPMigrator\Attachment_Converter::CONVERTIBLE, true ) ) {
				echo '<p><a href="' . esc_url( $toggle ) . '">' . esc_html__( 'Exclude from conversion', 'webp-migrator' ) . '</a></p>';
			}
			return;
		}
		if ( 'excluded' === $item['status'] ) {
			echo '<p><a href="' . esc_url( $toggle ) . '">' . esc_html__( 'Include in conversion', 'webp-migrator' ) . '</a></p>';
		} elseif ( in_array( $item['status'], array( 'pending', 'failed', 'skipped', 'restored' ), true ) ) {
			echo '<p><a href="' . esc_url( $toggle ) . '">' . esc_html__( 'Exclude from conversion', 'webp-migrator' ) . '</a></p>';
		}
		/* translators: %s: status. */
		echo '<p>' . esc_html( sprintf( __( 'Status: %s', 'webp-migrator' ), Labels::status( (string) $item['status'] ) ) ) . '</p>';
		if ( '' !== (string) $item['reason'] ) {
			/* translators: %s: reason. */
			echo '<p>' . esc_html( sprintf( __( 'Reason: %s', 'webp-migrator' ), Labels::reason( (string) $item['reason'] ) ) ) . '</p>';
		}
		if ( $item['bytes_after'] ) {
			/* translators: 1: size before, 2: size after. */
			echo '<p>' . esc_html( sprintf( __( 'Size: %1$s → %2$s', 'webp-migrator' ), size_format( (int) $item['bytes_before'], 1 ), size_format( (int) $item['bytes_after'], 1 ) ) ) . '</p>';
		}
		echo '<p><a href="' . esc_url( Admin::url( 'images', array( 'view' => 'files', 'item' => (int) $item['id'] ) ) ) . '">' . esc_html__( 'View files', 'webp-migrator' ) . '</a></p>';
		if ( Rollback::can_rollback( $item ) ) {
			echo '<p><a class="button" href="' . esc_url( Admin::url( 'images', array( 'view' => 'rollback', 'attachment' => (int) $post->ID ) ) ) . '">' . esc_html__( 'Roll back to original', 'webp-migrator' ) . '</a></p>';
		}
	}
}
