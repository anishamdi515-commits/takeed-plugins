# COD Confirm with Google Sheets: setup guide

This guide is for a seller with no technical background.
It takes about 30 minutes. You need a computer, not a phone.

## What it does

1. You (or your buyer) fill a Google Form: name, phone, product, price, address.
2. The buyer gets a WhatsApp message: reply **1** to confirm, **2** to cancel, **3** to change the address.
3. If they reply 1, they choose a delivery time: **A** (أ) for morning, **B** (ب) for evening.
4. If they don't reply after 6 hours, they get **one** reminder.
5. Every row in your sheet changes colour with the order status.
6. Every evening at 20:00 you get an e-mail summary.
7. If a buyer asks to change the address, you get an e-mail right away.

## Before you start

Finish the Meta part first: see `meta/setup_checklist.md`.
At the end of it you have:

- a **permanent access token** (a long text that starts with `EAA...`)
- a **Phone number ID** (only digits)
- the 4 templates **approved** by Meta (`cod_order_confirmation`, `cod_delivery_slot`, `cod_order_reminder`, `cod_order_thanks`)

Never share your token. Never paste it in the sheet or in a message.

## Step 1: Create the sheet

1. Open https://sheets.new (log in with your Google account).
2. Click "Untitled spreadsheet" (top left) and name it, for example "Orders".

## Step 2: Paste the code

1. In the sheet menu, click **Extensions > Apps Script**. A new tab opens.
2. You see a file `Code.gs` with a few lines. Select everything and delete it.
3. Open the file `sheets/dist/Code.gs` from this project. Copy **all** of its text.
4. Paste it into the empty `Code.gs`.
5. Click the disk icon (Save). Name the project "COD Confirm".

## Step 3: Settings

1. On the left, click the gear icon (**Project Settings**).
2. Time zone: choose **(GMT+01:00) Tunis**.
3. Scroll down to **Script Properties** and click **Add script property**. Add these, one by one:

| Property | What to put |
|---|---|
| `WA_TOKEN` | Your permanent access token from Meta |
| `WA_PHONE_NUMBER_ID` | Your Phone number ID from Meta (digits) |
| `WA_VERIFY_TOKEN` | A password you invent, for example `my-shop-2026-xyz`. Write it down: you need it in Steps 6 and 7. |
| `RELAY_SHARED_SECRET` | A second, long password you invent (at least 32 letters and digits, different from `WA_VERIFY_TOKEN`). Write it down: you need it in Step 6. Your sheet ignores every webhook that does not carry it. |
| `SELLER_EMAIL` | Your e-mail. You get the summary and address change alerts here. |
| `SHOP_NAME` | Your shop name as buyers know it, for example `Boutique Amal` |
| `TEMPLATE_LANG` | The language of your templates: `ar` (Arabic), `tn` (Tunisian darija), `fr` or `en`. If empty: `ar`. |

4. Click **Save script properties**.

## Step 4: Run the setup

1. On the left, click `< >` (**Editor**).
2. At the top, next to "Debug", choose the function **setup** in the list.
3. Click **Run**.
4. Google asks for permission. Click **Review permissions**, choose your account.
5. You may see "Google hasn't verified this app". This is normal: it is your own script.
   Click **Advanced**, then **Go to COD Confirm (unsafe)**, then **Allow**.
6. Wait for "Execution completed" at the bottom.
7. In the log you see: `Form link to share: https://...`. This is your order form. Copy it.

The setup has:
- created the Google Form and linked it to your sheet,
- added the status columns,
- started 3 automatic tasks: new order, reminders (every 15 minutes), daily summary (20:00).

You can run `setup` again later. It does not create a second form.

## Step 5: Publish the webhook (so WhatsApp replies reach your sheet)

1. Top right, click **Deploy > New deployment**.
2. Click the gear next to "Select type" and choose **Web app**.
3. Execute as: **Me**.
4. Who has access: **Anyone**.
5. Click **Deploy**. Allow again if asked.
6. Copy the **Web app URL** (it ends with `/exec`).

## Step 6: Set up the relay (Cloudflare Worker, free)

Meta does not send its webhook straight to Apps Script. A small free Cloudflare Worker
receives it, checks that it really comes from Meta, answers Meta at once, then passes it to your sheet
with your `RELAY_SHARED_SECRET`. If your sheet does not answer, the Worker tries again up to 3 times.
Your sheet accepts only messages that carry this secret, so nobody can send fake replies straight to your Apps Script URL.

1. In your Meta app, open **App settings > Basic**. Next to **App secret**, click **Show** and copy it.
   Never share it.
2. Open https://dash.cloudflare.com and log in to your Cloudflare account (the free plan is enough).
3. Go to **Workers & Pages > Create > Create Worker**. Name it `cod-confirm-relay`. Click **Deploy**.
4. Click **Edit code**. Delete everything, paste **all** of the file `relay/src/index.js` from this project, then click **Deploy**.
5. Go back to the Worker, open **Settings > Variables and Secrets**, and add 4 values of type **Secret**:

