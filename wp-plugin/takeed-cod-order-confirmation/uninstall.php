<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Removes the settings (and the setup wizard flags), the scheduled events, the webhook dedupe markers (codcw_seen_* options) and everything Meta
 * Signal added: its options, its event table, its queued jobs and the buyer signals it kept on orders (_codcw_meta_*).
 * Order notes and the WhatsApp order meta stay: they are part of the store's order history.
 *
 * @package CodConfirm\WP
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'codcw_settings' );
delete_option( 'codcw_wizard_done' );
delete_option( 'codcw_wizard_redirect' );
wp_clear_scheduled_hook( 'codcw_tick' );
wp_clear_scheduled_hook( 'codcw_daily_summary' );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the markers are written with a direct INSERT IGNORE too.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'codcw_seen_' ) . '%' ) );

// Meta Signal.
foreach ( array( 'codcw_meta', 'codcw_meta_check', 'codcw_meta_test', 'codcw_meta_db' ) as $codcw_option ) {
	delete_option( $codcw_option );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'codcw_meta_send' );
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'codcw_meta_events' ) );
// The buyer signals kept on orders: classic (post meta) and HPOS (orders meta table).
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_codcw_meta_' ) . '%' ) );
$codcw_hpos_meta = $wpdb->prefix . 'wc_orders_meta';
if ( $codcw_hpos_meta === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $codcw_hpos_meta ) ) ) ) {
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $codcw_hpos_meta, $wpdb->esc_like( '_codcw_meta_' ) . '%' ) );
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery
