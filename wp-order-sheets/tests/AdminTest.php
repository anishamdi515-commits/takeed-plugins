<?php
/**
 * Settings, admin forms, plugin bootstrap and uninstall.
 */
class AdminTest extends Takeos_TestCase {

	public static function endpoints() {
		return array(
			'personal'      => array( 'https://script.google.com/macros/s/AKfycbx_abc-DEF123456/exec', true ),
			'workspace'     => array( 'https://script.google.com/a/macros/example.com/s/AKfycbx_abc-DEF123456/exec', true ),
			'query removed' => array( 'https://script.google.com/macros/s/AKfycbx_abc-DEF123456/exec?x=1', true ),
			'dev url'       => array( 'https://script.google.com/macros/s/AKfycbx_abc-DEF123456/dev', false ),
			'http'          => array( 'http://script.google.com/macros/s/AKfycbx_abc-DEF123456/exec', false ),
			'other host'    => array( 'https://script.google.com.evil.example/macros/s/AKfycbx_abc-DEF123456/exec', false ),
			'editor url'    => array( 'https://script.google.com/home/projects/1abc/edit', false ),
			'empty'         => array( '', false ),
			'script tag'    => array( 'https://script.google.com/macros/s/<script>/exec', false ),
		);
	}

	/**
	 * @dataProvider endpoints
	 */
	public function test_endpoint_validation( $url, $ok ) {
		$clean = Takeos_Settings::sanitize_endpoint( $url );
		$this->assertSame( $ok, '' !== $clean );
		if ( $ok ) {
			$this->assertStringEndsWith( '/exec', $clean );
		}
	}

	public function test_sheet_names() {
		$this->assertSame( 'Orders', Takeos_Settings::sanitize_sheet( '' ) );
		$this->assertSame( 'COD orders', Takeos_Settings::sanitize_sheet( ' COD orders ' ) );
		$this->assertSame( 'a b', Takeos_Settings::sanitize_sheet( 'a/b' ) );
		$this->assertSame( 'طلبات', Takeos_Settings::sanitize_sheet( 'طلبات' ) );
		$this->assertSame( 90, mb_strlen( Takeos_Settings::sanitize_sheet( str_repeat( 'x', 200 ) ) ) );
	}

	public function test_secret_is_created_once_and_kept() {
		$a = Takeos_Settings::ensure_secret();
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{48}$/', $a );
		$this->assertSame( $a, Takeos_Settings::ensure_secret() );
		$this->assertSame( $a, Takeos_Settings::get( 'secret' ) );
	}

	public function test_activation_creates_the_secret_and_the_table() {
		Takeos_Plugin::activate();
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{48}$/', WPStub::$options['takeos_settings']['secret'] );
		$this->assertTrue( $GLOBALS['wpdb']->table_exists( 'wp_takeos_queue' ) );
	}

	public function test_columns_sanitize_puts_order_id_first_and_drops_unknown() {
		$this->assertSame( array( 'order_id', 'phone', 'total' ), Takeos_Columns::sanitize( array( 'phone', 'nope', 'total', 'phone', 'order_id' ) ) );
		$this->assertSame( array( 'order_id' ), Takeos_Columns::sanitize( 'garbage' ) );
	}

	public function test_default_columns_are_the_14_built_in_ones() {
		$this->assertCount( 14, Takeos_Columns::default_keys() );
		$this->assertSame( Takeos_Columns::default_keys(), array_keys( Takeos_Columns::all() ) );
		$this->assertSame( Takeos_Columns::default_keys(), Takeos_Columns::selected() );
	}

	public function test_hpos_and_blocks_compatibility_declared() {
		foreach ( WPStub::$boot['before_woocommerce_init'] as $cb ) {
			$cb();
		}
		$this->assertSame( array( 'custom_order_tables' => true, 'cart_checkout_blocks' => true ), \Automattic\WooCommerce\Utilities\FeaturesUtil::$declared );
	}

	public function test_boot_registers_the_background_jobs_and_the_watchdog() {
		WPStub::$actions = array();
		Takeos_Plugin::boot();
		foreach ( array( 'takeos_process_queue', 'takeos_backfill_batch', 'takeos_watchdog', 'admin_menu', 'woocommerce_new_order', 'admin_post_takeos_save_setup', 'wp_ajax_takeos_backfill_status' ) as $hook ) {
			$this->assertArrayHasKey( $hook, WPStub::$actions, $hook );
		}
		$watch = $this->scheduled( 'takeos_watchdog' );
		$this->assertCount( 1, $watch );
		$this->assertSame( 600, $watch[0]['recurring'] );
		Takeos_Scheduler::ensure_watchdog();
		$this->assertCount( 1, $this->scheduled( 'takeos_watchdog' ), 'only once' );
	}

	public function test_deactivation_unschedules_everything() {
		as_schedule_single_action( 1, 'takeos_process_queue', array(), 'takeos' );
		as_schedule_single_action( 1, 'takeos_backfill_batch', array(), 'takeos' );
		as_schedule_recurring_action( 1, 600, 'takeos_watchdog', array(), 'takeos' );
		as_schedule_single_action( 1, 'other_plugin', array(), 'x' );
		Takeos_Plugin::deactivate();
		$this->assertSame( array( 'other_plugin' ), array_column( WPStub::$as, 'hook' ) );
	}

