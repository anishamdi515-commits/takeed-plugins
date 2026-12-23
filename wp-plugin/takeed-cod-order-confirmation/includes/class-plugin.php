<?php
/**
 * Wires the plugin together.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin bootstrap.
 */
final class Plugin {

	/**
	 * Order flow (shared by hooks, webhook and scheduler).
	 *
	 * @var Order_Flow|null
	 */
	private static $flow = null;

	/**
	 * Register all hooks. Runs on plugins_loaded; does nothing without WooCommerce.
	 */
	public static function boot() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_woocommerce_notice' ) );
			return;
		}
		$settings   = new Settings();
		$client     = new WhatsApp_Client( $settings );
		self::$flow = new Order_Flow( $settings, $client );
		$settings->register();
		self::$flow->register();
		( new Webhook_Controller( $settings, self::$flow ) )->register();
		( new Scheduler( $settings, $client, self::$flow ) )->register();
		( new Slip_Controller( $settings ) )->register();

		// Quick Confirm: wa.me button + signed links (works without the WhatsApp Cloud API), savings card, setup wizard.
		$quick = new Quick_Confirm( $settings, self::$flow );
		$quick->register();
		( new Quick_Admin( $settings, $quick ) )->register();
		( new Wizard( $settings, $quick ) )->register();

		// Meta Signal (Conversions API): off until the owner saves a dataset ID and a token and switches it on.
		$meta_settings = new Meta_Settings();
		$meta_log      = new Meta_Log();
		$meta_client   = new Meta_Client( $meta_settings );
		$meta_settings->register();
		( new Meta_Signal( $meta_settings, $meta_log, $meta_client ) )->register();
		( new Meta_Admin( $meta_settings, $meta_log, $meta_client ) )->register();
	}

	/**
	 * Order flow instance (null before boot).
	 *
	 * @return Order_Flow|null
	 */
	public static function flow() {
		return self::$flow;
	}

	/**
	 * Admin notice when WooCommerce is not active.
	 */
	public static function missing_woocommerce_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Takeed COD Buyer Confirmation for WooCommerce needs WooCommerce to be installed and active.', 'takeed-cod-order-confirmation' ) . '</p></div>';
	}
}
