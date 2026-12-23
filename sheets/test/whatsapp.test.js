const w = require('../lib/whatsapp');

describe('cleanParam', () => {
  test('removes new lines and tabs, collapses spaces', () => expect(w.cleanParam(' Rue 1\n\nSousse\t 4000   ')).toBe('Rue 1 Sousse 4000'));
  test('empty becomes "-"', () => {
    expect(w.cleanParam('')).toBe('-');
    expect(w.cleanParam(null)).toBe('-');
    expect(w.cleanParam(undefined)).toBe('-');
  });
  test('numbers become text', () => expect(w.cleanParam(45)).toBe('45'));
});

describe('buildTemplatePayload', () => {
  test('with parameters', () => {
    expect(w.buildTemplatePayload('21622123456', { name: 'cod_order_confirmation', code: 'fr' }, ['Ali', 'Line1\nLine2'])).toEqual({
      messaging_product: 'whatsapp',
      recipient_type: 'individual',
      to: '21622123456',
      type: 'template',
      template: {
        name: 'cod_order_confirmation',
        language: { code: 'fr' },
        components: [{ type: 'body', parameters: [{ type: 'text', text: 'Ali' }, { type: 'text', text: 'Line1 Line2' }] }]
      }
    });
  });
  test('without parameters has no components', () => {
    expect(w.buildTemplatePayload(1, { name: 'x', code: 'en' }).template.components).toBeUndefined();
    expect(w.buildTemplatePayload(1, { name: 'x', code: 'en' }, []).template.components).toBeUndefined();
  });
});

test('buildTextPayload', () => expect(w.buildTextPayload('216', 'hi')).toEqual({
  messaging_product: 'whatsapp', recipient_type: 'individual', to: '216', type: 'text', text: { body: 'hi' }
}));

test('messagesUrl', () => {
  expect(w.messagesUrl('v23.0', '123')).toBe('https://graph.facebook.com/v23.0/123/messages');
  expect(w.messagesUrl('', '123')).toBe('https://graph.facebook.com/v23.0/123/messages');
});
