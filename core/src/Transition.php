<?php
/**
 * Result of feeding an event to the state machine.
 *
 * @package CodConfirm\Core
 */

namespace CodConfirm\Core;

/**
 * Old state, new state, actions to perform and (for SAVE_SLOT) the chosen slot.
 */
final class Transition {

	/**
	 * State before the event.
	 *
	 * @var string
	 */
	public $from;

	/**
	 * State after the event.
	 *
	 * @var string
	 */
	public $to;

	/**
	 * Action::* names, in the order they should run.
	 *
	 * @var string[]
	 */
	public $actions;

	/**
	 * ReplyParser::MORNING or ::EVENING when a slot was chosen, else null.
	 *
	 * @var string|null
	 */
	public $slot;

	/**
	 * Constructor.
	 *
	 * @param string      $from    State before.
	 * @param string      $to      State after.
	 * @param string[]    $actions Actions.
	 * @param string|null $slot    Chosen slot.
	 */
	public function __construct( $from, $to, array $actions = array(), $slot = null ) {
		$this->from    = $from;
		$this->to      = $to;
		$this->actions = $actions;
		$this->slot    = $slot;
	}

	/**
	 * Whether the state changed.
	 *
	 * @return bool
	 */
	public function changed() {
		return $this->from !== $this->to;
	}

	/**
	 * Whether an action is requested.
	 *
	 * @param string $action Action::* name.
	 * @return bool
	 */
	public function has( $action ) {
		return in_array( $action, $this->actions, true );
	}
}
