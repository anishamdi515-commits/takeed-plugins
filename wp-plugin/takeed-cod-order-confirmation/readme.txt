=== Takeed COD Buyer Confirmation for WooCommerce ===
Contributors: anishamdi
Tags: cod, cash-on-delivery, whatsapp, order-confirmation, fake-orders
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Cut refused cash-on-delivery orders: confirm each order on your current WhatsApp in one click. No API, no fees. Optional auto mode.

== Description ==

Every cash-on-delivery order that nobody confirmed is a gamble: if the buyer refuses the parcel, you pay the shipping both ways and the stock is blocked for days. This plugin asks the buyer to confirm **before** you ship, and writes the answer into the WooCommerce order.

Three pillars, all free, no paid version and no limit:

1. **Confirm.** Quick Confirm: one click on your own WhatsApp (or WhatsApp Web), no API, no Meta app, no fees. Or Auto mode: the official WhatsApp Cloud API sends the message for you.
2. **Guard.** Orders cancelled before shipping are counted and priced in a savings card. It works next to [Takeed Refusal Guard](https://wordpress.org/plugins/takeed-refusal-guard/), which remembers the buyers who refused a parcel and tags, warns or hides cash on delivery at their next order.
3. **Signal.** Meta Signal (optional, off by default) tells your own Meta Pixel which orders were real: the Purchase is sent for confirmed orders only, never for every order placed.

= Quick Confirm (default, no API needed) =

1. A buyer places a cash-on-delivery order.
2. In the orders list (or in the **Confirm queue**, about 5 seconds per order) you click **WhatsApp**. Your own WhatsApp opens in a new tab with the message ready, in Arabic, Tunisian, Algerian, Moroccan, Egyptian, Gulf, French or English. You press send. Every message text is editable.
3. The message holds two links. The buyer taps the confirm link (or the cancel link), sees a small page with the order number and the total, and presses ONE button.
4. Only that button changes the order. Opening the link, a link preview or a security scanner never confirms or cancels anything.
5. The order note says "Confirmed by customer via Quick Confirm link". The order ends in the same state, with the same notes and hooks, as an answer over the Cloud API, so Takeed Refusal Guard, the daily summary and Meta Signal react the same way.
6. No answer? After 24 hours (you can change it) the order shows under **No reply yet** in the Confirm queue. Click **Send follow-up**: WhatsApp opens with one short reminder in the same dialect, with fresh links. Still nothing after the same delay: click **Mark "no reply"** and decide whether to ship. One follow-up per order, never more.

Links are signed (HMAC-SHA256, with a key built from your own WordPress salt and the order key), expire after 72 hours (you can change it), contain no personal data, and a link of one order never works on another.

Optional: a **Confirm my order now** button on the thank-you page, using the same signed link (off by default).

= Auto mode (WhatsApp Cloud API) =

If you fill in your own WhatsApp Cloud API credentials, the plugin sends your approved "utility" template to every new cash-on-delivery order and handles the replies by itself. It uses your own Meta app and your own WhatsApp Business phone number. There is no account to open with us and no service in between.

1. A buyer places an order with the "Cash on delivery" payment method. The plugin sends your approved WhatsApp "utility" template to the billing phone: reply 1 to confirm, 2 to cancel, 3 to change the address.
2. **Reply 1:** the order note says "Buyer confirmed", and the buyer is asked for a delivery slot: A = morning, B = evening (in Arabic: أ / ب).
3. **Reply A or B:** the slot is saved on the order and the buyer gets a short confirmation.
4. **Reply 2:** the order is cancelled and the buyer is told.
5. **Reply 3:** the order is put on hold with the note "Call the buyer before shipping", and you get an e-mail with the buyer's number.
6. **No reply:** after 6 hours (you choose 1 to 72) exactly one reminder template is sent. If there is still no answer after the same delay again, the order note says so.
7. **Change of mind:** a buyer who confirmed and then replies 2 before the order is completed gets the order cancelled, and you get an e-mail saying "do not ship it".
8. **Anything else** (free text, emoji, voice note, image, sticker): it is added to the order notes at once. The first message of an order is e-mailed to you straight away; later ones are grouped into at most one e-mail per order per hour. The buyer gets one short "please reply 1, 2 or 3" message per order, never more.
9. **Every day** you get one e-mail: confirmed, cancelled, no reply, address changes, morning and evening slots, and the buyer messages of the last 24 hours.

= What the buyer can type (Auto mode) =

* Western or Arabic-Indic digits: 1 or ١, 2 or ٢, 3 or ٣.
* Latin or Arabic letters for the slot: A or أ, B or ب, upper or lower case.
* Extra spaces, a trailing dot or "!" are fine: " 1. " counts as 1.

= Savings dashboard =

Enter the average cost of a refused parcel (round trip, in your currency) and the dashboard card and the daily e-mail show: the confirmation rate over 7 and 30 days, the orders cancelled before shipping, and the **estimated** money saved (cancelled-before-shipping orders times your cost). It is an estimate, not a measurement.

= Setup wizard =

After activation, a skippable wizard of three steps (no external call): your store WhatsApp number (a contact button on the page the buyer sees), the cost of a refused parcel, and the message language with a test message sent to your own WhatsApp.

= COD packing slip =

Print what the courier needs, one slip per order: who to call, where to go and **how much cash to collect**.

* **Print packing slip** button on the order screen, and a **Print packing slips** bulk action in the orders list. Works with the classic order storage and with HPOS.
* Each slip shows the store name, order number and date, customer name, phone (large, as typed, plus the international form when it can be worked out), delivery address (billing address if there is no shipping address), city, items with quantities, the customer's note, the shipping method and the WhatsApp confirmation status (pending, confirmed, delivery slot A or B, refused, change of address).
* A boxed **amount to collect in cash**: the order total with the store currency for a cash-on-delivery order, or "PAID — collect nothing" for any other payment method.
* The slip is a plain web page that your browser prints or saves as PDF, so Arabic is shaped and written right-to-left by the browser itself. No PDF library, no font download, no outside request. One slip per page, fits A5 and A4.
* The slip language is a setting (Arabic, French or English, Arabic by default) and does not depend on the language of your admin. The links on the order screen also print in another language for one slip.
* Only users who can edit shop orders can print, every print link carries a security token, and orders you cannot edit are skipped.

= Meta Signal (optional, off by default) =

Tell your own Meta Pixel which COD orders were real. Meta Signal sends server-side events to the Meta Conversions API with your own Pixel (dataset) ID and access token, so Meta optimises your ads for orders that were confirmed or delivered, not for every order that was placed.

* A "Lead" is sent when a COD order is placed, with the same event ID as the browser Lead so Meta counts it once.
* A "Purchase" with the real order value and currency is sent once per order, at the stage you choose: when the buyer confirms on WhatsApp (default) or when the order reaches the status you call "delivered" (default Completed).
* If the buyer refuses, or the order is cancelled, failed or refunded before the Purchase was sent, no Purchase is ever sent for it.
* Meta only accepts events up to 7 days old. Events wait in a queue (Action Scheduler), are retried with a growing pause after a network error, a 429 or a 5xx answer, and are given up with a visible reason when too old.
* Customer data is normalised (phone to international digits with the Arab / international logic of this plugin, e-mail, names, city, country) and hashed with SHA-256 before it leaves your site. Fields the buyer did not give are not sent. The browser cookies _fbp and _fbc, the buyer's IP address and browser are sent as Meta requires.
* Consent of each buyer: data of a buyer is sent only when that buyer accepted the "marketing" category in a consent plugin that supports the WP Consent API (or the filter `codcw_meta_consent` returns true for that order). A buyer who refused, or a site with no consent signal, sends nothing, and no setting can replace the consent of each buyer. An admin notice tells you when events are paused for lack of a consent signal.
* WooCommerce → Meta Signal shows the last 200 events with their status and a short "Why" phrase for each one (for example "Sent: buyer confirmed on WhatsApp", "Skipped: consent not given", "Skipped: older than 7 days"), a "Send test event" button (Meta test event code), a token check button, and a warning when another plugin that also sends Purchase to Meta is active (Meta for WooCommerce, PixelYourSite and others), with how to avoid a double Purchase. That plugin is never modified.

Nothing is sent until you enter both your Pixel ID and your access token, and switch the module on. The token is never shown back on the page and never written to a log.

= Languages =

The follow-up messages to the buyer and the packing slip exist in Arabic, French and English. Arabic messages and slips are right-to-left safe.

= Built to be safe =

* Every webhook call is checked with your Meta app secret (X-Hub-Signature-256). Calls with a wrong signature are refused.
* Meta sometimes delivers the same message more than once. Each message is handled exactly once.
* The same answer sent twice (1 then 1, A then A) is ignored: no second message, no second note.
* Replies to an order that is cancelled, on address change, completed or refunded are ignored.
* The access token and the app secret are never shown back on the settings page.
* Works with the classic checkout and the block checkout, and with High-Performance Order Storage (HPOS).
* Meta Signal is off until you enter your own Pixel ID and access token and switch it on.

Every feature is free. There is no paid version, no limit and no upsell.

= Auto mode uses your own WhatsApp Business account =

In Auto mode the plugin talks directly to the official WhatsApp Cloud API (Meta) with your own access token, phone number ID and app secret.
Meta may charge you for WhatsApp conversations according to its own pricing. Quick Confirm needs none of this: it uses the WhatsApp you already have.

= External services =

**Quick Confirm (default).** The server sends nothing to WhatsApp or to anyone else. The WhatsApp button opens a wa.me link in the browser of the person who clicked it (you, the admin), with the buyer's phone number and the message in the address, so that WhatsApp opens with the message ready. wa.me is a WhatsApp (Meta) address. Terms: https://www.whatsapp.com/legal/terms-of-service Privacy policy: https://www.whatsapp.com/legal/privacy-policy. The page the buyer lands on is served by your own site and loads nothing from outside (it shows your store's WhatsApp number as a link only if you entered one).

