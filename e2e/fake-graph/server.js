'use strict';
// Fake Meta Graph API (WhatsApp Cloud API subset).
//
// - POST /:version/:phoneNumberId/messages   records outbound messages, validates
//   them the way the real API does (auth, phone id, interactive limits) and
//   returns a real-looking `wamid`.
// - Tracks the 24h customer-service window per customer and records a policy
//   violation when a free-form (non-template) message is sent outside it.
// - Posts signed (or deliberately badly signed) webhooks to the target.
// - Control endpoints under /__e2e/ for manual use (see README).

const http = require('node:http');
const crypto = require('node:crypto');
const { sign } = require('./payloads');

const WINDOW_MS = 24 * 60 * 60 * 1000;

class FakeGraph {
  constructor(opts = {}) {
    this.accessToken = opts.accessToken || 'E2E_ACCESS_TOKEN';
    this.phoneNumberId = opts.phoneNumberId || '100000000000001';
    this.appSecret = opts.appSecret || 'e2e_app_secret';
    this.port = opts.port || 0;
    this.host = opts.host || '127.0.0.1';
    this.log = opts.log || (() => {});
    this.webhookTarget = null; // URL string or async (rawBody, headers) => {status, body}
    this.reset();
  }

  reset() {
    this.messages = [];      // accepted outbound messages
    this.rejected = [];      // outbound calls answered with a Graph error
    this.violations = [];    // policy violations (24h window)
    this.webhooks = [];      // webhooks we delivered
    this.lastInbound = new Map(); // customer wa_id -> ms of last inbound message
    this.failNext = [];      // queued injected errors
    this.seq = 0;
  }

  async start() {
    this.server = http.createServer((req, res) => this._handle(req, res));
    await new Promise((resolve) => this.server.listen(this.port, this.host, resolve));
    const { port } = this.server.address();
    this.port = port;
    this.baseUrl = `http://${this.host}:${port}`;
    return this;
  }

  async stop() {
    if (!this.server) return;
    this.server.closeAllConnections?.();
    await new Promise((resolve) => this.server.close(resolve));
    this.server = null;
  }

  setWebhookTarget(target) { this.webhookTarget = target; }

  messagesTo(phone) { return this.messages.filter((m) => m.to === normalize(phone)); }

  async waitForMessages(count, { to, timeout = 5000 } = {}) {
    const deadline = Date.now() + timeout;
    for (;;) {
      const list = to ? this.messagesTo(to) : this.messages;
      if (list.length >= count) return list;
      if (Date.now() > deadline) {
        const err = new Error(`timed out waiting for ${count} message(s)${to ? ` to ${to}` : ''}; got ${list.length}`);
        err.messages = list;
        throw err;
      }
      await new Promise((r) => setTimeout(r, 25));
    }
  }

  // Deliver a webhook to the target. signature: 'valid' | 'invalid' | 'missing' | 'tampered'.
  async sendWebhook(payload, { signature = 'valid', rawBody } = {}) {
    if (!this.webhookTarget) throw new Error('no webhook target configured');
    const body = rawBody ?? JSON.stringify(payload);
    const headers = { 'content-type': 'application/json', 'user-agent': 'facebookexternalua' };
    let sent = body;
    if (signature === 'valid') headers['x-hub-signature-256'] = sign(body, this.appSecret);
    if (signature === 'invalid') headers['x-hub-signature-256'] = sign(body, 'not-the-app-secret');
    if (signature === 'tampered') {
      headers['x-hub-signature-256'] = sign(body, this.appSecret);
      sent = body.replace(/}$/, ',"tampered":true}'); // body changed after signing
    }
    if (signature === 'valid') this._noteInbound(payload ?? safeJson(body));

