/**
 * Entry points: setup, form submit, webhook (doGet / doPost), triggers.
 */

// ---------- WhatsApp sending ----------

// Returns { ok, error }. Never throws.
function sendWhatsApp(cfg, body) {
  try {
    var res = UrlFetchApp.fetch(messagesUrl(cfg.graphVersion, cfg.phoneNumberId), {
      method: 'post',
      contentType: 'application/json',
      headers: { Authorization: 'Bearer ' + cfg.token },
      payload: JSON.stringify(body),
      muteHttpExceptions: true
    });
    var code = res.getResponseCode();
    if (code >= 200 && code < 300) return { ok: true, error: '' };
    return { ok: false, error: 'HTTP ' + code + ': ' + String(res.getContentText()).slice(0, 300) };
  } catch (err) {
    return { ok: false, error: String(err && err.message ? err.message : err).slice(0, 300) };
  }
}

function sendTemplate(cfg, waId, baseName, params) {
  return sendWhatsApp(cfg, buildTemplatePayload(waId, templateFor(baseName, cfg.lang), params));
}

function confirmationParams(cfg, o) {
  return [o.name, cfg.shopName, o.product, o.price, o.address];
}

// ---------- Actions from the state machine ----------

function runAction(cfg, sheet, order, action, slot, text) {
  var r = { ok: true, error: '' };
  if (action === ACTION.SEND_SLOT_TEMPLATE) {
    r = sendTemplate(cfg, order.waId, TEMPLATES.SLOT, [order.name, order.product]);
  } else if (action === ACTION.SEND_REMINDER_TEMPLATE) {
    r = sendTemplate(cfg, order.waId, TEMPLATES.REMINDER, [order.name, order.product, cfg.shopName]);
  } else if (action === ACTION.SEND_THANKS_TEMPLATE) {
    r = sendTemplate(cfg, order.waId, TEMPLATES.THANKS, [order.name, order.product, slotLabel(slot, cfg.lang)]);
  } else if (action === ACTION.SEND_ADDRESS_ACK) {
    r = sendWhatsApp(cfg, buildTextPayload(order.waId, addressAckText(cfg.lang, { product: order.product })));
  } else if (action === ACTION.NOTIFY_SELLER_ADDRESS) {
    r = mailSeller(cfg, order, 'addressSubject', 'addressBody');
  } else if (action === ACTION.SEND_HELP) {
    addFlag(sheet, order, 'help');
    r = sendWhatsApp(cfg, buildTextPayload(order.waId, helpText(cfg.lang)));
  } else if (action === ACTION.REASK_SLOT) {
    addFlag(sheet, order, 'slot');
    r = sendTemplate(cfg, order.waId, TEMPLATES.SLOT, [order.name, order.product]);
  } else if (action === ACTION.FORWARD_TO_SELLER) {
    appendNote(sheet, order, 'WhatsApp: ' + text);
    logMessage(order, text, '');
    r = flushForwards(cfg, sheet, new Date(), order.row);
  } else if (action === ACTION.NOTIFY_SELLER_CANCEL) {
    r = mailSeller(cfg, order, 'cancelSubject', 'cancelBody');
  }
  if (!r.ok) appendNote(sheet, order, action + ': ' + r.error);
  return r;
}

// E-mails the seller one of the sellerTexts() subject/body pairs about this order.
function mailSeller(cfg, order, subjectKey, bodyKey, text) {
  if (!cfg.sellerEmail) return { ok: false, error: 'SELLER_EMAIL missing' };
  try {
    var t = sellerTexts(cfg.lang);
    var vars = { name: order.name, phone: order.phone, product: order.product, address: order.address, row: order.row, text: text };
    MailApp.sendEmail(cfg.sellerEmail, fill(t[subjectKey], vars), fill(t[bodyKey], vars));
    return { ok: true, error: '' };
  } catch (err) {
    return { ok: false, error: String(err && err.message ? err.message : err) };
  }
}

