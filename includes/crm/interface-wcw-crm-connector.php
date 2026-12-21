<?php
/**
 * Contract every CRM connector implements. A connector is one CRM product
 * ChatNeo can send finished conversations to (ERPNext CRM, Frappe CRM, and
 * whatever is added later). The Route engine never talks to a CRM directly:
 * it builds a payload from the route's mapping and hands it to the route's
 * connector.
 *
 * Register extra connectors with the `wcw_crm_connectors` filter.
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface WCW_CRM_Connector {

	/**
	 * Stable identifier stored on routes and submissions, e.g. 'erpnext_crm'.
	 */
	public function id();

	/**
	 * Name shown to admins, e.g. 'ERPNext CRM'.
	 */
	public function label();

	/**
	 * Record types this connector suggests creating, as
	 * record type => human label (e.g. 'Lead' => 'Lead').
	 */
	public function record_types();

	/**
	 * Record type used when a route doesn't name one.
	 */
	public function default_record_type();

	/**
	 * Whether the connection details this connector needs are filled in.
	 *
	 * @param array $settings Result of WCW_Settings::get_settings().
	 */
	public function is_connected( $settings );

	/**
	 * Check the connection without creating anything.
	 *
	 * @param array $settings Settings to test (may be unsaved form values).
	 * @return array { success: bool, message: string }
	 */
	public function test_connection( $settings );

	/**
	 * Create one record.
	 *
	 * @param array  $settings    Result of WCW_Settings::get_settings().
	 * @param string $record_type e.g. 'Lead'.
	 * @param array  $payload     CRM field name => value.
	 * @return array { success: bool, error: string, record_id: string }
	 */
	public function create_record( $settings, $record_type, $payload );

	/**
	 * Link to a created record in the CRM's own interface, or '' if unknown.
	 *
	 * @param array  $settings    Result of WCW_Settings::get_settings().
	 * @param string $record_type e.g. 'Lead'.
	 * @param string $record_id   ID returned by create_record().
	 */
	public function record_url( $settings, $record_type, $record_id );

	/**
	 * The fields a record type has, read live from the CRM.
	 *
	 * @param array  $settings    Result of WCW_Settings::get_settings().
	 * @param string $record_type e.g. 'Lead'.
	 * @return array|WP_Error List of { name, label, type, required, read_only }.
	 */
	public function get_fields( $settings, $record_type );
}
