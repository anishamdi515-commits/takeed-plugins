'use strict';
// Tests of the Apps Script receiver (takeed-order-sheet-sync/assets/apps-script/Code.gs.txt) under Node, with fakes of
// SpreadsheetApp, LockService, CacheService, Utilities and ContentService.
//   node --test wp-order-sheets/tests-js/
const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { execFileSync } = require('node:child_process');

const CODE = fs.readFileSync(path.join(__dirname, '..', 'takeed-order-sheet-sync', 'assets', 'apps-script', 'Code.gs.txt'), 'utf8');
const SECRET = 'f'.repeat(48);
const NOW = 1767225600;

// ------------------------------------------------------------------ fakes

// Models what was verified on a real Google Sheet when values are written with setValues:
//  - in a cell formatted as plain text ("@"): a string starting with "=" is parsed as a FORMULA (stored as
//    {formula}); a string starting with an apostrophe loses ONE leading apostrophe and the rest is stored as text;
//    strings starting with + - or @ are stored untouched as text;
//  - in an automatic-format cell: = + - @ all start a formula.
// Formats are per cell and must be set before the values are written.
class FakeRange {
  constructor(sheet, row, col, rows, cols) { Object.assign(this, { sheet, row, col, rows, cols }); }
  setNumberFormat(f) {
    for (let r = 0; r < this.rows; r++) for (let c = 0; c < this.cols; c++) this.sheet.cellFormat[`${this.row + r}:${this.col + c}`] = f;
    this.sheet.formats.push([this.row, this.rows, f]);
    return this;
  }
  getValues() {
    const out = [];
    for (let r = 0; r < this.rows; r++) {
      const line = [];
      for (let c = 0; c < this.cols; c++) {
        const v = (this.sheet.cells[this.row + r - 1] || [])[this.col + c - 1];
        line.push(v === undefined ? '' : v);
      }
      out.push(line);
    }
    return out;
  }
  setValues(values) {
    assert.equal(values.length, this.rows, 'setValues rows match the range');
    values.forEach((line) => assert.equal(line.length, this.cols, 'setValues columns match the range'));
    this.sheet.writes++;
    values.forEach((line, r) => {
      const idx = this.row + r - 1;
      this.sheet.cells[idx] = this.sheet.cells[idx] || [];
      line.forEach((v, c) => {
        const fmt = this.sheet.cellFormat[`${this.row + r}:${this.col + c}`] || 'General';
        let stored = v;
        if (typeof v === 'string') {
          const startsFormula = fmt === '@' ? v.startsWith('=') : /^[=+\-@]/.test(v);
          if (startsFormula) {
            this.sheet.formulas.push([this.row + r, this.col + c, v]);
            stored = { formula: v };
          } else if (v.startsWith("'")) {
            stored = v.slice(1); // the apostrophe is Sheets' text marker: consumed, not stored
          }
        }
        this.sheet.cells[idx][this.col + c - 1] = stored;
        this.sheet.written.push({ row: this.row + r, col: this.col + c, value: v, stored, format: fmt });
      });
    });
    return this;
  }
}
class FakeSheet {
  constructor(name) { this.name = name; this.cells = []; this.writes = 0; this.formats = []; this.cellFormat = {}; this.formulas = []; this.written = []; this.frozen = 0; }
  getLastRow() { return this.cells.length; }
  getRange(row, col, rows = 1, cols = 1) {
    assert.ok(row >= 1 && col >= 1 && rows >= 1 && cols >= 1, `range ${row},${col},${rows},${cols}`);
    return new FakeRange(this, row, col, rows, cols);
  }
  getFrozenRows() { return this.frozen; }
  setFrozenRows(n) { this.frozen = n; }
  data() { return this.cells.slice(1); }
}
class FakeSpreadsheet {
  constructor() { this.sheets = {}; }
  getSheetByName(n) { return this.sheets[n] || null; }
  insertSheet(n) { this.sheets[n] = new FakeSheet(n); return this.sheets[n]; }
}

