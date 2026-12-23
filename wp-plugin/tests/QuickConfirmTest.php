<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Quick_Admin;
use CodConfirm\WP\Quick_Confirm;
use CodConfirm\WP\Quick_Templates;
use CodConfirm\WP\Quick_Token;
use CodConfirm\WP\Savings;
use CodConfirm\WP\Wizard;
use WPStub;

class QuickConfirmTest extends TestCase {

	/** @var Quick_Confirm */
	protected $quick;
	/** @var Quick_Admin */
	protected $admin;

	protected function setUp(): void {
		parent::setUp();
		// Quick mode: no Cloud API credentials.
		WPStub::$options['codcw_settings'] = array( 'language' => 'ar' );
		$this->quick = new Quick_Confirm( $this->settings, $this->flow );
		$this->admin = new Quick_Admin( $this->settings, $this->quick );
	}

	private function order( $id = 7, array $data = array() ) {
		$o                     = new \WC_Order( $id, $data );
		WPStub::$orders[ $id ] = $o;
		return $o;
	}

	private function token_of( $url ) {
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
		return $q['codcw_qc'];
	}

	// ---- token ----

	public function test_token_round_trip_has_no_personal_data() {
		$t = Quick_Token::sign( 42, 'confirm', 2000, 'wc_order_abc' );
		$p = Quick_Token::parse( $t );
		$this->assertSame( 42, $p['id'] );
		$this->assertSame( 'confirm', $p['action'] );
		$this->assertSame( Quick_Token::OK, Quick_Token::verify( $p, 'wc_order_abc', 1999 ) );
		$this->assertSame( '42.c.2000', $p['payload'] );
		$this->assertLessThan( 70, strlen( $t ), 'compact' );
	}

	public function test_token_expiry_tamper_and_wrong_key() {
		$t = Quick_Token::sign( 42, 'cancel', 2000, 'k1' );
		$p = Quick_Token::parse( $t );
		$this->assertSame( Quick_Token::EXPIRED, Quick_Token::verify( $p, 'k1', 2001 ) );
		$this->assertSame( Quick_Token::INVALID, Quick_Token::verify( $p, 'other-key', 1000 ), 'another order key' );
		// Change the action letter, the id and the expiry: the signature no longer matches.
		foreach ( array( '42.c.2000', '43.x.2000', '42.x.9999999' ) as $payload ) {
			$forged = rtrim( strtr( base64_encode( $payload ), '+/', '-_' ), '=' ) . '.' . explode( '.', $t )[1];
			$this->assertSame( Quick_Token::INVALID, Quick_Token::verify( Quick_Token::parse( $forged ), 'k1', 1000 ), $payload );
		}
	}

	public function test_token_parse_rejects_garbage() {
		foreach ( array( '', 'abc', 'a.b.c', str_repeat( 'a', 200 ) . '.b', "x\n.y", '!!!.???', null, array(), 'MS4u.AA' ) as $bad ) {
			$this->assertNull( Quick_Token::parse( $bad ) );
		}
	}

	public function test_token_depends_on_the_site_salt() {
		$a = Quick_Token::sign( 1, 'confirm', 10, 'k' );
		$this->assertSame( $a, Quick_Token::sign( 1, 'confirm', 10, 'k' ) );
		$this->assertNotSame( $a, Quick_Token::sign( 1, 'cancel', 10, 'k' ) );
	}

	// ---- links, phone, message ----

	public function test_link_points_to_the_home_with_a_token_and_default_expiry_is_72_hours() {
		$o   = $this->order();
		$url = $this->quick->link( $o, 'confirm', 1000 );
		$this->assertStringStartsWith( 'https://shop.test/?codcw_qc=', $url );
		$p = Quick_Token::parse( $this->token_of( $url ) );
		$this->assertSame( 1000 + 72 * 3600, $p['expires'] );
		$this->set( 'qc_expiry_hours', 5 );
		$p = Quick_Token::parse( $this->token_of( $this->quick->link( $o, 'cancel', 1000 ) ) );
		$this->assertSame( 1000 + 5 * 3600, $p['expires'] );
	}

	/** @dataProvider phones */
	public function test_wa_url_uses_the_arab_phone_normaliser( $raw, $country, $digits ) {
		$o = $this->order( 7, array( 'phone' => $raw, 'country' => $country ) );
		$this->assertSame( $digits, $this->quick->phone( $o ) );
	}

	public static function phones() {
		return array(
			'tunisia local'       => array( '20 123 456', 'TN', '21620123456' ),
			'tunisia with +'      => array( '+216 20 123 456', 'TN', '21620123456' ),
			'tunisia with 00'     => array( '00216 20123456', 'TN', '21620123456' ),
			'morocco leading 0'   => array( '0612345678', 'MA', '212612345678' ),
			'arabic-indic digits' => array( '٢٠ ١٢٣ ٤٥٦', 'TN', '21620123456' ),
			'junk'                => array( 'abc', 'TN', '' ),
			'empty'               => array( '', 'TN', '' ),
		);
	}

