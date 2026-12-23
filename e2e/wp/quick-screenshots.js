#!/usr/bin/env node
'use strict';
// Captures the Quick Confirm screenshots (readme captions 7-11) from a real WordPress + WooCommerce test site (HPOS).
// Test data only: made-up buyers, made-up phone numbers, throwaway credentials. Nothing leaves the machine.
// Needs Playwright (npm i --no-save playwright) and what wordpress-real needs.
// Output: e2e/screenshots-out-quick/screenshot-{7..11}.png (1280 x 800)

const fs = require('node:fs');
const net = require('node:net');
const path = require('node:path');
const crypto = require('node:crypto');
const { provision } = require('./provision');

const E2E = path.join(__dirname, '..');
const OUT = path.join(E2E, 'screenshots-out-quick');
const PLUGIN = path.resolve(process.env.E2E_WP_PLUGIN_DIR || path.join(E2E, '..', 'wp-plugin', 'takeed-cod-order-confirmation'));
const freePort = () => new Promise((resolve, reject) => {
  const s = net.createServer();
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
  s.on('error', reject);
});
const decode = (s) => s.replace(/&#0?38;|&amp;/g, '&');

(async () => {
  const { chromium } = require('playwright');
  fs.mkdirSync(OUT, { recursive: true });
  const password = crypto.randomBytes(12).toString('hex');
  const wp = await provision({ pluginDir: PLUGIN, port: await freePort(), hpos: true, adminPassword: password, log: console.log });
  for (const f of ['cod-e2e-meta-bridge.php', 'cod-e2e-quick-bridge.php']) fs.copyFileSync(path.join(__dirname, f), path.join(wp.site, 'wp-content', 'mu-plugins', f));
  const base = wp.baseUrl;
  const api = async (ns, method, route, body) => {
    const res = await fetch(`${base}/?rest_route=/${ns}/v1${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    const text = await res.text();
    if (!res.ok) throw new Error(`${method} ${route} -> ${res.status} ${text.slice(0, 300)}`);
    return JSON.parse(text);
  };
  const meta = (m, r, b) => api('cod-e2e-meta', m, r, b);
  const quick = (m, r, b) => api('cod-e2e-quick', m, r, b);
  await api('cod-e2e', 'POST', '/clear-wizard-redirect');
  const prep = await meta('POST', '/prepare');
  await quick('POST', '/open-site');
  await quick('POST', '/set-option', { name: 'blogname', value: 'Boutique Yasmine' });
  await quick('POST', '/settings', { qc_template: 'ar', shipping_cost: '8', shipping_currency: 'TND', store_whatsapp: '21620000000' });
  await quick('POST', '/set-option', { name: 'codcw_wizard_done', value: '1' });

  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 }, deviceScaleFactor: 1, locale: 'en-US' });
  const page = await ctx.newPage();
  await page.goto(`${base}/wp-login.php`);
  await page.fill('#user_login', 'admin');
  await page.fill('#user_pass', password);
  await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
  const HIDE = '.notice, .update-nag, .woocommerce-message, #wpadminbar, #wpfooter, #screen-meta-links, .woocommerce-layout__header, #woocommerce-embedded-root, #welcome-panel { display: none !important; } html.wp-toolbar { padding-top: 0 !important; } #wpbody { margin-top: 0 !important; padding-top: 0 !important; }';
  const open = async (url) => { await page.goto(base + url, { waitUntil: 'networkidle' }); await page.addStyleTag({ content: HIDE }); };

  const buyers = [['Amira', 'Ben Ali', '20 000 101'], ['Karim', 'Trabelsi', '20 000 102'], ['Sara', 'Mansouri', '20 000 103'], ['Youssef', 'Gharbi', '20 000 104'], ['Nour', 'Haddad', '20 000 105'], ['Omar', 'Jebali', '20 000 106'], ['Leila', 'Chaabane', '20 000 107'], ['Mehdi', 'Bouzid', '20 000 108']];
  const ids = [];
  for (const [first, , phone] of buyers) ids.push((await quick('POST', '/make-order', { product: prep.product, first_name: first, phone })).id);
  const link = (id, action) => quick('GET', `/link&id=${id}&action=${action}`);
  const send = async () => {
    const html = await (await ctx.request.get(`${base}/wp-admin/admin.php?page=codcw-queue`)).text();
    const href = decode(html.match(/class="button button-primary codcw-big codcw-wa-open"[^>]*href="([^"]+)"/)[1]);
    await ctx.request.get(href, { maxRedirects: 0 });
  };
  for (let i = 0; i < 6; i++) await send(); // the six oldest were messaged
  const press = async (id, action) => {
    const t = new URL((await link(id, action)).url).searchParams.get('codcw_qc');
    await fetch(`${base}/`, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ codcw_qc: t, codcw_go: '1' }) });
  };
  for (const id of ids.slice(0, 4)) await press(id, 'confirm');
  await press(ids[4], 'cancel');

  const shots = {};
  await open('/wp-admin/admin.php?page=codcw-queue');
  await page.screenshot({ path: path.join(OUT, 'screenshot-7.png') });
  shots[7] = 'queue';

  // Landing pages (a buyer, no login): Arabic right-to-left, then French.
  const buyer = await browser.newContext({ viewport: { width: 1280, height: 800 }, deviceScaleFactor: 1, locale: 'ar' });
  const bp = await buyer.newPage();
  await bp.goto((await link(ids[5], 'confirm')).url, { waitUntil: 'networkidle' });
  await bp.screenshot({ path: path.join(OUT, 'screenshot-8.png') });
  await quick('POST', '/settings', { qc_template: 'fr' });
  await bp.goto((await link(ids[6], 'confirm')).url, { waitUntil: 'networkidle' });
  await bp.screenshot({ path: path.join(OUT, 'screenshot-9.png') });
  await quick('POST', '/settings', { qc_template: 'ar' });

  await quick('POST', '/set-option', { name: 'codcw_wizard_done', value: '' });
  await open('/wp-admin/admin.php?page=codcw-setup&step=3');
  await page.screenshot({ path: path.join(OUT, 'screenshot-10.png') });
  await quick('POST', '/set-option', { name: 'codcw_wizard_done', value: '1' });

  await open('/wp-admin/index.php');
  await page.addStyleTag({ content: '#dashboard-widgets .postbox:not(#codcw_savings), #dashboard-widgets-wrap .meta-box-sortables:not(:has(#codcw_savings)) { display: none !important; } .wrap h1 { margin-bottom: 12px; }' });
  await page.screenshot({ path: path.join(OUT, 'screenshot-11.png') });
  await browser.close();
  wp.server.kill();
  console.log(fs.readdirSync(OUT).join('\n'));
})().catch((e) => { console.error(e); process.exit(1); });
