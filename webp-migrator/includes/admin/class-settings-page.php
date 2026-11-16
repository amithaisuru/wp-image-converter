<?php
/**
 * Settings page (Settings API).
 *
 * @package WebPMigrator
 */

namespace WebPMigrator\Admin;

use WebPMigrator\Redirects;
use WebPMigrator\Settings;
use WebPMigrator\Webp_Encoder;

defined( 'ABSPATH' ) || exit;

/**
 * Registers sections and fields.
 */
final class Settings_Page {

	const GROUP = 'wpmig_settings_group';
	const PAGE  = 'wpmig-settings';

	/**
	 * Registers the setting.
	 */
	public static function register(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);

		$sections = array(
			'conversion' => __( 'Conversion', 'webp-migrator' ),
			'scope'      => __( 'Scope', 'webp-migrator' ),
			'processing' => __( 'Processing', 'webp-migrator' ),
			'safety'     => __( 'Trash, redirects and new uploads', 'webp-migrator' ),
			'reports'    => __( 'Reports', 'webp-migrator' ),
			'uninstall'  => __( 'Uninstall', 'webp-migrator' ),
		);
		foreach ( $sections as $id => $title ) {
			add_settings_section( 'wpmig_' . $id, $title, '__return_false', self::PAGE );
		}

