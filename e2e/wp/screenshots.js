#!/usr/bin/env node
'use strict';
// Captures the WordPress.org screenshots described in docs/launch/screenshots.md from a real
// WordPress + WooCommerce test site (wp/provision.js) with the plugin from this checkout.
// Test data only: buyer "Test Buyer", random test phone numbers (last digits blurred), throwaway
// credentials; the buyer's replies come from the fake Graph API, e-mails from the bridge's mail log.
//
// Needs Playwright (npm i --no-save playwright) and what wordpress-real needs.
// Output: screenshots-out/.wordpress-org/screenshot-{1..6}.png (1280 × 800), the numbering of the readme.txt captions.

const fs = require('node:fs');
const net = require('node:net');
const path = require('node:path');
const crypto = require('node:crypto');
const { FakeGraph } = require('../fake-graph/server');
const { Customer } = require('../lib/customer');
const { makeEnv } = require('../lib/harness');
const { provision } = require('./provision');

const E2E = path.join(__dirname, '..');
const OUT = path.join(E2E, 'screenshots-out', '.wordpress-org');
const PLUGIN = path.resolve(process.env.E2E_WP_PLUGIN_DIR || path.join(E2E, '..', 'wp-plugin', 'takeed-cod-order-confirmation'));
const W = 1280;
const H = 800;

const freePort = () => new Promise((resolve, reject) => {
  const s = net.createServer();
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
  s.on('error', reject);
});
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const tnPhone = () => `216${crypto.randomInt(2, 10)}${String(crypto.randomInt(0, 1e7)).padStart(7, '0')}`;

async function until(what, fn, ms = 15000) {
  const end = Date.now() + ms;
  for (;;) {
    const v = await fn();
    if (v) return v;
    if (Date.now() > end) throw new Error(`timed out waiting for ${what}`);
    await sleep(250);
  }
}

// Blur the last 4 digits of every phone-like number (8+ digits) on the page.
async function blurPhones(page) {
  await page.evaluate(() => {
    const re = /\+?\d(?:[\d \u00a0-]*\d){7,}/g;
    const has = new RegExp(re.source); // no g flag: test() keeps no state between nodes
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    const nodes = [];
    while (walker.nextNode()) if (has.test(walker.currentNode.nodeValue)) nodes.push(walker.currentNode);
    for (const node of nodes) {
      const text = node.nodeValue;
      const frag = document.createDocumentFragment();
      let last = 0;
      for (const m of text.matchAll(re)) {
        let digits = 0;
        let cut = m[0].length;
        while (cut > 0 && digits < 4) { cut--; if (/\d/.test(m[0][cut])) digits++; }
        frag.append(text.slice(last, m.index + cut));
        const span = document.createElement('span');
        span.textContent = m[0].slice(cut);
        span.style.filter = 'blur(4px)';
        span.className = 'e2e-blur';
        frag.append(span);
        last = m.index + m[0].length;
      }
      frag.append(text.slice(last));
      node.replaceWith(frag);
    }
  });
}

// Place element captures side by side on a 1280 × 800 canvas (WordPress admin grey), scaled to fit.
async function compose(browser, parts, file) {
  const page = await browser.newPage({ viewport: { width: W, height: H }, deviceScaleFactor: 1 });
  const imgs = parts.map((b) => `<div class="cell"><img src="data:image/png;base64,${b.toString('base64')}"></div>`).join('');
  await page.setContent(`<!doctype html><style>
    html, body { margin: 0; width: ${W}px; height: ${H}px; background: #f0f0f1; }
    body { display: flex; gap: 32px; padding: 32px; box-sizing: border-box; }
    .cell { flex: 1; min-width: 0; display: flex; align-items: center; justify-content: center; }
    img { max-width: 100%; max-height: ${H - 64}px; object-fit: contain; box-shadow: 0 1px 3px rgba(0,0,0,.15); }
  </style><body>${imgs}</body>`);
  await page.waitForFunction(() => [...document.images].every((i) => i.complete && i.naturalWidth > 0));
  await page.screenshot({ path: file });
  await page.close();
  console.log(`saved ${path.relative(E2E, file)}`);
}

