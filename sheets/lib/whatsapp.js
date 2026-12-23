/**
 * Builds WhatsApp Cloud API request bodies (POST /{phone-number-id}/messages).
 */

// Template parameters may not contain new lines, tabs or more than 4 spaces in a row,
// and may not be empty.
function cleanParam(value) {
  var s = String(value === null || value === undefined ? '' : value)
    .replace(/[\r\n\t]+/g, ' ')
    .replace(/ {2,}/g, ' ')
    .trim();
  return s === '' ? '-' : s;
}

function buildTemplatePayload(to, template, params) {
  var body = {
    messaging_product: 'whatsapp',
    recipient_type: 'individual',
    to: String(to),
    type: 'template',
    template: { name: template.name, language: { code: template.code } }
  };
  if (params && params.length) {
    body.template.components = [{
      type: 'body',
      parameters: params.map(function (p) { return { type: 'text', text: cleanParam(p) }; })
    }];
  }
  return body;
}

function buildTextPayload(to, text) {
  return {
    messaging_product: 'whatsapp',
    recipient_type: 'individual',
    to: String(to),
    type: 'text',
    text: { body: String(text) }
  };
}

function messagesUrl(graphVersion, phoneNumberId) {
  return 'https://graph.facebook.com/' + (graphVersion || 'v23.0') + '/' + phoneNumberId + '/messages';
}

// @node-only-start
module.exports = {
  cleanParam: cleanParam,
  buildTemplatePayload: buildTemplatePayload,
  buildTextPayload: buildTextPayload,
  messagesUrl: messagesUrl
};
// @node-only-end
