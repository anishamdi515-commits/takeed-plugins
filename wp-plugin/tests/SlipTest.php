<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Slip;
use CodConfirm\WP\Slip_Controller;
use CodConfirm\WP\Slip_Renderer;
use CodConfirm\WP\Slip_Strings;
use WC_Order;
use WPStub;

/** Controller whose finish() does not exit, so a whole print request can be run in a test. */
final class Testable_Slip_Controller extends Slip_Controller {
	protected function finish() {}
}

/**
 * The COD packing slip: builder, three languages, escaping, capability + nonce, bulk action, settings.
 */
final class SlipTest extends TestCase {

	private function slip_html( array $orders, $lang = 'ar', $logo = '' ) {
		$slips = array();
		foreach ( $orders as $o ) {
			$slips[] = Slip::build( $o, $lang );
		}
		ob_start();
		Slip_Renderer::page( $slips, $lang, $logo );
		return (string) ob_get_clean();
	}

	private function html( WC_Order $order, $lang = 'ar' ) {
		return $this->slip_html( array( $order ), $lang );
	}

	private function order( $id, array $data = array() ) {
		$o                     = new WC_Order( $id, $data );
		WPStub::$orders[ $id ] = $o;
		return $o;
	}

	private function controller() {
		return new Testable_Slip_Controller( $this->settings );
	}

	/** Runs the print endpoint like admin-post.php and returns what it printed. */
	private function print_request( array $get ) {
		$_GET  = $get;
		$level = ob_get_level();
		ob_start();
		try {
			$this->controller()->print_slips();
			return (string) ob_get_clean();
		} catch ( \Throwable $e ) {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			throw $e;
		} finally {
			$_GET = array();
		}
	}

	private function valid( array $more = array() ) {
		return array_merge( array( '_wpnonce' => WPStub::$nonce_ok, 'ids' => '101' ), $more );
	}

	// ------------------------------------------------------------------ COD vs not COD

	public function test_cod_order_shows_the_cash_to_collect_with_the_store_currency() {
		$html = $this->html( new WC_Order( 101, array( 'total' => '59.9', 'currency' => 'TND' ) ), 'en' );
		$this->assertStringContainsString( 'AMOUNT TO COLLECT IN CASH', $html );
		$this->assertStringContainsString( '<div class="cash-amount" dir="ltr">59.900 TND</div>', $html );
		$this->assertStringNotContainsString( 'PAID', $html );
	}

	public function test_non_cod_order_says_paid_and_has_no_amount_to_collect() {
		$html = $this->html( new WC_Order( 101, array( 'payment_method' => 'bacs', 'total' => '59.9' ) ), 'en' );
		$this->assertStringContainsString( 'PAID — collect nothing', $html );
		$this->assertStringNotContainsString( 'AMOUNT TO COLLECT IN CASH', $html );
		$this->assertStringNotContainsString( '59.900', $html );
		$this->assertStringContainsString( 'class="cash paid"', $html );
	}

	public function test_non_cod_arabic_and_french() {
		$o = new WC_Order( 101, array( 'payment_method' => 'stripe' ) );
		$this->assertStringContainsString( 'مدفوع — لا تحصّل أي مبلغ', $this->html( $o, 'ar' ) );
		$this->assertStringContainsString( 'PAYÉ — ne rien encaisser', $this->html( $o, 'fr' ) );
	}

	public function test_zero_total_cod_still_shows_the_box() {
		$html = $this->html( new WC_Order( 101, array( 'total' => '0', 'currency' => 'MAD' ) ), 'en' );
		$this->assertStringContainsString( '0.000 MAD', $html );
	}

	public function test_amount_uses_western_digits_and_the_store_decimals() {
		$this->assertSame( '1234.500', Slip::amount( '1234.5' ) );
		$this->assertSame( '0.000', Slip::amount( 'garbage' ) );
		$html = $this->html( new WC_Order( 101, array( 'total' => '1234.5' ) ), 'ar' );
		$this->assertDoesNotMatchRegularExpression( '/[٠-٩۰-۹]/u', $html );
	}

