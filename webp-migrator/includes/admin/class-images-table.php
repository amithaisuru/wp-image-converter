<?php
/**
 * Images list table.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator\Admin;

use WebPMigrator\Labels;
use WebPMigrator\Repository;
use WebPMigrator\Rollback;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists tracked images with their conversion state.
 */
final class Images_Table extends \WP_List_Table {

	const PER_PAGE = 20;

	const MIMES = array(
		'jpeg' => array( 'image/jpeg', 'image/jpg', 'image/pjpeg' ),
		'png'  => array( 'image/png', 'image/x-png' ),
		'gif'  => array( 'image/gif' ),
		'other' => array( 'image/webp', 'image/svg+xml', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/avif' ),
	);

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'image',
				'plural'   => 'images',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Current status filter.
	 */
	private function status_filter(): string {
		$status = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$all    = array( 'pending', 'converted', 'replaced', 'verified', 'needs_review', 'trashed', 'purged', 'skipped', 'failed', 'excluded', 'rolling_back', 'restored' );
		return in_array( $status, $all, true ) ? $status : '';
	}

	/**
	 * Current type filter.
	 */
	private function mime_filter(): string {
		$mime = isset( $_REQUEST['mime'] ) ? sanitize_key( wp_unslash( $_REQUEST['mime'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		return isset( self::MIMES[ $mime ] ) ? $mime : '';
	}

	/**
	 * Columns.
	 */
	public function get_columns() {
		return array(
			'cb'       => '<input type="checkbox" />',
			'thumb'    => '<span class="screen-reader-text">' . esc_html__( 'Thumbnail', 'webp-migrator' ) . '</span>',
			'title'    => __( 'Image', 'webp-migrator' ),
			'original' => __( 'Original type', 'webp-migrator' ),
			'before'   => __( 'Size before', 'webp-migrator' ),
			'after'    => __( 'Size after', 'webp-migrator' ),
			'status'   => __( 'Status', 'webp-migrator' ),
			'reason'   => __( 'Reason', 'webp-migrator' ),
		);
	}

	/**
	 * Sortable columns.
	 */
	protected function get_sortable_columns() {
		return array(
			'title'  => array( 'attachment_id', false ),
			'before' => array( 'bytes_before', false ),
			'after'  => array( 'bytes_after', false ),
			'status' => array( 'status', false ),
		);
	}

	/**
	 * Bulk actions.
	 */
	protected function get_bulk_actions() {
		return array(
			'retry'         => __( 'Retry conversion', 'webp-migrator' ),
			'retry_replace' => __( 'Retry reference replacement', 'webp-migrator' ),
			'exclude'       => __( 'Exclude', 'webp-migrator' ),
			'include'       => __( 'Include again', 'webp-migrator' ),
			'trash'         => __( 'Move originals to Trash (verified only)', 'webp-migrator' ),
			'force_trash'   => __( 'Force move originals to Trash', 'webp-migrator' ),
			'rollback'      => __( 'Roll back', 'webp-migrator' ),
		);
	}

	/**
	 * Status views.
	 */
	protected function get_views() {
		$counts  = Repository::status_counts();
		$current = $this->status_filter();
		$views   = array();
		$total   = array_sum( $counts );
		$views['all'] = sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url( Admin::url( 'images' ) ),
			'' === $current ? ' class="current" aria-current="page"' : '',
			esc_html__( 'All', 'webp-migrator' ),
			esc_html( number_format_i18n( $total ) )
		);
		foreach ( $counts as $status => $n ) {
			$views[ $status ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( Admin::url( 'images', array( 'status' => $status ) ) ),
				$current === $status ? ' class="current" aria-current="page"' : '',
				esc_html( Labels::status( (string) $status ) ),
				esc_html( number_format_i18n( $n ) )
			);
		}
		return $views;
	}

	/**
	 * Type filter.
	 *
	 * @param string $which top|bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$labels  = array(
			'jpeg'  => 'JPEG',
			'png'   => 'PNG',
			'gif'   => 'GIF',
			'other' => __( 'Other', 'webp-migrator' ),
		);
		$current = $this->mime_filter();
		echo '<div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="wpmig-mime-filter">' . esc_html__( 'Filter by original type', 'webp-migrator' ) . '</label>';
		echo '<select name="mime" id="wpmig-mime-filter"><option value="">' . esc_html__( 'All types', 'webp-migrator' ) . '</option>';
		foreach ( $labels as $key => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $key ), selected( $current, $key, false ), esc_html( $label ) );
		}
		echo '</select>';
		submit_button( __( 'Filter', 'webp-migrator' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * Loads items.
	 */
	public function prepare_items() {
		global $wpdb;
		$items_table = Repository::table( 'items' );
		$where       = array( '1=1' );
		$args        = array( $items_table, $wpdb->posts );

		$status = $this->status_filter();
		if ( '' !== $status ) {
			$where[] = 'i.status = %s';
			$args[]  = $status;
		}
		$mime = $this->mime_filter();
		if ( '' !== $mime ) {
			$where[] = 'i.original_mime IN (' . Repository::placeholders( self::MIMES[ $mime ] ) . ')';
			$args    = array_merge( $args, self::MIMES[ $mime ] );
		}
		$search = isset( $_REQUEST['s'] ) ? trim( sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only search.
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '( p.post_title LIKE %s OR i.attachment_id = %d OR EXISTS ( SELECT 1 FROM %i f WHERE f.item_id = i.id AND ( f.old_rel LIKE %s OR f.new_rel LIKE %s ) ) )';
			$args    = array_merge( $args, array( $like, absint( $search ), Repository::table( 'files' ), $like, $like ) );
		}

		$orderby_map = array(
			'attachment_id' => 'i.attachment_id',
			'bytes_before'  => 'i.bytes_before',
			'bytes_after'   => 'i.bytes_after',
			'status'        => 'i.status',
		);
		$orderby     = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order_sql   = $orderby_map[ $orderby ] ?? 'i.id';
		$dir         = ( isset( $_REQUEST['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_REQUEST['order'] ) ) ) ) ? 'ASC' : 'DESC'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$where_sql = implode( ' AND ', $where );
		$total     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i i LEFT JOIN %i p ON p.ID = i.attachment_id WHERE {$where_sql}", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fragments are constant.
		$page      = $this->get_pagenum();
		$offset    = ( $page - 1 ) * self::PER_PAGE;

		$sql         = "SELECT i.*, p.post_title FROM %i i LEFT JOIN %i p ON p.ID = i.attachment_id WHERE {$where_sql} ORDER BY {$order_sql} {$dir} LIMIT %d OFFSET %d";
		$this->items = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( self::PER_PAGE, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fragments are constant/whitelisted.

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'title' );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Checkbox.
	 *
	 * @param array $item Row.
	 */
	protected function column_cb( $item ) {
		return sprintf(
			'<label class="screen-reader-text" for="wpmig-item-%1$d">%2$s</label><input type="checkbox" id="wpmig-item-%1$d" name="item[]" value="%1$d" />',
			(int) $item['id'],
			esc_html__( 'Select image', 'webp-migrator' )
		);
	}

	/**
	 * Thumbnail.
	 *
	 * @param array $item Row.
	 */
	protected function column_thumb( $item ) {
		$img = wp_get_attachment_image( (int) $item['attachment_id'], array( 60, 60 ), true, array( 'alt' => '' ) );
		return $img ? $img : '';
	}

	/**
	 * Title with row actions.
	 *
	 * @param array $item Row.
	 */
	protected function column_title( $item ) {
		$aid   = (int) $item['attachment_id'];
		$title = '' !== (string) $item['post_title'] ? (string) $item['post_title'] : __( '(no title)', 'webp-migrator' );
		$edit  = get_edit_post_link( $aid );
		$out   = $edit ? '<strong><a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a></strong>' : '<strong>' . esc_html( $title ) . '</strong>';
		/* translators: %d: attachment ID. */
		$out .= '<br><span class="description">' . esc_html( sprintf( __( 'ID %d', 'webp-migrator' ), $aid ) ) . '</span>';

		$actions          = array();
		$actions['files'] = '<a href="' . esc_url( Admin::url( 'images', array( 'view' => 'files', 'item' => (int) $item['id'] ) ) ) . '">' . esc_html__( 'Files', 'webp-migrator' ) . '</a>';
		if ( in_array( $item['status'], array( 'failed', 'skipped', 'restored' ), true ) ) {
			$actions['retry'] = $this->row_link( 'retry', (int) $item['id'], __( 'Retry', 'webp-migrator' ) );
		}
		if ( in_array( $item['status'], array( 'pending', 'failed', 'skipped', 'restored' ), true ) ) {
			$actions['exclude'] = $this->row_link( 'exclude', (int) $item['id'], __( 'Exclude', 'webp-migrator' ) );
		}
		if ( 'excluded' === $item['status'] ) {
			$actions['include'] = $this->row_link( 'include', (int) $item['id'], __( 'Include', 'webp-migrator' ) );
		}
		if ( Rollback::can_rollback( $item ) ) {
			$actions['rollback'] = '<a href="' . esc_url( Admin::url( 'images', array( 'view' => 'rollback', 'attachment' => $aid ) ) ) . '">' . esc_html__( 'Roll back', 'webp-migrator' ) . '</a>';
		}
		return $out . $this->row_actions( $actions );
	}

	/**
	 * Nonce-protected row action link.
	 *
	 * @param string $action  Action.
	 * @param int    $item_id Item ID.
	 * @param string $label   Label.
	 */
	private function row_link( string $action, int $item_id, string $label ): string {
		$url = wp_nonce_url(
			Admin::url(
				'images',
				array(
					'action'     => $action,
					'wpmig_item' => $item_id,
				)
			),
			'wpmig_item_' . $action . '_' . $item_id
		);
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	/**
	 * Other columns.
	 *
	 * @param array  $item   Row.
	 * @param string $column Column.
	 */
	protected function column_default( $item, $column ) {
		switch ( $column ) {
			case 'original':
				return esc_html( strtoupper( str_replace( array( 'image/', 'x-', 'svg+xml', 'vnd.microsoft.icon', 'pjpeg' ), array( '', '', 'svg', 'ico', 'jpeg' ), (string) $item['original_mime'] ) ) );
			case 'before':
				return $item['bytes_before'] ? esc_html( size_format( (int) $item['bytes_before'], 1 ) ) : '—';
			case 'after':
				if ( ! $item['bytes_after'] ) {
					return '—';
				}
				$saved = $item['bytes_before'] ? round( 100 - ( (int) $item['bytes_after'] * 100 / (int) $item['bytes_before'] ) ) : 0;
				/* translators: %s: percentage saved. */
				return esc_html( size_format( (int) $item['bytes_after'], 1 ) ) . '<br><span class="description">' . esc_html( sprintf( __( '%s%% smaller', 'webp-migrator' ), number_format_i18n( $saved ) ) ) . '</span>';
			case 'status':
				$label = Labels::status( (string) $item['status'] );
				$extra = '';
				if ( 'needs_review' === $item['status'] && (int) $item['remaining_refs'] ) {
					/* translators: %d: number of references. */
					$extra = '<br><a href="' . esc_url( Admin::url( 'reports', array( 'type' => 'remaining_ref', 'attachment' => (int) $item['attachment_id'] ) ) ) . '">' . esc_html( sprintf( _n( '%d remaining reference', '%d remaining references', (int) $item['remaining_refs'], 'webp-migrator' ), (int) $item['remaining_refs'] ) ) . '</a>';
				}
				return '<span class="wpmig-badge wpmig-badge--' . esc_attr( (string) $item['status'] ) . '">' . esc_html( $label ) . '</span>' . $extra;
			case 'reason':
				$text = Labels::reason( (string) $item['reason'] );
				if ( '' !== (string) $item['reason_detail'] ) {
					$text .= ( '' !== $text ? ' — ' : '' ) . (string) $item['reason_detail'];
				}
				return esc_html( $text );
		}
		return '';
	}

	/**
	 * Empty state.
	 */
	public function no_items() {
		esc_html_e( 'No images tracked yet. Start a migration to scan the Media Library.', 'webp-migrator' );
	}
}
