<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Settings;
use WPStub;

final class SettingsTest extends TestCase {

	public function test_sanitize() {
		$out = $this->settings->sanitize(
			array(
				'access_token'      => '  NEWTOKEN ',
				'phone_number_id'   => '12 34-56',
				'app_secret'        => '<b>sec</b>',
				'verify_token'      => 'vt',
				'template_confirm'  => 'COD Confirm-v2!',
				'template_reminder' => 'cod_reminder',
				'reminder_hours'    => '500',
				'language'          => 'FR',
			)
		);
		$this->assertSame( 'NEWTOKEN', $out['access_token'] );
		$this->assertSame( '123456', $out['phone_number_id'] );
		$this->assertSame( 'sec', $out['app_secret'] );
		$this->assertSame( 'codconfirmv2', $out['template_confirm'] );
		$this->assertSame( 72, $out['reminder_hours'] );
		$this->assertSame( 'fr', $out['language'] );
	}

	public function test_empty_secret_fields_keep_saved_values() {
		$out = $this->settings->sanitize( array( 'access_token' => '', 'app_secret' => '', 'verify_token' => '', 'reminder_hours' => '0', 'language' => 'de' ) );
		$this->assertSame( 'TOKEN_PLACEHOLDER', $out['access_token'] );
		$this->assertSame( self::SECRET, $out['app_secret'] );
		$this->assertSame( '', $out['verify_token'] );   // not a secret: can be cleared
		$this->assertSame( 1, $out['reminder_hours'] );
		$this->assertSame( 'ar', $out['language'] );
	}

	public function test_sanitize_non_array_and_defaults() {
		$out = $this->settings->sanitize( 'garbage' );
		$this->assertSame( 6, $out['reminder_hours'] );
		$this->assertSame( '', $out['phone_number_id'] );
		$this->assertSame( '', $out['template_confirm'] );
		WPStub::$options['codcw_settings'] = 'corrupt';
		$this->assertSame( Settings::DEFAULTS, $this->settings->all() );
		$this->assertNull( $this->settings->get( 'nope' ) );
		$this->assertFalse( $this->settings->can_send() );
	}

	public function test_reminder_delay() {
		$this->assertSame( 6 * 3600, $this->settings->reminder_delay() );
		$this->set( 'reminder_hours', 0 );
		$this->assertSame( 3600, $this->settings->reminder_delay() );
	}

	public function test_registers_page_and_setting() {
		$this->settings->register();
		$this->settings->add_page();
		$this->settings->register_setting();
		$this->assertSame( 'woocommerce', WPStub::$pages[ Settings::PAGE ]['parent'] );
		$this->assertSame( 'manage_woocommerce', WPStub::$pages[ Settings::PAGE ]['cap'] );
		$this->assertSame( array( $this->settings, 'sanitize' ), WPStub::$settings_registered['codcw_settings']['sanitize_callback'] );
	}

	public function test_page_renders_escaped_without_secrets() {
		$this->set( 'verify_token', '"><script>x</script>' );
		ob_start();
		$this->settings->render_page();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( 'https://shop.test/wp-json/cod-confirm/v1/webhook', $html );
		$this->assertStringNotContainsString( 'TOKEN_PLACEHOLDER', $html );
		$this->assertStringNotContainsString( self::SECRET, $html );
		$this->assertStringNotContainsString( '<script>x', $html );
		$this->assertStringContainsString( '&quot;&gt;&lt;script&gt;', $html );
		$this->assertStringContainsString( '(saved)', $html );
		$this->assertMatchesRegularExpression( '/value="ar"\s+selected="selected"/', $html );
		$this->assertStringContainsString( 'min="1" max="72"', $html );
	}

	public function test_page_requires_capability() {
		WPStub::$caps = array();
		$this->expectException( \RuntimeException::class );
		ob_start();
		try {
			$this->settings->render_page();
		} finally {
			ob_end_clean();
		}
	}
}
