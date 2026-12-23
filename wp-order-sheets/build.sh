#!/usr/bin/env bash
# Builds the release zip: wp-order-sheets/dist/takeed-order-sheet-sync.zip (zip root folder = takeed-order-sheet-sync/).
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
slug=takeed-order-sheet-sync
dist="$here/dist"
rm -rf "$dist" && mkdir -p "$dist/$slug"
command -v rsync >/dev/null || { echo "rsync is required" >&2; exit 1; }
rsync -a --exclude-from="$here/.distignore" "$here/$slug/" "$dist/$slug/"
(cd "$dist" && zip -qrX "$slug.zip" "$slug")
# The zip is the plugin folder only: no tests, no e2e, no WordPress.org assets, no dev tools.
if unzip -Z1 "$dist/$slug.zip" | grep -E '(^|/)(\.wordpress-org|tests|tests-js|e2e|assets-src|dist|vendor|node_modules)(/|$)|\.(po|mo|zip|log)$|phpunit|phpcs'; then
	echo "the zip contains files that must not ship (listed above)" >&2
	exit 1
fi
echo "built $dist/$slug.zip"
