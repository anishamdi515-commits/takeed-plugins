<?php
/**
 * The hooks a separate add-on (for gateway API cross-checks, chat alerts, other scan intervals) can use. The free
 * plugin has no code for any of it; these tests prove the doors work.
 */
final class HooksTest extends Takpm_TestCase {

	public function test_an_add_on_adds_a_check_through_a_filter_and_it_goes_through_the_same_inbox() {
		add_filter(
			'takpm_checks',
			function ( $checks ) {
				$checks['gateway_api'] = function ( $snap, $ctx ) {
					// A real add-on would ask the gateway API here. This one claims the gateway never heard of the payment.
					return 'ch_unknown' === $snap['txn'] ? array( 'reason' => 'gateway_unknown', 'amount' => $snap['total'], 'context' => array( 'api' => 'checked' ), 'since' => $ctx['now'] - 600 ) : null;
				};
				return $checks;
			}
		);
		add_filter( 'takpm_check_labels', function ( $l ) { $l['gateway_api'] = 'Gateway says no'; return $l; } );
		add_filter( 'takpm_reason_message', function ( $text, $row ) { return 'gateway_unknown' === $row['reason'] ? 'The gateway has no such payment.' : $text; }, 10, 2 );

		$this->order( 1, array( 'status' => 'processing', 'paid_ago' => 5, 'age' => 5, 'txn' => 'ch_unknown' ) );
		$this->order( 2, array( 'status' => 'processing', 'paid_ago' => 5, 'age' => 5, 'txn' => 'ch_fine' ) );
		$this->scan();

		$row = $this->finding( 'gateway_api', 1 );
		$this->assertNotNull( $row );
		$this->assertNull( $this->finding( 'gateway_api', 2 ) );
		$this->assertSame( 'gateway_unknown', $row['reason'] );
		$this->assertArrayHasKey( 'gateway_api', Takpm_Checks::labels() );

		$_GET = array( 'check' => 'gateway_api' );
		$html = $this->html( function () { Takpm_Admin::render(); } );
		$this->assertStringContainsString( 'Gateway says no', $html );
		$this->assertStringContainsString( 'The gateway has no such payment.', $html );
		$this->assertStringContainsString( 'data-finding="1"', $html );
	}

	public function test_an_add_on_check_can_return_several_findings() {
		add_filter( 'takpm_checks', function ( $c ) { $c['multi'] = function ( $snap ) { return array( array( 'reason' => 'a', 'check' => 'multi_a' ), array( 'reason' => 'b', 'check' => 'multi_b' ), array( 'reason' => 'c', 'check' => 'multi_b' ) ); }; return $c; } );
		$found = Takpm_Checks::evaluate( $this->snap( array( 'status' => 'completed' ) ), $this->ctx() );
		$this->assertSame( array( 'multi_a:101', 'multi_b:101' ), array_column( $found, 'key' ), 'one finding per check and order' );
	}

	public function test_a_broken_add_on_check_cannot_stop_the_core_checks() {
		add_filter( 'takpm_checks', function ( $c ) { $c['bad'] = 'no_such_function'; $c['junk'] = function () { return 'junk'; }; return $c; } );
		$found = Takpm_Checks::evaluate( $this->snap( array( 'status' => 'on-hold' ) ), $this->ctx() );
		$this->assertSame( array( 'paid_not_processed:101' ), array_column( $found, 'key' ) );
	}

	public function test_finding_created_and_resolved_actions_carry_the_finding_for_alerts() {
		$seen = array();
		add_action( 'takpm_finding_created', function ( $row ) use ( &$seen ) { $seen[] = array( 'created', $row['order_id'], $row['check_id'], $row['amount'] ); } );
		add_action( 'takpm_finding_resolved', function ( $row, $by ) use ( &$seen ) { $seen[] = array( 'resolved', $row['order_id'], $by ); }, 10, 2 );
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90, 'total' => '42' ) );
		$this->scan();
		$this->order( 1, array( 'status' => 'completed', 'age' => 1, 'paid_ago' => 1 ) );
		Takpm_Clock::$now += 900;
		$this->scan();
		$this->assertSame( array( array( 'created', 1, 'paid_not_processed', 42.0 ), array( 'resolved', 1, 'auto' ) ), $seen );
	}

	public function test_a_resolve_by_the_user_is_announced_with_the_user() {
		$by = array();
		add_action( 'takpm_finding_resolved', function ( $row, $who ) use ( &$by ) { $by[] = $who; }, 10, 2 );
		$this->found( 'paid_not_processed', 1 );
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 1 )['id'], 'resolve' );
		$this->assertSame( array( 'user' ), $by );
	}

	public function test_the_scan_interval_filter() {
		add_filter( 'takpm_scan_interval', function () { return 3600; } );
		Takpm_Scheduler::ensure();
		$this->assertSame( 3600, $this->scheduled( 'takpm_scan_start' )[0]['recurring'] );
	}

	public function test_an_add_on_can_add_a_tab_and_a_line_on_the_inbox() {
		add_filter( 'takpm_admin_tabs', function ( $t ) { $t['alerts'] = 'Alerts'; return $t; } );
		add_action( 'takpm_render_tab_alerts', function () { echo '<p id="addon-tab">hello from the add-on</p>'; } );
		add_action( 'takpm_inbox_after_summary', function () { echo '<p id="addon-line">add-on line</p>'; } );
		$_GET = array( 'tab' => 'alerts' );
		$html = $this->html( function () { Takpm_Admin::render(); } );
		$this->assertStringContainsString( 'hello from the add-on', $html );
		$this->assertStringContainsString( '>Alerts</a>', $html );
		$_GET = array();
		$this->assertStringContainsString( 'add-on line', $this->html( function () { Takpm_Admin::render(); } ) );
	}

	public function test_the_free_plugin_shows_no_pro_message_and_has_no_license_code() {
		$html = $this->html( function () { Takpm_Admin::render(); } );
		foreach ( array( 'Pro', 'Upgrade', 'license', 'License key', 'Buy' ) as $word ) {
			$this->assertStringNotContainsString( $word, $html, $word );
		}
		$source = '';
		foreach ( glob( dirname( __DIR__ ) . '/takeed-payment-monitor/includes/*.php' ) as $f ) {
			$source .= file_get_contents( $f );
		}
		$this->assertDoesNotMatchRegularExpression( '/license_key|licence|activate_license|edd_|freemius/i', $source );
	}

	public function test_paid_amount_filter_for_a_deposit_add_on_reaches_the_inbox() {
		add_filter( 'takpm_paid_amount', function () { return 30.0; } );
		$this->order( 1, array( 'status' => 'on-hold', 'age' => 90, 'total' => '200' ) );
		$this->scan();
		$this->assertSame( 30.0, (float) $this->finding( 'paid_not_processed', 1 )['amount'] );
	}

	public function test_unknown_reason_codes_still_render() {
		$this->assertSame( 'Finding: odd_thing', Takpm_Messages::reason( array( 'reason' => 'odd_thing', 'context' => array() ) ) );
	}
}
