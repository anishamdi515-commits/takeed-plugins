<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Meta_Admin;
use WPStub;

require_once __DIR__ . '/MetaTestCase.php';

final class MetaAdminTest extends MetaTestCase {

	private function page() {
		ob_start();
		$this->admin->render_page();
		return ob_get_clean();
	}

	public function test_registers_a_woocommerce_submenu_and_the_two_buttons() {
		$this->admin->register();
		$this->admin->add_page();
		$this->assertSame( 'woocommerce', WPStub::$pages['codcw-meta-signal']['parent'] );
		$this->assertSame( 'manage_woocommerce', WPStub::$pages['codcw-meta-signal']['cap'] );
		$this->assertArrayHasKey( 'admin_post_codcw_meta_check', WPStub::$actions );
		$this->assertArrayHasKey( 'admin_post_codcw_meta_test', WPStub::$actions );
		$this->assertSame( 'https://shop.test/wp-admin/admin.php?page=codcw-meta-signal', Meta_Admin::page_url() );
	}

	public function test_page_needs_the_capability() {
		WPStub::$caps = array();
		$this->expectException( \RuntimeException::class );
		try {
			$this->admin->render_page();
		} finally {
			$this->assertSame( 403, WPStub::$die[1]['response'] );
		}
	}

	public function test_page_never_echoes_the_token_and_escapes_everything() {
		$this->set_meta( 'pixel_id', '"><script>x</script>' );
		WPStub::$options['codcw_meta_check'] = array( 'ok' => false, 'message' => '<b>bad</b> ' . self::TOKEN, 'time' => 1700000000 );
		$html = $this->page();
		$this->assertStringNotContainsString( self::TOKEN, $html );
		$this->assertStringNotContainsString( '<script>x', $html );
		$this->assertStringNotContainsString( '<b>bad', $html );
		$this->assertStringContainsString( '(saved)', $html );
		$this->assertStringContainsString( 'name="codcw_meta[access_token]" value=""', $html );
		$this->assertStringContainsString( 'type="password"', $html );
		$this->assertStringContainsString( 'name="option_page" value="codcw_meta"', $html );
	}

	public function test_opening_the_page_never_calls_meta() {
		$this->page();
		$this->assertSame( array(), WPStub::$http, 'no request on page load' );
	}

	public function test_off_by_default() {
		WPStub::$options = array();
		$html            = $this->page();
		$this->assertDoesNotMatchRegularExpression( '/name="codcw_meta\[enabled\]"[^>]*checked/', $html );
		$this->assertStringContainsString( 'Not checked yet', $html );
	}

	public function test_token_status_is_green_or_red_with_words_not_only_colour() {
		WPStub::$options['codcw_meta_check'] = array( 'ok' => true, 'message' => 'Dataset 1 (Shop)', 'time' => 1700000000 );
		$html = $this->page();
		$this->assertStringContainsString( 'color:#007017', $html );
		$this->assertStringContainsString( 'Token accepted by Meta', $html );
		$this->assertStringContainsString( 'Dataset 1 (Shop)', $html );
		$this->assertStringContainsString( '2023-11-14 22:13', $html );
		WPStub::$options['codcw_meta_check'] = array( 'ok' => false, 'message' => 'HTTP 400 code 190', 'time' => 1700000000 );
		$html = $this->page();
		$this->assertStringContainsString( 'color:#b32d2e', $html );
		$this->assertStringContainsString( 'Token not accepted', $html );
	}

	public function test_both_buttons_are_forms_with_a_nonce_and_the_right_action() {
		$html = $this->page();
		$this->assertSame( 2, substr_count( $html, 'admin-post.php' ) );
		$this->assertStringContainsString( 'name="action" value="codcw_meta_check"', $html );
		$this->assertStringContainsString( 'name="action" value="codcw_meta_test"', $html );
		$this->assertSame( 3, substr_count( $html, 'name="_wpnonce"' ), 'settings form + two buttons' );
		$this->assertStringContainsString( 'name="test_event_code"', $html );
	}

	public function test_the_layout_is_rtl_safe() {
		$html = $this->page();
		$this->assertDoesNotMatchRegularExpression( '/(margin|padding|border|float|text-align|left|right)[a-z-]*\s*:\s*[^;"]*\b(left|right)\b/i', $html );
		$this->assertDoesNotMatchRegularExpression( '/style="[^"]*\b(margin|padding)-(left|right)/i', $html );
		$this->assertStringContainsString( 'dir="ltr"', $html, 'IDs, times and order numbers stay left-to-right inside an RTL page' );
	}

	/* ---- buttons ---- */

