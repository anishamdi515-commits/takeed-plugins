<?php
final class ChecksTest extends Takpm_TestCase {

	// ---------------------------------------------------------------- check 1: paid but not processed

	public function test_pending_with_transaction_id_after_the_delay_is_reported() {
		$f = Takpm_Checks::paid_not_processed( $this->snap( array( 'age' => 31 ) ), $this->ctx() );
		$this->assertSame( 'paid_not_processed', $f['reason'] );
		$this->assertSame( 100.0, $f['amount'] );
		$this->assertSame( 'pending', $f['context']['status'] );
		$this->assertSame( 'ch_ABC', $f['context']['txn'] );
		$this->assertSame( self::NOW - 31 * 60, $f['since'], 'age counts from the last change of the order' );
	}

	public function test_exactly_the_delay_is_not_yet_a_finding_one_minute_more_is() {
		$this->assertNull( Takpm_Checks::paid_not_processed( $this->snap( array( 'age' => 30 ) ), $this->ctx() ) );
		$this->assertNull( Takpm_Checks::paid_not_processed( $this->snap( array( 'age' => 29 ) ), $this->ctx() ) );
		$this->assertNotNull( Takpm_Checks::paid_not_processed( $this->snap( array( 'age' => 31 ) ), $this->ctx() ) );
	}

	public function test_the_delay_comes_from_the_settings() {
		$s = $this->snap( array( 'age' => 50 ) );
		$this->assertNotNull( Takpm_Checks::paid_not_processed( $s, $this->ctx( array( 'delay' => 45 ) ) ) );
		$this->assertNull( Takpm_Checks::paid_not_processed( $s, $this->ctx( array( 'delay' => 60 ) ) ) );
	}

	public function test_a_paid_date_without_transaction_id_is_enough() {
		$f = Takpm_Checks::paid_not_processed( $this->snap( array( 'txn' => '', 'paid' => self::NOW - 7200, 'status' => 'on-hold' ) ), $this->ctx() );
		$this->assertNotNull( $f );
		$this->assertTrue( $f['context']['paid'] );
		$this->assertSame( '', $f['context']['txn'] );
	}

	public function test_an_order_without_any_payment_proof_is_never_reported() {
		foreach ( array( 'pending', 'on-hold', 'failed', 'cancelled' ) as $status ) {
			$this->assertNull( Takpm_Checks::paid_not_processed( $this->snap( array( 'txn' => '', 'status' => $status ) ), $this->ctx() ), $status );
		}
	}

	public function test_a_whitespace_only_transaction_id_is_no_transaction_id() {
		// Takpm_Snapshot trims it; the check sees ''.
		$o = new WC_Order( 5, array( 'txn' => "  \n", 'created' => self::NOW - 9000, 'modified' => self::NOW - 8000 ) );
		$this->assertSame( '', Takpm_Snapshot::from_order( $o )['txn'] );
	}

	public function test_processed_orders_are_never_reported() {
		foreach ( array( 'processing', 'completed', 'refunded', 'trash', 'checkout-draft' ) as $status ) {
			$this->assertNull( Takpm_Checks::paid_not_processed( $this->snap( array( 'status' => $status, 'paid' => self::NOW - 9000 ) ), $this->ctx() ), $status );
		}
	}

	public function test_on_hold_pending_and_the_unpaid_statuses_are_reported() {
		foreach ( array( 'pending', 'on-hold' ) as $status ) {
			$this->assertNotNull( Takpm_Checks::paid_not_processed( $this->snap( array( 'status' => $status ) ), $this->ctx() ), $status );
		}
	}

	public function test_failed_or_cancelled_with_a_paid_date_but_no_transaction_id() {
		foreach ( array( 'failed', 'cancelled' ) as $status ) {
			$f = Takpm_Checks::paid_not_processed( $this->snap( array( 'status' => $status, 'txn' => '', 'paid' => self::NOW - 9000 ) ), $this->ctx() );
			$this->assertNotNull( $f, $status );
		}
	}

