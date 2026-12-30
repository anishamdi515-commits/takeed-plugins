'use strict';
// Provisions a throwaway WordPress site: WordPress + SQLite drop-in (no MySQL,
// no Docker), the e2e bridge mu-plugin and the plugin under test, served by
// `php -S`. Downloads are cached in e2e/.cache.

const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync, spawn } = require('node:child_process');

const E2E = path.join(__dirname, '..');
const CACHE = path.join(E2E, '.cache');
const WP_VERSION = process.env.E2E_WP_VERSION || 'latest';
const SOURCES = {
  wordpress: WP_VERSION === 'latest' ? 'https://wordpress.org/latest.zip' : `https://wordpress.org/wordpress-${WP_VERSION}.zip`,
  sqlite: 'https://downloads.wordpress.org/plugin/sqlite-database-integration.zip',
  woocommerce: 'https://downloads.wordpress.org/plugin/woocommerce.latest-stable.zip',
  elementor: 'https://downloads.wordpress.org/plugin/elementor.latest-stable.zip',
};

function fetchZip(name) {
  fs.mkdirSync(CACHE, { recursive: true });
  const zip = path.join(CACHE, `${name}-${name === 'wordpress' ? WP_VERSION : 'latest'}.zip`);
  // curl honours the HTTPS_PROXY / CA settings of CI and dev machines.
  if (!fs.existsSync(zip)) execFileSync('curl', ['-fsSL', '--retry', '3', '-o', zip, SOURCES[name]], { stdio: 'inherit' });
  return zip;
}

const unzip = (zip, dest) => execFileSync('unzip', ['-q', '-o', zip, '-d', dest]);

// Directory at the repo root that contains a WordPress plugin header, if any.
function detectPlugin(root) {
  const skip = new Set(['e2e', 'sheets', 'node_modules', '.git', '.github']);
  for (const d of fs.readdirSync(root, { withFileTypes: true })) {
    if (!d.isDirectory() || skip.has(d.name)) continue;
    const dir = path.join(root, d.name);
    if (pluginMainFile(dir)) return dir;
    for (const sub of fs.readdirSync(dir, { withFileTypes: true })) {
      if (sub.isDirectory() && pluginMainFile(path.join(dir, sub.name))) return path.join(dir, sub.name);
    }
  }
  return null;
}

