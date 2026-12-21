<?php
/**
 * Shared base for CRMs built on the Frappe Framework (ERPNext CRM and
 * Frappe CRM). Both speak the same REST API with the same token login
 * (Authorization: token api_key:api_secret) and, on a site that runs both,
 * share one connection: the ERPNext address, API key and API secret in
 * ChatNeo > Settings.
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class WCW_CRM_Frappe_Base implements WCW_CRM_Connector {

	/**
	 * Field types that hold layout or child rows, not a value we can set.
	 */
	const NON_VALUE_TYPES = array( 'Section Break', 'Column Break', 'Tab Break', 'HTML', 'Button', 'Table', 'Table MultiSelect', 'Fold', 'Heading', 'Image' );

	public function is_connected( $settings ) {
		return '' !== (string) $settings['crm_base_url']
			&& '' !== (string) $settings['crm_api_key']
			&& '' !== (string) $settings['crm_api_secret'];
	}

	protected function headers( $settings ) {
		return array(
			'Authorization' => 'token ' . $settings['crm_api_key'] . ':' . $settings['crm_api_secret'],
			'Accept'        => 'application/json',
		);
	}

	public function test_connection( $settings ) {
		if ( ! $this->is_connected( $settings ) ) {
			return array(
				'success' => false,
				'message' => __( 'Fill in the base URL, API key and API secret first.', 'whatomate-chat-widget' ),
			);
		}

		$response = wp_remote_get(
			$settings['crm_base_url'] . '/api/method/frappe.auth.get_logged_user',
			array(
				'timeout' => 10,
				'headers' => $this->headers( $settings ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				/* translators: %s: network error message */
				'message' => sprintf( __( 'Could not reach ERPNext: %s', 'whatomate-chat-widget' ), $response->get_error_message() ),
			);
		}

		$code    = wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $code && is_array( $decoded ) && ! empty( $decoded['message'] ) && is_string( $decoded['message'] ) ) {
			return array(
				'success' => true,
				/* translators: %s: ERPNext user the API key belongs to */
				'message' => sprintf( __( 'Connected. ERPNext recognises this key as %s.', 'whatomate-chat-widget' ), $decoded['message'] ),
			);
		}

		if ( 401 === $code || 403 === $code ) {
			return array(
				'success' => false,
				/* translators: %d: HTTP status code */
				'message' => sprintf( __( 'ERPNext rejected the API key or secret (HTTP %d).', 'whatomate-chat-widget' ), $code ),
			);
		}

		return array(
			'success' => false,
			/* translators: %d: HTTP status code */
			'message' => sprintf( __( 'Unexpected response from ERPNext (HTTP %d). Check the base URL.', 'whatomate-chat-widget' ), $code ),
		);
	}

	public function create_record( $settings, $record_type, $payload ) {
		$response = wp_remote_post(
			$settings['crm_base_url'] . '/api/resource/' . rawurlencode( $record_type ),
			array(
				'timeout' => 10,
				'headers' => array_merge( $this->headers( $settings ), array( 'Content-Type' => 'application/json' ) ),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success'   => false,
				'error'     => $response->get_error_message(),
				'record_id' => '',
			);
		}

		$code    = wp_remote_retrieve_response_code( $response );
		$body    = wp_remote_retrieve_body( $response );
		$decoded = json_decode( $body, true );

		if ( $code >= 200 && $code < 300 ) {
			// Frappe answers a create with { "data": { "name": "<record id>", … } }.
			$record_id = ( is_array( $decoded ) && isset( $decoded['data']['name'] ) && is_scalar( $decoded['data']['name'] ) )
				? (string) $decoded['data']['name']
				: '';
			return array(
				'success'   => true,
				'error'     => '',
				'record_id' => $record_id,
			);
		}

		// Frappe usually explains a failure in `exception` or `message`;
		// fall back to the start of the raw body if neither is there.
		$detail = '';
		if ( is_array( $decoded ) ) {
			if ( ! empty( $decoded['exception'] ) ) {
				$detail = $decoded['exception'];
			} elseif ( ! empty( $decoded['message'] ) ) {
				$detail = is_string( $decoded['message'] ) ? $decoded['message'] : wp_json_encode( $decoded['message'] );
			}
		}
		if ( '' === $detail ) {
			$detail = substr( (string) $body, 0, 300 );
		}

		return array(
			'success'   => false,
			/* translators: 1: HTTP status code, 2: error detail from the CRM */
			'error'     => sprintf( __( 'HTTP %1$d: %2$s', 'whatomate-chat-widget' ), $code, $detail ),
			'record_id' => '',
		);
	}

	/**
	 * Read a DocType's fields (custom fields included) from the site.
	 * Tries Frappe's v2 REST meta endpoint first, then the older desk
	 * endpoint that every Frappe version has.
	 */
	public function get_fields( $settings, $record_type ) {
		if ( ! $this->is_connected( $settings ) ) {
			return new WP_Error( 'wcw_crm_not_connected', __( 'The CRM connection is not set up.', 'whatomate-chat-widget' ) );
		}

		$args = array(
			'timeout' => 10,
			'headers' => $this->headers( $settings ),
		);

		$meta     = null;
		$response = wp_remote_get( $settings['crm_base_url'] . '/api/v2/doctype/' . rawurlencode( $record_type ) . '/meta', $args );
		if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( isset( $decoded['data']['fields'] ) && is_array( $decoded['data']['fields'] ) ) {
				$meta = $decoded['data'];
			}
		}

		if ( null === $meta ) {
			$response = wp_remote_get(
				add_query_arg( 'doctype', rawurlencode( $record_type ), $settings['crm_base_url'] . '/api/method/frappe.desk.form.load.getdoctype' ),
				$args
			);
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'wcw_crm_unreachable', $response->get_error_message() );
			}
			$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( isset( $decoded['docs'][0]['fields'] ) && is_array( $decoded['docs'][0]['fields'] ) ) {
				$meta = $decoded['docs'][0];
			}
		}

		if ( null === $meta ) {
			return new WP_Error(
				'wcw_crm_no_meta',
				/* translators: %s: record type, e.g. Lead */
				sprintf( __( 'Could not read the fields of %s. Check the name and that the API user can read it.', 'whatomate-chat-widget' ), $record_type )
			);
		}

		$fields = array();
		foreach ( $meta['fields'] as $f ) {
			if ( empty( $f['fieldname'] ) || in_array( $f['fieldtype'] ?? '', self::NON_VALUE_TYPES, true ) ) {
				continue;
			}
			$has_default = isset( $f['default'] ) && '' !== (string) $f['default'];
			$type        = isset( $f['fieldtype'] ) ? (string) $f['fieldtype'] : '';
			$options     = isset( $f['options'] ) ? (string) $f['options'] : '';
			$fields[]    = array(
				'name'      => (string) $f['fieldname'],
				'label'     => isset( $f['label'] ) ? (string) $f['label'] : (string) $f['fieldname'],
				'type'      => $type,
				// "Required" here means ChatNeo must send a value: the CRM
				// demands one and won't fill it in itself.
				'required'  => ! empty( $f['reqd'] ) && ! $has_default && empty( $f['read_only'] ),
				'read_only' => ! empty( $f['read_only'] ),
				// A Select field's allowed values, so the admin can pick
				// one instead of guessing the exact spelling.
				'choices'   => 'Select' === $type
					? array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $options ) ), 'strlen' ) )
					: array(),
				// A Link field only accepts the name of an existing record
				// of this type (e.g. "UTM Source").
				'link_to'   => 'Link' === $type ? $options : '',
			);
		}

		return $fields;
	}

	/**
	 * Desk URL for a DocType record: /app/<doctype-slug>/<name>.
	 */
	protected function desk_url( $settings, $record_type, $record_id ) {
		if ( '' === (string) $record_id || '' === (string) $settings['crm_base_url'] ) {
			return '';
		}
		$slug = strtolower( str_replace( ' ', '-', $record_type ) );
		return $settings['crm_base_url'] . '/app/' . rawurlencode( $slug ) . '/' . rawurlencode( $record_id );
	}
}
