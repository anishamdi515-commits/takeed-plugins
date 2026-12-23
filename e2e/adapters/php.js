'use strict';
// PHP targets, served by `php -S` (several workers, so concurrent webhooks are concurrent):
//   core      -> e2e/php/core-host: a minimal host built only from /core classes
//   wordpress -> e2e/php/wp-host:   the real wp-plugin on a mini WordPress/WooCommerce runtime
// State values and slot names are read from /core (OrderState, ReplyParser) by reflection.

const fs = require('node:fs');
const net = require('node:net');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync, spawn } = require('node:child_process');

const ROOT = path.join(__dirname, '..', '..');
const HOSTS = {
  core: { router: 'php/core-host/index.php', webhook: '/webhook' },
  wordpress: { router: 'php/wp-host/index.php', webhook: '/?rest_route=/cod-confirm/v1/webhook' },
};

const freePort = () => new Promise((resolve, reject) => {
  const s = net.createServer();
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
  s.on('error', reject);
});

function coreConstants(CORE, cls) {
  const code = `require ${JSON.stringify(path.join(CORE, 'autoload.php'))}; echo json_encode((new ReflectionClass('CodConfirm\\\\Core\\\\${cls}'))->getConstants());`;
  return JSON.parse(execFileSync('php', ['-r', code]).toString());
}

function create(kind) {
  const host = HOSTS[kind];
  const CORE = process.env.E2E_CORE_DIR || path.join(ROOT, 'core');
  const PLUGIN = process.env.E2E_WP_PLUGIN_DIR || path.join(ROOT, 'wp-plugin', 'takeed-cod-order-confirmation');
  let server;
  let base;
  let key;
  let stderr = '';
  let slots;

  const call = async (method, route, body) => {
    const res = await fetch(`${base}/__host${route}`, {
      method,
      headers: { 'content-type': 'application/json', 'x-e2e-key': key },
      body: body ? JSON.stringify(body) : undefined,
    });
    const text = await res.text();
    if (!res.ok) throw new Error(`${method} /__host${route} -> ${res.status} ${text.slice(0, 500)}`);
    try { return JSON.parse(text); } catch { throw new Error(`${method} /__host${route}: not JSON: ${text.slice(0, 1000)}`); }
  };

  return {
    name: kind,
    settleMs: 400,
    canSetStatus: true,
    sendsOnCancel: true,
    forwardsByMail: kind === 'wordpress', // order notes at once, e-mails batched (1 per order per hour)
    reminderDelayMinutes: 6 * 60, // reminder_hours = 6 (plugin default)
    knownGaps: {},

    async start(env, { log }) {
      try { execFileSync('php', ['-v']); } catch { return { skip: 'php CLI not available' }; }
      if (!execFileSync('php', ['-m']).toString().includes('curl')) return { skip: 'php curl extension missing' };
      for (const dir of kind === 'core' ? [CORE] : [CORE, PLUGIN]) if (!fs.existsSync(dir)) return { skip: `missing ${dir}` };

      const S = coreConstants(CORE, 'OrderState');
      const R = coreConstants(CORE, 'ReplyParser');
      this.states = { menu: S.PENDING, awaitingSlot: S.CONFIRMED, done: S.SLOT_CHOSEN, cancelled: S.CANCELLED, addressChange: S.ADDRESS_CHANGE, reminded: S.REMINDED, noReply: S.NO_REPLY };
      slots = { morning: R.MORNING, evening: R.EVENING };

      const runDir = path.join(__dirname, '..', '.run', kind);
      fs.rmSync(runDir, { recursive: true, force: true });
      fs.mkdirSync(runDir, { recursive: true });
      key = crypto.randomBytes(16).toString('hex');
      const port = await freePort();
      base = `http://127.0.0.1:${port}`;
      server = spawn('php', ['-S', `127.0.0.1:${port}`, path.join(__dirname, '..', host.router)], {
        env: {
          ...process.env,
          PHP_CLI_SERVER_WORKERS: process.env.E2E_PHP_WORKERS || '4',
          E2E_STATE: path.join(runDir, 'state.json'),
          E2E_KEY: key,
          COD_CORE_DIR: CORE,
          COD_WP_PLUGIN_DIR: PLUGIN,
        },
        stdio: ['ignore', 'ignore', 'pipe'],
      });
      server.stderr.on('data', (c) => { stderr = (stderr + c).slice(-20000); });
      const deadline = Date.now() + 10000;
      for (;;) {
        try { await call('GET', '/ping'); break; } catch { /* starting */ }
        if (server.exitCode !== null || Date.now() > deadline) throw new Error(`php -S did not start: ${stderr.slice(-2000)}`);
        await new Promise((r) => setTimeout(r, 100));
      }
      log(`${kind}: php -S on ${base}`);
      this.webhookUrl = base + host.webhook;
      await call('POST', '/configure', env);
      return null;
    },

    async stop() {
      if (!server) return;
      server.kill();
      const warnings = stderr.split('\n').filter((l) => /PHP (Warning|Fatal|Notice|Deprecated|Parse)/.test(l));
      if (warnings.length) console.log(`--- ${kind} PHP warnings ---\n${warnings.slice(-20).join('\n')}`);
    },

    slotValue: (slot) => slots[slot],
    async createOrder(o) {
      const r = await call('POST', '/order', o);
      if (!r.id) throw new Error(`order not created: ${JSON.stringify(r)}`);
      return r.id;
    },
    getOrder: (id) => call('GET', `/order?id=${encodeURIComponent(id)}`),
    sellerMails: () => call('GET', '/mail'),
    async verifyWebhook(query) {
      const sep = host.webhook.includes('?') ? '&' : '?';
      const res = await fetch(`${base}${host.webhook}${sep}${new URLSearchParams(query)}`);
      return { status: res.status, body: await res.text(), contentType: res.headers.get('content-type') };
    },
    advanceClock: (ms) => call('POST', '/clock', { advanceSeconds: Math.ceil(ms / 1000) }),
    runScheduler: () => call('POST', '/tick'),
    runDailySummary: kind === 'wordpress' ? () => call('POST', '/summary') : undefined,
  };
}

module.exports = { create };
