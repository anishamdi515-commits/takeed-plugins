<?php
/**
 * Settings.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and sanitises the single settings option.
 */
final class TAKELC_Settings {

	const OPTION = 'takelc_settings';

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'post_types' => array( 'post', 'page' ),
			'skip'       => '',
			'frequency'  => 7,
			'email'      => 1,
		);
	}

	/**
	 * All settings with defaults filled in.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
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
	 * Public post types the admin may choose from (attachments are not scanned).
	 *
	 * @return string[] Post type names.
	 */
	public static function available_post_types() {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		return array_values( $types );
	}

	/**
	 * Post types that are scanned now.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$chosen = array_intersect( (array) self::get( 'post_types' ), self::available_post_types() );
		return array_values( $chosen );
	}

	/**
	 * Sanitises the posted settings.
	 *
	 * @param mixed $input Raw value.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();

		$types = array();
		foreach ( isset( $input['post_types'] ) ? (array) $input['post_types'] : array() as $type ) {
			$type = sanitize_key( $type );
			if ( in_array( $type, self::available_post_types(), true ) ) {
				$types[] = $type;
			}
		}
		$out['post_types'] = $types ? array_values( array_unique( $types ) ) : $out['post_types'];

		$lines = array();
		foreach ( preg_split( '/\r\n|\r|\n/', isset( $input['skip'] ) ? (string) wp_unslash( $input['skip'] ) : '' ) as $line ) {
			$line = trim( sanitize_text_field( $line ) );
			if ( '' !== $line ) {
				$lines[] = substr( $line, 0, 200 );
			}
		}
		$out['skip'] = implode( "\n", array_slice( $lines, 0, 200 ) );

		$out['frequency'] = isset( $input['frequency'] ) ? max( 1, min( 90, absint( $input['frequency'] ) ) ) : 7;
		$out['email']     = ! empty( $input['email'] ) ? 1 : 0;
		return $out;
	}
}
