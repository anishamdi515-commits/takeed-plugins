<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Meta_Log;
use CodConfirm\WP\Meta_Payload as P;
use CodConfirm\WP\Meta_Signal;
use WPStub;

require_once __DIR__ . '/MetaTestCase.php';

/**
 * The stage logic: order of events (placed, confirm, deliver, cancel, refuse), double replies, status flip-flops,
 * the 7-day limit, retries. HTTP is mocked; Action Scheduler jobs are run by hand with WPStub::run_as().
 */
final class MetaSignalTest extends MetaTestCase {

	private function send_all() {
		WPStub::run_as();
	}

	private function status( $order_id, $event ) {
		$row = $this->row( $order_id, $event );
		return $row ? $row['status'] : null;
	}

	/* ---- off / not ready ---- */

	public function test_nothing_happens_while_the_module_is_off_or_incomplete() {
		foreach ( array( 'enabled', 'pixel_id', 'access_token' ) as $missing ) {
			$this->setUp();
			$this->set_meta( $missing, '' );
			$o = $this->placed_order();
			$this->buyer_replies( '1' );
			$o->update_status( 'completed' );
			$this->assertSame( array(), $this->rows(), "without $missing" );
			$this->assertSame( array(), WPStub::$as );
			$this->assertSame( '', $o->get_meta( '_codcw_meta_consent' ), 'not even the cookies are kept' );
			$this->assertSame( array(), $this->capi_calls() );
			$this->assertSame( array(), WPStub::$tables );
		}
	}

	public function test_only_cash_on_delivery_orders_are_looked_at() {
		$o = $this->order( 8, array( 'payment_method' => 'bacs' ) );
		$this->place( $o );
		$o->update_status( 'completed' );
		$this->assertSame( array(), $this->rows() );
	}

	/* ---- Lead ---- */

	public function test_placing_an_order_queues_one_lead_and_no_purchase() {
		$o = $this->placed_order();
		$this->assertSame( array( 'Lead' ), array_column( $this->rows(), 'event_name' ) );
		$this->assertSame( 'queued', $this->status( 7, 'Lead' ) );
		$this->assertCount( 1, WPStub::$as );
		$this->assertSame( 'codcw_meta_send', WPStub::$as[0][1] );
		$this->assertSame( 'codcw-meta', WPStub::$as[0][3] );
		$this->assertSame( array(), $this->capi_calls(), 'nothing is sent while the checkout request runs' );
		$this->assertNotSame( '', (string) $o->get_meta( '_codcw_meta_lead' ) );
	}

	public function test_the_buyer_signals_are_kept_on_the_order() {
		$o = $this->order( 7, array( 'ip' => '203.0.113.9', 'ua' => 'Mozilla/5.0 (Test)' ) );
		$this->place( $o );
		$this->assertSame( '1', $o->get_meta( '_codcw_meta_consent' ) );
		$this->assertSame( 'fb.1.1700000000000.1098115397', $o->get_meta( '_codcw_meta_fbp' ) );
		$this->assertSame( 'fb.1.1700000000001.AbCdEfGhIjKlMn', $o->get_meta( '_codcw_meta_fbc' ) );
		$this->assertSame( '203.0.113.9', $o->get_meta( '_codcw_meta_ip' ) );
		$this->assertSame( 'Mozilla/5.0 (Test)', $o->get_meta( '_codcw_meta_ua' ) );
		$this->assertSame( 'f47ac10b-58cc-4372-a567-0e02b2c3d479', $o->get_meta( '_codcw_meta_eid' ) );
		$this->assertGreaterThan( 0, $o->meta_saved, 'saved with the meta API only (HPOS safe)' );
	}

	public function test_cookies_with_a_wrong_shape_are_dropped() {
		$o = $this->order();
		$this->place( $o, array( '_fbp' => '<script>', '_fbc' => 'fb.x', 'codcw_eid' => 'a b' ) );
		foreach ( array( 'fbp', 'fbc', 'eid' ) as $k ) {
			$this->assertSame( '', $o->get_meta( '_codcw_meta_' . $k ), $k );
		}
	}

	public function test_ip_falls_back_to_the_request_when_the_order_has_none() {
		$o = $this->order();
		$this->place( $o );
		$this->assertSame( '', $o->get_meta( '_codcw_meta_ip' ), 'no valid IP: nothing stored' );
	}