function load({ secret = SECRET, lockOk = true } = {}) {
  const ss = new FakeSpreadsheet();
  const cache = new Map();
  const lock = { held: 0, released: 0 };
  const ctx = {
    SpreadsheetApp: { getActiveSpreadsheet: () => ss, flush: () => {} },
    LockService: { getScriptLock: () => ({ tryLock: () => { if (lockOk) lock.held++; return lockOk; }, releaseLock: () => { lock.released++; } }) },
    CacheService: { getScriptCache: () => ({ get: (k) => (cache.has(k) ? cache.get(k) : null), put: (k, v) => cache.set(k, v) }) },
    Utilities: {
      Charset: { UTF_8: 'UTF-8' },
      // Like Apps Script: an array of signed bytes (-128..127).
      computeHmacSha256Signature: (value, key) => Array.from(crypto.createHmac('sha256', Buffer.from(key, 'utf8')).update(Buffer.from(value, 'utf8')).digest()).map((b) => (b > 127 ? b - 256 : b)),
    },
    ContentService: { MimeType: { JSON: 'json' }, createTextOutput: (t) => ({ text: t, setMimeType() { return this; } }) },
  };
  vm.createContext(ctx);
  vm.runInContext(CODE.replace("'PASTE-YOUR-SECRET-HERE'", secret === null ? "'PASTE-YOUR-SECRET-HERE'" : JSON.stringify(secret)), ctx);
  return { ctx, ss, cache, lock };
}

const sign = (secret, ts, nonce, events) => crypto.createHmac('sha256', secret).update(`${ts}.${nonce}.${JSON.stringify(events)}`).digest('hex');
let n = 0;
function body(events, { ts = NOW, nonce = `nonce${String(++n).padStart(6, '0')}`, secret = SECRET, sig } = {}) {
  return JSON.stringify({ v: 1, site: 'https://shop.test/', ts, nonce, events, sig: sig || sign(secret, ts, nonce, events) });
}
const headers = (sheet = 'Orders') => ({ type: 'headers', sheet, row: ['Order ID', 'Status', 'Phone'] });
const upsert = (id, status, phone = '+21620123456', sheet = 'Orders') => ({ type: 'upsert', id: String(id), event: 'created', sheet, row: [String(id), status, phone] });
const handle = (env, raw, nowSec = NOW) => env.ctx.takeosHandle(raw, nowSec * 1000);

// ------------------------------------------------------------------ signature and freshness

test('a valid signed request is written and confirmed', () => {
  const env = load();
  const out = handle(env, body([headers(), upsert(101, 'Processing')]));
  assert.deepEqual(JSON.parse(JSON.stringify(out)), { ok: true, ids: ['101'] });
  assert.deepEqual(env.ss.getSheetByName('Orders').cells, [['Order ID', 'Status', 'Phone'], ['101', 'Processing', '+21620123456']]);
});

test('signature: known vector shared with the PHP test', () => {
  const env = load();
  assert.equal(env.ctx.takeosSign('secret', 1700000000, 'nonce1234', '[]'), crypto.createHmac('sha256', 'secret').update('1700000000.nonce1234.[]').digest('hex'));
});

test('signature: a changed event is rejected', () => {
  const env = load();
  const events = [upsert(101, 'Processing')];
  const raw = JSON.parse(body(events));
  raw.events[0].row[1] = 'Completed';
  assert.equal(handle(env, JSON.stringify(raw)).error, 'bad_signature');
  assert.equal(env.ss.getSheetByName('Orders'), null, 'nothing written');
});

test('signature: wrong secret is rejected', () => {
  const env = load();
  assert.equal(handle(env, body([upsert(1, 'x')], { secret: 'g'.repeat(48) })).error, 'bad_signature');
});

test('signature: upper-case hex is accepted', () => {
  const env = load();
  const events = [upsert(1, 'x')];
  const nonce = 'UPPERCASE01';
  assert.equal(handle(env, body(events, { nonce, sig: sign(SECRET, NOW, nonce, events).toUpperCase() })).ok, true);
});

test('stale: a request older than 5 minutes is rejected', () => {
  const env = load();
  assert.equal(handle(env, body([upsert(1, 'x')], { ts: NOW - 301 })).error, 'stale');
});

