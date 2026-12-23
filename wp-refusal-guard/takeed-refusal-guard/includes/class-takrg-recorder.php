<?php
/**
 * "Refused at delivery" order status and the refusal recorder.
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the status and stores a refusal record when an order enters a counted status.
 */
final class TAKRG_Recorder {

	const STATUS = 'takeed-refused';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_status' ) );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'add_status' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 10, 4 );
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'takrg_signal', array( __CLASS__, 'on_signal' ), 10, 4 );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_actions' ) );
		add_action( 'woocommerce_order_action_takrg_mark_refused', array( __CLASS__, 'action_mark_refused' ) );
		add_action( 'woocommerce_order_action_takrg_clear_refusal', array( __CLASS__, 'action_clear_refusal' ) );
	}

	/**
	 * Registers the post status (used by the legacy orders screen).
	 */
	public static function register_status() {
		register_post_status(
			'wc-' . self::STATUS,
			array(
				'label'                     => _x( 'Refused at delivery', 'Order status', 'takeed-refusal-guard' ),
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: number of orders. */
				'label_count'               => _n_noop( 'Refused at delivery <span class="count">(%s)</span>', 'Refused at delivery <span class="count">(%s)</span>', 'takeed-refusal-guard' ),
			)
		);
	}

	/**
	 * Adds the status to WooCommerce.
	 *
	 * @param array $statuses Order statuses.
	 * @return array
	 */
	public static function add_status( $statuses ) {
		$statuses[ 'wc-' . self::STATUS ] = _x( 'Refused at delivery', 'Order status', 'takeed-refusal-guard' );
		return $statuses;
	}

	/**
	 * Bulk action in the orders list.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		$actions[ 'mark_' . self::STATUS ] = __( 'Change status to refused at delivery', 'takeed-refusal-guard' );
		return $actions;
	}

	/**
	 * Handles the bulk action.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Bulk action.
	 * @param array  $ids      Selected order ids.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( 'mark_' . self::STATUS !== $action || ! current_user_can( TAKRG_Admin::CAP ) ) {
			return $redirect;
		}
		foreach ( (array) $ids as $id ) {
			$order = wc_get_order( absint( $id ) );
			if ( $order ) {
				$order->update_status( self::STATUS, __( 'Marked as refused at delivery.', 'takeed-refusal-guard' ) );
			}
		}
		return $redirect;
	}

	/**
	 * Entries of the "Order actions" box on the order screen (legacy and HPOS).
	 *
	 * @param array $actions Order actions.
	 * @return array
	 */
	public static function order_actions( $actions ) {
		$actions['takrg_mark_refused']  = __( 'Mark as refused at delivery', 'takeed-refusal-guard' );
		$actions['takrg_clear_refusal'] = __( 'Clear the refusal record of this order', 'takeed-refusal-guard' );
		return $actions;
	}

	/**
	 * Order action: set the refused status.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function action_mark_refused( $order ) {
		if ( $order && current_user_can( TAKRG_Admin::CAP ) ) {
			$order->update_status( self::STATUS, __( 'Marked as refused at delivery.', 'takeed-refusal-guard' ) );
		}
	}

	/**
	 * Order action: forget this order's refusal (it was a mistake).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function action_clear_refusal( $order ) {
		if ( $order && current_user_can( TAKRG_Admin::CAP ) ) {
			TAKRG_Store::remove_for_order( $order->get_id() );
			TAKRG_Checkout::reset_cache();
			$order->add_order_note( __( 'Refusal record cleared.', 'takeed-refusal-guard' ) );
		}
	}

	/**
	 * Country used to read a number typed without a country code: the order's own billing country when we
	 * support it, else the configured default.
	 *
	 * @param string $country ISO code from the order or the checkout form.
	 * @return string
	 */
	public static function country_for( $country ) {
		$country = strtoupper( (string) $country );
		return isset( TAKRG_Phone::COUNTRIES[ $country ] ) ? $country : (string) TAKRG_Settings::get( 'default_country' );
	}

	/**
	 * Normalised identity of an order: array( phone, email ).
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	public static function identity( $order ) {
		return array(
			TAKRG_Phone::normalize( $order->get_billing_phone(), self::country_for( $order->get_billing_country() ) ),
			TAKRG_Phone::normalize_email( $order->get_billing_email() ),
		);
	}

	/**
	 * Order status changed: add or remove the record.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Old status (no prefix).
	 * @param string   $to       New status (no prefix).
	 * @param WC_Order $order    Order.
	 */
	public static function on_status_changed( $order_id, $from, $to, $order ) {
		$counted = TAKRG_Settings::counted_statuses();
		if ( in_array( $to, $counted, true ) ) {
			list( $phone, $email ) = self::identity( $order );
			if ( TAKRG_Store::add( $phone, $email, $order_id, 'order' ) ) {
				$order->add_order_note( __( 'Refusal recorded by Takeed Refusal Guard.', 'takeed-refusal-guard' ) );
			}
		} elseif ( in_array( $from, $counted, true ) ) {
			TAKRG_Store::remove_for_order( $order_id );
		}
	}

	/**
	 * Signal from another plugin (for example Takeed confirmation): do_action( 'takrg_signal', $phone, $email, $order_id, 'takeed' ).
	 *
	 * @param string $phone    Phone as typed.
	 * @param string $email    E-mail.
	 * @param int    $order_id Order id or 0.
	 * @param string $source   Short source key.
	 */
	public static function on_signal( $phone = '', $email = '', $order_id = 0, $source = 'api' ) {
		TAKRG_Store::add( TAKRG_Phone::normalize( $phone, (string) TAKRG_Settings::get( 'default_country' ) ), $email, $order_id, $source );
	}
}
