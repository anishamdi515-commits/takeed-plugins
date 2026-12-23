<?php
/**
 * Quick Confirm on the admin side: WhatsApp button in the orders list, Confirm queue page, savings card.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

use CodConfirm\Core\OrderState;

defined( 'ABSPATH' ) || exit;

/**
 * Orders list button, queue page and dashboard card.
 */
final class Quick_Admin {

	const PAGE_QUEUE      = 'codcw-queue';
	const ACTION_SEND     = 'codcw_quick_send';
	const ACTION_SKIP     = 'codcw_quick_skip';
	const ACTION_REMIND   = 'codcw_quick_remind';
	const ACTION_NO_REPLY = 'codcw_quick_no_reply';
	const FOLLOW_SHOWN    = 20;
	const QUEUE_LIMIT     = 200;
	const CAPABILITY      = 'manage_woocommerce';
	const HANDLE          = 'codcw-quick';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Quick Confirm service.
	 *
	 * @var Quick_Confirm
	 */
	private $quick;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings Settings.
	 * @param Quick_Confirm $quick    Service.
	 */
	public function __construct( Settings $settings, Quick_Confirm $quick ) {
		$this->settings = $settings;
		$this->quick    = $quick;
	}

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_' . self::ACTION_SEND, array( $this, 'handle_send' ) );
		add_action( 'admin_post_' . self::ACTION_SKIP, array( $this, 'handle_skip' ) );
		add_action( 'admin_post_' . self::ACTION_REMIND, array( $this, 'handle_remind' ) );
		add_action( 'admin_post_' . self::ACTION_NO_REPLY, array( $this, 'handle_no_reply' ) );
		add_filter( 'woocommerce_admin_order_actions', array( $this, 'order_actions' ), 20, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_dashboard_setup', array( $this, 'dashboard_widget' ) );
	}

	/**
	 * Submenu.
	 */
	public function add_page() {
		add_submenu_page( 'woocommerce', __( 'Confirm queue', 'takeed-cod-order-confirmation' ), __( 'Confirm queue', 'takeed-cod-order-confirmation' ), self::CAPABILITY, self::PAGE_QUEUE, array( $this, 'render_queue' ) );
	}

	/**
	 * Link that opens WhatsApp for one order (records the click, then redirects to wa.me).
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	public function send_url( $order_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_SEND . '&order_id=' . (int) $order_id ), self::ACTION_SEND . '_' . (int) $order_id );
	}

	/**
	 * Link that moves an order to the back of the queue.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	public function skip_url( $order_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_SKIP . '&order_id=' . (int) $order_id ), self::ACTION_SKIP . '_' . (int) $order_id );
	}

	/**
	 * Link that opens the one follow-up message for an order.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	public function remind_url( $order_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_REMIND . '&order_id=' . (int) $order_id ), self::ACTION_REMIND . '_' . (int) $order_id );
	}

	/**
	 * Link that marks a followed-up order "no reply".
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	public function no_reply_url( $order_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_NO_REPLY . '&order_id=' . (int) $order_id ), self::ACTION_NO_REPLY . '_' . (int) $order_id );
	}

	/**
	 * "WhatsApp" button in the orders list (classic and HPOS), Quick mode only.
	 *
	 * @param array     $actions Row actions.
	 * @param \WC_Order $order   Order.
	 * @return array
	 */
	public function order_actions( $actions, $order ) {
		if ( ! is_array( $actions ) || ! $order || Settings::MODE_QUICK !== $this->settings->mode() || ! Quick_Confirm::can_message( $order ) || ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			return $actions;
		}
		$actions['codcw_whatsapp'] = array(
			'url'    => $this->send_url( $order->get_id() ),
			'name'   => __( 'WhatsApp', 'takeed-cod-order-confirmation' ),
			'action' => 'codcw-whatsapp',
		);
		return $actions;
	}

