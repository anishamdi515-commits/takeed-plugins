<?php
namespace CodConfirm\WP\Tests;

use WPStub;

require_once __DIR__ . '/MetaTestCase.php';

final class MetaClientTest extends MetaTestCase {

	private function event() {
		return array( 'event_name' => 'Lead', 'event_time' => 1700000000, 'event_id' => 'e1', 'action_source' => 'website', 'user_data' => array( 'em' => array( 'x' ) ) );
	}

	public function test_request_shape() {
		$this->queue_http( $this->ok_response() );
		$r = $this->mclient->send_event( $this->event() );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 'events_received=1 fbtrace_id=AbC123', $r['summary'] );
		$call = WPStub::$http[0];
		$this->assertSame( 'https://graph.facebook.com/v27.0/' . self::PIXEL . '/events', $call['url'] );
		$this->assertStringNotContainsString( self::TOKEN, $call['url'], 'the token is never in the URL' );
		$this->assertSame( self::TOKEN, $call['args']['body']['access_token'] );
		$this->assertSame( array( $this->event() ), json_decode( $call['args']['body']['data'], true ) );
		$this->assertArrayNotHasKey( 'test_event_code', $call['args']['body'] );
		$this->assertSame( 15, $call['args']['timeout'] );
	}

	public function test_test_event_code_is_sent_only_when_given() {
		$this->queue_http( $this->ok_response() );
		$this->mclient->send_event( $this->event(), 'TEST123' );
		$this->assertSame( 'TEST123', WPStub::$http[0]['args']['body']['test_event_code'] );
	}

	public function test_api_version_can_be_filtered_but_only_to_a_valid_one() {
		add_filter( 'codcw_meta_api_version', function () { return 'v99.0'; } );
		$this->queue_http( $this->ok_response() );
		$this->mclient->send_event( $this->event() );
		$this->assertStringContainsString( '/v99.0/', WPStub::$http[0]['url'] );
		WPStub::$filters = array( 'codcw_meta_api_version' => array( function () { return '../evil'; } ) );
		$this->queue_http( $this->ok_response() );
		$this->mclient->send_event( $this->event() );
		$this->assertStringContainsString( '/v27.0/', WPStub::$http[1]['url'] );
	}

	/** @return array<string, array> */
	public function verdicts() {
		$err = function ( $code, $g = 0, $extra = array() ) {
			return array( 'response' => array( 'code' => $code ), 'body' => json_encode( array( 'error' => array( 'message' => 'm', 'code' => $g ) + $extra ) ) );
		};
		return array(
			'500 retries'               => array( $err( 500 ), true, false ),
			'503 retries'               => array( $err( 503 ), true, false ),
			'429 retries'               => array( $err( 429 ), true, false ),
			'graph code 4 (rate limit)' => array( $err( 400, 4 ), true, false ),
			'graph code 2 (temporary)'  => array( $err( 400, 2 ), true, false ),
			'is_transient retries'      => array( $err( 400, 99, array( 'is_transient' => true ) ), true, false ),
			'400 invalid parameter'     => array( $err( 400, 100 ), false, false ),
			'403 permission'            => array( $err( 403, 200 ), false, false ),
			'190 invalid token'         => array( $err( 400, 190 ), false, true ),
			'401'                       => array( $err( 401 ), false, true ),
			'html error page 502'       => array( array( 'response' => array( 'code' => 502 ), 'body' => '<html>bad gateway</html>' ), true, false ),
		);
	}

	/** @dataProvider verdicts */
	public function test_failures_are_classified( $response, $retry, $invalid_token ) {
		$this->queue_http( $response );
		$r = $this->mclient->send_event( $this->event() );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( $retry, $r['retry'] );
		$this->assertSame( $invalid_token, $r['invalid_token'] );
		$this->assertStringStartsWith( 'HTTP ' . $response['response']['code'], $r['summary'] );
	}

	public function test_network_error_retries_and_never_leaks_the_token() {
		$this->queue_http( new \WP_Error( 'http_request_failed', 'cURL error 28: timed out for https://graph.facebook.com/x?access_token=' . self::TOKEN . '&a=1' ) );
		$r = $this->mclient->send_event( $this->event() );
		$this->assertTrue( $r['retry'] );
		$this->assertStringStartsWith( 'Network error: cURL error 28', $r['summary'] );
		$this->assertStringNotContainsString( self::TOKEN, $r['summary'] );
	}

	public function test_a_token_echoed_by_meta_is_redacted() {
		$this->queue_http( $this->error_response( 400, 100, 'Bad token ' . self::TOKEN ) );
		$this->assertStringNotContainsString( self::TOKEN, $this->mclient->send_event( $this->event() )['summary'] );
	}

	public function test_success_without_events_received_is_a_failure() {
		$this->queue_http( array( 'response' => array( 'code' => 200 ), 'body' => '{"events_received":0}' ) );
		$r = $this->mclient->send_event( $this->event() );
		$this->assertFalse( $r['ok'] );
		$this->assertFalse( $r['retry'] );
		$this->assertStringContainsString( 'events_received=0', $r['summary'] );
	}

	public function test_check_token_asks_for_the_dataset_with_a_get() {
		$this->queue_http( array( 'response' => array( 'code' => 200 ), 'body' => '{"name":"My Pixel","id":"' . self::PIXEL . '"}' ) );
		$r = $this->mclient->check_token();
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 'Dataset ' . self::PIXEL . ' (My Pixel)', $r['summary'] );
		$this->assertSame( 'GET', WPStub::$http[0]['method'] );
		$this->assertStringStartsWith( 'https://graph.facebook.com/v27.0/' . self::PIXEL . '?', WPStub::$http[0]['url'] );
		$this->assertStringContainsString( 'fields=id%2Cname', WPStub::$http[0]['url'] );
	}

	public function test_check_token_rejected() {
		$this->queue_http( $this->error_response( 400, 190, 'Error validating access token' ) );
		$r = $this->mclient->check_token();
		$this->assertFalse( $r['ok'] );
		$this->assertTrue( $r['invalid_token'] );
	}

	public function test_check_token_code_100_is_inconclusive_not_invalid() {
		$this->queue_http( $this->error_response( 400, 100, '(#100) Missing Permission' ) );
		$r = $this->mclient->check_token();
		$this->assertFalse( $r['ok'] );
		$this->assertTrue( $r['inconclusive'] );
		$this->assertFalse( $r['invalid_token'] );
		$this->assertFalse( $r['retry'] );
	}

	public function test_code_100_on_a_real_event_is_never_inconclusive() {
		$this->queue_http( $this->error_response( 400, 100, 'Invalid parameter' ) );
		$r = $this->mclient->send_event( $this->event() );
		$this->assertFalse( $r['inconclusive'] );
	}
}
