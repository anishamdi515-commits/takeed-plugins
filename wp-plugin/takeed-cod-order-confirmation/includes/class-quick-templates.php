<?php
/**
 * Quick Confirm message templates (one per dialect) and the texts of the customer landing page.
 *
 * The WhatsApp message goes out in the buyer's language, whatever language the admin screen uses, so these texts
 * are not run through gettext (same approach as the packing slip strings).
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Default templates, rendering, and landing page strings.
 */
final class Quick_Templates {

	const DEFAULT_KEY = 'ar';
	const MAX_LENGTH  = 1000;

	/**
	 * Placeholders a template can use.
	 */
	const PLACEHOLDERS = array( 'first_name', 'order_number', 'total', 'items', 'store_name', 'confirm_link', 'cancel_link' );

	/**
	 * Dialects: key => label, page language (ar|fr|en), default text. All are editable in the settings.
	 *
	 * @return array<string, array{label: string, lang: string, text: string}>
	 */
	public static function defaults() {
		return array(
			'ar'   => array(
				'label' => 'العربية الفصحى',
				'lang'  => 'ar',
				'text'  => "السلام عليكم {first_name}، معكم {store_name}.\nاستلمنا طلبكم رقم {order_number} ({items}) بمبلغ {total}، والدفع عند الاستلام.\nللتأكيد اضغطوا هنا: {confirm_link}\nللإلغاء: {cancel_link}\nشكرًا لثقتكم.",
			),
			'tn'   => array(
				'label' => 'تونسي',
				'lang'  => 'ar',
				'text'  => "عسلامة {first_name}، معاك {store_name}.\nوصلتنا الكوموند متاعك نمرو {order_number} ({items}) بمبلغ {total}، والخلاص كي توصلك.\nباش تأكدها اضغط هنا: {confirm_link}\nكان تحب تلغيها: {cancel_link}\nيعطيك الصحة.",
			),
			'dz'   => array(
				'label' => 'جزائري',
				'lang'  => 'ar',
				'text'  => "السلام عليكم {first_name}، معاك {store_name}.\nوصلتنا الكوموند تاعك رقم {order_number} ({items}) بمبلغ {total}، والدفع عند الاستلام.\nباش تأكدها اضغط هنا: {confirm_link}\nإذا حبيت تلغيها: {cancel_link}\nصحا، شكرا ليك.",
			),
			'ma'   => array(
				'label' => 'مغربي',
				'lang'  => 'ar',
				'text'  => "سلام {first_name}، معاك {store_name}.\nوصل لينا الطلب ديالك رقم {order_number} ({items}) بمبلغ {total}، والأداء عند الاستلام.\nباش تأكدو كليكي هنا: {confirm_link}\nإلا بغيتي تلغيه: {cancel_link}\nشكرا ليك.",
			),
			'eg'   => array(
				'label' => 'مصري',
				'lang'  => 'ar',
				'text'  => "أهلاً {first_name}، معاك {store_name}.\nوصلنا طلبك رقم {order_number} ({items}) بإجمالي {total}، والدفع عند الاستلام.\nعشان تأكد الطلب دوس هنا: {confirm_link}\nولو عايز تلغيه: {cancel_link}\nشكراً ليك.",
			),
			'gulf' => array(
				'label' => 'خليجي',
				'lang'  => 'ar',
				'text'  => "هلا {first_name}، معك {store_name}.\nوصلنا طلبك رقم {order_number} ({items}) بمبلغ {total}، والدفع عند الاستلام.\nلتأكيد الطلب اضغط هنا: {confirm_link}\nوإذا تبي تلغيه: {cancel_link}\nيعطيك العافية.",
			),
			'fr'   => array(
				'label' => 'Français',
				'lang'  => 'fr',
				'text'  => "Bonjour {first_name}, ici {store_name}.\nNous avons bien reçu votre commande n° {order_number} ({items}) d'un montant de {total}, à payer à la livraison.\nPour la confirmer : {confirm_link}\nPour l'annuler : {cancel_link}\nMerci de votre confiance.",
			),
			'en'   => array(
				'label' => 'English',
				'lang'  => 'en',
				'text'  => "Hello {first_name}, this is {store_name}.\nWe received your order #{order_number} ({items}) for {total}, payable on delivery.\nTo confirm it: {confirm_link}\nTo cancel it: {cancel_link}\nThank you for your trust.",
			),
		);
	}

