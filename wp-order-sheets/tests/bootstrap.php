<?php
namespace {
/**
 * Minimal WordPress + WooCommerce + Action Scheduler fakes so the plugin can be unit-tested without WordPress.
 * The database is a real SQLite one, so the plugin's actual SQL runs. HTTP never leaves the process: every
 * request goes to WPStub::$http, a list of canned answers (or a callable).
 */

define( 'ABSPATH', __DIR__ . '/fake-wp/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

final class WPStub {
	public static $options  = array();
	public static $actions  = array();
	public static $filters  = array();
	public static $fired    = array();
	public static $did      = array();
	public static $caps     = array();
	public static $orders   = array();
	public static $query    = array();
	public static $redirect = '';
	public static $http     = array();
	public static $http_log = array();
	public static $as       = array();
	public static $cron     = array();
	public static $logged   = array();
	public static $json     = null;
	public static $post_types = array();
	public static $boot     = array();

	public static function reset() {
		self::$options  = array( 'woocommerce_default_country' => 'TN:TN', 'woocommerce_price_num_decimals' => 3 );
		self::$actions  = self::$filters = self::$fired = self::$orders = self::$query = self::$http = self::$http_log = self::$as = self::$cron = self::$logged = self::$post_types = array();
		self::$did      = array( 'action_scheduler_init' => 1 );
		self::$caps     = array( 'manage_woocommerce' => true );
		self::$redirect = '';
		self::$json     = null;
		$_POST = $_GET = $_REQUEST = array();
	}

	/** Queues an HTTP answer: array( code, body, headers ) or a WP_Error. */
	public static function answer( $code, $body = '', array $headers = array() ) {
		self::$http[] = $code instanceof WP_Error ? $code : array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => $body, 'headers' => $headers );
	}

	/** A sheet that answers ok with every upsert id of the request. */
	public static function ok_sheet() {
		self::$http[] = function ( $url, $args ) {
			$body = json_decode( $args['body'], true );
			$ids  = array();
			foreach ( $body['events'] as $e ) {
				if ( 'upsert' === $e['type'] ) {
					$ids[] = $e['id'];
				}
			}
			return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => json_encode( array( 'ok' => true, 'ids' => $ids ) ), 'headers' => array() );
		};
	}
}

class WP_Error {
	public $errors = array();
	public function __construct( $code = '', $message = '' ) {
		if ( $code ) {
			$this->errors[ $code ][] = $message;
		}
	}
	public function get_error_message() {
		foreach ( $this->errors as $m ) {
			return $m[0];
		}
		return '';
	}
	public function get_error_code() { return key( $this->errors ); }
}
function is_wp_error( $t ) { return $t instanceof WP_Error; }

class WooCommerce {}

class Takeos_Fake_Date {
	private $ts;
	public function __construct( $ts ) { $this->ts = $ts; }
	public function date( $f ) { return gmdate( $f, $this->ts ); }
}

class Takeos_Fake_Item {
	private $name;
	private $qty;
	public function __construct( $name, $qty ) { $this->name = $name; $this->qty = $qty; }
	public function get_name() { return $this->name; }
	public function get_quantity() { return $this->qty; }
}

