<?php
/**
 * New COD order → template; buyer replies → state machine → order updates.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

use CodConfirm\Core\Action;
use CodConfirm\Core\Messages;
use CodConfirm\Core\OrderState;
use CodConfirm\Core\Phone;
use CodConfirm\Core\StateMachine;
use CodConfirm\Core\Transition;

defined( 'ABSPATH' ) || exit;

/**
 * Order side of the flow. State lives in order meta (works with HPOS and the posts table).
 */
class Order_Flow {

	const META_STATE       = '_codcw_state';
	const META_PHONE       = '_codcw_phone';
	const META_SENT_AT     = '_codcw_sent_at';
	const META_REMINDED_AT = '_codcw_reminded_at';
	const META_WAMID       = '_codcw_wamid';
	const META_SLOT        = '_codcw_slot';
	const META_HELP_SENT   = '_codcw_help_sent';
	const META_REASKED     = '_codcw_slot_reasked';
	const META_FWD_PENDING = '_codcw_fwd_pending';   // Forwarded messages not e-mailed yet.
	const META_FWD_WAITING = '_codcw_fwd_waiting';   // '1' while META_FWD_PENDING is not empty (for the cron query).
	const META_FWD_MAILED  = '_codcw_fwd_mailed_at'; // Time of the last forward e-mail.
	const META_FWD_LOG     = '_codcw_fwd_log';       // array( array( time, text ), … ) of the last 24 hours, for the daily summary.
	const META_FWD_LAST    = '_codcw_fwd_last';      // Time of the last forwarded message (daily summary query).
	const META_MODE        = '_codcw_mode';          // 'quick' (wa.me button) or 'thankyou' when the order was not confirmed by the Cloud API; empty = Auto mode.
	const META_SENT_BY     = '_codcw_sent_by';       // User ID of the admin who clicked the WhatsApp button (Quick mode).
	const META_QC_SKIPPED  = '_codcw_qc_skipped';    // Time the order was skipped in the Confirm queue (it goes to the back).

	/** At most one forward e-mail per order per this many seconds. Order notes stay immediate. */
	const FORWARD_MAIL_GAP = HOUR_IN_SECONDS;

	/** WooCommerce statuses after which a reply no longer belongs to an open order (shipped or closed). */
	const CLOSED_STATUSES = array( 'completed', 'cancelled', 'refunded' );

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * WhatsApp client.
	 *
	 * @var WhatsApp_Client
	 */
	private $client;

	/**
	 * State machine.
	 *
	 * @var StateMachine
	 */
	private $machine;

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Settings.
	 * @param WhatsApp_Client $client   Client.
	 */
	public function __construct( Settings $settings, WhatsApp_Client $client ) {
		$this->settings = $settings;
		$this->client   = $client;
		$this->machine  = new StateMachine();
	}

	/**
	 * Hook new orders (classic checkout and block checkout).
	 */
	public function register() {
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_classic_checkout' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'maybe_send_confirmation' ), 20, 1 );
	}

	/**
	 * Classic checkout hook adapter.
	 *
	 * @param int       $order_id Order ID.
	 * @param array     $posted   Posted data (unused).
	 * @param \WC_Order $order    Order.
	 */
	public function on_classic_checkout( $order_id, $posted = array(), $order = null ) {
		$order = $order ? $order : wc_get_order( $order_id );
		if ( $order ) {
			$this->maybe_send_confirmation( $order );
		}
	}

	/**
	 * Send the confirmation template for a new cash-on-delivery order (once).
	 *
	 * @param \WC_Order $order Order.
	 * @return bool Whether the template was sent.
	 */
	public function maybe_send_confirmation( $order ) {
		if ( ! $order || 'cod' !== $order->get_payment_method() || '' !== (string) $order->get_meta( self::META_STATE ) ) {
			return false;
		}
		if ( ! $this->settings->can_send() ) {
			return false;
		}
		$phone = Phone::normalize( $order->get_billing_phone(), $this->calling_code( $order->get_billing_country() ) );
		if ( '' === $phone ) {
			$order->add_order_note( __( 'WhatsApp confirmation not sent: the billing phone number is not valid.', 'takeed-cod-order-confirmation' ) );
			return false;
		}
		$result = $this->client->send_template(
			$phone,
			$this->settings->get( 'template_confirm' ),
			array(
				$order->get_billing_first_name(),
				$order->get_order_number(),
				$order->get_total() . ' ' . $order->get_currency(),
			)
		);
		if ( ! $result['ok'] ) {
			/* translators: %s: error message returned by the WhatsApp API. */
			$order->add_order_note( sprintf( __( 'WhatsApp confirmation could not be sent: %s', 'takeed-cod-order-confirmation' ), $result['error'] ) );
			return false;
		}
		$order->update_meta_data( self::META_STATE, OrderState::PENDING );
		$order->update_meta_data( self::META_PHONE, $phone );
		$order->update_meta_data( self::META_SENT_AT, time() );
		$order->update_meta_data( self::META_WAMID, $result['id'] );
		$order->add_order_note( __( 'WhatsApp confirmation request sent to the buyer.', 'takeed-cod-order-confirmation' ) );
		$order->save();
		return true;
	}

