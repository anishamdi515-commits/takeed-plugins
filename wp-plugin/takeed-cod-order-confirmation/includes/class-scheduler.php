<?php
/**
 * WP-Cron jobs: the one reminder, and the daily summary email to the admin.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

use CodConfirm\Core\Action;
use CodConfirm\Core\DailySummary;
use CodConfirm\Core\OrderState;
use CodConfirm\Core\StateMachine;

defined( 'ABSPATH' ) || exit;

/**
 * Cron hooks.
 */
class Scheduler {

	const TICK     = 'codcw_tick';
	const SUMMARY  = 'codcw_daily_summary';
	const INTERVAL = 'codcw_15min';
	const BATCH    = 100;
	const SEEN_TTL = 7 * DAY_IN_SECONDS; // Webhook dedupe markers older than this are deleted.

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Client.
	 *
	 * @var WhatsApp_Client
	 */
	private $client;

	/**
	 * Order flow.
	 *
	 * @var Order_Flow
	 */
	private $flow;

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Settings.
	 * @param WhatsApp_Client $client   Client.
	 * @param Order_Flow      $flow     Order flow.
	 */
	public function __construct( Settings $settings, WhatsApp_Client $client, Order_Flow $flow ) {
		$this->settings = $settings;
		$this->client   = $client;
		$this->flow     = $flow;
	}