	// ------------------------------------------------------------------ languages

	public function test_arabic_slip_is_rtl_with_arabic_labels() {
		$html = $this->html( new WC_Order( 101 ), 'ar' );
		$this->assertStringContainsString( '<html lang="ar" dir="rtl">', $html );
		foreach ( array( 'المبلغ المطلوب تحصيله نقدًا', 'عنوان التوصيل', 'العميل', 'الهاتف', 'المنتجات', 'المدينة' ) as $label ) {
			$this->assertStringContainsString( $label, $html );
		}
	}

	public function test_french_and_english_slips_are_ltr() {
		$fr = $this->html( new WC_Order( 101 ), 'fr' );
		$this->assertStringContainsString( '<html lang="fr" dir="ltr">', $fr );
		$this->assertStringContainsString( 'MONTANT À ENCAISSER EN ESPÈCES', $fr );
		$this->assertStringContainsString( 'Adresse de livraison', $fr );
		$en = $this->html( new WC_Order( 101 ), 'en' );
		$this->assertStringContainsString( '<html lang="en" dir="ltr">', $en );
		$this->assertStringContainsString( 'Delivery address', $en );
	}

	public function test_every_language_has_the_same_keys() {
		$ar = Slip_Strings::get( 'ar' );
		foreach ( array( 'fr', 'en' ) as $lang ) {
			$set = Slip_Strings::get( $lang );
			$this->assertSame( array_keys( $ar ), array_keys( $set ), $lang );
			$this->assertSame( array_keys( $ar['states'] ), array_keys( $set['states'] ), $lang );
			$this->assertSame( array_keys( $ar['slots'] ), array_keys( $set['slots'] ), $lang );
			foreach ( $set as $key => $value ) {
				$this->assertNotSame( '', is_array( $value ) ? 'x' : $value, "$lang.$key" );
			}
		}
	}

	public function test_unknown_language_falls_back_to_arabic() {
		$this->assertSame( 'ar', Slip_Strings::language( 'de' ) );
		$this->assertSame( 'ar', Slip_Strings::language( null ) );
		$this->assertSame( 'fr', Slip_Strings::language( ' FR ' ) );
		$this->assertSame( 'rtl', Slip_Strings::direction( 'zz' ) );
	}

	public function test_slip_language_setting_and_the_per_print_override() {
		$c = $this->controller();
		$this->assertSame( 'ar', $c->language( '' ), 'default is Arabic' );
		WPStub::$options['codcw_settings']['slip_language'] = 'fr';
		$this->assertSame( 'fr', $c->language( '' ) );
		$this->assertSame( 'en', $c->language( 'en' ), 'query arg wins' );
		$this->assertSame( 'fr', $c->language( 'xx' ), 'bad query arg falls back to the setting' );
		WPStub::$options['codcw_settings']['slip_language'] = 'bogus';
		$this->assertSame( 'ar', $c->language( '' ) );
	}

	public function test_slip_language_does_not_depend_on_the_whatsapp_language() {
		WPStub::$options['codcw_settings']['language']      = 'fr';
		WPStub::$options['codcw_settings']['slip_language'] = 'en';
		$this->assertSame( 'en', $this->controller()->language( '' ) );
	}

	// ------------------------------------------------------------------ content

	public function test_phone_is_large_ltr_and_shows_the_international_form() {
		$html = $this->html( new WC_Order( 101, array( 'phone' => '20 123 456' ) ), 'ar' );
		$this->assertStringContainsString( '<span class="phone" dir="ltr">20 123 456</span>', $html );
		$this->assertStringContainsString( '<span dir="ltr">+21620123456</span>', $html );
	}

