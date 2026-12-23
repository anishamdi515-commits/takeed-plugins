'use strict';
const net = require('node:net');
const http = require('node:http');

const freePort = () => new Promise((resolve, reject) => {
  const s = net.createServer();
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
  s.on('error', reject);
});

/** fetch with a cookie jar (one browser session); always reads the body; follows GET redirects. */
function session(base) {
  const jar = new Map();
  async function request(url, opts = {}) {
    const headers = { ...(opts.headers || {}) };
    if (jar.size) headers.cookie = [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
    const res = await fetch(url.startsWith('http') ? url : base + url, { ...opts, headers, redirect: 'manual' });
    for (const c of res.headers.getSetCookie()) {
      const [pair] = c.split(';');
      const i = pair.indexOf('=');
      const [name, value] = [pair.slice(0, i), pair.slice(i + 1)];
      if (value === 'deleted' || value === '') jar.delete(name); else jar.set(name, value);
    }
    const buf = await res.text();
    if ([301, 302, 303].includes(res.status) && (!opts.method || opts.method === 'GET') && (opts.hops || 0) < 4 && !opts.noFollow) {
      return request(res.headers.get('location'), { ...opts, hops: (opts.hops || 0) + 1 });
    }
    return { status: res.status, headers: res.headers, text: async () => buf, json: async () => JSON.parse(buf) };
  }
  return { request };
}

/**
 * The mock web: every kind of answer a real site gives to a link checker. Listens on 0.0.0.0 so that the hosts
 * 127.0.0.2 ... 127.0.0.N are twenty different "sites" on one machine.
 *   /ok/N        200
 *   /redir/N     301 -> /ok/redir-N
 *   /gone/N      404
 *   /headblock/N HEAD 403, GET 200 (a site that refuses HEAD)
 *   /cf/N        403 with a Cloudflare challenge page
 *   /rate/N      429
 *   /unavail/N   503
 *   /err500/N    500
 *   /robot/N     HEAD 403, GET 200 with an Amazon-style captcha page
 *   /flaky/N     404 until /__control?flaky=ok, then 200
 *   /slow/N      answers after 12 s (the plugin waits 10 s)
 */
function mockWeb(port) {
  const state = { flaky: 'fail', requests: 0, byMethod: {}, ua: new Set(), ranges: 0, maxOpenPerHost: 0, open: {}, log: [] };
  const server = http.createServer((req, res) => {
    const host = req.socket.localAddress;
    state.open[host] = (state.open[host] || 0) + 1;
    state.maxOpenPerHost = Math.max(state.maxOpenPerHost, state.open[host]);
    res.on('close', () => { state.open[host] -= 1; });
    state.requests += 1;
    state.byMethod[req.method] = (state.byMethod[req.method] || 0) + 1;
    const isControl = req.url.startsWith('/__');
    if (req.headers['user-agent'] && !isControl) state.ua.add(req.headers['user-agent']);
    if (req.headers.range) state.ranges += 1;
    const url = new URL(req.url, 'http://x');
    const [, kind, n] = url.pathname.split('/');
    const send = (code, body = '', headers = {}) => { res.writeHead(code, { 'content-type': 'text/html', ...headers }); res.end(req.method === 'HEAD' ? undefined : body); };
    switch (kind) {
      case '__control': state.flaky = url.searchParams.get('flaky') || state.flaky; return send(200, 'ok');
      case '__stats': res.writeHead(200, { 'content-type': 'application/json' }); return res.end(JSON.stringify({ ...state, ua: [...state.ua], open: undefined }));
      case 'ok': return send(200, '<html>ok</html>');
      case 'redir': return send(301, '', { location: `/ok/redir-${n}` });
      case 'gone': return send(404, '<h1>Not found</h1>');
      case 'headblock': return req.method === 'HEAD' ? send(403) : send(200, '<html>fine</html>');
      case 'cf': return send(403, '<!DOCTYPE html><title>Just a moment...</title>', { 'cf-mitigated': 'challenge', server: 'cloudflare' });
      case 'rate': return send(429, 'slow down');
      case 'unavail': return send(503, 'busy');
      case 'err500': return send(500, 'oops');
      case 'robot': return req.method === 'HEAD' ? send(403) : send(200, '<title>Robot Check</title>Type the characters you see in this image');
      case 'flaky': return state.flaky === 'ok' ? send(200, 'back') : send(404, 'gone');
      case 'slow': return void setTimeout(() => send(200, 'late'), 12000);
      default: return send(404, 'unknown');
    }
  });
  return new Promise((resolve) => server.listen(port, '0.0.0.0', () => resolve({ server, state })));
}

module.exports = { freePort, session, mockWeb };
