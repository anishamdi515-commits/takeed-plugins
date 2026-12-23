<?php
/**
 * Shared helpers for the PHP e2e hosts (core-host, wp-host), served by `php -S`.
 * Each php -S worker is a separate process, so state lives in a JSON file.
 * Every store call is atomic (flock), like one SQL statement; there are no
 * multi-statement transactions, so check-then-set races stay visible.
 */

final class E2E_Store {
	private $file;

	public function __construct( $file ) {
		$this->file = $file;
	}

	/** Run $fn( array &$data ) under an exclusive lock and persist the result. */
	public function tx( callable $fn ) {
		$lock = fopen( $this->file . '.lock', 'c' );
		flock( $lock, LOCK_EX );
		$raw  = is_file( $this->file ) ? file_get_contents( $this->file ) : '';
		$data = $raw ? json_decode( $raw, true ) : array();
		$out  = $fn( $data );
		file_put_contents( $this->file, json_encode( $data ) );
		flock( $lock, LOCK_UN );
		fclose( $lock );
		return $out;
	}

	public function get( $key, $default = null ) {
		return $this->tx(
			function ( array &$d ) use ( $key, $default ) {
				return array_key_exists( $key, $d ) ? $d[ $key ] : $default;
			}
		);
	}

	public function set( $key, $value ) {
		$this->tx(
			function ( array &$d ) use ( $key, $value ) {
				$d[ $key ] = $value;
			}
		);
	}

	public function delete( $key ) {
		$this->tx(
			function ( array &$d ) use ( $key ) {
				unset( $d[ $key ] );
			}
		);
	}

	/** Atomic insert-if-absent. */
	public function add( $key, $value ) {
		return $this->tx(
			function ( array &$d ) use ( $key, $value ) {
				if ( array_key_exists( $key, $d ) ) {
					return false;
				}
				$d[ $key ] = $value;
				return true;
			}
		);
	}

	public function push( $key, $value ) {
		$this->tx(
			function ( array &$d ) use ( $key, $value ) {
				$d[ $key ][] = $value;
			}
		);
	}

	/** Keys starting with $prefix. */
	public function keys( $prefix ) {
		return $this->tx(
			function ( array &$d ) use ( $prefix ) {
				return array_values( array_filter( array_keys( $d ), function ( $k ) use ( $prefix ) {
					return 0 === strpos( $k, $prefix );
				} ) );
			}
		);
	}
}

function e2e_store() {
	static $s;
	return $s ? $s : ( $s = new E2E_Store( getenv( 'E2E_STATE' ) ) );
}

/** Harness clock: real time plus the offset set through /__host/clock. */
function e2e_now() {
	return time() + (int) e2e_store()->get( 'clock_offset', 0 );
}

/** Graph API calls go to the fake server: https://graph.facebook.com/... -> $graphBaseUrl/... */
function e2e_graph_url( $url ) {
	$base = (string) e2e_store()->get( 'graph_base_url', '' );
	return preg_replace( '#^https://graph\.facebook\.com#', rtrim( $base, '/' ), $url );
}

/** POST with curl. Returns array( code, body ) or array( 0, error ). */
function e2e_http_post( $url, array $headers, $body, $timeout = 15 ) {
	$h = array();
	foreach ( $headers as $k => $v ) {
		$h[] = $k . ': ' . $v;
	}
	$ch = curl_init( e2e_graph_url( $url ) );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => $body,
			CURLOPT_HTTPHEADER     => $h,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_PROXY          => '', // the fake is on localhost
		)
	);
	$out  = curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$err  = curl_error( $ch );
	curl_close( $ch );
	return false === $out ? array( 0, $err ) : array( $code, $out );
}

function e2e_json( $data, $status = 200 ) {
	http_response_code( $status );
	header( 'Content-Type: application/json' );
	echo json_encode( $data );
	exit;
}

function e2e_body_json() {
	$d = json_decode( (string) file_get_contents( 'php://input' ), true );
	return is_array( $d ) ? $d : array();
}

/**
 * Harness-only endpoints under /__host/, guarded by the X-E2E-Key header.
 * $handlers: 'METHOD path' => callable( array $json, array $query ).
 */
function e2e_host_routes( array $handlers ) {
	$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
	if ( 0 !== strpos( $path, '/__host/' ) ) {
		return;
	}
	if ( ! hash_equals( (string) getenv( 'E2E_KEY' ), (string) ( isset( $_SERVER['HTTP_X_E2E_KEY'] ) ? $_SERVER['HTTP_X_E2E_KEY'] : '' ) ) ) {
		e2e_json( array( 'error' => 'bad key' ), 403 );
	}
	$key = $_SERVER['REQUEST_METHOD'] . ' ' . substr( $path, strlen( '/__host' ) );
	if ( '/ping' === substr( $path, strlen( '/__host' ) ) ) {
		e2e_json( array( 'ok' => true ) );
	}
	if ( ! isset( $handlers[ $key ] ) ) {
		e2e_json( array( 'error' => 'unknown host route ' . $key ), 404 );
	}
	$q = $_GET;
	e2e_json( call_user_func( $handlers[ $key ], e2e_body_json(), $q ) );
}
