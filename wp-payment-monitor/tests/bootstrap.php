<?php
namespace {
/**
 * Minimal WordPress + WooCommerce + Action Scheduler fakes so the plugin can be unit-tested without WordPress.
 * The database is a real SQLite one, and the fake dbDelta() builds the table from the plugin's own CREATE TABLE, so
 * the plugin's actual SQL runs. Orders are fake WC_Order objects; wc_get_orders() filters them like WooCommerce.
 * Nothing leaves the process: wp_mail() only records.
 */

define( 'ABSPATH', __DIR__ . '/fake-wp/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

final class WPStub {
	public static $options      = array();
	public static $actions      = array();
	public static $filters      = array();
	public static $fired        = array();
	public static $did          = array();
	public static $caps         = array();
	public static $orders       = array();
	public static $redirect     = '';
	public static $referer      = '';
	public static $as           = array();
	public static $cron         = array();
	public static $mail         = array();
	public static $mail_ok      = true;
	public static $translations = array();
	public static $wc_calls     = array();
	public static $writes       = array();
	public static $gateways     = array();
	public static $boot         = array();
	public static $enqueued     = array();
	public static $ignore_args  = array();

	public static function reset() {
		self::$options  = array(
			'timezone_string'          => 'UTC',
			'blogname'                 => 'Test Shop',
			'woocommerce_manage_stock' => 'yes',
			'woocommerce_hold_stock_minutes' => '60',
		);
		self::$actions  = self::$filters = self::$fired = self::$orders = self::$as = self::$cron = self::$mail = self::$translations = self::$wc_calls = self::$writes = self::$gateways = self::$enqueued = self::$ignore_args = array();
		self::$did      = array( 'action_scheduler_init' => 1 );
		self::$caps     = array( 'manage_woocommerce' => true );
		self::$redirect = '';
		self::$referer  = '';
		self::$mail_ok  = true;
		$_POST = $_GET = $_REQUEST = array();
	}
}

class WP_Error {}
function is_wp_error( $t ) { return $t instanceof WP_Error; }

class WooCommerce {}

/** A WC_DateTime: only the timestamp matters. */
class Takpm_Fake_Date {
	private $ts;
	public function __construct( $ts ) { $this->ts = (int) $ts; }
	public function getTimestamp() { return $this->ts; }
}

class WC_Abstract_Order {}
/**
 * A fake order. Read-only methods return the data; every method that would change an order records a "write", so
 * the tests can prove the plugin never wrote.
 */
class WC_Order extends WC_Abstract_Order {
	public $id;
	public $d;
	public function __construct( $id = 0, array $d = array() ) {
		$this->id = $id;
		$this->d  = array_merge(
			array(
				'status'         => 'pending',
				'created'        => 1767225600, // 2026-01-01 00:00:00 UTC
				'modified'       => null,
				'paid'           => 0,
				'total'          => '100.00',
				'currency'       => 'USD',
				'payment_method' => 'stripe',
				'payment_title'  => 'Credit card',
				'txn'            => '',
				'refunded'       => '0',
				'created_via'    => 'checkout',
			),
			$d
		);
	}
	public function __call( $name, $args ) {
		if ( preg_match( '/^(set_|add_|update_|delete|save|remove_|payment_complete|cancel)/', $name ) ) {
			WPStub::$writes[] = $name;
			return null;
		}
		throw new BadMethodCallException( $name );
	}
	public function get_id() { return $this->id; }
	public function get_status() { return $this->d['status']; }
	public function get_date_created() { return null === $this->d['created'] ? null : new Takpm_Fake_Date( $this->d['created'] ); }
	public function get_date_modified() { return null === $this->d['modified'] ? null : new Takpm_Fake_Date( $this->d['modified'] ); }
	public function get_date_paid() { return $this->d['paid'] ? new Takpm_Fake_Date( $this->d['paid'] ) : null; }
	public function get_total() { return $this->d['total']; }
	public function get_currency() { return $this->d['currency']; }
	public function get_payment_method() { return $this->d['payment_method']; }
	public function get_payment_method_title() { return $this->d['payment_title']; }
	public function get_transaction_id() { return $this->d['txn']; }
	public function get_total_refunded() { return $this->d['refunded']; }
	public function get_created_via() { return $this->d['created_via']; }
	public function get_edit_order_url() { return 'https://shop.test/wp-admin/admin.php?page=wc-orders&action=edit&id=' . $this->id; }
}
class WC_Order_Refund extends WC_Abstract_Order {}

function wc_get_order( $id ) { return isset( WPStub::$orders[ $id ] ) ? WPStub::$orders[ $id ] : false; }
function wc_get_order_statuses() {
	return array( 'wc-pending' => 'Pending payment', 'wc-processing' => 'Processing', 'wc-on-hold' => 'On hold', 'wc-completed' => 'Completed', 'wc-cancelled' => 'Cancelled', 'wc-refunded' => 'Refunded', 'wc-failed' => 'Failed', 'wc-checkout-draft' => 'Draft' );
}
function wc_get_order_status_name( $s ) {
	$all = wc_get_order_statuses();
	return isset( $all[ 'wc-' . $s ] ) ? $all[ 'wc-' . $s ] : $s;
}

/** "<=ts", ">ts", "a...b", or a bare timestamp, as wc_get_orders() understands them. */
function takpm_fake_date_match( $ts, $expr ) {
	if ( ! $ts ) {
		return false;
	}
	if ( preg_match( '/^(\d+)\.\.\.(\d+)$/', $expr, $m ) ) {
		return $ts >= (int) $m[1] && $ts <= (int) $m[2];
	}
	if ( preg_match( '/^(>=|<=|>|<)(\d+)$/', $expr, $m ) ) {
		$v = (int) $m[2];
		switch ( $m[1] ) {
			case '>=': return $ts >= $v;
			case '<=': return $ts <= $v;
			case '>': return $ts > $v;
			default: return $ts < $v;
		}
	}
	return $ts === (int) $expr;
}

/** Fake query: the arguments the plugin uses, applied to WPStub::$orders. Every call is recorded. */
function wc_get_orders( $args ) {
	WPStub::$wc_calls[] = $args;
	$ids = array();
	foreach ( WPStub::$orders as $id => $o ) {
		if ( ! ( $o instanceof WC_Order ) ) {
			continue; // refunds are not shop orders
		}
		if ( isset( $args['status'] ) && ! in_array( 'wc-' . $o->d['status'], (array) $args['status'], true ) ) {
			continue;
		}
		if ( isset( $args['payment_method'] ) && $o->d['payment_method'] !== $args['payment_method'] ) {
			continue;
		}
		if ( isset( $args['transaction_id'] ) && ! in_array( 'transaction_id', WPStub::$ignore_args, true ) && $o->d['txn'] !== $args['transaction_id'] ) {
			continue;
		}
		if ( isset( $args['exclude'] ) && in_array( $id, (array) $args['exclude'], true ) ) {
			continue;
		}
		if ( isset( $args['date_created'] ) && ! takpm_fake_date_match( (int) $o->d['created'], $args['date_created'] ) ) {
			continue;
		}
		if ( isset( $args['date_paid'] ) && ! takpm_fake_date_match( (int) $o->d['paid'], $args['date_paid'] ) ) {
			continue;
		}
		$ids[] = (int) $id;
	}
	sort( $ids );
	if ( isset( $args['order'] ) && 'DESC' === $args['order'] ) {
		$ids = array_reverse( $ids );
	}
	$total = count( $ids );
	$ids   = array_slice( $ids, isset( $args['offset'] ) ? (int) $args['offset'] : 0, isset( $args['limit'] ) ? (int) $args['limit'] : 10 );
	if ( ! empty( $args['paginate'] ) ) {
		return (object) array( 'orders' => $ids, 'total' => $total, 'max_num_pages' => 1 );
	}
	return $ids;
}

function WC() { return new class() { public function payment_gateways() { return new class() { public function payment_gateways() { return WPStub::$gateways; } }; } }; }

function add_action( $h, $cb, $p = 10, $n = 1 ) { WPStub::$actions[ $h ][] = $cb; return true; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { WPStub::$filters[ $h ][] = $cb; return true; }
function do_action( $h, ...$args ) {
	WPStub::$fired[] = array( $h, $args );
	foreach ( isset( WPStub::$actions[ $h ] ) ? WPStub::$actions[ $h ] : array() as $cb ) {
		$cb( ...$args );
	}
}
function did_action( $h ) { return isset( WPStub::$did[ $h ] ) ? WPStub::$did[ $h ] : 0; }
function apply_filters( $h, $v, ...$args ) {
	foreach ( isset( WPStub::$filters[ $h ] ) ? WPStub::$filters[ $h ] : array() as $cb ) {
		$v = $cb( $v, ...$args );
	}
	return $v;
}
function register_activation_hook() {}
function register_deactivation_hook() {}
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function plugin_basename( $f ) { return basename( dirname( $f ) ) . '/' . basename( $f ); }
function plugins_url( $p, $f ) { return 'https://shop.test/wp-content/plugins/takeed-payment-monitor/' . $p; }
function get_option( $k, $d = false ) { return array_key_exists( $k, WPStub::$options ) ? WPStub::$options[ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { WPStub::$options[ $k ] = $v; return true; }
function delete_option( $k ) { unset( WPStub::$options[ $k ] ); return true; }
function get_bloginfo( $k ) { return 'name' === $k ? get_option( 'blogname', '' ) : ''; }
function wp_specialchars_decode( $s ) { return htmlspecialchars_decode( (string) $s, ENT_QUOTES ); }

function __( $t ) { return isset( WPStub::$translations[ $t ] ) ? WPStub::$translations[ $t ] : $t; }
function _x( $t ) { return __( $t ); }
function _n( $s, $p, $n ) { return 1 === (int) $n ? __( $s ) : __( $p ); }
function esc_html__( $t ) { return htmlspecialchars( __( $t ), ENT_QUOTES ); }
function esc_attr__( $t ) { return htmlspecialchars( __( $t ), ENT_QUOTES ); }
function esc_html_e( $t ) { echo htmlspecialchars( __( $t ), ENT_QUOTES ); }
function esc_attr_e( $t ) { echo htmlspecialchars( __( $t ), ENT_QUOTES ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_url( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( (string) $v ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_email( $e ) { return preg_replace( '/[^a-zA-Z0-9@._+\-]/', '', (string) $e ); }
function is_email( $e ) { return (bool) preg_match( '/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i', (string) $e ) ? $e : false; }
function absint( $n ) { return abs( (int) $n ); }
function current_user_can( $c ) { return ! empty( WPStub::$caps[ $c ] ); }
class Takpm_Die extends Exception {}
function wp_die( $m = '' ) { throw new Takpm_Die( (string) $m ); }
function check_admin_referer( $a ) {
	if ( empty( $_REQUEST['_wpnonce'] ) || 'nonce-' . $a !== $_REQUEST['_wpnonce'] ) {
		throw new Takpm_Die( 'bad nonce' );
	}
	return 1;
}
function wp_nonce_field( $a ) { echo '<input type="hidden" name="_wpnonce" value="nonce-' . $a . '" />'; }
function admin_url( $p = '' ) { return 'https://shop.test/wp-admin/' . $p; }
function add_query_arg( $args, $url, $more = null ) {
	if ( ! is_array( $args ) ) {
		$args = array( $args => $url );
		$url  = $more;
	}
	$q   = array();
	$parts = explode( '?', $url, 2 );
	if ( isset( $parts[1] ) ) {
		parse_str( $parts[1], $q );
	}
	return $parts[0] . '?' . http_build_query( array_merge( $q, $args ) );
}
function remove_query_arg( $key, $url ) {
	$parts = explode( '?', $url, 2 );
	if ( ! isset( $parts[1] ) ) {
		return $url;
	}
	parse_str( $parts[1], $q );
	unset( $q[ $key ] );
	return $parts[0] . ( $q ? '?' . http_build_query( $q ) : '' );
}
function wp_get_referer() { return WPStub::$referer ? WPStub::$referer : false; }
class Takpm_Redirect extends Exception {}
function wp_safe_redirect( $url ) { WPStub::$redirect = $url; throw new Takpm_Redirect( $url ); }
function wp_json_encode( $data, $options = 0, $depth = 512 ) { return json_encode( $data, $options, $depth ); }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, (int) $d, '.', '' ); }
function submit_button( $t = 'Save', $type = 'primary', $name = 'submit', $wrap = true ) { echo '<button type="submit" class="button button-' . $type . '">' . htmlspecialchars( $t ) . '</button>'; }
function checked( $a, $b = true, $echo = true ) { $r = $a === $b ? ' checked="checked"' : ''; if ( $echo ) { echo $r; } return $r; }
function selected( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? ' selected="selected"' : ''; if ( $echo ) { echo $r; } return $r; }
function add_submenu_page() { WPStub::$fired[] = array( 'add_submenu_page', func_get_args() ); return 'woocommerce_page_takpm-monitor'; }
function wp_enqueue_style( $h ) { WPStub::$enqueued[] = $h; }
function add_meta_box() { WPStub::$fired[] = array( 'add_meta_box', func_get_args() ); }
function is_multisite() { return false; }
function wp_clear_scheduled_hook( $h ) { unset( WPStub::$cron[ $h ] ); return 1; }

function wp_timezone() {
	$s = get_option( 'timezone_string' );
	if ( $s ) {
		return new DateTimeZone( $s );
	}
	$off = (float) get_option( 'gmt_offset', 0 );
	$h   = (int) $off;
	return new DateTimeZone( sprintf( '%+03d:%02d', $h, abs( $off - $h ) * 60 ) );
}
function wp_date( $f, $ts = null ) { return ( new DateTimeImmutable( '@' . (int) $ts ) )->setTimezone( wp_timezone() )->format( $f ); }
function human_time_diff( $from, $to = 0 ) {
	$d = abs( (int) $to - (int) $from );
	if ( $d < 3600 ) {
		return max( 1, (int) round( $d / 60 ) ) . ' mins';
	}
	if ( $d < 86400 ) {
		return (int) round( $d / 3600 ) . ' hours';
	}
	return (int) round( $d / 86400 ) . ' days';
}
function wp_mail( $to, $subject, $message ) { WPStub::$mail[] = compact( 'to', 'subject', 'message' ); return WPStub::$mail_ok; }

// Action Scheduler: pending actions only.
function as_schedule_single_action( $t, $hook, $args = array(), $group = '' ) { WPStub::$as[] = array( 'hook' => $hook, 'time' => $t, 'group' => $group, 'args' => $args, 'recurring' => 0 ); return count( WPStub::$as ); }
function as_enqueue_async_action( $hook, $args = array(), $group = '' ) { WPStub::$as[] = array( 'hook' => $hook, 'time' => 0, 'group' => $group, 'args' => $args, 'recurring' => 0 ); return count( WPStub::$as ); }
function as_schedule_recurring_action( $t, $every, $hook, $args = array(), $group = '' ) { WPStub::$as[] = array( 'hook' => $hook, 'time' => $t, 'group' => $group, 'args' => $args, 'recurring' => $every ); return count( WPStub::$as ); }
function as_next_scheduled_action( $hook, $args = null, $group = '' ) {
	$times = array();
	foreach ( WPStub::$as as $a ) {
		if ( $a['hook'] === $hook ) {
			$times[] = $a['time'];
		}
	}
	return $times ? min( $times ) : false;
}
function as_has_scheduled_action( $hook, $args = null, $group = '' ) { return false !== as_next_scheduled_action( $hook ); }
function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) {
	WPStub::$as = array_values( array_filter( WPStub::$as, function ( $a ) use ( $hook ) { return $a['hook'] !== $hook; } ) );
}

/** dbDelta(): translates the MySQL CREATE TABLE of the plugin to SQLite and runs it. */
function dbDelta( $sql ) { // phpcs:ignore
	WPStub::$fired[] = array( 'dbDelta', array( $sql ) );
	if ( ! preg_match( '/CREATE TABLE (\S+) \((.*)\)\s*;?\s*$/s', $sql, $m ) ) {
		throw new RuntimeException( 'dbDelta: no CREATE TABLE' );
	}
	$cols    = array();
	$indexes = array();
	foreach ( preg_split( '/,\s*\n/', trim( $m[2] ) ) as $line ) {
		$line = trim( $line );
		if ( preg_match( '/^PRIMARY KEY/i', $line ) ) {
			continue;
		}
		if ( preg_match( '/^(UNIQUE )?KEY (\w+) \((.+)\)$/i', $line, $k ) ) {
			$indexes[] = 'CREATE ' . ( $k[1] ? 'UNIQUE ' : '' ) . 'INDEX IF NOT EXISTS ' . $m[1] . '_' . $k[2] . ' ON ' . $m[1] . ' (' . $k[3] . ')';
			continue;
		}
		$line = preg_replace( '/^id bigint\(20\) unsigned NOT NULL AUTO_INCREMENT$/i', 'id INTEGER PRIMARY KEY AUTOINCREMENT', $line );
		$line = str_ireplace( ' unsigned', '', $line );
		if ( 'context text NOT NULL' === $line ) {
			$line = "context text NOT NULL DEFAULT ''";
		}
		$cols[] = $line;
	}
	$GLOBALS['wpdb']->pdo->exec( 'CREATE TABLE IF NOT EXISTS ' . $m[1] . ' (' . implode( ', ', $cols ) . ')' );
	foreach ( $indexes as $i ) {
		$GLOBALS['wpdb']->pdo->exec( $i );
	}
}

/** wpdb over SQLite: %s %d %i placeholders, the methods the plugin uses. */
final class WPDB_Fake {
	public $prefix    = 'wp_';
	public $insert_id = 0;
	public $pdo;
	public $queries   = array();
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
	}
	public function get_charset_collate() { return ''; }
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%[sdi]/',
			function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ];
				if ( '%d' === $m[0] ) {
					return (string) (int) $v;
				}
				if ( '%i' === $m[0] ) {
					return '`' . str_replace( '`', '', $v ) . '`';
				}
				return $this->pdo->quote( (string) $v );
			},
			$sql
		);
	}
	private function log( $sql ) { $this->queries[] = $sql; }
	public function get_col( $sql ) { $this->log( $sql ); return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN ); }
	public function get_var( $sql ) {
		$this->log( $sql );
		$r = $this->pdo->query( $sql )->fetchColumn();
		return false === $r ? null : $r;
	}
	public function get_results( $sql, $type = null ) { $this->log( $sql ); return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC ); }
	public function query( $sql ) { $this->log( $sql ); return $this->pdo->exec( $sql ); }
	public function insert( $table, $data ) {
		$cols = implode( ',', array_keys( $data ) );
		$vals = implode( ',', array_map( array( $this->pdo, 'quote' ), array_map( 'strval', array_values( $data ) ) ) );
		$this->log( "INSERT INTO {$table}" );
		$this->pdo->exec( "INSERT INTO {$table} ({$cols}) VALUES ({$vals})" );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return 1;
	}
	public function update( $table, $data, $where ) {
		$set = array();
		foreach ( $data as $k => $v ) {
			$set[] = $k . ' = ' . $this->pdo->quote( (string) $v );
		}
		$c = array();
		foreach ( $where as $k => $v ) {
			$c[] = $k . ' = ' . $this->pdo->quote( (string) $v );
		}
		$this->log( "UPDATE {$table}" );
		return $this->pdo->exec( "UPDATE {$table} SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $c ) );
	}
	public function table_exists( $t ) {
		return (bool) $this->pdo->query( "SELECT name FROM sqlite_master WHERE name = '{$t}'" )->fetchColumn();
	}
	/** Every finding, by id. */
	public function findings() {
		return $this->pdo->query( 'SELECT * FROM wp_takpm_findings ORDER BY id' )->fetchAll( PDO::FETCH_ASSOC );
	}
}
}

namespace Automattic\WooCommerce\Utilities {
	class FeaturesUtil {
		public static $declared = array();
		public static function declare_compatibility( $f, $file, $ok = true ) { self::$declared[ $f ] = $ok; }
	}
}

namespace {
	WPStub::reset();
	$GLOBALS['wpdb'] = new WPDB_Fake();
	require dirname( __DIR__ ) . '/takeed-payment-monitor/takeed-payment-monitor.php';
	WPStub::$boot = WPStub::$actions;
	require __DIR__ . '/TestCase.php';
}
