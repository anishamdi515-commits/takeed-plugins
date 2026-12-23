#!/usr/bin/env bash
# Builds the release zip: wp-refusal-guard/dist/takeed-refusal-guard.zip (zip root folder = takeed-refusal-guard/).
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
slug=takeed-refusal-guard
dist="$here/dist"
rm -rf "$dist" && mkdir -p "$dist/$slug"
command -v rsync >/dev/null || { echo "rsync is required" >&2; exit 1; }
rsync -a --exclude-from="$here/.distignore" "$here/$slug/" "$dist/$slug/"
(cd "$dist" && zip -qrX "$slug.zip" "$slug")
echo "built $dist/$slug.zip"
