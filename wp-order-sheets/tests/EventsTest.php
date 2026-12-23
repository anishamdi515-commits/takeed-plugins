<?php
/**
 * Order hooks to queue.
 */
class EventsTest extends Takeos_TestCase {

	public function test_hooks_are_registered_on_boot() {
		WPStub::$actions = array();
		Takeos_Events::init();
		foreach ( array( 'woocommerce_new_order', 'woocommerce_order_status_changed', 'woocommerce_update_order', 'woocommerce_order_refunded', 'woocommerce_trash_order', 'woocommerce_untrash_order', 'trashed_post', 'untrashed_post' ) as $hook ) {
			$this->assertArrayHasKey( $hook, WPStub::$actions, $hook );
		}
	}

	public function test_new_order_queues_one_created_event_and_schedules_a_run() {
		$order = $this->order( 101 );
		Takeos_Events::on_new( 101, $order );
		$rows = $GLOBALS['wpdb']->queue();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'created', $rows[0]['event'] );
		$this->assertSame( array( self::NOW + 10 ), array_column( $this->scheduled( 'takeos_process_queue' ), 'time' ) );
	}

	public function test_a_whole_checkout_gives_one_row() {
		$order = $this->order( 101, array( 'status' => 'pending' ) );
		Takeos_Events::on_new( 101, $order );
		Takeos_Events::on_update( 101, $order );
		$order->d['status'] = 'processing';
		Takeos_Events::on_status( 101, 'pending', 'processing', $order );
		Takeos_Events::on_update( 101, $order );
		$this->assertCount( 1, $GLOBALS['wpdb']->queue() );
		$this->assertSame( 'created', $GLOBALS['wpdb']->queue()[0]['event'] );
		$this->assertCount( 1, $this->scheduled( 'takeos_process_queue' ), 'one run scheduled' );
	}

	public function test_checkout_drafts_are_ignored() {
		$order = $this->order( 101, array( 'status' => 'checkout-draft' ) );
		Takeos_Events::on_new( 101, $order );
		Takeos_Events::on_update( 101, $order );
		Takeos_Events::on_status( 101, 'pending', 'checkout-draft', $order );
		$this->assertSame( array(), $GLOBALS['wpdb']->queue() );
	}

	public function test_leaving_the_draft_is_the_creation() {
		$order = $this->order( 101, array( 'status' => 'processing' ) );
		Takeos_Events::on_status( 101, 'checkout-draft', 'processing', $order );
		$this->assertSame( 'created', $GLOBALS['wpdb']->queue()[0]['event'] );
	}

	public function test_status_change_refund_and_trash() {
		$this->order( 101 );
		Takeos_Events::on_status( 101, 'processing', 'completed' );
		$this->assertSame( 'status', $GLOBALS['wpdb']->queue()[0]['event'] );
		Takeos_Events::on_refund( 101, 555 );
		$this->assertSame( 'refunded', $GLOBALS['wpdb']->queue()[0]['event'] );
		Takeos_Events::on_trash( 101 );
		$this->assertSame( 'trashed', $GLOBALS['wpdb']->queue()[0]['event'] );
		$this->assertCount( 1, $GLOBALS['wpdb']->queue() );
	}

	public function test_untrash_is_a_status_change() {
		$this->order( 101 );
		Takeos_Events::on_untrash( 101 );
		$this->assertSame( 'status', $GLOBALS['wpdb']->queue()[0]['event'] );
	}

	public function test_legacy_trash_only_for_shop_orders() {
		$this->order( 101 );
		$this->order( 102 );
		WPStub::$post_types = array( 101 => 'shop_order', 102 => 'page' );
		Takeos_Events::on_trashed_post( 101 );
		Takeos_Events::on_trashed_post( 102 );
		Takeos_Events::on_untrashed_post( 102 );
		$rows = $GLOBALS['wpdb']->queue();
		$this->assertCount( 1, $rows );
		$this->assertSame( '101', (string) $rows[0]['order_id'] );
		Takeos_Events::on_untrashed_post( 101 );
		$this->assertSame( 'status', $GLOBALS['wpdb']->queue()[0]['event'] );
	}

	public function test_refund_objects_are_not_orders() {
		WPStub::$orders[300] = new WC_Order_Refund();
		Takeos_Events::add( 300, 'created' );
		$this->assertSame( array(), $GLOBALS['wpdb']->queue() );
	}

	public function test_should_send_filter() {
		add_filter( 'takeos_should_send', function ( $send, $id ) { return 102 !== $id; }, 10, 2 );
		$this->order( 101 );
		$this->order( 102 );
		Takeos_Events::on_new( 101 );
		Takeos_Events::on_new( 102 );
		$this->assertSame( array( '101' ), array_map( 'strval', array_column( $GLOBALS['wpdb']->queue(), 'order_id' ) ) );
	}

	public function test_an_error_never_reaches_the_checkout() {
		add_filter( 'takeos_should_send', function () { throw new RuntimeException( 'boom' ); } );
		$this->order( 101 );
		Takeos_Events::on_new( 101 );
		$this->assertSame( array( 'Order 101: boom' ), WPStub::$logged );
	}

	public function test_unknown_order_id_is_still_queued_and_skipped_later() {
		Takeos_Events::add( 777, 'edited' );
		$this->assertCount( 1, $GLOBALS['wpdb']->queue() );
		$this->connect();
		Takeos_Queue::$now += 20;
		Takeos_Dispatcher::run();
		$this->assertSame( 'skipped', $GLOBALS['wpdb']->queue()[0]['status'] );
	}

	public function test_action_scheduler_not_ready_waits_for_its_init() {
		WPStub::$did = array();
		$this->order( 101 );
		Takeos_Events::on_new( 101 );
		$this->assertSame( array(), WPStub::$as );
		$this->assertArrayHasKey( 'action_scheduler_init', WPStub::$actions );
		WPStub::$did = array( 'action_scheduler_init' => 1 );
		foreach ( WPStub::$actions['action_scheduler_init'] as $cb ) {
			$cb();
		}
		$this->assertCount( 1, $this->scheduled( 'takeos_process_queue' ) );
	}

	public function test_an_earlier_run_replaces_a_later_one() {
		as_schedule_single_action( self::NOW + 43200, 'takeos_process_queue', array(), 'takeos' );
		$this->order( 101 );
		Takeos_Events::on_new( 101 );
		$this->assertSame( array( self::NOW + 10 ), array_column( $this->scheduled( 'takeos_process_queue' ), 'time' ) );
	}

	public function test_a_later_run_does_not_replace_an_earlier_one() {
		as_schedule_single_action( self::NOW + 5, 'takeos_process_queue', array(), 'takeos' );
		$this->order( 101 );
		Takeos_Events::on_new( 101 );
		$this->assertSame( array( self::NOW + 5 ), array_column( $this->scheduled( 'takeos_process_queue' ), 'time' ) );
	}
}
