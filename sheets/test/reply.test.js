const { CHOICE, SLOT, parseConfirmationReply, parseSlotReply, extractMessageText } = require('../lib/reply');

describe('parseConfirmationReply', () => {
  test.each([
    ['1', CHOICE.CONFIRM], [' 1 ', CHOICE.CONFIRM], ['١', CHOICE.CONFIRM], ['۱', CHOICE.CONFIRM],
    ['1.', CHOICE.CONFIRM], ['1 )', CHOICE.CONFIRM], ['‏1', CHOICE.CONFIRM], ['\n1\n', CHOICE.CONFIRM],
    ['2', CHOICE.CANCEL], ['٢', CHOICE.CANCEL], ['  ۲  ', CHOICE.CANCEL],
    ['3', CHOICE.CHANGE_ADDRESS], ['٣', CHOICE.CHANGE_ADDRESS], ['۳', CHOICE.CHANGE_ADDRESS]
  ])('%p -> %p', (text, expected) => expect(parseConfirmationReply(text)).toBe(expected));

  test.each([[''], [null], [undefined], ['4'], ['12'], ['1 2'], ['ok'], ['A'], ['oui'], ['0']])(
    'rejects %p', (text) => expect(parseConfirmationReply(text)).toBeNull()
  );
});

describe('parseSlotReply', () => {
  test.each([
    ['A', SLOT.MORNING], ['a', SLOT.MORNING], [' a ', SLOT.MORNING], ['أ', SLOT.MORNING],
    ['ا', SLOT.MORNING], ['إ', SLOT.MORNING], ['آ', SLOT.MORNING], ['أَ', SLOT.MORNING], ['A.', SLOT.MORNING],
    ['B', SLOT.EVENING], ['b', SLOT.EVENING], ['ب', SLOT.EVENING], ['  ب  ', SLOT.EVENING], ['بِ', SLOT.EVENING]
  ])('%p -> %p', (text, expected) => expect(parseSlotReply(text)).toBe(expected));

  test.each([[''], [null], ['C'], ['1'], ['2'], ['AB'], ['ت'], ['matin']])(
    'rejects %p', (text) => expect(parseSlotReply(text)).toBeNull()
  );
});

describe('extractMessageText', () => {
  test('text message', () => expect(extractMessageText({ type: 'text', text: { body: '1' } })).toBe('1'));
  test('text message without body', () => expect(extractMessageText({ type: 'text', text: {} })).toBe(''));
  test('template quick-reply button text', () =>
    expect(extractMessageText({ type: 'button', button: { text: '2', payload: 'x' } })).toBe('2'));
  test('button falls back to payload', () =>
    expect(extractMessageText({ type: 'button', button: { payload: '3' } })).toBe('3'));
  test('button with nothing', () => expect(extractMessageText({ type: 'button', button: {} })).toBe('[button]'));
  test('interactive button title', () =>
    expect(extractMessageText({ type: 'interactive', interactive: { button_reply: { title: 'A', id: 'x' } } })).toBe('A'));
  test('interactive button falls back to id', () =>
    expect(extractMessageText({ type: 'interactive', interactive: { button_reply: { id: 'B' } } })).toBe('B'));
  test('interactive button with nothing', () =>
    expect(extractMessageText({ type: 'interactive', interactive: { button_reply: {} } })).toBe('[interactive]'));
  test('interactive without button_reply', () =>
    expect(extractMessageText({ type: 'interactive', interactive: {} })).toBe('[interactive]'));
  test('media and other types become a placeholder', () => {
    expect(extractMessageText({ type: 'audio', audio: { voice: true } })).toBe('[voice]');
    expect(extractMessageText({ type: 'image', image: { caption: '1' } })).toBe('[image]');
    expect(extractMessageText({ type: 'sticker', sticker: {} })).toBe('[sticker]');
    expect(extractMessageText({ type: 'unsupported' })).toBe('[unsupported]');
    expect(extractMessageText({ type: 'button' })).toBe('[button]');
    expect(extractMessageText({ type: 'X-Y<>' })).toBe('[xy]');
  });
  test('a reaction gives its emoji; a removed reaction gives nothing', () => {
    expect(extractMessageText({ type: 'reaction', reaction: { emoji: '👍', message_id: 'w' } })).toBe('👍');
    expect(extractMessageText({ type: 'reaction', reaction: { emoji: '' } })).toBe('');
    expect(extractMessageText({ type: 'reaction' })).toBe('');
  });
  test('nothing to read gives empty string', () => {
    expect(extractMessageText({ type: 'text' })).toBe('');
    expect(extractMessageText({ id: 'no type' })).toBe('');
    expect(extractMessageText(null)).toBe('');
    expect(extractMessageText('1')).toBe('');
  });
});
