<?php
/**
 * Texts of the COD packing slip in Arabic, French and English.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * The three string sets ship inside the plugin, so a slip prints in the chosen language on any site, whatever the
 * language of the admin and whether or not a translation pack is installed. They are not run through the
 * translation functions on purpose: a slip language that followed the admin locale would defeat the setting.
 * The admin screens (button, bulk action, setting) are translated normally.
 */
final class Slip_Strings {

	const LANGUAGES = array( 'ar', 'fr', 'en' );
	const DEFAULT   = 'ar';

	/** Slip text direction per language. */
	const DIRECTION = array(
		'ar' => 'rtl',
		'fr' => 'ltr',
		'en' => 'ltr',
	);

	/**
	 * A valid slip language code, else the default.
	 *
	 * @param mixed $lang Language code.
	 * @return string
	 */
	public static function language( $lang ) {
		$lang = is_string( $lang ) ? strtolower( trim( $lang ) ) : '';
		return in_array( $lang, self::LANGUAGES, true ) ? $lang : self::DEFAULT;
	}

	/**
	 * Text direction of a language.
	 *
	 * @param string $lang Language code.
	 * @return string rtl|ltr
	 */
	public static function direction( $lang ) {
		return self::DIRECTION[ self::language( $lang ) ];
	}

	/**
	 * All texts of a language.
	 *
	 * @param string $lang Language code.
	 * @return array<string,string|array>
	 */
	public static function get( $lang ) {
		$sets = self::sets();
		return $sets[ self::language( $lang ) ];
	}

	/**
	 * The string sets.
	 *
	 * @return array
	 */
	private static function sets() {
		return array(
			'ar' => array(
				'title'     => 'قسيمة التوصيل والتحصيل',
				'order'     => 'طلب رقم',
				'date'      => 'التاريخ',
				'customer'  => 'العميل',
				'phone'     => 'الهاتف',
				'phone_std' => 'بالصيغة الدولية',
				'address'   => 'عنوان التوصيل',
				'city'      => 'المدينة',
				'items'     => 'المنتجات',
				'qty'       => 'الكمية:',
				'note'      => 'ملاحظة العميل',
				'shipping'  => 'طريقة الشحن',
				'collect'   => 'المبلغ المطلوب تحصيله نقدًا',
				'paid'      => 'مدفوع — لا تحصّل أي مبلغ',
				'whatsapp'  => 'تأكيد واتساب',
				'none'      => '—',
				'print'     => 'طباعة',
				'states'    => array(
					''               => 'لم يُطلب',
					'pending'        => 'بانتظار ردّ العميل',
					'reminded'       => 'بانتظار ردّ العميل (أُرسل تذكير)',
					'no_reply'       => 'لم يردّ العميل',
					'confirmed'      => 'أكّد العميل الطلب (بانتظار اختيار الموعد)',
					'slot_chosen'    => 'أكّد العميل الطلب',
					'cancelled'      => 'رفض العميل الطلب — ملغى',
					'address_change' => 'طلب العميل تغيير العنوان — اتصل به قبل الشحن',
				),
				'slots'     => array(
					'morning' => 'الموعد: صباحًا (أ)',
					'evening' => 'الموعد: مساءً (ب)',
				),
			),
			'fr' => array(
				'title'     => 'Bordereau de livraison COD',
				'order'     => 'Commande n°',
				'date'      => 'Date',
				'customer'  => 'Client',
				'phone'     => 'Téléphone',
				'phone_std' => 'Format international',
				'address'   => 'Adresse de livraison',
				'city'      => 'Ville',
				'items'     => 'Articles',
				'qty'       => 'Qté :',
				'note'      => 'Note du client',
				'shipping'  => 'Mode de livraison',
				'collect'   => 'MONTANT À ENCAISSER EN ESPÈCES',
				'paid'      => 'PAYÉ — ne rien encaisser',
				'whatsapp'  => 'Confirmation WhatsApp',
				'none'      => '—',
				'print'     => 'Imprimer',
				'states'    => array(
					''               => 'Non demandée',
					'pending'        => 'En attente de la réponse du client',
					'reminded'       => 'En attente de la réponse du client (relancé)',
					'no_reply'       => 'Le client n’a pas répondu',
					'confirmed'      => 'Confirmée par le client (créneau à choisir)',
					'slot_chosen'    => 'Confirmée par le client',
					'cancelled'      => 'Refusée par le client — annulée',
					'address_change' => 'Le client veut changer l’adresse — l’appeler avant l’expédition',
				),
				'slots'     => array(
					'morning' => 'Créneau : matin (A)',
					'evening' => 'Créneau : soir (B)',
				),
			),
			'en' => array(
				'title'     => 'COD delivery slip',
				'order'     => 'Order #',
				'date'      => 'Date',
				'customer'  => 'Customer',
				'phone'     => 'Phone',
				'phone_std' => 'International format',
				'address'   => 'Delivery address',
				'city'      => 'City',
				'items'     => 'Items',
				'qty'       => 'Qty:',
				'note'      => 'Customer note',
				'shipping'  => 'Shipping method',
				'collect'   => 'AMOUNT TO COLLECT IN CASH',
				'paid'      => 'PAID — collect nothing',
				'whatsapp'  => 'WhatsApp confirmation',
				'none'      => '—',
				'print'     => 'Print',
				'states'    => array(
					''               => 'Not requested',
					'pending'        => 'Waiting for the customer’s reply',
					'reminded'       => 'Waiting for the customer’s reply (reminder sent)',
					'no_reply'       => 'The customer did not reply',
					'confirmed'      => 'Confirmed by the customer (delivery slot not chosen yet)',
					'slot_chosen'    => 'Confirmed by the customer',
					'cancelled'      => 'Refused by the customer — cancelled',
					'address_change' => 'The customer wants to change the address — call before shipping',
				),
				'slots'     => array(
					'morning' => 'Slot: morning (A)',
					'evening' => 'Slot: evening (B)',
				),
			),
		);
	}
}
