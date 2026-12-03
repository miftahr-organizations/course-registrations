<?php

use App\Enums\EnrollmentStatus;
use Illuminate\Support\Facades\Schema;

/**
 * TC02 Integrity, UC005 Grade Mark. Door: PUT /enrollments/{enrollment}/grade.
 * Spec: system-specification/test-case/TC02-integrity-test.md
 *
 * The Timing cases TC02-37 and TC02-38 need real parallel requests, so they run against
 * the Docker stack: tests/Stack/tc02-timing.sh
 */
beforeEach(function () {
    $this->fixture = securityFixture();
    $this->originalG1 = [
        'id' => $this->fixture['G1']->id,
        'enrollment_id' => $this->fixture['E1']->id,
        'score' => 80,
        'letter' => 'AB',
        'grade_point' => 3.5,
        'graded_by' => $this->fixture['L1']->id,
    ];
});

test('TC02-31 a score just outside 0..100 gets 422 and the grade is unchanged', function (float|int $score) {
    $this->actingAs($this->fixture['L1'])
        ->putJson(route('grades.update', $this->fixture['E1']), ['score' => $score])
        ->assertJsonValidationErrors('score');

    $this->assertDatabaseHas('grades', $this->originalG1);
})->with([-0.01, 100.01, -1, 101]);

test('TC02-32 a score in a strange format gets 422, not a 500, and the grade is unchanged', function (mixed $score) {
    $this->actingAs($this->fixture['L1'])
        ->putJson(route('grades.update', $this->fixture['E1']), ['score' => $score])
        ->assertJsonValidationErrors('score');

    $this->assertDatabaseHas('grades', $this->originalG1);
})->with([
    'scientific notation, too big' => '1e3',
    'NaN' => 'NaN',
    'INF' => 'INF',
    'hexadecimal' => '0x64',
    'empty string' => '',
    'null' => null,
    'empty array' => [[]],
    'boolean' => true,
]);

test('TC02-33 a score in scientific notation inside the range is stored as a number', function () {
    $this->actingAs($this->fixture['L1'])
        ->putJson(route('grades.update', $this->fixture['E1']), ['score' => '1e2'])
        ->assertOk();

    expect($this->fixture['G1']->fresh())
        ->score->toBe('100.00')
        ->letter->toBe('A')
        ->grade_point->toBe('4.00');
});

test('TC02-34 the stored letter matches the stored (rounded) score', function () {
    $this->actingAs($this->fixture['L1'])
        ->putJson(route('grades.update', $this->fixture['E1']), ['score' => 84.999])
        ->assertOk();

    expect($this->fixture['G1']->fresh())
        ->score->toBe('85.00')
        ->letter->toBe('A')
        ->grade_point->toBe('4.00');
});

test('TC02-35 SQL injection in the score gets 422 and the grades table is untouched', function () {
    $this->actingAs($this->fixture['L1'])
        ->putJson(route('grades.update', $this->fixture['E1']), ['score' => '80; DROP TABLE grades'])
        ->assertJsonValidationErrors('score');

    expect(Schema::hasTable('grades'))->toBeTrue();
    $this->assertDatabaseHas('grades', $this->originalG1);
});

test('TC02-36 the letter, grade point, grader, date and enrollment cannot be set by the request', function () {
    $this->travelTo('2026-11-24 10:00:00');

    $this->actingAs($this->fixture['L1'])
        ->putJson(route('grades.update', $this->fixture['E1']), [
            'score' => 50,
            'letter' => 'A',
            'grade_point' => 4.00,
            'graded_by' => $this->fixture['L2']->id,
            'graded_at' => '2020-01-01',
            'enrollment_id' => $this->fixture['E2']->id,
        ])
        ->assertOk();

    expect($this->fixture['G1']->fresh())
        ->enrollment_id->toBe($this->fixture['E1']->id)
        ->letter->toBe('D')
        ->grade_point->toBe('1.00')
        ->graded_by->toBe($this->fixture['L1']->id)
        ->graded_at->toDateTimeString()->toBe('2026-11-24 10:00:00');
    $this->assertDatabaseHas('grades', ['id' => $this->fixture['G2']->id, 'enrollment_id' => $this->fixture['E2']->id, 'score' => 90]);
});

test('TC02-39 a dropped enrollment cannot be graded', function () {
    $this->fixture['E1']->update(['status' => EnrollmentStatus::Dropped]);

    $this->actingAs($this->fixture['L1'])
        ->putJson(route('grades.update', $this->fixture['E1']), ['score' => 90])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'A dropped enrollment cannot be graded.');

    $this->assertDatabaseHas('grades', $this->originalG1);
});

/**
 * RULE UNCLEAR (ask the supervisor): this test records what the app does TODAY.
 * A grade of a closed semester can still be changed at any time.
 * If past grades become locked, change this test first.
 */
test('TC02-40 a grade of a closed semester can still be changed (current behavior)', function () {
    $this->actingAs($this->fixture['L1'])
        ->putJson(route('grades.update', $this->fixture['E3']), ['score' => 100])
        ->assertOk();

    expect($this->fixture['G3']->fresh())->score->toBe('100.00')->letter->toBe('A');
});

test('TC02-41 a lecturer who no longer teaches the section gets 403', function () {
    $this->fixture['S1']->update(['lecturer_id' => $this->fixture['L2']->id]);

    $this->actingAs($this->fixture['L1'])
        ->putJson(route('grades.update', $this->fixture['E1']), ['score' => 100])
        ->assertForbidden();

    $this->assertDatabaseHas('grades', $this->originalG1);
});

test('TC02-42 correcting a grade updates the one grade row and records who changed what', function () {
    $this->travelTo('2026-11-24 10:00:00');
    $this->actingAs($this->fixture['L1'])->putJson(route('grades.update', $this->fixture['E1']), ['score' => 80])->assertOk();
    $this->travelTo('2026-11-24 11:00:00');

    $this->putJson(route('grades.update', $this->fixture['E1']), ['score' => 60])->assertOk();

    $this->assertDatabaseCount('grades', 3);
    expect($this->fixture['G1']->fresh())
        ->score->toBe('60.00')
        ->letter->toBe('C')
        ->grade_point->toBe('2.00')
        ->graded_at->toDateTimeString()->toBe('2026-11-24 11:00:00');
    $this->assertDatabaseHas('grade_changes', [
        'enrollment_id' => $this->fixture['E1']->id,
        'changed_by' => $this->fixture['L1']->id,
        'old_score' => 80,
        'old_letter' => 'AB',
        'new_score' => 60,
        'new_letter' => 'C',
    ]);
});

test('TC02-43 grading through the wrong HTTP method gets 405', function (string $method) {
    $this->actingAs($this->fixture['L1'])
        ->json($method, '/enrollments/'.$this->fixture['E1']->id.'/grade?score=100')
        ->assertMethodNotAllowed();

    $this->assertDatabaseHas('grades', $this->originalG1);
})->with(['GET', 'POST']);

test('TC02-44 a grade form sent without the CSRF token gets 419', function (array $headers) {
    enableCsrfProtection();

    $this->actingAs($this->fixture['L1'])
        ->withHeaders($headers)
        ->post(route('grades.update', $this->fixture['E1']), ['_method' => 'PUT', 'score' => 100])
        ->assertStatus(419);

    $this->assertDatabaseHas('grades', $this->originalG1);
})->with('forged requests');
