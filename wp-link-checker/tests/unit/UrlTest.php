<?php
use PHPUnit\Framework\TestCase;

final class UrlTest extends TestCase {

	const HOME = 'https://shop.example.com';

	public static function normal() {
		return array(
			'absolute'                   => array( 'https://Example.COM/Path?x=1', 'https://example.com/Path?x=1' ),
			'fragment removed'           => array( 'https://example.com/a#section', 'https://example.com/a' ),
			'default https port'         => array( 'https://example.com:443/a', 'https://example.com/a' ),
			'default http port'          => array( 'http://example.com:80/a', 'http://example.com/a' ),
			'other port kept'            => array( 'http://example.com:8080/a', 'http://example.com:8080/a' ),
			'no path gets a slash'       => array( 'https://example.com', 'https://example.com/' ),
			'root relative'              => array( '/about', 'https://shop.example.com/about' ),
			'scheme relative'            => array( '//cdn.example.org/x.js', 'https://cdn.example.org/x.js' ),
			'relative without slash'     => array( 'contact', 'https://shop.example.com/contact' ),
			'spaces encoded'             => array( 'https://example.com/a b?c=d e', 'https://example.com/a%20b?c=d%20e' ),
			'entities decoded'           => array( 'https://example.com/?a=1&amp;b=2', 'https://example.com/?a=1&b=2' ),
			'surrounding whitespace'     => array( "  https://example.com/x \n", 'https://example.com/x' ),
			'scheme case'                => array( 'HTTPS://example.com/x', 'https://example.com/x' ),
		);
	}

	/** @dataProvider normal */
	public function test_normalising( $raw, $expected ) {
		$this->assertSame( $expected, TAKELC_Url::normalize( $raw, self::HOME ) );
	}

	public static function not_checkable() {
		return array(
			'mailto'     => array( 'mailto:a@b.com' ),
			'tel'        => array( 'tel:+21620123456' ),
			'javascript' => array( 'javascript:void(0)' ),
			'data'       => array( 'data:image/png;base64,AAAA' ),
			'anchor'     => array( '#top' ),
			'empty'      => array( '' ),
			'spaces'     => array( '   ' ),
			'ftp'        => array( 'ftp://example.com/f' ),
			'whatsapp'   => array( 'whatsapp://send?text=hi' ),
			'sms'        => array( 'sms:+1234' ),
			'too long'   => array( 'https://example.com/' . str_repeat( 'a', 2100 ) ),
		);
	}

	/** @dataProvider not_checkable */
	public function test_addresses_that_are_not_web_pages_are_skipped( $raw ) {
		$this->assertNull( TAKELC_Url::normalize( $raw, self::HOME ) );
	}

	public static function with_credentials() {
		return array(
			'user and password'       => array( 'https://user:secret@example.com/a', 'https://example.com/a' ),
			'user only'               => array( 'https://user@example.com/a', 'https://example.com/a' ),
			'with a port'             => array( 'http://admin:p%40ss@example.com:8080/x?y=1', 'http://example.com:8080/x?y=1' ),
			'upper case scheme'       => array( 'HTTPS://User:Pw@Example.COM/Path', 'https://example.com/Path' ),
			'scheme relative'         => array( '//u:p@cdn.example.org/a.js', 'https://cdn.example.org/a.js' ),
			'entity encoded'          => array( 'https://u:p&#64;x@example.com/', 'https://example.com/' ),
			'password with colon'     => array( 'https://u:p:q@example.com/', 'https://example.com/' ),
		);
	}

	/** @dataProvider with_credentials */
	public function test_credentials_are_never_kept( $raw, $expected ) {
		$url = TAKELC_Url::normalize( $raw, self::HOME );
		$this->assertSame( $expected, $url );
		$this->assertStringNotContainsString( '@', (string) $url );
		$this->assertStringNotContainsString( 'secret', (string) $url );
	}

	public function test_the_same_page_with_and_without_credentials_is_one_link() {
		$this->assertSame(
			TAKELC_Url::hash( TAKELC_Url::normalize( 'https://a:b@example.com/x', self::HOME ) ),
			TAKELC_Url::hash( TAKELC_Url::normalize( 'https://example.com/x', self::HOME ) )
		);
	}

