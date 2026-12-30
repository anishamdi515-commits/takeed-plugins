<?php
/**
 * Plugin Name:       Takeed Link Checker
 * Description:       Finds broken links and images on your own server. No account, no credit card, no cloud service, no link limit, and no false alarms.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Anis Hamdi
 * Author URI:        https://profiles.wordpress.org/anishamdi/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       takeed-link-checker
 * Domain Path:       /languages
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

define( 'TAKELC_VERSION', '1.1.0' );
define( 'TAKELC_FILE', __FILE__ );
define( 'TAKELC_DIR', plugin_dir_path( __FILE__ ) );

require_once TAKELC_DIR . 'includes/class-takelc-url.php';
require_once TAKELC_DIR . 'includes/class-takelc-classifier.php';
require_once TAKELC_DIR . 'includes/class-takelc-verdict.php';
require_once TAKELC_DIR . 'includes/class-takelc-guard.php';
require_once TAKELC_DIR . 'includes/class-takelc-clock.php';
require_once TAKELC_DIR . 'includes/class-takelc-settings.php';
require_once TAKELC_DIR . 'includes/class-takelc-db.php';
require_once TAKELC_DIR . 'includes/class-takelc-extractor.php';
require_once TAKELC_DIR . 'includes/class-takelc-editor.php';
require_once TAKELC_DIR . 'includes/class-takelc-elementor.php';
require_once TAKELC_DIR . 'includes/class-takelc-checker.php';
require_once TAKELC_DIR . 'includes/class-takelc-scanner.php';
require_once TAKELC_DIR . 'includes/class-takelc-runner.php';
require_once TAKELC_DIR . 'includes/class-takelc-scheduler.php';
require_once TAKELC_DIR . 'includes/class-takelc-mailer.php';
require_once TAKELC_DIR . 'includes/class-takelc-admin.php';
require_once TAKELC_DIR . 'includes/class-takelc-plugin.php';

register_activation_hook( __FILE__, array( 'TAKELC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'TAKELC_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'TAKELC_Plugin', 'boot' ) );
