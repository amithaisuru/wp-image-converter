<?php
/**
 * Findings (report) list table.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator\Admin;

use WebPMigrator\Labels;
use WebPMigrator\Repository;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Shows where references are, never what the content is.
 */
final class Findings_Table extends \WP_List_Table {

	const PER_PAGE = 30;

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'finding',
				'plural'   => 'findings',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Current type.
	 */
	public function type(): string {
		$type = isset( $_REQUEST['type'] ) ? sanitize_key( wp_unslash( $_REQUEST['type'] ) ) : 'remaining_ref'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		return array_key_exists( $type, Labels::finding_types() ) ? $type : 'remaining_ref';
	}

	/**
	 * Show dismissed?
	 */
	private function show_dismissed(): bool {
		return ! empty( $_REQUEST['dismissed'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
	}

	/**
	 * Columns.
	 */
	public function get_columns() {
		$columns = array(
			'cb'         => '<input type="checkbox" />',
			'location'   => __( 'Location', 'webp-migrator' ),
			'attachment' => __( 'Image', 'webp-migrator' ),
			'detail'     => __( 'Details', 'webp-migrator' ),
			'count'      => __( 'Count', 'webp-migrator' ),
			'run'        => __( 'Run', 'webp-migrator' ),
			'status'     => __( 'Status', 'webp-migrator' ),
		);
		if ( in_array( $this->type(), array( 'orphan', 'no_pk', 'encoded', 'foreign_host' ), true ) ) {
			unset( $columns['attachment'] );
		}
		return $columns;
	}

	/**
	 * Bulk actions.
	 */
	protected function get_bulk_actions() {
		$actions = array(
			'dismiss' => __( 'Dismiss', 'webp-migrator' ),
			'reopen'  => __( 'Reopen', 'webp-migrator' ),
		);
		if ( in_array( $this->type(), array( 'remaining_ref', 'file_ref', 'unchangeable', 'conflict' ), true ) ) {
			$actions['retry_replace'] = __( 'Retry replacement for these images', 'webp-migrator' );
			$actions['force_trash']   = __( 'Force move originals to Trash', 'webp-migrator' );
		}
		return $actions;
	}

	/**
	 * Loads rows.
	 */
	public function prepare_items() {
		global $wpdb;
		$where = array( 'type = %s' );
		$args  = array( Repository::table( 'findings' ), $this->type() );
		if ( ! $this->show_dismissed() ) {
			$where[] = "status = 'open'";
		}
		$attachment = isset( $_REQUEST['attachment'] ) ? absint( wp_unslash( $_REQUEST['attachment'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $attachment ) {
			$where[] = 'attachment_id = %d';
			$args[]  = $attachment;
		}
		$where_sql = implode( ' AND ', $where );
		$total     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where_sql}", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- constant fragments.
		$offset    = ( $this->get_pagenum() - 1 ) * self::PER_PAGE;
		$this->items = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $args, array( self::PER_PAGE, $offset ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'location' );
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
			'<label class="screen-reader-text" for="wpmig-finding-%1$d">%2$s</label><input type="checkbox" id="wpmig-finding-%1$d" name="finding[]" value="%1$d" />',
			(int) $item['id'],
			esc_html__( 'Select finding', 'webp-migrator' )
		);
	}

	/**
	 * Location with an edit link where possible.
	 *
	 * @param array $item Row.
	 */
	protected function column_location( $item ) {
		$id   = (int) $item['object_id'];
		$ref  = (string) $item['object_ref'];
		$link = '';
		$name = '';
		switch ( $item['object_type'] ) {
			case 'post':
				$post = $id ? get_post( $id ) : null;
				if ( $post ) {
					$link = (string) get_edit_post_link( $id, 'raw' );
					$name = sprintf( '%1$s (%2$s #%3$d)', '' !== $post->post_title ? $post->post_title : __( '(no title)', 'webp-migrator' ), $post->post_type, $id );
				}
				break;
			case 'comment':
				$link = $id ? admin_url( 'comment.php?action=editcomment&c=' . $id ) : '';
				/* translators: %d: comment ID. */
				$name = sprintf( __( 'Comment #%d', 'webp-migrator' ), $id );
				break;
			case 'term':
				$term = $id ? get_term( $id ) : null;
				if ( $term && ! is_wp_error( $term ) ) {
					$link = (string) get_edit_term_link( $term );
					$name = sprintf( '%1$s (%2$s)', $term->name, $term->taxonomy );
				}
				break;
			case 'user':
				$link = $id ? get_edit_user_link( $id ) : '';
				/* translators: %d: user ID. */
				$name = sprintf( __( 'User #%d', 'webp-migrator' ), $id );
				break;
			case 'option':
				/* translators: %s: option name. */
				$name = sprintf( __( 'Option: %s', 'webp-migrator' ), $ref );
				$ref  = '';
				break;
			case 'file':
				$name = sprintf( 'wp-content/%s', $ref );
				$ref  = '';
				break;
			case 'upload':
				$name = $ref;
				$ref  = '';
				break;
		}
		$out = '';
		if ( '' !== $name ) {
			$out = $link ? '<strong><a href="' . esc_url( $link ) . '">' . esc_html( $name ) . '</a></strong>' : '<strong>' . esc_html( $name ) . '</strong>';
		}
		if ( '' !== (string) $item['table_name'] ) {
			$where = (string) $item['table_name'];
			if ( '' !== (string) $item['column_name'] ) {
				$where .= '.' . $item['column_name'];
			}
			if ( '' !== (string) $item['pk_value'] ) {
				$where .= ' #' . $item['pk_value'];
			}
			if ( '' !== $ref ) {
				$where .= ' (' . $ref . ')';
			}
			$out .= ( '' !== $out ? '<br>' : '' ) . '<code>' . esc_html( $where ) . '</code>';
		}
		return $out;
	}

	/**
	 * Image column.
	 *
	 * @param array $item Row.
	 */
	protected function column_attachment( $item ) {
		$aid = (int) $item['attachment_id'];
		if ( ! $aid ) {
			return '—';
		}
		$title = get_the_title( $aid );
		$link  = Admin::url(
			'images',
			array(
				's' => (string) $aid,
			)
		);
		return '<a href="' . esc_url( $link ) . '">' . esc_html( '' !== $title ? $title : '#' . $aid ) . '</a>';
	}

	/**
	 * Other columns.
	 *
	 * @param array  $item   Row.
	 * @param string $column Column.
	 */
	protected function column_default( $item, $column ) {
		switch ( $column ) {
			case 'detail':
				$detail = (string) $item['detail'];
				if ( in_array( $item['type'], array( 'unchangeable', 'conflict', 'encoded' ), true ) ) {
					$detail = Labels::issue( $detail );
				} elseif ( 'foreign_host' === $item['type'] ) {
					/* translators: %s: host name. */
					$detail = sprintf( __( 'Host: %s (left unchanged)', 'webp-migrator' ), $detail );
				} elseif ( 'no_pk' === $item['type'] ) {
					$detail = __( 'No single-column primary key; not scanned.', 'webp-migrator' );
				}
				return esc_html( $detail );
			case 'count':
				return (int) $item['count'] ? esc_html( number_format_i18n( (int) $item['count'] ) ) : '—';
			case 'run':
				return esc_html( '#' . (int) $item['run_id'] );
			case 'status':
				return 'open' === $item['status'] ? esc_html__( 'Open', 'webp-migrator' ) : esc_html__( 'Dismissed', 'webp-migrator' );
		}
		return '';
	}

	/**
	 * Empty state.
	 */
	public function no_items() {
		esc_html_e( 'Nothing to report here.', 'webp-migrator' );
	}
}
