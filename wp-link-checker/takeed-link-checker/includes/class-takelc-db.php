<?php
/**
 * Database: two small tables.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Data access. Every query is prepared. The tables are our own and are read live (a scan must see the latest state).
 */
final class TAKELC_DB {

	const VERSION_OPTION = 'takelc_db_version';
	const VERSION        = '1';

	/**
	 * Links table name.
	 *
	 * @return string
	 */
	public static function links() {
		global $wpdb;
		return $wpdb->prefix . 'takelc_links';
	}

	/**
	 * Instances table name.
	 *
	 * @return string
	 */
	public static function instances() {
		global $wpdb;
		return $wpdb->prefix . 'takelc_instances';
	}

	/**
	 * Creates the tables of the current site (dbDelta, once; no ALTER loops).
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$links     = self::links();
		$instances = self::instances();
		$charset   = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$links} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url_hash char(32) NOT NULL,
  url text NOT NULL,
  host varchar(190) NOT NULL DEFAULT '',
  is_internal tinyint(1) NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'new',
  ignored tinyint(1) NOT NULL DEFAULT 0,
  http_code smallint(6) NOT NULL DEFAULT 0,
  reason varchar(40) NOT NULL DEFAULT '',
  final_url text NULL,
  redirects tinyint(3) unsigned NOT NULL DEFAULT 0,
  fail_days tinyint(3) unsigned NOT NULL DEFAULT 0,
  last_fail_day date NULL,
  check_count int(10) unsigned NOT NULL DEFAULT 0,
  first_seen datetime NOT NULL,
  last_checked datetime NULL,
  next_check datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  KEY due (ignored,next_check),
  KEY status (status,ignored)
) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$instances} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  link_id bigint(20) unsigned NOT NULL,
  source_type varchar(10) NOT NULL DEFAULT 'post',
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  source_ref varchar(60) NOT NULL DEFAULT '',
  kind varchar(4) NOT NULL DEFAULT 'a',
  anchor varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY link_id (link_id),
  KEY source (source_type,source_id)
) {$charset};"
		);
		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/**
	 * MySQL datetime (UTC) of a timestamp.
	 *
	 * @param int $ts Timestamp.
	 * @return string
	 */
	public static function dt( $ts ) {
		return gmdate( 'Y-m-d H:i:s', (int) $ts );
	}

