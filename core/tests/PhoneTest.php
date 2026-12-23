<?php
namespace CodConfirm\Core\Tests;

use CodConfirm\Core\Phone;
use PHPUnit\Framework\TestCase;

final class PhoneTest extends TestCase {

	/** @dataProvider cases */
	public function test_normalize( $raw, $cc, $expected ) {
		$this->assertSame( $expected, Phone::normalize( $raw, $cc ) );
	}

	public static function cases() {
		return array(
			'plus intl'               => array( '+216 20 123 456', '216', '21620123456' ),
			'plus other country'      => array( '+33 6 12 34 56 78', '216', '33612345678' ),
			'00 prefix'               => array( '0021620123456', '216', '21620123456' ),
			'trunk zero'              => array( '06 12 34 56 78', '212', '212612345678' ),
			'arabic-indic trunk zero' => array( '٠٦١٢٣٤٥٦٧٨', '212', '212612345678' ),
			'national no trunk'       => array( '20 123 456', '216', '21620123456' ),
			'already intl no plus'    => array( '21620123456', '216', '21620123456' ),
			'short starting with cc'  => array( '21612345', '216', '21621612345' ),
			'no calling code'         => array( '21620123456', '', '21620123456' ),
			'too short'               => array( '12345', '', '' ),
			'too long'                => array( '+1234567890123456', '', '' ),
			'letters only'            => array( 'n/a', '216', '' ),
			'cc with plus sign'       => array( '20123456', '+216', '21620123456' ),
		);
	}
}
