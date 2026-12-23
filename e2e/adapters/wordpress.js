'use strict';
// wordpress-real target (opt-in): real WordPress + WooCommerce on SQLite behind
// `php -S` (wp/provision.js, downloads from wordpress.org), with the real
// wp-plugin symlinked in and the test-only bridge mu-plugin (wp/cod-e2e-bridge.php).
// Same scenarios and adapter interface as adapters/php.js.
// create({ hpos: true }) runs WooCommerce on HPOS (custom order tables, sync off) instead of posts.

const fs = require('node:fs');
const net = require('node:net');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { provision } = require('../wp/provision');

const ROOT = path.join(__dirname, '..', '..');
const WEBHOOK_ROUTE = '/cod-confirm/v1/webhook';

const freePort = () => new Promise((resolve, reject) => {
  const s = net.createServer();
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
  s.on('error', reject);
});

function coreConstants(core, cls) {
  const code = `require ${JSON.stringify(path.join(core, 'autoload.php'))}; echo json_encode((new ReflectionClass('CodConfirm\\\\Core\\\\${cls}'))->getConstants());`;
  return JSON.parse(execFileSync('php', ['-r', code]).toString());
}

function create({ hpos = false } = {}) {
  let wp;
  let slots;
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

  return {
    name: hpos ? 'wordpress-real-hpos' : 'wordpress-real',
    settleMs: 500,
    canSetStatus: true,
    sendsOnCancel: true,
    forwardsByMail: true,
    reminderDelayMinutes: 6 * 60,
    knownGaps: {},

    async start(env, { log }) {
      try { execFileSync('php', ['-v']); } catch { return { skip: 'php CLI not available' }; }
      const mods = execFileSync('php', ['-m']).toString();
      for (const ext of ['pdo_sqlite', 'curl']) if (!mods.includes(ext)) return { skip: `php extension ${ext} missing` };
      const core = process.env.E2E_CORE_DIR || path.join(ROOT, 'core');
      const plugin = process.env.E2E_WP_PLUGIN_DIR || path.join(ROOT, 'wp-plugin', 'takeed-cod-order-confirmation');
      if (!fs.existsSync(plugin)) return { skip: `missing ${plugin}` };

      const S = coreConstants(core, 'OrderState');
      const R = coreConstants(core, 'ReplyParser');
      this.states = { menu: S.PENDING, awaitingSlot: S.CONFIRMED, done: S.SLOT_CHOSEN, cancelled: S.CANCELLED, addressChange: S.ADDRESS_CHANGE, reminded: S.REMINDED, noReply: S.NO_REPLY };
      slots = { morning: R.MORNING, evening: R.EVENING };

      wp = await provision({ pluginDir: path.resolve(plugin), port: await freePort(), hpos, log });
      const store = await call('GET', '/cod-e2e/v1/store');
      if (store.hpos !== hpos || store.sync !== 'no') throw new Error(`WooCommerce order storage is ${JSON.stringify(store)}, expected hpos=${hpos} with sync off`);
      log(`wp: order storage ${hpos ? 'HPOS' : 'classic posts'} confirmed, sync off`);
      this.webhookUrl = `${wp.baseUrl}/?rest_route=${WEBHOOK_ROUTE}`;
      await call('POST', '/cod-e2e/v1/configure', env);
      return null;
    },
    async stop() {
      if (!wp) return;
      if (process.env.E2E_WP_KEEP === '1') { console.log(`WordPress left running at ${wp.baseUrl} (pid ${wp.server.pid})`); return; }
      wp.server.kill();
      if (fs.existsSync(wp.debugLog)) {
        const tail = fs.readFileSync(wp.debugLog, 'utf8').trim().split('\n').slice(-30).join('\n');
        if (tail) console.log(`--- wp-content/debug.log (tail) ---\n${tail}`);
      }
    },

    slotValue: (slot) => slots[slot],
    async createOrder(order) { return (await call('POST', '/cod-e2e/v1/order', order)).id; },
    getOrder: (id) => call('GET', `/cod-e2e/v1/order/${encodeURIComponent(id)}`),
    sellerMails: () => call('GET', '/cod-e2e/v1/mail'),
    async verifyWebhook(query) {
      const res = await fetch(`${wp.baseUrl}/?rest_route=${WEBHOOK_ROUTE}&${new URLSearchParams(query)}`);
      return { status: res.status, body: await res.text(), contentType: res.headers.get('content-type') };
    },
    advanceClock: (ms) => call('POST', '/cod-e2e/v1/clock', { advanceSeconds: Math.ceil(ms / 1000) }),
    runScheduler: () => call('POST', '/cod-e2e/v1/scheduler'),
    runDailySummary: () => call('POST', '/cod-e2e/v1/summary'),
  };
}

module.exports = { create };
