<?php
/**
 * Order events.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Puts every change of an order in the queue: created, status change, edited, refunded, trashed.
 * Works for the classic and the block checkout, the admin and the REST API, with HPOS on or off.
 */
final class Takeos_Events {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_new' ), 20, 2 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status' ), 20, 4 );
		add_action( 'woocommerce_update_order', array( __CLASS__, 'on_update' ), 20, 2 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refund' ), 20, 1 );
		add_action( 'woocommerce_trash_order', array( __CLASS__, 'on_trash' ), 20, 1 );
		add_action( 'woocommerce_untrash_order', array( __CLASS__, 'on_untrash' ), 20, 1 );
		// Legacy (posts) order storage: the Trash link of the orders list calls wp_trash_post() directly.
		add_action( 'trashed_post', array( __CLASS__, 'on_trashed_post' ), 20, 1 );
		add_action( 'untrashed_post', array( __CLASS__, 'on_untrashed_post' ), 20, 1 );
	}

	/**
	 * A new order.
	 *
	 * @param int           $order_id Order.
	 * @param WC_Order|null $order    Order.
	 */
	public static function on_new( $order_id, $order = null ) {
		self::add( $order_id, 'created', $order );
	}

	/**
	 * A status change. Leaving "checkout draft" is the moment a block checkout order is placed.
	 *
	 * @param int           $order_id Order.
	 * @param string        $from     Old status.
	 * @param string        $to       New status.
	 * @param WC_Order|null $order    Order.
	 */
	public static function on_status( $order_id, $from, $to, $order = null ) {
		if ( 'checkout-draft' === $to ) {
			return;
		}
		self::add( $order_id, 'checkout-draft' === $from ? 'created' : 'status', $order );
	}

	/**
	 * An order saved (edited in the admin, by the REST API, by another plugin).
	 *
	 * @param int           $order_id Order.
	 * @param WC_Order|null $order    Order.
	 */
	public static function on_update( $order_id, $order = null ) {
		self::add( $order_id, 'edited', $order );
	}

	/**
	 * A refund.
	 *
	 * @param int $order_id Order.
	 */
	public static function on_refund( $order_id ) {
		self::add( $order_id, 'refunded' );
	}

	/**
	 * Moved to the trash: the row stays and shows "Trash".
	 *
	 * @param int $order_id Order.
	 */
	public static function on_trash( $order_id ) {
		self::add( $order_id, 'trashed' );
	}

	/**
	 * Restored from the trash.
	 *
	 * @param int $order_id Order.
	 */
	public static function on_untrash( $order_id ) {
		self::add( $order_id, 'status' );
	}

	/**
	 * Legacy storage: a shop order post moved to the trash.
	 *
	 * @param int $post_id Post.
	 */
	public static function on_trashed_post( $post_id ) {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			self::add( $post_id, 'trashed' );
		}
	}

	/**
	 * Legacy storage: a shop order post restored.
	 *
	 * @param int $post_id Post.
	 */
	public static function on_untrashed_post( $post_id ) {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			self::add( $post_id, 'status' );
		}
	}

	/**
	 * Queues the event (checkout drafts and refunds objects are not orders of the sheet).
	 *
	 * @param int           $order_id Order.
	 * @param string        $event    Event.
	 * @param WC_Order|null $order    Order when the hook gave it.
	 */
	public static function add( $order_id, $event, $order = null ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}
		try {
			if ( ! is_object( $order ) ) {
				$order = wc_get_order( $order_id );
			}
			if ( is_object( $order ) ) {
				if ( ! is_a( $order, 'WC_Order' ) || is_a( $order, 'WC_Order_Refund' ) ) {
					return;
				}
				if ( 'checkout-draft' === $order->get_status() ) {
					return;
				}
			}
			/**
			 * Whether an order event goes to the sheet.
			 *
			 * @param bool   $send     True.
			 * @param int    $order_id Order.
			 * @param string $event    Event.
			 */
			if ( ! apply_filters( 'takeos_should_send', true, $order_id, $event ) ) {
				return;
			}
			Takeos_Queue::enqueue( $order_id, $event );
			Takeos_Scheduler::process_at( Takeos_Queue::time() + Takeos_Queue::DEBOUNCE );
		} catch ( Throwable $e ) {
			// Never break the checkout or the order screen because of the sheet.
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'Order ' . $order_id . ': ' . $e->getMessage(), array( 'source' => 'takeed-order-sheet-sync' ) );
			}
		}
	}
}
