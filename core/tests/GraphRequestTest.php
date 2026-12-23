<?php
namespace CodConfirm\Core\Tests;

use CodConfirm\Core\GraphRequest;
use PHPUnit\Framework\TestCase;

final class GraphRequestTest extends TestCase {

	public function test_url_and_headers() {
		$this->assertSame( 'https://graph.facebook.com/' . GraphRequest::VERSION . '/123/messages', GraphRequest::url( '123' ) );
		$this->assertSame( 'https://graph.facebook.com/' . GraphRequest::VERSION . '/a%2Fb/messages', GraphRequest::url( 'a/b' ) );
		$this->assertSame( 'Bearer TOKEN', GraphRequest::headers( 'TOKEN' )['Authorization'] );
		$this->assertSame( 'application/json', GraphRequest::headers( 'TOKEN' )['Content-Type'] );
	}

	public function test_template_with_params() {
		$b = GraphRequest::template( '216', 'cod_confirm', 'ar', array( 'k' => 'Ali', 'n' => '#12' ) );
		$this->assertSame( 'template', $b['type'] );
		$this->assertSame( 'cod_confirm', $b['template']['name'] );
		$this->assertSame( array( 'code' => 'ar' ), $b['template']['language'] );
		$this->assertSame(
			array(
				array( 'type' => 'text', 'text' => 'Ali' ),
				array( 'type' => 'text', 'text' => '#12' ),
			),
			$b['template']['components'][0]['parameters']
		);
		$this->assertSame( 'body', $b['template']['components'][0]['type'] );
	}

	public function test_template_without_params() {
		$b = GraphRequest::template( '216', 'cod_reminder', 'fr' );
		$this->assertArrayNotHasKey( 'components', $b['template'] );
	}

	public function test_text_and_message_id() {
		$b = GraphRequest::text( '216', 'hi' );
		$this->assertSame( array( 'preview_url' => false, 'body' => 'hi' ), $b['text'] );
		$this->assertSame( 'whatsapp', $b['messaging_product'] );
		$this->assertSame( 'wamid.X', GraphRequest::message_id( array( 'messages' => array( array( 'id' => 'wamid.X' ) ) ) ) );
		$this->assertSame( '', GraphRequest::message_id( array() ) );
		$this->assertSame( '', GraphRequest::message_id( null ) );
	}
}
