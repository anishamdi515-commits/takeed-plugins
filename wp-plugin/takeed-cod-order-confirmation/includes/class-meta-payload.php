<?php
/**
 * Builds the Conversions API event: normalises and hashes the buyer's data the way Meta documents it.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

use CodConfirm\Core\Phone;

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions (no WordPress state), so the hashing vectors can be tested alone.
 *
 * Meta's rules (developers.facebook.com → Conversions API → Customer Information Parameters): email trimmed and
 * lower-cased; phone digits only with the country code and no leading zeros; names lower-case without punctuation (UTF-8
 * allowed); city lower-case without punctuation and spaces; country the lower-case 2-letter ISO code; everything
 * hashed with SHA-256 (lower-case hex). fbp, fbc, IP address and user agent are sent as they are, never hashed.
 */
final class Meta_Payload {

	/**
	 * SHA-256 of an already normalised value (lower-case hex), '' for an empty value.
	 *
	 * @param string $normalized Normalised value.
	 * @return string
	 */
	public static function hash( $normalized ) {
		return '' === (string) $normalized ? '' : hash( 'sha256', (string) $normalized );
	}

	/**
	 * Lower-case (UTF-8 aware when mbstring is there).
	 *
	 * @param string $value Text.
	 * @return string
	 */
	private static function lower( $value ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * E-mail: trimmed, lower-case. '' when it is not an e-mail address.
	 *
	 * @param string $email E-mail as typed.
	 * @return string
	 */
	public static function normalize_email( $email ) {
		$email = self::lower( trim( (string) $email ) );
		return ( '' !== $email && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ) ? $email : '';
	}

	/**
	 * Phone: the plugin's own Arab / international logic (Arabic-Indic digits, 00 prefix, trunk 0, country code of the
	 * billing country), then digits only with the country code, which is E.164 without the "+" Meta wants.
	 *
	 * @param string $raw          Phone as typed.
	 * @param string $calling_code Calling code of the billing country, digits ('' when unknown).
	 * @return string Digits, '' when not a plausible number.
	 */
	public static function normalize_phone( $raw, $calling_code = '' ) {
		return Phone::normalize( $raw, $calling_code );
	}

	/**
	 * First or last name: lower-case, punctuation and symbols removed, spaces folded. Arabic and accented letters stay.
	 *
	 * @param string $name Name as typed.
	 * @return string
	 */
	public static function normalize_name( $name ) {
		$name = preg_replace( '/[^\p{L}\p{M}\p{N}\s]/u', '', self::lower( trim( (string) $name ) ) );
		$name = is_string( $name ) ? preg_replace( '/\s+/u', ' ', $name ) : '';
		return is_string( $name ) ? trim( $name ) : '';
	}

	/**
	 * City: like a name, and without any space.
	 *
	 * @param string $city City as typed.
	 * @return string
	 */
	public static function normalize_city( $city ) {
		$city = preg_replace( '/\s+/u', '', self::normalize_name( $city ) );
		return is_string( $city ) ? $city : '';
	}

	/**
	 * Country: the lower-case 2-letter ISO 3166-1 code, '' otherwise.
	 *
	 * @param string $country Country code from WooCommerce (upper-case).
	 * @return string
	 */
	public static function normalize_country( $country ) {
		$country = strtolower( trim( (string) $country ) );
		return 1 === preg_match( '/^[a-z]{2}$/', $country ) ? $country : '';
	}

	/**
	 * Hashed user_data of one event. Only what the buyer gave is sent: empty fields are left out.
	 *
	 * @param array $in {
	 *     Plain values. Every key is optional.
	 *
	 *     @type string $email, $phone, $first_name, $last_name, $city, $country  Buyer data as typed.
	 *     @type string $calling_code  Calling code for the phone.
	 *     @type string $fbp, $fbc, $ip, $ua  Browser data, sent unhashed.
	 * }
	 * @return array user_data object ('' fields removed).
	 */
	public static function user_data( array $in ) {
		$in   = $in + array(
			'email'        => '',
			'phone'        => '',
			'first_name'   => '',
			'last_name'    => '',
			'city'         => '',
			'country'      => '',
			'calling_code' => '',
			'fbp'          => '',
			'fbc'          => '',
			'ip'           => '',
			'ua'           => '',
		);
		$hash = array(
			'em'      => self::normalize_email( $in['email'] ),
			'ph'      => self::normalize_phone( $in['phone'], $in['calling_code'] ),
			'fn'      => self::normalize_name( $in['first_name'] ),
			'ln'      => self::normalize_name( $in['last_name'] ),
			'ct'      => self::normalize_city( $in['city'] ),
			'country' => self::normalize_country( $in['country'] ),
		);
		$out  = array();
		foreach ( $hash as $key => $value ) {
			if ( '' !== $value ) {
				$out[ $key ] = array( self::hash( $value ) );
			}
		}
		$plain = array(
			'client_ip_address' => (string) $in['ip'],
			'client_user_agent' => (string) $in['ua'],
			'fbc'               => (string) $in['fbc'],
			'fbp'               => (string) $in['fbp'],
		);
		foreach ( $plain as $key => $value ) {
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * One server event, in the shape of POST /{dataset}/events → data[].
	 *
	 * @param string     $name        Event name (Lead, Purchase).
	 * @param int        $time        Unix time the event happened.
	 * @param string     $event_id    ID shared with the browser event for deduplication.
	 * @param array      $user_data   See user_data().
	 * @param string     $source_url  Page the event belongs to.
	 * @param array|null $custom_data value / currency, or null.
	 * @return array
	 */
	public static function event( $name, $time, $event_id, array $user_data, $source_url, $custom_data = null ) {
		$event = array(
			'event_name'       => (string) $name,
			'event_time'       => (int) $time,
			'event_id'         => (string) $event_id,
			'event_source_url' => (string) $source_url,
			'action_source'    => 'website',
			'user_data'        => $user_data,
		);
		if ( is_array( $custom_data ) && $custom_data ) {
			$event['custom_data'] = $custom_data;
		}
		return $event;
	}
}