	public function test_wa_url_is_encoded_and_empty_without_a_phone() {
		$this->assertSame( '', Quick_Confirm::wa_url( '', 'hi' ) );
		$url = Quick_Confirm::wa_url( '21620123456', "مرحبا\nhttps://a.test/?x=1&y=2" );
		$this->assertStringStartsWith( 'https://wa.me/21620123456?text=', $url );
		$this->assertStringNotContainsString( ' ', $url );
		$this->assertStringNotContainsString( "\n", $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
		$this->assertSame( "مرحبا\nhttps://a.test/?x=1&y=2", $q['text'] );
	}

	public function test_default_message_has_every_placeholder_filled() {
		$o   = $this->order( 7, array( 'items' => array( array( 'Robe', 2 ), array( 'Sac', 1 ) ) ) );
		$msg = $this->quick->message( $o );
		$this->assertStringNotContainsString( '{', $msg );
		$this->assertStringContainsString( 'Amira', $msg );
		$this->assertStringContainsString( '59.900 TND', $msg );
		$this->assertStringContainsString( 'Robe ×2, Sac', $msg );
		$this->assertStringContainsString( 'Boutique Test', $msg );
		$this->assertSame( 2, substr_count( $msg, 'https://shop.test/?codcw_qc=' ) );
	}

	public function test_every_dialect_renders_and_stays_short() {
		$o = $this->order();
		foreach ( Quick_Templates::keys() as $key ) {
			$this->set( 'qc_template', $key );
			$raw = Quick_Templates::text( $key );
			$this->assertLessThan( 400, mb_strlen( $raw ), $key );
			$this->assertSame( 8, count( Quick_Templates::keys() ) );
			$msg = $this->quick->message( $o );
			$this->assertStringNotContainsString( '{', $msg, $key );
			$this->assertStringContainsString( '{confirm_link}', $raw, $key );
			$this->assertStringContainsString( '{cancel_link}', $raw, $key );
		}
	}

	public function test_edited_template_wins_and_unknown_dialect_falls_back() {
		$this->set( 'qc_template', 'nope' );
		$this->set( 'qc_templates', array( 'ar' => 'Order {order_number} for {first_name}: {confirm_link}' ) );
		$this->assertSame( 'Order 7 for Amira: ' . $this->quick->link( $this->order(), 'confirm', time() ), $this->quick->message( $this->order() ) );
	}

	// ---- landing page: GET never mutates, POST does ----

	public function test_get_shows_one_button_and_changes_nothing() {
		$o   = $this->order();
		$tok = $this->token_of( $this->quick->link( $o, 'confirm' ) );
		$out = $this->quick->process( false, $tok, '1.2.3.4' );
		$this->assertSame( 200, $out['code'] );
		$this->assertSame( 'landing', $out['result'] );
		$this->assertSame( 1, substr_count( $out['html'], '<button' ), 'ONE button' );
		$this->assertStringContainsString( 'dir="rtl"', $out['html'] );
		$this->assertStringContainsString( 'Boutique Test', $out['html'] );
		$this->assertStringContainsString( 'noindex', $out['html'] );
		$this->assertStringContainsString( 'method="post"', $out['html'] );
		// Prefetchers fetch it many times: still nothing changed.
		for ( $i = 0; $i < 5; $i++ ) {
			$this->quick->process( false, $tok, '1.2.3.4' );
		}
		$this->assertSame( 'processing', $o->get_status() );
		$this->assertSame( '', $o->get_meta( '_codcw_state' ) );
		$this->assertSame( array(), $o->notes );
		$this->assertSame( 0, $o->saved );
	}

	public function test_get_of_a_cancel_link_also_changes_nothing() {
		$o = $this->order();
		$this->quick->process( false, $this->token_of( $this->quick->link( $o, 'cancel' ) ), '1.2.3.4' );
		$this->assertSame( 'processing', $o->get_status() );
		$this->assertSame( 0, $o->saved );
	}

	public function test_post_confirm_sets_state_note_and_fires_the_confirmed_hook_once() {
		$o     = $this->order();
		$fired = array();
		WPStub::$actions['codcw_order_confirmed'][] = function ( $order ) use ( &$fired ) {
			$fired[] = $order->get_id();
		};
		$tok = $this->token_of( $this->quick->link( $o, 'confirm' ) );
		$out = $this->quick->process( true, $tok, '1.2.3.4' );
		$this->assertSame( 'confirmed', $out['result'] );
		$this->assertSame( 'confirmed', $o->get_meta( '_codcw_state' ) );
		$this->assertSame( array( 7 ), $fired );
		$this->assertContains( 'Confirmed by customer via Quick Confirm link.', $o->notes );
		$this->assertContains( 'Buyer confirmed the order on WhatsApp.', $o->notes, 'same note as the Cloud API path' );
		$this->assertSame( array(), WPStub::$http, 'nothing is sent to WhatsApp' );
		// A second press (or a double click): idempotent, no second hook, no second note.
		$again = $this->quick->process( true, $tok, '1.2.3.4' );
		$this->assertSame( 'already_confirmed', $again['result'] );
		$this->assertSame( array( 7 ), $fired );
		$this->assertCount( 1, array_keys( $o->notes, 'Confirmed by customer via Quick Confirm link.', true ) );
		// And the GET now says it is confirmed instead of offering the button.
		$this->assertSame( 'already_confirmed', $this->quick->process( false, $tok, '1.2.3.4' )['result'] );
	}

	public function test_post_cancel_cancels_with_the_same_note_and_never_fires_confirmed() {
		$o     = $this->order();
		$fired = 0;
		WPStub::$actions['codcw_order_confirmed'][] = function () use ( &$fired ) {
			++$fired;
		};
		$changes = array();
		WPStub::$actions['woocommerce_order_status_changed'][] = function ( $id, $from, $to ) use ( &$changes ) {
			$changes[] = array( $from, $to );
		};
		$out = $this->quick->process( true, $this->token_of( $this->quick->link( $o, 'cancel' ) ), '9.9.9.9' );
		$this->assertSame( 'cancelled', $out['result'] );
		$this->assertSame( 'cancelled', $o->get_status() );
		$this->assertSame( 'cancelled', $o->get_meta( '_codcw_state' ) );
		$this->assertSame( array( array( 'processing', 'cancelled' ) ), $changes );
		$this->assertContains( 'Buyer cancelled the order on WhatsApp.', $o->notes );
		$this->assertContains( 'Cancelled by customer via Quick Confirm link.', $o->notes );
		$this->assertSame( 0, $fired );
		$this->assertSame( array(), WPStub::$mail, 'cancelled before confirming: no seller e-mail, like the Cloud API path' );
		$again = $this->quick->process( true, $this->token_of( $this->quick->link( $o, 'cancel' ) ), '9.9.9.9' );
		$this->assertSame( 'already_cancelled', $again['result'] );
		$this->assertCount( 1, $changes );
	}

	public function test_cancel_after_confirm_mails_the_seller_like_the_cloud_api_path() {
		$o = $this->order();
		$this->quick->process( true, $this->token_of( $this->quick->link( $o, 'confirm' ) ), '1.1.1.1' );
		$this->quick->process( true, $this->token_of( $this->quick->link( $o, 'cancel' ) ), '1.1.1.1' );
		$this->assertSame( 'cancelled', $o->get_status() );
		$this->assertCount( 1, WPStub::$mail );
		$this->assertSame( 'seller@example.com', WPStub::$mail[0]['to'] );
	}

	public function test_confirm_link_on_a_cancelled_order_cannot_resurrect_it() {
		$o = $this->order();
		$this->quick->process( true, $this->token_of( $this->quick->link( $o, 'cancel' ) ), '1.1.1.1' );
		$out = $this->quick->process( true, $this->token_of( $this->quick->link( $o, 'confirm' ) ), '1.1.1.2' );
		$this->assertSame( 'already_cancelled', $out['result'] );
		$this->assertSame( 'cancelled', $o->get_status() );
	}

	public function test_shipped_or_not_cod_orders_are_closed() {
		$done         = $this->order( 8 );
		$done->status = 'completed';
		$this->assertSame( 'closed', $this->quick->process( true, $this->token_of( $this->quick->link( $done, 'cancel' ) ), '1.1.1.1' )['result'] );
		$this->assertSame( 'completed', $done->get_status() );
		$card = $this->order( 9, array( 'payment_method' => 'stripe' ) );
		$this->assertSame( 'closed', $this->quick->process( true, $this->token_of( $this->quick->link( $card, 'confirm' ) ), '1.1.1.1' )['result'] );
		$this->assertSame( '', $card->get_meta( '_codcw_state' ) );
	}

	public function test_expired_tampered_and_unknown_tokens_change_nothing() {
		$o       = $this->order();
		$expired = $this->token_of( $this->quick->link( $o, 'confirm', time() - 80 * 3600 ) );
		$out     = $this->quick->process( true, $expired, '1.1.1.1' );
		$this->assertSame( 'expired', $out['result'] );
		$this->assertSame( 410, $out['code'] );
		$good = $this->token_of( $this->quick->link( $o, 'confirm' ) );
		$bad  = substr( $good, 0, -2 ) . ( 'AA' === substr( $good, -2 ) ? 'BB' : 'AA' );
		$this->assertSame( 'invalid', $this->quick->process( true, $bad, '1.1.1.1' )['result'] );
		$this->assertSame( 'invalid', $this->quick->process( true, 'garbage', '1.1.1.1' )['result'] );
		$ghost = Quick_Token::sign( 999, 'confirm', time() + 100, 'k' );
		$this->assertSame( 'invalid', $this->quick->process( true, $ghost, '1.1.1.1' )['result'] );
		$this->assertSame( 'processing', $o->get_status() );
		$this->assertSame( '', $o->get_meta( '_codcw_state' ) );
		$this->assertSame( 0, $o->saved );
	}

	public function test_a_token_of_one_order_does_not_work_for_another() {
		$a   = $this->order( 7 );
		$b   = $this->order( 8 );
		$tok = Quick_Token::sign( 8, 'cancel', time() + 1000, $a->get_order_key() );
		$this->assertSame( 'invalid', $this->quick->process( true, $tok, '1.1.1.1' )['result'] );
		$this->assertSame( 'processing', $b->get_status() );
	}

	public function test_rate_limit_per_ip_and_per_token() {
		$o   = $this->order();
		$tok = $this->token_of( $this->quick->link( $o, 'confirm' ) );
		for ( $i = 0; $i < Quick_Confirm::RATE_IP; $i++ ) {
			$this->assertNotSame( 429, $this->quick->process( false, 'x', '8.8.8.8' )['code'] );
		}
		$out = $this->quick->process( false, $tok, '8.8.8.8' );
		$this->assertSame( 429, $out['code'] );
		$this->assertSame( 'processing', $o->get_status() );
		// Another IP hammering the button of one token.
		for ( $i = 0; $i < Quick_Confirm::RATE_TOKEN; $i++ ) {
			$this->quick->process( true, $tok, '7.7.7.' . $i );
		}
		$this->assertSame( 429, $this->quick->process( true, $tok, '7.7.7.99' )['code'] );
	}

	public function test_page_language_follows_the_dialect_and_escapes() {
		$o = $this->order( 7, array( 'total' => '<b>1</b>', 'currency' => 'TND' ) );
		$this->set( 'qc_template', 'fr' );
		$out = $this->quick->process( false, $this->token_of( $this->quick->link( $o, 'confirm' ) ), '1.1.1.1' );
		$this->assertStringContainsString( 'lang="fr" dir="ltr"', $out['html'] );
		$this->assertStringContainsString( 'Oui, je confirme ma commande', $out['html'] );
		$this->assertStringNotContainsString( '<b>1</b>', $out['html'] );
		$this->set( 'store_whatsapp', '+216 20 123 456' );
		$this->assertStringContainsString( 'https://wa.me/21620123456', $this->quick->process( false, 'bad', '1.1.1.1' )['html'] );
	}

	public function test_preview_link_changes_no_order() {
		$o   = $this->order();
		$tok = $this->token_of( $this->quick->preview_link( 'confirm' ) );
		$get = $this->quick->process( false, $tok, '1.1.1.1' );
		$this->assertStringContainsString( 'no order will be changed', Quick_Templates::page( 'en' )['preview'] );
		$this->assertSame( 'landing', $get['result'] );
		$post = $this->quick->process( true, $tok, '1.1.1.1' );
		$this->assertSame( 'preview_done', $post['result'] );
		$this->assertSame( 'processing', $o->get_status() );
		$this->assertSame( 'invalid', $this->quick->process( true, Quick_Token::sign( 0, 'confirm', time() + 100, 'forged-key' ), '1.1.1.1' )['result'] );
	}

	public function test_handle_request_ignores_pages_without_the_parameter() {
		$this->order();
		$this->quick->handle_request(); // No parameter: returns without output (a token would end the request with exit).
		$this->assertNull( WPStub::$headers['status'] ?? null );
	}

	// ---- thank-you button ----

	public function test_thankyou_button_is_off_by_default_and_uses_the_same_link() {
		$o = $this->order();
		ob_start();
		$this->quick->thankyou_button( 7 );
		$this->assertSame( '', ob_get_clean() );
		$this->set( 'thankyou_button', 1 );
		ob_start();
		$this->quick->thankyou_button( 7 );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'codcw_qc=', $html );
		$this->assertStringContainsString( 'أؤكد طلبي الآن', $html );
		$this->assertSame( 'pending', $o->get_meta( '_codcw_state' ) );
		$this->assertSame( 'thankyou', $o->get_meta( '_codcw_mode' ) );
		// Pressing it from there confirms.
		preg_match( '/codcw_qc=([A-Za-z0-9_.-]+)/', $html, $m );
		$this->assertSame( 'confirmed', $this->quick->process( true, $m[1], '3.3.3.3' )['result'] );
	}

