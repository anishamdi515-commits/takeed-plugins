<?php
/**
 * Plugin Name: Takeed Order Sheet Sync E2E bridge (test only)
 * Description: Installed as a mu-plugin by wp-order-sheets/e2e. Never deploy to production.
 *
 * 1. A fake Google Apps Script web app on pre_http_request: no request leaves the machine. It checks the
 *    signature and the age of every request like the real script, answers like Google (302 to an echo address
 *    that must be read with GET), keeps an in-memory copy of the sheet (upsert by order ID) and can fail on demand
 *    (HTTP 503, timeout, sign-in page, a missing id).
 * 2. REST routes under /wp-json/takeos-e2e/v1/* (guarded by X-E2E-Key) to prepare the shop, change orders, run
 *    the queue and the backfill, and read the queue and the fake sheet.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TAKEOS_E2E_ENDPOINT = 'https://script.google.com/macros/s/AKfycbE2Etest0123456789/exec';
const TAKEOS_E2E_ECHO     = 'https://script.googleusercontent.com/macros/echo';

/** Fake sheet state: tabs, requests, signature failures. */
function takeos_e2e_state() {
	$s = get_option( 'takeos_e2e_sheet', array() );
	return array_merge( array( 'tabs' => array(), 'requests' => 0, 'posts' => 0, 'gets' => 0, 'dirty' => array(), 'bad' => array(), 'echo' => array(), 'batches' => array() ), is_array( $s ) ? $s : array() );
}

function takeos_e2e_json( $code, $data, array $headers = array() ) {
	return array(
		'headers'  => $headers,
		'body'     => is_string( $data ) ? $data : wp_json_encode( $data ),
		'response' => array( 'code' => $code, 'message' => '' ),
		'cookies'  => array(),
		'filename' => null,
	);
}