class WC_Abstract_Order {}
class WC_Order extends WC_Abstract_Order {
	public $id;
	public $d;
	public function __construct( $id = 0, array $d = array() ) {
		$this->id = $id;
		$this->d  = array_merge(
			array(
				'status'          => 'processing',
				'created'         => 1767225600, // 2026-01-01 00:00:00 UTC
				'billing_first_name' => 'Amira',
				'billing_last_name'  => 'Ben Ali',
				'billing_company'    => '',
				'billing_phone'      => '20 123 456',
				'billing_country'    => 'TN',
				'billing_address_1'  => '1 Rue de Marseille',
				'billing_address_2'  => '',
				'billing_city'       => 'Tunis',
				'billing_state'      => '',
				'billing_postcode'   => '1000',
				'shipping_first_name' => '',
				'shipping_last_name'  => '',
				'shipping_address_1'  => '',
				'shipping_address_2'  => '',
				'shipping_city'       => '',
				'shipping_state'      => '',
				'shipping_postcode'   => '',
				'shipping_country'    => '',
				'shipping_phone'      => '',
				'items'           => array( array( 'Robe', 2 ), array( 'Sac', 1 ) ),
				'total'           => '120.5',
				'payment_method'  => 'cod',
				'payment_title'   => 'Paiement à la livraison',
				'shipping_method' => 'Livraison',
				'note'            => '',
			),
			$d
		);
	}
	public function __call( $name, $args ) {
		if ( 0 === strpos( $name, 'get_billing_' ) || 0 === strpos( $name, 'get_shipping_' ) ) {
			$k = substr( $name, 4 );
			return isset( $this->d[ $k ] ) ? $this->d[ $k ] : '';
		}
		throw new BadMethodCallException( $name );
	}
	public function get_id() { return $this->id; }
	public function get_status() { return $this->d['status']; }
	public function get_date_created() { return $this->d['created'] ? new Takeos_Fake_Date( $this->d['created'] ) : null; }
	public function has_shipping_address() { return '' !== $this->d['shipping_address_1']; }
	public function get_items() { return array_map( function ( $i ) { return new Takeos_Fake_Item( $i[0], $i[1] ); }, $this->d['items'] ); }
	public function get_total() { return $this->d['total']; }
	public function get_payment_method() { return $this->d['payment_method']; }
	public function get_payment_method_title() { return $this->d['payment_title']; }
	public function get_shipping_method() { return $this->d['shipping_method']; }
	public function get_customer_note() { return $this->d['note']; }
	public function get_edit_order_url() { return 'https://shop.test/wp-admin/admin.php?page=wc-orders&action=edit&id=' . $this->id; }
}
class WC_Order_Refund extends WC_Abstract_Order {
	public function get_status() { return 'completed'; }
}

function wc_get_order( $id ) { return isset( WPStub::$orders[ $id ] ) ? WPStub::$orders[ $id ] : false; }
function wc_get_order_statuses() {
	return array( 'wc-pending' => 'Pending payment', 'wc-processing' => 'Processing', 'wc-on-hold' => 'On hold', 'wc-completed' => 'Completed', 'wc-cancelled' => 'Cancelled', 'wc-refunded' => 'Refunded', 'wc-failed' => 'Failed', 'wc-checkout-draft' => 'Draft' );
}
function wc_get_order_status_name( $s ) {
	$all = wc_get_order_statuses();
	return isset( $all[ 'wc-' . $s ] ) ? $all[ 'wc-' . $s ] : $s;
}
function wc_get_price_decimals() { return (int) get_option( 'woocommerce_price_num_decimals', 2 ); }
/** Fake query: WPStub::$query holds every matching id; paging and paginate are applied here. */
function wc_get_orders( $args ) {
	WPStub::$fired[] = array( 'wc_get_orders', array( $args ) );
	$ids = WPStub::$query;
	if ( ! empty( $args['paginate'] ) ) {
		return (object) array( 'orders' => array_slice( $ids, 0, 1 ), 'total' => count( $ids ), 'max_num_pages' => count( $ids ) );
	}
	$limit = isset( $args['limit'] ) ? (int) $args['limit'] : 10;
	$page  = isset( $args['page'] ) ? (int) $args['page'] : 1;
	return array_slice( $ids, ( $page - 1 ) * $limit, $limit );
}
class Takeos_Fake_Logger {
	public function error( $m, $c = array() ) { WPStub::$logged[] = $m; }
}
function wc_get_logger() { return new Takeos_Fake_Logger(); }
function get_post_type( $id ) { return isset( WPStub::$post_types[ $id ] ) ? WPStub::$post_types[ $id ] : 'post'; }

