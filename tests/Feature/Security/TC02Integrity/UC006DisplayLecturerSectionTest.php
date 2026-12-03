<?php

use App\Models\Enrollment;
use App\Models\User;

/**
 * TC02 Integrity, UC006 Display Lecturer Section. Door: none writes, but the roster holds the grade form.
 * Spec: system-specification/test-case/TC02-integrity-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC02-45 dropped students are not on the roster or in the enrolled count', function () {
    Enrollment::factory()->dropped()->create([
        'student_id' => $this->fixture['C']->id,
        'course_section_id' => $this->fixture['S1']->id,
    ]);
    $this->actingAs($this->fixture['L1']);

    $this->get(route('teaching.show', $this->fixture['S1']))
        ->assertOk()
        ->assertSee($this->fixture['A']->name)
        ->assertDontSee($this->fixture['C']->name);
    $this->get(route('teaching.index'))->assertOk()->assertSee('1 / 30');
});

test('TC02-46 asking for another lecturer\'s list still shows only your own sections', function () {
    $this->actingAs($this->fixture['L1'])
        ->get(route('teaching.index', ['lecturer_id' => $this->fixture['L2']->id]))
        ->assertOk()
        ->assertSee('SEC-S01')
        ->assertDontSee('SEC-S02');
});

test('TC02-47 HTML stored in a student name is shown as text on the roster (stored XSS)', function () {
    $this->fixture['A']->update(['name' => '<img src=x onerror=alert(1)>']);

    $this->actingAs($this->fixture['L1'])
        ->get(route('teaching.show', $this->fixture['S1']))
        ->assertOk()
        ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false)
        ->assertDontSee('<img src=x onerror=alert(1)>', false);
});

test('TC02-48 a lecturer with no section sees an empty list, not an error', function () {
    $this->actingAs(User::factory()->lecturer()->create())
        ->get(route('teaching.index'))
        ->assertOk()
        ->assertSee("You don't teach any section.", false);
});
