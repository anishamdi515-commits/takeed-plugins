<?php
final class PrivacyAndAdminTest extends TAKRG_TestCase {

	public function test_exporter_and_eraser_are_registered() {
		$this->assertArrayHasKey( 'takeed-refusal-guard', TAKRG_Privacy::register_exporter( array() ) );
		$this->assertArrayHasKey( 'takeed-refusal-guard', TAKRG_Privacy::register_eraser( array() ) );
	}

	public function test_exporter_returns_the_records_of_the_person() {
		$this->refuse( 1, array( 'phone' => '20 123 456', 'email' => 'amira@example.com' ) );
		$this->refuse( 2, array( 'phone' => '20123456', 'email' => 'other@example.com' ) ); // same phone, other e-mail: same person.
		$this->refuse( 3, array( 'phone' => '55 000 111', 'email' => 'stranger@example.com' ) );
		$out = TAKRG_Privacy::export( 'Amira@Example.com' );
		$this->assertTrue( $out['done'] );
		$this->assertCount( 2, $out['data'] );
		$this->assertSame( 'takrg-refusals', $out['data'][0]['group_id'] );
		$this->assertSame( '21620123456', $out['data'][0]['data'][0]['value'] );
		$this->assertSame( array(), TAKRG_Privacy::export( 'nobody@example.com' )['data'] );
	}

	public function test_exporter_uses_the_phone_of_the_customer_account() {
		WPStub::$users['acc@example.com'] = (object) array( 'ID' => 5 );
		WPStub::$usermeta[5]              = array( 'billing_phone' => '20 123 456', 'billing_country' => 'TN' );
		$this->refuse( 1, array( 'phone' => '20 123 456', 'email' => 'guest@example.com' ) );
		$this->assertCount( 1, TAKRG_Privacy::export( 'acc@example.com' )['data'] );
	}

	public function test_exporter_pages() {
		for ( $i = 1; $i <= 51; $i++ ) {
			TAKRG_Store::add( '21620123456', 'p@x.com', $i, 'order' );
		}
		$p1 = TAKRG_Privacy::export( 'p@x.com', 1 );
		$p2 = TAKRG_Privacy::export( 'p@x.com', 2 );
		$this->assertFalse( $p1['done'] );
		$this->assertCount( 50, $p1['data'] );
		$this->assertTrue( $p2['done'] );
		$this->assertCount( 1, $p2['data'] );
	}

	public function test_eraser_removes_the_person_and_only_the_person() {
		$this->refuse( 1, array( 'phone' => '20 123 456', 'email' => 'amira@example.com' ) );
		$this->refuse( 2, array( 'phone' => '20123456', 'email' => 'other@example.com' ) );
		$this->refuse( 3, array( 'phone' => '55 000 111', 'email' => 'stranger@example.com' ) );
		$res = TAKRG_Privacy::erase( 'amira@example.com' );
		$this->assertTrue( $res['items_removed'] );
		$this->assertFalse( $res['items_retained'] );
		$this->assertTrue( $res['done'] );
		$this->assertSame( 1, TAKRG_Store::total() );
		$this->assertSame( 'stranger@example.com', TAKRG_Store::all()[0]['email'] );
		$this->assertFalse( TAKRG_Privacy::erase( 'nobody@example.com' )['items_removed'] );
	}

	public function test_policy_text_is_added() {
		TAKRG_Privacy::policy_text();
		$this->assertArrayHasKey( 'Takeed Refusal Guard for WooCommerce', WPStub::$policy );
	}

	// ---- settings ----

	public function test_settings_are_sanitised() {
		$s = TAKRG_Settings::sanitize( array( 'threshold' => '-5', 'action' => 'delete-everything', 'statuses' => array( 'wc-cancelled', 'bogus', 'takeed-refused' ), 'default_country' => 'xx' ) );
		$this->assertSame( 5, $s['threshold'] );
		$this->assertSame( 'tag', $s['action'] );
		$this->assertSame( array( 'cancelled', 'takeed-refused' ), $s['statuses'] );
		$this->assertSame( 'TN', $s['default_country'] );
		$this->assertSame( array( 'takeed-refused' ), TAKRG_Settings::sanitize( array( 'statuses' => array( 'checkout-draft' ) ) )['statuses'], 'the internal draft status cannot be chosen' );
		$this->assertSame( 100, TAKRG_Settings::sanitize( array( 'threshold' => 9999 ) )['threshold'] );
		$this->assertSame( array( 'takeed-refused' ), TAKRG_Settings::sanitize( array( 'statuses' => array() ) )['statuses'], 'empty selection falls back to the default status' );
		$this->assertSame( 'EG', TAKRG_Settings::sanitize( array( 'default_country' => 'eg' ) )['default_country'] );
	}

