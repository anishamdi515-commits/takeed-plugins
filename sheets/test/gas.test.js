const { makeEnv, webhookEvent } = require('./gasMocks');

// Webhook event for a non-text message (audio, image, sticker, reaction, ...).
function mediaEvent(from, type, id, content = {}) {
  return { postData: { contents: JSON.stringify({ object: 'whatsapp_business_account', relay_secret: 'relay-secret', entry: [{ changes: [{ field: 'messages', value: {
    metadata: { phone_number_id: 'PNID' }, messages: [{ from, id, type, [type]: content }]
  } }] }] }) } };
}

const HEADER = ['Timestamp', 'Name', 'Phone', 'Product', 'Price', 'Address'];
const C = { WA_ID: 7, STATUS: 8, SLOT: 9, SENT_AT: 10, REMINDER_AT: 11, LAST_REPLY: 12, UPDATED: 13, NOTE: 14, FLAGS: 15, SHIPPED: 16 };
const M = { AT: 1, ROW: 2, TEXT: 5, MAILED: 6 }; // "Messages" sheet columns
const HOUR = 3600 * 1000;

function envWithOrder(phone = '22 123 456', opts = {}) {
  const env = makeEnv({ rows: [HEADER, [new Date(), 'Ali', phone, 'Shoes', '45', 'Rue 1\nSousse']], ...opts });
  env.ctx.onFormSubmit({ range: env.sheet.getRange(2, 1) });
  return env;
}

