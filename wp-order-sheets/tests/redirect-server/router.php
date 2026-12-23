<?php
/**
 * Mock of Google's Apps Script web app, for RedirectTest (php -S). Two servers run this router:
 * the "exec" server answers the signed POST with a 302, the "echo" server answers the GET with the result.
 * Every request is appended to the log file (method, path, query, headers, body) for the test to read.
 *
 * Scenario (written by the test in the "mode" file):
 * ok | loop | http_location | no_location | e503 | html | error_json
 */

$dir    = getenv( 'TAKEOS_RS_DIR' );
$mode   = trim( (string) @file_get_contents( $dir . '/mode' ) );
$role   = getenv( 'TAKEOS_RS_ROLE' );
$path   = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$body   = file_get_contents( 'php://input' );
$header = function_exists( 'getallheaders' ) ? getallheaders() : array();

file_put_contents(
	$dir . '/log.jsonl',
	json_encode(
		array(
			'role'    => $role,
			'method'  => $_SERVER['REQUEST_METHOD'],
			'path'    => $path,
			'query'   => (string) ( isset( $_SERVER['QUERY_STRING'] ) ? $_SERVER['QUERY_STRING'] : '' ),
			'headers' => $header,
			'body'    => $body,
		)
	) . "\n",
	FILE_APPEND | LOCK_EX
);

$google = 'https://script.googleusercontent.com/macros/echo?user_content_key=abc123&lib=xyz';
$json   = function ( $data ) {
	header( 'Content-Type: application/json; charset=utf-8' );
	echo json_encode( $data );
};

if ( '/exec' === $path ) {
	if ( 'loop' === $mode ) {
		header( 'Location: https://script.google.com/macros/s/AKfycbxTEST1234567890/exec', true, 302 );
	} elseif ( 'http_location' === $mode ) {
		header( 'Location: http://script.googleusercontent.com/macros/echo?user_content_key=abc123', true, 302 );
	} elseif ( 'no_location' === $mode ) {
		http_response_code( 302 );
	} else {
		header( 'Location: ' . $google, true, 302 );
	}
	return true;
}

if ( '/echo' === $path ) {
	switch ( $mode ) {
		case 'e503':
			http_response_code( 503 );
			echo 'Service Unavailable';
			break;
		case 'html':
			echo '<!DOCTYPE html><html><body>Sign in - Google Accounts</body></html>';
			break;
		case 'error_json':
			$json( array( 'ok' => false, 'error' => 'bad_signature' ) );
			break;
		default:
			$ids = array();
			$log = file( $dir . '/log.jsonl', FILE_IGNORE_NEW_LINES );
			foreach ( $log as $line ) {
				$r = json_decode( $line, true );
				if ( 'exec' === $r['role'] && 'POST' === $r['method'] ) {
					$b = json_decode( $r['body'], true );
					foreach ( (array) ( isset( $b['events'] ) ? $b['events'] : array() ) as $e ) {
						if ( 'upsert' === $e['type'] ) {
							$ids[] = $e['id'];
						}
					}
				}
			}
			$json( array( 'ok' => true, 'ids' => $ids ) );
	}
	return true;
}

http_response_code( 404 );