		$fields = array(
			array( 'quality', __( 'JPEG quality', 'webp-migrator' ), 'conversion', 'number', array( 'min' => 1, 'max' => 100, 'help' => __( 'Lossy quality for JPEG images (default 82).', 'webp-migrator' ) ) ),
			array( 'lossless', __( 'Lossless PNG and GIF', 'webp-migrator' ), 'conversion', 'checkbox', array( 'help' => __( 'Convert PNG and static GIF losslessly, keeping transparency.', 'webp-migrator' ) ) ),
			array( 'engine', __( 'Image engine', 'webp-migrator' ), 'conversion', 'engine', array() ),
			array( 'skip_if_larger', __( 'Skip if larger', 'webp-migrator' ), 'conversion', 'checkbox', array( 'help' => __( 'Skip an image when its WebP files would be larger in total than the originals.', 'webp-migrator' ) ) ),
			array( 'max_megapixels', __( 'Megapixel limit', 'webp-migrator' ), 'conversion', 'number', array( 'min' => 1, 'max' => 500, 'help' => __( 'Images above this size are skipped (protection against decompression bombs).', 'webp-migrator' ) ) ),
			array( 'include_revisions', __( 'Revisions', 'webp-migrator' ), 'scope', 'checkbox', array( 'help' => __( 'Also rewrite references inside post revisions.', 'webp-migrator' ) ) ),
			array( 'excluded_tables', __( 'Excluded tables', 'webp-migrator' ), 'scope', 'lines', array( 'help' => __( 'One table name per line (with prefix). These tables are not scanned.', 'webp-migrator' ) ) ),
			array( 'extra_bases', __( 'Extra URL bases', 'webp-migrator' ), 'scope', 'lines', array( 'help' => __( 'Other URLs that point to your uploads folder, one per line, e.g. https://cdn.example.com/wp-content/uploads or https://old-domain.com/wp-content/uploads.', 'webp-migrator' ) ) ),
			array( 'allowed_hosts', __( 'Host allowlist', 'webp-migrator' ), 'scope', 'lines', array( 'help' => __( 'Extra host names whose upload URLs may be rewritten (old domain, staging domain, CDN). URLs on other hosts are left unchanged and reported.', 'webp-migrator' ) ) ),
			array( 'batch_size', __( 'Images per batch', 'webp-migrator' ), 'processing', 'number', array( 'min' => 1, 'max' => 50 ) ),
			array( 'db_batch_size', __( 'Database rows per batch', 'webp-migrator' ), 'processing', 'number', array( 'min' => 10, 'max' => 1000 ) ),
			array( 'time_budget', __( 'Time budget (seconds)', 'webp-migrator' ), 'processing', 'number', array( 'min' => 5, 'max' => 120, 'help' => __( 'Maximum time per background batch. Capped at 60% of max_execution_time.', 'webp-migrator' ) ) ),
			array( 'trash_retention_days', __( 'Trash retention (days)', 'webp-migrator' ), 'safety', 'number', array( 'min' => 0, 'max' => 3650, 'help' => __( 'Originals in the Trash are deleted permanently after this many days. 0 = never.', 'webp-migrator' ) ) ),
			array( 'redirects', __( 'Redirect old URLs', 'webp-migrator' ), 'safety', 'checkbox', array( 'help' => __( 'Send a 301 redirect to the WebP file when an old image URL returns 404.', 'webp-migrator' ) ) ),
			array( 'htaccess_rules', __( 'Write .htaccess rules', 'webp-migrator' ), 'safety', 'checkbox', array( 'help' => __( 'Apache only: add rules (inside WebP Migrator markers, removed on deactivation) that pass missing image requests to WordPress.', 'webp-migrator' ) ) ),
			array( 'convert_uploads', __( 'Convert new uploads', 'webp-migrator' ), 'safety', 'checkbox', array( 'help' => __( 'Convert new JPEG/PNG/GIF uploads to WebP before WordPress creates the attachment, so all sizes are WebP. The original upload goes to the Trash.', 'webp-migrator' ) ) ),
			array( 'scan_code_files', __( 'Scan theme and plugin files', 'webp-migrator' ), 'reports', 'checkbox', array( 'help' => __( 'Report (never edit) CSS, JS and PHP files that reference old upload paths.', 'webp-migrator' ) ) ),
			array( 'report_orphans', __( 'Report orphaned files', 'webp-migrator' ), 'reports', 'checkbox', array( 'help' => __( 'Report image files in uploads that belong to no attachment.', 'webp-migrator' ) ) ),
			array( 'delete_data_on_uninstall', __( 'Delete data on uninstall', 'webp-migrator' ), 'uninstall', 'checkbox', array( 'help' => __( 'Remove the plugin’s tables and settings when it is deleted. Converted images and updated references are never reverted.', 'webp-migrator' ) ) ),
			array( 'delete_trash_on_uninstall', __( 'Delete Trash on uninstall', 'webp-migrator' ), 'uninstall', 'checkbox', array( 'help' => __( 'Also delete the Trash folder with all original images when the plugin is deleted.', 'webp-migrator' ) ) ),
		);
		foreach ( $fields as $field ) {
			list( $key, $label, $section, $type, $extra ) = $field;
			add_settings_field(
				'wpmig_' . $key,
				$label,
				array( __CLASS__, 'field' ),
				self::PAGE,
				'wpmig_' . $section,
				array_merge(
					$extra,
					array(
						'key'       => $key,
						'type'      => $type,
						'label_for' => 'checkbox' === $type ? null : 'wpmig-' . $key,
					)
				)
			);
		}
	}

	/**
	 * Renders a field.
	 *
	 * @param array $args Args.
	 */
	public static function field( array $args ): void {
		$key   = (string) $args['key'];
		$value = Settings::get( $key );
		$name  = Settings::OPTION . '[' . $key . ']';
		$id    = 'wpmig-' . $key;
		$help  = isset( $args['help'] ) ? (string) $args['help'] : '';
		$desc  = '' !== $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '';

		switch ( $args['type'] ) {
			case 'number':
				printf(
					'<input type="number" class="small-text" id="%1$s" name="%2$s" value="%3$d" min="%4$d" max="%5$d"%6$s />',
					esc_attr( $id ),
					esc_attr( $name ),
					(int) $value,
					(int) $args['min'],
					(int) $args['max'],
					$desc // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				);
				break;
			case 'checkbox':
				printf(
					'<label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s%4$s /> %5$s</label>',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( (bool) $value, true, false ),
					$desc, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
					esc_html__( 'Enabled', 'webp-migrator' )
				);
				break;
			case 'lines':
				printf(
					'<textarea class="large-text code" rows="4" id="%1$s" name="%2$s"%3$s>%4$s</textarea>',
					esc_attr( $id ),
					esc_attr( $name ),
					$desc, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
					esc_textarea( implode( "\n", (array) $value ) )
				);
				break;
			case 'engine':
				$options = array(
					'auto'    => __( 'Automatic (Imagick, then GD)', 'webp-migrator' ),
					'imagick' => __( 'Imagick', 'webp-migrator' ),
					'gd'      => __( 'GD', 'webp-migrator' ),
				);
				printf( '<select id="%1$s" name="%2$s" aria-describedby="%3$s">', esc_attr( $id ), esc_attr( $name ), esc_attr( $id . '-help' ) );
				foreach ( $options as $option => $label ) {
					printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $option ), selected( $value, $option, false ), esc_html( $label ) );
				}
				echo '</select>';
				$help = sprintf(
					/* translators: 1: Imagick availability, 2: GD availability. */
					__( 'Imagick WebP: %1$s. GD WebP: %2$s. Imagick keeps ICC color profiles and converts CMYK to sRGB.', 'webp-migrator' ),
					Webp_Encoder::imagick_available() ? __( 'available', 'webp-migrator' ) : __( 'not available', 'webp-migrator' ),
					Webp_Encoder::gd_available() ? __( 'available', 'webp-migrator' ) : __( 'not available', 'webp-migrator' )
				);
				break;
		}
		if ( '' !== $help ) {
			printf( '<p class="description" id="%1$s">%2$s</p>', esc_attr( $id . '-help' ), esc_html( $help ) );
		}
	}

	/**
	 * Renders the page.
	 */
	public static function render(): void {
		echo '<form action="' . esc_url( admin_url( 'options.php' ) ) . '" method="post">';
		settings_fields( self::GROUP );
		do_settings_sections( self::PAGE );
		submit_button();
		echo '</form>';

		echo '<h2>' . esc_html__( 'Server snippets', 'webp-migrator' ) . '</h2>';
		echo '<p>' . esc_html__( 'nginx: pass missing image requests to WordPress so the redirect safety net works.', 'webp-migrator' ) . '</p>';
		echo '<pre class="wpmig-snippet"><code>' . esc_html( Redirects::nginx_redirect_snippet() ) . '</code></pre>';
		echo '<p>' . esc_html__( 'nginx: never serve the Trash folder (Apache and IIS are protected by the .htaccess and web.config files in it).', 'webp-migrator' ) . '</p>';
		echo '<pre class="wpmig-snippet"><code>' . esc_html( Redirects::nginx_trash_snippet() ) . '</code></pre>';
		$lines = Redirects::htaccess_lines();
		if ( $lines ) {
			echo '<p>' . esc_html__( 'Apache: rules written to .htaccess when “Write .htaccess rules” is enabled.', 'webp-migrator' ) . '</p>';
			echo '<pre class="wpmig-snippet"><code>' . esc_html( implode( "\n", $lines ) ) . '</code></pre>';
		}
	}
}
