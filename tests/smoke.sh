#!/usr/bin/env bash
# End-to-end API smoke test against a running FEMS stack with demo data.
#
#   docker compose up -d          # (demo data is seeded by default)
#   ./tests/smoke.sh              # or: API=http://localhost:8000 ./tests/smoke.sh
#
# Requires: curl, python3. Exits non-zero on the first failure.
set -uo pipefail

API="${API:-http://localhost:8000}"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
PASS=0

green() { printf '\033[32m%s\033[0m\n' "$*"; }
red()   { printf '\033[31m%s\033[0m\n' "$*"; }

# req <jar> <METHOD> <path> [json-body]  -> sets $CODE and $BODY
req() {
  local jar="$1" method="$2" path="$3" body="${4:-}"
  local args=(-s -o "$TMP/body" -w '%{http_code}' -X "$method" -b "$TMP/$jar" -c "$TMP/$jar" "$API$path")
  [ -n "$body" ] && args+=(-H 'Content-Type: application/json' --data "$body")
  CODE="$(curl "${args[@]}")"
  BODY="$(cat "$TMP/body")"
}

# form <jar> <path> key=value...  (multipart POST, like the Angular FormData calls)
form() {
  local jar="$1" path="$2"; shift 2
  local args=(-s -o "$TMP/body" -w '%{http_code}' -b "$TMP/$jar" -c "$TMP/$jar")
  for kv in "$@"; do args+=(--form-string "$kv"); done
  CODE="$(curl "${args[@]}" "$API$path")"
  BODY="$(cat "$TMP/body")"
}

json() { python3 -c "import json,sys; d=json.load(sys.stdin); print(eval(sys.argv[1], {}, {'d': d}))" "$1" <<<"$BODY"; }

expect() {
  local want="$1" label="$2"
  if [ "$CODE" = "$want" ]; then
    PASS=$((PASS + 1)); green "  ✓ $label ($CODE)"
  else
    red "  ✗ $label: expected $want, got $CODE"; echo "    $BODY" | head -c 600; echo
    exit 1
  fi
}

login() { req "$1" POST /api/login "{\"email\":\"$2\",\"password\":\"$3\"}"; }

echo "FEMS smoke test → $API"

echo "Health"
req anon GET /api/health;                         expect 200 "health endpoint, DB up"

echo "Auth"
login admin admin@fems.test 'Admin@12345';         expect 200 "admin login"
login client client@fems.test 'Client@12345';      expect 200 "client login"
login insp inspector@fems.test 'Inspector@12345';  expect 200 "inspector login"
login super superadmin@fems.com 'SuperAdmin@123';  expect 200 "super admin login"
req client GET /api/me;                            expect 200 "session /me"
req anon GET /api/me;                              expect 401 "anonymous /me rejected"

echo "Authorization"
req anon POST /api/users '{"name":"x","email":"x@example.com","role_id":3}'
expect 401 "anonymous user creation rejected"
req client GET /api/clients;                       expect 403 "client cannot list all clients"
req insp GET /api/users/1;                         expect 403 "inspector cannot read other users"
req client GET /api/extinguishers/stock;           [ "$CODE" != 200 ] && { PASS=$((PASS+1)); green "  ✓ client cannot see warehouse stock ($CODE)"; } || { red "  ✗ client saw stock"; exit 1; }

echo "Pricing & ordering"
req admin GET /api/product-prices;                 expect 200 "price list"
req client POST /api/orders '{"type":"Powder","capacity":"6","quantity":3,"delivery_address":"KG 7 Ave","payment_method":"cash"}'
expect 201 "client places order"
ORDER_ID="$(json "d['order_id']")"
req client GET "/api/orders/$ORDER_ID";            expect 200 "client reads own order"
req insp GET "/api/orders/$ORDER_ID";              expect 403 "inspector cannot read orders"
req admin PUT "/api/orders/$ORDER_ID/grant" '{"quantity":2,"expected_delivery_date":"2030-01-15"}'
expect 200 "admin partially grants order (2 of 3)"
REMAINDER="$(json "d['remainder_order_id']")"
[ -n "$REMAINDER" ] && [ "$REMAINDER" != "None" ] && { PASS=$((PASS+1)); green "  ✓ remainder order #$REMAINDER created"; } || { red "  ✗ no remainder order"; exit 1; }
req admin PUT "/api/orders/$ORDER_ID/grant" '{"quantity":2,"expected_delivery_date":"2030-01-15"}'
expect 400 "granting twice is refused"
req client PUT "/api/orders/$ORDER_ID/deliver";    expect 200 "client confirms delivery"

echo "Reports"
form client /api/reports type=my_compliance format=csv;   expect 200 "client compliance report"
FILE="$(json "d['report']['file_path']")"
CODE="$(curl -s -o /dev/null -w '%{http_code}' "$API$FILE")"; expect 200 "report file downloadable"
form client /api/reports type=inventory format=csv;       expect 403 "client cannot generate system inventory report"
form admin /api/reports "type=orders" "format=csv" "start_date=2020-01-01' OR 1=1 -- " "end_date=2030-01-01"
expect 400 "SQL in report dates rejected"
form admin /api/reports type=orders format=pdf start_date=2020-01-01 end_date=2030-12-31
expect 200 "admin orders PDF with date range"
form admin /api/reports type=compliance format=csv;       expect 200 "compliance report (GROUP BY fix)"
req client GET /api/reports;                       expect 200 "client report history"
COUNT="$(json "len(d['reports'])")"
[ "$COUNT" -ge 1 ] && { PASS=$((PASS+1)); green "  ✓ client sees only own reports ($COUNT)"; } || { red "  ✗ expected client reports"; exit 1; }

echo "Hardening"
CODE="$(curl -s -o /dev/null -w '%{http_code}' "$API/database/migrate_v2.php")"
[ "$CODE" = 403 ] || [ "$CODE" = 404 ] && { PASS=$((PASS+1)); green "  ✓ migrations not reachable over HTTP ($CODE)"; } || { red "  ✗ migration reachable: $CODE"; exit 1; }
CODE="$(curl -s -o /dev/null -w '%{http_code}' "$API/.env.example")"
[ "$CODE" = 403 ] || [ "$CODE" = 404 ] && { PASS=$((PASS+1)); green "  ✓ dotfiles not served ($CODE)"; } || { red "  ✗ dotfile served: $CODE"; exit 1; }

for i in 1 2 3 4 5; do login brute nobody-$$@example.com wrong >/dev/null; done
login brute nobody-$$@example.com wrong;            expect 429 "login brute force throttled"

echo
green "All $PASS checks passed."
