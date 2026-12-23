'use strict';
// Scripted end-to-end scenarios. Buyers reply with TEXT: 1 confirm, 2 cancel,
// 3 address change, then A / B (أ / ب) for the slot. Status values come from
// each target (adapter.states), taken from the real code:
//   core + wp-plugin: pending, confirmed, slot_chosen, cancelled, address_change, reminded, no_reply
//   sheets:           sent, awaiting_slot, confirmed, cancelled, address_change, reminded
// Message counts are asserted relative to what the target already sent, since
// the implementations differ on which steps send a message (e.g. sheets sends
// nothing on cancel).

const assert = require('node:assert/strict');
const { payloads } = require('../fake-graph/payloads');

const MIN = 60 * 1000;

const accepted = (r, what) => assert.ok(r.status >= 200 && r.status < 300, `${what}: webhook should get a 2xx, got ${r.status} ${r.body ?? ''}`);

async function status(ctx, id) { return (await ctx.order(id)).status; }

// Say something and wait until the target sent `expect` more messages.
async function sayAndWait(ctx, c, text, expect = 1, opts) {
  const before = c.inbox().length;
  accepted(await c.say(text, opts), `reply "${text}"`);
  if (expect > 0) await ctx.fake.waitForMessages(before + expect, { to: c.phone });
  else await ctx.settle();
  return c.inbox().slice(before);
}

async function firstMessage(ctx, c) {
  const [first] = await ctx.fake.waitForMessages(1, { to: c.phone });
  assert.equal(first.type, 'template', 'the first (business-initiated) message must be a template');
  return first;
}

// The reply must be ignored: no state change, no message, nothing forwarded to the seller.
async function assertIgnored(ctx, c, id, text, why) {
  const before = await ctx.order(id);
  const mails = (await ctx.target.sellerMails()).length;
  const sent = await sayAndWait(ctx, c, text, 0);
  const after = await ctx.order(id);
  assert.equal(after.status, before.status, `${why}: "${text}" must not change "${before.status}"`);
  assert.equal(sent.length, 0, `${why}: "${text}" must not trigger a message`);
  assert.equal((after.notes || []).length, (before.notes || []).length, `${why}: "${text}" must not be forwarded`);
  assert.equal((await ctx.target.sellerMails()).length, mails, `${why}: "${text}" must not e-mail the seller`);
}
const assertFinal = (ctx, c, id, text) => assertIgnored(ctx, c, id, text, 'final order');

// The seller got this text as an order / row note (immediately, all targets).
// Forward e-mails are batched: see "forward e-mails batched".
async function assertForwarded(ctx, id, text) {
  const order = await ctx.order(id);
  assert.ok((order.notes || []).some((n) => n.includes(text)), `"${text}" must be forwarded to the seller (notes: ${JSON.stringify(order.notes)})`);
}

