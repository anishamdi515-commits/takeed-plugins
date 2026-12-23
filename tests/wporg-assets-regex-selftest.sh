#!/usr/bin/env bash
# Offline self-test of the "unexpected changes" path filter in .github/workflows/wporg-assets.yml.
# It extracts the real regex from the workflow, so the test cannot drift from it. No network, no SVN.
set -u
cd "$(dirname "$0")/.."
wf=.github/workflows/wporg-assets.yml
line="$(grep -F 'unexpected="$(svn status' "$wf")"
re="$(printf '%s' "$line" | sed -E 's/.*grep -vE "([^"]*)".*/\1/')"
stable="1.2.0"
re="${re//\$\{stable\}/$stable}"
[ -n "$re" ] || { echo "FAIL: regex not found in $wf"; exit 1; }
fail=0
check() { # expected(allowed|rejected) path
  if printf 'A       %s\n' "$2" | grep -qvE "$re"; then got=rejected; else got=allowed; fi
  if [ "$got" = "$1" ]; then echo "ok   $1: $2"; else echo "FAIL expected $1, got $got: $2"; fail=1; fi
}
check allowed assets/screenshot-7.png
check allowed assets/blueprints/blueprint.json
check allowed trunk/readme.txt
check rejected assets/other/x.png
check rejected trunk/foo.php
check rejected assets/blueprints/sub/x.json
exit $fail
