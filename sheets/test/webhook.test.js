const { verifyWebhook, checkRelaySecret, extractIncomingMessages } = require('../lib/webhook');

describe('verifyWebhook', () => {
  const good = { 'hub.mode': 'subscribe', 'hub.verify_token': 'secret', 'hub.challenge': '12345' };
  test('returns the challenge when the token matches', () => expect(verifyWebhook(good, 'secret')).toEqual({ ok: true, body: '12345' }));
  test('wrong token', () => expect(verifyWebhook(good, 'other').ok).toBe(false));
  test('no configured token never verifies', () => expect(verifyWebhook({ ...good, 'hub.verify_token': '' }, '')).toEqual({ ok: false, body: 'Forbidden' }));
  test('wrong mode', () => expect(verifyWebhook({ ...good, 'hub.mode': 'x' }, 'secret').ok).toBe(false));
  test('missing challenge', () => expect(verifyWebhook({ ...good, 'hub.challenge': '' }, 'secret').ok).toBe(false));
  test('no params', () => expect(verifyWebhook(undefined, 'secret').ok).toBe(false));
});

describe('checkRelaySecret', () => {
  test('accepts the right secret', () => expect(checkRelaySecret({ relay_secret: 's3cret' }, 's3cret')).toBe(true));
  test('wrong secret, same length', () => expect(checkRelaySecret({ relay_secret: 's3creT' }, 's3cret')).toBe(false));
  test('wrong length', () => expect(checkRelaySecret({ relay_secret: 's3cret!' }, 's3cret')).toBe(false));
  test('missing or non-string field', () => {
    expect(checkRelaySecret({}, 's3cret')).toBe(false);
    expect(checkRelaySecret({ relay_secret: 123 }, '123')).toBe(false);
  });
  test('no payload', () => expect(checkRelaySecret(null, 's3cret')).toBe(false));
  test('no configured secret rejects everything, even an empty one', () => {
    expect(checkRelaySecret({ relay_secret: '' }, '')).toBe(false);
    expect(checkRelaySecret({ relay_secret: 'x' }, undefined)).toBe(false);
  });
});

function payload(messages, phoneNumberId = 'PNID') {
  return {
    object: 'whatsapp_business_account',
    entry: [{ id: 'WABA', changes: [{ field: 'messages', value: { metadata: { phone_number_id: phoneNumberId }, messages } }] }]
  };
}

describe('extractIncomingMessages', () => {
  test('reads text messages', () => {
    const m = { from: '21622123456', id: 'wamid.1', type: 'text', text: { body: '1' } };
    expect(extractIncomingMessages(payload([m]), 'PNID')).toEqual([{ id: 'wamid.1', from: '21622123456', message: m }]);
  });
  test('works without phone number filter', () => expect(extractIncomingMessages(payload([{ from: '1', id: 'a' }], 'X'))).toHaveLength(1));
  test('ignores other phone numbers', () => expect(extractIncomingMessages(payload([{ from: '1', id: 'a' }], 'OTHER'), 'PNID')).toEqual([]));
  test('missing metadata is filtered when an id is required', () => {
    const p = { object: 'whatsapp_business_account', entry: [{ changes: [{ value: { messages: [{ from: '1', id: 'a' }] } }] }] };
    expect(extractIncomingMessages(p, 'PNID')).toEqual([]);
    expect(extractIncomingMessages(p)).toHaveLength(1);
  });
  test('messages without id get an empty id', () => expect(extractIncomingMessages(payload([{ from: '1' }]))[0].id).toBe(''));
  test('skips empty or sender-less messages', () => expect(extractIncomingMessages(payload([null, { id: 'x' }]))).toEqual([]));
  test('status updates (no messages) are ignored', () => {
    const p = { object: 'whatsapp_business_account', entry: [{ changes: [{ value: { statuses: [{}] } }, null, {}] }, {}] };
    expect(extractIncomingMessages(p)).toEqual([]);
  });
  test('bad payloads give []', () => {
    expect(extractIncomingMessages(null)).toEqual([]);
    expect(extractIncomingMessages({ object: 'page', entry: [] })).toEqual([]);
    expect(extractIncomingMessages({ object: 'whatsapp_business_account' })).toEqual([]);
  });
});
