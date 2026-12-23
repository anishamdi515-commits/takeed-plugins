'use strict';
// Real screenshots (1280 px wide) for the WordPress.org page, taken from a real WordPress with the plugin, after
// three days of checks against a mock web whose sites have believable names (written to /etc/hosts, answered on port 80).
//   node wp-link-checker/e2e/screenshots.js   -> wp-link-checker/.wordpress-org/screenshot-{1,2,3}.png
// Needs root (port 80 and /etc/hosts), Playwright with Chromium (require('playwright')), and what run.js needs.
// Captions (readme.txt): 1 The Broken tab, 2 The Blocked by site tab, 3 The Settings tab.

const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { provision } = require('../../e2e/wp/provision');
const { freePort } = require('./lib');

const OUT = path.join(__dirname, '..', '.wordpress-org');
const PLUGIN = path.join(__dirname, '..', 'takeed-link-checker');
const HOSTS_TAG = '# takelc-screenshots';

// host -> { ip, paths: { path: [status, headers, body] } }
const SITES = {
  'old-supplier.example': { ip: '127.0.0.71', paths: { '/products/blue-widget': [404], '/catalog/2023.pdf': [404] } },
  'garden-blog.example': { ip: '127.0.0.72', paths: { '/2019/spring-sale': [410], '/author/anna': [200] } },
  'partner-api.example': { ip: '127.0.0.73', paths: { '/v1/status': [500], '/docs/getting-started': [200] } },
  'press-agency.example': { ip: '127.0.0.74', paths: { '/kit/logo-pack.zip': [404], '/about': [200] } },
  'events-hub.example': { ip: '127.0.0.75', paths: { '/tickets/summer-fair-2025': [404] } },
  'shop-news.example': { ip: '127.0.0.76', paths: { '/articles/best-garden-tools': [403, { 'cf-mitigated': 'challenge', server: 'cloudflare' }, '<title>Just a moment...</title>'], '/articles/watering-guide': [200] } },
  'social-network.example': { ip: '127.0.0.77', paths: { '/company/anna-garden-shop': [429] } },
  'marketplace.example': { ip: '127.0.0.78', paths: { '/item/ceramic-pot-set': [503] } },
  'books-store.example': { ip: '127.0.0.79', paths: { '/dp/B000EXAMPLE': [403, {}, '<title>Robot Check</title>Type the characters you see in this image'] } },
  'members-area.example': { ip: '127.0.0.80', paths: { '/downloads/guide': [401] } },
};

function mock() {
  return new Promise((resolve, reject) => {
    const s = http.createServer((req, res) => {
      const site = SITES[(req.headers.host || '').split(':')[0]];
      const hit = site && site.paths[req.url.split('?')[0]];
      const [code, headers = {}, body = ''] = hit || [404];
      res.writeHead(code, { 'content-type': 'text/html', ...headers });
      res.end(req.method === 'HEAD' ? undefined : (code === 403 && body ? body : (code >= 400 && !body ? 'error' : 'ok')));
    });
    s.on('error', reject);
    s.listen(80, '0.0.0.0', () => resolve(s));
  });
}

const POSTS = [
  ['Spring collection', '<!-- wp:paragraph --><p>Our <a href="http://old-supplier.example/products/blue-widget">blue widget</a> is back, and the <a href="http://old-supplier.example/catalog/2023.pdf">2023 catalog (PDF)</a> lists every size.</p><!-- /wp:paragraph -->'],
  ['Gardening blog', '<p>Read the <a href="http://garden-blog.example/2019/spring-sale">spring sale story</a> by <a href="http://garden-blog.example/author/anna">Anna</a>.</p>'],
  ['Delivery and returns', '<!-- wp:paragraph --><p>Track parcels with the <a href="http://partner-api.example/v1/status">carrier status page</a>; the <a href="http://partner-api.example/docs/getting-started">API guide</a> explains the codes.</p><!-- /wp:paragraph -->'],
  ['Press kit', '<p>Download the <a href="http://press-agency.example/kit/logo-pack.zip">logo pack</a>. About the agency: <a href="http://press-agency.example/about">press-agency.example/about</a>.</p>'],
  ['Summer fair', '<!-- wp:paragraph --><p>Get your <a href="http://events-hub.example/tickets/summer-fair-2025">summer fair tickets</a> before they sell out.</p><!-- /wp:paragraph -->'],
  ['In the news', '<p>We were mentioned in <a href="http://shop-news.example/articles/best-garden-tools">the best garden tools</a> and <a href="http://shop-news.example/articles/watering-guide">a watering guide</a>.</p>'],
  ['Follow us', '<!-- wp:paragraph --><p>Find us on <a href="http://social-network.example/company/anna-garden-shop">our company page</a> and in the <a href="http://marketplace.example/item/ceramic-pot-set">marketplace</a>.</p><!-- /wp:paragraph -->'],
  ['Book corner', '<p>Our favourite <a href="http://books-store.example/dp/B000EXAMPLE">gardening book</a> and the <a href="http://members-area.example/downloads/guide">members guide</a>.</p>'],
];

