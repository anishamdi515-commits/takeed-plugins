<?php
namespace CodConfirm\Core\Tests;

use CodConfirm\Core\ReplyParser;
use PHPUnit\Framework\TestCase;

final class ReplyParserTest extends TestCase {

	/** @dataProvider menuCases */
	public function test_menu( $text, $expected ) {
		$this->assertSame( $expected, ReplyParser::parse_menu( $text ) );
	}

	public static function menuCases() {
		return array(
			'western 1'              => array( '1', ReplyParser::CONFIRM ),
			'western 2'              => array( '2', ReplyParser::CANCEL ),
			'western 3'              => array( '3', ReplyParser::ADDRESS ),
			'arabic-indic 1'         => array( '١', ReplyParser::CONFIRM ),
			'arabic-indic 2'         => array( '٢', ReplyParser::CANCEL ),
			'arabic-indic 3'         => array( '٣', ReplyParser::ADDRESS ),
			'persian 3'              => array( '۳', ReplyParser::ADDRESS ),
			'extra spaces'           => array( "   1  \n", ReplyParser::CONFIRM ),
			'nbsp and tab'           => array( "\u{00A0}\t٢\u{00A0}", ReplyParser::CANCEL ),
			'trailing punctuation'   => array( '1.', ReplyParser::CONFIRM ),
			'arabic punctuation'     => array( '٣؟', ReplyParser::ADDRESS ),
			'rlm and lrm'            => array( "\u{200F}1\u{200E}", ReplyParser::CONFIRM ),
			'emoji around'           => array( '👍 1 👍', ReplyParser::CONFIRM ),
			'two digits'             => array( '12', null ),
			'two numbers'            => array( '1 2', null ),
			'out of range'           => array( '4', null ),
			'zero'                   => array( '0', null ),
			'word'                   => array( 'yes', null ),
			'arabic word'            => array( 'نعم', null ),
			'empty'                  => array( '', null ),
			'only spaces'            => array( '   ', null ),
			'letter a is not a menu' => array( 'A', null ),
		);
	}

	/** @dataProvider slotCases */
	public function test_slot( $text, $expected ) {
		$this->assertSame( $expected, ReplyParser::parse_slot( $text ) );
	}

	public static function slotCases() {
		return array(
			'latin A'             => array( 'A', ReplyParser::MORNING ),
			'latin a'             => array( 'a', ReplyParser::MORNING ),
			'latin B'             => array( 'B', ReplyParser::EVENING ),
			'latin b spaces'      => array( '  b  ', ReplyParser::EVENING ),
			'arabic alef hamza'   => array( 'أ', ReplyParser::MORNING ),
			'arabic bare alef'    => array( 'ا', ReplyParser::MORNING ),
			'arabic alef below'   => array( 'إ', ReplyParser::MORNING ),
			'arabic alef madda'   => array( 'آ', ReplyParser::MORNING ),
			'arabic baa'          => array( 'ب', ReplyParser::EVENING ),
			'baa with kasra'      => array( 'بِ', ReplyParser::EVENING ),
			'baa with tatweel'    => array( 'بـ', ReplyParser::EVENING ),
			'alef rlm punct'      => array( "\u{200F}أ.", ReplyParser::MORNING ),
			'digit is not a slot' => array( '1', null ),
			'c'                   => array( 'C', null ),
			'ab'                  => array( 'AB', null ),
			'word'                => array( 'morning', null ),
			'empty'               => array( '', null ),
		);
	}

	public function test_normalize() {
		$this->assertSame( 'hello world 123', ReplyParser::normalize( "  HeLLo\u{00A0}\u{00A0}World ١٢٣ !" ) );
		$this->assertSame( 'اب', ReplyParser::normalize( 'أب' ) );
		$this->assertSame( '', ReplyParser::normalize( null ) );
	}
}
