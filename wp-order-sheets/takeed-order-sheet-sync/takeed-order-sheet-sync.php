<?php
/**
 * Plugin Name:       Takeed Order Sheet Sync for WooCommerce
 * Description:       Sends every WooCommerce order to your own Google Sheet through a small Google Apps Script you own. Retries up to 8 times, then keeps the order in the log with a Resend button. One row per order, no sign-in.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Takeed
 * Author URI:        https://profiles.wordpress.org/anishamdi/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       takeed-order-sheet-sync
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

define( 'TAKEOS_VERSION', '1.0.0' );
define( 'TAKEOS_FILE', __FILE__ );
define( 'TAKEOS_DIR', plugin_dir_path( __FILE__ ) );

require_once TAKEOS_DIR . 'includes/class-takeos-phone.php';
require_once TAKEOS_DIR . 'includes/class-takeos-cells.php';
require_once TAKEOS_DIR . 'includes/class-takeos-settings.php';
require_once TAKEOS_DIR . 'includes/class-takeos-columns.php';
require_once TAKEOS_DIR . 'includes/class-takeos-signer.php';
require_once TAKEOS_DIR . 'includes/class-takeos-backoff.php';
require_once TAKEOS_DIR . 'includes/class-takeos-queue.php';
require_once TAKEOS_DIR . 'includes/class-takeos-transport.php';
require_once TAKEOS_DIR . 'includes/class-takeos-scheduler.php';
require_once TAKEOS_DIR . 'includes/class-takeos-dispatcher.php';
require_once TAKEOS_DIR . 'includes/class-takeos-events.php';
require_once TAKEOS_DIR . 'includes/class-takeos-backfill.php';
require_once TAKEOS_DIR . 'includes/class-takeos-admin.php';
require_once TAKEOS_DIR . 'includes/class-takeos-plugin.php';

// Declare compatibility with WooCommerce High-Performance Order Storage and the Cart & Checkout blocks.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TAKEOS_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TAKEOS_FILE, true );
		}
	}
);

register_activation_hook( __FILE__, array( 'Takeos_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Takeos_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Takeos_Plugin', 'boot' ) );
