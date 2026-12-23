<?php
/**
 * Side effects a transition asks the host (e.g. the WordPress plugin) to perform.
 *
 * @package CodConfirm\Core
 */

namespace CodConfirm\Core;

/**
 * Action names returned in Transition::$actions.
 */
final class Action {

	/** Send the delivery slot question (A = morning, B = evening). */
	const ASK_SLOT = 'ask_slot';

	/** Save the chosen slot on the order and thank the buyer. */
	const SAVE_SLOT = 'save_slot';

	/** Cancel the order and tell the buyer. */
	const CANCEL_ORDER = 'cancel_order';

	/** Mark "address change requested", tell the buyer, notify the seller. */
	const NOTIFY_SELLER_ADDRESS = 'notify_seller_address';

	/** Send the reminder template (only ever once per order). */
	const SEND_REMINDER = 'send_reminder';

	/** Reply was not 1 / 2 / 3: explain the menu (only once per order). */
	const REPROMPT_MENU = 'reprompt_menu';

	/** Reply was not A / B: repeat the slot question (only once per order). */
	const REPROMPT_SLOT = 'reprompt_slot';

	/** Pass the buyer's message (free text, or [voice] / [image] / …) to the seller. */
	const FORWARD_TO_SELLER = 'forward_to_seller';

	/** The buyer cancelled after confirming (change of mind): tell the seller. */
	const NOTIFY_SELLER_CANCEL = 'notify_seller_cancel';
}
