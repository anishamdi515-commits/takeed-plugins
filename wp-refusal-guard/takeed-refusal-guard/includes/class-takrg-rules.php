<?php
/**
 * Allow-list and block-list rules (exact values and wildcard patterns).
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rules entered by hand. An "allow" rule means: never act on this customer. A "block" rule means: treat this
 * customer as having reached the refusal threshold. A value may contain "*" (for example *@example.com, or a phone
 * prefix such as +21620*).
 */
final class TAKRG_Rules {

	const ALLOW = 'allow';
	const BLOCK = 'block';

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'takrg_rules';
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
  type varchar(5) NOT NULL DEFAULT 'allow',
  kind varchar(5) NOT NULL DEFAULT 'email',
  value varchar(190) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY lookup (type,kind,value)
) {$charset};"
		);
	}

	/**
	 * Reads what the admin typed: array( kind, value ) or null when it is not usable.
	 *
	 * @param string $raw     Typed value.
	 * @param string $country Country for phone numbers without a code.
	 * @return array|null
	 */
	public static function parse( $raw, $country = 'TN' ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return null;
		}
		if ( false !== strpos( $raw, '@' ) || 0 === strpos( $raw, '*' ) ) { // E-mail or e-mail pattern.
			$value = strtolower( preg_replace( '/\s+/', '', $raw ) );
			$value = preg_replace( '/\*+/', '*', $value );
			if ( '*' === $value || ( false === strpos( $value, '@' ) && false === strpos( $value, '.' ) ) ) {
				return null;
			}
			if ( false === strpos( $value, '*' ) && ! is_email( $value ) ) {
				return null;
			}
			return array( 'email', substr( $value, 0, 190 ) );
		}
		if ( '*' === substr( $raw, -1 ) ) { // Phone prefix: must be international, e.g. +21620*.
			if ( ! preg_match( '/^(\+|00)/', $raw ) ) {
				return null;
			}
			$digits = preg_replace( '/\D/', '', preg_replace( '/^00/', '', $raw ) );
			return strlen( $digits ) >= 4 ? array( 'phone', $digits . '*' ) : null;
		}
		$phone = TAKRG_Phone::normalize( $raw, $country );
		return '' !== $phone ? array( 'phone', $phone ) : null;
	}

	/**
	 * Adds a rule.
	 *
	 * @param string $type    allow | block.
	 * @param string $raw     Typed value.
	 * @param string $country Country for phone numbers without a code.
	 * @return int Rule id, 0 when the value is not usable or already exists.
	 */
	public static function add( $type, $raw, $country = 'TN' ) {
		global $wpdb;
		$parsed = self::parse( $raw, $country );
		if ( ! $parsed || ! in_array( $type, array( self::ALLOW, self::BLOCK ), true ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE type = %s AND kind = %s AND value = %s LIMIT 1', self::table(), $type, $parsed[0], $parsed[1] ) ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Our own table.
		$wpdb->insert(
			self::table(),
			array(
				'type'       => $type,
				'kind'       => $parsed[0],
				'value'      => $parsed[1],
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Deletes a rule.
	 *
	 * @param int $id Rule id.
	 */
	public static function delete( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$wpdb->delete( self::table(), array( 'id' => absint( $id ) ), array( '%d' ) );
	}

	/**
	 * Deletes the exact rules of a person (privacy eraser).
	 *
	 * @param string   $email  Normalised e-mail or ''.
	 * @param string[] $phones Normalised phones.
	 * @return int Rows removed.
	 */
	public static function delete_exact( $email, array $phones ) {
		global $wpdb;
		$removed = 0;
		$values  = array_filter( array_merge( array( $email ), $phones ) );
		foreach ( $values as $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
			$removed += (int) $wpdb->delete( self::table(), array( 'value' => $value ), array( '%s' ) );
		}
		return $removed;
	}

	/**
	 * Exact rules of a person (privacy exporter).
	 *
	 * @param string   $email  Normalised e-mail or ''.
	 * @param string[] $phones Normalised phones.
	 * @return array[]
	 */
	public static function for_person( $email, array $phones ) {
		global $wpdb;
		$rows   = array();
		$values = array_unique( array_filter( array_merge( array( $email ), $phones ) ) );
		foreach ( $values as $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
			$found = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE value = %s ORDER BY id ASC', self::table(), $value ), ARRAY_A );
			$rows  = array_merge( $rows, (array) $found );
		}
		return $rows;
	}

	/**
	 * All rules, newest first.
	 *
	 * @param int $limit Maximum rows.
	 * @return array[]
	 */
	public static function all( $limit = 200 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', self::table(), absint( $limit ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Whether a wildcard pattern matches a value.
	 *
	 * @param string $pattern Pattern with "*".
	 * @param string $value   Value.
	 * @return bool
	 */
	public static function pattern_matches( $pattern, $value ) {
		$regex = '/^' . str_replace( '\*', '.*', preg_quote( $pattern, '/' ) ) . '$/';
		return 1 === preg_match( $regex, $value );
	}

	/**
	 * Whether a customer matches a rule of that type (exact value or pattern).
	 *
	 * @param string $type  allow | block.
	 * @param string $phone Normalised phone or ''.
	 * @param string $email Normalised e-mail or ''.
	 * @return bool
	 */
	public static function matches( $type, $phone, $email ) {
		global $wpdb;
		foreach ( array(
			'phone' => $phone,
			'email' => $email,
		) as $kind => $value ) {
			if ( '' === $value ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table; the checkout needs live data.
			if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE type = %s AND kind = %s AND value = %s LIMIT 1', self::table(), $type, $kind, $value ) ) ) {
				return true;
			}
			// Patterns are few: read the rules of this kind and test the wildcard ones here (no SQL LIKE wildcards).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
			$patterns = $wpdb->get_col( $wpdb->prepare( 'SELECT value FROM %i WHERE type = %s AND kind = %s ORDER BY id DESC LIMIT 1000', self::table(), $type, $kind ) );
			foreach ( (array) $patterns as $pattern ) {
				if ( false !== strpos( $pattern, '*' ) && self::pattern_matches( $pattern, $value ) ) {
					return true;
				}
			}
		}
		return false;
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
