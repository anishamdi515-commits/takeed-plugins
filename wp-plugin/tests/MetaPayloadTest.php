<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Meta_Payload as P;

/** Normalisation and hashing, against the examples Meta publishes (Conversions API → Customer Information Parameters). */
final class MetaPayloadTest extends \PHPUnit\Framework\TestCase {

	/** @return array<string, array{string, string}> normalised input => Meta's expected SHA-256 */
	public function meta_vectors() {
		return array(
			'email'          => array( 'john_smith@gmail.com', '62a14e44f765419d10fea99367361a727c12365e2520f32218d505ed9aa0f62f' ),
			'us phone'       => array( '16505551212', 'e323ec626319ca94ee8bff2e4c87cf613be6ea19919ed1364124e16807ab3176' ),
			'first name'     => array( 'mary', '6915771be1c5aa0c886870b6951b03d7eafc121fea0e80a5ea83beb7c449f4ec' ),
			'korean name'    => array( '정', '8fa8cd9c440be61d0151429310034083132b35975c4bea67fdd74158eb51db14' ),
			'accented name'  => array( 'valéry', '08e1996b5dd49e62a4b4c010d44e4345592a863bb9f8e3976219bac29417149c' ),
			'country'        => array( 'us', '79adb2a2fce5c6ba215fe5f27f532d4e7edbac4b6a5e09e1ef3a08084a904621' ),
		);
	}

	/** @dataProvider meta_vectors */
	public function test_hash_matches_meta_published_vectors( $normalized, $expected ) {
		$this->assertSame( $expected, P::hash( $normalized ) );
	}

	public function test_normalisers_produce_the_published_inputs() {
		$this->assertSame( 'john_smith@gmail.com', P::normalize_email( '  John_Smith@gmail.com ' ) );
		$this->assertSame( '16505551212', P::normalize_phone( '+1 (650) 555-1212' ) );
		$this->assertSame( 'mary', P::normalize_name( 'Mary' ) );
		$this->assertSame( '정', P::normalize_name( '정' ) );
		$this->assertSame( 'valéry', P::normalize_name( 'Valéry' ) );
		$this->assertSame( 'us', P::normalize_country( 'US' ) );
		$this->assertSame( 'newyork', P::normalize_city( 'New York' ) );
	}

	public function test_hash_is_lowercase_hex_and_empty_stays_empty() {
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', P::hash( 'x' ) );
		$this->assertSame( '', P::hash( '' ) );
	}

	public function test_email_rules() {
		$this->assertSame( 'a@b.co', P::normalize_email( "\tA@B.CO\n" ) );
		$this->assertSame( '', P::normalize_email( 'not an email' ) );
		$this->assertSame( '', P::normalize_email( '' ) );
	}

	/** The plugin's own Arab / international logic runs BEFORE hashing, so every way of writing a number hashes the same. */
	public function test_phone_is_normalised_to_international_digits_before_hashing() {
		$expected = P::hash( '21620123456' );
		foreach ( array( '20 123 456', '020 123 456', '+216 20 123 456', '00216 20 123 456', '٢٠ ١٢٣ ٤٥٦', '(216) 20-123-456' ) as $typed ) {
			$ud = P::user_data( array( 'phone' => $typed, 'calling_code' => '216' ) );
			$this->assertSame( array( $expected ), $ud['ph'], $typed );
		}
		$this->assertSame( array( P::hash( '212612345678' ) ), P::user_data( array( 'phone' => '0612345678', 'calling_code' => '212' ) )['ph'] );
		$this->assertSame( array( P::hash( '212612345678' ) ), P::user_data( array( 'phone' => '٠٦١٢٣٤٥٦٧٨', 'calling_code' => '212' ) )['ph'] );
	}

	public function test_an_implausible_phone_is_not_sent_at_all() {
		$this->assertArrayNotHasKey( 'ph', P::user_data( array( 'phone' => '123', 'calling_code' => '216' ) ) );
		$this->assertArrayNotHasKey( 'ph', P::user_data( array( 'phone' => 'call me', 'calling_code' => '216' ) ) );
	}

