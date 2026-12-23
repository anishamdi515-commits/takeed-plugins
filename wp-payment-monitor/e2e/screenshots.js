'use strict';
// WordPress.org screenshots (1280 px wide) from a real WordPress + WooCommerce, test data only.
//   node wp-payment-monitor/e2e/screenshots.js     -> wp-payment-monitor/.wordpress-org/screenshot-{1,2,3}.png
// Needs: playwright (require('playwright')) with Chromium, plus what run.js needs.

const fs = require('node:fs');
const path = require('node:path');
const { provision } = require('../../e2e/wp/provision');
const { freePort } = require('./lib');

const OUT = path.join(__dirname, '..', '.wordpress-org');
const PLUGIN = path.join(__dirname, '..', 'takeed-payment-monitor');
const HIDE = '#wpfooter,#screen-meta-links,#wp-admin-bar-sqlite-db-integration,#wp-admin-bar-comments,.woocommerce-layout__header,.notice:not(.takpm-notice),#woocommerce-embedded-root{display:none!important}#wpbody{margin-top:0!important;padding-top:0!important}';

(async () => {
  const { chromium } = require('playwright');
  const password = 'shot-' + Math.random().toString(36).slice(2) + 'Aa1!';
  const wp = await provision({ pluginDir: PLUGIN, port: await freePort(), hpos: true, adminPassword: password, bridgeFile: path.join(__dirname, 'takpm-e2e-bridge.php'), bridgeName: 'takpm-e2e-bridge.php', log: () => {} });
  const call = async (method, route, body) => {
    const res = await fetch(`${wp.baseUrl}/?rest_route=/takpm-e2e/v1${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    if (!res.ok) throw new Error(`${route} ${res.status} ${await res.text()}`);
    return res.json();
  };
  const make = async (spec) => { for (let left = spec.count || 1; left > 0; left -= 20) await call('POST', '/create-orders', { ...spec, count: Math.min(20, left) }); };
  fs.mkdirSync(OUT, { recursive: true });
  let browser;
  try {
    await call('POST', '/setup');
    const card = { gateway: 'e2egate', title: 'Credit card' };
    // A card gateway with a usual rhythm of payments (so its silence is noticed), then the day's problems.
    await make({ ...card, count: 60, status: 'completed', txn: 'ch_base_{i}', paid: true, total: '60', created_min: 4320, modified_min: 4300 });
    await make({ ...card, count: 4, status: 'completed', txn: 'ch_old_{i}', paid: true, total: '45.5', created_min: 1200, modified_min: 1190 });
    await make({ ...card, count: 1, status: 'cancelled', txn: 'ch_3Kx9aQ', total: '480', created_min: 340, modified_min: 220 });
    await make({ ...card, count: 1, status: 'on-hold', txn: 'ch_3Kx7mP', total: '245', created_min: 200, modified_min: 150 });
    await make({ ...card, count: 1, status: 'pending', txn: 'ch_3Kx2dL', total: '136.5', created_min: 400, modified_min: 130 });
    await make({ ...card, count: 2, status: 'processing', txn: 'ch_3Kw8vZ', total: '91', paid: true, created_min: 600, modified_min: 560 });
    await make({ ...card, count: 1, status: 'pending', total: '45.5', created_min: 80, modified_min: 52 });
    await make({ ...card, count: 1, status: 'pending', total: '91', created_min: 70, modified_min: 50 });
    await make({ gateway: 'bacs', title: 'Bank transfer', count: 1, status: 'on-hold', paid: true, total: '182', created_min: 300, modified_min: 180 });
    await make({ ...card, count: 3, status: 'pending', total: '45.5', created_min: 100, modified_min: 100, via: 'admin' });
    await call('POST', '/scan');
    await call('POST', '/timezone', { tz: 'Africa/Tunis' });

    browser = await chromium.launch();
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 1000 }, deviceScaleFactor: 1, locale: 'en-US' });
    const page = await ctx.newPage();
    await page.goto(`${wp.baseUrl}/wp-login.php`);
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', password);
    await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);

    const shot = async (tab, file, height) => {
      await page.goto(`${wp.baseUrl}/wp-admin/admin.php?page=takpm-monitor&tab=${tab}`);
      await page.addStyleTag({ content: HIDE });
      await page.waitForTimeout(300);
      await page.screenshot({ path: path.join(OUT, file), clip: { x: 0, y: 0, width: 1280, height } });
    };
    await shot('inbox', 'screenshot-1.png', 760);
    await call('POST', '/rtl', { on: true });
    await shot('inbox', 'screenshot-2.png', 760);
    await call('POST', '/rtl', { on: false });
    await shot('settings', 'screenshot-3.png', 900);
    console.log(`screenshots written to ${OUT}`);
  } finally {
    if (browser) await browser.close();
    wp.server.kill();
  }
})().catch((e) => { console.error(e); process.exit(1); });
