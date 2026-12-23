<?php
/**
 * Phone number normalisation.
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns any way of typing a phone number into one canonical string: the international
 * number in digits only, without "+" (for example 21620123456).
 */
final class TAKRG_Phone {

	/**
	 * Supported countries: calling code and the accepted lengths of the national number
	 * (without the leading trunk zero).
	 */
	const COUNTRIES = array(
		'TN' => array(
			'cc'  => '216',
			'len' => array( 8 ),
		),
		'MA' => array(
			'cc'  => '212',
			'len' => array( 9 ),
		),
		'DZ' => array(
			'cc'  => '213',
			'len' => array( 9 ),
		),
		'EG' => array(
			'cc'  => '20',
			'len' => array( 9, 10 ),
		),
		'SA' => array(
			'cc'  => '966',
			'len' => array( 9 ),
		),
		'AE' => array(
			'cc'  => '971',
			'len' => array( 8, 9 ),
		),
		'KW' => array(
			'cc'  => '965',
			'len' => array( 8 ),
		),
		'QA' => array(
			'cc'  => '974',
			'len' => array( 8 ),
		),
		'OM' => array(
			'cc'  => '968',
			'len' => array( 8 ),
		),
		'BH' => array(
			'cc'  => '973',
			'len' => array( 8 ),
		),
	);

	/**
	 * Normalises a phone number.
	 *
	 * @param string $raw     The number as typed (Arabic-Indic digits, spaces, dashes, +, 00 are fine).
	 * @param string $country ISO country used for numbers without a country code.
	 * @return string Digits only, with country code, or '' when it is not a usable number.
	 */
	public static function normalize( $raw, $country = 'TN' ) {
		$s = strtr(
			trim( (string) $raw ),
			array(
				'٠' => '0',
				'١' => '1',
				'٢' => '2',
				'٣' => '3',
				'٤' => '4',
				'٥' => '5',
				'٦' => '6',
				'٧' => '7',
				'٨' => '8',
				'٩' => '9',
				'۰' => '0',
				'۱' => '1',
				'۲' => '2',
				'۳' => '3',
				'۴' => '4',
				'۵' => '5',
				'۶' => '6',
				'۷' => '7',
				'۸' => '8',
				'۹' => '9',
			)
		);
		$s = preg_replace( '/[^\d+]/', '', $s );
		if ( '' === $s ) {
			return '';
		}
		$digits = preg_replace( '/\D/', '', $s );
		$intl   = ( 0 === strpos( $s, '+' ) );
		if ( ! $intl && 0 === strpos( $digits, '00' ) ) {
			$intl   = true;
			$digits = substr( $digits, 2 );
		}

		if ( $intl ) {
			$digits = self::drop_trunk_zero_after_code( $digits );
			return self::valid_length( $digits ) ? $digits : '';
		}

		$country = isset( self::COUNTRIES[ $country ] ) ? $country : 'TN';
		$def     = self::COUNTRIES[ $country ];

		// National number, with or without the trunk zero.
		$national = ( 0 === strpos( $digits, '0' ) ) ? substr( $digits, 1 ) : $digits;
		if ( in_array( strlen( $national ), $def['len'], true ) ) {
			return $def['cc'] . $national;
		}

		// Country code typed without "+".
		$full = self::drop_trunk_zero_after_code( $digits );
		if ( self::match_country( $full ) && self::valid_length( $full ) ) {
			return $full;
		}

		// Unknown shape: keep it, prefixed by the default country, so that the same input always gives the same key.
		return ( strlen( $national ) >= 6 && strlen( $national ) <= 12 ) ? $def['cc'] . $national : '';
	}

	/**
	 * The supported country whose calling code starts the number, when its national length fits.
	 *
	 * @param string $digits International digits.
	 * @return string|null ISO code or null.
	 */
	public static function match_country( $digits ) {
		$best = null;
		foreach ( self::COUNTRIES as $iso => $def ) {
			if ( 0 === strpos( $digits, $def['cc'] ) && in_array( strlen( $digits ) - strlen( $def['cc'] ), $def['len'], true ) ) {
				if ( null === $best || strlen( $def['cc'] ) > strlen( self::COUNTRIES[ $best ]['cc'] ) ) {
					$best = $iso;
				}
			}
		}
		return $best;
	}

	/**
	 * "+2160 20 123 456" typed by mistake: removes the zero after a known calling code.
	 *
	 * @param string $digits International digits.
	 * @return string
	 */
	private static function drop_trunk_zero_after_code( $digits ) {
		foreach ( self::COUNTRIES as $def ) {
			$cc = $def['cc'];
			if ( 0 === strpos( $digits, $cc . '0' ) && in_array( strlen( $digits ) - strlen( $cc ) - 1, $def['len'], true ) ) {
				return $cc . substr( $digits, strlen( $cc ) + 1 );
			}
		}
		return $digits;
	}

	/**
	 * E.164 allows 15 digits at most.
	 *
	 * @param string $digits International digits.
	 * @return bool
	 */
	private static function valid_length( $digits ) {
		return strlen( $digits ) >= 8 && strlen( $digits ) <= 15;
	}

	/**
	 * Lowercased, validated e-mail, or ''.
	 *
	 * @param string $raw E-mail as typed.
	 * @return string
	 */
	public static function normalize_email( $raw ) {
		$email = strtolower( trim( (string) $raw ) );
		return ( '' !== $email && is_email( $email ) ) ? $email : '';
	}
}
