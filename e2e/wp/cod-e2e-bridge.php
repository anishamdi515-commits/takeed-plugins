<?php
/**
 * Plugin Name: COD Confirm E2E bridge (test only)
 * Description: Installed as a mu-plugin by the e2e harness. Never deploy to production.
 *
 * - Rewrites https://graph.facebook.com/* to the fake Graph API.
 * - Lets the harness configure takeed-cod-order-confirmation (option codcw_settings),
 *   create WooCommerce COD orders (firing woocommerce_checkout_order_processed),
 *   read the plugin's order meta, move the clock and run the codcw_tick cron hook
 *   through /wp-json/cod-e2e/v1/* (guarded by X-E2E-Key).
 * - Records wp_mail() instead of sending, and shows the recorded mails in
 *   Tools → E2E mail log (a local mail catcher for the screenshots).
 */

namespace {

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function cod_e2e_config() {
	return (array) get_option( 'cod_e2e_config', array() );
}

// Send Graph API traffic to the fake server.
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		static $inside = false;
		$cfg = cod_e2e_config();
		if ( $inside || empty( $cfg['graphBaseUrl'] ) || ! preg_match( '#^https://graph\.facebook\.com(/.*)$#', $url, $m ) ) {
			return $pre;
		}
		$inside                     = true;
		$args['reject_unsafe_urls'] = false;
		$res                        = wp_remote_request( rtrim( $cfg['graphBaseUrl'], '/' ) . $m[1], $args );
		$inside                     = false;
		return $res;
	},
	10,
	3
);

add_action(
	'rest_api_init',
	function () {
		$guard = function ( WP_REST_Request $r ) {
			$key = get_option( 'cod_e2e_key' );
			return $key && hash_equals( $key, (string) $r->get_header( 'x-e2e-key' ) );
		};
		$route = function ( $path, $method, $cb ) use ( $guard ) {
			register_rest_route( 'cod-e2e/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $guard ) );
		};

		$route(
			'/configure',
			'POST',
			function ( WP_REST_Request $r ) {
				$cfg = (array) $r->get_json_params();
				update_option( 'cod_e2e_config', $cfg, false );
				update_option(
					'codcw_settings',
					array(
						'access_token'      => $cfg['accessToken'],
						'phone_number_id'   => $cfg['phoneNumberId'],
						'app_secret'        => $cfg['appSecret'],
						'verify_token'      => $cfg['verifyToken'],
						'template_confirm'  => 'cod_order_confirmation',
						'template_reminder' => 'cod_order_reminder',
						'reminder_hours'    => 6,
						'language'          => 'ar',
					)
				);
				return array( 'ok' => true );
			}
		);

		$route(
			'/order',
			'POST',
			function ( WP_REST_Request $r ) {
				if ( ! function_exists( 'wc_create_order' ) ) {
					return new WP_Error( 'cod_e2e_no_wc', 'WooCommerce is not active', array( 'status' => 501 ) );
				}
				return array( 'id' => (string) cod_e2e_create_wc_order( (array) $r->get_json_params() ) );
			}
		);

		$route(
			'/order/(?P<id>[\w.-]+)',
			'GET',
			function ( WP_REST_Request $r ) {
				$wc = function_exists( 'wc_get_order' ) ? wc_get_order( $r['id'] ) : null;
				if ( ! $wc ) {
					return new WP_Error( 'cod_e2e_not_found', 'order not found', array( 'status' => 404 ) );
				}
				return array(
					'status'    => $wc->get_meta( '_codcw_state' ),
					'slot'      => $wc->get_meta( '_codcw_slot' ) ?: null,
					'address'   => $wc->get_shipping_address_1(),
					'wc_status' => $wc->get_status(),
					'edit_url'  => $wc->get_edit_order_url(),
					// Oldest first, like the harness's other targets.
					'notes'     => array_values( array_map( function ( $n ) { return $n->content; }, array_reverse( wc_get_order_notes( array( 'order_id' => $wc->get_id() ) ) ) ) ),
				);
			}
		);

		// Sets order meta the plugin itself writes (for example _codcw_state), to prepare a packing slip scenario.
		$route(
			'/meta',
			'POST',
			function ( WP_REST_Request $r ) {
				$d  = (array) $r->get_json_params();
				$wc = wc_get_order( $d['id'] );
				if ( ! $wc ) {
					return new WP_Error( 'cod_e2e_not_found', 'order not found', array( 'status' => 404 ) );
				}
				$wc->update_meta_data( $d['key'], $d['value'] );
				$wc->save();
				return array( 'ok' => true );
			}
		);

		// A user with a role and a known password, to log in as a shop manager, a customer, ... (packing slip scenarios).
		// The Quick Confirm setup wizard redirects the first manager once after activation: scripts that are not about it drop the flag.
		$route(
			'/clear-wizard-redirect',
			'POST',
			function () {
				delete_option( 'codcw_wizard_redirect' );
				return array( 'ok' => true );
			}
		);
		$route(
			'/user',
			'POST',
			function ( WP_REST_Request $r ) {
				$d  = (array) $r->get_json_params();
				$id = wp_insert_user(
					array(
						'user_login' => $d['login'],
						'user_pass'  => $d['password'],
						'user_email' => $d['login'] . '@example.test',
						'role'       => $d['role'],
					)
				);
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				return array( 'id' => $id );
			}
		);

		// Which order storage WooCommerce really uses, so an HPOS run cannot silently fall back to posts.
		$route(
			'/store',
			'GET',
			function () {
				return array(
					'hpos' => class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(),
					'sync' => get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ),
				);
			}
		);

		$route(
			'/clock',
			'POST',
			function ( WP_REST_Request $r ) {
				$offset = (int) get_option( 'cod_e2e_clock_offset', 0 ) + (int) $r->get_param( 'advanceSeconds' );
				update_option( 'cod_e2e_clock_offset', $offset, false );
				return array( 'offset' => $offset );
			}
		);

		$route(
			'/summary',
			'POST',
			function () {
				do_action( 'codcw_daily_summary', time() + (int) get_option( 'cod_e2e_clock_offset', 0 ) ); // Scheduler::send_summary( $now )
				return array( 'ok' => true );
			}
		);

		$route(
			'/mail',
			'GET',
			function () {
				return (array) get_option( 'cod_e2e_mail', array() );
			}
		);

		$route(
			'/scheduler',
			'POST',
			function () {
				do_action( 'codcw_tick', time() + (int) get_option( 'cod_e2e_clock_offset', 0 ) ); // Scheduler::tick( $now )
				return array( 'ok' => true );
			}
		);
	}
);

