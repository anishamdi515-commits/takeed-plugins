<?php
/**
 * Phone numbers to E.164 for ten Arab countries.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns a phone number as the customer typed it into +<country code><number>.
 *
 * Reads Western, Arabic-Indic and Persian digits, spaces, dots, dashes, brackets, a leading +, 00 or the national
 * trunk 0. A number that is not valid for the country is returned as an empty string, and the caller keeps what the
 * customer typed: the sheet never loses the original value.
 */
final class Takeos_Phone {

	/**
	 * Country => calling code, then the valid national numbers as "first digits regex" => length(s).
	 *
	 * @var array<string, array{0: string, 1: array<string, int[]>}>
	 */
	const COUNTRIES = array(
		'TN' => array( '216', array( '[2-579]' => array( 8 ) ) ),
		'MA' => array( '212', array( '[5-8]' => array( 9 ) ) ),
		'DZ' => array(
			'213',
			array(
				'[5-7]'   => array( 9 ),
				'[2-4]|9' => array( 8 ),
			),
		),
		'EG' => array(
			'20',
			array(
				'1[0-25]' => array( 10 ),
				'[2-9]'   => array( 8, 9 ),
			),
		),
		'SA' => array( '966', array( '[15]' => array( 9 ) ) ),
		'AE' => array(
			'971',
			array(
				'5'         => array( 9 ),
				'[2-46-79]' => array( 8 ),
			),
		),
		'KW' => array( '965', array( '[24569]' => array( 8 ) ) ),
		'QA' => array( '974', array( '[3-7]' => array( 8 ) ) ),
		'BH' => array( '973', array( '[13678]' => array( 8 ) ) ),
		'OM' => array( '968', array( '[279]' => array( 8 ) ) ),
	);

	/**
	 * E.164 form, or '' when the number is not valid.
	 *
	 * @param string $raw     Number as typed.
	 * @param string $country Two-letter country of the order (billing), used when the number has no country code.
	 * @return string
	 */
	public static function to_e164( $raw, $country = '' ) {
		$digits = self::digits( (string) $raw );
		if ( '' === $digits ) {
			return '';
		}
		$international = false;
		$trimmed       = ltrim( self::ascii_digits( (string) $raw ) );
		if ( 0 === strpos( $trimmed, '+' ) ) {
			$international = true;
		} elseif ( 0 === strpos( $digits, '00' ) ) {
			$international = true;
			$digits        = substr( $digits, 2 );
		}

		if ( $international ) {
			foreach ( self::COUNTRIES as $iso => $def ) {
				if ( 0 === strpos( $digits, $def[0] ) ) {
					$national = self::strip_trunk( substr( $digits, strlen( $def[0] ) ) );
					return self::valid( $iso, $national ) ? '+' . $def[0] . $national : '';
				}
			}
			// Another country: keep it when it looks like an E.164 number (8 to 15 digits, no leading 0).
			return ( '0' !== $digits[0] && strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ) ? '+' . $digits : '';
		}

		$country = strtoupper( (string) $country );
		if ( isset( self::COUNTRIES[ $country ] ) ) {
			$code = self::COUNTRIES[ $country ][0];
			// Typed with the country code but without + or 00 (21620123456).
			if ( 0 === strpos( $digits, $code ) && self::valid( $country, self::strip_trunk( substr( $digits, strlen( $code ) ) ) ) ) {
				return '+' . $code . self::strip_trunk( substr( $digits, strlen( $code ) ) );
			}
			$national = self::strip_trunk( $digits );
			return self::valid( $country, $national ) ? '+' . $code . $national : '';
		}
		return '';
	}

	/**
	 * Countries the normalizer knows.
	 *
	 * @return string[]
	 */
	public static function countries() {
		return array_keys( self::COUNTRIES );
	}

	/**
	 * Whether a national number (no trunk 0) is valid for a country.
	 *
	 * @param string $iso      Country.
	 * @param string $national National significant number.
	 * @return bool
	 */
	private static function valid( $iso, $national ) {
		if ( '' === $national || ! isset( self::COUNTRIES[ $iso ] ) ) {
			return false;
		}
		foreach ( self::COUNTRIES[ $iso ][1] as $start => $lengths ) {
			if ( preg_match( '/^(?:' . $start . ')/', $national ) && in_array( strlen( $national ), $lengths, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Removes one national trunk 0.
	 *
	 * @param string $digits Digits.
	 * @return string
	 */
	private static function strip_trunk( $digits ) {
		return ( '' !== $digits && '0' === $digits[0] ) ? substr( $digits, 1 ) : $digits;
	}

	/**
	 * Converts Arabic-Indic and Persian digits to 0-9.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function ascii_digits( $s ) {
		$map = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$map[ html_entity_decode( '&#' . ( 0x0660 + $i ) . ';', ENT_QUOTES, 'UTF-8' ) ] = (string) $i;
			$map[ html_entity_decode( '&#' . ( 0x06F0 + $i ) . ';', ENT_QUOTES, 'UTF-8' ) ] = (string) $i;
		}
		return strtr( $s, $map );
	}

	/**
	 * Digits only.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function digits( $s ) {
		return (string) preg_replace( '/\D+/', '', self::ascii_digits( $s ) );
	}
}