function pluginMainFile(dir) {
  for (const f of fs.readdirSync(dir)) {
    if (!f.endsWith('.php')) continue;
    const head = fs.readFileSync(path.join(dir, f), 'utf8').slice(0, 8192);
    if (/^[ \t/*#@]*Plugin Name:/im.test(head)) return f;
  }
  return null;
}

function writeConfig(site, baseUrl) {
  const salt = () => crypto.randomBytes(32).toString('hex');
  const keys = ['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT']
    .map((k) => `define( '${k}', '${salt()}' );`).join('\n');
  fs.writeFileSync(path.join(site, 'wp-config.php'), `<?php
define( 'DB_NAME', 'e2e' );
define( 'DB_USER', '' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', '' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'DB_DIR', __DIR__ . '/wp-content/database/' );
define( 'DB_FILE', 'e2e.sqlite' );
${keys}
$table_prefix = 'wp_';
define( 'WP_HOME', '${baseUrl}' );
define( 'WP_SITEURL', '${baseUrl}' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'DISABLE_WP_CRON', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
`);
}

// Runs inside WordPress (php CLI): install, activate plugins, store the bridge key.
const INSTALL_PHP = `<?php
$_SERVER['HTTP_HOST'] = parse_url( getenv( 'E2E_BASE_URL' ), PHP_URL_HOST ) . ':' . parse_url( getenv( 'E2E_BASE_URL' ), PHP_URL_PORT );
$_SERVER['REQUEST_URI'] = '/';
define( 'WP_INSTALLING', true );
require __DIR__ . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_install( 'COD Confirm E2E', 'admin', 'e2e@example.test', false, '', getenv( 'E2E_ADMIN_PASSWORD' ) ?: wp_generate_password( 24 ) );
update_option( 'cod_e2e_key', getenv( 'E2E_KEY' ) );
// Pretty permalinks, so rest_url() shows the /wp-json/... URL a real site shows (router.php serves them).
update_option( 'permalink_structure', '/%postname%/' );
foreach ( array_filter( explode( ',', getenv( 'E2E_ACTIVATE' ) ) ) as $slug ) {
	$file = null;
	foreach ( array_keys( get_plugins() ) as $p ) {
		if ( 0 === strpos( $p, $slug . '/' ) ) { $file = $p; break; }
	}
	if ( ! $file ) { fwrite( STDERR, "plugin $slug not found\\n" ); exit( 1 ); }
	$r = activate_plugin( $file, '', false, false );
	if ( is_wp_error( $r ) ) { fwrite( STDERR, "activate $file: " . $r->get_error_message() . "\\n" ); exit( 1 ); }
	echo "activated $file\\n";
}
`;

// Runs in a second process, once WooCommerce is loaded as an active plugin: pick the order storage
// explicitly (classic posts or HPOS custom tables, sync off), so neither run depends on WooCommerce's default.
const STORE_PHP = `<?php
$_SERVER['HTTP_HOST'] = parse_url( getenv( 'E2E_BASE_URL' ), PHP_URL_HOST ) . ':' . parse_url( getenv( 'E2E_BASE_URL' ), PHP_URL_PORT );
$_SERVER['REQUEST_URI'] = '/';
require __DIR__ . '/wp-load.php';
$hpos = '1' === getenv( 'E2E_HPOS' );
if ( $hpos ) {
	$sync = wc_get_container()->get( \\Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\DataSynchronizer::class );
	if ( ! $sync->check_orders_table_exists() ) {
		$sync->create_database_tables();
	}
}
update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
flush_rewrite_rules( false ); // pretty permalinks (set at install) for /wp-json/ URLs
delete_transient( '_wc_activation_redirect' ); // no jump to the setup wizard on the first admin page (screenshots)
update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
echo 'order storage: ' . ( $hpos ? 'HPOS (custom order tables, sync off)' : 'classic (posts)' ) . "\\n";
`;

// php -S router: real files and directories as they are, everything else to WordPress (pretty permalinks).
const ROUTER_PHP = `<?php
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( '/' !== $path && file_exists( __DIR__ . $path ) ) {
	return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
require __DIR__ . '/index.php';
`;

// extraPlugins: more names of SOURCES to install and activate (for example ['elementor']).
async function provision({ pluginDir, port, hpos = false, extraPlugins = [], adminPassword = '', bridgeFile = path.join(__dirname, 'cod-e2e-bridge.php'), bridgeName = 'cod-e2e-bridge.php', log = () => {} }) {
  const site = path.join(E2E, '.wp', 'site');
  const baseUrl = `http://127.0.0.1:${port}`;
  const key = crypto.randomBytes(16).toString('hex');

  fs.rmSync(path.join(E2E, '.wp'), { recursive: true, force: true });
  fs.mkdirSync(path.join(E2E, '.wp'), { recursive: true });
  log('wp: unpacking WordPress');
  unzip(fetchZip('wordpress'), path.join(E2E, '.wp')); // -> .wp/wordpress
  fs.renameSync(path.join(E2E, '.wp', 'wordpress'), site);

  const plugins = path.join(site, 'wp-content', 'plugins');
  unzip(fetchZip('sqlite'), plugins);
  const dropin = fs.readFileSync(path.join(plugins, 'sqlite-database-integration', 'db.copy'), 'utf8')
    .replaceAll('{SQLITE_IMPLEMENTATION_FOLDER_PATH}', path.join(plugins, 'sqlite-database-integration'))
    .replaceAll('{SQLITE_PLUGIN}', 'sqlite-database-integration/load.php');
  fs.writeFileSync(path.join(site, 'wp-content', 'db.php'), dropin);
  fs.mkdirSync(path.join(site, 'wp-content', 'database'), { recursive: true });

  const activate = [];
  // takeed-cod-order-confirmation only boots when WooCommerce is active.
  log('wp: adding WooCommerce');
  unzip(fetchZip('woocommerce'), plugins);
  activate.push('woocommerce');
  for (const name of extraPlugins) {
    log(`wp: adding ${name}`);
    unzip(fetchZip(name), plugins);
    activate.push(name);
  }
  const slug = path.basename(pluginDir);
  fs.symlinkSync(pluginDir, path.join(plugins, slug), 'dir');
  activate.push(slug);

  fs.mkdirSync(path.join(site, 'wp-content', 'mu-plugins'), { recursive: true });
  fs.copyFileSync(bridgeFile, path.join(site, 'wp-content', 'mu-plugins', bridgeName));

  writeConfig(site, baseUrl);
  fs.writeFileSync(path.join(site, 'e2e-install.php'), INSTALL_PHP);
  log('wp: installing');
  const phpEnv = { ...process.env, E2E_BASE_URL: baseUrl, E2E_KEY: key, E2E_ACTIVATE: activate.join(','), E2E_ADMIN_PASSWORD: adminPassword, E2E_HPOS: hpos ? '1' : '0' };
  log(execFileSync('php', ['e2e-install.php'], { cwd: site, env: phpEnv }).toString().trim());
  fs.rmSync(path.join(site, 'e2e-install.php'));
  fs.writeFileSync(path.join(site, 'e2e-store.php'), STORE_PHP);
  log(execFileSync('php', ['e2e-store.php'], { cwd: site, env: phpEnv }).toString().trim());
  fs.rmSync(path.join(site, 'e2e-store.php'));
  fs.writeFileSync(path.join(E2E, '.wp', 'router.php'), ROUTER_PHP.replaceAll('__DIR__', JSON.stringify(site)));

  log(`wp: serving on ${baseUrl}`);
  const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', site, path.join(E2E, '.wp', 'router.php')], {
    cwd: site,
    env: { ...process.env, PHP_CLI_SERVER_WORKERS: process.env.E2E_WP_WORKERS || '4' },
    stdio: ['ignore', 'ignore', 'pipe'],
  });
  let stderr = '';
  server.stderr.on('data', (c) => { stderr = (stderr + c).slice(-20000); });
  const deadline = Date.now() + 15000;
  for (;;) {
    try {
      const r = await fetch(`${baseUrl}/?rest_route=/`);
      if (r.ok) break;
    } catch { /* not up yet */ }
    if (server.exitCode !== null || Date.now() > deadline) throw new Error(`php -S did not come up: ${stderr.slice(-2000)}`);
    await new Promise((r) => setTimeout(r, 200));
  }
  return { site, baseUrl, key, server, stderr: () => stderr, debugLog: path.join(site, 'wp-content', 'debug.log') };
}

module.exports = { provision, detectPlugin, pluginMainFile };
