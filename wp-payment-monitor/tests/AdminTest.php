<?php
final class AdminTest extends Takpm_TestCase {

	private function inbox() {
		return $this->html( function () { Takpm_Admin::render(); } );
	}

	private function seed() {
		$this->found( 'paid_not_processed', 11, array( 'amount' => 20, 'gateway' => 'stripe', 'gateway_title' => 'Card' ) );
		$this->found( 'cancelled_charged', 12, array( 'amount' => 900, 'gateway' => 'mollie', 'gateway_title' => 'Mollie', 'context' => array( 'status' => 'cancelled', 'txn' => 'tr_9' ) ) );
		$this->found( 'paid_not_processed', 13, array( 'amount' => 150, 'gateway' => 'stripe', 'gateway_title' => 'Card' ) );
		foreach ( array( 11, 12, 13 ) as $id ) {
			$this->order( $id );
		}
	}

	// ---------------------------------------------------------------- menu, access

	public function test_the_menu_is_a_woocommerce_submenu_for_shop_managers() {
		Takpm_Admin::menu();
		$call = $this->fired( 'add_submenu_page' )[0][1];
		$this->assertSame( 'woocommerce', $call[0] );
		$this->assertSame( 'Payment Monitor', $call[1] );
		$this->assertSame( 'manage_woocommerce', $call[3] );
		$this->assertSame( 'takpm-monitor', $call[4] );
	}

	public function test_without_the_capability_the_page_is_refused() {
		WPStub::$caps = array();
		$this->expectException( Takpm_Die::class );
		Takpm_Admin::render();
	}

	public function test_every_handler_needs_the_capability_and_a_nonce() {
		$this->seed();
		$id = (int) $this->finding( 'paid_not_processed', 11 )['id'];
		foreach ( array( 'dismiss', 'snooze', 'resolve', 'reopen' ) as $action ) {
			// No nonce.
			try {
				$this->post( $action, array( 'id' => $id ), false );
				$this->fail( "$action without nonce" );
			} catch ( Takpm_Die $e ) {
				$this->assertSame( 'bad nonce', $e->getMessage(), $action );
			}
			// A nonce of another action.
			try {
				$_POST = array( 'id' => $id, '_wpnonce' => 'nonce-takpm_other' );
				$_REQUEST = $_POST;
				call_user_func( array( 'Takpm_Admin', 'handle_' . $action ) );
				$this->fail( "$action with a wrong nonce" );
			} catch ( Takpm_Die $e ) {
				$this->assertSame( 'bad nonce', $e->getMessage() );
			}
			// A user without the capability, even with a valid nonce.
			WPStub::$caps = array();
			try {
				$this->post( $action, array( 'id' => $id ) );
				$this->fail( "$action without capability" );
			} catch ( Takpm_Die $e ) {
				$this->assertStringContainsString( 'not allowed', $e->getMessage(), $action );
			}
			WPStub::$caps = array( 'manage_woocommerce' => true );
		}
		foreach ( array( 'scan_now', 'save_settings' ) as $action ) {
			WPStub::$caps = array();
			try {
				$this->post( $action );
				$this->fail( "$action without capability" );
			} catch ( Takpm_Die $e ) {
				$this->assertStringContainsString( 'not allowed', $e->getMessage() );
			}
			WPStub::$caps = array( 'manage_woocommerce' => true );
			try {
				$this->post( $action, array(), false );
				$this->fail( "$action without nonce" );
			} catch ( Takpm_Die $e ) {
				$this->assertSame( 'bad nonce', $e->getMessage() );
			}
		}
		$this->assertSame( 'open', $this->finding( 'paid_not_processed', 11 )['state'], 'nothing changed' );
		$this->assertSame( array(), $this->scheduled( 'takpm_scan_start' ) );
	}