	public function test_cancelled_with_a_transaction_id_and_no_refund_belongs_to_check_2_not_to_check_1() {
		$s = $this->snap( array( 'status' => 'cancelled' ) );
		$this->assertNull( Takpm_Checks::paid_not_processed( $s, $this->ctx() ), 'one problem, one finding' );
		$this->assertNotNull( Takpm_Checks::cancelled_charged( $s, $this->ctx() ) );
	}

	public function test_a_fully_refunded_order_is_not_reported_by_any_check() {
		foreach ( array( 'pending', 'on-hold', 'failed', 'cancelled' ) as $status ) {
			$s = $this->snap( array( 'status' => $status, 'refunded' => 100.0 ) );
			$this->assertNull( Takpm_Checks::paid_not_processed( $s, $this->ctx() ), $status );
			$this->assertNull( Takpm_Checks::cancelled_charged( $s, $this->ctx() ), $status );
		}
	}

	public function test_a_partial_refund_leaves_the_rest_at_risk() {
		$f = Takpm_Checks::paid_not_processed( $this->snap( array( 'status' => 'on-hold', 'refunded' => 30.0 ) ), $this->ctx() );
		$this->assertSame( 70.0, $f['amount'] );
		// A cancelled order with a partial refund: check 2 (needs "no refund") is silent, check 1 reports the rest.
		$c = $this->snap( array( 'status' => 'cancelled', 'refunded' => 30.0 ) );
		$this->assertNull( Takpm_Checks::cancelled_charged( $c, $this->ctx() ) );
		$this->assertSame( 70.0, Takpm_Checks::paid_not_processed( $c, $this->ctx() )['amount'] );
	}

	public function test_refunds_larger_than_the_total_never_give_a_negative_amount() {
		$this->assertSame( 0.0, Takpm_Checks::at_risk( $this->snap( array( 'refunded' => 150.0 ) ) ) );
	}

	public function test_a_free_order_has_no_money_at_risk() {
		$this->assertNull( Takpm_Checks::paid_not_processed( $this->snap( array( 'total' => 0.0 ) ), $this->ctx() ) );
	}

	public function test_a_partial_payment_reported_by_a_deposit_plugin_counts_only_what_was_paid() {
		$f = Takpm_Checks::paid_not_processed( $this->snap( array( 'total' => 200.0, 'paid_amount' => 50.0 ) ), $this->ctx() );
		$this->assertSame( 50.0, $f['amount'], 'WooCommerce has no partial payment: a deposit add-on sets paid_amount' );
		$this->assertSame( 20.0, Takpm_Checks::paid_not_processed( $this->snap( array( 'total' => 200.0, 'paid_amount' => 50.0, 'refunded' => 30.0 ) ), $this->ctx() )['amount'] );
	}

	public function test_the_unpaid_statuses_can_be_changed_by_a_filter() {
		$s = $this->snap( array( 'status' => 'awaiting-gateway' ) );
		$this->assertNull( Takpm_Checks::paid_not_processed( $s, $this->ctx() ) );
		add_filter( 'takpm_unpaid_statuses', function ( $list ) { $list[] = 'awaiting-gateway'; return $list; } );
		$this->assertNotNull( Takpm_Checks::paid_not_processed( $s, $this->ctx() ) );
	}

	public function test_an_order_never_modified_falls_back_to_its_creation_time() {
		$o = new WC_Order( 9, array( 'created' => self::NOW - 3600, 'modified' => null, 'txn' => 'x1' ) );
		$s = Takpm_Snapshot::from_order( $o );
		$this->assertSame( self::NOW - 3600, $s['modified'] );
		$this->assertSame( self::NOW - 3600, Takpm_Checks::paid_not_processed( $s, $this->ctx() )['since'] );
	}

	// ---------------------------------------------------------------- check 2: cancelled but charged