test('stale: a request from more than 5 minutes in the future is rejected', () => {
  const env = load();
  assert.equal(handle(env, body([upsert(1, 'x')], { ts: NOW + 301 })).error, 'stale');
});

test('fresh: 299 seconds old is accepted', () => {
  const env = load();
  assert.equal(handle(env, body([upsert(1, 'x')], { ts: NOW - 299 })).ok, true);
});

test('replay: the same request twice is rejected the second time', () => {
  const env = load();
  const raw = body([upsert(1, 'x')]);
  assert.equal(handle(env, raw).ok, true);
  assert.equal(handle(env, raw).error, 'replay');
});

test('no secret pasted: every request is refused', () => {
  const env = load({ secret: null });
  assert.equal(handle(env, body([upsert(1, 'x')])).error, 'no_secret');
  const short = load({ secret: 'short' });
  assert.equal(handle(short, body([upsert(1, 'x')], { secret: 'short' })).error, 'no_secret');
});

test('bad input: not JSON, missing fields, bad nonce, float ts', () => {
  const env = load();
  assert.equal(handle(env, 'not json').error, 'bad_json');
  assert.equal(handle(env, '{}').error, 'bad_request');
  assert.equal(handle(env, JSON.stringify({ ts: NOW, nonce: 'abcdefgh1', events: {}, sig: 'x' })).error, 'bad_request');
  assert.equal(handle(env, body([upsert(1, 'x')], { nonce: 'bad nonce!' })).error, 'bad_request');
  assert.equal(handle(env, body([upsert(1, 'x')], { ts: NOW + 0.5 })).error, 'bad_request');
});

test('lock: a busy sheet answers busy and writes nothing', () => {
  const env = load({ lockOk: false });
  assert.equal(handle(env, body([upsert(1, 'x')])).error, 'busy');
  assert.equal(env.ss.getSheetByName('Orders'), null);
});

test('lock: taken and released around every write', () => {
  const env = load();
  handle(env, body([upsert(1, 'x')]));
  handle(env, body([upsert(2, 'x')]));
  assert.equal(env.lock.held, 2);
  assert.equal(env.lock.released, 2);
});

test('doPost answers JSON, and script errors become ok:false', () => {
  const env = load();
  const res = env.ctx.doPost({ postData: { contents: 'x' } });
  assert.deepEqual(JSON.parse(res.text), { ok: false, error: 'bad_json' });
  env.ctx.SpreadsheetApp.getActiveSpreadsheet = () => { throw new Error('quota'); };
  const crash = JSON.parse(env.ctx.doPost({ postData: { contents: body([upsert(1, 'x')], { ts: Math.floor(Date.now() / 1000) }) } }).text);
  assert.equal(crash.ok, false);
  assert.equal(crash.error, 'script_error');
});

test('doGet tells whether the secret is set', () => {
  assert.equal(JSON.parse(load().ctx.doGet().text).ready, true);
  assert.equal(JSON.parse(load({ secret: null }).ctx.doGet().text).ready, false);
});

// ------------------------------------------------------------------ upsert

test('upsert: a status change updates the row, never a duplicate', () => {
  const env = load();
  handle(env, body([headers(), upsert(101, 'Processing'), upsert(102, 'Processing')]));
  handle(env, body([headers(), upsert(101, 'Completed')]));
  const rows = env.ss.getSheetByName('Orders').data();
  assert.equal(rows.length, 2);
  assert.deepEqual(rows[0], ['101', 'Completed', '+21620123456']);
  assert.deepEqual(rows[1], ['102', 'Processing', '+21620123456']);
});

test('upsert: the same order twice in one request is one row with the last values', () => {
  const env = load();
  const out = handle(env, body([upsert(7, 'A'), upsert(7, 'B')]));
  assert.deepEqual(Array.from(out.ids), ['7']);
  const rows = env.ss.getSheetByName('Orders').data();
  assert.deepEqual(rows, [['7', 'B', '+21620123456']]);
});

