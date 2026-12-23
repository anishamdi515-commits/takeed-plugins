<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Quick_Admin;
use CodConfirm\WP\Quick_Confirm;
use CodConfirm\WP\Quick_Templates;
use CodConfirm\WP\Quick_Token;
use WPStub;

/**
 * Quick Confirm follow-up (1.3.0): one follow-up message from the Confirm queue, then a "no reply" mark.
 */
class QuickFollowupTest extends TestCase {

	const NOW = 1800000000;

	/** @var Quick_Confirm */
	protected $quick;
	/** @var Quick_Admin */
	protected $admin;

	protected function setUp(): void {
		parent::setUp();
		WPStub::$options['codcw_settings'] = array( 'language' => 'ar' );
		$this->quick = new Quick_Confirm( $this->settings, $this->flow );
		$this->admin = new Quick_Admin( $this->settings, $this->quick );
	}

	/** An order the store messaged in Quick mode $ago seconds before NOW. */
	private function messaged( $id = 7, $ago = 25 * 3600, array $data = array() ) {
		$o                     = new \WC_Order( $id, $data );
		WPStub::$orders[ $id ] = $o;
		$this->quick->mark_sent( $o, 5, '21620123456', self::NOW - $ago );
		return $o;
	}

	private function ids( array $rows ) {
		return array_map(
			function ( $r ) {
				return $r['order']->get_id() . ':' . $r['next'];
			},
			$rows
		);
	}

	// ---- settings ----

	public function test_followup_delay_defaults_to_24_hours_and_is_clamped() {
		$this->assertSame( 24 * 3600, $this->settings->qc_followup_delay() );
		$this->set( 'qc_followup_hours', 0 );
		$this->assertSame( 3600, $this->settings->qc_followup_delay() );
		$this->set( 'qc_followup_hours', 500 );
		$this->assertSame( 72 * 3600, $this->settings->qc_followup_delay() );
		$out = $this->settings->sanitize_quick( array( 'qc_followup_hours' => '6' ), $this->settings->all() );
		$this->assertSame( 6, $out['qc_followup_hours'] );
		$out = $this->settings->sanitize_quick( array(), array_merge( $this->settings->all(), array( 'qc_followup_hours' => 12 ) ) );
		$this->assertSame( 12, $out['qc_followup_hours'], 'another form keeps the saved value' );
	}

	public function test_followup_texts_keep_only_edits() {
		$all = $this->settings->all();
		$out = $this->settings->sanitize_quick(
			array(
				'qc_reminders' => array(
					'ar'   => Quick_Templates::reminders()['ar'],
					'tn'   => "عسلامة {first_name} <b>x</b>\r\n{confirm_link}",
					'nope' => 'x',
					'fr'   => '   ',
				),
			),
			$all
		);
		$this->assertSame( array( 'tn' ), array_keys( $out['qc_reminders'] ) );
		$this->assertStringNotContainsString( '<b>', $out['qc_reminders']['tn'] );
		$this->assertSame( Quick_Templates::reminders()['fr'], Quick_Templates::reminder_text( 'fr', $out['qc_reminders'] ) );
		$this->assertSame( Quick_Templates::reminders()['ar'], Quick_Templates::reminder_text( 'unknown', array() ), 'unknown dialect falls back to the default' );
	}

	public function test_every_dialect_has_a_follow_up_with_both_links() {
		$this->assertSame( Quick_Templates::keys(), array_keys( Quick_Templates::reminders() ) );
		foreach ( Quick_Templates::reminders() as $key => $text ) {
			$this->assertStringContainsString( '{confirm_link}', $text, $key );
			$this->assertStringContainsString( '{cancel_link}', $text, $key );
			$this->assertStringContainsString( '{order_number}', $text, $key );
			$this->assertLessThanOrEqual( Quick_Templates::MAX_LENGTH, strlen( $text ), $key );
		}
	}

	// ---- when ----