// E-mails the waiting forwarded messages, at most one e-mail per order per hour
// (onlyRow: just that order). Returns the first error, if any; failed batches stay waiting.
function flushForwards(cfg, sheet, now, onlyRow) {
  var log = readMessageLog();
  var result = { ok: true, error: '' };
  dueForwardBatches(log, now).forEach(function (b) {
    if (onlyRow && b.row !== onlyRow) return;
    var text = b.indexes.map(function (i) { return '- ' + log[i].text; }).join('\n');
    var r = mailSeller(cfg, readOrder(sheet, b.row), 'forwardSubject', 'forwardBody', text);
    if (!r.ok) {
      if (result.ok) result = r;
      return;
    }
    var messages = getMessagesSheet();
    b.indexes.forEach(function (i) { messages.getRange(i + 2, MESSAGE_HEADERS.length).setValue(now); });
  });
  return result;
}

// Applies one event to one row: status, colour, slot, then side effects.
function applyEvent(cfg, sheet, order, event) {
  var res = transition(order.status, event);
  if (res.changed) setStatus(sheet, order.row, res.status);
  if (res.slot) setCell(sheet, order.row, COL.SLOT, slotLabel(res.slot, cfg.lang));
  res.actions.forEach(function (a) { runAction(cfg, sheet, order, a, res.slot, event.text); });
  return res;
}

// ---------- New order (installable "on form submit" trigger) ----------

function onFormSubmit(e) {
  var lock = LockService.getScriptLock();
  lock.waitLock(30000);
  try {
    var cfg = getConfig();
    var sheet = e && e.range ? e.range.getSheet() : getOrdersSheet();
    var row = e && e.range ? e.range.getRow() : sheet.getLastRow();
    processNewOrder(cfg, sheet, row);
  } finally {
    lock.releaseLock();
  }
}

function processNewOrder(cfg, sheet, row) {
  var order = readOrder(sheet, row);
  if (order.status && order.status !== STATUS.NEW) return; // already handled
  sheet.getRange(row, COL.SHIPPED).insertCheckboxes();
  order.status = STATUS.NEW;
  var phone = normalizeTnPhone(order.phone);
  if (!phone) {
    applyEvent(cfg, sheet, order, { type: EVENT.INVALID_PHONE });
    setCell(sheet, row, COL.NOTE, 'Invalid phone: ' + order.phone);
    return;
  }
  order.waId = toWaId(phone);
  setCell(sheet, row, COL.WA_ID, order.waId);
  var r = sendTemplate(cfg, order.waId, TEMPLATES.CONFIRMATION, confirmationParams(cfg, order));
  if (r.ok) {
    applyEvent(cfg, sheet, order, { type: EVENT.SEND_OK });
    setCell(sheet, row, COL.SENT_AT, new Date());
  } else {
    applyEvent(cfg, sheet, order, { type: EVENT.SEND_FAIL });
    setCell(sheet, row, COL.NOTE, r.error);
  }
}

// ---------- Webhook ----------

function doGet(e) {
  var v = verifyWebhook(e && e.parameter, getConfig().verifyToken);
  return ContentService.createTextOutput(v.body).setMimeType(ContentService.MimeType.TEXT);
}

function doPost(e) {
  var cfg = getConfig();
  var payload = null;
  try {
    payload = JSON.parse(e && e.postData ? e.postData.contents : '');
  } catch (err) {
    payload = null;
  }
  // Only requests forwarded by the relay are accepted (see relay/ and SETUP step 6).
  if (!checkRelaySecret(payload, cfg.relaySecret)) {
    return ContentService.createTextOutput('Forbidden').setMimeType(ContentService.MimeType.TEXT);
  }
  var messages = extractIncomingMessages(payload, cfg.phoneNumberId);
  if (messages.length) {
    var lock = LockService.getScriptLock();
    lock.waitLock(30000);
    try {
      var cache = CacheService.getScriptCache();
      var sheet = getOrdersSheet();
      messages.forEach(function (m) {
        // Meta may deliver the same message more than once.
        if (m.id && cache.get('msg_' + m.id)) return;
        if (m.id) cache.put('msg_' + m.id, '1', 21600);
        handleIncoming(cfg, sheet, m);
      });
    } finally {
      lock.releaseLock();
    }
  }
  return ContentService.createTextOutput('OK').setMimeType(ContentService.MimeType.TEXT);
}

function handleIncoming(cfg, sheet, m) {
  var order = findAwaitingOrder(sheet, m.from);
  var text = extractMessageText(m.message);
  if (text === '') return null; // nothing to read (e.g. a removed reaction)
  if (!order) {
    // Shipped row: closed, the message only goes to the daily summary. Otherwise: no open order, ignored.
    var shipped = findShippedOrder(sheet, m.from);
    if (shipped) logMessage(shipped, text, NOT_MAILED);
    return null;
  }
  setCell(sheet, order.row, COL.LAST_REPLY, text);
  return applyEvent(cfg, sheet, order, {
    type: EVENT.REPLY, text: text, helpSent: hasFlag(order, 'help'), slotReasked: hasFlag(order, 'slot')
  });
}

