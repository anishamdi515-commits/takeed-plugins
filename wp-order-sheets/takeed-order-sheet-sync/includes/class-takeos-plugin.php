<?php
/**
 * Plugin bootstrap.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Activation, deactivation and hook registration.
 */
final class Takeos_Plugin {

	/**
	 * Activation: the queue table and the shared secret.
	 */
	public static function activate() {
		Takeos_Queue::install();
		Takeos_Settings::ensure_secret();
	}

	/**
	 * Deactivation: no background action is left behind. The queue table keeps its rows for a later activation.
	 */
	public static function deactivate() {
		Takeos_Scheduler::unschedule_all();
	}

	/**
	 * Boots the plugin when WooCommerce is there.
	 */
	public static function boot() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		if ( get_option( Takeos_Queue::DB_VERSION_OPTION ) !== Takeos_Queue::DB_VERSION ) {
			Takeos_Queue::install();
		}
		Takeos_Scheduler::init();
		Takeos_Events::init();
		Takeos_Admin::init();
	}

	/**
	 * Every 10 minutes: a lost run or a stopped backfill is scheduled again, and old confirmed rows are removed.
	 */
	public static function watchdog() {
		Takeos_Queue::purge( 30 );
		Takeos_Dispatcher::reschedule();
		$state = Takeos_Backfill::state();
		if ( 'running' === $state['status'] && ! Takeos_Scheduler::backfill_scheduled() && time() - (int) $state['updated'] > 300 ) {
			Takeos_Backfill::resume();
		}
	}
}
