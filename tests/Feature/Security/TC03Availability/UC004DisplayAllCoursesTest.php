<?php

use App\Models\CourseSection;
use App\Models\SectionSchedule;

/**
 * TC03 Availability, read pages (UC004, UC007, UC008). Door: GET /sections and the other read pages.
 * Spec: system-specification/test-case/TC03-availability-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC03-12 the number of queries on the section list does not grow with the number of sections', function () {
    $this->actingAs($this->fixture['A']);
    $queriesWithFewSections = countQueries(fn () => $this->get(route('sections.index'))->assertOk());
    CourseSection::factory()
        ->count(200 - $this->fixture['Now']->sections()->count())
        ->has(SectionSchedule::factory()->count(2), 'schedules')
        ->create(['semester_id' => $this->fixture['Now']->id, 'lecturer_id' => $this->fixture['L2']->id]);

    $queriesWithManySections = countQueries(fn () => $this->get(route('sections.index'))->assertOk());

    expect($this->fixture['Now']->sections()->count())->toBe(200);
    expect($queriesWithManySections)->toBe($queriesWithFewSections);
});

test('TC03-15 one student refreshing non-stop gets 429 after 120 requests per minute, and other students are not affected', function () {
    $this->actingAs($this->fixture['A']);
    for ($request = 1; $request <= 120; $request++) {
        $this->get(route('sections.index'))->assertOk();
    }

    $this->get(route('sections.index'))
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');

    $this->actingAs($this->fixture['B'])->get(route('sections.index'))->assertOk();
});

test('TC03-14 500 students browse the read pages at the same time')
    ->todo(note: 'Tier 3 (k6 load test on a dedicated machine)');
