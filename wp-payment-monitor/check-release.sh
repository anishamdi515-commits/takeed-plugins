#!/usr/bin/env bash
# Release consistency checks for the WordPress.org package. Fails (exit 1) with a list of problems.
set -uo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
slug=takeed-payment-monitor
dir="$here/$slug"
main="$dir/$slug.php"
readme="$dir/readme.txt"
errs=0
fail() { echo "FAIL: $*" >&2; errs=$((errs + 1)); }

version="$(sed -n 's/^ \* Version: *//p' "$main" | head -1 | tr -d '\r')"
const="$(sed -n "s/^define( 'TAKPM_VERSION', '\\(.*\\)' );/\\1/p" "$main" | head -1)"
stable="$(sed -n 's/^Stable tag: *//p' "$readme" | head -1 | tr -d '\r')"
tested="$(sed -n 's/^Tested up to: *//p' "$readme" | head -1 | tr -d '\r')"
domain="$(sed -n 's/^ \* Text Domain: *//p' "$main" | head -1 | tr -d '\r')"
short="$(sed -n '/^License URI:/{n;n;p;}' "$readme" | head -1 | tr -d '\r')"
echo "Version=$version  TAKPM_VERSION=$const  Stable tag=$stable  Tested up to=$tested  Text Domain=$domain  short description=${#short} chars"

[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "plugin header Version '$version' is not x.y.z"
puri="$(sed -n 's/^ \* Plugin URI: *//p' "$main" | head -1 | tr -d '\r')"
auri="$(sed -n 's/^ \* Author URI: *//p' "$main" | head -1 | tr -d '\r')"
[ -z "$puri" ] || [ "$puri" != "$auri" ] || fail "Plugin URI equals Author URI ($puri): WordPress.org rejects this; remove the Plugin URI header"
[ "$const" = "$version" ] || fail "TAKPM_VERSION ($const) != header Version ($version)"
[ "$stable" = "$version" ] || fail "readme Stable tag ($stable) != header Version ($version)"
[[ "$tested" =~ ^[0-9]+\.[0-9]+$ ]] || fail "readme 'Tested up to' must be major.minor like 7.1"
[ "${#short}" -gt 0 ] && [ "${#short}" -le 150 ] || fail "readme short description must be 1-150 chars (is ${#short})"
grep -q "^= $version =" "$readme" || fail "readme Changelog has no '= $version =' entry"
for sec in Description Installation "Frequently Asked Questions" Screenshots Changelog Privacy; do grep -q "^== $sec ==" "$readme" || fail "readme has no '== $sec ==' section"; done
[ "$domain" = "$slug" ] || fail "Text Domain '$domain' != slug '$slug'"
grep -q "^=== Takeed Payment Monitor for WooCommerce ===" "$readme" || fail "readme title must be 'Takeed Payment Monitor for WooCommerce'"
grep -q "^Contributors: anishamdi$" "$readme" || fail "readme Contributors must be anishamdi"
grep -q "^== External services ==" "$readme" || fail "readme has no '== External services ==' section"
sed -n '/^== External services ==/,/^== /p' "$readme" | sed -n '2,$p' | grep -qE "^None\." || fail "readme External services must say: None."
grep -qE "(wp_remote_|wp_safe_remote_|curl_init|fsockopen)" -r "$dir" --include=*.php && fail "this plugin must not make external requests"
grep -rqiE "license_key|activate_license|freemius|edd_sl" "$dir" --include=*.php && fail "no license code may be bundled in the free plugin"
grep -q "^== Privacy ==" "$readme" || fail "readme has no Privacy section"
grep -q "^ \* Requires Plugins: *woocommerce" "$main" || fail "plugin header must say Requires Plugins: woocommerce"
grep -q "^ \* Requires at least: *6.5" "$main" || fail "plugin header must say Requires at least: 6.5"
grep -q "^ \* WC requires at least: *8.0" "$main" || fail "plugin header must say WC requires at least: 8.0"
grep -q "^ \* Author: *Takeed$" "$main" || fail "plugin Author must be Takeed"
bad="$(grep -rnoE "(__|_e|_x|_n|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\(.*'[a-z0-9-]+' ?\)" "$dir" --include=*.php | grep -v "'$slug'" | head -3)"
[ -z "$bad" ] || fail "i18n call with another text domain: $bad"
[ -f "$dir/languages/$slug.pot" ] || fail "languages/$slug.pot is missing"
[ "$(ls "$dir/languages" | grep -vc '\.pot$')" -eq 0 ] || fail "languages/ must only contain the .pot"
grep -q "^\"X-Domain: $slug" "$dir/languages/$slug.pot" 2>/dev/null || fail ".pot header has no X-Domain: $slug"
find "$dir" \( -name '*.po' -o -name '*.mo' \) | grep -q . && fail "no .po/.mo may be bundled"
size() { file -b "$1" | grep -oE '[0-9]+ x [0-9]+' | head -1; }
for a in "icon-128x128.png:128 x 128" "icon-256x256.png:256 x 256" "banner-772x250.png:772 x 250" "banner-1544x500.png:1544 x 500"; do
	f="${a%%:*}"; want="${a#*:}"
	[ -f "$here/.wordpress-org/$f" ] && [ "$(size "$here/.wordpress-org/$f")" = "$want" ] || fail ".wordpress-org/$f must exist and be $want"
done
caps="$(sed -n '/^== Screenshots ==/,/^== /p' "$readme" | grep -cE '^[0-9]+\. ')"
[ "$caps" -gt 0 ] || fail "readme has no screenshot captions"
for n in $(seq 1 "$caps"); do [ -f "$here/.wordpress-org/screenshot-$n.png" ] || fail "caption $n has no .wordpress-org/screenshot-$n.png"; done
for n in $(seq 1 "$caps"); do [ "$(file -b "$here/.wordpress-org/screenshot-$n.png" | grep -oE '[0-9]+ x [0-9]+' | head -1 | cut -d' ' -f1)" = "1280" ] || fail "screenshot-$n.png must be 1280 px wide"; done
for f in .distignore .gitignore .DS_Store; do [ ! -e "$dir/$f" ] || fail "$f inside the plugin folder would be shipped"; done

if [ "$errs" -gt 0 ]; then echo "$errs problem(s)" >&2; exit 1; fi
echo "release checks OK"