	public function test_cancelled_or_failed_with_transaction_id_and_no_refund_is_reported() {
		foreach ( array( 'cancelled', 'failed' ) as $status ) {
			$f = Takpm_Checks::cancelled_charged( $this->snap( array( 'status' => $status ) ), $this->ctx() );
			$this->assertSame( 'cancelled_charged', $f['reason'], $status );
			$this->assertSame( $status, $f['context']['status'] );
			$this->assertSame( 100.0, $f['amount'] );
		}
	}

	public function test_cancelled_without_transaction_id_is_not_charged() {
		$this->assertNull( Takpm_Checks::cancelled_charged( $this->snap( array( 'status' => 'cancelled', 'txn' => '' ) ), $this->ctx() ) );
	}

	public function test_other_statuses_are_not_cancelled_charged() {
		foreach ( array( 'pending', 'on-hold', 'processing', 'completed', 'refunded' ) as $status ) {
			$this->assertNull( Takpm_Checks::cancelled_charged( $this->snap( array( 'status' => $status ) ), $this->ctx() ), $status );
		}
	}

	public function test_a_just_cancelled_order_gets_five_minutes_for_its_refund() {
		$this->assertNull( Takpm_Checks::cancelled_charged( $this->snap( array( 'status' => 'cancelled', 'age' => 5 ) ), $this->ctx() ) );
		$this->assertNotNull( Takpm_Checks::cancelled_charged( $this->snap( array( 'status' => 'cancelled', 'age' => 6 ) ), $this->ctx() ) );
		add_filter( 'takpm_cancelled_charged_grace', function () { return 3600; } );
		$this->assertNull( Takpm_Checks::cancelled_charged( $this->snap( array( 'status' => 'cancelled', 'age' => 59 ) ), $this->ctx() ) );
	}

	// ---------------------------------------------------------------- check 3: duplicate transaction id

	public function test_the_same_transaction_id_on_two_orders_is_reported_on_both() {
		$a      = $this->snap( array( 'id' => 11, 'txn' => 'pi_1', 'created' => self::NOW - 7200 ) );
		$b      = $this->snap( array( 'id' => 12, 'txn' => 'pi_1', 'created' => self::NOW - 3600, 'total' => 40.0 ) );
		$source = new Takpm_Fake_Source( array( $a, $b ) );
		$fa     = Takpm_Checks::duplicate_txn( $a, $this->ctx( array( 'source' => $source ) ) );
		$fb     = Takpm_Checks::duplicate_txn( $b, $this->ctx( array( 'source' => $source ) ) );
		$this->assertSame( array( 12 ), $fa['context']['orders'] );
		$this->assertSame( array( 11 ), $fb['context']['orders'] );
		$this->assertSame( 'pi_1', $fa['context']['txn'] );
		$this->assertSame( 40.0, $fb['amount'] );
		$this->assertSame( self::NOW - 3600, $fa['since'], 'the duplicate exists since the later order' );
		$this->assertSame( $fa['fp'], $fb['fp'], 'the same group has the same fingerprint on every order' );
	}

	public function test_three_orders_with_one_transaction_id() {
		$list   = array( $this->snap( array( 'id' => 1, 'txn' => 't' ) ), $this->snap( array( 'id' => 2, 'txn' => 't' ) ), $this->snap( array( 'id' => 3, 'txn' => 't' ) ) );
		$source = new Takpm_Fake_Source( $list );
		$f      = Takpm_Checks::duplicate_txn( $list[1], $this->ctx( array( 'source' => $source ) ) );
		$this->assertSame( array( 1, 3 ), $f['context']['orders'] );
	}

	public function test_a_unique_transaction_id_is_not_a_duplicate() {
		$a = $this->snap( array( 'id' => 1, 'txn' => 'a' ) );
		$b = $this->snap( array( 'id' => 2, 'txn' => 'b' ) );
		$this->assertNull( Takpm_Checks::duplicate_txn( $a, $this->ctx( array( 'source' => new Takpm_Fake_Source( array( $a, $b ) ) ) ) ) );
	}

