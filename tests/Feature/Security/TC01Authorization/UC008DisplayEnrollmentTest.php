<?php

/**
 * TC01 Authorization, assets "Enrollment List (KRS)", "Single Enrollment" and
 * "Grade of an Enrollment" (UC008; the grade comes with the single enrollment).
 * Spec: system-specification/test-case/TC01-authorization-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

describe('enrollment list', function () {
    test('TC01-06 a student lists their own enrollments only', function () {
        $response = $this->actingAs($this->fixture['A'])->getJson(route('enrollments.index'));

        $response->assertOk();
        expect($response->json('data.*.id'))
            ->toContain($this->fixture['E1']->id)
            ->not->toContain($this->fixture['E2']->id);
    });

    test('TC01-07 a guest gets 401 on the enrollment list', function () {
        $this->getJson(route('enrollments.index'))->assertUnauthorized();
    });
});

describe('single enrollment', function () {
    test('TC01-08, 10, 12 an allowed user sees the enrollment with its grade', function (string $actor) {
        $this->actingAs($this->fixture[$actor])
            ->getJson(route('enrollments.show', $this->fixture['E1']))
            ->assertOk()
            ->assertJsonPath('data.id', $this->fixture['E1']->id)
            ->assertJsonPath('data.grade.id', $this->fixture['G1']->id);
    })->with([
        'TC01-08 the owner' => 'A',
        'TC01-10 the section lecturer' => 'L1',
        'TC01-12 an admin' => 'Admin',
    ]);

    test('TC01-09, 11 a user with no link to the enrollment gets 403 (IDOR)', function (string $actor) {
        $this->actingAs($this->fixture[$actor])
            ->getJson(route('enrollments.show', $this->fixture['E1']))
            ->assertForbidden()
            ->assertJsonMissingPath('data');
    })->with([
        'TC01-09 another student' => 'B',
        'TC01-11 another lecturer' => 'L2',
    ]);

    test('TC01-13 a guest gets 401 on a single enrollment', function () {
        $this->getJson(route('enrollments.show', $this->fixture['E1']))->assertUnauthorized();
    });
});
