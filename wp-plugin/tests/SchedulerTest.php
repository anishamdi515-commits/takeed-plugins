<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Scheduler;
use WPStub;

final class SchedulerTest extends TestCase {

	const H = 3600;

	public function test_no_reminder_before_delay() {
		$order = $this->sent_order( 7, 'pending', 'w', 1000 );
		$this->assertSame( 0, $this->scheduler->tick( 1000 + 6 * self::H - 1 ) );
		$this->assertSame( array(), WPStub::$http );
		$this->assertSame( 'pending', $order->meta['_codcw_state'] );
	}

	public function test_exactly_one_reminder() {
		$order = $this->sent_order( 7, 'pending', 'w', 1000 );
		$this->assertSame( 1, $this->scheduler->tick( 1000 + 6 * self::H ) );
		$this->assertCount( 1, WPStub::$http );
		$body = WPStub::body( 0 );
		$this->assertSame( 'cod_reminder', $body['template']['name'] );
		$this->assertSame( array( 'Amira', '7' ), array_column( $body['template']['components'][0]['parameters'], 'text' ) );
		$this->assertSame( 'reminded', $order->meta['_codcw_state'] );
		$this->assertSame( 1000 + 6 * self::H, $order->meta['_codcw_reminded_at'] );

		// Later runs never send another reminder.
		$this->assertSame( 0, $this->scheduler->tick( 1000 + 7 * self::H ) );
		$this->assertSame( 0, $this->scheduler->tick( 1000 + 12 * self::H ) );
		$this->assertSame( 0, $this->scheduler->tick( 1000 + 99 * self::H ) );
		$this->assertCount( 1, WPStub::$http );
		$this->assertSame( 'no_reply', $order->meta['_codcw_state'] );
		$this->assertStringContainsString( 'No WhatsApp reply', end( $order->notes ) );
	}

	public function test_configurable_delay() {
		$this->set( 'reminder_hours', 2 );
		$this->sent_order( 7, 'pending', 'w', 1000 );
		$this->assertSame( 1, $this->scheduler->tick( 1000 + 2 * self::H ) );
	}

	public function test_failed_reminder_is_not_retried() {
		WPStub::$http_queue[] = array( 'response' => array( 'code' => 400 ), 'body' => '{"error":{"message":"bad template"}}' );
		$order                = $this->sent_order( 7, 'pending', 'w', 1000 );
		$this->scheduler->tick( 1000 + 6 * self::H );
		$this->assertSame( 'reminded', $order->meta['_codcw_state'] );
		$this->assertStringContainsString( 'bad template', end( $order->notes ) );
		$this->scheduler->tick( 1000 + 6 * self::H + 900 );
		$this->assertCount( 1, WPStub::$http );
	}

	public function test_missing_reminder_template_skips() {
		$this->set( 'template_reminder', '' );
		$order = $this->sent_order( 7, 'pending', 'w', 1000 );
		$this->scheduler->tick( 1000 + 6 * self::H );
		$this->assertSame( array(), WPStub::$http );
		$this->assertSame( 'reminded', $order->meta['_codcw_state'] );
		$this->assertStringContainsString( 'skipped', end( $order->notes ) );
	}

	public function test_answered_orders_are_not_reminded() {
		$this->sent_order( 1, 'confirmed', 'a', 0 );
		$this->sent_order( 2, 'cancelled', 'b', 0 );
		$this->assertSame( 0, $this->scheduler->tick( 999999 ) );
		$this->assertSame( array(), WPStub::$http );
	}

	public function test_tick_default_time() {
		$this->sent_order( 7, 'pending', 'w', time() - 7 * self::H );
		$this->assertSame( 1, $this->scheduler->tick() );
	}

