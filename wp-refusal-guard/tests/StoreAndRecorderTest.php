<?php
final class StoreAndRecorderTest extends TAKRG_TestCase {

	public function test_table_is_created_with_dbdelta_and_prefix() {
		$this->assertNotEmpty( WPStub::$dbdelta );
		$sql = WPStub::$dbdelta[0];
		$this->assertStringContainsString( 'CREATE TABLE wp_takrg_refusals', $sql );
		$this->assertStringContainsString( 'PRIMARY KEY  (id)', $sql, 'dbDelta needs two spaces after PRIMARY KEY' );
		$this->assertSame( '2', WPStub::$options['takrg_db_version'] );
		$this->assertCount( 3, WPStub::$dbdelta, 'refusals, rules and log tables' );
	}

	public function test_refused_status_is_registered_as_wc_takeed_refused() {
		TAKRG_Recorder::register_status();
		$this->assertSame( 'wc-takeed-refused', $this->fired( 'register_post_status' )[0][1][0] );
		$this->assertArrayHasKey( 'wc-takeed-refused', TAKRG_Recorder::add_status( array() ) );
		$this->assertLessThanOrEqual( 20, strlen( 'wc-takeed-refused' ), 'post_status column is varchar(20)' );
	}

	public function test_status_change_to_refused_stores_normalised_phone_lowercase_email_order_and_date() {
		$this->refuse( 11, array( 'phone' => '20 123 456', 'email' => 'Amira@Example.COM' ) );
		$rows = TAKRG_Store::all();
		$this->assertCount( 1, $rows );
		$this->assertSame( '21620123456', $rows[0]['phone'] );
		$this->assertSame( 'amira@example.com', $rows[0]['email'] );
		$this->assertSame( '11', (string) $rows[0]['order_id'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $rows[0]['created_at'] );
		$this->assertCount( 1, WPStub::$orders[11]->notes );
	}

	public function test_other_statuses_do_not_record_by_default() {
		$o = new WC_Order( 2 );
		TAKRG_Recorder::on_status_changed( 2, 'pending', 'cancelled', $o );
		TAKRG_Recorder::on_status_changed( 2, 'pending', 'completed', $o );
		$this->assertSame( 0, TAKRG_Store::total() );
	}

	public function test_admin_can_choose_other_counted_statuses() {
		$this->set( array( 'statuses' => array( 'cancelled' ) ) );
		TAKRG_Recorder::on_status_changed( 3, 'pending', 'cancelled', new WC_Order( 3 ) );
		$this->assertSame( 1, TAKRG_Store::total() );
		TAKRG_Recorder::on_status_changed( 4, 'pending', 'takeed-refused', new WC_Order( 4 ) );
		$this->assertSame( 1, TAKRG_Store::total(), 'the new status no longer counts when not selected' );
	}

	public function test_same_order_counts_once_even_if_it_re_enters_the_status() {
		$o = $this->refuse( 5 );
		TAKRG_Recorder::on_status_changed( 5, 'on-hold', 'takeed-refused', $o );
		$this->assertSame( 1, TAKRG_Store::total() );
	}

	public function test_leaving_the_counted_status_removes_the_record() {
		$o = $this->refuse( 6 );
		TAKRG_Recorder::on_status_changed( 6, 'takeed-refused', 'completed', $o );
		$this->assertSame( 0, TAKRG_Store::total() );
	}

	public function test_billing_country_reads_a_local_number() {
		$this->set( array( 'default_country' => 'TN' ) );
		$this->refuse( 7, array( 'phone' => '010 1234 5678', 'country' => 'EG' ) );
		$this->assertSame( '201012345678', TAKRG_Store::all()[0]['phone'] );
	}

	public function test_order_without_phone_and_email_stores_nothing() {
		$o = new WC_Order( 8, array( 'phone' => '', 'email' => '' ) );
		TAKRG_Recorder::on_status_changed( 8, 'on-hold', 'takeed-refused', $o );
		$this->assertSame( 0, TAKRG_Store::total() );
	}

	public function test_count_matches_phone_or_email_and_counts_a_record_once() {
		$this->refuse( 1, array( 'phone' => '20 123 456', 'email' => 'a@x.com' ) );
		$this->refuse( 2, array( 'phone' => '99 888 777', 'email' => 'a@x.com' ) );
		$this->refuse( 3, array( 'phone' => '20123456', 'email' => 'other@x.com' ) );
		$this->assertSame( 3, TAKRG_Store::count( '21620123456', 'a@x.com' ), 'phone matches 1+3, email matches 1+2, record 1 counts once' );
		$this->assertSame( 2, TAKRG_Store::count( '21620123456', '' ) );
		$this->assertSame( 2, TAKRG_Store::count( '', 'a@x.com' ) );
		$this->assertSame( 0, TAKRG_Store::count( '', '' ) );
		$this->assertSame( 0, TAKRG_Store::count( '21600000000', 'none@x.com' ) );
	}

	public function test_signal_from_another_plugin_counts_and_the_filter_can_add_signals() {
		do_action( 'takrg_signal' ); // recorded by fired list only: the real action is wired by init().
		TAKRG_Recorder::init();
		foreach ( WPStub::$actions['takrg_signal'] as $cb ) {
			$cb( '+216 20 123 456', 'S@x.com', 0, 'takeed' );
		}
		$this->assertSame( 1, TAKRG_Store::count( '21620123456', '' ) );
		$this->assertSame( 'takeed', TAKRG_Store::all()[0]['source'] );
		$this->assertSame( 1, takrg_record_refusal( '+216 99 000 111' ) > 0 ? 1 : 0 );
		add_filter( 'takrg_refusal_count', function ( $n ) { return $n + 5; } );
		$this->assertSame( 6, takrg_get_refusal_count( '20 123 456' ) );
	}

	public function test_record_action_fires_for_integrations() {
		TAKRG_Store::add( '21620123456', '', 0, 'manual' );
		$this->assertCount( 1, $this->fired( 'takrg_refusal_recorded' ) );
	}

	public function test_bulk_action_marks_orders() {
		$o                  = new WC_Order( 9 );
		WPStub::$orders[9] = $o;
		$this->assertArrayHasKey( 'mark_takeed-refused', TAKRG_Recorder::bulk_actions( array() ) );
		TAKRG_Recorder::handle_bulk( 'u', 'mark_takeed-refused', array( 9 ) );
		$this->assertSame( 'takeed-refused', $o->status );
		WPStub::$caps['manage_woocommerce'] = false;
		$o->status                        = 'on-hold';
		TAKRG_Recorder::handle_bulk( 'u', 'mark_takeed-refused', array( 9 ) );
		$this->assertSame( 'on-hold', $o->status );
	}
}