	/**
	 * Handle one buyer message from the webhook.
	 *
	 * @param array $message One item of CodConfirm\Core\Webhook::messages().
	 * @return bool Whether the message matched an order.
	 */
	public function handle_message( array $message ) {
		$order = $this->find_order( $message['from'], $message['context_id'] );
		if ( ! $order || ! $this->is_open( $order ) ) {
			return false;
		}
		$state = (string) $order->get_meta( self::META_STATE );
		$t     = $this->machine->on_reply( $state, $message['text'], '' !== (string) $order->get_meta( self::META_HELP_SENT ), '' !== (string) $order->get_meta( self::META_REASKED ) );
		$this->apply_transition( $order, $t, $message['text'], true );
		return true;
	}

	/**
	 * Apply a state-machine transition to an order: state, notes, status changes, e-mails and the confirmed hook.
	 * One code path for the WhatsApp Cloud API reply and for the Quick Confirm link, so both end in the same state with
	 * the same notes and hooks (Refusal Guard, daily summary and Meta Signal see no difference).
	 *
	 * @param \WC_Order  $order Order.
	 * @param Transition $t     Transition from StateMachine::on_reply().
	 * @param string     $text  What the buyer wrote (a link click is "1" or "2").
	 * @param bool       $send  Whether to answer the buyer over the WhatsApp Cloud API (false for link clicks: nothing is sent).
	 * @param string     $extra Extra order note, added before the order is saved and the confirmed hook fires.
	 */
	private function apply_transition( $order, $t, $text, $send, $extra = '' ) {
		$lang      = $this->settings->get( 'language' );
		$vars      = array( 'order' => $order->get_order_number() );
		$phone     = (string) $order->get_meta( self::META_PHONE );
		$confirmed = false;
		if ( $t->changed() ) {
			$order->update_meta_data( self::META_STATE, $t->to );
		}

		foreach ( $t->actions as $action ) {
			switch ( $action ) {
				case Action::ASK_SLOT:
					$confirmed = true;
					$order->add_order_note( __( 'Buyer confirmed the order on WhatsApp.', 'takeed-cod-order-confirmation' ) );
					$this->say( $send, $phone, Messages::get( 'ask_slot', $lang, $vars ) );
					break;
				case Action::SAVE_SLOT:
					$order->update_meta_data( self::META_SLOT, $t->slot );
					/* translators: %s: delivery slot (morning or evening). */
					$order->add_order_note( sprintf( __( 'Buyer chose delivery slot: %s.', 'takeed-cod-order-confirmation' ), self::slot_name( $t->slot ) ) );
					$this->say( $send, $phone, Messages::get( 'slot_saved', $lang, $vars + array( 'slot' => Messages::slot_label( $t->slot, $lang ) ) ) );
					break;
				case Action::CANCEL_ORDER:
					$order->update_status( 'cancelled', __( 'Buyer cancelled the order on WhatsApp.', 'takeed-cod-order-confirmation' ) );
					$this->say( $send, $phone, Messages::get( 'cancelled', $lang, $vars ) );
					break;
				case Action::NOTIFY_SELLER_ADDRESS:
					$order->update_status( 'on-hold', __( 'Buyer asked to change the delivery address on WhatsApp. Call the buyer before shipping.', 'takeed-cod-order-confirmation' ) );
					$this->say( $send, $phone, Messages::get( 'address', $lang, $vars ) );
					$this->notify_seller_address( $order, $phone );
					break;
				case Action::REPROMPT_MENU:
					$order->update_meta_data( self::META_HELP_SENT, 1 );
					$this->say( $send, $phone, Messages::get( 'reprompt_menu', $lang ) );
					break;
				case Action::REPROMPT_SLOT:
					$order->update_meta_data( self::META_REASKED, 1 );
					$this->say( $send, $phone, Messages::get( 'reprompt_slot', $lang ) );
					break;
				case Action::FORWARD_TO_SELLER:
					$text = sanitize_text_field( $text );
					/* translators: %s: what the buyer wrote, or [voice] / [image] / [sticker] for media. */
					$order->add_order_note( sprintf( __( 'Buyer wrote on WhatsApp: %s', 'takeed-cod-order-confirmation' ), $text ) );
					$this->queue_forward( $order, $text, time() );
					break;
				case Action::NOTIFY_SELLER_CANCEL:
					$this->notify_seller_cancel( $order, $phone );
					break;
			}
		}
		if ( '' !== $extra ) {
			$order->add_order_note( $extra );
		}
		$order->save();
		if ( $confirmed ) {
			/**
			 * The buyer confirmed the order with a WhatsApp reply (pending / reminded / no reply → confirmed).
			 * Fires once per transition, after the order was saved. The Meta Signal module listens to it.
			 *
			 * @param \WC_Order $order Order.
			 */
			do_action( 'codcw_order_confirmed', $order );
		}
	}

