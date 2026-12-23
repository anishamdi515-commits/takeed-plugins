<?php
namespace CodConfirm\Core\Tests;

use CodConfirm\Core\Webhook;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase {

	public function test_subscription() {
		$this->assertSame( '42', Webhook::verify_subscription( 'subscribe', 'tok', '42', 'tok' ) );
		$this->assertNull( Webhook::verify_subscription( 'subscribe', 'bad', '42', 'tok' ) );
		$this->assertNull( Webhook::verify_subscription( 'unsubscribe', 'tok', '42', 'tok' ) );
		$this->assertNull( Webhook::verify_subscription( 'subscribe', '', '42', '' ) );
	}

	public function test_signature() {
		$body = '{"object":"whatsapp_business_account"}';
		$sig  = 'sha256=' . hash_hmac( 'sha256', $body, 'secret' );
		$this->assertTrue( Webhook::verify_signature( $body, $sig, 'secret' ) );
		$this->assertFalse( Webhook::verify_signature( $body . ' ', $sig, 'secret' ) );
		$this->assertFalse( Webhook::verify_signature( $body, $sig, 'other' ) );
		$this->assertFalse( Webhook::verify_signature( $body, substr( $sig, 7 ), 'secret' ) );
		$this->assertFalse( Webhook::verify_signature( $body, '', 'secret' ) );
		$this->assertFalse( Webhook::verify_signature( $body, $sig, '' ) );
	}

	public function test_messages() {
		$payload = array(
			'object' => 'whatsapp_business_account',
			'entry'  => array(
				array(
					'changes' => array(
						array(
							'value' => array(
								'metadata' => array( 'phone_number_id' => '555' ),
								'messages' => array(
									array( 'id' => 'w1', 'from' => '21620123456', 'type' => 'text', 'text' => array( 'body' => '١' ), 'timestamp' => '1700000000', 'context' => array( 'id' => 'wamid.T' ) ),
									array( 'id' => 'w2', 'from' => '+216 20', 'type' => 'button', 'button' => array( 'text' => '2' ) ),
									array( 'id' => 'w3', 'from' => '216', 'type' => 'interactive', 'interactive' => array( 'button_reply' => array( 'title' => 'A' ) ) ),
									array( 'id' => 'w4', 'from' => '216', 'type' => 'image', 'image' => array() ),
									array( 'id' => 'w5', 'type' => 'text', 'text' => array( 'body' => 'no sender' ) ),
									array( 'from' => '216', 'type' => 'interactive', 'interactive' => array( 'list_reply' => array() ) ),
								),
							),
						),
						array( 'value' => array( 'statuses' => array( array( 'status' => 'read' ) ) ) ),
						array(),
					),
				),
				array(),
			),
		);
		$m       = Webhook::messages( $payload );
		$this->assertCount( 5, $m );
		$this->assertSame(
			array(
				'id'              => 'w1',
				'from'            => '21620123456',
				'text'            => '١',
				'context_id'      => 'wamid.T',
				'timestamp'       => 1700000000,
				'phone_number_id' => '555',
			),
			$m[0]
		);
		$this->assertSame( '21620', $m[1]['from'] );
		$this->assertSame( '2', $m[1]['text'] );
		$this->assertSame( '', $m[1]['context_id'] );
		$this->assertSame( 0, $m[1]['timestamp'] );
		$this->assertSame( 'A', $m[2]['text'] );
		$this->assertSame( '[image]', $m[3]['text'] );
		$this->assertSame( '[interactive]', $m[4]['text'] );
	}

	public function test_media_and_reactions_become_text() {
		$msg = static function ( array $m ) {
			$out = Webhook::messages( array( 'entry' => array( array( 'changes' => array( array( 'value' => array( 'messages' => array( $m + array( 'from' => '21620123456', 'id' => 'x' ) ) ) ) ) ) ) ) );
			return $out ? $out[0]['text'] : null;
		};
		$this->assertSame( '[voice]', $msg( array( 'type' => 'audio', 'audio' => array( 'voice' => true ) ) ) );
		$this->assertSame( '[image]', $msg( array( 'type' => 'image', 'image' => array( 'caption' => '1' ) ) ) );
		$this->assertSame( '[sticker]', $msg( array( 'type' => 'sticker' ) ) );
		$this->assertSame( '[video]', $msg( array( 'type' => 'video' ) ) );
		$this->assertSame( '[location]', $msg( array( 'type' => 'location' ) ) );
		$this->assertSame( '[unsupported]', $msg( array( 'type' => 'unsupported' ) ) );
		$this->assertSame( '👍', $msg( array( 'type' => 'reaction', 'reaction' => array( 'emoji' => '👍', 'message_id' => 'wamid.T' ) ) ) );
		$this->assertNull( $msg( array( 'type' => 'reaction', 'reaction' => array( 'emoji' => '' ) ) ) ); // reaction removed
		$this->assertNull( $msg( array( 'id' => 'y' ) ) ); // no type
		$this->assertSame( '[xy]', $msg( array( 'type' => 'X-Y<>' ) ) ); // type is sanitised
	}

	public function test_messages_bad_payloads() {
		$this->assertSame( array(), Webhook::messages( null ) );
		$this->assertSame( array(), Webhook::messages( array( 'entry' => 'x' ) ) );
		$this->assertSame( array(), Webhook::messages( array( 'entry' => array( array( 'changes' => array( array( 'value' => array( 'messages' => array( array( 'from' => '1', 'type' => 'text' ) ) ) ) ) ) ) ) ) );
		$m = Webhook::messages( array( 'entry' => array( array( 'changes' => array( array( 'value' => array( 'messages' => array( array( 'from' => '9', 'type' => 'text', 'text' => array( 'body' => 'x' ) ) ) ) ) ) ) ) ) );
		$this->assertSame( '', $m[0]['id'] );
		$this->assertSame( '', $m[0]['phone_number_id'] );
	}
}
