#!/usr/bin/env bash
# TC02 Integrity, Timing lever: race conditions (TC02-16..20, 37, 38, 63, 64).
# A race does not happen on every try, so each case runs ROUNDS times on fresh data and
# passes only if the database invariant held in every round.
#
# Usage: tests/Stack/tc02-timing.sh   (the stack must be running, see run-all.sh)
source "$(dirname "$0")/lib.sh"

ROUNDS="${ROUNDS:-5}"
GRADE_DROP_ROUNDS="${GRADE_DROP_ROUNDS:-20}"

# ---------------------------------------------------------------------------
section "TC02-16 ten students race for the last seat of S4"
ok=true
for round in $(seq "$ROUNDS"); do
    reset_fixture
    requests=()
    for number in $(seq -w 1 10); do
        login "R$number" "race-$number@security.test"
        requests+=("R$number POST /sections/$(id_of S4)/enrollments")
    done
    results="$(race "${requests[@]}")"
    seats_taken="$(sql "SELECT COUNT(*) FROM enrollments WHERE course_section_id = $(id_of S4) AND status = 'enrolled';")"
    if has_bad_status <<<"$results" || [ "$(count_status 201 <<<"$results")" != 1 ] \
        || [ "$(count_status 422 <<<"$results")" != 9 ] || [ "$seats_taken" != 1 ]; then
        ok=false
        echo "    round $round: $(tr '\n' ' ' <<<"$results")| active enrollments in S4: $seats_taken"
    fi
done
check "exactly one 201, nine 422, and S4 has exactly 1 active enrollment" $ok

# ---------------------------------------------------------------------------
section "TC02-17 double click: Student A sends the same enrollment 5 times at once"
ok=true
for round in $(seq "$ROUNDS"); do
    reset_fixture
    login A student-a@security.test
    path="/sections/$(id_of S3)/enrollments"
    results="$(race "A POST $path" "A POST $path" "A POST $path" "A POST $path" "A POST $path")"
    rows="$(sql "SELECT COUNT(*) FROM enrollments WHERE student_id = $(id_of A) AND course_section_id = $(id_of S3);")"
    if has_bad_status <<<"$results" || [ "$(count_status 201 <<<"$results")" != 1 ] || [ "$rows" != 1 ]; then
        ok=false
        echo "    round $round: $(tr '\n' ' ' <<<"$results")| rows for (A, S3): $rows"
    fi
done
check "one 201, the rest 422, no 5xx, exactly one row for (A, S3)" $ok

# ---------------------------------------------------------------------------
# race_two_sections CASE FIRST SECOND RULE: A enrolls in two sections at once; at most one may succeed.
race_two_sections() {
    local case_id="$1" first="$2" second="$3" rule="$4"
    section "$case_id Student A races $first and $second ($rule)"
    local ok=true round results active
    for round in $(seq "$ROUNDS"); do
        reset_fixture
        login A student-a@security.test
        results="$(race "A POST /sections/$(id_of "$first")/enrollments" "A POST /sections/$(id_of "$second")/enrollments")"
        active="$(sql "SELECT COUNT(*) FROM enrollments WHERE student_id = $(id_of A) AND status = 'enrolled'
            AND course_section_id IN ($(id_of "$first"), $(id_of "$second"));")"
        if has_bad_status <<<"$results" || [ "$(count_status 201 <<<"$results")" -gt 1 ] || [ "$active" -gt 1 ]; then
            ok=false
            echo "    round $round: $(tr '\n' ' ' <<<"$results")| active enrollments in $first/$second: $active"
        fi
    done
    check "at most one 201 and at most one active enrollment" $ok
}
race_two_sections TC02-18 S5 S6 "same time slot, I3.5"
race_two_sections TC02-19 S7 S8 "same course, I3.3"
race_two_sections TC02-20 S9 S10 "together over the 18 SKS credit limit, I3.4"

# ---------------------------------------------------------------------------
section "TC02-37 Lecturer L1 saves two scores for E1 at the same moment"
ok=true
for round in $(seq "$ROUNDS"); do
    reset_fixture
    login L1 lecturer-1@security.test
    path="/enrollments/$(id_of E1)/grade"
    results="$(race "L1 PUT $path {\"score\":80}" "L1 PUT $path {\"score\":100}")"
    grade="$(sql "SELECT COUNT(*), MIN(CONCAT(score, ' ', letter)) FROM grades WHERE enrollment_id = $(id_of E1);")"
    if has_bad_status <<<"$results" || ! grep -qE '^1	(80\.00 AB|100\.00 A)$' <<<"$grade"; then
        ok=false
        echo "    round $round: $(tr '\n' ' ' <<<"$results")| grade rows, score and letter: $grade"
    fi
