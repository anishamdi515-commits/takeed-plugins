<?php
/**
 * HMAC signature and request body.
 */
class SignerTest extends Takeos_TestCase {

	private function events() {
		return array(
			array( 'type' => 'headers', 'sheet' => 'Orders', 'row' => array( 'Order ID', 'Phone' ) ),
			array( 'type' => 'upsert', 'id' => '101', 'event' => 'created', 'sheet' => 'Orders', 'row' => array( '101', '+21620123456' ) ),
		);
	}

	public function test_signature_is_hmac_sha256_of_ts_nonce_events() {
		$json = Takeos_Signer::events_json( $this->events() );
		$this->assertSame( hash_hmac( 'sha256', '1767225600.abc123def456.' . $json, self::SECRET ), Takeos_Signer::sign( self::SECRET, 1767225600, 'abc123def456', $json ) );
	}

	public function test_signature_is_64_lowercase_hex() {
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', Takeos_Signer::sign( self::SECRET, 1, 'n', '[]' ) );
	}

	public function test_known_vector() {
		// Fixed vector shared with the Apps Script test (tests-js/code.test.js).
		$this->assertSame( hash_hmac( 'sha256', '1700000000.nonce1234.[]', 'secret' ), Takeos_Signer::sign( 'secret', 1700000000, 'nonce1234', '[]' ) );
	}

	public function test_verify_accepts_the_right_signature_and_upper_case() {
		$json = Takeos_Signer::events_json( $this->events() );
		$sig  = Takeos_Signer::sign( self::SECRET, self::NOW, 'n0nce0001', $json );
		$this->assertTrue( Takeos_Signer::verify( self::SECRET, self::NOW, 'n0nce0001', $json, $sig ) );
		$this->assertTrue( Takeos_Signer::verify( self::SECRET, self::NOW, 'n0nce0001', $json, strtoupper( $sig ) ) );
	}

	public function test_verify_rejects_a_changed_event() {
		$json = Takeos_Signer::events_json( $this->events() );
		$sig  = Takeos_Signer::sign( self::SECRET, self::NOW, 'n0nce0001', $json );
		$this->assertFalse( Takeos_Signer::verify( self::SECRET, self::NOW, 'n0nce0001', str_replace( '101', '102', $json ), $sig ) );
	}

	public function test_verify_rejects_another_ts_nonce_or_secret() {
		$json = Takeos_Signer::events_json( $this->events() );
		$sig  = Takeos_Signer::sign( self::SECRET, self::NOW, 'n0nce0001', $json );
		$this->assertFalse( Takeos_Signer::verify( self::SECRET, self::NOW + 1, 'n0nce0001', $json, $sig ) );
		$this->assertFalse( Takeos_Signer::verify( self::SECRET, self::NOW, 'n0nce0002', $json, $sig ) );
		$this->assertFalse( Takeos_Signer::verify( 'other-secret', self::NOW, 'n0nce0001', $json, $sig ) );
		$this->assertFalse( Takeos_Signer::verify( self::SECRET, self::NOW, 'n0nce0001', $json, '' ) );
	}

	public function test_body_has_every_field_and_a_valid_signature() {
		$body = json_decode( Takeos_Signer::body( $this->events(), self::SECRET, self::NOW, 'abcdef123456' ), true );
		$this->assertSame( array( 'v', 'site', 'ts', 'nonce', 'events', 'sig' ), array_keys( $body ) );
		$this->assertSame( 1, $body['v'] );
		$this->assertSame( 'https://shop.test/', $body['site'] );
		$this->assertSame( self::NOW, $body['ts'] );
		$this->assertSame( 'abcdef123456', $body['nonce'] );
		$this->assertTrue( Takeos_Signer::verify( self::SECRET, $body['ts'], $body['nonce'], Takeos_Signer::events_json( $body['events'] ), $body['sig'] ) );
	}

	public function test_body_defaults_to_now_and_a_random_alphanumeric_nonce() {
		$a = json_decode( Takeos_Signer::body( array(), self::SECRET ), true );
		$b = json_decode( Takeos_Signer::body( array(), self::SECRET ), true );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{24}$/', $a['nonce'] );
		$this->assertNotSame( $a['nonce'], $b['nonce'] );
		$this->assertNotSame( $a['sig'], $b['sig'] );
		$this->assertLessThanOrEqual( 2, abs( time() - $a['ts'] ) );
	}

	public function test_events_json_is_what_javascript_json_stringify_prints() {
		$events = array( array( 'type' => 'upsert', 'id' => '7', 'row' => array( 'a/b', 'سلام', "l1\nl2", 'q"x', "\u{2028}", 'tab	x', '€ 😀' ) ) );
		$json   = Takeos_Signer::events_json( $events );
		$this->assertStringContainsString( 'a/b', $json, 'slashes not escaped' );
		$this->assertStringContainsString( 'سلام', $json, 'unicode not escaped' );
		$this->assertStringContainsString( "\u{2028}", $json, 'line separator not escaped (JSON.stringify keeps it)' );
		$this->assertStringContainsString( '\\n', $json );
		$this->assertStringContainsString( '\\t', $json );
		$this->assertStringContainsString( '\\"', $json );
		$this->assertStringContainsString( '😀', $json );
	}

	public function test_canonical_turns_floats_bools_and_null_into_strings() {
		$this->assertSame( array( '1.5', '1', '0', '', 3, 'x' ), Takeos_Signer::canonical( array( 1.5, true, false, null, 3, 'x' ) ) );
	}

	public function test_canonical_keeps_nested_keys_in_order() {
		$in = array( 'type' => 'upsert', 'id' => '1', 'row' => array( 2.0, 'b' ) );
		$this->assertSame( array( 'type' => 'upsert', 'id' => '1', 'row' => array( '2', 'b' ) ), Takeos_Signer::canonical( $in ) );
	}

	public function test_body_signature_covers_the_canonical_events() {
		$body = json_decode( Takeos_Signer::body( array( array( 'type' => 'upsert', 'id' => '1', 'row' => array( 9.5 ) ) ), self::SECRET, self::NOW, 'abcdef123456' ), true );
		$this->assertSame( '9.5', $body['events'][0]['row'][0] );
		$this->assertTrue( Takeos_Signer::verify( self::SECRET, self::NOW, 'abcdef123456', Takeos_Signer::events_json( $body['events'] ), $body['sig'] ) );
	}

	public function test_empty_events_sign_the_empty_list() {
		$this->assertSame( '[]', Takeos_Signer::events_json( array() ) );
	}
}
