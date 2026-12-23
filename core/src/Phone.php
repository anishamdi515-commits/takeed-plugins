<?php
/**
 * Phone numbers in the form the WhatsApp Cloud API uses: digits only, country code first, no "+".
 *
 * @package CodConfirm\Core
 */

namespace CodConfirm\Core;

/**
 * Phone number helpers.
 */
final class Phone {

	/**
	 * Normalize a billing phone to international digits.
	 *
	 *   "+216 20 123 456"  -> "21620123456"
	 *   "0021620123456"    -> "21620123456"
	 *   "020 123 456" (216) -> "21620123456"   (national number with trunk 0)
	 *   "20123456"   (216) -> "21620123456"   (national number without trunk 0)
	 *   "٠٦١٢٣٤٥٦٧٨" (212) -> "212612345678"
	 *
	 * @param string $raw          Phone as typed by the buyer.
	 * @param string $calling_code Country calling code of the billing country, digits only (e.g. "216"). May be empty.
	 * @return string Digits, or '' when the result is not a plausible number (fewer than 8 or more than 15 digits).
	 */
	public static function normalize( $raw, $calling_code = '' ) {
		$raw  = strtr( (string) $raw, ReplyParser::DIGITS );
		$plus = 0 === strpos( ltrim( $raw ), '+' );
		$d    = preg_replace( '/\D+/', '', $raw );
		$cc   = preg_replace( '/\D+/', '', (string) $calling_code );

		if ( ! $plus ) {
			if ( 0 === strpos( $d, '00' ) ) {
				$d = substr( $d, 2 );
			} elseif ( '' !== $cc && 0 === strpos( $d, '0' ) ) {
				$d = $cc . substr( $d, 1 );
			} elseif ( '' !== $cc && ( 0 !== strpos( $d, $cc ) || strlen( $d ) <= 9 ) ) {
				$d = $cc . $d;
			}
		}

		$len = strlen( $d );
		return ( $len >= 8 && $len <= 15 ) ? $d : '';
	}
}
