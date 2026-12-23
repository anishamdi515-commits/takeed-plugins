const { normalizeDigits, cleanText } = require('../lib/text');

describe('normalizeDigits', () => {
  test('Arabic-Indic digits', () => expect(normalizeDigits('٠١٢٣٤٥٦٧٨٩')).toBe('0123456789'));
  test('Extended Arabic-Indic digits', () => expect(normalizeDigits('۰۱۲۳۴۵۶۷۸۹')).toBe('0123456789'));
  test('Western digits unchanged', () => expect(normalizeDigits('a1 b2')).toBe('a1 b2'));
  test('numbers become strings', () => expect(normalizeDigits(42)).toBe('42'));
});

describe('cleanText', () => {
  test('null and undefined give empty string', () => {
    expect(cleanText(null)).toBe('');
    expect(cleanText(undefined)).toBe('');
  });
  test('trims and collapses spaces, tabs and new lines', () => expect(cleanText('  a \t\n b  ')).toBe('a b'));
  test('removes direction marks and zero-width chars', () => expect(cleanText('‏1‎﻿')).toBe('1'));
  test('removes Arabic diacritics and tatweel', () => expect(cleanText('بَـ')).toBe('ب'));
});