	public function test_followup_needs_the_delay_and_quick_mode() {
		$fresh = $this->messaged( 1, 2 * 3600 );
		$old   = $this->messaged( 2, 30 * 3600 );
		$delay = $this->settings->qc_followup_delay();
		$this->assertSame( '', Quick_Confirm::followup( $fresh, $delay, self::NOW ) );
		$this->assertSame( Quick_Confirm::FOLLOW_REMIND, Quick_Confirm::followup( $old, $delay, self::NOW ) );
		$cloud = $this->sent_order( 3, 'pending', 'wamid.T3', self::NOW - 30 * 3600 );
		$this->assertSame( '', Quick_Confirm::followup( $cloud, $delay, self::NOW ), 'Cloud API orders keep their automatic reminder' );
		$old->status = 'completed';
		$this->assertSame( '', Quick_Confirm::followup( $old, $delay, self::NOW ), 'shipped' );
		$old->status                 = 'processing';
		$old->meta['_codcw_state']   = 'confirmed';
		$this->assertSame( '', Quick_Confirm::followup( $old, $delay, self::NOW ), 'answered' );
	}

	public function test_list_holds_reminders_and_no_reply_marks_oldest_first() {
		$this->messaged( 1, 26 * 3600 );
		$this->messaged( 2, 40 * 3600 );
		$this->messaged( 3, 3600 );
		$this->assertSame( array( '2:remind', '1:remind' ), $this->ids( $this->admin->followups( self::NOW ) ) );
		$this->assertTrue( $this->admin->do_remind( 2, 5, self::NOW )['ok'] );
		$this->assertSame( array( '1:remind' ), $this->ids( $this->admin->followups( self::NOW ) ), 'followed up: waits again' );
		$this->assertSame( array( '1:remind', '3:remind', '2:no_reply' ), $this->ids( $this->admin->followups( self::NOW + 24 * 3600 ) ), 'by time of the last message' );
		$this->assertSame( 3, $this->admin->counters( self::NOW + 24 * 3600 )['followup'] );
	}

	// ---- follow-up ----

	public function test_follow_up_opens_whatsapp_once_with_fresh_links() {
		$o   = $this->messaged( 7 );
		$out = $this->admin->do_remind( 7, 6, self::NOW );
		$this->assertTrue( $out['ok'] );
		$this->assertStringStartsWith( 'https://wa.me/21620123456?text=', $out['url'] );
		parse_str( (string) parse_url( $out['url'], PHP_URL_QUERY ), $q );
		$this->assertStringContainsString( 'مرة أخرى', $q['text'] );
		$this->assertStringContainsString( '?codcw_qc=', $q['text'] );
		$this->assertStringNotContainsString( '{', $q['text'] );
		$this->assertSame( 'reminded', $o->get_meta( '_codcw_state' ) );
		$this->assertSame( self::NOW, $o->get_meta( '_codcw_reminded_at' ) );
		$this->assertSame( 6, $o->get_meta( '_codcw_sent_by' ) );
		$this->assertCount( 2, $o->notes );
		$again = $this->admin->do_remind( 7, 6, self::NOW + 60 );
		$this->assertFalse( $again['ok'], 'one follow-up per order' );
		$this->assertCount( 2, $o->notes );
		$this->assertSame( array(), WPStub::$http, 'the server sends nothing' );
	}

	public function test_follow_up_uses_the_store_dialect_and_its_edit() {
		$this->set( 'qc_template', 'ma' );
		$this->messaged( 7 );
		$out = $this->admin->do_remind( 7, 5, self::NOW );
		parse_str( (string) parse_url( $out['url'], PHP_URL_QUERY ), $q );
		$this->assertStringContainsString( 'ديالك', $q['text'] );
		$this->set( 'qc_reminders', array( 'ma' => 'Rappel {order_number}: {confirm_link}' ) );
		$this->messaged( 8 );
		$out = $this->admin->do_remind( 8, 5, self::NOW );
		parse_str( (string) parse_url( $out['url'], PHP_URL_QUERY ), $q );
		$this->assertStringStartsWith( 'Rappel 8: https://shop.test/?codcw_qc=', $q['text'] );
	}

