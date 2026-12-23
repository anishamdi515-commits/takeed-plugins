<?php
namespace CodConfirm\Core\Tests;

use CodConfirm\Core\DailySummary;
use PHPUnit\Framework\TestCase;

final class DailySummaryTest extends TestCase {

	public function test_counts() {
		$s = DailySummary::build(
			array(
				array( 'state' => 'pending' ),
				array( 'state' => 'reminded' ),
				array( 'state' => 'no_reply' ),
				array( 'state' => 'confirmed' ),
				array( 'state' => 'slot_chosen', 'slot' => 'morning' ),
				array( 'state' => 'slot_chosen', 'slot' => 'evening' ),
				array( 'state' => 'slot_chosen', 'slot' => 'evening' ),
				array( 'state' => 'slot_chosen', 'slot' => 'noon' ),
				array( 'state' => 'cancelled' ),
				array( 'state' => 'address_change' ),
				array( 'state' => 'bogus' ),
				array(),
			)
		);
		$this->assertSame( 10, $s['total'] );
		$this->assertSame( 5, $s['confirmed'] );
		$this->assertSame( 1, $s['cancelled'] );
		$this->assertSame( 3, $s['no_reply'] );
		$this->assertSame( 1, $s['address_change'] );
		$this->assertSame( array( 'morning' => 1, 'evening' => 2 ), $s['slots'] );
	}

	public function test_empty() {
		$s = DailySummary::build( array() );
		$this->assertSame( 0, $s['total'] );
		$this->assertSame( array( 'morning' => 0, 'evening' => 0 ), $s['slots'] );
	}

	public function test_slot_ignored_when_not_chosen() {
		$s = DailySummary::build( array( array( 'state' => 'confirmed', 'slot' => 'morning' ) ) );
		$this->assertSame( 0, $s['slots']['morning'] );
	}
}