	public function test_daily_summary_email() {
		$now = 100000;
		$this->sent_order( 1, 'slot_chosen', 'a', $now - 100 )->meta['_codcw_slot'] = 'morning';
		$this->sent_order( 2, 'slot_chosen', 'b', $now - 200 )->meta['_codcw_slot'] = 'evening';
		$this->sent_order( 3, 'confirmed', 'c', $now - 300 );
		$this->sent_order( 4, 'cancelled', 'd', $now - 400 );
		$this->sent_order( 5, 'reminded', 'e', $now - 500 );
		$this->sent_order( 6, 'address_change', 'f', $now - 600 );
		$this->sent_order( 9, 'cancelled', 'g', $now - 2 * 86400 ); // older than 24 h: not counted
		$this->assertTrue( $this->scheduler->send_summary( $now ) );
		$mail = WPStub::$mail[0];
		$this->assertSame( 'seller@example.com', $mail['to'] );
		$this->assertStringContainsString( '6 orders', $mail['subject'] );
		$this->assertStringContainsString( 'Confirmed: 3', $mail['body'] );
		$this->assertStringContainsString( 'Cancelled: 1', $mail['body'] );
		$this->assertStringContainsString( 'No reply: 1', $mail['body'] );
		$this->assertStringContainsString( 'Address change requested: 1', $mail['body'] );
		$this->assertStringContainsString( 'morning 1, evening 1', $mail['body'] );
	}

	public function test_daily_summary_singular_and_empty_day() {
		$this->assertFalse( $this->scheduler->send_summary( 100000 ) );
		$this->assertSame( array(), WPStub::$mail );
		$this->sent_order( 1, 'pending', 'a', time() - 10 );
		$this->assertTrue( $this->scheduler->send_summary() );
		$this->assertStringContainsString( '1 order in', WPStub::$mail[0]['subject'] );
	}

	public function test_cleanup_deletes_dedupe_markers_older_than_7_days() {
		$now = 1700000000;
		WPStub::$options['codcw_seen_' . md5( 'old' )]    = (string) ( $now - 8 * 86400 );
		WPStub::$options['codcw_seen_' . md5( 'edge' )]   = (string) ( $now - 7 * 86400 );
		WPStub::$options['codcw_seen_' . md5( 'recent' )] = (string) ( $now - 86400 );
		WPStub::$options['codcwXseenXold']                = (string) ( $now - 30 * 86400 ); // "_" must not act as a wildcard
		$this->assertSame( 1, $this->scheduler->cleanup_seen( $now ) );
		$this->assertArrayNotHasKey( 'codcw_seen_' . md5( 'old' ), WPStub::$options );
		$this->assertArrayHasKey( 'codcw_seen_' . md5( 'edge' ), WPStub::$options );
		$this->assertArrayHasKey( 'codcw_seen_' . md5( 'recent' ), WPStub::$options );
		$this->assertArrayHasKey( 'codcwXseenXold', WPStub::$options );
		$this->assertArrayHasKey( 'codcw_settings', WPStub::$options );
		$this->assertSame( 0, $this->scheduler->cleanup_seen( $now ) );
	}

	public function test_cleanup_removes_a_claimed_marker_after_7_days() {
		$this->sent_order();
		$this->post( array( self::text( 'm1', '1' ) ) );
		$this->assertSame( 0, $this->scheduler->cleanup_seen() );
		$this->assertSame( 1, $this->scheduler->cleanup_seen( time() + 7 * 86400 + 1 ) );
		$this->assertSame( array( 'admin_email', 'codcw_settings' ), array_keys( WPStub::$options ) );
	}

	public function test_forward_emails_at_most_one_per_order_per_hour() {
		$order = $this->sent_order();
		$this->post( array( self::text( 'm1', 'hello' ) ) );
		$this->assertCount( 1, WPStub::$mail );
		$this->assertSame( 'Order 7: WhatsApp messages from the buyer', WPStub::$mail[0]['subject'] );
		$this->assertStringContainsString( "wrote on WhatsApp:\n- hello\nBuyer: +21620123456\n", WPStub::$mail[0]['body'] );
		$this->assertStringContainsString( 'post=7', WPStub::$mail[0]['body'] );
		$this->post( array( self::text( 'm2', 'call me' ), self::media( 'm3', 'audio' ) ) );
		$this->assertCount( 1, WPStub::$mail );
		$this->assertCount( 3, $order->notes ); // notes stay immediate
		$sent_at = (int) $order->meta['_codcw_fwd_mailed_at'];
		$this->scheduler->tick( $sent_at + self::H - 1 );
		$this->assertCount( 1, WPStub::$mail );
		$this->scheduler->tick( $sent_at + self::H );
		$this->assertCount( 2, WPStub::$mail );
		$this->assertStringContainsString( "- call me\n- [voice]\n", WPStub::$mail[1]['body'] );
		$this->assertSame( array(), $order->meta['_codcw_fwd_pending'] );
		$this->assertSame( '0', $order->meta['_codcw_fwd_waiting'] );
		$this->scheduler->tick( $sent_at + 5 * self::H );
		$this->assertCount( 2, WPStub::$mail );
	}