// ---------- Time-based triggers ----------

// Every 15 minutes: one reminder for orders with no reply after 6 hours, and the waiting
// forwarded messages.
function sendReminders() {
  var lock = LockService.getScriptLock();
  lock.waitLock(30000);
  try {
    var cfg = getConfig();
    var sheet = getOrdersSheet();
    var now = new Date();
    readAllOrders(sheet).forEach(function (o) {
      if (!needsReminder(o, now)) return;
      applyEvent(cfg, sheet, o, { type: EVENT.REMIND });
      setCell(sheet, o.row, COL.REMINDER_AT, now);
    });
    flushForwards(cfg, sheet, now); // forwarded messages that waited for the 1-hour gap
  } finally {
    lock.releaseLock();
  }
}

// Once a day: e-mail summary to the seller.
function sendDailySummary() {
  var cfg = getConfig();
  if (!cfg.sellerEmail) return;
  var now = new Date();
  var s = buildDailySummary(readAllOrders(getOrdersSheet()), now, cfg.lang, readMessageLog());
  var date = Utilities.formatDate(now, Session.getScriptTimeZone(), 'yyyy-MM-dd');
  MailApp.sendEmail(cfg.sellerEmail, fill(sellerTexts(cfg.lang).summarySubject, { date: date }), s.text);
}

// ---------- One-time setup (run by hand from the editor) ----------

function setup() {
  var missing = missingProps();
  if (missing.length) {
    throw new Error('Add these Script Properties first: ' + missing.join(', '));
  }
  var ss = SpreadsheetApp.getActiveSpreadsheet();
  var props = PropertiesService.getScriptProperties();
  var sheet = null;

  if (!props.getProperty('ORDERS_SHEET_ID')) {
    var form = FormApp.create((props.getProperty('SHOP_NAME') || 'Orders') + ' - طلبات / Commandes / Orders');
    form.addTextItem().setTitle('الاسم / Nom / Name').setRequired(true);
    form.addTextItem().setTitle('الهاتف / Téléphone / Phone').setRequired(true);
    form.addTextItem().setTitle('المنتج / Produit / Product').setRequired(true);
    form.addTextItem().setTitle('السعر (د.ت) / Prix (TND) / Price (TND)').setRequired(true);
    form.addParagraphTextItem().setTitle('العنوان / Adresse / Address').setRequired(true);
    form.setDestination(FormApp.DestinationType.SPREADSHEET, ss.getId());
    SpreadsheetApp.flush();
    var formUrl = form.getPublishedUrl();
    ss.getSheets().forEach(function (s) {
      var linked = s.getFormUrl && s.getFormUrl();
      if (linked && linked.indexOf(form.getId()) >= 0) sheet = s;
    });
    if (!sheet) sheet = ss.getSheets()[0];
    props.setProperty('ORDERS_SHEET_ID', String(sheet.getSheetId()));
    props.setProperty('FORM_URL', formUrl);
  } else {
    sheet = getOrdersSheet();
  }

  sheet.getRange(1, COL.WA_ID, 1, SCRIPT_HEADERS.length).setValues([SCRIPT_HEADERS]);
  sheet.setFrozenRows(1);
  // "Shipped" checkboxes for rows that have none yet (never resets a ticked box).
  for (var r = 2; r <= sheet.getLastRow(); r++) {
    var cell = sheet.getRange(r, COL.SHIPPED);
    if (cell.getValues()[0][0] === '') cell.insertCheckboxes();
  }

  ScriptApp.getProjectTriggers().forEach(function (t) { ScriptApp.deleteTrigger(t); });
  ScriptApp.newTrigger('onFormSubmit').forSpreadsheet(ss).onFormSubmit().create();
  ScriptApp.newTrigger('sendReminders').timeBased().everyMinutes(15).create();
  ScriptApp.newTrigger('sendDailySummary').timeBased().everyDays(1).atHour(20).create();

  Logger.log('Form link to share: ' + props.getProperty('FORM_URL'));
}