describe('dist/Code.gs is up to date', () => {
  test('matches a fresh build', () => {
    const fs = require('fs');
    const path = require('path');
    const { build } = require('../build');
    expect(fs.readFileSync(path.join(__dirname, '..', 'dist', 'Code.gs'), 'utf8')).toBe(build());
  });
  test('contains no require or module.exports', () => {
    const { build } = require('../build');
    expect(build()).not.toMatch(/require\(|module\.exports/);
  });
});

describe('onFormSubmit (new order)', () => {
  test('normalises the phone, sends the confirmation template, colours the row', () => {
    const env = envWithOrder();
    expect(env.sheet.cell(2, C.WA_ID)).toBe('21622123456');
    expect(env.sheet.cell(2, C.STATUS)).toBe('sent');
    expect(env.sheet.cell(2, C.SENT_AT)).toBeInstanceOf(Date);
    expect(env.sheet.backgrounds[2]).toBe('#fff4c2');
    expect(env.fetches).toHaveLength(1);
    const f = env.fetches[0];
    expect(f.url).toBe('https://graph.facebook.com/v23.0/PNID/messages');
    expect(f.opts.headers.Authorization).toBe('Bearer TEST_TOKEN');
    expect(f.body.template.name).toBe('cod_order_confirmation');
    expect(f.body.template.language.code).toBe('en');
    expect(f.body.template.components[0].parameters.map((p) => p.text)).toEqual(['Ali', 'Boutique Test', 'Shoes', '45', 'Rue 1 Sousse']);
  });

  test('darija uses the _tn template with the ar code', () => {
    const env = envWithOrder('22123456', { props: { TEMPLATE_LANG: 'tn' } });
    expect(env.fetches[0].body.template).toMatchObject({ name: 'cod_order_confirmation_tn', language: { code: 'ar' } });
  });

  test('invalid phone: no message, red row, note', () => {
    const env = envWithOrder('12345');
    expect(env.fetches).toHaveLength(0);
    expect(env.sheet.cell(2, C.STATUS)).toBe('invalid_phone');
    expect(env.sheet.backgrounds[2]).toBe('#e06666');
    expect(env.sheet.cell(2, C.NOTE)).toContain('Invalid phone');
  });

  test('API error: status failed with the error in the note', () => {
    const env = envWithOrder('22123456', { fetchCode: 400 });
    expect(env.sheet.cell(2, C.STATUS)).toBe('failed');
    expect(env.sheet.cell(2, C.NOTE)).toContain('HTTP 400');
  });

  test('network exception is caught', () => {
    const env = makeEnv({ rows: [HEADER, [new Date(), 'Ali', '22123456', 'Shoes', '45', 'Rue']] });
    env.env.fetchThrows = true;
    env.ctx.onFormSubmit({ range: env.sheet.getRange(2, 1) });
    expect(env.sheet.cell(2, C.STATUS)).toBe('failed');
    expect(env.sheet.cell(2, C.NOTE)).toContain('network down');
  });

  test('a row already handled is not sent twice', () => {
    const env = envWithOrder();
    env.ctx.onFormSubmit({ range: env.sheet.getRange(2, 1) });
    expect(env.fetches).toHaveLength(1);
  });

  test('without an event it uses the last row', () => {
    const env = makeEnv({ rows: [HEADER, [new Date(), 'Ali', '22123456', 'Shoes', '45', 'Rue']] });
    env.ctx.onFormSubmit();
    expect(env.sheet.cell(2, C.STATUS)).toBe('sent');
  });
});

describe('doGet (webhook verification)', () => {
  test('returns the challenge with the right token', () => {
    const env = makeEnv();
    const out = env.ctx.doGet({ parameter: { 'hub.mode': 'subscribe', 'hub.verify_token': 'verify-me', 'hub.challenge': 'abc' } });
    expect(out.text).toBe('abc');
  });
  test('refuses a wrong token', () => {
    const env = makeEnv();
    expect(env.ctx.doGet({ parameter: { 'hub.mode': 'subscribe', 'hub.verify_token': 'no', 'hub.challenge': 'abc' } }).text).toBe('Forbidden');
  });
});

describe('doPost (buyer replies)', () => {
  test('full happy path: 1 then ب', () => {
    const env = envWithOrder();
    expect(env.ctx.doPost(webhookEvent('21622123456', ' ١ ', 'm1')).text).toBe('OK');
    expect(env.sheet.cell(2, C.STATUS)).toBe('awaiting_slot');
    expect(env.sheet.cell(2, C.LAST_REPLY)).toBe(' ١ ');
    expect(env.sheet.backgrounds[2]).toBe('#d6eaff');
    expect(env.fetches[1].body.template.name).toBe('cod_delivery_slot');
    expect(env.fetches[1].body.template.components[0].parameters.map((p) => p.text)).toEqual(['Ali', 'Shoes']);

    env.ctx.doPost(webhookEvent('21622123456', 'ب', 'm2'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('confirmed');
    expect(env.sheet.cell(2, C.SLOT)).toBe('evening');
    expect(env.sheet.backgrounds[2]).toBe('#c8f2c8');
    expect(env.fetches[2].body.template.name).toBe('cod_order_thanks');
    expect(env.fetches[2].body.template.components[0].parameters.map((p) => p.text)).toEqual(['Ali', 'Shoes', 'evening']);
  });

  test('2 cancels, no message sent', () => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', '2', 'm1'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('cancelled');
    expect(env.sheet.backgrounds[2]).toBe('#f4c7c3');
    expect(env.fetches).toHaveLength(1);
  });

  test('3: address change, buyer gets a text, seller gets an e-mail', () => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', '3', 'm1'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('address_change');
    expect(env.fetches[1].body).toMatchObject({ type: 'text', to: '21622123456' });
    expect(env.fetches[1].body.text.body).toContain('Shoes');
    expect(env.mails).toHaveLength(1);
    expect(env.mails[0].to).toBe('seller@example.com');
    expect(env.mails[0].subject).toContain('Ali');
    expect(env.mails[0].body).toContain('22 123 456');
  });

  test('seller e-mail failure is written in the note', () => {
    const env = envWithOrder();
    env.env.mailThrows = true;
    env.ctx.doPost(webhookEvent('21622123456', '3', 'm1'));
    expect(env.sheet.cell(2, C.NOTE)).toContain('quota');
  });

  test('missing SELLER_EMAIL is written in the note', () => {
    const env = envWithOrder();
    delete env.properties.SELLER_EMAIL;
    env.ctx.doPost(webhookEvent('21622123456', '3', 'm1'));
    expect(env.sheet.cell(2, C.NOTE)).toContain('SELLER_EMAIL missing');
  });

  test('a failed slot template is noted but the status still moves on', () => {
    const env = envWithOrder();
    env.env.fetchCode = 500;
    env.ctx.doPost(webhookEvent('21622123456', '1', 'm1'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('awaiting_slot');
    expect(env.sheet.cell(2, C.NOTE)).toContain('send_slot_template: HTTP 500');
  });

  test('free text, emoji and media: one help message, each one forwarded (row note now, e-mails batched)', () => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', 'hello?', 'm1'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('sent');
    expect(env.sheet.cell(2, C.LAST_REPLY)).toBe('hello?');
    expect(env.fetches).toHaveLength(2);
    expect(env.fetches[1].body).toMatchObject({ type: 'text', to: '21622123456' });
    expect(env.fetches[1].body.text.body).toBe(env.ctx.helpText('en'));
    expect(env.sheet.cell(2, C.FLAGS)).toBe('help');

    env.ctx.doPost(webhookEvent('21622123456', '👍', 'm2'));
    env.ctx.doPost(mediaEvent('21622123456', 'audio', 'm3'));
    env.ctx.doPost(mediaEvent('21622123456', 'image', 'm4'));
    env.ctx.doPost(mediaEvent('21622123456', 'sticker', 'm5'));
    expect(env.fetches).toHaveLength(2);
    expect(env.sheet.cell(2, C.NOTE)).toBe('WhatsApp: hello?\nWhatsApp: 👍\nWhatsApp: [voice]\nWhatsApp: [image]\nWhatsApp: [sticker]');
    // Only the first message was e-mailed at once; the others wait for the 1-hour gap.
    expect(env.mails).toHaveLength(1);
    expect(env.mails[0].subject).toContain('Ali');
    expect(env.mails[0].body).toContain('- hello?');
    expect(env.mails[0].body).toContain('22 123 456');
    const log = env.messages();
    expect(log.rows.slice(1).map((r) => [r[M.ROW - 1], r[M.TEXT - 1]])).toEqual([[2, 'hello?'], [2, '👍'], [2, '[voice]'], [2, '[image]'], [2, '[sticker]']]);
    expect(log.cell(2, M.MAILED)).toBeInstanceOf(Date);
    expect([3, 4, 5, 6].map((r) => log.cell(r, M.MAILED))).toEqual(['', '', '', '']);
    env.ctx.sendReminders(); // still within the hour
    expect(env.mails).toHaveLength(1);
    log.getRange(2, M.MAILED).setValue(new Date(Date.now() - HOUR - 1000)); // the first e-mail was an hour ago
    env.ctx.sendReminders();
    expect(env.mails).toHaveLength(2);
    expect(env.mails[1].body).toContain('- 👍\n- [voice]\n- [image]\n- [sticker]');
    expect([3, 4, 5, 6].every((r) => log.cell(r, M.MAILED) instanceof Date)).toBe(true);
    env.ctx.sendReminders();
    expect(env.mails).toHaveLength(2);
    expect(env.sheet.cell(2, C.STATUS)).toBe('sent');

    env.ctx.doPost(webhookEvent('21622123456', '1', 'm6'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('awaiting_slot');
  });

  test('forward e-mails are batched per order, not across orders', () => {
    const env = makeEnv({ rows: [HEADER,
      [new Date(), 'Ali', '22123456', 'Shoes', '45', 'Rue'],
      [new Date(), 'Sana', '55123456', 'Bag', '60', 'Rue']] });
    env.ctx.onFormSubmit({ range: env.sheet.getRange(2, 1) });
    env.ctx.onFormSubmit({ range: env.sheet.getRange(3, 1) });
    env.ctx.doPost(webhookEvent('21622123456', 'hello', 'a1'));
    env.ctx.doPost(webhookEvent('21655123456', 'salam', 'b1'));
    env.ctx.doPost(webhookEvent('21622123456', 'again', 'a2'));
    expect(env.mails.map((m) => m.subject)).toEqual(['Message from buyer: Ali', 'Message from buyer: Sana']);
  });

  test('a failed forward e-mail is noted and retried by the 15-minute trigger', () => {
    const env = envWithOrder();
    env.env.mailThrows = true;
    env.ctx.doPost(webhookEvent('21622123456', 'hello', 'm1'));
    expect(env.sheet.cell(2, C.NOTE)).toContain('forward_to_seller: quota');
    expect(env.messages().cell(2, M.MAILED)).toBe('');
    env.ctx.sendReminders(); // still failing: stays waiting
    expect(env.messages().cell(2, M.MAILED)).toBe('');
    env.env.mailThrows = false;
    env.ctx.sendReminders();
    expect(env.mails).toHaveLength(1);
    expect(env.mails[0].body).toContain('- hello');
    expect(env.messages().cell(2, M.MAILED)).toBeInstanceOf(Date);
  });

  test('a removed reaction is ignored', () => {
    const env = envWithOrder();
    env.ctx.doPost(mediaEvent('21622123456', 'reaction', 'm1', { emoji: '' }));
    expect(env.fetches).toHaveLength(1);
    expect(env.mails).toHaveLength(0);
    expect(env.sheet.cell(2, C.LAST_REPLY)).toBe('');
  });

  test('same answer twice: the second one sends nothing', () => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', '1', 'm1'));
    env.ctx.doPost(webhookEvent('21622123456', '1', 'm2'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('awaiting_slot');
    expect(env.fetches).toHaveLength(2);
    env.ctx.doPost(webhookEvent('21622123456', 'A', 'm3'));
    env.ctx.doPost(webhookEvent('21622123456', 'a', 'm4'));
    env.ctx.doPost(webhookEvent('21622123456', '1', 'm5'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('confirmed');
    expect(env.sheet.cell(2, C.SLOT)).toBe('morning');
    expect(env.fetches).toHaveLength(3);
    expect(env.mails).toHaveLength(0);
  });

  test.each([['after 1', ['1']], ['after the slot', ['1', 'B']]])('change of mind %s: cancelled, seller e-mailed', (label, before) => {
    const env = envWithOrder();
    before.forEach((t, i) => env.ctx.doPost(webhookEvent('21622123456', t, 'b' + i)));
    const sent = env.fetches.length;
    env.ctx.doPost(webhookEvent('21622123456', '2', 'm9'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('cancelled');
    expect(env.fetches).toHaveLength(sent);
    expect(env.mails).toHaveLength(1);
    expect(env.mails[0].subject).toContain('Cancelled after confirming');
    expect(env.mails[0].body).toContain('22 123 456');
    expect(env.mails[0].body).toContain('Do not ship');
  });

  test('invalid slot answer: slot question once more, then forwarded to the seller', () => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', '1', 'm1'));
    env.ctx.doPost(webhookEvent('21622123456', 'C', 'm2'));
    expect(env.fetches).toHaveLength(3);
    expect(env.fetches[2].body.template.name).toBe('cod_delivery_slot');
    expect(env.sheet.cell(2, C.FLAGS)).toBe('slot');
    env.ctx.doPost(webhookEvent('21622123456', 'D', 'm3'));
    expect(env.fetches).toHaveLength(3);
    expect(env.sheet.cell(2, C.NOTE)).toBe('WhatsApp: D');
    expect(env.mails).toHaveLength(1);
    env.ctx.doPost(webhookEvent('21622123456', 'ب', 'm4'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('confirmed');
    expect(env.sheet.cell(2, C.SLOT)).toBe('evening');
  });

  test('a failed help message is noted, and help is not sent twice', () => {
    const env = envWithOrder();
    env.env.fetchCode = 500;
    env.ctx.doPost(webhookEvent('21622123456', 'hello', 'm1'));
    expect(env.sheet.cell(2, C.NOTE)).toContain('send_help: HTTP 500');
    env.env.fetchCode = 200;
    env.ctx.doPost(webhookEvent('21622123456', 'hello again', 'm2'));
    expect(env.fetches).toHaveLength(2); // confirmation + the failed help, no second help
  });

  test('the same message delivered twice is handled once', () => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', '1', 'dup'));
    env.ctx.doPost(webhookEvent('21622123456', '1', 'dup'));
    expect(env.fetches).toHaveLength(2);
  });

  test('unknown sender is ignored', () => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21699999999', '1', 'm1'));
    env.ctx.doPost(webhookEvent('21699999999', 'hello', 'm2'));
    env.ctx.doPost(mediaEvent('21699999999', 'audio', 'm3'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('sent');
    expect(env.fetches).toHaveLength(1);
    expect(env.mails).toHaveLength(0);
  });

  test.each(['2', '3'])('after %s the order is closed: later messages are ignored', (first) => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', first, 'm1'));
    const sent = env.fetches.length;
    const mails = env.mails.length;
    const status = env.sheet.cell(2, C.STATUS);
    ['1', '2', 'hello'].forEach((t, i) => env.ctx.doPost(webhookEvent('21622123456', t, 'x' + i)));
    env.ctx.doPost(mediaEvent('21622123456', 'image', 'x9'));
    expect(env.sheet.cell(2, C.STATUS)).toBe(status);
    expect(env.fetches).toHaveLength(sent);
    expect(env.mails).toHaveLength(mails);
  });

  test('message to another phone number id is ignored', () => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', '1', 'm1', 'OTHER'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('sent');
  });

  test('bad JSON and empty requests are rejected (no relay secret)', () => {
    const env = envWithOrder();
    expect(env.ctx.doPost({ postData: { contents: 'not json' } }).text).toBe('Forbidden');
    expect(env.ctx.doPost(undefined).text).toBe('Forbidden');
  });

  test('request without the relay secret is rejected and changes nothing', () => {
    const env = envWithOrder();
    const e = webhookEvent('21622123456', '1', 'm1');
    const body = JSON.parse(e.postData.contents);
    delete body.relay_secret;
    expect(env.ctx.doPost({ postData: { contents: JSON.stringify(body) } }).text).toBe('Forbidden');
    expect(env.sheet.cell(2, C.STATUS)).toBe('sent');
    expect(env.fetches).toHaveLength(1);
  });

  test('request with a wrong relay secret is rejected and changes nothing', () => {
    const env = envWithOrder();
    expect(env.ctx.doPost(webhookEvent('21622123456', '1', 'm1', 'PNID', 'wrong-secret')).text).toBe('Forbidden');
    expect(env.sheet.cell(2, C.STATUS)).toBe('sent');
    expect(env.fetches).toHaveLength(1);
  });

  test('without the RELAY_SHARED_SECRET property every request is rejected', () => {
    const env = envWithOrder('22 123 456', { props: { RELAY_SHARED_SECRET: '' } });
    expect(env.ctx.doPost(webhookEvent('21622123456', '1', 'm1', 'PNID', '')).text).toBe('Forbidden');
    expect(env.sheet.cell(2, C.STATUS)).toBe('sent');
  });

  test('a relay retry of an already handled message is ignored by the dedupe', () => {
    const env = envWithOrder();
    const relayed = webhookEvent('21622123456', '1', 'wamid.RETRY');
    expect(env.ctx.doPost(relayed).text).toBe('OK');
    expect(env.ctx.doPost(relayed).text).toBe('OK'); // the Worker retried: same body, same message id
    expect(env.sheet.cell(2, C.STATUS)).toBe('awaiting_slot');
    expect(env.fetches).toHaveLength(2); // confirmation + one slot question, not two
  });

  test('reply goes to the latest waiting order of that buyer', () => {
    const env = makeEnv({ rows: [HEADER,
      [new Date(), 'Ali', '22123456', 'Old', '10', 'Rue'],
      [new Date(), 'Ali', '+216 22 123 456', 'New', '20', 'Rue']] });
    env.ctx.onFormSubmit({ range: env.sheet.getRange(2, 1) });
    env.ctx.onFormSubmit({ range: env.sheet.getRange(3, 1) });
    env.ctx.doPost(webhookEvent('21622123456', '2', 'm1'));
    expect(env.sheet.cell(3, C.STATUS)).toBe('cancelled');
    expect(env.sheet.cell(2, C.STATUS)).toBe('sent');
  });
});

describe('sendReminders', () => {
  test('exactly one reminder after 6 hours', () => {
    const env = envWithOrder();
    env.ctx.sendReminders();
    expect(env.fetches).toHaveLength(1); // too early

    env.sheet.getRange(2, C.SENT_AT).setValue(new Date(Date.now() - 6 * 3600 * 1000 - 1000));
    env.ctx.sendReminders();
    expect(env.fetches).toHaveLength(2);
    expect(env.fetches[1].body.template.name).toBe('cod_order_reminder');
    expect(env.fetches[1].body.template.components[0].parameters.map((p) => p.text)).toEqual(['Ali', 'Shoes', 'Boutique Test']);
    expect(env.sheet.cell(2, C.STATUS)).toBe('reminded');
    expect(env.sheet.cell(2, C.REMINDER_AT)).toBeInstanceOf(Date);

    env.ctx.sendReminders();
    env.ctx.sendReminders();
    expect(env.fetches).toHaveLength(2);
  });

  test('buyer can still answer after the reminder', () => {
    const env = envWithOrder();
    env.sheet.getRange(2, C.SENT_AT).setValue(new Date(Date.now() - 7 * 3600 * 1000));
    env.ctx.sendReminders();
    env.ctx.doPost(webhookEvent('21622123456', '1', 'm1'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('awaiting_slot');
  });

  test('no reminder for answered orders', () => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', '1', 'm1'));
    env.sheet.getRange(2, C.SENT_AT).setValue(new Date(Date.now() - 7 * 3600 * 1000));
    env.ctx.sendReminders();
    expect(env.fetches.filter((f) => f.body.template && f.body.template.name === 'cod_order_reminder')).toHaveLength(0);
  });

  test('empty sheet does nothing', () => {
    const env = makeEnv();
    env.ctx.sendReminders();
    expect(env.fetches).toHaveLength(0);
  });
});

describe('Shipped checkbox', () => {
  test('every new order gets an unticked checkbox', () => {
    const env = envWithOrder();
    expect(env.sheet.checkboxes.has('2:' + C.SHIPPED)).toBe(true);
    expect(env.sheet.cell(2, C.SHIPPED)).toBe(false);
  });

  test.each([[true], ['TRUE']])('a shipped row (%p) is closed: replies go to the daily summary only', (ticked) => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', '1', 'm1'));
    env.ctx.doPost(webhookEvent('21622123456', 'B', 'm2'));
    env.sheet.getRange(2, C.SHIPPED).setValue(ticked);
    const sent = env.fetches.length;
    env.ctx.doPost(webhookEvent('21622123456', '2', 'm3'));
    env.ctx.doPost(webhookEvent('21622123456', 'where is my parcel?', 'm4'));
    env.ctx.doPost(mediaEvent('21622123456', 'audio', 'm5'));
    expect(env.sheet.cell(2, C.STATUS)).toBe('confirmed');
    expect(env.sheet.cell(2, C.NOTE)).toBe('');
    expect(env.fetches).toHaveLength(sent);
    expect(env.mails).toHaveLength(0);
    expect(env.messages().rows.slice(1).map((r) => [r[M.TEXT - 1], r[M.MAILED - 1]])).toEqual([['2', '-'], ['where is my parcel?', '-'], ['[voice]', '-']]);
    env.ctx.sendReminders();
    expect(env.mails).toHaveLength(0); // never e-mailed one by one
    env.ctx.sendDailySummary();
    expect(env.mails).toHaveLength(1);
    expect(env.mails[0].body).toContain('Messages from buyers in the last 24 hours:');
    expect(env.mails[0].body).toContain('- Ali (22 123 456) [shipped]: where is my parcel?');
  });

  test('no reminder for a shipped row', () => {
    const env = envWithOrder();
    env.sheet.getRange(2, C.SHIPPED).setValue(true);
    env.sheet.getRange(2, C.SENT_AT).setValue(new Date(Date.now() - 7 * HOUR));
    env.ctx.sendReminders();
    expect(env.fetches).toHaveLength(1);
    expect(env.sheet.cell(2, C.STATUS)).toBe('sent');
  });

  test('a newer open order of the same buyer still takes replies', () => {
    const env = makeEnv({ rows: [HEADER,
      [new Date(), 'Ali', '22123456', 'Old', '10', 'Rue'],
      [new Date(), 'Ali', '22123456', 'New', '20', 'Rue']] });
    env.ctx.onFormSubmit({ range: env.sheet.getRange(2, 1) });
    env.sheet.getRange(2, C.SHIPPED).setValue(true);
    env.ctx.onFormSubmit({ range: env.sheet.getRange(3, 1) });
    env.ctx.doPost(webhookEvent('21622123456', '1', 'm1'));
    expect(env.sheet.cell(3, C.STATUS)).toBe('awaiting_slot');
    expect(env.messages()).toBeUndefined();
  });
});

describe('sendDailySummary', () => {
  test('lists the forwarded messages of the last 24 hours', () => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', 'hello', 'm1'));
    env.ctx.doPost(webhookEvent('21622123456', 'call me', 'm2'));
    env.messages().getRange(2, M.AT).setValue(new Date(Date.now() - 25 * HOUR)); // too old for this summary
    env.ctx.sendDailySummary();
    const body = env.mails[env.mails.length - 1].body;
    expect(body).toContain('- Ali (22 123 456): call me');
    expect(body).not.toContain(': hello');
  });

  test('e-mails the seller a summary', () => {
    const env = envWithOrder();
    env.ctx.doPost(webhookEvent('21622123456', '1', 'm1'));
    env.ctx.doPost(webhookEvent('21622123456', 'a', 'm2'));
    env.ctx.sendDailySummary();
    expect(env.mails).toHaveLength(1);
    expect(env.mails[0].subject).toMatch(/^Order summary \d{4}-\d{2}-\d{2}$/);
    expect(env.mails[0].body).toContain('Confirmed: 1 (morning: 1, evening: 0)');
  });
  test.each([
    ['ar', 'أ', 'ب', 'مؤكدة: 2 (صباحًا: 1, مساءً: 1)'],
    ['fr', 'A', 'B', 'Confirmées: 2 (matin: 1, soir: 1)']
  ])('%s: morning / evening are counted from the translated Slot column', (lang, a, b, line) => {
    const env = makeEnv({ props: { TEMPLATE_LANG: lang }, rows: [HEADER,
      [new Date(), 'Ali', '22123456', 'Shoes', '45', 'Rue'],
      [new Date(), 'Sana', '55123456', 'Bag', '60', 'Rue']] });
    env.ctx.onFormSubmit({ range: env.sheet.getRange(2, 1) });
    env.ctx.onFormSubmit({ range: env.sheet.getRange(3, 1) });
    [['21622123456', '1', 'a1'], ['21622123456', a, 'a2'], ['21655123456', '1', 'b1'], ['21655123456', b, 'b2']]
      .forEach(([from, text, id]) => env.ctx.doPost(webhookEvent(from, text, id)));
    expect(env.sheet.cell(2, C.SLOT)).toBe(env.ctx.slotLabel('morning', lang));
    expect(env.sheet.cell(3, C.SLOT)).toBe(env.ctx.slotLabel('evening', lang));
    env.ctx.sendDailySummary();
    expect(env.mails[env.mails.length - 1].body).toContain(line);
  });

  test('no e-mail without SELLER_EMAIL', () => {
    const env = envWithOrder();
    delete env.properties.SELLER_EMAIL;
    env.ctx.sendDailySummary();
    expect(env.mails).toHaveLength(0);
  });
});

describe('setup', () => {
  test('refuses to run without the required properties', () => {
    const env = makeEnv({ props: { WA_TOKEN: '' } });
    expect(() => env.ctx.setup()).toThrow(/WA_TOKEN/);
    expect(() => makeEnv({ props: { RELAY_SHARED_SECRET: '' } }).ctx.setup()).toThrow(/RELAY_SHARED_SECRET/);
  });
  test('creates the form, headers and the three triggers; running twice does not duplicate', () => {
    const env = makeEnv();
    env.ctx.setup();
    expect(env.properties.ORDERS_SHEET_ID).toBe('0');
    expect(env.properties.FORM_URL).toBe('https://forms.example/viewform');
    expect(env.sheet.cell(1, C.STATUS)).toBe('الحالة / Status');
    env.ctx.setup();
    expect(env.triggers.map((t) => t.fn).sort()).toEqual(['onFormSubmit', 'sendDailySummary', 'sendReminders']);
    expect(env.triggers.find((t) => t.fn === 'sendReminders').type).toBe('every15min');
    expect(env.triggers.find((t) => t.fn === 'sendDailySummary').hour).toBe(20);
    expect(env.sheet.cell(1, C.SHIPPED)).toBe('تم الشحن / Shipped');
  });

  test('adds a Shipped checkbox to rows without one, never unticks a box', () => {
    const env = makeEnv({ rows: [HEADER,
      [new Date(), 'Ali', '22123456', 'A', '1', 'Rue'],
      [new Date(), 'Sana', '55123456', 'B', '2', 'Rue']] });
    env.sheet.getRange(3, C.SHIPPED).setValue(true);
    env.ctx.setup();
    expect(env.sheet.checkboxes.has('2:' + C.SHIPPED)).toBe(true);
    expect(env.sheet.cell(2, C.SHIPPED)).toBe(false);
    expect(env.sheet.checkboxes.has('3:' + C.SHIPPED)).toBe(false);
    expect(env.sheet.cell(3, C.SHIPPED)).toBe(true);
  });
});