	public function test_init_registers_every_action_menu_assets_and_the_plugins_list_link() {
		Takpm_Admin::init();
		foreach ( Takpm_Admin::ACTIONS as $a ) {
			$this->assertContains( array( 'Takpm_Admin', 'handle_' . $a ), WPStub::$actions[ 'admin_post_takpm_' . $a ] );
			$this->assertTrue( is_callable( array( 'Takpm_Admin', 'handle_' . $a ) ) );
		}
		$this->assertArrayHasKey( 'admin_menu', WPStub::$actions );
		$links = Takpm_Admin::action_links( array( 'x' ) );
		$this->assertStringContainsString( 'page=takpm-monitor', $links[0] );
		$this->assertArrayNotHasKey( 'admin_post_nopriv_takpm_dismiss', WPStub::$actions, 'no action for logged-out users' );
	}

	public function test_the_style_is_loaded_on_our_page_only() {
		Takpm_Admin::assets( 'woocommerce_page_other' );
		$this->assertSame( array(), WPStub::$enqueued );
		Takpm_Admin::assets( 'woocommerce_page_takpm-monitor' );
		$this->assertSame( array( 'takpm-admin' ), WPStub::$enqueued );
	}

	// ---------------------------------------------------------------- inbox

	public function test_the_inbox_lists_the_findings_biggest_amount_first_with_the_order_link() {
		$this->seed();
		$html = $this->inbox();
		$this->assertLessThan( strpos( $html, 'data-finding="3"' ), strpos( $html, 'data-finding="2"' ), '900 before 150' );
		$this->assertLessThan( strpos( $html, 'data-finding="1"' ), strpos( $html, 'data-finding="3"' ), '150 before 20' );
		$this->assertStringContainsString( '900.00 USD', $html );
		$this->assertStringContainsString( '<a href="https://shop.test/wp-admin/admin.php?page=wc-orders&amp;action=edit&amp;id=12">#12</a>', $html );
		$this->assertStringContainsString( 'Mollie', $html );
		$this->assertStringContainsString( 'Cancelled but charged', $html );
		$this->assertStringContainsString( 'but gateway transaction tr_9 exists and no refund is recorded', $html );
		$this->assertStringContainsString( '2 hours', $html, 'age' );
	}

	public function test_the_summary_shows_the_count_and_the_money_at_risk() {
		$this->seed();
		$html = $this->inbox();
		$this->assertMatchesRegularExpression( '#class="takpm-open-count">3<#', $html );
		$this->assertStringContainsString( '1070.00 USD', $html );
	}

