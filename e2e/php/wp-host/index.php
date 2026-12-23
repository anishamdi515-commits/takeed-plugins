<?php
/**
 * WordPress target: the real wp-plugin (takeed-cod-order-confirmation + /core) on the
 * mini WordPress runtime, served by `php -S` with several workers.
 * Webhooks hit the plugin's REST route (?rest_route=/cod-confirm/v1/webhook or
 * /wp-json/...). Orders enter through the real WooCommerce hook
 * `woocommerce_checkout_order_processed`; reminders through the real cron
 * hook `codcw_tick`.
 */

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/lib/host.php';
require __DIR__ . '/mini-wp.php';
require __DIR__ . '/clock.php';
require rtrim( getenv( 'COD_WP_PLUGIN_DIR' ), '/' ) . '/takeed-cod-order-confirmation.php';

do_action( 'plugins_loaded' );
do_action( 'init' );

e2e_host_routes(
	array(
		'POST /configure' => function ( $j ) {
			e2e_store()->set( 'graph_base_url', $j['graphBaseUrl'] );
			update_option(
				'codcw_settings',
				array(
					'access_token'      => $j['accessToken'],
					'phone_number_id'   => $j['phoneNumberId'],
					'app_secret'        => $j['appSecret'],
					'verify_token'      => $j['verifyToken'],
					'template_confirm'  => 'cod_order_confirmation',
					'template_reminder' => 'cod_order_reminder',
					'reminder_hours'    => 6,
					'language'          => 'ar',
				)
			);
			return array( 'ok' => true );
		},
		'POST /order'     => function ( $j ) {
			$id    = 100 + count( e2e_store()->keys( 'wc_order:' ) ) + 1;
			$order = new WC_Order(
				$id,
				array(
					'payment_method' => 'cod',
					'phone'          => $j['phone'],
					'country'        => 'TN',
					'first_name'     => $j['name'],
					'total'          => $j['total'],
					'currency'       => $j['currency'],
					'address'        => $j['address'],
					'date'           => microtime( true ),
				)
			);
			$order->save();
			do_action( 'woocommerce_checkout_order_processed', $id, array(), wc_get_order( $id ) );
			return array( 'id' => (string) $id );
		},
		'GET /order'      => function ( $j, $q ) {
			$o = wc_get_order( $q['id'] );
			return array(
				'status'    => $o->get_meta( '_codcw_state' ),
				'slot'      => $o->get_meta( '_codcw_slot' ) ?: null,
				'address'   => $o->d['address'],
				'wc_status' => $o->get_status(),
				'notes'     => $o->d['notes'],
			);
		},
		'GET /mail'       => function () {
			return e2e_store()->get( 'mail', array() );
		},
		'POST /clock'     => function ( $j ) {
			e2e_store()->set( 'clock_offset', (int) e2e_store()->get( 'clock_offset', 0 ) + (int) $j['advanceSeconds'] );
			return array( 'ok' => true );
		},
		'POST /tick'      => function () {
			do_action( 'codcw_tick', e2e_now() ); // Scheduler::tick( $now )
			return array( 'ok' => true );
		},
		'POST /summary'   => function () {
			do_action( 'codcw_daily_summary', e2e_now() ); // Scheduler::send_summary( $now ), cleanup_seen( $now )
			return array( 'ok' => true );
		},
	)
);

$path  = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$route = isset( $_GET['rest_route'] ) ? $_GET['rest_route'] : ( 0 === strpos( $path, '/wp-json/' ) ? substr( $path, 8 ) : null );
if ( null === $route ) {
	http_response_code( 404 );
	exit;
}
do_action( 'rest_api_init' );
( new WP_REST_Server() )->serve_request( '/' . ltrim( $route, '/' ) );
