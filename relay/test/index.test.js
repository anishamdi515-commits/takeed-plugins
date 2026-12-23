import { test, beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import worker, { timingSafeEqual, verifySignature, forward, withSecret, RETRY_DELAYS_MS } from '../src/index.js';

const SECRET = 'app-secret';
const ENV = {
  WA_VERIFY_TOKEN: 'verify-me',
  META_APP_SECRET: SECRET,
  APPS_SCRIPT_URL: 'https://script.google.com/macros/s/ID/exec',
  RELAY_SHARED_SECRET: 'relay-secret',
};
const BODY = JSON.stringify({ object: 'whatsapp_business_account', entry: [{ id: '1' }] });
const enc = (s) => new TextEncoder().encode(s);
const noWait = async () => {};

const sign = (body, secret = SECRET) => 'sha256=' + createHmac('sha256', secret).update(body).digest('hex');

function makeCtx() {
  const pending = [];
  return { pending, waitUntil: (p) => pending.push(p) };
}

function post(body, signature) {
  const headers = { 'Content-Type': 'application/json' };
  if (signature !== undefined) headers['X-Hub-Signature-256'] = signature;
  return new Request('https://relay.example.workers.dev/', { method: 'POST', headers, body });
}

const sent = (call) => JSON.parse(call.init.body);

let realFetch, calls, errors, realError, realSetTimeout, delays;
beforeEach(() => {
  realFetch = globalThis.fetch;
  realError = console.error;
  realSetTimeout = globalThis.setTimeout;
  calls = [];
  errors = [];
  delays = [];
  console.error = (m) => errors.push(m);
  // Retries wait with setTimeout: record the delay, run it at once.
  globalThis.setTimeout = (fn, ms) => { delays.push(ms); return realSetTimeout(fn, 0); };
  globalThis.fetch = async (url, init) => {
    calls.push({ url, init });
    return new Response('OK', { status: 200 });
  };
});
afterEach(() => {
  globalThis.fetch = realFetch;
  globalThis.setTimeout = realSetTimeout;
  console.error = realError;
});

// ---------- GET verification ----------

const get = (qs) => new Request('https://relay.example.workers.dev/?' + qs);

test('GET returns the raw challenge as text/plain', async () => {
  const res = await worker.fetch(get('hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=1158201444'), ENV, makeCtx());
  assert.equal(res.status, 200);
  assert.match(res.headers.get('Content-Type'), /^text\/plain/);
  assert.equal(await res.text(), '1158201444');
  assert.equal(calls.length, 0);
});

test('GET rejects a wrong token', async () => {
  const res = await worker.fetch(get('hub.mode=subscribe&hub.verify_token=nope&hub.challenge=1'), ENV, makeCtx());
  assert.equal(res.status, 403);
});

test('GET rejects a wrong mode, missing challenge, missing token', async () => {
  for (const qs of ['hub.mode=unsubscribe&hub.verify_token=verify-me&hub.challenge=1',
    'hub.mode=subscribe&hub.verify_token=verify-me',
    'hub.mode=subscribe&hub.challenge=1', '']) {
    const res = await worker.fetch(get(qs), ENV, makeCtx());
    assert.equal(res.status, 403, qs);
  }
});

test('GET fails closed when WA_VERIFY_TOKEN is not set', async () => {
  const res = await worker.fetch(get('hub.mode=subscribe&hub.verify_token=&hub.challenge=1'), { ...ENV, WA_VERIFY_TOKEN: '' }, makeCtx());
  assert.equal(res.status, 403);
});

// ---------- POST ----------

test('POST with a valid signature answers 200 and forwards the payload plus the shared secret', async () => {
  const ctx = makeCtx();
  const res = await worker.fetch(post(BODY, sign(BODY)), ENV, ctx);
  assert.equal(res.status, 200);
  assert.equal(ctx.pending.length, 1);
  await Promise.all(ctx.pending);
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, ENV.APPS_SCRIPT_URL);
  assert.equal(calls[0].init.method, 'POST');
  assert.equal(calls[0].init.redirect, 'follow');
  assert.equal(calls[0].init.headers['Content-Type'], 'application/json');
  assert.deepEqual(sent(calls[0]), { ...JSON.parse(BODY), relay_secret: 'relay-secret' });
  assert.ok(!calls[0].url.includes('relay-secret'), 'the secret is not in the URL');
  assert.equal(errors.length, 0);
});

