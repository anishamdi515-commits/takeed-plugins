<?php
/**
 * Signed, expiring links for Quick Confirm.
 *
 * A token is base64url("<order id>.<c|x>.<expiry>") + "." + base64url(first 16 bytes of an HMAC-SHA256). The payload
 * holds no personal data: an order number, one letter and a time. The key is derived from the site's own `auth` salt
 * and the order key, so a token only works for that order on that site, and nobody can forge one without the salt.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Token signer and verifier (pure: no order access, no state change).
 */
final class Quick_Token {

	const CONFIRM = 'confirm';
	const CANCEL  = 'cancel';

	const OK      = 'ok';
	const INVALID = 'invalid';
	const EXPIRED = 'expired';

	/**
	 * Key for one order. Order ID 0 is the wizard preview: it is bound to the site salt only.
	 *
	 * @param string $order_key WooCommerce order key.
	 * @return string
	 */
	private static function key( $order_key ) {
		return hash_hmac( 'sha256', 'codcw-quick-confirm|' . $order_key, wp_salt( 'auth' ), true );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $raw Bytes.
	 * @return string
	 */
	private static function b64( $raw ) {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe encoding of a signed payload, not obfuscation.
	}

	/**
	 * Decode base64url.
	 *
	 * @param string $text Text.
	 * @return string|false
	 */
	private static function unb64( $text ) {
		return base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding our own signed payload.
	}

	/**
	 * Make a token.
	 *
	 * @param int    $order_id  Order ID (0 = preview).
	 * @param string $action    confirm|cancel.
	 * @param int    $expires   Unix time the link stops working.
	 * @param string $order_key WooCommerce order key ('' for the preview).
	 * @return string
	 */
	public static function sign( $order_id, $action, $expires, $order_key ) {
		$payload = (int) $order_id . '.' . ( self::CANCEL === $action ? 'x' : 'c' ) . '.' . (int) $expires;
		$mac     = substr( hash_hmac( 'sha256', $payload, self::key( $order_key ), true ), 0, 16 );
		return self::b64( $payload ) . '.' . self::b64( $mac );
	}

	/**
	 * Read the claimed order ID and action of a token WITHOUT trusting it. Only use the result to find the order whose
	 * key is needed by verify().
	 *
	 * @param string $token Token.
	 * @return array{id: int, action: string, expires: int, payload: string, mac: string}|null
	 */
	public static function parse( $token ) {
		if ( ! is_string( $token ) || strlen( $token ) > 120 || 1 !== preg_match( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token ) ) {
			return null;
		}
		list( $p, $m ) = explode( '.', $token );
		$payload       = self::unb64( $p );
		$mac           = self::unb64( $m );
		if ( false === $payload || false === $mac || 1 !== preg_match( '/^(\d{1,12})\.([cx])\.(\d{1,12})$/', $payload, $parts ) ) {
			return null;
		}
		return array(
			'id'      => (int) $parts[1],
			'action'  => 'x' === $parts[2] ? self::CANCEL : self::CONFIRM,
			'expires' => (int) $parts[3],
			'payload' => $payload,
			'mac'     => $mac,
		);
	}

	/**
	 * Check a parsed token: signature first (constant-time), then expiry.
	 *
	 * @param array  $parsed    Result of parse().
	 * @param string $order_key WooCommerce order key ('' for the preview).
	 * @param int    $now       Current time.
	 * @return string OK, INVALID or EXPIRED.
	 */
	public static function verify( $parsed, $order_key, $now ) {
		if ( ! is_array( $parsed ) ) {
			return self::INVALID;
		}
		$want = substr( hash_hmac( 'sha256', $parsed['payload'], self::key( $order_key ), true ), 0, 16 );
		if ( ! hash_equals( $want, $parsed['mac'] ) ) {
			return self::INVALID;
		}
		return (int) $now > $parsed['expires'] ? self::EXPIRED : self::OK;
	}
}