	public function test_an_empty_inbox_says_so() {
		$html = $this->inbox();
		$this->assertStringContainsString( 'No findings.', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}

	public function test_a_deleted_order_has_no_link() {
		$this->found( 'paid_not_processed', 99, array( 'amount' => 5 ) );
		$html = $this->inbox();
		$this->assertStringContainsString( '#99 <em>(deleted)</em>', $html );
	}

	public function test_a_gateway_wide_finding_shows_a_dash_not_an_order() {
		$n = Takpm_Checks::normalize( array( 'reason' => 'webhook_silence', 'check' => 'webhook_silence', 'order_id' => 0, 'gateway' => 'stripe', 'gateway_title' => 'Card', 'amount' => 75, 'context' => array( 'hours' => 6, 'created' => 5, 'expected' => 3 ) ), 'webhook_silence', array(), $this->ctx() );
		Takpm_Store::reconcile_check( 'webhook_silence', array( $n ) );
		$html = $this->inbox();
		$this->assertStringContainsString( '<td class="takpm-order">&mdash;</td>', $html );
		$this->assertStringContainsString( 'No payment completed in the last 6 hours, although 5 orders were placed (about 3 payments are usual in this time).', $html );
	}

	public function test_filters_apply_and_stay_selected() {
		$this->seed();
		$_GET = array( 'gateway' => 'mollie' );
		$html = $this->inbox();
		$this->assertStringContainsString( 'data-finding="2"', $html );
		$this->assertStringNotContainsString( 'data-finding="1"', $html );
		$this->assertStringContainsString( '<option value="mollie" selected="selected">', $html );

		$_GET = array( 'check' => 'paid_not_processed' );
		$html = $this->inbox();
		$this->assertStringNotContainsString( 'data-finding="2"', $html );
		$this->assertStringContainsString( '<option value="paid_not_processed" selected="selected">', $html );

		$_GET = array( 'status' => 'dismissed' );
		$html = $this->inbox();
		$this->assertStringContainsString( 'No findings match these filters.', $html );
		$this->assertStringContainsString( '<option value="dismissed" selected="selected">', $html );

		$_GET = array( 'status' => 'all' );
		$this->assertStringContainsString( 'data-finding="1"', $this->inbox() );
	}

	public function test_a_junk_filter_value_falls_back_to_the_defaults() {
		$this->seed();
		$_GET = array( 'status' => "x'; DROP TABLE y", 'check' => 'nope', 'gateway' => '<script>', 'paged' => '-5' );
		$f = Takpm_Admin::filters();
		$this->assertSame( 'open', $f['state'] );
		$this->assertSame( '', $f['check'] );
		$this->assertSame( 'script', $f['gateway'] );
		$this->assertSame( 5, $f['page'] );
		$this->assertStringContainsString( 'No findings match', $this->inbox() );
	}

	public function test_everything_that_comes_from_an_order_is_escaped() {
		$evil = '<script>alert(1)</script>';
		$this->found( 'paid_not_processed', 5, array( 'gateway_title' => $evil, 'context' => array( 'status' => 'pending', 'txn' => $evil ) ) );
		$this->order( 5 );
		// The transaction ID goes into the sentence.
		$html = $this->inbox();
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
	}

	public function test_the_pager_appears_after_50_findings() {
		for ( $i = 1; $i <= 51; $i++ ) {
			$this->found( 'paid_not_processed', $i, array( 'amount' => $i ) );
		}
		$html = $this->inbox();
		$this->assertStringContainsString( 'Page 1 of 2', $html );
		$this->assertStringContainsString( 'paged=2', $html );
		$this->assertStringNotContainsString( 'Previous', $html );
		$_GET = array( 'paged' => '2' );
		$html = $this->inbox();
		$this->assertStringContainsString( 'Page 2 of 2', $html );
		$this->assertStringContainsString( 'data-finding="1"', $html );
		$this->assertStringNotContainsString( 'Next</a>', $html );
	}

	public function test_open_findings_get_dismiss_snooze_and_resolve_forms_with_a_nonce() {
		$this->seed();
		$html = $this->inbox();
		foreach ( array( 'dismiss', 'snooze', 'resolve' ) as $a ) {
			$this->assertStringContainsString( 'name="action" value="takpm_' . $a . '"', $html );
			$this->assertStringContainsString( 'name="_wpnonce" value="nonce-takpm_' . $a . '"', $html );
		}
		$this->assertStringContainsString( 'Snooze 7 days', $html );
		$this->assertStringContainsString( 'Mark resolved', $html );
		$this->assertStringContainsString( 'action="https://shop.test/wp-admin/admin-post.php"', $html );
		$this->assertStringNotContainsString( 'takpm_reopen', $html, 'nothing to reopen yet' );
	}

	public function test_dismissed_snoozed_and_resolved_rows_offer_the_right_buttons() {
		$this->seed();
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 11 )['id'], 'dismiss' );
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 13 )['id'], 'snooze' );
		Takpm_Store::transition( (int) $this->finding( 'cancelled_charged', 12 )['id'], 'resolve' );
		$_GET = array( 'status' => 'all' );
		$html = $this->inbox();
		$this->assertSame( 3, substr_count( $html, 'value="takpm_reopen"' ) );
		$this->assertStringContainsString( 'takpm-state-snoozed', $html );
		$this->assertStringContainsString( gmdate( 'Y-m-d H:i', self::NOW + 7 * 86400 ), $html, 'snooze end date' );
	}

	public function test_a_cleared_finding_has_no_buttons() {
		$this->seed();
		Takpm_Store::reconcile_order( 11, array() );
		$_GET = array( 'status' => 'resolved' );
		$html = $this->inbox();
		$this->assertStringContainsString( 'data-finding="1"', $html );
		$this->assertStringNotContainsString( 'takpm_reopen', $html );
		$this->assertStringNotContainsString( 'takpm_resolve', $html );
	}

	public function test_the_scan_status_box() {
		$html = $this->inbox();
		$this->assertStringContainsString( 'No scan yet', $html );
		$this->order( 1 );
		$this->scan();
		$html = $this->inbox();
		$this->assertStringContainsString( 'ago, 1 orders checked', $html );
		Takpm_Scheduler::ensure();
		$this->assertStringContainsString( gmdate( 'Y-m-d H:i', self::NOW + 60 ), $this->inbox() );
		$this->assertStringContainsString( 'value="takpm_scan_now"', $html );
	}

	public function test_a_running_scan_is_shown() {
		for ( $i = 1; $i <= 250; $i++ ) {
			$this->order( $i, array( 'status' => 'completed', 'paid_ago' => 500, 'age' => 500 ) );
		}
		Takpm_Scanner::start();
		$this->assertStringContainsString( 'A scan is running.', $this->inbox() );
	}

	public function test_the_snooze_wakes_when_the_inbox_is_opened() {
		$this->seed();
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 11 )['id'], 'snooze' );
		Takpm_Clock::$now = self::NOW + 8 * 86400;
		$this->assertStringContainsString( 'data-finding="1"', $this->inbox() );
	}

	// ---------------------------------------------------------------- actions

	public function test_dismiss_snooze_resolve_and_reopen_change_only_our_table() {
		$this->seed();
		$id  = (int) $this->finding( 'paid_not_processed', 11 )['id'];
		$ref = 'https://shop.test/wp-admin/admin.php?page=takpm-monitor&tab=inbox&gateway=stripe&paged=2&takpm_msg=old';

		$url = $this->post( 'dismiss', array( 'id' => (string) $id ), true, $ref );
		$this->assertSame( 'dismissed', $this->finding( 'paid_not_processed', 11 )['state'] );
		$this->assertStringContainsString( 'takpm_msg=dismissed', $url );
		$this->assertStringContainsString( 'gateway=stripe', $url, 'the filters are kept' );
		$this->assertStringContainsString( 'paged=2', $url );
		$this->assertStringNotContainsString( 'takpm_msg=old', $url );

		$this->post( 'reopen', array( 'id' => (string) $id ) );
		$this->assertSame( 'open', $this->finding( 'paid_not_processed', 11 )['state'] );
		$this->post( 'snooze', array( 'id' => (string) $id ) );
		$this->assertSame( 'snoozed', $this->finding( 'paid_not_processed', 11 )['state'] );
		$this->post( 'resolve', array( 'id' => (string) $id ) );
		$row = $this->finding( 'paid_not_processed', 11 );
		$this->assertSame( 'resolved', $row['state'] );
		$this->assertSame( 'user', $row['resolved_by'] );
		$this->assertSame( array(), WPStub::$writes, 'no order was touched' );
	}

	public function test_an_action_that_does_not_apply_says_so() {
		$this->seed();
		$id  = (int) $this->finding( 'paid_not_processed', 11 )['id'];
		$url = $this->post( 'reopen', array( 'id' => (string) $id ) );
		$this->assertStringContainsString( 'takpm_msg=no_change', $url );
		$url = $this->post( 'dismiss', array( 'id' => '99999' ) );
		$this->assertStringContainsString( 'takpm_msg=no_change', $url );
		$url = $this->post( 'dismiss', array() );
		$this->assertStringContainsString( 'takpm_msg=no_change', $url );
		$this->assertStringContainsString( 'Nothing to change', $this->html( function () { $_GET = array( 'takpm_msg' => 'no_change' ); Takpm_Admin::render(); } ) );
	}

	public function test_the_notice_after_an_action() {
		foreach ( array( 'dismissed' => 'Finding dismissed.', 'snoozed' => 'snoozed for 7 days', 'resolved' => 'marked as resolved', 'reopened' => 'open again', 'saved' => 'Settings saved.', 'scan_queued' => 'A scan was queued' ) as $code => $text ) {
			$_GET = array( 'takpm_msg' => $code );
			$this->assertStringContainsString( $text, $this->inbox(), $code );
		}
		$_GET = array( 'takpm_msg' => '<b>x</b>' );
		$this->assertStringNotContainsString( 'notice-success', $this->inbox(), 'an unknown code shows nothing' );
	}

	public function test_scan_now_queues_a_scan_and_goes_back() {
		$url = $this->post( 'scan_now' );
		$this->assertStringContainsString( 'takpm_msg=scan_queued', $url );
		$this->assertCount( 1, $this->scheduled( 'takpm_scan_start' ) );
	}

	// ---------------------------------------------------------------- settings

	public function test_the_settings_form() {
		$this->settings( array( 'delay_minutes' => 45, 'digest_enabled' => 1, 'digest_email' => 'owner@example.com', 'disabled_checks' => array( 'duplicate_txn' ) ) );
		$html = $this->html( function () { $_GET = array( 'tab' => 'settings' ); Takpm_Admin::render(); } );
		$this->assertStringContainsString( 'name="takpm_delay_minutes" value="45"', $html );
		$this->assertStringContainsString( 'name="takpm_digest_email" value="owner@example.com"', $html );
		$this->assertMatchesRegularExpression( '#name="takpm_digest_enabled" value="1" checked="checked"#', $html );
		$this->assertMatchesRegularExpression( '#value="paid_not_processed" checked="checked"#', $html );
		$this->assertDoesNotMatchRegularExpression( '#value="duplicate_txn" checked#', $html, 'a disabled check is not ticked' );
		$this->assertStringContainsString( 'name="_wpnonce" value="nonce-takpm_save_settings"', $html );
	}

	public function test_saving_the_settings() {
		$url = $this->post(
			'save_settings',
			array(
				'takpm_delay_minutes'  => '45',
				'takpm_warn_minutes'   => '20',
				'takpm_silence_hours'  => '12',
				'takpm_lookback_days'  => '14',
				'takpm_checks'         => array( 'paid_not_processed', 'stale_pending' ),
				'takpm_digest_enabled' => '1',
				'takpm_digest_email'   => ' owner@example.com ',
			)
		);
		$this->assertStringContainsString( 'takpm_msg=saved', $url );
		$s = Takpm_Settings::all();
		$this->assertSame( 45, $s['delay_minutes'] );
		$this->assertSame( 20, $s['warn_minutes'] );
		$this->assertSame( 12, $s['silence_hours'] );
		$this->assertSame( 14, $s['lookback_days'] );
		$this->assertSame( array( 'cancelled_charged', 'duplicate_txn', 'webhook_silence' ), $s['disabled_checks'] );
		$this->assertSame( 1, $s['digest_enabled'] );
		$this->assertSame( 'owner@example.com', $s['digest_email'] );
		$this->assertCount( 1, $this->scheduled( 'takpm_digest' ), 'the digest is scheduled when it is switched on' );
	}

	public function test_unticking_the_digest_removes_its_schedule() {
		$this->post( 'save_settings', array( 'takpm_checks' => array( 'paid_not_processed' ), 'takpm_digest_enabled' => '1', 'takpm_digest_email' => 'owner@example.com' ) );
		$this->assertCount( 1, $this->scheduled( 'takpm_digest' ) );
		$this->post( 'save_settings', array( 'takpm_checks' => array( 'paid_not_processed' ), 'takpm_digest_email' => 'owner@example.com' ) );
		$this->assertCount( 0, $this->scheduled( 'takpm_digest' ) );
		$this->assertSame( 0, Takpm_Settings::get( 'digest_enabled' ) );
	}

	public function test_the_settings_are_kept_inside_their_limits() {
		$this->post( 'save_settings', array( 'takpm_delay_minutes' => '1', 'takpm_warn_minutes' => '99999', 'takpm_silence_hours' => '500', 'takpm_lookback_days' => '0', 'takpm_digest_enabled' => '1', 'takpm_digest_email' => 'not an email' ) );
		$s = Takpm_Settings::all();
		$this->assertSame( 5, $s['delay_minutes'] );
		$this->assertSame( 240, $s['warn_minutes'] );
		$this->assertSame( 72, $s['silence_hours'] );
		$this->assertSame( 3, $s['lookback_days'], 'covers the 72 hours of the silence window' );
		$this->assertSame( 0, $s['digest_enabled'], 'no address, no digest' );
		$this->assertSame( '', $s['digest_email'] );
	}

	public function test_the_scan_window_always_covers_the_silence_window() {
		$this->settings( array( 'silence_hours' => 48, 'lookback_days' => 1 ) );
		$this->assertSame( 2, Takpm_Settings::get( 'lookback_days' ) );
	}

	public function test_unticking_every_check_is_allowed() {
		$this->post( 'save_settings', array() );
		$this->assertSame( Takpm_Checks::core_ids(), Takpm_Settings::get( 'disabled_checks' ) );
	}

	public function test_junk_in_the_stored_settings_cannot_break_a_scan() {
		WPStub::$options['takpm_settings'] = array( 'delay_minutes' => 'abc', 'disabled_checks' => 'nope', 'digest_email' => array( 'x' ), 'lookback_days' => -9 );
		$s = Takpm_Settings::all();
		$this->assertSame( 30, $s['delay_minutes'] );
		$this->assertSame( array(), $s['disabled_checks'] );
		$this->assertGreaterThanOrEqual( 1, $s['lookback_days'] );
		WPStub::$options['takpm_settings'] = 'garbage';
		$this->assertSame( 30, Takpm_Settings::get( 'delay_minutes' ) );
	}

	// ---------------------------------------------------------------- language and direction

	public function test_the_screens_use_the_translations_and_keep_the_data_as_it_is() {
		WPStub::$translations = array(
			'Payment Monitor'      => 'مراقب المدفوعات',
			'Money at risk'        => 'المبلغ المعرّض للخطر',
			'Mark resolved'        => 'تم الحل',
			'Open findings'        => 'الحالات المفتوحة',
			'Cancelled but charged' => 'ملغى لكن تم الخصم',
		);
		$this->seed();
		$html = $this->inbox();
		$this->assertStringContainsString( 'مراقب المدفوعات', $html );
		$this->assertStringContainsString( 'المبلغ المعرّض للخطر', $html );
		$this->assertStringContainsString( 'تم الحل', $html );
		$this->assertStringContainsString( 'ملغى لكن تم الخصم', $html );
		$this->assertStringContainsString( 'tr_9', $html, 'the transaction ID stays as it is' );
	}

	public function test_french_sentences_with_placeholders() {
		WPStub::$translations = array( 'Gateway transaction %1$s exists, but the order is still "%2$s".' => 'La transaction %1$s existe, mais la commande est toujours « %2$s ».' );
		$row = array( 'reason' => 'paid_not_processed', 'context' => array( 'status' => 'on-hold', 'txn' => 'pi_1' ) );
		$this->assertSame( 'La transaction pi_1 existe, mais la commande est toujours « On hold ».', Takpm_Messages::reason( $row ) );
	}

	public function test_the_style_is_right_to_left_safe() {
		$css = file_get_contents( dirname( __DIR__ ) . '/takeed-payment-monitor/assets/css/admin.css' );
		$this->assertDoesNotMatchRegularExpression( '/\b(margin|padding)-(left|right)\b/', $css );
		$this->assertDoesNotMatchRegularExpression( '/\b(float|text-align)\s*:\s*(left|right)\b/', preg_replace( '/input\[type="email"\]\s*\{[^}]*\}/', '', $css ) );
		$this->assertStringContainsString( 'inline-start', $css );
		$this->assertStringContainsString( 'text-align: start', $css );
	}

	// ---------------------------------------------------------------- 1.1.0: menu count, order screen box

	public function test_the_menu_shows_the_number_of_open_findings() {
		$this->seed();
		Takpm_Admin::menu();
		$menu = $this->fired( 'add_submenu_page' )[0][1][2];
		$this->assertStringStartsWith( 'Payment Monitor', $menu );
		$this->assertStringContainsString( 'awaiting-mod count-3', $menu );
		$this->assertStringContainsString( '>3</span>', $menu );
	}

	public function test_the_menu_count_ignores_snoozed_dismissed_and_resolved_findings() {
		$this->seed();
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 11 )['id'], 'dismiss' );
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 13 )['id'], 'snooze' );
		$this->assertSame( 1, Takpm_Store::open_count() );
		Takpm_Store::transition( (int) $this->finding( 'cancelled_charged', 12 )['id'], 'resolve' );
		$this->assertSame( 0, Takpm_Store::open_count() );
		$this->assertSame( '', Takpm_Admin::bubble(), 'no bubble at zero' );
	}

	public function test_the_menu_count_can_be_hidden_and_needs_the_capability() {
		$this->seed();
		WPStub::$filters['takpm_menu_count'][] = function () { return false; };
		$this->assertSame( '', Takpm_Admin::bubble() );
		WPStub::$filters = array();
		WPStub::$caps    = array();
		$this->assertSame( '', Takpm_Admin::bubble() );
	}

	public function test_the_order_box_is_added_on_both_order_screens_only() {
		Takpm_Admin::order_box( 'shop_order' );
		Takpm_Admin::order_box( 'woocommerce_page_wc-orders' );
		Takpm_Admin::order_box( 'post' );
		Takpm_Admin::order_box( 'product' );
		$boxes = $this->fired( 'add_meta_box' );
		$this->assertCount( 2, $boxes );
		$this->assertSame( 'takpm-order', $boxes[0][1][0] );
		$this->assertSame( 'shop_order', $boxes[0][1][3] );
		$this->assertSame( 'woocommerce_page_wc-orders', $boxes[1][1][3] );
		$this->assertSame( 'side', $boxes[0][1][4] );
	}

	public function test_the_order_box_needs_the_capability() {
		WPStub::$caps = array();
		Takpm_Admin::order_box( 'shop_order' );
		$this->assertCount( 0, $this->fired( 'add_meta_box' ) );
		$this->seed();
		$this->assertSame( '', $this->html( function () { Takpm_Admin::render_order_box( WPStub::$orders[12] ); } ) );
	}

	public function test_the_order_box_lists_the_findings_of_that_order_only() {
		$this->seed();
		$html = $this->html( function () { Takpm_Admin::render_order_box( WPStub::$orders[12] ); } );
		$this->assertStringContainsString( 'Cancelled but charged', $html );
		$this->assertStringContainsString( '900.00 USD', $html );
		$this->assertStringContainsString( 'page=takpm-monitor', $html );
		$this->assertStringNotContainsString( '150.00', $html, 'another order is not listed' );
		$this->assertStringNotContainsString( '<form', $html, 'the box has no buttons' );
		$this->assertSame( array(), WPStub::$writes, 'the order is never written' );
	}

	public function test_the_order_box_reads_a_classic_post_and_hides_closed_findings() {
		$this->seed();
		$post     = new stdClass();
		$post->ID = 13;
		$this->assertStringContainsString( '150.00', $this->html( function () use ( $post ) { Takpm_Admin::render_order_box( $post ); } ) );
		Takpm_Store::transition( (int) $this->finding( 'paid_not_processed', 13 )['id'], 'dismiss' );
		$html = $this->html( function () use ( $post ) { Takpm_Admin::render_order_box( $post ); } );
		$this->assertStringContainsString( 'No open finding', $html );
		$this->assertStringNotContainsString( '150.00', $html );
		$this->assertSame( array(), Takpm_Store::for_order( 0 ) );
	}
}
