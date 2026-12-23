<?php
final class ExportTest extends Takpm_TestCase {

	private function lines( $csv ) {
		return array_values( array_filter( explode( "\r\n", $csv ), 'strlen' ) );
	}

	public function test_the_file_starts_with_a_utf8_mark_and_the_header() {
		$csv = Takpm_Export::csv( array( 'state' => '' ) );
		$this->assertSame( "\xEF\xBB\xBF", substr( $csv, 0, 3 ) );
		$this->assertCount( 1, $this->lines( $csv ), 'header only when there is nothing' );
		$this->assertStringContainsString( 'Finding ID,Order,Gateway,Money at risk,Currency,Check,Reason,Status,Since,First seen,Last seen', $csv );
	}

	public function test_a_finding_becomes_one_row_with_plain_amount_and_order() {
		$this->found( 'paid_not_processed', 11, array( 'amount' => 1234.5, 'gateway_title' => 'Card, Visa' ) );
		$lines = $this->lines( Takpm_Export::csv( array( 'state' => '' ) ) );
		$this->assertCount( 2, $lines );
		$this->assertStringStartsWith( '1,11,"Card, Visa",1234.50,USD,', $lines[1] );
		$this->assertStringContainsString( 'Open', $lines[1] );
	}

	public function test_biggest_amount_first_like_the_inbox() {
		$this->found( 'paid_not_processed', 11, array( 'amount' => 20 ) );
		$this->found( 'paid_not_processed', 12, array( 'amount' => 900 ) );
		$lines = $this->lines( Takpm_Export::csv( array( 'state' => '' ) ) );
		$this->assertStringContainsString( ',12,', $lines[1] );
		$this->assertStringContainsString( ',11,', $lines[2] );
	}

	public function test_the_filters_apply() {
		$this->found( 'paid_not_processed', 11, array( 'gateway' => 'stripe' ) );
		$this->found( 'paid_not_processed', 12, array( 'gateway' => 'mollie', 'gateway_title' => 'Mollie' ) );
		$this->assertCount( 2, $this->lines( Takpm_Export::csv( array( 'state' => '', 'gateway' => 'mollie' ) ) ) );
		$this->assertCount( 1, $this->lines( Takpm_Export::csv( array( 'state' => 'resolved' ) ) ), 'no resolved finding' );
		$this->assertCount( 3, $this->lines( Takpm_Export::csv( array( 'state' => 'open' ) ) ) );
	}

	public function test_more_than_one_chunk_is_read_to_the_end() {
		for ( $i = 1; $i <= Takpm_Export::CHUNK + 5; $i++ ) {
			$this->found( 'paid_not_processed', $i );
		}
		$this->assertCount( Takpm_Export::CHUNK + 6, $this->lines( Takpm_Export::csv( array( 'state' => '' ) ) ) );
	}

	public function test_a_cell_that_looks_like_a_formula_is_neutralised() {
		foreach ( array( '=SUM(A1)', '+1', '-1', '@x', "\tx" ) as $bad ) {
			$this->assertSame( "'" . $bad, Takpm_Export::safe( $bad ), $bad );
		}
		$this->assertSame( 'Card', Takpm_Export::safe( 'Card' ) );
		$this->assertSame( 'مدى', Takpm_Export::safe( 'مدى' ) );
		$this->assertSame( 'a b', Takpm_Export::safe( "a\nb" ), 'line breaks do not split a row' );
		$this->found( 'paid_not_processed', 11, array( 'gateway_title' => '=HYPERLINK("http://x")' ) );
		$this->assertStringContainsString( '"\'=HYPERLINK(""http://x"")"', Takpm_Export::csv( array( 'state' => '' ) ) );
	}

	public function test_quotes_are_doubled() {
		$this->assertSame( "a,\"b \"\"c\"\"\"\r\n", Takpm_Export::line( array( 'a', 'b "c"' ) ) );
	}

	public function test_the_file_name_has_the_date() {
		$this->assertMatchesRegularExpression( '/^takeed-payment-monitor-findings-\d{4}-\d{2}-\d{2}\.csv$/', Takpm_Export::filename() );
	}

	public function test_the_handler_needs_the_capability_and_a_nonce() {
		$this->found( 'paid_not_processed', 11 );
		try {
			$this->post( 'export', array(), false );
			$this->fail( 'no nonce' );
		} catch ( Takpm_Die $e ) {
			$this->assertSame( 'bad nonce', $e->getMessage() );
		}
		WPStub::$caps = array();
		try {
			$this->post( 'export' );
			$this->fail( 'no capability' );
		} catch ( Takpm_Die $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
	}

	public function test_the_inbox_has_an_export_button_with_the_current_filters() {
		$this->found( 'paid_not_processed', 11 );
		$_GET = array( 'status' => 'all', 'gateway' => 'stripe' );
		$html = $this->html( function () { Takpm_Admin::render(); } );
		$_GET = array();
		$this->assertStringContainsString( 'name="action" value="takpm_export"', $html );
		$this->assertStringContainsString( 'name="status" value="all"', $html );
		$this->assertStringContainsString( 'name="gateway" value="stripe"', $html );
		$this->assertStringContainsString( 'Export CSV', $html );
	}

	public function test_the_action_is_registered() {
		$this->assertContains( 'export', Takpm_Admin::ACTIONS );
		$this->assertTrue( is_callable( array( 'Takpm_Admin', 'handle_export' ) ) );
	}
}
