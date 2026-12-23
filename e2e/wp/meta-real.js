'use strict';
// Meta Signal (Conversions API) on real WordPress + WooCommerce: classic (posts) order storage and HPOS, classic checkout
// (wc-ajax) and block checkout (Store API), real buyer cookies, a real signed WhatsApp webhook, real Action Scheduler jobs.
// Every call to graph.facebook.com is intercepted inside WordPress (wp/cod-e2e-meta-bridge.php): nothing leaves the machine,
// each Meta request is recorded and its payload is asserted here (hashes recomputed, no raw personal data).
// usage: node wp/meta-real.js [--storage classic|hpos] [--json out.json]
// Needs what `run.js --target wordpress-real` needs (php with pdo_sqlite + curl, curl and unzip, network for the first download).

const fs = require('node:fs');
const net = require('node:net');
const path = require('node:path');
const crypto = require('node:crypto');
const assert = require('node:assert/strict');
const { provision } = require('./provision');

const PLUGIN = process.env.E2E_WP_PLUGIN_DIR || path.join(__dirname, '..', '..', 'wp-plugin', 'takeed-cod-order-confirmation');
const RESULTS = [];
const check = (name, fn) => Promise.resolve().then(fn).then(
  () => { RESULTS.push({ name, ok: true }); console.log(`  ok   ${name}`); },
  (e) => { RESULTS.push({ name, ok: false, error: e.message }); console.log(`  FAIL ${name}\n       ${String(e.message).split('\n').join('\n       ')}`); },
);
const freePort = () => new Promise((resolve, reject) => {
  const s = net.createServer();
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
  s.on('error', reject);
});
const sha = (v) => crypto.createHash('sha256').update(v).digest('hex');

const PIXEL = '1234567890123456';
const TOKEN = 'EAAE2E-FAKE-TOKEN-0123456789abcdef';
const APP_SECRET = 'e2e-app-secret';
const FBP = 'fb.1.1700000000000.1098115397';
const FBC = 'fb.1.1700000000001.AbCdEfGhIjKlMnOpQr';
const EID = 'e2e0f47a-58cc-4372-a567-0e02b2c3d479';
const UA = 'E2E-Buyer/1.0 (Meta Signal)';
const BUYER = { first: 'Amira', last: 'Ben Ali', email: 'amira.benali@example.com', phone: '+216 20 123 456', city: 'Tunis', address: '12 Rue de Marseille', postcode: '1000' };
const RAW = ['Amira', 'amira', 'Ben Ali', 'ben ali', 'benali', 'amira.benali', 'example.com', 'Tunis', 'tunis', '20 123 456', '21620123456', '+216', 'Rue de Marseille'];