module.exports = [
  {
    name: 'confirm + slot',
    async run(ctx) {
      const S = ctx.target.states;
      const { orderId, customer: c } = await ctx.createOrder();
      await firstMessage(ctx, c);
      assert.equal(await status(ctx, orderId), S.menu);
      await sayAndWait(ctx, c, '١'); // Arabic-Indic 1
      assert.equal(await status(ctx, orderId), S.awaitingSlot);
      await sayAndWait(ctx, c, 'ب'); // Arabic B = evening
      const order = await ctx.order(orderId);
      assert.equal(order.status, S.done);
      assert.equal(order.slot, ctx.target.slotValue('evening'));
    },
  },

  {
    name: 'same answer twice',
    async run(ctx) {
      const S = ctx.target.states;
      const { orderId, customer: c } = await ctx.createOrder();
      await firstMessage(ctx, c);
      await sayAndWait(ctx, c, '1');
      await assertIgnored(ctx, c, orderId, '1', '1 then 1');
      await assertIgnored(ctx, c, orderId, '١', '1 then ١');
      await sayAndWait(ctx, c, 'A');
      assert.equal(await status(ctx, orderId), S.done);
      await assertIgnored(ctx, c, orderId, 'A', 'A then A');
      await assertIgnored(ctx, c, orderId, 'أ', 'A then أ');
      await assertIgnored(ctx, c, orderId, '1', 'slot chosen then 1');
      assert.equal((await ctx.order(orderId)).slot, ctx.target.slotValue('morning'));
    },
  },

  {
    name: 'change of mind',
    async run(ctx) {
      const S = ctx.target.states;
      for (const [label, before] of [['1 then 2', ['1']], ['slot chosen then 2', ['1', 'B']]]) {
        const { orderId, customer: c } = await ctx.createOrder();
        await firstMessage(ctx, c);
        for (const t of before) await sayAndWait(ctx, c, t);
        const mails = (await ctx.target.sellerMails()).length;
        await sayAndWait(ctx, c, '٢', ctx.target.sendsOnCancel ? 1 : 0);
        assert.equal(await status(ctx, orderId), S.cancelled, `${label}: order cancelled`);
        const sellerMails = (await ctx.target.sellerMails()).slice(mails);
        assert.equal(sellerMails.length, 1, `${label}: the seller is notified once`);
        assert.ok(sellerMails[0].body.replace(/\D/g, '').includes(c.phone.slice(-8)), `${label}: the notification names the buyer phone`);
        await assertFinal(ctx, c, orderId, '1');
      }
    },
  },

  {
    name: 'free text and media',
    async run(ctx) {
      const S = ctx.target.states;
      const { orderId, customer: c } = await ctx.createOrder();
      await firstMessage(ctx, c);
      const [help] = await sayAndWait(ctx, c, 'شنوة هذا؟');
      assert.equal(help.type, 'text', 'one short help message (plain text, the buyer just wrote)');
      assert.match(help.body.text.body, /1[\s\S]*2[\s\S]*3/, 'the help message lists 1, 2 and 3');
      await assertForwarded(ctx, orderId, 'شنوة هذا؟');
      for (const [type, content, text] of [
        ['text', null, '👍'],
        ['audio', { id: 'v1', voice: true }, '[voice]'],
        ['image', { id: 'i1', caption: 'here' }, '[image]'],
        ['sticker', { id: 's1' }, '[sticker]'],
      ]) {
        const before = c.inbox().length;
        accepted(type === 'text' ? await c.say(text) : await c.send(type, content), text);
        await ctx.settle();
        assert.equal(c.inbox().length, before, `no second help message (${text})`);
        await assertForwarded(ctx, orderId, text);
      }
      assert.equal(await status(ctx, orderId), S.menu, 'free text does not change the order');
      await sayAndWait(ctx, c, '1');
      assert.equal(await status(ctx, orderId), S.awaitingSlot, 'the menu still works afterwards');
    },
  },

  {
    name: 'invalid slot answer',
    async run(ctx) {
      const S = ctx.target.states;
      const { orderId, customer: c } = await ctx.createOrder();
      await firstMessage(ctx, c);
      await sayAndWait(ctx, c, '1');
      const [again] = await sayAndWait(ctx, c, 'C');
      assert.ok(again, 'the slot question is asked again once');
      assert.equal(await status(ctx, orderId), S.awaitingSlot);
      const sent = await sayAndWait(ctx, c, 'D', 0);
      assert.equal(sent.length, 0, 'the second invalid answer is not asked again');
      await assertForwarded(ctx, orderId, 'D');
      assert.equal(await status(ctx, orderId), S.awaitingSlot);
      await sayAndWait(ctx, c, 'ب');
      const order = await ctx.order(orderId);
      assert.equal(order.status, S.done);
      assert.equal(order.slot, ctx.target.slotValue('evening'));
    },
  },

  {
    name: 'forward e-mails batched',
    async run(ctx) {
      if (!ctx.target.forwardsByMail) return { skip: 'this target does not e-mail forwarded messages' };
      const { customer: c } = await ctx.createOrder();
      await firstMessage(ctx, c);
      const before = (await ctx.target.sellerMails()).length;
      // This buyer's e-mails only: other orders' waiting messages may be flushed by the same tick.
      const mails = async () => (await ctx.target.sellerMails()).slice(before).filter((x) => x.body.replace(/\D/g, '').includes(c.phone.slice(-8)) || /summary|ملخص|Résumé|COD confirmations/i.test(x.subject));
      const tick = async () => { await ctx.target.runScheduler(); await ctx.settle(); };
      await sayAndWait(ctx, c, 'first question'); // + the help message
      let m = await mails();
      assert.equal(m.length, 1, 'the first forwarded message is e-mailed at once');
      assert.ok(m[0].body.includes('first question'));
      accepted(await c.say('second message'), 'second message');
      accepted(await c.send('audio', { id: 'v2', voice: true }), 'voice');
      await ctx.settle();
      await tick();
      assert.equal((await mails()).length, 1, 'no second forward e-mail for this order within the hour');
      await ctx.target.advanceClock(61 * MIN);
      await tick();
      m = await mails();
      assert.equal(m.length, 2, `after the hour, the waiting messages go out in one e-mail (got: ${JSON.stringify(m.map((x) => x.subject))})`);
      assert.ok(m[1].body.includes('second message') && m[1].body.includes('[voice]'), 'the batch holds every waiting message');
      assert.ok(!m[1].body.includes('first question'), 'already e-mailed messages are not repeated');
      await tick();
      assert.equal((await mails()).length, 2, 'nothing left to send');
      await ctx.target.runDailySummary();
      await ctx.settle();
      m = await mails();
      const summary = m[m.length - 1];
      for (const t of ['first question', 'second message', '[voice]']) assert.ok(summary.body.includes(t), `the daily summary lists "${t}"`);
    },
  },

  {
    name: 'shipped row is closed',
    async run(ctx) {
      if (!ctx.target.markShipped) return { skip: 'no Shipped checkbox on this target (WordPress: completed orders are closed, see "no open order")' };
      const S = ctx.target.states;
      const { orderId, customer: c } = await ctx.createOrder();
      await firstMessage(ctx, c);
      await sayAndWait(ctx, c, '1');
      await sayAndWait(ctx, c, 'A');
      await ctx.target.markShipped(orderId);
      for (const t of ['2', 'where is my parcel?']) await assertIgnored(ctx, c, orderId, t, 'shipped row');
      accepted(await c.send('audio', { id: 'v3', voice: true }), 'voice');
      await ctx.settle();
      assert.equal(await status(ctx, orderId), S.done, 'a shipped row is never changed');
      const before = (await ctx.target.sellerMails()).length;
      await ctx.target.runScheduler();
      await ctx.settle();
      assert.equal((await ctx.target.sellerMails()).length, before, 'messages to a shipped row are not e-mailed one by one');
      await ctx.target.runDailySummary();
      await ctx.settle();
      const summary = (await ctx.target.sellerMails()).pop();
      for (const t of ['where is my parcel?', '[voice]']) assert.ok(summary.body.includes(t), `the daily summary lists "${t}"`);
    },
  },

  {
    name: 'no open order',
    async run(ctx) {
      const { orderId, customer: buyer } = await ctx.createOrder();
      await firstMessage(ctx, buyer);
      const before = await ctx.order(orderId);
      const mails = (await ctx.target.sellerMails()).length;
      const stranger = new (require('../lib/customer').Customer)(ctx.fake, '21690000001', 'Stranger');
      for (const t of ['1', '2', '3', 'A', 'hello']) accepted(await stranger.say(t), `stranger "${t}"`);
      accepted(await stranger.send('audio', { id: 'v9', voice: true }), 'stranger voice');
      await ctx.settle();
      assert.equal(stranger.inbox().length, 0, 'nothing is sent to a number without an open order');
      assert.equal((await ctx.target.sellerMails()).length, mails, 'the seller is not bothered');
      const after = await ctx.order(orderId);
      assert.equal(after.status, before.status, 'other orders are untouched');
      assert.deepEqual(after.notes || [], before.notes || []);
    },
  },

  {
    name: 'cancel',
    async run(ctx) {
      const { orderId, customer: c } = await ctx.createOrder();
      await firstMessage(ctx, c);
      await sayAndWait(ctx, c, '2', ctx.target.sendsOnCancel ? 1 : 0);
      assert.equal(await status(ctx, orderId), ctx.target.states.cancelled);
      await assertFinal(ctx, c, orderId, '1');
    },
  },

  {
    name: 'address change',
    async run(ctx) {
      const { orderId, customer: c } = await ctx.createOrder();
      await firstMessage(ctx, c);
      const mailsBefore = (await ctx.target.sellerMails()).length;
      const [ack] = await sayAndWait(ctx, c, '3');
      assert.equal(ack.type, 'text', 'the buyer gets a plain-text acknowledgement (inside the 24h window)');
      assert.equal(await status(ctx, orderId), ctx.target.states.addressChange);
      const mails = (await ctx.target.sellerMails()).slice(mailsBefore);
      assert.equal(mails.length, 1, 'the seller is e-mailed once about the address change');
      assert.ok(mails[0].body.replace(/\D/g, '').includes(c.phone.slice(-8)), 'the seller e-mail contains the buyer phone');
      await assertFinal(ctx, c, orderId, '1');
    },
  },

  {
    name: 'no reply + reminder',
    async run(ctx) {
      const S = ctx.target.states;
      const delayMin = ctx.target.reminderDelayMinutes;
      const { orderId, customer: c } = await ctx.createOrder();
      await firstMessage(ctx, c);
      const tick = async () => { await ctx.target.runScheduler(); await ctx.settle(); };

      await tick();
      assert.equal(c.inbox().length, 1, 'no reminder right after the order');
      await ctx.target.advanceClock((delayMin - 1) * MIN);
      await tick();
      assert.equal(c.inbox().length, 1, `no reminder before ${delayMin} minutes`);
      await ctx.target.advanceClock(2 * MIN);
      await ctx.target.runScheduler();
      const inbox = await ctx.fake.waitForMessages(2, { to: c.phone });
      assert.equal(inbox[1].type, 'template', 'the reminder must be a template (no reply, so the 24h window is closed)');
      assert.equal(await status(ctx, orderId), S.reminded);
      await tick();
      assert.equal(c.inbox().length, 2, 'running the scheduler again must not send a second reminder');

      if (S.noReply) {
        await ctx.target.advanceClock((delayMin + 1) * MIN);
        await tick();
        assert.equal(await status(ctx, orderId), S.noReply, 'one more delay after the reminder: no_reply');
        assert.equal(c.inbox().length, 2, 'no_reply sends nothing');
      }

      // A late answer still works, here as a swipe-reply to the reminder.
      await sayAndWait(ctx, c, ' 1 ', 1, { replyTo: inbox[1] });
      assert.equal(await status(ctx, orderId), S.awaitingSlot);
      await sayAndWait(ctx, c, 'أ'); // Arabic alef with hamza = morning
      const order = await ctx.order(orderId);
      assert.equal(order.status, S.done);
      assert.equal(order.slot, ctx.target.slotValue('morning'));
    },
  },

  {
    name: 'duplicate webhook',
    async run(ctx) {
      const S = ctx.target.states;
      const { orderId, customer: c } = await ctx.createOrder();
      const first = await firstMessage(ctx, c);
      // Meta retries a delivery with the same message id. Free text shows a double handling
      // (help message, forward to the seller), unlike a repeated "1", which the rules ignore anyway.
      const freeText = c.build('wach?');
      for (const n of [1, 2, 3]) accepted(await ctx.fake.sendWebhook(freeText), `free text delivery #${n}`);
      await ctx.settle();
      assert.equal(c.inbox().length, 2, `free text delivered 3 times must get one help message (got ${c.inbox().length - 1})`);
      const forwards = (await ctx.order(orderId)).notes.filter((n) => n.includes('wach?')).length;
      assert.equal(forwards, 1, `free text delivered 3 times must be forwarded once (got ${forwards})`);

      const confirm = c.build('1');
      for (const n of [1, 2, 3]) accepted(await ctx.fake.sendWebhook(confirm), `delivery #${n}`);
      await ctx.settle();
      assert.equal(await status(ctx, orderId), S.awaitingSlot);
      const afterConfirm = c.inbox().length;
      assert.equal(afterConfirm, 3, `"1" delivered 3 times must be handled once (expected 3 outbound messages, got ${afterConfirm})`);

      for (const st of ['sent', 'delivered', 'read']) {
        accepted(await ctx.fake.sendWebhook(payloads.status(ctx.fake.phoneNumberId, { recipient: c.phone, messageId: first.id, status: st })), `status ${st}`);
      }
      await ctx.settle();
      assert.equal(c.inbox().length, afterConfirm, 'status callbacks must not trigger messages');

      const slot = c.build('A');
      accepted(await ctx.fake.sendWebhook(slot), 'slot delivery #1');
      accepted(await ctx.fake.sendWebhook(slot), 'slot delivery #2');
      await ctx.settle();
      const order = await ctx.order(orderId);
      assert.equal(order.status, S.done);
      assert.equal(order.slot, ctx.target.slotValue('morning'));
      assert.equal(c.inbox().length, afterConfirm + 1, 'the duplicated slot reply is handled once');
    },
  },

  {
    name: 'concurrent duplicate webhook',
    async run(ctx) {
      const { orderId, customer: c } = await ctx.createOrder();
      await firstMessage(ctx, c);
      // The first delivery and its retries arrive at the same time (overlapping requests).
      const confirm = c.build('1');
      (await Promise.all([1, 2, 3, 4].map(() => ctx.fake.sendWebhook(confirm)))).forEach((r, i) => accepted(r, `concurrent delivery #${i + 1}`));
      await ctx.settle();
      assert.equal(await status(ctx, orderId), ctx.target.states.awaitingSlot);
      assert.equal(c.inbox().length, 2, `4 concurrent copies of "1" must be handled once (expected 2 outbound messages, got ${c.inbox().length})`);
    },
  },

  {
    name: 'bad signature',
    async run(ctx) {
      const S = ctx.target.states;
      const { orderId, customer: c } = await ctx.createOrder();
      await firstMessage(ctx, c);
      const payload = c.build('1');
      for (const signature of ['invalid', 'missing', 'tampered']) {
        const r = await ctx.fake.sendWebhook(payload, { signature });
        assert.ok([401, 403].includes(r.status), `${signature} signature: expected 401/403, got ${r.status} ${r.body ?? ''}`);
      }
      await ctx.settle();
      assert.equal(c.inbox().length, 1, 'rejected webhooks must not trigger messages');
      assert.equal(await status(ctx, orderId), S.menu, 'rejected webhooks must not change the order');
      // The same payload correctly signed is accepted: the rejections were about the signature.
      accepted(await ctx.fake.sendWebhook(payload), 'valid signature');
      await ctx.fake.waitForMessages(2, { to: c.phone });
      assert.equal(await status(ctx, orderId), S.awaitingSlot);
    },
  },

  {
    name: 'GET verification',
    async run(ctx) {
      const challenge = String(1000000000 + Math.floor(Math.random() * 1e9));
      const q = (token) => ({ 'hub.mode': 'subscribe', 'hub.verify_token': token, 'hub.challenge': challenge });
      const bad = await ctx.target.verifyWebhook(q('wrong-token'));
      if (ctx.target.canSetStatus) assert.equal(bad.status, 403, 'wrong verify token must get 403');
      assert.notEqual(bad.body, challenge, 'wrong verify token must not echo the challenge');
      const good = await ctx.target.verifyWebhook(q(ctx.env.verifyToken));
      assert.equal(good.status, 200);
      // Meta compares the body byte-for-byte: a JSON string ("\"123\"") fails the subscription.
      assert.equal(good.body, challenge, `body must be the raw hub.challenge, got ${JSON.stringify(good.body)}`);
      assert.match(String(good.contentType), /^text\/plain/, `Content-Type must be text/plain, got ${good.contentType}`);
    },
  },
];
