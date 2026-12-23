'use strict';
// Simulated WhatsApp buyer. Buyers answer by typing text (1 / 2 / 3, then
// A / B or أ / ب), optionally as a swipe-reply to one of our messages
// (which adds context.id, like the real app).

const { payloads } = require('../fake-graph/payloads');

class Customer {
  constructor(fake, phone, name = 'E2E Buyer') {
    this.fake = fake;
    this.phone = phone;
    this.name = name;
  }

  inbox() { return this.fake.messagesTo(this.phone); }

  last() { const i = this.inbox(); return i[i.length - 1] || null; }

  // Webhook payload for a typed message (not sent).
  build(text, { replyTo } = {}) {
    return payloads.text(this.fake.phoneNumberId, { from: this.phone, name: this.name, body: text, contextId: replyTo?.id });
  }

  say(text, opts = {}) {
    return this.fake.sendWebhook(this.build(text, opts), opts);
  }

  // Voice note, image, sticker, reaction, … (type as in the Cloud API webhook).
  send(type, content, opts = {}) {
    const payload = payloads.media(this.fake.phoneNumberId, { from: this.phone, name: this.name, type, content, contextId: opts.replyTo?.id });
    return this.fake.sendWebhook(payload, opts);
  }
}

module.exports = { Customer };
