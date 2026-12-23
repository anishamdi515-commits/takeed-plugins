<?php
/**
 * Columns and the row of one order.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * What goes in each column.
 */
final class Takeos_Columns {

	/**
	 * Column A: the key every upsert uses. Always first, cannot be removed.
	 */
	const ID = 'order_id';

	/**
	 * All columns the plugin knows, in the default order. Filter: takeos_columns (key => label).
	 *
	 * @return array<string, string>
	 */
	public static function all() {
		$columns = array(
			'order_id'        => __( 'Order ID', 'takeed-order-sheet-sync' ),
			'date'            => __( 'Date', 'takeed-order-sheet-sync' ),
			'status'          => __( 'Status', 'takeed-order-sheet-sync' ),
			'customer_name'   => __( 'Customer name', 'takeed-order-sheet-sync' ),
			'phone'           => __( 'Phone', 'takeed-order-sheet-sync' ),
			'address'         => __( 'Address', 'takeed-order-sheet-sync' ),
			'city'            => __( 'City', 'takeed-order-sheet-sync' ),
			'items'           => __( 'Items', 'takeed-order-sheet-sync' ),
			'total'           => __( 'Order total', 'takeed-order-sheet-sync' ),
			'payment_method'  => __( 'Payment method', 'takeed-order-sheet-sync' ),
			'cod_amount'      => __( 'Cash to collect', 'takeed-order-sheet-sync' ),
			'shipping_method' => __( 'Shipping method', 'takeed-order-sheet-sync' ),
			'customer_note'   => __( 'Customer note', 'takeed-order-sheet-sync' ),
			'order_url'       => __( 'Order URL', 'takeed-order-sheet-sync' ),
		);
		/**
		 * Columns that can be chosen (key => label). Add a key here and fill its value with the takeos_row filter.
		 *
		 * @param array<string, string> $columns Columns.
		 */
		$columns = (array) apply_filters( 'takeos_columns', $columns );
		// The order ID column is the upsert key: always there, always first.
		unset( $columns[ self::ID ] );
		return array( self::ID => __( 'Order ID', 'takeed-order-sheet-sync' ) ) + $columns;
	}

	/**
	 * Default selection: every built-in column.
	 *
	 * @return string[]
	 */
	public static function default_keys() {
		return array( 'order_id', 'date', 'status', 'customer_name', 'phone', 'address', 'city', 'items', 'total', 'payment_method', 'cod_amount', 'shipping_method', 'customer_note', 'order_url' );
	}

