<?php
/**
 * COD confirmation state machine.
 *
 * @package CodConfirm\Core
 */

namespace CodConfirm\Core;

use InvalidArgumentException;

/**
 * Pure transitions: no I/O. The host stores the state and runs the returned actions.
 *
 *   pending / reminded / no_reply --1--> confirmed      [ask_slot]
 *                                 --2--> cancelled      [cancel_order]
 *                                 --3--> address_change [notify_seller_address]
 *                                 --?--> (same)         [reprompt_menu once per order, forward_to_seller]
 *   confirmed   --A/B--> slot_chosen [save_slot]
 *               --2----> cancelled   [cancel_order, notify_seller_cancel]   (change of mind)
 *               --1----> (same)      []                                     (same answer twice)
 *               --?----> (same)      [reprompt_slot once, then forward_to_seller]
 *   slot_chosen --2----> cancelled   [cancel_order, notify_seller_cancel]   (change of mind)
 *               --1/A/B> (same)      []                                     (same answer twice)
 *               --?----> (same)      [forward_to_seller]
 *   pending  --delay after template--> reminded [send_reminder]   (the only reminder)
 *   reminded --delay after reminder--> no_reply
 *   cancelled / address_change: final, ignore everything.
 *
 * "?" is anything else: free text, emoji, or a media placeholder such as [voice] or [image].
 */
final class StateMachine {

	/**
	 * A buyer message arrived.
	 *
	 * @param string $state        Current state.
	 * @param string $text         Message text.
	 * @param bool   $help_sent    Whether this order already got the menu explanation (reprompt_menu).
	 * @param bool   $slot_reasked Whether this order already got the slot question again (reprompt_slot).
	 * @return Transition
	 * @throws InvalidArgumentException On an unknown state.
	 */
	public function on_reply( $state, $text, $help_sent = false, $slot_reasked = false ) {
		self::assert_state( $state );
		$choice         = ReplyParser::parse_menu( $text );
		$change_of_mind = array( Action::CANCEL_ORDER, Action::NOTIFY_SELLER_CANCEL );

		if ( OrderState::awaits_menu( $state ) ) {
			if ( ReplyParser::CONFIRM === $choice ) {
				return new Transition( $state, OrderState::CONFIRMED, array( Action::ASK_SLOT ) );
			}
			if ( ReplyParser::CANCEL === $choice ) {
				return new Transition( $state, OrderState::CANCELLED, array( Action::CANCEL_ORDER ) );
			}
			if ( ReplyParser::ADDRESS === $choice ) {
				return new Transition( $state, OrderState::ADDRESS_CHANGE, array( Action::NOTIFY_SELLER_ADDRESS ) );
			}
			return new Transition( $state, $state, $help_sent ? array( Action::FORWARD_TO_SELLER ) : array( Action::REPROMPT_MENU, Action::FORWARD_TO_SELLER ) );
		}

		if ( OrderState::CONFIRMED === $state ) {
			if ( ReplyParser::CANCEL === $choice ) {
				return new Transition( $state, OrderState::CANCELLED, $change_of_mind );
			}
			if ( ReplyParser::CONFIRM === $choice ) {
				return new Transition( $state, $state );
			}
			$slot = ReplyParser::parse_slot( $text );
			if ( null !== $slot ) {
				return new Transition( $state, OrderState::SLOT_CHOSEN, array( Action::SAVE_SLOT ), $slot );
			}
			return new Transition( $state, $state, array( $slot_reasked ? Action::FORWARD_TO_SELLER : Action::REPROMPT_SLOT ) );
		}

		if ( OrderState::SLOT_CHOSEN === $state ) {
			if ( ReplyParser::CANCEL === $choice ) {
				return new Transition( $state, OrderState::CANCELLED, $change_of_mind );
			}
			if ( ReplyParser::CONFIRM === $choice || null !== ReplyParser::parse_slot( $text ) ) {
				return new Transition( $state, $state );
			}
			return new Transition( $state, $state, array( Action::FORWARD_TO_SELLER ) );
		}

		return new Transition( $state, $state );
	}

	/**
	 * Time passed (run from a scheduler).
	 *
	 * @param string   $state       Current state.
	 * @param int      $sent_at     Unix time the confirmation template was sent.
	 * @param int|null $reminded_at Unix time the reminder was sent, or null.
	 * @param int      $now         Current Unix time.
	 * @param int      $delay       Reminder delay in seconds (default use: 6 hours).
	 * @return Transition
	 * @throws InvalidArgumentException On an unknown state or a delay below 1 second.
	 */
	public function on_timer( $state, $sent_at, $reminded_at, $now, $delay ) {
		self::assert_state( $state );
		if ( (int) $delay < 1 ) {
			throw new InvalidArgumentException( 'Reminder delay must be at least 1 second.' );
		}
		if ( OrderState::PENDING === $state && $now - $sent_at >= $delay ) {
			return new Transition( $state, OrderState::REMINDED, array( Action::SEND_REMINDER ) );
		}
		if ( OrderState::REMINDED === $state && null !== $reminded_at && $now - $reminded_at >= $delay ) {
			return new Transition( $state, OrderState::NO_REPLY );
		}
		return new Transition( $state, $state );
	}

	/**
	 * Reject unknown states early.
	 *
	 * @param string $state State.
	 * @throws InvalidArgumentException On an unknown state.
	 */
	private static function assert_state( $state ) {
		if ( ! OrderState::is_valid( $state ) ) {
			throw new InvalidArgumentException( 'Unknown order state.' ); // No value in the message: Plugin Check flags unescaped exception output.
		}
	}
}
