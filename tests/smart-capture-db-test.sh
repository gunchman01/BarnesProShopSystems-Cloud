#!/usr/bin/env bash
set -euo pipefail
# Disposable GitHub runner only. No actual customer data, credentials, or OpenAI requests.
[[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]] || exit 2
root(){ MYSQL_PWD=root mysql -uroot -N -B "$@"; }
repo="$(cd "$(dirname "$0")/.." && pwd)"
cd "$repo"
# The billing suite has already installed the licensing and Smart Import schemas.
root < install/sql/02-barnesps_management.sql
root < production/management.sql
# Simulate hosts that default the original upload table to a different
# collation from cloud_access. The actual production schemas are retained.
root barnesps_management -e "ALTER TABLE smart_scan_upload MODIFY staff_id CHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL, MODIFY business_id CHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL; ALTER TABLE cloud_access MODIFY staff_id CHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL;"
pw=$(openssl rand -hex 24)
root -e "CREATE USER 'barnesps_management'@'localhost' IDENTIFIED BY '$pw'; GRANT SELECT,INSERT,UPDATE,DELETE ON barnesps_management.* TO 'barnesps_management'@'localhost'"
tmp=$(mktemp -d)
mkdir "$tmp/public_html" "$tmp/barnes-private"
cp production/smart-capture.php "$tmp/public_html/"
cp production/smart-import.php "$tmp/barnes-private/"
token=$(openssl rand -hex 32); expired=$(openssl rand -hex 32); foreign=$(openssl rand -hex 32); capture=$(openssl rand -hex 32)
shop=$(root barnesps_management -e "INSERT INTO pilot_shops(name,enabled) VALUES('Capture fixture',1); SELECT LAST_INSERT_ID()")
device=$(root barnesps_management -e "INSERT INTO pilot_devices(shop,label,code_hash,token_hash,issued) VALUES($shop,'Fixture',RANDOM_BYTES(32),RANDOM_BYTES(32),UTC_TIMESTAMP()); SELECT LAST_INSERT_ID()")
staff=abcdef0123456789abcdef0123456789
root barnesps_management <<SQL
INSERT INTO businesses(id,business_name,database_key,enabled) VALUES ('capture-fixture','Capture fixture','fixture_capture',1);
INSERT INTO locations(business_id,id,location_name,enabled) VALUES ('capture-fixture','main','Main',1);
INSERT INTO cloud_shops(shop,business_id,online) VALUES ($shop,'capture-fixture',1);
INSERT INTO cloud_access(device,business_id,location_id,staff_id,staff_name,staff_hash,expires) VALUES ($device,'capture-fixture','main','$staff','Fixture',RANDOM_BYTES(32),UTC_TIMESTAMP()+INTERVAL 1 DAY);
INSERT INTO smart_scan_upload(id,token_hash,shop,device,staff_id,business_id,expires) VALUES
 (REPEAT('a',32),UNHEX(SHA2('$token',256)),$shop,$device,'$staff','capture-fixture',UTC_TIMESTAMP()+INTERVAL 15 MINUTE),
 (REPEAT('b',32),UNHEX(SHA2('$expired',256)),$shop,$device,'$staff','capture-fixture',UTC_TIMESTAMP()-INTERVAL 1 MINUTE),
 (REPEAT('c',32),UNHEX(SHA2('$foreign',256)),$shop,$device,REPEAT('f',32),'capture-fixture',UTC_TIMESTAMP()+INTERVAL 15 MINUTE);
SQL
# Reproduce the previous join failure under the intentionally mixed collations.
if root barnesps_management -e "SELECT u.id FROM smart_scan_upload u JOIN cloud_access a ON a.staff_id=u.staff_id" >"$tmp/old-join.log" 2>&1; then
 echo 'Mixed-collation legacy join did not fail on this database; continuing with the full round-trip test.'
else
 grep -q 'Illegal mix of collations' "$tmp/old-join.log"
 echo 'Reproduced illegal mix of collations in legacy staff ID join.'
fi
printf '<?php return ["password"=>"%s","writes"=>true];' "$pw" > "$tmp/barnes-private/production.php"
printf '<?php return ["enabled"=>true,"key"=>"sk-test-fixture","capture_key"=>"%s","limits"=>[%s=>["daily"=>2,"monthly"=>10]]];' "$capture" "$shop" > "$tmp/barnes-private/smart-import-config.php"
printf '<?php $_SERVER["HTTPS"]="on"; require __DIR__."/public_html/smart-capture.php";' > "$tmp/router.php"
php -S 127.0.0.1:18998 "$tmp/router.php" >"$tmp/server.log" 2>&1 &
pid=$!
trap 'kill "$pid" 2>/dev/null || true; rm -rf "$tmp"' EXIT
url=http://127.0.0.1:18998/smart-capture.php
for i in {1..20}; do if curl -fsS "$url" > /dev/null; then break; fi; sleep .2; done
photo=$(php -r '$i=imagecreatetruecolor(400,600);ob_start();imagejpeg($i);echo base64_encode(ob_get_clean());')
check(){
 local token="$1" expected="$2" code="$3" actual
 actual=$(curl -sS -o "$tmp/response" -w '%{http_code}' -H 'Origin: https://api.barnesproshopsystems.com' -H 'Content-Type: application/json' --data "{\"token\":\"$token\",\"photo\":\"$photo\"}" "$url")
 if [[ "$actual" != "$code" ]] || ! grep -Fq "$expected" "$tmp/response"; then echo "Expected $code $expected, got $actual"; cat "$tmp/response" "$tmp/server.log"; exit 1; fi
}
check "$expired" '"error":"link_inactive"' 403
check "$foreign" '"error":"link_inactive"' 403
root barnesps_management -e "INSERT INTO smart_scan_policy(shop,enabled,daily_limit,monthly_limit) VALUES($shop,0,2,10)"
check "$token" '"error":"scan_disabled"' 403
root barnesps_management -e "UPDATE smart_scan_policy SET enabled=1 WHERE shop=$shop"
# With a console policy, no private per-shop allowance is needed.
printf '<?php return ["enabled"=>true,"key"=>"sk-test-fixture","capture_key"=>"%s"];' "$capture" > "$tmp/barnes-private/smart-import-config.php"
check "$token" '"uploaded":true' 200
check "$token" '"error":"already_uploaded"' 409
# The persisted data must exactly decrypt to the uploaded JPEG and be encrypted.
BPS_FIXTURE_CAPTURE="$capture" BPS_FIXTURE_PHOTO="$photo" php -r '
require "production/smart-import.php";
$db=new PDO("mysql:host=127.0.0.1;dbname=barnesps_management;charset=utf8mb4","billing_test","billing_test");
$cipher=$db->query("SELECT photo FROM smart_scan_upload WHERE id=REPEAT(\"a\",32)")->fetchColumn();
$photo=base64_decode(getenv("BPS_FIXTURE_PHOTO"));
if($cipher===$photo||smartOpen($cipher,getenv("BPS_FIXTURE_CAPTURE"),str_repeat("a",32))!==$photo)exit(1);
if((int)$db->query("SELECT COUNT(*) FROM smart_scan_upload WHERE photo IS NOT NULL")->fetchColumn()!==1)exit(1);
'
echo 'PASS: production-schema HTTP upload, mixed database collations, encrypted round trip, expired/cross-staff/replay denial'
