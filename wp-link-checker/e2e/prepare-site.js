'use strict';
// Builds a throw-away WordPress (SQLite, no MySQL, no Docker) with the plugin symlinked and activated, then stops
// the web server and prints the site folder. The "wp" PHPUnit suite loads that WordPress (TAKELC_WP_SITE).
//   export TAKELC_WP_SITE=$(node wp-link-checker/e2e/prepare-site.js)
const path = require('node:path');
const { provision } = require('../../e2e/wp/provision');
const { freePort } = require('./lib');

(async () => {
  const wp = await provision({
    pluginDir: path.join(__dirname, '..', 'takeed-link-checker'),
    port: await freePort(),
    adminPassword: 'prepare-' + Math.random().toString(36).slice(2) + 'Aa1!',
    bridgeFile: path.join(__dirname, 'takelc-e2e-bridge.php'),
    bridgeName: 'takelc-e2e-bridge.php',
    extraPlugins: ['elementor'], // tests/wp/ElementorTest.php
    log: () => {},
  });
  wp.server.kill();
  // PHP 7.4 leaves the web server's workers running after kill(); they keep node alive, so leave explicitly.
  process.stdout.write(wp.site + '\n', () => process.exit(0));
})().catch((e) => { console.error(e); process.exit(1); });
