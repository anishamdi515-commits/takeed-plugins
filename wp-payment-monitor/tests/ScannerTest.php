<?php
final class ScannerTest extends Takpm_TestCase {

	public function test_a_scan_finds_the_problems_of_check_1_to_4_and_leaves_healthy_orders_alone() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90, 'txn' => 'A1' ) );                                  // paid, not processed
		$this->order( 2, array( 'status' => 'cancelled', 'age' => 90, 'txn' => 'B1' ) );                                // cancelled, charged
		$this->order( 3, array( 'status' => 'processing', 'age' => 90, 'txn' => 'D1', 'paid_ago' => 90 ) );            // duplicate...
		$this->order( 4, array( 'status' => 'completed', 'age' => 90, 'txn' => 'D1', 'paid_ago' => 90 ) );              // ...of 3
		$this->order( 5, array( 'status' => 'pending', 'age' => 50, 'txn' => '' ) );                                    // about to be cancelled
		$this->order( 6, array( 'status' => 'processing', 'age' => 90, 'txn' => 'OK', 'paid_ago' => 90 ) );            // healthy
		$this->order( 7, array( 'status' => 'pending', 'age' => 5, 'txn' => '' ) );                                     // fresh
		$state = $this->scan();

		$this->assertSame( 'idle', $state['status'] );
		$this->assertSame( 7, $state['last']['scanned'] );
		$rows = array();
		foreach ( $this->findings() as $r ) {
			$rows[] = $r['check_id'] . ':' . $r['order_id'];
		}
		sort( $rows );
		$this->assertSame( array( 'cancelled_charged:2', 'duplicate_txn:3', 'duplicate_txn:4', 'paid_not_processed:1', 'stale_pending:5' ), $rows );
		$this->assertSame( 5, $state['last']['created'] );
	}

	public function test_a_scan_is_idempotent() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->order( 2, array( 'status' => 'cancelled', 'age' => 90 ) );
		$this->scan();
		$first = $this->findings();
		Takpm_Clock::$now += 900;
		$state = $this->scan();
		$this->assertEquals( array_column( $first, 'id' ), array_column( $this->findings(), 'id' ), 'same rows, same ids' );
		$this->assertSame( 0, $state['last']['created'] );
		$this->assertSame( 0, $state['last']['resolved'] );
		$this->assertCount( 2, $this->fired( 'takpm_finding_created' ) );
	}

	public function test_a_finding_resolves_by_itself_when_the_order_changes() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		$this->assertSame( 'open', $this->finding( 'paid_not_processed', 1 )['state'] );
		// The merchant (or the gateway) processes the order.
		$this->order( 1, array( 'status' => 'processing', 'age' => 1, 'paid_ago' => 1 ) );
		Takpm_Clock::$now += 900;
		$state = $this->scan();
		$row = $this->finding( 'paid_not_processed', 1 );
		$this->assertSame( 'resolved', $row['state'] );
		$this->assertSame( 'auto', $row['resolved_by'] );
		$this->assertSame( 1, $state['last']['resolved'] );
	}

	public function test_batches_of_at_most_200_orders_and_the_scan_resumes_where_it_stopped() {
		for ( $i = 1; $i <= 450; $i++ ) {
			$this->order( $i, array( 'status' => 'processing', 'age' => 120, 'paid_ago' => 120 ) );
		}
		Takpm_Scanner::start();
		$state = Takpm_Scanner::state();
		$this->assertSame( 'running', $state['status'] );
		$this->assertSame( 200, $state['scanned'], 'the first batch: 200 orders' );
		$this->assertCount( 1, $this->scheduled( 'takpm_scan_batch' ), 'the next batch is scheduled' );

		// The batch worker dies here. A new request reads the saved state and goes on.
		$saved = $state;
		$this->assertSame( 200, Takpm_Scanner::run_batch() );
		$this->assertSame( 400, Takpm_Scanner::state()['scanned'] );
		$this->assertSame( 50, Takpm_Scanner::run_batch() );
		$state = Takpm_Scanner::state();
		$this->assertSame( 'idle', $state['status'], 'finished' );
		$this->assertSame( 450, $state['last']['scanned'] );
		$this->assertSame( 0, $saved['offset'] - 200 );
		// Every call asked WooCommerce for 200 orders at most, in id order, with a growing offset.
		$offsets = array();
		foreach ( WPStub::$wc_calls as $c ) {
			if ( isset( $c['offset'] ) && isset( $c['date_created'] ) && ! isset( $c['payment_method'] ) ) {
				$this->assertLessThanOrEqual( 200, $c['limit'] );
				$offsets[] = $c['offset'];
			}
		}
		$this->assertSame( array( 0, 200, 400 ), $offsets );
	}

	public function test_exactly_200_orders_take_one_batch_and_one_empty_look() {
		for ( $i = 1; $i <= 200; $i++ ) {
			$this->order( $i, array( 'status' => 'completed', 'age' => 500, 'paid_ago' => 500 ) );
		}
		$state = $this->scan();
		$this->assertSame( 'idle', $state['status'] );
		$this->assertSame( 200, $state['last']['scanned'] );
	}

	public function test_the_batch_size_can_be_lowered_never_raised() {
		for ( $i = 1; $i <= 30; $i++ ) {
			$this->order( $i, array( 'status' => 'completed', 'paid_ago' => 500, 'age' => 500 ) );
		}
		add_filter( 'takpm_scan_batch_size', function () { return 10; } );
		Takpm_Scanner::start();
		$this->assertSame( 10, Takpm_Scanner::state()['scanned'] );
		WPStub::$filters = array();
		add_filter( 'takpm_scan_batch_size', function () { return 5000; } );
		$this->assertSame( 20, Takpm_Scanner::run_batch(), 'the rest (20), never more than 200 anyway' );
		$this->assertLessThanOrEqual( 200, max( array_column( array_filter( WPStub::$wc_calls, function ( $c ) { return isset( $c['offset'] ); } ), 'limit' ) ) );
	}

	public function test_start_does_not_restart_a_run_that_is_under_way() {
		for ( $i = 1; $i <= 250; $i++ ) {
			$this->order( $i, array( 'status' => 'completed', 'paid_ago' => 500, 'age' => 500 ) );
		}
		Takpm_Scanner::start();
		$run = Takpm_Scanner::state();
		WPStub::$as = array(); // the scheduled batch was lost
		Takpm_Clock::$now += 900; // the recurring action fires
		Takpm_Scanner::start();
		$again = Takpm_Scanner::state();
		$this->assertSame( $run['started'], $again['started'], 'the same run' );
		$this->assertSame( $run['scanned'], $again['scanned'] );
		$this->assertCount( 1, $this->scheduled( 'takpm_scan_batch' ), 'but the lost batch is scheduled again' );
	}

	public function test_a_run_that_stopped_for_good_starts_again() {
		for ( $i = 1; $i <= 250; $i++ ) {
			$this->order( $i, array( 'status' => 'completed', 'paid_ago' => 500, 'age' => 500 ) );
		}
		Takpm_Scanner::start();
		Takpm_Clock::$now += Takpm_Scanner::STALE + 1;
		$state = $this->scan();
		$this->assertSame( 'idle', $state['status'] );
		$this->assertSame( 250, $state['last']['scanned'], 'a whole new run' );
	}

	public function test_two_workers_never_run_the_same_batch() {
		for ( $i = 1; $i <= 10; $i++ ) {
			$this->order( $i, array( 'status' => 'completed', 'paid_ago' => 500, 'age' => 500 ) );
		}
		add_filter( 'takpm_scan_batch_size', function () { return 5; } );
		Takpm_Scanner::start();
		$state         = Takpm_Scanner::state();
		$state['lock'] = self::NOW + 100; // another worker holds the batch
		update_option( Takpm_Scanner::STATE_OPTION, $state );
		$this->assertSame( 0, Takpm_Scanner::run_batch() );
		$this->assertSame( 5, Takpm_Scanner::state()['scanned'] );
	}

	public function test_run_batch_without_a_run_does_nothing() {
		$this->assertSame( 0, Takpm_Scanner::run_batch() );
		$this->assertSame( 'idle', Takpm_Scanner::state()['status'] );
	}

	public function test_orders_outside_the_scan_window_are_not_scanned_but_their_findings_still_resolve() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90, 'created_ago' => 60 * 24 * 10 ) );
		$this->scan();
		$this->assertSame( 'open', $this->finding( 'paid_not_processed', 1 )['state'] );

		// The window shrinks to 3 days: the order is out of it, and still on hold.
		$this->settings( array( 'lookback_days' => 3 ) );
		Takpm_Clock::$now += 900;
		$state = $this->scan();
		$this->assertSame( 0, $state['last']['scanned'] - 1, 'looked at through the "unseen" phase' );
		$this->assertSame( 'open', $this->finding( 'paid_not_processed', 1 )['state'], 'still wrong: still open' );

		// It is processed: out of the window, but the scan still sees it and closes the finding.
		$this->order( 1, array( 'status' => 'completed', 'age' => 1, 'created_ago' => 60 * 24 * 10, 'paid_ago' => 1 ) );
		Takpm_Clock::$now += 900;
		$this->scan();
		$this->assertSame( 'resolved', $this->finding( 'paid_not_processed', 1 )['state'] );
	}

	public function test_a_deleted_order_resolves_its_findings() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		unset( WPStub::$orders[1] );
		Takpm_Clock::$now += 900;
		$this->scan();
		$this->assertSame( 'resolved', $this->finding( 'paid_not_processed', 1 )['state'] );
	}

	public function test_switching_a_check_off_closes_its_findings() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		$this->settings( array( 'disabled_checks' => array( 'paid_not_processed' ) ) );
		Takpm_Clock::$now += 900;
		$this->scan();
		$this->assertSame( 'resolved', $this->finding( 'paid_not_processed', 1 )['state'] );
	}

	public function test_the_settings_change_what_is_found() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 50 ) );
		$this->settings( array( 'delay_minutes' => 120 ) );
		$this->scan();
		$this->assertCount( 0, $this->findings() );
		$this->settings( array( 'delay_minutes' => 40 ) );
		Takpm_Clock::$now += 900;
		$this->scan();
		$this->assertCount( 1, $this->findings() );
	}

	public function test_the_hold_stock_setting_drives_the_pending_warning() {
		$this->order( 1, array( 'status' => 'pending', 'age' => 50, 'txn' => '' ) );
		$this->scan();
		$this->assertNotNull( $this->finding( 'stale_pending', 1 ) );
		WPStub::$options['woocommerce_manage_stock'] = 'no';
		Takpm_Clock::$now += 900;
		$this->scan();
		$this->assertSame( 'resolved', $this->finding( 'stale_pending', 1 )['state'] );
	}

	public function test_gateway_silence_is_found_and_resolves_when_a_payment_arrives() {
		// 168 hours of baseline: 56 payments (2 expected per 6 hours), then 4 unpaid orders in the last 3 hours.
		for ( $i = 1; $i <= 56; $i++ ) {
			$this->order( $i, array( 'status' => 'completed', 'created_ago' => 60 * 7 + $i * 170, 'age' => 60 * 7 + $i * 170, 'paid_ago' => 60 * 7 + $i * 170 ) );
		}
		for ( $i = 1; $i <= 4; $i++ ) {
			$this->order( 100 + $i, array( 'status' => 'pending', 'created_ago' => 30 * $i, 'age' => 30 * $i, 'txn' => '', 'total' => '25' ) );
		}
		$this->scan();
		$row = $this->finding( 'webhook_silence', 0 );
		$this->assertNotNull( $row, print_r( $this->findings(), true ) );
		$this->assertSame( 'stripe', $row['gateway'] );
		$this->assertSame( 100.0, (float) $row['amount'] );
		$this->assertSame( 'webhook_silence:stripe', $row['finding_key'] );
		$this->assertSame( 'open', $row['state'] );

		// A payment completes: the silence is over.
		$this->order( 104, array( 'status' => 'processing', 'created_ago' => 120, 'age' => 1, 'paid_ago' => 1, 'total' => '25' ) );
		Takpm_Clock::$now += 900;
		$this->scan();
		$this->assertSame( 'resolved', $this->finding( 'webhook_silence', 0 )['state'] );
	}

	public function test_gateway_silence_can_be_switched_off() {
		for ( $i = 1; $i <= 56; $i++ ) {
			$this->order( $i, array( 'status' => 'completed', 'created_ago' => 60 * 7 + $i * 170, 'age' => 60 * 7 + $i * 170, 'paid_ago' => 60 * 7 + $i * 170 ) );
		}
		for ( $i = 1; $i <= 4; $i++ ) {
			$this->order( 100 + $i, array( 'status' => 'pending', 'created_ago' => 30 * $i, 'age' => 30 * $i, 'txn' => '' ) );
		}
		$this->settings( array( 'disabled_checks' => array( 'webhook_silence' ) ) );
		$this->scan();
		$this->assertNull( $this->finding( 'webhook_silence', 0 ) );
	}

	public function test_the_scan_never_writes_an_order_or_anything_outside_its_own_table_and_options() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->order( 2, array( 'status' => 'cancelled', 'age' => 90 ) );
		$this->order( 3, array( 'status' => 'pending', 'age' => 50, 'txn' => '' ) );
		$before = WPStub::$options;
		$this->scan();
		$this->assertSame( array(), WPStub::$writes, 'no order setter, save, status change, note, refund or stock call' );
		$changed = array_keys( array_diff_key( WPStub::$options, $before ) + array_udiff_assoc( WPStub::$options, $before, function ( $a, $b ) { return $a === $b ? 0 : 1; } ) );
		foreach ( $changed as $option ) {
			$this->assertStringStartsWith( 'takpm_', $option, 'only our own options change' );
		}
		foreach ( $GLOBALS['wpdb']->queries as $q ) {
			$this->assertStringContainsString( 'wp_takpm_findings', $q );
		}
		$this->assertSame( 'on-hold', wc_get_order( 1 )->get_status() );
	}

	public function test_the_scan_completed_action_carries_the_numbers() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		$done = $this->fired( 'takpm_scan_completed' );
		$this->assertCount( 1, $done );
		$this->assertSame( 1, $done[0][1][0]['scanned'] );
		$this->assertSame( 1, $done[0][1][0]['created'] );
	}

	public function test_snoozed_findings_wake_at_the_start_of_a_scan() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 1 )['id'], 'snooze' );
		Takpm_Clock::$now += 7 * 86400 + 60;
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		$this->assertSame( 'open', $this->finding( 'paid_not_processed', 1 )['state'] );
	}

	public function test_old_resolved_findings_are_purged_at_the_end_of_a_run() {
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90 ) );
		$this->scan();
		$this->order( 1, array( 'status' => 'completed', 'age' => 1, 'paid_ago' => 1 ) );
		Takpm_Clock::$now += 900;
		$this->scan();
		$this->assertCount( 1, $this->findings() );
		Takpm_Clock::$now += 61 * 86400;
		$this->scan();
		$this->assertCount( 0, $this->findings() );
	}

	public function test_timezone_of_the_site_changes_nothing_about_ages() {
		foreach ( array( 'UTC', 'Pacific/Auckland', 'America/Los_Angeles', 'Asia/Kolkata' ) as $tz ) {
			WPStub::$options['timezone_string'] = $tz;
			WPStub::$orders = array();
			$GLOBALS['wpdb'] = new WPDB_Fake();
			Takpm_Store::install();
			$this->order( 1, array( 'status' => 'on-hold', 'age' => 31 ) );
			$this->order( 2, array( 'status' => 'on-hold', 'age' => 29 ) );
			$this->scan();
			$this->assertNotNull( $this->finding( 'paid_not_processed', 1 ), $tz );
			$this->assertNull( $this->finding( 'paid_not_processed', 2 ), $tz );
			Takpm_Clock::$now += 900;
		}
	}
}