	public function test_buttons_need_the_capability_and_a_valid_nonce() {
		$_POST['_wpnonce'] = 'wrong';
		try {
			$this->admin->authorize( 'codcw_meta_check' );
			$this->fail( 'a wrong nonce must die' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'nonce', $e->getMessage() );
		}
		$_POST['_wpnonce'] = WPStub::$nonce_ok;
		$this->admin->authorize( 'codcw_meta_check' );
		WPStub::$caps = array();
		try {
			$this->admin->authorize( 'codcw_meta_check' );
			$this->fail( 'no capability must die' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 403, WPStub::$die[1]['response'] );
		}
		$this->assertSame( array(), WPStub::$http, 'nothing was sent' );
		unset( $_POST['_wpnonce'] );
	}

	public function test_check_token_calls_meta_once_and_keeps_the_answer() {
		$this->queue_http( array( 'response' => array( 'code' => 200 ), 'body' => '{"id":"' . self::PIXEL . '","name":"Shop"}' ) );
		$r = $this->admin->run_check();
		$this->assertTrue( $r['ok'] );
		$this->assertCount( 1, WPStub::$http );
		$this->assertSame( 'GET', WPStub::$http[0]['method'] );
		$this->assertTrue( WPStub::$options['codcw_meta_check']['ok'] );
		$this->assertStringContainsString( 'Shop', WPStub::$options['codcw_meta_check']['message'] );
	}

	public function test_check_token_without_credentials_does_not_call_meta() {
		$this->set_meta( 'access_token', '' );
		$r = $this->admin->run_check();
		$this->assertFalse( $r['ok'] );
		$this->assertSame( array(), WPStub::$http );
		$this->assertStringContainsString( 'Save the dataset ID', $r['message'] );
	}

	public function test_test_event_uses_the_test_code_and_only_made_up_hashed_data() {
		$this->queue_http( $this->ok_response( 'TST1' ) );
		$r = $this->admin->run_test( ' te-st 12345 <b> ' );
		$this->assertTrue( $r['ok'] );
		$call = WPStub::$http[0];
		$this->assertStringEndsWith( '/' . self::PIXEL . '/events', $call['url'] );
		$this->assertSame( 'test12345b', strtolower( $call['args']['body']['test_event_code'] ) );
		$event = json_decode( $call['args']['body']['data'], true )[0];
		$this->assertSame( 'Purchase', $event['event_name'] );
		$this->assertSame( 99.0, (float) $event['custom_data']['value'] );
		$this->assertArrayHasKey( 'test_event_code', $call['args']['body'], 'a test event always carries the test code' );
		$this->assertSame( array( hash( 'sha256', 'test@example.com' ) ), $event['user_data']['em'] );
		$this->assertSame( array( hash( 'sha256', '21600000000' ) ), $event['user_data']['ph'] );
		$this->assertStringNotContainsString( 'test@example.com', $call['args']['body']['data'] );
		$this->assertTrue( WPStub::$options['codcw_meta_test']['ok'] );
		$row = $this->rows()[0];
		$this->assertSame( 'test', $row['stage'] );
		$this->assertSame( 'sent', $row['status'] );
		$this->assertSame( '0', (string) $row['order_id'] );
	}

	public function test_check_token_code_100_is_not_conclusive_and_not_a_failure() {
		$this->queue_http( $this->error_response( 400, 100, '(#100) Missing Permission' ) );
		$r = $this->admin->run_check();
		$this->assertFalse( $r['ok'] );
		$this->assertTrue( $r['inconclusive'] );
		$this->assertSame( 'Meta did not allow reading the dataset with this token. This is normal for a Conversions API token. Use Send test event with your test code to verify.', $r['message'] );
		$html = $this->page();
		$this->assertStringContainsString( 'Not conclusive', $html );
		$this->assertStringNotContainsString( 'Token not accepted', $html );
	}

	public function test_check_token_code_190_stays_an_invalid_token() {
		$this->queue_http( $this->error_response( 401, 190, 'Invalid OAuth access token' ) );
		$r = $this->admin->run_check();
		$this->assertFalse( $r['ok'] );
		$this->assertArrayNotHasKey( 'inconclusive', $r );
		$this->assertStringContainsString( 'Token not accepted', $this->page() );
	}