	public function test_thankyou_button_hidden_in_auto_mode_for_card_orders_and_after_confirming() {
		$this->set( 'thankyou_button', 1 );
		$this->set( 'access_token', 'T' );
		$this->set( 'phone_number_id', '1' );
		$this->set( 'template_confirm', 'cod' );
		$this->order( 7 );
		ob_start();
		$this->quick->thankyou_button( 7 );
		$this->assertSame( '', ob_get_clean(), 'auto mode: the Cloud API message is on its way' );
		WPStub::$options['codcw_settings'] = array( 'thankyou_button' => 1 );
		$this->order( 8, array( 'payment_method' => 'stripe' ) );
		ob_start();
		$this->quick->thankyou_button( 8 );
		$this->assertSame( '', ob_get_clean() );
		$o                      = $this->order( 9 );
		$o->meta['_codcw_state'] = 'confirmed';
		ob_start();
		$this->quick->thankyou_button( 9 );
		$this->assertSame( '', ob_get_clean() );
	}

	// ---- Cloud API path unchanged by the refactor ----

	public function test_cloud_api_reply_and_link_end_in_the_same_state_notes_and_hook() {
		$fired = 0;
		WPStub::$actions['codcw_order_confirmed'][] = function () use ( &$fired ) {
			++$fired;
		};
		$cloud = $this->sent_order( 21 );
		WPStub::$http_queue[] = array( 'response' => array( 'code' => 200 ), 'body' => '{"messages":[{"id":"wamid.X"}]}' );
		$this->flow->handle_message( array( 'from' => '21620123456', 'context_id' => 'wamid.T7', 'text' => '1' ) );
		$link = $this->order( 22 );
		$link->meta['_codcw_state'] = 'pending';
		$this->flow->apply_link_action( $link, 'confirm' );
		$this->assertSame( 'confirmed', $link->get_meta( '_codcw_state' ) );
		$this->assertSame( 2, $fired );
		$this->assertContains( 'Buyer confirmed the order on WhatsApp.', $link->notes );
	}

