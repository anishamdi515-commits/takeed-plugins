'use strict';
// Builders for WhatsApp Cloud API webhook payloads (as Meta posts them) and
// helpers to read the reply options out of an outbound message.

const crypto = require('node:crypto');

const WABA_ID = '200000000000002';
const DISPLAY_PHONE = '15550000000';
let seq = 0;

const sign = (rawBody, secret) => `sha256=${crypto.createHmac('sha256', secret).update(rawBody, 'utf8').digest('hex')}`;
const inboundId = () => `wamid.IN${Buffer.from(`${Date.now()}:${++seq}:${crypto.randomBytes(3).toString('hex')}`).toString('base64url')}`;
const ts = () => String(Math.floor(Date.now() / 1000));

function envelope(phoneNumberId, value) {
  return {
    object: 'whatsapp_business_account',
    entry: [{
      id: WABA_ID,
      changes: [{
        field: 'messages',
        value: {
          messaging_product: 'whatsapp',
          metadata: { display_phone_number: DISPLAY_PHONE, phone_number_id: phoneNumberId },
          ...value,
        },
      }],
    }],
  };
}

function inbound(phoneNumberId, { from, name = 'E2E Customer', contextId, id = inboundId(), ...msg }) {
  return envelope(phoneNumberId, {
    contacts: [{ profile: { name }, wa_id: from }],
    messages: [{
      from,
      id,
      timestamp: ts(),
      ...(contextId ? { context: { from: DISPLAY_PHONE, id: contextId } } : {}),
      ...msg,
    }],
  });
}

const payloads = {
  // Tap on a quick-reply button of a template message.
  templateButton: (pnid, { from, contextId, payload, text, name }) =>
    inbound(pnid, { from, name, contextId, type: 'button', button: { payload, text: text || payload } }),
  // Tap on a reply button of an interactive message.
  buttonReply: (pnid, { from, contextId, id, title, name }) =>
    inbound(pnid, { from, name, contextId, type: 'interactive', interactive: { type: 'button_reply', button_reply: { id, title } } }),
  // Row picked in an interactive list message.
  listReply: (pnid, { from, contextId, id, title, description, name }) =>
    inbound(pnid, { from, name, contextId, type: 'interactive', interactive: { type: 'list_reply', list_reply: { id, title, ...(description ? { description } : {}) } } }),
  text: (pnid, { from, body, contextId, name }) =>
    inbound(pnid, { from, name, contextId, type: 'text', text: { body } }),
  // Non-text message: audio (voice note), image, sticker, video, … ; content is the type's object.
  media: (pnid, { from, type, content, contextId, name }) =>
    inbound(pnid, { from, name, contextId, type, [type]: content || { id: `media-${crypto.randomBytes(4).toString('hex')}`, mime_type: 'application/octet-stream' } }),
  // Delivery status update for one of our outbound messages.
  status: (pnid, { recipient, messageId, status = 'delivered' }) =>
    envelope(pnid, {
      statuses: [{
        id: messageId,
        status,
        timestamp: ts(),
        recipient_id: recipient,
        ...(status === 'read' ? {} : { conversation: { id: crypto.randomBytes(8).toString('hex'), origin: { type: 'utility' } }, pricing: { billable: true, pricing_model: 'CBP', category: 'utility' } }),
      }],
    }),
};

// Reply options a customer can tap in an outbound message.
// kind: 'template_button' | 'button' | 'list'
function replyOptions(message) {
  const b = message.body || message;
  if (b.type === 'template') {
    return (b.template.components || [])
      .filter((c) => c.type === 'button' && c.sub_type === 'quick_reply')
      .map((c) => {
        const payload = c.parameters?.find((p) => p.type === 'payload')?.payload;
        return { kind: 'template_button', id: payload, title: payload };
      })
      .filter((o) => o.id);
  }
  if (b.type === 'interactive' && b.interactive.type === 'button') {
    return b.interactive.action.buttons.map((x) => ({ kind: 'button', id: x.reply.id, title: x.reply.title }));
  }
  if (b.type === 'interactive' && b.interactive.type === 'list') {
    return b.interactive.action.sections.flatMap((s) => s.rows).map((r) => ({ kind: 'list', id: r.id, title: r.title }));
  }
  return [];
}

const findOption = (message, re) => replyOptions(message).find((o) => re.test(o.id) || re.test(o.title));

module.exports = { payloads, replyOptions, findOption, sign, inboundId, WABA_ID };
