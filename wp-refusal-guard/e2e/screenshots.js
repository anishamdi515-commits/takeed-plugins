'use strict';
// WordPress.org screenshots (1280 px wide) from a real WordPress + WooCommerce, test data only.
//   node wp-refusal-guard/e2e/screenshots.js     -> wp-refusal-guard/.wordpress-org/screenshot-{1,2,3}.png
// Needs: playwright (require('playwright')) with Chromium, plus what run.js needs.

const fs = require('node:fs');
const path = require('node:path');
const { provision } = require('../../e2e/wp/provision');
const { freePort, classicCheckout } = require('./lib');

const OUT = path.join(__dirname, '..', '.wordpress-org');
const PLUGIN = path.join(__dirname, '..', 'takeed-refusal-guard');

(async () => {
  const { chromium } = require('playwright');
  const password = 'shot-' + Math.random().toString(36).slice(2) + 'Aa1!';
  const wp = await provision({ pluginDir: PLUGIN, port: await freePort(), hpos: true, adminPassword: password, bridgeFile: path.join(__dirname, 'takrg-e2e-bridge.php'), bridgeName: 'takrg-e2e-bridge.php', log: () => {} });
  const call = async (method, route, body) => {
    const res = await fetch(`${wp.baseUrl}/?rest_route=/takrg-e2e/v1${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    if (!res.ok) throw new Error(`${route} ${res.status} ${await res.text()}`);
    return res.json();
  };
  fs.mkdirSync(OUT, { recursive: true });
  let browser;
  try {
    const setup = await call('POST', '/setup');
    const env = { base: wp.baseUrl, product: setup.product, pages: { classic: setup.classic_page, block: setup.block_page } };
    await call('POST', '/configure', { mode: 'live', action: 'notice', threshold: 1 });

    // Test data: a few buyers. Amira refused twice; Karim once (another number, same e-mail as an earlier order); others are clean.
    const orders = [
      { name: ['Mehdi', 'Trabelsi'], phone: '98 765 432', email: 'mehdi.t@example.com' },
      { name: ['Amira', 'Ben Salah'], phone: '20 123 456', email: 'amira.bs@example.com', refuse: true },
      { name: ['Sarra', 'Mansouri'], phone: '55 210 987', email: 'sarra.m@example.com' },
      { name: ['Amira', 'Ben Salah'], phone: '+216 20 123 456', email: 'amira.b@example.com', refuse: true },
      { name: ['Karim', 'Jlassi'], phone: '22 333 444', email: 'karim.j@example.com', refuse: true },
      { name: ['Yasmine', 'Gharbi'], phone: '29 456 123', email: 'yasmine.g@example.com' },
      { name: ['Amira', 'Ben Salah'], phone: '20 123 456', email: 'amira.new@example.com', pending: true },
    ];
    await call('POST', '/configure', { mode: 'live', action: 'tag', threshold: 1 });
    for (const o of orders) {
      const r = await classicCheckout(env, { phone: o.phone, email: o.email, name: o.name });
      if (!r.placed) throw new Error(`seed order failed: ${JSON.stringify(r)}`);
      if (o.refuse) await call('POST', '/status', { id: r.orderId, status: 'takeed-refused' });
    }
    await call('POST', '/seed', [{ phone: '+216 71 555 000', email: '', source: 'import' }, { phone: '', email: 'blocked.customer@example.com', source: 'manual' }]);
    await call('POST', '/configure', { mode: 'live', action: 'notice', threshold: 1 });

    browser = await chromium.launch();
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 1000 }, deviceScaleFactor: 1, locale: 'en-US' });
    const page = await ctx.newPage();
    await page.goto(`${wp.baseUrl}/wp-login.php`);
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', password);
    await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);

    // 1) Settings page.
    await page.goto(`${wp.baseUrl}/wp-admin/admin.php?page=takrg-settings`);
    await page.addStyleTag({ content: '#wpfooter,#screen-meta-links,#wp-admin-bar-sqlite-db-integration,#wp-admin-bar-comments{display:none}' });
    await page.screenshot({ path: path.join(OUT, 'screenshot-1.png'), clip: { x: 0, y: 0, width: 1280, height: 1000 } });

    // 2) Orders list with the COD risk column (HPOS screen).
    await page.goto(`${wp.baseUrl}/wp-admin/admin.php?page=wc-orders`);
    await page.addStyleTag({ content: '#wpfooter,#screen-meta-links,#wp-admin-bar-sqlite-db-integration,#wp-admin-bar-comments{display:none}' });
    await page.waitForSelector('.takrg-risk-count');
    await page.screenshot({ path: path.join(OUT, 'screenshot-2.png'), clip: { x: 0, y: 0, width: 1280, height: 640 } });

    // 3) Classic checkout: the buyer types the number of a customer who refused; a neutral notice appears above the payment methods.
    const shop = await browser.newContext({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 1, locale: 'en-US' });
    const buyer = await shop.newPage();
    await buyer.goto(`${wp.baseUrl}/?add-to-cart=${env.product}`);
    await buyer.goto(`${wp.baseUrl}/?page_id=${env.pages.classic}`);
    await buyer.waitForSelector('#billing_phone', { timeout: 15000 }).catch(async (e) => { await buyer.screenshot({ path: '/tmp/claude-0/checkout-debug.png' }); throw e; });
    await buyer.fill('#billing_first_name', 'Amira');
    await buyer.fill('#billing_last_name', 'Ben Salah');
    await buyer.fill('#billing_address_1', '12 Avenue Habib Bourguiba');
    await buyer.fill('#billing_city', 'Tunis');
    await buyer.fill('#billing_postcode', '1000');
    if (await buyer.locator('#billing_state').count()) await buyer.fill('#billing_state', 'Tunis');
    await buyer.fill('#billing_email', 'amira.new@example.com');
    await buyer.fill('#billing_phone', '+216 20 123 456');
    await buyer.locator('#billing_phone').blur();
    await buyer.waitForSelector('.takrg-notice', { timeout: 20000 });
    await buyer.waitForTimeout(800);
    const phoneBox = await buyer.locator('#billing_phone').boundingBox();
    const noticeBox = await buyer.locator('.takrg-notice').boundingBox();
    // From the phone field down to the payment methods, in page coordinates.
    const top = Math.max(0, Math.floor(phoneBox.y - 60));
    await buyer.setViewportSize({ width: 1280, height: Math.ceil(noticeBox.y + 330) });
    await buyer.screenshot({ path: path.join(OUT, 'screenshot-3.png'), fullPage: true, clip: { x: 0, y: top, width: 1280, height: Math.min(900, Math.ceil(noticeBox.y + 330 - top)) } });
    console.log(`screenshots written to ${OUT}`);
  } finally {
    if (browser) await browser.close();
    wp.server.kill();
  }
})().catch((e) => { console.error(e); process.exit(1); });