	/**
	 * Cleans a chosen list: known keys only, no duplicates, order ID first.
	 *
	 * @param mixed $keys Keys in the chosen order.
	 * @return string[]
	 */
	public static function sanitize( $keys ) {
		$known = self::all();
		$out   = array( self::ID );
		foreach ( (array) $keys as $key ) {
			$key = sanitize_key( (string) $key );
			if ( isset( $known[ $key ] ) && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * The chosen columns, in order.
	 *
	 * @return string[]
	 */
	public static function selected() {
		return self::sanitize( Takeos_Settings::get( 'columns' ) );
	}

	/**
	 * Header labels of the chosen columns.
	 *
	 * @return string[]
	 */
	public static function headers() {
		$all = self::all();
		$out = array();
		foreach ( self::selected() as $key ) {
			$out[] = $all[ $key ];
		}
		return Takeos_Cells::row( $out );
	}

	/**
	 * The row of one order, in the chosen column order, as safe text cells.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $event Event that triggered the send.
	 * @return string[]
	 */
	public static function row( $order, $event = '' ) {
		$values = self::values( $order, $event );
		/**
		 * The values of one order before they are written (key => value). Add or change values here.
		 *
		 * @param array    $values Values by column key.
		 * @param WC_Order $order  Order.
		 * @param string   $event  created, status, edited, refunded, trashed, backfill or resend.
		 */
		$values = (array) apply_filters( 'takeos_row', $values, $order, $event );
		$row    = array();
		foreach ( self::selected() as $key ) {
			$row[] = isset( $values[ $key ] ) ? $values[ $key ] : '';
		}
		$row[0] = (string) $order->get_id(); // The upsert key cannot be changed by a filter.
		return Takeos_Cells::row( $row );
	}

	/**
	 * Values of every built-in column.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $event Event.
	 * @return array<string, string>
	 */
	public static function values( $order, $event = '' ) {
		$status   = (string) $order->get_status();
		$total    = self::money( $order->get_total() );
		$shipping = $order->has_shipping_address();
		$created  = $order->get_date_created();
		$raw      = (string) $order->get_billing_phone();
		if ( '' === $raw && method_exists( $order, 'get_shipping_phone' ) ) {
			$raw = (string) $order->get_shipping_phone();
		}
		$country = (string) $order->get_billing_country();
		if ( '' === $country ) {
			$country = (string) $order->get_shipping_country();
		}
		if ( '' === $country ) {
			$country = strtok( (string) get_option( 'woocommerce_default_country', '' ), ':' );
		}
		$e164 = Takeos_Phone::to_e164( $raw, (string) $country );

		return array(
			'order_id'        => (string) $order->get_id(),
			'date'            => $created ? $created->date( 'Y-m-d H:i:s' ) : '',
			'status'          => ( 'trash' === $status || 'trashed' === $event ) ? __( 'Trash', 'takeed-order-sheet-sync' ) : wc_get_order_status_name( $status ),
			'customer_name'   => self::name( $order ),
			'phone'           => '' !== $e164 ? $e164 : $raw,
			'address'         => self::address( $order, $shipping ),
			'city'            => $shipping && '' !== (string) $order->get_shipping_city() ? (string) $order->get_shipping_city() : (string) $order->get_billing_city(),
			'items'           => self::items( $order ),
			'total'           => $total,
			'payment_method'  => (string) $order->get_payment_method_title(),
			'cod_amount'      => 'cod' === $order->get_payment_method() ? $total : self::money( 0 ),
			'shipping_method' => (string) $order->get_shipping_method(),
			'customer_note'   => (string) $order->get_customer_note(),
			'order_url'       => (string) $order->get_edit_order_url(),
		);
	}

	/**
	 * A sample row for the "Send test row" button.
	 *
	 * @return string[]
	 */
	public static function test_row() {
		$sample = array(
			'order_id'        => 'TEST',
			'date'            => current_time( 'mysql' ),
			'status'          => __( 'Test row: you can delete it', 'takeed-order-sheet-sync' ),
			'customer_name'   => 'Takeed',
			'phone'           => '+21620123456',
			'address'         => '1 Rue Test',
			'city'            => 'Tunis',
			'items'           => 'Test × 1',
			'total'           => self::money( 10 ),
			'payment_method'  => __( 'Cash on delivery', 'takeed-order-sheet-sync' ),
			'cod_amount'      => self::money( 10 ),
			'shipping_method' => '',
			'customer_note'   => '',
			'order_url'       => admin_url( 'admin.php?page=wc-orders' ),
		);
		$row    = array();
		foreach ( self::selected() as $key ) {
			$row[] = isset( $sample[ $key ] ) ? $sample[ $key ] : '';
		}
		return Takeos_Cells::row( $row );
	}

	/**
	 * Customer name: billing, else shipping, else the company.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function name( $order ) {
		$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( '' === $name ) {
			$name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
		}
		if ( '' === $name ) {
			$name = (string) $order->get_billing_company();
		}
		return $name;
	}

	/**
	 * Delivery address on one line: the shipping address when there is one, else the billing address.
	 *
	 * @param WC_Order $order    Order.
	 * @param bool     $shipping Whether the order has a shipping address.
	 * @return string
	 */
	private static function address( $order, $shipping ) {
		$type  = $shipping ? 'shipping' : 'billing';
		$parts = array(
			$order->{"get_{$type}_address_1"}(),
			$order->{"get_{$type}_address_2"}(),
			$order->{"get_{$type}_state"}(),
			$order->{"get_{$type}_postcode"}(),
		);
		return implode( ', ', array_filter( array_map( 'trim', array_map( 'strval', $parts ) ), 'strlen' ) );
	}

	/**
	 * "Name × quantity", one item per line.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function items( $order ) {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$lines[] = $item->get_name() . ' × ' . $item->get_quantity();
		}
		return implode( "\n", $lines );
	}

	/**
	 * Amount with the shop's decimals, dot as separator.
	 *
	 * @param mixed $amount Amount.
	 * @return string
	 */
	private static function money( $amount ) {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		return number_format( (float) $amount, (int) $decimals, '.', '' );
	}
}