	// ---- orders list button ----

	public function test_orders_list_gets_a_whatsapp_button_only_for_waiting_cod_orders_in_quick_mode() {
		$o = $this->order();
		$a = $this->admin->order_actions( array(), $o );
		$this->assertArrayHasKey( 'codcw_whatsapp', $a );
		$this->assertStringContainsString( 'action=codcw_quick_send&order_id=7', $a['codcw_whatsapp']['url'] );
		$this->assertStringContainsString( '_wpnonce=', $a['codcw_whatsapp']['url'] );
		$this->assertArrayNotHasKey( 'codcw_whatsapp', $this->admin->order_actions( array(), $this->order( 8, array( 'payment_method' => 'stripe' ) ) ) );
		$done         = $this->order( 9 );
		$done->status = 'completed';
		$this->assertArrayNotHasKey( 'codcw_whatsapp', $this->admin->order_actions( array(), $done ) );
		$cloud = $this->sent_order( 10 );
		$this->assertArrayNotHasKey( 'codcw_whatsapp', $this->admin->order_actions( array(), $cloud ) );
		WPStub::$caps['edit_shop_order'] = false;
		$this->assertArrayNotHasKey( 'codcw_whatsapp', $this->admin->order_actions( array(), $o ) );
	}

	public function test_no_button_in_auto_mode() {
		$this->set( 'access_token', 'T' );
		$this->set( 'phone_number_id', '1' );
		$this->set( 'template_confirm', 'cod' );
		$this->assertArrayNotHasKey( 'codcw_whatsapp', $this->admin->order_actions( array(), $this->order() ) );
	}

