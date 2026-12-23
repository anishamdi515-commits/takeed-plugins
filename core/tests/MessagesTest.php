<?php
namespace CodConfirm\Core\Tests;

use CodConfirm\Core\Messages;
use PHPUnit\Framework\TestCase;

final class MessagesTest extends TestCase {

	public function test_every_key_in_every_language() {
		foreach ( array_keys( Messages::TEXTS ) as $key ) {
			foreach ( Messages::LANGUAGES as $lang ) {
				$this->assertNotSame( '', Messages::get( $key, $lang ), "$key/$lang" );
			}
		}
	}

	public function test_placeholders() {
		$this->assertSame(
			'Done. Order #12 will be delivered in the evening. Thank you!',
			Messages::get( 'slot_saved', 'en', array( 'order' => '#12', 'slot' => Messages::slot_label( 'evening', 'en' ) ) )
		);
		$this->assertStringContainsString( '#12', Messages::get( 'cancelled', 'fr', array( 'order' => '#12' ) ) );
	}

	public function test_arabic_lines_start_with_rlm() {
		$text = Messages::get( 'ask_slot', 'ar', array( 'order' => '#7' ) );
		foreach ( explode( "\n", $text ) as $line ) {
			$this->assertSame( Messages::RLM, mb_substr( $line, 0, 1 ) );
		}
		$this->assertStringNotContainsString( Messages::RLM, Messages::get( 'ask_slot', 'fr' ) );
	}

	public function test_unknown_language_falls_back_to_english() {
		$this->assertSame( 'en', Messages::language( 'de' ) );
		$this->assertSame( Messages::get( 'cancelled', 'en' ), Messages::get( 'cancelled', 'de' ) );
	}

	public function test_unknown_key_and_slot() {
		$this->assertSame( '', Messages::get( 'nope', 'en' ) );
		$this->assertSame( '', Messages::slot_label( 'noon', 'en' ) );
		$this->assertSame( 'صباحاً', Messages::slot_label( 'morning', 'ar' ) );
		$this->assertSame( 'le soir', Messages::slot_label( 'evening', 'fr' ) );
	}
}
