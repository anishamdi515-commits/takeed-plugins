<?php
use PHPUnit\Framework\TestCase;

final class VerdictTest extends TestCase {

	private function fresh( $id = 1 ) {
		return array( 'id' => $id, 'fail_days' => 0, 'last_fail_day' => '', 'check_count' => 0 );
	}

	/** Applies a result and merges the new state into the row, like the database would. */
	private function step( array $row, $class, $now, $freq = 7 ) {
		$out = TAKELC_Verdict::apply( $row, $class, $now, $freq );
		return array_merge( $row, $out );
	}

	private function day( $n, $hour = 10 ) {
		return strtotime( '2026-03-01 00:00:00 UTC' ) + $n * 86400 + $hour * 3600;
	}

	public function test_one_failure_is_not_broken() {
		$r = $this->step( $this->fresh(), 'fail', $this->day( 0 ) );
		$this->assertSame( 'failing', $r['status'] );
		$this->assertSame( 1, $r['fail_days'] );
	}

	public function test_two_failures_on_two_days_are_still_not_broken() {
		$r = $this->step( $this->fresh(), 'fail', $this->day( 0 ) );
		$r = $this->step( $r, 'fail', $this->day( 1 ) );
		$this->assertSame( 'failing', $r['status'] );
		$this->assertSame( 2, $r['fail_days'] );
	}

	public function test_three_failures_on_three_different_days_are_broken() {
		$r = $this->step( $this->fresh(), 'fail', $this->day( 0 ) );
		$r = $this->step( $r, 'fail', $this->day( 1 ) );
		$r = $this->step( $r, 'fail', $this->day( 2 ) );
		$this->assertSame( 'broken', $r['status'] );
		$this->assertSame( 3, $r['fail_days'] );
	}

	public function test_many_failures_on_the_same_day_count_once() {
		$r = $this->fresh();
		foreach ( array( 1, 2, 3, 4, 5, 6 ) as $h ) {
			$r = $this->step( $r, 'fail', $this->day( 0, $h ) );
		}
		$this->assertSame( 'failing', $r['status'] );
		$this->assertSame( 1, $r['fail_days'] );
	}

	public function test_a_success_in_between_resets_the_count() {
		$r = $this->step( $this->fresh(), 'fail', $this->day( 0 ) );
		$r = $this->step( $r, 'fail', $this->day( 1 ) );
		$r = $this->step( $r, 'ok', $this->day( 2 ) );
		$this->assertSame( 'ok', $r['status'] );
		$this->assertSame( 0, $r['fail_days'] );
		$r = $this->step( $r, 'fail', $this->day( 3 ) );
		$this->assertSame( 'failing', $r['status'] );
		$this->assertSame( 1, $r['fail_days'], 'counting starts again' );
	}

	public function test_a_redirect_answer_is_not_a_failure() {
		$r = $this->step( $this->fresh(), 'fail', $this->day( 0 ) );
		$r = $this->step( $r, 'redirect', $this->day( 1 ) );
		$this->assertSame( 'redirect', $r['status'] );
		$this->assertSame( 0, $r['fail_days'] );
	}

	public function test_blocked_never_counts_toward_broken() {
		$r = $this->fresh();
		foreach ( range( 0, 9 ) as $d ) {
			$r = $this->step( $r, 'blocked', $this->day( $d ) );
		}
		$this->assertSame( 'blocked', $r['status'] );
		$this->assertSame( 0, $r['fail_days'] );
	}

	public function test_a_blocked_answer_clears_earlier_failures() {
		$r = $this->step( $this->fresh(), 'fail', $this->day( 0 ) );
		$r = $this->step( $r, 'blocked', $this->day( 1 ) );
		$this->assertSame( 0, $r['fail_days'] );
		$this->assertSame( 'blocked', $r['status'] );
	}

	public function test_a_broken_link_that_recovers_is_ok_again() {
		$r = $this->fresh();
		foreach ( array( 0, 1, 2 ) as $d ) {
			$r = $this->step( $r, 'fail', $this->day( $d ) );
		}
		$this->assertSame( 'broken', $r['status'] );
		$r = $this->step( $r, 'ok', $this->day( 3 ) );
		$this->assertSame( 'ok', $r['status'] );
	}

	public function test_a_broken_link_stays_broken_on_more_failures() {
		$r = $this->fresh();
		foreach ( array( 0, 1, 2, 9 ) as $d ) {
			$r = $this->step( $r, 'fail', $this->day( $d ) );
		}
		$this->assertSame( 'broken', $r['status'] );
		$this->assertSame( 4, $r['fail_days'] );
	}

	public function test_a_failing_link_is_looked_at_again_on_the_next_day_not_the_same_day() {
		$now = $this->day( 0, 23 );
		$out = TAKELC_Verdict::apply( $this->fresh( 7 ), 'fail', $now, 7 );
		$this->assertGreaterThan( strtotime( '2026-03-02 00:00:00 UTC' ), $out['next_check'] );
		$this->assertLessThan( strtotime( '2026-03-02 12:00:00 UTC' ), $out['next_check'] );
	}

	public function test_a_working_link_is_checked_again_after_the_chosen_number_of_days() {
		$now = $this->day( 0 );
		foreach ( array( 1, 7, 30 ) as $freq ) {
			$out = TAKELC_Verdict::apply( $this->fresh( 3 ), 'ok', $now, $freq );
			$this->assertGreaterThanOrEqual( $now + $freq * 86400, $out['next_check'] );
			$this->assertLessThan( $now + $freq * 86400 + 6 * 3600 + 1, $out['next_check'] );
		}
	}

	public function test_frequency_is_never_below_one_day() {
		$out = TAKELC_Verdict::apply( $this->fresh(), 'ok', $this->day( 0 ), 0 );
		$this->assertGreaterThanOrEqual( $this->day( 1 ), $out['next_check'] );
	}

	public function test_check_count_grows_and_rechecks_are_spread() {
		$r = $this->step( $this->fresh(), 'ok', $this->day( 0 ) );
		$r = $this->step( $r, 'ok', $this->day( 8 ) );
		$this->assertSame( 2, $r['check_count'] );
		$a = TAKELC_Verdict::apply( $this->fresh( 1 ), 'ok', $this->day( 0 ), 7 )['next_check'];
		$b = TAKELC_Verdict::apply( $this->fresh( 200 ), 'ok', $this->day( 0 ), 7 )['next_check'];
		$this->assertNotSame( $a, $b, 'different links do not all fall due at the same second' );
	}

	public function test_three_days_rule_needs_days_not_calendar_neighbours() {
		// Failures on day 0, day 3 and day 9 are still three different days.
		$r = $this->fresh();
		foreach ( array( 0, 3, 9 ) as $d ) {
			$r = $this->step( $r, 'fail', $this->day( $d ) );
		}
		$this->assertSame( 'broken', $r['status'] );
	}
}
