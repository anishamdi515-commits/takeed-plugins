<?php
/**
 * Order confirmation states.
 *
 * @package CodConfirm\Core
 */

namespace CodConfirm\Core;

/**
 * The seven states of a COD confirmation.
 *
 *   pending        template sent, waiting for 1 / 2 / 3
 *   reminded       no reply after the delay, the one reminder was sent
 *   no_reply       still no reply one more delay after the reminder
 *   confirmed      buyer replied 1, waiting for the slot (A / B)
 *   slot_chosen    buyer chose a slot (can still cancel with 2 before shipping)
 *   cancelled      buyer replied 2 (final)
 *   address_change buyer replied 3, seller must call (final)
 */
final class OrderState {

	const PENDING        = 'pending';
	const CONFIRMED      = 'confirmed';
	const SLOT_CHOSEN    = 'slot_chosen';
	const CANCELLED      = 'cancelled';
	const ADDRESS_CHANGE = 'address_change';
	const NO_REPLY       = 'no_reply';
	const REMINDED       = 'reminded';

	/**
	 * All states.
	 *
	 * @return string[]
	 */
	public static function all() {
		return array(
			self::PENDING,
			self::CONFIRMED,
			self::SLOT_CHOSEN,
			self::CANCELLED,
			self::ADDRESS_CHANGE,
			self::NO_REPLY,
			self::REMINDED,
		);
	}

	/**
	 * Whether a value is a known state.
	 *
	 * @param string $state State.
	 * @return bool
	 */
	public static function is_valid( $state ) {
		return in_array( $state, self::all(), true );
	}

	/**
	 * Final states never change again.
	 *
	 * @param string $state State.
	 * @return bool
	 */
	public static function is_final( $state ) {
		return in_array( $state, array( self::CANCELLED, self::ADDRESS_CHANGE ), true );
	}

	/**
	 * States in which the buyer is expected to answer the 1 / 2 / 3 menu.
	 *
	 * @param string $state State.
	 * @return bool
	 */
	public static function awaits_menu( $state ) {
		return in_array( $state, array( self::PENDING, self::REMINDED, self::NO_REPLY ), true );
	}
}