	/**
	 * Answer the buyer over the Cloud API, unless the change came from a link click.
	 *
	 * @param bool   $send  Whether to send.
	 * @param string $phone Buyer phone.
	 * @param string $text  Message.
	 */
	private function say( $send, $phone, $text ) {
		if ( $send ) {
			$this->client->send_text( $phone, $text );
		}
	}

	/**
	 * Confirm or cancel an order from a signed Quick Confirm link (only ever called for a POST).
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $action confirm|cancel.
	 * @return string confirmed|cancelled|already_confirmed|already_cancelled|closed
	 */
	public function apply_link_action( $order, $action ) {
		$state  = (string) $order->get_meta( self::META_STATE );
		$cancel = Quick_Token::CANCEL === $action;
		if ( OrderState::CANCELLED === $state || 'cancelled' === $order->get_status() ) {
			return 'already_cancelled';
		}
		if ( in_array( $order->get_status(), self::CLOSED_STATUSES, true ) || 'cod' !== $order->get_payment_method() ) {
			return 'closed';
		}
		if ( '' === $state ) {
			// Link used without a WhatsApp message first (thank-you button): the order is waiting for an answer.
			$state = OrderState::PENDING;
			$order->update_meta_data( self::META_STATE, $state );
		}
		if ( ! OrderState::is_valid( $state ) || OrderState::is_final( $state ) ) {
			return 'closed';
		}
		$t = $this->machine->on_reply( $state, $cancel ? '2' : '1', true, true );
		if ( ! $t->changed() ) {
			// Same answer twice: nothing to do (idempotent).
			return $cancel ? 'closed' : 'already_confirmed';
		}
		$this->apply_transition(
			$order,
			$t,
			$cancel ? '2' : '1',
			false,
			$cancel ? __( 'Cancelled by customer via Quick Confirm link.', 'takeed-cod-order-confirmation' ) : __( 'Confirmed by customer via Quick Confirm link.', 'takeed-cod-order-confirmation' )
		);
		return $cancel ? 'cancelled' : 'confirmed';
	}

