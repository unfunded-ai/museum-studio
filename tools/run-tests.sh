#!/usr/bin/env bash
# Runs every PHP test labelled "keep" in tests/LABELS.tsv, one at a time.
# Needs MariaDB or MySQL; set STUDIO_TEST_DB_HOST/PORT/USER/PASSWORD.
# Usage: tools/run-tests.sh            Exit code 1 if any test fails.
set -u
cd "$(dirname "$0")/../tests"
: "${STUDIO_TEST_DB_NAME:=studio_ops_test}" "${STUDIO_TEST_DB_HOST:=127.0.0.1}" "${STUDIO_TEST_DB_PORT:=3306}" "${STUDIO_TEST_DB_USER:=root}" "${STUDIO_TEST_DB_PASSWORD:=root}"
export STUDIO_TEST_DB_NAME STUDIO_TEST_DB_HOST STUDIO_TEST_DB_PORT STUDIO_TEST_DB_USER STUDIO_TEST_DB_PASSWORD
php -r '$p=new PDO("mysql:host=".getenv("STUDIO_TEST_DB_HOST").";port=".getenv("STUDIO_TEST_DB_PORT"),getenv("STUDIO_TEST_DB_USER"),getenv("STUDIO_TEST_DB_PASSWORD"));$p->exec("DROP DATABASE IF EXISTS ".getenv("STUDIO_TEST_DB_NAME"));$p->exec("CREATE DATABASE ".getenv("STUDIO_TEST_DB_NAME")." CHARACTER SET utf8mb4");'
pass=0; fail=0; failed=()
for t in $(awk -F'\t' 'NR>1 && $2=="keep" && $1 ~ /\.php$/ {print $1}' LABELS.tsv); do
  rm -f ../public/app/config.local.php
  if timeout 180 php -d memory_limit=1G "$t" > /tmp/test-output.log 2>&1; then pass=$((pass+1)); else fail=$((fail+1)); failed+=("$t"); echo "FAIL $t"; tail -n 5 /tmp/test-output.log; fi
done
rm -f ../public/app/config.local.php
echo "passed: $pass  failed: $fail"
[ "$fail" -eq 0 ]
