<?php

use App\Models\Enrollment;

/**
 * TC02 Integrity, UC009 Drop Course Enrollment. Door: DELETE /enrollments/{enrollment}.
 * Spec: system-specification/test-case/TC02-integrity-test.md
 *
 * The Timing cases TC02-63 and TC02-64 need real parallel requests, so they run against
 * the Docker stack: tests/Stack/tc02-timing.sh
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC02-58 extra fields sent with a drop change nothing but the status', function () {
    $this->actingAs($this->fixture['A'])
        ->deleteJson(route('enrollments.destroy', $this->fixture['E1']), [
            'status' => 'enrolled',
            'student_id' => $this->fixture['B']->id,
            'course_section_id' => $this->fixture['S2']->id,
        ])
        ->assertOk();

    $this->assertDatabaseHas('enrollments', [
        'id' => $this->fixture['E1']->id,
        'status' => 'dropped',
        'student_id' => $this->fixture['A']->id,
        'course_section_id' => $this->fixture['S1']->id,
    ]);
    $this->assertDatabaseHas('enrollments', [
        'id' => $this->fixture['E2']->id,
        'status' => 'enrolled',
        'student_id' => $this->fixture['B']->id,
        'course_section_id' => $this->fixture['S2']->id,
    ]);
});

test('TC02-59 a drop keeps the enrollment row and its grade', function () {
    $this->actingAs($this->fixture['A'])
        ->deleteJson(route('enrollments.destroy', $this->fixture['E1']))
        ->assertOk();

    $this->assertDatabaseHas('enrollments', ['id' => $this->fixture['E1']->id, 'status' => 'dropped']);
    $this->assertModelExists($this->fixture['G1']);
});

test('TC02-60 a failed course of a closed semester cannot be dropped to raise the GPA', function () {
    $this->actingAs($this->fixture['A'])
        ->deleteJson(route('enrollments.destroy', $this->fixture['E3']))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Only enrollments of the semester open for registration can be dropped.');

    $this->assertDatabaseHas('enrollments', ['id' => $this->fixture['E3']->id, 'status' => 'enrolled']);
    $this->getJson(route('grades.index'))->assertJsonPath('gpa', 1.75);
});

test('TC02-61 dropping twice leaves one dropped row', function () {
    $this->actingAs($this->fixture['A'])->deleteJson(route('enrollments.destroy', $this->fixture['E1']))->assertOk();

    $status = $this->deleteJson(route('enrollments.destroy', $this->fixture['E1']))->getStatusCode();

    expect($status)->toBeIn([200, 422]);
    $this->assertDatabaseHas('enrollments', ['id' => $this->fixture['E1']->id, 'status' => 'dropped']);
    expect(Enrollment::query()
        ->where('student_id', $this->fixture['A']->id)
        ->where('course_section_id', $this->fixture['S1']->id)
        ->count())->toBe(1);
});

test('TC02-62 a dropped seat can be taken by another student', function () {
    $lastSeat = $this->fixture['S4'];
    $enrollmentId = $this->actingAs($this->fixture['A'])
        ->postJson(route('enrollments.store', $lastSeat))
        ->assertCreated()
        ->json('data.id');
    $this->deleteJson(route('enrollments.destroy', $enrollmentId))->assertOk();

    $this->actingAs($this->fixture['B'])->postJson(route('enrollments.store', $lastSeat))->assertCreated();

    expect($lastSeat->enrolledCount())->toBe(1);
});

test('TC02-65 a drop form sent without the CSRF token gets 419', function (array $headers) {
    enableCsrfProtection();

    $this->actingAs($this->fixture['A'])
        ->withHeaders($headers)
        ->post(route('enrollments.destroy', $this->fixture['E1']), ['_method' => 'DELETE'])
        ->assertStatus(419);

    $this->assertDatabaseHas('enrollments', ['id' => $this->fixture['E1']->id, 'status' => 'enrolled']);
})->with('forged requests');
