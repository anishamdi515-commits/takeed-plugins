const { countSummary, buildDailySummary } = require('../lib/summary');

const now = new Date('2026-03-10T20:00:00Z');
const t = (h) => new Date(now.getTime() - h * 3600 * 1000);
const orders = [
  { timestamp: t(1), name: 'A', phone: '+21622000001', product: 'P1', status: 'confirmed', slot: 'morning' },
  { timestamp: t(2), name: 'B', phone: '+21622000002', product: 'P2', status: 'confirmed', slot: 'evening' },
  { timestamp: t(3), name: 'C', phone: '+21622000003', product: 'P3', status: 'confirmed', slot: '' },
  { timestamp: t(4), status: 'sent' },
  { timestamp: t(5), status: 'reminded' },
  { timestamp: t(6), status: 'awaiting_slot' },
  { timestamp: t(7), status: 'new' },
  { timestamp: t(8), status: 'cancelled' },
  { timestamp: t(9), name: 'D', phone: '+21622000004', product: 'P4', status: 'address_change' },
  { timestamp: t(10), status: 'failed' },
  { timestamp: t(11), status: 'invalid_phone' },
  { timestamp: t(25), status: 'confirmed', slot: 'morning' }, // older than 24h
  { timestamp: new Date(now.getTime() + 1000), status: 'sent' }, // future
  { timestamp: 'bad', status: 'sent' },
  { timestamp: '', status: 'sent' }
];

test('countSummary counts the last 24 hours only', () => {
  const c = countSummary(orders, now);
  expect(c).toMatchObject({ total: 11, confirmed: 3, morning: 1, evening: 1, awaiting: 4, cancelled: 1, addressChange: 1, notSent: 2 });
  expect(c.addressOrders.map((o) => o.name)).toEqual(['D']);
});

test('countSummary handles no orders', () => expect(countSummary(undefined, now).total).toBe(0));

test('buildDailySummary in English lists address changes', () => {
  const s = buildDailySummary(orders, now, 'en');
  expect(s.text).toContain('New orders: 11');
  expect(s.text).toContain('Confirmed: 3 (morning: 1, evening: 1)');
  expect(s.text).toContain('Address change requests:');
  expect(s.text).toContain('- D (+21622000004): P4');
});

test('buildDailySummary without address changes has no list', () => {
  const s = buildDailySummary([{ timestamp: t(1), status: 'cancelled' }], now, 'fr');
  expect(s.text).toContain('Annulées: 1');
  expect(s.text).not.toContain('Demandes de changement');
});

test('buildDailySummary lists forwarded messages of the last 24 hours, shipped ones marked', () => {
  const messages = [
    { at: t(1), name: 'A', phone: '+21622000001', text: 'call me after 5' },
    { at: t(2), name: 'B', phone: '+21622000002', text: 'where is it?', shipped: true },
    { at: t(30), name: 'C', phone: '+21622000003', text: 'too old' }
  ];
  const s = buildDailySummary([], now, 'en', messages);
  expect(s.messages).toBe(2);
  expect(s.text).toContain('Messages from buyers in the last 24 hours:\n- A (+21622000001): call me after 5\n- B (+21622000002) [shipped]: where is it?');
  expect(s.text).not.toContain('too old');
  expect(buildDailySummary([], now, 'ar', messages).text).toContain('[تم الشحن]');
});

test('buildDailySummary without messages has no message list', () => {
  const s = buildDailySummary([], now, 'en');
  expect(s.messages).toBe(0);
  expect(s.text).not.toContain('Messages from buyers');
});

// The Slot column holds the translated label (slotLabel), not the key.
test.each([
  ['ar', ['الصباح', 'المساء', 'المساء'], 'مؤكدة: 3 (صباحًا: 1, مساءً: 2)'],
  ['tn', ['الصباح', 'العشية', 'العشية'], 'مؤكدة: 3 (صباحًا: 1, مساءً: 2)'],
  ['fr', ['le matin', 'le soir', 'le soir'], 'Confirmées: 3 (matin: 1, soir: 2)']
])('countSummary counts %s slot labels', (lang, labels, line) => {
  const rows = labels.map((slot, i) => ({ timestamp: t(i + 1), status: 'confirmed', slot }));
  expect(countSummary(rows, now)).toMatchObject({ confirmed: 3, morning: 1, evening: 2 });
  expect(buildDailySummary(rows, now, lang).text).toContain(line);
});

test('buildDailySummary in Arabic for darija', () => {
  expect(buildDailySummary([], now, 'tn').text).toContain('طلبات جديدة: 0');
});
