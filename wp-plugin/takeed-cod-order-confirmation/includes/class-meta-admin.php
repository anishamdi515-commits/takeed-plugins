<?php
/**
 * Meta Signal admin page: settings, token check, test event, conflicts and the last 200 events.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → Meta Signal. Capability manage_woocommerce on every request, a nonce on every button.
 * Meta is called only when the owner clicks "Check token" or "Send test event", never when the page loads.
 */
class Meta_Admin {

	const PAGE        = 'codcw-meta-signal';
	const OPT_CHECK   = 'codcw_meta_check';
	const OPT_TEST    = 'codcw_meta_test';
	const ACTION_TEST = 'codcw_meta_test';
	const ACTION_CHK  = 'codcw_meta_check';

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
	 * Hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_notices', array( $this, 'consent_notice' ) );
		add_action( 'admin_post_' . self::ACTION_CHK, array( $this, 'handle_check' ) );
		add_action( 'admin_post_' . self::ACTION_TEST, array( $this, 'handle_test' ) );
	}

	/**
	 * Visible notice while the module is on but paused for lack of a consent decision. Shown to the people who can fix it.
	 */
	public function consent_notice() {
		if ( ! current_user_can( Meta_Settings::CAPABILITY ) || ! $this->settings->consent_paused() ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'Meta Signal: events are paused because no consent plugin reports the consent of each buyer.', 'takeed-cod-order-confirmation' ); ?></strong>
				<a href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Open Meta Signal', 'takeed-cod-order-confirmation' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Submenu under WooCommerce, next to the plugin's own settings.
	 */
	public function add_page() {
		add_submenu_page(
			'woocommerce',
			__( 'Meta Signal', 'takeed-cod-order-confirmation' ),
			__( 'Meta Signal', 'takeed-cod-order-confirmation' ),
			Meta_Settings::CAPABILITY,
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Page URL.
	 *
	 * @return string
	 */
	public static function page_url() {
		return add_query_arg( array( 'page' => self::PAGE ), admin_url( 'admin.php' ) );
	}

	/**
	 * Capability and nonce of a button. Dies (403) when either is missing.
	 *
	 * @param string $action Nonce action.
	 */
	public function authorize( $action ) {
		if ( ! current_user_can( Meta_Settings::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'takeed-cod-order-confirmation' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * "Check token" button.
	 */
	public function handle_check() {
		$this->authorize( self::ACTION_CHK );
		$this->run_check();
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * "Send test event" button.
	 */
	public function handle_test() {
		$this->authorize( self::ACTION_TEST );
		$code = isset( $_POST['test_event_code'] ) && is_string( $_POST['test_event_code'] ) ? sanitize_text_field( wp_unslash( $_POST['test_event_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in authorize().
		$this->run_test( $code );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Ask Meta whether the saved token can read the saved dataset, and keep the answer.
	 *
	 * @return array{ok: bool, message: string, time: int}
	 */
	public function run_check() {
		if ( '' === (string) $this->settings->get( 'pixel_id' ) || '' === (string) $this->settings->get( 'access_token' ) ) {
			$result = array(
				'ok'      => false,
				'message' => __( 'Save the dataset ID and the access token first.', 'takeed-cod-order-confirmation' ),
				'time'    => time(),
			);
		} else {
			$answer = $this->client->check_token();
			$result = array(
				'ok'      => $answer['ok'],
				'message' => $answer['summary'],
				'time'    => time(),
			);
			if ( ! empty( $answer['inconclusive'] ) ) {
				// Not a failure: Meta does not let this kind of token read the dataset. A test event is the proof.
				$result['inconclusive'] = true;
				$result['message']      = __( 'Meta did not allow reading the dataset with this token. This is normal for a Conversions API token. Use Send test event with your test code to verify.', 'takeed-cod-order-confirmation' );
			}
		}
		update_option( self::OPT_CHECK, $result, false );
		return $result;
	}

	/**
	 * Send one Purchase with made-up hashed data (a fake buyer on example.com), always flagged with Meta's
	 * test_event_code, so it shows in Events Manager → Test events and never counts as a real purchase. Without a code
	 * nothing is sent. The code typed in the field wins, else the saved one.
	 *
	 * @param string $code Test code from Events Manager.
	 * @return array{ok: bool, message: string, time: int}
	 */
	public function run_test( $code ) {
		$code = substr( preg_replace( '/[^A-Za-z0-9]/', '', (string) $code ), 0, 40 );
		if ( '' === $code ) {
			$code = preg_replace( '/[^A-Za-z0-9]/', '', (string) $this->settings->get( 'test_event_code' ) );
		} elseif ( $code !== (string) $this->settings->get( 'test_event_code' ) ) {
			// The owner's test code is kept with the settings: the button works again with an empty field.
			update_option( Meta_Settings::OPTION, array_merge( $this->settings->all(), array( 'test_event_code' => $code ) ) );
		}
		if ( '' === $code ) {
			$result = array(
				'ok'      => false,
				'message' => __( 'Type the test code from Events Manager → Test events (for example TEST12345).', 'takeed-cod-order-confirmation' ),
				'time'    => time(),
			);
		} elseif ( '' === (string) $this->settings->get( 'pixel_id' ) || '' === (string) $this->settings->get( 'access_token' ) ) {
			$result = array(
				'ok'      => false,
				'message' => __( 'Save the dataset ID and the access token first.', 'takeed-cod-order-confirmation' ),
				'time'    => time(),
			);
		} else {
			$now      = time();
			$event_id = 'codcw-test-' . $now;
			$ip       = class_exists( '\WC_Geolocation' ) ? (string) \WC_Geolocation::get_ip_address() : '';
			$ua       = function_exists( 'wc_get_user_agent' ) ? (string) wc_get_user_agent() : '';
			$currency = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : 'USD';
			$event    = Meta_Payload::event(
				'Purchase',
				$now,
				$event_id,
				Meta_Payload::user_data(
					array(
						'email' => 'test@example.com',
						'phone' => '21600000000',
						'ip'    => false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '',
						'ua'    => substr( sanitize_text_field( $ua ), 0, 500 ),
					)
				),
				(string) wc_get_checkout_url(),
				array(
					'value'    => 99.0,
					'currency' => 1 === preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : 'USD',
				)
			);
			$answer   = $this->client->send_event( $event, $code );
			$row      = $this->log->claim( 0, 'Purchase', 'test', $event_id, $now, $answer['ok'] ? Meta_Log::STATUS_SENT : Meta_Log::STATUS_FAILED, $answer['summary'], 'test:' . $event_id . ':' . wp_rand() );
			unset( $row );
			$result = array(
				'ok'      => $answer['ok'],
				'message' => $answer['summary'],
				'time'    => $now,
			);
		}
		update_option( self::OPT_TEST, $result, false );
		return $result;
	}

	/**
	 * Active plugins that also send Purchase to Meta, found by class, function or constant (never by file name).
	 *
	 * @return string[] Plugin names.
	 */
	public static function conflicts() {
		$detectors = array(
			'Meta for WooCommerce (Facebook)'     => class_exists( 'WC_Facebookcommerce' ) || function_exists( 'facebook_for_woocommerce' ),
			'PixelYourSite'                       => function_exists( 'PixelYourSite\PYS' ) || class_exists( 'PixelYourSite\PYS' ) || defined( 'PYS_FREE_VERSION' ),
			'Facebook for WordPress (Meta Pixel)' => class_exists( 'FacebookPixelPlugin\FacebookForWordpress' ),
			'Pixel Caffeine'                      => defined( 'AEPC_PIXEL_VERSION' ),
			'Pixel Manager for WooCommerce'       => class_exists( 'WCPM' ),
			'Conversios'                          => class_exists( 'Enhanced_Ecommerce_Google_Analytics' ),
		);
		$found     = array_keys( array_filter( $detectors ) );
		/**
		 * Other plugins that send a Purchase to Meta. Add a name here to show it in the warning.
		 *
		 * @param string[] $found Plugin names found.
		 */
		$found = apply_filters( 'codcw_meta_conflicts', $found );
		return is_array( $found ) ? array_values( array_map( 'strval', $found ) ) : array();
	}

	/**
	 * Status label of an event row.
	 *
	 * @return array<string, string>
	 */
	private static function status_labels() {
		return array(
			Meta_Log::STATUS_QUEUED  => __( 'Queued', 'takeed-cod-order-confirmation' ),
			Meta_Log::STATUS_RETRY   => __( 'Retry', 'takeed-cod-order-confirmation' ),
			Meta_Log::STATUS_SENT    => __( 'Sent', 'takeed-cod-order-confirmation' ),
			Meta_Log::STATUS_FAILED  => __( 'Failed', 'takeed-cod-order-confirmation' ),
			Meta_Log::STATUS_SKIPPED => __( 'Skipped', 'takeed-cod-order-confirmation' ),
			Meta_Log::STATUS_TOO_OLD => __( 'Too old', 'takeed-cod-order-confirmation' ),
		);
	}

	/**
	 * One short human phrase: why an event was sent, skipped, retried or given up.
	 *
	 * @param array $row Log row.
	 * @return string
	 */
	public static function why( array $row ) {
		$status = isset( $row['status'] ) ? (string) $row['status'] : '';
		$reason = isset( $row['reason'] ) ? (string) $row['reason'] : '';
		$stage  = isset( $row['stage'] ) ? (string) $row['stage'] : '';
		$event  = isset( $row['event_name'] ) ? (string) $row['event_name'] : '';
		switch ( $status ) {
			case Meta_Log::STATUS_SENT:
				if ( 'test' === $stage ) {
					return __( 'Sent: test event', 'takeed-cod-order-confirmation' );
				}
				if ( 'Lead' === $event ) {
					return __( 'Sent: order placed', 'takeed-cod-order-confirmation' );
				}
				return 'delivered' === $stage
					? __( 'Sent: order reached the delivered status', 'takeed-cod-order-confirmation' )
					: __( 'Sent: buyer confirmed on WhatsApp', 'takeed-cod-order-confirmation' );
			case Meta_Log::STATUS_QUEUED:
				return __( 'Waiting in the queue', 'takeed-cod-order-confirmation' );
			case Meta_Log::STATUS_RETRY:
				return __( 'Meta or the network did not answer: trying again later', 'takeed-cod-order-confirmation' );
			case Meta_Log::STATUS_FAILED:
				return __( 'Failed: Meta refused it or gave up (see the response)', 'takeed-cod-order-confirmation' );
			case Meta_Log::STATUS_TOO_OLD:
				return __( 'Skipped: older than 7 days', 'takeed-cod-order-confirmation' );
		}
		$phrases = array(
			'no_consent'    => __( 'Skipped: consent not given', 'takeed-cod-order-confirmation' ),
			'no_record'     => __( 'Skipped: order was placed before Meta Signal was on', 'takeed-cod-order-confirmation' ),
			'order_blocked' => __( 'Skipped: order cancelled, failed or refunded before confirmation', 'takeed-cod-order-confirmation' ),
			'module_off'    => __( 'Skipped: Meta Signal was switched off', 'takeed-cod-order-confirmation' ),
			'order_gone'    => __( 'Skipped: the order no longer exists', 'takeed-cod-order-confirmation' ),
			'no_match'      => __( 'Skipped: no phone, e-mail or name Meta can match', 'takeed-cod-order-confirmation' ),
			'no_value'      => __( 'Skipped: the order has no total or currency', 'takeed-cod-order-confirmation' ),
		);
		return isset( $phrases[ $reason ] ) ? $phrases[ $reason ] : __( 'Skipped (see the response)', 'takeed-cod-order-confirmation' );
	}

	/**
	 * Text from a stored answer of Meta, with the token blanked out (defence in depth: it is redacted before it is stored too).
	 *
	 * @param mixed $text Stored text.
	 * @return string
	 */
	private function safe( $text ) {
		$token = (string) $this->settings->get( 'access_token' );
		$text  = (string) $text;
		return '' === $token ? $text : str_replace( $token, '***', $text );
	}

	/**
	 * Status badge: a symbol and a word, never colour alone.
	 *
	 * @param bool   $ok    Green or red.
	 * @param string $label Text.
	 * @return string HTML (escaped).
	 */
	private static function badge( $ok, $label ) {
		return '<strong style="color:' . ( $ok ? '#007017' : '#b32d2e' ) . '">' . ( $ok ? '&#10003; ' : '&#10007; ' ) . esc_html( $label ) . '</strong>';
	}

	/**
	 * The page.
	 */
	public function render_page() {
		if ( ! current_user_can( Meta_Settings::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'takeed-cod-order-confirmation' ), '', array( 'response' => 403 ) );
		}
		$s         = $this->settings->all();
		$name      = Meta_Settings::OPTION;
		$check     = get_option( self::OPT_CHECK );
		$test      = get_option( self::OPT_TEST );
		$conflicts = self::conflicts();
		$has_token = '' !== (string) $s['access_token'];
		$labels    = self::status_labels();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Meta Signal', 'takeed-cod-order-confirmation' ); ?></h1>
			<p><?php esc_html_e( 'The Meta pixel counts a cash-on-delivery order as a purchase the moment it is placed, so Meta learns from orders that are later refused. Meta Signal sends Meta the real signal instead: a Purchase only when the buyer confirms on WhatsApp (or the order is delivered). It uses your own dataset ID and your own Conversions API token.', 'takeed-cod-order-confirmation' ); ?></p>

			<?php if ( $this->settings->consent_paused() ) : ?>
				<div class="notice notice-warning inline">
					<p><strong><?php esc_html_e( 'Events are paused: no consent plugin reports the consent of each buyer.', 'takeed-cod-order-confirmation' ); ?></strong> <?php esc_html_e( 'Install a cookie consent plugin that supports the WP Consent API. Data of a buyer is then sent only when that buyer accepted the "marketing" category.', 'takeed-cod-order-confirmation' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $conflicts ) : ?>
				<div class="notice notice-warning inline">
					<p><strong><?php esc_html_e( 'Another plugin may send a Purchase to Meta as well:', 'takeed-cod-order-confirmation' ); ?></strong> <?php echo esc_html( implode( ', ', $conflicts ) ); ?></p>
					<p><?php esc_html_e( 'Meta would then count two purchases for one order, and the early one is the fake one. To avoid it: in that plugin, turn off the Purchase event (browser and Conversions API) for cash-on-delivery orders, or turn off its Conversions API Purchase, and keep the Purchase from Meta Signal. Meta Signal never changes another plugin.', 'takeed-cod-order-confirmation' ); ?></p>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( Meta_Settings::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Meta Signal', 'takeed-cod-order-confirmation' ); ?></th>
						<td>
							<label for="codcw-meta-enabled">
								<input type="checkbox" id="codcw-meta-enabled" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( '1', (string) $s['enabled'] ); ?> />
								<?php esc_html_e( 'Send events to Meta (off by default)', 'takeed-cod-order-confirmation' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Nothing is sent until this is on and both the dataset ID and the token below are saved. Only cash-on-delivery orders are looked at.', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Consent', 'takeed-cod-order-confirmation' ); ?></th>
						<td>
							<p>
								<?php
								if ( null === Meta_Signal::consent_signal() ) {
									esc_html_e( 'No consent signal found: nothing is sent.', 'takeed-cod-order-confirmation' );
								} else {
									esc_html_e( 'A consent signal is connected: each buyer\'s own choice decides.', 'takeed-cod-order-confirmation' );
								}
								?>
							</p>
							<p class="description"><?php esc_html_e( 'Meta only receives the data of a buyer who accepted the "marketing" category in a consent plugin that supports the WP Consent API (developers: the codcw_meta_consent filter can give the decision for an order). A buyer who refused, or a site with no consent signal, sends nothing. There is no setting that replaces the consent of each buyer.', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="codcw-meta-pixel-id"><?php esc_html_e( 'Pixel / dataset ID', 'takeed-cod-order-confirmation' ); ?></label></th>
						<td>
							<input type="text" id="codcw-meta-pixel-id" class="regular-text" dir="ltr" autocomplete="off" inputmode="numeric" name="<?php echo esc_attr( $name ); ?>[pixel_id]" value="<?php echo esc_attr( $s['pixel_id'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Your own ID, from Meta Events Manager → Data sources.', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="codcw-meta-token"><?php esc_html_e( 'Conversions API access token', 'takeed-cod-order-confirmation' ); ?></label></th>
						<td>
							<input type="password" id="codcw-meta-token" class="regular-text" dir="ltr" autocomplete="off" name="<?php echo esc_attr( $name ); ?>[access_token]" value="" />
							<?php if ( $has_token ) : ?>
								<span class="description"><?php esc_html_e( '(saved)', 'takeed-cod-order-confirmation' ); ?></span>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Generate it in Events Manager → Settings → Conversions API. Leave empty to keep the saved token. It is never shown again.', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="codcw-meta-stage"><?php esc_html_e( 'Send the Purchase when', 'takeed-cod-order-confirmation' ); ?></label></th>
						<td>
							<select id="codcw-meta-stage" name="<?php echo esc_attr( $name ); ?>[stage]">
								<option value="<?php echo esc_attr( Meta_Settings::STAGE_CONFIRMED ); ?>" <?php selected( $this->settings->stage(), Meta_Settings::STAGE_CONFIRMED ); ?>><?php esc_html_e( 'The buyer confirms on WhatsApp (default)', 'takeed-cod-order-confirmation' ); ?></option>
								<option value="<?php echo esc_attr( Meta_Settings::STAGE_DELIVERED ); ?>" <?php selected( $this->settings->stage(), Meta_Settings::STAGE_DELIVERED ); ?>><?php esc_html_e( 'The order is delivered', 'takeed-cod-order-confirmation' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'One Purchase per order, never more. If the order is cancelled, failed or refunded first, no Purchase is sent. Meta has no refund event: once a Purchase is sent it stays, so choose "delivered" if buyers often refuse after confirming. A delivered order also sends its Purchase when you chose "confirms".', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="codcw-meta-delivered"><?php esc_html_e( 'Delivered order status', 'takeed-cod-order-confirmation' ); ?></label></th>
						<td>
							<select id="codcw-meta-delivered" name="<?php echo esc_attr( $name ); ?>[delivered_status]">
								<?php foreach ( Meta_Settings::delivered_choices() as $slug => $label ) : ?>
									<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $this->settings->delivered_status(), $slug ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Diagnostics', 'takeed-cod-order-confirmation' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Token', 'takeed-cod-order-confirmation' ); ?></th>
					<td>
						<?php if ( is_array( $check ) && isset( $check['ok'] ) ) : ?>
							<?php if ( ! empty( $check['inconclusive'] ) ) : ?>
								<strong style="color:#996800">&#9888; <?php esc_html_e( 'Not conclusive', 'takeed-cod-order-confirmation' ); ?></strong>
							<?php else : ?>
								<?php echo self::badge( (bool) $check['ok'], $check['ok'] ? __( 'Token accepted by Meta', 'takeed-cod-order-confirmation' ) : __( 'Token not accepted', 'takeed-cod-order-confirmation' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes. ?>
							<?php endif; ?>
							<span class="description"><?php echo esc_html( isset( $check['message'] ) ? $this->safe( $check['message'] ) : '' ); ?> <?php echo esc_html( isset( $check['time'] ) ? wp_date( 'Y-m-d H:i', (int) $check['time'] ) : '' ); ?></span>
						<?php else : ?>
							<span class="description"><?php esc_html_e( 'Not checked yet. Meta is only called when you click the button.', 'takeed-cod-order-confirmation' ); ?></span>
						<?php endif; ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-block-start:8px">
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CHK ); ?>" />
							<?php wp_nonce_field( self::ACTION_CHK ); ?>
							<button type="submit" class="button"><?php esc_html_e( 'Check token', 'takeed-cod-order-confirmation' ); ?></button>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="codcw-meta-test-code"><?php esc_html_e( 'Test event', 'takeed-cod-order-confirmation' ); ?></label></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_TEST ); ?>" />
							<?php wp_nonce_field( self::ACTION_TEST ); ?>
							<input type="text" id="codcw-meta-test-code" name="test_event_code" class="regular-text" dir="ltr" autocomplete="off" value="<?php echo esc_attr( (string) $this->settings->get( 'test_event_code' ) ); ?>" placeholder="TEST12345" />
							<button type="submit" class="button"><?php esc_html_e( 'Send test event', 'takeed-cod-order-confirmation' ); ?></button>
						</form>
						<p class="description"><?php esc_html_e( 'Sends one Purchase with made-up hashed data and your own IP address and browser, always with the test code from Events Manager → Test events, so it never counts as a real purchase. The code is saved with the settings.', 'takeed-cod-order-confirmation' ); ?></p>
						<?php if ( is_array( $test ) && isset( $test['ok'] ) ) : ?>
							<p>
								<?php echo self::badge( (bool) $test['ok'], $test['ok'] ? __( 'Test event received', 'takeed-cod-order-confirmation' ) : __( 'Test event failed', 'takeed-cod-order-confirmation' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes. ?>
								<span class="description"><?php echo esc_html( isset( $test['message'] ) ? $this->safe( $test['message'] ) : '' ); ?> <?php echo esc_html( isset( $test['time'] ) ? wp_date( 'Y-m-d H:i', (int) $test['time'] ) : '' ); ?></span>
							</p>
						<?php endif; ?>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Last 200 events', 'takeed-cod-order-confirmation' ); ?></h2>
			<div style="overflow-x:auto"><table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Time', 'takeed-cod-order-confirmation' ); ?></th>
						<th><?php esc_html_e( 'Order', 'takeed-cod-order-confirmation' ); ?></th>
						<th><?php esc_html_e( 'Event', 'takeed-cod-order-confirmation' ); ?></th>
						<th><?php esc_html_e( 'Stage', 'takeed-cod-order-confirmation' ); ?></th>
						<th><?php esc_html_e( 'Status', 'takeed-cod-order-confirmation' ); ?></th>
						<th><?php esc_html_e( 'Why', 'takeed-cod-order-confirmation' ); ?></th>
						<th><?php esc_html_e( 'Meta response', 'takeed-cod-order-confirmation' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $this->log->recent( Meta_Log::SHOW ) as $row ) : ?>
						<tr>
							<td dir="ltr"><?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $row['updated_at'] ) ); ?></td>
							<td dir="ltr"><?php echo (int) $row['order_id'] ? esc_html( '#' . (int) $row['order_id'] ) : '&mdash;'; ?></td>
							<td><?php echo esc_html( $row['event_name'] ); ?></td>
							<td><?php echo esc_html( $row['stage'] ); ?></td>
							<td><?php echo esc_html( isset( $labels[ $row['status'] ] ) ? $labels[ $row['status'] ] : $row['status'] ); ?><?php echo (int) $row['attempts'] > 1 ? esc_html( ' (' . (int) $row['attempts'] . ')' ) : ''; ?></td>
							<td><?php echo esc_html( self::why( $row ) ); ?></td>
							<td><?php echo esc_html( $this->safe( $row['summary'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table></div>

			<h2><?php esc_html_e( 'Deduplicating with your browser Pixel', 'takeed-cod-order-confirmation' ); ?></h2>
			<p><?php esc_html_e( 'If your Pixel also fires a Lead when an order is placed, give it the same event ID as the server Lead so Meta counts it once: eventID: window.codcwMetaEventId (set on the checkout and thank-you pages), or the filter codcw_meta_lead_event_id. The Purchase never shares an ID with the browser, on purpose.', 'takeed-cod-order-confirmation' ); ?></p>
		</div>
		<?php
	}
}