	/**
	 * Follow-up (reminder) texts, one per dialect: sent by hand from the Confirm queue to a buyer who did not press
	 * a link after the first message. Same placeholders, with fresh links.
	 *
	 * @return array<string, string>
	 */
	public static function reminders() {
		return array(
			'ar'   => "السلام عليكم {first_name}، معكم {store_name} مرة أخرى.\nطلبكم رقم {order_number} بمبلغ {total} ما زال ينتظر تأكيدكم.\nللتأكيد اضغطوا هنا: {confirm_link}\nللإلغاء: {cancel_link}",
			'tn'   => "عسلامة {first_name}، معاك {store_name} مرة أخرى.\nالكوموند متاعك نمرو {order_number} بمبلغ {total} مازالت تستنى في التأكيد متاعك.\nباش تأكدها اضغط هنا: {confirm_link}\nكان تحب تلغيها: {cancel_link}",
			'dz'   => "السلام عليكم {first_name}، معاك {store_name} مرة أخرى.\nالكوموند تاعك رقم {order_number} بمبلغ {total} مازال تستنى التأكيد تاعك.\nباش تأكدها اضغط هنا: {confirm_link}\nإذا حبيت تلغيها: {cancel_link}",
			'ma'   => "سلام {first_name}، معاك {store_name} مرة أخرى.\nالطلب ديالك رقم {order_number} بمبلغ {total} مازال كيتسنى التأكيد ديالك.\nباش تأكدو كليكي هنا: {confirm_link}\nإلا بغيتي تلغيه: {cancel_link}",
			'eg'   => "أهلاً {first_name}، معاك {store_name} تاني.\nطلبك رقم {order_number} بإجمالي {total} لسه مستني تأكيدك.\nعشان تأكد الطلب دوس هنا: {confirm_link}\nولو عايز تلغيه: {cancel_link}",
			'gulf' => "هلا {first_name}، معك {store_name} مرة ثانية.\nطلبك رقم {order_number} بمبلغ {total} للحين ينتظر تأكيدك.\nلتأكيد الطلب اضغط هنا: {confirm_link}\nوإذا تبي تلغيه: {cancel_link}",
			'fr'   => "Bonjour {first_name}, ici {store_name} à nouveau.\nVotre commande n° {order_number} d'un montant de {total} attend toujours votre confirmation.\nPour la confirmer : {confirm_link}\nPour l'annuler : {cancel_link}",
			'en'   => "Hello {first_name}, this is {store_name} again.\nYour order #{order_number} for {total} is still waiting for your confirmation.\nTo confirm it: {confirm_link}\nTo cancel it: {cancel_link}",
		);
	}

	/**
	 * Follow-up text of a dialect: the owner's edit when there is one, else the default.
	 *
	 * @param string $key       Dialect key.
	 * @param array  $overrides Saved edits (dialect key => text).
	 * @return string
	 */
	public static function reminder_text( $key, $overrides = array() ) {
		$key = self::normalize_key( $key );
		if ( is_array( $overrides ) && isset( $overrides[ $key ] ) && is_string( $overrides[ $key ] ) && '' !== trim( $overrides[ $key ] ) ) {
			return $overrides[ $key ];
		}
		return self::reminders()[ $key ];
	}

	/**
	 * Dialect keys.
	 *
	 * @return string[]
	 */
	public static function keys() {
		return array_keys( self::defaults() );
	}

	/**
	 * Valid dialect key, else the default.
	 *
	 * @param mixed $key Key.
	 * @return string
	 */
	public static function normalize_key( $key ) {
		return is_string( $key ) && isset( self::defaults()[ $key ] ) ? $key : self::DEFAULT_KEY;
	}

	/**
	 * Template text of a dialect: the owner's edit when there is one, else the default.
	 *
	 * @param string $key       Dialect key.
	 * @param array  $overrides Saved edits (dialect key => text).
	 * @return string
	 */
	public static function text( $key, $overrides = array() ) {
		$key = self::normalize_key( $key );
		if ( is_array( $overrides ) && isset( $overrides[ $key ] ) && is_string( $overrides[ $key ] ) && '' !== trim( $overrides[ $key ] ) ) {
			return $overrides[ $key ];
		}
		return self::defaults()[ $key ]['text'];
	}

	/**
	 * Fill a template. Unknown {words} are left as they are; the values are plain text (no markup).
	 *
	 * @param string   $template Template.
	 * @param string[] $vars     Placeholder => value.
	 * @return string
	 */
	public static function render( $template, array $vars ) {
		$map = array();
		foreach ( self::PLACEHOLDERS as $name ) {
			$map[ '{' . $name . '}' ] = isset( $vars[ $name ] ) ? (string) $vars[ $name ] : '';
		}
		return trim( strtr( (string) $template, $map ) );
	}

