<?php
namespace CodConfirm\Core\Tests;

use CodConfirm\Core\Action;
use CodConfirm\Core\OrderState;
use CodConfirm\Core\ReplyParser;
use CodConfirm\Core\StateMachine;
use CodConfirm\Core\Transition;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class StateMachineTest extends TestCase {

	/** @var StateMachine */
	private $sm;

	protected function setUp(): void {
		$this->sm = new StateMachine();
	}

	/** @dataProvider menuStates */
	public function test_menu_replies_from_every_waiting_state( $state ) {
		$t = $this->sm->on_reply( $state, '١' );
		$this->assertSame( OrderState::CONFIRMED, $t->to );
		$this->assertSame( array( Action::ASK_SLOT ), $t->actions );

		$t = $this->sm->on_reply( $state, ' 2 ' );
		$this->assertSame( OrderState::CANCELLED, $t->to );
		$this->assertSame( array( Action::CANCEL_ORDER ), $t->actions );

		$t = $this->sm->on_reply( $state, '٣' );
		$this->assertSame( OrderState::ADDRESS_CHANGE, $t->to );
		$this->assertSame( array( Action::NOTIFY_SELLER_ADDRESS ), $t->actions );

		$t = $this->sm->on_reply( $state, 'hello?' );
		$this->assertSame( $state, $t->to );
		$this->assertFalse( $t->changed() );
		$this->assertTrue( $t->has( Action::REPROMPT_MENU ) );
		$this->assertTrue( $t->has( Action::FORWARD_TO_SELLER ) );
	}

	public static function menuStates() {
		return array( array( OrderState::PENDING ), array( OrderState::REMINDED ), array( OrderState::NO_REPLY ) );
	}

	public function test_slot_choice() {
		$t = $this->sm->on_reply( OrderState::CONFIRMED, 'أ' );
		$this->assertSame( OrderState::SLOT_CHOSEN, $t->to );
		$this->assertSame( ReplyParser::MORNING, $t->slot );
		$this->assertTrue( $t->has( Action::SAVE_SLOT ) );
		$this->assertTrue( $t->changed() );

		$t = $this->sm->on_reply( OrderState::CONFIRMED, 'B' );
		$this->assertSame( ReplyParser::EVENING, $t->slot );
	}

	/** @dataProvider menuStates */
	public function test_free_text_gets_help_once_and_is_forwarded( $state ) {
		foreach ( array( 'hello?', '👍', '[voice]', '[image]', '[sticker]' ) as $text ) {
			$t = $this->sm->on_reply( $state, $text );
			$this->assertSame( $state, $t->to, $text );
			$this->assertSame( array( Action::REPROMPT_MENU, Action::FORWARD_TO_SELLER ), $t->actions, $text );
			$t = $this->sm->on_reply( $state, $text, true );
			$this->assertSame( array( Action::FORWARD_TO_SELLER ), $t->actions, $text );
		}
	}

	public function test_same_answer_twice_is_ignored() {
		$t = $this->sm->on_reply( OrderState::CONFIRMED, '1' );
		$this->assertSame( OrderState::CONFIRMED, $t->to );
		$this->assertSame( array(), $t->actions );
		foreach ( array( '١', 'A', 'ب' ) as $text ) {
			$t = $this->sm->on_reply( OrderState::SLOT_CHOSEN, $text );
			$this->assertSame( OrderState::SLOT_CHOSEN, $t->to, $text );
			$this->assertSame( array(), $t->actions, $text );
		}
	}

	/** @dataProvider changeOfMindStates */
	public function test_change_of_mind_cancels_and_notifies_seller( $state ) {
		$t = $this->sm->on_reply( $state, '٢' );
		$this->assertSame( OrderState::CANCELLED, $t->to );
		$this->assertSame( array( Action::CANCEL_ORDER, Action::NOTIFY_SELLER_CANCEL ), $t->actions );
	}

	public static function changeOfMindStates() {
		return array( array( OrderState::CONFIRMED ), array( OrderState::SLOT_CHOSEN ) );
	}

	public function test_invalid_slot_answer_reasked_once_then_forwarded() {
		$t = $this->sm->on_reply( OrderState::CONFIRMED, 'C' );
		$this->assertSame( OrderState::CONFIRMED, $t->to );
		$this->assertSame( array( Action::REPROMPT_SLOT ), $t->actions );
		$this->assertNull( $t->slot );
		$t = $this->sm->on_reply( OrderState::CONFIRMED, '[voice]', false, true );
		$this->assertSame( OrderState::CONFIRMED, $t->to );
		$this->assertSame( array( Action::FORWARD_TO_SELLER ), $t->actions );
	}

	public function test_slot_chosen_forwards_other_messages() {
		foreach ( array( 'please call before 5pm', '3', '[image]' ) as $text ) {
			$t = $this->sm->on_reply( OrderState::SLOT_CHOSEN, $text, true, true );
			$this->assertSame( OrderState::SLOT_CHOSEN, $t->to, $text );
			$this->assertSame( array( Action::FORWARD_TO_SELLER ), $t->actions, $text );
		}
	}

	/** @dataProvider finalStates */
	public function test_final_states_ignore_replies_and_timers( $state ) {
		foreach ( array( '1', '2', 'hello', '[voice]' ) as $text ) {
			$t = $this->sm->on_reply( $state, $text );
			$this->assertSame( $state, $t->to );
			$this->assertSame( array(), $t->actions );
		}
		$t = $this->sm->on_timer( $state, 0, 0, 999999, 60 );
		$this->assertSame( $state, $t->to );
		$this->assertSame( array(), $t->actions );
	}

	public static function finalStates() {
		return array( array( OrderState::CANCELLED ), array( OrderState::ADDRESS_CHANGE ) );
	}

	public function test_slot_chosen_gets_no_timer() {
		$t = $this->sm->on_timer( OrderState::SLOT_CHOSEN, 0, 0, 999999, 60 );
		$this->assertSame( array(), $t->actions );
		$this->assertFalse( $t->changed() );
	}

	public function test_reminder_after_delay_exactly_once() {
		$delay = 6 * 3600;
		$t     = $this->sm->on_timer( OrderState::PENDING, 1000, null, 1000 + $delay - 1, $delay );
		$this->assertFalse( $t->changed() );

		$t = $this->sm->on_timer( OrderState::PENDING, 1000, null, 1000 + $delay, $delay );
		$this->assertSame( OrderState::REMINDED, $t->to );
		$this->assertSame( array( Action::SEND_REMINDER ), $t->actions );

		// Once reminded, timers never ask for a second reminder.
		$t = $this->sm->on_timer( OrderState::REMINDED, 1000, 1000 + $delay, 1000 + $delay + 10, $delay );
		$this->assertSame( array(), $t->actions );
		$this->assertFalse( $t->changed() );

		$t = $this->sm->on_timer( OrderState::REMINDED, 1000, 1000 + $delay, 1000 + 2 * $delay, $delay );
		$this->assertSame( OrderState::NO_REPLY, $t->to );
		$this->assertNotContains( Action::SEND_REMINDER, $t->actions );

		$t = $this->sm->on_timer( OrderState::NO_REPLY, 1000, 1000 + $delay, 1000 + 99 * $delay, $delay );
		$this->assertSame( array(), $t->actions );
		$this->assertFalse( $t->changed() );
	}

	public function test_reminded_without_timestamp_stays() {
		$t = $this->sm->on_timer( OrderState::REMINDED, 0, null, 999999, 60 );
		$this->assertSame( OrderState::REMINDED, $t->to );
	}

	public function test_confirmed_never_gets_reminder() {
		$t = $this->sm->on_timer( OrderState::CONFIRMED, 0, null, 999999, 60 );
		$this->assertSame( OrderState::CONFIRMED, $t->to );
		$this->assertSame( array(), $t->actions );
	}

	public function test_unknown_state_on_reply() {
		$this->expectException( InvalidArgumentException::class );
		$this->sm->on_reply( 'shipped', '1' );
	}

	public function test_unknown_state_on_timer() {
		$this->expectException( InvalidArgumentException::class );
		$this->sm->on_timer( 'shipped', 0, null, 10, 60 );
	}

	public function test_zero_delay_rejected() {
		$this->expectException( InvalidArgumentException::class );
		$this->sm->on_timer( OrderState::PENDING, 0, null, 10, 0 );
	}

	public function test_transition_defaults() {
		$t = new Transition( OrderState::PENDING, OrderState::PENDING );
		$this->assertSame( array(), $t->actions );
		$this->assertNull( $t->slot );
		$this->assertFalse( $t->has( Action::ASK_SLOT ) );
	}

	public function test_order_state_helpers() {
		$this->assertCount( 7, OrderState::all() );
		$this->assertTrue( OrderState::is_valid( OrderState::REMINDED ) );
		$this->assertFalse( OrderState::is_valid( 'x' ) );
		$this->assertTrue( OrderState::is_final( OrderState::CANCELLED ) );
		$this->assertFalse( OrderState::is_final( OrderState::SLOT_CHOSEN ) );
		$this->assertFalse( OrderState::is_final( OrderState::PENDING ) );
		$this->assertTrue( OrderState::awaits_menu( OrderState::NO_REPLY ) );
		$this->assertFalse( OrderState::awaits_menu( OrderState::CONFIRMED ) );
	}
}
