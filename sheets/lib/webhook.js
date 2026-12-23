/**
 * Meta webhook helpers: GET verification and POST payload reading.
 */

// Meta sends hub.mode, hub.verify_token and hub.challenge on GET.
function verifyWebhook(params, expectedToken) {
  var p = params || {};
  if (!expectedToken) return { ok: false, body: 'Forbidden' };
  if (p['hub.mode'] === 'subscribe' && p['hub.verify_token'] === expectedToken && p['hub.challenge']) {
    return { ok: true, body: String(p['hub.challenge']) };
  }
  return { ok: false, body: 'Forbidden' };
}

// The relay (Cloudflare Worker) checks Meta's signature, then adds `relay_secret`
// to the body. Apps Script cannot read headers, so this is how doPost knows the
// request came through the relay. No expected secret configured: reject everything.
function checkRelaySecret(payload, expected) {
  if (!expected || !payload || typeof payload.relay_secret !== 'string') return false;
  var got = payload.relay_secret;
  if (got.length !== expected.length) return false;
  var diff = 0;
  for (var i = 0; i < got.length; i++) diff |= got.charCodeAt(i) ^ expected.charCodeAt(i);
  return diff === 0;
}

// Returns [{ id, from, text }] for every buyer message in the payload.
// If phoneNumberId is given, messages sent to other numbers are ignored.
function extractIncomingMessages(payload, phoneNumberId) {
  var out = [];
  if (!payload || payload.object !== 'whatsapp_business_account' || !Array.isArray(payload.entry)) {
    return out;
  }
  payload.entry.forEach(function (entry) {
    (entry.changes || []).forEach(function (change) {
      var value = change && change.value;
      if (!value || !Array.isArray(value.messages)) return;
      var meta = value.metadata || {};
      if (phoneNumberId && String(meta.phone_number_id) !== String(phoneNumberId)) return;
      value.messages.forEach(function (m) {
        if (!m || !m.from) return;
        out.push({ id: String(m.id || ''), from: String(m.from), message: m });
      });
    });
  });
  return out;
}

// @node-only-start
module.exports = { verifyWebhook: verifyWebhook, checkRelaySecret: checkRelaySecret, extractIncomingMessages: extractIncomingMessages };
// @node-only-end
