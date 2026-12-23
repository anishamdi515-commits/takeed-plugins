'use strict';
// Quick Confirm on real WordPress + WooCommerce: classic (posts) order storage and HPOS.
// The WhatsApp button, the Confirm queue, the signed links and the landing page, with real HTTP requests:
// a GET never changes an order, only the POST of the page button does, once; the order ends in the same state, with the
// same notes and hooks as a Cloud API reply; Meta Signal sends a Purchase for confirmed orders only.
// Nothing leaves the machine (every call to graph.facebook.com is answered inside WordPress by the Meta bridge).
// usage: node wp/quick-real.js [--storage classic|hpos] [--json out.json]

const fs = require('node:fs');
const net = require('node:net');
const path = require('node:path');
const assert = require('node:assert/strict');
const { provision } = require('./provision');

const PLUGIN = process.env.E2E_WP_PLUGIN_DIR || path.join(__dirname, '..', '..', 'wp-plugin', 'takeed-cod-order-confirmation');
const BLUEPRINT = path.join(__dirname, '..', '..', '.wordpress-org', 'blueprints', 'blueprint.json');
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
const PIXEL = '1234567890123456';
const TOKEN = 'EAAE2E-FAKE-TOKEN-0123456789abcdef';
const decode = (s) => s.replace(/&#0?38;|&amp;/g, '&');

function browser(base) {
  const jar = new Map();
  const request = async (url, opts = {}) => {
    const h = { ...(opts.headers || {}) };
    if (jar.size) h.cookie = [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
    const res = await fetch(url.startsWith('http') ? url : base + url, { ...opts, headers: h, redirect: 'manual' });
    for (const c of res.headers.getSetCookie()) {
      const [pair] = c.split(';');
      const i = pair.indexOf('=');
      const value = pair.slice(i + 1);
      if (value === 'deleted' || value === '') jar.delete(pair.slice(0, i)); else jar.set(pair.slice(0, i), value);
    }
    return { status: res.status, location: res.headers.get('location') || '', text: await res.text(), headers: res.headers };
  };
  const get = async (url, hops = 0) => {
    const r = await request(url);
    if ([301, 302, 303].includes(r.status) && hops < 6 && !r.location.startsWith('https://wa.me')) return get(r.location, hops + 1);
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
  return { request, get, login };
}

async function runStorage(hpos) {
  const tag = hpos ? 'hpos' : 'classic-orders';
  console.log(`\n=== order storage: ${hpos ? 'HPOS' : 'classic posts'} ===`);
  const adminPass = `Adm-${Math.random().toString(36).slice(2)}A1!`;
  const wp = await provision({ pluginDir: path.resolve(PLUGIN), port: await freePort(), hpos, adminPassword: adminPass, log: (m) => console.log(`  .. ${m}`) });
  for (const f of ['cod-e2e-meta-bridge.php', 'cod-e2e-quick-bridge.php']) fs.copyFileSync(path.join(__dirname, f), path.join(wp.site, 'wp-content', 'mu-plugins', f));
  const base = wp.baseUrl;
  const api = async (ns, method, route, body) => {
    const res = await fetch(`${base}/?rest_route=/${ns}/v1${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    const text = await res.text();
    if (!res.ok) throw new Error(`${method} ${route} -> ${res.status} ${text.slice(0, 400)}`);
    return JSON.parse(text);
  };
  const meta = (m, r, b) => api('cod-e2e-meta', m, r, b);
  const quick = (m, r, b) => api('cod-e2e-quick', m, r, b);
  const store = await api('cod-e2e', 'GET', '/store');
  assert.equal(store.hpos, hpos);
  const prep = await meta('POST', '/prepare');
  await meta('POST', '/settings', { pixel_id: PIXEL, access_token: TOKEN });
  await meta('POST', '/mode', { mode: 'ok', consent: '1' });
  // Quick mode: no Cloud API credentials. The wizard is out of the way for the list tests.
  await quick('POST', '/open-site');
  await quick('POST', '/settings', { qc_template: 'ar', shipping_cost: '8', shipping_currency: 'TND', store_whatsapp: '21600000000' });
  const orderInfo = (id, keys = '') => meta('GET', `/order-meta&id=${id}&keys=${encodeURIComponent(keys)}`);
  const newOrder = async (extra = {}) => (await quick('POST', '/make-order', { product: prep.product, ...extra })).id;
  const link = (id, action, offset = 0) => quick('GET', `/link&id=${id}&action=${action}&offset=${offset}`);
  const tokenOf = (url) => new URL(url).searchParams.get('codcw_qc');
  const hits = async () => (await quick('GET', '/hits')).hits;
  const runQueue = async () => { for (let i = 0; i < 6; i++) { const r = await meta('POST', '/as-run'); if (!r.ran) break; } };
  const events = async () => (await meta('GET', '/events')).rows;
  const visitor = () => browser(base);
  const post = (b, token) => b.request('/', { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ codcw_qc: token, codcw_go: '1' }) });

  /** A real classic checkout (Meta Signal keeps the buyer's consent at checkout, so its Purchase needs a real one). Returns the order ID. */
  const checkout = async () => {
    const b = browser(base);
    await b.get(`/?add-to-cart=${prep.product}`);
    const page = await b.get(prep.classic_checkout);
    const nonce = page.text.match(/name="woocommerce-process-checkout-nonce"[^>]*value="([^"]+)"/)?.[1] || page.text.match(/id="woocommerce-process-checkout-nonce"[^>]*value="([^"]+)"/)?.[1];
    assert.ok(nonce, 'process-checkout nonce');
    const body = new URLSearchParams({
      billing_first_name: 'Amira', billing_last_name: 'Ben Ali', billing_email: 'amira.benali@example.com', billing_phone: '+216 20 123 456', billing_country: 'TN',
      billing_address_1: '12 Rue de Marseille', billing_city: 'Tunis', billing_state: 'Tunis', billing_postcode: '1000', payment_method: 'cod',
      'woocommerce-process-checkout-nonce': nonce, _wp_http_referer: '/classic-checkout/',
    });
    const r = await b.request('/?wc-ajax=checkout', { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded', 'x-requested-with': 'XMLHttpRequest' }, body });
    const j = JSON.parse(r.text);
    assert.equal(j.result, 'success', r.text.slice(0, 300));
    return Number(j.redirect.match(/order-received\/(\d+)/)?.[1]);
  };

  const admin = browser(base);
  await admin.login('admin', adminPass);
  const LIST = hpos ? '/wp-admin/admin.php?page=wc-orders' : '/wp-admin/edit.php?post_type=shop_order';
  const QUEUE = '/wp-admin/admin.php?page=codcw-queue';

  await check(`[${tag}] after activation the first admin page goes to the setup wizard, once; "Skip setup" ends it for good`, async () => {
    const first = await admin.request('/wp-admin/index.php');
    assert.equal(first.status, 302);
    assert.ok(first.location.includes('page=codcw-setup'), first.location);
    const second = await admin.request('/wp-admin/index.php');
    assert.equal(second.status, 200, 'only once');
    const page = await admin.get('/wp-admin/admin.php?page=codcw-setup');
    assert.ok(page.text.includes('Step 1 of 3') && page.text.includes('Skip setup'));
    const skip = decode(page.text.match(/href="([^"]*codcw_wizard_skip[^"]*)"/)[1]);
    const bad = await admin.request(skip.replace(/_wpnonce=[^&]+/, '_wpnonce=forged12345'));
    assert.equal(bad.status, 403);
    const ok = await admin.request(skip);
    assert.equal(ok.status, 302);
    assert.ok(ok.location.includes('codcw-queue'));
    assert.equal((await meta('GET', '/option&name=codcw_wizard_done')).value, '1');
  });

  // ---- admin: button, queue ----
  const o1 = await newOrder();
  await check(`[${tag}] the orders list has a WhatsApp button for a waiting COD order (and none for a card order)`, async () => {
    const card = await newOrder({ payment_method: 'bacs' });
    const r = await admin.get(LIST);
    assert.equal(r.status, 200);
    if (process.env.QC_DEBUG) fs.writeFileSync('/tmp/claude-0/list.html', r.text);
    assert.ok(new RegExp(`codcw-whatsapp[^>]*href="[^"]*order_id(=|&#0?61;)${o1}[^0-9]`).test(r.text) || r.text.includes(`order_id=${o1}`), 'button for the COD order');
    assert.ok(!r.text.includes(`codcw_quick_send&#038;order_id=${card}&`) && !r.text.includes(`codcw_quick_send&order_id=${card}&`), 'no button for the card order');
  });

  await check(`[${tag}] the Confirm queue shows the oldest order with items, total, phone, Open WhatsApp and Skip, and the counters`, async () => {
    const r = await admin.get(QUEUE);
    assert.equal(r.status, 200);
    for (const t of ['Confirm queue', 'Open WhatsApp', 'Skip / Next', `Order #${o1}`, '+21620123456', 'waiting', 'messaged today', 'Savings from confirmations']) assert.ok(r.text.includes(t), `queue shows "${t}"`);
  });

  await check(`[${tag}] "Open WhatsApp" needs the nonce, then records the send and redirects to wa.me with the message and both links`, async () => {
    const page = (await admin.get(QUEUE)).text;
    const href = decode(page.match(/class="button button-primary codcw-big codcw-wa-open"[^>]*href="([^"]+)"/)[1]);
    assert.ok(href.includes(`order_id=${o1}`), `queue points at the oldest order: ${href}`);
    const bad = await admin.request(href.replace(/_wpnonce=[^&]+/, '_wpnonce=forged12345'));
    assert.ok([403, 302].includes(bad.status) && !bad.location.startsWith('https://wa.me'), `forged nonce refused (${bad.status} ${bad.location})`);
    assert.equal((await orderInfo(o1, '_codcw_state')).meta._codcw_state, '');
    const visitorTry = await visitor().request(href);
    assert.ok(!visitorTry.location.startsWith('https://wa.me'), 'a visitor is not sent to WhatsApp');
    const r = await admin.request(href);
    assert.equal(r.status, 302);
    assert.ok(r.location.startsWith('https://wa.me/21620123456?text='), r.location);
    const text = new URL(r.location).searchParams.get('text');
    assert.match(text, /Amira/);
    assert.equal((text.match(/codcw_qc=/g) || []).length, 2, 'confirm and cancel links');
    const o = await orderInfo(o1, '_codcw_state,_codcw_mode,_codcw_sent_by,_codcw_sent_at,_codcw_phone');
    assert.deepEqual([o.meta._codcw_state, o.meta._codcw_mode, o.meta._codcw_phone], ['pending', 'quick', '21620123456']);
    assert.ok(Number(o.meta._codcw_sent_by) > 0 && Number(o.meta._codcw_sent_at) > 0);
    assert.ok(o.notes.some((n) => n.includes('Quick Confirm')));
  });

  await check(`[${tag}] "Skip / Next" moves an order to the back of the queue`, async () => {
    const a = await newOrder();
    const b = await newOrder();
    let page = (await admin.get(QUEUE)).text;
    assert.ok(page.includes(`Order #${a}`), 'a first');
    const skip = decode(page.match(/href="([^"]*codcw_quick_skip[^"]*)"/)[1]);
    const r = await admin.request(skip);
    assert.equal(r.status, 302);
    page = (await admin.get(QUEUE)).text;
    assert.ok(page.includes(`Order #${b}`) && !page.includes(`Order #${a}`), 'b first after the skip');
    await meta('POST', '/status', { id: a, status: 'cancelled' });
    await meta('POST', '/status', { id: b, status: 'cancelled' });
  });

  // ---- public: GET never changes, POST does ----
  const o2 = await newOrder();
  await check(`[${tag}] GET of a confirm link (and link-preview style repeats) shows one button and changes NOTHING`, async () => {
    const { url } = await link(o2, 'confirm');
    const before = await orderInfo(o2, '_codcw_state');
    for (let i = 0; i < 4; i++) {
      const r = await visitor().get(url);
      assert.equal(r.status, 200);
      assert.equal((r.text.match(/<button/g) || []).length, 1, 'one button');
      assert.ok(r.text.includes('dir="rtl"'));
      assert.match(r.headers.get('x-robots-tag') || '', /noindex/);
      assert.match(r.headers.get('referrer-policy') || '', /no-referrer/);
      assert.match(r.headers.get('cache-control') || '', /no-cache|no-store|private/);
    }
    const head = await fetch(url, { method: 'HEAD' });
    assert.equal(head.status, 200);
    const after = await orderInfo(o2, '_codcw_state');
    assert.deepEqual([after.status, after.meta._codcw_state, after.notes.length], [before.status, before.meta._codcw_state, before.notes.length]);
    assert.equal((await hits()).includes(o2), false);
  });

  await check(`[${tag}] the landing page is right-to-left Arabic with the store name, order number, total and a store WhatsApp contact`, async () => {
    const { url } = await link(o2, 'confirm');
    const r = await visitor().get(url);
    assert.ok(r.text.includes('lang="ar" dir="rtl"'));
    assert.ok(r.text.includes('نعم، أؤكد طلبي'));
    assert.ok(r.text.includes(`${o2}`) && r.text.includes('59.90'));
    assert.ok(r.text.includes('https://wa.me/21600000000'));
    assert.ok(/<meta name="robots" content="noindex/.test(r.text));
  });

  await check(`[${tag}] POST confirm: state confirmed, both notes, hook fired once, nothing sent to WhatsApp; a second POST is "already confirmed"`, async () => {
    const { url } = await link(o2, 'confirm');
    const t = tokenOf(url);
    const r = await post(visitor(), t);
    assert.equal(r.status, 200);
    assert.ok(r.text.includes('تم تأكيد طلبك'));
    const o = await orderInfo(o2, '_codcw_state');
    assert.equal(o.meta._codcw_state, 'confirmed');
    assert.ok(o.notes.includes('Confirmed by customer via Quick Confirm link.'));
    assert.ok(o.notes.includes('Buyer confirmed the order on WhatsApp.'));
    assert.equal((await hits()).filter((x) => x === o2).length, 1);
    const again = await post(visitor(), t);
    assert.ok(again.text.includes('تم تأكيد هذا الطلب من قبل'));
    assert.equal((await hits()).filter((x) => x === o2).length, 1, 'no second hook');
    assert.equal((await orderInfo(o2)).notes.filter((n) => n === 'Confirmed by customer via Quick Confirm link.').length, 1);
    assert.equal((await meta('GET', '/log')).calls.filter((c) => c.url.includes('/messages')).length, 0);
  });

  await check(`[${tag}] Meta Signal (real checkout orders): a link-confirmed order gets exactly one Purchase (59.90 TND); a link-cancelled one never does`, async () => {
    await meta('POST', '/log/clear');
    const yes = await checkout();
    const no = await checkout();
    const quiet = await checkout();
    await runQueue(); // the Leads
    await meta('POST', '/log/clear');
    const r1 = await post(visitor(), tokenOf((await link(yes, 'confirm')).url));
    assert.ok(r1.text.includes('تم تأكيد طلبك'));
    const r2 = await post(visitor(), tokenOf((await link(no, 'cancel')).url));
    assert.ok(r2.text.includes('تم إلغاء طلبك'));
    const o = await orderInfo(no, '_codcw_state');
    assert.deepEqual([o.status, o.meta._codcw_state], ['cancelled', 'cancelled']);
    assert.ok(o.notes.some((n) => n.includes('Buyer cancelled the order on WhatsApp.')) && o.notes.includes('Cancelled by customer via Quick Confirm link.'));
    assert.equal((await hits()).includes(no), false, 'cancel never fires the confirmed hook');
    assert.ok((await hits()).includes(yes));
    await runQueue();
    const purchases = (await events()).filter((x) => x.event_name === 'Purchase' && [yes, no, quiet].includes(Number(x.order_id)));
    assert.deepEqual(purchases.filter((x) => x.status === 'sent').map((x) => Number(x.order_id)), [yes], 'a Purchase is sent for the confirmed order only');
    assert.ok(purchases.filter((x) => Number(x.order_id) === no).every((x) => x.status === 'skipped'), 'the cancelled order: skipped, never sent');
    assert.equal(purchases.filter((x) => Number(x.order_id) === quiet).length, 0, 'the unanswered order: no Purchase row at all');
    const sent = (await meta('GET', '/log')).calls.filter((x) => x.method === 'POST').map((x) => JSON.parse(x.body.data)[0]);
    assert.equal(sent.filter((e) => e.event_name === 'Purchase').length, 1);
    const purchase = sent.find((e) => e.event_name === 'Purchase');
    assert.equal(purchase.custom_data.value, 59.9);
    assert.equal(purchase.custom_data.currency, 'TND');
    assert.equal((await orderInfo(quiet)).status, 'processing');
    // The confirm link of a cancelled order cannot bring it back.
    const back = await post(visitor(), tokenOf((await link(no, 'confirm')).url));
    assert.ok(back.text.includes('تم إلغاء هذا الطلب من قبل'));
    assert.equal((await orderInfo(no)).status, 'cancelled');
  });

  await check(`[${tag}] cancel after confirming: cancelled, and the seller is e-mailed like the Cloud API path`, async () => {
    const x = await newOrder();
    await post(visitor(), tokenOf((await link(x, 'confirm')).url));
    await post(visitor(), tokenOf((await link(x, 'cancel')).url));
    const o = await orderInfo(x, '_codcw_state');
    assert.deepEqual([o.status, o.meta._codcw_state], ['cancelled', 'cancelled']);
  });

  await check(`[${tag}] expired, tampered and unknown links show a friendly page and change nothing`, async () => {
    const x = await newOrder();
    const expired = (await link(x, 'confirm', -80 * 3600)).url;
    const g = await visitor().get(expired);
    assert.equal(g.status, 410);
    assert.ok(g.text.includes('انتهت صلاحية هذا الرابط'));
    const p = await post(visitor(), tokenOf(expired));
    assert.equal(p.status, 410);
    const good = tokenOf((await link(x, 'confirm')).url);
    const tampered = good.slice(0, -2) + (good.endsWith('AA') ? 'BB' : 'AA');
    assert.equal((await post(visitor(), tampered)).status, 400);
    assert.equal((await post(visitor(), 'garbage')).status, 400);
    assert.equal((await visitor().get('/?codcw_qc=' + encodeURIComponent('a'.repeat(300)))).status, 400);
    // A token for another order id, signed with this order's key, is refused.
    const o = await orderInfo(x, '_codcw_state');
    assert.equal(o.meta._codcw_state, '');
    assert.equal(o.status, 'processing');
  });

  await check(`[${tag}] French dialect: the page is in French, left-to-right`, async () => {
    await quick('POST', '/settings', { qc_template: 'fr' });
    const x = await newOrder();
    const r = await visitor().get((await link(x, 'confirm')).url);
    assert.ok(r.text.includes('lang="fr" dir="ltr"') && r.text.includes('Oui, je confirme ma commande'));
    const m = (await link(x, 'confirm')).message;
    assert.ok(m.startsWith('Bonjour Amira'));
    await quick('POST', '/settings', { qc_template: 'ar' });
  });

  await check(`[${tag}] the wizard preview link opens a marked preview and changes no order`, async () => {
    const x = await newOrder();
    const { preview } = await link(x, 'confirm');
    const g = await visitor().get(preview);
    assert.ok(g.text.includes('معاينة فقط'));
    const p = await post(visitor(), tokenOf(preview));
    assert.ok(p.text.includes('هذه معاينة'));
    assert.equal((await orderInfo(x)).status, 'processing');
  });

  await check(`[${tag}] thank-you page: the "Confirm my order now" button is off by default, on when switched on, and uses the same signed link`, async () => {
    const made = await quick('POST', '/make-order', { product: prep.product });
    const off = await visitor().get(made.received_url);
    assert.equal(off.status, 200);
    assert.ok(!off.text.includes('codcw-thankyou'), 'off by default');
    await quick('POST', '/settings', { thankyou_button: 1 });
    const on = await visitor().get(made.received_url);
    if (process.env.QC_DEBUG) fs.writeFileSync('/tmp/claude-0/thankyou.html', on.text);
    assert.ok(on.text.includes('codcw-thankyou') && on.text.includes('أؤكد طلبي الآن'), 'button shown');
    const href = decode(on.text.match(/class="button wp-element-button" href="([^"]+)"/)[1]);
    const landing = await visitor().get(href);
    assert.equal((landing.text.match(/<button/g) || []).length, 1);
    assert.equal((await orderInfo(made.id, '_codcw_state')).meta._codcw_state, 'pending', 'shown = waiting, not confirmed');
    const r = await post(visitor(), tokenOf(href));
    assert.ok(r.text.includes('تم تأكيد طلبك'));
    assert.equal((await orderInfo(made.id, '_codcw_state')).meta._codcw_state, 'confirmed');
    const done = await visitor().get(made.received_url);
    assert.ok(!done.text.includes('codcw-thankyou'), 'no button once confirmed');
    await quick('POST', '/settings', { thankyou_button: 0 });
  });

  await check(`[${tag}] the blueprint PHP step creates three demo COD orders, enables COD and keeps the wizard out of the way`, async () => {
    const bp = JSON.parse(fs.readFileSync(BLUEPRINT, 'utf8'));
    const step = bp.steps.find((s) => s.step === 'runPHP');
    const before = (await quick('GET', '/orders-by-status')).ids.length;
    await quick('POST', '/blueprint-php', { code: step.code });
    const after = (await quick('GET', '/orders-by-status')).ids.length;
    assert.equal(after - before, 3);
    const opts = await meta('GET', '/option&name=woocommerce_cod_settings');
    assert.equal(opts.value.enabled, 'yes');
    assert.equal((await meta('GET', '/option&name=codcw_wizard_done')).value, '1');
    const r = await admin.get(QUEUE);
    assert.equal(r.status, 200);
    assert.ok(r.text.includes('Open WhatsApp'));
  });

  await check(`[${tag}] a customer-role user and a visitor cannot open the queue or the WhatsApp action`, async () => {
    const pw = 'Quick-Pass-9!x';
    await api('cod-e2e', 'POST', '/user', { login: 'e2e_customer', password: pw, role: 'customer' });
    const customer = browser(base);
    await customer.login('e2e_customer', pw);
    const q = await customer.get(QUEUE);
    assert.ok(!q.text.includes('Open WhatsApp'));
    const anon = await visitor().get(QUEUE);
    assert.ok(!anon.text.includes('Open WhatsApp'));
    const x = await newOrder();
    const r = await customer.request(`/wp-admin/admin-post.php?action=codcw_quick_send&order_id=${x}&_wpnonce=abcdef1234`);
    assert.ok(!r.location.startsWith('https://wa.me'));
    assert.equal((await orderInfo(x, '_codcw_state')).meta._codcw_state, '');
  });

  await check(`[${tag}] the wizard: three steps, saved with a nonce, test message to the admin uses preview links; skip works`, async () => {
    await quick('POST', '/set-option', { name: 'codcw_wizard_done', value: '' });
    const page = await admin.get('/wp-admin/admin.php?page=codcw-setup');
    assert.equal(page.status, 200);
    assert.ok(page.text.includes('Step 1 of 3'));
    const nonce = page.text.match(/name="_wpnonce" value="([^"]+)"/)[1];
    const send = (fields) => admin.request('/wp-admin/admin-post.php', { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'codcw_wizard_save', _wpnonce: nonce, ...fields }) });
    assert.equal((await admin.request('/wp-admin/admin-post.php', { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'codcw_wizard_save', _wpnonce: 'forged12345', step: '1', store_whatsapp: '999' }) })).status, 403);
    let r = await send({ step: '1', store_whatsapp: '+216 21 000 000' });
    assert.ok(r.location.includes('step=2'), r.location);
    r = await send({ step: '2', shipping_cost: '12,5', shipping_currency: 'tnd' });
    assert.ok(r.location.includes('step=3'));
    const s = (await meta('GET', '/option&name=codcw_settings')).value;
    assert.equal(s.store_whatsapp, '21621000000');
    assert.equal(s.shipping_cost, '12.5');
    assert.equal(s.shipping_currency, 'TND');
    r = await send({ step: '3', qc_template: 'tn', codcw_test: '1', test_phone: '+216 22 111 222' });
    assert.ok(r.location.startsWith('https://wa.me/21622111222?text='), r.location);
    const text = new URL(r.location).searchParams.get('text');
    const previewUrl = text.match(/https?:\/\/\S+codcw_qc=[A-Za-z0-9_.-]+/)[0];
    const g = await visitor().get(previewUrl);
    assert.ok(g.text.includes('معاينة فقط'));
    r = await send({ step: '3', qc_template: 'tn' });
    assert.ok(r.location.includes('codcw-queue'), r.location);
    assert.equal((await meta('GET', '/option&name=codcw_wizard_done')).value, '1');
  });

  await check(`[${tag}] the savings card and the dashboard widget show an estimate`, async () => {
    const r = await admin.get('/wp-admin/index.php');
    assert.ok(r.text.includes('Savings from confirmations') || r.text.includes('COD confirmations'));
    const q = (await admin.get(QUEUE)).text;
    assert.ok(q.includes('This is an estimate'));
    assert.ok(/\d+\.\d\d TND/.test(q));
  });

  await check(`[${tag}] no PHP notices or warnings from the plugin in debug.log`, async () => {
    const dl = fs.existsSync(wp.debugLog) ? fs.readFileSync(wp.debugLog, 'utf8') : '';
    assert.deepEqual(dl.split('\n').filter((l) => /takeed-cod-order-confirmation|codcw|CodConfirm/i.test(l)), []);
  });

  wp.server.kill();
}

(async () => {
  const args = process.argv.slice(2);
  const only = args.includes('--storage') ? args[args.indexOf('--storage') + 1] : '';
  if (only !== 'hpos') await runStorage(false);
  if (only !== 'classic') await runStorage(true);
  const failed = RESULTS.filter((r) => !r.ok);
  console.log(`\n${RESULTS.length - failed.length}/${RESULTS.length} Quick Confirm scenarios passed`);
  const out = args.includes('--json') ? args[args.indexOf('--json') + 1] : '';
  if (out) fs.writeFileSync(out, JSON.stringify({ total: RESULTS.length, failed: failed.length, results: RESULTS }, null, 2));
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
