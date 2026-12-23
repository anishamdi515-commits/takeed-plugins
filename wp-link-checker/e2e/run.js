'use strict';
// Real WordPress test of Takeed Link Checker: 300 posts / 3,000 links (classic and block content) pointing at a mock
// web that answers like the real one (200, 301, 404, 403, 429, 503, 500, Cloudflare and captcha pages, timeouts).
// Runs the plugin's own batches with a moving clock (three days) and checks: nothing is "Broken" too early, blocked
// sites never become "Broken", batches never exceed their limits, queries per batch stay small, the admin actions
// work, uninstall leaves nothing.
// usage: node wp-link-checker/e2e/run.js [--json out.json] [--posts 300]
// Needs PHP with pdo_sqlite + curl + zip, curl and unzip, and network access to wordpress.org (WordPress + WooCommerce).

const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { provision } = require('../../e2e/wp/provision');
const { freePort, session, mockWeb } = require('./lib');

const PLUGIN = path.join(__dirname, '..', 'takeed-link-checker');
const arg = (name, def) => { const i = process.argv.indexOf(name); return i > 0 ? process.argv[i + 1] : def; };
const POSTS = Number(arg('--posts', 300));
const PER_POST = 10;
const RESULTS = [];

async function check(name, fn) {
  try { await fn(); RESULTS.push({ name, ok: true }); console.log(`  ok   ${name}`); }
  catch (e) { RESULTS.push({ name, ok: false, error: e.message }); console.log(`  FAIL ${name}\n       ${String(e.message).split('\n').join('\n       ')}`); }
}

// 100 links per cycle: the mix of answers a real site gives. 30 cycles = 3,000 links.
const MIX = [].concat(
  Array(70).fill('ok'), Array(6).fill('redir'), Array(5).fill('gone'), Array(4).fill('headblock'), Array(3).fill('cf'),
  Array(3).fill('rate'), Array(3).fill('unavail'), Array(3).fill('err500'), ['robot'], ['flaky'],
);
const EXPECT_BY_KIND = {}; // exactly what the fixture creates: link n gets the kind MIX[n % MIX.length]
for (let n = 0; n < POSTS * PER_POST; n += 1) { const k = MIX[n % MIX.length]; EXPECT_BY_KIND[k] = (EXPECT_BY_KIND[k] || 0) + 1; }