	public function test_clicking_the_button_records_the_send_and_gives_the_wa_me_url() {
		$o   = $this->order();
		$out = $this->admin->do_send( 7, 5 );
		$this->assertTrue( $out['ok'] );
		$this->assertStringStartsWith( 'https://wa.me/21620123456?text=', $out['url'] );
		$this->assertSame( 'pending', $o->get_meta( '_codcw_state' ) );
		$this->assertSame( 'quick', $o->get_meta( '_codcw_mode' ) );
		$this->assertSame( 5, $o->get_meta( '_codcw_sent_by' ) );
		$this->assertGreaterThan( 0, (int) $o->get_meta( '_codcw_sent_at' ) );
		$this->assertSame( '21620123456', $o->get_meta( '_codcw_phone' ) );
		$sent = $o->get_meta( '_codcw_sent_at' );
		$this->admin->do_send( 7, 6 ); // Opened again: the first time stays, the person is updated.
		$this->assertSame( $sent, $o->get_meta( '_codcw_sent_at' ) );
		$this->assertSame( 6, $o->get_meta( '_codcw_sent_by' ) );
		$this->assertSame( array(), WPStub::$http, 'the server sends nothing' );
	}

	public function test_invalid_phone_opens_nothing_and_moves_to_the_back() {
		$o   = $this->order( 7, array( 'phone' => 'abc' ) );
		$out = $this->admin->do_send( 7, 5 );
		$this->assertFalse( $out['ok'] );
		$this->assertSame( 'phone', $out['error'] );
		$this->assertSame( '', $o->get_meta( '_codcw_state' ) );
		$this->assertNotSame( '', (string) $o->get_meta( '_codcw_qc_skipped' ) );
	}