	public function test_phone_with_plus_or_00_is_kept_as_typed() {
		$plus = $this->html( new WC_Order( 101, array( 'phone' => '+216 20 123 456' ) ) );
		$this->assertStringContainsString( '<span class="phone" dir="ltr">+216 20 123 456</span>', $plus );
		$this->assertStringContainsString( '+21620123456', $plus );
		$zero = $this->html( new WC_Order( 101, array( 'phone' => '0021620123456' ) ) );
		$this->assertStringContainsString( '<span class="phone" dir="ltr">0021620123456</span>', $zero );
		$this->assertStringContainsString( '<span dir="ltr">+21620123456</span>', $zero );
	}

	public function test_no_international_line_when_the_typed_phone_already_is_that() {
		$s = Slip::build( new WC_Order( 101, array( 'phone' => '+21620123456' ) ), 'en' );
		$this->assertSame( '+21620123456', $s['phone'] );
		$this->assertSame( '', $s['phone_intl'] );
	}

	public function test_an_invalid_phone_is_printed_as_typed_without_an_international_line() {
		$s = Slip::build( new WC_Order( 101, array( 'phone' => '12' ) ), 'en' );
		$this->assertSame( '12', $s['phone'] );
		$this->assertSame( '', $s['phone_intl'] );
	}

	public function test_missing_phone_prints_a_dash() {
		$html = $this->html( new WC_Order( 101, array( 'phone' => '' ) ), 'en' );
		$this->assertStringContainsString( '<span class="phone" dir="ltr">—</span>', $html );
	}

	public function test_shipping_address_is_used_when_there_is_one() {
		$o = new WC_Order( 101, array( 'ship' => array( 'first_name' => 'Karim', 'last_name' => 'Trabelsi', 'address_1' => '5 Av. Habib Bourguiba', 'postcode' => '3000', 'city' => 'Sfax' ) ) );
		$s = Slip::build( $o, 'fr' );
		$this->assertSame( 'Karim Trabelsi', $s['name'] );
		$this->assertSame( array( '5 Av. Habib Bourguiba', '3000 Sfax' ), $s['address'] );
		$this->assertSame( 'Sfax', $s['city'] );
	}

	public function test_billing_address_is_the_fallback() {
		$s = Slip::build( new WC_Order( 101 ), 'fr' );
		$this->assertSame( 'Amira Ben Ali', $s['name'] );
		$this->assertSame( array( '12 Rue de Marseille', '1000 Tunis' ), $s['address'] );
		$this->assertSame( 'Tunis', $s['city'] );
	}

	public function test_missing_address_and_city_print_a_dash_and_do_not_fail() {
		$o    = new WC_Order( 101, array( 'address_1' => '', 'postcode' => '', 'city' => '', 'items' => array() ) );
		$s    = Slip::build( $o, 'en' );
		$html = $this->html( $o, 'en' );
		$this->assertSame( array(), $s['address'] );
		$this->assertStringContainsString( '<span class="value big"><bdi>—</bdi></span>', $html );
		$this->assertStringContainsString( 'Delivery address', $html );
	}

	public function test_items_are_listed_with_their_quantity() {
		$o    = new WC_Order( 101, array( 'items' => array( array( 'Robe d’été', 2 ), array( 'Sac', 1 ) ) ) );
		$html = $this->html( $o, 'fr' );
		$this->assertStringContainsString( 'Robe d’été', $html );
		$this->assertStringContainsString( '<span class="qty-label">Qté :</span> <strong class="qty-num" dir="ltr">2</strong>', $html );
		$this->assertStringContainsString( '<strong class="qty-num" dir="ltr">1</strong>', $html );
		$this->assertStringNotContainsString( '×', $html, 'no "name × 2" form: the quantity is its own labelled box' );
	}

