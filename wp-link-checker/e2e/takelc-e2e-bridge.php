<?php
/**
 * Plugin Name: Takeed Link Checker E2E bridge (test only)
 * Description: Installed as a mu-plugin by wp-link-checker/e2e. Never deploy to production.
 *
 * Lets the runner prepare content, move the clock, run batches and read the tables through /wp-json/takelc-e2e/v1/*
 * (guarded by X-E2E-Key), and lets the site call the local mock web server (private addresses are normally refused).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The mock server and this site run on 127.0.0.1: allow them for the plugin's safe HTTP calls.
add_filter( 'http_request_host_is_external', '__return_true' );
add_filter(
	'http_allowed_safe_ports',
	function ( $ports ) {
		$cfg = get_option( 'takelc_e2e_cfg', array() );
		foreach ( array( 'mock_port', 'site_port', 'extra_port' ) as $k ) {
			if ( ! empty( $cfg[ $k ] ) ) {
				$ports[] = (int) $cfg[ $k ];
			}
		}
		return $ports;
	}
);

// Time travel: the plugin asks TAKELC_Clock for the time.
add_filter(
	'takelc_now',
	function ( $now ) {
		return $now + (int) get_option( 'takelc_e2e_offset', 0 );
	}
);

// Scheduler backend on demand (Action Scheduler ships with WooCommerce, which the test site has).
add_filter(
	'takelc_use_action_scheduler',
	function ( $use ) {
		$o = get_option( 'takelc_e2e_as', '' );
		return '' === $o ? $use : (bool) (int) $o;
	}
);

// Never skip a batch because of the load of the machine that runs the tests.
add_filter( 'takelc_load', '__return_false', 99 );

add_action(
	'rest_api_init',
	function () {
		$guard = function ( WP_REST_Request $r ) {
			$key = get_option( 'cod_e2e_key' );
			return $key && hash_equals( $key, (string) $r->get_header( 'x-e2e-key' ) );
		};
		$route = function ( $path, $method, $cb ) use ( $guard ) {
			register_rest_route( 'takelc-e2e/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $guard ) );
		};

		$route(
			'/info',
			'GET',
			function () {
				global $wpdb;
				return array(
					'wp'     => get_bloginfo( 'version' ),
					'home'   => home_url(),
					'as'     => TAKELC_Scheduler::uses_action_scheduler(),
					'tables' => array(
						'links'     => (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'takelc_links' ) ),
						'instances' => (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'takelc_instances' ) ),
					),
				);
			}
		);

		$route(
			'/config',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( 'takelc_e2e_cfg', (array) $r->get_json_params() );
				return array( 'ok' => true );
			}
		);

		$route(
			'/reset',
			'POST',
			function () {
				TAKELC_DB::truncate();
				foreach ( array( 'takelc_scan', 'takelc_lock', 'takelc_e2e_offset' ) as $o ) {
					delete_option( $o );
				}
				update_option( TAKELC_Settings::OPTION, array( 'post_types' => array( 'post', 'page' ), 'frequency' => 7, 'email' => 1 ) );
				return array( 'ok' => true );
			}
		);

		// Many posts with many links, built with the plugin's own indexing off (so the cost is measured later).
		$route(
			'/fixture',
			'POST',
			function ( WP_REST_Request $r ) {
				$posts   = (int) $r['posts'];
				$per     = (int) $r['per_post'];
				$port    = (int) $r['mock_port'];
				$kinds   = (array) $r['kinds'];  // path prefixes cycled over the links.
				$n       = 0;
				remove_action( 'save_post', array( 'TAKELC_Scanner', 'on_save_post' ), 20 );
				for ( $i = 0; $i < $posts; $i++ ) {
					$html = '';
					for ( $j = 0; $j < $per; $j++ ) {
						$kind  = $kinds[ $n % count( $kinds ) ];
						$url   = 'http://127.0.0.' . ( 2 + ( $n % 20 ) ) . ':' . $port . '/' . $kind . '/' . $n; // Twenty different hosts.
						$html .= ( 0 === $i % 2 )
							? '<!-- wp:paragraph --><p>Link <a href="' . $url . '">anchor ' . $n . '</a></p><!-- /wp:paragraph -->'
							: '<p>Classic <a href="' . $url . '">anchor ' . $n . '</a></p>';
						++$n;
					}
					wp_insert_post( array( 'post_title' => 'Fixture ' . $i, 'post_content' => $html, 'post_status' => 'publish', 'post_type' => ( 0 === $i % 5 ) ? 'page' : 'post' ) );
				}
				add_action( 'save_post', array( 'TAKELC_Scanner', 'on_save_post' ), 20, 2 );
				return array( 'posts' => $posts, 'links' => $n );
			}
		);

		$route(
			'/run',
			'POST',
			function ( WP_REST_Request $r ) {
				global $wpdb;
				$out = array();
				$max = max( 1, (int) $r['batches'] );
				for ( $i = 0; $i < $max; $i++ ) {
					$q0  = $wpdb->num_queries;
					$t0  = microtime( true );
					$s   = TAKELC_Runner::run_batch();
					$out[] = array_merge( $s, array( 'queries' => $wpdb->num_queries - $q0, 'seconds' => round( microtime( true ) - $t0, 2 ), 'now' => TAKELC_Clock::now() ) );
					if ( 'idle' === $s['phase'] && 0 === $s['remaining'] && ! empty( $r['stop_when_idle'] ) ) {
						break;
					}
				}
				return $out;
			}
		);

		$route(
			'/advance',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( 'takelc_e2e_offset', (int) get_option( 'takelc_e2e_offset', 0 ) + (int) $r['days'] * DAY_IN_SECONDS + (int) $r['hours'] * HOUR_IN_SECONDS );
				return array( 'offset_hours' => (int) get_option( 'takelc_e2e_offset' ) / HOUR_IN_SECONDS );
			}
		);

		$route(
			'/scheduler',
			'POST',
			function ( WP_REST_Request $r ) {
				if ( null !== $r['as'] ) {
					update_option( 'takelc_e2e_as', $r['as'] ? '1' : '0' );
				}
				TAKELC_Scheduler::ensure();
				return array(
					'uses_as'    => TAKELC_Scheduler::uses_action_scheduler(),
					'as_job'     => function_exists( 'as_has_scheduled_action' ) ? (bool) as_has_scheduled_action( TAKELC_Scheduler::HOOK, null, TAKELC_Scheduler::GROUP ) : false,
					'cron_job'   => (bool) wp_next_scheduled( TAKELC_Scheduler::HOOK ),
					'weekly'     => (bool) wp_next_scheduled( TAKELC_Scheduler::MAIL ),
				);
			}
		);

		$route(
			'/option',
			'POST',
			function ( WP_REST_Request $r ) {
				update_option( (string) $r['name'], $r['value'] );
				return array( 'ok' => true );
			}
		);

		$route(
			'/links',
			'GET',
			function ( WP_REST_Request $r ) {
				global $wpdb;
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, url, status, http_code, reason, final_url, fail_days, check_count, ignored, next_check FROM %i ORDER BY id ASC LIMIT %d', TAKELC_DB::links(), 5000 ), ARRAY_A );
				return $rows;
			}
		);

		$route(
			'/counts',
			'GET',
			function () {
				return TAKELC_DB::counts();
			}
		);

		$route(
			'/post',
			'POST',
			function ( WP_REST_Request $r ) {
				$id = wp_insert_post( array( 'post_title' => (string) $r['title'], 'post_content' => (string) $r['content'], 'post_status' => 'publish', 'post_type' => 'post' ) );
				return array( 'id' => $id );
			}
		);

		$route(
			'/post-content',
			'GET',
			function ( WP_REST_Request $r ) {
				$p = get_post( (int) $r['id'] );
				return array( 'content' => $p ? $p->post_content : null, 'revisions' => count( wp_get_post_revisions( (int) $r['id'] ) ) );
			}
		);

		$route(
			'/uninstall',
			'POST',
			function () {
				global $wpdb;
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				deactivate_plugins( 'takeed-link-checker/takeed-link-checker.php' );
				define( 'WP_UNINSTALL_PLUGIN', 'takeed-link-checker/takeed-link-checker.php' );
				include WP_PLUGIN_DIR . '/takeed-link-checker/uninstall.php';
				$tables = array();
				foreach ( array( 'takelc_links', 'takelc_instances' ) as $t ) {
					if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $t ) ) ) {
						$tables[] = $t;
					}
				}
				$left = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $wpdb->esc_like( 'takelc' ) . '%' ) );
				return array(
					'tables'  => $tables,
					'options' => array_values( array_filter( $left, function ( $o ) { return 0 !== strpos( $o, 'takelc_e2e_' ); } ) ),
					'cron'    => (bool) wp_next_scheduled( 'takelc_run_batch' ) || (bool) wp_next_scheduled( 'takelc_weekly_email' ),
				);
			}
		);
	}
);
