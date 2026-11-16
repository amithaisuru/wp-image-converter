<?php
/**
 * 301 safety net for old image URLs.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * On a 404 for an uploads path that is in the old → new map, redirect to the WebP.
 * The target is built only from the site's own uploads URL and the stored map.
 */
final class Redirects {

	const MARKER = 'WebP Migrator';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		if ( Settings::get( 'redirects' ) ) {
			add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect' ), 0 );
		}
	}

	/**
	 * Redirects a 404 image request.
	 */
	public static function maybe_redirect(): void {
		if ( ! is_404() || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$uri  = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only parsed and matched against the stored map.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		if ( ! is_string( $path ) || ! preg_match( '/\.(?:jpe?g|png|gif)$/i', $path ) ) {
			return;
		}
		$uploads   = wp_upload_dir( null, false );
		$base_path = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
		$base_path = rtrim( $base_path, '/' );
		if ( 0 !== strpos( $path, $base_path . '/' ) ) {
			return;
		}
		$rel = rawurldecode( substr( $path, strlen( $base_path ) + 1 ) );
		if ( ! Path_Guard::validate_rel( $rel ) ) {
			return;
		}
		$new_rel = Repository::redirect_target( $rel );
		if ( null === $new_rel || ! Path_Guard::validate_rel( $new_rel ) || ! Path_Guard::exists( 'uploads', $new_rel ) ) {
			return;
		}
		$segments = array_map( 'rawurlencode', explode( '/', $new_rel ) );
		$target   = trailingslashit( (string) $uploads['baseurl'] ) . implode( '/', $segments );
		$host     = wp_parse_url( (string) $uploads['baseurl'], PHP_URL_HOST );
		if ( is_string( $host ) ) {
			add_filter(
				'allowed_redirect_hosts',
				static function ( $hosts ) use ( $host ) {
					$hosts[] = $host;
					return $hosts;
				}
			);
		}
		wp_safe_redirect( $target, 301, 'WebP Migrator' );
		exit;
	}

	/**
	 * .htaccess lines that route missing upload images to WordPress.
	 */
	public static function htaccess_lines(): array {
		$uploads   = wp_upload_dir( null, false );
		$base_path = rtrim( (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH ), '/' );
		$home_path = trailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		if ( ! preg_match( '#^[A-Za-z0-9/._~-]*$#', $base_path ) || ! preg_match( '#^[A-Za-z0-9/._~-]*$#', $home_path ) ) {
			return array();
		}
		return array(
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteCond %{REQUEST_FILENAME} !-f',
			'RewriteCond %{REQUEST_URI} ^' . preg_quote( $base_path, null ) . '/.+\.(?:jpe?g|png|gif)$ [NC]',
			'RewriteRule ^ ' . $home_path . 'index.php [L]',
			'</IfModule>',
		);
	}

	/**
	 * .htaccess file of the site root.
	 */
	private static function htaccess_file(): string {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return get_home_path() . '.htaccess';
	}

	/**
	 * Writes the rules at the top of .htaccess, inside plugin markers.
	 */
	public static function write_htaccess_rules(): bool {
		global $is_apache;
		if ( ! $is_apache ) {
			return false;
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		$file  = self::htaccess_file();
		$lines = self::htaccess_lines();
		if ( ! $lines || ( file_exists( $file ) && ! wp_is_writable( $file ) ) || ( ! file_exists( $file ) && ! wp_is_writable( dirname( $file ) ) ) ) {
			return false;
		}
		$current = file_exists( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === strpos( $current, '# BEGIN ' . self::MARKER ) ) {
			// Our rules must run before WordPress' own block, so reserve markers at the top.
			$current = '# BEGIN ' . self::MARKER . "\n# END " . self::MARKER . "\n\n" . $current;
			file_put_contents( $file, $current, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return (bool) insert_with_markers( $file, self::MARKER, $lines );
	}

	/**
	 * Removes the rules and the markers.
	 */
	public static function remove_htaccess_rules(): void {
		$file = self::htaccess_file();
		if ( ! file_exists( $file ) || ! wp_is_writable( $file ) ) {
			return;
		}
		$current = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === strpos( $current, '# BEGIN ' . self::MARKER ) ) {
			return;
		}
		$pattern = '/# BEGIN ' . preg_quote( self::MARKER, '/' ) . '.*?# END ' . preg_quote( self::MARKER, '/' ) . "\r?\n?(\r?\n)?/s";
		$updated = preg_replace( $pattern, '', $current );
		if ( is_string( $updated ) && $updated !== $current ) {
			file_put_contents( $file, $updated, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Syncs .htaccess with the setting.
	 */
	public static function sync_htaccess(): void {
		if ( Settings::get( 'redirects' ) && Settings::get( 'htaccess_rules' ) ) {
			self::write_htaccess_rules();
		} else {
			self::remove_htaccess_rules();
		}
	}

	/**
	 * nginx snippet so missing upload images are passed to WordPress.
	 */
	public static function nginx_redirect_snippet(): string {
		$uploads   = wp_upload_dir( null, false );
		$base_path = rtrim( (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH ), '/' );
		return "location ~* ^" . $base_path . "/.+\\.(?:jpe?g|png|gif)$ {\n    try_files \$uri /index.php?\$args;\n}";
	}

	/**
	 * nginx snippet that denies the trash folder.
	 */
	public static function nginx_trash_snippet(): string {
		$uploads   = wp_upload_dir( null, false );
		$base_path = rtrim( (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH ), '/' );
		$name      = Path_Guard::trash_dirname();
		return 'location ^~ ' . $base_path . '/' . ( '' !== $name ? $name : 'wpmig-trash-…' ) . "/ {\n    deny all;\n    return 404;\n}";
	}
}
