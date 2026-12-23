<?php
/**
 * Removes the tables and the options when the plugin is deleted.
 *
 * @package TakeedLinkChecker
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes the data of the current site.
 */
function takelc_uninstall_site() {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall removes our own tables.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'takelc_instances' ) );
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'takelc_links' ) );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
	foreach ( array( 'takelc_settings', 'takelc_db_version', 'takelc_scan', 'takelc_lock' ) as $option ) {
		delete_option( $option );
	}
	wp_clear_scheduled_hook( 'takelc_run_batch' );
	wp_clear_scheduled_hook( 'takelc_run_batch', array( 'soon' ) );
	wp_clear_scheduled_hook( 'takelc_weekly_email' );
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'takelc_run_batch' );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $takelc_blog_id ) {
		switch_to_blog( $takelc_blog_id );
		takelc_uninstall_site();
		restore_current_blog();
	}
} else {
	takelc_uninstall_site();
}
