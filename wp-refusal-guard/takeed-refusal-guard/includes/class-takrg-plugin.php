<?php
/**
 * Plugin bootstrap.
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Activation and hook registration.
 */
final class TAKRG_Plugin {

	const CRON = 'takrg_daily_cleanup';

	/**
	 * Activation: create the tables and schedule the daily cleanup.
	 */
	public static function activate() {
		TAKRG_Store::install();
		self::schedule();
	}

	/**
	 * Deactivation: stop the daily cleanup.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}

	/**
	 * Schedules the daily cleanup (retention) once.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Daily cleanup: records older than the retention the administrator chose.
	 */
	public static function cleanup() {
		TAKRG_Store::purge_older_than( (int) TAKRG_Settings::get( 'retention' ) );
	}

	/**
	 * Update from an older version. Shops that already use 1.0.x keep the behaviour they chose (live); only a
	 * fresh installation starts in test mode.
	 */
	public static function upgrade() {
		$from = (string) get_option( TAKRG_Store::DB_VERSION_OPTION, '' );
		TAKRG_Store::install();
		if ( '' !== $from && version_compare( $from, '2', '<' ) ) {
			$saved = get_option( TAKRG_Settings::OPTION, null );
			if ( is_array( $saved ) && ! isset( $saved['mode'] ) ) {
				$saved['mode'] = 'live';
				update_option( TAKRG_Settings::OPTION, $saved );
			}
		}
	}

	/**
	 * Boots the plugin when WooCommerce is there.
	 */
	public static function boot() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		if ( get_option( TAKRG_Store::DB_VERSION_OPTION ) !== TAKRG_Store::DB_VERSION ) {
			self::upgrade();
		}
		self::schedule();
		add_action( self::CRON, array( __CLASS__, 'cleanup' ) );
		TAKRG_Recorder::init();
		TAKRG_Checkout::init();
		TAKRG_Admin::init();
		TAKRG_Privacy::init();
	}
}
