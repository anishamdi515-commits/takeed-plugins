=== Takeed Order Sheet Sync for WooCommerce ===
Contributors: anishamdi
Tags: google sheets, spreadsheet, orders export, cash on delivery, sync
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Every order in your own Google Sheet: automatic retries, one row per order, no sign-in, no SDK. Uses a Google Apps Script you own.

== Description ==

**Takeed Order Sheet Sync** writes your WooCommerce orders into a Google Sheet that you own, and keeps each row up to date when the order changes. It was built for shops that run their deliveries, cash collection and confirmation calls from a spreadsheet, and that cannot afford a missing order.

**Why another sheet plugin**

Merchants keep reporting the same problems with order-to-sheet plugins: orders lost when Google does not answer, endless sign-in loops, a bundled Google library that crashes the site next to another plugin, stalls on big stores or after 1,000 rows, characters stripped from names and addresses, and a free version that is too limited to use. This plugin is designed around each of them:

* **No lost order.** Every order event goes into a queue in your database first. It is sent in the background and tried up to 8 times in total, with increasing delays (1 minute, 5 minutes, 30 minutes, 2 hours, then every 12 hours). An order counts as written only when your sheet confirms it. If all tries fail, the order stays in the **Log** with a **Resend** button, and **Resend all failed** sends them all again. Nothing is dropped.
* **No duplicates.** Column A is the order ID. When an order changes (status, edit, refund, trash), its existing row is updated in place. Several changes in a few seconds are merged into one update.
* **No sign-in, no Google library.** There is no OAuth screen and no Google SDK, Guzzle or Composer package inside the plugin. You paste a small script (shown in the plugin, with a Copy button) into your own sheet and deploy it as a web app. The plugin sends signed data to it with the WordPress HTTP API.
* **Big stores.** Rows are sent 50 at a time and written by the script in one operation, with no row limit. Past orders are sent in the background with a progress bar, and the job continues where it stopped.
* **Nothing stripped.** Arabic, French, emoji, quotes and new lines are kept as typed. The script formats the cells as plain text before it writes them, and a value that starts with `=` is stored as text, never as a formula (no formula injection). Phone numbers such as `+21620123456` and any other value are written unchanged.
* **The full plugin is free.** No locked columns, no row limit, no nag.

**Columns (choose them and their order)**

Order ID, date, status, customer name, phone (in international E.164 format for Tunisia, Morocco, Algeria, Egypt, Saudi Arabia, UAE, Kuwait, Qatar, Bahrain and Oman, for example `+21620123456`), address, city, items (name × quantity), order total, payment method, **cash to collect** (the order total for cash on delivery, 0 otherwise), shipping method, customer note and order URL.

**Also**

* Works with the classic checkout and the Cart and Checkout blocks, and with both order storages (HPOS and posts).
* **Send test row** button and a **health box**: last row written, rows waiting, failed rows, last error.
* Settings under **WooCommerce > Order Sheet Sync**, for users who can manage WooCommerce.
* Translation ready, right-to-left admin.
* Hooks for developers: `takeos_columns`, `takeos_row` and `takeos_routing` (see the FAQ).

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Go to **WooCommerce > Order Sheet Sync**. Click **Copy** under the script.
3. Open your Google Sheet, then **Extensions > Apps Script**. Replace the code with the copied script and save.
4. Click **Deploy > New deployment**, select **Web app**, set **Execute as: Me** and **Who has access: Anyone**, click **Deploy** and allow access.
5. Copy the **Web app URL** (it ends with `/exec`), paste it in the plugin and save.
6. Click **Send test row**. A row with ID `TEST` appears in your sheet.

New orders are now written automatically. To send the orders you already have, open the **Send past orders** tab.

== Frequently Asked Questions ==

= Why "Who has access: Anyone"? Can anyone write to my sheet? =

No. "Anyone" only means that your shop can reach the script without a Google sign-in (that is what removes the sign-in loops). Every request must carry a signature made with a secret that only your shop and your script know, and must be less than 5 minutes old; the script refuses everything else, and refuses the same request twice.

= What happens when Google does not answer? =

