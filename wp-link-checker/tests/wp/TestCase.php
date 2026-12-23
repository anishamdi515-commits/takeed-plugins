<?php
use PHPUnit\Framework\TestCase;

/**
 * Base class: a clean plugin state, a fake web, a controllable clock.
 */
abstract class TAKELC_WPTestCase extends TestCase {

	/** @var array[] Requests the plugin made: method, url, args. */
	protected $requests = array();

	/** @var callable|null Answers a request: fn( $method, $url, $args ) => response array | WP_Error. */
	protected $web = null;

	/** @var int[] Posts created by a test. */
	protected $posts = array();

	protected function setUp(): void {
		global $wpdb;
		TAKELC_DB::install();
		TAKELC_DB::truncate();
		foreach ( array( 'takelc_lock' ) as $o ) {
			delete_option( $o );
		}
		update_option( TAKELC_Settings::OPTION, TAKELC_Settings::defaults() );
		// Discovery is not part of most tests: pretend a cycle just finished.
		update_option( TAKELC_Scanner::OPTION, array( 'phase' => 'idle', 'last_id' => 0, 'next_cycle' => time() + 10 * YEAR_IN_SECONDS ) );
		remove_all_filters( 'takelc_now' );
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'takelc_load' );
		remove_all_filters( 'takelc_exit_after_redirect' );
		remove_all_filters( 'wp_redirect' );
		remove_all_filters( 'takelc_timeout' );
		remove_all_filters( 'takelc_batch_seconds' );
		add_filter( 'takelc_exit_after_redirect', '__return_false' );
		add_filter( 'wp_redirect', '__return_false' ); // No redirect headers in a CLI test.
		$this->requests = array();
		$this->web      = function () {
			return $this->resp( 200 );
		};
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$method           = isset( $args['method'] ) ? $args['method'] : 'GET';
				$this->requests[] = array( 'method' => $method, 'url' => $url, 'args' => $args );
				return call_user_func( $this->web, $method, $url, $args );
			},
			10,
			3
		);
		wp_set_current_user( 1 );
		unset( $wpdb );
	}

	protected function tearDown(): void {
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
		}
		$this->posts = array();
		wp_set_current_user( 0 );
	}

	/** A response like the HTTP API returns (with the Requests object, so history and final URL exist). */
	protected function resp( $code, array $headers = array(), $body = '', $final_url = null, array $history_codes = array() ) {
		$history = array();
		foreach ( $history_codes as $hc ) {
			$h              = new WpOrg\Requests\Response();
			$h->status_code = $hc;
			$history[]      = $h;
		}
		$r              = new WpOrg\Requests\Response();
		$r->status_code = $code;
		$r->body        = $body;
		$r->headers     = new WpOrg\Requests\Response\Headers( $headers );
		$r->url         = (string) $final_url;
		$r->history     = $history;
		$r->success     = true;
		$http                  = new WP_HTTP_Requests_Response( $r );
		$out                   = $http->to_array();
		$out['http_response'] = $http; // WP_Http::request() adds it to every real answer.
		return $out;
	}

	/** Makes the web answer by URL: map of url => response array | callable. Unlisted URLs answer 200. */
	protected function answer( array $map, $default = 200 ) {
		$this->web = function ( $method, $url ) use ( $map, $default ) {
			if ( isset( $map[ $url ] ) ) {
				return is_callable( $map[ $url ] ) ? call_user_func( $map[ $url ], $method ) : $map[ $url ];
			}
			return $this->resp( $default );
		};
	}

	/** Fixes the plugin's clock. */
	protected function clock( $datetime ) {
		$ts = is_int( $datetime ) ? $datetime : strtotime( $datetime . ' UTC' );
		remove_all_filters( 'takelc_now' );
		add_filter(
			'takelc_now',
			function () use ( $ts ) {
				return $ts;
			}
		);
		return $ts;
	}

	/** Creates a published post (indexing the links through the real save_post hook). */
	protected function post( $content, array $args = array() ) {
		$id = wp_insert_post( array_merge( array( 'post_title' => 'Test post', 'post_content' => $content, 'post_status' => 'publish', 'post_type' => 'post' ), $args ) );
		$this->assertIsInt( $id );
		$this->posts[] = $id;
		return $id;
	}

	/** Link row by address. */
	protected function link( $url ) {
		global $wpdb;
		$norm = TAKELC_Url::normalize( $url, home_url() );
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE url_hash = %s', TAKELC_DB::links(), TAKELC_Url::hash( $norm ) ), ARRAY_A );
		return $row ? $row : null;
	}

	/** Makes every link due now. */
	protected function make_due() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_check = %s', TAKELC_DB::links(), '2000-01-01 00:00:00' ) );
	}

	protected function count_links() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', TAKELC_DB::links() ) );
	}

	protected function count_instances() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', TAKELC_DB::instances() ) );
	}
}