	/** @dataProvider quantity_labels */
	public function test_quantity_is_a_labelled_boxed_part_apart_from_a_name_that_ends_with_a_size( $lang, $label ) {
		$o    = new WC_Order( 101, array( 'items' => array( array( 'حذاء مقاس 42', 2 ), array( 'Chaussure taille 42', 1 ) ) ) );
		$html = $this->html( $o, $lang );
		$this->assertStringContainsString( '<span class="item-name"><bdi>حذاء مقاس 42</bdi></span>', $html, 'the name is alone in its element' );
		$this->assertStringContainsString( '<span class="qty"><span class="qty-label">' . $label . '</span> <strong class="qty-num" dir="ltr">2</strong></span>', $html );
		$this->assertStringContainsString( '<span class="qty"><span class="qty-label">' . $label . '</span> <strong class="qty-num" dir="ltr">1</strong></span>', $html );
		// The number sits in its own element, after the name element has closed.
		$this->assertMatchesRegularExpression( '#<span class="item-name"><bdi>حذاء مقاس 42</bdi></span>\s*<span class="qty">#u', $html );
		$this->assertStringNotContainsString( '42 ×', $html );
		$this->assertStringContainsString( '.qty { display: inline-block;', $html );
		$this->assertStringContainsString( 'border: 2px solid #000; font-weight: 700', $html );
	}

	public function quantity_labels() {
		return array(
			'ar' => array( 'ar', 'الكمية:' ),
			'fr' => array( 'fr', 'Qté :' ),
			'en' => array( 'en', 'Qty:' ),
		);
	}

	public function test_quantity_number_uses_western_digits_in_arabic() {
		$html = $this->html( new WC_Order( 101, array( 'items' => array( array( 'منتج', 12 ) ) ) ), 'ar' );
		$this->assertStringContainsString( '<strong class="qty-num" dir="ltr">12</strong>', $html );
		$this->assertDoesNotMatchRegularExpression( '/[٠-٩]/u', $html );
	}

	public function test_long_names_are_kept_whole_and_can_wrap() {
		$long = str_repeat( 'Mohamed-Amine-Ben-Abdallah-', 30 );
		$html = $this->html( new WC_Order( 101, array( 'first_name' => $long, 'address_1' => $long, 'items' => array( array( $long, 1 ) ) ) ), 'fr' );
		$this->assertGreaterThanOrEqual( 3, substr_count( $html, $long ) );
		$this->assertStringContainsString( 'overflow-wrap: anywhere', $html );
	}

	public function test_customer_note_and_shipping_method_are_printed_only_when_present() {
		$with = $this->html( new WC_Order( 101, array( 'customer_note' => "Appeler avant\n2e étage", 'shipping_method' => 'Aramex' ) ), 'fr' );
		$this->assertStringContainsString( 'Note du client', $with );
		$this->assertStringContainsString( 'Appeler avant', $with );
		$this->assertStringContainsString( 'Aramex', $with );
		$without = $this->html( new WC_Order( 101, array( 'customer_note' => '', 'shipping_method' => '' ) ), 'fr' );
		$this->assertStringNotContainsString( 'Note du client', $without );
		$this->assertStringNotContainsString( 'Mode de livraison', $without );
	}

	public function test_order_number_and_date_use_western_digits() {
		$html = $this->html( new WC_Order( 4107, array( 'created' => '2026-03-09 14:05:00' ) ), 'ar' );
		$this->assertStringContainsString( '<strong dir="ltr">4107</strong>', $html );
		$this->assertStringContainsString( '<span dir="ltr">2026-03-09 14:05</span>', $html );
	}

	public function test_store_name_is_printed() {
		$this->assertStringContainsString( '<bdi>Boutique Test</bdi>', $this->html( new WC_Order( 101 ) ) );
	}

	// ------------------------------------------------------------------ WhatsApp status (existing order meta)

	/** @dataProvider states */
	public function test_whatsapp_status_comes_from_the_existing_order_meta( $state, $slot, $lang, $expected ) {
		$o = new WC_Order( 101 );
		if ( null !== $state ) {
			$o->update_meta_data( '_codcw_state', $state );
		}
		if ( null !== $slot ) {
			$o->update_meta_data( '_codcw_slot', $slot );
		}
		$this->assertStringContainsString( $expected, Slip::build( $o, $lang )['whatsapp'] );
	}

