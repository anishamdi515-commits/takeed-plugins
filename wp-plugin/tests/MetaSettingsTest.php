<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Meta_Settings;
use WPStub;

require_once __DIR__ . '/MetaTestCase.php';

final class MetaSettingsTest extends MetaTestCase {

	public function test_default_is_off_and_nothing_is_ready() {
		WPStub::$options = array();
		$s               = new Meta_Settings();
		$this->assertFalse( $s->is_ready() );
		$this->assertSame( '', $s->get( 'enabled' ) );
		$this->assertSame( 'confirmed', $s->stage() );
		$this->assertSame( 'completed', $s->delivered_status() );
	}

	public function test_ready_needs_switch_dataset_and_token() {
		$this->assertTrue( $this->meta->is_ready() );
		foreach ( array( 'enabled', 'pixel_id', 'access_token' ) as $missing ) {
			$this->setUp();
			$this->set_meta( $missing, '' );
			$this->assertFalse( $this->meta->is_ready(), "without $missing" );
		}
	}

	public function test_sanitize_cleans_every_field() {
		$out = $this->meta->sanitize(
			array(
				'enabled'          => '1',
				'pixel_id'         => ' 12 34-56abc ',
				'access_token'     => "  EAAB tok\nen<b>x</b> ",
				'stage'            => 'DELIVERED',
				'delivered_status' => 'wc-shipped',
			)
		);
		$this->assertSame( '1', $out['enabled'] );
		$this->assertSame( '123456', $out['pixel_id'] );
		$this->assertSame( 'EAABtokenx', $out['access_token'] );
		$this->assertSame( 'delivered', $out['stage'] );
		$this->assertSame( 'shipped', $out['delivered_status'] );
	}

	public function test_empty_token_keeps_the_saved_one_and_the_switch_can_go_off() {
		$out = $this->meta->sanitize( array( 'pixel_id' => self::PIXEL, 'access_token' => '' ) );
		$this->assertSame( self::TOKEN, $out['access_token'] );
		$this->assertSame( '', $out['enabled'] );
	}

	public function test_stage_and_status_fall_back_to_safe_values() {
		$out = $this->meta->sanitize( array( 'stage' => 'purchase-now', 'delivered_status' => 'nonsense' ) );
		$this->assertSame( 'confirmed', $out['stage'] );
		$this->assertSame( 'completed', $out['delivered_status'] );
		foreach ( array( 'cancelled', 'failed', 'refunded', 'trash' ) as $bad ) {
			$this->assertSame( 'completed', $this->meta->sanitize( array( 'delivered_status' => $bad ) )['delivered_status'], $bad );
		}
		$this->assertArrayNotHasKey( 'cancelled', Meta_Settings::delivered_choices() );
		$this->assertArrayHasKey( 'completed', Meta_Settings::delivered_choices() );
		$this->assertSame( 'completed', $this->meta->sanitize( 'garbage' )['delivered_status'] );
	}

	public function test_changing_dataset_or_token_forgets_the_last_check() {
		WPStub::$options['codcw_meta_check'] = array( 'ok' => true );
		$this->meta->sanitize( array( 'pixel_id' => self::PIXEL, 'access_token' => '' ) );
		$this->assertArrayHasKey( 'codcw_meta_check', WPStub::$options, 'same values: the check stays' );
		$this->meta->sanitize( array( 'pixel_id' => '999', 'access_token' => '' ) );
		$this->assertArrayNotHasKey( 'codcw_meta_check', WPStub::$options );
		WPStub::$options['codcw_meta_check'] = array( 'ok' => true );
		$this->meta->sanitize( array( 'pixel_id' => self::PIXEL, 'access_token' => 'NEW' ) );
		$this->assertArrayNotHasKey( 'codcw_meta_check', WPStub::$options );
	}

	public function test_registers_the_setting_with_its_sanitizer() {
		$this->meta->register();
		$this->meta->register_setting();
		$this->assertSame( array( $this->meta, 'sanitize' ), WPStub::$settings_registered['codcw_meta']['sanitize_callback'] );
		$this->assertArrayHasKey( 'admin_init', WPStub::$actions );
	}

	public function test_corrupt_option_falls_back_to_defaults() {
		WPStub::$options['codcw_meta'] = 'corrupt';
		$this->assertSame( Meta_Settings::DEFAULTS, $this->meta->all() );
	}
}
