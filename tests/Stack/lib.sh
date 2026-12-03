#!/usr/bin/env bash
# Shared helpers for the stack tests. Sourced by the tc*.sh scripts, not run directly.
#
# Each check prints PASS or FAIL. A script exits 1 if any check failed, so CI can use it as a gate.

set -uo pipefail

STACK_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="$(cd "$STACK_DIR/../.." && pwd)"
APP_PORT="${APP_PORT:-8000}"
BASE_URL="${BASE_URL:-http://localhost:${APP_PORT}}"
IDS_FILE="$APP_DIR/storage/app/private/security-fixture.json"
COMPOSE=(docker compose -f "$APP_DIR/compose.yaml" -f "$STACK_DIR/compose.stack.yaml")

WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT
FAILURES=0

pass() { printf '  \033[32mPASS\033[0m %s\n' "$*"; }
fail() { printf '  \033[31mFAIL\033[0m %s\n' "$*"; FAILURES=$((FAILURES + 1)); }
section() { printf '\n\033[1m%s\033[0m\n' "$*"; }

# check "description" <test command...>: PASS when the command succeeds.
check() {
    local description="$1"
    shift
    if "$@"; then pass "$description"; else fail "$description"; fi
}

finish() {
    echo
    if [ "$FAILURES" -eq 0 ]; then echo "All checks passed."; exit 0; fi
    echo "$FAILURES check(s) failed."
    exit 1
}

artisan() { "${COMPOSE[@]}" exec -T -u www-data app php artisan "$@"; }

# sql "query": runs as the application's database user, prints tab-separated rows without a header.
sql() {
    "${COMPOSE[@]}" exec -T mysql sh -c 'mysql -N -B -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" 2>/dev/null' <<<"$1"
}

# sql_root "query": runs as root (needed for triggers and for holding locks by hand).
sql_root() {
    "${COMPOSE[@]}" exec -T mysql sh -c 'mysql -N -B -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE" 2>/dev/null' <<<"$1"
}

# Fresh database with the TC01-TC03 test data (database/seeders/SecurityTestSeeder.php).
reset_fixture() {
    artisan migrate:fresh --force --seeder='Database\Seeders\SecurityTestSeeder' >/dev/null || {
        echo "Could not reset the database. Is the stack running?" >&2
        exit 2
    }
}

# Forget every rate-limit counter (they live in the cache table).
clear_rate_limits() { sql "DELETE FROM cache;" >/dev/null; }

# id_of NAME: the database id of a fixture row, e.g. id_of S4
id_of() { jq -r --arg name "$1" '.[$name]' "$IDS_FILE"; }

csrf_token_in_page() { grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//'; }

# login USER EMAIL: logs in like a browser. Keeps USER's cookie jar and CSRF token in WORK_DIR.
login() {
    local user="$1" email="$2"
    local jar="$WORK_DIR/$user.jar" token status
    rm -f "$jar"
    token="$(curl -s -c "$jar" -b "$jar" "$BASE_URL/" | csrf_token_in_page)"
    status="$(curl -s -o /dev/null -w '%{http_code}' -c "$jar" -b "$jar" -X POST "$BASE_URL/login" \
        --data-urlencode "_token=$token" --data-urlencode "email=$email" --data-urlencode 'password=password')"
    if [ "$status" != 302 ]; then
        echo "Login of $user ($email) failed with HTTP $status" >&2
        exit 2
    fi
    curl -s -c "$jar" -b "$jar" "$BASE_URL/dashboard" | csrf_token_in_page >"$WORK_DIR/$user.token"
}

# The curl options that make a JSON request as USER (cookies + CSRF header).
as_user() {
    printf '%s\n' -b "$WORK_DIR/$1.jar" -c "$WORK_DIR/$1.jar" \
        -H 'Accept: application/json' -H 'Content-Type: application/json' \
        -H "X-CSRF-TOKEN: $(cat "$WORK_DIR/$1.token")"
}

# api USER METHOD PATH [JSON]: prints the HTTP status. The body is saved in WORK_DIR/USER.body.
api() {
    local user="$1" method="$2" path="$3" body="${4:-}"
    [ -n "$body" ] || body='{}'
    local options
    mapfile -t options < <(as_user "$user")
    curl -s -o "$WORK_DIR/$user.body" -w '%{http_code}' "${options[@]}" -X "$method" --data "$body" "$BASE_URL$path"
}

# cookie_header USER: USER's cookies as one "Cookie:" header value, read from the curl cookie jar.
cookie_header() {
    awk -F '\t' 'NF == 7 && ($1 !~ /^#/ || $1 ~ /^#HttpOnly_/) { printf "%s%s=%s", separator, $6, $7; separator = "; " }' \
        "$WORK_DIR/$1.jar"
}

# race "USER METHOD PATH [JSON]" ...: sends all requests at the same moment (curl --parallel),
# prints one "POSITION STATUS" line per request (1, 2, ... in the order given).
# Cookies go in an explicit header: a parallel curl shares ONE cookie store between its
# transfers, so -b would send the same user's session with every request.
race() {
    local arguments=(--parallel --parallel-immediate --parallel-max 50 -s)
    local position=0 request user method path body
    for request in "$@"; do
        position=$((position + 1))
        read -r user method path body <<<"$request"
        [ -n "$body" ] || body='{}'
        [ "$position" -gt 1 ] && arguments+=(--next)
        arguments+=(-H "Cookie: $(cookie_header "$user")" -H "X-CSRF-TOKEN: $(cat "$WORK_DIR/$user.token")"
            -H 'Accept: application/json' -H 'Content-Type: application/json'
            -X "$method" --data "$body" -o /dev/null -w "$position %{http_code}\n" "$BASE_URL$path")
    done
    curl "${arguments[@]}" | sort -n
}

# count_status STATUS < race output: how many requests got that status.
count_status() { awk -v status="$1" '$2 == status' | wc -l | tr -d ' '; }
status_of() { awk -v position="$1" '$1 == position { print $2 }'; }
# has_bad_status < race output: a 5xx, no answer (000), or a 401/419 that means the test setup is
# broken (not logged in, wrong CSRF token). A race "passing" with such answers proves nothing.
has_bad_status() { awk '$2 >= 500 || $2 == "000" || $2 == 401 || $2 == 419' | grep -q .; }