	public function test_orders_without_transaction_id_are_never_duplicates_of_each_other() {
		$a = $this->snap( array( 'id' => 1, 'txn' => '' ) );
		$b = $this->snap( array( 'id' => 2, 'txn' => '' ) );
		$this->assertNull( Takpm_Checks::duplicate_txn( $a, $this->ctx( array( 'source' => new Takpm_Fake_Source( array( $a, $b ) ) ) ) ) );
	}

	public function test_duplicates_are_found_in_any_status_and_a_shared_reference_can_be_ignored() {
		$a      = $this->snap( array( 'id' => 1, 'txn' => 'sub_9', 'status' => 'completed' ) );
		$b      = $this->snap( array( 'id' => 2, 'txn' => 'sub_9', 'status' => 'processing' ) );
		$source = new Takpm_Fake_Source( array( $a, $b ) );
		$this->assertNotNull( Takpm_Checks::duplicate_txn( $a, $this->ctx( array( 'source' => $source ) ) ) );
		add_filter( 'takpm_ignore_transaction_id', function ( $ignore, $txn ) { return 0 === strpos( $txn, 'sub_' ) ? true : $ignore; }, 10, 2 );
		$this->assertNull( Takpm_Checks::duplicate_txn( $a, $this->ctx( array( 'source' => $source ) ) ) );
	}

	// ---------------------------------------------------------------- check 4: stale pending

	public function test_a_pending_order_is_reported_in_the_warning_window_before_woocommerce_cancels_it() {
		// Hold 60 minutes, warning 15: from minute 45 on.
		$this->assertNull( Takpm_Checks::stale_pending( $this->snap( array( 'age' => 44, 'txn' => '' ) ), $this->ctx() ) );
		$f = Takpm_Checks::stale_pending( $this->snap( array( 'age' => 46, 'txn' => '' ) ), $this->ctx() );
		$this->assertSame( 'stale_pending', $f['reason'] );
		$this->assertSame( self::NOW + 14 * 60, $f['context']['cancel_at'] );
		$this->assertSame( 100.0, $f['amount'], 'the whole order is at risk of being cancelled' );
	}

	public function test_exactly_at_the_start_of_the_window() {
		$this->assertNotNull( Takpm_Checks::stale_pending( $this->snap( array( 'age' => 45 ) ), $this->ctx() ) );
	}

	public function test_an_order_past_its_cancel_time_is_still_reported_until_woocommerce_acts() {
		$f = Takpm_Checks::stale_pending( $this->snap( array( 'age' => 90 ) ), $this->ctx() );
		$this->assertNotNull( $f );
		$this->assertLessThan( self::NOW, $f['context']['cancel_at'] );
	}

	public function test_the_warning_time_and_the_hold_time_come_from_the_context() {
		$this->assertNull( Takpm_Checks::stale_pending( $this->snap( array( 'age' => 100 ) ), $this->ctx( array( 'hold' => 240, 'warn' => 15 ) ) ) );
		$this->assertNotNull( Takpm_Checks::stale_pending( $this->snap( array( 'age' => 100 ) ), $this->ctx( array( 'hold' => 240, 'warn' => 140 ) ) ) );
	}

	public function test_no_warning_when_woocommerce_never_cancels_unpaid_orders() {
		$this->assertNull( Takpm_Checks::stale_pending( $this->snap( array( 'age' => 500 ) ), $this->ctx( array( 'hold' => 0 ) ) ) );
	}

