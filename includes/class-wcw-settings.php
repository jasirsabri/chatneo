<?php
/**
 * Admin settings page: widget appearance, WhatsApp number, ERPNext connection.
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCW_Settings {

	const OPTION_KEY = 'wcw_settings';

	public function __construct() {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Get settings with defaults merged in.
	 */
	public static function get_settings() {
		$defaults = array(
			'enabled'          => 1,
			'whatsapp_number'  => '',
			'site_name'        => get_bloginfo( 'name' ),
			'agent_name'       => '',
			'message_template' => "Hi, I'm a customer and I'd like to chat.\nName: {name}\nPhone: {phone}\nEmail: {email}\nDepartment: {department}\nLooking for: {intent}\nSite: {site_name}",
			'greeting_text'    => 'Chat with us',
			'bubble_color'     => '#25D366',
			'foreground_color' => '#ffffff',
			'position'         => 'bottom-right',
			'show_online_sticker' => 1,
			'online_sticker_text' => 'We are online',

			// CRM (ERPNext) integration.
			'crm_auto_retry'      => 1,
			'phone_country'       => 'auto',
			'crm_enabled'         => 0,
			'crm_base_url'        => '',
			'crm_api_key'         => '',
			'crm_api_secret'      => '',
			'crm_doctype'         => 'Lead',
			'crm_field_name'      => 'lead_name',
			'crm_field_phone'     => 'mobile_no',
			'crm_field_email'     => 'email_id',
			'crm_field_department' => '',
			'crm_field_intent'    => '',
			'crm_field_site'      => '',
			'crm_field_page_url'  => '',

			// Department routing.
			'departments'               => "Sales\nSupport | direct | +910000000000 | support@example.com\nCareers\nProcurement | direct | +910000000000 | procurement@example.com\nFinance | direct | +910000000000 | finance@example.com",
			'sales_department'          => 'Sales',
			'transfer_message_template' => "Hi, I need help with {department}.\nName: {name}\nPhone: {phone}",
			'direct_contact_template'   => "{department} Team is not available on Chat. You can reach them on phone {phone} or {email}",
		);

		$saved = get_option( self::OPTION_KEY, array() );
		return wp_parse_args( $saved, $defaults );
	}

	/**
	 * Parse the departments setting into structured data — one entry per
	 * line, each either a plain department name (defaults to routing
	 * through WhatsApp, same as before), or the extended format:
	 * "Name | direct | phone | email" for a department that should show
	 * its contact details directly instead of going to WhatsApp.
	 *
	 * @param array $settings Result of get_settings().
	 * @return array[] Each: array( name, mode, phone, email ). mode is
	 *                 'whatsapp' or 'direct'.
	 */
	public static function parse_departments( $settings ) {
		$lines = preg_split( '/[\r\n]+/', (string) $settings['departments'] );
		$parsed = array();

		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			$parts = array_map( 'trim', explode( '|', $line ) );

			if ( count( $parts ) >= 4 && '' !== $parts[0] && 0 === strcasecmp( $parts[1], 'direct' ) ) {
				$parsed[] = array(
					'name'  => $parts[0],
					'mode'  => 'direct',
					'phone' => $parts[2],
					'email' => $parts[3],
				);
			} elseif ( '' !== $parts[0] ) {
				$parsed[] = array(
					'name'  => $parts[0],
					'mode'  => 'whatsapp',
					'phone' => '',
					'email' => '',
				);
			}
		}

		return $parsed;
	}

	/**
	 * Just the department names, in order — used for rendering buttons and
	 * validating a picked department, same interface as before this
	 * setting supported per-department contact modes.
	 *
	 * @param array $settings Result of get_settings().
	 * @return string[]
	 */
	public static function get_departments_list( $settings ) {
		return array_map(
			function ( $dept ) {
				return $dept['name'];
			},
			self::parse_departments( $settings )
		);
	}

	/**
	 * Look up one department's configuration by name (case-insensitive).
	 * Falls back to 'whatsapp' mode if the department isn't found, so an
	 * unrecognized name never silently breaks the flow.
	 *
	 * @param array  $settings   Result of get_settings().
	 * @param string $department Department name to look up.
	 * @return array { name, mode, phone, email }
	 */
	public static function get_department_config( $settings, $department ) {
		foreach ( self::parse_departments( $settings ) as $dept ) {
			if ( 0 === strcasecmp( $dept['name'], $department ) ) {
				return $dept;
			}
		}
		return array(
			'name'  => $department,
			'mode'  => 'whatsapp',
			'phone' => '',
			'email' => '',
		);
	}

	public function register_settings() {
		register_setting(
			'wcw_settings_group',
			self::OPTION_KEY,
			array( $this, 'sanitize_settings' )
		);
	}

	/**
	 * Sanitize settings on save.
	 */
	public function sanitize_settings( $input ) {
		return self::sanitize( $input );
	}

	/**
	 * The cleaning itself, usable without an instance (the REST save).
	 *
	 * @param array $input Raw values.
	 */
	public static function sanitize( $input ) {
		$clean = array();

		$clean['enabled'] = ! empty( $input['enabled'] ) ? 1 : 0;

		// Strip everything except digits and a leading + from the number.
		$number                    = isset( $input['whatsapp_number'] ) ? trim( $input['whatsapp_number'] ) : '';
		$number                    = preg_replace( '/[^\d+]/', '', $number );
		$clean['whatsapp_number']  = $number;

		$clean['message_template'] = isset( $input['message_template'] )
			? sanitize_textarea_field( $input['message_template'] )
			: '';

		$clean['site_name'] = isset( $input['site_name'] )
			? sanitize_text_field( $input['site_name'] )
			: '';

		$clean['agent_name'] = isset( $input['agent_name'] )
			? sanitize_text_field( $input['agent_name'] )
			: '';

		$clean['greeting_text'] = isset( $input['greeting_text'] )
			? sanitize_text_field( $input['greeting_text'] )
			: 'Chat with us';

		$clean['bubble_color'] = isset( $input['bubble_color'] ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $input['bubble_color'] )
			? $input['bubble_color']
			: '#25D366';

		$clean['foreground_color'] = isset( $input['foreground_color'] ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $input['foreground_color'] )
			? $input['foreground_color']
			: '#ffffff';

		$clean['position'] = ( isset( $input['position'] ) && 'bottom-left' === $input['position'] )
			? 'bottom-left'
			: 'bottom-right';

		$clean['show_online_sticker'] = ! empty( $input['show_online_sticker'] ) ? 1 : 0;

		$clean['online_sticker_text'] = isset( $input['online_sticker_text'] )
			? sanitize_text_field( $input['online_sticker_text'] )
			: 'We are online';

		// ERPNext connection (shared across all routes — which DocType and
		// fields each route uses is configured per-route via WCW_Routes).
		$clean['crm_base_url'] = isset( $input['crm_base_url'] )
			? untrailingslashit( esc_url_raw( trim( $input['crm_base_url'] ) ) )
			: '';

		$clean['crm_auto_retry'] = ! empty( $input['crm_auto_retry'] ) ? 1 : 0;

		// Starting country for phone questions: 'auto' (visitor's time
		// zone) or a two-letter country code.
		$country                = isset( $input['phone_country'] ) ? strtoupper( trim( (string) $input['phone_country'] ) ) : 'AUTO';
		$clean['phone_country'] = preg_match( '/^[A-Z]{2}$/', $country ) ? $country : 'auto';

		$clean['crm_api_key'] = isset( $input['crm_api_key'] )
			? sanitize_text_field( trim( $input['crm_api_key'] ) )
			: '';

		// Only overwrite the stored secret if a new value was actually
		// entered — the field is rendered blank on screen (like a
		// password field) so re-saving the form without touching it
		// shouldn't wipe out the existing secret.
		if ( isset( $input['crm_api_secret'] ) && '' !== trim( $input['crm_api_secret'] ) ) {
			$clean['crm_api_secret'] = sanitize_text_field( trim( $input['crm_api_secret'] ) );
		} else {
			$existing               = self::get_settings();
			$clean['crm_api_secret'] = $existing['crm_api_secret'];
		}

		// The following legacy keys no longer have Settings UI — routes,
		// their questions, CRM doctype, and field mapping are configured
		// per-route in the Route Builder now (see WCW_Routes). These are
		// preserved at whatever value they last held purely so the
		// one-time migration (WCW_Routes::migrate_from_legacy_settings)
		// can still read them on an install upgrading from before routes
		// existed; they're never written to again after that runs.
		$existing_for_legacy = self::get_settings();
		foreach ( array( 'message_template', 'departments', 'sales_department', 'transfer_message_template', 'direct_contact_template', 'crm_enabled', 'crm_doctype', 'crm_field_name', 'crm_field_phone', 'crm_field_email', 'crm_field_department', 'crm_field_intent', 'crm_field_site', 'crm_field_page_url' ) as $legacy_key ) {
			$clean[ $legacy_key ] = $existing_for_legacy[ $legacy_key ];
		}

		if ( '' === $clean['whatsapp_number'] && function_exists( 'add_settings_error' ) ) {
			add_settings_error(
				self::OPTION_KEY,
				'wcw_missing_number',
				__( 'Please enter a WhatsApp number (with country code) for the widget to work.', 'whatomate-chat-widget' ),
				'error'
			);
		}

		return $clean;
	}

	/**
	 * The settings the Settings screen edits, as sent to it. The API secret
	 * is never sent back, only whether one is saved; legacy keys stay out.
	 *
	 * @param array|null $settings Settings, or null for the saved ones.
	 */
	public static function public_settings( $settings = null ) {
		$settings = null === $settings ? self::get_settings() : $settings;
		return array(
			'enabled'             => ! empty( $settings['enabled'] ),
			'greeting_text'       => (string) $settings['greeting_text'],
			'agent_name'          => (string) $settings['agent_name'],
			'site_name'           => (string) $settings['site_name'],
			'show_online_sticker' => ! empty( $settings['show_online_sticker'] ),
			'online_sticker_text' => (string) $settings['online_sticker_text'],
			'bubble_color'        => (string) $settings['bubble_color'],
			'foreground_color'    => (string) $settings['foreground_color'],
			'position'            => 'bottom-left' === $settings['position'] ? 'bottom-left' : 'bottom-right',
			'whatsapp_number'     => (string) $settings['whatsapp_number'],
			'crm_base_url'        => (string) $settings['crm_base_url'],
			'crm_api_key'         => (string) $settings['crm_api_key'],
			'has_secret'          => '' !== (string) $settings['crm_api_secret'],
			'crm_auto_retry'      => ! empty( $settings['crm_auto_retry'] ),
			'phone_country'       => (string) $settings['phone_country'],
		);
	}

	/**
	 * Save from the Settings screen. Only the keys sent change; everything
	 * else (including legacy keys and a secret left blank) is kept.
	 *
	 * @param array $changes Values from the screen.
	 * @return array Warnings for the admin (strings).
	 */
	public static function save_from_screen( $changes ) {
		$input   = self::get_settings();
		$allowed = array_keys( self::public_settings() );
		$allowed[] = 'crm_api_secret';
		foreach ( (array) $changes as $key => $value ) {
			if ( in_array( $key, $allowed, true ) && 'has_secret' !== $key ) {
				$input[ $key ] = is_bool( $value ) ? ( $value ? 1 : 0 ) : ( is_scalar( $value ) ? (string) $value : '' );
			}
		}
		if ( ! array_key_exists( 'crm_api_secret', (array) $changes ) ) {
			$input['crm_api_secret'] = '';
		}

		$clean = self::sanitize( $input );
		update_option( self::OPTION_KEY, $clean );

		$warnings = array();
		if ( '' === $clean['whatsapp_number'] ) {
			$warnings[] = __( 'No WhatsApp number yet, so the chat stays hidden on your site.', 'whatomate-chat-widget' );
		}
		return $warnings;
	}

	public function enqueue_assets( $hook ) {
		$asset_file = WCW_PLUGIN_DIR . 'build/settings.asset.php';
		if ( false === strpos( (string) $hook, 'wcw-settings' ) || ! file_exists( $asset_file ) ) {
			return;
		}
		$asset = include $asset_file;

		wp_enqueue_script( 'wcw-settings-app', WCW_PLUGIN_URL . 'build/settings.js', $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( 'wcw-settings-app', 'whatomate-chat-widget' );
		wp_enqueue_style( 'wcw-settings-app', WCW_PLUGIN_URL . 'build/style-settings.css', array( 'wp-components' ), $asset['version'] );
		wp_style_add_data( 'wcw-settings-app', 'rtl', 'replace' );

		$routes = array();
		foreach ( WCW_Routes::get_routes() as $route ) {
			$routes[] = $route['label'];
		}

		wp_add_inline_script(
			'wcw-settings-app',
			'window.wcwSettings = ' . wp_json_encode(
				array(
					'routesUrl'   => admin_url( 'admin.php?page=wcw-routes' ),
					'autoRetry'   => array(
						'maxAttempts' => WCW_Auto_Retry::MAX_ATTEMPTS,
						'maxAgeDays'  => WCW_Auto_Retry::MAX_AGE_DAYS,
					),
					// Everything the preview needs to draw the real widget.
					'preview'     => array(
						'css'       => WCW_PLUGIN_URL . 'assets/css/widget.css?ver=' . WCW_VERSION,
						'markup'    => WCW_Frontend::widget_markup( array_merge( self::get_settings(), array( 'show_online_sticker' => 1 ) ), true ),
						'routes'    => $routes,
						'visitor'   => __( 'Jordan', 'whatomate-chat-widget' ),
						/* translators: 1: agent name, 2: site/company name */
						'agentLine' => __( "Hey! I'm %1\$s from %2\$s.", 'whatomate-chat-widget' ),
						'lines'     => WCW_Frontend::greeting_lines( array( 'agent_name' => '', 'site_name' => '' ) ),
						'agentRest' => array_slice( WCW_Frontend::greeting_lines( array( 'agent_name' => 'a', 'site_name' => 'b' ) ), 1 ),
						'askRoute'  => __( 'Nice to meet you, {name}. Which department would you like to reach out to?', 'whatomate-chat-widget' ),
						'input'     => __( 'Type your answer…', 'whatomate-chat-widget' ),
					),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Menu icon as an SVG data URI (a chat bubble), so it renders crisply
	 * and follows the admin colour scheme in WordPress 7.2, which replaces
	 * Dashicons in the admin menu with SVG icons.
	 */
	public static function menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M10 2C5.03 2 1 5.36 1 9.5c0 2.04.98 3.89 2.57 5.24L3 18l3.73-1.87c1 .3 2.1.47 3.27.47 4.97 0 9-3.36 9-7.5S14.97 2 10 2zM6 10.75a1.25 1.25 0 1 1 0-2.5 1.25 1.25 0 0 1 0 2.5zm4 0a1.25 1.25 0 1 1 0-2.5 1.25 1.25 0 0 1 0 2.5zm4 0a1.25 1.25 0 1 1 0-2.5 1.25 1.25 0 0 1 0 2.5z"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public function render_settings_page() {
		if ( ! current_user_can( WCW_Access::CAP_MANAGE ) ) {
			return;
		}
		?>
		<div class="wrap wcw-settings-wrap">
			<h1><?php esc_html_e( 'ChatNeo Settings', 'whatomate-chat-widget' ); ?></h1>
			<?php if ( ! file_exists( WCW_PLUGIN_DIR . 'build/settings.asset.php' ) ) : ?>
				<div class="notice notice-error"><p>
					<?php esc_html_e( 'The Settings screen files are missing. Install ChatNeo from its release zip, which includes them.', 'whatomate-chat-widget' ); ?>
				</p></div>
			<?php else : ?>
				<div id="wcw-settings-app"><p class="description"><?php esc_html_e( 'Loading…', 'whatomate-chat-widget' ); ?></p></div>
			<?php endif; ?>
		</div>
		<?php
	}
}
