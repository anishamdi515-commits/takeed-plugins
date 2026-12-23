'use strict';
// Shared helpers: one browser-like HTTP session, and the two checkouts (classic shortcode, block/Store API).
const net = require('node:net');
const assert = require('node:assert/strict');

const freePort = () => new Promise((resolve, reject) => {
  const s = net.createServer();
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
  s.on('error', reject);
});

/** fetch with a cookie jar (one browser session). */
function session(base) {
  const jar = new Map();
  const cookieHeader = () => [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
  async function request(url, opts = {}) {
    const headers = { ...(opts.headers || {}) };
    if (jar.size) headers.cookie = cookieHeader();
    const res = await fetch(url.startsWith('http') ? url : base + url, { ...opts, headers, redirect: 'manual' });
    for (const c of res.headers.getSetCookie()) {
      const [pair] = c.split(';');
      const i = pair.indexOf('=');
      const name = pair.slice(0, i);
      const value = pair.slice(i + 1);
      if (value === 'deleted' || value === '') jar.delete(name); else jar.set(name, value);
    }
    const buf = await res.text(); // always read the body (undici asserts on unread ones)
    // A browser follows GET redirects (page_id -> pretty permalink, add-to-cart -> cart).
    if ([301, 302, 303].includes(res.status) && (!opts.method || opts.method === 'GET') && (opts.hops || 0) < 4 && !opts.noFollow) {
      return request(res.headers.get('location'), { ...opts, hops: (opts.hops || 0) + 1 });
    }
    return { status: res.status, headers: res.headers, text: async () => buf, json: async () => JSON.parse(buf) };
  }
  return { request, jar };
}

// ---------------------------------------------------------------- checkouts

const billing = (phone, email, name = ['Amira', 'Test']) => ({
  first_name: name[0], last_name: name[1], address_1: '1 Rue Test', address_2: '', city: 'Tunis', state: 'Tunis', postcode: '1000', country: 'TN', email, phone,
});

/** Classic shortcode checkout: add to cart, open /checkout/, ask update_order_review, submit wc-ajax=checkout. */
async function classicCheckout(env, { phone, email, method = 'cod', name = ['Amira', 'Test'] }) {
  const s = session(env.base);
  const add = await s.request(`/?add-to-cart=${env.product}`);
  assert.ok(add.status < 400, `add-to-cart ${add.status}`);
  const page = await s.request('/?page_id=' + env.pages.classic);
  const html = await page.text();
  const nonce = (html.match(/name="woocommerce-process-checkout-nonce"[^>]*value="([^"]+)"/) || html.match(/value="([^"]+)"[^>]*name="woocommerce-process-checkout-nonce"/) || [])[1];
  const reviewNonce = (html.match(/"update_order_review_nonce":"([^"]+)"/) || [])[1];
  assert.ok(nonce && reviewNonce, `checkout page has no nonces (status ${page.status}, ${html.length} bytes)`);

  const fields = {
    billing_first_name: name[0], billing_last_name: name[1], billing_country: 'TN', billing_address_1: '1 Rue Test', billing_city: 'Tunis', billing_state: 'Tunis', billing_postcode: '1000',
    billing_phone: phone, billing_email: email, payment_method: method, terms: 'on', 'woocommerce-process-checkout-nonce': nonce, _wp_http_referer: '/',
  };
  const form = new URLSearchParams(fields);

  // What the buyer sees while typing: payment methods after update_order_review.
  const rev = await s.request('/?wc-ajax=update_order_review', {
    method: 'POST',
    headers: { 'content-type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ security: reviewNonce, payment_method: method, country: 'TN', state: 'Tunis', postcode: '1000', city: 'Tunis', address: '1 Rue Test', s_country: 'TN', s_state: 'Tunis', s_postcode: '1000', s_city: 'Tunis', s_address: '1 Rue Test', has_full_address: 'true', post_data: form.toString() }),
  });
  const revJson = await rev.json();
  const payment = (revJson.fragments && revJson.fragments['.woocommerce-checkout-payment']) || '';
  const reviewHtml = JSON.stringify(revJson.fragments || {});

  const res = await s.request('/?wc-ajax=checkout', { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: form });
  const text = await res.text();
  let out;
  try { out = JSON.parse(text.slice(text.indexOf('{'))); } catch { throw new Error(`checkout answer is not JSON: ${text.slice(0, 300)}`); }
  const orderId = out.redirect ? Number((out.redirect.match(/order-received\/(\d+)/) || out.redirect.match(/order_id=(\d+)/) || [])[1]) : 0;
  return {
    placed: out.result === 'success',
    orderId,
    message: String(out.messages || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim(),
    refreshScript: /#billing_phone, #billing_email/.test(html),
    codOffered: /payment_method_cod/.test(payment),
    bacsOffered: /payment_method_bacs/.test(payment),
    noticeShown: /woocommerce-info takrg-notice/.test(reviewHtml),
    debug: Object.keys(revJson.fragments || {}).join(',') + ' / ' + JSON.stringify(revJson).slice(0, 400),
  };
}

/** Block checkout: the Store API requests the Checkout block sends. */
async function blockCheckout(env, { phone, email, method = 'cod', name = ['Amira', 'Test'] }) {
  const s = session(env.base);
  const api = (route) => `/?rest_route=/wc/store/v1${route}`;
  const first = await s.request(api('/cart'));
  const nonce = first.headers.get('nonce');
  const token = first.headers.get('cart-token');
  assert.ok(nonce && token, `Store API sent no Nonce / Cart-Token (status ${first.status})`);
  const headers = { 'content-type': 'application/json', nonce, 'cart-token': token };
  const add = await s.request(api('/cart/add-item'), { method: 'POST', headers, body: JSON.stringify({ id: env.product, quantity: 1 }) });
  assert.equal(add.status, 201 === add.status ? 201 : 200, `add-item ${add.status}`);
  // The block checkout sends the customer data as soon as it is typed (update-customer), then reads the cart.
  const upd = await s.request(api('/cart/update-customer'), { method: 'POST', headers, body: JSON.stringify({ billing_address: billing(phone, email, name), shipping_address: billing(phone, email, name) }) });
  const updJson = await upd.json();
  assert.ok(upd.status < 300, `update-customer ${upd.status} ${JSON.stringify(updJson).slice(0, 300)}`);
  const cart = await (await s.request(api('/cart'), { headers })).json();
  const methods = cart.payment_methods || updJson.payment_methods || [];

  const res = await s.request(api('/checkout'), { method: 'POST', headers, body: JSON.stringify({ billing_address: billing(phone, email, name), shipping_address: billing(phone, email, name), payment_method: method, customer_note: '', create_account: false, extensions: {} }) });
  const out = await res.json();
  return {
    placed: res.status === 200 && !!out.order_id,
    orderId: out.order_id || 0,
    status: res.status,
    message: String(out.message || '').replace(/<[^>]+>/g, ' ').trim(),
    errorCode: out.code || '',
    codOffered: methods.includes('cod'),
    bacsOffered: methods.includes('bacs'),
    methods,
  };
}


module.exports = { freePort, session, classicCheckout, blockCheckout };
