<?php
/**
 * Plugin Name: COD Confirm E2E Quick Confirm bridge (test only)
 * Description: Installed as a third mu-plugin by e2e/wp/quick-real.js. Never deploy to production.
 *
 * Routes under /wp-json/cod-e2e-quick/v1/* (guarded by X-E2E-Key): build a signed link for an order with the plugin's
 * own code, count the codcw_order_confirmed hook, run the PHP step of the Playground blueprint.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'codcw_order_confirmed',
	function ( $order ) {
		$hits   = (array) get_option( 'cod_e2e_confirmed_hits', array() );
		$hits[] = $order->get_id();
		update_option( 'cod_e2e_confirmed_hits', $hits, false );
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
			register_rest_route( 'cod-e2e-quick/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $guard ) );
		};
		$route(
			'/link',
			'GET',
			function ( WP_REST_Request $r ) {
				$settings = new \CodConfirm\WP\Settings();
				$quick    = new \CodConfirm\WP\Quick_Confirm( $settings, \CodConfirm\WP\Plugin::flow() );
				$order    = wc_get_order( (int) $r->get_param( 'id' ) );
				$now      = time() + (int) $r->get_param( 'offset' );
				return array(
					'url'     => $quick->link( $order, (string) $r->get_param( 'action' ), $now ),
					'preview' => $quick->preview_link( (string) $r->get_param( 'action' ) ),
					'message' => $quick->message( $order ),
				);
			}
		);
		$route(
			'/hits',
			'GET',
			function () {
				return array( 'hits' => array_values( (array) get_option( 'cod_e2e_confirmed_hits', array() ) ) );
			}
		);
		$route(
			'/settings',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( 'codcw_settings', array_merge( (array) get_option( 'codcw_settings', array() ), (array) $r->get_json_params() ) );
				return array( 'ok' => true );
			}
		);
		$route(
			'/set-option',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( (string) $r->get_param( 'name' ), $r->get_param( 'value' ) );
				return array( 'ok' => true );
			}
		);
		$route(
			'/open-site',
			'POST',
			function () {
				update_option( 'woocommerce_coming_soon', 'no' );
				update_option( 'woocommerce_store_pages_only', 'no' );
				return array( 'ok' => true );
			}
		);
		$route(
			'/make-order',
			'POST',
			function ( WP_REST_Request $r ) {
				$d       = (array) $r->get_json_params();
				$product = wc_get_product( (int) $d['product'] );
				$order   = wc_create_order();
				$order->add_product( $product, 1 );
				$order->set_payment_method( isset( $d['payment_method'] ) ? $d['payment_method'] : 'cod' );
				$order->set_billing_first_name( isset( $d['first_name'] ) ? $d['first_name'] : 'Amira' );
				$order->set_billing_last_name( 'Ben Ali' );
				$order->set_billing_phone( isset( $d['phone'] ) ? $d['phone'] : '20 123 456' );
				$order->set_billing_email( 'amira.benali@example.com' );
				$order->set_billing_country( 'TN' );
				$order->set_billing_city( 'Tunis' );
				$order->calculate_totals();
				$order->set_status( 'processing' );
				$order->save();
				return array( 'id' => $order->get_id(), 'received_url' => $order->get_checkout_order_received_url() );
			}
		);
		// The PHP step of .wordpress-org/blueprints/blueprint.json, run in this WordPress (the Playground path of wp-load.php removed).
		$route(
			'/blueprint-php',
			'POST',
			function ( WP_REST_Request $r ) {
				$code = (string) $r->get_param( 'code' );
				$code = preg_replace( '#^<\?php\s*#', '', $code );
				$code = preg_replace( "#require_once '/wordpress/wp-load.php';#", '', $code );
				eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only bridge.
				return array( 'ok' => true );
			}
		);
		$route(
			'/orders-by-status',
			'GET',
			function () {
				$ids = wc_get_orders( array( 'limit' => -1, 'return' => 'ids', 'payment_method' => 'cod' ) );
				return array( 'ids' => $ids );
			}
		);
	}
);