	public function test_admin_post_send_checks_nonce_and_capability() {
		$this->order();
		$_GET['order_id']  = '7';
		$_POST['_wpnonce'] = 'wrong';
		try {
			$this->admin->handle_send();
			$this->fail( 'bad nonce must die' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'wp_die: nonce', $e->getMessage() );
		}
		$_POST['_wpnonce'] = WPStub::$nonce_ok;
		WPStub::$caps['edit_shop_order'] = true;
		WPStub::$cannot_edit = array( 7 );
		try {
			$this->admin->handle_send();
			$this->fail( 'no capability must die' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 403, WPStub::$die[1]['response'] );
		}
		unset( $_GET['order_id'], $_POST['_wpnonce'] );
		$this->assertSame( '', WPStub::$orders[7]->get_meta( '_codcw_state' ) );
	}

	// ---- queue ----

	public function test_queue_lists_oldest_first_and_skip_sends_to_the_back() {
		$this->order( 3 );
		$this->order( 1 );
		$this->order( 2 );
		$this->assertSame( array( 1, 2, 3 ), array_map( function ( $o ) { return $o->get_id(); }, $this->admin->waiting() ) );
		$this->admin->do_skip( 1, 100 );
		$this->assertSame( array( 2, 3, 1 ), array_map( function ( $o ) { return $o->get_id(); }, $this->admin->waiting() ) );
		$this->admin->do_skip( 2, 200 );
		$this->assertSame( array( 3, 1, 2 ), array_map( function ( $o ) { return $o->get_id(); }, $this->admin->waiting() ) );
		$this->admin->do_send( 3, 5 );
		$this->assertSame( array( 1, 2 ), array_map( function ( $o ) { return $o->get_id(); }, $this->admin->waiting() ), 'a messaged order leaves the queue' );
	}

	public function test_queue_skips_orders_that_are_not_waiting() {
		$this->order( 1, array( 'payment_method' => 'bacs' ) );
		$cloud = $this->sent_order( 2 );
		$done  = $this->order( 3 );
		$done->status = 'cancelled';
		$this->assertSame( array(), $this->admin->waiting() );
	}

	public function test_queue_counters() {
		$now = 1800000000;
		$a   = $this->order( 1 );
		$b   = $this->order( 2 );
		$c   = $this->order( 3 );
		$this->order( 4 );
		foreach ( array( $a, $b, $c ) as $o ) {
			$o->meta['_codcw_sent_at'] = $now - 3600;
		}
		$a->meta['_codcw_state'] = 'confirmed';
		$b->meta['_codcw_state'] = 'cancelled';
		$b->status               = 'cancelled';
		$c->meta['_codcw_state'] = 'pending';
		$c->meta['_codcw_sent_at'] = $now - 2 * 86400;
		$counts = $this->admin->counters( $now );
		$this->assertSame( 1, $counts['waiting'] );
		$this->assertSame( 2, $counts['today'] );
		$this->assertSame( 1, $counts['confirmed'] );
		$this->assertSame( 1, $counts['cancelled'] );
	}

	public function test_queue_page_renders_escaped_with_both_buttons() {
		$this->order( 7, array( 'first_name' => '<script>x</script>' ) );
		ob_start();
		$this->admin->render_queue();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Open WhatsApp', $html );
		$this->assertStringContainsString( 'Skip / Next', $html );
		$this->assertStringContainsString( '+21620123456', $html );
		$this->assertStringNotContainsString( '<script>x', $html );
		WPStub::$caps = array();
		$this->expectException( \RuntimeException::class );
		$this->admin->render_queue();
	}

	// ---- savings ----

	public function test_savings_maths() {
		$now  = 2000000000;
		$rows = array(
			array( 'sent_at' => $now - 3600, 'state' => 'confirmed', 'status' => 'processing' ),
			array( 'sent_at' => $now - 3600, 'state' => 'slot_chosen', 'status' => 'processing' ),
			array( 'sent_at' => $now - 3600, 'state' => 'cancelled', 'status' => 'cancelled' ),
			array( 'sent_at' => $now - 3600, 'state' => 'pending', 'status' => 'processing' ),
			array( 'sent_at' => $now - 20 * 86400, 'state' => 'cancelled', 'status' => 'cancelled' ),
			array( 'sent_at' => $now - 40 * 86400, 'state' => 'cancelled', 'status' => 'cancelled' ),
			array( 'sent_at' => $now - 3600, 'state' => 'cancelled', 'status' => 'completed' ),
		);
		$w7 = Savings::window( $rows, $now, 7, 12.5 );
		$this->assertSame( array( 5, 2, 1, 40, 12.5 ), array( $w7['sent'], $w7['confirmed'], $w7['cancelled'], $w7['rate'], $w7['saved'] ) );
		$w30 = Savings::window( $rows, $now, 30, 12.5 );
		$this->assertSame( array( 6, 2, 2, 33, 25.0 ), array( $w30['sent'], $w30['confirmed'], $w30['cancelled'], $w30['rate'], $w30['saved'] ) );
		$this->assertNull( Savings::window( array(), $now, 7, 5 )['rate'] );
		$this->assertSame( 0.0, Savings::window( $rows, $now, 7, -3 )['saved'] );
	}

