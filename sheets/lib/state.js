/**
 * Order state machine.
 * transition(status, event) returns { status, slot, actions, changed }.
 * It never talks to WhatsApp or the sheet: the caller runs the actions.
 * A REPLY event is { type, text, helpSent, slotReasked }: the two flags say whether this order
 * already got the help message / the slot question again (each is sent at most once per order).
 *
 *   sent / reminded --1--> awaiting_slot [send_slot_template]
 *                   --2--> cancelled
 *                   --3--> address_change [send_address_ack, notify_seller_address]
 *                   --?--> (same) [send_help once, forward_to_seller]
 *   awaiting_slot   --A/B--> confirmed [send_thanks_template]
 *                   --2----> cancelled [notify_seller_cancel]            (change of mind)
 *                   --1----> (same)                                      (same answer twice)
 *                   --?----> (same) [reask_slot once, then forward_to_seller]
 *   confirmed       --2----> cancelled [notify_seller_cancel]            (change of mind)
 *                   --1/A/B> (same)                                      (same answer twice)
 *                   --?----> (same) [forward_to_seller]
 * "?" is anything else: free text, emoji, or [voice] / [image] / [sticker] / ….
 */
// @node-only-start
var reply = require('./reply');
var parseConfirmationReply = reply.parseConfirmationReply;
var parseSlotReply = reply.parseSlotReply;
var CHOICE = reply.CHOICE;
// @node-only-end

var STATUS = {
  NEW: 'new',
  INVALID_PHONE: 'invalid_phone',
  FAILED: 'failed',
  SENT: 'sent',
  REMINDED: 'reminded',
  AWAITING_SLOT: 'awaiting_slot',
  CONFIRMED: 'confirmed',
  CANCELLED: 'cancelled',
  ADDRESS_CHANGE: 'address_change'
};

var EVENT = {
  INVALID_PHONE: 'invalid_phone',
  SEND_OK: 'send_ok',
  SEND_FAIL: 'send_fail',
  REPLY: 'reply',
  REMIND: 'remind'
};

var ACTION = {
  SEND_SLOT_TEMPLATE: 'send_slot_template',
  SEND_REMINDER_TEMPLATE: 'send_reminder_template',
  SEND_THANKS_TEMPLATE: 'send_thanks_template',
  SEND_ADDRESS_ACK: 'send_address_ack',
  NOTIFY_SELLER_ADDRESS: 'notify_seller_address',
  SEND_HELP: 'send_help',
  REASK_SLOT: 'reask_slot',
  FORWARD_TO_SELLER: 'forward_to_seller',
  NOTIFY_SELLER_CANCEL: 'notify_seller_cancel'
};

var REMINDER_DELAY_MS = 6 * 60 * 60 * 1000;

// Statuses where a buyer message still belongs to the order (confirmed: the buyer can still cancel).
function isAwaitingReply(status) {
  return status === STATUS.SENT || status === STATUS.REMINDED || status === STATUS.AWAITING_SLOT ||
    status === STATUS.CONFIRMED;
}

function result(status, actions, slot) {
  return { status: status, slot: slot || null, actions: actions || [], changed: true };
}

// Status stays, but the caller may still have actions to run.
function same(status, actions) {
  return { status: status, slot: null, actions: actions || [], changed: false };
}

function unchanged(status) {
  return same(status);
}

function transition(status, event) {
  var type = event && event.type;

  if (status === STATUS.NEW) {
    if (type === EVENT.SEND_OK) return result(STATUS.SENT);
    if (type === EVENT.SEND_FAIL) return result(STATUS.FAILED);
    if (type === EVENT.INVALID_PHONE) return result(STATUS.INVALID_PHONE);
    return unchanged(status);
  }

  if (status === STATUS.SENT || status === STATUS.REMINDED) {
    if (type === EVENT.REPLY) {
      var choice = parseConfirmationReply(event.text);
      if (choice === CHOICE.CONFIRM) return result(STATUS.AWAITING_SLOT, [ACTION.SEND_SLOT_TEMPLATE]);
      if (choice === CHOICE.CANCEL) return result(STATUS.CANCELLED);
      if (choice === CHOICE.CHANGE_ADDRESS) {
        return result(STATUS.ADDRESS_CHANGE, [ACTION.SEND_ADDRESS_ACK, ACTION.NOTIFY_SELLER_ADDRESS]);
      }
      return same(status, event.helpSent ? [ACTION.FORWARD_TO_SELLER] : [ACTION.SEND_HELP, ACTION.FORWARD_TO_SELLER]);
    }
    // Only one reminder ever: REMINDED does not accept REMIND.
    if (type === EVENT.REMIND && status === STATUS.SENT) {
      return result(STATUS.REMINDED, [ACTION.SEND_REMINDER_TEMPLATE]);
    }
    return unchanged(status);
  }

  if ((status === STATUS.AWAITING_SLOT || status === STATUS.CONFIRMED) && type === EVENT.REPLY) {
    var menu = parseConfirmationReply(event.text);
    var slot = parseSlotReply(event.text);
    if (menu === CHOICE.CANCEL) return result(STATUS.CANCELLED, [ACTION.NOTIFY_SELLER_CANCEL]);
    if (menu === CHOICE.CONFIRM) return unchanged(status);
    if (status === STATUS.CONFIRMED) return slot ? unchanged(status) : same(status, [ACTION.FORWARD_TO_SELLER]);
    if (slot) return result(STATUS.CONFIRMED, [ACTION.SEND_THANKS_TEMPLATE], slot);
    return same(status, [event.slotReasked ? ACTION.FORWARD_TO_SELLER : ACTION.REASK_SLOT]);
  }

  return unchanged(status);
}

// True when the order got no reply 6 hours after the first template (never once shipped).
function needsReminder(order, now) {
  if (!order || order.status !== STATUS.SENT || !order.sentAt || order.shipped) return false;
  var sent = new Date(order.sentAt).getTime();
  if (isNaN(sent)) return false;
  return new Date(now).getTime() - sent >= REMINDER_DELAY_MS;
}

// @node-only-start
module.exports = {
  STATUS: STATUS,
  EVENT: EVENT,
  ACTION: ACTION,
  REMINDER_DELAY_MS: REMINDER_DELAY_MS,
  isAwaitingReply: isAwaitingReply,
  transition: transition,
  needsReminder: needsReminder
};
// @node-only-end
