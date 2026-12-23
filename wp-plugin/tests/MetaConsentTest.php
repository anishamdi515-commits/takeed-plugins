<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Meta_Admin;
use WPStub;

require_once __DIR__ . '/MetaTestCase.php';

/**
 * Consent of each buyer: a signal that says granted allows, a signal that says denied forbids, and with no signal at all
 * nothing is sent. No setting replaces the buyer's consent (1.3.1).
 */
final class MetaConsentTest extends MetaTestCase {

	private function signal_says( $granted ) {
		add_filter(
			'codcw_meta_consent',
			function () use ( $granted ) {
				return $granted;
			}
		);
	}

	private function page() {
		ob_start();
		$this->admin->render_page();
		return ob_get_clean();
	}

	private function notice() {
		ob_start();
		$this->admin->consent_notice();
		return ob_get_clean();
	}

	private function assert_nothing_leaves( $order ) {
		$this->assertSame( '0', $order->get_meta( '_codcw_meta_consent' ) );
		foreach ( array( 'fbp', 'fbc', 'ip', 'ua', 'eid' ) as $k ) {
			$this->assertSame( '', $order->get_meta( '_codcw_meta_' . $k ), $k . ' must not be kept' );
		}
		$this->assertSame( 'skipped', $this->row( $order->get_id(), 'Lead' )['status'] );
		$this->assertSame( 'no_consent', $this->row( $order->get_id(), 'Lead' )['reason'] );
		$this->assertSame( array(), WPStub::$as, 'nothing is queued' );
		$order->update_status( 'completed' );
		$this->assertSame( 'skipped', $this->row( $order->get_id(), 'Purchase' )['status'], 'no Purchase either' );
		$this->assertSame( array(), WPStub::$as );
		$this->assertSame( array(), $this->capi_calls() );
	}

	/* ---- the rule: only the consent of the buyer allows ---- */

	public function test_signal_granted_sends() {
		$this->signal_says( true );
		$o = $this->order();
		$this->place( $o );
		$this->assertSame( '1', $o->get_meta( '_codcw_meta_consent' ) );
		$this->assertSame( 'queued', $this->row( 7, 'Lead' )['status'] );
		$this->assertSame( 'fb.1.1700000000000.1098115397', $o->get_meta( '_codcw_meta_fbp' ) );
	}

	public function test_signal_denied_never_sends() {
		$this->signal_says( false );
		$o = $this->order();
		$this->place( $o );
		$this->assert_nothing_leaves( $o );
	}

	public function test_no_signal_sends_nothing_and_no_setting_can_replace_it() {
		$this->no_consent_signal();
		$this->set_meta( 'consent_confirmed', '1' ); // The removed 1.2 box, still saved on an old site: it must be ignored.
		$o = $this->order();
		$this->place( $o );
		$this->assert_nothing_leaves( $o );
	}

	public function test_a_filter_that_returns_null_counts_as_no_signal() {
		$this->no_consent_signal();
		add_filter( 'codcw_meta_consent', function () { return null; } );
		$this->assertFalse( $this->signal->consent_granted() );
		$this->assertTrue( $this->meta->consent_paused() );
	}

	public function test_an_order_placed_while_paused_stays_unsent_after_a_consent_plugin_arrives() {
		$this->no_consent_signal();
		$o = $this->order();
		$this->place( $o );
		$this->signal_says( true );
		$o->update_status( 'completed' );
		$this->assertSame( array(), $this->capi_calls(), 'consent is recorded when the order is placed' );
		$this->assertSame( 'skipped', $this->row( 7, 'Purchase' )['status'] );
	}

	/* ---- the setting ---- */

	public function test_there_is_no_site_wide_consent_setting_any_more() {
		$settings = new \CodConfirm\WP\Meta_Settings();
		$this->assertArrayNotHasKey( 'consent_confirmed', $settings::DEFAULTS );
		$this->assertFalse( method_exists( $settings, 'consent_confirmed' ) );
		$this->assertArrayNotHasKey( 'consent_confirmed', $settings->sanitize( array( 'enabled' => '1', 'consent_confirmed' => '1' ) ) );
	}

	public function test_paused_means_ready_with_no_signal() {
		$this->no_consent_signal();
		$this->assertTrue( $this->meta->consent_paused() );
		$this->signal_says( false );
		$this->assertFalse( $this->meta->consent_paused(), 'a signal exists: it decides' );
		$this->no_consent_signal();
		$this->set_meta( 'enabled', '' );
		$this->assertFalse( $this->meta->consent_paused(), 'module off: nothing to pause' );
		$this->set_meta( 'enabled', '1' );
		$this->set_meta( 'access_token', '' );
		$this->assertFalse( $this->meta->consent_paused(), 'not ready' );
	}

	public function test_the_checkout_script_is_added_only_with_consent() {
		WPStub::$checkout = true;
		$this->no_consent_signal();
		$this->signal->enqueue_event_id();
		$this->assertSame( array(), WPStub::$scripts );
		$this->signal_says( true );
		$this->signal->enqueue_event_id();
		$this->assertArrayHasKey( 'codcw-meta-event-id', WPStub::$scripts );
	}

