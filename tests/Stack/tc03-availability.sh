#!/usr/bin/env bash
# TC03 Availability cases that need the real stack (nginx -> PHP-FPM -> MySQL):
# TC03-04 (5 MB part), TC03-05, TC03-08, TC03-19, TC03-20, TC03-21.
#
# TC03-20/21 STOP AND START the MySQL container of this compose project.
# Never point this script at a shared or production server: a load test is a DoS attack.
#
# Usage: tests/Stack/tc03-availability.sh   (the stack must be running, see run-all.sh)
source "$(dirname "$0")/lib.sh"

LOG_FILE="$APP_DIR/storage/logs/laravel.log"
log_size() { stat -c %s "$LOG_FILE" 2>/dev/null || echo 0; }

# time_request USER PATH: prints "STATUS SECONDS" for a page request as USER.
time_request() {
    curl -s -o /dev/null -w '%{http_code} %{time_total}' -b "$WORK_DIR/$1.jar" --max-time 30 "$BASE_URL$2"
}
faster_than() { awk -v seconds="$1" -v limit="$2" 'BEGIN { exit !(seconds < limit) }'; }

reset_fixture
login A student-a@security.test

# ---------------------------------------------------------------------------
section "TC03-04 / TC03-19 huge request bodies are stopped by nginx"
head -c $((5 * 1024 * 1024)) /dev/zero | tr '\0' 'a' >"$WORK_DIR/5mb.txt"
log_before="$(log_size)"
read -r status seconds < <(curl -s -o /dev/null -w '%{http_code} %{time_total}' -X POST "$BASE_URL/login" \
    --data 'email=student-a@security.test&password=' --data-binary @"$WORK_DIR/5mb.txt")
check "TC03-04 a 5 MB password gets 413 (got $status in ${seconds}s)" [ "$status" = 413 ]

head -c $((50 * 1024 * 1024)) /dev/zero >"$WORK_DIR/50mb.bin"
mapfile -t options < <(as_user A)
read -r status seconds < <(curl -s -o /dev/null -w '%{http_code} %{time_total}' "${options[@]}" -X POST \
    --data-binary @"$WORK_DIR/50mb.bin" "$BASE_URL/sections/$(id_of S3)/enrollments")
check "TC03-19 a 50 MB body gets 413 (got $status in ${seconds}s)" [ "$status" = 413 ]
check "TC03-19 nothing reached the Laravel log" [ "$(log_size)" = "$log_before" ]

# ---------------------------------------------------------------------------
section "TC03-05 a flood of cookieless visits cannot create session rows faster than the nginx limit"
# nginx allows 20 PHP requests per second per IP plus a burst of 60 (docker/nginx/default.conf).
# Without the limit every request creates a row, as fast as PHP can answer.
FLOOD_REQUESTS="${FLOOD_REQUESTS:-2000}"
rows_before="$(sql "SELECT COUNT(*) FROM sessions;")"
started_at="$(date +%s.%N)"
statuses="$(seq "$FLOOD_REQUESTS" | xargs -P 50 -I{} curl -s -o /dev/null -w '%{http_code}\n' "$BASE_URL/")"
elapsed="$(awk -v started="$started_at" -v now="$(date +%s.%N)" 'BEGIN { printf "%.1f", now - started }')"
rows_after="$(sql "SELECT COUNT(*) FROM sessions;")"
new_rows=$((rows_after - rows_before))
allowed_rows="$(awk -v seconds="$elapsed" 'BEGIN { printf "%d", 60 + 20 * seconds * 1.1 }')"
echo "    $FLOOD_REQUESTS requests in ${elapsed}s: $(grep -c '^429$' <<<"$statuses") got 429, $new_rows new session rows"
check "TC03-05 new session rows stay within 20/s + burst 60 ($new_rows <= $allowed_rows)" [ "$new_rows" -le "$allowed_rows" ]
sleep 5 # let the nginx rate limit refill before the next case

# ---------------------------------------------------------------------------
section "TC03-08 a section lock held by hand for 25 s"
reset_fixture
for user in A B C R01 R02 R03 R10; do
    case "$user" in
        A) email=student-a@security.test ;; B) email=student-b@security.test ;; C) email=student-c@security.test ;;
        *) email="race-${user#R}@security.test" ;;
    esac
    login "$user" "$email"
done
S11="$(id_of S11)"
sql_root "START TRANSACTION; SELECT id FROM course_sections WHERE id = $S11 FOR UPDATE; DO SLEEP(25); COMMIT;" >/dev/null &
lock_holder=$!
sleep 1
for user in A B C R01 R02 R03; do
    (
        mapfile -t options < <(as_user "$user")
        curl -s -o /dev/null -w "%{http_code} %{time_total}\n" --max-time 20 "${options[@]}" -X POST --data '{}' \
            "$BASE_URL/sections/$S11/enrollments" >"$WORK_DIR/hold-$user.result"
    ) &
done
sleep 1
read -r canary_status canary_seconds < <(time_request R10 /dashboard)
wait
wait "$lock_holder" 2>/dev/null
enroll_results="$(cat "$WORK_DIR"/hold-*.result)"
echo "    enroll requests (status seconds): $(tr '\n' ',' <<<"$enroll_results")"
check "every enroll request fails fast with 503 instead of waiting for the lock" \
    awk '$1 != 503 || $2 >= 10 { exit 1 }' <<<"$enroll_results"
check "the canary (R10 /dashboard) is answered within 1 s (got $canary_status in ${canary_seconds}s)" \
    eval '[ "$canary_status" = 200 ] && faster_than "$canary_seconds" 1'

# ---------------------------------------------------------------------------
section "TC03-20 MySQL goes down"
"${COMPOSE[@]}" stop mysql >/dev/null 2>&1
page="$(curl -s -w '\n%{http_code}' -b "$WORK_DIR/R10.jar" --max-time 30 "$BASE_URL/dashboard")"
page_status="$(tail -n1 <<<"$page")"
up_status="$(curl -s -o /dev/null -w '%{http_code}' --max-time 30 "$BASE_URL/up")"
check "the dashboard answers 500 or 503 (got $page_status)" grep -qE '^50[03]$' <<<"$page_status"
check "the error page shows no SQL text or stack trace" eval '! grep -qiE "SQLSTATE|stack trace|vendor/laravel" <<<"$page"'
check "GET /up reports the failure (got $up_status)" [ "$up_status" != 200 ]

# ---------------------------------------------------------------------------
section "TC03-21 MySQL comes back"
"${COMPOSE[@]}" start mysql >/dev/null 2>&1
recovered=""
for second in $(seq 60); do
    if [ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "$BASE_URL/up")" = 200 ] \
        && [ "$(time_request R10 /dashboard | cut -d' ' -f1)" = 200 ]; then
        recovered="$second"
        break
    fi
    sleep 1
done
check "the canary works again within 60 s, without restarting the app container (took ${recovered:-more than 60}s)" \
    [ -n "$recovered" ]

finish
