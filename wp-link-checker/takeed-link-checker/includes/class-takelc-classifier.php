<?php
/**
 * Turns an HTTP answer into a verdict class.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure classification table. A single check answers one of:
 *   ok       the page answers (2xx), also after redirects when "redirects" is 0
 *   redirect the page answers after one or more redirects
 *   blocked  the site refuses robots or asks for a captcha: check by hand, never "broken"
 *   fail     the page is gone or unreachable: counts as one failed check (see TAKELC_Verdict)
 */
final class TAKELC_Classifier {

	const OK       = 'ok';
	const REDIRECT = 'redirect';
	const BLOCKED  = 'blocked';
	const FAIL     = 'fail';

	/**
	 * Status codes that mean "the site does not want a robot here" (not "the page is gone").
	 */
	const BLOCKED_CODES = array( 401, 403, 405, 406, 407, 429, 451, 503, 999 );

	/**
	 * Text found in the first bytes of bot-protection pages (Cloudflare, Amazon, Akamai, generic captchas).
	 */
	const BOT_MARKERS = array(
		'just a moment...',
		'attention required! | cloudflare',
		'cf-chl-',
		'checking your browser before accessing',
		'enable javascript and cookies to continue',
		'type the characters you see in this image',
		'api-services-support@amazon.com',
		'to discuss automated access to amazon data',
		'robot check',
		'sorry, we just need to make sure you\'re not a robot',
		'access denied</title>',
		'px-captcha',
		'captcha-delivery.com',
		'_incapsula_resource',
		'please verify you are a human',
	);

	/**
	 * Classifies one answer.
	 *
	 * @param array $r Keys: code (int, 0 when there was no answer), error (string), headers (lowercase name => value),
	 *                 body (first bytes, may be empty), url (the checked URL), redirects (int).
	 * @return array array( class, reason ).
	 */
	public static function classify( array $r ) {
		$code      = isset( $r['code'] ) ? (int) $r['code'] : 0;
		$error     = isset( $r['error'] ) ? strtolower( (string) $r['error'] ) : '';
		$headers   = isset( $r['headers'] ) && is_array( $r['headers'] ) ? $r['headers'] : array();
		$body      = isset( $r['body'] ) ? strtolower( (string) $r['body'] ) : '';
		$url       = isset( $r['url'] ) ? (string) $r['url'] : '';
		$redirects = isset( $r['redirects'] ) ? (int) $r['redirects'] : 0;

		if ( 0 === $code ) {
			return array( self::FAIL, self::error_reason( $error ) );
		}

		// Bot protection wins over the status code: a challenge page is never a broken link.
		if ( self::is_bot_page( $code, $headers, $body ) ) {
			return array( self::BLOCKED, 'bot-protection' );
		}
		if ( TAKELC_Url::is_amazon( $url ) && ( $code >= 500 || 503 === $code ) ) {
			return array( self::BLOCKED, 'amazon' );
		}

		if ( $code >= 200 && $code < 300 ) {
			return array( $redirects > 0 ? self::REDIRECT : self::OK, $redirects > 0 ? 'redirect' : 'ok' );
		}
		if ( 304 === $code ) {
			return array( self::OK, 'not-modified' );
		}
		if ( in_array( $code, self::BLOCKED_CODES, true ) ) {
			return array( self::BLOCKED, 'http-' . $code );
		}
		if ( $code >= 300 && $code < 400 ) {
			return array( self::FAIL, 'redirect-without-target' );
		}
		return array( self::FAIL, 'http-' . $code );
	}

	/**
	 * Whether the answer is a bot-protection challenge.
	 *
	 * @param int    $code    Status code.
	 * @param array  $headers Lowercase headers.
	 * @param string $body    Lowercase first bytes of the body.
	 * @return bool
	 */
	public static function is_bot_page( $code, array $headers, $body ) {
		if ( isset( $headers['cf-mitigated'] ) && false !== stripos( (string) $headers['cf-mitigated'], 'challenge' ) ) {
			return true;
		}
		if ( '' === $body ) {
			return false;
		}
		foreach ( self::BOT_MARKERS as $marker ) {
			if ( false !== strpos( $body, $marker ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Short reason for a transport error.
	 *
	 * @param string $error Lowercase error text.
	 * @return string
	 */
	public static function error_reason( $error ) {
		$curl = preg_match( '/curl error (\d+)/', $error, $m ) ? (int) $m[1] : 0;
		if ( false !== strpos( $error, 'too many redirects' ) ) {
			return 'redirect-loop';
		}
		if ( 28 === $curl || false !== strpos( $error, 'timed out' ) || false !== strpos( $error, 'timeout' ) ) {
			return 'timeout';
		}
		if ( 6 === $curl || false !== strpos( $error, 'resolve host' ) || false !== strpos( $error, 'name or service not known' ) || false !== strpos( $error, 'getaddrinfo' ) ) {
			return 'dns';
		}
		if ( in_array( $curl, array( 35, 51, 58, 59, 60, 77, 83 ), true ) || false !== strpos( $error, 'ssl' ) || false !== strpos( $error, 'certificate' ) ) {
			return 'ssl';
		}
		if ( 7 === $curl || false !== strpos( $error, 'refused' ) ) {
			return 'refused';
		}
		return 'error';
	}
}