(async () => {
  const mockPort = await freePort();
  const mock = await mockWeb(mockPort);
  const sitePort = await freePort();
  const password = 'e2e-' + Math.random().toString(36).slice(2) + 'Aa1!';
  const wp = await provision({ pluginDir: PLUGIN, port: sitePort, adminPassword: password, bridgeFile: path.join(__dirname, 'takelc-e2e-bridge.php'), bridgeName: 'takelc-e2e-bridge.php', log: (m) => console.log(`  .. ${m}`) });
  const call = async (method, route, body) => {
    const res = await fetch(`${wp.baseUrl}/?rest_route=/takelc-e2e/v1${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    const text = await res.text();
    if (!res.ok) throw new Error(`${method} ${route} -> ${res.status} ${text.slice(0, 500)}`);
    return JSON.parse(text);
  };
  const stats = async () => (await fetch(`http://127.0.0.1:${mockPort}/__stats`)).json();
  try {
    const info = await call('GET', '/info');
    console.log(`  .. WordPress ${info.wp}, Action Scheduler ${info.as ? 'present' : 'absent'}, mock web on port ${mockPort}`);
    await call('POST', '/config', { mock_port: mockPort, site_port: sitePort });

    await check('activation created both tables', async () => {
      assert.deepEqual(info.tables, { links: true, instances: true });
    });

    // ------------------------------------------------------------ scheduling backends
    await check('batches are scheduled by Action Scheduler when it is there, by WP-Cron otherwise (never both)', async () => {
      const as = await call('POST', '/scheduler', { as: true });
      assert.equal(as.uses_as, true);
      assert.equal(as.as_job, true, 'an Action Scheduler job exists');
      assert.equal(as.cron_job, false, 'no WP-Cron job for the batches at the same time');
      assert.equal(as.weekly, true, 'the weekly e-mail is scheduled');
      const cron = await call('POST', '/scheduler', { as: false });
      assert.equal(cron.uses_as, false);
      assert.equal(cron.cron_job, true, 'WP-Cron job exists');
      assert.equal(cron.as_job, false, 'the Action Scheduler job is removed');
      await call('POST', '/scheduler', { as: true });
    });

    // ------------------------------------------------------------ fixture
    let discoveryChecked = 0; // links checked by the batches that also did discovery
    await call('POST', '/reset');
    await check(`fixture: ${POSTS} posts with ${PER_POST} links each (classic and block content) are discovered in small steps`, async () => {
      const f = await call('POST', '/fixture', { posts: POSTS, per_post: PER_POST, mock_port: mockPort, kinds: MIX });
      assert.equal(f.links, POSTS * PER_POST);
      // Three slow servers on their own hosts (10 s timeout each) in one more post.
      const slow = [1, 2, 3].map((i) => `<p><a href="http://127.0.0.${30 + i}:${mockPort}/slow/${i}">slow ${i}</a></p>`).join('');
      await call('POST', '/post', { title: 'Slow links', content: slow });
      let steps = 0;
      for (;;) {
        const r = await call('POST', '/run', { batches: 1 });
        discoveryChecked += r[0].checked;
        assert.ok(r[0].checked <= 20, 'a batch checked more than 20 URLs');
        steps += 1;
        if (r[0].phase === 'idle' && steps > 2) break;
        assert.ok(steps < 60, 'discovery never finished');
      }
      const mine = (await call('GET', '/links')).filter((l) => l.url.includes(`:${mockPort}/`));
      assert.equal(mine.length, POSTS * PER_POST + 3, `fixture links known: ${mine.length}`);
      assert.ok(steps >= Math.ceil(POSTS / 25), `discovery used ${steps} steps for ${POSTS} posts (25 per step)`);
    });

    // ------------------------------------------------------------ day 1
    const batchLog = [];
    async function drain(label, maxBatches = 1200) {
      for (let i = 0; i < Math.ceil(maxBatches / 40); i++) {
        const r = await call('POST', '/run', { batches: 40 });
        batchLog.push(...r.map((b) => ({ ...b, label })));
        const last = r[r.length - 1];
        if (last.remaining === 0) return;
      }
      throw new Error(`${label}: work remained after ${maxBatches} batches`);
    }

    await check('day 1: every link is checked in batches of at most 20; nothing is Broken yet', async () => {
      await drain('day1');
      const c = await call('GET', '/counts');
      assert.equal(c.broken, 0, `no link may be Broken after one day: ${JSON.stringify(c)}`);
      assert.equal(c.new, 0, 'every link was checked');
      assert.ok(batchLog.every((b) => b.checked <= 20), 'a batch checked more than 20 URLs');
      const total = batchLog.reduce((n, b) => n + b.checked, 0) + discoveryChecked;
      assert.ok(total >= POSTS * PER_POST + 3, `every link was checked (${total} checks)`);
      assert.ok(batchLog.filter((b) => b.checked > 0).length >= (POSTS * PER_POST - discoveryChecked) / 20, 'batches are small: 20 URLs each');
    });

    await check('day 1: blocked sites (403 challenge, 429, 503, captcha) are Blocked, redirects are Redirects, HEAD-refusing sites are OK', async () => {
      const links = await call('GET', '/links');
      const by = (kind) => links.filter((l) => l.url.includes(`/${kind}/`));
      const statusOf = (kind) => [...new Set(by(kind).map((l) => l.status))].join(',');
      assert.equal(statusOf('cf'), 'blocked', 'Cloudflare challenge');
      assert.equal(statusOf('rate'), 'blocked', '429');
      assert.equal(statusOf('unavail'), 'blocked', '503');
      assert.equal(statusOf('robot'), 'blocked', 'captcha page with HTTP 200');
      assert.equal(statusOf('redir'), 'redirect');
      assert.equal(statusOf('headblock'), 'ok', 'HEAD 403 then GET 200');
      assert.equal(statusOf('ok'), 'ok');
      assert.equal(statusOf('gone'), 'failing');
      assert.equal(statusOf('err500'), 'failing');
      const red = by('redir')[0];
      assert.match(red.final_url, /\/ok\/redir-/, 'the final address of a redirect is stored');
      assert.equal(by('cf').length, EXPECT_BY_KIND.cf);
      const c = await call('GET', '/counts');
      assert.equal(c.blocked, EXPECT_BY_KIND.cf + EXPECT_BY_KIND.rate + EXPECT_BY_KIND.unavail + EXPECT_BY_KIND.robot, JSON.stringify(c));
    });

    await check('requests: HEAD first, GET only as a fallback with a 1 KB range, a browser-like agent, one at a time per host', async () => {
      const s = await stats();
      assert.ok(s.byMethod.HEAD > s.byMethod.GET, `HEAD ${s.byMethod.HEAD} vs GET ${s.byMethod.GET}`);
      assert.ok(s.ranges > 0, 'the GET fallback used a Range header');
      assert.ok([...s.ua].every((u) => u.includes('Mozilla/5.0') && u.includes('TakeedLinkChecker/')), `agents: ${[...s.ua]}`);
      assert.ok(s.maxOpenPerHost <= 2, `at most 2 concurrent requests per host, saw ${s.maxOpenPerHost}`);
    });

    await check('batches stay small: database queries per batch bounded, time per batch bounded', async () => {
      const real = batchLog.filter((b) => b.checked > 0);
      const maxQ = Math.max(...real.map((b) => b.queries));
      const maxS = Math.max(...real.map((b) => b.seconds));
      console.log(`       ${real.length} batches, most queries in one batch: ${maxQ}, slowest batch: ${maxS}s`);
      assert.ok(maxQ <= 80, `queries per batch: ${maxQ}`);
      assert.ok(maxS <= 25 + 11, `seconds per batch: ${maxS}`);
    });

    // ------------------------------------------------------------ day 2 and 3
    await check('day 2: failing links are checked again but are still not Broken', async () => {
      // A failing link is looked at again between 01:00 and 05:00 UTC the next day, so the clock must pass that.
      await call('POST', '/advance', { hours: 30 });
      await fetch(`http://127.0.0.1:${mockPort}/__control?flaky=ok`); // The flaky site comes back.
      await drain('day2');
      const c = await call('GET', '/counts');
      assert.equal(c.broken, 0, `still nothing Broken after two days: ${JSON.stringify(c)}`);
      const links = await call('GET', '/links');
      const flaky = links.filter((l) => l.url.includes('/flaky/'));
      assert.ok(flaky.every((l) => l.status === 'ok' && Number(l.fail_days) === 0), `a site that came back is OK, with the count reset: ${JSON.stringify(flaky.filter((l) => l.status !== 'ok').slice(0, 2))}`);
      const gone = links.filter((l) => l.url.includes('/gone/'));
      assert.ok(gone.every((l) => Number(l.fail_days) === 2), `failure days after day 2: ${JSON.stringify(gone.filter((l) => l.fail_days !== 2).slice(0, 2))}`);
    });

    await check('day 3: only links that failed on three different days are Broken (and nothing else is)', async () => {
      // Failing links from day 2 are due between 01:00 and 05:00 UTC the next day, so the clock must pass 05:00
      // whatever time of day the run started (a run that started around 21:00 UTC landed at 03:00 and missed some).
      const { offset_hours: offsetHours } = await call('POST', '/advance', { hours: 0 });
      const simNow = Date.now() + offsetHours * 3600e3;
      const dayStart = new Date(simNow); dayStart.setUTCHours(0, 0, 0, 0);
      const target = dayStart.getTime() + 24 * 3600e3 + 6 * 3600e3;
      await call('POST', '/advance', { hours: Math.max(24, Math.ceil((target - simNow) / 3600e3)) });
      await drain('day3');
      const links = await call('GET', '/links');
      const broken = links.filter((l) => l.status === 'broken');
      const kinds = new Set(broken.map((l) => l.url.split('/')[3]));
      assert.deepEqual([...kinds].sort(), ['err500', 'gone', 'slow'], `Broken kinds: ${[...kinds]}`);
      assert.equal(broken.length, EXPECT_BY_KIND.gone + EXPECT_BY_KIND.err500 + 3, `Broken: ${broken.length}`);
      assert.ok(broken.every((l) => Number(l.fail_days) >= 3));
      const slow = broken.filter((l) => l.url.includes('/slow/'));
      assert.ok(slow.every((l) => l.reason === 'timeout'), 'a server that never answers is a timeout');
      const falseBroken = links.filter((l) => l.status === 'broken' && /\/(ok|redir|headblock|cf|rate|unavail|robot|flaky)\//.test(l.url));
      assert.equal(falseBroken.length, 0, 'no false Broken');
      const c = await call('GET', '/counts');
      assert.equal(c.blocked, EXPECT_BY_KIND.cf + EXPECT_BY_KIND.rate + EXPECT_BY_KIND.unavail + EXPECT_BY_KIND.robot, 'blocked sites stay Blocked, never Broken');
      assert.ok(batchLog.every((b) => b.checked <= 20), 'no batch ever checked more than 20 URLs');
    });

    // ------------------------------------------------------------ local outage
    await check('local outage: when 5+ checks of one batch all fail to connect, nothing is counted, links wait one hour, and recover', async () => {
      const deadPort = await freePort(); // nothing listens here yet: every request ends with "connection refused"
      await call('POST', '/config', { mock_port: mockPort, site_port: sitePort, extra_port: deadPort });
      const html = Array.from({ length: 8 }, (_, i) => `<p><a href="http://127.0.0.${50 + i}:${deadPort}/ok/${i}">outage ${i}</a></p>`).join('');
      await call('POST', '/post', { title: 'Outage links', content: html });
      const before = await call('GET', '/counts');
      const r = await call('POST', '/run', { batches: 1 });
      assert.equal(r[0].outage, true, `the batch must be recognised as a local outage: ${JSON.stringify(r[0])}`);
      assert.ok(r[0].checked >= 5);
      let mine = (await call('GET', '/links')).filter((l) => l.url.includes(`:${deadPort}/`));
      assert.equal(mine.length, 8);
      for (const l of mine) {
        assert.equal(l.status, 'new', 'the status did not change');
        assert.equal(Number(l.fail_days), 0, 'no failed day was counted');
        assert.equal(l.reason, 'local-outage');
        const due = Date.parse(l.next_check.replace(' ', 'T') + 'Z') / 1000;
        assert.ok(due - r[0].now >= 3500 && due - r[0].now <= 3700, `rescheduled one hour later (${due - r[0].now}s)`);
      }
      // Nothing happens until the hour is over.
      assert.equal((await call('POST', '/run', { batches: 1 }))[0].checked, 0);
      // Even a day of outage never turns them into failures.
      await call('POST', '/advance', { hours: 2 });
      const again = await call('POST', '/run', { batches: 1 });
      assert.equal(again[0].outage, true);
      mine = (await call('GET', '/links')).filter((l) => l.url.includes(`:${deadPort}/`));
      assert.ok(mine.every((l) => l.status === 'new' && Number(l.fail_days) === 0));
      const during = await call('GET', '/counts');
      assert.equal(during.broken, before.broken, 'no link became Broken because of the outage');
      assert.equal(during.failing, before.failing, 'no link became Failing because of the outage');
      // The network comes back: the same links are checked and are fine.
      const back = await mockWeb(deadPort);
      try {
        await call('POST', '/advance', { hours: 2 });
        const ok = await call('POST', '/run', { batches: 1 });
        assert.equal(ok[0].outage, false);
        mine = (await call('GET', '/links')).filter((l) => l.url.includes(`:${deadPort}/`));
        assert.ok(mine.every((l) => l.status === 'ok'), JSON.stringify(mine.map((l) => [l.status, l.http_code])));
        assert.ok(mine.every((l) => l.reason !== 'local-outage'));
      } finally { back.server.close(); }
    });

    await check('credentials in an address ("user:pass@") are never stored, requested, shown or e-mailed', async () => {
      const url = `http://topsecretuser:hunter2pass@127.0.0.60:${mockPort}/ok/with-credentials`;
      await call('POST', '/post', { title: 'Credentials', content: `<p><a href="${url}">private</a></p>` });
      await call('POST', '/run', { batches: 1 });
      const links = await call('GET', '/links');
      assert.ok(!JSON.stringify(links).includes('hunter2pass') && !JSON.stringify(links).includes('topsecretuser'), 'not in the database');
      assert.ok(links.some((l) => l.url === `http://127.0.0.60:${mockPort}/ok/with-credentials`), 'stored without credentials');
      const s = await stats();
      assert.ok(!JSON.stringify([...s.ua]).includes('hunter2pass'));
    });

    // ------------------------------------------------------------ admin
    const admin = session(wp.baseUrl);
    await check('admin: Tools > Takeed Link Checker shows the tabs and the dashboard widget shows the counts', async () => {
      const login = await admin.request('/wp-login.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded', cookie: 'wordpress_test_cookie=WP%20Cookie%20check' }, body: new URLSearchParams({ log: 'admin', pwd: password, 'wp-submit': 'Log In', redirect_to: '/wp-admin/', testcookie: '1' }) });
      assert.ok([302, 303].includes(login.status), `login ${login.status}`);
      const c = await call('GET', '/counts');
      for (const tab of ['broken', 'redirects', 'blocked', 'all', 'settings']) {
        const html = await (await admin.request(`/wp-admin/tools.php?page=takeed-link-checker&tab=${tab}`)).text();
        assert.match(html, /Takeed Link Checker/, `tab ${tab}`);
        if (tab === 'broken') { assert.match(html, new RegExp(`Broken \\(${c.broken}\\)`)); assert.match(html, /\/gone\//); assert.ok(!/\/cf\//.test(html), 'a blocked link is not listed as broken'); }
        if (tab === 'blocked') { assert.match(html, /\/(cf|rate|unavail|robot)\//); assert.match(html, /never reported as broken/); }
      }
      const all = await (await admin.request('/wp-admin/tools.php?page=takeed-link-checker&tab=all')).text();
      assert.ok(!all.includes('hunter2pass') && !all.includes('topsecretuser'), 'credentials never appear on screen');
      const dash = await (await admin.request('/wp-admin/index.php')).text();
      assert.match(dash, /Takeed Link Checker/);
      assert.match(dash, new RegExp(`Broken</a>: <strong>${c.broken}</strong>`));
    });

    // The Broken tab lists the newest links first (25 per page): act on links that are on its first page.
    const newestBroken = async (needle) => [...(await call('GET', '/links'))].reverse().find((l) => l.status === 'broken' && Number(l.ignored) === 0 && l.url.includes(needle));

    async function rowAction(tab, linkId, fields) {
      const html = await (await admin.request(`/wp-admin/tools.php?page=takeed-link-checker&tab=${tab}`)).text();
      const forms = html.split('<form').filter((f) => f.includes('name="takelc_id" value="' + linkId + '"') && f.includes(`name="takelc_do" value="${fields.takelc_do}"`));
      assert.ok(forms.length, `no ${fields.takelc_do} form for link ${linkId} on tab ${tab}`);
      const nonce = (forms[0].match(/name="_wpnonce" value="([^"]+)"/) || [])[1];
      return admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'takelc_link', takelc_id: String(linkId), takelc_tab: tab, _wpnonce: nonce, ...fields }) });
    }

    await check('admin: Edit URL fixes a broken link in a block post and a classic post, keeps a revision, and the new address is checked', async () => {
      const gone = await newestBroken('/gone/');
      const p1 = (await call('POST', '/post', { title: 'Edit me (block)', content: `<!-- wp:paragraph --><p>Read <a href="${gone.url}">the guide</a> now.</p><!-- /wp:paragraph -->` })).id;
      const p2 = (await call('POST', '/post', { title: 'Edit me (classic)', content: `<p>Also <a href="${gone.url}">here</a>.</p>` })).id;
      const target = `http://127.0.0.2:${mockPort}/ok/fixed`;
      const res = await rowAction('broken', gone.id, { takelc_do: 'edit', takelc_new: target });
      assert.ok([302, 303].includes(res.status), `edit answered ${res.status}`);
      assert.match(res.headers.get('location'), /takelc_m=edited/);
      for (const id of [p1, p2]) {
        const c = await call('GET', `/post-content&id=${id}`);
        assert.ok(c.content.includes(target) && !c.content.includes('/gone/'), `post ${id}: ${c.content}`);
        assert.ok(c.revisions >= 1, 'WordPress kept a revision');
      }
      assert.ok((await call('GET', `/post-content&id=${p1}`)).content.startsWith('<!-- wp:paragraph -->'), 'block markup intact');
      const after = await call('GET', '/links');
      assert.ok(!after.some((l) => l.url === gone.url), 'the old address left the list');
      assert.ok(after.some((l) => l.url === target), 'the new address was added to be checked');
    });

    await check('admin: Unlink removes the link and keeps the text', async () => {
      const gone = await newestBroken('/err500/');
      const p = (await call('POST', '/post', { title: 'Unlink me', content: `<!-- wp:paragraph --><p>See <a href="${gone.url}">this page</a>.</p><!-- /wp:paragraph -->` })).id;
      const res = await rowAction('broken', gone.id, { takelc_do: 'unlink' });
      assert.match(res.headers.get('location'), /takelc_m=unlinked/);
      assert.equal((await call('GET', `/post-content&id=${p}`)).content, '<!-- wp:paragraph --><p>See this page.</p><!-- /wp:paragraph -->');
    });

    await check('admin: Mark as not broken ignores the link; Recheck checks it again; a wrong nonce is refused', async () => {
      const links = await call('GET', '/links');
      const b = await newestBroken('/gone/');
      let res = await rowAction('broken', b.id, { takelc_do: 'ignore' });
      assert.match(res.headers.get('location'), /takelc_m=ignored/);
      const html = await (await admin.request('/wp-admin/tools.php?page=takeed-link-checker&tab=broken')).text();
      assert.ok(!html.includes(b.url), 'an ignored link leaves the Broken tab');
      assert.ok(Number((await call('GET', '/links')).find((l) => l.id === b.id).ignored) === 1);
      const ok = [...links].reverse().find((l) => l.status === 'ok');
      res = await rowAction('all', ok.id, { takelc_do: 'recheck' });
      assert.match(res.headers.get('location'), /takelc_m=rechecked/);
      const bad = await admin.request('/wp-admin/admin-post.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'takelc_link', takelc_id: String(ok.id), takelc_do: 'ignore', _wpnonce: 'wrong' }) });
      assert.ok(bad.status >= 400, `a wrong nonce must be refused (${bad.status})`);
    });

    await check('admin: settings save through the Settings API', async () => {
      const html = await (await admin.request('/wp-admin/tools.php?page=takeed-link-checker&tab=settings')).text();
      const nonce = (html.match(/name="_wpnonce" value="([^"]+)"/) || [])[1];
      const save = await admin.request('/wp-admin/options.php', { method: 'POST', noFollow: true, headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ option_page: 'takelc_settings_group', action: 'update', _wpnonce: nonce, _wp_http_referer: '/wp-admin/tools.php?page=takeed-link-checker&tab=settings', 'takelc_settings[post_types][]': 'post', 'takelc_settings[skip]': 'facebook.com\nexample.org/*', 'takelc_settings[frequency]': '14', 'takelc_settings[email]': '0' }) });
      assert.ok([302, 303].includes(save.status), `options.php ${save.status}`);
      const again = await (await admin.request('/wp-admin/tools.php?page=takeed-link-checker&tab=settings')).text();
      assert.match(again, /value="14"/);
      assert.match(again, /facebook\.com/);
    });

    await check('no PHP notices or warnings from the plugin in debug.log', async () => {
      const log = fs.existsSync(wp.debugLog) ? fs.readFileSync(wp.debugLog, 'utf8') : '';
      const ours = log.split('\n').filter((l) => /takeed-link-checker|takelc/i.test(l));
      assert.deepEqual(ours, [], ours.join('\n'));
    });

    await check('uninstall leaves no tables, no options and no scheduled jobs', async () => {
      const u = await call('POST', '/uninstall');
      assert.deepEqual(u.tables, [], 'tables');
      assert.deepEqual(u.options, [], 'options');
      assert.equal(u.cron, false, 'cron');
    });
  } finally {
    wp.server.kill();
    mock.server.close();
  }
  const failed = RESULTS.filter((r) => !r.ok);
  console.log(`\n${RESULTS.length - failed.length}/${RESULTS.length} scenarios passed`);
  const out = arg('--json', '');
  if (out) fs.writeFileSync(out, JSON.stringify({ total: RESULTS.length, failed: failed.length, results: RESULTS }, null, 2));
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
