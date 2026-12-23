<?php
/**
 * Builds the data of one COD packing slip from an order.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

use CodConfirm\Core\Phone;

defined( 'ABSPATH' ) || exit;

/**
 * Order -> plain (not escaped) slip fields. Escaping happens where the slip is printed (Slip_Renderer).
 */
final class Slip {

	/**
	 * Slip fields of an order.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $lang  ar|fr|en.
	 * @return array{
	 *   number: string, date: string, store: string, name: string, phone: string, phone_intl: string,
	 *   address: string[], city: string, items: array<int,array{name:string,qty:string}>, note: string,
	 *   shipping: string, is_cod: bool, amount: string, currency: string, whatsapp: string, lang: string
	 * }
	 */
	public static function build( $order, $lang ) {
		$lang     = Slip_Strings::language( $lang );
		$text     = Slip_Strings::get( $lang );
		$use_ship = '' !== trim( (string) $order->get_shipping_address_1() );
		$prefix   = $use_ship ? 'shipping' : 'billing';

		$name = trim( (string) ( $use_ship ? $order->get_formatted_shipping_full_name() : $order->get_formatted_billing_full_name() ) );
		if ( '' === $name ) {
			$name = trim( (string) $order->get_formatted_billing_full_name() );
		}

		$phone = trim( (string) $order->get_billing_phone() );
		if ( '' === $phone && method_exists( $order, 'get_shipping_phone' ) ) {
			$phone = trim( (string) $order->get_shipping_phone() );
		}

		$line1    = trim( (string) $order->{ 'get_' . $prefix . '_address_1' }() );
		$line2    = trim( (string) $order->{ 'get_' . $prefix . '_address_2' }() );
		$postcode = trim( (string) $order->{ 'get_' . $prefix . '_postcode' }() );
		$city     = trim( (string) $order->{ 'get_' . $prefix . '_city' }() );
		$address  = array_values( array_filter( array( $line1, $line2, trim( $postcode . ' ' . $city ) ), 'strlen' ) );

		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'name' => trim( (string) $item->get_name() ),
				'qty'  => (string) (int) $item->get_quantity(),
			);
		}

		$is_cod = 'cod' === $order->get_payment_method();

		$created = $order->get_date_created();

		return array(
			'number'     => (string) $order->get_order_number(),
			// Western digits whatever the site language: date() is not localised.
			'date'       => $created ? (string) $created->date( 'Y-m-d H:i' ) : '',
			'store'      => (string) get_bloginfo( 'name' ),
			'name'       => $name,
			'phone'      => $phone,
			'phone_intl' => self::international( $phone, $order, $use_ship ),
			'address'    => $address,
			'city'       => $city,
			'items'      => $items,
			'note'       => trim( (string) $order->get_customer_note() ),
			'shipping'   => trim( (string) $order->get_shipping_method() ),
			'is_cod'     => $is_cod,
			'amount'     => self::amount( $order->get_total() ),
			'currency'   => (string) $order->get_currency(),
			'whatsapp'   => self::whatsapp_status( $order, $text ),
			'lang'       => $lang,
		);
	}

	/**
	 * The amount with the store's number of decimals, Western digits, "." as the decimal mark, no thousands mark.
	 *
	 * @param mixed $total Order total.
	 * @return string
	 */
	public static function amount( $total ) {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		return number_format( (float) $total, max( 0, $decimals ), '.', '' );
	}

	/**
	 * The phone in international form ("+21620123456"), only when the plugin's own normaliser accepts it and it
	 * differs from what was typed.
	 *
	 * @param string    $typed   Phone as typed.
	 * @param \WC_Order $order   Order.
	 * @param bool      $shipped Whether the shipping address is used.
	 * @return string
	 */
	private static function international( $typed, $order, $shipped ) {
		if ( '' === $typed ) {
			return '';
		}
		$country = (string) ( $shipped ? $order->get_shipping_country() : $order->get_billing_country() );
		if ( '' === $country ) {
			$country = (string) $order->get_billing_country();
		}
		$digits = Phone::normalize( $typed, self::calling_code( $country ) );
		if ( '' === $digits ) {
			return '';
		}
		$intl = '+' . $digits;
		return $typed === $intl ? '' : $intl;
	}

	/**
	 * Country calling code ("216"), '' when unknown.
	 *
	 * @param string $country ISO country code.
	 * @return string
	 */
	private static function calling_code( $country ) {
		if ( '' === $country || ! function_exists( 'WC' ) || ! WC()->countries ) {
			return '';
		}
		$code = WC()->countries->get_country_calling_code( $country );
		return is_array( $code ) ? (string) reset( $code ) : (string) $code;
	}

	/**
	 * The WhatsApp confirmation state, read from the order meta the plugin already writes (Order_Flow).
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $text  Slip texts.
	 * @return string
	 */
	private static function whatsapp_status( $order, array $text ) {
		$state = (string) $order->get_meta( Order_Flow::META_STATE );
		if ( ! isset( $text['states'][ $state ] ) ) {
			$state = '';
		}
		$label = $text['states'][ $state ];
		if ( 'slot_chosen' === $state ) {
			$slot = (string) $order->get_meta( Order_Flow::META_SLOT );
			if ( isset( $text['slots'][ $slot ] ) ) {
				$label .= ' — ' . $text['slots'][ $slot ];
			}
		}
		return $label;
	}
}
