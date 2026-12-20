<?php
/**
 * Admin page: Submissions. One generic list for every route's submissions —
 * replaces the old separate Leads and Transfers pages, since a submission's
 * shape now depends entirely on which route it came through.
 *
 * Also where CRM failures are surfaced and fixed: each row shows its CRM
 * status in words (with the full error when a push failed), failed rows can
 * be retried singly or in bulk, and the admin menu carries a count of rows
 * that still haven't reached the CRM.
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCW_Submissions_Page {

	const PER_PAGE = 20;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_menu', array( $this, 'add_menu_badge' ), 999 );
		add_action( 'admin_post_wcw_export_submissions_csv', array( $this, 'export_csv' ) );
		add_action( 'admin_post_wcw_delete_submission', array( $this, 'handle_delete' ) );
		add_action( 'admin_post_wcw_retry_submission', array( $this, 'handle_retry' ) );
		add_action( 'admin_post_wcw_bulk_submissions', array( $this, 'handle_bulk' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function enqueue_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'wcw-submissions' ) ) {
			return;
		}
		wp_enqueue_script(
			'wcw-submissions-admin',
			WCW_PLUGIN_URL . 'assets/js/submissions-admin.js',
			array(),
			WCW_VERSION,
			true
		);
		wp_localize_script(
			'wcw-submissions-admin',
			'wcwSubmissionsAdmin',
			array(
				'confirmDelete' => __( 'Delete the selected submissions? This cannot be undone.', 'whatomate-chat-widget' ),
			)
		);
	}

	public function add_menu() {
		add_submenu_page(
			'wcw-settings',
			__( 'Submissions', 'whatomate-chat-widget' ),
			__( 'Submissions', 'whatomate-chat-widget' ),
			'manage_options',
			'wcw-submissions',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Put a count of submissions that failed to reach the CRM on the
	 * ChatNeo menu and its Submissions item, the same way WordPress shows
	 * pending comments. Added to the menu globals after registration (not
	 * into the menu titles passed to add_menu_page) so the admin page hook
	 * names don't change with the count.
	 */
	public function add_menu_badge() {
		global $menu, $submenu;

		if ( ! current_user_can( 'manage_options' ) ) {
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
			if ( isset( $item[2] ) && 'wcw-settings' === $item[2] ) {
				$menu[ $i ][0] .= $badge; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
		if ( isset( $submenu['wcw-settings'] ) ) {
			foreach ( $submenu['wcw-settings'] as $i => $item ) {
				if ( isset( $item[2] ) && 'wcw-submissions' === $item[2] ) {
					$submenu['wcw-settings'][ $i ][0] .= $badge; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				}
			}
		}
	}

	/**
	 * Filters from the query string, shared by the list and the CSV export.
	 */
	private static function current_filters() {
		return array(
			'route' => isset( $_GET['route'] ) ? sanitize_key( wp_unslash( $_GET['route'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'crm'   => ( isset( $_GET['crm'] ) && 'failed' === $_GET['crm'] ) ? 'failed' : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$filters      = self::current_filters();
		$route_filter = $filters['route'];
		$crm_failed   = 'failed' === $filters['crm'];

		$total_items  = WCW_DB::get_total_submissions_count( $route_filter, $crm_failed );
		$total_pages  = max( 1, (int) ceil( $total_items / self::PER_PAGE ) );
		$current_page = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_page = min( $current_page, $total_pages );
		$offset       = ( $current_page - 1 ) * self::PER_PAGE;

		$submissions  = WCW_DB::get_submissions( self::PER_PAGE, $offset, $route_filter, $crm_failed );
		$routes       = WCW_Routes::get_routes();
		$settings     = WCW_Settings::get_settings();
		$failed_count = WCW_DB::count_crm_failed();

		$export_url = wp_nonce_url(
			add_query_arg( array_filter( $filters ), admin_url( 'admin-post.php?action=wcw_export_submissions_csv' ) ),
			'wcw_export_submissions_csv'
		);
		$base_url   = admin_url( 'admin.php?page=wcw-submissions' );
		?>
		<div class="wrap wcw-submissions-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Submissions', 'whatomate-chat-widget' ); ?></h1>
			<a href="<?php echo esc_url( $export_url ); ?>" class="page-title-action"><?php esc_html_e( 'Export CSV', 'whatomate-chat-widget' ); ?></a>
			<hr class="wp-header-end">

			<?php $this->render_result_notices(); ?>

			<?php if ( $failed_count > 0 && ! $crm_failed ) : ?>
				<div class="notice notice-error inline">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of submissions */
								_n( '%d finished conversation did not reach the CRM.', '%d finished conversations did not reach the CRM.', $failed_count, 'whatomate-chat-widget' ),
								$failed_count
							)
						);
						?>
						<a href="<?php echo esc_url( add_query_arg( 'crm', 'failed', $base_url ) ); ?>"><?php esc_html_e( 'Review and retry them', 'whatomate-chat-widget' ); ?></a>
					</p>
				</div>
			<?php endif; ?>

			<ul class="subsubsub">
				<li><a href="<?php echo esc_url( $base_url ); ?>" <?php echo ( '' === $route_filter && ! $crm_failed ) ? 'class="current" aria-current="page"' : ''; ?>><?php esc_html_e( 'All', 'whatomate-chat-widget' ); ?></a></li>
				<?php foreach ( $routes as $route ) : ?>
					| <li><a href="<?php echo esc_url( add_query_arg( 'route', $route['id'], $base_url ) ); ?>" <?php echo ( $route_filter === $route['id'] && ! $crm_failed ) ? 'class="current" aria-current="page"' : ''; ?>><?php echo esc_html( $route['label'] ); ?></a></li>
				<?php endforeach; ?>
				| <li><a href="<?php echo esc_url( add_query_arg( 'crm', 'failed', $base_url ) ); ?>" <?php echo $crm_failed ? 'class="current" aria-current="page"' : ''; ?>><?php esc_html_e( 'Not sent to CRM', 'whatomate-chat-widget' ); ?> <span class="count">(<?php echo (int) $failed_count; ?>)</span></a></li>
			</ul>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcw-submissions-form">
				<input type="hidden" name="action" value="wcw_bulk_submissions" />
				<input type="hidden" name="paged" value="<?php echo esc_attr( $current_page ); ?>" />
				<input type="hidden" name="route" value="<?php echo esc_attr( $route_filter ); ?>" />
				<input type="hidden" name="crm" value="<?php echo esc_attr( $filters['crm'] ); ?>" />
				<?php wp_nonce_field( 'wcw_bulk_submissions' ); ?>

				<div class="tablenav top wcw-bulk-actions-bar">
					<div class="alignleft actions bulkactions">
						<label for="wcw-bulk-action" class="screen-reader-text"><?php esc_html_e( 'Bulk action', 'whatomate-chat-widget' ); ?></label>
						<select name="bulk_action" id="wcw-bulk-action">
							<option value=""><?php esc_html_e( 'Bulk actions', 'whatomate-chat-widget' ); ?></option>
							<option value="retry"><?php esc_html_e( 'Send to CRM', 'whatomate-chat-widget' ); ?></option>
							<option value="delete"><?php esc_html_e( 'Delete', 'whatomate-chat-widget' ); ?></option>
						</select>
						<button type="submit" class="button action" id="wcw-bulk-apply" disabled><?php esc_html_e( 'Apply', 'whatomate-chat-widget' ); ?></button>
					</div>
					<div class="tablenav-pages one-page">
						<span class="displaying-num">
							<?php
							/* translators: %s: number of items */
							echo esc_html( sprintf( _n( '%s item', '%s items', $total_items, 'whatomate-chat-widget' ), number_format_i18n( $total_items ) ) );
							?>
						</span>
					</div>
					<br class="clear" />
				</div>

				<table class="wp-list-table widefat fixed striped wcw-responsive-table">
					<thead>
						<tr>
							<td class="manage-column column-cb check-column"><label class="screen-reader-text" for="wcw-select-all"><?php esc_html_e( 'Select all', 'whatomate-chat-widget' ); ?></label><input type="checkbox" id="wcw-select-all" /></td>
							<th scope="col"><?php esc_html_e( 'Name', 'whatomate-chat-widget' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Route', 'whatomate-chat-widget' ); ?></th>
							<th scope="col" class="wcw-col-answers"><?php esc_html_e( 'Answers', 'whatomate-chat-widget' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Ending', 'whatomate-chat-widget' ); ?></th>
							<th scope="col" class="wcw-col-crm"><?php esc_html_e( 'CRM', 'whatomate-chat-widget' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Date', 'whatomate-chat-widget' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $submissions ) ) : ?>
							<tr><td colspan="7"><?php echo $crm_failed ? esc_html__( 'Nothing waiting. Every finished conversation has reached the CRM.', 'whatomate-chat-widget' ) : esc_html__( 'No submissions yet.', 'whatomate-chat-widget' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $submissions as $sub ) : ?>
								<?php
								$answers  = self::decode_answers( $sub->answers );
								$row_args = array_filter( array_merge( $filters, array( 'paged' => $current_page ) ) );

								$delete_url = wp_nonce_url(
									add_query_arg( array_merge( $row_args, array( 'action' => 'wcw_delete_submission', 'id' => absint( $sub->id ) ) ), admin_url( 'admin-post.php' ) ),
									'wcw_delete_submission_' . $sub->id
								);
								$can_retry = '' === WCW_CRM::retry_blocker( $settings, $sub );
								$retry_url = wp_nonce_url(
									add_query_arg( array_merge( $row_args, array( 'action' => 'wcw_retry_submission', 'id' => absint( $sub->id ) ) ), admin_url( 'admin-post.php' ) ),
									'wcw_retry_submission_' . $sub->id
								);
								$ending = self::ending_label( $sub->final_action_type );
								?>
								<tr>
									<th class="check-column" scope="row">
										<label class="screen-reader-text" for="wcw-sub-<?php echo esc_attr( $sub->id ); ?>">
											<?php
											/* translators: %s: visitor name */
											echo esc_html( sprintf( __( 'Select %s', 'whatomate-chat-widget' ), $sub->name ) );
											?>
										</label>
										<input type="checkbox" class="wcw-row-checkbox" id="wcw-sub-<?php echo esc_attr( $sub->id ); ?>" name="submission_ids[]" value="<?php echo esc_attr( $sub->id ); ?>" />
									</th>
									<td data-label="<?php esc_attr_e( 'Name', 'whatomate-chat-widget' ); ?>" class="has-row-actions">
										<strong><?php echo esc_html( $sub->name ); ?></strong>
										<div class="row-actions">
											<?php if ( $can_retry ) : ?>
												<span class="wcw-retry"><a href="<?php echo esc_url( $retry_url ); ?>"><?php echo empty( $sub->crm_sync_error ) ? esc_html__( 'Send to CRM', 'whatomate-chat-widget' ) : esc_html__( 'Retry CRM', 'whatomate-chat-widget' ); ?></a> | </span>
											<?php endif; ?>
											<span class="trash"><a href="<?php echo esc_url( $delete_url ); ?>" class="submitdelete" onclick="return confirm('<?php echo esc_js( __( 'Delete this submission? This cannot be undone.', 'whatomate-chat-widget' ) ); ?>');"><?php esc_html_e( 'Delete', 'whatomate-chat-widget' ); ?></a></span>
										</div>
									</td>
									<td data-label="<?php esc_attr_e( 'Route', 'whatomate-chat-widget' ); ?>"><?php echo esc_html( $sub->route_label ); ?></td>
									<td data-label="<?php esc_attr_e( 'Answers', 'whatomate-chat-widget' ); ?>" class="wcw-col-answers">
										<?php
										$parts = array();
										foreach ( $answers as $k => $v ) {
											if ( '' !== $v ) {
												$parts[] = '<span class="wcw-answer-key">' . esc_html( $k ) . '</span> ' . esc_html( $v );
											}
										}
										echo wp_kses_post( implode( '<br>', $parts ) );
										?>
									</td>
									<td data-label="<?php esc_attr_e( 'Ending', 'whatomate-chat-widget' ); ?>"><?php echo esc_html( $ending ); ?></td>
									<td data-label="<?php esc_attr_e( 'CRM', 'whatomate-chat-widget' ); ?>" class="wcw-col-crm">
										<?php if ( ! empty( $sub->crm_synced ) ) : ?>
											<span class="wcw-status wcw-status-ok"><?php esc_html_e( 'Sent', 'whatomate-chat-widget' ); ?></span>
										<?php elseif ( ! empty( $sub->crm_sync_error ) ) : ?>
											<span class="wcw-status wcw-status-error"><?php esc_html_e( 'Not sent', 'whatomate-chat-widget' ); ?></span>
											<span class="wcw-crm-error"><?php echo esc_html( $sub->crm_sync_error ); ?></span>
										<?php else : ?>
											<span class="wcw-status"><?php echo empty( $sub->final_action_type ) ? esc_html__( 'Not finished', 'whatomate-chat-widget' ) : esc_html__( 'Not set up', 'whatomate-chat-widget' ); ?></span>
										<?php endif; ?>
									</td>
									<td data-label="<?php esc_attr_e( 'Date', 'whatomate-chat-widget' ); ?>"><?php echo esc_html( get_date_from_gmt( $sub->created_at, 'Y-m-d H:i' ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</form>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'    => add_query_arg( 'paged', '%#%' ),
								'format'  => '',
								'total'   => $total_pages,
								'current' => $current_page,
							)
						)
					);
					?>
				</div></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Readable name for how a conversation ended.
	 */
	private static function ending_label( $type ) {
		if ( 'whatsapp' === $type ) {
			return __( 'WhatsApp', 'whatomate-chat-widget' );
		}
		if ( 'direct_message' === $type ) {
			return __( 'Contact message', 'whatomate-chat-widget' );
		}
		return __( 'Unfinished', 'whatomate-chat-widget' );
	}

	/**
	 * Success/failure notices after a delete or retry redirect.
	 */
	private function render_result_notices() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display of redirect flags.
		if ( isset( $_GET['wcw_deleted'] ) ) {
			$n = (int) $_GET['wcw_deleted'];
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				/* translators: %d: number of submissions deleted */
				esc_html( sprintf( _n( '%d submission deleted.', '%d submissions deleted.', $n, 'whatomate-chat-widget' ), $n ) )
			);
		}

		if ( isset( $_GET['wcw_sent'] ) || isset( $_GET['wcw_not_sent'] ) ) {
			$sent     = isset( $_GET['wcw_sent'] ) ? (int) $_GET['wcw_sent'] : 0;
			$not_sent = isset( $_GET['wcw_not_sent'] ) ? (int) $_GET['wcw_not_sent'] : 0;

			if ( $sent > 0 ) {
				printf(
					'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
					/* translators: %d: number of submissions */
					esc_html( sprintf( _n( '%d submission sent to the CRM.', '%d submissions sent to the CRM.', $sent, 'whatomate-chat-widget' ), $sent ) )
				);
			}
			if ( $not_sent > 0 ) {
				printf(
					'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
					/* translators: %d: number of submissions */
					esc_html( sprintf( _n( '%d submission could not be sent. Its CRM column shows why.', '%d submissions could not be sent. The CRM column shows why for each.', $not_sent, 'whatomate-chat-widget' ), $not_sent ) )
				);
			}
		}
		// phpcs:enable
	}

	private static function decode_answers( $raw ) {
		if ( empty( $raw ) ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Back to the list, keeping the filters and page the admin was on.
	 *
	 * @param array $source $_GET or $_POST.
	 * @param array $flags  Result flags for the notice.
	 */
	private static function redirect_back( $source, $flags ) {
		$args = array(
			'page'  => 'wcw-submissions',
			'paged' => isset( $source['paged'] ) ? max( 1, (int) $source['paged'] ) : 1,
			'route' => isset( $source['route'] ) ? sanitize_key( wp_unslash( $source['route'] ) ) : '',
			'crm'   => ( isset( $source['crm'] ) && 'failed' === $source['crm'] ) ? 'failed' : '',
		);
		$args = array_filter( $args ) + $flags;

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public function handle_delete() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'whatomate-chat-widget' ) );
		}

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		if ( ! $id || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wcw_delete_submission_' . $id ) ) {
			wp_die( esc_html__( 'Invalid request.', 'whatomate-chat-widget' ) );
		}

		$deleted = WCW_DB::delete_submission( $id ) ? 1 : 0;

		self::redirect_back( $_GET, array( 'wcw_deleted' => $deleted ) );
	}

	public function handle_retry() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'whatomate-chat-widget' ) );
		}

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		if ( ! $id || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wcw_retry_submission_' . $id ) ) {
			wp_die( esc_html__( 'Invalid request.', 'whatomate-chat-widget' ) );
		}

		$sub    = WCW_DB::get_submission( $id );
		$result = $sub ? WCW_CRM::retry_submission( $sub ) : array( 'success' => false );

		self::redirect_back(
			$_GET,
			$result['success'] ? array( 'wcw_sent' => 1 ) : array( 'wcw_not_sent' => 1 )
		);
	}

	public function handle_bulk() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'wcw_bulk_submissions' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'whatomate-chat-widget' ) );
		}

		$action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		$ids    = isset( $_POST['submission_ids'] ) && is_array( $_POST['submission_ids'] )
			? array_filter( array_map( 'absint', wp_unslash( $_POST['submission_ids'] ) ) )
			: array();

		if ( 'delete' === $action ) {
			$deleted = 0;
			foreach ( $ids as $id ) {
				if ( WCW_DB::delete_submission( $id ) ) {
					++$deleted;
				}
			}
			self::redirect_back( $_POST, array( 'wcw_deleted' => $deleted ) );
		}

		if ( 'retry' === $action ) {
			$settings = WCW_Settings::get_settings();
			$sent     = 0;
			$not_sent = 0;

			// One page of rows at most, so the request stays well inside
			// PHP's time limit even if ERPNext is slow (10s timeout each).
			foreach ( array_slice( $ids, 0, self::PER_PAGE ) as $id ) {
				$sub = WCW_DB::get_submission( $id );
				// Rows that can't be sent (unfinished, already sent, CRM not
				// set up for the route) are skipped silently rather than
				// counted as failures.
				if ( ! $sub || '' !== WCW_CRM::retry_blocker( $settings, $sub ) ) {
					continue;
				}
				$result = WCW_CRM::retry_submission( $sub );
				if ( $result['success'] ) {
					++$sent;
				} else {
					++$not_sent;
				}
			}
			self::redirect_back( $_POST, array( 'wcw_sent' => $sent, 'wcw_not_sent' => $not_sent ) );
		}

		self::redirect_back( $_POST, array() );
	}

	public function export_csv() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wcw_export_submissions_csv' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'whatomate-chat-widget' ) );
		}

		$filters     = self::current_filters();
		$submissions = WCW_DB::get_all_submissions( $filters['route'], 'failed' === $filters['crm'] );

		// The CSV's answer columns are the union of every answer key
		// present across the exported rows, since different routes
		// collect different fields — a Sales row and a Careers row won't
		// share the same shape, and the export needs to accommodate both.
		$all_keys     = array();
		$decoded_rows = array();
		foreach ( $submissions as $sub ) {
			$answers        = self::decode_answers( $sub->answers );
			$decoded_rows[] = $answers;
			$all_keys       = array_unique( array_merge( $all_keys, array_keys( $answers ) ) );
		}

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=chatneo-submissions-' . gmdate( 'Y-m-d' ) . '.csv' );

		$output = fopen( 'php://output', 'w' );
		fputcsv( $output, array_merge( array( 'Route', 'Name' ), $all_keys, array( 'Ending', 'CRM Synced', 'CRM Error', 'Message Sent', 'Page URL', 'Date (UTC)' ) ) );

		foreach ( $submissions as $i => $sub ) {
			$row = array( $sub->route_label, $sub->name );
			foreach ( $all_keys as $key ) {
				$row[] = isset( $decoded_rows[ $i ][ $key ] ) ? $decoded_rows[ $i ][ $key ] : '';
			}
			$row[] = $sub->final_action_type;
			$row[] = ! empty( $sub->crm_synced ) ? 'Yes' : 'No';
			$row[] = $sub->crm_sync_error;
			$row[] = $sub->outcome_message;
			$row[] = $sub->page_url;
			$row[] = $sub->created_at;
			fputcsv( $output, $row );
		}

		fclose( $output );
		exit;
	}
}