	/* ---- what the owner sees ---- */

	public function test_the_settings_page_has_no_consent_box_and_says_who_decides() {
		$this->no_consent_signal();
		$html = $this->page();
		$this->assertStringNotContainsString( 'consent_confirmed', $html );
		$this->assertStringNotContainsString( 'My site already collects consent', $html );
		$this->assertStringContainsString( 'No consent signal found: nothing is sent.', $html );
		$this->assertStringContainsString( 'Events are paused: no consent plugin reports the consent of each buyer.', $html );
		$this->signal_says( true );
		$html = $this->page();
		$this->assertStringContainsString( 'each buyer&#039;s own choice decides', $html );
		$this->assertStringNotContainsString( 'Events are paused', $html );
	}

	public function test_the_admin_notice_shows_only_while_paused_and_only_to_shop_managers() {
		$this->no_consent_signal();
		$html = $this->notice();
		$this->assertStringContainsString( 'events are paused because no consent plugin reports the consent of each buyer', $html );
		$this->assertStringContainsString( 'page=codcw-meta-signal', $html );
		$this->signal_says( true );
		$this->assertSame( '', $this->notice() );
		$this->no_consent_signal();
		WPStub::$caps = array();
		$this->assertSame( '', $this->notice(), 'not for people who cannot change it' );
	}

	public function test_the_notice_is_hooked_on_admin_notices() {
		$this->admin->register();
		$this->assertArrayHasKey( 'admin_notices', WPStub::$actions );
	}

	/* ---- why an event was sent or skipped ---- */

	public function test_why_phrases() {
		$why = function ( array $row ) {
			return Meta_Admin::why( $row + array( 'status' => '', 'reason' => '', 'stage' => '', 'event_name' => 'Purchase' ) );
		};
		$this->assertSame( 'Sent: buyer confirmed on WhatsApp', $why( array( 'status' => 'sent', 'stage' => 'confirmed' ) ) );
		$this->assertSame( 'Sent: order reached the delivered status', $why( array( 'status' => 'sent', 'stage' => 'delivered' ) ) );
		$this->assertSame( 'Sent: order placed', $why( array( 'status' => 'sent', 'stage' => 'placed', 'event_name' => 'Lead' ) ) );
		$this->assertSame( 'Sent: test event', $why( array( 'status' => 'sent', 'stage' => 'test', 'event_name' => 'CodcwTest' ) ) );
		$this->assertSame( 'Skipped: consent not given', $why( array( 'status' => 'skipped', 'reason' => 'no_consent' ) ) );
		$this->assertSame( 'Skipped: order cancelled, failed or refunded before confirmation', $why( array( 'status' => 'skipped', 'reason' => 'order_blocked' ) ) );
		$this->assertSame( 'Skipped: older than 7 days', $why( array( 'status' => 'too_old' ) ) );
		$this->assertSame( 'Waiting in the queue', $why( array( 'status' => 'queued' ) ) );
		$this->assertSame( 'Skipped (see the response)', $why( array( 'status' => 'skipped', 'reason' => 'something_new' ) ), 'an unknown code still gives a phrase' );
		$this->assertSame( 'Skipped (see the response)', $why( array( 'status' => 'skipped' ) ), 'rows written before the column existed' );
	}

	public function test_the_log_records_the_reason_of_each_outcome_and_the_table_shows_it() {
		// Sent after the buyer confirmed.
		$this->placed_order( 7 );
		$this->buyer_replies( '1', 7 );
		$this->queue_http( $this->ok_response(), $this->ok_response() );
		WPStub::run_as();
		$this->assertSame( 'sent', $this->row( 7, 'Purchase' )['status'] );
		// Cancelled before confirmation.
		$o = $this->placed_order( 8 );
		$o->update_status( 'cancelled' );
		$this->assertSame( 'order_blocked', $this->row( 8, 'Purchase' )['reason'] );
		// Older than 7 days.
		$this->placed_order( 9 );
		$this->signal->process( (int) $this->row( 9, 'Lead' )['id'], time() + 8 * DAY_IN_SECONDS );
		// No consent.
		$this->no_consent_signal();
		$this->place( $this->order( 10 ) );
		$html = $this->page();
		$this->assertStringContainsString( '<td>Sent: buyer confirmed on WhatsApp</td>', $html );
		$this->assertStringContainsString( '<td>Skipped: order cancelled, failed or refunded before confirmation</td>', $html );
		$this->assertStringContainsString( '<td>Skipped: older than 7 days</td>', $html );
		$this->assertStringContainsString( '<td>Skipped: consent not given</td>', $html );
		$this->assertStringContainsString( '<th>Why</th>', $html );
	}

	public function test_the_table_has_the_reason_column() {
		WPStub::$options = array();
		\CodConfirm\WP\Meta_Log::install();
		$this->assertStringContainsString( 'reason varchar(24)', implode( ' ', array_map( 'strval', WPStub::$dbdelta ) ) );
		$this->assertSame( '2', \CodConfirm\WP\Meta_Log::DB_VERSION );
	}
}
