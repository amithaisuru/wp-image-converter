<?php
/**
 * Media usage list table: images and files with their usage status.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator\Admin;

use WebPMigrator\Labels;
use WebPMigrator\Usage_Cleanup;
use WebPMigrator\Usage_Store;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * One row per Media Library image (all its files together) or per image file
 * that belongs to no attachment.
 */
final class Usage_Table extends \WP_List_Table {

	const PER_PAGE = 30;

	/**
	 * Scan ID.
	 *
	 * @var int
	 */
	private $scan_id;

	/**
	 * Constructor.
	 *
	 * @param int $scan_id Scan.
	 */
	public function __construct( int $scan_id ) {
		$this->scan_id = $scan_id;
		parent::__construct(
			array(
				'singular' => 'media-file',
				'plural'   => 'media-files',
				'ajax'     => false,
			)
		);
	}

	/** Group of each view: library (Media Library images), stray (files not in the Media Library), trash. */
	const GROUPS = array(
		'unused'     => 'library',
		'weak'       => 'library',
		'used'       => 'library',
		'all'        => 'library',
		'stray'      => 'stray',
		'stray_weak' => 'stray',
		'stray_used' => 'stray',
		'stray_all'  => 'stray',
		'removed'    => 'trash',
	);

	/**
	 * Views: key => [heading of the list] (filters are in Usage_Store::VIEWS).
	 * Every heading names its group, so a list is never mistaken for the other group.
	 */
	public static function views_def(): array {
		return array(
			'unused'     => array( __( 'Unused Media Library images', 'webp-migrator' ) ),
			'weak'       => array( __( 'Media Library images used only in drafts, trashed posts or caches', 'webp-migrator' ) ),
			'used'       => array( __( 'Used Media Library images', 'webp-migrator' ) ),
			'all'        => array( __( 'All Media Library images', 'webp-migrator' ) ),
			'stray'      => array( __( 'Unused files not in the Media Library', 'webp-migrator' ) ),
			'stray_weak' => array( __( 'Files not in the Media Library, used only in drafts, trashed posts or caches', 'webp-migrator' ) ),
			'stray_used' => array( __( 'Used files not in the Media Library', 'webp-migrator' ) ),
			'stray_all'  => array( __( 'All files not in the Media Library', 'webp-migrator' ) ),
			'removed'    => array( __( 'Images and files in the plugin Trash', 'webp-migrator' ) ),
		);
	}

	/**
	 * Current view.
	 */
	public static function current_view(): string {
		$view = isset( $_REQUEST['usage'] ) ? sanitize_key( wp_unslash( $_REQUEST['usage'] ) ) : 'unused'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		return array_key_exists( $view, self::views_def() ) ? $view : 'unused';
	}

