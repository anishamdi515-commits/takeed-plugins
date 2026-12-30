<?php
/**
 * Loads a real WordPress (prepared by e2e/prepare-site.js, path in TAKELC_WP_SITE) and the test helpers.
 */
$site = getenv( 'TAKELC_WP_SITE' );
if ( ! $site || ! file_exists( $site . '/wp-load.php' ) ) {
	fwrite( STDERR, "TAKELC_WP_SITE must point to a prepared WordPress (node wp-link-checker/e2e/prepare-site.js)\n" );
	exit( 1 );
}
$_SERVER['HTTP_HOST']   = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_USE_THEMES', false );
require $site . '/wp-load.php';
require __DIR__ . '/TestCase.php';
// Elementor creates its default kit (global styles) on the first visit to the admin; every page it renders reads it.
if ( class_exists( '\Elementor\Core\Kits\Manager' ) && ! get_post( \Elementor\Plugin::$instance->kits_manager->get_active_id() ) ) {
	wp_set_current_user( 1 );
	\Elementor\Core\Kits\Manager::create_default_kit();
	wp_set_current_user( 0 );
}
