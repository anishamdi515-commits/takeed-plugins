<?php
use PHPUnit\Framework\TestCase;

final class ClassifierTest extends TestCase {

	private function c( $code, array $extra = array() ) {
		return TAKELC_Classifier::classify( array_merge( array( 'code' => $code, 'url' => 'https://example.com/page', 'redirects' => 0, 'headers' => array(), 'body' => '', 'error' => '' ), $extra ) );
	}

	public static function codes() {
		return array(
			// code => class.
			'200 OK'                 => array( 200, 'ok' ),
			'201 Created'            => array( 201, 'ok' ),
			'202 Accepted'           => array( 202, 'ok' ),
			'204 No Content'         => array( 204, 'ok' ),
			'206 Partial (range GET)' => array( 206, 'ok' ),
			'304 Not Modified'       => array( 304, 'ok' ),
			'300 no target'          => array( 300, 'fail' ),
			'301 no target'          => array( 301, 'fail' ),
			'302 no target'          => array( 302, 'fail' ),
			'307 no target'          => array( 307, 'fail' ),
			'400 Bad Request'        => array( 400, 'fail' ),
			'401 Unauthorized'       => array( 401, 'blocked' ),
			'403 Forbidden'          => array( 403, 'blocked' ),
			'404 Not Found'          => array( 404, 'fail' ),
			'405 Method Not Allowed' => array( 405, 'blocked' ),
			'406 Not Acceptable'     => array( 406, 'blocked' ),
			'407 Proxy Auth'         => array( 407, 'blocked' ),
			'408 Request Timeout'    => array( 408, 'fail' ),
			'410 Gone'               => array( 410, 'fail' ),
			'418 Teapot'             => array( 418, 'fail' ),
			'429 Too Many Requests'  => array( 429, 'blocked' ),
			'451 Unavailable'        => array( 451, 'blocked' ),
			'500 Server Error'       => array( 500, 'fail' ),
			'501 Not Implemented'    => array( 501, 'fail' ),
			'502 Bad Gateway'        => array( 502, 'fail' ),
			'503 Unavailable'        => array( 503, 'blocked' ),
			'504 Gateway Timeout'    => array( 504, 'fail' ),
			'520 Cloudflare unknown' => array( 520, 'fail' ),
			'522 Cloudflare timeout' => array( 522, 'fail' ),
			'999 LinkedIn'           => array( 999, 'blocked' ),
		);
	}

	/** @dataProvider codes */
	public function test_every_status_code_has_a_class( $code, $class ) {
		$this->assertSame( $class, $this->c( $code )[0], "HTTP $code" );
	}

	public function test_a_working_page_after_redirects_is_a_redirect() {
		$this->assertSame( 'redirect', $this->c( 200, array( 'redirects' => 1 ) )[0] );
		$this->assertSame( 'redirect', $this->c( 200, array( 'redirects' => 5 ) )[0] );
		$this->assertSame( 'ok', $this->c( 200, array( 'redirects' => 0 ) )[0] );
	}

	public function test_a_redirect_to_a_missing_page_is_a_failure() {
		$this->assertSame( 'fail', $this->c( 404, array( 'redirects' => 2 ) )[0] );
	}

	public function test_a_redirect_to_a_blocked_page_is_blocked() {
		$this->assertSame( 'blocked', $this->c( 403, array( 'redirects' => 1 ) )[0] );
	}

	public static function errors() {
		return array(
			'timeout curl'        => array( 'cURL error 28: Operation timed out after 10001 milliseconds', 'timeout' ),
			'timeout wp'          => array( 'Operation timed out', 'timeout' ),
			'dns'                 => array( 'cURL error 6: Could not resolve host: nope.example', 'dns' ),
			'dns getaddrinfo'     => array( 'getaddrinfo failed', 'dns' ),
			'ssl certificate'     => array( 'cURL error 60: SSL certificate problem: certificate has expired', 'ssl' ),
			'refused'             => array( 'cURL error 7: Failed to connect: Connection refused', 'refused' ),
			'redirect loop'       => array( 'Too many redirects', 'redirect-loop' ),
			'unknown'             => array( 'Something odd', 'error' ),
		);
	}

