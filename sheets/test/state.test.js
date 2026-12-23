const { STATUS, EVENT, ACTION, REMINDER_DELAY_MS, isAwaitingReply, transition, needsReminder } = require('../lib/state');

const reply = (text) => ({ type: EVENT.REPLY, text });

describe('transition from NEW', () => {
  test('send ok -> SENT', () => expect(transition(STATUS.NEW, { type: EVENT.SEND_OK })).toEqual({ status: STATUS.SENT, slot: null, actions: [], changed: true }));
  test('send fail -> FAILED', () => expect(transition(STATUS.NEW, { type: EVENT.SEND_FAIL }).status).toBe(STATUS.FAILED));
  test('invalid phone -> INVALID_PHONE', () => expect(transition(STATUS.NEW, { type: EVENT.INVALID_PHONE }).status).toBe(STATUS.INVALID_PHONE));
  test('reply is ignored', () => expect(transition(STATUS.NEW, reply('1')).changed).toBe(false));
  test('no event is ignored', () => expect(transition(STATUS.NEW, null)).toEqual({ status: STATUS.NEW, slot: null, actions: [], changed: false }));
});

describe.each([STATUS.SENT, STATUS.REMINDED])('transition from %s', (from) => {
  test('1 -> AWAITING_SLOT + slot template', () => {
    const r = transition(from, reply('١'));
    expect(r.status).toBe(STATUS.AWAITING_SLOT);
    expect(r.actions).toEqual([ACTION.SEND_SLOT_TEMPLATE]);
  });
  test('2 -> CANCELLED, no message', () => {
    const r = transition(from, reply(' 2 '));
    expect(r.status).toBe(STATUS.CANCELLED);
    expect(r.actions).toEqual([]);
  });
  test('3 -> ADDRESS_CHANGE + ack + seller notification', () => {
    const r = transition(from, reply('۳'));
    expect(r.status).toBe(STATUS.ADDRESS_CHANGE);
    expect(r.actions).toEqual([ACTION.SEND_ADDRESS_ACK, ACTION.NOTIFY_SELLER_ADDRESS]);
  });
  test('free text, emoji or media: help once, always forwarded to the seller', () => {
    ['hello', '👍', '[voice]', '[image]', '[sticker]', 'A'].forEach((text) => {
      expect(transition(from, reply(text))).toEqual({ status: from, slot: null, actions: [ACTION.SEND_HELP, ACTION.FORWARD_TO_SELLER], changed: false });
      expect(transition(from, { type: EVENT.REPLY, text, helpSent: true }).actions).toEqual([ACTION.FORWARD_TO_SELLER]);
    });
  });
  test('send events are ignored', () => expect(transition(from, { type: EVENT.SEND_OK }).changed).toBe(false));
});

describe('reminder', () => {
  test('SENT + remind -> REMINDED + reminder template', () => {
    const r = transition(STATUS.SENT, { type: EVENT.REMIND });
    expect(r.status).toBe(STATUS.REMINDED);
    expect(r.actions).toEqual([ACTION.SEND_REMINDER_TEMPLATE]);
  });
  test('REMINDED + remind does nothing (exactly one reminder)', () => {
    expect(transition(STATUS.REMINDED, { type: EVENT.REMIND }).changed).toBe(false);
  });
  test('remind does nothing in other states', () => {
    [STATUS.AWAITING_SLOT, STATUS.CONFIRMED, STATUS.CANCELLED, STATUS.NEW].forEach((s) =>
      expect(transition(s, { type: EVENT.REMIND }).changed).toBe(false));
  });
});

describe('transition from AWAITING_SLOT', () => {
  test('A -> CONFIRMED morning + thanks', () => {
    const r = transition(STATUS.AWAITING_SLOT, reply('a'));
    expect(r).toEqual({ status: STATUS.CONFIRMED, slot: 'morning', actions: [ACTION.SEND_THANKS_TEMPLATE], changed: true });
  });
  test('ب -> CONFIRMED evening', () => {
    const r = transition(STATUS.AWAITING_SLOT, reply(' ب '));
    expect(r.status).toBe(STATUS.CONFIRMED);
    expect(r.slot).toBe('evening');
  });
  test('1 again is ignored (same answer twice)', () =>
    expect(transition(STATUS.AWAITING_SLOT, reply('١'))).toEqual({ status: STATUS.AWAITING_SLOT, slot: null, actions: [], changed: false }));
  test('2 is a change of mind: cancelled + seller notified', () =>
    expect(transition(STATUS.AWAITING_SLOT, reply('2'))).toEqual({ status: STATUS.CANCELLED, slot: null, actions: [ACTION.NOTIFY_SELLER_CANCEL], changed: true }));
  test('invalid slot answer: asked again once, then forwarded', () => {
    expect(transition(STATUS.AWAITING_SLOT, reply('C'))).toEqual({ status: STATUS.AWAITING_SLOT, slot: null, actions: [ACTION.REASK_SLOT], changed: false });
    expect(transition(STATUS.AWAITING_SLOT, { type: EVENT.REPLY, text: '[voice]', slotReasked: true }).actions).toEqual([ACTION.FORWARD_TO_SELLER]);
  });
  test('non reply event ignored', () => expect(transition(STATUS.AWAITING_SLOT, { type: EVENT.SEND_OK }).changed).toBe(false));
});

