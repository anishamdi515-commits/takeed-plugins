<?php
/**
 * Scheduling: Action Scheduler when it is there, WP-Cron otherwise.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps one recurring job alive (every 5 minutes with Action Scheduler, 15 with WP-Cron) plus a weekly digest.
 */
final class TAKELC_Scheduler {

	const HOOK     = 'takelc_run_batch';
	const MAIL     = 'takelc_weekly_email';
	const GROUP    = 'takeed-link-checker';
	const INTERVAL = 300; // Action Scheduler: every 5 minutes (WP-Cron: every 15 minutes, plus a follow-up each minute while work waits).

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::HOOK, array( 'TAKELC_Runner', 'run_batch' ) );
		add_action( self::MAIL, array( 'TAKELC_Mailer', 'send_digest' ) );
		add_action( 'init', array( __CLASS__, 'ensure' ), 30 );
	}

	/**
	 * Adds the 5-minute interval.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function schedules( $schedules ) {
		$schedules['takelc_15min'] = array(
			'interval' => 900, // Fifteen minutes.
			'display'  => __( 'Every 15 minutes', 'takeed-link-checker' ),
		);
		return $schedules;
	}

	/**
	 * Whether Action Scheduler runs the batches.
	 *
	 * @return bool
	 */
	public static function uses_action_scheduler() {
		return (bool) apply_filters( 'takelc_use_action_scheduler', function_exists( 'as_schedule_recurring_action' ) && function_exists( 'as_has_scheduled_action' ) );
	}

	/**
	 * Makes sure the recurring job exists in the chosen backend (and not in the other one).
	 */
	public static function ensure() {
		if ( self::uses_action_scheduler() ) {
			if ( ! as_has_scheduled_action( self::HOOK, null, self::GROUP ) ) {
				as_schedule_recurring_action( time() + 30, self::INTERVAL, self::HOOK, array(), self::GROUP );
			}
			wp_clear_scheduled_hook( self::HOOK );
		} else {
			if ( function_exists( 'as_unschedule_all_actions' ) && function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, null, self::GROUP ) ) {
				as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
			}
			if ( ! wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_event( time() + 60, 'takelc_15min', self::HOOK );
			}
		}
		if ( ! wp_next_scheduled( self::MAIL ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::MAIL );
		}
	}

	/**
	 * Asks for another batch in a minute (there is more work waiting).
	 */
	public static function soon() {
		if ( self::uses_action_scheduler() ) {
			if ( ! as_next_scheduled_action( self::HOOK, array( 'soon' => 1 ), self::GROUP ) ) {
				as_schedule_single_action( time() + 60, self::HOOK, array( 'soon' => 1 ), self::GROUP );
			}
		} elseif ( ! wp_next_scheduled( self::HOOK, array( 'soon' ) ) ) {
			wp_schedule_single_event( time() + 60, self::HOOK, array( 'soon' ) );
		}
	}

	/**
	 * Removes every scheduled job (deactivation, uninstall).
	 */
	public static function clear() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::HOOK, array( 'soon' ) );
		wp_clear_scheduled_hook( self::MAIL );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}
}
