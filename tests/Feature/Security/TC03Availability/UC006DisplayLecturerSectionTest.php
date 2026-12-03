<?php

use App\Models\CourseSection;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\User;

/**
 * TC03 Availability, UC006 Display Lecturer Section. Door: GET /teaching/sections/{section}.
 * Spec: system-specification/test-case/TC03-availability-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

/**
 * Enroll new, graded students in the section until it has the given number of students.
 */
function fillRoster(CourseSection $section, int $students, User $lecturer): void
{
    Enrollment::factory()
        ->count($students - $section->enrolledCount())
        ->has(Grade::factory()->score(75)->state(['graded_by' => $lecturer->id]))
        ->create(['course_section_id' => $section->id]);
}

test('TC03-13 the number of queries on the roster does not grow with the number of students', function () {
    $section = $this->fixture['S1'];
    $this->actingAs($this->fixture['L1']);
    fillRoster($section, 5, $this->fixture['L1']);
    $queriesWithFiveStudents = countQueries(fn () => $this->get(route('teaching.show', $section))->assertOk());
    fillRoster($section, 40, $this->fixture['L1']);

    $queriesWithFortyStudents = countQueries(fn () => $this->get(route('teaching.show', $section))->assertOk());

    expect($section->enrolledCount())->toBe(40);
    expect($queriesWithFortyStudents)->toBe($queriesWithFiveStudents);
});
