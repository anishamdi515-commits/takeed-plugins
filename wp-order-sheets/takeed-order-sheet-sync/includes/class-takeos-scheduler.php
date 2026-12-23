<?php
/**
 * Background jobs through Action Scheduler (part of WooCommerce).
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Schedules the queue runs, the backfill batches and the watchdog.
 */
final class Takeos_Scheduler {

	const GROUP    = 'takeos';
	const PROCESS  = 'takeos_process_queue';
	const BACKFILL = 'takeos_backfill_batch';
	const WATCHDOG = 'takeos_watchdog';

	/**
	 * Watchdog interval: re-schedules anything that was lost (a deleted action, a database restore).
	 */
	const WATCHDOG_EVERY = 600;

	/**
	 * Run times already asked for in this request, so that 20 saves of one order schedule once.
	 *
	 * @var int[]
	 */
	private static $asked = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::PROCESS, array( 'Takeos_Dispatcher', 'run' ) );
		add_action( self::BACKFILL, array( 'Takeos_Backfill', 'run_batch' ) );
		add_action( self::WATCHDOG, array( 'Takeos_Plugin', 'watchdog' ) );
		if ( did_action( 'action_scheduler_init' ) ) {
			self::ensure_watchdog();
		} else {
			add_action( 'action_scheduler_init', array( __CLASS__, 'ensure_watchdog' ) );
		}
	}

	/**
	 * Whether Action Scheduler can take actions now.
	 *
	 * @return bool
	 */
	public static function ready() {
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_next_scheduled_action' ) && did_action( 'action_scheduler_init' );
	}

	/**
	 * Makes sure the queue runs at $when at the latest.
	 *
	 * @param int $when Unix time.
	 */
	public static function process_at( $when ) {
		self::single( self::PROCESS, max( Takeos_Queue::time(), (int) $when ) );
	}

	/**
	 * Makes sure the next backfill batch runs.
	 *
	 * @param int $when Unix time.
	 */
	public static function backfill_at( $when ) {
		self::single( self::BACKFILL, max( Takeos_Queue::time(), (int) $when ) );
	}

	/**
	 * Schedules a single action, or moves the existing one earlier.
	 *
	 * @param string $hook Hook.
	 * @param int    $when Unix time.
	 */
	private static function single( $hook, $when ) {
		// Queue runs: every save of an order asks for one; once per request is enough.
		$key = $hook . ':' . $when;
		if ( self::PROCESS === $hook && isset( self::$asked[ $key ] ) ) {
			return;
		}
		self::$asked[ $key ] = $when;
		if ( ! self::ready() ) {
			if ( function_exists( 'as_schedule_single_action' ) && ! did_action( 'action_scheduler_init' ) ) {
				add_action(
					'action_scheduler_init',
					static function () use ( $hook, $when ) {
						Takeos_Scheduler::schedule_now_or_earlier( $hook, $when );
					}
				);
				return;
			}
			// Without Action Scheduler (WooCommerce missing): WP-Cron.
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_single_event( $when, $hook );
			}
			return;
		}
		self::schedule_now_or_earlier( $hook, $when );
	}

	/**
	 * Action Scheduler: keep one pending action per hook, at the earliest time asked.
	 *
	 * @param string $hook Hook.
	 * @param int    $when Unix time.
	 */
	public static function schedule_now_or_earlier( $hook, $when ) {
		$next = as_next_scheduled_action( $hook, array(), self::GROUP );
		if ( true === $next ) {
			// Running right now: the run reschedules itself when it finishes, but a new event must not wait for a
			// back-off delay, so add a run at $when as well.
			as_schedule_single_action( $when, $hook, array(), self::GROUP );
			return;
		}
		if ( is_int( $next ) && $next <= $when ) {
			return;
		}
		if ( is_int( $next ) ) {
			as_unschedule_action( $hook, array(), self::GROUP );
		}
		as_schedule_single_action( $when, $hook, array(), self::GROUP );
	}

	/**
	 * The recurring watchdog, once.
	 */
	public static function ensure_watchdog() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::WATCHDOG, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + self::WATCHDOG_EVERY, self::WATCHDOG_EVERY, self::WATCHDOG, array(), self::GROUP );
		}
	}

	/**
	 * When the queue runs next (Unix time), 0 when nothing is scheduled.
	 *
	 * @return int
	 */
	public static function next_run() {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return (int) wp_next_scheduled( self::PROCESS );
		}
		$next = as_next_scheduled_action( self::PROCESS, array(), self::GROUP );
		return true === $next ? time() : (int) $next;
	}

	/**
	 * Whether a backfill batch waits.
	 *
	 * @return bool
	 */
	public static function backfill_scheduled() {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			return (bool) as_has_scheduled_action( self::BACKFILL, array(), self::GROUP );
		}
		return (bool) wp_next_scheduled( self::BACKFILL );
	}

	/**
	 * Removes every scheduled action of the plugin.
	 */
	public static function unschedule_all() {
		foreach ( array( self::PROCESS, self::BACKFILL, self::WATCHDOG ) as $hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, array(), self::GROUP );
			}
			wp_clear_scheduled_hook( $hook );
		}
		self::$asked = array();
	}

	/**
	 * Forgets what this request already scheduled (tests, long runs).
	 */
	public static function reset() {
		self::$asked = array();
	}
}
