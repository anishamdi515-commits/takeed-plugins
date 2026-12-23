<?php
/**
 * HTTP layer of Meta Signal: the Conversions API of Meta (Graph API), with the owner's own dataset ID and token.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one event, or checks the token. Every call is made on the owner's behalf with the owner's own credentials.
 * The token goes in the request body (documented form field), never in the URL, and is never logged.
 */
class Meta_Client {

	/** Graph API version of the Conversions API examples in Meta's documentation. Filter: codcw_meta_api_version. */
	const VERSION = 'v27.0';

	/** Graph error codes Meta documents as temporary or rate limits: worth another try. */
	const RETRY_CODES = array( 1, 2, 4, 17, 32, 341, 368, 613 );

	/**
	 * Settings.
	 *
	 * @var Meta_Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Meta_Settings $settings Settings.
	 */
	public function __construct( Meta_Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Base URL with the Graph version.
	 *
	 * @return string
	 */
	private function base() {
		$version = (string) apply_filters( 'codcw_meta_api_version', self::VERSION );
		if ( 1 !== preg_match( '/^v\d+\.\d+$/', $version ) ) {
			$version = self::VERSION;
		}
		return 'https://graph.facebook.com/' . $version . '/';
	}

	/**
	 * POST one event to /{dataset}/events.
	 *
	 * @param array  $event     Event (see Meta_Payload::event()).
	 * @param string $test_code Meta "Test events" code, '' for a real event.
	 * @return array{ok: bool, retry: bool, invalid_token: bool, inconclusive: bool, http: int, summary: string}
	 */
	public function send_event( array $event, $test_code = '' ) {
		$body = array(
			'data'         => wp_json_encode( array( $event ) ),
			'access_token' => (string) $this->settings->get( 'access_token' ),
		);
		if ( '' !== $test_code ) {
			$body['test_event_code'] = $test_code;
		}
		$response = wp_remote_post(
			$this->base() . rawurlencode( (string) $this->settings->get( 'pixel_id' ) ) . '/events',
			array(
				'body'    => $body,
				'timeout' => 15,
			)
		);
		return $this->parse( $response, true );
	}

	/**
	 * Ask Meta whether the token can read the dataset. Only ever called from the "Check token" button.
	 *
	 * @return array{ok: bool, retry: bool, invalid_token: bool, inconclusive: bool, http: int, summary: string}
	 */
	public function check_token() {
		$url      = add_query_arg(
			array(
				'fields'       => 'id,name',
				'access_token' => (string) $this->settings->get( 'access_token' ),
			),
			$this->base() . rawurlencode( (string) $this->settings->get( 'pixel_id' ) )
		);
		$response = wp_remote_get( $url, array( 'timeout' => 15 ) );
		return $this->parse( $response, false );
	}

	/**
	 * Turn a response into the verdict the queue needs. Retry: network error, 5xx, 429 and the temporary Graph codes.
	 *
	 * @param array|\WP_Error $response Response of wp_remote_*.
	 * @param bool            $events   True for POST /events (needs events_received), false for the token check.
	 * @return array{ok: bool, retry: bool, invalid_token: bool, inconclusive: bool, http: int, summary: string}
	 */
	private function parse( $response, $events ) {
		$out = array(
			'ok'            => false,
			'retry'         => false,
			'invalid_token' => false,
			'inconclusive'  => false,
			'http'          => 0,
			'summary'       => '',
		);
		if ( is_wp_error( $response ) ) {
			$out['retry']   = true;
			$out['summary'] = 'Network error: ' . $this->redact( $response->get_error_message() );
			return $out;
		}
		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();

		$out['http'] = $code;
		if ( $code >= 200 && $code < 300 && ! isset( $decoded['error'] ) ) {
			if ( ! $events ) {
				$out['ok']      = true;
				$out['summary'] = trim( 'Dataset ' . ( isset( $decoded['id'] ) ? $this->redact( (string) $decoded['id'] ) : '' ) . ( isset( $decoded['name'] ) ? ' (' . $this->redact( (string) $decoded['name'] ) . ')' : '' ) );
				return $out;
			}
			$received = isset( $decoded['events_received'] ) ? (int) $decoded['events_received'] : 0;
			$trace    = isset( $decoded['fbtrace_id'] ) ? ' fbtrace_id=' . preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $decoded['fbtrace_id'] ) : '';
			if ( $received < 1 ) {
				$out['summary'] = 'HTTP ' . $code . ' but events_received=' . $received . $trace;
				return $out;
			}
			$out['ok']      = true;
			$out['summary'] = 'events_received=' . $received . $trace;
			return $out;
		}

		$error = isset( $decoded['error'] ) && is_array( $decoded['error'] ) ? $decoded['error'] : array();
		$gcode = isset( $error['code'] ) ? (int) $error['code'] : 0;
		$text  = isset( $error['message'] ) ? $this->redact( (string) $error['message'] ) : '';
		$trace = isset( $error['fbtrace_id'] ) ? ' fbtrace_id=' . preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $error['fbtrace_id'] ) : '';

		$out['invalid_token'] = 190 === $gcode || 401 === $code;
		// A Conversions API token made in Events Manager can send events but is not allowed to read the dataset:
		// Meta answers the read with code 100 "(#100) Missing Permission". That says nothing against the token.
		$out['inconclusive'] = ! $events && ! $out['invalid_token'] && 100 === $gcode;
		$out['retry']        = ! $out['invalid_token'] && ( $code >= 500 || 429 === $code || in_array( $gcode, self::RETRY_CODES, true ) || ! empty( $error['is_transient'] ) );
		$out['summary']      = 'HTTP ' . $code . ( $gcode ? ' code ' . $gcode : '' ) . ( '' !== $text ? ': ' . $text : '' ) . $trace;
		return $out;
	}

	/**
	 * Never let the token (or anything shaped like it) reach the log or the screen.
	 *
	 * @param string $text Text from Meta or from the HTTP layer.
	 * @return string
	 */
	private function redact( $text ) {
		$token = (string) $this->settings->get( 'access_token' );
		if ( '' !== $token ) {
			$text = str_replace( $token, '***', $text );
		}
		$text = preg_replace( '/access_token=[^&\s"\']+/i', 'access_token=***', $text );
		return Meta_Log::clip( is_string( $text ) ? $text : '' );
	}
}
