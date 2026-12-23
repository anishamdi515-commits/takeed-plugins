<?php
/**
 * Minimal WordPress + WooCommerce runtime for running the real wp-plugin over HTTP.
 * Only what the plugin calls. State persists in the e2e JSON store between requests.
 *
 * WP_REST_Server::serve_request() follows the order of WordPress core
 * (wp-includes/rest-api/class-wp-rest-server.php): JSON Content-Type header first,
 * dispatch, rest_post_dispatch, status, then `rest_pre_serve_request`, and only if
 * nothing served the request, wp_json_encode() of the data. This is the path that
 * decides whether the GET verification answers raw text or a JSON string.
 */

define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

// ---- hooks -------------------------------------------------------------------

$GLOBALS['e2e_hooks'] = array();

function add_filter( $hook, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['e2e_hooks'][ $hook ][ $priority ][] = array( $cb, $args );
	return true;
}
function add_action( $hook, $cb, $priority = 10, $args = 1 ) {
	return add_filter( $hook, $cb, $priority, $args );
}
function apply_filters( $hook, $value, ...$rest ) {
	if ( empty( $GLOBALS['e2e_hooks'][ $hook ] ) ) {
		return $value;
	}
	ksort( $GLOBALS['e2e_hooks'][ $hook ] );
	foreach ( $GLOBALS['e2e_hooks'][ $hook ] as $cbs ) {
		foreach ( $cbs as list( $cb, $n ) ) {
			$value = call_user_func_array( $cb, array_slice( array_merge( array( $value ), $rest ), 0, $n ) );
		}
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	if ( empty( $GLOBALS['e2e_hooks'][ $hook ] ) ) {
		return;
	}
	ksort( $GLOBALS['e2e_hooks'][ $hook ] );
	foreach ( $GLOBALS['e2e_hooks'][ $hook ] as $cbs ) {
		foreach ( $cbs as list( $cb, $n ) ) {
			call_user_func_array( $cb, array_slice( $args, 0, $n ) );
		}
	}
}
function register_activation_hook( $file, $cb ) {}
function register_deactivation_hook( $file, $cb ) {}

// ---- options, transients, cron, mail -------------------------------------------

function get_option( $name, $default = false ) {
	$defaults = array( 'admin_email' => 'seller@example.test', 'blog_charset' => 'UTF-8' );
	return e2e_store()->get( 'option:' . $name, isset( $defaults[ $name ] ) ? $defaults[ $name ] : $default );
}
function update_option( $name, $value ) {
	e2e_store()->set( 'option:' . $name, $value );
	return true;
}
function delete_option( $name ) {
	e2e_store()->delete( 'option:' . $name );
	return true;
}
// Two separate statements, like wp_options: get then set is not atomic.
function get_transient( $k ) {
	$t = e2e_store()->get( 'transient:' . $k );
	return ( $t && $t['until'] > time() ) ? $t['v'] : false;
}
function set_transient( $k, $v, $ttl = 0 ) {
	e2e_store()->set( 'transient:' . $k, array( 'v' => $v, 'until' => $ttl ? time() + $ttl : PHP_INT_MAX ) );
	return true;
}
// Only the INSERT IGNORE the plugin uses: one atomic statement, option_name is UNIQUE.
final class E2E_WPDB {
	public $options = 'wp_options';
	public function prepare( $sql, ...$args ) {
		return array( $sql, $args );
	}
	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}
	public function query( $prepared ) {
		list( $sql, $args ) = $prepared;
		if ( 0 === strpos( $sql, 'DELETE FROM wp_options WHERE option_name LIKE %s' ) ) {
			// The plugin's two DELETEs: dedupe markers (optionally only those older than $args[1]).
			$prefix = 'option:' . stripcslashes( rtrim( $args[0], '%' ) );
			$rows   = 0;
			foreach ( e2e_store()->keys( $prefix ) as $k ) {
				if ( ! isset( $args[1] ) || (int) e2e_store()->get( $k ) < (int) $args[1] ) {
					e2e_store()->delete( $k );
					++$rows;
				}
			}
			return $rows;
		}
		if ( 0 !== strpos( $sql, 'INSERT IGNORE INTO wp_options (option_name, option_value, autoload)' ) ) {
			return false;
		}
		return e2e_store()->add( 'option:' . $args[0], $args[1] ) ? 1 : 0;
	}
}
$GLOBALS['wpdb'] = new E2E_WPDB();

function wp_next_scheduled( $hook ) {
	$e = e2e_store()->get( 'cron:' . $hook );
	return $e ? $e['time'] : false;
}
function wp_schedule_event( $time, $rec, $hook ) {
	e2e_store()->set( 'cron:' . $hook, array( 'time' => $time, 'rec' => $rec ) );
	return true;
}
function wp_clear_scheduled_hook( $hook ) {
	e2e_store()->delete( 'cron:' . $hook );
	return 0;
}
function wp_mail( $to, $subject, $body ) {
	e2e_store()->push( 'mail', compact( 'to', 'subject', 'body' ) );
	return true;
}

