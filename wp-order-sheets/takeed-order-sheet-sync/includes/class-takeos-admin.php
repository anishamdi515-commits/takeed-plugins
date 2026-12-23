<?php
/**
 * Settings screen: WooCommerce > Order Sheet Sync.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * One page with four tabs: Setup, Columns, Log, Backfill.
 */
final class Takeos_Admin {

	const PAGE = 'takeos-sync';
	const CAP  = 'manage_woocommerce';

	/**
	 * Form actions handled through admin-post.php.
	 */
	const ACTIONS = array( 'save_setup', 'new_secret', 'send_test', 'test_connection', 'save_columns', 'resend', 'resend_all', 'backfill_start', 'backfill_cancel', 'backfill_resume' );

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_takeos_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
		add_action( 'wp_ajax_takeos_backfill_status', array( __CLASS__, 'ajax_backfill_status' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TAKEOS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu entry under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Order Sheet Sync', 'takeed-order-sheet-sync' ), __( 'Order Sheet Sync', 'takeed-order-sheet-sync' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * "Settings" link in the plugins list.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'takeed-order-sheet-sync' ) . '</a>' );
		return $links;
	}

	/**
	 * Address of a tab.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args More query arguments.
	 * @return string
	 */
	public static function url( $tab = 'setup', array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::PAGE,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Script and style, only on the plugin page.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'takeos-admin', plugins_url( 'assets/css/admin.css', TAKEOS_FILE ), array(), TAKEOS_VERSION );
		wp_enqueue_script( 'takeos-admin', plugins_url( 'assets/js/admin.js', TAKEOS_FILE ), array(), TAKEOS_VERSION, true );
		wp_localize_script(
			'takeos-admin',
			'takeosAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'takeos_backfill_status' ),
				'copied'  => __( 'Copied', 'takeed-order-sheet-sync' ),
				'copy'    => __( 'Copy', 'takeed-order-sheet-sync' ),
				'up'      => __( 'Move up', 'takeed-order-sheet-sync' ),
				'down'    => __( 'Move down', 'takeed-order-sheet-sync' ),
			)
		);
	}

	/**
	 * The Apps Script with the shop's secret on its first line.
	 *
	 * @return string
	 */
	public static function script_code() {
		$file = dirname( __DIR__ ) . '/assets/apps-script/Code.gs.txt';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file shipped with the plugin, not a URL.
		$code = is_readable( $file ) ? (string) file_get_contents( $file ) : '';
		return str_replace( 'PASTE-YOUR-SECRET-HERE', (string) Takeos_Settings::get( 'secret' ), $code );
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'takeed-order-sheet-sync' ) );
		}
		$tabs = array(
			'setup'    => __( 'Setup', 'takeed-order-sheet-sync' ),
			'columns'  => __( 'Columns', 'takeed-order-sheet-sync' ),
			'log'      => __( 'Log', 'takeed-order-sheet-sync' ),
			'backfill' => __( 'Send past orders', 'takeed-order-sheet-sync' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects the tab to display.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'setup';
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'setup';
		}
		echo '<div class="wrap takeos-wrap"><h1>' . esc_html__( 'Order Sheet Sync', 'takeed-order-sheet-sync' ) . '</h1>';
		self::notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( $key ) ), $key === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		call_user_func( array( __CLASS__, 'tab_' . $tab ) );
		echo '</div>';
	}

	/**
	 * Result of the last form, from the redirect.
	 */
	private static function notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only: a message key and a text set by our own redirect.
		if ( empty( $_GET['takeos_msg'] ) ) {
			return;
		}
		$key    = sanitize_key( wp_unslash( $_GET['takeos_msg'] ) );
		$detail = isset( $_GET['takeos_detail'] ) ? sanitize_text_field( wp_unslash( $_GET['takeos_detail'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$messages = array(
			'saved'          => array( 'success', __( 'Settings saved.', 'takeed-order-sheet-sync' ) ),
			'bad_url'        => array( 'error', __( 'This is not a Google Apps Script web app address. It must start with https://script.google.com/ and end with /exec.', 'takeed-order-sheet-sync' ) ),
			'secret'         => array( 'warning', __( 'New secret created. Paste the new script (or the new first line) into Apps Script and deploy a new version, or every send will be refused.', 'takeed-order-sheet-sync' ) ),
			'conn_ok'        => array( 'success', __( 'Connection works: the script answered, the secret and the web app address are right. Nothing was written to your sheet.', 'takeed-order-sheet-sync' ) ),
			'conn_fail'      => array( 'error', __( 'The connection test failed.', 'takeed-order-sheet-sync' ) ),
			'test_ok'        => array( 'success', __( 'Test row written. Open your sheet: a row with ID TEST is there. You can delete it.', 'takeed-order-sheet-sync' ) ),
			'test_fail'      => array( 'error', __( 'The test row was not written.', 'takeed-order-sheet-sync' ) ),
			'resent'         => array( 'success', __( 'The event is queued again.', 'takeed-order-sheet-sync' ) ),
			'resent_all'     => array( 'success', __( 'Failed events are queued again.', 'takeed-order-sheet-sync' ) ),
			'backfill'       => array( 'success', __( 'Past orders are being queued in the background.', 'takeed-order-sheet-sync' ) ),
			'backfill_error' => array( 'error', __( 'The backfill did not start.', 'takeed-order-sheet-sync' ) ),
			'cancelled'      => array( 'success', __( 'Backfill stopped. You can resume it.', 'takeed-order-sheet-sync' ) ),
			'resumed'        => array( 'success', __( 'Backfill resumed.', 'takeed-order-sheet-sync' ) ),
		);
		if ( ! isset( $messages[ $key ] ) ) {
			return;
		}
		printf( '<div class="notice notice-%1$s is-dismissible takeos-notice"><p>%2$s', esc_attr( $messages[ $key ][0] ), esc_html( $messages[ $key ][1] ) );
		if ( '' !== $detail ) {
			echo ' <span class="takeos-detail">' . esc_html( $detail ) . '</span>';
		}
		echo '</p></div>';
	}

	/**
	 * Health: last success, waiting rows, failed rows.
	 */
	private static function health() {
		$counts  = Takeos_Queue::counts();
		$success = (int) get_option( Takeos_Dispatcher::LAST_SUCCESS, 0 );
		$error   = get_option( Takeos_Dispatcher::LAST_ERROR, array() );
		$next    = Takeos_Scheduler::next_run();
		$waiting = $counts[ Takeos_Queue::PENDING ] + $counts[ Takeos_Queue::SENDING ];
		echo '<div class="takeos-health"><h2>' . esc_html__( 'Health', 'takeed-order-sheet-sync' ) . '</h2><dl>';
		echo '<dt>' . esc_html__( 'Last row written', 'takeed-order-sheet-sync' ) . '</dt><dd class="takeos-last-success">' . esc_html( $success ? self::ago( $success ) : __( 'never', 'takeed-order-sheet-sync' ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Waiting to be sent', 'takeed-order-sheet-sync' ) . '</dt><dd class="takeos-queue-size">' . esc_html( number_format_i18n( $waiting ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Failed', 'takeed-order-sheet-sync' ) . '</dt><dd class="takeos-failed-count">' . esc_html( number_format_i18n( $counts[ Takeos_Queue::FAILED ] ) );
		if ( $counts[ Takeos_Queue::FAILED ] ) {
			echo ' <a href="' . esc_url( self::url( 'log', array( 'status' => 'failed' ) ) ) . '">' . esc_html__( 'See and resend', 'takeed-order-sheet-sync' ) . '</a>';
		}
		echo '</dd>';
		if ( $waiting && $next ) {
			echo '<dt>' . esc_html__( 'Next send', 'takeed-order-sheet-sync' ) . '</dt><dd>' . esc_html( self::when( $next ) ) . '</dd>';
		}
		if ( is_array( $error ) && ! empty( $error['message'] ) && (int) $error['time'] > $success ) {
			echo '<dt>' . esc_html__( 'Last error', 'takeed-order-sheet-sync' ) . '</dt><dd class="takeos-last-error">' . esc_html( $error['message'] ) . ' <span class="description">(' . esc_html( self::ago( (int) $error['time'] ) ) . ')</span></dd>';
		}
		echo '</dl></div>';
	}

	/**
	 * Setup tab.
	 */
	private static function tab_setup() {
		$s = Takeos_Settings::all();
		self::health();
		echo '<ol class="takeos-steps">';

		echo '<li><h2>' . esc_html__( 'Paste the script into your sheet', 'takeed-order-sheet-sync' ) . '</h2>';
		echo '<p>' . esc_html__( 'Open your Google Sheet, then Extensions > Apps Script. Delete the code that is there and paste this code. Its first line already holds your secret. Save.', 'takeed-order-sheet-sync' ) . '</p>';
		echo '<textarea id="takeos-code" class="takeos-code large-text code" rows="12" readonly dir="ltr">' . esc_textarea( self::script_code() ) . '</textarea>';
		echo '<p><button type="button" class="button button-secondary takeos-copy" data-target="takeos-code">' . esc_html__( 'Copy', 'takeed-order-sheet-sync' ) . '</button></p></li>';

		echo '<li><h2>' . esc_html__( 'Deploy it as a web app', 'takeed-order-sheet-sync' ) . '</h2>';
		echo '<p>' . esc_html__( 'In Apps Script: Deploy > New deployment > Select type: Web app. Execute as: Me. Who has access: Anyone. Click Deploy and allow access with your Google account.', 'takeed-order-sheet-sync' ) . '</p>';
		echo '<p class="description">' . esc_html__( '"Anyone" only lets this shop reach the script: every request must carry the signature made with your secret, and the script refuses the others.', 'takeed-order-sheet-sync' ) . '</p></li>';

		echo '<li><h2>' . esc_html__( 'Paste the web app address here', 'takeed-order-sheet-sync' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'takeos_save_setup' );
		echo '<input type="hidden" name="action" value="takeos_save_setup" />';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="takeos-endpoint">' . esc_html__( 'Web app URL', 'takeed-order-sheet-sync' ) . '</label></th><td><input type="url" id="takeos-endpoint" name="takeos_endpoint" class="large-text code" dir="ltr" style="max-width:34em" value="' . esc_attr( $s['endpoint'] ) . '" placeholder="https://script.google.com/macros/s/.../exec" />';
		echo '<p class="description">' . esc_html__( 'Ends with /exec.', 'takeed-order-sheet-sync' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="takeos-sheet">' . esc_html__( 'Sheet tab', 'takeed-order-sheet-sync' ) . '</label></th><td><input type="text" id="takeos-sheet" name="takeos_sheet" class="regular-text" value="' . esc_attr( $s['sheet'] ) . '" />';
		echo '<p class="description">' . esc_html__( 'The tab that receives the orders. It is created if it does not exist.', 'takeed-order-sheet-sync' ) . '</p></td></tr>';
		echo '</table>';
		submit_button( __( 'Save', 'takeed-order-sheet-sync' ) );
		echo '</form></li></ol>';

		echo '<h2>' . esc_html__( 'Secret', 'takeed-order-sheet-sync' ) . '</h2>';
		echo '<p><input type="text" id="takeos-secret" class="regular-text code" readonly dir="ltr" value="' . esc_attr( $s['secret'] ) . '" /> <button type="button" class="button takeos-copy" data-target="takeos-secret">' . esc_html__( 'Copy', 'takeed-order-sheet-sync' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Already in the first line of the script above. Keep it private: whoever has it can write to your sheet.', 'takeed-order-sheet-sync' ) . '</p>';
		self::button_form( 'new_secret', __( 'Create a new secret', 'takeed-order-sheet-sync' ), 'button-link-delete', __( 'The current script will refuse every send until you paste the new secret. Continue?', 'takeed-order-sheet-sync' ) );

		echo '<h2>' . esc_html__( 'Test', 'takeed-order-sheet-sync' ) . '</h2>';
		if ( Takeos_Settings::is_connected() ) {
			self::button_form( 'test_connection', __( 'Test connection', 'takeed-order-sheet-sync' ), 'button-primary' );
			self::button_form( 'send_test', __( 'Send test row', 'takeed-order-sheet-sync' ), 'button-secondary' );
		} else {
			echo '<p class="description">' . esc_html__( 'Save the web app address first.', 'takeed-order-sheet-sync' ) . '</p>';
		}
	}

	/**
	 * Columns tab.
	 */
	private static function tab_columns() {
		$all      = Takeos_Columns::all();
		$selected = Takeos_Columns::selected();
		$ordered  = array_merge( $selected, array_values( array_diff( array_keys( $all ), $selected ) ) );
		echo '<p>' . esc_html__( 'Choose the columns and their order. The order ID is always column A: it is how a row is found again and updated instead of added twice.', 'takeed-order-sheet-sync' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'takeos_save_columns' );
		echo '<input type="hidden" name="action" value="takeos_save_columns" />';
		echo '<ul class="takeos-columns" id="takeos-columns">';
		foreach ( $ordered as $key ) {
			$fixed = Takeos_Columns::ID === $key;
			echo '<li class="takeos-column' . ( $fixed ? ' takeos-fixed' : '' ) . '" data-key="' . esc_attr( $key ) . '"><label>';
			if ( $fixed ) {
				echo '<input type="checkbox" checked disabled /><input type="hidden" name="takeos_columns[]" value="' . esc_attr( $key ) . '" />';
			} else {
				echo '<input type="checkbox" name="takeos_columns[]" value="' . esc_attr( $key ) . '"' . checked( in_array( $key, $selected, true ), true, false ) . ' />';
			}
			echo ' ' . esc_html( $all[ $key ] ) . '</label>';
			if ( ! $fixed ) {
				echo ' <span class="takeos-move"><button type="button" class="button-link takeos-up" aria-label="' . esc_attr__( 'Move up', 'takeed-order-sheet-sync' ) . '">&uarr;</button> <button type="button" class="button-link takeos-down" aria-label="' . esc_attr__( 'Move down', 'takeed-order-sheet-sync' ) . '">&darr;</button></span>';
			}
			echo '</li>';
		}
		echo '</ul>';
		echo '<p class="description">' . esc_html__( 'The new order applies to the rows sent from now on. Rows already in the sheet keep their layout: send past orders again to rewrite them.', 'takeed-order-sheet-sync' ) . '</p>';
		submit_button( __( 'Save columns', 'takeed-order-sheet-sync' ) );
		echo '</form>';
	}

	/**
	 * Log tab.
	 */
	private static function tab_log() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filter and page of a read-only list.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$states = array(
			''                    => __( 'All', 'takeed-order-sheet-sync' ),
			Takeos_Queue::PENDING => __( 'Waiting', 'takeed-order-sheet-sync' ),
			Takeos_Queue::FAILED  => __( 'Failed', 'takeed-order-sheet-sync' ),
			Takeos_Queue::SENT    => __( 'Written', 'takeed-order-sheet-sync' ),
			Takeos_Queue::SKIPPED => __( 'Skipped', 'takeed-order-sheet-sync' ),
		);
		if ( ! isset( $states[ $status ] ) ) {
			$status = '';
		}
		$counts = Takeos_Queue::counts();
		echo '<ul class="subsubsub">';
		$links = array();
		foreach ( $states as $key => $label ) {
			$n       = '' === $key ? array_sum( $counts ) : ( Takeos_Queue::PENDING === $key ? $counts[ Takeos_Queue::PENDING ] + $counts[ Takeos_Queue::SENDING ] : $counts[ $key ] );
			$links[] = sprintf( '<li><a href="%s"%s>%s <span class="count">(%s)</span></a>', esc_url( self::url( 'log', '' === $key ? array() : array( 'status' => $key ) ) ), $key === $status ? ' class="current"' : '', esc_html( $label ), esc_html( number_format_i18n( $n ) ) );
		}
		echo wp_kses_post( implode( ' | </li>', $links ) . '</li>' );
		echo '</ul><div class="clear"></div>';

		if ( $counts[ Takeos_Queue::FAILED ] ) {
			self::button_form( 'resend_all', __( 'Resend all failed', 'takeed-order-sheet-sync' ), 'button-primary' );
		}

		$per  = 50;
		$rows = Takeos_Queue::rows( $status, $per, ( $paged - 1 ) * $per );
		echo '<table class="widefat striped takeos-log"><thead><tr>';
		foreach ( array( __( 'Order', 'takeed-order-sheet-sync' ), __( 'Event', 'takeed-order-sheet-sync' ), __( 'State', 'takeed-order-sheet-sync' ), __( 'Tries', 'takeed-order-sheet-sync' ), __( 'Next try', 'takeed-order-sheet-sync' ), __( 'Last error', 'takeed-order-sheet-sync' ), __( 'Updated', 'takeed-order-sheet-sync' ), '' ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'Nothing here.', 'takeed-order-sheet-sync' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$order = wc_get_order( (int) $r['order_id'] );
			$link  = $order ? $order->get_edit_order_url() : '';
			echo '<tr class="takeos-row-' . esc_attr( $r['status'] ) . '" data-order="' . esc_attr( $r['order_id'] ) . '">';
			echo '<td>' . ( $link ? '<a href="' . esc_url( $link ) . '">#' . esc_html( $r['order_id'] ) . '</a>' : '#' . esc_html( $r['order_id'] ) ) . '</td>';
			echo '<td>' . esc_html( $r['event'] ) . '</td>';
			echo '<td><span class="takeos-state takeos-state-' . esc_attr( $r['status'] ) . '">' . esc_html( isset( $states[ $r['status'] ] ) ? $states[ $r['status'] ] : $r['status'] ) . '</span></td>';
			echo '<td>' . esc_html( $r['attempts'] . ' / ' . Takeos_Backoff::MAX_TRIES ) . '</td>';
			echo '<td>' . esc_html( Takeos_Queue::PENDING === $r['status'] ? self::when( (int) strtotime( $r['next_try'] . ' UTC' ) ) : '' ) . '</td>';
			echo '<td class="takeos-error">' . esc_html( $r['last_error'] ) . '</td>';
			echo '<td>' . esc_html( self::ago( (int) strtotime( $r['updated_at'] . ' UTC' ) ) ) . '</td><td>';
			if ( Takeos_Queue::FAILED === $r['status'] ) {
				self::button_form( 'resend', __( 'Resend', 'takeed-order-sheet-sync' ), 'button-small', '', array( 'id' => (int) $r['id'] ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		$total = '' === $status ? array_sum( $counts ) : $counts[ $status ];
		if ( $total > $paged * $per ) {
			echo '<p><a class="button" href="' . esc_url(
				self::url(
					'log',
					array_filter(
						array(
							'status' => $status,
							'paged'  => $paged + 1,
						)
					)
				)
			) . '">' . esc_html__( 'Older', 'takeed-order-sheet-sync' ) . '</a></p>';
		}
	}

	/**
	 * Backfill tab.
	 */
	private static function tab_backfill() {
		$state = Takeos_Backfill::state();
		echo '<p>' . esc_html__( 'Sends the orders you already have, 50 at a time, in the background. Orders already in the sheet are updated, not added twice. You can leave this page.', 'takeed-order-sheet-sync' ) . '</p>';

		if ( 'idle' !== $state['status'] ) {
			$percent = Takeos_Backfill::percent( $state );
			echo '<div class="takeos-progress" id="takeos-progress" data-status="' . esc_attr( $state['status'] ) . '">';
			echo '<progress max="100" value="' . esc_attr( $percent ) . '">' . esc_html( $percent ) . '%</progress> ';
			/* translators: 1: orders queued so far, 2: orders in the range. */
			echo '<span class="takeos-progress-text">' . esc_html( sprintf( __( '%1$s of %2$s orders queued', 'takeed-order-sheet-sync' ), number_format_i18n( (int) $state['done'] ), number_format_i18n( (int) $state['total'] ) ) ) . '</span> ';
			echo '<span class="takeos-progress-status">' . esc_html( self::backfill_label( $state['status'] ) ) . '</span></div>';
			if ( 'running' === $state['status'] ) {
				self::button_form( 'backfill_cancel', __( 'Stop', 'takeed-order-sheet-sync' ), 'button' );
			} elseif ( 'cancelled' === $state['status'] ) {
				self::button_form( 'backfill_resume', __( 'Resume', 'takeed-order-sheet-sync' ), 'button-primary' );
			}
		}

		if ( 'running' === $state['status'] ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="takeos-backfill-form">';
		wp_nonce_field( 'takeos_backfill_start' );
		echo '<input type="hidden" name="action" value="takeos_backfill_start" />';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="takeos-from">' . esc_html__( 'From', 'takeed-order-sheet-sync' ) . '</label></th><td><input type="date" id="takeos-from" name="takeos_from" value="' . esc_attr( gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ) ) . '" /></td></tr>';
		echo '<tr><th scope="row"><label for="takeos-to">' . esc_html__( 'To', 'takeed-order-sheet-sync' ) . '</label></th><td><input type="date" id="takeos-to" name="takeos_to" value="' . esc_attr( current_time( 'Y-m-d' ) ) . '" /></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Statuses', 'takeed-order-sheet-sync' ) . '</th><td><fieldset>';
		foreach ( Takeos_Backfill::statuses() as $key => $label ) {
			echo '<label class="takeos-status"><input type="checkbox" name="takeos_statuses[]" value="' . esc_attr( $key ) . '" /> ' . esc_html( $label ) . '</label> ';
		}
		echo '<p class="description">' . esc_html__( 'None checked: every status.', 'takeed-order-sheet-sync' ) . '</p></fieldset></td></tr>';
		echo '</table>';
		submit_button( __( 'Send past orders', 'takeed-order-sheet-sync' ) );
		echo '</form>';
	}

	/**
	 * A small form with one button.
	 *
	 * @param string $action  Action (without takeos_).
	 * @param string $label   Label.
	 * @param string $button_class Button class.
	 * @param string $confirm Confirmation text.
	 * @param array  $fields  Hidden fields.
	 */
	private static function button_form( $action, $label, $button_class = 'button', $confirm = '', array $fields = array() ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="takeos-inline-form"' . ( $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		wp_nonce_field( 'takeos_' . $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( 'takeos_' . $action ) . '" />';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}
		echo '<button type="submit" class="button ' . esc_attr( $button_class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Stops a form of a user who cannot manage WooCommerce.
	 */
	private static function allowed() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'takeed-order-sheet-sync' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Back to a tab with a message.
	 *
	 * @param string $tab    Tab.
	 * @param string $msg    Message key.
	 * @param string $detail Detail text.
	 */
	private static function back( $tab, $msg, $detail = '' ) {
		$args = array( 'takeos_msg' => $msg );
		if ( '' !== $detail ) {
			$args['takeos_detail'] = rawurlencode( $detail );
		}
		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}

	/**
	 * Saves the web app address and the tab name.
	 */
	public static function handle_save_setup() {
		self::allowed();
		check_admin_referer( 'takeos_save_setup' );
		$raw      = isset( $_POST['takeos_endpoint'] ) ? sanitize_text_field( wp_unslash( $_POST['takeos_endpoint'] ) ) : '';
		$endpoint = Takeos_Settings::sanitize_endpoint( $raw );
		$sheet    = Takeos_Settings::sanitize_sheet( isset( $_POST['takeos_sheet'] ) ? sanitize_text_field( wp_unslash( $_POST['takeos_sheet'] ) ) : '' );
		if ( '' !== $raw && '' === $endpoint ) {
			Takeos_Settings::update( array( 'sheet' => $sheet ) );
			self::back( 'setup', 'bad_url' );
		}
		Takeos_Settings::update(
			array(
				'endpoint' => $endpoint,
				'sheet'    => $sheet,
			)
		);
		// Rows that waited for the address go now.
		Takeos_Dispatcher::reschedule();
		self::back( 'setup', 'saved' );
	}

	/**
	 * A new secret.
	 */
	public static function handle_new_secret() {
		self::allowed();
		check_admin_referer( 'takeos_new_secret' );
		Takeos_Settings::update( array( 'secret' => Takeos_Settings::new_secret() ) );
		self::back( 'setup', 'secret' );
	}

	/**
	 * Sends the test row now.
	 */
	public static function handle_send_test() {
		self::allowed();
		check_admin_referer( 'takeos_send_test' );
		$result = Takeos_Dispatcher::send_test();
		self::back( 'setup', $result['ok'] ? 'test_ok' : 'test_fail', $result['ok'] ? '' : $result['error'] );
	}

	/**
	 * Checks the web app address and the secret without writing anything.
	 */
	public static function handle_test_connection() {
		self::allowed();
		check_admin_referer( 'takeos_test_connection' );
		$result = Takeos_Dispatcher::test_connection();
		self::back( 'setup', $result['ok'] ? 'conn_ok' : 'conn_fail', $result['ok'] ? '' : $result['error'] );
	}

	/**
	 * Saves the columns.
	 */
	public static function handle_save_columns() {
		self::allowed();
		check_admin_referer( 'takeos_save_columns' );
		$keys = isset( $_POST['takeos_columns'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['takeos_columns'] ) ) : array();
		Takeos_Settings::update( array( 'columns' => Takeos_Columns::sanitize( $keys ) ) );
		self::back( 'columns', 'saved' );
	}

	/**
	 * Resends one failed event.
	 */
	public static function handle_resend() {
		self::allowed();
		check_admin_referer( 'takeos_resend' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( $id && Takeos_Queue::resend( $id ) ) {
			Takeos_Scheduler::process_at( time() );
		}
		self::back( 'log', 'resent' );
	}

	/**
	 * Resends every failed event.
	 */
	public static function handle_resend_all() {
		self::allowed();
		check_admin_referer( 'takeos_resend_all' );
		if ( Takeos_Queue::resend_all_failed() ) {
			Takeos_Scheduler::process_at( time() );
		}
		self::back( 'log', 'resent_all' );
	}

	/**
	 * Starts a backfill.
	 */
	public static function handle_backfill_start() {
		self::allowed();
		check_admin_referer( 'takeos_backfill_start' );
		$from     = isset( $_POST['takeos_from'] ) ? sanitize_text_field( wp_unslash( $_POST['takeos_from'] ) ) : '';
		$to       = isset( $_POST['takeos_to'] ) ? sanitize_text_field( wp_unslash( $_POST['takeos_to'] ) ) : '';
		$statuses = isset( $_POST['takeos_statuses'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['takeos_statuses'] ) ) : array();
		$state    = Takeos_Backfill::start( $from, $to, $statuses );
		if ( is_wp_error( $state ) ) {
			self::back( 'backfill', 'backfill_error', $state->get_error_message() );
		}
		self::back( 'backfill', 'backfill' );
	}

	/**
	 * Stops a backfill.
	 */
	public static function handle_backfill_cancel() {
		self::allowed();
		check_admin_referer( 'takeos_backfill_cancel' );
		Takeos_Backfill::cancel();
		self::back( 'backfill', 'cancelled' );
	}

	/**
	 * Resumes a backfill.
	 */
	public static function handle_backfill_resume() {
		self::allowed();
		check_admin_referer( 'takeos_backfill_resume' );
		Takeos_Backfill::resume();
		self::back( 'backfill', 'resumed' );
	}

	/**
	 * Progress for the progress bar (admin-ajax).
	 */
	public static function ajax_backfill_status() {
		check_ajax_referer( 'takeos_backfill_status' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		$state = Takeos_Backfill::state();
		wp_send_json_success(
			array(
				'status'  => $state['status'],
				'label'   => self::backfill_label( $state['status'] ),
				'percent' => Takeos_Backfill::percent( $state ),
				/* translators: 1: orders queued so far, 2: orders in the range. */
				'text'    => sprintf( __( '%1$s of %2$s orders queued', 'takeed-order-sheet-sync' ), number_format_i18n( (int) $state['done'] ), number_format_i18n( (int) $state['total'] ) ),
			)
		);
	}

	/**
	 * Label of a backfill state.
	 *
	 * @param string $status State.
	 * @return string
	 */
	private static function backfill_label( $status ) {
		$labels = array(
			'running'   => __( 'Running', 'takeed-order-sheet-sync' ),
			'done'      => __( 'Done', 'takeed-order-sheet-sync' ),
			'cancelled' => __( 'Stopped', 'takeed-order-sheet-sync' ),
			'idle'      => '',
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	/**
	 * "5 minutes ago".
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	private static function ago( $ts ) {
		/* translators: %s: time difference, for example "5 minutes". */
		return sprintf( __( '%s ago', 'takeed-order-sheet-sync' ), human_time_diff( $ts, time() ) );
	}

	/**
	 * "in 5 minutes" or "now".
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	private static function when( $ts ) {
		if ( $ts <= time() ) {
			return __( 'now', 'takeed-order-sheet-sync' );
		}
		/* translators: %s: time difference, for example "5 minutes". */
		return sprintf( __( 'in %s', 'takeed-order-sheet-sync' ), human_time_diff( time(), $ts ) );
	}
}
