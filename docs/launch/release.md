# Release to WordPress.org: one click

The plugin is approved on WordPress.org (slug `takeed-cod-order-confirmation`, SVN account `anishamdi`).
`.github/workflows/wporg-deploy.yml` (a manual button, or a published GitHub release) commits the plugin and the images to SVN.
Repository secrets `SVN_USERNAME` and `SVN_PASSWORD` are already set.

## Before the click (CI checks this on every pull request too)

- Plugin header `Version`, `CODCW_VERSION` and `readme.txt` `Stable tag` are the same number: `bash wp-plugin/check-release.sh`.
- `readme.txt` has a `= <version> =` changelog entry and "Tested up to" is the current WordPress major.minor.
- `main` is green (e2e, package-plugin, Plugin Check).

## The click (one button)

GitHub → **Actions** → **wporg-deploy** → **Run workflow** (branch `main`):

- **version:** leave empty (it uses the plugin header Version, e.g. `1.0.0`), or type it.
- **dry_run:** tick it first if you want a rehearsal: everything runs except the SVN commit and the GitHub release.
- Press the green **Run workflow** button.

When the deploy to WordPress.org succeeds, the workflow also creates the GitHub tag and release itself:

- **Tag:** `v<version>` on `main`.
- **Release title:** `<Plugin Name> <version>` = `Takeed COD Order Confirmation for WooCommerce 1.0.0`.
- **Release notes:** the file `.github/release-notes/<version>.md` (it must exist: `check-release.sh` enforces it).

Publishing a release by hand (tag `v<version>`, pre-release unticked) still works and runs the same checks and deploy.

For a new version: bump `Version`, `CODCW_VERSION`, `Stable tag`, add the `= x.y.z =` changelog entry and `.github/release-notes/x.y.z.md`, merge, then press the button.

## What happens

1. `check-release.sh <tag>`: tag = Version = Stable tag, text domain, readme captions have screenshots, image sizes.
2. `wp-plugin/build.sh`: the same package as the `package-plugin` workflow (`wp-plugin/.distignore` leaves out `.po/.mo` and dev files; `/core` is bundled).
3. WordPress Plugin Check on the package. If it fails, nothing is published.
4. `10up/action-wordpress-plugin-deploy` (2.3.0, pinned to its commit): `trunk`, `tags/1.0.0`, and `.wordpress-org/*` → SVN `assets/`.

The plugin page appears on wordpress.org within a few minutes (the zip and images can take up to an hour to refresh).

## If it fails

- Open the run under Actions → wporg-deploy. A failed check means nothing was sent to SVN; fix on `main` and run it again. Running a version that is already on WordPress.org is safe: the deploy stops with "already published".
- SVN 401/403: check the two secrets (WordPress.org password, not the e-mail login).
- Never release the same version twice: bump `Version`, `CODCW_VERSION`, `Stable tag` and the changelog together.

## Readme only (for example "Tested up to")

**Actions → wporg-readme-sync → Run workflow** (branch `main`): pick `takeed-cod-order-confirmation` or `takeed-link-checker`. `dry_run` is on by default and prints the SVN diff;
untick it to commit. It copies only that plugin's `readme.txt` to `trunk` and `tags/<Stable tag>` in one commit, and refuses to run if the Stable tag is not an existing tag, if the plugin file in that tag differs from `main`, or if anything but the two readmes would change.
Refusal Guard has its own `refusal-guard-readme-sync`. Order Sheet Sync is not in the list until WordPress.org approves it.

## Testing on a WordPress pre-release

The e2e jobs run on `latest` and on a pinned pre-release (`wp:` matrix, `E2E_WP_VERSION`): currently `7.2` (final since 2026-12-08). When a 7.3 pre-release exists, change it to that.
Locally: `E2E_WP_VERSION=7.2 node e2e/run.js --target wordpress-real,wordpress-real-hpos --strict`. The Plugin Check action can only test `latest` or `trunk` (WordPress master), not a release candidate.

## Images only (no new version)

`wporg-deploy` always does trunk + tag + assets and stops at "already published" for a live version. To publish only new or changed
images and screenshot captions, run **Actions → wporg-assets → Run workflow** (branch `main`). `dry_run` is on by default: it prints the exact SVN changes and commits nothing; untick it for the real publish.
It updates `assets/` and `readme.txt` (trunk and `tags/<Stable tag>`, only inside `== Screenshots ==`); it creates no tag and refuses to run if the Stable tag differs from SVN.
It uses `10up/action-wordpress-plugin-asset-update` 2.2.0, pinned to its commit, and the same lock as `wporg-deploy`.

## Images

`.wordpress-org/` = icons, banners, screenshots (sources in `wp-plugin/assets-src/`, `node wp-plugin/assets-src/render.mjs`;
screenshots from `node e2e/wp/screenshots.js`, see `docs/launch/screenshots.md`).
