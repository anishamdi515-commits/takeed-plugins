#!/usr/bin/env bash
# Builds the release zip: wp-link-checker/dist/takeed-link-checker.zip (zip root folder = takeed-link-checker/).
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
slug=takeed-link-checker
dist="$here/dist"
rm -rf "$dist" && mkdir -p "$dist/$slug"
command -v rsync >/dev/null || { echo "rsync is required" >&2; exit 1; }
rsync -a --exclude-from="$here/.distignore" "$here/$slug/" "$dist/$slug/"
(cd "$dist" && zip -qrX "$slug.zip" "$slug")
# The zip is the plugin folder only: no assets for the directory, no tests, no e2e, no sources of the images.
if unzip -Z1 "$dist/$slug.zip" | grep -E '(^|/)(\.wordpress-org|tests|e2e|assets-src|dist)(/|$)|\.(po|mo)$'; then
	echo "the zip contains files that must not ship (listed above)" >&2
	exit 1
fi
echo "built $dist/$slug.zip"
