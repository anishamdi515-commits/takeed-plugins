<?php
/**
 * Admin: Tools > Takeed Link Checker, actions, dashboard widget.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * The screens. Every action checks a nonce and a capability; edits also check that the user may edit each post.
 */
final class TAKELC_Admin {

	const SLUG = 'takeed-link-checker';
	const PER  = 25;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_takelc_link', array( __CLASS__, 'handle_link' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TAKELC_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Capability needed for everything here.
	 *
	 * @return string
	 */
	public static function cap() {
		return (string) apply_filters( 'takelc_capability', 'manage_options' );
	}

	/**
	 * Tools menu entry.
	 */
	public static function menu() {
		add_management_page( __( 'Takeed Link Checker', 'takeed-link-checker' ), __( 'Takeed Link Checker', 'takeed-link-checker' ), self::cap(), self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Settings API.
	 */
	public static function register_settings() {
		register_setting(
			'takelc_settings_group',
			TAKELC_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'TAKELC_Settings', 'sanitize' ),
				'default'           => TAKELC_Settings::defaults(),
			)
		);
	}

	/**
	 * Link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Broken links', 'takeed-link-checker' ) . '</a>' );
		return $links;
	}

	/**
	 * Dashboard widget with the counts.
	 */
	public static function dashboard() {
		if ( current_user_can( self::cap() ) ) {
			wp_add_dashboard_widget( 'takelc_dashboard', __( 'Takeed Link Checker', 'takeed-link-checker' ), array( __CLASS__, 'dashboard_widget' ) );
		}
	}

	/**
	 * Widget content.
	 */
	public static function dashboard_widget() {
		$c    = TAKELC_DB::counts();
		$base = admin_url( 'tools.php?page=' . self::SLUG );
		echo '<ul>';
		foreach ( array(
			'broken'   => __( 'Broken', 'takeed-link-checker' ),
			'redirect' => __( 'Redirects', 'takeed-link-checker' ),
			'blocked'  => __( 'Blocked by site', 'takeed-link-checker' ),
		) as $key => $label ) {
			$tab = 'redirect' === $key ? 'redirects' : $key;
			echo '<li><a href="' . esc_url( add_query_arg( 'tab', $tab, $base ) ) . '">' . esc_html( $label ) . '</a>: <strong>' . esc_html( (string) $c[ $key ] ) . '</strong></li>';
		}
		echo '</ul><p>';
		/* translators: %d: number of links known. */
		echo esc_html( sprintf( __( 'Links known: %d', 'takeed-link-checker' ), $c['all'] ) );
		echo '</p>';
	}

