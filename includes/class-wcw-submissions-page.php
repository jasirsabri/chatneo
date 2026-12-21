<?php
/**
 * Admin page: Submissions. The list itself is a DataViews app
 * (src/submissions, built to build/) talking to the chatneo/v1 REST API;
 * this class mounts it, keeps the CSV export, and puts the "not sent to
 * the CRM" count on the admin menu.
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCW_Submissions_Page {

	const SCRIPT_HANDLE = 'wcw-submissions-app';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu_badge' ), 999 );
		add_action( 'admin_post_wcw_export_submissions_csv', array( $this, 'export_csv' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Path to a built file, or '' when the build is missing (e.g. a copy
	 * taken straight from the source repository without running the build).
	 */
	private static function asset_file() {
		$file = WCW_PLUGIN_DIR . 'build/submissions.asset.php';
		return file_exists( $file ) ? $file : '';
	}

	public function enqueue_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'wcw-submissions' ) || '' === self::asset_file() ) {
			return;
		}

		$asset = include self::asset_file();

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			WCW_PLUGIN_URL . 'build/submissions.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);
		wp_set_script_translations( self::SCRIPT_HANDLE, 'whatomate-chat-widget' );

		// DataViews' stylesheet (copied into build/ by the build), then ours.
		wp_register_style( 'wcw-dataviews', WCW_PLUGIN_URL . 'build/dataviews.css', array( 'wp-components' ), $asset['version'] );
		wp_style_add_data( 'wcw-dataviews', 'rtl', 'replace' );
		wp_enqueue_style( self::SCRIPT_HANDLE, WCW_PLUGIN_URL . 'build/style-submissions.css', array( 'wcw-dataviews' ), $asset['version'] );
		wp_style_add_data( self::SCRIPT_HANDLE, 'rtl', 'replace' );

		$routes = array();
		foreach ( WCW_Routes::get_routes() as $route ) {
			$routes[] = array(
				'value' => $route['id'],
				'label' => $route['label'],
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the initial filter.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';

		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.wcwSubmissions = ' . wp_json_encode(
				array(
					'routes'        => $routes,
					'canManage'     => current_user_can( WCW_Access::CAP_MANAGE ),
					'initialStatus' => array_key_exists( $status, WCW_DB::status_conditions() ) ? $status : '',
					'exportUrl'     => wp_nonce_url( admin_url( 'admin-post.php?action=wcw_export_submissions_csv' ), 'wcw_export_submissions_csv' ),
				)
			) . ';',
			'before'
		);
	}

	public function render_page() {
		if ( ! current_user_can( WCW_Access::CAP_VIEW ) ) {
			return;
		}
		?>
		<div class="wrap wcw-submissions-wrap">
			<h1><?php esc_html_e( 'Submissions', 'whatomate-chat-widget' ); ?></h1>
			<?php if ( '' === self::asset_file() ) : ?>
				<div class="notice notice-error"><p>
					<?php esc_html_e( 'The Submissions screen files are missing. Install ChatNeo from its release zip, which includes them.', 'whatomate-chat-widget' ); ?>
				</p></div>
			<?php else : ?>
				<div id="wcw-submissions-app"><p class="description"><?php esc_html_e( 'Loading…', 'whatomate-chat-widget' ); ?></p></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Count of submissions not yet sent to the CRM, on the ChatNeo menu and
	 * its Submissions item, the way WordPress shows pending comments. Added
	 * to the menu globals after registration so page hook names don't
	 * change with the count.
	 */
	public function add_menu_badge() {
		global $menu, $submenu;

		if ( ! current_user_can( WCW_Access::CAP_VIEW ) ) {
			return;
		}

		$count = WCW_DB::count_crm_failed();
		if ( $count < 1 ) {
			return;
		}

		$badge = sprintf(
			' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%1$d</span><span class="screen-reader-text">%2$s</span></span>',
			$count,
			/* translators: %d: number of submissions not sent to the CRM */
			esc_html( sprintf( _n( '%d submission not sent to the CRM', '%d submissions not sent to the CRM', $count, 'whatomate-chat-widget' ), $count ) )
		);

		foreach ( (array) $menu as $i => $item ) {
			if ( isset( $item[2] ) && WCW_Admin::TOP_SLUG === $item[2] ) {
				$menu[ $i ][0] .= $badge; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
		if ( isset( $submenu[ WCW_Admin::TOP_SLUG ] ) ) {
			foreach ( $submenu[ WCW_Admin::TOP_SLUG ] as $i => $item ) {
				if ( isset( $item[2] ) && 'wcw-submissions' === $item[2] ) {
					$submenu[ WCW_Admin::TOP_SLUG ][ $i ][0] .= $badge; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				}
			}
		}
	}

	private static function decode_answers( $raw ) {
		if ( empty( $raw ) ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * CSV of every submission matching the list's current filters.
	 */
	public function export_csv() {
		if ( ! current_user_can( WCW_Access::CAP_VIEW ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wcw_export_submissions_csv' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'whatomate-chat-widget' ) );
		}

		$submissions = WCW_DB::query_all_submissions(
			array(
				'route'   => isset( $_GET['route'] ) ? sanitize_key( wp_unslash( $_GET['route'] ) ) : '',
				'status'  => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
				'search'  => isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '',
				'orderby' => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'date',
				'order'   => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc',
			)
		);

		// The CSV's answer columns are the union of every answer key
		// present across the exported rows, since different routes
		// collect different fields.
		$all_keys     = array();
		$decoded_rows = array();
		foreach ( $submissions as $sub ) {
			$answers        = self::decode_answers( $sub->answers );
			$decoded_rows[] = $answers;
			$all_keys       = array_unique( array_merge( $all_keys, array_keys( $answers ) ) );
		}

		$settings = WCW_Settings::get_settings();

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=chatneo-submissions-' . gmdate( 'Y-m-d' ) . '.csv' );

		$output = fopen( 'php://output', 'w' );
		fputcsv( $output, array_merge( array( 'Route', 'Name' ), $all_keys, array( 'Ending', 'CRM Synced', 'CRM Error', 'CRM', 'CRM Record', 'Message Sent', 'Page URL', 'Date (site time)' ) ) );

		foreach ( $submissions as $i => $sub ) {
			$row = array( $sub->route_label, $sub->name );
			foreach ( $all_keys as $key ) {
				$row[] = isset( $decoded_rows[ $i ][ $key ] ) ? $decoded_rows[ $i ][ $key ] : '';
			}
			$connector = ! empty( $sub->crm_connector ) ? WCW_CRM::get_connector( $sub->crm_connector ) : null;
			$row[]     = $sub->final_action_type;
			$row[]     = ! empty( $sub->crm_synced ) ? 'Yes' : 'No';
			$row[]     = $sub->crm_sync_error;
			$row[]     = $connector ? $connector->label() : '';
			$row[]     = isset( $sub->crm_record_id ) ? $sub->crm_record_id : '';
			$row[]     = $sub->outcome_message;
			$row[]     = $sub->page_url;
			$row[]     = $sub->created_at;
			fputcsv( $output, self::csv_safe( $row ) );
		}

		fclose( $output );
		exit;
	}

	/**
	 * Stop spreadsheet apps treating visitor-typed text as a formula
	 * (e.g. a name starting with "="), by prefixing such cells with '.
	 * Plain numbers such as +971500000000 are left alone.
	 *
	 * @param array $row Cell values.
	 */
	public static function csv_safe( $row ) {
		return array_map(
			function ( $cell ) {
				$cell = (string) $cell;
				if ( '' === $cell ) {
					return $cell;
				}
				$risky = false !== strpos( "=@\t\r", $cell[0] )
					|| ( false !== strpos( '+-', $cell[0] ) && ! preg_match( '/^[+-][\d\s().]*$/', $cell ) );
				return $risky ? "'" . $cell : $cell;
			},
			$row
		);
	}
}