	/**
	 * Search term.
	 */
	private static function search(): string {
		return isset( $_REQUEST['s'] ) ? trim( sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
	}

	/**
	 * WHERE clause and arguments for a view (shared with the CSV export and WP-CLI).
	 *
	 * @param int    $scan_id Scan.
	 * @param string $view    View key.
	 * @param string $search  Search term.
	 * @return array{0:string,1:array}
	 */
	public static function where( int $scan_id, string $view, string $search = '' ): array {
		return Usage_Store::view_where( $scan_id, $view, $search );
	}

	/**
	 * Columns.
	 */
	public function get_columns() {
		$columns = array(
			'cb'      => '<input type="checkbox" />',
			'thumb'   => '<span class="screen-reader-text">' . esc_html__( 'Preview', 'webp-migrator' ) . '</span>',
			'file'    => __( 'File', 'webp-migrator' ),
			'size'    => __( 'Size on disk (all sizes)', 'webp-migrator' ),
			'used_in' => __( 'Used in', 'webp-migrator' ),
			'status'  => __( 'Status', 'webp-migrator' ),
		);
		if ( ! self::removable_view() ) {
			unset( $columns['cb'] );
		}
		return $columns;
	}

	/**
	 * Whether rows of the current view can be moved to the Trash.
	 */
	public static function removable_view(): bool {
		return in_array( self::current_view(), Usage_Cleanup::REMOVABLE_VIEWS, true );
	}

	/**
	 * Bulk actions.
	 */
	protected function get_bulk_actions() {
		return self::removable_view() ? array( 'wpmig_remove' => __( 'Move to plugin Trash', 'webp-migrator' ) ) : array();
	}

	/**
	 * Checkbox.
	 *
	 * @param array $item Row.
	 */
	protected function column_cb( $item ) {
		return sprintf(
			'<label class="screen-reader-text" for="wpmig-usage-%1$d">%2$s</label><input type="checkbox" id="wpmig-usage-%1$d" name="file[]" value="%1$d" />',
			(int) $item['id'],
			esc_html__( 'Select image', 'webp-migrator' )
		);
	}

	/**
	 * Sortable columns.
	 */
	protected function get_sortable_columns() {
		return array(
			'file'    => array( 'rel', false ),
			'size'    => array( 'group_bytes', true ),
			'used_in' => array( 'ref_count', true ),
		);
	}

	/**
	 * Loads rows.
	 */
	public function prepare_items() {
		global $wpdb;
		list( $where, $args ) = self::where( $this->scan_id, self::current_view(), self::search() );
		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : 'group_bytes'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby = in_array( $orderby, array( 'rel', 'group_bytes', 'ref_count' ), true ) ? $orderby : 'group_bytes';
		$order   = isset( $_REQUEST['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_REQUEST['order'] ) ) ) ? 'ASC' : 'DESC'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$table   = Usage_Store::files_table();
		$total   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", array_merge( array( $table ), $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- constant fragments.
		$offset  = ( $this->get_pagenum() - 1 ) * self::PER_PAGE;
		$this->items = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY %i {$order}, id ASC LIMIT %d OFFSET %d", array_merge( array( $table ), $args, array( $orderby, self::PER_PAGE, $offset ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- constant fragments.
			ARRAY_A
		);
		$aids = array_filter( array_map( 'intval', wp_list_pluck( $this->items, 'attachment_id' ) ) );
		if ( $aids ) {
			_prime_post_caches( $aids, false, true );
		}
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'file' );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Link to the "where used" view of a row.
	 *
	 * @param array $item Row.
	 */
	public static function where_url( array $item ): string {
		$aid = (int) $item['attachment_id'];
		return Admin::url( 'usage', $aid ? array( 'view' => 'where', 'attachment' => $aid ) : array( 'view' => 'where', 'file' => (int) $item['id'] ) );
	}

	/**
	 * Public URL of an upload (relative path), for previews.
	 *
	 * @param string $rel Relative path.
	 */
	public static function upload_url( string $rel ): string {
		$up = wp_upload_dir( null, false );
		return trailingslashit( (string) $up['baseurl'] ) . implode( '/', array_map( 'rawurlencode', explode( '/', $rel ) ) );
	}

	/**
	 * Preview.
	 *
	 * @param array $item Row.
	 */
	protected function column_thumb( $item ) {
		$aid = (int) $item['attachment_id'];
		if ( $aid ) {
			$img = wp_get_attachment_image( $aid, array( 60, 60 ), false, array( 'loading' => 'lazy', 'alt' => '' ) );
			if ( '' !== $img ) {
				return $img;
			}
		}
		if ( ! empty( $item['on_disk'] ) ) {
			return '<img src="' . esc_url( self::upload_url( (string) $item['rel'] ) ) . '" width="60" height="60" loading="lazy" alt="" class="wpmig-usage__thumb" />';
		}
		return '';
	}

	/**
	 * File and Media Library link.
	 *
	 * @param array $item Row.
	 */
	protected function column_file( $item ) {
		$aid = (int) $item['attachment_id'];
		$out = '<strong><a href="' . esc_url( self::where_url( $item ) ) . '">' . esc_html( (string) $item['rel'] ) . '</a></strong><br>';
		if ( $aid ) {
			$title = get_the_title( $aid );
			$link  = get_edit_post_link( $aid, 'raw' );
			/* translators: 1: attachment title, 2: attachment ID. */
			$label = sprintf( __( 'Media Library: %1$s (#%2$d)', 'webp-migrator' ), '' !== $title ? $title : __( '(no title)', 'webp-migrator' ), $aid );
			$out  .= $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label );
		} else {
			$out .= '<span class="description">' . esc_html__( 'Not in the Media Library', 'webp-migrator' ) . '</span>';
		}
		return $out;
	}

	/**
	 * Other columns.
	 *
	 * @param array  $item   Row.
	 * @param string $column Column.
	 */
	protected function column_default( $item, $column ) {
		switch ( $column ) {
			case 'size':
				$files = (int) $item['group_files'];
				return esc_html( size_format( (int) $item['group_bytes'], 1 ) ?: '—' ) . ( $files > 1
					/* translators: %d: number of files. */
					? '<br><span class="description">' . esc_html( sprintf( _n( '%d file', '%d files', $files, 'webp-migrator' ), $files ) ) . '</span>'
					: '' );
			case 'used_in':
				$n = (int) $item['ref_count'];
				if ( ! $n ) {
					return '—';
				}
				/* translators: %d: number of places. */
				return '<a href="' . esc_url( self::where_url( $item ) ) . '">' . esc_html( sprintf( _n( '%d place', '%d places', $n, 'webp-migrator' ), $n ) ) . '</a>';
			case 'status':
				return '<span class="wpmig-usage-status is-' . esc_attr( (string) $item['status'] ) . '">' . esc_html( Labels::usage_status( (string) $item['status'] ) ) . '</span>';
		}
		return '';
	}

	/**
	 * Empty state.
	 */
	public function no_items() {
		esc_html_e( 'No images in this view.', 'webp-migrator' );
	}
}