	/**
	 * Find the order a reply belongs to: by the replied-to message ID first, else the newest open order of that phone.
	 *
	 * @param string $phone      Sender phone (digits).
	 * @param string $context_id ID of the message the buyer replied to, if any.
	 * @return \WC_Order|null
	 */
	public function find_order( $phone, $context_id ) {
		// Order queries use the top-level meta_* arguments: WooCommerce's legacy (posts) order store ignores
		// `meta_query` (9.2+ logs it as "not supported"), HPOS accepts both. Same in Scheduler.
		if ( '' !== (string) $context_id ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 1,
					'meta_key'   => self::META_WAMID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $context_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
			if ( $orders ) {
				return $orders[0];
			}
		}
		if ( '' === (string) $phone ) {
			return null;
		}
		$orders = wc_get_orders(
			array(
				'limit'      => 20,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_key'   => self::META_PHONE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $phone, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		foreach ( $orders as $order ) {
			if ( $this->is_open( $order ) ) {
				return $order;
			}
		}
		return null;
	}

	/**
	 * Whether the order still takes buyer replies: a known, non-final state, and not shipped or closed in WooCommerce.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private function is_open( $order ) {
		$state = (string) $order->get_meta( self::META_STATE );
		return OrderState::is_valid( $state ) && ! OrderState::is_final( $state ) && ! in_array( $order->get_status(), self::CLOSED_STATUSES, true );
	}

	/**
	 * Email the seller (site admin email) about an address change request.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $phone Buyer phone.
	 */
	private function notify_seller_address( $order, $phone ) {
		/* translators: %s: order number. */
		$subject = sprintf( __( 'Order %s: the buyer wants to change the delivery address', 'takeed-cod-order-confirmation' ), $order->get_order_number() );
		$body    = sprintf(
			/* translators: 1: order number, 2: buyer phone, 3: link to the order. */
			__( "The buyer of order %1\$s replied 3 on WhatsApp (change address).\nCall them: +%2\$s\nOrder: %3\$s\nThe order is on hold until you update it.", 'takeed-cod-order-confirmation' ),
			$order->get_order_number(),
			$phone,
			$order->get_edit_order_url()
		);
		wp_mail( get_option( 'admin_email' ), $subject, $body );
	}

	/**
	 * Keep a forwarded message for the seller's e-mail and the daily summary, then e-mail it if the
	 * order is not inside its 1-hour gap.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $text  Forwarded text.
	 * @param int       $now   Current time.
	 */
	private function queue_forward( $order, $text, $now ) {
		$pending   = self::meta_array( $order, self::META_FWD_PENDING );
		$pending[] = $text;
		$order->update_meta_data( self::META_FWD_PENDING, $pending );
		$order->update_meta_data( self::META_FWD_WAITING, '1' );
		$log = array();
		foreach ( self::meta_array( $order, self::META_FWD_LOG ) as $entry ) {
			if ( (int) $entry[0] > $now - DAY_IN_SECONDS ) {
				$log[] = $entry;
			}
		}
		$log[] = array( $now, $text );
		$order->update_meta_data( self::META_FWD_LOG, $log );
		$order->update_meta_data( self::META_FWD_LAST, $now );
		$this->flush_forwards( $order, $now );
	}

	/**
	 * E-mail the seller the forwarded messages that are waiting, unless this order already got a forward
	 * e-mail less than an hour ago. Called on each forward and by the 15-minute cron. Does not save the order.
	 *
	 * @param \WC_Order $order Order.
	 * @param int       $now   Current time.
	 * @return bool Whether an e-mail was sent.
	 */
	public function flush_forwards( $order, $now ) {
		$pending = self::meta_array( $order, self::META_FWD_PENDING );
		$last    = (int) $order->get_meta( self::META_FWD_MAILED );
		if ( ! $pending || ( $last && $now - $last < self::FORWARD_MAIL_GAP ) ) {
			return false;
		}
		/* translators: %s: order number. */
		$subject = sprintf( __( 'Order %s: WhatsApp messages from the buyer', 'takeed-cod-order-confirmation' ), $order->get_order_number() );
		$body    = sprintf(
			/* translators: 1: order number, 2: the buyer's messages, one per line, 3: buyer phone, 4: link to the order. */
			__( "The buyer of order %1\$s wrote on WhatsApp:\n%2\$s\nBuyer: +%3\$s\nOrder: %4\$s", 'takeed-cod-order-confirmation' ),
			$order->get_order_number(),
			'- ' . implode( "\n- ", $pending ),
			(string) $order->get_meta( self::META_PHONE ),
			$order->get_edit_order_url()
		);
		wp_mail( get_option( 'admin_email' ), $subject, $body );
		$order->update_meta_data( self::META_FWD_PENDING, array() );
		$order->update_meta_data( self::META_FWD_WAITING, '0' );
		$order->update_meta_data( self::META_FWD_MAILED, $now );
		return true;
	}

	/**
	 * Order meta that holds an array ('' when absent).
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $key   Meta key.
	 * @return array
	 */
	public static function meta_array( $order, $key ) {
		$v = $order->get_meta( $key );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * Email the seller (site admin email) when the buyer cancels after confirming.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $phone Buyer phone.
	 */
	private function notify_seller_cancel( $order, $phone ) {
		/* translators: %s: order number. */
		$subject = sprintf( __( 'Order %s: the buyer cancelled after confirming', 'takeed-cod-order-confirmation' ), $order->get_order_number() );
		$body    = sprintf(
			/* translators: 1: order number, 2: buyer phone, 3: link to the order. */
			__( "The buyer of order %1\$s had confirmed, then replied 2 on WhatsApp (cancel).\nThe order is now cancelled: do not ship it.\nBuyer: +%2\$s\nOrder: %3\$s", 'takeed-cod-order-confirmation' ),
			$order->get_order_number(),
			$phone,
			$order->get_edit_order_url()
		);
		wp_mail( get_option( 'admin_email' ), $subject, $body );
	}

	/**
	 * Translated slot name for notes and emails.
	 *
	 * @param string $slot morning|evening.
	 * @return string
	 */
	public static function slot_name( $slot ) {
		return 'morning' === $slot ? __( 'morning', 'takeed-cod-order-confirmation' ) : __( 'evening', 'takeed-cod-order-confirmation' );
	}

	/**
	 * Country calling code for a billing country (e.g. TN → 216), '' when unknown.
	 *
	 * @param string $country ISO country code.
	 * @return string
	 */
	public function calling_code( $country ) {
		if ( '' === (string) $country || ! function_exists( 'WC' ) || ! WC()->countries ) {
			return '';
		}
		$code = WC()->countries->get_country_calling_code( $country );
		return is_array( $code ) ? (string) reset( $code ) : (string) $code;
	}
}