	/**
	 * Hook the cron callbacks.
	 */
	public function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_interval' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes on purpose.
		add_action( self::TICK, array( $this, 'tick' ) );
		add_action( self::SUMMARY, array( $this, 'send_summary' ) );
		add_action( self::SUMMARY, array( $this, 'cleanup_seen' ) ); // Same daily event: nothing new to schedule.
		// Re-create the events if they were lost (e.g. the plugin was updated without re-activation).
		add_action( 'init', array( __CLASS__, 'activate' ) );
	}

	/**
	 * 15-minute interval.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function add_interval( $schedules ) {
		$schedules[ self::INTERVAL ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes', 'takeed-cod-order-confirmation' ),
		);
		return $schedules;
	}

	/**
	 * Schedule the events (activation, and on init when missing).
	 */
	public static function activate() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_interval' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
		if ( ! wp_next_scheduled( self::TICK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::TICK );
		}
		if ( ! wp_next_scheduled( self::SUMMARY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::SUMMARY );
		}
	}

	/**
	 * Remove the events.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::TICK );
		wp_clear_scheduled_hook( self::SUMMARY );
	}

	/**
	 * Send due reminders (one per order, ever) and mark orders with no reply.
	 *
	 * @param int|null $now Current time (tests).
	 * @return int Number of reminders attempted.
	 */
	public function tick( $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$delay   = $this->settings->reminder_delay();
		$machine = new StateMachine();
		$sent    = 0;
		$orders  = wc_get_orders(
			array(
				'limit'        => self::BATCH,
				'meta_key'     => Order_Flow::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => array( OrderState::PENDING, OrderState::REMINDED ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => 'IN',
			)
		);
		foreach ( $orders as $order ) {
			if ( '' !== (string) $order->get_meta( Order_Flow::META_MODE ) ) {
				continue; // Quick Confirm orders: the owner messages the buyer by hand, there is no automatic reminder.
			}
			$reminded_at = $order->get_meta( Order_Flow::META_REMINDED_AT );
			$t           = $machine->on_timer(
				(string) $order->get_meta( Order_Flow::META_STATE ),
				(int) $order->get_meta( Order_Flow::META_SENT_AT ),
				'' === (string) $reminded_at ? null : (int) $reminded_at,
				$now,
				$delay
			);
			if ( ! $t->changed() ) {
				continue;
			}
			// Saved before sending: a failed or repeated cron run can never send a second reminder.
			$order->update_meta_data( Order_Flow::META_STATE, $t->to );
			if ( $t->has( Action::SEND_REMINDER ) ) {
				$order->update_meta_data( Order_Flow::META_REMINDED_AT, $now );
				$order->save();
				++$sent;
				$this->send_reminder( $order );
				continue;
			}
			$order->add_order_note( __( 'No WhatsApp reply from the buyer after the reminder.', 'takeed-cod-order-confirmation' ) );
			$order->save();
		}
		$this->flush_forwards( $now );
		return $sent;
	}

	/**
	 * E-mail forwarded messages that waited for their order's 1-hour gap.
	 *
	 * @param int $now Current time.
	 */
	private function flush_forwards( $now ) {
		$orders = wc_get_orders(
			array(
				'limit'      => self::BATCH,
				'meta_key'   => Order_Flow::META_FWD_WAITING, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		foreach ( $orders as $order ) {
			if ( $this->flow->flush_forwards( $order, $now ) ) {
				$order->save();
			}
		}
	}

	/**
	 * Send the reminder template and note the result.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function send_reminder( $order ) {
		$template = (string) $this->settings->get( 'template_reminder' );
		if ( '' === $template ) {
			$order->add_order_note( __( 'WhatsApp reminder skipped: no reminder template is set.', 'takeed-cod-order-confirmation' ) );
			return;
		}
		$result = $this->client->send_template(
			(string) $order->get_meta( Order_Flow::META_PHONE ),
			$template,
			array( $order->get_billing_first_name(), $order->get_order_number() )
		);
		if ( $result['ok'] ) {
			$order->add_order_note( __( 'WhatsApp reminder sent to the buyer.', 'takeed-cod-order-confirmation' ) );
		} else {
			/* translators: %s: error message returned by the WhatsApp API. */
			$order->add_order_note( sprintf( __( 'WhatsApp reminder could not be sent: %s', 'takeed-cod-order-confirmation' ), $result['error'] ) );
		}
	}

	/**
	 * Delete webhook dedupe markers (codcw_seen_* options, value = time claimed) older than 7 days.
	 * Meta stops retrying a delivery long before that.
	 *
	 * @param int|null $now Current time (tests).
	 * @return int Number of markers deleted.
	 */
	public function cleanup_seen( $now = null ) {
		global $wpdb;
		$now = null === $now ? time() : (int) $now;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the markers are written with a direct INSERT IGNORE too.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d", $wpdb->esc_like( 'codcw_seen_' ) . '%', $now - self::SEEN_TTL ) );
	}

	/**
	 * Daily email to the site admin about orders sent for confirmation in the last 24 hours, and the buyer
	 * messages forwarded in that time.
	 *
	 * @param int|null $now Current time (tests).
	 * @return bool Whether an email was sent (nothing is sent on a day without orders or messages).
	 */
	public function send_summary( $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$orders = wc_get_orders(
			array(
				'limit'        => -1,
				'meta_key'     => Order_Flow::META_SENT_AT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => $now - DAY_IN_SECONDS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => '>=',
				'meta_type'    => 'NUMERIC',
			)
		);
		$rows   = array();
		foreach ( $orders as $order ) {
			$rows[] = array(
				'state' => (string) $order->get_meta( Order_Flow::META_STATE ),
				'slot'  => (string) $order->get_meta( Order_Flow::META_SLOT ),
			);
		}
		$s        = DailySummary::build( $rows );
		$messages = $this->recent_messages( $now );
		if ( 0 === $s['total'] && ! $messages ) {
			return false;
		}
		/* translators: %d: number of orders. */
		$subject = sprintf( _n( 'COD confirmations: %d order in the last 24 hours', 'COD confirmations: %d orders in the last 24 hours', $s['total'], 'takeed-cod-order-confirmation' ), $s['total'] );
		$lines   = array(
			/* translators: %d: count. */
			sprintf( __( 'Confirmed: %d', 'takeed-cod-order-confirmation' ), $s['confirmed'] ),
			/* translators: %d: count. */
			sprintf( __( 'Cancelled: %d', 'takeed-cod-order-confirmation' ), $s['cancelled'] ),
			/* translators: %d: count. */
			sprintf( __( 'No reply: %d', 'takeed-cod-order-confirmation' ), $s['no_reply'] ),
			/* translators: %d: count. */
			sprintf( __( 'Address change requested: %d', 'takeed-cod-order-confirmation' ), $s['address_change'] ),
			/* translators: 1: morning count, 2: evening count. */
			sprintf( __( 'Delivery slots: morning %1$d, evening %2$d', 'takeed-cod-order-confirmation' ), $s['slots']['morning'], $s['slots']['evening'] ),
		);
		$savings = Savings::summary_lines( Savings::stats( $this->settings->shipping_cost(), $now ), $this->settings->shipping_cost(), $this->settings->shipping_currency() );
		if ( $savings ) {
			$lines[] = '';
			$lines   = array_merge( $lines, $savings );
		}
		if ( $messages ) {
			$lines[] = '';
			$lines[] = __( 'Messages from buyers in the last 24 hours:', 'takeed-cod-order-confirmation' );
			$lines   = array_merge( $lines, $messages );
		}
		return (bool) wp_mail( get_option( 'admin_email' ), $subject, implode( "\n", $lines ) );
	}

	/**
	 * Forwarded buyer messages of the last 24 hours, one summary line each, oldest first.
	 *
	 * @param int $now Current time.
	 * @return string[]
	 */
	private function recent_messages( $now ) {
		$orders = wc_get_orders(
			array(
				'limit'        => -1,
				'meta_key'     => Order_Flow::META_FWD_LAST, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => $now - DAY_IN_SECONDS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => '>=',
				'meta_type'    => 'NUMERIC',
			)
		);
		$found  = array();
		foreach ( $orders as $order ) {
			foreach ( Order_Flow::meta_array( $order, Order_Flow::META_FWD_LOG ) as $entry ) {
				if ( (int) $entry[0] > $now - DAY_IN_SECONDS && (int) $entry[0] <= $now ) {
					/* translators: 1: order number, 2: buyer phone, 3: the message. */
					$found[] = array( (int) $entry[0], sprintf( __( '- Order %1$s (+%2$s): %3$s', 'takeed-cod-order-confirmation' ), $order->get_order_number(), (string) $order->get_meta( Order_Flow::META_PHONE ), $entry[1] ) );
				}
			}
		}
		usort(
			$found,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);
		return array_column( $found, 1 );
	}
}
