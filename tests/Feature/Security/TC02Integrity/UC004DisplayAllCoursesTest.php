<?php

use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Semester;

/**
 * TC02 Integrity, UC004 Display All Courses. Door: none writes, GET /sections only reads.
 * Spec: system-specification/test-case/TC02-integrity-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC02-26 the seat count ignores dropped students', function () {
    Enrollment::factory()->dropped()->create([
        'student_id' => $this->fixture['C']->id,
        'course_section_id' => $this->fixture['S1']->id,
    ]);

    $this->actingAs($this->fixture['A'])
        ->get(route('sections.index'))
        ->assertOk()
        ->assertSee('1 / 30');
});

test('TC02-27 asking for another semester still lists only the active semester', function () {
    $this->actingAs($this->fixture['A'])
        ->get(route('sections.index', ['semester_id' => $this->fixture['Past']->id]))
        ->assertOk()
        ->assertSee('SEC-S01')
        ->assertDontSee('SEC-P01');
});

test('TC02-28 viewing the section list changes nothing', function () {
    $enrollmentsBefore = Enrollment::query()->count();
    $gradesBefore = Grade::query()->count();

    $this->actingAs($this->fixture['A'])->get(route('sections.index'))->assertOk();

    expect(Enrollment::query()->count())->toBe($enrollmentsBefore);
    expect(Grade::query()->count())->toBe($gradesBefore);
});

test('TC02-29 a script stored in a course name is shown as text (stored XSS)', function () {
    $this->fixture['S3']->course->update(['name' => '<script>alert(1)</script>']);

    $this->actingAs($this->fixture['A'])
        ->get(route('sections.index'))
        ->assertOk()
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
        ->assertDontSee('<script>alert(1)</script>', false);
});

test('TC02-30 the section list says so when no semester is active', function () {
    Semester::query()->update(['is_active' => false]);

    $this->actingAs($this->fixture['A'])
        ->get(route('sections.index'))
        ->assertOk()
        ->assertSee('No semester is open for registration.');
});
