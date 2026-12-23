<?php
/**
 * Removes the queue table, the options and the scheduled actions when the plugin is deleted.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes the data of the current site.
 */
function takeos_uninstall_site() {
	global $wpdb;
	foreach ( array( 'takeos_process_queue', 'takeos_backfill_batch', 'takeos_watchdog' ) as $takeos_hook ) {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $takeos_hook, array(), 'takeos' );
		}
		wp_clear_scheduled_hook( $takeos_hook );
	}
	// WooCommerce inactive: Action Scheduler is not loaded, remove the pending actions from its table directly.
	if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
		$takeos_actions = $wpdb->prefix . 'actionscheduler_actions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup at uninstall.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $takeos_actions ) ) ) === $takeos_actions ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup at uninstall.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE hook IN (%s, %s, %s) AND status = %s', $takeos_actions, 'takeos_process_queue', 'takeos_backfill_batch', 'takeos_watchdog', 'pending' ) );
		}
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the plugin's own table.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'takeos_queue' ) );
	foreach ( array( 'takeos_settings', 'takeos_db_version', 'takeos_backfill', 'takeos_last_success', 'takeos_last_error' ) as $takeos_option ) {
		delete_option( $takeos_option );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $takeos_blog_id ) {
		switch_to_blog( $takeos_blog_id );
		takeos_uninstall_site();
		restore_current_blog();
	}
} else {
	takeos_uninstall_site();
}
