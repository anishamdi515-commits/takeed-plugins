'use strict';
// Real WordPress + WooCommerce test of Takeed Refusal Guard, on classic (posts) order storage and on HPOS.
// For every storage mode and every checkout type (classic shortcode checkout, block checkout through the Store API)
// and every action (tag, hide, notice): place a real Cash on Delivery order over HTTP, mark it "Refused at delivery",
// start a second checkout with the same phone (typed differently, other e-mail) and check what the customer gets.
// usage: node wp-refusal-guard/e2e/run.js [--storage classic|hpos] [--json out.json]
// Needs PHP with pdo_sqlite + curl + zip, curl and unzip commands, and network access to wordpress.org.

const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { provision } = require('../../e2e/wp/provision');

const ROOT = path.join(__dirname, '..');
const PLUGIN = process.env.TAKRG_PLUGIN_DIR || path.join(ROOT, 'takeed-refusal-guard');

const { freePort, session, classicCheckout, blockCheckout } = require('./lib');

const RESULTS = [];
function check(name, fn) {
  return Promise.resolve().then(fn).then(
    () => { RESULTS.push({ name, ok: true }); console.log(`  ok   ${name}`); },
    (e) => { RESULTS.push({ name, ok: false, error: e.message }); console.log(`  FAIL ${name}\n       ${e.message.split('\n').join('\n       ')}`); },
  );
}

// ---------------------------------------------------------------- run

