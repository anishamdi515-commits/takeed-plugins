<?php
/**
 * "Send past orders".
 */
class BackfillTest extends Takeos_TestCase {

	private function shop( $n ) {
		WPStub::$query = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$this->order( 5000 + $i );
			WPStub::$query[] = 5000 + $i;
		}
	}

	public function test_start_saves_the_state_and_schedules_the_first_batch() {
		$this->shop( 120 );
		$state = Takeos_Backfill::start( '2025-01-01', '2025-12-31', array( 'wc-completed' ) );
		$this->assertSame( 'running', $state['status'] );
		$this->assertSame( 120, $state['total'] );
		$this->assertSame( array( 'wc-completed' ), $state['statuses'] );
		$this->assertCount( 1, $this->scheduled( 'takeos_backfill_batch' ) );
		$this->assertSame( $state, Takeos_Backfill::state() );
	}

	public function test_query_uses_the_range_the_statuses_and_ids() {
		$this->shop( 3 );
		Takeos_Backfill::start( '2025-01-01', '2025-01-31', array( 'wc-processing', 'wc-bogus' ) );
		Takeos_Backfill::run_batch();
		$args = $this->fired( 'wc_get_orders' )[1][1][0];
		$this->assertSame( '2025-01-01...2025-01-31', $args['date_created'] );
		$this->assertSame( array( 'wc-processing' ), $args['status'] );
		$this->assertSame( 'ids', $args['return'] );
		$this->assertSame( 50, $args['limit'] );
		$this->assertSame( 'shop_order', $args['type'] );
	}

	public function test_no_status_means_every_status_but_drafts() {
		$this->shop( 1 );
		Takeos_Backfill::start( '', '', array() );
		Takeos_Backfill::run_batch();
		$args = $this->fired( 'wc_get_orders' )[1][1][0];
		$this->assertNotContains( 'wc-checkout-draft', $args['status'] );
		$this->assertContains( 'wc-completed', $args['status'] );
		$this->assertStringStartsWith( '2000-01-01...', $args['date_created'] );
	}

	public function test_120_orders_in_batches_of_50() {
		$this->shop( 120 );
		Takeos_Backfill::start( '', '', array() );
		$this->assertSame( 50, Takeos_Backfill::run_batch() );
		$this->assertSame( 50, Takeos_Backfill::state()['done'] );
		$this->assertSame( 41, Takeos_Backfill::percent( Takeos_Backfill::state() ) );
		$this->assertSame( 50, Takeos_Backfill::run_batch() );
		$this->assertSame( 20, Takeos_Backfill::run_batch() );
		$state = Takeos_Backfill::state();
		$this->assertSame( 'done', $state['status'] );
		$this->assertSame( 120, $state['done'] );
		$this->assertSame( 100, Takeos_Backfill::percent( $state ) );
		$this->assertCount( 120, $GLOBALS['wpdb']->queue() );
		$this->assertSame( array( 'backfill' ), array_values( array_unique( array_column( $GLOBALS['wpdb']->queue(), 'event' ) ) ) );
		$this->assertSame( 0, Takeos_Backfill::run_batch(), 'nothing once done' );
	}

	public function test_a_range_of_exactly_50_ends_with_an_empty_batch() {
		$this->shop( 50 );
		Takeos_Backfill::start( '', '', array() );
		$this->assertSame( 50, Takeos_Backfill::run_batch() );
		$this->assertSame( 'running', Takeos_Backfill::state()['status'] );
		$this->assertSame( 0, Takeos_Backfill::run_batch() );
		$this->assertSame( 'done', Takeos_Backfill::state()['status'] );
	}

	public function test_backfill_does_not_duplicate_orders_already_waiting() {
		$this->shop( 3 );
		Takeos_Queue::enqueue( 5001, 'created' );
		Takeos_Backfill::start( '', '', array() );
		Takeos_Backfill::run_batch();
		$this->assertCount( 3, $GLOBALS['wpdb']->queue() );
	}

	public function test_cancel_then_resume_continues_from_the_saved_page() {
		$this->shop( 120 );
		Takeos_Backfill::start( '', '', array() );
		Takeos_Backfill::run_batch();
		Takeos_Backfill::cancel();
		$this->assertSame( 'cancelled', Takeos_Backfill::state()['status'] );
		$this->assertSame( array(), $this->scheduled( 'takeos_backfill_batch' ) );
		$this->assertSame( 0, Takeos_Backfill::run_batch(), 'a cancelled backfill does nothing' );
		$this->assertTrue( Takeos_Backfill::resume() );
		$this->assertSame( 2, Takeos_Backfill::state()['page'] );
		$this->assertSame( 50, Takeos_Backfill::run_batch() );
		$this->assertSame( 20, Takeos_Backfill::run_batch() );
		$this->assertCount( 120, $GLOBALS['wpdb']->queue() );
	}

	public function test_resume_refuses_a_finished_backfill() {
		$this->assertFalse( Takeos_Backfill::resume() );
		$this->shop( 1 );
		Takeos_Backfill::start( '', '', array() );
		Takeos_Backfill::run_batch();
		$this->assertFalse( Takeos_Backfill::resume() );
	}

	public function test_dates_are_validated() {
		$this->assertSame( '2025-02-28', Takeos_Backfill::sanitize_date( '2025-02-28' ) );
		$this->assertSame( '', Takeos_Backfill::sanitize_date( '2025-02-30' ) );
		$this->assertSame( '', Takeos_Backfill::sanitize_date( '28/02/2025' ) );
		$this->assertSame( '', Takeos_Backfill::sanitize_date( "2025-01-01' OR 1=1" ) );
	}

	public function test_reversed_range_is_an_error() {
		$r = Takeos_Backfill::start( '2025-12-31', '2025-01-01', array() );
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( 'idle', Takeos_Backfill::state()['status'] );
	}

	public function test_watchdog_resumes_a_stalled_backfill() {
		$this->shop( 120 );
		Takeos_Backfill::start( '', '', array() );
		WPStub::$as = array();
		$state            = Takeos_Backfill::state();
		$state['updated'] = time() - 3600;
		update_option( 'takeos_backfill', $state );
		Takeos_Plugin::watchdog();
		$this->assertCount( 1, $this->scheduled( 'takeos_backfill_batch' ) );
	}

	public function test_batches_schedule_the_queue() {
		$this->shop( 2 );
		Takeos_Backfill::start( '', '', array() );
		Takeos_Backfill::run_batch();
		$this->assertNotEmpty( $this->scheduled( 'takeos_process_queue' ) );
	}
}