**Auto mode (only if you fill in the Cloud API settings).** This plugin connects to the WhatsApp Cloud API (graph.facebook.com), a service by Meta Platforms, Inc.
It sends the buyer's phone number, first name, order number and order total when a COD order is placed, and the short follow-up messages after the buyer replies. It receives the buyer's replies on the webhook URL shown on the settings page.
Terms: https://www.whatsapp.com/legal/business-terms
Privacy policy: https://www.whatsapp.com/legal/privacy-policy

Meta Signal (optional, off by default) also connects to the Meta Conversions API (graph.facebook.com), a service by Meta Platforms, Inc.
What is sent: events named Lead and Purchase with the event time, the page address of your checkout, the order total and currency (Purchase only), the buyer's phone number, e-mail, first name, last name, city and country, each normalised and hashed with SHA-256 (never in clear text), and the buyer's Meta browser cookies (_fbp, _fbc), IP address and browser (user agent). Fields the buyer did not give are not sent. The "Send test event" button sends one event with made-up data, and the token check button asks Meta whether your token is accepted; both run only when you click them.
When: only after you enter your own Pixel ID and access token, switch the module on, and only for a buyer who gave consent: a consent plugin on your site (WP Consent API, "marketing" category) or the filter `codcw_meta_consent` says that this buyer accepted. With no consent signal, nothing is sent. A Lead is sent after a COD order is placed. A Purchase is sent once, when the stage you chose is reached (the buyer confirms on WhatsApp, or the order reaches your "delivered" status). Nothing is sent when you do not enable it.
Meta Business Tools Terms: https://www.facebook.com/legal/technology_terms
Meta Privacy Policy: https://www.facebook.com/privacy/policy/
You are responsible for telling your visitors about this use and for collecting consent where the law requires it.

