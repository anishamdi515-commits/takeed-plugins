<?php
/**
 * Daily summary numbers for the seller.
 *
 * @package CodConfirm\Core
 */

namespace CodConfirm\Core;

/**
 * Counts orders by outcome.
 *
 *   confirmed      = confirmed + slot_chosen
 *   cancelled      = cancelled
 *   no_reply       = pending + reminded + no_reply
 *   address_change = address_change (the seller must call these buyers)
 *   slots          = morning / evening among slot_chosen orders
 */
final class DailySummary {

	/**
	 * Build the counts.
	 *
	 * @param array<int, array{state: string, slot?: string|null}> $orders One row per order.
	 * @return array{total: int, confirmed: int, cancelled: int, no_reply: int, address_change: int, slots: array{morning: int, evening: int}}
	 */
	public static function build( array $orders ) {
		$out = array(
			'total'          => 0,
			'confirmed'      => 0,
			'cancelled'      => 0,
			'no_reply'       => 0,
			'address_change' => 0,
			'slots'          => array(
				ReplyParser::MORNING => 0,
				ReplyParser::EVENING => 0,
			),
		);
		foreach ( $orders as $o ) {
			$state = isset( $o['state'] ) ? $o['state'] : '';
			if ( ! OrderState::is_valid( $state ) ) {
				continue;
			}
			++$out['total'];
			if ( OrderState::CONFIRMED === $state || OrderState::SLOT_CHOSEN === $state ) {
				++$out['confirmed'];
			} elseif ( OrderState::CANCELLED === $state ) {
				++$out['cancelled'];
			} elseif ( OrderState::ADDRESS_CHANGE === $state ) {
				++$out['address_change'];
			} else {
				++$out['no_reply'];
			}
			$slot = isset( $o['slot'] ) ? $o['slot'] : null;
			if ( OrderState::SLOT_CHOSEN === $state && isset( $out['slots'][ $slot ] ) ) {
				++$out['slots'][ $slot ];
			}
		}
		return $out;
	}
}
