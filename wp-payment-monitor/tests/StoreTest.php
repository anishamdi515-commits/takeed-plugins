<?php
final class StoreTest extends Takpm_TestCase {

	private function fnd( $check, $order_id, array $o = array() ) {
		return $this->found( $check, $order_id, $o );
	}

	public function test_install_creates_the_table_and_records_the_db_version() {
		$this->assertTrue( $GLOBALS['wpdb']->table_exists( 'wp_takpm_findings' ) );
		$this->assertSame( '1', get_option( 'takpm_db_version' ) );
	}

	public function test_a_new_finding_is_open_and_complete() {
		$this->fnd( 'paid_not_processed', 7, array( 'amount' => 12.5 ) );
		$row = $this->finding( 'paid_not_processed', 7 );
		$this->assertSame( 'open', $row['state'] );
		$this->assertSame( 'paid_not_processed:7', $row['finding_key'] );
		$this->assertSame( 12.5, (float) $row['amount'] );
		$this->assertSame( '1', (string) $row['active'] );
		$this->assertSame( 'stripe', $row['gateway'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW ), $row['first_seen'] );
	}

	public function test_the_same_finding_is_never_created_twice() {
		for ( $i = 0; $i < 5; $i++ ) {
			Takpm_Clock::$now = self::NOW + $i * 900;
			$this->fnd( 'paid_not_processed', 7 );
		}
		$this->assertCount( 1, $this->findings() );
		$this->assertCount( 1, $this->fired( 'takpm_finding_created' ), 'announced once' );
		$row = $this->finding( 'paid_not_processed', 7 );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW ), $row['first_seen'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW + 4 * 900 ), $row['last_seen'] );
	}

	public function test_an_existing_finding_is_updated_in_place() {
		$this->fnd( 'paid_not_processed', 7, array( 'amount' => 50 ) );
		$this->fnd( 'paid_not_processed', 7, array( 'amount' => 80 ) );
		$this->assertCount( 1, $this->findings() );
		$this->assertSame( 80.0, (float) $this->finding( 'paid_not_processed', 7 )['amount'] );
	}

	public function test_two_checks_on_one_order_are_two_findings() {
		$n1 = Takpm_Checks::normalize( array( 'reason' => 'paid_not_processed', 'amount' => 5, 'gateway' => 'g' ), 'paid_not_processed', array( 'id' => 8 ), $this->ctx() );
		$n2 = Takpm_Checks::normalize( array( 'reason' => 'duplicate_txn', 'amount' => 5, 'gateway' => 'g' ), 'duplicate_txn', array( 'id' => 8 ), $this->ctx() );
		Takpm_Store::reconcile_order( 8, array( $n1, $n2 ) );
		$this->assertCount( 2, $this->findings() );
		// One of them goes away: only that one resolves.
		$stats = Takpm_Store::reconcile_order( 8, array( $n2 ) );
		$this->assertSame( 1, $stats['resolved'] );
		$this->assertSame( 'resolved', $this->finding( 'paid_not_processed', 8 )['state'] );
		$this->assertSame( 'open', $this->finding( 'duplicate_txn', 8 )['state'] );
	}

	public function test_when_the_order_changes_the_finding_resolves_by_itself() {
		$this->fnd( 'paid_not_processed', 7 );
		$stats = Takpm_Store::reconcile_order( 7, array() );
		$this->assertSame( 1, $stats['resolved'] );
		$row = $this->finding( 'paid_not_processed', 7 );
		$this->assertSame( 'resolved', $row['state'] );
		$this->assertSame( 'auto', $row['resolved_by'] );
		$this->assertSame( '0', (string) $row['active'] );
		$this->assertCount( 1, $this->fired( 'takpm_finding_resolved' ) );
		// Nothing more happens on the next scan.
		$this->assertSame( 0, Takpm_Store::reconcile_order( 7, array() )['resolved'] );
		$this->assertCount( 1, $this->fired( 'takpm_finding_resolved' ) );
	}

	public function test_a_finding_that_comes_back_is_a_new_episode() {
		$this->fnd( 'paid_not_processed', 7 );
		Takpm_Store::reconcile_order( 7, array() );
		Takpm_Clock::$now = self::NOW + 86400;
		$stats = Takpm_Store::reconcile_order( 7, array( Takpm_Checks::normalize( array( 'reason' => 'paid_not_processed', 'amount' => 9, 'gateway' => 'stripe' ), 'paid_not_processed', array( 'id' => 7 ), $this->ctx() ) ) );
		$this->assertSame( 1, $stats['reopened'] );
		$row = $this->finding( 'paid_not_processed', 7 );
		$this->assertSame( 'open', $row['state'] );
		$this->assertSame( '', $row['resolved_by'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW + 86400 ), $row['first_seen'] );
		$this->assertCount( 1, $this->findings(), 'the same row, never a second one' );
		$this->assertCount( 2, $this->fired( 'takpm_finding_created' ) );
	}

	public function test_dismissed_stays_dismissed_while_the_condition_lasts_and_resolves_when_it_ends() {
		$this->fnd( 'paid_not_processed', 7 );
		$id = (int) $this->finding( 'paid_not_processed', 7 )['id'];
		$this->assertTrue( Takpm_Store::transition( $id, 'dismiss' ) );
		$this->fnd( 'paid_not_processed', 7 );
		$this->assertSame( 'dismissed', $this->finding( 'paid_not_processed', 7 )['state'] );
		Takpm_Store::reconcile_order( 7, array() );
		$this->assertSame( 'resolved', $this->finding( 'paid_not_processed', 7 )['state'] );
		$this->fnd( 'paid_not_processed', 7 );
		$this->assertSame( 'open', $this->finding( 'paid_not_processed', 7 )['state'], 'a dismissed problem that went away and came back is shown again' );
	}

	public function test_snooze_hides_for_seven_days_then_opens_again() {
		$this->fnd( 'paid_not_processed', 7 );
		$id = (int) $this->finding( 'paid_not_processed', 7 )['id'];
		$this->assertTrue( Takpm_Store::transition( $id, 'snooze' ) );
		$row = $this->finding( 'paid_not_processed', 7 );
		$this->assertSame( 'snoozed', $row['state'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW + 7 * 86400 ), $row['snooze_until'] );
		$this->assertCount( 0, Takpm_Store::query()['rows'], 'not in the open inbox' );

		Takpm_Clock::$now = self::NOW + 7 * 86400 - 1;
		$this->fnd( 'paid_not_processed', 7 );
		$this->assertSame( 'snoozed', $this->finding( 'paid_not_processed', 7 )['state'] );

		Takpm_Clock::$now = self::NOW + 7 * 86400;
		$this->fnd( 'paid_not_processed', 7 );
		$this->assertSame( 'open', $this->finding( 'paid_not_processed', 7 )['state'] );
	}

	public function test_wake_snoozed_opens_expired_snoozes_without_a_scan() {
		$this->fnd( 'paid_not_processed', 7 );
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 7 )['id'], 'snooze' );
		Takpm_Clock::$now = self::NOW + 8 * 86400;
		Takpm_Store::wake_snoozed();
		$this->assertSame( 'open', $this->finding( 'paid_not_processed', 7 )['state'] );
	}

	public function test_mark_resolved_by_the_user_holds_while_nothing_changes() {
		$this->fnd( 'paid_not_processed', 7, array( 'amount' => 50 ) );
		$id = (int) $this->finding( 'paid_not_processed', 7 )['id'];
		$this->assertTrue( Takpm_Store::transition( $id, 'resolve' ) );
		$row = $this->finding( 'paid_not_processed', 7 );
		$this->assertSame( 'user', $row['resolved_by'] );
		$this->assertCount( 1, $this->fired( 'takpm_finding_resolved' ) );
		$this->fnd( 'paid_not_processed', 7, array( 'amount' => 50 ) );
		$this->assertSame( 'resolved', $this->finding( 'paid_not_processed', 7 )['state'], 'same condition: stays closed' );
	}

	public function test_a_finding_resolved_by_the_user_opens_again_when_what_is_wrong_changes() {
		$this->fnd( 'paid_not_processed', 7, array( 'amount' => 50 ) );
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 7 )['id'], 'resolve' );
		$this->fnd( 'paid_not_processed', 7, array( 'amount' => 75 ) );
		$row = $this->finding( 'paid_not_processed', 7 );
		$this->assertSame( 'open', $row['state'] );
		$this->assertSame( '', $row['resolved_by'] );
	}

	public function test_a_user_resolved_finding_that_cleared_and_came_back_opens_again() {
		$this->fnd( 'paid_not_processed', 7 );
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 7 )['id'], 'resolve' );
		Takpm_Store::reconcile_order( 7, array() );
		$this->assertSame( 'user', $this->finding( 'paid_not_processed', 7 )['resolved_by'], 'the user stays the one who closed it' );
		$this->assertSame( '0', (string) $this->finding( 'paid_not_processed', 7 )['active'] );
		$this->fnd( 'paid_not_processed', 7 );
		$this->assertSame( 'open', $this->finding( 'paid_not_processed', 7 )['state'] );
	}

	public function test_transitions_only_apply_from_the_right_state() {
		$this->fnd( 'paid_not_processed', 7 );
		$id = (int) $this->finding( 'paid_not_processed', 7 )['id'];
		$this->assertFalse( Takpm_Store::transition( $id, 'reopen' ), 'already open' );
		$this->assertTrue( Takpm_Store::transition( $id, 'dismiss' ) );
		$this->assertFalse( Takpm_Store::transition( $id, 'dismiss' ) );
		$this->assertFalse( Takpm_Store::transition( $id, 'snooze' ), 'only an open finding can be snoozed' );
		$this->assertTrue( Takpm_Store::transition( $id, 'reopen' ) );
		$this->assertSame( 'open', $this->finding( 'paid_not_processed', 7 )['state'] );
		$this->assertFalse( Takpm_Store::transition( 9999, 'dismiss' ), 'unknown id' );
		$this->assertFalse( Takpm_Store::transition( $id, 'delete-order' ), 'unknown action' );
	}

	public function test_a_cleared_finding_cannot_be_reopened_by_hand() {
		$this->fnd( 'paid_not_processed', 7 );
		Takpm_Store::reconcile_order( 7, array() );
		$id = (int) $this->finding( 'paid_not_processed', 7 )['id'];
		$this->assertFalse( Takpm_Store::transition( $id, 'reopen' ) );
		$this->assertFalse( Takpm_Store::transition( $id, 'dismiss' ) );
	}

	public function test_the_inbox_is_sorted_by_money_at_risk() {
		$this->fnd( 'paid_not_processed', 1, array( 'amount' => 20 ) );
		$this->fnd( 'paid_not_processed', 2, array( 'amount' => 900 ) );
		$this->fnd( 'paid_not_processed', 3, array( 'amount' => 150.5 ) );
		$this->fnd( 'paid_not_processed', 4, array( 'amount' => 150.5, 'since' => self::NOW - 99999 ) );
		$ids = array_column( Takpm_Store::query()['rows'], 'order_id' );
		$this->assertSame( array( 2, 4, 3, 1 ), $ids, 'biggest first; for equal amounts the oldest problem first' );
	}

	public function test_filters_by_gateway_check_and_state() {
		$this->fnd( 'paid_not_processed', 1, array( 'gateway' => 'stripe' ) );
		$this->fnd( 'cancelled_charged', 2, array( 'gateway' => 'mollie' ) );
		$this->fnd( 'paid_not_processed', 3, array( 'gateway' => 'mollie' ) );
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 3 )['id'], 'dismiss' );
		$ids = function ( array $a ) { $r = array_column( Takpm_Store::query( $a )['rows'], 'order_id' ); sort( $r ); return $r; };
		$this->assertSame( array( 1, 2 ), $ids( array() ), 'open by default' );
		$this->assertSame( array( 2 ), $ids( array( 'gateway' => 'mollie' ) ) );
		$this->assertSame( array( 1 ), $ids( array( 'check' => 'paid_not_processed' ) ) );
		$this->assertSame( array( 3 ), $ids( array( 'state' => 'dismissed' ) ) );
		$this->assertSame( array( 1, 2, 3 ), $ids( array( 'state' => '' ) ), 'all states' );
		$this->assertSame( array( 3 ), $ids( array( 'state' => 'dismissed', 'gateway' => 'mollie', 'check' => 'paid_not_processed' ) ) );
		$this->assertSame( array(), $ids( array( 'gateway' => 'nobody' ) ) );
	}

	public function test_filters_are_values_not_sql() {
		$this->fnd( 'paid_not_processed', 1 );
		$evil = "stripe' OR '1'='1";
		$this->assertSame( 0, Takpm_Store::query( array( 'gateway' => $evil ) )['total'] );
		$this->assertTrue( $GLOBALS['wpdb']->table_exists( 'wp_takpm_findings' ) );
	}

	public function test_paging() {
		for ( $i = 1; $i <= 7; $i++ ) {
			$this->fnd( 'paid_not_processed', $i, array( 'amount' => $i ) );
		}
		$p1 = Takpm_Store::query( array( 'per_page' => 3, 'page' => 1 ) );
		$p3 = Takpm_Store::query( array( 'per_page' => 3, 'page' => 3 ) );
		$this->assertSame( 7, $p1['total'] );
		$this->assertSame( array( 7, 6, 5 ), array_column( $p1['rows'], 'order_id' ) );
		$this->assertSame( array( 1 ), array_column( $p3['rows'], 'order_id' ) );
	}

	public function test_summary_counts_open_findings_and_money_per_currency() {
		$this->fnd( 'paid_not_processed', 1, array( 'amount' => 100, 'currency' => 'USD' ) );
		$this->fnd( 'paid_not_processed', 2, array( 'amount' => 50, 'currency' => 'USD' ) );
		$this->fnd( 'paid_not_processed', 3, array( 'amount' => 70, 'currency' => 'EUR' ) );
		$this->fnd( 'paid_not_processed', 4, array( 'amount' => 999, 'currency' => 'USD' ) );
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 4 )['id'], 'dismiss' );
		$s = Takpm_Store::summary();
		$this->assertSame( 3, $s['open'] );
		$this->assertSame( 1, $s['dismissed'] );
		$this->assertSame( array( 'USD' => 150.0, 'EUR' => 70.0 ), $s['by_currency'] );
	}

	public function test_the_money_of_one_order_counts_once_even_when_two_checks_report_it() {
		$both = function ( $order_id, array $amounts ) {
			$found = array();
			foreach ( $amounts as $check => $amount ) {
				$found[] = Takpm_Checks::normalize( array( 'reason' => $check, 'order_id' => $order_id, 'gateway' => 'stripe', 'gateway_title' => 'Card', 'amount' => $amount, 'currency' => 'USD', 'since' => self::NOW - 7200, 'context' => array(), 'fp' => '' ), $check, array(), $this->ctx() );
			}
			Takpm_Store::reconcile_order( $order_id, $found );
		};
		$both( 1, array( 'paid_not_processed' => 100, 'stale_pending' => 100 ) );
		$both( 2, array( 'duplicate_txn' => 40, 'cancelled_charged' => 60 ) );
		$s = Takpm_Store::summary();
		$this->assertSame( 4, $s['open'], 'every finding is still counted as a finding' );
		$this->assertSame( array( 'USD' => 160.0 ), $s['by_currency'] );
	}

	public function test_gateways_with_findings() {
		$this->fnd( 'paid_not_processed', 1, array( 'gateway' => 'stripe', 'gateway_title' => 'Card' ) );
		$this->fnd( 'paid_not_processed', 2, array( 'gateway' => 'mollie', 'gateway_title' => 'Mollie' ) );
		$this->assertSame( array( 'mollie' => 'Mollie', 'stripe' => 'Card' ), Takpm_Store::gateways() );
	}

	public function test_unseen_order_ids_are_the_active_findings_not_looked_at_since_the_run_started() {
		$this->fnd( 'paid_not_processed', 5 );
		$this->fnd( 'paid_not_processed', 9 );
		Takpm_Clock::$now = self::NOW + 100;
		$this->fnd( 'paid_not_processed', 9 ); // looked at again
		$this->assertSame( array( 5 ), Takpm_Store::unseen_order_ids( self::NOW + 50, 0, 10 ) );
		$this->assertSame( array(), Takpm_Store::unseen_order_ids( self::NOW + 50, 5, 10 ), 'cursor' );
		Takpm_Store::reconcile_order( 5, array() );
		$this->assertSame( array(), Takpm_Store::unseen_order_ids( self::NOW + 50, 0, 10 ), 'a resolved finding is history' );
	}

	public function test_old_resolved_findings_are_purged_open_ones_never() {
		$this->fnd( 'paid_not_processed', 1 );
		$this->fnd( 'paid_not_processed', 2 );
		Takpm_Store::reconcile_order( 1, array() );
		Takpm_Clock::$now = self::NOW + 59 * 86400;
		$this->assertSame( 0, Takpm_Store::purge() );
		Takpm_Clock::$now = self::NOW + 61 * 86400;
		$this->assertSame( 1, Takpm_Store::purge() );
		$this->assertCount( 1, $this->findings() );
		$this->assertEquals( 2, $this->findings()[0]['order_id'] );
	}

	public function test_count_new_since() {
		$this->fnd( 'paid_not_processed', 1 );
		Takpm_Clock::$now = self::NOW + 1000;
		$this->fnd( 'paid_not_processed', 2 );
		$this->assertSame( 1, Takpm_Store::count_new_since( self::NOW + 10 ) );
		$this->assertSame( 2, Takpm_Store::count_new_since( 0 ) );
	}

	public function test_context_survives_a_round_trip_with_unicode() {
		$this->fnd( 'paid_not_processed', 1, array( 'context' => array( 'txn' => 'مرجع-ç-😀', 'status' => 'pending' ) ) );
		$this->assertSame( 'مرجع-ç-😀', Takpm_Store::query()['rows'][0]['context']['txn'] );
	}

	public function test_the_store_only_ever_touches_its_own_table() {
		$this->fnd( 'paid_not_processed', 1 );
		Takpm_Store::reconcile_order( 1, array() );
		Takpm_Store::query();
		Takpm_Store::summary();
		Takpm_Store::purge();
		foreach ( $GLOBALS['wpdb']->queries as $q ) {
			$this->assertMatchesRegularExpression( '/wp_takpm_findings/', $q );
		}
	}
}