| Name | What to put |
|---|---|
| `WA_VERIFY_TOKEN` | The same text as `WA_VERIFY_TOKEN` in Step 3 |
| `META_APP_SECRET` | The App secret from point 1 |
| `APPS_SCRIPT_URL` | The Web app URL from Step 5 (ends with `/exec`) |
| `RELAY_SHARED_SECRET` | Exactly the same text as `RELAY_SHARED_SECRET` in Step 3 |

6. Click **Deploy** (or **Save**). Copy the Worker URL, for example `https://cod-confirm-relay.<your-name>.workers.dev`.

## Step 7: Connect Meta to the relay

1. Open https://developers.facebook.com/apps and open your app.
2. Go to **WhatsApp > Configuration**.
3. In **Webhook**, click **Edit**.
4. Callback URL: paste the **Worker URL** from Step 6 (not the Apps Script URL).
5. Verify token: the same text as `WA_VERIFY_TOKEN`.
6. Click **Verify and save**.
7. In **Webhook fields**, find **messages** and click **Subscribe**.

## Step 8: Test with your own phone

1. Open the form link from Step 4.
2. Fill it with your own WhatsApp number (for example `22 123 456`).
3. Send. In less than a minute you get the WhatsApp message. The row turns yellow.
4. Reply `1`. You get the delivery time question. The row turns blue.
5. Reply `A`. You get the thank-you message. The row turns green.

## Daily use

Share the form link with your buyers, or fill it yourself when you get an order on Facebook.

Phone numbers can be written like `22123456`, `22 123 456`, `022 123 456` or `+216 22 123 456`.

Colours and statuses (column "Status"):

| Colour | Status | Meaning |
|---|---|---|
| Light yellow | `sent` | Message sent, waiting for the buyer |
| Yellow | `reminded` | Reminder sent, still waiting |
| Blue | `awaiting_slot` | Buyer confirmed, waiting for morning/evening |
| Green | `confirmed` | Confirmed. Column "Slot" says morning or evening |
| Pink | `cancelled` | Buyer cancelled |
| Orange | `address_change` | Buyer wants another address. Call them. |
| Red | `failed` / `invalid_phone` | Not sent. Read the "Note" column. |

Do not change the order of the first 6 columns. Do not edit the status column by hand.

What the script does with other replies:

- **The same answer twice** (for example `1` then `1`): the second one is ignored.
- **`2` after `1`, or after the slot was chosen** (change of mind): the row becomes `cancelled` and you get an e-mail. Do not ship it.
- **Free text, emoji, voice note, image, sticker**: the buyer gets one short "reply 1, 2 or 3" message (only once per order). The message (or `[voice]`, `[image]`, `[sticker]`) is added to the "Note" column at once, and e-mailed to you.
- **A wrong slot answer** (for example `C`): the slot question is sent once more. After that, wrong answers are added to the "Note" column and e-mailed to you.
- **A number with no waiting order**: ignored.

E-mails about buyer messages are grouped: at most one e-mail per order per hour. Messages that arrive in between are sent together in the next e-mail. The daily summary also lists every buyer message of the last 24 hours. All messages are kept in the "Messages" sheet, which the script creates by itself.

**Shipped** (column 16): tick this box when you hand the parcel to the delivery company. The row is then closed: replies from the buyer no longer change it and get no answer. They are only listed in your daily summary, marked "shipped". New orders get the checkbox automatically. For older rows, run `setup` once again.

The script uses column 15 ("Flags") to remember what it already sent once. Do not edit it.

## Update the code later

If your sheet was set up before the relay existed, first do Step 6 and Step 7, and add `RELAY_SHARED_SECRET` (Step 3): the new code ignores every webhook that does not come through the relay.

1. Paste the new `Code.gs` like in Step 2 and save.
2. Click **Deploy > Manage deployments**, click the pencil, choose **Version: New version**, click **Deploy**.
   The URL stays the same, so you don't need to change anything at Meta or in the Worker.
   If you ever make a **new deployment** instead, its URL changes: put the new URL in the Worker secret `APPS_SCRIPT_URL`.

## Problems

- **Nothing is sent, row is red, note says HTTP 401**: the token is wrong or expired. Make a new permanent token.
- **Note says HTTP 400 and "template"**: the template is not approved yet, or `TEMPLATE_LANG` does not match the approved language.
- **Note says "Invalid phone"**: the number is not a Tunisian number of 8 digits.
- **Replies do not change the row**: check Step 7 (the Callback URL is the Worker URL, field "messages" subscribed). Check the 4 Worker secrets in Step 6, especially `META_APP_SECRET`, `APPS_SCRIPT_URL` and `RELAY_SHARED_SECRET` (it must be exactly the same in the Worker and in the Script Properties). Check that you deployed a **new version** after changing the code.
- **The Worker log (Cloudflare > your Worker > Logs) says "rejected RELAY_SHARED_SECRET"**: the Worker secret and the Script Property `RELAY_SHARED_SECRET` are not the same. Copy the same text into both.
- **"Verify and save" fails at Meta**: the verify token in the Worker secret `WA_VERIFY_TOKEN` is not the same as the one you typed at Meta.
- **No e-mail**: check `SELLER_EMAIL` and your spam folder.
