# cod-confirm e2e harness

This harness combines a fake Meta Graph API (WhatsApp Cloud API), a simulated buyer who replies with **text**, and scripted scenarios. It runs them against the real code on `main`:

| Target | What runs | How |
|---|---|---|
| `sheets` | `sheets/lib` + `sheets/gas`, bundled by the real `sheets/build.js` (`dist/Code.gs`) | Node VM with Apps Script stand-ins: SpreadsheetApp, UrlFetchApp, CacheService, LockService, MailApp, … |
| `core` | `/core` classes (Webhook, StateMachine, ReplyParser, Phone, GraphRequest, Messages) | `php -S` host in `php/core-host` (storage and routing glue only) |
| `wordpress` | the real `wp-plugin/takeed-cod-order-confirmation` + `/core` | `php -S` on a mini WordPress/WooCommerce runtime (`php/wp-host`) |
| `wordpress-real` (opt-in) | the same plugin on real WordPress + WooCommerce, classic (posts) order storage | `wp/provision.js` downloads WordPress, the SQLite drop-in and WooCommerce |
| `wordpress-real-hpos` (opt-in) | the same, on HPOS (custom order tables, sync off) | same; the adapter checks the live storage mode before any scenario |

Requirements: Node ≥ 20 (no npm dependencies). The PHP targets also need PHP ≥ 7.4 with `curl`. `wordpress-real` additionally needs `pdo_sqlite`, the `curl` and `unzip` commands, and network access to wordpress.org.

```bash
cd e2e
```

```bash
node run.js                       # sheets, core, wordpress
```

```bash
node selftest.js                  # mutation test: breaks copies of the real code, scenarios must catch it
```

```bash
node run.js --target wordpress-real
```

```bash
node run.js --target wordpress-real,wordpress-real-hpos --strict
```

```bash
npm i --no-save --no-package-lock playwright@1.63.0 && npx playwright install chromium
```

```bash
node wp/screenshots.js            # WordPress.org screenshots 1-6 -> screenshots-out/.wordpress-org/
```

Options: `--target a,b`, `--only <scenario substring>`, `--verbose`, `--json out.json`, `--strict` (a skipped target counts as failed).

`wp/screenshots.js` captures the screenshots of `docs/launch/screenshots.md` from the real admin (HPOS on), using test data only. The buyer's chat on a real phone can't be captured by a script, so it has no screenshot (take it by hand if you want one, then add its caption to `readme.txt`).

These environment variables point a target at another copy of the code: `E2E_SHEETS_DIR`, `E2E_CORE_DIR`, `E2E_WP_PLUGIN_DIR`. `E2E_PHP_WORKERS` sets the number of `php -S` workers (default 4, so concurrent webhooks really are concurrent).

## Scenarios

The buyer types `1` (confirm), `2` (cancel) or `3` (address change), then `A`/`B` (or `أ`/`ب`) for the slot. Arabic-Indic digits are also used (`١`).

| Scenario | Checks |
|---|---|
| confirm + slot | `١`, then `ب` → slot chosen = evening. |
| same answer twice | `1` then `1`/`١`, `A` then `A`/`أ`, `1` after the slot: ignored (no message, no note, no e-mail). |
| change of mind | `1` then `2`, and slot chosen then `2`: cancelled, the seller is notified once with the buyer phone. |
| free text and media | Free text → one help message ("1, 2 or 3") and forwarded to the seller. Emoji, voice, image, sticker → forwarded as text / `[voice]` / `[image]` / `[sticker]`, no second help. The menu still works afterwards. |
| invalid slot answer | `C` → slot question again. `D` → forwarded, nothing sent. `ب` still works. |
| forward e-mails batched | sheets, wordpress: the first forwarded message is e-mailed at once; the next ones wait; one hour later one e-mail carries them all; the daily summary lists all of them. |
| shipped row is closed | sheets: after ticking "Shipped", `2`, text and voice change nothing, send nothing, are not e-mailed one by one, and appear in the daily summary. |
| no open order | `1`, `2`, `3`, `A`, text and voice from an unknown number: nothing sent, nothing forwarded, other orders untouched. |
| cancel | `2` → cancelled. A later `1` changes nothing, sends nothing and isn't forwarded. |
| address change | `3` → address_change. The buyer gets a text acknowledgement and the seller gets exactly one e-mail with the phone. Final. |
| no reply + reminder | No reminder before 6 h. Exactly one reminder (a template) after 6 h, never a second. core/wp move to `no_reply` one more delay later. A late `1` (as a swipe-reply to the reminder) and `أ` still work. |
| duplicate webhook | The same free-text message and the same `1` delivered 3× each: handled once (one help, one forward, one slot question). Status callbacks change nothing. A duplicated slot reply is handled once. |
| concurrent duplicate webhook | 4 overlapping copies of the first delivery: handled once. |
| bad signature | A wrong secret, a missing header or a body tampered after signing gets 401/403 and has no effect. The same payload correctly signed is accepted. |
| GET verification | A wrong token gets 403 (or no echo where the platform can't set a status). The right token returns the **raw** `hub.challenge` with `Content-Type: text/plain`. |

Checked after every scenario:
- No free-form message outside the 24 h window (the first message and the reminder must be templates).
- No Graph API rejection (token, phone number id, payload limits).

Status values come from the code itself:
- core/wp: `CodConfirm\Core\OrderState`, read by reflection;
- sheets: `STATUS` in `sheets/lib/state.js`.

Known platform gaps are reported as "known gap", not as failures. They're listed in each adapter's `knownGaps`.

## Fake Graph API standalone

```bash
PORT=4010 WEBHOOK_URL=http://localhost:8080/?rest_route=/cod-confirm/v1/webhook WA_APP_SECRET=... WA_ACCESS_TOKEN=... WA_PHONE_NUMBER_ID=... node fake-graph/server.js
```

Control endpoints:

| Endpoint | Purpose |
|---|---|
| `GET /__e2e/messages[?to=]` | Recorded messages, violations and rejected calls. |
| `POST /__e2e/reset` | Clear recorded state. |
| `POST /__e2e/fail-next {status,code,message}` | Inject a Graph error into the next send. |
| `POST /__e2e/webhook-target {url}` | Set where webhooks are posted. |
| `POST /__e2e/webhook {payload, signature: valid\|invalid\|missing\|tampered}` | Post a webhook to the target. |
