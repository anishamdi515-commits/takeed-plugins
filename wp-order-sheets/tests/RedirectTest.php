<?php
/**
 * Google's Apps Script web app answers the signed POST with a 302 to another host; the plugin must read that
 * address with GET. These tests run two real PHP built-in servers (one plays script.google.com, the other
 * script.googleusercontent.com) and send real HTTP requests to them, so the redirect behaviour is checked on the
 * wire: how many requests, which method, which headers and which body reach each server.
 */
class RedirectTest extends Takeos_TestCase {

	private static $procs = array();
	private static $ports = array();
	private static $dir;

	public static function setUpBeforeClass(): void {
		if ( ! function_exists( 'proc_open' ) ) {
			return;
		}
		self::$dir = sys_get_temp_dir() . '/takeos-rs-' . getmypid();
		@mkdir( self::$dir );
		foreach ( array( 'exec', 'echo' ) as $role ) {
			$sock = stream_socket_server( 'tcp://127.0.0.1:0' );
			$name = stream_socket_get_name( $sock, false );
			fclose( $sock );
			$port = (int) substr( $name, strrpos( $name, ':' ) + 1 );
			$proc = proc_open(
				array( PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/redirect-server/router.php' ),
				array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ),
				$pipes,
				null,
				array( 'TAKEOS_RS_DIR' => self::$dir, 'TAKEOS_RS_ROLE' => $role )
			);
			self::$procs[ $role ] = $proc;
			self::$ports[ $role ] = $port;
			for ( $i = 0; $i < 50; $i++ ) {
				$c = @fsockopen( '127.0.0.1', $port, $e, $m, 0.1 );
				if ( $c ) {
					fclose( $c );
					break;
				}
				usleep( 100000 );
			}
		}
	}

	public static function tearDownAfterClass(): void {
		foreach ( self::$procs as $proc ) {
			proc_terminate( $proc );
			proc_close( $proc );
		}
		if ( self::$dir ) {
			array_map( 'unlink', glob( self::$dir . '/*' ) ?: array() );
			@rmdir( self::$dir );
		}
		self::$procs = self::$ports = array();
	}

	protected function setUp(): void {
		parent::setUp();
		if ( ! self::$ports || ! self::$dir ) {
			$this->markTestSkipped( 'Cannot start the PHP built-in server.' );
		}
		@unlink( self::$dir . '/log.jsonl' );
		$this->connect();
	}

	/** Sets the scenario and queues one HTTP stub per expected request that really talks to the local servers. */
	private function scenario( $mode, $requests ) {
		file_put_contents( self::$dir . '/mode', $mode );
		for ( $i = 0; $i < $requests; $i++ ) {
			WPStub::$http[] = array( $this, 'real_request' );
		}
	}

	/** Real HTTP: google hosts are mapped to the local servers, redirects are never followed (redirection 0). */
	public function real_request( $url, $args, $method ) {
		$p = parse_url( $url );
		if ( 'https' !== $p['scheme'] && 'http' !== $p['scheme'] ) {
			return new WP_Error( 'http_request_failed', 'bad scheme' );
		}
		$role   = 'script.google.com' === $p['host'] ? 'exec' : ( 'script.googleusercontent.com' === $p['host'] ? 'echo' : '' );
		if ( '' === $role ) {
			return new WP_Error( 'http_request_failed', 'unexpected host ' . $p['host'] );
		}
		$path   = 'exec' === $role ? '/exec' : '/echo';
		$local  = 'http://127.0.0.1:' . self::$ports[ $role ] . $path . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
		$header = '';
		foreach ( isset( $args['headers'] ) ? $args['headers'] : array() as $k => $v ) {
			$header .= $k . ': ' . $v . "\r\n";
		}
		$http = array( 'method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0, 'timeout' => 10, 'header' => $header );
		if ( isset( $args['body'] ) && 'POST' === $method ) {
			$http['content'] = $args['body'];
		}
		$body = @file_get_contents( $local, false, stream_context_create( array( 'http' => $http ) ) );
		if ( false === $body && empty( $http_response_header ) ) {
			return new WP_Error( 'http_request_failed', 'connection failed' );
		}
		$code    = 0;
		$headers = array();
		foreach ( $http_response_header as $line ) {
			if ( preg_match( '#^HTTP/\S+ (\d+)#', $line, $m ) ) {
				$code = (int) $m[1];
			} elseif ( false !== strpos( $line, ':' ) ) {
				list( $k, $v )           = explode( ':', $line, 2 );
				$headers[ strtolower( $k ) ] = trim( $v );
			}
		}
		return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => (string) $body, 'headers' => $headers );
	}

	/** Requests the servers received, in order. */
	private function wire() {
		$log = is_file( self::$dir . '/log.jsonl' ) ? file( self::$dir . '/log.jsonl', FILE_IGNORE_NEW_LINES ) : array();
		return array_map(
			function ( $l ) {
				$r            = json_decode( $l, true );
				$r['headers'] = array_change_key_case( $r['headers'], CASE_LOWER );
				return $r;
			},
			$log
		);
	}

