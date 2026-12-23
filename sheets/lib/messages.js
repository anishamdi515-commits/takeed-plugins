/**
 * Template names, languages and the few free-text messages.
 * TEMPLATE_LANG is one of: ar (Modern Standard Arabic), tn (Tunisian darija),
 * fr, en. Darija templates use the "ar" language code with a "_tn" name suffix,
 * because Meta has no separate code for Tunisian Arabic.
 */

var TEMPLATES = {
  CONFIRMATION: 'cod_order_confirmation',
  SLOT: 'cod_delivery_slot',
  REMINDER: 'cod_order_reminder',
  THANKS: 'cod_order_thanks'
};

var LANGS = ['ar', 'tn', 'fr', 'en'];

function resolveLang(lang) {
  var l = String(lang || '').toLowerCase().trim();
  return LANGS.indexOf(l) >= 0 ? l : 'ar';
}

// Returns { name, code } for the Cloud API template object.
function templateFor(baseName, lang) {
  var l = resolveLang(lang);
  if (l === 'tn') return { name: baseName + '_tn', code: 'ar' };
  return { name: baseName, code: l };
}

var SLOT_LABELS = {
  ar: { morning: 'الصباح', evening: 'المساء' },
  tn: { morning: 'الصباح', evening: 'العشية' },
  fr: { morning: 'le matin', evening: 'le soir' },
  en: { morning: 'morning', evening: 'evening' }
};

function slotLabel(slot, lang) {
  return SLOT_LABELS[resolveLang(lang)][slot] || '';
}

// The Slot column holds a translated label: back to 'morning' / 'evening' (any language), else ''.
function slotKey(label) {
  for (var l in SLOT_LABELS) {
    for (var key in SLOT_LABELS[l]) if (SLOT_LABELS[l][key] === label) return key;
  }
  return '';
}

// Free text sent inside the 24h window after the buyer replied 3.
var ADDRESS_ACK = {
  ar: 'تم تسجيل طلب تغيير العنوان للطلب {product}. سيتصل بك البائع.',
  tn: 'سجلنا طلب تبديل العنوان متاع الكوموند {product}. البايع باش يكلمك.',
  fr: 'Votre demande de changement d\'adresse pour la commande {product} est enregistrée. Le vendeur va vous contacter.',
  en: 'Your address change request for the order {product} is recorded. The seller will contact you.'
};

function fill(text, vars) {
  return text.replace(/\{(\w+)\}/g, function (all, key) {
    return vars && vars[key] !== undefined ? String(vars[key]) : all;
  });
}

function addressAckText(lang, vars) {
  return fill(ADDRESS_ACK[resolveLang(lang)], vars);
}

// Free text sent once per order when the buyer writes something that is not 1, 2 or 3.
var HELP = {
  ar: 'الرجاء الرد برقم واحد فقط:\n1 = تأكيد الطلب\n2 = إلغاء الطلب\n3 = تغيير العنوان',
  tn: 'جاوب برقم واحد برك:\n1 = نأكد الكوموند\n2 = نلغي الكوموند\n3 = نبدل العنوان',
  fr: 'Merci de répondre par un seul chiffre :\n1 = confirmer\n2 = annuler\n3 = changer l\'adresse',
  en: 'Please reply with one number:\n1 = confirm\n2 = cancel\n3 = change address'
};

function helpText(lang) {
  return HELP[resolveLang(lang)];
}