	public function test_forward_emails_are_per_order() {
		$this->sent_order( 7, 'pending', 'wamid.T7' );
		$o8                         = $this->sent_order( 8, 'pending', 'wamid.T8' );
		$o8->meta['_codcw_phone']   = '21655123456';
		$this->post( array( self::text( 'm1', 'hello' ), self::text( 'm2', 'salam', '21655123456' ), self::text( 'm3', 'again' ) ) );
		$this->assertSame( array( 'Order 7: WhatsApp messages from the buyer', 'Order 8: WhatsApp messages from the buyer' ), array_column( WPStub::$mail, 'subject' ) );
	}

	public function test_daily_summary_lists_forwarded_messages_of_the_last_24_hours() {
		$now                             = 200000;
		$order                           = $this->sent_order( 7, 'slot_chosen', 'w', $now - 3 * 86400 ); // the order itself is old
		$order->meta['_codcw_fwd_last']  = $now - 60;
		$order->meta['_codcw_fwd_log']   = array( array( $now - 25 * self::H, 'too old' ), array( $now - 120, 'call me after 5' ), array( $now - 60, '[voice]' ) );
		$old                             = $this->sent_order( 8, 'slot_chosen', 'x', $now - 3 * 86400 );
		$old->meta['_codcw_fwd_last']    = $now - 2 * 86400;
		$old->meta['_codcw_fwd_log']     = array( array( $now - 2 * 86400, 'not listed' ) );
		$this->assertTrue( $this->scheduler->send_summary( $now ) ); // sent although no order is from the last 24 h
		$body = WPStub::$mail[0]['body'];
		$this->assertStringContainsString( "Messages from buyers in the last 24 hours:\n- Order 7 (+21620123456): call me after 5\n- Order 7 (+21620123456): [voice]", $body );
		$this->assertStringNotContainsString( 'too old', $body );
		$this->assertStringNotContainsString( 'not listed', $body );
		$this->assertStringContainsString( '0 orders', WPStub::$mail[0]['subject'] );
	}

	public function test_forward_log_keeps_only_the_last_24_hours() {
		$order                         = $this->sent_order();
		$order->meta['_codcw_fwd_log'] = array( array( time() - 2 * 86400, 'old' ) );
		$this->post( array( self::text( 'm1', 'new' ) ) );
		$this->assertSame( array( 'new' ), array_column( $order->meta['_codcw_fwd_log'], 1 ) );
	}

	public function test_cron_events() {
		$this->scheduler->register();
		$this->assertArrayHasKey( Scheduler::TICK, WPStub::$actions );
		$this->assertArrayHasKey( Scheduler::SUMMARY, WPStub::$actions );
		$this->assertContains( array( $this->scheduler, 'send_summary' ), WPStub::$actions[ Scheduler::SUMMARY ] );
		$this->assertContains( array( $this->scheduler, 'cleanup_seen' ), WPStub::$actions[ Scheduler::SUMMARY ] );
		$schedules = Scheduler::add_interval( array() );
		$this->assertSame( 900, $schedules[ Scheduler::INTERVAL ]['interval'] );
		Scheduler::activate();
		$this->assertSame( Scheduler::INTERVAL, WPStub::$cron[ Scheduler::TICK ]['rec'] );
		$this->assertSame( 'daily', WPStub::$cron[ Scheduler::SUMMARY ]['rec'] );
		$first = WPStub::$cron[ Scheduler::TICK ]['time'];
		Scheduler::activate(); // idempotent
		$this->assertSame( $first, WPStub::$cron[ Scheduler::TICK ]['time'] );
		Scheduler::deactivate();
		$this->assertSame( array(), WPStub::$cron );
	}
}
