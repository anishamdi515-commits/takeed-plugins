<?php
/**
 * Sends messages through the WhatsApp Cloud API with wp_remote_post.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

use CodConfirm\Core\GraphRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Thin HTTP client using the store owner's own token and phone number ID.
 */
class WhatsApp_Client {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Send an approved template.
	 *
	 * @param string   $to       Buyer phone (international digits).
	 * @param string   $template Template name.
	 * @param string[] $params   Body variables {{1}}, {{2}}, ….
	 * @return array{ok: bool, id: string, error: string}
	 */
	public function send_template( $to, $template, array $params ) {
		return $this->post( GraphRequest::template( $to, $template, $this->settings->get( 'language' ), $params ) );
	}

	/**
	 * Send a plain text (only valid within 24 h of the buyer's last message).
	 *
	 * @param string $to   Buyer phone.
	 * @param string $text Message.
	 * @return array{ok: bool, id: string, error: string}
	 */
	public function send_text( $to, $text ) {
		return $this->post( GraphRequest::text( $to, $text ) );
	}

	/**
	 * POST to /{phone-number-id}/messages.
	 *
	 * @param array $body Request body.
	 * @return array{ok: bool, id: string, error: string}
	 */
	private function post( array $body ) {
		$token = (string) $this->settings->get( 'access_token' );
		$pnid  = (string) $this->settings->get( 'phone_number_id' );
		if ( '' === $token || '' === $pnid ) {
			return array(
				'ok'    => false,
				'id'    => '',
				'error' => 'missing credentials',
			);
		}
		$response = wp_remote_post(
			GraphRequest::url( $pnid ),
			array(
				'headers' => GraphRequest::headers( $token ),
				'body'    => wp_json_encode( $body ),
				'timeout' => 15,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'    => false,
				'id'    => '',
				'error' => $response->get_error_message(),
			);
		}
		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			$error = isset( $decoded['error']['message'] ) ? (string) $decoded['error']['message'] : 'HTTP ' . $code;
			return array(
				'ok'    => false,
				'id'    => '',
				'error' => $error,
			);
		}
		return array(
			'ok'    => true,
			'id'    => GraphRequest::message_id( $decoded ),
			'error' => '',
		);
	}
}
