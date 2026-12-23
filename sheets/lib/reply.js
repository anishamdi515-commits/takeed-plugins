/**
 * Parses buyer replies.
 * Confirmation step: 1 = confirm, 2 = cancel, 3 = change address.
 * Slot step: A / أ = morning, B / ب = evening.
 * Arabic-Indic digits, Latin and Arabic letters and extra spaces are accepted.
 */
// @node-only-start
var cleanText = require('./text').cleanText;
// @node-only-end

var CHOICE = {
  CONFIRM: 'confirm',
  CANCEL: 'cancel',
  CHANGE_ADDRESS: 'change_address'
};

var SLOT = {
  MORNING: 'morning',
  EVENING: 'evening'
};

// A reply is accepted when it is one symbol, optionally followed by "." or ")".
function replyToken(text) {
  return cleanText(text).replace(/\s*[.)]$/, '');
}

function parseConfirmationReply(text) {
  var token = replyToken(text);
  if (token === '1') return CHOICE.CONFIRM;
  if (token === '2') return CHOICE.CANCEL;
  if (token === '3') return CHOICE.CHANGE_ADDRESS;
  return null;
}

function parseSlotReply(text) {
  var token = replyToken(text);
  // Alef with or without hamza / madda, since keyboards differ.
  if (/^[aAأاإآ]$/.test(token)) return SLOT.MORNING;
  if (/^[bBب]$/.test(token)) return SLOT.EVENING;
  return null;
}

// Gets the reply text from one WhatsApp webhook message object: the text of text messages,
// template quick-reply buttons and interactive buttons, the emoji of a reaction, and "[type]"
// for anything else ("[voice]", "[image]", "[sticker]", …). '' means there is nothing to read.
function extractMessageText(message) {
  if (!message || typeof message !== 'object') return '';
  var type = String(message.type || '');
  if (type === 'text') return message.text ? String(message.text.body || '') : '';
  if (type === 'button' && message.button && (message.button.text || message.button.payload)) {
    return String(message.button.text || message.button.payload);
  }
  var r = type === 'interactive' && message.interactive && message.interactive.button_reply;
  if (r && (r.title || r.id)) return String(r.title || r.id);
  if (type === 'reaction') return message.reaction && message.reaction.emoji ? String(message.reaction.emoji) : '';
  if (type === '') return '';
  return '[' + (type === 'audio' ? 'voice' : type.toLowerCase().replace(/[^a-z_]/g, '')) + ']';
}

// @node-only-start
module.exports = {
  CHOICE: CHOICE,
  SLOT: SLOT,
  parseConfirmationReply: parseConfirmationReply,
  parseSlotReply: parseSlotReply,
  extractMessageText: extractMessageText
};
// @node-only-end
