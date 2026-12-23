<?php
/**
 * Sends the queue.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Takes the due rows, builds each order row from the order as it is now, sends them in batches and records what
 * the sheet confirmed.
 */
final class Takeos_Dispatcher {

	/**
	 * Orders per request. Apps Script writes a batch in one lock, and a request stays far below its limits.
	 */
	const BATCH = 50;

	/**
	 * Seconds one run may spend before it hands over to the next run.
	 */
	const TIME_BUDGET = 20;

	const LAST_SUCCESS = 'takeos_last_success';
	const LAST_ERROR   = 'takeos_last_error';

	/**
	 * Action Scheduler entry point: sends batches until nothing is due or the time budget is used.
	 *
	 * @return int Rows confirmed by the sheet.
	 */
	public static function run() {
		if ( ! Takeos_Settings::is_connected() ) {
			return 0; // Nothing is lost: the rows wait, untouched, until the web app address is saved.
		}
		$start = microtime( true );
		$sent  = 0;
		do {
			$rows = Takeos_Queue::claim_due( self::batch_size() );
			if ( ! $rows ) {
				break;
			}
			$sent += self::send_rows( $rows );
		} while ( microtime( true ) - $start < self::TIME_BUDGET );
		self::reschedule();
		return $sent;
	}

	/**
	 * Orders per request (filter: takeos_batch_size, 1 to 200).
	 *
	 * @return int
	 */
	public static function batch_size() {
		return max( 1, min( 200, (int) apply_filters( 'takeos_batch_size', self::BATCH ) ) );
	}

	/**
	 * Schedules the next run at the next due row.
	 */
	public static function reschedule() {
		$next = Takeos_Queue::next_due();
		if ( $next ) {
			Takeos_Scheduler::process_at( $next );
		}
	}