function cod_e2e_create_wc_order( array $d ) {
	$order = wc_create_order();
	$order->set_billing_first_name( $d['name'] ?? '' );
	$order->set_billing_phone( $d['phone'] ?? '' );
	$order->set_billing_country( 'TN' );
	$order->set_billing_address_1( $d['address'] ?? '' );
	$order->set_shipping_address_1( $d['address'] ?? '' );
	$order->set_currency( $d['currency'] ?? 'MAD' );
	$order->set_payment_method( $d['paymentMethod'] ?? 'cod' );
	// Optional fields (packing slip scenarios); absent keys leave the order exactly as before.
	if ( isset( $d['lastName'] ) ) {
		$order->set_billing_last_name( $d['lastName'] );
	}
	if ( isset( $d['city'] ) ) {
		$order->set_billing_city( $d['city'] );
		$order->set_shipping_city( $d['city'] );
	}
	if ( isset( $d['note'] ) ) {
		$order->set_customer_note( $d['note'] );
	}
	foreach ( (array) ( $d['items'] ?? array() ) as $line ) {
		$product = new WC_Order_Item_Product();
		$product->set_name( $line[0] );
		$product->set_quantity( (int) $line[1] );
		$order->add_item( $product );
	}
	$fee = new WC_Order_Item_Fee();
	$fee->set_name( 'E2E items' );
	$fee->set_total( (string) ( $d['total'] ?? 0 ) );
	$order->add_item( $fee );
	$order->calculate_totals( false );
	$order->save();
	$order->update_status( 'processing' );
	// What the classic checkout fires after creating the order (the plugin listens to it).
	do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
	return $order->get_id();
}

// WooCommerce's own e-mails (new order, cancelled order, ...) are not the plugin's: keep them out of the
// recorded seller e-mails, so the scenarios count only what the plugin sends.
add_filter(
	'woocommerce_mail_callback',
	function () {
		return '__return_true';
	}
);

// Record seller e-mails instead of sending them.
add_filter(
	'pre_wp_mail',
	function ( $null, $atts ) {
		$mail   = (array) get_option( 'cod_e2e_mail', array() );
		$mail[] = array( 'to' => $atts['to'], 'subject' => $atts['subject'], 'body' => $atts['message'] );
		update_option( 'cod_e2e_mail', $mail, false );
		return true;
	},
	10,
	2
);

// Local mail catcher: the recorded e-mails, newest first (Tools → E2E mail log).
add_action(
	'admin_menu',
	function () {
		add_management_page(
			'E2E mail log',
			'E2E mail log',
			'manage_options',
			'cod-e2e-mail',
			function () {
				echo '<div class="wrap"><h1>E2E mail log</h1>';
				foreach ( array_reverse( (array) get_option( 'cod_e2e_mail', array() ) ) as $i => $m ) {
					printf(
						'<div class="card cod-e2e-mail" data-subject="%s" style="max-width:640px"><p><strong>To:</strong> %s<br><strong>Subject:</strong> %s</p><pre style="white-space:pre-wrap;font:13px/1.5 -apple-system,BlinkMacSystemFont,sans-serif">%s</pre></div>',
						esc_attr( $m['subject'] ),
						esc_html( is_array( $m['to'] ) ? implode( ', ', $m['to'] ) : $m['to'] ),
						esc_html( $m['subject'] ),
						esc_html( $m['body'] )
					);
				}
				echo '</div>';
			}
		);
	}
);
}

// The plugin's unqualified time() calls resolve to this namespaced function first, so the plugin
// and the cron hooks share the harness clock offset.
namespace CodConfirm\WP {
	function time() {
		return \time() + (int) \get_option( 'cod_e2e_clock_offset', 0 );
	}
}
