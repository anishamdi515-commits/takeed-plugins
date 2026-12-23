<?php
final class PluginTest extends TAKRG_TestCase {

	private function php_files() {
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/takeed-refusal-guard', FilesystemIterator::SKIP_DOTS ) );
		$files = array();
		foreach ( $it as $f ) {
			if ( 'php' === $f->getExtension() ) {
				$files[] = $f->getPathname();
			}
		}
		return $files;
	}

	public function test_hpos_and_blocks_compatibility_is_declared() {
		foreach ( WPStub::$boot['before_woocommerce_init'] as $cb ) {
			$cb();
		}
		$this->assertTrue( \Automattic\WooCommerce\Utilities\FeaturesUtil::$declared['custom_order_tables'] );
		$this->assertTrue( \Automattic\WooCommerce\Utilities\FeaturesUtil::$declared['cart_checkout_blocks'] );
	}

	public function test_boot_registers_all_hooks_when_woocommerce_is_active() {
		WPStub::$actions = WPStub::$filters = array();
		TAKRG_Plugin::boot();
		$all = array_keys( WPStub::$actions + WPStub::$filters );
		foreach ( array( 'init', 'wc_order_statuses', 'woocommerce_order_status_changed', 'woocommerce_available_payment_gateways', 'admin_menu', 'wp_privacy_personal_data_exporters', 'wp_privacy_personal_data_erasers', 'manage_woocommerce_page_wc-orders_columns', 'manage_edit-shop_order_columns' ) as $h ) {
			$this->assertContains( $h, $all, $h );
		}
	}

	public function test_header_follows_wordpress_org_rules() {
		$head = file_get_contents( dirname( __DIR__ ) . '/takeed-refusal-guard/takeed-refusal-guard.php' );
		$this->assertStringContainsString( 'Plugin Name:       Takeed Refusal Guard for WooCommerce', $head );
		$this->assertStringContainsString( 'Requires Plugins:  woocommerce', $head );
		$this->assertStringContainsString( 'Text Domain:       takeed-refusal-guard', $head );
		$this->assertStringContainsString( 'License:           GPL-2.0-or-later', $head );
		$this->assertStringContainsString( 'Author URI:        https://profiles.wordpress.org/anishamdi/', $head );
		$this->assertStringNotContainsString( 'anis-automatisation.com', $head, 'that address answers 404' );
		$this->assertStringNotContainsString( 'Plugin URI:', $head, 'no Plugin URI: it must not equal the Author URI and must answer 200' );
	}

	public function test_everything_is_prefixed() {
		foreach ( $this->php_files() as $file ) {
			$src = file_get_contents( $file );
			preg_match_all( '/^(?:final\s+)?class\s+(\w+)/m', $src, $c );
			foreach ( $c[1] as $name ) {
				$this->assertStringStartsWith( 'TAKRG_', $name, "$file class $name" );
			}
			preg_match_all( '/^function\s+(\w+)/m', $src, $f );
			foreach ( $f[1] as $name ) {
				$this->assertStringStartsWith( 'takrg_', $name, "$file function $name" );
			}
			preg_match_all( "/(?:add_action|add_filter|do_action|apply_filters)\(\s*'([^']+)'/", $src, $h );
			foreach ( $h[1] as $hook ) {
				$own = 0 === strpos( $hook, 'takrg_' );
				$wp  = 1 === preg_match( '/^(init|admin_menu|admin_init|admin_enqueue_scripts|admin_notices|rest_request_before_callbacks|plugins_loaded|wp_enqueue_scripts|before_woocommerce_init|wc_order_statuses|woocommerce_|wp_privacy_|manage_|bulk_actions-|handle_bulk_actions-|option_page_capability_takrg|admin_post_takrg_)/', $hook );
				$this->assertTrue( $own || $wp, "$file hook $hook is neither ours nor a known core hook" );
			}
		}
	}

	public function test_every_translation_call_uses_the_plugin_text_domain() {
		foreach ( $this->php_files() as $file ) {
			preg_match_all( "/\b(?:__|_e|_x|_n|_n_noop|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\((?:[^()]|\([^()]*\))*?'([a-z0-9-]+)'\s*\)/s", file_get_contents( $file ), $m );
			foreach ( $m[1] as $domain ) {
				$this->assertSame( 'takeed-refusal-guard', $domain, $file );
			}
		}
	}

	public function test_no_external_calls_no_tracking() {
		foreach ( $this->php_files() as $file ) {
			$this->assertDoesNotMatchRegularExpression( '/wp_remote_|curl_init|wp_safe_remote|file_get_contents\(\s*[\'"]https?:|fsockopen|stream_context_create|<script|wp_enqueue_script\(|wp_register_script/i', file_get_contents( $file ), $file );
		}
	}

	public function test_every_php_file_has_the_direct_access_guard() {
		foreach ( $this->php_files() as $file ) {
			$this->assertMatchesRegularExpression( "/defined\( '(ABSPATH|WP_UNINSTALL_PLUGIN)' \) \|\| exit;/", file_get_contents( $file ), $file );
		}
	}

	public function test_no_bundled_translation_binaries_only_the_pot() {
		$lang = dirname( __DIR__ ) . '/takeed-refusal-guard/languages';
		$this->assertSame( array( 'takeed-refusal-guard.pot' ), array_values( array_diff( scandir( $lang ), array( '.', '..' ) ) ) );
	}

	public function test_uninstall_leaves_no_table_and_no_options() {
		$this->refuse();
		WPStub::$options['takrg_settings'] = array( 'action' => 'hide' );
		$this->assertTrue( $GLOBALS['wpdb']->table_exists( 'wp_takrg_refusals' ) );
		define( 'WP_UNINSTALL_PLUGIN', 'takeed-refusal-guard/takeed-refusal-guard.php' );
		require dirname( __DIR__ ) . '/takeed-refusal-guard/uninstall.php';
		$this->assertFalse( $GLOBALS['wpdb']->table_exists( 'wp_takrg_refusals' ) );
		$this->assertArrayNotHasKey( 'takrg_settings', WPStub::$options );
		$this->assertArrayNotHasKey( 'takrg_db_version', WPStub::$options );
		foreach ( array_keys( WPStub::$options ) as $k ) {
			$this->assertStringStartsNotWith( 'takrg', $k );
		}
	}
}
