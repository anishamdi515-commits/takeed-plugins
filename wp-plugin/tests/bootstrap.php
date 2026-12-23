<?php
namespace {
/**
 * Minimal WordPress + WooCommerce fakes so the plugin can be unit-tested without a WordPress install.
 * Every outgoing HTTP call goes to wp_remote_post(), which only records the request and returns a queued response.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'OBJECT', 'OBJECT' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WPStub {
	public static $options = array();
	public static $actions = array();
	public static $filters = array();
	public static $http = array();          // recorded requests.
	public static $http_queue = array();    // responses to return, FIFO.
	public static $mail = array();
	public static $transients = array();
	public static $cron = array();
	public static $routes = array();
	public static $caps = array( 'manage_woocommerce' => true, 'activate_plugins' => true, 'edit_shop_orders' => true, 'edit_shop_order' => true );
	public static $orders = array();
	public static $settings_registered = array();
	public static $pages = array();
	public static $headers = array();
	public static $boot = array();
	public static $cannot_edit = array();   // order IDs the current user may not edit (edit_shop_order).
	public static $die = null;              // arguments of the last wp_die().
	public static $nonce_ok = 'nonce-ok';   // the one valid nonce.
	public static $doing_it_wrong = array(); // wc_get_orders() arguments the legacy order store ignores.
	public static $interleave = null;       // callable run once right after a dedupe check, to simulate an overlapping request.
	public static $capi_queue = array();    // responses for Meta's Conversions API calls (graph.facebook.com/…/events and the token check), FIFO.
	public static $tables = array();        // in-memory custom tables: table name => rows keyed by id.
	public static $dbdelta = array();       // SQL given to dbDelta().
	public static $as = array();            // Action Scheduler: array( time, hook, args, group ), in call order.
	public static $scripts = array();       // wp_add_inline_script() code by handle.
	public static $checkout = false;        // is_checkout().
	public static $received = false;        // is_order_received_page().
	public static $redirect = null;         // last wp_safe_redirect() URL.
	public static $statuses = array( 'wc-pending' => 'Pending payment', 'wc-processing' => 'Processing', 'wc-on-hold' => 'On hold', 'wc-completed' => 'Completed', 'wc-cancelled' => 'Cancelled', 'wc-refunded' => 'Refunded', 'wc-failed' => 'Failed', 'wc-shipped' => 'Shipped' );

	/** Run the pending interleave callback once. */
	public static function interleave() {
		$cb = self::$interleave;
		self::$interleave = null;
		if ( $cb ) {
			$cb();
		}
	}

