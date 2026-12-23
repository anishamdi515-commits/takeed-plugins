<?php
/**
 * Retry schedule: 1m, 5m, 30m, 2h, 12h, 8 tries.
 */
class BackoffTest extends Takeos_TestCase {

	public static function delays() {
		return array(
			'after try 1' => array( 1, 60 ),
			'after try 2' => array( 2, 300 ),
			'after try 3' => array( 3, 1800 ),
			'after try 4' => array( 4, 7200 ),
			'after try 5' => array( 5, 43200 ),
			'after try 6' => array( 6, 43200 ),
			'after try 7' => array( 7, 43200 ),
			'zero is one' => array( 0, 60 ),
		);
	}

	/**
	 * @dataProvider delays
	 */
	public function test_delay( $attempts, $seconds ) {
		$this->assertSame( $seconds, Takeos_Backoff::delay( $attempts ) );
	}

	public function test_eight_tries_in_all() {
		$this->assertSame( 8, Takeos_Backoff::MAX_TRIES );
		for ( $n = 1; $n <= 7; $n++ ) {
			$this->assertTrue( Takeos_Backoff::should_retry( $n ), "retry after try $n" );
		}
		$this->assertFalse( Takeos_Backoff::should_retry( 8 ) );
		$this->assertFalse( Takeos_Backoff::should_retry( 9 ) );
	}

	public function test_full_schedule() {
		$this->assertSame( array( 60, 300, 1800, 7200, 43200, 43200, 43200 ), Takeos_Backoff::schedule() );
	}
}
