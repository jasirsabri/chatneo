<?php
/**
 * Admin page: the Route Builder. Each route (Sales, Careers, Support, or
 * anything an admin defines) is edited here — its questions, what happens
 * when a visitor finishes, and where it goes in the CRM.
 *
 * Since 2.1 the screen is a React app (src/routes, built to build/) that
 * loads and saves through chatneo/v1/routes; this class only mounts it.
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCW_Routes_Page {

	const SCRIPT_HANDLE = 'wcw-routes-app';

	public function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	private static function asset_file() {
		$file = WCW_PLUGIN_DIR . 'build/routes.asset.php';
		return file_exists( $file ) ? $file : '';
	}

	public function enqueue_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'wcw-routes' ) || '' === self::asset_file() ) {
			return;
		}

		$asset = include self::asset_file();

		wp_enqueue_script( self::SCRIPT_HANDLE, WCW_PLUGIN_URL . 'build/routes.js', $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( self::SCRIPT_HANDLE, 'whatomate-chat-widget' );
		wp_enqueue_style( self::SCRIPT_HANDLE, WCW_PLUGIN_URL . 'build/style-routes.css', array( 'wp-components' ), $asset['version'] );
		wp_style_add_data( self::SCRIPT_HANDLE, 'rtl', 'replace' );

		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.wcwRoutes = ' . wp_json_encode(
				array(
					'settingsUrl' => admin_url( 'admin.php?page=wcw-settings' ),
				)
			) . ';',
			'before'
		);
	}

	public function render_page() {
		if ( ! current_user_can( WCW_Access::CAP_MANAGE ) ) {
			return;
		}
		?>
		<div class="wrap wcw-routes-wrap">
			<h1><?php esc_html_e( 'Route Builder', 'whatomate-chat-widget' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Each route is a button visitors can pick after giving their name. Set what it asks, how the chat ends, and whether the conversation goes to your CRM.', 'whatomate-chat-widget' ); ?>
			</p>
			<?php if ( '' === self::asset_file() ) : ?>
				<div class="notice notice-error"><p>
					<?php esc_html_e( 'The Route Builder screen files are missing. Install ChatNeo from its release zip, which includes them.', 'whatomate-chat-widget' ); ?>
				</p></div>
			<?php else : ?>
				<div id="wcw-routes-app"><p class="description"><?php esc_html_e( 'Loading…', 'whatomate-chat-widget' ); ?></p></div>
			<?php endif; ?>
		</div>
		<?php
	}
}
