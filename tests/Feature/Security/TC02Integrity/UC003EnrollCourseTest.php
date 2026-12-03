<?php

use App\Enums\EnrollmentStatus;
use App\Models\Course;
use App\Models\CourseSection;
use App\Models\Enrollment;
use App\Models\Grade;

/**
 * TC02 Integrity, UC003 Enroll Course. Door: POST /sections/{section}/enrollments.
 * Spec: system-specification/test-case/TC02-integrity-test.md
 *
 * The Timing cases TC02-16..20 need real parallel requests, so they run against the
 * Docker stack: tests/Stack/tc02-timing.sh
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC02-13 status and grade fields sent with an enrollment are ignored', function () {
    $this->actingAs($this->fixture['A'])
        ->postJson(route('enrollments.store', $this->fixture['S3']), ['status' => 'dropped', 'score' => 100, 'letter' => 'A'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'enrolled');

    $enrollment = Enrollment::query()
        ->where('student_id', $this->fixture['A']->id)
        ->where('course_section_id', $this->fixture['S3']->id)
        ->sole();
    expect($enrollment->status)->toBe(EnrollmentStatus::Enrolled);
    expect($enrollment->grade()->exists())->toBeFalse();
});

test('TC02-14 a section of a closed semester is rejected', function () {
    $this->actingAs($this->fixture['C'])
        ->postJson(route('enrollments.store', $this->fixture['P1']))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Registration for this semester is closed.');

    $this->assertDatabaseMissing('enrollments', ['student_id' => $this->fixture['C']->id]);
});

test('TC02-15 a junk section id gets 404 and creates nothing', function (string $sectionId) {
    $sectionId = str_replace('{S3}', (string) $this->fixture['S3']->id, $sectionId);
    $enrollmentsBefore = Enrollment::query()->count();

    $this->actingAs($this->fixture['A'])
        ->postJson('/sections/'.rawurlencode($sectionId).'/enrollments')
        ->assertNotFound();

    expect(Enrollment::query()->count())->toBe($enrollmentsBefore);
})->with([
    'SQL text' => '1 OR 1=1',
    'SQL text after a real id' => '{S3} OR 1=1',
    'letters' => 'abc',
    'a real id followed by letters' => '{S3}abc',
    'an id that does not exist' => '999999',
]);

test('TC02-21 a prerequisite passed only in a dropped enrollment does not count', function () {
    $prerequisite = Course::factory()->create();
    $oldSection = CourseSection::factory()->create([
        'course_id' => $prerequisite->id,
        'semester_id' => $this->fixture['Past']->id,
        'lecturer_id' => $this->fixture['L1']->id,
    ]);
    $droppedEnrollment = Enrollment::factory()->dropped()->create([
        'student_id' => $this->fixture['A']->id,
        'course_section_id' => $oldSection->id,
    ]);
    Grade::factory()->score(95)->create(['enrollment_id' => $droppedEnrollment->id, 'graded_by' => $this->fixture['L1']->id]);
    $followUpSection = CourseSection::factory()->create([
        'course_id' => Course::factory()->requires($prerequisite)->create()->id,
        'semester_id' => $this->fixture['Now']->id,
        'lecturer_id' => $this->fixture['L2']->id,
    ]);

    $this->actingAs($this->fixture['A'])
        ->postJson(route('enrollments.store', $followUpSection))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'You have not passed the prerequisite course.');

    $this->assertDatabaseMissing('enrollments', ['course_section_id' => $followUpSection->id]);
});

test('TC02-22 a second active semester does not open its sections for registration', function () {
    $this->fixture['Past']->update(['is_active' => true]);

    $this->actingAs($this->fixture['C'])
        ->postJson(route('enrollments.store', $this->fixture['P1']))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Registration for this semester is closed.');

    $this->assertDatabaseMissing('enrollments', ['student_id' => $this->fixture['C']->id]);
    $this->get(route('sections.index'))
        ->assertOk()
        ->assertSee('Semester Now')
        ->assertSee('SEC-S01')
        ->assertDontSee('SEC-P01');
});

/**
 * RULE UNCLEAR (ask the supervisor): this test records what the app does TODAY.
 * The dropped row is reused, so the old grade G1 comes back and counts in the GPA again.
 * If the rule becomes "a re-enrollment starts without a grade", change this test first.
 */
test('TC02-23 re-enrolling after a graded enrollment was dropped brings the old grade back (current behavior)', function () {
    $student = $this->fixture['A'];
    $this->actingAs($student)->deleteJson(route('enrollments.destroy', $this->fixture['E1']))->assertOk();

    $this->postJson(route('enrollments.store', $this->fixture['S1']))->assertCreated();

    expect($this->fixture['E1']->fresh()->status)->toBe(EnrollmentStatus::Enrolled);
    expect($this->fixture['E1']->fresh()->grade->id)->toBe($this->fixture['G1']->id);
    $this->getJson(route('grades.index'))->assertJsonPath('gpa', 1.75);
});

test('TC02-24 enrolling through GET gets 405 and creates nothing', function () {
    $this->actingAs($this->fixture['A'])
        ->get('/sections/'.$this->fixture['S3']->id.'/enrollments')
        ->assertMethodNotAllowed();

    $this->assertDatabaseMissing('enrollments', ['course_section_id' => $this->fixture['S3']->id]);
});

test('TC02-25 an enrollment without the CSRF token gets 419 and creates nothing', function (array $headers) {
    enableCsrfProtection();

    $this->actingAs($this->fixture['A'])
        ->withHeaders($headers)
        ->post(route('enrollments.store', $this->fixture['S3']))
        ->assertStatus(419);

    $this->assertDatabaseMissing('enrollments', ['course_section_id' => $this->fixture['S3']->id]);
})->with('forged requests');