test('POST answers before the forward finishes', async () => {
  let release;
  globalThis.fetch = (url, init) => {
    calls.push({ url, init });
    return new Promise((r) => { release = () => r(new Response('OK')); });
  };
  const ctx = makeCtx();
  const res = await worker.fetch(post(BODY, sign(BODY)), ENV, ctx);
  assert.equal(res.status, 200);
  let done = false;
  ctx.pending[0].then(() => { done = true; });
  await new Promise((r) => setImmediate(r));
  assert.equal(done, false, 'forward still pending while Meta already has its 200');
  release();
  await Promise.all(ctx.pending);
  assert.equal(done, true);
});

test('POST accepts an upper-case hex signature', async () => {
  const res = await worker.fetch(post(BODY, 'sha256=' + sign(BODY).slice(7).toUpperCase()), ENV, makeCtx());
  assert.equal(res.status, 200);
});

test('POST verifies the raw bytes, including non-ASCII text', async () => {
  const body = JSON.stringify({ text: 'نعم ✓' });
  const ctx = makeCtx();
  const res = await worker.fetch(post(body, sign(body)), ENV, ctx);
  assert.equal(res.status, 200);
  await Promise.all(ctx.pending);
  assert.equal(sent(calls[0]).text, 'نعم ✓');
});

test('POST rejects bad signatures with 403 and does not forward', async () => {
  const cases = [
    undefined, '', 'sha256=', 'sha1=' + 'a'.repeat(40), 'sha256=' + 'a'.repeat(64),
    sign(BODY, 'other-secret'), sign(BODY + ' '), sign(BODY).slice(0, -1),
  ];
  for (const sig of cases) {
    const ctx = makeCtx();
    const res = await worker.fetch(post(BODY, sig), ENV, ctx);
    assert.equal(res.status, 403, String(sig));
    assert.equal(ctx.pending.length, 0);
  }
  assert.equal(calls.length, 0);
});

test('POST fails closed when META_APP_SECRET is not set', async () => {
  const res = await worker.fetch(post(BODY, sign(BODY, '')), { ...ENV, META_APP_SECRET: '' }, makeCtx());
  assert.equal(res.status, 403);
  assert.equal(calls.length, 0);
});

test('POST without APPS_SCRIPT_URL or RELAY_SHARED_SECRET answers 200, logs, forwards nothing', async () => {
  for (const missing of ['APPS_SCRIPT_URL', 'RELAY_SHARED_SECRET']) {
    errors.length = 0;
    const ctx = makeCtx();
    const res = await worker.fetch(post(BODY, sign(BODY)), { ...ENV, [missing]: '' }, ctx);
    assert.equal(res.status, 200);
    assert.equal(ctx.pending.length, 0);
    assert.match(errors[0], /APPS_SCRIPT_URL or RELAY_SHARED_SECRET is not set/);
  }
  assert.equal(calls.length, 0);
});

// ---------- forward and retries ----------

test('withSecret adds relay_secret and refuses non-objects', () => {
  assert.deepEqual(JSON.parse(withSecret(enc('{"a":1}'), 's')), { a: 1, relay_secret: 's' });
  assert.deepEqual(JSON.parse(withSecret(enc('{"relay_secret":"forged"}'), 's')), { relay_secret: 's' });
  for (const bad of ['not json', '[1,2]', 'null', '"text"', '42']) assert.equal(withSecret(enc(bad), 's'), null, bad);
});

test('forward does not send a body that is not a JSON object', async () => {
  assert.equal(await forward(enc('[1]'), ENV, noWait), 0);
  assert.equal(calls.length, 0);
  assert.match(errors[0], /not a JSON object/);
});

