<?php
/**
 * Quick Confirm: prefilled wa.me message, signed confirm / cancel links, and the page the buyer lands on.
 *
 * Nothing here sends anything to WhatsApp from the server: the admin's own browser opens wa.me. A link click
 * (GET) NEVER changes an order: link previews and security scanners fetch links. Only the POST sent by the button
 * on the landing page does.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

use CodConfirm\Core\OrderState;
use CodConfirm\Core\Phone;

defined( 'ABSPATH' ) || exit;

/**
 * Link builder, message builder and public landing page.
 */
final class Quick_Confirm {

	const QUERY       = 'codcw_qc';
	const RATE_IP     = 60;  // Requests per IP per window.
	const RATE_TOKEN  = 10;  // Button presses per token per window.
	const RATE_WINDOW = 600; // Seconds.

	const FOLLOW_REMIND   = 'remind';
	const FOLLOW_NO_REPLY = 'no_reply';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Order flow.
	 *
	 * @var Order_Flow
	 */
	private $flow;

	/**
	 * Constructor.
	 *
	 * @param Settings   $settings Settings.
	 * @param Order_Flow $flow     Order flow.
	 */
	public function __construct( Settings $settings, Order_Flow $flow ) {
		$this->settings = $settings;
		$this->flow     = $flow;
	}

	/**
	 * Hooks of the public side.
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'handle_request' ), 1 );
		add_action( 'woocommerce_thankyou', array( $this, 'thankyou_button' ), 20 );
	}

	/**
	 * Signed link for an order.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $action confirm|cancel.
	 * @param int|null  $now    Current time (tests).
	 * @return string
	 */
	public function link( $order, $action, $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$expires = $now + $this->settings->qc_expiry();
		$token   = Quick_Token::sign( (int) $order->get_id(), $action, $expires, (string) $order->get_order_key() );
		return add_query_arg( array( self::QUERY => $token ), home_url( '/' ) );
	}

	/**
	 * Preview link (wizard test message): works like the real page but is bound to no order.
	 *
	 * @param string   $action confirm|cancel.
	 * @param int|null $now    Current time (tests).
	 * @return string
	 */
	public function preview_link( $action, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		return add_query_arg( array( self::QUERY => Quick_Token::sign( 0, $action, $now + HOUR_IN_SECONDS, '' ) ), home_url( '/' ) );
	}

