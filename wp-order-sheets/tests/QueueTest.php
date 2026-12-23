<?php
/**
 * Queue state machine and debounce.
 */
class QueueTest extends Takeos_TestCase {

	public function test_install_creates_the_table_and_the_version() {
		$this->assertTrue( $GLOBALS['wpdb']->table_exists( 'wp_takeos_queue' ) );
		$this->assertSame( '1', get_option( 'takeos_db_version' ) );
	}

	public function test_enqueue_adds_one_pending_row_due_after_the_debounce() {
		$id  = Takeos_Queue::enqueue( 101, 'created' );
		$row = $this->row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '101', (string) $row['order_id'] );
		$this->assertSame( 'created', $row['event'] );
		$this->assertSame( '0', (string) $row['attempts'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW + 10 ), $row['next_try'] );
	}

	public function test_enqueue_ignores_order_zero() {
		$this->assertSame( 0, Takeos_Queue::enqueue( 0, 'created' ) );
		$this->assertSame( array(), $GLOBALS['wpdb']->queue() );
	}

	public function test_debounce_merges_events_of_one_order_into_one_row() {
		$a = Takeos_Queue::enqueue( 101, 'created' );
		$b = Takeos_Queue::enqueue( 101, 'edited' );
		$c = Takeos_Queue::enqueue( 101, 'status' );
		$this->assertSame( $a, $b );
		$this->assertSame( $a, $c );
		$this->assertCount( 1, $GLOBALS['wpdb']->queue() );
		$this->assertSame( 'created', $this->row( $a )['event'] );
	}

	public function test_debounce_keeps_one_row_per_order() {
		Takeos_Queue::enqueue( 101, 'created' );
		Takeos_Queue::enqueue( 102, 'created' );
		Takeos_Queue::enqueue( 101, 'edited' );
		Takeos_Queue::enqueue( 102, 'refunded' );
		$rows = $GLOBALS['wpdb']->queue();
		$this->assertCount( 2, $rows );
		$this->assertSame( 'refunded', $rows[1]['event'] );
	}

	public static function merges() {
		return array(
			'created then edited'   => array( 'created', 'edited', 'created' ),
			'created then status'   => array( 'created', 'status', 'created' ),
			'created then refunded' => array( 'created', 'refunded', 'refunded' ),
			'status then edited'    => array( 'status', 'edited', 'edited' ),
			'edited then trashed'   => array( 'edited', 'trashed', 'trashed' ),
			'trashed then edited'   => array( 'trashed', 'edited', 'trashed' ),
			'trashed then status'   => array( 'trashed', 'status', 'status' ),
			'backfill then edited'  => array( 'backfill', 'edited', 'edited' ),
		);
	}

	/**
	 * @dataProvider merges
	 */
	public function test_merge_event( $old, $new, $kept ) {
		$this->assertSame( $kept, Takeos_Queue::merge_event( $old, $new ) );
	}

	public function test_a_pending_retry_keeps_its_back_off_when_the_order_changes_again() {
		$id = $this->queued();
		Takeos_Queue::mark_retry( Takeos_Queue::claim_due( 10 )[0], 'HTTP 503' );
		$before = $this->row( $id );
		Takeos_Queue::enqueue( 101, 'edited' );
		$after = $this->row( $id );
		$this->assertSame( $before['next_try'], $after['next_try'] );
		$this->assertSame( '1', (string) $after['attempts'] );
	}

	public function test_a_new_event_revives_a_failed_row_with_fresh_tries() {
		$id = $this->queued();
		$this->fail_times( $id, 8 );
		$this->assertSame( 'failed', $this->row( $id )['status'] );
		$this->assertSame( $id, Takeos_Queue::enqueue( 101, 'status' ) );
		$row = $this->row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '0', (string) $row['attempts'] );
		$this->assertSame( '', $row['last_error'] );
	}

	public function test_an_event_during_sending_gets_a_new_row() {
		$id = $this->queued();
		Takeos_Queue::claim_due( 10 );
		$new = Takeos_Queue::enqueue( 101, 'status' );
		$this->assertNotSame( $id, $new );
		$this->assertSame( 'sending', $this->row( $id )['status'] );
		$this->assertSame( 'pending', $this->row( $new )['status'] );
	}

	public function test_claim_takes_only_due_rows() {
		Takeos_Queue::enqueue( 101, 'created' );
		$this->assertSame( array(), Takeos_Queue::claim_due( 10 ), 'not due during the debounce' );
		Takeos_Queue::$now = self::NOW + 10;
		$this->assertCount( 1, Takeos_Queue::claim_due( 10 ) );
	}

	public function test_claim_marks_rows_sending_and_never_twice() {
		$this->queued( 101 );
		Takeos_Queue::enqueue( 102, 'created' );
		Takeos_Queue::enqueue( 103, 'created' );
		Takeos_Queue::$now = self::NOW + 20;
		$first = Takeos_Queue::claim_due( 2 );
		$this->assertCount( 2, $first );
		$this->assertSame( 'sending', $first[0]['status'] );
		$this->assertNotSame( '', $first[0]['claim'] );
		$second = Takeos_Queue::claim_due( 10 );
		$this->assertCount( 1, $second );
		$this->assertSame( '103', (string) $second[0]['order_id'] );
		$this->assertSame( array(), Takeos_Queue::claim_due( 10 ) );
	}

	public function test_claim_order_is_oldest_due_first() {
		Takeos_Queue::enqueue( 201, 'created' );
		Takeos_Queue::$now = self::NOW + 1;
		Takeos_Queue::enqueue( 202, 'created' );
		Takeos_Queue::$now = self::NOW + 100;
		$rows = Takeos_Queue::claim_due( 10 );
		$this->assertSame( array( '201', '202' ), array_map( 'strval', array_column( $rows, 'order_id' ) ) );
	}

	public function test_a_stale_sending_row_is_claimed_again() {
		$id = $this->queued();
		Takeos_Queue::claim_due( 10 );
		Takeos_Queue::$now += 300;
		$this->assertSame( array(), Takeos_Queue::claim_due( 10 ), 'still in flight after 5 minutes' );
		Takeos_Queue::$now += 400;
		$rows = Takeos_Queue::claim_due( 10 );
		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $id, (string) $rows[0]['id'] );
	}

	public function test_mark_sent() {
		$id = $this->queued();
		Takeos_Queue::claim_due( 10 );
		Takeos_Queue::mark_sent( $id, 'abc' );
		$row = $this->row( $id );
		$this->assertSame( 'sent', $row['status'] );
		$this->assertSame( 'abc', $row['payload_hash'] );
		$this->assertSame( '', $row['claim'] );
	}

	public function test_retry_follows_the_back_off_then_fails_after_8_tries() {
		$id     = $this->queued();
		$expect = array( 60, 300, 1800, 7200, 43200, 43200, 43200 );
		foreach ( $expect as $i => $delay ) {
			$row    = Takeos_Queue::claim_due( 10 )[0];
			$status = Takeos_Queue::mark_retry( $row, 'HTTP 503' );
			$this->assertSame( 'pending', $status );
			$saved = $this->row( $id );
			$this->assertSame( (string) ( $i + 1 ), (string) $saved['attempts'] );
			$this->assertSame( gmdate( 'Y-m-d H:i:s', Takeos_Queue::$now + $delay ), $saved['next_try'], 'delay after try ' . ( $i + 1 ) );
			Takeos_Queue::$now += $delay;
		}
		$status = Takeos_Queue::mark_retry( Takeos_Queue::claim_due( 10 )[0], 'HTTP 503' );
		$this->assertSame( 'failed', $status );
		$this->assertSame( '8', (string) $this->row( $id )['attempts'] );
		$this->assertSame( 'HTTP 503', $this->row( $id )['last_error'] );
	}

	public function test_a_failed_row_is_never_claimed_and_never_deleted() {
		$id = $this->queued();
		$this->fail_times( $id, 8 );
		Takeos_Queue::$now += 10 * DAY_IN_SECONDS;
		$this->assertSame( array(), Takeos_Queue::claim_due( 10 ) );
		Takeos_Queue::purge( 1 );
		$this->assertSame( 'failed', $this->row( $id )['status'] );
	}

	public function test_resend_puts_a_failed_row_back_now() {
		$id = $this->queued();
		$this->fail_times( $id, 8 );
		$this->assertTrue( Takeos_Queue::resend( $id ) );
		$row = $this->row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '0', (string) $row['attempts'] );
		$this->assertSame( 'resend', $row['event'] );
		$this->assertCount( 1, Takeos_Queue::claim_due( 10 ) );
	}

	public function test_resend_refuses_a_row_that_is_not_failed() {
		$id = $this->queued();
		$this->assertFalse( Takeos_Queue::resend( $id ) );
		$this->assertFalse( Takeos_Queue::resend( 999 ) );
	}

	public function test_resend_all_failed() {
		$a = $this->queued( 101 );
		$b = $this->queued( 102 );
		$c = $this->queued( 103 );
		$this->fail_times( $a, 8 );
		$this->fail_times( $b, 8 );
		$this->assertSame( 2, Takeos_Queue::resend_all_failed() );
		$this->assertSame( 'pending', $this->row( $a )['status'] );
		$this->assertSame( 'pending', $this->row( $b )['status'] );
		$this->assertSame( 0, Takeos_Queue::counts()['failed'] );
		$this->assertSame( 'pending', $this->row( $c )['status'] );
	}

	public function test_counts() {
		$a = $this->queued( 101 );
		$this->queued( 102 );
		$this->fail_times( $a, 8 );
		$counts = Takeos_Queue::counts();
		$this->assertSame( 1, $counts['failed'] );
		$this->assertSame( 1, $counts['pending'] );
		$this->assertSame( 0, $counts['sent'] );
	}

	public function test_purge_removes_old_confirmed_rows_only() {
		$a = $this->queued( 101 );
		$b = $this->queued( 102 );
		Takeos_Queue::claim_due( 10 );
		Takeos_Queue::mark_sent( $a, 'h' );
		Takeos_Queue::mark_skipped( $b, 'unchanged' );
		$c = Takeos_Queue::enqueue( 103, 'created' );
		Takeos_Queue::$now += 31 * DAY_IN_SECONDS;
		$this->assertSame( 2, Takeos_Queue::purge( 30 ) );
		$this->assertNull( $this->row( $a ) );
		$this->assertNotNull( $this->row( $c ) );
	}

	public function test_last_sent_hash_is_the_newest_confirmed_one() {
		$a = $this->queued( 101 );
		Takeos_Queue::claim_due( 10 );
		Takeos_Queue::mark_sent( $a, 'first' );
		$b = Takeos_Queue::enqueue( 101, 'edited' );
		Takeos_Queue::$now += 20;
		Takeos_Queue::claim_due( 10 );
		Takeos_Queue::mark_sent( $b, 'second' );
		$this->assertSame( 'second', Takeos_Queue::last_sent_hash( 101 ) );
		$this->assertSame( '', Takeos_Queue::last_sent_hash( 999 ) );
	}

	public function test_next_due() {
		$this->assertSame( 0, Takeos_Queue::next_due() );
		Takeos_Queue::enqueue( 101, 'created' );
		$this->assertSame( self::NOW + 10, Takeos_Queue::next_due() );
	}

	public function test_rows_for_the_log_newest_first_and_filtered() {
		$a = $this->queued( 101 );
		$this->queued( 102 );
		$this->fail_times( $a, 8 );
		$this->assertSame( array( '102', '101' ), array_map( 'strval', array_column( Takeos_Queue::rows(), 'order_id' ) ) );
		$this->assertSame( array( '101' ), array_map( 'strval', array_column( Takeos_Queue::rows( 'failed' ), 'order_id' ) ) );
	}

	public function test_long_errors_are_cut_and_cleaned() {
		$id = $this->queued();
		Takeos_Queue::mark_retry( Takeos_Queue::claim_due( 10 )[0], '<b>' . str_repeat( 'x', 400 ) . '</b>' );
		$err = $this->row( $id )['last_error'];
		$this->assertSame( 250, strlen( $err ) );
		$this->assertStringNotContainsString( '<b>', $err );
	}

	/** Fails a row n times (as if n sends had failed). */
	private function fail_times( $id, $n ) {
		for ( $i = 0; $i < $n; $i++ ) {
			Takeos_Queue::mark_retry( Takeos_Queue::get( $id ), 'HTTP 503' );
		}
	}
}
