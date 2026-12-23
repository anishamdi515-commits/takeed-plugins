# Meta / WhatsApp Cloud API: setup checklist

For a human. Do it once. Tick each box.
Official docs: https://developers.facebook.com/docs/whatsapp/cloud-api/get-started

Keep every token and password in a safe place. Never put them in GitHub, in a sheet, or in a chat.

## 1. Meta Business account

- [ ] Log in to Facebook with the account that owns the seller's Facebook page.
- [ ] Open https://business.facebook.com and create a Business portfolio (business name, your name, business e-mail).
- [ ] Add the Facebook page to the portfolio (Settings > Accounts > Pages).
- [ ] Optional but recommended: Business verification (Settings > Security Center). It raises the message limits.

## 2. Developer app

- [ ] Open https://developers.facebook.com and register as a developer (same Facebook account).
- [ ] My Apps > Create app.
- [ ] Use case: "Connect with customers through WhatsApp" (or type "Business").
- [ ] Link the app to the Business portfolio from step 1.

## 3. WhatsApp product

- [ ] In the app dashboard, add the **WhatsApp** product if it is not already there.
- [ ] Open WhatsApp > API Setup. Meta creates a WhatsApp Business Account (WABA) and a test number.
- [ ] Optional test: add your own phone as a test recipient and send the "hello_world" template from this page.

## 4. Phone number

- [ ] Choose a phone number for the shop. It must receive SMS or a voice call.
- [ ] The number must NOT be in use on the WhatsApp or WhatsApp Business phone app.
  (If it is, delete that WhatsApp account first in the phone app: Settings > Account > Delete account.)
- [ ] WhatsApp > API Setup > Add phone number. Enter the display name (the shop name) and the number.
- [ ] Confirm with the code sent by SMS or call.
- [ ] Wait for the display name to be approved.
- [ ] Copy the **Phone number ID** (digits, shown under the number). This is `WA_PHONE_NUMBER_ID`.
- [ ] Add a payment method in WhatsApp Manager (Settings > Payment methods). Utility messages are paid per message.

## 5. Permanent access token

The token on the API Setup page expires after 24 hours. Make a permanent one:

- [ ] business.facebook.com > Settings > Users > **System users** > Add. Name: `cod-confirm`. Role: Admin.
- [ ] Click the system user > **Assign assets**: add the app (full control) and the WhatsApp account (full control).
- [ ] Click **Generate new token**. App: your app. Expiration: **Never**.
- [ ] Permissions: `whatsapp_business_messaging` and `whatsapp_business_management`.
- [ ] Copy the token (starts with `EAA`). It is shown only once. This is `WA_TOKEN`.

## 6. Webhook

Do this after `sheets/SETUP_en.md` step 6 (you need the relay Worker URL).
Meta talks to the relay Worker, never directly to Apps Script.

- [ ] Choose a verify token (any text you invent). Put the same text in Script Property `WA_VERIFY_TOKEN` and in the Worker secret `WA_VERIFY_TOKEN`.
- [ ] Copy the App secret (App Settings > Basic > App secret > Show) into the Worker secret `META_APP_SECRET`.
- [ ] App dashboard > WhatsApp > Configuration > Webhook > Edit.
- [ ] Callback URL: the **Worker URL** (for example `https://cod-confirm-relay.<your-name>.workers.dev`). Not the Apps Script `/exec` URL.
- [ ] Verify token: the text above. Click **Verify and save**. It must succeed.
- [ ] Webhook fields: **Subscribe** to `messages`.
- [ ] Publish the app: switch it from Development to **Live** (App Settings > Basic needs a privacy policy URL; use the site's privacy page).

## 7. Template submission

- [ ] Open WhatsApp Manager (business.facebook.com > WhatsApp accounts > WhatsApp Manager) > Message templates > Create template.
- [ ] For each template in `meta/templates.md`:
  - [ ] Category: **Utility**.
  - [ ] Name: exactly as written (`cod_order_confirmation`, `cod_delivery_slot`, `cod_order_reminder`, `cod_order_thanks`, plus `_tn` for darija).
  - [ ] Language: as written in the table.
  - [ ] Body: copy the text exactly. No header, no footer, no buttons.
  - [ ] Give the sample values when asked.
  - [ ] Submit.
- [ ] Wait for status **Active / Approved** (minutes to 24 hours).
- [ ] If Meta changes the category to Marketing or rejects a template: do not use it. Read the reason, adjust the wording without adding promotional words, and submit again.

## 8. Final check

- [ ] You have: `WA_TOKEN`, `WA_PHONE_NUMBER_ID`, `WA_VERIFY_TOKEN`, and the App secret (kept only in the Worker).
- [ ] The 4 templates are approved in the language you will set in `TEMPLATE_LANG`.
- [ ] The webhook shows as verified with the Worker URL, and `messages` is subscribed.
- [ ] Send a test order to your own number (see `sheets/SETUP_en.md` step 8).

To test Meta Signal against a Meta test dataset, see `docs/meta-live-test.md`.