This plugin is not made, endorsed or supported by Meta Platforms, Inc. WhatsApp and Meta are trademarks of their owners.

== Installation ==

**Quick Confirm (no API, 2 minutes)**

1. Install and activate WooCommerce and this plugin. A three-step setup wizard opens (you can skip it).
2. Open WooCommerce → Confirm queue, or the WhatsApp button in the orders list, and press **Open WhatsApp** for each new cash-on-delivery order.

**Auto mode (WhatsApp Cloud API, optional)**

1. Install and activate WooCommerce and this plugin.
2. In Meta for Developers, create an app with the WhatsApp product and a phone number. Copy the phone number ID, a permanent access token (system user) and the app secret.
3. In WhatsApp Manager, create two "utility" templates in your language and wait for approval:
   * Confirmation, with variables {{1}} first name, {{2}} order number, {{3}} order total. Tell the buyer to reply 1, 2 or 3.
   * Reminder, with variables {{1}} first name, {{2}} order number.
4. Go to WooCommerce → Takeed. Fill in the token, phone number ID, app secret, a verify token of your choice, the two template names, the reminder delay and the language.
5. In the Meta app, open WhatsApp → Configuration → Webhook. Paste the webhook URL shown on the settings page and the same verify token. Subscribe to the "messages" field.
6. Place a test COD order with your own phone number.

