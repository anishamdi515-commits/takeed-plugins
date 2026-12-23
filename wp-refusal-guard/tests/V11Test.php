<?php
/** Version 1.1: test mode, safety breaker, fail-open, allow/block rules, retention, scan, order actions, log. */
final class V11Test extends TAKRG_TestCase {

	private function gateways() {
		return array( 'cod' => 'COD', 'bacs' => 'BACS' );
	}

	private function as_checkout( $phone, $email = 'new@x.com' ) {
		$_POST = array( 'billing_phone' => $phone, 'billing_email' => $email, 'billing_country' => 'TN' );
	}

	// ---------------------------------------------------------------- test mode (default on a fresh install)

	public function test_fresh_install_starts_in_test_mode_and_nothing_is_restricted() {
		unset( WPStub::$options['takrg_settings'] );
		$this->assertSame( 'test', TAKRG_Settings::get( 'mode' ) );
		WPStub::$options['takrg_settings'] = array( 'action' => 'hide' ); // The admin picked "hide" but did not go live.
		$this->assertSame( 'tag', TAKRG_Settings::effective_action() );
		$this->refuse();
		$this->as_checkout( '20 123 456' );
		$this->assertSame( $this->gateways(), TAKRG_Checkout::filter_gateways( $this->gateways() ), 'COD stays' );
		$errors = new WP_Error();
		TAKRG_Checkout::validate_classic( array( 'payment_method' => 'cod', 'billing_phone' => '20123456', 'billing_email' => 'x@x.com', 'billing_country' => 'TN' ), $errors );
		$this->assertSame( array(), $errors->errors, 'nothing refused in test mode' );
		$log = TAKRG_Log::all();
		$this->assertSame( 'would_apply', $log[0]['event'], 'the log says what live mode would have done' );
		$this->assertSame( 'hide', $log[0]['action'] );
	}

	public function test_test_mode_still_tags_orders() {
		unset( WPStub::$options['takrg_settings'] );
		$this->refuse();
		$new = new WC_Order( 70, array( 'phone' => '+216 20 123 456', 'email' => 'n@x.com' ) );
		TAKRG_Checkout::tag_order( $new );
		$this->assertSame( 1, $new->meta['_takrg_risk'] );
	}

