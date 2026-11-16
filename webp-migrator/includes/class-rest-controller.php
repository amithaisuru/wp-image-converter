<?php
/**
 * REST routes for live progress.
 *
 * @package WebPMigrator
 */

namespace WebPMigrator;

use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * GET  /wpmig/v1/status  current run status.
 * POST /wpmig/v1/tick    process one batch while the admin page is open, then return status.
 */
final class REST_Controller {

	const NAMESPACE_V1 = 'wpmig/v1';

	/**
	 * Registers routes.
	 */
	public static function register(): void {
		$args = array(
			'run'   => array(
				'type'              => 'integer',
				'minimum'           => 0,
				'default'           => 0,
				'sanitize_callback' => 'absint',
			),
			'after' => array(
				'type'              => 'integer',
				'minimum'           => 0,
				'default'           => 0,
				'sanitize_callback' => 'absint',
			),
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => $args,
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/tick',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'tick' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Permission check.
	 */
	public static function can_manage(): bool {
		return current_user_can( Installer::CAPABILITY );
	}

	/**
	 * Status of a run (or the active/latest run).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function status( WP_REST_Request $request ): WP_REST_Response {
		$run_id = (int) $request->get_param( 'run' );
		$run    = $run_id ? Repository::get_run( $run_id ) : ( Repository::get_active_run() ?: Repository::latest_run() );
		$data   = Runner::status_payload( $run, (int) $request->get_param( 'after' ) );
		$resp   = new WP_REST_Response( $data );
		$resp->header( 'Cache-Control', 'no-store' );
		return $resp;
	}

	/**
	 * Processes a batch, then returns the status.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function tick( WP_REST_Request $request ): WP_REST_Response {
		$budget = min( 15, (int) Settings::get( 'time_budget' ) );
		Runner::tick( $budget );
		return self::status( $request );
	}
}
