<?php
final class CheckoutTest extends TAKRG_TestCase {

	private function gateways() {
		return array( 'cod' => 'COD', 'bacs' => 'BACS', 'stripe' => 'Card' );
	}

	private function as_checkout( $phone, $email = 'new@x.com', $country = 'TN' ) {
		$_POST = array( 'billing_phone' => $phone, 'billing_email' => $email, 'billing_country' => $country );
	}

	public function test_threshold_logic() {
		$this->assertFalse( TAKRG_Checkout::is_risky( 0 ), 'zero refusals is never a risk' );
		$this->assertTrue( TAKRG_Checkout::is_risky( 1 ), 'default threshold is 1' );
		$this->set( array( 'threshold' => 3 ) );
		$this->assertFalse( TAKRG_Checkout::is_risky( 2 ) );
		$this->assertTrue( TAKRG_Checkout::is_risky( 3 ) );
		add_filter( 'takrg_is_risky', function () { return false; } );
		$this->assertFalse( TAKRG_Checkout::is_risky( 9 ), 'filter can override' );
	}

	public function test_default_action_is_tag_only_and_never_hides_anything() {
		$this->refuse();
		$this->as_checkout( '+216 20 123 456' );
		$this->assertSame( $this->gateways(), TAKRG_Checkout::filter_gateways( $this->gateways() ) );
		$errors = new WP_Error();
		TAKRG_Checkout::validate_classic( array( 'payment_method' => 'cod', 'billing_phone' => '20123456', 'billing_email' => 'x@x.com' ), $errors );
		$this->assertSame( array(), $errors->errors );
		$this->assertSame( 'tag', TAKRG_Settings::get( 'action' ) );
	}

	public function test_hide_removes_only_cod_for_a_known_phone_in_any_format() {
		$this->set( array( 'action' => 'hide' ) );
		$this->refuse();
		foreach ( array( '20 123 456', '+216 20 123 456', '00216-20-123-456', '٢٠١٢٣٤٥٦' ) as $typed ) {
			TAKRG_Checkout::reset_cache();
			$this->as_checkout( $typed );
			$this->assertSame( array( 'bacs' => 'BACS', 'stripe' => 'Card' ), TAKRG_Checkout::filter_gateways( $this->gateways() ), $typed );
		}
	}

