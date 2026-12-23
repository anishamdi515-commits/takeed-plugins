<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Plugin;
use WPStub;

require_once __DIR__ . '/MetaTestCase.php';

/** Boot, the confirmation hook of the existing flow, and uninstall. */
final class MetaWiringTest extends MetaTestCase {

	public function test_boot_wires_meta_signal() {
		WPStub::reset();
		Plugin::boot();
		foreach ( array( 'codcw_order_confirmed', 'codcw_meta_send', 'woocommerce_order_status_changed', 'admin_post_codcw_meta_check', 'admin_post_codcw_meta_test', 'wp_enqueue_scripts' ) as $hook ) {
			$this->assertArrayHasKey( $hook, WPStub::$actions, $hook );
		}
	}

	public function test_the_confirmation_hook_fires_once_when_the_buyer_confirms_after_the_order_is_saved() {
		$fired = array();
		add_action(
			'codcw_order_confirmed',
			function ( $order ) use ( &$fired ) {
				$fired[] = array( $order->get_id(), $order->saved, $order->get_meta( '_codcw_state' ) );
			}
		);
		$o = $this->sent_order();
		$this->buyer_replies( '1' );
		$this->assertSame( array( array( 7, 1, 'confirmed' ) ), $fired, 'fired with the order already saved in the confirmed state' );
		$this->buyer_replies( '1' );
		$this->buyer_replies( 'A' );
		$this->buyer_replies( '2' );
		$this->assertCount( 1, $fired, 'a repeated 1, a slot answer or a cancel is not a confirmation' );
		$this->assertSame( 'cancelled', $o->get_status() );
	}

	public function test_the_hook_does_not_fire_for_cancel_address_change_or_free_text() {
		$fired = 0;
		add_action( 'codcw_order_confirmed', function () use ( &$fired ) { ++$fired; } );
		$this->sent_order( 7 );
		$this->buyer_replies( '2', 7 );
		$this->sent_order( 8 );
		$this->buyer_replies( '3', 8 );
		$this->sent_order( 9 );
		$this->buyer_replies( 'hello', 9 );
		$this->assertSame( 0, $fired );
	}

	public function test_uninstall_removes_the_options_the_table_the_jobs_and_the_order_meta() {
		WPStub::$options += array( 'codcw_meta' => array( 'access_token' => 'x' ), 'codcw_meta_check' => array(), 'codcw_meta_test' => array(), 'codcw_meta_db' => '1', 'other_plugin' => 'keep' );
		WPStub::$as      = array( array( 1, 'codcw_meta_send', array( 1 ), 'codcw-meta' ), array( 1, 'other_hook', array(), '' ) );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'takeed-cod-order-confirmation/takeed-cod-order-confirmation.php' );
		}
		$GLOBALS['wpdb']->queries = array();
		include dirname( __DIR__ ) . '/takeed-cod-order-confirmation/uninstall.php';
		foreach ( array( 'codcw_meta', 'codcw_meta_check', 'codcw_meta_test', 'codcw_meta_db', 'codcw_settings' ) as $opt ) {
			$this->assertArrayNotHasKey( $opt, WPStub::$options, $opt );
		}
		$this->assertSame( 'keep', WPStub::$options['other_plugin'] );
		$this->assertSame( array( 'other_hook' ), array_column( WPStub::$as, 1 ), 'only our jobs are removed' );
		$sql = implode( "\n", $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS `wp_codcw_meta_events`', $sql );
		$this->assertStringContainsString( "DELETE FROM wp_postmeta WHERE meta_key LIKE '\\\\_codcw\\\\_meta\\\\_%'", $sql );
		$this->assertStringNotContainsString( 'DELETE FROM wp_options WHERE option_name LIKE \'codcw_meta', $sql );
	}
}
