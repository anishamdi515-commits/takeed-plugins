const { FORWARD_MAIL_GAP_MS, NOT_MAILED, dueForwardBatches, messagesSince } = require('../lib/forward');

const now = new Date('2026-03-10T20:00:00Z');
const ago = (min) => new Date(now.getTime() - min * 60 * 1000);

describe('dueForwardBatches', () => {
  test('the gap is one hour', () => expect(FORWARD_MAIL_GAP_MS).toBe(3600 * 1000));

  test('an order never e-mailed gets all its waiting messages at once', () => {
    const log = [{ row: 2, mailed: '' }, { row: 3, mailed: '' }, { row: 2, mailed: '' }];
    expect(dueForwardBatches(log, now)).toEqual([{ row: 2, indexes: [0, 2] }, { row: 3, indexes: [1] }]);
  });

  test('at most one e-mail per order per hour', () => {
    const log = [{ row: 2, mailed: ago(59) }, { row: 2, mailed: '' }, { row: 3, mailed: ago(61) }, { row: 3, mailed: '' }];
    expect(dueForwardBatches(log, now)).toEqual([{ row: 3, indexes: [3] }]);
    expect(dueForwardBatches(log, new Date(now.getTime() + 60 * 1000))).toEqual([{ row: 2, indexes: [1] }, { row: 3, indexes: [3] }]);
  });

  test('summary-only and already e-mailed messages are never sent', () => {
    expect(dueForwardBatches([{ row: 2, mailed: NOT_MAILED }, { row: 4, mailed: ago(120) }], now)).toEqual([]);
  });

  test('a bad e-mailed date counts as never e-mailed', () =>
    expect(dueForwardBatches([{ row: 2, mailed: 'garbage' }, { row: 2, mailed: '' }], now)).toEqual([{ row: 2, indexes: [1] }]));

  test('no log', () => expect(dueForwardBatches(undefined, now)).toEqual([]));
});

describe('messagesSince', () => {
  test('keeps the last 24 hours only', () => {
    const log = [{ at: ago(24 * 60 + 1), text: 'old' }, { at: ago(24 * 60 - 1), text: 'in' }, { at: now, text: 'now' },
      { at: new Date(now.getTime() + 1000), text: 'future' }, { at: '', text: 'no date' }];
    expect(messagesSince(log, now).map((m) => m.text)).toEqual(['in', 'now']);
  });
  test('no log', () => expect(messagesSince(undefined, now)).toEqual([]));
});
