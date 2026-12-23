/**
 * Settings. Secrets live ONLY in Script Properties
 * (Apps Script editor > Project Settings > Script Properties).
 */
var REQUIRED_PROPS = ['WA_TOKEN', 'WA_PHONE_NUMBER_ID', 'WA_VERIFY_TOKEN', 'SELLER_EMAIL', 'SHOP_NAME', 'RELAY_SHARED_SECRET'];

function getConfig() {
  var p = PropertiesService.getScriptProperties().getProperties();
  return {
    token: p.WA_TOKEN || '',
    phoneNumberId: p.WA_PHONE_NUMBER_ID || '',
    verifyToken: p.WA_VERIFY_TOKEN || '',
    relaySecret: p.RELAY_SHARED_SECRET || '',
    sellerEmail: p.SELLER_EMAIL || '',
    shopName: p.SHOP_NAME || '',
    lang: resolveLang(p.TEMPLATE_LANG),
    graphVersion: p.GRAPH_VERSION || 'v23.0',
    sheetId: p.ORDERS_SHEET_ID || ''
  };
}

function missingProps() {
  var p = PropertiesService.getScriptProperties().getProperties();
  return REQUIRED_PROPS.filter(function (k) { return !p[k]; });
}