	/** @dataProvider errors */
	public function test_transport_errors_are_failures_with_a_reason( $message, $reason ) {
		$r = $this->c( 0, array( 'error' => $message ) );
		$this->assertSame( array( 'fail', $reason ), $r );
	}

	public static function bot_pages() {
		return array(
			'cloudflare just a moment' => array( 403, '<!DOCTYPE html><title>Just a moment...</title>' ),
			'cloudflare attention'     => array( 403, '<title>Attention Required! | Cloudflare</title>' ),
			'cloudflare 503 challenge' => array( 503, '<script>cf-chl-bypass</script>' ),
			'cloudflare 200 challenge' => array( 200, '<title>Just a moment...</title>' ),
			'amazon captcha'           => array( 200, 'Type the characters you see in this image' ),
			'amazon support mail'      => array( 503, 'To discuss automated access to Amazon data please contact api-services-support@amazon.com' ),
			'robot check'              => array( 200, '<title>Robot Check</title>' ),
			'akamai denied'            => array( 403, '<title>Access Denied</title>' ),
			'incapsula'                => array( 403, '<iframe src="/_Incapsula_Resource?x">' ),
			'perimeterx'               => array( 403, '<div id="px-captcha">' ),
			'datadome'                 => array( 403, '<script src="https://captcha-delivery.com/x">' ),
			'human check'              => array( 200, 'Please verify you are a human' ),
		);
	}

	/** @dataProvider bot_pages */
	public function test_bot_protection_pages_are_blocked_never_broken( $code, $body ) {
		$this->assertSame( array( 'blocked', 'bot-protection' ), $this->c( $code, array( 'body' => $body ) ) );
	}

	public function test_the_cloudflare_header_alone_is_enough() {
		$this->assertSame( 'blocked', $this->c( 403, array( 'headers' => array( 'cf-mitigated' => 'challenge' ) ) )[0] );
		$this->assertSame( 'blocked', $this->c( 200, array( 'headers' => array( 'cf-mitigated' => 'challenge' ) ) )[0] );
	}

	public function test_an_ordinary_404_page_stays_a_failure_even_with_a_body() {
		$this->assertSame( 'fail', $this->c( 404, array( 'body' => '<h1>Page not found</h1>' ) )[0] );
	}

	public function test_amazon_server_errors_and_503_are_blocked() {
		foreach ( array( 500, 502, 503, 504 ) as $code ) {
			$this->assertSame( 'blocked', $this->c( $code, array( 'url' => 'https://www.amazon.com/dp/B000123456' ) )[0], "amazon $code" );
		}
		$this->assertSame( 'blocked', $this->c( 503, array( 'url' => 'https://www.amazon.de/gp/product/B0' ) )[0] );
		$this->assertSame( 'blocked', $this->c( 503, array( 'url' => 'https://amazon.co.uk/dp/B0' ) )[0] );
		$this->assertSame( 'blocked', $this->c( 503, array( 'url' => 'https://amzn.to/abc' ) )[0] );
	}

	public function test_amazon_404_is_still_a_failure_and_other_hosts_are_unchanged() {
		$this->assertSame( 'fail', $this->c( 404, array( 'url' => 'https://www.amazon.com/dp/B000' ) )[0] );
		$this->assertSame( 'fail', $this->c( 500, array( 'url' => 'https://notamazon.com/dp/x' ) )[0] );
		$this->assertSame( 'fail', $this->c( 500, array( 'url' => 'https://amazon.example.org/dp/x' ) )[0], 'not an amazon.* shop host' );
	}

	public function test_missing_fields_do_not_break_it() {
		$this->assertSame( 'fail', TAKELC_Classifier::classify( array() )[0] );
		$this->assertSame( 'ok', TAKELC_Classifier::classify( array( 'code' => 200 ) )[0] );
	}
}
