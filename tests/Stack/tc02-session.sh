#!/usr/bin/env bash
# TC02 Integrity, UC002 Logout with real cookies and the database session driver (TC02-08).
#
# Usage: tests/Stack/tc02-session.sh   (the stack must be running, see run-all.sh)
source "$(dirname "$0")/lib.sh"

section "TC02-08 replay the old session cookie after logout"
reset_fixture
login A student-a@security.test
cp "$WORK_DIR/A.jar" "$WORK_DIR/A-before-logout.jar"
cp "$WORK_DIR/A.token" "$WORK_DIR/A-before-logout.token"
logout_status="$(curl -s -o /dev/null -w '%{http_code}' -b "$WORK_DIR/A.jar" -c "$WORK_DIR/A.jar" \
    -X POST "$BASE_URL/logout" --data-urlencode "_token=$(cat "$WORK_DIR/A.token")")"
check "the logout itself succeeds (302, got $logout_status)" [ "$logout_status" = 302 ]

replay_status="$(api A-before-logout DELETE "/enrollments/$(id_of E1)")"
e1_status="$(sql "SELECT status FROM enrollments WHERE id = $(id_of E1);")"
check "the replayed cookie is treated as a guest (401 or 419, got $replay_status)" \
    grep -qE '^(401|419)$' <<<"$replay_status"
check "E1 is still enrolled (got $e1_status)" [ "$e1_status" = enrolled ]

finish
