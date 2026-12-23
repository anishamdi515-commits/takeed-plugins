<?php
use PHPUnit\Framework\TestCase;

final class PhoneTest extends TestCase {

	public static function countries() {
		// iso, calling code, a national number (no trunk zero), a local way of typing it, default country of the shop.
		return array(
			'Tunisia'      => array( 'TN', '216', '20123456', '20 123 456' ),
			'Morocco'      => array( 'MA', '212', '612345678', '0612-345-678' ),
			'Algeria'      => array( 'DZ', '213', '551234567', '0551 23 45 67' ),
			'Egypt'        => array( 'EG', '20', '1012345678', '010 1234 5678' ),
			'Saudi Arabia' => array( 'SA', '966', '512345678', '051 234 5678' ),
			'UAE'          => array( 'AE', '971', '501234567', '050 123 4567' ),
			'Kuwait'       => array( 'KW', '965', '51234567', '5123 4567' ),
			'Qatar'        => array( 'QA', '974', '33123456', '3312 3456' ),
			'Oman'         => array( 'OM', '968', '91234567', '9123 4567' ),
			'Bahrain'      => array( 'BH', '973', '36001234', '3600 1234' ),
		);
	}

	/** @dataProvider countries */
	public function test_every_way_of_typing_gives_the_same_key( $iso, $cc, $national, $local ) {
		$want = $cc . $national;
		$this->assertSame( $want, TAKRG_Phone::normalize( '+' . $cc . $national, 'FR' === $iso ? 'TN' : $iso ), 'plus form' );
		$this->assertSame( $want, TAKRG_Phone::normalize( '00' . $cc . ' ' . $national, $iso ), '00 form' );
		$this->assertSame( $want, TAKRG_Phone::normalize( $local, $iso ), 'local form with the default country' );
		$this->assertSame( $want, TAKRG_Phone::normalize( $cc . $national, $iso ), 'code without plus' );
		$this->assertSame( $want, TAKRG_Phone::normalize( '+' . $cc . '-' . substr( $national, 0, 3 ) . ' ' . substr( $national, 3 ), 'TN' ), 'separators' );
		$this->assertSame( $want, TAKRG_Phone::normalize( '+' . $cc . '0' . $national, 'TN' ), 'trunk zero typed after the code' );
	}

	public function test_arabic_indic_digits() {
		$this->assertSame( '21620123456', TAKRG_Phone::normalize( '٢٠ ١٢٣ ٤٥٦', 'TN' ) );
		$this->assertSame( '201012345678', TAKRG_Phone::normalize( '+٢٠ ١٠١٢٣٤٥٦٧٨', 'TN' ) );
		$this->assertSame( '966512345678', TAKRG_Phone::normalize( '۰٥١٢٣٤٥٦٧٨', 'SA' ) );
	}

	public function test_default_country_decides_for_local_numbers() {
		$this->assertSame( '21620123456', TAKRG_Phone::normalize( '20123456', 'TN' ) );
		$this->assertSame( '21620123456', TAKRG_Phone::normalize( '+216 20 123 456', 'EG' ) );
		$this->assertSame( '212612345678', TAKRG_Phone::normalize( '612345678', 'MA' ) );
	}

	public function test_unknown_country_code_is_kept_as_international() {
		$this->assertSame( '33612345678', TAKRG_Phone::normalize( '+33 6 12 34 56 78', 'TN' ) );
	}

	public function test_garbage_gives_empty() {
		$this->assertSame( '', TAKRG_Phone::normalize( '', 'TN' ) );
		$this->assertSame( '', TAKRG_Phone::normalize( 'abc', 'TN' ) );
		$this->assertSame( '', TAKRG_Phone::normalize( '+12', 'TN' ) );
		$this->assertSame( '', TAKRG_Phone::normalize( '+1234567890123456', 'TN' ) );
	}

	public function test_unsupported_default_country_falls_back_to_tunisia() {
		$this->assertSame( '21620123456', TAKRG_Phone::normalize( '20123456', 'XX' ) );
	}

	public function test_all_ten_countries_are_supported() {
		$this->assertSame( array( 'TN', 'MA', 'DZ', 'EG', 'SA', 'AE', 'KW', 'QA', 'OM', 'BH' ), array_keys( TAKRG_Phone::COUNTRIES ) );
	}

	public function test_email() {
		$this->assertSame( 'a@b.com', TAKRG_Phone::normalize_email( '  A@B.com ' ) );
		$this->assertSame( '', TAKRG_Phone::normalize_email( 'not an email' ) );
	}
}
