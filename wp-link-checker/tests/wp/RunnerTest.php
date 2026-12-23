<?php
final class RunnerTest extends TAKELC_WPTestCase {

	private function status( $url ) {
		return $this->link( $url )['status'];
	}

	private function batch() {
		return TAKELC_Runner::run_batch();
	}

	public function test_a_working_link_is_ok_and_uses_head() {
		$this->post( '<a href="https://example.com/ok">x</a>' );
		$this->clock( '2026-03-01 10:00:00' );
		$s = $this->batch();
		$this->assertSame( 1, $s['checked'] );
		$this->assertSame( 'ok', $this->status( 'https://example.com/ok' ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'HEAD', $this->requests[0]['method'] );
	}

	public function test_requests_use_the_documented_limits_and_a_browser_like_agent() {
		$this->post( '<a href="https://example.com/ok">x</a>' );
		$this->batch();
		$a = $this->requests[0]['args'];
		$this->assertSame( 10, $a['timeout'] );
		$this->assertSame( 5, $a['redirection'] );
		$this->assertStringContainsString( 'Mozilla/5.0', $a['user-agent'] );
		$this->assertStringContainsString( 'TakeedLinkChecker/', $a['user-agent'] );
		$this->assertTrue( $a['sslverify'] );
	}

	public function test_head_403_falls_back_to_get_with_a_small_range() {
		$this->answer(
			array(
				'https://example.com/a' => function ( $method ) {
					return 'HEAD' === $method ? $this->resp( 403 ) : $this->resp( 206, array(), 'hello' );
				},
			)
		);
		$this->post( '<a href="https://example.com/a">x</a>' );
		$this->batch();
		$this->assertSame( array( 'HEAD', 'GET' ), array_column( $this->requests, 'method' ) );
		$this->assertSame( 'bytes=0-1023', $this->requests[1]['args']['headers']['Range'] );
		$this->assertSame( 'ok', $this->status( 'https://example.com/a' ) );
	}

	public function test_head_405_and_501_fall_back_to_get() {
		foreach ( array( 405, 501 ) as $code ) {
			TAKELC_DB::truncate();
			$this->requests = array();
			$this->answer(
				array(
					'https://example.com/h' => function ( $method ) use ( $code ) {
						return 'HEAD' === $method ? $this->resp( $code ) : $this->resp( 200 );
					},
				)
			);
			$this->post( '<a href="https://example.com/h">x</a>', array( 'post_title' => "t$code" ) );
			$this->batch();
			$this->assertSame( array( 'HEAD', 'GET' ), array_column( $this->requests, 'method' ), "HEAD $code" );
			$this->assertSame( 'ok', $this->status( 'https://example.com/h' ) );
		}
	}

	public function test_a_head_transport_error_falls_back_to_get() {
		$this->answer(
			array(
				'https://example.com/e' => function ( $method ) {
					return 'HEAD' === $method ? new WP_Error( 'http_request_failed', 'cURL error 56: Recv failure' ) : $this->resp( 200 );
				},
			)
		);
		$this->post( '<a href="https://example.com/e">x</a>' );
		$this->batch();
		$this->assertSame( array( 'HEAD', 'GET' ), array_column( $this->requests, 'method' ) );
		$this->assertSame( 'ok', $this->status( 'https://example.com/e' ) );
	}

	public function test_head_200_does_not_need_get() {
		$this->post( '<a href="https://example.com/x">x</a>' );
		$this->batch();
		$this->assertSame( array( 'HEAD' ), array_column( $this->requests, 'method' ) );
	}

	public function test_redirects_are_followed_and_the_final_address_is_stored() {
		$this->answer( array( 'https://example.com/old' => $this->resp( 200, array(), '', 'https://example.com/new', array( 301 ) ) ) );
		$this->post( '<a href="https://example.com/old">x</a>' );
		$this->batch();
		$row = $this->link( 'https://example.com/old' );
		$this->assertSame( 'redirect', $row['status'] );
		$this->assertSame( 'https://example.com/new', $row['final_url'] );
		$this->assertSame( '1', (string) $row['redirects'] );
		$this->assertSame( '200', (string) $row['http_code'] );
	}

	public function test_a_404_needs_three_different_days_before_it_is_broken() {
		$this->answer( array( 'https://example.com/gone' => $this->resp( 404 ) ) );
		$this->post( '<a href="https://example.com/gone">x</a>' );

		$this->clock( '2026-03-01 10:00:00' );
		$this->batch();
		$this->assertSame( 'failing', $this->status( 'https://example.com/gone' ), 'day 1' );

		// A second batch on the same day does not count again (the link is not even due until tomorrow).
		$this->clock( '2026-03-01 18:00:00' );
		$this->batch();
		$this->assertSame( 'failing', $this->status( 'https://example.com/gone' ) );
		$this->assertSame( '1', (string) $this->link( 'https://example.com/gone' )['fail_days'] );

		$this->clock( '2026-03-02 10:00:00' );
		$this->batch();
		$this->assertSame( 'failing', $this->status( 'https://example.com/gone' ), 'day 2' );
		$this->assertSame( '2', (string) $this->link( 'https://example.com/gone' )['fail_days'] );

		$this->clock( '2026-03-03 10:00:00' );
		$this->batch();
		$this->assertSame( 'broken', $this->status( 'https://example.com/gone' ), 'day 3' );
	}

	public function test_a_link_that_comes_back_is_never_reported() {
		$gone = true;
		$this->answer(
			array(
				'https://example.com/flaky' => function () use ( &$gone ) {
					return $gone ? $this->resp( 404 ) : $this->resp( 200 );
				},
			)
		);
		$this->post( '<a href="https://example.com/flaky">x</a>' );
		$this->clock( '2026-03-01 10:00:00' );
		$this->batch();
		$this->clock( '2026-03-02 10:00:00' );
		$this->batch();
		$gone = false;
		$this->clock( '2026-03-03 10:00:00' );
		$this->batch();
		$this->assertSame( 'ok', $this->status( 'https://example.com/flaky' ) );
		$this->assertSame( 0, TAKELC_DB::counts()['broken'] );
	}

	public function test_blocked_statuses_are_never_broken_even_after_many_days() {
		$codes = array( 401 => '/a401', 403 => '/a403', 429 => '/a429', 503 => '/a503' );
		$map   = array();
		$html  = '';
		foreach ( $codes as $code => $path ) {
			$map[ 'https://example.com' . $path ] = $this->resp( $code );
			$html                                .= '<a href="https://example.com' . $path . '">' . $code . '</a>';
		}
		$this->answer( $map );
		$this->post( $html );
		foreach ( array( '2026-03-01', '2026-03-02', '2026-03-03', '2026-03-04' ) as $day ) {
			$this->clock( $day . ' 10:00:00' );
			$this->make_due();
			$this->batch();
		}
		foreach ( $codes as $code => $path ) {
			$this->assertSame( 'blocked', $this->status( 'https://example.com' . $path ), "HTTP $code" );
		}
		$this->assertSame( 0, TAKELC_DB::counts()['broken'] );
		$this->assertSame( 4, TAKELC_DB::counts()['blocked'] );
	}

	public function test_bot_protection_pages_are_blocked() {
		$this->answer(
			array(
				'https://example.com/cf'   => $this->resp( 403, array( 'cf-mitigated' => 'challenge' ), '<title>Just a moment...</title>' ),
				'https://example.com/amz'  => $this->resp( 200, array(), 'Type the characters you see in this image' ),
			)
		);
		$this->post( '<a href="https://example.com/cf">1</a><a href="https://example.com/amz">2</a>' );
		$this->batch();
		$this->assertSame( 'blocked', $this->status( 'https://example.com/cf' ) );
		$this->assertSame( 'blocked', $this->status( 'https://example.com/amz' ) );
	}

	public function test_the_cloudflare_header_alone_makes_a_link_blocked() {
		$this->answer( array( 'https://example.com/cf' => $this->resp( 403, array( 'CF-Mitigated' => 'challenge', 'Server' => 'cloudflare' ), '' ) ) );
		$this->post( '<a href="https://example.com/cf">x</a>' );
		$this->batch();
		$this->assertSame( 'blocked', $this->status( 'https://example.com/cf' ) );
		$this->assertSame( 'bot-protection', $this->link( 'https://example.com/cf' )['reason'] );
	}

	public function test_amazon_product_503_is_blocked_not_broken() {
		$this->answer( array( 'https://www.amazon.com/dp/B000TEST12' => $this->resp( 503 ) ) );
		$this->post( '<a href="https://www.amazon.com/dp/B000TEST12">buy</a>' );
		foreach ( array( '2026-03-01', '2026-03-02', '2026-03-03' ) as $day ) {
			$this->clock( $day . ' 10:00:00' );
			$this->make_due();
			$this->batch();
		}
		$this->assertSame( 'blocked', $this->status( 'https://www.amazon.com/dp/B000TEST12' ) );
	}

	public function test_server_errors_and_timeouts_need_three_days_too() {
		$this->answer(
			array(
				'https://example.com/e500' => $this->resp( 500 ),
				'https://example.com/slow' => new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds' ),
				'https://nope.invalid/'    => new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: nope.invalid' ),
			)
		);
		$this->post( '<a href="https://example.com/e500">1</a><a href="https://example.com/slow">2</a><a href="https://nope.invalid/">3</a>' );
		foreach ( array( '2026-03-01', '2026-03-02' ) as $day ) {
			$this->clock( $day . ' 10:00:00' );
			$this->make_due();
			$this->batch();
		}
		$this->assertSame( 0, TAKELC_DB::counts()['broken'], 'two days are not enough' );
		$this->clock( '2026-03-03 10:00:00' );
		$this->make_due();
		$this->batch();
		$this->assertSame( 3, TAKELC_DB::counts()['broken'] );
		$this->assertSame( 'timeout', $this->link( 'https://example.com/slow' )['reason'] );
		$this->assertSame( 'dns', $this->link( 'https://nope.invalid/' )['reason'] );
	}

	public function test_a_batch_checks_at_most_20_urls() {
		$html = '';
		for ( $i = 0; $i < 60; $i++ ) {
			$html .= '<a href="https://h' . $i . '.example/x">x</a>';
		}
		$this->post( $html );
		$s = $this->batch();
		$this->assertSame( 20, $s['checked'] );
		$this->assertCount( 20, $this->requests );
		$this->assertSame( 40, $s['remaining'] );
	}

	public function test_a_host_gets_at_most_5_urls_in_one_batch() {
		$html = '';
		for ( $i = 0; $i < 30; $i++ ) {
			$html .= '<a href="https://busy.example/p' . $i . '">x</a>';
		}
		$this->post( $html );
		$s = $this->batch();
		$this->assertSame( 5, $s['checked'] );
	}

	public function test_requests_are_made_one_at_a_time() {
		$this->post( '<a href="https://a.example/1">1</a><a href="https://b.example/1">2</a><a href="https://c.example/1">3</a>' );
		$open = 0;
		$max  = 0;
		$this->web = function () use ( &$open, &$max ) {
			++$open;
			$max = max( $max, $open );
			$r   = $this->resp( 200 );
			--$open;
			return $r;
		};
		$this->batch();
		$this->assertSame( 1, $max );
	}

	public function test_a_busy_server_skips_the_checks() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		add_filter( 'takelc_load', function () { return 12.5; }, 100 );
		$s = $this->batch();
		$this->assertSame( 'load', $s['skipped'] );
		$this->assertSame( 0, $s['checked'] );
		$this->assertCount( 0, $this->requests );
		remove_all_filters( 'takelc_load' );
		$s = $this->batch();
		$this->assertSame( 1, $s['checked'] );
	}