	public function states() {
		return array(
			'none ar'       => array( null, null, 'ar', 'لم يُطلب' ),
			'pending en'    => array( 'pending', null, 'en', 'Waiting for the customer’s reply' ),
			'reminded fr'   => array( 'reminded', null, 'fr', 'relancé' ),
			'no reply en'   => array( 'no_reply', null, 'en', 'did not reply' ),
			'confirmed en'  => array( 'confirmed', null, 'en', 'slot not chosen yet' ),
			'slot A en'     => array( 'slot_chosen', 'morning', 'en', 'Confirmed by the customer — Slot: morning (A)' ),
			'slot B ar'     => array( 'slot_chosen', 'evening', 'ar', 'الموعد: مساءً (ب)' ),
			'slot B fr'     => array( 'slot_chosen', 'evening', 'fr', 'Créneau : soir (B)' ),
			'refused ar'    => array( 'cancelled', null, 'ar', 'رفض العميل الطلب' ),
			'address en'    => array( 'address_change', null, 'en', 'call before shipping' ),
			'unknown state' => array( 'weird', null, 'en', 'Not requested' ),
		);
	}

	public function test_a_non_cod_order_without_state_says_not_requested() {
		$s = Slip::build( new WC_Order( 101, array( 'payment_method' => 'bacs' ) ), 'en' );
		$this->assertSame( 'Not requested', $s['whatsapp'] );
	}

	// ------------------------------------------------------------------ escaping

