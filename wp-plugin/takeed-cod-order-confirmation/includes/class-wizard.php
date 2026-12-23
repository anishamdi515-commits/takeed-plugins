<?php
/**
 * Setup wizard shown once after activation: three skippable steps, no external call.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Step 1: store WhatsApp number. Step 2: cost of a refused parcel. Step 3: message language and a test to yourself.
 */
final class Wizard {

	const PAGE        = 'codcw-setup';
	const OPT_DONE    = 'codcw_wizard_done';
	const OPT_GO      = 'codcw_wizard_redirect';
	const ACTION_SAVE = 'codcw_wizard_save';
	const ACTION_SKIP = 'codcw_wizard_skip';
	const STEPS       = 3;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Quick Confirm service.
	 *
	 * @var Quick_Confirm
	 */
	private $quick;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings Settings.
	 * @param Quick_Confirm $quick    Service.
	 */
	public function __construct( Settings $settings, Quick_Confirm $quick ) {
		$this->settings = $settings;
		$this->quick    = $quick;
	}

	/**
	 * Activation hook: ask for one redirect to the wizard (only the first time).
	 */
	public static function on_activation() {
		if ( ! get_option( self::OPT_DONE ) ) {
			// The user who activated gets the wizard; with no user (WP-CLI, auto-activation) the first manager does.
			$user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
			update_option( self::OPT_GO, $user > 0 ? (string) $user : 'any' );
		}
	}

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::ACTION_SKIP, array( $this, 'handle_skip' ) );
	}

	/**
	 * Submenu.
	 */
	public function add_page() {
		add_submenu_page( 'woocommerce', __( 'Quick Confirm setup', 'takeed-cod-order-confirmation' ), __( 'Quick Confirm setup', 'takeed-cod-order-confirmation' ), Settings::CAPABILITY, self::PAGE, array( $this, 'render' ) );
	}

	/**
	 * Where to send the admin right after activation ('' = nowhere). Consumes the one-time flag.
	 *
	 * @return string
	 */
	public function redirect_target() {
		$go = (string) get_option( self::OPT_GO );
		$me = (int) get_current_user_id();
		if ( '' === $go || ( 'any' !== $go && $me !== (int) $go ) ) {
			return '';
		}
		delete_option( self::OPT_GO );
		if ( get_option( self::OPT_DONE ) || ! current_user_can( Settings::CAPABILITY ) || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only skips the redirect.
			return '';
		}
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * Go to the wizard once after activation (never on bulk activation or AJAX).
	 */
	public function maybe_redirect() {
		$url = $this->redirect_target();
		if ( '' !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * Mark the wizard as finished or skipped.
	 */
	private function finish() {
		update_option( self::OPT_DONE, '1' );
	}

	/**
	 * Save one step. Returns what the handler should do next.
	 *
	 * @param int    $step  Step 1..3.
	 * @param array  $post  Unslashed POST values.
	 * @param string $name  Name of the admin to greet in the test message.
	 * @return array{redirect: string, whatsapp: string}
	 */
	public function do_save( $step, array $post, $name = '' ) {
		$old   = $this->settings->all();
		$input = array();
		if ( 1 === $step ) {
			$input['store_whatsapp'] = isset( $post['store_whatsapp'] ) ? (string) $post['store_whatsapp'] : '';
		} elseif ( 2 === $step ) {
			$input['shipping_cost']     = isset( $post['shipping_cost'] ) ? (string) $post['shipping_cost'] : '';
			$input['shipping_currency'] = isset( $post['shipping_currency'] ) ? (string) $post['shipping_currency'] : '';
		} elseif ( 3 === $step ) {
			$input['qc_template'] = isset( $post['qc_template'] ) ? (string) $post['qc_template'] : '';
		}
		$clean = $this->settings->sanitize_quick( $input, $old );
		update_option( Settings::OPTION, array_merge( $old, $clean ) );
		if ( 3 === $step && ! empty( $post['codcw_test'] ) ) {
			$phone = preg_replace( '/\D+/', '', isset( $post['test_phone'] ) ? (string) $post['test_phone'] : '' );
			if ( strlen( $phone ) < 8 || strlen( $phone ) > 15 ) {
				return array(
					'redirect' => add_query_arg(
						array(
							'page'        => self::PAGE,
							'step'        => 3,
							'codcw_error' => 'phone',
						),
						admin_url( 'admin.php' )
					),
					'whatsapp' => '',
				);
			}
			return array(
				'redirect' => '',
				'whatsapp' => Quick_Confirm::wa_url( $phone, $this->quick->sample_message( $name ) ),
			);
		}
		if ( $step >= self::STEPS ) {
			$this->finish();
			return array(
				'redirect' => admin_url( 'admin.php?page=' . Quick_Admin::PAGE_QUEUE ),
				'whatsapp' => '',
			);
		}
		return array(
			'redirect' => add_query_arg(
				array(
					'page' => self::PAGE,
					'step' => $step + 1,
				),
				admin_url( 'admin.php' )
			),
			'whatsapp' => '',
		);
	}

	/**
	 * Handle the admin-post action that saves a step.
	 */
	public function handle_save() {
		check_admin_referer( self::ACTION_SAVE );
		if ( ! current_user_can( Settings::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'takeed-cod-order-confirmation' ), '', array( 'response' => 403 ) );
		}
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked above; every field is sanitized in Settings::sanitize_quick() or by digit filters.
		$step = isset( $post['step'] ) ? min( self::STEPS, max( 1, absint( $post['step'] ) ) ) : 1;
		$user = wp_get_current_user();
		$out  = $this->do_save( $step, is_array( $post ) ? $post : array(), isset( $user->display_name ) ? (string) $user->display_name : '' );
		if ( '' !== $out['whatsapp'] ) {
			add_filter(
				'allowed_redirect_hosts',
				static function ( $hosts ) {
					$hosts[] = 'wa.me';
					return $hosts;
				}
			);
			wp_safe_redirect( $out['whatsapp'] );
		} else {
			wp_safe_redirect( $out['redirect'] );
		}
		exit;
	}

	/**
	 * Handle the admin-post action that skips the wizard.
	 */
	public function handle_skip() {
		check_admin_referer( self::ACTION_SKIP );
		if ( ! current_user_can( Settings::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'takeed-cod-order-confirmation' ), '', array( 'response' => 403 ) );
		}
		$this->finish();
		wp_safe_redirect( admin_url( 'admin.php?page=' . Quick_Admin::PAGE_QUEUE ) );
		exit;
	}

	/**
	 * Wizard page.
	 */
	public function render() {
		if ( ! current_user_can( Settings::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'takeed-cod-order-confirmation' ) );
		}
		$step  = isset( $_GET['step'] ) ? min( self::STEPS, max( 1, absint( wp_unslash( $_GET['step'] ) ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the step shown.
		$error = isset( $_GET['codcw_error'] ) && is_string( $_GET['codcw_error'] ) ? sanitize_key( wp_unslash( $_GET['codcw_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a message.
		$s     = $this->settings->all();
		echo '<div class="wrap"><h1>' . esc_html__( 'Quick Confirm setup', 'takeed-cod-order-confirmation' ) . '</h1>';
		/* translators: 1: current step, 2: number of steps. */
		echo '<p><strong>' . esc_html( sprintf( __( 'Step %1$d of %2$d', 'takeed-cod-order-confirmation' ), $step, self::STEPS ) ) . '</strong></p>';
		if ( 'phone' === $error ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Enter your own WhatsApp number with the country code (digits only).', 'takeed-cod-order-confirmation' ) . '</p></div>';
		}
		echo '<div class="codcw-card"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_SAVE ) . '" /><input type="hidden" name="step" value="' . esc_attr( (string) $step ) . '" />';
		wp_nonce_field( self::ACTION_SAVE );
		if ( 1 === $step ) {
			echo '<h2>' . esc_html__( 'Your store WhatsApp number', 'takeed-cod-order-confirmation' ) . '</h2>';
			echo '<p>' . esc_html__( 'Buyers see a contact button with this number on the page they land on after pressing a confirm or cancel link. Digits with the country code, for example 21620123456.', 'takeed-cod-order-confirmation' ) . '</p>';
			echo '<p><input type="text" class="regular-text" dir="ltr" inputmode="tel" name="store_whatsapp" aria-label="' . esc_attr__( 'Store WhatsApp number', 'takeed-cod-order-confirmation' ) . '" value="' . esc_attr( (string) $s['store_whatsapp'] ) . '" /></p>';
		} elseif ( 2 === $step ) {
			echo '<h2>' . esc_html__( 'What does a refused parcel cost you?', 'takeed-cod-order-confirmation' ) . '</h2>';
			echo '<p>' . esc_html__( 'The average round-trip shipping cost you pay when a buyer refuses a parcel. It is only used for an estimate of the money saved on the dashboard.', 'takeed-cod-order-confirmation' ) . '</p>';
			echo '<p><input type="text" class="small-text" dir="ltr" inputmode="decimal" name="shipping_cost" aria-label="' . esc_attr__( 'Cost', 'takeed-cod-order-confirmation' ) . '" value="' . esc_attr( (string) $s['shipping_cost'] ) . '" /> ';
			echo '<input type="text" class="small-text" dir="ltr" maxlength="3" name="shipping_currency" aria-label="' . esc_attr__( 'Currency code', 'takeed-cod-order-confirmation' ) . '" value="' . esc_attr( (string) $s['shipping_currency'] ) . '" placeholder="' . esc_attr( $this->settings->shipping_currency() ) . '" /></p>';
		} else {
			echo '<h2>' . esc_html__( 'Message language and a test', 'takeed-cod-order-confirmation' ) . '</h2>';
			echo '<p><select name="qc_template" aria-label="' . esc_attr__( 'Message language / dialect', 'takeed-cod-order-confirmation' ) . '">';
			foreach ( Quick_Templates::defaults() as $key => $def ) {
				echo '<option value="' . esc_attr( $key ) . '"' . ( Quick_Templates::normalize_key( $s['qc_template'] ) === $key ? ' selected="selected"' : '' ) . '>' . esc_html( $def['label'] ) . '</option>';
			}
			echo '</select></p>';
			echo '<p>' . esc_html__( 'Send a test message to your own WhatsApp: it uses a made-up order, and its confirm and cancel links open a clearly marked preview that changes nothing.', 'takeed-cod-order-confirmation' ) . '</p>';
			echo '<p><input type="text" class="regular-text" dir="ltr" inputmode="tel" name="test_phone" aria-label="' . esc_attr__( 'Your WhatsApp number', 'takeed-cod-order-confirmation' ) . '" placeholder="21620123456" /> ';
			echo '<button type="submit" class="button" name="codcw_test" value="1" formtarget="_blank">' . esc_html__( 'Send a test to myself', 'takeed-cod-order-confirmation' ) . '</button></p>';
		}
		echo '<p><button type="submit" class="button button-primary">' . esc_html( $step >= self::STEPS ? __( 'Finish', 'takeed-cod-order-confirmation' ) : __( 'Save and continue', 'takeed-cod-order-confirmation' ) ) . '</button> ';
		echo '<a class="button-link" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_SKIP ), self::ACTION_SKIP ) ) . '">' . esc_html__( 'Skip setup', 'takeed-cod-order-confirmation' ) . '</a></p>';
		echo '</form></div></div>';
	}
}