	/**
	 * Sends claimed rows in one request.
	 *
	 * @param array[] $rows Claimed rows.
	 * @return int Rows confirmed.
	 */
	public static function send_rows( array $rows ) {
		$events  = array();
		$sending = array(); // order id => array( row, hash ).
		$sheets  = array();
		foreach ( $rows as $row ) {
			$order = wc_get_order( (int) $row['order_id'] );
			if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
				Takeos_Queue::mark_skipped( $row['id'], __( 'The order no longer exists.', 'takeed-order-sheet-sync' ) );
				continue;
			}
			if ( 'checkout-draft' === $order->get_status() ) {
				Takeos_Queue::mark_skipped( $row['id'], __( 'Checkout draft: sent when the order is placed.', 'takeed-order-sheet-sync' ) );
				continue;
			}
			if ( isset( $sending[ (string) $order->get_id() ] ) ) {
				Takeos_Queue::mark_skipped( $row['id'], __( 'Merged with another event of the same order.', 'takeed-order-sheet-sync' ) );
				continue;
			}
			$event = self::event( $order, (string) $row['event'] );
			$hash  = self::hash( $event );
			if ( ! in_array( $row['event'], array( 'backfill', 'resend' ), true ) && Takeos_Queue::last_sent_hash( $order->get_id() ) === $hash ) {
				Takeos_Queue::mark_skipped( $row['id'], __( 'Nothing changed since the last row written.', 'takeed-order-sheet-sync' ), $hash );
				continue;
			}
			$sheets[ $event['sheet'] ] = true;
			$events[]                  = $event;
			$sending[ $event['id'] ]   = array( $row, $hash );
		}
		if ( ! $events ) {
			return 0;
		}
		$result = Takeos_Transport::send( array_merge( self::header_events( array_keys( $sheets ) ), $events ), (string) Takeos_Settings::get( 'endpoint' ), (string) Takeos_Settings::get( 'secret' ) );
		if ( ! $result['ok'] ) {
			foreach ( $sending as $pair ) {
				Takeos_Queue::mark_retry( $pair[0], $result['error'] );
			}
			self::record_error( $result['error'] );
			return 0;
		}
		$confirmed = array_flip( $result['ids'] );
		$ok        = 0;
		foreach ( $sending as $id => $pair ) {
			if ( isset( $confirmed[ (string) $id ] ) ) {
				Takeos_Queue::mark_sent( $pair[0]['id'], $pair[1] );
				++$ok;
			} else {
				Takeos_Queue::mark_retry( $pair[0], __( 'The script did not confirm this order.', 'takeed-order-sheet-sync' ) );
			}
		}
		if ( $ok ) {
			update_option( self::LAST_SUCCESS, time(), false );
		}
		if ( $ok < count( $sending ) ) {
			self::record_error( __( 'The script did not confirm every order of the batch.', 'takeed-order-sheet-sync' ) );
		}
		return $ok;
	}

	/**
	 * The upsert event of one order.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $why   Event that triggered it.
	 * @return array{type: string, id: string, event: string, sheet: string, row: string[]}
	 */
	public static function event( $order, $why ) {
		$sheet = (string) Takeos_Settings::get( 'sheet' );
		/**
		 * Sheet (tab) that receives the row of an order. Return another name to split orders between tabs.
		 *
		 * @param string   $sheet Tab name.
		 * @param WC_Order $order Order.
		 * @param string   $why   Event.
		 */
		$sheet = Takeos_Settings::sanitize_sheet( apply_filters( 'takeos_routing', $sheet, $order, $why ) );
		return array(
			'type'  => 'upsert',
			'id'    => (string) $order->get_id(),
			'event' => sanitize_key( $why ),
			'sheet' => $sheet,
			'row'   => Takeos_Columns::row( $order, $why ),
		);
	}

	/**
	 * One "headers" event per tab: the script writes them in row 1.
	 *
	 * @param string[] $sheets Tabs.
	 * @return array[]
	 */
	public static function header_events( array $sheets ) {
		$out     = array();
		$headers = Takeos_Columns::headers();
		foreach ( $sheets as $sheet ) {
			$out[] = array(
				'type'  => 'headers',
				'sheet' => (string) $sheet,
				'row'   => $headers,
			);
		}
		return $out;
	}

	/**
	 * Hash of what would be written for an order (tab + row).
	 *
	 * @param array $event Event.
	 * @return string
	 */
	public static function hash( array $event ) {
		return sha1( $event['sheet'] . "\n" . Takeos_Signer::events_json( array( $event['row'] ) ) );
	}

	/**
	 * "Send test row": one sample row with ID TEST, sent now, not queued.
	 *
	 * @return array{ok: bool, ids: string[], error: string, code: int}
	 */
	public static function send_test() {
		$sheet  = (string) Takeos_Settings::get( 'sheet' );
		$result = Takeos_Transport::send(
			array_merge(
				self::header_events( array( $sheet ) ),
				array(
					array(
						'type'  => 'upsert',
						'id'    => 'TEST',
						'event' => 'test',
						'sheet' => $sheet,
						'row'   => Takeos_Columns::test_row(),
					),
				)
			),
			(string) Takeos_Settings::get( 'endpoint' ),
			(string) Takeos_Settings::get( 'secret' )
		);
		if ( $result['ok'] && ! in_array( 'TEST', $result['ids'], true ) ) {
			$result['ok']    = false;
			$result['error'] = __( 'The script did not confirm the test row.', 'takeed-order-sheet-sync' );
		}
		if ( $result['ok'] ) {
			update_option( self::LAST_SUCCESS, time(), false );
		} else {
			self::record_error( $result['error'] );
		}
		return $result;
	}

	/**
	 * "Test connection": a signed request with one "ping" event. The script checks the signature and the age of
	 * the request and answers {ok:true, ids:[]}; nothing is written to the sheet. The redirect of Apps Script is
	 * followed with GET, exactly like a real send, and anything else than {ok:true} is an error with a reason.
	 *
	 * @return array{ok: bool, ids: string[], error: string, code: int}
	 */
	public static function test_connection() {
		$result = Takeos_Transport::send(
			array(
				array(
					'type'  => 'ping',
					'sheet' => (string) Takeos_Settings::get( 'sheet' ),
					'row'   => array(),
				),
			),
			(string) Takeos_Settings::get( 'endpoint' ),
			(string) Takeos_Settings::get( 'secret' )
		);
		if ( ! $result['ok'] ) {
			self::record_error( $result['error'] );
		}
		return $result;
	}

	/**
	 * Remembers the last error for the health box.
	 *
	 * @param string $error Error.
	 */
	private static function record_error( $error ) {
		update_option(
			self::LAST_ERROR,
			array(
				'time'    => time(),
				'message' => sanitize_text_field( (string) $error ),
			),
			false
		);
	}
}
