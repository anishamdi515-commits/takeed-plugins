<?php
/**
 * Plugin Name: Takeed Payment Monitor E2E bridge (test only)
 * Description: Installed as a mu-plugin by wp-payment-monitor/e2e. Never deploy to production.
 *
 * 1. A fake card gateway ("e2egate") so the shop has a gateway that is not Cash on Delivery.
 * 2. wp_mail is captured (nothing is sent): the daily digest can be read back.
 * 3. REST routes under /wp-json/takpm-e2e/v1/* (guarded by X-E2E-Key) to prepare the shop, create orders with a
 *    given age, status, transaction ID and paid date, run the scan like Action Scheduler does, read the findings,
 *    and take a snapshot of every order and of the stock (proof that the plugin never writes to an order).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// A card gateway that only exists for the tests: it is never used to pay, orders are created by code.
add_action(
	'woocommerce_loaded',
	function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}
		class Takpm_E2E_Gateway extends WC_Payment_Gateway {
			public function __construct() {
				$this->id                 = 'e2egate';
				$this->method_title       = 'Card (E2E)';
				$this->title              = 'Card (E2E)';
				$this->has_fields         = false;
				$this->init_form_fields();
				$this->init_settings();
				$this->enabled = $this->get_option( 'enabled' );
			}
			public function init_form_fields() {
				$this->form_fields = array( 'enabled' => array( 'title' => 'Enable', 'type' => 'checkbox', 'default' => 'no' ) );
			}
		}
	}
);
add_filter(
	'woocommerce_payment_gateways',
	function ( $gateways ) {
		if ( class_exists( 'Takpm_E2E_Gateway' ) ) {
			$gateways[] = 'Takpm_E2E_Gateway';
		}
		return $gateways;
	}
);

// Only /run-scheduler runs the queue: an admin page also starts Action Scheduler's background runner, which could take
// the queued scan first ("Scan now" then saw ran = 0).
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

// Nothing is mailed: the message is kept for the digest scenario.
add_filter(
	'pre_wp_mail',
	function ( $pre, $atts ) {
		$mails   = get_option( 'takpm_e2e_mail', array() );
		$mails[] = array( 'to' => $atts['to'], 'subject' => $atts['subject'], 'message' => $atts['message'] );
		update_option( 'takpm_e2e_mail', $mails, false );
		return true;
	},
	10,
	2
);

// Right-to-left admin on demand.
add_action(
	'init',
	function () {
		if ( get_option( 'takpm_e2e_rtl' ) && isset( $GLOBALS['wp_locale'] ) ) {
			$GLOBALS['wp_locale']->text_direction = 'rtl';
		}
	},
	1
);

/**
 * Sets the "date modified" of an order straight in the database: a WooCommerce save always stamps "now", but a
 * real order that nobody touched for an hour has an old one. The plugin reads it back through the WooCommerce API.
 */
function takpm_e2e_set_modified( $order_id, $ts ) {
	global $wpdb;
	$hpos = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled();
	if ( $hpos ) {
		$wpdb->update( $wpdb->prefix . 'wc_orders', array( 'date_updated_gmt' => gmdate( 'Y-m-d H:i:s', $ts ) ), array( 'id' => $order_id ) );
	} else {
		$wpdb->update(
			$wpdb->posts,
			array( 'post_modified' => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $ts ) ), 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $ts ) ),
			array( 'ID' => $order_id )
		);
	}
	wp_cache_flush();
}

/** Everything a payment monitor must never change: orders, notes, refunds, stock. */
function takpm_e2e_snapshot() {
	$out    = array( 'orders' => array(), 'stock' => array() );
	$orders = wc_get_orders( array( 'type' => 'shop_order', 'limit' => -1, 'status' => array_keys( wc_get_order_statuses() ), 'orderby' => 'ID', 'order' => 'ASC' ) );
	foreach ( $orders as $o ) {
		$m                         = $o->get_date_modified();
		$out['orders'][ $o->get_id() ] = array(
			'status'   => $o->get_status(),
			'total'    => $o->get_total(),
			'txn'      => $o->get_transaction_id(),
			'modified' => $m ? $m->getTimestamp() : 0,
			'refunded' => (string) $o->get_total_refunded(),
			'refunds'  => count( $o->get_refunds() ),
			'notes'    => count( wc_get_order_notes( array( 'order_id' => $o->get_id() ) ) ),
			'meta'     => md5( wp_json_encode( array_map( function ( $m ) { return array( $m->key, $m->value ); }, $o->get_meta_data() ) ) ),
		);
	}
	$pid = (int) get_option( 'takpm_e2e_product' );
	if ( $pid ) {
		$p                  = wc_get_product( $pid );
		$out['stock'][ $pid ] = $p ? $p->get_stock_quantity() : null;
	}
	return $out;
}

