#!/usr/bin/env bash
# Self-test of wp-plugin/check-links.sh and wp-refusal-guard/check-links.sh. No internet needed: a local web server
# answers 200 and 404, a closed local port refuses the connection, and the reserved name nonexistent.invalid (RFC 6761)
# never resolves. Proves the verdict of the last try:
#   200 -> ok (exit 0) | 404 -> FAIL (exit 1) | .invalid -> FAIL "does not resolve", curl exit 6 (exit 1)
#   closed port (curl exit 7) -> WARN only (exit 0)
#   bash tests/check-links-selftest.sh
set -uo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
tmp="$(mktemp -d)"
srv=""
flaky=""
cleanup() { [ -z "$srv" ] || kill "$srv" 2>/dev/null; [ -z "$flaky" ] || kill "$flaky" 2>/dev/null; rm -rf "$tmp"; }
trap cleanup EXIT

# Two free ports: one for the server, one that stays closed.
read -r port_open port_closed < <(python3 -I -c '
import socket
a = socket.socket(); a.bind(("127.0.0.1", 0)); b = socket.socket(); b.bind(("127.0.0.1", 0))
print(a.getsockname()[1], b.getsockname()[1])')
echo ok > "$tmp/ok.txt"
(cd "$tmp" && exec python3 -I -m http.server "$port_open" --bind 127.0.0.1 >"$tmp/server.log" 2>&1) &
srv=$!
for _ in $(seq 1 50); do
	curl -s -o /dev/null --noproxy '*' "http://127.0.0.1:$port_open/ok.txt" && break
	sleep 0.1
done

fails=0
pass() { echo "PASS $1"; }
fail() { echo "FAIL $1" >&2; fails=$((fails + 1)); }

# expect <script> <name> <url> <expected exit> <expected text in the output>
expect() {
	local script="$1" name="$2" url="$3" want_rc="$4" want_text="$5" out rc
	out="$(env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u all_proxy \
		NO_PROXY='*' CHECK_LINKS_URLS="$url" CHECK_LINKS_PAUSE=0 bash "$root/$script" 2>&1)"
	rc=$?
	if [ "$rc" -eq "$want_rc" ] && printf '%s' "$out" | grep -qF "$want_text"; then
		pass "$script: $name (exit $rc)"
	else
		fail "$script: $name (exit $rc, wanted $want_rc and '$want_text')"
		printf '%s\n' "$out" | sed 's/^/    /' >&2
	fi
}

for script in wp-plugin/check-links.sh wp-refusal-guard/check-links.sh; do
	expect "$script" "HTTP 200 is ok"                      "http://127.0.0.1:$port_open/ok.txt"        0 "ok   200"
	expect "$script" "HTTP 404 fails"                      "http://127.0.0.1:$port_open/missing.txt"   1 "FAIL 404"
	expect "$script" "unresolvable domain fails (exit 6)"  "http://nonexistent.invalid/"               1 "domain does not resolve (curl exit 6)"
	expect "$script" "closed port only warns (exit 7)"     "http://127.0.0.1:$port_closed/"            0 "WARN no answer"
	expect "$script" "closed port is reported as exit 7"   "http://127.0.0.1:$port_closed/"            0 "curl exit 7"
done

# The five tries are real: a server that fails twice and then answers 200 must end ok.
cat > "$tmp/flaky.py" <<'PY'
import http.server, sys
n = {"c": 0}
class H(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        n["c"] += 1
        self.send_response(200 if n["c"] >= 3 else 503); self.end_headers()
    def log_message(self, *a): pass
http.server.HTTPServer(("127.0.0.1", int(sys.argv[1])), H).serve_forever()
PY
flaky_port="$(python3 -I -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])')"
python3 -I "$tmp/flaky.py" "$flaky_port" &
flaky=$!
for _ in $(seq 1 50); do (exec 3<>"/dev/tcp/127.0.0.1/$flaky_port") 2>/dev/null && break; sleep 0.1; done
expect wp-plugin/check-links.sh "503, 503, then 200 ends ok (retries work)" "http://127.0.0.1:$flaky_port/" 0 "ok   200"

[ "$fails" -eq 0 ] || { echo "$fails self-test(s) failed" >&2; exit 1; }
echo "check-links self-test: all passed"
