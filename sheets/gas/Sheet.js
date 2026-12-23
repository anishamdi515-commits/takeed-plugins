/**
 * Orders sheet layout. Columns 1-6 come from the Google Form,
 * columns 7-15 are written by the script, column 16 is the seller's "Shipped" checkbox.
 * Forwarded buyer messages are logged in a second sheet, "Messages".
 */
var COL = {
  TIMESTAMP: 1,
  NAME: 2,
  PHONE: 3,
  PRODUCT: 4,
  PRICE: 5,
  ADDRESS: 6,
  WA_ID: 7,
  STATUS: 8,
  SLOT: 9,
  SENT_AT: 10,
  REMINDER_AT: 11,
  LAST_REPLY: 12,
  UPDATED_AT: 13,
  NOTE: 14,
  FLAGS: 15, // "help", "slot": what was already sent once to this order (comma separated)
  SHIPPED: 16 // checkbox ticked by the seller: the row is closed
};
var LAST_COL = 16;

var MESSAGES_SHEET = 'Messages';
var MESSAGE_HEADERS = ['الوقت / Time', 'السطر / Row', 'الاسم / Name', 'الهاتف / Phone', 'الرسالة / Message', 'أُرسل بالبريد / E-mailed'];

var SCRIPT_HEADERS = [
  'WhatsApp', 'الحالة / Status', 'الوقت / Slot', 'أُرسل / Sent at',
  'تذكير / Reminder at', 'آخر رد / Last reply', 'تحديث / Updated', 'ملاحظة / Note', 'علامات / Flags', 'تم الشحن / Shipped'
];

var STATUS_COLORS = {
  new: '#ffffff',
  sent: '#fff4c2',
  reminded: '#ffe08a',
  awaiting_slot: '#d6eaff',
  confirmed: '#c8f2c8',
  cancelled: '#f4c7c3',
  address_change: '#ffd8a8',
  failed: '#e06666',
  invalid_phone: '#e06666'
};

function getOrdersSheet() {
  var ss = SpreadsheetApp.getActiveSpreadsheet();
  var id = getConfig().sheetId;
  if (id) {
    var sheets = ss.getSheets();
    for (var i = 0; i < sheets.length; i++) {
      if (String(sheets[i].getSheetId()) === String(id)) return sheets[i];
    }
  }
  return ss.getSheets()[0];
}

function rowToOrder(v, row) {
  return {
    row: row,
    timestamp: v[COL.TIMESTAMP - 1],
    name: String(v[COL.NAME - 1] || ''),
    phone: String(v[COL.PHONE - 1] || ''),
    product: String(v[COL.PRODUCT - 1] || ''),
    price: String(v[COL.PRICE - 1] || ''),
    address: String(v[COL.ADDRESS - 1] || ''),
    waId: String(v[COL.WA_ID - 1] || ''),
    status: String(v[COL.STATUS - 1] || ''),
    slot: String(v[COL.SLOT - 1] || ''),
    sentAt: v[COL.SENT_AT - 1],
    reminderAt: v[COL.REMINDER_AT - 1],
    note: String(v[COL.NOTE - 1] || ''),
    flags: String(v[COL.FLAGS - 1] || ''),
    shipped: v[COL.SHIPPED - 1] === true || String(v[COL.SHIPPED - 1]).toUpperCase() === 'TRUE'
  };
}

function readOrder(sheet, row) {
  return rowToOrder(sheet.getRange(row, 1, 1, LAST_COL).getValues()[0], row);
}

function readAllOrders(sheet) {
  var last = sheet.getLastRow();
  if (last < 2) return [];
  return sheet.getRange(2, 1, last - 1, LAST_COL).getValues().map(function (v, i) {
    return rowToOrder(v, i + 2);
  });
}

function setCell(sheet, row, col, value) {
  sheet.getRange(row, col).setValue(value);
}

// Adds a line to the row note, keeping what is already there.
function appendNote(sheet, order, line) {
  order.note = order.note ? order.note + '\n' + line : line;
  setCell(sheet, order.row, COL.NOTE, order.note);
}

function hasFlag(order, flag) {
  return order.flags.split(',').indexOf(flag) >= 0;
}

function addFlag(sheet, order, flag) {
  order.flags = order.flags ? order.flags + ',' + flag : flag;
  setCell(sheet, order.row, COL.FLAGS, order.flags);
}

function setStatus(sheet, row, status) {
  setCell(sheet, row, COL.STATUS, status);
  setCell(sheet, row, COL.UPDATED_AT, new Date());
  sheet.getRange(row, 1, 1, LAST_COL).setBackground(STATUS_COLORS[status] || '#ffffff');
}

// Most recent order of this WhatsApp number that still waits for a reply (never a shipped one).
function findAwaitingOrder(sheet, waId) {
  var orders = readAllOrders(sheet);
  for (var i = orders.length - 1; i >= 0; i--) {
    if (orders[i].waId === waId && !orders[i].shipped && isAwaitingReply(orders[i].status)) return orders[i];
  }
  return null;
}

// Most recent shipped order of this WhatsApp number.
function findShippedOrder(sheet, waId) {
  var orders = readAllOrders(sheet);
  for (var i = orders.length - 1; i >= 0; i--) {
    if (orders[i].waId === waId && orders[i].shipped) return orders[i];
  }
  return null;
}

// ---------- "Messages" sheet: forwarded buyer messages ----------

function getMessagesSheet() {
  var ss = SpreadsheetApp.getActiveSpreadsheet();
  var s = ss.getSheetByName(MESSAGES_SHEET);
  if (!s) {
    s = ss.insertSheet(MESSAGES_SHEET, ss.getSheets().length);
    s.getRange(1, 1, 1, MESSAGE_HEADERS.length).setValues([MESSAGE_HEADERS]);
    s.setFrozenRows(1);
  }
  return s;
}

// mailed: '' (to e-mail) or NOT_MAILED (summary only).
function logMessage(order, text, mailed) {
  getMessagesSheet().appendRow([new Date(), order.row, order.name, order.phone, text, mailed]);
}

// [{ row, at, name, phone, text, mailed, shipped }], one per line of the Messages sheet.
function readMessageLog() {
  var s = getMessagesSheet();
  var last = s.getLastRow();
  if (last < 2) return [];
  return s.getRange(2, 1, last - 1, MESSAGE_HEADERS.length).getValues().map(function (v) {
    return { at: v[0], row: Number(v[1]), name: String(v[2]), phone: String(v[3]), text: String(v[4]), mailed: v[5], shipped: v[5] === NOT_MAILED };
  });
}