	public function test_save_setup_stores_a_valid_address() {
		$url = $this->post( 'save_setup', array( 'takeos_endpoint' => self::ENDPOINT, 'takeos_sheet' => 'Ventes' ) );
		$this->assertStringContainsString( 'takeos_msg=saved', $url );
		$this->assertSame( self::ENDPOINT, Takeos_Settings::get( 'endpoint' ) );
		$this->assertSame( 'Ventes', Takeos_Settings::get( 'sheet' ) );
	}

	public function test_save_setup_refuses_another_address() {
		$this->connect();
		$url = $this->post( 'save_setup', array( 'takeos_endpoint' => 'https://example.com/hook', 'takeos_sheet' => 'Orders' ) );
		$this->assertStringContainsString( 'takeos_msg=bad_url', $url );
		$this->assertSame( self::ENDPOINT, Takeos_Settings::get( 'endpoint' ), 'the old address is kept' );
	}

	public function test_save_setup_schedules_waiting_rows() {
		Takeos_Queue::enqueue( 101, 'created' );
		WPStub::$as = array();
		$this->post( 'save_setup', array( 'takeos_endpoint' => self::ENDPOINT ) );
		$this->assertNotEmpty( $this->scheduled( 'takeos_process_queue' ) );
	}

	public function test_forms_need_the_nonce() {
		$this->expectException( Takeos_Die::class );
		$this->post( 'save_setup', array( 'takeos_endpoint' => self::ENDPOINT ), false );
	}

	public function test_forms_need_manage_woocommerce() {
		WPStub::$caps = array();
		$this->expectException( Takeos_Die::class );
		$this->post( 'resend_all' );
	}

	public function test_new_secret_replaces_the_secret() {
		$this->connect();
		$this->post( 'new_secret' );
		$this->assertNotSame( self::SECRET, Takeos_Settings::get( 'secret' ) );
		$this->assertSame( 48, strlen( Takeos_Settings::get( 'secret' ) ) );
	}

	public function test_send_test_button() {
		$this->connect();
		WPStub::ok_sheet();
		$this->assertStringContainsString( 'takeos_msg=test_ok', $this->post( 'send_test' ) );
		WPStub::answer( 503 );
		$url = $this->post( 'send_test' );
		$this->assertStringContainsString( 'takeos_msg=test_fail', $url );
		$this->assertStringContainsString( 'takeos_detail=', $url );
	}

	public function test_test_connection_button() {
		$this->connect();
		WPStub::answer( 200, '{"ok":true,"ids":[]}' );
		$this->assertStringContainsString( 'takeos_msg=conn_ok', $this->post( 'test_connection' ) );
		WPStub::answer( 200, '{"ok":false,"error":"bad_signature"}' );
		$url = $this->post( 'test_connection' );
		$this->assertStringContainsString( 'takeos_msg=conn_fail', $url );
		$this->assertStringContainsString( 'takeos_detail=', $url );
	}

	public function test_test_connection_needs_the_nonce_and_the_capability() {
		try {
			$this->post( 'test_connection', array(), false );
			$this->fail( 'nonce not checked' );
		} catch ( Takeos_Die $e ) {
			$this->assertSame( 'bad nonce', $e->getMessage() );
		}
		WPStub::$caps = array();
		$this->expectException( Takeos_Die::class );
		$this->post( 'test_connection' );
	}

