<?php
/**
 * Checkout behaviour (classic and block checkout).
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tags risky orders and, if the shop chose so, hides or refuses cash on delivery.
 */
final class TAKRG_Checkout {

	const COD = 'cod';

	/**
	 * Request-level cache: "phone|email" => count.
	 *
	 * @var int[]
	 */
	private static $counts = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'filter_gateways' ), 100 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'validate_store_api' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'record_store_api_attempt' ), 10, 3 );
		add_action( 'woocommerce_review_order_before_payment', array( __CLASS__, 'render_notice' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'refresh_script' ), 20 );
		add_filter( 'woocommerce_update_order_review_fragments', array( __CLASS__, 'notice_fragment' ) );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'tag_classic' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'tag_order' ) );
	}

	/**
	 * Resets the request cache (tests, and after records change).
	 */
	public static function reset_cache() {
		self::$counts = array();
	}

	/**
	 * Judges a customer given as typed at the checkout: refusal count, allow-list, block rules, threshold.
	 *
	 * @param string $phone   Phone as typed.
	 * @param string $email   E-mail as typed.
	 * @param string $country Billing country.
	 * @return array count, risky, allowed, key (opaque customer key), who (masked).
	 */
	public static function assess( $phone, $email, $country = '' ) {
		$np  = TAKRG_Phone::normalize( $phone, TAKRG_Recorder::country_for( $country ) );
		$ne  = TAKRG_Phone::normalize_email( $email );
		$key = $np . '|' . $ne;
		if ( isset( self::$counts[ $key ] ) ) {
			return self::$counts[ $key ];
		}
		$allowed = ( '' !== $np || '' !== $ne ) && TAKRG_Rules::matches( TAKRG_Rules::ALLOW, $np, $ne );
		$count   = TAKRG_Store::count( $np, $ne );
		if ( ! $allowed && ( '' !== $np || '' !== $ne ) && TAKRG_Rules::matches( TAKRG_Rules::BLOCK, $np, $ne ) ) {
			$count = max( $count, (int) TAKRG_Settings::get( 'threshold' ) );
		}
		$risky                = ! $allowed && self::is_risky( $count, $phone, $email );
		self::$counts[ $key ] = array(
			'count'   => $count,
			'risky'   => $risky,
			'allowed' => $allowed,
			'key'     => substr( hash( 'sha256', $key . wp_salt( 'auth' ) ), 0, 12 ),
			'who'     => TAKRG_Log::mask( $np, $ne ),
		);
		return self::$counts[ $key ];
	}

	/**
	 * Refusal count for raw (not yet normalised) checkout values.
	 *
	 * @param string $phone   Phone as typed.
	 * @param string $email   E-mail as typed.
	 * @param string $country Billing country.
	 * @return int
	 */
	public static function count_for( $phone, $email, $country = '' ) {
		return self::assess( $phone, $email, $country )['count'];
	}

	/**
	 * Whether the counted refusals reach the threshold.
	 *
	 * @param int    $count Refusal count.
	 * @param string $phone Phone as typed.
	 * @param string $email E-mail as typed.
	 * @return bool
	 */
	public static function is_risky( $count, $phone = '', $email = '' ) {
		$risky = $count >= (int) TAKRG_Settings::get( 'threshold' ) && $count > 0;
		return (bool) apply_filters( 'takrg_is_risky', $risky, $count, $phone, $email );
	}

	/**
	 * Runs a check. Any exception means "allow": a failure of this plugin must never stop a sale.
	 *
	 * @param callable $check    The check.
	 * @param mixed    $fallback What to return when the check fails.
	 * @return mixed
	 */
	private static function guard( $check, $fallback ) {
		try {
			return $check();
		} catch ( \Throwable $e ) {
			TAKRG_Log::add(
				'error',
				array(
					'detail' => get_class( $e ) . ': ' . $e->getMessage(),
				)
			);
			return $fallback;
		}
	}

	/**
	 * Billing values of the request in progress: phone, email, country. Looks at the Store API body (block
	 * checkout), the classic checkout form or its "post_data" (update_order_review), then the customer session.
	 *
	 * @return string[]
	 */
	public static function request_identity() {
		$phone   = '';
		$email   = '';
		$country = '';

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && function_exists( 'rest_get_server' ) ) {
			$body = json_decode( (string) rest_get_server()->get_raw_data(), true );
			if ( is_array( $body ) && isset( $body['billing_address'] ) && is_array( $body['billing_address'] ) ) {
				$b       = $body['billing_address'];
				$phone   = isset( $b['phone'] ) ? sanitize_text_field( (string) $b['phone'] ) : '';
				$email   = isset( $b['email'] ) ? sanitize_text_field( (string) $b['email'] ) : '';
				$country = isset( $b['country'] ) ? sanitize_text_field( (string) $b['country'] ) : '';
			}
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Read only; the checkout request is verified by WooCommerce. Values are sanitised and never stored from here.
		$post = array();
		if ( isset( $_POST['post_data'] ) ) {
			parse_str( wp_unslash( (string) $_POST['post_data'] ), $post ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed into an array and each value is sanitised below.
		}
		foreach ( array( 'billing_phone', 'billing_email', 'billing_country' ) as $field ) {
			if ( isset( $_POST[ $field ] ) ) {
				$post[ $field ] = sanitize_text_field( wp_unslash( (string) $_POST[ $field ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$phone   = '' !== $phone ? $phone : ( isset( $post['billing_phone'] ) && is_string( $post['billing_phone'] ) ? sanitize_text_field( $post['billing_phone'] ) : '' );
		$email   = '' !== $email ? $email : ( isset( $post['billing_email'] ) && is_string( $post['billing_email'] ) ? sanitize_text_field( $post['billing_email'] ) : '' );
		$country = '' !== $country ? $country : ( isset( $post['billing_country'] ) && is_string( $post['billing_country'] ) ? sanitize_text_field( $post['billing_country'] ) : '' );

		$customer = function_exists( 'WC' ) && WC() ? WC()->customer : null;
		if ( $customer ) {
			$phone   = '' !== $phone ? $phone : (string) $customer->get_billing_phone();
			$email   = '' !== $email ? $email : (string) $customer->get_billing_email();
			$country = '' !== $country ? $country : (string) $customer->get_billing_country();
		}
		return array( $phone, $email, $country );
	}

	/**
	 * Risk of the customer in the current request: array( risky, count ).
	 *
	 * @return array
	 */
	private static function request_risk() {
		list( $phone, $email, $country ) = self::request_identity();
		$a                               = self::assess( $phone, $email, $country );
		return array( $a['risky'], $a['count'] );
	}

	/**
	 * Action "hide": removes cash on delivery for risky customers. Works for the classic checkout and for the
	 * Store API (block checkout), because both ask WooCommerce for the available gateways.
	 *
	 * @param array $gateways Available gateways.
	 * @return array
	 */
	public static function filter_gateways( $gateways ) {
		if ( ! is_array( $gateways ) || ! isset( $gateways[ self::COD ] ) ) {
			return $gateways;
		}
		return self::guard(
			function () use ( $gateways ) {
				if ( 'hide' !== TAKRG_Settings::effective_action() || ( is_admin() && ! wp_doing_ajax() ) ) {
					return $gateways;
				}
				list( $risky ) = self::request_risk();
				if ( $risky ) {
					unset( $gateways[ self::COD ] );
				}
				return $gateways;
			},
			$gateways
		);
	}

	/**
	 * Neutral message shown to the customer.
	 *
	 * @return string
	 */
	public static function message() {
		return __( 'Cash on delivery is not available for this order. Please choose another payment method.', 'takeed-refusal-guard' );
	}

	/**
	 * Decides one checkout attempt: should cash on delivery be refused for this customer? Also feeds the safety
	 * breaker and the activity log. Never throws.
	 *
	 * @param string $phone   Phone as typed.
	 * @param string $email   E-mail as typed.
	 * @param string $country Billing country.
	 * @param string $method  Chosen payment method.
	 * @param bool   $record  Whether this attempt still has to be counted by the safety breaker.
	 * @return bool True when the plugin must refuse cash on delivery.
	 */
	private static function refuse_cod( $phone, $email, $country, $method, $record = true ) {
		return (bool) self::guard(
			function () use ( $phone, $email, $country, $method, $record ) {
				$intended = (string) TAKRG_Settings::get( 'action' );
				$live     = 'live' === TAKRG_Settings::get( 'mode' ) && ! TAKRG_Breaker::is_tripped();
				$a        = self::assess( $phone, $email, $country );
				$acts     = $a['risky'] && in_array( $intended, array( 'hide', 'notice' ), true );
				if ( $record && 'live' === TAKRG_Settings::get( 'mode' ) ) {
					TAKRG_Breaker::record( $a['key'], $acts );
				}
				if ( ! $acts ) {
					return false;
				}
				if ( self::COD !== $method ) {
					return false;
				}
				TAKRG_Log::add(
					$live ? 'applied' : 'would_apply',
					array(
						'action'   => $intended,
						'who'      => $a['who'],
						'refusals' => $a['count'],
					)
				);
				return $live;
			},
			false
		);
	}

	/**
	 * Classic checkout: refuse cash on delivery on submit (actions "hide" and "notice").
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Validation errors.
	 */
	public static function validate_classic( $data, $errors ) {
		if ( ! is_array( $data ) ) {
			return;
		}
		$method = isset( $data['payment_method'] ) ? (string) $data['payment_method'] : '';
		if ( self::refuse_cod( isset( $data['billing_phone'] ) ? (string) $data['billing_phone'] : '', isset( $data['billing_email'] ) ? (string) $data['billing_email'] : '', isset( $data['billing_country'] ) ? (string) $data['billing_country'] : '', $method ) ) {
			$errors->add( 'takrg_cod_unavailable', self::message() );
		}
	}

	/**
	 * Block checkout: counts the attempt for the safety breaker as soon as the Store API receives it, before
	 * WooCommerce itself may refuse the payment method (action "hide").
	 *
	 * @param mixed           $response Response so far.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed The response, unchanged.
	 */
	public static function record_store_api_attempt( $response, $handler, $request ) {
		unset( $handler );
		if ( $request instanceof WP_REST_Request && 'POST' === $request->get_method() && 1 === preg_match( '#^/wc/store/v\d+/checkout$#', $request->get_route() ) ) {
			self::guard(
				function () use ( $request ) {
					$b = $request->get_param( 'billing_address' );
					$b = is_array( $b ) ? $b : array();
					$a = self::assess( isset( $b['phone'] ) ? (string) $b['phone'] : '', isset( $b['email'] ) ? (string) $b['email'] : '', isset( $b['country'] ) ? (string) $b['country'] : '' );
					if ( 'live' === TAKRG_Settings::get( 'mode' ) ) {
						TAKRG_Breaker::record( $a['key'], $a['risky'] && in_array( TAKRG_Settings::get( 'action' ), array( 'hide', 'notice' ), true ) );
					}
				},
				null
			);
		}
		return $response;
	}

	/**
	 * Block checkout: refuse cash on delivery before the order is processed (actions "hide" and "notice").
	 *
	 * @param WC_Order        $order   Draft order.
	 * @param WP_REST_Request $request Store API request.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When cash on delivery is not allowed.
	 */
	public static function validate_store_api( $order, $request ) {
		$refuse = self::guard(
			function () use ( $order, $request ) {
				return self::refuse_cod( (string) $order->get_billing_phone(), (string) $order->get_billing_email(), (string) $order->get_billing_country(), (string) $request['payment_method'], false );
			},
			false
		);
		if ( $refuse && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'takrg_cod_unavailable', esc_html( self::message() ), 400 );
		}
	}

	/**
	 * Classic checkout: WooCommerce refreshes the order review when an address field changes, not when the phone
	 * or the e-mail changes. This one-line inline script asks for that refresh, so that "hide" and "notice" react
	 * as soon as the customer has typed the phone number or the e-mail. It loads no file and sends nothing anywhere.
	 */
	public static function refresh_script() {
		if ( 'tag' === TAKRG_Settings::effective_action() || ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		wp_add_inline_script( 'wc-checkout', "jQuery( function ( $ ) { $( document.body ).on( 'change', '#billing_phone, #billing_email', function () { $( document.body ).trigger( 'update_checkout' ); } ); } );" );
	}

	/**
	 * Markup of the notice slot: empty, or the neutral message for a risky customer.
	 *
	 * @return string
	 */
	private static function notice_html() {
		$inner = '';
		if ( 'notice' === TAKRG_Settings::effective_action() ) {
			list( $risky ) = self::request_risk();
			if ( $risky ) {
				$inner = '<div class="woocommerce-info takrg-notice">' . esc_html( self::message() ) . '</div>';
			}
		}
		return '<div class="takrg-notice-slot">' . $inner . '</div>';
	}

	/**
	 * Classic checkout, first page load: the slot above the payment methods (WooCommerce does not fire this hook
	 * during AJAX refreshes, so the slot is refreshed through notice_fragment()).
	 */
	public static function render_notice() {
		if ( 'notice' === TAKRG_Settings::effective_action() ) {
			echo wp_kses_post( self::guard( array( __CLASS__, 'notice_html' ), '' ) );
		}
	}

	/**
	 * Classic checkout, every refresh of the order review (phone or e-mail typed): updates the slot.
	 *
	 * @param array $fragments Fragments sent back to the checkout page.
	 * @return array
	 */
	public static function notice_fragment( $fragments ) {
		if ( 'notice' === TAKRG_Settings::effective_action() && is_array( $fragments ) ) {
			$html = self::guard( array( __CLASS__, 'notice_html' ), '' );
			if ( '' !== $html ) {
				$fragments['.takrg-notice-slot'] = wp_kses_post( $html );
			}
		}
		return $fragments;
	}

	/**
	 * Classic checkout: order created.
	 *
	 * @param int      $order_id Order id.
	 * @param array    $posted   Posted data.
	 * @param WC_Order $order    Order.
	 */
	public static function tag_classic( $order_id, $posted, $order ) {
		unset( $order_id, $posted );
		self::tag_order( $order );
	}

	/**
	 * Every action tags the order: order note plus the meta "_takrg_risk" (the refusal count).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function tag_order( $order ) {
		self::guard(
			function () use ( $order ) {
				if ( ! $order || $order->get_meta( '_takrg_risk' ) ) {
					return;
				}
				$a = self::assess( $order->get_billing_phone(), $order->get_billing_email(), $order->get_billing_country() );
				if ( ! $a['risky'] ) {
					return;
				}
				$count = $a['count'];
				$order->update_meta_data( '_takrg_risk', $count );
				/* translators: %d: number of refused cash-on-delivery orders. */
				$order->add_order_note( sprintf( _n( 'COD risk: this customer (phone or e-mail) refused %d earlier order.', 'COD risk: this customer (phone or e-mail) refused %d earlier orders.', $count, 'takeed-refusal-guard' ), $count ) );
				$order->save();
				TAKRG_Log::add(
					'tagged',
					array(
						'action'   => 'tag',
						'who'      => $a['who'],
						'refusals' => $count,
						'order_id' => $order->get_id(),
					)
				);
				do_action( 'takrg_order_tagged', $order, $count );
			},
			null
		);
	}
}
