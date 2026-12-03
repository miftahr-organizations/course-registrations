<?php

use App\Models\Enrollment;
use App\Models\Grade;

/**
 * TC02 Integrity, UC008 Display Enrollment. Door: none writes, GET /enrollments(/{enrollment}) only reads.
 * Spec: system-specification/test-case/TC02-integrity-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC02-53 asking for another student\'s list still returns only your own', function () {
    $response = $this->actingAs($this->fixture['A'])
        ->getJson(route('enrollments.index', ['student_id' => $this->fixture['B']->id]));

    $response->assertOk();
    expect($response->json('data.*.id'))
        ->toContain($this->fixture['E1']->id, $this->fixture['E3']->id)
        ->not->toContain($this->fixture['E2']->id);
});

test('TC02-54 the KRS page counts only active enrollments of the active semester', function () {
    Enrollment::factory()->dropped()->create([
        'student_id' => $this->fixture['A']->id,
        'course_section_id' => $this->fixture['S3']->id,
    ]);

    $this->actingAs($this->fixture['A'])
        ->get(route('enrollments.index'))
        ->assertOk()
        ->assertSee(['SEC-S01', '3 / 18 SKS'])
        ->assertDontSee('SEC-S03')
        ->assertDontSee('SEC-P01');
});

test('TC02-55 a single enrollment shows the same status and grade as the database', function () {
    $this->actingAs($this->fixture['A'])
        ->getJson(route('enrollments.show', $this->fixture['E1']))
        ->assertOk()
        ->assertJsonPath('data.status', 'enrolled')
        ->assertJsonPath('data.grade.score', '80.00')
        ->assertJsonPath('data.grade.letter', 'AB');
});

test('TC02-56 a junk enrollment id gets 404', function (string $enrollmentId) {
    $enrollmentId = str_replace('{E1}', (string) $this->fixture['E1']->id, $enrollmentId);

    $this->actingAs($this->fixture['A'])
        ->getJson('/enrollments/'.rawurlencode($enrollmentId))
        ->assertNotFound();
})->with([
    'SQL text' => '1 OR 1=1',
    'SQL text after a real id' => '{E1} OR 1=1',
    'letters' => 'abc',
    'a real id followed by letters' => '{E1}abc',
    'a negative id' => '-1',
]);

test('TC02-57 viewing a single enrollment changes nothing', function () {
    $enrollmentsBefore = Enrollment::query()->count();
    $gradesBefore = Grade::query()->count();
    $updatedAtBefore = $this->fixture['E1']->fresh()->updated_at;
    $this->travel(5)->minutes();

    $this->actingAs($this->fixture['A'])->getJson(route('enrollments.show', $this->fixture['E1']))->assertOk();

    expect(Enrollment::query()->count())->toBe($enrollmentsBefore);
    expect(Grade::query()->count())->toBe($gradesBefore);
    expect($this->fixture['E1']->fresh()->updated_at)->toEqual($updatedAtBefore);
});
