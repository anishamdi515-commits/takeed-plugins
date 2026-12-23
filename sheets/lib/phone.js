/**
 * Tunisian phone number normalisation.
 * Accepts spaces, dots, dashes, brackets, a leading 0, +216, 00216 or 216,
 * and Arabic-Indic digits. Returns "+216XXXXXXXX" or null.
 */
// @node-only-start
var normalizeDigits = require('./text').normalizeDigits;
// @node-only-end

function normalizeTnPhone(input) {
  if (input === null || input === undefined) return null;
  var raw = normalizeDigits(input).trim();
  if (raw === '') return null;
  // Only digits, separators and one leading "+" are allowed.
  if (!/^\+?[0-9\s.\-()\/]+$/.test(raw)) return null;
  var hasPlus = raw.charAt(0) === '+';
  var digits = raw.replace(/\D/g, '');

  if (hasPlus) {
    if (digits.indexOf('216') !== 0) return null;
    digits = digits.slice(3);
  } else if (digits.indexOf('00216') === 0) {
    digits = digits.slice(5);
  } else if (digits.length === 11 && digits.indexOf('216') === 0) {
    digits = digits.slice(3);
  }
  if (digits.length === 9 && digits.charAt(0) === '0') {
    digits = digits.slice(1);
  }
  // Tunisian numbers are 8 digits and never start with 0 or 1.
  if (!/^[2-9][0-9]{7}$/.test(digits)) return null;
  return '+216' + digits;
}

// WhatsApp Cloud API wants the number without "+", e.g. "21622123456".
function toWaId(normalized) {
  return String(normalized).replace(/^\+/, '');
}

// @node-only-start
module.exports = { normalizeTnPhone: normalizeTnPhone, toWaId: toWaId };
// @node-only-end
