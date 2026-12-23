<?php
namespace CodConfirm\WP\Tests;

use WPStub;

final class SendingTest extends TestCase {

	public function test_cod_order_sends_template_with_mocked_http() {
		$order = new \WC_Order( 42 );
		$this->assertTrue( $this->flow->maybe_send_confirmation( $order ) );

		$this->assertCount( 1, WPStub::$http );
		$req = WPStub::$http[0];
		$this->assertSame( 'https://graph.facebook.com/v21.0/1111/messages', $req['url'] );
		$this->assertSame( 'Bearer TOKEN_PLACEHOLDER', $req['args']['headers']['Authorization'] );
		$this->assertSame( 15, $req['args']['timeout'] );
		$body = WPStub::body( 0 );
		$this->assertSame( '21620123456', $body['to'] );
		$this->assertSame( 'template', $body['type'] );
		$this->assertSame( 'cod_confirm', $body['template']['name'] );
		$this->assertSame( 'ar', $body['template']['language']['code'] );
		$this->assertSame(
			array( 'Amira', '42', '59.900 TND' ),
			array_column( $body['template']['components'][0]['parameters'], 'text' )
		);

		$this->assertSame( 'pending', $order->meta['_codcw_state'] );
		$this->assertSame( '21620123456', $order->meta['_codcw_phone'] );
		$this->assertSame( 'wamid.AUTO1', $order->meta['_codcw_wamid'] );
		$this->assertIsInt( $order->meta['_codcw_sent_at'] );
		$this->assertSame( 1, $order->saved );
		$this->assertStringContainsString( 'sent', end( $order->notes ) );
	}

	public function test_language_setting_is_the_template_language() {
		$this->set( 'language', 'fr' );
		$this->flow->maybe_send_confirmation( new \WC_Order( 1 ) );
		$this->assertSame( 'fr', WPStub::body( 0 )['template']['language']['code'] );
	}

	public function test_non_cod_order_is_ignored() {
		$order = new \WC_Order( 1, array( 'payment_method' => 'stripe' ) );
		$this->assertFalse( $this->flow->maybe_send_confirmation( $order ) );
		$this->assertSame( array(), WPStub::$http );
		$this->assertSame( array(), $order->notes );
	}

	public function test_sent_only_once() {
		$order = new \WC_Order( 1 );
		$this->flow->maybe_send_confirmation( $order );
		$this->assertFalse( $this->flow->maybe_send_confirmation( $order ) );
		$this->assertCount( 1, WPStub::$http );
	}

	public function test_incomplete_settings_send_nothing() {
		$this->set( 'access_token', '' );
		$this->assertFalse( $this->flow->maybe_send_confirmation( new \WC_Order( 1 ) ) );
		$this->assertSame( array(), WPStub::$http );
	}

	public function test_invalid_phone_adds_note() {
		$order = new \WC_Order( 1, array( 'phone' => '123' ) );
		$this->assertFalse( $this->flow->maybe_send_confirmation( $order ) );
		$this->assertSame( array(), WPStub::$http );
		$this->assertStringContainsString( 'not valid', $order->notes[0] );
	}

	public function test_country_calling_code_used_for_national_numbers() {
		$this->flow->maybe_send_confirmation( new \WC_Order( 1, array( 'phone' => '06 12 34 56 78', 'country' => 'MA' ) ) );
		$this->assertSame( '212612345678', WPStub::body( 0 )['to'] );
	}

	public function test_country_with_several_codes_and_unknown_country() {
		$this->flow->maybe_send_confirmation( new \WC_Order( 1, array( 'phone' => '5551234567', 'country' => 'XX' ) ) );
		$this->assertSame( '15551234567', WPStub::body( 0 )['to'] );
		$this->flow->maybe_send_confirmation( new \WC_Order( 2, array( 'phone' => '+33612345678', 'country' => '' ) ) );
		$this->assertSame( '33612345678', WPStub::body( 1 )['to'] );
	}

	public function test_api_error_is_noted_and_state_not_set() {
		WPStub::$http_queue[] = array( 'response' => array( 'code' => 400 ), 'body' => '{"error":{"message":"Template name does not exist"}}' );
		$order                = new \WC_Order( 1 );
		$this->assertFalse( $this->flow->maybe_send_confirmation( $order ) );
		$this->assertArrayNotHasKey( '_codcw_state', $order->meta );
		$this->assertStringContainsString( 'Template name does not exist', $order->notes[0] );
	}

	public function test_http_error_without_message_and_wp_error() {
		WPStub::$http_queue[] = array( 'response' => array( 'code' => 500 ), 'body' => 'oops' );
		WPStub::$http_queue[] = new \WP_Error( 'http_request_failed', 'cURL error 28' );
		$a                    = new \WC_Order( 1 );
		$b                    = new \WC_Order( 2 );
		$this->flow->maybe_send_confirmation( $a );
		$this->flow->maybe_send_confirmation( $b );
		$this->assertStringContainsString( 'HTTP 500', $a->notes[0] );
		$this->assertStringContainsString( 'cURL error 28', $b->notes[0] );
	}

	public function test_client_refuses_without_credentials() {
		$this->set( 'phone_number_id', '' );
		$r = $this->client->send_text( '216', 'hi' );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( 'missing credentials', $r['error'] );
		$this->assertSame( array(), WPStub::$http );
	}

	public function test_classic_checkout_hook_adapter() {
		WPStub::$orders[5] = new \WC_Order( 5 );
		$this->flow->on_classic_checkout( 5 );
		$this->assertCount( 1, WPStub::$http );
		$this->flow->on_classic_checkout( 999 );   // unknown order: nothing
		$this->flow->on_classic_checkout( 0, array(), new \WC_Order( 6 ) );
		$this->assertCount( 2, WPStub::$http );
	}

	public function test_hooks_registered() {
		$this->flow->register();
		$this->assertArrayHasKey( 'woocommerce_checkout_order_processed', WPStub::$actions );
		$this->assertArrayHasKey( 'woocommerce_store_api_checkout_order_processed', WPStub::$actions );
	}
}
