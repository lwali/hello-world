#!/usr/bin/env bash
# Runs the database's own end-to-end test (database/sql/tests/smoke_test.sql)
# on a fresh database, with the numbered parts installed by psql as the schema's
# README describes. Needs a PostgreSQL superuser, because the test creates roles.
#
#   SMOKE_DATABASE   database to create and drop again (default ghala_smoke)
#   PSQL             how to reach the server as a superuser (default "psql")
set -euo pipefail

DB="${SMOKE_DATABASE:-ghala_smoke}"
PSQL="${PSQL:-psql}"
DIR="$(cd "$(dirname "$0")/../database/sql" && pwd)"

$PSQL -q -d postgres -v ON_ERROR_STOP=1 -c "DROP DATABASE IF EXISTS \"$DB\"" -c "CREATE DATABASE \"$DB\""
# roles the smoke test creates; left over from an earlier run they would stop it
$PSQL -q -d postgres -c "DROP ROLE IF EXISTS tester" -c "DROP ROLE IF EXISTS worker" -c "DROP ROLE IF EXISTS member_tester" >/dev/null

for part in "$DIR"/[0-9][0-9][0-9]_*.sql; do
  $PSQL -q -d "$DB" -v ON_ERROR_STOP=1 -f "$part" >/dev/null
done
echo "Installed $(ls "$DIR"/[0-9][0-9][0-9]_*.sql | wc -l) parts with psql."

# The test stops at the first error that is not expected (it sets ON_ERROR_STOP itself).
if $PSQL -d "$DB" -f "$DIR/tests/smoke_test.sql" > "${SMOKE_OUTPUT:-/tmp/smoke_test.out}" 2>&1; then
  echo "Smoke test passed. Output: ${SMOKE_OUTPUT:-/tmp/smoke_test.out}"
else
  tail -n 30 "${SMOKE_OUTPUT:-/tmp/smoke_test.out}"
  echo "Smoke test FAILED." >&2
  exit 1
fi

$PSQL -q -d postgres -c "DROP DATABASE IF EXISTS \"$DB\"" >/dev/null
$PSQL -q -d postgres -c "DROP ROLE IF EXISTS tester" -c "DROP ROLE IF EXISTS worker" -c "DROP ROLE IF EXISTS member_tester" >/dev/null 2>&1 || true
