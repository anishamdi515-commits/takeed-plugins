<?php
/**
 * Plugin bootstrap.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Activation, multisite and hook registration.
 */
final class TAKELC_Plugin {

	/**
	 * Activation (also network activation: every site gets its own tables).
	 *
	 * @param bool $network_wide Whether it is activated for the whole network.
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids' ) ) as $blog_id ) {
				switch_to_blog( $blog_id );
				TAKELC_DB::install();
				restore_current_blog();
			}
			return;
		}
		TAKELC_DB::install();
	}

	/**
	 * Deactivation: stop every scheduled job.
	 */
	public static function deactivate() {
		TAKELC_Scheduler::clear();
	}

	/**
	 * A new site was added to the network.
	 *
	 * @param WP_Site $site New site.
	 */
	public static function new_site( $site ) {
		if ( is_plugin_active_for_network( plugin_basename( TAKELC_FILE ) ) ) {
			switch_to_blog( (int) $site->blog_id );
			TAKELC_DB::install();
			restore_current_blog();
		}
	}

	/**
	 * Boots the plugin.
	 */
	public static function boot() {
		if ( get_option( TAKELC_DB::VERSION_OPTION ) !== TAKELC_DB::VERSION ) {
			TAKELC_DB::install();
		}
		add_action( 'wp_initialize_site', array( __CLASS__, 'new_site' ), 20 );
		TAKELC_Scheduler::init();
		TAKELC_Scanner::init();
		if ( is_admin() ) {
			TAKELC_Admin::init();
		}
	}
}
