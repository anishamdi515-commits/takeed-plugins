<?php
/**
 * Small activity log.
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the last 500 events (what the plugin did, or would have done in test mode). Customers are shown masked:
 * a phone number keeps its first three and last three digits, an e-mail address keeps its first letter and its domain.
 */
final class TAKRG_Log {

	const MAX = 500;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'takrg_log';
	}

	/**
	 * Creates or updates the table (dbDelta).
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  event varchar(20) NOT NULL DEFAULT '',
  action varchar(10) NOT NULL DEFAULT '',
  who varchar(60) NOT NULL DEFAULT '',
  refusals int(11) NOT NULL DEFAULT 0,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  detail varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY created_at (created_at)
) {$charset};"
		);
	}

	/**
	 * Masks a customer for display.
	 *
	 * @param string $phone Normalised phone or ''.
	 * @param string $email Normalised e-mail or ''.
	 * @return string
	 */
	public static function mask( $phone, $email ) {
		if ( '' !== $phone ) {
			return strlen( $phone ) > 6 ? '+' . substr( $phone, 0, 3 ) . '***' . substr( $phone, -3 ) : '***';
		}
		if ( '' !== $email && false !== strpos( $email, '@' ) ) {
			list( $local, $domain ) = explode( '@', $email, 2 );
			return substr( $local, 0, 1 ) . '***@' . $domain;
		}
		return '';
	}

	/**
	 * Adds one event. Never throws: logging must not break a checkout.
	 *
	 * @param string $event    tagged | would_apply | applied | breaker | error.
	 * @param array  $data     Keys: action, who, refusals, order_id, detail.
	 */
	public static function add( $event, array $data = array() ) {
		global $wpdb;
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Our own table.
			$wpdb->insert(
				self::table(),
				array(
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
					'event'      => substr( sanitize_key( $event ), 0, 20 ),
					'action'     => isset( $data['action'] ) ? substr( sanitize_key( $data['action'] ), 0, 10 ) : '',
					'who'        => isset( $data['who'] ) ? substr( sanitize_text_field( $data['who'] ), 0, 60 ) : '',
					'refusals'   => isset( $data['refusals'] ) ? absint( $data['refusals'] ) : 0,
					'order_id'   => isset( $data['order_id'] ) ? absint( $data['order_id'] ) : 0,
					'detail'     => isset( $data['detail'] ) ? substr( sanitize_text_field( $data['detail'] ), 0, 190 ) : '',
				),
				array( '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
			);
			$last = (int) $wpdb->insert_id;
			if ( $last > self::MAX ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id <= %d', self::table(), $last - self::MAX ) );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Latest events.
	 *
	 * @param int $limit Maximum rows.
	 * @return array[]
	 */
	public static function all( $limit = 50 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', self::table(), absint( $limit ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Deletes events older than a date (retention).
	 *
	 * @param string $before UTC datetime.
	 */
	public static function purge_before( $before ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::table(), $before ) );
	}

	/**
	 * Drops the table (uninstall).
	 */
	public static function drop() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall removes our own table.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) );
	}
}