	public static function reset() {
		self::$options    = array( 'admin_email' => 'seller@example.com' );
		self::$actions    = self::$filters = self::$http = self::$http_queue = self::$mail = array();
		self::$transients = self::$cron = self::$routes = self::$orders = self::$settings_registered = self::$pages = self::$headers = array();
		self::$caps       = array( 'manage_woocommerce' => true, 'activate_plugins' => true, 'edit_shop_orders' => true, 'edit_shop_order' => true );
		self::$interleave = null;
		self::$doing_it_wrong = array();
		self::$cannot_edit = array();
		self::$die = null;
		self::$tables = self::$dbdelta = self::$as = self::$scripts = self::$capi_queue = array();
		self::$checkout = self::$received = false;
		self::$redirect = null;
		$GLOBALS['wpdb']->insert_id = 0;
		$GLOBALS['wpdb']->queries   = array();
		$_COOKIE = array();
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	/** Run the Action Scheduler jobs that are queued (a job may queue another one: the loop ends when nothing new is due). */
	public static function run_as( $limit = 20 ) {
		$ran = 0;
		while ( self::$as && $ran < $limit ) {
			$job = array_shift( self::$as );
			++$ran;
			foreach ( isset( self::$actions[ $job[1] ] ) ? self::$actions[ $job[1] ] : array() as $cb ) {
				call_user_func_array( $cb, $job[2] );
			}
		}
		return $ran;
	}

	/** JSON body of the n-th recorded request. */
	public static function body( $n ) {
		return json_decode( self::$http[ $n ]['args']['body'], true );
	}
}

class WP_Error {
	private $msg;
	public function __construct( $code = '', $msg = '' ) { $this->msg = $msg; }
	public function get_error_message() { return $this->msg; }
}

class WP_REST_Response {
	private $data;
	private $status;
	public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
	public function get_data() { return $this->data; }
	public function get_status() { return $this->status; }
}

class WP_REST_Request {
	public $params = array();
	public $body = '';
	public $headers = array();
	public $method = 'GET';
	public $route = '/cod-confirm/v1/webhook';
	public function get_param( $k ) { return isset( $this->params[ $k ] ) ? $this->params[ $k ] : null; }
	public function get_body() { return $this->body; }
	public function get_header( $k ) { return isset( $this->headers[ $k ] ) ? $this->headers[ $k ] : null; }
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
}

class WP_REST_Server_Fake {
	public function send_header( $k, $v ) { WPStub::$headers[ $k ] = $v; }
}

class WooCommerce {}

class WC_Order {
	public $id;
	public $data;
	public $meta = array();
	public $notes = array();
	public $status = 'processing';
	public $saved = 0;
	public $meta_saved = 0;
	public function __construct( $id, array $data = array() ) {
		$this->id   = $id;
		$this->data = array_merge(
			array(
				'payment_method' => 'cod',
				'phone'          => '20 123 456',
				'country'        => 'TN',
				'first_name'     => 'Amira',
				'total'          => '59.900',
				'currency'       => 'TND',
				'date'           => $id,
				'last_name'      => 'Ben Ali',
				'address_1'      => '12 Rue de Marseille',
				'address_2'      => '',
				'postcode'       => '1000',
				'city'           => 'Tunis',
				'ship'           => array(),
				'customer_note'  => '',
				'shipping_method' => 'Livraison express',
				'items'          => array( array( 'Robe', 2 ) ),
				'created'        => '2026-01-01 10:30:00',
				'type'           => 'shop_order',
				'email'          => 'amira.benali@example.com',
				'ip'             => '',
				'ua'             => '',
			),
			$data
		);
	}
	public function get_billing_email() { return $this->data['email']; }
	public function get_customer_ip_address() { return $this->data['ip']; }
	public function get_customer_user_agent() { return $this->data['ua']; }
	public function delete_meta_data( $k ) { unset( $this->meta[ $k ] ); }
	public function save_meta_data() { ++$this->meta_saved; }
	private function ship( $k ) { return isset( $this->data['ship'][ $k ] ) ? (string) $this->data['ship'][ $k ] : ''; }
	public function get_billing_last_name() { return $this->data['last_name']; }
	public function get_formatted_billing_full_name() { return trim( $this->data['first_name'] . ' ' . $this->data['last_name'] ); }
	public function get_formatted_shipping_full_name() { return trim( $this->ship( 'first_name' ) . ' ' . $this->ship( 'last_name' ) ); }
	public function get_billing_address_1() { return $this->data['address_1']; }
	public function get_billing_address_2() { return $this->data['address_2']; }
	public function get_billing_postcode() { return $this->data['postcode']; }
	public function get_billing_city() { return $this->data['city']; }
	public function get_shipping_address_1() { return $this->ship( 'address_1' ); }
	public function get_shipping_address_2() { return $this->ship( 'address_2' ); }
	public function get_shipping_postcode() { return $this->ship( 'postcode' ); }
	public function get_shipping_city() { return $this->ship( 'city' ); }
	public function get_shipping_country() { return $this->ship( 'country' ); }
	public function get_shipping_phone() { return $this->ship( 'phone' ); }
	public function get_customer_note() { return $this->data['customer_note']; }
	public function get_shipping_method() { return $this->data['shipping_method']; }
	public function get_type() { return $this->data['type']; }
	public function get_date_created() { return $this->data['created'] ? new WC_DateTime_Fake( $this->data['created'] ) : null; }
	public function get_items() {
		return array_map( function ( $i ) { return new WC_Item_Fake( $i[0], $i[1] ); }, $this->data['items'] );
	}
	public function get_id() { return $this->id; }
	public function get_order_key() { return 'wc_order_key' . $this->id; }
	public function get_payment_method() { return $this->data['payment_method']; }
	public function get_billing_phone() { return $this->data['phone']; }
	public function get_billing_country() { return $this->data['country']; }
	public function get_billing_first_name() { return $this->data['first_name']; }
	public function get_order_number() { return (string) $this->id; }
	public function get_total() { return $this->data['total']; }
	public function get_currency() { return $this->data['currency']; }
	public function get_edit_order_url() { return 'https://shop.test/wp-admin/post.php?post=' . $this->id . '&action=edit'; }
	public function get_meta( $k ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
	public function get_status() { return $this->status; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function add_order_note( $n ) { $this->notes[] = $n; }
	public function update_status( $s, $note = '' ) {
		$from = $this->status;
		$this->status = $s;
		if ( $note ) { $this->notes[] = $note; }
		if ( $from !== $s ) { do_action( 'woocommerce_order_status_changed', $this->id, $from, $s, $this ); }
	}
	public function save() { ++$this->saved; return $this->id; }
}

class WC_DateTime_Fake {
	private $t;
	public function __construct( $t ) { $this->t = $t; }
	public function date( $f ) { return gmdate( $f, strtotime( $this->t . ' UTC' ) ); }
}

class WC_Item_Fake {
	private $n;
	private $q;
	public function __construct( $n, $q ) { $this->n = $n; $this->q = $q; }
	public function get_name() { return $this->n; }
	public function get_quantity() { return $this->q; }
}

class WC_Countries_Fake {
	public function get_country_calling_code( $c ) {
		$codes = array( 'TN' => '+216', 'MA' => '+212', 'FR' => '+33', 'XX' => array( '+1', '+2' ) );
		return isset( $codes[ $c ] ) ? $codes[ $c ] : '';
	}
}

function WC() { // phpcs:ignore
	static $wc;
	if ( ! $wc ) {
		$wc            = new stdClass();
		$wc->countries = new WC_Countries_Fake();
	}
	return $wc;
}

function wc_get_order( $id ) { return isset( WPStub::$orders[ $id ] ) ? WPStub::$orders[ $id ] : false; }

/** Supports the meta_query shapes the plugin uses: =, IN, >= NUMERIC; plus limit and orderby date DESC. */
/**
 * Like WooCommerce's legacy (posts) order store: the top-level meta_key / meta_value / meta_compare /
 * meta_type arguments filter; `meta_query` is IGNORED (WooCommerce 9.2+ logs "Order query argument
 * (meta_query) is not supported on the current order datastore"). HPOS supports both forms.
 */
function wc_get_orders( $args ) {
	if ( isset( $args['meta_query'] ) ) {
		WPStub::$doing_it_wrong[] = 'meta_query';
	}
	$clauses = isset( $args['meta_key'] ) ? array( array( 'key' => $args['meta_key'], 'value' => $args['meta_value'], 'compare' => isset( $args['meta_compare'] ) ? $args['meta_compare'] : '=' ) ) : array();
	$out     = array();
	foreach ( WPStub::$orders as $o ) {
		$ok = true;
		foreach ( $clauses as $q ) {
			$v   = $o->get_meta( $q['key'] );
			$cmp = $q['compare'];
			if ( '=' === $cmp ) {
				$ok = $ok && '' !== (string) $v && (string) $v === (string) $q['value'];
			} elseif ( 'IN' === $cmp ) {
				$ok = $ok && in_array( $v, $q['value'], true );
			} elseif ( '>=' === $cmp ) {
				$ok = $ok && '' !== (string) $v && (int) $v >= (int) $q['value'];
			}
		}
		if ( $ok ) {
			$out[] = $o;
		}
	}
	if ( isset( $args['orderby'] ) && 'date' === $args['orderby'] ) {
		usort( $out, function ( $a, $b ) { return $b->data['date'] <=> $a->data['date']; } );
	}
	$limit = isset( $args['limit'] ) ? $args['limit'] : 10;
	return -1 === $limit ? $out : array_slice( $out, 0, $limit );
}

function add_action( $h, $cb, $p = 10, $n = 1 ) { WPStub::$actions[ $h ][] = $cb; return true; }
function do_action( $h, ...$args ) { foreach ( isset( WPStub::$actions[ $h ] ) ? WPStub::$actions[ $h ] : array() as $cb ) { call_user_func_array( $cb, $args ); } }
function apply_filters( $h, $value, ...$args ) { foreach ( isset( WPStub::$filters[ $h ] ) ? WPStub::$filters[ $h ] : array() as $cb ) { $value = call_user_func_array( $cb, array_merge( array( $value ), $args ) ); } return $value; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { WPStub::$filters[ $h ][] = $cb; return true; }
function register_activation_hook( $f, $cb ) { WPStub::$actions['activate'][] = $cb; }
function register_deactivation_hook( $f, $cb ) { WPStub::$actions['deactivate'][] = $cb; }
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function plugin_basename( $f ) { return basename( dirname( $f ) ) . '/' . basename( $f ); }
function load_plugin_textdomain() { return true; }
function get_option( $k, $d = false ) { return array_key_exists( $k, WPStub::$options ) ? WPStub::$options[ $k ] : $d; }
function update_option( $k, $v ) { WPStub::$options[ $k ] = $v; return true; }
function delete_option( $k ) { unset( WPStub::$options[ $k ] ); return true; }
function __( $t, $d = '' ) { return $t; }
function _n( $s, $p, $n, $d = '' ) { return 1 === $n ? $s : $p; }
function esc_html__( $t, $d = '' ) { return htmlspecialchars( $t, ENT_QUOTES ); }
function esc_html_e( $t, $d = '' ) { echo htmlspecialchars( $t, ENT_QUOTES ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_textarea( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_attr_e( $t, $d = '' ) { echo htmlspecialchars( $t, ENT_QUOTES ); }
function esc_attr__( $t, $d = '' ) { return htmlspecialchars( $t, ENT_QUOTES ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_specialchars_decode( $s, $q = ENT_NOQUOTES ) { return htmlspecialchars_decode( (string) $s, $q ); }
function wp_salt( $scheme = 'auth' ) { return 'test-salt-' . $scheme; }
function wp_nonce_url( $url, $action ) { return $url . '&_wpnonce=' . WPStub::$nonce_ok; }
function wp_register_style( $h, $src, $deps = array(), $ver = false ) { return true; }
function wp_enqueue_style( $h ) {}
function wp_add_inline_style( $h, $css ) { WPStub::$scripts[ 'style:' . $h ] = $css; return true; }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function status_header( $c ) { WPStub::$headers['status'] = $c; }
function get_current_user_id() { return 5; }
function wp_get_current_user() { return (object) array( 'ID' => 5, 'display_name' => 'Admin Test' ); }
function wp_add_dashboard_widget( $id, $title, $cb ) { WPStub::$pages[ 'widget:' . $id ] = compact( 'title', 'cb' ); }
function wp_doing_ajax() { return false; }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
// Like esc_url(): spaces become %20 and quotes, angle brackets and other unsafe characters are dropped.
function esc_url( $t ) { return preg_replace( '/[^a-z0-9\-~+_.?#=!&;,\/:%@$|*\'()\[\]\x80-\xff]/i', '', str_replace( ' ', '%20', (string) $t ) ); }
function get_bloginfo( $k ) { return 'Boutique Test'; }
function get_theme_mod( $k, $d = false ) { return isset( WPStub::$options[ 'theme_mod_' . $k ] ) ? WPStub::$options[ 'theme_mod_' . $k ] : $d; }
function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) { return 'https://shop.test/wp-content/uploads/logo-' . $id . '.png'; }
function wc_get_price_decimals() { return 3; }
function nocache_headers() {}
function wp_create_nonce( $a ) { return WPStub::$nonce_ok; }
function wp_verify_nonce( $n, $a ) { return $n === WPStub::$nonce_ok ? 1 : false; }
function add_query_arg( $args, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args ); }
function selected( $a, $b ) { if ( (string) $a === (string) $b ) { echo ' selected="selected"'; } }
function submit_button() { echo '<button type="submit">Save</button>'; }
function settings_fields( $g ) { echo '<input type="hidden" name="option_page" value="' . $g . '" /><input type="hidden" name="_wpnonce" value="nonce" />'; }
function admin_url( $p = '' ) { return 'https://shop.test/wp-admin/' . $p; }
function human_time_diff( $from, $to = 0 ) { $d = max( 0, (int) $to - (int) $from ); return $d >= 86400 ? (int) floor( $d / 86400 ) . ' days' : (int) floor( $d / 3600 ) . ' hours'; }
function rest_url( $p = '' ) { return 'https://shop.test/wp-json/' . $p; }
function current_user_can( $c, $id = null ) {
	if ( null !== $id && in_array( $id, WPStub::$cannot_edit, true ) ) {
		return false;
	}
	return ! empty( WPStub::$caps[ $c ] );
}
function wp_die( $m = '', $t = '', $args = array() ) { WPStub::$die = array( $m, $args ); throw new RuntimeException( 'wp_die: ' . $m ); }
function add_submenu_page( $parent, $title, $menu, $cap, $slug, $cb ) { WPStub::$pages[ $slug ] = compact( 'parent', 'cap', 'cb' ); return $slug; }
function register_setting( $group, $name, $args ) { WPStub::$settings_registered[ $name ] = $args; }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( (string) $v ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function absint( $n ) { return abs( (int) $n ); }
function wp_json_encode( $d ) { return json_encode( $d ); }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_remote_get( $url, $args = array() ) {
	WPStub::$http[] = array( 'url' => $url, 'args' => $args, 'method' => 'GET' );
	return WPStub::$capi_queue ? array_shift( WPStub::$capi_queue ) : array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
}
function wp_remote_post( $url, $args ) {
	WPStub::$http[] = compact( 'url', 'args' );
	if ( false !== strpos( $url, '/events' ) ) {
		return WPStub::$capi_queue ? array_shift( WPStub::$capi_queue ) : array( 'response' => array( 'code' => 200 ), 'body' => '{"events_received":1,"messages":[],"fbtrace_id":"AUTO"}' );
	}
	return WPStub::$http_queue ? array_shift( WPStub::$http_queue ) : array( 'response' => array( 'code' => 200 ), 'body' => '{"messages":[{"id":"wamid.AUTO' . count( WPStub::$http ) . '"}]}' );
}
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function home_url( $p = '' ) { return 'https://shop.test' . $p; }
function wc_get_checkout_url() { return 'https://shop.test/checkout/'; }
function wc_get_order_statuses() { return WPStub::$statuses; }
function wp_date( $f, $t = null ) { return gmdate( $f, null === $t ? time() : $t ); }
function wp_rand() { return mt_rand(); }
function checked( $a, $b ) { if ( (string) $a === (string) $b ) { echo ' checked="checked"'; } }
function wp_nonce_field( $a ) { echo '<input type="hidden" name="_wpnonce" value="' . WPStub::$nonce_ok . '" /><input type="hidden" name="_wp_http_referer" value="" />'; }
function check_admin_referer( $a ) { if ( ( isset( $_POST['_wpnonce'] ) ? $_POST['_wpnonce'] : '' ) !== WPStub::$nonce_ok ) { wp_die( 'nonce' ); } return 1; }
function wp_safe_redirect( $u ) { WPStub::$redirect = $u; return true; }
function wp_register_script( $h, $src, $deps = array(), $ver = false, $foot = false ) { return true; }
function wp_enqueue_script( $h ) {}
function wp_add_inline_script( $h, $code ) { WPStub::$scripts[ $h ] = $code; return true; }
function is_checkout() { return WPStub::$checkout; }
function is_order_received_page() { return WPStub::$received; }
function as_schedule_single_action( $time, $hook, $args = array(), $group = '' ) { WPStub::$as[] = array( $time, $hook, $args, $group ); return count( WPStub::$as ); }
function as_unschedule_all_actions( $hook ) { WPStub::$as = array_values( array_filter( WPStub::$as, function ( $j ) use ( $hook ) { return $j[1] !== $hook; } ) ); }
function dbDelta( $sql ) { WPStub::$dbdelta[] = $sql; return array(); }
function wp_mail( $to, $subject, $body ) { WPStub::$mail[] = compact( 'to', 'subject', 'body' ); return true; }
function get_transient( $k ) { $v = isset( WPStub::$transients[ $k ] ) ? WPStub::$transients[ $k ] : false; WPStub::interleave(); return $v; }
function set_transient( $k, $v, $t = 0 ) { WPStub::$transients[ $k ] = $v; return true; }

/** Only the two wp_options queries the plugin uses: the INSERT IGNORE claim (option_name is UNIQUE, like in MySQL) and the daily DELETE of old markers. */
final class WPDB_Stub {
	public $options = 'wp_options';
	public $postmeta = 'wp_postmeta';
	public $prefix = 'wp_';
	public $insert_id = 0;
	public $queries = array();
	/** %s quoted, %d integer, %i identifier (backticks): the placeholders the plugin uses. */
	public function prepare( $sql, ...$args ) {
		$i = 0;
		return preg_replace_callback(
			'/%[sdi]/',
			function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ];
				if ( '%d' === $m[0] ) {
					return (string) (int) $v;
				}
				return '%i' === $m[0] ? '`' . str_replace( '`', '', $v ) . '`' : "'" . addslashes( $v ) . "'";
			},
			$sql
		);
	}
	public function suppress_errors( $on = true ) { return false; }
	public function get_charset_collate() { return 'DEFAULT CHARSET=utf8mb4'; }
	/** wpdb::insert with a UNIQUE claim_key, like the real table: a duplicate fails and returns false. */
	public function insert( $table, $data ) {
		foreach ( isset( WPStub::$tables[ $table ] ) ? WPStub::$tables[ $table ] : array() as $row ) {
			if ( isset( $data['claim_key'] ) && $row['claim_key'] === $data['claim_key'] ) {
				return false;
			}
		}
		$id                           = count( WPStub::$tables[ $table ] ?? array() ) ? max( array_keys( WPStub::$tables[ $table ] ) ) + 1 : 1;
		$this->insert_id              = $id;
		WPStub::$tables[ $table ][ $id ] = array( 'id' => (string) $id ) + array_map( 'strval', $data );
		return 1;
	}
	public function update( $table, $data, $where ) {
		$id = (int) $where['id'];
		if ( ! isset( WPStub::$tables[ $table ][ $id ] ) ) {
			return 0;
		}
		WPStub::$tables[ $table ][ $id ] = array_map( 'strval', $data ) + WPStub::$tables[ $table ][ $id ];
		return 1;
	}
	public function get_row( $sql, $output = OBJECT ) {
		if ( ! preg_match( '/^SELECT \* FROM `([^`]+)` WHERE (id|claim_key) = (\'[^\']*\'|\d+)$/', $sql, $m ) ) {
			return null;
		}
		$want = trim( $m[3], "'" );
		foreach ( isset( WPStub::$tables[ $m[1] ] ) ? WPStub::$tables[ $m[1] ] : array() as $row ) {
			if ( (string) $row[ $m[2] ] === stripslashes( $want ) ) {
				return $row;
			}
		}
		return null;
	}
	public function get_results( $sql, $output = OBJECT ) {
		if ( ! preg_match( '/^SELECT \* FROM `([^`]+)` ORDER BY id DESC LIMIT (\d+)$/', $sql, $m ) ) {
			return array();
		}
		$rows = isset( WPStub::$tables[ $m[1] ] ) ? WPStub::$tables[ $m[1] ] : array();
		krsort( $rows );
		return array_slice( array_values( $rows ), 0, (int) $m[2] );
	}
	public function get_var( $sql ) {
		if ( preg_match( '/^SELECT id FROM `([^`]+)` ORDER BY id DESC LIMIT 1 OFFSET (\d+)$/', $sql, $m ) ) {
			$ids = isset( WPStub::$tables[ $m[1] ] ) ? array_keys( WPStub::$tables[ $m[1] ] ) : array();
			rsort( $ids );
			return isset( $ids[ (int) $m[2] ] ) ? (string) $ids[ (int) $m[2] ] : null;
		}
		return preg_match( '/^SHOW TABLES LIKE/', $sql ) ? null : null;
	}
	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}
	public function query( $sql ) {
		$this->queries[] = $sql;
		if ( preg_match( '/^DELETE FROM `([^`]+)` WHERE id <= (\d+)$/', $sql, $m ) ) {
			$rows = 0;
			foreach ( isset( WPStub::$tables[ $m[1] ] ) ? array_keys( WPStub::$tables[ $m[1] ] ) : array() as $id ) {
				if ( $id <= (int) $m[2] ) {
					unset( WPStub::$tables[ $m[1] ][ $id ] );
					++$rows;
				}
			}
			return $rows;
		}
		if ( 0 === strpos( $sql, 'DROP TABLE IF EXISTS `' ) || 0 === strpos( $sql, 'DELETE FROM wp_postmeta WHERE meta_key LIKE' ) ) {
			return 1;
		}
		if ( preg_match( "/^DELETE FROM wp_options WHERE option_name LIKE '([^']*)'(?: AND option_value < (-?\\d+))?$/", $sql, $m ) ) {
			// LIKE pattern -> regex: \_ and \% are literal, % is any run, _ is any one character.
			$re   = '/^' . preg_replace_callback( '/\\\\[_%\\\\]|%|_|[^\\\\%_]+/', function ( $p ) {
				return '%' === $p[0] ? '.*' : ( '_' === $p[0] ? '.' : preg_quote( '\\' === $p[0][0] ? $p[0][1] : $p[0], '/' ) );
			}, stripslashes( $m[1] ) ) . '$/';
			$rows = 0;
			foreach ( array_keys( WPStub::$options ) as $name ) {
				if ( preg_match( $re, $name ) && ( ! isset( $m[2] ) || (int) WPStub::$options[ $name ] < (int) $m[2] ) ) {
					unset( WPStub::$options[ $name ] );
					++$rows;
				}
			}
			return $rows;
		}
		if ( ! preg_match( "/^INSERT IGNORE INTO wp_options \\(option_name, option_value, autoload\\) VALUES \\('([^']*)', '([^']*)', 'no'\\)$/", $sql, $m ) ) {
			return false;
		}
		$rows = array_key_exists( $m[1], WPStub::$options ) ? 0 : 1;
		if ( $rows ) {
			WPStub::$options[ $m[1] ] = $m[2];
		}
		WPStub::interleave();
		return $rows;
	}
}
$GLOBALS['wpdb'] = new WPDB_Stub();

function wp_next_scheduled( $h ) { return isset( WPStub::$cron[ $h ] ) ? WPStub::$cron[ $h ]['time'] : false; }
function wp_schedule_event( $time, $rec, $h ) { WPStub::$cron[ $h ] = compact( 'time', 'rec' ); return true; }
function wp_clear_scheduled_hook( $h ) { unset( WPStub::$cron[ $h ] ); return 0; }
function register_rest_route( $ns, $route, $args ) { WPStub::$routes[ $ns . $route ] = $args; return true; }

}

namespace Automattic\WooCommerce\Utilities {
	class FeaturesUtil {
		public static $declared = array();
		public static function declare_compatibility( $feature, $file, $ok = true ) { self::$declared[] = array( $feature, $file, $ok ); }
	}
}

namespace {
	WPStub::reset();
	require dirname( __DIR__ ) . '/takeed-cod-order-confirmation/takeed-cod-order-confirmation.php';
	WPStub::$boot = WPStub::$actions; // hooks added by the main plugin file
	require __DIR__ . '/TestCase.php';
}