	public function test_cost_parsing() {
		$this->assertSame( 12.5, Savings::parse_cost( '12,5' ) );
		$this->assertSame( 12.0, Savings::parse_cost( ' 12 ' ) );
		foreach ( array( '-4', 'abc', '', '1e5', '12.3456', '1,000.00' ) as $bad ) {
			$this->assertSame( 0.0, Savings::parse_cost( $bad ), $bad );
		}
		$this->assertSame( '12.50 TND', Savings::money( 12.5, 'TND' ) );
	}

	public function test_dashboard_card_states_it_is_an_estimate() {
		$o                       = $this->order( 1 );
		$o->meta['_codcw_sent_at'] = time() - 60;
		$o->meta['_codcw_state']   = 'cancelled';
		$o->status                 = 'cancelled';
		$this->set( 'shipping_cost', '10' );
		$this->set( 'shipping_currency', 'TND' );
		ob_start();
		$this->admin->render_card();
		$html = ob_get_clean();
		$this->assertStringContainsString( '10.00 TND', $html );
		$this->assertStringContainsString( 'This is an estimate', $html );
		$this->set( 'shipping_cost', '' );
		ob_start();
		$this->admin->render_card();
		$this->assertStringContainsString( 'Enter the average cost', ob_get_clean() );
		$this->admin->dashboard_widget();
		ob_start();
		$this->admin->render_widget();
		$this->assertStringNotContainsString( 'codcw-card', ob_get_clean(), 'the widget has its own frame' );
		$this->assertArrayHasKey( 'widget:codcw_savings', WPStub::$pages );
	}

	public function test_daily_summary_gets_savings_lines_only_when_a_cost_is_set() {
		$now = 1800000000;
		$o   = $this->sent_order( 5, 'cancelled', 'w', $now - 100 );
		$o->status = 'cancelled';
		$this->set( 'access_token', 'T' );
		$this->set( 'phone_number_id', '1' );
		$this->scheduler->send_summary( $now );
		$this->assertStringNotContainsString( 'Estimated saved', WPStub::$mail[0]['body'] );
		WPStub::$mail = array();
		$this->set( 'shipping_cost', '20' );
		$this->set( 'shipping_currency', 'TND' );
		$this->scheduler->send_summary( $now );
		$this->assertStringContainsString( 'Cancelled before shipping, last 30 days: 1. Estimated saved: 20.00 TND (an estimate, not a measurement)', WPStub::$mail[0]['body'] );
		$this->assertStringContainsString( 'Confirmation rate, last 7 days: 0% (of 1 orders)', WPStub::$mail[0]['body'] );
	}

	// ---- scheduler ----

	public function test_quick_orders_get_no_automatic_reminder() {
		$q                       = $this->sent_order( 5, 'pending', 'w', 1000 );
		$q->meta['_codcw_mode']  = 'quick';
		$this->set( 'access_token', 'T' );
		$this->set( 'phone_number_id', '1' );
		$this->set( 'template_confirm', 'c' );
		$this->set( 'template_reminder', 'r' );
		$this->assertSame( 0, $this->scheduler->tick( 1000 + 7 * 3600 ) );
		$this->assertSame( 'pending', $q->get_meta( '_codcw_state' ) );
		$this->assertSame( array(), WPStub::$http );
	}

	// ---- settings ----

	public function test_settings_sanitize_quick_fields_and_keep_them_when_absent() {
		$out = $this->settings->sanitize(
			array(
				'qc_template'       => 'gulf',
				'qc_templates'      => array( 'gulf' => "مرحبا {first_name}\n{confirm_link}<script>", 'zz' => 'x', 'fr' => Quick_Templates::defaults()['fr']['text'] ),
				'qc_expiry_hours'   => '9999',
				'store_whatsapp'    => '+216 20 123 456 abc',
				'shipping_cost'     => '12,50',
				'shipping_currency' => 'tn',
				'thankyou_button'   => '1',
				'_quick_form'       => '1',
			)
		);
		$this->assertSame( 'gulf', $out['qc_template'] );
		$this->assertSame( array( 'gulf' ), array_keys( $out['qc_templates'] ), 'unknown dialects and unchanged defaults are dropped' );
		$this->assertStringNotContainsString( '<script>', $out['qc_templates']['gulf'] );
		$this->assertSame( 720, $out['qc_expiry_hours'] );
		$this->assertSame( '21620123456', $out['store_whatsapp'] );
		$this->assertSame( '12.5', $out['shipping_cost'] );
		$this->assertSame( '', $out['shipping_currency'], 'a code needs three letters' );
		$this->assertSame( 1, $out['thankyou_button'] );
		WPStub::$options['codcw_settings'] = $out;
		$kept = $this->settings->sanitize( array( 'language' => 'fr' ) );
		$this->assertSame( 'gulf', $kept['qc_template'] );
		$this->assertSame( '21620123456', $kept['store_whatsapp'] );
		$this->assertSame( 1, $kept['thankyou_button'], 'a form without the quick fields does not switch it off' );
		$off = $this->settings->sanitize( array( '_quick_form' => '1' ) );
		$this->assertSame( 0, $off['thankyou_button'] );
	}