add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		// The second leg of the Apps Script answer: only GET is accepted, like Google.
		if ( 0 === strpos( $url, TAKEOS_E2E_ECHO ) ) {
			$state = takeos_e2e_state();
			++$state['gets'];
			// The second leg must be a bare GET: no body, no content type, nothing of the signature.
			$h = array_change_key_case( isset( $args['headers'] ) ? (array) $args['headers'] : array(), CASE_LOWER );
			if ( ( isset( $args['body'] ) && '' !== (string) $args['body'] ) || isset( $h['content-type'] ) || false !== stripos( $url . wp_json_encode( $h ), 'sig' ) ) {
				$state['dirty'][] = $url;
			}
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
			$key = isset( $q['user_content_key'] ) ? $q['user_content_key'] : '';
			if ( 'GET' !== strtoupper( isset( $args['method'] ) ? $args['method'] : 'GET' ) ) {
				update_option( 'takeos_e2e_sheet', $state, false );
				return takeos_e2e_json( 405, '<html><body>Method not allowed</body></html>' );
			}
			if ( 'loop' === $key ) {
				update_option( 'takeos_e2e_sheet', $state, false );
				return takeos_e2e_json( 302, '', array( 'location' => TAKEOS_E2E_ECHO . '?user_content_key=loop&lib=E2E' ) );
			}
			$answer = isset( $state['echo'][ $key ] ) ? $state['echo'][ $key ] : array( 'ok' => false, 'error' => 'gone' );
			unset( $state['echo'][ $key ] );
			update_option( 'takeos_e2e_sheet', $state, false );
			return takeos_e2e_json( 200, $answer );
		}
		if ( 0 !== strpos( $url, 'https://script.google.com/macros/s/' ) ) {
			return $pre;
		}
		if ( 'POST' !== strtoupper( isset( $args['method'] ) ? $args['method'] : 'GET' ) ) {
			return takeos_e2e_json( 405, 'POST only' );
		}

		$state = takeos_e2e_state();
		++$state['requests'];
		++$state['posts'];
		$mock = get_option( 'takeos_e2e_mock', array( 'mode' => 'ok', 'fail' => 0 ) );

		// Failure modes, for the next "fail" requests.
		if ( 'ok' !== $mock['mode'] && (int) $mock['fail'] > 0 ) {
			--$mock['fail'];
			update_option( 'takeos_e2e_mock', $mock, false );
			update_option( 'takeos_e2e_sheet', $state, false );
			switch ( $mock['mode'] ) {
				case '503':
					return takeos_e2e_json( 503, '<html><body>Service unavailable</body></html>' );
				case 'timeout':
					return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received' );
				case 'loop':
					return takeos_e2e_json( 302, '', array( 'location' => TAKEOS_E2E_ECHO . '?user_content_key=loop&lib=E2E' ) );
				case 'httploc':
					return takeos_e2e_json( 302, '', array( 'location' => 'http://script.googleusercontent.com/macros/echo?user_content_key=x' ) );
				case 'html':
					return takeos_e2e_json( 200, '<!DOCTYPE html><html><head><title>Sign in - Google Accounts</title></head><body></body></html>' );
			}
		}

		// Like the real script: signature with the shop's secret, at most 5 minutes old.
		$body   = json_decode( (string) $args['body'], true );
		$secret = (string) Takeos_Settings::get( 'secret' );
		$events = is_array( $body ) && isset( $body['events'] ) ? $body['events'] : null;
		$answer = null;
		if ( ! is_array( $events ) ) {
			$answer = array( 'ok' => false, 'error' => 'bad_request' );
		} elseif ( abs( time() - (int) $body['ts'] ) > 300 ) {
			$answer = array( 'ok' => false, 'error' => 'stale' );
		} else {
			$expect = hash_hmac( 'sha256', $body['ts'] . '.' . $body['nonce'] . '.' . json_encode( $events, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS ), $secret );
			if ( ! hash_equals( $expect, (string) $body['sig'] ) ) {
				$answer           = array( 'ok' => false, 'error' => 'bad_signature' );
				$state['bad'][]   = (int) $body['ts'];
			}
		}
		if ( null === $answer ) {
			$ids  = array();
			$drop = isset( $mock['drop'] ) ? array_map( 'strval', (array) $mock['drop'] ) : array();
			$size = 0;
			foreach ( $events as $e ) {
				if ( 'ping' === $e['type'] ) {
					continue;
				}
				$tab = (string) $e['sheet'];
				if ( ! isset( $state['tabs'][ $tab ] ) ) {
					$state['tabs'][ $tab ] = array( 'headers' => array(), 'rows' => array() );
				}
				if ( 'headers' === $e['type'] ) {
					$state['tabs'][ $tab ]['headers'] = $e['row'];
				} elseif ( 'upsert' === $e['type'] && ! in_array( (string) $e['id'], $drop, true ) ) {
					// Upsert by column A, like Code.gs: update the row of that order, or add it at the end.
					$found = false;
					foreach ( $state['tabs'][ $tab ]['rows'] as $i => $row ) {
						if ( (string) $row[0] === (string) $e['id'] ) {
							$state['tabs'][ $tab ]['rows'][ $i ] = $e['row'];
							$found                              = true;
						}
					}
					if ( ! $found ) {
						$state['tabs'][ $tab ]['rows'][] = $e['row'];
					}
					$ids[] = (string) $e['id'];
					++$size;
				}
			}
			$state['batches'][] = $size;
			$answer             = array( 'ok' => true, 'ids' => array_values( array_unique( $ids ) ) );
		}
		// Google answers the POST with a 302 to an echo address that holds the result.
		$key                    = wp_generate_password( 20, false );
		$state['echo'][ $key ] = $answer;
		update_option( 'takeos_e2e_sheet', $state, false );
		return takeos_e2e_json( 302, '', array( 'location' => TAKEOS_E2E_ECHO . '?user_content_key=' . $key . '&lib=E2E' ) );
	},
	10,
	3
);

// Orders created while "muted" are not queued (past orders for the backfill scenarios).
add_filter(
	'takeos_should_send',
	function ( $send ) {
		return get_option( 'takeos_e2e_mute' ) ? false : $send;
	}
);

// Right-to-left admin on demand.
add_action(
	'init',
	function () {
		if ( get_option( 'takeos_e2e_rtl' ) && isset( $GLOBALS['wp_locale'] ) ) {
			$GLOBALS['wp_locale']->text_direction = 'rtl';
		}
	},
	1
);

