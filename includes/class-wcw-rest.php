<?php
/**
 * REST API for the admin screens, under /wp-json/chatneo/v1.
 *
 *   GET  /submissions            List, with filters, search, sort, paging.
 *   POST /submissions/retry      Resend chosen submissions to their CRM.
 *   POST /submissions/delete     Delete chosen submissions (managers only).
 *   GET  /crm/fields             A record type's fields, read live from the
 *                                CRM (managers only; used by Route Builder).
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
			'retry_blocker'  => $blocker,
			'page_url'       => (string) $row->page_url,
			'visited_pages'  => is_array( $visited ) ? array_values( array_filter( $visited, 'is_string' ) ) : array(),
			// Stored in site time (current_time( 'mysql' )); sent as-is with
			// the site's offset so the browser shows the right local time.
			'date'           => mysql2date( 'c', (string) $row->created_at, false ),
		);
	}
}