add_action(
	'rest_api_init',
	function () {
		$guard = function ( WP_REST_Request $r ) {
			$key = get_option( 'cod_e2e_key' );
			return $key && hash_equals( $key, (string) $r->get_header( 'x-e2e-key' ) );
		};
		$route = function ( $path, $method, $cb ) use ( $guard ) {
			register_rest_route( 'takpm-e2e/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $guard ) );
		};

		$route(
			'/store',
			'GET',
			function () {
				return array(
					'hpos'   => wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled(),
					'wc'     => WC()->version,
					'wp'     => get_bloginfo( 'version' ),
					'as'     => function_exists( 'as_schedule_single_action' ),
					'active' => is_plugin_active( 'takeed-payment-monitor/takeed-payment-monitor.php' ),
					'tz'     => wp_timezone_string(),
				);
			}
		);

		// Shop: one stock-managed product, Cash on Delivery, bank transfer and the fake card gateway, guest checkout,
		// a classic and a block checkout page.
		$route(
			'/setup',
			'POST',
			function () {
				update_option( 'woocommerce_default_country', 'TN' );
				update_option( 'woocommerce_currency', 'TND' );
				update_option( 'woocommerce_price_num_decimals', 3 );
				update_option( 'woocommerce_calc_taxes', 'no' );
				update_option( 'woocommerce_coming_soon', 'no' );
				update_option( 'woocommerce_manage_stock', 'yes' );
				update_option( 'woocommerce_hold_stock_minutes', 60 );
				update_option( 'woocommerce_enable_guest_checkout', 'yes' );
				update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );
				update_option( 'woocommerce_checkout_phone_field', 'required' );
				update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Cash on delivery', 'enable_for_virtual' => 'yes' ) );
				update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes', 'title' => 'Bank transfer' ) );
				update_option( 'woocommerce_e2egate_settings', array( 'enabled' => 'yes' ) );
				$p = new WC_Product_Simple();
				$p->set_name( 'Robe kabyle' );
				$p->set_regular_price( '45.5' );
				$p->set_virtual( true );
				$p->set_manage_stock( true );
				$p->set_stock_quantity( 500 );
				$p->set_status( 'publish' );
				$pid     = $p->save();
				$classic = wp_insert_post( array( 'post_title' => 'Classic checkout', 'post_name' => 'classic-checkout', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '[woocommerce_checkout]' ) );
				$block   = wp_insert_post( array( 'post_title' => 'Block checkout', 'post_name' => 'block-checkout', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout alignwide wc-block-checkout is-loading"><!-- wp:woocommerce/checkout-fields-block --><div class="wp-block-woocommerce-checkout-fields-block"><!-- wp:woocommerce/checkout-contact-information-block --><div class="wp-block-woocommerce-checkout-contact-information-block"></div><!-- /wp:woocommerce/checkout-contact-information-block --><!-- wp:woocommerce/checkout-billing-address-block --><div class="wp-block-woocommerce-checkout-billing-address-block"></div><!-- /wp:woocommerce/checkout-billing-address-block --><!-- wp:woocommerce/checkout-payment-block --><div class="wp-block-woocommerce-checkout-payment-block"></div><!-- /wp:woocommerce/checkout-payment-block --><!-- wp:woocommerce/checkout-actions-block --><div class="wp-block-woocommerce-checkout-actions-block"></div><!-- /wp:woocommerce/checkout-actions-block --></div><!-- /wp:woocommerce/checkout-fields-block --></div><!-- /wp:woocommerce/checkout -->' ) );
				update_option( 'woocommerce_checkout_page_id', $classic );
				update_option( 'takpm_e2e_pages', array( 'classic' => $classic, 'block' => $block ) );
				update_option( 'takpm_e2e_product', $pid );
				return array( 'product' => $pid, 'classic_page' => $classic, 'block_page' => $block );
			}
		);

		$route(
			'/page',
			'POST',
			function ( WP_REST_Request $r ) {
				$pages = get_option( 'takpm_e2e_pages' );
				update_option( 'woocommerce_checkout_page_id', $pages[ $r['which'] ] );
				return array( 'checkout_page' => (int) $pages[ $r['which'] ] );
			}
		);

		// A user with a given role (a customer must not reach the screen, a shop manager must).
		$route(
			'/user',
			'POST',
			function ( WP_REST_Request $r ) {
				$id = wp_insert_user( array( 'user_login' => (string) $r['login'], 'user_pass' => (string) $r['password'], 'user_email' => $r['login'] . '@example.test', 'role' => (string) $r['role'] ) );
				return array( 'id' => is_wp_error( $id ) ? $id->get_error_message() : $id );
			}
		);

		$route(
			'/timezone',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( 'timezone_string', (string) $r['tz'] );
				return array( 'tz' => wp_timezone_string() );
			}
		);

		$route(
			'/settings',
			'POST',
			function ( WP_REST_Request $r ) {
				Takpm_Settings::update( (array) $r->get_json_params() );
				Takpm_Scheduler::sync_digest();
				return Takpm_Settings::all();
			}
		);

		// Orders created by code, with an age, a status, a gateway, a transaction ID and a paid date.
		// p: count, status, gateway, title, txn ("{i}" = running number), created_min (age in minutes),
		//    modified_min (minutes since the last change, default = created_min), paid (bool), total, via
		$route(
			'/create-orders',
			'POST',
			function ( WP_REST_Request $r ) {
				$p   = (array) $r->get_json_params();
				$now = time();
				$ids  = array();
				$uniq = substr( md5( uniqid( '', true ) ), 0, 8 ); // "{i}" in a transaction ID is unique across requests.
				static $n = 0;
				for ( $i = 0; $i < (int) $p['count']; $i++ ) {
					++$n;
					$o = wc_create_order();
					$o->add_product( wc_get_product( (int) get_option( 'takpm_e2e_product' ) ), isset( $p['qty'] ) ? (int) $p['qty'] : 1 );
					$o->set_billing_first_name( 'Client' );
					$o->set_billing_last_name( (string) $n );
					$o->set_billing_phone( sprintf( '2%07d', $n ) );
					$o->set_billing_country( 'TN' );
					$o->set_billing_city( 'Sousse' );
					$o->set_payment_method( isset( $p['gateway'] ) ? (string) $p['gateway'] : 'e2egate' );
					$o->set_payment_method_title( isset( $p['title'] ) ? (string) $p['title'] : 'Card (E2E)' );
					$o->set_created_via( isset( $p['via'] ) ? (string) $p['via'] : 'checkout' );
					$o->set_date_created( $now - (int) $p['created_min'] * 60 );
					$o->calculate_totals();
					if ( ! empty( $p['total'] ) ) {
						$o->set_total( (string) $p['total'] );
					}
					if ( ! empty( $p['txn'] ) ) {
						$o->set_transaction_id( str_replace( '{i}', $uniq . $i, (string) $p['txn'] ) );
					}
					if ( ! empty( $p['paid'] ) ) {
						$o->set_date_paid( $now - (int) $p['created_min'] * 60 + 60 );
					}
					$o->set_status( (string) $p['status'] );
					$o->save();
									takpm_e2e_set_modified( $o->get_id(), $now - (int) ( isset( $p['modified_min'] ) ? $p['modified_min'] : $p['created_min'] ) * 60 );
					$ids[] = $o->get_id();
				}
				$o = wc_get_order( $ids[0] );
				return array( 'ids' => $ids, 'modified_age_min' => (int) round( ( $now - $o->get_date_modified()->getTimestamp() ) / 60 ) );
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

		// A gateway transaction ID, a paid date, an age: what a gateway webhook or an import would leave.
		$route(
			'/edit',
			'POST',
			function ( WP_REST_Request $r ) {
				$order = wc_get_order( (int) $r['id'] );
				$p     = (array) $r->get_json_params();
				if ( isset( $p['txn'] ) ) {
					$order->set_transaction_id( (string) $p['txn'] );
				}
				if ( isset( $p['paid'] ) ) {
					$order->set_date_paid( $p['paid'] ? time() - 3600 : null );
				}
				if ( isset( $p['paid_min'] ) ) {
					$order->set_date_paid( time() - (int) $p['paid_min'] * 60 );
				}
				$order->save();
				if ( isset( $p['modified_min'] ) ) {
					takpm_e2e_set_modified( $order->get_id(), time() - (int) $p['modified_min'] * 60 );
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
				$order->delete( false );
				return array( 'ok' => true );
			}
		);

		// One full scan: start + every batch, like Action Scheduler runs them. "max" stops after that many batches
		// (a scan that is resumed later).
		$route(
			'/scan',
			'POST',
			function ( WP_REST_Request $r ) {
				$max = (int) $r['max'];
				Takpm_Scanner::start();
				$batches = 1;
				$state   = Takpm_Scanner::state();
				while ( 'running' === $state['status'] && ( ! $max || $batches < $max ) && $batches < 200 ) {
					Takpm_Scanner::run_batch();
					++$batches;
					$state = Takpm_Scanner::state();
				}
				return array( 'batches' => $batches, 'state' => $state );
			}
		);

		// One more batch of a scan that is under way (the next Action Scheduler action).
		$route(
			'/scan-batch',
			'POST',
			function () {
				$looked = Takpm_Scanner::run_batch();
				return array( 'looked' => $looked, 'state' => Takpm_Scanner::state() );
			}
		);

		$route(
			'/gateway-stats',
			'GET',
			function ( WP_REST_Request $r ) {
				$source = new Takpm_Orders();
				return array( 'stats' => $source->gateway_stats( (string) $r['gateway'], time(), (int) Takpm_Settings::get( 'silence_hours' ), 7 ), 'ids' => $source->gateway_ids() );
			}
		);

		$route(
			'/scan-state',
			'GET',
			function () {
				return Takpm_Scanner::state();
			}
		);

		$route(
			'/findings',
			'GET',
			function ( WP_REST_Request $r ) {
				$state = (string) $r['state'];
				$res   = Takpm_Store::query( array( 'state' => 'all' === $state ? '' : $state, 'gateway' => (string) $r['gateway'], 'check' => (string) $r['check'], 'per_page' => 200 ) );
				return array( 'total' => $res['total'], 'rows' => $res['rows'], 'summary' => Takpm_Store::summary() );
			}
		);

		// A snoozed finding whose 7 days are over.
		$route(
			'/expire-snooze',
			'POST',
			function () {
				global $wpdb;
				$n = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET snooze_until = %s WHERE state = %s', Takpm_Store::table(), '2000-01-01 00:00:00', 'snoozed' ) );
				return array( 'rows' => (int) $n );
			}
		);

		// Action Scheduler's own runner: runs the due actions (our scan among them).
		$route(
			'/run-scheduler',
			'POST',
			function () {
				$ran = ActionScheduler_QueueRunner::instance()->run( 'E2E' );
				return array( 'ran' => $ran, 'state' => Takpm_Scanner::state() );
			}
		);

		$route(
			'/scheduled',
			'GET',
			function () {
				$out = array();
				foreach ( array( 'takpm_scan_start', 'takpm_scan_batch', 'takpm_digest' ) as $hook ) {
					$next         = as_next_scheduled_action( $hook, array(), 'takpm' );
					$out[ $hook ] = true === $next ? 'running' : ( $next ? (int) $next : false );
				}
				$recurring = as_get_scheduled_actions( array( 'hook' => 'takpm_scan_start', 'group' => 'takpm', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 5 ) );
				$interval  = 0;
				foreach ( $recurring as $a ) {
					$sched = $a->get_schedule();
					if ( method_exists( $sched, 'get_recurrence' ) ) {
						$interval = (int) $sched->get_recurrence();
					}
				}
				$out['scan_interval'] = $interval;
				$out['pending']       = count( $recurring );
				$out['now']           = time();
				return $out;
			}
		);

		$route(
			'/digest',
			'POST',
			function () {
				Takpm_Digest::send();
				return get_option( 'takpm_e2e_mail', array() );
			}
		);

		$route(
			'/mail',
			'GET',
			function () {
				return get_option( 'takpm_e2e_mail', array() );
			}
		);

		$route(
			'/mail-reset',
			'POST',
			function () {
				delete_option( 'takpm_e2e_mail' );
				return array( 'ok' => true );
			}
		);

		$route(
			'/snapshot',
			'GET',
			function () {
				return takpm_e2e_snapshot();
			}
		);

		$route(
			'/rtl',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( 'takpm_e2e_rtl', $r['on'] ? 1 : 0 );
				return array( 'rtl' => (bool) $r['on'] );
			}
		);

		// Deactivate, then delete, in two requests like the Plugins screen: uninstall.php runs with the plugin not loaded.
		$route(
			'/deactivate',
			'POST',
			function () {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				deactivate_plugins( 'takeed-payment-monitor/takeed-payment-monitor.php' );
				return array( 'active' => is_plugin_active( 'takeed-payment-monitor/takeed-payment-monitor.php' ) );
			}
		);
		$route(
			'/uninstall',
			'POST',
			function () {
				global $wpdb;
				$before = takpm_e2e_snapshot();
				$loaded = class_exists( 'Takpm_Plugin', false );
				define( 'WP_UNINSTALL_PLUGIN', 'takeed-payment-monitor/takeed-payment-monitor.php' );
				include WP_PLUGIN_DIR . '/takeed-payment-monitor/uninstall.php';
				$left    = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $wpdb->esc_like( 'takpm_' ) . '%' ) );
				$actions = as_get_scheduled_actions( array( 'group' => 'takpm', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 50 ), 'ids' );
				$tables  = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'takpm_' ) . '%' ) );
				return array(
					'loaded'           => $loaded,
					'table_exists'     => (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'takpm_findings' ) ),
					'tables_left'      => $tables,
					'options_left'     => $left,
					'actions_left'     => count( $actions ),
					'orders_unchanged' => takpm_e2e_snapshot() === $before,
					'orders'           => count( $before['orders'] ),
				);
			}
		);
	}
);
