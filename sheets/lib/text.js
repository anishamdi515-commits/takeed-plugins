/**
 * Text helpers shared by the phone and reply parsers.
 * Pure functions: no Apps Script services, so they run in Node too.
 */

// Arabic-Indic (U+0660..U+0669) and Extended Arabic-Indic / Persian (U+06F0..U+06F9) digits.
function normalizeDigits(input) {
  return String(input).replace(/[٠-٩۰-۹]/g, function (ch) {
    var code = ch.charCodeAt(0);
    return String(code >= 0x06f0 ? code - 0x06f0 : code - 0x0660);
  });
}

// Removes invisible direction marks and zero-width characters that phones add
// around Arabic text, Arabic diacritics and tatweel, then trims and collapses spaces.
function cleanText(input) {
  if (input === null || input === undefined) return '';
  return normalizeDigits(input)
    .replace(/[​-‏‪-‮⁦-⁩﻿]/g, '')
    .replace(/[ً-ْـ]/g, '')
    .replace(/\s+/g, ' ')
    .trim();
}

// @node-only-start
module.exports = { normalizeDigits: normalizeDigits, cleanText: cleanText };
// @node-only-end