	public function test_defaults_use_the_shop_country_when_supported() {
		WPStub::$options['woocommerce_default_country'] = 'MA';
		$this->assertSame( 'MA', TAKRG_Settings::get( 'default_country' ) );
		WPStub::$options['woocommerce_default_country'] = 'FR';
		$this->assertSame( 'TN', TAKRG_Settings::get( 'default_country' ) );
		$this->assertSame( 1, TAKRG_Settings::get( 'threshold' ) );
		$this->assertSame( array( 'takeed-refused' ), TAKRG_Settings::counted_statuses() );
	}

	// ---- admin actions ----

	public function test_every_admin_action_needs_the_capability() {
		WPStub::$caps['manage_woocommerce'] = false;
		$_REQUEST['_wpnonce']               = 'n';
		foreach ( array( 'handle_add', 'handle_remove', 'handle_delete', 'handle_import', 'handle_export' ) as $h ) {
			try {
				TAKRG_Admin::$h();
				$this->fail( "$h ran without the capability" );
			} catch ( RuntimeException $e ) {
				$this->assertSame( 'wp_die', $e->getMessage(), $h );
			}
		}
		$this->assertSame( 'manage_woocommerce', TAKRG_Admin::capability() );
	}

	public function test_every_admin_action_needs_a_nonce() {
		$_REQUEST = array();
		foreach ( array( 'handle_add', 'handle_remove', 'handle_delete', 'handle_import', 'handle_export' ) as $h ) {
			try {
				TAKRG_Admin::$h();
				$this->fail( "$h ran without a nonce" );
			} catch ( RuntimeException $e ) {
				$this->assertSame( 'bad nonce', $e->getMessage(), $h );
			}
		}
	}

	private function run_action( $method ) {
		$_REQUEST['_wpnonce'] = 'n';
		try {
			TAKRG_Admin::$method();
			$this->fail( 'no redirect' );
		} catch ( TAKRG_Redirect $r ) {
			return WPStub::$redirect;
		}
	}

	public function test_manual_add_then_remove_by_any_format() {
		$_POST = array( 'takrg_phone' => '٢٠ ١٢٣ ٤٥٦', 'takrg_country' => 'TN', 'takrg_email' => '', 'takrg_times' => '2' );
		$this->assertStringContainsString( 'takrg_msg=added&takrg_num=2', $this->run_action( 'handle_add' ) );
		$this->assertSame( 2, TAKRG_Store::count( '21620123456', '' ) );
		$this->assertSame( 'manual', TAKRG_Store::all()[0]['source'] );

		$_POST = array( 'takrg_phone' => '+216 20 123 456', 'takrg_country' => 'EG', 'takrg_email' => '' );
		$this->assertStringContainsString( 'takrg_msg=removed&takrg_num=2', $this->run_action( 'handle_remove' ) );
		$this->assertSame( 0, TAKRG_Store::total() );

		$_POST = array( 'takrg_phone' => 'abc', 'takrg_email' => 'nope' );
		$this->assertStringContainsString( 'takrg_msg=invalid', $this->run_action( 'handle_add' ) );
		$this->assertStringContainsString( 'takrg_msg=invalid', $this->run_action( 'handle_remove' ) );
	}

	public function test_delete_one_record() {
		$id    = TAKRG_Store::add( '21620123456', '', 0, 'manual' );
		$keep  = TAKRG_Store::add( '21699000111', '', 0, 'manual' );
		$_POST = array( 'takrg_id' => (string) $id );
		$this->run_action( 'handle_delete' );
		$this->assertSame( 1, TAKRG_Store::total() );
		$this->assertSame( (string) $keep, (string) TAKRG_Store::all()[0]['id'] );
	}

