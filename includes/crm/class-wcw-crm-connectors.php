<?php
/**
 * The two built-in connectors.
 *
 * ERPNext CRM: the CRM module inside ERPNext. Creates `Lead` records (or any
 * other ERPNext DocType a route names, e.g. `Opportunity`).
 *
 * Frappe CRM: the separate Frappe CRM app. Creates `CRM Lead` records (or
 * `CRM Deal`), and links to them in its own /crm interface.
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCW_CRM_ERPNext extends WCW_CRM_Frappe_Base {

	public function id() {
		return 'erpnext_crm';
	}

	public function label() {
		return __( 'ERPNext CRM', 'whatomate-chat-widget' );
	}

	public function record_types() {
		return array(
			'Lead'        => __( 'Lead', 'whatomate-chat-widget' ),
			'Opportunity' => __( 'Opportunity', 'whatomate-chat-widget' ),
		);
	}

	public function default_record_type() {
		return 'Lead';
	}

	public function record_url( $settings, $record_type, $record_id ) {
		return $this->desk_url( $settings, $record_type, $record_id );
	}
}

class WCW_CRM_Frappe_CRM extends WCW_CRM_Frappe_Base {

	public function id() {
		return 'frappe_crm';
	}

	public function label() {
		return __( 'Frappe CRM', 'whatomate-chat-widget' );
	}

	public function record_types() {
		return array(
			'CRM Lead' => __( 'Lead', 'whatomate-chat-widget' ),
			'CRM Deal' => __( 'Deal', 'whatomate-chat-widget' ),
		);
	}

	public function default_record_type() {
		return 'CRM Lead';
	}

	public function record_url( $settings, $record_type, $record_id ) {
		if ( '' === (string) $record_id || '' === (string) $settings['crm_base_url'] ) {
			return '';
		}
		// Frappe CRM has its own interface at /crm; anything else opens in desk.
		$paths = array(
			'CRM Lead' => 'leads',
			'CRM Deal' => 'deals',
		);
		if ( isset( $paths[ $record_type ] ) ) {
			return $settings['crm_base_url'] . '/crm/' . $paths[ $record_type ] . '/' . rawurlencode( $record_id );
		}
		return $this->desk_url( $settings, $record_type, $record_id );
	}
}