	/**
	 * Finds or creates the row of a normalised URL.
	 *
	 * @param string $url Normalised URL.
	 * @param int    $now Timestamp.
	 * @return int Link id.
	 */
	public static function upsert_link( $url, $now ) {
		global $wpdb;
		$hash = TAKELC_Url::hash( $url );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url_hash = %s', self::links(), $hash ) );
		if ( $id ) {
			return $id;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Our own table.
		$wpdb->insert(
			self::links(),
			array(
				'url_hash'    => $hash,
				'url'         => $url,
				'host'        => substr( TAKELC_Url::host( $url ), 0, 190 ),
				'is_internal' => TAKELC_Url::is_internal( $url, home_url() ) ? 1 : 0,
				'status'      => 'new',
				'first_seen'  => self::dt( $now ),
				'next_check'  => '1970-01-01 00:00:01', // A new link is due at once.
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
		if ( $wpdb->insert_id ) {
			return (int) $wpdb->insert_id;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table (a parallel request created it first).
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url_hash = %s', self::links(), $hash ) );
	}

	/**
	 * Replaces the links found in one place (a post, a menu item, a widget).
	 *
	 * @param string $type  post | menu | widget.
	 * @param int    $id    Post or menu item id (0 for widgets).
	 * @param string $ref   Extra reference (widget option and key).
	 * @param array  $found Each: array( url (normalised), kind (a|img), anchor ).
	 * @param int    $now   Timestamp.
	 */
	public static function sync_instances( $type, $id, $ref, array $found, $now ) {
		global $wpdb;
		self::delete_instances( $type, $id, $ref );
		$seen    = array();
		$exclude = TAKELC_Settings::get( 'skip' );
		foreach ( array_slice( $found, 0, 300 ) as $f ) {
			$key = $f[0] . '|' . $f[1];
			if ( isset( $seen[ $key ] ) || TAKELC_Url::is_excluded( $f[0], $exclude ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$link_id      = self::upsert_link( $f[0], $now );
			if ( ! $link_id ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Our own table.
			$wpdb->insert(
				self::instances(),
				array(
					'link_id'     => $link_id,
					'source_type' => $type,
					'source_id'   => absint( $id ),
					'source_ref'  => substr( (string) $ref, 0, 60 ),
					'kind'        => $f[1],
					'anchor'      => mb_substr( (string) $f[2], 0, 190 ),
				),
				array( '%d', '%s', '%d', '%s', '%s', '%s' )
			);
		}
	}

	/**
	 * Removes the links recorded for one place.
	 *
	 * @param string $type post | menu | widget.
	 * @param int    $id   Id.
	 * @param string $ref  Reference ('' = all references of that id).
	 */
	public static function delete_instances( $type, $id, $ref = '' ) {
		global $wpdb;
		if ( '' === $ref ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_type = %s AND source_id = %d', self::instances(), $type, absint( $id ) ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_type = %s AND source_id = %d AND source_ref = %s', self::instances(), $type, absint( $id ), $ref ) );
		}
	}

	/**
	 * Removes links that no place uses any more.
	 */
	public static function cleanup_orphans() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own tables.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id NOT IN ( SELECT link_id FROM %i )', self::links(), self::instances() ) );
	}

	/**
	 * Links due for a check (oldest first) that are still used somewhere.
	 *
	 * @param int $now   Timestamp.
	 * @param int $limit Maximum rows.
	 * @return array[]
	 */
	public static function due( $now, $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own tables.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT l.* FROM %i l WHERE l.ignored = 0 AND l.next_check <= %s AND EXISTS ( SELECT 1 FROM %i i WHERE i.link_id = l.id ) ORDER BY l.next_check ASC LIMIT %d', self::links(), self::dt( $now ), self::instances(), absint( $limit ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * How many links are due now.
	 *
	 * @param int $now Timestamp.
	 * @return int
	 */
	public static function count_due( $now ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ignored = 0 AND next_check <= %s', self::links(), self::dt( $now ) ) );
	}

	/**
	 * Stores the result of a check.
	 *
	 * @param int   $id   Link id.
	 * @param array $cols Columns (status, fail_days, last_fail_day, next_check (timestamp), check_count, http_code, reason, final_url, redirects, last_checked (timestamp)).
	 */
	public static function update_link( $id, array $cols ) {
		global $wpdb;
		$data   = array();
		$format = array();
		foreach ( $cols as $k => $v ) {
			if ( 'next_check' === $k || 'last_checked' === $k ) {
				$v = self::dt( $v );
			}
			if ( 'last_fail_day' === $k && '' === $v ) {
				$v = null;
			}
			$data[ $k ] = $v;
			$format[]   = in_array( $k, array( 'fail_days', 'check_count', 'http_code', 'redirects', 'ignored' ), true ) ? '%d' : '%s';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$wpdb->update( self::links(), $data, array( 'id' => absint( $id ) ), $format, array( '%d' ) );
	}

	/**
	 * One link row.
	 *
	 * @param int $id Link id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::links(), absint( $id ) ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Places that use a link.
	 *
	 * @param int $link_id Link id.
	 * @param int $limit   Maximum rows.
	 * @return array[]
	 */
	public static function instances_of( $link_id, $limit = 200 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE link_id = %d ORDER BY id ASC LIMIT %d', self::instances(), absint( $link_id ), absint( $limit ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Counts per tab: broken, redirect, blocked, failing, ok, ignored, all.
	 *
	 * @return int[]
	 */
	public static function counts() {
		global $wpdb;
		$out = array(
			'broken'   => 0,
			'redirect' => 0,
			'blocked'  => 0,
			'failing'  => 0,
			'ok'       => 0,
			'new'      => 0,
			'ignored'  => 0,
			'all'      => 0,
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, ignored, COUNT(*) AS c FROM %i GROUP BY status, ignored', self::links() ), ARRAY_A );
		foreach ( (array) $rows as $r ) {
			$out['all'] += (int) $r['c'];
			if ( (int) $r['ignored'] ) {
				$out['ignored'] += (int) $r['c'];
			} elseif ( isset( $out[ $r['status'] ] ) ) {
				$out[ $r['status'] ] += (int) $r['c'];
			}
		}
		return $out;
	}

	/**
	 * One page of links for a tab.
	 *
	 * @param string $tab    broken | redirects | blocked | all.
	 * @param int    $page   Page, from 1.
	 * @param int    $per    Rows per page.
	 * @return array[]
	 */
	public static function page( $tab, $page, $per ) {
		global $wpdb;
		$offset = max( 0, ( absint( $page ) - 1 ) * absint( $per ) );
		$per    = absint( $per );
		$table  = self::links();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		switch ( $tab ) {
			case 'broken':
				$sql = $wpdb->prepare( "SELECT * FROM %i WHERE status = 'broken' AND ignored = 0 ORDER BY id DESC LIMIT %d OFFSET %d", $table, $per, $offset );
				break;
			case 'redirects':
				$sql = $wpdb->prepare( "SELECT * FROM %i WHERE status = 'redirect' AND ignored = 0 ORDER BY id DESC LIMIT %d OFFSET %d", $table, $per, $offset );
				break;
			case 'blocked':
				$sql = $wpdb->prepare( "SELECT * FROM %i WHERE status = 'blocked' AND ignored = 0 ORDER BY id DESC LIMIT %d OFFSET %d", $table, $per, $offset );
				break;
			default:
				$sql = $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $table, $per, $offset );
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared just above.
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Empties both tables (tests, "reset").
	 */
	public static function truncate() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::instances() ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::links() ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	/**
	 * Drops both tables (uninstall).
	 */
	public static function drop() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::instances() ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::links() ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
	}
}