    let result;
    if (typeof this.webhookTarget === 'function') {
      result = await this.webhookTarget(sent, headers);
    } else {
      const res = await fetch(this.webhookTarget, { method: 'POST', headers, body: sent });
      result = { status: res.status, body: await res.text() };
    }
    this.webhooks.push({ signature, rawBody: sent, status: result.status, at: Date.now() });
    return result;
  }

  _noteInbound(payload) {
    for (const entry of payload?.entry || []) {
      for (const change of entry.changes || []) {
        for (const msg of change.value?.messages || []) this.lastInbound.set(normalize(msg.from), Date.now());
      }
    }
  }

  async _handle(req, res) {
    const url = new URL(req.url, this.baseUrl);
    const raw = await readBody(req);
    const send = (status, obj) => {
      res.writeHead(status, { 'content-type': 'application/json' });
      res.end(JSON.stringify(obj));
    };
    try {
      if (url.pathname.startsWith('/__e2e/')) return this._control(req, url, raw, send);
      const m = url.pathname.match(/^\/(v\d+\.\d+)\/([^/]+)\/messages$/);
      if (m && req.method === 'POST') return this._messages(req, m[1], m[2], raw, send);
      return send(404, graphError(100, 'Unknown path components', 'OAuthException'));
    } catch (e) {
      this.log(`fake-graph error: ${e.stack}`);
      return send(500, graphError(1, String(e.message), 'OAuthException'));
    }
  }

  _messages(req, version, phoneNumberId, raw, send) {
    const r = this.processSend({ version, phoneNumberId, authorization: req.headers.authorization, rawBody: raw });
    return send(r.status, r.json);
  }

  // One outbound send, shared by the HTTP route and by in-process callers that
  // must be synchronous (the Apps Script UrlFetchApp stand-in).
  processSend({ version, phoneNumberId, authorization, rawBody }) {
    const reject = (status, err, body) => {
      this.rejected.push({ status, error: err.error, body, at: Date.now() });
      this.log(`fake-graph rejected: ${err.error.message}`);
      return { status, json: err };
    };
    if ((authorization || '') !== `Bearer ${this.accessToken}`) {
      return reject(401, graphError(190, 'Invalid OAuth access token - Cannot parse access token', 'OAuthException'), rawBody);
    }
    if (phoneNumberId !== this.phoneNumberId) {
      return reject(400, graphError(100, `Unsupported post request. Object with ID '${phoneNumberId}' does not exist`, 'GraphMethodException', 33), rawBody);
    }
    const body = safeJson(rawBody);
    if (!body) return reject(400, graphError(100, 'Invalid JSON payload', 'OAuthException'), rawBody);
    const problem = validateMessage(body);
    if (problem) return reject(400, graphError(100, `(#100) ${problem}`, 'OAuthException'), body);
    if (this.failNext.length) {
      const f = this.failNext.shift();
      return reject(f.status || 500, graphError(f.code || 131000, f.message || 'Something went wrong', 'OAuthException'), body);
    }

    const to = normalize(body.to);
    const id = `wamid.E2E${Buffer.from(`${Date.now()}:${++this.seq}:${crypto.randomBytes(4).toString('hex')}`).toString('base64url')}`;
    const last = this.lastInbound.get(to);
    if (body.type !== 'template' && (!last || Date.now() - last > WINDOW_MS)) {
      this.violations.push({ to, id, type: body.type, rule: 'free-form message outside the 24h customer service window (must be a template)' });
    }
    this.messages.push({ id, to, type: body.type, version, body, at: Date.now() });
    this.log(`fake-graph <- ${body.type} to ${to} (${id})`);
    return { status: 200, json: { messaging_product: 'whatsapp', contacts: [{ input: body.to, wa_id: to }], messages: [{ id }] } };
  }

  async _control(req, url, raw, send) {
    const p = url.pathname;
    if (p === '/__e2e/messages' && req.method === 'GET') {
      const to = url.searchParams.get('to');
      return send(200, { messages: to ? this.messagesTo(to) : this.messages, violations: this.violations, rejected: this.rejected });
    }
    if (p === '/__e2e/reset' && req.method === 'POST') { this.reset(); return send(200, { ok: true }); }
    if (p === '/__e2e/fail-next' && req.method === 'POST') { this.failNext.push(safeJson(raw) || {}); return send(200, { ok: true }); }
    if (p === '/__e2e/webhook-target' && req.method === 'POST') { this.webhookTarget = safeJson(raw)?.url; return send(200, { ok: true }); }
    if (p === '/__e2e/webhook' && req.method === 'POST') {
      const { payload, signature } = safeJson(raw) || {};
      const r = await this.sendWebhook(payload, { signature });
      return send(200, r);
    }
    return send(404, { error: 'unknown control endpoint' });
  }
}