	/**
	 * Guard for admin-post actions.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'takeed-link-checker' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirects back with a message.
	 *
	 * @param string $tab Tab.
	 * @param string $msg Message key.
	 * @param int    $num Number.
	 * @param string $err Extra text (already safe, short).
	 */
	private static function back( $tab, $msg, $num = 0, $err = '' ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => self::SLUG,
					'tab'      => $tab,
					'takelc_m' => $msg,
					'takelc_n' => (int) $num,
					'takelc_e' => $err,
				),
				admin_url( 'tools.php' )
			)
		);
		if ( apply_filters( 'takelc_exit_after_redirect', true ) ) {
			exit;
		}
	}

	/**
	 * Row actions: recheck, ignore, unignore, edit, unlink.
	 */
	public static function handle_link() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The id is read first to build the nonce action, then verified in guard().
		$id        = isset( $_POST['takelc_id'] ) ? absint( $_POST['takelc_id'] ) : 0;
		$op        = isset( $_POST['takelc_do'] ) ? sanitize_key( wp_unslash( $_POST['takelc_do'] ) ) : '';
		$tab       = isset( $_POST['takelc_tab'] ) ? sanitize_key( wp_unslash( $_POST['takelc_tab'] ) ) : 'broken';
		$new_value = isset( $_POST['takelc_new'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['takelc_new'] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		self::guard( 'takelc_link_' . $id );
		$link = TAKELC_DB::get( $id );
		if ( ! $link ) {
			self::back( $tab, 'missing' );
			return;
		}
		switch ( $op ) {
			case 'recheck':
				TAKELC_Runner::check_now( $id );
				self::back( $tab, 'rechecked' );
				return;
			case 'ignore':
				TAKELC_DB::update_link( $id, array( 'ignored' => 1 ) );
				self::back( $tab, 'ignored' );
				return;
			case 'unignore':
				TAKELC_DB::update_link(
					$id,
					array(
						'ignored'    => 0,
						'next_check' => TAKELC_Clock::now(),
					)
				);
				self::back( $tab, 'unignored' );
				return;
			case 'edit':
			case 'unlink':
				$result = self::change_everywhere( $link, $op, $new_value );
				if ( is_wp_error( $result ) ) {
					self::back( $tab, 'invalid', 0, $result->get_error_code() );
					return;
				}
				self::back( $tab, ( 'unlink' === $op ? 'unlinked' : 'edited' ) . ( $result['open'] ? '_open' : '' ), $result['done'], (string) $result['failed'] );
				return;
		}
		self::back( $tab, 'missing' );
	}

	/**
	 * Applies an edit or an unlink to every place that uses a link.
	 *
	 * @param array  $link Link row.
	 * @param string $op   edit | unlink.
	 * @param string $new_value  New address (edit).
	 * @return array|WP_Error array( done, failed, open ), open = failed because an Elementor page has unpublished changes.
	 */
	public static function change_everywhere( array $link, $op, $new_value ) {
		$home = home_url();
		$old  = $link['url'];
		$to   = '';
		if ( 'edit' === $op ) {
			$norm = TAKELC_Url::normalize( $new_value, $home );
			if ( null === $norm ) {
				return new WP_Error( 'bad_url' );
			}
			$to = ( 0 === strpos( $new_value, '/' ) && 0 !== strpos( $new_value, '//' ) ) ? esc_url_raw( $new_value ) : esc_url_raw( $new_value, array( 'http', 'https' ) );
			if ( '' === $to ) {
				return new WP_Error( 'bad_url' );
			}
		}
		$done   = 0;
		$failed = 0;
		$open   = 0;
		$seen   = array();
		foreach ( TAKELC_DB::instances_of( $link['id'], 500 ) as $inst ) {
			$key = $inst['source_type'] . ':' . $inst['source_id'] . ':' . $inst['source_ref'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$ok           = self::change_instance( $inst, $op, $old, $to, $home );
			if ( true === $ok ) {
				++$done;
			} elseif ( null !== $ok ) {
				++$failed;
				$open += 'open' === $ok ? 1 : 0;
			}
		}
		// The old address is no longer used where it was changed.
		TAKELC_DB::cleanup_orphans();
		return array(
			'done'   => $done,
			'failed' => $failed,
			'open'   => $open,
		);
	}

	/**
	 * Applies the change to one place.
	 *
	 * @param array  $inst Instance row.
	 * @param string $op   edit | unlink.
	 * @param string $old  Old address.
	 * @param string $to   New address.
	 * @param string $home Site URL.
	 * @return bool|string|null True changed, false failed or not allowed, 'open' refused because of unpublished changes, null nothing to do.
	 */
	private static function change_instance( array $inst, $op, $old, $to, $home ) {
		$apply = static function ( $content ) use ( $op, $old, $to, $home ) {
			return 'edit' === $op ? TAKELC_Editor::replace_url( $content, $old, $to, $home ) : TAKELC_Editor::unlink_url( $content, $old, $home );
		};
		if ( 'post' === $inst['source_type'] ) {
			$post = get_post( (int) $inst['source_id'] );
			if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
				return false;
			}
			if ( TAKELC_Elementor::is_built( $post->ID ) ) {
				$r = TAKELC_Elementor::change( $post->ID, $op, $old, $to, $home );
				if ( is_wp_error( $r ) ) {
					return 'takelc_draft' === $r->get_error_code() ? 'open' : false;
				}
				if ( 0 === $r ) {
					TAKELC_Scanner::index_post( $post->ID ); // The visible page does not use it (any more).
					return null;
				}
				return true;
			}
			$r = $apply( $post->post_content );
			if ( is_wp_error( $r ) ) {
				return false;
			}
			if ( 0 === $r['count'] ) {
				return null;
			}
			$saved = wp_update_post(
				wp_slash(
					array(
						'ID'           => $post->ID,
						'post_content' => $r['content'],
					)
				),
				true
			);
			return ! is_wp_error( $saved );
		}
		if ( 'menu' === $inst['source_type'] ) {
			if ( 'edit' !== $op || ! current_user_can( 'edit_theme_options' ) ) {
				return false;
			}
			update_post_meta( (int) $inst['source_id'], '_menu_item_url', $to );
			TAKELC_Scanner::index_menu_item( (int) $inst['source_id'] );
			return true;
		}
		if ( 'widget' === $inst['source_type'] ) {
			if ( ! current_user_can( 'edit_theme_options' ) ) {
				return false;
			}
			list( $option, $key ) = array_pad( explode( ':', $inst['source_ref'], 2 ), 2, '' );
			$field                = isset( TAKELC_Scanner::WIDGET_OPTIONS[ $option ] ) ? TAKELC_Scanner::WIDGET_OPTIONS[ $option ] : '';
			$widgets              = '' !== $field ? get_option( $option, array() ) : array();
			if ( ! is_array( $widgets ) || ! isset( $widgets[ $key ][ $field ] ) ) {
				return false;
			}
			$r = $apply( (string) $widgets[ $key ][ $field ] );
			if ( is_wp_error( $r ) ) {
				return false;
			}
			if ( 0 === $r['count'] ) {
				return null;
			}
			$widgets[ $key ][ $field ] = $r['content'];
			update_option( $option, $widgets ); // The update hook re-indexes the widgets.
			return true;
		}
		return false;
	}

	/**
	 * Notice texts by key.
	 *
	 * @param string $key Key.
	 * @param int    $num Number.
	 * @param string $err Extra.
	 * @return array array( class, text ) or empty.
	 */
	public static function message( $key, $num, $err ) {
		switch ( $key ) {
			case 'rechecked':
				return array( 'success', __( 'Link checked again.', 'takeed-link-checker' ) );
			case 'ignored':
				return array( 'success', __( 'Marked as not broken. It will not be reported again.', 'takeed-link-checker' ) );
			case 'unignored':
				return array( 'success', __( 'The link will be checked again.', 'takeed-link-checker' ) );
			case 'edited':
			case 'unlinked':
			case 'edited_open':
			case 'unlinked_open':
				/* translators: 1: number of places changed, 2: number of places that could not be changed. */
				$text = sprintf( _n( 'Changed in %1$d place. %2$d could not be changed.', 'Changed in %1$d places. %2$d could not be changed.', $num, 'takeed-link-checker' ), $num, (int) $err );
				if ( '_open' === substr( $key, -5 ) ) {
					$text .= ' ' . __( 'An Elementor page has unpublished changes or is open in another editor. Publish or discard those changes, then try again.', 'takeed-link-checker' );
				}
				return array( (int) $err > 0 ? 'warning' : 'success', $text );
			case 'invalid':
				return array( 'error', __( 'Enter a valid address that starts with http://, https:// or /.', 'takeed-link-checker' ) );
			case 'missing':
				return array( 'error', __( 'That link no longer exists.', 'takeed-link-checker' ) );
		}
		return array();
	}

	/**
	 * Status label.
	 *
	 * @param array $row Link row.
	 * @return string
	 */
	private static function status_label( array $row ) {
		if ( (int) $row['ignored'] ) {
			return __( 'Ignored', 'takeed-link-checker' );
		}
		switch ( $row['status'] ) {
			case 'broken':
				return __( 'Broken', 'takeed-link-checker' );
			case 'redirect':
				return __( 'Redirect', 'takeed-link-checker' );
			case 'blocked':
				return __( 'Blocked by site', 'takeed-link-checker' );
			case 'failing':
				return __( 'Failing (not yet confirmed)', 'takeed-link-checker' );
			case 'ok':
				return __( 'OK', 'takeed-link-checker' );
		}
		return __( 'Waiting for first check', 'takeed-link-checker' );
	}

	/**
	 * Link to edit the place that holds a link.
	 *
	 * @param array $inst Instance row.
	 * @return string HTML (escaped).
	 */
	private static function source_html( array $inst ) {
		$label = esc_html( TAKELC_Mailer::source_label( $inst ) );
		if ( 'post' === $inst['source_type'] && current_user_can( 'edit_post', (int) $inst['source_id'] ) ) {
			$edit = TAKELC_Elementor::is_built( (int) $inst['source_id'] ) ? admin_url( 'post.php?post=' . (int) $inst['source_id'] . '&action=elementor' ) : (string) get_edit_post_link( (int) $inst['source_id'] );
			return '<a href="' . esc_url( $edit ) . '">' . $label . '</a>';
		}
		if ( 'menu' === $inst['source_type'] ) {
			return '<a href="' . esc_url( admin_url( 'nav-menus.php' ) ) . '">' . $label . '</a>';
		}
		if ( 'widget' === $inst['source_type'] ) {
			return '<a href="' . esc_url( admin_url( 'widgets.php' ) ) . '">' . $label . '</a>';
		}
		return $label;
	}

	/**
	 * One small form button.
	 *
	 * @param array  $row    Link row.
	 * @param string $op     Action.
	 * @param string $label  Button label.
	 * @param string $tab    Current tab.
	 * @param string $extra  Extra classes.
	 */
	private static function button( array $row, $op, $label, $tab, $extra = '' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
			<input type="hidden" name="action" value="takelc_link" />
			<input type="hidden" name="takelc_id" value="<?php echo esc_attr( (string) $row['id'] ); ?>" />
			<input type="hidden" name="takelc_do" value="<?php echo esc_attr( $op ); ?>" />
			<input type="hidden" name="takelc_tab" value="<?php echo esc_attr( $tab ); ?>" />
			<?php wp_nonce_field( 'takelc_link_' . $row['id'] ); ?>
			<button type="submit" class="button button-small <?php echo esc_attr( $extra ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * The screen.
	 */
	public static function render() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'takeed-link-checker' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only: a tab, a page number, a fixed message key.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'broken';
		$tab  = in_array( $tab, array( 'broken', 'redirects', 'blocked', 'all', 'settings' ), true ) ? $tab : 'broken';
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$msg  = isset( $_GET['takelc_m'] ) ? self::message( sanitize_key( wp_unslash( $_GET['takelc_m'] ) ), isset( $_GET['takelc_n'] ) ? absint( $_GET['takelc_n'] ) : 0, isset( $_GET['takelc_e'] ) ? sanitize_text_field( wp_unslash( $_GET['takelc_e'] ) ) : '' ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$counts = TAKELC_DB::counts();
		$base   = admin_url( 'tools.php?page=' . self::SLUG );
		$tabs   = array(
			'broken'    => array( __( 'Broken', 'takeed-link-checker' ), $counts['broken'] ),
			'redirects' => array( __( 'Redirects', 'takeed-link-checker' ), $counts['redirect'] ),
			'blocked'   => array( __( 'Blocked by site', 'takeed-link-checker' ), $counts['blocked'] ),
			'all'       => array( __( 'All', 'takeed-link-checker' ), $counts['all'] ),
			'settings'  => array( __( 'Settings', 'takeed-link-checker' ), null ),
		);
		?>
		<div class="wrap takelc-wrap">
			<h1><?php esc_html_e( 'Takeed Link Checker', 'takeed-link-checker' ); ?></h1>
			<?php if ( $msg ) : ?>
				<div class="notice notice-<?php echo esc_attr( $msg[0] ); ?> is-dismissible"><p><?php echo esc_html( $msg[1] ); ?></p></div>
			<?php endif; ?>
			<h2 class="nav-tab-wrapper">
				<?php foreach ( $tabs as $key => $t ) : ?>
					<a class="nav-tab <?php echo $tab === $key ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'tab', $key, $base ) ); ?>"><?php echo esc_html( $t[0] ); ?><?php echo null !== $t[1] ? ' (' . esc_html( (string) $t[1] ) . ')' : ''; ?></a>
				<?php endforeach; ?>
			</h2>
			<?php
			if ( 'settings' === $tab ) {
				self::render_settings();
			} else {
				self::render_status( $counts );
				self::render_list( $tab, $page, $counts, $base );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Status line: what the plugin is doing.
	 *
	 * @param array $counts Counts.
	 */
	private static function render_status( array $counts ) {
		$state = TAKELC_Scanner::state();
		$due   = TAKELC_DB::count_due( TAKELC_Clock::now() );
		$next  = wp_next_scheduled( TAKELC_Scheduler::HOOK );
		echo '<p class="description">';
		/* translators: 1: links known, 2: links waiting for a check. */
		echo esc_html( sprintf( __( 'Links known: %1$d. Waiting for a check: %2$d.', 'takeed-link-checker' ), $counts['all'], $due ) );
		if ( 'idle' !== $state['phase'] ) {
			echo ' ' . esc_html__( 'Looking for links in your content…', 'takeed-link-checker' );
		}
		if ( $next ) {
			/* translators: %s: time until the next batch. */
			echo ' ' . esc_html( sprintf( __( 'Next batch in about %s.', 'takeed-link-checker' ), human_time_diff( time(), $next ) ) );
		}
		echo '</p>';
	}

	/**
	 * The table of links.
	 *
	 * @param string $tab    Tab.
	 * @param int    $page   Page.
	 * @param array  $counts Counts.
	 * @param string $base   Base URL.
	 */
	private static function render_list( $tab, $page, array $counts, $base ) {
		$rows  = TAKELC_DB::page( $tab, $page, self::PER );
		$total = 'broken' === $tab ? $counts['broken'] : ( 'redirects' === $tab ? $counts['redirect'] : ( 'blocked' === $tab ? $counts['blocked'] : $counts['all'] ) );
		if ( 'blocked' === $tab ) {
			echo '<p>' . esc_html__( 'These sites refuse automated visitors (a robot check, a login wall or a rate limit). The link may work for people: open it in your browser to be sure. It is never reported as broken.', 'takeed-link-checker' ) . '</p>';
		}
		if ( 'broken' === $tab ) {
			echo '<p class="description">' . esc_html__( 'A link is reported as broken only after it failed on three different days.', 'takeed-link-checker' ) . '</p>';
		}
		?>
		<div style="overflow-x:auto"><table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Link', 'takeed-link-checker' ); ?></th>
				<th><?php esc_html_e( 'Status', 'takeed-link-checker' ); ?></th>
				<th><?php esc_html_e( 'Found in', 'takeed-link-checker' ); ?></th>
				<th><?php esc_html_e( 'Last check', 'takeed-link-checker' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'takeed-link-checker' ); ?></th>
			</tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="5">
				<?php
				if ( 0 === (int) $counts['all'] ) {
					esc_html_e( 'No links found yet. The first scan runs in the background, a few minutes after activation, and checks a small batch at a time. Come back later: this list fills in by itself.', 'takeed-link-checker' );
				} elseif ( 'broken' === $tab ) {
					esc_html_e( 'No broken links so far. Links are rechecked every few days, and only a link that failed on three different days is listed here.', 'takeed-link-checker' );
				} else {
					esc_html_e( 'Nothing here.', 'takeed-link-checker' );
				}
				?>
				</td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $row ) : ?>
				<?php
				$insts = TAKELC_DB::instances_of( $row['id'], 50 );
				$first = $insts ? $insts[0] : null;
				?>
				<tr>
					<td dir="ltr" style="word-break:break-all">
						<a href="<?php echo esc_url( $row['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $row['url'] ); ?></a>
						<?php if ( ! empty( $row['final_url'] ) ) : ?>
							<br /><small>&rarr; <?php echo esc_html( $row['final_url'] ); ?></small>
						<?php endif; ?>
					</td>
					<td>
						<strong><?php echo esc_html( self::status_label( $row ) ); ?></strong>
						<?php if ( (int) $row['http_code'] > 0 ) : ?>
							<br /><small>HTTP <?php echo esc_html( (string) $row['http_code'] ); ?></small>
						<?php elseif ( '' !== $row['reason'] ) : ?>
							<br /><small><?php echo esc_html( $row['reason'] ); ?></small>
						<?php endif; ?>
						<?php if ( (int) $row['fail_days'] > 0 && 'broken' !== $row['status'] ) : ?>
							<br /><small>
							<?php
							/* translators: 1: days with a failed check, 2: days needed. */
							echo esc_html( sprintf( __( 'Failed on %1$d of %2$d days', 'takeed-link-checker' ), (int) $row['fail_days'], TAKELC_Verdict::FAIL_DAYS ) );
							?>
							</small>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( $first ) : ?>
							<?php echo wp_kses_post( self::source_html( $first ) ); ?>
							<?php if ( '' !== $first['anchor'] ) : ?>
								<br /><small>&ldquo;<?php echo esc_html( $first['anchor'] ); ?>&rdquo;</small>
							<?php endif; ?>
							<?php if ( count( $insts ) > 1 ) : ?>
								<br /><small>
								<?php
								/* translators: %d: number of other places. */
								echo esc_html( sprintf( _n( '+%d more place', '+%d more places', count( $insts ) - 1, 'takeed-link-checker' ), count( $insts ) - 1 ) );
								?>
								</small>
							<?php endif; ?>
						<?php endif; ?>
					</td>
					<td>
						<?php
						if ( ! empty( $row['last_checked'] ) ) {
							/* translators: %s: time since the last check. */
							echo esc_html( sprintf( __( '%s ago', 'takeed-link-checker' ), human_time_diff( (int) strtotime( $row['last_checked'] . ' UTC' ), time() ) ) );
						} else {
							echo '&ndash;';
						}
						?>
					</td>
					<td>
						<?php
						self::button( $row, 'recheck', __( 'Recheck', 'takeed-link-checker' ), $tab );
						if ( (int) $row['ignored'] ) {
							self::button( $row, 'unignore', __( 'Stop ignoring', 'takeed-link-checker' ), $tab );
						} else {
							self::button( $row, 'ignore', __( 'Mark as not broken', 'takeed-link-checker' ), $tab );
						}
						self::button( $row, 'unlink', __( 'Unlink', 'takeed-link-checker' ), $tab );
						?>
						<details>
							<summary><?php esc_html_e( 'Edit URL', 'takeed-link-checker' ); ?></summary>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="takelc_link" />
								<input type="hidden" name="takelc_id" value="<?php echo esc_attr( (string) $row['id'] ); ?>" />
								<input type="hidden" name="takelc_do" value="edit" />
								<input type="hidden" name="takelc_tab" value="<?php echo esc_attr( $tab ); ?>" />
								<?php wp_nonce_field( 'takelc_link_' . $row['id'] ); ?>
								<input type="url" name="takelc_new" dir="ltr" class="regular-text" value="<?php echo esc_attr( ! empty( $row['final_url'] ) ? $row['final_url'] : $row['url'] ); ?>" />
								<button type="submit" class="button button-primary button-small"><?php esc_html_e( 'Change everywhere', 'takeed-link-checker' ); ?></button>
							</form>
						</details>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table></div>
		<?php
		$pages = (int) ceil( $total / self::PER );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', add_query_arg( 'tab', $tab, $base ) ),
						'format'  => '',
						'current' => $page,
						'total'   => $pages,
					)
				)
			) . '</div></div>';
		}
	}

	/**
	 * Settings tab.
	 */
	private static function render_settings() {
		$s = TAKELC_Settings::all();
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'takelc_settings_group' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Content to scan', 'takeed-link-checker' ); ?></th>
					<td>
						<fieldset>
						<?php foreach ( TAKELC_Settings::available_post_types() as $type ) : ?>
							<?php $obj = get_post_type_object( $type ); ?>
							<label><input type="checkbox" name="takelc_settings[post_types][]" value="<?php echo esc_attr( $type ); ?>" <?php checked( in_array( $type, (array) $s['post_types'], true ) ); ?> /> <?php echo esc_html( $obj ? $obj->labels->name : $type ); ?></label><br />
						<?php endforeach; ?>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Menus (custom links) and text, HTML and block widgets are always scanned.', 'takeed-link-checker' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="takelc_skip"><?php esc_html_e( 'Do not check these addresses', 'takeed-link-checker' ); ?></label></th>
					<td>
						<textarea id="takelc_skip" name="takelc_settings[skip]" rows="5" cols="50" dir="ltr" class="large-text code"><?php echo esc_textarea( $s['skip'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One pattern per line. Use * for "anything", for example https://example.com/private/*. A pattern without * matches any address that contains it.', 'takeed-link-checker' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="takelc_frequency"><?php esc_html_e( 'Check every (days)', 'takeed-link-checker' ); ?></label></th>
					<td>
						<input type="number" min="1" max="90" id="takelc_frequency" name="takelc_settings[frequency]" value="<?php echo esc_attr( (string) $s['frequency'] ); ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'How often a working link is checked again. A failing link is checked again every day until it is confirmed or fixed.', 'takeed-link-checker' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Weekly e-mail', 'takeed-link-checker' ); ?></th>
					<td>
						<label><input type="checkbox" name="takelc_settings[email]" value="1" <?php checked( (int) $s['email'], 1 ); ?> /> <?php esc_html_e( 'E-mail the administrator once a week, only when there are broken links', 'takeed-link-checker' ); ?></label>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}
}