	public function test_only_one_batch_runs_at_a_time() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		update_option( TAKELC_Runner::LOCK, time() + 100, false );
		$s = $this->batch();
		$this->assertSame( 'locked', $s['skipped'] );
		$this->assertCount( 0, $this->requests );
	}

	public function test_an_expired_lock_does_not_block_forever() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		update_option( TAKELC_Runner::LOCK, time() - 10, false );
		$s = $this->batch();
		$this->assertSame( '', $s['skipped'] );
		$this->assertSame( 1, $s['checked'] );
		$this->assertFalse( get_option( TAKELC_Runner::LOCK ), 'the lock is released' );
	}

	public function test_the_lock_is_released_even_when_a_check_throws() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		$this->web = function () {
			throw new RuntimeException( 'boom' );
		};
		try {
			$this->batch();
			$this->fail( 'expected the exception to pass through' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		$this->assertFalse( get_option( TAKELC_Runner::LOCK ) );
	}

	public function test_the_time_budget_stops_a_batch() {
		$html = '';
		for ( $i = 0; $i < 10; $i++ ) {
			$html .= '<a href="https://t' . $i . '.example/">x</a>';
		}
		$this->post( $html );
		add_filter( 'takelc_batch_seconds', function () { return 0; } );
		$s = $this->batch();
		$this->assertSame( 0, $s['checked'], 'no time left: nothing starts' );
	}

	public function test_an_ignored_link_is_never_checked() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		TAKELC_DB::update_link( $this->link( 'https://example.com/a' )['id'], array( 'ignored' => 1 ) );
		$s = $this->batch();
		$this->assertSame( 0, $s['checked'] );
	}

	public function test_a_link_that_no_page_uses_is_not_checked() {
		TAKELC_DB::upsert_link( 'https://example.com/orphan', time() );
		$s = $this->batch();
		$this->assertSame( 0, $s['checked'] );
	}

	public function test_nothing_is_checked_before_it_is_due() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		$this->clock( '2026-03-01 10:00:00' );
		$this->batch();
		$this->requests = array();
		$this->clock( '2026-03-02 10:00:00' );
		$s = $this->batch();
		$this->assertSame( 0, $s['checked'], 'a working link waits a week' );
		$this->clock( '2026-03-09 17:00:00' );
		$this->assertSame( 1, $this->batch()['checked'] );
	}

	public function test_an_internal_link_that_cannot_be_fetched_is_resolved_by_wordpress() {
		$page = $this->post( 'x', array( 'post_type' => 'page', 'post_title' => 'Target', 'post_name' => 'takelc-target' ) );
		$url  = get_permalink( $page );
		$this->web = function () {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to localhost port 80: Connection refused' );
		};
		$this->post( '<a href="' . $url . '">internal</a>' );
		$this->batch();
		$this->assertSame( 'ok', $this->status( $url ), 'a host that cannot call itself is not a broken link' );
		$this->assertSame( 'internal-resolve', $this->link( $url )['reason'] );
	}

	public function test_an_internal_link_to_a_missing_page_still_fails() {
		$url       = home_url( '/takelc-does-not-exist/' );
		$this->web = function () {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Connection refused' );
		};
		$this->post( '<a href="' . $url . '">x</a>' );
		$this->batch();
		$this->assertSame( 'failing', $this->status( $url ) );
	}

	public function test_recheck_now_checks_one_link() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		$row = TAKELC_Runner::check_now( $this->link( 'https://example.com/a' )['id'] );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertNull( TAKELC_Runner::check_now( 999999 ) );
	}

	public function test_database_queries_per_batch_are_bounded() {
		global $wpdb;
		$html = '';
		for ( $i = 0; $i < 60; $i++ ) {
			$html .= '<a href="https://q' . $i . '.example/">x</a>';
		}
		$this->post( $html );
		$before = $wpdb->num_queries;
		$s      = $this->batch();
		$used   = $wpdb->num_queries - $before;
		$this->assertSame( 20, $s['checked'] );
		$this->assertLessThanOrEqual( 20 * 2 + 12, $used, "queries for one batch of 20 links: $used" );
	}

	public function test_the_status_of_a_new_link_is_new_until_checked() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		$this->assertSame( 'new', $this->status( 'https://example.com/a' ) );
		$this->assertSame( 1, TAKELC_DB::count_due( time() + 5 ) );
	}

	private function down() {
		return new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: x' );
	}

	private function links_on_hosts( $n ) {
		$html = '';
		for ( $i = 0; $i < $n; $i++ ) {
			$html .= '<a href="https://site' . $i . '.example/page">x</a>';
		}
		return $html;
	}

	public function test_a_local_outage_does_not_count_as_failed_days() {
		$this->answer( array(), 200 );
		$this->web = function () {
			return $this->down();
		};
		$this->post( $this->links_on_hosts( 8 ) );
		$now = $this->clock( '2026-03-01 10:00:00' );
		$s   = $this->batch();
		$this->assertTrue( $s['outage'] );
		$this->assertSame( 8, $s['checked'] );
		$row = $this->link( 'https://site0.example/page' );
		$this->assertSame( 'new', $row['status'], 'the status did not change' );
		$this->assertSame( '0', (string) $row['fail_days'], 'no failed day was counted' );
		$this->assertSame( '0', (string) $row['check_count'] );
		$this->assertSame( 'local-outage', $row['reason'] );
		$this->assertSame( TAKELC_DB::dt( $now + 3600 ), $row['next_check'], 'looked at again in one hour' );
		$this->assertSame( 0, TAKELC_DB::counts()['failing'] );
	}

	public function test_nothing_is_checked_again_before_the_hour_is_over_and_then_it_recovers() {
		$up = false;
		$this->web = function () use ( &$up ) {
			return $up ? $this->resp( 200 ) : $this->down();
		};
		$this->post( $this->links_on_hosts( 6 ) );
		$this->clock( '2026-03-01 10:00:00' );
		$this->batch();
		$this->requests = array();
		$this->clock( '2026-03-01 10:30:00' );
		$this->assertSame( 0, $this->batch()['checked'], 'not due yet' );
		$up = true;
		$this->clock( '2026-03-01 11:01:00' );
		$s = $this->batch();
		$this->assertSame( 6, $s['checked'] );
		$this->assertFalse( $s['outage'] );
		$this->assertSame( 'ok', $this->status( 'https://site0.example/page' ) );
	}

	public function test_a_long_outage_never_makes_links_broken() {
		$this->web = function () {
			return $this->down();
		};
		$this->post( $this->links_on_hosts( 6 ) );
		foreach ( array( '2026-03-01', '2026-03-02', '2026-03-03', '2026-03-04' ) as $day ) {
			foreach ( array( '08:00:00', '20:00:00' ) as $time ) {
				$this->clock( "$day $time" );
				$this->batch();
			}
		}
		$c = TAKELC_DB::counts();
		$this->assertSame( 0, $c['broken'] );
		$this->assertSame( 0, $c['failing'] );
		$this->assertSame( 6, $c['new'] );
	}

	public function test_a_few_dead_domains_in_a_healthy_batch_are_still_failures() {
		$map = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$map[ 'https://site' . $i . '.example/page' ] = $this->down();
		}
		$this->answer( $map );
		$this->post( $this->links_on_hosts( 10 ) );
		$s = $this->batch();
		$this->assertFalse( $s['outage'], '2 of 10 is not an outage' );
		$this->assertSame( 'failing', $this->status( 'https://site0.example/page' ) );
		$this->assertSame( 'ok', $this->status( 'https://site5.example/page' ) );
	}

	public function test_fewer_than_five_checks_all_failing_are_still_counted() {
		$this->web = function () {
			return $this->down();
		};
		$this->post( $this->links_on_hosts( 4 ) );
		$s = $this->batch();
		$this->assertFalse( $s['outage'] );
		$this->assertSame( 'failing', $this->status( 'https://site0.example/page' ) );
	}

	public function test_one_dead_site_with_five_links_is_not_an_outage() {
		$html = '';
		for ( $i = 0; $i < 5; $i++ ) {
			$html .= '<a href="https://dead.example/p' . $i . '">x</a>';
		}
		$this->web = function () {
			return $this->down();
		};
		$this->post( $html );
		$s = $this->batch();
		$this->assertFalse( $s['outage'] );
		$this->assertSame( 'failing', $this->status( 'https://dead.example/p0' ) );
	}

	public function test_credentials_in_an_address_are_never_stored_or_requested() {
		$this->post( '<a href="https://user:secret@example.com/private">x</a><img src="https://u:p@example.com/i.png">' );
		global $wpdb;
		$all = $wpdb->get_col( $wpdb->prepare( 'SELECT url FROM %i', TAKELC_DB::links() ) );
		$this->assertSame( array( 'https://example.com/private', 'https://example.com/i.png' ), $all );
		$this->batch();
		foreach ( $this->requests as $r ) {
			$this->assertStringNotContainsString( 'secret', $r['url'] );
			$this->assertStringNotContainsString( '@', $r['url'] );
		}
		$dump = json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', TAKELC_DB::links() ), ARRAY_A ) ) . json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', TAKELC_DB::instances() ), ARRAY_A ) );
		$this->assertStringNotContainsString( 'secret', $dump );
	}

	public function test_a_redirect_target_with_credentials_is_stored_without_them() {
		$this->answer( array( 'https://example.com/old' => $this->resp( 200, array(), '', 'https://bob:hunter2@example.com/new', array( 301 ) ) ) );
		$this->post( '<a href="https://example.com/old">x</a>' );
		$this->batch();
		$this->assertSame( 'https://example.com/new', $this->link( 'https://example.com/old' )['final_url'] );
	}

	public function test_credentials_do_not_appear_on_screen_or_in_the_weekly_e_mail() {
		$sent = array();
		add_filter(
			'pre_wp_mail',
			function ( $null, $atts ) use ( &$sent ) {
				$sent[] = $atts;
				return true;
			},
			10,
			2
		);
		$this->post( '<a href="https://user:secret@example.com/private">x</a>' );
		TAKELC_DB::update_link( $this->link( 'https://example.com/private' )['id'], array( 'status' => 'broken', 'final_url' => 'https://example.com/z' ) );
		$_GET = array( 'tab' => 'all' );
		ob_start();
		TAKELC_Admin::render();
		$html = ob_get_clean();
		$_GET = array();
		TAKELC_Mailer::send_digest();
		$this->assertStringNotContainsString( 'secret', $html );
		$this->assertStringNotContainsString( 'secret', $sent[0]['message'] );
		remove_all_filters( 'pre_wp_mail' );
	}
}
