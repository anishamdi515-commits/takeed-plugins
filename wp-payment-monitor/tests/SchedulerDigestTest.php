<?php
final class SchedulerDigestTest extends Takpm_TestCase {

	// ---------------------------------------------------------------- scheduler

	public function test_the_scan_is_a_recurring_action_every_15_minutes_in_our_group() {
		Takpm_Scheduler::ensure();
		$as = $this->scheduled( 'takpm_scan_start' );
		$this->assertCount( 1, $as );
		$this->assertSame( 900, $as[0]['recurring'] );
		$this->assertSame( 'takpm', $as[0]['group'] );
		$this->assertSame( self::NOW + 60, $as[0]['time'] );
	}

	public function test_ensure_is_idempotent() {
		for ( $i = 0; $i < 4; $i++ ) {
			Takpm_Scheduler::ensure();
		}
		$this->assertCount( 1, $this->scheduled( 'takpm_scan_start' ) );
	}

	public function test_init_registers_the_callbacks_and_schedules() {
		Takpm_Scheduler::init();
		$this->assertContains( array( 'Takpm_Scanner', 'start' ), WPStub::$actions['takpm_scan_start'] );
		$this->assertContains( array( 'Takpm_Scanner', 'run_batch' ), WPStub::$actions['takpm_scan_batch'] );
		$this->assertContains( array( 'Takpm_Digest', 'send' ), WPStub::$actions['takpm_digest'] );
		$this->assertCount( 1, $this->scheduled( 'takpm_scan_start' ) );
	}

	public function test_init_waits_for_action_scheduler_when_it_is_not_ready() {
		WPStub::$did = array();
		Takpm_Scheduler::init();
		$this->assertCount( 0, $this->scheduled( 'takpm_scan_start' ) );
		$this->assertContains( array( 'Takpm_Scheduler', 'ensure' ), WPStub::$actions['action_scheduler_init'] );
	}

	public function test_an_add_on_can_change_the_interval_and_the_scan_is_rescheduled() {
		Takpm_Scheduler::ensure();
		add_filter( 'takpm_scan_interval', function () { return 3600; } );
		Takpm_Scheduler::ensure();
		$as = $this->scheduled( 'takpm_scan_start' );
		$this->assertCount( 1, $as );
		$this->assertSame( 3600, $as[0]['recurring'] );
	}

	public function test_the_interval_is_never_below_one_minute() {
		add_filter( 'takpm_scan_interval', function () { return 1; } );
		$this->assertSame( 60, Takpm_Scheduler::interval() );
	}

	public function test_the_next_batch_is_scheduled_once() {
		Takpm_Scheduler::schedule_batch( self::NOW );
		Takpm_Scheduler::schedule_batch( self::NOW );
		$this->assertCount( 1, $this->scheduled( 'takpm_scan_batch' ) );
	}

	public function test_scan_now_enqueues_an_async_action() {
		Takpm_Scheduler::scan_now();
		$as = $this->scheduled( 'takpm_scan_start' );
		$this->assertCount( 1, $as );
		$this->assertSame( array( 'manual' ), $as[0]['args'] );
	}

	public function test_the_digest_is_scheduled_only_while_it_is_on() {
		Takpm_Scheduler::sync_digest();
		$this->assertCount( 0, $this->scheduled( 'takpm_digest' ), 'off by default' );
		$this->settings( array( 'digest_enabled' => 1, 'digest_email' => 'owner@example.com' ) );
		Takpm_Scheduler::sync_digest();
		Takpm_Scheduler::sync_digest();
		$as = $this->scheduled( 'takpm_digest' );
		$this->assertCount( 1, $as );
		$this->assertSame( 86400, $as[0]['recurring'] );
		$this->settings( array( 'digest_enabled' => 0, 'digest_email' => 'owner@example.com' ) );
		Takpm_Scheduler::sync_digest();
		$this->assertCount( 0, $this->scheduled( 'takpm_digest' ) );
	}

	public function test_next_morning_is_8_oclock_in_the_site_time_zone() {
		// NOW = 2027-01-15 08:00 UTC. Tunis (+1): 09:00 now, so 08:00 is tomorrow. Los Angeles: 00:00 now, so today.
		// Kolkata (+5:30): 13:30 now, tomorrow. Auckland (+13): 21:00 now, tomorrow.
		$expect = array(
			'UTC'                 => gmdate( 'Y-m-d H:i', strtotime( '2027-01-16 08:00 UTC' ) ),
			'Africa/Tunis'        => gmdate( 'Y-m-d H:i', strtotime( '2027-01-16 07:00 UTC' ) ),
			'America/Los_Angeles' => gmdate( 'Y-m-d H:i', strtotime( '2027-01-15 16:00 UTC' ) ),
			'Asia/Kolkata'        => gmdate( 'Y-m-d H:i', strtotime( '2027-01-16 02:30 UTC' ) ),
			'Pacific/Auckland'    => gmdate( 'Y-m-d H:i', strtotime( '2027-01-15 19:00 UTC' ) ),
		);
		foreach ( array_keys( $expect ) as $tz ) {
			WPStub::$options['timezone_string'] = $tz;
			$next = Takpm_Scheduler::next_morning();
			$this->assertSame( $expect[ $tz ], gmdate( 'Y-m-d H:i', $next ), $tz );
			$this->assertSame( '08:00', wp_date( 'H:i', $next ), $tz . ' is 08:00 on the clock of the shop' );
			$this->assertGreaterThan( self::NOW, $next );
			$this->assertLessThanOrEqual( self::NOW + 86400, $next );
		}
	}