function add_action( $h, $cb, $p = 10, $n = 1 ) { WPStub::$actions[ $h ][] = $cb; return true; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { WPStub::$filters[ $h ][] = $cb; return true; }
function do_action( $h, ...$args ) { WPStub::$fired[] = array( $h, $args ); }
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
function plugins_url( $p, $f ) { return 'https://shop.test/wp-content/plugins/takeed-order-sheet-sync/' . $p; }
function get_option( $k, $d = false ) { return array_key_exists( $k, WPStub::$options ) ? WPStub::$options[ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { WPStub::$options[ $k ] = $v; return true; }
function delete_option( $k ) { unset( WPStub::$options[ $k ] ); return true; }
function __( $t ) { return $t; }
function _x( $t ) { return $t; }
function _n( $s, $p, $n ) { return 1 === $n ? $s : $p; }
function esc_html__( $t ) { return htmlspecialchars( $t, ENT_QUOTES ); }
function esc_attr__( $t ) { return htmlspecialchars( $t, ENT_QUOTES ); }
function esc_html_e( $t ) { echo htmlspecialchars( $t, ENT_QUOTES ); }
function esc_attr_e( $t ) { echo htmlspecialchars( $t, ENT_QUOTES ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_textarea( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_url( $t ) { return (string) $t; }
function wp_kses_post( $s ) { return $s; }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( (string) $v ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function absint( $n ) { return abs( (int) $n ); }
function current_user_can( $c ) { return ! empty( WPStub::$caps[ $c ] ); }
class Takeos_Die extends Exception {}
function wp_die( $m = '' ) { throw new Takeos_Die( (string) $m ); }
function check_admin_referer( $a ) {
	if ( empty( $_REQUEST['_wpnonce'] ) || 'nonce-' . $a !== $_REQUEST['_wpnonce'] ) {
		throw new Takeos_Die( 'bad nonce' );
	}
	return 1;
}
function check_ajax_referer( $a ) {
	if ( empty( $_REQUEST['_ajax_nonce'] ) || 'nonce-' . $a !== $_REQUEST['_ajax_nonce'] ) {
		throw new Takeos_Die( 'bad nonce' );
	}
	return 1;
}
function wp_create_nonce( $a ) { return 'nonce-' . $a; }
function wp_nonce_field( $a ) { echo '<input type="hidden" name="_wpnonce" value="nonce-' . $a . '" />'; }
function admin_url( $p = '' ) { return 'https://shop.test/wp-admin/' . $p; }
function home_url( $p = '' ) { return 'https://shop.test' . $p; }
function add_query_arg( $args, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args ); }
class Takeos_Redirect extends Exception {}
function wp_safe_redirect( $url ) { WPStub::$redirect = $url; throw new Takeos_Redirect( $url ); }
function wp_send_json_success( $data = null ) { WPStub::$json = array( 'success' => true, 'data' => $data ); throw new Takeos_Redirect( 'json' ); }
function wp_send_json_error( $data = null, $code = null ) { WPStub::$json = array( 'success' => false, 'data' => $data, 'code' => $code ); throw new Takeos_Redirect( 'json' ); }
function wp_json_encode( $data, $options = 0, $depth = 512 ) { return json_encode( $data, $options, $depth ); }
function current_time( $type ) { return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s' ) : gmdate( $type ); }
function human_time_diff( $a, $b = 0 ) { return abs( (int) $b - (int) $a ) . ' s'; }
function number_format_i18n( $n ) { return (string) $n; }
function submit_button( $t = 'Save' ) { echo '<button type="submit">' . $t . '</button>'; }
function checked( $a, $b = true, $echo = true ) { $r = $a === $b ? ' checked="checked"' : ''; if ( $echo ) { echo $r; } return $r; }
function add_submenu_page() { WPStub::$fired[] = array( 'add_submenu_page', func_get_args() ); return 'woocommerce_page_takeos-sync'; }
function wp_enqueue_style( $h ) { WPStub::$fired[] = array( 'enqueue_style', array( $h ) ); }
function wp_enqueue_script( $h ) { WPStub::$fired[] = array( 'enqueue_script', array( $h ) ); }
function wp_localize_script( $h, $n, $d ) { WPStub::$fired[] = array( 'localize', array( $h, $n, $d ) ); }
function is_multisite() { return false; }

// HTTP: canned answers in order, logged.
function takeos_fake_http( $method, $url, $args ) {
	WPStub::$http_log[] = array( 'method' => $method, 'url' => $url, 'args' => $args );
	$next = array_shift( WPStub::$http );
	if ( null === $next ) {
		return new WP_Error( 'http_request_failed', 'no canned answer' );
	}
	return is_callable( $next ) ? $next( $url, $args, $method ) : $next;
}
function wp_safe_remote_post( $url, $args = array() ) { return takeos_fake_http( 'POST', $url, $args ); }
function wp_safe_remote_get( $url, $args = array() ) { return takeos_fake_http( 'GET', $url, $args ); }
function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? $r['response']['code'] : ''; }
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? $r['body'] : ''; }
function wp_remote_retrieve_header( $r, $h ) { return is_array( $r ) && isset( $r['headers'][ $h ] ) ? $r['headers'][ $h ] : ''; }

// WP-Cron.
function wp_next_scheduled( $h ) { return isset( WPStub::$cron[ $h ] ) ? WPStub::$cron[ $h ] : false; }
function wp_schedule_single_event( $t, $h ) { WPStub::$cron[ $h ] = $t; return true; }
function wp_clear_scheduled_hook( $h ) { unset( WPStub::$cron[ $h ] ); return 1; }

// Action Scheduler: pending actions only, one list per hook.
function as_schedule_single_action( $t, $hook, $args = array(), $group = '' ) { WPStub::$as[] = array( 'hook' => $hook, 'time' => $t, 'group' => $group, 'recurring' => 0 ); return count( WPStub::$as ); }
function as_schedule_recurring_action( $t, $every, $hook, $args = array(), $group = '' ) { WPStub::$as[] = array( 'hook' => $hook, 'time' => $t, 'group' => $group, 'recurring' => $every ); return count( WPStub::$as ); }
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
function as_unschedule_action( $hook, $args = array(), $group = '' ) {
	foreach ( WPStub::$as as $i => $a ) {
		if ( $a['hook'] === $hook ) {
			unset( WPStub::$as[ $i ] );
			WPStub::$as = array_values( WPStub::$as );
			return 1;
		}
	}
	return null;
}
function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) {
	WPStub::$as = array_values( array_filter( WPStub::$as, function ( $a ) use ( $hook ) { return $a['hook'] !== $hook; } ) );
}

function dbDelta( $sql ) { // phpcs:ignore
	WPStub::$fired[] = array( 'dbDelta', array( $sql ) );
	if ( preg_match( '/CREATE TABLE (\S+) /', $sql, $m ) ) {
		$GLOBALS['wpdb']->pdo->exec(
			"CREATE TABLE IF NOT EXISTS {$m[1]} (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER NOT NULL DEFAULT 0, event TEXT NOT NULL DEFAULT '', payload_hash TEXT NOT NULL DEFAULT '', attempts INTEGER NOT NULL DEFAULT 0, next_try TEXT NOT NULL DEFAULT '1970-01-01 00:00:00', last_error TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'pending', claim TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT '1970-01-01 00:00:00', updated_at TEXT NOT NULL DEFAULT '1970-01-01 00:00:00')"
		);
	}
}

/** wpdb over SQLite: %s %d %i placeholders, the methods the plugin uses. */
final class WPDB_Fake {
	public $prefix    = 'wp_';
	public $insert_id = 0;
	public $pdo;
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
	public function get_col( $sql ) { return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN ); }
	public function get_var( $sql ) {
		$r = $this->pdo->query( $sql )->fetchColumn();
		return false === $r ? null : $r;
	}
	public function get_results( $sql, $type = null ) { return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC ); }
	public function query( $sql ) { return $this->pdo->exec( $sql ); }
	public function insert( $table, $data ) {
		$cols = implode( ',', array_keys( $data ) );
		$vals = implode( ',', array_map( array( $this->pdo, 'quote' ), array_map( 'strval', array_values( $data ) ) ) );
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
		return $this->pdo->exec( "UPDATE {$table} SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $c ) );
	}
	public function table_exists( $t ) {
		return (bool) $this->pdo->query( "SELECT name FROM sqlite_master WHERE name = '{$t}'" )->fetchColumn();
	}
	/** Every row of the queue, oldest first. */
	public function queue() {
		return $this->pdo->query( 'SELECT * FROM wp_takeos_queue ORDER BY id' )->fetchAll( PDO::FETCH_ASSOC );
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
	require dirname( __DIR__ ) . '/takeed-order-sheet-sync/takeed-order-sheet-sync.php';
	WPStub::$boot = WPStub::$actions;
	require __DIR__ . '/TestCase.php';
}
