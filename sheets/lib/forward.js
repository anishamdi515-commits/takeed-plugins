/**
 * Messages forwarded to the seller (free text, [voice], [image], ...).
 * Every forwarded message is logged; e-mails are batched per order: at most one
 * forward e-mail per order per hour. The daily summary lists the last 24 hours.
 * log entry: { row, at, text, mailed } with mailed = Date of the e-mail, '' (waiting)
 * or NOT_MAILED (never e-mailed: the row was already shipped, summary only).
 */

var FORWARD_MAIL_GAP_MS = 60 * 60 * 1000;
var NOT_MAILED = '-';

function time(v) {
  var t = v ? new Date(v).getTime() : NaN;
  return isNaN(t) ? 0 : t;
}

// Waiting messages that may be e-mailed now, grouped by order row:
// [{ row, indexes: [index in log, ...] }]. An order gets a new e-mail only one hour
// after its previous forward e-mail.
function dueForwardBatches(log, now) {
  var end = time(now);
  var rows = {};
  var order = [];
  (log || []).forEach(function (m, i) {
    var r = rows[m.row];
    if (!r) {
      r = rows[m.row] = { row: m.row, lastMailed: 0, indexes: [] };
      order.push(r);
    }
    if (m.mailed === NOT_MAILED) return;
    if (m.mailed) r.lastMailed = Math.max(r.lastMailed, time(m.mailed));
    else r.indexes.push(i);
  });
  return order.filter(function (r) {
    return r.indexes.length && end - r.lastMailed >= FORWARD_MAIL_GAP_MS;
  }).map(function (r) {
    return { row: r.row, indexes: r.indexes };
  });
}

// Log entries of the 24 hours before `now`, oldest first.
function messagesSince(log, now) {
  var end = time(now);
  return (log || []).filter(function (m) {
    var t = time(m.at);
    return t > end - 24 * 60 * 60 * 1000 && t <= end;
  });
}

// @node-only-start
module.exports = {
  FORWARD_MAIL_GAP_MS: FORWARD_MAIL_GAP_MS,
  NOT_MAILED: NOT_MAILED,
  dueForwardBatches: dueForwardBatches,
  messagesSince: messagesSince
};
// @node-only-end
