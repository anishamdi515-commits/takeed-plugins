'use strict';
// Real WordPress + WooCommerce test of Takeed Payment Monitor, on classic (posts) order storage and on HPOS.
// Orders come from real HTTP checkouts (classic shortcode and block checkout through the Store API) and from code
// (a given age, status, gateway, transaction ID and paid date). The scan runs exactly as Action Scheduler runs it,
// the admin screen is driven with a real login, real nonces and real admin-post.php. Nothing leaves the machine:
// the plugin makes no external request, and wp_mail is captured (e2e/takpm-e2e-bridge.php).
// usage: node wp-payment-monitor/e2e/run.js [--storage classic|hpos] [--json out.json]
// Needs PHP with pdo_sqlite + curl + zip, curl and unzip commands, and network access to wordpress.org.

const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { provision } = require('../../e2e/wp/provision');
const { freePort, session, classicCheckout, blockCheckout } = require('./lib');

const PLUGIN = process.env.TAKPM_PLUGIN_DIR || path.join(__dirname, '..', 'takeed-payment-monitor');

const RESULTS = [];
function check(name, fn) {
  return Promise.resolve().then(fn).then(
    () => { RESULTS.push({ name, ok: true }); console.log(`  ok   ${name}`); },
    (e) => { RESULTS.push({ name, ok: false, error: e.message }); console.log(`  FAIL ${name}\n       ${e.message.split('\n').join('\n       ')}`); },
  );
}

