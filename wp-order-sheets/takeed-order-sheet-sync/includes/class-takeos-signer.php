<?php
/**
 * Signed request body.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the JSON body sent to the merchant's Apps Script and signs it.
 *
 * Apps Script cannot read request headers, so the signature travels in the body:
 * sig = HMAC-SHA256( secret, ts + "." + nonce + "." + JSON(events) ), hexadecimal.
 * JSON(events) is the exact text the script gets from JSON.stringify( body.events ): only strings and integers,
 * no escaped slashes, no escaped Unicode, the same key order.
 */
final class Takeos_Signer {

	const VERSION = 1;

	/**
	 * JSON flags that give the same text as JavaScript's JSON.stringify for strings and integers.
	 */
	const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

	/**
	 * Canonical JSON text of the events.
	 *
	 * @param array $events Events.
	 * @return string
	 */
	public static function events_json( array $events ) {
		return (string) wp_json_encode( self::canonical( $events ), self::JSON_FLAGS );
	}

	/**
	 * Signature.
	 *
	 * @param string $secret      Shared secret.
	 * @param int    $ts          Unix time.
	 * @param string $nonce       Random value, once per request.
	 * @param string $events_json Canonical JSON of the events.
	 * @return string
	 */
	public static function sign( $secret, $ts, $nonce, $events_json ) {
		return hash_hmac( 'sha256', (int) $ts . '.' . $nonce . '.' . $events_json, (string) $secret );
	}

	/**
	 * Whether a signature is right (constant time).
	 *
	 * @param string $secret      Shared secret.
	 * @param int    $ts          Unix time.
	 * @param string $nonce       Nonce.
	 * @param string $events_json Canonical JSON of the events.
	 * @param string $sig         Signature to check.
	 * @return bool
	 */
	public static function verify( $secret, $ts, $nonce, $events_json, $sig ) {
		return hash_equals( self::sign( $secret, $ts, $nonce, $events_json ), strtolower( (string) $sig ) );
	}

	/**
	 * The request body.
	 *
	 * @param array       $events Events.
	 * @param string      $secret Shared secret.
	 * @param int|null    $ts     Unix time (now by default).
	 * @param string|null $nonce  Nonce (random by default).
	 * @return string JSON.
	 */
	public static function body( array $events, $secret, $ts = null, $nonce = null ) {
		$ts     = null === $ts ? time() : (int) $ts;
		$nonce  = null === $nonce ? bin2hex( random_bytes( 12 ) ) : (string) $nonce;
		$events = self::canonical( $events );
		$json   = self::events_json( $events );
		return (string) wp_json_encode(
			array(
				'v'      => self::VERSION,
				'site'   => home_url( '/' ),
				'ts'     => $ts,
				'nonce'  => $nonce,
				'events' => $events,
				'sig'    => self::sign( $secret, $ts, $nonce, $json ),
			),
			self::JSON_FLAGS
		);
	}

	/**
	 * Only strings, integers, lists and objects with string keys: what both PHP and JavaScript print the same way.
	 * Floats and booleans become strings, null becomes "".
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function canonical( $value ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$out[ $k ] = self::canonical( $v );
			}
			return $out;
		}
		if ( is_int( $value ) || is_string( $value ) ) {
			return $value;
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( null === $value ) {
			return '';
		}
		return (string) $value;
	}
}
