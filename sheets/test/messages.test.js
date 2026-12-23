const m = require('../lib/messages');

describe('templates and languages', () => {
  test('template names', () => expect(Object.values(m.TEMPLATES)).toEqual(['cod_order_confirmation', 'cod_delivery_slot', 'cod_order_reminder', 'cod_order_thanks']));
  test('resolveLang defaults to ar', () => {
    expect(m.resolveLang(undefined)).toBe('ar');
    expect(m.resolveLang('de')).toBe('ar');
    expect(m.resolveLang(' FR ')).toBe('fr');
  });
  test('darija uses ar code with _tn suffix', () => expect(m.templateFor('cod_order_thanks', 'tn')).toEqual({ name: 'cod_order_thanks_tn', code: 'ar' }));
  test.each(['ar', 'fr', 'en'])('%s uses its own code', (l) => expect(m.templateFor('x', l)).toEqual({ name: 'x', code: l }));
});

describe('slotLabel', () => {
  test.each(m.LANGS)('%s has both labels', (l) => {
    expect(m.slotLabel('morning', l)).not.toBe('');
    expect(m.slotLabel('evening', l)).not.toBe('');
  });
  test('unknown slot gives empty string', () => expect(m.slotLabel('night', 'en')).toBe(''));
  test('en labels', () => expect([m.slotLabel('morning', 'en'), m.slotLabel('evening', 'en')]).toEqual(['morning', 'evening']));
});

describe('addressAckText', () => {
  test.each(m.LANGS)('%s includes the product', (l) => expect(m.addressAckText(l, { product: 'Shoes' })).toContain('Shoes'));
});

describe('slotKey', () => {
  test.each(m.LANGS)('%s labels map back to their key', (l) => {
    expect(m.slotKey(m.slotLabel('morning', l))).toBe('morning');
    expect(m.slotKey(m.slotLabel('evening', l))).toBe('evening');
  });
  test('anything else gives empty string', () => {
    ['', 'night', undefined].forEach((v) => expect(m.slotKey(v)).toBe(''));
  });
});

describe('helpText', () => {
  test.each(m.LANGS)('%s lists 1, 2 and 3', (l) => ['1', '2', '3'].forEach((d) => expect(m.helpText(l)).toContain(d)));
  test('darija has its own text, unknown language falls back to ar', () => {
    expect(m.helpText('tn')).not.toBe(m.helpText('ar'));
    expect(m.helpText('xx')).toBe(m.helpText('ar'));
  });
});

describe('fill', () => {
  test('replaces known keys, keeps unknown ones', () => expect(m.fill('{a} {b}', { a: 1 })).toBe('1 {b}'));
  test('no vars', () => expect(m.fill('{a}')).toBe('{a}'));
});

describe('sellerTexts', () => {
  test('tn falls back to ar', () => expect(m.sellerTexts('tn')).toBe(m.sellerTexts('ar')));
  test.each(['ar', 'fr', 'en'])('%s has all keys', (l) => {
    expect(Object.keys(m.sellerTexts(l)).sort()).toEqual(Object.keys(m.sellerTexts('en')).sort());
  });
});
