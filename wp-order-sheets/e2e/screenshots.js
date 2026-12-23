'use strict';
// WordPress.org screenshots (1280 px wide) from a real WordPress + WooCommerce, test data only.
//   node wp-order-sheets/e2e/screenshots.js     -> wp-order-sheets/.wordpress-org/screenshot-{1,2,3,4}.png
// Needs: playwright (require('playwright')) with Chromium, plus what run.js needs.

const fs = require('node:fs');
const path = require('node:path');
const { provision } = require('../../e2e/wp/provision');
const { freePort, classicCheckout } = require('./lib');

const OUT = path.join(__dirname, '..', '.wordpress-org');
const PLUGIN = path.join(__dirname, '..', 'takeed-order-sheet-sync');
const HIDE = '#wpfooter,#screen-meta-links,#wp-admin-bar-sqlite-db-integration,#wp-admin-bar-comments,.woocommerce-layout__header,.notice:not(.takeos-notice),#woocommerce-embedded-root{display:none!important}#wpbody{margin-top:0!important;padding-top:0!important}';

(async () => {
  const { chromium } = require('playwright');
  const password = 'shot-' + Math.random().toString(36).slice(2) + 'Aa1!';
  const wp = await provision({ pluginDir: PLUGIN, port: await freePort(), hpos: true, adminPassword: password, bridgeFile: path.join(__dirname, 'takeos-e2e-bridge.php'), bridgeName: 'takeos-e2e-bridge.php', log: () => {} });
  const call = async (method, route, body) => {
    const res = await fetch(`${wp.baseUrl}/?rest_route=/takeos-e2e/v1${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    if (!res.ok) throw new Error(`${route} ${res.status} ${await res.text()}`);
    return res.json();
  };
  fs.mkdirSync(OUT, { recursive: true });
  let browser;
  try {
    const setup = await call('POST', '/setup');
    const env = { base: wp.baseUrl, product: setup.product, pages: { classic: setup.classic_page, block: setup.block_page } };
    const deliver = async () => { await call('POST', '/fast-forward'); return call('POST', '/process'); };
    // Test data: buyers, one failure that waits for a retry, one that failed and can be resent.
    const buyers = [
      [['Mehdi', 'Trabelsi'], '98 765 432'], [['Amira', 'Ben Salah'], '20 123 456'], [['Sarra', 'Mansouri'], '55 210 987'],
      [['Karim', 'Jlassi'], '22 333 444'], [['Yasmine', 'Gharbi'], '29 456 123'],
    ];
    for (const [name, phone] of buyers) {
      const r = await classicCheckout(env, { phone, email: `${name[0].toLowerCase()}@example.com`, name });
      if (!r.placed) throw new Error(`seed order failed: ${JSON.stringify(r)}`);
    }
    await deliver();
    await call('POST', '/mock', { mode: '503', fail: 100 });
    await classicCheckout(env, { phone: '50 111 222', email: 'nour@example.com', name: ['Nour', 'Haddad'] });
    for (let i = 0; i < 8; i++) await deliver();
    await classicCheckout(env, { phone: '24 999 000', email: 'omar@example.com', name: ['Omar', 'Zouari'] });
    await deliver();
    await call('POST', '/mock', { mode: 'ok' });

    browser = await chromium.launch();
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 1000 }, deviceScaleFactor: 1, locale: 'en-US' });
    const page = await ctx.newPage();
    await page.goto(`${wp.baseUrl}/wp-login.php`);
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', password);
    await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);

    const shot = async (tab, file, height) => {
      await page.goto(`${wp.baseUrl}/wp-admin/admin.php?page=takeos-sync&tab=${tab}`);
      await page.addStyleTag({ content: HIDE });
      await page.waitForTimeout(300);
      await page.screenshot({ path: path.join(OUT, file), clip: { x: 0, y: 0, width: 1280, height } });
    };
    await shot('setup', 'screenshot-1.png', 1000);
    await shot('columns', 'screenshot-2.png', 820);
    await shot('log', 'screenshot-3.png', 560);
    await call('POST', '/mute', { on: true });
    await call('POST', '/create-orders', { count: 180, date: '2025-09-15', status: 'completed' });
    await call('POST', '/mute', { on: false });
    await call('POST', '/backfill', { from: '2025-09-01', to: '2025-09-30', statuses: ['wc-completed'] });
    await call('POST', '/backfill-batch');
    await call('POST', '/backfill-batch');
    await shot('backfill', 'screenshot-4.png', 760);
    console.log(`screenshots written to ${OUT}`);
  } finally {
    if (browser) await browser.close();
    wp.server.kill();
  }
})().catch((e) => { console.error(e); process.exit(1); });