	public function test_going_live_applies_the_action() {
		$this->set( array( 'action' => 'hide', 'mode' => 'live' ) );
		$this->refuse();
		$this->as_checkout( '20 123 456' );
		$this->assertArrayNotHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ) );
		$this->assertSame( 'hide', TAKRG_Settings::effective_action() );
	}

	public function test_shops_updating_from_1_0_keep_their_live_behaviour() {
		WPStub::$options = array( 'takrg_db_version' => '1', 'takrg_settings' => array( 'action' => 'hide', 'threshold' => 2 ) );
		TAKRG_Plugin::upgrade();
		$this->assertSame( 'live', TAKRG_Settings::get( 'mode' ) );
		$this->assertSame( 'hide', TAKRG_Settings::get( 'action' ) );
		$this->assertSame( 2, TAKRG_Settings::get( 'threshold' ) );
		// A 1.0 shop that never saved settings: still defaults (test mode), nothing to preserve.
		WPStub::$options = array( 'takrg_db_version' => '1' );
		TAKRG_Plugin::upgrade();
		$this->assertSame( 'test', TAKRG_Settings::get( 'mode' ) );
	}

	public function test_sanitize_mode_and_retention() {
		$this->assertSame( 'test', TAKRG_Settings::sanitize( array( 'mode' => 'banana' ) )['mode'] );
		$this->assertSame( 'live', TAKRG_Settings::sanitize( array( 'mode' => 'live' ) )['mode'] );
		$this->assertSame( 0, TAKRG_Settings::sanitize( array() )['retention'] );
		$this->assertSame( 120, TAKRG_Settings::sanitize( array( 'retention' => '999' ) )['retention'] );
	}

	// ---------------------------------------------------------------- safety breaker

	private function events( $total, $flagged ) {
		$e = array();
		for ( $i = 0; $i < $total; $i++ ) {
			$e[] = array( 'k' => "k$i", 'f' => $i < $flagged, 't' => 1000 );
		}
		return $e;
	}

	public function test_breaker_threshold_is_more_than_half_with_at_least_five_attempts() {
		$this->assertFalse( TAKRG_Breaker::should_trip( $this->events( 4, 4 ) ), '4 attempts are too few' );
		$this->assertFalse( TAKRG_Breaker::should_trip( $this->events( 5, 2 ) ), '40%' );
		$this->assertFalse( TAKRG_Breaker::should_trip( $this->events( 10, 5 ) ), 'exactly 50% does not trip' );
		$this->assertTrue( TAKRG_Breaker::should_trip( $this->events( 5, 3 ) ), '60% of 5' );
		$this->assertTrue( TAKRG_Breaker::should_trip( $this->events( 10, 6 ) ), '60% of 10' );
		$this->assertTrue( TAKRG_Breaker::should_trip( $this->events( 5, 5 ) ), '100%' );
		$this->assertFalse( TAKRG_Breaker::should_trip( array() ) );
	}

	public function test_breaker_trips_falls_back_to_tag_notifies_and_stays_until_reset() {
		$this->set( array( 'action' => 'hide' ) );
		$now = 100000;
		for ( $i = 1; $i <= 4; $i++ ) {
			$this->assertFalse( TAKRG_Breaker::record( "c$i", true, $now + $i ) );
		}
		$this->assertFalse( TAKRG_Breaker::is_tripped(), 'four attempts: not yet' );
		$this->assertTrue( TAKRG_Breaker::record( 'c5', true, $now + 5 ), 'the fifth restricted attempt trips it' );
		$this->assertFalse( TAKRG_Breaker::is_tripped(), 'a trip takes effect from the next request' );
		TAKRG_Breaker::new_request();
		$this->assertTrue( TAKRG_Breaker::is_tripped() );
		$this->assertSame( 'tag', TAKRG_Settings::effective_action(), 'falls back to tag only' );
		$this->assertCount( 1, WPStub::$mail, 'the administrator is told' );
		$this->assertSame( 'seller@example.com', WPStub::$mail[0]['to'] );
		$this->assertSame( 'breaker', TAKRG_Log::all()[0]['event'] );
		$this->assertCount( 1, $this->fired( 'takrg_breaker_tripped' ) );
		// Stays tripped: more attempts change nothing, one mail only.
		TAKRG_Breaker::record( 'c6', true, $now + 6 );
		$this->assertCount( 1, WPStub::$mail );
		$this->refuse();
		$this->as_checkout( '20 123 456' );
		$this->assertArrayHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ), 'COD is back while tripped' );
		TAKRG_Breaker::reset();
		$this->assertFalse( TAKRG_Breaker::is_tripped() );
		$this->assertSame( 'hide', TAKRG_Settings::effective_action(), 'the administrator turned it back on' );
	}

	public function test_breaker_counts_a_customer_once_and_forgets_old_attempts() {
		$now = 200000;
		for ( $i = 0; $i < 10; $i++ ) {
			TAKRG_Breaker::record( 'same-customer', true, $now + $i ); // One person retrying ten times.
		}
		$this->assertFalse( TAKRG_Breaker::is_tripped(), 'one customer is one attempt' );
		for ( $i = 1; $i <= 4; $i++ ) {
			TAKRG_Breaker::record( "old$i", true, $now + 10 );
		}
		TAKRG_Breaker::reset();
		for ( $i = 1; $i <= 4; $i++ ) {
			TAKRG_Breaker::record( "o$i", true, $now ); // Four restricted attempts...
		}
		$this->assertFalse( TAKRG_Breaker::record( 'late', true, $now + 3601 ), '...an hour later they no longer count' );
	}

	public function test_breaker_does_not_trip_when_most_attempts_are_ordinary() {
		for ( $i = 1; $i <= 12; $i++ ) {
			TAKRG_Breaker::record( "k$i", 0 === $i % 2, 5000 + $i ); // Every other attempt restricted: 50% at most.
		}
		$this->assertFalse( TAKRG_Breaker::is_tripped() );
	}

	public function test_real_checkout_attempts_trip_the_breaker_end_to_end() {
		$this->set( array( 'action' => 'notice' ) );
		for ( $i = 1; $i <= 6; $i++ ) { // Six different refusing customers try to order within the hour.
			$this->refuse( $i, array( 'phone' => '2012345' . $i, 'email' => "r$i@x.com" ) );
		}
		$refused = 0;
		for ( $i = 1; $i <= 6; $i++ ) {
			TAKRG_Checkout::reset_cache();
			TAKRG_Breaker::new_request(); // Every checkout attempt is its own request.
			$errors = new WP_Error();
			TAKRG_Checkout::validate_classic( array( 'payment_method' => 'cod', 'billing_phone' => '2012345' . $i, 'billing_email' => "r$i@x.com", 'billing_country' => 'TN' ), $errors );
			$refused += $errors->errors ? 1 : 0;
		}
		TAKRG_Breaker::new_request();
		$this->assertTrue( TAKRG_Breaker::is_tripped() );
		$this->assertSame( 5, $refused, 'attempts 1-5 refused: the 5th trips the breaker, from the next attempt on COD is back' );
		TAKRG_Checkout::reset_cache();
		$later = new WP_Error();
		TAKRG_Checkout::validate_classic( array( 'payment_method' => 'cod', 'billing_phone' => '20123451', 'billing_email' => 'later@x.com', 'billing_country' => 'TN' ), $later );
		$this->assertSame( array(), $later->errors, 'the 6th attempt is let through' );
	}

	public function test_store_api_attempts_are_counted_before_woocommerce_can_refuse_the_payment_method() {
		$this->set( array( 'action' => 'hide' ) );
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->refuse( $i, array( 'phone' => '2012345' . $i, 'email' => "r$i@x.com" ) );
		}
		$mk = function ( $i ) {
			$r         = new WP_REST_Request();
			$r->params = array( 'billing_address' => array( 'phone' => '2012345' . $i, 'email' => "r$i@x.com", 'country' => 'TN' ), 'payment_method' => 'cod' );
			return $r;
		};
		$other        = $mk( 1 );
		$other->route = '/wc/store/v1/cart';
		TAKRG_Checkout::record_store_api_attempt( 'resp', array(), $other );
		$put         = $mk( 1 );
		$put->method = 'PUT';
		TAKRG_Checkout::record_store_api_attempt( 'resp', array(), $put );
		$this->assertSame( 'resp', TAKRG_Checkout::record_store_api_attempt( 'resp', array(), $mk( 1 ) ), 'the response is passed through untouched' );
		TAKRG_Breaker::new_request();
		for ( $i = 2; $i <= 5; $i++ ) {
			TAKRG_Checkout::reset_cache();
			TAKRG_Checkout::record_store_api_attempt( null, array(), $mk( $i ) );
		}
		TAKRG_Breaker::new_request();
		$this->assertTrue( TAKRG_Breaker::is_tripped(), 'five restricted checkout POSTs trip it; cart reads and PUTs did not count' );
	}

	public function test_test_mode_does_not_feed_the_breaker() {
		unset( WPStub::$options['takrg_settings'] );
		WPStub::$options['takrg_settings'] = array( 'action' => 'hide' );
		for ( $i = 1; $i <= 6; $i++ ) {
			$this->refuse( $i, array( 'phone' => '2012345' . $i, 'email' => "r$i@x.com" ) );
			TAKRG_Checkout::reset_cache();
			TAKRG_Checkout::validate_classic( array( 'payment_method' => 'cod', 'billing_phone' => '2012345' . $i, 'billing_email' => "r$i@x.com", 'billing_country' => 'TN' ), new WP_Error() );
		}
		$this->assertFalse( TAKRG_Breaker::is_tripped() );
	}

	// ---------------------------------------------------------------- fail-open

	public function test_any_exception_during_the_check_allows_the_order() {
		$this->set( array( 'action' => 'hide' ) );
		$this->refuse();
		$this->as_checkout( '20 123 456' );
		add_filter( 'takrg_is_risky', function () { throw new RuntimeException( 'boom' ); } );
		$this->assertSame( $this->gateways(), TAKRG_Checkout::filter_gateways( $this->gateways() ), 'gateways untouched' );
		$errors = new WP_Error();
		TAKRG_Checkout::validate_classic( array( 'payment_method' => 'cod', 'billing_phone' => '20123456', 'billing_email' => 'x@x.com', 'billing_country' => 'TN' ), $errors );
		$this->assertSame( array(), $errors->errors, 'classic: no error' );
		TAKRG_Checkout::validate_store_api( new WC_Order( 80, array( 'phone' => '20123456' ) ), array( 'payment_method' => 'cod' ) );
		$new = new WC_Order( 81, array( 'phone' => '20123456' ) );
		TAKRG_Checkout::tag_order( $new );
		$this->assertSame( array(), $new->meta, 'no tag, no crash' );
		$events = array_column( TAKRG_Log::all(), 'event' );
		$this->assertContains( 'error', $events, 'the failure is logged' );
		$this->addToAssertionCount( 1 );
	}

	public function test_a_database_error_allows_the_order_too() {
		$this->set( array( 'action' => 'notice' ) );
		$GLOBALS['wpdb']->pdo->exec( 'DROP TABLE wp_takrg_refusals' );
		$errors = new WP_Error();
		TAKRG_Checkout::validate_classic( array( 'payment_method' => 'cod', 'billing_phone' => '20123456', 'billing_email' => 'x@x.com', 'billing_country' => 'TN' ), $errors );
		$this->assertSame( array(), $errors->errors );
	}

	// ---------------------------------------------------------------- allow-list, block rules, patterns

	public function test_allow_list_beats_any_number_of_refusals() {
		$this->set( array( 'action' => 'hide' ) );
		$this->refuse();
		$this->refuse( 2 );
		$this->assertGreaterThan( 0, TAKRG_Rules::add( 'allow', '+216 20 123 456' ) );
		$this->as_checkout( '20 123 456' );
		$this->assertSame( $this->gateways(), TAKRG_Checkout::filter_gateways( $this->gateways() ) );
		$new = new WC_Order( 90, array( 'phone' => '20123456', 'email' => 'q@x.com' ) );
		TAKRG_Checkout::tag_order( $new );
		$this->assertSame( array(), $new->meta, 'not even tagged' );
		$this->assertTrue( TAKRG_Checkout::assess( '20123456', '', 'TN' )['allowed'] );
	}

	public function test_allow_list_works_by_email_and_by_pattern() {
		$this->set( array( 'action' => 'hide' ) );
		$this->refuse( 1, array( 'phone' => '20123456', 'email' => 'vip@corp.example' ) );
		TAKRG_Rules::add( 'allow', '*@corp.example' );
		$this->as_checkout( '20 123 456', 'someone@corp.example' );
		$this->assertArrayHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ) );
	}

	public function test_block_rule_counts_as_reaching_the_threshold() {
		$this->set( array( 'action' => 'hide', 'threshold' => 3 ) );
		TAKRG_Rules::add( 'block', '*@fakeorders.example' );
		TAKRG_Rules::add( 'block', '+21699*' );
		$this->as_checkout( '55 000 111', 'spam@fakeorders.example' );
		$this->assertArrayNotHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ) );
		TAKRG_Checkout::reset_cache();
		$this->as_checkout( '99 123 456', 'ok@x.com' );
		$this->assertArrayNotHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ), 'phone prefix' );
		TAKRG_Checkout::reset_cache();
		$this->as_checkout( '55 000 111', 'ok@x.com' );
		$this->assertArrayHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ), 'unrelated customer' );
	}

	public function test_allow_beats_block() {
		$this->set( array( 'action' => 'hide' ) );
		TAKRG_Rules::add( 'block', '*@x.example' );
		TAKRG_Rules::add( 'allow', 'friend@x.example' );
		$this->assertFalse( TAKRG_Checkout::assess( '', 'friend@x.example' )['risky'] );
		$this->assertTrue( TAKRG_Checkout::assess( '', 'other@x.example' )['risky'] );
	}

	public function test_rule_parsing_and_validation() {
		$this->assertSame( array( 'email', 'a@b.com' ), TAKRG_Rules::parse( ' A@B.com ' ) );
		$this->assertSame( array( 'email', '*@b.com' ), TAKRG_Rules::parse( '*@B.com' ) );
		$this->assertSame( array( 'email', '*.mailinator.com' ), TAKRG_Rules::parse( '*.mailinator.com' ) );
		$this->assertSame( array( 'phone', '21620123456' ), TAKRG_Rules::parse( '20 123 456', 'TN' ) );
		$this->assertSame( array( 'phone', '21620*' ), TAKRG_Rules::parse( '+216 20*' ) );
		$this->assertSame( array( 'phone', '21620*' ), TAKRG_Rules::parse( '00216 20*' ) );
		foreach ( array( '', '*', '**', 'garbage', '20*', '+2*', 'not-an-email@' ) as $bad ) {
			$this->assertNull( TAKRG_Rules::parse( $bad ), $bad );
		}
		$this->assertGreaterThan( 0, TAKRG_Rules::add( 'allow', 'a@b.com' ) );
		$this->assertSame( 0, TAKRG_Rules::add( 'allow', 'A@B.com' ), 'no duplicates' );
		$this->assertSame( 0, TAKRG_Rules::add( 'maybe', 'c@d.com' ), 'unknown list' );
		$this->assertTrue( TAKRG_Rules::pattern_matches( '*@b.com', 'x@b.com' ) );
		$this->assertFalse( TAKRG_Rules::pattern_matches( '*@b.com', 'x@b.com.evil.com' ), 'anchored' );
		$this->assertFalse( TAKRG_Rules::pattern_matches( 'a.c*', 'abc@x' ), 'the dot is literal' );
	}

	public function test_rules_are_deleted_and_exported_and_erased_with_the_person() {
		$id = TAKRG_Rules::add( 'allow', 'person@x.com' );
		TAKRG_Rules::add( 'allow', 'other@x.com' );
		$out = TAKRG_Privacy::export( 'person@x.com' );
		$this->assertSame( 'takrg-rules', $out['data'][0]['group_id'] );
		TAKRG_Privacy::erase( 'person@x.com' );
		$this->assertCount( 1, TAKRG_Rules::all() );
		TAKRG_Rules::delete( TAKRG_Rules::all()[0]['id'] );
		$this->assertCount( 0, TAKRG_Rules::all() );
		$this->assertGreaterThan( 0, $id );
	}

	// ---------------------------------------------------------------- retention, log

	public function test_retention_removes_old_records_and_log_entries_only_when_set() {
		TAKRG_Store::add( '21620123456', '', 1, 'order' );
		TAKRG_Store::add( '21620999999', '', 2, 'order' );
		$GLOBALS['wpdb']->pdo->exec( "UPDATE wp_takrg_refusals SET created_at = '2020-01-01 00:00:00' WHERE order_id = 1" );
		TAKRG_Log::add( 'tagged', array( 'who' => 'x' ) );
		$GLOBALS['wpdb']->pdo->exec( "UPDATE wp_takrg_log SET created_at = '2020-01-01 00:00:00'" );
		TAKRG_Plugin::cleanup(); // retention 0: keep everything.
		$this->assertSame( 2, TAKRG_Store::total() );
		$this->set( array( 'retention' => 24 ) );
		TAKRG_Plugin::cleanup();
		$this->assertSame( 1, TAKRG_Store::total() );
		$this->assertSame( '21620999999', TAKRG_Store::all()[0]['phone'] );
		$this->assertCount( 0, TAKRG_Log::all() );
	}

	public function test_daily_cleanup_is_scheduled_once_and_removed_on_deactivation() {
		TAKRG_Plugin::schedule();
		TAKRG_Plugin::schedule();
		$this->assertArrayHasKey( 'takrg_daily_cleanup', WPStub::$cron );
		TAKRG_Plugin::deactivate();
		$this->assertArrayNotHasKey( 'takrg_daily_cleanup', WPStub::$cron );
	}

	public function test_log_masks_customers_and_keeps_only_the_last_500() {
		$this->assertSame( '+216***456', TAKRG_Log::mask( '21620123456', 'a@b.com' ) );
		$this->assertSame( 'a***@b.com', TAKRG_Log::mask( '', 'abc@b.com' ) );
		$this->assertSame( '', TAKRG_Log::mask( '', '' ) );
		for ( $i = 0; $i < 520; $i++ ) {
			TAKRG_Log::add( 'tagged', array( 'order_id' => $i ) );
		}
		$count = (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_takrg_log' );
		$this->assertLessThanOrEqual( 500, $count );
		$this->assertGreaterThan( 490, $count );
		$this->assertCount( 50, TAKRG_Log::all( 50 ) );
	}

	public function test_log_does_not_store_a_full_phone_or_email() {
		$this->set( array( 'action' => 'notice' ) );
		$this->refuse( 1, array( 'phone' => '20 123 456', 'email' => 'secret.person@example.com' ) );
		TAKRG_Checkout::validate_classic( array( 'payment_method' => 'cod', 'billing_phone' => '20 123 456', 'billing_email' => 'secret.person@example.com', 'billing_country' => 'TN' ), new WP_Error() );
		$dump = json_encode( TAKRG_Log::all() );
		$this->assertStringNotContainsString( '21620123456', $dump );
		$this->assertStringNotContainsString( 'secret.person', $dump );
		$this->assertStringContainsString( '+216***456', $dump );
	}

	// ---------------------------------------------------------------- order actions and scan

	public function test_order_screen_actions_mark_and_clear() {
		$this->assertArrayHasKey( 'takrg_mark_refused', TAKRG_Recorder::order_actions( array() ) );
		$this->assertArrayHasKey( 'takrg_clear_refusal', TAKRG_Recorder::order_actions( array() ) );
		$o = new WC_Order( 33, array( 'phone' => '20123456' ) );
		TAKRG_Recorder::action_mark_refused( $o );
		$this->assertSame( 'takeed-refused', $o->status );
		TAKRG_Recorder::on_status_changed( 33, 'on-hold', 'takeed-refused', $o );
		$this->assertSame( 1, TAKRG_Store::total() );
		TAKRG_Recorder::action_clear_refusal( $o );
		$this->assertSame( 0, TAKRG_Store::total() );
		WPStub::$caps['manage_woocommerce'] = false;
		$o2 = new WC_Order( 34 );
		TAKRG_Recorder::action_mark_refused( $o2 );
		$this->assertSame( 'on-hold', $o2->status, 'needs the capability' );
	}

	public function test_scan_existing_orders_is_idempotent() {
		$GLOBALS['takrg_scan_orders'] = array( new WC_Order( 101, array( 'phone' => '20 111 111' ) ), new WC_Order( 102, array( 'phone' => '20 222 222' ) ) );
		$_REQUEST['_wpnonce']         = 'n';
		$_POST                        = array();
		foreach ( array( 1, 2 ) as $run ) {
			try {
				TAKRG_Admin::handle_scan();
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		$this->assertSame( 2, TAKRG_Store::total(), 'second run adds nothing' );
		$this->assertSame( 'scan', TAKRG_Store::all()[0]['source'] );
	}

	public function test_new_admin_actions_need_capability_and_nonce() {
		foreach ( array( 'handle_rule_add', 'handle_rule_delete', 'handle_scan', 'handle_breaker_reset' ) as $h ) {
			$_REQUEST = array();
			try {
				TAKRG_Admin::$h();
				$this->fail( "$h without nonce" );
			} catch ( RuntimeException $e ) {
				$this->assertSame( 'bad nonce', $e->getMessage(), $h );
			}
			WPStub::$caps['manage_woocommerce'] = false;
			$_REQUEST['_wpnonce']               = 'n';
			try {
				TAKRG_Admin::$h();
				$this->fail( "$h without capability" );
			} catch ( RuntimeException $e ) {
				$this->assertSame( 'wp_die', $e->getMessage(), $h );
			}
			WPStub::$caps['manage_woocommerce'] = true;
		}
	}

	public function test_rules_and_breaker_admin_flow() {
		$_REQUEST['_wpnonce'] = 'n';
		$_POST                = array( 'takrg_type' => 'block', 'takrg_value' => '*@spam.example', 'takrg_country' => 'TN' );
		try {
			TAKRG_Admin::handle_rule_add();
		} catch ( TAKRG_Redirect $r ) {
			$this->assertStringContainsString( 'takrg_msg=rule_added', WPStub::$redirect );
		}
		$_POST = array( 'takrg_type' => 'block', 'takrg_value' => '*' );
		try {
			TAKRG_Admin::handle_rule_add();
		} catch ( TAKRG_Redirect $r ) {
			$this->assertStringContainsString( 'takrg_msg=rule_invalid', WPStub::$redirect );
		}
		TAKRG_Breaker::record( 'a', true, time() );
		update_option( 'takrg_breaker', array( 'events' => array(), 'tripped' => time() ) );
		TAKRG_Breaker::new_request(); // The admin page is a new request.
		ob_start();
		TAKRG_Admin::breaker_notice();
		$this->assertStringContainsString( 'switched itself', ob_get_clean() );
		try {
			TAKRG_Admin::handle_breaker_reset();
		} catch ( TAKRG_Redirect $r ) {
			$this->assertStringContainsString( 'takrg_msg=breaker_reset', WPStub::$redirect );
		}
		$this->assertFalse( TAKRG_Breaker::is_tripped() );
		ob_start();
		TAKRG_Admin::breaker_notice();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_settings_page_shows_test_mode_rules_scan_and_log() {
		TAKRG_Log::add( 'would_apply', array( 'action' => 'hide', 'who' => '+216***456', 'refusals' => 2 ) );
		TAKRG_Rules::add( 'allow', 'vip@x.com' );
		unset( WPStub::$options['takrg_settings'] );
		ob_start();
		TAKRG_Admin::render();
		$html = ob_get_clean();
		foreach ( array( 'Test mode is on', 'name="takrg_settings[mode]"', 'name="takrg_settings[retention]"', 'takrg_rule_add', 'takrg_scan', 'Would apply (test mode)', '+216***456', 'vip@x.com' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html, $needle );
		}
		$this->assertDoesNotMatchRegularExpression( '/style="[^"]*(left|right|float)/i', $html );
		$this->assertStringNotContainsStringIgnoringCase( 'upgrade', $html, 'no upsell' );
		$this->assertStringNotContainsStringIgnoringCase( 'pro version', $html );
	}
}
