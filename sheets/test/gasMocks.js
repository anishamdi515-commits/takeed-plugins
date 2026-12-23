/**
 * Minimal fakes of the Apps Script services used by Code.gs.
 * Loads the built dist/Code.gs into a VM context, like Apps Script does.
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { build } = require('../build');

class FakeSheet {
  constructor(rows, name = 'Form responses 1') {
    this.rows = rows.map((r) => r.slice());
    this.backgrounds = {};
    this.checkboxes = new Set(); // "row:col" cells with a checkbox
    this.name = name;
  }
  getName() { return this.name; }
  appendRow(values) { this.rows.push(values.slice()); return this; }
  ensure(row, col) {
    while (this.rows.length < row) this.rows.push([]);
    const r = this.rows[row - 1];
    while (r.length < col) r.push('');
  }
  getRange(row, col, numRows = 1, numCols = 1) {
    const sheet = this;
    return {
      getValues() {
        const out = [];
        for (let i = 0; i < numRows; i++) {
          sheet.ensure(row + i, col + numCols - 1);
          out.push(sheet.rows[row + i - 1].slice(col - 1, col - 1 + numCols));
        }
        return out;
      },
      setValue(v) { sheet.ensure(row, col); sheet.rows[row - 1][col - 1] = v; return this; },
      setValues(vals) {
        vals.forEach((r, i) => r.forEach((v, j) => { sheet.ensure(row + i, col + j); sheet.rows[row + i - 1][col + j - 1] = v; }));
        return this;
      },
      setBackground(color) { for (let i = 0; i < numRows; i++) sheet.backgrounds[row + i] = color; return this; },
      insertCheckboxes() {
        for (let i = 0; i < numRows; i++) {
          sheet.ensure(row + i, col);
          sheet.rows[row + i - 1][col - 1] = false;
          sheet.checkboxes.add((row + i) + ':' + col);
        }
        return this;
      },
      getRow() { return row; },
      getSheet() { return sheet; }
    };
  }
  getLastRow() { return this.rows.length; }
  getSheetId() { return 0; }
  setFrozenRows() {}
  cell(row, col) { return (this.rows[row - 1] || [])[col - 1]; }
}

function makeEnv({ rows, props, fetchCode = 200 } = {}) {
  const sheet = new FakeSheet(rows || [['Timestamp', 'Name', 'Phone', 'Product', 'Price', 'Address']]);
  const sheets = [sheet];
  const fetches = [];
  const mails = [];
  const cacheStore = {};
  const triggers = [];
  const properties = Object.assign({
    WA_TOKEN: 'TEST_TOKEN',
    WA_PHONE_NUMBER_ID: 'PNID',
    WA_VERIFY_TOKEN: 'verify-me',
    SELLER_EMAIL: 'seller@example.com',
    SHOP_NAME: 'Boutique Test',
    TEMPLATE_LANG: 'en',
    RELAY_SHARED_SECRET: 'relay-secret'
  }, props || {});
  const env = { fetchCode, fetchThrows: false, mailThrows: false };

  const context = {
    console,
    JSON,
    Date,
    PropertiesService: {
      getScriptProperties: () => ({
        getProperties: () => Object.assign({}, properties),
        getProperty: (k) => (k in properties ? properties[k] : null),
        setProperty: (k, v) => { properties[k] = v; }
      })
    },
    SpreadsheetApp: {
      getActiveSpreadsheet: () => ({
        getSheets: () => sheets.slice(),
        getId: () => 'SSID',
        getSheetByName: (n) => sheets.find((s) => s.getName() === n) || null,
        insertSheet: (n, index) => { const s = new FakeSheet([], n); sheets.splice(index, 0, s); return s; }
      }),
      flush: () => {}
    },
    UrlFetchApp: {
      fetch: (url, opts) => {
        if (env.fetchThrows) throw new Error('network down');
        fetches.push({ url, opts, body: JSON.parse(opts.payload) });
        return { getResponseCode: () => env.fetchCode, getContentText: () => '{"error":"x"}' };
      }
    },
    MailApp: {
      sendEmail: (to, subject, body) => {
        if (env.mailThrows) throw new Error('quota');
        mails.push({ to, subject, body });
      }
    },
    ContentService: {
      MimeType: { TEXT: 'text/plain' },
      createTextOutput: (text) => ({ text, setMimeType() { return this; } })
    },
    LockService: { getScriptLock: () => ({ waitLock: () => {}, releaseLock: () => {} }) },
    CacheService: {
      getScriptCache: () => ({ get: (k) => cacheStore[k] || null, put: (k, v) => { cacheStore[k] = v; } })
    },
    Utilities: { formatDate: (d) => d.toISOString().slice(0, 10) },
    Session: { getScriptTimeZone: () => 'Africa/Tunis' },
    Logger: { log: () => {} },
    ScriptApp: {
      getProjectTriggers: () => triggers.slice(),
      deleteTrigger: (t) => triggers.splice(triggers.indexOf(t), 1),
      newTrigger: (fn) => {
        const t = { fn };
        const b = {
          forSpreadsheet: () => b, onFormSubmit: () => { t.type = 'formSubmit'; return b; },
          timeBased: () => b, everyMinutes: (n) => { t.type = 'every' + n + 'min'; return b; },
          everyDays: () => { t.type = 'daily'; return b; }, atHour: (h) => { t.hour = h; return b; },
          create: () => { triggers.push(t); return t; }
        };
        return b;
      }
    },
    FormApp: {
      DestinationType: { SPREADSHEET: 'SPREADSHEET' },
      create: () => {
        const item = { setTitle() { return item; }, setRequired() { return item; } };
        return {
          addTextItem: () => item,
          addParagraphTextItem: () => item,
          setDestination: () => {},
          getPublishedUrl: () => 'https://forms.example/viewform',
          getId: () => 'FORMID'
        };
      }
    }
  };
  vm.createContext(context);
  vm.runInContext(build(), context, { filename: 'Code.gs' });
  const messages = () => sheets.find((s) => s.getName() === 'Messages');
  return { ctx: context, sheet, sheets, messages, fetches, mails, properties, triggers, env };
}

function webhookEvent(from, text, id, phoneNumberId = 'PNID', relaySecret = 'relay-secret') {
  return {
    postData: {
      contents: JSON.stringify({
        object: 'whatsapp_business_account',
        entry: [{ changes: [{ field: 'messages', value: {
          metadata: { phone_number_id: phoneNumberId },
          messages: [{ from, id, type: 'text', text: { body: text } }]
        } }] }],
        relay_secret: relaySecret
      })
    }
  };
}

module.exports = { makeEnv, webhookEvent, FakeSheet };