	/**
	 * Language of the customer page for a dialect.
	 *
	 * @param string $key Dialect key.
	 * @return string ar|fr|en
	 */
	public static function lang( $key ) {
		return self::defaults()[ self::normalize_key( $key ) ]['lang'];
	}

	/**
	 * Texts of the landing page, by language.
	 *
	 * @param string $lang ar|fr|en.
	 * @return array<string, string>
	 */
	public static function page( $lang ) {
		$all = array(
			'ar' => array(
				'confirm_title'     => 'تأكيد الطلب',
				'cancel_title'      => 'إلغاء الطلب',
				'order'             => 'الطلب رقم',
				'total'             => 'المبلغ',
				'confirm_button'    => 'نعم، أؤكد طلبي',
				'cancel_button'     => 'نعم، ألغِ طلبي',
				'confirmed'         => 'تم تأكيد طلبك. شكرًا لك!',
				'cancelled'         => 'تم إلغاء طلبك.',
				'already_confirmed' => 'تم تأكيد هذا الطلب من قبل.',
				'already_cancelled' => 'تم إلغاء هذا الطلب من قبل.',
				'closed'            => 'لا يمكن تغيير هذا الطلب عبر الرابط. تواصل مع المتجر.',
				'invalid'           => 'هذا الرابط غير صالح. تواصل مع المتجر.',
				'expired'           => 'انتهت صلاحية هذا الرابط. تواصل مع المتجر.',
				'busy'              => 'محاولات كثيرة. أعد المحاولة بعد قليل.',
				'preview'           => 'معاينة فقط: لن يتغير أي طلب.',
				'preview_done'      => 'هذه معاينة: لم يتغير أي طلب.',
				'thankyou_button'   => 'أؤكد طلبي الآن',
				'thankyou_text'     => 'أكّد طلبك بضغطة واحدة لنشحنه بسرعة.',
			),
			'fr' => array(
				'confirm_title'     => 'Confirmer la commande',
				'cancel_title'      => 'Annuler la commande',
				'order'             => 'Commande n°',
				'total'             => 'Montant',
				'confirm_button'    => 'Oui, je confirme ma commande',
				'cancel_button'     => 'Oui, annuler ma commande',
				'confirmed'         => 'Votre commande est confirmée. Merci !',
				'cancelled'         => 'Votre commande est annulée.',
				'already_confirmed' => 'Cette commande est déjà confirmée.',
				'already_cancelled' => 'Cette commande est déjà annulée.',
				'closed'            => 'Cette commande ne peut plus être modifiée par ce lien. Contactez la boutique.',
				'invalid'           => 'Ce lien n’est pas valide. Contactez la boutique.',
				'expired'           => 'Ce lien a expiré. Contactez la boutique.',
				'busy'              => 'Trop de tentatives. Réessayez dans un instant.',
				'preview'           => 'Aperçu seulement : aucune commande ne sera modifiée.',
				'preview_done'      => 'Ceci est un aperçu : aucune commande n’a été modifiée.',
				'thankyou_button'   => 'Confirmer ma commande maintenant',
				'thankyou_text'     => 'Confirmez votre commande en un clic pour une expédition plus rapide.',
			),
			'en' => array(
				'confirm_title'     => 'Confirm your order',
				'cancel_title'      => 'Cancel your order',
				'order'             => 'Order #',
				'total'             => 'Total',
				'confirm_button'    => 'Yes, confirm my order',
				'cancel_button'     => 'Yes, cancel my order',
				'confirmed'         => 'Your order is confirmed. Thank you!',
				'cancelled'         => 'Your order is cancelled.',
				'already_confirmed' => 'This order is already confirmed.',
				'already_cancelled' => 'This order is already cancelled.',
				'closed'            => 'This order can no longer be changed with this link. Please contact the store.',
				'invalid'           => 'This link is not valid. Please contact the store.',
				'expired'           => 'This link has expired. Please contact the store.',
				'busy'              => 'Too many attempts. Please try again in a moment.',
				'preview'           => 'Preview only: no order will be changed.',
				'preview_done'      => 'This was a preview: no order was changed.',
				'thankyou_button'   => 'Confirm my order now',
				'thankyou_text'     => 'Confirm your order in one click so we can ship it faster.',
			),
		);
		return isset( $all[ $lang ] ) ? $all[ $lang ] : $all['ar'];
	}
}
