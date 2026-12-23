<?php
/**
 * Request bodies for the WhatsApp Cloud API (Graph API). Building only: the host sends them.
 *
 * @package CodConfirm\Core
 */

namespace CodConfirm\Core;

/**
 * Builds URL, headers and JSON body for POST /{phone-number-id}/messages.
 */
final class GraphRequest {

	const VERSION = 'v21.0';

	/**
	 * Messages endpoint.
	 *
	 * @param string $phone_number_id WhatsApp Business phone number ID.
	 * @return string
	 */
	public static function url( $phone_number_id ) {
		return 'https://graph.facebook.com/' . self::VERSION . '/' . rawurlencode( (string) $phone_number_id ) . '/messages';
	}

	/**
	 * HTTP headers.
	 *
	 * @param string $access_token Store owner's access token.
	 * @return array<string, string>
	 */
	public static function headers( $access_token ) {
		return array(
			'Authorization' => 'Bearer ' . $access_token,
			'Content-Type'  => 'application/json',
		);
	}

	/**
	 * Template message body. Template variables {{1}}, {{2}}, … are filled from $params in order.
	 *
	 * @param string   $to       Buyer phone, international digits.
	 * @param string   $template Approved template name.
	 * @param string   $language Template language code as approved in WhatsApp Manager (e.g. ar, fr, en).
	 * @param string[] $params   Body variables.
	 * @return array
	 */
	public static function template( $to, $template, $language, array $params = array() ) {
		$body = array(
			'messaging_product' => 'whatsapp',
			'to'                => (string) $to,
			'type'              => 'template',
			'template'          => array(
				'name'     => (string) $template,
				'language' => array( 'code' => (string) $language ),
			),
		);
		if ( $params ) {
			$body['template']['components'] = array(
				array(
					'type'       => 'body',
					'parameters' => array_map(
						static function ( $p ) {
							return array(
								'type' => 'text',
								'text' => (string) $p,
							);
						},
						array_values( $params )
					),
				),
			);
		}
		return $body;
	}

	/**
	 * Plain text body (allowed within 24 hours of the buyer's last message).
	 *
	 * @param string $to   Buyer phone, international digits.
	 * @param string $text Message.
	 * @return array
	 */
	public static function text( $to, $text ) {
		return array(
			'messaging_product' => 'whatsapp',
			'to'                => (string) $to,
			'type'              => 'text',
			'text'              => array(
				'preview_url' => false,
				'body'        => (string) $text,
			),
		);
	}

	/**
	 * Message ID (wamid) from a successful API response body.
	 *
	 * @param mixed $decoded Decoded JSON response.
	 * @return string Empty when absent.
	 */
	public static function message_id( $decoded ) {
		return isset( $decoded['messages'][0]['id'] ) ? (string) $decoded['messages'][0]['id'] : '';
	}
}
