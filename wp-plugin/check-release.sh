#!/usr/bin/env bash
# Release consistency checks for the WordPress.org package. Fails (exit 1) with a list of problems.
#   wp-plugin/check-release.sh            # on every PR: version, readme, text domain, assets
#   wp-plugin/check-release.sh v1.0.0     # at release time: the Git tag must also equal the plugin version
set -uo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
slug=takeed-cod-order-confirmation
dir="$root/wp-plugin/$slug"
main="$dir/$slug.php"
readme="$dir/readme.txt"
assets="$root/.wordpress-org"
tag="${1:-}"
errs=0
fail() { echo "FAIL: $*" >&2; errs=$((errs + 1)); }

version="$(sed -n 's/^ \* Version: *//p' "$main" | head -1 | tr -d '\r')"
const="$(sed -n "s/^define( 'CODCW_VERSION', '\\(.*\\)' );/\\1/p" "$main" | head -1)"
stable="$(sed -n 's/^Stable tag: *//p' "$readme" | head -1 | tr -d '\r')"
tested="$(sed -n 's/^Tested up to: *//p' "$readme" | head -1 | tr -d '\r')"
domain="$(sed -n 's/^ \* Text Domain: *//p' "$main" | head -1 | tr -d '\r')"
echo "plugin Version=$version  CODCW_VERSION=$const  Stable tag=$stable  Tested up to=$tested  Text Domain=$domain  tag=${tag:-<none>}"

[[ "$version" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]] || fail "plugin header Version '$version' is not x.y or x.y.z"
[ "$const" = "$version" ] || fail "CODCW_VERSION ($const) != header Version ($version)"
[ "$stable" = "$version" ] || fail "readme Stable tag ($stable) != header Version ($version)"
[[ "$tested" =~ ^[0-9]+\.[0-9]+$ ]] || fail "readme 'Tested up to' ('$tested') must be a WordPress major.minor like 7.1"
if [ -n "$tag" ] && [ "${tag#v}" != "$version" ]; then fail "release tag '$tag' != plugin Version '$version' (tag it v$version)"; fi
grep -q "^= $version =" "$readme" || fail "readme Changelog has no '= $version =' entry"
[ -s "$root/.github/release-notes/$version.md" ] || fail "missing .github/release-notes/$version.md (the GitHub release notes)"

# Text domain: header, folder name, and every i18n call.
[ "$domain" = "$slug" ] || fail "Text Domain '$domain' != slug '$slug'"
bad="$(grep -rnoE "(__|_e|_x|_n|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\(.*'[a-z0-9-]+' ?\)" "$dir" --include=*.php | grep -v "'$slug'" | head -3)"
[ -z "$bad" ] || fail "i18n call with another text domain: $bad"
[ -f "$dir/languages/$slug.pot" ] || fail "languages/$slug.pot is missing"
grep -q "^\"X-Domain: $slug" "$dir/languages/$slug.pot" 2>/dev/null || fail ".pot header has no X-Domain: $slug"

# Assets: sizes, and one screenshot file per readme caption.
size() { file -b "$1" | grep -oE '[0-9]+ x [0-9]+' | head -1; }
[ -d "$assets" ] || fail ".wordpress-org/ is missing"
check_size() { [ -f "$assets/$1" ] && [ "$(size "$assets/$1")" = "$2" ] || fail ".wordpress-org/$1 must exist and be $2"; }
check_size icon-128x128.png "128 x 128"
check_size icon-256x256.png "256 x 256"
check_size banner-772x250.png "772 x 250"
check_size banner-1544x500.png "1544 x 500"
caps="$(sed -n '/^== Screenshots ==/,/^== /p' "$readme" | grep -cE '^[0-9]+\. ')"
[ "$caps" -gt 0 ] || fail "readme has no screenshot captions"
for n in $(seq 1 "$caps"); do [ -f "$assets/screenshot-$n.png" ] || fail "caption $n has no .wordpress-org/screenshot-$n.png"; done
extra="$(ls "$assets" | grep -E '^screenshot-[0-9]+\.png$' | wc -l)"
[ "$extra" -eq "$caps" ] || fail "$extra screenshot files but $caps readme captions"

# Live preview blueprint (WordPress Playground): valid JSON that installs this plugin from wordpress.org and lands on the Confirm queue.
bp="$assets/blueprints/blueprint.json"
if [ -f "$bp" ]; then
	python3 - "$bp" "$slug" <<'PY' || fail "blueprints/blueprint.json is not a valid blueprint for $slug (JSON, installPlugin $slug, landing page on codcw-queue, runPHP step)"
import json, sys
bp = json.load(open(sys.argv[1]))
slug = sys.argv[2]
steps = bp.get("steps", [])
ok = (
    "codcw-queue" in bp.get("landingPage", "")
    and any(s.get("step") == "installPlugin" and s.get("pluginData", {}).get("slug") == slug for s in steps)
    and any(s.get("step") == "installPlugin" and s.get("pluginData", {}).get("slug") == "woocommerce" for s in steps)
    and any(s.get("step") == "runPHP" for s in steps)
)
sys.exit(0 if ok else 1)
PY
else
	fail ".wordpress-org/blueprints/blueprint.json is missing"
fi

# Nothing that must not ship.
for f in .distignore .gitignore .DS_Store; do [ ! -e "$dir/$f" ] || fail "$f inside the plugin folder would be shipped"; done

if [ "$errs" -gt 0 ]; then echo "$errs problem(s)" >&2; exit 1; fi
echo "release checks OK"