// ---- HTTP ----------------------------------------------------------------------

class WP_Error {
	private $msg;
	public function __construct( $code = '', $msg = '' ) {
		$this->msg = $msg;
	}
	public function get_error_message() {
		return $this->msg;
	}
}
function is_wp_error( $x ) {
	return $x instanceof WP_Error;
}
function wp_remote_post( $url, $args = array() ) {
	list( $code, $body ) = e2e_http_post( $url, isset( $args['headers'] ) ? $args['headers'] : array(), isset( $args['body'] ) ? $args['body'] : '', isset( $args['timeout'] ) ? $args['timeout'] : 5 );
	if ( 0 === $code ) {
		return new WP_Error( 'http_request_failed', $body );
	}
	return array( 'response' => array( 'code' => $code ), 'body' => $body );
}
function wp_remote_retrieve_response_code( $r ) {
	return is_array( $r ) ? $r['response']['code'] : '';
}
function wp_remote_retrieve_body( $r ) {
	return is_array( $r ) ? $r['body'] : '';
}

// ---- formatting / i18n / misc ----------------------------------------------------

function __( $s, $d = '' ) { return $s; }
function _n( $one, $many, $n, $d = '' ) { return 1 === (int) $n ? $one : $many; }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return esc_html( $s ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function wp_unslash( $v ) { return $v; }
function absint( $n ) { return abs( (int) $n ); }
function wp_json_encode( $d, $o = 0 ) { return json_encode( $d, $o ); }
function wp_die( $m = '' ) { exit( esc_html( $m ) ); }
function current_user_can( $c ) { return true; }
function __return_true() { return true; }
function __return_false() { return false; }
function load_plugin_textdomain() { return true; }
function plugin_dir_path( $f ) { return rtrim( dirname( $f ), '/' ) . '/'; }
function plugin_basename( $f ) { return basename( dirname( $f ) ) . '/' . basename( $f ); }
function admin_url( $p = '' ) { return 'http://localhost/wp-admin/' . $p; }
function rest_url( $p = '' ) { return 'http://localhost/wp-json/' . ltrim( $p, '/' ); }
function add_submenu_page() { return ''; }
function register_setting() {}
function settings_fields() {}
function submit_button() {}
function selected() { return ''; }

// ---- REST ----------------------------------------------------------------------

$GLOBALS['e2e_routes'] = array();

function register_rest_route( $ns, $route, $args ) {
	$GLOBALS['e2e_routes'][ '/' . trim( $ns, '/' ) . $route ] = isset( $args['methods'] ) ? array( $args ) : $args;
	return true;
}

class WP_REST_Response {
	private $data;
	private $status;
	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function get_data() { return $this->data; }
	public function get_status() { return $this->status; }
}

class WP_REST_Request {
	private $method;
	private $route;
	private $params  = array();
	private $headers = array();
	private $body    = '';
	public function __construct( $method, $route ) {
		$this->method = $method;
		$this->route  = $route;
	}
	public static function canonicalize_header_name( $k ) {
		return str_replace( '-', '_', strtolower( $k ) );
	}
	public function set_query_params( array $p ) { $this->params = $p; }
	public function set_body( $b ) { $this->body = $b; }
	public function set_header( $k, $v ) { $this->headers[ self::canonicalize_header_name( $k ) ] = $v; }
	public function get_param( $k ) { return isset( $this->params[ $k ] ) ? $this->params[ $k ] : null; }
	public function get_body() { return $this->body; }
	public function get_header( $k ) {
		$k = self::canonicalize_header_name( $k );
		return isset( $this->headers[ $k ] ) ? $this->headers[ $k ] : null;
	}
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
}

class WP_REST_Server {
	public function send_header( $k, $v ) {
		header( $k . ': ' . $v );
	}

	public function serve_request( $path ) {
		$this->send_header( 'Content-Type', 'application/json; charset=' . get_option( 'blog_charset' ) );
		$this->send_header( 'X-Robots-Tag', 'noindex' );

		$request = new WP_REST_Request( $_SERVER['REQUEST_METHOD'], $path );
		$query   = $_GET;
		unset( $query['rest_route'] );
		$request->set_query_params( $query );
		$request->set_body( (string) file_get_contents( 'php://input' ) );
		foreach ( $_SERVER as $k => $v ) {
			if ( 0 === strpos( $k, 'HTTP_' ) ) {
				$request->set_header( substr( $k, 5 ), $v );
			} elseif ( in_array( $k, array( 'CONTENT_TYPE', 'CONTENT_LENGTH' ), true ) ) {
				$request->set_header( $k, $v );
			}
		}

		$result = $this->dispatch( $request );
		$result = apply_filters( 'rest_post_dispatch', $result, $this, $request );
		http_response_code( $result->get_status() );

		$served = apply_filters( 'rest_pre_serve_request', false, $result, $request, $this );
		if ( ! $served ) {
			if ( 'HEAD' === $request->get_method() ) {
				return;
			}
			echo wp_json_encode( $result->get_data() );
		}
	}

	private function dispatch( WP_REST_Request $request ) {
		foreach ( $GLOBALS['e2e_routes'] as $route => $handlers ) {
			if ( ! preg_match( '@^' . $route . '$@i', $request->get_route() ) ) {
				continue;
			}
			foreach ( $handlers as $h ) {
				$methods = array_map( 'trim', explode( ',', $h['methods'] ) );
				if ( ! in_array( $request->get_method(), $methods, true ) ) {
					continue;
				}
				if ( isset( $h['permission_callback'] ) && true !== call_user_func( $h['permission_callback'], $request ) ) {
					return new WP_REST_Response( array( 'code' => 'rest_forbidden' ), 401 );
				}
				$r = call_user_func( $h['callback'], $request );
				return $r instanceof WP_REST_Response ? $r : new WP_REST_Response( $r, 200 );
			}
			return new WP_REST_Response( array( 'code' => 'rest_no_route' ), 404 );
		}
		return new WP_REST_Response( array( 'code' => 'rest_no_route' ), 404 );
	}
}

// ---- WooCommerce -------------------------------------------------------------------

class WooCommerce {}

class WC_Order {
	public $id;
	public $d;
	public function __construct( $id, array $d ) {
		$this->id = $id;
		$this->d  = $d + array( 'meta' => array(), 'notes' => array(), 'status' => 'processing' );
	}
	public function get_id() { return $this->id; }
	public function get_payment_method() { return $this->d['payment_method']; }
	public function get_billing_phone() { return $this->d['phone']; }
	public function get_billing_country() { return $this->d['country']; }
	public function get_billing_first_name() { return $this->d['first_name']; }
	public function get_order_number() { return (string) $this->id; }
	public function get_total() { return $this->d['total']; }
	public function get_currency() { return $this->d['currency']; }
	public function get_status() { return $this->d['status']; }
	public function get_edit_order_url() { return admin_url( 'post.php?post=' . $this->id . '&action=edit' ); }
	public function get_meta( $k ) { return isset( $this->d['meta'][ $k ] ) ? $this->d['meta'][ $k ] : ''; }
	public function update_meta_data( $k, $v ) { $this->d['meta'][ $k ] = $v; }
	public function add_order_note( $n ) { $this->d['notes'][] = $n; }
	public function update_status( $s, $note = '' ) {
		$this->d['status'] = $s;
		if ( $note ) {
			$this->d['notes'][] = $note;
		}
		$this->save();
	}
	public function save() {
		e2e_store()->set( 'wc_order:' . $this->id, $this->d );
		return $this->id;
	}
}

function wc_get_order( $id ) {
	$d = e2e_store()->get( 'wc_order:' . $id );
	return $d ? new WC_Order( $id, $d ) : false;
}

// Like WooCommerce's legacy (posts) order store, as on the real test site: top-level meta_key /
// meta_value / meta_compare filter, `meta_query` is ignored (and logged, like WooCommerce 9.2+).
function wc_get_orders( $args ) {
	if ( isset( $args['meta_query'] ) ) {
		error_log( 'PHP Warning: wc_get_orders(): Order query argument (meta_query) is not supported on the current order datastore.' );
	}
	$clauses = isset( $args['meta_key'] ) ? array( array( 'key' => $args['meta_key'], 'value' => $args['meta_value'], 'compare' => isset( $args['meta_compare'] ) ? $args['meta_compare'] : '=' ) ) : array();
	$out     = array();
	foreach ( e2e_store()->keys( 'wc_order:' ) as $k ) {
		$o  = wc_get_order( substr( $k, strlen( 'wc_order:' ) ) );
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
		usort( $out, function ( $a, $b ) { return $b->d['date'] <=> $a->d['date']; } );
	}
	$limit = isset( $args['limit'] ) ? (int) $args['limit'] : 10;
	return -1 === $limit ? $out : array_slice( $out, 0, $limit );
}

final class E2E_WC_Countries {
	public function get_country_calling_code( $c ) {
		$codes = array( 'TN' => '+216', 'MA' => '+212', 'DZ' => '+213', 'FR' => '+33' );
		return isset( $codes[ $c ] ) ? $codes[ $c ] : '';
	}
}

function WC() { // phpcs:ignore
	static $wc;
	if ( ! $wc ) {
		$wc            = new stdClass();
		$wc->countries = new E2E_WC_Countries();
	}
	return $wc;
}