== Frequently Asked Questions ==

= Do I need the WhatsApp Business API? =

No. Quick Confirm works with the WhatsApp you already use on your phone or on WhatsApp Web: no Meta app, no templates to approve, no API fees. The Cloud API is only needed for the optional Auto mode.

= Does WhatsApp's link preview confirm orders by mistake? =

No. Opening a link, a link preview, an anti-virus scan or a bot only shows a small page with the order number, the total and one button. Nothing changes until the buyer presses that button. A second press (or a double tap) changes nothing more.

= Is it free? =

Yes. Every feature is free: there is no paid version, no limit and no upsell. In Auto mode Meta bills you for WhatsApp conversations according to its own pricing; Quick Confirm has no such cost.

= Is the confirm link safe? =

Each link is signed with a key built from your own WordPress salt and the order key, expires after 72 hours (setting), contains no name, phone or e-mail, and works for one order only. A wrong, changed or expired link shows a friendly page and changes nothing. The page is not indexed and has no cache. Repeated tries from one address are slowed down.

= Is the money-saved figure exact? =

No, it is an estimate: orders cancelled by the buyer before shipping, times the average round-trip shipping cost of a refused parcel that you enter in the settings.

= What can the buyer reply to the confirmation message? =

1 to confirm, 2 to cancel, 3 to change the address. Western digits (1 2 3) and Arabic-Indic digits (١ ٢ ٣) both work, with or without extra spaces or a trailing dot. Until the buyer gives one of these three answers, they can still answer, also after the reminder and after the order was marked "No reply".

= How does the delivery slot work? =

After reply 1 the buyer is asked: A = morning, B = evening (أ / ب in Arabic). The chosen slot is saved on the order, written in an order note and counted in the daily summary. If the buyer sends something else (for example C), the slot question is asked once more. After that, wrong answers are only added to the order notes and forwarded to you; nothing more is sent to the buyer.

= Can the buyer change their mind? =

Yes, from "confirmed" to "cancelled": a buyer who replied 1 (with or without a slot) and then replies 2 gets the order cancelled, and you receive an e-mail "the buyer cancelled after confirming, do not ship it". This works until the order is completed, cancelled or refunded in WooCommerce; after that, replies are ignored. Reply 2 and reply 3 are final: after them the plugin stops answering, and any change is up to you.

= What happens when the buyer writes a message, sends a voice note or a photo? =

While the 1 / 2 / 3 question is open, the buyer gets one short help message ("please reply 1, 2 or 3"), only once per order. Every such message is added to the order notes at once ("Buyer wrote on WhatsApp: …"). Voice notes, images, stickers and videos appear as [voice], [image], [sticker], [video]; a reaction appears as its emoji. Image captions are not read.

= Will I get an e-mail for every buyer message? =

No. The first forwarded message of an order is e-mailed to the site admin address at once. Later messages of the same order are grouped and sent together, at most one e-mail per order per hour. The grouped e-mail is sent by the plugin's 15-minute cron job, so it can arrive up to about 1 hour 15 minutes after the previous one. Order notes are always immediate.

= How many reminders are sent? =

Exactly one per order, after the delay you set (6 hours by default, 1 to 72). The order is marked as reminded before the template is sent, so a repeated or failed cron run can never send a second one. If the reminder template name is empty, no reminder is sent and the order note says so.

= What is in the daily summary e-mail? =

Once a day, the site admin address gets the orders sent for confirmation in the last 24 hours: confirmed, cancelled, no reply (also orders still waiting for an answer), address change requested, and morning / evening slots, followed by the buyer messages of the last 24 hours. On a day with no orders and no messages, nothing is sent.

= Whose WhatsApp account sends the messages? =

Yours. You create the app in Meta for Developers, connect your own WhatsApp Business phone number, create and get your own templates approved, and paste your token, phone number ID and app secret into WooCommerce → Takeed. Meta bills you directly for conversations, according to its own pricing. Messages for another phone number of the same Meta app are ignored.