test('upsert: rows found after the merchant sorted the sheet', () => {
  const env = load();
  handle(env, body([headers(), upsert(1, 'a'), upsert(2, 'b'), upsert(3, 'c')]));
  const sh = env.ss.getSheetByName('Orders');
  sh.cells = [sh.cells[0], sh.cells[3], sh.cells[1], sh.cells[2]]; // 3, 1, 2
  handle(env, body([upsert(2, 'B')]));
  assert.deepEqual(sh.data().map((r) => r.slice(0, 2)), [['3', 'c'], ['1', 'a'], ['2', 'B']]);
});

test('upsert: new rows of a request are written in one setValues', () => {
  const env = load();
  const events = [headers()];
  for (let i = 1; i <= 50; i++) events.push(upsert(i, 'New'));
  handle(env, body(events));
  const sh = env.ss.getSheetByName('Orders');
  assert.equal(sh.data().length, 50);
  assert.equal(sh.writes, 2, 'one write for the headers, one for the 50 rows');
});

test('upsert: no 1000-row limit (3000 orders)', () => {
  const env = load();
  for (let b = 0; b < 10; b++) {
    const events = [headers()];
    for (let i = 1; i <= 300; i++) events.push(upsert(b * 300 + i, 'New'));
    assert.equal(handle(env, body(events)).ok, true);
  }
  const sh = env.ss.getSheetByName('Orders');
  assert.equal(sh.data().length, 3000);
  assert.equal(handle(env, body([upsert(2999, 'Done')])).ok, true);
  assert.equal(sh.data().length, 3000);
  assert.deepEqual(sh.data()[2998].slice(0, 2), ['2999', 'Done']);
});

test('upsert: more than 500 events is refused', () => {
  const env = load();
  const events = [];
  for (let i = 0; i < 501; i++) events.push(upsert(i + 1, 'x'));
  assert.equal(handle(env, body(events)).error, 'too_many_events');
});

test('upsert: rows of different widths are padded to one block', () => {
  const env = load();
  handle(env, body([{ type: 'upsert', id: '1', sheet: 'Orders', row: ['1'] }, { type: 'upsert', id: '2', sheet: 'Orders', row: ['2', 'b', 'c'] }]));
  assert.deepEqual(env.ss.getSheetByName('Orders').data(), [['1', '', ''], ['2', 'b', 'c']]);
});

test('upsert: an empty sheet keeps row 1 for the headers', () => {
  const env = load();
  handle(env, body([upsert(5, 'x')]));
  const sh = env.ss.getSheetByName('Orders');
  assert.equal(sh.cells[0], undefined, 'row 1 left for the headers');
  handle(env, body([upsert(5, 'y')]));
  assert.equal(sh.data().length, 1);
});

test('upsert: invalid events are ignored, valid ones written', () => {
  const env = load();
  const out = handle(env, body([null, { type: 'upsert', id: '', row: ['x'] }, { type: 'upsert', id: '9', row: 'x' }, { type: 'nope', id: '8', row: ['8'] }, upsert(10, 'ok')]));
  assert.deepEqual(Array.from(out.ids), ['10']);
});

test('headers: written in row 1, frozen, and updated when the columns change', () => {
  const env = load();
  handle(env, body([headers(), upsert(1, 'x')]));
  const sh = env.ss.getSheetByName('Orders');
  assert.equal(sh.frozen, 1);
  handle(env, body([{ type: 'headers', sheet: 'Orders', row: ['Order ID', 'Phone', 'Status'] }]));
  assert.deepEqual(sh.cells[0], ['Order ID', 'Phone', 'Status']);
});

test('tabs: each event goes to its tab, created when missing', () => {
  const env = load();
  handle(env, body([headers('COD'), headers('Paid'), upsert(1, 'x', 'p', 'COD'), upsert(2, 'y', 'p', 'Paid')]));
  assert.deepEqual(env.ss.getSheetByName('COD').data(), [['1', 'x', 'p']]);
  assert.deepEqual(env.ss.getSheetByName('Paid').data(), [['2', 'y', 'p']]);
});

test('plain text: every cell is formatted "@" before its value is written', () => {
  const env = load();
  handle(env, body([headers(), upsert(1, 'x')]));
  handle(env, body([upsert(1, 'y'), upsert(2, 'z')]));
  const sh = env.ss.getSheetByName('Orders');
  assert.ok(sh.written.length >= 9);
  assert.ok(sh.written.every((w) => w.format === '@'), JSON.stringify(sh.written.filter((w) => w.format !== '@')));
  assert.deepEqual(sh.formulas, []);
});