	public function test_import_skips_duplicates_and_bad_rows_and_rejects_non_uploads() {
		$csv = "phone,email\n20 123 456,a@x.com\n20 123 456,a@x.com\ngarbage,\n0612345678\n";
		$this->assertSame( 2, TAKRG_Admin::import_text( $csv, 'TN' ) );
		$this->assertSame( 0, TAKRG_Admin::import_text( $csv, 'TN' ), 're-importing adds nothing' );
		$this->assertSame( 1, TAKRG_Store::count( '21620123456', '' ) );
		$this->assertSame( 1, TAKRG_Store::count( '', 'a@x.com' ) );
		$_FILES = array( 'takrg_csv' => array( 'tmp_name' => '/etc/passwd', 'name' => 'x.csv', 'size' => 10 ) );
		$this->assertStringContainsString( 'takrg_msg=badfile', $this->run_action( 'handle_import' ) );
	}

	public function test_csv_cells_are_safe_from_formula_injection() {
		$this->assertSame( '"\'=cmd|\' /C calc"', TAKRG_Admin::csv_cell( "=cmd|' /C calc" ) );
		$this->assertSame( '"\'+1"', TAKRG_Admin::csv_cell( '+1' ) );
		$this->assertSame( '"21620123456"', TAKRG_Admin::csv_cell( '21620123456' ) );
		$this->assertSame( '"a""b"', TAKRG_Admin::csv_cell( 'a"b' ) );
	}

	public function test_csv_parsing() {
		$rows = TAKRG_Admin::parse_csv( "phone,email\n+216 20 123 456,a@x.com\n\n0612345678\nb@x.com\n\"'+21699000111\",\n" );
		$this->assertSame( array( array( '+216 20 123 456', 'a@x.com' ), array( '0612345678', '' ), array( '', 'b@x.com' ), array( '+21699000111', '' ) ), $rows );
	}

	public function test_orders_column_shows_the_count_in_legacy_and_hpos_lists() {
		$this->refuse( 1 );
		$this->refuse( 2 );
		$cols = TAKRG_Admin::add_column( array( 'order_number' => 'Order', 'order_status' => 'Status', 'order_total' => 'Total' ) );
		$this->assertSame( array( 'order_number', 'order_status', 'takrg_risk', 'order_total' ), array_keys( $cols ) );
		WPStub::$orders[10] = new WC_Order( 10, array( 'phone' => '+216 20 123 456', 'email' => 'z@x.com' ) );
		ob_start();
		TAKRG_Admin::legacy_column( 'takrg_risk', 10 );
		$this->assertStringContainsString( '>2<', ob_get_clean() );
		ob_start();
		TAKRG_Admin::hpos_column( 'takrg_risk', new WC_Order( 11, array( 'phone' => '55 000 111', 'email' => 'c@x.com' ) ) );
		$this->assertStringNotContainsString( 'takrg-risk-count', ob_get_clean() );
		ob_start();
		TAKRG_Admin::hpos_column( 'other', WPStub::$orders[10] );
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_orders_column_hooks_cover_legacy_and_hpos_screens() {
		TAKRG_Admin::init();
		foreach ( array( 'manage_edit-shop_order_columns', 'manage_shop_order_posts_custom_column', 'manage_woocommerce_page_wc-orders_columns', 'manage_woocommerce_page_wc-orders_custom_column' ) as $h ) {
			$this->assertArrayHasKey( $h, WPStub::$filters + WPStub::$actions, $h );
		}
	}

	public function test_settings_page_renders_escaped_and_rtl_neutral() {
		TAKRG_Store::add( '21620123456', '<script>x</script>@evil.com', 0, 'manual' );
		$_GET = array( 'takrg_msg' => 'added', 'takrg_num' => '2' );
		ob_start();
		TAKRG_Admin::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'name="takrg_settings[threshold]"', $html );
		$this->assertStringContainsString( '2 records added.', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertDoesNotMatchRegularExpression( '/style="[^"]*(left|right|float)/i', $html, 'no hard-coded direction, so RTL admin screens mirror correctly' );
		foreach ( array( 'takrg_add', 'takrg_remove', 'takrg_import', 'takrg_export', 'takrg_delete' ) as $a ) {
			$this->assertStringContainsString( '"' . $a . '"', $html );
		}
	}
}