describe('transition from CONFIRMED (slot chosen)', () => {
  test('2 is a change of mind: cancelled + seller notified', () =>
    expect(transition(STATUS.CONFIRMED, reply(' ٢ '))).toEqual({ status: STATUS.CANCELLED, slot: null, actions: [ACTION.NOTIFY_SELLER_CANCEL], changed: true }));
  test.each(['1', 'A', 'ب'])('%p again is ignored (same answer twice)', (text) =>
    expect(transition(STATUS.CONFIRMED, reply(text))).toEqual({ status: STATUS.CONFIRMED, slot: null, actions: [], changed: false }));
  test('anything else is forwarded to the seller, no help', () => {
    ['please call before 5pm', '3', '[image]'].forEach((text) =>
      expect(transition(STATUS.CONFIRMED, reply(text)).actions).toEqual([ACTION.FORWARD_TO_SELLER]));
  });
  test('non reply event ignored', () => expect(transition(STATUS.CONFIRMED, { type: EVENT.SEND_OK }).changed).toBe(false));
});

describe('final states ignore everything', () => {
  test.each([STATUS.CANCELLED, STATUS.ADDRESS_CHANGE, STATUS.FAILED, STATUS.INVALID_PHONE, '', 'garbage'])(
    '%p', (s) => {
      ['1', '2', 'A', 'hello', '[voice]'].forEach((text) =>
        expect(transition(s, reply(text))).toEqual({ status: s, slot: null, actions: [], changed: false }));
    }
  );
});

describe('isAwaitingReply', () => {
  test('true for waiting states', () => {
    [STATUS.SENT, STATUS.REMINDED, STATUS.AWAITING_SLOT, STATUS.CONFIRMED].forEach((s) => expect(isAwaitingReply(s)).toBe(true));
  });
  test('false for others', () => {
    [STATUS.NEW, STATUS.CANCELLED, STATUS.ADDRESS_CHANGE, STATUS.FAILED, ''].forEach((s) =>
      expect(isAwaitingReply(s)).toBe(false));
  });
});

describe('needsReminder', () => {
  const sentAt = new Date('2026-01-01T08:00:00Z');
  test('delay is 6 hours', () => expect(REMINDER_DELAY_MS).toBe(6 * 3600 * 1000));
  test('false before 6 hours', () =>
    expect(needsReminder({ status: STATUS.SENT, sentAt }, new Date('2026-01-01T13:59:59Z'))).toBe(false));
  test('true at exactly 6 hours', () =>
    expect(needsReminder({ status: STATUS.SENT, sentAt }, new Date('2026-01-01T14:00:00Z'))).toBe(true));
  test('accepts ISO strings', () =>
    expect(needsReminder({ status: STATUS.SENT, sentAt: sentAt.toISOString() }, '2026-01-02T00:00:00Z')).toBe(true));
  test('false when already reminded', () =>
    expect(needsReminder({ status: STATUS.REMINDED, sentAt }, new Date('2026-01-02T00:00:00Z'))).toBe(false));
  test('false once shipped', () =>
    expect(needsReminder({ status: STATUS.SENT, sentAt, shipped: true }, new Date(sentAt.getTime() + 2 * REMINDER_DELAY_MS))).toBe(false));
  test('false when buyer already replied', () =>
    expect(needsReminder({ status: STATUS.AWAITING_SLOT, sentAt }, new Date('2026-01-02T00:00:00Z'))).toBe(false));
  test('false without sentAt or with a bad date', () => {
    expect(needsReminder({ status: STATUS.SENT }, new Date())).toBe(false);
    expect(needsReminder({ status: STATUS.SENT, sentAt: 'not a date' }, new Date())).toBe(false);
    expect(needsReminder(null, new Date())).toBe(false);
  });
});
