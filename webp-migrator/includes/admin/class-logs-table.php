<?php
/**
 * Event log list table.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator\Admin;

use WebPMigrator\Logger;
use WebPMigrator\Repository;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Filterable event log.
 */
final class Logs_Table extends \WP_List_Table {

	const PER_PAGE = 50;

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'log',
				'plural'   => 'logs',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Level filter.
	 */
	private function level(): string {
		$level = isset( $_REQUEST['level'] ) ? sanitize_key( wp_unslash( $_REQUEST['level'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		return in_array( $level, Logger::LEVELS, true ) ? $level : '';
	}

	/**
	 * Run filter.
	 */
	private function run(): int {
		return isset( $_REQUEST['run'] ) ? absint( wp_unslash( $_REQUEST['run'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
	}

	/**
	 * Columns.
	 */
	public function get_columns() {
		return array(
			'created_at'    => __( 'Time', 'webp-migrator' ),
			'level'         => __( 'Level', 'webp-migrator' ),
			'message'       => __( 'Message', 'webp-migrator' ),
			'run_id'        => __( 'Run', 'webp-migrator' ),
			'attachment_id' => __( 'Image', 'webp-migrator' ),
		);
	}

	/**
	 * Filters.
	 *
	 * @param string $which top|bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$levels = array(
			'info'    => __( 'Info', 'webp-migrator' ),
			'warning' => __( 'Warning', 'webp-migrator' ),
			'error'   => __( 'Error', 'webp-migrator' ),
		);
		echo '<div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="wpmig-level">' . esc_html__( 'Filter by level', 'webp-migrator' ) . '</label>';
		echo '<select name="level" id="wpmig-level"><option value="">' . esc_html__( 'All levels', 'webp-migrator' ) . '</option>';
		foreach ( $levels as $key => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $key ), selected( $this->level(), $key, false ), esc_html( $label ) );
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="wpmig-run">' . esc_html__( 'Filter by run', 'webp-migrator' ) . '</label>';
		echo '<select name="run" id="wpmig-run"><option value="0">' . esc_html__( 'All runs', 'webp-migrator' ) . '</option>';
		foreach ( Repository::get_runs( 100 ) as $run ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				(int) $run['id'],
				selected( $this->run(), (int) $run['id'], false ),
				/* translators: 1: run ID, 2: run type. */
				esc_html( sprintf( __( 'Run #%1$d (%2$s)', 'webp-migrator' ), (int) $run['id'], $run['type'] ) )
			);
		}
		echo '</select>';
		submit_button( __( 'Filter', 'webp-migrator' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * Loads rows.
	 */
	public function prepare_items() {
		global $wpdb;
		$where = array( '1=1' );
		$args  = array( Repository::table( 'log' ) );
		if ( '' !== $this->level() ) {
			$where[] = 'level = %s';
			$args[]  = $this->level();
		}
		if ( $this->run() ) {
			$where[] = 'run_id = %d';
			$args[]  = $this->run();
		}
		$search = isset( $_REQUEST['s'] ) ? trim( sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $search ) {
			$where[] = '( message LIKE %s OR event LIKE %s OR attachment_id = %d )';
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$args    = array_merge( $args, array( $like, $like, absint( $search ) ) );
		}
		$where_sql = implode( ' AND ', $where );
		$total     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where_sql}", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$offset    = ( $this->get_pagenum() - 1 ) * self::PER_PAGE;
		$this->items = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $args, array( self::PER_PAGE, $offset ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'message' );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @param array  $item   Row.
	 * @param string $column Column.
	 */
	protected function column_default( $item, $column ) {
		switch ( $column ) {
			case 'created_at':
				return esc_html( get_date_from_gmt( (string) $item['created_at'], get_option( 'date_format' ) . ' H:i:s' ) );
			case 'level':
				return '<span class="wpmig-level wpmig-level--' . esc_attr( (string) $item['level'] ) . '">' . esc_html( ucfirst( (string) $item['level'] ) ) . '</span>';
			case 'message':
				return esc_html( (string) $item['message'] );
			case 'run_id':
				return (int) $item['run_id'] ? '<a href="' . esc_url( Admin::url( 'migration', array( 'run' => (int) $item['run_id'] ) ) ) . '">#' . (int) $item['run_id'] . '</a>' : '—';
			case 'attachment_id':
				$aid = (int) $item['attachment_id'];
				return $aid ? '<a href="' . esc_url( Admin::url( 'images', array( 's' => (string) $aid ) ) ) . '">#' . $aid . '</a>' : '—';
		}
		return '';
	}

	/**
	 * Empty state.
	 */
	public function no_items() {
		esc_html_e( 'No log entries.', 'webp-migrator' );
	}
}
