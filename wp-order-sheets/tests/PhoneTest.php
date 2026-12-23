<?php
/**
 * E.164 phone numbers for TN, MA, DZ, EG, SA, AE, KW, QA, BH, OM.
 */
class PhoneTest extends Takeos_TestCase {

	public static function valid() {
		return array(
			// Tunisia +216, 8 digits.
			'TN local'                 => array( '20 123 456', 'TN', '+21620123456' ),
			'TN plus'                  => array( '+216 20 123 456', 'TN', '+21620123456' ),
			'TN 00'                    => array( '00216-20-123-456', 'TN', '+21620123456' ),
			'TN no plus'               => array( '21620123456', 'TN', '+21620123456' ),
			'TN Arabic-Indic digits'   => array( '٢٠ ١٢٣ ٤٥٦', 'TN', '+21620123456' ),
			'TN landline 71'           => array( '71 234 567', 'TN', '+21671234567' ),
			'TN national starts 216'   => array( '21 612 345', 'TN', '+21621612345' ),
			// Morocco +212, trunk 0, 9 digits.
			'MA mobile trunk 0'        => array( '0612-345678', 'MA', '+212612345678' ),
			'MA plus'                  => array( '+212 6 12 34 56 78', 'MA', '+212612345678' ),
			'MA plus with trunk'       => array( '+212 (0)6 12 34 56 78', 'MA', '+212612345678' ),
			'MA landline'              => array( '0522 123 456', 'MA', '+212522123456' ),
			// Algeria +213: mobile 9 digits, landline 8.
			'DZ mobile'                => array( '0551 23 45 67', 'DZ', '+213551234567' ),
			'DZ landline'              => array( '021 12 34 56', 'DZ', '+21321123456' ),
			'DZ 00'                    => array( '00213 661 234 567', '', '+213661234567' ),
			// Egypt +20: mobile 10 digits after the trunk 0.
			'EG mobile'                => array( '0101 234 5678', 'EG', '+201012345678' ),
			'EG mobile 15'             => array( '01512345678', 'EG', '+201512345678' ),
			'EG plus'                  => array( '+20 100 123 4567', '', '+201001234567' ),
			'EG Cairo landline'        => array( '02 2345 6789', 'EG', '+20223456789' ),
			// Saudi Arabia +966.
			'SA mobile'                => array( '050 123 4567', 'SA', '+966501234567' ),
			'SA plus'                  => array( '+966 55 123 4567', '', '+966551234567' ),
			'SA landline'              => array( '011 234 5678', 'SA', '+966112345678' ),
			'SA Persian digits'        => array( '۰۵۰۱۲۳۴۵۶۷', 'SA', '+966501234567' ),
			// UAE +971.
			'AE mobile'                => array( '050 123 4567', 'AE', '+971501234567' ),
			'AE Dubai landline'        => array( '04 123 4567', 'AE', '+97141234567' ),
			'AE 00'                    => array( '00971 55 123 4567', 'AE', '+971551234567' ),
			// Kuwait +965, 8 digits, no trunk.
			'KW mobile'                => array( '5123 4567', 'KW', '+96551234567' ),
			'KW plus'                  => array( '+965 9876 5432', '', '+96598765432' ),
			// Qatar +974.
			'QA mobile'                => array( '3312 3456', 'QA', '+97433123456' ),
			'QA plus'                  => array( '+974 5512 3456', '', '+97455123456' ),
			// Bahrain +973.
			'BH mobile'                => array( '3612 3456', 'BH', '+97336123456' ),
			'BH landline'              => array( '1712 3456', 'BH', '+97317123456' ),
			// Oman +968.
			'OM mobile'                => array( '9123 4567', 'OM', '+96891234567' ),
			'OM plus'                  => array( '+968 7123 4567', '', '+96871234567' ),
			// Country from the number wins over the order country.
			'number country wins'      => array( '+212 612 345 678', 'TN', '+212612345678' ),
			'lower case country'       => array( '20123456', 'tn', '+21620123456' ),
			// Another country, typed with +: kept as E.164.
			'France with plus'         => array( '+33 6 12 34 56 78', 'TN', '+33612345678' ),
		);
	}

	/**
	 * @dataProvider valid
	 */
	public function test_valid_numbers( $raw, $country, $expected ) {
		$this->assertSame( $expected, Takeos_Phone::to_e164( $raw, $country ) );
	}

	public static function invalid() {
		return array(
			'empty'                    => array( '', 'TN' ),
			'letters'                  => array( 'no phone', 'TN' ),
			'TN too short'             => array( '2012345', 'TN' ),
			'TN too long'              => array( '201234567', 'TN' ),
			'TN wrong first digit'     => array( '10 123 456', 'TN' ),
			'MA wrong first digit'     => array( '0312345678', 'MA' ),
			'EG mobile too short'      => array( '0101234567', 'EG' ),
			'SA mobile too long'       => array( '0501234567890', 'SA' ),
			'KW 7 digits'              => array( '5123456', 'KW' ),
			'QA wrong first digit'     => array( '2212 3456', 'QA' ),
			'OM wrong first digit'     => array( '5123 4567', 'OM' ),
			'BH wrong first digit'     => array( '4123 4567', 'BH' ),
			'unknown country, local'   => array( '0612345678', 'FR' ),
			'no country at all'        => array( '20123456', '' ),
			'plus with short number'   => array( '+1234', 'TN' ),
			'TN code but invalid rest' => array( '+216 10 123 456', 'TN' ),
		);
	}

	/**
	 * @dataProvider invalid
	 */
	public function test_invalid_numbers_give_an_empty_string( $raw, $country ) {
		$this->assertSame( '', Takeos_Phone::to_e164( $raw, $country ) );
	}

	public function test_ten_countries() {
		$this->assertSame( array( 'TN', 'MA', 'DZ', 'EG', 'SA', 'AE', 'KW', 'QA', 'BH', 'OM' ), Takeos_Phone::countries() );
	}

	public function test_row_keeps_what_was_typed_when_the_number_is_invalid() {
		$values = Takeos_Columns::values( new WC_Order( 5, array( 'billing_phone' => 'call after 6pm' ) ) );
		$this->assertSame( 'call after 6pm', $values['phone'] );
	}

	public function test_row_uses_the_shop_country_when_the_order_has_none() {
		WPStub::$options['woocommerce_default_country'] = 'MA:';
		$values = Takeos_Columns::values( new WC_Order( 5, array( 'billing_country' => '', 'billing_phone' => '0612345678' ) ) );
		$this->assertSame( '+212612345678', $values['phone'] );
	}
}
