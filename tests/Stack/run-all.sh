#!/usr/bin/env bash
# Tier 2 security tests: run TC02/TC03 cases that need the real stack (nginx, PHP-FPM, MySQL),
# real cookies, or real parallel requests. The Pest suite (tier 1) covers everything else.
#
# Usage (from the project root, with .env present):
#   tests/Stack/run-all.sh              start the stack, run every script, stop the stack
#   KEEP_STACK=1 tests/Stack/run-all.sh  leave the stack running afterwards
#   APP_PORT=8100 FORWARD_DB_PORT=3307 COMPOSE_PROJECT_NAME=security-stack tests/Stack/run-all.sh
#                                        run next to another stack that already uses 8000/3306
#
# Exits 1 if any check failed. Never run against a shared or production server.
set -uo pipefail
cd "$(dirname "$0")/../.."
source tests/Stack/lib.sh

echo "Starting the stack on $BASE_URL ..."
"${COMPOSE[@]}" up -d --build --wait >/dev/null || { echo "The stack did not start." >&2; exit 2; }
for second in $(seq 60); do
    [ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE_URL/up")" = 200 ] && break
    sleep 1
done

status=0
for script in tc02-session.sh tc02-timing.sh tc03-availability.sh; do
    echo
    echo "=== $script"
    bash "tests/Stack/$script" || status=1
done

[ "${KEEP_STACK:-0}" = 1 ] || "${COMPOSE[@]}" down >/dev/null
exit $status
