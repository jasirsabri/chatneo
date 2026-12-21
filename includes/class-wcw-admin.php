<?php
/**
 * ChatNeo's admin menu, and the Overview screen it opens on.
 *
 *   ChatNeo
 *   ├── Overview       work with submissions   what needs attention, setup state, last 30 days
 *   ├── Submissions    work with submissions   DataViews list (WCW_Submissions_Page)
 *   ├── Route Builder  manage                  (WCW_Routes_Page)
 *   ├── Settings       manage                  (WCW_Settings)
 *   └── Access         administrators only     (WCW_Access)
 *
 * WordPress hides the items a user can't open, so sales staff see only
 * Overview and Submissions.
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCW_Admin {

	const TOP_SLUG = 'wcw-overview';

	/** @var WCW_Settings */
	private $settings_page;
	/** @var WCW_Routes_Page */
	private $routes_page;
	/** @var WCW_Submissions_Page */
	private $submissions_page;
	/** @var WCW_Access */
	private $access_page;

	public function __construct( $settings_page, $routes_page, $submissions_page, $access_page ) {
		$this->settings_page    = $settings_page;
		$this->routes_page      = $routes_page;
		$this->submissions_page = $submissions_page;
		$this->access_page      = $access_page;

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
	}

	public function register_menu() {
		$view   = WCW_Access::CAP_VIEW;
		$manage = WCW_Access::CAP_MANAGE;

		add_menu_page( __( 'ChatNeo', 'whatomate-chat-widget' ), __( 'ChatNeo', 'whatomate-chat-widget' ), $view, self::TOP_SLUG, array( $this, 'render_overview' ), WCW_Settings::menu_icon(), 58 );

		add_submenu_page( self::TOP_SLUG, __( 'Overview', 'whatomate-chat-widget' ), __( 'Overview', 'whatomate-chat-widget' ), $view, self::TOP_SLUG, array( $this, 'render_overview' ) );
		add_submenu_page( self::TOP_SLUG, __( 'Submissions', 'whatomate-chat-widget' ), __( 'Submissions', 'whatomate-chat-widget' ), $view, 'wcw-submissions', array( $this->submissions_page, 'render_page' ) );
		add_submenu_page( self::TOP_SLUG, __( 'Route Builder', 'whatomate-chat-widget' ), __( 'Route Builder', 'whatomate-chat-widget' ), $manage, 'wcw-routes', array( $this->routes_page, 'render_page' ) );
		add_submenu_page( self::TOP_SLUG, __( 'ChatNeo Settings', 'whatomate-chat-widget' ), __( 'Settings', 'whatomate-chat-widget' ), $manage, 'wcw-settings', array( $this->settings_page, 'render_settings_page' ) );
		add_submenu_page( self::TOP_SLUG, __( 'ChatNeo Access', 'whatomate-chat-widget' ), __( 'Access', 'whatomate-chat-widget' ), 'manage_options', 'wcw-access', array( $this->access_page, 'render_page' ) );
	}

	/**
	 * Everything the Overview shows, gathered in one place (and testable).
	 *
	 * @return array
	 */
	public static function overview_data() {
		$settings = WCW_Settings::get_settings();
		$routes   = WCW_Routes::get_routes();

		$whatsapp_routes = 0;
		$direct_routes   = 0;
		$crm_routes      = array();
		foreach ( $routes as $route ) {
			if ( 'direct_message' === $route['final_action']['type'] ) {
				++$direct_routes;
			} else {
				++$whatsapp_routes;
			}
			if ( ! empty( $route['crm']['enabled'] ) ) {
				$connector    = WCW_CRM::get_connector( WCW_CRM::route_connector_id( $route ) );
				$crm_routes[] = sprintf(
					/* translators: 1: route label, 2: CRM name, 3: record type */
					__( '%1$s → %2$s (%3$s)', 'whatomate-chat-widget' ),
					$route['label'],
					$connector ? $connector->label() : '?',
					WCW_CRM::route_record_type( $route )
				);
			}
		}

		return array(
			'failed'          => WCW_DB::count_crm_failed(),
			'stats'           => WCW_DB::stats_since( wp_date( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ),
			'widget_enabled'  => ! empty( $settings['enabled'] ),
			'position'        => 'bottom-left' === $settings['position'] ? 'left' : 'right',
			'whatsapp_number' => (string) $settings['whatsapp_number'],
			'routes_count'    => count( $routes ),
			'whatsapp_routes' => $whatsapp_routes,
			'direct_routes'   => $direct_routes,
			'crm_connected'   => WCW_CRM::is_connected( $settings ),
			'crm_routes'      => $crm_routes,
		);
	}

	/**
	 * One checklist row.
	 *
	 * @param bool   $done   Whether this step is complete.
	 * @param string $title  Step name.
	 * @param string $detail Current state, in words.
	 * @param string $state  Status word shown at the end ("Done", "Missing"…).
	 * @param string $link   Where to fix it, or '' for no link.
	 */
	private static function step( $done, $title, $detail, $state, $link = '' ) {
		?>
		<li class="wcw-step <?php echo $done ? 'is-done' : 'is-todo'; ?>">
			<span class="wcw-step__mark" aria-hidden="true"><?php echo $done ? '✓' : ''; ?></span>
			<span class="wcw-step__text">
				<strong><?php echo esc_html( $title ); ?></strong>
				<span class="wcw-step__detail"><?php echo esc_html( $detail ); ?></span>
			</span>
			<span class="wcw-step__state">
				<?php if ( $link ) : ?>
					<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $state ); ?></a>
				<?php else : ?>
					<?php echo esc_html( $state ); ?>
				<?php endif; ?>
			</span>
		</li>
		<?php
	}

	public function render_overview() {
		if ( ! current_user_can( WCW_Access::CAP_VIEW ) ) {
			return;
		}

		$d          = self::overview_data();
		$can_manage = current_user_can( WCW_Access::CAP_MANAGE );
		$subs_url   = admin_url( 'admin.php?page=wcw-submissions' );
		$settings   = $can_manage ? admin_url( 'admin.php?page=wcw-settings' ) : '';
		$routes     = $can_manage ? admin_url( 'admin.php?page=wcw-routes' ) : '';
		?>
		<div class="wrap wcw-overview-wrap">
			<h1><?php esc_html_e( 'ChatNeo', 'whatomate-chat-widget' ); ?></h1>

			<?php if ( $d['failed'] > 0 ) : ?>
				<div class="wcw-attention is-error">
					<p>
						<strong>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of submissions */
									_n( '%d finished conversation did not reach the CRM.', '%d finished conversations did not reach the CRM.', $d['failed'], 'whatomate-chat-widget' ),
									$d['failed']
								)
							);
							?>
						</strong>
						<?php esc_html_e( 'Each one shows the reason. Fix the route\'s CRM mapping if needed, then send them again.', 'whatomate-chat-widget' ); ?>
					</p>
					<p><a class="button button-primary" href="<?php echo esc_url( add_query_arg( 'status', 'failed', $subs_url ) ); ?>"><?php esc_html_e( 'Review and resend', 'whatomate-chat-widget' ); ?></a></p>
				</div>
			<?php else : ?>
				<div class="wcw-attention is-ok"><p><strong><?php esc_html_e( 'Nothing needs attention.', 'whatomate-chat-widget' ); ?></strong> <?php esc_html_e( 'Every finished conversation that should reach the CRM has.', 'whatomate-chat-widget' ); ?></p></div>
			<?php endif; ?>

			<div class="wcw-overview-grid">
				<section class="wcw-panel" aria-labelledby="wcw-stats-title">
					<h2 id="wcw-stats-title"><?php esc_html_e( 'Last 30 days', 'whatomate-chat-widget' ); ?></h2>
					<dl class="wcw-stats">
						<div><dt><?php esc_html_e( 'Chats started', 'whatomate-chat-widget' ); ?></dt><dd><?php echo esc_html( number_format_i18n( $d['stats']['started'] ) ); ?></dd></div>
						<div><dt><?php esc_html_e( 'Finished', 'whatomate-chat-widget' ); ?></dt><dd><?php echo esc_html( number_format_i18n( $d['stats']['finished'] ) ); ?></dd></div>
						<div><dt><?php esc_html_e( 'Sent to CRM', 'whatomate-chat-widget' ); ?></dt><dd><?php echo esc_html( number_format_i18n( $d['stats']['sent'] ) ); ?></dd></div>
						<div><dt><?php esc_html_e( 'Not sent', 'whatomate-chat-widget' ); ?></dt><dd><?php echo esc_html( number_format_i18n( $d['stats']['failed'] ) ); ?></dd></div>
					</dl>
					<p><a href="<?php echo esc_url( $subs_url ); ?>"><?php esc_html_e( 'All submissions', 'whatomate-chat-widget' ); ?></a></p>
				</section>

				<section class="wcw-panel" aria-labelledby="wcw-setup-title">
					<h2 id="wcw-setup-title"><?php esc_html_e( 'Setup', 'whatomate-chat-widget' ); ?></h2>
					<ul class="wcw-steps">
						<?php
						self::step(
							'' !== $d['whatsapp_number'],
							__( 'WhatsApp number', 'whatomate-chat-widget' ),
							'' !== $d['whatsapp_number'] ? $d['whatsapp_number'] : __( 'Routes that end on WhatsApp can\'t work without it.', 'whatomate-chat-widget' ),
							'' !== $d['whatsapp_number'] ? __( 'Done', 'whatomate-chat-widget' ) : __( 'Add it', 'whatomate-chat-widget' ),
							$settings
						);
						self::step(
							$d['routes_count'] > 0,
							__( 'Routes', 'whatomate-chat-widget' ),
							sprintf(
								/* translators: 1: number of routes, 2: number ending on WhatsApp, 3: number showing a contact message */
								__( '%1$d routes: %2$d end on WhatsApp, %3$d show a contact message.', 'whatomate-chat-widget' ),
								$d['routes_count'],
								$d['whatsapp_routes'],
								$d['direct_routes']
							),
							$d['routes_count'] > 0 ? __( 'Done', 'whatomate-chat-widget' ) : __( 'Add one', 'whatomate-chat-widget' ),
							$routes
						);
						self::step(
							$d['crm_connected'],
							__( 'CRM connection', 'whatomate-chat-widget' ),
							$d['crm_connected']
								? ( $d['crm_routes'] ? implode( ', ', $d['crm_routes'] ) : __( 'Connected, but no route sends to it yet.', 'whatomate-chat-widget' ) )
								: __( 'Optional. Send finished conversations to ERPNext CRM or Frappe CRM.', 'whatomate-chat-widget' ),
							$d['crm_connected'] ? __( 'Done', 'whatomate-chat-widget' ) : __( 'Set up', 'whatomate-chat-widget' ),
							$settings
						);
						self::step(
							$d['widget_enabled'],
							__( 'Chat bubble on your site', 'whatomate-chat-widget' ),
							$d['widget_enabled']
								? ( 'left' === $d['position'] ? __( 'Showing, bottom left.', 'whatomate-chat-widget' ) : __( 'Showing, bottom right.', 'whatomate-chat-widget' ) )
								: __( 'Turned off. Visitors don\'t see it.', 'whatomate-chat-widget' ),
							$d['widget_enabled'] ? __( 'Live', 'whatomate-chat-widget' ) : __( 'Turn on', 'whatomate-chat-widget' ),
							$settings
						);
						?>
					</ul>
				</section>
			</div>
		</div>
		<?php
	}
}
