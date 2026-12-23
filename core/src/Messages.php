<?php
/**
 * Free-text WhatsApp messages sent to the buyer inside the 24-hour reply window.
 *
 * The first message and the reminder are Meta-approved templates (written by the store owner in
 * WhatsApp Manager). These short follow-ups are plain text in Arabic, French or English.
 *
 * @package CodConfirm\Core
 */

namespace CodConfirm\Core;

/**
 * Buyer-facing texts per language.
 */
final class Messages {

	const LANGUAGES = array( 'ar', 'fr', 'en' );

	/** Right-to-left mark: keeps Arabic lines right-aligned even when they start with a digit or a Latin letter. */
	const RLM = "\u{200F}";

	const TEXTS = array(
		'ask_slot'      => array(
			'ar' => "شكراً، تم تأكيد طلبك {order}.\nمتى تفضّل التوصيل؟\nأرسل أ = صباحاً\nأرسل ب = مساءً",
			'fr' => "Merci, votre commande {order} est confirmée.\nQuand préférez-vous la livraison ?\nEnvoyez A = matin\nEnvoyez B = soir",
			'en' => "Thank you, your order {order} is confirmed.\nWhen do you prefer delivery?\nSend A = morning\nSend B = evening",
		),
		'slot_saved'    => array(
			'ar' => 'تم. سيصلك الطلب {order} {slot}. شكراً لك!',
			'fr' => 'C’est noté. La commande {order} sera livrée {slot}. Merci !',
			'en' => 'Done. Order {order} will be delivered {slot}. Thank you!',
		),
		'cancelled'     => array(
			'ar' => 'تم إلغاء طلبك {order}.',
			'fr' => 'Votre commande {order} est annulée.',
			'en' => 'Your order {order} has been cancelled.',
		),
		'address'       => array(
			'ar' => 'تم استلام طلب تغيير العنوان للطلب {order}. سيتواصل معك البائع قريباً.',
			'fr' => 'Demande de changement d’adresse reçue pour la commande {order}. Le vendeur va vous contacter.',
			'en' => 'Address change request received for order {order}. The seller will contact you soon.',
		),
		'reprompt_menu' => array(
			'ar' => "الرجاء الرد برقم واحد فقط:\n1 = تأكيد الطلب\n2 = إلغاء الطلب\n3 = تغيير العنوان",
			'fr' => "Merci de répondre par un seul chiffre :\n1 = confirmer\n2 = annuler\n3 = changer l’adresse",
			'en' => "Please reply with one number:\n1 = confirm\n2 = cancel\n3 = change address",
		),
		'reprompt_slot' => array(
			'ar' => "الرجاء الرد بحرف واحد:\nأ = صباحاً\nب = مساءً",
			'fr' => "Merci de répondre par une lettre :\nA = matin\nB = soir",
			'en' => "Please reply with one letter:\nA = morning\nB = evening",
		),
	);

	const SLOTS = array(
		ReplyParser::MORNING => array(
			'ar' => 'صباحاً',
			'fr' => 'le matin',
			'en' => 'in the morning',
		),
		ReplyParser::EVENING => array(
			'ar' => 'مساءً',
			'fr' => 'le soir',
			'en' => 'in the evening',
		),
	);

	/**
	 * Supported language code, falling back to English.
	 *
	 * @param string $lang Language code (ar, fr, en).
	 * @return string
	 */
	public static function language( $lang ) {
		return in_array( $lang, self::LANGUAGES, true ) ? $lang : 'en';
	}

	/**
	 * A message with {placeholders} filled in. Arabic messages get an RLM at the start of every line.
	 *
	 * @param string               $key  Message key (see TEXTS).
	 * @param string               $lang ar, fr or en.
	 * @param array<string,string> $vars Placeholder values, e.g. array( 'order' => '#1234' ).
	 * @return string Empty string for an unknown key.
	 */
	public static function get( $key, $lang, array $vars = array() ) {
		if ( ! isset( self::TEXTS[ $key ] ) ) {
			return '';
		}
		$lang = self::language( $lang );
		$text = self::TEXTS[ $key ][ $lang ];
		foreach ( $vars as $name => $value ) {
			$text = str_replace( '{' . $name . '}', (string) $value, $text );
		}
		if ( 'ar' === $lang ) {
			$text = self::RLM . str_replace( "\n", "\n" . self::RLM, $text );
		}
		return $text;
	}

	/**
	 * Human label of a slot in a language.
	 *
	 * @param string $slot ReplyParser::MORNING or ::EVENING.
	 * @param string $lang ar, fr or en.
	 * @return string Empty string for an unknown slot.
	 */
	public static function slot_label( $slot, $lang ) {
		if ( ! isset( self::SLOTS[ $slot ] ) ) {
			return '';
		}
		return self::SLOTS[ $slot ][ self::language( $lang ) ];
	}
}
