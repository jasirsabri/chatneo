<?php
/**
 * CRM facade used by the rest of the plugin. Builds the payload from a
 * route's own mapping, then hands it to the route's connector (ERPNext CRM,
 * Frappe CRM, or one registered later via the `wcw_crm_connectors` filter).
 *
 * The connection itself (base URL, API key/secret) is one shared setting.
 * What's per-route is *which CRM*, *which record type* it creates and
 * *which fields* its answers map to.
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCW_CRM {

	const DEFAULT_CONNECTOR = 'erpnext_crm';

	/**
	 * @var WCW_CRM_Connector[]|null
	 */
	private static $connectors = null;

	/**
	 * All registered connectors, keyed by id.
	 *
	 * @return WCW_CRM_Connector[]
	 */
	public static function connectors() {
		if ( null === self::$connectors ) {
			$list = array( new WCW_CRM_ERPNext(), new WCW_CRM_Frappe_CRM() );

			/**
			 * Add CRM connectors. Each must implement WCW_CRM_Connector.
			 *
			 * @param WCW_CRM_Connector[] $list Connectors.
			 */
			$list = apply_filters( 'wcw_crm_connectors', $list );

			self::$connectors = array();
			foreach ( (array) $list as $connector ) {
				if ( $connector instanceof WCW_CRM_Connector ) {
					self::$connectors[ $connector->id() ] = $connector;
				}
			}
		}
		return self::$connectors;
	}

	/**
	 * Forget the connector list (tests, or after a plugin adds one late).
	 */
	public static function reset_connectors() {
		self::$connectors = null;
	}

	/**
	 * @param string $id Connector id.
	 * @return WCW_CRM_Connector|null
	 */
	public static function get_connector( $id ) {
		$all = self::connectors();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Which connector a route uses. Routes saved before connectors existed
	 * have none set: a `CRM …` DocType (CRM Lead, CRM Deal) belongs to
	 * Frappe CRM, anything else to ERPNext CRM, which is what they were
	 * already sending to.
	 *
	 * @param array $route A route from WCW_Routes::get_routes().
	 */
	public static function route_connector_id( $route ) {
		$id = isset( $route['crm']['connector'] ) ? (string) $route['crm']['connector'] : '';
		if ( '' !== $id && null !== self::get_connector( $id ) ) {
			return $id;
		}
		$doctype = isset( $route['crm']['doctype'] ) ? (string) $route['crm']['doctype'] : '';
		if ( 0 === strpos( $doctype, 'CRM ' ) && null !== self::get_connector( 'frappe_crm' ) ) {
			return 'frappe_crm';
		}
		return self::DEFAULT_CONNECTOR;
	}

	/**
	 * The record type (DocType) a route creates.
	 *
	 * @param array $route A route.
	 */
	public static function route_record_type( $route ) {
		$doctype = isset( $route['crm']['doctype'] ) ? trim( (string) $route['crm']['doctype'] ) : '';
		if ( '' !== $doctype ) {
			return $doctype;
		}
		$connector = self::get_connector( self::route_connector_id( $route ) );
		return $connector ? $connector->default_record_type() : '';
	}

	/**
	 * Whether the shared connection is configured at all (used by the
	 * Overview's setup checklist).
	 *
	 * @param array $settings Result of WCW_Settings::get_settings().
	 */
	public static function is_connected( $settings ) {
		$connector = self::get_connector( self::DEFAULT_CONNECTOR );
		return $connector ? $connector->is_connected( $settings ) : false;
	}

	/**
	 * Whether a route is set up to send to its CRM: CRM switched on for the
	 * route, a record type known, and that connector's connection filled in.
	 *
	 * @param array $settings Result of WCW_Settings::get_settings().
	 * @param array $route    A route.
	 */
	public static function is_configured_for_route( $settings, $route ) {
		if ( empty( $route['crm']['enabled'] ) ) {
			return false;
		}
		$connector = self::get_connector( self::route_connector_id( $route ) );
		return $connector && '' !== self::route_record_type( $route ) && $connector->is_connected( $settings );
	}

	/**
	 * Send one finished conversation to the route's CRM.
	 *
	 * @param array $settings Result of WCW_Settings::get_settings().
	 * @param array $route    A route.
	 * @param array $values   'name', 'label' and the route's question keys.
	 * @return array {
	 *     @type bool   $success
	 *     @type string $error      Empty on success.
	 *     @type string $connector  Connector id used.
	 *     @type string $record_id  ID the CRM gave the new record ('' if unknown).
	 * }
	 */
	public static function push_submission( $settings, $route, $values ) {
		$connector_id = self::route_connector_id( $route );
		$connector    = self::get_connector( $connector_id );

		if ( ! $connector ) {
			return array(
				'success'   => false,
				'error'     => __( 'The CRM this route sends to is not available.', 'whatomate-chat-widget' ),
				'connector' => $connector_id,
				'record_id' => '',
			);
		}

		$result = $connector->create_record( $settings, self::route_record_type( $route ), self::build_payload( $route, $values ) );

		return array(
			'success'   => ! empty( $result['success'] ),
			'error'     => isset( $result['error'] ) ? (string) $result['error'] : '',
			'connector' => $connector_id,
			'record_id' => isset( $result['record_id'] ) ? (string) $result['record_id'] : '',
		);
	}

	/**
	 * Link to a submission's record in its CRM, or ''.
	 *
	 * @param array  $settings  Result of WCW_Settings::get_settings().
	 * @param object $sub       A wcw_submissions row.
	 */
	public static function submission_record_url( $settings, $sub ) {
		if ( empty( $sub->crm_record_id ) || empty( $sub->crm_connector ) ) {
			return '';
		}
		$connector = self::get_connector( $sub->crm_connector );
		$route     = WCW_Routes::get_route( $sub->route_id );
		if ( ! $connector || null === $route ) {
			return '';
		}
		return $connector->record_url( $settings, self::route_record_type( $route ), $sub->crm_record_id );
	}

	/**
	 * Whether a stored submission can be (re)sent to the CRM right now: it
	 * must be a finished conversation, not already synced, and its route
	 * must still exist and currently be set up for CRM. Returns '' when it
	 * can be sent, otherwise a short human-readable reason why not.
	 *
	 * @param array  $settings Result of WCW_Settings::get_settings().
	 * @param object $sub      A row from the wcw_submissions table.
	 */
	public static function retry_blocker( $settings, $sub ) {
		if ( empty( $sub->final_action_type ) ) {
			return __( 'The visitor did not finish this conversation.', 'whatomate-chat-widget' );
		}
		if ( ! empty( $sub->crm_synced ) ) {
			return __( 'Already sent to the CRM.', 'whatomate-chat-widget' );
		}
		$route = WCW_Routes::get_route( $sub->route_id );
		if ( null === $route ) {
			return __( 'This route no longer exists.', 'whatomate-chat-widget' );
		}
		if ( ! self::is_configured_for_route( $settings, $route ) ) {
			return __( 'CRM is not set up for this route.', 'whatomate-chat-widget' );
		}
		return '';
	}

	/**
	 * Re-send one stored submission using the route's *current* mapping and
	 * connector (so a mapping fix applies to earlier failures), and record
	 * the outcome on the row.
	 *
	 * @param object $sub A row from the wcw_submissions table.
	 * @return array { success: bool, error: string }
	 */
	public static function retry_submission( $sub ) {
		$settings = WCW_Settings::get_settings();
		$blocker  = self::retry_blocker( $settings, $sub );
		if ( '' !== $blocker ) {
			return array(
				'success' => false,
				'error'   => $blocker,
			);
		}

		$route   = WCW_Routes::get_route( $sub->route_id );
		$answers = json_decode( (string) $sub->answers, true );
		$values  = array_merge(
			array(
				'name'  => $sub->name,
				'label' => $route['label'],
			),
			is_array( $answers ) ? $answers : array()
		);

		$result = self::push_submission( $settings, $route, $values );
		WCW_DB::upsert_submission( $sub->id, self::result_columns( $result, isset( $sub->crm_attempts ) ? (int) $sub->crm_attempts : 0 ) );

		return $result;
	}

	/**
	 * Submission columns recording a push result.
	 *
	 * @param array $result            From push_submission().
	 * @param int   $previous_attempts Tries already recorded for this row.
	 */
	public static function result_columns( $result, $previous_attempts = 0 ) {
		return array(
			'crm_synced'       => $result['success'] ? 1 : 0,
			'crm_sync_error'   => $result['success'] ? '' : $result['error'],
			'crm_connector'    => $result['connector'],
			'crm_record_id'    => $result['success'] ? $result['record_id'] : '',
			'crm_attempts'     => (int) $previous_attempts + 1,
			'crm_last_attempt' => current_time( 'mysql' ),
		);
	}

	/**
	 * Check the shared connection without creating anything (Settings page).
	 */
	public static function test_connection( $base_url, $api_key, $api_secret ) {
		$connector = self::get_connector( self::DEFAULT_CONNECTOR );
		return $connector->test_connection(
			array(
				'crm_base_url'   => $base_url,
				'crm_api_key'    => $api_key,
				'crm_api_secret' => $api_secret,
			)
		);
	}

	/**
	 * Split a full name into first and last name, for CRMs that require a
	 * first name (Frappe CRM). "Mary Ann Smith" → "Mary Ann" / "Smith";
	 * a single word is all first name.
	 *
	 * @param string $name Full name as the visitor typed it.
	 * @return array { first_name, last_name }
	 */
	public static function split_name( $name ) {
		$parts = preg_split( '/\s+/', trim( (string) $name ) );
		$parts = array_values( array_filter( $parts, 'strlen' ) );
		if ( count( $parts ) < 2 ) {
			return array(
				'first_name' => isset( $parts[0] ) ? $parts[0] : '',
				'last_name'  => '',
			);
		}
		$last = array_pop( $parts );
		return array(
			'first_name' => implode( ' ', $parts ),
			'last_name'  => $last,
		);
	}

	/**
	 * Build the payload using this route's own field mapping. Only mapped
	 * (non-blank) fields are included, so an unmapped field is simply
	 * omitted rather than sent under a guessed name.
	 *
	 * Besides 'name', 'label' and the route's question keys, the mapping can
	 * use 'first_name' and 'last_name', derived from the visitor's name
	 * (unless the route asks its own question with that key).
	 */
	private static function build_payload( $route, $values ) {
		$field_map = isset( $route['crm']['field_map'] ) && is_array( $route['crm']['field_map'] ) ? $route['crm']['field_map'] : array();

		if ( isset( $values['name'] ) ) {
			$values = array_merge( self::split_name( $values['name'] ), $values );
		}

		$payload = array();

		// Fixed values first (e.g. a mandatory "source"), so a mapped visitor
		// answer for the same field still wins below.
		if ( isset( $route['crm']['static_fields'] ) && is_array( $route['crm']['static_fields'] ) ) {
			foreach ( $route['crm']['static_fields'] as $target_field => $fixed_value ) {
				$target_field = trim( (string) $target_field );
				if ( '' !== $target_field && '' !== (string) $fixed_value ) {
					$payload[ $target_field ] = $fixed_value;
				}
			}
		}

		// The route's dedicated Lead owner setting — sent as lead_owner, and
		// takes precedence over a same-named fixed value.
		if ( ! empty( $route['crm']['lead_owner'] ) ) {
			$payload['lead_owner'] = $route['crm']['lead_owner'];
		}

		foreach ( $field_map as $our_key => $target_field ) {
			$target_field = trim( (string) $target_field );
			if ( '' !== $target_field && isset( $values[ $our_key ] ) && '' !== $values[ $our_key ] ) {
				$payload[ $target_field ] = $values[ $our_key ];
			}
		}

		return $payload;
	}
}
