<?php
/**
 * "Send past orders".
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queues the past orders of a date range in batches, in the background. The progress is saved after every batch,
 * so a stopped backfill continues where it stopped.
 */
final class Takeos_Backfill {

	const OPTION = 'takeos_backfill';

	/**
	 * Orders queued per background action.
	 */
	const BATCH = 50;

	/**
	 * Current state.
	 *
	 * @return array{status: string, from: string, to: string, statuses: string[], page: int, done: int, total: int, started: int, updated: int}
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'status'   => 'idle',
				'from'     => '',
				'to'       => '',
				'statuses' => array(),
				'page'     => 1,
				'done'     => 0,
				'total'    => 0,
				'started'  => 0,
				'updated'  => 0,
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Order statuses a backfill can choose (all but checkout drafts).
	 *
	 * @return array<string, string> "wc-processing" => "Processing".
	 */
	public static function statuses() {
		$all = wc_get_order_statuses();
		unset( $all['wc-checkout-draft'] );
		return $all;
	}

	/**
	 * Cleans a date (Y-m-d) or returns ''.
	 *
	 * @param string $date Date.
	 * @return string
	 */
	public static function sanitize_date( $date ) {
		$date = trim( (string) $date );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return $date;
	}

	/**
	 * Starts a backfill.
	 *
	 * @param string   $from     First day (Y-m-d), '' for the beginning.
	 * @param string   $to       Last day (Y-m-d), '' for today.
	 * @param string[] $statuses Statuses ("wc-processing"), empty for all.
	 * @return array|WP_Error State.
	 */
	public static function start( $from, $to, array $statuses ) {
		$from = self::sanitize_date( $from );
		$to   = self::sanitize_date( $to );
		if ( '' === $from ) {
			$from = '2000-01-01';
		}
		if ( '' === $to ) {
			$to = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS );
		}
		if ( $from > $to ) {
			return new WP_Error( 'takeos_dates', __( 'The first day is after the last day.', 'takeed-order-sheet-sync' ) );
		}
		$known    = self::statuses();
		$statuses = array_values( array_intersect( array_map( 'sanitize_key', $statuses ), array_keys( $known ) ) );
		$state    = array(
			'status'   => 'running',
			'from'     => $from,
			'to'       => $to,
			'statuses' => $statuses,
			'page'     => 1,
			'done'     => 0,
			'total'    => self::count( $from, $to, $statuses ),
			'started'  => time(),
			'updated'  => time(),
		);
		update_option( self::OPTION, $state, false );
		Takeos_Scheduler::backfill_at( time() );
		return $state;
	}

	/**
	 * One batch (Action Scheduler). Schedules the next one until the range is done.
	 *
	 * @return int Orders queued.
	 */
	public static function run_batch() {
		$state = self::state();
		if ( 'running' !== $state['status'] ) {
			return 0;
		}
		$ids = self::query( $state, (int) $state['page'] );
		foreach ( $ids as $id ) {
			Takeos_Queue::enqueue( (int) $id, 'backfill' );
		}
		$state['done']    = (int) $state['done'] + count( $ids );
		$state['page']    = (int) $state['page'] + 1;
		$state['updated'] = time();
		if ( count( $ids ) < self::BATCH ) {
			$state['status'] = 'done';
			$state['total']  = max( (int) $state['total'], (int) $state['done'] );
		}
		update_option( self::OPTION, $state, false );
		if ( $ids ) {
			Takeos_Scheduler::process_at( Takeos_Queue::time() + Takeos_Queue::DEBOUNCE );
		}
		if ( 'running' === $state['status'] ) {
			Takeos_Scheduler::backfill_at( time() );
		}
		return count( $ids );
	}

	/**
	 * Continues a stopped or cancelled backfill from the saved page.
	 *
	 * @return bool
	 */
	public static function resume() {
		$state = self::state();
		if ( ! in_array( $state['status'], array( 'running', 'cancelled' ), true ) ) {
			return false;
		}
		$state['status']  = 'running';
		$state['updated'] = time();
		update_option( self::OPTION, $state, false );
		Takeos_Scheduler::backfill_at( time() );
		return true;
	}

	/**
	 * Stops a backfill (it can be resumed).
	 */
	public static function cancel() {
		$state = self::state();
		if ( 'running' === $state['status'] ) {
			$state['status']  = 'cancelled';
			$state['updated'] = time();
			update_option( self::OPTION, $state, false );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Takeos_Scheduler::BACKFILL, array(), Takeos_Scheduler::GROUP );
		}
	}

	/**
	 * Progress in percent.
	 *
	 * @param array $state State.
	 * @return int
	 */
	public static function percent( array $state ) {
		if ( 'done' === $state['status'] ) {
			return 100;
		}
		$total = max( 1, (int) $state['total'] );
		return (int) min( 99, floor( 100 * (int) $state['done'] / $total ) );
	}

	/**
	 * Order ids of one page, oldest first.
	 *
	 * @param array $state State.
	 * @param int   $page  Page.
	 * @return int[]
	 */
	private static function query( array $state, $page ) {
		return array_map( 'intval', (array) wc_get_orders( self::args( $state['from'], $state['to'], (array) $state['statuses'] ) + array( 'page' => max( 1, (int) $page ) ) ) );
	}

	/**
	 * Number of orders in the range.
	 *
	 * @param string   $from     From.
	 * @param string   $to       To.
	 * @param string[] $statuses Statuses.
	 * @return int
	 */
	private static function count( $from, $to, array $statuses ) {
		$res = wc_get_orders(
			array_merge(
				self::args( $from, $to, $statuses ),
				array(
					'limit'    => 1,
					'paginate' => true,
				)
			)
		);
		return is_object( $res ) && isset( $res->total ) ? (int) $res->total : 0;
	}

	/**
	 * Query arguments.
	 *
	 * @param string   $from     From.
	 * @param string   $to       To.
	 * @param string[] $statuses Statuses.
	 * @return array
	 */
	private static function args( $from, $to, array $statuses ) {
		return array(
			'type'         => 'shop_order',
			'status'       => $statuses ? $statuses : array_keys( self::statuses() ),
			'date_created' => $from . '...' . $to,
			'limit'        => self::BATCH,
			'orderby'      => 'ID',
			'order'        => 'ASC',
			'return'       => 'ids',
		);
	}
}