	public function test_connection_failure_is_shown_in_the_admin() {
		$_GET = array( 'tab' => 'setup', 'takeos_msg' => 'conn_fail', 'takeos_detail' => 'The script refused the rows: wrong secret.' );
		$this->connect();
		ob_start();
		Takeos_Admin::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'The connection test failed.', $html );
		$this->assertStringContainsString( 'wrong secret', $html );
		$this->assertStringContainsString( 'value="takeos_test_connection"', $html );
	}

	public function test_save_columns() {
		$this->post( 'save_columns', array( 'takeos_columns' => array( 'order_id', 'cod_amount', 'phone' ) ) );
		$this->assertSame( array( 'order_id', 'cod_amount', 'phone' ), Takeos_Columns::selected() );
	}

	public function test_resend_buttons() {
		$this->connect();
		$id = $this->queued();
		for ( $i = 0; $i < 8; $i++ ) {
			Takeos_Queue::mark_retry( Takeos_Queue::get( $id ), 'HTTP 503' );
		}
		$this->post( 'resend', array( 'id' => $id ) );
		$this->assertSame( 'pending', $this->row( $id )['status'] );
		for ( $i = 0; $i < 8; $i++ ) {
			Takeos_Queue::mark_retry( Takeos_Queue::get( $id ), 'HTTP 503' );
		}
		$this->post( 'resend_all' );
		$this->assertSame( 'pending', $this->row( $id )['status'] );
	}

	public function test_backfill_buttons() {
		WPStub::$query = array( 1, 2 );
		$this->assertStringContainsString( 'takeos_msg=backfill', $this->post( 'backfill_start', array( 'takeos_from' => '2025-01-01', 'takeos_to' => '2025-01-31', 'takeos_statuses' => array( 'wc-completed' ) ) ) );
		$this->assertSame( 'running', Takeos_Backfill::state()['status'] );
		$this->post( 'backfill_cancel' );
		$this->assertSame( 'cancelled', Takeos_Backfill::state()['status'] );
		$this->post( 'backfill_resume' );
		$this->assertSame( 'running', Takeos_Backfill::state()['status'] );
		$this->assertStringContainsString( 'backfill_error', $this->post( 'backfill_start', array( 'takeos_from' => '2025-02-01', 'takeos_to' => '2025-01-01' ) ) );
	}

	public function test_ajax_progress() {
		WPStub::$query = array( 1, 2, 3, 4 );
		Takeos_Backfill::start( '', '', array() );
		$_REQUEST = array( '_ajax_nonce' => 'nonce-takeos_backfill_status' );
		try {
			Takeos_Admin::ajax_backfill_status();
		} catch ( Takeos_Redirect $e ) {
			unset( $e );
		}
		$this->assertTrue( WPStub::$json['success'] );
		$this->assertSame( 'running', WPStub::$json['data']['status'] );
		$this->assertSame( '0 of 4 orders queued', WPStub::$json['data']['text'] );
	}

	public function test_script_code_has_the_secret_on_its_first_line() {
		$this->connect();
		$code = Takeos_Admin::script_code();
		$this->assertStringStartsWith( "var TAKEOS_SECRET = '" . self::SECRET . "';", $code );
		$this->assertStringContainsString( 'function doPost(e)', $code );
		$this->assertStringNotContainsString( 'PASTE-YOUR-SECRET-HERE', $code );
	}

	/**
	 * @dataProvider tabs
	 */
	public function test_every_tab_renders( $tab, $needle ) {
		$this->connect();
		$id = $this->queued();
		for ( $i = 0; $i < 8; $i++ ) {
			Takeos_Queue::mark_retry( Takeos_Queue::get( $id ), 'HTTP 503' );
		}
		WPStub::$query = array( 101 );
		Takeos_Backfill::start( '', '', array() );
		$_GET = array( 'tab' => $tab, 'takeos_msg' => 'saved' );
		ob_start();
		Takeos_Admin::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( $needle, $html );
		$this->assertStringContainsString( 'Settings saved.', $html );
	}

	public static function tabs() {
		return array(
			'setup'    => array( 'setup', 'id="takeos-code"' ),
			'columns'  => array( 'columns', 'name="takeos_columns[]"' ),
			'log'      => array( 'log', 'takeos_resend' ),
			'backfill' => array( 'backfill', '<progress' ),
			'unknown'  => array( 'nope', 'takeos-health' ),
		);
	}

	public function test_health_box_counts() {
		$this->connect();
		$a = $this->queued( 101 );
		$this->queued( 102 );
		for ( $i = 0; $i < 8; $i++ ) {
			Takeos_Queue::mark_retry( Takeos_Queue::get( $a ), 'HTTP 503' );
		}
		ob_start();
		Takeos_Admin::render();
		$html = ob_get_clean();
		$this->assertMatchesRegularExpression( '#class="takeos-queue-size">1<#', $html );
		$this->assertMatchesRegularExpression( '#class="takeos-failed-count">1 #', $html );
		$this->assertStringContainsString( 'class="takeos-last-success">never<', $html );
	}

	public function test_render_needs_the_capability() {
		WPStub::$caps = array();
		$this->expectException( Takeos_Die::class );
		Takeos_Admin::render();
	}

	public function test_assets_only_on_the_plugin_page() {
		Takeos_Admin::assets( 'edit.php' );
		$this->assertSame( array(), $this->fired( 'enqueue_script' ) );
		Takeos_Admin::assets( 'woocommerce_page_takeos-sync' );
		$this->assertCount( 1, $this->fired( 'enqueue_script' ) );
		$this->assertSame( 'takeosAdmin', $this->fired( 'localize' )[0][1][1] );
	}

	public function test_uninstall_removes_options_table_and_actions() {
		$this->connect();
		update_option( 'takeos_backfill', array( 'status' => 'done' ) );
		update_option( 'takeos_last_success', 1 );
		update_option( 'takeos_last_error', array() );
		as_schedule_single_action( 1, 'takeos_process_queue', array(), 'takeos' );
		as_schedule_recurring_action( 1, 600, 'takeos_watchdog', array(), 'takeos' );
		define( 'WP_UNINSTALL_PLUGIN', true );
		require dirname( __DIR__ ) . '/takeed-order-sheet-sync/uninstall.php';
		$this->assertFalse( $GLOBALS['wpdb']->table_exists( 'wp_takeos_queue' ) );
		$this->assertSame( array(), array_filter( array_keys( WPStub::$options ), function ( $k ) { return 0 === strpos( $k, 'takeos_' ); } ) );
		$this->assertSame( array(), WPStub::$as );
	}
}
