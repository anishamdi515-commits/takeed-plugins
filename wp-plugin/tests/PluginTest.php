<?php
namespace CodConfirm\WP\Tests;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use CodConfirm\WP\Plugin;
use WPStub;

final class PluginTest extends TestCase {

	public function test_main_file_hooks() {
		$this->assertArrayHasKey( 'plugins_loaded', WPStub::$boot );
		$this->assertArrayHasKey( 'before_woocommerce_init', WPStub::$boot );
		$this->assertArrayHasKey( 'activate', WPStub::$boot );
		$this->assertArrayHasKey( 'deactivate', WPStub::$boot );
	}

	public function test_hpos_compatibility_declared() {
		FeaturesUtil::$declared = array();
		call_user_func( WPStub::$boot['before_woocommerce_init'][0] );
		$this->assertSame( 'custom_order_tables', FeaturesUtil::$declared[0][0] );
		$this->assertTrue( FeaturesUtil::$declared[0][2] );
	}

	public function test_boot_wires_everything() {
		Plugin::boot();
		$this->assertNotNull( Plugin::flow() );
		foreach ( array( 'admin_menu', 'admin_init', 'woocommerce_checkout_order_processed', 'rest_api_init', 'codcw_tick', 'codcw_daily_summary', 'init' ) as $hook ) {
			$this->assertArrayHasKey( $hook, WPStub::$actions, $hook );
		}
	}

	public function test_missing_woocommerce_notice() {
		ob_start();
		Plugin::missing_woocommerce_notice();
		$this->assertStringContainsString( 'needs WooCommerce', ob_get_clean() );
		WPStub::$caps = array();
		ob_start();
		Plugin::missing_woocommerce_notice();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_uninstall_removes_settings_cron_and_dedupe_markers() {
		WPStub::$cron = array( 'codcw_tick' => array(), 'codcw_daily_summary' => array(), 'other' => array() );
		WPStub::$options['codcw_seen_' . md5( 'a' )] = (string) time();
		WPStub::$options['codcw_seen_' . md5( 'b' )] = (string) ( time() - 99 * 86400 );
		WPStub::$options['codcwXseenXother']         = '1'; // "_" is not a wildcard
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'takeed-cod-order-confirmation/takeed-cod-order-confirmation.php' );
		}
		require dirname( __DIR__ ) . '/takeed-cod-order-confirmation/uninstall.php';
		$this->assertArrayNotHasKey( 'codcw_settings', WPStub::$options );
		$this->assertSame( array( 'other' ), array_keys( WPStub::$cron ) );
		$this->assertSame( array( 'admin_email', 'codcwXseenXother' ), array_keys( WPStub::$options ) );
	}
}
