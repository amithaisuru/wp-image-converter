<?php
/**
 * Renders every admin page and the REST status route; reports PHP notices from the plugin.
 * Usage: wp eval-file admin-smoke.php
 */
require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user( 1 );
set_current_screen( 'toplevel_page_wpmig' );

$problems = array();
set_error_handler(
	static function ( $no, $str, $file, $line ) use ( &$problems ) {
		if ( false !== strpos( (string) $file, 'webp-migrator' ) ) {
			$problems[] = "$str in " . basename( $file ) . ":$line";
		}
		return true;
	}
);

\WebPMigrator\Admin\Settings_Page::register();

$pages = array(
	array( 'dashboard', array() ),
	array( 'migration', array() ),
	array( 'images', array() ),
	array( 'images', array( 'view' => 'files', 'item' => '1' ) ),
	array( 'images', array( 'view' => 'rollback', 'attachment' => '6' ) ),
	array( 'images', array( 'status' => 'verified', 's' => 'photo' ) ),
	array( 'usage', array() ),
	array( 'usage', array( 'usage' => 'stray' ) ),
	array( 'usage', array( 'usage' => 'used', 's' => 'photo' ) ),
	array( 'usage', array( 'view' => 'where', 'attachment' => '6' ) ),
	array( 'usage', array( 'view' => 'where', 'file' => '1' ) ),
	array( 'usage', array( 'view' => 'remove', 'usage' => 'unused', 'all' => '1' ) ),
	array( 'usage', array( 'view' => 'remove', 'usage' => 'stray', 'ids' => '1,2,3' ) ),
	array( 'usage', array( 'view' => 'remove', 'views' => array( 'unused' ), 'all' => '1' ) ),
	array( 'usage', array( 'view' => 'remove', 'views' => array( 'unused', 'stray' ), 'all' => '1' ) ),
	array( 'usage', array( 'usage' => 'stray_used' ) ),
	array( 'usage', array( 'usage' => 'stray_all' ) ),
	array( 'usage', array( 'usage' => 'removed' ) ),
	array( 'trash', array() ),
	array( 'settings', array() ),
	array( 'logs', array() ),
	array( 'logs', array( 'level' => 'error' ) ),
);
foreach ( array_keys( \WebPMigrator\Labels::finding_types() ) as $type ) {
	$pages[] = array( 'reports', array( 'type' => $type ) );
}

$failed = 0;
foreach ( $pages as $page ) {
	list( $method, $get ) = $page;
	$_GET     = $get;
	$_REQUEST = $get;
	ob_start();
	try {
		\WebPMigrator\Admin\Pages::$method();
		$html = ob_get_clean();
		$ok   = strlen( $html ) > 100 && false === stripos( $html, 'fatal error' );
	} catch ( \Throwable $e ) {
		ob_end_clean();
		$ok   = false;
		$html = $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine();
	}
	$label = $method . ( $get ? ' ' . http_build_query( $get ) : '' );
	if ( $ok ) {
		echo "ok:   page $label (" . strlen( $html ) . " bytes)\n";
	} else {
		++$failed;
		echo "FAIL: page $label: " . substr( $html, 0, 300 ) . "\n";
	}
	if ( preg_match( '#/(?:var|home|usr)/[^\s"<]*wp-content#', $html ) ) {
		++$failed;
		echo "FAIL: absolute path disclosed on page $label\n";
	}
}

$request  = new WP_REST_Request( 'GET', '/wpmig/v1/status' );
$response = rest_do_request( $request );
echo ( 200 === $response->get_status() ? 'ok:   ' : 'FAIL: ' ) . 'REST status ' . $response->get_status() . "\n";
wp_set_current_user( 0 );
$response = rest_do_request( new WP_REST_Request( 'GET', '/wpmig/v1/status' ) );
echo ( in_array( $response->get_status(), array( 401, 403 ), true ) ? 'ok:   ' : 'FAIL: ' ) . 'REST denied for anonymous (' . $response->get_status() . ")\n";

restore_error_handler();
foreach ( array_unique( $problems ) as $problem ) {
	echo "FAIL: PHP notice: $problem\n";
}
echo "\nadmin: " . ( $failed + count( $problems ) ) . " failed\n";