	public function test_only_pending_orders_created_by_the_checkout_are_cancelled_by_woocommerce() {
		$this->assertNull( Takpm_Checks::stale_pending( $this->snap( array( 'age' => 50, 'status' => 'on-hold' ) ), $this->ctx() ) );
		$this->assertNull( Takpm_Checks::stale_pending( $this->snap( array( 'age' => 50, 'created_via' => 'admin' ) ), $this->ctx() ) );
		$this->assertNull( Takpm_Checks::stale_pending( $this->snap( array( 'age' => 50, 'created_via' => 'rest-api' ) ), $this->ctx() ) );
		$this->assertNotNull( Takpm_Checks::stale_pending( $this->snap( array( 'age' => 50, 'created_via' => 'checkout' ) ), $this->ctx() ) );
		$this->assertNotNull( Takpm_Checks::stale_pending( $this->snap( array( 'age' => 50, 'created_via' => 'store-api' ) ), $this->ctx() ) );
	}

	// ---------------------------------------------------------------- check 5: gateway silence

	private function stats( array $o = array() ) {
		return array_merge(
			array(
				'gateway'       => 'stripe',
				'title'         => 'Credit card',
				'hours'         => 6,
				'baseline_days' => 7,
				'created'       => 5,
				'paid'          => 0,
				'baseline_paid' => 84, // 84 in 168 h = one every 2 h = 3 expected per 6 h
				'unpaid_amount' => 230.0,
				'currency'      => 'USD',
				'since'         => self::NOW - 6 * 3600,
			),
			$o
		);
	}

	public function test_silence_is_reported_when_orders_came_but_no_payment_completed_although_it_is_usual() {
		$f = Takpm_Checks::webhook_silence( $this->stats() );
		$this->assertSame( 'webhook_silence', $f['reason'] );
		$this->assertSame( 0, $f['order_id'] );
		$this->assertSame( 'stripe', $f['gateway'] );
		$this->assertSame( 230.0, $f['amount'] );
		$this->assertSame( 3, $f['context']['expected'] );
		$this->assertSame( 5, $f['context']['created'] );
	}

	public function test_no_silence_when_a_payment_completed_in_the_window() {
		$this->assertNull( Takpm_Checks::webhook_silence( $this->stats( array( 'paid' => 1 ) ) ) );
	}

	public function test_no_silence_without_orders_in_the_window() {
		$this->assertNull( Takpm_Checks::webhook_silence( $this->stats( array( 'created' => 2 ) ) ) );
		$this->assertNotNull( Takpm_Checks::webhook_silence( $this->stats( array( 'created' => 3 ) ) ) );
	}

	public function test_no_silence_when_it_was_not_usual_before() {
		// 1 payment a day: 0.25 expected in 6 hours.
		$this->assertNull( Takpm_Checks::webhook_silence( $this->stats( array( 'baseline_paid' => 7 ) ) ) );
		// 2 expected in the window is the lowest that counts as usual.
		$this->assertNotNull( Takpm_Checks::webhook_silence( $this->stats( array( 'baseline_paid' => 56 ) ) ) );
		$this->assertNull( Takpm_Checks::webhook_silence( $this->stats( array( 'baseline_paid' => 55 ) ) ) );
		$this->assertNull( Takpm_Checks::webhook_silence( $this->stats( array( 'baseline_paid' => 0 ) ) ) );
	}

	public function test_the_baseline_scales_with_the_window() {
		// 12 hours: the same 84 payments a week give 6 expected.
		$f = Takpm_Checks::webhook_silence( $this->stats( array( 'hours' => 12 ) ) );
		$this->assertSame( 6, $f['context']['expected'] );
	}

	public function test_offline_gateways_are_not_watched() {
		foreach ( array( 'cod', 'bacs', 'cheque' ) as $g ) {
			$this->assertNull( Takpm_Checks::webhook_silence( $this->stats( array( 'gateway' => $g ) ) ), $g );
		}
		add_filter( 'takpm_offline_gateways', function ( $list ) { $list[] = 'stripe'; return $list; } );
		$this->assertNull( Takpm_Checks::webhook_silence( $this->stats() ) );
	}

	public function test_thresholds_can_be_changed_by_filters() {
		add_filter( 'takpm_silence_min_orders', function () { return 10; } );
		$this->assertNull( Takpm_Checks::webhook_silence( $this->stats() ) );
	}

