/**
 * Daily summary for the seller (plain text e-mail body).
 * orders: [{ timestamp, name, phone, product, address, status, slot }]
 * messages: forwarded buyer messages, [{ at, name, phone, text, shipped }] (see forward.js)
 */
// @node-only-start
var STATUS = require('./state').STATUS;
var SLOT = require('./reply').SLOT;
var sellerTexts = require('./messages').sellerTexts;
var slotKey = require('./messages').slotKey;
var messagesSince = require('./forward').messagesSince;
// @node-only-end

var DAY_MS = 24 * 60 * 60 * 1000;

function countSummary(orders, now) {
  var end = new Date(now).getTime();
  var start = end - DAY_MS;
  var c = { total: 0, confirmed: 0, morning: 0, evening: 0, awaiting: 0, cancelled: 0, addressChange: 0, notSent: 0, addressOrders: [] };
  (orders || []).forEach(function (o) {
    var t = new Date(o.timestamp).getTime();
    if (isNaN(t) || t < start || t > end) return;
    c.total++;
    switch (o.status) {
      case STATUS.CONFIRMED:
        c.confirmed++;
        if (slotKey(o.slot) === SLOT.MORNING) c.morning++;
        if (slotKey(o.slot) === SLOT.EVENING) c.evening++;
        break;
      case STATUS.SENT:
      case STATUS.REMINDED:
      case STATUS.AWAITING_SLOT:
      case STATUS.NEW:
        c.awaiting++;
        break;
      case STATUS.CANCELLED:
        c.cancelled++;
        break;
      case STATUS.ADDRESS_CHANGE:
        c.addressChange++;
        c.addressOrders.push(o);
        break;
      default:
        c.notSent++;
    }
  });
  return c;
}

function buildDailySummary(orders, now, lang, messages) {
  var t = sellerTexts(lang);
  var c = countSummary(orders, now);
  var lines = [
    t.summaryIntro,
    '',
    t.total + ': ' + c.total,
    t.confirmed + ': ' + c.confirmed + ' (' + t.morning + ': ' + c.morning + ', ' + t.evening + ': ' + c.evening + ')',
    t.awaiting + ': ' + c.awaiting,
    t.cancelled + ': ' + c.cancelled,
    t.addressChange + ': ' + c.addressChange,
    t.notSent + ': ' + c.notSent
  ];
  if (c.addressOrders.length) {
    lines.push('', t.addressList);
    c.addressOrders.forEach(function (o) {
      lines.push('- ' + o.name + ' (' + o.phone + '): ' + o.product);
    });
  }
  var recent = messagesSince(messages, now);
  if (recent.length) {
    lines.push('', t.messagesList);
    recent.forEach(function (m) {
      lines.push('- ' + m.name + ' (' + m.phone + ')' + (m.shipped ? ' [' + t.shipped + ']' : '') + ': ' + m.text);
    });
  }
  return { counts: c, messages: recent.length, text: lines.join('\n') };
}

// @node-only-start
module.exports = { countSummary: countSummary, buildDailySummary: buildDailySummary };
// @node-only-end
