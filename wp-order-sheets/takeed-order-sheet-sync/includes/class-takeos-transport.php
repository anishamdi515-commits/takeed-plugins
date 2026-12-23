<?php
/**
 * HTTP request to the merchant's Apps Script web app.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Posts a signed batch and reads the answer. A batch counts as written only when the script answers
 * {"ok":true,"ids":[...]}; the ids are the orders it wrote.
 */
final class Takeos_Transport {

	const TIMEOUT = 30;

	/**
	 * Sends events.
	 *
	 * @param array  $events   Events (see Takeos_Dispatcher::event()).
	 * @param string $endpoint Web app /exec address.
	 * @param string $secret   Shared secret.
	 * @return array{ok: bool, ids: string[], error: string, code: int}
	 */
	public static function send( array $events, $endpoint, $secret ) {
		if ( '' === Takeos_Settings::sanitize_endpoint( $endpoint ) ) {
			return self::fail( __( 'The web app address is missing or is not a Google Apps Script /exec address.', 'takeed-order-sheet-sync' ) );
		}
		$args     = array(
			'timeout'     => (int) apply_filters( 'takeos_http_timeout', self::TIMEOUT ),
			'redirection' => 0,
			'headers'     => array( 'Content-Type' => 'application/json; charset=utf-8' ),
			'body'        => Takeos_Signer::body( $events, $secret ),
			'data_format' => 'body',
			'user-agent'  => 'TakeedOrderSheetSync/' . TAKEOS_VERSION . '; ' . home_url( '/' ),
		);
		$response = wp_safe_remote_post( $endpoint, $args );
		// Apps Script runs doPost(), then answers 302 with the address of the result. That address must be read
		// with GET: following it with a second POST (what the HTTP library does for a 302) fails.
		$hops = 0;
		while ( ! is_wp_error( $response ) && in_array( (int) wp_remote_retrieve_response_code( $response ), array( 301, 302, 303 ), true ) && $hops < 3 ) {
			$location = (string) wp_remote_retrieve_header( $response, 'location' );
			if ( '' === $location || 0 !== strpos( $location, 'https://' ) ) {
				break;
			}
			++$hops;
			$response = wp_safe_remote_get(
				$location,
				array(
					'timeout'     => $args['timeout'],
					'redirection' => 0,
					'user-agent'  => $args['user-agent'],
				)
			);
		}
		return self::read( $response );
	}

	/**
	 * Reads a wp_remote_post() result.
	 *
	 * @param array|WP_Error $response Response.
	 * @return array{ok: bool, ids: string[], error: string, code: int}
	 */
	public static function read( $response ) {
		if ( is_wp_error( $response ) ) {
			/* translators: %s: error message of the HTTP request, for example "cURL error 28: Operation timed out". */
			return self::fail( sprintf( __( 'No answer from the web app: %s', 'takeed-order-sheet-sync' ), $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( in_array( $code, array( 301, 302, 303 ), true ) ) {
			return self::fail( __( 'The web app redirected to an address that could not be read. Deploy it again (Deploy > Manage deployments > Edit > New version) and paste the /exec address.', 'takeed-order-sheet-sync' ), $code );
		}
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code, for example 503. */
			return self::fail( sprintf( __( 'The web app answered HTTP %d.', 'takeed-order-sheet-sync' ), $code ), $code );
		}
		$json = json_decode( $body, true );
		if ( ! is_array( $json ) ) {
			if ( false !== stripos( $body, '<html' ) ) {
				return self::fail( __( 'The web app answered with a web page instead of data. Deploy it with "Execute as: Me" and "Who has access: Anyone", then paste the new /exec address.', 'takeed-order-sheet-sync' ), $code );
			}
			return self::fail( __( 'The web app answer is not valid data. Is the script pasted completely?', 'takeed-order-sheet-sync' ), $code );
		}
		if ( true !== ( isset( $json['ok'] ) ? $json['ok'] : null ) || ! isset( $json['ids'] ) || ! is_array( $json['ids'] ) ) {
			$why = isset( $json['error'] ) ? sanitize_text_field( (string) $json['error'] ) : 'unknown';
			/* translators: %s: error code returned by the script, for example bad_signature. */
			return self::fail( sprintf( __( 'The script refused the rows: %s', 'takeed-order-sheet-sync' ), self::explain( $why ) ), $code );
		}
		return array(
			'ok'    => true,
			'ids'   => array_values( array_map( 'strval', array_filter( $json['ids'], 'is_scalar' ) ) ),
			'error' => '',
			'code'  => $code,
		);
	}

	/**
	 * Readable text for the script's error codes.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	public static function explain( $code ) {
		switch ( $code ) {
			case 'bad_signature':
				return __( 'wrong secret. Copy the secret again into the first line of the script and deploy a new version.', 'takeed-order-sheet-sync' );
			case 'stale':
				return __( 'the request is too old. Check the date and time of the server.', 'takeed-order-sheet-sync' );
			case 'replay':
				return __( 'the same request was received twice.', 'takeed-order-sheet-sync' );
			case 'no_secret':
				return __( 'the secret in the first line of the script is still empty.', 'takeed-order-sheet-sync' );
			case 'busy':
				return __( 'the sheet is busy, it will be tried again.', 'takeed-order-sheet-sync' );
			default:
				return $code;
		}
	}

	/**
	 * A failed result.
	 *
	 * @param string $error Error.
	 * @param int    $code  HTTP status.
	 * @return array{ok: bool, ids: string[], error: string, code: int}
	 */
	private static function fail( $error, $code = 0 ) {
		return array(
			'ok'    => false,
			'ids'   => array(),
			'error' => $error,
			'code'  => (int) $code,
		);
	}
}
