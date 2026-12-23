<?php
/**
 * Plugin Name: COD Confirm E2E Meta Signal bridge (test only)
 * Description: Installed as a second mu-plugin by e2e/wp/meta-real.js. Never deploy to production.
 *
 * - Intercepts every call to graph.facebook.com (Meta Conversions API and the WhatsApp Cloud API): nothing leaves the
 *   machine. Each call is recorded (method, URL, body) and answered according to the mode set by the harness.
 * - Routes under /wp-json/cod-e2e-meta/v1/* (guarded by X-E2E-Key, same key as the main bridge) to prepare WooCommerce
 *   (COD, a virtual product, a classic checkout page), run the Action Scheduler jobs now, read the plugin's table and
 *   order meta, change an order status and run the plugin's uninstall.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function cod_e2e_meta_response( $code, $body ) {
	return array(
		'headers'  => array(),
		'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
		'response' => array(
			'code'    => $code,
			'message' => 'E2E',
		),
		'cookies'  => array(),
		'filename' => null,
	);
}

add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( ! preg_match( '#^https://graph\.facebook\.com/(v[\d.]+)/([^?]*)(\?.*)?$#', $url, $m ) ) {
			return $pre;
		}
		$method = strtoupper( isset( $args['method'] ) ? $args['method'] : 'GET' );
		// WhatsApp Cloud API: the confirmation template and the follow-up texts.
		if ( '/messages' === substr( $m[2], -9 ) || 'messages' === $m[2] ) {
			$n = (int) get_option( 'cod_e2e_wa_n', 0 ) + 1;
			update_option( 'cod_e2e_wa_n', $n, false );
			return cod_e2e_meta_response( 200, array( 'messages' => array( array( 'id' => 'wamid.E2E' . $n ) ) ) );
		}
		// Meta Conversions API.
		$log   = (array) get_option( 'cod_e2e_capi_log', array() );
		$log[] = array(
			'method' => $method,
			'url'    => $url,
			'body'   => isset( $args['body'] ) ? $args['body'] : null,
			'time'   => time(),
		);
		update_option( 'cod_e2e_capi_log', $log, false );
		$mode = (string) get_option( 'cod_e2e_capi_mode', 'ok' );
		if ( 'network' === $mode ) {
			return new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: graph.facebook.com' );
		}
		if ( '500' === $mode ) {
			return cod_e2e_meta_response( 500, array( 'error' => array( 'message' => 'An unexpected error has occurred.', 'type' => 'OAuthException', 'code' => 2, 'fbtrace_id' => 'E2E500' ) ) );
		}
		if ( '429' === $mode ) {
			return cod_e2e_meta_response( 429, array( 'error' => array( 'message' => 'Too many calls.', 'type' => 'OAuthException', 'code' => 4, 'fbtrace_id' => 'E2E429' ) ) );
		}
		if ( 'token' === $mode ) {
			return cod_e2e_meta_response( 400, array( 'error' => array( 'message' => 'Error validating access token: Session has expired.', 'type' => 'OAuthException', 'code' => 190, 'fbtrace_id' => 'E2E190' ) ) );
		}
		if ( 'permission' === $mode && 'GET' === $method ) {
			// A Conversions API token can send events but may not read the dataset.
			return cod_e2e_meta_response( 400, array( 'error' => array( 'message' => '(#100) Missing Permission', 'type' => 'OAuthException', 'code' => 100, 'fbtrace_id' => 'E2E100' ) ) );
		}
		if ( 'GET' === $method ) {
			return cod_e2e_meta_response( 200, array( 'id' => $m[2], 'name' => 'E2E dataset' ) );
		}
		return cod_e2e_meta_response( 200, array( 'events_received' => 1, 'messages' => array(), 'fbtrace_id' => 'E2EOK' ) );
	},
	5,
	3
);

// The harness runs the queue itself (/as-run): no background runner may race it.
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

// The consent signal of the test store, standing in for a consent plugin: the harness switches it with the option
// cod_e2e_consent ('1' = the buyer accepted "marketing", '0' = refused, '' = no consent plugin at all).
add_filter(
	'codcw_meta_consent',
	function ( $granted ) {
		$c = (string) get_option( 'cod_e2e_consent', '' );
		return '1' === $c ? true : ( '0' === $c ? false : $granted );
	}
);

add_action(
	'rest_api_init',
	function () {
		$guard = function ( WP_REST_Request $r ) {
			$key = get_option( 'cod_e2e_key' );
			return $key && hash_equals( $key, (string) $r->get_header( 'x-e2e-key' ) );
		};
		$route = function ( $path, $method, $cb ) use ( $guard ) {
			register_rest_route( 'cod-e2e-meta/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $guard ) );
		};

		// WooCommerce ready for COD checkouts: TND, COD on, a virtual product (no shipping), a classic checkout page.
		$route(
			'/prepare',
			'POST',
			function () {
				update_option( 'woocommerce_currency', 'TND' );
				update_option( 'woocommerce_price_num_decimals', '2' );
				update_option( 'woocommerce_default_country', 'TN' );
				update_option( 'woocommerce_terms_page_id', '' );
				update_option( 'woocommerce_enable_guest_checkout', 'yes' );
				update_option( 'woocommerce_calc_taxes', 'no' );
				update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Cash on delivery', 'enable_for_virtual' => 'yes', 'enable_for_methods' => array() ) );
				$product = new WC_Product_Simple();
				$product->set_name( 'E2E dress' );
				$product->set_regular_price( '59.90' );
				$product->set_virtual( true );
				$product->set_status( 'publish' );
				$product->save();
				$page = wp_insert_post( array( 'post_title' => 'Classic checkout', 'post_name' => 'classic-checkout', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '[woocommerce_checkout]' ) );
				return array( 'product' => $product->get_id(), 'classic_checkout' => get_permalink( $page ), 'classic_checkout_id' => $page );
			}
		);

		// Meta Signal and WhatsApp settings.
		$route(
			'/settings',
			'POST',
			function ( WP_REST_Request $r ) {
				$d = (array) $r->get_json_params();
				update_option( 'codcw_meta', array_merge( array( 'enabled' => '1', 'pixel_id' => '', 'access_token' => '', 'stage' => 'confirmed', 'delivered_status' => 'completed' ), $d ) );
				return array( 'ok' => true );
			}
		);
		$route(
			'/option',
			'GET',
			function ( WP_REST_Request $r ) {
				$v = get_option( (string) $r->get_param( 'name' ) );
				if ( is_array( $v ) && isset( $v['access_token'] ) ) {
					$v['access_token'] = strlen( (string) $v['access_token'] ) . ' chars';
				}
				return array( 'value' => $v );
			}
		);
		$route(
			'/mode',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( 'cod_e2e_capi_mode', (string) $r->get_param( 'mode' ), false );
				update_option( 'cod_e2e_consent', (string) $r->get_param( 'consent' ), false );
				return array( 'ok' => true );
			}
		);
		$route(
			'/log',
			'GET',
			function () {
				return array( 'calls' => array_values( (array) get_option( 'cod_e2e_capi_log', array() ) ) );
			}
		);
		$route(
			'/log/clear',
			'POST',
			function () {
				update_option( 'cod_e2e_capi_log', array(), false );
				return array( 'ok' => true );
			}
		);

		// Run the pending Meta Signal jobs now, whatever their due time (the plugin's own clock offset still applies).
		$route(
			'/as-run',
			'POST',
			function () {
				$ids = as_get_scheduled_actions( array( 'hook' => 'codcw_meta_send', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 100, 'orderby' => 'none' ), 'ids' );
				foreach ( $ids as $id ) {
					ActionScheduler::runner()->process_action( $id, 'e2e' );
				}
				return array( 'ran' => count( $ids ) );
			}
		);
		$route(
			'/as-pending',
			'GET',
			function () {
				$ids = as_get_scheduled_actions( array( 'hook' => 'codcw_meta_send', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 100 ), 'ids' );
				return array( 'pending' => count( $ids ) );
			}
		);
		$route(
			'/events',
			'GET',
			function () {
				global $wpdb;
				$table = $wpdb->prefix . 'codcw_meta_events';
				if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
					return array( 'table' => false, 'rows' => array() );
				}
				return array( 'table' => true, 'rows' => $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id ASC", ARRAY_A ) ); // phpcs:ignore
			}
		);
		$route(
			'/order-meta',
			'GET',
			function ( WP_REST_Request $r ) {
				$o = wc_get_order( (int) $r->get_param( 'id' ) );
				if ( ! $o ) {
					return new WP_Error( 'cod_e2e_not_found', 'order not found', array( 'status' => 404 ) );
				}
				$out = array( 'status' => $o->get_status(), 'total' => $o->get_total(), 'currency' => $o->get_currency(), 'notes' => array_values( array_map( function ( $n ) { return $n->content; }, array_reverse( wc_get_order_notes( array( 'order_id' => $o->get_id() ) ) ) ) ) );
				foreach ( explode( ',', (string) $r->get_param( 'keys' ) ) as $k ) {
					if ( '' !== $k ) {
						$out['meta'][ $k ] = $o->get_meta( $k );
					}
				}
				$out['meta_keys'] = array_values( array_map( function ( $m ) { return $m->key; }, $o->get_meta_data() ) );
				return $out;
			}
		);
		$route(
			'/status',
			'POST',
			function ( WP_REST_Request $r ) {
				$o = wc_get_order( (int) $r->get_param( 'id' ) );
				$o->update_status( (string) $r->get_param( 'status' ) );
				return array( 'status' => wc_get_order( $o->get_id() )->get_status() );
			}
		);
		// The plugin's uninstall.php, run inside WordPress.
		$route(
			'/uninstall',
			'POST',
			function () {
				if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
					define( 'WP_UNINSTALL_PLUGIN', 'takeed-cod-order-confirmation/takeed-cod-order-confirmation.php' );
				}
				include WP_PLUGIN_DIR . '/takeed-cod-order-confirmation/uninstall.php';
				global $wpdb;
				$table = $wpdb->prefix . 'codcw_meta_events';
				return array(
					'table_exists' => $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ),
					'options'      => array( get_option( 'codcw_meta' ), get_option( 'codcw_meta_check' ), get_option( 'codcw_meta_test' ), get_option( 'codcw_meta_db' ), get_option( 'codcw_settings' ) ),
				);
			}
		);
	}
);
