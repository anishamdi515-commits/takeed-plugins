<?php
/**
 * Formula-injection guard and plain-text cells.
 */
class CellsTest extends Takeos_TestCase {

	public static function formulas() {
		return array(
			'equals'      => array( '=HYPERLINK("http://evil","x")' ),
			'plus'        => array( '+21620123456' ),
			'minus'       => array( '-10.000' ),
			'at'          => array( '@SUM(A1:A9)' ),
			'cmd'         => array( '=cmd|\' /C calc\'!A0' ),
			'only equals' => array( '=' ),
		);
	}

	/**
	 * One mechanism only: the script formats the cells as text. The plugin sends the value unchanged, with no apostrophe.
	 *
	 * @dataProvider formulas
	 */
	public function test_formula_starts_are_sent_unchanged_without_an_apostrophe( $in ) {
		$this->assertSame( $in, Takeos_Cells::text( $in ) );
		$this->assertStringStartsNotWith( "'", Takeos_Cells::text( $in ) );
	}

	public static function safe() {
		return array(
			'plain'         => array( 'Amira Ben Ali' ),
			'arabic'        => array( 'أميرة بن علي' ),
			'equals inside' => array( 'a=b' ),
			'leading space' => array( ' =1' ),
			'own apostrophe' => array( "'=already" ),
			'new lines'     => array( "Robe × 2\nSac × 1" ),
			'quotes'        => array( 'Rue "des Jasmins" l\'Ariana' ),
			'emoji'         => array( 'Merci 😀' ),
			'tab char'      => array( "a\tb" ),
			'html'          => array( '<b>x</b> & y' ),
			'number'        => array( '120.500' ),
			'empty'         => array( '' ),
		);
	}

	/**
	 * @dataProvider safe
	 */
	public function test_other_values_are_kept_exactly( $in ) {
		$this->assertSame( $in, Takeos_Cells::text( $in ) );
	}

	public function test_scalars() {
		$this->assertSame( '', Takeos_Cells::text( null ) );
		$this->assertSame( '', Takeos_Cells::text( false ) );
		$this->assertSame( '1', Takeos_Cells::text( true ) );
		$this->assertSame( '42', Takeos_Cells::text( 42 ) );
		$this->assertSame( '1.5', Takeos_Cells::text( 1.5 ) );
		$this->assertSame( '-3', Takeos_Cells::text( -3 ) );
	}

	public function test_arrays_become_json() {
		$this->assertSame( '{"a":1}', Takeos_Cells::text( array( 'a' => 1 ) ) );
	}

	public function test_invalid_utf8_is_replaced_not_dropped() {
		$out = Takeos_Cells::text( "Caf\xE9 au lait" );
		$this->assertSame( "Caf\u{FFFD} au lait", $out );
		$this->assertNotFalse( json_encode( $out ) );
	}

	public function test_valid_utf8_with_entities_is_untouched() {
		$this->assertSame( '&amp; &lt;', Takeos_Cells::text( '&amp; &lt;' ) );
	}

	public function test_row_makes_a_list_of_text_cells() {
		$this->assertSame( array( '1', '=2', 'x', '' ), Takeos_Cells::row( array( 'a' => 1, 'b' => '=2', 'c' => 'x', 'd' => null ) ) );
	}

	public function test_order_row_keeps_formula_like_values_as_typed() {
		$this->connect();
		$row = Takeos_Columns::row( $this->order( 9, array( 'billing_first_name' => '=IMPORTXML("http://x")', 'billing_last_name' => '', 'note' => '@mention' ) ) );
		$this->assertSame( '=IMPORTXML("http://x")', $row[3] );
		$this->assertSame( '@mention', $row[12] );
		$this->assertSame( '+21620123456', $row[4] );
	}
}
