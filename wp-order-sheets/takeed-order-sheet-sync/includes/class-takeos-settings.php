<?php
/**
 * Settings.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin settings, stored in one option.
 */
final class Takeos_Settings {

	const OPTION = 'takeos_settings';

	/**
	 * Address of a Google Apps Script web app (personal account or Google Workspace domain).
	 */
	const ENDPOINT_PATTERN = '#^https://script\.google\.com/(?:a/macros/[A-Za-z0-9.\-]+|macros)/s/[A-Za-z0-9_\-]{10,200}/exec$#';

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'endpoint' => '',
			'secret'   => '',
			'sheet'    => 'Orders',
			'columns'  => Takeos_Columns::default_keys(),
		);
	}

	/**
	 * All settings, merged with the defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$all   = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		if ( '' === (string) $all['secret'] ) {
			$all['secret'] = self::ensure_secret();
		}
		return $all;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Saves some settings, keeping the others.
	 *
	 * @param array $values Values (already sanitized).
	 */
	public static function update( array $values ) {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		update_option( self::OPTION, array_merge( $saved, $values ), false );
	}

	/**
	 * Whether the store can send: a web app address and a secret.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== (string) self::get( 'endpoint' ) && '' !== (string) self::get( 'secret' );
	}

	/**
	 * The shared secret, created on first use.
	 *
	 * @return string
	 */
	public static function ensure_secret() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		if ( empty( $saved['secret'] ) ) {
			$saved['secret'] = self::new_secret();
			update_option( self::OPTION, $saved, false );
		}
		return (string) $saved['secret'];
	}

	/**
	 * A new random secret: 48 hexadecimal characters (192 bits).
	 *
	 * @return string
	 */
	public static function new_secret() {
		return bin2hex( random_bytes( 24 ) );
	}

	/**
	 * Validates a web app address. Returns the clean address, or '' when it is not an Apps Script /exec address.
	 *
	 * @param string $url Address as pasted.
	 * @return string
	 */
	public static function sanitize_endpoint( $url ) {
		$url = trim( (string) $url );
		// A copy from the deployment dialog sometimes ends with "/dev" or a query string.
		$url = (string) preg_replace( '#\?.*$#', '', $url );
		return preg_match( self::ENDPOINT_PATTERN, $url ) ? $url : '';
	}

	/**
	 * Sheet (tab) name: 1 to 90 characters, no characters Google Sheets refuses in a tab name.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function sanitize_sheet( $name ) {
		$name = trim( (string) preg_replace( '/[\[\]\*\?\/\\\\:]+/', ' ', sanitize_text_field( (string) $name ) ) );
		if ( '' === $name ) {
			return 'Orders';
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 90 ) : substr( $name, 0, 90 );
	}
}
