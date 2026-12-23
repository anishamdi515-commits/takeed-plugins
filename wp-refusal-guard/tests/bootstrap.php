<?php
namespace {
/**
 * Minimal WordPress + WooCommerce fakes so the plugin can be unit-tested without WordPress.
 * The database is a real SQLite one, so the plugin's actual SQL runs.
 */

define( 'ABSPATH', __DIR__ . '/fake-wp/' );
define( 'REST_REQUEST', true );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

final class WPStub {
	public static $options    = array();
	public static $actions    = array();
	public static $filters    = array();
	public static $fired      = array();
	public static $users      = array();
	public static $usermeta   = array();
	public static $caps       = array( 'manage_woocommerce' => true, 'edit_shop_orders' => true );
	public static $is_admin   = false;
	public static $raw_body   = '';
	public static $orders     = array();
	public static $statuses   = array();
	public static $boot       = array();
	public static $redirect   = '';
	public static $dbdelta    = array();
	public static $policy     = array();
	public static $mail       = array();
	public static $cron       = array();

	public static function reset() {
		self::$options  = array( 'woocommerce_default_country' => 'TN:TN', 'admin_email' => 'seller@example.com' );
		self::$actions  = self::$filters = self::$fired = self::$users = self::$usermeta = self::$orders = self::$dbdelta = self::$mail = self::$cron = array();
		self::$caps     = array( 'manage_woocommerce' => true, 'edit_shop_orders' => true );
		self::$is_admin = false;
		self::$raw_body = '';
		self::$redirect = '';
		self::$statuses = array(
			'wc-pending'        => 'Pending payment',
			'wc-processing'     => 'Processing',
			'wc-on-hold'        => 'On hold',
			'wc-completed'      => 'Completed',
			'wc-cancelled'      => 'Cancelled',
			'wc-takeed-refused' => 'Refused at delivery',
			'wc-checkout-draft' => 'Draft',
		);
		$_POST = $_GET = $_FILES = array();
	}
}

class WP_Error {
	public $errors = array();
	public function add( $code, $msg ) { $this->errors[ $code ][] = $msg; }
}

class WooCommerce {}

class WP_REST_Request implements ArrayAccess {
	public $method = 'POST';
	public $route  = '/wc/store/v1/checkout';
	public $params = array();
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
	public function get_param( $k ) { return isset( $this->params[ $k ] ) ? $this->params[ $k ] : null; }
	public function offsetExists( $k ): bool { return isset( $this->params[ $k ] ); }
	#[\ReturnTypeWillChange]
	public function offsetGet( $k ) { return isset( $this->params[ $k ] ) ? $this->params[ $k ] : null; }
	public function offsetSet( $k, $v ): void { $this->params[ $k ] = $v; }
	public function offsetUnset( $k ): void { unset( $this->params[ $k ] ); }
}

class WC_Order {
	public $id;
	public $d;
	public $meta   = array();
	public $notes  = array();
	public $status = 'on-hold';
	public $saved  = 0;
	public function __construct( $id, array $d = array() ) {
		$this->id = $id;
		$this->d  = array_merge( array( 'phone' => '20 123 456', 'email' => 'Amira@Example.com', 'country' => 'TN' ), $d );
	}
	public function get_id() { return $this->id; }
	public function get_billing_phone() { return $this->d['phone']; }
	public function get_billing_email() { return $this->d['email']; }
	public function get_billing_country() { return $this->d['country']; }
	public function get_meta( $k ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function add_order_note( $n ) { $this->notes[] = $n; }
	public function update_status( $s, $note = '' ) { $this->status = $s; if ( $note ) { $this->notes[] = $note; } }
	public function save() { ++$this->saved; return $this->id; }
}

class WC_Customer_Fake {
	public $phone = '';
	public $email = '';
	public $country = '';
	public function get_billing_phone() { return $this->phone; }
	public function get_billing_email() { return $this->email; }
	public function get_billing_country() { return $this->country; }
}
function WC() { // phpcs:ignore
	static $wc;
	if ( ! $wc ) {
		$wc           = new stdClass();
		$wc->customer = new WC_Customer_Fake();
	}
	return $wc;
}
function wc_get_order( $id ) { return isset( WPStub::$orders[ $id ] ) ? WPStub::$orders[ $id ] : false; }
function wc_get_order_statuses() { return WPStub::$statuses; }
function wc_get_orders( $args ) { $all = isset( $GLOBALS['takrg_scan_orders'] ) ? $GLOBALS['takrg_scan_orders'] : array(); return ( isset( $args['paged'] ) && $args['paged'] > 1 ) ? array() : $all; }

function add_action( $h, $cb, $p = 10, $n = 1 ) { WPStub::$actions[ $h ][] = $cb; return true; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { WPStub::$filters[ $h ][] = $cb; return true; }
function do_action( $h, ...$args ) { WPStub::$fired[] = array( $h, $args ); }
function apply_filters( $h, $v, ...$args ) {
	foreach ( isset( WPStub::$filters[ $h ] ) ? WPStub::$filters[ $h ] : array() as $cb ) {
		$v = $cb( $v, ...$args );
	}
	return $v;
}
function register_activation_hook() {}
function register_deactivation_hook() {}
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function get_option( $k, $d = false ) { return array_key_exists( $k, WPStub::$options ) ? WPStub::$options[ $k ] : $d; }
function update_option( $k, $v ) { WPStub::$options[ $k ] = $v; return true; }
function delete_option( $k ) { unset( WPStub::$options[ $k ] ); return true; }
function __( $t ) { return $t; }
function _x( $t ) { return $t; }
function _n( $s, $p, $n ) { return 1 === $n ? $s : $p; }
function _n_noop( $s, $p ) { return array( $s, $p ); }
function esc_html__( $t ) { return htmlspecialchars( $t, ENT_QUOTES ); }
function esc_attr__( $t ) { return htmlspecialchars( $t, ENT_QUOTES ); }
function esc_html_e( $t ) { echo htmlspecialchars( $t, ENT_QUOTES ); }
function esc_attr_e( $t ) { echo htmlspecialchars( $t, ENT_QUOTES ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_url( $t ) { return (string) $t; }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( (string) $v ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_file_name( $s ) { return preg_replace( '/[^A-Za-z0-9._-]/', '', (string) $s ); }
function absint( $n ) { return abs( (int) $n ); }
function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
function is_admin() { return WPStub::$is_admin; }
function wp_doing_ajax() { return false; }
function current_user_can( $c ) { return ! empty( WPStub::$caps[ $c ] ); }
function wp_die( $m = '' ) { throw new RuntimeException( 'wp_die' ); }
function check_admin_referer( $a ) { if ( empty( $_REQUEST['_wpnonce'] ) ) { throw new RuntimeException( 'bad nonce' ); } return 1; }
function admin_url( $p = '' ) { return 'https://shop.test/wp-admin/' . $p; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
class TAKRG_Redirect extends Exception {}
function wp_safe_redirect( $url ) { WPStub::$redirect = $url; throw new TAKRG_Redirect( $url ); }
function get_user_by( $f, $v ) { return isset( WPStub::$users[ $v ] ) ? WPStub::$users[ $v ] : false; }
function get_user_meta( $id, $k ) { return isset( WPStub::$usermeta[ $id ][ $k ] ) ? WPStub::$usermeta[ $id ][ $k ] : ''; }
function register_post_status( $s, $a ) { WPStub::$fired[] = array( 'register_post_status', array( $s, $a ) ); }
function wp_add_privacy_policy_content( $n, $c ) { WPStub::$policy[ $n ] = $c; }
function wp_kses_post( $s ) { return $s; }
function is_multisite() { return false; }
function dbDelta( $sql ) { // phpcs:ignore
	WPStub::$dbdelta[] = $sql;
	$ddl = array(
		'takrg_refusals' => "id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', order_id INTEGER NOT NULL DEFAULT 0, source TEXT NOT NULL DEFAULT 'order', created_at TEXT NOT NULL",
		'takrg_rules'    => "id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL DEFAULT 'allow', kind TEXT NOT NULL DEFAULT 'email', value TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL",
		'takrg_log'      => "id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL, event TEXT NOT NULL DEFAULT '', action TEXT NOT NULL DEFAULT '', who TEXT NOT NULL DEFAULT '', refusals INTEGER NOT NULL DEFAULT 0, order_id INTEGER NOT NULL DEFAULT 0, detail TEXT NOT NULL DEFAULT ''",
	);
	if ( preg_match( '/CREATE TABLE (\S+) /', $sql, $m ) ) {
		foreach ( $ddl as $name => $cols ) {
			if ( substr( $m[1], -strlen( $name ) ) === $name ) {
				$GLOBALS['wpdb']->pdo->exec( "CREATE TABLE IF NOT EXISTS {$m[1]} ({$cols})" );
			}
		}
	}
}
function wp_mail( $to, $subject, $body ) { WPStub::$mail[] = compact( 'to', 'subject', 'body' ); return true; }
function wp_salt( $s = 'auth' ) { return 'test-salt'; }
function wp_list_pluck( $list, $field ) { return array_map( function ( $i ) use ( $field ) { return $i[ $field ]; }, $list ); }
function wp_next_scheduled( $h ) { return isset( WPStub::$cron[ $h ] ) ? WPStub::$cron[ $h ] : false; }
function wp_schedule_event( $t, $r, $h ) { WPStub::$cron[ $h ] = $t; return true; }
function wp_clear_scheduled_hook( $h ) { unset( WPStub::$cron[ $h ] ); return 1; }
function settings_fields( $g ) { echo '<input type="hidden" name="option_page" value="' . $g . '" />'; }
function submit_button() { echo '<button type="submit">Save</button>'; }
function wp_nonce_field( $a ) { echo '<input type="hidden" name="_wpnonce" value="n" data-action="' . $a . '" />'; }
function selected( $a, $b, $echo = true ) { $r = (string) $a === (string) $b ? ' selected="selected"' : ''; if ( $echo ) { echo $r; } return $r; }
function checked( $a, $b = true ) { if ( $a === $b || (string) $a === (string) $b ) { echo ' checked="checked"'; } }
function paginate_links( $a ) { return ''; }
function nocache_headers() {}
function is_checkout() { return ! empty( WPStub::$options['_is_checkout'] ); }
function wp_add_inline_script( $h, $js ) { WPStub::$fired[] = array( 'inline_script', array( $h, $js ) ); }
class REST_Server_Fake {
	public function get_raw_data() { return WPStub::$raw_body; }
}
function rest_get_server() { return new REST_Server_Fake(); }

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
	public function get_col( $sql ) {
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN );
	}
	public function get_var( $sql ) {
		$r = $this->pdo->query( $sql )->fetchColumn();
		return false === $r ? null : $r;
	}
	public function get_results( $sql ) {
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC );
	}
	public function query( $sql ) { return $this->pdo->exec( $sql ); }
	public function insert( $table, $data ) {
		$cols = implode( ',', array_keys( $data ) );
		$vals = implode( ',', array_map( array( $this->pdo, 'quote' ), array_map( 'strval', array_values( $data ) ) ) );
		$this->pdo->exec( "INSERT INTO {$table} ({$cols}) VALUES ({$vals})" );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return 1;
	}
	public function delete( $table, $where ) {
		$c = array();
		foreach ( $where as $k => $v ) {
			$c[] = $k . ' = ' . $this->pdo->quote( (string) $v );
		}
		return $this->pdo->exec( "DELETE FROM {$table} WHERE " . implode( ' AND ', $c ) );
	}
	public function table_exists( $t ) {
		return (bool) $this->pdo->query( "SELECT name FROM sqlite_master WHERE name = '{$t}'" )->fetchColumn();
	}
}
}

namespace Automattic\WooCommerce\Utilities {
	class FeaturesUtil {
		public static $declared = array();
		public static function declare_compatibility( $f, $file, $ok = true ) { self::$declared[ $f ] = $ok; }
	}
}
namespace Automattic\WooCommerce\StoreApi\Exceptions {
	class RouteException extends \Exception {
		public $error_code;
		public function __construct( $code, $message, $status = 400 ) {
			parent::__construct( $message, $status );
			$this->error_code = $code;
		}
	}
}

namespace {
	WPStub::reset();
	$GLOBALS['wpdb'] = new WPDB_Fake();
	require dirname( __DIR__ ) . '/takeed-refusal-guard/takeed-refusal-guard.php';
	WPStub::$boot = WPStub::$actions;
	require __DIR__ . '/TestCase.php';
}