async function main() {
  const { chromium } = require('playwright');
  fs.rmSync(path.join(E2E, 'screenshots-out'), { recursive: true, force: true });
  fs.mkdirSync(OUT, { recursive: true });
  const env = { ...makeEnv(), verifyToken: 'blue-lemon-42' };
  const fake = new FakeGraph(env);
  await fake.start();
  env.graphBaseUrl = fake.baseUrl;
  const password = crypto.randomBytes(12).toString('hex');
  // HPOS (custom order tables) on, like a current WooCommerce store.
  const wp = await provision({ pluginDir: PLUGIN, port: await freePort(), hpos: true, adminPassword: password, log: console.log });
  const call = async (method, route, body) => {
    const res = await fetch(`${wp.baseUrl}/?rest_route=${route}`, {
      method,
      headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key },
      body: body ? JSON.stringify(body) : undefined,
    });
    const text = await res.text();
    if (!res.ok) throw new Error(`${method} ${route} -> ${res.status} ${text.slice(0, 500)}`);
    return JSON.parse(text);
  };
  const store = await call('GET', '/cod-e2e/v1/store');
  if (!store.hpos) throw new Error(`HPOS is not on: ${JSON.stringify(store)}`);
  fake.setWebhookTarget(`${wp.baseUrl}/?rest_route=/cod-confirm/v1/webhook`);
  await call('POST', '/cod-e2e/v1/clear-wizard-redirect'); // these screenshots are not of the Quick Confirm wizard
  await call('POST', '/cod-e2e/v1/configure', env); // Graph reroute; the settings themselves are saved through the form below

  const browser = await chromium.launch();
  // `full`: exact 1280 × 800 captures. `zoom`: 2× pixel ratio for element captures that compose() scales up.
  const full = await browser.newContext({ viewport: { width: W, height: H }, deviceScaleFactor: 1, locale: 'en-US' });
  const page = await full.newPage();
  // Third-party admin notices (WooCommerce onboarding etc.) are not part of any caption.
  const HIDE = '.notice, .update-nag, .woocommerce-message, #wpadminbar, #wpfooter, #screen-meta-links, .woocommerce-layout__header, #woocommerce-embedded-root { display: none !important; } html.wp-toolbar { padding-top: 0 !important; } #wpbody { margin-top: 0 !important; padding-top: 0 !important; }';
  const hideNotices = (p = page) => p.addStyleTag({ content: HIDE });
  const failures = [];
  const shot = async (n, fn) => {
    try { await fn(path.join(OUT, `screenshot-${n}.png`)); console.log(`saved screenshot-${n}.png`); } catch (e) { failures.push(`screenshot-${n}: ${e.message}`); console.error(`screenshot-${n} failed: ${e.stack}`); }
  };

  try {
    await page.goto(`${wp.baseUrl}/wp-login.php`);
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', password);
    await Promise.all([page.waitForURL(/\/wp-admin\//), page.click('#wp-submit')]);
    // A neutral store name (the slip prints it as the shop name).
    await page.goto(`${wp.baseUrl}/wp-admin/options-general.php`);
    await page.fill('#blogname', 'متجر الأناقة');
    await Promise.all([page.waitForNavigation(), page.click('#submit')]);
    const state = await full.storageState();
    const zoomCtx = await browser.newContext({ viewport: { width: W, height: H }, deviceScaleFactor: 2, locale: 'en-US', storageState: state });
    const zoom = await zoomCtx.newPage();

    // 1. Settings page after saving (secrets come back empty with "(saved)").
    await shot(1, async (file) => {
      await page.goto(`${wp.baseUrl}/wp-admin/admin.php?page=codcw-settings`);
      await page.fill('#codcw-access-token', env.accessToken);
      await page.fill('#codcw-phone-number-id', env.phoneNumberId);
      await page.fill('#codcw-app-secret', env.appSecret);
      await page.fill('#codcw-verify-token', env.verifyToken);
      await page.fill('#codcw-template-confirm', 'cod_confirm_ar');
      await page.fill('#codcw-template-reminder', 'cod_reminder_ar');
      await page.fill('#codcw-reminder-hours', '6');
      await page.selectOption('#codcw-language', 'ar');
      await Promise.all([page.waitForURL(/settings-updated=true/), page.click('#submit')]);
      for (const id of ['#codcw-access-token', '#codcw-app-secret']) {
        if (await page.inputValue(id) !== '') throw new Error(`${id} is not empty after saving`);
        if (!(await page.locator(`${id} ~ .description`).first().innerText()).includes('(saved)')) throw new Error(`${id} has no "(saved)"`);
      }
      const url = await page.locator('.wrap code').first().innerText();
      if (!url.endsWith('/wp-json/cod-confirm/v1/webhook')) throw new Error(`webhook URL shown is ${url}`);
      await hideNotices();
      await blurPhones(page);
      await page.setViewportSize({ width: W, height: 1000 }); // the whole form, down to the packing slip language
      await page.screenshot({ path: file });
      await page.setViewportSize({ width: W, height: H });
    });

    // Buyers: Arabic names, obviously fake +216 numbers (20 123 4NN), replies through the fake Graph API.
    let seq = 0;
    const buyer = async (first, last, replies, items) => {
      const n = String(++seq).padStart(2, '0');
      const phone = `216201234${n}`;
      const { id } = await call('POST', '/cod-e2e/v1/order', {
        name: first, lastName: last, phone: `+216 20 123 4${n}`,
        total: items.total, currency: 'TND', address: items.address, city: items.city, items: items.lines,
      });
      const c = new Customer(fake, phone, `${first} ${last}`);
      await fake.waitForMessages(1, { to: phone });
      for (const text of replies) {
        const before = (await call('GET', `/cod-e2e/v1/order/${id}`)).notes.length;
        await c.say(text);
        await until(`a note after "${text}"`, async () => (await call('GET', `/cod-e2e/v1/order/${id}`)).notes.length > before);
      }
      return call('GET', `/cod-e2e/v1/order/${id}`);
    };
    const a = await buyer('أميرة', 'بن علي', ['1', 'A', 'هل يمكن التوصيل بعد العاشرة؟'], { total: '120.500', address: '12 شارع الحبيب بورقيبة', city: 'تونس', lines: [['فستان صيفي', 2], ['حقيبة', 1]] });
    const b = await buyer('محمد', 'الطرابلسي', ['1', 'A', '2'], { total: '59.900', address: '5 شارع الحرية', city: 'صفاقس', lines: [['حذاء رياضي', 1]] });
    const c = await buyer('سارة', 'المنصوري', ['3'], { total: '88.000', address: '27 نهج فلسطين', city: 'سوسة', lines: [['ساعة يد', 1]] });
    const d = await buyer('كريم', 'الجلاصي', ['1', 'B'], { total: '45.000', address: '3 شارع باريس', city: 'نابل', lines: [['قميص', 3]] });
    const e = await buyer('نور', 'حداد', [], { total: '32.500', address: '9 نهج الجمهورية', city: 'بنزرت', lines: [['وشاح', 1]] });
    for (const [o, st] of [[a, 'processing'], [b, 'cancelled'], [c, 'on-hold'], [d, 'processing'], [e, 'processing']]) {
      if (o.wc_status !== st) throw new Error(`order ${o.edit_url} is ${o.wc_status}, expected ${st}`);
    }
    console.log(`orders: ${[a, b, c, d, e].map((o) => JSON.stringify(o.notes)).join('\n')}`);

    // 2. The order screen of an order the buyer cancelled by replying 2: status, details, "Print packing slip", notes.
    await shot(2, async (file) => {
      await page.goto(b.edit_url);
      await hideNotices();
      // WooCommerce's own order attribution and customer history boxes are not part of the caption.
      await page.addStyleTag({ content: '#postbox-container-1 .postbox:not(#woocommerce-order-actions):not(#woocommerce-order-notes) { display: none !important; }' });
      await blurPhones(page);
      await page.screenshot({ path: file });
    });

    // 3. Order notes: confirmation sent, confirmed, slot chosen, a forwarded buyer message.
    await shot(3, async (file) => {
      await zoom.goto(a.edit_url);
      await hideNotices(zoom);
      await blurPhones(zoom);
      await compose(browser, [await zoom.locator('#woocommerce-order-notes').screenshot()], file);
    });

    // 4. Orders list: statuses set by the buyers' replies, and the "Print packing slips" bulk action.
    await shot(4, async (file) => {
      await page.goto(`${wp.baseUrl}/wp-admin/admin.php?page=wc-orders`);
      await hideNotices();
      await page.selectOption('#bulk-action-selector-top', 'codcw_print_slips');
      await page.locator('#cb-select-all-1').check();
      await blurPhones(page);
      await page.screenshot({ path: file });
    });

    // 5. Daily summary e-mail.
    await shot(5, async (file) => {
      await call('POST', '/cod-e2e/v1/summary');
      await until('the summary e-mail', async () => (await call('GET', '/cod-e2e/v1/mail')).some((m) => m.subject.includes('COD confirmations')));
      await zoom.goto(`${wp.baseUrl}/wp-admin/tools.php?page=cod-e2e-mail`);
      await hideNotices(zoom);
      await blurPhones(zoom);
      const card = zoom.locator('.cod-e2e-mail').filter({ hasText: 'COD confirmations' }).first();
      await card.waitFor({ timeout: 5000 });
      await compose(browser, [await card.screenshot()], file);
    });

    // 6. Arabic COD packing slip, as printed (print media, A4 width): one order (the bulk action prints one per page).
    await shot(6, async (file) => {
      await page.goto(a.edit_url);
      const link = new URL(await page.locator('.codcw-slip .button').getAttribute('href'), wp.baseUrl).toString(); // the real link, nonce included
      const pr = await browser.newPage({ viewport: { width: 794, height: 1123 }, deviceScaleFactor: 2, storageState: undefined });
      await pr.context().addCookies(state.cookies);
      await pr.emulateMedia({ media: 'print' });
      await pr.goto(link);
      const slips = pr.locator('section.slip');
      if (await slips.count() !== 1) throw new Error(`expected 1 slip, got ${await slips.count()}`);
      if (await pr.locator('html').getAttribute('dir') !== 'rtl') throw new Error('slip page is not RTL');
      const part = await slips.first().screenshot();
      await pr.close();
      await compose(browser, [part], file);
    });
  } finally {
    await browser.close();
    wp.server.kill();
    await fake.stop();
  }

  fs.writeFileSync(path.join(E2E, 'screenshots-out', 'NOTE.txt'), [
    'Captured from a real WordPress + WooCommerce test site (HPOS on) with the plugin from this commit.',
    'Test data only: Arabic test buyers, obviously fake +216 numbers (last 4 digits blurred in admin screens), throwaway credentials.',
    'The buyers\' replies were delivered by the e2e fake Graph API; the e-mail comes from the test-only mail log (Tools → E2E mail log).',
    ...(failures.length ? ['', 'FAILED:', ...failures] : []),
    '',
  ].join('\n'));
  if (failures.length) { console.error(failures.join('\n')); process.exit(1); }
}

if (require.main === module) main().catch((e) => { console.error(e); process.exit(1); });
module.exports = { blurPhones, compose };