	/**
	 * Small CSS and JS on the order screens and the queue page: a text button that opens in a new tab.
	 */
	public function assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen && isset( $screen->id ) ? (string) $screen->id : '';
		if ( '' !== $id && 1 !== preg_match( '/shop_order|wc-orders|dashboard|' . preg_quote( self::PAGE_QUEUE, '/' ) . '/', $id ) ) {
			return;
		}
		wp_register_style( self::HANDLE, false, array(), CODCW_VERSION );
		wp_enqueue_style( self::HANDLE );
		wp_add_inline_style( self::HANDLE, '.wc-action-button-codcw-whatsapp.codcw-whatsapp{background:#25d366!important;color:#fff!important;border-color:#1da851!important;width:auto!important;padding:0 .8em!important;text-indent:0!important}.wc-action-button-codcw-whatsapp.codcw-whatsapp::after{content:""!important}.codcw-card{background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:12px 16px;margin:12px 0;max-width:720px}.codcw-card h2{margin-top:0}.codcw-stats{display:flex;flex-wrap:wrap;gap:12px;margin:0;padding:0;list-style:none}.codcw-stats li{background:#f6f7f7;border-radius:6px;padding:8px 14px;min-width:110px}.codcw-stats strong{display:block;font-size:1.5em}.codcw-big{font-size:1.1em;padding:6px 20px!important;height:auto!important}' );
		wp_register_script( self::HANDLE, false, array(), CODCW_VERSION, true );
		wp_enqueue_script( self::HANDLE );
		wp_add_inline_script(
			self::HANDLE,
			'document.addEventListener("DOMContentLoaded",function(){document.querySelectorAll("a.codcw-whatsapp").forEach(function(a){a.target="_blank";a.rel="noopener noreferrer";});});' .
			'document.addEventListener("click",function(e){var a=e.target.closest&&e.target.closest("a.codcw-wa-open");if(a){setTimeout(function(){window.location.href=a.getAttribute("data-next");},900);}});'
		);
	}

	/**
	 * Authorize an admin-post action on one order.
	 *
	 * @param string $action Action name.
	 * @return int Order ID.
	 */
	private function authorize( $action ) {
		$id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified on the next line.
		check_admin_referer( $action . '_' . $id );
		if ( ! $id || ! current_user_can( 'edit_shop_order', $id ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'takeed-cod-order-confirmation' ), '', array( 'response' => 403 ) );
		}
		return $id;
	}

	/**
	 * Record the click and return the wa.me URL.
	 *
	 * @param int $order_id Order ID.
	 * @param int $user_id  Admin user ID.
	 * @return array{ok: bool, url: string, error: string}
	 */
	public function do_send( $order_id, $user_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! Quick_Confirm::can_message( $order ) ) {
			return array(
				'ok'    => false,
				'url'   => '',
				'error' => 'closed',
			);
		}
		$phone = $this->quick->phone( $order );
		if ( '' === $phone ) {
			$order->add_order_note( __( 'WhatsApp message not opened: the billing phone number is not valid.', 'takeed-cod-order-confirmation' ) );
			$order->update_meta_data( Order_Flow::META_QC_SKIPPED, time() );
			$order->save();
			return array(
				'ok'    => false,
				'url'   => '',
				'error' => 'phone',
			);
		}
		$this->quick->mark_sent( $order, $user_id, $phone );
		return array(
			'ok'    => true,
			'url'   => Quick_Confirm::wa_url( $phone, $this->quick->message( $order ) ),
			'error' => '',
		);
	}

	/**
	 * Handle the admin-post action that opens WhatsApp.
	 */
	public function handle_send() {
		$id     = $this->authorize( self::ACTION_SEND );
		$result = $this->do_send( $id, get_current_user_id() );
		if ( $result['ok'] ) {
			add_filter(
				'allowed_redirect_hosts',
				static function ( $hosts ) {
					$hosts[] = 'wa.me';
					return $hosts;
				}
			);
			wp_safe_redirect( $result['url'] );
		} else {
			wp_safe_redirect( add_query_arg( 'codcw_error', $result['error'], admin_url( 'admin.php?page=' . self::PAGE_QUEUE ) ) );
		}
		exit;
	}

	/**
	 * Record the follow-up and return its wa.me URL.
	 *
	 * @param int      $order_id Order ID.
	 * @param int      $user_id  Admin user ID.
	 * @param int|null $now      Current time (tests).
	 * @return array{ok: bool, url: string, error: string}
	 */
	public function do_remind( $order_id, $user_id, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$order = wc_get_order( $order_id );
		$fail  = array(
			'ok'    => false,
			'url'   => '',
			'error' => 'closed',
		);
		if ( ! $order || Quick_Confirm::FOLLOW_REMIND !== Quick_Confirm::followup( $order, $this->settings->qc_followup_delay(), $now ) ) {
			return $fail;
		}
		$phone = $this->quick->phone( $order );
		if ( '' === $phone ) {
			$fail['error'] = 'followup_phone';
			return $fail;
		}
		if ( ! $this->quick->mark_reminded( $order, $user_id, $now ) ) {
			return $fail;
		}
		return array(
			'ok'    => true,
			'url'   => Quick_Confirm::wa_url( $phone, $this->quick->reminder_message( $order ) ),
			'error' => '',
		);
	}

	/**
	 * Handle the admin-post action that opens the follow-up message.
	 */
	public function handle_remind() {
		$id     = $this->authorize( self::ACTION_REMIND );
		$result = $this->do_remind( $id, get_current_user_id() );
		if ( $result['ok'] ) {
			add_filter(
				'allowed_redirect_hosts',
				static function ( $hosts ) {
					$hosts[] = 'wa.me';
					return $hosts;
				}
			);
			wp_safe_redirect( $result['url'] );
		} else {
			wp_safe_redirect( add_query_arg( 'codcw_error', $result['error'], admin_url( 'admin.php?page=' . self::PAGE_QUEUE ) ) );
		}
		exit;
	}

	/**
	 * Mark a followed-up order "no reply" (only once the follow-up delay has passed).
	 *
	 * @param int      $order_id Order ID.
	 * @param int|null $now      Current time (tests).
	 * @return bool
	 */
	public function do_no_reply( $order_id, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$order = wc_get_order( $order_id );
		if ( ! $order || Quick_Confirm::FOLLOW_NO_REPLY !== Quick_Confirm::followup( $order, $this->settings->qc_followup_delay(), $now ) ) {
			return false;
		}
		return $this->quick->mark_no_reply( $order );
	}

	/**
	 * Handle the admin-post action that marks an order "no reply".
	 */
	public function handle_no_reply() {
		$this->do_no_reply( $this->authorize( self::ACTION_NO_REPLY ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_QUEUE ) );
		exit;
	}

	/**
	 * Orders messaged in Quick mode that wait for a follow-up or a "no reply" mark, oldest message first.
	 *
	 * @param int|null $now Current time (tests).
	 * @return array<int, array{order: \WC_Order, next: string, since: int}>
	 */
	public function followups( $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$delay  = $this->settings->qc_followup_delay();
		$orders = wc_get_orders(
			array(
				'limit'        => self::QUEUE_LIMIT,
				'meta_key'     => Order_Flow::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => array( OrderState::PENDING, OrderState::REMINDED ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => 'IN',
			)
		);
		$list   = array();
		foreach ( $orders as $order ) {
			$next = Quick_Confirm::followup( $order, $delay, $now );
			if ( '' === $next ) {
				continue;
			}
			$list[] = array(
				'order' => $order,
				'next'  => $next,
				'since' => (int) $order->get_meta( Quick_Confirm::FOLLOW_REMIND === $next ? Order_Flow::META_SENT_AT : Order_Flow::META_REMINDED_AT ),
			);
		}
		usort(
			$list,
			static function ( $a, $b ) {
				return array( $a['since'], $a['order']->get_id() ) <=> array( $b['since'], $b['order']->get_id() );
			}
		);
		return $list;
	}

	/**
	 * Move an order to the back of the queue.
	 *
	 * @param int $order_id Order ID.
	 * @param int $now      Time (tests).
	 */
	public function do_skip( $order_id, $now = null ) {
		$order = wc_get_order( $order_id );
		if ( $order && Quick_Confirm::is_waiting( $order ) ) {
			$order->update_meta_data( Order_Flow::META_QC_SKIPPED, null === $now ? time() : (int) $now );
			$order->save();
		}
	}

	/**
	 * Handle the admin-post action that skips an order.
	 */
	public function handle_skip() {
		$this->do_skip( $this->authorize( self::ACTION_SKIP ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_QUEUE ) );
		exit;
	}

	/**
	 * Orders waiting for a first message: skipped ones last, otherwise oldest first.
	 *
	 * @return \WC_Order[]
	 */
	public function waiting() {
		$orders = wc_get_orders(
			array(
				'limit'          => self::QUEUE_LIMIT,
				'payment_method' => 'cod',
				'status'         => array( 'pending', 'processing', 'on-hold' ),
				'orderby'        => 'date',
				'order'          => 'ASC',
			)
		);
		$list   = array();
		foreach ( $orders as $order ) {
			if ( Quick_Confirm::is_waiting( $order ) ) {
				$list[] = $order;
			}
		}
		usort(
			$list,
			static function ( $a, $b ) {
				$sa = (int) $a->get_meta( Order_Flow::META_QC_SKIPPED );
				$sb = (int) $b->get_meta( Order_Flow::META_QC_SKIPPED );
				return array( $sa, $a->get_id() ) <=> array( $sb, $b->get_id() );
			}
		);
		return $list;
	}

	/**
	 * Start of today in the site time zone.
	 *
	 * @param int $now Current time.
	 * @return int
	 */
	private static function today_start( $now ) {
		return ( new \DateTimeImmutable( '@' . (int) $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0, 0 )->getTimestamp();
	}

	/**
	 * Counters of the queue page.
	 *
	 * @param int|null $now Current time (tests).
	 * @return array{waiting: int, more: bool, today: int, confirmed: int, cancelled: int, followup: int}
	 */
	public function counters( $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$waiting = $this->waiting();
		$follow  = $this->followups( $now );
		$rows    = Savings::load_rows( $now );
		$today   = self::today_start( $now );
		$sent    = 0;
		foreach ( $rows as $row ) {
			if ( $row['sent_at'] >= $today ) {
				++$sent;
			}
		}
		$week = Savings::window( $rows, $now, 7, 0 );
		return array(
			'waiting'   => count( $waiting ),
			'more'      => count( $waiting ) >= self::QUEUE_LIMIT,
			'today'     => $sent,
			'confirmed' => $week['confirmed'],
			'cancelled' => $week['cancelled'],
			'followup'  => count( $follow ),
		);
	}

	/**
	 * Savings card on the queue page (with its own frame and title).
	 */
	public function render_card() {
		$this->card( false );
	}

	/**
	 * Savings card inside the dashboard widget (the widget already has a frame and a title).
	 */
	public function render_widget() {
		$this->card( true );
	}

	/**
	 * Savings figures.
	 *
	 * @param bool $widget Inside the dashboard widget.
	 */
	private function card( $widget ) {
		$cost     = $this->settings->shipping_cost();
		$currency = $this->settings->shipping_currency();
		$stats    = Savings::stats( $cost );
		echo $widget ? '<div>' : '<div class="codcw-card"><h2>' . esc_html__( 'Savings from confirmations', 'takeed-cod-order-confirmation' ) . '</h2>';
		echo '<ul class="codcw-stats">';
		foreach ( array(
			'7'  => 'd7',
			'30' => 'd30',
		) as $days => $key ) {
			$rate = $stats[ $key ]['rate'];
			echo '<li><strong>' . esc_html( null === $rate ? '-' : $rate . '%' ) . '</strong>';
			/* translators: %d: number of days. */
			echo esc_html( sprintf( __( 'confirmation rate, %d days', 'takeed-cod-order-confirmation' ), (int) $days ) ) . '</li>';
		}
		echo '<li><strong>' . esc_html( (string) $stats['d30']['cancelled'] ) . '</strong>' . esc_html__( 'cancelled before shipping, 30 days', 'takeed-cod-order-confirmation' ) . '</li>';
		echo '<li><strong>' . esc_html( $cost > 0 ? Savings::money( $stats['d30']['saved'], $currency ) : '-' ) . '</strong>' . esc_html__( 'estimated saved, 30 days', 'takeed-cod-order-confirmation' ) . '</li></ul>';
		echo '<p class="description">';
		if ( $cost > 0 ) {
			esc_html_e( 'This is an estimate, not a measurement: orders the buyer cancelled before shipping, times the average cost of a refused parcel you entered in the settings.', 'takeed-cod-order-confirmation' );
		} else {
			esc_html_e( 'Enter the average cost of a refused parcel in the settings to see an estimate of the money saved.', 'takeed-cod-order-confirmation' );
			echo ' <a href="' . esc_url( admin_url( 'admin.php?page=' . Settings::PAGE ) ) . '">' . esc_html__( 'Open the settings', 'takeed-cod-order-confirmation' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * Dashboard widget.
	 */
	public function dashboard_widget() {
		if ( current_user_can( self::CAPABILITY ) ) {
			wp_add_dashboard_widget( 'codcw_savings', __( 'COD confirmations', 'takeed-cod-order-confirmation' ), array( $this, 'render_widget' ) );
		}
	}

	/**
	 * Queue page.
	 */
	public function render_queue() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'takeed-cod-order-confirmation' ) );
		}
		$now     = time();
		$counts  = $this->counters( $now );
		$waiting = $this->waiting();
		$next    = $waiting ? $waiting[0] : null;
		$error   = isset( $_GET['codcw_error'] ) && is_string( $_GET['codcw_error'] ) ? sanitize_key( wp_unslash( $_GET['codcw_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a message.
		echo '<div class="wrap"><h1>' . esc_html__( 'Confirm queue', 'takeed-cod-order-confirmation' ) . '</h1>';
		if ( 'phone' === $error ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The billing phone number of that order is not valid: no message was opened. It was skipped to the back of the queue.', 'takeed-cod-order-confirmation' ) . '</p></div>';
		}
		if ( 'followup_phone' === $error ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The billing phone number of that order is not valid: no follow-up was opened.', 'takeed-cod-order-confirmation' ) . '</p></div>';
		}
		if ( Settings::MODE_AUTO === $this->settings->mode() ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Auto mode is on (WhatsApp Cloud API): new orders are messaged automatically. This queue only lists orders that were not messaged.', 'takeed-cod-order-confirmation' ) . '</p></div>';
		}
		echo '<ul class="codcw-stats">';
		/* translators: %s: number of orders (a "+" is added when the list is cut). */
		echo '<li><strong>' . esc_html( $counts['waiting'] . ( $counts['more'] ? '+' : '' ) ) . '</strong>' . esc_html__( 'waiting', 'takeed-cod-order-confirmation' ) . '</li>';
		echo '<li><strong>' . esc_html( (string) $counts['today'] ) . '</strong>' . esc_html__( 'messaged today', 'takeed-cod-order-confirmation' ) . '</li>';
		echo '<li><strong>' . esc_html( (string) $counts['followup'] ) . '</strong>' . esc_html__( 'no reply yet', 'takeed-cod-order-confirmation' ) . '</li>';
		echo '<li><strong>' . esc_html( (string) $counts['confirmed'] ) . '</strong>' . esc_html__( 'confirmed, 7 days', 'takeed-cod-order-confirmation' ) . '</li>';
		echo '<li><strong>' . esc_html( (string) $counts['cancelled'] ) . '</strong>' . esc_html__( 'cancelled, 7 days', 'takeed-cod-order-confirmation' ) . '</li></ul>';
		if ( ! $next ) {
			echo '<div class="codcw-card"><p>' . esc_html__( 'Nothing waiting. New cash-on-delivery orders show up here.', 'takeed-cod-order-confirmation' ) . '</p></div>';
		} else {
			$this->render_next( $next );
		}
		$this->render_followups( $now );
		$this->render_card();
		echo '</div>';
	}

	/**
	 * "No reply yet": one follow-up button per order, then a "no reply" button.
	 *
	 * @param int $now Current time.
	 */
	public function render_followups( $now ) {
		$list = $this->followups( $now );
		if ( ! $list ) {
			return;
		}
		$hours = (int) round( $this->settings->qc_followup_delay() / HOUR_IN_SECONDS );
		echo '<div class="codcw-card"><h2>' . esc_html__( 'No reply yet', 'takeed-cod-order-confirmation' ) . '</h2><p class="description">';
		/* translators: %d: number of hours. */
		echo esc_html( sprintf( _n( 'Buyers who have not pressed a link %d hour after your message. Send one follow-up; if there is still no answer after the same delay, mark the order "no reply" and decide whether to ship it.', 'Buyers who have not pressed a link %d hours after your message. Send one follow-up; if there is still no answer after the same delay, mark the order "no reply" and decide whether to ship it.', $hours, 'takeed-cod-order-confirmation' ), $hours ) );
		echo '</p><div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Order', 'takeed-cod-order-confirmation' ) . '</th><th>' . esc_html__( 'Buyer', 'takeed-cod-order-confirmation' ) . '</th><th>' . esc_html__( 'Last message', 'takeed-cod-order-confirmation' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( array_slice( $list, 0, self::FOLLOW_SHOWN ) as $row ) {
			$order  = $row['order'];
			$remind = Quick_Confirm::FOLLOW_REMIND === $row['next'];
			echo '<tr><td>#' . esc_html( $order->get_order_number() ) . '<br />' . esc_html( $order->get_total() . ' ' . $order->get_currency() ) . '</td>';
			echo '<td>' . esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ) . '</td>';
			echo '<td>' . esc_html( $remind ? __( 'First message', 'takeed-cod-order-confirmation' ) : __( 'Follow-up sent', 'takeed-cod-order-confirmation' ) ) . '<br />';
			/* translators: %s: time span such as "1 day". */
			echo esc_html( sprintf( __( '%s ago', 'takeed-cod-order-confirmation' ), human_time_diff( $row['since'], $now ) ) ) . '</td><td>';
			if ( $remind ) {
				echo '<a class="button button-primary codcw-wa-open" target="_blank" rel="noopener noreferrer" data-next="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_QUEUE ) ) . '" href="' . esc_url( $this->remind_url( $order->get_id() ) ) . '">' . esc_html__( 'Send follow-up', 'takeed-cod-order-confirmation' ) . '</a>';
			} else {
				echo '<a class="button" href="' . esc_url( $this->no_reply_url( $order->get_id() ) ) . '">' . esc_html__( 'Mark "no reply"', 'takeed-cod-order-confirmation' ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( count( $list ) > self::FOLLOW_SHOWN ) {
			/* translators: %d: number of orders not shown. */
			echo '<p>' . esc_html( sprintf( __( '%d more after these.', 'takeed-cod-order-confirmation' ), count( $list ) - self::FOLLOW_SHOWN ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * The order to message next.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function render_next( $order ) {
		$phone = $this->quick->phone( $order );
		echo '<div class="codcw-card"><h2>';
		/* translators: %s: order number. */
		echo esc_html( sprintf( __( 'Order %s', 'takeed-cod-order-confirmation' ), '#' . $order->get_order_number() ) ) . '</h2>';
		echo '<p><strong>' . esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ) . '</strong> · <bdi dir="ltr">' . esc_html( '' === $phone ? __( 'invalid phone number', 'takeed-cod-order-confirmation' ) : '+' . $phone ) . '</bdi></p>';
		echo '<p>' . esc_html( Quick_Confirm::items_text( $order ) ) . '<br /><strong>' . esc_html( $order->get_total() . ' ' . $order->get_currency() ) . '</strong></p>';
		echo '<p><a class="button button-primary codcw-big codcw-wa-open" target="_blank" rel="noopener noreferrer" data-next="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_QUEUE ) ) . '" href="' . esc_url( $this->send_url( $order->get_id() ) ) . '">' . esc_html__( 'Open WhatsApp', 'takeed-cod-order-confirmation' ) . '</a> ';
		echo '<a class="button codcw-big" href="' . esc_url( $this->skip_url( $order->get_id() ) ) . '">' . esc_html__( 'Skip / Next', 'takeed-cod-order-confirmation' ) . '</a></p></div>';
	}
}