	public function test_hide_matches_by_email_too() {
		$this->set( array( 'action' => 'hide' ) );
		$this->refuse( 1, array( 'phone' => '', 'email' => 'amira@example.com' ) );
		$this->as_checkout( '55 000 111', 'AMIRA@example.com' );
		$this->assertArrayNotHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ) );
	}

	public function test_hide_leaves_unknown_customers_alone() {
		$this->set( array( 'action' => 'hide' ) );
		$this->refuse();
		$this->as_checkout( '55 000 111' );
		$this->assertSame( $this->gateways(), TAKRG_Checkout::filter_gateways( $this->gateways() ) );
	}

	public function test_hide_respects_the_threshold() {
		$this->set( array( 'action' => 'hide', 'threshold' => 2 ) );
		$this->refuse( 1 );
		$this->as_checkout( '20 123 456' );
		$this->assertArrayHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ) );
		$this->refuse( 2 );
		TAKRG_Checkout::reset_cache();
		$this->assertArrayNotHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ) );
	}

	public function test_hide_reads_the_phone_from_update_order_review_post_data() {
		$this->set( array( 'action' => 'hide' ) );
		$this->refuse();
		$_POST = array( 'post_data' => 'billing_first_name=A&billing_phone=20+123+456&billing_email=n%40x.com&billing_country=TN' );
		$this->assertArrayNotHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ) );
	}

	public function test_hide_works_for_the_store_api_block_checkout() {
		$this->set( array( 'action' => 'hide' ) );
		$this->refuse();
		WPStub::$raw_body = json_encode( array( 'billing_address' => array( 'phone' => '+216 20 123 456', 'email' => 'n@x.com', 'country' => 'TN' ), 'payment_method' => 'cod' ) );
		$this->assertArrayNotHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ) );
	}

	public function test_hide_uses_the_customer_session_when_the_request_has_no_billing_data() {
		$this->set( array( 'action' => 'hide' ) );
		$this->refuse();
		WC()->customer->phone   = '20123456';
		WC()->customer->country = 'TN';
		$this->assertArrayNotHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ) );
		WC()->customer->phone = '';
	}

	public function test_hide_does_nothing_in_the_admin_screens() {
		$this->set( array( 'action' => 'hide' ) );
		$this->refuse();
		$this->as_checkout( '20 123 456' );
		WPStub::$is_admin = true;
		$this->assertArrayHasKey( 'cod', TAKRG_Checkout::filter_gateways( $this->gateways() ) );
	}

	public function test_notice_action_refuses_cod_with_a_neutral_message_in_classic_and_block_checkout() {
		$this->set( array( 'action' => 'notice' ) );
		$this->refuse();
		$errors = new WP_Error();
		TAKRG_Checkout::validate_classic( array( 'payment_method' => 'cod', 'billing_phone' => '20123456', 'billing_email' => 'x@x.com', 'billing_country' => 'TN' ), $errors );
		$this->assertArrayHasKey( 'takrg_cod_unavailable', $errors->errors );
		$this->assertStringContainsString( 'choose another payment method', $errors->errors['takrg_cod_unavailable'][0] );
		$this->assertStringNotContainsStringIgnoringCase( 'refus', $errors->errors['takrg_cod_unavailable'][0], 'the message is neutral' );

		$ok = new WP_Error();
		TAKRG_Checkout::validate_classic( array( 'payment_method' => 'bacs', 'billing_phone' => '20123456', 'billing_email' => 'x@x.com' ), $ok );
		$this->assertSame( array(), $ok->errors, 'other payment methods are fine' );

		$order = new WC_Order( 50, array( 'phone' => '20123456', 'email' => 'x@x.com' ) );
		try {
			TAKRG_Checkout::validate_store_api( $order, array( 'payment_method' => 'cod' ) );
			$this->fail( 'RouteException expected' );
		} catch ( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e ) {
			$this->assertSame( 'takrg_cod_unavailable', $e->error_code );
		}
		TAKRG_Checkout::validate_store_api( $order, array( 'payment_method' => 'bacs' ) );
		$this->addToAssertionCount( 1 );
	}

	public function test_notice_slot_is_printed_and_refreshed_only_for_the_notice_action() {
		$this->refuse();
		$this->as_checkout( '20 123 456' );
		ob_start();
		TAKRG_Checkout::render_notice();
		$this->assertSame( '', ob_get_clean() );
		$this->assertSame( array(), TAKRG_Checkout::notice_fragment( array() ) );

		$this->set( array( 'action' => 'notice' ) );
		ob_start();
		TAKRG_Checkout::render_notice();
		$this->assertStringContainsString( 'takrg-notice-slot', ob_get_clean() );
		$f = TAKRG_Checkout::notice_fragment( array() );
		$this->assertStringContainsString( 'takrg-notice', $f['.takrg-notice-slot'] );
		$this->assertStringContainsString( 'choose another payment method', $f['.takrg-notice-slot'] );

		$this->as_checkout( '55 000 111' );
		TAKRG_Checkout::reset_cache();
		$this->assertStringNotContainsString( 'woocommerce-info', TAKRG_Checkout::notice_fragment( array() )['.takrg-notice-slot'], 'a clean customer gets an empty slot' );
	}

	public function test_refresh_script_only_on_checkout_and_only_when_the_action_restricts() {
		WPStub::$options['_is_checkout'] = true;
		TAKRG_Checkout::refresh_script();
		$this->assertCount( 0, $this->fired( 'inline_script' ), 'tag only: nothing to refresh' );
		$this->set( array( 'action' => 'hide' ) );
		WPStub::$options['_is_checkout'] = false;
		TAKRG_Checkout::refresh_script();
		$this->assertCount( 0, $this->fired( 'inline_script' ), 'not the checkout page' );
		WPStub::$options['_is_checkout'] = true;
		TAKRG_Checkout::refresh_script();
		$s = $this->fired( 'inline_script' );
		$this->assertSame( 'wc-checkout', $s[0][1][0] );
		$this->assertStringContainsString( 'update_checkout', $s[0][1][1] );
		$this->assertStringNotContainsString( 'http', $s[0][1][1], 'no URL, nothing is sent' );
	}

	public function test_every_action_tags_the_new_order_once_with_note_and_meta() {
		foreach ( array( 'tag', 'hide', 'notice' ) as $action ) {
			$this->setUp();
			$this->set( array( 'action' => $action ) );
			$this->refuse();
			$new = new WC_Order( 60, array( 'phone' => '+216 20 123 456', 'email' => 'new@x.com' ) );
			TAKRG_Checkout::tag_order( $new );
			TAKRG_Checkout::tag_order( $new );
			$this->assertSame( 1, $new->meta['_takrg_risk'], $action );
			$this->assertCount( 1, $new->notes, $action );
			$this->assertStringContainsString( 'COD risk', $new->notes[0] );
			$this->assertSame( 1, $new->saved );
		}
	}

	public function test_clean_customer_is_not_tagged() {
		$new = new WC_Order( 61, array( 'phone' => '55 000 111', 'email' => 'clean@x.com' ) );
		TAKRG_Checkout::tag_order( $new );
		$this->assertSame( array(), $new->meta );
		$this->assertSame( array(), $new->notes );
	}

	public function test_hooks_are_registered_for_classic_and_store_api() {
		TAKRG_Checkout::init();
		foreach ( array( 'woocommerce_available_payment_gateways', 'woocommerce_after_checkout_validation', 'woocommerce_store_api_checkout_update_order_from_request', 'woocommerce_checkout_order_processed', 'woocommerce_store_api_checkout_order_processed', 'woocommerce_update_order_review_fragments', 'wp_enqueue_scripts' ) as $h ) {
			$this->assertArrayHasKey( $h, WPStub::$filters + WPStub::$actions, $h );
		}
	}
}