	public function test_strip_userinfo_for_any_address() {
		$this->assertSame( 'https://example.com/a', TAKELC_Url::strip_userinfo( 'https://u:p@example.com/a' ) );
		$this->assertSame( 'https://example.com/a', TAKELC_Url::strip_userinfo( 'https://example.com/a' ) );
		$this->assertSame( 'https://example.com/a@b', TAKELC_Url::strip_userinfo( 'https://example.com/a@b' ), 'an @ in the path is not a credential' );
		$this->assertSame( 'https://example.com/?e=a@b.com', TAKELC_Url::strip_userinfo( 'https://example.com/?e=a@b.com' ) );
		$this->assertSame( '', TAKELC_Url::strip_userinfo( '' ) );
	}

	public function test_the_same_page_written_differently_has_one_hash() {
		$a = TAKELC_Url::normalize( 'https://Example.com:443/a#x', self::HOME );
		$b = TAKELC_Url::normalize( 'https://example.com/a', self::HOME );
		$this->assertSame( TAKELC_Url::hash( $a ), TAKELC_Url::hash( $b ) );
		$this->assertSame( 32, strlen( TAKELC_Url::hash( $a ) ) );
	}

	public function test_internal_or_external() {
		$this->assertTrue( TAKELC_Url::is_internal( 'https://shop.example.com/x', self::HOME ) );
		$this->assertTrue( TAKELC_Url::is_internal( 'http://www.shop.example.com/x', self::HOME ) );
		$this->assertFalse( TAKELC_Url::is_internal( 'https://example.com/x', self::HOME ) );
		$this->assertFalse( TAKELC_Url::is_internal( 'https://evil-shop.example.com.attacker.net/', self::HOME ) );
	}

	public function test_host() {
		$this->assertSame( 'example.com', TAKELC_Url::host( 'https://www.Example.com/x' ) );
		$this->assertSame( '', TAKELC_Url::host( 'not a url' ) );
	}

	public function test_exclude_patterns_with_wildcards() {
		$url = 'https://example.com/private/report.pdf';
		$this->assertTrue( TAKELC_Url::is_excluded( $url, 'https://example.com/private/*' ) );
		$this->assertTrue( TAKELC_Url::is_excluded( $url, '*.pdf' ) );
		$this->assertTrue( TAKELC_Url::is_excluded( $url, "https://other.com/*\n*/private/*" ) );
		$this->assertFalse( TAKELC_Url::is_excluded( $url, 'https://example.com/public/*' ) );
		$this->assertFalse( TAKELC_Url::is_excluded( $url, '*.docx' ) );
	}

	public function test_exclude_patterns_without_a_star_match_by_containing() {
		$this->assertTrue( TAKELC_Url::is_excluded( 'https://facebook.com/page', 'facebook.com' ) );
		$this->assertTrue( TAKELC_Url::is_excluded( 'https://www.FACEBOOK.com/page', 'facebook.com' ), 'case insensitive' );
		$this->assertFalse( TAKELC_Url::is_excluded( 'https://example.com/page', 'facebook.com' ) );
	}

	public function test_exclude_ignores_empty_lines_and_comments() {
		$this->assertFalse( TAKELC_Url::is_excluded( 'https://example.com/', "\n\n# a comment\n   \n" ) );
		$this->assertFalse( TAKELC_Url::is_excluded( 'https://example.com/', '' ) );
		$this->assertTrue( TAKELC_Url::is_excluded( 'https://example.com/x', array( '', 'example.com' ) ), 'a list works too' );
	}

	public function test_exclude_treats_regex_characters_literally() {
		$this->assertFalse( TAKELC_Url::is_excluded( 'https://exampleXcom/', 'example.com*' ), 'the dot is a dot' );
		$this->assertTrue( TAKELC_Url::is_excluded( 'https://example.com/a?b=1', '*?b=1' ) );
	}

	public function test_amazon_hosts() {
		foreach ( array( 'https://www.amazon.com/dp/1', 'https://amazon.fr/dp/1', 'https://smile.amazon.co.uk/x', 'https://amzn.to/x', 'https://a.co/x', 'https://www.amazon.com.au/x' ) as $u ) {
			$this->assertTrue( TAKELC_Url::is_amazon( $u ), $u );
		}
		foreach ( array( 'https://example.com/amazon.com', 'https://notamazon.com/', 'https://amazon.attacker.net/' ) as $u ) {
			$this->assertFalse( TAKELC_Url::is_amazon( $u ), $u );
		}
	}
}
