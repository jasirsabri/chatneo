<?php
/**
 * REST API for the admin screens, under /wp-json/chatneo/v1.
 *
 *   GET  /submissions            List, with filters, search, sort, paging.
 *   POST /submissions/retry      Resend chosen submissions to their CRM.
 *   POST /submissions/delete     Delete chosen submissions (managers only).
 *   GET  /crm/fields             A record type's fields, read live from the
 *                                CRM (managers only; used by Route Builder).
 *   GET  /routes                 Every route, plus the CRMs on offer (managers).
 *   POST /routes                 Save every route at once (managers).
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCW_REST {

	const NS = 'chatneo/v1';

	/**
	 * Most rows one retry/delete request handles, so a slow CRM (10s per
	 * push at worst) can't push the request past PHP's time limit.
	 */
	const MAX_BATCH = 20;

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public static function can_view() {
		return current_user_can( WCW_Access::CAP_VIEW );
	}

	public static function can_manage() {
		return current_user_can( WCW_Access::CAP_MANAGE );
	}

	public function register_routes() {
		register_rest_route(
			self::NS,
			'/submissions',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_submissions' ),
				'permission_callback' => array( __CLASS__, 'can_view' ),
				'args'                => array(
					'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
					'per_page' => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
					'search'   => array( 'type' => 'string', 'default' => '' ),
					'route'    => array( 'type' => 'string', 'default' => '' ),
					'status'   => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'sent', 'failed', 'not_set_up', 'unfinished' ) ),
					'orderby'  => array( 'type' => 'string', 'default' => 'date', 'enum' => array( 'date', 'name' ) ),
					'order'    => array( 'type' => 'string', 'default' => 'desc', 'enum' => array( 'asc', 'desc' ) ),
				),
			)
		);

		$ids_arg = array(
			'ids' => array(
				'type'     => 'array',
				'required' => true,
				'items'    => array( 'type' => 'integer', 'minimum' => 1 ),
				'maxItems' => self::MAX_BATCH,
			),
		);

		register_rest_route(
			self::NS,
			'/submissions/retry',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'retry_submissions' ),
				'permission_callback' => array( __CLASS__, 'can_view' ),
				'args'                => $ids_arg,
			)
		);

		register_rest_route(
			self::NS,
			'/submissions/delete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'delete_submissions' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => $ids_arg,
			)
		);

		register_rest_route(
			self::NS,
			'/routes',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_routes' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_routes' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
					'args'                => array(
						'routes' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => 50,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
					'args'                => array(
						'settings' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/crm/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test_crm' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'base_url'   => array( 'type' => 'string', 'default' => '' ),
					'api_key'    => array( 'type' => 'string', 'default' => '' ),
					'api_secret' => array( 'type' => 'string', 'default' => '' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/crm/fields',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'crm_fields' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'connector'   => array( 'type' => 'string', 'required' => true ),
					'record_type' => array( 'type' => 'string', 'required' => true ),
				),
			)
		);
	}

	/**
	 * GET /submissions
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function list_submissions( $request ) {
		$result = WCW_DB::query_submissions(
			array(
				'route'    => sanitize_key( $request['route'] ),
				'status'   => $request['status'],
				'search'   => sanitize_text_field( $request['search'] ),
				'orderby'  => $request['orderby'],
				'order'    => $request['order'],
				'per_page' => $request['per_page'],
				'page'     => $request['page'],
			)
		);

		$settings = WCW_Settings::get_settings();
		$items    = array();
		foreach ( $result['rows'] as $row ) {
			$items[] = self::prepare_submission( $row, $settings );
		}

		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / (int) $request['per_page'] ) ) );
		return $response;
	}

	/**
	 * POST /submissions/retry
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function retry_submissions( $request ) {
		$settings = WCW_Settings::get_settings();
		$results  = array();
		$sent     = 0;
		$not_sent = 0;
		$skipped  = 0;

		foreach ( array_unique( array_map( 'absint', (array) $request['ids'] ) ) as $id ) {
			$row = WCW_DB::get_submission( $id );
			if ( ! $row ) {
				continue;
			}

			$blocker = WCW_CRM::retry_blocker( $settings, $row );
			if ( '' !== $blocker ) {
				++$skipped;
				$results[] = array(
					'id'      => (int) $id,
					'success' => false,
					'skipped' => true,
					'error'   => $blocker,
				);
				continue;
			}

			$outcome = WCW_CRM::retry_submission( $row );
			$outcome['success'] ? ++$sent : ++$not_sent;
			$results[] = array(
				'id'      => (int) $id,
				'success' => (bool) $outcome['success'],
				'skipped' => false,
				'error'   => $outcome['success'] ? '' : (string) $outcome['error'],
				'item'    => self::prepare_submission( WCW_DB::get_submission( $id ), $settings ),
			);
		}

		return rest_ensure_response(
			array(
				'sent'     => $sent,
				'not_sent' => $not_sent,
				'skipped'  => $skipped,
				'results'  => $results,
			)
		);
	}

	/**
	 * POST /submissions/delete
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function delete_submissions( $request ) {
		$deleted = 0;
		foreach ( array_unique( array_map( 'absint', (array) $request['ids'] ) ) as $id ) {
			if ( WCW_DB::delete_submission( $id ) ) {
				++$deleted;
			}
		}
		return rest_ensure_response( array( 'deleted' => $deleted ) );
	}

	/**
	 * Routes as the Route Builder edits them, plus what it needs to offer
	 * choices: the CRMs and their record types, and whether a CRM
	 * connection exists at all.
	 */
	public static function routes_payload() {
		$connectors = array();
		foreach ( WCW_CRM::connectors() as $connector ) {
			$connectors[] = array(
				'id'           => $connector->id(),
				'label'        => $connector->label(),
				'record_types' => $connector->record_types(),
				'default_type' => $connector->default_record_type(),
			);
		}

		$routes = array();
		foreach ( WCW_Routes::get_routes() as $route ) {
			// Fill in keys older saved routes may lack, so the editor can
			// rely on one shape.
			$crm = isset( $route['crm'] ) && is_array( $route['crm'] ) ? $route['crm'] : array();
			$route['crm'] = array(
				'enabled'       => ! empty( $crm['enabled'] ),
				'connector'     => WCW_CRM::route_connector_id( $route ),
				'doctype'       => isset( $crm['doctype'] ) ? (string) $crm['doctype'] : '',
				'lead_owner'    => isset( $crm['lead_owner'] ) ? (string) $crm['lead_owner'] : '',
				'field_map'     => (object) ( isset( $crm['field_map'] ) && is_array( $crm['field_map'] ) ? $crm['field_map'] : array() ),
				'static_fields' => (object) ( isset( $crm['static_fields'] ) && is_array( $crm['static_fields'] ) ? $crm['static_fields'] : array() ),
			);
			$routes[] = $route;
		}

		return array(
			'routes'        => $routes,
			'connectors'    => $connectors,
			'crm_connected' => WCW_CRM::is_connected( WCW_Settings::get_settings() ),
		);
	}

	public function get_routes() {
		return rest_ensure_response( self::routes_payload() );
	}

	/**
	 * POST /routes — the whole list, in display order. Cleaned by the same
	 * WCW_Routes::sanitize_routes() the old form used.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_routes( $request ) {
		$clean = WCW_Routes::sanitize_routes( (array) $request['routes'] );
		if ( empty( $clean ) ) {
			return new WP_Error( 'wcw_no_routes', __( 'Keep at least one route with a name, or visitors will have nothing to choose.', 'whatomate-chat-widget' ), array( 'status' => 400 ) );
		}
		WCW_Routes::save_routes( $clean );
		$payload          = self::routes_payload();
		$payload['cache'] = WCW_Cache::take_message();
		return rest_ensure_response( $payload );
	}

	/**
	 * GET /settings
	 */
	public function get_settings() {
		return rest_ensure_response( array( 'settings' => WCW_Settings::public_settings() ) );
	}

	/**
	 * POST /settings
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_settings( $request ) {
		$warnings = WCW_Settings::save_from_screen( (array) $request['settings'] );
		$cache    = WCW_Cache::take_message();
		return rest_ensure_response(
			array(
				'settings' => WCW_Settings::public_settings(),
				'warnings' => $warnings,
				'cache'    => $cache,
			)
		);
	}

	/**
	 * POST /crm/test: check the connection values typed on the Settings
	 * screen, saved or not. A blank secret means "use the saved one".
	 * Nothing is created in the CRM.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function test_crm( $request ) {
		$saved    = WCW_Settings::get_settings();
		$base_url = untrailingslashit( esc_url_raw( trim( (string) $request['base_url'] ) ) );
		$api_key  = sanitize_text_field( trim( (string) $request['api_key'] ) );
		$secret   = sanitize_text_field( trim( (string) $request['api_secret'] ) );
		if ( '' === $secret ) {
			$secret = $saved['crm_api_secret'];
		}
		$result = WCW_CRM::test_connection( $base_url, $api_key, $secret );
		return rest_ensure_response(
			array(
				'success' => (bool) $result['success'],
				'message' => (string) $result['message'],
			)
		);
	}

	/**
	 * GET /crm/fields
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function crm_fields( $request ) {
		$connector = WCW_CRM::get_connector( sanitize_key( $request['connector'] ) );
		if ( ! $connector ) {
			return new WP_Error( 'wcw_unknown_connector', __( 'Unknown CRM.', 'whatomate-chat-widget' ), array( 'status' => 400 ) );
		}

		$fields = $connector->get_fields( WCW_Settings::get_settings(), sanitize_text_field( $request['record_type'] ) );
		if ( is_wp_error( $fields ) ) {
			$fields->add_data( array( 'status' => 502 ) );
			return $fields;
		}
		return rest_ensure_response( $fields );
	}

	/**
	 * Map a stored row to what the Submissions screen needs. Status is one
	 * of sent / failed / not_set_up / unfinished, matching the list filter.
	 *
	 * @param object $row      A wcw_submissions row.
	 * @param array  $settings Result of WCW_Settings::get_settings().
	 */
	public static function prepare_submission( $row, $settings ) {
		$answers = json_decode( (string) $row->answers, true );
		$answers = is_array( $answers ) ? $answers : array();

		$finished = ! empty( $row->final_action_type );
		if ( ! empty( $row->crm_synced ) ) {
			$status = 'sent';
		} elseif ( '' !== (string) $row->crm_sync_error ) {
			$status = 'failed';
		} elseif ( $finished ) {
			$status = 'not_set_up';
		} else {
			$status = 'unfinished';
		}

		$blocker   = WCW_CRM::retry_blocker( $settings, $row );
		$attempts  = isset( $row->crm_attempts ) ? (int) $row->crm_attempts : 0;
		$connector = ! empty( $row->crm_connector ) ? WCW_CRM::get_connector( $row->crm_connector ) : null;

		$visited = json_decode( (string) $row->visited_pages, true );

		return array(
			'id'             => (int) $row->id,
			'name'           => (string) $row->name,
			'route_id'       => (string) $row->route_id,
			'route_label'    => (string) $row->route_label,
			'answers'        => (object) $answers,
			'ending'         => $finished ? (string) $row->final_action_type : '',
			'outcome'        => (string) $row->outcome_message,
			'status'         => $status,
			'crm_error'      => (string) $row->crm_sync_error,
			'crm_connector'  => $connector ? $connector->label() : '',
			'crm_record_id'  => isset( $row->crm_record_id ) ? (string) $row->crm_record_id : '',
			'crm_record_url' => isset( $row->crm_record_id ) ? WCW_CRM::submission_record_url( $settings, $row ) : '',
			'can_retry'      => '' === $blocker,
			'crm_attempts'   => $attempts,
			// Whether the hourly job will still try this one by itself.
			'auto_retry'     => 'failed' === $status && '' === $blocker && WCW_Auto_Retry::enabled( $settings )
				&& $attempts < WCW_Auto_Retry::MAX_ATTEMPTS
				&& strtotime( (string) $row->created_at ) >= current_time( 'timestamp' ) - WCW_Auto_Retry::MAX_AGE_DAYS * DAY_IN_SECONDS, // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
			'retry_blocker'  => $blocker,
			'page_url'       => (string) $row->page_url,
			'visited_pages'  => is_array( $visited ) ? array_values( array_filter( $visited, 'is_string' ) ) : array(),
			// Stored in site time (current_time( 'mysql' )); sent as-is with
			// the site's offset so the browser shows the right local time.
			'date'           => mysql2date( 'c', (string) $row->created_at, false ),
		);
	}
}
