<?php
/**
 * Meta Signal: tells Meta (Conversions API) about real COD orders, not about orders that were only placed.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Order side of Meta Signal.
 *
 * Order placed: a server "Lead" (same event_id as the browser Lead when the Pixel uses the shared ID).
 * Buyer confirms on WhatsApp: one "Purchase" (stage "confirmed", the default).
 * Order reaches the owner's "delivered" status: one "Purchase" (also a safety net for "confirmed").
 * Order cancelled, failed or refunded before the Purchase was sent: the Purchase is skipped for good.
 *
 * Everything is queued with Action Scheduler and written to the Meta_Log table, which is also the "once per order" lock.
 */
class Meta_Signal {

	const HOOK  = 'codcw_meta_send';
	const GROUP = 'codcw-meta';

	const META_CONSENT = '_codcw_meta_consent'; // '1' granted, '0' refused at checkout.
	const META_FBP     = '_codcw_meta_fbp';
	const META_FBC     = '_codcw_meta_fbc';
	const META_IP      = '_codcw_meta_ip';
	const META_UA      = '_codcw_meta_ua';
	const META_EVENT   = '_codcw_meta_eid';    // event_id of the browser Lead.
	const META_LEAD    = '_codcw_meta_lead';   // Log row of the Lead.
	const META_BUY     = '_codcw_meta_purchase'; // Log row of the Purchase.
	const COOKIE_EID   = 'codcw_eid';

	/** Personal data kept on the order, erased with the order's personal data. */
	const PERSONAL_META = array( self::META_FBP, self::META_FBC, self::META_IP, self::META_UA, self::META_EVENT );

	/** Meta refuses an event older than 7 days (it rejects the whole request); stop an hour before. */
	const MAX_AGE = 7 * DAY_IN_SECONDS - HOUR_IN_SECONDS;

	/** Statuses after which a Purchase is never sent. */
	const BLOCKED = array( 'cancelled', 'failed', 'refunded' );

	/** Seconds to wait before attempt 2, 3, ...: 1 min, 5 min, 30 min, 2 h, 6 h, 12 h, 24 h. */
	const BACKOFF = array( 60, 300, 1800, 7200, 21600, 43200, 86400 );

	/**
	 * Settings.
	 *
	 * @var Meta_Settings
	 */
	private $settings;

	/**
	 * Event table.
	 *
	 * @var Meta_Log
	 */
	private $log;

	/**
	 * HTTP client.
	 *
	 * @var Meta_Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param Meta_Settings $settings Settings.
	 * @param Meta_Log      $log      Event table.
	 * @param Meta_Client   $client   HTTP client.
	 */
	public function __construct( Meta_Settings $settings, Meta_Log $log, Meta_Client $client ) {
		$this->settings = $settings;
		$this->log      = $log;
		$this->client   = $client;
	}