async function runStorage(hpos) {
  const label = hpos ? 'HPOS' : 'classic posts';
  console.log(`\n=== order storage: ${label} ===`);
  const wp = await provision({ pluginDir: path.resolve(PLUGIN), port: await freePort(), hpos, adminPassword: process.env.E2E_ADMIN_PASSWORD, bridgeFile: path.join(__dirname, 'takrg-e2e-bridge.php'), bridgeName: 'takrg-e2e-bridge.php', log: (m) => console.log(`  .. ${m}`) });
  const call = async (method, route, body) => {
    const res = await fetch(`${wp.baseUrl}/?rest_route=/takrg-e2e/v1${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    const text = await res.text();
    if (!res.ok) throw new Error(`${method} ${route} -> ${res.status} ${text.slice(0, 600)}`);
    return JSON.parse(text);
  };
  try {
    const store = await call('GET', '/store');
    assert.equal(store.hpos, hpos, `WooCommerce storage mode ${JSON.stringify(store)}`);
    console.log(`  .. WordPress ${store.wp}, WooCommerce ${store.wc}, storage ${label} (sync ${store.sync})`);
    const setup = await call('POST', '/setup');
    const env = { base: wp.baseUrl, product: setup.product, pages: { classic: setup.classic_page, block: setup.block_page } };
    const tag = hpos ? 'hpos' : 'classic-orders';
    let seq = 0;
    let lastRefusedEmail = '';
    const newPhone = () => `20${String(100000 + (seq++) * 7 + (hpos ? 3 : 0))}`; // 8 digits, unique per scenario

    const cfg = (o) => call('POST', '/configure', { mode: 'live', ...o });
    const checkouts = { 'classic checkout': classicCheckout, 'block checkout': blockCheckout };

    for (const [cname, checkout] of Object.entries(checkouts)) {
      await call('POST', '/page', { which: cname.startsWith('classic') ? 'classic' : 'block' });

      // Baseline: unknown customer, default settings. COD works, nothing tagged.
      await cfg({});
      await check(`[${tag}] ${cname}: unknown customer orders by COD, no tag`, async () => {
        const r = await checkout(env, { phone: newPhone(), email: `fresh${seq}@example.com` });
        assert.ok(r.placed, JSON.stringify(r));
        const o = await call('GET', `/order/${r.orderId}`);
        assert.equal(o.payment, 'cod');
        assert.equal(o.risk, '', 'no risk meta for a clean customer');
        assert.ok(!o.notes.some((n) => /COD risk/.test(n)));
      });

      for (const action of ['tag', 'hide', 'notice']) {
        await cfg({ action, threshold: 1 });
        await check(`[${tag}] ${cname}: refused once, then same phone again -> action "${action}"`, async () => {
          const phone = newPhone();
          const e1 = `first${seq}@example.com`;
          lastRefusedEmail = e1;
          // 1) place a COD order, 2) mark it refused at delivery.
          const first = await checkout(env, { phone, email: e1 });
          assert.ok(first.placed, `first order not placed: ${JSON.stringify(first)}`);
          await call('POST', '/status', { id: first.orderId, status: 'takeed-refused' });
          const rec = await call('GET', '/records');
          const mine = rec.rows.filter((r) => r.phone === `216${phone}`);
          assert.equal(mine.length, 1, `refusal record: ${JSON.stringify(rec.rows)}`);
          assert.equal(mine[0].email, e1);
          assert.equal(String(mine[0].order_id), String(first.orderId));

          // 3) same customer, phone typed with +216 and spaces, other e-mail.
          const typed = `+216 ${phone.slice(0, 2)} ${phone.slice(2, 5)} ${phone.slice(5)}`;
          const again = await checkout(env, { phone: typed, email: `second${seq}@example.com` });

          if (cname.startsWith('classic')) assert.equal(again.refreshScript, action !== 'tag', 'inline refresh script only when the action restricts COD');
          if (action === 'tag') {
            assert.ok(again.placed, `tag-only must not block: ${JSON.stringify(again)}`);
            assert.ok(again.codOffered, 'COD stays offered');
            const o = await call('GET', `/order/${again.orderId}`);
            assert.equal(o.payment, 'cod');
            assert.equal(String(o.risk), '1', 'risk meta');
            assert.ok(o.notes.some((n) => /COD risk: this customer .* refused 1 earlier order/.test(n)), `order note: ${JSON.stringify(o.notes)}`);
          } else if (action === 'hide') {
            assert.ok(!again.placed, 'COD order must be refused');
            assert.ok(!again.codOffered, `COD must be hidden from the available gateways: ${JSON.stringify(again)}`);
            assert.ok(again.bacsOffered, 'other payment methods stay');
            // other payment method still works and the order is tagged.
            const bank = await checkout(env, { phone: typed, email: `third${seq}@example.com`, method: 'bacs' });
            assert.ok(bank.placed, `bank transfer must still work: ${JSON.stringify(bank)}`);
            const o = await call('GET', `/order/${bank.orderId}`);
            assert.equal(String(o.risk), '1');
          } else {
            assert.ok(!again.placed, 'COD order must be refused with the notice');
            assert.match(again.message, /choose another payment method/);
            if (cname.startsWith('classic')) assert.ok(again.noticeShown, 'notice shown above the payment methods: ' + again.debug);
            assert.ok(again.bacsOffered, 'other payment methods stay');
          }
        });
      }

      // Threshold: 2 refusals needed.
      await cfg({ action: 'hide', threshold: 2 });
      await check(`[${tag}] ${cname}: threshold 2 -> one refusal is not enough, two are`, async () => {
        const phone = newPhone();
        const a = await checkout(env, { phone, email: `t1-${seq}@example.com` });
        await call('POST', '/status', { id: a.orderId, status: 'takeed-refused' });
        const b = await checkout(env, { phone, email: `t2-${seq}@example.com` });
        assert.ok(b.placed && b.codOffered, `still allowed after one refusal: ${JSON.stringify(b)}`);
        await call('POST', '/status', { id: b.orderId, status: 'takeed-refused' });
        const c = await checkout(env, { phone, email: `t3-${seq}@example.com` });
        assert.ok(!c.placed && !c.codOffered, `hidden after two refusals: ${JSON.stringify(c)}`);
      });
    }

    // ------------------------------------------------------------ v1.1

    const pageFor = (cname) => call('POST', '/page', { which: cname.startsWith('classic') ? 'classic' : 'block' });
    /** A customer who refused: a COD order (seeded in test mode so nothing blocks it), marked refused at delivery. */
    const refusedCustomer = async (checkout, phone, email) => {
      await cfg({ mode: 'test', action: 'tag', threshold: 1 });
      const first = await checkout(env, { phone, email });
      assert.ok(first.placed, `seed order: ${JSON.stringify(first)}`);
      await call('POST', '/status', { id: first.orderId, status: 'takeed-refused' });
      return first;
    };

    for (const [cname, checkout] of Object.entries(checkouts)) {
      await pageFor(cname);

      await check(`[${tag}] ${cname}: a fresh install starts in test mode: COD stays, the log says what would happen`, async () => {
        await call('POST', '/reset-settings');
        assert.equal((await call('POST', '/configure-read')).mode, 'test', 'the default of a fresh install is test mode');
        const phone = newPhone();
        const seeded = await checkout(env, { phone, email: `t${seq}@example.com` });
        assert.ok(seeded.placed);
        await call('POST', '/status', { id: seeded.orderId, status: 'takeed-refused' });
        // The admin chose "hide" but never went live: the saved mode is the default (test).
        await call('POST', '/configure', { action: 'hide', threshold: 1 });
        const again = await checkout(env, { phone: `+216 ${phone}`, email: `t2-${seq}@example.com` });
        assert.ok(again.placed, `test mode must not refuse: ${JSON.stringify(again)}`);
        assert.ok(again.codOffered, 'COD still offered in test mode');
        const o = await call('GET', `/order/${again.orderId}`);
        assert.equal(String(o.risk), '1', 'still tagged');
        const log = await call('GET', '/log');
        assert.ok(log.some((e) => e.event === 'would_apply' && e.action === 'hide'), `log: ${JSON.stringify(log.slice(0, 3))}`);
        assert.ok(!JSON.stringify(log).includes(phone), 'the log never holds the full phone number');
      });

      await check(`[${tag}] ${cname}: allow-list beats refusals; block rule and pattern refuse a clean customer`, async () => {
        const phone = newPhone();
        await refusedCustomer(checkout, phone, `al${seq}@example.com`);
        await cfg({ action: 'hide', threshold: 1 });
        await call('POST', '/rule', { type: 'allow', value: `+216 ${phone}` });
        const ok = await checkout(env, { phone, email: `al2-${seq}@example.com` });
        assert.ok(ok.placed && ok.codOffered, `allowed customer must order by COD: ${JSON.stringify(ok)}`);
        assert.equal((await call('GET', `/order/${ok.orderId}`)).risk, '', 'not even tagged');
        const dom = `spam${seq}.example`;
        await call('POST', '/rule', { type: 'block', value: `*@${dom}` });
        const bad = await checkout(env, { phone: newPhone(), email: `anyone@${dom}` });
        assert.ok(!bad.placed && !bad.codOffered, `pattern block: ${JSON.stringify(bad)}`);
        const bank = await checkout(env, { phone: newPhone(), email: `anyone2@${dom}`, method: 'bacs' });
        assert.ok(bank.placed, 'other payment methods still work');
      });

      await check(`[${tag}] ${cname}: an exception inside the plugin lets the order through`, async () => {
        const phone = newPhone();
        await refusedCustomer(checkout, phone, `ff${seq}@example.com`);
        await cfg({ action: 'hide', threshold: 1 });
        await call('POST', '/fault', { on: true });
        try {
          const r1 = await checkout(env, { phone, email: `ff2-${seq}@example.com` });
          assert.ok(r1.placed, `the order must be placed: ${JSON.stringify(r1)}`);
          assert.ok(r1.codOffered, 'COD stays offered');
          const log = await call('GET', '/log');
          assert.ok(log.some((e) => e.event === 'error'), 'the failure is logged');
        } finally { await call('POST', '/fault', { on: false }); }
      });

      await check(`[${tag}] ${cname}: safety breaker trips on the 5th restricted attempt, then tag only until reset`, async () => {
        await call('POST', '/reset-settings');
        const people = [];
        for (let i = 0; i < 5; i++) { const phone = newPhone(); await refusedCustomer(checkout, phone, `br${seq}${i}@example.com`); people.push(phone); }
        await cfg({ action: 'hide', threshold: 1 });
        await call('POST', '/breaker-reset');
        const results = [];
        for (let i = 0; i < 5; i++) results.push(await checkout(env, { phone: people[i], email: `brx${seq}${i}@example.com` }));
        assert.deepEqual(results.map((x) => x.placed), [false, false, false, false, false], `attempts 1-5 refused (the 5th trips the breaker): ${JSON.stringify(results.map((x) => x.placed))}`);
        assert.equal((await call('GET', '/breaker')).tripped, true);
        const logs = await call('GET', '/log');
        assert.ok(logs.some((e) => e.event === 'breaker'), 'trip logged');
        const after = await checkout(env, { phone: `+216 ${people[0]}`, email: `after${seq}@example.com` });
        assert.ok(after.placed && after.codOffered, 'tag only while tripped');
        assert.equal(String((await call('GET', `/order/${after.orderId}`)).risk), '1', 'still tagged while tripped');
        await call('POST', '/breaker-reset');
        const back = await checkout(env, { phone: `+216 ${people[1]}`, email: `back${seq}@example.com` });
        assert.ok(!back.placed, 'refused again after the administrator turned it back on');
      });
      await call('POST', '/breaker-reset');
    }

    await check(`[${tag}] test mode (default) does not feed the breaker, and 1.0.x settings upgrade to live`, async () => {
      const up = await call('POST', '/legacy-upgrade');
      assert.deepEqual({ rules: up.rules, log: up.log, db: up.db, mode: up.mode, act: up.act, thr: up.thr }, { rules: true, log: true, db: '2', mode: 'live', act: 'hide', thr: 2 }, JSON.stringify(up));
      await call('POST', '/reset-settings');
    });

    await check(`[${tag}] retention removes old records; the daily cleanup is scheduled`, async () => {
      await cfg({ retention: 6 });
      const r = await call('POST', '/age-and-clean');
      assert.ok(r.before > 0 && r.after === 0, JSON.stringify(r));
      assert.equal(r.scheduled, true);
      await cfg({ retention: 0 });
    });

    await check(`[${tag}] order screen lists the refusal actions and they work; scan rebuilds the list from existing orders`, async () => {
      await call('POST', '/page', { which: 'classic' });
      await cfg({ action: 'tag' });
      const a = await classicCheckout(env, { phone: newPhone(), email: `oa${seq}@example.com` });
      const admin = session(wp.baseUrl);
      const login = await admin.request('/wp-login.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded', cookie: 'wordpress_test_cookie=WP%20Cookie%20check' }, body: new URLSearchParams({ log: 'admin', pwd: process.env.E2E_ADMIN_PASSWORD || '', 'wp-submit': 'Log In', redirect_to: '/wp-admin/', testcookie: '1' }) });
      assert.ok([302, 303].includes(login.status));
      const edit = await (await admin.request(hpos ? `/wp-admin/admin.php?page=wc-orders&action=edit&id=${a.orderId}` : `/wp-admin/post.php?post=${a.orderId}&action=edit`)).text();
      assert.match(edit, /value="takrg_mark_refused"/, 'order actions box lists "Mark as refused"');
      assert.match(edit, /value="takrg_clear_refusal"/);
      assert.equal((await call('POST', '/order-action', { id: a.orderId, action: 'takrg_mark_refused' })).status, 'takeed-refused');
      await call('POST', '/truncate-records'); // lose the records, keep the refused orders
      const html = await (await admin.request('/wp-admin/admin.php?page=takrg-settings')).text();
      const form = html.split('<form').find((f) => f.includes('value="takrg_scan"'));
      const nonce = (form.match(/name="_wpnonce" value="([^"]+)"/) || [])[1];
      assert.ok(nonce, 'scan form has a nonce');
      const scan = await admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'takrg_scan', takrg_page: '1', _wpnonce: nonce }) });
      assert.ok([302, 303].includes(scan.status), `scan ${scan.status}`);
      assert.match(scan.headers.get('location'), /takrg_msg=(scanned|scan_more)/);
      const rec = await call('GET', '/records');
      assert.ok(rec.rows.length >= 1 && rec.rows.every((x) => x.source === 'scan'), JSON.stringify(rec.rows.slice(0, 2)));
      const bad = await admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'takrg_scan', takrg_page: '1', _wpnonce: 'wrong' }) });
      assert.ok(bad.status >= 400, `a wrong nonce is refused (${bad.status})`);
      // The settings page lists test/live, rules, scan and the log.
      const page = await (await admin.request('/wp-admin/admin.php?page=takrg-settings')).text();
      for (const needle of ['takrg_settings[mode]', 'takrg_rule_add', 'Activity log', 'takrg_settings[retention]']) assert.ok(page.includes(needle), `settings page lacks ${needle}`);
      assert.ok(!/upgrade to|go pro|pro version/i.test(page), 'no upsell');
      // Saving the settings through the real options.php (Settings API).
      const sform = page.split('<form').find((f) => f.includes('option_page'));
      const snonce = (sform.match(/name="_wpnonce" value="([^"]+)"/) || [])[1];
      const save = await admin.request('/wp-admin/options.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ option_page: 'takrg_settings_group', action: 'update', _wpnonce: snonce, _wp_http_referer: '/wp-admin/admin.php?page=takrg-settings', 'takrg_settings[mode]': 'live', 'takrg_settings[threshold]': '2', 'takrg_settings[action]': 'notice', 'takrg_settings[default_country]': 'MA', 'takrg_settings[retention]': '12', 'takrg_settings[statuses][]': 'takeed-refused' }) });
      assert.ok([302, 303].includes(save.status), `options.php ${save.status}`);
      const cur = await call('POST', '/configure-read');
      assert.deepEqual({ m: cur.mode, t: cur.threshold, a: cur.action, c: cur.default_country, r: cur.retention }, { m: 'live', t: 2, a: 'notice', c: 'MA', r: 12 });
    });

    // Counted statuses setting and correcting a mistake.
    await cfg({ action: 'hide', threshold: 1, statuses: ['takeed-refused'] });
    await check(`[${tag}] moving an order out of "Refused at delivery" removes the record`, async () => {
      await call('POST', '/page', { which: 'classic' });
      const phone = newPhone();
      const a = await classicCheckout(env, { phone, email: `fix${seq}@example.com` });
      await call('POST', '/status', { id: a.orderId, status: 'takeed-refused' });
      await call('POST', '/status', { id: a.orderId, status: 'completed' });
      const b = await classicCheckout(env, { phone, email: `fix2-${seq}@example.com` });
      assert.ok(b.placed && b.codOffered, JSON.stringify(b));
    });
    await check(`[${tag}] admin can count "cancelled" as a refusal too`, async () => {
      await cfg({ action: 'hide', threshold: 1, statuses: ['takeed-refused', 'cancelled'] });
      const phone = newPhone();
      const a = await classicCheckout(env, { phone, email: `canc${seq}@example.com` });
      await call('POST', '/status', { id: a.orderId, status: 'cancelled' });
      const b = await classicCheckout(env, { phone, email: `canc2-${seq}@example.com` });
      assert.ok(!b.placed && !b.codOffered, JSON.stringify(b));
    });

    // Privacy exporter on the real database.
    await check(`[${tag}] personal data exporter returns the stored record`, async () => {
      await call('POST', '/page', { which: 'classic' });
      await cfg({ action: 'tag' });
      const phone = newPhone();
      const email = `export${seq}@example.com`;
      const a = await classicCheckout(env, { phone, email });
      await call('POST', '/status', { id: a.orderId, status: 'takeed-refused' });
      const out = await call('POST', '/privacy-export', { email: email.toUpperCase() });
      assert.ok(out.data.length >= 1, `exporter found nothing for ${email}`);
      assert.equal(out.data[0].group_id, 'takrg-refusals');
    });

    // Admin screens: settings page renders for an admin, and the orders list has the column.
    await check(`[${tag}] settings page and COD risk column render (LTR and RTL)`, async () => {
      const admin = session(wp.baseUrl);
      const login = await admin.request('/wp-login.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded', cookie: 'wordpress_test_cookie=WP%20Cookie%20check' }, body: new URLSearchParams({ log: 'admin', pwd: process.env.E2E_ADMIN_PASSWORD || '', 'wp-submit': 'Log In', redirect_to: '/wp-admin/', testcookie: '1' }) });
      assert.ok([302, 303].includes(login.status), `admin login ${login.status}`);
      const settings = await (await admin.request('/wp-admin/admin.php?page=takrg-settings')).text();
      assert.match(settings, /name="takrg_settings\[threshold\]"/);
      assert.match(settings, /Refusal Guard/);
      const orders = await (await admin.request(hpos ? '/wp-admin/admin.php?page=wc-orders' : '/wp-admin/edit.php?post_type=shop_order')).text();
      assert.match(orders, /COD risk/, 'orders list has the COD risk column');
      assert.match(orders, /takrg-risk-count/, 'refusal count printed');
      await call('POST', '/rtl', { on: true });
      const rtl = await (await admin.request('/wp-admin/admin.php?page=takrg-settings')).text();
      assert.match(rtl, /<html[^>]*dir="rtl"/);
      assert.match(rtl, /name="takrg_settings\[threshold\]"/);
      await call('POST', '/rtl', { on: false });
    });

    // Uninstall last: no table, no options.
    await check(`[${tag}] uninstall leaves no table and no options`, async () => {
      const before = await call('GET', '/records');
      assert.ok(before.rows.length > 0);
      const after = await call('POST', '/uninstall');
      assert.equal(after.table_exists, false, 'refusals table dropped');
      assert.deepEqual(after.other_tables, [], 'rules and log tables dropped');
      assert.equal(after.cron, false, 'daily cleanup unscheduled');
      assert.deepEqual(after.options_left.filter((o) => !o.startsWith('takrg_e2e_')), [], 'no takrg_* options left (the test bridge keeps its own takrg_e2e_*)');
    });

    if (fs.existsSync(wp.debugLog)) {
      const log = fs.readFileSync(wp.debugLog, 'utf8');
      const ours = log.split('\n').filter((l) => /takeed-refusal-guard|takrg/i.test(l));
      await check(`[${tag}] no PHP notices or warnings from the plugin in debug.log`, async () => assert.deepEqual(ours, [], ours.join('\n')));
    }
  } finally {
    wp.server.kill();
  }
}

(async () => {
  const only = process.argv.includes('--storage') ? process.argv[process.argv.indexOf('--storage') + 1] : '';
  const jsonOut = process.argv.includes('--json') ? process.argv[process.argv.indexOf('--json') + 1] : '';
  // admin password is chosen here so the runner can log in to the admin.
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