= What if Meta delivers the same message twice? =

It is handled once. Each WhatsApp message ID is claimed with one atomic database write before anything happens, so even two deliveries arriving at the same moment cannot both act. These markers are deleted after 7 days, and on uninstall. Separately, if the buyer sends the same answer twice (1 then 1), the second one is ignored.

= Which orders get a message, and why is my reminder or summary late? =

Only new orders paid with "Cash on delivery", from the classic or the block checkout, once per order. The billing phone is completed with the country calling code of the billing country; if it is still not valid, the order note says the message was not sent. Reminders, grouped e-mails and the summary use WP-Cron, which runs when your site gets visits. On a quiet site, set up a real cron job that calls wp-cron.php every 5 to 15 minutes.

= How do I set up Meta Signal? =

Open WooCommerce → Meta Signal. Enter your Pixel (dataset) ID and a Conversions API access token from Meta Events Manager, choose the stage, tick "Enable", save. Use "Send test event" with the test event code of Events Manager to see the event arrive, then "Check token".

= How does Meta count the Lead only once? =

The checkout page sets the variable window.codcwMetaEventId (and a first-party cookie). Fire your browser Pixel Lead with that value as the eventID, for example fbq('track', 'Lead', {}, {eventID: window.codcwMetaEventId}). The plugin does not load the Pixel for you. The server Lead uses the same ID, so Meta deduplicates the two.

= Why is there no Purchase when the order is placed? =

On cash on delivery an order placed is not a sale: many are fake or refused. The Purchase is sent only when the buyer confirms on WhatsApp or when the order is delivered (your choice), so Meta learns from real orders. Your browser Pixel must not fire its own Purchase on the thank-you page, or Meta will count it too.

= What if the order is cancelled afterwards? =

Before the Purchase was sent: nothing is ever sent. After it was sent: Meta has no documented "refund" event in the Conversions API, so the plugin does not invent one. It adds a note to the order and the sent Purchase stays in Meta.

= Can Meta Signal run next to Meta for WooCommerce or PixelYourSite? =

Yes, but only one plugin may send Purchase. Turn off the Purchase event in the other plugin (or its Conversions API Purchase), or set this plugin's stage so it is the only one. The Meta Signal page warns you when it finds one. This plugin never changes the other plugin.

= Why does Meta Signal say that events are paused? =

Meta must only receive the data of buyers who agreed, and each buyer decides for themselves. Install a cookie consent plugin that supports the WP Consent API (or connect yours with the filter `codcw_meta_consent`): the data of a buyer is then sent only when that buyer accepted the "marketing" category. With no consent signal, nothing is kept on new orders and nothing is sent. Consent is recorded when the order is placed: orders placed while events were paused are never sent later.

= Which orders are sent to Meta? =

Cash-on-delivery orders only. Other orders are ignored (the filter `codcw_meta_order_applies` changes this).

= What is stored on the order? =

The buyer's _fbp / _fbc cookies, IP address, browser and the shared event ID, as hidden order meta, only when consent is granted. They are removed when WooCommerce erases the customer's personal data, and by uninstalling the plugin.

= How do I print a packing slip? =

Open an order and click **Print packing slip** (next to the order details), or tick several orders in the orders list, choose **Print packing slips** in the bulk actions and click Apply. A new page opens with one slip per order: click **Print** (or press Ctrl+P) and choose your printer, or "Save as PDF" in the print window.

= In which language is the slip printed? =

In the language chosen under WooCommerce → Takeed → "Packing slip language" (Arabic by default). It does not change with your admin language. On the order screen, the Arabic, Français and English links next to the button print that one slip in another language. Numbers are always written with Western digits.

= What does the slip say for an order that is not cash on delivery? =

"PAID — collect nothing" in place of the amount box, so the courier does not ask for money. The WhatsApp status line reads "Not requested" for an order that never got a confirmation message.

= Who can print slips? =

Users who can edit shop orders (administrators and shop managers). The print link carries a nonce and is checked again on the server. Orders the user cannot edit are left out. Nothing is sent to any service: the page is built on your site and printed by your browser.

== Screenshots ==

