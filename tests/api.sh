#!/usr/bin/env bash
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]] || exit 2
php -l api/public_html/v1.php
sql(){ MYSQL_PWD=root mysql -uroot barnesps_staging "$@"; }
sql < api/staff.sql
sql < api/sync.sql
sql < api/stock.sql
sql -e "GRANT INSERT, UPDATE ON barnesps_staging.stock_snapshots TO 'barnesps_staging'@'localhost'"
sql -e "GRANT INSERT,UPDATE ON barnesps_staging.customers TO 'barnesps_staging'@'localhost'; GRANT INSERT,UPDATE ON barnesps_staging.balls TO 'barnesps_staging'@'localhost'; GRANT INSERT,UPDATE ON barnesps_staging.drill_layouts TO 'barnesps_staging'@'localhost'; GRANT UPDATE ON barnesps_staging.sync_lock TO 'barnesps_staging'@'localhost'; GRANT INSERT ON barnesps_staging.change_log TO 'barnesps_staging'@'localhost';"
a=$(openssl rand -hex 32)
b=$(openssl rand -hex 32)
staff=$(openssl rand -hex 32)
sql <<SQL
UPDATE businesses SET enabled=1 WHERE id='demo';
INSERT INTO licenses VALUES ('demo','test',UTC_TIMESTAMP()+INTERVAL 1 DAY,1);
INSERT INTO api_staff VALUES ('worker','demo',UNHEX(SHA2('$staff',256)),UTC_TIMESTAMP()+INTERVAL 1 HOUR,1,0);
INSERT INTO devices(id,business_id,location_id,label,token_hash) VALUES
('a','demo','sheridan','A',UNHEX(SHA2('$a',256))),('b','demo','broken-arrow','B',UNHEX(SHA2('$b',256)));
INSERT INTO customers(id,full_name) VALUES ('c','Demo Bowler');
INSERT INTO customers(id,full_name,deleted_utc) VALUES ('removed','Removed',UTC_TIMESTAMP());
INSERT INTO balls(id,customer_id,model_name) VALUES ('ball','c','Sample');
INSERT INTO drill_layouts(id,ball_id,hand,measurements) VALUES ('sheet','ball','right','{"pitch":0}');
SQL
tmp=$(mktemp -d)
echo '<?php if(isset($_SERVER["HTTP_X_CI_TLS"])) $_SERVER["HTTPS"]="on"; require "v1.php";' > "$tmp/router.php"
mkdir "$tmp/public_html" "$tmp/barnes-private"
cp api/public_html/*.php "$tmp/public_html/"
sed "s/REPLACE_ME/$barnesps_staging/" api/staging.example.php > "$tmp/barnes-private/staging.php"
(cd "$tmp/public_html" && exec php -S 127.0.0.1:18991 "$tmp/router.php") >"$tmp/log" 2>&1 &
pid=$!
trap 'kill "$pid" || true' EXIT
sleep 1
url=http://127.0.0.1:18991/v1.php
check(){
 local code
 code=$(curl -sS -o "$tmp/result" -w '%{http_code}' -H "X-BPS-Device: $3" -H "X-BPS-Staff: ${4-$staff}" -H "X-CI-TLS: 1" -X "${5-GET}" "$url?resource=$2")
 echo "$2 $code"
 [[ "$code" == "$1" ]] || { cat "$tmp/result"; tail "$tmp/log"; exit 1; }
}
[[ $(curl -s -o /dev/null -w '%{http_code}' "$url?resource=health") == 403 ]]
check 200 health ''
check 401 session ''
check 403 session "$a" "$b"
check 405 customers "$a" "$staff" POST
check 400 'customers&business_id=other' "$a"
check 200 session "$a"
jq -e '.location_name=="Sheridan Lanes"' "$tmp/result"
check 200 session "$b"
jq -e '.location_name=="Broken Arrow Lanes"' "$tmp/result"
check 200 customers "$a"
jq -e '[.customers[].id]==["c"]' "$tmp/result"
check 404 'customer&id=removed' "$b"
for token in "$a" "$b"; do
 check 200 'customer&id=c' "$token"
 jq -e '.customer.full_name=="Demo Bowler" and .balls[0].id=="ball" and .layouts[0].measurements.pitch==0' "$tmp/result"
done
node api/provision-staging.mjs broken-arrow "$tmp/pair" read
sql < "$tmp/pair/activate.sql"
dev=$(sed -n '2p' "$tmp/pair/PRIVATE.txt")
worker=$(sed -n '4p' "$tmp/pair/PRIVATE.txt")
check 200 session "$dev" "$worker"
jq -e '.location_id=="broken-arrow" and .can_write==0' "$tmp/result"
check 403 save "$dev" "$worker" POST
sql < "$tmp/pair/revoke.sql"
check 403 session "$dev" "$worker"
rm -r "$tmp/pair"
check 403 save "$a" "$staff" POST
stock(){
 curl -sS -o "$tmp/stock" -w '%{http_code}' -H "X-BPS-Device: $1" -H "X-BPS-Staff: $staff" -H 'X-CI-TLS: 1' -H 'Content-Type: application/json' --data "$2" "$url?resource=stock"
}
[[ $(stock "$a" '[]') == 403 ]]
sql -e "UPDATE api_staff SET can_write=1"
[[ $(stock "$a" '[["SHOE",2]]') == 200 ]]
jq -e '.location=="sheridan" and .peer==null' "$tmp/stock"
[[ $(stock "$a" '[["SHOE",-2]]') == 422 ]]
[[ $(stock "$b" '[["SHOE",0]]') == 200 ]]
jq -e '.location=="broken-arrow" and .peer.location_id=="sheridan" and .peer.quantities==[["SHOE",2]]' "$tmp/stock"
[[ $(stock "$a" '[]') == 200 ]]
jq -e '.peer.location_id=="broken-arrow" and .peer.quantities==[["SHOE",0]]' "$tmp/stock"
A="$a" B="$b" STAFF="$staff" TMP="$tmp" npx --yes node@22.16.0 tests/sync.mjs
npx --yes node@22.16.0 tests/activation.mjs "$tmp"
sql < "$tmp/activate.sql"
for loc in sheridan broken-arrow; do
 read -r dev worker < "$tmp/$loc"
 check 200 session "$dev" "$worker"
 jq -e --arg loc "$loc" '.location_id==$loc and .can_write==1' "$tmp/result"
done
sql < "$tmp/revoke.sql"
check 403 session "$dev" "$worker"
sql -e "UPDATE devices SET revoked_utc=UTC_TIMESTAMP() WHERE id='a'"
check 403 customers "$a"
sql -e "UPDATE licenses SET enabled=0"
check 403 customers "$b"
sql -e "UPDATE licenses SET enabled=1; UPDATE business_identity SET business_id='other'"
check 403 customers "$b"
echo 'API checks passed'
