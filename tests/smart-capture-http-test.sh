#!/usr/bin/env bash
set -euo pipefail
# Only test the request validation boundary, without a database or provider key.
root="$(cd "$(dirname "$0")/.." && pwd)"
tmp="$(mktemp -d)"
printf '<?php $_SERVER["HTTPS"]="on"; require %s;' "$(php -r 'echo var_export($argv[1],true);' "$root/production/smart-capture.php")" > "$tmp/router.php"
php -S 127.0.0.1:18997 "$tmp/router.php" >"$tmp/server.log" 2>&1 &
pid=$!
trap 'kill "$pid" 2>/dev/null || true; rm -rf "$tmp"' EXIT
url=http://127.0.0.1:18997/smart-capture.php
for i in {1..20}; do if curl -fsS -D "$tmp/headers" "$url" >"$tmp/page"; then break; fi; sleep .2; done
grep -qi '^Referrer-Policy: same-origin' "$tmp/headers"
grep -q '/smart-capture.js?v=3' "$tmp/page"
check() {
 local expected="$1" code="$2" origin="$3" data="$4" actual
 actual="$(curl -sS -o "$tmp/response" -w '%{http_code}' -H 'Content-Type: application/json' -H "Origin: $origin" --data "$data" "$url")"
 [[ "$actual" == "$code" ]]
 grep -Fq "\"error\":\"$expected\"" "$tmp/response"
}
check origin_rejected 403 null '{}'
check origin_rejected 403 https://example.invalid '{}'
check bad_request 400 https://api.barnesproshopsystems.com '{'
check invalid_link 403 https://api.barnesproshopsystems.com '{}'
echo 'PASS: same-origin upload policy, foreign/null origin rejected, correct origin reaches token validation, bad JSON rejected'
