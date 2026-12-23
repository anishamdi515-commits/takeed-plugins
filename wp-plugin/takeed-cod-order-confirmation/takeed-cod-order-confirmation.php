<?php
/**
 * Plugin Name:       Takeed COD Buyer Confirmation for WooCommerce
 * Description:       Cut refused cash-on-delivery orders: confirm each order on your current WhatsApp in one click, no API and no fees. Optional auto mode with the WhatsApp Cloud API.
 * Version:           1.3.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Anis Hamdi
 * Author URI:        https://profiles.wordpress.org/anishamdi/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       takeed-cod-order-confirmation
 * Domain Path:       /languages
 * WC requires at least: 7.1
 * WC tested up to:   11.3
 *
 * @package CodConfirm\WP
 */

defined( 'ABSPATH' ) || exit;

define( 'CODCW_VERSION', '1.3.1' );
define( 'CODCW_FILE', __FILE__ );
define( 'CODCW_DIR', plugin_dir_path( __FILE__ ) );

// Shared logic. The release zip bundles it in includes/core (see wp-plugin/build.sh); a repo checkout uses /core.
if ( file_exists( CODCW_DIR . 'includes/core/autoload.php' ) ) {
	require_once CODCW_DIR . 'includes/core/autoload.php';
} else {
	require_once dirname( CODCW_DIR, 2 ) . '/core/autoload.php';
}

require_once CODCW_DIR . 'includes/class-settings.php';
require_once CODCW_DIR . 'includes/class-whatsapp-client.php';
require_once CODCW_DIR . 'includes/class-savings.php';
require_once CODCW_DIR . 'includes/class-quick-token.php';
require_once CODCW_DIR . 'includes/class-quick-templates.php';
require_once CODCW_DIR . 'includes/class-order-flow.php';
require_once CODCW_DIR . 'includes/class-quick-confirm.php';
require_once CODCW_DIR . 'includes/class-quick-admin.php';
require_once CODCW_DIR . 'includes/class-wizard.php';
require_once CODCW_DIR . 'includes/class-webhook-controller.php';
require_once CODCW_DIR . 'includes/class-scheduler.php';
require_once CODCW_DIR . 'includes/class-slip-strings.php';
require_once CODCW_DIR . 'includes/class-slip.php';
require_once CODCW_DIR . 'includes/class-slip-renderer.php';
require_once CODCW_DIR . 'includes/class-slip-controller.php';
require_once CODCW_DIR . 'includes/class-meta-settings.php';
require_once CODCW_DIR . 'includes/class-meta-payload.php';
require_once CODCW_DIR . 'includes/class-meta-log.php';
require_once CODCW_DIR . 'includes/class-meta-client.php';
require_once CODCW_DIR . 'includes/class-meta-signal.php';
require_once CODCW_DIR . 'includes/class-meta-admin.php';
require_once CODCW_DIR . 'includes/class-plugin.php';

// Declare compatibility with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CODCW_FILE, true );
		}
	}
);

register_activation_hook( __FILE__, array( \CodConfirm\WP\Scheduler::class, 'activate' ) );
register_activation_hook( __FILE__, array( \CodConfirm\WP\Wizard::class, 'on_activation' ) );
register_deactivation_hook( __FILE__, array( \CodConfirm\WP\Scheduler::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \CodConfirm\WP\Plugin::class, 'boot' ) );
