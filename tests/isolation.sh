#!/usr/bin/env bash
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]] || exit 2
root() { MYSQL_PWD=root mysql -uroot -N -B "$@"; }
pass=$(openssl rand -hex 24)
other=$(openssl rand -hex 24)
root <<SQL
CREATE DATABASE test_bps_registry;
CREATE DATABASE test_bps_xframes;
CREATE DATABASE test_bps_other;
CREATE USER 'bps_x'@'localhost' IDENTIFIED BY '$pass';
CREATE USER 'bps_y'@'localhost' IDENTIFIED BY '$other';
GRANT SELECT,INSERT,UPDATE ON test_bps_xframes.* TO 'bps_x'@'localhost';
GRANT SELECT,INSERT,UPDATE ON test_bps_other.* TO 'bps_y'@'localhost';
SQL
root test_bps_registry < management.sql
for db in test_bps_xframes test_bps_other; do root "$db" < business.sql; done
root test_bps_registry <<'SQL'
INSERT INTO businesses(id,business_name,database_key) VALUES ('x','XFrames','test_bps_xframes'),('y','Fixture B','test_bps_other');
INSERT INTO locations(business_id,id,location_name) VALUES ('x','s','Sheridan Lanes'),('x','b','Broken Arrow Lanes'),('y','z','Test location');
INSERT INTO devices(id,business_id,location_id,label,token_hash) VALUES ('d1','x','s','Demo 1',RANDOM_BYTES(32)),('d2','x','b','Demo 2',RANDOM_BYTES(32));
INSERT INTO test_bps_xframes.business_identity(singleton,business_id) VALUES (1,'x');
INSERT INTO test_bps_other.business_identity(singleton,business_id) VALUES (1,'y');
SQL
x() { MYSQL_PWD="$pass" mysql -ubps_x -N -B test_bps_xframes "$@"; }
y() { MYSQL_PWD="$other" mysql -ubps_y -N -B test_bps_other "$@"; }
denied() {
 local code=$1 result
 shift
 if result=$("$@" 2>&1); then echo "Expected denial"; exit 1; fi
 grep -Eq "ERROR $code " <<<"$result" || { echo "$result"; exit 1; }
}
x -e "INSERT INTO customers(id,full_name) VALUES ('c','Synthetic bowler'); INSERT INTO balls(id,customer_id,model_name) VALUES ('a','c','Demo ball');"
y -e "INSERT INTO customers(id,full_name) VALUES ('c','Other bowler')"
for device in d1 d2; do
 db=$(root test_bps_registry -e "SELECT database_key FROM devices d JOIN businesses b ON b.id=d.business_id WHERE d.id='$device'")
 [[ "$db" == test_bps_xframes ]]
 [[ $(x -e "SELECT model_name FROM $db.balls JOIN $db.customers ON customers.id=balls.customer_id") == 'Demo ball' ]]
done
[[ $(y -e 'SELECT full_name FROM customers') == 'Other bowler' ]]
denied 1142 x -e 'SELECT * FROM test_bps_other.customers'
denied 1142 y -e 'SELECT * FROM test_bps_xframes.customers'
denied 1142 x -e 'SELECT * FROM test_bps_registry.devices'
denied 1452 root test_bps_registry -e "INSERT INTO devices(id,business_id,location_id,label,token_hash) VALUES ('bad','x','z','Bad assignment',RANDOM_BYTES(32))"
denied '(1216|1452)' x -e "INSERT INTO balls(id,customer_id,model_name) VALUES ('bad','missing','Orphan')"
echo 'Shared records, database permissions and relationship checks passed.'

# Hosting installation smoke test on this disposable service only
for suffix in staging management xframes; do
 name=barnesps_$suffix
 pw=$(openssl rand -hex 24)
 root -e "CREATE DATABASE $name; CREATE USER '$name'@'localhost' IDENTIFIED BY '$pw'; GRANT SELECT ON $name.* TO '$name'@'localhost'"
 root "$name" < install/sql/0*-"$name".sql
 export "$name=$pw"
done
php -m | grep -iq pdo_mysql
php tests/https.php
web=$(mktemp -d)
mkdir "$web/public_html" "$web/barnes-private"
printf '%s\n' '<?php return getenv();' > "$web/barnes-private/bps-private.php"
cp install/bps-check.php "$web/public_html/"
php "$web/public_html/bps-check.php" | tee /tmp/bps-results
[[ $(grep -c PASS /tmp/bps-results) == 3 ]]

bash tests/api.sh
bash tests/licenses.sh