done
check "no 5xx, one grade row for E1, and its letter matches its own score" $ok

# ---------------------------------------------------------------------------
section "TC02-38 Lecturer L1 grades E1 while Student A drops it ($GRADE_DROP_ROUNDS rounds)"
# A trigger records the enrollment status at the moment the grade row is written.
# Seeing "dropped" there means a grade was saved after the drop (I5.5 broken).
reset_fixture
login L1 lecturer-1@security.test
login A student-a@security.test
sql_root "CREATE TABLE grade_write_probe (enrollment_status VARCHAR(20) NOT NULL);
    CREATE TRIGGER grade_write_probe BEFORE UPDATE ON grades FOR EACH ROW
        INSERT INTO grade_write_probe SELECT status FROM enrollments WHERE id = NEW.enrollment_id;" >/dev/null
violations=0
bad_rounds=0
for round in $(seq "$GRADE_DROP_ROUNDS"); do
    sql "UPDATE enrollments SET status = 'enrolled' WHERE id = $(id_of E1);
        UPDATE grades SET score = 80, letter = 'AB', grade_point = 3.5 WHERE enrollment_id = $(id_of E1);" >/dev/null
    sql_root "DELETE FROM grade_write_probe;" >/dev/null
    clear_rate_limits
    results="$(race "L1 PUT /enrollments/$(id_of E1)/grade {\"score\":90}" "A DELETE /enrollments/$(id_of E1)")"
    has_bad_status <<<"$results" && bad_rounds=$((bad_rounds + 1))
    late_writes="$(sql_root "SELECT COUNT(*) FROM grade_write_probe WHERE enrollment_status = 'dropped';")"
    [ "$late_writes" != 0 ] && violations=$((violations + 1))
done
sql_root "DROP TRIGGER grade_write_probe; DROP TABLE grade_write_probe;" >/dev/null
check "no round saved a grade after the drop ($violations of $GRADE_DROP_ROUNDS did)" [ "$violations" = 0 ]
check "no 5xx, 401 or 419 ($bad_rounds of $GRADE_DROP_ROUNDS rounds had one)" [ "$bad_rounds" = 0 ]

# ---------------------------------------------------------------------------
section "TC02-63 Student A drops the last seat of S4 while B and C try to take it"
ok=true
for round in $(seq "$ROUNDS"); do
    reset_fixture
    login A student-a@security.test
    login B student-b@security.test
    login C student-c@security.test
    api A POST "/sections/$(id_of S4)/enrollments" >/dev/null
    held="$(jq -r '.data.id' "$WORK_DIR/A.body")"
    results="$(race "A DELETE /enrollments/$held" "B POST /sections/$(id_of S4)/enrollments" "C POST /sections/$(id_of S4)/enrollments")"
    newcomers="$(grep -cE '^[23] 201$' <<<"$results")"
    seats_taken="$(sql "SELECT COUNT(*) FROM enrollments WHERE course_section_id = $(id_of S4) AND status = 'enrolled';")"
    if has_bad_status <<<"$results" || [ "$newcomers" -gt 1 ] || [ "$seats_taken" -gt 1 ]; then
        ok=false
        echo "    round $round: $(tr '\n' ' ' <<<"$results")| active enrollments in S4: $seats_taken"
    fi
done
check "at most one of B and C gets 201, and S4 never has more than 1 active enrollment" $ok

# ---------------------------------------------------------------------------
section "TC02-64 Student A drops E1 and re-enrolls in S1 at the same moment"
ok=true
for round in $(seq "$ROUNDS"); do
    reset_fixture
    login A student-a@security.test
    results="$(race "A DELETE /enrollments/$(id_of E1)" "A POST /sections/$(id_of S1)/enrollments")"
    row="$(sql "SELECT COUNT(*), MIN(status) FROM enrollments WHERE student_id = $(id_of A) AND course_section_id = $(id_of S1);")"
    # The enroll ran after the drop -> 201 and the row ends "enrolled".
    # The enroll ran before the drop -> 422 ("already enrolled") and the row ends "dropped".
    case "$(status_of 2 <<<"$results")" in
        201) expected=$'1\tenrolled' ;;
        422) expected=$'1\tdropped' ;;
        *) expected="(a 201 or 422 for the enroll)" ;;
    esac
    if has_bad_status <<<"$results" || [ "$row" != "$expected" ]; then
        ok=false
        echo "    round $round: $(tr '\n' ' ' <<<"$results")| rows and status for (A, S1): $row"
    fi
done
check "no 5xx, one row for (A, S1), and its status matches the responses" $ok

finish
