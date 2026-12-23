<?php
use PHPUnit\Framework\TestCase;

final class GuardTest extends TestCase {

	public function test_limits_are_the_documented_ones() {
		$this->assertSame( 20, TAKELC_Guard::BATCH_SIZE );
		$this->assertSame( 10, TAKELC_Guard::TIMEOUT );
		$this->assertSame( 5, TAKELC_Guard::PER_HOST );
		$this->assertLessThan( 30, TAKELC_Guard::BATCH_SECONDS, 'a batch must end before a typical PHP time limit' );
	}

	public function test_load_guard() {
		$this->assertTrue( TAKELC_Guard::is_overloaded( 9.5, 4.0 ) );
		$this->assertFalse( TAKELC_Guard::is_overloaded( 4.0, 4.0 ), 'equal is fine' );
		$this->assertFalse( TAKELC_Guard::is_overloaded( 0.3, 4.0 ) );
		$this->assertFalse( TAKELC_Guard::is_overloaded( false ), 'unknown load never blocks' );
		$this->assertFalse( TAKELC_Guard::is_overloaded( null ) );
		$this->assertTrue( TAKELC_Guard::is_overloaded( 4.01 ) );
	}

	private function rows( $n, $host ) {
		$rows = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$rows[] = array( 'id' => $i, 'host' => $host );
		}
		return $rows;
	}

	public function test_a_batch_never_has_more_than_20_urls() {
		$candidates = array();
		for ( $i = 0; $i < 100; $i++ ) {
			$candidates[] = array( 'id' => $i, 'host' => "h$i.example" );
		}
		$this->assertCount( 20, TAKELC_Guard::pick( $candidates ) );
	}

	public function test_a_host_gets_at_most_5_urls_per_batch() {
		$picked = TAKELC_Guard::pick( $this->rows( 50, 'same.example' ) );
		$this->assertCount( 5, $picked );
	}

	public function test_the_other_hosts_still_fill_the_batch() {
		$mixed  = array_merge( $this->rows( 30, 'busy.example' ), $this->rows( 30, 'other.example' ) );
		$picked = TAKELC_Guard::pick( $mixed );
		$by     = array_count_values( array_column( $picked, 'host' ) );
		$this->assertSame( 5, $by['busy.example'] );
		$this->assertSame( 5, $by['other.example'] );
		$this->assertCount( 10, $picked );
	}

	public function test_oldest_first_order_is_kept() {
		$candidates = array( array( 'id' => 1, 'host' => 'a' ), array( 'id' => 2, 'host' => 'b' ), array( 'id' => 3, 'host' => 'a' ) );
		$this->assertSame( array( 1, 2, 3 ), array_column( TAKELC_Guard::pick( $candidates ), 'id' ) );
	}

	public function test_nothing_due_gives_an_empty_batch() {
		$this->assertSame( array(), TAKELC_Guard::pick( array() ) );
	}

	public function test_custom_sizes() {
		$this->assertCount( 3, TAKELC_Guard::pick( $this->rows( 10, 'x' ), 3, 10 ) );
		$this->assertCount( 2, TAKELC_Guard::pick( $this->rows( 10, 'x' ), 10, 2 ) );
	}

	private function results( $errors, $ok, $hosts = 6 ) {
		$out = array();
		for ( $i = 0; $i < $errors; $i++ ) {
			$out[] = array( 'code' => 0, 'class' => 'fail', 'host' => 'h' . ( $i % $hosts ) . '.example' );
		}
		for ( $i = 0; $i < $ok; $i++ ) {
			$out[] = array( 'code' => 200, 'class' => 'ok', 'host' => 'ok' . $i . '.example' );
		}
		return $out;
	}

	public function test_local_outage_needs_at_least_five_checks() {
		$this->assertFalse( TAKELC_Guard::is_local_outage( $this->results( 4, 0 ) ), '4 checks, all errors: too few to tell' );
		$this->assertFalse( TAKELC_Guard::is_local_outage( array() ) );
		$this->assertTrue( TAKELC_Guard::is_local_outage( $this->results( 5, 0 ) ) );
	}

	public function test_local_outage_threshold_is_80_percent() {
		$this->assertTrue( TAKELC_Guard::is_local_outage( $this->results( 4, 1 ) ), '4 of 5 = 80%' );
		$this->assertFalse( TAKELC_Guard::is_local_outage( $this->results( 3, 2 ) ), '60%' );
		$this->assertTrue( TAKELC_Guard::is_local_outage( $this->results( 16, 4 ) ), '16 of 20 = 80%' );
		$this->assertFalse( TAKELC_Guard::is_local_outage( $this->results( 15, 5 ) ), '75%' );
		$this->assertTrue( TAKELC_Guard::is_local_outage( $this->results( 20, 0 ) ) );
	}

	public function test_only_transport_errors_count_as_outage_evidence() {
		$mixed = array();
		foreach ( array( 404, 500, 404, 410, 404 ) as $code ) {
			$mixed[] = array( 'code' => $code, 'class' => 'fail', 'host' => 'h' . $code . '.example' );
		}
		$this->assertFalse( TAKELC_Guard::is_local_outage( $mixed ), 'HTTP answers prove the network works' );
		$blocked = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$blocked[] = array( 'code' => 403, 'class' => 'blocked', 'host' => "b$i.example" );
		}
		$this->assertFalse( TAKELC_Guard::is_local_outage( $blocked ) );
	}

	public function test_an_internal_link_resolved_by_wordpress_is_not_an_error() {
		$batch   = $this->results( 3, 0 );
		$batch[] = array( 'code' => 0, 'class' => 'ok', 'host' => 'self.example' ); // Code 0 but resolved internally.
		$batch[] = array( 'code' => 0, 'class' => 'ok', 'host' => 'self.example' );
		$this->assertFalse( TAKELC_Guard::is_local_outage( $batch ), '3 of 5 are errors' );
	}

	public function test_one_dead_site_with_many_links_is_not_an_outage() {
		$this->assertFalse( TAKELC_Guard::is_local_outage( $this->results( 5, 0, 1 ) ), 'five links of the same dead host' );
		$this->assertTrue( TAKELC_Guard::is_local_outage( $this->results( 5, 0, 2 ) ), 'two different hosts down together' );
	}

	public function test_outage_delay_is_one_hour() {
		$this->assertSame( 3600, TAKELC_Guard::OUTAGE_DELAY );
		$this->assertSame( 5, TAKELC_Guard::OUTAGE_MIN_CHECKS );
		$this->assertSame( 0.8, TAKELC_Guard::OUTAGE_RATIO );
	}
}
