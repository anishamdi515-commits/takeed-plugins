<?php
/**
 * Outgoing queue.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every order event waits in the table {prefix}takeos_queue until the sheet confirmed it.
 *
 * States: pending -> sending -> sent; a failed try goes back to pending with a later next_try, and after
 * Takeos_Backoff::MAX_TRIES tries to failed. "Resend" puts a failed row back to pending. An order has at most one
 * open (pending or failed) row: later events of the same order are merged into it (debounce), and the row that is
 * sent is always built from the order as it is at sending time.
 */
final class Takeos_Queue {

	const TABLE             = 'takeos_queue';
	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = 'takeos_db_version';

	/**
	 * Seconds an event waits so that the other events of the same save are merged into it.
	 */
	const DEBOUNCE = 10;

	/**
	 * A row stuck in "sending" for this long (the request died) is tried again.
	 */
	const STALE_CLAIM = 600;

	const PENDING = 'pending';
	const SENDING = 'sending';
	const SENT    = 'sent';
	const FAILED  = 'failed';
	const SKIPPED = 'skipped';

	/**
	 * Clock override for tests (Unix time), null for the real time.
	 *
	 * @var int|null
	 */
	public static $now = null;

	/**
	 * Current Unix time.
	 *
	 * @return int
	 */
	public static function time() {
		return null === self::$now ? time() : (int) self::$now;
	}

