'use strict';
// COD packing slip on real WordPress + WooCommerce, classic (posts) order storage and HPOS (custom order tables).
// Real HTTP, real logins (shop manager, customer, nobody), the real order screen, order list and bulk action form.
// usage: node wp/slip-real.js [--storage classic|hpos] [--json out.json]
// Needs the same things as `run.js --target wordpress-real` (php with pdo_sqlite + curl, curl and unzip commands).

const fs = require('node:fs');
const net = require('node:net');
const path = require('node:path');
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

/** One browser: cookie jar, no automatic redirects (the scenarios look at them). */
function browser(base) {
  const jar = new Map();
  const request = async (url, opts = {}) => {
    const headers = { ...(opts.headers || {}) };
    if (jar.size) headers.cookie = [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
    const res = await fetch(url.startsWith('http') ? url : base + url, { ...opts, headers, redirect: 'manual' });
    for (const c of res.headers.getSetCookie()) {
      const [pair] = c.split(';');
      const i = pair.indexOf('=');
      const value = pair.slice(i + 1);
      if (value === 'deleted' || value === '') jar.delete(pair.slice(0, i)); else jar.set(pair.slice(0, i), value);
    }
    const text = await res.text();
    return { status: res.status, location: res.headers.get('location') || '', type: res.headers.get('content-type') || '', text };
  };
  const login = async (user, pass) => {
    const r = await request('/wp-login.php', {
      method: 'POST',
      headers: { 'content-type': 'application/x-www-form-urlencoded', cookie: 'wordpress_test_cookie=WP%20Cookie%20check' },
      body: new URLSearchParams({ log: user, pwd: pass, 'wp-submit': 'Log In', testcookie: '1', redirect_to: `${base}/wp-admin/` }),
    });
    assert.equal(r.status, 302, `login ${user}: ${r.status}`);
    assert.ok([...jar.keys()].some((k) => k.startsWith('wordpress_logged_in_')), `login ${user}: no auth cookie`);
  };
  /** GET, following redirects like a browser. */
  const get = async (url, hops = 0) => {
    const r = await request(url);
    if ([301, 302, 303].includes(r.status) && hops < 5) return get(r.location, hops + 1);
    return r;
  };
  return { request, login, get };
}

const decode = (s) => s.replace(/&#038;|&amp;/g, '&');

async function runStorage(hpos) {
  const tag = hpos ? 'hpos' : 'classic-orders';
  console.log(`\n=== order storage: ${hpos ? 'HPOS' : 'classic posts'} ===`);
  const adminPass = `Adm-${Math.random().toString(36).slice(2)}A1!`;
  const port = await freePort();
  const wp = await provision({ pluginDir: path.resolve(PLUGIN), port, hpos, adminPassword: adminPass, log: (m) => console.log(`  .. ${m}`) });
  const base = wp.baseUrl;
  const call = async (method, route, body) => {
    const res = await fetch(`${base}/?rest_route=${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    const text = await res.text();
    if (!res.ok) throw new Error(`${method} ${route} -> ${res.status} ${text.slice(0, 400)}`);
    return JSON.parse(text);
  };
  const store = await call('GET', '/cod-e2e/v1/store');
  assert.equal(store.hpos, hpos, `order storage ${JSON.stringify(store)}`);
  // No token: the plugin sends no WhatsApp message, nothing leaves the machine.
  await call('POST', '/cod-e2e/v1/configure', { accessToken: '', phoneNumberId: '', appSecret: 's', verifyToken: 'v', graphBaseUrl: '' });

  const pw = 'Slip-Pass-9!x';
  await call('POST', '/cod-e2e/v1/clear-wizard-redirect'); // not about the Quick Confirm wizard (quick-real.js covers it)
  await call('POST', '/cod-e2e/v1/user', { login: 'e2e_manager', password: pw, role: 'shop_manager' });
  await call('POST', '/cod-e2e/v1/user', { login: 'e2e_customer', password: pw, role: 'customer' });
  await call('POST', '/cod-e2e/v1/user', { login: 'e2e_editor', password: pw, role: 'editor' });
  const manager = browser(base);
  await manager.login('e2e_manager', pw);
  const customer = browser(base);
  await customer.login('e2e_customer', pw);
  const editor = browser(base);
  await editor.login('e2e_editor', pw);
  const nobody = browser(base);
  const admin = browser(base);
  await admin.login('admin', adminPass);

  const make = async (o) => (await call('POST', '/cod-e2e/v1/order', o)).id;
  const cod = await make({ name: 'أميرة', lastName: 'بن علي', phone: '+216 20 123 456', address: '12 شارع الحبيب بورقيبة', city: 'تونس', total: 120.5, currency: 'TND', note: 'اتصل قبل الوصول', items: [['فستان صيفي', 2], ['حقيبة', 1]] });
  const paid = await make({ name: 'Karim', lastName: 'Trabelsi', phone: '0021698765432', address: '5 Av. de la Liberté', city: 'Sfax', total: 80, currency: 'TND', paymentMethod: 'bacs', items: [['Sac', 1]] });
  const evil = await make({ name: '<script>alert(1)</script>', lastName: '"><img src=x onerror=alert(2)>', phone: '+21620111222', address: '<svg onload=alert(3)>', city: '<b>x</b>', total: 10, currency: 'TND', note: '<script>alert(4)</script>', items: [['<img src=x onerror=alert(5)>', 1]] });
  const third = await make({ name: 'Sami', lastName: 'Gharbi', phone: '20 555 666', address: '1 rue X', city: 'Sousse', total: 33, currency: 'TND' });
  const ids = [cod, paid, evil, third].join(',');

  const editUrl = async (id) => decode((await call('GET', `/cod-e2e/v1/order/${id}`)).edit_url);
  const printUrl = async (id) => {
    const page = await manager.get(await editUrl(id));
    assert.equal(page.status, 200, `edit screen ${page.status}`);
    const m = decode(page.text).match(/href="([^"]*admin\.php\?codcw_print_slips=1[^"]*)"/);
    assert.ok(m, 'no "Print packing slip" link on the order screen');
    return { url: m[1], page: page.text };
  };
  const nonceOf = (url) => new URL(url).searchParams.get('_wpnonce');

  await check(`[${tag}] order screen has "Print packing slip" with a nonce link, in three languages`, async () => {
    const { url, page } = await printUrl(cod);
    assert.match(page, /Print packing slip/);
    assert.ok(nonceOf(url), 'nonce in the link');
    for (const l of ['lang=ar', 'lang=fr', 'lang=en']) assert.ok(decode(page).includes(l), l);
  });

  await check(`[${tag}] print one COD order: Arabic RTL page with the cash amount and the phone as dir=ltr`, async () => {
    const { url } = await printUrl(cod);
    const r = await manager.get(url);
    assert.equal(r.status, 200);
    assert.match(r.type, /text\/html/);
    assert.match(r.text, /<html lang="ar" dir="rtl">/);
    assert.ok(r.text.includes('المبلغ المطلوب تحصيله نقدًا'), 'Arabic cash label');
    assert.match(r.text, /<div class="cash-amount" dir="ltr">120\.50 TND<\/div>/);
    assert.ok(r.text.includes('<span class="phone" dir="ltr">+216 20 123 456</span>'), 'phone ltr');
    assert.ok(r.text.includes('<span dir="ltr">+21620123456</span>'), 'international phone');
    assert.ok(r.text.includes('أميرة بن علي') && r.text.includes('12 شارع الحبيب بورقيبة') && r.text.includes('تونس'));
    assert.ok(r.text.includes('فستان صيفي') && r.text.includes('<span class="qty-label">الكمية:</span> <strong class="qty-num" dir="ltr">2</strong>') && r.text.includes('اتصل قبل الوصول'));
    assert.equal((r.text.match(/<section class="slip">/g) || []).length, 1);
    assert.ok(!/[٠-٩]/.test(r.text), 'Western digits only');
  });

  await check(`[${tag}] the slip is a standalone page: no admin menu, no admin bar, no script, no outside address`, async () => {
    const { url } = await printUrl(cod);
    const r = await manager.get(url);
    for (const bad of ['adminmenu', 'wpadminbar', 'wp-admin/load-styles', '<script', '<link', 'wp-includes']) assert.ok(!r.text.includes(bad), `found ${bad}`);
    assert.ok(!/https?:\/\//.test(r.text.replace(/<html[^>]*>/, '')), 'no URL in the page');
    assert.match(r.text, /@media print/);
    assert.match(r.text, /page-break-after: always/);
    assert.equal(r.status, 200);
  });

  await check(`[${tag}] default language is Arabic; ?lang=fr and ?lang=en override it for one print`, async () => {
    const { url } = await printUrl(cod);
    const fr = await manager.get(`${url}&lang=fr`);
    assert.match(fr.text, /<html lang="fr" dir="ltr">/);
    assert.ok(fr.text.includes('MONTANT À ENCAISSER EN ESPÈCES'));
    const en = await manager.get(`${url}&lang=en`);
    assert.match(en.text, /<html lang="en" dir="ltr">/);
    assert.ok(en.text.includes('AMOUNT TO COLLECT IN CASH'));
    const bad = await manager.get(`${url}&lang=de`);
    assert.match(bad.text, /<html lang="ar" dir="rtl">/);
  });

  await check(`[${tag}] quantity is its own labelled box on the item line, in each language`, async () => {
    const { url } = await printUrl(cod);
    const cases = [['ar', 'الكمية:'], ['fr', 'Qté :'], ['en', 'Qty:']];
    for (const [lang, label] of cases) {
      const r = await manager.get(`${url}&lang=${lang}`);
      for (const [name, qty] of [['فستان صيفي', 2], ['حقيبة', 1]]) {
        const re = new RegExp(`<span class="item-name"><bdi>${name}</bdi></span>\\s*<span class="qty"><span class="qty-label">${label}</span> <strong class="qty-num" dir="ltr">${qty}</strong></span>`);
        assert.match(r.text, re, `${lang}: ${name}`);
      }
      assert.ok(!r.text.includes('×'), `${lang}: no "×" form`);
    }
  });

  await check(`[${tag}] non-COD order: "PAID — collect nothing", no amount to collect`, async () => {
    const { url } = await printUrl(paid);
    const r = await manager.get(`${url}&lang=en`);
    assert.ok(r.text.includes('PAID — collect nothing'));
    assert.ok(!r.text.includes('AMOUNT TO COLLECT IN CASH'));
    assert.ok(!r.text.includes('80.00'));
    assert.ok(r.text.includes('0021698765432') && r.text.includes('+21698765432'));
    const ar = await manager.get(`${url}`);
    assert.ok(ar.text.includes('مدفوع — لا تحصّل أي مبلغ'));
  });

  await check(`[${tag}] WhatsApp status comes from the plugin's own order meta`, async () => {
    const { url } = await printUrl(third);
    const none = await manager.get(`${url}&lang=en`);
    assert.ok(none.text.includes('Not requested'));
    await call('POST', '/cod-e2e/v1/meta', { id: third, key: '_codcw_state', value: 'slot_chosen' });
    await call('POST', '/cod-e2e/v1/meta', { id: third, key: '_codcw_slot', value: 'evening' });
    const slot = await manager.get(`${url}&lang=en`);
    assert.ok(slot.text.includes('Confirmed by the customer — Slot: evening (B)'), slot.text.match(/WhatsApp confirmation.{0,200}/s)?.[0]);
    assert.ok((await manager.get(`${url}&lang=ar`)).text.includes('الموعد: مساءً (ب)'));
    await call('POST', '/cod-e2e/v1/meta', { id: third, key: '_codcw_state', value: 'cancelled' });
    assert.ok((await manager.get(`${url}&lang=fr`)).text.includes('Refusée par le client'));
  });

  await check(`[${tag}] XSS payloads in name, address, city, note and items are escaped`, async () => {
    const { url } = await printUrl(cod);
    const u = new URL(url);
    u.searchParams.set('ids', String(evil));
    const r = await manager.get(u.toString());
    assert.equal(r.status, 200);
    assert.ok(!r.text.includes('<script'), 'no <script');
    assert.ok(!r.text.includes('<img'), 'no <img');
    assert.ok(!r.text.includes('<svg'), 'no <svg');
    assert.ok(!r.text.includes('<b>x'), 'no <b>');
    assert.ok(r.text.includes('&lt;script&gt;alert(1)&lt;/script&gt;'));
    assert.ok(r.text.includes('&lt;svg onload=alert(3)&gt;'));
  });

  await check(`[${tag}] bulk print from the order list: one slip per order, page break after each`, async () => {
    const listUrl = hpos ? '/wp-admin/admin.php?page=wc-orders' : '/wp-admin/edit.php?post_type=shop_order';
    const list = await manager.get(listUrl);
    assert.equal(list.status, 200, `order list ${list.status}`);
    assert.ok(list.text.includes('value="codcw_print_slips"'), 'bulk action is in the list');
    assert.ok(list.text.includes('Print packing slips'));
    const nonce = list.text.match(/name="_wpnonce"[^>]*value="([^"]+)"/)?.[1] || list.text.match(/id="_wpnonce"[^>]*value="([^"]+)"/)?.[1];
    assert.ok(nonce, 'bulk nonce');
    const body = new URLSearchParams({ action: 'codcw_print_slips', action2: '-1', _wpnonce: nonce, _wp_http_referer: listUrl });
    for (const id of [cod, paid, third]) body.append(hpos ? 'id[]' : 'post[]', String(id));
    if (!hpos) body.set('post_type', 'shop_order');
    const post = await manager.request(listUrl, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body });
    assert.equal(post.status, 302, `bulk answer ${post.status}: ${post.text.slice(0, 200)}`);
    assert.match(decode(post.location), /admin\.php\?codcw_print_slips=1&ids=/);
    const r = await manager.get(post.location);
    assert.equal(r.status, 200);
    assert.equal((r.text.match(/<section class="slip">/g) || []).length, 3, 'three slips');
    assert.ok(r.text.includes('120.50 TND') && r.text.includes('مدفوع'));
  });

  await check(`[${tag}] unknown, zero and non-numeric ids are skipped, the rest prints`, async () => {
    const { url } = await printUrl(cod);
    const u = new URL(url);
    u.searchParams.set('ids', `${cod},999999,abc,-4,0,${cod}`);
    const r = await manager.get(u.toString());
    assert.equal(r.status, 200);
    assert.equal((r.text.match(/<section class="slip">/g) || []).length, 1);
    u.searchParams.set('ids', '999999,abc');
    const none = await manager.get(u.toString());
    assert.equal(none.status, 404);
    assert.ok(!none.text.includes('<section class="slip">'));
  });

  await check(`[${tag}] a user without the capability (an editor can enter wp-admin but cannot edit shop orders) is denied`, async () => {
    const { url } = await printUrl(cod);
    const r = await editor.get(url);
    assert.equal(r.status, 403, `status ${r.status}`);
    assert.ok(!r.text.includes('<section class="slip">') && !r.text.includes('أميرة'));
  });

  await check(`[${tag}] a customer account never gets a slip (WooCommerce keeps customers out of wp-admin)`, async () => {
    const { url } = await printUrl(cod);
    const r = await customer.request(url);
    assert.ok(r.status === 302 || r.status === 403, `status ${r.status}`);
    assert.ok(!r.text.includes('<section class="slip">') && !r.text.includes('أميرة'));
    const followed = await customer.get(url);
    assert.ok(!followed.text.includes('<section class="slip">') && !followed.text.includes('أميرة'));
  });

  await check(`[${tag}] a logged-out visitor gets nothing`, async () => {
    const { url } = await printUrl(cod);
    const r = await nobody.get(url);
    assert.ok(!r.text.includes('<section class="slip">') && !r.text.includes('أميرة') && !r.text.includes('Karim'), `status ${r.status}`);
    assert.ok(r.text.includes('id="loginform"'), 'sent to the login page');
  });

  await check(`[${tag}] missing, forged and reused-for-another-action nonces are refused`, async () => {
    const { url } = await printUrl(cod);
    const u = new URL(url);
    u.searchParams.delete('_wpnonce');
    assert.equal((await manager.get(u.toString())).status, 403, 'missing nonce');
    u.searchParams.set('_wpnonce', 'abcdef1234');
    const forged = await manager.get(u.toString());
    assert.equal(forged.status, 403, 'forged nonce');
    assert.ok(!forged.text.includes('<section class="slip">'));
    // a nonce of another action is not accepted
    const other = await admin.get('/wp-admin/admin.php?page=codcw-settings');
    const wrong = other.text.match(/name="_wpnonce"[^>]*value="([^"]+)"/)?.[1];
    assert.ok(wrong, 'settings nonce');
    u.searchParams.set('_wpnonce', wrong);
    assert.equal((await manager.get(u.toString())).status, 403, 'nonce of another action');
  });

  await check(`[${tag}] a nonce link made for one user does not work for another user`, async () => {
    const { url } = await printUrl(cod);
    const r = await admin.get(url);
    assert.equal(r.status, 403, `status ${r.status}`);
  });

  await check(`[${tag}] settings page has the packing slip language select (default Arabic)`, async () => {
    const r = await admin.get('/wp-admin/admin.php?page=codcw-settings');
    assert.equal(r.status, 200);
    assert.ok(r.text.includes('name="codcw_settings[slip_language]"'));
    assert.match(r.text, /<option value="ar"\s+selected='selected'>Arabic<\/option>|<option value="ar"\s+selected="selected">Arabic<\/option>/);
  });

  await check(`[${tag}] no PHP notices or warnings from the plugin in debug.log`, async () => {
    const log = fs.existsSync(wp.debugLog) ? fs.readFileSync(wp.debugLog, 'utf8') : '';
    const mine = log.split('\n').filter((l) => /takeed-cod-order-confirmation|codcw|CodConfirm/i.test(l));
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
  console.log(`\n${RESULTS.length - failed.length}/${RESULTS.length} slip scenarios passed`);
  const out = args.includes('--json') ? args[args.indexOf('--json') + 1] : '';
  if (out) fs.writeFileSync(out, JSON.stringify({ total: RESULTS.length, failed: failed.length, results: RESULTS }, null, 2));
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
