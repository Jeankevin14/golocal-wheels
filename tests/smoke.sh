#!/usr/bin/env bash
# Smoke test: checks the main features against a running site.
# Usage: BASE_URL=http://localhost:8000 bash tests/smoke.sh
set -euo pipefail
BASE_URL="${BASE_URL:-http://localhost:8000}"
pass=0; fail=0
ok()   { echo "  ✓ $1"; pass=$((pass+1)); }
bad()  { echo "  ✗ $1"; fail=$((fail+1)); }
check(){ if eval "$2"; then ok "$1"; else bad "$1"; fi; }

echo "Smoke test on $BASE_URL"
TOMORROW=$(date -d tomorrow +%F 2>/dev/null || date -v+1d +%F)

shops=$(curl -fsS "$BASE_URL/api.php?action=shops")
check "API lists shops"                "echo '$shops' | grep -q '\"ok\":true'"
bike_id=$(echo "$shops" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["shops"][0]["bikes"][0]["id"] ?? "";')
check "At least one shop with a bike"   "[ -n '$bike_id' ]"

booking=$(curl -fsS -X POST "$BASE_URL/api.php?action=book" -H 'Content-Type: application/json' \
  -d "{\"bike_id\":$bike_id,\"name\":\"Smoke Test\",\"phone\":\"9876543210\",\"date\":\"$TOMORROW\",\"days\":2}")
code=$(echo "$booking" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["booking"]["code"] ?? "";')
check "Booking is saved and gets an ID" "[[ '$code' =~ ^GL[0-9]{6}$ ]]"

status=$(curl -fsS -X POST "$BASE_URL/api.php?action=status" -d "{\"codes\":[\"$code\"]}")
check "Booking status can be read"      "echo '$status' | grep -q '\"status\":\"new\"'"

avail_busy=$(curl -fsS -X POST "$BASE_URL/api.php?action=availability" -d "{\"bike_id\":$bike_id,\"date\":\"$TOMORROW\",\"days\":1}")
check "Booked days show as not free"    "echo '$avail_busy' | grep -q '\"available\":false'"
LATER=$(date -d '+60 days' +%F 2>/dev/null || date -v+60d +%F)
avail_free=$(curl -fsS -X POST "$BASE_URL/api.php?action=availability" -d "{\"bike_id\":$bike_id,\"date\":\"$LATER\",\"days\":1}")
check "Other days are still free"       "echo '$avail_free' | grep -q '\"available\":true'"
double_code=$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE_URL/api.php?action=book" \
  -d "{\"bike_id\":$bike_id,\"name\":\"Second Person\",\"phone\":\"9876500000\",\"date\":\"$TOMORROW\",\"days\":1}")
check "Double booking is refused"       "[ '$double_code' = 409 ]"

bad_date=$(curl -sS -X POST "$BASE_URL/api.php?action=book" -d "{\"bike_id\":$bike_id,\"name\":\"T U\",\"phone\":\"9876543210\",\"date\":\"2020-01-01\",\"days\":1}")
check "Past pickup date is refused"     "echo '$bad_date' | grep -q '\"ok\":false'"

admin_page=$(curl -fsS "$BASE_URL/admin.php")
check "Admin login page loads"          "grep -q 'Admin login' <<< \"\$admin_page\""
check "Deploy hook needs a token"       "[ \"\$(curl -s -o /dev/null -w '%{http_code}' -X POST '$BASE_URL/deploy-hook.php')\" = 403 ]"
check "Migrate endpoint needs a token"  "[ \"\$(curl -s -o /dev/null -w '%{http_code}' -X POST '$BASE_URL/migrate.php')\" = 403 ]"
home_page=$(curl -fsS "$BASE_URL/index.html")
check "Home page loads"                 "grep -q 'GoLocal' <<< \"\$home_page\""
map_code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE_URL/assets/leaflet-1.9.4/leaflet.js")
check "Map library loads from our server" "[ '$map_code' = 200 ]"
icon_code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE_URL/icons/apple-touch-icon.png")
check "App icon loads"                  "[ '$icon_code' = 200 ]"
soon_page=$(curl -fsS "$BASE_URL/coming-soon.html")
check "Coming soon page loads"          "grep -q 'Launching soon' <<< \"\$soon_page\""

check "Google-style map library loads"  "curl -fsS -o /dev/null '$BASE_URL/assets/maplibre-gl-5.24.1/maplibre-gl.js' && curl -fsS -o /dev/null '$BASE_URL/assets/maplibre-gl-leaflet-0.1.4/leaflet-maplibre-gl.js'"
check "Website shows official number"   "curl -fsS '$BASE_URL/index.html' | grep -q '919944024999'"

# PG owners: admin can add one; it stays off the website (needs the CI admin user ci-admin)
jar=$(mktemp)
csrf=$(curl -fsS -c "$jar" -b "$jar" "$BASE_URL/admin.php" | sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' | head -1)
curl -fsS -c "$jar" -b "$jar" -o /dev/null -d "csrf=$csrf&username=ci-admin&password=ci-password-123" "$BASE_URL/admin.php"
csrf=$(curl -fsS -c "$jar" -b "$jar" "$BASE_URL/admin.php?view=pg" | sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' | head -1)
curl -fsS -c "$jar" -b "$jar" -o /dev/null -d "csrf=$csrf&act=pg_save&id=0&name=Smoke+Test+PG&city=pondy&area=White+Town&phone=9876500000&status=to_contact" "$BASE_URL/admin.php"
pg_page=$(curl -fsS -b "$jar" "$BASE_URL/admin.php?view=pgs")
check "Admin can add a PG owner"        "grep -q 'Smoke Test PG' <<< \"\$pg_page\""
check "PG owners never show on website" "! curl -fsS '$BASE_URL/api.php?action=shops' | grep -q 'Smoke Test PG'"

# Riders: the booking above saved a not verified rider; admin can verify with a licence number
riders_page=$(curl -fsS -b "$jar" "$BASE_URL/admin.php?view=riders&f=unverified")
check "Booking saves a not verified rider" "grep -q '9876543210' <<< \"\$riders_page\""
rider_id=$(grep -A8 '9876543210' <<< "$riders_page" | sed -n 's/.*name="id" value="\([0-9]*\)".*/\1/p' | head -1)
csrf=$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' <<< "$riders_page" | head -1)
curl -fsS -c "$jar" -b "$jar" -o /dev/null -d "csrf=$csrf&act=rider_verify&id=$rider_id&licence_no=TN01-2020-1234567" "$BASE_URL/admin.php"
verified_page=$(curl -fsS -b "$jar" "$BASE_URL/admin.php?view=riders&f=verified")
check "Admin can verify a rider"        "grep -q 'TN0120201234567' <<< \"\$verified_page\""

# Online checks with a pretend Cashfree (only when CASHFREE_BASE_URL points to tests/cashfree-mock.php, as in CI)
if [ -n "${CASHFREE_BASE_URL:-}" ]; then
  day() { date -d "+$1 days" +%F 2>/dev/null || date -v+"$1"d +%F; }
  book() { curl -fsS -X POST "$BASE_URL/api.php?action=book" -H 'Content-Type: application/json' -d "$1"; }
  good=$(book "{\"bike_id\":$bike_id,\"name\":\"Licence Ok\",\"phone\":\"9876500077\",\"date\":\"$(day 10)\",\"days\":1,\"dl_number\":\"TN01 2020 1234567\",\"dob\":\"1995-05-15\"}")
  check "Licence check during booking verifies the rider" "grep -q '\"rider_verified\":true' <<< \"\$good\""
  wrong=$(book "{\"bike_id\":$bike_id,\"name\":\"Licence Wrong\",\"phone\":\"9876500078\",\"date\":\"$(day 12)\",\"days\":1,\"dl_number\":\"TN0199999999999\",\"dob\":\"1995-05-15\"}")
  check "Wrong licence still books, but not verified" "grep -q '\"rider_verified\":false' <<< \"\$wrong\" && grep -q '\"code\":\"GL' <<< \"\$wrong\""
  dg_code=$(book "{\"bike_id\":$bike_id,\"name\":\"Digi Rider\",\"phone\":\"9876500079\",\"date\":\"$(day 14)\",\"days\":1}" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["booking"]["code"] ?? "";')
  curl -fsS -o /dev/null -X POST "$BASE_URL/api.php?action=digilocker_start" -d "{\"code\":\"$dg_code\",\"phone\":\"9876500079\"}"
  dg=$(curl -fsS -X POST "$BASE_URL/api.php?action=digilocker_check" -d "{\"code\":\"$dg_code\"}")
  check "DigiLocker verifies the rider"      "grep -q '\"verified\":true' <<< \"\$dg\""
  shop_id=$(echo "$shops" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["shops"][0]["id"] ?? "";')
  shop_page=$(curl -fsS -b "$jar" "$BASE_URL/admin.php?view=shop&id=$shop_id")
  csrf=$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' <<< "$shop_page" | head -1)
  for plate in PY01AB1234 PY01ZZ9999; do
    curl -fsS -c "$jar" -b "$jar" -o /dev/null -d "csrf=$csrf&act=paper_add&id=$shop_id&bike_id=$bike_id&reg_no=$plate&check=1" "$BASE_URL/admin.php"
  done
  papers=$(curl -fsS -b "$jar" "$BASE_URL/admin.php?view=shop&id=$shop_id")
  check "Bike papers check finds OK and stolen bikes" "grep -q 'Papers OK' <<< \"\$papers\" && grep -q 'Theft case' <<< \"\$papers\""
fi
rm -f "$jar"

echo "Passed: $pass   Failed: $fail"
[ "$fail" -eq 0 ]
