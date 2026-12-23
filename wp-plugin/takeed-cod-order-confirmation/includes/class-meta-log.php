<?php
/**
 * Meta Signal event table: the queue state and the diagnostics log. No personal data is stored in it.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * One row per event. The UNIQUE claim_key is the atomic "once per order" lock (order:event), so two overlapping
 * requests, a status that flips back and forth or a buyer who replies twice can never queue the same event twice.
 */
class Meta_Log {
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the event queue is our own table: there is no WordPress API for it, and reads must never be cached.

	const DB_VERSION = '2';
	const OPT_DB     = 'codcw_meta_db';
	const TABLE      = 'codcw_meta_events';
	/** Rows kept (the panel shows the newest 200). */
	const KEEP = 1000;
	const SHOW = 200;

	const STATUS_QUEUED  = 'queued';
	const STATUS_RETRY   = 'retry';
	const STATUS_SENT    = 'sent';
	const STATUS_FAILED  = 'failed';
	const STATUS_SKIPPED = 'skipped';
	const STATUS_TOO_OLD = 'too_old';

	/** Statuses that never change again. */
	const FINAL = array( self::STATUS_SENT, self::STATUS_FAILED, self::STATUS_SKIPPED, self::STATUS_TOO_OLD );

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Create or update the table (dbDelta). Cheap when the stored version is current.
	 */
	public static function install() {
		if ( self::DB_VERSION === get_option( self::OPT_DB ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  claim_key varchar(64) NOT NULL,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  event_name varchar(40) NOT NULL,
  stage varchar(20) NOT NULL DEFAULT '',
  status varchar(12) NOT NULL DEFAULT 'queued',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  event_id varchar(100) NOT NULL DEFAULT '',
  event_time bigint(20) unsigned NOT NULL DEFAULT 0,
  summary varchar(255) NOT NULL DEFAULT '',
  reason varchar(24) NOT NULL DEFAULT '',
  created_at bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY claim_key (claim_key)
) {$charset};"
		);
		update_option( self::OPT_DB, self::DB_VERSION, false );
	}

	/**
	 * Claim "this event for this order". Returns the new row ID, or 0 when the event was already claimed (never twice).
	 *
	 * @param int    $order_id   Order ID (0 for a test event).
	 * @param string $event_name Event name.
	 * @param string $stage      placed | confirmed | delivered | test.
	 * @param string $event_id   Event ID.
	 * @param int    $event_time Unix time the event happened.
	 * @param string $status     Initial status (queued, or skipped when it is recorded but not sent).
	 * @param string $summary    Reason / response summary.
	 * @param string $key        Claim key; defaults to "order:event".
	 * @param string $reason     Machine reason of a skip (shown as a short phrase in the panel).
	 * @return int
	 */
	public function claim( $order_id, $event_name, $stage, $event_id, $event_time, $status = self::STATUS_QUEUED, $summary = '', $key = '', $reason = '' ) {
		global $wpdb;
		self::install();
		$now = time();
		$key = '' === $key ? (int) $order_id . ':' . $event_name : $key;
		$was = $wpdb->suppress_errors( true ); // A duplicate key is the expected "already claimed" answer.
		$ok  = $wpdb->insert(
			self::table(),
			array(
				'claim_key'  => $key,
				'order_id'   => (int) $order_id,
				'event_name' => (string) $event_name,
				'stage'      => (string) $stage,
				'status'     => (string) $status,
				'attempts'   => 0,
				'event_id'   => (string) $event_id,
				'event_time' => (int) $event_time,
				'summary'    => self::clip( $summary ),
				'reason'     => substr( sanitize_key( $reason ), 0, 24 ),
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$wpdb->suppress_errors( $was );
		if ( ! $ok ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		if ( 0 === $id % 25 ) {
			$this->prune();
		}
		return $id;
	}

	/**
	 * One row.
	 *
	 * @param int $id Row ID.
	 * @return array|null
	 */
	public function get( $id ) {
		global $wpdb;
		self::install();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), (int) $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The row of an order's event, if it was ever claimed.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $event_name Event name.
	 * @return array|null
	 */
	public function find( $order_id, $event_name ) {
		global $wpdb;
		self::install();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE claim_key = %s', self::table(), (int) $order_id . ':' . $event_name ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Change a row.
	 *
	 * @param int   $id     Row ID.
	 * @param array $fields status, attempts, summary, reason, event_time.
	 */
	public function update( $id, array $fields ) {
		global $wpdb;
		self::install();
		$set = array( 'updated_at' => time() );
		foreach ( array( 'status', 'attempts', 'event_time' ) as $key ) {
			if ( isset( $fields[ $key ] ) ) {
				$set[ $key ] = 'status' === $key ? (string) $fields[ $key ] : (int) $fields[ $key ];
			}
		}
		if ( isset( $fields['summary'] ) ) {
			$set['summary'] = self::clip( $fields['summary'] );
		}
		if ( isset( $fields['reason'] ) ) {
			$set['reason'] = substr( sanitize_key( $fields['reason'] ), 0, 24 );
		}
		$wpdb->update( self::table(), $set, array( 'id' => (int) $id ) );
	}

	/**
	 * Newest events first.
	 *
	 * @param int $limit How many.
	 * @return array[]
	 */
	public function recent( $limit = self::SHOW ) {
		global $wpdb;
		self::install();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', self::table(), (int) $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Delete the oldest rows beyond KEEP.
	 */
	public function prune() {
		global $wpdb;
		$cut = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', self::table(), self::KEEP ) );
		if ( $cut ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id <= %d', self::table(), (int) $cut ) );
		}
	}

	/**
	 * Keep the summary short, on one line and free of markup.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function clip( $text ) {
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $text ) ) );
		return mb_strlen( $text ) > 240 ? mb_substr( $text, 0, 237 ) . '...' : $text;
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery
}