	/**
	 * Hooks. Every handler returns at once while the module is off.
	 */
	public function register() {
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_classic_checkout' ), 30, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_order_placed' ), 30, 1 );
		add_action( 'codcw_order_confirmed', array( $this, 'on_confirmed' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		add_action( self::HOOK, array( $this, 'process' ), 10, 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_event_id' ) );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( $this, 'erase_personal_data' ) );
	}

	/**
	 * Classic checkout adapter.
	 *
	 * @param int       $order_id Order ID.
	 * @param array     $posted   Posted data (unused).
	 * @param \WC_Order $order    Order.
	 */
	public function on_classic_checkout( $order_id, $posted = array(), $order = null ) {
		$order = $order ? $order : wc_get_order( $order_id );
		$this->on_order_placed( $order );
	}

	/**
	 * Whether this order is one Meta Signal looks at: a cash-on-delivery order. Filter: codcw_meta_order_applies.
	 *
	 * @param \WC_Order|false|null $order Order.
	 * @return bool
	 */
	private function applies( $order ) {
		return $order && $this->settings->is_ready() && (bool) apply_filters( 'codcw_meta_order_applies', 'cod' === $order->get_payment_method(), $order );
	}

	/**
	 * A new order: keep the browser signals (if the buyer consents) and queue the Lead.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function on_order_placed( $order ) {
		if ( ! $this->applies( $order ) || '' !== (string) $order->get_meta( self::META_CONSENT ) ) {
			return;
		}
		$granted = $this->consent_granted( $order );
		$order->update_meta_data( self::META_CONSENT, $granted ? '1' : '0' );
		if ( $granted ) {
			$this->capture( $order );
		}
		$order->save_meta_data();
		$this->queue( $order, 'Lead', 'placed' );
	}

	/**
	 * Keep what Meta needs to match the buyer: fbp and fbc cookies, IP, user agent, and the browser Lead event_id.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function capture( $order ) {
		$cookie = function ( $name, $pattern ) {
			$value = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
			return 1 === preg_match( $pattern, $value ) ? $value : '';
		};
		$ip     = (string) $order->get_customer_ip_address();
		if ( '' === $ip && class_exists( '\WC_Geolocation' ) ) {
			$ip = (string) \WC_Geolocation::get_ip_address();
		}
		$ua = (string) $order->get_customer_user_agent();
		if ( '' === $ua && function_exists( 'wc_get_user_agent' ) ) {
			$ua = (string) wc_get_user_agent();
		}
		$values = array(
			self::META_FBP   => $cookie( '_fbp', '/^fb\.\d\.\d+\.[A-Za-z0-9_-]+$/' ),
			self::META_FBC   => $cookie( '_fbc', '/^fb\.\d\.\d+\.[A-Za-z0-9_-]+$/' ),
			self::META_IP    => false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '',
			self::META_UA    => substr( sanitize_text_field( $ua ), 0, 500 ),
			self::META_EVENT => $cookie( self::COOKIE_EID, '/^[A-Za-z0-9_-]{8,64}$/' ),
		);
		foreach ( $values as $key => $value ) {
			if ( '' !== $value ) {
				$order->update_meta_data( $key, $value );
			}
		}
	}

	/**
	 * The consent signal of the site: the WP Consent API ("marketing") when it is installed, then the filter
	 * codcw_meta_consent. null = the site has no consent signal at all.
	 *
	 * @param \WC_Order|null $order Order.
	 * @return bool|null
	 */
	public static function consent_signal( $order = null ) {
		$signal = null;
		if ( function_exists( 'wp_has_consent' ) ) {
			$signal = (bool) wp_has_consent( 'marketing' );
		}
		$signal = apply_filters( 'codcw_meta_consent', $signal, $order );
		return null === $signal ? null : (bool) $signal;
	}

	/**
	 * Consent of this buyer: only a consent signal that says granted allows. No signal (no consent plugin, no filter)
	 * means no consent, and nothing in the settings can replace it.
	 *
	 * @param \WC_Order|null $order Order.
	 * @return bool
	 */
	public function consent_granted( $order = null ) {
		return true === self::consent_signal( $order );
	}

	/**
	 * Queue one event: claim it (once per order), then hand it to Action Scheduler.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $name  Lead or Purchase.
	 * @param string    $stage placed | confirmed | delivered.
	 * @return string queued | duplicate | skipped
	 */
	public function queue( $order, $name, $stage ) {
		$id       = (int) $order->get_id();
		$purchase = 'Purchase' === $name;
		$meta     = $purchase ? self::META_BUY : self::META_LEAD;
		if ( '' !== (string) $order->get_meta( $meta ) ) {
			return 'duplicate';
		}
		$event_id = $this->event_id( $order, $name );
		$skip     = $this->skip_reason( $order, $purchase );
		$row      = $this->log->claim( $id, $name, $stage, $event_id, time(), $skip ? Meta_Log::STATUS_SKIPPED : Meta_Log::STATUS_QUEUED, $skip ? $skip[1] : '', '', $skip ? $skip[0] : '' );
		if ( ! $row ) {
			return 'duplicate';
		}
		$order->update_meta_data( $meta, $row );
		$order->save_meta_data();
		if ( $skip ) {
			return 'skipped';
		}
		$this->schedule( $row, time() );
		return 'queued';
	}

	/**
	 * Why an event must not be sent: array( code, text ), or an empty array when it can.
	 *
	 * @param \WC_Order $order    Order.
	 * @param bool      $purchase Whether it is the Purchase.
	 * @return array
	 */
	private function skip_reason( $order, $purchase ) {
		$consent = (string) $order->get_meta( self::META_CONSENT );
		if ( '1' !== $consent ) {
			return '0' === $consent
				? array( 'no_consent', 'Consent was not given for this order: nothing is sent.' )
				: array( 'no_record', 'The order was placed while Meta Signal was off: no consent record, nothing is sent.' );
		}
		if ( $purchase && in_array( $order->get_status(), self::BLOCKED, true ) ) {
			/* translators: %s: order status. */
			return array( 'order_blocked', sprintf( __( 'Order is %s: a Purchase is never sent for it.', 'takeed-cod-order-confirmation' ), $order->get_status() ) );
		}
		return array();
	}

	/**
	 * Event ID. Lead: the one the browser Lead used (cookie codcw_eid, or the filter), else our own. Purchase: always ours,
	 * different from any browser event, so Meta does not drop it as a duplicate of the Pixel's early Purchase.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $name  Lead or Purchase.
	 * @return string
	 */
	private function event_id( $order, $name ) {
		$own = 'codcw-' . substr( sha1( (string) home_url() ), 0, 8 ) . '-' . strtolower( $name ) . '-' . $order->get_id();
		if ( 'Lead' !== $name ) {
			return $own;
		}
		$browser = (string) $order->get_meta( self::META_EVENT );
		$browser = (string) apply_filters( 'codcw_meta_lead_event_id', $browser, $order );
		return '' !== $browser ? $browser : $own;
	}

	/**
	 * Hand a row to Action Scheduler.
	 *
	 * @param int $row_id Log row.
	 * @param int $when   Unix time.
	 * @return bool
	 */
	private function schedule( $row_id, $when ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->log->update(
				$row_id,
				array(
					'status'  => Meta_Log::STATUS_FAILED,
					'summary' => 'Action Scheduler is not available (it comes with WooCommerce).',
				)
			);
			return false;
		}
		as_schedule_single_action( $when, self::HOOK, array( (int) $row_id ), self::GROUP );
		return true;
	}

	/**
	 * The buyer confirmed on WhatsApp.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function on_confirmed( $order ) {
		if ( $this->applies( $order ) && Meta_Settings::STAGE_CONFIRMED === $this->settings->stage() ) {
			$this->queue( $order, 'Purchase', 'confirmed' );
		}
	}

	/**
	 * Order status changed: delivered → Purchase; cancelled / failed / refunded → no Purchase, ever.
	 *
	 * @param int       $order_id Order ID.
	 * @param string    $from     Old status.
	 * @param string    $to       New status.
	 * @param \WC_Order $order    Order.
	 */
	public function on_status_changed( $order_id, $from, $to, $order = null ) {
		$order = $order ? $order : wc_get_order( $order_id );
		if ( ! $this->applies( $order ) ) {
			return;
		}
		if ( in_array( $to, self::BLOCKED, true ) ) {
			$this->block( $order, $to );
		} elseif ( $to === $this->settings->delivered_status() ) {
			$this->queue( $order, 'Purchase', 'delivered' );
		}
	}

	/**
	 * Close the door on the Purchase: if it was not sent yet, it is skipped for good.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $status cancelled | failed | refunded.
	 */
	private function block( $order, $status ) {
		$row = $this->log->find( (int) $order->get_id(), 'Purchase' );
		if ( ! $row ) {
			if ( '' !== (string) $order->get_meta( self::META_CONSENT ) ) {
				$this->queue( $order, 'Purchase', 'blocked' );
			}
			return;
		}
		if ( Meta_Log::STATUS_SENT === $row['status'] ) {
			$order->add_order_note( __( 'Meta Signal: the Purchase was already sent to Meta. Meta has no refund or cancel event in its Conversions API, so nothing more is sent.', 'takeed-cod-order-confirmation' ) );
			return;
		}
		if ( ! in_array( $row['status'], Meta_Log::FINAL, true ) ) {
			$this->log->update(
				(int) $row['id'],
				array(
					'status'  => Meta_Log::STATUS_SKIPPED,
					/* translators: %s: order status. */
					'summary' => sprintf( __( 'Order became %s before the Purchase was sent.', 'takeed-cod-order-confirmation' ), $status ),
					'reason'  => 'order_blocked',
				)
			);
		}
	}

	/**
	 * Action Scheduler job: send one logged event. Safe to run twice.
	 *
	 * @param int      $row_id Log row.
	 * @param int|null $now    Current time (tests).
	 * @return string The row's status afterwards.
	 */
	public function process( $row_id, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$row = $this->log->get( (int) $row_id );
		if ( ! $row || in_array( $row['status'], Meta_Log::FINAL, true ) ) {
			return $row ? (string) $row['status'] : '';
		}
		$id = (int) $row['id'];
		if ( ! $this->settings->is_ready() ) {
			return $this->finish( $id, Meta_Log::STATUS_SKIPPED, 'Meta Signal was switched off or its IDs were removed before this event was sent.', 'module_off' );
		}
		if ( $now - (int) $row['event_time'] > self::MAX_AGE ) {
			return $this->finish( $id, Meta_Log::STATUS_TOO_OLD, 'Older than 7 days: Meta no longer accepts it.' );
		}
		$order = wc_get_order( (int) $row['order_id'] );
		if ( ! $order ) {
			return $this->finish( $id, Meta_Log::STATUS_SKIPPED, 'The order no longer exists.', 'order_gone' );
		}
		$purchase = 'Purchase' === $row['event_name'];
		$reason   = $this->skip_reason( $order, $purchase );
		if ( $reason ) {
			return $this->finish( $id, Meta_Log::STATUS_SKIPPED, $reason[1], $reason[0] );
		}
		$event = $this->build_event( $order, $row );
		if ( is_array( $event ) && isset( $event['skip'] ) ) {
			return $this->finish( $id, Meta_Log::STATUS_SKIPPED, $event['skip'][1], $event['skip'][0] );
		}

		$result   = $this->client->send_event( $event );
		$attempts = (int) $row['attempts'] + 1;
		if ( $result['invalid_token'] ) {
			update_option(
				Meta_Admin::OPT_CHECK,
				array(
					'ok'      => false,
					'message' => $result['summary'],
					'time'    => $now,
				),
				false
			);
		}
		$this->log->update(
			$id,
			array(
				'attempts' => $attempts,
				'summary'  => $result['summary'],
			)
		);
		if ( $result['ok'] ) {
			$this->note( $order, $purchase, __( 'Meta Signal: Purchase sent to Meta.', 'takeed-cod-order-confirmation' ) );
			return $this->finish( $id, Meta_Log::STATUS_SENT, $result['summary'] );
		}
		if ( ! $result['retry'] ) {
			$this->note( $order, $purchase, __( 'Meta Signal: Meta refused the Purchase (see WooCommerce → Meta Signal).', 'takeed-cod-order-confirmation' ) );
			return $this->finish( $id, Meta_Log::STATUS_FAILED, 'Refused, not retried. ' . $result['summary'] );
		}
		$delay = self::BACKOFF[ min( $attempts, count( self::BACKOFF ) ) - 1 ];
		if ( $attempts > count( self::BACKOFF ) ) {
			$this->note( $order, $purchase, __( 'Meta Signal: gave up sending the Purchase to Meta (see WooCommerce → Meta Signal).', 'takeed-cod-order-confirmation' ) );
			return $this->finish( $id, Meta_Log::STATUS_FAILED, 'Gave up after ' . $attempts . ' attempts. ' . $result['summary'] );
		}
		if ( $now + $delay - (int) $row['event_time'] > self::MAX_AGE ) {
			$this->note( $order, $purchase, __( 'Meta Signal: the Purchase could not be sent within the 7 days Meta allows.', 'takeed-cod-order-confirmation' ) );
			return $this->finish( $id, Meta_Log::STATUS_TOO_OLD, 'The next try would be older than 7 days. Last answer: ' . $result['summary'] );
		}
		$this->log->update( $id, array( 'status' => Meta_Log::STATUS_RETRY ) );
		$this->schedule( $id, $now + $delay );
		return Meta_Log::STATUS_RETRY;
	}

	/**
	 * Final status of a row.
	 *
	 * @param int    $id      Row.
	 * @param string $status  Final status.
	 * @param string $summary Reason.
	 * @param string $reason  Machine reason of a skip.
	 * @return string The status.
	 */
	private function finish( $id, $status, $summary, $reason = '' ) {
		$fields = array(
			'status'  => $status,
			'summary' => $summary,
		);
		if ( '' !== $reason ) {
			$fields['reason'] = $reason;
		}
		$this->log->update( $id, $fields );
		return $status;
	}

	/**
	 * Order note for Purchase outcomes only (Lead rows stay in the log).
	 *
	 * @param \WC_Order $order    Order.
	 * @param bool      $purchase Whether it is the Purchase.
	 * @param string    $text     Note.
	 */
	private function note( $order, $purchase, $text ) {
		if ( $purchase ) {
			$order->add_order_note( $text );
		}
	}

	/**
	 * The event of a row, from the order as it is now. array( 'skip' => array( code, text ) ) is a reason to skip.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $row   Log row.
	 * @return array
	 */
	private function build_event( $order, array $row ) {
		$purchase  = 'Purchase' === $row['event_name'];
		$user_data = Meta_Payload::user_data(
			array(
				'email'        => $order->get_billing_email(),
				'phone'        => $order->get_billing_phone(),
				'first_name'   => $order->get_billing_first_name(),
				'last_name'    => $order->get_billing_last_name(),
				'city'         => $order->get_billing_city(),
				'country'      => $order->get_billing_country(),
				'calling_code' => self::calling_code( $order->get_billing_country() ),
				'fbp'          => (string) $order->get_meta( self::META_FBP ),
				'fbc'          => (string) $order->get_meta( self::META_FBC ),
				'ip'           => (string) $order->get_meta( self::META_IP ),
				'ua'           => (string) $order->get_meta( self::META_UA ),
			)
		);
		$matchers  = array_diff_key( $user_data, array_flip( array( 'client_ip_address', 'client_user_agent' ) ) );
		if ( ! $matchers ) {
			return array( 'skip' => array( 'no_match', 'The order has no phone, e-mail or name Meta can match: nothing is sent.' ) );
		}
		$custom = null;
		if ( $purchase ) {
			$value    = round( (float) $order->get_total(), 4 );
			$currency = strtoupper( (string) $order->get_currency() );
			if ( $value <= 0 || 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
				return array( 'skip' => array( 'no_value', 'The order has no positive total or no currency: nothing is sent.' ) );
			}
			$custom = array(
				'value'    => $value,
				'currency' => $currency,
			);
		}
		$url = (string) apply_filters( 'codcw_meta_event_source_url', wc_get_checkout_url(), $order );
		return Meta_Payload::event( $row['event_name'], (int) $row['event_time'], $row['event_id'], $user_data, $url, $custom );
	}

	/**
	 * Country calling code for a billing country (e.g. TN → 216), '' when unknown.
	 *
	 * @param string $country ISO country code.
	 * @return string
	 */
	public static function calling_code( $country ) {
		if ( '' === (string) $country || ! function_exists( 'WC' ) || ! WC()->countries ) {
			return '';
		}
		$code = WC()->countries->get_country_calling_code( $country );
		return is_array( $code ) ? (string) reset( $code ) : (string) $code;
	}

	/**
	 * On the checkout page: a random ID for the browser Lead, kept in a first-party cookie, so the server Lead can reuse
	 * it (deduplication). It makes no request. Nothing is set when the WP Consent API says no.
	 */
	public function enqueue_event_id() {
		if ( ! $this->settings->is_ready() || ! function_exists( 'is_checkout' ) || ! is_checkout() || ! $this->consent_granted() ) {
			return;
		}
		$done = function_exists( 'is_order_received_page' ) && is_order_received_page() ? 'true' : 'false';
		wp_register_script( 'codcw-meta-event-id', false, array(), CODCW_VERSION, true );
		wp_enqueue_script( 'codcw-meta-event-id' );
		$name = self::COOKIE_EID;
		wp_add_inline_script(
			'codcw-meta-event-id',
			'(function(done){if(typeof window.wp_has_consent==="function"&&!window.wp_has_consent("marketing")){return;}' .
			'var m=document.cookie.match(/(?:^|; )' . $name . '=([A-Za-z0-9_-]{8,64})/),id=m?m[1]:"";' .
			'if(!id&&!done){id=(window.crypto&&crypto.randomUUID)?crypto.randomUUID():(Date.now().toString(36)+Math.random().toString(36).slice(2,12));' .
			'document.cookie="' . $name . '="+id+";path=/;max-age=86400;SameSite=Lax"+(location.protocol==="https:"?";Secure":"");}' .
			'window.codcwMetaEventId=id;' .
			'if(done&&id){document.cookie="' . $name . '=;path=/;max-age=0";}})(' . $done . ');'
		);
	}

	/**
	 * WooCommerce personal-data eraser: drop what Meta Signal kept on the order (the IP, user agent and cookies).
	 *
	 * @param \WC_Order $order Order.
	 */
	public function erase_personal_data( $order ) {
		if ( ! is_object( $order ) ) {
			return;
		}
		foreach ( self::PERSONAL_META as $key ) {
			$order->delete_meta_data( $key );
		}
	}
}