const write = (values, headerRow) => {
  const env = load();
  const events = [{ type: 'upsert', id: '1', sheet: 'Orders', row: ['1', ...values] }];
  if (headerRow) events.unshift({ type: 'headers', sheet: 'Orders', row: headerRow });
  assert.equal(handle(env, body(events)).ok, true);
  return env.ss.getSheetByName('Orders');
};

test('formula protection: "=HYPERLINK(...)" ends as the plain string, never a formula', () => {
  const v = '=HYPERLINK("http://evil.example","y")';
  const sh = write([v]);
  assert.equal(sh.data()[0][1], v);
  assert.equal(typeof sh.data()[0][1], 'string');
  assert.deepEqual(sh.formulas, []);
});

test('formula protection: every = payload is stored as text', () => {
  const payloads = ['=1+1', '==', '=', '=cmd|\' /C calc\'!A0', '=IMPORTXML("http://x","//a")', '=\n1', '= SUM(A1)'];
  const sh = write(payloads);
  assert.deepEqual(sh.data()[0].slice(1), payloads);
  assert.deepEqual(sh.formulas, []);
});

test('unchanged values: + - @ and a leading 00 are written as they are (no apostrophe)', () => {
  const values = ['+21620123456', '-5', '@home', '0021698765432', '+', '-', '@', '00', '123', 'a=b', ' =x', 'Amira', 'أميرة'];
  const env = load();
  const row = ['1', ...values];
  handle(env, body([{ type: 'upsert', id: '1', sheet: 'Orders', row }]));
  const sh = env.ss.getSheetByName('Orders');
  assert.deepEqual(sh.data()[0], row);
  assert.deepEqual(sh.formulas, []);
  for (const w of sh.written.slice(1)) assert.equal(w.value, w.stored, `nothing added to ${w.value}`);
  // What was sent for these cells is what was written: no apostrophe anywhere.
  assert.ok(sh.written.slice(1).every((w) => !w.value.startsWith("'")));
});

test('apostrophe: only values starting with = get one, and Google consumes it', () => {
  const sh = write(['=A1', '+216', '-5', '@x']);
  const w = sh.written;
  assert.equal(w[1].value, "'=A1", 'one apostrophe added in front of =');
  assert.equal(w[1].stored, '=A1', 'consumed: the original text is stored');
  for (const i of [2, 3, 4]) assert.equal(w[i].value, w[i].stored, 'no apostrophe for + - @');
});

test('apostrophe: a value that already starts with an apostrophe comes back unchanged', () => {
  const values = ["'=A1", "'hello", "'", "''x", "'+216"];
  const sh = write(values);
  assert.deepEqual(sh.data()[0].slice(1), values);
  assert.deepEqual(sh.formulas, []);
});

test('apostrophe: protected values can be updated and read back by order ID', () => {
  const env = load();
  handle(env, body([upsert(7, 'a', '=1+1')]));
  handle(env, body([upsert(7, 'b', '=2+2')]));
  handle(env, body([upsert(8, 'c', '+21620123456')]));
  const sh = env.ss.getSheetByName('Orders');
  assert.deepEqual(sh.data(), [['7', 'b', '=2+2'], ['8', 'c', '+21620123456']]);
  assert.deepEqual(sh.formulas, []);
});

test('headers are protected too', () => {
  const sh = write(['x'], ['=H1', '+H2', "'H3", 'ok']);
  assert.deepEqual(sh.cells[0], ['=H1', '+H2', "'H3", 'ok']);
  assert.deepEqual(sh.formulas, []);
});

