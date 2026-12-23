<?php
/**
 * Reads what a buyer typed on WhatsApp.
 *
 * Accepts Arabic-Indic (٠-٩), Persian (۰-۹) and Western digits, Arabic and Latin letters,
 * any case, extra spaces, invisible direction marks and trailing punctuation ("1.", " ١ ", "B!").
 *
 * @package CodConfirm\Core
 */

namespace CodConfirm\Core;

/**
 * Turns a free-text reply into a menu choice (1/2/3) or a delivery slot (A/B, أ/ب).
 */
final class ReplyParser {

	const CONFIRM = 'confirm';
	const CANCEL  = 'cancel';
	const ADDRESS = 'address';
	const MORNING = 'morning';
	const EVENING = 'evening';

	const DIGITS = array(
		'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
		'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
		'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
		'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
	);

	/**
	 * Canonical form of a reply: Western digits, one alef form, no harakat/tatweel/direction marks,
	 * single spaces, no leading or trailing punctuation, lower-case Latin letters.
	 *
	 * @param string $text Raw message text.
	 * @return string
	 */
	public static function normalize( $text ) {
		$t = strtr( (string) $text, self::DIGITS );
		// Zero-width and bidi control characters, BOM, tatweel, Arabic diacritics.
		$t = preg_replace( '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\x{0640}\x{064B}-\x{0652}]/u', '', $t );
		$t = strtr( $t, array( 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا' ) );
		$t = preg_replace( '/\s+/u', ' ', $t );
		$t = preg_replace( '/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/u', '', $t );
		// ASCII-only lower-casing: never touches multi-byte Arabic letters.
		return strtr( $t, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
	}

	/**
	 * Menu reply to the confirmation template: 1 = confirm, 2 = cancel, 3 = change address.
	 *
	 * @param string $text Raw message text.
	 * @return string|null One of CONFIRM, CANCEL, ADDRESS, or null when the reply is not a menu choice.
	 */
	public static function parse_menu( $text ) {
		$map = array(
			'1' => self::CONFIRM,
			'2' => self::CANCEL,
			'3' => self::ADDRESS,
		);
		$t   = self::normalize( $text );
		return isset( $map[ $t ] ) ? $map[ $t ] : null;
	}

	/**
	 * Delivery slot reply: A / أ = morning, B / ب = evening.
	 *
	 * @param string $text Raw message text.
	 * @return string|null MORNING, EVENING, or null.
	 */
	public static function parse_slot( $text ) {
		$map = array(
			'a' => self::MORNING,
			'ا' => self::MORNING,
			'b' => self::EVENING,
			'ب' => self::EVENING,
		);
		$t   = self::normalize( $text );
		return isset( $map[ $t ] ) ? $map[ $t ] : null;
	}
}
