#!/usr/bin/env bash
# Builds the release zip: copies /core into the plugin (includes/core) so the plugin has no outside dependency.
# usage: wp-plugin/build.sh   → wp-plugin/dist/takeed-cod-order-confirmation.zip
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
root="$(dirname "$here")"
dist="$here/dist"
rm -rf "$dist" && mkdir -p "$dist/takeed-cod-order-confirmation"
# wp-plugin/.distignore decides what does not ship (e.g. no .po / .mo: WordPress.org serves translations as language packs).
command -v rsync >/dev/null || { echo "rsync is required" >&2; exit 1; }
rsync -a --exclude-from="$here/.distignore" "$here/takeed-cod-order-confirmation/" "$dist/takeed-cod-order-confirmation/"
mkdir -p "$dist/takeed-cod-order-confirmation/includes/core"
cp -r "$root/core/src" "$root/core/autoload.php" "$dist/takeed-cod-order-confirmation/includes/core/"
# WordPress.org requires a direct-access guard in every PHP file. /core stays WordPress-free (its own tests run
# without ABSPATH), so the guard is added to the bundled copy only: after the namespace line, else after the file docblock.
for f in $(find "$dist/takeed-cod-order-confirmation/includes/core" -name '*.php'); do
	if grep -q '^namespace ' "$f"; then
		sed -i '0,/^namespace .*;$/s//&\n\ndefined( '"'"'ABSPATH'"'"' ) || exit;/' "$f"
	else
		sed -i '0,/^ \*\/$/s//&\n\ndefined( '"'"'ABSPATH'"'"' ) || exit;/' "$f"
	fi
	grep -q "^defined( 'ABSPATH' ) || exit;$" "$f" || { echo "no ABSPATH guard added to $f" >&2; exit 1; }
done
(cd "$dist" && zip -qr takeed-cod-order-confirmation.zip takeed-cod-order-confirmation)
echo "built $dist/takeed-cod-order-confirmation.zip"
