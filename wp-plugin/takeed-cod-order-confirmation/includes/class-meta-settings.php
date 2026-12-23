<?php
/**
 * Meta Signal settings (option codcw_meta).
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * The store owner's own Meta Pixel / dataset ID and Conversions API token, and the stage that sends Purchase.
 * The token is stored like the other secrets of this plugin: never logged, never shown back.
 */
final class Meta_Settings {

	const OPTION     = 'codcw_meta';
	const GROUP      = 'codcw_meta';
	const CAPABILITY = 'manage_woocommerce';

	const STAGE_CONFIRMED = 'confirmed';
	const STAGE_DELIVERED = 'delivered';

	const DEFAULTS = array(
		'enabled'          => '',
		'pixel_id'         => '',
		'access_token'     => '',
		'test_event_code'  => '',
		'stage'            => self::STAGE_CONFIRMED,
		'delivered_status' => 'completed',
	);

	/** Statuses that can never be the "delivered" one: the order did not happen. */
	const NOT_DELIVERED = array( 'cancelled', 'failed', 'refunded', 'trash', 'auto-draft', 'checkout-draft' );

	/**
	 * Hook the setting.
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'register_setting' ) );
	}

	/**
	 * Register the option with its sanitizer (the Settings API adds the nonce and checks it).
	 */
	public function register_setting() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::DEFAULTS,
			)
		);
	}

	/**
	 * All settings merged over the defaults.
	 *
	 * @return array
	 */
	public function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::DEFAULTS, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( $key ) {
		$all = $this->all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Whether the module is switched on and both IDs are saved. Nothing is sent otherwise.
	 *
	 * @return bool
	 */
	public function is_ready() {
		return '' !== (string) $this->get( 'enabled' ) && '' !== (string) $this->get( 'pixel_id' ) && '' !== (string) $this->get( 'access_token' );
	}

	/**
	 * Ready to send, but paused: the site has no per-buyer consent signal (WP Consent API or the filter
	 * codcw_meta_consent). No event is sent, and nothing is kept on new orders, until there is one. There is no
	 * site-wide switch that replaces the consent of each buyer.
	 *
	 * @return bool
	 */
	public function consent_paused() {
		return $this->is_ready() && null === Meta_Signal::consent_signal();
	}

	/**
	 * Stage that sends Purchase: confirmed (default) or delivered.
	 *
	 * @return string
	 */
	public function stage() {
		return self::STAGE_DELIVERED === $this->get( 'stage' ) ? self::STAGE_DELIVERED : self::STAGE_CONFIRMED;
	}

	/**
	 * The owner's "delivered" order status (slug without the wc- prefix).
	 *
	 * @return string
	 */
	public function delivered_status() {
		$status = (string) $this->get( 'delivered_status' );
		return '' === $status ? 'completed' : $status;
	}

	/**
	 * Statuses the owner may pick as "delivered" (slug => label, no wc- prefix).
	 *
	 * @return array<string, string>
	 */
	public static function delivered_choices() {
		$out = array();
		foreach ( function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array() as $slug => $label ) {
			$slug = 0 === strpos( $slug, 'wc-' ) ? substr( $slug, 3 ) : $slug;
			if ( ! in_array( $slug, self::NOT_DELIVERED, true ) ) {
				$out[ $slug ] = $label;
			}
		}
		return $out;
	}

	/**
	 * Clean submitted values. An empty token keeps the saved token (it is never echoed back). Changing the dataset ID
	 * or the token forgets the last token check.
	 *
	 * @param mixed $input Submitted values.
	 * @return array
	 */
	public function sanitize( $input ) {
		$input = is_array( $input ) ? wp_unslash( $input ) : array();
		$old   = $this->all();
		$out   = array();

		$out['test_event_code'] = isset( $input['test_event_code'] ) && is_string( $input['test_event_code'] ) ? substr( preg_replace( '/[^A-Za-z0-9]/', '', $input['test_event_code'] ), 0, 40 ) : (string) $old['test_event_code'];
		$out['enabled']         = ! empty( $input['enabled'] ) ? '1' : '';
		$out['pixel_id']        = isset( $input['pixel_id'] ) ? substr( preg_replace( '/\D+/', '', (string) $input['pixel_id'] ), 0, 24 ) : '';
		$token                  = isset( $input['access_token'] ) && is_string( $input['access_token'] ) ? preg_replace( '/\s+/', '', sanitize_text_field( $input['access_token'] ) ) : '';

		$out['access_token'] = '' === $token ? (string) $old['access_token'] : $token;
		$stage               = isset( $input['stage'] ) && is_string( $input['stage'] ) ? sanitize_key( $input['stage'] ) : '';
		$out['stage']        = self::STAGE_DELIVERED === $stage ? self::STAGE_DELIVERED : self::STAGE_CONFIRMED;

		$status = isset( $input['delivered_status'] ) && is_string( $input['delivered_status'] ) ? sanitize_key( $input['delivered_status'] ) : '';
		$status = 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
		$known  = self::delivered_choices();
		// Without WooCommerce's list (it is always there at runtime) only the safe default is accepted.
		$out['delivered_status'] = ( $known && isset( $known[ $status ] ) ) ? $status : 'completed';

		if ( $out['pixel_id'] !== (string) $old['pixel_id'] || $out['access_token'] !== (string) $old['access_token'] ) {
			delete_option( Meta_Admin::OPT_CHECK );
		}
		return $out;
	}
}
