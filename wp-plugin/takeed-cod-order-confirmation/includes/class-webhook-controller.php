<?php
/**
 * REST endpoint for the Meta webhook: /wp-json/cod-confirm/v1/webhook
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

use CodConfirm\Core\Webhook;

defined( 'ABSPATH' ) || exit;

/**
 * GET = subscription check (verify token). POST = buyer replies (X-Hub-Signature-256 checked with the app secret).
 */
class Webhook_Controller {

	const NS    = 'cod-confirm/v1';
	const ROUTE = '/webhook';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Order flow.
	 *
	 * @var Order_Flow
	 */
	private $flow;

	/**
	 * Constructor.
	 *
	 * @param Settings   $settings Settings.
	 * @param Order_Flow $flow     Order flow.
	 */
	public function __construct( Settings $settings, Order_Flow $flow ) {
		$this->settings = $settings;
		$this->flow     = $flow;
	}

	/**
	 * Hook the routes.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_challenge' ), 10, 4 );
	}

	/**
	 * Register the routes. Meta calls them without a WordPress login, so they are public;
	 * each request is authenticated inside the callback (verify token / HMAC signature).
	 */
	public function routes() {
		register_rest_route(
			self::NS,
			self::ROUTE,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'verify' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'receive' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * GET: echo hub.challenge when hub.verify_token matches the saved verify token.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function verify( $request ) {
		// PHP turns "hub.mode" into "hub_mode" in $_GET; accept both spellings.
		$get       = static function ( $name ) use ( $request ) {
			$v = $request->get_param( str_replace( '.', '_', $name ) );
			if ( null === $v ) {
				$v = $request->get_param( $name );
			}
			return sanitize_text_field( (string) $v );
		};
		$challenge = Webhook::verify_subscription( $get( 'hub.mode' ), $get( 'hub.verify_token' ), $get( 'hub.challenge' ), (string) $this->settings->get( 'verify_token' ) );
		if ( null === $challenge ) {
			return new \WP_REST_Response( array( 'error' => 'forbidden' ), 403 );
		}
		return new \WP_REST_Response( $challenge, 200 );
	}

	/**
	 * Meta wants the bare challenge, not a JSON string: print it as text/plain.
	 *
	 * @param bool              $served  Whether the request was already served.
	 * @param \WP_HTTP_Response $result  Result.
	 * @param \WP_REST_Request  $request Request.
	 * @param \WP_REST_Server   $server  Server.
	 * @return bool
	 */
	public function serve_challenge( $served, $result, $request, $server ) {
		if ( $served || 'GET' !== $request->get_method() || self::NS . self::ROUTE !== ltrim( $request->get_route(), '/' ) || 200 !== $result->get_status() ) {
			return $served;
		}
		$server->send_header( 'Content-Type', 'text/plain; charset=utf-8' );
		echo esc_html( (string) $result->get_data() );
		return true;
	}

	/**
	 * POST: check the signature, then hand each buyer message to the order flow.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function receive( $request ) {
		$raw = (string) $request->get_body();
		if ( ! Webhook::verify_signature( $raw, (string) $request->get_header( 'x_hub_signature_256' ), (string) $this->settings->get( 'app_secret' ) ) ) {
			return new \WP_REST_Response( array( 'error' => 'invalid signature' ), 401 );
		}
		$own     = (string) $this->settings->get( 'phone_number_id' );
		$handled = 0;
		foreach ( Webhook::messages( json_decode( $raw, true ) ) as $message ) {
			if ( '' !== $message['phone_number_id'] && $own !== $message['phone_number_id'] ) {
				continue; // Another number of the same Meta app.
			}
			// Meta retries deliveries, sometimes concurrently: claim each message ID with one statement
			// (option_name is UNIQUE), so only one request can win.
			$seen = 'codcw_seen_' . md5( $message['id'] );
			if ( '' !== $message['id'] && ! $this->claim( $seen ) ) {
				continue;
			}
			if ( $this->flow->handle_message( $message ) ) {
				++$handled;
			}
		}
		return new \WP_REST_Response( array( 'handled' => $handled ), 200 );
	}

	/**
	 * Atomically mark a message as seen.
	 *
	 * @param string $name Option name.
	 * @return bool True if this request is the first to claim it.
	 */
	private function claim( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a single INSERT IGNORE is the atomic check-and-set.
		return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) );
	}
}