	public function test_next_scan_and_unschedule_all() {
		$this->assertSame( 0, Takpm_Scheduler::next_scan() );
		Takpm_Scheduler::ensure();
		Takpm_Scheduler::schedule_batch( self::NOW );
		$this->assertSame( self::NOW + 60, Takpm_Scheduler::next_scan() );
		$this->settings( array( 'digest_enabled' => 1, 'digest_email' => 'owner@example.com' ) );
		Takpm_Scheduler::sync_digest();
		Takpm_Plugin::deactivate();
		$this->assertSame( array(), WPStub::$as, 'no background action is left behind' );
		$this->assertFalse( get_option( 'takpm_scan_interval', false ) );
	}

	// ---------------------------------------------------------------- digest

	private function digest_settings( array $more = array() ) {
		$this->settings( array_merge( array( 'digest_enabled' => 1, 'digest_email' => 'owner@example.com' ), $more ) );
	}

	public function test_nothing_is_sent_by_default() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		$this->assertFalse( Takpm_Digest::send() );
		$this->assertSame( array(), WPStub::$mail );
	}

	public function test_nothing_is_sent_without_an_address() {
		$this->settings( array( 'digest_enabled' => 1, 'digest_email' => '' ) );
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		$this->assertFalse( Takpm_Digest::send() );
		$this->assertSame( array(), WPStub::$mail );
	}

	public function test_nothing_is_sent_when_nothing_is_open() {
		$this->digest_settings();
		$this->assertFalse( Takpm_Digest::send() );
		$this->assertSame( array(), WPStub::$mail );
	}

	public function test_the_digest_lists_the_open_findings_by_money_at_risk() {
		$this->digest_settings();
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90, 'total' => '20', 'txn' => 'a' ) );
		$this->order( 2, array( 'status' => 'cancelled', 'age' => 90, 'total' => '300.5', 'txn' => 'b' ) );
		$this->scan();
		$this->assertTrue( Takpm_Digest::send() );
		$this->assertCount( 1, WPStub::$mail );
		$mail = WPStub::$mail[0];
		$this->assertSame( 'owner@example.com', $mail['to'] );
		$this->assertSame( '[Test Shop] Payment Monitor: 2 orders need a look', $mail['subject'] );
		$this->assertLessThan( strpos( $mail['message'], '#1 |' ), strpos( $mail['message'], '#2 |' ), 'the biggest first' );
		$this->assertStringContainsString( '300.50 USD', $mail['message'] );
		$this->assertStringContainsString( 'id=2', $mail['message'], 'a link to the order' );
		$this->assertStringContainsString( 'Nothing was changed', $mail['message'] );
		$this->assertStringContainsString( 'page=takpm-monitor', $mail['message'] );
		$this->assertStringContainsString( '2 new since the last email.', $mail['message'] );
	}

	public function test_one_finding_uses_the_singular_subject() {
		$this->digest_settings();
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		Takpm_Digest::send();
		$this->assertSame( '[Test Shop] Payment Monitor: 1 order needs a look', WPStub::$mail[0]['subject'] );
	}

	public function test_snoozed_and_dismissed_findings_are_not_in_the_email() {
		$this->digest_settings();
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->order( 2, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->order( 3, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 1 )['id'], 'snooze' );
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 2 )['id'], 'dismiss' );
		Takpm_Digest::send();
		$this->assertStringContainsString( '#3 |', WPStub::$mail[0]['message'] );
		$this->assertStringNotContainsString( '#1 |', WPStub::$mail[0]['message'] );
		$this->assertStringNotContainsString( '#2 |', WPStub::$mail[0]['message'] );
	}

	public function test_a_long_list_is_cut_at_25_lines() {
		$this->digest_settings();
		for ( $i = 1; $i <= 30; $i++ ) {
			$this->order( $i, array( 'status' => 'on-hold', 'age' => 90 ) );
		}
		$this->scan();
		Takpm_Digest::send();
		$this->assertSame( 25, preg_match_all( '/^#\d+ \|/m', WPStub::$mail[0]['message'] ) );
		$this->assertStringContainsString( '... and 5 more.', WPStub::$mail[0]['message'] );
	}

	public function test_the_new_since_last_email_count() {
		$this->digest_settings();
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		Takpm_Digest::send();
		$this->assertSame( self::NOW, (int) get_option( 'takpm_digest_last' ) );
		Takpm_Clock::$now += 86400;
		$this->scan();
		Takpm_Digest::send();
		$this->assertStringNotContainsString( 'new since the last email', WPStub::$mail[1]['message'], 'nothing new since yesterday' );
	}

	public function test_a_failed_mail_is_not_counted_as_sent() {
		$this->digest_settings();
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		WPStub::$mail_ok = false;
		$this->assertFalse( Takpm_Digest::send() );
		$this->assertFalse( get_option( 'takpm_digest_last', false ) );
	}

	public function test_the_email_is_in_the_language_of_the_site() {
		$this->digest_settings();
		WPStub::$translations = array(
			'Inbox:'                      => 'صندوق الوارد:',
			'These WooCommerce orders have a payment that does not match the order status. Nothing was changed: this plugin only reports.' => 'هذه الطلبات لا يطابق دفعها حالتها. لم يتغير شيء: الإضافة تُبلّغ فقط.',
		);
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		Takpm_Digest::send();
		$this->assertStringContainsString( 'صندوق الوارد:', WPStub::$mail[0]['message'] );
		$this->assertStringContainsString( 'لم يتغير شيء', WPStub::$mail[0]['message'] );
	}

	public function test_the_digest_never_writes_an_order() {
		$this->digest_settings();
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		Takpm_Digest::send();
		$this->assertSame( array(), WPStub::$writes );
	}
}