The order stays in the queue and is tried again after 1 minute, 5 minutes, 30 minutes, 2 hours and then every 12 hours, 8 tries in all. After that it is marked "Failed" in the Log, where you can resend it. Fixing the problem (for example a new deployment) and clicking **Resend all failed** sends everything that is missing.

= Will an order appear twice? =

No. The script looks up the order ID in column A and updates that row. This is also true when you send past orders again.

= I changed the columns. What about the old rows? =

New and changed orders use the new columns. To rewrite the older rows with the new layout, send the past orders again.

= Does it work with many orders? =

Yes. Rows are written in batches with no row limit, and past orders are queued 50 at a time in the background (with WooCommerce's Action Scheduler).

= Can a customer put a formula in a sheet cell? =

No. The script sets the cells to plain text before writing. Google keeps a value that starts with `+`, `-` or `@` (a phone number such as `+21620123456`) as text, but it would turn a value that starts with `=` into a formula, so the script puts one apostrophe in front of such a value; Google uses that apostrophe as the text marker and does not display it. A name such as `=HYPERLINK(...)` is therefore stored as that text, and every other value is written exactly as it was typed. If you format columns yourself (for example as numbers), keep the columns of this plugin as plain text.

= How do I check the connection? =

Click **Test connection** in the Setup tab. It sends a signed request that writes nothing, follows Google's redirect and tells you in plain words what is wrong (wrong address, script not deployed for "Anyone", wrong secret, date and time of the server). **Send test row** also writes a row with ID `TEST`.

= I created a new secret. What now? =

Copy the script again (its first line holds the new secret), paste it into Apps Script and deploy a new version (Deploy > Manage deployments > Edit > New version). Until then every send is refused and kept in the queue.

= Can I add a column or send some orders to another tab? =

Yes, with filters:

* `takeos_columns` adds a column (key => label).
* `takeos_row` sets the values of an order (key => value), including your new columns.
* `takeos_routing` returns the tab name of an order, for example one tab per status.

== Screenshots ==

1. Setup: the script with its Copy button, the three steps and the health box.
2. Columns: choose the columns and their order.
3. Log: every event with its state, the error and the Resend buttons.
4. Send past orders: a backfill running in the background, with its progress bar and a Stop button.

== External services ==

This plugin sends order data to **one service only: a Google Apps Script web app that you create in your own Google account** (an address on `script.google.com` that you paste in the settings). It does not use any service of the plugin author, and nothing is sent until you have saved that address.

* **What is sent:** for each order, the columns you chose in the plugin (by default: order ID, date, status, customer name, phone, address, city, items, order total, payment method, cash to collect, shipping method, customer note and the order's admin URL), the column titles, the tab name, your site address, the time of the request, a random number and a signature.
* **When:** a few seconds after an order is created, changes status, is edited, refunded or moved to the trash; when you click "Send test row"; and when you click "Send past orders". Failed sends are tried again later.
* **Where:** to the web app address you entered, which runs your script and writes into your own Google Sheet. The script, the sheet and the data stay in your Google account.

Google Apps Script is provided by Google: [Google Terms of Service](https://policies.google.com/terms), [Google Privacy Policy](https://policies.google.com/privacy), [Google Apps Script terms](https://developers.google.com/apps-script/terms).

== Privacy ==

The plugin stores in your WordPress database: its settings (the web app address, the secret, the chosen columns), and a queue table with, for each order event, the order ID, the event name, the number of tries, the last error and a hash of the last row sent. It does not store copies of customer data outside the WooCommerce orders, does not use cookies, and does not track visitors. Confirmed queue rows are removed after 30 days.

The order data you choose is sent to the Google Apps Script web app and the Google Sheet of your own Google account (see "External services"). You are the controller of that data: mention in your privacy policy that order details are copied to a Google Sheet for order processing. Removing a customer's data from WooCommerce does not remove the row from your sheet; delete it in the sheet.

Deleting the plugin removes its settings, its queue table and its scheduled actions. Your sheet is not touched.

== Changelog ==

= 1.0.0 =
* First release: queue with retries and resend, upsert by order ID, signed requests to your own Apps Script, 14 columns with order and selection, E.164 phone numbers for 10 Arab countries, past orders in the background, log and health box, HPOS and checkout blocks.

== Upgrade Notice ==

= 1.0.0 =
First release.
