<?php
final class AlertTest extends Takpm_TestCase {

	private function on( array $extra = array() ) {
		$this->settings( array_merge( array( 'alert_enabled' => 1, 'alert_email' => 'owner@example.com', 'alert_amount' => 500 ), $extra ) );
	}

	public function test_it_is_off_by_default_and_sends_nothing() {
		$this->found( 'paid_not_processed', 11, array( 'amount' => 9000 ) );
		$this->assertSame( array(), WPStub::$mail );
	}

	public function test_a_new_large_finding_sends_one_email_with_the_order_link() {
		$this->on();
		Takpm_Alert::init();
		$this->assertContains( array( 'Takpm_Alert', 'maybe_send' ), WPStub::$actions['takpm_finding_created'] );
		$this->order( 11 );
		$f = $this->found( 'paid_not_processed', 11, array( 'amount' => 900 ) );
		$this->assertTrue( Takpm_Alert::maybe_send( Takpm_Store::get( (int) $this->finding( 'paid_not_processed', 11 )['id'] ) ) );
		$mail = end( WPStub::$mail );
		$this->assertSame( 'owner@example.com', $mail['to'] );
		$this->assertStringContainsString( '900.00 USD at risk (#11)', $mail['subject'] );
		$this->assertStringContainsString( 'Nothing was changed', $mail['message'] );
		$this->assertStringContainsString( 'id=11', $mail['message'] );
	}

	public function test_below_the_amount_nothing_is_sent() {
		$this->on();
		$this->found( 'paid_not_processed', 11, array( 'amount' => 499.99 ) );
		$this->assertFalse( Takpm_Alert::maybe_send( Takpm_Store::get( 1 ) ) );
		$this->assertSame( array(), WPStub::$mail );
		$this->assertTrue( Takpm_Alert::maybe_send( array_merge( Takpm_Store::get( 1 ), array( 'amount' => 500.0 ) ) ), 'the amount itself counts' );
	}

	public function test_without_a_valid_address_it_cannot_be_on() {
		$this->settings( array( 'alert_enabled' => 1, 'alert_email' => 'nope' ) );
		$this->assertSame( 0, Takpm_Settings::get( 'alert_enabled' ) );
		$this->assertFalse( Takpm_Alert::maybe_send( array( 'amount' => 9999 ) ) );
	}

	public function test_a_bad_amount_falls_back_and_a_negative_one_is_zero() {
		$this->assertSame( 500.0, (float) Takpm_Settings::sanitize( array( 'alert_amount' => 'abc' ) )['alert_amount'] );
		$this->assertSame( 0.0, (float) Takpm_Settings::sanitize( array( 'alert_amount' => -5 ) )['alert_amount'] );
	}

	public function test_at_most_five_emails_an_hour_then_again_later() {
		$this->on();
		$row = array( 'amount' => 900, 'currency' => 'USD', 'order_id' => 0, 'gateway_title' => 'Card', 'reason' => 'webhook_silence', 'context' => array( 'hours' => 6, 'created' => 5, 'expected' => 3 ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertTrue( Takpm_Alert::maybe_send( $row ) );
		}
		$this->assertFalse( Takpm_Alert::maybe_send( $row ), 'the sixth is held back' );
		$this->assertCount( 5, WPStub::$mail );
		WPStub::$options[ Takpm_Alert::LOG_OPTION ] = array_map( function ( $t ) { return $t - 3700; }, WPStub::$options[ Takpm_Alert::LOG_OPTION ] );
		$this->assertTrue( Takpm_Alert::maybe_send( $row ), 'an hour later it sends again' );
	}

	public function test_a_failed_mail_does_not_use_the_quota() {
		$this->on();
		WPStub::$mail_ok = false;
		$this->assertFalse( Takpm_Alert::maybe_send( array( 'amount' => 900, 'currency' => 'USD', 'order_id' => 0, 'gateway_title' => 'Card', 'reason' => 'webhook_silence', 'context' => array() ) ) );
		$this->assertArrayNotHasKey( Takpm_Alert::LOG_OPTION, WPStub::$options );
	}

	public function test_the_settings_form_shows_and_saves_the_alert() {
		$this->on( array( 'alert_amount' => 750 ) );
		$_GET = array( 'tab' => 'settings' );
		$html = $this->html( function () { Takpm_Admin::render(); } );
		$_GET = array();
		$this->assertStringContainsString( 'name="takpm_alert_amount" value="750"', $html );
		$this->assertStringContainsString( 'name="takpm_alert_email" value="owner@example.com"', $html );
		$this->post( 'save_settings', array( 'takpm_checks' => array( 'paid_not_processed' ), 'takpm_alert_enabled' => '1', 'takpm_alert_email' => ' boss@example.com ', 'takpm_alert_amount' => '1200.5' ) );
		$s = Takpm_Settings::all();
		$this->assertSame( 1, $s['alert_enabled'] );
		$this->assertSame( 'boss@example.com', $s['alert_email'] );
		$this->assertSame( 1200.5, (float) $s['alert_amount'] );
	}
}
