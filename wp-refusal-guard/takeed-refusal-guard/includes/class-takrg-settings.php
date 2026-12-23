<?php
/**
 * Plugin settings.
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and sanitises the single settings option.
 */
final class TAKRG_Settings {

	const OPTION  = 'takrg_settings';
	const ACTIONS = array( 'tag', 'hide', 'notice' );

	/**
	 * Default values. The default action never blocks anything.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'mode'            => 'test',
			'threshold'       => 1,
			'action'          => 'tag',
			'statuses'        => array( 'takeed-refused' ),
			'default_country' => self::guess_country(),
			'retention'       => 0,
		);
	}

	/**
	 * The action that is really applied now. Test mode and a tripped safety breaker both mean "tag only".
	 *
	 * @return string tag | hide | notice.
	 */
	public static function effective_action() {
		if ( 'live' !== self::get( 'mode' ) || TAKRG_Breaker::is_tripped() ) {
			return 'tag';
		}
		$action = self::get( 'action' );
		return in_array( $action, self::ACTIONS, true ) ? $action : 'tag';
	}

	/**
	 * The shop base country when we support it, else Tunisia.
	 *
	 * @return string
	 */
	private static function guess_country() {
		$base = explode( ':', (string) get_option( 'woocommerce_default_country', '' ) );
		return isset( TAKRG_Phone::COUNTRIES[ $base[0] ] ) ? $base[0] : 'TN';
	}

	/**
	 * All settings, with defaults filled in.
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
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Order statuses (without the "wc-" prefix) that count as a refusal.
	 *
	 * @return string[]
	 */
	public static function counted_statuses() {
		$statuses = (array) apply_filters( 'takrg_counted_statuses', self::get( 'statuses' ) );
		return array_values( array_filter( array_map( 'strval', $statuses ) ) );
	}

	/**
	 * Order statuses the admin may count as a refusal.
	 *
	 * @return array Status slug (with "wc-") => label.
	 */
	public static function selectable_statuses() {
		$statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		unset( $statuses['wc-checkout-draft'] ); // Internal status of unfinished block-checkout orders.
		return $statuses;
	}

	/**
	 * Sanitises the posted settings (register_setting callback).
	 *
	 * @param mixed $input Raw submitted value.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$out      = $defaults;

		$mode        = isset( $input['mode'] ) ? sanitize_key( $input['mode'] ) : '';
		$out['mode'] = in_array( $mode, array( 'test', 'live' ), true ) ? $mode : 'test';

		$out['retention'] = isset( $input['retention'] ) ? min( 120, absint( $input['retention'] ) ) : 0;

		$out['threshold'] = isset( $input['threshold'] ) ? max( 1, min( 100, absint( $input['threshold'] ) ) ) : $defaults['threshold'];

		$action        = isset( $input['action'] ) ? sanitize_key( $input['action'] ) : '';
		$out['action'] = in_array( $action, self::ACTIONS, true ) ? $action : 'tag';

		$known    = array_map(
			static function ( $slug ) {
				return 0 === strpos( $slug, 'wc-' ) ? substr( $slug, 3 ) : $slug;
			},
			array_keys( self::selectable_statuses() )
		);
		$statuses = array();
		foreach ( isset( $input['statuses'] ) ? (array) $input['statuses'] : array() as $slug ) {
			$slug = sanitize_key( $slug );
			$slug = 0 === strpos( $slug, 'wc-' ) ? substr( $slug, 3 ) : $slug;
			if ( in_array( $slug, $known, true ) ) {
				$statuses[] = $slug;
			}
		}
		$out['statuses'] = $statuses ? array_values( array_unique( $statuses ) ) : $defaults['statuses'];

		$country                = isset( $input['default_country'] ) ? strtoupper( sanitize_text_field( $input['default_country'] ) ) : '';
		$out['default_country'] = isset( TAKRG_Phone::COUNTRIES[ $country ] ) ? $country : $defaults['default_country'];

		return $out;
	}
}