	public function test_the_title_falls_back_to_the_gateway_id() {
		$f = Takpm_Checks::webhook_silence( $this->stats( array( 'title' => '' ) ) );
		$this->assertSame( 'stripe', $f['gateway_title'] );
	}

	// ---------------------------------------------------------------- evaluate / normalize

	public function test_evaluate_runs_every_check_and_gives_complete_findings() {
		$a      = $this->snap( array( 'id' => 21, 'txn' => 'dup', 'status' => 'on-hold', 'age' => 50 ) );
		$b      = $this->snap( array( 'id' => 22, 'txn' => 'dup', 'status' => 'completed' ) );
		$source = new Takpm_Fake_Source( array( $a, $b ) );
		$found  = Takpm_Checks::evaluate( $a, $this->ctx( array( 'source' => $source ) ) );
		$keys   = array_column( $found, 'key' );
		sort( $keys );
		$this->assertSame( array( 'duplicate_txn:21', 'paid_not_processed:21' ), $keys );
		$f = $found[0];
		foreach ( array( 'key', 'check', 'order_id', 'gateway', 'gateway_title', 'amount', 'currency', 'reason', 'context', 'since', 'fingerprint' ) as $field ) {
			$this->assertArrayHasKey( $field, $f );
		}
		$this->assertSame( 32, strlen( $f['fingerprint'] ) );
	}

	public function test_disabled_checks_do_not_run() {
		$s = $this->snap( array( 'status' => 'on-hold' ) );
		$this->assertCount( 1, Takpm_Checks::evaluate( $s, $this->ctx() ) );
		$this->assertCount( 0, Takpm_Checks::evaluate( $s, $this->ctx( array( 'disabled' => array( 'paid_not_processed' ) ) ) ) );
	}

	public function test_a_healthy_order_has_no_finding() {
		$this->assertSame( array(), Takpm_Checks::evaluate( $this->snap( array( 'status' => 'processing', 'paid' => self::NOW - 7200 ) ), $this->ctx() ) );
	}

	public function test_the_fingerprint_does_not_change_with_the_age_but_changes_with_the_status() {
		$a = Takpm_Checks::evaluate( $this->snap( array( 'status' => 'on-hold', 'age' => 40 ) ), $this->ctx() )[0];
		$b = Takpm_Checks::evaluate( $this->snap( array( 'status' => 'on-hold', 'age' => 400 ) ), $this->ctx() )[0];
		$c = Takpm_Checks::evaluate( $this->snap( array( 'status' => 'pending', 'age' => 400 ) ), $this->ctx() )[0];
		$this->assertSame( $a['fingerprint'], $b['fingerprint'] );
		$this->assertNotSame( $a['fingerprint'], $c['fingerprint'] );
	}

	public function test_an_unusable_finding_is_dropped() {
		$this->assertNull( Takpm_Checks::normalize( 'nope', 'x', array(), $this->ctx() ) );
		$this->assertNull( Takpm_Checks::normalize( array( 'amount' => 5 ), 'x', array(), $this->ctx() ), 'no reason' );
		$this->assertNull( Takpm_Checks::normalize( array( 'reason' => 'r' ), 'x', array(), $this->ctx() ), 'no order and no gateway' );
	}

	public function test_text_fields_are_sanitized_and_amounts_are_never_negative() {
		$n = Takpm_Checks::normalize( array( 'reason' => 'Bad Reason!', 'order_id' => 5, 'amount' => -4, 'gateway' => 'Stripe<b>', 'gateway_title' => '<script>x</script>Card' ), 'Some Check', array(), $this->ctx() );
		$this->assertSame( 'badreason', $n['reason'] );
		$this->assertSame( 'somecheck', $n['check'] );
		$this->assertSame( 0.0, $n['amount'] );
		$this->assertSame( 'stripeb', $n['gateway'] );
		$this->assertStringNotContainsString( '<', $n['gateway_title'] );
	}
}