/** One browser: cookie jar, no automatic redirects. */
function browser(base, headers = {}) {
  const jar = new Map();
  const request = async (url, opts = {}) => {
    const h = { ...headers, ...(opts.headers || {}) };
    if (jar.size) h.cookie = [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
    const res = await fetch(url.startsWith('http') ? url : base + url, { ...opts, headers: h, redirect: 'manual' });
    for (const c of res.headers.getSetCookie()) {
      const [pair] = c.split(';');
      const i = pair.indexOf('=');
      const value = pair.slice(i + 1);
      if (value === 'deleted' || value === '') jar.delete(pair.slice(0, i)); else jar.set(pair.slice(0, i), value);
    }
    const text = await res.text();
    return { status: res.status, location: res.headers.get('location') || '', type: res.headers.get('content-type') || '', text, headers: res.headers };
  };
  const get = async (url, hops = 0) => {
    const r = await request(url);
    if ([301, 302, 303].includes(r.status) && hops < 6) return get(r.location, hops + 1);
    return r;
  };
  const login = async (user, pass) => {
    const r = await request('/wp-login.php', {
      method: 'POST',
      headers: { 'content-type': 'application/x-www-form-urlencoded', cookie: 'wordpress_test_cookie=WP%20Cookie%20check' },
      body: new URLSearchParams({ log: user, pwd: pass, 'wp-submit': 'Log In', testcookie: '1', redirect_to: `${base}/wp-admin/` }),
    });
    assert.equal(r.status, 302, `login ${user}: ${r.status}`);
  };
  return { request, get, login, jar };
}

async function runStorage(hpos) {
  const tag = hpos ? 'hpos' : 'classic-orders';
  console.log(`\n=== order storage: ${hpos ? 'HPOS' : 'classic posts'} ===`);
  const adminPass = `Adm-${Math.random().toString(36).slice(2)}A1!`;
  const port = await freePort();
  const wp = await provision({ pluginDir: path.resolve(PLUGIN), port, hpos, adminPassword: adminPass, log: (m) => console.log(`  .. ${m}`) });
  fs.copyFileSync(path.join(__dirname, 'cod-e2e-meta-bridge.php'), path.join(wp.site, 'wp-content', 'mu-plugins', 'cod-e2e-meta-bridge.php'));
  const base = wp.baseUrl;
  const call = async (method, route, body, ns = 'cod-e2e-meta') => {
    const res = await fetch(`${base}/?rest_route=/${ns}/v1${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    const text = await res.text();
    if (!res.ok) throw new Error(`${method} ${route} -> ${res.status} ${text.slice(0, 400)}`);
    return JSON.parse(text);
  };
  const main = (method, route, body) => call(method, route, body, 'cod-e2e');
  const store = await main('GET', '/store');
  assert.equal(store.hpos, hpos, `order storage ${JSON.stringify(store)}`);

  // WhatsApp: the plugin's real settings, calls answered inside WordPress. Meta Signal: the owner's own IDs.
  await main('POST', '/configure', { accessToken: 'WA-TOKEN', phoneNumberId: '1111', appSecret: APP_SECRET, verifyToken: 'v', graphBaseUrl: '' });
  const prep = await call('POST', '/prepare');
  const setMeta = (extra = {}) => call('POST', '/settings', { pixel_id: PIXEL, access_token: TOKEN, ...extra });
  await setMeta();
  // Consent signal of the test store (a stand-in consent plugin): '1' the buyer accepted, '0' refused, '' no consent plugin.
  const setMode = (mode = 'ok', consent = '1') => call('POST', '/mode', { mode, consent });
  await setMode();

  const log = async () => (await call('GET', '/log')).calls;
  const clearLog = () => call('POST', '/log/clear');
  const posts = async () => (await log()).filter((c) => c.method === 'POST');
  const events = async () => (await posts()).map((c) => JSON.parse(c.body.data)[0]);
  const rows = async () => (await call('GET', '/events')).rows;
  const runQueue = async () => { let total = 0; for (let i = 0; i < 12; i++) { const r = await call('POST', '/as-run'); total += r.ran; if (!r.ran) break; } return total; };
  const orderInfo = (id, keys = '') => call('GET', `/order-meta&id=${id}&keys=${encodeURIComponent(keys)}`);
  const setStatus = (id, status) => call('POST', '/status', { id, status });
  let msg = 0;
  const reply = async (id, text) => {
    const o = await orderInfo(id, '_codcw_wamid,_codcw_phone');
    const body = JSON.stringify({ object: 'whatsapp_business_account', entry: [{ changes: [{ field: 'messages', value: { metadata: { phone_number_id: '1111' }, messages: [{ id: `wamid.E2EIN${++msg}${Date.now()}`, from: o.meta._codcw_phone, type: 'text', text: { body: text }, timestamp: '1700000000', context: { id: o.meta._codcw_wamid } }] } }] }] });
    const res = await fetch(`${base}/?rest_route=/cod-confirm/v1/webhook`, { method: 'POST', headers: { 'content-type': 'application/json', 'x-hub-signature-256': `sha256=${crypto.createHmac('sha256', APP_SECRET).update(body).digest('hex')}` }, body });
    assert.equal(res.status, 200, `webhook ${res.status}`);
  };
  const buyer = () => {
    const b = browser(base, { 'user-agent': UA });
    b.jar.set('_fbp', FBP);
    b.jar.set('_fbc', FBC);
    b.jar.set('codcw_eid', EID);
    return b;
  };
  const form = (extra = {}) => ({ billing_first_name: BUYER.first, billing_last_name: BUYER.last, billing_email: BUYER.email, billing_phone: BUYER.phone, billing_country: 'TN', billing_address_1: BUYER.address, billing_city: BUYER.city, billing_state: 'Tunis', billing_postcode: BUYER.postcode, ...extra });

  /** Classic checkout: add to cart, scrape the nonce, POST to ?wc-ajax=checkout. Returns the order ID. */
  const classic = async (b = buyer(), extra = {}) => {
    await b.get(`/?add-to-cart=${prep.product}`);
    const page = await b.get(prep.classic_checkout);
    assert.equal(page.status, 200, `checkout page ${page.status}`);
    const nonce = page.text.match(/name="woocommerce-process-checkout-nonce"[^>]*value="([^"]+)"/)?.[1] || page.text.match(/id="woocommerce-process-checkout-nonce"[^>]*value="([^"]+)"/)?.[1];
    assert.ok(nonce, 'process-checkout nonce');
    const body = new URLSearchParams({ ...form(), payment_method: 'cod', 'woocommerce-process-checkout-nonce': nonce, _wp_http_referer: '/classic-checkout/', ...extra });
    const r = await b.request('/?wc-ajax=checkout', { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded', 'x-requested-with': 'XMLHttpRequest' }, body });
    const j = JSON.parse(r.text);
    assert.equal(j.result, 'success', `classic checkout: ${r.text.slice(0, 500)}`);
    return Number(j.redirect.match(/order-received\/(\d+)/)?.[1]);
  };
  /** Block checkout: the Store API calls the block checkout makes. Returns the order ID. */
  const block = async (b = buyer()) => {
    const cart = await b.request('/wp-json/wc/store/v1/cart');
    const nonce = cart.headers.get('nonce');
    assert.ok(nonce, 'Store API nonce');
    const h = { 'content-type': 'application/json', nonce };
    const add = await b.request('/wp-json/wc/store/v1/cart/add-item', { method: 'POST', headers: h, body: JSON.stringify({ id: prep.product, quantity: 1 }) });
    assert.ok([200, 201].includes(add.status), `add-item ${add.status} ${add.text.slice(0, 300)}`);
    const addr = { first_name: BUYER.first, last_name: BUYER.last, address_1: BUYER.address, address_2: '', city: BUYER.city, state: 'Tunis', postcode: BUYER.postcode, country: 'TN', phone: BUYER.phone };
    const r = await b.request('/wp-json/wc/store/v1/checkout', { method: 'POST', headers: { ...h, nonce: add.headers.get('nonce') || nonce }, body: JSON.stringify({ billing_address: { ...addr, email: BUYER.email }, shipping_address: addr, payment_method: 'cod', payment_data: [], customer_note: '' }) });
    assert.equal(r.status, 200, `store api checkout ${r.status} ${r.text.slice(0, 600)}`);
    return JSON.parse(r.text).order_id;
  };

  const ONLY_LEAD = (ev) => ev.filter((e) => e.event_name === 'Lead');
  const noRawPii = (calls) => {
    for (const c of calls) {
      const whole = JSON.stringify(c.body);
      for (const raw of RAW) assert.ok(!whole.includes(raw), `raw value "${raw}" found in the request to Meta`);
    }
  };

  // The same story on both checkouts.
  for (const [kind, place] of [['classic checkout', classic], ['block checkout', block]]) {
    const label = `[${tag}/${kind}]`;
    let id;
    await clearLog();

    await check(`${label} a COD order keeps the buyer signals on the order and queues one Lead, sends nothing yet`, async () => {
      id = await place();
      const o = await orderInfo(id, '_codcw_meta_consent,_codcw_meta_fbp,_codcw_meta_fbc,_codcw_meta_ip,_codcw_meta_ua,_codcw_meta_eid,_codcw_meta_lead,_codcw_meta_purchase');
      assert.equal(o.meta._codcw_meta_consent, '1');
      assert.equal(o.meta._codcw_meta_fbp, FBP);
      assert.equal(o.meta._codcw_meta_fbc, FBC);
      assert.equal(o.meta._codcw_meta_eid, EID);
      assert.equal(o.meta._codcw_meta_ip, '127.0.0.1');
      assert.ok(o.meta._codcw_meta_ua.startsWith('E2E-Buyer/1.0'), `ua ${o.meta._codcw_meta_ua}`);
      assert.ok(o.meta._codcw_meta_lead, 'Lead row recorded on the order');
      assert.equal(o.meta._codcw_meta_purchase, '', 'no Purchase when the order is placed');
      const r = (await rows()).filter((x) => Number(x.order_id) === id);
      assert.deepEqual(r.map((x) => [x.event_name, x.status]), [['Lead', 'queued']]);
      assert.equal((await posts()).length, 0, 'nothing sent during checkout');
    });

    await check(`${label} the queued Lead is sent: same event_id as the browser, hashed phone / e-mail / names / city / country, no raw personal data`, async () => {
      assert.ok(await runQueue() >= 1);
      const calls = await posts();
      assert.equal(calls.length, 1);
      const c = calls[0];
      assert.equal(c.url, `https://graph.facebook.com/v27.0/${PIXEL}/events`);
      assert.deepEqual(Object.keys(c.body).sort(), ['access_token', 'data']);
      assert.ok(!c.url.includes(TOKEN), 'token never in the URL');
      assert.equal(c.body.access_token, TOKEN);
      const e = JSON.parse(c.body.data)[0];
      assert.equal(e.event_name, 'Lead');
      assert.equal(e.event_id, EID, 'browser Lead event_id reused: Meta deduplicates');
      assert.equal(e.action_source, 'website');
      assert.ok(e.event_source_url.startsWith(base), e.event_source_url);
      assert.ok(Math.abs(e.event_time - Date.now() / 1000) < 600);
      assert.equal(e.custom_data, undefined, 'no value on a Lead');
      assert.deepEqual(e.user_data, {
        em: [sha('amira.benali@example.com')],
        ph: [sha('21620123456')],
        fn: [sha('amira')],
        ln: [sha('ben ali')],
        ct: [sha('tunis')],
        country: [sha('tn')],
        client_ip_address: '127.0.0.1',
        client_user_agent: UA,
        fbc: FBC,
        fbp: FBP,
      });
      if (process.env.META_E2E_DUMP) console.log(`SAMPLE ${JSON.stringify({ url: c.url.replace(PIXEL, '<PIXEL_ID>'), form: { data: JSON.parse(c.body.data), access_token: '<TOKEN>' } }, null, 2)}`);
      noRawPii(calls);
      assert.equal((await rows()).find((x) => Number(x.order_id) === id).status, 'sent');
    });

    await check(`${label} the buyer confirms on WhatsApp (signed webhook): one Purchase with the real value and currency`, async () => {
      await reply(id, '1');
      await runQueue();
      const ev = await events();
      assert.deepEqual(ev.map((e) => e.event_name), ['Lead', 'Purchase']);
      const p = ev[1];
      assert.deepEqual(p.custom_data, { value: 59.9, currency: 'TND' });
      assert.notEqual(p.event_id, EID);
      assert.match(p.event_id, /^codcw-[0-9a-f]{8}-purchase-\d+$/);
      if (process.env.META_E2E_DUMP) console.log(`SAMPLE ${JSON.stringify(p, null, 2)}`);
      noRawPii(await posts());
      const o = await orderInfo(id);
      assert.ok(o.notes.includes('Meta Signal: Purchase sent to Meta.'), o.notes.join(' | '));
    });

    await check(`${label} a second reply, a slot answer, completing the order, flipping the status: still one Purchase`, async () => {
      await reply(id, '1');
      await reply(id, 'A');
      await runQueue();
      await setStatus(id, 'completed');
      await setStatus(id, 'processing');
      await setStatus(id, 'completed');
      await runQueue();
      const ev = await events();
      assert.equal(ev.filter((e) => e.event_name === 'Purchase').length, 1);
      assert.equal(ONLY_LEAD(ev).length, 1);
      const r = (await rows()).filter((x) => Number(x.order_id) === id);
      assert.deepEqual(r.map((x) => [x.event_name, x.status]).sort(), [['Lead', 'sent'], ['Purchase', 'sent']]);
    });

    await check(`${label} the buyer refuses (reply 2): no Purchase, ever, even if the order is later reopened, confirmed and completed`, async () => {
      await clearLog();
      const b = await place();
      await runQueue();
      await reply(b, '2');
      assert.equal((await orderInfo(b)).status, 'cancelled');
      await runQueue();
      assert.deepEqual((await events()).map((e) => e.event_name), ['Lead']);
      assert.equal((await rows()).find((x) => Number(x.order_id) === b && x.event_name === 'Purchase').status, 'skipped');
      await setStatus(b, 'processing');
      await reply(b, '1');
      await setStatus(b, 'completed');
      await runQueue();
      assert.deepEqual((await events()).map((e) => e.event_name), ['Lead'], 'still only the Lead');
    });

    await check(`${label} an order cancelled, failed or refunded by the shop before it is confirmed never sends a Purchase`, async () => {
      await clearLog();
      for (const status of ['cancelled', 'failed', 'refunded']) {
        const o = await place();
        await runQueue();
        await setStatus(o, status);
        await setStatus(o, 'completed');
      }
      await runQueue();
      assert.deepEqual([...new Set((await events()).map((e) => e.event_name))], ['Lead']);
    });
  }

  await check(`[${tag}] stage "delivered": confirming sends nothing; the delivered status sends one Purchase`, async () => {
    await setMeta({ stage: 'delivered', delivered_status: 'completed' });
    await clearLog();
    const o = await classic();
    await runQueue();
    await reply(o, '1');
    await runQueue();
    assert.deepEqual((await events()).map((e) => e.event_name), ['Lead']);
    await setStatus(o, 'completed');
    await runQueue();
    await setStatus(o, 'on-hold');
    await setStatus(o, 'completed');
    await runQueue();
    assert.deepEqual((await events()).map((e) => e.event_name), ['Lead', 'Purchase']);
    assert.equal((await rows()).find((x) => Number(x.order_id) === o && x.event_name === 'Purchase').stage, 'delivered');
    await setMeta();
  });

  await check(`[${tag}] retry with backoff: 5xx, 429 and a network error are retried, then sent once; the event is the same`, async () => {
    await clearLog();
    const o = await classic();
    const seen = [];
    for (const mode of ['500', '429', 'network']) {
      await setMode(mode);
      await call('POST', '/as-run'); // one pass = one attempt
      const r = (await rows()).find((x) => Number(x.order_id) === o && x.event_name === 'Lead');
      seen.push([r.status, Number(r.attempts)]);
    }
    assert.deepEqual(seen, [['retry', 1], ['retry', 2], ['retry', 3]]);
    assert.ok((await call('GET', '/as-pending')).pending >= 1, 'next try is queued');
    await setMode('ok');
    await call('POST', '/as-run');
    const r = (await rows()).find((x) => Number(x.order_id) === o && x.event_name === 'Lead');
    assert.deepEqual([r.status, Number(r.attempts)], ['sent', 4]);
    assert.match(r.summary, /events_received=1/);
    const ev = await events();
    assert.equal(new Set(ev.map((e) => e.event_id)).size, 1, 'the same event_id each time');
    assert.equal((await call('GET', '/as-pending')).pending, 0);
  });

  await check(`[${tag}] an invalid token fails the event for good (no retry) and shows in the log`, async () => {
    await clearLog();
    await setMode('token');
    const o = await classic();
    await runQueue();
    const r = (await rows()).find((x) => Number(x.order_id) === o && x.event_name === 'Lead');
    assert.equal(r.status, 'failed');
    assert.match(r.summary, /code 190/);
    assert.equal((await call('GET', '/as-pending')).pending, 0);
    assert.equal((await call('GET', '/option&name=codcw_meta_check')).value.ok, false);
    await setMode('ok');
  });

  await check(`[${tag}] events older than 7 days are marked "too old" and never sent`, async () => {
    await clearLog();
    const o = await classic();
    await main('POST', '/clock', { advanceSeconds: 8 * 86400 });
    await runQueue();
    await main('POST', '/clock', { advanceSeconds: -8 * 86400 });
    const r = (await rows()).find((x) => Number(x.order_id) === o && x.event_name === 'Lead');
    assert.equal(r.status, 'too_old');
    assert.equal((await posts()).length, 0);
  });

  await check(`[${tag}] consent signal says "refused": nothing is kept on the order and no server event is sent, even with the consent box ticked`, async () => {
    await clearLog();
    await setMode('ok', '0');
    const o = await classic();
    await runQueue();
    const info = await orderInfo(o, '_codcw_meta_consent,_codcw_meta_fbp,_codcw_meta_ip,_codcw_meta_ua');
    assert.equal(info.meta._codcw_meta_consent, '0');
    assert.equal(info.meta._codcw_meta_fbp + info.meta._codcw_meta_ip + info.meta._codcw_meta_ua, '');
    await reply(o, '1');
    await setStatus(o, 'completed');
    await runQueue();
    assert.equal((await log()).length, 0, 'no call to Meta at all');
    const r = (await rows()).filter((x) => Number(x.order_id) === o);
    assert.deepEqual(r.map((x) => [x.status, x.reason]), [['skipped', 'no_consent'], ['skipped', 'no_consent']]);
    await setMode('ok');
  });

  await check(`[${tag}] no consent signal (no consent plugin): events are paused, nothing is kept or sent; a consent plugin later does not revive that order`, async () => {
    await clearLog();
    await setMode('ok', '');
    const o = await classic();
    const info = await orderInfo(o, '_codcw_meta_consent,_codcw_meta_fbp,_codcw_meta_ip,_codcw_meta_ua,_codcw_meta_eid');
    assert.equal(info.meta._codcw_meta_consent, '0');
    assert.equal(info.meta._codcw_meta_fbp + info.meta._codcw_meta_ip + info.meta._codcw_meta_ua + info.meta._codcw_meta_eid, '');
    // The checkout page does not even set the event ID cookie script.
    const page = await browser(base).get(prep.classic_checkout);
    assert.ok(!page.text.includes('window.codcwMetaEventId'), 'no script while paused');
    await setMode('ok');
    await reply(o, '1');
    await setStatus(o, 'completed');
    await runQueue();
    assert.equal((await log()).length, 0, 'no call to Meta at all');
    assert.deepEqual((await rows()).filter((x) => Number(x.order_id) === o).map((x) => x.reason), ['no_consent', 'no_consent']);
    // New orders of buyers who accepted are sent again.
    const n = await classic();
    await runQueue();
    assert.deepEqual((await events()).map((e) => e.event_name), ['Lead']);
    assert.equal((await orderInfo(n, '_codcw_meta_consent')).meta._codcw_meta_consent, '1');
  });

  await check(`[${tag}] module off or token missing: nothing is queued, kept or sent`, async () => {
    await clearLog();
    const before = (await rows()).length;
    await call('POST', '/settings', { enabled: '', pixel_id: PIXEL, access_token: TOKEN });
    const a = await classic();
    await call('POST', '/settings', { enabled: '1', pixel_id: PIXEL, access_token: '' });
    const b = await classic();
    await reply(a, '1');
    await setStatus(a, 'completed');
    await setStatus(b, 'completed');
    await runQueue();
    assert.equal((await rows()).length, before);
    assert.equal((await orderInfo(a, '_codcw_meta_consent')).meta._codcw_meta_consent, '');
    assert.equal((await log()).length, 0);
    await setMeta();
  });

  // ---- admin panel ----
  const admin = browser(base);
  await admin.login('admin', adminPass);
  await main('POST', '/clear-wizard-redirect'); // not about the Quick Confirm wizard (quick-real.js covers it)
  const pw = 'Meta-Pass-9!x';
  await main('POST', '/user', { login: 'e2e_customer', password: pw, role: 'customer' });
  await main('POST', '/user', { login: 'e2e_manager', password: pw, role: 'shop_manager' });
  const customer = browser(base);
  await customer.login('e2e_customer', pw);
  const manager = browser(base);
  await manager.login('e2e_manager', pw);
  const PAGE = '/wp-admin/admin.php?page=codcw-meta-signal';
  const nonces = (html) => [...html.matchAll(/name="_wpnonce"[^>]*value="([^"]+)"/g)].map((m) => m[1]);
  const adminPost = (b, fields) => b.request('/wp-admin/admin-post.php', { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(fields) });

  await check(`[${tag}] panel: opens for the shop manager, shows the last events, never the token, and does not call Meta`, async () => {
    await clearLog();
    const r = await manager.get(PAGE);
    assert.equal(r.status, 200);
    assert.ok(r.text.includes('Last 200 events'));
    assert.ok(r.text.includes('<td>Lead</td>') && r.text.includes('<td>Purchase</td>'));
    assert.ok(!r.text.includes(TOKEN), 'token never in the page');
    assert.ok(r.text.includes('Not checked yet') || r.text.includes('Token'), 'token status block');
    assert.equal((await log()).length, 0, 'opening the page never calls Meta');
  });

  await check(`[${tag}] panel: a customer and a visitor cannot open it or use the buttons`, async () => {
    const c = await customer.get(PAGE);
    assert.ok(![200].includes(c.status) || !c.text.includes('Last 200 events'), `customer got the page (${c.status})`);
    const nobody = browser(base);
    const n = await nobody.get(PAGE);
    assert.ok(!n.text.includes('Last 200 events'));
    const cp = await adminPost(customer, { action: 'codcw_meta_check', _wpnonce: 'abcdef1234' });
    assert.notEqual(cp.status, 200);
    assert.equal((await log()).length, 0);
  });

  await check(`[${tag}] panel: "Check token" needs a valid nonce; with it, one GET to Meta and a green status`, async () => {
    const page = await admin.get(PAGE);
    const [, checkNonce, testNonce] = nonces(page.text);
    assert.ok(checkNonce && testNonce, 'two button nonces');
    const bad = await adminPost(admin, { action: 'codcw_meta_check', _wpnonce: 'forged12345' });
    assert.equal(bad.status, 403);
    assert.equal((await log()).length, 0, 'forged nonce: no call');
    const ok = await adminPost(admin, { action: 'codcw_meta_check', _wpnonce: checkNonce });
    assert.equal(ok.status, 302);
    const calls = await log();
    assert.equal(calls.length, 1);
    assert.equal(calls[0].method, 'GET');
    assert.match(calls[0].url, new RegExp(`/v27\\.0/${PIXEL}\\?`));
    const after = await admin.get(PAGE);
    assert.ok(after.text.includes('Token accepted by Meta') && after.text.includes('color:#007017'));
    assert.ok(!after.text.includes(TOKEN));
  });

  await check(`[${tag}] panel: "Check token" with a Conversions API token (Graph code 100 on the dataset read) is "not conclusive", never red; code 190 stays red`, async () => {
    await clearLog();
    await setMode('permission');
    const nonce = nonces((await admin.get(PAGE)).text)[1];
    const r = await adminPost(admin, { action: 'codcw_meta_check', _wpnonce: nonce });
    assert.equal(r.status, 302);
    const html = (await admin.get(PAGE)).text;
    assert.ok(html.includes('Not conclusive'), 'neutral badge');
    assert.ok(html.includes('Meta did not allow reading the dataset with this token. This is normal for a Conversions API token. Use Send test event with your test code to verify.'));
    assert.ok(!html.includes('Token not accepted'));
    assert.ok(!html.includes(TOKEN));
    await setMode('token');
    await adminPost(admin, { action: 'codcw_meta_check', _wpnonce: nonces((await admin.get(PAGE)).text)[1] });
    const red = (await admin.get(PAGE)).text;
    assert.ok(red.includes('Token not accepted') && !red.includes('Not conclusive'));
    await setMode('ok');
  });

  await check(`[${tag}] panel: "Send test event" sends one Purchase with the test code and made-up hashed data (saved code is reused); a bad token shows red`, async () => {
    await clearLog();
    const page = await admin.get(PAGE);
    const testNonce = nonces(page.text)[2];
    const r = await adminPost(admin, { action: 'codcw_meta_test', _wpnonce: testNonce, test_event_code: 'TEST12345' });
    assert.equal(r.status, 302);
    const calls = await posts();
    assert.equal(calls.length, 1);
    assert.equal(calls[0].body.test_event_code, 'TEST12345');
    const e = JSON.parse(calls[0].body.data)[0];
    assert.equal(e.event_name, 'Purchase');
    assert.equal(e.custom_data.value, 99);
    assert.deepEqual(e.user_data.em, [sha('test@example.com')]);
    assert.ok(!JSON.stringify(calls[0].body).includes('test@example.com'));
    const html = (await admin.get(PAGE)).text;
    assert.ok(html.includes('Test event received'));
    assert.ok(html.includes('events_received=1'));
    // The code is saved with the settings: the button works again with an empty field.
    await clearLog();
    const saved = await adminPost(admin, { action: 'codcw_meta_test', _wpnonce: nonces((await admin.get(PAGE)).text)[2], test_event_code: '' });
    assert.equal(saved.status, 302);
    assert.equal((await posts())[0].body.test_event_code, 'TEST12345');
    await setMode('token');
    const again = await adminPost(admin, { action: 'codcw_meta_test', _wpnonce: nonces((await admin.get(PAGE)).text)[2], test_event_code: 'TEST12345' });
    assert.equal(again.status, 302);
    const bad = (await admin.get(PAGE)).text;
    assert.ok(bad.includes('Test event failed') && bad.includes('color:#b32d2e'));
    assert.ok(!bad.includes(TOKEN));
    await setMode('ok');
  });

  await check(`[${tag}] panel: while paused (no consent signal) a notice shows on every admin page, the page has no site-wide consent box; the "Why" column explains each event`, async () => {
    await setMode('ok', '');
    const dash = await admin.get('/wp-admin/index.php');
    assert.ok(dash.text.includes('events are paused because no consent plugin reports the consent of each buyer'), 'notice on the dashboard');
    const html = (await admin.get(PAGE)).text;
    assert.ok(html.includes('No consent signal found: nothing is sent.'));
    assert.ok(!html.includes('consent_confirmed') && !html.includes('My site already collects consent'), 'no site-wide box');
    for (const phrase of ['Sent: order placed', 'Sent: buyer confirmed on WhatsApp', 'Skipped: consent not given', 'Skipped: older than 7 days', 'Skipped: order cancelled, failed or refunded before confirmation']) {
      assert.ok(html.includes(`<td>${phrase}</td>`), `"${phrase}" in the Why column`);
    }
    await setMode('ok');
    assert.ok(!(await admin.get('/wp-admin/index.php')).text.includes('events are paused'), 'notice gone once a consent signal exists');
  });

  await check(`[${tag}] settings: saving with an empty token keeps the saved token; a new token replaces it; the page never prints it`, async () => {
    const page = await admin.get(PAGE);
    const nonce = nonces(page.text)[0];
    const save = (fields) => admin.request('/wp-admin/options.php', { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ option_page: 'codcw_meta', action: 'update', _wpnonce: nonce, _wp_http_referer: PAGE, ...fields }) });
    let r = await save({ 'codcw_meta[enabled]': '1', 'codcw_meta[pixel_id]': PIXEL, 'codcw_meta[consent_confirmed]': '1', 'codcw_meta[access_token]': '', 'codcw_meta[stage]': 'delivered', 'codcw_meta[delivered_status]': 'completed' });
    assert.equal(r.status, 302, `options.php ${r.status} ${r.text.slice(0, 200)}`);
    let v = (await call('GET', '/option&name=codcw_meta')).value;
    assert.equal(v.access_token, `${TOKEN.length} chars`);
    assert.equal(v.stage, 'delivered');
    assert.equal(v.consent_confirmed, undefined, 'a posted site-wide consent box is not saved');
    r = await save({ 'codcw_meta[enabled]': '1', 'codcw_meta[pixel_id]': PIXEL, 'codcw_meta[access_token]': 'NEWTOKEN123', 'codcw_meta[stage]': 'confirmed', 'codcw_meta[delivered_status]': 'cancelled' });
    v = (await call('GET', '/option&name=codcw_meta')).value;
    assert.equal(v.access_token, '11 chars');
    assert.equal(v.delivered_status, 'completed', 'cancelled can not be the delivered status');
    assert.ok(!(await admin.get(PAGE)).text.includes('NEWTOKEN123'));
    assert.equal((await call('GET', '/option&name=codcw_meta_check')).value, false, 'a new token forgets the last check');
    await setMeta();
  });

  await check(`[${tag}] the checkout page sets the shared event ID without any request; Meta is called by nothing but the queue`, async () => {
    const b = browser(base);
    const r = await b.get(prep.classic_checkout);
    assert.equal(r.status, 200);
    assert.ok(r.text.includes('window.codcwMetaEventId'), 'inline script on the checkout page');
    assert.ok(!/<script[^>]+src=["'][^"']*facebook/i.test(r.text), 'no Meta script is loaded by the plugin');
    const home = await browser(base).get('/');
    assert.ok(!home.text.includes('codcwMetaEventId'), 'not on other pages');
  });

  await check(`[${tag}] uninstall removes the options, the table, the queued jobs and the buyer signals kept on orders (not the other order meta)`, async () => {
    const o = await classic();
    const before = await orderInfo(o);
    assert.ok(before.meta_keys.some((k) => k.startsWith('_codcw_meta_')), 'meta present before');
    const state = await call('POST', '/uninstall');
    assert.equal(state.table_exists, false);
    assert.deepEqual(state.options, [false, false, false, false, false]);
    const after = await orderInfo(o);
    assert.deepEqual(after.meta_keys.filter((k) => k.startsWith('_codcw_meta_')), []);
    assert.ok(after.meta_keys.includes('_codcw_state'), 'WhatsApp order meta stays');
    assert.equal((await call('GET', '/as-pending')).pending, 0);
  });

  await check(`[${tag}] no PHP notices or warnings from the plugin in debug.log`, async () => {
    const dl = fs.existsSync(wp.debugLog) ? fs.readFileSync(wp.debugLog, 'utf8') : '';
    const mine = dl.split('\n').filter((l) => /takeed-cod-order-confirmation|codcw|CodConfirm/i.test(l));
    assert.deepEqual(mine, []);
  });

  wp.server.kill();
}

(async () => {
  const args = process.argv.slice(2);
  const only = args.includes('--storage') ? args[args.indexOf('--storage') + 1] : '';
  if (only !== 'hpos') await runStorage(false);
  if (only !== 'classic') await runStorage(true);
  const failed = RESULTS.filter((r) => !r.ok);
  console.log(`\n${RESULTS.length - failed.length}/${RESULTS.length} Meta Signal scenarios passed`);
  const out = args.includes('--json') ? args[args.indexOf('--json') + 1] : '';
  if (out) fs.writeFileSync(out, JSON.stringify({ total: RESULTS.length, failed: failed.length, results: RESULTS }, null, 2));
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
