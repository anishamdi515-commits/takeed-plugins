/**
 * WhatsApp webhook relay (Cloudflare Worker, free plan).
 *
 * Meta -> this Worker -> Apps Script web app (/sheets).
 *
 * Secrets (set with `wrangler secret put`, never in wrangler.toml):
 *   WA_VERIFY_TOKEN  the verify token typed in Meta's webhook settings
 *   META_APP_SECRET  the Meta app secret, used to check X-Hub-Signature-256
 *   APPS_SCRIPT_URL  the Apps Script Web app URL (ends with /exec)
 *   RELAY_SHARED_SECRET  same value as the Script Property RELAY_SHARED_SECRET
 *
 * The shared secret travels as a top-level `relay_secret` field in the forwarded
 * JSON body, not in the URL: Apps Script cannot read request headers, and a query
 * string ends up in Cloudflare's request/subrequest logs, a body does not.
 */

const TEXT = { 'Content-Type': 'text/plain; charset=utf-8' };

function text(body, status) {
  return new Response(body, { status: status, headers: TEXT });
}

// Meta sends hub.mode, hub.verify_token and hub.challenge on GET.
export function handleVerify(url, env) {
  const p = url.searchParams;
  const expected = env.WA_VERIFY_TOKEN;
  const challenge = p.get('hub.challenge');
  if (expected && p.get('hub.mode') === 'subscribe' && timingSafeEqual(p.get('hub.verify_token') || '', expected) && challenge) {
    return text(challenge, 200);
  }
  return text('Forbidden', 403);
}

function toHex(buf) {
  return Array.from(new Uint8Array(buf), (b) => b.toString(16).padStart(2, '0')).join('');
}

// Constant time for equal-length strings; length itself is not secret.
export function timingSafeEqual(a, b) {
  if (a.length !== b.length) return false;
  let diff = 0;
  for (let i = 0; i < a.length; i++) diff |= a.charCodeAt(i) ^ b.charCodeAt(i);
  return diff === 0;
}

// Header format: "sha256=<hex HMAC-SHA256 of the raw body, keyed with the app secret>".
export async function verifySignature(rawBody, header, secret) {
  if (!secret || !header || !header.startsWith('sha256=')) return false;
  const key = await crypto.subtle.importKey(
    'raw', new TextEncoder().encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']
  );
  const mac = await crypto.subtle.sign('HMAC', key, rawBody);
  return timingSafeEqual(header.slice(7).toLowerCase(), toHex(mac));
}

// Waits before each retry: 1 attempt + 3 retries, well inside waitUntil's 30 s.
export const RETRY_DELAYS_MS = [500, 1000, 2000];

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// Meta's payload plus the shared secret; null if the body is not a JSON object.
export function withSecret(rawBody, secret) {
  let payload;
  try {
    payload = JSON.parse(new TextDecoder().decode(rawBody));
  } catch (err) {
    return null;
  }
  if (!payload || typeof payload !== 'object' || Array.isArray(payload)) return null;
  return JSON.stringify({ ...payload, relay_secret: secret });
}

// One POST. Apps Script answers with a 302 to script.googleusercontent.com; fetch follows it.
// doPost answers "OK", or "Forbidden" for a wrong secret; a script error is an HTML page.
async function attempt(body, env) {
  try {
    const res = await fetch(env.APPS_SCRIPT_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: body,
      redirect: 'follow',
    });
    const text = (await res.text()).trim();
    if (res.ok && text === 'OK') return 'ok';
    if (res.ok && text === 'Forbidden') return 'forbidden';
    return 'HTTP ' + res.status + (res.ok ? ', unexpected answer' : '');
  } catch (err) {
    return 'network error: ' + (err && err.message);
  }
}

// Returns the number of attempts made (0 if nothing could be sent).
export async function forward(rawBody, env, wait = sleep) {
  const body = withSecret(rawBody, env.RELAY_SHARED_SECRET);
  if (body === null) {
    console.error('relay: body is not a JSON object, not forwarded');
    return 0;
  }
  for (let i = 0; i <= RETRY_DELAYS_MS.length; i++) {
    if (i > 0) await wait(RETRY_DELAYS_MS[i - 1]);
    const result = await attempt(body, env);
    if (result === 'ok') return i + 1;
    if (result === 'forbidden') {
      console.error('relay: Apps Script rejected RELAY_SHARED_SECRET; not retrying');
      return i + 1;
    }
    console.error('relay: forward attempt ' + (i + 1) + '/' + (RETRY_DELAYS_MS.length + 1) + ' failed: ' + result);
  }
  console.error('relay: giving up, message not delivered to Apps Script');
  return RETRY_DELAYS_MS.length + 1;
}

export async function handleWebhook(request, env, ctx) {
  const rawBody = await request.arrayBuffer();
  const ok = await verifySignature(rawBody, request.headers.get('X-Hub-Signature-256'), env.META_APP_SECRET);
  if (!ok) return text('Forbidden', 403);
  if (!env.APPS_SCRIPT_URL || !env.RELAY_SHARED_SECRET) {
    console.error('relay: APPS_SCRIPT_URL or RELAY_SHARED_SECRET is not set');
  } else {
    // Answer Meta now; the forward (and its retries) keeps running after the response.
    ctx.waitUntil(forward(rawBody, env));
  }
  return text('OK', 200);
}

export default {
  async fetch(request, env, ctx) {
    const url = new URL(request.url);
    if (request.method === 'GET') return handleVerify(url, env);
    if (request.method === 'POST') return handleWebhook(request, env, ctx);
    return new Response('Method Not Allowed', { status: 405, headers: { ...TEXT, Allow: 'GET, POST' } });
  },
};
