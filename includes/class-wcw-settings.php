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
		add_action( 'wp_ajax_wcw_test_crm_connection', array( $this, 'ajax_test_connection' ) );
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
		$clean = array();

		$clean['enabled'] = isset( $input['enabled'] ) ? 1 : 0;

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

		$clean['show_online_sticker'] = isset( $input['show_online_sticker'] ) ? 1 : 0;

		$clean['online_sticker_text'] = isset( $input['online_sticker_text'] )
			? sanitize_text_field( $input['online_sticker_text'] )
			: 'We are online';

		// ERPNext connection (shared across all routes — which DocType and
		// fields each route uses is configured per-route via WCW_Routes).
		$clean['crm_base_url'] = isset( $input['crm_base_url'] )
			? untrailingslashit( esc_url_raw( trim( $input['crm_base_url'] ) ) )
			: '';

		$clean['crm_auto_retry'] = isset( $input['crm_auto_retry'] ) ? 1 : 0;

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

		if ( '' === $clean['whatsapp_number'] ) {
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
	 * Admin-only AJAX: check the ERPNext connection using the values
	 * currently typed in the form (falling back to the saved secret when the
	 * secret field was left blank, as it is on every page load).
	 */
	public function ajax_test_connection() {
		if ( ! current_user_can( WCW_Access::CAP_MANAGE ) || ! check_ajax_referer( 'wcw_test_crm_connection', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'whatomate-chat-widget' ) ), 403 );
		}

		$saved = self::get_settings();

		$base_url = isset( $_POST['base_url'] ) ? untrailingslashit( esc_url_raw( trim( wp_unslash( $_POST['base_url'] ) ) ) ) : '';
		$api_key  = isset( $_POST['api_key'] ) ? sanitize_text_field( trim( wp_unslash( $_POST['api_key'] ) ) ) : '';
		$secret   = isset( $_POST['api_secret'] ) ? sanitize_text_field( trim( wp_unslash( $_POST['api_secret'] ) ) ) : '';
		if ( '' === $secret ) {
			$secret = $saved['crm_api_secret'];
		}

		$result = WCW_CRM::test_connection( $base_url, $api_key, $secret );

		if ( $result['success'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		}
		wp_send_json_error( array( 'message' => $result['message'] ) );
	}

	public function enqueue_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'wcw-settings' ) ) {
			return;
		}
		wp_enqueue_script( 'wcw-settings-admin', WCW_PLUGIN_URL . 'assets/js/settings-admin.js', array(), WCW_VERSION, true );
		wp_localize_script(
			'wcw-settings-admin',
			'wcwSettingsAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wcw_test_crm_connection' ),
				'testing' => __( 'Testing…', 'whatomate-chat-widget' ),
				'failed'  => __( 'The test could not run. Reload the page and try again.', 'whatomate-chat-widget' ),
			)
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

		$settings = self::get_settings();
		$name     = self::OPTION_KEY;
		?>
		<div class="wrap wcw-settings-wrap">
			<h1><?php esc_html_e( 'ChatNeo Settings', 'whatomate-chat-widget' ); ?></h1>

			<?php settings_errors( self::OPTION_KEY ); ?>

			<p>
				<?php esc_html_e( 'How the chat bubble looks, and where it sends visitors. The departments visitors choose from, and the questions each one asks, are set up on the Route Builder page.', 'whatomate-chat-widget' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wcw-routes' ) ); ?>"><?php esc_html_e( 'Open Route Builder', 'whatomate-chat-widget' ); ?></a>
			</p>

			<form method="post" action="options.php">
				<?php settings_fields( 'wcw_settings_group' ); ?>

				<h2 class="title"><?php esc_html_e( 'Widget', 'whatomate-chat-widget' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Show on site', 'whatomate-chat-widget' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="wcw_enabled" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( 1, $settings['enabled'] ); ?> />
								<?php esc_html_e( 'Show the chat bubble to visitors', 'whatomate-chat-widget' ); ?>
							</label>
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="wcw_greeting_text"><?php esc_html_e( 'Bubble label', 'whatomate-chat-widget' ); ?></label></th>
						<td>
							<input type="text" id="wcw_greeting_text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[greeting_text]" value="<?php echo esc_attr( $settings['greeting_text'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Next to the bubble on desktop, and as the chat window title.', 'whatomate-chat-widget' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="wcw_agent_name"><?php esc_html_e( 'Greeting', 'whatomate-chat-widget' ); ?></label></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Greeting', 'whatomate-chat-widget' ); ?></legend>
								<label for="wcw_agent_name"><?php esc_html_e( 'Agent name', 'whatomate-chat-widget' ); ?></label><br />
								<input type="text" id="wcw_agent_name" class="regular-text" name="<?php echo esc_attr( $name ); ?>[agent_name]" value="<?php echo esc_attr( $settings['agent_name'] ); ?>" placeholder="Sarah" /><br />
								<label for="wcw_site_name"><?php esc_html_e( 'Company name', 'whatomate-chat-widget' ); ?></label><br />
								<input type="text" id="wcw_site_name" class="regular-text" name="<?php echo esc_attr( $name ); ?>[site_name]" value="<?php echo esc_attr( $settings['site_name'] ); ?>" placeholder="Acme Corp" />
								<p class="description"><?php esc_html_e( 'With both filled in, the chat opens with "Hey! I\'m Sarah from Acme Corp." Leave either blank for a generic greeting.', 'whatomate-chat-widget' ); ?></p>
							</fieldset>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'Online badge', 'whatomate-chat-widget' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="wcw_show_online_sticker" name="<?php echo esc_attr( $name ); ?>[show_online_sticker]" value="1" <?php checked( 1, $settings['show_online_sticker'] ); ?> />
								<?php esc_html_e( 'Show a badge above the bubble that says:', 'whatomate-chat-widget' ); ?>
							</label>
							<input type="text" id="wcw_online_sticker_text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[online_sticker_text]" value="<?php echo esc_attr( $settings['online_sticker_text'] ); ?>" aria-label="<?php esc_attr_e( 'Badge text', 'whatomate-chat-widget' ); ?>" />
							<p class="description"><?php esc_html_e( 'On phones it shrinks to a small dot on the bubble.', 'whatomate-chat-widget' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'Colours', 'whatomate-chat-widget' ); ?></th>
						<td>
							<fieldset class="wcw-colour-pair">
								<legend class="screen-reader-text"><?php esc_html_e( 'Colours', 'whatomate-chat-widget' ); ?></legend>
								<div>
									<label for="wcw_bubble_color"><?php esc_html_e( 'Background', 'whatomate-chat-widget' ); ?></label><br />
									<input type="text" id="wcw_bubble_color" class="wcw-color-field" name="<?php echo esc_attr( $name ); ?>[bubble_color]" value="<?php echo esc_attr( $settings['bubble_color'] ); ?>" />
								</div>
								<div>
									<label for="wcw_foreground_color"><?php esc_html_e( 'Text and icon', 'whatomate-chat-widget' ); ?></label><br />
									<input type="text" id="wcw_foreground_color" class="wcw-color-field" name="<?php echo esc_attr( $name ); ?>[foreground_color]" value="<?php echo esc_attr( $settings['foreground_color'] ); ?>" />
								</div>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Background is used for the bubble, the window header and the visitor\'s own messages. Text and icon sits on top of it.', 'whatomate-chat-widget' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="wcw_position"><?php esc_html_e( 'Position', 'whatomate-chat-widget' ); ?></label></th>
						<td>
							<select id="wcw_position" name="<?php echo esc_attr( $name ); ?>[position]">
								<option value="bottom-right" <?php selected( 'bottom-right', $settings['position'] ); ?>><?php esc_html_e( 'Bottom right', 'whatomate-chat-widget' ); ?></option>
								<option value="bottom-left" <?php selected( 'bottom-left', $settings['position'] ); ?>><?php esc_html_e( 'Bottom left', 'whatomate-chat-widget' ); ?></option>
							</select>
						</td>
					</tr>
				</table>

				<h2 class="title"><?php esc_html_e( 'WhatsApp', 'whatomate-chat-widget' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wcw_whatsapp_number"><?php esc_html_e( 'Business number', 'whatomate-chat-widget' ); ?></label></th>
						<td>
							<input type="text" id="wcw_whatsapp_number" class="regular-text" name="<?php echo esc_attr( $name ); ?>[whatsapp_number]" value="<?php echo esc_attr( $settings['whatsapp_number'] ); ?>" placeholder="+919876543210" />
							<p class="description"><?php esc_html_e( 'With country code. Every route that ends on WhatsApp sends visitors to this number.', 'whatomate-chat-widget' ); ?></p>
						</td>
					</tr>
				</table>

				<h2 class="title"><?php esc_html_e( 'ERPNext connection', 'whatomate-chat-widget' ); ?></h2>
				<p><?php esc_html_e( 'Optional. Your ERPNext site\'s address and an API key. ERPNext CRM and Frappe CRM both run on that site, so this one connection serves both. Which CRM, record type and fields each route sends to is set on that route in Route Builder.', 'whatomate-chat-widget' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wcw_crm_base_url"><?php esc_html_e( 'ERPNext address', 'whatomate-chat-widget' ); ?></label></th>
						<td>
							<input type="url" id="wcw_crm_base_url" class="regular-text" name="<?php echo esc_attr( $name ); ?>[crm_base_url]" value="<?php echo esc_attr( $settings['crm_base_url'] ); ?>" placeholder="https://erp.example.com" />
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="wcw_crm_api_key"><?php esc_html_e( 'API key', 'whatomate-chat-widget' ); ?></label></th>
						<td>
							<input type="text" id="wcw_crm_api_key" class="regular-text" name="<?php echo esc_attr( $name ); ?>[crm_api_key]" value="<?php echo esc_attr( $settings['crm_api_key'] ); ?>" autocomplete="off" />
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="wcw_crm_api_secret"><?php esc_html_e( 'API secret', 'whatomate-chat-widget' ); ?></label></th>
						<td>
							<input type="password" id="wcw_crm_api_secret" class="regular-text" name="<?php echo esc_attr( $name ); ?>[crm_api_secret]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $settings['crm_api_secret'] ? __( 'Saved. Leave blank to keep it.', 'whatomate-chat-widget' ) : '' ); ?>" />
							<p class="description"><?php esc_html_e( 'Never shown again after saving. Type a new one only to replace it.', 'whatomate-chat-widget' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'If a send fails', 'whatomate-chat-widget' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[crm_auto_retry]" value="1" <?php checked( 1, $settings['crm_auto_retry'] ); ?> />
								<?php esc_html_e( 'Try again automatically', 'whatomate-chat-widget' ); ?>
							</label>
							<p class="description">
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: number of tries, 2: number of days */
										__( 'Up to %1$d tries within %2$d days of the conversation, waiting longer between each. You can always resend by hand from Submissions.', 'whatomate-chat-widget' ),
										WCW_Auto_Retry::MAX_ATTEMPTS,
										WCW_Auto_Retry::MAX_AGE_DAYS
									)
								);
								?>
							</p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'Check', 'whatomate-chat-widget' ); ?></th>
						<td>
							<button type="button" class="button" id="wcw-test-connection"><?php esc_html_e( 'Test connection', 'whatomate-chat-widget' ); ?></button>
							<span id="wcw-test-connection-result" class="wcw-test-result" role="status" aria-live="polite"></span>
							<p class="description"><?php esc_html_e( 'Tests the values above, even before you save. Nothing is created in ERPNext.', 'whatomate-chat-widget' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
