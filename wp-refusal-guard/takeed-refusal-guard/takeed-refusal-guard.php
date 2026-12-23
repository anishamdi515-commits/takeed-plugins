<?php
/**
 * Plugin Name:       Takeed Refusal Guard for WooCommerce
 * Description:       Remembers customers who refused a cash-on-delivery parcel and flags, or limits, cash on delivery on their next order. Built-in phone formats for Tunisia, Morocco, Algeria, Egypt and the Gulf.
 * Version:           1.1.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Anis Hamdi
 * Author URI:        https://profiles.wordpress.org/anishamdi/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       takeed-refusal-guard
 * Domain Path:       /languages
 * WC requires at least: 7.1
 * WC tested up to:   11.3
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

define( 'TAKRG_VERSION', '1.1.1' );
define( 'TAKRG_FILE', __FILE__ );
define( 'TAKRG_DIR', plugin_dir_path( __FILE__ ) );

require_once TAKRG_DIR . 'includes/class-takrg-phone.php';
require_once TAKRG_DIR . 'includes/class-takrg-settings.php';
require_once TAKRG_DIR . 'includes/class-takrg-rules.php';
require_once TAKRG_DIR . 'includes/class-takrg-log.php';
require_once TAKRG_DIR . 'includes/class-takrg-breaker.php';
require_once TAKRG_DIR . 'includes/class-takrg-store.php';
require_once TAKRG_DIR . 'includes/class-takrg-recorder.php';
require_once TAKRG_DIR . 'includes/class-takrg-checkout.php';
require_once TAKRG_DIR . 'includes/class-takrg-admin.php';
require_once TAKRG_DIR . 'includes/class-takrg-privacy.php';
require_once TAKRG_DIR . 'includes/class-takrg-plugin.php';
require_once TAKRG_DIR . 'includes/functions.php';

// Declare compatibility with WooCommerce High-Performance Order Storage and the Cart & Checkout blocks.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TAKRG_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TAKRG_FILE, true );
		}
	}
);

register_activation_hook( __FILE__, array( 'TAKRG_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'TAKRG_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'TAKRG_Plugin', 'boot' ) );