// Limits enforced synchronously by the real Cloud API.
function validateMessage(b) {
  if (b.messaging_product !== 'whatsapp') return 'The parameter messaging_product is required.';
  if (!b.to) return 'The parameter to is required.';
  if (!/^\+?\d{8,15}$/.test(String(b.to))) return `Invalid recipient phone number ${b.to}`;
  const types = ['text', 'template', 'interactive', 'image', 'document', 'location', 'reaction'];
  if (!types.includes(b.type)) return `Invalid type ${b.type}`;
  if (b.type === 'text' && !b.text?.body) return 'The parameter text.body is required.';
  if (b.type === 'text' && b.text.body.length > 4096) return 'text.body exceeds 4096 characters';
  if (b.type === 'template') {
    if (!b.template?.name) return 'The parameter template.name is required.';
    if (!b.template.language?.code) return 'The parameter template.language.code is required.';
  }
  if (b.type === 'interactive') {
    const i = b.interactive || {};
    if (!i.body?.text) return 'The parameter interactive.body.text is required.';
    if (i.body.text.length > 1024) return 'interactive.body.text exceeds 1024 characters';
    if (i.type === 'button') {
      const buttons = i.action?.buttons || [];
      if (buttons.length < 1 || buttons.length > 3) return 'interactive buttons must contain 1-3 buttons';
      const ids = new Set();
      for (const btn of buttons) {
        if (btn.type !== 'reply' || !btn.reply?.id || !btn.reply?.title) return 'each button needs type=reply, reply.id, reply.title';
        if (btn.reply.title.length > 20) return `button title "${btn.reply.title}" exceeds 20 characters`;
        if (btn.reply.id.length > 256) return 'button id exceeds 256 characters';
        if (ids.has(btn.reply.id)) return 'button ids must be unique';
        ids.add(btn.reply.id);
      }
    } else if (i.type === 'list') {
      if (!i.action?.button || i.action.button.length > 20) return 'list action.button is required (max 20 chars)';
      const rows = (i.action.sections || []).flatMap((s) => s.rows || []);
      if (rows.length < 1 || rows.length > 10) return 'list must contain 1-10 rows';
      for (const r of rows) {
        if (!r.id || !r.title) return 'each row needs id and title';
        if (r.title.length > 24) return `row title "${r.title}" exceeds 24 characters`;
        if (r.id.length > 200) return 'row id exceeds 200 characters';
        if (r.description && r.description.length > 72) return 'row description exceeds 72 characters';
      }
    } else {
      return `Unsupported interactive type ${i.type}`;
    }
  }
  return null;
}

function graphError(code, message, type, subcode) {
  return { error: { message, type, code, ...(subcode ? { error_subcode: subcode } : {}), fbtrace_id: crypto.randomBytes(8).toString('base64url') } };
}

const normalize = (p) => String(p || '').replace(/^\+/, '');
const safeJson = (s) => { try { return JSON.parse(s); } catch { return null; } };
const readBody = (req) => new Promise((resolve, reject) => {
  const chunks = [];
  req.on('data', (c) => chunks.push(c));
  req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')));
  req.on('error', reject);
});

module.exports = { FakeGraph, validateMessage };

// Standalone mode: `node fake-graph/server.js` (port via PORT, webhook via WEBHOOK_URL).
if (require.main === module) {
  const fake = new FakeGraph({
    port: Number(process.env.PORT || 4010),
    accessToken: process.env.WA_ACCESS_TOKEN,
    phoneNumberId: process.env.WA_PHONE_NUMBER_ID,
    appSecret: process.env.WA_APP_SECRET,
    log: console.log,
  });
  if (process.env.WEBHOOK_URL) fake.setWebhookTarget(process.env.WEBHOOK_URL);
  fake.start().then(() => console.log(`fake Graph API listening on ${fake.baseUrl}`));
}
