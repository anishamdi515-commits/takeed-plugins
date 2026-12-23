// The real Worker in front of the real sheets Code.gs (sheets/test/gasMocks.js loads dist/Code.gs
// in a VM with fake Apps Script services). Proves the shared secret is accepted end to end and
// that a retried delivery, after Apps Script already handled it, is ignored by the sheets dedupe.
import { test, beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import { createRequire } from 'node:module';
import worker from '../src/index.js';

const require = createRequire(import.meta.url);
const { makeEnv, webhookEvent } = require('../../sheets/test/gasMocks.js');

const ENV = {
  WA_VERIFY_TOKEN: 'verify-me',
  META_APP_SECRET: 'app-secret',
  APPS_SCRIPT_URL: 'https://script.google.com/macros/s/ID/exec',
  RELAY_SHARED_SECRET: 'relay-secret',
};
const HEADER = ['Timestamp', 'Name', 'Phone', 'Product', 'Price', 'Address'];
const STATUS = 8;

// Meta's payload: what webhookEvent builds, minus the field only the relay adds.
function metaBody(from, text, id) {
  const body = JSON.parse(webhookEvent(from, text, id).postData.contents);
  delete body.relay_secret;
  return JSON.stringify(body);
}

function signed(body) {
  return new Request('https://relay.example.workers.dev/', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Hub-Signature-256': 'sha256=' + createHmac('sha256', ENV.META_APP_SECRET).update(body).digest('hex') },
    body,
  });
}

async function deliver(body) {
  const pending = [];
  const res = await worker.fetch(signed(body), ENV, { waitUntil: (p) => pending.push(p) });
  return { status: res.status, attempts: (await Promise.all(pending))[0] };
}

let realFetch, realError, realSetTimeout, sheets, answers, errors;
beforeEach(() => {
  realFetch = globalThis.fetch;
  realError = console.error;
  realSetTimeout = globalThis.setTimeout;
  errors = [];
  console.error = (m) => errors.push(m);
  globalThis.setTimeout = (fn) => realSetTimeout(fn, 0);
  sheets = makeEnv({ rows: [HEADER, [new Date(), 'Ali', '22 123 456', 'Shoes', '45', 'Rue 1']] });
  sheets.ctx.onFormSubmit({ range: sheets.sheet.getRange(2, 1) });
  answers = []; // per attempt: 'lost' = Apps Script ran doPost but the answer never reached the Worker
  globalThis.fetch = async (url, init) => {
    assert.equal(url, ENV.APPS_SCRIPT_URL);
    const out = sheets.ctx.doPost({ postData: { contents: init.body, type: 'application/json' } }).text;
    if (answers.shift() === 'lost') throw new Error('timeout');
    return new Response(out);
  };
});
afterEach(() => {
  globalThis.fetch = realFetch;
  globalThis.setTimeout = realSetTimeout;
  console.error = realError;
});

test('a signed Meta delivery reaches the sheet through the relay', async () => {
  assert.deepEqual(await deliver(metaBody('21622123456', '1', 'wamid.A')), { status: 200, attempts: 1 });
  assert.equal(sheets.sheet.cell(2, STATUS), 'awaiting_slot');
  assert.equal(sheets.fetches.length, 2); // confirmation template + slot question
});

test('a retried duplicate is ignored by the sheets dedupe', async () => {
  answers = ['lost', 'lost'];
  assert.deepEqual(await deliver(metaBody('21622123456', '1', 'wamid.B')), { status: 200, attempts: 3 });
  assert.equal(sheets.sheet.cell(2, STATUS), 'awaiting_slot');
  assert.equal(sheets.fetches.length, 2, 'Apps Script ran 3 times but sent the slot question once');
  assert.equal(errors.filter((e) => /attempt \d\/4 failed: network error: timeout/.test(e)).length, 2);
});

test('the sheet rejects a request that did not come through the relay', () => {
  const out = sheets.ctx.doPost({ postData: { contents: metaBody('21622123456', '1', 'wamid.C') } }).text;
  assert.equal(out, 'Forbidden');
  assert.equal(sheets.sheet.cell(2, STATUS), 'sent');
});

test('a wrong RELAY_SHARED_SECRET in the Worker is rejected by the sheet, without retries', async () => {
  const pending = [];
  const body = metaBody('21622123456', '1', 'wamid.D');
  await worker.fetch(signed(body), { ...ENV, RELAY_SHARED_SECRET: 'not-the-same' }, { waitUntil: (p) => pending.push(p) });
  assert.deepEqual(await Promise.all(pending), [1]);
  assert.equal(sheets.sheet.cell(2, STATUS), 'sent');
  assert.match(errors[0], /rejected RELAY_SHARED_SECRET/);
});
