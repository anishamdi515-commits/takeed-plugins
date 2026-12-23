<?php
/**
 * Cell values: plain text, nothing stripped, never a formula.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prepares the values written to the sheet.
 *
 * The formula protection lives in the Apps Script (assets/apps-script/Code.gs.txt): it formats the target cells as
 * plain text and puts one apostrophe in front of a value that starts with "=", which Google consumes. The plugin
 * never adds an apostrophe itself, so a value is never protected twice: it sends the values unchanged.
 */
final class Takeos_Cells {

	/**
	 * A text cell. The value is kept as it is (Arabic, emoji, new lines, quotes, a leading = + - or @); only
	 * its type is fixed (always a string) and invalid UTF-8 is replaced so the JSON body can always be built.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function text( $value ) {
		if ( null === $value || false === $value ) {
			return '';
		}
		if ( true === $value ) {
			return '1';
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			$value = wp_json_encode( $value );
		}
		return self::utf8( (string) $value );
	}

	/**
	 * A whole row as text cells.
	 *
	 * @param array $row Values.
	 * @return string[]
	 */
	public static function row( array $row ) {
		return array_values( array_map( array( __CLASS__, 'text' ), $row ) );
	}

	/**
	 * Replaces invalid UTF-8 bytes (a broken import, a binary meta value) so the JSON body can always be built.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function utf8( $s ) {
		if ( '' === $s || preg_match( '//u', $s ) ) {
			return $s;
		}
		// ENT_SUBSTITUTE turns each invalid sequence into U+FFFD; decoding gives back the text unchanged otherwise.
		return htmlspecialchars_decode( htmlspecialchars( $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ), ENT_QUOTES );
	}
}
