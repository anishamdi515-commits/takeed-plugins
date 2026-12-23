<?php
/**
 * Plugin Name: Takeed Refusal Guard E2E bridge (test only)
 * Description: Installed as a mu-plugin by wp-refusal-guard/e2e. Never deploy to production.
 *
 * Lets the test runner prepare the shop (product, COD, checkout pages), configure the plugin,
 * mark orders refused, read orders and records, run the uninstall, through /wp-json/takrg-e2e/v1/*
 * (guarded by X-E2E-Key). Checkouts themselves are placed over real HTTP by the runner.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Fault injection: makes the risk decision throw, to prove that a failure of the plugin never stops an order.
add_action(
	'plugins_loaded',
	function () {
		if ( get_option( 'takrg_e2e_fault' ) ) {
			add_filter(
				'takrg_is_risky',
				function () {
					throw new RuntimeException( 'e2e injected failure' );
				}
			);
		}
	},
	99
);

// Right-to-left admin on demand (RTL layout check): WordPress picks the *-rtl.css files when the locale is RTL.
add_action(
	'init',
	function () {
		if ( get_option( 'takrg_e2e_rtl' ) && isset( $GLOBALS['wp_locale'] ) ) {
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
			register_rest_route( 'takrg-e2e/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $guard ) );
		};

		$route(
			'/store',
			'GET',
			function () {
				return array(
					'hpos' => wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled(),
					'sync' => get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ),
					'wc'   => WC()->version,
					'wp'   => get_bloginfo( 'version' ),
				);
			}
		);

		// Shop for the checkouts: one virtual product, Cash on Delivery on, guest checkout, a classic and a block checkout page.
		$route(
			'/setup',
			'POST',
			function () {
				update_option( 'woocommerce_default_country', 'TN' );
				update_option( 'woocommerce_currency', 'TND' );
				update_option( 'woocommerce_calc_taxes', 'no' );
				update_option( 'woocommerce_coming_soon', 'no' );
				update_option( 'woocommerce_enable_guest_checkout', 'yes' );
				update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );
				update_option( 'woocommerce_checkout_phone_field', 'required' );
				update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Cash on delivery', 'enable_for_virtual' => 'yes' ) );
				update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes', 'title' => 'Bank transfer' ) );
				$p = new WC_Product_Simple();
				$p->set_name( 'Test product' );
				$p->set_regular_price( '10' );
				$p->set_virtual( true );
				$p->set_status( 'publish' );
				$pid     = $p->save();
				$classic = wp_insert_post( array( 'post_title' => 'Classic checkout', 'post_name' => 'classic-checkout', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '[woocommerce_checkout]' ) );
				$block   = wp_insert_post( array( 'post_title' => 'Block checkout', 'post_name' => 'block-checkout', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout alignwide wc-block-checkout is-loading"><!-- wp:woocommerce/checkout-fields-block --><div class="wp-block-woocommerce-checkout-fields-block"><!-- wp:woocommerce/checkout-contact-information-block --><div class="wp-block-woocommerce-checkout-contact-information-block"></div><!-- /wp:woocommerce/checkout-contact-information-block --><!-- wp:woocommerce/checkout-billing-address-block --><div class="wp-block-woocommerce-checkout-billing-address-block"></div><!-- /wp:woocommerce/checkout-billing-address-block --><!-- wp:woocommerce/checkout-payment-block --><div class="wp-block-woocommerce-checkout-payment-block"></div><!-- /wp:woocommerce/checkout-payment-block --><!-- wp:woocommerce/checkout-actions-block --><div class="wp-block-woocommerce-checkout-actions-block"></div><!-- /wp:woocommerce/checkout-actions-block --></div><!-- /wp:woocommerce/checkout-fields-block --></div><!-- /wp:woocommerce/checkout -->' ) );
				update_option( 'woocommerce_checkout_page_id', $classic );
				update_option( 'takrg_e2e_pages', array( 'classic' => $classic, 'block' => $block ) );
				return array( 'product' => $pid, 'classic_page' => $classic, 'block_page' => $block );
			}
		);

		$route(
			'/page',
			'POST',
			function ( WP_REST_Request $r ) {
				$pages = get_option( 'takrg_e2e_pages' );
				update_option( 'woocommerce_checkout_page_id', $pages[ $r['which'] ] );
				return array( 'checkout_page' => (int) $pages[ $r['which'] ] );
			}
		);

		$route(
			'/configure',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( 'takrg_settings', TAKRG_Settings::sanitize( (array) $r->get_json_params() ) );
				return TAKRG_Settings::all();
			}
		);

		$route(
			'/configure-read',
			'POST',
			function () {
				return TAKRG_Settings::all();
			}
		);

		$route(
			'/status',
			'POST',
			function ( WP_REST_Request $r ) {
				$order = wc_get_order( (int) $r['id'] );
				$order->update_status( (string) $r['status'], 'e2e: status set' );
				return array( 'status' => $order->get_status() );
			}
		);

		$route(
			'/order/(?P<id>\d+)',
			'GET',
			function ( WP_REST_Request $r ) {
				$o = wc_get_order( (int) $r['id'] );
				if ( ! $o ) {
					return new WP_Error( 'none', 'no order', array( 'status' => 404 ) );
				}
				$notes = array_map( function ( $n ) { return wp_strip_all_tags( $n->content ); }, wc_get_order_notes( array( 'order_id' => $o->get_id() ) ) );
				return array(
					'id'      => $o->get_id(),
					'status'  => $o->get_status(),
					'payment' => $o->get_payment_method(),
					'phone'   => $o->get_billing_phone(),
					'risk'    => $o->get_meta( '_takrg_risk' ),
					'notes'   => array_values( $notes ),
				);
			}
		);

		$route(
			'/records',
			'GET',
			function () {
				global $wpdb;
				return array(
					'rows'  => TAKRG_Store::all( 200 ),
					'table' => $wpdb->prefix . 'takrg_refusals',
				);
			}
		);

		// Screenshots: seed a customer's refusals directly.
		$route(
			'/seed',
			'POST',
			function ( WP_REST_Request $r ) {
				$ids = array();
				foreach ( (array) $r->get_json_params() as $row ) {
					$ids[] = TAKRG_Store::add( TAKRG_Phone::normalize( $row['phone'] ?? '', 'TN' ), $row['email'] ?? '', 0, $row['source'] ?? 'manual' );
				}
				return $ids;
			}
		);

		$route(
			'/reset-settings',
			'POST',
			function () {
				delete_option( 'takrg_settings' );
				delete_option( 'takrg_breaker' );
				delete_option( 'takrg_e2e_fault' );
				global $wpdb;
				$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'takrg_log' );
				return TAKRG_Settings::all();
			}
		);

		$route(
			'/fault',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( 'takrg_e2e_fault', $r['on'] ? 1 : 0 );
				return array( 'fault' => (bool) $r['on'] );
			}
		);

		$route(
			'/breaker',
			'GET',
			function () {
				return array( 'tripped' => TAKRG_Breaker::is_tripped() );
			}
		);

		$route(
			'/breaker-reset',
			'POST',
			function () {
				TAKRG_Breaker::reset();
				return array( 'tripped' => TAKRG_Breaker::is_tripped() );
			}
		);

		$route(
			'/log',
			'GET',
			function () {
				return TAKRG_Log::all( 100 );
			}
		);

		$route(
			'/rule',
			'POST',
			function ( WP_REST_Request $r ) {
				return array( 'id' => TAKRG_Rules::add( (string) $r['type'], (string) $r['value'], 'TN' ) );
			}
		);

		$route(
			'/truncate-records',
			'POST',
			function () {
				global $wpdb;
				$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'takrg_refusals' );
				return array( 'total' => TAKRG_Store::total() );
			}
		);

		// Retention: age all records, then run the daily cleanup like WP-Cron would.
		$route(
			'/age-and-clean',
			'POST',
			function () {
				global $wpdb;
				$wpdb->query( 'UPDATE ' . $wpdb->prefix . "takrg_refusals SET created_at = '2020-01-01 00:00:00'" );
				$before = TAKRG_Store::total();
				do_action( 'takrg_daily_cleanup' );
				return array( 'before' => $before, 'after' => TAKRG_Store::total(), 'scheduled' => (bool) wp_next_scheduled( 'takrg_daily_cleanup' ) );
			}
		);

		// An order action from the order screen, as WooCommerce fires it.
		$route(
			'/order-action',
			'POST',
			function ( WP_REST_Request $r ) {
				wp_set_current_user( 1 );
				$order = wc_get_order( (int) $r['id'] );
				do_action( 'woocommerce_order_action_' . $r['action'], $order );
				return array( 'status' => wc_get_order( (int) $r['id'] )->get_status() );
			}
		);

		// A 1.0.x installation: schema version 1, settings without "mode", no rules / log tables. Then the update runs.
		$route(
			'/legacy-upgrade',
			'POST',
			function () {
				global $wpdb;
				$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'takrg_rules' );
				$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'takrg_log' );
				update_option( 'takrg_db_version', '1' );
				update_option( 'takrg_settings', array( 'threshold' => 2, 'action' => 'hide', 'statuses' => array( 'takeed-refused' ), 'default_country' => 'TN' ) );
				TAKRG_Plugin::upgrade();
				$has = function ( $t ) use ( $wpdb ) {
					return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $t ) );
				};
				return array(
					'rules' => $has( 'takrg_rules' ),
					'log'   => $has( 'takrg_log' ),
					'db'    => get_option( 'takrg_db_version' ),
					'mode'  => TAKRG_Settings::get( 'mode' ),
					'act'   => TAKRG_Settings::get( 'action' ),
					'thr'   => TAKRG_Settings::get( 'threshold' ),
				);
			}
		);

		$route(
			'/rtl',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( 'takrg_e2e_rtl', $r['on'] ? 1 : 0 );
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
				deactivate_plugins( 'takeed-refusal-guard/takeed-refusal-guard.php' );
				define( 'WP_UNINSTALL_PLUGIN', 'takeed-refusal-guard/takeed-refusal-guard.php' );
				include WP_PLUGIN_DIR . '/takeed-refusal-guard/uninstall.php';
				$table = $wpdb->prefix . 'takrg_refusals';
				$more  = array();
				foreach ( array( 'takrg_rules', 'takrg_log' ) as $t ) {
					if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $t ) ) ) {
						$more[] = $t;
					}
				}
				$left = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $wpdb->esc_like( 'takrg' ) . '%' ) );
				return array(
					'table_exists' => (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ),
					'other_tables' => $more,
					'cron'         => (bool) wp_next_scheduled( 'takrg_daily_cleanup' ),
					'options_left' => $left,
				);
			}
		);

		// Settings-page requests from the runner (admin login for screenshots uses cookies; this gives a login URL-free path).
		$route(
			'/privacy-export',
			'POST',
			function ( WP_REST_Request $r ) {
				return TAKRG_Privacy::export( (string) $r['email'] );
			}
		);
	}
);
