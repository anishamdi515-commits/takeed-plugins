'use strict';
// Real WordPress + WooCommerce test of Takeed Order Sheet Sync, on classic (posts) order storage and on HPOS.
// Orders are placed over real HTTP (classic shortcode checkout and block checkout through the Store API), the queue
// runs exactly as Action Scheduler runs it, and the Google Apps Script web app is a fake on pre_http_request
// (e2e/takeos-e2e-bridge.php): no request leaves the machine.
// usage: node wp-order-sheets/e2e/run.js [--storage classic|hpos] [--json out.json]
// Needs PHP with pdo_sqlite + curl + zip, curl and unzip commands, and network access to wordpress.org.

const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { provision } = require('../../e2e/wp/provision');
const { freePort, session, classicCheckout, blockCheckout } = require('./lib');

const PLUGIN = process.env.TAKEOS_PLUGIN_DIR || path.join(__dirname, '..', 'takeed-order-sheet-sync');
const COL = { id: 0, date: 1, status: 2, name: 3, phone: 4, address: 5, city: 6, items: 7, total: 8, payment: 9, cod: 10, shipping: 11, note: 12, url: 13 };

const RESULTS = [];
function check(name, fn) {
  return Promise.resolve().then(fn).then(
    () => { RESULTS.push({ name, ok: true }); console.log(`  ok   ${name}`); },
    (e) => { RESULTS.push({ name, ok: false, error: e.message }); console.log(`  FAIL ${name}\n       ${e.message.split('\n').join('\n       ')}`); },
  );
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function runStorage(hpos) {
  const label = hpos ? 'HPOS' : 'classic posts';
  const tag = hpos ? 'hpos' : 'classic-orders';
  console.log(`\n=== order storage: ${label} ===`);
  const wp = await provision({ pluginDir: path.resolve(PLUGIN), port: await freePort(), hpos, adminPassword: process.env.E2E_ADMIN_PASSWORD, bridgeFile: path.join(__dirname, 'takeos-e2e-bridge.php'), bridgeName: 'takeos-e2e-bridge.php', log: (m) => console.log(`  .. ${m}`) });
  const call = async (method, route, body) => {
    const res = await fetch(`${wp.baseUrl}/?rest_route=/takeos-e2e/v1${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    const text = await res.text();
    if (!res.ok) {
      const log = fs.existsSync(wp.debugLog) ? fs.readFileSync(wp.debugLog, 'utf8').split('\n').slice(-8).join('\n') : '';
      throw new Error(`${method} ${route} -> ${res.status} ${text.slice(0, 300)}\n${log}`);
    }
    return JSON.parse(text);
  };
  const sheet = async (tab = 'Orders') => {
    const s = await call('GET', '/sheet');
    const t = s.tabs[tab] || { headers: [], rows: [] };
    const byId = {};
    for (const r of t.rows) byId[r[0]] = r;
    return { ...s, headers: t.headers, rows: t.rows, byId };
  };
  const queue = async (order) => (await call('GET', `/queue${order ? `&order=${order}` : ''}`));
  const deliver = async () => { await call('POST', '/fast-forward'); return call('POST', '/process'); };
  // Delivers, then waits (up to 10 s) while the async runner may hold the row, until the order's row is 'sent'.
  const untilSent = async (order) => {
    let row;
    for (let i = 0; i < 40; i++) {
      await deliver();
      row = (await queue(order)).rows[0];
      if (row.status === 'sent') return;
      await sleep(250);
    }
    assert.equal(row.status, 'sent', JSON.stringify(row));
  };
  const mock = (o) => call('POST', '/mock', o);
  // Past orders created without being queued (muted), in small requests so a slow runner never hits a PHP limit.
  const createPast = async (count, date, status) => {
    const out = [];
    await call('POST', '/mute', { on: true });
    try {
      for (let left = count; left > 0; left -= 15) out.push(...(await call('POST', '/create-orders', { count: Math.min(15, left), date, status })).ids);
    } finally {
      await call('POST', '/mute', { on: false });
    }
    return out;
  };

  // Admin session: real login, real nonces, real admin-post.php.
  const admin = session(wp.baseUrl);
  const login = async () => {
    const r = await admin.request('/wp-login.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded', cookie: 'wordpress_test_cookie=WP%20Cookie%20check' }, body: new URLSearchParams({ log: 'admin', pwd: process.env.E2E_ADMIN_PASSWORD || '', 'wp-submit': 'Log In', redirect_to: '/wp-admin/', testcookie: '1' }) });
    assert.ok([302, 303].includes(r.status), `admin login ${r.status}`);
  };
  const page = async (tab, extra = '') => (await admin.request(`/wp-admin/admin.php?page=takeos-sync&tab=${tab}${extra}`)).text();
  /** Submits a plugin form found on a tab, with its real nonce. Returns the redirect address. */
  const submit = async (tab, action, fields = {}, extra = '') => {
    const html = await page(tab, extra);
    const re = new RegExp(`name="_wpnonce" value="([^"]+)"[^>]*/>(?:<input[^>]*_wp_http_referer[^>]*/>)?<input type="hidden" name="action" value="takeos_${action}"`);
    const m = html.match(re);
    assert.ok(m, `form takeos_${action} not found on tab ${tab}`);
    const res = await admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: `takeos_${action}`, _wpnonce: m[1], ...fields }) });
    assert.equal(res.status, 302, `admin-post ${action}: ${res.status} ${(await res.text()).slice(0, 300)}`);
    return res.headers.get('location') || '';
  };

  try {
    const store = await call('GET', '/store');
    await check(`[${tag}] WordPress + WooCommerce with ${label}, Action Scheduler, plugin active`, async () => {
      assert.equal(store.hpos, hpos, JSON.stringify(store));
      assert.ok(store.as && store.active, JSON.stringify(store));
    });
    console.log(`  .. WordPress ${store.wp}, WooCommerce ${store.wc}`);
    const setup = await call('POST', '/setup');
    const env = { base: wp.baseUrl, product: setup.product, pages: { classic: setup.classic_page, block: setup.block_page } };
    await login();
    let seq = 0;
    const phone = () => `2${String(1000000 + (seq++) * 13 + (hpos ? 7 : 0)).slice(-7)}`;
    const checkouts = { 'classic checkout': classicCheckout, 'block checkout': blockCheckout };
    const ids = {};

    for (const [cname, checkout] of Object.entries(checkouts)) {
      await call('POST', '/page', { which: cname.startsWith('classic') ? 'classic' : 'block' });
      await check(`[${tag}] ${cname}: a COD order gives exactly one queued event`, async () => {
        const p = phone();
        const r = await checkout(env, { phone: p, email: `c${seq}@example.com` });
        assert.ok(r.placed, JSON.stringify(r));
        ids[cname] = { id: r.orderId, phone: p };
        const q = await queue(r.orderId);
        assert.equal(q.rows.length, 1, `queue rows: ${JSON.stringify(q.rows)}`);
        assert.equal(q.rows[0].status, 'pending');
        assert.equal(q.rows[0].event, 'created');
      });
      await check(`[${tag}] ${cname}: the order is sent, signed, confirmed and written once`, async () => {
        const before = await sheet();
        const out = await deliver();
        assert.ok(out.sent >= 1, JSON.stringify(out));
        const q = await queue(ids[cname].id);
        assert.equal(q.rows[0].status, 'sent', JSON.stringify(q.rows));
        const s = await sheet();
        const row = s.byId[String(ids[cname].id)];
        assert.ok(row, `row of order ${ids[cname].id} in the sheet`);
        assert.equal(s.rows.filter((x) => x[0] === String(ids[cname].id)).length, 1);
        assert.deepEqual(s.bad, [], 'every request had a valid signature');
        assert.ok(s.gets > before.gets, 'the 302 answer was read with GET');
        assert.equal(s.headers[0], 'Order ID');
        assert.equal(s.headers.length, 14);
      });
      await check(`[${tag}] ${cname}: row content (E.164 phone, cash to collect, items, status, URL)`, async () => {
        const row = (await sheet()).byId[String(ids[cname].id)];
        assert.equal(row[COL.phone], `+216${ids[cname].phone}`, 'E.164, no apostrophe');
        assert.equal(row[COL.total], '45.500');
        assert.equal(row[COL.cod], '45.500', 'COD: the whole total is to collect');
        assert.equal(row[COL.items], 'Robe kabyle × 1');
        assert.equal(row[COL.name], 'Amira Test');
        assert.equal(row[COL.city], 'Tunis');
        assert.match(row[COL.status], /Processing/);
        assert.match(row[COL.date], /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/);
        assert.match(row[COL.url], new RegExp(`(post=|id=)${ids[cname].id}`));
      });
      await check(`[${tag}] ${cname}: bank transfer -> cash to collect 0`, async () => {
        const r = await checkout(env, { phone: phone(), email: `b${seq}@example.com`, method: 'bacs' });
        assert.ok(r.placed, JSON.stringify(r));
        await deliver();
        const row = (await sheet()).byId[String(r.orderId)];
        assert.equal(row[COL.cod], '0.000');
        assert.equal(row[COL.payment], 'Bank transfer');
      });
    }

    const main = ids['classic checkout'].id;

    await check(`[${tag}] status change -> the same row is updated, never a duplicate`, async () => {
      const before = await sheet();
      await call('POST', '/status', { id: main, status: 'completed' });
      const q = await queue(main);
      assert.equal(q.rows.filter((r) => r.status === 'pending').length, 1);
      await deliver();
      const s = await sheet();
      assert.equal(s.rows.length, before.rows.length, 'no new row');
      assert.match(s.byId[String(main)][COL.status], /Completed/);
    });

    await check(`[${tag}] many saves of one order -> one queued event (debounce)`, async () => {
      const before = (await queue(main)).rows.length;
      await call('POST', '/edit', { id: main, saves: 6 });
      const q = await queue(main);
      assert.equal(q.rows.length - before, 1, `one new row for 6 saves: ${JSON.stringify(q.rows.slice(before))}`);
      await deliver();
      const last = (await queue(main)).rows.pop();
      assert.equal(last.status, 'skipped', 'nothing visible changed: not sent again');
    });

    await check(`[${tag}] edited phone -> row updated in place`, async () => {
      const before = await sheet();
      await call('POST', '/edit', { id: main, phone: '+212 612-345678' });
      await deliver();
      const s = await sheet();
      assert.equal(s.rows.length, before.rows.length);
      assert.equal(s.byId[String(main)][COL.phone], '+212612345678');
    });

    await check(`[${tag}] full refund -> row shows Refunded`, async () => {
      const r = await call('POST', '/refund', { id: ids['block checkout'].id, amount: '45.5' });
      assert.equal(r.status, 'refunded', JSON.stringify(r));
      await deliver();
      assert.match((await sheet()).byId[String(ids['block checkout'].id)][COL.status], /Refunded/);
    });

    await check(`[${tag}] formula-like text, Arabic and new lines reach the script unchanged (no apostrophe)`, async () => {
      await call('POST', '/page', { which: 'classic' });
      const note = 'اتصل قبل التوصيل\nمن فضلك';
      const r = await classicCheckout(env, { phone: phone(), email: `x${seq}@example.com`, name: ['=HYPERLINK("http://evil.example","x")', 'أميرة'], note });
      assert.ok(r.placed, JSON.stringify(r));
      await deliver();
      const row = (await sheet()).byId[String(r.orderId)];
      assert.equal(row[COL.name], '=HYPERLINK("http://evil.example","x") أميرة', 'sent as typed: the script writes it into a text-formatted cell, no apostrophe');
      assert.equal(row[COL.note], note);
      ids.injection = r.orderId;
    });

    await check(`[${tag}] trash -> row kept and shows Trash`, async () => {
      await call('POST', '/trash', { id: ids.injection });
      await deliver();
      assert.equal((await sheet()).byId[String(ids.injection)][COL.status], 'Trash');
    });

    if (!hpos) {
      await check(`[${tag}] legacy orders list Trash link (wp_trash_post) -> row shows Trash`, async () => {
        const r = await classicCheckout(env, { phone: phone(), email: `t${seq}@example.com` });
        await deliver();
        await call('POST', '/trash', { id: r.orderId, legacy: true });
        await deliver();
        assert.equal((await sheet()).byId[String(r.orderId)][COL.status], 'Trash');
      });
    }

    // ---------------------------------------------------------- failures and retries

    const newOrder = async () => {
      const r = await classicCheckout(env, { phone: phone(), email: `r${seq}@example.com` });
      assert.ok(r.placed, JSON.stringify(r));
      return r.orderId;
    };

    await check(`[${tag}] endpoint answers 503 -> kept, retried in 1 minute, then written once`, async () => {
      const id = await newOrder();
      await mock({ mode: '503', fail: 1 });
      await deliver();
      let row = (await queue(id)).rows[0];
      assert.equal(row.status, 'pending');
      assert.equal(String(row.attempts), '1');
      assert.match(row.last_error, /503/);
      const wait = (Date.parse(`${row.next_try}Z`) - Date.parse(`${row.updated_at}Z`)) / 1000;
      assert.equal(wait, 60, 'first retry after 1 minute');
      assert.equal((await sheet()).byId[String(id)], undefined, 'not written yet');
      await deliver();
      row = (await queue(id)).rows[0];
      assert.equal(row.status, 'sent');
      assert.equal((await sheet()).rows.filter((x) => x[0] === String(id)).length, 1);
    });

    await check(`[${tag}] timeout -> retried with back-off (1 min, 5 min), then succeeds`, async () => {
      const id = await newOrder();
      await mock({ mode: 'timeout', fail: 2 });
      await deliver();
      await deliver();
      let row = (await queue(id)).rows[0];
      assert.equal(String(row.attempts), '2');
      assert.match(row.last_error, /timed out/);
      assert.equal((Date.parse(`${row.next_try}Z`) - Date.parse(`${row.updated_at}Z`)) / 1000, 300, 'second retry after 5 minutes');
      await deliver();
      row = (await queue(id)).rows[0];
      assert.equal(row.status, 'sent');
      assert.ok((await sheet()).byId[String(id)]);
    });

    await check(`[${tag}] 302 -> GET: the second request carries no body, content type or signature`, async () => {
      const before = await sheet();
      const id = await newOrder();
      await deliver();
      const after = await sheet();
      assert.equal((await queue(id)).rows[0].status, 'sent');
      assert.ok(after.gets > before.gets, 'the 302 answer was read with GET');
      assert.deepEqual(after.dirty || [], [], 'no GET carried a body or signature');
    });

    await check(`[${tag}] 302 redirect loop -> stops after 3 hops, order stays queued, then written`, async () => {
      const before = await sheet();
      const id = await newOrder();
      await mock({ mode: 'loop', fail: 1 });
      await deliver();
      const mid = await sheet();
      assert.equal(mid.posts - before.posts, 1, 'one POST');
      assert.equal(mid.gets - before.gets, 3, 'at most 3 hops');
      const row = (await queue(id)).rows[0];
      assert.equal(row.status, 'pending');
      assert.match(row.last_error, /redirected/);
      assert.equal(mid.byId[String(id)], undefined, 'not written');
      await deliver();
      assert.equal((await queue(id)).rows[0].status, 'sent');
    });

    await check(`[${tag}] 302 to a non-https address -> not followed, kept for retry`, async () => {
      const before = await sheet();
      const id = await newOrder();
      await mock({ mode: 'httploc', fail: 1 });
      await deliver();
      const mid = await sheet();
      assert.equal(mid.gets, before.gets, 'the http address was never requested');
      const row = (await queue(id)).rows[0];
      assert.equal(row.status, 'pending');
      assert.match(row.last_error, /redirected/);
      await deliver();
      assert.equal((await queue(id)).rows[0].status, 'sent');
    });

    await check(`[${tag}] Google sign-in page instead of data -> clear error, kept for retry`, async () => {
      const id = await newOrder();
      await mock({ mode: 'html', fail: 1 });
      await deliver();
      const row = (await queue(id)).rows[0];
      assert.equal(row.status, 'pending');
      assert.match(row.last_error, /Who has access: Anyone/);
      await deliver();
      assert.equal((await queue(id)).rows[0].status, 'sent');
    });

    await check(`[${tag}] an order the script did not confirm is retried alone`, async () => {
      const a = await newOrder();
      const b = await newOrder();
      await mock({ mode: 'ok', drop: [String(b)] });
      await deliver();
      assert.equal((await queue(a)).rows[0].status, 'sent');
      assert.equal((await queue(b)).rows[0].status, 'pending');
      assert.match((await queue(b)).rows[0].last_error, /did not confirm/);
      await mock({ mode: 'ok' });
      await deliver();
      assert.equal((await queue(b)).rows[0].status, 'sent');
    });

    const failed = [];
    await check(`[${tag}] 8 failures -> "failed", shown in the Log with a Resend button`, async () => {
      failed.push(await newOrder(), await newOrder());
      await mock({ mode: '503', fail: 100 });
      for (let i = 0; i < 8; i++) await deliver();
      for (const id of failed) {
        const row = (await queue(id)).rows[0];
        assert.equal(row.status, 'failed', JSON.stringify(row));
        assert.equal(String(row.attempts), '8');
      }
      await mock({ mode: 'ok' });
      const html = await page('log', '&status=failed');
      for (const id of failed) assert.match(html, new RegExp(`data-order="${id}"`));
      assert.match(html, /name="action" value="takeos_resend"/);
      assert.match(html, /value="takeos_resend_all"/);
      const setupHtml = await page('setup');
      assert.match(setupHtml, /class="takeos-failed-count">2 /, 'health box counts the failures');
    });

    await check(`[${tag}] Resend (one) -> queued again and written`, async () => {
      const row = (await queue(failed[0])).rows[0];
      const loc = await submit('log', 'resend', { id: String(row.id) }, '&status=failed');
      assert.match(loc, /takeos_msg=resent/);
      // Resend schedules a run right now: Action Scheduler's own runner may already have claimed the row
      // ('sending') or written it ('sent') when we look. All three are legitimate; 'failed' is not.
      const after = (await queue(failed[0])).rows[0];
      assert.ok(['pending', 'sending', 'sent'].includes(after.status), JSON.stringify(after));
      if (after.status === 'pending') {
        assert.equal(String(after.attempts), '0', 'attempts reset');
        assert.equal(after.event, 'resend');
      }
      await untilSent(failed[0]);
      assert.equal((await sheet()).rows.filter((x) => x[0] === String(failed[0])).length, 1, 'written exactly once');
    });

    await check(`[${tag}] Resend all failed -> every failed order written`, async () => {
      await mock({ mode: '503', fail: 100 });
      const extra = await newOrder();
      for (let i = 0; i < 8; i++) await deliver();
      await mock({ mode: 'ok' });
      assert.equal((await queue()).counts.failed, 2);
      const loc = await submit('log', 'resend_all');
      assert.match(loc, /takeos_msg=resent_all/);
      await untilSent(failed[1]);
      await untilSent(extra);
      assert.equal((await queue()).counts.failed, 0);
      const s = await sheet();
      assert.ok(s.byId[String(failed[1])] && s.byId[String(extra)]);
    });

    await check(`[${tag}] Action Scheduler runs the queue by itself`, async () => {
      const id = await newOrder();
      const sched = await call('GET', '/scheduled');
      assert.ok(sched.takeos_process_queue !== false && sched.takeos_process_queue <= 11, `run scheduled within the debounce: ${JSON.stringify(sched)}`);
      assert.ok(sched.takeos_watchdog !== false, 'watchdog scheduled');
      await sleep(11500);
      const run = await call('POST', '/run-scheduler');
      // WordPress's own async runner may already have processed it while we waited; either way Action Scheduler,
      // not a manual call, must have written it.
      assert.ok(run.ran >= 1 || (await queue(id)).rows[0].status === 'sent', JSON.stringify(run));
      assert.equal((await queue(id)).rows[0].status, 'sent');
    });

    // ---------------------------------------------------------- backfill

    const runBackfill = async () => {
      const sizes = [];
      for (let i = 0; i < 20; i++) {
        const b = await call('POST', '/backfill-batch');
        if (b.state.status !== 'running' && b.queued === 0) break;
        sizes.push(b.queued);
        if (b.state.status === 'done') break;
      }
      return sizes;
    };

    let past = [];
    await check(`[${tag}] backfill: 120 past orders queued in batches of 50 and written`, async () => {
      past = await createPast(120, '2025-03-10', 'completed');
      assert.equal((await queue(past[0])).rows.length, 0, 'muted: not queued at creation');
      const st = await call('POST', '/backfill', { from: '2025-03-01', to: '2025-03-31', statuses: ['wc-completed'] });
      assert.equal(st.total, 120, JSON.stringify(st));
      assert.deepEqual(await runBackfill(), [50, 50, 20]);
      const before = (await sheet()).batches.length;
      await deliver();
      const s = await sheet();
      for (const id of past) assert.ok(s.byId[String(id)], `order ${id} written`);
      const sizes = s.batches.slice(before);
      assert.ok(sizes.every((n) => n <= 50), `requests of at most 50 orders: ${sizes}`);
      assert.deepEqual(sizes, [50, 50, 20]);
    });

    await check(`[${tag}] backfill again -> rows updated, not duplicated`, async () => {
      const before = (await sheet()).rows.length;
      await call('POST', '/backfill', { from: '2025-03-01', to: '2025-03-31', statuses: ['wc-completed'] });
      await runBackfill();
      await deliver();
      assert.equal((await sheet()).rows.length, before);
    });

    await check(`[${tag}] backfill respects the date range and the statuses`, async () => {
      const hold = await createPast(4, '2025-04-10', 'on-hold');
      const done = await createPast(3, '2025-04-10', 'completed');
      const may = await createPast(2, '2025-05-20', 'on-hold');
      const st = await call('POST', '/backfill', { from: '2025-04-01', to: '2025-04-30', statuses: ['wc-on-hold'] });
      assert.equal(st.total, 4);
      await runBackfill();
      for (const id of hold) assert.equal((await queue(id)).rows.length, 1, `on-hold April order ${id} queued`);
      for (const id of [...done, ...may]) assert.equal((await queue(id)).rows.length, 0, `order ${id} outside the filter`);
      await deliver();
    });

    await check(`[${tag}] backfill stopped then resumed continues where it stopped`, async () => {
      const june = await createPast(60, '2025-06-15', 'processing');
      await call('POST', '/backfill', { from: '2025-06-01', to: '2025-06-30', statuses: ['wc-processing'] });
      assert.equal((await call('POST', '/backfill-batch')).queued, 50);
      const stopped = await call('POST', '/backfill-cancel');
      assert.equal(stopped.status, 'cancelled');
      assert.equal((await call('POST', '/backfill-batch')).queued, 0, 'a stopped backfill does nothing');
      const html = await page('backfill');
      assert.match(html, /<progress max="100" value="83"/, 'progress bar at 50 of 60');
      const loc = await submit('backfill', 'backfill_resume');
      assert.match(loc, /takeos_msg=resumed/);
      assert.deepEqual(await runBackfill(), [10]);
      let queued = 0;
      for (const id of june) queued += (await queue(id)).rows.length;
      assert.equal(queued, 60, 'each order queued once');
      await deliver();
      const s = await sheet();
      for (const id of june) assert.ok(s.byId[String(id)]);
    });

    // ---------------------------------------------------------- admin

    await check(`[${tag}] settings page: script with the secret, copy button, health box`, async () => {
      const html = await page('setup');
      assert.match(html, /id="takeos-code"/);
      assert.ok(html.includes(`var TAKEOS_SECRET = &#039;${setup.secret}&#039;;`), 'the script holds the secret on its first line');
      assert.match(html, /class="button button-secondary takeos-copy"/);
      assert.match(html, /class="takeos-last-success">(?!never)/);
      assert.match(html, /assets\/js\/admin\.js/);
    });

    await check(`[${tag}] Test connection -> follows the 302 with GET, writes nothing`, async () => {
      const before = await sheet();
      const loc = await submit('setup', 'test_connection');
      assert.match(loc, /takeos_msg=conn_ok/, loc);
      const after = await sheet();
      assert.ok(after.gets > before.gets, 'the 302 answer was read with GET');
      assert.deepEqual(after.rows, before.rows, 'no row written');
      assert.deepEqual(after.bad, [], 'signature accepted');
    });

    await check(`[${tag}] Test connection fails with a clear message (sign-in page, 503) shown in the admin`, async () => {
      await mock({ mode: 'html', fail: 1 });
      let loc = await submit('setup', 'test_connection');
      assert.match(loc, /takeos_msg=conn_fail/);
      let html = await (await admin.request(loc)).text();
      assert.match(html, /The connection test failed\./);
      assert.match(html, /Who has access: Anyone/);
      await mock({ mode: '503', fail: 1 });
      loc = await submit('setup', 'test_connection');
      html = await (await admin.request(loc)).text();
      assert.match(html, /The web app answered HTTP 503\./);
      await mock({ mode: 'ok' });
    });

    await check(`[${tag}] Send test row -> TEST row in the sheet`, async () => {
      const loc = await submit('setup', 'send_test');
      assert.match(loc, /takeos_msg=test_ok/, loc);
      assert.equal((await sheet()).byId.TEST[0], 'TEST');
    });

    await check(`[${tag}] an address that is not an Apps Script web app is refused`, async () => {
      const loc = await submit('setup', 'save_setup', { takeos_endpoint: 'https://evil.example/collect', takeos_sheet: 'Orders' });
      assert.match(loc, /takeos_msg=bad_url/);
      const s = await call('POST', '/settings', {});
      assert.match(s.endpoint, /^https:\/\/script\.google\.com\/macros\/s\//, 'old address kept');
    });

    await check(`[${tag}] columns chosen and reordered -> new headers and row layout`, async () => {
      const loc = await submit('columns', 'save_columns', {});
      assert.match(loc, /takeos_msg=saved/);
      await call('POST', '/settings', { columns: ['order_id', 'cod_amount', 'phone', 'status'] });
      await call('POST', '/status', { id: main, status: 'on-hold' });
      await deliver();
      const s = await sheet();
      assert.deepEqual(s.headers, ['Order ID', 'Cash to collect', 'Phone', 'Status']);
      assert.deepEqual(s.byId[String(main)], [String(main), '45.500', '+212612345678', 'On hold']);
      await call('POST', '/settings', { columns: ['order_id', 'date', 'status', 'customer_name', 'phone', 'address', 'city', 'items', 'total', 'payment_method', 'cod_amount', 'shipping_method', 'customer_note', 'order_url'] });
    });

    await check(`[${tag}] routed tab: the sheet tab setting sends new rows to another tab`, async () => {
      await call('POST', '/settings', { sheet: 'طلبات' });
      const id = await newOrder();
      await deliver();
      const s = await sheet('طلبات');
      assert.ok(s.byId[String(id)], 'written to the Arabic-named tab');
      await call('POST', '/settings', { sheet: 'Orders' });
    });

    await check(`[${tag}] every tab renders (LTR and RTL)`, async () => {
      for (const tab of ['setup', 'columns', 'log', 'backfill']) {
        const html = await page(tab);
        assert.match(html, /nav-tab-active/, tab);
        assert.doesNotMatch(html, /Fatal error|Warning:|Notice:/, tab);
      }
      await call('POST', '/rtl', { on: true });
      const rtl = await page('columns');
      assert.match(rtl, /<html[^>]*dir="rtl"/);
      assert.match(rtl, /name="takeos_columns\[\]"/);
      await call('POST', '/rtl', { on: false });
    });

    await check(`[${tag}] a forged form (bad nonce) is refused`, async () => {
      const res = await admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'takeos_resend_all', _wpnonce: 'forged' }) });
      assert.ok([403, 200].includes(res.status) && !/takeos_msg/.test(res.headers.get('location') || ''), `status ${res.status}`);
    });

    await check(`[${tag}] uninstall removes the table, the options and the scheduled actions`, async () => {
      const out = await call('POST', '/uninstall');
      assert.equal(out.table_exists, false, 'queue table dropped');
      assert.deepEqual(out.options_left.filter((o) => !o.startsWith('takeos_e2e_')), [], 'no takeos_* options left');
      assert.equal(out.actions_left, 0, 'no pending takeos actions');
    });

    if (fs.existsSync(wp.debugLog)) {
      const log = fs.readFileSync(wp.debugLog, 'utf8');
      const ours = log.split('\n').filter((l) => /takeed-order-sheet-sync|takeos/i.test(l) && !/takeos-e2e-bridge/.test(l));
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
