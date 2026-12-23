# CLAUDE.md

## What this repo is
Takeed WordPress plugins for Cash-on-Delivery WooCommerce stores, plus the code and tooling around them. All plugins
are published under the WordPress.org account `anishamdi`.

| Folder | What | Prefix |
|---|---|---|
| `wp-plugin/` | Takeed COD Order Confirmation (WhatsApp confirmation, Arabic COD slip) | `codcw_` / `CODCW_` |
| `wp-refusal-guard/` | Takeed Refusal Guard | `takrg_` |
| `wp-link-checker/` | Takeed Link Checker | `takelc_` |
| `wp-order-sheets/` | Takeed Order Sheet Sync (approved 13/12; deploy: `order-sheets-deploy`) | `takeos_` |
| `wp-payment-monitor/` | Takeed Payment Monitor (read-only inbox of orders whose payment and status disagree; approved 20/12; deploy: `payment-monitor-deploy`) | `takpm_` |
| `core/` | WordPress-free PHP library, bundled into `wp-plugin` only | |
| `sheets/` `relay/` | Google Apps Script sheet (Jest) and Cloudflare relay (`node --test`) | |
| `e2e/` | Real WordPress + WooCommerce harness (`wp/provision.js`), fake Graph API | |
| `meta/` `docs/` | Meta setup checklist, release and screenshot docs | |

## Tests (run from the repo root; CI mirrors these in `.github/workflows/`)
- `wp-plugin`: `cd wp-plugin && phpunit` (9.6); `phpcs --standard=phpcs.xml.dist` (WPCS)
- `core`: `cd core && phpunit`
- `wp-refusal-guard`: `cd wp-refusal-guard && phpunit`, `phpcs --standard=phpcs.xml.dist`, then
  `node wp-refusal-guard/e2e/run.js --json out.json`
- `wp-link-checker`: `cd wp-link-checker && phpunit --bootstrap tests/unit/bootstrap.php --testsuite unit`;
  WordPress suite: `TAKELC_WP_SITE=$(node wp-link-checker/e2e/prepare-site.js)` then
  `phpunit --bootstrap tests/wp/bootstrap.php --testsuite wp`; `node wp-link-checker/e2e/run.js`
- `wp-order-sheets`: `cd wp-order-sheets && phpunit`, `phpcs --standard=phpcs.xml.dist`,
  `node --test wp-order-sheets/tests-js/*.test.js`, `node wp-order-sheets/e2e/run.js`
- `wp-payment-monitor`: `cd wp-payment-monitor && phpunit`, `phpcs --standard=phpcs.xml.dist`,
  `node wp-payment-monitor/e2e/run.js` (screenshots: `node wp-payment-monitor/e2e/screenshots.js`)
- Shared e2e: `cd e2e && node selftest.js && node run.js --target sheets,core,wordpress`; real WordPress:
  `node run.js --target wordpress-real,wordpress-real-hpos --strict`; pick the WordPress with `E2E_WP_VERSION`
  (`latest` or e.g. `7.2`). Provisioning uses one site dir (`e2e/.wp/site`): run suites one after the other.
- `sheets`: `cd sheets && npm test`; `relay`: `cd relay && npm test`
- Release checks: `bash <plugin-dir>/check-release.sh`; links: `bash wp-plugin/check-links.sh`,
  `bash wp-refusal-guard/check-links.sh` (offline self-test: `bash tests/check-links-selftest.sh`)

## Build the release zips
Only with the plugin's `build.sh`, never by hand (it applies `.distignore`): `bash wp-plugin/build.sh`,
`wp-refusal-guard/build.sh`, `wp-link-checker/build.sh`, `wp-order-sheets/build.sh`, `wp-payment-monitor/build.sh`; zips land in `<dir>/dist/`.
`wp-plugin/build.sh` copies `/core` into `includes/core` and adds the `ABSPATH` guard to the bundled files: the
`wp-plugin` zip must always contain `/core`. Plugin Check runs on that zip (`package` jobs).

## Rules
- Never touch WordPress.org SVN and never run a deploy or sync workflow. Never create a release or tag. Never bump a
  `Version` / `Stable tag` unless the task says so (then `Version`, the version constant and `Stable tag` move together).
- Workflows that write to SVN: `wporg-deploy`, `wporg-assets`, `wporg-readme-sync`, `refusal-guard-deploy`,
  `refusal-guard-readme-sync`, `takeed-link-checker-deploy`, `order-sheets-deploy` and `payment-monitor-deploy` (dry_run default true). The three older `*-deploy` workflows have `dry_run` default
  false (`wporg-readme-sync` defaults to true): in tests and docs always say to pass `dry_run=true` first.
- Never commit secrets, tokens, real phone numbers or real names (fake data only). Plugins make no external requests
  beyond their documented purpose: Meta Graph API (`wp-plugin`), the user's own Apps Script URL (Order Sheet Sync),
  the links of the store's own content (Link Checker); Refusal Guard makes none.
- Plugin Check on each build zip must stay 0 errors / 0 warnings; PHPCS and CI must be green before a PR is done.
- Author URI is `https://profiles.wordpress.org/anishamdi/`; no `Plugin URI` (WordPress.org rejects it when equal).
- Keep text domains, option names and table names stable (they are the plugin slugs / prefixes above).
- Readme `Tested up to` is the same in all four plugins; the readme `== Screenshots ==` captions match
  `.wordpress-org/screenshot-N.png` 1:1 (`check-release.sh` enforces it).

## WordPress 7.2
7.2 final was released on 2026-12-08 at 15:00 UTC. `e2e.yml` (and the other e2e jobs) test `latest` plus
the pinned `7.2` (`matrix.wp`). When a 7.3 pre-release exists, change `7.2` to it. The Plugin Check action can only
test `latest` or `trunk`, never a release candidate.

## GitHub in this environment
No `gh pr` porcelain (GraphQL is refused): use `gh api` REST. CI status:
`gh api repos/<owner>/<repo>/commits/<sha>/check-runs`. Open one PR per task and do not merge it.
