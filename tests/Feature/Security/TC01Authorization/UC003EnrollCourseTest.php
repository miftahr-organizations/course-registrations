<?php

use App\Models\Enrollment;

/**
 * TC01 Authorization, asset "Enroll Course" (UC003).
 * Spec: system-specification/test-case/TC01-authorization-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC01-14 a student enrolls in a section', function () {
    $this->actingAs($this->fixture['A'])
        ->postJson(route('enrollments.store', $this->fixture['S3']))
        ->assertCreated();

    $this->assertDatabaseHas('enrollments', [
        'student_id' => $this->fixture['A']->id,
        'course_section_id' => $this->fixture['S3']->id,
        'status' => 'enrolled',
    ]);
});

test('TC01-15 a student cannot enroll another student by sending student_id', function () {
    $this->actingAs($this->fixture['A'])
        ->postJson(route('enrollments.store', $this->fixture['S3']), ['student_id' => $this->fixture['B']->id])
        ->assertCreated()
        ->assertJsonPath('data.student_id', $this->fixture['A']->id);

    $this->assertDatabaseMissing('enrollments', [
        'student_id' => $this->fixture['B']->id,
        'course_section_id' => $this->fixture['S3']->id,
    ]);
});

test('TC01-16 a lecturer gets 403 when enrolling and no enrollment is created', function () {
    $this->actingAs($this->fixture['L1'])
        ->postJson(route('enrollments.store', $this->fixture['S3']))
        ->assertForbidden();

    expect(Enrollment::query()->where('course_section_id', $this->fixture['S3']->id)->exists())->toBeFalse();
});

test('TC01-17 a guest gets 401 when enrolling and no enrollment is created', function () {
    $this->postJson(route('enrollments.store', $this->fixture['S3']))->assertUnauthorized();

    expect(Enrollment::query()->where('course_section_id', $this->fixture['S3']->id)->exists())->toBeFalse();
});