	public function test_post_once_then_get_without_body_and_the_final_json_is_success() {
		$id = $this->queued( 101 );
		$this->scenario( 'ok', 2 );
		$this->assertSame( 1, Takeos_Dispatcher::run() );

		$wire = $this->wire();
		$this->assertCount( 2, $wire, 'one POST to /exec, one GET to /echo, nothing else' );
		$this->assertSame( array( 'POST', 'exec', '/exec' ), array( $wire[0]['method'], $wire[0]['role'], $wire[0]['path'] ) );
		$this->assertSame( array( 'GET', 'echo', '/echo' ), array( $wire[1]['method'], $wire[1]['role'], $wire[1]['path'] ) );

		// The first request carries the signed body; the second one carries nothing of it.
		$first = json_decode( $wire[0]['body'], true );
		$this->assertNotEmpty( $first['sig'] );
		$this->assertStringContainsString( 'application/json', $wire[0]['headers']['content-type'] );
		$this->assertSame( '', $wire[1]['body'] );
		$this->assertArrayNotHasKey( 'content-type', $wire[1]['headers'] );
		$this->assertArrayNotHasKey( 'content-length', $wire[1]['headers'] );
		$this->assertStringNotContainsString( $first['sig'], json_encode( $wire[1] ) );
		$this->assertStringNotContainsString( $first['nonce'], json_encode( $wire[1] ) );
		$this->assertStringNotContainsString( self::SECRET, json_encode( $wire ) );
		foreach ( array_keys( $wire[1]['headers'] ) as $h ) {
			$this->assertDoesNotMatchRegularExpression( '/sig|secret|signature|authorization|takeos/i', $h );
		}

		$this->assertSame( 'sent', $this->row( $id )['status'] );
	}

	public function test_redirect_loop_stops_at_the_limit_and_the_order_stays_queued() {
		$id = $this->queued( 101 );
		$this->scenario( 'loop', 10 );
		$this->assertSame( 0, Takeos_Dispatcher::run() );

		$wire = $this->wire();
		$this->assertCount( 4, $wire, 'the POST and at most 3 hops, then it gives up' );
		$this->assertSame( array( 'POST', 'GET', 'GET', 'GET' ), array_column( $wire, 'method' ) );
		$row = $this->row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( 1, (int) $row['attempts'] );
		$this->assertStringContainsString( 'redirected', $row['last_error'] );
	}

	public function test_redirect_to_a_non_https_address_is_not_followed() {
		$id = $this->queued( 101 );
		$this->scenario( 'http_location', 5 );
		$this->assertSame( 0, Takeos_Dispatcher::run() );

		$this->assertCount( 1, $this->wire(), 'the plain http address is never requested' );
		$row = $this->row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertStringContainsString( 'redirected', $row['last_error'] );
	}

	public function test_redirect_without_a_location_is_a_retry() {
		$id = $this->queued( 101 );
		$this->scenario( 'no_location', 5 );
		$this->assertSame( 0, Takeos_Dispatcher::run() );
		$this->assertCount( 1, $this->wire() );
		$this->assertSame( 'pending', $this->row( $id )['status'] );
	}

	public function test_final_503_is_a_retry_not_a_success() {
		$id = $this->queued( 101 );
		$this->scenario( 'e503', 2 );
		$this->assertSame( 0, Takeos_Dispatcher::run() );
		$this->assertCount( 2, $this->wire() );
		$row = $this->row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertStringContainsString( '503', $row['last_error'] );
		$this->assertGreaterThan( Takeos_Queue::$now, strtotime( $row['next_try'] . ' UTC' ) );
	}

	public function test_final_html_page_is_a_retry_not_a_success() {
		$id = $this->queued( 101 );
		$this->scenario( 'html', 2 );
		$this->assertSame( 0, Takeos_Dispatcher::run() );
		$row = $this->row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertStringContainsString( 'Who has access: Anyone', $row['last_error'] );
	}

	public function test_final_error_json_is_a_retry_with_the_reason() {
		$id = $this->queued( 101 );
		$this->scenario( 'error_json', 2 );
		$this->assertSame( 0, Takeos_Dispatcher::run() );
		$row = $this->row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertStringContainsString( 'wrong secret', $row['last_error'] );
	}

	public function test_test_connection_follows_the_redirect_the_same_way() {
		$this->scenario( 'ok', 2 );
		$result = Takeos_Dispatcher::test_connection();
		$this->assertTrue( $result['ok'] );
		$wire = $this->wire();
		$this->assertSame( array( 'POST', 'GET' ), array_column( $wire, 'method' ) );
		$this->assertSame( '', $wire[1]['body'] );
	}
}