add_action(
	'rest_api_init',
	function () {
		$guard = function ( WP_REST_Request $r ) {
			$key = get_option( 'cod_e2e_key' );
			return $key && hash_equals( $key, (string) $r->get_header( 'x-e2e-key' ) );
		};
		$route = function ( $path, $method, $cb ) use ( $guard ) {
			register_rest_route( 'takeos-e2e/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $guard ) );
		};
		$queue = function ( $order_id = 0 ) {
			global $wpdb;
			$table = $wpdb->prefix . 'takeos_queue';
			if ( $order_id ) {
				return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $table . ' WHERE order_id = %d ORDER BY id', $order_id ), ARRAY_A );
			}
			return $wpdb->get_results( 'SELECT * FROM ' . $table . ' ORDER BY id', ARRAY_A );
		};

		$route(
			'/store',
			'GET',
			function () {
				return array(
					'hpos' => wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled(),
					'wc'   => WC()->version,
					'wp'   => get_bloginfo( 'version' ),
					'as'   => function_exists( 'as_schedule_single_action' ),
					'active' => is_plugin_active( 'takeed-order-sheet-sync/takeed-order-sheet-sync.php' ),
				);
			}
		);

		// Shop: one product, Cash on Delivery and bank transfer, guest checkout, a classic and a block checkout page.
		$route(
			'/setup',
			'POST',
			function () {
				update_option( 'woocommerce_default_country', 'TN' );
				update_option( 'woocommerce_currency', 'TND' );
				update_option( 'woocommerce_price_num_decimals', 3 );
				update_option( 'woocommerce_calc_taxes', 'no' );
				update_option( 'woocommerce_coming_soon', 'no' );
				update_option( 'woocommerce_enable_guest_checkout', 'yes' );
				update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );
				update_option( 'woocommerce_checkout_phone_field', 'required' );
				update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Cash on delivery', 'enable_for_virtual' => 'yes' ) );
				update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes', 'title' => 'Bank transfer' ) );
				$p = new WC_Product_Simple();
				$p->set_name( 'Robe kabyle' );
				$p->set_regular_price( '45.5' );
				$p->set_virtual( true );
				$p->set_status( 'publish' );
				$pid     = $p->save();
				$classic = wp_insert_post( array( 'post_title' => 'Classic checkout', 'post_name' => 'classic-checkout', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '[woocommerce_checkout]' ) );
				$block   = wp_insert_post( array( 'post_title' => 'Block checkout', 'post_name' => 'block-checkout', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout alignwide wc-block-checkout is-loading"><!-- wp:woocommerce/checkout-fields-block --><div class="wp-block-woocommerce-checkout-fields-block"><!-- wp:woocommerce/checkout-contact-information-block --><div class="wp-block-woocommerce-checkout-contact-information-block"></div><!-- /wp:woocommerce/checkout-contact-information-block --><!-- wp:woocommerce/checkout-billing-address-block --><div class="wp-block-woocommerce-checkout-billing-address-block"></div><!-- /wp:woocommerce/checkout-billing-address-block --><!-- wp:woocommerce/checkout-payment-block --><div class="wp-block-woocommerce-checkout-payment-block"></div><!-- /wp:woocommerce/checkout-payment-block --><!-- wp:woocommerce/checkout-actions-block --><div class="wp-block-woocommerce-checkout-actions-block"></div><!-- /wp:woocommerce/checkout-actions-block --></div><!-- /wp:woocommerce/checkout-fields-block --></div><!-- /wp:woocommerce/checkout -->' ) );
				update_option( 'woocommerce_checkout_page_id', $classic );
				update_option( 'takeos_e2e_pages', array( 'classic' => $classic, 'block' => $block ) );
				update_option( 'takeos_e2e_product', $pid );
				Takeos_Settings::update( array( 'endpoint' => TAKEOS_E2E_ENDPOINT, 'sheet' => 'Orders' ) );
				return array( 'product' => $pid, 'classic_page' => $classic, 'block_page' => $block, 'secret' => Takeos_Settings::get( 'secret' ) );
			}
		);

		$route(
			'/page',
			'POST',
			function ( WP_REST_Request $r ) {
				$pages = get_option( 'takeos_e2e_pages' );
				update_option( 'woocommerce_checkout_page_id', $pages[ $r['which'] ] );
				return array( 'checkout_page' => (int) $pages[ $r['which'] ] );
			}
		);

		$route(
			'/settings',
			'POST',
			function ( WP_REST_Request $r ) {
				$p = (array) $r->get_json_params();
				if ( isset( $p['columns'] ) ) {
					Takeos_Settings::update( array( 'columns' => Takeos_Columns::sanitize( $p['columns'] ) ) );
				}
				if ( isset( $p['endpoint'] ) ) {
					Takeos_Settings::update( array( 'endpoint' => Takeos_Settings::sanitize_endpoint( $p['endpoint'] ) ) );
				}
				if ( isset( $p['sheet'] ) ) {
					Takeos_Settings::update( array( 'sheet' => Takeos_Settings::sanitize_sheet( $p['sheet'] ) ) );
				}
				return Takeos_Settings::all();
			}
		);

		// Fake web app behaviour: mode ok|503|timeout|html for the next "fail" requests, "drop" ids left out.
		$route(
			'/mock',
			'POST',
			function ( WP_REST_Request $r ) {
				$p = (array) $r->get_json_params();
				update_option( 'takeos_e2e_mock', array( 'mode' => isset( $p['mode'] ) ? $p['mode'] : 'ok', 'fail' => isset( $p['fail'] ) ? (int) $p['fail'] : 0, 'drop' => isset( $p['drop'] ) ? (array) $p['drop'] : array() ), false );
				return get_option( 'takeos_e2e_mock' );
			}
		);

		$route(
			'/sheet',
			'GET',
			function () {
				$s = takeos_e2e_state();
				unset( $s['echo'] );
				return $s;
			}
		);

		$route(
			'/sheet-reset',
			'POST',
			function () {
				delete_option( 'takeos_e2e_sheet' );
				return array( 'ok' => true );
			}
		);

		$route(
			'/queue',
			'GET',
			function ( WP_REST_Request $r ) use ( $queue ) {
				return array( 'rows' => $queue( (int) $r['order'] ), 'counts' => Takeos_Queue::counts() );
			}
		);

		$route(
			'/mute',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( 'takeos_e2e_mute', $r['on'] ? 1 : 0 );
				return array( 'mute' => (bool) $r['on'] );
			}
		);

		// Every waiting row due now (instead of waiting for the debounce or a back-off delay).
		$route(
			'/fast-forward',
			'POST',
			function () {
				global $wpdb;
				$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . $wpdb->prefix . 'takeos_queue SET next_try = %s WHERE status = %s', '2000-01-01 00:00:00', 'pending' ) );
				return array( 'rows' => (int) $n );
			}
		);

		// One run of the queue, exactly what Action Scheduler calls.
		$route(
			'/process',
			'POST',
			function () {
				return array( 'sent' => Takeos_Dispatcher::run(), 'counts' => Takeos_Queue::counts() );
			}
		);

		// Action Scheduler's own runner: runs the due actions (our queue run among them).
		$route(
			'/run-scheduler',
			'POST',
			function () {
				$pending = as_get_scheduled_actions( array( 'group' => 'takeos', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 50 ), 'ids' );
				$ran     = ActionScheduler_QueueRunner::instance()->run( 'E2E' );
				return array( 'pending_before' => count( $pending ), 'ran' => $ran, 'counts' => Takeos_Queue::counts() );
			}
		);

		$route(
			'/scheduled',
			'GET',
			function () {
				$out = array();
				foreach ( array( 'takeos_process_queue', 'takeos_backfill_batch', 'takeos_watchdog' ) as $hook ) {
					$next         = as_next_scheduled_action( $hook, array(), 'takeos' );
					$out[ $hook ] = true === $next ? 'running' : ( $next ? (int) $next - time() : false );
				}
				return $out;
			}
		);

		$route(
			'/status',
			'POST',
			function ( WP_REST_Request $r ) {
				$order = wc_get_order( (int) $r['id'] );
				$order->update_status( (string) $r['status'], 'e2e: status set' );
				return array( 'status' => wc_get_order( (int) $r['id'] )->get_status() );
			}
		);

		// Several saves of one order in one request (an admin edit, a plugin, a webhook).
		$route(
			'/edit',
			'POST',
			function ( WP_REST_Request $r ) {
				$order = wc_get_order( (int) $r['id'] );
				$p     = (array) $r->get_json_params();
				if ( isset( $p['phone'] ) ) {
					$order->set_billing_phone( (string) $p['phone'] );
					$order->save();
				}
				if ( isset( $p['note'] ) ) {
					$order->set_customer_note( (string) $p['note'] );
					$order->save();
				}
				if ( isset( $p['first_name'] ) ) {
					$order->set_billing_first_name( (string) $p['first_name'] );
					$order->save();
				}
				for ( $i = 0; $i < (int) ( isset( $p['saves'] ) ? $p['saves'] : 0 ); $i++ ) {
					$order->update_meta_data( '_e2e_touch', $i );
					$order->save();
				}
				return array( 'ok' => true );
			}
		);

		$route(
			'/refund',
			'POST',
			function ( WP_REST_Request $r ) {
				$refund = wc_create_refund( array( 'order_id' => (int) $r['id'], 'amount' => (string) $r['amount'], 'reason' => 'e2e' ) );
				return array( 'refund' => is_wp_error( $refund ) ? $refund->get_error_message() : $refund->get_id(), 'status' => wc_get_order( (int) $r['id'] )->get_status() );
			}
		);

		$route(
			'/trash',
			'POST',
			function ( WP_REST_Request $r ) {
				$order = wc_get_order( (int) $r['id'] );
				if ( ! empty( $r['legacy'] ) ) {
					wp_trash_post( (int) $r['id'] ); // The Trash link of the posts orders list.
				} else {
					$order->delete( false );
				}
				return array( 'ok' => true );
			}
		);

		// Orders created by code, with a creation date and a status (past orders for the backfill).
		$route(
			'/create-orders',
			'POST',
			function ( WP_REST_Request $r ) {
				$p   = (array) $r->get_json_params();
				$ids = array();
				for ( $i = 0; $i < (int) $p['count']; $i++ ) {
					$o = wc_create_order();
					$o->add_product( wc_get_product( (int) get_option( 'takeos_e2e_product' ) ), 1 );
					$o->set_billing_first_name( 'Client' );
					$o->set_billing_last_name( (string) ( $i + 1 ) );
					$o->set_billing_phone( sprintf( '2%07d', $i + 1 ) );
					$o->set_billing_country( 'TN' );
					$o->set_billing_city( 'Sousse' );
					$o->set_payment_method( 'cod' );
					$o->set_payment_method_title( 'Cash on delivery' );
					$o->set_date_created( (string) $p['date'] . ' 12:00:00' );
					$o->calculate_totals();
					$o->set_status( (string) $p['status'] );
					$ids[] = $o->save();
				}
				return array( 'ids' => $ids );
			}
		);

		$route(
			'/backfill',
			'POST',
			function ( WP_REST_Request $r ) {
				$p     = (array) $r->get_json_params();
				$state = Takeos_Backfill::start( isset( $p['from'] ) ? $p['from'] : '', isset( $p['to'] ) ? $p['to'] : '', isset( $p['statuses'] ) ? (array) $p['statuses'] : array() );
				return is_wp_error( $state ) ? array( 'error' => $state->get_error_message() ) : $state;
			}
		);

		$route(
			'/backfill-batch',
			'POST',
			function () {
				return array( 'queued' => Takeos_Backfill::run_batch(), 'state' => Takeos_Backfill::state() );
			}
		);

		$route(
			'/backfill-cancel',
			'POST',
			function () {
				Takeos_Backfill::cancel();
				return Takeos_Backfill::state();
			}
		);

		$route(
			'/rtl',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( 'takeos_e2e_rtl', $r['on'] ? 1 : 0 );
				return array( 'rtl' => (bool) $r['on'] );
			}
		);

		// Deactivate + delete the plugin the way WordPress does: run its uninstall.php.
		$route(
			'/uninstall',
			'POST',
			function () {
				global $wpdb;
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				deactivate_plugins( 'takeed-order-sheet-sync/takeed-order-sheet-sync.php' );
				define( 'WP_UNINSTALL_PLUGIN', 'takeed-order-sheet-sync/takeed-order-sheet-sync.php' );
				include WP_PLUGIN_DIR . '/takeed-order-sheet-sync/uninstall.php';
				$left    = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $wpdb->esc_like( 'takeos_' ) . '%' ) );
				$actions = as_get_scheduled_actions( array( 'group' => 'takeos', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 50 ), 'ids' );
				return array(
					'table_exists' => (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'takeos_queue' ) ),
					'options_left' => $left,
					'actions_left' => count( $actions ),
				);
			}
		);
	}
);