async function runStorage(hpos) {
  const label = hpos ? 'HPOS' : 'classic posts';
  const tag = hpos ? 'hpos' : 'classic-orders';
  console.log(`\n=== order storage: ${label} ===`);
  const wp = await provision({ pluginDir: path.resolve(PLUGIN), port: await freePort(), hpos, adminPassword: process.env.E2E_ADMIN_PASSWORD, bridgeFile: path.join(__dirname, 'takpm-e2e-bridge.php'), bridgeName: 'takpm-e2e-bridge.php', log: (m) => console.log(`  .. ${m}`) });
  const call = async (method, route, body) => {
    const res = await fetch(`${wp.baseUrl}/?rest_route=/takpm-e2e/v1${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    const text = await res.text();
    if (!res.ok) {
      const log = fs.existsSync(wp.debugLog) ? fs.readFileSync(wp.debugLog, 'utf8').split('\n').slice(-8).join('\n') : '';
      throw new Error(`${method} ${route} -> ${res.status} ${text.slice(0, 300)}\n${log}`);
    }
    return JSON.parse(text);
  };

  // Orders with an age, in small requests so a slow runner never hits a PHP limit.
  const make = async (spec) => {
    const out = [];
    for (let left = spec.count || 1; left > 0; left -= 20) out.push(...(await call('POST', '/create-orders', { ...spec, count: Math.min(20, left) })).ids);
    return out;
  };
  const scan = (max) => call('POST', '/scan', max ? { max } : {});
  const findings = async (q = '') => (await call('GET', `/findings&state=all${q}`));
  /** The finding of one order and check (any state), or undefined. */
  const find = async (orderId, checkId) => (await findings()).rows.find((r) => r.order_id === orderId && (!checkId || r.check_id === checkId));
  const open = async (q = '') => (await call('GET', `/findings&state=open${q}`));

  // Admin session: real login, real nonces, real admin-post.php.
  const login = async (s, user, pwd) => {
    const r = await s.request('/wp-login.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded', cookie: 'wordpress_test_cookie=WP%20Cookie%20check' }, body: new URLSearchParams({ log: user, pwd, 'wp-submit': 'Log In', redirect_to: '/wp-admin/', testcookie: '1' }) });
    assert.ok([302, 303].includes(r.status), `login ${user}: ${r.status}`);
  };
  const admin = session(wp.baseUrl);
  const inbox = async (query = '', s = admin) => (await s.request(`/wp-admin/admin.php?page=takpm-monitor&tab=inbox${query}`)).text();
  const settingsPage = async () => (await admin.request('/wp-admin/admin.php?page=takpm-monitor&tab=settings')).text();
  const rowIds = (html) => [...html.matchAll(/data-finding="(\d+)"/g)].map((m) => Number(m[1]));
  /** The one-button form (real nonce) of an action on a finding. */
  const actionForm = (html, kind, id) => {
    for (const m of html.matchAll(/<form method="post" class="takpm-inline"[\s\S]*?<\/form>/g)) {
      const f = m[0];
      if (new RegExp(`name="action" value="takpm_${kind}"`).test(f) && new RegExp(`name="id" value="${id}"`).test(f)) {
        return { nonce: (f.match(/name="_wpnonce" value="([^"]+)"/) || [])[1], referer: (f.match(/name="_wp_http_referer" value="([^"]*)"/) || [])[1] || '' };
      }
    }
    return null;
  };
  const decode = (s) => s.replace(/&amp;/g, '&').replace(/&#038;/g, '&');
  const act = async (kind, id, query = '&status=all') => {
    const form = actionForm(await inbox(query), kind, id);
    assert.ok(form && form.nonce, `form ${kind} for finding ${id} not on the page`);
    const res = await admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: `takpm_${kind}`, id: String(id), _wpnonce: form.nonce, _wp_http_referer: decode(form.referer) }) });
    assert.equal(res.status, 302, `admin-post ${kind}: ${res.status}`);
    return res.headers.get('location') || '';
  };
  const submitSettings = async (fields) => {
    const html = await settingsPage();
    const nonce = (html.match(/name="_wpnonce" value="([^"]+)"[^>]*\/><input type="hidden" name="_wp_http_referer"[^>]*\/><input type="hidden" name="action" value="takpm_save_settings"/) || html.match(/name="_wpnonce" value="([^"]+)"/) || [])[1];
    assert.ok(nonce, 'settings nonce');
    const body = new URLSearchParams({ action: 'takpm_save_settings', _wpnonce: nonce });
    for (const [k, v] of Object.entries(fields)) for (const x of [].concat(v)) body.append(Array.isArray(v) ? `${k}[]` : k, x);
    const res = await admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body });
    assert.equal(res.status, 302, `save settings: ${res.status}`);
    return res.headers.get('location') || '';
  };
  const ALL_CHECKS = ['paid_not_processed', 'cancelled_charged', 'duplicate_txn', 'stale_pending', 'webhook_silence'];
  const defaults = { takpm_delay_minutes: 30, takpm_warn_minutes: 15, takpm_silence_hours: 6, takpm_lookback_days: 30, takpm_checks: ALL_CHECKS };

  try {
    const store = await call('GET', '/store');
    await check(`[${tag}] WordPress + WooCommerce with ${label}, Action Scheduler, plugin active`, async () => {
      assert.equal(store.hpos, hpos, JSON.stringify(store));
      assert.ok(store.as && store.active, JSON.stringify(store));
    });
    console.log(`  .. WordPress ${store.wp}, WooCommerce ${store.wc}`);
    const setup = await call('POST', '/setup');
    const env = { base: wp.baseUrl, product: setup.product, pages: { classic: setup.classic_page, block: setup.block_page } };
    await login(admin, 'admin', process.env.E2E_ADMIN_PASSWORD || '');
    let seq = 0;
    const phone = () => `2${String(1000000 + (seq++) * 13 + (hpos ? 7 : 0)).slice(-7)}`;

    // ---------------------------------------------------------------- 1. healthy checkouts raise nothing
    const placed = [];
    for (const [cname, checkout, which] of [['classic checkout', classicCheckout, 'classic'], ['block checkout', blockCheckout, 'block']]) {
      await call('POST', '/page', { which });
      await check(`[${tag}] ${cname}: COD and bank transfer orders are placed and are NOT reported`, async () => {
        const cod = await checkout(env, { phone: phone(), email: `c${seq}@example.com` });
        const bacs = await checkout(env, { phone: phone(), email: `b${seq}@example.com`, method: 'bacs' });
        assert.ok(cod.placed && bacs.placed, JSON.stringify([cod, bacs]));
        placed.push(cod.orderId, bacs.orderId);
        const res = await scan();
        assert.equal(res.state.status, 'idle', JSON.stringify(res.state));
        for (const id of [cod.orderId, bacs.orderId]) assert.equal(await find(id), undefined, `order ${id} has a finding`);
      });
    }

    // ---------------------------------------------------------------- 2. recurring scan is scheduled
    await check(`[${tag}] the recurring scan is scheduled every 15 minutes (Action Scheduler, group takpm)`, async () => {
      const s = await call('GET', '/scheduled');
      assert.equal(s.pending, 1, JSON.stringify(s));
      assert.equal(s.scan_interval, 900, JSON.stringify(s));
      assert.equal(s.takpm_digest, false, 'the digest is off by default');
    });

    // ---------------------------------------------------------------- 3. the five checks
    const A = (await make({ count: 1, status: 'on-hold', txn: 'ch_paid_onhold', total: '300', created_min: 180, modified_min: 120 }))[0];
    const B = (await make({ count: 1, status: 'pending', txn: 'ch_paid_pending', total: '120', created_min: 150, modified_min: 90 }))[0];
    const Cn = (await make({ count: 1, status: 'on-hold', paid: true, total: '45.5', created_min: 500, modified_min: 70 }))[0]; // paid date (8 hours ago), no txn
    const D = (await make({ count: 1, status: 'on-hold', txn: 'ch_recent', total: '80', created_min: 20, modified_min: 10 }))[0]; // too recent
    const E = (await make({ count: 1, status: 'processing', txn: 'ch_ok', total: '90', paid: true, created_min: 700, modified_min: 250 }))[0]; // healthy, paid long ago
    const F = (await make({ count: 1, status: 'pending', total: '60', gateway: 'cod', title: 'Cash on delivery', created_min: 300, modified_min: 300, via: 'admin' }))[0]; // no payment proof
    const G = (await make({ count: 1, status: 'cancelled', txn: 'ch_cancelled', total: '500', created_min: 400, modified_min: 200 }))[0];
    const H = (await make({ count: 1, status: 'failed', txn: 'ch_failed_new', total: '55', created_min: 5, modified_min: 2 }))[0]; // inside the 5 minute grace
    const I = (await make({ count: 1, status: 'cancelled', txn: 'ch_cancelled_refunded', total: '70', created_min: 400, modified_min: 200 }))[0];
    const [J1, J2] = await make({ count: 2, status: 'processing', txn: 'ch_same', total: '40', paid: true, created_min: 600, modified_min: 150 }); // paid long ago, same transaction ID twice
    const K = (await make({ count: 1, status: 'pending', total: '33', created_min: 80, modified_min: 50 }))[0]; // 50 min old, hold 60, warn 15
    const L = (await make({ count: 1, status: 'pending', total: '34', created_min: 30, modified_min: 10 }))[0]; // plenty of time left
    const M = (await make({ count: 1, status: 'pending', total: '35', created_min: 80, modified_min: 50, via: 'admin' }))[0]; // WooCommerce never cancels it
    const N = (await make({ count: 1, status: 'pending', total: '36', created_min: 80, modified_min: 50, via: 'store-api' }))[0]; // block checkout order
    const refund = await call('POST', '/refund', { id: I, amount: '70' });
    assert.ok(Number.isInteger(refund.refund), JSON.stringify(refund));

    await check(`[${tag}] the order dates were set as the scenarios need (test data sanity)`, async () => {
      const probe = await make({ count: 1, status: 'on-hold', total: '1', created_min: 300, modified_min: 120 });
      assert.ok(probe.length === 1);
      const r = await call('POST', '/create-orders', { count: 1, status: 'on-hold', total: '1', created_min: 300, modified_min: 120 });
      assert.ok(Math.abs(r.modified_age_min - 120) <= 2, `date modified is ${r.modified_age_min} min ago, not 120`);
      await call('POST', '/trash', { id: probe[0] });
      await call('POST', '/trash', { id: r.ids[0] });
    });

    // The proof that the plugin writes nothing: every order, note, refund and the stock, before and after.
    const before = await call('GET', '/snapshot');
    const first = await scan();

    await check(`[${tag}] check 1 paid but not processed: on hold + transaction ID, pending + transaction ID, on hold + paid date (no ID)`, async () => {
      for (const [id, amount] of [[A, 300], [B, 120], [Cn, 45.5]]) {
        const f = await find(id, 'paid_not_processed');
        assert.ok(f, `order ${id} has no paid_not_processed finding`);
        assert.equal(f.state, 'open');
        assert.equal(Number(f.amount), amount, `money at risk of ${id}`);
        assert.equal(f.currency, 'TND');
        assert.equal(f.gateway, 'e2egate');
      }
    });
    await check(`[${tag}] check 1 does NOT report: a recent order (30 min wait), a healthy processing order, an order with no payment proof`, async () => {
      for (const id of [D, E, F]) assert.equal(await find(id, 'paid_not_processed'), undefined, `order ${id}`);
    });
    await check(`[${tag}] check 2 cancelled but charged: cancelled + transaction ID + no refund`, async () => {
      const f = await find(G, 'cancelled_charged');
      assert.ok(f && f.state === 'open', JSON.stringify(f));
      assert.equal(Number(f.amount), 500);
      assert.equal(await find(G, 'paid_not_processed'), undefined, 'one order, one finding: check 1 leaves it to check 2');
    });
    await check(`[${tag}] check 2 does NOT report: a failed order inside the 5 minute grace, a cancelled order that was refunded`, async () => {
      assert.equal(await find(H), undefined, 'grace');
      assert.equal(await find(I), undefined, 'refunded');
    });
    await check(`[${tag}] check 3 duplicate transaction ID: both orders are reported and name each other`, async () => {
      for (const [id, other] of [[J1, J2], [J2, J1]]) {
        const f = await find(id, 'duplicate_txn');
        assert.ok(f && f.state === 'open', `order ${id}`);
        assert.deepEqual(f.context.orders, [other]);
        assert.equal(f.context.txn, 'ch_same');
      }
      assert.equal(await find(E, 'duplicate_txn'), undefined, 'a unique transaction ID is fine');
    });
    await check(`[${tag}] check 4 stale pending: 50 of 60 minutes used -> reported (classic checkout and block checkout orders), not an admin order, not a fresh one`, async () => {
      assert.ok(await find(K, 'stale_pending'), 'created via checkout');
      assert.ok(await find(N, 'stale_pending'), 'created via store-api (block checkout)');
      assert.equal(await find(L, 'stale_pending'), undefined, 'fresh');
      assert.equal(await find(M, 'stale_pending'), undefined, 'created via admin: WooCommerce does not cancel it');
      assert.equal((await find(K, 'stale_pending')).context.hold, 60);
    });

    // ---------------------------------------------------------------- 4. read-only proof
    await check(`[${tag}] READ-ONLY: after the scan every order, status, note, refund, meta and the stock are exactly as before`, async () => {
      assert.deepEqual(await call('GET', '/snapshot'), before);
    });

    // ---------------------------------------------------------------- 5. idempotency and auto-resolve
    await check(`[${tag}] a second scan changes nothing: same findings, same ids, nothing new`, async () => {
      const a = await findings();
      const res = await scan();
      const b = await findings();
      assert.deepEqual(b.rows.map((r) => [r.id, r.finding_key, r.state, Number(r.amount)]), a.rows.map((r) => [r.id, r.finding_key, r.state, Number(r.amount)]));
      assert.equal(res.state.last.created, 0, JSON.stringify(res.state.last));
      assert.deepEqual(b.rows.map((r) => r.first_seen), a.rows.map((r) => r.first_seen), 'first seen is kept');
    });
    await check(`[${tag}] a partial refund lowers the money at risk (check 1: 300 - 100 = 200)`, async () => {
      const r = await call('POST', '/refund', { id: A, amount: '100' });
      assert.ok(Number.isInteger(r.refund), JSON.stringify(r));
      await scan();
      let f = await find(A, 'paid_not_processed');
      assert.equal(f.state, 'resolved', 'a refund just touched the order: the wait of 30 minutes starts again');
      await call('POST', '/edit', { id: A, modified_min: 90 });
      await scan();
      f = await find(A, 'paid_not_processed');
      assert.equal(f.state, 'open');
      assert.equal(Number(f.amount), 200);
    });
    await check(`[${tag}] the finding closes by itself (resolved_by auto) when the order is fixed, and when the money is refunded`, async () => {
      await call('POST', '/status', { id: B, status: 'processing' });
      const r = await call('POST', '/refund', { id: A, amount: '200' });
      assert.ok(Number.isInteger(r.refund), JSON.stringify(r));
      await call('POST', '/edit', { id: A, modified_min: 90 });
      await scan();
      for (const id of [B, A]) {
        const f = await find(id, 'paid_not_processed');
        assert.equal(f.state, 'resolved', `order ${id}`);
        assert.equal(f.resolved_by, 'auto');
        assert.equal(Number(f.active), 0);
      }
    });
    await check(`[${tag}] a payment that comes back after an auto-resolve opens the finding again`, async () => {
      await call('POST', '/status', { id: B, status: 'on-hold' });
      await call('POST', '/edit', { id: B, modified_min: 90 });
      await scan();
      const f = await find(B, 'paid_not_processed');
      assert.equal(f.state, 'open');
      assert.equal(Number(f.active), 1);
    });

    // ---------------------------------------------------------------- 6. the screen
    await check(`[${tag}] the inbox lists the open findings sorted by money at risk, biggest first`, async () => {
      const html = await inbox();
      assert.match(html, /nav-tab-active/);
      assert.doesNotMatch(html, /Fatal error|Warning:|Notice:|Deprecated:/);
      const ids = rowIds(html);
      const open_ = (await open()).rows;
      assert.deepEqual(ids, open_.map((r) => r.id), 'the page and the database agree');
      const amounts = open_.map((r) => Number(r.amount));
      assert.deepEqual(amounts, [...amounts].sort((a, b) => b - a), JSON.stringify(amounts));
      assert.equal(Number(open_[0].amount), 500, 'the cancelled order with a 500 charge is on top');
      assert.match(html, /Money at risk/);
      assert.match(html, /class="takpm-open-count">\d+</);
    });
    await check(`[${tag}] filters: by gateway, by check, by status`, async () => {
      const g = rowIds(await inbox('&gateway=e2egate'));
      assert.ok(g.length > 0);
      assert.deepEqual(rowIds(await inbox('&gateway=cod')), [], 'no finding on cod');
      const c = rowIds(await inbox('&check=duplicate_txn'));
      assert.equal(c.length, 2);
      const states = (await findings()).rows;
      const resolved = states.filter((r) => r.state === 'resolved').map((r) => r.id);
      assert.deepEqual(rowIds(await inbox('&status=resolved')).sort(), resolved.sort());
      assert.equal(rowIds(await inbox('&status=all')).length, states.length);
    });
    await check(`[${tag}] Dismiss: the finding leaves the open list, and the next scan does not bring it back`, async () => {
      const f = await find(Cn, 'paid_not_processed');
      const loc = await act('dismiss', f.id);
      assert.match(loc, /takpm_msg=dismissed/);
      assert.equal((await find(Cn, 'paid_not_processed')).state, 'dismissed');
      await scan();
      assert.equal((await find(Cn, 'paid_not_processed')).state, 'dismissed');
      assert.ok(!rowIds(await inbox()).includes(f.id));
      assert.ok(rowIds(await inbox('&status=dismissed')).includes(f.id));
    });
    await check(`[${tag}] Snooze 7 days: hidden, still snoozed after a scan, open again once the 7 days are over`, async () => {
      const f = await find(K, 'stale_pending');
      assert.match(await act('snooze', f.id), /takpm_msg=snoozed/);
      let now = await find(K, 'stale_pending');
      assert.equal(now.state, 'snoozed');
      const days = (new Date(now.snooze_until.replace(' ', 'T') + 'Z').getTime() - Date.now()) / 86400000;
      assert.ok(days > 6.9 && days < 7.1, `snoozed for ${days} days`);
      await scan();
      assert.equal((await find(K, 'stale_pending')).state, 'snoozed');
      await call('POST', '/expire-snooze');
      await scan();
      now = await find(K, 'stale_pending');
      assert.equal(now.state, 'open', 'the snooze is over');
    });
    await check(`[${tag}] Mark resolved: closed by the user; a scan keeps it closed while nothing changed`, async () => {
      const f = await find(N, 'stale_pending');
      assert.match(await act('resolve', f.id), /takpm_msg=resolved/);
      let now = await find(N, 'stale_pending');
      assert.equal(now.state, 'resolved');
      assert.equal(now.resolved_by, 'user');
      await scan();
      now = await find(N, 'stale_pending');
      assert.equal(now.state, 'resolved', 'the user closed it, the problem is the same');
    });
    await check(`[${tag}] Reopen brings a dismissed finding back to the open list`, async () => {
      const f = await find(Cn, 'paid_not_processed');
      assert.match(await act('reopen', f.id), /takpm_msg=reopened/);
      assert.equal((await find(Cn, 'paid_not_processed')).state, 'open');
    });
    await check(`[${tag}] READ-ONLY: Dismiss / Snooze / Resolve / Reopen / Scan change no order, note, refund or stock`, async () => {
      const snap = await call('GET', '/snapshot');
      const f = await find(Cn, 'paid_not_processed');
      await act('dismiss', f.id);
      await act('reopen', f.id);
      await act('snooze', f.id);
      await act('reopen', f.id);
      await scan();
      assert.deepEqual(await call('GET', '/snapshot'), snap, 'a user action or a scan changes no order');
    });

    // ---------------------------------------------------------------- 7. security
    await check(`[${tag}] a forged form (bad nonce) is refused and changes nothing`, async () => {
      const f = await find(G, 'cancelled_charged');
      const res = await admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'takpm_dismiss', id: String(f.id), _wpnonce: 'forged' }) });
      assert.ok([403, 200].includes(res.status) && !/takpm_msg/.test(res.headers.get('location') || ''), `status ${res.status}`);
      assert.equal((await find(G, 'cancelled_charged')).state, 'open');
      const none = await admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'takpm_scan_now' }) });
      assert.ok([403, 200].includes(none.status), `no nonce at all: ${none.status}`);
    });
    await check(`[${tag}] a nonce for one action does not work for another action`, async () => {
      const f = await find(G, 'cancelled_charged');
      const form = actionForm(await inbox(), 'snooze', f.id);
      const res = await admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'takpm_dismiss', id: String(f.id), _wpnonce: form.nonce }) });
      assert.ok([403, 200].includes(res.status) && !/takpm_msg/.test(res.headers.get('location') || ''), `status ${res.status}`);
      assert.equal((await find(G, 'cancelled_charged')).state, 'open');
    });
    await check(`[${tag}] a customer (no manage_woocommerce) cannot open the screen or use a handler; a shop manager can`, async () => {
      await call('POST', '/user', { login: 'buyer', password: 'Buy-er-9xZ!qq', role: 'customer' });
      await call('POST', '/user', { login: 'shopman', password: 'Shop-man-9xZ!qq', role: 'shop_manager' });
      const buyer = session(wp.baseUrl);
      await login(buyer, 'buyer', 'Buy-er-9xZ!qq');
      const page = await buyer.request('/wp-admin/admin.php?page=takpm-monitor');
      assert.ok(page.status >= 300 && !/takpm-open-count/.test(await page.text()), `customer got ${page.status}`);
      const f = await find(G, 'cancelled_charged');
      const res = await buyer.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'takpm_dismiss', id: String(f.id), _wpnonce: 'x' }) });
      assert.ok(res.status !== 302 || !/takpm_msg/.test(res.headers.get('location') || ''), 'handler refused');
      assert.equal((await find(G, 'cancelled_charged')).state, 'open');
      const mgr = session(wp.baseUrl);
      await login(mgr, 'shopman', 'Shop-man-9xZ!qq');
      const ok = await inbox('', mgr);
      assert.match(ok, /takpm-open-count/);
    });
    await check(`[${tag}] output is escaped (gateway title and transaction ID with markup or quotes are shown as text)`, async () => {
      const [x] = await make({ count: 1, status: 'on-hold', txn: '<img src=x onerror=alert(1)>', total: '77', title: 'Card & "Pay" <b>Now</b>', created_min: 200, modified_min: 150 });
      await scan();
      const f = await find(x, 'paid_not_processed');
      assert.ok(f, 'the order is reported');
      const html = await inbox();
      assert.doesNotMatch(html, /<img src=x/);
      assert.doesNotMatch(html, /onerror=alert\(1\)>/);
      assert.match(html, /Card &amp; &quot;Pay&quot; Now/);
      await call('POST', '/status', { id: x, status: 'processing' });
      await scan();
    });

    // ---------------------------------------------------------------- 8. settings
    await check(`[${tag}] settings: values are clamped, an unticked check stops and its findings close by themselves`, async () => {
      const loc = await submitSettings({ takpm_delay_minutes: 0, takpm_warn_minutes: 9999, takpm_silence_hours: 6, takpm_lookback_days: 30, takpm_checks: ALL_CHECKS.filter((c) => c !== 'duplicate_txn') });
      assert.match(loc, /takpm_msg=saved/);
      const s = await call('POST', '/settings', {});
      assert.equal(s.delay_minutes, 5);
      assert.equal(s.warn_minutes, 240);
      assert.deepEqual(s.disabled_checks, ['duplicate_txn']);
      await scan();
      assert.equal((await find(J1, 'duplicate_txn')).state, 'resolved');
      await submitSettings(defaults);
      await scan();
      assert.equal((await find(J1, 'duplicate_txn')).state, 'open', 'ticked again: reported again');
    });

    // ---------------------------------------------------------------- 9. email digest
    await check(`[${tag}] daily email: off by default; an email address is needed; the digest lists the open findings and nothing else`, async () => {
      await call('POST', '/mail-reset');
      assert.deepEqual(await call('POST', '/digest'), [], 'nothing sent while it is off');
      await submitSettings({ ...defaults, takpm_digest_enabled: '1', takpm_digest_email: 'not-an-email' });
      let s = await call('POST', '/settings', {});
      assert.equal(s.digest_enabled, 0, 'no valid address: the digest stays off');
      await submitSettings({ ...defaults, takpm_digest_enabled: '1', takpm_digest_email: 'owner@example.com' });
      s = await call('POST', '/settings', {});
      assert.equal(s.digest_enabled, 1);
      const mails = await call('POST', '/digest');
      assert.equal(mails.length, 1, JSON.stringify(mails));
      assert.equal(mails[0].to, 'owner@example.com');
      assert.match(mails[0].subject, /\d+/);
      assert.match(mails[0].message, new RegExp(`#${G}\\b`), 'lists the cancelled order');
      assert.doesNotMatch(mails[0].message, /Client|2000000|\+216|@example/i, 'no customer data in the email');
    });
    // ---------------------------------------------------------------- 9b. instant alert (1.3.0)
    await check(`[${tag}] instant alert: off by default; needs a valid address; one email for a finding at or above the amount, none below; at most 5 an hour; no customer data`, async () => {
      await submitSettings({ ...defaults });
      let s = await call('POST', '/settings', {});
      assert.equal(s.alert_enabled, 0, 'the alert is off by default');
      await call('POST', '/mail-reset');
      await make({ count: 1, status: 'on-hold', created_min: 120, txn: 'ch_ALERTOFF{i}', total: '1000' });
      await scan();
      const mine = async () => (await call('GET', '/mail')).filter((m) => /Payment Monitor/.test(m.subject));
      const offMail = await mine();
      assert.deepEqual(offMail.map((m) => m.subject), [], 'nothing sent while the alert is off');

      await submitSettings({ ...defaults, takpm_alert_enabled: '1', takpm_alert_email: 'not-an-email', takpm_alert_amount: '500' });
      s = await call('POST', '/settings', {});
      assert.equal(s.alert_enabled, 0, 'no valid address: the alert stays off');

      await submitSettings({ ...defaults, takpm_alert_enabled: '1', takpm_alert_email: 'owner@example.com', takpm_alert_amount: '500' });
      s = await call('POST', '/settings', {});
      assert.deepEqual([s.alert_enabled, s.alert_email, s.alert_amount], [1, 'owner@example.com', 500]);
      await call('POST', '/mail-reset');
      const [big] = await make({ count: 1, status: 'on-hold', created_min: 120, txn: 'ch_ALERTBIG{i}', total: '1000' });
      const [small] = await make({ count: 1, status: 'on-hold', created_min: 120, txn: 'ch_ALERTSML{i}', total: '100' });
      await scan();
      let mails = await mine();
      assert.equal(mails.length, 1, JSON.stringify(mails.map((m) => m.subject)));
      assert.equal(mails[0].to, 'owner@example.com');
      assert.match(mails[0].subject, new RegExp(`#${big}\\b`));
      assert.match(mails[0].subject, /1,?000\.00/);
      assert.doesNotMatch(mails.map((m) => m.subject + m.message).join(' '), new RegExp(`#${small}\\b`), 'the small finding sends nothing');
      assert.match(mails[0].message, /Nothing was changed/);
      assert.doesNotMatch(mails[0].message, /Client|2000000|\+216|@example/i, 'no customer data in the email');

      await scan();
      assert.equal((await mine()).length, 1, 'a second scan finds nothing new and sends nothing');

      await make({ count: 8, status: 'on-hold', created_min: 120, txn: 'ch_ALERTMANY{i}', total: '900' });
      await scan();
      mails = await mine();
      assert.equal(mails.length, 5, `at most 5 emails an hour, got ${mails.length}`);
    });
    await check(`[${tag}] the digest is scheduled for 08:00 in the site time zone (Africa/Tunis and Asia/Tokyo) and only while it is on`, async () => {
      for (const [tz, offset] of [['Africa/Tunis', 3600], ['Asia/Tokyo', 32400]]) {
        await call('POST', '/timezone', { tz });
        await submitSettings({ ...defaults, takpm_digest_enabled: '', takpm_digest_email: 'owner@example.com' });
        assert.equal((await call('GET', '/scheduled')).takpm_digest, false, 'off: nothing scheduled');
        await submitSettings({ ...defaults, takpm_digest_enabled: '1', takpm_digest_email: 'owner@example.com' });
        const s = await call('GET', '/scheduled');
        assert.ok(s.takpm_digest > s.now && s.takpm_digest - s.now <= 86400 + 60, JSON.stringify(s));
        assert.equal((s.takpm_digest + offset) % 86400, 8 * 3600, `${tz}: ${new Date(s.takpm_digest * 1000).toISOString()}`);
      }
      await submitSettings({ ...defaults, takpm_digest_enabled: '', takpm_digest_email: '' });
    });
    await check(`[${tag}] time zones do not change what is reported (same findings under Asia/Tokyo and America/Los_Angeles)`, async () => {
      const ref = (await open()).rows.map((r) => r.finding_key).sort();
      for (const tz of ['Asia/Tokyo', 'America/Los_Angeles', 'UTC']) {
        await call('POST', '/timezone', { tz });
        await scan();
        assert.deepEqual((await open()).rows.map((r) => r.finding_key).sort(), ref, tz);
      }
      await call('POST', '/timezone', { tz: 'Africa/Tunis' });
    });

    // ---------------------------------------------------------------- 10. Scan now + Action Scheduler
    await check(`[${tag}] "Scan now" queues a scan that Action Scheduler's own runner executes`, async () => {
      const html = await inbox();
      const nonce = (html.match(/name="_wpnonce" value="([^"]+)"[^>]*\/><input type="hidden" name="_wp_http_referer"[^>]*\/><input type="hidden" name="action" value="takpm_scan_now"/) || [])[1];
      assert.ok(nonce, 'scan now form');
      const res = await admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'takpm_scan_now', _wpnonce: nonce }) });
      assert.match(res.headers.get('location') || '', /takpm_msg=scan_queued/);
      const before_ = (await call('GET', '/scan-state')).last;
      const out = await call('POST', '/run-scheduler');
      assert.ok(out.ran >= 1, JSON.stringify(out));
      const after = (await call('GET', '/scan-state')).last;
      assert.ok(after.finished >= (before_.finished || 0) && after.scanned > 0, JSON.stringify(after));
    });

    // ---------------------------------------------------------------- 11. check 5 and a big store
    await check(`[${tag}] big store: more than 200 orders -> 200 per batch, the scan resumes where it stopped and finishes`, async () => {
      // 60 paid orders of 3 days ago give the card gateway a usual rhythm; 150 healthy orders fill the batches.
      await make({ count: 60, status: 'completed', txn: 'base_{i}', paid: true, total: '20', created_min: 4320, modified_min: 4300 });
      await make({ count: 150, status: 'completed', txn: 'bulk_{i}', paid: true, total: '20', created_min: 1500, modified_min: 1490 });
      const total = (await call('GET', '/snapshot'));
      const n = Object.keys(total.orders).length;
      assert.ok(n > 200, `orders: ${n}`);
      const part = await scan(1);
      assert.equal(part.state.status, 'running', 'stopped after one batch');
      assert.equal(part.state.scanned, 200, 'a batch looks at 200 orders at most');
      const snapPart = part.state.offset;
      assert.equal(snapPart, 200);
      const rest = await call('POST', '/scan-batch');
      assert.ok(rest.looked <= 200, `second batch looked at ${rest.looked}`);
      let st = rest.state;
      for (let i = 0; st.status === 'running' && i < 20; i++) st = (await call('POST', '/scan-batch')).state;
      assert.equal(st.status, 'idle');
      assert.ok(st.last.scanned >= 200, `scanned ${st.last.scanned} of ${n}`);
      assert.ok(st.last.scanned <= n, `scanned ${st.last.scanned} of ${n}`);
    });
    await check(`[${tag}] check 5 gateway silence: orders keep arriving on a card gateway that usually has payments, none is paid`, async () => {
      assert.equal((await findings()).rows.filter((r) => r.check_id === 'webhook_silence').length, 0, 'no silence yet');
      // Orders that the scenarios above moved to "processing" were paid just now: move their payment to 7 hours ago.
      for (const id of [B, ...(await findings()).rows.filter((r) => r.check_id === 'paid_not_processed' && r.gateway_title.startsWith('Card &')).map((r) => r.order_id)]) await call('POST', '/edit', { id, paid_min: 420, modified_min: 150 });
      assert.equal((await call('GET', '/gateway-stats&gateway=e2egate')).stats.paid, 0, 'no payment completed on the gateway in the window');
      await make({ count: 4, status: 'pending', total: '25', created_min: 90, modified_min: 90, via: 'admin' }); // 4 orders in the window, none paid
      // The baseline orders were paid 3 days ago, the bulk orders 25 hours ago: nothing was paid in the last 6 hours.
      await scan();
      const sil = (await findings()).rows.filter((r) => r.check_id === 'webhook_silence');
      assert.equal(sil.length, 1, JSON.stringify(sil.map((r) => [r.gateway, r.state])));
      assert.equal(sil[0].gateway, 'e2egate');
      assert.equal(sil[0].order_id, 0);
      assert.equal(sil[0].state, 'open');
      assert.ok(Number(sil[0].amount) >= 100, `unpaid money on the gateway in the window: ${sil[0].amount}`);
      assert.ok(!(await findings()).rows.some((r) => r.check_id === 'webhook_silence' && ['cod', 'bacs'].includes(r.gateway)), 'Cash on delivery and bank transfer are never "silent"');
    });
    await check(`[${tag}] check 5 closes by itself once a payment completes on that gateway`, async () => {
      await make({ count: 1, status: 'processing', txn: 'ch_fresh_pay', paid: true, total: '20', created_min: 30, modified_min: 25 });
      await scan();
      const sil = (await findings()).rows.filter((r) => r.check_id === 'webhook_silence');
      assert.equal(sil[0].state, 'resolved');
      assert.equal(sil[0].resolved_by, 'auto');
    });

    // ---------------------------------------------------------------- 12. screens, RTL, no PHP problems
    await check(`[${tag}] both tabs render in LTR and RTL, filters keep working, no PHP problem on the page`, async () => {
      for (const q of ['', '&status=all', '&gateway=e2egate&check=stale_pending']) {
        const html = await inbox(q);
        assert.doesNotMatch(html, /Fatal error|Warning:|Notice:|Deprecated:/, q);
      }
      assert.match(await settingsPage(), /name="takpm_checks\[\]"/);
      await call('POST', '/rtl', { on: true });
      const rtl = await inbox('&status=all');
      assert.match(rtl, /<html[^>]*dir="rtl"/);
      assert.match(rtl, /takpm-table/);
      const css = await (await admin.request('/wp-content/plugins/takeed-payment-monitor/assets/css/admin.css')).text();
      assert.doesNotMatch(css, /(^|[^-])(margin|padding)-(left|right)\s*:|float\s*:\s*(left|right)|text-align\s*:\s*(left|right)/, 'logical properties only');
      assert.match(await settingsPage(), /<html[^>]*dir="rtl"/);
      await call('POST', '/rtl', { on: false });
    });
    await check(`[${tag}] the page pages: 50 findings per page`, async () => {
      await make({ count: 55, status: 'on-hold', txn: 'pg_{i}', total: '10', created_min: 200, modified_min: 150 });
      await scan();
      const p1 = rowIds(await inbox());
      const p2 = rowIds(await inbox('&paged=2'));
      assert.equal(p1.length, 50);
      assert.ok(p2.length >= 5, `page 2: ${p2.length}`);
      assert.equal(new Set([...p1, ...p2]).size, p1.length + p2.length, 'no row twice');
    });

    // ---------------------------------------------------------------- 13. uninstall
    await check(`[${tag}] uninstall removes only its own table, options and scheduled actions; orders are untouched`, async () => {
      assert.equal((await call('POST', '/deactivate')).active, false, 'plugin deactivated');
      // A request that started while the plugin was active (Action Scheduler's async runner) still writes the scan
      // interval when it boots. On a real site it is long over before someone clicks Delete.
      await new Promise((r) => setTimeout(r, 3000));
      const out = await call('POST', '/uninstall');
      assert.equal(out.loaded, false, 'uninstall.php runs without the plugin loaded');
      assert.equal(out.table_exists, false, 'findings table dropped');
      assert.deepEqual(out.tables_left, [], 'no takpm_ table left');
      assert.deepEqual(out.options_left.filter((o) => !o.startsWith('takpm_e2e_')), [], 'no takpm_* option left');
      assert.equal(out.actions_left, 0, 'no pending takpm action');
      assert.equal(out.orders_unchanged, true, 'orders unchanged by uninstall');
      assert.ok(out.orders > 200);
    });

    if (fs.existsSync(wp.debugLog)) {
      const log = fs.readFileSync(wp.debugLog, 'utf8');
      const ours = log.split('\n').filter((l) => /takeed-payment-monitor|takpm/i.test(l) && !/takpm-e2e-bridge/.test(l));
      await check(`[${tag}] no PHP notices or warnings from the plugin in debug.log`, async () => assert.deepEqual(ours, [], ours.join('\n')));
    }
  } finally {
    wp.server.kill();
  }
}

(async () => {
  const only = process.argv.includes('--storage') ? process.argv[process.argv.indexOf('--storage') + 1] : '';
  const jsonOut = process.argv.includes('--json') ? process.argv[process.argv.indexOf('--json') + 1] : '';
  process.env.E2E_ADMIN_PASSWORD = process.env.E2E_ADMIN_PASSWORD || 'e2e-' + Math.random().toString(36).slice(2) + 'Aa1!';
  for (const hpos of [false, true]) {
    if (only && only !== (hpos ? 'hpos' : 'classic')) continue;
    await runStorage(hpos);
  }
  const failed = RESULTS.filter((r) => !r.ok);
  console.log(`\n${RESULTS.length - failed.length}/${RESULTS.length} scenarios passed`);
  if (jsonOut) fs.writeFileSync(jsonOut, JSON.stringify({ total: RESULTS.length, failed: failed.length, results: RESULTS }, null, 2));
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