(async () => {
  const { chromium } = require('playwright');
  const hosts = fs.readFileSync('/etc/hosts', 'utf8');
  fs.appendFileSync('/etc/hosts', Object.entries(SITES).map(([h, s]) => `${s.ip} ${h} ${HOSTS_TAG}\n`).join(''));
  const web = await mock();
  const password = 'shot-' + Math.random().toString(36).slice(2) + 'Aa1!';
  const sitePort = await freePort();
  const wp = await provision({ pluginDir: PLUGIN, port: sitePort, adminPassword: password, bridgeFile: path.join(__dirname, 'takelc-e2e-bridge.php'), bridgeName: 'takelc-e2e-bridge.php', log: () => {} });
  const call = async (method, route, body) => {
    const res = await fetch(`${wp.baseUrl}/?rest_route=/takelc-e2e/v1${route}`, { method, headers: { 'content-type': 'application/json', 'x-e2e-key': wp.key }, body: body ? JSON.stringify(body) : undefined });
    if (!res.ok) throw new Error(`${route} ${res.status} ${await res.text()}`);
    return res.json();
  };
  let browser;
  try {
    await call('POST', '/config', { mock_port: 80, site_port: sitePort });
    await call('POST', '/reset');
    await call('POST', '/option', { name: 'blogname', value: 'Anna Garden Shop' });
    for (const [title, content] of POSTS) await call('POST', '/post', { title, content });
    const drain = async () => { for (let i = 0; i < 20; i++) { const r = await call('POST', '/run', { batches: 3 }); if (r[r.length - 1].remaining === 0) return; } };
    await drain();
    await call('POST', '/advance', { hours: 30 });
    await drain();
    await call('POST', '/advance', { hours: 24 });
    await drain();
    const c = await call('GET', '/counts');
    console.log('counts', JSON.stringify(c));
    if (c.broken < 5 || c.blocked < 4) throw new Error(`not enough rows for the screenshots: ${JSON.stringify(c)}`);

    fs.mkdirSync(OUT, { recursive: true });
    browser = await chromium.launch();
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 1, locale: 'en-US' });
    const page = await ctx.newPage();
    await page.goto(`${wp.baseUrl}/wp-login.php`);
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', password);
    await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);
    const shot = async (tab, file, selector) => {
      await page.goto(`${wp.baseUrl}/wp-admin/tools.php?page=takeed-link-checker&tab=${tab}`);
      await page.addStyleTag({ content: '#wpfooter,#screen-meta-links,#wp-admin-bar-sqlite-db-integration,#wp-admin-bar-comments,#wp-admin-bar-new-content,#wp-admin-bar-woocommerce-site-visibility-badge,.woocommerce-site-visibility-badge,.notice-warning{display:none!important}' });
      if (selector) await page.waitForSelector(selector);
      await page.screenshot({ path: path.join(OUT, file), clip: { x: 0, y: 0, width: 1280, height: 900 } });
      console.log('wrote', file);
    };
    await shot('broken', 'screenshot-1.png', 'table.widefat tbody tr');
    await shot('blocked', 'screenshot-2.png', 'table.widefat tbody tr');
    await shot('settings', 'screenshot-3.png', '#takelc_frequency');
  } finally {
    if (browser) await browser.close();
    web.close();
    wp.server.kill();
    fs.writeFileSync('/etc/hosts', fs.readFileSync('/etc/hosts', 'utf8').split('\n').filter((l) => !l.includes(HOSTS_TAG)).join('\n'));
    void hosts;
  }
  process.exit(0);
})().catch((e) => { console.error(e); fs.writeFileSync('/etc/hosts', fs.readFileSync('/etc/hosts', 'utf8').split('\n').filter((l) => !l.includes(HOSTS_TAG)).join('\n')); process.exit(1); });