	public function test_mode_is_quick_until_the_cloud_api_is_configured() {
		$this->assertSame( 'quick', $this->settings->mode() );
		$this->set( 'access_token', 'T' );
		$this->set( 'phone_number_id', '1' );
		$this->set( 'template_confirm', 'c' );
		$this->assertSame( 'auto', $this->settings->mode() );
	}

	// ---- wizard ----

	public function test_wizard_saves_each_step_and_finishes() {
		$w = new Wizard( $this->settings, $this->quick );
		$r = $w->do_save( 1, array( 'store_whatsapp' => '+216 20 123 456' ) );
		$this->assertSame( '21620123456', $this->settings->get( 'store_whatsapp' ) );
		$this->assertStringContainsString( 'step=2', $r['redirect'] );
		$w->do_save( 2, array( 'shipping_cost' => '9', 'shipping_currency' => 'TND' ) );
		$this->assertSame( 9.0, $this->settings->shipping_cost() );
		$this->assertSame( '21620123456', $this->settings->get( 'store_whatsapp' ), 'earlier steps stay' );
		$this->assertFalse( (bool) get_option( Wizard::OPT_DONE ) );
		$r = $w->do_save( 3, array( 'qc_template' => 'tn' ) );
		$this->assertSame( 'tn', $this->settings->get( 'qc_template' ) );
		$this->assertStringContainsString( 'codcw-queue', $r['redirect'] );
		$this->assertSame( '1', get_option( Wizard::OPT_DONE ) );
	}

	public function test_wizard_test_message_goes_to_the_admin_with_preview_links() {
		$w   = new Wizard( $this->settings, $this->quick );
		$r   = $w->do_save( 3, array( 'qc_template' => 'fr', 'codcw_test' => '1', 'test_phone' => '+216 20 123 456' ), 'Anis' );
		$this->assertStringStartsWith( 'https://wa.me/21620123456?text=', $r['whatsapp'] );
		parse_str( (string) parse_url( $r['whatsapp'], PHP_URL_QUERY ), $q );
		$this->assertStringContainsString( 'Bonjour Anis', $q['text'] );
		preg_match( '/codcw_qc=([A-Za-z0-9_.-]+)/', $q['text'], $m );
		$this->assertSame( 'landing', $this->quick->process( false, $m[1], '1.1.1.1' )['result'] );
		$this->assertFalse( (bool) get_option( Wizard::OPT_DONE ), 'a test does not finish the wizard' );
		$bad = $w->do_save( 3, array( 'codcw_test' => '1', 'test_phone' => '12' ) );
		$this->assertSame( '', $bad['whatsapp'] );
		$this->assertStringContainsString( 'codcw_error=phone', $bad['redirect'] );
	}

	public function test_wizard_redirects_once_after_activation_and_can_be_skipped() {
		$w = new Wizard( $this->settings, $this->quick );
		Wizard::on_activation();
		$this->assertSame( '5', get_option( Wizard::OPT_GO ), 'the user who activated' );
		$this->assertStringContainsString( 'codcw-setup', $w->redirect_target() );
		$this->assertFalse( get_option( Wizard::OPT_GO ) );
		$this->assertSame( '', $w->redirect_target(), 'only once' );
		$w->maybe_redirect(); // Nothing to do: returns (a real redirect ends with exit).
		$this->assertNull( WPStub::$redirect );
		update_option( Wizard::OPT_GO, '9' );
		$this->assertSame( '', $w->redirect_target(), 'another user does not use up the redirect' );
		$this->assertSame( '9', get_option( Wizard::OPT_GO ) );
		delete_option( Wizard::OPT_GO );
		update_option( Wizard::OPT_DONE, '1' );
		Wizard::on_activation();
		$this->assertFalse( get_option( Wizard::OPT_GO ), 'never again after it was finished or skipped' );
	}

	public function test_wizard_pages_render_three_steps_with_skip_and_test() {
		$w = new Wizard( $this->settings, $this->quick );
		foreach ( array( 1, 2, 3 ) as $step ) {
			$_GET['step'] = (string) $step;
			ob_start();
			$w->render();
			$html = ob_get_clean();
			$this->assertStringContainsString( 'Step ' . $step . ' of 3', $html );
			$this->assertStringContainsString( 'Skip setup', $html );
			$this->assertStringContainsString( '_wpnonce', $html );
		}
		$this->assertStringContainsString( 'Send a test to myself', $html );
		unset( $_GET['step'] );
	}
}
