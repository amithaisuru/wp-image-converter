<?php
/**
 * Renders where a reference lives (shared by reports and the media usage pages).
 *
 * @package WebPMigrator
 */

namespace WebPMigrator\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Location rendering. Shows where something is, never the content itself.
 */
final class Locations {

	/**
	 * Location with an edit link where possible.
	 *
	 * @param array $item Row with object_type, object_id, object_ref, table_name, column_name, pk_value.
	 * @return string HTML (escaped).
	 */
	public static function render( array $item ): string {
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
}
