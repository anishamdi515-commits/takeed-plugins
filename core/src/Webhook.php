<?php
/**
 * Meta WhatsApp webhook helpers: subscription check, signature check, message extraction.
 *
 * @package CodConfirm\Core
 */

namespace CodConfirm\Core;

/**
 * Stateless webhook logic shared by any host.
 */
final class Webhook {

	/**
	 * GET subscription handshake. Meta calls the URL with hub.mode=subscribe, hub.verify_token and hub.challenge.
	 *
	 * @param string $mode      hub.mode.
	 * @param string $token     hub.verify_token.
	 * @param string $challenge hub.challenge.
	 * @param string $expected  Verify token saved in the settings.
	 * @return string|null The challenge to echo back, or null when the request must be refused.
	 */
	public static function verify_subscription( $mode, $token, $challenge, $expected ) {
		if ( 'subscribe' !== $mode || '' === (string) $expected || ! hash_equals( (string) $expected, (string) $token ) ) {
			return null;
		}
		return (string) $challenge;
	}

	/**
	 * POST signature: header X-Hub-Signature-256 = "sha256=" . HMAC-SHA256(raw body, app secret).
	 *
	 * @param string $raw_body   Exact request body bytes.
	 * @param string $header     X-Hub-Signature-256 header value.
	 * @param string $app_secret App secret from the Meta app dashboard.
	 * @return bool
	 */
	public static function verify_signature( $raw_body, $header, $app_secret ) {
		if ( '' === (string) $app_secret || 0 !== strpos( (string) $header, 'sha256=' ) ) {
			return false;
		}
		$expected = 'sha256=' . hash_hmac( 'sha256', (string) $raw_body, (string) $app_secret );
		return hash_equals( $expected, (string) $header );
	}

	/**
	 * Buyer messages in a webhook payload. Text, template quick-reply buttons and interactive replies
	 * are all reduced to their text, a reaction to its emoji, and any other message (voice, image,
	 * sticker, …) to a placeholder such as "[voice]" or "[image]". Status updates (sent/delivered/read)
	 * are ignored.
	 *
	 * @param mixed $payload Decoded JSON body.
	 * @return array<int, array{id: string, from: string, text: string, context_id: string, timestamp: int, phone_number_id: string}>
	 */
	public static function messages( $payload ) {
		$out = array();
		if ( ! is_array( $payload ) || ! isset( $payload['entry'] ) || ! is_array( $payload['entry'] ) ) {
			return $out;
		}
		foreach ( $payload['entry'] as $entry ) {
			$changes = isset( $entry['changes'] ) && is_array( $entry['changes'] ) ? $entry['changes'] : array();
			foreach ( $changes as $change ) {
				$value = isset( $change['value'] ) && is_array( $change['value'] ) ? $change['value'] : array();
				$pnid  = isset( $value['metadata']['phone_number_id'] ) ? (string) $value['metadata']['phone_number_id'] : '';
				$msgs  = isset( $value['messages'] ) && is_array( $value['messages'] ) ? $value['messages'] : array();
				foreach ( $msgs as $m ) {
					$text = self::text_of( $m );
					if ( null === $text || empty( $m['from'] ) ) {
						continue;
					}
					$out[] = array(
						'id'              => isset( $m['id'] ) ? (string) $m['id'] : '',
						'from'            => preg_replace( '/\D+/', '', (string) $m['from'] ),
						'text'            => $text,
						'context_id'      => isset( $m['context']['id'] ) ? (string) $m['context']['id'] : '',
						'timestamp'       => isset( $m['timestamp'] ) ? (int) $m['timestamp'] : 0,
						'phone_number_id' => $pnid,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Text of one message: its text, a reaction emoji, or "[type]" for anything else (audio is "[voice]").
	 * Null when there is nothing to read (no type, or a removed reaction).
	 *
	 * @param mixed $m Message object.
	 * @return string|null
	 */
	private static function text_of( $m ) {
		$type = isset( $m['type'] ) ? $m['type'] : '';
		if ( 'text' === $type && isset( $m['text']['body'] ) ) {
			return (string) $m['text']['body'];
		}
		if ( 'button' === $type && isset( $m['button']['text'] ) ) {
			return (string) $m['button']['text'];
		}
		if ( 'interactive' === $type && isset( $m['interactive']['button_reply']['title'] ) ) {
			return (string) $m['interactive']['button_reply']['title'];
		}
		if ( 'reaction' === $type ) {
			return empty( $m['reaction']['emoji'] ) ? null : (string) $m['reaction']['emoji'];
		}
		if ( '' === (string) $type || 'text' === $type ) {
			return null; // No type, or a text message without a body.
		}
		return '[' . ( 'audio' === $type ? 'voice' : preg_replace( '/[^a-z_]/', '', strtolower( (string) $type ) ) ) . ']';
	}
}
