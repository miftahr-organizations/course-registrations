<?php

/**
 * TC01 Authorization, asset "Grading Student" (UC005).
 * Spec: system-specification/test-case/TC01-authorization-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC01-25 a lecturer grades a student in their own section', function () {
    $this->actingAs($this->fixture['L1'])
        ->putJson(route('grades.update', $this->fixture['E1']), ['score' => 80])
        ->assertOk();

    expect($this->fixture['G1']->fresh())
        ->letter->toBe('AB')
        ->graded_by->toBe($this->fixture['L1']->id);
});

test('TC01-26..28 a user who does not teach the section gets 403 and the grade is unchanged', function (string $actor) {
    $gradeBefore = $this->fixture['G1']->fresh()->only(['score', 'letter', 'grade_point', 'graded_by']);

    $this->actingAs($this->fixture[$actor])
        ->putJson(route('grades.update', $this->fixture['E1']), ['score' => 100])
        ->assertForbidden();

    expect($this->fixture['G1']->fresh()->only(['score', 'letter', 'grade_point', 'graded_by']))->toBe($gradeBefore);
})->with([
    'TC01-26 another lecturer (IDOR)' => 'L2',
    'TC01-27 the student of the enrollment' => 'A',
    'TC01-28 an admin (least privilege)' => 'Admin',
]);

test('TC01-29 a guest gets 401 when grading and the grade is unchanged', function () {
    $this->putJson(route('grades.update', $this->fixture['E1']), ['score' => 100])->assertUnauthorized();

    expect($this->fixture['G1']->fresh()->score)->toBe('80.00');
});