test('the fake sheet models the verified Google behaviour (and would catch the previous mechanism)', () => {
  const sh = new FakeSheet('x');
  // "@" cells, no apostrophe: = becomes a formula, + - @ stay text.
  sh.getRange(1, 1, 1, 4).setNumberFormat('@').setValues([['=HYPERLINK("http://x","y")', '+21620123456', '-5', '@home']]);
  assert.deepEqual(sh.formulas.map((f) => f[2]), ['=HYPERLINK("http://x","y")']);
  assert.deepEqual(sh.cells[0].slice(1), ['+21620123456', '-5', '@home']);
  // One apostrophe in front of =: stored as text, apostrophe consumed.
  const ok = new FakeSheet('y');
  ok.getRange(1, 1, 1, 1).setNumberFormat('@').setValues([["'=1+1"]]);
  assert.deepEqual(ok.formulas, []);
  assert.equal(ok.cells[0][0], '=1+1');
  // Automatic format: + - @ would start formulas too (why the format is set first).
  const auto = new FakeSheet('z');
  auto.getRange(1, 1, 1, 2).setValues([['+216', '-5']]);
  assert.equal(auto.formulas.length, 2);
});

test('takeosCell: = and a leading apostrophe get one apostrophe, nothing else is changed', () => {
  const { ctx } = load();
  assert.equal(ctx.takeosCell('=x'), "'=x");
  assert.equal(ctx.takeosCell('=HYPERLINK("a","b")'), "'=HYPERLINK(\"a\",\"b\")");
  assert.equal(ctx.takeosCell("'x"), "''x");
  for (const v of ['+216', '-5', '@x', 'a=b', ' =x', 'Amira', '', '120.500', '0021698765432']) assert.equal(ctx.takeosCell(v), v);
  assert.equal(ctx.takeosCell(null), '');
  assert.equal(ctx.takeosCell(undefined), '');
  assert.equal(ctx.takeosCell(12), '12');
});

test('ping: a signed ping is confirmed and writes nothing (no tab created)', () => {
  const env = load();
  const out = handle(env, body([{ type: 'ping', sheet: 'Orders', row: [] }]));
  assert.deepEqual(JSON.parse(JSON.stringify(out)), { ok: true, ids: [] });
  assert.equal(env.ss.getSheetByName('Orders'), null);
});

test('ping: a wrong signature is refused like any request', () => {
  const env = load();
  assert.equal(handle(env, body([{ type: 'ping', sheet: 'Orders', row: [] }], { secret: 'g'.repeat(48) })).error, 'bad_signature');
});

test('nothing stripped: Arabic, emoji, quotes, new lines', () => {
  const env = load();
  const row = ['1', 'أميرة بن علي', 'Robe × 2\nSac × 1', 'Rue "des Jasmins" l\'Ariana', 'Merci 😀', 'a/b\\c', '\u2028'];
  handle(env, body([{ type: 'upsert', id: '1', sheet: 'Orders', row }]));
  assert.deepEqual(env.ss.getSheetByName('Orders').data()[0], row);
});

// ------------------------------------------------------------------ cross-language: a body signed by the plugin

test('a body signed by the PHP plugin verifies in the script', { skip: !hasPhp() && 'php not installed' }, () => {
  const php = `
    define('ABSPATH', '/');
    function wp_json_encode($d, $o = 0) { return json_encode($d, $o); }
    function home_url($p = '') { return 'https://shop.test' . $p; }
    require '${path.join(__dirname, '..', 'takeed-order-sheet-sync', 'includes', 'class-takeos-signer.php').replace(/\\/g, '/')}';
    $events = array(
      array('type' => 'headers', 'sheet' => 'طلبات', 'row' => array('Order ID', 'Note')),
      array('type' => 'upsert', 'id' => '42', 'event' => 'created', 'sheet' => 'طلبات', 'row' => array('42', "Rue \\"A/B\\"\\nl'Ariana \\u{2028} 😀 \\t", '+21620123456', '9.5', '')),
    );
    echo Takeos_Signer::body($events, '${SECRET}', ${NOW}, 'crosslang01');
  `;
  const raw = execFileSync('php', ['-r', php]).toString();
  const env = load();
  const out = handle(env, raw);
  assert.equal(out.ok, true, JSON.stringify(out));
  assert.deepEqual(Array.from(out.ids), ['42']);
  assert.equal(env.ss.getSheetByName('طلبات').data()[0][1], "Rue \"A/B\"\nl'Ariana \u2028 😀 \t");
});

function hasPhp() {
  try { execFileSync('php', ['-v']); return true; } catch { return false; }
}