	public function test_the_lead_is_sent_with_the_browser_event_id_and_hashed_data() {
		$o = $this->order( 7, array( 'ip' => '203.0.113.9', 'ua' => 'Mozilla/5.0 (Test)' ) );
		$this->place( $o );
		$this->queue_http( $this->ok_response() );
		$this->send_all();
		$this->assertSame( 'sent', $this->status( 7, 'Lead' ) );
		$e = $this->capi_event();
		$this->assertSame( 'Lead', $e['event_name'] );
		$this->assertSame( 'f47ac10b-58cc-4372-a567-0e02b2c3d479', $e['event_id'], 'same ID as the browser Lead: Meta deduplicates' );
		$this->assertSame( 'website', $e['action_source'] );
		$this->assertSame( 'https://shop.test/checkout/', $e['event_source_url'] );
		$this->assertArrayNotHasKey( 'custom_data', $e, 'no Purchase value on a Lead' );
		$this->assertSame(
			array(
				'em'                => array( P::hash( 'amira.benali@example.com' ) ),
				'ph'                => array( P::hash( '21620123456' ) ),
				'fn'                => array( P::hash( 'amira' ) ),
				'ln'                => array( P::hash( 'ben ali' ) ),
				'ct'                => array( P::hash( 'tunis' ) ),
				'country'           => array( P::hash( 'tn' ) ),
				'client_ip_address' => '203.0.113.9',
				'client_user_agent' => 'Mozilla/5.0 (Test)',
				'fbc'               => 'fb.1.1700000000001.AbCdEfGhIjKlMn',
				'fbp'               => 'fb.1.1700000000000.1098115397',
			),
			$e['user_data']
		);
		$this->assertEqualsWithDelta( time(), $e['event_time'], 5 );
	}

	public function test_no_raw_personal_data_in_the_request() {
		$o = $this->order( 7, array( 'ip' => '203.0.113.9', 'ua' => 'Mozilla/5.0 (Test)', 'phone' => '+216 20 123 456' ) );
		$this->place( $o );
		$this->queue_http( $this->ok_response() );
		$this->send_all();
		$body = json_encode( WPStub::$http[0]['args']['body']['data'] );
		foreach ( array( 'Amira', 'amira', 'Ben Ali', 'ben ali', 'amira.benali', 'example.com', 'Tunis', '20 123 456', '21620123456', '216', 'Rue de Marseille', '1000' ) as $raw ) {
			$this->assertStringNotContainsString( $raw, $body, "raw value $raw leaked" );
		}
		$this->assertSame( array( 'data', 'access_token' ), array_keys( WPStub::$http[0]['args']['body'] ) );
	}

	public function test_lead_event_id_is_ours_when_there_is_no_browser_id_and_can_be_filtered() {
		$o = $this->order();
		$this->place( $o, array( 'codcw_eid' => '' ) );
		$this->assertSame( 'codcw-' . substr( sha1( 'https://shop.test' ), 0, 8 ) . '-lead-7', $this->row( 7, 'Lead' )['event_id'] );
		$o2 = $this->order( 8 );
		add_filter( 'codcw_meta_lead_event_id', function ( $id, $order ) { return 'from-pixel-plugin-' . $order->get_id(); }, 10, 2 );
		$this->place( $o2 );
		$this->assertSame( 'from-pixel-plugin-8', $this->row( 8, 'Lead' )['event_id'] );
	}

	/* ---- consent ---- */

	public function test_consent_refused_sends_no_server_event_and_keeps_nothing() {
		add_filter( 'codcw_meta_consent', function () { return false; } );
		$o = $this->order();
		$this->place( $o );
		$this->assertSame( '0', $o->get_meta( '_codcw_meta_consent' ) );
		foreach ( array( 'fbp', 'fbc', 'ip', 'ua', 'eid' ) as $k ) {
			$this->assertSame( '', $o->get_meta( '_codcw_meta_' . $k ), $k );
		}
		$this->assertSame( 'skipped', $this->status( 7, 'Lead' ) );
		$this->assertStringContainsString( 'Consent was not given', $this->row( 7, 'Lead' )['summary'] );
		$this->assertSame( array(), WPStub::$as );
		$this->send_all();
		$o->update_status( 'completed' );
		$this->assertSame( 'skipped', $this->status( 7, 'Purchase' ), 'the Purchase is refused too' );
		$this->assertSame( array(), WPStub::$as );
		$this->assertSame( array(), $this->capi_calls() );
	}

