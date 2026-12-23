<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\Core\Messages;
use WPStub;

final class WebhookTest extends TestCase {

	private function get( array $params ) {
		$r         = new \WP_REST_Request();
		$r->params = $params;
		return $this->webhook->verify( $r );
	}

	public function test_get_verification_ok_with_php_style_params() {
		$res = $this->get( array( 'hub_mode' => 'subscribe', 'hub_verify_token' => 'verify-me', 'hub_challenge' => '12345' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '12345', $res->get_data() );
	}

	public function test_get_verification_ok_with_dotted_params() {
		$res = $this->get( array( 'hub.mode' => 'subscribe', 'hub.verify_token' => 'verify-me', 'hub.challenge' => '9' ) );
		$this->assertSame( '9', $res->get_data() );
	}

	public function test_get_verification_wrong_token() {
		$res = $this->get( array( 'hub_mode' => 'subscribe', 'hub_verify_token' => 'nope', 'hub_challenge' => '1' ) );
		$this->assertSame( 403, $res->get_status() );
	}

	public function test_challenge_served_as_plain_text() {
		$server = new \WP_REST_Server_Fake();
		$req    = new \WP_REST_Request();
		ob_start();
		$served = $this->webhook->serve_challenge( false, new \WP_REST_Response( '777', 200 ), $req, $server );
		$out    = ob_get_clean();
		$this->assertTrue( $served );
		$this->assertSame( '777', $out );
		$this->assertSame( 'text/plain; charset=utf-8', WPStub::$headers['Content-Type'] );
	}

	public function test_other_responses_untouched() {
		$server = new \WP_REST_Server_Fake();
		$req    = new \WP_REST_Request();
		$this->assertFalse( $this->webhook->serve_challenge( false, new \WP_REST_Response( 'x', 403 ), $req, $server ) );
		$req->method = 'POST';
		$this->assertFalse( $this->webhook->serve_challenge( false, new \WP_REST_Response( 'x', 200 ), $req, $server ) );
		$req2        = new \WP_REST_Request();
		$req2->route = '/wp/v2/posts';
		$this->assertFalse( $this->webhook->serve_challenge( false, new \WP_REST_Response( 'x', 200 ), $req2, $server ) );
		$this->assertTrue( $this->webhook->serve_challenge( true, new \WP_REST_Response( 'x', 200 ), $req, $server ) );
	}

	public function test_routes_registered() {
		$this->webhook->register();
		$this->webhook->routes();
		$route = WPStub::$routes['cod-confirm/v1/webhook'];
		$this->assertSame( 'GET', $route[0]['methods'] );
		$this->assertSame( 'POST', $route[1]['methods'] );
		$this->assertArrayHasKey( 'rest_pre_serve_request', WPStub::$filters );
	}

	public function test_bad_signature_rejected_and_nothing_handled() {
		$order = $this->sent_order();
		$res   = $this->post( array( self::text( 'm1', '1' ) ), 'wrong-secret' );
		$this->assertSame( 401, $res->get_status() );
		$this->assertSame( 'pending', $order->meta['_codcw_state'] );
		$this->assertSame( array(), WPStub::$http );
	}

	public function test_missing_signature_rejected() {
		$r         = new \WP_REST_Request();
		$r->method = 'POST';
		$r->body   = '{}';
		$this->assertSame( 401, $this->webhook->receive( $r )->get_status() );
	}

	public function test_reply_1_confirms_and_asks_slot_in_arabic() {
		$order = $this->sent_order();
		$res   = $this->post( array( self::text( 'm1', ' ١ ' ) ) );
		$this->assertSame( array( 'handled' => 1 ), $res->get_data() );
		$this->assertSame( 'confirmed', $order->meta['_codcw_state'] );
		$this->assertSame( 'processing', $order->status );
		$body = WPStub::body( 0 );
		$this->assertSame( 'text', $body['type'] );
		$this->assertSame( '21620123456', $body['to'] );
		$this->assertSame( Messages::get( 'ask_slot', 'ar', array( 'order' => '7' ) ), $body['text']['body'] );
		$this->assertStringStartsWith( Messages::RLM, $body['text']['body'] );
		$this->assertStringContainsString( 'confirmed', $order->notes[0] );
	}

	public function test_slot_reply_saves_slot() {
		$order = $this->sent_order( 7, 'confirmed' );
		$this->post( array( self::text( 'm2', 'أ' ) ) );
		$this->assertSame( 'slot_chosen', $order->meta['_codcw_state'] );
		$this->assertSame( 'morning', $order->meta['_codcw_slot'] );
		$this->assertStringContainsString( 'morning', $order->notes[0] );
		$this->assertStringContainsString( 'صباحاً', WPStub::body( 0 )['text']['body'] );

		$o2 = $this->sent_order( 8, 'confirmed', 'wamid.T8' );
		$this->post( array( self::text( 'm3', 'b', '21620123456', 'wamid.T8' ) ) );
		$this->assertSame( 'evening', $o2->meta['_codcw_slot'] );
		$this->assertStringContainsString( 'evening', $o2->notes[0] );
	}

	public function test_reply_2_cancels_order() {
		$this->set( 'language', 'fr' );
		$order = $this->sent_order();
		$this->post( array( self::text( 'm1', '2' ) ) );
		$this->assertSame( 'cancelled', $order->meta['_codcw_state'] );
		$this->assertSame( 'cancelled', $order->status );
		$this->assertSame( 'Votre commande 7 est annulée.', WPStub::body( 0 )['text']['body'] );
	}

	public function test_reply_3_requests_address_change_and_emails_seller() {
		$order = $this->sent_order();
		$this->post( array( self::text( 'm1', '٣' ) ) );
		$this->assertSame( 'address_change', $order->meta['_codcw_state'] );
		$this->assertSame( 'on-hold', $order->status );
		$this->assertCount( 1, WPStub::$mail );
		$this->assertSame( 'seller@example.com', WPStub::$mail[0]['to'] );
		$this->assertStringContainsString( '7', WPStub::$mail[0]['subject'] );
		$this->assertStringContainsString( '+21620123456', WPStub::$mail[0]['body'] );
		$this->assertStringContainsString( 'post=7', WPStub::$mail[0]['body'] );
	}

	public function test_free_text_gets_help_once_and_is_forwarded() {
		$order = $this->sent_order();
		$this->post( array( self::text( 'm1', 'ok' ) ) );
		$this->assertSame( 'pending', $order->meta['_codcw_state'] );
		$this->assertCount( 1, WPStub::$http );
		$this->assertSame( Messages::get( 'reprompt_menu', 'ar' ), WPStub::body( 0 )['text']['body'] );
		$this->assertSame( 'Buyer wrote on WhatsApp: ok', $order->notes[0] );
		// Later free text, emoji and media: forwarded to the seller, no second help message.
		$this->post( array( self::text( 'm2', '👍' ), self::media( 'm3', 'audio' ), self::media( 'm4', 'image' ), self::media( 'm5', 'sticker' ) ) );
		$this->assertCount( 1, WPStub::$http );
		$this->assertSame( array( 'Buyer wrote on WhatsApp: ok', 'Buyer wrote on WhatsApp: 👍', 'Buyer wrote on WhatsApp: [voice]', 'Buyer wrote on WhatsApp: [image]', 'Buyer wrote on WhatsApp: [sticker]' ), $order->notes );
		$this->assertSame( 'pending', $order->meta['_codcw_state'] );
		// E-mail: the first message at once, the others wait for the 1-hour gap (see SchedulerTest).
		$this->assertCount( 1, WPStub::$mail );
		$this->assertStringContainsString( "- ok\n", WPStub::$mail[0]['body'] );
		$this->assertSame( array( '👍', '[voice]', '[image]', '[sticker]' ), $order->meta['_codcw_fwd_pending'] );
		// The menu still works afterwards.
		$this->post( array( self::text( 'm6', '1' ) ) );
		$this->assertSame( 'confirmed', $order->meta['_codcw_state'] );
	}

	public function test_same_answer_twice_sends_nothing() {
		$order = $this->sent_order();
		$this->post( array( self::text( 'm1', '1' ) ) );
		$this->post( array( self::text( 'm2', '١' ) ) );
		$this->assertSame( 'confirmed', $order->meta['_codcw_state'] );
		$this->assertCount( 1, WPStub::$http );
		$this->post( array( self::text( 'm3', 'A' ) ) );
		$this->post( array( self::text( 'm4', 'a' ) ) );
		$this->post( array( self::text( 'm5', '1' ) ) );
		$this->assertSame( 'slot_chosen', $order->meta['_codcw_state'] );
		$this->assertSame( 'morning', $order->meta['_codcw_slot'] );
		$this->assertCount( 2, WPStub::$http );
	}

	/** @dataProvider changeOfMindStates */
	public function test_change_of_mind_cancels_and_emails_seller( $state ) {
		$order = $this->sent_order( 7, $state );
		$this->post( array( self::text( 'm1', '٢' ) ) );
		$this->assertSame( 'cancelled', $order->meta['_codcw_state'] );
		$this->assertSame( 'cancelled', $order->status );
		$this->assertSame( Messages::get( 'cancelled', 'ar', array( 'order' => '7' ) ), WPStub::body( 0 )['text']['body'] );
		$this->assertCount( 1, WPStub::$mail );
		$this->assertSame( 'seller@example.com', WPStub::$mail[0]['to'] );
		$this->assertStringContainsString( 'cancelled after confirming', WPStub::$mail[0]['subject'] );
		$this->assertStringContainsString( '+21620123456', WPStub::$mail[0]['body'] );
		$this->assertStringContainsString( 'post=7', WPStub::$mail[0]['body'] );
	}

	public static function changeOfMindStates() {
		return array( 'after 1' => array( 'confirmed' ), 'after the slot' => array( 'slot_chosen' ) );
	}

	public function test_plain_cancel_does_not_email_seller() {
		$this->sent_order();
		$this->post( array( self::text( 'm1', '2' ) ) );
		$this->assertSame( array(), WPStub::$mail );
	}

	public function test_shipped_order_ignores_replies() {
		$order         = $this->sent_order( 7, 'slot_chosen' );
		$order->status = 'completed';
		$this->assertNull( $this->flow->find_order( '21620123456', '' ) );
		$res = $this->post( array( self::text( 'm1', '2', '21620123456', 'wamid.T7' ), self::text( 'm2', 'hello' ) ) );
		$this->assertSame( array( 'handled' => 0 ), $res->get_data() );
		$this->assertSame( 'slot_chosen', $order->meta['_codcw_state'] );
		$this->assertSame( array(), WPStub::$http );
		$this->assertSame( array(), WPStub::$mail );
		$this->assertSame( array(), $order->notes );
	}

	public function test_invalid_slot_answer_reasked_once_then_forwarded() {
		$order = $this->sent_order( 7, 'confirmed' );
		$this->post( array( self::text( 'm1', 'C' ) ) );
		$this->assertCount( 1, WPStub::$http );
		$this->assertSame( Messages::get( 'reprompt_slot', 'ar' ), WPStub::body( 0 )['text']['body'] );
		$this->post( array( self::text( 'm2', 'tomorrow' ), self::media( 'm3', 'audio' ) ) );
		$this->assertCount( 1, WPStub::$http );
		$this->assertSame( array( 'Buyer wrote on WhatsApp: tomorrow', 'Buyer wrote on WhatsApp: [voice]' ), $order->notes );
		$this->assertSame( 'confirmed', $order->meta['_codcw_state'] );
		$this->post( array( self::text( 'm4', 'ب' ) ) );
		$this->assertSame( 'slot_chosen', $order->meta['_codcw_state'] );
		$this->assertSame( 'evening', $order->meta['_codcw_slot'] );
	}

	public function test_slot_chosen_forwards_other_messages() {
		$order = $this->sent_order( 7, 'slot_chosen' );
		$this->post( array( self::text( 'm1', 'please call before 5pm' ) ) );
		$this->assertSame( array(), WPStub::$http );
		$this->assertSame( array( 'Buyer wrote on WhatsApp: please call before 5pm' ), $order->notes );
	}

	public function test_duplicate_delivery_handled_once() {
		$order = $this->sent_order();
		$this->post( array( self::text( 'dup', '1' ) ) );
		$this->post( array( self::text( 'dup', '1' ) ) );
		$this->assertCount( 1, WPStub::$http );
		$this->assertSame( 'confirmed', $order->meta['_codcw_state'] );
	}

	public function test_overlapping_duplicate_deliveries_handled_once() {
		$order = $this->sent_order();
		// A second delivery of the same message runs right after the first one's dedupe check.
		WPStub::$interleave = function () {
			$this->post( array( self::text( 'dup', '1' ) ) );
		};
		$this->post( array( self::text( 'dup', '1' ) ) );
		$this->assertNull( WPStub::$interleave );
		$this->assertCount( 1, WPStub::$http );
		$this->assertSame( 'confirmed', $order->meta['_codcw_state'] );
	}

	public function test_other_phone_number_id_ignored() {
		$order = $this->sent_order();
		$res   = $this->post( array( self::text( 'm1', '1' ) ), self::SECRET, '9999' );
		$this->assertSame( array( 'handled' => 0 ), $res->get_data() );
		$this->assertSame( 'pending', $order->meta['_codcw_state'] );
	}

	public function test_unknown_sender_ignored() {
		$order = $this->sent_order();
		$res   = $this->post( array( self::text( 'm1', '1', '33600000000' ), self::text( 'm2', 'hello', '33600000000' ), self::media( 'm3', 'audio', '33600000000' ) ) );
		$this->assertSame( array( 'handled' => 0 ), $res->get_data() );
		$this->assertSame( array(), WPStub::$http );
		$this->assertSame( array(), $order->notes );
	}

	public function test_message_without_id_still_handled() {
		$order = $this->sent_order();
		$m     = self::text( '', '1' );
		$this->post( array( $m ) );
		$this->assertSame( 'confirmed', $order->meta['_codcw_state'] );
	}

	public function test_context_id_picks_the_right_order() {
		$old = $this->sent_order( 1, 'pending', 'wamid.OLD' );
		$new = $this->sent_order( 2, 'pending', 'wamid.NEW' );
		$this->post( array( self::text( 'm1', '2', '21620123456', 'wamid.OLD' ) ) );
		$this->assertSame( 'cancelled', $old->meta['_codcw_state'] );
		$this->assertSame( 'pending', $new->meta['_codcw_state'] );
	}

	public function test_without_context_newest_open_order_wins() {
		$old  = $this->sent_order( 1, 'pending', 'wamid.OLD' );
		$done = $this->sent_order( 3, 'cancelled', 'wamid.DONE' );
		$new  = $this->sent_order( 2, 'reminded', 'wamid.NEW' );
		$this->post( array( self::text( 'm1', '1', '21620123456', 'wamid.UNKNOWN' ) ) );
		$this->assertSame( 'confirmed', $new->meta['_codcw_state'] );
		$this->assertSame( 'pending', $old->meta['_codcw_state'] );
		$this->assertSame( 'cancelled', $done->meta['_codcw_state'] );
	}

	/** @dataProvider finalStates */
	public function test_final_order_ignores_replies( $state ) {
		$order = $this->sent_order( 7, $state );
		$this->assertNull( $this->flow->find_order( '21620123456', '' ) );
		$this->assertNull( $this->flow->find_order( '', '' ) );
		$this->post( array( self::text( 'm1', '2', '21620123456', 'wamid.T7' ), self::text( 'm2', 'hello', '21620123456', 'wamid.T7' ) ) );
		$this->assertSame( $state, $order->meta['_codcw_state'] );
		$this->assertSame( array(), WPStub::$http );
		$this->assertSame( array(), $order->notes );
	}

	public static function finalStates() {
		return array( array( 'cancelled' ), array( 'address_change' ) );
	}

	public function test_order_with_unknown_state_is_skipped() {
		$order                       = $this->sent_order();
		$order->meta['_codcw_state'] = 'garbage';
		$this->assertFalse( $this->flow->handle_message( array( 'from' => '21620123456', 'context_id' => 'wamid.T7', 'text' => '1' ) ) );
		$this->assertSame( array(), WPStub::$http );
	}
}
