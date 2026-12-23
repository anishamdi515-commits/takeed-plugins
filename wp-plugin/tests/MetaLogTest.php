<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Meta_Log;
use WPStub;

require_once __DIR__ . '/MetaTestCase.php';

final class MetaLogTest extends MetaTestCase {

	public function test_table_is_created_once_with_a_unique_claim_key() {
		$this->log->claim( 1, 'Lead', 'placed', 'e1', 1000 );
		$this->log->claim( 2, 'Lead', 'placed', 'e2', 1000 );
		$this->assertCount( 1, WPStub::$dbdelta );
		$this->assertStringContainsString( 'wp_codcw_meta_events', WPStub::$dbdelta[0] );
		$this->assertStringContainsString( 'UNIQUE KEY claim_key (claim_key)', WPStub::$dbdelta[0] );
		$this->assertSame( Meta_Log::DB_VERSION, WPStub::$options['codcw_meta_db'] );
		$this->assertStringNotContainsStringIgnoringCase( 'email', WPStub::$dbdelta[0], 'no personal data column' );
	}

	public function test_an_event_can_be_claimed_only_once_per_order() {
		$first = $this->log->claim( 5, 'Purchase', 'confirmed', 'e', 1000 );
		$this->assertGreaterThan( 0, $first );
		$this->assertSame( 0, $this->log->claim( 5, 'Purchase', 'delivered', 'e', 2000 ) );
		$this->assertGreaterThan( 0, $this->log->claim( 5, 'Lead', 'placed', 'e', 1000 ), 'another event of the same order' );
		$this->assertGreaterThan( 0, $this->log->claim( 6, 'Purchase', 'confirmed', 'e', 1000 ), 'another order' );
		$this->assertSame( 'confirmed', $this->log->find( 5, 'Purchase' )['stage'] );
	}

	public function test_get_update_and_find() {
		$id = $this->log->claim( 9, 'Lead', 'placed', 'eid', 1234, 'queued', "line one\n<b>two</b>" );
		$this->assertSame( 'line one two', $this->log->get( $id )['summary'] );
		$this->log->update( $id, array( 'status' => 'retry', 'attempts' => 3, 'summary' => 'HTTP 500' ) );
		$row = $this->log->get( $id );
		$this->assertSame( 'retry', $row['status'] );
		$this->assertSame( '3', (string) $row['attempts'] );
		$this->assertSame( 'HTTP 500', $row['summary'] );
		$this->assertSame( '1234', (string) $row['event_time'] );
		$this->assertNull( $this->log->get( 999 ) );
		$this->assertNull( $this->log->find( 9, 'Purchase' ) );
		$this->assertSame( $id, (int) $this->log->find( 9, 'Lead' )['id'] );
	}

	public function test_recent_is_newest_first_and_limited() {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->log->claim( $i, 'Lead', 'placed', 'e', 1000 );
		}
		$this->assertSame( array( '5', '4', '3' ), array_column( $this->log->recent( 3 ), 'order_id' ) );
		$this->assertCount( 5, $this->log->recent() );
	}

	public function test_prune_keeps_the_newest_1000() {
		for ( $i = 1; $i <= 1010; $i++ ) {
			$this->log->claim( $i, 'Lead', 'placed', 'e', 1000 );
		}
		$this->log->prune();
		$ids = array_keys( WPStub::$tables['wp_codcw_meta_events'] );
		$this->assertCount( 1000, $ids );
		$this->assertSame( 1010, max( $ids ) );
		$this->assertSame( 11, min( $ids ) );
	}

	public function test_the_summary_is_clipped_and_stripped() {
		$this->assertSame( 240, mb_strlen( Meta_Log::clip( str_repeat( 'é', 500 ) ) ) );
		$this->assertSame( 'a b', Meta_Log::clip( "<i>a</i>\n\t b" ) );
	}

	public function test_the_row_never_holds_personal_data() {
		$this->placed_order();
		$this->signal->process( $this->log->find( 7, 'Lead' )['id'] );
		$row = json_encode( WPStub::$tables['wp_codcw_meta_events'] );
		foreach ( array( 'Amira', 'Ben Ali', 'amira.benali', '20 123 456', '21620123456', 'Tunis' ) as $raw ) {
			$this->assertStringNotContainsString( $raw, $row );
		}
	}
}