	public function test_names_and_city_rules() {
		$this->assertSame( 'jeanpierre', P::normalize_name( 'Jean-Pierre' ) );
		$this->assertSame( 'obrien', P::normalize_name( "O'Brien" ) );
		$this->assertSame( 'ben ali', P::normalize_name( '  Ben   Ali ' ) );
		$this->assertSame( 'أميرة', P::normalize_name( 'أميرة' ) );
		$this->assertSame( 'sidibousaid', P::normalize_city( 'Sidi Bou Said' ) );
		$this->assertSame( 'تونس', P::normalize_city( 'تونس' ) );
		$this->assertSame( '', P::normalize_name( '...' ) );
	}

	public function test_country_must_be_a_two_letter_code() {
		$this->assertSame( 'tn', P::normalize_country( 'TN' ) );
		$this->assertSame( '', P::normalize_country( 'Tunisia' ) );
		$this->assertSame( '', P::normalize_country( '' ) );
		$this->assertSame( '', P::normalize_country( 'T1' ) );
	}

	public function test_user_data_hashes_personal_fields_and_leaves_browser_fields_plain() {
		$ud = P::user_data(
			array(
				'email'        => 'Amira.BenAli@Example.com',
				'phone'        => '20 123 456',
				'calling_code' => '216',
				'first_name'   => 'Amira',
				'last_name'    => 'Ben Ali',
				'city'         => 'Tunis',
				'country'      => 'TN',
				'fbp'          => 'fb.1.1700000000000.1098115397',
				'fbc'          => 'fb.1.1700000000001.AbCdEf',
				'ip'           => '203.0.113.9',
				'ua'           => 'Mozilla/5.0 (Test)',
			)
		);
		$this->assertSame( array( P::hash( 'amira.benali@example.com' ) ), $ud['em'] );
		$this->assertSame( array( P::hash( '21620123456' ) ), $ud['ph'] );
		$this->assertSame( array( P::hash( 'amira' ) ), $ud['fn'] );
		$this->assertSame( array( P::hash( 'ben ali' ) ), $ud['ln'] );
		$this->assertSame( array( P::hash( 'tunis' ) ), $ud['ct'] );
		$this->assertSame( array( P::hash( 'tn' ) ), $ud['country'] );
		$this->assertSame( '203.0.113.9', $ud['client_ip_address'] );
		$this->assertSame( 'Mozilla/5.0 (Test)', $ud['client_user_agent'] );
		$this->assertSame( 'fb.1.1700000000001.AbCdEf', $ud['fbc'] );
		$this->assertSame( 'fb.1.1700000000000.1098115397', $ud['fbp'] );
		$json = json_encode( $ud );
		foreach ( array( 'amira', 'Amira', 'Ben', 'Tunis', 'example.com', '20 123 456', '21620123456' ) as $raw ) {
			$this->assertStringNotContainsString( $raw, $json, "raw value $raw must not appear" );
		}
	}

	public function test_fields_the_buyer_did_not_give_are_never_sent() {
		$ud = P::user_data( array( 'phone' => '20 123 456', 'calling_code' => '216', 'first_name' => 'Amira' ) );
		$this->assertSame( array( 'ph', 'fn' ), array_keys( $ud ) );
		$this->assertSame( array(), P::user_data( array() ) );
	}

	public function test_event_shape() {
		$e = P::event( 'Lead', 1700000000, 'eid-1', array( 'em' => array( 'x' ) ), 'https://shop.test/checkout/' );
		$this->assertSame(
			array( 'event_name', 'event_time', 'event_id', 'event_source_url', 'action_source', 'user_data' ),
			array_keys( $e )
		);
		$this->assertSame( 'website', $e['action_source'] );
		$p = P::event( 'Purchase', 1700000000, 'eid-2', array( 'em' => array( 'x' ) ), 'https://shop.test/checkout/', array( 'value' => 59.9, 'currency' => 'TND' ) );
		$this->assertSame( array( 'value' => 59.9, 'currency' => 'TND' ), $p['custom_data'] );
	}
}
