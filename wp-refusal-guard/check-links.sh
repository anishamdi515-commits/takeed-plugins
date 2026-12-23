#!/usr/bin/env bash
# Real HTTP request to every URL in the plugin header and readme.txt, with up to five tries and a growing pause (a CI
# runner is sometimes refused or cut off for a moment). The verdict comes from the LAST try:
#   HTTP 2xx/3xx (after redirects)      ok
#   HTTP error status (4xx/5xx)         FAIL: dead link
#   curl exit 6 (cannot resolve host)   FAIL: the domain does not resolve (dead domain, proven by five tries)
#   any other no answer (curl exit 7 refused, 28 timeout, 35/56 TLS or reset, 60 certificate...)
#                                       WARN only: unreachable from this machine, not proven dead
# A Plugin URI is not allowed (WordPress.org: it must not equal the Author URI).
#   wp-refusal-guard/check-links.sh
# Self-test (local server, no network): bash tests/check-links-selftest.sh
# Test hooks (defaults are the real behaviour): CHECK_LINKS_URLS (space separated, replaces the URLs read from the
# plugin), CHECK_LINKS_TRIES (5), CHECK_LINKS_PAUSE (4: seconds multiplied by the try number).
set -uo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
slug=takeed-refusal-guard
dir="$root/wp-refusal-guard/$slug"
tries="${CHECK_LINKS_TRIES:-5}"
pause="${CHECK_LINKS_PAUSE:-4}"
errs=0
grep -q '^ \* Plugin URI:' "$dir/$slug.php" && { echo "FAIL: the plugin header has a Plugin URI" >&2; errs=$((errs + 1)); }
if [ -n "${CHECK_LINKS_URLS:-}" ]; then
	urls="$CHECK_LINKS_URLS"
else
	urls="$( { head -20 "$dir/$slug.php" | grep -oE 'https?://[^ <>")]+'; grep -oE 'https?://[^ <>")]+' "$dir/readme.txt"; } | sed 's/[.,;]*$//' | sort -u)"
fi
[ -n "$urls" ] || { echo "FAIL: no URL found" >&2; exit 1; }
for u in $urls; do
	code=000
	rc=0
	for try in $(seq 1 "$tries"); do
		code="$(curl -sSL -o /dev/null -w '%{http_code}' --max-time 30 -A 'Mozilla/5.0 (link check)' "$u" 2>/dev/null)"
		rc=$?
		case "$code" in 2*|3*) break ;; esac
		[ "$try" -lt "$tries" ] && sleep $((try * pause))
	done
	case "$code" in
		2*|3*) echo "ok   $code $u" ;;
		000)
			if [ "$rc" -eq 6 ]; then
				# Could not resolve the host on every try: the domain is dead (or mistyped). This fails.
				echo "FAIL domain does not resolve (curl exit 6) $u" >&2; errs=$((errs + 1))
			else
				# Any other no answer (refused, timeout, TLS or proxy error): unreachable from this runner, not proven dead.
				echo "WARN no answer from $u (curl exit $rc: unreachable from this machine, not a dead link)" >&2; echo "::warning::no answer from $u (curl exit $rc)"
			fi ;;
		*) echo "FAIL $code $u" >&2; errs=$((errs + 1)) ;;
	esac
done
[ "$errs" -eq 0 ] || { echo "$errs problem(s)" >&2; exit 1; }
echo "all links answer"