	/**
	 * Store name as plain text.
	 *
	 * @return string
	 */
	public static function store_name() {
		return trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ) ) );
	}

	/**
	 * "Robe x 2, Sac" (plain text, at most 80 characters).
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function items_text( $order ) {
		$parts = array();
		foreach ( $order->get_items() as $item ) {
			$name    = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $item->get_name() ) ) );
			$qty     = (int) $item->get_quantity();
			$parts[] = $qty > 1 ? $name . ' ×' . $qty : $name;
		}
		$text = implode( ', ', $parts );
		return function_exists( 'mb_strlen' ) && mb_strlen( $text ) > 80 ? mb_substr( $text, 0, 79 ) . '…' : $text;
	}

	/**
	 * Placeholder values for an order.
	 *
	 * @param \WC_Order $order Order.
	 * @param string[]  $links Optional: confirm_link and cancel_link (the wizard preview passes its own).
	 * @return string[]
	 */
	public function vars( $order, array $links = array() ) {
		return array(
			'first_name'   => trim( wp_strip_all_tags( (string) $order->get_billing_first_name() ) ),
			'order_number' => (string) $order->get_order_number(),
			'total'        => $order->get_total() . ' ' . $order->get_currency(),
			'items'        => self::items_text( $order ),
			'store_name'   => self::store_name(),
			'confirm_link' => isset( $links['confirm_link'] ) ? $links['confirm_link'] : $this->link( $order, Quick_Token::CONFIRM ),
			'cancel_link'  => isset( $links['cancel_link'] ) ? $links['cancel_link'] : $this->link( $order, Quick_Token::CANCEL ),
		);
	}

	/**
	 * The text of the selected template for this store.
	 *
	 * @return string
	 */
	public function template() {
		return Quick_Templates::text( (string) $this->settings->get( 'qc_template' ), $this->settings->get( 'qc_templates' ) );
	}

	/**
	 * Message for an order.
	 *
	 * @param \WC_Order $order Order.
	 * @param string[]  $links Optional links override.
	 * @return string
	 */
	public function message( $order, array $links = array() ) {
		return Quick_Templates::render( $this->template(), $this->vars( $order, $links ) );
	}

	/**
	 * Sample message for the wizard test: made-up order, working PREVIEW links (bound to no order).
	 *
	 * @param string $name Name to greet.
	 * @return string
	 */
	public function sample_message( $name ) {
		return Quick_Templates::render(
			$this->template(),
			array(
				'first_name'   => $name,
				'order_number' => '1234',
				'total'        => '59.90 ' . $this->settings->shipping_currency(),
				'items'        => 'T-shirt ×2',
				'store_name'   => self::store_name(),
				'confirm_link' => $this->preview_link( Quick_Token::CONFIRM ),
				'cancel_link'  => $this->preview_link( Quick_Token::CANCEL ),
			)
		);
	}

	/**
	 * Buyer phone as digits with the country code ('' when it cannot be made valid).
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public function phone( $order ) {
		return Phone::normalize( (string) $order->get_billing_phone(), $this->flow->calling_code( (string) $order->get_billing_country() ) );
	}

	/**
	 * The wa.me link with the message prefilled ('' when the order has no usable phone).
	 *
	 * @param string $phone   Digits.
	 * @param string $message Message.
	 * @return string
	 */
	public static function wa_url( $phone, $message ) {
		$phone = preg_replace( '/\D+/', '', (string) $phone );
		if ( '' === $phone ) {
			return '';
		}
		return 'https://wa.me/' . $phone . ( '' === $message ? '' : '?text=' . rawurlencode( $message ) );
	}

	/**
	 * Whether the order still waits for a first message from this store in Quick mode.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function is_waiting( $order ) {
		return 'cod' === $order->get_payment_method()
			&& in_array( $order->get_status(), array( 'pending', 'processing', 'on-hold' ), true )
			&& '' === (string) $order->get_meta( Order_Flow::META_STATE );
	}

	/**
	 * Whether the order can get (another) Quick message: waiting, or already messaged in Quick mode and still unanswered.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function can_message( $order ) {
		if ( self::is_waiting( $order ) ) {
			return true;
		}
		return 'cod' === $order->get_payment_method()
			&& in_array( $order->get_status(), array( 'pending', 'processing', 'on-hold' ), true )
			&& 'quick' === (string) $order->get_meta( Order_Flow::META_MODE )
			&& OrderState::awaits_menu( (string) $order->get_meta( Order_Flow::META_STATE ) );
	}

	/**
	 * Record that the admin opened WhatsApp for this order.
	 *
	 * @param \WC_Order $order   Order.
	 * @param int       $user_id Admin user ID.
	 * @param string    $phone   Buyer phone (digits).
	 * @param int|null  $now     Current time (tests).
	 */
	public function mark_sent( $order, $user_id, $phone, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( '' === (string) $order->get_meta( Order_Flow::META_STATE ) ) {
			$order->update_meta_data( Order_Flow::META_STATE, OrderState::PENDING );
			$order->update_meta_data( Order_Flow::META_MODE, 'quick' );
			$order->update_meta_data( Order_Flow::META_PHONE, $phone );
			$order->update_meta_data( Order_Flow::META_SENT_AT, $now );
			$order->add_order_note( __( 'WhatsApp message to the buyer opened (Quick Confirm). Waiting for the buyer to press the link.', 'takeed-cod-order-confirmation' ) );
		}
		$order->update_meta_data( Order_Flow::META_SENT_BY, (int) $user_id );
		$order->delete_meta_data( Order_Flow::META_QC_SKIPPED );
		$order->save();
	}

	/**
	 * Follow-up message for an order (fresh links), in the store's dialect.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public function reminder_message( $order ) {
		$text = Quick_Templates::reminder_text( (string) $this->settings->get( 'qc_template' ), $this->settings->get( 'qc_reminders' ) );
		return Quick_Templates::render( $text, $this->vars( $order ) );
	}

	/**
	 * What the Confirm queue can do next for an order the store already messaged in Quick mode.
	 *
	 * @param \WC_Order $order Order.
	 * @param int       $delay Seconds to wait after a message (Settings::qc_followup_delay()).
	 * @param int       $now   Current time.
	 * @return string FOLLOW_REMIND (send the one follow-up), FOLLOW_NO_REPLY (mark it), or '' (nothing yet).
	 */
	public static function followup( $order, $delay, $now ) {
		if ( 'cod' !== $order->get_payment_method()
			|| ! in_array( $order->get_status(), array( 'pending', 'processing', 'on-hold' ), true )
			|| 'quick' !== (string) $order->get_meta( Order_Flow::META_MODE ) ) {
			return '';
		}
		$state = (string) $order->get_meta( Order_Flow::META_STATE );
		if ( OrderState::PENDING === $state ) {
			$at = (int) $order->get_meta( Order_Flow::META_SENT_AT );
			return $at > 0 && $now - $at >= $delay ? self::FOLLOW_REMIND : '';
		}
		if ( OrderState::REMINDED === $state ) {
			$at = (int) $order->get_meta( Order_Flow::META_REMINDED_AT );
			return $at > 0 && $now - $at >= $delay ? self::FOLLOW_NO_REPLY : '';
		}
		return '';
	}

	/**
	 * Record the one follow-up message (saved before WhatsApp opens: a second click never counts twice).
	 *
	 * @param \WC_Order $order   Order.
	 * @param int       $user_id Admin user ID.
	 * @param int|null  $now     Current time (tests).
	 * @return bool False when the order is not waiting for a follow-up any more.
	 */
	public function mark_reminded( $order, $user_id, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( OrderState::PENDING !== (string) $order->get_meta( Order_Flow::META_STATE ) || 'quick' !== (string) $order->get_meta( Order_Flow::META_MODE ) ) {
			return false;
		}
		$order->update_meta_data( Order_Flow::META_STATE, OrderState::REMINDED );
		$order->update_meta_data( Order_Flow::META_REMINDED_AT, $now );
		$order->update_meta_data( Order_Flow::META_SENT_BY, (int) $user_id );
		$order->add_order_note( __( 'WhatsApp follow-up message to the buyer opened (Quick Confirm). The new links work like the first ones.', 'takeed-cod-order-confirmation' ) );
		$order->save();
		return true;
	}

	/**
	 * Mark a followed-up order as "no reply". The links keep working until they expire.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public function mark_no_reply( $order ) {
		if ( OrderState::REMINDED !== (string) $order->get_meta( Order_Flow::META_STATE ) || 'quick' !== (string) $order->get_meta( Order_Flow::META_MODE ) ) {
			return false;
		}
		$order->update_meta_data( Order_Flow::META_STATE, OrderState::NO_REPLY );
		$order->add_order_note( __( 'No answer from the buyer after the WhatsApp follow-up (Quick Confirm). Marked "no reply" from the Confirm queue.', 'takeed-cod-order-confirmation' ) );
		$order->save();
		return true;
	}

	/**
	 * Thank-you page: "Confirm my order now" (same signed link as the WhatsApp message), when the owner switched it on.
	 *
	 * @param int $order_id Order ID.
	 */
	public function thankyou_button( $order_id ) {
		if ( ! $this->settings->get( 'thankyou_button' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || 'cod' !== $order->get_payment_method() ) {
			return;
		}
		$state = (string) $order->get_meta( Order_Flow::META_STATE );
		if ( '' !== $state && OrderState::PENDING !== $state ) {
			return; // Confirmed, cancelled, or in the Cloud API flow.
		}
		if ( '' !== $state && 'thankyou' !== (string) $order->get_meta( Order_Flow::META_MODE ) && 'quick' !== (string) $order->get_meta( Order_Flow::META_MODE ) ) {
			return;
		}
		if ( '' === $state ) {
			if ( Settings::MODE_AUTO === $this->settings->mode() ) {
				return; // The Cloud API message is on its way: do not ask twice.
			}
			$order->update_meta_data( Order_Flow::META_STATE, OrderState::PENDING );
			$order->update_meta_data( Order_Flow::META_MODE, 'thankyou' );
			$order->update_meta_data( Order_Flow::META_SENT_AT, time() );
			$order->save();
		}
		$page = Quick_Templates::page( Quick_Templates::lang( (string) $this->settings->get( 'qc_template' ) ) );
		$dir  = 'ar' === Quick_Templates::lang( (string) $this->settings->get( 'qc_template' ) ) ? 'rtl' : 'ltr';
		echo '<section class="codcw-thankyou" dir="' . esc_attr( $dir ) . '" style="margin:1.5em 0;padding:1em;border:1px solid #ddd;border-radius:6px"><p>' . esc_html( $page['thankyou_text'] ) . '</p><p><a class="button wp-element-button" href="' . esc_url( $this->link( $order, Quick_Token::CONFIRM ) ) . '">' . esc_html( $page['thankyou_button'] ) . '</a></p></section>';
	}

	/**
	 * Public entry (template_redirect): anything with the codcw_qc parameter is ours.
	 */
	public function handle_request() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		// phpcs:disable WordPress.Security.NonceVerification -- public page: the signed token is the authorization, and a GET never writes.
		if ( 'POST' === $method && isset( $_POST[ self::QUERY ] ) && is_string( $_POST[ self::QUERY ] ) ) {
			$token = sanitize_text_field( wp_unslash( $_POST[ self::QUERY ] ) );
			$go    = isset( $_POST['codcw_go'] ) && '1' === $_POST['codcw_go'];
		} elseif ( isset( $_GET[ self::QUERY ] ) && is_string( $_GET[ self::QUERY ] ) ) {
			$token = sanitize_text_field( wp_unslash( $_GET[ self::QUERY ] ) );
			$go    = false;
		} else {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$out = $this->process( $go, $token, $ip );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant cache plugins look for.
		}
		nocache_headers();
		status_header( $out['code'] );
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		echo $out['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by page(), every value escaped there.
		exit;
	}

	/**
	 * Decide what to show (and, only when $go is true, do the change). No output, so tests can call it.
	 *
	 * @param bool     $go    True only for the POST of the page button.
	 * @param string   $token Token.
	 * @param string   $ip    Visitor IP (rate limit only: never stored with a name, only hashed in a transient key).
	 * @param int|null $now   Current time (tests).
	 * @return array{code: int, html: string, result: string}
	 */
	public function process( $go, $token, $ip, $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$lang = Quick_Templates::lang( (string) $this->settings->get( 'qc_template' ) );
		$t    = Quick_Templates::page( $lang );
		if ( $this->limited( 'codcw_qc_ip_' . md5( $ip ), self::RATE_IP ) || ( $go && $this->limited( 'codcw_qc_tk_' . md5( $token ), self::RATE_TOKEN ) ) ) {
			return $this->message_page( 429, 'busy', $lang, $t['busy'] );
		}
		$parsed = Quick_Token::parse( $token );
		if ( null === $parsed ) {
			return $this->message_page( 400, 'invalid', $lang, $t['invalid'] );
		}
		$store = self::store_name();
		if ( 0 === $parsed['id'] ) {
			if ( Quick_Token::OK !== Quick_Token::verify( $parsed, '', $now ) ) {
				return $this->message_page( 400, 'invalid', $lang, $t['invalid'] );
			}
			if ( $go ) {
				return $this->message_page( 200, 'preview_done', $lang, $t['preview_done'] );
			}
			return $this->landing( $parsed['action'], $token, $lang, '#1234', '59.90 ' . $this->settings->shipping_currency(), true );
		}
		$order = wc_get_order( $parsed['id'] );
		if ( ! $order || ! method_exists( $order, 'get_order_key' ) || '' === (string) $order->get_order_key() ) {
			return $this->message_page( 400, 'invalid', $lang, $t['invalid'] );
		}
		$verdict = Quick_Token::verify( $parsed, (string) $order->get_order_key(), $now );
		if ( Quick_Token::INVALID === $verdict ) {
			return $this->message_page( 400, 'invalid', $lang, $t['invalid'] );
		}
		if ( Quick_Token::EXPIRED === $verdict ) {
			return $this->message_page( 410, 'expired', $lang, $t['expired'] );
		}
		unset( $store );
		if ( $go ) {
			$result = $this->flow->apply_link_action( $order, $parsed['action'] );
			return $this->message_page( 200, $result, $lang, isset( $t[ $result ] ) ? $t[ $result ] : $t['closed'] );
		}
		// GET: read-only. If nothing is left to do, say so instead of showing a button.
		$known = $this->current( $order, $parsed['action'] );
		if ( null !== $known ) {
			return $this->message_page( 200, $known, $lang, isset( $t[ $known ] ) ? $t[ $known ] : $t['closed'] );
		}
		return $this->landing( $parsed['action'], $token, $lang, '#' . $order->get_order_number(), $order->get_total() . ' ' . $order->get_currency(), false );
	}

	/**
	 * What a GET may tell without changing anything: the outcome when no action is possible any more, else null.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $action confirm|cancel.
	 * @return string|null
	 */
	private function current( $order, $action ) {
		$state = (string) $order->get_meta( Order_Flow::META_STATE );
		if ( OrderState::CANCELLED === $state || 'cancelled' === $order->get_status() ) {
			return 'already_cancelled';
		}
		if ( in_array( $order->get_status(), Order_Flow::CLOSED_STATUSES, true ) || 'cod' !== $order->get_payment_method() || OrderState::ADDRESS_CHANGE === $state ) {
			return 'closed';
		}
		if ( Quick_Token::CONFIRM === $action && ( OrderState::CONFIRMED === $state || OrderState::SLOT_CHOSEN === $state ) ) {
			return 'already_confirmed';
		}
		return null;
	}

	/**
	 * Simple counter in a transient. Returns true when the limit is exceeded.
	 *
	 * @param string $key   Transient key (hashed values only).
	 * @param int    $limit Allowed hits per window.
	 * @return bool
	 */
	private function limited( $key, $limit ) {
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return true;
		}
		set_transient( $key, $count + 1, self::RATE_WINDOW );
		return false;
	}

	/**
	 * Landing page with ONE button.
	 *
	 * @param string $action  confirm|cancel.
	 * @param string $token   Token.
	 * @param string $lang    Page language.
	 * @param string $order   "#1234".
	 * @param string $total   "59.90 TND".
	 * @param bool   $preview Preview (no order behind it).
	 * @return array{code: int, html: string, result: string}
	 */
	private function landing( $action, $token, $lang, $order, $total, $preview ) {
		$t       = Quick_Templates::page( $lang );
		$confirm = Quick_Token::CONFIRM === $action;
		$body    = '<h1>' . esc_html( $confirm ? $t['confirm_title'] : $t['cancel_title'] ) . '</h1>'
			. '<p class="meta"><span>' . esc_html( $t['order'] ) . ' ' . esc_html( ltrim( $order, '#' ) ) . '</span> · <span>' . esc_html( $t['total'] ) . ': <bdi>' . esc_html( $total ) . '</bdi></span></p>'
			. ( $preview ? '<p class="note">' . esc_html( $t['preview'] ) . '</p>' : '' )
			. '<form method="post" action="' . esc_url( home_url( '/' ) ) . '">'
			. '<input type="hidden" name="' . esc_attr( self::QUERY ) . '" value="' . esc_attr( $token ) . '" />'
			. '<input type="hidden" name="codcw_go" value="1" />'
			. '<button type="submit" class="' . ( $confirm ? 'yes' : 'no' ) . '">' . esc_html( $confirm ? $t['confirm_button'] : $t['cancel_button'] ) . '</button>'
			. '</form>';
		return array(
			'code'   => 200,
			'html'   => $this->page( $lang, $confirm ? $t['confirm_title'] : $t['cancel_title'], $body ),
			'result' => 'landing',
		);
	}

	/**
	 * A page with one message and no button.
	 *
	 * @param int    $code   HTTP status.
	 * @param string $result Result key.
	 * @param string $lang   Language.
	 * @param string $text   Message.
	 * @return array{code: int, html: string, result: string}
	 */
	private function message_page( $code, $result, $lang, $text ) {
		$good = in_array( $result, array( 'confirmed', 'cancelled', 'already_confirmed', 'already_cancelled', 'preview_done' ), true );
		return array(
			'code'   => $code,
			'html'   => $this->page( $lang, self::store_name(), '<p class="msg ' . ( $good ? 'good' : 'bad' ) . '">' . esc_html( $text ) . '</p>' ),
			'result' => $result,
		);
	}

	/**
	 * Whole HTML document. $inner is built by the callers from escaped parts only.
	 *
	 * @param string $lang  ar|fr|en.
	 * @param string $title Title.
	 * @param string $inner Escaped HTML.
	 * @return string
	 */
	private function page( $lang, $title, $inner ) {
		$dir     = 'ar' === $lang ? 'rtl' : 'ltr';
		$contact = '';
		$number  = preg_replace( '/\D+/', '', (string) $this->settings->get( 'store_whatsapp' ) );
		if ( '' !== $number ) {
			$label   = 'ar' === $lang ? 'تواصل مع المتجر عبر واتساب' : ( 'fr' === $lang ? 'Contacter la boutique sur WhatsApp' : 'Contact the store on WhatsApp' );
			$contact = '<p><a class="wa" href="' . esc_url( 'https://wa.me/' . $number ) . '" rel="noopener noreferrer">' . esc_html( $label ) . '</a></p>';
		}
		return '<!DOCTYPE html><html lang="' . esc_attr( $lang ) . '" dir="' . esc_attr( $dir ) . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">'
			. '<title>' . esc_html( $title ) . '</title>'
			. '<style>body{margin:0;background:#f4f6f8;font:16px/1.6 system-ui,-apple-system,"Segoe UI",Tahoma,sans-serif;color:#1d2327}'
			. 'main{max-width:420px;margin:12vh auto;padding:28px 24px;background:#fff;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,.08);text-align:center}'
			. '@media(max-width:456px){main{margin:6vh 12px}}'
			. 'h1{font-size:1.3rem;margin:0 0 .4em}.brand{color:#50575e;font-size:.9rem;margin:0 0 1em}.meta{color:#50575e}.note{background:#fff8e5;border-radius:6px;padding:.5em}'
			. 'button{display:block;width:100%;border:0;border-radius:8px;padding:14px;font-size:1.05rem;font-weight:600;color:#fff;cursor:pointer;margin-top:1em}'
			. 'button.yes{background:#007017}button.no{background:#b32d2e}.msg{font-size:1.1rem}.good{color:#007017}.bad{color:#b32d2e}'
			. '.wa{color:#1d2327;font-size:.9rem}</style></head><body><main>'
			. '<p class="brand">' . esc_html( self::store_name() ) . '</p>' . $inner . $contact . '</main></body></html>';
	}
}