1. Settings page (WooCommerce → Takeed): your WhatsApp Cloud API credentials (secrets are never shown back), template names, reminder delay and languages.
2. Order screen: the buyer's WhatsApp reply cancelled the order; the "Print packing slip" button and the order notes.
3. Order notes written by the plugin: confirmation sent, buyer confirmed, delivery slot chosen, a buyer message forwarded.
4. Orders list: the statuses set by the buyers' replies, and the "Print packing slips" bulk action.
5. The daily summary e-mail: counts of the last 24 hours and the buyer messages.
6. The Arabic COD packing slip, right-to-left, as printed: buyer, phone, address, items and the cash to collect.
7. Quick Confirm queue (WooCommerce → Confirm queue): the next order with its items, total and phone, the "Open WhatsApp" and "Skip / Next" buttons, and the counters.
8. The page the buyer sees after tapping the confirm link, in Arabic (right-to-left): store name, order number, total and one button.
9. The same page in French.
10. The three-step setup wizard: store WhatsApp number, cost of a refused parcel, message language and a test to yourself.
11. The savings card: confirmation rate over 7 and 30 days, orders cancelled before shipping and the estimated money saved.

== Changelog ==

= 1.3.1 =
* Changed: new display name "Takeed COD Buyer Confirmation for WooCommerce" (same plugin, same slug, same settings).
* Changed: Meta Signal sends the data of a buyer only when that buyer's own consent is reported by a consent plugin (WP Consent API, "marketing") or by the filter `codcw_meta_consent`. The site-wide box "My site already collects consent" is removed: with no consent signal, nothing is sent.

= 1.3.0 =
* Added: Quick Confirm follow-up. Orders messaged by hand that got no answer show under "No reply yet" in the Confirm queue after a delay you choose (24 hours by default). One "Send follow-up" button opens your WhatsApp with a short reminder in the same dialect (eight editable texts) and fresh confirm and cancel links; after the same delay, "Mark no reply" closes the wait with an order note. One follow-up per order; the server still sends nothing.
* Added: "no reply yet" counter on the Confirm queue.

= 1.2.0 =
* Added: Quick Confirm, now the default when the WhatsApp Cloud API is not set up. A WhatsApp button in the orders list (classic and HPOS) and a Confirm queue page open your own WhatsApp with a message ready (Arabic, Tunisian, Algerian, Moroccan, Egyptian, Gulf, French, English; every text editable). The message holds signed, expiring confirm and cancel links; a link click never changes an order, only the button on the page does, once. The order ends in the same state, with the same notes and hooks, as an answer over the Cloud API. The Cloud API flow stays as Auto mode.
* Added: optional "Confirm my order now" button on the thank-you page.
* Added: savings dashboard (confirmation rate over 7 and 30 days, orders cancelled before shipping, estimated money saved from the cost of a refused parcel) as a dashboard card and in the daily e-mail.
* Added: skippable three-step setup wizard after activation.
* Added: live preview blueprint for WordPress Playground.
* Changed: new display name (same plugin, same slug).
* Added: Meta Signal (optional, off by default), server-side Lead and Purchase events to the Meta Conversions API with your own Pixel ID and token: Purchase only for confirmed or delivered orders, queue with retries, 7-day limit, hashed customer data, consent filter, diagnostics page with the last 200 events, test event button and double-Purchase warning.
* Changed: Meta Signal "Check token" no longer reports a failure when Meta refuses to read the dataset with a Conversions API token (code 100); it says the check is not conclusive. "Send test event" now sends one Purchase with your Meta test event code (saved with the settings), so it never counts as a real purchase.
* Added: the action `codcw_order_confirmed` when a buyer confirms on WhatsApp.
* Meta Signal is safe by default on consent: with no consent signal on the site, events are paused until the owner ticks "My site already collects consent for Meta tracking"; a signal that says "denied" always wins. The diagnostics table gets a "Why" column.

= 1.1.0 =
* Added: Arabic / French / English COD packing slip, printable from the order screen and in bulk from the orders list (classic and HPOS), with the cash to collect, the phone, the address, each quantity in its own labelled box (so a size at the end of a product name is never read as the quantity) and the WhatsApp confirmation status.
* Added: "Packing slip language" setting.
* Fixed: Author URI.

= 1.0.0 =
* First release: confirmation template for COD orders, replies 1 / 2 / 3, delivery slot A / B, one reminder, daily summary email, Arabic / French / English.