	public function test_follow_up_refused_too_early_or_without_a_phone() {
		$this->messaged( 7, 3600 );
		$this->assertSame( 'closed', $this->admin->do_remind( 7, 5, self::NOW )['error'] );
		$o   = $this->messaged( 8, 30 * 3600, array( 'phone' => 'abc' ) );
		$out = $this->admin->do_remind( 8, 5, self::NOW );
		$this->assertSame( 'followup_phone', $out['error'] );
		$this->assertSame( 'pending', $o->get_meta( '_codcw_state' ) );
		$this->assertSame( 'closed', $this->admin->do_remind( 99, 5, self::NOW )['error'] );
	}

	public function test_links_of_the_follow_up_still_confirm_the_order() {
		$o   = $this->messaged( 7 );
		$out = $this->admin->do_remind( 7, 5, self::NOW );
		parse_str( (string) parse_url( $out['url'], PHP_URL_QUERY ), $q );
		preg_match( '/codcw_qc=([^\s]+)/', $q['text'], $m );
		$res = $this->quick->process( true, rawurldecode( $m[1] ), '1.2.3.4' ); // Links are signed with the real clock.
		$this->assertSame( 'confirmed', $res['result'] );
		$this->assertSame( 'confirmed', $o->get_meta( '_codcw_state' ) );
		$this->assertSame( array(), $this->admin->followups( self::NOW + 3 * 86400 ) );
	}

	// ---- no reply ----

	public function test_no_reply_only_after_the_follow_up_and_its_delay() {
		$o = $this->messaged( 7 );
		$this->assertFalse( $this->admin->do_no_reply( 7, self::NOW ), 'no follow-up yet' );
		$this->admin->do_remind( 7, 5, self::NOW );
		$this->assertFalse( $this->admin->do_no_reply( 7, self::NOW + 3600 ), 'too early' );
		$this->assertTrue( $this->admin->do_no_reply( 7, self::NOW + 24 * 3600 ) );
		$this->assertSame( 'no_reply', $o->get_meta( '_codcw_state' ) );
		$this->assertStringContainsString( 'no reply', end( $o->notes ) );
		$this->assertFalse( $this->admin->do_no_reply( 7, self::NOW + 48 * 3600 ), 'once' );
		$this->assertSame( array(), $this->admin->followups( self::NOW + 48 * 3600 ) );
		// A late press of the link still works.
		$this->assertSame( 'confirmed', $this->flow->apply_link_action( $o, Quick_Token::CONFIRM ) );
	}

	public function test_admin_post_remind_checks_nonce() {
		$this->messaged( 7 );
		$_GET['order_id']  = '7';
		$_POST['_wpnonce'] = 'wrong';
		try {
			$this->admin->handle_remind();
			$this->fail( 'bad nonce must die' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'wp_die: nonce', $e->getMessage() );
		}
		try {
			$this->admin->handle_no_reply();
			$this->fail( 'bad nonce must die' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'wp_die: nonce', $e->getMessage() );
		}
		unset( $_GET['order_id'], $_POST['_wpnonce'] );
		$this->assertSame( 'pending', WPStub::$orders[7]->get_meta( '_codcw_state' ) );
	}

	public function test_queue_page_shows_the_follow_up_table_escaped() {
		$now = time();
		$o   = new \WC_Order( 7, array( 'first_name' => '<img src=x>' ) );
		WPStub::$orders[7] = $o;
		$this->quick->mark_sent( $o, 5, '21620123456', $now - 30 * 3600 );
		$b = new \WC_Order( 8 );
		WPStub::$orders[8] = $b;
		$this->quick->mark_sent( $b, 5, '21620123456', $now - 60 * 3600 );
		$this->quick->mark_reminded( $b, 5, $now - 30 * 3600 );
		ob_start();
		$this->admin->render_queue();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'No reply yet', $html );
		$this->assertStringContainsString( 'Send follow-up', $html );
		$this->assertStringContainsString( 'Mark &quot;no reply&quot;', $html );
		$this->assertMatchesRegularExpression( '/action=codcw_quick_remind&(amp;)?order_id=7/', $html );
		$this->assertMatchesRegularExpression( '/action=codcw_quick_no_reply&(amp;)?order_id=8/', $html );
		$this->assertStringNotContainsString( '<img src=x>', $html );
	}

	public function test_no_follow_up_card_when_nothing_is_due() {
		ob_start();
		$this->admin->render_followups( self::NOW );
		$this->assertSame( '', ob_get_clean() );
	}
}