	public function test_xss_payloads_in_every_field_are_escaped() {
		$xss  = '<script>alert(1)</script>';
		$img  = '"><img src=x onerror=alert(2)>';
		$o    = new WC_Order(
			101,
			array(
				'first_name'      => $xss,
				'last_name'       => $img,
				'phone'           => '<svg onload=alert(3)>',
				'address_1'       => $img,
				'address_2'       => $xss,
				'city'            => $xss . $img,
				'customer_note'   => $xss,
				'shipping_method' => $img,
				'currency'        => '"><b>',
				'items'           => array( array( $xss, 1 ), array( $img, 2 ) ),
			)
		);
		foreach ( array( 'ar', 'fr', 'en' ) as $lang ) {
			$html = $this->html( $o, $lang );
			$this->assertStringNotContainsString( '<script', $html, $lang );
			$this->assertStringNotContainsString( '<img', $html, $lang );
			$this->assertStringNotContainsString( '<svg', $html, $lang );
			$this->assertStringNotContainsString( '<b>', $html, $lang );
			$this->assertStringNotContainsString( 'onerror=alert', str_replace( '&quot;&gt;&lt;img src=x onerror=alert(2)&gt;', '', $html ), $lang );
			$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html, $lang );
			$this->assertStringContainsString( '&lt;img src=x onerror=alert(2)&gt;', $html, $lang );
		}
	}

	public function test_xss_in_the_store_name_and_logo_url_is_escaped() {
		$o = new WC_Order( 101 );
		ob_start();
		Slip_Renderer::page( array( array_merge( Slip::build( $o, 'en' ), array( 'store' => '<script>x</script>' ) ) ), 'en', 'https://x.test/a.png" onerror="alert(1)' );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( '<script>x', $html );
		$this->assertStringContainsString( '&lt;script&gt;x&lt;/script&gt;', $html );
		// The quote that would end the attribute is dropped by esc_url(): the payload stays inside src="...".
		$this->assertStringContainsString( 'src="https://x.test/a.png%20onerror=alert(1)"', $html );
		$this->assertStringNotContainsString( 'onerror="', $html );
	}

	public function test_the_page_has_no_script_no_outside_request_and_no_image_by_default() {
		$html = $this->html( new WC_Order( 101 ) );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '<link', $html );
		$this->assertDoesNotMatchRegularExpression( '#(https?:)?//[a-z0-9.-]+\.[a-z]{2,}#i', preg_replace( '#<html[^>]*>#', '', $html ) );
		$this->assertStringNotContainsString( '@import', $html );
		$this->assertStringNotContainsString( 'url(', $html );
	}

	public function test_page_is_standalone_with_print_css_for_a4_and_a5() {
		$html = $this->slip_html( array( new WC_Order( 101 ), new WC_Order( 102 ) ), 'en' );
		$this->assertStringStartsWith( '<!DOCTYPE html>', ltrim( $html ) );
		$this->assertStringContainsString( '@media print', $html );
		$this->assertStringContainsString( '.bar { display: none; }', $html );
		$this->assertStringContainsString( 'page-break-after: always', $html );
		$this->assertStringContainsString( 'break-after: page', $html );
		$this->assertStringContainsString( '148mm', $html );
		$this->assertStringContainsString( 'name="robots" content="noindex, nofollow"', $html );
		$this->assertStringContainsString( '"Noto Naskh Arabic"', $html );
		$this->assertSame( 2, substr_count( $html, '<section class="slip">' ) );
	}

	public function test_logo_is_printed_only_when_given() {
		$this->assertStringNotContainsString( 'class="logo"', $this->html( new WC_Order( 101 ) ) );
		$this->assertStringContainsString( '<img class="logo" src="https://shop.test/wp-content/uploads/logo-7.png" alt="">', $this->slip_html( array( new WC_Order( 101 ) ), 'ar', 'https://shop.test/wp-content/uploads/logo-7.png' ) );
	}

	// ------------------------------------------------------------------ ids, capability, nonce

	public function test_ids_are_validated_as_positive_integers() {
		$this->assertSame( array( 12, 15 ), Slip_Controller::ids( '12, 15,x,-3,0,12,1e3,٣,1.5,' ) );
		$this->assertSame( array( 5, 6 ), Slip_Controller::ids( array( '5', 6, '5', 'a', -1 ) ) );
		$this->assertSame( array(), Slip_Controller::ids( '' ) );
		$this->assertSame( array(), Slip_Controller::ids( "1 OR 1=1; DROP" ) );
		$this->assertCount( Slip_Controller::MAX_ORDERS, Slip_Controller::ids( implode( ',', range( 1, 500 ) ) ) );
	}

	public function test_invalid_ids_are_skipped_not_fatal() {
		$this->order( 101 );
		$this->assertCount( 1, $this->controller()->orders( '101,999,abc,-1' ) );
	}

	public function test_orders_the_user_cannot_edit_are_skipped() {
		$this->order( 101 );
		$this->order( 102 );
		WPStub::$cannot_edit = array( 102 );
		$ids = array_map( function ( $o ) { return $o->get_id(); }, $this->controller()->orders( '101,102' ) );
		$this->assertSame( array( 101 ), $ids );
	}

	public function test_refunds_and_other_order_types_are_not_printed() {
		$this->order( 101, array( 'type' => 'shop_order_refund' ) );
		$this->order( 102 );
		$this->assertCount( 1, $this->controller()->orders( '101,102' ) );
	}

	public function test_check_refuses_a_bad_or_missing_nonce() {
		$c = $this->controller();
		$this->assertSame( 403, $c->check( array( 'nonce' => 'forged', 'ids' => '101', 'lang' => '' ) )[0] );
		$this->assertSame( 403, $c->check( array( 'nonce' => '', 'ids' => '101', 'lang' => '' ) )[0] );
		$this->assertNull( $c->check( array( 'nonce' => WPStub::$nonce_ok, 'ids' => '101', 'lang' => '' ) ) );
	}

	public function test_check_refuses_a_user_without_the_capability() {
		WPStub::$caps = array( 'manage_woocommerce' => true );
		$deny         = $this->controller()->check( array( 'nonce' => WPStub::$nonce_ok, 'ids' => '101', 'lang' => '' ) );
		$this->assertSame( 403, $deny[0] );
		$this->assertStringContainsString( 'permission', $deny[1] );
	}

	public function test_print_request_without_nonce_prints_nothing_and_dies_with_403() {
		$this->order( 101 );
		try {
			$this->print_request( array( 'ids' => '101' ) );
			$this->fail( 'wp_die() expected' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'wp_die', $e->getMessage() );
		}
		$this->assertSame( 403, WPStub::$die[1]['response'] );
	}

	public function test_print_request_with_a_forged_nonce_is_refused() {
		$this->order( 101 );
		$this->expectException( \RuntimeException::class );
		$this->print_request( array( '_wpnonce' => 'forged', 'ids' => '101' ) );
	}

	public function test_print_request_without_capability_is_refused_even_with_a_valid_nonce() {
		$this->order( 101 );
		WPStub::$caps = array();
		try {
			$this->print_request( $this->valid() );
			$this->fail( 'wp_die() expected' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 403, WPStub::$die[1]['response'] );
		}
	}

	public function test_print_request_with_no_printable_order_says_so() {
		try {
			$this->print_request( $this->valid( array( 'ids' => '999' ) ) );
			$this->fail( 'wp_die() expected' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 404, WPStub::$die[1]['response'] );
		}
	}

	public function test_print_request_prints_one_slip_per_order_in_the_chosen_language() {
		$this->order( 101 );
		$this->order( 102, array( 'payment_method' => 'bacs' ) );
		$this->order( 103 );
		WPStub::$cannot_edit = array( 103 );
		$html                = $this->print_request( $this->valid( array( 'ids' => '101,102,103,555', 'lang' => 'fr' ) ) );
		$this->assertSame( 2, substr_count( $html, '<section class="slip">' ) );
		$this->assertStringContainsString( '<html lang="fr" dir="ltr">', $html );
		$this->assertStringContainsString( 'MONTANT À ENCAISSER EN ESPÈCES', $html );
		$this->assertStringContainsString( 'PAYÉ — ne rien encaisser', $html );
	}

	public function test_print_request_uses_the_setting_when_there_is_no_lang_argument() {
		$this->order( 101 );
		$html = $this->print_request( $this->valid() );
		$this->assertStringContainsString( '<html lang="ar" dir="rtl">', $html );
		WPStub::$options['codcw_settings']['slip_language'] = 'en';
		$this->assertStringContainsString( '<html lang="en" dir="ltr">', $this->print_request( $this->valid() ) );
	}

	// ------------------------------------------------------------------ buttons, bulk action, hooks

	public function test_admin_init_prints_only_for_a_print_request() {
		$this->order( 101 );
		$c = $this->controller();
		ob_start();
		$c->maybe_print();
		$this->assertSame( '', (string) ob_get_clean(), 'an ordinary admin page prints nothing' );
		$_GET = $this->valid( array( 'codcw_print_slips' => '1' ) );
		ob_start();
		$c->maybe_print();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( '<section class="slip">', $html );
	}

	public function test_admin_init_print_request_with_a_forged_nonce_dies() {
		$_GET = array( 'codcw_print_slips' => '1', '_wpnonce' => 'forged', 'ids' => '101' );
		try {
			$this->controller()->maybe_print();
			$this->fail( 'wp_die() expected' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 403, WPStub::$die[1]['response'] );
		} finally {
			$_GET = array();
		}
	}

	public function test_hooks_cover_both_order_storages() {
		$c = $this->controller();
		$c->register();
		foreach ( array( 'admin_init', 'woocommerce_admin_order_data_after_order_details' ) as $hook ) {
			$this->assertNotEmpty( WPStub::$actions[ $hook ], $hook );
		}
		foreach ( array( 'bulk_actions-edit-shop_order', 'bulk_actions-woocommerce_page_wc-orders', 'handle_bulk_actions-edit-shop_order', 'handle_bulk_actions-woocommerce_page_wc-orders' ) as $hook ) {
			$this->assertNotEmpty( WPStub::$filters[ $hook ], $hook );
		}
		$this->assertArrayNotHasKey( 'admin_post_codcw_print_slips', WPStub::$actions );
		$this->assertArrayNotHasKey( 'admin_post_nopriv_codcw_print_slips', WPStub::$actions, 'no access for logged-out visitors' );
		$this->assertArrayNotHasKey( 'wp_ajax_nopriv_codcw_print_slips', WPStub::$actions );
	}

	public function test_the_plugin_boot_registers_the_slip_controller() {
		\CodConfirm\WP\Plugin::boot();
		$this->assertNotEmpty( WPStub::$actions['admin_init'] );
	}

	public function test_bulk_action_is_added_and_leaves_the_others() {
		$actions = $this->controller()->add_bulk_action( array( 'trash' => 'Move to Trash' ) );
		$this->assertSame( 'Print packing slips', $actions['codcw_print_slips'] );
		$this->assertSame( 'Move to Trash', $actions['trash'] );
	}

	public function test_bulk_handler_returns_the_print_url_with_ids_and_nonce() {
		$url = $this->controller()->handle_bulk_action( 'https://shop.test/wp-admin/edit.php', 'codcw_print_slips', array( 101, '102', 'x', 101 ) );
		$this->assertStringStartsWith( 'https://shop.test/wp-admin/admin.php?', $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
		$this->assertSame( '1', $q['codcw_print_slips'] );
		$this->assertArrayNotHasKey( 'action', $q, 'the bulk redirect of the order list removes "action"' );
		$this->assertSame( '101,102', $q['ids'] );
		$this->assertSame( WPStub::$nonce_ok, $q['_wpnonce'] );
		$this->assertArrayNotHasKey( 'lang', $q, 'the setting decides' );
	}

	public function test_bulk_handler_ignores_other_actions_and_empty_selections() {
		$c = $this->controller();
		$this->assertSame( 'R', $c->handle_bulk_action( 'R', 'trash', array( 1 ) ) );
		$this->assertSame( 'R', $c->handle_bulk_action( 'R', 'codcw_print_slips', array() ) );
		$this->assertSame( 'R', $c->handle_bulk_action( 'R', 'codcw_print_slips', array( 'x' ) ) );
	}

	public function test_order_screen_button_links_to_a_nonce_url_in_each_language() {
		ob_start();
		$this->controller()->order_button( new WC_Order( 101 ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Print packing slip', $html );
		$this->assertSame( 4, substr_count( $html, '_wpnonce=' . WPStub::$nonce_ok ), 'main link + ar, fr, en' );
		$this->assertStringContainsString( 'lang=fr', $html );
		$this->assertStringContainsString( 'ids=101', $html );
	}

	public function test_order_screen_button_is_not_shown_without_the_capability() {
		WPStub::$caps = array();
		ob_start();
		$this->controller()->order_button( new WC_Order( 101 ) );
		$this->assertSame( '', (string) ob_get_clean() );
	}

	// ------------------------------------------------------------------ settings

	public function test_slip_language_setting_default_and_sanitising() {
		$this->assertSame( 'ar', \CodConfirm\WP\Settings::DEFAULTS['slip_language'] );
		$this->assertSame( 'fr', $this->settings->sanitize( array( 'slip_language' => 'FR' ) )['slip_language'] );
		$this->assertSame( 'ar', $this->settings->sanitize( array( 'slip_language' => 'de' ) )['slip_language'] );
		$this->assertSame( 'ar', $this->settings->sanitize( array() )['slip_language'] );
		$this->assertSame( 'ar', $this->settings->sanitize( array( 'slip_language' => array( 'x' ) ) )['slip_language'] );
	}

	public function test_settings_page_has_the_slip_language_select() {
		ob_start();
		$this->settings->render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="codcw_settings[slip_language]"', $html );
		$this->assertStringContainsString( 'Packing slip language', $html );
	}

	public function test_old_saved_settings_without_the_new_key_still_work() {
		unset( WPStub::$options['codcw_settings']['slip_language'] );
		$this->assertSame( 'ar', $this->settings->get( 'slip_language' ) );
	}
}
