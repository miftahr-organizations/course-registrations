<?php

/**
 * TC02 Integrity, UC007 Display Grade. Door: none writes, GET /grades only reads.
 * Spec: system-specification/test-case/TC02-integrity-test.md
 *
 * Raising the GPA by dropping a closed semester's failed course is TC02-60 (UC009).
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC02-49 a dropped grade is not listed and not counted in the GPA', function () {
    $this->actingAs($this->fixture['A'])->deleteJson(route('enrollments.destroy', $this->fixture['E1']))->assertOk();

    $response = $this->getJson(route('grades.index'));

    $response->assertOk();
    expect($response->json('data.*.id'))->not->toContain($this->fixture['G1']->id);
    expect((float) $response->json('gpa'))->toBe(0.0);
});

test('TC02-50 asking for another student\'s grades still returns only your own', function () {
    $response = $this->actingAs($this->fixture['A'])
        ->getJson(route('grades.index', ['student_id' => $this->fixture['B']->id]));

    $response->assertOk();
    expect($response->json('data.*.id'))
        ->toContain($this->fixture['G1']->id, $this->fixture['G3']->id)
        ->not->toContain($this->fixture['G2']->id);
});

test('TC02-51 the GPA is right and the JSON, the KHS page and the KRS page agree', function () {
    $this->actingAs($this->fixture['A']);

    $this->getJson(route('grades.index'))->assertOk()->assertJsonPath('gpa', 1.75);
    $this->get(route('grades.index'))->assertOk()->assertSee(['1.75', '18 SKS']);
    $this->get(route('enrollments.index'))->assertOk()->assertSee('3 / 18 SKS');
});

test('TC02-52 a student without grades gets an empty list and a null GPA', function () {
    $this->actingAs($this->fixture['C'])
        ->getJson(route('grades.index'))
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('gpa', null);
});