test('forward retries up to 3 times with backoff, logs each failure, then gives up', async () => {
  globalThis.fetch = async (url, init) => { calls.push({ url, init }); return new Response('err', { status: 500 }); };
  const ctx = makeCtx();
  await worker.fetch(post(BODY, sign(BODY)), ENV, ctx);
  assert.deepEqual(await Promise.all(ctx.pending), [4]);
  assert.equal(calls.length, 4, '1 attempt + 3 retries');
  assert.deepEqual(delays, RETRY_DELAYS_MS);
  assert.deepEqual(RETRY_DELAYS_MS, [500, 1000, 2000]);
  for (let i = 1; i < 4; i++) assert.equal(calls[i].init.body, calls[0].init.body, 'each retry sends the same body');
  assert.deepEqual(errors, [
    'relay: forward attempt 1/4 failed: HTTP 500',
    'relay: forward attempt 2/4 failed: HTTP 500',
    'relay: forward attempt 3/4 failed: HTTP 500',
    'relay: forward attempt 4/4 failed: HTTP 500',
    'relay: giving up, message not delivered to Apps Script',
  ]);
});

test('forward stops retrying as soon as Apps Script answers OK', async () => {
  const answers = [new Error('reset'), new Response('err', { status: 503 }), new Response('OK')];
  globalThis.fetch = async (url, init) => {
    calls.push({ url, init });
    const a = answers.shift();
    if (a instanceof Error) throw a;
    return a;
  };
  assert.equal(await forward(enc(BODY), ENV), 3);
  assert.equal(calls.length, 3);
  assert.deepEqual(delays, [500, 1000]);
  assert.deepEqual(errors, ['relay: forward attempt 1/4 failed: network error: reset', 'relay: forward attempt 2/4 failed: HTTP 503']);
});

test('forward retries a 200 that is not "OK" (Apps Script error page)', async () => {
  const answers = [new Response('<html>TypeError: …</html>'), new Response('OK\n')];
  globalThis.fetch = async (url, init) => { calls.push({ url, init }); return answers.shift(); };
  assert.equal(await forward(enc(BODY), ENV, noWait), 2);
  assert.deepEqual(errors, ['relay: forward attempt 1/4 failed: HTTP 200, unexpected answer']);
});

test('forward does not retry when Apps Script rejects the shared secret', async () => {
  globalThis.fetch = async (url, init) => { calls.push({ url, init }); return new Response('Forbidden'); };
  assert.equal(await forward(enc(BODY), ENV, noWait), 1);
  assert.equal(calls.length, 1);
  assert.match(errors[0], /rejected RELAY_SHARED_SECRET/);
});

test('forward follows the Apps Script 302 (real fetch against a local server)', async () => {
  const { createServer } = await import('node:http');
  const hits = [];
  const server = createServer((req, res) => {
    let data = '';
    req.on('data', (c) => { data += c; });
    req.on('end', () => {
      hits.push({ method: req.method, url: req.url, data });
      if (req.url === '/exec') { res.writeHead(302, { Location: '/echo' }); res.end(); }
      else { res.writeHead(200, { 'Content-Type': 'text/plain' }); res.end('OK'); }
    });
  });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  globalThis.fetch = realFetch;
  globalThis.setTimeout = realSetTimeout; // Node's fetch uses real timers internally
  try {
    const url = 'http://127.0.0.1:' + server.address().port + '/exec';
    assert.equal(await forward(enc(BODY), { ...ENV, APPS_SCRIPT_URL: url }, noWait), 1);
    assert.deepEqual(hits.map((h) => h.method + ' ' + h.url), ['POST /exec', 'GET /echo']);
    assert.equal(JSON.parse(hits[0].data).relay_secret, 'relay-secret');
  } finally {
    server.close();
  }
});

// ---------- helpers / routing ----------

test('timingSafeEqual', () => {
  assert.equal(timingSafeEqual('abc', 'abc'), true);
  assert.equal(timingSafeEqual('abc', 'abd'), false);
  assert.equal(timingSafeEqual('abc', 'ab'), false);
  assert.equal(timingSafeEqual('', ''), true);
});

test('verifySignature rejects a null header', async () => {
  assert.equal(await verifySignature(new Uint8Array(), null, SECRET), false);
});

test('other methods get 405', async () => {
  const res = await worker.fetch(new Request('https://relay.example.workers.dev/', { method: 'PUT', body: 'x' }), ENV, makeCtx());
  assert.equal(res.status, 405);
  assert.equal(res.headers.get('Allow'), 'GET, POST');
});
