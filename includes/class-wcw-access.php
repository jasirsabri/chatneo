<?php
/**
 * Who can do what in ChatNeo's admin.
 *
 * Two permissions, each granted to whichever roles the administrator ticks
 * on ChatNeo > Access:
 *   - chatneo_manage            Settings, Route Builder, CRM setup, deleting
 *                               submissions.
 *   - chatneo_view_submissions  Overview and Submissions: view, search,
 *                               export, and resend to the CRM.
 *
 * Anyone who can manage_options (administrators) always has both. The
 * permissions are granted on the fly through `user_has_cap` rather than
 * written into the roles, so deactivating ChatNeo leaves no trace on the
 * site's roles, and the Access screen is always the single source of truth.
 *
 * Only administrators can open the Access screen, so a ChatNeo manager can't
 * grant themselves or others more than they were given.
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCW_Access {

	const CAP_MANAGE    = 'chatneo_manage';
	const CAP_VIEW      = 'chatneo_view_submissions';
	const OPTION_KEY    = 'wcw_access';
	const SALES_ROLE    = 'chatneo_sales';
	const NONCE_SAVE    = 'wcw_save_access';
	const NONCE_SALES   = 'wcw_create_sales_role';

	public function __construct() {
		add_filter( 'user_has_cap', array( __CLASS__, 'grant_caps' ), 10, 4 );
		add_filter( 'option_page_capability_wcw_settings_group', array( __CLASS__, 'manage_cap' ) );
		add_action( 'admin_post_wcw_save_access', array( $this, 'handle_save' ) );
		add_action( 'admin_post_wcw_create_sales_role', array( $this, 'handle_create_sales_role' ) );
	}

	/**
	 * Capability Settings saves through options.php need (defaults to
	 * manage_options otherwise).
	 */
	public static function manage_cap() {
		return self::CAP_MANAGE;
	}

	/**
	 * @return array { manage_roles: string[], view_roles: string[] }
	 */
	public static function get_access() {
		$saved = get_option( self::OPTION_KEY, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'manage_roles' => isset( $saved['manage_roles'] ) ? array_values( array_map( 'strval', (array) $saved['manage_roles'] ) ) : array(),
			'view_roles'   => isset( $saved['view_roles'] ) ? array_values( array_map( 'strval', (array) $saved['view_roles'] ) ) : array(),
		);
	}

	/**
	 * Grant ChatNeo's capabilities according to the user's roles.
	 *
	 * @param bool[]  $allcaps All capabilities the user has.
	 * @param array   $caps    Primitive caps being checked (unused).
	 * @param array   $args    Requested capability and context (unused).
	 * @param WP_User $user    The user.
	 */
	public static function grant_caps( $allcaps, $caps, $args, $user ) {
		if ( ! empty( $allcaps['manage_options'] ) ) {
			$allcaps[ self::CAP_MANAGE ] = true;
			$allcaps[ self::CAP_VIEW ]   = true;
			return $allcaps;
		}

		$roles = ( $user && isset( $user->roles ) ) ? (array) $user->roles : array();
		if ( empty( $roles ) ) {
			return $allcaps;
		}

		$access = self::get_access();
		if ( array_intersect( $roles, $access['manage_roles'] ) ) {
			// Managing implies working with submissions too.
			$allcaps[ self::CAP_MANAGE ] = true;
			$allcaps[ self::CAP_VIEW ]   = true;
		}
		if ( array_intersect( $roles, $access['view_roles'] ) ) {
			$allcaps[ self::CAP_VIEW ] = true;
		}

		return $allcaps;
	}

	/**
	 * Roles shown on the Access screen: every role on the site, with the
	 * ones that already have manage_options marked as always-on.
	 *
	 * @return array[] { slug, name, locked, manage, view }
	 */
	public static function roles_for_screen() {
		$access = self::get_access();
		$out    = array();

		foreach ( wp_roles()->roles as $slug => $role ) {
			$locked = ! empty( $role['capabilities']['manage_options'] );
			$out[]  = array(
				'slug'   => $slug,
				'name'   => translate_user_role( $role['name'] ),
				'locked' => $locked,
				'manage' => $locked || in_array( $slug, $access['manage_roles'], true ),
				'view'   => $locked || in_array( $slug, $access['view_roles'], true ) || in_array( $slug, $access['manage_roles'], true ),
			);
		}

		return $out;
	}

	public function handle_save() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_SAVE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'whatomate-chat-widget' ) );
		}

		$valid  = array_keys( wp_roles()->roles );
		$manage = isset( $_POST['manage_roles'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['manage_roles'] ) ) : array();
		$view   = isset( $_POST['view_roles'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['view_roles'] ) ) : array();

		update_option(
			self::OPTION_KEY,
			array(
				'manage_roles' => array_values( array_intersect( $manage, $valid ) ),
				'view_roles'   => array_values( array_intersect( $view, $valid ) ),
			)
		);

		wp_safe_redirect( add_query_arg( array( 'page' => 'wcw-access', 'wcw_saved' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Create the "Sales team" role (can log in and work with submissions,
	 * nothing else) and tick it for "Work with submissions".
	 */
	public function handle_create_sales_role() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_SALES ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'whatomate-chat-widget' ) );
		}

		if ( null === get_role( self::SALES_ROLE ) ) {
			add_role( self::SALES_ROLE, __( 'Sales team', 'whatomate-chat-widget' ), array( 'read' => true ) );
		}

		$access = self::get_access();
		if ( ! in_array( self::SALES_ROLE, $access['view_roles'], true ) ) {
			$access['view_roles'][] = self::SALES_ROLE;
			update_option( self::OPTION_KEY, $access );
		}

		wp_safe_redirect( add_query_arg( array( 'page' => 'wcw-access', 'wcw_role_created' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$roles = self::roles_for_screen();
		?>
		<div class="wrap wcw-access-wrap">
			<h1><?php esc_html_e( 'Access', 'whatomate-chat-widget' ); ?></h1>

			<?php if ( isset( $_GET['wcw_saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Access saved.', 'whatomate-chat-widget' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['wcw_role_created'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php esc_html_e( 'The Sales team role is ready and can work with submissions. Give it to people under Users: edit a user and choose Sales team as their role, or pick it when adding a new user.', 'whatomate-chat-widget' ); ?>
				</p></div>
			<?php endif; ?>

			<p><?php esc_html_e( 'Choose which roles can use ChatNeo. Administrators can always do everything.', 'whatomate-chat-widget' ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wcw_save_access" />
				<?php wp_nonce_field( self::NONCE_SAVE ); ?>

				<table class="widefat striped wcw-access-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Role', 'whatomate-chat-widget' ); ?></th>
							<th scope="col">
								<?php esc_html_e( 'Work with submissions', 'whatomate-chat-widget' ); ?>
								<span class="description"><?php esc_html_e( 'Overview and Submissions: view, search, export, send to CRM', 'whatomate-chat-widget' ); ?></span>
							</th>
							<th scope="col">
								<?php esc_html_e( 'Manage ChatNeo', 'whatomate-chat-widget' ); ?>
								<span class="description"><?php esc_html_e( 'Settings, Route Builder, CRM setup, deleting submissions', 'whatomate-chat-widget' ); ?></span>
							</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $roles as $role ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $role['name'] ); ?><?php echo $role['locked'] ? ' <span class="description">' . esc_html__( '(always)', 'whatomate-chat-widget' ) . '</span>' : ''; ?></th>
								<td>
									<label>
										<input type="checkbox" class="wcw-access-view" name="view_roles[]" value="<?php echo esc_attr( $role['slug'] ); ?>" <?php checked( $role['view'] ); ?> <?php disabled( $role['locked'] ); ?> />
										<span class="screen-reader-text">
											<?php
											/* translators: %s: role name */
											echo esc_html( sprintf( __( '%s can work with submissions', 'whatomate-chat-widget' ), $role['name'] ) );
											?>
										</span>
									</label>
								</td>
								<td>
									<label>
										<input type="checkbox" class="wcw-access-manage" name="manage_roles[]" value="<?php echo esc_attr( $role['slug'] ); ?>" <?php checked( $role['manage'] ); ?> <?php disabled( $role['locked'] ); ?> />
										<span class="screen-reader-text">
											<?php
											/* translators: %s: role name */
											echo esc_html( sprintf( __( '%s can manage ChatNeo', 'whatomate-chat-widget' ), $role['name'] ) );
											?>
										</span>
									</label>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description"><?php esc_html_e( 'Manage ChatNeo includes working with submissions.', 'whatomate-chat-widget' ); ?></p>

				<?php submit_button( __( 'Save access', 'whatomate-chat-widget' ) ); ?>
			</form>

			<?php if ( null === get_role( self::SALES_ROLE ) ) : ?>
				<h2 class="title"><?php esc_html_e( 'Sales team role', 'whatomate-chat-widget' ); ?></h2>
				<p><?php esc_html_e( 'Creates a "Sales team" role that can log in and work with submissions, and nothing else on the site. Then assign it to your sales staff under Users.', 'whatomate-chat-widget' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wcw_create_sales_role" />
					<?php wp_nonce_field( self::NONCE_SALES ); ?>
					<?php submit_button( __( 'Create Sales team role', 'whatomate-chat-widget' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
