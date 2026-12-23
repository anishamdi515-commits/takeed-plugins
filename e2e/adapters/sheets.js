'use strict';
// Sheets target: the real Apps Script bundle (sheets/build.js -> dist/Code.gs,
// i.e. sheets/lib + sheets/gas) loaded in a VM with stand-ins for the Apps
// Script services. Faithful to the platform where it matters here:
// - UrlFetchApp is synchronous: it calls the fake Graph API in-process
//   (FakeGraph.processSend), with the same validation as the HTTP route;
// - doPost(e) gets no request headers and can't set an HTTP status;
// - `new Date()` follows the harness clock (for the 6h reminder).

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const C = { TIMESTAMP: 1, NAME: 2, PHONE: 3, PRODUCT: 4, PRICE: 5, ADDRESS: 6, STATUS: 8, SLOT: 9, NOTE: 14, SHIPPED: 16 };
const LANG = 'ar';
const RELAY_SECRET = 'e2e-relay-secret';

class Sheet {
  constructor(name = 'Form responses 1', rows = [['Timestamp', 'Name', 'Phone', 'Product', 'Price', 'Address']]) {
    this.name = name;
    this.rows = rows;
  }
  getName() { return this.name; }
  appendRow(values) { this.rows.push(values.slice()); return this; }
  ensure(row, col) {
    while (this.rows.length < row) this.rows.push([]);
    const r = this.rows[row - 1];
    while (r.length < col) r.push('');
  }
  getRange(row, col, numRows = 1, numCols = 1) {
    const s = this;
    return {
      getValues() {
        const out = [];
        for (let i = 0; i < numRows; i++) { s.ensure(row + i, col + numCols - 1); out.push(s.rows[row + i - 1].slice(col - 1, col - 1 + numCols)); }
        return out;
      },
      setValue(v) { s.ensure(row, col); s.rows[row - 1][col - 1] = v; return this; },
      setValues(vals) { vals.forEach((r, i) => r.forEach((v, j) => { s.ensure(row + i, col + j); s.rows[row + i - 1][col + j - 1] = v; })); return this; },
      setBackground() { return this; },
      insertCheckboxes() { for (let i = 0; i < numRows; i++) { s.ensure(row + i, col); s.rows[row + i - 1][col - 1] = false; } return this; },
      getRow() { return row; },
      getSheet() { return s; },
    };
  }
  getLastRow() { return this.rows.length; }
  getSheetId() { return 0; }
  setFrozenRows() {}
  cell(row, col) { return (this.rows[row - 1] || [])[col - 1]; }
}

