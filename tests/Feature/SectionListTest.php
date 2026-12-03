<?php

use App\Models\Course;
use App\Models\CourseSection;
use App\Models\Enrollment;
use App\Models\Semester;
use App\Models\User;

test('a student sees the open sections with the seats left', function () {
    $semester = Semester::factory()->active()->create();
    $section = CourseSection::factory()->create([
        'course_id' => Course::factory()->create(['code' => 'IF201'])->id,
        'semester_id' => $semester->id,
        'capacity' => 3,
    ]);
    Enrollment::factory()->count(2)->create(['course_section_id' => $section->id]);
    Enrollment::factory()->dropped()->create(['course_section_id' => $section->id]);

    $this->actingAs(User::factory()->create())
        ->get(route('sections.index'))
        ->assertOk()
        ->assertSee('IF201')
        ->assertSee('2 / 3')
        ->assertSee('1 seats left');
});

test('a full section shows no seats left', function () {
    $semester = Semester::factory()->active()->create();
    $section = CourseSection::factory()->create(['semester_id' => $semester->id, 'capacity' => 1]);
    Enrollment::factory()->create(['course_section_id' => $section->id]);

    $this->actingAs(User::factory()->create())
        ->get(route('sections.index'))
        ->assertOk()
        ->assertSee('0 seats left');
});

test('sections of an inactive semester are not listed', function () {
    CourseSection::factory()->create([
        'course_id' => Course::factory()->create(['code' => 'OLD101'])->id,
        'semester_id' => Semester::factory(),
    ]);

    $this->actingAs(User::factory()->create())
        ->get(route('sections.index'))
        ->assertOk()
        ->assertDontSee('OLD101');
});

test('a guest cannot list sections', function () {
    $this->get(route('sections.index'))->assertRedirect(route('login'));
});
