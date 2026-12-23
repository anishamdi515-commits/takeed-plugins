<?php
/**
 * Refusal records (own database table).
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Data access for the refusal table. Every query is prepared; the table is our own and is
 * not cached because the checkout must always see the latest refusals.
 */
final class TAKRG_Store {

	const DB_VERSION_OPTION = 'takrg_db_version';
	const DB_VERSION        = '2';

	/**
	 * Table name with the site prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'takrg_refusals';
	}

	/**
	 * Creates or updates the table (dbDelta) and remembers the schema version.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  phone varchar(20) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  source varchar(20) NOT NULL DEFAULT 'order',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY phone (phone),
  KEY email (email),
  KEY order_id (order_id)
) {$charset};"
		);
		TAKRG_Rules::install();
		TAKRG_Log::install();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Deletes records older than a number of months (retention). 0 keeps everything.
	 *
	 * @param int $months Months to keep.
	 */
	public static function purge_older_than( $months ) {
		global $wpdb;
		$months = absint( $months );
		if ( $months < 1 ) {
			return;
		}
		$before = gmdate( 'Y-m-d H:i:s', time() - $months * 30 * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::table(), $before ) );
		TAKRG_Log::purge_before( $before );
	}

	/**
	 * Adds one refusal record. At most one record per order.
	 *
	 * @param string $phone    Normalised phone ('' if unknown).
	 * @param string $email    Normalised e-mail ('' if unknown).
	 * @param int    $order_id Order id, 0 for manual, imported or external signals.
	 * @param string $source   order | manual | import | any short key from other plugins.
	 * @return int Record id, or 0 when nothing was stored.
	 */
	public static function add( $phone, $email, $order_id = 0, $source = 'order' ) {
		global $wpdb;
		$phone    = preg_replace( '/\D/', '', (string) $phone );
		$email    = TAKRG_Phone::normalize_email( $email );
		$order_id = absint( $order_id );
		if ( '' === $phone && '' === $email ) {
			return 0;
		}
		if ( $order_id && self::exists_for_order( $order_id ) ) {
			return 0;
		}
		$row = array(
			'phone'      => substr( $phone, 0, 20 ),
			'email'      => substr( $email, 0, 190 ),
			'order_id'   => $order_id,
			'source'     => substr( sanitize_key( $source ), 0, 20 ),
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Our own table.
		if ( ! $wpdb->insert( self::table(), $row, array( '%s', '%s', '%d', '%s', '%s' ) ) ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		do_action( 'takrg_refusal_recorded', $id, $row );
		return $id;
	}

	/**
	 * Whether an order already has a record.
	 *
	 * @param int $order_id Order id.
	 * @return bool
	 */
	public static function exists_for_order( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table; the checkout needs live data.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE order_id = %d LIMIT 1', self::table(), absint( $order_id ) ) );
	}

	/**
	 * Removes the record of an order that left a counted status (a mistake that was corrected).
	 *
	 * @param int $order_id Order id.
	 */
	public static function remove_for_order( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$wpdb->delete( self::table(), array( 'order_id' => absint( $order_id ) ), array( '%d' ) );
	}

	/**
	 * Deletes one record.
	 *
	 * @param int $id Record id.
	 */
	public static function delete( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$wpdb->delete( self::table(), array( 'id' => absint( $id ) ), array( '%d' ) );
	}

	/**
	 * Deletes every record of a phone number or an e-mail.
	 *
	 * @param string $phone Normalised phone or ''.
	 * @param string $email Normalised e-mail or ''.
	 * @return int Rows removed.
	 */
	public static function delete_by_identity( $phone, $email ) {
		$removed = 0;
		global $wpdb;
		if ( '' !== $phone ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
			$removed += (int) $wpdb->delete( self::table(), array( 'phone' => $phone ), array( '%s' ) );
		}
		if ( '' !== $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
			$removed += (int) $wpdb->delete( self::table(), array( 'email' => $email ), array( '%s' ) );
		}
		return $removed;
	}

	/**
	 * Number of refusal records for a phone number and/or an e-mail (a record that matches both counts once).
	 *
	 * @param string $phone Normalised phone or ''.
	 * @param string $email Normalised e-mail or ''.
	 * @return int
	 */
	public static function count( $phone, $email ) {
		global $wpdb;
		$count = 0;
		if ( '' !== $phone || '' !== $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table; the checkout needs live data.
			$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE (phone <> '' AND phone = %s) OR (email <> '' AND email = %s)", self::table(), $phone, $email ) );
		}
		/**
		 * Lets other plugins (for example Takeed confirmation results) add their own signals to the count.
		 *
		 * @param int    $count Refusals stored here.
		 * @param string $phone Normalised phone.
		 * @param string $email Normalised e-mail.
		 */
		return max( 0, (int) apply_filters( 'takrg_refusal_count', $count, $phone, $email ) );
	}

	/**
	 * A page of records, newest first.
	 *
	 * @param int $limit  Page size.
	 * @param int $offset Offset.
	 * @return array[]
	 */
	public static function all( $limit = 50, $offset = 0 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', self::table(), absint( $limit ), absint( $offset ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Total number of records.
	 *
	 * @return int
	 */
	public static function total() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
	}

	/**
	 * Whether an identical import row (same phone and e-mail, no order) already exists.
	 *
	 * @param string $phone Normalised phone.
	 * @param string $email Normalised e-mail.
	 * @return bool
	 */
	public static function import_exists( $phone, $email ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE source = 'import' AND phone = %s AND email = %s LIMIT 1", self::table(), $phone, $email ) );
	}

	/**
	 * Records that belong to one person: those with the e-mail, or with one of the phones.
	 *
	 * @param string   $email  Normalised e-mail or ''.
	 * @param string[] $phones Normalised phones.
	 * @param int      $limit  Page size (-1 for all).
	 * @param int      $offset Offset.
	 * @return array[]
	 */
	public static function for_person( $email, array $phones, $limit = -1, $offset = 0 ) {
		global $wpdb;
		$found = array();
		if ( '' !== $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
			$found = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s', self::table(), $email ), ARRAY_A );
		}
		foreach ( array_unique( array_filter( $phones ) ) as $phone ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
			$found = array_merge( $found, (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE phone = %s', self::table(), $phone ), ARRAY_A ) );
		}
		$rows = array();
		foreach ( $found as $row ) {
			$rows[ (int) $row['id'] ] = $row;
		}
		ksort( $rows );
		$rows = array_values( $rows );
		return $limit > 0 ? array_slice( $rows, absint( $offset ), absint( $limit ) ) : $rows;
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