	public function test_consent_granted_by_the_filter_or_with_no_signal() {
		$o = $this->order();
		$this->place( $o );
		$this->assertSame( '1', $o->get_meta( '_codcw_meta_consent' ), 'no consent plugin: the owner confirmed in the settings that the site collects consent' );
		add_filter( 'codcw_meta_consent', function ( $granted, $order ) { return $order->get_id() === 8; }, 10, 2 );
		$o8 = $this->order( 8 );
		$this->place( $o8 );
		$this->assertSame( '1', $o8->get_meta( '_codcw_meta_consent' ) );
		$o9 = $this->order( 9 );
		$this->place( $o9 );
		$this->assertSame( '0', $o9->get_meta( '_codcw_meta_consent' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wp_consent_api_is_asked_for_marketing() {
		$this->no_consent_signal(); // only the WP Consent API below.
		$GLOBALS['codcw_test_consent'] = false;
		eval( 'function wp_has_consent( $category ) { $GLOBALS["codcw_asked"] = $category; return $GLOBALS["codcw_test_consent"]; }' ); // phpcs:ignore Squiz.PHP.Eval -- test stand-in for the WP Consent API.
		$this->assertFalse( $this->signal->consent_granted() );
		$this->assertSame( 'marketing', $GLOBALS['codcw_asked'] );
		$GLOBALS['codcw_test_consent'] = true;
		$this->assertTrue( $this->signal->consent_granted() );
		$GLOBALS['codcw_test_consent'] = true;
		add_filter( 'codcw_meta_consent', function () { return false; } );
		$this->assertFalse( $this->signal->consent_granted(), 'the filter has the last word' );
	}

	public function test_an_order_placed_while_the_module_was_off_never_sends_a_purchase() {
		$o = $this->sent_order(); // never went through checkout under Meta Signal: no consent record.
		$this->buyer_replies( '1' );
		$this->assertSame( 'skipped', $this->status( 7, 'Purchase' ) );
		$this->assertStringContainsString( 'placed while Meta Signal was off', $this->row( 7, 'Purchase' )['summary'] );
		$o->update_status( 'completed' );
		$this->assertSame( array(), WPStub::$as );
		$this->assertSame( array(), $this->capi_calls() );
	}

	/* ---- Purchase: stage "confirmed" (default) ---- */

	public function test_confirming_on_whatsapp_sends_one_purchase_with_the_real_value() {
		$this->placed_order();
		$this->queue_http( $this->ok_response( 'LEAD1' ), $this->ok_response( 'BUY1' ) );
		$this->send_all();
		$this->assertSame( 1, count( $this->capi_calls() ), 'the Lead only: no Purchase at placement' );
		$this->buyer_replies( '1' );
		$this->assertSame( 'queued', $this->status( 7, 'Purchase' ) );
		$this->send_all();
		$this->assertSame( 'sent', $this->status( 7, 'Purchase' ) );
		$e = $this->capi_event( 1 );
		$this->assertSame( 'Purchase', $e['event_name'] );
		$this->assertSame( array( 'value' => 59.9, 'currency' => 'TND' ), $e['custom_data'] );
		$this->assertSame( 'codcw-' . substr( sha1( 'https://shop.test' ), 0, 8 ) . '-purchase-7', $e['event_id'] );
		$this->assertNotSame( $this->capi_event( 0 )['event_id'], $e['event_id'] );
		$this->assertContains( 'Meta Signal: Purchase sent to Meta.', WPStub::$orders[7]->notes );
		$this->assertStringContainsString( 'fbtrace_id=BUY1', $this->row( 7, 'Purchase' )['summary'] );
	}

	public function test_the_buyer_replying_twice_sends_one_purchase() {
		$this->placed_order();
		$this->queue_http( $this->ok_response(), $this->ok_response() );
		$this->buyer_replies( '1' );
		$this->buyer_replies( '1' );
		$this->buyer_replies( '١' );
		$this->send_all();
		$this->assertSame( 2, count( $this->capi_calls() ), 'one Lead + one Purchase' );
		$this->assertSame( array( 'Lead', 'Purchase' ), array( $this->capi_event( 0 )['event_name'], $this->capi_event( 1 )['event_name'] ) );
		$this->assertCount( 2, $this->rows() );
	}

	public function test_a_second_confirm_signal_cannot_queue_again_even_by_hand() {
		$o = $this->placed_order();
		$this->assertSame( 'queued', $this->signal->queue( $o, 'Purchase', 'confirmed' ) );
		$this->assertSame( 'duplicate', $this->signal->queue( $o, 'Purchase', 'confirmed' ) );
		// The meta marker is gone (e.g. copied order) but the table still says "claimed".
		$o->delete_meta_data( '_codcw_meta_purchase' );
		$this->assertSame( 'duplicate', $this->signal->queue( $o, 'Purchase', 'delivered' ) );
	}

	public function test_slot_answers_and_late_messages_do_not_send_anything_more() {
		$this->placed_order();
		$this->queue_http( $this->ok_response(), $this->ok_response() );
		$this->buyer_replies( '1' );
		$this->buyer_replies( 'A' );
		$this->buyer_replies( 'hello?' );
		$this->send_all();
		$this->assertSame( 2, count( $this->capi_calls() ) );
	}

	public function test_a_delivered_order_also_sends_when_the_buyer_never_answered() {
		$o = $this->placed_order();
		$this->queue_http( $this->ok_response(), $this->ok_response() );
		$o->update_status( 'completed' );
		$this->send_all();
		$this->assertSame( 'sent', $this->status( 7, 'Purchase' ) );
		$this->assertSame( 'delivered', $this->row( 7, 'Purchase' )['stage'] );
	}

	/* ---- Purchase: stage "delivered" ---- */

	public function test_stage_delivered_waits_for_the_delivered_status() {
		$this->set_meta( 'stage', 'delivered' );
		$o = $this->placed_order();
		$this->queue_http( $this->ok_response(), $this->ok_response() );
		$this->buyer_replies( '1' );
		$this->assertNull( $this->row( 7, 'Purchase' ), 'confirmation alone sends nothing at this stage' );
		$o->update_status( 'on-hold' );
		$o->update_status( 'processing' );
		$this->assertNull( $this->row( 7, 'Purchase' ) );
		$o->update_status( 'completed' );
		$this->assertSame( 'queued', $this->status( 7, 'Purchase' ) );
		$this->send_all();
		$this->assertSame( 'Purchase', $this->capi_event( 1 )['event_name'] );
	}

	public function test_the_owner_chooses_the_delivered_status() {
		$this->set_meta( 'stage', 'delivered' );
		$this->set_meta( 'delivered_status', 'shipped' );
		$o = $this->placed_order();
		$o->update_status( 'completed' );
		$this->assertNull( $this->row( 7, 'Purchase' ), 'completed is not the chosen status' );
		$o->update_status( 'shipped' );
		$this->assertSame( 'queued', $this->status( 7, 'Purchase' ) );
	}

	public function test_status_flip_flop_sends_one_purchase() {
		$this->set_meta( 'stage', 'delivered' );
		$o = $this->placed_order();
		$this->queue_http( $this->ok_response(), $this->ok_response(), $this->ok_response() );
		$o->update_status( 'completed' );
		$this->send_all();
		$o->update_status( 'processing' );
		$o->update_status( 'completed' );
		$o->update_status( 'on-hold' );
		$o->update_status( 'completed' );
		$this->send_all();
		$this->assertSame( 2, count( $this->capi_calls() ), 'Lead + one Purchase' );
		$this->assertCount( 2, $this->rows() );
	}

	/* ---- never a Purchase for a refused / cancelled order ---- */

	/** @return array<string, array{string}> */
	public function dead_statuses() {
		return array( 'cancelled' => array( 'cancelled' ), 'failed' => array( 'failed' ), 'refunded' => array( 'refunded' ) );
	}

	/** @dataProvider dead_statuses */
	public function test_order_that_dies_before_a_purchase_never_sends_one_even_if_it_comes_back( $dead ) {
		$o = $this->placed_order();
		$this->queue_http( $this->ok_response() );
		$this->send_all(); // Lead
		$o->update_status( $dead );
		$this->assertSame( 'skipped', $this->status( 7, 'Purchase' ) );
		$this->assertStringContainsString( $dead, $this->row( 7, 'Purchase' )['summary'] );
		$o->status = 'processing';            // an admin brings it back…
		$o->update_status( 'on-hold' );
		$this->buyer_replies( '1', 7 );        // …the buyer confirms…
		$o->update_status( 'completed' );     // …and it is delivered.
		$this->send_all();
		$this->assertSame( 1, count( $this->capi_calls() ), 'only the Lead, ever' );
		$this->assertSame( 'skipped', $this->status( 7, 'Purchase' ) );
	}

	public function test_the_buyer_refusing_on_whatsapp_means_no_purchase() {
		$o = $this->placed_order();
		$this->queue_http( $this->ok_response() );
		$this->buyer_replies( '2' );
		$this->assertSame( 'cancelled', $o->get_status() );
		$this->assertSame( 'skipped', $this->status( 7, 'Purchase' ) );
		$this->buyer_replies( '1' );
		$o->update_status( 'completed' );
		$this->send_all();
		$this->assertSame( 1, count( $this->capi_calls() ), 'the Lead only' );
	}

	public function test_a_purchase_queued_but_not_sent_is_dropped_when_the_order_is_cancelled() {
		$o = $this->placed_order();
		$this->buyer_replies( '1' );
		$this->assertSame( 'queued', $this->status( 7, 'Purchase' ) );
		$o->update_status( 'cancelled' );
		$this->assertSame( 'skipped', $this->status( 7, 'Purchase' ) );
		$this->queue_http( $this->ok_response() );
		$this->send_all();
		$events = array_map(
			function ( $n ) {
				return $this->capi_event( $n )['event_name'];
			},
			array_keys( $this->capi_calls() )
		);
		$this->assertNotContains( 'Purchase', $events );
	}

	public function test_a_purchase_that_the_queue_runs_late_checks_the_order_again() {
		$o = $this->placed_order();
		$this->buyer_replies( '1' );
		$id = (int) $this->row( 7, 'Purchase' )['id'];
		$o->status = 'cancelled'; // changed behind the plugin's back (no hook).
		$this->assertSame( 'skipped', $this->signal->process( $id ) );
		$this->assertSame( array(), array_filter( $this->capi_calls(), function ( $h ) { return false !== strpos( $h['args']['body']['data'] ?? '', 'Purchase' ); } ) );
	}

	public function test_once_sent_a_later_cancel_sends_nothing_and_leaves_a_note() {
		$o = $this->placed_order();
		$this->queue_http( $this->ok_response(), $this->ok_response() );
		$this->buyer_replies( '1' );
		$this->send_all();
		$this->assertSame( 'sent', $this->status( 7, 'Purchase' ) );
		$o->update_status( 'refunded' );
		$o->update_status( 'cancelled' );
		$this->send_all();
		$this->assertSame( 2, count( $this->capi_calls() ), 'Lead + Purchase: no correction event is invented' );
		$this->assertSame( 'sent', $this->status( 7, 'Purchase' ) );
		$this->assertStringContainsString( 'no refund or cancel event', implode( ' ', $o->notes ) );
	}

	public function test_changing_their_mind_after_the_purchase_was_sent_changes_nothing_at_meta() {
		$o = $this->placed_order();
		$this->queue_http( $this->ok_response(), $this->ok_response() );
		$this->buyer_replies( '1' );
		$this->send_all();
		$this->buyer_replies( '2' );
		$this->send_all();
		$this->assertSame( 'cancelled', $o->get_status() );
		$this->assertSame( 2, count( $this->capi_calls() ) );
	}

	/* ---- data quality ---- */

	public function test_orders_without_an_email_are_sent_without_em() {
		$o = $this->order( 7, array( 'email' => '' ) );
		$this->place( $o );
		$this->queue_http( $this->ok_response() );
		$this->send_all();
		$ud = $this->capi_event()['user_data'];
		$this->assertArrayNotHasKey( 'em', $ud );
		$this->assertArrayHasKey( 'ph', $ud );
	}

	public function test_an_order_with_nothing_to_match_is_skipped_not_sent() {
		$o = $this->order( 7, array( 'email' => '', 'phone' => '', 'first_name' => '', 'last_name' => '', 'city' => '', 'country' => '' ) );
		$this->place( $o, array( '_fbp' => '', '_fbc' => '', 'codcw_eid' => '' ) );
		$this->send_all();
		$this->assertSame( 'skipped', $this->status( 7, 'Lead' ) );
		$this->assertStringContainsString( 'nothing is sent', $this->row( 7, 'Lead' )['summary'] );
		$this->assertSame( array(), $this->capi_calls() );
	}

	public function test_the_phone_is_normalised_with_the_billing_country_before_hashing() {
		$o = $this->order( 7, array( 'phone' => '0612 34 56 78', 'country' => 'MA' ) );
		$this->place( $o );
		$this->queue_http( $this->ok_response() );
		$this->send_all();
		$this->assertSame( array( P::hash( '212612345678' ) ), $this->capi_event()['user_data']['ph'] );
	}

	/** @return array<string, array> */
	public function unsendable_purchases() {
		return array(
			'zero total'    => array( array( 'total' => '0' ) ),
			'no currency'   => array( array( 'currency' => '' ) ),
			'bad currency'  => array( array( 'currency' => 'dinar' ) ),
		);
	}

	/** @dataProvider unsendable_purchases */
	public function test_a_purchase_needs_a_positive_value_and_a_currency( array $data ) {
		$o = $this->placed_order( 7, $data );
		$this->queue_http( $this->ok_response() );
		$this->send_all();
		$this->buyer_replies( '1' );
		$this->send_all();
		$this->assertSame( 'skipped', $this->status( 7, 'Purchase' ) );
		$this->assertStringContainsString( 'positive total', $this->row( 7, 'Purchase' )['summary'] );
	}

	public function test_the_order_value_and_currency_follow_the_order() {
		$this->placed_order( 7, array( 'total' => '1234.500', 'currency' => 'kwd' ) );
		$this->queue_http( $this->ok_response(), $this->ok_response() );
		$this->send_all();
		$this->buyer_replies( '1' );
		$this->send_all();
		$this->assertSame( array( 'value' => 1234.5, 'currency' => 'KWD' ), $this->capi_event( 1 )['custom_data'] );
	}

	/* ---- the 7-day limit ---- */

	public function test_an_event_older_than_seven_days_is_marked_too_old_and_not_sent() {
		$this->placed_order();
		$id = (int) $this->row( 7, 'Lead' )['id'];
		$this->assertSame( 'too_old', $this->signal->process( $id, time() + 8 * DAY_IN_SECONDS ) );
		$this->assertSame( array(), $this->capi_calls() );
		$this->assertStringContainsString( 'Older than 7 days', $this->row( 7, 'Lead' )['summary'] );
	}

	public function test_the_limit_is_an_hour_before_the_seventh_day() {
		$this->placed_order();
		$id    = (int) $this->row( 7, 'Lead' )['id'];
		$start = (int) $this->row( 7, 'Lead' )['event_time'];
		$this->queue_http( $this->ok_response() );
		$this->assertSame( 'sent', $this->signal->process( $id, $start + Meta_Signal::MAX_AGE ) );
		$this->placed_order( 8 );
		$id8 = (int) $this->row( 8, 'Lead' )['id'];
		$this->assertSame( 'too_old', $this->signal->process( $id8, (int) $this->row( 8, 'Lead' )['event_time'] + Meta_Signal::MAX_AGE + 1 ) );
		$this->assertSame( 7 * DAY_IN_SECONDS - HOUR_IN_SECONDS, Meta_Signal::MAX_AGE );
	}

	/* ---- retries and backoff (mocked HTTP) ---- */

	public function test_retry_with_backoff_then_success() {
		$this->placed_order();
		$id  = (int) $this->row( 7, 'Lead' )['id'];
		$t0  = time();
		WPStub::$as = array();
		$this->queue_http( $this->error_response( 500 ), $this->error_response( 429 ), new \WP_Error( 'http_request_failed', 'timed out' ), $this->ok_response() );

		$this->assertSame( 'retry', $this->signal->process( $id, $t0 ) );
		$this->assertSame( $t0 + 60, WPStub::$as[0][0] );
		$this->assertSame( 'retry', $this->signal->process( $id, $t0 + 60 ) );
		$this->assertSame( $t0 + 60 + 300, WPStub::$as[1][0] );
		$this->assertSame( 'retry', $this->signal->process( $id, $t0 + 360 ) );
		$this->assertSame( $t0 + 360 + 1800, WPStub::$as[2][0] );
		$this->assertStringContainsString( 'Network error', $this->row( 7, 'Lead' )['summary'] );
		$this->assertSame( 'sent', $this->signal->process( $id, $t0 + 2160 ) );
		$row = $this->row( 7, 'Lead' );
		$this->assertSame( '4', (string) $row['attempts'] );
		$this->assertSame( 4, count( $this->capi_calls() ) );
		$this->assertSame( $this->capi_event( 0 )['event_id'], $this->capi_event( 3 )['event_id'] );
		$this->assertCount( 3, WPStub::$as, 'no job left over after success' );
	}

	public function test_giving_up_after_the_last_backoff_leaves_a_visible_reason() {
		$o = $this->placed_order();
		$this->buyer_replies( '1' );
		$id = (int) $this->row( 7, 'Purchase' )['id'];
		$t  = time();
		for ( $i = 0; $i < 7; $i++ ) {
			$this->queue_http( $this->error_response( 503, 0, 'Service unavailable' ) );
			$this->assertSame( 'retry', $this->signal->process( $id, $t ), 'attempt ' . ( $i + 1 ) );
			$t += Meta_Signal::BACKOFF[ $i ];
		}
		$this->queue_http( $this->error_response( 503, 0, 'Service unavailable' ) );
		$this->assertSame( 'failed', $this->signal->process( $id, $t ) );
		$row = $this->row( 7, 'Purchase' );
		$this->assertStringContainsString( 'Gave up after 8 attempts', $row['summary'] );
		$this->assertStringContainsString( 'Service unavailable', $row['summary'] );
		$this->assertContains( 'Meta Signal: gave up sending the Purchase to Meta (see WooCommerce → Meta Signal).', $o->notes );
		$this->assertSame( 'failed', $this->signal->process( $id, $t + 1 ), 'a finished row is never sent again' );
	}

	public function test_a_retry_that_would_pass_the_seven_days_ends_as_too_old() {
		$this->placed_order();
		$id    = (int) $this->row( 7, 'Lead' )['id'];
		$start = (int) $this->row( 7, 'Lead' )['event_time'];
		$this->queue_http( $this->error_response( 500 ) );
		$this->assertSame( 'too_old', $this->signal->process( $id, $start + Meta_Signal::MAX_AGE - 30 ) );
		$this->assertStringContainsString( 'next try would be older than 7 days', $this->row( 7, 'Lead' )['summary'] );
	}

	public function test_a_refusal_is_not_retried() {
		$o = $this->placed_order();
		$this->buyer_replies( '1' );
		$id = (int) $this->row( 7, 'Purchase' )['id'];
		WPStub::$as = array();
		$this->queue_http( $this->error_response( 400, 100, 'Invalid parameter' ) );
		$this->assertSame( 'failed', $this->signal->process( $id ) );
		$this->assertSame( array(), WPStub::$as );
		$this->assertStringContainsString( 'Refused, not retried. HTTP 400 code 100: Invalid parameter', $this->row( 7, 'Purchase' )['summary'] );
		$this->assertContains( 'Meta Signal: Meta refused the Purchase (see WooCommerce → Meta Signal).', $o->notes );
	}

	public function test_an_invalid_token_fails_the_event_and_turns_the_token_status_red() {
		$this->placed_order();
		$id = (int) $this->row( 7, 'Lead' )['id'];
		$this->queue_http( $this->error_response( 400, 190, 'Error validating access token' ) );
		$this->assertSame( 'failed', $this->signal->process( $id ) );
		$this->assertFalse( WPStub::$options['codcw_meta_check']['ok'] );
		$this->assertStringContainsString( 'code 190', WPStub::$options['codcw_meta_check']['message'] );
	}

	public function test_running_a_job_twice_sends_once() {
		$this->placed_order();
		$id = (int) $this->row( 7, 'Lead' )['id'];
		$this->queue_http( $this->ok_response(), $this->ok_response() );
		$this->assertSame( 'sent', $this->signal->process( $id ) );
		$this->assertSame( 'sent', $this->signal->process( $id ) );
		$this->assertSame( 1, count( $this->capi_calls() ) );
		$this->assertSame( '', $this->signal->process( 9999 ) );
	}

	public function test_switching_the_module_off_after_queueing_sends_nothing() {
		$this->placed_order();
		$this->set_meta( 'enabled', '' );
		$this->send_all();
		$this->assertSame( 'skipped', $this->status( 7, 'Lead' ) );
		$this->assertSame( array(), $this->capi_calls() );
	}

	public function test_an_order_deleted_after_queueing_is_skipped() {
		$this->placed_order();
		unset( WPStub::$orders[7] );
		$this->send_all();
		$this->assertSame( 'skipped', $this->status( 7, 'Lead' ) );
		$this->assertSame( array(), $this->capi_calls() );
	}

	/* ---- privacy, event id script ---- */

	public function test_personal_data_kept_on_the_order_is_erased_with_the_orders_personal_data() {
		$o = $this->order( 7, array( 'ip' => '203.0.113.9', 'ua' => 'UA' ) );
		$this->place( $o );
		do_action( 'woocommerce_privacy_remove_order_personal_data', $o );
		foreach ( Meta_Signal::PERSONAL_META as $key ) {
			$this->assertSame( '', $o->get_meta( $key ), $key );
		}
		$this->assertSame( '1', $o->get_meta( '_codcw_meta_consent' ) );
		$this->signal->erase_personal_data( 'not an order' ); // must not fail.
	}

	public function test_the_event_id_script_runs_on_checkout_only_and_makes_no_request() {
		$this->signal->enqueue_event_id();
		$this->assertSame( array(), WPStub::$scripts, 'not on a normal page' );
		WPStub::$checkout = true;
		$this->signal->enqueue_event_id();
		$js = WPStub::$scripts['codcw-meta-event-id'];
		$this->assertStringContainsString( 'codcw_eid', $js );
		$this->assertStringContainsString( 'window.codcwMetaEventId=id', $js );
		$this->assertStringContainsString( 'wp_has_consent("marketing")', $js );
		$this->assertStringContainsString( '})(false);', $js );
		$this->assertDoesNotMatchRegularExpression( '/fetch\(|XMLHttpRequest|sendBeacon|<script|https?:\/\//', $js );
		WPStub::$received = true;
		$this->signal->enqueue_event_id();
		$this->assertStringContainsString( '})(true);', WPStub::$scripts['codcw-meta-event-id'], 'thank-you page: expose the ID, then drop the cookie' );
	}

	public function test_the_event_id_script_does_nothing_while_the_module_is_off() {
		$this->set_meta( 'enabled', '' );
		WPStub::$checkout = true;
		$this->signal->enqueue_event_id();
		$this->assertSame( array(), WPStub::$scripts );
	}

	public function test_hooks_are_registered() {
		foreach ( array( 'woocommerce_checkout_order_processed', 'woocommerce_store_api_checkout_order_processed', 'codcw_order_confirmed', 'woocommerce_order_status_changed', 'codcw_meta_send', 'wp_enqueue_scripts', 'woocommerce_privacy_remove_order_personal_data' ) as $hook ) {
			$this->assertArrayHasKey( $hook, WPStub::$actions, $hook );
		}
	}

	public function test_block_checkout_hook_places_the_order_too() {
		$o = $this->order();
		do_action( 'woocommerce_store_api_checkout_order_processed', $o );
		$this->assertSame( 'queued', $this->status( 7, 'Lead' ) );
		do_action( 'woocommerce_store_api_checkout_order_processed', $o );
		$this->assertCount( 1, $this->rows(), 'a second call of the hook does not queue a second Lead' );
	}

	public function test_only_crud_order_meta_is_used_so_classic_and_hpos_storage_both_work() {
		$this->assertFalse( function_exists( 'get_post_meta' ), 'the stubs have no post-meta functions: any use would be a fatal error' );
		$this->assertFalse( function_exists( 'update_post_meta' ) );
		$this->placed_order();
		$this->buyer_replies( '1' );
		$this->assertSame( 'queued', $this->status( 7, 'Purchase' ) );
	}
}