// Seller e-mails. Darija sellers get the Arabic version.
var SELLER = {
  ar: {
    addressSubject: 'طلب تغيير عنوان: {name}',
    addressBody: 'الزبون {name} ({phone}) طلب تغيير عنوان الطلب {product}.\nالعنوان الحالي: {address}\nالسطر في الجدول: {row}',
    forwardSubject: 'رسالة من الزبون: {name}',
    forwardBody: 'الزبون {name} ({phone}) كتب على واتساب بخصوص الطلب {product}:\n{text}\nالسطر في الجدول: {row}',
    cancelSubject: 'إلغاء بعد التأكيد: {name}',
    cancelBody: 'الزبون {name} ({phone}) أكّد الطلب {product} ثم ألغاه (رد 2).\nلا ترسل الطلب.\nالسطر في الجدول: {row}',
    summarySubject: 'ملخص الطلبات {date}',
    summaryIntro: 'ملخص الطلبات خلال آخر 24 ساعة:',
    total: 'طلبات جديدة',
    confirmed: 'مؤكدة',
    morning: 'صباحًا',
    evening: 'مساءً',
    awaiting: 'في انتظار الرد',
    cancelled: 'ملغاة',
    addressChange: 'تغيير العنوان',
    notSent: 'لم تُرسل (رقم خاطئ أو خطأ)',
    addressList: 'طلبات تغيير العنوان:',
    messagesList: 'رسائل الزبائن خلال آخر 24 ساعة:',
    shipped: 'تم الشحن'
  },
  fr: {
    addressSubject: 'Changement d\'adresse : {name}',
    addressBody: 'Le client {name} ({phone}) demande de changer l\'adresse de la commande {product}.\nAdresse actuelle : {address}\nLigne du tableau : {row}',
    forwardSubject: 'Message du client : {name}',
    forwardBody: 'Le client {name} ({phone}) a écrit sur WhatsApp au sujet de la commande {product} :\n{text}\nLigne du tableau : {row}',
    cancelSubject: 'Annulation après confirmation : {name}',
    cancelBody: 'Le client {name} ({phone}) avait confirmé la commande {product}, puis a répondu 2 (annuler).\nNe l\'expédiez pas.\nLigne du tableau : {row}',
    summarySubject: 'Résumé des commandes {date}',
    summaryIntro: 'Résumé des commandes des dernières 24 heures :',
    total: 'Nouvelles commandes',
    confirmed: 'Confirmées',
    morning: 'matin',
    evening: 'soir',
    awaiting: 'En attente de réponse',
    cancelled: 'Annulées',
    addressChange: 'Changement d\'adresse',
    notSent: 'Non envoyées (numéro invalide ou erreur)',
    addressList: 'Demandes de changement d\'adresse :',
    messagesList: 'Messages des clients des dernières 24 heures :',
    shipped: 'expédiée'
  },
  en: {
    addressSubject: 'Address change request: {name}',
    addressBody: 'Buyer {name} ({phone}) asked to change the address of the order {product}.\nCurrent address: {address}\nSheet row: {row}',
    forwardSubject: 'Message from buyer: {name}',
    forwardBody: 'Buyer {name} ({phone}) wrote on WhatsApp about the order {product}:\n{text}\nSheet row: {row}',
    cancelSubject: 'Cancelled after confirming: {name}',
    cancelBody: 'Buyer {name} ({phone}) confirmed the order {product}, then replied 2 (cancel).\nDo not ship it.\nSheet row: {row}',
    summarySubject: 'Order summary {date}',
    summaryIntro: 'Orders from the last 24 hours:',
    total: 'New orders',
    confirmed: 'Confirmed',
    morning: 'morning',
    evening: 'evening',
    awaiting: 'Waiting for reply',
    cancelled: 'Cancelled',
    addressChange: 'Address change',
    notSent: 'Not sent (bad number or error)',
    addressList: 'Address change requests:',
    messagesList: 'Messages from buyers in the last 24 hours:',
    shipped: 'shipped'
  }
};

function sellerTexts(lang) {
  var l = resolveLang(lang);
  return SELLER[l === 'tn' ? 'ar' : l];
}

// @node-only-start
module.exports = {
  TEMPLATES: TEMPLATES,
  LANGS: LANGS,
  resolveLang: resolveLang,
  templateFor: templateFor,
  slotLabel: slotLabel,
  slotKey: slotKey,
  addressAckText: addressAckText,
  helpText: helpText,
  sellerTexts: sellerTexts,
  fill: fill
};
// @node-only-end