	public function test_test_event_falls_back_to_the_saved_code_and_never_echoes_the_token() {
		$this->set_meta( 'test_event_code', 'TEST777' );
		$this->queue_http( $this->ok_response( 'TST2' ) );
		$r = $this->admin->run_test( '' );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 'TEST777', WPStub::$http[0]['args']['body']['test_event_code'] );
		$this->assertStringNotContainsString( self::TOKEN, $this->page() );
		$this->assertStringNotContainsString( self::TOKEN, (string) json_encode( WPStub::$options['codcw_meta_test'] ) );
	}

	public function test_test_event_keeps_the_typed_code_and_a_settings_save_does_not_wipe_it() {
		$this->queue_http( $this->ok_response( 'TST3' ), $this->ok_response( 'TST4' ) );
		$this->admin->run_test( 'abc-123' );
		$this->assertSame( 'abc123', WPStub::$options['codcw_meta']['test_event_code'] );
		$kept = ( new \CodConfirm\WP\Meta_Settings() )->sanitize( array( 'pixel_id' => self::PIXEL ) );
		$this->assertSame( 'abc123', $kept['test_event_code'] );
		$this->admin->run_test( '' );
		$this->assertSame( 'abc123', WPStub::$http[1]['args']['body']['test_event_code'] );
	}

	public function test_test_events_can_be_repeated_and_failures_are_shown() {
		$this->queue_http( $this->ok_response(), $this->error_response( 400, 100, 'Invalid test code' ) );
		$this->admin->run_test( 'TEST1' );
		$r = $this->admin->run_test( 'TEST1' );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( array( 'sent', 'failed' ), array( $this->rows()[1]['status'], $this->rows()[0]['status'] ) );
		$html = $this->page();
		$this->assertStringContainsString( 'Test event failed', $html );
		$this->assertStringContainsString( 'Invalid test code', $html );
	}

	public function test_test_event_without_a_code_or_credentials_sends_nothing() {
		$this->assertFalse( $this->admin->run_test( '  ' )['ok'] );
		$this->set_meta( 'pixel_id', '' );
		$this->assertFalse( $this->admin->run_test( 'TEST1' )['ok'] );
		$this->assertSame( array(), WPStub::$http );
	}

	public function test_the_events_table_shows_status_attempts_and_escapes() {
		$this->placed_order();
		$id = (int) $this->row( 7, 'Lead' )['id'];
		$this->queue_http( $this->error_response( 500, 0, '<img src=x onerror=alert(1)>' ) );
		$this->signal->process( $id );
		$html = $this->page();
		$this->assertStringContainsString( '<td>Lead</td>', $html );
		$this->assertStringContainsString( '<td>placed</td>', $html );
		$this->assertStringContainsString( '<td>Retry</td>', $html );
		$this->assertStringContainsString( '#7', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringNotContainsString( 'onerror', $html, 'markup in Meta\'s answer is stripped before it is stored' );
		$this->assertStringContainsString( 'Last 200 events', $html );
	}

	public function test_the_table_lists_at_most_200_newest_first() {
		for ( $i = 1; $i <= 230; $i++ ) {
			$this->log->claim( $i, 'Lead', 'placed', 'e', 1700000000 );
		}
		$html = $this->page();
		$this->assertSame( 200, substr_count( $html, '<td>Lead</td>' ) );
		$this->assertStringContainsString( '#230', $html );
		$this->assertStringNotContainsString( '#30<', $html );
	}

	/* ---- other plugins ---- */

	public function test_no_warning_when_no_other_plugin_sends_a_purchase() {
		$this->assertSame( array(), Meta_Admin::conflicts() );
		$this->assertStringNotContainsString( 'may send a Purchase', $this->page() );
	}

	public function test_a_warning_explains_how_to_avoid_a_double_purchase() {
		add_filter( 'codcw_meta_conflicts', function ( $found ) { return array_merge( $found, array( 'Some Pixel <b>Plugin</b>' ) ); } );
		$html = $this->page();
		$this->assertStringContainsString( 'Another plugin may send a Purchase to Meta as well', $html );
		$this->assertStringContainsString( 'Some Pixel &lt;b&gt;Plugin&lt;/b&gt;', $html );
		$this->assertStringContainsString( 'turn off the Purchase event', $html );
		$this->assertStringContainsString( 'never changes another plugin', $html );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_other_plugins_are_found_by_class_function_or_constant() {
		$this->assertSame( array(), Meta_Admin::conflicts() );
		eval( 'class WC_Facebookcommerce {} class WCPM {} class Enhanced_Ecommerce_Google_Analytics {} define( "AEPC_PIXEL_VERSION", "1" ); define( "PYS_FREE_VERSION", "1" );' ); // phpcs:ignore Squiz.PHP.Eval -- stand-ins for the other plugins' classes.
		eval( 'namespace FacebookPixelPlugin { class FacebookForWordpress {} }' ); // phpcs:ignore Squiz.PHP.Eval
		$this->assertSame(
			array( 'Meta for WooCommerce (Facebook)', 'PixelYourSite', 'Facebook for WordPress (Meta Pixel)', 'Pixel Caffeine', 'Pixel Manager for WooCommerce', 'Conversios' ),
			Meta_Admin::conflicts()
		);
	}
}