function create() {
  let ctx;
  let sheet;
  let sheets;
  let offset = 0;
  const mails = [];

  return {
    name: 'sheets',
    settleMs: 50,
    canSetStatus: false,
    sendsOnCancel: false,
    forwardsByMail: true, // forwarded messages: row note at once, e-mails batched (1 per order per hour)
    knownGaps: {
      'bad signature': 'Apps Script doPost(e) cannot read the X-Hub-Signature-256 header (see REPORT_B "Known limits"); a verifying proxy is needed',
    },

    async start(env, { fake }) {
      const buildFile = path.join(process.env.E2E_SHEETS_DIR || path.join(__dirname, '..', '..', 'sheets'), 'build.js');
      if (!fs.existsSync(buildFile)) return { skip: `no ${buildFile}` };
      const code = require(buildFile).build();

      sheet = new Sheet();
      sheets = [sheet];
      const RealDate = Date;
      const FakeDate = class extends RealDate {
        constructor(...a) { if (a.length) super(...a); else super(RealDate.now() + offset); }
        static now() { return RealDate.now() + offset; }
      };
      const cache = new Map();
      const props = {
        WA_TOKEN: env.accessToken,
        WA_PHONE_NUMBER_ID: env.phoneNumberId,
        WA_VERIFY_TOKEN: env.verifyToken,
        SELLER_EMAIL: 'seller@example.test',
        SHOP_NAME: 'Boutique E2E',
        TEMPLATE_LANG: LANG,
        RELAY_SHARED_SECRET: RELAY_SECRET,
      };
      const textOutput = (text) => ({ text: String(text), mime: 'text/plain', setMimeType(m) { this.mime = m; return this; }, getContent() { return this.text; } });

      ctx = {
        console,
        JSON,
        Date: FakeDate,
        PropertiesService: { getScriptProperties: () => ({ getProperties: () => ({ ...props }), getProperty: (k) => props[k] ?? null, setProperty: (k, v) => { props[k] = v; } }) },
        SpreadsheetApp: {
          getActiveSpreadsheet: () => ({
            getSheets: () => sheets.slice(),
            getId: () => 'SSID',
            getSheetByName: (n) => sheets.find((x) => x.getName() === n) || null,
            insertSheet: (n, index) => { const x = new Sheet(n, []); sheets.splice(index, 0, x); return x; },
          }),
          flush() {},
        },
        UrlFetchApp: {
          fetch(url, opts) {
            const m = String(url).match(/^https:\/\/graph\.facebook\.com\/(v\d+\.\d+)\/([^/]+)\/messages$/);
            if (!m) throw new Error(`unexpected URL ${url}`);
            const r = fake.processSend({ version: m[1], phoneNumberId: m[2], authorization: opts.headers?.Authorization, rawBody: opts.payload });
            return { getResponseCode: () => r.status, getContentText: () => JSON.stringify(r.json) };
          },
        },
        MailApp: { sendEmail: (to, subject, body) => { mails.push({ to, subject, body }); } },
        ContentService: { MimeType: { TEXT: 'text/plain', JSON: 'application/json' }, createTextOutput: textOutput },
        LockService: { getScriptLock: () => ({ waitLock() {}, releaseLock() {} }) }, // calls are synchronous: already serialized
        CacheService: {
          getScriptCache: () => ({
            get: (k) => { const e = cache.get(k); return e && e.until > FakeDate.now() ? e.v : null; },
            put: (k, v, ttl = 600) => { cache.set(k, { v: String(v), until: FakeDate.now() + ttl * 1000 }); },
          }),
        },
        Utilities: { formatDate: (d) => d.toISOString().slice(0, 10) },
        Session: { getScriptTimeZone: () => 'Africa/Tunis' },
        Logger: { log() {} },
      };
      vm.createContext(ctx);
      vm.runInContext(code, ctx, { filename: 'Code.gs' });

      const S = ctx.STATUS; // real constants from sheets/lib/state.js
      this.states = { menu: S.SENT, awaitingSlot: S.AWAITING_SLOT, done: S.CONFIRMED, cancelled: S.CANCELLED, addressChange: S.ADDRESS_CHANGE, reminded: S.REMINDED, noReply: null };
      this.reminderDelayMinutes = ctx.REMINDER_DELAY_MS / 60000;
      return null;
    },
    async stop() {},

    slotValue: (slot) => ctx.slotLabel(slot, LANG),

    async createOrder(o) {
      const row = sheet.getLastRow() + 1;
      sheet.getRange(row, 1, 1, 6).setValues([[new ctx.Date(), o.name, o.phone, o.product, o.total, o.address]]);
      ctx.onFormSubmit({ range: sheet.getRange(row, 1) });
      return row;
    },
    async getOrder(row) {
      const note = String(sheet.cell(Number(row), C.NOTE) || '');
      return { status: sheet.cell(Number(row), C.STATUS), slot: sheet.cell(Number(row), C.SLOT), address: sheet.cell(Number(row), C.ADDRESS), notes: note ? note.split('\n') : [] };
    },
    async sellerMails() { return mails.slice(); },

    // Apps Script hands doPost the body only: no headers, and the reply is always HTTP 200.
    // In production the relay Worker sits in front and adds relay_secret (see relay/src/index.js
    // withSecret); this does the same, without the Worker's signature check.
    async deliverWebhook(rawBody) {
      let contents = rawBody;
      try { contents = JSON.stringify({ ...JSON.parse(rawBody), relay_secret: RELAY_SECRET }); } catch { /* not JSON: pass through */ }
      const out = ctx.doPost({ postData: { contents, type: 'application/json' }, parameter: {}, queryString: '' });
      return { status: 200, body: out.getContent() };
    },
    async verifyWebhook(query) {
      const out = ctx.doGet({ parameter: { ...query }, queryString: new URLSearchParams(query).toString() });
      return { status: 200, body: out.getContent(), contentType: out.mime };
    },
    async advanceClock(ms) { offset += ms; },
    async runScheduler() { ctx.sendReminders(); },
    async runDailySummary() { ctx.sendDailySummary(); },
    // The seller ticks the "Shipped" checkbox of the row.
    async markShipped(row) { sheet.getRange(Number(row), C.SHIPPED).setValue(true); },
  };
}

module.exports = { create };
