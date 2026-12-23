<?php
final class PluginTest extends Takpm_TestCase {

	private function plugin_dir() {
		return dirname( __DIR__ ) . '/takeed-payment-monitor';
	}

	public function test_the_plugin_declares_hpos_and_block_checkout_compatibility() {
		$this->assertArrayHasKey( 'before_woocommerce_init', WPStub::$boot );
		foreach ( WPStub::$boot['before_woocommerce_init'] as $cb ) {
			$cb();
		}
		$this->assertSame( array( 'custom_order_tables' => true, 'cart_checkout_blocks' => true ), \Automattic\WooCommerce\Utilities\FeaturesUtil::$declared );
	}

	public function test_the_plugin_boots_on_plugins_loaded() {
		$this->assertContains( array( 'Takpm_Plugin', 'boot' ), WPStub::$boot['plugins_loaded'] );
	}

	public function test_boot_installs_a_missing_table_and_registers_everything() {
		$GLOBALS['wpdb']->pdo->exec( 'DROP TABLE wp_takpm_findings' );
		delete_option( 'takpm_db_version' );
		Takpm_Plugin::boot();
		$this->assertTrue( $GLOBALS['wpdb']->table_exists( 'wp_takpm_findings' ) );
		$this->assertArrayHasKey( 'admin_menu', WPStub::$actions );
		$this->assertCount( 1, $this->scheduled( 'takpm_scan_start' ) );
	}

	public function test_activation_creates_the_table_and_deactivation_removes_the_actions() {
		$GLOBALS['wpdb']->pdo->exec( 'DROP TABLE wp_takpm_findings' );
		Takpm_Plugin::activate();
		$this->assertTrue( $GLOBALS['wpdb']->table_exists( 'wp_takpm_findings' ) );
		$this->found( 'paid_not_processed', 1 );
		Takpm_Scheduler::ensure();
		Takpm_Plugin::deactivate();
		$this->assertSame( array(), WPStub::$as );
		$this->assertCount( 1, $this->findings(), 'the findings stay for a later activation' );
	}

	public function test_the_plugin_header() {
		$head = file_get_contents( $this->plugin_dir() . '/takeed-payment-monitor.php' );
		foreach ( array(
			'Plugin Name:       Takeed Payment Monitor for WooCommerce',
			'Requires at least: 6.5',
			'Requires PHP:      7.4',
			'Requires Plugins:  woocommerce',
			'Text Domain:       takeed-payment-monitor',
			'Domain Path:       /languages',
			'License:           GPL-2.0-or-later',
			'Author URI:        https://profiles.wordpress.org/anishamdi/',
		) as $line ) {
			$this->assertStringContainsString( $line, $head );
		}
		$this->assertStringNotContainsString( 'Plugin URI', $head, 'WordPress.org rejects a Plugin URI equal to the Author URI' );
		$this->assertSame( '1.2.0', TAKPM_VERSION );
	}

	public function test_every_text_uses_the_plugin_text_domain_and_the_prefix_is_takpm() {
		$files = array_merge( glob( $this->plugin_dir() . '/*.php' ), glob( $this->plugin_dir() . '/includes/*.php' ) );
		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$code = file_get_contents( $file );
			preg_match_all( "/\b(?:__|_e|_x|_n|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*?'([a-z0-9-]+)'\s*\)/", $code, $m );
			foreach ( $m[1] as $domain ) {
				$this->assertSame( 'takeed-payment-monitor', $domain, basename( $file ) );
			}
			preg_match_all( '/^(?:final )?class (\w+)/m', $code, $classes );
			foreach ( $classes[1] as $class ) {
				$this->assertStringStartsWith( 'Takpm_', $class, basename( $file ) );
			}
		}
	}

	public function test_the_plugin_makes_no_external_request_and_runs_no_shell() {
		$files = array_merge( glob( $this->plugin_dir() . '/*.php' ), glob( $this->plugin_dir() . '/includes/*.php' ) );
		foreach ( $files as $file ) {
			$code = file_get_contents( $file );
			$code = preg_replace( '#/\*.*?\*/#s', '', $code ); // comments
			$code = preg_replace( '#^\s*//.*$#m', '', $code );
			foreach ( array( 'wp_remote_', 'wp_safe_remote_', 'curl_', 'fsockopen', 'stream_socket_client', 'file_get_contents( \'http', 'WP_Http', 'exec(', 'shell_exec', 'system(', 'passthru', 'proc_open', 'popen(', 'eval(' ) as $bad ) {
				$this->assertStringNotContainsString( $bad, $code, basename( $file ) . ' uses ' . $bad );
			}
			// No URL in code except the order screen address built with admin_url().
			$this->assertDoesNotMatchRegularExpression( '#https?://#', preg_replace( '#^\s*(\*|//).*$#m', '', $code ), basename( $file ) . ' has a URL' );
		}
	}

	public function test_the_plugin_never_calls_an_order_writer() {
		$files = array_merge( glob( $this->plugin_dir() . '/includes/*.php' ) );
		$writers = array( 'update_status', 'set_status', 'payment_complete', 'wc_create_refund', 'add_order_note', '->save(', '->delete(', 'set_transaction_id', 'wc_update_order', 'wc_reduce_stock', 'wc_increase_stock', 'wc_maybe_reduce', 'update_meta_data', 'update_post_meta', 'wp_update_post', 'wp_delete_post', 'wp_trash_post', 'set_date_paid' );
		foreach ( $files as $file ) {
			$code = preg_replace( '#/\*.*?\*/#s', '', file_get_contents( $file ) );
			$code = preg_replace( '#^\s*//.*$#m', '', $code );
			foreach ( $writers as $bad ) {
				$this->assertStringNotContainsString( $bad, $code, basename( $file ) . ' contains ' . $bad );
			}
		}
	}

	public function test_uninstall_removes_only_our_table_options_and_actions() {
		// Other plugins' data.
		$GLOBALS['wpdb']->pdo->exec( 'CREATE TABLE wp_other (id INTEGER)' );
		WPStub::$options += array( 'woocommerce_currency' => 'USD', 'takeos_settings' => array( 'a' => 1 ), 'blogname' => 'Test Shop' );
		// Ours.
		$this->found( 'paid_not_processed', 1 );
		update_option( 'takpm_settings', array( 'delay_minutes' => 45 ) );
		update_option( 'takpm_scan', array( 'status' => 'idle' ) );
		update_option( 'takpm_scan_interval', 900 );
		update_option( 'takpm_digest_last', 5 );
		Takpm_Scheduler::ensure();
		as_schedule_single_action( 1, 'woocommerce_cancel_unpaid_orders', array(), '' );

		define( 'WP_UNINSTALL_PLUGIN', 'takeed-payment-monitor/takeed-payment-monitor.php' );
		require $this->plugin_dir() . '/uninstall.php';

		$this->assertFalse( $GLOBALS['wpdb']->table_exists( 'wp_takpm_findings' ), 'our table is dropped' );
		$this->assertTrue( $GLOBALS['wpdb']->table_exists( 'wp_other' ), 'another table stays' );
		foreach ( array_keys( WPStub::$options ) as $name ) {
			$this->assertStringStartsNotWith( 'takpm_', $name );
		}
		foreach ( array( 'woocommerce_currency', 'takeos_settings', 'blogname' ) as $kept ) {
			$this->assertArrayHasKey( $kept, WPStub::$options );
		}
		$this->assertSame( array( 'woocommerce_cancel_unpaid_orders' ), array_column( WPStub::$as, 'hook' ), 'only our actions are removed' );
	}
}