	/**
	 * A UTC date for the table.
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	public static function date( $ts ) {
		return gmdate( 'Y-m-d H:i:s', (int) $ts );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Creates or updates the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			event varchar(20) NOT NULL DEFAULT '',
			payload_hash char(40) NOT NULL DEFAULT '',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			next_try datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			last_error varchar(255) NOT NULL DEFAULT '',
			status varchar(10) NOT NULL DEFAULT 'pending',
			claim varchar(32) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			updated_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			KEY status_next (status,next_try),
			KEY order_id (order_id)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Adds an event, or merges it into the open row of the same order.
	 *
	 * @param int    $order_id Order.
	 * @param string $event    created, status, edited, refunded, trashed, backfill, resend.
	 * @return int Row id.
	 */
	public static function enqueue( $order_id, $event ) {
		global $wpdb;
		$order_id = absint( $order_id );
		$event    = sanitize_key( $event );
		if ( ! $order_id ) {
			return 0;
		}
		$now  = self::time();
		$open = self::open_row( $order_id );
		if ( $open ) {
			$data = array(
				'event'      => self::merge_event( $open['event'], $event ),
				'updated_at' => self::date( $now ),
			);
			if ( self::FAILED === $open['status'] ) {
				// A new change of an order that had failed: start again with fresh tries.
				$data += array(
					'status'     => self::PENDING,
					'attempts'   => 0,
					'last_error' => '',
					'next_try'   => self::date( $now + self::DEBOUNCE ),
				);
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, never cached.
			$wpdb->update( self::table(), $data, array( 'id' => (int) $open['id'] ) );
			return (int) $open['id'];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own queue table.
		$wpdb->insert(
			self::table(),
			array(
				'order_id'   => $order_id,
				'event'      => $event,
				'status'     => self::PENDING,
				'attempts'   => 0,
				'next_try'   => self::date( $now + self::DEBOUNCE ),
				'created_at' => self::date( $now ),
				'updated_at' => self::date( $now ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * The event name kept when two events are merged: the creation stays visible, a trash wins over the rest,
	 * otherwise the latest one.
	 *
	 * @param string $queued Event already queued.
	 * @param string $next   New event.
	 * @return string
	 */
	public static function merge_event( $queued, $next ) {
		if ( 'trashed' === $next || ( 'trashed' === $queued && 'status' !== $next ) ) {
			return 'trashed';
		}
		if ( 'created' === $queued && in_array( $next, array( 'edited', 'status' ), true ) ) {
			return 'created';
		}
		return $next;
	}

	/**
	 * The open (pending or failed) row of an order.
	 *
	 * @param int $order_id Order.
	 * @return array|null
	 */
	public static function open_row( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d AND status IN (%s, %s) ORDER BY id DESC LIMIT 1', self::table(), $order_id, self::PENDING, self::FAILED ), ARRAY_A );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Takes the due rows for one send: marks them "sending" with a claim token so that two runs never send the
	 * same row.
	 *
	 * @param int $limit Maximum rows.
	 * @return array[] Rows.
	 */
	public static function claim_due( $limit ) {
		global $wpdb;
		$now   = self::time();
		$table = self::table();
		// A run that died left rows in "sending": give them back.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, never cached.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, claim = %s WHERE status = %s AND updated_at < %s', $table, self::PENDING, '', self::SENDING, self::date( $now - self::STALE_CLAIM ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, never cached.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE status = %s AND next_try <= %s ORDER BY next_try ASC, id ASC LIMIT %d', $table, self::PENDING, self::date( $now ), max( 1, (int) $limit ) ) );
		if ( ! $ids ) {
			return array();
		}
		$ids   = array_map( 'intval', $ids );
		$token = bin2hex( random_bytes( 16 ) );
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in only holds %d placeholders, one per id.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, claim = %s, updated_at = %s WHERE status = %s AND id IN ({$in})", array_merge( array( $table, self::SENDING, $token, self::date( $now ), self::PENDING ), $ids ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, never cached.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE claim = %s AND status = %s ORDER BY id ASC', $table, $token, self::SENDING ), ARRAY_A );
	}

	/**
	 * The sheet confirmed the row.
	 *
	 * @param int    $id   Row.
	 * @param string $hash Hash of what was sent.
	 */
	public static function mark_sent( $id, $hash = '' ) {
		self::set(
			$id,
			array(
				'status'       => self::SENT,
				'payload_hash' => (string) $hash,
				'last_error'   => '',
				'claim'        => '',
			)
		);
	}

	/**
	 * Nothing to send (the order no longer exists, or nothing changed since the last confirmed send).
	 *
	 * @param int    $id     Row.
	 * @param string $reason Why.
	 * @param string $hash   Hash.
	 */
	public static function mark_skipped( $id, $reason, $hash = '' ) {
		self::set(
			$id,
			array(
				'status'       => self::SKIPPED,
				'last_error'   => self::short( $reason ),
				'payload_hash' => (string) $hash,
				'claim'        => '',
			)
		);
	}

	/**
	 * A try failed: back to pending with the back-off delay, or failed after the last try. Never deleted.
	 *
	 * @param array  $row   Row as claimed.
	 * @param string $error What went wrong.
	 * @return string New status.
	 */
	public static function mark_retry( array $row, $error ) {
		$attempts = (int) $row['attempts'] + 1;
		$retry    = Takeos_Backoff::should_retry( $attempts );
		self::set(
			$row['id'],
			array(
				'status'     => $retry ? self::PENDING : self::FAILED,
				'attempts'   => $attempts,
				'next_try'   => self::date( self::time() + ( $retry ? Takeos_Backoff::delay( $attempts ) : 0 ) ),
				'last_error' => self::short( $error ),
				'claim'      => '',
			)
		);
		return $retry ? self::PENDING : self::FAILED;
	}

	/**
	 * "Resend": a failed row gets new tries, now.
	 *
	 * @param int $id Row.
	 * @return bool Whether the row was failed and is now pending.
	 */
	public static function resend( $id ) {
		$row = self::get( $id );
		if ( ! $row || self::FAILED !== $row['status'] ) {
			return false;
		}
		self::set(
			$id,
			array(
				'status'   => self::PENDING,
				'attempts' => 0,
				'event'    => 'resend',
				'next_try' => self::date( self::time() ),
			)
		);
		return true;
	}

	/**
	 * "Resend all failed".
	 *
	 * @return int Rows put back.
	 */
	public static function resend_all_failed() {
		global $wpdb;
		$now = self::date( self::time() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, never cached.
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, attempts = 0, event = %s, next_try = %s, updated_at = %s WHERE status = %s', self::table(), self::PENDING, 'resend', $now, $now, self::FAILED ) );
	}

	/**
	 * One row.
	 *
	 * @param int $id Row.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), (int) $id ), ARRAY_A );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Hash of the last row of an order the sheet confirmed.
	 *
	 * @param int $order_id Order.
	 * @return string
	 */
	public static function last_sent_hash( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, never cached.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT payload_hash FROM %i WHERE order_id = %d AND status IN (%s, %s) AND payload_hash <> %s ORDER BY id DESC LIMIT 1', self::table(), (int) $order_id, self::SENT, self::SKIPPED, '' ) );
	}

	/**
	 * Number of rows by state.
	 *
	 * @return array<string, int>
	 */
	public static function counts() {
		global $wpdb;
		$out = array_fill_keys( array( self::PENDING, self::SENDING, self::SENT, self::FAILED, self::SKIPPED ), 0 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, live counts.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', self::table() ), ARRAY_A ) as $r ) {
			$out[ $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Rows for the log, newest first.
	 *
	 * @param string $status '' for all.
	 * @param int    $limit  Rows.
	 * @param int    $offset Offset.
	 * @return array[]
	 */
	public static function rows( $status = '', $limit = 50, $offset = 0 ) {
		global $wpdb;
		if ( '' !== $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, live view.
			return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d', self::table(), $status, (int) $limit, (int) $offset ), ARRAY_A );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, live view.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', self::table(), (int) $limit, (int) $offset ), ARRAY_A );
	}

	/**
	 * When the next pending row is due (Unix time), or 0 when nothing waits.
	 *
	 * @return int
	 */
	public static function next_due() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, never cached.
		$next = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(next_try) FROM %i WHERE status = %s', self::table(), self::PENDING ) );
		return $next ? (int) strtotime( $next . ' UTC' ) : 0;
	}

	/**
	 * Removes confirmed rows older than a number of days (the log keeps the failures).
	 *
	 * @param int $days Days.
	 * @return int Rows removed.
	 */
	public static function purge( $days = 30 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE status IN (%s, %s) AND updated_at < %s', self::table(), self::SENT, self::SKIPPED, self::date( self::time() - DAY_IN_SECONDS * max( 1, (int) $days ) ) ) );
	}

	/**
	 * Updates a row.
	 *
	 * @param int   $id   Row.
	 * @param array $data Columns.
	 */
	private static function set( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = self::date( self::time() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own queue table, never cached.
		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * Error text for the table (255 characters).
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function short( $s ) {
		$s = sanitize_text_field( (string) $s );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, 250 ) : substr( $s, 0, 250 );
	}
}
