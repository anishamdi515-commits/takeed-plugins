<?php
/**
 * Savings dashboard maths: confirmation rate, orders cancelled before shipping, estimated money saved.
 *
 * The money figure is an ESTIMATE: every order the buyer cancelled before it shipped is counted as one refused parcel
 * avoided, times the average round-trip shipping cost the owner entered. Nothing here is measured by a carrier.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

use CodConfirm\Core\OrderState;

defined( 'ABSPATH' ) || exit;

/**
 * Pure maths over rows, plus the loader of those rows.
 */
final class Savings {

	/**
	 * Parse a cost typed by the owner ("12", "12.5", "12,50"). Negative or junk is 0.
	 *
	 * @param mixed $value Raw value.
	 * @return float
	 */
	public static function parse_cost( $value ) {
		$value = str_replace( ',', '.', trim( (string) $value ) );
		return 1 === preg_match( '/^\d{1,7}(\.\d{1,3})?$/', $value ) ? (float) $value : 0.0;
	}

	/**
	 * Figures for one window.
	 *
	 * @param array[] $rows Rows: sent_at (int), state (string), status (string).
	 * @param int     $now  Current time.
	 * @param int     $days Window length in days.
	 * @param float   $cost Average round-trip shipping cost of one refused parcel.
	 * @return array{sent: int, confirmed: int, cancelled: int, rate: int|null, saved: float}
	 */
	public static function window( array $rows, $now, $days, $cost ) {
		$since     = (int) $now - (int) $days * DAY_IN_SECONDS;
		$sent      = 0;
		$confirmed = 0;
		$cancelled = 0;
		foreach ( $rows as $row ) {
			if ( (int) $row['sent_at'] < $since || (int) $row['sent_at'] > $now ) {
				continue;
			}
			++$sent;
			if ( OrderState::CONFIRMED === $row['state'] || OrderState::SLOT_CHOSEN === $row['state'] ) {
				++$confirmed;
			}
			// Cancelled by the buyer, and the order really is cancelled (not shipped) in WooCommerce.
			if ( OrderState::CANCELLED === $row['state'] && 'cancelled' === $row['status'] ) {
				++$cancelled;
			}
		}
		return array(
			'sent'      => $sent,
			'confirmed' => $confirmed,
			'cancelled' => $cancelled,
			'rate'      => $sent > 0 ? (int) round( 100 * $confirmed / $sent ) : null,
			'saved'     => round( $cancelled * max( 0.0, (float) $cost ), 2 ),
		);
	}

	/**
	 * Rows of the orders that were asked to confirm in the last 30 days.
	 *
	 * @param int $now Current time.
	 * @return array[]
	 */
	public static function load_rows( $now ) {
		$orders = wc_get_orders(
			array(
				'limit'        => -1,
				'meta_key'     => Order_Flow::META_SENT_AT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => $now - 30 * DAY_IN_SECONDS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => '>=',
				'meta_type'    => 'NUMERIC',
			)
		);
		$rows   = array();
		foreach ( $orders as $order ) {
			$rows[] = array(
				'sent_at' => (int) $order->get_meta( Order_Flow::META_SENT_AT ),
				'state'   => (string) $order->get_meta( Order_Flow::META_STATE ),
				'status'  => (string) $order->get_status(),
				'mode'    => (string) $order->get_meta( Order_Flow::META_MODE ),
				'id'      => (int) $order->get_id(),
			);
		}
		return $rows;
	}

	/**
	 * Both windows (7 and 30 days) from the orders.
	 *
	 * @param float    $cost Cost per refused parcel.
	 * @param int|null $now  Current time (tests).
	 * @return array{d7: array, d30: array}
	 */
	public static function stats( $cost, $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$rows = self::load_rows( $now );
		return array(
			'd7'  => self::window( $rows, $now, 7, $cost ),
			'd30' => self::window( $rows, $now, 30, $cost ),
		);
	}

	/**
	 * "123.50 TND".
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function money( $amount, $currency ) {
		return number_format( (float) $amount, 2, '.', '' ) . ' ' . $currency;
	}

	/**
	 * Daily-summary lines (plain text). Empty when the owner entered no cost and nothing was sent.
	 *
	 * @param array  $stats    Result of stats().
	 * @param float  $cost     Cost per parcel.
	 * @param string $currency Currency code.
	 * @return string[]
	 */
	public static function summary_lines( array $stats, $cost, $currency ) {
		if ( $cost <= 0 ) {
			return array();
		}
		$d7 = $stats['d7'];
		return array(
			/* translators: 1: percent, 2: number of orders asked to confirm. */
			sprintf( __( 'Confirmation rate, last 7 days: %1$s (of %2$d orders)', 'takeed-cod-order-confirmation' ), null === $d7['rate'] ? '-' : $d7['rate'] . '%', $d7['sent'] ),
			sprintf(
				/* translators: 1: number of orders, 2: estimated amount with currency. */
				__( 'Cancelled before shipping, last 30 days: %1$d. Estimated saved: %2$s (an estimate, not a measurement)', 'takeed-cod-order-confirmation' ),
				$stats['d30']['cancelled'],
				self::money( $stats['d30']['saved'], $currency )
			),
		);
	}
}
